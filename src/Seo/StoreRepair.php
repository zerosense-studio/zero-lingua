<?php
/**
 * Puts back, once on upgrade, rows an SEO plugin stored translated before SourceOnlyStore (L15430): the vendor
 * rebuilds only missing or outdated rows (L25493).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

final class StoreRepair {

	/** Run the ACTIVE SEO plugin's repair, if it declares one. */
	public function run( string $why = 'built during a translated request could hold a translated URL, title or tagline that every language reads' ): ?int {
		$plugin = SeoPlugin::active();
		if ( null === $plugin || null === $plugin->storeRepair ) {
			return null;
		}
		$rows = ( $plugin->storeRepair )();
		if ( ! is_int( $rows ) ) {
			return null;
		}
		if ( $rows < 1 ) {
			return 0;
		}
		error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a one-time pass that makes the SEO plugin ask for a re-index has to be readable afterwards.
			sprintf(
				'[ZeroLingua] SEO store repair: %d %s row(s) were marked for rebuild: rows %s. %s will rebuild each row on its next view and may offer its own «SEO data optimization» in wp-admin; that is expected. See Seo\StoreRepair.',
				$rows,
				$plugin->name,
				$why,
				$plugin->name
			)
		);
		return $rows;
	}
}
