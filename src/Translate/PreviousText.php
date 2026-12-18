<?php
/**
 * A changed text keeps serving the translation of the text it replaced until its own is served (Marco, 03-11,
 * DECISIONS L26423).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Detect\RoleSwap;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Store\SavedBack;
use ZeroLingua\Store\TranslationMemory;

final class PreviousText {

	/** Shared words a pair needs (Dice): half. A sentence added keeps its paragraph; a rewrite does not. */
	private const LIKENESS = 0.5;

	/** More texts than this leaving or coming at one save is a rewrite, not an edit: nothing pairs. */
	private const MOST = 50;

	public function __construct( private readonly TranslationMemory $tm ) {}

	/**
	 * Carry, for one save's difference (StringMembership::replacePost()), every pair's served translation into
	 * each language where the new text has none of its own.
	 *
	 * @param string[] $leaving
	 * @param string[] $coming
	 * @return int rows written
	 */
	public function carry( array $leaving, array $coming, int $post = 0 ): int {
		if ( array() === $leaving || array() === $coming ) {
			return 0;
		}
		$served = $this->tm->rows()->servedRowsForHashes( $leaving );
		if ( array() === $served ) {
			return 0;
		}
		$sources = $this->tm->rows()->sourcesForHashes( array_merge( array_keys( $served ), $coming ) );
		$back    = self::savedBack( $served, $sources, $coming );
		// Our own undo of a role swap writes a translation back on purpose; a post written in that language too.
		foreach ( array() === $back || RoleSwap::busy() ? array() : $back as $new => [ $lang, $old ] ) {
			if ( $lang !== get_post_meta( $post, ContentLanguages::WRITTEN_META, true ) ) {
				SavedBack::note( (string) $new, $lang, $post, $old, $sources[ $new ] );
			}
		}
		if ( count( $leaving ) > self::MOST || count( $coming ) > self::MOST ) {
			return 0;
		}
		$pairs   = self::pairs( array_intersect_key( $sources, $served ), array_intersect_key( $sources, array_flip( $coming ) ) );
		$own     = array() === $pairs ? array() : $this->tm->rows()->servedRowsForHashes( array_keys( $pairs ) );
		$written = 0;
		foreach ( $pairs as $new => $old ) {
			foreach ( $served[ $old ] as $lang => $row ) {
				if ( '' === ( $own[ $new ][ $lang ]['context'] ?? null ) ) {
					continue; // the new text is served its own translation
				}
				$text = InlineHtml::withSourceTags( $sources[ $old ], $row['text'], InlineHtml::parseOrder( $row['order'] ) );
				if ( null === $text || null !== TranslationWrite::guardText( TranslationWrite::verdicts( $sources[ $new ], $text, true ) ) ) {
					continue;
				}
				$written += $this->tm->writer()->setPrevious( (string) $new, (string) $lang, $text, $row['origin'], $row['ai_model'], $row['review'] ) ? 1 : 0;
			}
		}
		return $written;
	}

	/**
	 * Each text that came which is EXACTLY a served translation of one that left (L26873), links'
	 * addresses aside (served, they are the language's own): new hash => [language, old hash]. Pure.
	 *
	 * @param array<string,array<string,array{text:string,order:?string}>> $served old hash => lang => row
	 * @param array<string,string>                                        $sources hash => source
	 * @param string[]                                                    $coming
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function savedBack( array $served, array $sources, array $coming ): array {
		$key   = static fn( string $text ): string => (string) preg_replace( '/\bhref="[^"]*"/i', 'href=""', $text );
		$known = array();
		foreach ( $served as $old => $langs ) {
			foreach ( $langs as $lang => $row ) {
				$text = InlineHtml::withSourceTags( $sources[ $old ] ?? '', $row['text'], InlineHtml::parseOrder( $row['order'] ) );
				if ( isset( $sources[ $old ] ) && null !== $text && $text !== $sources[ $old ] ) {
					$known[ $key( $text ) ] = array( (string) $lang, (string) $old );
				}
			}
		}
		$coming = array_intersect_key( $sources, array_flip( $coming ) );
		return array_filter( array_map( static fn( string $s ): ?array => $known[ $key( $s ) ] ?? null, $coming ) );
	}

	/**
	 * Which text that left each text that came replaces, by shared words (Dice over word counts): likeliest first,
	 * each text once.
	 *
	 * @param array<string,string> $old hash => source
	 * @param array<string,string> $new hash => source
	 * @return array<string,string> new hash => old hash
	 */
	public static function pairs( array $old, array $new ): array {
		$words  = static function ( string $text ): array {
			preg_match_all( '/[\p{L}\p{N}]+/u', mb_strtolower( strip_tags( $text ) ), $m );
			// …and each tag by its name: a paragraph pairs with its paragraph, not its own plain description.
			preg_match_all( '/<([a-z][a-z0-9]*)\b/i', $text, $t );
			return array_count_values( array_merge( $m[0], array_map( static fn( string $n ): string => '<' . strtolower( $n ), $t[1] ) ) );
		};
		$old    = array_map( $words, $old );
		$scores = array();
		foreach ( array_map( $words, $new ) as $n => $nw ) {
			foreach ( $old as $o => $ow ) {
				$total  = array_sum( $nw ) + array_sum( $ow );
				$shared = 0;
				foreach ( array_intersect_key( $nw, $ow ) as $word => $count ) {
					$shared += min( $count, $ow[ $word ] );
				}
				if ( $total > 0 && 2 * $shared / $total >= self::LIKENESS ) {
					$scores[] = array( 2 * $shared / $total, (string) $n, (string) $o );
				}
			}
		}
		usort( $scores, static fn( array $a, array $b ): int => $b[0] <=> $a[0] );
		$out   = array();
		$taken = array();
		foreach ( $scores as $k => [ $score, $n, $o ] ) {
			if ( isset( $out[ $n ] ) || isset( $taken[ $o ] ) ) {
				continue;
			}
			foreach ( $scores as $j => [ $other, $n2, $o2 ] ) {
				if ( $j !== $k && $other === $score && ( $n2 === $n xor $o2 === $o ) && ! isset( $out[ $n2 ] ) && ! isset( $taken[ $o2 ] ) ) {
					continue 2;
				}
			}
			$out[ $n ]   = $o;
			$taken[ $o ] = true;
		}
		return $out;
	}
}
