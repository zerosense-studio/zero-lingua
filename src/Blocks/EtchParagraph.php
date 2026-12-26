<?php
/**
 * The Etch paragraph as one unit: an `etch/element` with inline structure is one row, its inner HTML as
 * `core/paragraph` stores it (L13769). compose() holds the rules and renders byte for byte what
 * Etch prints, so the HTML seam finds it by V identity; split() cuts a translation back in ITS order
 * (renumbered against the source, `mark_order` for PLAN-DEUDA D60) so the caller rebuilds the children. A balanced
 * subset of tags serves (L13979); an invented, crossed or ambiguous tag serves the source whole.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Blocks;

use ZeroLingua\Translate\ClassicContent;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\InlineHtml;
use ZeroLingua\Translate\Marks;
use ZeroLingua\Translate\TranslationWrite;

final class EtchParagraph {

	/** The inline elements a paragraph may hold. Deliberately the phrasing set, no void tags. */
	private const INLINE = array(
		'a'      => true,
		'strong' => true,
		'em'     => true,
		'b'      => true,
		'i'      => true,
		'u'      => true,
		's'      => true,
		'span'   => true,
		'mark'   => true,
		'code'   => true,
		'small'  => true,
		'sub'    => true,
		'sup'    => true,
		'abbr'   => true,
		'cite'   => true,
		'q'      => true,
		'time'   => true,
	);

	private Extractor $extractor;

	/** For split()'s decoded-placeholder check; `skeleton()` is a pure function of its input. */
	private Hasher $hasher;

	/**
	 * The extractor is only asked one thing — «is this run a string on its own»
	 * (`unit()`) — and that question is stateless, so a caller with no extractor at
	 * hand (the format registry builds its formats before any extractor exists)
	 * gets a fresh one. Same rule, same hasher, same answer.
	 */
	public function __construct( ?Extractor $extractor = null, ?Hasher $hasher = null ) {
		$this->hasher    = $hasher ?? new Hasher();
		$this->extractor = $extractor ?? new Extractor( $this->hasher );
	}

	/**
	 * The unit's bytes and the runs they were built from. `$textFor( path ) => string|null` substitutes a run's
	 * text (a translation) — null keeps the source.
	 *
	 * @param array<string,mixed>            $block
	 * @param null|callable(string):(?string) $textFor
	 * @return array{html:string,runs:array<int,array{path:string,text:string,lead:string,trail:string,index:int|null}>,tags:array<int,string>}|null
	 */
	public function compose( array $block, ?callable $textFor = null, bool $allow_placeholders = false ): ?array {
		$bname = is_scalar( $block['blockName'] ?? null ) ? (string) $block['blockName'] : '';
		if ( 'etch/element' !== $bname && ( ! $allow_placeholders || 'etch/dynamic-element' !== $bname ) ) {
			return null;
		}
		$b_attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$tag     = is_scalar( $b_attrs['tag'] ?? null ) ? strtolower( (string) $b_attrs['tag'] ) : '';
		if ( '' === $tag || ! ClassicContent::isUnitTag( $tag ) ) {
			return null;
		}
		$children = $block['innerBlocks'] ?? array();
		if ( ! is_array( $children ) || array() === $children ) {
			return null;
		}
		$html  = '';
		$runs  = array();
		$tags  = array();
		$prev  = 'start';
		$rows  = 0; // runs that are a string on their own — what must be ≥ 2 to be worth composing
		foreach ( $children as $i => $child ) {
			if ( ! is_array( $child ) ) {
				return null;
			}
			$name = (string) ( $child['blockName'] ?? '' );
			if ( 'etch/text' === $name ) {
				$run = $this->run( $child, (string) $i, null, $textFor, $allow_placeholders );
				if ( null === $run ) {
					return null;
				}
				if ( ! $run['blank'] ) {
					if ( ! $allow_placeholders && 'run' === $prev ) {
						return null; // two runs touching: nothing in a translation could separate them
					}
					$prev   = 'run';
					$runs[] = $run['run'];
					$rows  += $run['row'] ? 1 : 0;
				}
				$html .= $run['html'];
				continue;
			}
			if ( 'etch/element' !== $name && ( ! $allow_placeholders || 'etch/dynamic-element' !== $name ) ) {
				return null;
			}
			$inline = strtolower( (string) ( $child['attrs']['tag'] ?? '' ) );
			if ( ! isset( self::INLINE[ $inline ] ) ) {
				return null;
			}
			$open = $this->opener( $inline, $child, $allow_placeholders );
			if ( null === $open ) {
				return null;
			}
			$kids = $child['innerBlocks'] ?? array();
			if ( ! is_array( $kids ) || 1 !== count( $kids ) ) {
				return null;
			}
			$kid = reset( $kids );
			if ( ! is_array( $kid ) || 'etch/text' !== ( $kid['blockName'] ?? '' ) ) {
				return null;
			}
			$index = count( $tags ) + 1;
			$run   = $this->run( $kid, $i . '.' . (string) key( $kids ), $index, $textFor, $allow_placeholders );
			if ( null === $run || $run['blank'] || ! $run['row'] ) {
				// An empty wrapper, or one whose words are not a string on their own (`<em>!</em>`),
				// is refused: a mark stands for words a translator works on (chip, pill, split).
				// Prose between the marks may be rowless; a mark may not.
				return null;
			}
			$tags[] = $open;
			$runs[] = $run['run'];
			++$rows;
			$html  .= $open . $run['html'] . '</' . $inline . '>';
			$prev   = 'wrapper';
		}
		// TWO STRINGS, not two runs. A rowless run (a trailing `.`) is carried as
		// bytes and cannot be the reason a paragraph composes: the gain is joining
		// what WERE two rows into one sentence, and a sentence that was one row
		// plus a period is not that.
		if ( $rows < 2 ) {
			return null;
		}
		// Ask the joined bytes again: `Hasher::EXPR_RE` matches ACROSS a wrapper's tags
		// (`see [note` + `<a>…</a>` + ` here]`), and a placeholder that swallows a link is
		// refused by Resolver. Any placeholder here keeps the per-run shape.
		$whole = $this->extractor->unit( $html );
		if ( null === $whole || ( ! $allow_placeholders && array() !== $whole['placeholders'] ) ) {
			return null;
		}
		return array(
			'html' => $html,
			'runs' => $runs,
			'tags' => $tags,
		);
	}

	/**
	 * A translation of the unit, cut into pieces in the TRANSLATION's order.
	 *
	 * @param array<string,mixed>                                                                                                      $block      The SOURCE element, as parsed.
	 * @param string                                                                                                                   $translated The translation as swap() receives it (HTML, post-kses).
	 * @param int[]|null                                                                                                               $openers    Source wrapper (1-based) each translation tag IS, from `mark_order` (PLAN-DEUDA D60).
	 * @param array{html:string,runs:array<int,array{path:string,text:string,lead:string,trail:string,index:int|null}>,tags:array<int,string>}|null $source     Pre-composed source from compose(), when the caller already computed it.
	 * @return array<int,array{index:int|null,text:string}>|null `index` is the source wrapper (null = prose), `text` decoded with its own whitespace. Null serves the source.
	 */
	public function split( array $block, string $translated, ?array $openers = null, ?array $source = null ): ?array {
		$source ??= $this->compose( $block );
		if ( null === $source ) {
			return null;
		}
		if ( ! InlineHtml::namesSurvive( $source['html'], $translated ) ) {
			return null;
		}
		$marked = InlineHtml::toMarks( $translated );
		if ( null === $marked ) {
			return null;
		}
		$runs = Marks::runs( (string) $marked['marked'] );
		if ( null === $runs ) {
			return null;
		}
		// The translation's own numbering → the source's wrapper indices. THE ROW'S ORDER
		// when the serve rule handed it over (PLAN-DEUDA D60: a translation that moved its marks is
		// served by the order written with it, never re-read from bytes); otherwise the
		// one renumbering rule, InlineHtml::renumber, which reads them in order. Null
		// when a kept tag cannot be told from the one that was cleared.
		$map = ( null !== $openers && count( $openers ) === count( $marked['tags'] ) )
			? array_values( $openers )
			: InlineHtml::renumber( $source['tags'], $marked['tags'] );
		if ( null === $map ) {
			return null;
		}
		$wrappers = count( $source['tags'] );
		$out      = array();
		$taken    = array();
		foreach ( $runs as $run ) {
			$text = html_entity_decode( (string) $run['text'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			// RULE 4'S MIRROR. The decode is what Etch needs (it escapes again), and
			// it is also what turns `&#91;gallery&#93;` into a shortcode Etch runs at
			// render. Every write gate asks
			// InlineHtml::decodedPlaceholderParity first; this is the fail-safe for a
			// row that reached the store some other way.
			[ , $gained ] = $this->hasher->skeleton( $text, array( TranslationWrite::class, 'literal' ) );
			if ( array() !== $gained ) {
				return null;
			}
			if ( null === $run['index'] ) {
				$out[] = array(
					'index' => null,
					'text'  => $text,
				);
				continue;
			}
			$index = (int) ( $map[ (int) $run['index'] - 1 ] ?? 0 );
			if ( $index < 1 || $index > $wrappers || isset( $taken[ $index ] ) || '' === trim( $text ) ) {
				return null; // a wrapper the source does not have, answered twice, or emptied
			}
			$taken[ $index ] = true;
			$out[]           = array(
				'index' => $index,
				'text'  => $text,
			);
		}
		return $out;
	}

	/**
	 * One run: its rendered bytes and its bookkeeping. `row` says whether the run is a string on its own.
	 *
	 * @param array<string,mixed>            $child
	 * @param null|callable(string):(?string) $textFor
	 * @return array{html:string,blank:bool,row:bool,run:array{path:string,text:string,lead:string,trail:string,index:int|null}}|null
	 */
	private function run( array $child, string $path, ?int $index, ?callable $textFor, bool $allow_placeholders = false ): ?array {
		$attrs   = is_array( $child['attrs'] ?? null ) ? $child['attrs'] : array();
		$content = $attrs['content'] ?? '';
		if ( ! is_string( $content ) ) {
			return null;
		}
		if ( ! empty( $child['innerBlocks'] ) ) {
			return null; // a run with children is not a run
		}
		$blank = '' === trim( $content );
		$row   = false;
		if ( ! $blank ) {
			$unit  = $this->extractor->unit( $content );
			$found = null !== $unit ? $unit['placeholders'] : $this->hasher->skeleton( $content )[1];
			if ( ! $allow_placeholders && array() !== $found ) {
				return null;
			}
			$row = ( null !== $unit && ( $allow_placeholders || array() === $found ) )
				|| ( $allow_placeholders && array() !== $found );
		}
		$lead  = substr( $content, 0, strlen( $content ) - strlen( ltrim( $content ) ) );
		$trail = $blank ? '' : substr( $content, strlen( rtrim( $content ) ) );
		$text  = trim( $content );
		if ( ! $blank && null !== $textFor ) {
			$swapped = $textFor( $path );
			if ( is_string( $swapped ) ) {
				$text = trim( $swapped );
			}
		}
		$printed = $blank ? $content : $lead . $text . $trail;
		return array(
			'html'  => htmlspecialchars( $printed, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ),
			'blank' => $blank,
			'row'   => $row,
			'run'   => array(
				'path'  => $path,
				'text'  => $text,
				'lead'  => $lead,
				'trail' => $trail,
				'index' => $index,
			),
		);
	}

	/**
	 * The opening tag as Etch 1.6.7 prints it, after `ElementAttributes::from_array()`'s normalisation,
	 * so the bytes equal the page's: an invalid name is dropped, non-URL strings are trimmed and
	 * `TRUE`/`False` lowercased, bools print `true`/`false`, a null value is DROPPED (Etch skips it,
	 * and `data-x=""` would miss the seam's V identity), URL values stay as is, `data-etch-note` never prints.
	 *
	 * @param array<string,mixed> $child
	 */
	private function opener( string $tag, array $child, bool $allow_placeholders = false ): ?string {
		$c_attrs = is_array( $child['attrs'] ?? null ) ? $child['attrs'] : array();
		$attrs   = $c_attrs['attributes'] ?? array();
		if ( ! is_array( $attrs ) ) {
			return null;
		}
		$out = '<' . $tag;
		foreach ( $attrs as $name => $value ) {
			if ( ! is_string( $name ) ) {
				continue;
			}
			$name = trim( $name );
			if ( '' === $name || 'data-etch-note' === $name || 1 !== preg_match( '/^[a-zA-Z_:@][a-zA-Z0-9_:.\-@]*$/', $name ) ) {
				continue;
			}
			if ( is_array( $value ) || is_object( $value ) ) {
				return null;
			}
			if ( null === $value ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$value = $value ? 'true' : 'false';
			} elseif ( is_int( $value ) || is_float( $value ) ) {
				$value = (string) $value;
			} elseif ( in_array( $name, array( 'href', 'src', 'poster', 'action' ), true ) ) {
				$value = (string) $value;
			} else {
				$value = trim( (string) $value );
				$lower = strtolower( $value );
				if ( 'true' === $lower || 'false' === $lower ) {
					$value = $lower;
				}
			}
			if ( ! $allow_placeholders && 1 === preg_match( '/[{}\[\]]/', $name . $value ) ) {
				return null; // rule 5: an expression or a shortcode in an attribute is resolved at render; the bytes would not be ours
			}
			$out .= ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		return $out . '>';
	}
}
