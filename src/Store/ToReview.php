<?php
/**
 * THE TEXTS TO REVIEW — a translation served and nobody has read (`auto`, or holding a copy set
 * aside; a draft is «to approve» only, never both: L26063, but a reviewer alone sees its drafts
 * here too, L26699), read from the store for the console's review queue (RestApi\ReviewQueueRoutes, L25595).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

final class ToReview {

	/**
	 * THE TEXTS TO REVIEW, one per (key, language) after `$after`, by key, at most `$limit`: a served translation
	 * that is `auto`, or that holds a copy set aside (`$aside`, SetAside's (hash, lang) pairs) (L26699).
	 *
	 * @param string[]                        $langs
	 * @param list<array{0:string,1:string}>  $aside
	 * @param array{0:string,1:string}        $after (hash, lang); ('', '') from the start
	 * @param string[]|null                   $types
	 * @param bool                            $drafts
	 * @return list<array{hash:string,lang:string}>
	 */
	public static function texts( array $langs, array $aside, array $after, int $limit, ?array $types = null, bool $drafts = false ): array {
		if ( array() === $langs || $limit < 1 || array() === $types ) {
			return array();
		}
		global $wpdb;
		$tr    = Schema::translations();
		$args  = $langs;
		$in_a  = '';
		foreach ( array_slice( $aside, 0, 2000 ) as $pair ) {
			$in_a .= ( '' === $in_a ? '' : ',' ) . '(%s,%s)';
			array_push( $args, (string) $pair[0], (string) $pair[1] );
		}
		$held = '';
		if ( null !== $types ) {
			$held = ' AND EXISTS ( SELECT 1 FROM ' . Schema::stringPost() . " sp JOIN {$wpdb->posts} p ON p.ID = sp.post_id AND p.post_status = 'publish' AND p.post_type IN (" . MemoryState::placeholders( count( $types ) ) . ') WHERE sp.hash = t.hash )';
			$args = array_merge( $args, $types );
		}
		$draft = $drafts ? " OR ( t.review = '" . TranslationMemory::REVIEW_DRAFT . "' AND " . MemoryState::hasTextSql( 't.text' ) . MemoryState::lockedOutSql( 't' ) . ' )' : '';
		array_push( $args, $after[0], $after[0], $after[1], $limit );
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT t.hash, t.lang FROM {$tr} t WHERE t.context = '' AND t.lang IN (" . MemoryState::placeholders( count( $langs ) ) . ') AND ( ( 1 = 1' . MemoryState::servingSql( 't' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- our tables, one %s per language, pair and type
				. " AND ( t.review = '" . TranslationMemory::REVIEW_AUTO . "'" . ( '' === $in_a ? '' : " OR ( t.hash, t.lang ) IN ({$in_a})" ) . " ) ){$draft} ){$held} AND ( t.hash > %s OR ( t.hash = %s AND t.lang > %s ) ) ORDER BY t.hash, t.lang LIMIT %d",
				...$args
			),
			ARRAY_A
		);
		return array_map( static fn( array $r ): array => array( 'hash' => (string) $r['hash'], 'lang' => (string) $r['lang'] ), $rows );
	}
}
