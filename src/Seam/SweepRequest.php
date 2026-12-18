<?php
/**
 * The sweep's own page request: not a visit (the seam stands down, so swept rows do not come straight back),
 * and the moment the page says which printf templates it printed through gettext.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

use ZeroLingua\Core\Persisted;

final class SweepRequest {

	/** The header the sweep sends: `<secret>.<16-hex request id>`. */
	public const HEADER = 'X-Zero-Lingua-Sweep';

	/** Query flag for background `_zl_printed` measurement (PrintedSweep): seam off, no gettext transient. */
	public const MEASURE_ARG = 'zl_measure';

	/** The same header as PHP sees it. */
	private const SERVER_KEY = 'HTTP_X_ZERO_LINGUA_SWEEP';

	/** The secret. */
	public const TOKEN = Persisted::SEAM_SWEEP_TOKEN;

	/** What one request recorded, by request id. */
	public const LEARNED = Persisted::SEAM_SWEEP_LEARNED;

	private static bool $asked = false;

	private static ?string $id = null;

	/** @var array<string,true> the templates this request printed */
	private static array $seen = array();

	/** Hook the recorder when this request is the sweep's. Called once at boot. */
	public static function boot(): void {
		if ( ! isset( $_SERVER[ self::SERVER_KEY ] ) || null === self::current() || self::measuring() ) {
			return;
		}
		add_filter( 'gettext', array( self::class, 'onGettext' ), PHP_INT_MAX, 2 );
		add_filter( 'gettext_with_context', array( self::class, 'onGettext' ), PHP_INT_MAX, 2 );
		add_filter( 'ngettext', array( self::class, 'onNgettext' ), PHP_INT_MAX, 3 );
		add_filter( 'ngettext_with_context', array( self::class, 'onNgettext' ), PHP_INT_MAX, 3 );
		add_action( 'shutdown', array( self::class, 'store' ), 0 );
	}

	/** Whether this request is a verified background measure of `_zl_printed` (PrintedSweep). */
	public static function measuring(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence only; current() verifies the secret header.
		return isset( $_GET[ self::MEASURE_ARG ] ) && null !== self::current();
	}

	/** The request id when this request is the sweep's, else null. */
	public static function current(): ?string {
		if ( self::$asked ) {
			return self::$id;
		}
		self::$asked = true;
		$raw         = isset( $_SERVER[ self::SERVER_KEY ] ) ? (string) $_SERVER[ self::SERVER_KEY ] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared, never output or stored.
		$parts       = explode( '.', $raw, 2 );
		if ( 2 !== count( $parts ) || 1 !== preg_match( '/^[a-f0-9]{16}$/', $parts[1] ) ) {
			return null;
		}
		$token = get_option( self::TOKEN );
		if ( ! is_string( $token ) || '' === $token || ! hash_equals( $token, $parts[0] ) ) {
			return null;
		}
		self::$id = $parts[1];
		return self::$id;
	}

	/** The header value for a request the sweep is about to make. */
	public static function header( string $id ): string {
		$token = get_option( self::TOKEN );
		if ( ! is_string( $token ) || '' === $token ) {
			$token = bin2hex( random_bytes( 16 ) );
			update_option( self::TOKEN, $token, false );
		}
		return $token . '.' . $id;
	}

	/**
	 * @param mixed $translation
	 * @param mixed $text
	 * @return mixed
	 */
	public static function onGettext( $translation, $text ) {
		self::note( $text );
		self::note( $translation );
		return $translation;
	}

	/**
	 * @param mixed $translation
	 * @param mixed $single
	 * @param mixed $plural
	 * @return mixed
	 */
	public static function onNgettext( $translation, $single, $plural ) {
		self::note( $single );
		self::note( $plural );
		self::note( $translation );
		return $translation;
	}

	/** @param mixed $text */
	private static function note( $text ): void {
		if ( is_string( $text ) && str_contains( $text, '%' ) && strlen( $text ) < 500 ) {
			self::$seen[ $text ] = true;
		}
	}

	/** Hand what this request printed to the sweep. */
	public static function store(): void {
		if ( null !== self::$id ) {
			set_transient( self::LEARNED . self::$id, array_keys( self::$seen ), 10 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * What request $id recorded, once: read and deleted.
	 *
	 * @return list<string>
	 */
	public static function learned( string $id ): array {
		$list = get_transient( self::LEARNED . $id );
		delete_transient( self::LEARNED . $id );
		return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : array();
	}
}
