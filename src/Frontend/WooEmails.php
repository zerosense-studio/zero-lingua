<?php
/**
 * Buyer emails speak the order's language (L11653, L17209): `_zl_language` is written at both checkouts, and a
 * CUSTOMER email for such an order switches locale and context to it (L26535).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\LanguageSwitch;
use ZeroLingua\Lang\Registry;

final class WooEmails {

	/** The order's own language, written at checkout. HPOS or postmeta — the CRUD API decides. */
	public const META = '_zl_language';

	/**
	 * The ONE action in WooCommerce's transactional list whose first argument is not an
	 * order id: `woocommerce_created_customer` passes a USER id, and under HPOS
	 * `wc_get_order()` on it can return a real, unrelated order — a stranger's language.
	 */
	private const NOT_AN_ORDER = 'woocommerce_created_customer_notification';

	/** The order whose emails are being dispatched right now, or null. */
	private ?object $in_flight = null;

	/** The WC_Email about to compose, noted one filter before we are asked to switch. */
	private ?object $email = null;

	/**
	 * One entry per customer email composing, innermost last: [0] did WE switch at setup,
	 * [1] which email (so the restore refreshes the same instance), [2] did we switch LATE
	 * (lateSwitch(), on top of WooCommerce's own), [3] had somebody else answered `false`.
	 *
	 * @var array<int,array{0:bool,1:?object,2:bool,3:bool}>
	 */
	private array $switched = array();

	/** @var bool[] one entry per shop email composing: did we switch for it */
	private array $shop = array();

	/** @var array<string,true> email ids whose `woocommerce_email_recipient_<id>` carries lateSwitch() */
	private array $late_hooked = array();

	/** The notification bracket is armed once, however often WooCommerce re-inits. */
	private bool $bracketed = false;

	/**
	 * @param \ZeroLingua\Woo\OrderLanguage|null $orders the language a stamp should carry in
	 *        this request; the block checkout's Store API call is addressed without a prefix,
	 *        so the request's own language is not the buyer's there. Without it, the
	 *        request's language.
	 * @param \ZeroLingua\Woo\SettingsText|null  $texts the merchant's own email texts, translated
	 *        into each composition.
	 */
	public function __construct(
		private readonly Context $context,
		private readonly LanguageSwitch $switch,
		private readonly ?\ZeroLingua\Woo\OrderLanguage $orders = null,
		private readonly ?\ZeroLingua\Woo\SettingsText $texts = null
	) {}

	public function register(): void {
		add_action( 'woocommerce_checkout_create_order', array( $this, 'stampCreated' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'stampProcessed' ), 10, 1 );
			// Bracketed so the order is in hand before any trigger runs.
		add_filter( 'woocommerce_email_actions', array( $this, 'bracketActions' ), PHP_INT_MAX, 1 );
			// The one dispatch outside that funnel: «resend order emails» from the order
			// screen, a request with no language of its own.
		add_action( 'woocommerce_before_resend_order_emails', array( $this, 'inFlight' ), 1, 2 );
		add_action( 'woocommerce_after_resend_order_email', array( $this, 'flown' ), PHP_INT_MAX, 0 );
			// WooCommerce hands over the email object only on the filter one line BEFORE
			// each of the two below. See refreshEmail().
		add_filter( 'woocommerce_allow_switching_email_locale', array( $this, 'noteEmail' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_allow_restoring_email_locale', array( $this, 'noteEmail' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_allow_switching_email_locale', array( $this, 'shopSetup' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_allow_restoring_email_locale', array( $this, 'shopRestore' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_email_setup_locale', array( $this, 'setupLocale' ), PHP_INT_MAX, 1 );
		add_filter( 'woocommerce_email_restore_locale', array( $this, 'restoreLocale' ), PHP_INT_MAX, 1 );
	}

	// ------------------------------------------------------------------ write ==

	/**
	 * The classic checkout, before the order is saved: the meta rides along with the save WooCommerce is already
	 * about to do.
	 *
	 * @param mixed $order
	 */
	public function stampCreated( $order ): void {
		if ( is_object( $order ) && method_exists( $order, 'update_meta_data' ) ) {
			$order->update_meta_data( self::META, $this->stampLanguage() );
		}
	}

	/**
	 * The block checkout (Store API), after the order exists: the same meta, plus
	 * the save nobody else is going to do for us.
	 *
	 * @param mixed $order
	 */
	public function stampProcessed( $order ): void {
		if ( is_object( $order ) && method_exists( $order, 'update_meta_data' ) && method_exists( $order, 'save' ) ) {
			$order->update_meta_data( self::META, $this->stampLanguage() );
			$order->save();
		}
	}

	private function stampLanguage(): string {
		return null !== $this->orders ? $this->orders->requestLanguage() : $this->context->code();
	}

	// -------------------------------------------------------------- in flight ==

	/**
	 * Bracket every transactional action WooCommerce declares, by its own list.
	 *
	 * @param mixed $actions
	 * @return mixed
	 */
	public function bracketActions( $actions ) {
		if ( $this->bracketed || ! is_array( $actions ) ) {
			return $actions;
		}
		$this->bracketed = true;
		foreach ( $actions as $action ) {
			if ( is_string( $action ) && '' !== $action ) {
				add_action( $action . '_notification', array( $this, 'inFlight' ), 1, 10 );
				add_action( $action . '_notification', array( $this, 'flown' ), PHP_INT_MAX, 0 );
			}
		}
		return $actions;
	}

	/**
	 * Which order this dispatch is about, from whatever WooCommerce passed. An argument that already IS an order
	 * wins (status transitions).
	 *
	 * @param mixed ...$args
	 */
	public function inFlight( ...$args ): void {
		$this->in_flight = null;
		foreach ( $args as $arg ) {
			if ( $arg instanceof \WC_Order ) {
				$this->in_flight = $arg;
				return;
			}
		}
		if ( ! function_exists( 'wc_get_order' ) || self::NOT_AN_ORDER === (string) current_action() ) {
			return;
		}
		$first = $args[0] ?? null;
		$id    = is_array( $first ) ? ( $first['order_id'] ?? null ) : $first;
		if ( ! is_numeric( $id ) || (int) $id <= 0 ) {
			return;
		}
		$order = wc_get_order( (int) $id );
		if ( $order instanceof \WC_Order ) {
			$this->in_flight = $order;
		}
	}

	/**
	 * The dispatch is over. Cleared so an email triggered later by other code, outside
	 * every seam above, does not inherit a stranger's language.
	 */
	public function flown(): void {
		$this->in_flight = null;
	}

	// ----------------------------------------------------------------- compose ==

	/**
	 * WooCommerce is about to switch to the SITE locale for a CUSTOMER email. Answer `false` — and speak the
	 * order's language ourselves instead.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public function setupLocale( $value ) {
		$lang  = false === $value ? '' : $this->orderLanguage();
		$moved = '' !== $lang && $this->switch->to( $lang );
		$this->switched[] = array( $moved, $this->email, false, false === $value );
		if ( $moved ) {
			$this->refreshEmail( $this->email );
				// The merchant's own subject, heading and additional content: translated in
				// memory for this composition; the reload after it puts the source back.
			if ( null !== $this->texts && is_object( $this->email ) ) {
				$this->texts->translateSettings( $this->email, $lang );
			}
		}
		return $moved ? false : $value;
	}

	/**
	 * The email is composed. Unwind our switch if this composition was ours. An empty stack means a restore whose
	 * setup we never saw — never ours to pop.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public function restoreLocale( $value ) {
		if ( array() === $this->switched ) {
			return $value;
		}
		$parked = array_pop( $this->switched );
		if ( true === $parked[2] ) {
				// Ours, on top of WooCommerce's own switch: unwind ours, WooCommerce unwinds
				// its own after — last in, first out.
			$this->switch->back();
			$this->refreshEmail( $parked[1] );
			return $value;
		}
		if ( true !== $parked[0] ) {
			return $value;
		}
		$this->switch->back();
		$this->refreshEmail( $parked[1] );
		return false;
	}

	/**
	 * Note the email WooCommerce is about to compose (or has just composed).
	 *
	 * @param mixed $value
	 * @param mixed $email
	 * @return mixed
	 */
	public function noteEmail( $value, $email = null ) {
		$this->email = is_object( $email ) ? $email : null;
		$id          = is_object( $email ) && isset( $email->id ) && is_string( $email->id ) ? $email->id : '';
		if ( '' !== $id && ! isset( $this->late_hooked[ $id ] ) ) {
			$this->late_hooked[ $id ] = true;
			add_filter( 'woocommerce_email_recipient_' . $id, array( $this, 'lateSwitch' ), PHP_INT_MAX, 3 );
		}
		return $value;
	}

	/**
	 * THE SECOND CHANCE: a customer composition we parked without a language (no order in flight at setup) now has
	 * its order, handed to this filter before any word is computed. Speak its language from here.
	 *
	 * @param mixed $recipient
	 * @param mixed $object    the email's object: the order, for an order email
	 * @param mixed $email
	 * @return mixed
	 */
	public function lateSwitch( $recipient, $object = null, $email = null ) {
		if ( ! is_string( $recipient ) || '' === trim( $recipient ) || array() === $this->switched ) {
			return $recipient;
		}
		$top    = (int) array_key_last( $this->switched );
		$parked = $this->switched[ $top ];
		if ( $parked[0] || $parked[2] || $parked[3] || $parked[1] !== $email ) {
			return $recipient;
		}
		$lang = $this->languageOf( $object );
		if ( '' === $lang || ! $this->switch->to( $lang ) ) {
			return $recipient;
		}
		$this->switched[ $top ][2] = true;
		$this->refreshEmail( $email );
		if ( null !== $this->texts && is_object( $email ) ) {
			$this->texts->translateSettings( $email, $lang );
		}
		return $recipient;
	}

	/**
	 * Mail to the shop (new, cancelled, failed order…) is sent from the buyer's request, so it would speak the
	 * buyer's language; WooCommerce switches nothing for it. Speak the recipient's instead (L26535).
	 *
	 * @param mixed $value
	 * @param mixed $email
	 * @return mixed
	 */
	public function shopSetup( $value, $email = null ) {
		if ( ! is_object( $email ) || ! self::isShopEmail( $email ) ) {
			return $value;
		}
		$lang         = true === $value ? $this->shopLanguage( $email ) : '';
		$moved        = '' !== $lang && $this->switch->to( $lang );
		$this->shop[] = $moved;
		if ( $moved ) {
			$this->refreshEmail( $email );
			$this->texts?->translateSettings( $email, $lang );
		}
		return $value;
	}

	/**
	 * The shop email is composed: unwind our switch, whatever the filter says.
	 *
	 * @param mixed $value
	 * @param mixed $email
	 * @return mixed
	 */
	public function shopRestore( $value, $email = null ) {
		if ( self::isShopEmail( $email ) && array_pop( $this->shop ) ) {
			$this->switch->back();
			$this->refreshEmail( $email );
		}
		return $value;
	}

	/** @param mixed $email */
	private static function isShopEmail( $email ): bool {
		return is_object( $email ) && method_exists( $email, 'is_customer_email' ) && ! $email->is_customer_email();
	}

	/**
	 * The profile language of the user whose address is FIRST among the recipients, else the
	 * site's default. One language per email: Woo composes once for every address.
	 */
	private function shopLanguage( object $email ): string {
		$to     = isset( $email->recipient ) && is_string( $email->recipient ) ? $email->recipient : '';
		$first  = trim( explode( ',', $to )[0] );
		$user       = '' !== $first ? get_user_by( 'email', $first ) : false;
		$raw_locale = false !== $user ? get_user_meta( (int) $user->ID, 'locale', true ) : '';
		$locale     = is_scalar( $raw_locale ) ? (string) $raw_locale : '';
		$default    = ( new Registry() )->default()['code'] ?? '';
		return $this->switch->codeForLocale( $locale ) ?? ( is_scalar( $default ) ? (string) $default : '' );
	}

	/**
	 * Forget the subject the last language left on this email: Woo reuses one WC_Email per
	 * class and get_option() writes its computed defaults back to `$this->settings`, so
	 * init_settings() after switch and restore recomputes them in the current language.
	 *
	 * @param mixed $email
	 */
	private function refreshEmail( $email ): void {
		if ( is_object( $email ) && method_exists( $email, 'init_settings' ) ) {
			// The closing line («Thanks for shopping with us») is a default too, kept in the language Woo built the email in.
			if ( isset( $email->form_fields['additional_content']['default'] ) && method_exists( $email, 'get_default_additional_content' ) ) {
				$email->form_fields['additional_content']['default'] = $email->get_default_additional_content();
			}
			$email->init_settings();
		}
	}

	/** The language the in-flight order was bought in, or '' when it does not say. */
	private function orderLanguage(): string {
		return $this->languageOf( $this->in_flight );
	}

	/**
	 * The language an order was bought in, or '' when it does not say.
	 *
	 * @param mixed $order
	 */
	private function languageOf( $order ): string {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return '';
		}
		$lang = $order->get_meta( self::META );
		return is_string( $lang ) ? $lang : '';
	}
}
