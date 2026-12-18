<?php
/**
 * Pinned HTTPS requests to public destinations supplied by clients or subsites.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Security;

use ZeroLingua\Routing\HomeUrl;

final class PublicHttp {

	private const LOOPBACK_HOSTS = array( 'localhost', '127.0.0.1', '::1' );

	/** @var (callable(string):list<string>)|null */
	public static $dns_resolver = null;

	public static function hostOf( string $url ): string {
		return trim( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ), '[]' );
	}

	/**
	 * @param array{timeout?:float,headers?:array<string,string>,body?:string,redirection?:int,limit_response_size?:int} $args
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function request( string $url, array $args, bool $post = false ) {
		$host = self::hostOf( $url );
		$port = (int) ( wp_parse_url( $url, PHP_URL_PORT ) ?? 443 );
		$ips  = 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) && self::validHost( $host )
			? self::resolvePublicIps( $host ) : null;
		if ( null === $ips ) {
			return new \WP_Error( 'http_request_failed', __( 'Use a public HTTPS address.', 'zero-lingua' ) );
		}
		$ipv4 = array_filter( $ips, static fn( string $ip ): bool => ! str_contains( $ip, ':' ) );
		$addr = reset( $ipv4 ) ?: '[' . $ips[0] . ']';
		$pin  = static function ( $handle ) use ( $host, $port, $addr ): void {
			if ( $handle instanceof \CurlHandle && function_exists( 'curl_setopt' ) && defined( 'CURLOPT_RESOLVE' ) ) {
				curl_setopt( $handle, CURLOPT_RESOLVE, array( $host . ':' . $port . ':' . $addr ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
			}
		};
		$args['redirection'] = 0;
		add_action( 'http_api_curl', $pin, 10, 1 );
		try {
			return $post ? wp_safe_remote_post( $url, $args ) : wp_safe_remote_get( $url, $args );
		} finally {
			remove_filter( 'http_api_curl', $pin, 10 );
		}
	}

	/** Strictly validate a public IPv4 or IPv6 address (excludes loopback, RFC1918, CGNAT, link-local, ULA, IPv4-mapped IPv6). */
	public static function isPublicIp( string $ip ): bool {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- validated above.
		if ( false === $bin ) {
			return false;
		}
		if ( 4 === strlen( $bin ) ) {
			$parts = unpack( 'N', $bin );
			if ( ! is_array( $parts ) || ! isset( $parts[1] ) ) {
				return false;
			}
			$n = (int) $parts[1];
			return 0x00000000 !== ( $n & 0xFF000000 )
				&& 0x0A000000 !== ( $n & 0xFF000000 )
				&& 0x64400000 !== ( $n & 0xFFC00000 ) // 100.64.0.0/10 CGNAT
				&& 0x7F000000 !== ( $n & 0xFF000000 )
				&& 0xA9FE0000 !== ( $n & 0xFFFF0000 )
				&& 0xAC100000 !== ( $n & 0xFFF00000 )
				&& 0xC0A80000 !== ( $n & 0xFFFF0000 )
				&& 0xE0000000 !== ( $n & 0xE0000000 ); // multicast + reserved
		}
		if ( 16 === strlen( $bin ) ) {
			$prefix12 = substr( $bin, 0, 12 );
			if ( str_repeat( "\0", 16 ) === $bin || str_repeat( "\0", 15 ) . "\x01" === $bin ) {
				return false;
			}
			if ( str_repeat( "\0", 10 ) . "\xff\xff" === $prefix12 || str_repeat( "\0", 12 ) === $prefix12 ) {
				return false; // ::ffff:0:0/96 IPv4-mapped and ::/96 IPv4-compatible
			}
			if ( "\x00\x64\xff\x9b" . str_repeat( "\0", 8 ) === $prefix12 || "\x20\x01\x0d\xb8" === substr( $bin, 0, 4 ) ) {
				return false; // 64:ff9b::/96 NAT64 and 2001:db8::/32 documentation
			}
			$b0 = ord( $bin[0] );
			$b1 = ord( $bin[1] );
			return 0xFC !== ( $b0 & 0xFE ) // fc00::/7 ULA
				&& ! ( 0xFE === $b0 && 0x80 === ( $b1 & 0xC0 ) ) // fe80::/10 link-local
				&& 0xFF !== $b0; // ff00::/8 multicast
		}
		return false;
	}

	public static function validHost( string $host ): bool {
		if ( '' === $host || self::hostOf( HomeUrl::identity() ) === $host || '0.0.0.0' === $host || in_array( $host, self::LOOPBACK_HOSTS, true ) ) {
			return false;
		}
		if ( str_ends_with( $host, '.localhost' ) || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.internal' ) || str_ends_with( $host, '.arpa' ) ) {
			return false;
		}
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return self::isPublicIp( $host );
		}
		// Require standard DNS labels with an alphabetic/punycode TLD (blocks 127.1, 0177.0.0.1, hex IPs).
		return 1 === preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})$/', $host );
	}

	/**
	 * Resolve all A and AAAA records for $host and verify every IP is public and not this site's IP.
	 *
	 * @return list<string>|null Validated public IPs, or null if any record is private/own/unresolvable.
	 */
	private static function resolvePublicIps( string $host ): ?array {
		$ips = false !== filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : self::lookupDnsIps( $host );
		if ( array() === $ips ) {
			return null;
		}
		$site_host = self::hostOf( HomeUrl::identity() );
		$site_ips  = ( '' !== $site_host && ! in_array( $site_host, self::LOOPBACK_HOSTS, true ) )
			? ( false !== filter_var( $site_host, FILTER_VALIDATE_IP ) ? array( $site_host ) : self::lookupDnsIps( $site_host ) )
			: array();
		foreach ( $ips as $ip ) {
			if ( ! self::isPublicIp( $ip ) || in_array( $ip, $site_ips, true ) ) {
				return null;
			}
		}
		return $ips;
	}

	/** @return list<string> */
	private static function lookupDnsIps( string $host ): array {
		if ( is_callable( self::$dns_resolver ) ) {
			return array_values( array_filter( (array) ( self::$dns_resolver )( $host ), 'is_string' ) );
		}
		$ips = array();
		if ( function_exists( 'dns_get_record' ) ) {
			foreach ( (array) @dns_get_record( $host, DNS_A ) as $rec ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- DNS failure returns false.
				if ( is_array( $rec ) && is_string( $rec['ip'] ?? null ) ) {
					$ips[] = $rec['ip'];
				}
			}
			foreach ( (array) @dns_get_record( $host, DNS_AAAA ) as $rec ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- DNS failure returns false.
				if ( is_array( $rec ) && is_string( $rec['ipv6'] ?? null ) ) {
					$ips[] = $rec['ipv6'];
				}
			}
		}
		return array_values( array_unique( $ips ) );
	}
}
