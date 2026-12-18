<?php
/**
 * Zerø Lingua
 *
 * @package           ZeroLingua
 * @author            Zerø Sense
 * @copyright         2026 Zerø Sense
 *
 * @wordpress-plugin
 * Plugin Name:       Zerø Lingua
 * Description:       Translate your WordPress site right on the page, without duplicating posts. Works with Etch, Bricks, Gutenberg, Elementor, and WooCommerce.
 * Version:           1.0.0-beta.1
 * Requires at least: 6.5
 * Requires PHP:      8.2
 * Author:            Zerø Sense
 * Author URI:        https://zerosense.studio
 * Text Domain:       zero-lingua
 * Domain Path:       /languages
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ZERO_LINGUA_VERSION', '1.0.0-beta.1' );
define( 'ZERO_LINGUA_FILE', __FILE__ );
define( 'ZERO_LINGUA_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZERO_LINGUA_URL', plugin_dir_url( __FILE__ ) );

/*
 * Licensing + updates (see src/License). The SureCart public token (pt_…) is safe
 * to ship — fill it from your SureCart store at build time; empty = AI generation
 * locked (fail-closed). The update manifest is your own self-hosted, un-gated JSON
 * (every install, free and paid, updates from it). Both are overridable from
 * wp-config.php (defined first) or the matching filters.
 */
if ( ! defined( 'ZERO_LINGUA_SURECART_TOKEN' ) ) {
	define( 'ZERO_LINGUA_SURECART_TOKEN', '' );
}
if ( ! defined( 'ZERO_LINGUA_LICENSE_WORKER' ) ) {
	define( 'ZERO_LINGUA_LICENSE_WORKER', 'https://updates.zerolingua.studio' );
}
if ( ! defined( 'ZERO_LINGUA_LICENSE_PUBKEY' ) ) {
	define( 'ZERO_LINGUA_LICENSE_PUBKEY', 'xxB406r4MpiXtFa0VliglMED7ynZXqlK/6YuSkvOg34=' );
}
/*
 * Update integrity (src/License/UpdateChecker): the base64 Ed25519 PUBLIC key whose private
 * half signs "version|download_url|sha256". REQUIRED: empty means "refuse every update",
 * since sha256 comes from the same manifest and only the signature cannot be forged. Generate
 * once with `php bin/sign-manifest.php --genkey`; bin/build.sh bakes it in or refuses to build.
 */
if ( ! defined( 'ZERO_LINGUA_UPDATE_PUBKEY' ) ) {
	define( 'ZERO_LINGUA_UPDATE_PUBKEY', 'VZ2yadRzkPe9+sZpjfoL1LG4cHlw//Mm3V7LnL2AAio=' );
}
/*
 * …and the channel exists only if the key does: without a key every manifest is refused, so
 * a default URL would only cost requests and log lines (a source checkout updates with git).
 * Defining ZERO_LINGUA_UPDATE_MANIFEST yourself without a key still gets UpdateChecker's
 * loud refusal: there you asked for a channel.
 */
if ( ! defined( 'ZERO_LINGUA_UPDATE_MANIFEST' ) && '' !== ZERO_LINGUA_UPDATE_PUBKEY ) {
	define( 'ZERO_LINGUA_UPDATE_MANIFEST', 'https://updates.zerolingua.studio/update.json' );
}
/*
 * Anonymous active-install count (src/License/UpdateChecker::statsOn): NOT defined
 * here. `ZERO_LINGUA_UPDATE_STATS` in wp-config.php pins it; left undefined, the
 * switch in Settings → license & privacy decides (on by default). Defining it here
 * pinned the switch on every site (Marco's diary, 05-10).
 */

/*
 * Autoloader. Prefer Composer if present; otherwise a small PSR-4 fallback so
 * the plugin runs in dev without `composer install`.
 */
if ( is_file( ZERO_LINGUA_DIR . 'vendor/autoload.php' ) ) {
	require ZERO_LINGUA_DIR . 'vendor/autoload.php';
} else {
	spl_autoload_register(
		static function ( string $class ): void {
			$prefix = 'ZeroLingua\\';
			if ( ! str_starts_with( $class, $prefix ) ) {
				return;
			}
			$relative = str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) );
			$file     = ZERO_LINGUA_DIR . 'src/' . $relative . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
		}
	);
}

/*
 * WordPress fires this ONCE for a network activation, passing $network_wide=true —
 * not once per site. Activator::activate() therefore has to fan out itself, or every
 * subsite but one boots with no activation flags: Upgrader would see db_version 0,
 * install the schema, and leave the review-gate grandfather sweep armed, so the first
 * admin to load wp-admin on that subsite mass-approves every pending translation.
 */
register_activation_hook( __FILE__, array( \ZeroLingua\Core\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \ZeroLingua\Core\Activator::class, 'deactivate' ) );

// WS Form loads its translation-plugin API only when WPML/Polylang/Weglot is detected or
// this filter answers true (WsFormTranslator consumes it). Armed at FILE LOAD: WS Form
// reads it in its plugins_loaded:10 pass, before our boot at 20. Inert without WS Form.
add_filter( 'wsf_translate_load', '__return_true' );

add_action(
	'plugins_loaded',
	static function (): void {
		( new \ZeroLingua\Core\Plugin() )->boot();
	},
	20
);
