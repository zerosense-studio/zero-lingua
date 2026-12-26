<?php
/**
 * The query parameters the language switcher keeps (like WPML's `icl_lang_sel_copy_parameters`): the owner
 * names them in Settings → routes, and switcher links carry the ones present in the request.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Core\Persisted;

final class SwitcherQuery {

	public const OPTION = Persisted::SWITCHER_KEEP_QUERY;

	/** More than this is not a list of views, and the cap bounds what a render reads. */
	public const MAX = 20;

	/**
	 * The names the site keeps, as stored.
	 *
	 * @return list<string>
	 */
	public static function names(): array {
		$stored = get_option( self::OPTION, array() );
		$raw    = is_array( $stored )
			? implode( ',', array_map( static fn( $v ): string => is_scalar( $v ) ? (string) $v : '', $stored ) )
			: ( is_scalar( $stored ) ? (string) $stored : '' );
		return self::parse( $raw );
	}

	/**
	 * What a link to this same page in another language carries: on a search, what is searched first of all.
	 *
	 * @return list<string>
	 */
	public static function kept(): array {
		return is_search() ? array_values( array_unique( array_merge( array( 's', 'post_type' ), self::names() ) ) ) : self::names();
	}

	/**
	 * What a person typed — «b_service-area, city» — as the names it holds, each once, in
	 * the order typed. Anything that is not a name is dropped. Pure — unit-tested.
	 *
	 * @return list<string>
	 */
	public static function parse( string $raw ): array {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', $raw ) ?: array() as $name ) {
			if ( 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', (string) $name ) ) {
				$out[ (string) $name ] = (string) $name;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX );
	}

	/**
	 * Keep these names: stored as a list, the row gone when there is none.
	 *
	 * @return list<string> what was stored
	 */
	public static function save( string $raw ): array {
		$names = self::parse( $raw );
		if ( array() === $names ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $names, true );
		}
		return $names;
	}

	/**
	 * $url with the kept parameters the request carries, in the order the site named them. A parameter the URL
	 * already has is not written twice; a fragment stays last. Pure — unit-tested.
	 *
	 * @param list<string>        $names what the site keeps
	 * @param array<string,mixed> $query the request's query, unslashed
	 */
	public static function carry( string $url, array $names, array $query ): string {
		if ( array() === $names || array() === $query ) {
			return $url;
		}
		$hash = '';
		$at   = strpos( $url, '#' );
		if ( false !== $at ) {
			$hash = substr( $url, $at );
			$url  = substr( $url, 0, $at );
		}
		$has = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $has );
		$keep = array();
		foreach ( $names as $name ) {
			if ( isset( $has[ $name ] ) || ! isset( $query[ $name ] ) || ! is_scalar( $query[ $name ] ) ) {
				continue;
			}
			$keep[ $name ] = (string) $query[ $name ];
		}
		if ( array() === $keep ) {
			return $url . $hash;
		}
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $keep, '', '&', PHP_QUERY_RFC3986 ) . $hash;
	}
}
