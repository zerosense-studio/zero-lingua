<?php
/**
 * The bridge: code written for WPML's API keeps working after WPML is gone. A migration aid, not the product;
 * HOOKS.md carries the table to rewrite the callers, then the bridge is switched off.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Compat;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Frontend\WooEmails;
use ZeroLingua\Lang\Availability;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\LanguageSwitch;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Store\IdAliases;
use ZeroLingua\Store\PostAbsent;

final class WpmlBridge {

	/** Names this bridge never defines, because their presence means «WPML is installed». */
	public const NEVER = array( 'ICL_SITEPRESS_VERSION', 'SitePress', 'sitepress', 'icl_object_id', 'icl_get_languages' );

	/** The order meta WPML keeps the order's language in. */
	public const ORDER_META = 'wpml_language';

	/** WPML's own language switcher settings, left behind when WPML is deactivated. */
	public const SWITCHER_OPTION = 'wpml_language_switcher';

	/** How many switches the bridge made, so `wpml_switch_language( null )` undoes exactly those. */
	private int $switched = 0;

	/** @var \Closure(string,string):void */
	private \Closure $define;

	/** @var \Closure(string,string):string the public text door, zero_lingua_text( $value, $group ) */
	private \Closure $text;

	/** @var \Closure(string,string):void register-only door, CodeStrings::registerText( $value, $group ) */
	private \Closure $register;

	/** @var \Closure(array<string,mixed>):string|null the language switcher's renderer */
	private ?\Closure $switcher;

	/** @var array<string,mixed>|null Persisted::WPML_STRING_NAMES, read once: context => name => text */
	private ?array $names = null;

	/** @var array<string,string|null> this request's answers by name: group, registered text, language => translation */
	private array $by_name = array();

	/**
	 * @param callable(string,string):void|null   $define defines a constant (injectable for the unit tests)
	 * @param callable(string,string):string|null $text   the text door, zero_lingua_text() by default (injectable for the unit tests)
	 * @param callable(array<string,mixed>):string|null $switcher the language switcher's renderer, Frontend\Switcher::render();
	 *                                                  none, and `wpml_add_language_selector` prints nothing
	 * @param callable(string,string):void|null   $register register-only door, CodeStrings::registerText() by default
	 */
	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context,
		private readonly LanguageSwitch $switch,
		private readonly IdAliases $aliases,
		?callable $define = null,
		?callable $text = null,
		?callable $switcher = null,
		private readonly ?Availability $availability = null,
		?callable $register = null
	) {
		$this->switcher = null !== $switcher ? \Closure::fromCallable( $switcher ) : null;
		$this->text     = null !== $text
			? \Closure::fromCallable( $text )
			: static fn( string $value, string $group ): string => ( function_exists( 'zero_lingua_text' ) ? zero_lingua_text( $value, $group ) : $value );
		$this->register = null !== $register
			? \Closure::fromCallable( $register )
			: ( null !== $text
				? static function ( string $value, string $group ) use ( $text ): void {
					$text( $value, $group );
				}
				: static function ( string $value, string $group ): void {
					\ZeroLingua\Frontend\CodeStrings::published()?->registerText( $value, $group );
				} );
		$this->define = null !== $define
			? \Closure::fromCallable( $define )
			: static function ( string $name, string $value ): void {
				if ( ! defined( $name ) ) {
					define( $name, $value );
				}
			};
	}

	public static function enabled(): bool {
		return (bool) get_option( Persisted::WPML_BRIDGE );
	}

	public function register(): void {
		add_filter( 'wpml_current_language', array( $this, 'currentLanguage' ), 10, 1 );
		add_filter( 'wpml_default_language', array( $this, 'defaultLanguage' ), 10, 1 );
		add_filter( 'wpml_active_languages', array( $this, 'activeLanguages' ), 10, 2 );
		add_filter( 'wpml_object_id', array( $this, 'objectId' ), 10, 4 );
		add_filter( 'wpml_element_trid', array( $this, 'elementTrid' ), 10, 3 );
		add_filter( 'wpml_get_element_translations', array( $this, 'elementTranslations' ), 10, 3 );
		add_filter( 'wpml_translate_single_string', array( $this, 'translateSingleString' ), 10, 4 );
		add_action( 'wpml_register_single_string', array( $this, 'registerSingleString' ), 10, 3 );
		add_action( 'wpml_switch_language', array( $this, 'switchLanguage' ), 10, 1 );
		add_action( 'wpml_clear_string_translation_cache', array( $this, 'clearStringCache' ) );
		add_action( 'wpml_add_language_selector', array( $this, 'languageSelector' ) );
		add_action( 'woocommerce_before_order_object_save', array( $this, 'mirrorOrderLanguage' ), 20, 1 );
		// After Router::primeLanguage() (plugins_loaded 20): the value is the request's.
		add_action( 'plugins_loaded', array( $this, 'defineConstants' ), 21 );
		self::defineFunctions();
	}

	// ------------------------------------------------------------- languages ==

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public function currentLanguage( $value = null ) {
		return $this->context->code();
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public function defaultLanguage( $value = null ) {
		$raw = $this->registry->default()['code'] ?? $value;
		return is_scalar( $raw ) ? (string) $raw : '';
	}

	/**
	 * WPML's shape: code => id, active, native_name, missing, translated_name,
	 * language_code, default_locale, url.
	 *
	 * @param mixed $value
	 * @param mixed $args
	 * @return array<string,array<string,mixed>>
	 */
	public function activeLanguages( $value = null, $args = null ): array {
		$out     = array();
		$current = $this->context->code();
		$parsed  = is_array( $args ) ? $args : ( ( is_string( $args ) || is_object( $args ) ) && function_exists( 'wp_parse_args' ) ? wp_parse_args( $args ) : array() );
		$skip    = ! empty( $parsed['skip_missing'] );
		$post_id = function_exists( 'get_queried_object_id' ) && function_exists( 'is_singular' ) && is_singular() ? (int) get_queried_object_id() : 0;
		$term    = 0 === $post_id && function_exists( 'get_queried_object' ) && ( ( function_exists( 'is_category' ) && is_category() ) || ( function_exists( 'is_tag' ) && is_tag() ) || ( function_exists( 'is_tax' ) && is_tax() ) ) ? get_queried_object() : null;
		$term_id = $term instanceof \WP_Term ? (int) $term->term_id : 0;
		foreach ( $this->registry->enabled() as $i => $lang ) {
			$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			if ( empty( $lang['default'] ) && ! $this->registry->isLive( $code ) ) {
				continue;
			}
			$missing = null !== $this->availability
				&& ( ( $post_id > 0 && ! $this->availability->serves( $post_id, $code, PostAbsent::POST ) )
					|| ( $term_id > 0 && ! $this->availability->serves( $term_id, $code, PostAbsent::TERM ) ) );
			if ( $missing && $skip ) {
				continue;
			}
			$home         = $this->registry->servesBare( $lang ) ? HomeUrl::root() : \ZeroLingua\Routing\LocalizedUrl::withPrefix( $lang, '' );
			$url          = $missing ? $home : ( $post_id > 0 && function_exists( 'zero_lingua_permalink' ) ? zero_lingua_permalink( $post_id, $code ) : null );
			$native       = is_scalar( $lang['native_name'] ?? null ) ? (string) $lang['native_name'] : $code;
			$locale       = is_scalar( $lang['locale'] ?? null ) ? (string) $lang['locale'] : $code;
			$out[ $code ] = array(
				'id'              => $i + 1,
				'active'          => $code === $current ? 1 : 0,
				'native_name'     => $native,
				'missing'         => $missing ? 1 : 0,
				'translated_name' => $native,
				'language_code'   => $code,
				'default_locale'  => $locale,
				'url'             => $url ?? ( $post_id > 0 ? (string) get_permalink( $post_id ) : $home ),
			);
		}
		return $out;
	}

	// ------------------------------------------------------------------- ids ==

	/**
	 * Every language's «translation» of a post or term is its canonical id.
	 *
	 * @param mixed $element_id
	 * @param mixed $element_type
	 * @param mixed $return_original
	 * @param mixed $lang
	 * @return mixed
	 */
	public function objectId( $element_id, $element_type = 'post', $return_original = false, $lang = null ) {
		if ( ! is_numeric( $element_id ) || (int) $element_id <= 0 ) {
			return $element_id;
		}
		return $this->aliases->canonical( self::kindOf( is_scalar( $element_type ) ? (string) $element_type : '' ), (int) $element_id );
	}

	/**
	 * @param mixed $value
	 * @param mixed $element_id
	 * @param mixed $element_type
	 * @return mixed
	 */
	public function elementTrid( $value, $element_id = 0, $element_type = 'post_post' ) {
		if ( ! is_numeric( $element_id ) || (int) $element_id <= 0 ) {
			return $value;
		}
		return $this->aliases->canonical( self::kindOf( is_scalar( $element_type ) ? (string) $element_type : '' ), (int) $element_id );
	}

	/**
	 * One object per enabled language, all naming the canonical id; the default language
	 * is the original.
	 *
	 * @param mixed $value
	 * @param mixed $trid
	 * @param mixed $element_type
	 * @return mixed
	 */
	public function elementTranslations( $value, $trid = 0, $element_type = 'post_post' ) {
		if ( ! is_numeric( $trid ) || (int) $trid <= 0 ) {
			return $value;
		}
		$raw_default = $this->registry->default()['code'] ?? '';
		$default     = is_scalar( $raw_default ) ? (string) $raw_default : '';
		$type_str    = is_scalar( $element_type ) ? (string) $element_type : '';
		$out         = array();
		foreach ( $this->registry->enabled() as $lang ) {
			$code         = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			$out[ $code ] = (object) array(
				'translation_id'       => (int) $trid,
				'language_code'        => $code,
				'element_id'           => (int) $trid,
				'source_language_code' => $code === $default ? null : $default,
				'element_type'         => $type_str,
				'original'             => $code === $default ? 1 : 0,
				'trid'                 => (int) $trid,
			);
		}
		return $out;
	}

	// --------------------------------------------------------------- strings ==

	/**
	 * @param mixed $value
	 * @param mixed $context
	 * @param mixed $name
	 * @param mixed $lang
	 * @return mixed
	 */
	public function translateSingleString( $value, $context = '', $name = '', $lang = null ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		$group = is_string( $context ) ? $context : '';
		$other = is_string( $lang ) && '' !== $lang && $lang !== $this->context->code();
		// A name WPML registered stands for the text it registered: WPML finds a string by context
		// and name, so code passing an older text still gets that string's translation. With no
		// translation of the registered text in the language, the caller's text is served.
		// Each answer is computed once per request.
		$group_names = $this->names()[ $group ] ?? null;
		$registered  = is_string( $name ) && is_array( $group_names ) ? ( $group_names[ $name ] ?? null ) : null;
		if ( is_string( $registered ) && $registered !== $value && function_exists( 'zero_lingua_get_translation' ) ) {
			$code  = $other ? (string) $lang : $this->context->code();
			$key   = $group . "\0" . $registered . "\0" . $code;
			$found = array_key_exists( $key, $this->by_name ) ? $this->by_name[ $key ] : ( $this->by_name[ $key ] = zero_lingua_get_translation( $registered, $code, $group ) );
			if ( null !== $found ) {
				return $found;
			}
		}
		if ( $other ) {
			// In another language: the group's own row (WPML's context is the group), asked
			// without registering — as zero_lingua_text() would serve it in that language.
			return function_exists( 'zero_lingua_get_translation' ) ? ( zero_lingua_get_translation( $value, (string) $lang, $group ) ?? $value ) : $value;
		}
		return ( $this->text )( $value, $group );
	}

	/**
	 * @param mixed $context
	 * @param mixed $name
	 * @param mixed $value
	 */
	public function registerSingleString( $context = '', $name = '', $value = '' ): void {
		if ( ! is_string( $value ) || '' === $value ) {
			return;
		}
		$group = is_string( $context ) ? $context : '';
		( $this->register )( $value, $group );
		// A name WPML registered, registered now with another text, is that text's from here on: WPML
		// stores it and stops serving the old one's translations (they «need update»).
		$names       = $this->names();
		$group_names = is_array( $names[ $group ] ?? null ) ? $names[ $group ] : null;
		$known       = is_string( $name ) && is_array( $group_names ) ? ( $group_names[ $name ] ?? null ) : null;
		if ( is_string( $name ) && is_array( $group_names ) && is_string( $known ) && $known !== $value ) {
			$group_names[ $name ] = $value;
			$names[ $group ]      = $group_names;
			$this->names          = $names;
			update_option( Persisted::WPML_STRING_NAMES, $this->names, true );
		}
	}

	/** @return array<string,mixed> Persisted::WPML_STRING_NAMES, context => name => text: autoloaded, so a site that imported none asks nothing */
	private function names(): array {
		return $this->names ??= array_key_exists( Persisted::WPML_STRING_NAMES, wp_load_alloptions() ) ? (array) get_option( Persisted::WPML_STRING_NAMES ) : array();
	}

	// ------------------------------------------------------------- switching ==

	/**
	 * A code switches; `null` (or an empty value) undoes every switch the bridge made.
	 *
	 * @param mixed $lang
	 */
	public function switchLanguage( $lang = null ): void {
		if ( ! is_string( $lang ) || '' === $lang || 'all' === $lang ) {
			while ( $this->switched > 0 ) {
				$this->switch->back();
				--$this->switched;
			}
			return;
		}
		if ( $this->switch->to( $lang ) ) {
			++$this->switched;
		}
	}

	// -------------------------------------------------------------- switcher ==

	/**
	 * `do_action( 'wpml_add_language_selector' )` prints the language switcher — Zerø Lingua's, drawn the way
	 * WPML's own settings for that action drew WPML's.
	 */
	public function languageSelector(): void {
		if ( null === $this->switcher ) {
			return;
		}
		echo ( $this->switcher )( self::wpmlSelectorOptions() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Switcher::render() escapes every value it prints.
	}

	/**
	 * WPML's settings for its switcher action, as the switcher's options — for the bridge and for the import that
	 * replaces WPML's switchers (Wpml\Switchers). [] when WPML left nothing: the switcher's own defaults.
	 *
	 * @return array{style?:string,show_flags?:bool,show_names?:bool,hide_active?:bool}
	 */
	public static function wpmlSelectorOptions(): array {
		return self::selectorOptionsFrom( self::wpmlSelectorSlot() );
	}

	/**
	 * WPML's settings for that action — the `shortcode_actions` slot of its switcher option, as its own
	 * properties.
	 *
	 * @return array<string,mixed>
	 */
	private static function wpmlSelectorSlot(): array {
		$option = get_option( self::SWITCHER_OPTION );
		$slot   = is_array( $option ) ? ( $option['statics']['shortcode_actions'] ?? null ) : null;
		if ( ! is_object( $slot ) && ! is_array( $slot ) ) {
			return array();
		}
		foreach ( (array) $slot as $key => $value ) {
			if ( is_array( $value ) && str_ends_with( (string) $key, 'properties' ) && isset( $value['template'] ) ) {
				return $value;
			}
		}
		return is_array( $slot ) && isset( $slot['template'] ) ? $slot : array();
	}

	/**
	 * WPML's slot settings → the switcher's options. Pure, unit-tested; an empty slot gets the defaults.
	 *
	 * @param array<string,mixed> $slot
	 * @return array{style?:string,show_flags?:bool,show_names?:bool,hide_active?:bool}
	 */
	public static function selectorOptionsFrom( array $slot ): array {
		if ( array() === $slot ) {
			return array();
		}
		$template = is_scalar( $slot['template'] ?? null ) ? (string) $slot['template'] : '';
		$dropdown = str_contains( $template, 'dropdown' );
		$flags    = ! empty( $slot['display_flags'] );
		$names    = ! empty( $slot['display_names_in_native_lang'] ) || ! empty( $slot['display_names_in_current_lang'] );
		return array(
			'style'       => $dropdown ? 'dropdown' : 'list',
			'show_flags'  => $flags,
			'show_names'  => $names || ! $flags,
			'hide_active' => ! $dropdown && empty( $slot['display_link_for_current_lang'] ),
		);
	}

	// ---------------------------------------------------------------- orders ==

	/**
	 * `wpml_language` follows `_zl_language` on every order save, so exports and
	 * automations that read WPML's key read the same value.
	 *
	 * @param mixed $order
	 */
	public function mirrorOrderLanguage( $order ): void {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) || ! method_exists( $order, 'update_meta_data' ) ) {
			return;
		}
		$lang = $order->get_meta( WooEmails::META );
		if ( is_string( $lang ) && '' !== $lang && $order->get_meta( self::ORDER_META ) !== $lang ) {
			$order->update_meta_data( self::ORDER_META, $lang );
		}
	}

	/** WPML's string cache: there is none to clear here, and asking must not fail. */
	public function clearStringCache(): void {
	}

	// ----------------------------------------------------- names defined once ==

	public function defineConstants(): void {
		( $this->define )( 'ICL_LANGUAGE_CODE', $this->context->code() );
	}

	/** icl_t() and icl_register_string(), when nothing else defined them. */
	private static function defineFunctions(): void {
		require_once __DIR__ . '/wpml-functions.php';
	}

	private static function kindOf( string $element_type ): string {
		$type = preg_replace( '/^(post|tax)_/', '', $element_type );
		if ( str_starts_with( $element_type, 'tax_' ) || ( function_exists( 'taxonomy_exists' ) && taxonomy_exists( (string) $type ) ) || in_array( $type, array( 'category', 'post_tag', 'product_cat', 'product_tag' ), true ) ) {
			return IdAliases::TERM;
		}
		return IdAliases::POST;
	}
}
