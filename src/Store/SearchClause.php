<?php
/**
 * What a search adds to core's per-term match, as SQL (Search\ServedSearch, L26722 point 8):
 * the posts whose text SERVED in a language matches (servingSql(), the previous text only while
 * its own row does not serve), or in the default the text collected. Each fragment is one
 * prepared predicate over `$wpdb->posts`, no leading OR, for core's term group.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Lang\Registry;
use ZeroLingua\Seo\OriginalOnly;

final class SearchClause {

	/**
	 * A post whose served text in $lang matches $like.
	 *
	 * @param string[] $columns core's search columns this term is matched on
	 */
	public static function served( string $lang, string $like, array $columns ): string {
		global $wpdb;
		$p   = $wpdb->posts;
		$but = OriginalOnly::postClause( "{$p}.ID" ); // those, by kept()
		if ( in_array( 'post_content', $columns, true ) ) {
			[ $from, $match ] = self::servedRow( $lang, $like, true );
			// The language's texts read once, then their posts: three times cheaper than a probe per
			// post and text (66 against 200 ms at 2,000 pages × 4 languages, MariaDB 11.8).
			return "{$p}.ID IN ( SELECT sp.post_id FROM {$from} STRAIGHT_JOIN " . Schema::stringPost() . " sp ON sp.hash = t.hash WHERE {$match} ){$but}";
		}
		[ $from, $match ] = self::servedRow( $lang, $like, false );
		$keys             = array();
		foreach ( array_intersect( array( 'post_title', 'post_excerpt' ), $columns ) as $column ) {
			$keys[] = "MD5( TRIM( {$p}.{$column} ) )";
		}
		return array() === $keys ? '' : "EXISTS ( SELECT 1 FROM {$from} WHERE t.hash IN ( " . implode( ', ', $keys ) . " ) AND {$match} ){$but}";
	}

	/**
	 * A post whose own text, as collected (zl_strings by membership), matches $like: the default
	 * language's search of what `post_content` does not hold (a Bricks tree, fields, SEO texts).
	 */
	public static function source( string $like ): string {
		global $wpdb;
		return (string) $wpdb->prepare( "{$wpdb->posts}.ID IN ( SELECT sp.post_id FROM " . Schema::strings() . ' s STRAIGHT_JOIN ' . Schema::stringPost() . ' sp ON sp.hash = s.hash WHERE s.source_text LIKE %s )', $like ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our tables
	}

	/** The posts kept in the original among those $source finds: in any language they are found by it. '' where nothing is kept. */
	public static function kept( string $source ): string {
		global $wpdb;
		$not = OriginalOnly::postClause( "{$wpdb->posts}.ID" );
		return '' === $not || '' === $source ? '' : "( {$source} AND NOT ( 1 = 1{$not} ) )";
	}

	/**
	 * A post whose indexed text in $lang ('' = default source) matches $term in BOOLEAN MODE, with
	 * `word*` prefix wildcards on words of 3+ characters. Used when SearchSize::over() is active.
	 */
	public static function fulltext( string $lang, string $term ): string {
		$boolean = self::booleanQuery( $term );
		if ( '' === $boolean ) {
			return '';
		}
		global $wpdb;
		return (string) $wpdb->prepare( "{$wpdb->posts}.ID IN ( SELECT si.post_id FROM " . Schema::searchIndex() . ' si WHERE si.lang = %s AND MATCH(si.content) AGAINST(%s IN BOOLEAN MODE) )', $lang, $boolean ) . ( '' === $lang ? '' : OriginalOnly::postClause( "{$wpdb->posts}.ID" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our table
	}

	/** InnoDB default 4+ character stopwords (`INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD`). */
	private const INNODB_STOPWORDS = array(
		'about' => true,
		'from'  => true,
		'that'  => true,
		'this'  => true,
		'what'  => true,
		'when'  => true,
		'where' => true,
		'will'  => true,
		'with'  => true,
	);

	/** Format a search term or phrase safely for MySQL/MariaDB `IN BOOLEAN MODE` (`word*` for >= 3 chars). */
	public static function booleanQuery( string $term ): string {
		$words = preg_split( '/[^\p{L}\p{N}]+/u', trim( $term ), -1, PREG_SPLIT_NO_EMPTY ) ?: array();
		if ( array() === $words ) {
			return '';
		}
		$multi = count( $words ) > 1;
		$parts = array();
		foreach ( $words as $word ) {
			$len      = mb_strlen( $word, 'UTF-8' );
			$token    = $len >= 3 ? $word . '*' : $word;
			$required = $multi && $len >= 4 && ! isset( self::INNODB_STOPWORDS[ strtolower( $word ) ] );
			$parts[]  = ( $required ? '+' : '' ) . $token;
		}
		return implode( ' ', $parts );
	}

	/**
	 * `FROM <translations> t` and the WHERE of a row that serves in $lang (and matches $like).
	 *
	 * @return array{0:string,1:string}
	 */
	private static function servedRow( string $lang, ?string $like, bool $with_slots = false ): array {
		global $wpdb;
		$tr     = Schema::translations();
		$langs  = array_merge( array( $lang ), Registry::fallbacksFor( $lang ) );
		$shadow = "t2.lang = t.lang AND t2.context = '' AND t.context = '" . TranslationMemory::PREVIOUS_CONTEXT . "'";
		if ( count( $langs ) > 1 ) {
			$arms = array( "( {$shadow} )" );
			for ( $i = 1, $n = count( $langs ); $i < $n; ++$i ) {
				$higher = array_slice( $langs, 0, $i );
				$in_hi  = MemoryState::placeholders( count( $higher ) );
				$arms[] = (string) $wpdb->prepare( "( t.lang = %s AND t2.lang IN ({$in_hi}) AND ( t2.context = t.context OR ( " . MemoryState::defaultSql( 't.context' ) . ' AND ' . MemoryState::defaultSql( 't2.context' ) . ' ) ) )', $langs[ $i ], ...$higher ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			}
			$shadow = '( ' . implode( ' OR ', $arms ) . ' )';
		}
		$from    = "{$tr} t LEFT JOIN {$tr} t2 ON t2.hash = t.hash AND {$shadow} AND " . MemoryState::approvedSql( 't2.review' ) . ' AND ' . MemoryState::hasTextSql( 't2.text' );
		$in_lang = 1 === count( $langs ) ? 't.lang = %s' : 't.lang IN (' . MemoryState::placeholders( count( $langs ) ) . ')';
		$where   = null === $like
			? $wpdb->prepare( $in_lang, ...$langs ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			: $wpdb->prepare( "{$in_lang} AND t.text LIKE %s", ...array_merge( $langs, array( $like ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$slot_own = "t.context LIKE CONCAT('slot:bricks:', sp.post_id, ':%') OR t.context LIKE CONCAT('slot:elementor:', sp.post_id, ':%') OR t.context = CONCAT('slot:post:', sp.post_id) OR t.context LIKE CONCAT('slot:post:', sp.post_id, ':%')";
		$no_slot  = "NOT EXISTS ( SELECT 1 FROM {$tr} ts WHERE ts.hash = t.hash AND ts.lang = t.lang AND " . MemoryState::approvedSql( 'ts.review' ) . ' AND ' . MemoryState::hasTextSql( 'ts.text' ) . ' AND ( ' . str_replace( 't.context', 'ts.context', $slot_own ) . ' ) )';
		$ctx      = $with_slots
			? '( ( ' . MemoryState::defaultSql( 't.context' ) . " AND {$no_slot} ) OR {$slot_own} )"
			: MemoryState::defaultSql( 't.context' );
		return array( $from, (string) $where . MemoryState::servingSql( 't' ) . " AND {$ctx} AND t2.hash IS NULL" );
	}

	/**
	 * What this post's texts serve in $lang, exactly as a visitor gets them (the previous text only
	 * behind no row of its own), for zero_lingua_post_search_text().
	 *
	 * @return string[]
	 */
	public static function servedTexts( int $post_id, string $lang ): array {
		global $wpdb;
		[ $from, $match ] = self::servedRow( $lang, null, true );
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT t.text FROM {$from} JOIN " . Schema::stringPost() . " sp ON sp.hash = t.hash WHERE sp.post_id = %d AND {$match}", $post_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- our tables, $match prepared above
	}

	/**
	 * Batched served texts in $lang for multiple posts in one query, grouped by post ID.
	 *
	 * @param int[] $post_ids
	 * @return array<int,string[]>
	 */
	public static function servedTextsForPosts( array $post_ids, string $lang ): array {
		$ids = MemoryState::cleanIds( $post_ids );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		[ $from, $match ] = self::servedRow( $lang, null, true );
		$in               = MemoryState::placeholders( count( $ids ), '%d' );
		$sql              = $wpdb->prepare( "SELECT sp.post_id, t.text FROM {$from} JOIN " . Schema::stringPost() . " sp ON sp.hash = t.hash WHERE sp.post_id IN ({$in}) AND {$match}", ...$ids ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$out              = array();
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			if ( is_array( $row ) && isset( $row['post_id'], $row['text'] ) ) {
				$out[ (int) $row['post_id'] ][] = (string) $row['text'];
			}
		}
		return $out;
	}

	/**
	 * The texts this post owns as collected, for zero_lingua_post_search_text() in the default
	 * language.
	 *
	 * @return string[]
	 */
	public static function sourceTexts( int $post_id ): array {
		global $wpdb;
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT s.source_text FROM ' . Schema::stringPost() . ' sp JOIN ' . Schema::strings() . ' s ON s.hash = sp.hash WHERE sp.post_id = %d', $post_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- our tables
	}

	/**
	 * The bytes a search reads, for Search\SearchSize: each language's approved, non-empty text
	 * (the lock left aside: an estimate), and '' => the source texts. Two scans, on WP-cron.
	 *
	 * @return array<string,int>
	 */
	public static function sizes(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT lang, SUM( LENGTH( text ) ) AS bytes FROM ' . Schema::translations() . ' WHERE ' . MemoryState::approvedSql() . ' AND ' . MemoryState::hasTextSql() . ' GROUP BY lang', ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- our tables
			$out[ (string) $row['lang'] ] = (int) $row['bytes'];
		}
		$out[''] = (int) $wpdb->get_var( 'SELECT SUM( LENGTH( source_text ) ) FROM ' . Schema::strings() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- our tables
		return $out;
	}
}
