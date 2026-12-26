<?php
/**
 * THE SOURCE LANGUAGE CHANGED CODE (L26709): its corrections (`gt:`, `grp:`) and their history move from $old
 * to $new; `vis:` stays, the AI wrote it in $old.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

final class LanguageRename {

	public function __construct( private readonly SetAside $setAside, private readonly TranslationHistory $history ) {}

	/** False when a write failed: what moved stays moved, the rest stays at $old. */
	public function move( string $old, string $new ): bool {
		global $wpdb;
		$trans = Schema::translations();
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT t.* FROM {$trans} t JOIN {$trans} o ON o.hash = t.hash AND o.context = t.context AND o.lang = %s WHERE t.lang IN (%s, %s) AND t.context <> %s", $old, $old, $new, TranslationMemory::VISITOR_CONTEXT ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$pairs = array();
		foreach ( $rows as $row ) {
			$pairs[ $row['hash'] . "\0" . $row['context'] ][ $row['lang'] === $old ? 'old' : 'new' ] = $row;
		}
		foreach ( array_filter( $pairs, static fn( array $p ): bool => isset( $p['new'] ) ) as $pair ) {
			$fold = Rekey::collide( $pair['old'], $pair['new'] );
			$lose = $fold['keep'] === $pair['old'] ? $pair['new'] : $pair['old'];
			$keep_text = $fold['keep']['text'] ?? '';
			if ( $fold['aside'] && array() === $this->setAside->storeSetAside( array( SetAside::setAsideEntry( $lose, $lose['hash'], $lose['hash'], is_scalar( $keep_text ) ? (string) $keep_text : '' ) ), 'Source language change' ) ) {
				return false;
			}
			if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$trans} WHERE hash = %s AND lang = %s AND context = %s", $lose['hash'], $lose['lang'], $lose['context'] ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				return false;
			}
		}
		$moved = $wpdb->query( $wpdb->prepare( "UPDATE {$trans} SET lang = %s WHERE lang = %s AND context <> %s", $new, $old, TranslationMemory::VISITOR_CONTEXT ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$this->history->renameLang( $old, $new, TranslationMemory::VISITOR_CONTEXT );
		ServingPack::bump();
		return false !== $moved;
	}
}
