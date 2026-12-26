<?php
/**
 * WordPress implementation of Translate\HtmlSanitizer.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Render;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Translate\HtmlSanitizer;
use ZeroLingua\Translate\Resolver;

final class WordPressHtmlSanitizer implements HtmlSanitizer {

	/** @var array<string,array<string,mixed>>|null Cached base allowed-HTML map when unfiltered. */
	private ?array $allowed_base = null;

	/** @var array<string,array<string,mixed>>|null Cached allowed-HTML map with translate allowed. */
	private ?array $allowed_translate = null;

	public function sanitizeHtml( string $html ): string {
		if ( ! function_exists( 'wp_kses' ) ) {
			return $html;
		}
		if ( Resolver::nothingForKses( $html ) ) {
			return $html;
		}
		$no_filters = empty( $GLOBALS['wp_filter']['wp_kses_allowed_html'] )
			&& empty( $GLOBALS['wp_filter']['zero_lingua/translation_allowed_html'] );
		if ( $no_filters ) {
			if ( null === $this->allowed_base ) {
				$this->allowed_base = self::filterAllowed( wp_kses_allowed_html( 'post' ) );
			}
			if ( ! \ZeroLingua\Translate\NoTranslate::mentioned( $html ) ) {
				return wp_kses( $html, $this->allowed_base );
			}
			if ( null === $this->allowed_translate ) {
				$this->allowed_translate = self::filterAllowed( Resolver::allowedFor( 'translate="no"', $this->allowed_base ) );
			}
			return wp_kses( $html, $this->allowed_translate );
		}
		$default = wp_kses_allowed_html( 'post' );
		$allowed = Hooks::filter( 'zero_lingua/translation_allowed_html', $default );
		/** @var array<string,mixed> $map */
		$map = is_array( $allowed ) ? $allowed : $default;
		return wp_kses( $html, self::filterAllowed( Resolver::allowedFor( $html, $map ) ) );
	}

	/**
	 * @param array<string,mixed> $allowed
	 * @return array<string,array<string,mixed>>
	 */
	private static function filterAllowed( array $allowed ): array {
		$filtered = array();
		foreach ( $allowed as $tag => $attrs ) {
			if ( is_array( $attrs ) || true === $attrs ) {
				$filtered[ $tag ] = is_array( $attrs ) ? $attrs : array();
			}
		}
		return $filtered;
	}

	public function stripAllTags( string $text ): string {
		if ( function_exists( 'wp_strip_all_tags' ) ) {
			return wp_strip_all_tags( $text );
		}
		$clean = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text );
		return trim( strip_tags( is_string( $clean ) ? $clean : $text ) );
	}

	/**
	 * @return list<string>
	 */
	public function allowedProtocols(): array {
		if ( ! function_exists( 'wp_allowed_protocols' ) ) {
			return array( 'http', 'https' );
		}
		$protocols = array();
		foreach ( wp_allowed_protocols() as $protocol ) {
			if ( is_string( $protocol ) ) {
				$protocols[] = $protocol;
			}
		}
		return $protocols;
	}
}
