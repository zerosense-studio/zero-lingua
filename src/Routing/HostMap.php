<?php
/**
 * Dedicated host (`host[:port]`) per language alongside path prefixes (`zl_lang_hosts`, 0 SQL).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Registry;

final class HostMap {

	public const OPTION = Persisted::LANG_HOSTS;

	private static ?int $loaded_blog = null;
	/** @var array<string,string> cached roots (canonical default and host-replaced). */
	private static array $roots = array();
	/** @var array<string,string> code => normalized host[:port] */
	private static array $map = array();
	/** @var array<string,string> normalized host[:port] => code */
	private static array $by_host = array();

	/**
	 * Configured language hosts: code => lowercase `host[:port]`. Zero SQL when empty or autoloaded.
	 *
	 * @return array<string,string>
	 */
	public static function all(): array {
		$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( self::$loaded_blog === $blog ) {
			return self::$map;
		}
		if ( function_exists( 'add_action' ) ) {
			foreach ( array( 'update_option_' . self::OPTION, 'add_option_' . self::OPTION, 'delete_option_' . self::OPTION, 'switch_blog' ) as $hook ) {
				add_action( $hook, array( self::class, 'forget' ), 10, 0 );
			}
		}
		self::$loaded_blog = $blog;
		self::$map         = array();
		self::$by_host     = array();
		$all               = function_exists( 'wp_load_alloptions' ) ? wp_load_alloptions() : array();
		if ( ! is_array( $all ) || ! array_key_exists( self::OPTION, $all ) ) {
			return self::$map;
		}
		$raw = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : $all[ self::OPTION ];
		list( self::$map, self::$by_host ) = self::sanitizeMap( $raw );
		return self::$map;
	}

	public static function hasAny(): bool {
		return array() !== self::all();
	}

	/** Dedicated `host[:port]` for $code, or null when $code uses path-prefix / bare routing. */
	public static function hostFor( string $code ): ?string {
		return '' === $code ? null : ( self::all()[ $code ] ?? null );
	}

	/** Language code mapped to $authority (`host[:port]`), case-insensitive, or null. */
	public static function codeForHost( string $authority ): ?string {
		if ( '' === $authority || ! self::hasAny() ) {
			return null;
		}
		$clean = self::sanitizeHost( $authority );
		return '' === $clean ? null : ( self::$by_host[ $clean ] ?? null );
	}

	/** Language code mapped to $url's host[:port], or null. */
	public static function codeForUrl( string $url ): ?string {
		return self::hasAny() ? self::codeForHost( self::authorityOfUrl( $url ) ) : null;
	}

	/** Does $url's host[:port] match any configured language host in this map? */
	public static function ownsUrl( string $url ): bool {
		return null !== self::codeForUrl( $url );
	}

	/** Current HTTP request's `host[:port]` from `$_SERVER['HTTP_HOST']`, normalized, or ''. */
	public static function requestAuthority(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized by sanitizeHost() and compared only against configured hosts.
		$raw = trim( (string) ( $_SERVER['HTTP_HOST'] ?? '' ) );
		if ( '' === $raw ) {
			return '';
		}
		$scheme = ( function_exists( 'is_ssl' ) && is_ssl() ) ? 'https://' : 'http://';
		return self::sanitizeHost( $scheme . explode( '/', $raw, 2 )[0] );
	}

	/**
	 * Dedicated host of the default language ONLY when it differs from HomeUrl::root()'s authority.
	 * Null when the default serves on HomeUrl::root() as usual.
	 */
	public static function defaultHostMove( string $default_code ): ?string {
		$host = self::hostFor( $default_code );
		if ( null === $host ) {
			return null;
		}
		return $host !== self::authorityOfUrl( HomeUrl::root() ) ? $host : null;
	}

	/** Canonical default-language root URL (slashed), even if HomeUrl::root() reflects a mapped host. */
	public static function canonicalRoot( string $default_code = '' ): string {
		$root = HomeUrl::root();
		if ( ! self::hasAny() ) {
			return $root;
		}
		if ( '' === $default_code ) {
			$raw_default  = ( new Registry() )->default()['code'] ?? '';
			$default_code = is_scalar( $raw_default ) ? (string) $raw_default : '';
		}
		$key = 'c|' . ( self::$loaded_blog ?? 0 ) . '|' . $root . '|' . $default_code;
		if ( isset( self::$roots[ $key ] ) ) {
			return self::$roots[ $key ];
		}
		$explicit = '' !== $default_code ? self::hostFor( $default_code ) : null;
		if ( null !== $explicit ) {
			return self::$roots[ $key ] = self::rootFor( $explicit, $root );
		}
		$root_code = self::codeForUrl( $root );
		if ( null !== $root_code && $root_code !== $default_code ) {
			$raw_home = get_option( 'home' );
			$raw_auth = self::authorityOfUrl( is_scalar( $raw_home ) ? (string) $raw_home : '' );
			if ( '' !== $raw_auth ) {
				return self::$roots[ $key ] = self::replaceHost( $root, $raw_auth );
			}
		}
		return self::$roots[ $key ] = $root;
	}

	/** Memoized `replaceHost( $root, $host )` for repeated link construction on dedicated hosts. */
	public static function rootFor( string $host, ?string $root = null ): string {
		$root ??= HomeUrl::root();
		return self::$roots[ 'h|' . $root . '|' . $host ] ??= self::replaceHost( $root, $host );
	}

	/** Extract lowercase `host[:port]` from a URL (protocol-relative included, default `:80`/`:443` stripped), or ''. */
	public static function authorityOfUrl( string $url ): string {
		$proto_rel = str_starts_with( $url, '//' );
		$parts     = wp_parse_url( $proto_rel ? 'https:' . $url : $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$host   = strtolower( (string) $parts['host'] );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		$scheme = $proto_rel ? '' : strtolower( (string) ( $parts['scheme'] ?? '' ) );
		return ( 0 === $port || ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ) ? $host : $host . ':' . $port;
	}

	/** Replace `host[:port]` in an absolute or protocol-relative URL, keeping scheme, path, query, fragment. */
	public static function replaceHost( string $url, string $authority ): string {
		$clean = self::sanitizeHost( $authority );
		if ( '' === $clean ) {
			return $url;
		}
		$proto_rel = str_starts_with( $url, '//' );
		$parts     = wp_parse_url( $proto_rel ? 'https:' . $url : $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return $url;
		}
		$scheme = $proto_rel ? '' : ( isset( $parts['scheme'] ) ? $parts['scheme'] . ':' : 'https:' );
		$path   = (string) ( $parts['path'] ?? '' );
		$query  = isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';
		$frag   = isset( $parts['fragment'] ) && '' !== $parts['fragment'] ? '#' . $parts['fragment'] : '';
		return $scheme . '//' . $clean . $path . $query . $frag;
	}

	/** Normalize a host or URL input into lowercase `host[:port]`, or '' when invalid. */
	public static function sanitizeHost( string $raw ): string {
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			return '';
		}
		if ( str_contains( $trimmed, '://' ) || str_starts_with( $trimmed, '//' ) ) {
			$trimmed = self::authorityOfUrl( $trimmed );
		} else {
			$trimmed = strtolower( trim( explode( '/', $trimmed, 2 )[0] ) );
		}
		if ( 1 !== preg_match( '/^([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*)(?::([1-9][0-9]{0,4}))?$/', $trimmed, $m ) ) {
			return '';
		}
		if ( isset( $m[2] ) && (int) $m[2] > 65535 ) {
			return '';
		}
		return isset( $m[2] ) ? $m[1] . ':' . (int) $m[2] : $m[1];
	}

	/**
	 * Persist sanitized `code => host[:port]` map (autoloaded), or delete the row when empty.
	 *
	 * @param array<mixed> $hosts
	 */
	public static function save( array $hosts ): void {
		$clean = self::sanitizeMap( $hosts )[0];
		self::forget();
		if ( array() === $clean ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $clean, true );
	}

	/** @return array{0:array<string,string>,1:array<string,string>} */
	private static function sanitizeMap( mixed $raw ): array {
		$map     = array();
		$by_host = array();
		foreach ( is_array( $raw ) ? $raw : array() as $code => $host ) {
			$c = is_string( $code ) ? Registry::sanitizeCode( $code ) : '';
			$h = is_scalar( $host ) ? self::sanitizeHost( (string) $host ) : '';
			if ( '' !== $c && '' !== $h && ! isset( $by_host[ $h ] ) ) {
				$map[ $c ]     = $h;
				$by_host[ $h ] = $c;
			}
		}
		return array( $map, $by_host );
	}

	public static function forget(): void {
		self::$loaded_blog = null;
		self::$roots       = array();
		self::$map         = array();
		self::$by_host     = array();
	}

	/**
	 * `allowed_redirect_hosts`: allow `wp_safe_redirect()` between configured language hosts
	 * and the primary `home` host (stripping any `:port` since WordPress compares hostnames only).
	 *
	 * @return string[]
	 */
	public static function allowRedirectHosts( mixed $hosts ): array {
		$list = is_array( $hosts ) ? array_map( 'strval', $hosts ) : array();
		if ( ! self::hasAny() ) {
			return $list;
		}
		foreach ( self::all() as $authority ) {
			$host = explode( ':', $authority, 2 )[0];
			if ( '' !== $host ) {
				$list[] = $host;
			}
		}
		$raw_home  = get_option( 'home' );
		$home_auth = self::authorityOfUrl( is_scalar( $raw_home ) ? (string) $raw_home : '' );
		if ( '' !== $home_auth ) {
			$list[] = explode( ':', $home_auth, 2 )[0];
		}
		return array_values( array_unique( $list ) );
	}
}
