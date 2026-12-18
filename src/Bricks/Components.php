<?php
/**
 * Bricks components: the text that belongs to no post. The `bricks_components` option holds the tree and
 * property DEFAULTS (site-global); a page holds an instance's overrides (post-scoped).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Bricks;

final class Components {

	public const OPTION = 'bricks_components';

	/** @var array<int,array<string,mixed>>|null */
	private static ?array $cache = null;

	/** @return array<int,array<string,mixed>> */
	public static function all(): array {
		if ( null === self::$cache ) {
			$raw          = Documents::library( self::OPTION, 'BRICKS_MULTISITE_USE_MAIN_SITE_COMPONENTS' );
			self::$cache = is_array( $raw ) ? $raw : array();
		}
		return self::$cache;
	}

	/**
	 * Which components connect a property to each element: element id => one entry per
	 * connection, in the library's order — the component's id as stored, whether that
	 * component holds the element, and the setting keys it drives. Built from all() the
	 * first time a node asks, and dropped with it (forget()).
	 *
	 * @var array<string,list<array{0:mixed,1:bool,2:list<string>}>>|null
	 */
	private static ?array $connections = null;

	/** Drop the memo — the option changed under us. */
	public static function forget(): void {
		self::$cache       = null;
		self::$connections = null;
	}

	/**
	 * The connections that name $element_id (see $connections), for Frontier::connectedKeys().
	 *
	 * @return list<array{0:mixed,1:bool,2:list<string>}>
	 */
	public static function connectionsOf( string $element_id ): array {
		if ( null === self::$connections ) {
			self::$connections = array();
			foreach ( self::all() as $component ) {
				$holds = array();
				foreach ( (array) ( $component['elements'] ?? array() ) as $el ) {
					if ( is_array( $el ) && is_string( $el['id'] ?? null ) ) {
						$holds[ $el['id'] ] = true;
					}
				}
				foreach ( (array) ( $component['properties'] ?? array() ) as $prop ) {
					if ( ! is_array( $prop ) ) {
						continue;
					}
					foreach ( (array) ( $prop['connections'] ?? array() ) as $id => $setting_keys ) {
						$keys = array();
						foreach ( (array) $setting_keys as $key ) {
							$keys[] = explode( ':', is_scalar( $key ) ? (string) $key : '' )[0];
						}
						self::$connections[ (string) $id ][] = array( $component['id'] ?? '', isset( $holds[ (string) $id ] ), $keys );
					}
				}
			}
		}
		return self::$connections[ $element_id ] ?? array();
	}

	/**
	 * Every displayable string a component owns, from both site-global homes.
	 *
	 * @return array<int,string> raw values, deduped by the caller through hashing
	 */
	public static function strings(): array {
		$out = array();
		foreach ( self::all() as $component ) {
			foreach ( self::stringsOfComponent( $component ) as $value ) {
				$out[] = $value;
			}
		}
		return $out;
	}

	/**
	 * The same, for ONE component by its id — what the role swap lists when a page shows it
	 * (Detect\SwapSources::shared()). Empty for a cid the option does not hold.
	 *
	 * @return list<string>
	 */
	public static function stringsOf( string $cid ): array {
		foreach ( self::all() as $component ) {
			if ( is_array( $component ) && ( is_scalar( $component['id'] ?? null ) ? (string) $component['id'] : '' ) === $cid ) {
				return self::stringsOfComponent( $component );
			}
		}
		return array();
	}

	/**
	 * @param array<string,mixed> $component
	 * @return list<string>
	 */
	private static function stringsOfComponent( array $component ): array {
		$out      = array();
		$elements = (array) ( $component['elements'] ?? array() );
		$refused  = Frontier::refusedIn( $elements ); // `translate="no"` and what is under it
		foreach ( $elements as $node ) {
			if ( is_array( $node ) && ! ( is_scalar( $node['id'] ?? null ) && isset( $refused[ (string) $node['id'] ] ) ) ) {
				array_push( $out, ...Frontier::piecesIn( $node ) );
			}
		}
		// Property defaults. Only `text`, `editor` and `textarea` properties hold
		// prose; an image or link default is a reference, and a select's options are
		// values the page matches on, not sentences it prints.
		foreach ( (array) ( $component['properties'] ?? array() ) as $prop ) {
			if ( ! is_array( $prop ) ) {
				continue;
			}
			$type = is_scalar( $prop['type'] ?? null ) ? (string) $prop['type'] : '';
			if ( ! in_array( $type, array( 'text', 'editor', 'textarea' ), true ) ) {
				continue;
			}
			$default = $prop['default'] ?? null;
			if ( is_string( $default ) && '' !== trim( $default ) ) {
				$out[] = $default;
			}
		}
		return $out;
	}

	/**
	 * The strings an INSTANCE overrides, which belong to the page carrying it.
	 *
	 * @param array<string,mixed> $node
	 * @return array<int,string>
	 */
	public static function instanceStrings( array $node ): array {
		if ( empty( $node['cid'] ) || ! is_scalar( $node['cid'] ) || empty( $node['properties'] ) || ! is_array( $node['properties'] ) ) {
			return array();
		}
		$types = self::propertyTypes( (string) $node['cid'] );
		$out   = array();
		foreach ( $node['properties'] as $prop_id => $value ) {
			// A `parent:` value is a reference up the component chain, not text.
			if ( ! is_string( $value ) || '' === trim( $value ) || str_starts_with( $value, 'parent:' ) ) {
				continue;
			}
			$type = $types[ (string) $prop_id ] ?? '';
			if ( in_array( $type, array( 'text', 'editor', 'textarea' ), true ) ) {
				$out[] = $value;
			}
		}
		return $out;
	}

	/** @return array<string,string> property id => type */
	private static function propertyTypes( string $cid ): array {
		foreach ( self::all() as $component ) {
			if ( ( $component['id'] ?? '' ) !== $cid ) {
				continue;
			}
			$types = array();
			foreach ( (array) ( $component['properties'] ?? array() ) as $prop ) {
				if ( is_array( $prop ) && isset( $prop['id'] ) && is_scalar( $prop['id'] ) ) {
					$types[ (string) $prop['id'] ] = is_scalar( $prop['type'] ?? null ) ? (string) $prop['type'] : '';
				}
			}
			return $types;
		}
		return array();
	}
}
