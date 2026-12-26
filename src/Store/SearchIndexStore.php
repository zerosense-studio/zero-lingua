<?php
/**
 * Storage owner for the optional `zl_search_index` FULLTEXT table (Search\FulltextIndex).
 * Populated on demand in batches only for sites past SearchSize::limit() or opted in.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Lock;
use ZeroLingua\Translate\Hasher;

final class SearchIndexStore {

	/** Max bytes of values per multi-row INSERT so MEDIUMTEXT documents stay well under `max_allowed_packet`. */
	private const MAX_INSERT_BYTES = 524288;

	/** Whether the optional FULLTEXT search index is ready (any language when `$lang` is null). */
	public static function ready( ?string $lang = null ): bool {
		return null === $lang
			? \ZeroLingua\Search\FulltextIndex::hasAnyReady()
			: \ZeroLingua\Search\FulltextIndex::ready( $lang );
	}

	/** Ensure `zl_search_index` and its on-demand `FULLTEXT` key exist before indexing. */
	public static function ensureTable(): bool {
		global $wpdb;
		$table = Schema::searchIndex();
		if ( self::tableExists( $table ) && 'ft_content' === self::fulltextKeyName( $table ) ) {
			return true;
		}
		if ( ! Lock::take( 'zl_migrate_', 30 ) ) {
			return false;
		}
		try {
			if ( ! self::tableExists( $table ) ) {
				Schema::install();
				if ( ! self::tableExists( $table ) ) {
					return false;
				}
			}
			if ( 'ft_content' === self::fulltextKeyName( $table ) ) {
				return true;
			}
			return false !== $wpdb->query( "ALTER TABLE {$table} ADD FULLTEXT KEY ft_content (content)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} finally {
			Lock::release( 'zl_migrate_' );
		}
	}

	/** @phpstan-impure */
	private static function tableExists( string $table ): bool {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return 0 === strcasecmp( (string) $found, $table );
	}

	/** @phpstan-impure */
	private static function fulltextKeyName( string $table ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = 'ft_content' LIMIT 1", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Publicly searchable post types when WordPress post types are registered, or null off-WP.
	 *
	 * @return string[]|null
	 */
	private static function searchableTypes(): ?array {
		if ( ! function_exists( 'get_post_types' ) || array() === (array) get_post_types() ) {
			return null;
		}
		return array_values( array_filter( array_map( 'strval', (array) get_post_types( array( 'exclude_from_search' => false ) ) ) ) );
	}

	/**
	 * Next batch of published, non-password-protected searchable post IDs after `$after_id`;
	 * null when the database did not answer, which is not the end of the list.
	 *
	 * @return int[]|null
	 */
	public static function postBatch( int $after_id, int $limit = 200 ): ?array {
		global $wpdb;
		$types = self::searchableTypes();
		if ( array() === $types ) {
			return array();
		}
		$limit     = max( 1, $limit );
		$type_sql  = '';
		$prep_args = array( $after_id );
		if ( null !== $types ) {
			$type_sql  = ' AND p.post_type IN (' . MemoryState::placeholders( count( $types ) ) . ')';
			$prep_args = array_merge( $prep_args, $types );
		}
		$prep_args[] = $limit;
		$sql         = $wpdb->prepare(
			'SELECT DISTINCT sp.post_id FROM ' . Schema::stringPost() . " sp JOIN {$wpdb->posts} p ON p.ID = sp.post_id WHERE sp.post_id > %d AND p.post_status = 'publish' AND p.post_password = ''{$type_sql} ORDER BY sp.post_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- our table and dynamic IN list
			...$prep_args
		);
		$ids = (array) $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return MemoryState::readFailed() ? null : array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
	}

	/**
	 * Rows written, or null when a read failed: a post nobody could read is neither unpublished
	 * nor empty, so nothing of it is dropped and the caller comes back later.
	 *
	 * @param int[]    $post_ids
	 * @param string[] $langs
	 */
	public static function indexBatch( array $post_ids, array $langs ): ?int {
		$ids = MemoryState::cleanIds( $post_ids );
		if ( array() === $ids || array() === $langs ) {
			return 0;
		}
		$types = self::searchableTypes();
		if ( array() === $types ) {
			self::dropPosts( $ids );
			return 0;
		}
		global $wpdb;
		$id_in     = MemoryState::placeholders( count( $ids ), '%d' );
		$type_sql  = '';
		$elig_args = $ids;
		if ( null !== $types ) {
			$type_sql  = ' AND post_type IN (' . MemoryState::placeholders( count( $types ) ) . ')';
			$elig_args = array_merge( $elig_args, $types );
		}
		$elig_sql = $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE ID IN ({$id_in}) AND post_status = 'publish' AND post_password = ''{$type_sql}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			...$elig_args
		);
		$public = (array) $wpdb->get_col( $elig_sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( MemoryState::readFailed() ) {
			return null;
		}
		$allowed = array_values( array_intersect( $ids, array_map( 'intval', $public ) ) );
		$blocked = array_values( array_diff( $ids, $allowed ) );
		if ( array() !== $blocked ) {
			self::dropPosts( $blocked );
		}
		if ( array() === $allowed ) {
			return 0;
		}
		$table   = Schema::searchIndex();
		$written = 0;
		foreach ( array_values( array_unique( array_map( 'strval', $langs ) ) ) as $lang ) {
			$by_post = '' === $lang ? self::sourceTextsByPost( $allowed ) : SearchClause::servedTextsForPosts( $allowed, $lang );
			if ( MemoryState::readFailed() ) {
				return null;
			}
			$rows    = array();
			$args    = array();
			$bytes   = 0;
			$empty   = array();
			foreach ( $allowed as $post_id ) {
				$plain = self::plainDocument( $by_post[ $post_id ] ?? array() );
				if ( '' === $plain ) {
					$empty[] = $post_id;
					continue;
				}
				$len = strlen( $plain ) + 32;
				if ( array() !== $rows && ( ( $bytes + $len ) > self::MAX_INSERT_BYTES || count( $rows ) >= 25 ) ) {
					self::flushInsert( $table, $rows, $args, $bytes );
				}
				$rows[] = '(%d, %s, %s)';
				array_push( $args, $post_id, $lang, $plain );
				$bytes += $len;
				++$written;
			}
			self::flushInsert( $table, $rows, $args, $bytes );
			if ( array() !== $empty ) {
				$in = MemoryState::placeholders( count( $empty ), '%d' );
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE lang = %s AND post_id IN ({$in})", $lang, ...$empty ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			}
		}
		return $written;
	}

	/**
	 * @param string[]         $rows
	 * @param array<int,mixed> $args
	 */
	private static function flushInsert( string $table, array &$rows, array &$args, int &$bytes ): void {
		if ( array() === $rows ) {
			return;
		}
		global $wpdb;
		$sql   = "INSERT INTO {$table} (post_id, lang, content) VALUES " . implode( ', ', $rows ) . ' ON DUPLICATE KEY UPDATE content = VALUES(content)';
		$wpdb->query( $wpdb->prepare( $sql, ...$args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows  = array();
		$args  = array();
		$bytes = 0;
	}

	/** Remove all indexed rows for a deleted, trashed, or non-public post. */
	public static function dropPost( int $post_id ): void {
		if ( $post_id <= 0 ) {
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::searchIndex() . ' WHERE post_id = %d', $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Remove all indexed rows for multiple posts in chunks.
	 *
	 * @param int[] $post_ids
	 */
	public static function dropPosts( array $post_ids ): void {
		$ids = MemoryState::cleanIds( $post_ids );
		if ( array() === $ids ) {
			return;
		}
		if ( 1 === count( $ids ) ) {
			self::dropPost( $ids[0] );
			return;
		}
		global $wpdb;
		$table = Schema::searchIndex();
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			$in = MemoryState::placeholders( count( $chunk ), '%d' );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE post_id IN ({$in})", ...$chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}
	}

	/**
	 * Batched source texts grouped by post ID.
	 *
	 * @param int[] $post_ids
	 * @return array<int,string[]>
	 */
	private static function sourceTextsByPost( array $post_ids ): array {
		global $wpdb;
		$in  = MemoryState::placeholders( count( $post_ids ), '%d' );
		$sql = $wpdb->prepare(
			'SELECT sp.post_id, s.source_text AS text FROM ' . Schema::stringPost() . ' sp JOIN ' . Schema::strings() . " s ON s.hash = sp.hash WHERE sp.post_id IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			...$post_ids
		);
		$out = array();
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			if ( is_array( $row ) && isset( $row['post_id'], $row['text'] ) ) {
				$out[ (int) $row['post_id'] ][] = (string) $row['text'];
			}
		}
		return $out;
	}

	/**
	 * Strip HTML tags and placeholder tokens from collected/served strings into one searchable text.
	 *
	 * @param string[] $texts
	 */
	public static function plainDocument( array $texts ): string {
		$parts = array();
		foreach ( $texts as $text ) {
			$clean = (string) preg_replace( Hasher::TOKEN_RE, ' ', $text );
			$clean = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $clean ) : strip_tags( $clean );
			$clean = trim( html_entity_decode( $clean, ENT_QUOTES, 'UTF-8' ) );
			if ( '' !== $clean ) {
				$parts[] = $clean;
			}
		}
		return implode( "\n", $parts );
	}
}
