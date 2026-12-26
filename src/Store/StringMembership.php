<?php
/**
 * String → post membership: which posts contain each source hash right now, rewritten on every save. A live
 * index, not provenance (that is `zl_strings.is_global`): empty membership never means «site-global».
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Frontend\TaxonomyTranslator;

final class StringMembership {

	/**
	 * Replace a post's full set of contributing hashes (what the seam attach()ed included).
	 *
	 * @param string[] $hashes
	 * @param array{0:string[],1:string[]}|null $moved out: the hashes that left and the ones that came
	 * @return bool whether it wrote: false when the stored set already was this one
	 */
	public function replacePost( int $post_id, array $hashes, ?array &$moved = null ): bool {
		$moved = array( array(), array() );
		global $wpdb;
		$table  = Schema::stringPost();
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( empty( $hashes ) ) {
			$gone = $this->dropPost( $post_id );
			return false === $gone || $gone > 0; // a failed delete may have moved something: say so
		}
		$held = $wpdb->get_col( $wpdb->prepare( "SELECT hash FROM {$table} WHERE post_id = %d", $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_array( $held ) || '' !== (string) $wpdb->last_error ) {
			// A read that failed proves nothing about what is held: rewritten whole.
			$wpdb->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) );
			$held = array();
		}
		$held    = array_map( 'strval', $held );
		$leaving = array_values( array_diff( $held, $hashes ) );
		$coming  = array_values( array_diff( $hashes, $held ) );
		$moved   = array( $leaving, $coming );

		if ( array() !== $leaving ) {
			self::loosen( $leaving );
			$in = MemoryState::placeholders( count( $leaving ), '%s', ', ' );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE post_id = %d AND hash IN ({$in})", array_merge( array( $post_id ), $leaving ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %s per hash
		}
		if ( array() === $coming ) {
			if ( array() !== $leaving ) {
				ServingPack::bump();
				return true;
			}
			return false; // the same set: nothing written, nothing the owners memo holds has moved
		}
		$rows   = array();
		$values = array();
		foreach ( $coming as $hash ) {
			$rows[]   = '(%s, %d)';
			$values[] = $hash;
			$values[] = $post_id;
		}
		$sql = "INSERT IGNORE INTO {$table} (hash, post_id) VALUES " . implode( ', ', $rows );
		$wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		ServingPack::bump();
		return true;
	}

	/**
	 * Do two hash lists name the same set? Order and repeats aside. Pure.
	 *
	 * @param array<int,mixed> $a
	 * @param array<int,mixed> $b
	 */
	public static function sameSet( array $a, array $b ): bool {
		$to_str = static fn( mixed $v ): string => is_scalar( $v ) ? (string) $v : '';
		$a      = array_values( array_unique( array_map( $to_str, $a ) ) );
		$b      = array_values( array_unique( array_map( $to_str, $b ) ) );
		sort( $a );
		sort( $b );
		return $a === $b;
	}

	/**
	 * Add hashes to a post's set without touching what is there (INSERT IGNORE, idempotent). For the HTML seam,
	 * which sees only part of a page: replacePost() would delete the membership the block collector built.
	 *
	 * @param string[] $hashes
	 */
	public function attach( int $post_id, array $hashes ): void {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( $post_id <= 0 || empty( $hashes ) ) {
			return;
		}
		global $wpdb;
		$table  = Schema::stringPost();
		$rows   = array();
		$values = array();
		foreach ( $hashes as $hash ) {
			$rows[]   = '(%s, %d)';
			$values[] = $hash;
			$values[] = $post_id;
		}
		$sql = "INSERT IGNORE INTO {$table} (hash, post_id) VALUES " . implode( ', ', $rows );
		$wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		ServingPack::bump();
	}

	/** Drop all membership rows for a post (on trash / delete). */
	public function forget( int $post_id ): void {
		$this->dropPost( $post_id );
	}

	/** Every pair of $post_id goes, its hashes loosened first in one UPDATE (no read): rows deleted, or false. */
	private function dropPost( int $post_id ): int|false {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::strings() . ' s JOIN ' . Schema::stringPost() . ' m ON m.hash = s.hash SET s.updated_at = NOW() WHERE m.post_id = %d AND s.is_global = 0', $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$gone = $wpdb->delete( Schema::stringPost(), array( 'post_id' => $post_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( false === $gone || $gone > 0 ) {
			ServingPack::bump();
		}
		return $gone;
	}

	/** Every tombstone's age counts from now: the upgrade that brought the orphan prune (L27003). */
	public static function loosenTombstones(): void {
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Schema::strings() . ' s SET s.updated_at = NOW() WHERE s.is_global = 0 AND NOT EXISTS (SELECT 1 FROM ' . Schema::stringPost() . ' m WHERE m.hash = s.hash)' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Hashes a post or a paragraph is about to let go of: a tombstone's age, which the orphan prune
	 * reads (Removal::forgetOrphans(), L27003), counts from now, not from when the row was written.
	 *
	 * @param string[] $hashes
	 */
	public static function loosen( array $hashes ): void {
		global $wpdb;
		foreach ( array_chunk( array_values( array_unique( $hashes ) ), 500 ) as $chunk ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::strings() . ' SET updated_at = NOW() WHERE is_global = 0 AND hash IN (' . MemoryState::placeholders( count( $chunk ) ) . ')', ...$chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Hashes a live container claims (Core\HistoryPrune): a global's `updated_at` is when it was last claimed, so
	 * a claim lost for a while (a plugin off) leaves its rows 30 days (Removal::forgetOrphans(), L27041). Weekly.
	 *
	 * @param string[] $hashes
	 */
	public static function claimed( array $hashes ): void {
		global $wpdb;
		foreach ( array_chunk( array_values( array_unique( $hashes ) ), 500 ) as $chunk ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::strings() . ' SET updated_at = NOW() WHERE is_global = 1 AND updated_at < NOW() - INTERVAL 7 DAY AND hash IN (' . MemoryState::placeholders( count( $chunk ) ) . ')', ...$chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
		}
	}

	/** Every global was claimed today: the upgrade that brought the unclaimed-global prune (L27041). */
	public static function seeGlobals(): void {
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Schema::strings() . ' SET updated_at = NOW() WHERE is_global = 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/** Drop every pair whose post no longer exists (`zl_membership_orphans_v1`). */
	public function forgetDeletedPosts(): int {
		global $wpdb;
		$table = Schema::stringPost();
		$gone = (int) $wpdb->query( "DELETE sp FROM {$table} sp LEFT JOIN {$wpdb->posts} p ON p.ID = sp.post_id WHERE p.ID IS NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( $gone > 0 ) {
			ServingPack::bump();
		}
		return $gone;
	}

	/**
	 * Every post that holds $from holds $to instead — the re-key of a content hash (Translate\IdentityRekey).
	 *
	 * @return int|null the posts moved; null when a write failed (the caller rolls the move back and retries)
	 */
	public function moveHash( string $from, string $to ): ?int {
		global $wpdb;
		$table = Schema::stringPost();
		$posts = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE hash = %s", $from ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( array() === $posts ) {
			return 0;
		}
		foreach ( $posts as $post_id ) {
			if ( false === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (hash, post_id) VALUES (%s, %d)", $to, $post_id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				return null;
			}
		}
		if ( false === $wpdb->delete( $table, array( 'hash' => $from ), array( '%s' ) ) ) {
			return null;
		}
		ServingPack::bump();
		return count( $posts );
	}

	/**
	 * The terms' claim as a joinable set: name, description and custom-field stamps, held in Store\TermClaims and
	 * joined through `wp_term_taxonomy`, so only living terms of taxonomies with a door claim.
	 */
	private static function claimJoin(): string {
		global $wpdb;
		$taxonomies = TaxonomyTranslator::panelTaxonomies();
		if ( empty( $taxonomies ) ) {
			// No door anywhere, so nothing is claimed — and a join whose ON is
			// `1 = 0` says that in the one shape every caller already reads.
			return ' LEFT JOIN ( SELECT NULL AS hash ) claimed ON 1 = 0';
		}
		$tx = implode( ', ', array_map( static fn( string $t ): string => "'" . esc_sql( $t ) . "'", $taxonomies ) );
		// The table is authoritative only once the migration flag is set: before the fill
		// runs (admin_init), an empty table looks like a site that claims nothing, so the
		// join derives the set from term meta instead.
		if ( ! get_option( 'zl_term_claims_v1' ) ) {
			$keys = implode( ', ', array_map( static fn( string $k ): string => "'" . esc_sql( $k ) . "'", TermClaims::keys() ) );
			return " LEFT JOIN ( SELECT DISTINCT tm.meta_value AS hash"
				. " FROM {$wpdb->termmeta} tm"
				. " JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy IN ( {$tx} )"
				. " WHERE tm.meta_key IN ( {$keys} ) ) claimed ON claimed.hash = s.hash";
		}
		$claims = Schema::termClaims();
		// A nested join, so the taxonomy test is part of what `claimed` is: a claim whose
		// term is gone or whose taxonomy has no door does not match.
		return " LEFT JOIN ( {$claims} claimed JOIN {$wpdb->term_taxonomy} ctt"
			. " ON ctt.term_id = claimed.term_id AND ctt.taxonomy IN ( {$tx} ) ) ON claimed.hash = s.hash";
	}

	/**
	 * Is this one hash claimed by a live term? Asked before a person removes a Strings row
	 * (`/source-rows/forget`). The same claimJoin(), matched rather than anti-joined; `LIMIT 1`
	 * makes the multiplicity harmless.
	 */
	public function claimedByTerm( string $hash ): bool {
		global $wpdb;
		$strings = Schema::strings();
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$strings} s" . self::claimJoin() . ' WHERE s.hash = %s AND claimed.hash IS NOT NULL LIMIT 1', $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- the join is claimJoin()'s own text
	}

	/** The pool's FROM clause — the strings table plus the claim it is measured against. */
	private static function poolFrom(): string {
		return Schema::strings() . ' s' . self::claimJoin();
	}

	/**
	 * One page of the site-global index, every string a site-wide collector produced, door or not. Global search
	 * reads this, not the pool: a door decides where a string is navigated, never whether it can be found.
	 *
	 * @param string[] $exclude hashes some container already emitted
	 * @return array<int,array{hash:string,source_text:string,producers:string}>
	 */
	public function index( int $limit, string $search, array $exclude = array() ): array {
		global $wpdb;
		$strings = Schema::strings();
		$where   = 'WHERE s.is_global = 1';
		$args    = array();
		// ONE LIKE PER WORD, every one of them: the stored skeleton carries a tag as `⟦0⟧`, so
		// «suchen Koch» as one LIKE would never find «Wir suchen ⟦0⟧Koch⟦1⟧». Bounded as core's
		// own search is (WP_Query::parse_search): a word said twice is one LIKE, and more than
		// nine after that are the whole phrase in one, so a pasted paragraph is not a LIKE per
		// word on every global row.
		$words = array_unique( array_filter( explode( ' ', $search ), static fn( string $word ): bool => '' !== $word ) );
		foreach ( count( $words ) > 9 ? array( $search ) : $words as $word ) {
			$where .= ' AND s.source_text LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $word ) . '%';
		}
		// Rows a container already answered for are dropped INSIDE the query, not after it.
		$exclude = MemoryState::cleanStrings( $exclude );
		if ( ! empty( $exclude ) ) {
			$where .= ' AND s.hash NOT IN ( ' . MemoryState::placeholders( count( $exclude ), '%s', ', ' ) . ' )';
			$args   = array_merge( $args, $exclude );
		}
		$args[] = max( 1, $limit );
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT s.hash, s.source_text, s.producers FROM {$strings} s {$where} ORDER BY s.source_text ASC LIMIT %d", ...$args ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);
	}

	/**
	 * The pool's one definition, shared by the list and the pill's count: site-global, in no
	 * post, claimed by no live container. The test is claim, never provenance. Term claims are
	 * joined here; the others arrive as `$exclude` from Hub::claimedElsewhere.
	 */
	private static function poolWhere(): string {
		global $wpdb;
		$map = Schema::stringPost();
		// A draft is not a door: membership counts drafts for authorization, but for listing
		// only a published post takes a string out of the Strings pill (canTranslateHash and
		// canApproveHash still read drafts).
		return "WHERE s.is_global = 1
			 AND NOT EXISTS (
				SELECT 1 FROM {$map} sp
				JOIN {$wpdb->posts} p ON p.ID = sp.post_id AND p.post_status = 'publish'
				WHERE sp.hash = s.hash
			 )
			 AND claimed.hash IS NULL
			 AND s.source_text NOT REGEXP '" . \ZeroLingua\Translate\Extractor::OPAQUE_HEX_RE . "'
			 AND s.source_text NOT REGEXP '" . \ZeroLingua\Translate\Extractor::OPAQUE_UUID_RE . "'";
	}

	/**
	 * What each kind of site-global string is, as SQL over the row `s`: one definition for the tally and the
	 * filter, the same rule Hub::stringSub() labels a row with.
	 *
	 * @return array<string,string> kind key => SQL predicate
	 */
	private static function kindSql(): array {
		return array(
			'field'    => '( s.producers & ' . Producer::FIELD . ' ) > 0',
			'code'     => '( s.producers & ' . Producer::CODE . ' ) > 0',
			'observed' => '( s.producers & ' . Producer::OBSERVED . ' ) > 0',
		);
	}

	/**
	 * Site-global source strings that live in no post: the Strings pill's contents. is_global keeps tombstones
	 * (private or deleted copy) out. `producers` rides along so the panel can label each row (Hub::stringSub()).
	 *
	 * @param string[] $exclude hashes to leave out (e.g. surfaced elsewhere)
	 * @param string[] $kinds   kind keys to keep (see KIND_SQL); empty = every kind
	 * @return array{items:array<int,array{hash:string,source_text:string,producers:string}>,total:int,kinds:array<string,int>}
	 */
	public function orphans( int $offset, int $limit, string $search, array $exclude = array(), array $kinds = array() ): array {
		global $wpdb;
		$strings = Schema::strings();
		$map     = Schema::stringPost();

		$where = self::poolWhere();
		$args  = array();
		if ( '' !== $search ) {
			$where  .= ' AND s.source_text LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $search ) . '%';
		}
		$exclude = MemoryState::cleanStrings( $exclude );
		if ( ! empty( $exclude ) ) {
			$where .= ' AND s.hash NOT IN ( ' . MemoryState::placeholders( count( $exclude ), '%s', ', ' ) . ' )';
			$args   = array_merge( $args, $exclude );
		}

		// The per-kind tallies are computed over the pool BEFORE the kind filter —
		// a chip has to say how many rows it would show, not how many are showing —
		// and in ONE query rather than a COUNT per chip.
		$sums = array();
		foreach ( array_keys( self::kindSql() ) as $kind ) {
			$sums[] = 'SUM( CASE WHEN ' . self::kindSql()[ $kind ] . ' THEN 1 ELSE 0 END ) AS k_' . $kind;
		}
		$tally_sql = 'SELECT COUNT(*) AS total, ' . implode( ', ', $sums ) . ' FROM ' . self::poolFrom() . " {$where}";
		$tally     = (array) ( $args
			? $wpdb->get_row( $wpdb->prepare( $tally_sql, ...$args ), ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			: $wpdb->get_row( $tally_sql, ARRAY_A ) );
		$counts    = array();
		foreach ( array_keys( self::kindSql() ) as $kind ) {
			$counts[ $kind ] = (int) ( $tally[ 'k_' . $kind ] ?? 0 );
		}

		// The kind filter itself, OR-ed: a row is kept if it is any of the kinds
		// asked for. Each fragment is the SAME expression the subtitle is derived
		// from, which is the whole point — a filter that selects rows by one rule
		// while the list labels them by another is a filter that hides what it
		// promises to show.
		$kinds  = array_values( array_intersect( $kinds, array_keys( self::kindSql() ) ) );
		if ( ! empty( $kinds ) ) {
			$or = array();
			foreach ( $kinds as $kind ) {
				$or[] = self::kindSql()[ $kind ];
			}
			$where .= ' AND ( ' . implode( ' OR ', $or ) . ' )';
		}

		$total = (int) ( $kinds
			? ( $args
				? $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::poolFrom() . " {$where}", ...$args ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				: $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::poolFrom() . " {$where}" ) )
			: (int) ( $tally['total'] ?? 0 ) );

		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.hash, s.source_text, s.producers FROM ' . self::poolFrom() . " {$where} ORDER BY s.updated_at DESC, s.hash LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				...array_merge( $args, array( max( 1, $limit ), max( 0, $offset ) ) )
			),
			ARRAY_A
		);

		return array( 'items' => $rows, 'total' => $total, 'kinds' => $counts );
	}

	/**
	 * The pool's kind keys — what a selector's `kinds` may name (Selector\Selector). The same list kindSql()
	 * filters by, so a kind the selector accepts is a kind the pool can narrow to.
	 *
	 * @return string[]
	 */
	public static function poolKinds(): array {
		return array_keys( self::kindSql() );
	}

	/**
	 * The pool in keyset order, for a set verb (Selector\Units), never for a list: an offset over `updated_at`
	 * moves as the verb re-stamps rows. Same pool as orphans(), by hash after the last one.
	 *
	 * @param string[] $exclude   hashes a live container claims (Hub::claimedElsewhere())
	 * @param string[] $kinds     kind keys to keep; empty = every kind
	 * @return array<string,bool> hash => is a media text, hashes ascending
	 */
	public function poolHashesAfter( string $after, int $limit, string $search, array $exclude = array(), array $kinds = array() ): array {
		global $wpdb;
		$where = self::poolWhere() . ' AND s.hash > %s';
		$args  = array( $after );
		if ( '' !== $search ) {
			$where  .= ' AND s.source_text LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $search ) . '%';
		}
		$exclude = MemoryState::cleanStrings( $exclude );
		if ( ! empty( $exclude ) ) {
			$where .= ' AND s.hash NOT IN ( ' . MemoryState::placeholders( count( $exclude ), '%s', ', ' ) . ' )';
			$args   = array_merge( $args, $exclude );
		}
		$kinds = array_values( array_intersect( $kinds, array_keys( self::kindSql() ) ) );
		if ( ! empty( $kinds ) ) {
			$or = array();
			foreach ( $kinds as $kind ) {
				$or[] = self::kindSql()[ $kind ];
			}
			$where .= ' AND ( ' . implode( ' OR ', $or ) . ' )';
		}
		$args[] = max( 1, $limit );
		$out    = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT s.hash, ( s.producers & ' . Producer::MEDIA . ' ) > 0 AS media FROM ' . self::poolFrom() . " {$where} ORDER BY s.hash ASC LIMIT %d", ...$args ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$out[ (string) $row['hash'] ] = ! empty( $row['media'] );
		}
		return $out;
	}

	/**
	 * Count for the pill badge. Takes the SAME `$exclude` the list is given, so the
	 * count never answers an easier question than the list it labels.
	 *
	 * @param string[] $exclude hashes a live container claims outside the meta tables
	 */
	public function countOrphans( array $exclude = array() ): int {
		global $wpdb;
		$strings = Schema::strings();
		$where   = self::poolWhere();
		$exclude = MemoryState::cleanStrings( $exclude );
		if ( empty( $exclude ) ) {
			return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::poolFrom() . " {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		$where .= ' AND s.hash NOT IN ( ' . MemoryState::placeholders( count( $exclude ), '%s', ', ' ) . ' )';
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::poolFrom() . " {$where}", ...$exclude ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * The posts that hold a source with markup in it (Translate\ParagraphPieces::candidates()).
	 *
	 * @return array<int,mixed>
	 */
	public function postsWithMarkup(): array {
		global $wpdb;
		$strings = Schema::strings();
		$map     = Schema::stringPost();
		return (array) $wpdb->get_col( "SELECT DISTINCT sp.post_id FROM {$map} sp JOIN {$strings} s ON s.hash = sp.hash WHERE s.source_text LIKE '%<%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table names only; a literal pattern
	}

	/**
	 * The post types of the posts that hold any string (Core\Recollector::universeTypes()).
	 *
	 * @return array<int,mixed>
	 */
	public function heldPostTypes(): array {
		global $wpdb;
		$map = Schema::stringPost();
		return (array) $wpdb->get_col( "SELECT DISTINCT p.post_type FROM {$wpdb->posts} p INNER JOIN {$map} sp ON sp.post_id = p.ID" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The hashes these posts hold, as rows of hash and post_id (Wpml\ImportRows::postRows()).
	 *
	 * @param list<int> $post_ids
	 * @return array<int,array<string,mixed>>
	 */
	public function rowsOfPosts( array $post_ids ): array {
		global $wpdb;
		$in      = implode( ',', array_map( 'intval', $post_ids ) );
		$strings = Schema::stringPost();
		return (array) $wpdb->get_results( "SELECT hash, post_id FROM {$strings} WHERE post_id IN ({$in}) ORDER BY post_id, hash", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- our table, ints.
	}
}
