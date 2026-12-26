<?php
/**
 * `wp zero-lingua …`: the same services the panel drives, composed the same way, from a shell.
 *
 * MetaReadGate refuses WP-CLI because a command is a WRITER, so nothing here goes through a read
 * seam: it asks the STORE and the STATUS by hash (tests/cli-check.sh pins it). Each command asks its
 * panel twin's capability, so with no `--user` they all refuse; `translate` ENQUEUES on Core\AiQueue.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Cli;

use ZeroLingua\Admin\LoopShown;
use ZeroLingua\Core\AiQueue;
use ZeroLingua\Core\Recollector;
use ZeroLingua\IO\TranslationIo;
use ZeroLingua\Lang\Registry;
use ZeroLingua\License\License;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\IdentityRekey;
use ZeroLingua\Translate\Numbers;
use ZeroLingua\Translate\Status;

/**
 * Translate, inspect and exchange this site's translation memory.
 */
final class Commands {

	/** Export/import file formats — the three `IO\TranslationIo` speaks. */
	public const FORMATS = array( 'json', 'xliff', 'csv' );

	/** The two file formats that are written PER LANGUAGE and cannot guess one. */
	public const PER_LANGUAGE = array( 'xliff', 'csv' );

	/**
	 * @param AiQueue|null     $queue       null while WPML routes the site (Core\Plugin's
	 *                                      dormancy gate): there is nothing of ours to
	 *                                      translate, and `translate` says so instead of
	 *                                      writing jobs no runner would ever take.
	 * @param Recollector|null $recollector null only before boot; kept nullable so this
	 *                                      class never has to assume the composition root.
	 */
	public function __construct(
		private readonly Registry $registry,
		private readonly Status $status,
		private readonly TranslationMemory $tm,
		private readonly TranslationIo $io,
		private readonly Authz $authz,
		private readonly ?AiQueue $queue,
		private readonly ?Recollector $recollector,
		private readonly ?License $license = null
	) {}

	/**
	 * Wire the command, once, and only where WP-CLI exists.
	 *
	 * The guard is repeated here rather than trusted to the caller because this is
	 * the file that names `WP_CLI`: a boot that ever registered it on a web request
	 * would be a fatal on the first `\WP_CLI::` call, in a context that has no
	 * console to print it to.
	 */
	public static function register(
		Registry $registry,
		Status $status,
		TranslationMemory $tm,
		TranslationIo $io,
		Authz $authz,
		?AiQueue $queue,
		?Recollector $recollector,
		?License $license = null
	): void {
		if ( ! defined( 'WP_CLI' ) || ! \WP_CLI ) {
			return;
		}
		\WP_CLI::add_command( 'zero-lingua', new self( $registry, $status, $tm, $io, $authz, $queue, $recollector, $license ) );
	}

	/* ------------------------------------------------------------ status -- */

	/**
	 * What each language owes, and what the unattended queue is doing.
	 *
	 * ## OPTIONS
	 *
	 * [--lang=<code>]
	 * : Only this language. Default: every enabled non-default language.
	 *
	 * [--post=<id>]
	 * : One post's completeness (total / translated / approved of its own text, and `shown`: the posts its loops show that owe work there) instead of the site's.
	 *
	 * [--queue]
	 * : Report the AI work queue and the month's budget meter instead of the languages.
	 *
	 * [--format=<format>]
	 * : Render as table, json, csv, yaml or count.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua status
	 *     wp --user=1 zero-lingua status --post=42 --format=json
	 *     wp --user=1 zero-lingua status --queue
	 *
	 * @param string[]              $args       Positional arguments (none).
	 * @param array<string,mixed>   $assoc_args Flags.
	 */
	public function status( array $args, array $assoc_args ): void {
		// The panel's read tier: GET /ai-queue and the hub are `edit_posts`.
		$this->requireCap( 'edit_posts', 'read translation status' );
		$format = $this->flagString( $assoc_args, 'format', 'table' );

		if ( (bool) $this->flag( $assoc_args, 'queue', false ) ) {
			$this->renderQueue( $format );
			return;
		}

		$langs = $this->targetLanguages( $this->flagString( $assoc_args, 'lang' ) );
		$post  = $this->flagInt( $assoc_args, 'post', 0 );
		// What every page's loops show, measured to the end first (decision 16), as the fold seals
		// before it counts: a page whose walk is pending would count by its own text alone.
		LoopShown::onSweep( INF );
		if ( $post > 0 ) {
			$this->renderPost( $post, $langs, $format );
			return;
		}

		$stored = $this->tm->rows()->countsByLang();
		$rows   = array();
		foreach ( $langs as $lang ) {
			// The SAME projection the wp-admin list-table filter uses, so a number
			// here and a number on that screen cannot disagree. Two calls rather than
			// one because `postIdsMatching()` answers one side at a time; the cost is
			// the site's membership table twice, which is what the screen pays too.
			$rows[] = array(
				'language'   => $lang,
				'posts_todo' => count( $this->status->postIdsMatching( $lang, 'todo' ) ),
				'posts_done' => count( $this->status->postIdsMatching( $lang, 'done' ) ),
				'stored'     => (int) ( $stored[ $lang ] ?? 0 ),
				'live'       => $this->registry->isLive( $lang ) ? 'yes' : 'no',
			);
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'language', 'posts_todo', 'posts_done', 'stored', 'live' ) );
		if ( 'table' === $format ) {
			// The queue rides along for a human only. A machine asked for the language
			// table and must not get a second shape stapled to it — `--queue` is how a
			// machine asks for this, and it answers in whatever format was requested.
			\WP_CLI::log( '' );
			\WP_CLI::log( $this->queueLine() );
		}
	}

	/* --------------------------------------------------------- translate -- */

	/**
	 * Put missing strings on the AI work queue (Core\AiQueue), and optionally drain it.
	 *
	 * Nothing is translated in this process unless `--now` is given: the queue is
	 * what survives a closed terminal, a slow engine and a monthly budget, and it
	 * is already running from WP-cron on this site.
	 *
	 * ## OPTIONS
	 *
	 * [<lang>]
	 * : The target language code. Required with --post or --all; a bare --now drains whatever the queue already holds, in the languages it holds.
	 *
	 * [--post=<id>]
	 * : This post, and each post its loops show that owes this language work (a job each, as «translate this page» in the panel). Requires edit access to the post, exactly like the panel; a post its loops show that this user may not edit is left out, and the line says how many.
	 *
	 * [--all]
	 * : Every post this language owes work on, plus the site-global strings (menus, terms, loops, site identity). Requires manage_options.
	 *
	 * [--now]
	 * : Drain the whole queue in this process instead of leaving it to WP-cron. Exits non-zero when the queue stops, and says why.
	 *
	 * [--dry-run]
	 * : Say what would be enqueued. Writes nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua translate es --post=42
	 *     wp --user=1 zero-lingua translate es --all --dry-run
	 *     wp --user=1 zero-lingua translate es --all --now
	 *     wp --user=1 zero-lingua translate --now
	 *
	 * @param string[]            $args       [0] = language code, when a scope is named.
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function translate( array $args, array $assoc_args ): void {
		$this->requireCap( 'edit_posts', 'translate' );
		if ( ! $this->queue instanceof AiQueue ) {
			\WP_CLI::error( 'The engine is dormant (WPML is active on this site), so there is no queue to write to. Deactivate WPML, or use its own tools.' );
		}
		$post  = $this->flagInt( $assoc_args, 'post', 0 );
		$all   = (bool) $this->flag( $assoc_args, 'all', false );
		$dry   = (bool) $this->flag( $assoc_args, 'dry-run', false );
		$now   = (bool) $this->flag( $assoc_args, 'now', false );
		$scope = self::scopeOf( $post > 0, $all );
		if ( 'both' === $scope ) {
			\WP_CLI::error( '--post and --all name two different jobs. Pass one.' );
		}
		if ( 'none' === $scope && ! $now ) {
			// A `translate es` that quietly meant «the whole site» would be the most
			// expensive typo in the tool, so the empty scope is a refusal — unless
			// --now is there, which names the OTHER half of this verb on its own.
			\WP_CLI::error( 'Nothing named: pass --post=<id> for one post, --all for the site, or --now to drain what is already queued.' );
		}
		// The language is the enqueue's, so it is demanded exactly when there is one.
		// A bare --now still validates a code that was given — a typo must not read
		// as «I drained your es queue».
		$given = (string) ( $args[0] ?? '' );
		$lang  = ( 'none' !== $scope || '' !== $given ) ? $this->requireLang( $given ) : '';

		$plan    = array();
		$strings = 0;
		if ( 'none' !== $scope ) {
			// EVERYTHING IS COUNTED BEFORE ANYTHING IS WRITTEN, so `--dry-run` and the
			// real run walk the same road and can never disagree about the size of it.
			$left = 0;
			$plan = 'post' === $scope ? $this->planForPost( $post, $lang, $left ) : $this->planForSite( $lang );
			foreach ( $plan as $job ) {
				$strings += count( $job['hashes'] );
			}
			// The media texts apart: what is seen before paying for it.
			$media = (int) array_sum( array_column( $plan, 'media' ) );
			// …and the posts its loops show, each a job of its own (planForPost(), decision 16).
			$shown = 'post' === $scope ? count( array_diff( array_column( $plan, 'post' ), array( $post ) ) ) : 0;
			// …and, in a dry run, the figures with a unit (decision 17): sent like any string
			// and shown as work by no count, so the number here is said whole. One read.
			$figures = 0;
			if ( $dry && array() !== $plan ) {
				foreach ( $this->tm->rows()->sourcesForHashes( array_values( array_unique( array_merge( ...array_column( $plan, 'hashes' ) ) ) ) ) as $text ) {
					$figures += Numbers::isFigureWithUnit( (string) $text ) ? 1 : 0;
				}
			}
			\WP_CLI::log(
				sprintf(
					'%s → %s: %d job%s, %d string%s still missing%s.',
					'post' === $scope ? 'Post ' . $post : 'Site-wide',
					$lang,
					count( $plan ),
					1 === count( $plan ) ? '' : 's',
					$strings,
					1 === $strings ? '' : 's',
					( $media > 0 ? sprintf( ', %d of them media texts (titles, captions, alts)', $media ) : '' )
					. ( $figures > 0 ? sprintf( ', %d figures with a unit (they count nowhere as work)', $figures ) : '' )
					. ( $shown > 0 ? sprintf( ', %d of the jobs for post%s its loops show', $shown, 1 === $shown ? '' : 's' ) : '' )
					. ( $left > 0 ? sprintf( ', %d post%s its loops show left out (this user may not edit %s)', $left, 1 === $left ? '' : 's', 1 === $left ? 'it' : 'them' ) : '' )
				)
			);
		}
		if ( $dry ) {
			\WP_CLI::success( 'Dry run: nothing was enqueued and nothing was drained.' );
			return;
		}
		if ( 'none' !== $scope && array() === $plan ) {
			// Not an error: a language with nothing missing is a finished language.
			\WP_CLI::success( 'Nothing to enqueue.' );
			if ( ! $now ) {
				return;
			}
		}

		if ( array() !== $plan && ! ( $this->license ?? new License() )->unlocked() ) {
			\WP_CLI::error( 'AI translation is a Zerø Lingua Pro feature — activate your license to unlock it.' );
		}

		$enqueued = 0;
		foreach ( $plan as $job ) {
			if ( '' !== $this->queue->enqueue( $job['hashes'], $lang, $job['max'], $job['type'], $job['post'] ) ) {
				$enqueued += count( $job['hashes'] );
			}
		}
		if ( $enqueued > 0 ) {
			\WP_CLI::success( sprintf( '%d string%s queued. %s', $enqueued, 1 === $enqueued ? '' : 's', $this->queueLine() ) );
		}
		if ( ! $now ) {
			return;
		}

		// --now: the queue's own drain, the one its docblock reserves for WP-CLI and
		// the checks. It takes the advisory lock, so a cron runner already inside is
		// not raced — it simply returns 0 and the state below says who holds it.
		\WP_CLI::log( 'Draining the queue — every language it holds, not only the one named — which calls the model and can take hours.' );
		$done  = $this->queue->drain();
		$state = $this->queue->state();
		\WP_CLI::log( sprintf( '%d string%s handed to the translator. %s', $done, 1 === $done ? '' : 's', $this->queueLine() ) );
		if ( '' !== $state['stopped'] ) {
			// LOUD, and non-zero. A queue that stopped on the budget, the licence or a
			// missing key has written PART of the work and needs a person; a script
			// that read exit 0 here would report a finished translation that is not.
			\WP_CLI::error( sprintf( 'The queue stopped (%s): %s', '' !== $state['cause'] ? $state['cause'] : 'unknown', $state['stopped'] ) );
		}
		if ( $this->queue->rows()->pending() ) {
			\WP_CLI::error( 'The queue still holds work and this run took none of it — another runner (WP-cron, or a second wp process) holds the lock.' );
		}
		\WP_CLI::success( 'The queue is empty.' );
	}

	/* ------------------------------------------------------------ export -- */

	/**
	 * Write the translation memory out: JSON (the whole memory), XLIFF or CSV (one language).
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : The FILE format. json carries every language and every flag; xliff and csv are per language and need --lang.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - xliff
	 *   - csv
	 * ---
	 *
	 * [--lang=<code>]
	 * : The language, for xliff and csv.
	 *
	 * [--file=<path>]
	 * : Write here instead of to stdout. Refuses to overwrite without --force.
	 *
	 * [--force]
	 * : Overwrite an existing --file.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua export > memory.json
	 *     wp --user=1 zero-lingua export --format=xliff --lang=es --file=es.xliff
	 *
	 * @param string[]            $args       Positional arguments (none).
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function export( array $args, array $assoc_args ): void {
		// The exchange tab is `manage_options` (SettingsRoutes' $can_cfg), and this
		// dump is every string of every post on the site — including drafts and other
		// authors' content. The read tier that opens the panel is not enough.
		$this->requireCap( 'manage_options', 'export the translation memory' );
		$format = strtolower( $this->flagString( $assoc_args, 'format', 'json' ) );
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			\WP_CLI::error( sprintf( 'Unknown format "%s". One of: %s.', $format, implode( ', ', self::FORMATS ) ) );
		}
		$lang = $this->flagString( $assoc_args, 'lang' );
		if ( self::needsLanguage( $format ) ) {
			if ( '' === $lang ) {
				\WP_CLI::error( sprintf( '--format=%s writes ONE language: pass --lang=<code>.', $format ) );
			}
			$lang = $this->requireLang( $lang );
		}
		$content = match ( $format ) {
			'xliff' => $this->io->exportXliff( $lang ),
			'csv'   => $this->io->exportCsv( $lang ),
			default => $this->io->exportJson(),
		};

		$file = $this->flagString( $assoc_args, 'file' );
		if ( '' === $file ) {
			// Straight to stdout so a shell can redirect it. `echo` rather than
			// WP_CLI::log(): a log line is prose for a person, this is the artefact.
			echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return;
		}
		if ( file_exists( $file ) && ! (bool) $this->flag( $assoc_args, 'force', false ) ) {
			\WP_CLI::error( sprintf( '%s exists. Pass --force to overwrite it.', $file ) );
		}
		if ( false === file_put_contents( $file, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			\WP_CLI::error( sprintf( 'Could not write %s.', $file ) );
		}
		\WP_CLI::success( sprintf( '%s written (%d bytes, %s%s).', $file, strlen( $content ), $format, '' !== $lang ? ' / ' . $lang : '' ) );
	}

	/* ------------------------------------------------------------ import -- */

	/**
	 * Read a JSON / XLIFF / CSV file back into the translation memory.
	 *
	 * Everything imported lands as `draft` — a file from a translator or another
	 * tool is unvetted, and nothing it carries goes live until a person approves
	 * the language. Rows the write guards refuse (placeholders, inline HTML shape,
	 * a repointed URL, an SEO template) are counted and reported, never written and
	 * never dropped in silence. So are the rows an XLIFF or a CSV would change over a
	 * LOCKED translation: left as they were — unlock them to import.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to the file.
	 *
	 * [--format=<format>]
	 * : Force the format. Default: sniffed from the file extension.
	 * ---
	 * default: auto
	 * options:
	 *   - auto
	 *   - json
	 *   - xliff
	 *   - csv
	 * ---
	 *
	 * [--lang=<code>]
	 * : The language a CSV's target column belongs to. Required for csv.
	 *
	 * [--yes]
	 * : Do not ask before writing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua import memory.json --yes
	 *     wp --user=1 zero-lingua import es.csv --lang=es --yes
	 *
	 * @param string[]            $args       [0] = file path.
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function import( array $args, array $assoc_args ): void {
		$this->requireCap( 'manage_options', 'import into the translation memory' );
		$file = (string) ( $args[0] ?? '' );
		if ( '' === $file || ! is_readable( $file ) ) {
			\WP_CLI::error( sprintf( 'Cannot read %s.', '' === $file ? '(no file given)' : $file ) );
		}
		$format = strtolower( $this->flagString( $assoc_args, 'format', 'auto' ) );
		if ( 'auto' !== $format && ! in_array( $format, self::FORMATS, true ) ) {
			\WP_CLI::error( sprintf( 'Unknown format "%s". One of: auto, %s.', $format, implode( ', ', self::FORMATS ) ) );
		}
		$lang = $this->flagString( $assoc_args, 'lang' );
		// CSV has no language of its own — the file is one column of target text and
		// nothing in it says which language that is. Sniffing the extension here (the
		// same rule TranslationIo::import uses) so the refusal comes BEFORE the read.
		if ( self::needsLanguage( self::sniff( $format, $file ) ) ) {
			if ( '' === $lang ) {
				\WP_CLI::error( 'A CSV carries one language and does not name it: pass --lang=<code>.' );
			}
			$lang = $this->requireLang( $lang );
		}
		$content = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		// SAY WHAT IT WILL DO. An import writes over the memory of a live site and
		// there is no undo for it; the panel asks with a file picker and a button,
		// and this is the shell's version of that pause.
		\WP_CLI::log(
			sprintf(
				'About to import %s (%d bytes, format %s%s) into %s. Every row lands as a DRAFT.',
				$file,
				strlen( $content ),
				self::sniff( $format, $file ),
				'' !== $lang ? ', language ' . $lang : '',
				home_url()
			)
		);
		self::confirm( 'Write it?', $assoc_args );

		$result  = $this->io->import( $content, $format, $file, $lang );
		$error   = (string) ( $result['error'] ?? '' );
		$refused = (int) ( $result['refused'] ?? 0 );
		$locked  = (int) ( $result['locked'] ?? 0 );
		if ( '' !== $error ) {
			// A file the importer could not read is a failure, not a quiet zero — even
			// when it happened to write some rows before it gave up.
			\WP_CLI::error( sprintf( 'Import failed: %s (%d row%s written first).', $error, (int) $result['imported'], 1 === (int) $result['imported'] ? '' : 's' ) );
		}
		if ( $refused > 0 ) {
			\WP_CLI::warning( sprintf( '%d row%s refused by the write guards (placeholders, inline HTML, a URL destination or an SEO template) and %s not imported.', $refused, 1 === $refused ? '' : 's', 1 === $refused ? 'was' : 'were' ) );
		}
		if ( $locked > 0 ) {
			\WP_CLI::warning( sprintf( '%d locked translation%s left as %s — unlock %s to import.', $locked, 1 === $locked ? ' was' : 's were', 1 === $locked ? 'it was' : 'they were', 1 === $locked ? 'it' : 'them' ) );
		}
		\WP_CLI::success(
			sprintf(
				'%d row%s imported as drafts%s%s.',
				(int) $result['imported'],
				1 === (int) $result['imported'] ? '' : 's',
				isset( $result['glossary'] ) && (int) $result['glossary'] > 0 ? sprintf( ', %d glossary entries', (int) $result['glossary'] ) : '',
				isset( $result['briefs'] ) && (int) $result['briefs'] > 0 ? sprintf( ', %d language briefs', (int) $result['briefs'] ) : ''
			)
		);
	}

	/* --------------------------------------------------------- recollect -- */

	/**
	 * Run the pending re-collect pass to completion (Core\Recollector).
	 *
	 * Rows follow the CLAIM: membership is computed live but source rows are
	 * written on save, so the day a collector claims more, every post nobody
	 * re-saved owns strings the memory has never seen. The pass is armed
	 * automatically whenever the claim shape changes and drains itself from
	 * WP-cron; this is the door for a site with no cron, or for a person who does
	 * not want to wait.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Say whether a pass is pending. Runs nothing.
	 *
	 * [--yes]
	 * : Do not ask before running.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua recollect --dry-run
	 *     wp --user=1 zero-lingua recollect --yes
	 *
	 * @param string[]            $args       Positional arguments (none).
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function recollect( array $args, array $assoc_args ): void {
		// Recollector::runFromAdmin() gates itself on manage_options; this is the same
		// pass by another door and asks the same thing.
		$this->requireCap( 'manage_options', 'run the re-collect pass' );
		if ( ! $this->recollector instanceof Recollector ) {
			\WP_CLI::error( 'The plugin did not expose its re-collect pass — is the engine booted here?' );
		}
		if ( ! $this->recollector->pending() ) {
			\WP_CLI::success( 'No pass is pending: the rows already match the current claim shape (' . Recollector::shape() . ').' );
			return;
		}
		$raw_cursor = get_option( Recollector::CURSOR_OPTION, 0 );
		$cursor     = is_numeric( $raw_cursor ) ? (int) $raw_cursor : 0;
		$so_far = Recollector::progress() ?? array( 0, 0 );   // an update's walks over every post are this pass too
		\WP_CLI::log( sprintf( 'A pass is pending from post id %d up (%s), for claim shape %s. It re-runs every collector over every post — exactly what a save does.', $cursor, $so_far[1] > 0 ? $so_far[0] . ' of ' . $so_far[1] . ' posts done' : 'not started', Recollector::shape() ) );
		if ( (bool) $this->flag( $assoc_args, 'dry-run', false ) ) {
			\WP_CLI::success( 'Dry run: nothing was re-collected.' );
			return;
		}
		self::confirm( 'Run it now?', $assoc_args );
		$done = $this->recollector->drain();
		if ( $this->recollector->pending() ) {
			// drain() returns on 0 rather than spinning: either another runner holds
			// the advisory lock, the schema is not current yet, or the pass could not
			// move. Each needs saying.
			if ( ! \ZeroLingua\Core\Upgrader::schemaReady() ) {
				\WP_CLI::error( sprintf( 'Stopped after %d post%s with the pass still pending — the database schema is not current yet (another request is upgrading it, or it has not been upgraded): the pass waits for it.', $done, 1 === $done ? '' : 's' ) );
			}
			\WP_CLI::error( sprintf( 'Stopped after %d post%s with the pass still pending — another runner (WP-cron, or a second wp process) holds the lock.', $done, 1 === $done ? '' : 's' ) );
		}
		\WP_CLI::success( sprintf( '%d post%s re-collected; the claim shape is stamped.', $done, 1 === $done ? '' : 's' ) );
	}

	/* --------------------------------------------------------- set-aside -- */

	/**
	 * What the content-key update kept instead of deleting — and the way back.
	 *
	 * When two old keys of one sentence collided (Translate\IdentityRekey), the text
	 * that lost was SET ASIDE if a person or a file wrote it, or if it was approved:
	 * never deleted. An approved translation whose marks no longer fit its source's
	 * (Translate\MarkupSetAside) was set aside as it was and put to draft for review. A
	 * row that could not be moved after its tries is named too, and so are the rows the
	 * update could not recognise and the ones it never reached. This lists them, puts a
	 * set-aside text back, or lets it go.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list, restore or discard.
	 * ---
	 * options:
	 *   - list
	 *   - restore
	 *   - discard
	 * ---
	 *
	 * [<id>]
	 * : The id `list` prints. Required by restore and discard.
	 *
	 * [--format=<format>]
	 * : For list: table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua set-aside list
	 *     wp --user=1 zero-lingua set-aside restore 3f2a9c01b7de
	 *     wp --user=1 zero-lingua set-aside discard 3f2a9c01b7de
	 *
	 * `restore` writes the text back as the translation of its key, as a DRAFT — not
	 * served until someone approves it — with the lock it had when it was set aside, and
	 * sets aside whatever translation stood there first: restoring loses nothing. When
	 * that translation already says the same (the same words and marks), nothing is
	 * written: the copy is removed and the translation keeps its state and its lock.
	 *
	 * @subcommand set-aside
	 *
	 * @param string[]            $args       [action, id].
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function set_aside( array $args, array $assoc_args ): void {
		$this->requireCap( 'manage_options', 'read or change what the content-key update set aside' );
		$action = (string) ( $args[0] ?? 'list' );
		if ( 'list' === $action ) {
			$entries = $this->tm->setAside()->setAsideAll();
			$lost    = array();
			foreach ( IdentityRekey::failures() as $old => $row ) {
				if ( isset( IdentityRekey::givenUp()[ $old ] ) ) {
					$lost[] = array( 'old key' => $old, 'new key' => $row['new'], 'tries' => $row['tries'], 'why' => $row['why'] );
				}
			}
			$unprovable = IdentityRekey::unprovable();
			$duplicates = IdentityRekey::duplicates();
			$stopped    = IdentityRekey::abandoned();
			$unreached  = '' === $stopped ? array() : $this->unreachedByRekey();
			IdentityRekey::refreshSummary( $this->tm );
			if ( 'json' === $this->flagString( $assoc_args, 'format' ) ) {
				\WP_CLI::log( (string) wp_json_encode( array( 'set_aside' => $entries, 'not_moved' => $lost, 'unprovable' => $unprovable['hashes'], 'unprovable_more' => $unprovable['more'], 'older_duplicates' => $duplicates['rows'], 'older_duplicates_more' => $duplicates['more'], 'not_reached' => $unreached ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
				return;
			}
			if ( array() === $entries && array() === $lost && array() === $unprovable['hashes'] && array() === $duplicates['rows'] && '' === $stopped ) {
				\WP_CLI::success( 'Nothing was set aside, and every row moved.' );
				return;
			}
			$unfit     = array_values( array_filter( $entries, static fn( array $e ): bool => TranslationMemory::SET_ASIDE_MARKUP === ( $e['why'] ?? '' ) ) );
			$collided  = array_values( array_filter( $entries, static fn( array $e ): bool => TranslationMemory::SET_ASIDE_MARKUP !== ( $e['why'] ?? '' ) ) );
			$row_of    = static fn( array $e ): array => array(
				'id'     => (string) $e['id'],
				'key'    => (string) $e['hash'],
				'lang'   => (string) $e['lang'],
				'slot'   => (string) $e['context'],
				'origin' => (string) $e['origin'],
				'review' => (string) $e['review'],
				'locked' => empty( $e['locked'] ) ? 'no' : 'yes',
				'text'   => self::excerpt( (string) $e['text'] ),
				'kept'   => self::excerpt( (string) $e['kept'] ),
			);
			if ( array() !== $collided ) {
				\WP_CLI::log( sprintf( '%d text(s) set aside:', count( $collided ) ) );
				\WP_CLI\Utils\format_items( 'table', array_map( $row_of, $collided ), array( 'id', 'key', 'lang', 'slot', 'origin', 'review', 'locked', 'text', 'kept' ) );
			}
			if ( array() !== $unfit ) {
				// The row itself is a DRAFT now, with this same text: fix its marks and approve it,
				// or restore/discard the copy. `review` is the state it had when it was set aside.
				\WP_CLI::log( sprintf( '%d translation(s) no longer fit their source\'s markup and were set aside for review (each is a draft now, with the same text):', count( $unfit ) ) );
				\WP_CLI\Utils\format_items( 'table', array_map( $row_of, $unfit ), array( 'id', 'key', 'lang', 'slot', 'origin', 'review', 'locked', 'text' ) );
			}
			if ( array() !== $lost ) {
				\WP_CLI::log( sprintf( '%d row(s) could not be moved to their new key:', count( $lost ) ) );
				\WP_CLI\Utils\format_items( 'table', $lost, array( 'old key', 'new key', 'tries', 'why' ) );
			}
			if ( '' !== $stopped ) {
				\WP_CLI::log( sprintf( 'The content-key update stopped before it reached every row (its scan began %s). %d row(s) it did not reach are still keyed the old way:', $stopped, count( $unreached ) ) );
				if ( array() !== $unreached ) {
					\WP_CLI\Utils\format_items( 'table', array_map( static fn( string $old, string $new ): array => array( 'old key' => $old, 'new key' => $new ), array_keys( $unreached ), array_values( $unreached ) ), array( 'old key', 'new key' ) );
				}
			}
			if ( array() !== $unprovable['hashes'] ) {
				\WP_CLI::log( sprintf( '%d row(s) are keyed neither the old way nor the new one, and were left as they were:', count( $unprovable['hashes'] ) + $unprovable['more'] ) );
				\WP_CLI\Utils\format_items( 'table', array_map( static fn( string $h ): array => array( 'key' => $h ), $unprovable['hashes'] ), array( 'key' ) );
				if ( $unprovable['more'] > 0 ) {
					\WP_CLI::log( sprintf( '…and %d more, not named.', $unprovable['more'] ) );
				}
			}
			// Not counted in wp-admin: the same bytes are served from the row beside them.
			if ( array() !== $duplicates['rows'] ) {
				\WP_CLI::log( sprintf( '%d older duplicate(s), left as they were — the same text, byte for byte, as the row under its current key:', count( $duplicates['rows'] ) + $duplicates['more'] ) );
				\WP_CLI\Utils\format_items( 'table', array_map( static fn( string $h, string $current ): array => array( 'key' => $h, 'current key' => $current ), array_keys( $duplicates['rows'] ), array_values( $duplicates['rows'] ) ), array( 'key', 'current key' ) );
				if ( $duplicates['more'] > 0 ) {
					\WP_CLI::log( sprintf( '…and %d more, not named.', $duplicates['more'] ) );
				}
			}
			return;
		}
		if ( ! in_array( $action, array( 'restore', 'discard' ), true ) ) {
			\WP_CLI::error( sprintf( 'Unknown action "%s": use list, restore or discard.', $action ) );
		}
		$id = (string) ( $args[1] ?? '' );
		if ( '' === $id ) {
			\WP_CLI::error( sprintf( '%s needs the id `wp zero-lingua set-aside list` prints.', $action ) );
		}
		if ( null === $this->tm->setAside()->setAsideById( $id ) ) {
			\WP_CLI::error( sprintf( 'No set-aside text has the id "%s".', $id ) );
		}
		if ( 'discard' === $action ) {
			$gone = $this->tm->setAside()->discardSetAside( $id );
			IdentityRekey::refreshSummary( $this->tm );
			if ( ! $gone ) {
				\WP_CLI::error( sprintf( 'The set-aside text "%s" could not be removed.', $id ) );
			}
			\WP_CLI::success( sprintf( 'Discarded %s.', $id ) );
			return;
		}
		$done = $this->tm->setAside()->restoreSetAside( $id );
		IdentityRekey::refreshSummary( $this->tm );
		if ( ! $done['ok'] ) {
			\WP_CLI::error( sprintf( 'Not restored: %s.', $done['why'] ) );
		}
		if ( $done['same'] ) {
			// A restore of the words the translation already says is not a restore.
			// Said, so nobody reads «removed» as «lost».
			\WP_CLI::success( sprintf( 'Nothing to restore: the translation of that key already says the same (the same words and marks). The set-aside copy %s is removed; the translation keeps its state and its lock.', $id ) );
			return;
		}
		$said = sprintf( 'Restored %1$s as a DRAFT translation of its key, with its own lock %2$s.', $id, $done['locked'] ? 'on' : 'off' );
		if ( '' !== $done['set_aside'] ) {
			$said .= sprintf( ' The translation that stood there is set aside as %s.', $done['set_aside'] );
		}
		// A draft is not served (approvedSql): the one thing a person must not have to find
		// out by looking at the page.
		$said .= $done['unpublished']
			? ' That translation was being served: this key now serves its original until someone approves the draft.'
			: ' A draft is not served until someone approves it.';
		\WP_CLI::success( $said );
	}

	/**
	 * The rows a re-key the pass gave up never reached: every candidate still keyed the old
	 * way that is not already named as given up — old key => new key. A whole scan, which a
	 * command can afford and a page load cannot; asked only when the ledger says the scan
	 * was abandoned.
	 *
	 * @return array<string,string>
	 */
	private function unreachedByRekey(): array {
		$rekey = new IdentityRekey( $this->tm, new \ZeroLingua\Store\StringMembership(), new \ZeroLingua\Translate\Hasher() );
		$given = IdentityRekey::givenUp();
		$out   = array();
		$after = '';
		do {
			$rows = $this->tm->rekeys()->rekeyCandidates( $after, 500 );
			foreach ( $rows as $row ) {
				$hash = (string) $row['hash'];
				$new  = isset( $given[ $hash ] ) ? null : $rekey->newKey( $hash, (string) $row['source_text'] );
				if ( null !== $new ) {
					$out[ $hash ] = $new;
				}
			}
			$after = array() === $rows ? $after : (string) $rows[ count( $rows ) - 1 ]['hash'];
		} while ( 500 === count( $rows ) );
		return $out;
	}

	/** One line of a text for a table. */
	private static function excerpt( string $text ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return mb_strlen( $text ) > 60 ? mb_substr( $text, 0, 59 ) . '…' : $text;
	}

	/* ------------------------------------------------------- pure helpers -- */

	/**
	 * Which scope the two flags name — the whole decision, with no WP-CLI in it so
	 * a unit test can hold it. 'both' is always a refusal; 'none' is a refusal
	 * unless `--now` is also there, because a `translate es` that quietly meant
	 * «the whole site» would be the most expensive typo in the tool.
	 */
	public static function scopeOf( bool $has_post, bool $all ): string {
		if ( $has_post && $all ) {
			return 'both';
		}
		if ( $has_post ) {
			return 'post';
		}
		return $all ? 'all' : 'none';
	}

	/**
	 * Is this id a post whose type is still registered — the question that must be
	 * answered BEFORE `current_user_can( 'edit_post', … )`?
	 *
	 * Core's `map_meta_cap()` calls `_doing_it_wrong()` for a post whose type nobody
	 * registered, so the capability check itself writes to the log. Static and pure
	 * of WP-CLI so both callers and a unit test can hold it.
	 */
	public static function editable( int $post_id ): bool {
		$post = get_post( $post_id );
		return $post instanceof \WP_Post && post_type_exists( $post->post_type );
	}

	/** Does this file format carry exactly one language, which the file cannot name? */
	public static function needsLanguage( string $format ): bool {
		return in_array( strtolower( $format ), self::PER_LANGUAGE, true );
	}

	/**
	 * The format an import will actually use — the SAME extension rule
	 * `TranslationIo::import()` applies, asked early so a missing `--lang` is a
	 * refusal before the file is read rather than a CSV imported under ''.
	 */
	public static function sniff( string $format, string $filename ): string {
		$format = strtolower( trim( $format ) );
		if ( '' !== $format && 'auto' !== $format ) {
			return $format;
		}
		$name = strtolower( $filename );
		if ( str_ends_with( $name, '.xliff' ) || str_ends_with( $name, '.xlf' ) ) {
			return 'xliff';
		}
		return str_ends_with( $name, '.csv' ) ? 'csv' : 'json';
	}

	/* ------------------------------------------------------ the plumbing -- */

	/**
	 * The capability gate, in one place and phrased once.
	 *
	 * `current_user_can()` and nothing else: with no `--user` there is no user and
	 * every capability is false, which is the refusal we want AND the message we
	 * want, because the fix is a flag rather than a code change.
	 */
	private function requireCap( string $cap, string $verb ): void {
		$refusal = self::capRefusal( $cap, $verb );
		if ( null !== $refusal ) {
			\WP_CLI::error( $refusal );
		}
	}

	/**
	 * The refusal requireCap() prints, or null when the current user holds $cap — public and
	 * free of WP-CLI so every `wp zero-lingua` verb (Cli\TextCommands too) says it in the same
	 * words, and a test can hold them. `$object` is the id a meta capability is asked about
	 * (`edit_post` on post 12, `edit_term` on term 7), exactly as current_user_can() takes it.
	 */
	public static function capRefusal( string $cap, string $verb, int ...$object ): ?string {
		if ( current_user_can( $cap, ...$object ) ) {
			return null;
		}
		return 0 === get_current_user_id()
			? sprintf( 'wp-cli runs as nobody, and "%s" needs the %s capability. Re-run with --user=<id|login|email>.', $verb, $cap )
			: sprintf( 'This user may not %s: the %s capability is missing.', $verb, $cap );
	}

	/**
	 * WP-CLI's confirm(), which waits for ever where nobody can answer: a script gets two seconds to have
	 * said «y» (`echo y |`), then the way to say it.
	 *
	 * @param array<string,mixed> $assoc_args
	 */
	public static function confirm( string $question, array $assoc_args = array() ): void {
		if ( ! empty( $assoc_args['yes'] ) || stream_isatty( STDIN ) ) {
			\WP_CLI::confirm( $question, $assoc_args );
			return;
		}
		$read = array( STDIN );
		$none = null;
		if ( 1 !== stream_select( $read, $none, $none, 2 ) || 'y' !== strtolower( trim( (string) fgets( STDIN ) ) ) ) {
			\WP_CLI::error( $question . ' Nobody here to answer: nothing was written. Add --yes.' );
		}
	}

	/**
	 * A post this site can still speak about, or a refusal. The type check is not
	 * pedantry: see `editable()` for the notice core writes without it.
	 */
	private function requirePost( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			\WP_CLI::error( sprintf( 'No post with id %d.', $post_id ) );
		}
		if ( ! post_type_exists( $post->post_type ) ) {
			\WP_CLI::error( sprintf( 'Post %d is of type "%s", which nothing registers on this site — there is no screen for it and no capability to check against it.', $post_id, $post->post_type ) );
		}
	}

	/** A language code the registry knows and serves, or a refusal that lists them. */
	private function requireLang( string $code ): string {
		$code = sanitize_key( $code );
		if ( '' === $code ) {
			\WP_CLI::error( 'No language given.' );
		}
		if ( ! $this->registry->isEnabled( $code ) ) {
			\WP_CLI::error( sprintf( 'Unknown or disabled language "%s". Enabled: %s.', $code, implode( ', ', $this->enabledCodes() ) ?: '(none)' ) );
		}
		if ( in_array( $code, $this->defaultCodes(), true ) ) {
			\WP_CLI::error( sprintf( '"%s" is this site\'s default language — it is the source, not a target.', $code ) );
		}
		return $code;
	}

	/** @return string[] every enabled code, default included */
	private function enabledCodes(): array {
		return array_values( array_filter( array_map( static fn( array $l ): string => is_scalar( $l['code'] ?? null ) ? (string) $l['code'] : '', $this->registry->enabled() ) ) );
	}

	/** @return string[] the default language's code (a list so the check reads the same either way) */
	private function defaultCodes(): array {
		$raw     = $this->registry->default()['code'] ?? '';
		$default = is_scalar( $raw ) ? (string) $raw : '';
		return '' === $default ? array() : array( $default );
	}

	/**
	 * The languages a command works over: the one asked for, or every enabled
	 * non-default one.
	 *
	 * @return string[]
	 */
	private function targetLanguages( string $only ): array {
		if ( '' !== $only ) {
			return array( $this->requireLang( $only ) );
		}
		$default = $this->defaultCodes();
		$out     = array_values( array_diff( $this->enabledCodes(), $default ) );
		if ( array() === $out ) {
			\WP_CLI::error( 'No enabled target language on this site — add one in Open console → settings → languages: ' . \ZeroLingua\Admin\SettingsTabs::url( 'languages' ) );
		}
		return $out;
	}

	/**
	 * One post's work, in AiQueue::enqueue()'s shape, plus a job for each post its loops show that owes
	 * this language work (decision 16). A shown post this user may not edit is left out and counted in
	 * $left_out. A caller who cannot publish the post queues drafts for somebody to approve.
	 *
	 * @return array<int,array{hashes:string[],max:string,type:?string,post:int}>
	 */
	private function planForPost( int $post_id, string $lang, int &$left_out = 0 ): array {
		$this->requirePost( $post_id );
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			\WP_CLI::error( sprintf( 'This user may not edit post %d.', $post_id ) );
		}
		$plan  = array();
		$shown = $this->status->completenessOf( $this->status->postHashes( $post_id ), $lang, $post_id )['loops'] ?? array();
		foreach ( array_merge( array( $post_id ), array_map( 'intval', $shown ) ) as $id ) {
			$missing = $this->missing( $this->status->postHashes( $id ), $lang );
			if ( array() !== $missing && $id !== $post_id && ! current_user_can( 'edit_post', $id ) ) {
				++$left_out;
			} elseif ( array() !== $missing ) {
				$plan[] = array(
					'hashes' => $missing,
					'max'    => $this->authz->canPublishPost( $id ) ? TranslationMemory::REVIEW_APPROVED : TranslationMemory::REVIEW_DRAFT,
					'type'   => get_post_type( $id ) ?: null,
					'post'   => $id,
				);
			}
		}
		return $plan;
	}

	/**
	 * The whole site's work: one job per post that still owes this language something, plus ONE job for
	 * the ownerless site-global strings. Separate because their permission tier is (canPublishPost() vs
	 * canApproveOwnerless()). O(posts), which is why it enqueues.
	 *
	 * @return array<int,array{hashes:string[],max:string,type:?string,post:int,media?:int}> media: of the hashes, how many are media texts
	 */
	private function planForSite( string $lang ): array {
		$this->requireCap( 'manage_options', 'translate the whole site' );
		$plan = array();
		// WORK, not the count: a post whose only gap is a figure with a unit is done in
		// every status word (decision 17) and still has a job here, since figures go to
		// the AI with the rest.
		foreach ( $this->status->postIdsMatching( $lang, 'todo', array(), true ) as $post_id ) {
			// A type nobody registered is skipped before the capability is asked: map_meta_cap would
			// call _doing_it_wrong into the debug.log the gate judges, and wp-admin has no screen for
			// such a post either.
			if ( ! self::editable( $post_id ) ) {
				continue;
			}
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}
			$missing = $this->missing( $this->status->postHashes( $post_id ), $lang );
			// One read per post and never again in this walk: without the forget,
			// Status would keep the parsed units of every post on the site until the
			// command exits (the same bound MembershipCollector::onSave() keeps).
			$this->status->forgetPost( $post_id );
			if ( array() === $missing ) {
				continue;
			}
			$plan[] = array(
				'hashes' => $missing,
				'max'    => $this->authz->canPublishPost( $post_id ) ? TranslationMemory::REVIEW_APPROVED : TranslationMemory::REVIEW_DRAFT,
				'type'   => get_post_type( $post_id ) ?: null,
				'post'   => $post_id,
			);
		}
		// The site-global tier: menus, terms, loops, site identity, the strings a
		// theme registered through zero_lingua_text(). No post owns them, so the
		// membership query above cannot see them and `--all` without this would
		// silently leave the chrome of the site in the source language.
		$rows      = $this->tm->sources()->allStrings();
		$all       = array_map( static fn( array $row ): string => (string) $row['hash'], $rows );
		// Minus the tombstones: a row no post owns and nobody declared site-wide is
		// not chrome, it is a sentence the site no longer prints (a trashed post's
		// text; the runs of an Etch paragraph that became one row). Sending those to
		// the model is paid work for nothing.
		$ownerless = array_diff( $this->tm->ownership()->unownedHashes( $all ), $this->tm->ownership()->tombstoneHashes( $all ) );
		$ownerless = array_values( array_filter( $ownerless, array( $this->authz, 'canTranslateHash' ) ) );
		$ownerless = $this->missing( $ownerless, $lang );
		if ( array() !== $ownerless ) {
			$plan[] = array(
				'hashes' => $ownerless,
				'max'    => $this->authz->canApproveOwnerless() ? TranslationMemory::REVIEW_APPROVED : TranslationMemory::REVIEW_DRAFT,
				'type'   => null,
				'post'   => 0,
				'media'  => self::mediaAmong( $ownerless, $rows ),
			);
		}
		return $plan;
	}

	/**
	 * Of $hashes, how many are media texts — an attachment's title, caption or alt
	 * (Producer::MEDIA), site-wide, so in planForSite()'s last job — counted apart from the
	 * rows allStrings() already read. Static and pure for a unit test.
	 *
	 * @param string[]                       $hashes
	 * @param array<int,array<string,mixed>> $rows allStrings()
	 */
	public static function mediaAmong( array $hashes, array $rows ): int {
		$media = array_filter( $rows, static fn( array $row ): bool => ( ( is_numeric( $row['producers'] ?? null ) ? (int) $row['producers'] : 0 ) & Producer::MEDIA ) > 0 );
		return count( array_intersect( $hashes, array_column( $media, 'hash' ) ) );
	}

	/**
	 * Only what this language is still missing — the same filter the panel's
	 * enqueue applies, and for the same reason: «N queued» must be a number of
	 * strings the model will be asked for, not a number of strings we happened to
	 * list. A draft awaiting review counts as present; translateHashes() would skip
	 * it anyway, and promising work over it would be a lie in the count.
	 *
	 * @param string[] $hashes
	 * @return string[]
	 */
	private function missing( array $hashes, string $lang ): array {
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( array() === $hashes ) {
			return array();
		}
		$have = $this->tm->rows()->translationsForHashes( $hashes );
		return array_values( array_filter( $hashes, static fn( string $h ): bool => ! TranslationMemory::isTranslatedText( $have[ $h ][ $lang ] ?? null ) ) );
	}

	/**
	 * One post, every language: the metabox's own numbers, in a table.
	 *
	 * @param string[] $langs
	 */
	private function renderPost( int $post_id, array $langs, string $format ): void {
		$this->requirePost( $post_id );
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			\WP_CLI::error( sprintf( 'This user may not read post %d.', $post_id ) );
		}
		$hashes = $this->status->postHashes( $post_id );
		$rows   = array();
		foreach ( $langs as $lang ) {
			$c      = $this->status->completenessOf( $hashes, $lang, $post_id );
			$rows[] = array(
				'language'   => $lang,
				'total'      => (int) ( $c['total'] ?? 0 ),
				'translated' => (int) ( $c['translated'] ?? 0 ),
				'approved'   => (int) ( $c['approved'] ?? 0 ),
				'shown'      => count( $c['loops'] ?? array() ),
				'state'      => Status::label( $c ),
			);
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'language', 'total', 'translated', 'approved', 'shown', 'state' ) );
	}

	/** The queue and the month's meter, as one row in whatever format was asked for. */
	private function renderQueue( string $format ): void {
		if ( ! $this->queue instanceof AiQueue ) {
			\WP_CLI::error( 'The engine is dormant (WPML is active on this site): there is no queue.' );
		}
		$state  = $this->queue->state( true );
		$budget = $this->queue->budget();
		$row    = array(
			'queued'   => (int) $state['queued'],
			'jobs'     => (int) $state['jobs'],
			'done'     => (int) $state['done'],
			'skipped'  => (int) $state['skipped'],
			'stopped'  => (string) $state['stopped'],
			'cause'    => (string) $state['cause'],
			'next_run' => (int) $state['next'] > 0 ? gmdate( 'Y-m-d H:i:s', (int) $state['next'] ) . ' UTC' : '',
			'provider' => is_scalar( $budget['provider'] ?? null ) ? (string) $budget['provider'] : '',
			'used'     => is_numeric( $budget['used'] ?? null ) ? (int) $budget['used'] : 0,
			'cap'      => is_numeric( $budget['cap'] ?? null ) ? (int) $budget['cap'] : 0,
			'unit'     => is_scalar( $budget['unit'] ?? null ) ? (string) $budget['unit'] : '',
		);
		\WP_CLI\Utils\format_items( $format, array( $row ), array_keys( $row ) );
		if ( 'table' === $format ) {
			// For a human only, like the queue line under the language table: a machine reads
			// the same list as `aside` in the queue state (/ai-queue, the MCP queue status).
			foreach ( self::asideLines( (array) ( $state['aside'] ?? array() ) ) as $line ) {
				\WP_CLI::log( $line );
			}
		}
	}

	/**
	 * WHICH STRINGS THE QUEUE SET ASIDE, AND WHY — one line each, newest first (Core\AiQueue:
	 * a string the engine answered and nothing in the answer could be used; the queue went on).
	 *
	 * @param array<int,mixed> $aside AiQueue::state()['aside']
	 * @return string[]
	 */
	public static function asideLines( array $aside ): array {
		$out = array();
		foreach ( array_reverse( $aside ) as $entry ) {
			if ( is_array( $entry ) ) {
				$out[] = sprintf( '  set aside (%s): «%s» — %s [%s]', (string) ( $entry['lang'] ?? '' ), self::excerpt( (string) ( $entry['text'] ?? '' ) ), (string) ( $entry['why'] ?? '' ), (string) ( $entry['hash'] ?? '' ) );
			}
		}
		return $out;
	}

	/** «N queued · M done · stopped: why» — the panel's own sentence, on one line; under it, the strings set aside. */
	private function queueLine(): string {
		if ( ! $this->queue instanceof AiQueue ) {
			return 'Queue: dormant (WPML).';
		}
		$state = $this->queue->state( true );
		return sprintf(
			'Queue: %d queued in %d job%s · %d done · %d skipped%s',
			(int) $state['queued'],
			(int) $state['jobs'],
			1 === (int) $state['jobs'] ? '' : 's',
			(int) $state['done'],
			(int) $state['skipped'],
			'' !== $state['stopped'] ? ' · STOPPED (' . $state['cause'] . '): ' . $state['stopped'] : ''
		) . implode( '', array_map( static fn( string $line ): string => "\n" . $line, self::asideLines( (array) ( $state['aside'] ?? array() ) ) ) );
	}

	/**
	 * WP-CLI's own flag reader, wrapped so this file has one spelling of it.
	 *
	 * @param array<string,mixed> $assoc_args
	 * @param mixed               $default
	 * @return mixed
	 */
	private function flag( array $assoc_args, string $name, $default ) {
		return \WP_CLI\Utils\get_flag_value( $assoc_args, $name, $default );
	}

	/** @param array<string,mixed> $assoc_args */
	private function flagString( array $assoc_args, string $name, string $default = '' ): string {
		$value = $this->flag( $assoc_args, $name, $default );
		return trim( is_scalar( $value ) ? (string) $value : $default );
	}

	/** @param array<string,mixed> $assoc_args */
	private function flagInt( array $assoc_args, string $name, int $default = 0 ): int {
		$value = $this->flag( $assoc_args, $name, $default );
		return is_numeric( $value ) ? (int) $value : $default;
	}
}
