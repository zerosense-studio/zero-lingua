<?php
/**
 * `translate="no"`, the `notranslate` class and the plugin's own `zl-notranslate` (for per-language
 * branches; no browser knows it) take an element and its whole subtree out (L21796, L22017).
 * says() is the one reading: the seam, every block walker (through block() and markInside()),
 * Bricks (Frontier::refuses()), ClassicContent, MenuTranslator and the WPML plan ask it. A mark
 * inside a sentence does not cut it (InlineHtml::keepWritten(), L23200). What it does not reach: L26363.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Blocks\EtchFormat;

final class NoTranslate {

	/**
	 * `translate="no"` (any case), or `notranslate` or `zl-notranslate` as one of the classes —
	 * the HTML seam's reading. A value that is not a scalar says nothing.
	 *
	 * @param mixed $translate the element's `translate` attribute, as stored
	 * @param mixed $class     the element's class list, space separated
	 */
	public static function says( $translate, $class ): bool {
		if ( is_scalar( $translate ) && 'no' === strtolower( (string) $translate ) ) {
			return true;
		}
		return is_scalar( $class )
			&& str_contains( (string) $class, 'notranslate' )
			&& 1 === preg_match( '/(^|\s)(zl-)?notranslate(\s|$)/', (string) $class );
	}

	/**
	 * Could this markup carry one of the marks? The cheap gate before parsing a tag: `translate=` or
	 * `notranslate` (which `zl-notranslate` contains), never the bare word «translate». A false yes
	 * only costs the reader its parse; says() is still the one reading of a tag.
	 */
	public static function mentioned( string $html ): bool {
		return false !== stripos( $html, 'translate' ) && 1 === preg_match( '/translate\s*=|notranslate/i', $html );
	}

	/**
	 * Does this parsed block take its subtree out? An Etch element's `attrs.attributes` (`translate`, `class`; the
	 * name in any case, as browsers read it) and the block editor's `attrs.className`.
	 *
	 * @param array<string,mixed> $block
	 */
	public static function block( array $block ): bool {
		$attrs = $block['attrs'] ?? null;
		if ( ! is_array( $attrs ) || array() === $attrs ) {
			return false;
		}
		if ( isset( $attrs['attributes'] ) && is_array( $attrs['attributes'] ) ) {
			$translate = null;
			$class     = null;
			foreach ( $attrs['attributes'] as $k => $v ) {
				if ( ! is_string( $k ) ) {
					continue;
				}
				if ( 'translate' === $k || ( ( 't' === $k[0] || 'T' === $k[0] ) && 0 === strcasecmp( $k, 'translate' ) ) ) {
					$translate = $v;
				} elseif ( 'class' === $k || ( ( 'c' === $k[0] || 'C' === $k[0] ) && 0 === strcasecmp( $k, 'class' ) ) ) {
					$class = $v;
				}
			}
			if ( self::says( $translate, $class ) ) {
				return true;
			}
		}
		return self::says( null, $attrs['className'] ?? null );
	}

	/**
	 * The render's half: blocks under a refusing block that a format claims are marked
	 * `Resolver::SERVED_BY_PARENT` (an Etch component: `EtchFormat::INSTANCE_AS_WRITTEN`), because
	 * `render_block_data` never sees an ancestor. Never stored. Only claimed blocks are marked: an
	 * unclaimed one's attributes can reach the page (WooCommerce prints them as `data-*`).
	 *
	 * @param array<string,mixed>    $block
	 * @param callable(string): bool $claims does a format claim this block name?
	 * @return array<string,mixed>
	 */
	public static function markInside( array $block, callable $claims ): array {
		if ( empty( $block['innerBlocks'] ) || ! is_array( $block['innerBlocks'] ) ) {
			return $block;
		}
		foreach ( $block['innerBlocks'] as $i => $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}
			$name = (string) ( $child['blockName'] ?? '' );
			if ( $claims( $name ) ) {
				$child['attrs'] = is_array( $child['attrs'] ?? null ) ? $child['attrs'] : array();
				// An Etch component keeps its pass: the defaults it falls back to are the
				// component's own text, and only that pass serves them translated. It is told
				// to leave what the instance set as written (EtchFormat::INSTANCE_AS_WRITTEN).
				$child['attrs'][ 'etch/component' === $name ? EtchFormat::INSTANCE_AS_WRITTEN : Resolver::SERVED_BY_PARENT ] = true;
			}
			$block['innerBlocks'][ $i ] = self::markInside( $child, $claims );
		}
		return $block;
	}
}
