<?php
/**
 * WP-admin toolbox and signpost: everything lives in the panel; here stay the launcher hero and the export
 * download handler (admin-post, since a download needs a real attachment response).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Brand;
use ZeroLingua\Blocks\BlockFormats;
use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\WpmlCompat;
use ZeroLingua\IO\TranslationIo;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;

final class SettingsPage {

	public const CONSOLE_SLUG = 'zero-lingua-console';

	public function __construct(
		private readonly TranslationIo $io,
		private readonly Registry $registry
	) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_zl_export', array( $this, 'handleExport' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueueAssets' ) );
	}

	/**
	 * The launcher is brand-styled (Outfit + the Zerø Lingua paper palette), scoped
	 * to `.zlmig`. Loaded only on our own admin page and the WPML import's.
	 */
	public function enqueueAssets( string $hook ): void {
		// …and the WPML import or embedded console page, whose hook WordPress prefixes with
		// the menu title sanitised in the site's locale: matched by its end.
		if (
			'toplevel_page_zero-lingua' !== $hook
			&& ! str_ends_with( $hook, '_page_zl-wpml-import' )
			&& ! str_ends_with( $hook, '_page_zero-lingua-console' )
		) {
			return;
		}
		if ( (bool) Hooks::filter( 'zero_lingua/load_builder_fonts', \ZeroLingua\Core\SiteOptions::fonts() ) ) { // same GDPR opt-out as the builder panel.
			wp_enqueue_style( 'zl-mig-fonts', 'https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&display=swap', array(), null );
		}
		wp_enqueue_style(
			'zl-mig',
			ZERO_LINGUA_URL . 'assets/wpml-migration.css',
			array(),
			(string) ( @filemtime( ZERO_LINGUA_DIR . 'assets/wpml-migration.css' ) ?: ZERO_LINGUA_VERSION )
		);
	}

	public function menu(): void {
		// Brand mark from the single source ({@see Brand}). Fill-based so WP's
		// svg-painter (which rewrites every fill to the colour scheme) leaves the
		// even-odd hole transparent instead of flooding the ring solid.
		add_menu_page(
			'Zerø Lingua',
			'Zerø Lingua',
			'manage_options',
			'zero-lingua',
			array( $this, 'render' ),
			Brand::dataUri(),
			76
		);
		if ( ! WpmlCompat::wpmlActive() ) {
			add_submenu_page(
				'zero-lingua',
				__( 'Zerø Lingua Console', 'zero-lingua' ),
				__( 'Console', 'zero-lingua' ),
				'manage_options',
				self::CONSOLE_SLUG,
				array( $this, 'renderConsole' )
			);
		}
	}

	public function render(): void {
		echo '<div class="wrap zlmig-scope"><h1>Zerø Lingua <span class="zlmig-version">v' . esc_html( ZERO_LINGUA_VERSION ) . '</span></h1>';
		ImportReview::render();
		\ZeroLingua\Compat\BridgeScan::notice();
		$this->launcher();
		echo '</div>';
	}

	public function renderConsole(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden', 'zero-lingua' ) );
		}
		if ( WpmlCompat::wpmlActive() ) {
			$this->render();
			return;
		}
		echo '<div class="wrap zlmig-scope zlmig-console-wrap">'
			. '<iframe class="zlmig-console-frame" src="' . esc_url( HomeUrl::root() . '?zero-lingua' ) . '" title="' . esc_attr__( 'Zerø Lingua Console', 'zero-lingua' ) . '"></iframe>'
			. '</div>';
	}

	/** First live target language's home, falling back to the first enabled target so freshly set-up sites open the bar too. */
	private function firstLiveHome(): string {
		$fallback = '';
		foreach ( $this->registry->enabled() as $lang ) {
			$code = isset( $lang['code'] ) && is_scalar( $lang['code'] ) ? (string) $lang['code'] : '';
			if ( '' === $code || ! empty( $lang['default'] ) ) {
				continue;
			}
			$prefix = Registry::prefixOf( $lang );
			$home   = ( $this->registry->servesBare( $lang ) || '' === $prefix )
				? HomeUrl::root()
				: HomeUrl::root() . $prefix . '/';
			$url    = $home . '#zl-es=' . rawurlencode( $code );
			if ( $this->registry->isLive( $code ) ) {
				return $url;
			}
			if ( '' === $fallback ) {
				$fallback = $url;
			}
		}
		return $fallback;
	}

	/**
	 * The launcher hero: two doors, bar first, console second (L5481). With no live target the primary is not
	 * printed: the panel is the cold start's home. Hidden while WPML is active (plugin dormant).
	 */
	private function launcher(): void {
		if ( WpmlCompat::wpmlActive() ) {
			return;
		}

		$translate = $this->firstLiveHome();
		wp_enqueue_script( 'zl-launch', ZERO_LINGUA_URL . 'assets/launcher.js', array( 'wp-api-fetch' ), ZERO_LINGUA_VERSION, true );

		echo '<div class="zllaunch">'
			. '<span class="zllaunch__seal">' . Brand::svg( 'currentColor', 'width="22" height="22" aria-hidden="true" focusable="false"' ) . '</span>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG mark with literal attributes.
			. '<h2 class="zllaunch__title">' . esc_html(
				'' !== $translate
					? __( 'translate where the words are', 'zero-lingua' )
					: __( 'start with a language', 'zero-lingua' )
			) . '</h2>'
			. '<div class="zllaunch__desc">' . esc_html(
				'' !== $translate
					? __( 'open your site and translate it in place, on the page itself. The console is still there for languages, AI, the glossary and every translation at once.', 'zero-lingua' )
					: __( 'add a language and the rest follows: AI, the glossary, import/export and every translation, in one console.', 'zero-lingua' )
			) . '</div>'
			. '<div class="zllaunch__doors">';
		if ( '' !== $translate ) {
			echo '<a class="zlmig-btn zlmig-btn--ink zllaunch__cta" href="' . esc_url( $translate ) . '" target="_blank" rel="noopener">'
				. esc_html__( 'Open translation bar', 'zero-lingua' ) . $this->migIcon( 13, 2.0 ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static inline SVG icon with typed numeric dimensions.
		}
		// THE CONSOLE IS THE SECOND DOOR (inside wp-admin, same tab) unless it is the only one.
		echo '<a class="zlmig-btn ' . ( '' !== $translate ? 'zlmig-btn--ghost zllaunch__cta--alt' : 'zlmig-btn--ink' ) . ' zllaunch__cta" href="'
			. esc_url( admin_url( 'admin.php?page=' . self::CONSOLE_SLUG ) ) . '">'
			. esc_html__( 'Open console', 'zero-lingua' ) . '</a>'
			. '</div>';
		if ( BlockFormats::etchActive() ) {
			echo '<div class="zllaunch__alt">' . wp_kses(
				__( 'also inside Etch: open any page in the builder and click the <em>Zerø Lingua</em> button.', 'zero-lingua' ),
				array( 'em' => array() )
			) . '</div>';
		}
		echo '</div>';
		$this->workCard();
		$this->newsCard();
	}

	public static function workKey(): string {
		return 'zl-work-' . get_current_blog_id() . '-' . get_current_user_id();
	}

	private function workCard(): void {
		echo '<section class="zllaunch__news zllaunch__work" hidden data-key="' . esc_attr( self::workKey() ) . '" data-version="' . esc_attr( ZERO_LINGUA_VERSION ) . '">'
			. '<h2 class="zllaunch__news-title">' . esc_html__( 'All content', 'zero-lingua' ) . '</h2>';
		foreach ( $this->registry->enabled() as $lang ) {
			if ( ! empty( $lang['default'] ) || ! is_string( $lang['code'] ?? null ) ) {
				continue;
			}
			$code   = $lang['code'];
			$live   = $this->registry->isLive( $code );
			$prefix = Registry::prefixOf( $lang );
			$home   = ( $this->registry->servesBare( $lang ) || '' === $prefix ) ? HomeUrl::root() : HomeUrl::root() . $prefix . '/';
			$href   = $live ? $home . '#zl-es=' . rawurlencode( $code ) : admin_url( 'admin.php?page=' . self::CONSOLE_SLUG );
			$ext    = $live ? ' target="_blank" rel="noopener"' : '';
			echo '<a class="zllaunch__progress" href="' . esc_url( $href ) . '"' . $ext . ' data-code="' . esc_attr( $code ) . '"><strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal target/rel attributes
				. esc_html( is_string( $lang['native_name'] ?? null ) ? $lang['native_name'] : $code ) . '</strong>'
				. ( $live ? '' : '<span class="zllaunch__prep">' . esc_html__( 'In preparation', 'zero-lingua' ) . '</span>' )
				. '<span class="zllaunch__meter" hidden><i></i></span>'
				. '<span class="zllaunch__counts" hidden><b></b> ' . esc_html__( 'to translate', 'zero-lingua' ) . ' · <b></b> ' . esc_html__( 'to approve', 'zero-lingua' ) . '</span></a>';
		}
		echo '<div class="zllaunch__news-links"><a class="zllaunch__news-link" hidden data-resume href="' . esc_url( HomeUrl::root() . '?zero-lingua' ) . '" target="_blank" rel="noopener">'
			. esc_html__( 'Continue translating', 'zero-lingua' ) . '</a>'
			. '<a class="zllaunch__news-link" data-review hidden href="' . esc_url( BuilderPanel::scopeUrl( 'review' ) ) . '" target="_blank" rel="noopener">'
			. esc_html__( 'Review drafts', 'zero-lingua' ) . '</a></div>'
			. '<button type="button" class="button-link" data-retry hidden>' . esc_html__( 'Retry', 'zero-lingua' ) . '</button>'
			. '<small hidden>' . esc_html__( 'Partial counts', 'zero-lingua' ) . '</small></section>';
	}

	/** Calm brand card below the launcher with current version highlights and web links. */
	private function newsCard(): void {
		if ( array_key_exists( Persisted::FRESH_VER, wp_load_alloptions() ) && ZERO_LINGUA_VERSION === get_option( Persisted::FRESH_VER, '' ) ) {
			return;
		}
		/* translators: %s: current Zerø Lingua version number, e.g. 1.0.0. */
		$heading = sprintf( __( 'What is new in v%s', 'zero-lingua' ), ZERO_LINGUA_VERSION );
		echo '<div class="zllaunch__news" hidden data-news>'
			. '<div class="zllaunch__news-head">'
			. '<h2 class="zllaunch__news-title">' . esc_html( $heading ) . '</h2>'
			. '<button type="button" class="button-link" data-dismiss>' . esc_html__( 'Dismiss', 'zero-lingua' ) . '</button>'
			. '</div>'
			. '<ul class="zllaunch__news-list">'
			. '<li>' . esc_html__( 'Progress matrix in the console with stacked cell bars, per-language column menus, and row batch actions.', 'zero-lingua' ) . '</li>'
			. '<li>' . esc_html__( 'Full-screen URLs workspace to filter, preview, and edit localized slugs and URL bases in one view.', 'zero-lingua' ) . '</li>'
			. '<li>' . esc_html__( 'Risk-ordered translation review and full live console available directly inside wp-admin.', 'zero-lingua' ) . '</li>'
			. '</ul>'
			. '<div class="zllaunch__news-links">'
			. '<a class="zllaunch__news-link" href="https://zerolingua.studio" target="_blank" rel="noopener">'
			. esc_html__( 'Zerø Lingua website', 'zero-lingua' ) . $this->migIcon( 12, 2.0 ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static inline SVG icon with typed numeric dimensions.
			. '<a class="zllaunch__news-link" href="https://zerolingua.studio/changelog/" target="_blank" rel="noopener">'
			. esc_html__( 'Full changelog', 'zero-lingua' ) . $this->migIcon( 12, 2.0 ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static inline SVG icon with typed numeric dimensions.
			. '</div>'
			. '</div>';
	}

	/** The launcher's «opens elsewhere» arrow, an inline stroke icon. */
	private function migIcon( int $size, float $sw ): string {
		return '<svg aria-hidden="true" focusable="false" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="'
			. $sw . '" stroke-linecap="round" stroke-linejoin="round"><path d="M7 17 17 7M9 7h8v8"/></svg>';
	}

	public function handleExport(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden', 'zero-lingua' ) );
		}
		check_admin_referer( 'zl_export' );
		$format = sanitize_key( wp_unslash( $_GET['format'] ?? 'json' ) );
		$lang   = sanitize_key( wp_unslash( $_GET['lang'] ?? '' ) );

		[ $filename, $mime, $content ] = match ( $format ) {
			'xliff' => array( "zero-lingua-{$lang}.xliff", 'application/xml', $this->io->exportXliff( $lang ) ),
			'csv'   => array( "zero-lingua-{$lang}.csv", 'text/csv', $this->io->exportCsv( $lang ) ),
			default => array( 'zero-lingua.json', 'application/json', $this->io->exportJson() ),
		};

		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: ' . $mime . '; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- file download.
		exit;
	}
}
