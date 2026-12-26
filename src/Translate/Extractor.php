<?php
/**
 * Walks a parsed block tree and decides what is translatable.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Blocks\BlockFormats;
use ZeroLingua\Seo\MetaTemplateTranslator;

final class Extractor {

	private static ?ContentAdapter $default_content = null;

	private ?BlockFormats $formats;
	private ?ContentAdapter $content;

	/**
	 * $formats defaults to the site's wiring, not an empty registry: seed fixtures build this by
	 * hand, and an empty default would extract nothing. Resolved lazily, so a theme's
	 * `zero_lingua_translate_core_blocks` filter (read by BlockFormats::wire()) is not a no-op.
	 */
	public function __construct(
		private readonly Hasher $hasher,
		?BlockFormats $formats = null,
		?ContentAdapter $content = null
	) {
		$this->formats = $formats;
		$this->content = $content;
	}

	/** Host adapter registered once at bootstrap (e.g. WordPressContentAdapter in Plugin::boot()). */
	public static function setDefaultContent( ?ContentAdapter $adapter ): void {
		self::$default_content = $adapter;
	}

	private function content(): ContentAdapter {
		return $this->content ??= ( self::$default_content ?? new PlainContentAdapter() );
	}

	/** Declarative server-translated attribute for script-read copy (all builders + HTML seam). */
	public static function isZlTextAttr( string $name ): bool {
		return 1 === preg_match( '/^data-zl-text-[a-z0-9][a-z0-9_-]*$/i', $name );
	}

	/**
	 * Resolve a raw field value to a translatable unit, or null.
	 *
	 * $allow_external_url lets a caller opt a link destination (external URL,
	 * expression-led destination, internal path `/…` or fragment `#…`) past the
	 * machine-value filter so it becomes a per-language overridable string — a
	 * format asks for this per VALUE (see BlockFormat). E-mails, booleans and
	 * serialized blobs stay rejected regardless.
	 *
	 * @return array{skeleton:string,placeholders:array<int,string>,hash:string}|null
	 */
	public function unit( string $raw, bool $allow_external_url = false ): ?array {
		// ONE ANSWER PER STRING PER REQUEST. unit() is pure — no filter, no option, no
		// state — and a render asks it for the same text more than once: a dynamic field
		// is unitised when it is collected and again when it is served, a menu label on
		// every item that repeats it. Bounded, because a recollect pass or a WP-CLI
		// command walks every post of a site in one process.
		$key = ( $allow_external_url ? '1' : '0' ) . $raw;
		if ( array_key_exists( $key, $this->units ) ) {
			return $this->units[ $key ];
		}
		if ( count( $this->units ) >= self::UNITS_MEMO_MAX ) {
			$this->units = array();
		}
		return $this->units[ $key ] = $this->computeUnit( $raw, $allow_external_url );
	}

	/** How many answers unit() keeps before it starts again — a page asks a few hundred. */
	private const UNITS_MEMO_MAX = 4096;

	/** @var array<string,array{skeleton:string,placeholders:array<int,string>,hash:string}|null> */
	private array $units = array();

	/** @return array{skeleton:string,placeholders:array<int,string>,hash:string}|null */
	private function computeUnit( string $raw, bool $allow_external_url ): ?array {
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			return null;
		}
		// Dot-notation reference (loop item / prop), e.g. item.native_name.
		if ( str_contains( $trimmed, '.' ) && ! str_contains( $trimmed, ' ' ) && preg_match( '/^[a-zA-Z_]+\.[a-zA-Z_.]+$/', $trimmed ) ) {
			return null;
		}
		// Machine values — structurally non-linguistic, judged on the raw value
		// before tokenization (a URL/serialized blob must not be tokenized first).
		// Link destinations (external, internal paths, fragments) are exempt when
		// the caller opts in (href override).
		$url_override = $allow_external_url && self::isUrlOverrideCandidate( $trimmed );
		if ( $this->is_machine_value( $trimmed ) && ! $url_override ) {
			return null;
		}

		[ $skeleton, $placeholders ] = $this->hasher->skeleton( $trimmed );

		if ( $url_override ) {
			return array(
				'skeleton'     => $skeleton,
				'placeholders' => $placeholders,
				'hash'         => $this->hasher->hash( $skeleton ),
			);
		}

		// An SEO plugin's variables (`%%title%%`, `%sep%`) are no words: a title made only of them is as dynamic as a tag.
		$stripped = $this->hasher->stripTokens( $skeleton );
		$words    = str_contains( $stripped, '%' ) ? MetaTemplateTranslator::stripVariables( $stripped ) : $stripped;
		if ( false === strpbrk( $words, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ' ) && ! preg_match( '/\p{L}/u', $words ) ) {
			return null; // No real text (e.g. value was purely dynamic).
		}
		if ( ! $this->is_translatable_value( $stripped ) ) {
			return null;
		}

		return array(
			'skeleton'     => $skeleton,
			'placeholders' => $placeholders,
			'hash'         => $this->hasher->hash( $skeleton ),
		);
	}

	/** The registered block formats — the render half resolves through the same set. */
	public function formats(): BlockFormats {
		return $this->formats ??= BlockFormats::wire();
	}

	/**
	 * Collect every translatable unit in a parsed block tree.
	 *
	 * @param array<int,array<string,mixed>> $blocks
	 * @return array<string,array{skeleton:string}> hash => unit
	 */
	public function collectUnits( array $blocks ): array {
		$out = array();
		$this->walk( $blocks, $out, $this->formats() );
		return $out;
	}

	/** @var array{key:string,units:array<string,array{skeleton:string}>,occ:array<string,int>}|null */
	private ?array $last_body = null;

	/**
	 * Collect every translatable unit in a post's BODY — its `post_content` — with the
	 * formats a body is claimed by (BlockFormats::forBody()): under «auto» on an Etch
	 * install, WordPress' own blocks too, when the body holds no `etch/*` block. The two
	 * collectors of a post (Collector::onSave(), Status::ownHashes()) walk the body here,
	 * so what a save writes and what the post owns cannot disagree.
	 *
	 * @param array<string,int>|null $occ Optional out-param: hash => non-URL occurrence count in document order.
	 * @return array<string,array{skeleton:string}> hash => unit
	 */
	public function collectBody( string $content, string $post_type = '', ?array &$occ = null ): array {
		if ( '' === $content ) {
			return array();
		}
		$key = $post_type . "\0" . md5( $content );
		if ( null === $this->last_body || $this->last_body['key'] !== $key ) {
			$out     = array();
			$counted = array();
			$this->walk( $this->content()->parseBlocks( $content ), $out, $this->formats()->forBody( $content, $post_type ), $counted );
			$this->last_body = array( 'key' => $key, 'units' => $out, 'occ' => $counted );
		}
		if ( null !== $occ ) {
			foreach ( $this->last_body['occ'] as $h => $n ) {
				$occ[ $h ] = ( $occ[ $h ] ?? 0 ) + $n;
			}
		}
		return $this->last_body['units'];
	}

	/**
	 * Referenced post IDs in a parsed block tree — Etch components, and a synced pattern under a format that
	 * reports one.
	 *
	 * @param array<int,array<string,mixed>> $blocks
	 * @return array<int,int> ref ID => ref ID (deduped)
	 */
	public function componentRefs( array $blocks ): array {
		$refs = array();
		foreach ( $blocks as $block ) {
			// Tolerate a malformed entry rather than fatal on it: `$block['blockName']`
			// on a stray string would fatal, and Hub/PanelRoutes call it on the panel's
			// landing path.
			if ( ! is_array( $block ) ) {
				continue;
			}
			foreach ( $this->refsOf( $block )['posts'] as $ref ) {
				$refs[ $ref ] = $ref;
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$refs = $refs + $this->componentRefs( $block['innerBlocks'] );
			}
		}
		return $refs;
	}

	/**
	 * JSON-loop IDs referenced in a parsed block tree (follows referenced posts).
	 *
	 * @param array<int,array<string,mixed>> $blocks
	 * @param int[] $visited
	 * @return string[] loop IDs (deduped)
	 */
	public function loopIds( array $blocks, array &$visited = array() ): array {
		$ids = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$refs = $this->refsOf( $block );
			foreach ( $refs['loops'] as $loop_id ) {
				$ids[] = $loop_id;
			}
			foreach ( $refs['posts'] as $ref ) {
				if ( ! in_array( $ref, $visited, true ) ) {
					$visited[]   = $ref;
					$ref_content = $this->content()->postContent( $ref );
					if ( null !== $ref_content && '' !== $ref_content ) {
						$ids = array_merge( $ids, $this->loopIds( $this->content()->parseBlocks( $ref_content ), $visited ) );
					}
				}
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$ids = array_merge( $ids, $this->loopIds( $block['innerBlocks'], $visited ) );
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Translatable units a referenced post declares as definitions (Etch component property
	 * defaults in post meta). Every format is asked; one with no definition layer returns nothing.
	 *
	 * @return array<string,array{skeleton:string}>
	 */
	public function defaultUnits( int $component_id ): array {
		$out = array();
		foreach ( $this->formats()->all() as $format ) {
			foreach ( $format->definitionValues( $component_id ) as $raw ) {
				$unit = $this->unit( $raw );
				if ( $unit ) {
					$out[ $unit['hash'] ] = array( 'skeleton' => $unit['skeleton'] );
				}
			}
		}
		return $out;
	}

	/**
	 * @param array<int,array<string,mixed>> $blocks
	 * @param array<string,array{skeleton:string}> $out
	 * @param array<string,int>|null $occ
	 */
	private function walk( array $blocks, array &$out, BlockFormats $formats, ?array &$occ = null ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			// A nameless block's subtree is always walked (as componentRefs() does), and its
			// innerHTML may be a whole classic body (Woo description, WPML migration): ClassicContent.
			$whole = false;
			if ( ! empty( $block['blockName'] ) ) {
				// `translate="no"` (or the `notranslate` or `zl-notranslate` class) takes the
				// block AND its subtree out — its own fields, its attributes, every level
				// below — the rule the HTML seam reads off the finished page (NoTranslate). A
				// branch per language is written in that language; it is nobody's source text.
				if ( NoTranslate::block( $block ) ) {
					continue;
				}
				foreach ( $this->fieldsOf( $block, $formats ) as $field ) {
					$unit = $this->unit( $field['value'], $field['url'] );
					if ( $unit ) {
						$out[ $unit['hash'] ] = array( 'skeleton' => $unit['skeleton'] );
						if ( null !== $occ && ! $field['url'] ) {
							$occ[ $unit['hash'] ] = ( $occ[ $unit['hash'] ] ?? 0 ) + 1;
						}
					}
					// A field that IS the subtree (an Etch paragraph composed from its runs,
					// Blocks\EtchParagraph): the children are inside that unit and must not
					// become rows of their own beside it — that would be one sentence
					// owned twice, whole and in pieces.
					if ( ! empty( $field['subtree'] ) ) {
						$whole = true;
					}
				}
			} elseif ( is_string( $block['innerHTML'] ?? null ) ) {
				// Cut the way a reader sees it, in the RAW form (no wpautop <p>), so
				// the stored skeleton and the served swap are the same bytes.
				foreach ( ClassicContent::spans( $block['innerHTML'] ) as [ $at, $len ] ) {
					$unit = $this->unit( substr( $block['innerHTML'], $at, $len ) );
					if ( $unit ) {
						$out[ $unit['hash'] ] = array( 'skeleton' => $unit['skeleton'] );
						if ( null !== $occ ) {
							$occ[ $unit['hash'] ] = ( $occ[ $unit['hash'] ] ?? 0 ) + 1;
						}
					}
				}
			}
			if ( ! $whole && ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$this->walk( $block['innerBlocks'], $out, $formats, $occ );
			}
		}
	}

	/**
	 * Raw translatable values declared directly on a block, from whichever format
	 * owns it. Public because the panel resolves single blocks too.
	 *
	 * @param array<string,mixed> $block
	 * @return string[]
	 */
	public function fieldValues( array $block ): array {
		return array_column( $this->fieldsOf( $block ), 'value' );
	}

	/**
	 * @param array<string,mixed> $block
	 * @return array<int,array{value:string,url:bool,subtree?:bool}>
	 */
	private function fieldsOf( array $block, ?BlockFormats $formats = null ): array {
		$name   = is_scalar( $block['blockName'] ?? null ) ? (string) $block['blockName'] : '';
		$format = ( $formats ?? $this->formats() )->format( $name );
		return $format ? $format->fields( $block ) : array();
	}

	/**
	 * Read with the registry references are read with (BlockFormats::forRefs()): a synced
	 * pattern is pulled in by whatever prints it.
	 *
	 * @param array<string,mixed> $block
	 * @return array{posts:array<int,int>,loops:array<int,string>}
	 */
	private function refsOf( array $block ): array {
		$name   = is_scalar( $block['blockName'] ?? null ) ? (string) $block['blockName'] : '';
		$format = $this->formats()->forRefs()->format( $name );
		return $format ? $format->refs( $block ) : array(
			'posts' => array(),
			'loops' => array(),
		);
	}

	/** Reject numbers, CSS units, hex colors, short codes. (Ported.) */
	private function is_translatable_value( string $value ): bool {
		if ( '' !== $value ) {
			$c0 = $value[0];
			if ( $c0 >= '0' && $c0 <= '9' ) {
				if ( preg_match( '/^\d+(\.\d+)?$/', $value ) ) {
					return false;
				}
				if ( preg_match( '/^\d+(\.\d+)?(px|em|rem|%|vh|vw|vmin|vmax|ch|ex|svh|svw|dvh|dvw|lvh|lvw)$/i', $value ) ) {
					return false;
				}
			} elseif ( '#' === $c0 && preg_match( '/^#[0-9a-fA-F]{3,8}$/', $value ) ) {
				return false;
			}
		}
		// Characters, not bytes, so every alphabet gets the same floor («OK», «px», «Nr» stay out).
		// A refused value never becomes a row, so nothing downstream can reach it. Except where two
		// characters are a word (L16926): a value whose letters are all CJK is collected from one
		// character (all_letters_cjk()); «A中» keeps the floor.
		if ( strlen( $value ) <= 8 && mb_strlen( $value, 'UTF-8' ) <= 2 && ! self::all_letters_cjk( $value ) ) {
			return false;
		}
		return true;
	}

	/**
	 * A CJK letter: Han, Hiragana, Katakana, Hangul, plus kana marks Unicode files under Common
	 * («ー» U+30FC, «ｰ» U+FF70, U+3031–U+3035), listed by code point because `\p{Katakana}`
	 * matches them only on PCRE2 10.40+. A character class body, for all_letters_cjk().
	 */
	private const CJK_LETTER = '\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\x{3031}-\x{3035}\x{30FC}\x{FF70}';

	/**
	 * Is every letter (`\p{L}`) of the value a CJK letter, with at least one? Non-letters
	 * (CJK punctuation, digits, spaces) do not vote; one Latin letter, fullwidth included,
	 * puts the value back under the floor.
	 */
	private static function all_letters_cjk( string $value ): bool {
		return 1 === preg_match( '/(?=\p{L})[' . self::CJK_LETTER . ']/u', $value )
			&& 0 === preg_match( '/(?![' . self::CJK_LETTER . '])\p{L}/u', $value );
	}

	/**
	 * Which version of isMachineValue() sealed `zl_strings.machine` (`machine_rule`; 0 = never):
	 * bump it whenever that rule changes its mind, and the Upgrader sweep re-seals (L15388).
	 * is_translatable_value() is not in it: that moves what is collected (Recollector::SHAPE_VERSION;
	 * ExtractorTest::test_the_length_floor_is_not_part_of_the_sealed_verdict).
	 * 1: machine values. 2: plus a figure with at most one short unit (verdict(), decision 17).
	 * 3: plus JSON, a builder's shortcodes, base64 and a time zone.
	 */
	public const MACHINE_RULE = 3;

	/** verdict(): an ordinary string, owed in every language it is not approved in. */
	public const OWED = 0;

	/** verdict(): a machine value (isMachineValue()) — the engine does not translate it. */
	public const MACHINE = 1;

	/** verdict(): a figure with at most one short unit (Numbers::isFigureWithUnit()) — translated, not counted. */
	public const FIGURE = 2;

	/**
	 * THE VERDICT `zl_strings.machine` CACHES, under MACHINE_RULE: what the count does with a text. A machine
	 * value first — a URL that happens to be «3 kg» is still a URL — then a figure with a unit, then owed.
	 */
	public function verdict( string $source ): int {
		if ( $this->isMachineValue( $source ) ) {
			return self::MACHINE;
		}
		return Numbers::isFigureWithUnit( $source ) ? self::FIGURE : self::OWED;
	}

	/**
	 * Structurally non-linguistic values from loose field data: serialized blobs, URLs, mailto/tel, e-mails, bare
	 * paths, JS booleans (routing localizes internal paths; the resolver falls back) (L14425).
	 */
	public function isMachineValue( string $value ): bool {
		return $this->is_machine_value( trim( $value ) );
	}

	/** External link URL: scheme://…, protocol-relative //…, mailto:/tel:. */
	private static function is_external_url( string $value ): bool {
		return 1 === preg_match( '#^([a-z][a-z0-9+.\-]*://|//|mailto:|tel:)#i', $value );
	}

	/**
	 * A dynamic expression, or the token that stands in for one, at position 0 —
	 * either shape, because this predicate is asked BOTH about raw field values
	 * (`{site.home_url}mietpark/`) and about stored skeletons (`⟦0⟧mietpark/`).
	 * AiTranslator and PanelRoutes only ever hold the skeleton; a rule that knew one
	 * shape would be a rule that half the callers silently fell through.
	 */
	private const LEADING_EXPRESSION_RE = '/^(?:\{\{.*?\}\}|\{[^{}]*\}|\x{27E6}\d+\x{27E7})/su';

	/** An expression-led destination: `{site.home_url}mietpark/`, `{options.cdn}/whitepaper.pdf`. */
	private static function is_expression_led_destination( string $value ): bool {
		if ( ! preg_match( self::LEADING_EXPRESSION_RE, $value, $m ) ) {
			return false;
		}
		$tail = substr( $value, strlen( $m[0] ) );
		if ( '' === $tail || preg_match( '/\s/', $tail ) || ! str_contains( $tail, '/' ) ) {
			return false;
		}
		if ( str_ends_with( $tail, '/' ) || false !== strpos( $tail, '/', 1 ) ) {
			return true;
		}
		return str_contains( (string) substr( $tail, (int) strrpos( $tail, '/' ) + 1 ), '.' );
	}

	/** Pure token guard shared with `TranslationWrite::isDestination()`: no whitespace, controls or HTML quotes. */
	public static function isSafeUrlToken( string $value ): bool {
		$value = trim( $value );
		return '' !== $value && 1 !== preg_match( '/[\s\x00-\x1f\x7f"<>]/', $value );
	}

	/**
	 * Values a link field may keep as a per-language override though they are machine values
	 * elsewhere ($allow_external_url, per BlockFormat / builder): external URLs, expression-led
	 * destinations, internal paths (`/…`) and static non-empty fragments (`#…`, never loop
	 * anchors like `#{item.id}`). Single source of truth shared across all builders.
	 */
	public static function isUrlOverrideCandidate( string $value ): bool {
		$value = trim( $value );
		if ( ! self::isSafeUrlToken( $value ) ) {
			return false;
		}
		return self::is_external_url( $value )
			|| self::is_expression_led_destination( $value )
			|| 1 === preg_match( '#^/\S*$#', $value )
			|| 1 === preg_match( '/^#[^\s{}]+$/', $value );
	}

	private function is_machine_value( string $value ): bool {
		if ( '' === $value ) {
			return false;
		}
		$c0 = $value[0];
		// Serialized PHP — the "a:0:{…}" / "a:3:{…}" junk seen in the panel.
		if ( isset( $value[1] ) && ':' === $value[1] && str_contains( 'aOsbid', $c0 ) && preg_match( '/^[aOsbid]:\d+[:;]/', $value ) ) {
			return true;
		}
		// A builder's document kept in a field: JSON, or a shortcode that carries its settings as JSON (Oxygen's).
		if ( ( '{' === $c0 || '[' === $c0 ) && ( is_array( json_decode( $value, true ) ) || preg_match( '/^\[[a-z][\w-]*\s[^\]]*?=\s*[\'"]\{\s*"/i', $value ) ) ) {
			return true;
		}
		// A URL wearing a dynamic base. Judged FIRST among the URL shapes because it
		// is the one that hides from all of them: every test below reads the opening
		// characters, and an expression in front of a path answers none of them.
		if ( ( '{' === $c0 || str_starts_with( $value, "\u{27E6}" ) ) && self::is_expression_led_destination( $value ) ) {
			return true;
		}
		// URLs (scheme://…), protocol-relative (//…), mailto:/tel:.
		if ( ( '/' === $c0 || str_contains( $value, ':' ) ) && self::is_external_url( $value ) ) {
			return true;
		}
		// A bare path: starts with "/" and is a single whitespace-free token
		// (e.g. /about, /es/x?y=1#z) — routing localizes these, not the TM.
		if ( '/' === $c0 && preg_match( '#^/\S*$#', $value ) ) {
			return true;
		}
		// A bare fragment ("#download") is a reference inside the page, never prose: the id
		// it points at is not translated, so a per-language fragment could not be right.
		if ( '#' === $c0 && preg_match( '/^#\S*$/', $value ) ) {
			return true;
		}
		if ( str_contains( $value, '@' ) && false !== filter_var( $value, FILTER_VALIDATE_EMAIL ) ) {
			return true;
		}
		if ( 'true' === $value || 'false' === $value ) {
			return true;
		}
		// A time zone as a calendar prints it: «(GMT+01:00)», «UTC-3».
		if ( str_contains( $value, 'GMT' ) || str_contains( $value, 'UTC' ) ) {
			return 1 === preg_match( '/^\(?(?:GMT|UTC)(?:\s?[+\x{2212}-]\s?\d{1,2}(?::?\d{2})?)?\)?$/u', $value );
		}
		// Base64 (a plugin's code kept in a field): one token no word is as long as, with capitals and figures in it.
		if ( 1 === preg_match( '#^(?=.*[A-Z])(?=.*[a-z])(?=.*\d)[A-Za-z0-9+/\r\n]{40,}={0,2}$#Ds', $value ) ) {
			return true;
		}
		// An opaque token (a hash or UUID in a custom field) is a machine value. Sixteen hex
		// characters in one token: no word runs that long, while an 8-hex «deadbeef» stays prose.
		if ( strlen( $value ) >= 16 && $this->is_opaque_token( $value ) ) {
			return true;
		}
		return false;
	}

	/**
	 * The two opaque shapes, as bare regex BODIES (no delimiters, no anchors added):
	 * shared with StringMembership::poolWhere(), which excludes already-stored rows
	 * of these shapes from the pool in SQL — one definition, two readers, so the
	 * intake rule and the listing rule cannot drift.
	 */
	public const OPAQUE_HEX_RE  = '^[0-9a-fA-F]{16,}$';
	public const OPAQUE_UUID_RE = '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$';

	/** A single unbroken token that is a long hex digest or a dashed UUID. */
	private function is_opaque_token( string $value ): bool {
		$len = strlen( $value );
		if ( $len >= 16 && $len === strspn( $value, '0123456789abcdefABCDEF' ) ) {
			return true;
		}
		if ( 36 === $len && '-' === $value[8] && '-' === $value[13] && '-' === $value[18] && '-' === $value[23] ) {
			return 1 === preg_match( '/' . self::OPAQUE_UUID_RE . '/', $value );
		}
		return false;
	}
}
