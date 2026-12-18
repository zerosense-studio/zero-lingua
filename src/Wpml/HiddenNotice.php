<?php
/**
 * THE LANGUAGES AN IMPORT BEFORE 0.13 LEFT HIDDEN (L26808): served by WPML, never live here (no `live` key;
 * one taken offline has it).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Admin\Notice;
use ZeroLingua\Admin\Settings;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Registry;

final class HiddenNotice {

	public const SHOW = 'zero_lingua_wpml_show_hidden';

	/** The button: Settings::setLanguageLive(), the switch's own owner of routes and caches. */
	public static function register( Settings $settings ): void {
		add_action(
			'admin_post_' . self::SHOW,
			static function () use ( $settings ): void {
				self::show( static fn( string $code ): array => $settings->setLanguageLive( $code, true ) );
				wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
				exit;
			}
		);
	}

	/** @param callable(string):mixed $go_live */
	public static function show( callable $go_live ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot do that.', 'zero-lingua' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::SHOW );
		foreach ( array_keys( self::hidden( new Registry() ) ) as $code ) {
			$go_live( (string) $code );
		}
	}

	/** @return array<string,string> code => its name */
	public static function hidden( Registry $registry ): array {
		$last = get_option( Persisted::WPML_IMPORT );
		if ( ! is_array( $last ) ) {
			return array();
		}
		if ( ! isset( $last['served_hidden'] ) ) {
			$source                = Source::forRun( (string) ( $last['run'] ?? '' ) );
			$last['served_hidden'] = $source->present() ? Import::languageRows( $registry->all(), $source->languages() )['live'] : array();
			update_option( Persisted::WPML_IMPORT, $last, false );
		}
		$out = array();
		foreach ( (array) $last['served_hidden'] as $code ) {
			$lang = $registry->get( (string) $code );
			if ( null !== $lang && ! empty( $lang['enabled'] ) && ! array_key_exists( 'live', $lang ) ) {
				$out[ (string) $code ] = (string) ( $lang['native_name'] ?? $code );
			}
		}
		return $out;
	}

	/** The notice, '' when there is nothing to say, it was dismissed for these languages, or the reader cannot act. */
	public static function html( Registry $registry ): string {
		$names = self::hidden( $registry );
		$said  = implode( ',', array_keys( $names ) );
		if ( array() === $names || Notice::dismissed( 'wpml_hidden', $said ) || ! current_user_can( 'manage_options' ) ) {
			return '';
		}
		$n = count( $names );
		/* translators: %s: the languages' names («Español», «Español and Deutsch»). */
		$sentence = esc_html( sprintf( _n( 'WPML showed %s to your visitors; it is not live here.', 'WPML showed %s to your visitors; they are not live here.', $n, 'zero-lingua' ), wp_sprintf_l( '%l', array_values( $names ) ) ) );
		$button   = Notice::button( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::SHOW ), self::SHOW ), __( 'Go live', 'zero-lingua' ) );
		return Notice::html( 'notice-warning', $sentence, $button, Notice::dismissUrl( 'wpml_hidden', $said ) );
	}
}
