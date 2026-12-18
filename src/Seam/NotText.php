<?php
/**
 * WHAT THE HTML SEAM NEVER TAKES FOR TEXT, beyond the Extractor's own rules.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

final class NotText {

	/** Universal technical session / CSRF cookie names that are never prose. */
	private const TECHNICAL_COOKIES = array(
		'PHPSESSID'    => true,
		'JSESSIONID'   => true,
		'ASPSESSIONID' => true,
		'CFID'         => true,
		'CFTOKEN'      => true,
		'XSRF-TOKEN'   => true,
		'CSRF-TOKEN'   => true,
	);

	/** A host name or a technical identifier (cookie banners list domains and cookie names), which nobody translates. */
	public static function isMachineName( string $text ): bool {
		$text = trim( $text );
		if ( '' === $text ) {
			return false;
		}
		if ( isset( self::TECHNICAL_COOKIES[ $text ] ) ) {
			return true;
		}
		return 1 === preg_match( '/^[a-z0-9][a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,24}$/', $text )
			|| ( 1 === preg_match( '/^[A-Za-z0-9*.-]*_[A-Za-z0-9_*.-]*$/', $text ) && 1 === preg_match( '/[A-Za-z]/', $text ) )
			|| 1 === preg_match( '/^[A-Za-z0-9._-]*[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}[A-Za-z0-9._-]*$/i', $text )
			|| ( 1 === preg_match( '/^(?:[A-Za-z0-9._-]+[-_.]\*[A-Za-z0-9._*-]*|\*[-_.][A-Za-z0-9._-]+)$/', $text ) && 1 === preg_match( '/[A-Za-z]/', $text ) )
			|| 1 === preg_match( '/^[a-z]{2,}[A-Z][A-Za-z0-9]*$/', $text );
	}
}
