<?php
/**
 * Which element an attribute belongs to, for «all texts», which has no page to look at (L26051).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Blocks;

use ZeroLingua\Translate\Extractor;

final class AttributeOwners {

	public function __construct( private Extractor $extractor ) {}

	/**
	 * @param array<int,array<string,mixed>> $blocks parsed blocks (parse_blocks())
	 * @return array<string,array{owner:string,attr:string,el:int}> attribute hash => where it lives
	 */
	public function of( array $blocks ): array {
		$out = array();
		$el  = 0;
		$this->walk( $blocks, '', $out, $el );
		return $out;
	}

	/**
	 * @param array<int,mixed>                                  $blocks
	 * @param array<string,array{owner:string,attr:string,el:int}> $out
	 */
	private function walk( array $blocks, string $parent, array &$out, int &$el ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$attrs  = is_array( $block['attrs']['attributes'] ?? null ) ? $block['attrs']['attributes'] : ( 'etch/dynamic-image' === ( $block['blockName'] ?? '' ) ? (array) ( $block['attrs'] ?? array() ) : array() );
			$named  = array();
			foreach ( $attrs as $name => $raw_attr ) {
				if ( ! EtchFormat::isTextAttr( (string) $name ) || ! is_string( $raw_attr ) ) {
					continue;
				}
				$unit = $this->extractor->unit( $raw_attr );
				if ( $unit ) {
					$named[ (string) $unit['hash'] ] = (string) $name;
				}
			}
			$own = $this->ownText( $block, $named );
			if ( $named ) {
				++$el;
				foreach ( $named as $hash => $name ) {
					$out[ $hash ] = array( 'owner' => '' !== $own ? $own : $parent, 'attr' => $name, 'el' => $el );
				}
			}
			$this->walk( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array(), '' !== $own ? $own : $parent, $out, $el );
		}
	}

	/**
	 * The element's own words: its first text field that is not one of its attributes, or
	 * that of an `etch/text` child.
	 *
	 * @param array<string,mixed>  $block
	 * @param array<string,string> $named
	 */
	private function ownText( array $block, array $named ): string {
		$children = array_filter( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array(), static fn( $c ): bool => is_array( $c ) && 'etch/text' === ( $c['blockName'] ?? '' ) );
		$attrs    = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$tag      = is_scalar( $attrs['tag'] ?? null ) ? strtolower( (string) $attrs['tag'] ) : '';
		$is_img   = 'etch/dynamic-image' === ( $block['blockName'] ?? '' ) || 'img' === $tag;
		$el_attrs = is_array( $attrs['attributes'] ?? null ) ? $attrs['attributes'] : array();
		$urls     = $is_img ? array() : array_intersect_key( $el_attrs, array_flip( EtchFormat::URL_ATTRS ) );
		foreach ( array_merge( array( $block ), $children ) as $b ) {
			foreach ( array_diff( $this->extractor->fieldValues( $b ), $urls ) as $value ) {
				$unit = $this->extractor->unit( (string) $value, $is_img );
				if ( $unit && ! isset( $named[ (string) $unit['hash'] ] ) ) {
					return (string) $unit['hash'];
				}
			}
		}
		return '';
	}
}
