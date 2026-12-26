<?php
/**
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

/**
 * The inline structure of a block's own HTML, and the clamp that keeps a translation from changing
 * it (L4718): same tags, same attributes, only the text varies; reopening needs an authoring gate,
 * a review warning and a walker for variable structure. Open: omitting tags, human-only with the
 * `$subset` flag (L13979; serve time always tolerant), and the same tags in another order for every
 * writer, nesting kept (PLAN-DEUDA D60, L16708), so readers follow each tag to its source tag, never by position.
 */
final class InlineHtml {

	/** Any tag (`<strong>`, `</a>`, `<br/>`), ATTRIBUTE-AWARE: quoted values may carry `>`, and this reads them as values. */
	private const TAG_RE = '/<\/?[a-zA-Z][a-zA-Z0-9]*(?:\s+[^\s=\/>]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?)*\s*\/?>/';

	/**
	 * Names that never close. Mirrors `Seam\Segmenter::VOID` (private there, and
	 * that class is the seam's, not this rail's); a void tag in a source is not
	 * paired, so omitting or keeping it is judged on its own.
	 */
	private const VOID = array(
		'area' => true, 'base' => true, 'br' => true, 'col' => true, 'embed' => true, 'hr' => true,
		'img' => true, 'input' => true, 'link' => true, 'meta' => true, 'source' => true, 'track' => true, 'wbr' => true,
	);

	/**
	 * The inline elements whose attributes are not part of a unit's identity (identityForm(),
	 * Hasher::hash(); L14678): Etch's phrasing set plus the editors' text-level elements and br/wbr,
	 * whose attributes are presentation, machine values, or their own rows. Out: embedded and
	 * interactive content (what they show or do is an attribute), and every block-level or unknown name.
	 */
	private const IDENTITY_INLINE = array(
		'a'      => true,
		'abbr'   => true,
		'b'      => true,
		'bdi'    => true,
		'bdo'    => true,
		'br'     => true,
		'cite'   => true,
		'code'   => true,
		'data'   => true,
		'del'    => true,
		'dfn'    => true,
		'em'     => true,
		'i'      => true,
		'ins'    => true,
		'kbd'    => true,
		'mark'   => true,
		'q'      => true,
		's'      => true,
		'samp'   => true,
		'small'  => true,
		'span'   => true,
		'strong' => true,
		'sub'    => true,
		'sup'    => true,
		'time'   => true,
		'u'      => true,
		'var'    => true,
		'wbr'    => true,
	);

	/**
	 * One opening tag, strictly: a name, at least one attribute, nothing else. Stricter than TAG_RE,
	 * so every tag this rewrites is one TAG_RE reads and withSourceTags finds it by position.
	 * `tail` is the tag's own ending (`>`, `/>`, ` />`) as written.
	 */
	private const IDENTITY_OPENER_RE = '/\A<(?<name>[a-zA-Z][a-zA-Z0-9]*)(?<attrs>(?:\s+[^\s"\'<>\/=`]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)+)(?<tail>\s*\/?>)\z/';

	/** One attribute inside IDENTITY_OPENER_RE's `attrs`; group 1 is its `= value`, empty when it has none. */
	private const IDENTITY_ATTRIBUTE_RE = '/\s+[^\s"\'<>\/=`]+(\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?/';

	/** Compare markup across sanitizer versions that reorder attributes. Never used to render or hash HTML. */
	public static function sortedAttributes( string $html ): string {
		return preg_replace_callback(
			self::TAG_RE,
			static function ( array $tag ): string {
				if ( 1 !== preg_match( self::IDENTITY_OPENER_RE, $tag[0], $parts ) ) {
					return $tag[0];
				}
				preg_match_all( self::IDENTITY_ATTRIBUTE_RE, $parts['attrs'], $matches );
				$attrs = array_map( 'trim', $matches[0] );
				sort( $attrs, SORT_STRING );
				return '<' . $parts['name'] . ' ' . implode( ' ', $attrs ) . $parts['tail'];
			},
			$html
		) ?? $html;
	}

	/**
	 * The form a unit is hashed in: the one normaliser of the content key; its one caller is Hasher
	 * (tests/unit/IdentityWithoutAttributesTest.php).
	 */
	public static function identityForm( string $skeleton ): string {
		if ( false === strpos( $skeleton, '<' ) ) {
			return $skeleton;
		}
		// A PCRE failure (a backtracking limit on a pathological value) answers the
		// bytes as they are: the same input fails the same way every time, so the
		// identity is still a function of its input — only an unnormalised one.
		if ( false === preg_match_all( self::TAG_RE, $skeleton, $found, PREG_OFFSET_CAPTURE ) || array() === $found[0] ) {
			return $skeleton;
		}
		$tags   = $found[0];
		$closed = array(); // opener index => a closer of its name answers it
		$open   = array();
		foreach ( $tags as $i => $hit ) {
			[ $closing, $name ] = self::nameOf( (string) $hit[0] );
			if ( '' === $name ) {
				continue;
			}
			if ( ! $closing ) {
				if ( ! isset( self::VOID[ $name ] ) && ! str_ends_with( (string) $hit[0], '/>' ) ) {
					$open[] = array( $i, $name );
				}
				continue;
			}
			// The nearest opener of that name; the openers skipped over stay unanswered.
			for ( $k = count( $open ) - 1; $k >= 0; $k-- ) {
				if ( $open[ $k ][1] === $name ) {
					$closed[ $open[ $k ][0] ] = true;
					while ( count( $open ) > $k ) {
						array_pop( $open );
					}
					break;
				}
			}
		}
		$out  = '';
		$last = 0;
		foreach ( $tags as $i => $hit ) {
			$bytes = (string) $hit[0];
			$at    = (int) $hit[1];
			$out  .= substr( $skeleton, $last, $at - $last ) . self::identityTag( $bytes, isset( $closed[ $i ] ) );
			$last  = $at + strlen( $bytes );
		}
		return $out . substr( $skeleton, $last );
	}

	/** One tag's identity form (identityForm()): its bare name and its own ending, or its bytes. */
	private static function identityTag( string $tag, bool $closed ): string {
		if ( false === strpbrk( $tag, " \t\n\r\f" ) || 1 !== preg_match( self::IDENTITY_OPENER_RE, $tag, $m ) ) {
			return $tag;
		}
		$lower = strtolower( $m['name'] );
		if ( ! isset( self::IDENTITY_INLINE[ $lower ] ) ) {
			return $tag;
		}
		if ( isset( self::VOID[ $lower ] ) || str_ends_with( $tag, '/>' ) ) {
			preg_match_all( self::IDENTITY_ATTRIBUTE_RE, $m['attrs'], $attributes );
			foreach ( $attributes[1] as $value ) {
				if ( '' === $value ) {
					return $tag; // a bare word where only name="value" can be: prose
				}
			}
		} elseif ( ! $closed ) {
			return $tag;
		}
		return '<' . $m['name'] . $m['tail'];
	}

	/**
	 * Does this string carry inline HTML at all? The question every caller asks first, because the overwhelming
	 * majority of rows are prose and must not pay for this rail in any way.
	 */
	public static function hasTags( string $html ): bool {
		return str_contains( $html, '<' ) && 1 === preg_match( self::TAG_RE, $html );
	}

	/**
	 * The tags of a string, in order, normalised. WITH THEIR ATTRIBUTES, deliberately: an `href` that changed is a
	 * structural change, and it is the one this clamp exists for.
	 *
	 * @return string[]
	 */
	public static function tags( string $html ): array {
		if ( ! str_contains( $html, '<' ) ) {
			return array();
		}
		preg_match_all( self::TAG_RE, $html, $m );
		return array_map( array( self::class, 'normalise' ), $m[0] );
	}

	/** One tag the way tags() spells it: whitespace squeezed, NAME lower-cased. */
	private static function normalise( string $tag ): string {
		$tag = (string) preg_replace( '/\s+/', ' ', trim( $tag ) );
		// Only the NAME is case-folded; an attribute's value is content and a
		// URL can be case-sensitive after the host.
		return (string) preg_replace_callback(
			'/^<(\/?)([a-zA-Z][a-zA-Z0-9]*)/',
			static fn( array $mm ): string => '<' . $mm[1] . strtolower( $mm[2] ),
			$tag
		);
	}

	/**
	 * Any tag-like sequence left outside TAG_RE (e.g. `<img/src=x>`, `<a href="x"title="y">`, unclosed `<a`, `<!--`).
	 *
	 * @return string[]
	 */
	private static function strayMarkup( string $html ): array {
		if ( false === strpos( $html, '<' ) ) {
			return array();
		}
		$rest = (string) preg_replace( self::TAG_RE, '', $html );
		return str_contains( $rest, '<' ) && preg_match_all( '/<[a-z\/!?][^>]*>?/i', $rest, $m ) ? $m[0] : array();
	}

	/** Whether $html carries markup outside TAG_RE (HTML5 slash/unspaced-attribute or comment forms). */
	public static function hasStrayMarkup( string $html ): bool {
		return array() !== self::strayMarkup( $html );
	}

	/**
	 * May $text stand in for $source without changing its structure? True when the source has no tags; else the
	 * same tags, each as often, in order or reordered keeping the nesting (PLAN-DEUDA D60).
	 */
	public static function structureSurvives( string $source, string $text, bool $subset = false ): bool {
		if ( self::strayMarkup( $text ) !== self::strayMarkup( $source ) ) {
			return false;
		}
		$want = self::tags( $source );
		$have = self::tags( $text );
		if ( array() === $want ) {
			// A translation that INVENTS structure where the source had none is
			// refused with either flag — that is authoring, and it is the injection
			// this closes.
			return array() === $have;
		}
		if ( $subset ? self::isBalancedSubsequence( $want, $have ) : $want === $have ) {
			return true;
		}
		if ( self::reordered( $want, $have, $subset ) ) {
			return true;
		}
		$free = $subset ? self::layoutApart( $source, $text ) : null; // a machine keeps the source's layout
		if ( null !== $free ) {
			return self::structureSurvives( $free[0], $free[1], true );
		}
		// The source's style wrapper (wrapper()) may be absent or whole; its style never changes.
		$wrap = self::wrapper( $source );
		$worn = null === $wrap ? null : self::wrapper( $text );
		return null !== $wrap && ( null === $worn || self::normalise( $worn[0] ) === self::normalise( $wrap[0] ) )
			&& self::structureSurvives( $wrap[1], $worn[1] ?? $text, $subset );
	}

	/**
	 * The same tags in another order (PLAN-DEUDA D60): both lists in their order-free form (`canonical()`: sibling
	 * runs sorted, nesting kept), then asked what the ordered rule asks.
	 *
	 * @param string[] $want the source's list (tags or names)
	 * @param string[] $have the translation's, spelled the same way
	 */
	private static function reordered( array $want, array $have, bool $subset ): bool {
		$want = self::canonical( $want );
		$have = self::canonical( $have );
		if ( null === $want || null === $have ) {
			return false;
		}
		return $subset ? self::isBalancedSubsequence( $want, $have ) : $want === $have;
	}

	/**
	 * A tag list with every run of siblings sorted: two lists that differ only in the order of siblings come out
	 * equal.
	 *
	 * @param string[] $tags
	 * @return string[]|null
	 */
	private static function canonical( array $tags ): ?array {
		$at  = 0;
		$out = self::siblings( array_values( $tags ), $at, '' );
		return ( null === $out || $at !== count( $tags ) ) ? null : $out;
	}

	/**
	 * The siblings from $at up to the closer of $parent ('' at the top), each with its
	 * own subtree, sorted by their bytes and flattened. $at stops ON that closer.
	 *
	 * @param string[] $tags
	 * @return string[]|null
	 */
	private static function siblings( array $tags, int &$at, string $parent ): ?array {
		$n     = count( $tags );
		$nodes = array();
		while ( $at < $n ) {
			$tag                = $tags[ $at ];
			[ $closing, $name ] = self::nameOf( $tag );
			if ( $closing ) {
				if ( $name !== $parent ) {
					return null; // a stray closer, or one that crosses
				}
				break;
			}
			++$at;
			if ( '' === $name || isset( self::VOID[ $name ] ) || str_ends_with( $tag, '/>' ) ) {
				$nodes[] = array( $tag );
				continue;
			}
			$inner = self::siblings( $tags, $at, $name );
			if ( null === $inner || $at >= $n ) {
				return null; // crossed inside, or left open
			}
			$nodes[] = array_merge( array( $tag ), $inner, array( $tags[ $at ] ) );
			++$at;
		}
		usort( $nodes, static fn( array $a, array $b ): int => strcmp( implode( "\0", $a ), implode( "\0", $b ) ) );
		return array_merge( array(), ...$nodes );
	}

	/**
	 * The tag NAMES of a string, in order — openers and closers, attributes dropped.
	 *
	 * @return string[]
	 */
	public static function tagNames( string $html ): array {
		if ( ! str_contains( $html, '<' ) ) {
			return array();
		}
		preg_match_all( self::TAG_RE, $html, $m );
		return self::tagNamesOf( $m[0] );
	}

	/**
	 * May $text stand in for $source, judged on tag names and order alone? The serve-time twin of
	 * structureSurvives(): wp_kses rewrites and drops attributes, which were clamped at write time.
	 */
	public static function namesSurvive( string $source, string $text ): bool {
		if ( self::strayMarkup( $text ) !== self::strayMarkup( $source ) ) {
			return false;
		}
		$want = self::tagNames( $source );
		$have = self::tagNames( $text );
		if ( array() === $want ) {
			return array() === $have;
		}
		if ( self::isBalancedSubsequence( $want, $have ) || self::reordered( $want, $have, true ) ) {
			return true;
		}
		$free = self::layoutApart( $source, $text );
		if ( null !== $free ) {
			return self::namesSurvive( $free[0], $free[1] );
		}
		$wrap = self::wrapper( $source ); // served in one span where the source has two (withSourceTags())
		$worn = null === $wrap ? null : self::wrapper( $text );
		return null !== $wrap && null !== $worn && self::namesSurvive( $wrap[1], $worn[1] );
	}

	/**
	 * A stored translation dressed in the current source's tags: what the page serves, since identity ignores
	 * attributes.
	 *
	 * @param int[]|null $order   the row's `mark_order`, null when its tags are in the source's order
	 * @param int[]|null $openers out: translation opener position (0-based) => source opener (1-based)
	 */
	public static function withSourceTags( string $source, string $translation, ?array $order = null, ?array &$openers = null ): ?string {
		$dressed = self::dress( $source, $translation, $order, $openers );
		$free    = null === $dressed ? self::layoutApart( $source, $translation ) : null;
		if ( null === $free ) {
			return $dressed;
		}
		// Its own layout: the rest is dressed without it, and it goes back where it was.
		$held    = array();
		$marked  = (string) preg_replace_callback( $free[2], static function ( array $m ) use ( &$held ): string {
			$held[] = $m[0];
			return "\x02" . ( count( $held ) - 1 ) . "\x03";
		}, $translation );
		$inner   = null;
		$dressed = self::dress( $free[0], $marked, self::parseOrder( self::markOrder( $free[0], $free[1] ) ), $inner );
		if ( null === $dressed ) {
			return null;
		}
		$dressed = (string) preg_replace_callback( '/\x02(\d+)\x03/', static fn( array $m ): string => $held[ (int) $m[1] ] ?? '', $dressed );
		$openers = self::openersWithLayout( $source, $dressed, $inner ?? array(), $free[2] );
		return $dressed;
	}

	/** The tags that only lay a text out, bare (no attribute, nothing to follow or run): breaks, blocks, stress. */
	private const LAYOUT_BR     = 'br\s*/?';
	private const LAYOUT_BLOCK  = '(?:hr\s*/?|/?(?:p|ul|ol|li|blockquote|h[2-6]))';
	private const LAYOUT_STRESS = '/?(?:strong|b|em|i|u|s|sub|sup)';

	/**
	 * THE LAYOUT OF A WHOLE FIELD IS THE TRANSLATOR'S (L28258). A source in bare `<p>` may be translated in other
	 * blocks, one of several paragraphs with other stress too; one with `<br>` only, with other breaks. Both without
	 * that layout and what took it off, or null: none of it applies, the translation's does not nest, or it adds
	 * anything else.
	 *
	 * @return array{0:string,1:string,2:non-empty-string}|null
	 */
	private static function layoutApart( string $source, string $text ): ?array {
		$paragraphs = preg_match_all( '#<p>#i', $source );
		if ( ! $paragraphs && 1 !== preg_match( '#<br\s*/?>#i', $source ) ) {
			return null;
		}
		$blocks = static fn( string $html ): string => trim( (string) preg_replace( '#<(p|ul|ol|blockquote|h[2-6])>.*?</\1>|<hr\s*/?>#is', '', $html ) );
		if ( null === self::canonical( self::tagNames( $text ) )
			|| ( $paragraphs && '' === $blocks( $source ) && '' !== $blocks( $text ) )
			|| 1 === preg_match( '#<p>(?:(?!</p>).)*<(?:p|ul|ol|li|blockquote|h[2-6]|hr)\b#is', $text ) ) {
			return null; // left open or crossed, words outside the blocks, or a block inside a paragraph
		}
		$re   = '#<(?:' . self::LAYOUT_BR . ( $paragraphs ? '|' . self::LAYOUT_BLOCK : '' ) . ( $paragraphs > 1 ? '|' . self::LAYOUT_STRESS : '' ) . ')>#i';
		$bare = array( (string) preg_replace( $re, '', $source ), (string) preg_replace( $re, '', $text ) );
		return array( $source, $text ) === $bare || ( ! self::hasTags( $bare[0] ) && ( self::hasTags( $bare[1] ) || self::hasStrayMarkup( $bare[1] ) ) ) ? null : array( $bare[0], $bare[1], $re );
	}

	/**
	 * withSourceTags()'s map for a translation with a layout of its own: each of its openers => a source opener
	 * (1-based), a layout tag to the source's last of its name.
	 *
	 * @param int[] $inner  the map of what is not layout, against the source without its own
	 * @param non-empty-string $layout what was taken off
	 * @return int[]
	 */
	private static function openersWithLayout( string $source, string $dressed, array $inner, string $layout ): array {
		$openers = static function ( string $html ): array {
			preg_match_all( self::TAG_RE, $html, $m );
			return array_values( array_filter( $m[0], static fn( string $t ): bool => ! str_starts_with( $t, '</' ) ) );
		};
		$rest = array();
		$last = array();
		foreach ( $openers( $source ) as $i => $tag ) {
			if ( 1 === preg_match( $layout, $tag ) ) {
				$last[ self::nameOf( $tag )[1] ] = $i + 1;
			} else {
				$rest[] = $i + 1;
			}
		}
		$out = array();
		$at  = 0;
		foreach ( $openers( $dressed ) as $tag ) {
			$out[] = 1 === preg_match( $layout, $tag ) ? ( $last[ self::nameOf( $tag )[1] ] ?? 0 ) : ( $rest[ ( $inner[ $at++ ] ?? 1 ) - 1 ] ?? 1 );
		}
		return $out;
	}

	/**
	 * withSourceTags() for one structure.
	 *
	 * @param int[]|null $order
	 * @param int[]|null $openers
	 */
	private static function dress( string $source, string $translation, ?array $order, ?array &$openers ): ?string {
		$openers = null;
		if ( ! str_contains( $source, '<' ) || ! preg_match_all( self::TAG_RE, $source, $src ) ) {
			return $translation;
		}
		$source_tags = $src[0];
		$have        = array();
		$got         = array( array() );
		if ( str_contains( $translation, '<' ) ) {
			preg_match_all( self::TAG_RE, $translation, $got, PREG_OFFSET_CAPTURE );
			$have = array_map( static fn( array $hit ): string => (string) $hit[0], $got[0] );
		}
		$src_open = self::openerPositions( $source_tags );
		$tr_open  = self::openerPositions( $have );
		$in_order = self::tagNamesOf( $source_tags ) === self::tagNamesOf( $have );

		if ( null !== $order ) {
			$map = self::orderFits( $order, $source_tags, $have ) ? array_values( $order ) : null; // Rule 2.
		} elseif ( $in_order ) {
			$map = array() === $tr_open ? array() : range( 1, count( $tr_open ) ); // Rule 3 (openers; the tags themselves go by position below).
		} else {
			$map = self::renumber( array_map( static fn( int $i ): string => $source_tags[ $i ], $src_open ), array_map( static fn( int $j ): string => $have[ $j ], $tr_open ) ); // Rule 4.
		}
		if ( null === $map ) {
			return null;
		}
		if ( null === $order && $in_order ) {
			$tokens = array_keys( $have );
		} else {
			$tokens = self::tokenMap( $source_tags, $have, $src_open, $tr_open, $map );
			if ( null === $tokens ) {
				return null;
			}
		}
		// Descending, so an earlier replacement cannot move an offset not reached yet.
		$dressed = $translation;
		for ( $i = count( $have ) - 1; $i >= 0; $i-- ) {
			$dressed = substr_replace( $dressed, (string) $source_tags[ $tokens[ $i ] ], (int) $got[0][ $i ][1], strlen( $have[ $i ] ) );
		}
		if ( self::strayMarkup( $dressed ) !== self::strayMarkup( $source ) ) {
			return null;
		}
		if ( ( null !== $order || ! $in_order ) && ! self::structureSurvives( $source, $dressed, true ) ) {
			return null;
		}
		$openers = $map;
		// A translation the bar wrote without the source's style wrapper is served in it (the first).
		$wrap = self::wrapper( $source );
		if ( null !== $wrap && ! in_array( self::normalise( $wrap[0] ), self::tags( $dressed ), true ) ) {
			$openers = array_merge( array( 1 ), $map );
			return $wrap[0] . $dressed . '</span>';
		}
		return $dressed;
	}

	/**
	 * A SENTENCE WRAPPED IN A SPAN THAT ONLY STYLES (pasted from Docs or Word, Paellas 13-10): every top-level
	 * piece a `<span style="…">` with no other attribute, all with the same bytes, and marks inside.
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function wrapper( string $html ): ?array {
		if ( ! str_starts_with( ltrim( $html ), '<span' ) ) {
			return null;
		}
		preg_match_all( self::TAG_RE, $html, $m, PREG_OFFSET_CAPTURE );
		$tags  = array_map( static fn( array $hit ): string => (string) $hit[0], $m[0] );
		$pairs = self::pairs( $tags );
		$inner = '';
		$at    = 0;
		for ( $i = 0, $n = count( $tags ); $i < $n; $i = $pairs[ $i ] + 1 ) {
			$from = (int) $m[0][ $i ][1];
			$tag  = self::normalise( $tags[ $i ] );
			if ( '' !== trim( substr( $html, $at, $from - $at ) ) || ( $pairs[ $i ] ?? -1 ) < $i || 1 !== preg_match( '/^<span style=(?:"[^"]*"|\'[^\']*\')>$/', $tag ) || $tag !== self::normalise( $tags[0] ) ) {
				return null;
			}
			$start  = $from + strlen( $tags[ $i ] );
			$inner .= ( 0 === $i ? '' : substr( $html, $at, $from - $at ) ) . substr( $html, $start, (int) $m[0][ $pairs[ $i ] ][1] - $start );
			$at     = (int) $m[0][ $pairs[ $i ] ][1] + strlen( $tags[ $pairs[ $i ] ] );
		}
		return '' === trim( substr( $html, $at ) ) && self::hasTags( $inner ) ? array( $tags[0], $inner ) : null;
	}

	/**
	 * Marks the panel draws for a row (depth 1). With `$with_atoms`, dynamic `⟦n⟧` holes and leaf
	 * non-translatable tags wrapping them fold into `atoms` (`⟦a0⟧`) so nested price spans open in `rt`.
	 *
	 * @return array{marked:string,tags:string[],atoms?:list<array{raw:string,pre:string,post:string,holes:int[]}>}|null
	 */
	public static function drawable( string $source, bool $with_atoms = true ): ?array {
		$inner             = self::wrapper( $source )[1] ?? $source;
		[ $inner, $atoms ] = $with_atoms && str_contains( $inner, "\u{27E6}" ) ? self::foldAtoms( $inner ) : array( $inner, array() );
		if ( array() === $atoms && ! self::hasTags( $inner ) ) {
			return null;
		}
		$shape = self::hasTags( $inner ) ? self::toMarks( $inner ) : array( 'marked' => $inner, 'tags' => array() );
		return null !== $shape && null !== Marks::runs( $shape['marked'] ) ? ( array() !== $atoms ? $shape + array( 'atoms' => $atoms ) : $shape ) : null;
	}

	/**
	 * Fold leaf non-translatable inline tags holding `⟦n⟧` and text `⟦n⟧` tokens (outside attributes) into `⟦a0⟧`…
	 *
	 * @return array{0:string,1:list<array{raw:string,pre:string,post:string,holes:int[]}>}
	 */
	private static function foldAtoms( string $html ): array {
		$atoms = array();
		$emit  = static function ( string $raw, string $pre, string $post, array $holes ) use ( &$atoms ): string {
			$atoms[] = array( 'raw' => $raw, 'pre' => $pre, 'post' => $post, 'holes' => $holes );
			return "\u{27E6}a" . ( count( $atoms ) - 1 ) . "\u{27E7}";
		};
		$re    = '/<(span|strong|b|em|i|small|code|mark|time|data|abbr|u|s|del|ins|sub|sup)\b([^>]*)>([^<]*)<\/\1>|<[^>]+>|\x{27E6}(\d+)\x{27E7}/iu';
		$out   = (string) preg_replace_callback(
			$re,
			static function ( array $m ) use ( $emit ): string {
				$whole = (string) $m[0];
				if ( isset( $m[4] ) && '' !== $m[4] ) {
					return $emit( $whole, '', '', array( (int) $m[4] ) );
				}
				if ( '' === ( $m[1] ?? '' ) || ! str_contains( (string) ( $m[3] ?? '' ), "\u{27E6}" ) ) {
					return $whole;
				}
				$body  = (string) $m[3];
				$no_tr = NoTranslate::says( self::attribute( $whole, 'translate' ), self::attribute( $whole, 'class' ) ) || 1 === preg_match( '/\bdata-no-translation\b/i', (string) $m[2] );
				if ( ! $no_tr && 1 === preg_match( '/\p{L}/u', (string) preg_replace( Hasher::TOKEN_RE, '', $body ) ) ) {
					$inner = (string) preg_replace_callback( Hasher::TOKEN_RE, static fn( array $h ): string => $emit( (string) $h[0], '', '', array( (int) $h[1] ) ), $body );
					return '<' . $m[1] . $m[2] . '>' . $inner . '</' . $m[1] . '>';
				}
				preg_match_all( Hasher::TOKEN_RE, $body, $hm, PREG_OFFSET_CAPTURE );
				$last = end( $hm[0] );
				if ( false === $last ) {
					return $whole;
				}
				$pre  = html_entity_decode( substr( $body, 0, (int) $hm[0][0][1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$post = html_entity_decode( substr( $body, (int) $last[1] + strlen( (string) $last[0] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				return $emit( $whole, $pre, $post, array_map( static fn( array $h ): int => (int) $h[0], $hm[1] ) );
			},
			$html
		);
		return array( $out, $atoms );
	}

	/**
	 * The marked words of a sentence, as the source writes them: a `translate="no"` (or class) mark
	 * inside a sentence leaves it one text, so on the dressed string each marked element's source
	 * content goes back into the translation's element that is it, by $openers (PLAN-DEUDA D60), never position.
	 * A marked element the translation lacks leaves it as stored. Resolver::reinjectSafely() asks it.
	 * $now answers the openers of the returned string, which withHrefs() and split() read by position.
	 *
	 * @param int[]|null      $openers withSourceTags()' answer for the same pair
	 * @param array<int,int>|null $now out: translation opener (0-based) => source opener (1-based) of the string returned; $openers when nothing was put back
	 */
	public static function keepWritten( string $source, string $dressed, ?array $openers, ?array &$now = null ): string {
		$now = $openers;
		if ( null === $openers || array() === $openers || ! NoTranslate::mentioned( $source ) ) {
			return $dressed;
		}
		preg_match_all( self::TAG_RE, $source, $src, PREG_OFFSET_CAPTURE );
		$source_tags  = array_map( static fn( array $hit ): string => (string) $hit[0], $src[0] );
		$source_pairs = self::pairs( $source_tags );
		$kept         = array(); // source opener (1-based) => the bytes it holds
		$holds        = array(); // source opener (1-based) => how many openers those bytes hold
		$inside       = -1;      // the closer of the marked element we are in: what is before it goes with it
		$source_open  = self::openerPositions( $source_tags );
		foreach ( $source_open as $n => $i ) {
			if ( $i < $inside || ! isset( $source_pairs[ $i ] ) ) {
				continue;
			}
			$tag = $source_tags[ $i ];
			if ( ! NoTranslate::says( self::attribute( $tag, 'translate' ), self::attribute( $tag, 'class' ) ) ) {
				continue;
			}
			$from            = (int) $src[0][ $i ][1] + strlen( $tag );
			$kept[ $n + 1 ]  = substr( $source, $from, (int) $src[0][ $source_pairs[ $i ] ][1] - $from );
			$inside          = $source_pairs[ $i ];
			$holds[ $n + 1 ] = count( array_filter( $source_open, static fn( int $j ): bool => $j > $i && $j < $inside ) );
		}
		if ( array() === $kept ) {
			return $dressed;
		}
		preg_match_all( self::TAG_RE, $dressed, $got, PREG_OFFSET_CAPTURE );
		$tags    = array_map( static fn( array $hit ): string => (string) $hit[0], $got[0] );
		$pairs   = self::pairs( $tags );
		$opening = self::openerPositions( $tags );
		$edits   = array();
		foreach ( $openers as $k => $n ) {
			$i = $opening[ $k ] ?? null;
			if ( ! isset( $kept[ $n ] ) || null === $i || ! isset( $pairs[ $i ] ) ) {
				continue;
			}
			$from              = (int) $got[0][ $i ][1] + strlen( $tags[ $i ] );
			$edits[ $from ] = array( (int) $got[0][ $pairs[ $i ] ][1] - $from, $kept[ $n ], (int) $k );
		}
		krsort( $edits );
		$floor = PHP_INT_MAX; // descending: an edit that would reach into one already made is inside it
		$made  = array();     // translation opener (0-based) whose element now holds the source's bytes
		foreach ( $edits as $from => [ $length, $bytes, $k ] ) {
			if ( $from + $length > $floor ) {
				continue;
			}
			$dressed      = substr_replace( $dressed, $bytes, $from, $length );
			$floor        = $from;
			$made[ $k ]   = true;
		}
		if ( array() === $made ) {
			return $dressed;
		}
		// The openers of the string returned: each edited element's own opener, then the source's
		// openers its bytes now hold (the ones right after it, as the source numbers them), and
		// none of the translation's that were inside it.
		$now  = array();
		$past = -1; // the closer of the edited element we are in: the translation's openers before it are gone
		ksort( $openers );
		foreach ( $openers as $k => $n ) {
			$i = $opening[ $k ] ?? -1;
			if ( $i < $past ) {
				continue;
			}
			$now[] = (int) $n;
			if ( isset( $made[ $k ] ) ) {
				for ( $m = 1; $m <= ( $holds[ $n ] ?? 0 ); $m++ ) {
					$now[] = (int) $n + $m;
				}
				$past = (int) $pairs[ $i ];
			}
		}
		return $dressed;
	}

	/** Which source tag each of a translation's tags is, as `mark_order` keeps it (PLAN-DEUDA D60), or null when all are in the source's order. */
	public static function markOrder( string $source, string $text ): ?string {
		if ( ! self::hasTags( $source ) || ! self::hasTags( $text ) ) {
			return null;
		}
		preg_match_all( self::TAG_RE, $source, $src );
		preg_match_all( self::TAG_RE, $text, $got );
		$source_open = array_values( array_filter( $src[0], static fn( string $t ): bool => ! str_starts_with( $t, '</' ) ) );
		$text_open   = array_values( array_filter( $got[0], static fn( string $t ): bool => ! str_starts_with( $t, '</' ) ) );
		$map         = self::identify( $source_open, $text_open );
		if ( null === $map ) {
			return null;
		}
		for ( $k = 1, $n = count( $map ); $k < $n; $k++ ) {
			if ( $map[ $k ] <= $map[ $k - 1 ] ) {
				return implode( ',', $map );
			}
		}
		return null;
	}

	/**
	 * A dressed translation with some links pointed elsewhere: a paragraph link's per-language
	 * destination (TranslationMemory::LINK_PREFIX), served, never stored. $hrefs is keyed by source
	 * opener, so the destination follows the link's words (PLAN-DEUDA D60). Only a literal `href` on an `<a>`.
	 *
	 * @param int[]|null        $openers translation opener (0-based) => source opener (1-based); null when $html IS the source
	 * @param array<int,string> $hrefs   source opener (1-based) => destination
	 * @param array<int,string>|null $served out: source opener (1-based) => the href as served, decoded
	 */
	public static function withHrefs( string $html, ?array $openers, array $hrefs, ?array &$served = null ): string {
		$served = array();
		if ( array() === $hrefs || ! class_exists( '\WP_HTML_Tag_Processor' ) || ! preg_match_all( self::TAG_RE, $html, $got, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$open    = array_values( array_filter( $got[0], static fn( array $hit ): bool => ! str_starts_with( (string) $hit[0], '</' ) ) );
		$openers = $openers ?? ( array() === $open ? array() : range( 1, count( $open ) ) );
		$edits = array();
		foreach ( array_values( $openers ) as $k => $n ) {
			if ( ! isset( $hrefs[ $n ], $open[ $k ] ) ) {
				continue;
			}
			$tag = (string) $open[ $k ][0];
			if ( 'a' !== self::nameOf( $tag )[1] ) {
				continue;
			}
			$p    = new \WP_HTML_Tag_Processor( $tag );
			$href = $p->next_tag() ? $p->get_attribute( 'href' ) : null;
			if ( ! is_string( $href ) || '' === trim( $href ) || str_contains( $href, "\u{27E6}" ) ) {
				continue; // no literal href to re-point (none, or one the page fills in)
			}
			$p->set_attribute( 'href', (string) $hrefs[ $n ] );
			$now = $p->get_attribute( 'href' );
			if ( ! is_string( $now ) || '' === trim( $now ) ) {
				continue; // esc_url refused it: the source href stays
			}
			$edits[]           = array( (int) $open[ $k ][1], strlen( $tag ), $p->get_updated_html() );
			$served[ (int) $n ] = $now;
		}
		// Descending, so an earlier replacement cannot move an offset not reached yet.
		usort( $edits, static fn( array $a, array $b ): int => $b[0] <=> $a[0] );
		foreach ( $edits as [ $at, $len, $bytes ] ) {
			$html = substr_replace( $html, $bytes, $at, $len );
		}
		return $html;
	}

	/**
	 * The literal href of the source's mark $mark (1-based, the `{n}` of toMarks()), when
	 * that mark is an `<a>` carrying one — the only kind of mark a per-language destination
	 * may be set on (the /link-version route and the JSON import ask the same thing).
	 * Null for another tag, a tag with no href, and one whose href the page fills in.
	 */
	public static function linkOfMark( string $source, int $mark ): ?string {
		$shape = self::toMarks( $source );
		$tag   = null === $shape ? null : ( $shape['tags'][ $mark - 1 ] ?? null );
		if ( null === $tag || 'a' !== self::nameOf( (string) $tag )[1] ) {
			return null;
		}
		$href = self::attribute( (string) $tag, 'href' );
		return ( null === $href || '' === trim( $href ) || str_contains( $href, "\u{27E6}" ) ) ? null : $href;
	}

	/**
	 * The `mark_order` of a composed piece written with ITS OWN edge spaces (Marco 18-10):
	 * not a list, so parseOrder() reads «in order», and Resolver serves the row's edges.
	 */
	public const OWN_EDGES = 'edges';

	/**
	 * The `mark_order` column read back: the list, or null for «in order» and for
	 * anything that is not a list of positive integers.
	 *
	 * @return int[]|null
	 */
	public static function parseOrder( ?string $column ): ?array {
		if ( null === $column || 1 !== preg_match( '/\A[1-9]\d*(?:,[1-9]\d*)*\z/', $column ) ) {
			return null;
		}
		return array_map( 'intval', explode( ',', $column ) );
	}

	/**
	 * markOrder()'s mapping: translation opener (0-based) => source opener (1-based), by identity first, twins in
	 * order, the rest by elimination; null when a tag cannot be placed.
	 *
	 * @param string[] $source_tags      the source's opening tags, in order
	 * @param string[] $translation_tags the translation's opening tags, in order
	 * @return int[]|null
	 */
	private static function identify( array $source_tags, array $translation_tags ): ?array {
		$source = array_map( array( self::class, 'normalise' ), array_values( $source_tags ) );
		$trans  = array_map( array( self::class, 'normalise' ), array_values( $translation_tags ) );
		$names  = array_map( static fn( string $t ): string => self::nameOf( $t )[1], $source );
		$groups = array();
		foreach ( $trans as $j => $tag ) {
			$same = array_keys( $names, self::nameOf( $tag )[1], true );
			if ( array() === $same ) {
				return null; // a tag the source does not have
			}
			$groups[ $j ] = self::identityGroup( $tag, $same, $source );
		}
		$map    = array();
		$used   = array();
		$cursor = 0;
		foreach ( $groups as $j => $group ) {
			if ( null === $group ) {
				continue;
			}
			$free = array_values( array_filter( $group, static fn( int $i ): bool => ! isset( $used[ $i ] ) ) );
			if ( array() === $free ) {
				return null; // one source tag answered twice
			}
			$ahead = array_values( array_filter( $free, static fn( int $i ): bool => $i >= $cursor ) );
			$pick  = $ahead[0] ?? $free[0];
			$map[ $j ]     = $pick + 1;
			$used[ $pick ] = true;
			$cursor        = $pick + 1;
		}
		foreach ( $groups as $j => $group ) {
			if ( null !== $group ) {
				continue;
			}
			$name   = self::nameOf( $trans[ $j ] )[1];
			$left   = array_values( array_filter( array_keys( $names, $name, true ), static fn( int $i ): bool => ! isset( $used[ $i ] ) ) );
			$unread = count( array_filter( array_keys( $groups ), static fn( int $k ): bool => null === $groups[ $k ] && ! isset( $map[ $k ] ) && self::nameOf( $trans[ $k ] )[1] === $name ) );
			if ( array() === $left || count( $left ) !== $unread ) {
				return null; // more than one place it could be
			}
			$map[ $j ]         = $left[0] + 1;
			$used[ $left[0] ]  = true;
		}
		ksort( $map );
		return array_values( $map );
	}

	/**
	 * The source tags (indices into $source, all of $tag's name) that $tag IS by its
	 * readings — a set of byte-identical tags — or null when no reading places it.
	 *
	 * @param int[]    $same   the source positions sharing $tag's name
	 * @param string[] $source normalised source opening tags
	 * @return int[]|null
	 */
	private static function identityGroup( string $tag, array $same, array $source ): ?array {
		$want = self::decoded( $tag );
		$byte = array_values( array_filter( $same, static fn( int $i ): bool => self::decoded( $source[ $i ] ) === $want ) );
		if ( array() !== $byte ) {
			return $byte;
		}
		$one = static function ( array $hits ) use ( $source ): ?array {
			if ( array() === $hits ) {
				return null;
			}
			$first = self::decoded( $source[ $hits[0] ] );
			foreach ( $hits as $i ) {
				if ( self::decoded( $source[ $i ] ) !== $first ) {
					return null; // two different tags answer this reading: not certain
				}
			}
			return $hits;
		};
		$href = self::attribute( $tag, 'href' );
		if ( null !== $href ) {
			return $one( array_values( array_filter( $same, static fn( int $i ): bool => self::attribute( $source[ $i ], 'href' ) === $href ) ) );
		}
		$class = self::classSet( $tag );
		return $one( array_values( array_filter( $same, static fn( int $i ): bool => self::classSet( $source[ $i ] ) === $class ) ) );
	}

	/**
	 * Does a stored order still fit the source and the translation it is served with:
	 * one entry per translation opener, each a distinct source opener of the same name?
	 *
	 * @param int[]    $order
	 * @param string[] $source_tags
	 * @param string[] $translation_tags
	 */
	private static function orderFits( array $order, array $source_tags, array $translation_tags ): bool {
		$src = array_values( array_filter( $source_tags, static fn( string $t ): bool => ! str_starts_with( $t, '</' ) ) );
		$tr  = array_values( array_filter( $translation_tags, static fn( string $t ): bool => ! str_starts_with( $t, '</' ) ) );
		if ( count( $order ) !== count( $tr ) || count( array_unique( $order ) ) !== count( $order ) ) {
			return false;
		}
		foreach ( array_values( $order ) as $k => $n ) {
			if ( ! is_int( $n ) || $n < 1 || $n > count( $src ) || self::nameOf( $src[ $n - 1 ] )[1] !== self::nameOf( $tr[ $k ] )[1] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param string[] $tags
	 * @return string[]
	 */
	private static function tagNamesOf( array $tags ): array {
		$out = array();
		foreach ( $tags as $tag ) {
			[ $closing, $name ] = self::nameOf( $tag );
			$out[]              = $closing ? '</' . $name . '>' : '<' . $name . '>';
		}
		return $out;
	}

	/**
	 * @param string[] $tags
	 * @return int[] the positions of the opening (and void) tags
	 */
	private static function openerPositions( array $tags ): array {
		return array_keys( array_filter( $tags, static fn( string $t ): bool => ! str_starts_with( $t, '</' ) ) );
	}

	/**
	 * Every tag of the translation => the source tag it is dressed in: an opener by $map, a closer by its opener's
	 * source partner. Null when a closer is unpaired on either side.
	 *
	 * @param string[] $source
	 * @param string[] $translation
	 * @param int[]    $source_open
	 * @param int[]    $trans_open
	 * @param int[]    $map translation opener (0-based) => source opener (1-based)
	 * @return array<int,int>|null
	 */
	private static function tokenMap( array $source, array $translation, array $source_open, array $trans_open, array $map ): ?array {
		$tokens = array();
		foreach ( $map as $k => $n ) {
			if ( ! isset( $trans_open[ $k ], $source_open[ $n - 1 ] ) ) {
				return null;
			}
			$tokens[ $trans_open[ $k ] ] = $source_open[ $n - 1 ];
		}
		$source_pairs = self::pairs( $source );
		$trans_pairs  = self::pairs( $translation );
		foreach ( $translation as $j => $tag ) {
			if ( ! str_starts_with( $tag, '</' ) ) {
				continue;
			}
			$opener = $trans_pairs[ $j ] ?? null;
			$closer = null === $opener || ! isset( $tokens[ $opener ] ) ? null : ( $source_pairs[ $tokens[ $opener ] ] ?? null );
			if ( null === $closer ) {
				return null;
			}
			$tokens[ $j ] = $closer;
		}
		if ( count( $tokens ) !== count( $translation ) ) {
			return null;
		}
		ksort( $tokens );
		return $tokens;
	}

	/**
	 * Is $have an ordered subsequence of $want whose kept pairs are kept whole? One forward cursor (greedy
	 * earliest match); a closer takes its opener's own partner when ahead (`<strong><strong>` kept once).
	 *
	 * @param string[] $want the source's list (tags or names)
	 * @param string[] $have the translation's, spelled the same way
	 */
	private static function isBalancedSubsequence( array $want, array $have ): bool {
		if ( $want === $have ) {
			return true;
		}
		$matched = array();
		$at      = array(); // $have index => the $want index it took
		$cursor  = 0;
		$n       = count( $want );
		$pairs   = self::pairs( $want );
		$partner = self::pairs( $have );
		foreach ( $have as $k => $tag ) {
			$own = $pairs[ $at[ $partner[ $k ] ?? -1 ] ?? -1 ] ?? -1;
			if ( $own >= $cursor && $want[ $own ] === $tag ) {
				$cursor = $own;
			}
			while ( $cursor < $n && $want[ $cursor ] !== $tag ) {
				++$cursor;
			}
			if ( $cursor >= $n ) {
				return false; // added, duplicated, or earlier than the last match: not in the source's order
			}
			$matched[ $cursor ] = true;
			$at[ $k ]           = $cursor;
			++$cursor;
		}
		foreach ( $pairs as $i => $j ) {
			if ( isset( $matched[ $i ] ) && ! isset( $matched[ $j ] ) ) {
				return false; // a kept pair is kept whole
			}
		}
		return true;
	}

	/**
	 * The source's own pairing, index => partner index (both directions), with a stack. Void names and whatever
	 * the source itself leaves unpaired are not in it: they are matched on their own.
	 *
	 * @param string[] $tags
	 * @return array<int,int>
	 */
	private static function pairs( array $tags ): array {
		$pairs = array();
		$open  = array();
		foreach ( $tags as $i => $tag ) {
			[ $closing, $name ] = self::nameOf( $tag );
			if ( '' === $name || isset( self::VOID[ $name ] ) || str_ends_with( $tag, '/>' ) ) {
				continue;
			}
			if ( ! $closing ) {
				$open[] = array( $i, $name );
				continue;
			}
			// Pop to the nearest opener of that name; the openers skipped over are
			// unpaired (the source was not well-formed there) and stay out.
			for ( $k = count( $open ) - 1; $k >= 0; $k-- ) {
				if ( $open[ $k ][1] === $name ) {
					$pairs[ $open[ $k ][0] ] = $i;
					$pairs[ $i ]             = $open[ $k ][0];
					while ( count( $open ) > $k ) {
						array_pop( $open );
					}
					break;
				}
			}
		}
		return $pairs;
	}

	/** @return array{0:bool,1:string} [is a closer, lower-cased name] */
	private static function nameOf( string $tag ): array {
		if ( '' === $tag || '<' !== $tag[0] ) {
			return array( false, '' );
		}
		$closing = isset( $tag[1] ) && '/' === $tag[1];
		$start   = $closing ? 2 : 1;
		if ( ! isset( $tag[ $start ] ) || ! ctype_alpha( $tag[ $start ] ) ) {
			return array( false, '' );
		}
		$len = strspn( $tag, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', $start );
		return array( $closing, strtolower( substr( $tag, $start, $len ) ) );
	}

	/**
	 * Which source wrapper does each of a translation's opening tags belong to? The one renumbering rule, server
	 * and bar alike (feHtmlToMarks, L13979).
	 *
	 * @param string[] $source_tags      the source's opening tags, in order (Blocks\EtchParagraph::compose `tags`)
	 * @param string[] $translation_tags the translation's opening tags, in order (`toMarks()` `tags`)
	 * @return array<int,int>|null translation position (0-based) => source wrapper (1-based)
	 */
	public static function renumber( array $source_tags, array $translation_tags ): ?array {
		$source = array_map( array( self::class, 'normalise' ), array_values( $source_tags ) );
		$trans  = array_map( array( self::class, 'normalise' ), array_values( $translation_tags ) );
		$have = array(); // how many of each name the source carries
		foreach ( $source as $tag ) {
			$name          = self::nameOf( $tag )[1];
			$have[ $name ] = ( $have[ $name ] ?? 0 ) + 1;
		}
		$want = array(); // …and the translation
		foreach ( $trans as $tag ) {
			$name          = self::nameOf( $tag )[1];
			$want[ $name ] = ( $want[ $name ] ?? 0 ) + 1;
		}
		foreach ( $want as $name => $n ) {
			if ( $n > ( $have[ $name ] ?? 0 ) ) {
				return null; // a tag the source does not have
			}
		}
		$map    = array();
		$cursor = 0;
		foreach ( $trans as $j => $tag ) {
			$name  = self::nameOf( $tag )[1];
			$free  = array();
			$count = count( $source );
			for ( $i = $cursor; $i < $count; $i++ ) {
				if ( self::nameOf( $source[ $i ] )[1] === $name ) {
					$free[] = $i;
				}
			}
			if ( array() === $free ) {
				return null; // nothing of that name left ahead: a reorder, or one too many
			}
			$pick = ( $want[ $name ] === ( $have[ $name ] ?? 0 ) )
				? $free[0]
				: self::distinguish( $tag, $free, $source );
			if ( null === $pick ) {
				return null;
			}
			$map[ $j ] = $pick + 1;
			$cursor    = $pick + 1;
		}
		return $map;
	}

	/**
	 * Rule 3 of renumber(): the one source tag among $free that $tag is.
	 *
	 * @param int[]    $free   indices into $source, unused, same name as $tag
	 * @param string[] $source normalised source tags
	 */
	private static function distinguish( string $tag, array $free, array $source ): ?int {
		// THE BYTES, ENTITY-DECODED ON BOTH SIDES. What `split()` receives has been
		// through `wp_kses`, which rewrites `&#039;` as `&apos;`, and what the source
		// stores has been through `esc_attr`: raw equality would refuse at serve (for
		// ever) two emphases told apart by a `title` with an apostrophe, which every
		// write gate accepted.
		$want = self::decoded( $tag );
		foreach ( $free as $i ) {
			if ( self::decoded( $source[ $i ] ) === $want ) {
				return $i;
			}
		}
		$href = self::attribute( $tag, 'href' );
		if ( null !== $href ) {
			$hits = array_values( array_filter( $free, static fn( int $i ): bool => self::attribute( $source[ $i ], 'href' ) === $href ) );
			if ( 1 === count( $hits ) ) {
				return $hits[0];
			}
			if ( count( $hits ) > 1 ) {
				// AMBIGUOUS ONLY IF THEY DIFFER. Two links to the same page that are
				// identical to each other are interchangeable — the page prints the
				// same bytes whichever child is emitted — which is the byte tier's own
				// rule; refusing them would serve the source language for ever.
				$first = self::decoded( $source[ $hits[0] ] );
				foreach ( $hits as $i ) {
					if ( self::decoded( $source[ $i ] ) !== $first ) {
						return null; // genuinely two different wrappers: never guessed
					}
				}
				return $hits[0];
			}
			// A tag that carries an href is decided by it, or by nothing: falling through to the
			// class tier could serve another link's address around these words.
			return null;
		}
		// THE CLASS SET, EMPTY INCLUDED — as the bar's mirror matches it (keep in step).
		// This tier is only reached when bytes and href have already failed, so
		// admitting the empty set cannot widen what they answer.
		$class = self::classSet( $tag );
		$hits  = array_values( array_filter( $free, static fn( int $i ): bool => self::classSet( $source[ $i ] ) === $class ) );
		if ( 1 === count( $hits ) ) {
			return $hits[0];
		}
		return null;
	}

	/** A tag with its entity references resolved — the form both sides of a serve agree on. */
	private static function decoded( string $tag ): string {
		return html_entity_decode( $tag, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** One attribute's value, entity-decoded; null when the tag does not carry it. */
	private static function attribute( string $tag, string $name ): ?string {
		if ( 1 !== preg_match( '/\s' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m ) ) {
			return null;
		}
		$value = $m[1] !== '' ? $m[1] : ( ( $m[2] ?? '' ) !== '' ? $m[2] : ( $m[3] ?? '' ) );
		return html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** @return string[] the class tokens, sorted and unique — empty when there is no class */
	private static function classSet( string $tag ): array {
		$class = self::attribute( $tag, 'class' );
		if ( null === $class ) {
			return array();
		}
		$set = array_values( array_unique( preg_split( '/\s+/', trim( $class ) ) ?: array() ) );
		$set = array_values( array_filter( $set, static fn( string $c ): bool => '' !== $c ) );
		sort( $set );
		return $set;
	}

	/**
	 * Does the translation, entity-decoded, gain a placeholder its source lacks? EtchParagraph::split decodes, and
	 * Etch then resolves `{…}` and runs shortcodes, so `&#91;gallery&#93;` would render.
	 */
	public static function decodedPlaceholderParity( string $source, string $text ): bool {
		$hasher = new Hasher(); // stateless: skeleton() is a pure function of its input
		[ , $have ] = $hasher->skeleton( html_entity_decode( $source, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		[ , $got ]  = $hasher->skeleton( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), array( TranslationWrite::class, 'literal' ) );
		foreach ( $got as $placeholder ) {
			$at = array_search( $placeholder, $have, true );
			if ( false === $at ) {
				return false;
			}
			unset( $have[ $at ] );
		}
		return true;
	}

	/**
	 * A block's inner HTML as a marked sentence (see Marks), with the source's tags beside it,
	 * so rebuilding never uses anything a translator typed.
	 *
	 * @return array{marked:string,tags:string[]}|null Null when not representable as paired marks (the caller leaves the row alone).
	 */
	public static function toMarks( string $html ): ?array {
		$tags   = array();
		$marked = '';
		$open   = array();
		$last   = 0;
		if ( preg_match_all( self::TAG_RE, $html, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[0] as $hit ) {
				$whole   = (string) $hit[0];
				$at      = (int) $hit[1];
				$marked .= substr( $html, $last, $at - $last );
				$last    = $at + strlen( $whole );
				$closing = str_starts_with( $whole, '</' );
				if ( $closing ) {
					if ( array() === $open ) {
						return null; // closed what was never opened
					}
					$idx = array_pop( $open );
					// AND IT MUST CLOSE THE TAG IT OPENED. Popping blindly would turn
					// `<strong>a<em>b</strong>c</em>` into a well-formed set of marks
					// whose numbers name the wrong tags, and the rebuild would move
					// the emphasis.
					preg_match( '/^<\/([a-zA-Z][a-zA-Z0-9]*)/', $whole, $shut );
					preg_match( '/^<([a-zA-Z][a-zA-Z0-9]*)/', $tags[ $idx - 1 ] ?? '', $was );
					if ( strtolower( $shut[1] ?? '' ) !== strtolower( $was[1] ?? '' ) ) {
						return null; // crossed tags: not representable as runs
					}
					$marked .= '{/' . $idx . '}';
					continue;
				}
				if ( str_ends_with( $whole, '/>' ) ) {
					return null; // self-closing: no run to carry, not representable
				}
				$tags[]  = $whole;
				$idx     = count( $tags );
				$open[]  = $idx;
				$marked .= '{' . $idx . '}';
			}
		}
		$marked .= substr( $html, $last );
		if ( array() !== $open ) {
			return null; // left open
		}
		return Marks::valid( $marked ) ? array( 'marked' => $marked, 'tags' => $tags ) : null;
	}

	/**
	 * The inverse: a marked sentence back into HTML, using the SOURCE's tags.
	 *
	 * @param string[] $tags
	 */
	public static function fromMarks( string $marked, array $tags ): ?string {
		if ( ! Marks::valid( $marked ) ) {
			return null;
		}
		$out = (string) preg_replace_callback(
			'/\{(\/?)(\d+)\}/',
			static function ( array $m ) use ( $tags ): string {
				$i = (int) $m[2];
				if ( ! isset( $tags[ $i - 1 ] ) ) {
					return "\0BAD\0";
				}
				if ( '' === $m[1] ) {
					return $tags[ $i - 1 ];
				}
				preg_match( '/^<([a-zA-Z][a-zA-Z0-9]*)/', $tags[ $i - 1 ], $name );
				return '</' . strtolower( $name[1] ?? '' ) . '>';
			},
			$marked
		);
		return str_contains( $out, "\0BAD\0" ) ? null : $out;
	}
}
