<?php
/**
 * Which post titles are administration labels rather than content (L9937): a type nobody can
 * view (is_post_type_viewable()) has no page for its title, except KEEP; plus Bricks' viewable
 * template type. And which bodies are configuration (L18162): registered, not viewable, no editor.
 * The body rule is a subset of the title rule. Asked in Collector and Status, which must agree.
 * An unregistered type: its title is a label, but its body is kept (its plugin may be off for a while).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Core\Hooks;

final class AdminLabels {

	/**
	 * Non-viewable types whose title is content: an Etch template's title (listed by the
	 * `wp_template` pill) and a menu item's label (owned through the item post).
	 */
	public const KEEP = array( 'wp_template', 'wp_template_part', 'nav_menu_item' );

	/** Is this post's title an administration label — something to leave out of the memory — rather than content? */
	public static function titleIsAdminLabel( object $post ): bool {
		return BricksDocuments::titleIsAdminLabel( $post )
			|| self::isAdminLabelType( (string) ( $post->post_type ?? '' ) );
	}

	/** The rule by post TYPE, for callers that have no post in hand (the upgrade sweep walks the posts table by type). */
	public static function isAdminLabelType( string $type ): bool {
		if ( '' === $type ) {
			return false;
		}
		if ( in_array( $type, array( BricksDocuments::TEMPLATE_POST_TYPE, 'elementor_library', 'e-floating-buttons' ), true ) ) {
			return true;
		}
		$admin = ! in_array( $type, self::KEEP, true ) && ! self::viewable( $type );
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Whether a post type's titles are administration labels (never
			 * collected, never owned, never counted) rather than content.
			 *
			 * @since 0.8.0
			 * @param bool   $admin Default: the type is not viewable (and not an Etch
			 *                      template type), or it is Bricks' template type.
			 * @param string $type  The post type.
			 */
			$admin = (bool) Hooks::filter( 'zero_lingua/title_is_admin_label', $admin, $type );
		}
		return $admin;
	}

	/**
	 * Is this post's BODY a configuration record — left out of the memory — rather
	 * than content? The body rule of the header; typed `object` for the reason
	 * titleIsAdminLabel() is.
	 */
	public static function bodyIsConfiguration( object $post ): bool {
		return self::isConfigurationType( (string) ( $post->post_type ?? '' ) );
	}

	/** The body rule by post TYPE. Off-WP (no registry to ask) nothing is configuration. */
	public static function isConfigurationType( string $type ): bool {
		if ( ! self::isAdminLabelType( $type ) || ! function_exists( 'post_type_exists' ) || ! function_exists( 'post_type_supports' ) ) {
			return false;
		}
		return post_type_exists( $type ) && ! self::viewable( $type ) && ! post_type_supports( $type, 'editor' );
	}

	/**
	 * Off-WP (the pure unit suite) there is no registry to ask, so every type
	 * reads as viewable and only the explicit answers stand — deterministic.
	 */
	private static function viewable( string $type ): bool {
		if ( ! function_exists( 'is_post_type_viewable' ) ) {
			return true;
		}
		return (bool) is_post_type_viewable( $type );
	}
}
