<?php
/**
 * The HTML seam's switch (auto, always, off) and what auto has seen (L19775) (L21535).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;

final class Mode {

	/** The setting's three values. */
	public const AUTO = 'auto';
	public const ON   = 'on';
	public const OFF  = 'off';

	/** @var array<int,string> */
	public const MODES = array( self::AUTO, self::ON, self::OFF );

	/** What one request does with the seam: runs it, and auto keeps no books. */
	public const RUN = 'run';
	/** Runs it, and a useful pass marks «last useful». */
	public const WATCH = 'watch';
	/** Auto has it off, and this view runs it anyway: a useful pass turns it back on. */
	public const PROBE = 'probe';
	/** Does not run it: no buffer is opened. */
	public const SKIP = 'skip';

	private const SETTING = Persisted::HTML_SEAM_MODE;
	private const STATE   = Persisted::HTML_SEAM_AUTO;

	/** How long a watch lasts with nothing useful before auto switches the seam off. */
	private const DAYS = 30;

	/** One anonymous view in this many runs the seam while auto has it off. */
	private const PROBE_ONE_IN = 100;

	/** «Last useful» is written when the stored one is older than this: one write a day. */
	private const MARK_EVERY = DAY_IN_SECONDS;

	private readonly \Closure $now;
	private readonly \Closure $roll;

	/** What start() decided for this request. */
	private string $plan = self::RUN;

	/** Did this request's pass have something to do? */
	private bool $useful = false;

	/**
	 * @param \Closure():int|null        $now  the clock (tests move it)
	 * @param \Closure(int):int|null     $roll a number from 1 to N (tests fix it)
	 */
	public function __construct( ?\Closure $now = null, ?\Closure $roll = null ) {
		$this->now  = $now ?? static fn(): int => time();
		$this->roll = $roll ?? static fn( int $n ): int => random_int( 1, $n );
	}

	/**
	 * The listeners that send auto back to watching. On EVERY request, not only where the
	 * seam runs: a plugin is activated and a theme switched in wp-admin.
	 */
	public static function register(): void {
		add_action( 'activated_plugin', array( self::class, 'restart' ), 10, 0 );
		add_action( 'switch_theme', array( self::class, 'restart' ), 10, 0 );
	}

	/** The listeners' door to reset(): a new watch, on the real clock. */
	public static function restart(): void {
		( new self() )->reset();
	}

	/** The constant's word, when it has one. */
	public static function constant(): ?bool {
		return defined( 'ZERO_LINGUA_HTML_SEAM' ) ? (bool) constant( 'ZERO_LINGUA_HTML_SEAM' ) : null;
	}

	/** Does the filter turn the seam off for this request? */
	public static function filteredOff(): bool {
		/**
		 * Turn the HTML seam (rung 5 — translating a page by observing its finished HTML) off for this request. `true`
		 * is the default and means «the setting decides». Documented in docs/HOOKS.md.
		 *
		 * @param bool $on True.
		 */
		return ! (bool) Hooks::filter( 'zero_lingua/html_seam', true );
	}

	/** The setting, validated: anything that is not one of the three is auto. */
	public static function setting(): string {
		$mode = get_option( self::SETTING, self::AUTO );
		return is_string( $mode ) && in_array( $mode, self::MODES, true ) ? $mode : self::AUTO;
	}

	/**
	 * Store the setting. Moving TO auto starts a watch: while the seam was forced on or off, auto saw nothing, and
	 * a window measured across that time would switch the seam off on the first view.
	 *
	 * @return bool false when $mode is not one of the three (nothing is written)
	 */
	public function save( string $mode ): bool {
		if ( ! in_array( $mode, self::MODES, true ) ) {
			return false;
		}
		$was = self::setting();
		update_option( self::SETTING, $mode, true );
		if ( self::AUTO === $mode && self::AUTO !== $was ) {
			$this->reset();
		}
		return true;
	}

	/** Is the seam on — for a view that is not a probe? The constant, then the filter, then the setting and, in auto, its state. */
	public function enabled(): bool {
		return self::SKIP !== $this->decide( false );
	}

	/** What THIS request does with the seam. Asked once, at `template_redirect`, for a page a reader is about to read. */
	public function plan( bool $anonymous ): string {
		$this->plan   = $this->decide( $anonymous );
		$this->useful = false;
		return $this->plan;
	}

	private function decide( bool $anonymous ): string {
		$constant = self::constant();
		if ( null !== $constant ) {
			return $constant ? self::RUN : self::SKIP;
		}
		if ( self::filteredOff() ) {
			return self::SKIP;
		}
		$mode = self::setting();
		if ( self::AUTO !== $mode ) {
			return self::ON === $mode ? self::RUN : self::SKIP;
		}
		$state = $this->state();
		if ( ! $anonymous ) {
			return $state['on'] ? self::RUN : self::SKIP;
		}
		if ( $state['on'] ) {
			if ( ! $this->quiet( $state ) ) {
				return self::WATCH;
			}
			// THE ONE WRITE OF THE TRANSITION: nothing useful for the whole window.
			$this->write(
				array(
					'on'  => false,
					'off' => ( $this->now )(),
				) + $state
			);
		}
		return $this->probed() ? self::PROBE : self::SKIP;
	}

	/** This request's pass found something (HtmlSeam::pass()). */
	public function useful(): void {
		$this->useful = true;
	}

	/**
	 * At `shutdown`, once the bytes are gone: the write a useful pass owes, if any. A
	 * watching site writes «last useful» only when the stored one is a day old; a probe
	 * that found something turns the seam back on.
	 */
	public function settle(): void {
		if ( ! $this->useful || ( self::WATCH !== $this->plan && self::PROBE !== $this->plan ) ) {
			return;
		}
		$this->useful = false;
		$state        = $this->state();
		$now          = ( $this->now )();
		if ( $state['on'] && $now - $state['useful'] < self::MARK_EVERY ) {
			return;
		}
		$this->write(
			array(
				'on'     => true,
				'useful' => $now,
				'off'    => 0,
			) + $state
		);
	}

	/**
	 * BACK TO WATCHING, the window restarted. «Last useful» is kept: it is still the last
	 * time the seam had something to do, and the panel says so.
	 *
	 * @return array{on:bool,since:int,useful:int,off:int,ver:string}
	 */
	public function reset(): array {
		$raw   = get_option( self::STATE, null );
		$state = array(
			'on'     => true,
			'since'  => ( $this->now )(),
			'useful' => is_array( $raw ) ? (int) ( $raw['useful'] ?? 0 ) : 0,
			'off'    => 0,
			'ver'    => self::version(),
		);
		$this->write( $state );
		return $state;
	}

	/**
	 * What the panel paints (Settings → automation).
	 *
	 * @return array<string,mixed>
	 */
	public function status(): array {
		$constant = self::constant();
		$state    = $this->state();
		return array(
			'mode'   => self::setting(),
			// Who decides, when it is not the setting: the constant, or the filter's false.
			'pinned' => null !== $constant ? 'constant' : ( self::filteredOff() ? 'filter' : '' ),
			'on'     => $this->enabled(),
			'auto'   => array(
				'on'     => $state['on'],
				'since'  => $state['since'],
				'useful' => $state['useful'],
				'off'    => $state['off'],
				'days'   => self::days(),
			),
		);
	}

	/**
	 * Auto's state.
	 *
	 * @return array{on:bool,since:int,useful:int,off:int,ver:string}
	 */
	private function state(): array {
		$raw = get_option( self::STATE, null );
		if ( ! is_array( $raw ) || self::version() !== (string) ( $raw['ver'] ?? '' ) ) {
			return $this->reset();
		}
		return array(
			'on'     => (bool) ( $raw['on'] ?? true ),
			'since'  => (int) ( $raw['since'] ?? 0 ),
			'useful' => (int) ( $raw['useful'] ?? 0 ),
			'off'    => (int) ( $raw['off'] ?? 0 ),
			'ver'    => self::version(),
		);
	}

	/**
	 * Nothing useful for the whole window.
	 *
	 * @param array{on:bool,since:int,useful:int,off:int,ver:string} $state
	 */
	private function quiet( array $state ): bool {
		return ( $this->now )() - max( $state['since'], $state['useful'] ) >= self::days() * DAY_IN_SECONDS;
	}

	private function probed(): bool {
		/**
		 * While auto has the HTML seam off, one anonymous front-end view in this many runs it anyway, and turns it
		 * back on if it finds something. 0 never probes. Documented in docs/HOOKS.md.
		 *
		 * @param int $one_in 100.
		 */
		$raw    = Hooks::filter( 'zero_lingua/html_seam_auto_probe', self::PROBE_ONE_IN );
		$one_in = is_scalar( $raw ) ? (int) $raw : 0;
		return $one_in > 0 && 1 === ( $this->roll )( $one_in );
	}

	private static function days(): int {
		/**
		 * How many days auto watches with nothing useful before it switches the HTML seam
		 * off. Documented in docs/HOOKS.md.
		 *
		 * @param int $days 30.
		 */
		$raw = Hooks::filter( 'zero_lingua/html_seam_auto_days', self::DAYS );
		return max( 1, is_scalar( $raw ) ? (int) $raw : 0 );
	}

	private static function version(): string {
		return defined( 'ZERO_LINGUA_VERSION' ) ? (string) constant( 'ZERO_LINGUA_VERSION' ) : '';
	}

	/** @param array{on:bool,since:int,useful:int,off:int,ver:string} $state */
	private function write( array $state ): void {
		update_option( self::STATE, $state, true );
	}
}
