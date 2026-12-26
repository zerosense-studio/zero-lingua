<?php
/**
 * Uninstall cleanup for Zerø Lingua (only on a real delete): drops the tables and every
 * option, transient and meta the plugin created, per site, in BOTH namespaces (zl_* and
 * legacy zs_lxe_*). Opt out with `zl_keep_data_on_uninstall` or ZERO_LINGUA_KEEP_DATA_ON_UNINSTALL
 * (the legacy constant too). zl_ is too short to LIKE (core has zl_topic_children), so
 * names come from Core\Persisted and Core\Migration::TABLE; tests/drift-check.php pins it.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ( defined( 'ZERO_LINGUA_KEEP_DATA_ON_UNINSTALL' ) && ZERO_LINGUA_KEEP_DATA_ON_UNINSTALL )
	|| ( defined( 'ZS_LXE_KEEP_DATA_ON_UNINSTALL' ) && ZS_LXE_KEEP_DATA_ON_UNINSTALL ) ) {
	return;
}

/*
 * The three declaration files, loaded by path: the plugin is DOWN here, nothing autoloads.
 * Each is a value object that drags in nothing; keep it so, since a `use` in any of them
 * is a fatal on a path nobody runs twice. Persisted first: the others reference it.
 */
require_once __DIR__ . '/src/Core/Persisted.php';
require_once __DIR__ . '/src/Core/Migration.php';
require_once __DIR__ . '/src/AI/AiSettings.php';

$zl_any_purged         = false;
$zl_kept_any           = false;
$zl_kept_reviewer_uids = array();

/**
 * Remove all plugin data for the current site (blog), both namespaces.
 */
$zl_purge_site = static function () use ( &$zl_any_purged, &$zl_kept_any, &$zl_kept_reviewer_uids ): void {
	global $wpdb;

	// Per-site keep switch (Settings -> license & privacy); collect its reviewer user IDs before returning.
	if ( get_option( \ZeroLingua\Core\Persisted::KEEP_DATA_ON_UNINSTALL ) ) {
		foreach ( (array) get_option( \ZeroLingua\Core\Persisted::REVIEWER_INVITES, array() ) as $zl_invite ) {
			$zl_inv_uid = is_array( $zl_invite ) ? (int) ( $zl_invite['user_id'] ?? 0 ) : 0;
			if ( $zl_inv_uid > 0 ) {
				$zl_kept_reviewer_uids[ $zl_inv_uid ] = true;
			}
		}
		$zl_kept_any = true;
		return;
	}
	$zl_any_purged = true;

	if ( function_exists( 'get_users' ) && class_exists( 'WP_User' ) ) {
		foreach ( (array) get_users( array( 'role' => 'zero_lingua_reviewer', 'fields' => 'ID' ) ) as $zl_rev_uid ) {
			( new \WP_User( (int) $zl_rev_uid ) )->remove_role( 'zero_lingua_reviewer' );
		}
	}
	remove_role( 'zero_lingua_reviewer' ); // Security\Authz::ROLE

	// Scheduled events. Deactivation clears these too, but a plugin can be deleted
	// without ever being deactivated — and a queued event whose hook no longer
	// exists lingers in the cron array forever. DERIVED, like everything else here.
	foreach ( array_keys( \ZeroLingua\Core\Persisted::EVENTS ) as $zl_event ) {
		wp_clear_scheduled_hook( $zl_event );
	}
	wp_clear_scheduled_hook( 'zs_lxe_rebuild_routes' ); // legacy, frozen: there was only ever one.

	// Current tables — EXPLICIT list (zl_ is too short a prefix to discover by
	// LIKE without risking someone else's zl_-named tables). Schema:: is
	// unavailable here — WordPress does not load the plugin during uninstall.
	foreach ( array( 'zl_strings', 'zl_translations', 'zl_routes', 'zl_string_post', 'zl_term_routes', 'zl_routes_old', 'zl_term_claims', 'zl_paragraph_runs', 'zl_id_aliases', 'zl_write_log', 'zl_post_absent', 'zl_lang_verdicts', 'zl_term_routes_old', 'zl_history', 'zl_search_index' ) as $zl_table_base ) {
		$wpdb->query( 'DROP TABLE IF EXISTS `' . str_replace( '`', '', $wpdb->prefix . $zl_table_base ) . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	// Legacy tables — DISCOVERED by LIKE, as the pre-0.4.0 uninstaller did: the
	// zs_lxe_ namespace is ours alone, and discovery is inherently complete for
	// whatever a never-migrated install still carries.
	$zl_legacy_like   = $wpdb->esc_like( $wpdb->prefix . 'zs_lxe_' ) . '%';
	$zl_legacy_tables = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $zl_legacy_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	foreach ( $zl_legacy_tables as $zl_legacy_table ) {
		// Defence in depth: only ever drop something that really carries our prefix,
		// so a surprising SHOW TABLES result can never turn into someone else's data.
		if ( 0 !== strpos( (string) $zl_legacy_table, $wpdb->prefix . 'zs_lxe_' ) ) {
			continue;
		}
		$wpdb->query( 'DROP TABLE IF EXISTS `' . str_replace( '`', '', (string) $zl_legacy_table ) . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	// Nothing in this purge is typed here: names come from Core\Persisted and the rungs from
	// Core\Migration::TABLE, so a row joins the purge by being declared. Persisted::KEEP (rows
	// we deliberately keep) is empty and absent from OPTIONS by construction; drift-check
	// pins the emptiness so the first entry is argued for.
	$zl_options = array_values(
		array_unique(
			array_merge(
				array_keys( \ZeroLingua\Core\Persisted::OPTIONS ),
				array_keys( \ZeroLingua\Core\Migration::TABLE )
			)
		)
	);
	foreach ( $zl_options as $zl_option ) {
		delete_option( $zl_option );
	}

	// Option-name STEMS swept by an anchored LIKE, because their tail is unbounded
	// (the rate-limit counters carry a bucket, a user id and a time slot). Only a stem
	// that can match nothing but our own rows may be declared there — `zl_` itself
	// never can, which drift-check enforces by pinning every prefix a LIKE in this
	// file is anchored to.
	foreach ( array_keys( \ZeroLingua\Core\Persisted::OPTION_STEMS ) as $zl_stem ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $zl_stem ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	// Transients, deleted as the option PAIR WordPress stores them as: delete_transient()
	// is not safe to call with the plugin unloaded and an external object cache in play.
	foreach ( array_keys( \ZeroLingua\Core\Persisted::TRANSIENTS ) as $zl_transient ) {
		delete_option( '_transient_' . $zl_transient );
		delete_option( '_transient_timeout_' . $zl_transient );
	}

	// The AI model-list caches (AI\ModelCatalog) are per provider, so their names are BUILT
	// (Persisted::TRANSIENT_STEMS × AiSettings::PROVIDERS), never wildcarded: `zl_` is too
	// short to LIKE. Only AiSettings' constant is read; nothing constructs it.
	foreach ( array_keys( \ZeroLingua\Core\Persisted::TRANSIENT_STEMS ) as $zl_stem ) {
		foreach ( \ZeroLingua\AI\AiSettings::PROVIDERS as $zl_provider ) {
			delete_option( '_transient_' . $zl_stem . $zl_provider );
			delete_option( '_transient_timeout_' . $zl_stem . $zl_provider );
		}
	}

	// Transient stems whose tail is a NUMBER nothing here can enumerate (the paged
	// sitemap's files, 2026-09-28): both option rows of each go by an anchored LIKE.
	// The row prefix is joined BEFORE esc_like, never inside it, so every stem handed
	// to a LIKE is the declared one — drift-check reads the same declaration.
	foreach ( array_keys( \ZeroLingua\Core\Persisted::TRANSIENT_LIKE_STEMS ) as $zl_stem ) {
		foreach ( array( '_transient_' . $zl_stem, '_transient_timeout_' . $zl_stem ) as $zl_like ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $zl_like ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	// Legacy options + transients + rate-limit slots — by LIKE, as before.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'zs_lxe_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_zs_lxe_' ) . '%', $wpdb->esc_like( '_transient_timeout_zs_lxe_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	// Our post/user/term meta: field hashes, SEO overrides, slug overrides and name-hash
	// stamps, content and written languages, dismissed notices, seam offers, shown/printed
	// sets and per-language field values, in both namespaces.
	foreach ( array( '_zl_field_hashes', '_zl_field_print', '_zl_seo_title', '_zl_seo_desc', '_zl_slug_overrides', '_zl_language', '_zl_langs', '_zl_lang_redirects', '_zl_written_in', '_zl_lang_dismissed', '_zl_seam_offered', '_zl_shown', '_zl_shown_by', '_zl_printed', '_zl_by_lang', '_zs_lxe_field_hashes', '_zs_lxe_seo_title', '_zs_lxe_seo_desc', '_zs_lxe_slug_overrides' ) as $zl_meta_key ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", $zl_meta_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	// An order's meta is not always postmeta: under HPOS `_zl_language` lives in
	// `wc_orders_meta`. Guarded by the table's existence (Woo may be gone too), probed with
	// SHOW TABLES and an exact comparison, NEVER a LIKE: that name is WooCommerce's, not ours.
	$zl_orders_meta = $wpdb->prefix . 'wc_orders_meta';
	if ( in_array( $zl_orders_meta, array_map( 'strval', (array) $wpdb->get_col( 'SHOW TABLES' ) ), true ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $wpdb->prepare( 'DELETE FROM `' . str_replace( '`', '', $zl_orders_meta ) . '` WHERE meta_key = %s', '_zl_language' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}
	if ( ! empty( $wpdb->termmeta ) ) {
		// `_zl_desc_hash` and `_zl_term_string` join the term list as of the container
		// model: a term now stamps its description hash and one row PER custom-field
		// hash it contributes, so the residue of leaving them behind is measured in
		// rows per term rather than one row per term.
		foreach ( array( '_zl_field_hashes', '_zl_name_hash', '_zl_desc_hash', '_zl_term_string', '_zl_slug_overrides', '_zl_langs', '_zl_lang_redirects', '_zl_written_in', '_zl_lang_dismissed', '_zs_lxe_field_hashes', '_zs_lxe_name_hash', '_zs_lxe_slug_overrides' ) as $zl_meta_key ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->termmeta} WHERE meta_key = %s", $zl_meta_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	if ( is_multisite() && defined( 'WP_LANG_DIR' ) ) {
		$zl_blog_pack_dir = rtrim( (string) WP_LANG_DIR, '/' ) . '/zero-lingua/' . get_current_blog_id();
		if ( is_dir( $zl_blog_pack_dir ) ) {
			foreach ( array( '/*.l10n.php', '/serving-*.php', '/*.tmp', '/catalog-*.json' ) as $zl_pattern ) {
				foreach ( (array) glob( $zl_blog_pack_dir . $zl_pattern ) as $zl_file ) {
					wp_delete_file( (string) $zl_file );
				}
			}
			@rmdir( $zl_blog_pack_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
	}
};

if ( is_multisite() ) {
	if ( get_site_option( \ZeroLingua\Core\Persisted::NETWORK_KEEP_DATA ) ) {
		return;
	}
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.set_time_limit
	}
	$zl_site_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
	foreach ( $zl_site_ids as $zl_site_id ) {
		switch_to_blog( (int) $zl_site_id );
		$zl_purge_site();
		restore_current_blog();
	}
	if ( ! $zl_kept_any ) {
		foreach ( array( \ZeroLingua\Core\Persisted::NETWORK_LICENSE, \ZeroLingua\Core\Persisted::NETWORK_AI, \ZeroLingua\Core\Persisted::NETWORK_GLOSSARY, \ZeroLingua\Core\Persisted::NETWORK_KEEP_DATA ) as $zl_net_option ) {
			delete_site_option( $zl_net_option );
		}
		delete_site_transient( \ZeroLingua\Core\Persisted::UPDATE_INFO );
	}
} else {
	$zl_purge_site();
	if ( $zl_any_purged ) {
		delete_site_transient( \ZeroLingua\Core\Persisted::UPDATE_INFO );
		delete_option( '_site_transient_' . \ZeroLingua\Core\Persisted::UPDATE_INFO );
		delete_option( '_site_transient_timeout_' . \ZeroLingua\Core\Persisted::UPDATE_INFO );
		delete_option( '_transient_' . \ZeroLingua\Core\Persisted::UPDATE_INFO );
		delete_option( '_transient_timeout_' . \ZeroLingua\Core\Persisted::UPDATE_INFO );
	}
}

// Network-shared usermeta and provisioned magic-reviewer accounts are deleted once outside the per-blog loop.
if ( $zl_any_purged ) {
	global $wpdb;
	$zl_blog_prefixes = array( $wpdb->prefix );
	if ( is_multisite() && isset( $zl_site_ids ) && is_array( $zl_site_ids ) ) {
		$zl_blog_prefixes = array();
		foreach ( $zl_site_ids as $zl_sid ) {
			$zl_blog_prefixes[] = $wpdb->get_blog_prefix( (int) $zl_sid );
		}
	}
	$zl_magic_uids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = %s", 'zl_magic_reviewer', '1' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	foreach ( array_unique( array_filter( $zl_magic_uids ) ) as $zl_uid ) {
		if ( isset( $zl_kept_reviewer_uids[ $zl_uid ] ) || ( is_multisite() && function_exists( 'is_super_admin' ) && is_super_admin( $zl_uid ) ) ) {
			continue;
		}
		// Never delete a reused account that still has any role/cap on any site or owns posts/attachments/links.
		$zl_keep_user = false;
		$zl_cap_rows  = (array) $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s", $zl_uid, '%capabilities' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $zl_cap_rows as $zl_cap_raw ) {
			$zl_caps = maybe_unserialize( $zl_cap_raw );
			if ( is_array( $zl_caps ) && array() !== array_filter( $zl_caps ) ) {
				$zl_keep_user = true;
				break;
			}
		}
		if ( ! $zl_keep_user ) {
			foreach ( $zl_blog_prefixes as $zl_pfx ) {
				$zl_posts_t = str_replace( '`', '', $zl_pfx . 'posts' );
				$zl_links_t = str_replace( '`', '', $zl_pfx . 'links' );
				if ( null !== $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM `{$zl_posts_t}` WHERE post_author = %d LIMIT 1", $zl_uid ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$zl_keep_user = true;
					break;
				}
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $zl_links_t ) ) ) === $zl_links_t
					&& null !== $wpdb->get_var( $wpdb->prepare( "SELECT link_id FROM `{$zl_links_t}` WHERE link_owner = %d LIMIT 1", $zl_uid ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$zl_keep_user = true;
					break;
				}
			}
		}
		if ( $zl_keep_user ) {
			continue;
		}
		delete_user_meta( $zl_uid, 'session_tokens' );
		if ( is_multisite() ) {
			if ( ! function_exists( 'wpmu_delete_user' ) && defined( 'ABSPATH' ) && is_file( ABSPATH . 'wp-admin/includes/ms.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/ms.php';
			}
			if ( function_exists( 'wpmu_delete_user' ) ) {
				wpmu_delete_user( $zl_uid );
			}
		} else {
			if ( ! function_exists( 'wp_delete_user' ) && defined( 'ABSPATH' ) && is_file( ABSPATH . 'wp-admin/includes/user.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			if ( function_exists( 'wp_delete_user' ) ) {
				wp_delete_user( $zl_uid );
			}
		}
	}
	if ( ! $zl_kept_any ) {
		foreach ( array( '_zl_field_hashes', '_zs_lxe_field_hashes', 'zl_magic_reviewer' ) as $zl_meta_key ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key = %s", $zl_meta_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
} else {
	return;
}

// Root compiled-pack directory is wiped only when no site kept its data.
if ( ! $zl_kept_any && defined( 'WP_LANG_DIR' ) ) {
	$zl_pack_dir = rtrim( (string) WP_LANG_DIR, '/' ) . '/zero-lingua';
	if ( is_dir( $zl_pack_dir ) ) {
		foreach ( array( '/*.l10n.php', '/serving-*.php', '/*.tmp', '/catalog-*.json', '/*/*.l10n.php', '/*/serving-*.php', '/*/*.tmp', '/*/catalog-*.json' ) as $zl_pattern ) {
			foreach ( (array) glob( $zl_pack_dir . $zl_pattern ) as $zl_file ) {
				wp_delete_file( (string) $zl_file );
			}
		}
		foreach ( (array) glob( $zl_pack_dir . '/*', GLOB_ONLYDIR ) as $zl_site_dir ) {
			@rmdir( (string) $zl_site_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- left in place when something else is inside.
		}
		@rmdir( $zl_pack_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- idem.
	}
}
