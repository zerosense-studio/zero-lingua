<?php
/**
 * The portable resolver: swaps translatable text on a parsed block (or a bare string) for a target language,
 * using the translation memory. No WP coupling (it ports to the edge).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Blocks\BlockFormats;
use ZeroLingua\Store\TranslationMemory;

final class Resolver {

	private static ?HtmlSanitizer $default_sanitizer = null;

	/**
	 * The attribute a composing format sets on a child it wrote, so the child's own pass leaves it
	 * alone (translateBlock(), BlockFormat::swap()); NoTranslate::markInside() sets it too. No `_zl_`
	 * prefix: drift-check reads that as a meta key to sweep, and this is never stored.
	 */
	public const SERVED_BY_PARENT = 'zlServedByParent';

	/** An injected placeholder token ⟦n⟧ — Hasher's own pattern, not a copy. */
	private const TOKEN_RE = Hasher::TOKEN_RE;

	/** THIS RENDER'S REFUSALS — what the structural layer was offered and declined. */
	private readonly Refused $refused;

	/**
	 * THIS RENDER'S CHOSEN URLS — what a per-language version put on the page, so the
	 * serve-time link pass (Frontend\ServedLinks) leaves it alone. Built here for the
	 * reason `$refused` is: `swapValue()` is the one route a URL version leaves by.
	 */
	private readonly UrlVersions $url_versions;

	/** @var array<string,array<string,true>> lang => skeleton: what translateText() served this request. */
	private array $served = array();

	/** @var array<string,array<string,string>> lang => hash => what translateText() served of it this request (Frontend\PrintedPage, L28505). */
	private array $said = array();

	/** @var array<string,string> template => lang: shortcode strings awaiting post-do_shortcode elision. */
	private array $deferred_elisions = array();

	/** @return array<string,string> hash => what translateText() served of it this request in $lang */
	public function said( string $lang ): array {
		return $this->said[ $lang ] ?? array();
	}

	/** The language this request served $skeleton in as a translation, or null (Store\SavedBack). */
	public function servedAs( string $skeleton ): ?string {
		return array_key_first( array_filter( $this->served, static fn( array $set ): bool => isset( $set[ $skeleton ] ) ) );
	}

	/** Record a translated template whose `[shortcode]` placeholder still needs post-render elision. */
	public function recordDeferredElision( string $template, string $lang = '' ): void {
		if ( '' !== $template ) {
			$this->deferred_elisions[ $template ] = $lang;
		}
	}

	/** @return array<string,string> template => lang */
	public function deferredElisions(): array {
		return $this->deferred_elisions;
	}

	private ?HtmlSanitizer $sanitizer;

	/**
	 * $numbers is OPTIONAL, and which callers get one is a decision, not a default:
	 * the served page (Plugin.php wires it) re-writes a bare figure in the language
	 * being rendered, while `zero_lingua_get_translation()` builds its own Resolver
	 * WITHOUT one, because its contract answers null for «a value that is not
	 * language at all» and a re-formatted number is exactly that.
	 */
	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Hasher $hasher,
		private readonly ?Numbers $numbers = null,
		?HtmlSanitizer $sanitizer = null
	) {
		$this->sanitizer    = $sanitizer;
		$this->refused      = new Refused();
		$this->url_versions = new UrlVersions();
	}

	/** Host adapter registered once at bootstrap (e.g. WordPressHtmlSanitizer in Plugin::boot()). */
	public static function setDefaultSanitizer( ?HtmlSanitizer $sanitizer ): void {
		self::$default_sanitizer = $sanitizer;
	}

	private static function defaultSanitizer(): HtmlSanitizer {
		return self::$default_sanitizer ??= new PlainHtmlSanitizer();
	}

	private function sanitizer(): HtmlSanitizer {
		return $this->sanitizer ?? self::defaultSanitizer();
	}

	/**
	 * «I looked at this value and the page will serve it as source»: the one door into this render's refusal set
	 * (Translate\Refused), called instead of translateText(), never as well.
	 */
	public function refuse( string $value ): void {
		$this->refused->note( $value, (string) ( $this->extractor->unit( $value )['hash'] ?? '' ) );
	}

	/** Was this text refused on this render? For what says the page again after it (Seo\JsonLd). */
	public function wasRefused( string $value ): bool {
		return ! $this->refused->isEmpty() && $this->refused->hasHash( (string) ( $this->extractor->unit( $value )['hash'] ?? '' ) );
	}

	/** This render's refusals, for the one reader that has to skip them. */
	public function refused(): Refused {
		return $this->refused;
	}

	/** The URLs this render's per-language versions served, for the link pass to leave. */
	public function urlVersions(): UrlVersions {
		return $this->url_versions;
	}

	/**
	 * Is this block name owned by a registered format? The render adapter asks before it does anything at all, so
	 * a block nobody claims costs one array lookup and nothing else.
	 *
	 * @param BlockFormats|null $formats The registry of the post body being served (BlockFormats::forBody()),
	 *                                   or null for the site's.
	 */
	public function handles( string $block_name, ?BlockFormats $formats = null ): bool {
		return ( $formats ?? $this->extractor->formats() )->handles( $block_name );
	}

	/** The site's registry — the one a post body's is asked of (BlockFormats::forBody()). */
	public function formats(): BlockFormats {
		return $this->extractor->formats();
	}

	/**
	 * @param array<string,mixed>               $block
	 * @param BlockFormats|null                 $formats  As handles().
	 * @param (callable(string):?string)|null   $slot_for Optional per-hash occurrence slot resolver (`post:<id>:<n>`).
	 * @return array<string,mixed>
	 */
	public function translateBlock( array $block, string $lang, ?BlockFormats $formats = null, ?string $slot = null, ?callable $slot_for = null ): array {
		// Already written by its parent (an Etch paragraph served whole, its children rendered
		// again holding translated text): looking it up again could translate a translation or
		// re-localize a figure. Only claimed blocks carry the marker; it lives for one render.
		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		if ( ! empty( $attrs[ self::SERVED_BY_PARENT ] ) ) {
			return $block;
		}
		$bname  = is_scalar( $block['blockName'] ?? null ) ? (string) $block['blockName'] : '';
		$format = ( $formats ?? $this->extractor->formats() )->format( $bname );
		if ( null === $format ) {
			return $block;
		}
		// A component's strings are its own post's rows, rendered right after this block:
		// announce the post, so the first of them to miss primes it whole
		// (TranslationMemory::expectPosts()) instead of one query per string.
		$this->tm->primer()->expectPosts( $format->refs( $block )['posts'] );
		return $format->swap(
			$block,
			// $refused: the format says «I looked at this and am not asking» (refuse()); always null.
			// $openers (out): which source tag each served tag was dressed in, for a format that cuts
			// the served string back (EtchFormat::swapParagraph). A three-argument format never sees it.
			function ( string $value, bool $is_url = false, bool $refused = false, ?array &$openers = null, ?array &$links = null ) use ( $lang, $slot, $slot_for ): ?string {
				$openers = null;
				$links   = null;
				if ( $refused ) {
					$this->refuse( $value );
					return null;
				}
				return $this->swapValue( $value, $is_url, $lang, $is_url ? null : $slot, $openers, $links, $is_url ? null : $slot_for );
			},
			// A format that knows several lookups are about to follow (an Etch paragraph
			// whose composed row missed: its runs' own pass) asks for them in one read.
			// Formats that do not take it (the interface's two arguments) never see it.
			fn( array $values ) => $this->primeTexts( $values, $lang, false, null !== $slot && '' !== $slot ? array_fill_keys( array_filter( $values, 'is_string' ), array( $slot ) ) : array() )
		);
	}

	/**
	 * The posts a piece of block markup pulls in (an Etch component, a synced pattern), read off its comment
	 * delimiters before anything renders, so they ride the page's one read (Render\RenderAdapter).
	 *
	 * @return int[] post ids, each once, in the order the markup names them
	 */
	public function postRefsIn( string $markup ): array {
		if ( ! str_contains( $markup, '"ref"' ) || ! preg_match_all( '/<!--\s+wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s+(\{.*?\})\s+\/?-->/s', $markup, $openers, PREG_SET_ORDER ) ) {
			return array();
		}
		$ids = array();
		foreach ( $openers as $opener ) {
			if ( ! str_contains( $opener[3], '"ref"' ) ) {
				continue;
			}
			// The block parser's own naming: an opener with no namespace is core's.
			$name   = ( '' === $opener[1] ? 'core/' : $opener[1] ) . $opener[2];
			$format = $this->extractor->formats()->forRefs()->format( $name );
			if ( null === $format ) {
				continue;
			}
			$attrs = json_decode( $opener[3], true );
			if ( ! is_array( $attrs ) ) {
				continue;
			}
			foreach ( $format->refs( array( 'blockName' => $name, 'attrs' => $attrs ) )['posts'] as $id ) {
				$ids[ (int) $id ] = true;
			}
		}
		return array_keys( $ids );
	}

	/**
	 * A classic body (one nameless block, the whole body in `innerContent[0]`): the same per-unit
	 * swap as the Extractor's discovery (ClassicContent::spans), through swapValue. innerHTML is
	 * kept in step for later readers.
	 *
	 * @param array<string,mixed>             $block
	 * @param (callable(string):?string)|null $slot_for
	 * @return array<string,mixed>
	 */
	public function translateClassic( array $block, string $lang, ?string $slot = null, ?callable $slot_for = null ): array {
		$chunks  = isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ? $block['innerContent'] : array();
		$touched = false;
		foreach ( $chunks as $i => $chunk ) {
			if ( ! is_string( $chunk ) ) {
				continue;
			}
			$swapped = ClassicContent::swap( $chunk, function ( string $value ) use ( $lang, $slot, $slot_for ): ?string {
				$o = null;
				$l = null;
				return $this->swapValue( $value, false, $lang, $slot, $o, $l, $slot_for );
			} );
			if ( $swapped !== $chunk ) {
				$chunks[ $i ] = $swapped;
				$touched      = true;
			}
		}
		if ( $touched ) {
			$block['innerContent'] = $chunks;
			$block['innerHTML']    = implode( '', array_filter( $chunks, 'is_string' ) );
		}
		return $block;
	}

	/**
	 * The one route a block format has to a translated string, so no format can skip a guard
	 * (isSafeHref(): a poisoned row turning a link into `javascript:`). Null keeps the source.
	 *
	 * @param array<int,int>|null             $openers
	 * @param array<int,string>|null          $links
	 * @param (callable(string):?string)|null $slot_for
	 */
	private function swapValue( string $value, bool $is_url, string $lang, ?string $slot = null, ?array &$openers = null, ?array &$links = null, ?callable $slot_for = null ): ?string {
		if ( ! $is_url && null !== $slot_for ) {
			$unit = $this->extractor->unit( $value );
			if ( null !== $unit ) {
				$slot = $slot_for( (string) $unit['hash'] ) ?? $slot;
			}
		}
		// allow_external_url: an external href can carry a per-language override.
		$swapped = $this->translateText( $value, $lang, false, $is_url, $is_url ? null : $slot, false, $openers, $links );
		if ( null === $swapped ) {
			return null;
		}
		// Scheme-allowlist the translated href, and treat an override identical to source as
		// no override so «copy original» + Save never shuts off automatic link localization.
		if ( $is_url && ( ! self::isSafeHref( $swapped, $this->sanitizer() ) || trim( $swapped ) === trim( $value ) ) ) {
			return null;
		}
		// A URL somebody chose for this language: the link pass must not re-point it.
		// Noted AFTER the allowlist — a refused value is not served, so it is not chosen.
		if ( $is_url ) {
			$this->url_versions->note( $swapped );
		}
		return $swapped;
	}

	/**
	 * Will translateText( $value, $lang ) answer without a query? True for a value that is no
	 * unit (nothing to look up) and for one already primed or cached.
	 */
	public function answersWithoutQuery( string $value, string $lang ): bool {
		$unit = '' !== $value ? $this->extractor->unit( $value ) : null;
		return null === $unit || $this->tm->primer()->answersWithoutQuery( (string) $unit['hash'], $lang );
	}

	/**
	 * Ask for many texts in one read: each value's unit primed for $lang in one IN(), under the key
	 * translateText() asks, so the calls that follow are memo hits (Seo\JsonLd).
	 *
	 * @param string[]               $values
	 * @param array<string,string[]> $slots
	 */
	public function primeTexts( array $values, string $lang, bool $allow_external_url = false, array $slots = array() ): void {
		$hashes       = array();
		$skeletons    = array();
		$slot_by_hash = array();
		foreach ( $values as $value ) {
			$unit = is_string( $value ) && '' !== $value ? $this->extractor->unit( $value, $allow_external_url ) : null;
			if ( null !== $unit ) {
				$h           = (string) $unit['hash'];
				$hashes[]    = $h;
				$skeletons[] = (string) $unit['skeleton'];
				if ( isset( $slots[ $value ] ) ) {
					$slot_by_hash[ $h ] = array_merge( $slot_by_hash[ $h ] ?? array(), $slots[ $value ] );
				}
			}
		}
		if ( array() !== $hashes ) {
			$this->tm->primer()->prime( $hashes, $lang, $skeletons, $slot_by_hash );
		}
	}

	/**
	 * Translate a single raw value, or null to keep the original. $raw surfaces drafts (preview);
	 * $allow_external_url lets a link field carry a per-language URL. $plain: the sink escapes
	 * (Etch dynamic data), so when the source has no markup the translation is forced to plain text
	 * (tags stripped, entities decoded once) instead of double-encoded; a source with markup keeps kses.
	 *
	 * @param array<int,int>|null    $openers
	 * @param array<int,string>|null $links
	 */
	public function translateText( string $value, string $lang, bool $raw = false, bool $allow_external_url = false, ?string $slot = null, bool $plain = false, ?array &$openers = null, ?array &$links = null ): ?string {
		$openers = null;
		$links   = null;
		$unit = $this->extractor->unit( $value, $allow_external_url );
		if ( null === $unit ) {
			// Not language, but possibly a figure: the one place a bare number reaches (no row, no
			// panel). Numbers speaks only on the way out; a URL slot is never a figure.
			if ( null !== $this->numbers && ! $allow_external_url ) {
				return $this->numbers->localize( $value, $lang );
			}
			return null;
		}
		// A translation already served is not a source: a later seam (Woo's do_blocks on the
		// short description, an SEO output filter) would serve another source's translation.
		if ( isset( $this->served[ $lang ][ $unit['skeleton'] ] ) ) {
			return null;
		}
		// $slot is the declared place this text came from; anonymous surfaces pass nothing and
		// get the default. The row rides with its `mark_order` (PLAN-DEUDA D60) in the same cache entry.
		$row                 = $this->tm->reader()->translateRow( $unit['hash'], $lang, $raw ? false : null, $slot, (string) $unit['skeleton'] );
		$translated_skeleton = $row['text'] ?? null;
		if ( null !== $translated_skeleton && ! $allow_external_url && $this->tm->reader()->keptInOriginal( $slot, (string) $unit['hash'] ) ) {
			$this->refused->note( $value, (string) $unit['hash'] );
			return null;
		}
		if ( null === $translated_skeleton ) {
			// Nothing stored, but the value may be a figure with a unit (`3.074 h`): Numbers serves
			// the figure right and the unit as written; anything else comes back null.
			$figures = ( null !== $this->numbers && ! $allow_external_url ) ? $this->numbers->localize( $value, $lang ) : null;
			// …and the paragraph's links still go where a person said in this language: a destination
			// is a fact about the link, served while the words are the source's (not when locked).
			// A caller tells this from a translation by $openers, which only a translation sets.
			if ( ! $allow_external_url ) {
				$linked = $this->withLinkVersions( $figures ?? $value, (string) $unit['hash'], $lang, $links );
				if ( null !== $linked ) {
					return $linked;
				}
			}
			return $figures;
		}
		$reinjected = $this->reinjectSafely( $translated_skeleton, $unit['placeholders'], $allow_external_url, false, (string) $unit['skeleton'], InlineHtml::parseOrder( $row['order'] ?? null ), $openers, $allow_external_url ? array() : $this->linkVersionsOf( (string) $unit['hash'], (string) $unit['skeleton'], $lang, ! $raw ), $links, $lang );
		if ( null === $reinjected ) {
			$openers = null;
			$links   = null;
			return null;
		}
		if ( $translated_skeleton !== $unit['skeleton'] && ! $allow_external_url ) {
			// A link is not prose, and swapValue() may still refuse the href it gets.
			$this->served[ $lang ][ $translated_skeleton ] = true;
			$this->said[ $lang ][ $unit['hash'] ]          = $translated_skeleton;
		}
		if ( $plain && false === strpos( $value, '<' ) ) {
			// The source holds no tag, so neither may the translation. Strip first, then
			// decode ONCE: decoding before stripping would let `&lt;script&gt;` become a
			// real element again, which is the trap this order exists to avoid.
			$reinjected = html_entity_decode( $this->sanitizer()->stripAllTags( $reinjected ), ENT_QUOTES, 'UTF-8' );
		}
		return self::restoreOuterWhitespace( $value, $reinjected, InlineHtml::OWN_EDGES === ( $row['order'] ?? null ) ? $translated_skeleton : null );
	}

	/**
	 * translateText()'s tail for a row the caller has ALREADY READ — a string registered
	 * under a group (`zero_lingua_text( $text, $group )`), whose row stands alone under its
	 * group's context and is read by Frontend\TextGate in one query per language rather
	 * than through translateRow(). Same unit, same tail (reinjectSafely: the source's tags,
	 * the sanitizer, inert placeholders), same outer whitespace; only the lookup differs.
	 *
	 * @param array{skeleton:string,placeholders:array<int,string>,hash:string} $unit Extractor::unit( $value )
	 */
	public function translateStored( string $value, array $unit, string $translated_skeleton, ?string $order = null, string $lang = '' ): ?string {
		$reinjected = $this->reinjectSafely( $translated_skeleton, (array) $unit['placeholders'], false, false, (string) $unit['skeleton'], InlineHtml::parseOrder( $order ), lang: $lang );
		return null === $reinjected ? null : self::restoreOuterWhitespace( $value, $reinjected, InlineHtml::OWN_EDGES === $order ? $translated_skeleton : null );
	}

	/**
	 * The tail every served translation passes, in order, or null (serve the source): dress it in the
	 * source's current tags (InlineHtml::withSourceTags()); sanitize the skeleton (expressions are inert
	 * ⟦n⟧ here; hrefs have isSafeHref); refuse any expression that could leave its token's HTML region
	 * once reinjected (placeholdersAreInert(): re-sanitizing would mangle `&&`); reinject or nothing.
	 *
	 * @param array<int,string>      $placeholders
	 * @param int[]|null             $order
	 * @param array<int,int>|null    $openers
	 * @param array<int,string>      $links
	 * @param array<int,string>|null $linked
	 */
	private function reinjectSafely( string $translated_skeleton, array $placeholders, bool $allow_external_url = false, bool $tags_allowed = false, ?string $source_skeleton = null, ?array $order = null, ?array &$openers = null, array $links = array(), ?array &$linked = null, string $lang = '' ): ?string {
		$openers = null;
		$linked  = null;
		if ( null !== $source_skeleton && str_contains( $source_skeleton, '<' ) ) {
			$translated_skeleton = InlineHtml::withSourceTags( $source_skeleton, $translated_skeleton, $order, $openers );
			if ( null === $translated_skeleton ) {
				return null;
			}
			// A mark around a few words: what the source's marked element holds goes back inside the
			// translation's (InlineHtml::keepWritten()), before the guards judge the served bytes.
			// The openers handed on are the served string's.
			if ( null !== $openers ) {
				$kept_openers        = null;
				$translated_skeleton = InlineHtml::keepWritten( $source_skeleton, $translated_skeleton, $openers, $kept_openers );
				$openers             = $kept_openers;
				// A paragraph link's destination in this language, swapped here only: after the source's
				// tags, before the sanitizer, each link found by its source tag ($openers, PLAN-DEUDA D60), never position.
				if ( array() !== $links && null !== $openers ) {
					$served              = array();
					$translated_skeleton = InlineHtml::withHrefs( $translated_skeleton, $openers, $links, $served );
					$linked              = array() === $served ? null : $served;
					foreach ( $served as $url ) {
						// The link pass must not re-point it: the person's choice wins (UrlVersions).
						$this->url_versions->note( $url );
					}
				}
			}
		}
		if ( ! $allow_external_url ) {
			$translated_skeleton = $this->sanitizer()->sanitizeHtml( $translated_skeleton );
		}
		if ( ! self::placeholdersAreInert( $translated_skeleton, $placeholders, $allow_external_url, $tags_allowed ) ) {
			return null;
		}
		$deferred = false;
		if ( ! $allow_external_url && array() !== $placeholders ) {
			$translated_skeleton = Elision::prepareSkeleton( $translated_skeleton, $placeholders, $lang );
			$deferred            = Elision::needsDeferredShortcode( $translated_skeleton, $placeholders, $lang );
		}
		$out = $this->hasher->reinject( $translated_skeleton, $placeholders );
		if ( null !== $out && $deferred ) {
			$this->recordDeferredElision( trim( $out ), $lang );
		}
		return $out;
	}

	/**
	 * The HTML seam's one route to a translated string (rung 5).
	 *
	 * @param array{skeleton:string,placeholders:array<int,string>,hash:string} $unit
	 */
	public function translateUnit( string $translated_skeleton, array $unit, bool $plain = false, ?string $order = null, ?string $lang = null ): ?string {
		// $tags_allowed: the M identity's placeholders ARE the run's interior tags —
		// see placeholdersAreInert(), which allows one whole tag in a text position and
		// nowhere else. $order is the row's `mark_order` (PLAN-DEUDA D60), read with its text.
		// $lang, when the seam names it, brings the paragraph's link destinations for that
		// language (linkVersionsOf) — a V identity IS the paragraph's row, tags as bytes.
		$openers    = null;
		$links      = ( null === $lang || $plain ) ? array() : $this->linkVersionsOf( (string) ( $unit['hash'] ?? '' ), (string) $unit['skeleton'], $lang, true );
		$reinjected = $this->reinjectSafely( $translated_skeleton, (array) $unit['placeholders'], false, true, (string) $unit['skeleton'], InlineHtml::parseOrder( $order ), $openers, $links, lang: $lang ?? '' );
		if ( null === $reinjected ) {
			return null;
		}
		return $plain ? html_entity_decode( $this->sanitizer()->stripAllTags( $reinjected ), ENT_QUOTES, 'UTF-8' ) : $reinjected;
	}

	/**
	 * Put the source's leading/trailing whitespace back around a translated string (unit() trims,
	 * but «Built byZerø Sense» would glue in the DOM), except a composed piece with its own edges
	 * ($own: what the translator wrote around a mark is served). Static, so it is testable without a DB.
	 */
	private static function restoreOuterWhitespace( string $source, string $translated, ?string $own = null ): string {
		if ( null !== $own ) {
			$source     = $own;
			$translated = trim( $translated );
		} elseif ( '' === $source || ( $source[0] > ' ' && $source[ strlen( $source ) - 1 ] > ' ' ) ) {
			return $translated;
		}
		$lead  = substr( $source, 0, strlen( $source ) - strlen( ltrim( $source ) ) );
		$trail = substr( $source, strlen( rtrim( $source ) ) );
		return $lead . $translated . $trail;
	}

	/**
	 * Defense-in-depth on served translated HTML: strip script-execution vectors with the host
	 * sanitizer (WordPress kses by default, filterable via `zero_lingua_translation_allowed_html`).
	 */
	public static function sanitizeHtml( string $html, ?HtmlSanitizer $sanitizer = null ): string {
		return ( $sanitizer ?? self::defaultSanitizer() )->sanitizeHtml( $html );
	}

	/**
	 * The sanitizer's list with `translate` allowed on every tag, when the string may carry a mark
	 * (NoTranslate::mentioned()); otherwise unchanged.
	 *
	 * @param array<string,mixed> $allowed
	 * @return array<string,mixed>
	 */
	public static function allowedFor( string $html, array $allowed ): array {
		if ( ! NoTranslate::mentioned( $html ) ) {
			return $allowed;
		}
		foreach ( $allowed as $tag => $attributes ) {
			if ( is_array( $attributes ) ) {
				$attributes['translate'] = true;
				$allowed[ $tag ]         = $attributes;
			}
		}
		return $allowed;
	}

	/**
	 * Does $text carry nothing wp_kses would act on — no tag delimiter, no entity, no control character or
	 * backslash-zero run that wp_kses_no_null() strips?
	 */
	public static function nothingForKses( string $text ): bool {
		return strlen( $text ) === strcspn( $text, "<>&\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0B\x0C\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F" );
	}

	/**
	 * Can every original expression be spliced back into $skeleton without changing the parse sanitizeHtml()
	 * approved?
	 *
	 * @param array<int,string> $placeholders
	 */
	private static function placeholdersAreInert( string $skeleton, array $placeholders, bool $whole_value_is_attribute = false, bool $tags_allowed = false ): bool {
		if ( array() === $placeholders ) {
			return true;
		}
		if ( ! preg_match_all( self::TOKEN_RE, $skeleton, $matches, PREG_OFFSET_CAPTURE ) ) {
			return true;
		}
		$in_tag = false;
		$cursor = 0;
		foreach ( $matches[0] as $i => $match ) {
			$offset = (int) $match[1];
			$in_tag = self::tagStateAfter( substr( $skeleton, $cursor, $offset - $cursor ), $in_tag );
			$cursor = $offset + strlen( (string) $match[0] );

			$expression = $placeholders[ (int) $matches[1][ $i ][0] ] ?? '';
			// The HTML seam's placeholders are tags: one whole tag back in a text position is the M
			// identity's design, re-read from the page at splice time so a translation cannot supply
			// it. Never in an attribute position, where the same bytes would break out.
			if ( $tags_allowed && ! $in_tag && ! $whole_value_is_attribute && self::isWholeTag( $expression ) ) {
				continue;
			}
			$forbidden = ( $in_tag || $whole_value_is_attribute ) ? '"<>' : '<';
			if ( strcspn( $expression, $forbidden ) !== strlen( $expression ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Exactly one HTML tag and nothing else: an opener or closer whose name starts with a letter,
	 * no second `<` or `>`, so it can put back one element boundary and smuggle no second.
	 */
	private static function isWholeTag( string $value ): bool {
		return 1 === preg_match( '/^<\/?[a-zA-Z][^<>]*>$/s', $value );
	}

	/**
	 * Whether we are inside a tag after walking $chunk, having entered it $in_tag.
	 * Only the last '<' / '>' in the chunk can decide, so no character loop.
	 */
	private static function tagStateAfter( string $chunk, bool $in_tag ): bool {
		$open  = strrpos( $chunk, '<' );
		$close = strrpos( $chunk, '>' );
		if ( false === $open && false === $close ) {
			return $in_tag;
		}
		if ( false === $close ) {
			return true;
		}
		if ( false === $open ) {
			return false;
		}
		return $open > $close;
	}

	/**
	 * A paragraph served as its source with its links pointed where a person chose for this language, or null when
	 * none has a destination. For a miss: translateText(), EtchFormat's runs, Seam\HtmlSeam.
	 *
	 * @param array<int,string>|null $links out: mark => the href as served
	 */
	public function withLinkVersions( string $html, string $hash, string $lang, ?array &$links = null ): ?string {
		$links    = null;
		$versions = $this->linkVersionsOf( $hash, $html, $lang, true );
		if ( array() === $versions ) {
			return null;
		}
		$served = array();
		$out    = InlineHtml::withHrefs( $html, null, $versions, $served );
		if ( array() === $served ) {
			return null;
		}
		foreach ( $served as $url ) {
			$this->url_versions->note( $url );
		}
		$links = $served;
		return $out;
	}

	/**
	 * The destinations this paragraph's links carry in this language that may be served (mark => URL).
	 *
	 * @return array<int,string>
	 */
	private function linkVersionsOf( string $hash, string $skeleton, string $lang, bool $approved_only ): array {
		if ( '' === $hash || '' === $lang || false === stripos( $skeleton, '<a' ) ) {
			return array();
		}
		$out = array();
		foreach ( $this->tm->gates()->linkVersions( $hash, $lang, $approved_only ) as $mark => $url ) {
			if ( self::isServableLinkVersion( $url, $this->sanitizer() ) ) {
				$out[ (int) $mark ] = trim( $url );
			}
		}
		return $out;
	}

	/** May this value be served as a paragraph link's destination? */
	public static function isServableLinkVersion( string $url, ?HtmlSanitizer $sanitizer = null ): bool {
		$url = trim( $url );
		return '' !== $url
			&& strlen( $url ) <= TranslationMemory::LINK_URL_MAX
			&& TranslationWrite::isDestination( $url )
			&& 1 !== preg_match( '/[\x00-\x1f\x7f"<>{}\[\]`]|\x{27E6}|\x{27E7}/u', $url )
			&& self::isSafeHref( $url, $sanitizer );
	}

	/**
	 * Scheme-allowlist a translated href before it is written back onto a block: no scheme
	 * (relative, #, ?, //host) is allowed; an explicit one only if in the sanitizer's allowlist.
	 * Whitespace, control chars and entities are normalised out first ("java\tscript:", "&#106;").
	 */
	public static function isSafeHref( string $url, ?HtmlSanitizer $sanitizer = null ): bool {
		$url = trim( $url );
		if ( '' === $url ) {
			return true;
		}
		// Decode with the HTML5 table (not just HTML4) so browser-only named refs
		// like &colon; &Tab; &NewLine; — which the browser resolves to ':'/ws and the
		// HTML4 decoder leaves intact — can't smuggle a scheme past the check.
		$probe = preg_replace( '/[\s\x00-\x1f]+/', '', html_entity_decode( $url, ENT_QUOTES | ENT_HTML5 ) );
		if ( ! is_string( $probe ) || ! preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $probe, $m ) ) {
			return true; // No scheme → relative / anchor / query / protocol-relative.
		}
		$allowed = ( $sanitizer ?? self::defaultSanitizer() )->allowedProtocols();
		return in_array( strtolower( $m[1] ), $allowed, true );
	}
}
