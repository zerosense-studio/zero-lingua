<?php
/**
 * Shared REST `lang` validate_callback: an unknown code is a 400 before any handler runs or any row is
 * written.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Lang\Registry;

trait ValidatesLang {

	/** Memoized so validation doesn't build a fresh Registry on every param check. */
	private ?Registry $validates_lang_registry = null;

	/**
	 * @param mixed $value
	 */
	public function validateLang( $value ): bool {
		// Core calls this with the raw value, before the arg's `type` is checked: an
		// array (`lang[]=es`) is no language, and must not reach the string cast.
		if ( ! is_scalar( $value ) ) {
			return false;
		}
		$lang = sanitize_key( (string) $value );
		if ( '' === $lang ) {
			return true;
		}
		if ( null === $this->validates_lang_registry ) {
			$this->validates_lang_registry = new Registry();
		}
		return $this->validates_lang_registry->isEnabled( $lang );
	}
}
