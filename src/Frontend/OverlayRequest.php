<?php
/**
 * The served page, asked for as the CONTENT OF AN OVERLAY: the builder's «open translation bar» iframes the
 * real page, identical but without WordPress' admin bar (a strip and a second chip inside a panel).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

final class OverlayRequest {

	/** The parameter the builder's overlay appends to the framed URL. */
	public const PARAM = 'zl_overlay';

	/** Front end only, and it does not gate on capability: `show_admin_bar` is already only asked for users who would have one. */
	public function register(): void {
		if ( is_admin() ) {
			return;
		}
		// Priority 20: after WordPress' own `_wp_admin_bar_init` decision and after
		// a theme's usual `__return_true`, so this is the last word for this request.
		add_filter( 'show_admin_bar', array( $this, 'hideAdminBar' ), 20 );
	}

	/**
	 * @param mixed $show
	 * @return mixed The stored answer, or false inside an overlay frame.
	 */
	public function hideAdminBar( $show ) {
		return self::isOverlay() ? false : $show;
	}

	/** Is THIS request the content of a builder overlay? */
	public static function isOverlay(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- reads a display flag, changes nothing; compared, never printed.
		$flag = $_GET[ self::PARAM ] ?? null;
		return is_string( $flag ) && '1' === $flag;
	}
}
