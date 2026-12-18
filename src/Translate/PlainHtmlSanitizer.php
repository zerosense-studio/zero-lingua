<?php
/**
 * Fail-closed pure-PHP fallback HtmlSanitizer for Translate\Resolver outside WordPress.
 * Strips markup and HTML-escapes the result; hosts that allow inline HTML (WordPress via
 * WordPressHtmlSanitizer, or an edge runtime) must inject a parser-backed HtmlSanitizer.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

final class PlainHtmlSanitizer implements HtmlSanitizer {

	public function sanitizeHtml( string $html ): string {
		if ( Resolver::nothingForKses( $html ) ) {
			return $html;
		}
		return htmlspecialchars( $this->stripAllTags( $html ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8', false );
	}

	public function stripAllTags( string $text ): string {
		$clean = preg_replace( '@<(script|style)\b[^>]*>[^<]*(?:<(?!/?\1\b)[^<]*)*</\1>@si', '', $text );
		if ( ! is_string( $clean ) ) {
			return '';
		}
		$clean = preg_replace( '@<(?:script|style)\b[^>]*>[\s\S]*$@si', '', $clean );
		if ( ! is_string( $clean ) ) {
			return '';
		}
		return trim( strip_tags( $clean ) );
	}

	/**
	 * @return list<string>
	 */
	public function allowedProtocols(): array {
		return array( 'http', 'https', 'mailto', 'tel' );
	}
}
