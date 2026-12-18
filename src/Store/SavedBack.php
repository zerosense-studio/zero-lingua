<?php
/**
 * A translation saved back as the original (L26873): noted and said, never undone or refused.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Persisted;

final class SavedBack {

	/** Shorter than this, tags out, is not noted: «OK», «Home», a name. */
	public const SHORTEST = 12;

	private const MOST       = 20;
	private const MOST_RIGHT = 200;

	/** $hash, a text that came, is $lang's translation of $from (a text that left; '' unknown) on $post. */
	public static function note( string $hash, string $lang, int $post, string $from, string $text ): void {
		$all = self::all();
		if ( mb_strlen( wp_strip_all_tags( $text ) ) >= self::SHORTEST && ! isset( $all['right'][ $hash ] ) ) {
			$door         = defined( 'WP_CLI' ) && WP_CLI ? 'cli' : ( wp_doing_cron() ? 'cron' : ( defined( 'REST_REQUEST' ) && REST_REQUEST ? 'rest' : ( wp_doing_ajax() ? 'ajax' : ( is_admin() ? 'admin' : 'page' ) ) ) );
			$all['found'] = array_slice( array( $hash => compact( 'lang', 'post', 'from', 'door' ) + array( 'by' => get_current_user_id(), 'at' => time() ) ) + $all['found'], 0, self::MOST, true );
			update_option( Persisted::SAVED_BACK, $all, false );
			update_option( Persisted::SAVED_BACK_ON, 1, true );
		}
	}

	/** @return array{found:array<string,array{lang:string,post:int,from:string,door:string,by:int,at:int}>,right:array<string,true>} */
	public static function all(): array {
		$all   = get_option( Persisted::SAVED_BACK );
		$found = array();
		if ( is_array( $all ) && is_array( $all['found'] ?? null ) ) {
			foreach ( $all['found'] as $hash => $row ) {
				if ( is_string( $hash ) && is_array( $row ) ) {
					$found[ $hash ] = array(
						'lang' => is_scalar( $row['lang'] ?? null ) ? (string) $row['lang'] : '',
						'post' => is_numeric( $row['post'] ?? null ) ? (int) $row['post'] : 0,
						'from' => is_scalar( $row['from'] ?? null ) ? (string) $row['from'] : '',
						'door' => is_scalar( $row['door'] ?? null ) ? (string) $row['door'] : '',
						'by'   => is_numeric( $row['by'] ?? null ) ? (int) $row['by'] : 0,
						'at'   => is_numeric( $row['at'] ?? null ) ? (int) $row['at'] : 0,
					);
				}
			}
		}
		$right = array();
		if ( is_array( $all ) && is_array( $all['right'] ?? null ) ) {
			foreach ( $all['right'] as $hash => $flag ) {
				if ( is_string( $hash ) && $flag ) {
					$right[ $hash ] = true;
				}
			}
		}
		return array( 'found' => $found, 'right' => $right );
	}

	/** Forget a finding; $right (said right as it is) keeps it from being noted again. */
	public static function forget( string $hash, bool $right = false ): void {
		$all = self::all();
		unset( $all['found'][ $hash ] );
		$all['right'] = $right ? array_slice( array( $hash => true ) + $all['right'], 0, self::MOST_RIGHT, true ) : $all['right'];
		array() === $all['found'] && array() === $all['right'] ? delete_option( Persisted::SAVED_BACK ) : update_option( Persisted::SAVED_BACK, $all, false );
		update_option( Persisted::SAVED_BACK_ON, array() === $all['found'] ? 0 : 1, true );
	}
}
