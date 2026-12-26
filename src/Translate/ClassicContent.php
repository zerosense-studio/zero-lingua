<?php
/**
 * Classic content (a body that is not blocks) cut into the units a reader sees (L9183): the inner HTML of each
 * block-level element, inline tags included, or a blank line where there are no tags (L23170).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

final class ClassicContent {

	/** Tags whose inner HTML is one unit each — the set GutenbergFormat targets for core blocks. */
	private const UNIT_TAGS = 'p|h[1-6]|li|blockquote|figcaption|caption|td|th|dt|dd|summary';

	/** O(1) lookup set mirroring UNIT_TAGS (`h[1-6]` expanded). */
	private const UNIT_TAG_SET = array(
		'p' => true, 'h1' => true, 'h2' => true, 'h3' => true, 'h4' => true, 'h5' => true, 'h6' => true,
		'li' => true, 'blockquote' => true, 'figcaption' => true, 'caption' => true,
		'td' => true, 'th' => true, 'dt' => true, 'dd' => true, 'summary' => true,
	);

	/** Block-level tags that only break a run of text; they are never a unit themselves. */
	private const BREAK_TAGS = 'ul|ol|table|thead|tbody|tfoot|tr|div|section|article|aside|header|footer|nav|figure|details|address|hr|form|fieldset|main';

	/** Regions never read: executable, preformatted, or not for a reader. */
	private const OPAQUE_TAGS = 'script|style|pre|code|textarea|svg';

	/**
	 * The boundary tags as a flat list (`h[1-6]` expanded).
	 *
	 * @return string[]
	 */
	public static function boundaryTags(): array {
		$out = array();
		foreach ( array( self::UNIT_TAGS, self::BREAK_TAGS ) as $set ) {
			foreach ( explode( '|', $set ) as $tag ) {
				if ( 'h[1-6]' === $tag ) {
					array_push( $out, 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' );
					continue;
				}
				$out[] = $tag;
			}
		}
		return $out;
	}

	/**
	 * The UNIT tags alone — the block-level elements whose inner HTML is one unit — without the break tags.
	 *
	 * @return string[]
	 */
	public static function unitTags(): array {
		return array_keys( self::UNIT_TAG_SET );
	}

	/** O(1) membership test for a lowercase tag name against UNIT_TAGS. */
	public static function isUnitTag( string $tag ): bool {
		return isset( self::UNIT_TAG_SET[ $tag ] );
	}

	/**
	 * The regions never read, as a flat list — same reason as boundaryTags().
	 *
	 * @return string[]
	 */
	public static function opaqueTags(): array {
		return explode( '|', self::OPAQUE_TAGS );
	}

	/**
	 * Every displayable span of one raw classic body: [offset, length], ascending and disjoint. Empty for a body
	 * with no letters, which is what the whitespace chunks parse_blocks() emits between real blocks look like.
	 *
	 * @return array<int,array{0:int,1:int}>
	 */
	public static function spans( string $raw ): array {
		if ( '' === trim( $raw ) || ! preg_match( '/\p{L}/u', $raw ) ) {
			return array();
		}
		$masked  = self::opaqueMasked( $raw );
		$refused = self::refused( $masked );
		foreach ( $refused as [ $at, $len ] ) {
			$masked = substr_replace( $masked, str_repeat( ' ', $len ), $at, $len );
		}
		preg_match_all(
			'#</?(?:' . self::UNIT_TAGS . '|' . self::BREAK_TAGS . ')\b[^>]*>|\r?\n[ \t]*\r?\n#i',
			$masked,
			$found,
			PREG_OFFSET_CAPTURE
		);
		// Every cut, as [offset, length]: the boundaries, and each refused element whole.
		$cuts = $refused;
		foreach ( $found[0] as $boundary ) {
			$cuts[] = array( (int) $boundary[1], strlen( (string) $boundary[0] ) );
		}
		if ( array() !== $refused ) {
			usort( $cuts, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		}
		$out    = array();
		$cursor = 0;
		foreach ( $cuts as [ $at, $len ] ) {
			self::push( $masked, $cursor, $at, $out );
			// max(): a blank line read across a refused region's spaces overlaps it.
			$cursor = max( $cursor, $at + $len );
		}
		self::push( $masked, $cursor, strlen( $masked ), $out );
		return $out;
	}

	/**
	 * The body with every region this cutter never reads (OPAQUE_TAGS, comments, what
	 * refused() takes out) blanked at the same length, so offsets found in it map onto $raw.
	 * GutenbergFormat locates a custom HTML block's links in it.
	 */
	public static function masked( string $raw ): string {
		$masked = self::opaqueMasked( $raw );
		foreach ( self::refused( $masked ) as [ $at, $len ] ) {
			$masked = substr_replace( $masked, str_repeat( ' ', $len ), $at, $len );
		}
		return $masked;
	}

	/** OPAQUE_TAGS and comments blanked at the same length. */
	private static function opaqueMasked( string $raw ): string {
		return (string) preg_replace_callback(
			'#<(' . self::OPAQUE_TAGS . ')\b[^>]*>.*?</\1\s*>|<!--.*?-->#is',
			static fn( array $m ): string => str_repeat( ' ', strlen( $m[0] ) ),
			$raw
		);
	}

	/**
	 * The block-level elements a body takes out (translate="no", `notranslate`, `zl-notranslate`:
	 * NoTranslate::says()), as [offset, length] over the masked body; each is a cut, as the seam does.
	 *
	 * @return array<int,array{0:int,1:int}>
	 */
	private static function refused( string $masked ): array {
		if ( ! NoTranslate::mentioned( $masked ) ) {
			return array();
		}
		preg_match_all( '#<(' . self::UNIT_TAGS . '|' . self::BREAK_TAGS . ')\b((?:\s+[^\s=/>]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?)*)\s*/?>#i', $masked, $openers, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		$out  = array();
		$upto = 0;
		foreach ( $openers as $opener ) {
			$at = (int) $opener[0][1];
			if ( $at < $upto || ! self::says( (string) $opener[2][0] ) ) {
				continue;
			}
			$tag = strtolower( (string) $opener[1][0] );
			$end = self::closerEnd( $masked, $tag, $at + strlen( (string) $opener[0][0] ) );
			if ( 'hr' === $tag ) {
				$end = $at + strlen( (string) $opener[0][0] ); // void: the tag alone
			}
			$out[] = array( $at, $end - $at );
			$upto  = $end;
		}
		return $out;
	}

	/** Does this attribute string say `translate="no"` or carry one of the two classes? */
	private static function says( string $attrs ): bool {
		if ( '' === $attrs || false === stripos( $attrs, 'translate' ) ) {
			return false;
		}
		$read = array();
		preg_match_all( '#\s([^\s=/>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?#', $attrs, $pairs, PREG_SET_ORDER );
		foreach ( $pairs as $pair ) {
			$name = strtolower( $pair[1] );
			if ( ( 'translate' === $name || 'class' === $name ) && ! isset( $read[ $name ] ) ) {
				$read[ $name ] = html_entity_decode( ( $pair[2] ?? '' ) . ( $pair[3] ?? '' ) . ( $pair[4] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		return NoTranslate::says( $read['translate'] ?? null, $read['class'] ?? null );
	}

	/**
	 * The elements whose closer HTML lets an author leave out, among this cutter's tags: tag =>
	 * [the container whose nesting is counted, the openers that end it at the container's own
	 * level, the closers that end it there]. A paragraph is apart (closerEnd()).
	 */
	private const OPTIONAL_CLOSER = array(
		'li'      => array( 'ul|ol|menu', 'li', 'ul|ol|menu' ),
		'dt'      => array( 'dl', 'dt|dd', 'dl' ),
		'dd'      => array( 'dl', 'dt|dd', 'dl' ),
		'tr'      => array( 'table', 'tr|thead|tbody|tfoot', 'table|thead|tbody|tfoot' ),
		'td'      => array( 'table', 'td|th|tr|thead|tbody|tfoot', 'table|thead|tbody|tfoot|tr' ),
		'th'      => array( 'table', 'td|th|tr|thead|tbody|tfoot', 'table|thead|tbody|tfoot|tr' ),
		'thead'   => array( 'table', 'thead|tbody|tfoot', 'table' ),
		'tbody'   => array( 'table', 'thead|tbody|tfoot', 'table' ),
		'tfoot'   => array( 'table', 'thead|tbody|tfoot', 'table' ),
		'caption' => array( 'table', 'colgroup|thead|tbody|tfoot|tr', 'table' ),
	);

	/**
	 * Where the element opened before $from ends: past its `</tag>`, or the body's end, or for
	 * an optional-closer element where the page would end it (a hand-typed `<p class="notranslate">`
	 * refuses only that paragraph): a `<p>` at a blank line or the next block tag; a list item,
	 * term, row, cell or section at the next sibling or its container's closer, counting nesting.
	 */
	private static function closerEnd( string $masked, string $tag, int $from ): int {
		if ( 'p' === $tag ) {
			if ( ! preg_match( '#<(/?)(' . self::UNIT_TAGS . '|' . self::BREAK_TAGS . ')\b[^>]*>|\r?\n[ \t]*\r?\n#i', $masked, $next, PREG_OFFSET_CAPTURE, $from ) ) {
				return strlen( $masked );
			}
			$closes = '/' === ( $next[1][0] ?? '' ) && 'p' === strtolower( (string) ( $next[2][0] ?? '' ) );
			return (int) $next[0][1] + ( $closes ? strlen( (string) $next[0][0] ) : 0 );
		}
		if ( isset( self::OPTIONAL_CLOSER[ $tag ] ) ) {
			[ $container, $siblings, $closers ] = self::OPTIONAL_CLOSER[ $tag ];
			preg_match_all( '#<(/?)(' . $tag . '|' . $container . '|' . $siblings . '|' . $closers . ')\b[^>]*>#i', $masked, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, $from );
			$depth = 0;
			foreach ( $tags as $found ) {
				$closing = '/' === $found[1][0];
				$name    = strtolower( (string) $found[2][0] );
				if ( 1 === preg_match( '#^(?:' . $container . ')$#', $name ) ) {
					if ( ! $closing ) {
						++$depth;
						continue;
					}
					if ( $depth > 0 ) {
						--$depth;
						continue;
					}
				}
				if ( $depth > 0 ) {
					continue;
				}
				if ( $closing && $name === $tag ) {
					return (int) $found[0][1] + strlen( (string) $found[0][0] );
				}
				if ( ( ! $closing && 1 === preg_match( '#^(?:' . $siblings . ')$#', $name ) ) || ( $closing && 1 === preg_match( '#^(?:' . $closers . ')$#', $name ) ) ) {
					return (int) $found[0][1];
				}
			}
			return strlen( $masked );
		}
		preg_match_all( '#<(/?)' . $tag . '\b[^>]*>#i', $masked, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, $from );
		$depth = 0;
		foreach ( $tags as $found ) {
			if ( '' === $found[1][0] ) {
				if ( ! str_ends_with( (string) $found[0][0], '/>' ) ) {
					++$depth;
				}
				continue;
			}
			if ( 0 === $depth ) {
				return (int) $found[0][1] + strlen( (string) $found[0][0] );
			}
			--$depth;
		}
		return strlen( $masked );
	}

	/**
	 * Splice translations into a raw body, descending so no offset moves before it
	 * is reached. $translate answers null (or the same string) to keep the source.
	 *
	 * @param callable(string):(string|null) $translate
	 */
	public static function swap( string $raw, callable $translate ): string {
		$spans = self::spans( $raw );
		$subs  = array();
		foreach ( $spans as $i => [ $at, $len ] ) {
			$value      = substr( $raw, $at, $len );
			$subs[ $i ] = array( $value, $translate( $value ) );
		}
		for ( $i = count( $spans ) - 1; $i >= 0; $i-- ) {
			[ $value, $swapped ] = $subs[ $i ];
			if ( is_string( $swapped ) && $swapped !== $value ) {
				$raw = substr_replace( $raw, $swapped, $spans[ $i ][0], $spans[ $i ][1] );
			}
		}
		return $raw;
	}

	/**
	 * Post types whose `post_excerpt` is a DESCRIPTION for the admin, not an excerpt
	 * a reader sees: a synced pattern / Etch component (`wp_block` — Etch writes the
	 * component's description there), block templates and parts, a Bricks template.
	 * Collected, a component's description would be an owned string of every page that
	 * uses the component, counted and rendered nowhere.
	 */
	private const DESCRIPTION_TYPES = array( 'wp_block', 'wp_template', 'wp_template_part', 'bricks_template' );

	/**
	 * Is this post's `post_excerpt` something a reader sees? The mirror halves
	 * (Collector, Status) ask this before owning it, so they cannot disagree.
	 */
	public static function excerptIsContent( object $post ): bool {
		$type = isset( $post->post_type ) && is_string( $post->post_type ) ? $post->post_type : '';
		if ( '' === $type || in_array( $type, self::DESCRIPTION_TYPES, true ) ) {
			return false;
		}
		// Off-WP (the pure unit suite) there is nothing to ask; on WP, a type that
		// never shows an excerpt has no reader for it.
		return ! function_exists( 'post_type_supports' ) || post_type_supports( $type, 'excerpt' );
	}

	/**
	 * @param array<int,array{0:int,1:int}> $out
	 */
	private static function push( string $masked, int $from, int $to, array &$out ): void {
		if ( $to <= $from ) {
			return;
		}
		$piece   = substr( $masked, $from, $to - $from );
		$trimmed = trim( $piece );
		if ( '' === $trimmed || ! preg_match( '/\p{L}/u', self::withoutTags( $trimmed ) ) ) {
			return;
		}
		// A paragraph that is ONE shortcode tag is not prose, whatever its
		// attributes say (`[contact-form-7 title="Contact"]`). An enclosing one
		// (`[caption]…[/caption]`) wraps words a reader sees, so it stays a unit.
		if ( preg_match( '/^\[[a-zA-Z_][\w-]*(?:\s[^\]]*)?\/?\]$/', $trimmed ) ) {
			return;
		}
		$lead  = strlen( $piece ) - strlen( ltrim( $piece ) );
		$out[] = array( $from + $lead, strlen( $trimmed ) );
	}

	/** Tags out, so «letters» means letters a reader sees — no WordPress dependency, as with the Hasher. */
	private static function withoutTags( string $html ): string {
		return (string) preg_replace( '/<[^>]*>/', '', $html );
	}
}
