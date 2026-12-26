<?php
/**
 * Schema + one-time data migrations, kept out of the composition root. run() is called on every
 * request; the DDL step is locked and non-destructive (rename → install → INSERT…SELECT →
 * drop-on-success, never a bare DROP), and one page-cache purge follows an OUTPUT_VERSION bump.
 * Deferred sweeps (deferAdminTask): manage_options only, the same lock, one per admin request in
 * order, the flag set when the work ends; the walks over every post are the re-collect pass's.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

use ZeroLingua\AI\AiSettings;
use ZeroLingua\Admin\Notice;
use ZeroLingua\Frontend\DynamicFields;
use ZeroLingua\Frontend\MenuTranslator;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Store\Schema;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Collector;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\MembershipCollector;

final class Upgrader {

	/**
	 * Bring an already-active install up to the current DB schema, then register the
	 * deferred one-time data migrations. dbDelta creates any missing tables
	 * (idempotent); the sweeps are deferred to the next admin request so a front-end
	 * hit never pays for them, and the walks over every post go to the re-collect pass.
	 */
	public function run( MembershipCollector $membership_collector, Collector $collector, Extractor $extractor, TranslationMemory $tm, Registry $registry, AiSettings $ai_settings, TermRoutesCollector $term_routes_collector, MenuTranslator $menus, TaxonomyTranslator $taxonomies, ?DynamicFields $dynamic_fields = null ): void {
		// Below the 1.0 upgrade floor (floorBlocked(), < 0.12.0): tell the administrator what
		// to update through first, and run nothing below so existing data stays untouched.
		if ( self::floorBlocked() ) {
			add_action( 'admin_notices', array( self::class, 'floorBlockedNotice' ) );
			add_action( 'network_admin_notices', array( self::class, 'floorBlockedNotice' ) );
			return;
		}
		// Autoload seeds, outside the version gate on purpose: each of these rows is read
		// on every request (or every request of some kind), and a missing row costs one
		// `notoptions` SELECT each time. An install already at the current DB_VERSION never
		// enters the gate. add_option() is free when the row exists and never overwrites
		// an admin's value.
		add_option( \ZeroLingua\Lang\Registry::PREFIXED_OPTION, 0, '', true );
		add_option( \ZeroLingua\Lang\Registry::XDEFAULT_OPTION, '', '', true );
		// Read on `wp_loaded` of every request by Routing\DefaultBases::flushIfChanged().
		add_option( Persisted::URL_BASES_RULES, '', '', true );
		// …and the bases themselves, which that same flush (and the category and tag
		// arguments at `init`) reads through UrlBases::activeDefaults(). An empty map reads
		// exactly like no row, and every writer keeps the autoload.
		add_option( Persisted::URL_BASES, array(), '', true );
		// «Has anything on this site been restricted to some languages?» (Store\PostAbsent::FLAG):
		// read by the serving guard, the listings and the menus on every front-end request.
		add_option( Persisted::POST_ABSENT_ON, 0, '', true );
		// «Does zl_id_aliases hold any retired WPML ids?» (Store\IdAliases::FLAG): autoloaded so
		// sites without aliases pay zero queries per product/post; probed once on an admin page.
		if ( is_admin() && ! wp_doing_ajax() && ! array_key_exists( Persisted::ID_ALIASES_ON, wp_load_alloptions() ) && false === get_option( Persisted::ID_ALIASES_ON, false ) ) {
			add_action(
				'admin_init',
				static function (): void {
					if ( current_user_can( 'manage_options' ) && false === get_option( Persisted::ID_ALIASES_ON, false ) ) {
						\ZeroLingua\Store\IdAliases::seedFlag();
					}
				}
			);
		}
		// …and the membership queue below, read right here on every request. Seeded as 0
		// (no work) and consumed back to 0 rather than deleted, so the row stays autoloaded;
		// every writer sets 1 over it («work wanted»).
		add_option( Persisted::MEMBERSHIP_PENDING, 0, '', true );
		// …and «is a translation saved back as the original?» (Store\SavedBack), read by every wp-admin page.
		add_option( Persisted::SAVED_BACK_ON, 0, '', true );
		// …and the HTML seam memo's generation (Seam\PassMemo), read at boot on every
		// request: absent, it would be the same `notoptions` SELECT per request.
		add_option( Persisted::SEAM_GEN, '0', '', true );
		add_option( Persisted::SERVING_GEN, '1', '', true );
		add_option( Persisted::ROUTES_GEN, 1, '', true );
		add_option( Persisted::TERM_ROUTES_GEN, 1, '', true );
		// …and the HTML seam's switch (Seam\Mode), read by every front-end render. Its
		// automatic state is not seeded here: the first read writes it, and that write is
		// what starts the watch (Mode::state()).
		add_option( Persisted::HTML_SEAM_MODE, \ZeroLingua\Seam\Mode::AUTO, '', true );
		// …and the WPML bridge switch (every request; off = 0, as a missing row reads) and the
		// switcher's kept query parameters (every render; none = the empty list names() falls
		// back to). Not the options-page field stamp: it is seeded where it is read
		// (DynamicFields::stampGet()), because once it holds hashes it leaves the autoload and
		// a seed here would read it alone on every request.
		add_option( Persisted::WPML_BRIDGE, 0, '', true );
		// …and the dismissed wp-admin notices (Admin\Notice), read on every admin page.
		add_option( Persisted::NOTICES, array(), '', true );
		add_option( Persisted::SWITCHER_KEEP_QUERY, array(), '', true );
		// …and the languages themselves, read by every request of every kind (Lang\Registry).
		// A row stored without autoload is turned over once, value untouched.
		// The get_option() below is a query only on exactly such a site, and only until then;
		// a site with no row gets none from here — a missing list is the activator's to write.
		if ( ! array_key_exists( Persisted::LANGUAGES, wp_load_alloptions() ) && false !== get_option( Persisted::LANGUAGES, false ) ) {
			wp_set_option_autoload( Persisted::LANGUAGES, true );
		}
		// …and the site owner's switches (Core\SiteOptions), read on every served page and
		// every wp-admin page. Empty reads as the defaults, exactly like no row; save() writes
		// it autoloaded.
		add_option( Persisted::SITE_OPTIONS, array(), '', true );
		// The review-only role (Security\Authz::TRANSLATE): roles live in an autoloaded row, so asking is free.
		Activator::ensureRole();

		$raw_db  = get_option( Persisted::DB_VERSION, 0 );
		$prev_db = is_numeric( $raw_db ) ? (int) $raw_db : 0;
		if ( $prev_db < Schema::DB_VERSION ) {
			// A DDL that already failed its post-condition (usually no CREATE or ALTER) is not retried
			// by every visitor: the retry belongs to an administrator's page, where the notice names the
			// probe, and to WP-cron. A visitor is served the tables that exist either way.
			if ( '' !== self::schemaFailure() && ! wp_doing_cron() ) {
				add_action( 'admin_notices', array( self::class, 'schemaFailedNotice' ) );
				add_action(
					'admin_init',
					function () use ( $prev_db ): void {
						if ( current_user_can( 'manage_options' ) ) {
							$this->updateSchema( $prev_db );
						}
					}
				);
				return;
			}
			if ( ! $this->updateSchema( $prev_db ) ) {
				return;
			}
			if ( \ZeroLingua\Setup\Setup::pending() ) {
				return;
			}
		}
		// A release that changes what a page says raises OUTPUT_VERSION, and the page cache is purged
		// once, compared against the autoloaded row. Purged at shutdown of an administrator's page or
		// wp-cron.php (the web server's user), never a visitor's request nor WP-CLI, whose user may not
		// own a file cache. After the schema gate: a fresh install records the version with its schema.
		if ( self::OUTPUT_VERSION !== self::outputVersion() && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ( is_admin() || wp_doing_cron() ) ) {
			add_action(
				'shutdown',
				function () use ( $tm ): void {
					$this->purgeOnUpdate( $tm );
				}
			);
		}
		// The membership queue a build before 0.13 armed with every version stamp (1 = wanted):
		// forgetting the stamped shape arms a resumable re-collect pass (Core\Recollector).
		if ( get_option( Persisted::MEMBERSHIP_PENDING ) ) {
			update_option( Persisted::MEMBERSHIP_PENDING, 0 );
			delete_option( Recollector::SHAPE_OPTION );
		}
		// The migration table: one ordered walk. The runner sets each flag itself, so no
		// entry can forget it, and Migration::TABLE is the single home of the flag list —
		// including which flags a fresh install retires.
		$migrations = $this->migrations( $extractor, $tm, $registry, $term_routes_collector, $menus, $taxonomies );
		if ( count( $migrations ) !== count( Migration::TABLE ) ) {
			// A TABLE row with no matching entry below would silently never run. (The
			// reverse throws in Migration's constructor.) Log-loud, never fatal: this can
			// only be a programmer error, and the unit and upgrade checks trip on it.
			_doing_it_wrong( __METHOD__, 'Upgrader::migrations() and Migration::TABLE disagree on the sweep list.', '0.5.0' );
		}
		$pending = array();
		foreach ( $migrations as $migration ) {
			$done = get_option( $migration->flag, null );
			if ( $done ) {
				continue; // already ran, or retired by a fresh install.
			}
			// A pending sweep is a row too: its flag is set only on admin_init, and a
			// missing row would be read on every request until then. Stored as 0 = still
			// pending, autoloaded; the end of its work writes 1 over it.
			if ( null === $done ) {
				add_option( $migration->flag, 0, '', true );
			}
			$pending[] = $migration;
		}
		if ( array() !== $pending ) {
			$this->deferAdminTask( $pending );
		}
	}

	/** The schema alone, while the setup card is owed (src/Setup): the sweeps collect, so they wait for it. */
	public function schema(): void {
		$raw_prev = get_option( Persisted::DB_VERSION, 0 );
		$prev     = is_numeric( $raw_prev ) ? (int) $raw_prev : 0;
		if ( self::floorBlocked() || $prev >= Schema::DB_VERSION ) {
			return;
		}
		if ( '' !== self::schemaFailure() && ! wp_doing_cron() ) {
			add_action( 'admin_notices', array( self::class, 'schemaFailedNotice' ) );
			add_action(
				'admin_init',
				function () use ( $prev ): void {
					if ( current_user_can( 'manage_options' ) ) {
						$this->updateSchema( $prev );
					}
				}
			);
			return;
		}
		$this->updateSchema( $prev );
	}

	/**
	 * Bring the tables to the current DDL and, once they are there, stamp the version.
	 * True when the stamp was written; false when another request holds the lock or the
	 * DDL did not land (schemaLanded() has recorded which probe failed).
	 */
	private function updateSchema( int $prev_db ): bool {
		// Single-runner guard: run() executes on plugins_loaded of every request, and two
		// concurrent migrations could interleave destructively (a rename → copy → drop
		// sequence would lose data). acquireLock() frees itself if the process dies
		// mid-migration; only the winner proceeds, the rest bail out for this request.
		if ( ! $this->acquireLock() ) {
			return false;
		}
		try {
			// dbDelta creates missing tables and adds new columns in place.
			Schema::install();
			// Only stamp the version once the DDL above actually landed. Stamping
			// unconditionally is how a half-applied migration becomes permanent: the
			// install looks current, so nothing ever retries it.
			if ( ! self::schemaLanded() ) {
				return false;
			}
			update_option( Persisted::DB_VERSION, Schema::DB_VERSION );
			// The detector's automatic mode starts here for every install that reaches this
			// step: off with a one-time offer. add_option(), so an owner's choice survives;
			// Activator does the same for a fresh activation.
			\ZeroLingua\Detect\AutoMode::seed( $prev_db );
			// A fresh schema has nothing to repair: retire the repair-only sweeps (Migration::TABLE's
			// `true` rows) here too, since Activator::activate() fires once per network activation and
			// a site cloned at the DB level never ran it. Not over data of ours (Setup::hasData()): those are owed.
			if ( 0 === $prev_db && ! \ZeroLingua\Setup\Setup::hasData( true ) ) {
				foreach ( Migration::freshInstallFlags() as $flag ) {
					update_option( $flag, 1 );
				}
				// …and no page cache holds a page a build of ours rendered: the served output
				// starts current, and purgeOnUpdate() has nothing to purge. On whichever request
				// installs the schema, a visitor's too: the one write of the purge mechanism a
				// visit can make, once, riding the fresh install's DDL and the writes above.
				update_option( Persisted::OUTPUT_VERSION, self::OUTPUT_VERSION, true );
			}
			// Unactivated subsite 201+ or fresh clone booting with an empty language registry.
			if ( 0 === $prev_db && array() === ( new Registry() )->all() ) {
				Activator::seedLanguages();
				Activator::ensureRole();
				if ( ! ( new TranslationMemory() )->sources()->hasSources() ) {
					\ZeroLingua\Setup\Setup::arm( false );
				}
				delete_option( 'rewrite_rules' );
			}
		} finally {
			$this->releaseLock();
		}
		if ( \ZeroLingua\Search\FulltextIndex::hasAnyReady() && ! \ZeroLingua\Store\SearchIndexStore::ensureTable() ) {
			$state          = \ZeroLingua\Search\FulltextIndex::state();
			$state['ready'] = array();
			update_option( \ZeroLingua\Search\FulltextIndex::OPTION, $state, true );
		}
		return true;
	}

	/**
	 * The one-time data migrations, in execution order — one entry per Migration::TABLE row.
	 *
	 * @return list<Migration>
	 */
	private function migrations( Extractor $extractor, TranslationMemory $tm, Registry $registry, TermRoutesCollector $term_routes_collector, MenuTranslator $menus, TaxonomyTranslator $taxonomies ): array {
		return array(
			// One-time backfill of the term-routes table — stamp every public
			// term's name-hash and build its translated-slug rows. Runs on fresh
			// installs too (existing terms predate the created_term hook).
			new Migration(
				'zl_term_routes_v1',
				static fn(): bool => $term_routes_collector->rebuildUntil( microtime( true ) + CronFallback::BUDGET ) // by tandas: false = more on the next page
			),
			// String provenance (zl_strings.is_global) for menus and terms. Menus and terms
			// are collected only on their own write events (wp_update_nav_menu,
			// created_term/edited_term), so on a site that already has them a menu or
			// category nobody edits would never be collected and would read as a tombstone.
			// This pass is that first day.
			new Migration(
				'zl_provenance_v1',
				static function () use ( $menus, $taxonomies ): void {
					$menus->rebuildAll();
					$taxonomies->rebuildAll();
				}
			),
			// Hierarchical CPTs' routes need the rewrite base, so stored routes are rebuilt once. Not
			// gated on having one: post types register on `init`, after this, and a site without one
			// rewrites exactly what it read. Whole, not by batches: a suffix is decided once every post
			// has moved (RoutesCollector::rebuildAll()), and half a pass would serve a path twice.
			new Migration(
				'zl_routes_hierarchical_v1',
				static function () use ( $registry, $extractor, $tm ): void {
					( new RoutesCollector(
						$registry,
						new \ZeroLingua\Store\Routes(),
						$extractor,
						$tm,
						new \ZeroLingua\Translate\Hasher(),
						new \ZeroLingua\Routing\UrlBases(),
						new \ZeroLingua\Store\TermRoutes()
					) )->rebuildAll();
				}
			),
			// Addresses that carry a term (`/shop/%product_cat%/`) take its translated slug: one queued rebuild,
			// so they all move together and the old ones redirect.
			new Migration(
				'zl_routes_terms_v1',
				static fn() => RoutesCollector::onTermRoutesChanged()
			),
			// The terms' claim, materialized (Store\TermClaims), after the term rungs on purpose: they
			// stamp through update_term_meta(), so the hooks already fill the table and the rebuild costs
			// one INSERT…SELECT. `false`: wanted on a fresh install too, so nothing else must remember it.
			new Migration(
				'zl_term_claims_v1',
				static function (): void {
					( new \ZeroLingua\Store\TermClaims() )->rebuildAll();
				}
			),
			new Migration(
				'zl_membership_orphans_v1',
				static function (): void {
					( new \ZeroLingua\Store\StringMembership() )->forgetDeletedPosts();
				}
			),
			new Migration(
				'zl_url_bases_v2',
				static function (): void {
					( new \ZeroLingua\Routing\UrlBases() )->migrateV1();
				}
			),
			// The machine verdict sealed on every source row (`zl_strings.machine`) under
			// Extractor::MACHINE_RULE. Resumable: `machine_rule <> Extractor::MACHINE_RULE`
			// is the work list; until it ends the wp-admin filter finishes it on its way in.
			new Migration(
				'zl_machine_sealed_v3',
				static function () use ( $tm ): void {
					$tm->sources()->sealUnsealed();
				}
			),
			new Migration(
				'zl_routes_old_pruned_v1',
				static fn(): bool => ( new \ZeroLingua\Store\Routes() )->pruneRetired()
			),
			// What the loops of every page show, stored on the page (Admin\LoopShown): a page
			// nobody has measured has nothing stored for the status. The walk is started here
			// once (or by an activation, which claims this flag) and run by its own event — one
			// driver, so a walk cron has ended is never read as one to begin.
			new Migration(
				'zl_shown_v1',
				static function (): void {
					\ZeroLingua\Admin\LoopShown::restart();
				}
			),
			new Migration(
				'zl_unlocalized_posts_dropped_v1',
				static function (): void {
					delete_option( Persisted::UNLOCALIZED_POSTS );
				}
			),
			// The tombstones a site carries were never loosened (StringMembership::loosen()): their
			// age is their birth. Stamped now, once; HistoryPrune prunes no orphan until this ran.
			new Migration(
				'zl_tombstones_loosened_v1',
				static function (): void {
					\ZeroLingua\Store\StringMembership::loosenTombstones();
				}
			),
			// …and every global's last claim (StringMembership::claimed()) was its birth: today, once.
			new Migration(
				'zl_globals_claimed_v1',
				static function (): void {
					\ZeroLingua\Store\StringMembership::seeGlobals();
				}
			),
		);
	}

	/** Attempts a sweep gets — a throw, or a request that dies inside it — before it stops and says so. */
	public const TRIES = 3;

	/** The id of the «stopped» notice (Admin\Notice); its dismissal is «Try again». */
	public const STOPPED = 'migration';

	/**
	 * On admin_init (administrator only, single-runner, no time ceiling), the first pending sweep that has not
	 * stopped: one per request, in order (L26722).
	 *
	 * @param list<Migration> $pending
	 */
	private function deferAdminTask( array $pending ): void {
		add_action(
			'admin_init',
			function () use ( $pending ): void {
				if ( ! current_user_can( 'manage_options' ) ) {
					return;
				}
				$record = get_option( Persisted::MIGRATION_TRIES, array() );
				$tries  = is_array( $record ) && ZERO_LINGUA_VERSION === ( $record['v'] ?? null ) ? (array) ( $record['tries'] ?? array() ) : array();
				if ( Notice::dismissed( self::STOPPED, '1' ) ) {
					Notice::forget( self::STOPPED );   // «Try again»: the attempts start over
					$tries = array();
				}
				$save = static function ( array $tries ): void {
					array() === $tries ? delete_option( Persisted::MIGRATION_TRIES ) : update_option( Persisted::MIGRATION_TRIES, array( 'v' => ZERO_LINGUA_VERSION, 'tries' => $tries ), false );
				};
				$next = null;
				foreach ( $pending as $migration ) {
					$tried = (int) ( $tries[ $migration->flag ] ?? 0 );
					if ( $tried < self::TRIES ) {
						$next ??= $migration;
						continue;
					}
					if ( self::TRIES === $tried ) {   // the log line once, on the first page that finds it stopped
						$tries[ $migration->flag ] = $tried + 1;
						$save( $tries );
						self::log( sprintf( '%s did not finish in %d attempts and has stopped; «Try again» or the next plugin version runs it again.', $migration->flag, self::TRIES ) );
					}
					add_action( 'admin_notices', array( self::class, 'stoppedNotice' ) );
				}
				if ( null === $next || ! $this->acquireLock() ) {
					return;   // nothing left to try, or another admin request is already sweeping.
				}
				$tried = (int) ( $tries[ $next->flag ] ?? 0 );
				try {
					if ( function_exists( 'wp_raise_memory_limit' ) ) {
						wp_raise_memory_limit( 'admin' );
					}
					if ( function_exists( 'set_time_limit' ) ) {
						@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.set_time_limit
					}
					$save( array( $next->flag => $tried + 1 ) + $tries );
					$finished = false !== ( $next->work )();
					unset( $tries[ $next->flag ] );   // it returned: its attempts start over
					$save( $tries );
					if ( $finished ) {
						update_option( $next->flag, 1 );
					}
				} catch ( \Throwable $e ) {
					self::log( sprintf( '%s failed (attempt %d of %d): %s', $next->flag, $tried + 1, self::TRIES, $e->getMessage() ) );
				} finally {
					$this->releaseLock();
				}
			}
		);
	}

	/** «Part of the update stopped», on every admin page while a sweep has: «Try again» is the notice's dismissal. */
	public static function stoppedNotice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$html = Notice::html(
			'notice-warning',
			esc_html__( 'Part of the last update could not finish, so it has stopped: some older data is not brought up to date yet. Your site keeps working and your pages are served as before.', 'zero-lingua' ),
			Notice::button( Notice::dismissUrl( self::STOPPED, '1' ), __( 'Try again', 'zero-lingua' ) ),
			'',
			'<details><summary>' . esc_html__( 'What to ask your hosting', 'zero-lingua' ) . '</summary><p>' . esc_html__( 'More PHP memory and a longer time limit for wp-admin. Then click «Try again».', 'zero-lingua' ) . '</p></details>'
		);
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html() and here.
	}

	private static function log( string $message ): void {
		error_log( '[ZeroLingua] Update: ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a stopped update step is a real defect somebody has to see.
	}

	/** The one purge after an update, at shutdown of an administrator's page or a WP-cron run (never WP-CLI, see run()). */
	private function purgeOnUpdate( TranslationMemory $tm ): void {
		if ( ! wp_doing_cron() && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! $this->claimOutputVersion() ) {
			return;
		}
		/**
		 * Whether the page cache is purged once after an update that changed what the plugin serves. Return false to
		 * leave it to your own purge; the update is recorded either way. Documented in docs/HOOKS.md.
		 *
		 * @param bool $purge True.
		 */
		if ( Hooks::filter( 'zero_lingua/purge_on_update', true ) ) {
			$tm->rekeys()->purgeEverything();
		}
	}

	/**
	 * Record this build's served-output version: true when this request recorded it and so owes the
	 * purge. Under the migration lock, asking the database (the autoloaded copy may be stale). The lock
	 * covers the read and the write, not the purge, which calls out while schemaReady() would say no.
	 */
	private function claimOutputVersion(): bool {
		if ( ! $this->acquireLock() ) {
			return false;   // a sweep or another purge holds it.
		}
		try {
			global $wpdb;
			$stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", Persisted::OUTPUT_VERSION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( self::OUTPUT_VERSION === (int) $stored ) {
				// Current, though this request's options did not say so: recorded meanwhile, turned out of
				// the autoload, or lost from a persistent `alloptions` (core's write race). The row is turned
				// over and the cached copy dropped, or every admin page and cron run would come back here.
				wp_set_option_autoload( Persisted::OUTPUT_VERSION, true );
				wp_cache_delete( 'alloptions', 'options' );
				return false;
			}
			update_option( Persisted::OUTPUT_VERSION, self::OUTPUT_VERSION, true );
			return true;
		} finally {
			$this->releaseLock();
		}
	}

	/** The served-output version the page cache was last purged for, from the autoloaded options: never a query of its own. */
	private static function outputVersion(): int {
		$all = wp_load_alloptions();
		return (int) ( $all[ Persisted::OUTPUT_VERSION ] ?? 0 );
	}

	/**
	 * Did the DDL actually apply? A probe of the newest column, so a silent dbDelta failure (the 767-byte
	 * index limit) cannot be stamped done. NEWEST_TABLE / NEWEST_COLUMN move with every DB_VERSION bump.
	 *
	 * @param string $failed Filled with the probe that failed, for the admin notice; '' when current.
	 */
	private static function schemaCurrent( string &$failed = '' ): bool {
		global $wpdb;
		$failed = '';

		// Derived from Schema::tables() so it cannot drift; uses DATABASE() (not $wpdb->dbname,
		// which DB drop-ins may leave empty). A permanently failing probe would re-run dbDelta on every hit.
		$expected = Schema::tables();
		$found    = (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				'SELECT TABLE_NAME FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name LIKE %s',
				$wpdb->esc_like( $wpdb->prefix . 'zl_' ) . '%'
			)
		);
		// The same «can never pass», by case: under lower_case_table_names 1 or 2 a prefix with capitals
		// comes back in lower case. The server compares without case itself, so folding is its rule;
		// asked only when the exact comparison fails.
		$missing = array_diff( $expected, $found );
		if ( array() !== $missing ) {
			$lctn = $wpdb->get_var( 'SELECT @@lower_case_table_names' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( null !== $lctn && '0' !== (string) $lctn ) {
				$missing = array_diff( array_map( 'strtolower', $expected ), array_map( 'strtolower', array_map( 'strval', $found ) ) );
			}
		}
		if ( array() !== $missing ) {
			$failed = 'missing table: ' . implode( ', ', $missing );
			return false;
		}

		// Newest column first (pinned by upgrade-check), then altered columns dbDelta adds in place.
		foreach ( array(
			array( self::newestTable(), self::NEWEST_COLUMN ),
			array( self::newestTable( 'strings' ), 'written_in' ),
			array( self::newestTable( 'post_absent' ), 'redirect_to' ),
		) as $probe ) {
			$col = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare(
					'SELECT COLUMN_NAME FROM information_schema.COLUMNS
					 WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s LIMIT 1',
					$probe[0],
					$probe[1]
				)
			);
			if ( null === $col ) {
				$failed = 'missing column: ' . $probe[0] . '.' . $probe[1];
				return false;
			}
		}
		$missing_index = Schema::missingIndex();
		if ( null !== $missing_index ) {
			$failed = 'missing index: ' . $missing_index;
			return false;
		}
		return true;
	}

	/** The post-condition, recorded. */
	public static function schemaLanded(): bool {
		$failed = '';
		if ( ! self::schemaCurrent( $failed ) ) {
			update_option( Persisted::SCHEMA_FAILED, $failed, true );
			return false;
		}
		if ( '' !== self::schemaFailure() ) {
			delete_option( Persisted::SCHEMA_FAILED );
		}
		return true;
	}

	/**
	 * The probe the last schema update failed, or '' — read from the autoloaded options,
	 * never with a query of its own: on the request that upgrades, a missing row would
	 * otherwise be one more SELECT.
	 */
	private static function schemaFailure(): string {
		$all = wp_load_alloptions();
		return isset( $all[ Persisted::SCHEMA_FAILED ] ) && is_string( $all[ Persisted::SCHEMA_FAILED ] ) ? $all[ Persisted::SCHEMA_FAILED ] : '';
	}

	/**
	 * «The database update did not land», to whoever can fix it, with the probe that
	 * failed — shown on every wp-admin page while the row is set, gone with it.
	 */
	public static function schemaFailedNotice(): void {
		$failed = self::schemaFailure();
		if ( '' === $failed || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// The probe that failed is for whoever fixes it, not here: `wp option get zl_schema_failed` (docs/HOOKS.md).
		printf(
			'<div class="notice notice-error"><p>%s %s</p></div>',
			wp_kses_post( \ZeroLingua\Brand::noticeLabel() ),
			esc_html__( 'The database update did not finish. Ask your hosting provider to let the database user create and change tables; it tries again by itself.', 'zero-lingua' )
		);
	}

	/** Minimum schema version 1.0 upgrades from (0.12.0, DB_VERSION 18). Below it — and for legacy `zs_lxe_*` installs — see floorBlocked(). */
	public const FLOOR_DB_VERSION  = 18;
	public const OLDEST_DB_VERSION = self::FLOOR_DB_VERSION;
	public const LEGACY_DB_VERSION = 'zs_lxe_db_version';

	/**
	 * What the plugin serves, versioned by hand: bump it in a release whose code changes what
	 * a page served before it would now say (a route, an attribute, a body, a card), and every
	 * site's page cache is purged once after the update (purgeOnUpdate()). A release that
	 * changes nothing a visitor receives leaves it alone. 0 is the absence of the row. The
	 * history of each value is in git and docs/DECISIONS.md.
	 */
	public const OUTPUT_VERSION = 8;

	/**
	 * The newest column added by Schema::install(), the post-condition that the DDL landed. Move it with
	 * every DB_VERSION bump; upgrade-check.php asserts it is the last column of NEWEST_TABLE.
	 */
	private const NEWEST_COLUMN = 'content'; // DB_VERSION 21

	/**
	 * …and its table: a column name alone can match an older column elsewhere (`created_at`, `locked`).
	 * upgrade-check asserts the pair against the database's own column order.
	 */
	private const NEWEST_TABLE = 'search_index';

	/** The table the newest (or named) column lives on, resolved through Schema (0.12+ tables only). */
	private static function newestTable( string $table = self::NEWEST_TABLE ): string {
		$by_name = array(
			'history'      => Schema::history(),
			'strings'      => Schema::strings(),
			'post_absent'  => Schema::postAbsent(),
			'search_index' => Schema::searchIndex(),
		);
		return $by_name[ $table ] ?? Schema::translations();
	}

	/**
	 * Take the migration lock (Core\Lock): a GET_LOCK that frees itself if the request dies
	 * mid-migration, or the row fallback, taken over only after an hour — longer than any
	 * real single-table copy.
	 */
	private function acquireLock(): bool {
		return Lock::take( 'zl_migrate_' );
	}

	/**
	 * May the data migrations touch the tables yet? The version is stamped (only after schemaCurrent())
	 * and no request holds the migration lock (a young fallback row counts, Core\Lock::isFree()). The
	 * re-collect pass asks before every run: half-migrated tables would fail in silence.
	 */
	public static function schemaReady(): bool {
		$raw_db = get_option( Persisted::DB_VERSION, 0 );
		return ( is_numeric( $raw_db ) ? (int) $raw_db : 0 ) >= Schema::DB_VERSION && Lock::isFree( 'zl_migrate_' );
	}

	private function releaseLock(): void {
		Lock::release( 'zl_migrate_' );
	}

	/**
	 * Is this existing install below the 1.0 upgrade floor (0.12.0, FLOOR_DB_VERSION)?
	 * True when `0 < zl_db_version < FLOOR_DB_VERSION`, or when `zl_db_version` is absent
	 * and legacy `zs_lxe_db_version` exists. Fresh installs (`0` and no legacy row) pass.
	 */
	public static function floorBlocked(): bool {
		$raw_db = get_option( Persisted::DB_VERSION, 0 );
		$db     = is_numeric( $raw_db ) ? (int) $raw_db : 0;
		if ( $db > 0 ) {
			return $db < self::FLOOR_DB_VERSION;
		}
		return false !== get_option( self::LEGACY_DB_VERSION, false );
	}

	/** Alias of floorBlocked() for existing callers. */
	public static function tooOld(): bool {
		return self::floorBlocked();
	}

	/** Helpful admin notice telling administrators to update through 0.12 to 0.16 before 1.0. */
	public static function floorBlockedNotice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s %s</p></div>',
			wp_kses_post( \ZeroLingua\Brand::noticeLabel() ),
			esc_html__( 'Update to Zerø Lingua 0.12 to 0.16 first so your existing translations and settings upgrade smoothly, then update to 1.0. Your current data is safe and untouched.', 'zero-lingua' )
		);
	}

	/** Alias of floorBlockedNotice() for existing callers. */
	public static function tooOldNotice(): void {
		self::floorBlockedNotice();
	}

}
