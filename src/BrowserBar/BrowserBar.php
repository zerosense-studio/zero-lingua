<?php
/**
 * A bar that offers the visitor's browser language or a return when a page is unavailable in the language they
 * were browsing, never a redirect (L27017).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\BrowserBar;

use ZeroLingua\Core\Plugin;
use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Lang\Availability;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\LocalizedUrl;

final class BrowserBar {

	private const SCRIPT = 'assets/browser-bar.js';

	public function __construct(
		private readonly ?Registry $registry = null,
		private readonly ?LocalizedUrl $urls = null,
		private readonly ?Availability $availability = null
	) {}

	public static function active( ?Availability $availability = null ): bool {
		return SiteOptions::browserBar()
			|| ( SiteOptions::returnBar() && ( null === $availability || $availability->restricts() ) );
	}

	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function enqueue(): void {
		$browser = SiteOptions::browserBar();
		$return  = SiteOptions::returnBar() && ( null === $this->availability || $this->availability->restricts() );
		if ( ! $browser && ! $return ) {
			return;
		}
		$ver = static fn( string $f ): string => (string) ( @filemtime( ZERO_LINGUA_DIR . $f ) ?: ZERO_LINGUA_VERSION ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		wp_enqueue_script( 'zl-browser-bar', ZERO_LINGUA_URL . self::SCRIPT, array(), $ver( self::SCRIPT ), array( 'strategy' => 'defer', 'in_footer' => true ) );
		// Where the visitor's words are (bin/i18n.sh: one JSON per script and locale) and the sheet, loaded only to show.
		$data = array(
			'words'   => ZERO_LINGUA_URL . 'languages/zero-lingua-{locale}-' . md5( self::SCRIPT ) . '.json',
			'css'     => ZERO_LINGUA_URL . 'assets/browser-bar.css?ver=' . $ver( 'assets/browser-bar.css' ),
			'locales' => Plugin::FAMILY,
			'browser' => $browser,
			'return'  => $return,
		);
		if ( $return && null !== $this->registry && null !== $this->urls ) {
			$data['langs'] = self::liveLangs( $this->registry, $this->urls );
		}
		wp_add_inline_script( 'zl-browser-bar', 'window.zlBrowserBar = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * Live languages' hreflang tags and home URLs for referrer recognition and home return links.
	 *
	 * @return list<array{tag:string,home:string}>
	 */
	private static function liveLangs( Registry $registry, LocalizedUrl $urls ): array {
		$out = array();
		foreach ( $registry->live() as $lang ) {
			$out[] = array(
				'tag'  => $registry->hreflang( $lang ),
				'home' => $urls->forArchive( '', $lang ),
			);
		}
		return $out;
	}
}
