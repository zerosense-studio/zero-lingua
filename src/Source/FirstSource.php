<?php
/**
 * Which language a site's published content reads as, asked once when a fresh install seeds its
 * source (L26709): reads titles, post content, and builder prose (Etch, Bricks, Elementor) from up
 * to 12 published posts/pages. With no content or no sure verdict, returns ''.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Source;

use ZeroLingua\Detect\Detector;
use ZeroLingua\Detect\Sample;
use ZeroLingua\Lang\Catalog;

final class FirstSource {

	/** How many published posts and pages are read: enough letters for a verdict, one query. */
	private const POSTS = 12;

	/** Bricks settings keys that carry human prose. */
	private const BRICKS_KEYS = array( 'text', 'title', 'content', 'description', 'label', 'caption', 'heading', 'subtitle', 'buttonText', 'prefix', 'suffix' );

	/** Elementor settings keys that carry human prose. */
	private const ELEMENTOR_KEYS = array( 'editor', 'title', 'title_text', 'description_text', 'text', 'heading', 'description', 'caption', 'html', 'tab_title', 'tab_content', 'list_text', 'testimonial_content', 'blockquote_content' );

	/** The catalog code the content reads as, or ''. */
	public static function guess(): string {
		if ( ! function_exists( 'get_posts' ) ) {
			return '';
		}
		$posts = get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'numberposts' => self::POSTS, 'orderby' => 'modified', 'suppress_filters' => true ) );
		if ( array() === $posts ) {
			return '';
		}
		$texts = array();
		foreach ( $posts as $post ) {
			$bricks    = function_exists( 'get_post_meta' ) ? get_post_meta( (int) $post->ID, '_bricks_page_content_2', true ) : null;
			$elementor = function_exists( 'get_post_meta' ) ? get_post_meta( (int) $post->ID, '_elementor_data', true ) : null;
			$text      = self::extractText( (string) $post->post_title, (string) $post->post_content, $bricks, $elementor );
			if ( '' !== $text ) {
				$texts[] = $text;
			}
		}
		if ( array() === $texts ) {
			return '';
		}
		$verdict = ( new Detector() )->detect( $texts );
		return self::pickLanguage( $verdict );
	}

	/**
	 * Whether a detector verdict is strong enough to propose on the setup card.
	 *
	 * @param array<string,mixed> $verdict
	 */
	public static function pickLanguage( array $verdict ): string {
		$lang = is_scalar( $verdict['language'] ?? null ) ? (string) $verdict['language'] : '';
		if ( '' === $lang || null === Catalog::entry( $lang ) || ! empty( $verdict['mixed'] ) ) {
			return '';
		}
		if ( in_array( $verdict['level'] ?? '', array( Detector::PROBABLE, Detector::HIGH ), true ) ) {
			return $lang;
		}
		$counted      = is_array( $verdict['counted'] ?? null ) ? $verdict['counted'] : array();
		$letters      = is_numeric( $verdict['letters'] ?? null ) ? (int) $verdict['letters'] : 0;
		$margin       = is_numeric( $verdict['margin'] ?? null ) ? (float) $verdict['margin'] : 0.0;
		$agreement    = is_numeric( $verdict['agreement'] ?? null ) ? (float) $verdict['agreement'] : 0.0;
		$reliable     = is_numeric( $verdict['reliable'] ?? null ) ? (float) $verdict['reliable'] : 0.0;
		$strong_close = Detector::POSSIBLE === ( $verdict['level'] ?? '' )
			&& ! empty( $counted['close'] )
			&& $letters >= 120
			&& $margin >= 0.20
			&& $agreement >= 0.85
			&& ( $reliable >= 0.5 || $margin >= 0.30 );
		return $strong_close ? $lang : '';
	}

	/**
	 * Extract cleaned prose from one post's title, content (Gutenberg/Classic/Etch) and builder metas.
	 *
	 * @param mixed $bricks_meta    Value of `_bricks_page_content_2`, if any.
	 * @param mixed $elementor_meta Value of `_elementor_data`, if any.
	 */
	public static function extractText( string $title, string $content, mixed $bricks_meta = null, mixed $elementor_meta = null ): string {
		$parts = array();
		if ( '' !== $title ) {
			$parts[] = $title;
		}
		if ( '' !== $content ) {
			$plain = self::stripTags( self::stripShortcodes( $content ) );
			if ( '' !== $plain ) {
				$parts[] = $plain;
			}
			if ( str_contains( $content, '<!-- wp:etch/' ) ) {
				$parts = array_merge( $parts, self::extractEtch( $content ) );
			}
		}
		if ( is_array( $bricks_meta ) && array() !== $bricks_meta ) {
			$parts = array_merge( $parts, self::extractBricks( $bricks_meta ) );
		}
		if ( is_string( $elementor_meta ) && '' !== $elementor_meta ) {
			$decoded = json_decode( $elementor_meta, true );
			if ( is_array( $decoded ) ) {
				$parts = array_merge( $parts, self::extractElementor( $decoded ) );
			}
		} elseif ( is_array( $elementor_meta ) && array() !== $elementor_meta ) {
			$parts = array_merge( $parts, self::extractElementor( $elementor_meta ) );
		}
		if ( array() === $parts ) {
			return '';
		}
		$joined = (string) preg_replace( '/\{[^{}]+\}/', ' ', implode( ' ', $parts ) );
		return Sample::clean( $joined );
	}

	/** @return list<string> */
	private static function extractEtch( string $content ): array {
		$out = array();
		if ( function_exists( 'parse_blocks' ) ) {
			$blocks = parse_blocks( $content );
			if ( array() !== $blocks ) {
				self::walkEtchBlocks( $blocks, $out );
				return $out;
			}
		}
		if ( preg_match_all( '/<!--\s+wp:etch\/(?:text|raw-html)\s+(\{.*?\})\s*(?:\/)?-->/s', $content, $m ) ) {
			foreach ( $m[1] as $raw_json ) {
				$attrs = json_decode( $raw_json, true );
				if ( is_array( $attrs ) && isset( $attrs['content'] ) && is_string( $attrs['content'] ) ) {
					$clean = self::stripTags( $attrs['content'] );
					if ( '' !== $clean ) {
						$out[] = $clean;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * @param array<int|string,mixed> $blocks
	 * @param list<string>            $out
	 */
	private static function walkEtchBlocks( array $blocks, array &$out ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$name  = is_string( $block['blockName'] ?? null ) ? $block['blockName'] : '';
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			if ( 'etch/text' === $name || 'etch/raw-html' === $name ) {
				$val = is_string( $attrs['content'] ?? null ) ? self::stripTags( $attrs['content'] ) : '';
				if ( '' !== $val ) {
					$out[] = $val;
				}
			} elseif ( 'etch/component' === $name && is_array( $attrs['attributes'] ?? null ) ) {
				foreach ( $attrs['attributes'] as $v ) {
					if ( is_string( $v ) && str_contains( trim( $v ), ' ' ) && ! str_starts_with( trim( $v ), 'http' ) ) {
						$clean = self::stripTags( $v );
						if ( '' !== $clean ) {
							$out[] = $clean;
						}
					}
				}
			}
			if ( is_array( $block['innerBlocks'] ?? null ) && array() !== $block['innerBlocks'] ) {
				self::walkEtchBlocks( $block['innerBlocks'], $out );
			}
		}
	}

	/**
	 * @param array<mixed,mixed> $elements
	 * @return list<string>
	 */
	private static function extractBricks( array $elements ): array {
		$out = array();
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) || ! is_array( $el['settings'] ?? null ) ) {
				continue;
			}
			self::collectSettings( $el['settings'], self::BRICKS_KEYS, $out );
		}
		return $out;
	}

	/**
	 * @param array<mixed,mixed> $nodes
	 * @return list<string>
	 */
	private static function extractElementor( array $nodes ): array {
		$out = array();
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			if ( is_array( $node['settings'] ?? null ) ) {
				self::collectSettings( $node['settings'], self::ELEMENTOR_KEYS, $out );
			}
			if ( is_array( $node['elements'] ?? null ) && array() !== $node['elements'] ) {
				$out = array_merge( $out, self::extractElementor( $node['elements'] ) );
			}
		}
		return $out;
	}

	/**
	 * @param array<mixed,mixed> $settings
	 * @param list<string>       $keys
	 * @param list<string>       $out
	 */
	private static function collectSettings( array $settings, array $keys, array &$out ): void {
		foreach ( $keys as $k ) {
			if ( isset( $settings[ $k ] ) && is_string( $settings[ $k ] ) ) {
				$clean = self::stripTags( self::stripShortcodes( $settings[ $k ] ) );
				if ( '' !== $clean ) {
					$out[] = $clean;
				}
			}
		}
		foreach ( array( 'items', 'tabs', 'slides', 'fields', 'list', 'icon_list', 'price_list' ) as $rep ) {
			if ( ! is_array( $settings[ $rep ] ?? null ) ) {
				continue;
			}
			foreach ( $settings[ $rep ] as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				foreach ( $keys as $k ) {
					if ( isset( $item[ $k ] ) && is_string( $item[ $k ] ) ) {
						$clean = self::stripTags( self::stripShortcodes( $item[ $k ] ) );
						if ( '' !== $clean ) {
							$out[] = $clean;
						}
					}
				}
			}
		}
	}

	private static function stripShortcodes( string $text ): string {
		return function_exists( 'strip_shortcodes' ) ? strip_shortcodes( $text ) : $text;
	}

	private static function stripTags( string $text ): string {
		if ( function_exists( 'wp_strip_all_tags' ) ) {
			return wp_strip_all_tags( $text );
		}
		return trim( strip_tags( (string) preg_replace( '/<!--.*?-->/s', ' ', $text ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- unit test fallback without WordPress
	}
}
