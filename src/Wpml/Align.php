<?php
/**
 * Pair a WPML copy with its original, text by text; what cannot be paired is returned, not guessed.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Bricks\Components;
use ZeroLingua\Bricks\Frontier;
use ZeroLingua\Bricks\GlobalElements;
use ZeroLingua\Elementor\Frontier as ElementorFrontier;

final class Align {

	/**
	 * @param array<string,string> $source key => raw text
	 * @param array<string,string> $target key => raw text
	 * @return array{pairs:list<array{key:string,source:string,target:string}>,source_only:array<string,string>,target_only:array<string,string>}
	 */
	public static function byKey( array $source, array $target ): array {
		$pairs = array();
		foreach ( $source as $key => $text ) {
			if ( array_key_exists( $key, $target ) ) {
				$pairs[] = array( 'key' => (string) $key, 'source' => $text, 'target' => $target[ $key ] );
			}
		}
		return array(
			'pairs'       => $pairs,
			'source_only' => array_diff_key( $source, $target ),
			'target_only' => array_diff_key( $target, $source ),
		);
	}

	/**
	 * @param list<string> $source
	 * @param list<string> $target
	 * @return array{pairs:list<array{key:string,source:string,target:string}>,source_only:array<int|string,string>,target_only:array<int|string,string>}
	 */
	public static function byPosition( array $source, array $target ): array {
		$source = array_values( $source );
		$target = array_values( $target );
		if ( count( $source ) !== count( $target ) ) {
			return array(
				'pairs'       => array(),
				'source_only' => $source,
				'target_only' => $target,
			);
		}
		$pairs = array();
		foreach ( $source as $i => $text ) {
			$pairs[] = array( 'key' => (string) $i, 'source' => $text, 'target' => $target[ $i ] );
		}
		return array( 'pairs' => $pairs, 'source_only' => array(), 'target_only' => array() );
	}

	/**
	 * byPosition() for a block tree. The same shape (kind of block at every position) pairs by position; another
	 * shape only when the lengths say nothing moved (shifted()), otherwise byLength() (`by_length`).
	 *
	 * @param list<array{0:string,1:string}> $source [kind of block, text]
	 * @param list<array{0:string,1:string}> $target [kind of block, text]
	 * @return array{pairs:list<array{key:string,source:string,target:string,by_length?:true}>,source_only:array<int|string,string>,target_only:array<int|string,string>,by_length?:bool}
	 */
	public static function byShape( array $source, array $target ): array {
		$source = array_values( $source );
		$target = array_values( $target );
		$texts  = array( array_column( $source, 1 ), array_column( $target, 1 ) );
		if ( array_column( $source, 0 ) !== array_column( $target, 0 ) && ( count( $source ) !== count( $target ) || self::shifted( $texts[0], $texts[1] ) ) ) {
			return array( 'by_length' => true ) + self::byLength( $source, $target );
		}
		$out = self::byPosition( $texts[0], $texts[1] );
		foreach ( self::moved( $texts[0], $texts[1] ) as $i ) {
			$out['pairs'][ $i ]['by_length'] = true;
		}
		return $out;
	}

	/** Runs of 1-1 pairs shorter than this are not taken (byLength()). */
	private const RUN = 3;

	/** How much dearer every alignment that pairs a source text with ANOTHER text must be (byLength()). */
	private const MARGIN = 1.0;

	/** The most cells (texts × texts) byLength() aligns: a larger page pairs nothing. */
	private const CELLS = 250000;

	/**
	 * Pairs a merged/split copy by text lengths (Gale & Church dynamic programme), keeping only
	 * the safe pairs: one-to-one inside a run of at least three, same figures both sides, lengths
	 * within 2.5x, no alternative within MARGIN, and no name that says otherwise (crossed()). A wrong
	 * pair of legal text weighs more than an untranslated paragraph. The import serves these unreviewed.
	 *
	 * @param list<array{0:string,1:string}> $source [kind of block, text]
	 * @param list<array{0:string,1:string}> $target [kind of block, text]
	 * @return array{pairs:list<array{key:string,source:string,target:string}>,source_only:array<int,string>,target_only:array<int,string>}
	 */
	public static function byLength( array $source, array $target ): array {
		$facts = static function ( array $texts ): array {
			$out = array();
			foreach ( array_values( $texts ) as $i => [ $kind, $text ] ) {
				preg_match_all( '/\d+/', self::plain( (string) $text ), $m );
				sort( $m[0] );
				$out[ $i ] = array( (string) $kind, mb_strlen( self::plain( (string) $text ) ) + 1, $m[0] );
			}
			return $out;
		};
		$texts     = array( array_values( array_column( $source, 1 ) ), array_values( array_column( $target, 1 ) ) );
		[ $a, $b ] = array( $facts( $source ), $facts( $target ) );
		[ $n, $m ] = array( count( $a ), count( $b ) );
		if ( $n * $m > self::CELLS ) {
			return array( 'pairs' => array(), 'source_only' => $texts[0], 'target_only' => $texts[1] );
		}
		$ln    = static fn( int $x, int $y ): float => 2 * abs( log( $x / $y ) );
		$one   = static fn( int $i, int $j ): float => $ln( $a[ $i ][1], $b[ $j ][1] ) + ( $a[ $i ][0] === $b[ $j ][0] ? 0 : 0.5 );
		$steps = static function ( int $i, int $j ) use ( $a, $b, $n, $m, $ln, $one ): array {
			$out = array();
			if ( $i < $n && $j < $m ) {
				$out[] = array( 1, 1, $one( $i, $j ) );
			}
			if ( $i < $n ) {
				$out[] = array( 1, 0, 2.5 );
			}
			if ( $j < $m ) {
				$out[] = array( 0, 1, 2.5 );
			}
			if ( $i + 1 < $n && $j < $m ) {
				$out[] = array( 2, 1, $ln( $a[ $i ][1] + $a[ $i + 1 ][1], $b[ $j ][1] ) + 1 );
			}
			if ( $i < $n && $j + 1 < $m ) {
				$out[] = array( 1, 2, $ln( $a[ $i ][1], $b[ $j ][1] + $b[ $j + 1 ][1] ) + 1 );
			}
			return $out;
		};
		// The cheapest alignment of the first i and j texts ($cost, and the cell it came from, i(m+1)+j), and
		// of what is left after them ($rest).
		$cost = array_fill( 0, $n + 1, array_fill( 0, $m + 1, INF ) );
		$rest = $cost;
		$back = array();
		$cost[0][0]   = 0.0;
		$rest[ $n ][ $m ] = 0.0;
		for ( $i = 0; $i <= $n; $i++ ) {
			for ( $j = 0; $j <= $m; $j++ ) {
				foreach ( INF === $cost[ $i ][ $j ] ? array() : $steps( $i, $j ) as [ $di, $dj, $c ] ) {
					if ( $cost[ $i ][ $j ] + $c < $cost[ $i + $di ][ $j + $dj ] ) {
						$cost[ $i + $di ][ $j + $dj ] = $cost[ $i ][ $j ] + $c;
						$back[ $i + $di ][ $j + $dj ] = $i * ( $m + 1 ) + $j;
					}
				}
			}
		}
		for ( $i = $n; $i >= 0; $i-- ) {
			for ( $j = $m; $j >= 0; $j-- ) {
				foreach ( $steps( $i, $j ) as [ $di, $dj, $c ] ) {
					$rest[ $i ][ $j ] = min( $rest[ $i ][ $j ], $rest[ $i + $di ][ $j + $dj ] + $c );
				}
			}
		}
		// What pairing $si with any other text costs at best, over the best alignment.
		$elsewhere = static function ( int $si, int $ti ) use ( $cost, $rest, $m, $n, $one ): float {
			$best = INF;
			for ( $j = 0; $j < $m; $j++ ) {
				if ( $j !== $ti ) {
					$best = min( $best, $cost[ $si ][ $j ] + $one( $si, $j ) + $rest[ $si + 1 ][ $j + 1 ] );
				}
			}
			return $best - $cost[ $n ][ $m ];
		};
		// The alignment, first step first, then the one-to-one runs of RUN or more.
		$path = array();
		for ( [ $i, $j ] = array( $n, $m ); $i + $j > 0; [ $i, $j ] = $from ) {
			$from = array( intdiv( $back[ $i ][ $j ], $m + 1 ), $back[ $i ][ $j ] % ( $m + 1 ) );
			array_unshift( $path, array( $from, array( $i, $j ) ) );
		}
		$taken = array();
		$run   = array();
		foreach ( array_merge( $path, array( null ) ) as $step ) {
			if ( null !== $step && $step[1][0] - $step[0][0] === 1 && $step[1][1] - $step[0][1] === 1 ) {
				$run[] = $step[0];
				continue;
			}
			foreach ( count( $run ) >= self::RUN ? $run : array() as [ $si, $ti ] ) {
				if ( $a[ $si ][2] === $b[ $ti ][2] && $ln( $a[ $si ][1], $b[ $ti ][1] ) <= 2 * log( 2.5 ) && $elsewhere( $si, $ti ) >= self::MARGIN ) {
					$taken[ $si ] = $ti;
				}
			}
			$run = array();
		}
		$taken = array_diff_key( $taken, self::crossed( $texts[0], $texts[1], $taken ) );
		$pairs = array();
		foreach ( $taken as $si => $ti ) {
			$pairs[] = array( 'key' => (string) $si, 'source' => (string) $texts[0][ $si ], 'target' => (string) $texts[1][ $ti ] );
		}
		return array(
			'pairs'       => $pairs,
			'source_only' => array_diff_key( $texts[0], $taken ),
			'target_only' => array_diff_key( $texts[1], array_flip( $taken ) ),
		);
	}

	/**
	 * The pairs NAMES contradict: a word that one text of each side says, capitalised, and those two are not the pair.
	 * As many names said by both texts of the pair outweigh them («Teatro» is a word in one language, a name in
	 * another), unless the other pair the name points at falls: then the two were swapped.
	 *
	 * @param array<int,string> $source
	 * @param array<int,string> $target
	 * @param array<int,int>    $pairs source index => target index
	 * @return array<int,true> source index => true
	 */
	private static function crossed( array $source, array $target, array $pairs ): array {
		$said = array();
		foreach ( array( $source, $target ) as $side => $texts ) {
			foreach ( $texts as $i => $text ) {
				preg_match_all( '/(?<!\pL)\pL{4,}/u', self::plain( $text ), $m );
				foreach ( $m[0] as $word ) {
					$low                         = mb_strtolower( $word );
					$said[ $low ][ $side ][ $i ] = ( $said[ $low ][ $side ][ $i ] ?? false ) || mb_substr( $low, 0, 1 ) !== mb_substr( $word, 0, 1 );
				}
			}
		}
		$whose = array_flip( $pairs );
		$votes = array();
		$swaps = array();
		foreach ( $said as $by ) {
			[ $s, $t ] = array( $by[0] ?? array(), $by[1] ?? array() );
			if ( array( true ) !== array_values( $s ) || array( true ) !== array_values( $t ) ) {
				continue;
			}
			[ $si, $ti ] = array( (int) key( $s ), (int) key( $t ) );
			$says        = ( $pairs[ $si ] ?? null ) === $ti ? 1 : -1;
			$both        = array_unique( array( $si, $whose[ $ti ] ?? $si ) );
			foreach ( $both as $i ) {
				$votes[ $i ] = ( $votes[ $i ] ?? 0 ) + $says;
			}
			if ( $says < 0 ) {
				$swaps[] = $both;
			}
		}
		$out = array();
		foreach ( $swaps as $both ) {
			if ( min( array_map( static fn( int $i ): int => $votes[ $i ], $both ) ) < 0 ) {
				$out += array_fill_keys( $both, true );
			}
		}
		return $out;
	}

	/**
	 * The lines of two lists paired one by one whose order the copy changed: from the first a name contradicts to the last.
	 *
	 * @param array<int,string> $source
	 * @param array<int,string> $target
	 * @return list<int>
	 */
	private static function moved( array $source, array $target ): array {
		$at = array_keys( self::crossed( $source, $target, array_keys( $source ) ) );
		return array() === $at ? array() : range( min( $at ), max( $at ) );
	}

	/** What a text says: tags out, entities read (shifted(), byLength()). */
	private static function plain( string $text ): string {
		return trim( html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Do two lists of the same length read as SHIFTED — the n-th text of one not the n-th of the other? A text and
	 * its translation are of a size; a heading against a paragraph is not.
	 *
	 * @param list<string> $source
	 * @param list<string> $target
	 */
	public static function shifted( array $source, array $target ): bool {
		$out = 0;
		foreach ( $source as $i => $text ) {
			$a = mb_strlen( self::plain( (string) $text ) );
			$b = mb_strlen( self::plain( (string) ( $target[ $i ] ?? '' ) ) );
			if ( max( $a, $b ) >= 12 && max( $a, $b ) > 3 * max( 1, min( $a, $b ) ) ) {
				++$out;
			}
		}
		return $out > max( 2, intdiv( count( $source ), 10 ) );
	}

	/**
	 * Two Bricks trees (flat node lists, same concatenation order both sides).
	 *
	 * @param list<array<string,mixed>> $source_nodes
	 * @param list<array<string,mixed>> $target_nodes
	 * @param null|callable(array<string,mixed>):list<array{path:string,value:string}> $strings
	 *        what a node says; defaults to the collector's own reading (Frontier + component overrides)
	 * @return array{pairs:list<array{key:string,source:string,target:string,by_length?:true}>,source_only:array<string,string>,target_only:array<string,string>,by_position:int}
	 */
	public static function bricks( array $source_nodes, array $target_nodes, ?callable $strings = null ): array {
		$strings ??= array( self::class, 'nodeStrings' );

		$source_ids = array_diff_key( self::byId( $source_nodes ), Frontier::refusedIn( $source_nodes ) );
		$target_ids = array_diff_key( self::byId( $target_nodes ), Frontier::refusedIn( $target_nodes ) );
		$refused    = array_diff_key( self::byId( $source_nodes ), $source_ids );
		$refused_in = array_diff_key( self::byId( $target_nodes ), $target_ids );

		$read = static fn( array $node ): array => array_map(
			static fn( array $s ): array => array(
				'path'  => (string) $s['path'],
				'value' => (string) $s['value'],
				'html'  => Frontier::isHtml( (string) ( $node['name'] ?? '' ), (string) $s['path'] ),
				'el'    => (string) ( $node['name'] ?? '' ),
			),
			$strings( $node )
		);
		return self::pairTreeNodes(
			$source_ids,
			$target_ids,
			$refused,
			$refused_in,
			static fn( array $n ): string => is_scalar( $n['name'] ?? null ) ? (string) $n['name'] : '',
			$read,
			static fn( string $el, string $path, string $text ): ?array => Frontier::pieces( $el, $path, $text ),
			false
		);
	}

	/**
	 * Two Elementor `_elementor_data` trees (nested `elements[]`).
	 *
	 * @param array<int,array<string,mixed>> $source_tree
	 * @param array<int,array<string,mixed>> $target_tree
	 * @return array{pairs:list<array{key:string,source:string,target:string,by_length?:true}>,source_only:array<string,string>,target_only:array<string,string>,by_position:int}
	 */
	public static function elementor( array $source_tree, array $target_tree ): array {
		$s_kept = $s_refused = $t_kept = $t_refused = array();
		$s_pos  = $t_pos = 0;
		self::flattenElementor( $source_tree, $s_kept, $s_refused, $s_pos );
		self::flattenElementor( $target_tree, $t_kept, $t_refused, $t_pos );

		$kind = static fn( array $n ): string => is_string( $n['widgetType'] ?? null ) && '' !== $n['widgetType']
			? $n['widgetType']
			: ( is_string( $n['elType'] ?? null ) && '' !== $n['elType'] ? 'el:' . $n['elType'] : '' );
		$read = static fn( array $node ): array => array_map(
			static fn( array $s ): array => array( 'path' => (string) $s['path'], 'value' => (string) $s['value'], 'html' => 'html' === $s['kind'], 'el' => 'html' ),
			ElementorFrontier::stringsIn( $node )
		);
		return self::pairTreeNodes(
			$s_kept,
			$t_kept,
			$s_refused,
			$t_refused,
			$kind,
			$read,
			static fn( string $el, string $path, string $text ): array => ElementorFrontier::pieces( $el, $text ),
			true
		);
	}

	/**
	 * Shared builder-tree pairing: match by id, then unmatched nodes by position per type, then
	 * paragraph-split `html` fields when both sides cut into the same count, and by length when not (`by_length` on the pair).
	 *
	 * @param array<string,array<string,mixed>>                                          $s_kept
	 * @param array<string,array<string,mixed>>                                          $t_kept
	 * @param array<string,mixed>                                                        $s_refused
	 * @param array<string,mixed>                                                        $t_refused
	 * @param callable(array<string,mixed>):string                                       $kind
	 * @param callable(array<string,mixed>):list<array{path:string,value:string,html:bool,el:string}> $read
	 * @param callable(string,string,string):(?list<string>)                             $split
	 * @return array{pairs:list<array{key:string,source:string,target:string,by_length?:true}>,source_only:array<string,string>,target_only:array<string,string>,by_position:int}
	 */
	private static function pairTreeNodes( array $s_kept, array $t_kept, array $s_refused, array $t_refused, callable $kind, callable $read, callable $split, bool $skip_empty_loose ): array {
		$s_str   = array_map( $read, $s_kept );
		$t_str   = array_map( $read, $t_kept );
		$s_loose = $t_loose = $map = array();
		foreach ( $s_kept as $id => $node ) {
			if ( isset( $t_kept[ $id ] ) ) {
				$map[ $id ] = $id;
			} elseif ( ! isset( $t_refused[ $id ] ) && ( ! $skip_empty_loose || array() !== $s_str[ $id ] ) ) {
				$s_loose[ $kind( $node ) ][] = $id;
			}
		}
		foreach ( $t_kept as $id => $node ) {
			if ( ! isset( $s_kept[ $id ] ) && ! isset( $s_refused[ $id ] ) && ( ! $skip_empty_loose || array() !== $t_str[ $id ] ) ) {
				$t_loose[ $kind( $node ) ][] = $id;
			}
		}
		$by_position = 0;
		$review      = array(); // element id, or key of a paragraph => true: paired in another order (moved()), served and to review
		$says        = static fn( array $ids, array $of ): array => array_map( static fn( $id ): string => implode( "\n", array_column( $of[ $id ], 'value' ) ), $ids );
		foreach ( $s_loose as $type => $ids ) {
			foreach ( self::moved( $says( $ids, $s_str ), $says( $t_loose[ $type ] ?? array(), $t_str ) ) as $i ) {
				$review[ $ids[ $i ] ] = true;
			}
			foreach ( $ids as $i => $id ) {
				if ( isset( $t_loose[ $type ][ $i ] ) ) {
					$map[ $id ] = $t_loose[ $type ][ $i ];
					unset( $t_loose[ $type ][ $i ] );
					++$by_position;
				}
			}
		}

		$source = $target = $html = array();
		foreach ( $s_str as $id => $items ) {
			$occ = array();
			foreach ( $items as $item ) {
				$path           = $item['path'];
				$idx            = $occ[ $path ] ?? 0;
				$occ[ $path ]   = $idx + 1;
				$key            = $id . '|' . $path . ( $idx > 0 ? '[' . $idx . ']' : '' );
				$source[ $key ] = $item['value'];
				if ( $item['html'] ) {
					$html[ $key ] = array( $item['el'], $path );
				}
			}
		}
		$claimed = array_flip( $map );
		foreach ( $t_str as $id => $items ) {
			$as = $claimed[ $id ] ?? $id;
			if ( isset( $s_refused[ $as ] ) ) {
				continue;
			}
			$occ = array();
			foreach ( $items as $item ) {
				$path           = $item['path'];
				$idx            = $occ[ $path ] ?? 0;
				$occ[ $path ]   = $idx + 1;
				$key            = $as . '|' . $path . ( $idx > 0 ? '[' . $idx . ']' : '' );
				$target[ $key ] = $item['value'];
			}
		}

		$cut = static function ( array $texts, bool $mine ) use ( $html, $source, $target, $split, &$review ): array {
			$out = array();
			foreach ( $texts as $key => $text ) {
				$meta   = $html[ $key ] ?? null;
				$pieces = null === $meta ? null : $split( $meta[0], $meta[1], $text );
				$other  = null === $meta || ! isset( ( $mine ? $target : $source )[ $key ] ) ? null : $split( $meta[0], $meta[1], ( $mine ? $target : $source )[ $key ] );
				if ( null === $pieces || ( ! $mine && count( $pieces ) !== count( (array) $other ) ) ) {
					$out[ $key ] = $text;
					continue;
				}
				foreach ( $pieces as $i => $piece ) {
					$out[ $key . '#' . $i ] = $piece;
				}
				foreach ( $mine ? array() : self::moved( (array) $other, $pieces ) as $i ) {
					$review[ $key . '#' . $i ] = true;
				}
			}
			return $out;
		};
		$cut_target = $cut( $target, false );
		$cut_source = $cut( $source, true );
		$out        = self::byKey( $cut_source, $cut_target );
		foreach ( $out['pairs'] as $n => $pair ) {
			if ( isset( $review[ $pair['key'] ] ) || isset( $review[ strstr( $pair['key'], '|', true ) ] ) ) {
				$out['pairs'][ $n ]['by_length'] = true;
			}
		}
		// Another number of paragraphs on each side: what the lengths pair safely, as byShape() does for a block body.
		foreach ( array_intersect_key( $html, $target, $out['target_only'] ) as $key => [ $el, $path ] ) {
			$pieces = array_map( static fn( string $text ): array => array_map( static fn( string $piece ): array => array( '', $piece ), $split( $el, $path, $text ) ?? array() ), array( $source[ $key ], $target[ $key ] ) );
			$near   = self::byLength( ...$pieces );
			unset( $out['target_only'][ $key ] );
			foreach ( $near['target_only'] as $i => $text ) {
				$out['target_only'][ $key . '#' . $i ] = $text;
			}
			foreach ( $near['pairs'] as $pair ) {
				$out['pairs'][] = array( 'key' => $key . '#' . $pair['key'], 'by_length' => true ) + $pair;
				unset( $out['source_only'][ $key . '#' . $pair['key'] ] );
			}
		}
		$out['by_position'] = $by_position;
		return $out;
	}

	/**
	 * @param array<int,mixed>                  $nodes
	 * @param array<string,array<string,mixed>> $kept
	 * @param array<string,true>                $refused
	 */
	private static function flattenElementor( array $nodes, array &$kept, array &$refused, int &$pos, bool $under_refused = false ): void {
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$id   = isset( $node['id'] ) && is_string( $node['id'] ) && '' !== $node['id'] ? $node['id'] : '#' . $pos;
			++$pos;
			$deny = $under_refused || ElementorFrontier::refuses( $node );
			if ( $deny ) {
				$refused[ $id ] = true;
			} else {
				$kept[ $id ] = $node;
			}
			if ( is_array( $node['elements'] ?? null ) && array() !== $node['elements'] ) {
				self::flattenElementor( $node['elements'], $kept, $refused, $pos, $deny );
			}
		}
	}

	/**
	 * Every string leaf of a stored field value, keyed by its path. A Meta Box group (`secciones`, `faqs`) is a
	 * nested array; a clone is a list. Non-strings are not texts and are skipped.
	 *
	 * @param mixed $value
	 * @return array<string,string>
	 */
	public static function leaves( $value, string $prefix = '' ): array {
		if ( is_string( $value ) ) {
			return array( $prefix => $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $k => $v ) {
			$out += self::leaves( $v, '' === $prefix ? (string) $k : $prefix . '.' . $k );
		}
		return $out;
	}

	/**
	 * leaves() of a meta key's ROWS on both sides (get_post_meta( …, false ), meta_id order).
	 *
	 * @param list<mixed> $source
	 * @param list<mixed> $target
	 * @return array{0:array<string,string>,1:array<string,string>}
	 */
	public static function rows( array $source, array $target ): array {
		if ( count( $source ) > 1 || count( $target ) > 1 ) {
			return array( self::leaves( array_values( $source ) ), count( $source ) === count( $target ) ? self::leaves( array_values( $target ) ) : array() );
		}
		return array( self::leaves( $source[0] ?? null ), self::leaves( $target[0] ?? null ) );
	}

	/**
	 * What the collector reads from a node (Documents::unitsFor()): the allow-listed settings —
	 * none of a node that names a global element, which Bricks renders in its place
	 * (GlobalElements::rendersInPlaceOf()) — and a component instance's overrides.
	 *
	 * @param array<string,mixed> $node
	 * @return list<array{path:string,value:string}>
	 */
	public static function nodeStrings( array $node ): array {
		$out = GlobalElements::rendersInPlaceOf( $node ) ? array() : Frontier::stringsIn( $node );
		foreach ( Components::instanceStrings( $node ) as $i => $override ) {
			$out[] = array( 'path' => 'properties#' . $i, 'value' => (string) $override );
		}
		return $out;
	}

	/**
	 * @param list<array<string,mixed>> $nodes
	 * @return array<string,array<string,mixed>>
	 */
	private static function byId( array $nodes ): array {
		$out = array();
		foreach ( $nodes as $position => $node ) {
			$id         = isset( $node['id'] ) && is_string( $node['id'] ) && '' !== $node['id'] ? $node['id'] : '#' . $position;
			$out[ $id ] = $node;
		}
		return $out;
	}
}
