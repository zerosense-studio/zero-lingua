<?php
/**
 * WordPress' own translations (core, themes, plugins) for the languages a site speaks: the pack is fetched
 * when a language is added, as WPML does.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Lang;

use ZeroLingua\Core\Persisted;

final class LanguagePacks {

	/** Whether WordPress has translations for $locale on disk. en_US needs none — it is what WordPress is written in. */
	public static function installed( string $locale ): bool {
		$locale = trim( $locale );
		if ( '' === $locale || 'en_US' === $locale ) {
			return true;
		}
		return function_exists( 'get_available_languages' ) && in_array( $locale, get_available_languages(), true );
	}

	/**
	 * Fetch WordPress' pack for $locale when allowed (file mods permitted, filesystem
	 * reachable, `install_languages` or WP-CLI); true when the pack is on disk afterwards.
	 */
	public static function install( string $locale, ?int $user = null ): bool {
		if ( self::installed( $locale ) ) {
			return true;
		}
		if ( ! self::allowed( $user ) ) {
			return false;
		}
		// All three every time: something earlier in the request (availableCoreTranslations())
		// may have loaded translation-install.php alone, and the download needs file.php too.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/translation-install.php';
		if ( ! function_exists( 'wp_download_language_pack' ) || ! wp_can_install_language_pack() ) {
			return false;
		}
		$result = wp_download_language_pack( $locale );
		if ( false !== $result && ! wp_next_scheduled( Persisted::EXTENSION_PACKS ) ) {
			wp_schedule_single_event( time(), Persisted::EXTENSION_PACKS );
		}
		// The available-languages list is a per-request static in core; asking again
		// through it would still say «no». Judge by what was answered.
		return false !== $result;
	}

	/**
	 * WP-cron: the plugins' and themes' own packs for a language just added, which core would fetch hours later. By
	 * core's own updater, so a site under version control or that filters automatic translation updates keeps its rule.
	 */
	public static function extensions(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/translation-install.php';
		if ( ! wp_can_install_language_pack() ) {
			return;
		}
		// Asked less than two hours ago core does not ask again, and that answer did not know this language.
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		wp_update_plugins();
		wp_update_themes();
		\Language_Pack_Upgrader::async_upgrade( new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() ) );
	}

	/** $user: whose right counts where nobody is signed in (WP-cron, Setup\Packs); null for the current user. */
	public static function allowed( ?int $user = null ): bool {
		if ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'download_language_pack' ) ) {
			return false;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		return null === $user ? function_exists( 'current_user_can' ) && current_user_can( 'install_languages' ) : user_can( $user, 'install_languages' );
	}
}
