<?php
/**
 * Host HTML sanitization adapter for the portable Translate core.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

interface HtmlSanitizer {

	/**
	 * Sanitize served translated HTML against XSS/script-execution vectors.
	 */
	public function sanitizeHtml( string $html ): string;

	/**
	 * Strip all HTML tags from a plain-text sink value (like wp_strip_all_tags()).
	 */
	public function stripAllTags( string $text ): string;

	/**
	 * Return the lowercase URI scheme allowlist (e.g. ['http', 'https', 'mailto', ...]).
	 *
	 * @return list<string>
	 */
	public function allowedProtocols(): array;
}
