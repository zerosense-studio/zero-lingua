<?php
/**
 * WPML's two string functions, answered by Zerø Lingua (Compat\WpmlBridge). Loaded only by the bridge, and
 * only once it is switched on. Each is declared only if nothing declared it first.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'icl_t' ) ) {
	/**
	 * WPML's `icl_t( $context, $name, $value )`: the value in the current language, with
	 * WPML's context as the string's group — the bridge's `wpml_translate_single_string`, by
	 * name first (WpmlBridge::translateSingleString()).
	 *
	 * @param mixed $context
	 * @param mixed $name
	 * @param mixed $value
	 * @return mixed
	 */
	function icl_t( $context, $name, $value = '' ) {
		return apply_filters( 'wpml_translate_single_string', $value, $context, $name );
	}
}

if ( ! function_exists( 'icl_register_string' ) ) {
	/**
	 * WPML's `icl_register_string( $context, $name, $value )`: make the string known — the
	 * bridge's `wpml_register_single_string`.
	 *
	 * @param mixed $context
	 * @param mixed $name
	 * @param mixed $value
	 */
	function icl_register_string( $context, $name, $value = '' ): void {
		do_action( 'wpml_register_single_string', $context, $name, $value );
	}
}
