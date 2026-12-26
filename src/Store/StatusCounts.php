<?php
/**
 * The counts a status asks: the wp-admin filter's fold, the status prime and the translated/approved counts
 * (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Seo\OriginalOnly;
use ZeroLingua\Translate\Extractor;

final class StatusCounts {

	public function __construct( private readonly MemoryState $state ) {}

	/**
	 * The wp-admin language filter's fold, as a subquery: post ids with nothing owed in $lang ($done) or something
	 * owed (L15388).
	 *
	 * @param string[] $post_types
	 * @param bool     $work    planning work (`translate --all`): figures with a unit still owe.
	 * @param string   $held_by Status::SHOWN_META: a page whose loops show an owed post is owed (decision 16).
	 * @param string   $within  a prepared condition on `sp` that narrows the fold (postsOwedAmong()).
	 * @param string   $from    a FROM item ending in `sp`, never a derived table named `sp` (MariaDB misreads the HAVING).
	 */
	public function owedPostIdsSql( string $lang, bool $done, array $post_types = array(), bool $work = false, string $held_by = '', string $within = '', string $from = '' ): string {
		global $wpdb;
		$sp = Schema::stringPost();
		$tr = Schema::translations();
		$st = Schema::strings();
		list( $join, $type_args ) = self::membershipTypeJoin( $post_types );
		// Every term is non-NULL: SUM() skips a NULL, which would read as «nothing owed».
		// Before the seal's columns exist (Schema::has()), only the lock excuses a row.
		$sealed = Schema::has( Schema::MACHINE_SINCE );
		// …and a text written in $lang while it has no row there (L27077), as completenessOf().
		$written = Schema::has( Schema::WRITTEN_IN_SINCE ) ? (string) $wpdb->prepare( ' OR ( zls.written_in = %s AND t.hash IS NULL )', $lang ) : '';
		$owed   = '( t.hash IS NULL OR NOT ( ' . MemoryState::approvedSql( 't.review' ) . ' ) )'
			. " AND NOT EXISTS ( SELECT 1 FROM {$st} zls WHERE zls.hash = sp.hash"
			. ( $sealed ? ' AND ( zls.locked = 1' . $written . ' OR ( zls.machine_rule = ' . Extractor::MACHINE_RULE . ' AND ( ' . ( $work ? '' : 'zls.machine = ' . Extractor::FIGURE . ' OR ' ) . '( zls.machine = ' . Extractor::MACHINE . ' AND t.hash IS NULL ) ) ) ) )' : ' AND zls.locked = 1 )' );
		// postsOwedAmong() ($within) asks HOW each post owes too, in the same pass: `owes` is 2 while
		// an owed row has no text at all (work for the AI), 1 when every owed row is a draft.
		$sql = 'SELECT sp.post_id' . ( '' === $within ? '' : ", MAX( IF( {$owed}, 1 + ( t.hash IS NULL ), 0 ) ) AS owes" ) . '
		        FROM ' . ( '' === $from ? "{$sp} sp" : $from ) . "
		        LEFT JOIN {$tr} t ON t.hash = sp.hash AND t.lang = %s AND t.context = '' AND " . MemoryState::hasTextSql( 't.text' ) . "
		        {$join}" . ( '' === $within ? '' : "
		        WHERE {$within}" ) . '
		        GROUP BY sp.post_id
		        HAVING ' . ( '' === $within ? "SUM( {$owed} ) " : 'owes ' ) . ( $done ? '= 0' : '> 0' );
		$flags   = PostAbsent::flags();
		$refused = static fn( string $id ): string => OriginalOnly::postClause( $id ) . ( 0 !== ( $flags & PostAbsent::ROWS ) ? ( new PostAbsent() )->antiJoin( $id, $lang ) : '' )
			. ( 0 !== ( $flags & PostAbsent::WRITTEN ) ? (string) $wpdb->prepare( " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} zl_w WHERE zl_w.post_id = {$id} AND zl_w.meta_key = %s AND zl_w.meta_value = %s )", ContentLanguages::WRITTEN_META, $lang ) : '' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// After the prepare: both pieces come prepared, and HAVING is the statement's last clause.
		$own = (string) $wpdb->prepare( $sql, ...array_merge( array( $lang ), $type_args ) ) . $refused( 'sp.post_id' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( '' === $held_by || $work ) {
			return $own;
		}
		$cards = $this->owedPostIdsSql( $lang, false, array(), false, '', '', (string) $wpdb->prepare( "( SELECT DISTINCT CAST( SUBSTRING_INDEX( s.meta_value, ':', -1 ) AS UNSIGNED ) AS id FROM {$wpdb->postmeta} s WHERE s.meta_key = %s ) ids STRAIGHT_JOIN {$sp} sp ON sp.post_id = ids.id", $held_by ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		list( $page_join, $page_args ) = self::membershipTypeJoin( $post_types, 'm.post_id' );
		// The pages with rows in $lang (`123`, or `es:123` for $lang only), of the screen's type, owing it.
		$pages = static fn( string $joined ): string => "SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m " . ( array() === $page_args ? '' : (string) $wpdb->prepare( $page_join, ...$page_args ) ) . $joined // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			. (string) $wpdb->prepare( " WHERE m.meta_key = %s AND ( LOCATE( ':', m.meta_value ) = 0 OR SUBSTRING_INDEX( m.meta_value, ':', 1 ) = %s )", $held_by, $lang ) . $refused( 'm.post_id' );
		$held  = $pages( " INNER JOIN ( {$cards} ) c ON c.post_id = CAST( SUBSTRING_INDEX( m.meta_value, ':', -1 ) AS UNSIGNED )" );
		return $done
			? "SELECT z.post_id FROM ( {$own} UNION " . $pages( '' ) . " AND NOT EXISTS ( SELECT 1 FROM {$sp} x WHERE x.post_id = m.post_id ) ) z WHERE z.post_id NOT IN ( {$held} )"
			: "SELECT z.post_id FROM ( {$own} UNION {$held} ) z";
	}

	/**
	 * owedPostIdsSql(), run — the ids, in id order, for the callers that hold a list rather than a query (`wp
	 * zero-lingua`, and every check that compares this against the fold it replaced).
	 *
	 * @param string[] $post_types
	 * @return int[]
	 */
	public function postIdsOwed( string $lang, bool $done, array $post_types = array(), bool $work = false, string $held_by = '' ): array {
		global $wpdb;
		// By the answer's own column: with $held_by the statement reads a UNION.
		return array_map( 'intval', (array) $wpdb->get_col( $this->owedPostIdsSql( $lang, $done, $post_types, $work, $held_by ) . ' ORDER BY post_id' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Which of these posts owe work in $lang (the posts a page's loops show, decision 16): the filter's fold
	 * narrowed to them, memoised per (language, post) until markDirty().
	 *
	 * @param int[]                   $post_ids
	 * @param (callable():int[])|null $with
	 * @return int[]
	 */
	public function postsOwedAmong( array $post_ids, string $lang, ?callable $with = null, bool $drafts = false ): array {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		$memo     = $this->state->owed_posts[ $lang ] ?? array();
		$ask      = array_values( array_diff( $post_ids, array_keys( $memo ) ) );
		if ( array() !== $ask ) {
			global $wpdb;
			$ask   = null === $with ? $ask : array_values( array_diff( array_unique( array_merge( $ask, $with() ) ), array_keys( $memo ) ) );
			$memo += array_fill_keys( $ask, 0 );
			$sql   = $this->owedPostIdsSql( $lang, false, array(), false, '', (string) $wpdb->prepare( 'sp.post_id IN ( ' . MemoryState::placeholders( count( $ask ), '%d', ', ' ) . ' )', ...$ask ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$memo[ (int) $row['post_id'] ] = (int) $row['owes'];
			}
			$this->state->owed_posts[ $lang ] = $memo;
		}
		return array_values( array_filter( $post_ids, static fn( int $id ): bool => $drafts ? 1 === ( $memo[ $id ] ?? 0 ) : ( $memo[ $id ] ?? 0 ) > 0 ) );
	}

	/**
	 * Answer countTranslatedAmong()/countApprovedAmong() for a whole page of items from one query instead of two
	 * per item per language (tests/scale-check.php sees the difference).
	 *
	 * @param string[] $hashes
	 */
	/** @param string[] $hashes */
	public function primeStatus( array $hashes, string $lang ): void {
		$this->primeStatusMany( $hashes, '' === $lang ? array() : array( $lang ) );
	}

	/**
	 * primeStatus() for several languages in one statement (lang IN (...)).
	 *
	 * @param string[] $hashes
	 * @param string[] $langs
	 */
	public function primeStatusMany( array $hashes, array $langs ): void {
		$hashes = MemoryState::cleanStrings( $hashes );
		$langs  = MemoryState::cleanStrings( $langs );
		if ( empty( $hashes ) || empty( $langs ) ) {
			return;
		}
		global $wpdb;
		$in_h     = MemoryState::placeholders( count( $hashes ) );
		$lang_sql = 1 === count( $langs ) ? 'lang = %s' : 'lang IN (' . MemoryState::placeholders( count( $langs ) ) . ')';
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT hash, lang, review FROM ' . Schema::translations() . " WHERE hash IN ({$in_h}) AND {$lang_sql} AND context = '' AND " . MemoryState::hasTextSql(), ...array_merge( $hashes, $langs ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- placeholders built above
		$maps     = array_fill_keys( $langs, array_fill_keys( $hashes, null ) );
		foreach ( $rows as $row ) {
			$l = (string) ( $row['lang'] ?? $langs[0] );
			if ( isset( $maps[ $l ] ) ) {
				$maps[ $l ][ (string) $row['hash'] ] = (string) $row['review'];
			}
		}
		foreach ( $maps as $lang => $map ) {
			$this->state->status_primed[ $lang ] = array_merge( $this->state->status_primed[ $lang ] ?? array(), $map );
		}
	}

	/**
	 * The same prime for a caller whose set is the whole scan (`/mcp/pending-overview`): the set is derived in SQL
	 * from membership, not sent as a hash list that grows with the catalog.
	 *
	 * @param string[] $post_queries `WP_Query::$request` of every scanned type, SQL_CALC_FOUND_ROWS already stripped.
	 * @param string[] $post_types   The scanned universe's post types (Hub::searchTypes()).
	 */
	public function primeStatusForScan( array $post_queries, array $post_types, string $lang ): void {
		$post_queries = array_values( array_filter( array_map( 'strval', $post_queries ) ) );
		$post_types   = array_values( array_filter( array_map( 'strval', $post_types ) ) );
		if ( empty( $post_queries ) || empty( $post_types ) || '' === $lang ) {
			return;
		}
		global $wpdb;
		$table  = Schema::translations();
		$map    = Schema::stringPost();
		// `%%` because the scan's SQL goes THROUGH prepare(): a `posts_where` filter
		// that adds a LIKE puts a literal `%` in there, and prepare() would read it as
		// a placeholder and mangle the statement. This is the documented escape.
		$scan   = str_replace( '%', '%%', '( ' . implode( ' ) UNION ALL ( ', $post_queries ) . ' )' );
		$types  = MemoryState::placeholders( count( $post_types ) );
		$rows   = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.hash, t.review FROM {$table} t
				 WHERE t.lang = %s AND t.context = '' AND " . MemoryState::hasTextSql( 't.text' ) . "
				   AND ( EXISTS (
				           SELECT 1 FROM {$map} sp
				            WHERE sp.hash = t.hash AND sp.post_id IN ( SELECT z.ID FROM ( {$scan} ) z )
				         )
				         OR NOT EXISTS (
				           SELECT 1 FROM {$map} sp2
				             JOIN {$wpdb->posts} p2 ON p2.ID = sp2.post_id
				              AND p2.post_status = 'publish' AND p2.post_type IN ({$types})
				            WHERE sp2.hash = t.hash
				         ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				...array_merge( array( $lang ), $post_types )
			),
			ARRAY_A
		);
		// No seeding pass: countPrimed() reads a missing key and a null the same way. The
		// language is marked as scanned, so a hash this map lacks is not asked again (primeUnasked()).
		$primed = $this->state->status_primed[ $lang ] ?? array();
		foreach ( $rows as $row ) {
			$primed[ (string) $row['hash'] ] = (string) $row['review'];
		}
		$this->state->status_primed[ $lang ]  = $primed;
		$this->state->status_scanned[ $lang ] = true;
	}

	/**
	 * The lock and the source text of every hash a scan's posts carry, in one read, derived from the scan's own
	 * SELECT as in primeStatusForScan(). NULLs when a hash has no source row (not locked, not a machine value).
	 *
	 * @param string[] $post_queries `WP_Query::$request` of every scanned type, SQL_CALC_FOUND_ROWS already stripped.
	 * @return array<string,array{locked:bool,source:?string,written:string}> hash => its lock, its source text (null: no row) and the language it is written in
	 */
	public function lockAndSourceForScan( array $post_queries ): array {
		$post_queries = array_values( array_filter( array_map( 'strval', $post_queries ) ) );
		if ( empty( $post_queries ) ) {
			return array();
		}
		global $wpdb;
		$map     = Schema::stringPost();
		$strings = Schema::strings();
		// Not through prepare(): nothing here is a value, and the scan's text may carry
		// a literal `%` from a `posts_where` LIKE that prepare() would mangle.
		$scan    = '( ' . implode( ' ) UNION ALL ( ', $post_queries ) . ' )';
		$written = Schema::has( Schema::WRITTEN_IN_SINCE ) ? ', s.written_in' : '';
		$rows    = (array) $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $written is a column name or nothing
			"SELECT m.hash, s.locked, s.source_text{$written}
			 FROM ( SELECT DISTINCT sp.hash FROM {$map} sp WHERE sp.post_id IN ( SELECT z.ID FROM ( {$scan} ) z ) ) m
			 LEFT JOIN {$strings} s ON s.hash = m.hash", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['hash'] ] = array(
				'locked' => 1 === (int) ( $row['locked'] ?? 0 ),
				'source' => null === ( $row['source_text'] ?? null ) ? null : (string) $row['source_text'],
				'written' => (string) ( $row['written_in'] ?? '' ),
			);
		}
		return $out;
	}

	/** Drop every primed status — any write may have moved one. */
	public function forgetPrimedStatus(): void {
		$this->state->status_primed  = array();
		$this->state->status_scanned = array();
	}

	/**
	 * A hash a listed prime never named is asked of the database, not read as untranslated: one read for the
	 * hashes the map lacks, joined into the map.
	 *
	 * @param string[] $hashes
	 */
	private function primeUnasked( array $hashes, string $lang ): void {
		if ( isset( $this->state->status_scanned[ $lang ] ) ) {
			return;
		}
		$known   = $this->state->status_primed[ $lang ] ?? array();
		$unasked = array();
		foreach ( $hashes as $h ) {
			if ( ! array_key_exists( (string) $h, $known ) ) {
				$unasked[] = (string) $h;
			}
		}
		if ( array() !== $unasked ) {
			$this->primeStatus( $unasked, $lang );
		}
	}

	/**
	 * Count $hashes in a primed map of review words: rows with a text ($unread null — a prime never files an empty
	 * one, see hasTextSql()), served rows (false) or served unread (true).
	 *
	 * @param array<string,string|null> $map
	 * @param string[]                  $hashes
	 */
	private static function countPrimed( array $map, array $hashes, ?bool $unread ): int {
		$n = 0;
		foreach ( $hashes as $h ) {
			$v = $map[ (string) $h ] ?? null;
			if ( null !== $v && ( null === $unread || ( $unread ? TranslationMemory::REVIEW_AUTO === $v : TranslationMemory::isApprovedState( $v ) ) ) ) {
				++$n;
			}
		}
		return $n;
	}

	/** @param string[] $hashes */
	public function countTranslatedAmong( array $hashes, string $lang ): int {
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( empty( $hashes ) ) {
			return 0;
		}
		if ( isset( $this->state->status_primed[ $lang ] ) ) {
			$this->primeUnasked( $hashes, $lang );
			return self::countPrimed( $this->state->status_primed[ $lang ], $hashes, null );
		}
		global $wpdb;
		$table        = Schema::translations();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		$args         = array_merge( $hashes, array( $lang ) );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE hash IN ({$placeholders}) AND lang = %s AND context = '' AND " . MemoryState::hasTextSql(),
				...$args
			)
		);
	}

	/**
	 * How many of the given hashes have an approved translation for a language (served: `approved` or `auto`);
	 * with $unread, those served that nobody read (`auto`: «to approve · live», L26722).
	 *
	 * @param string[] $hashes
	 */
	public function countApprovedAmong( array $hashes, string $lang, bool $unread = false ): int {
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( empty( $hashes ) ) {
			return 0;
		}
		if ( isset( $this->state->status_primed[ $lang ] ) ) {
			$this->primeUnasked( $hashes, $lang );
			return self::countPrimed( $this->state->status_primed[ $lang ], $hashes, $unread );
		}
		global $wpdb;
		$table        = Schema::translations();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		$args         = array_merge( $hashes, array( $lang ) );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE hash IN ({$placeholders}) AND lang = %s AND context = '' AND " . MemoryState::hasTextSql() . ' AND ' . ( $unread ? "review = '" . TranslationMemory::REVIEW_AUTO . "'" : MemoryState::approvedSql() ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL fragments, values bound
				...$args
			)
		);
	}

	/**
	 * The screen's post-type narrowing for a read over the membership table aliased
	 * `sp`: a JOIN on the posts table and its placeholders, or nothing at all when
	 * no type is given (the CLI asks about the whole site, and a membership row
	 * whose post no longer exists is counted like any other).
	 *
	 * @param string[] $post_types
	 * @param string   $id         The post id column to join on: `m.post_id` for the pages a loop holds.
	 * @return array{0:string,1:string[]}
	 */
	private static function membershipTypeJoin( array $post_types, string $id = 'sp.post_id' ): array {
		global $wpdb;
		$types = MemoryState::cleanStrings( $post_types );
		if ( empty( $types ) ) {
			return array( '', array() );
		}
		return array(
			'JOIN ' . $wpdb->posts . ' p ON p.ID = ' . $id . ' AND p.post_type IN ( ' . MemoryState::placeholders( count( $types ), '%s', ', ' ) . ' )',
			$types,
		);
	}
}
