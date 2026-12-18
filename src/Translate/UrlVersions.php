<?php
/**
 * The URLs a person chose for this language, as this render served them (Resolver::swapValue()
 * with `$is_url`), so the serve-time link pass (Frontend\ServedLinks) leaves them alone: the
 * translator's deliberate version wins over the automatic one. Keyed by the normalised URL, so
 * another link to the same URL on the page is left alone too (safe). Per request, never stored:
 * the link pass runs at `ob_end`, after every block was translated.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

final class UrlVersions {

	/** The one dynamic base a per-language destination is written with. */
	private const HOME_EXPRESSION = '{site.home_url}';

	/** @var array<string,true> */
	private array $urls = array();

	/** Record a URL a per-language version put on this page. */
	public function note( string $url ): void {
		$key = self::key( $url );
		if ( '' === $key ) {
			return;
		}
		$this->urls[ $key ] = true;
		if ( str_starts_with( $key, self::HOME_EXPRESSION ) && function_exists( 'home_url' ) ) {
			$this->urls[ self::key( (string) home_url() . substr( $key, strlen( self::HOME_EXPRESSION ) ) ) ] = true;
		}
	}

	/** Was this href put on the page by a per-language version? */
	public function has( string $href ): bool {
		return array() !== $this->urls && isset( $this->urls[ self::key( $href ) ] );
	}

	/** Nothing chosen on this render — the answer on nearly every page. */
	public function isEmpty(): bool {
		return array() === $this->urls;
	}

	/** How many are noted — asked before and after the HTML seam's pass (Seam\PassMemo: a pass that noted one is not «nothing»). */
	public function count(): int {
		return count( $this->urls );
	}

	private static function key( string $url ): string {
		return trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
