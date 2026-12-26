<?php
/**
 * Core's per-block CSS cache, kept per locale on translated views.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Context;

final class BlockStylesByLocale {

	/** Core's transient (wp_add_global_styles_for_blocks()). */
	public const TRANSIENT = 'wp_styles_for_blocks';

	public function __construct( private readonly Context $context ) {}

	public function register(): void {
		add_filter( 'pre_transient_' . self::TRANSIENT, array( $this, 'read' ) );
		add_filter( 'pre_set_transient_' . self::TRANSIENT, array( $this, 'keep' ) );
		// Without a persistent object cache set_transient() is update_option(): the shared
		// row is spared — handed back its old value, core writes nothing.
		add_filter( 'pre_update_option__transient_' . self::TRANSIENT, array( $this, 'spare' ), 10, 2 );
	}

	/** The row a locale's copy lives in. */
	public static function optionFor( string $locale ): string {
		return Persisted::BLOCK_STYLES_STEM . strtolower( (string) preg_replace( '/[^A-Za-z0-9_]/', '', $locale ) );
	}

	/** This request's row, or '' when it is not a translated front-end view. */
	public function option(): string {
		return $this->context->translating() && ! is_admin() ? self::optionFor( (string) get_locale() ) : '';
	}

	/**
	 * @param mixed $pre
	 * @return mixed This locale's copy; an empty one core reads as a miss; or $pre untouched.
	 */
	public function read( $pre ) {
		$option = $this->option();
		if ( false !== $pre || '' === $option ) {
			return $pre;
		}
		$pack_key = 'styles-' . substr( $option, strlen( Persisted::BLOCK_STYLES_STEM ) );
		$copy     = \ZeroLingua\Store\ServingPack::readRaw( $pack_key );
		if ( is_array( $copy ) && isset( $copy['hash'], $copy['blocks'] ) && is_array( $copy['blocks'] ) ) {
			return $copy;
		}
		$copy = get_option( $option, null );
		// Core reads `hash` and `blocks` off whatever it is handed: a row that is not
		// that shape is no copy, and an empty hash never matches, so it recomputes.
		if ( is_array( $copy ) && isset( $copy['hash'], $copy['blocks'] ) && is_array( $copy['blocks'] ) ) {
			\ZeroLingua\Store\ServingPack::writeRaw( $pack_key, $copy );
			return $copy;
		}
		return array( 'hash' => '', 'blocks' => array() );
	}

	/**
	 * @param mixed $value What core is about to cache.
	 * @return mixed The same value, for core's own write (spared below, or its object cache).
	 */
	public function keep( $value ) {
		$option = $this->option();
		if ( '' !== $option && is_array( $value ) ) {
			$pack_key = 'styles-' . substr( $option, strlen( Persisted::BLOCK_STYLES_STEM ) );
			if ( ! \ZeroLingua\Store\ServingPack::writeRaw( $pack_key, $value ) ) {
				update_option( $option, $value, false );
			}
		}
		return $value;
	}

	/**
	 * @param mixed $value
	 * @param mixed $old_value
	 * @return mixed The shared row's old value on a translated view — nothing written.
	 */
	public function spare( $value, $old_value ) {
		return '' === $this->option() ? $value : $old_value;
	}
}
