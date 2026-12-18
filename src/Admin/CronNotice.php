<?php
/**
 * What the background work is doing, said to administrators in wp-admin (decisions 4 + 10).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Core\CronFallback;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\Recollector;

final class CronNotice {

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * The sentences, plain text: the silent cron when it is, else the pass.
	 *
	 * @param array{0:int,1:int}|null $pass the pass's [done, total], null while none runs
	 * @param bool                    $dead cron has left a continuation past its grace
	 */
	public static function text( ?array $pass, bool $dead ): string {
		if ( $dead ) {
			return __( 'Some work is waiting because this site\'s scheduled tasks are off. It moves on each time you open wp-admin.', 'zero-lingua' );
		}
		if ( null === $pass ) {
			return '';
		}
		return $pass[1] > 0 ? sprintf(
			/* translators: 1: posts the background pass has done, 2: posts it walks in all. */
			__( 'Getting your existing content ready in the background: %1$s of %2$s done.', 'zero-lingua' ),
			number_format_i18n( min( $pass[0], $pass[1] ) ),
			number_format_i18n( $pass[1] )
		) : __( 'Getting your existing content ready in the background.', 'zero-lingua' );
	}

	/** Has cron been silent for a day (Marco, 05-10) on the pass's continuation, the AI queue's or the scan's? */
	public static function dead( bool $pass ): bool {
		$off = static function ( string $event ): bool {
			$next = wp_next_scheduled( $event );
			return false !== $next && time() - $next > DAY_IN_SECONDS && CronFallback::silent( $next );
		};
		return ( $pass && $off( Persisted::RECOLLECT ) ) || $off( Persisted::AI_QUEUE_RUN ) || $off( Persisted::DETECT_SCAN_RUN );
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$pass = Recollector::progress();
		$dead = self::dead( null !== $pass );
		if ( null === $pass && ! $dead ) {
			Notice::forget( 'cron' );
			return;
		}
		// Dismissed for this news: a silent cron, or this pass (its size), not each step of it.
		$said = $dead ? 'dead' : 'pass|' . $pass[1];
		if ( Notice::dismissed( 'cron', $said ) ) {
			return;
		}
		// What to ask the host, folded (Marco, 05-10): the one technical line, for whoever passes it on.
		$html = Notice::html(
			( $dead ? 'notice-warning' : 'notice-info' ) . ' zl-cron-notice',
			esc_html( self::text( $pass, $dead ) ),
			'',
			Notice::dismissUrl( 'cron', $said ),
			$dead ? '<details><summary>' . esc_html__( 'What to ask your hosting', 'zero-lingua' ) . '</summary><p>' . esc_html__( 'A server cron that calls wp-cron.php every 5 minutes.', 'zero-lingua' ) . '</p></details>' : ''
		);
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html() and here.
	}
}
