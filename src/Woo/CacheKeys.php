<?php
/**
 * WooCommerce's subcategories and classic widgets, cached per language: their keys know no language, so behind
 * Redis the first translated visit's names were everyone's.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Woo;

use ZeroLingua\Lang\Context;

final class CacheKeys {

	private const GROUP = 'zl_woo';

	private ?MultiCurrency $currency;

	private bool $currency_wired = false;

	public function __construct(
		private readonly Context $context,
		?MultiCurrency $currency = null
	) {
		$this->currency = $currency;
	}

	public function register(): void {
		if ( ! is_admin() || wp_doing_ajax() ) {
			add_filter( 'woocommerce_get_product_subcategories_cache_key', array( $this, 'key' ) );
			add_filter( 'woocommerce_cached_widget_id', array( $this, 'key' ) );
			if ( null !== $this->currency ) {
				$this->wireCurrencyHooks();
			}
		}
		foreach ( array_merge( array( 'clean_term_cache', 'save_post', 'deleted_post', 'zero_lingua/translation_purge' ), is_admin() ? array( 'switch_theme' ) : array() ) as $hook ) {
			add_action( $hook, array( self::class, 'stale' ), 10, 0 );
		}
	}

	public function useCurrency( MultiCurrency $currency ): void {
		$this->currency = $currency;
		$this->wireCurrencyHooks();
	}

	private function wireCurrencyHooks(): void {
		if ( ! $this->currency_wired ) {
			$this->currency_wired = true;
			add_filter( 'woocommerce_get_variation_prices_hash', array( $this, 'variationPricesHash' ), 20 );
			add_filter( 'woocommerce_cart_hash', array( $this, 'cartHash' ), 20 );
		}
	}

	/**
	 * @param mixed $key
	 * @return mixed
	 */
	public function key( $key ) {
		$cur = $this->currency?->resolvedCurrency() ?? '';
		if ( ( ! $this->context->translating() && '' === $cur ) || ! ( is_string( $key ) || is_int( $key ) ) || '' === (string) $key ) {
			return $key;
		}
		$cur_seg = '' !== $cur ? ':' . $cur : '';
		return $key . '|zl:' . $this->context->code() . $cur_seg . ':' . wp_cache_get_last_changed( self::GROUP );
	}

	/**
	 * Vary cached variation min/max price hashes by resolved currency.
	 *
	 * @param mixed $hash
	 * @return mixed
	 */
	public function variationPricesHash( $hash ) {
		$cur = $this->currency?->resolvedCurrency() ?? '';
		if ( '' === $cur || ! is_array( $hash ) ) {
			return $hash;
		}
		$hash['zl_currency'] = $cur;
		return $hash;
	}

	/**
	 * Vary mini-cart fragment hash in browser storage by resolved currency when present.
	 *
	 * @param mixed $hash
	 * @return mixed
	 */
	public function cartHash( $hash ) {
		$cur = $this->currency?->resolvedCurrency() ?? '';
		if ( '' === $cur || ! is_string( $hash ) || '' === $hash ) {
			return $hash;
		}
		return md5( $hash . '|zl:' . $cur );
	}

	public static function stale(): void {
		wp_cache_delete( 'last_changed', self::GROUP );
	}
}
