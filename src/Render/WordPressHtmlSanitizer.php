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

	public function sanitizeHtml( string $html ): string {
		if ( ! function_exists( 'wp_kses' ) ) {
			return $html;
		}
		if ( Resolver::nothingForKses( $html ) ) {
			return $html;
		}
		$default = wp_kses_allowed_html( 'post' );
		$allowed = Hooks::filter( 'zero_lingua/translation_allowed_html', $default );
		/** @var array<string,mixed> $map */
		$map      = is_array( $allowed ) ? $allowed : $default;
		$filtered = array();
		foreach ( Resolver::allowedFor( $html, $map ) as $tag => $attrs ) {
			if ( is_array( $attrs ) || true === $attrs ) {
				$filtered[ $tag ] = is_array( $attrs ) ? $attrs : array();
			}
		}
		return wp_kses( $html, $filtered );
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
