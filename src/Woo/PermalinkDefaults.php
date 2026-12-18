<?php
/**
 * With `woocommerce_permalinks` empty, WooCommerce writes its default bases in the locale of the first
 * request, so a first visit to /es/ would set the site's bases for good.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Woo;

use ZeroLingua\Lang\Context;

final class PermalinkDefaults {

	/** WooCommerce's row. */
	private const OPTION = 'woocommerce_permalinks';

	/** The bases WooCommerce fills from gettext (context `slug`) when the row lacks them: key => source slug. */
	private const BASES = array(
		'product_base'  => 'product',
		'category_base' => 'product-category',
		'tag_base'      => 'product-tag',
	);

	/** The domain the site locale's WooCommerce pack is read into for one moment — never WooCommerce's own. */
	private const DOMAIN = 'zero-lingua-woo-site-slugs';

	public function __construct( private readonly Context $context ) {}

	public function register(): void {
		// Before WooCommerce registers its taxonomies and post types (`init`, 5), which is the
		// first place it asks for the structure on a front-end request.
		add_action( 'init', array( $this, 'settle' ), 4 );
	}

	/** Complete an incomplete row with the site language's bases — on a request in another language. */
	public function settle(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		$saved = get_option( self::OPTION, array() );
		if ( self::complete( $saved ) ) {
			return;
		}
		$locale = self::siteLocale();
		// A translated page, or a source-language request in an editor's language: wp-admin, a
		// panel call (PanelLocale decides the user's before `init`).
		if ( ! $this->context->translating() && determine_locale() === $locale ) {
			return;
		}
		$file   = WP_LANG_DIR . '/plugins/woocommerce-' . $locale . '.mo';
		$loaded = 'en_US' !== $locale && is_readable( $file ) && load_textdomain( self::DOMAIN, $file, $locale );
		$slugs  = array();
		foreach ( self::BASES as $key => $slug ) {
			// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralDomain -- WooCommerce's own strings, read from its pack for the site's locale.
			$slugs[ $key ] = $loaded ? _x( $slug, 'slug', self::DOMAIN ) : $slug;
		}
		if ( $loaded ) {
			unload_textdomain( self::DOMAIN );
		}
		update_option( self::OPTION, self::row( is_array( $saved ) ? $saved : array(), $slugs ) );
	}

	/**
	 * The row WooCommerce would build from $saved with $slugs as its gettext defaults — its
	 * own merge (wp_parse_args over array_filter), its own keys and order. Pure — unit-tested.
	 *
	 * @param array<string,mixed>  $saved
	 * @param array<string,string> $slugs key => the site language's slug
	 * @return array<string,mixed>
	 */
	public static function row( array $saved, array $slugs ): array {
		return wp_parse_args(
			array_filter( $saved ),
			array(
				'product_base'           => $slugs['product_base'] ?? self::BASES['product_base'],
				'category_base'          => $slugs['category_base'] ?? self::BASES['category_base'],
				'tag_base'               => $slugs['tag_base'] ?? self::BASES['tag_base'],
				'attribute_base'         => '',
				'use_verbose_page_rules' => false,
			)
		);
	}

	/**
	 * Does the stored row name every base WooCommerce would otherwise fill from gettext?
	 * Pure — unit-tested.
	 *
	 * @param mixed $saved get_option( 'woocommerce_permalinks' )
	 */
	public static function complete( $saved ): bool {
		if ( ! is_array( $saved ) ) {
			return false;
		}
		foreach ( array_keys( self::BASES ) as $key ) {
			if ( empty( $saved[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The locale for a visitor of the site's own language, read as get_locale() reads it before
	 * any filter. Not get_locale(): wp-settings.php stores the FILTERED answer in its global, so
	 * on a translated request it already holds the visitor's locale.
	 */
	private static function siteLocale(): string {
		global $wp_local_package;
		// Core's get_locale(), line for line, minus the filter (wp-includes/l10n.php).
		$locale = isset( $wp_local_package ) ? (string) $wp_local_package : '';
		if ( defined( 'WPLANG' ) ) {
			$locale = (string) WPLANG;
		}
		$stored = get_option( 'WPLANG' );
		if ( is_multisite() && false === $stored ) {
			$stored = get_site_option( 'WPLANG' );
		}
		if ( false !== $stored ) {
			$locale = is_scalar( $stored ) ? (string) $stored : '';
		}
		return '' !== $locale ? $locale : 'en_US';
	}
}
