<?php
/**
 * WordPress' own language after the setup card (L26709), off the request that answered it (L26768): its pack,
 * then WPLANG — unless the owner chose another meanwhile.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Setup;

use ZeroLingua\Admin\Notice;
use ZeroLingua\Core\CronFallback;
use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Catalog;
use ZeroLingua\Lang\LanguagePacks;

final class Packs {

	/** The first try and three more. */
	public const TRIES = 4;

	/** @param list<string> $targets */
	public static function owe( string $wplang, int $user, array $targets ): void {
		update_option( Persisted::SETUP_PACKS, array( 'locale' => $wplang, 'was' => self::wpLang(), 'user' => $user, 'tries' => 0, 'targets' => $targets ), false );
		wp_schedule_single_event( time(), Persisted::SETUP_PACKS );
	}

	/** WP-cron (or the fallback): one try, under a lock; a second run at once does nothing. */
	public static function run(): void {
		Lock::run(
			'zl_setup_packs_',
			static function (): void {
				$row = get_option( Persisted::SETUP_PACKS );
				if ( ! is_array( $row ) || $row['tries'] >= self::TRIES ) {
					return;
				}
				// Before its wait (two admin pages at once, an early spawn): no try, no download, the continuation kept.
				$due = (int) ( $row['at'] ?? 0 ) + ( $row['tries'] > 0 ? MINUTE_IN_SECONDS * 4 ** ( $row['tries'] - 1 ) : 0 );
				if ( time() < $due ) {
					wp_next_scheduled( Persisted::SETUP_PACKS ) || wp_schedule_single_event( $due, Persisted::SETUP_PACKS );
					return;
				}
				foreach ( $row['targets'] as $locale ) {
					LanguagePacks::install( $locale, $row['user'] );
				}
				$row['targets'] = array();
				$moved          = self::wpLang() !== $row['was']; // the owner chose: theirs stands
				if ( '' !== $row['locale'] && ! $moved && LanguagePacks::install( $row['locale'], $row['user'] ) ) {
					update_option( 'WPLANG', 'en_US' === $row['locale'] ? '' : $row['locale'] );
					$row['locale'] = '';
				}
				if ( '' === $row['locale'] || $moved ) {
					self::close();
					return;
				}
				$row['tries'] = LanguagePacks::allowed( $row['user'] ) && wp_can_install_language_pack() ? $row['tries'] + 1 : self::TRIES;
				$row['at']    = time();
				update_option( Persisted::SETUP_PACKS, $row, false );
				wp_clear_scheduled_hook( Persisted::SETUP_PACKS ); // one continuation at a time, or none once spent
				if ( $row['tries'] < self::TRIES ) {
					wp_schedule_single_event( time() + MINUTE_IN_SECONDS * 4 ** ( $row['tries'] - 1 ), Persisted::SETUP_PACKS );
				}
			}
		);
	}

	/** admin_init, while the row is there: CronFallback's rule. */
	public static function fallback(): void {
		self::take( CronFallback::admin( Persisted::SETUP_PACKS ) );
	}

	/**
	 * The try after the page is sent (L26768) — only where the response can be closed first. Without
	 * fastcgi/litespeed_finish_request nobody waits for a download: a silent cron is said at once instead.
	 */
	public static function take( string $do ): void {
		$row = get_option( Persisted::SETUP_PACKS );
		if ( ! is_array( $row ) || $row['tries'] >= self::TRIES || ( CronFallback::RUN !== $do && CronFallback::ARM !== $do ) ) {
			return;
		}
		$close = array_values( array_filter( array( 'fastcgi_finish_request', 'litespeed_finish_request' ), 'function_exists' ) )[0] ?? '';
		if ( '' === $close ) {
			CronFallback::RUN === $do ? update_option( Persisted::SETUP_PACKS, array( 'tries' => self::TRIES ) + $row, false ) : wp_schedule_single_event( time(), Persisted::SETUP_PACKS );
			return;
		}
		wp_clear_scheduled_hook( Persisted::SETUP_PACKS );
		add_action(
			'shutdown',
			static function () use ( $close ): void {
				$close(); // the page is the person's; the download is not
				self::run();
			}
		);
	}

	/** wp-admin, once the tries are spent: to whoever may install languages, until dismissed or the pack is there. */
	public static function notice(): void {
		$row = get_option( Persisted::SETUP_PACKS );
		// Whoever can do something: install it, or — where WordPress forbids downloads and so takes that right from
		// everybody — put it on the server (not a subsite's administrator).
		$can = LanguagePacks::allowed();
		if ( ! is_array( $row ) || $row['tries'] < self::TRIES || ! ( $can || current_user_can( is_multisite() ? 'manage_network' : 'manage_options' ) ) ) {
			return;
		}
		if ( LanguagePacks::installed( $row['locale'] ) || Notice::dismissed( 'setup_pack', $row['locale'] ) || self::wpLang() !== $row['was'] ) {
			self::close();
			return;
		}
		$cur  = self::wpLang();
		$now  = (string) ( Catalog::forLocale( '' !== $cur ? $cur : 'en_US' )['native_name'] ?? 'English' );
		$name = (string) ( Catalog::forLocale( $row['locale'] )['native_name'] ?? $row['locale'] );
		/* translators: %1$s: the language WordPress is in now, such as English; %2$s: the one chosen, such as Français */
		$said = sprintf( __( 'WordPress is still in %1$s: the %2$s language pack could not be installed here. Choose %2$s in Settings → General, or install it by hand.', 'zero-lingua' ), $now, $name );
		if ( ! wp_is_file_mod_allowed( 'download_language_pack' ) ) { // the pack is not even in Settings → General's list
			/* translators: %1$s: the language WordPress is in now, such as English; %2$s: the one chosen, such as Français */
			$said = sprintf( __( 'WordPress is still in %1$s: this site does not allow installing language packs, so %2$s cannot be added here. Ask whoever manages the server.', 'zero-lingua' ), $now, $name );
		}
		$go   = $can ? Notice::button( admin_url( 'options-general.php' ), __( 'Settings → General', 'zero-lingua' ) ) : '';
		echo Notice::html( 'notice-warning', esc_html( $said ), $go, Notice::dismissUrl( 'setup_pack', $row['locale'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped here and in html()
	}

	private static function wpLang(): string {
		$lang = get_option( 'WPLANG', '' );
		return is_scalar( $lang ) ? (string) $lang : '';
	}

	private static function close(): void {
		delete_option( Persisted::SETUP_PACKS );
		wp_clear_scheduled_hook( Persisted::SETUP_PACKS );
	}
}
