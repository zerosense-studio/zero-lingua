<?php
/**
 * Activation / deactivation: schema install and language seed.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

use ZeroLingua\Lang\Catalog;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\Schema;

final class Activator {

	/**
	 * Cap on the inline network fan-out, so the activation request does not time out
	 * half-way. A skipped site loses nothing essential: its first boot brings the schema
	 * up (Upgrader::run), and only seeded languages and a rewrite flush wait.
	 */
	private const NETWORK_FANOUT_CAP = 200;

	/**
	 * @param bool $network_wide WordPress passes true when the plugin is being
	 *                           network-activated. The hook still fires only ONCE
	 *                           for the whole network, so we visit the sites here.
	 */
	public static function activate( $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			foreach ( get_sites( array( 'number' => self::NETWORK_FANOUT_CAP, 'fields' => 'ids', 'archived' => 0, 'deleted' => 0 ) ) as $site_id ) {
				switch_to_blog( (int) $site_id );
				try {
					self::activateSite();
				} finally {
					restore_current_blog();
				}
			}
			return;
		}
		// Only «Activate» on the Plugins screen takes the owner to the setup card: not a bulk one, WP-CLI, REST
		// or another plugin's installer.
		$action = isset( $_GET['action'] ) && is_string( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core checked it
		self::activateSite( 'plugins.php' === ( $GLOBALS['pagenow'] ?? '' ) && 'activate' === $action );
	}

	/** Activate the CURRENT blog. Idempotent, so the network fan-out may call it for a site that is already set up. */
	public static function activateSite( bool $to_setup = false ): void {
		// Below the 1.0 upgrade floor (Upgrader::floorBlocked()): do nothing — seeding or
		// stamping a fresh schema would bury the real data beside an empty one. Upgrader::run()
		// tells the administrator to update through 0.12 to 0.16 first.
		if ( Upgrader::floorBlocked() ) {
			return;
		}
		$raw_db  = get_option( Persisted::DB_VERSION, 0 );
		$prev_db = is_numeric( $raw_db ) ? (int) $raw_db : 0;
		Schema::install();
		// New is what the site holds, not a missing stamp (a partial restore, a migration that drops
		// options, a stale cache): a site with data keeps its sweeps owed, and the Upgrader stamps it.
		$fresh = 0 === $prev_db && ! \ZeroLingua\Setup\Setup::hasData( true );
		// The stamp follows the DDL: dbDelta swallows a failed CREATE, so the version is stamped only if
		// Upgrader::schemaLanded() confirms it; a failure is shown and retried by the Upgrader. Probed only
		// below the current stamp, the one state in which Upgrader::run() reads the failure row.
		$landed = $prev_db < Schema::DB_VERSION && Upgrader::schemaLanded();
		self::seedLanguages();
		self::ensureRole();
		update_option( Persisted::VERSION, ZERO_LINGUA_VERSION );

		// Fresh install: nothing to repair, so mark the Upgrader's repair sweeps done now
		// (Migration::TABLE's `true` rows) instead of walking an empty site later.
		if ( $fresh && $landed ) {
			update_option( Persisted::DB_VERSION, \ZeroLingua\Store\Schema::DB_VERSION );
			// Which sweeps a fresh install retires is Migration::TABLE's call.
			foreach ( Migration::freshInstallFlags() as $flag ) {
				update_option( $flag, 1 );
			}
			// …and no page cache holds a page a build of ours rendered: nothing for the
			// Upgrader's one purge after an update to do (Upgrader::OUTPUT_VERSION).
			update_option( Persisted::OUTPUT_VERSION, Upgrader::OUTPUT_VERSION, true );
			// The written-language detector's automatic mode starts OFF, with the notice's
			// one-time offer — the same as on a site that upgraded.
			\ZeroLingua\Detect\AutoMode::seed( 0 );
			// …and the engine sleeps until the owner answers the setup card (src/Setup, DECISIONS 13-11).
			\ZeroLingua\Setup\Setup::arm( $to_setup );
		}
		// Seed the prefixed-default switch (OFF) so the row exists AUTOLOADED:
		// defaultPrefixed() runs on every front-end request, and a missing row
		// costs one notoptions-miss query per request on exactly the sites that
		// never touch the toggle. add_option: an admin's chosen value survives.
		add_option( \ZeroLingua\Lang\Registry::PREFIXED_OPTION, 0, '', true );
		// Same for the x-default choice ('' = the default language): xDefault()
		// runs on every page that emits an hreflang cluster.
		add_option( \ZeroLingua\Lang\Registry::XDEFAULT_OPTION, '', '', true );
		// …and «has this site restricted any content to some languages?», which the
		// serving guard, the listings and the menus read on every request.
		add_option( Persisted::POST_ABSENT_ON, 0, '', true );
		add_option( Persisted::ID_ALIASES_ON, 0, '', true );
		add_option( Persisted::SERVING_GEN, '1', '', true );
		add_option( Persisted::ROUTES_GEN, 1, '', true );
		add_option( Persisted::TERM_ROUTES_GEN, 1, '', true );
		// …and «is a translation saved back as the original?» (Store\SavedBack), read by every wp-admin page.
		add_option( Persisted::SAVED_BACK_ON, 0, '', true );

		// Terms created while the plugin was off have no name stamp: the term-routes sweep is owed again (by tandas).
		if ( ! $fresh ) {
			update_option( 'zl_term_routes_v1', 0, true );
		}
		// If WPML is present, enter migration-pending mode and fire the seam.
		WpmlCompat::refreshState();
		// A candidate the automatic role swap left for cron outlives the deactivation that
		// cleared its event (or the cron run that used it up while the plugin was off). Asleep no
		// event of ours is armed: nothing listens, and the wake arms them (Setup::finish()).
		$asleep = \ZeroLingua\Setup\Setup::asleep();
		$asleep || \ZeroLingua\Detect\RoleSwap::rearm();
		// …and so do the loops' walk and its queue, which start over: nothing noted the writes made
		// meanwhile. Its rung is claimed with it so the Upgrader does not walk again (Migration::TABLE
		// keeps it for clones).
		\ZeroLingua\Admin\LoopShown::restart( ! $asleep );
		update_option( 'zl_shown_v1', 1 );

		if ( function_exists( 'ms_is_switched' ) && ms_is_switched() ) {
			delete_option( 'rewrite_rules' );
		} else {
			// The plugin's boot never ran in this request, so register our rewrite rule
			// before flushing — otherwise the flush stores a rules set without the
			// sitemap and /zero-lingua-sitemap.xml 404s until some unrelated flush.
			\ZeroLingua\Seo\Sitemap::rewrite();
			flush_rewrite_rules();
		}
		// …and that flush ran without the default-language bases this plugin
		// registers (Routing\DefaultBases), for the same reason. Forgetting what the
		// rules were last built with makes the first booted request rebuild them.
		update_option( Persisted::URL_BASES_RULES, '', true );
	}

	/**
	 * @param bool $network_wide WordPress passes true on network deactivation.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			foreach ( get_sites( array( 'number' => 0, 'fields' => 'ids', 'spam' => 0, 'archived' => 0, 'deleted' => 0, 'no_found_rows' => true ) ) as $site_id ) {
				switch_to_blog( (int) $site_id );
				try {
					self::deactivateSite();
				} finally {
					restore_current_blog();
				}
			}
			return;
		}
		self::deactivateSite();
	}

	/** Deactivate the CURRENT blog: clear our cron hooks and mark rewrite rules for regeneration. */
	public static function deactivateSite(): void {
		// Clear all our events (Persisted::EVENTS, the list uninstall reads too): a queued
		// event would outlive the plugin and fire unasked work on reactivation. Every runner
		// arms its event again from an administrator's page when it has work left
		// (Core\CronFallback::ARM).
		foreach ( array_keys( Persisted::EVENTS ) as $event ) {
			wp_clear_scheduled_hook( $event );
		}
		// Deleted for lazy regeneration, not flushed: in this request the types still carry
		// the bases Routing\DefaultBases gave them, so a flush would bake translated bases
		// into rules nobody redirects for. The next request rebuilds them without the plugin.
		delete_option( 'rewrite_rules' );
		update_option( Persisted::URL_BASES_RULES, '', true );
	}

	/** Ensure the translation-reviewer role exists on the current blog. */
	public static function ensureRole(): void {
		if ( ! get_role( \ZeroLingua\Security\Authz::ROLE ) ) {
			add_role( \ZeroLingua\Security\Authz::ROLE, 'Translation reviewer', array( 'read' => true, \ZeroLingua\Security\Authz::TRANSLATE => true ) );
		}
	}

	/** Seed the source language alone (DECISIONS 13-11: no example language); the setup card asks which one it is and what to translate into. */
	public static function seedLanguages(): void {
		$registry = new Registry();
		if ( ! empty( $registry->all() ) ) {
			return;
		}

		if ( function_exists( 'ms_is_switched' ) && ms_is_switched() ) {
			$raw_lang    = get_option( 'WPLANG' ) ?: ( function_exists( 'get_site_option' ) ? get_site_option( 'WPLANG' ) : '' );
			$site_locale = is_string( $raw_lang ) && '' !== $raw_lang ? $raw_lang : 'en_US';
		} else {
			$site_locale = get_locale();
		}
		$site_code   = substr( $site_locale, 0, 2 );
		// The content's language when the detector is sure and it is not WordPress' (L26709), the setup
		// card's proposal. forLocale(), not entry(), for WordPress' own: entry() would give a pt_BR site
		// pt_PT. See its docblock.
		$guess       = \ZeroLingua\Source\FirstSource::guess();
		$site_entry  = '' !== $guess && $guess !== ( Catalog::forLocale( $site_locale )['code'] ?? $site_code ) ? Catalog::entry( $guess ) : null;
		$site_entry ??= Catalog::forLocale( $site_locale ) ?? array(
			'code'         => $site_code,
			'locale'       => $site_locale,
			'native_name'  => $site_code,
			'english_name' => $site_code,
			'flag'         => '',
			'rtl'          => false,
		);

		$site_code             = (string) $site_entry['code'];
		$site_entry['prefix']  = $site_code;
		$site_entry['enabled'] = true;
		$site_entry['default'] = true;
		$site_entry['order']   = 0;

		$registry->save( array( $site_entry ) );
	}
}
