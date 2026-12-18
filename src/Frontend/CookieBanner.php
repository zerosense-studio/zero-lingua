<?php
/**
 * SureCookie's consent banner, in the visitor's language (L3827). The host names its own frontier: its
 * TRANSLATABLE_KEYS are read live, so a new key turns the drift gate red.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Lang\Context;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Resolver;

final class CookieBanner {

	/** The class whose constant IS our frontier. */
	private const HOST_FRONTIER = '\\SureCookie\\Inc\\Integrations\\Multilingual\\Init';

	/** The payload key holding the categories, each with a name and a description. */
	private const CATEGORIES = 'cookie_categories';

	/** The category members that are prose. Their own filter translates exactly these two. */
	private const CATEGORY_FIELDS = array( 'name', 'description' );

	/** The payload key holding the Blocked Content UI copy (SureCookie ≥ 1.4). */
	private const PLACEHOLDER = 'placeholder';

	/** The placeholder members an admin types. `description` carries a `{service}` token; the Hasher keeps it whole. */
	private const PLACEHOLDER_FIELDS = array( 'description', 'button' );

	/**
	 * The option those settings are STORED in. A literal, not their define (an absent
	 * define would need this literal as fallback anyway); the banner check pins the two
	 * together.
	 */
	public const OPTION = 'surecookie_settings';

	/**
	 * The same two strings as PLACEHOLDER_FIELDS under their OPTION names: the host renames
	 * them on the way to its JS, so a walk knowing one spelling cannot find the other.
	 */
	private const SETTING_KEYS = array( 'placeholder_description', 'placeholder_button_text' );

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	/** Registered only where SureCookie is loaded (Plugin::boot() checks SURECOOKIE_VERSION). */
	public function register(): void {
		add_filter( 'surecookie_frontend_localize_data', array( $this, 'filter' ) );
		add_filter( 'option_' . self::OPTION, array( $this, 'serverSide' ) );
	}

	/**
	 * THE KEYS, ASKED OF THE HOST. Falls back to an empty list, never a copy of theirs:
	 * a hard-coded list would keep working silently while theirs moved.
	 *
	 * @return string[]
	 */
	public static function keys(): array {
		$class = self::HOST_FRONTIER;
		if ( ! class_exists( $class ) || ! defined( $class . '::TRANSLATABLE_KEYS' ) ) {
			return array();
		}
		$keys = constant( $class . '::TRANSLATABLE_KEYS' );
		return is_array( $keys ) ? array_values( array_filter( $keys, 'is_string' ) ) : array();
	}

	/**
	 * ONE QUESTION FOR THE WHOLE BANNER in the default language: the walk gathers every
	 * value's unit in payload order and collect() asks the memory once at the end.
	 *
	 * @param mixed $data The whole frontend payload.
	 * @return mixed
	 */
	public function filter( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		$default = $this->context->isDefault();
		$units   = array();
		foreach ( self::keys() as $key ) {
			if ( ! isset( $data[ $key ] ) || ! is_string( $data[ $key ] ) || '' === trim( $data[ $key ] ) ) {
				continue;
			}
			$data[ $key ] = $this->one( $data[ $key ], $default, $units );
		}
		if ( isset( $data[ self::CATEGORIES ] ) && is_array( $data[ self::CATEGORIES ] ) ) {
			foreach ( $data[ self::CATEGORIES ] as $i => $category ) {
				if ( ! is_array( $category ) ) {
					continue;
				}
				foreach ( self::CATEGORY_FIELDS as $field ) {
					if ( ! isset( $category[ $field ] ) || ! is_string( $category[ $field ] ) || '' === trim( $category[ $field ] ) ) {
						continue;
					}
					$data[ self::CATEGORIES ][ $i ][ $field ] = $this->one( $category[ $field ], $default, $units );
				}
			}
		}
		if ( isset( $data[ self::PLACEHOLDER ] ) && is_array( $data[ self::PLACEHOLDER ] ) ) {
			foreach ( self::PLACEHOLDER_FIELDS as $field ) {
				$value = $data[ self::PLACEHOLDER ][ $field ] ?? null;
				if ( ! is_string( $value ) || '' === trim( $value ) ) {
					continue;
				}
				$data[ self::PLACEHOLDER ][ $field ] = $this->one( $value, $default, $units );
			}
		}
		$this->collect( $units );
		return $data;
	}

	/**
	 * THE SHIM, deleted the day `Translation_Filter::translate_string()` carries an apply_filters()
	 * (docs/archive/ASK-SURECOOKIE-2026-09-07.txt; absent in 1.5.0, L13441).
	 *
	 * @param mixed $settings The stored option.
	 * @return mixed
	 */
	public function serverSide( $settings ) {
		if ( ! is_array( $settings ) || ! $this->context->translating() ) {
			return $settings;
		}
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $settings;
		}
			// The host's frontier governs here too: an undeclared key is not rewritten, and
			// an empty list (their class gone) disarms the shim.
		$declared = self::keys();
		foreach ( self::SETTING_KEYS as $key ) {
			if ( ! in_array( $key, $declared, true ) ) {
				continue;
			}
			$value = $settings[ $key ] ?? null;
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				continue;
			}
			$translated = $this->resolver->translateText( $value, $this->context->code() );
			if ( null !== $translated ) {
				$settings[ $key ] = $translated;
			}
		}
		return $settings;
	}

	/**
	 * Note it for collection (default language) or serve its translation (any other). Both halves share this
	 * function because they must share the STRING: the value collected and the value looked up must hash the same.
	 *
	 * @param array<string,string> $units hash => skeleton of the values noted so far, first one kept.
	 */
	private function one( string $value, bool $default, array &$units ): string {
		if ( ! $default ) {
			$translated = $this->resolver->translateText( $value, $this->context->code() );
			return ( null === $translated ) ? $value : $translated;
		}
		$unit = $this->extractor->unit( $value );
		if ( null !== $unit ) {
			$units[ (string) $unit['hash'] ] ??= (string) $unit['skeleton'];
		}
		return $value;
	}

	/**
	 * Write what the banner's values still lack, asked once for all of them. `unstamped()` rather than «does a row
	 * exist»: an absence reads as a fact and loses the is_global latch and the producers OR.
	 *
	 * @param array<string,string> $units hash => skeleton.
	 */
	private function collect( array $units ): void {
		foreach ( $this->tm->sources()->unstamped( array_map( 'strval', array_keys( $units ) ), Producer::COOKIE ) as $todo ) {
			$this->tm->sources()->upsertSource( $todo, $units[ $todo ], true, Producer::COOKIE );
		}
	}
}
