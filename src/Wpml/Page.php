<?php
/**
 * The WPML import's admin page: the CLI's runners, one step per click (Brief: the check first).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\RequestText;
use ZeroLingua\Core\WpmlCompat;
use ZeroLingua\Store\WriteLog;

final class Page {

	private const SLUG = 'zl-wpml-import';

	/** The transient, per person, holding what the last action said (back()); named like SourceAsk's, it expires on its own. */
	private const SAID = 'zero_lingua_wpml_said_';

	/** No sign for QUIET with the lock free: the job died. No sign for SLOW with it held: still working, slowly. */
	private const QUIET = 120;
	private const SLOW  = 600;

	public function __construct( private readonly Commands $commands ) {}

	public function register(): void {
		add_action(
			'admin_menu',
			function (): void {
				$hook = add_submenu_page( 'zero-lingua', __( 'WPML import', 'zero-lingua' ), __( 'WPML import', 'zero-lingua' ), 'manage_options', self::SLUG, array( $this, 'render' ) );
				if ( is_string( $hook ) ) {
					add_action( 'load-' . $hook, array( $this, 'handle' ) );
					add_action( 'admin_print_styles-' . $hook, array( \ZeroLingua\Admin\SettingsPage::class, 'enqueueBrandStyles' ) );
				}
			},
			20 // after Zerø Lingua's own menu (SettingsPage::menu or Setup::menu) has made the parent
		);
	}

	/** On every load of the page: the action posted, if any. Nothing heavy runs on a GET (W-12). */
	public function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// A whole plan is built in memory before any step writes: 190–280 MB measured on a shop
		// with the CLI (docs/PERF-ESTABILIDAD.md), above wp-admin's default 256M.
		add_filter( 'zl_wpml_import_memory_limit', static fn(): string => '512M' );
		wp_raise_memory_limit( 'zl_wpml_import' );
		$action = sanitize_key( (string) wp_unslash( $_POST['zl_wpml'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification -- verified below, per action.
		if ( '' === $action ) {
			return;
		}
		check_admin_referer( 'zl_wpml_' . $action );
		if ( self::busy() ) { // a second click, or WP-CLI working: said, not in red
			$this->back( '', __( 'Another step or check of this import is working now (from this page or WP-CLI). This page shows it when it ends.', 'zero-lingua' ) );
		}
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- some hosts forbid it; the run then lives with their limit.
		ignore_user_abort( true );
		$last        = $this->last();
		$last_report = is_array( $last['report'] ?? null ) ? $last['report'] : array();
		$run         = self::str( $last['run'] ?? '' );
		$report      = array();
		if ( in_array( $action, array( 'check', 'import', 'continue', 'close' ), true ) ) {
			do_action( 'wpml_switch_language', ( new Source() )->defaultLanguage() ); // WPML answers in the default language, as it does to the CLI
		}
		try {
			if ( 'check' === $action ) { // after the page is sent: 190–280 MB and seconds to minutes (L26768)
				$brief = (array) Brief::saved();
				update_option( Persisted::WPML_BRIEF, array( 'checking' => time() ) + array_diff_key( $brief, array( 'failed' => 1, 'beat' => 1 ) ), false );
				$this->later(
					fn() => $this->commands->runPlan(),
					static function ( string $said ): void {
						$now = (array) Brief::saved(); // a check saved meanwhile is not overwritten; a second one just started, refused, says nothing
						if ( isset( $now['checking'] ) && Commands::BUSY !== $said ) {
							update_option( Persisted::WPML_BRIEF, array( 'failed' => $said ) + array_diff_key( $now, array( 'checking' => 1 ) ), false );
						}
					}
				);
			} elseif ( 'import' === $action && ! $this->open( $last ) && ! Brief::fresh( Brief::saved(), ( new Source() )->fingerprint(), time() ) ) {
				$this->back( __( 'Check your site first: the import needs a check of the site as it is now, from the last 24 hours.', 'zero-lingua' ) );
			} elseif ( 'continue' === $action && ! empty( $last['running'] ) ) {
				$allowed = array_merge( Import::STEPS, array( 'undo' ) );
				$steps   = array();
				foreach ( is_array( $last['steps'] ?? null ) ? $last['steps'] : array() as $s ) {
					if ( is_string( $s ) && in_array( $s, $allowed, true ) ) {
						$steps[] = $s;
					}
				}
				if ( 'stopped' !== self::life( $last ) ) {
					$this->back( '' ); // a second click: the first one's job is on its way
				}
				update_option( Persisted::WPML_IMPORT, array( 'at' => gmdate( 'c' ) ) + $last, false );
				// Two clicks at once: Commands' lock lets one job run; the other's BUSY says nothing.
				$this->later( fn() => array( 'undo' ) === $steps ? $this->commands->runUndo( $run ) : $this->commands->runImport( $run, $steps ), static fn( string $said ): bool => Commands::BUSY !== $said && update_option( Persisted::WPML_IMPORT, array( 'said' => $said ) + (array) get_option( Persisted::WPML_IMPORT, array() ), false ) );
			} elseif ( 'import' === $action ) {
				$report = $this->commands->runImport( $this->open( $last ) ? $run : WriteLog::newRun(), array_values( array_diff( Import::STEPS, array( 'close' ) ) ) );
			} elseif ( 'close' === $action && self::imported( $this->open( $last ), $last_report ) ) {
				$report = $this->commands->runImport( $run, array( 'close' ) );
			} elseif ( 'undo' === $action && $this->open( $last ) ) {
				// The log and the row go with the undo: what it could not put back is said now or never.
				$this->back( self::undoSaid( $this->commands->runUndo( $run ) ) );
			} elseif ( 'keep' === $action && $this->closed( $last ) && ! empty( $last_report['routes'] ) ) {
				$this->commands->runKeep( $run ); // the copies go on WP-cron (Confirm), never in this request
			} elseif ( 'routes' === $action && $this->closed( $last ) && empty( $last_report['routes'] ) ) {
				$this->commands->runRoutes(); // this request has no WPML: closed() asked
			}
			if ( isset( $report['error'] ) ) {
				$this->back( self::str( $report['error'] ) );
			}
		} catch ( \RuntimeException $e ) {
			$this->back( $e->getMessage() );
		}
		$this->back( '' );
	}

	public function render(): void {
		$last   = $this->last();
		$run    = self::str( $last['run'] ?? '' );
		$open   = $this->open( $last );
		$report = is_array( $last['report'] ?? null ) ? $last['report'] : array();
		// What the last action said, kept for this person (back()): the URL carries a flag, never the words (W-12).
		$kept  = get_transient( self::SAID . get_current_user_id() );
		$kept  = is_array( $kept ) && delete_transient( self::SAID . get_current_user_id() ) ? $kept : array();
		$error = '' === RequestText::query( 'zl_error' ) ? '' : self::str( $kept['error'] ?? '' );
		$note  = '' === RequestText::query( 'zl_note' ) ? '' : self::str( $kept['note'] ?? '' );
		// wp-header-end: WordPress moves every admin notice after it, above the card, not under its title.
		echo '<div class="wrap"><hr class="wp-header-end"><div class="zlmig"><div class="zlmig__body"><h1 class="zlmig__title">' . esc_html__( 'Import from WPML', 'zero-lingua' ) . '</h1>';
		foreach ( array_filter( array( $error, self::str( $last['said'] ?? '' ) ) ) as $said ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $said ) . '</p></div>';
		}
		echo '' === $note ? '' : '<div class="notice notice-info inline"><p>' . esc_html( $note ) . '</p></div>';
		$life = empty( $last['running'] ) ? '' : self::life( $last );
		if ( 'stopped' === $life ) {
			$this->stopped( $last );
		} elseif ( '' !== $life ) {
			self::wait( __( 'A step of this import is still working.', 'zero-lingua' ), $life, $last );
		} elseif ( '' === $run && ! ( new Source() )->present() ) {
			\ZeroLingua\Core\WpmlCompat::left(); // the tables are gone: the console's tools menu stops offering this page
			echo '<p class="zlmig__lead">' . esc_html__( 'Nothing to import: WPML left nothing on this site.', 'zero-lingua' ) . '</p>';
		} elseif ( $this->closed( $last ) ) {
			$this->done( $run, $open, $report );
		} else {
			$this->steps( $run, $open, $report );
		}
		echo '</div></div></div>';
	}

	/**
	 * A step whose process died (the lock free, no sign): continue it here, or from a terminal, where
	 * the command can run now that nothing holds the import.
	 *
	 * @param array<string,mixed> $last
	 */
	private function stopped( array $last ): void {
		$steps = (array) ( $last['steps'] ?? array() );
		/* translators: %s: the terminal command that finishes the step, e.g. «wp zero-lingua wpml import --run=3f9a0c1b2d4e --user=<admin> --yes» */
		echo '<p class="zlmig__lead">' . esc_html__( 'The last step stopped before it finished (a time or memory limit). What it wrote is kept: continue it here.', 'zero-lingua' ) . '</p><p class="zlmig__warn">' . esc_html( sprintf( __( 'Or finish it from a terminal, where no page time limit applies: %s', 'zero-lingua' ), self::finish( $last ) ) ) . '</p>';
		$label = in_array( 'undo', $steps, true ) ? __( 'Continue the undo', 'zero-lingua' ) : ( in_array( 'close', $steps, true ) ? __( 'Continue the switch over', 'zero-lingua' ) : __( 'Continue the import', 'zero-lingua' ) );
		$this->button( 'continue', $label, __( 'The step goes on where it stopped. You can leave this page; reload it in a minute.', 'zero-lingua' ) );
	}

	/**
	 * Something works: said in a polite live region, «Refresh» always there (assets/wpml-import.js asks again, and
	 * can be stopped).
	 *
	 * @param array<string,mixed> $last
	 */
	private static function wait( string $said, string $life = 'working', array $last = array() ): void {
		wp_enqueue_script( 'zl-wpml-import', ZERO_LINGUA_URL . 'assets/wpml-import.js', array(), ZERO_LINGUA_VERSION, true );
		if ( 'slow' === $life ) {
			$sign = max( (int) strtotime( self::str( $last['at'] ?? '' ) ), self::num( $last['beat'] ?? 0 ) );
			/* translators: %s: the time of the last sign of the step, such as 10:42 */
			$said .= ' ' . sprintf( __( 'Slower than usual: its last sign was at %s. If nothing moves for long, a process that died may still hold the database lock: restarting PHP frees it, and then you can continue here.', 'zero-lingua' ), wp_date( self::str( get_option( 'time_format' ) ), $sign ) );
		}
		echo '<p class="zlmig__lead" data-zlmig-wait role="status" aria-live="polite">' . esc_html( $said . ' ' . __( 'This page looks again by itself.', 'zero-lingua' ) ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Refresh', 'zero-lingua' ) . '</a> · <button type="button" class="button-link" data-zlmig-stop>' . esc_html__( 'Stop', 'zero-lingua' ) . '</button></p>';
	}

	/**
	 * Before the switch: four steps, the check first (Marco, chat 14-11, design B).
	 *
	 * @param array<string,mixed> $report
	 */
	private function steps( string $run, bool $open, array $report ): void {
		$brief    = (array) Brief::saved();
		$has      = isset( $brief['at'] );
		$life     = isset( $brief['checking'] ) ? self::life( array( 'at' => gmdate( 'c', self::num( $brief['checking'] ) ), 'beat' => $brief['beat'] ?? 0 ) ) : '';
		$checking = '' !== $life && 'stopped' !== $life;
		$fresh    = ! $checking && Brief::fresh( $brief, ( new Source() )->fingerprint(), time() ); // not while a check works: it reads the whole site
		$imported = self::imported( $open, $report );
		echo '<p class="zlmig__lead">' . esc_html__( 'Move your translations from WPML to Zerø Lingua. Your site keeps running on WPML until step 3. Every step can be undone until you keep the result.', 'zero-lingua' ) . '</p><ol class="zlmig__steps">';
		ob_start();
		if ( $checking ) {
			self::wait( __( 'Checking your site…', 'zero-lingua' ), $life, array( 'at' => gmdate( 'c', self::num( $brief['checking'] ?? 0 ) ), 'beat' => $brief['beat'] ?? 0 ) );
		} else {
			if ( isset( $brief['checking'] ) || isset( $brief['failed'] ) ) {
				/* translators: %s: the terminal command that runs the check */
				echo '<p class="zlmig__warn">' . esc_html( ( $brief['failed'] ?? __( 'The check stopped before it finished (a time or memory limit).', 'zero-lingua' ) ) . ' ' . sprintf( __( 'Check again, or run it from a terminal (it keeps the check for this page): %s', 'zero-lingua' ), 'wp zero-lingua wpml plan --user=<admin>' ) ) . '</p>';
			} elseif ( $has && ! $fresh && ! $open ) {
				echo '<p class="zlmig__warn">' . esc_html__( 'This check is more than a day old, or your site changed since: check again before importing.', 'zero-lingua' ) . '</p>';
			}
			$found = $has ? Brief::html( $brief ) : '';
			echo $imported ? '<details class="zlmig__fold"><summary>' . esc_html__( 'What the check found', 'zero-lingua' ) . '</summary>' . $found . '</details>' : $found; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Brief::html() escapes
			if ( ! $open && '' === self::closer() ) { // no way to send the page first: the check runs while it loads
				echo '<p>' . esc_html__( 'This takes about a minute: keep this page open.', 'zero-lingua' ) . '</p>';
			}
			if ( ! $open ) {
				$this->button( 'check', $has ? __( 'Check again', 'zero-lingua' ) : __( 'Check my site', 'zero-lingua' ), '', $has ? 'ghost' : 'ink' );
			}
		}
		/* translators: %s: when the site was checked */
		self::step( 1, __( 'Check your site', 'zero-lingua' ), $has ? sprintf( __( 'checked %s', 'zero-lingua' ), wp_date( self::str( get_option( 'date_format' ) ) . ' ' . self::str( get_option( 'time_format' ) ), self::num( $brief['at'] ?? 0 ) ) ) : __( 'writes nothing · about a minute', 'zero-lingua' ), $open || $has ? 'done' : 'now', (string) ob_get_clean() );
		ob_start();
		if ( $imported ) {
			$m     = is_array( $report['memory'] ?? null ) ? $report['memory'] : array();
			$r_str = is_array( $report['strings'] ?? null ) ? $report['strings'] : array();
			$r_opt = is_array( $report['options'] ?? null ) ? $report['options'] : array();
			$t     = self::num( is_array( $r_str['memory'] ?? null ) ? ( $r_str['memory']['written'] ?? 0 ) : 0 )
				+ self::num( is_array( $r_str['gettext'] ?? null ) ? ( $r_str['gettext']['written'] ?? 0 ) : 0 )
				+ self::num( is_array( $r_str['groups'] ?? null ) ? ( $r_str['groups']['written'] ?? 0 ) : 0 )
				+ self::num( is_array( $r_opt['memory'] ?? null ) ? ( $r_opt['memory']['written'] ?? 0 ) : 0 );
			/* translators: 1: how many translations of the site's content the import wrote, 2: how many theme and plugin texts */
			echo '<p>' . esc_html( sprintf( __( 'Imported: %1$s translations of your content · %2$s theme and plugin texts.', 'zero-lingua' ), number_format_i18n( self::num( $m['written'] ?? 0 ) ), number_format_i18n( $t ) ) ) . '</p>';
			$this->review( $run, $report, '', false );
			$this->button( 'undo', __( 'Undo this import', 'zero-lingua' ), __( 'Everything this import changed is put back.', 'zero-lingua' ), 'ghost' );
		} elseif ( $open ) {
			$this->button( 'import', __( 'Continue the import', 'zero-lingua' ), __( 'The import goes on where it stopped.', 'zero-lingua' ) );
		} elseif ( $fresh ) {
			$this->button( 'import', __( 'Import', 'zero-lingua' ), __( 'The import writes to this site; WPML keeps serving it. Every change is logged and can be undone until you keep it.', 'zero-lingua' ) );
		}
		self::step( 2, __( 'Import', 'zero-lingua' ), __( 'WPML keeps serving your site', 'zero-lingua' ), $imported ? 'done' : ( $open || $fresh ? 'now' : '' ), (string) ob_get_clean() );
		ob_start();
		if ( $imported ) {
			/* translators: %d: how many days WordPress keeps a post in the Trash */
			echo '<p>' . esc_html( sprintf( __( 'WPML is turned off and Zerø Lingua serves your site. WPML\'s copies of your pages go to the Trash — you can undo for %d days, while they are there.', 'zero-lingua' ), (int) EMPTY_TRASH_DAYS ) ) . '</p>';
			$this->button( 'close', __( 'Switch over to Zerø Lingua', 'zero-lingua' ), __( 'WPML\'s copies go to the Trash, products included: an open cart in another language loses that item. Switch over at a quiet hour. It can be undone while the copies are in the Trash.', 'zero-lingua' ) );
		}
		self::step( 3, __( 'Switch over', 'zero-lingua' ), __( 'Zerø Lingua serves your site; WPML is turned off', 'zero-lingua' ), $imported ? 'now' : '', (string) ob_get_clean() );
		self::step( 4, __( 'Keep', 'zero-lingua' ), __( 'after you have looked at your site', 'zero-lingua' ), '', '' );
		echo '</ol>';
	}

	/**
	 * What waits for a person, the same before and after the switch: the core's notice — always
	 * here, dismissed elsewhere or not — and what WPML served that is served otherwise. Whether
	 * anything waits, by the figures.
	 *
	 * @param array<string,mixed> $report
	 */
	private function review( string $run, array $report, string $where, bool $switched ): bool {
		$figures = \ZeroLingua\Admin\ImportReview::figures( $report );
		// `inline`: WordPress moves every other .notice above the card (L25453); this one is the page's.
		echo str_replace( 'class="notice ', 'class="notice inline ', \ZeroLingua\Admin\ImportReview::notice( $figures, $where ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in notice()
		$other    = $this->commands->servedOtherwise( $run );
		$registry = new \ZeroLingua\Lang\Registry();
		if ( array() !== $other ) {
			$n = count( $other );
			/* translators: %d: how many texts WPML served that the site serves otherwise */
			$said = $switched ? sprintf( _n( '%d text WPML served is served differently now. WPML\'s text waits beside it: «use this» puts it back, everywhere the phrase is.', '%d texts WPML served are served differently now. WPML\'s texts wait beside them: «use this» puts one back, everywhere the phrase is.', $n, 'zero-lingua' ), $n )
				/* translators: %d: how many texts WPML serves that will be served otherwise after the switch */
				: sprintf( _n( '%d text WPML serves will be served differently after the switch. WPML\'s text waits beside it: after the switch you can choose it instead.', '%d texts WPML serves will be served differently after the switch. WPML\'s texts wait beside them: after the switch you can choose them instead.', $n, 'zero-lingua' ), $n );
			$open = $switched ? ' ' . \ZeroLingua\Admin\Notice::button( \ZeroLingua\Admin\BuilderPanel::scopeUrl( 'aside' ), __( 'Review them', 'zero-lingua' ) ) : ''; // the pages holding them, in the console
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $said ) . $open . '</p><details class="zlmig__fold"><summary>' . esc_html__( 'which', 'zero-lingua' ) . '</summary><ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::button() escapes
			foreach ( $other as $e ) {
				$e_lang    = self::str( $e['lang'] ?? '' );
				$reg_entry = $registry->get( $e_lang );
				$lang_name = is_array( $reg_entry ) && is_scalar( $reg_entry['native_name'] ?? null ) ? (string) $reg_entry['native_name'] : $e_lang;
				echo '<li>' . esc_html( sprintf( '%s «%s» → «%s»', $lang_name, self::str( $e['text'] ?? '' ), self::str( $e['kept'] ?? '' ) ) ) . '</li>';
			}
			echo '</ul></details></div>';
		}
		return array_sum( $figures['langs'] ) + array_sum( $figures['aside'] ) > 0;
	}

	/**
	 * After the switch: the next steps, and the real time left to undo — WordPress empties the
	 * Trash on its own (Confirm::due()); an undo that can no longer bring the copies back says so.
	 *
	 * @param array<string,mixed> $report
	 */
	private function done( string $run, bool $open, array $report ): void {
		$left = Confirm::left();
		if ( ! $open ) {
			$n = count( $left['posts'] ?? array() ) + count( $left['terms'] ?? array() );
			/* translators: %d: how many of WPML's copies are left to delete after the import was kept */
			echo '<p class="zlmig__ok">' . esc_html( array() === $left ? __( 'The import is kept.', 'zero-lingua' ) : sprintf( _n( 'The import is kept. %d copy of WPML\'s is still being deleted, in the background.', 'The import is kept. %d copies of WPML\'s are still being deleted, in the background.', $n, 'zero-lingua' ), $n ) ) . '</p>';
			return;
		}
		if ( empty( $report['routes'] ) ) { // built on a click, never on a page load (W-12)
			echo '<p class="zlmig__lead">' . esc_html__( 'WPML is off. Build your site\'s addresses without it to finish the switch over.', 'zero-lingua' ) . '</p>';
			$this->button( 'routes', __( 'Finish the switch over', 'zero-lingua' ), '' );
			return;
		}
		$registry = new \ZeroLingua\Lang\Registry();
		$links    = array_map(
			static function ( array $l ): string {
				$code   = self::str( $l['code'] ?? '' );
				$prefix = self::str( $l['prefix'] ?? $code );
				$label  = self::str( $l['native_name'] ?? $code );
				return '<a href="' . esc_url( \ZeroLingua\Routing\HomeUrl::root() . ( empty( $l['default'] ) ? $prefix . '/' : '' ) ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>';
			},
			$registry->live()
		);
		$due      = Confirm::due( $run, (int) strtotime( self::str( $report['routes'] ?? '' ) ) );
		echo '<h2 class="zlmig__done">' . esc_html__( 'Your site runs on Zerø Lingua.', 'zero-lingua' ) . '</h2><ol class="zlmig__next">';
		echo '<li>' . esc_html__( 'Look at your site in each language:', 'zero-lingua' ) . ' ' . implode( ' · ', $links ) . '</li><li>' . esc_html__( 'Approve what visitors read unreviewed.', 'zero-lingua' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above
		echo HiddenNotice::html( $registry ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Notice::html()
		if ( ! $this->review( $run, $report, \ZeroLingua\Admin\BuilderPanel::scopeUrl( 'review' ), true ) ) {
			echo ' ' . esc_html__( 'Nothing waits for you.', 'zero-lingua' );
		}
		echo '</li><li>' . esc_html( __( 'When it all looks right, keep the import.', 'zero-lingua' ) . ' ' . implode( ' ', self::undoDue( $due, time() ) ) . ' ' . __( 'Zerø Lingua does not update itself while the import can be undone.', 'zero-lingua' ) ) . '</li></ol>';
		$copies = Confirm::copies( $run );
		$n      = count( $copies['posts'] ) + count( $copies['terms'] );
		/* translators: %d: how many of WPML's copies (posts in the Trash and term copies) keeping the import deletes */
		$this->button( 'keep', __( 'Keep this import', 'zero-lingua' ), sprintf( _n( 'Keeping deletes WPML\'s %d copy for good. After this the import cannot be undone.', 'Keeping deletes WPML\'s %d copies for good. After this the import cannot be undone.', $n, 'zero-lingua' ), $n ) );
		if ( 0 === $due['total'] || $due['gone'] < $due['total'] ) {
			$this->button( 'undo', __( 'Undo this import', 'zero-lingua' ), implode( ' ', array_slice( self::undoDue( $due, time() ), 0, -1 ) ) ?: __( 'Everything this import changed is put back, WPML included.', 'zero-lingua' ), 'ghost' );
		}
		echo '<details class="zlmig__fold"><summary>' . esc_html__( 'Technical details', 'zero-lingua' ) . '</summary><pre class="zlmig__plan">' . esc_html( (string) wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '</pre></details>';
	}

	/**
	 * What an undo can still bring back, in words; the last one is how long. Pure.
	 *
	 * @param array{total:int,gone:int,out:int,until:int} $due Confirm::due()
	 * @return list<string>
	 */
	public static function undoDue( array $due, int $now ): array {
		$said = array();
		if ( $due['gone'] > 0 ) {
			/* translators: %d: how many of WPML's copies are no longer in the Trash */
			$said[] = sprintf( _n( '%d of WPML\'s copies is no longer in the Trash: an undo now brings WPML back without it.', '%d of WPML\'s copies are no longer in the Trash: an undo now brings WPML back without them.', $due['gone'], 'zero-lingua' ), $due['gone'] );
		}
		if ( $due['out'] > 0 ) {
			/* translators: %d: how many of WPML's copies someone took out of the Trash */
			$said[] = sprintf( _n( '%d copy was taken out of the Trash: an undo leaves it as it is.', '%d copies were taken out of the Trash: an undo leaves them as they are.', $due['out'], 'zero-lingua' ), $due['out'] );
		}
		$days   = (int) ceil( ( $due['until'] - $now ) / DAY_IN_SECONDS );
		$in     = $due['total'] - $due['gone'] - $due['out'];
		$said[] = match ( true ) {
			$due['total'] > 0 && $due['gone'] === $due['total'] => __( 'WordPress has emptied WPML\'s copies from the Trash: the import can no longer be undone.', 'zero-lingua' ),
			0 === $in || 0 === $due['until'] => __( 'Until then you can undo it.', 'zero-lingua' ),
			$days <= 0 => __( 'Until then you can undo it — but WordPress may empty the Trash any time now.', 'zero-lingua' ),
			/* translators: %d: how many more days the import can be undone */
			default => sprintf( _n( 'Until then you can undo it — for %d more day (WordPress empties the Trash after that).', 'Until then you can undo it — for %d more days (WordPress empties the Trash after that).', $days, 'zero-lingua' ), $days ),
		};
		return $said;
	}

	/**
	 * The import ran whole and can be undone: the switch over may follow.
	 *
	 * @param array<string,mixed> $report
	 */
	private static function imported( bool $open, array $report ): bool {
		return $open && ! isset( $report['error'] ) && isset( $report['switchers'] );
	}

	/** One step of the list: `done`, `now` or '' (later). The body is escaped HTML. */
	private static function step( int $n, string $title, string $note, string $state, string $body ): void {
		echo '<li class="zlmig__step' . ( '' === $state ? '' : ' zlmig__step--' . esc_attr( $state ) ) . '"><span class="zlmig__num">' . ( 'done' === $state ? '✓' : (int) $n ) . '</span><div><h2>' . esc_html( $title ) . ' <small>' . esc_html( $note ) . '</small></h2>' . $body . '</div></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the body is escaped by its callers
	}

	/** @return array<string,mixed> the last run's row (Commands::runImport()), or [] */
	private function last(): array {
		$last = get_option( Persisted::WPML_IMPORT );
		return is_array( $last ) ? $last : array();
	}

	/**
	 * A run that can still be undone: its log has entries.
	 *
	 * @param array<string,mixed> $last
	 */
	private function open( array $last ): bool {
		$run = self::str( $last['run'] ?? '' );
		return '' !== $run && array() !== ( new WriteLog() )->entries( $run, 1 );
	}

	/** @param array<string,mixed> $last */
	private function closed( array $last ): bool {
		return self::isClosed( $last, WpmlCompat::wpmlActive() );
	}

	/**
	 * The close ran WHOLE and WPML is off — after an undo of a close WPML is back, and so is the import.
	 *
	 * @param array<string,mixed> $last
	 */
	public static function isClosed( array $last, bool $wpml_active ): bool {
		$close = is_array( $last['report'] ?? null ) ? ( $last['report']['close'] ?? null ) : null;
		return is_array( $close ) && ! isset( $close['error'] ) && ! $wpml_active;
	}

	/**
	 * The shell command that finishes the step a dead lock names (Commands::runImport() and
	 * runUndo() write them on the row): a close is finished by a close and an undo by an undo, not
	 * by the import's other steps, which would write nothing and say it went well.
	 *
	 * @param array<string,mixed> $last
	 */
	public static function finish( array $last ): string {
		$run   = self::str( $last['run'] ?? '' );
		$steps = (array) ( $last['steps'] ?? array() );
		if ( in_array( 'undo', $steps, true ) ) {
			return "wp zero-lingua wpml undo --run={$run} --user=<admin> --yes";
		}
		return "wp zero-lingua wpml import --run={$run}" . ( in_array( 'close', $steps, true ) ? ' --steps=close' : '' ) . ' --user=<admin> --yes';
	}

	/**
	 * What an undo could not put back, '' when it put back everything (ImportUndo::undo()'s count):
	 * copies WordPress emptied from the Trash since the close, and what a person changed since —
	 * a copy taken out of the Trash, a term, a plugin switched — which stays as they left it.
	 *
	 * @param array<string,int> $done
	 */
	public static function undoSaid( array $done ): string {
		$gone    = (int) ( $done['trash_gone'] ?? 0 );
		$changed = (int) array_sum( array_filter( $done, static fn( string $key ): bool => str_ends_with( $key, '_changed_since' ), ARRAY_FILTER_USE_KEY ) );
		$said    = array();
		if ( $gone > 0 ) {
			/* translators: %d: how many of WPML's copies WordPress had already emptied from the Trash */
			$said[] = sprintf( _n( '%d copy was no longer in the Trash (WordPress empties it on its own) and could not come back.', '%d copies were no longer in the Trash (WordPress empties it on its own) and could not come back.', $gone, 'zero-lingua' ), $gone );
		}
		$lost = (int) ( $done['texts_not_restored'] ?? 0 );
		if ( $lost > 0 ) {
			/* translators: %d: how many theme or plugin text corrections from before the import could not be put back */
			$said[] = sprintf( _n( '%d text correction from before the import could not come back (its HTML is no longer served); the theme or plugin text shows instead.', '%d text corrections from before the import could not come back (their HTML is no longer served); the theme or plugin texts show instead.', $lost, 'zero-lingua' ), $lost );
		}
		if ( $changed > 0 ) {
			/* translators: %d: how many things a person changed after the import, left as they are */
			$said[] = sprintf( _n( '%d thing someone changed since the import stays as it is now.', '%d things someone changed since the import stay as they are now.', $changed, 'zero-lingua' ), $changed );
		}
		return array() === $said ? '' : __( 'The import is undone, but not all of it:', 'zero-lingua' ) . ' ' . implode( ' ', $said );
	}

	/** The import's lock is held: a step or a check works now. MySQL frees it when that process dies (Core\Lock). */
	private static function busy(): bool {
		return ! \ZeroLingua\Core\Lock::isFree( 'wpml_import', DAY_IN_SECONDS );
	}

	/**
	 * What a job marked at `at`, last sign `beat` (Beat), does now.
	 *
	 * @param array<string,mixed> $last
	 */
	public static function life( array $last ): string {
		$quiet = time() - max( (int) strtotime( self::str( $last['at'] ?? '' ) ), self::num( $last['beat'] ?? 0 ) );
		$busy  = self::busy();
		return $busy && $quiet >= self::SLOW ? 'slow' : ( $busy || $quiet < self::QUIET ? 'working' : 'stopped' );
	}

	private function button( string $action, string $label, string $confirm, string $look = 'ink' ): void {
		echo '<form method="post" class="zlmig__form"' . ( '' === $confirm ? '' : ' onsubmit="return confirm(' . esc_attr( (string) wp_json_encode( $confirm ) ) . ');"' ) . '>';
		wp_nonce_field( 'zl_wpml_' . $action );
		echo '<input type="hidden" name="zl_wpml" value="' . esc_attr( $action ) . '"><button type="submit" class="zlmig-btn zlmig-btn--' . esc_attr( $look ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * After the page is sent (L26768), where the response can be closed first; elsewhere in this
	 * request, as before. What it could not do goes to $fail, for the page to say.
	 *
	 * @param callable():mixed      $work
	 * @param callable(string):mixed $fail
	 */
	private function later( callable $work, callable $fail ): void {
		$run   = static function () use ( $work, $fail ): void {
			try {
				$done = $work();
				$said = is_array( $done ) ? self::str( $done['error'] ?? '' ) : '';
			} catch ( \RuntimeException $e ) {
				$said = $e->getMessage();
			}
			if ( '' !== $said ) {
				$fail( $said );
			}
		};
		$close = self::closer();
		if ( '' === $close ) {
			$run();
			return;
		}
		add_action(
			'shutdown',
			static function () use ( $close, $run ): void {
				if ( is_callable( $close ) ) {
					$close();
				}
				$run();
			}
		);
	}

	/** How this server sends the page before the work goes on, '' where it cannot. */
	private static function closer(): string {
		return array_values( array_filter( array( 'fastcgi_finish_request', 'litespeed_finish_request' ), 'function_exists' ) )[0] ?? '';
	}

	private static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/** ONE Set-Cookie PER COOKIE. */
	private static function oneCookieEach(): void {
		if ( headers_sent() ) {
			return;
		}
		$last = array();
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'Set-Cookie:' ) ) {
				$last[ trim( (string) strtok( substr( $header, 11 ), '=' ) ) ] = $header;
			}
		}
		header_remove( 'Set-Cookie' );
		foreach ( $last as $header ) {
			header( $header, false );
		}
	}

	/** Back to this page, with the error (red) or the note to say, if any — and nothing after. */
	private function back( string $error, string $note = '' ): never {
		self::oneCookieEach();
		if ( '' !== $error . $note ) {
			set_transient( self::SAID . get_current_user_id(), array( 'error' => $error, 'note' => $note ), HOUR_IN_SECONDS );
		}
		wp_safe_redirect( add_query_arg( array( 'zl_error' => '' === $error ? false : '1', 'zl_note' => '' === $note ? false : '1' ), self::url() ) );
		exit;
	}

	private static function str( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function num( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}
}
