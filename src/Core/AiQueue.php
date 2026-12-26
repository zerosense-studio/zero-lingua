<?php
/**
 * THE UNATTENDED ENGINE: AI work that keeps going after the tab is closed, because a site-wide run does not
 * fit in an HTTP request.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

use ZeroLingua\AI\AiSettings;
use ZeroLingua\AI\AiTranslator;
use ZeroLingua\AI\Usage;
use ZeroLingua\Detect\AiOpinion;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Store\TranslationMemory;

final class AiQueue {

	/** The runner's state row: done/skipped counts, the stop reason, retries. */
	public const STATE_OPTION = Persisted::AI_QUEUE;

	/** One option row per job, under this stem; FIFO by option_id. */
	public const JOB_STEM = Persisted::AI_JOB;

	/** WP-cron continuation while jobs remain. */
	public const EVENT = Persisted::AI_QUEUE_RUN;

	/** The runner's second alarm, set before each step: a process killed inside one arms nothing itself. */
	public const WATCH = Persisted::AI_QUEUE_WATCH;

	/** When it rings: past what a step may take (runFromCron()). The lock keeps it off a step still alive. */
	private const WATCH_DELAY = 15 * MINUTE_IN_SECONDS;

	/** Seconds of model calls per cron run — checked BETWEEN steps; a step that began finishes. */
	public const CRON_BUDGET = 20;

	/** Transient causes are retried this many times, this far apart, before the queue stops. */
	public const RETRIES     = 3;
	public const RETRY_DELAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * §10 · The batch window: our OWN 24-hour clock, the same as Anthropic's expiry, so a batch we can
	 * no longer reach (a deleted key, a 404) never holds its job for ever. Then the work goes back to
	 * the normal path.
	 */
	public const BATCH_WINDOW = 24 * HOUR_IN_SECONDS;

	/** How often the queue's own cron asks whether a batch has landed. */
	public const BATCH_POLL = 5 * MINUTE_IN_SECONDS;

	/** AiClient causes that are worth waiting out rather than a person's attention. */
	private const TRANSIENT_CAUSES = array( 'rate', 'timeout', 'unreachable' );

	/** @var array<int,string> post ID => post_type published in this request, enqueued at shutdown. */
	private array $published = array();

	private bool $shutdown_armed = false;

	/** Set by drain() while it runs: the runner purges step by step (see drain()). */
	private bool $draining = false;

	/** How many finished selector jobs the state row remembers, for `/set/job`. */
	public const FINISHED_KEPT = 20;

	/** How many strings set aside the state row remembers — the last ones, for the panel and the CLI. */
	public const ASIDE_KEPT = 20;

	/**
	 * Whether a post owes work in a language — see the constructor.
	 *
	 * @var (\Closure(int,string):bool)|null
	 */
	private ?\Closure $owes = null;

	/**
	 * DETECT JOBS (docs/LANGUAGE-DETECT-DESIGN.md §2): the engine asked which language
	 * a post or term is written in, when the local layers could not settle it. Handed in
	 * (Core\Plugin, useOpinion()) rather than built, for the reason $refill is.
	 */
	/** @var AiOpinion|(\Closure():AiOpinion)|null */
	private AiOpinion|\Closure|null $opinion = null;

	/** THE TEXTS EDITOR'S AI JOBS: see useTexts(). */
	private ?\ZeroLingua\Translate\TextsAi $texts = null;

	/**
	 * @param \Closure(int):string[] $post_hashes What a post owns — Status::postHashes,
	 *                                            handed in so the hook can ask without
	 *                                            this class dragging the walker along.
	 * @param (\Closure(int,string):bool)|null $owes Whether a post owes work in a language
	 *                                            (Lang\ContentLanguages::owes): false for a
	 *                                            language it does not exist in or is written in.
	 *                                            Null = every language is owed.
	 */
	private ?AiQueueRows $rows = null;
	private ?AiQueueSelector $selector = null;
	private ?AiQueueBatch $batch = null;

	public function __construct(
		private readonly AiTranslator $translator,
		private readonly AiSettings $settings,
		private readonly Registry $registry,
		private readonly TranslationMemory $tm,
		private readonly RoutesCollector $routes,
		private readonly \Closure $post_hashes,
		?\Closure $owes = null
	) {
		$this->owes = $owes;
	}

	// The pieces over the collaborators (L26303), built on first use: the stored rows, the selector jobs, the batch step.
	public function rows(): AiQueueRows { return $this->rows ??= new AiQueueRows( $this->routes ); }
	public function selector(): AiQueueSelector { return $this->selector ??= new AiQueueSelector( $this->rows() ); }
	public function batch(): AiQueueBatch { return $this->batch ??= new AiQueueBatch( $this->rows(), $this->settings, $this->translator ); }

	public function register(): void {
		add_action( 'admin_init', array( $this, 'runFromAdmin' ) );
		add_action( self::EVENT, array( $this, 'runFromCron' ) );
		add_action( self::WATCH, array( $this, 'runFromCron' ) );
		add_action( 'transition_post_status', array( $this, 'onTransition' ), 10, 3 );
		// RUNG 5's OWN ENTRY. The seam announces at `shutdown`, once per request,
		// with the batch — so this is a listener on somebody else's shutdown, not a
		// second hook of ours on the render. See onObserved().
		add_action( 'zero_lingua/observed_untranslated', array( $this, 'onObserved' ), 10, 2 );
		// THE FOURTH LAYER'S ENTRY: the verdicts fire it when the alphabet, the n-grams
		// and the site's profile left a question only the engine can answer. See onOpinionWanted().
		add_action( 'zero_lingua/language_opinion_wanted', array( $this, 'onOpinionWanted' ), 10, 5 );
	}

	/**
	 * Wire the AI's opinion on a written language (Core\Plugin does, once — lazy closure or instance).
	 *
	 * @param AiOpinion|(\Closure():AiOpinion) $opinion
	 */
	public function useOpinion( AiOpinion|\Closure $opinion ): void {
		$this->opinion = $opinion;
	}

	private function opinion(): ?AiOpinion {
		if ( $this->opinion instanceof \Closure ) {
			$this->opinion = ( $this->opinion )();
		}
		return $this->opinion;
	}

	/** Wire the theme & plugin texts' AI (Core\Plugin does, once). */
	public function useTexts( \ZeroLingua\Translate\TextsAi $texts ): void {
		$this->texts = $texts;
	}

	/**
	 * Queue the AI drafts of a theme's or plugin's texts (the texts editor) — the part Translate\TextsAi::job()
	 * built. Returns the row name, or '' when there was nothing.
	 *
	 * @param array<string,mixed>|null $texts
	 */
	public function enqueueTexts( ?array $texts ): string {
		if ( null === $texts || array() === (array) ( $texts['items'] ?? array() ) ) {
			return '';
		}
		$domain = isset( $texts['domain'] ) && is_scalar( $texts['domain'] ) ? (string) $texts['domain'] : '';
		$lang   = isset( $texts['lang'] ) && is_scalar( $texts['lang'] ) ? (string) $texts['lang'] : '';
		$name   = self::JOB_STEM . 'texts_' . substr( md5( $domain . '|' . $lang ), 0, 12 );
		delete_option( $name );
		// `lang` and `hashes` present and empty, as a detect job's: every reader of a row reads it.
		$added = $this->rows()->addJob( $name, array( 'lang' => '', 'hashes' => array(), 'texts' => $texts ) );
		$state = $this->rows()->row();
		if ( '' !== $state['stopped'] && 'budget' !== $state['cause'] ) {
			$this->rows()->saveState( array_merge( $state, array( 'stopped' => '', 'cause' => '', 'retries' => 0 ) ) );
		}
		$this->rows()->scheduleContinuation( 0, $added );
		return $name;
	}

	/** The texts job of $domain in $lang still queued, as items left; null when none. */
	public function textsLeft( string $domain, string $lang ): ?int {
		$row = get_option( self::JOB_STEM . 'texts_' . substr( md5( $domain . '|' . $lang ), 0, 12 ) );
		return is_array( $row ) && isset( $row['texts'] ) ? count( (array) ( $row['texts']['items'] ?? array() ) ) : null;
	}

	/* ------------------------------------------------------------ entries -- */

	/**
	 * Put one job on the queue and arm the continuation. Returns the job's row
	 * name (the checks read it back), or '' when there was nothing to enqueue.
	 *
	 * @param string[]    $hashes
	 * @param string      $max_review The review ceiling the caller may write ('approved' | 'draft').
	 * @param string|null $post_type  Scope for the per-type auto-approve toggle.
	 * @param int         $post_id    The post whose routes are rebuilt when the job wrote something; 0 = none.
	 * @param bool        $unattended Work nobody asked for — a publish, an observed render, a visitor's
	 *                                text: it leaves a stop about the account (`credit`) standing.
	 */
	public function enqueue( array $hashes, string $lang, string $max_review = 'approved', ?string $post_type = null, int $post_id = 0, bool $unattended = false ): string {
		$hashes = array_values( array_unique( array_filter( array_map( 'strval', $hashes ) ) ) );
		if ( array() === $hashes || '' === $lang ) {
			return '';
		}
		// A job FOR A POST in a language that post does not owe is no job: the post
		// does not exist there, or its text already is that language. Asked here, at the
		// one door every entry that names a post goes through — «translate on publish», the
		// panel's run, WP-CLI — rather than at each of them.
		if ( $post_id > 0 && null !== $this->owes && ! ( $this->owes )( $post_id, $lang ) ) {
			return '';
		}
		$name  = self::JOB_STEM . sprintf( '%.0f', microtime( true ) * 1000 ) . '_' . bin2hex( random_bytes( 4 ) );
		$added = $this->rows()->addJob(
			$name,
			array( 'lang' => $lang, 'hashes' => $hashes, 'max' => $max_review, 'type' => $post_type, 'post' => $post_id )
		);
		// A PERSON'S new work clears a stop that was about the previous work — the «then try
		// again» its phrase asks for, as «resume» does — except the budget, which is about the
		// month. Work nobody asked for (a publish, a visit, a visitor's review) lifts no stop:
		// otherwise every publish would wipe a refused key or no credit off the panel and send
		// one more request out to be refused.
		$state = $this->rows()->row();
		if ( '' !== $state['stopped'] && 'budget' !== $state['cause'] && ! $unattended ) {
			$this->rows()->saveState( array_merge( $state, array( 'stopped' => '', 'cause' => '', 'retries' => 0 ) ) );
		}
		$this->rows()->scheduleContinuation( 0, $added );
		return $name;
	}

	/**
	 * A post reached «publish» — REMEMBER it, translate nothing. The rows this save produced do not exist yet (see
	 * the header), and a model call inside wp_insert_post would be a model call inside every editor save.
	 *
	 * @param mixed $post
	 */
	public function onTransition( string $new_status, string $old_status, $post ): void {
		unset( $old_status );
		if ( 'publish' !== $new_status || ! $post instanceof \WP_Post || null === $this->settings->publishCeilingFor( (string) $post->post_type ) ) {
			return;
		}
		$this->published[ (int) $post->ID ] = (string) $post->post_type;
		if ( ! $this->shutdown_armed ) {
			$this->shutdown_armed = true;
			if ( ! function_exists( 'has_action' ) || false === has_action( 'shutdown', array( $this, 'enqueuePublished' ) ) ) {
				add_action( 'shutdown', array( $this, 'enqueuePublished' ), 20 );
			}
		}
	}

	/**
	 * At shutdown, after every collector has written: each remembered post's untranslated hashes, one
	 * job per enabled target language, under its configured review ceiling (`approved` or `draft`).
	 * Past 10 published posts in one request, coalesces into one `@posts` selector job per language.
	 */
	public function enqueuePublished(): void {
		$this->shutdown_armed = false;
		$posts                = $this->published;
		$this->published      = array();
		if ( array() === $posts ) {
			return;
		}
		if ( count( $posts ) > 10 ) {
			$eligible = array();
			foreach ( $posts as $post_id => $remembered_type ) {
				$post_id = (int) $post_id;
				$raw_t   = get_post_type( $post_id );
				$type    = is_string( $raw_t ) && '' !== $raw_t ? $raw_t : (string) $remembered_type;
				if ( $post_id > 0 && null !== $this->settings->publishCeilingFor( $type ) ) {
					$eligible[ $post_id ] = $type;
				}
			}
			if ( array() === $eligible ) {
				return;
			}
			$ids   = array_keys( $eligible );
			$added = false;
			foreach ( $this->targetLanguages() as $lang ) {
				$name  = self::JOB_STEM . sprintf( '%.0f', microtime( true ) * 1000 ) . '_' . bin2hex( random_bytes( 4 ) );
				$added = $this->rows()->addJob(
					$name,
					array(
						'lang'      => $lang,
						'hashes'    => array(),
						'max'       => TranslationMemory::REVIEW_APPROVED,
						'type'      => null,
						'post'      => 0,
						'post_made' => 0,
						'user'      => 0,
						'selector'  => array(
							'type'  => '@posts',
							'ids'   => $ids,
							'types' => $eligible,
						),
						'exhausted' => false,
					)
				) || $added;
			}
			$this->rows()->scheduleContinuation( 0, $added );
			return;
		}
		$live = null;
		foreach ( $posts as $post_id => $remembered_type ) {
			$post_id = (int) $post_id;
			$raw_t   = get_post_type( $post_id );
			$type    = is_string( $raw_t ) && '' !== $raw_t ? $raw_t : (string) $remembered_type;
			$ceiling = $this->settings->publishCeilingFor( $type );
			if ( null === $ceiling ) {
				continue;
			}
			$hashes = (array) ( $this->post_hashes )( $post_id );
			if ( array() === $hashes ) {
				continue;
			}
			$type_or = '' !== $type ? $type : null;
			$have    = $this->tm->rows()->translationsForHashes( $hashes );
			foreach ( $this->targetLanguages() as $lang ) {
				$missing = array_values( array_filter( $hashes, static fn( string $h ): bool => ! TranslationMemory::isTranslatedText( $have[ $h ][ $lang ] ?? null ) ) );
				if ( array() !== $missing ) {
					$live  ??= $this->rows()->jobRows();
					$missing = array_values( array_diff( $missing, self::heldFor( $live, $post_id, $lang, $type_or, $ceiling ) ) );
				}
				$this->enqueue( $missing, $lang, $ceiling, $type_or, $post_id, true );
			}
		}
	}

	/**
	 * The hashes the live «translate on publish» jobs of one post, language, ceiling and type hold.
	 *
	 * @param array<string,mixed> $rows jobRows()
	 * @return string[]
	 */
	private static function heldFor( array $rows, int $post_id, string $lang, ?string $type, string $ceiling = TranslationMemory::REVIEW_APPROVED ): array {
		$held = array();
		foreach ( $rows as $job ) {
			if ( ! is_array( $job ) || isset( $job['selector'] ) || isset( $job['detect'] ) || isset( $job['texts'] ) ) {
				continue;
			}
			if ( (int) ( $job['post'] ?? 0 ) !== $post_id || (string) ( $job['lang'] ?? '' ) !== $lang
				|| $ceiling !== (string) ( $job['max'] ?? '' ) || ( $job['type'] ?? null ) !== $type ) {
				continue;
			}
			$held = array_merge( $held, array_map( 'strval', (array) ( $job['hashes'] ?? array() ) ) );
		}
		return $held;
	}

	/**
	 * Resolve the next post with untranslated strings from a coalesced `@posts` bulk-publish job.
	 *
	 * @param array<string,mixed> $job
	 * @return array<string,mixed>|null
	 */
	private function refillPublishedPosts( string $name, array $job ): ?array {
		$prev_id = isset( $job['post'] ) && is_numeric( $job['post'] ) ? (int) $job['post'] : 0;
		if ( $prev_id > 0 ) {
			$prev = get_post( $prev_id );
			if ( $prev instanceof \WP_Post ) {
				$this->routes->onSave( $prev->ID, $prev );
			}
			$job['post']      = 0;
			$job['post_made'] = 0;
		}
		$lang     = isset( $job['lang'] ) && is_scalar( $job['lang'] ) ? (string) $job['lang'] : '';
		$selector = is_array( $job['selector'] ?? null ) ? $job['selector'] : array();
		$ids      = array_values( array_map( static fn( mixed $v ): int => is_numeric( $v ) ? (int) $v : 0, (array) ( $selector['ids'] ?? array() ) ) );
		$types    = is_array( $selector['types'] ?? null ) ? $selector['types'] : array();
		while ( array() !== $ids ) {
			$post_id = (int) array_shift( $ids );
			if ( $post_id <= 0 || ( null !== $this->owes && ! ( $this->owes )( $post_id, $lang ) ) ) {
				continue;
			}
			$raw_t   = get_post_type( $post_id );
			$type    = is_string( $raw_t ) && '' !== $raw_t ? $raw_t : (string) ( $types[ $post_id ] ?? '' );
			$ceiling = $this->settings->publishCeilingFor( $type );
			if ( null === $ceiling ) {
				continue;
			}
			$hashes = array_values( array_unique( array_filter( array_map( 'strval', (array) ( $this->post_hashes )( $post_id ) ) ) ) );
			if ( array() === $hashes ) {
				continue;
			}
			$have    = $this->tm->rows()->translationsForHashes( $hashes );
			$missing = array_values( array_filter( $hashes, static fn( string $h ): bool => ! TranslationMemory::isTranslatedText( $have[ $h ][ $lang ] ?? null ) ) );
			if ( array() === $missing ) {
				continue;
			}
			$job['hashes']    = $missing;
			$job['max']       = $ceiling;
			$job['type']      = '' !== $type ? $type : null;
			$job['post']      = $post_id;
			$job['post_made'] = 0;
			$selector['ids']  = $ids;
			$job['selector']  = $selector;
			$job['exhausted'] = array() === $ids;
			unset( $job['batch'] );
			$job['batched'] = false;
			$this->rows()->putJob( $name, $job );
			return $job;
		}
		delete_option( $name );
		return null;
	}

	/**
	 * What a source render observed (rung 5), into the queue: one job per target language, never a model call near
	 * a page.
	 *
	 * @param string[] $hashes  Source hashes the render turned into rows.
	 * @param string   $context `post:<id>` or `url:<path>`: read for nothing here.
	 */
	public function onObserved( array $hashes, string $context = '' ): void {
		unset( $context );
		$hashes = array_values( array_unique( array_filter( array_map( 'strval', $hashes ) ) ) );
		if ( array() === $hashes ) {
			return;
		}
		if ( ! $this->settings->queueObserved() ) {
			return;
		}
		if ( '' !== Usage::refusal( $this->settings ) ) {
			return;
		}
		$have = $this->tm->rows()->translationsForHashes( $hashes );
		foreach ( $this->targetLanguages() as $lang ) {
			$missing = array_values( array_filter( $hashes, static fn( string $h ): bool => ! TranslationMemory::isTranslatedText( $have[ $h ][ $lang ] ?? null ) ) );
			$this->enqueue( $missing, $lang, TranslationMemory::REVIEW_APPROVED, null, 0, true );
		}
	}

	/**
	 * A question for the engine («which of these languages is this written in?»), into the queue. One row per
	 * object (`zl_ai_job_detect_p_42`): the same fingerprint waiting is a no-op, a new one supersedes the old row.
	 *
	 * @param string       $kind        `p` post, `t` term (Store\PostAbsent), carried back as it came
	 * @param list<string> $sample     the cleaned sample (Detect\Sample)
	 * @param list<string> $candidates  the site codes the answer must be one of
	 * @param string       $fingerprint the content the question is about; carried back with the answer
	 */
	public function onOpinionWanted( string $kind, int $id, array $sample, array $candidates, string $fingerprint ): void {
		if ( null === $this->opinion || $id <= 0 || '' === $fingerprint || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,19}$/', $kind ) ) {
			return;
		}
		$opinion = $this->opinion();
		if ( null === $opinion ) {
			return;
		}
		$text  = AiOpinion::cut( $sample );
		$codes = AiOpinion::candidates( $candidates );
		if ( '' === $text || count( $codes ) < 2 || '' !== $opinion->refusal() ) {
			return;
		}
		$name = self::detectJob( $kind, $id );
		$have = get_option( $name );
		if ( is_array( $have ) && ( $have['detect']['fingerprint'] ?? null ) === $fingerprint ) {
			return;
		}
		if ( false !== $have ) {
			delete_option( $name );
		}
		$added = $this->rows()->addJob(
			$name,
			array(
				// `lang` and `hashes` are present and empty so every reader of a job row —
				// state()'s count, a rekey's walk — reads this one as it reads the rest.
				'lang'   => '',
				'hashes' => array(),
				'detect' => array(
					'kind'        => $kind,
					'id'          => $id,
					'sample'      => $text,
					'candidates'  => $codes,
					'fingerprint' => $fingerprint,
				),
			)
		);
		$this->rows()->scheduleContinuation( 0, $added );
	}

	/**
	 * The row a detect job for one object lives in. `$kind` is the verdicts' code —
	 * `Store\PostAbsent::POST` (`p`) or `::TERM` (`t`); the shape is kept open (a short slug)
	 * so a third kind needs no change here, and onOpinionWanted() refuses anything else.
	 */
	public static function detectJob( string $kind, int $id ): string {
		return self::JOB_STEM . 'detect_' . $kind . '_' . $id;
	}

	/** @return string[] every enabled non-default language code */
	private function targetLanguages(): array {
		$out = array();
		foreach ( $this->registry->enabled() as $entry ) {
			$code = isset( $entry['code'] ) && is_scalar( $entry['code'] ) ? (string) $entry['code'] : '';
			if ( empty( $entry['default'] ) && '' !== $code ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/* -------------------------------------------------------------- state -- */

	/**
	 * What the panel paints: «N queued · M done · stopped: why».
	 *
	 * @param bool                     $every true from WP-CLI: the strings set aside whatever the user
	 * @param array<string,mixed>|null $jobs
	 * @return array{queued:int,jobs:int,done:int,skipped:int,refused:int,stopped:string,cause:string,retries:int,step:float,next:int,batch:string,aside?:list<array{hash:string,lang:string,text:string,why:string,cause:string,detail:string,at:int}>}
	 */
	public function state( bool $every = false, ?array $jobs = null ): array {
		$row    = $this->rows()->row();
		$queued = 0;
		// EVERY JOB ROW IN ONE READ, not jobs() and then a get_option() per row: state() can run
		// several times on one manager's page, and a statement per queued job each time adds up.
		// The same rows, in the same order, counted the same way. The runner reads row()
		// instead: this read is the panel's and REST's.
		$jobs ??= $this->rows()->jobRows();
		foreach ( $jobs as $job ) {
			$queued += is_array( $job ) ? count( (array) ( $job['hashes'] ?? array() ) ) + count( (array) ( $job['texts']['items'] ?? array() ) ) : 0;
		}
		$next  = wp_next_scheduled( self::EVENT ) ?: wp_next_scheduled( self::WATCH );
		$aside = $every || current_user_can( 'manage_options' ) ? $this->aside() : array();
		return array(
			'queued'  => $queued,
			'jobs'    => count( $jobs ),
			'done'    => $row['done'],
			'skipped' => $row['skipped'],
			'refused' => $row['refused'],
			'stopped' => $this->stopSaid( $row['stopped'], $row['cause'] ),
			'cause'   => $row['cause'],
			'retries' => $row['retries'],
			'step'    => $row['step'],
			'next'    => is_int( $next ) ? $next : 0,
			'batch'   => self::batchSaid( $row['batch'] ),
		) + ( array() === $aside ? array() : array( 'aside' => QueueSaid::aside( $aside ) ) );
	}

	/**
	 * The stop, said in the language of whoever reads it: the stored sentence is in the language of the request
	 * that stopped the queue (cron speaks the site's).
	 */
	private function stopSaid( string $stored, string $cause ): string {
		if ( '' === $stored ) {
			return '';
		}
		if ( 'budget' === $cause && ! current_user_can( 'manage_options' ) ) {
			return __( 'budget reached', 'zero-lingua' );
		}
		$said = match ( $cause ) {
			'license' => __( 'AI translation is a Zerø Lingua Pro feature — activate your license to unlock it.', 'zero-lingua' ),
			'budget'  => Usage::refusal( $this->settings ),
			'lang'    => __( 'That language is not one of this site\'s other languages.', 'zero-lingua' ),
			default   => QueueSaid::engine( $cause ),
		};
		return '' !== $said ? $said : $stored;
	}

	/**
	 * WHAT THE BATCH PATH IS DOING, kept as a word (BATCH_*) and said here for the reader, for
	 * the reason stopSaid() gives: the sentence was stored in the language of the request that
	 * submitted, landed or expired the batch. A stored note that is a sentence and not a word
	 * reads as it was stored.
	 */
	private static function batchSaid( string $stored ): string {
		if ( str_starts_with( $stored, AiQueueBatch::BATCH_FAILED ) && ctype_digit( substr( $stored, strlen( AiQueueBatch::BATCH_FAILED ) ) ) ) {
			$failed = (int) substr( $stored, strlen( AiQueueBatch::BATCH_FAILED ) );
			return sprintf(
				/* translators: %s: how many requests of the batch came back with an error. */
				_n(
					'The batch landed; %s of its requests came back with an error and those strings went back to the normal queue.',
					'The batch landed; %s of its requests came back with an error and those strings went back to the normal queue.',
					$failed,
					'zero-lingua'
				),
				number_format_i18n( $failed )
			);
		}
		return match ( $stored ) {
			AiQueueBatch::BATCH_TIGHT   => __( 'What is left of this month’s AI budget cannot cover a batch at its worst case, so this work goes on one call at a time, each one checked against the cap.', 'zero-lingua' ),
			AiQueueBatch::BATCH_PARTIAL => __( 'Part of this work is with the engine as a batch — as much as this month’s AI budget can cover at its worst case. The rest follows one call at a time once it lands, each call checked against the cap.', 'zero-lingua' ),
			AiQueueBatch::BATCH_OUT     => __( 'A batch of this work is with the engine — it lands within hours, at half the price. Nothing more is spent on it while it is out.', 'zero-lingua' ),
			AiQueueBatch::BATCH_EXPIRED => __( 'The batch did not come back within 24 hours, so the engine expired it and billed nothing for it. Its work went back to the normal queue and is being translated one call at a time.', 'zero-lingua' ),
			default             => $stored,
		};
	}

	/**
	 * The strings set aside, as the state row keeps them (see setAside()).
	 *
	 * @return list<array{hash:string,lang:string,text:string,why:string,cause:string,detail:string,at:int}>
	 */
	private function aside(): array {
		$row = get_option( self::STATE_OPTION );
		return is_array( $row ) && is_array( $row['aside'] ?? null ) ? array_values( $row['aside'] ) : array();
	}

	/**
	 * THE BRAKE: two strings set aside in a row, with no answer between them, are not about the strings — the
	 * engine answers nothing usable, and cutting the queue down one string at a time would pay for every one.
	 *
	 * @param array<string,mixed>                $job
	 * @param array<string,array<string,string>> $set_aside
	 * @param array<string,mixed>                $state
	 */
	private function brakeOrSave( array &$job, array $set_aside, array $state, bool $counts ): bool {
		$brake = false;
		if ( $counts ) {
			$prev  = isset( $job['lone'] ) && is_numeric( $job['lone'] ) ? (int) $job['lone'] : 0;
			$lone  = array() === $set_aside ? 0 : $prev + 1;
			$brake = $lone >= 2;
			unset( $job['lone'] );
			if ( $lone > 0 && ! $brake ) {
				$job['lone'] = $lone;
			}
		}
		if ( $brake ) {
			$last = (array) end( $set_aside );
			$this->refuse( $state, (string) ( $last['why'] ?? '' ), (string) ( $last['cause'] ?? '' ), false );
		} else {
			$this->rows()->saveState( $state );
		}
		return $brake;
	}

	/**
	 * WHICH STRING, AND WHY: what a step set aside
	 * (AiTranslator's `set_aside`) joins the list the state row keeps, where state() — the
	 * panel's queue line, `wp zero-lingua status`, /ai-queue, the MCP queue status — reads it.
	 * The last ASIDE_KEPT, oldest first; the text cut to one line, the engine's words to 200
	 * characters. Returned for the caller's saveState() to write with the rest of the row.
	 *
	 * @param array<string,mixed>                                 $state row(), this step's
	 * @param array<string,array{text:string,why:string,cause:string,detail:string}> $set_aside hash => what and why
	 * @return array<string,mixed> $state with `aside`
	 */
	private function setAside( array $state, array $set_aside, string $lang ): array {
		$list = $this->aside();
		foreach ( $set_aside as $hash => $entry ) {
			$text   = trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/<[^>]*>/', ' ', (string) ( $entry['text'] ?? '' ) ) ) );
			$list[] = array(
				'hash'   => (string) $hash,
				'lang'   => $lang,
				'text'   => mb_strlen( $text ) > 80 ? mb_substr( $text, 0, 79 ) . '…' : $text,
				'why'    => (string) ( $entry['why'] ?? '' ),
				'cause'  => (string) ( $entry['cause'] ?? '' ),
				'detail' => mb_substr( (string) ( $entry['detail'] ?? '' ), 0, 200 ),
				'at'     => time(),
			);
		}
		$state['aside'] = array_slice( $list, -self::ASIDE_KEPT );
		return $state;
	}

	/**
	 * The month's meter against the cap, for the surfaces that paint the queue —
	 * a stop is usually the meter's doing, so the two travel together.
	 *
	 * @return array<string,mixed> see Usage::state()
	 */
	public function budget(): array {
		return Usage::visible( $this->settings );
	}

	/**
	 * A stop the meter made, the meter lifts: a budget stop ends when the month turns or the cap is
	 * raised, without anyone pressing «resume». Asked before every run (one option read) and by wake().
	 */
	private function liftBudgetStop(): void {
		$state = $this->rows()->row();
		if ( '' === $state['stopped'] || 'budget' !== $state['cause'] || '' !== Usage::refusal( $this->settings ) ) {
			return;
		}
		$this->rows()->saveState( array_merge( $state, array( 'stopped' => '', 'cause' => '', 'retries' => 0 ) ) );
	}

	/** The budget changed (Settings → engine): lift a stop it no longer justifies and re-arm. */
	public function wake(): void {
		$this->liftBudgetStop();
		if ( '' === $this->rows()->row()['stopped'] && $this->rows()->pending() ) {
			// The event a budget stop left is next month's; a continuation already
			// armed would make scheduleContinuation() keep it, so it goes first.
			wp_clear_scheduled_hook( self::EVENT );
			$this->rows()->scheduleContinuation();
		}
	}

	/** Forget the stop reason and re-arm — the person read the reason and dealt with it. */
	public function resume(): void {
		$state = $this->rows()->row();
		$this->rows()->saveState( array_merge( $state, array( 'stopped' => '', 'cause' => '', 'retries' => 0 ) ) );
		$this->rows()->scheduleContinuation();
	}

	/** Drop every job and the counters. Nothing written by finished steps is touched. */
	public function clear(): void {
		foreach ( $this->rows()->jobs() as $name ) {
			delete_option( $name );
		}
		$this->rows()->markActive( false );
		delete_option( self::STATE_OPTION );
		wp_clear_scheduled_hook( self::EVENT );
		wp_clear_scheduled_hook( self::WATCH );
	}

	/* ------------------------------------------------------------ runners -- */

	/**
	 * The queue is cron's (decisions 4 + 10): an admin page takes a step only when cron is silent (CronFallback),
	 * and re-arms a lost continuation, never for a stopped queue or a held lock.
	 */
	public function runFromAdmin(): void {
		$do = CronFallback::admin( self::EVENT );
		if ( '' === $do ) {
			return;
		}
		$row = $this->rows()->row();
		if ( CronFallback::ARM === $do && '' === $row['stopped'] && $this->rows()->pending() && Lock::isFree( 'zl_ai_queue_' ) ) {
			$this->rows()->scheduleContinuation( 0, true );
		} elseif ( CronFallback::RUN === $do && $row['step'] <= CronFallback::BUDGET ) {
			$this->runBatch( CronFallback::BUDGET );
		} elseif ( CronFallback::RUN === $do && in_array( $row['batch'], array( AiQueueBatch::BATCH_OUT, AiQueueBatch::BATCH_PARTIAL ), true ) ) {
			$this->runBatch( 0.0 );
		}
	}

	public function runFromCron(): void {
		// A step is one model call, and a slow local model takes minutes for one.
		// A host's default 30 s limit would kill the run inside
		// the call, retry it next minute, and kill it again for ever; the cron
		// process is nobody's request, so it may take the time the call takes.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		$this->runBatch( self::CRON_BUDGET );
	}

	/**
	 * Take steps off the head job until the budget is spent, the queue is empty,
	 * or a step refuses. Returns the number of hashes handed to the translator, plus
	 * one per question put to the engine (a detect job).
	 */
	public function runBatch( float $budget_seconds ): int {
		$this->liftBudgetStop();
		// The stop first: it is the row, primed on wp-admin, and a stopped queue then asks
		// the database nothing on a manager's page. pending() has no side effect; the lock
		// stays last.
		$row = $this->rows()->row();
		if ( '' !== $row['stopped'] ) {
			return 0;
		}
		// …and the retry's wait, from the same row: otherwise the admin runner and an event armed for
		// now would spend a rate limit's retries in seconds and stop the queue. A run made early puts
		// the event back at the wait's end.
		if ( time() < $row['retry_at'] ) {
			$this->rows()->scheduleContinuation( $row['retry_at'] - time() );
			return 0;
		}
		if ( ! $this->rows()->pending() ) {
			return 0;
		}
		if ( ! Lock::take( 'zl_ai_queue_' ) ) {
			// This run may be the second alarm itself, spent on a step still alive: set it again, for if that one dies.
			if ( ! wp_next_scheduled( self::WATCH ) ) {
				wp_schedule_single_event( time() + self::WATCH_DELAY, self::WATCH );
			}
			return 0;
		}
		$done  = 0;
		$start = microtime( true );
		// THE LAST STEP'S PROCESS DIED IN IT (a host's limit, a fatal), read again under the lock. It is
		// tried once more; dead twice, it counts as a step past the engine's timeout with its retries spent
		// (outlasted()): cut in two, down to the text it dies on. Each try may be billed.
		$died = null;
		wp_cache_delete( self::STATE_OPTION, 'options' );
		$row = $this->rows()->row();
		if ( '' !== $row['inside'] ) {
			// Of that job only: another may head the queue by now.
			$twice = $row['died'] === $row['inside'] && $row['inside'] === ( $this->rows()->jobs()[0] ?? '' );
			$died  = $twice ? array( 'error' => \ZeroLingua\AI\AiClient::saidFor( 'timeout' ), 'cause' => 'timeout' ) : null;
			$this->rows()->saveState( array( 'inside' => '', 'died' => $twice ? '' : $row['inside'] ) + ( $twice ? array( 'retries' => self::RETRIES ) : array() ) + $row );
		}
		try {
			do {
				if ( $this->draining ) {
					// What the last step wrote, purged before the next one begins (see drain()).
					\ZeroLingua\Frontend\CachePurge::flushNow( $this->tm );
				}
				$name = $this->rows()->jobs()[0] ?? null;
				if ( null === $name ) {
					// Empty: the runner is done and stays quiet. The counters stay
					// readable until the next enqueue or a clear.
					wp_clear_scheduled_hook( self::EVENT );
					return $done;
				}
				$job = get_option( $name );
				if ( is_array( $job ) && isset( $job['detect'] ) ) {
					// A QUESTION, NOT A TRANSLATION — one call, the same budgets, retries
					// and stops. Before the empty-hashes sweep below, which would delete it.
					$opinion = $this->opinion();
					if ( null === $opinion ) {
						return $done; // nothing here can ask: leave the row for a runner that can
					}
					// Counted like a step's hashes, so drain() reads a run that only asked
					// questions as a run that did something.
					++$done;
					$asked = $this->detectStep( $name, $opinion, (array) $job['detect'], $died );
					$died  = null;
					if ( ! $asked ) {
						return $done;
					}
					continue;
				}
				if ( is_array( $job ) && isset( $job['texts'] ) ) {
					// A THEME'S OR PLUGIN'S TEXTS — their own step, the same budgets,
					// retries and stops. Before the empty-hashes sweep, as a detect job.
					if ( null === $this->texts ) {
						return $done;
					}
					// One step's worth, or the next piece of a cut (`cut`, as a translation job's below).
					$cut        = array_values( array_map( 'intval', (array) ( $job['cut'] ?? array() ) ) );
					$t0         = microtime( true );
					$raw_texts  = is_array( $job['texts'] ) ? $job['texts'] : array();
					$norm_items = array();
					foreach ( array_values( is_array( $raw_texts['items'] ?? null ) ? $raw_texts['items'] : array() ) as $it ) {
						if ( is_array( $it ) ) {
							$norm_items[] = array(
								isset( $it[0] ) && is_scalar( $it[0] ) ? (string) $it[0] : '',
								isset( $it[1] ) && is_scalar( $it[1] ) ? (string) $it[1] : '',
								isset( $it[2] ) && is_scalar( $it[2] ) ? (string) $it[2] : null,
							);
						}
					}
					$texts_job = array(
						'domain'   => isset( $raw_texts['domain'] ) && is_scalar( $raw_texts['domain'] ) ? (string) $raw_texts['domain'] : '',
						'lang'     => isset( $raw_texts['lang'] ) && is_scalar( $raw_texts['lang'] ) ? (string) $raw_texts['lang'] : '',
						'nplurals' => isset( $raw_texts['nplurals'] ) && is_numeric( $raw_texts['nplurals'] ) ? (int) $raw_texts['nplurals'] : 2,
						'items'    => $norm_items,
					);
					$step          = null !== $died ? $died + array( 'texts' => $texts_job, 'asked' => 0, 'written' => 0, 'skipped' => 0 ) : $this->inside( $name, fn(): array => $this->texts->step( $texts_job, $cut[0] ?? \ZeroLingua\Translate\TextsAi::BATCH ) );
					$died          = null;
					$state         = $this->rows()->row();
					$state['step'] = microtime( true ) - $t0;
					$done         += max( 1, $step['asked'] );
					// A texts step longer than the engine's timeout, its retries spent (outlasted()): the
					// items it took go back cut in two, as below, or the one it took is set aside.
					if ( '' !== $step['error'] && $this->outlasted( $state, $step['cause'] ) ) {
						$items = array_values( (array) ( $job['texts']['items'] ?? array() ) );
						$took  = min( max( 1, $cut[0] ?? \ZeroLingua\Translate\TextsAi::BATCH ), count( $items ) );
						$step  = array( 'texts' => (array) $job['texts'], 'asked' => $step['asked'], 'written' => 0, 'skipped' => 0, 'error' => '', 'cause' => '' );
						if ( $took > 1 ) {
							$step['cut'] = $took;
						} elseif ( 1 === $took ) {
							$msgid                  = (string) ( $items[0][1] ?? '' );
							$step['texts']['items'] = array_slice( $items, 1 );
							$step['skipped']        = 1;
							$step['set_aside']      = array( ( new \ZeroLingua\Translate\Hasher() )->hash( $msgid ) => $this->timedOut( $msgid, '' ) );
						}
					}
					if ( '' !== $step['error'] ) {
						$this->refuse( $state, $step['error'], $step['cause'] );
						return $done;
					}
					$state['done']    += $step['written'];
					$state['skipped'] += $step['skipped'];
					$state['retries']  = 0;
					// One text is not the queue either: a texts step whose answer could not be used goes
					// back cut in two (`cut`), down to the text that cannot be answered, set aside with
					// why; two set aside in a row are the brake. A cut leaves the brake's count as it was.
					$set_aside = (array) ( $step['set_aside'] ?? array() );
					if ( array() !== $set_aside ) {
						$state = $this->setAside( $state, $set_aside, (string) ( $job['texts']['lang'] ?? '' ) );
					}
					$recut = (int) ( $step['cut'] ?? 0 );
					if ( $recut > 0 ) {
						$job['cut'] = array_merge( array( (int) ceil( $recut / 2 ), intdiv( $recut, 2 ) ), array_slice( $cut, 1 ) );
					} elseif ( array() !== $cut ) {
						$job['cut'] = array_slice( $cut, 1 );
					}
					$job['texts'] = $step['texts'];
					if ( array() === ( $job['cut'] ?? array() ) || array() === (array) ( $job['texts']['items'] ?? array() ) ) {
						unset( $job['cut'] );
					}
					$brake = $this->brakeOrSave( $job, $set_aside, $state, 0 === $recut );
					if ( array() === (array) ( $step['texts']['items'] ?? array() ) ) {
						delete_option( $name );
					} else {
						$this->rows()->putJob( $name, $job );
					}
					if ( $brake ) {
						return $done;
					}
					continue;
				}
				if ( is_array( $job ) && isset( $job['selector'] ) && array() === (array) ( $job['hashes'] ?? array() ) ) {
					$is_posts = '@posts' === ( $job['selector']['type'] ?? '' );
					$job      = $is_posts ? $this->refillPublishedPosts( $name, $job ) : $this->selector()->refillSelector( $name, $job );
					if ( null === $job ) {
						if ( ! $is_posts && ! $this->selector()->wired() ) {
							return $done; // nothing here can resolve a set: do not spin on it
						}
						continue;
					}
				}
				if ( ! is_array( $job ) || array() === (array) ( $job['hashes'] ?? array() ) ) {
					delete_option( $name );
					continue;
				}

				// §10 · The second execution path, for the same job: 'waiting' = a batch is out, spend
				// nothing now; 'landed'/'freed' = the row changed, re-read it; '' = the normal step runs.
				$verdict = $this->batch()->batchStep( $name, $job );
				if ( 'waiting' === $verdict ) {
					$this->rows()->scheduleContinuation( self::BATCH_POLL );
					return $done;
				}
				if ( '' !== $verdict ) {
					continue;
				}

				// ONE REQUEST'S WORTH — or, while the queue is cutting a step whose answer could not
				// be used, the next piece of it (`cut`, below).
				$cut    = array_values( array_map( 'intval', (array) ( $job['cut'] ?? array() ) ) );
				$take   = array_splice( $job['hashes'], 0, $cut[0] ?? $this->translator->batchSize() );
				$t0     = microtime( true );
				$result = $died ?? $this->inside( $name, fn(): array => empty( $job['selector']['force'] ) ? $this->translator->translateHashes( $take, (string) $job['lang'], (string) ( $job['max'] ?? 'approved' ), $job['type'] ?? null, true ) : $this->translator->retranslateHashes( $take, (string) $job['lang'], (string) ( $job['max'] ?? 'approved' ), $job['type'] ?? null, true, true ) );
				$died   = null;
				$state  = $this->rows()->row();
				$done  += count( $take );
				// Recorded on every step, refused ones included: a refusal is the
				// meter answering before the call, which is exactly the step an
				// admin page may afford, and the next successful one overwrites it.
				$state['step'] = microtime( true ) - $t0;

				// A STEP LONGER THAN THE ENGINE'S TIMEOUT, its retries spent (outlasted()): cut as an
				// answer that could not be used is, below — or, alone, the string is set aside.
				if ( '' !== (string) ( $result['error'] ?? '' ) && $this->outlasted( $state, (string) ( $result['cause'] ?? '' ) ) ) {
					$result = count( $take ) > 1 ? array( 'cut' => count( $take ) ) : array(
						'skipped'   => 1,
						'set_aside' => array( (string) $take[0] => $this->timedOut( (string) ( $this->tm->rows()->sourcesForHashes( $take )[ $take[0] ] ?? '' ), (string) ( $result['error_detail'] ?? '' ) ) ),
					);
				}

				if ( isset( $result['cut'] ) ) {
					// One string is not the queue: an answer with nothing usable sends the step back cut
					// in two, one request per piece (the budget still checked between calls), until the
					// string that cannot be answered is alone and set aside. The answer is billed.
					$job['hashes']    = array_merge( $take, $job['hashes'] );
					$job['cut']       = array_merge( array_values( array_filter( array( (int) ceil( count( $take ) / 2 ), intdiv( count( $take ), 2 ) ) ) ), array_slice( $cut, 1 ) );
					$state['retries'] = 0;
					$this->rows()->saveState( $state );
					$this->rows()->putJob( $name, $job );
					continue;
				}

				$error = isset( $result['error'] ) ? (string) $result['error'] : '';
				if ( '' !== $error ) {
					// THE STEP IS NOT CONSUMED: the job row still holds these hashes
					// (only the in-memory copy was spliced), so a resume retries them.
					$this->refuse( $state, $error, (string) ( $result['cause'] ?? '' ) );
					return $done;
				}

				$state['done']    += (int) ( $result['translated'] ?? 0 );
				$state['skipped'] += (int) ( $result['skipped'] ?? 0 ) + (int) ( $result['locked'] ?? 0 ) + (int) ( $result['refused'] ?? 0 );
				$state['refused']  = (int) ( $state['refused'] ?? 0 ) + (int) ( $result['refused'] ?? 0 );
				$state['retries']  = 0;
				// WHAT THE ENGINE COULD NOT ANSWER, SET ASIDE: consumed with the step (skipped, as
				// counted above) and named with why in the runner's row — see setAside().
				$set_aside = (array) ( $result['set_aside'] ?? array() );
				if ( array() !== $set_aside ) {
					$state = $this->setAside( $state, $set_aside, (string) $job['lang'] );
				}
				// The piece of a cut this step was is done; the cut ends with its last piece.
				if ( array() !== $cut ) {
					$job['cut'] = array_slice( $cut, 1 );
					if ( array() === $job['cut'] || array() === $job['hashes'] ) {
						unset( $job['cut'] );
					}
				}
				$brake    = $this->brakeOrSave( $job, $set_aside, $state, true );
				$is_posts = isset( $job['selector'] ) && '@posts' === ( $job['selector']['type'] ?? '' );
				if ( $is_posts ) {
					$job['post_made'] = (int) ( $job['post_made'] ?? 0 ) + (int) ( $result['translated'] ?? 0 );
					if ( array() === $job['hashes'] && (int) ( $job['post'] ?? 0 ) > 0 && $job['post_made'] > 0 ) {
						$post = get_post( (int) $job['post'] );
						if ( $post instanceof \WP_Post ) {
							$this->routes->onSave( $post->ID, $post );
						}
						$job['post']      = 0;
						$job['post_made'] = 0;
					}
				}
				if ( array() !== $job['hashes'] || ( isset( $job['selector'] ) && empty( $job['exhausted'] ) ) ) {
					// A selector job's slice may be spent while its set is not: the row
					// stays, and the next iteration asks the selector for more.
					$this->rows()->putJob( $name, $job );
				} else {
					if ( isset( $job['selector'] ) && ! $is_posts ) {
						$this->rows()->finishSelector( $name, $job );
					} else {
						delete_option( $name );
					}
					if ( ! $is_posts && (int) ( $job['post'] ?? 0 ) > 0 && (int) ( $result['translated'] ?? 0 ) > 0 ) {
						// Same as the batch route: a translated title is a translated slug.
						$post = get_post( (int) $job['post'] );
						if ( $post instanceof \WP_Post ) {
							$this->routes->onSave( $post->ID, $post );
						}
					}
				}
				if ( $brake ) {
					return $done;
				}
			} while ( ( microtime( true ) - $start ) < $budget_seconds );
		} finally {
			// Before the lock goes: the alarm after it is another runner's.
			if ( '' === $this->rows()->row()['inside'] ) {
				wp_clear_scheduled_hook( self::WATCH );
			}
			Lock::release( 'zl_ai_queue_' );
		}
		if ( $this->rows()->pending() ) {
			$this->rows()->scheduleContinuation();
		} else {
			// The last step emptied the queue inside the loop: the event the enqueue
			// armed must not linger — an event with nothing to do is a lie the cron
			// screen tells for a minute, and a stale one for ever after a clear.
			wp_clear_scheduled_hook( self::EVENT );
		}
		return $done;
	}

	/**
	 * One step's call to the engine, with its job on the row and the second alarm set: what a process that
	 * dies inside leaves for the next runner. Both go when it returns.
	 *
	 * @template T
	 * @param \Closure():T $call
	 * @return T
	 */
	private function inside( string $name, \Closure $call ): mixed {
		wp_clear_scheduled_hook( self::WATCH );
		wp_schedule_single_event( time() + self::WATCH_DELAY, self::WATCH );
		$this->rows()->saveState( array( 'inside' => $name ) + $this->rows()->row() );
		$answer = $call();
		$this->rows()->saveState( array( 'inside' => '', 'died' => '' ) + $this->rows()->row() );
		return $answer;
	}

	/**
	 * A step that came back with an error: wait a transient cause out, stop on the rest.
	 *
	 * @param array<string,mixed> $state row(), with this step's `step` already in it
	 * @param bool                $retry false = stop whatever the cause: the brake of two strings set
	 *                                   aside, whose retries — a timeout's — were already spent
	 */
	private function refuse( array $state, string $error, string $cause, bool $retry = true ): void {
		if ( $retry && in_array( $cause, self::TRANSIENT_CAUSES, true ) && $state['retries'] < self::RETRIES ) {
			// The wait is kept in the row, where every runner reads it (runBatch()), and the
			// event moves to its end: an event already armed for sooner — an enqueue arms one
			// for now — would otherwise be kept, and cron would retry at once.
			$at = time() + self::RETRY_DELAY;
			$this->rows()->saveState( array_merge( $state, array( 'retries' => $state['retries'] + 1, 'retry_at' => $at ) ) );
			$next = wp_next_scheduled( self::EVENT );
			if ( false === $next || $next < $at ) {
				wp_clear_scheduled_hook( self::EVENT );
				wp_schedule_single_event( $at, self::EVENT );
			}
			return;
		}
		$this->rows()->saveState( array_merge( $state, array( 'stopped' => $error, 'cause' => $cause ) ) );
		wp_clear_scheduled_hook( self::EVENT );
		if ( 'budget' === $cause ) {
			// «…or wait for next month» is a promise only if something runs
			// then: armed for the first second of it, when the counter resets
			// by naming (Usage::key) and liftBudgetStop() finds room.
			wp_schedule_single_event( Usage::nextMonth(), self::EVENT );
		}
	}

	/**
	 * A step the engine cannot answer in time, after its retries: a step too long for one answer, not an engine
	 * that is away.
	 *
	 * @param array<string,mixed> $state row(), this step's
	 */
	private function outlasted( array $state, string $cause ): bool {
		return 'timeout' === $cause && is_numeric( $state['retries'] ?? null ) && (int) $state['retries'] >= self::RETRIES;
	}

	/**
	 * The one string of a step that outlasted the timeout, set aside as setAside() takes it.
	 *
	 * @return array{text:string,why:string,cause:string,detail:string}
	 */
	private function timedOut( string $text, string $detail ): array {
		return array(
			'text'   => $text,
			'why'    => \ZeroLingua\AI\AiClient::saidFor( 'timeout' ),
			'cause'  => 'timeout',
			'detail' => $detail,
		);
	}

	/**
	 * One question's turn: ask the engine (the bulk model), settle the row, announce the answer. Errors go through
	 * refuse().
	 *
	 * @param array<string,mixed> $detect the row's `detect` part
	 * @param array{error:string,cause:string}|null $died the last try's process died in it: not asked now
	 * @return bool true = settled, the run goes on; false = refused, the run ends here
	 */
	private function detectStep( string $name, AiOpinion $opinion, array $detect, ?array $died ): bool {
		$fingerprint   = isset( $detect['fingerprint'] ) && is_scalar( $detect['fingerprint'] ) ? (string) $detect['fingerprint'] : '';
		$t0            = microtime( true );
		$to_str        = static fn( mixed $v ): string => is_scalar( $v ) ? (string) $v : '';
		$answer        = null !== $died ? $died + array( 'language' => '', 'confidence' => 0 ) : $this->inside(
			$name,
			fn(): array => $opinion->ask(
				array_values( array_map( $to_str, (array) ( $detect['sample'] ?? array() ) ) ),
				array_values( array_map( $to_str, (array) ( $detect['candidates'] ?? array() ) ) ),
				$this->settings->bulkModel(),
				true
			)
		);
		$state         = $this->rows()->row();
		$state['step'] = microtime( true ) - $t0;
		if ( '' !== $answer['error'] && ! in_array( $answer['cause'], array( 'no_chat', 'truncated', 'declined' ), true ) && ! $this->outlasted( $state, $answer['cause'] ) ) {
			$this->refuse( $state, $answer['error'], $answer['cause'] );
			return false;
		}
		$state['retries'] = 0;
		$this->rows()->saveState( $state );

		$row = get_option( $name );
		if ( is_array( $row ) && ( $row['detect']['fingerprint'] ?? null ) === $fingerprint ) {
			delete_option( $name );
		}
		if ( '' === $answer['error'] && '' !== $answer['language'] ) {
			$kind = isset( $detect['kind'] ) && is_scalar( $detect['kind'] ) ? (string) $detect['kind'] : '';
			$id   = isset( $detect['id'] ) && is_numeric( $detect['id'] ) ? (int) $detect['id'] : 0;
			Hooks::action( 'zero_lingua/language_opinion', $kind, $id, $answer['language'], $answer['confidence'], $fingerprint );
		}
		return true;
	}

	/**
	 * Run to completion, for WP-CLI and the checks, never from a web request; a retry's wait is waited
	 * out here. It purges as it goes: each step's writes before the next step, so hours of
	 * `translate --now` do not leave the page caches stale until the process exits.
	 */
	public function drain(): int {
		$this->liftBudgetStop();
		$total          = 0;
		$this->draining = true;
		try {
			while ( '' === $this->rows()->row()['stopped'] && $this->rows()->pending() ) {
				$wait = $this->rows()->row()['retry_at'] - time();
				if ( $wait > 0 ) {
					sleep( min( $wait, self::RETRY_DELAY ) );
				}
				$n = $this->runBatch( PHP_FLOAT_MAX );
				\ZeroLingua\Frontend\CachePurge::flushNow( $this->tm );
				if ( 0 === $n ) {
					break; // the lock is held elsewhere, or a step refused: do not spin
				}
				$total += $n;
			}
		} finally {
			$this->draining = false;
		}
		return $total;
	}
}
