<?php
/**
 * Prunes zl_history (L26820), then the orphan source rows (L27003, L27041): a daily WP-cron pass, by batches
 * with a time cap, resumable from a cursor.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

use ZeroLingua\Store\MemoryState;
use ZeroLingua\Store\TranslationHistory;
use ZeroLingua\Store\TranslationMemory;

final class HistoryPrune {

	/** @param \Closure|null $claims fn(): string[], every hash a live container claims (L27041); null: no global goes */
	public function __construct( private readonly TranslationMemory $tm, private readonly ?\Closure $claims = null ) {}

	public function register(): void {
		add_action( Persisted::HISTORY_PRUNE_RUN, array( $this, 'onEvent' ) );
		add_action( 'admin_init', array( $this, 'arm' ) );
	}

	public function arm(): void {
		if ( false === wp_next_scheduled( Persisted::HISTORY_PRUNE_RUN ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Persisted::HISTORY_PRUNE_RUN );
		}
	}

	public function onEvent(): void {
		Lock::run( 'zl_history_prune_', fn() => $this->run() );
	}

	/** As much of the pass as $budget seconds allow; true when it reached the young rows. */
	public function run( float $budget = 10.0, int $orphans = 500 ): bool {
		if ( ! Upgrader::schemaReady() ) {
			return false;
		}
		$keep  = self::count( Hooks::filter( 'zero_lingua/history_entries', TranslationHistory::PAGE ), TranslationHistory::PAGE );
		$days  = self::count( Hooks::filter( 'zero_lingua/history_days', 30 ), 30 );
		$pass  = (array) get_option( Persisted::HISTORY_PRUNED, array() ) + array( 'after' => 0, 'deleted' => 0, 'source' => null, 'sources' => 0 );
		$start   = microtime( true );
		$claimed = false;
		do {
			if ( null === $pass['source'] ) {
				$batch            = $this->tm->history()->prune( (int) $pass['after'], $keep, $days );
				$pass['after']    = $batch['after'];
				$pass['deleted'] += $batch['deleted'];
				$pass['source']   = $batch['done'] ? '' : null;
				$batch['done']    = false;
			} elseif ( self::settled() ) {
				$batch            = $this->tm->removal()->forgetOrphans( (string) $pass['source'], $days, $orphans, false === $claimed ? ( $claimed = $this->claimed( '' === $pass['source'] ) ) : $claimed );
				$pass['source']   = $batch['after'];
				$pass['sources'] += $batch['deleted'];
				if ( $batch['deleted'] > 0 ) {
					\ZeroLingua\Seam\PassMemo::stale(); // a deleted source row fires no purge (CodeStrings::sweep())
				}
			} else {
				$batch = array( 'done' => true );
			}
			if ( $batch['done'] ) {
				delete_transient( Persisted::PRUNE_CLAIMS );
				$pass = array( 'after' => 0, 'deleted' => 0, 'last' => array( 'at' => time(), 'deleted' => $pass['deleted'], 'sources' => $pass['sources'] ) );
			}
			update_option( Persisted::HISTORY_PRUNED, $pass, false );
		} while ( ! $batch['done'] && microtime( true ) - $start < $budget );
		if ( ! $batch['done'] ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Persisted::HISTORY_PRUNE_RUN );
		}
		return $batch['done'];
	}

	/**
	 * What live containers claim, hash => true: asked and stamped once per pass, kept for its runs; null before the rung.
	 *
	 * @return array<string,true>|null
	 */
	private function claimed( bool $start ): ?array {
		if ( null === $this->claims || ! get_option( 'zl_globals_claimed_v1' ) ) {
			return null;
		}
		$hashes = $start ? false : get_transient( Persisted::PRUNE_CLAIMS );
		if ( ! is_array( $hashes ) ) {
			$failed = MemoryState::failures();
			$raw    = ( $this->claims )();
			if ( MemoryState::failures() > $failed ) {
				return null; // half a list of what is in use would let the other half go
			}
			$keys = array();
			foreach ( is_array( $raw ) ? $raw : array() as $item ) {
				if ( is_scalar( $item ) ) {
					$keys[] = (string) $item;
				}
			}
			$hashes = array_fill_keys( $keys, true );
			\ZeroLingua\Store\StringMembership::claimed( $keys );
			set_transient( Persisted::PRUNE_CLAIMS, $hashes, DAY_IN_SECONDS );
			return $hashes;
		}
		$out = array();
		foreach ( $hashes as $k => $v ) {
			if ( $v ) {
				$out[ (string) $k ] = true;
			}
		}
		return $out;
	}

	/** Tombstones loosened once, no re-collect pending or running, no WPML import. Else the orphans wait a day. */
	private static function settled(): bool {
		wp_cache_delete( Persisted::RECOLLECT_CURSOR, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$pending = false !== get_option( Persisted::RECOLLECT_CURSOR, false ) || MemoryState::readFailed();
		return ! $pending && get_option( 'zl_tombstones_loosened_v1' ) && Lock::isFree( 'zl_recollect_' ) && Lock::isFree( 'wpml_import', DAY_IN_SECONDS );
	}

	/** A filter's answer when it is a whole number ≥ 1 ('50 ' too); anything else keeps $default. */
	private static function count( mixed $answer, int $default ): int {
		$value = filter_var( $answer, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		return false === $value ? $default : $value;
	}
}
