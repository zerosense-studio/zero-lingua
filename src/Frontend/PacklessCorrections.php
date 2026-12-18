<?php
/**
 * The corrections of a domain WordPress has no language pack for (TextGate::preLoad()): the NOOP with one
 * `isset` in front, since a compiled file would cost a lookup on every gettext call.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

final class PacklessCorrections extends \NOOP_Translations {

	/**
	 * @param array<string,string> $corrections core's entry key («context\4msgid», or the
	 *                                          msgid) => the correction, forms joined by NUL
	 */
	public function __construct( private readonly array $corrections ) {}

	/**
	 * @param string      $singular
	 * @param string|null $context
	 * @return string
	 */
	public function translate( $singular, $context = null ) {
		$key = null === $context || '' === $context ? $singular : $context . "\4" . $singular;
		if ( ! isset( $this->corrections[ $key ] ) ) {
			return $singular;
		}
		return explode( "\0", $this->corrections[ $key ], 2 )[0];
	}

	/**
	 * @param string      $singular
	 * @param string      $plural
	 * @param int         $count
	 * @param string|null $context
	 * @return string
	 */
	public function translate_plural( $singular, $plural, $count, $context = null ) {
		$key = null === $context || '' === $context ? $singular : $context . "\4" . $singular;
		if ( ! isset( $this->corrections[ $key ] ) ) {
			return 1 === (int) $count ? $singular : $plural;
		}
		$forms = explode( "\0", $this->corrections[ $key ] );
		return $forms[ 1 === (int) $count ? 0 : 1 ] ?? $forms[0];
	}
}
