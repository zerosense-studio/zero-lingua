<?php
/**
 * Editor-only detector for visible human text written inside inline <script> blocks
 * (including Etch `etch-script-*` / base64 `script.code`), so the panel can surface a
 * discrete hint pointing to declarative `data-zl-text-*` attributes. Never runs for
 * anonymous visitors (0 B / 0 CPU on frontRead()).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

final class ScriptTextDetector {

	private const MAX_HINTS = 5;

	/** Common JS/DOM tokens that look like words but are never visible user prose. */
	private const SKIP_WORDS = array(
		'click' => true, 'change' => true, 'input' => true, 'submit' => true, 'keydown' => true,
		'keyup' => true, 'keypress' => true, 'focus' => true, 'blur' => true, 'load' => true,
		'scroll' => true, 'resize' => true, 'mouseenter' => true, 'mouseleave' => true,
		'pointerdown' => true, 'pointerup' => true, 'touchstart' => true, 'touchend' => true,
		'button' => true, 'span' => true, 'div' => true, 'section' => true, 'article' => true,
		'header' => true, 'footer' => true, 'nav' => true, 'main' => true, 'aside' => true,
		'true' => true, 'false' => true, 'null' => true, 'undefined' => true, 'none' => true,
		'block' => true, 'flex' => true, 'grid' => true, 'inline' => true, 'hidden' => true,
		'visible' => true, 'active' => true, 'open' => true, 'closed' => true, 'selected' => true,
		'disabled' => true, 'checked' => true, 'auto' => true, 'inherit' => true, 'initial' => true,
		'utf-8' => true, 'module' => true, 'script' => true, 'style' => true, 'text' => true,
		'html' => true, 'json' => true, 'GET' => true, 'POST' => true, 'PUT' => true, 'DELETE' => true,
	);

	/**
	 * Scan rendered HTML for author inline <script> blocks writing visible text literals.
	 *
	 * @return list<string> up to MAX_HINTS unique short sample strings
	 */
	public static function inHtml( string $html ): array {
		if ( ! str_contains( $html, '<script' ) ) {
			return array();
		}
		if ( ! preg_match_all( '#<script\b([^>]*)>(.*?)</script>#is', $html, $matches, PREG_SET_ORDER ) ) {
			return array();
		}
		$hints = array();
		foreach ( $matches as $m ) {
			$tag = (string) $m[1];
			$js  = (string) $m[2];
			if ( '' === trim( $js ) || self::skipScriptTag( $tag ) ) {
				continue;
			}
			foreach ( self::inCode( $js ) as $sample ) {
				$hints[ $sample ] = true;
				if ( count( $hints ) >= self::MAX_HINTS ) {
					return array_keys( $hints );
				}
			}
		}
		return array_keys( $hints );
	}

	/**
	 * Scan a parsed block tree for Etch base64 `attrs.script.code` scripts writing visible text.
	 *
	 * @param array<int,mixed> $blocks
	 * @return list<string>
	 */
	public static function inBlocks( array $blocks ): array {
		$hints = array();
		self::walkBlocks( $blocks, $hints );
		return array_values( array_map( 'strval', array_keys( $hints ) ) );
	}

	/**
	 * Extract candidate visible human-text string literals written to DOM sinks or UI button builders.
	 *
	 * @return list<string> up to MAX_HINTS unique samples
	 */
	public static function inCode( string $js ): array {
		if ( '' === trim( $js ) ) {
			return array();
		}
		$found    = array();
		$patterns = array(
			// Direct DOM text/attribute sinks: el.textContent = "...", el.placeholder = '...'
			'/\.(?:textContent|innerText|innerHTML|placeholder|title)\s*=\s*(["\'])((?:\\\\.|(?!\1)[^\\\\\r\n]){2,120})\1/',
			// setAttribute('aria-label'|'title'|'placeholder'|'alt', '...')
			'/\.setAttribute\s*\(\s*["\'](?:aria-label|aria-description|title|placeholder|alt)["\']\s*,\s*(["\'])((?:\\\\.|(?!\1)[^\\\\\r\n]){2,120})\1/',
			// createTextNode("...") / alert("...") / confirm("...")
			'/\b(?:createTextNode|alert|confirm)\s*\(\s*(["\'])((?:\\\\.|(?!\1)[^\\\\\r\n]){2,120})\1/',
			// UI builder helpers like makeButton("Todas", ...) / createButton("Show all", ...)
			'/\b(?:make|create|build|add|render)(?:Button|Btn|Tab|Chip|Label|Pill|Link|Badge|Item)\s*\(\s*(["\'])((?:\\\\.|(?!\1)[^\\\\\r\n]){2,120})\1/i',
		);
		foreach ( $patterns as $pattern ) {
			if ( ! preg_match_all( $pattern, $js, $hits ) ) {
				continue;
			}
			foreach ( $hits[2] as $raw ) {
				$clean = self::cleanLiteral( (string) $raw );
				if ( null !== $clean ) {
					$found[ $clean ] = true;
					if ( count( $found ) >= self::MAX_HINTS ) {
						return array_keys( $found );
					}
				}
			}
		}
		return array_keys( $found );
	}

	private static function skipScriptTag( string $tag ): bool {
		if ( 1 === preg_match( '/\bsrc\s*=/i', $tag ) ) {
			return true;
		}
		if ( 1 === preg_match( '/\btype\s*=\s*["\']\s*(?:application\/(?:ld\+)?json|speculationrules|importmap|text\/template)\b/i', $tag ) ) {
			return true;
		}
		if ( 1 === preg_match( '/\bid\s*=\s*["\']([^"\']+)["\']/i', $tag, $id ) ) {
			$name = strtolower( $id[1] );
			if ( str_starts_with( $name, 'zl-' )
				|| str_starts_with( $name, 'wp-' )
				|| str_ends_with( $name, '-js-extra' )
				|| str_ends_with( $name, '-js-before' )
				|| str_ends_with( $name, '-js-after' )
				|| str_ends_with( $name, '-js-translations' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<int,mixed>    $blocks
	 * @param array<string,true>  $hints
	 */
	private static function walkBlocks( array $blocks, array &$hints ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || count( $hints ) >= self::MAX_HINTS ) {
				continue;
			}
			$code = $block['attrs']['script']['code'] ?? null;
			if ( is_string( $code ) && '' !== trim( $code ) ) {
				$decoded = base64_decode( $code, true );
				if ( is_string( $decoded ) && '' !== trim( $decoded ) ) {
					foreach ( self::inCode( $decoded ) as $sample ) {
						$hints[ $sample ] = true;
						if ( count( $hints ) >= self::MAX_HINTS ) {
							return;
						}
					}
				}
			}
			if ( is_array( $block['innerBlocks'] ?? null ) ) {
				self::walkBlocks( $block['innerBlocks'], $hints );
			}
		}
	}

	private static function cleanLiteral( string $raw ): ?string {
		$text = trim( wp_strip_all_tags( stripcslashes( $raw ) ) );
		if ( '' === $text || mb_strlen( $text ) < 2 ) {
			return null;
		}
		// Must contain at least one letter (any script).
		if ( 1 !== preg_match( '/\p{L}/u', $text ) ) {
			return null;
		}
		if ( isset( self::SKIP_WORDS[ $text ] ) || isset( self::SKIP_WORDS[ strtolower( $text ) ] ) ) {
			return null;
		}
		// Skip URLs, selectors, HTML/template placeholders, and machine identifiers without spaces.
		if ( 1 === preg_match( '~^(?:https?://|mailto:|tel:|/|[#.@\[{])~i', $text ) ) {
			return null;
		}
		if ( ! str_contains( $text, ' ' ) && ( 1 === preg_match( '/^[a-z][a-z0-9]*(?:[-_][a-z0-9]+)+$/', $text ) || 1 === preg_match( '/^[a-z]+[A-Z][a-zA-Z0-9]*$/', $text ) ) ) {
			return null;
		}
		return mb_strlen( $text ) > 60 ? mb_substr( $text, 0, 57 ) . '...' : $text;
	}
}
