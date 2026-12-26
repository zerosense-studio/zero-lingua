<?php
/**
 * Who owns a hash: site-global rows, the membership's posts, tombstones and the HTML seam's rows (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

final class Ownership {

	public function __construct( private readonly MemoryState $state ) {}

	/**
	 * Is this hash site-wide (as opposed to post-owned or a tombstone)? Memoized per
	 * request: the authorization callbacks ask about the same hashes repeatedly
	 * within one /save-translations or /approve call.
	 */
	public function isGlobal( string $hash ): bool {
		$this->state->syncBlog();
		if ( isset( $this->state->global_memo[ $hash ] ) ) {
			return $this->state->global_memo[ $hash ];
		}
		global $wpdb;
		$table = Schema::strings();
		$flag  = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT is_global FROM {$table} WHERE hash = %s", $hash )
		);

		$this->state->global_memo[ $hash ] = 1 === $flag;
		return $this->state->global_memo[ $hash ];
	}

	/**
	 * Which of these hashes are site-global rows that exist, in one indexed IN() (like lockedAmong()).
	 *
	 * @param string[] $hashes
	 * @return string[] The global subset that has a row, in no particular order.
	 */
	public function globalAmong( array $hashes, bool $with_visitors = true ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( empty( $hashes ) ) {
			return array();
		}
		global $wpdb;
		$table        = Schema::strings();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		return array_map(
			'strval',
			(array) $wpdb->get_col(
				$with_visitors
					? $wpdb->prepare( "SELECT hash FROM {$table} WHERE is_global = 1 AND hash IN ({$placeholders})", ...$hashes ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					// What visitors wrote is nobody's work on a page (Producer::VISITOR): a row
					// no other producer shares is left out.
					: $wpdb->prepare( "SELECT hash FROM {$table} WHERE is_global = 1 AND producers <> %d AND hash IN ({$placeholders})", ...array_merge( array( Producer::VISITOR ), $hashes ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			)
		);
	}

	/**
	 * Which of these rows the HTML seam observed (rung 5's bit), in one indexed IN(). So a
	 * panel row can say what it is: an observed row has no container to name.
	 *
	 * @param string[] $hashes
	 * @return string[] The observed subset that has a row, in no particular order.
	 */
	public function observedAmong( array $hashes ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( empty( $hashes ) ) {
			return array();
		}
		global $wpdb;
		$table        = Schema::strings();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		return array_map(
			'strval',
			(array) $wpdb->get_col(
				$wpdb->prepare( "SELECT hash FROM {$table} WHERE ( producers & %d ) > 0 AND hash IN ({$placeholders})", ...array_merge( array( Producer::OBSERVED ), $hashes ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			)
		);
	}

	/**
	 * Per-hash source text, lock bit and flags in one indexed IN() read, also priming `global_memo`
	 * so a following `primeApproval()` does not re-read `zl_strings`.
	 *
	 * @param string[] $hashes
	 * @return array{sources: array<string,string>, locked: array<string,true>, seen: array<string,bool>, siteWide: array<string,bool>, terms: list<string>}
	 */
	public function sourceFlagsAmong( array $hashes ): array {
		$this->state->syncBlog();
		$out = array( 'sources' => array(), 'locked' => array(), 'seen' => array(), 'siteWide' => array(), 'terms' => array() );
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( empty( $hashes ) ) {
			return $out;
		}
		global $wpdb;
		$table = Schema::strings();
		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			foreach ( $chunk as $h ) {
				$this->state->global_memo[ $h ] = false;
			}
			$placeholders = MemoryState::placeholders( count( $chunk ) );
			$rows         = (array) $wpdb->get_results( $wpdb->prepare( "SELECT hash, source_text, is_global, producers, locked FROM {$table} WHERE hash IN ({$placeholders})", ...$chunk ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			foreach ( $rows as $r ) {
				$h                              = (string) $r['hash'];
				$prod                           = (int) $r['producers'];
				$glob                           = 1 === (int) $r['is_global'];
				$this->state->global_memo[ $h ] = $glob;
				$out['sources'][ $h ]           = (string) ( $r['source_text'] ?? '' );
				if ( 1 === (int) ( $r['locked'] ?? 0 ) ) {
					$out['locked'][ $h ] = true;
				}
				if ( ( $prod & Producer::OBSERVED ) > 0 ) {
					$out['seen'][ $h ] = true;
				}
				if ( $glob && ( $prod & Producer::SITE_WIDE ) > 0 ) {
					$out['siteWide'][ $h ] = true;
				}
				if ( $glob && ( $prod & Producer::TERM ) > 0 ) {
					$out['terms'][] = $h;
				}
			}
		}
		return $out;
	}

	/**
	 * Term IDs that claim each hash (from materialized zl_term_claims), one indexed IN() read.
	 *
	 * @param string[] $hashes
	 * @return array<string,int[]>
	 */
	public function termIdsByHashes( array $hashes ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( empty( $hashes ) || ! Schema::has( Schema::TERM_CLAIMS_SINCE ) ) {
			return array();
		}
		global $wpdb;
		$claims       = Schema::termClaims();
		$tax_table    = $wpdb->prefix . 'term_taxonomy';
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		$rows         = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT DISTINCT c.hash, c.term_id FROM {$claims} c INNER JOIN {$tax_table} tt ON tt.term_id = c.term_id WHERE c.hash IN ({$placeholders}) ORDER BY c.term_id ASC", ...$hashes ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $r ) {
			$out[ (string) $r['hash'] ][] = (int) $r['term_id'];
		}
		return $out;
	}

	/**
	 * Of these hashes, the ones nothing but terms of these taxonomies says (no menu, no option, no other taxonomy).
	 *
	 * @param string[] $hashes
	 * @param string[] $taxonomies
	 * @return string[]
	 */
	public function onlyTermsOf( array $hashes, array $taxonomies ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( array() === $hashes || array() === $taxonomies || ! Schema::has( Schema::TERM_CLAIMS_SINCE ) ) {
			return array();
		}
		global $wpdb;
		$table  = Schema::strings();
		$claims = Schema::termClaims();
		$in     = MemoryState::placeholders( count( $hashes ) );
		$tax    = MemoryState::placeholders( count( $taxonomies ) );
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT s.hash FROM {$table} s INNER JOIN {$claims} c ON c.hash = s.hash INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = c.term_id WHERE ( s.producers & ~%d ) = %d AND s.hash IN ({$in}) GROUP BY s.hash HAVING SUM( tt.taxonomy NOT IN ({$tax}) ) = 0", ...array_merge( array( Producer::IMPORT, Producer::TERM ), $hashes, $taxonomies ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Of these hashes, the ones the detector must not read: site-global rows, and rows only the seam ever
	 * produced. One statement, because the sample asks both of every object it judges and a scan judges thousands.
	 *
	 * @param string[] $hashes
	 * @return list<string>
	 */
	public function notThisPostsLanguage( array $hashes ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( empty( $hashes ) ) {
			return array();
		}
		global $wpdb;
		$table        = Schema::strings();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		return array_map(
			'strval',
			(array) $wpdb->get_col(
				$wpdb->prepare( "SELECT hash FROM {$table} WHERE ( is_global = 1 OR producers = %d ) AND hash IN ({$placeholders})", ...array_merge( array( Producer::OBSERVED ), $hashes ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			)
		);
	}

	/**
	 * Of these hashes, the ones only the seam produced (Producer::OBSERVED): theme chrome a post carries in
	 * membership but no document holds. The role swap leaves them as they are instead of refusing the post.
	 *
	 * @param string[] $hashes
	 * @return list<string>
	 */
	public function onlySeenAmong( array $hashes ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( empty( $hashes ) ) {
			return array();
		}
		global $wpdb;
		$table        = Schema::strings();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		return array_map(
			'strval',
			(array) $wpdb->get_col(
				$wpdb->prepare( "SELECT hash FROM {$table} WHERE producers = %d AND hash IN ({$placeholders})", ...array_merge( array( Producer::OBSERVED ), $hashes ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			)
		);
	}

	/**
	 * The seam's rows that belong to this post: the one part of its strings that cannot be re-derived from storage
	 * (Elementor's `post_content` is empty) (L17849).
	 *
	 * @return string[]
	 */
	public function observedForPost( int $post_id ): array {
		if ( $post_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$map     = Schema::stringPost();
		$strings = Schema::strings();
		return array_map(
			'strval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT sp.hash FROM {$map} sp JOIN {$strings} s ON s.hash = sp.hash WHERE sp.post_id = %d AND s.producers = %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					$post_id,
					Producer::OBSERVED
				)
			)
		);
	}

	/**
	 * observedForPost() for many posts in one read: post id => its seam rows, an empty list for each id with none.
	 * For scans (Status::primeForPosts(), capped by McpRoutes::OVERVIEW_POSTS_PER_TYPE).
	 *
	 * @param int[] $post_ids
	 * @return array<int,string[]>
	 */
	public function observedForPosts( array $post_ids ): array {
		$post_ids = MemoryState::cleanIds( $post_ids );
		if ( empty( $post_ids ) ) {
			return array();
		}
		global $wpdb;
		$map     = Schema::stringPost();
		$strings = Schema::strings();
		$ids     = MemoryState::placeholders( count( $post_ids ), '%d' );
		$rows    = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sp.post_id, sp.hash FROM {$map} sp JOIN {$strings} s ON s.hash = sp.hash WHERE sp.post_id IN ({$ids}) AND s.producers = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				...array_merge( $post_ids, array( Producer::OBSERVED ) )
			),
			ARRAY_A
		);
		$out = array_fill_keys( $post_ids, array() );
		foreach ( $rows as $row ) {
			$out[ (int) $row['post_id'] ][] = (string) $row['hash'];
		}
		return $out;
	}

	/**
	 * THE ROWS A PAGE MAY HAVE STOPPED SHOWING (0.9, Seam\StaleSweep): what only the HTML seam produced, owned by
	 * a post, and that nobody has translated — no row in any language, any state, and no lock.
	 *
	 * @return array<int,array<string,string>> post id => hash => source text
	 */
	public function seamOnlyUntranslated( int $after_post, int $posts ): array {
		global $wpdb;
		$strings = Schema::strings();
		$trans   = Schema::translations();
		$map     = Schema::stringPost();
		// phpcs:disable WordPress.DB -- table names, every value prepared.
		$ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT m.post_id FROM {$map} m INNER JOIN {$strings} s ON s.hash = m.hash
					 WHERE m.post_id > %d AND s.producers = %d AND s.is_global = 0 AND s.locked = 0
					   AND NOT EXISTS ( SELECT 1 FROM {$trans} t WHERE t.hash = s.hash )
					 ORDER BY m.post_id ASC LIMIT %d",
					$after_post,
					Producer::OBSERVED,
					max( 1, $posts )
				)
			)
		);
		if ( array() === $ids ) {
			return array();
		}
		$in   = MemoryState::placeholders( count( $ids ), '%d' );
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.post_id, s.hash, s.source_text FROM {$map} m INNER JOIN {$strings} s ON s.hash = m.hash
				 WHERE m.post_id IN ({$in}) AND s.producers = %d AND s.is_global = 0 AND s.locked = 0
				   AND NOT EXISTS ( SELECT 1 FROM {$trans} t WHERE t.hash = s.hash )",
				...array_merge( $ids, array( Producer::OBSERVED ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB
		$out = array_fill_keys( $ids, array() );
		foreach ( $rows as $row ) {
			$out[ (int) $row['post_id'] ][ (string) $row['hash'] ] = (string) $row['source_text'];
		}
		return $out;
	}

	/**
	 * What visitors wrote (Producer::VISITOR), after $after in hash order, at most $limit:
	 * hash => source text (Seam\VisitorContent).
	 *
	 * @return array<string,string>
	 */
	public function visitorRows( string $after, int $limit ): array {
		global $wpdb;
		$strings = Schema::strings();
		// phpcs:disable WordPress.DB -- table name, every value prepared.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT hash, source_text FROM {$strings} WHERE hash > %s AND ( producers & %d ) > 0 ORDER BY hash ASC LIMIT %d",
				$after,
				Producer::VISITOR,
				max( 1, $limit )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['hash'] ] = (string) $row['source_text'];
		}
		return $out;
	}

	/**
	 * Every row only the HTML seam produced that nobody translated, drafted or locked, global or owned: hash =>
	 * source text, the hashes after $after in order, at most $limit (Seam\StaleSweep's second phase, in batches).
	 *
	 * @return array<string,string>
	 */
	public function seamOnlyUntranslatedTexts( string $after, int $limit ): array {
		global $wpdb;
		$strings = Schema::strings();
		$trans   = Schema::translations();
		// phpcs:disable WordPress.DB -- table names, every value prepared.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.hash, s.source_text FROM {$strings} s
				 WHERE s.hash > %s AND s.producers = %d AND s.locked = 0 AND NOT EXISTS ( SELECT 1 FROM {$trans} t WHERE t.hash = s.hash )
				 ORDER BY s.hash ASC LIMIT %d",
				$after,
				Producer::OBSERVED,
				max( 1, $limit )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['hash'] ] = (string) $row['source_text'];
		}
		return $out;
	}

	/**
	 * Remove seam rows nobody translated, wherever they hang: their memberships and the rows,
	 * each guard re-checked in the statement. Returns the rows removed.
	 *
	 * @param list<string> $hashes
	 */
	public function dropSeamRows( array $hashes ): int {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( array() === $hashes ) {
			return 0;
		}
		global $wpdb;
		$strings = Schema::strings();
		$trans   = Schema::translations();
		$map     = Schema::stringPost();
		$in      = MemoryState::placeholders( count( $hashes ) );
		// phpcs:disable WordPress.DB -- table names and a placeholder list, every value prepared.
		$gone = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE s FROM {$strings} s
				 WHERE s.hash IN ({$in}) AND s.producers = %d AND s.locked = 0
				   AND NOT EXISTS ( SELECT 1 FROM {$trans} t WHERE t.hash = s.hash )",
				...array_merge( $hashes, array( Producer::OBSERVED ) )
			)
		);
		$wpdb->query( $wpdb->prepare( "DELETE m FROM {$map} m LEFT JOIN {$strings} s ON s.hash = m.hash WHERE s.hash IS NULL AND m.hash IN ({$in})", ...$hashes ) );
		// phpcs:enable WordPress.DB
		$this->forgetOwners( $hashes );
		return $gone;
	}

	/**
	 * Let a post go of seam rows its page no longer shows: the membership goes, and a row nobody else owns and
	 * nobody translated goes with it (the seam collects it again, on two sightings, if it ever comes back).
	 *
	 * @param list<string> $hashes
	 */
	public function releaseSeamRows( int $post_id, array $hashes ): int {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( $post_id <= 0 || array() === $hashes ) {
			return 0;
		}
		global $wpdb;
		$strings = Schema::strings();
		$trans   = Schema::translations();
		$map     = Schema::stringPost();
		$in      = MemoryState::placeholders( count( $hashes ) );
		// phpcs:disable WordPress.DB -- table names and a placeholder list, every value prepared.
		// The membership goes under the same guards as the row: a translation, a draft or a lock
		// written since the candidates were read keeps the row AND its post.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE m FROM {$map} m INNER JOIN {$strings} s ON s.hash = m.hash
				 WHERE m.post_id = %d AND m.hash IN ({$in}) AND s.producers = %d AND s.is_global = 0 AND s.locked = 0
				   AND NOT EXISTS ( SELECT 1 FROM {$trans} t WHERE t.hash = s.hash )",
				...array_merge( array( $post_id ), $hashes, array( Producer::OBSERVED ) )
			)
		);
		$gone = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE s FROM {$strings} s
				 WHERE s.hash IN ({$in}) AND s.producers = %d AND s.is_global = 0 AND s.locked = 0
				   AND NOT EXISTS ( SELECT 1 FROM {$trans} t WHERE t.hash = s.hash )
				   AND NOT EXISTS ( SELECT 1 FROM {$map} m WHERE m.hash = s.hash )",
				...array_merge( $hashes, array( Producer::OBSERVED ) )
			)
		);
		// phpcs:enable WordPress.DB
		$this->forgetOwners( $hashes );
		return $gone;
	}

	/**
	 * Theme-chrome settling decision over rows carrying `producers`, `elsewhere` and `owned`: [ the rows that
	 * become the site's, those of them whose memberships go ].
	 *
	 * @param array<int,mixed> $rows
	 * @return array{0:list<string>,1:list<string>}
	 */
	public static function settling( array $rows ): array {
		$site  = array();
		$guess = array();
		foreach ( $rows as $row ) {
			$row       = (array) $row;
			$raw_hash  = $row['hash'] ?? '';
			$hash      = is_scalar( $raw_hash ) ? (string) $raw_hash : '';
			$producers = (int) ( $row['producers'] ?? 0 );
			if ( '' === $hash || 0 === ( $producers & Producer::OBSERVED ) || 0 !== (int) ( $row['is_global'] ?? 0 ) ) {
				continue;
			}
			if ( Producer::OBSERVED === $producers && (int) ( $row['elsewhere'] ?? 0 ) > 0 ) {
				$site[]  = $hash;
				$guess[] = $hash;
			} elseif ( 0 === (int) ( $row['owned'] ?? 0 ) ) {
				$site[] = $hash;
			}
		}
		return array( $site, $guess );
	}

	/**
	 * Theme-chrome settling writes: $site becomes the site's, and the memberships of $guess
	 * (the seam's guesses among them) go. Nothing to settle, nothing written.
	 *
	 * @param string[] $site
	 * @param string[] $guess
	 * @return string[] the rows that became the site's
	 */
	public function settle( array $site, array $guess ): array {
		$this->state->syncBlog();
		if ( empty( $site ) ) {
			return array();
		}
		global $wpdb;
		$strings = Schema::strings();
		$map     = Schema::stringPost();
		// phpcs:disable WordPress.DB -- table names and a placeholder list, every value prepared.
		$in = MemoryState::placeholders( count( $site ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$strings} SET is_global = 1 WHERE is_global = 0 AND hash IN ({$in})", ...$site ) );
		if ( ! empty( $guess ) ) {
			$gin = MemoryState::placeholders( count( $guess ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$map} WHERE hash IN ({$gin})", ...$guess ) );
			$this->forgetOwners( $guess );
		}
		// phpcs:enable WordPress.DB
		foreach ( $site as $hash ) {
			unset( $this->state->global_memo[ $hash ] );
		}
		return $site;
	}

	/**
	 * Site-global rows whose source carries a host variable (`#blog_name`): WS Form expands it in the browser, so
	 * the page's hash never matches the row's. Bounded to global rows that contain a `#word`.
	 *
	 * @return array<string,string> hash => source
	 */
	public function globalWithVariables( int $limit = 200 ): array {
		global $wpdb;
		$table = Schema::strings();
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT hash, source_text FROM {$table} WHERE is_global = 1 AND source_text REGEXP %s ORDER BY updated_at DESC, hash LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				'#[a-zA-Z_][a-zA-Z0-9_]*',
				$limit
			)
		);
		$out = array();
		foreach ( $rows as $r ) {
			$out[ (string) $r->hash ] = (string) $r->source_text;
		}
		return $out;
	}

	/**
	 * Posts a content-hash belongs to, via membership. Empty is not «site-global»: it is also a tombstone, so pair
	 * with isGlobal().
	 *
	 * @return int[] distinct owning post IDs (empty = no live owning post)
	 */
	public function owningPostIds( string $hash ): array {
		$this->state->syncBlog();
		if ( isset( $this->state->owners_memo[ $hash ] ) ) {
			return $this->state->owners_memo[ $hash ];
		}
		global $wpdb;
		$map = Schema::stringPost();

		$this->state->owners_memo[ $hash ] = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare( "SELECT DISTINCT post_id FROM {$map} WHERE hash = %s", $hash )
			)
		);
		return $this->state->owners_memo[ $hash ];
	}

	/** Is it one of the texts this post or term lists as its own? One read per object, however many texts are asked. */
	public function lists( string $kind, int $id, string $hash ): bool {
		$this->state->syncBlog();
		$term = PostAbsent::TERM === $kind;
		if ( ! isset( $this->state->listed[ $kind . $id ] ) ) {
			global $wpdb;
			$sql = $term ? 'SELECT hash FROM ' . Schema::termClaims() . ' WHERE term_id = %d' : 'SELECT hash FROM ' . Schema::stringPost() . ' WHERE post_id = %d';
			$this->state->listed[ $kind . $id ] = $term && ! Schema::has( Schema::TERM_CLAIMS_SINCE ) ? array() : array_fill_keys( array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $id ) ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		return isset( $this->state->listed[ $kind . $id ][ $hash ] );
	}

	/**
	 * isGlobal() and owningPostIds() for many hashes in two reads, into the same memos, for a caller asking both
	 * per row (Authz::canApproveHash()). Memoised hashes are not asked again; answers match the one-hash reads.
	 *
	 * @param string[] $hashes
	 */
	public function primeOwnership( array $hashes ): void {
		$this->state->syncBlog();
		$global = array_values( array_filter( array_unique( array_map( 'strval', $hashes ) ), fn( string $h ): bool => '' !== $h && ! isset( $this->state->global_memo[ $h ] ) ) );
		$owners = array_values( array_filter( array_unique( array_map( 'strval', $hashes ) ), fn( string $h ): bool => '' !== $h && ! isset( $this->state->owners_memo[ $h ] ) ) );
		global $wpdb;
		foreach ( array_chunk( $global, 500 ) as $chunk ) {
			$in    = MemoryState::placeholders( count( $chunk ) );
			$table = Schema::strings();
			$flags = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT hash, is_global FROM {$table} WHERE hash IN ({$in})", ...$chunk ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per hash
				$flags[ (string) $row['hash'] ] = 1 === (int) $row['is_global'];
			}
			foreach ( $chunk as $hash ) {
				$this->state->global_memo[ $hash ] = $flags[ $hash ] ?? false;
			}
		}
		foreach ( array_chunk( $owners, 500 ) as $chunk ) {
			$in  = MemoryState::placeholders( count( $chunk ) );
			$map = Schema::stringPost();
			$by  = array_fill_keys( $chunk, array() );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT hash, post_id FROM {$map} WHERE hash IN ({$in})", ...$chunk ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per hash
				$by[ (string) $row['hash'] ][] = (int) $row['post_id'];
			}
			foreach ( $by as $hash => $ids ) {
				$this->state->owners_memo[ (string) $hash ] = $ids;
			}
		}
	}

	/**
	 * A membership write just touched these: owningPostIds() reads them again. `$post_id`:
	 * a writer that replaced a post's whole set, so every memoised answer naming the post goes.
	 *
	 * @param string[] $hashes  the hashes whose owners the write changed
	 * @param int      $post_id a post whose whole set the write replaced; 0 = none
	 */
	public function forgetOwners( array $hashes, int $post_id = 0 ): void {
		$this->state->syncBlog();
		// A membership write moves what a post's served texts are (servedTexts()).
		$this->state->served_texts = array();
		$this->state->listed       = array();
		foreach ( $hashes as $hash ) {
			unset( $this->state->owners_memo[ (string) $hash ] );
		}
		if ( $post_id <= 0 ) {
			return;
		}
		foreach ( $this->state->owners_memo as $hash => $owners ) {
			if ( in_array( $post_id, $owners, true ) ) {
				unset( $this->state->owners_memo[ $hash ] );
			}
		}
	}

	/**
	 * Which of these hashes no post owns (site-global or tombstone), in one IN(), for the
	 * cache purge: a batch's post ids say nothing of a global string on every page.
	 *
	 * @param string[] $hashes
	 * @return string[] The subset with no membership row, in no particular order.
	 */
	public function unownedHashes( array $hashes ): array {
		$hashes = array_values( array_unique( array_filter( array_map( 'strval', $hashes ), static fn( string $hash ): bool => '' !== $hash ) ) );
		if ( empty( $hashes ) ) {
			return array();
		}
		global $wpdb;
		$map          = Schema::stringPost();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		$owned        = array_map(
			'strval',
			(array) $wpdb->get_col(
				$wpdb->prepare( "SELECT DISTINCT hash FROM {$map} WHERE hash IN ({$placeholders})", ...$hashes ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			)
		);
		return array_values( array_diff( $hashes, $owned ) );
	}

	/**
	 * The tombstones among these hashes: `is_global = 0` and no membership (the most restricted tier,
	 * Store\Schema), including runs of composed paragraphs.
	 *
	 * @param string[] $hashes
	 * @return string[]
	 */
	public function tombstoneHashes( array $hashes ): array {
		$hashes = array_values( array_unique( array_filter( array_map( 'strval', $hashes ), static fn( string $hash ): bool => '' !== $hash ) ) );
		if ( empty( $hashes ) ) {
			return array();
		}
		global $wpdb;
		$strings      = Schema::strings();
		$map          = Schema::stringPost();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		return array_map(
			'strval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT s.hash FROM {$strings} s
					 WHERE s.is_global = 0 AND s.hash IN ({$placeholders})
					   AND NOT EXISTS (SELECT 1 FROM {$map} sp WHERE sp.hash = s.hash)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					...$hashes
				)
			)
		);
	}
}
