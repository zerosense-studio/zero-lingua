<?php
/**
 * Lines under the plugin's row on the Plugins screen: what deleting it does, and the languages whose search is
 * core's alone because the site is past Search\SearchSize's limit.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

final class PluginRowNote {

	public function register(): void {
		add_filter( 'plugin_row_meta', array( $this, 'meta' ), 10, 2 );
	}

	/**
	 * @param mixed $meta
	 * @param mixed $file
	 * @return mixed
	 */
	public function meta( $meta, $file ) {
		if ( ! is_array( $meta ) || ! defined( 'ZERO_LINGUA_FILE' ) || plugin_basename( ZERO_LINGUA_FILE ) !== $file ) {
			return $meta;
		}
		$keep   = ( defined( 'ZERO_LINGUA_KEEP_DATA_ON_UNINSTALL' ) && ZERO_LINGUA_KEEP_DATA_ON_UNINSTALL )
			|| ( is_multisite() && \ZeroLingua\Multisite\Network::keepDataOnUninstall() )
			|| (bool) get_option( Settings::KEEP_DATA_OPTION, 0 );
		$meta[] = $keep
			/* translators: %s: where the switch is, as a link, such as «Open console → settings → license & privacy» */
			? sprintf( esc_html__( 'On delete: the data is kept (%s).', 'zero-lingua' ), SettingsTabs::link( 'license' ) )
			/* translators: %1$s: where the export is, %2$s: where the switch is, both as links */
			: sprintf( esc_html__( 'On delete: translations, settings and glossary are purged. Export first (%1$s), or keep the data in %2$s.', 'zero-lingua' ), SettingsTabs::link( 'exchange' ), SettingsTabs::link( 'license' ) );
		$over = \ZeroLingua\Store\SearchIndexStore::ready() ? array() : \ZeroLingua\Search\SearchSize::overLanguages();
		if ( array() !== $over ) {
			$registry = new \ZeroLingua\Lang\Registry();
			$def_raw  = $registry->default()['code'] ?? '';
			$def_code = is_scalar( $def_raw ) ? (string) $def_raw : '';
			$name     = static function ( string $code ) use ( $registry, $def_code ): string {
				$entry = $registry->get( '' === $code ? $def_code : $code );
				$label = $entry['native_name'] ?? $code;
				return is_scalar( $label ) ? (string) $label : $code;
			};
			/* translators: %s: language names, such as «Deutsch and Català» */
			$meta[] = sprintf( esc_html__( 'Search in %s goes by the original text only: the site is too large for it.', 'zero-lingua' ), esc_html( wp_sprintf( '%l', array_map( $name, $over ) ) ) );
		}
		return $meta;
	}
}
