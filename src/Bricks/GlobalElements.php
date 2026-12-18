<?php
/**
 * Bricks global elements: text that belongs to no post, like a component's (L17547).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Bricks;

final class GlobalElements {

	public const OPTION = 'bricks_global_elements';

	/** @var list<array<string,mixed>>|null */
	private static ?array $cache = null;

	/** @var array{global:array<string,true>,id:array<string,true>}|null the library's ids, for rendersInPlaceOf() */
	private static ?array $ids = null;

	/** @return list<array<string,mixed>> every global element, as the option holds it */
	public static function all(): array {
		if ( null === self::$cache ) {
			$raw         = Documents::library( self::OPTION, 'BRICKS_MULTISITE_USE_MAIN_SITE_GLOBAL_ELEMENTS' );
			self::$cache = array_values( array_filter( is_array( $raw ) ? $raw : array(), 'is_array' ) );
		}
		return self::$cache;
	}

	/** Drop the memo — the option changed under us. */
	public static function forget(): void {
		self::$cache = null;
		self::$ids   = null;
	}

	/**
	 * Does Bricks render a global element's settings IN PLACE OF this page node's own?
	 *
	 * @param array<string,mixed> $node a page's node
	 */
	public static function rendersInPlaceOf( array $node ): bool {
		if ( null === self::$ids ) {
			$ids = array(
				'global' => array(),
				'id'     => array(),
			);
			foreach ( self::all() as $element ) {
				if ( is_scalar( $element['global'] ?? null ) && '' !== (string) $element['global'] ) {
					$ids['global'][ (string) $element['global'] ] = true;
				}
				if ( is_scalar( $element['id'] ?? null ) && '' !== (string) $element['id'] ) {
					$ids['id'][ (string) $element['id'] ] = true;
				}
			}
			self::$ids = $ids;
		}
		foreach ( array( 'global', 'id' ) as $key ) {
			if ( is_scalar( $node[ $key ] ?? null ) && '' !== (string) $node[ $key ] && isset( self::$ids[ $key ][ (string) $node[ $key ] ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every displayable string of the global elements — of all of them, or of the ones whose id is in `$only`.
	 *
	 * @param string[]|null $only global ids
	 * @return list<string> raw values, deduped by the caller through hashing
	 */
	public static function strings( ?array $only = null ): array {
		$wanted = null === $only ? null : array_fill_keys( array_map( 'strval', $only ), true );
		$out    = array();
		foreach ( self::all() as $node ) {
			$id = self::idOf( $node );
			if ( '' === $id || ( null !== $wanted && ! isset( $wanted[ $id ] ) ) || Frontier::refuses( $node ) ) {
				continue;
			}
			array_push( $out, ...Frontier::piecesIn( $node ) );
		}
		return $out;
	}

	/**
	 * The global ids a stored tree names — what a page places, for the prime.
	 *
	 * @param array<int|string,mixed> $nodes a flat list of nodes, as Bricks stores a tree
	 * @return list<string>
	 */
	public static function placedIn( array $nodes ): array {
		$ids = array();
		foreach ( $nodes as $node ) {
			if ( is_array( $node ) && is_scalar( $node['global'] ?? null ) && '' !== (string) $node['global'] ) {
				$ids[ (string) $node['global'] ] = true;
			}
		}
		return array_keys( $ids );
	}

	/**
	 * An element's id as a page names it: `global`, or `id` for one saved before Bricks 1.2.1
	 * (Helpers::get_global_element() matches either).
	 *
	 * @param array<string,mixed> $node
	 */
	private static function idOf( array $node ): string {
		foreach ( array( 'global', 'id' ) as $key ) {
			if ( is_scalar( $node[ $key ] ?? null ) && '' !== (string) $node[ $key ] ) {
				return (string) $node[ $key ];
			}
		}
		return '';
	}
}
