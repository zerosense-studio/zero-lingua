<?php
/**
 * The detector's automatic mode (off on every install), offered once to `manage_options` on every wp-admin
 * screen, IdentityNotice's shape: autoloaded rows, dismissible, said again on a new figure.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Detect\AutoMode;
use ZeroLingua\Detect\Scan;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\Verdicts;

final class DetectAutoNotice {

	public const TURN_ON = 'zero_lingua_detect_auto_on';

	public const SCAN = 'zero_lingua_detect_scan';

	public const DISMISS = 'zero_lingua_detect_notice_dismiss';

	/** @var Scan|(\Closure():Scan) */
	private Scan|\Closure $scan;

	/** @param Scan|(\Closure():Scan) $scan */
	public function __construct( Scan|\Closure $scan, private readonly Registry $registry ) {
		$this->scan = $scan;
	}

	private function scan(): Scan {
		if ( $this->scan instanceof \Closure ) {
			$this->scan = ( $this->scan )();
		}
		return $this->scan;
	}

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_filter( 'heartbeat_received', array( $this, 'heartbeat' ), 10, 2 );
		add_action( 'admin_post_' . self::TURN_ON, array( $this, 'turnOn' ) );
		add_action( 'admin_post_' . self::SCAN, array( $this, 'startScan' ) );
		add_action( 'admin_post_' . self::DISMISS, array( $this, 'dismiss' ) );
	}

	/**
	 * Is there a second language? With one, the detector has nothing to find
	 * (Admin\WrittenScope::available()'s rule); the offer is said once a second language is
	 * added. The registry is the autoloaded languages row.
	 */
	public static function applies( Registry $registry ): bool {
		return count( ContentLanguages::enabledCodes( $registry ) ) > 1;
	}

	/**
	 * THE DECISION, pure: is there something to say that nobody dismissed? The offer while the
	 * mode is off; the scan's figure whether or not it is on.
	 *
	 * @param mixed $state Persisted::DETECT_NOTICE
	 */
	public static function due( $state, bool $auto ): bool {
		$state = is_array( $state ) ? $state : array();
		if ( empty( $state['offer'] ) ) {
			return false;
		}
		if ( $auto && ! isset( $state['found'] ) ) {
			return false;
		}
		return self::signature( $state, $auto ) !== (string) ( $state['dismissed'] ?? '' );
	}

	/**
	 * What a dismissal is about: the mode, and the scan's figure. A new figure is a new notice.
	 *
	 * @param array<string,mixed> $state
	 */
	public static function signature( array $state, bool $auto ): string {
		$found = isset( $state['found'] ) ? ( is_numeric( $state['found'] ) ? (int) $state['found'] : 0 ) : '';
		return ( $auto ? 'on' : 'off' ) . '|' . $found;
	}

	/**
	 * The sentence, without markup: while a scan runs, only how far it is.
	 *
	 * @param array<string,mixed>           $state
	 * @param array<string,int|string>|null $scan Detect\Scan::state() while one runs
	 */
	public static function text( array $state, bool $auto, ?array $scan, bool $ai_unlocked = true ): string {
		if ( null !== $scan ) {
			return self::headline( $state, $scan );
		}
		if ( isset( $state['found'] ) && empty( $state['found'] ) ) {
			return self::headline( $state, null );
		}
		return trim( self::headline( $state, null ) . ' ' . self::explainer( $auto, $ai_unlocked ) );
	}

	/**
	 * WHAT WE FOUND, one sentence: how far the scan is, its figure, or — before any scan — what
	 * it would look for.
	 *
	 * @param array<string,mixed>           $state
	 * @param array<string,int|string>|null $scan Detect\Scan::state() while one runs
	 */
	public static function headline( array $state, ?array $scan ): string {
		if ( null !== $scan ) {
			$total = (int) ( $scan['total'] ?? 0 );
			if ( $total <= 0 ) {
				return __( 'Checking your pages…', 'zero-lingua' );
			}
			return sprintf(
				/* translators: 1: pages checked so far, 2: pages in all. «Pages» counts posts, products and categories alike. */
				__( 'Checking %1$s of %2$s pages…', 'zero-lingua' ),
				number_format_i18n( min( (int) ( $scan['done'] ?? 0 ), $total ) ),
				number_format_i18n( $total )
			);
		}
		if ( ! isset( $state['found'] ) ) {
			return __( 'Some of your pages may be written in a language other than your main one; we can check and show you which.', 'zero-lingua' );
		}
		$found = is_numeric( $state['found'] ) ? (int) $state['found'] : 0;
		if ( 0 === $found ) {
			return __( 'Nothing to change: every page is written in your main language.', 'zero-lingua' );
		}
		return sprintf(
			/* translators: %s: how many pages (posts, products and categories alike) look written in another language than the site's main one. */
			_n( 'Found %s page written in a language other than your main one.', 'Found %s pages written in a language other than your main one.', $found, 'zero-lingua' ),
			number_format_i18n( $found )
		);
	}

	/** WHAT THE AUTOMATIC MODE WOULD DO, for a site that has it off; '' when it is on. */
	public static function explainer( bool $auto, bool $ai_unlocked = true ): string {
		if ( $auto ) {
			return '';
		}
		return $ai_unlocked
			? __( 'Automatic mode, if you want it, makes your main language the original for the clear cases, with an AI draft, and keeps what you wrote as its translation; you can undo it from the console.', 'zero-lingua' )
			: __( 'Automatic mode, if you want it, makes your main language the original for the clear cases and keeps what you wrote as its translation; you can undo it from the console.', 'zero-lingua' );
	}

	public function render(): void {
		$html = $this->markup();
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part escaped in markup() and in Notice::html().
		$live = '' !== $html && $this->scan()->running();
		if ( '' !== $html ) {
			$this->inBlockEditor( $live );
		}
		if ( $live ) {
			// Live while the scan runs: the heartbeat asks every few seconds (its request also spawns
			// the cron run that moves the scan) and its answer replaces the notice, until the end.
			wp_enqueue_script( 'heartbeat' );
			wp_add_inline_script( 'heartbeat', 'jQuery(function($){var d=$(document);wp.heartbeat.interval("fast");d.on("heartbeat-send.zlScan",function(e,o){o.zl_detect_scan=1}).on("heartbeat-tick.zlScan",function(e,r){r=r.zl_detect_scan;if(!r)return;$(".zl-detect-notice").replaceWith(r.html);if(r.scanning){wp.heartbeat.interval("fast")}else{d.off(".zlScan")}})});' );
		}
	}

	/**
	 * The block editor hides wp-admin notices: the same notice, read from its hidden markup, goes
	 * to the editor's own list (core/notices), its links as the actions. Redone on each heartbeat
	 * while a scan runs, so «Checking N of M» stays live there too.
	 */
	private function inBlockEditor( bool $live ): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! $screen->is_block_editor() ) {
			return;
		}
		$handle = 'zero-lingua-detect-notice-editor';
		wp_register_script( $handle, false, array( 'jquery', 'wp-data', 'wp-notices', 'wp-dom-ready' ), ZERO_LINGUA_VERSION, true );
		wp_enqueue_script( $handle );
		wp_add_inline_script(
			$handle,
			<<<'JS'
const zlDetectNotice = () => {
	const notice = document.querySelector('.zl-detect-notice');
	const notices = wp.data.dispatch('core/notices');
	if (!notice) {
		notices.removeNotice('zl-detect-notice');
		return;
	}
	const actions = Array.from(notice.querySelectorAll('a'), (link) => ({ label: link.textContent, url: link.href }));
	const msg = notice.querySelector('p');
	notices.createNotice('info', msg ? msg.textContent : '', { id: 'zl-detect-notice', isDismissible: false, actions });
};
wp.domReady(zlDetectNotice);
JS
			. ( $live ? "jQuery(document).on('heartbeat-tick.zlScan', () => setTimeout(zlDetectNotice));" : '' )
		);
	}

	/**
	 * `heartbeat_received` from a page showing the scan running: the notice as it stands now.
	 *
	 * @param array<string,mixed> $response
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public function heartbeat( $response, $data ) {
		if ( is_array( $data ) && ! empty( $data['zl_detect_scan'] ) && current_user_can( 'manage_options' ) ) {
			$response['zl_detect_scan'] = array(
				'html'     => $this->markup(),
				'scanning' => $this->scan()->running(),
			);
		}
		return $response;
	}

	/** The notice's markup, '' when there is nothing to say to this person. */
	private function markup(): string {
		if ( ! current_user_can( 'manage_options' ) || ! self::applies( $this->registry ) ) {
			return '';
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null !== $screen && ( $screen->is_block_editor() || 'edit-tags' === $screen->base || str_ends_with( (string) $screen->id, '_page_' . SettingsPage::CONSOLE_SLUG ) || str_ends_with( (string) $screen->id, '_page_' . TextsPage::SLUG ) ) ) {
			return '';
		}
		// DISMISSED, IT COUNTS NOTHING: whether the row's own figure is still the one somebody
		// dismissed is asked before the figure is refreshed. A figure that moved since stays
		// unsaid until a scan writes a new one (or the mode changes).
		$state = AutoMode::notice();
		$auto  = AutoMode::on();
		if ( ! self::due( $state, $auto ) ) {
			return '';
		}
		$state = $this->withLiveFigure( $state );
		if ( ! self::due( $state, $auto ) ) {
			return '';
		}
		// Before foreign pages are found, stay quiet everywhere except Overview (Marco, 16-12).
		$scan = $this->scan()->state();
		if ( null !== $screen && null === $scan && empty( $state['found'] ) && 'toplevel_page_zero-lingua' !== (string) $screen->id ) {
			return '';
		}
		// The scan's row, primed on wp-admin (Core\Plugin), not its cron event: a cron run
		// unschedules the event while it works, and the notice then offered to scan again.
		$links = array();
		if ( null === $scan ) {
			$show = isset( $state['found'] ) ? ( empty( $state['found'] ) ? '' : $this->listUrl() ) : wp_nonce_url( admin_url( 'admin-post.php?action=' . self::SCAN ), self::SCAN );
			if ( '' !== $show ) {
				$links[] = Notice::button( $show, __( 'Show me which pages', 'zero-lingua' ) );
			}
			$none = isset( $state['found'] ) && empty( $state['found'] );
			if ( ! $auto && ! $none ) {
				$links[] = sprintf( '<a href="%s">%s</a>', esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::TURN_ON ), self::TURN_ON ) ), esc_html__( 'Turn on automatic mode', 'zero-lingua' ) );
			}
		}
		$ai_on = class_exists( \ZeroLingua\License\License::class ) && ( new \ZeroLingua\License\License() )->knownUnlocked();
		return Notice::html( 'notice-info zl-detect-notice', esc_html( self::text( $state, $auto, $scan, $ai_on ) ), implode( ' ', $links ), wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS ), self::DISMISS ) );
	}

	/**
	 * The figure as the list counts it (Store\Verdicts::countOffDefault()), recounted and written
	 * back only after Detect\AutoMode::figureMoved() or a default change, since the count joins
	 * zl_lang_verdicts to both meta tables. A site that never scanned keeps no figure.
	 *
	 * @param array<string,mixed> $state
	 * @return array<string,mixed>
	 */
	private function withLiveFigure( array $state ): array {
		if ( ! isset( $state['found'] ) ) {
			return $state;
		}
		$raw_default = $this->registry->default()['code'] ?? '';
		$default     = is_scalar( $raw_default ) ? (string) $raw_default : '';
		if ( empty( $state['stale'] ) && $default === ( $state['default'] ?? null ) ) {
			return $state;
		}
		AutoMode::counted( ( new Verdicts() )->countOffDefault( $default ), $default );
		return AutoMode::notice();
	}

	/**
	 * Where the figure points: the console's «Written language» scope, the one list that holds
	 * posts, products and terms together — which is what the figure counts.
	 */
	private function listUrl(): string {
		return BuilderPanel::scopeUrl( 'written' );
	}

	public function turnOn(): void {
		$this->guard( self::TURN_ON );
		AutoMode::set( true );
		$this->back();
	}

	public function startScan(): void {
		$this->guard( self::SCAN );
		$scan = $this->scan();
		if ( ! $scan->running() ) {
			$scan->start();
		}
		$this->back();
	}

	/** Dismissed for THIS mode and THIS figure, for the whole site. */
	public function dismiss(): void {
		$this->guard( self::DISMISS );
		$state              = AutoMode::notice();
		$state['dismissed'] = self::signature( $state, AutoMode::on() );
		update_option( Persisted::DETECT_NOTICE, $state, true );
		$this->back();
	}

	/**
	 * A PERSON CHOSE THE MODE IN THE PANEL (RestApi\WrittenRoutes::auto()), and that answers this notice for the
	 * mode chosen and the figure as it stands, as «Dismiss» would.
	 */
	public static function answered( bool $auto ): void {
		$state = AutoMode::notice();
		if ( empty( $state['offer'] ) ) {
			return;
		}
		$state['dismissed'] = self::signature( $state, $auto );
		update_option( Persisted::DETECT_NOTICE, $state, true );
	}

	private function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot do that.', 'zero-lingua' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	private function back(): void {
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
