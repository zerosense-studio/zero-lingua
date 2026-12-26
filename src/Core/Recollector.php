<?php
/**
 * The re-collect pass: rows follow the CLAIM, every time the claim changes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

use ZeroLingua\Blocks\BlockFormats;
use ZeroLingua\Bricks\Frontier;
use ZeroLingua\Store\MemoryState;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Translate\HomeRekey;
use ZeroLingua\Translate\MembershipCollector;

final class Recollector {

	/** The claim shape the rows were last collected under. */
	public const SHAPE_OPTION = Persisted::CLAIM_SHAPE;

	/** Last post ID processed by the pending pass; absent = no pass pending. */
	public const CURSOR_OPTION = Persisted::RECOLLECT_CURSOR;

	/** The shape the pending pass was armed under; absent for a pass armed by a build before it existed. */
	public const ARMED_OPTION = Persisted::RECOLLECT_ARMED;

	/** WP-cron continuation while a pass is pending. */
	public const EVENT = Persisted::RECOLLECT;

	/**
	 * Bump when a claim OUTSIDE the Bricks frontier widens or narrows (the Etch walker, a block format,
	 * a field door, SEO meta, title/excerpt rules); the frontier's tables are fingerprinted. Fold into
	 * the current value only while no release stamps it yet.
	 */
	public const SHAPE_VERSION = 16; // 16: an SEO plugin's own post meta (DynamicFields::SEO_META) and a builder's document are no field

	/** Posts per query. */
	public const BATCH = 50;

	/**
	 * @param \Closure(\WP_Post):void                                      $collect    What a save does for one post.
	 * @param \Closure(float):(bool|void)|null                             $onComplete Run before the shape is stamped, until it answers non-false.
	 * @param \Closure(float):bool|array<string,\Closure(float):bool>|null $prepare    Table-wide steps before the first post, in order, each until true; idempotent.
	 * @param \Closure():int|null                                          $stale      The rollback probe (probeIfDue()): rows the current claim would key differently.
	 */
	public function __construct( private readonly \Closure $collect, private readonly ?\Closure $onComplete = null, \Closure|array|null $prepare = null, private readonly ?\Closure $stale = null ) {
		$this->steps = $prepare instanceof \Closure ? array( 'prepare' => $prepare ) : (array) $prepare;
	}

	/** @var array<string,\Closure(float):bool> the steps before the first post, by name, in order. */
	private readonly array $steps;

	/** @var array<int,string>|null the universe's post types, asked once per runner (universeTypes()). */
	private ?array $types = null;

	/** The fingerprint of everything the walk claims. */
	public static function shape(): string {
		$parts = array( self::SHAPE_VERSION, Frontier::shape() );
		// WordPress' own blocks (Core\SiteOptions): claiming them or not is a claim change.
		// «Auto» is keyed on what it resolves to on this install
		// (Blocks\BlockFormats::coreBlocksAuto()), so WordPress or Etch arriving or leaving
		// re-collects too. Never a filter's answer: this is read at `plugins_loaded`, before
		// a theme loads, and a stamp that heard the theme would never match the next boot's.
		$core    = SiteOptions::coreBlocks();
		$parts[] = 'auto' !== $core ? 'core-blocks:' . $core : 'core-blocks:auto:' . BlockFormats::coreBlocksAuto();
		// A field never translated narrows the claim (L26612); absent while none, so no site re-collects for it.
		$never = SiteOptions::neverFields();
		if ( array() !== $never ) {
			$parts[] = $never;
		}
		if ( defined( 'ELEMENTOR_VERSION' ) && \ZeroLingua\Elementor\Documents::active() ) {
			$parts[] = 'elementor:' . \ZeroLingua\Elementor\Frontier::shape();
		}
		return md5( (string) json_encode( $parts ) );
	}

	/** Does a stored shape call for a pass? The pure half. */
	public static function needsPass( ?string $stored, string $current ): bool {
		return $stored !== $current;
	}

	public function register(): void {
		// Arm on non-AJAX requests: admin-ajax.php never runs the pass and must not reload
		// alloptions or query recollect state on every frontend/plugin AJAX hit.
		if ( ! function_exists( 'wp_doing_ajax' ) || ! wp_doing_ajax() ) {
			$this->armIfShapeChanged();
		}
		add_action( 'admin_init', array( $this, 'runFromAdmin' ) );
		add_action( self::EVENT, array( $this, 'runFromCron' ) );
	}

	/**
	 * The pass for one post, now: exactly what a batch runs per post, in save_post's order. For a
	 * writer that changed a post's document and needs its rows before it goes on (Detect\RoleSwap),
	 * outside any pass: no cursor moves and nothing is armed.
	 */
	public function collectPost( \WP_Post $post ): void {
		( $this->collect )( $post );
	}

	/**
	 * collectPost() for a post as the database stores it now — for `wp zero-lingua search-replace`
	 * (Cli\SearchReplaceCommand), which runs right after `wp search-replace`, a direct write that
	 * leaves a persistent object cache holding the old post and its meta. This post's two cache
	 * entries go first — not clean_post_cache(), which would also invalidate every cached post
	 * query of the site, once per post of the run.
	 */
	public function collectStored( int $post_id ): void {
		wp_cache_delete( $post_id, 'posts' );
		wp_cache_delete( $post_id, 'post_meta' );
		$post = get_post( $post_id );
		if ( $post instanceof \WP_Post ) {
			$this->collectPost( $post );
		}
	}

	/** A pass is pending when the cursor option exists (0 = nothing done yet). */
	public function pending(): bool {
		return false !== get_option( self::CURSOR_OPTION, false );
	}

	/**
	 * How far the pending pass is, for Admin\CronNotice: [posts done, posts in all], the latter 0 until the pass's
	 * first run has counted it; null while no pass is pending.
	 *
	 * @return array{0:int,1:int}|null
	 */
	public static function progress(): ?array {
		if ( false === get_option( self::CURSOR_OPTION, false ) ) {
			return null;
		}
		$step = self::step();
		return array( $step['done'], $step['total'] );
	}

	/**
	 * Is the step before the first post named $name still owed on this site (IdentityRekey::pending())?
	 * Free on a settled site: the stamped shape is autoloaded and equals the current one exactly when no
	 * pass is owed; only otherwise is the step record read. A step given up reads as done.
	 */
	public static function owes( string $name ): bool {
		if ( get_option( self::SHAPE_OPTION, null ) === self::shape() ) {
			return false;
		}
		return ! in_array( $name, self::step()['prepared'], true );
	}

	public function armIfShapeChanged(): void {
		$stored = get_option( self::SHAPE_OPTION, null );
		$shape  = self::shape();
		if ( ! self::needsPass( is_string( $stored ) ? $stored : null, $shape ) ) {
			return;
		}
		// Read again past this request's copy of the options before arming: a pass that ended
		// after this request loaded them stamped the shape, and arming on the old copy ran the
		// whole pass a second time (audit 03-10). Only on a mismatch, which is rare.
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( self::SHAPE_OPTION, 'options' );
		$stored = get_option( self::SHAPE_OPTION, null );
		if ( ! self::needsPass( is_string( $stored ) ? $stored : null, $shape ) ) {
			return;
		}
		// A pass already in flight continues only when it was armed under this very
		// shape. Armed under another one (or under a build that did not record it),
		// its cursor counts posts the current claim never visited: restart at 0. The
		// completion stamp and onComplete then stay correct — the whole universe was
		// walked under the shape being stamped.
		if ( $this->pending() && get_option( self::ARMED_OPTION, null ) === $shape ) {
			return;
		}
		update_option( self::CURSOR_OPTION, 0, false );
		update_option( self::ARMED_OPTION, $shape, false );
		// The address the rows are keyed under, where none is recorded yet: the
		// probe that records it waits for the pass, whose last step would take a move made meanwhile
		// for that address (Translate\HomeRekey::settle()).
		if ( '' === HomeRekey::keyedHome() ) {
			HomeRekey::record( HomeRekey::storedHome() );
		}
		// A new pass gives the steps before its first post, and the one after its last,
		// their tries back — and asks every step before the first post again.
		self::saveStepFields( self::FRESH_STEPS );
		$this->scheduleContinuation();
	}

	/** Seconds a cron run may spend. */
	public const CRON_BUDGET = 20.0;

	/**
	 * The pass and the probe are cron's. Core\CronFallback's rule: a full admin page takes
	 * BUDGET seconds only when cron has left the continuation past its grace, and arms the
	 * continuation again when a dying cron run lost it.
	 */
	public function runFromAdmin(): void {
		$do = CronFallback::admin( self::EVENT );
		if ( CronFallback::RUN === $do && $this->pending() ) {
			$this->runBatch( CronFallback::BUDGET );
		} elseif ( CronFallback::RUN === $do ) {
			$this->probeIfDue();
		} elseif ( CronFallback::ARM === $do && $this->pending() ) {
			$this->scheduleContinuation();
		} elseif ( CronFallback::ARM === $do ) {
			$raw_probe = get_option( Persisted::IDENTITY_PROBE, 0 );
			$this->scheduleProbe( max( time(), is_numeric( $raw_probe ) ? (int) $raw_probe : 0 ) );
		}
	}

	public function runFromCron(): void {
		if ( $this->pending() ) {
			$this->runBatch( self::CRON_BUDGET );
			return;
		}
		$this->probeIfDue();
	}

	/** Seconds between two probes for rows a build without this pass wrote (probeIfDue()). */
	public const PROBE_INTERVAL = 6 * HOUR_IN_SECONDS;

	/**
	 * A rollback leaves no shape behind, so it is looked for in the rows: every PROBE_INTERVAL while no
	 * pass is pending (cron or an admin page, never the front end), `$stale` asks whether any row written
	 * since the last pass is keyed in a way the current claim is not. Found: the stored shape is forgotten
	 * and a pass is armed, as an update does.
	 */
	public function probeIfDue(): void {
		if ( null === $this->stale || $this->pending() ) {
			return;
		}
		$raw_due = get_option( Persisted::IDENTITY_PROBE, 0 );
		$due     = is_numeric( $raw_due ) ? (int) $raw_due : 0;
		if ( time() < $due ) {
			$this->scheduleProbe( $due );
			return;
		}
		// The probe reads the tables the pass would migrate: not while another request
		// is still bringing them up to date (Upgrader::schemaReady()). Asked again in a
		// minute, so a site whose only runner is cron keeps its chain.
		if ( ! Upgrader::schemaReady() ) {
			$this->scheduleProbe( time() + MINUTE_IN_SECONDS );
			return;
		}
		if ( ! Lock::take( 'zl_recollect_' ) ) {
			return;
		}
		try {
			update_option( Persisted::IDENTITY_PROBE, time() + self::PROBE_INTERVAL, true );
			$found = (int) ( $this->stale )();
		} catch ( \Throwable $e ) {
			self::log( 'the probe for rows a foreign build wrote failed: ' . $e->getMessage() );
			$found = 0;
		} finally {
			Lock::release( 'zl_recollect_' );
		}
		if ( $found > 0 ) {
			// Two probes answer here (Core\Plugin): the rows a build without this pass wrote, and
			// the rows that carry an address the site no longer has, which
			// Translate\HomeRekey::stale() names in a line of its own.
			self::log( sprintf( '%d row(s) are keyed in a way the current claim does not key them (written by a build without this pass — a rollback and back? — or carrying the site\'s previous address): a pass is armed.', $found ) );
			delete_option( self::SHAPE_OPTION );
			$this->armIfShapeChanged();
			return;
		}
		$this->scheduleProbe( time() + self::PROBE_INTERVAL );
	}

	/** The cron chain that keeps probing on a site whose administrator never visits. */
	private function scheduleProbe( int $at ): void {
		if ( null !== $this->stale && ! $this->pending() && ! wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_single_event( $at, self::EVENT );
		}
	}

	/** Take posts above the cursor until the budget is spent or the universe is done; returns how many. */
	public function runBatch( float $budget_seconds ): int {
		if ( ! $this->pending() ) {
			return 0;
		}
		// Not before the schema is current: the pass is registered before the Upgrader
		// runs, and a request during the DDL would work against the old tables and mark
		// itself done. Nothing moves until Upgrader::schemaReady(); the continuation stays
		// armed, because on a site whose only runner is cron nobody else would arm it again.
		if ( ! Upgrader::schemaReady() ) {
			$this->scheduleContinuation();
			return 0;
		}
		if ( ! Lock::take( 'zl_recollect_' ) ) {
			return 0;
		}
		$done  = 0;
		$start = microtime( true );
		try {
			if ( function_exists( 'wp_raise_memory_limit' ) ) {
				wp_raise_memory_limit( 'admin' );
			}
			do {
				$raw_cursor = get_option( self::CURSOR_OPTION, 0 );
				$cursor     = is_numeric( $raw_cursor ) ? (int) $raw_cursor : 0;
				if ( 0 === $cursor && ! $this->prepared( $start + $budget_seconds ) ) {
					if ( $this->retry_prepare ) {
						continue; // it threw and has tries left: again, while this run's budget lasts
					}
					break; // the step before the first post is not finished: the next run goes on with it
				}
				$ids    = $this->nextIds( $cursor );
				if ( null === $ids ) {
					break; // the database did not answer: the next run asks again from the same post
				}
				if ( array() === $ids ) {
					// The universe is done — and the shape is stamped last, after the step that
					// hangs from completion has answered, so a fatal inside that step leaves the
					// pass pending for the next run instead of stamped and unfinished.
					if ( ! $this->completed( $start + $budget_seconds ) ) {
						if ( $this->retry_complete ) {
							continue; // it threw and has tries left: again, while this run's budget lasts
						}
						break; // not finished: the next run goes on with it, and nothing is stamped
					}
					// The shape first: a request that reads «no pass pending» must also read it stamped.
					update_option( self::SHAPE_OPTION, self::shape(), true );
					delete_option( self::CURSOR_OPTION );
					delete_option( self::ARMED_OPTION );
					wp_clear_scheduled_hook( self::EVENT );
					update_option( Persisted::IDENTITY_PROBE, time() + self::PROBE_INTERVAL, true );
					$this->scheduleProbe( time() + self::PROBE_INTERVAL );
					self::saveStepFields( array( 'post' => 0 ) + self::FRESH_STEPS );
					return $done;
				}
				foreach ( $ids as $id ) {
					$this->collectOne( $id );
					update_option( self::CURSOR_OPTION, $id, false );
					++$done;
					if ( ( microtime( true ) - $start ) >= $budget_seconds ) {
						break 2;
					}
				}
			} while ( ( microtime( true ) - $start ) < $budget_seconds );
		} finally {
			Lock::release( 'zl_recollect_' );
		}
		$this->scheduleContinuation();
		return $done;
	}

	/** Times a step before the first post may throw, or die, before the pass goes on without it. */
	public const PREPARE_TRIES = 3;

	/** Times the step at the end of the pass may throw, or die, before the shape is stamped without it. */
	public const COMPLETE_TRIES = 3;

	/** What the step record says of the guarded steps and the progress when a pass is armed, and when one is stamped. */
	private const FRESH_STEPS = array(
		'done'              => 0,
		'total'             => 0,
		'preparing'         => false,
		'prepare_failures'  => 0,
		'prepared'          => array(),
		'completing'        => false,
		'complete_failures' => 0,
	);

	/** Set by prepared() when a step threw and has tries left: runBatch() asks again within its budget. */
	private bool $retry_prepare = false;

	/** Set by completed() when the step at the end threw and has tries left. */
	private bool $retry_complete = false;

	/** Have the steps before the first post finished? */
	private function prepared( float $deadline ): bool {
		$this->retry_prepare = false;
		foreach ( $this->steps as $name => $step ) {
			if ( in_array( (string) $name, self::step()['prepared'], true ) ) {
				continue;
			}
			$done = $this->attempt( 'preparing', 'prepare_failures', self::PREPARE_TRIES, $step, $deadline, 'the step before the first post' . ( 'prepare' === $name ? '' : ' (' . $name . ')' ) );
			if ( null === $done ) {
				$this->retry_prepare = true;
				return false;
			}
			if ( ! $done ) {
				return false;
			}
			$prepared   = self::step()['prepared'];
			$prepared[] = (string) $name;
			self::saveStepFields(
				array(
					'prepared'         => $prepared,
					'preparing'        => false,
					'prepare_failures' => 0,
				)
			);
		}
		return true;
	}

	/** Has the step at the end of the pass finished? */
	private function completed( float $deadline ): bool {
		$this->retry_complete = false;
		if ( null === $this->onComplete ) {
			return true;
		}
		$onComplete = $this->onComplete;
		$done       = $this->attempt(
			'completing',
			'complete_failures',
			self::COMPLETE_TRIES,
			static fn( float $deadline ): bool => false !== $onComplete( $deadline ),
			$deadline,
			'the step at the end of the pass'
		);
		if ( null === $done ) {
			$this->retry_complete = true;
			return false;
		}
		return $done;
	}

	/**
	 * One guarded attempt at a step that may throw or kill its request. True: it finished, or it has failed its
	 * tries and is given up (logged). False: it answered «not yet». Null: it threw and has tries left.
	 *
	 * @param \Closure(float):bool $step
	 */
	private function attempt( string $marker, string $failures_field, int $tries, \Closure $step, float $deadline, string $what ): ?bool {
		$record   = self::step();
		$failures = (int) $record[ $failures_field ];
		if ( $record[ $marker ] ) {
			++$failures;
			self::log( $what . ' did not return: the run died inside it (a fatal error or a time limit)' );
		}
		if ( $failures >= $tries ) {
			self::saveStepFields( array( $marker => false, $failures_field => $failures ) );
			if ( (int) $record[ $failures_field ] < $tries ) {
				self::log( sprintf( '%s failed %d times and is given up; the pass goes on without it', $what, $failures ) );
			}
			return true;
		}
		self::saveStepFields( array( $marker => true, $failures_field => $failures ) );
		try {
			$done = (bool) $step( $deadline );
			self::saveStepFields( array( $marker => false, $failures_field => $failures ) );
			return $done;
		} catch ( \Throwable $e ) {
			++$failures;
			self::saveStepFields( array( $marker => false, $failures_field => $failures ) );
			self::log( $what . ' failed: ' . $e->getMessage() );
			if ( $failures >= $tries ) {
				self::log( sprintf( '%s failed %d times and is given up; the pass goes on without it', $what, $failures ) );
				return true;
			}
			return null;
		}
	}

	/** One post, guarded, and counted. A post the previous run died inside is skipped rather than tried again. */
	private function collectOne( int $id ): void {
		if ( self::step()['post'] === $id ) {
			self::skip( $id, 'a run died while collecting it (a fatal error or a time limit)' );
			self::saveStepFields( array( 'post' => 0, 'done' => self::step()['done'] + 1 ) );
			return;
		}
		self::saveStepFields( array( 'post' => $id ) );
		try {
			$post = get_post( $id );
			if ( $post instanceof \WP_Post ) {
				( $this->collect )( $post );
			}
			self::forgive( $id );
		} catch ( \Throwable $e ) {
			self::skip( $id, $e->getMessage() );
		}
		// Out of the post before the cursor moves past it: a request that dies between
		// the two collects this post once more (every collector is idempotent) instead
		// of reading a finished post as one it died inside.
		self::saveStepFields( array( 'post' => 0, 'done' => self::step()['done'] + 1 ) );
	}

	/** @return array{post:int,done:int,total:int,preparing:bool,prepare_failures:int,prepared:array<int,string>,completing:bool,complete_failures:int} */
	private static function step(): array {
		$step = get_option( Persisted::RECOLLECT_STEP, array() );
		$step = is_array( $step ) ? $step : array();
		return array(
			'post'              => (int) ( $step['post'] ?? 0 ),
			// The pass's progress (progress()): posts collected, and the universe counted at its first page.
			'done'              => (int) ( $step['done'] ?? 0 ),
			'total'             => (int) ( $step['total'] ?? 0 ),
			'preparing'         => ! empty( $step['preparing'] ),
			'prepare_failures'  => (int) ( $step['prepare_failures'] ?? 0 ),
			// The steps before the first post this pass has finished (or given up), by name.
			'prepared'          => array_values( array_map( 'strval', is_array( $step['prepared'] ?? null ) ? $step['prepared'] : array() ) ),
			'completing'        => ! empty( $step['completing'] ),
			'complete_failures' => (int) ( $step['complete_failures'] ?? 0 ),
		);
	}

	/** @param array<string,mixed> $fields merged over the stored record */
	private static function saveStepFields( array $fields ): void {
		update_option( Persisted::RECOLLECT_STEP, array_merge( self::step(), $fields ), false );
	}

	/**
	 * The posts a pass could not collect, post id => why.
	 *
	 * @return array<int,string>
	 */
	public static function skipped(): array {
		$skipped = get_option( Persisted::RECOLLECT_SKIPPED, array() );
		return is_array( $skipped ) ? $skipped : array();
	}

	/** A skipped post was collected after all (by a later pass, or by its own save). */
	public static function forgive( int $post_id ): void {
		$skipped = self::skipped();
		if ( ! isset( $skipped[ $post_id ] ) ) {
			return;
		}
		unset( $skipped[ $post_id ] );
		if ( array() === $skipped ) {
			delete_option( Persisted::RECOLLECT_SKIPPED );
			return;
		}
		update_option( Persisted::RECOLLECT_SKIPPED, $skipped, false );
	}

	private static function skip( int $post_id, string $why ): void {
		$skipped             = self::skipped();
		$skipped[ $post_id ] = substr( $why, 0, 200 );
		update_option( Persisted::RECOLLECT_SKIPPED, $skipped, false );
		self::log( 'post ' . $post_id . ' was skipped and will be collected on its next save: ' . $why );
	}

	private static function log( string $message ): void {
		error_log( '[ZeroLingua] Re-collect pass: ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a skipped post is a real defect somebody has to see.
	}

	/** Run to completion — for WP-CLI and the checks, never from a web request. */
	public function drain(): int {
		$total = 0;
		while ( $this->pending() ) {
			$n = $this->runBatch( PHP_FLOAT_MAX );
			if ( 0 === $n ) {
				break; // done and stamped, or the lock is held elsewhere: do not spin
			}
			$total += $n;
		}
		return $total;
	}

	/**
	 * The membership universe, above the cursor: every post type that owns a row, the public types and the
	 * block/template types, in any status but trash and auto-draft (the collectors refuse those anyway).
	 * Null when a read failed: an unread list is not the end of it.
	 *
	 * @return array<int,int>|null
	 */
	private function nextIds( int $cursor ): ?array {
		global $wpdb;
		$types = $this->universeTypes();
		if ( null === $types ) {
			return null;
		}
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$where = "post_type IN ({$in}) AND post_status NOT IN ('trash', 'auto-draft')";
		if ( 0 === self::step()['total'] ) {
			// The pass's size, once per pass, for the «X of Y» an administrator reads (progress()).
			self::saveStepFields( array( 'total' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE {$where}", ...$types ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
		}
		$sql = $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND {$where} ORDER BY ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$cursor,
			...array_merge( $types, array( self::BATCH ) )
		);
		$ids = (array) $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return MemoryState::readFailed() ? null : array_map( 'intval', $ids );
	}

	/**
	 * The post types the pass walks, asked once per runner: membership's own (MembershipCollector::postTypes()),
	 * plus every type that has a row in zl_string_post — one DISTINCT over the join. Null when it failed.
	 *
	 * @return array<int,string>|null
	 */
	private function universeTypes(): ?array {
		if ( null !== $this->types ) {
			return $this->types;
		}
		$types = MembershipCollector::postTypes();
		$held  = ( new StringMembership() )->heldPostTypes();
		if ( MemoryState::readFailed() ) {
			return null;
		}
		foreach ( $held as $type ) {
			if ( is_string( $type ) && '' !== $type ) {
				$types[] = $type;
			}
		}
		$this->types = array_values( array_unique( $types ) );
		return $this->types;
	}

	private function scheduleContinuation(): void {
		if ( ! $this->pending() ) {
			return;
		}
		$next = wp_next_scheduled( self::EVENT );
		if ( false !== $next && $next <= time() + MINUTE_IN_SECONDS ) {
			return;
		}
		// The event hook is shared with the probe's chain (scheduleProbe), which waits an
		// interval: a pass armed meanwhile needs its continuation in a minute, not hours.
		if ( false !== $next ) {
			wp_clear_scheduled_hook( self::EVENT );
		}
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::EVENT );
	}


}
