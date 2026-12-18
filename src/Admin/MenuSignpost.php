<?php
/**
 * The one-line signpost on Appearance → Menus, like the signs on every screen whose container the panel edits:
 * our mark, that labels are translated elsewhere, and the door to the menu on screen.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;

final class MenuSignpost {

	public function __construct( private readonly Registry $registry ) {}

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	public function render(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'nav-menus' !== $screen->id ) {
			return;
		}
		$targets = array_filter( $this->registry->enabled(), static fn( $l ) => empty( $l['default'] ) );
		if ( ! current_user_can( 'edit_posts' ) || empty( $targets ) || Notice::dismissed( 'menu', '1' ) ) {
			return;
		}
		// The menu on screen: the one asked for, else the one WordPress remembers
		// as recently edited (its own rule for the screen's default), else none —
		// the door then opens on the Menus scope rather than on a menu.
		$recent  = get_user_option( 'nav_menu_recently_edited' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, picks a link target.
		$menu_id = isset( $_GET['menu'] ) ? absint( $_GET['menu'] ) : ( is_numeric( $recent ) ? (int) $recent : 0 );
		$menu    = $menu_id ? wp_get_nav_menu_object( $menu_id ) : false;
		$door    = HomeUrl::root() . '?zero-lingua' . ( $menu ? '&zl_item=menu%3A' . (int) $menu->term_id : '' );
		$html = Notice::html(
			'notice-info zl-menu-signpost',
			esc_html__( 'Menu labels aren\'t translated on this screen.', 'zero-lingua' ),
			Notice::button( $door, $menu ? __( 'Translate this menu ↗', 'zero-lingua' ) : __( 'Translate menus ↗', 'zero-lingua' ), true ),
			Notice::dismissUrl( 'menu', '1' )
		);
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html() and button().
	}
}
