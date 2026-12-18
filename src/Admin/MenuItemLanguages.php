<?php
/**
 * «Languages» on a menu item (Appearance → Menus). Menus stay one per location (Model B); an excluded item is
 * dropped with its children by Frontend\ContentPresence, and an item with no set follows what it points at.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\PostAbsent;

final class MenuItemLanguages {

	/** The form field, one slice per item id. */
	public const FIELD = 'zl_menu_langs';

	public function __construct(
		private readonly Registry $registry,
		private readonly ContentLanguages $languages
	) {}

	public function register(): void {
		add_action( 'wp_nav_menu_item_custom_fields', array( $this, 'render' ), 10, 2 );
		add_action( 'wp_update_nav_menu_item', array( $this, 'save' ), 10, 2 );
	}

	/**
	 * @param mixed $item_id
	 * @param mixed $item
	 */
	public function render( $item_id, $item = null ): void {
		$enabled = $this->registry->enabled();
		if ( count( $enabled ) < 2 ) {
			return;
		}
		$item_id = is_numeric( $item_id ) ? (int) $item_id : 0;
		$field   = LanguagesField::markup(
			self::FIELD . '[' . $item_id . ']',
			$enabled,
			$this->registry->default(),
			$this->languages->setOf( PostAbsent::POST, $item_id ),
			null,
			__( 'An item left out of a language disappears from that language\'s menu, with every item nested under it. With every language, it follows the page or category it links to.', 'zero-lingua' )
		);
		echo '<div class="field-zl-langs description description-wide"><span class="description">' . esc_html__( 'Languages', 'zero-lingua' ) . '</span>';
		echo $field; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- LanguagesField::markup() escapes every value it prints.
		echo '</div>';
	}

	/**
	 * @param mixed $menu_id
	 * @param mixed $item_id
	 */
	public function save( $menu_id, $item_id = 0 ): void {
		$item_id = is_numeric( $item_id ) ? (int) $item_id : 0;
		if ( $item_id <= 0 || ! isset( $_POST[ self::FIELD ][ $item_id ], $_POST['update-nav-menu-nonce'] ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_theme_options' ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['update-nav-menu-nonce'] ) ), 'update-nav_menu' ) ) {
			return;
		}
		$field = LanguagesField::submitted( wp_unslash( $_POST[ self::FIELD ][ $item_id ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value is reduced to a language code by LanguagesField::submitted().
		if ( null !== $field && $field['set_changed'] ) {
			$this->languages->save( PostAbsent::POST, $item_id, $field['set'] );
		}
	}
}
