<?php
/**
 * WooCommerce prices follow the language: on a translated page the two separator options and the
 * symbol position answer the rendered language's notation, from the table Numbers uses (`pre_option_*`,
 * the read everything shares). Only when the stored separators are exactly the source language's
 * convention: a divergent choice is deliberate and served as is (L21156). Known edge: the Store API
 * has no language prefix, so the cart and checkout blocks keep the source notation.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Translate\Numbers;

final class PriceFormat {

	private const THOUSAND = 'woocommerce_price_thousand_sep';
	private const DECIMAL  = 'woocommerce_price_decimal_sep';
	private const POSITION = 'woocommerce_currency_pos';

	/** Where the symbol goes, off the rule «comma groups → `left`, else `right_space`». */
	private const POSITION_EXCEPTIONS = array(
		'nl'    => 'left_space',
		'pt_BR' => 'left_space',
		'en_ZA' => 'left',
	);

	/** WooCommerce's own defaults for an option that was never saved. */
	private const WC_DEFAULT = array(
		self::THOUSAND => ',',
		self::DECIMAL  => '.',
		self::POSITION => 'left',
	);

	/** Re-entrancy: the filter reads the very option it filters. */
	private bool $reading = false;

	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context
	) {}

	public function register(): void {
		add_filter( 'pre_option_' . self::THOUSAND, array( $this, 'thousandSep' ), 10, 1 );
		add_filter( 'pre_option_' . self::DECIMAL, array( $this, 'decimalSep' ), 10, 1 );
		add_filter( 'pre_option_' . self::POSITION, array( $this, 'currencyPos' ), 10, 1 );
	}

	/**
	 * @param mixed $pre
	 * @return mixed
	 */
	public function thousandSep( $pre ) {
		return $this->answer( $pre, self::THOUSAND );
	}

	/**
	 * @param mixed $pre
	 * @return mixed
	 */
	public function decimalSep( $pre ) {
		return $this->answer( $pre, self::DECIMAL );
	}

	/**
	 * @param mixed $pre
	 * @return mixed
	 */
	public function currencyPos( $pre ) {
		return $this->answer( $pre, self::POSITION );
	}

	/**
	 * The rendered language's answer for $option — a separator, or where the symbol goes — or $pre (WordPress'
	 * «read the stored value») when there is nothing to say.
	 *
	 * @param mixed $pre
	 * @return mixed
	 */
	private function answer( $pre, string $option ) {
		if ( false !== $pre || $this->reading || ! $this->context->translating() ) {
			return $pre;
		}
		$raw_target = $this->context->current()['locale'] ?? '';
		$cur_locale = is_scalar( $raw_target ) ? (string) $raw_target : '';
		$raw_source = $this->registry->default()['locale'] ?? '';
		$src_locale = is_scalar( $raw_source ) ? (string) $raw_source : '';
		$target     = self::convention( $option, $cur_locale );
		$source     = self::convention( $option, $src_locale );
		if ( null === $target || null === $source || $target === $source ) {
			return $pre;
		}
		// The store's own format, read past this filter.
		$this->reading = true;
		try {
			$stored = self::POSITION === $option
				? self::normalise( get_option( self::POSITION ), self::WC_DEFAULT[ self::POSITION ], true )
				: array(
					self::normalise( get_option( self::THOUSAND ), self::WC_DEFAULT[ self::THOUSAND ], false ),
					self::normalise( get_option( self::DECIMAL ), self::WC_DEFAULT[ self::DECIMAL ], true ),
				);
		} finally {
			$this->reading = false;
		}
		if ( $stored !== $source ) {
			return $pre;   // a deliberate, language-neutral house style: served as configured
		}
		/**
		 * Whether WooCommerce prices are formatted in the rendered language's
		 * notation (separators and the symbol's place) on a translated page.
		 *
		 * @since 0.6.2
		 * @param bool   $localize      Return false to serve the store's own format everywhere.
		 * @param string $target_locale The rendered language's locale.
		 */
		if ( ! Hooks::filter( 'zero_lingua/localize_price_format', true, $cur_locale ) ) {
			return $pre;
		}
		return is_array( $target ) ? $target[ self::DECIMAL === $option ? 1 : 0 ] : $target;
	}

	/**
	 * A language's convention for $option: its `[group, decimal]` pair, or where it puts
	 * the currency symbol. Null for a language Numbers does not know.
	 *
	 * @return array{0:string,1:string}|string|null
	 */
	private static function convention( string $option, string $locale ) {
		$separators = Numbers::separators( $locale );
		if ( self::POSITION !== $option || null === $separators ) {
			return $separators;
		}
		$locale = str_replace( '-', '_', $locale );
		return self::POSITION_EXCEPTIONS[ $locale ] ?? self::POSITION_EXCEPTIONS[ strtolower( explode( '_', $locale )[0] ) ]
			?? ( Numbers::separators( 'en' ) === $separators ? 'left' : 'right_space' );
	}

	/**
	 * A stored separator as WooCommerce reads it.
	 *
	 * @param mixed $value
	 */
	private static function normalise( $value, string $default, bool $empty_is_default ): string {
		if ( false === $value || null === $value ) {
			return $default;
		}
		$value = is_string( $value ) ? stripslashes( $value ) : '';
		if ( '' === $value ) {
			return $empty_is_default ? $default : '';
		}
		return in_array( $value, array( ' ', "\u{00A0}", "\u{202F}" ), true ) ? "\u{00A0}" : $value;
	}
}
