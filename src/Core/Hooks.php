<?php
/**
 * Public hook dispatcher: every public filter and action fires under its canonical `zero_lingua/…` name
 * (documented in docs/HOOKS.md).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

final class Hooks {

	/**
	 * Apply a public filter under its canonical `zero_lingua/…` name.
	 *
	 * @param string $hook  The canonical, slash-separated name.
	 * @param mixed  $value The value being filtered.
	 * @param mixed  ...$args Extra arguments passed to listeners.
	 * @return mixed
	 */
	public static function filter( string $hook, mixed $value, mixed ...$args ): mixed {
		if ( '' === $hook ) {
			return $value;
		}
		return apply_filters( $hook, $value, ...$args );
	}

	/**
	 * Is anybody listening on this canonical `zero_lingua/…` hook?
	 *
	 * @param string $hook The canonical, slash-separated name.
	 */
	public static function has( string $hook ): bool {
		return false !== has_filter( $hook );
	}

	/**
	 * Fire a public action under its canonical `zero_lingua/…` name.
	 *
	 * @param string $hook The canonical, slash-separated name.
	 * @param mixed  ...$args Arguments passed to listeners.
	 */
	public static function action( string $hook, mixed ...$args ): void {
		if ( '' === $hook ) {
			return;
		}
		do_action( $hook, ...$args );
	}
}
