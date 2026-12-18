<?php
/**
 * What a merchant typed into WooCommerce's settings (email subjects, gateway texts, tax rate names), in the
 * buyer's language.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Woo;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Context;
use ZeroLingua\Translate\Extractor;

final class SettingsText {

	/** The settings keys a buyer reads, in any `woocommerce_<id>_settings` option. */
	public const KEYS = '/^(?:(?:subject|heading|preheader)(?:_[a-z]+)?|additional_content|title|description|instructions)$/';

	/** The options that hold them. */
	public const OPTION_NAME = '/^woocommerce_[a-z0-9_\-]+_settings$/';

	/** Plain options a buyer reads, one text each: email footer and sender, privacy texts, terms checkbox. */
	public const OPTIONS = array( 'woocommerce_email_footer_text', 'woocommerce_email_from_name', 'woocommerce_checkout_privacy_policy_text', 'woocommerce_registration_privacy_policy_text', 'woocommerce_checkout_terms_and_conditions_checkbox_text' );

	/** @var \Closure(string,string):void hash, skeleton → a site-global row */
	private \Closure $upsert;

	/** @var \Closure(string,string):?string text, language → the served translation or null */
	private \Closure $translate;

	/** @var \Closure():array<mixed> the payment gateways this request built */
	private \Closure $gateways;

	/**
	 * A gateway (spl_object_id) => [its instructions as the merchant typed them, what this class last put in the
	 * property].
	 *
	 * @var array<int,array{0:string,1:string}>
	 */
	private array $instructions = array();

	/** @var list<list<array{0:object,1:string,2:?array{0:string,1:string}}>> per email order table being printed: each gateway, its property and its record before */
	private array $held = array();

	/** @var (\Closure(array<int,string>,string):void)|null texts, language → asked in one read (the resolver's primeTexts()); none, no batch */
	private ?\Closure $prime;

	/** @var array<mixed>|null the gateways this request built, as handed over (instructionsForPage()) or read for an email */
	private ?array $built = null;

	/** @var array<string,true> the languages whose gateway texts were asked for (primeGateways()) */
	private array $primed = array();

	/**
	 * @param callable(string,string):void    $upsert
	 * @param callable(string,string):?string $translate
	 * @param (callable():array<mixed>)|null  $gateways  the gateways WooCommerce built; its own list when null
	 * @param callable(array<int,string>,string):void|null $prime the resolver's primeTexts(); none, no batch
	 */
	public function __construct(
		private readonly Extractor $extractor,
		private readonly Context $context,
		callable $upsert,
		callable $translate,
		?callable $gateways = null,
		?callable $prime = null
	) {
		$this->prime     = null !== $prime ? \Closure::fromCallable( $prime ) : null;
		$this->upsert    = \Closure::fromCallable( $upsert );
		$this->translate = \Closure::fromCallable( $translate );
		$this->gateways  = null !== $gateways
			? \Closure::fromCallable( $gateways )
			: static function (): array {
				$wc = function_exists( 'WC' ) ? WC() : null;
				$pg = is_object( $wc ) && method_exists( $wc, 'payment_gateways' ) ? $wc->payment_gateways() : null;
				return is_object( $pg ) && method_exists( $pg, 'payment_gateways' ) ? (array) $pg->payment_gateways() : array();
			};
	}

	/** Collecting side: always on, like every collector. */
	public function registerCollector(): void {
		add_action( 'added_option', array( $this, 'onOptionWrite' ), 10, 2 );
		add_action( 'updated_option', array( $this, 'onOptionUpdate' ), 10, 3 );
		add_action( 'woocommerce_tax_rate_added', array( $this, 'onTaxRate' ), 10, 2 );
		add_action( 'woocommerce_tax_rate_updated', array( $this, 'onTaxRate' ), 10, 2 );
		if ( class_exists( 'WooCommerce', false ) ) {
			add_action( 'admin_init', array( $this, 'backfill' ) );
		}
	}

	/** Serving side: inside the dormancy gate. */
	public function registerApplier(): void {
		add_filter( 'woocommerce_gateway_title', array( $this, 'gatewayText' ), 20, 1 );
		add_filter( 'woocommerce_gateway_description', array( $this, 'gatewayText' ), 20, 1 );
		add_filter( 'woocommerce_order_get_payment_method_title', array( $this, 'orderGatewayTitle' ), 20, 2 );
		add_action( 'woocommerce_before_order_object_save', array( $this, 'storeGatewaySource' ), 10, 1 );
		// Served like a gateway's text: on the page, its AJAX and Store API calls, and in an email.
		foreach ( self::OPTIONS as $option ) {
			add_filter( 'option_' . $option, array( $this, 'gatewayText' ), 20, 1 );
		}
		add_action( 'wc_payment_gateways_initialized', array( $this, 'instructionsForPage' ), 20, 1 );
		// Around the gateways' own callbacks, which print at the default priority.
		add_action( 'woocommerce_email_before_order_table', array( $this, 'instructionsForEmail' ), 9, 0 );
		add_action( 'woocommerce_email_before_order_table', array( $this, 'instructionsBack' ), 11, 0 );
		// Before WooCommerce's own (10), which adds the same key only when it is absent.
		add_action( 'woocommerce_blocks_checkout_enqueue_data', array( $this, 'blockGateways' ), 9, 0 );
		add_action( 'woocommerce_blocks_cart_enqueue_data', array( $this, 'blockGateways' ), 9, 0 );
		add_filter( 'woocommerce_cart_tax_totals', array( $this, 'taxTotals' ), 20, 1 );
		add_filter( 'woocommerce_order_get_tax_totals', array( $this, 'taxTotals' ), 20, 1 );
	}

	/**
	 * The cart and checkout BLOCKS print each gateway's title and description from its raw setting
	 * (`paymentMethodData`, no gateway filter on the way) (L25615).
	 */
	public function blockGateways(): void {
		$container = array( 'Automattic\WooCommerce\Blocks\Package', 'container' );
		if ( ! $this->context->translating() || ! is_callable( $container ) ) {
			return;
		}
		$container = call_user_func( $container );
		$assets    = $container->get( 'Automattic\WooCommerce\Blocks\Assets\AssetDataRegistry' );
		$methods   = $container->get( 'Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry' );
		if ( ! is_object( $assets ) || ! method_exists( $assets, 'exists' ) || ! method_exists( $assets, 'add' ) || ! is_object( $methods ) || ! method_exists( $methods, 'get_all_registered_script_data' ) || $assets->exists( 'paymentMethodData' ) ) {
			return;
		}
		$all  = $methods->get_all_registered_script_data();
		$data = is_array( $all ) ? ( $all['paymentMethodData'] ?? null ) : null;
		if ( ! is_array( $data ) ) {
			return;
		}
		foreach ( $data as $id => $method ) {
			foreach ( array( 'title', 'description' ) as $key ) {
				if ( is_array( $method ) && is_string( $method[ $key ] ?? null ) ) {
					$data[ $id ][ $key ] = $this->gatewayText( $method[ $key ] );
				}
			}
		}
		$assets->add( 'paymentMethodData', $data );
	}

	// ------------------------------------------------------------ collecting ==

	/**
	 * @param mixed $option
	 * @param mixed $value
	 */
	public function onOptionWrite( $option, $value ): void {
		foreach ( is_string( $option ) ? $this->optionUnits( $option, $value ) : array() as $hash => $skeleton ) {
			( $this->upsert )( (string) $hash, $skeleton );
		}
	}

	/**
	 * @param mixed $option
	 * @param mixed $old
	 * @param mixed $value
	 */
	public function onOptionUpdate( $option, $old, $value ): void {
		$this->onOptionWrite( $option, $value );
	}

	/**
	 * A tax rate's name (IVA, VAT), which a buyer reads in the cart's and the order's totals.
	 *
	 * @param mixed $id
	 * @param mixed $tax_rate the fields written, `tax_rate_name` among them
	 */
	public function onTaxRate( $id, $tax_rate = array() ): void {
		foreach ( self::textUnits( $this->extractor, array( is_array( $tax_rate ) ? ( $tax_rate['tax_rate_name'] ?? '' ) : '' ) ) as $hash => $skeleton ) {
			( $this->upsert )( (string) $hash, $skeleton );
		}
	}

	/** Every settings option at once, from wp-admin; a no-op while the stamp matches. */
	public function backfill(): void {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_woocommerce' ) || get_transient( Persisted::WOO_SETTINGS_TEXTS ) ) {
			return;
		}
		global $wpdb;
		$plain = "'" . implode( "','", self::OPTIONS ) . "'";
		$rows  = (array) $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'woocommerce\\_%\\_settings' OR option_name IN ({$plain})", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the names are this class's constants.
		$units = array();
		foreach ( $rows as $row ) {
			$units += $this->optionUnits( (string) $row['option_name'], maybe_unserialize( $row['option_value'] ) );
		}
		$units += self::textUnits( $this->extractor, (array) $wpdb->get_col( "SELECT DISTINCT tax_rate_name FROM {$wpdb->prefix}woocommerce_tax_rates" ) );
		$hashes = array_keys( $units );
		sort( $hashes );
		$stamped = get_option( Persisted::WOO_SETTINGS_TEXTS );
		$stamped = is_array( $stamped ) ? array_map( 'strval', $stamped ) : array();
		sort( $stamped );
		// Live writes are collected by hooks. Recheck out-of-band changes once per hour.
		set_transient( Persisted::WOO_SETTINGS_TEXTS, 1, HOUR_IN_SECONDS );
		if ( $hashes === $stamped ) {
			return;
		}
		foreach ( $units as $hash => $skeleton ) {
			( $this->upsert )( (string) $hash, $skeleton );
		}
		update_option( Persisted::WOO_SETTINGS_TEXTS, $hashes, false );
	}

	/**
	 * The buyer-facing texts of one settings array, as hash => skeleton.
	 *
	 * @param mixed $settings
	 * @return array<string,string>
	 */
	public function units( $settings ): array {
		$texts = array();
		foreach ( is_array( $settings ) ? $settings : array() as $key => $text ) {
			if ( is_string( $key ) && 1 === preg_match( self::KEYS, $key ) ) {
				$texts[] = $text;
			}
		}
		return self::textUnits( $this->extractor, $texts );
	}

	/**
	 * @param array<mixed> $texts
	 * @return array<string,string> hash => skeleton
	 */
	private static function textUnits( Extractor $extractor, array $texts ): array {
		$out = array();
		foreach ( $texts as $text ) {
			$unit = is_string( $text ) ? $extractor->unit( $text ) : null;
			if ( null !== $unit ) {
				$out[ (string) $unit['hash'] ] = (string) $unit['skeleton'];
			}
		}
		return $out;
	}

	/**
	 * The buyer-facing texts of one option: a settings array by its KEYS, a plain option (OPTIONS) whole.
	 *
	 * @param mixed $value
	 * @return array<string,string>
	 */
	private function optionUnits( string $option, $value ): array {
		if ( in_array( $option, self::OPTIONS, true ) ) {
			return self::textUnits( $this->extractor, array( $value ) );
		}
		return 1 === preg_match( self::OPTION_NAME, $option ) ? $this->units( $value ) : array();
	}

	// --------------------------------------------------------------- serving ==

	/** Put the translations into an email's (or any settings API object's) settings, for the composition about to happen in $lang. */
	public function translateSettings( object $settings_api, string $lang ): void {
		if ( ! property_exists( $settings_api, 'settings' ) || ! is_array( $settings_api->settings ) ) {
			return;
		}
		foreach ( $settings_api->settings as $key => $text ) {
			if ( is_string( $key ) && is_string( $text ) && '' !== trim( $text ) && 1 === preg_match( self::KEYS, $key ) ) {
				$translated = ( $this->translate )( $text, $lang );
				if ( null !== $translated ) {
					$settings_api->settings[ $key ] = $translated;
				}
			}
		}
	}

	/**
	 * The gateways exist: their instructions in the page's language, for the «order received» page.
	 *
	 * @param mixed $payment_gateways WC_Payment_Gateways, being built
	 */
	public function instructionsForPage( $payment_gateways = null ): void {
		if ( ! is_object( $payment_gateways ) || ! method_exists( $payment_gateways, 'payment_gateways' ) ) {
			return;
		}
		$this->built = (array) $payment_gateways->payment_gateways(); // what primeGateways() reads
		if ( ! $this->context->translating() ) {
			return;
		}
		foreach ( $this->built as $gateway ) {
			if ( is_object( $gateway ) ) {
				$this->instructionsIn( $gateway, $this->context->code() );
			}
		}
	}

	/**
	 * An email is about to print its order table, in the language it composes in (Frontend\
	 * WooEmails switched to the order's): every gateway's instructions in that language — or
	 * as the merchant typed them, for an email in the default language on a page that
	 * translated them.
	 */
	public function instructionsForEmail(): void {
		$held        = array();
		$translate   = $this->context->translating();
		$this->built = ( $this->gateways )();
		foreach ( $this->built as $gateway ) {
			if ( ! is_object( $gateway ) || ! property_exists( $gateway, 'instructions' ) || ! is_string( $gateway->instructions ) ) {
				continue;
			}
			$id     = spl_object_id( $gateway );
			$held[] = array( $gateway, $gateway->instructions, $this->instructions[ $id ] ?? null );
			if ( $translate ) {
				$this->instructionsIn( $gateway, $this->context->code() );
			} elseif ( isset( $this->instructions[ $id ] ) ) {
				$this->put( $gateway, $this->sourceOf( $gateway ) );
			}
		}
		$this->held[] = $held;
	}

	/** The order table was printed: every gateway holds what it held before, and so does the record. */
	public function instructionsBack(): void {
		foreach ( array_pop( $this->held ) ?? array() as [ $gateway, $property, $record ] ) {
			if ( property_exists( $gateway, 'instructions' ) ) {
				$gateway->instructions = $property;
			}
			if ( null === $record ) {
				unset( $this->instructions[ spl_object_id( $gateway ) ] );
			} else {
				$this->instructions[ spl_object_id( $gateway ) ] = $record;
			}
		}
	}

	/** $gateway's instructions in $lang, from the text the merchant typed. */
	private function instructionsIn( object $gateway, string $lang ): void {
		if ( ! property_exists( $gateway, 'instructions' ) || ! is_string( $gateway->instructions ) ) {
			return;
		}
		$source = $this->sourceOf( $gateway );
		if ( '' === trim( $source ) ) {
			return;
		}
		$this->primeGateways( $lang );
		$this->put( $gateway, ( $this->translate )( $source, $lang ) ?? $source );
	}

	/**
	 * Primes every gateway's texts in one read at the first one translated, in the shapes the
	 * lookups ask (instructions raw, description and title through wp_kses_post(), as Woo hands
	 * its filters). Lazy, and only a prime: each lookup still answers.
	 */
	private function primeGateways( string $lang ): void {
		if ( null === $this->prime || null === $this->built || isset( $this->primed[ $lang ] ) ) {
			return;
		}
		$this->primed[ $lang ] = true;
		$texts                 = array();
		foreach ( $this->built as $gateway ) {
			if ( ! is_object( $gateway ) ) {
				continue;
			}
			foreach ( array( 'title', 'description' ) as $property ) {
				if ( isset( $gateway->$property ) && is_string( $gateway->$property ) ) {
					$texts[] = $gateway->$property;
					$texts[] = function_exists( 'wp_kses_post' ) ? wp_kses_post( $gateway->$property ) : $gateway->$property;
				}
			}
			if ( property_exists( $gateway, 'instructions' ) && is_string( $gateway->instructions ) ) {
				$seen    = $this->instructions[ spl_object_id( $gateway ) ] ?? null;
				$texts[] = null === $seen || $gateway->instructions !== $seen[1] ? $gateway->instructions : $seen[0];
			}
		}
		$texts = array_values( array_unique( array_filter( $texts, static fn( string $text ): bool => '' !== trim( $text ) ) ) );
		if ( array() !== $texts ) {
			( $this->prime )( $texts, $lang );
		}
	}

	/** The merchant's text: the one recorded, unless the property holds something this class did not put there. */
	private function sourceOf( object $gateway ): string {
		if ( ! property_exists( $gateway, 'instructions' ) ) {
			return '';
		}
		$id   = spl_object_id( $gateway );
		$seen = $this->instructions[ $id ] ?? null;
		if ( null === $seen || $gateway->instructions !== $seen[1] ) {
			$raw                       = is_scalar( $gateway->instructions ) ? (string) $gateway->instructions : '';
			$seen                      = array( $raw, $raw );
			$this->instructions[ $id ] = $seen;
		}
		return $seen[0];
	}

	private function put( object $gateway, string $text ): void {
		if ( property_exists( $gateway, 'instructions' ) ) {
			$gateway->instructions = $text;
		}
		$this->instructions[ spl_object_id( $gateway ) ][1] = $text;
	}

	/**
	 * The tax lines of the cart's and the order's totals (pages, the blocks' Store API, emails) with each rate's
	 * name served, asked in one read. Not `woocommerce_rate_label`: the checkout writes that label into the order.
	 *
	 * @param mixed $totals code => an object with its `label`
	 * @return mixed
	 */
	public function taxTotals( $totals ) {
		if ( ! is_array( $totals ) || ! $this->context->translating() ) {
			return $totals;
		}
		$lines = array_filter( $totals, static fn( $total ): bool => is_object( $total ) && isset( $total->label ) && is_string( $total->label ) );
		$lang  = $this->context->code();
		if ( null !== $this->prime && array() !== $lines ) {
			( $this->prime )( array_column( $lines, 'label' ), $lang );
		}
		foreach ( $lines as $total ) {
			$total->label = ( $this->translate )( $total->label, $lang ) ?? $total->label;
		}
		return $totals;
	}

	/**
	 * An order keeps its gateway's title as checkout left it, source or the order's language: while it still is
	 * that gateway's title, it is read in the reader's language.
	 *
	 * @param mixed $title
	 * @param mixed $order
	 * @return mixed
	 */
	public function orderGatewayTitle( $title, $order = null ) {
		if ( ! is_string( $title ) || '' === trim( $title ) || ! $order instanceof \WC_Order ) {
			return $title;
		}
		$source = $this->sourceTitle( $order );
		$bought = OrderLanguage::of( $order );
		if ( '' === $source || ( $title !== $source && ( '' === $bought || $title !== ( $this->translate )( $source, $bought ) ) ) ) {
			return $title;
		}
		return $this->gatewayText( $source );
	}

	/**
	 * Before an order is written: the classic checkout and pay-for-order take its gateway title from get_title(),
	 * which this class translates; the order keeps the merchant's, and orderGatewayTitle() serves it.
	 *
	 * @param mixed $order
	 */
	public function storeGatewaySource( $order ): void {
		if ( ! $this->context->translating() || ! $order instanceof \WC_Order || ! array_key_exists( 'payment_method_title', $order->get_changes() ) ) {
			return;
		}
		$source = $this->sourceTitle( $order );
		if ( '' !== $source && $order->get_payment_method_title( 'edit' ) === $this->gatewayText( $source ) ) {
			$order->set_payment_method_title( $source );
		}
	}

	/** The title the merchant gave the order's gateway; '' when it is gone. */
	private function sourceTitle( \WC_Order $order ): string {
		$gateway = ( $this->built ?? ( $this->gateways )() )[ $order->get_payment_method() ] ?? null;
		return is_object( $gateway ) && isset( $gateway->title ) && is_string( $gateway->title ) ? $gateway->title : '';
	}

	/**
	 * @param mixed $text
	 * @return mixed
	 */
	public function gatewayText( $text ) {
		if ( ! is_string( $text ) || '' === trim( $text ) || ! $this->context->translating() ) {
			return $text;
		}
		$this->primeGateways( $this->context->code() );
		return ( $this->translate )( $text, $this->context->code() ) ?? $text;
	}
}
