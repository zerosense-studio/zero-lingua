<?php
/**
 * The written-language scan: every post and term the plugin translates, judged in batches
 * (docs/LANGUAGE-DETECT-DESIGN.md §2), Recollector's shape, smaller.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\Core\CronFallback;
use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\Upgrader;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\Verdicts;

final class Scan {

	/** Objects per query. */
	public const BATCH = 50;

	/** Seconds a cron run may spend. */
	public const CRON_BUDGET = 20.0;

	/** The event that continues the scan. */
	public const EVENT = Persisted::DETECT_SCAN_RUN;

	/** @var \Closure():list<string> the post types the plugin translates */
	private \Closure $post_types;

	/** @var \Closure():list<string> the taxonomies the plugin translates */
	private \Closure $taxonomies;

	/** @var \Closure():void learns the site's profiles when they are stale (SiteProfiles::all) */
	private \Closure $warm;

	/**
	 * @param callable():list<string> $post_types
	 * @param callable():list<string> $taxonomies
	 * @param callable():mixed|null   $warm
	 */
	public function __construct(
		private readonly Judge $judge,
		private readonly Verdicts $verdicts,
		private readonly Registry $registry,
		callable $post_types,
		callable $taxonomies,
		?callable $warm = null
	) {
		$this->post_types = \Closure::fromCallable( $post_types );
		$this->taxonomies = \Closure::fromCallable( $taxonomies );
		$this->warm       = null !== $warm ? static function () use ( $warm ): void {
			$warm();
		} : static function (): void {};
	}

	/** Begin a scan of everything, from the first post. The caller checked who is asking. */
	public function start(): void {
		update_option(
			Persisted::DETECT_SCAN,
			array(
				'kind'    => PostAbsent::POST,
				'cursor'  => 0,
				'done'    => 0,
				'total'   => $this->count( PostAbsent::POST ) + $this->count( PostAbsent::TERM ),
				'started' => time(),
			),
			false
		);
		// Due now, not in a minute: the page the owner is sent back to spawns the first batch.
		$this->schedule( 0 );
	}

	/** Is a scan running? */
	public function running(): bool {
		return null !== $this->state();
	}

	/** Is there anything for the runner to do — a scan, or objects a save left? */
	public function pending(): bool {
		return $this->running() || array() !== self::left();
	}

	/**
	 * The scan's state, or null while none runs.
	 *
	 * @return array{kind:string,cursor:int,done:int,total:int,started:int}|null
	 */
	public function state(): ?array {
		$state = get_option( Persisted::DETECT_SCAN, null );
		if ( ! is_array( $state ) ) {
			return null;
		}
		return array(
			'kind'    => PostAbsent::TERM === ( $state['kind'] ?? '' ) ? PostAbsent::TERM : PostAbsent::POST,
			'cursor'  => max( 0, (int) ( $state['cursor'] ?? 0 ) ),
			'done'    => max( 0, (int) ( $state['done'] ?? 0 ) ),
			'total'   => max( 0, (int) ( $state['total'] ?? 0 ) ),
			'started' => (int) ( $state['started'] ?? 0 ),
		);
	}

	/** A save's object, left for the runner. */
	public function defer( string $kind, int $id ): void {
		if ( $id <= 0 || ( PostAbsent::POST !== $kind && PostAbsent::TERM !== $kind ) ) {
			return;
		}
		// Under the list's lock: a save deferring one object and the runner taking another off
		// both rewrite the whole row, and one of the two would be lost.
		Lock::around(
			'zl_scan_queue_',
			static function () use ( $kind, $id ): void {
				$left                      = self::left( true );
				$left[ $kind . ':' . $id ] = true;
				update_option( Persisted::DETECT_PENDING, array_keys( $left ), false );
			}
		);
		$this->schedule();
	}

	/**
	 * `admin_init`: cron's work, taken by an administrator's page only when cron has gone silent
	 * (Core\CronFallback, docs/DECISIONS.md decisions 4 and 10), and a continuation a dying cron
	 * run lost armed again (ARM). The cron array is autoloaded and the scan's two options are primed
	 * on wp-admin (Core\Plugin), so a site with nothing to scan pays no query on its admin pages.
	 */
	public function runFromAdmin(): void {
		$do = CronFallback::admin( self::EVENT );
		if ( '' !== $do && $this->pending() ) {
			CronFallback::RUN === $do ? $this->runBatch( CronFallback::BUDGET ) : $this->schedule();
		}
	}

	public function runFromCron(): void {
		if ( $this->pending() ) {
			$this->runBatch( self::CRON_BUDGET );
		}
	}

	/** Judge objects until the budget is spent: the ones a save left first, then the scan's. Returns how many were judged. */
	public function runBatch( float $budget_seconds ): int {
		if ( ! $this->pending() ) {
			return 0;
		}
		// The verdicts table is DB_VERSION 16's: nothing is written into a schema that does
		// not have it yet (Core\Recollector waits the same way).
		if ( ! Upgrader::schemaReady() ) {
			$this->schedule();
			return 0;
		}
		if ( ! Lock::take( 'zl_lang_scan_' ) ) {
			return 0;
		}
		$start = microtime( true );
		$done  = 0;
		try {
			( $this->warm )();
			foreach ( array_keys( self::left() ) as $key ) {
				[ $kind, $id ] = explode( ':', (string) $key, 2 ) + array( '', '0' );
				$this->judgeOne( $kind, (int) $id );
				Lock::around(
					'zl_scan_queue_',
					static function () use ( $key ): void {
						$left = self::left( true );
						unset( $left[ $key ] );
						array() === $left ? delete_option( Persisted::DETECT_PENDING ) : update_option( Persisted::DETECT_PENDING, array_keys( $left ), false );
					}
				);
				++$done;
				if ( ( microtime( true ) - $start ) >= $budget_seconds ) {
					break;
				}
			}
			// At least one object per run, as Core\Recollector: a budget spent before the first
			// object would otherwise be a run that never moves the cursor.
			do {
				$state = $this->state();
				if ( null === $state ) {
					break;
				}
				$ids = $this->nextIds( $state['kind'], $state['cursor'], self::BATCH );
				if ( array() === $ids ) {
					if ( PostAbsent::POST === $state['kind'] ) {
						update_option( Persisted::DETECT_SCAN, array( 'kind' => PostAbsent::TERM, 'cursor' => 0 ) + $state, false );
						continue;
					}
					delete_option( Persisted::DETECT_SCAN );
					$def          = $this->registry->default()['code'] ?? '';
					$scan_default = is_scalar( $def ) ? (string) $def : '';
					AutoMode::scanned( $this->verdicts->countOffDefault( $scan_default ), $scan_default );
					break;
				}
				foreach ( $ids as $id ) {
					$this->judgeOne( $state['kind'], $id );
					$state['cursor'] = $id;
					++$state['done'];
					update_option( Persisted::DETECT_SCAN, $state, false );
					++$done;
					if ( ( microtime( true ) - $start ) >= $budget_seconds ) {
						break 2;
					}
				}
			} while ( ( microtime( true ) - $start ) < $budget_seconds );
		} finally {
			Lock::release( 'zl_lang_scan_' );
		}
		if ( $this->pending() ) {
			$this->schedule();
		} else {
			wp_clear_scheduled_hook( self::EVENT );
		}
		return $done;
	}

	/** Run to the end — for WP-CLI, never from a web request. */
	public function drain(): int {
		$total = 0;
		while ( $this->pending() ) {
			$n = $this->runBatch( PHP_FLOAT_MAX );
			if ( 0 === $n ) {
				break; // done, or the lock is held elsewhere, or the schema is not current: do not spin
			}
			$total += $n;
		}
		return $total;
	}

	/**
	 * The next ids of a kind above a cursor, among what the plugin translates: posts of the translated types in
	 * any status but trash and auto-draft, terms of the translated taxonomies.
	 *
	 * @param list<string>|null $only narrower types (`wp zero-lingua language scan --type`), still among the translated ones
	 * @return list<int>
	 */
	public function nextIds( string $kind, int $cursor, int $limit, ?array $only = null, bool $count = false ): array {
		global $wpdb;
		$types = PostAbsent::TERM === $kind ? ( $this->taxonomies )() : ( $this->post_types )();
		$types = array_values( array_filter( array_map( 'strval', $types ), static fn( string $t ): bool => '' !== $t ) );
		if ( null !== $only ) {
			$types = array_values( array_intersect( $types, $only ) );
		}
		if ( array() === $types ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$args = array_merge( array( $cursor ), $types, $count ? array() : array( max( 1, $limit ) ) );
		$col  = PostAbsent::TERM === $kind ? 'term_id' : 'ID';
		$pick = PostAbsent::TERM === $kind ? 'DISTINCT term_id' : 'ID';
		$what = $count ? "COUNT({$pick})" : $pick;
		$tail = $count ? '' : " ORDER BY {$col} ASC LIMIT %d";
		$sql  = PostAbsent::TERM === $kind
			? "SELECT {$what} FROM {$wpdb->term_taxonomy} WHERE term_id > %d AND taxonomy IN ({$in}){$tail}"
			: "SELECT {$what} FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ({$in}) AND post_status NOT IN ('trash', 'auto-draft'){$tail}";
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $args ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/** How many objects of a kind a scan walks: the «of 40» of the notice's progress line. */
	public function count( string $kind ): int {
		return (int) ( $this->nextIds( $kind, 0, 1, null, true )[0] ?? 0 );
	}

	/** One object, guarded: a detector that throws on one text must not stop the scan. */
	private function judgeOne( string $kind, int $id ): void {
		try {
			$this->judge->judge( $kind, $id );
		} catch ( \Throwable $e ) {
			error_log( '[ZeroLingua] Written-language scan: ' . $kind . ':' . $id . ' was skipped: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a skipped object is a defect somebody has to see.
		}
	}

	/**
	 * The objects left for the runner. $now reads the row past this process's cache (the
	 * per-option cache and `notoptions`, as AI\Usage::record()) for its two read-modify-writes,
	 * defer() and the runner's removal: the runner lives for minutes (hours under
	 * `language scan`), and rewriting the list from a stale copy would drop what saves deferred
	 * meanwhile.
	 *
	 * @return array<string,true> "kind:id" => true
	 */
	private static function left( bool $now = false ): array {
		if ( $now ) {
			wp_cache_delete( Persisted::DETECT_PENDING, 'options' );
			$absent = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $absent ) && isset( $absent[ Persisted::DETECT_PENDING ] ) ) {
				unset( $absent[ Persisted::DETECT_PENDING ] );
				wp_cache_set( 'notoptions', $absent, 'options' );
			}
		}
		$left = get_option( Persisted::DETECT_PENDING, array() );
		$out  = array();
		foreach ( is_array( $left ) ? $left : array() as $key ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[pt]:\d+$/', $key ) ) {
				$out[ $key ] = true;
			}
		}
		return $out;
	}

	private function schedule( int $in = MINUTE_IN_SECONDS ): void {
		if ( false === wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_single_event( time() + $in, self::EVENT );
		}
	}
}
