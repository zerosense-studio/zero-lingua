<?php
/**
 * How much text a search would read, and the limit past which it is core's alone (L26895): the
 * cost of a search is its LIKE over the text of one language (the served translations; in the
 * default, zl_strings), so the bytes of each are measured once a day on WP-cron and kept
 * autoloaded. A search reads the stored figure, never counts. No figure yet: under the limit.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Search;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\Upgrader;
use ZeroLingua\Store\SearchClause;

final class SearchSize {

	/**
	 * Bytes a search may read: a language's served text, and the source texts (its LIKE is the
	 * cheaper one). Three words stay within ~230 ms more on the slowest engine measured (MySQL 8.4).
	 */
	public const LIMIT        = 4 * 1048576;
	public const SOURCE_LIMIT = 10 * 1048576;

	/** What `zero_lingua/search_limit` cannot go under: a mistaken 0 or -1 must not turn search off. */
	public const FLOOR = 1048576;

	public static function register(): void {
		add_action( Persisted::SEARCH_SIZE_RUN, array( self::class, 'measure' ) );
		add_action( 'admin_init', array( self::class, 'arm' ) );
		FulltextIndex::register();
	}

	public static function arm(): void {
		if ( false === wp_next_scheduled( Persisted::SEARCH_SIZE_RUN ) ) {
			wp_schedule_event( time(), 'daily', Persisted::SEARCH_SIZE_RUN );
		}
	}

	/** One scan of each table: language => bytes served, '' => the source texts' bytes. */
	public static function measure(): void {
		if ( Upgrader::schemaReady() ) {
			update_option( Persisted::SEARCH_SIZE, SearchClause::sizes(), true );
			$over = self::overLanguages();
			if ( array() !== $over || FulltextIndex::enabled() ) {
				FulltextIndex::arm( array() !== $over ? $over : null );
			}
		}
	}

	public static function limit( string $lang ): int {
		$filtered = Hooks::filter( 'zero_lingua/search_limit', '' === $lang ? self::SOURCE_LIMIT : self::LIMIT, $lang );
		return max( self::FLOOR, is_numeric( $filtered ) ? (int) $filtered : 0 );
	}

	/** Does this language ('' the default's source) hold more text than a search may read? */
	public static function over( string $lang ): bool {
		return array() !== self::overLanguages( $lang );
	}

	/** @return string[] the languages ('' the default's source) past the limit, from the stored figure */
	public static function overLanguages( ?string $only = null ): array {
		if ( function_exists( 'wp_load_alloptions' ) && ! isset( $GLOBALS['__zl_test_options'] ) && ! array_key_exists( Persisted::SEARCH_SIZE, wp_load_alloptions() ) ) {
			return array();
		}
		$sizes = get_option( Persisted::SEARCH_SIZE, array() );
		return ! is_array( $sizes ) ? array() : ( null !== $only
			? ( isset( $sizes[ $only ] ) && (int) $sizes[ $only ] > self::limit( $only ) ? array( $only ) : array() )
			: array_map( 'strval', array_keys( array_filter( $sizes, static fn( $bytes, $lang ): bool => (int) $bytes > self::limit( (string) $lang ), ARRAY_FILTER_USE_BOTH ) ) ) );
	}
}
