<?php
/**
 * One row of the Upgrader's migration table: a one-time sweep's gate flag and its deferred work.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

final class Migration {

	/**
	 * The flag table, one row per one-time sweep, in execution order. true = a fresh schema stamps it done at
	 * once; false = wanted even on a new install (the why on each row and in Upgrader::migrations()).
	 */
	public const TABLE = array(
		// Existing terms predate the created_term hook.
		'zl_term_routes_v1'         => false,
		// Pre-existing menus and categories have the same cold-start problem
		// activation cannot see.
		'zl_provenance_v1'          => false,
		// Routes built before the hierarchical-CPT fix need one rebuild; on a
		// fresh site the rebuild writes back exactly what it read.
		'zl_routes_hierarchical_v1' => false,
		// A type's permalink that names a taxonomy carries the term's translated slug (1.0).
		'zl_routes_terms_v1'        => true,
		// The terms' claim, materialized from the stamps the two term rungs above
		// write. On a site with no terms it is one INSERT…SELECT that inserts nothing.
		'zl_term_claims_v1'               => false,
		// Deleted-post membership cleanup (`StringMembership::forgetDeletedPosts()`), kept for 0.12 sites.
		'zl_membership_orphans_v1'        => true,
		// v1-to-v2 URL bases rewrite (`UrlBases::migrateV1()`), kept for 0.12 sites.
		'zl_url_bases_v2'                 => true,
		// The machine verdict, sealed on every source row under Extractor::MACHINE_RULE.
		// On an empty strings table it is one indexed probe.
		'zl_machine_sealed_v3'            => false,
		// Bounded batch prune of orphan/duplicate rows in `zl_routes_old`, kept for 0.12 sites.
		'zl_routes_old_pruned_v1'         => true,
		// What the loops of every page show, measured once and stored on the page
		// (Admin\LoopShown). On an empty site it walks nothing.
		'zl_shown_v1'                     => false,
		// Retired route-padlock option drop (DECISIONS L24967), kept for 0.12 sites.
		'zl_unlocalized_posts_dropped_v1' => true,
		// Today's tombstones count their 30 days to the orphan prune from the upgrade
		// (L27003). `false`: on an empty table it is one UPDATE that touches nothing.
		'zl_tombstones_loosened_v1'       => false,
		// …and every global counts as claimed today (L27041). `false`, for the same reason.
		'zl_globals_claimed_v1'           => false,
	);

	public function __construct(
		public readonly string $flag,
		public readonly \Closure $work
	) {
		if ( ! isset( self::TABLE[ $flag ] ) ) {
			// An undeclared flag would run but never join freshInstallFlags().
			// Throws in the first dev request or test run, never in a shipped build.
			throw new \LogicException( sprintf( "Migration flag '%s' is not declared in Migration::TABLE.", esc_html( $flag ) ) );
		}
	}

	/**
	 * The sweep flags a fresh install stamps done immediately (Activator::activateSite(),
	 * Upgrader::run()). Derived from the table the runner walks, so it cannot drift.
	 *
	 * @return string[]
	 */
	public static function freshInstallFlags(): array {
		return array_keys( array_filter( self::TABLE ) );
	}
}
