<?php
/**
 * `wp zero-lingua wpml plan|import|undo|status|unreviewed|identical|routes|confirm`: migrating away
 * from WPML from a shell. Core\Plugin adds the verbs one by one (a class would turn every public
 * method into a verb) and hands in its live services, so the undo goes through the Registry every
 * listener holds. Every verb asks `manage_options` (`--user=`). Available while WPML is still
 * active on purpose: only then can the dry run read the addresses WPML serves.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Frontend\CachePurge;
use ZeroLingua\Frontend\DynamicFields;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Store\IdAliases;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\WriteLog;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\MembershipCollector;
use ZeroLingua\Translate\TextCorrections;

/**
 * Migrate this site's translations away from WPML.
 */
final class Commands {

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Registry $registry,
		private readonly RoutesCollector $routes_collector,
		private readonly TermRoutesCollector $term_routes_collector,
		private readonly MembershipCollector $membership_collector,
		private readonly DynamicFields $fields
	) {}

	/**
	 * Import from WPML: write what `plan` reports, step by step, every change logged so
	 * `undo` can put it back.
	 *
	 * ## OPTIONS
	 *
	 * [--steps=<list>]
	 * : Comma-separated steps, in any order (they run in their own order): languages, memory, strings,
	 * options, bases, aliases, slugs, presence, references, orders, switchers, close. Default: all but close.
	 *
	 * [--run=<id>]
	 * : Continue a run instead of starting a new one (a step already done writes nothing).
	 *
	 * [--yes]
	 * : Required. The import writes to the site.
	 *
	 * The close trashes WPML's copies, products included: an open cart filled in another
	 * language holds that language's copy, and WooCommerce drops it from the cart the next
	 * time the cart loads. Close at a quiet hour.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zero-lingua wpml import --user=1 --yes
	 *     wp zero-lingua wpml import --user=1 --steps=close --run=3f9a0c1b2d4e --yes
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function import( array $args, array $assoc ): void {
		$this->guard();
		if ( empty( $assoc['yes'] ) ) {
			\WP_CLI::error( 'The import writes to this site. Run `wp zero-lingua wpml plan` first, then add --yes.' );
		}
		$steps = isset( $assoc['steps'] ) ? array_filter( array_map( 'trim', explode( ',', (string) $assoc['steps'] ) ) ) : array_values( array_diff( Import::STEPS, array( 'close' ) ) );
		$bad   = array_diff( $steps, Import::STEPS );
		if ( array() !== $bad ) {
			\WP_CLI::error( 'Unknown step: ' . implode( ', ', $bad ) . '. Steps: ' . implode( ', ', Import::STEPS ) . '.' );
		}
		// A new run while the last one can still be undone would take its row: the page and the
		// core's notice would lose its keep and its undo (Persisted::WPML_IMPORT holds one run).
		$open = \ZeroLingua\Core\WpmlCompat::openRun();
		if ( '' !== $open && (string) ( $assoc['run'] ?? '' ) !== $open ) { // --run=<another> too (W-08)
			\WP_CLI::error( "Run {$open} can still be undone. Continue it with --run={$open}, or end it first: wp zero-lingua wpml confirm --run={$open} --yes (keep) or undo." );
		}
		// The page asks for a check of the site as it is, under a day old (Brief); a script is not stopped.
		if ( ! isset( $assoc['run'] ) && ! Brief::fresh( Brief::saved(), ( new Source() )->fingerprint(), time() ) ) {
			\WP_CLI::warning( 'No check of this site as it is now in the last 24 hours (wp zero-lingua wpml plan). Importing anyway.' );
		}
		$run = isset( $assoc['run'] ) ? (string) $assoc['run'] : WriteLog::newRun();
		if ( 1 !== preg_match( '/^[a-f0-9]{12}$/', $run ) ) {
			\WP_CLI::error( 'A run id is 12 hexadecimal characters.' );
		}
		$report = $this->runImport( $run, $steps );
		\WP_CLI::log( (string) wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		if ( isset( $report['error'] ) ) {
			\WP_CLI::error( self::str( $report['error'] ) );
		}
		if ( in_array( 'close', $steps, true ) && isset( $report['close'] ) ) {
			// A fresh process: this one still has WPML's filters attached (see routes()).
			$user   = (int) get_current_user_id();
			$result = \WP_CLI::runcommand( 'zero-lingua wpml routes --user=' . $user, array( 'launch' => true, 'exit_error' => false, 'return' => 'all' ) );
			$code   = is_object( $result ) && isset( $result->return_code ) && is_numeric( $result->return_code ) ? (int) $result->return_code : 1;
			\WP_CLI::log( 0 === $code ? 'Routes rebuilt without WPML.' : 'Rebuild the routes now: wp zero-lingua wpml routes --user=<admin>' );
		}
		// The console exists once the engine is awake: until the close WPML routes the site (this
		// process ran the close if `close` was a step: WPML is loaded in it, but off).
		$said = self::endSaid( $report, \ZeroLingua\Core\WpmlCompat::wpmlActive() && ! in_array( 'close', $steps, true ) ? 'after the close, in the console' : \ZeroLingua\Admin\BuilderPanel::scopeUrl( 'review' ) );
		if ( '' !== $said ) {
			\WP_CLI::warning( $said );
		}
		$waits = self::strList( $report['not_served'] ?? null );
		if ( array() !== $waits ) {
			\WP_CLI::warning( sprintf( "%d translation(s) came in as drafts: their marks are not the original's, so the page keeps the original until you adjust each one and save it.\n  ", count( $waits ) ) . implode( "\n  ", $waits ) );
		}
		$other = array_map( static fn( array $e ): string => sprintf( '  %s «%s» → «%s» (%s)', self::str( $e['lang'] ?? '' ), self::str( $e['text'] ?? '' ), self::str( $e['kept'] ?? '' ), self::str( $e['id'] ?? '' ) ), $this->servedOtherwise( $run ) );
		if ( array() !== $other ) {
			\WP_CLI::warning( sprintf( "%d text(s) WPML served are served differently now; WPML's text is set aside. Choose it in the console («use this» changes the phrase everywhere) or: wp zero-lingua set-aside restore <id>\n", count( $other ) ) . implode( "\n", $other ) );
		}
		\WP_CLI::success( "Run {$run}. Undo with: wp zero-lingua wpml undo --run={$run} --yes" );
	}

	/** @return list<array<string,mixed>> what WPML served that is served otherwise: this run's set-aside texts (Marco, 11-10) */
	public function servedOtherwise( string $run ): array {
		$log   = new WriteLog();
		$names = array_flip( array_merge( $log->refs( $run, 'memory', 'set_aside' ), $log->refs( $run, 'strings', 'set_aside' ), $log->refs( $run, 'options', 'set_aside' ) ) );
		return array() === $names ? array() : array_values( array_filter( $this->tm->setAside()->setAsideAll(), static fn( array $e ): bool => isset( $names[ self::str( $e['name'] ?? '' ) ] ) ) );
	}

	/**
	 * What the import left for a person: the core's one sentence (Admin\ImportReview), in WP-CLI's
	 * English, and the command that lists every text served unreviewed. '' for nothing left.
	 *
	 * @param array<string,mixed> $report
	 */
	public static function endSaid( array $report, string $review ): string {
		// In English through the translation filters alone: switch_to_locale() and unload_textdomain()
		// wake WPML's own hooks in the close's process (icl_sitepress_settings rewritten; wpml-import-check).
		$en  = static fn( $translation, string $text ): string => $text;
		$enn = static fn( $translation, string $single, string $plural, $n ): string => 1 === (int) $n ? $single : $plural;
		add_filter( 'gettext_zero-lingua', $en, PHP_INT_MAX, 2 );
		add_filter( 'ngettext_zero-lingua', $enn, PHP_INT_MAX, 4 );
		$figures = \ZeroLingua\Admin\ImportReview::figures( $report );
		$said    = \ZeroLingua\Admin\ImportReview::said( $figures, $review, true );
		remove_filter( 'gettext_zero-lingua', $en, PHP_INT_MAX );
		remove_filter( 'ngettext_zero-lingua', $enn, PHP_INT_MAX );
		return array() === $figures['langs'] ? $said : $said . ' · List them: wp zero-lingua wpml unreviewed';
	}

	/**
	 * Put back everything an import run changed.
	 *
	 * ## OPTIONS
	 *
	 * --run=<id>
	 * : The run to undo.
	 *
	 * [--yes]
	 * : Required.
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function undo( array $args, array $assoc ): void {
		$this->guard();
		$run = (string) ( $assoc['run'] ?? '' );
		if ( 1 !== preg_match( '/^[a-f0-9]{12}$/', $run ) ) {
			\WP_CLI::error( 'Name the run: --run=<12 hexadecimal characters>.' );
		}
		if ( array() === ( new WriteLog() )->entries( $run, 1 ) ) {
			\WP_CLI::error( "Run {$run} has no undo log: it was kept or undone already, or never ran. Nothing was undone." );
		}
		if ( ! self::importRun( $run ) ) {
			\WP_CLI::error( "Run {$run} is not a WPML import's (a language role swap has its own undo). Nothing was undone." );
		}
		if ( empty( $assoc['yes'] ) ) {
			\WP_CLI::error( 'Undo writes to this site. Add --yes.' );
		}
		try {
			$done = $this->runUndo( $run );
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		\WP_CLI::log( (string) wp_json_encode( $done ) );
		\WP_CLI::success( "Run {$run} undone." );
	}

	/**
	 * What an import run changed, step by step.
	 *
	 * ## OPTIONS
	 *
	 * [--run=<id>]
	 * : The run. Default: the last one.
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function status( array $args, array $assoc ): void {
		$this->guard();
		$last = get_option( Persisted::WPML_IMPORT );
		$run  = (string) ( $assoc['run'] ?? ( is_array( $last ) ? ( $last['run'] ?? '' ) : '' ) );
		if ( '' === $run ) {
			\WP_CLI::error( 'No import has run on this site.' );
		}
		\WP_CLI::log( (string) wp_json_encode( array( 'run' => $run, 'changes' => ( new WriteLog() )->summary( $run ), 'last' => $last ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * The imported translations served unreviewed: what WPML served without a mark of its
	 * source — a link, an emphasis its translation had lost —, and what the import paired by
	 * length where WPML's copy merged or split paragraphs (`paired by length`). They are served
	 * until a person approves them (the manager, or the bar's «N need you»); this lists them
	 * all, with the marks each lost.
	 *
	 * ## OPTIONS
	 *
	 * [--lang=<code>]
	 * : Only this language.
	 *
	 * [--serve-drafts]
	 * : For a site migrated before 0.9.1, where those texts came in as drafts and are not served:
	 * serve them unreviewed, as the import does now. Only the drafts the import wrote, read from
	 * its undo log (--run), never another imported draft (an agency file's units are drafts on
	 * purpose). Written down as a run, so `undo --run=<id>` puts the drafts back. Needs --yes.
	 *
	 * [--run=<id>]
	 * : With --serve-drafts: the WPML import's run. Default: the last one on this site.
	 *
	 * [--yes]
	 * : Required with --serve-drafts.
	 *
	 * [--format=<format>]
	 * : Render as table, json, csv or count.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp zero-lingua wpml unreviewed --user=1
	 *     wp zero-lingua wpml unreviewed --user=1 --lang=ca --format=csv
	 *     wp zero-lingua wpml unreviewed --user=1 --serve-drafts --run=3f9a0c1b2d4e --yes
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function unreviewed( array $args, array $assoc ): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			\WP_CLI::error( 'Reading translations needs an editor: run it with --user=<id|login>.' );
		}
		if ( ! empty( $assoc['serve-drafts'] ) ) {
			$this->guard();
			if ( empty( $assoc['yes'] ) ) {
				\WP_CLI::error( 'Serving the drafts writes to this site. Add --yes.' );
			}
			$last   = get_option( Persisted::WPML_IMPORT );
			$import = (string) ( $assoc['run'] ?? ( is_array( $last ) ? ( $last['run'] ?? '' ) : '' ) );
			if ( 1 !== preg_match( '/^[a-f0-9]{12}$/', $import ) ) {
				\WP_CLI::error( 'No WPML import has run on this site: name its run with --run=<id>.' );
			}
			$log = new WriteLog();
			if ( array() === $log->entries( $import, 1 ) ) {
				\WP_CLI::error( "The import run {$import} has no undo log (confirmed, or not this site's): nothing tells the drafts it wrote from another imported draft — an agency file's are drafts on purpose. Approve them where the bar shows them." );
			}
			$run    = WriteLog::newRun();
			$served = Import::serveDrafts( $log, $this->tm, $run, $import );
			\WP_CLI::success( 0 === $served ? "No draft of the import {$import} lost a mark: nothing to serve." : "Run {$run}: {$served} drafts of the import {$import} served unreviewed. Undo with: wp zero-lingua wpml undo --run={$run} --yes" );
		}
		$lang = isset( $assoc['lang'] ) ? sanitize_key( (string) $assoc['lang'] ) : null;
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), self::unreviewedItems( \ZeroLingua\Store\ImportedUnreviewed::rows( $lang ) ), array( 'lang', 'hash', 'lost', 'source', 'translation' ) );
	}

	/**
	 * The texts WPML translated as their own source (Catalan «Postres» for «Postres») that an
	 * import before 0.10.7 wrote only under their registered string's group: the page served them
	 * and counted them pending. Lists them; with --apply each gets its shared row, approved, as the
	 * import writes it now, logged as a run `undo` puts back. Running it again finds nothing.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Write them. Without it, nothing is written.
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function identical( array $args, array $assoc ): void {
		$this->guard();
		$rows = \ZeroLingua\Store\ImportedUnreviewed::identicalWithoutShared( self::str( $this->registry->default()['code'] ?? '' ) );
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'lang', 'hash', 'text' ) );
		if ( empty( $assoc['apply'] ) ) {
			\WP_CLI::success( count( $rows ) . ' identical translations without their shared row. Nothing written: add --apply.' );
			return;
		}
		[ $log, $run, $written ] = array( new WriteLog(), WriteLog::newRun(), 0 );
		foreach ( $rows as $row ) {
			$after = array( 'text' => $row['text'], 'origin' => TranslationMemory::ORIGIN_IMPORT, 'review' => TranslationMemory::REVIEW_APPROVED, 'locked' => false, 'ai_model' => Import::MODEL );
			if ( ! $log->append( $run, 'identical', 'translation', $row['hash'] . '|' . $row['lang'], null, $after ) ) {
				\WP_CLI::error( "The write log refused an entry; {$written} written before it" . ( $written ? ", undo with: wp zero-lingua wpml undo --run={$run} --yes" : '.' ) );
			}
			$written += (int) (bool) $this->tm->writer()->setTranslation( $row['hash'], $row['lang'], $row['text'], TranslationMemory::ORIGIN_IMPORT, TranslationMemory::REVIEW_APPROVED, Import::MODEL, null, TranslationMemory::WRITE_IF_ABSENT );
		}
		\WP_CLI::success( 0 === $written ? 'Nothing to write.' : "Run {$run}: {$written} shared rows written. Undo with: wp zero-lingua wpml undo --run={$run} --yes" );
	}

	/**
	 * The rows as a person reads them: the marks the translation lost (tag names, in the
	 * source's order — or `changed`, when every tag is there but not as the source has it: a
	 * link's address, an order; or `paired by length`, a pair the shape could not make) and
	 * both texts without tags, cut at 70 characters. Pure.
	 *
	 * @param list<array{hash:string,lang:string,source:string,text:string,by_length?:bool,long_original?:bool}> $rows ImportedUnreviewed::rows()
	 * @return list<array{lang:string,hash:string,lost:string,source:string,translation:string}>
	 */
	public static function unreviewedItems( array $rows ): array {
		$tags  = static function ( string $html ): array {
			preg_match_all( '/<([a-z][a-z0-9]*)\b/i', $html, $m );
			return array_map( 'strtolower', $m[1] );
		};
		$plain = static fn( string $html ): string => mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $html ) ) ), 0, 70 );
		$out   = array();
		foreach ( $rows as $row ) {
			$left = $tags( (string) $row['text'] );
			$lost = array();
			foreach ( $tags( (string) $row['source'] ) as $tag ) {
				$at = array_search( $tag, $left, true );
				if ( false === $at ) {
					$lost[] = $tag;
				} else {
					unset( $left[ $at ] );
				}
			}
			$out[] = array(
				'lang'        => (string) $row['lang'],
				'hash'        => (string) $row['hash'],
				'lost'        => ! empty( $row['by_length'] ) ? 'paired by length' : ( ! empty( $row['long_original'] ) ? 'keeps original' : ( array() === $lost ? 'changed' : implode( ' ', $lost ) ) ),
				'source'      => $plain( (string) $row['source'] ),
				'translation' => $plain( (string) $row['text'] ),
			);
		}
		return $out;
	}

	/**
	 * Build every post's and term's routes again, in a process WPML is not loaded in.
	 *
	 * The import rebuilds the routes it touches while WPML still runs, and WPML's permalink
	 * filters answer those rebuilds with its own addresses (a service under the default
	 * language's translated base, `servicio/…`, where Catalan walks `servei/…`). Run after
	 * `close`, which runs it for you in a fresh process.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zero-lingua wpml routes --user=1
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function routes( array $args, array $assoc ): void {
		$this->guard();
		try {
			$this->runRoutes();
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		\WP_CLI::success( 'Routes rebuilt for every post and term.' );
	}

	/**
	 * Keep an import: forget its undo log and delete, for good, the copies its close set apart —
	 * WPML's posts in the Trash and its term copies (Confirm). Their addresses and ids keep
	 * answering as before.
	 *
	 * ## OPTIONS
	 *
	 * --run=<id>
	 * : The run to keep.
	 *
	 * [--yes]
	 * : Required: after this the run cannot be undone, and the copies are gone.
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function confirm( array $args, array $assoc ): void {
		$this->guard();
		$run = (string) ( $assoc['run'] ?? '' );
		if ( 1 !== preg_match( '/^[a-f0-9]{12}$/', $run ) ) {
			\WP_CLI::error( 'Name the run: --run=<12 hexadecimal characters>.' );
		}
		if ( array() === ( new WriteLog() )->entries( $run, 1 ) ) {
			\WP_CLI::error( "Run {$run} has no undo log: it was kept or undone already, or never ran. Nothing was deleted." );
		}
		if ( ! self::importRun( $run ) ) {
			\WP_CLI::error( "Run {$run} is not a WPML import's (a language role swap has its own undo). Nothing was deleted." );
		}
		if ( empty( $assoc['yes'] ) ) {
			$copies = Confirm::copies( $run );
			\WP_CLI::error( sprintf( 'Confirming deletes for good the %d copies of WPML\'s posts in the Trash and the %d term copies the close set apart, and the run cannot be undone after it. Add --yes.', count( $copies['posts'] ), count( $copies['terms'] ) ) );
		}
		try {
			$n = $this->runKeep( $run );
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		Confirm::run( PHP_FLOAT_MAX ); // a shell is a runner of its own (Core\CronFallback)
		\WP_CLI::success( "Run {$run} kept; its undo log is gone and the {$n} copies its close set apart are deleted." );
	}

	/* ------------------------------------------------------------ the runners == */
	// What the verbs above and the import's page (Page) both run: one way to plan, import,
	// undo and rebuild the routes, whoever asks.

	/**
	 * The dry run: what migrating would merge, alias, move and leave unresolved — kept in the owner's words (Brief).
	 *
	 * @return array<string,mixed>
	 */
	public function runPlan(): array {
		$report = array( 'error' => self::BUSY ); // one at a time with the steps: 190–280 MB each
		self::held(
			function () use ( &$report ): void {
				$report = Beat::during(
					Persisted::WPML_BRIEF,
					function (): array {
						$source = new Source();
						$plan   = new Plan( $source, $this->extractor );
						$built  = $plan->build();
						if ( ! isset( $built['error'] ) ) {
							$importer            = $this->importer( $plan, $source );
							$approve             = $importer->unreviewed();
							$built['not_served'] = $importer->notServed();
							update_option( Persisted::WPML_BRIEF, Brief::build( $built, $approve, $source->groupCounts(), $source->fingerprint() ), false );
						}
						return $built;
					}
				);
			}
		);
		return $report;
	}

	/**
	 * Run these steps of an import run and keep its report in Persisted::WPML_IMPORT, under the
	 * import's lock (held()), so a second click or the CLI beside the page is refused. The row
	 * says `running` meanwhile; a later step adds to the run's report rather than replacing it.
	 *
	 * @param list<string> $steps
	 * @return array<string,mixed> the report; `error` when the plan or the import refused
	 */
	public function runImport( string $run, array $steps ): array {
		$report = array( 'error' => self::BUSY );
		self::held( function () use ( $run, $steps, &$report ): void {
			try {
				$report = Beat::during( Persisted::WPML_IMPORT, fn(): array => $this->importHeld( $run, $steps ), 'wpml_import' );
			} catch ( \RuntimeException $e ) {
				$report = array( 'error' => $e->getMessage() ); // the lock lost between steps (Beat)
			}
		} );
		return $report;
	}

	/**
	 * @param list<string> $steps
	 * @return array<string,mixed>
	 */
	private function importHeld( string $run, array $steps ): array {
		$row  = get_option( Persisted::WPML_IMPORT );
		$prev = is_array( $row ) && ( $row['run'] ?? '' ) === $run && is_array( $row['report'] ?? null ) ? $row['report'] : array();
		// The row says which steps are running: a close that died is finished by a close, not by
		// the import steps (Page::render()).
		$source = Source::forRun( $run );
		$keep   = static function ( array $report, bool $running ) use ( $run, $steps, $source ): void {
			update_option( Persisted::WPML_IMPORT, array( 'run' => $run, 'at' => gmdate( 'c' ), 'report' => $report, 'wpml' => $source->snapshot() ) + ( $running ? array( 'running' => 1, 'steps' => $steps ) : array() ), false );
		};
		$keep( $prev, true );
		$plan = new Plan( $source, $this->extractor );
		// Only what the steps read: the close alone reads the post aliases (Plan::buildFor()).
		$built = $plan->buildFor( $steps );
		if ( isset( $built['error'] ) ) {
			// Nothing was written: the row goes back to what it was — none on a site without
			// WPML's tables, whose page then says there is nothing to import.
			false === $row ? delete_option( Persisted::WPML_IMPORT ) : update_option( Persisted::WPML_IMPORT, $row, false );
			return array( 'error' => self::str( $built['error'] ) );
		}
		$report = array_merge( array_diff_key( $prev, array( 'error' => true ) ), $this->importer( $plan, $source )->run( $run, $steps ) );
		$keep( $report, false );
		return $report;
	}

	/**
	 * Keep an import run: its log is forgotten and its copies queued (Confirm) — never while a
	 * step of it still walks that log.
	 *
	 * @return int the copies queued
	 * @throws \RuntimeException while a step holds the import's lock
	 */
	public function runKeep( string $run ): int {
		$n = 0;
		if ( ! self::held( static function () use ( $run, &$n ): void {
			$n = Confirm::queue( $run );
		} ) ) {
			throw new \RuntimeException( esc_html( self::BUSY ) );
		}
		\ZeroLingua\Core\WpmlCompat::left(); // kept: '0' unless copies are left to delete
		return $n;
	}

	/**
	 * Undo an import run; it is then no run at all, so its row goes too — otherwise an undo
	 * after the close would read as «kept» (the close's report is still there).
	 *
	 * @return array<string,int> what was put back
	 * @throws \RuntimeException when the run cannot be undone
	 */
	public function runUndo( string $run ): array {
		$done = array();
		if ( ! self::held( function () use ( $run, &$done ): void {
			$done = Beat::during( Persisted::WPML_IMPORT, fn(): array => $this->undoHeld( $run ), 'wpml_import' );
		} ) ) {
			throw new \RuntimeException( esc_html( self::BUSY ) );
		}
		return $done;
	}

	/** @return array<string,int> */
	private function undoHeld( string $run ): array {
		// Under the import's lock, as an import step: an undo that outlives a 504 must not be met
		// by a Keep that forgets the log it is still walking, nor by a second undo.
		$last = get_option( Persisted::WPML_IMPORT );
		$own  = is_array( $last ) && ( $last['run'] ?? '' ) === $run;
		if ( $own ) {
			update_option( Persisted::WPML_IMPORT, array( 'at' => gmdate( 'c' ), 'running' => 1, 'steps' => array( 'undo' ) ) + $last, false );
		}
		[ $rebuild_post, $rebuild_term ] = $this->rebuilders();
		try {
			$done = ImportUndo::undo( $run, new WriteLog(), $this->tm, new IdAliases(), $rebuild_post, $rebuild_term, $this->textCorrections(), $this->registry );
		} catch ( \RuntimeException $e ) {
			if ( $own ) {
				update_option( Persisted::WPML_IMPORT, $last, false );
			}
			throw $e;
		}
		if ( $own ) {
			delete_option( Persisted::WPML_IMPORT );
		}
		return $done;
	}

	/**
	 * Every post's and term's routes and every post's texts, built again — only in a process WPML is not loaded in —,
	 * announced (`zero_lingua/routes_changed`: the page cache and the sitemap) and stamped on the
	 * run's row, so the page knows they were (a close from the web may never see its redirect).
	 *
	 * @throws \RuntimeException while WPML is active in this process
	 */
	public function runRoutes(): void {
		if ( \ZeroLingua\Core\WpmlCompat::wpmlActive() ) {
			throw new \RuntimeException( 'WPML is still active in this process: its permalink filters would write its addresses into the routes. Run the import\'s close step first.' );
		}
		if ( ! self::held( fn() => $this->routesHeld() ) ) {
			throw new \RuntimeException( self::BUSY ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- constant message.
		}
	}

	private function routesHeld(): void {
		$this->routes_collector->rebuildAll();
		$this->term_routes_collector->rebuildAll();
		// …the field stamps, which membership reads: a wysiwyg a builder prints is matched to its imported
		// row only through them (DynamicFields::storedFormOf()), and the backfill that writes them waits
		// for the re-collect pass (zl_field_sources_v1). Without it a Bricks loop served source (zl-paellas-lab).
		$this->fields->rebuildAll( true );
		// …and which page holds which text: views write it, none ran while WPML served the site,
		// and the close's «Review: …zl_scope=review» opened on no page (092/wpml2 review).
		$this->membership_collector->rebuildAll();
		// …and said, once: a page cache kept the pages WPML painted (its switcher, its hreflang, its
		// links) until they expired — the close purged nothing (092/wpml2, counted on the lab).
		\ZeroLingua\Core\Hooks::action( 'zero_lingua/routes_changed' );
		$last = get_option( Persisted::WPML_IMPORT );
		if ( is_array( $last ) && is_array( $last['report'] ?? null ) ) {
			$last['report']['routes'] = gmdate( 'c' );
			update_option( Persisted::WPML_IMPORT, $last, false );
		}
	}

	/** What a step says when another one holds the import's lock. */
	public const BUSY = 'A step of this import is still running. Try again when it ends.';

	/** Every step $run logged is the import's, `unreviewed`'s or `identical`'s: never a role swap's (W-08). */
	private static function importRun( string $run ): bool {
		return array() === array_diff( array_keys( ( new WriteLog() )->summary( $run ) ), Import::STEPS, array( 'unreviewed', 'identical' ) );
	}

	/**
	 * $work under the import's lock: one step at a time, from the page and the shell alike —
	 * the row's `running` was read and then written, and the CLI never read it (audit 03-10).
	 * Held for as long as a step runs, hours on a big shop: a holder that died is taken
	 * over after a day, where MySQL cannot free it itself.
	 *
	 * @param callable():void $work
	 */
	private static function held( callable $work ): bool {
		return \ZeroLingua\Core\Lock::run( 'wpml_import', $work, 0, DAY_IN_SECONDS );
	}

	/** The import of a built plan, with this site's services. */
	private function importer( Plan $plan, Source $source ): Import {
		[ $rebuild_post, $rebuild_term ] = $this->rebuilders();
		return new Import( $plan, $source, $this->tm, $this->registry, new IdAliases(), new WriteLog(), $rebuild_post, $rebuild_term, $this->textCorrections(), $this->extractor, new UrlBases() );
	}

	/** The one door that writes text corrections, as the import and its undo use it. */
	private function textCorrections(): TextCorrections {
		return new TextCorrections( $this->registry, $this->tm, $this->extractor, new Hasher(), new CachePurge( $this->registry, $this->tm ) );
	}

	/**
	 * One post's and one term's routes, built again after their slugs changed.
	 *
	 * @return array{0:\Closure(int):void,1:\Closure(int):void}
	 */
	private function rebuilders(): array {
		$routes      = $this->routes_collector;
		$term_routes = $this->term_routes_collector;
		return array(
			static function ( int $id ) use ( $routes ): void {
				$post = get_post( $id );
				if ( $post instanceof \WP_Post ) {
					$routes->onSave( $id, $post );
				}
			},
			static function ( int $id ) use ( $term_routes ): void {
				$term_routes->onEditTerm( $id );
			},
		);
	}

	private function guard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			\WP_CLI::error( 'Migrating from WPML changes the whole site: run it as an administrator (--user=<id|login>).' );
		}
	}

	/**
	 * Dry run: what migrating from WPML would merge, alias, move and leave unresolved. Keeps the
	 * owner's summary for the import's page (Brief). One heavy job at a time: while an import step
	 * or another check holds the import's lock, it refuses; run it again when that ends.
	 *
	 * ## OPTIONS
	 *
	 * [--report=<file>]
	 * : Write the full report to this file.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zero-lingua wpml plan --user=1 --report=/tmp/wpml-plan.json
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function plan( array $args, array $assoc ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			\WP_CLI::error( 'The dry run reads the whole site: run it as an administrator (--user=<id|login>).' );
		}
		$report = $this->runPlan();
		if ( isset( $report['error'] ) ) {
			\WP_CLI::error( self::str( $report['error'] ) );
		}
		if ( ! empty( $assoc['report'] ) ) {
			$written = file_put_contents( (string) $assoc['report'], (string) wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			if ( false === $written ) {
				\WP_CLI::error( 'Could not write ' . $assoc['report'] );
			}
		}
		\WP_CLI::log( self::summary( $report ) );
	}

	/** @param array<string,mixed> $report */
	public static function summary( array $report ): string {
		$lines      = array();
		$languages  = self::arr( $report['languages'] ?? null );
		$active     = self::arr( $languages['active'] ?? null );
		$lang_parts = array();
		$hidden     = array();
		foreach ( $active as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$code         = self::str( $l['code'] ?? '' );
			$lang_parts[] = $code . ( ! empty( $l['default'] ) ? '*' : '' );
			if ( ! empty( $l['hidden'] ) ) {
				$hidden[] = $code;
			}
		}
		$lines[] = 'Languages: ' . implode( ', ', $lang_parts );
		$here    = self::arr( $languages['here'] ?? null );
		$names   = static fn( array $codes ): string => implode( ', ', array_map( static fn( mixed $c ): string => \ZeroLingua\Lang\Catalog::entry( self::str( $c ) )['native_name'] ?? self::str( $c ), $codes ) );
		$live    = self::arr( $here['live'] ?? null );
		if ( array() !== $live ) {
			$lines[] = '  Goes live: ' . $names( $live ) . ' (WPML showed it to your visitors; it was never live here).';
		}
		$kept = self::arr( $here['kept'] ?? null );
		if ( array() !== $kept ) {
			$lines[] = '  Stays not live: ' . $names( $kept ) . ' (WPML showed it, but here it was set not live or disabled). Go live from Languages if you want it.';
		}
		if ( array() !== $hidden ) {
			$lines[] = '  WPML hid from visitors: ' . $names( $hidden ) . ' (not live here).';
		}
		$lines[] = '';
		$lines[] = 'CONTENT (type: groups / copies / translations / same / unpaired source)';
		foreach ( self::arr( $report['content'] ?? null ) as $type => $s ) {
			if ( ! is_array( $s ) ) {
				continue;
			}
			$lines[] = sprintf( '  %s [mode %d]: %d / %d / %d / %d / %d', (string) $type, self::num( $s['mode'] ?? 0 ), self::num( $s['groups'] ?? 0 ), self::num( $s['copies'] ?? 0 ), self::num( $s['translations'] ?? 0 ), self::num( $s['same_as_source'] ?? 0 ), self::num( $s['unpaired_source'] ?? 0 ) );
		}
		$m       = self::arr( $report['media'] ?? null );
		$lines[] = sprintf( 'MEDIA: %d groups, %d copies (%d same file); alt %d, title %d, caption %d', self::num( $m['groups'] ?? 0 ), self::num( $m['copies'] ?? 0 ), self::num( $m['same_file'] ?? 0 ), self::num( $m['alt_translations'] ?? 0 ), self::num( $m['title_translations'] ?? 0 ), self::num( $m['caption_translations'] ?? 0 ) );
		$lines[] = 'TERMS (taxonomy: groups / copies / names / slugs differ)';
		foreach ( self::arr( $report['terms'] ?? null ) as $tax => $s ) {
			if ( ! is_array( $s ) ) {
				continue;
			}
			$lines[] = sprintf( '  %s: %d / %d / %d / %d', (string) $tax, self::num( $s['groups'] ?? 0 ), self::num( $s['copies'] ?? 0 ), self::num( $s['name_translations'] ?? 0 ), self::num( $s['slugs'] ?? 0 ) );
			foreach ( self::arr( $s['moved_at_close'] ?? null ) as $t ) {
				if ( ! is_array( $t ) ) {
					continue;
				}
				$lines[] = sprintf( '    at the close: posts %s move from «%s» (%s, term %d) to term %d, its original; the copy is then set apart.', implode( ', ', self::strList( $t['posts'] ?? null ) ), self::str( $t['title'] ?? '' ), self::str( $t['lang'] ?? '' ), self::num( $t['id'] ?? 0 ), self::num( $t['original'] ?? 0 ) );
			}
		}
		foreach ( self::arr( $report['menus'] ?? null ) as $m ) {
			if ( ! is_array( $m ) || empty( $m['same_shape'] ) ) {
				continue;
			}
			$m_langs = self::arr( $m['languages'] ?? null );
			if ( count( $m_langs ) <= 1 ) {
				continue;
			}
			$first = reset( $m_langs );
			if ( ! is_array( $first ) ) {
				continue;
			}
			$copies = array();
			foreach ( array_slice( $m_langs, 1, null, true ) as $l => $r ) {
				if ( is_array( $r ) ) {
					$copies[] = (string) $l . ' ' . self::str( $r['menu'] ?? '' );
				}
			}
			$lines[] = sprintf( 'MENU «%s» (%d): its copies (%s) have its shape and merge into it, with their labels as its translations; they are set apart at the close.', self::str( $first['name'] ?? '' ), self::num( $first['menu'] ?? 0 ), implode( ', ', $copies ) );
		}
		foreach ( self::arr( $report['products'] ?? null ) as $id => $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$p_orig  = self::num( $p['original'] ?? 0 );
			$p_lang  = self::str( $p['lang'] ?? '' );
			$p_stock = $p['stock'] ?? null;
			$lines[] = sprintf( 'PRODUCT «%s» (%d) is the %s copy of %d, published on its own: it merges into %d (%d order lines with the import; %d reviews and its addresses, which 301 to %d in %s, at the close; %d variations to theirs). %d keeps its own stock%s.', self::str( $p['title'] ?? '' ), (int) $id, $p_lang, $p_orig, $p_orig, self::num( $p['orders'] ?? 0 ), self::num( $p['reviews'] ?? 0 ), $p_orig, $p_lang, count( self::arr( $p['variations'] ?? null ) ), $p_orig, null === $p_stock ? '' : '; this one counted ' . self::str( $p_stock ) );
		}
		$reviews = self::arr( $report['reviews'] ?? null );
		if ( array() !== $reviews ) {
			$rev_parts = array();
			foreach ( $reviews as $rid => $rn ) {
				$rev_parts[] = sprintf( '%d (%d)', (int) $rid, self::num( $rn ) );
			}
			$lines[] = sprintf( 'REVIEWS: at the close, the reviews of product copies move to their originals, recounted there: %s.', implode( ', ', $rev_parts ) );
		}
		$unresolved = self::arr( $report['unresolved'] ?? null );
		foreach ( self::arr( self::arr( $unresolved['product_copy_by_hand'] ?? null )['examples'] ?? null ) as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$lines[] = sprintf( '  by hand: product «%s» (%d) looks like a copy WPML lost track of, but %s: it stays a product of its own. Merge or unpublish it by hand.', self::str( $p['title'] ?? '' ), self::num( $p['id'] ?? 0 ), self::str( $p['why'] ?? '' ) );
		}
		$c       = self::arr( $report['conflicts'] ?? null );
		$lines[] = sprintf( 'MEMORY: %d rows over %d sources; %d rows with conflicting translations, %d translated differently by page (each page keeps its own)', self::num( $c['memory_rows'] ?? 0 ), self::num( $c['sources'] ?? 0 ), self::num( $c['conflicting_rows'] ?? 0 ), self::num( $c['own_rows'] ?? 0 ) );
		foreach ( self::arr( $c['examples'] ?? null ) as $e ) {
			$e      = self::arr( $e );
			$pieces = array_map( static fn( mixed $v ): string => Plan::words( self::str( self::arr( $v )['text'] ?? '' ) ) . ' in ' . self::str( self::arr( $v )['pages'] ?? '' ), self::arr( $e['variants'] ?? null ) );
			$lines[] = sprintf( '  %s, for %s: %s', self::str( $e['lang'] ?? '' ), Plan::words( self::str( $e['source'] ?? '' ) ), implode( ' / ', $pieces ) );
		}
		$waits   = self::strList( $report['not_served'] ?? null );
		$lines[] = 'NOT SERVED: ' . count( $waits ) . ' translations have links or marks the original has not; each comes in as a draft and the page keeps the original until it is adjusted and saved';
		foreach ( $waits as $wait ) {
			$lines[] = '  ' . $wait;
		}
		$pages   = self::strList( $report['to_translate'] ?? null );
		$lines[] = 'TO TRANSLATE: ' . count( $pages ) . ' pages have texts WPML\'s copy does not match one to one (how many, per language)';
		foreach ( $pages as $page ) {
			$lines[] = '  ' . $page;
		}
		$kept = self::strList( $report['original_only'] ?? null );
		if ( array() !== $kept ) {
			$lines[] = 'KEPT IN THE ORIGINAL: ' . implode( ', ', $kept ) . ' (WPML did not translate them; Settings → content)';
		}
		$lines[] = 'ALIASES: ' . (string) wp_json_encode( $report['aliases'] ?? array() );
		$refs    = self::arr( $report['references'] ?? null );
		if ( is_array( $refs['order_lines'] ?? null ) ) {
			$o       = $refs['order_lines'];
			$lines[] = sprintf( 'ORDER LINES: %d lines, %d point at copies %s', self::num( $o['lines'] ?? 0 ), self::num( $o['to_copies'] ?? 0 ), (string) wp_json_encode( $o['by_language'] ?? array() ) );
		}
		$u       = self::arr( $report['urls'] ?? null );
		$lines[] = sprintf( 'URLS (%s): %s', ! empty( $u['wpml_loaded'] ) ? 'compared with WPML' : 'WPML not loaded, predicted only', (string) wp_json_encode( $u['summary'] ?? array() ) );
		if ( is_array( $report['options'] ?? null ) ) {
			$o       = $report['options'];
			$o_multi = self::arr( $o['multilingual'] ?? null );
			$lines[] = sprintf( 'OPTIONS: %d multilingual, %d admin-text paths', count( $o_multi ), self::num( $o['admin_texts'] ?? 0 ) );
			foreach ( $o_multi as $option => $m ) {
				if ( ! is_array( $m ) ) {
					continue;
				}
				$lines[] = sprintf( '  %s: %d texts, %d addresses, %d by hand', (string) $option, self::num( $m['texts'] ?? 0 ), self::num( $m['addresses'] ?? 0 ), count( self::arr( $m['by_hand'] ?? null ) ) );
			}
		}
		$unres_parts = array();
		foreach ( $unresolved as $k => $v ) {
			if ( is_array( $v ) ) {
				$unres_parts[] = (string) $k . ' ' . self::num( $v['count'] ?? 0 );
			}
		}
		$lines[] = 'UNRESOLVED: ' . implode( ', ', $unres_parts );
		foreach ( self::arr( self::arr( $unresolved['term_copy_in_use'] ?? null )['examples'] ?? null ) as $t ) {
			if ( ! is_array( $t ) ) {
				continue;
			}
			$lines[] = sprintf( '  by hand: «%s» (%s, term %d) stays a second term of %s: posts %s are not copies and hold it. Give them term %d before the close: variations and order lines name an attribute by slug, so the close does not move them.', self::str( $t['title'] ?? '' ), self::str( $t['lang'] ?? '' ), self::num( $t['id'] ?? 0 ), substr( self::str( $t['type'] ?? '' ), 4 ), implode( ', ', self::strList( $t['posts'] ?? null ) ), self::num( $t['original'] ?? 0 ) );
		}
		foreach ( self::arr( self::arr( $unresolved['menu_differs_per_language'] ?? null )['examples'] ?? null ) as $m ) {
			if ( ! is_array( $m ) ) {
				continue;
			}
			$m_items = array();
			foreach ( self::arr( $m['items'] ?? null ) as $l => $n ) {
				$m_items[] = sprintf( '%s %d', (string) $l, self::num( $n ) );
			}
			$m_menus = array();
			foreach ( self::arr( $m['menus'] ?? null ) as $l => $mid ) {
				$m_menus[] = sprintf( '%s %d', (string) $l, self::num( $mid ) );
			}
			$lines[] = sprintf( '  by hand: menu «%s» (%d) has a different number of items per language (%s): its copies (%s) stay separate menus after the close. Make each copy match the original item for item before the close, or rebuild it as one menu with translated labels and delete the copies.', self::str( $m['menu'] ?? '' ), self::num( $m['id'] ?? 0 ), implode( ', ', $m_items ), implode( ', ', $m_menus ) );
		}
		if ( is_array( $report['switchers'] ?? null ) ) {
			$w       = $report['switchers'];
			$lines[] = sprintf( 'SWITCHERS: %d in Bricks, %d in content, %d widgets replaced by Zerø Lingua\'s', self::num( $w['bricks'] ?? 0 ), self::num( $w['content'] ?? 0 ), self::num( $w['widgets'] ?? 0 ) );
			$w_menus = array_map( static fn( string $m ): string => 'menu «' . $m . '»: WPML added its switcher by a setting; add Zerø Lingua\'s to it by hand', self::strList( $w['menus'] ?? null ) );
			foreach ( array_merge( self::strList( $w['by_hand'] ?? null ), $w_menus ) as $item ) {
				$lines[] = '  by hand: ' . $item;
			}
		}
		if ( is_array( $report['asks_wpml'] ?? null ) ) {
			$asks    = $report['asks_wpml'];
			$lines[] = sprintf( 'CODE SAVED ON THE SITE THAT ASKS WPML: %d (rewrite it or switch the bridge on; plugin and theme files: wp zero-lingua wpml bridge scan)', count( $asks ) );
			foreach ( $asks as $where => $ask_names ) {
				$lines[] = '  by hand: ' . (string) $where . ': ' . implode( ', ', self::strList( $ask_names ) );
			}
		}
		return implode( "\n", $lines );
	}

	private static function str( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function num( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/** @return array<mixed,mixed> */
	private static function arr( mixed $value ): array {
		return is_array( $value ) ? $value : array();
	}

	/** @return list<string> */
	private static function strList( mixed $value ): array {
		$out = array();
		foreach ( self::arr( $value ) as $item ) {
			$out[] = self::str( $item );
		}
		return $out;
	}
}
