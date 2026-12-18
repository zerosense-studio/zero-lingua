<?php
/**
 * Live preview mode for the Settings → Language switcher tab (`?zl_sw_preview=1`). Loaded only
 * for `manage_options` users on preview requests (0 files and 0 bytes on ordinary visits).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Flag;
use ZeroLingua\Lang\Registry;

final class SwitcherPreview {

	public const PARAM = 'zl_sw_preview';

	private static bool $active = false;

	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context
	) {}

	public static function active(): bool {
		return self::$active;
	}

	public function register(): void {
		if ( is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		self::$active = true;
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- standard WordPress cache bypass constant.
		}
		show_admin_bar( false );
		add_filter( 'show_admin_bar', '__return_false', 999 );
		add_action( 'send_headers', array( $this, 'sendHeaders' ), 1 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 99 );
		add_action( 'wp_footer', array( $this, 'printData' ), 5 );
	}

	public function sendHeaders(): void {
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
		nocache_headers();
	}

	public function enqueue(): void {
		wp_dequeue_script( 'zl-browser-bar' );
		wp_dequeue_script( 'zl-panel' );
		Switcher::enqueueStyles( ...Switcher::STYLES );
		$file = 'assets/switcher-preview.js';
		$ver  = (string) ( @filemtime( ZERO_LINGUA_DIR . $file ) ?: ZERO_LINGUA_VERSION ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		wp_enqueue_script( 'zl-switcher-preview', ZERO_LINGUA_URL . $file, array(), $ver, true );
	}

	public function printData(): void {
		$langs = array();
		foreach ( $this->registry->enabled() as $lang ) {
			$code    = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			$name    = is_scalar( $lang['native_name'] ?? null ) ? (string) $lang['native_name'] : $code;
			$locale  = is_scalar( $lang['locale'] ?? null ) ? (string) $lang['locale'] : '';
			$flag    = is_scalar( $lang['flag'] ?? null ) ? (string) $lang['flag'] : '';
			$langs[] = array(
				'code'    => $code,
				'name'    => $name,
				'flag'    => Flag::url( $code, $locale, $flag ),
				'live'    => $this->registry->isLive( $code ),
				'default' => ! empty( $lang['default'] ),
			);
		}
		$payload = array(
			'langs'   => $langs,
			'current' => $this->context->code(),
			'config'  => SiteOptions::switcher(),
		);
		$json    = wp_json_encode( $payload, JSON_HEX_TAG | JSON_HEX_AMP );
		if ( is_string( $json ) ) {
			echo '<script type="application/json" id="zl-sw-preview-data">' . $json . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON_HEX_TAG/AMP encoded JSON.
		}
	}
}
