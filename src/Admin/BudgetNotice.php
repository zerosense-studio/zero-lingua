<?php
/**
 * The monthly AI budget, said in wp-admin, because the spending that most needs a witness happens with nobody
 * in the panel (queue, HTML seam, night batches).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\AI\AiSettings;
use ZeroLingua\AI\Usage;
use ZeroLingua\Core\AiQueue;

final class BudgetNotice {

	/** The screens a warning is said on: where an administrator goes on purpose. */
	public const QUIET_SCREENS = array( 'dashboard', 'plugins', 'toplevel_page_zero-lingua' );

	public function __construct(
		private readonly AiSettings $settings,
		private readonly ?AiQueue $queue
	) {}

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * THE DECISION, pure: which notice, if any, a screen gets.
	 *
	 * @param array<string,mixed> $budget Usage::state() for the configured provider.
	 * @param int                 $queued strings waiting in the queue (0 when not asked).
	 * @return string '' | 'warn' | 'over'
	 */
	public static function level( array $budget, int $queued, string $screen ): string {
		$cap = is_numeric( $budget['cap'] ?? null ) ? (int) $budget['cap'] : 0;
		if ( $cap <= 0 ) {
			return '';
		}
		if ( ! empty( $budget['over'] ) ) {
			return ( $queued > 0 || in_array( $screen, self::QUIET_SCREENS, true ) ) ? 'over' : '';
		}
		if ( ! empty( $budget['warn'] ) ) {
			return in_array( $screen, self::QUIET_SCREENS, true ) ? 'warn' : '';
		}
		return '';
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$budget = Usage::state( $this->settings );
		if ( empty( $budget['warn'] ) ) {
			Notice::forget( 'budget' );
			return; // the common case: two autoloaded reads, nothing more
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		// The queue is asked only when the cap is reached: counting its jobs reads
		// every job row, and below the cap the answer changes nothing.
		$queued = ( ! empty( $budget['over'] ) && null !== $this->queue ) ? (int) $this->queue->state()['queued'] : 0;
		$level  = self::level( $budget, $queued, $id );
		if ( '' === $level || Notice::dismissed( 'budget', $level ) ) {
			return;
		}

		// In words for whoever edits the site (Marco, 05-10): no provider, no token figures — the
		// drawer the button opens has both.
		if ( 'warn' === $level ) {
			$text = sprintf(
				/* translators: %s: percentage of the month's AI budget spent. */
				__( 'AI translation has used %s %% of this month’s budget. At 100 %% it stops until next month, unless you raise the budget.', 'zero-lingua' ),
				number_format_i18n( (int) $budget['pct'] )
			);
		} elseif ( $queued > 0 ) {
			$text = sprintf(
				/* translators: %s: texts waiting in the AI queue. */
				_n(
					'AI translation has stopped: this month’s budget is used up. %s text is waiting and goes on by itself next month, or when you raise the budget.',
					'AI translation has stopped: this month’s budget is used up. %s texts are waiting and go on by themselves next month, or when you raise the budget.',
					$queued,
					'zero-lingua'
				),
				number_format_i18n( $queued )
			);
		} else {
			$text = __( 'AI translation has stopped: this month’s budget is used up. It starts again next month, or when you raise the budget.', 'zero-lingua' );
		}

		// The button opens the drawer where the cap lives, on its tab (BuilderPanel's
		// `zl_settings` deep link) — not a page that merely contains a way there.
		$html = Notice::html(
			( 'over' === $level ? 'notice-error' : 'notice-warning' ) . ' zl-budget-notice',
			esc_html( $text ),
			Notice::button( SettingsTabs::url( 'engine' ), __( 'Change the budget ↗', 'zero-lingua' ), true ),
			Notice::dismissUrl( 'budget', $level )
		);
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html() and button().
	}
}
