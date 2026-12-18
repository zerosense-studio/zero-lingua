<?php
/**
 * An Etch prop that is a link has a version per language (L24997).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Blocks;

use ZeroLingua\Core\PostWalk;

final class EtchUrlProps {

	/** An Etch element's opener, as the serializer writes it (it escapes `--`, `<` and `>` inside). */
	private const OPENER = '/<!-- wp:etch\/(?:dynamic-)?element (\{.*?\}) \/?-->/s';

	/** An attribute that is one prop read and nothing else: `{props.a.b}`. */
	private const WHOLE_READ = '/^\{props((?:\.[A-Za-z_$][\w$-]*)+)\}$/';

	/**
	 * The URL values this instance prints, as a set.
	 *
	 * @param array<string,mixed> $attrs    the instance's `attributes`
	 * @param array<string,mixed> $tree     the component's translatable tree
	 * @param array<string,mixed> $defaults the component's defaults, in the tree's shape
	 * @return array<string,true>
	 */
	public static function values( int $ref, array $attrs, array $tree, array $defaults ): array {
		$out = array();
		foreach ( self::paths( $ref, $tree ) as $path ) {
			$value = self::at( $attrs, $path ) ?? self::at( $defaults, $path );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$out[ $value ] = true;
			}
		}
		return $out;
	}

	/**
	 * $translate, asking for those values as URLs.
	 *
	 * @param array<string,true> $urls
	 */
	public static function wrap( callable $translate, array $urls ): callable {
		return array() === $urls ? $translate : static fn( string $value, bool $url = false, ...$rest ) => $translate( $value, $url || isset( $urls[ $value ] ), ...$rest );
	}

	/**
	 * The tree's leaves the definition prints as a whole href or src.
	 *
	 * @param array<string,mixed> $tree
	 * @return array<int,string[]>
	 */
	private static function paths( int $ref, array $tree ): array {
		if ( array() === $tree ) {
			return array(); // no prop that could be a link: the definition is not read
		}
		// A full-site walk (Core\PostWalk) has let the component go by the time a later page
		// reads it: read it, and leave the runtime cache as it was. A render finds it held.
		$held    = false !== wp_cache_get( $ref, 'posts' );
		$post    = get_post( $ref );
		$content = $post instanceof \WP_Post ? (string) $post->post_content : '';
		if ( ! $held ) {
			PostWalk::release( $ref );
		}
		if ( ! str_contains( $content, '{props.' ) || ! preg_match_all( self::OPENER, $content, $openers ) ) {
			return array();
		}
		$out = array();
		foreach ( $openers[1] as $json ) {
			$attrs = json_decode( $json, true );
			$tag   = strtolower( (string) ( is_array( $attrs ) ? ( $attrs['tag'] ?? '' ) : '' ) );
			foreach ( EtchFormat::URL_ATTRS as $attr ) {
				if ( 'href' === $attr ? ! EtchFormat::isLinkTag( $tag ) : ! EtchFormat::isSrcTag( $tag ) ) {
					continue;
				}
				$given = is_array( $attrs ) ? ( $attrs['attributes'][ $attr ] ?? null ) : null;
				if ( is_string( $given ) && preg_match( self::WHOLE_READ, trim( $given ), $read ) ) {
					$path = explode( '.', substr( $read[1], 1 ) );
					if ( true === self::at( $tree, $path ) ) {
						$out[ implode( '.', $path ) ] = $path;
					}
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * What $node holds at $path, through Etch's "{{…}}" group strings that round-trip.
	 *
	 * @param mixed    $node
	 * @param string[] $path
	 * @return mixed
	 */
	private static function at( $node, array $path ) {
		foreach ( $path as $segment ) {
			if ( is_string( $node ) ) {
				$decoded = EtchFormat::decodeGroupValue( $node );
				$node    = null !== $decoded && EtchFormat::encodeGroupValue( $decoded ) === $node ? $decoded : null;
			}
			if ( ! is_array( $node ) || ! array_key_exists( $segment, $node ) ) {
				return null;
			}
			$node = $node[ $segment ];
		}
		return $node;
	}
}
