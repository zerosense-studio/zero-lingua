<?php
/**
 * The role swap: content written in L becomes the default language's (D), and its L text the L
 * translation (docs/LANGUAGE-DETECT-DESIGN.md §3, §4; L17593): the memory keeps no translation into D.
 * apply() runs a complete SwapPlan, every old value logged first: refusals, the document (read back),
 * the per-post pass, the memory (copy, never move), routes (a published address never changes), close.
 * Never partial; undo() puts it back while the object is what the swap left. Auto only in cron/CLI.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Elementor\Documents as ElementorDocuments;
use ZeroLingua\Frontend\WooAttributes;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Context;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\WriteLog;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\IdentityRekey;

final class RoleSwap {

	/** The write log's step for every entry of a swap. */
	public const STEP = 'swap';

	/**
	 * The log target that marks a run the automatic mode applied (`<kind>|<id>`, the written-in language). In the
	 * log, not the verdict: the swap's own save re-judges the object and drops FLAG_AUTO.
	 */
	public const AUTO = 'auto';

	/**
	 * The suffix of the log target for one row of a key that has several (`postmeta_row`, `termmeta_row`), e.g. a
	 * Meta Box clone kept one row per clone.
	 */
	public const ROW = '_row';

	/** The post fields a swap may write, in the order they are logged. */
	private const FIELDS = array( 'post_title', 'post_excerpt', 'post_content', 'post_name' );

	/** Seconds a cron run may spend on the automatic mode's swaps: asked between objects, a swap that began finishes. */
	public const CRON_BUDGET = 20.0;

	/** A swap in this request: its own wp_update_post fires save_post, which may ask again. */
	private static bool $busy = false;

	/** An undo in this request; busy(): a swap or its undo writes, not a translation saved back (PreviousText). */
	private static bool $undoing = false;
	public static function busy(): bool { return self::$busy || self::$undoing; }

	/**
	 * Is a remembered candidate still due — the same text, the mode on, nobody dismissed it or chose «only in L»,
	 * the plugin awake? Detect\Judge::stillDue(), handed in by Core\Plugin (deferTo()).
	 *
	 * @var (\Closure(string,int,string):bool)|null
	 */
	private ?\Closure $due = null;

	/**
	 * Judge an object again after cron swapped it (Detect\Judge::judge()): in a request,
	 * Detect\SaveDetection re-judges the saved object; a cron run is nobody's save.
	 *
	 * @var (\Closure(string,int):void)|null
	 */
	private ?\Closure $rejudge = null;

	/** @var \Closure(string,int):void the per-object collect pass */
	private readonly \Closure $recollect;

	/** @var \Closure(string,int):void the page cache for one object */
	private readonly \Closure $purge;

	/**
	 * @param callable(string,int):void      $recollect what save_post (or created_term/edited_term)
	 *                                                  runs for one object: the collectors and the routes
	 * @param callable(string,int):void|null $purge     the page cache for one object (Frontend\CachePurge)
	 */
	public function __construct(
		private readonly SwapPlan $plans,
		private readonly SwapWriter $writer,
		private readonly Extractor $extractor,
		private readonly Hasher $hasher,
		private readonly TranslationMemory $tm,
		private readonly WriteLog $log,
		private readonly Context $context,
		callable $recollect,
		?callable $purge = null
	) {
		$this->recollect = \Closure::fromCallable( $recollect );
		$this->purge     = null === $purge ? static function ( string $kind, int $id ): void {} : \Closure::fromCallable( $purge );
	}

	/* ------------------------------------------------------- the contracts == */

	public function register(): void {
		add_filter( 'zero_lingua/role_swap_available', array( $this, 'onAvailable' ), 10, 4 );
		add_action( 'zero_lingua/role_swap_requested', array( $this, 'onRequested' ), 10, 3 );
		add_action(
			'zero_lingua/language_auto_candidate',
			// A listener answers nothing; what the swap decided is the return of onAutoCandidate(),
			// for a caller that asked it directly (the CLI, a check).
			function ( $kind, $id = 0, $lang = '', $verdict_row = null ): void {
				$this->onAutoCandidate( $kind, $id, $lang, $verdict_row );
			},
			10,
			4
		);
		add_action( Persisted::DETECT_AUTO_RUN, array( $this, 'runDeferred' ) );
	}

	/**
	 * Leave the automatic swaps a person's request hears for WP-cron, asking `$due` there whether
	 * each is still due (Core\Plugin hands Detect\Judge::stillDue()), and `$rejudge` for the
	 * verdict of an object it swapped (Detect\Judge::judge()).
	 *
	 * @param \Closure(string,int,string):bool   $due
	 * @param (\Closure(string,int):void)|null   $rejudge
	 */
	public function deferTo( \Closure $due, ?\Closure $rejudge = null ): void {
		$this->due     = $due;
		$this->rejudge = $rejudge;
	}

	/**
	 * The object and the meta key of a `<id>|<key>|<n>` row reference — the key may hold a `|`
	 * of its own, so only the ends are cut. Pure.
	 *
	 * @return array{0:int,1:string}
	 */
	public static function rowRef( string $ref ): array {
		$parts = explode( '|', $ref );
		array_pop( $parts );
		$id = (int) array_shift( $parts );
		return array( $id, implode( '|', $parts ) );
	}

	/**
	 * The «only these languages» set (`_zl_langs`) gains the language the text was written in:
	 * after the swap the object has a version in that language, and leaving the set alone
	 * would file that translation where no address answers for it.
	 *
	 * No set means no restriction, and nothing to widen.
	 *
	 * @param mixed $current what the meta holds today
	 * @return list<string>|null the set to write, or null to leave it alone
	 */
	public static function widened( $current, string $from ): ?array {
		$set = ContentLanguages::parseSet( $current );
		if ( null === $set || '' === $from || in_array( $from, $set, true ) ) {
			return null;
		}
		$set[] = $from;
		return array_values( $set );
	}

	/**
	 * `zero_lingua/role_swap_available`: true when a plan for the object would not be refused.
	 *
	 * @param mixed $ok
	 * @param mixed $kind
	 * @param mixed $id
	 * @param mixed $lang
	 */
	public function onAvailable( $ok, $kind = '', $id = 0, $lang = '' ): bool {
		$kind_s = is_scalar( $kind ) ? (string) $kind : '';
		$id_i   = is_numeric( $id ) ? (int) $id : 0;
		$lang_s = is_scalar( $lang ) ? (string) $lang : '';
		return (bool) $ok || $this->plans->available( $kind_s, $id_i, $lang_s );
	}

	/**
	 * `zero_lingua/role_swap_requested`: the plan, with exact matches and AI drafts, KEPT for a
	 * person to review — never applied from here, complete or not.
	 *
	 * @param mixed $kind
	 * @param mixed $id
	 * @param mixed $lang
	 */
	public function onRequested( $kind, $id = 0, $lang = '' ): void {
		if ( self::$busy ) {
			return;
		}
		$kind_s = is_scalar( $kind ) ? (string) $kind : '';
		$id_i   = is_numeric( $id ) ? (int) $id : 0;
		$lang_s = is_scalar( $lang ) ? (string) $lang : '';
		SwapPlan::store( $this->plans->build( $kind_s, $id_i, $lang_s ) );
	}

	/**
	 * `zero_lingua/language_auto_candidate`: swaps only with an AI drafter and a plan whose every D text is
	 * proposed; an incomplete plan is kept for review (L21095).
	 *
	 * @param mixed $kind
	 * @param mixed $id
	 * @param mixed $lang
	 * @param mixed $verdict_row
	 * @return array{ok:bool,why:string,run:string,units:int,copied:int,set_aside:int,refused:int}|null null: not attempted (or left for cron)
	 */
	public function onAutoCandidate( $kind, $id = 0, $lang = '', $verdict_row = null ): ?array {
		if ( self::$busy || ! $this->plans->hasDrafts() ) {
			return null;
		}
		$kind_s = is_scalar( $kind ) ? (string) $kind : '';
		$id_i   = is_numeric( $id ) ? (int) $id : 0;
		$lang_s = is_scalar( $lang ) ? (string) $lang : '';
		if ( null !== $this->due && ! RoleSwapDeferred::unattended() ) {
			$fp = is_array( $verdict_row ) && isset( $verdict_row['fingerprint'] ) && is_scalar( $verdict_row['fingerprint'] ) ? (string) $verdict_row['fingerprint'] : '';
			RoleSwapDeferred::remember( $kind_s, $id_i, $lang_s, $fp );
			return null;
		}
		return $this->swapNow( $kind_s, $id_i, $lang_s );
	}

	/**
	 * The automatic swap itself: the plan with AI drafts, applied when complete, kept for review
	 * when not, and the run marked as the mode's own.
	 *
	 * @return array{ok:bool,why:string,run:string,units:int,copied:int,set_aside:int,refused:int}|null
	 */
	private function swapNow( string $kind, int $id, string $lang ): ?array {
		// Nobody asked for this swap and nobody waits on its drafts: the queue's reasoning
		// effort, not a person's.
		$plan = $this->plans->build( $kind, $id, $lang, unattended: true );
		if ( '' !== $plan['refused'] ) {
			return null;
		}
		if ( ! $plan['complete'] ) {
			SwapPlan::store( $plan );
			return null;
		}
		$done = $this->apply( $plan );
		if ( $done['ok'] && '' !== $done['run'] ) {
			// «Done without you»: the run is marked as the mode's own, inside the run, so the undo
			// takes the mark with it and a swap somebody asked for is never listed here.
			$this->log->append( $done['run'], self::STEP, self::AUTO, $kind . '|' . $id, null, (string) $plan['from'] );
		}
		return $done;
	}

	/* --------------------------------------------- the automatic swap's cron == */

	public function runDeferred(): void {
		RoleSwapDeferred::runDeferred( $this->due, $this->rejudge, fn( string $kind, int $id, string $lang ): ?array => $this->swapNow( $kind, $id, $lang ) );
	}

	public static function rearm(): void {
		RoleSwapDeferred::rearm();
	}

	/* --------------------------------------------------------------- apply == */

	/**
	 * One swap of an object at a time, whoever asks (audit 03-10): otherwise a panel or CLI apply of the
	 * object the cron runner is swapping passes the same fingerprint check and writes a second
	 * run that fights the first's undo. A second caller is refused while the first writes.
	 *
	 * @param array<string,mixed> $plan a SwapPlan::build() or a kept proposal
	 * @param string              $origin `human`, or `import` when the caller says so
	 * @return array{ok:bool,why:string,run:string,units:int,copied:int,set_aside:int,refused:int}
	 */
	public function apply( array $plan, string $origin = TranslationMemory::ORIGIN_HUMAN ): array {
		$kind = isset( $plan['kind'] ) && is_scalar( $plan['kind'] ) ? (string) $plan['kind'] : '';
		$id   = isset( $plan['id'] ) && is_numeric( $plan['id'] ) ? (int) $plan['id'] : 0;
		$stem = 'zl_swap_' . $kind . $id . '_';
		if ( ! Lock::take( $stem ) ) {
			return array(
				'ok'        => false,
				'why'       => 'this object is being swapped by another request',
				'run'       => '',
				'units'     => 0,
				'copied'    => 0,
				'set_aside' => 0,
				'refused'   => 0,
			);
		}
		try {
			return $this->applyHeld( $plan, $origin );
		} finally {
			Lock::release( $stem );
		}
	}

	/**
	 * apply(), under the object's lock.
	 *
	 * @param array<string,mixed> $plan
	 * @return array{ok:bool,why:string,run:string,units:int,copied:int,set_aside:int,refused:int}
	 */
	private function applyHeld( array $plan, string $origin ): array {
		$out    = array(
			'ok'        => false,
			'why'       => '',
			'run'       => '',
			'units'     => 0,
			'copied'    => 0,
			'set_aside' => 0,
			'refused'   => 0,
		);
		$str     = static fn( string $k ): string => isset( $plan[ $k ] ) && is_scalar( $plan[ $k ] ) ? (string) $plan[ $k ] : '';
		$origin  = TranslationMemory::ORIGIN_IMPORT === $origin ? $origin : TranslationMemory::ORIGIN_HUMAN;
		$kind    = $str( 'kind' );
		$id      = isset( $plan['id'] ) && is_numeric( $plan['id'] ) ? (int) $plan['id'] : 0;
		$from    = $str( 'from' );
		$to      = $str( 'to' );
		$refused = $str( 'refused' );
		if ( self::$busy ) {
			return array( 'why' => 'a swap is already running in this request' ) + $out;
		}
		if ( '' !== $refused ) {
			return array( 'why' => $refused ) + $out;
		}
		// A hand-made plan is the only way to get here with a kind build() never produced, and a
		// kind nobody recognises must not fall through to the post half and write over post $id.
		if ( SwapPlan::KIND_POST !== $kind && SwapPlan::KIND_TERM !== $kind ) {
			return array( 'why' => sprintf( '"%s" is not an object that swaps roles', $kind ) ) + $out;
		}
		$missing = SwapPlan::missing( $plan );
		if ( $missing > 0 ) {
			return array( 'why' => sprintf( '%d text(s) have no %s text yet', $missing, $to ) ) + $out;
		}
		// The object, in memory and proved whole before a byte of it is written. Everything below
		// is the same for a post and a term — the log, the collect pass, the memory, the close.
		$ready = SwapPlan::KIND_TERM === $kind ? $this->prepareTerm( $plan ) : $this->preparePost( $plan );
		if ( is_string( $ready ) ) {
			return array( 'why' => $ready ) + $out;
		}
		$fields = $ready['fields'];
		$metas  = $ready['metas'];
		$rows   = $ready['rows'];
		$moved  = $ready['moved'];

		// THE LOG, before any write.
		$run = WriteLog::newRun();
		$out = array( 'run' => $run ) + $out;
		foreach ( $fields as $field => $value ) {
			if ( ! $this->log->append( $run, self::STEP, $ready['object'], $id . '|' . $field, $ready['before'][ $field ] ?? '', $value ) ) {
				$this->log->forgetRun( $run );
				return array( 'why' => 'the write log refused an entry; nothing was written' ) + $out;
			}
		}
		foreach ( $metas as $key => [ $old, $new ] ) {
			if ( ! $this->log->append( $run, self::STEP, $ready['meta'], $id . '|' . $key, $old, $new ) ) {
				$this->log->forgetRun( $run );
				return array( 'why' => 'the write log refused an entry; nothing was written' ) + $out;
			}
		}
		// One Meta Box row of a key that has several, written and put back BY ITS OLD VALUE.
		foreach ( $rows as $n => [ $key, $old, $new ] ) {
			if ( ! $this->log->append( $run, self::STEP, $ready['meta'] . self::ROW, $id . '|' . $key . '|' . $n, $old, $new ) ) {
				$this->log->forgetRun( $run );
				return array( 'why' => 'the write log refused an entry; nothing was written' ) + $out;
			}
		}

		self::$busy = true;
		$sealed     = false;
		try {
			// 2. The object's own row.
			if ( array() !== $fields && ! $this->context->atSource( static fn(): bool => ( $ready['write'] )( $fields ) ) ) {
				$this->rollback( $run, $kind, $id );
				return array( 'why' => 'WordPress did not store the swapped object as planned; everything the run wrote was put back' ) + $out;
			}
			// 5, 6. Its own meta: the swapped surfaces, `_zl_written_in` cleared, the old slug kept.
			// In source context, like the object's own row: what a write triggers must see the
			// site in its default language — writing a builder tree (`_bricks_page_content_2`)
			// runs Bricks' filter-index update on the spot (Query_Filters::qf_update_post_metadata).
			$this->context->atSource(
				static function () use ( $metas, $rows, $ready, $kind, $id ): bool {
					foreach ( $metas as $key => [ $old, $new ] ) {
						( $ready['meta_write'] )( $key, $new );
					}
					foreach ( $rows as [ $key, $old, $new ] ) {
						( $ready['row_write'] )( $key, $new, $old );
					}
					// 2b. What the BUILDER regenerates on a save of its own.
					RoleSwapDeferred::builderSaved( $kind, $id );
					return true;
				}
			);
			// 3. The per-object collect pass: H' exists as a source row from here on.
			( $this->recollect )( $kind, $id );

			// 4. The memory.
			$pairs = array();
			foreach ( $moved as $old => $m ) {
				$pairs[] = array(
					'old'  => (string) $old,
					'new'  => (string) $m['new'],
					'text' => (string) $m['text'],
				);
			}
			$hashes = array_values( array_unique( array_merge( array_column( $pairs, 'old' ), array_column( $pairs, 'new' ) ) ) );
			$rows   = SwapMemory::rows( $this->tm->rows()->translationsForHashes( $hashes ), $this->tm->rows()->translationMetaForHashes( $hashes ) );
			$ops    = SwapMemory::memoryWrites( $pairs, $rows, $from, $to, $origin, $this->tm->rows()->sourcesForHashes( array_column( $pairs, 'new' ) ) );
			$done   = $this->writeMemory( $run, $ops );
			$out    = array(
				'units'     => count( $pairs ),
				'copied'    => $done['copied'],
				'set_aside' => $done['set_aside'],
				'refused'   => count( array_filter( $ops, static fn( array $op ): bool => 'refused' === $op['op'] ) ),
			) + $out;
			if ( $done['set_aside'] > 0 ) {
				IdentityRekey::refreshSummary( $this->tm );
			}

			// 7. Close. The final fingerprint is what undo() asks for, so a memory that stopped
			// half way still gets it: the document IS what the swap left, and the run undoes whole.
			( $this->purge )( $kind, $id );
			$now    = ( $ready['reread'] )();
			$sealed = $this->log->append( $run, self::STEP, 'fingerprint', $kind . '|' . $id, $str( 'fingerprint' ), is_object( $now ) ? SwapPlan::fingerprintOf( $kind, $now ) : '' );
			if ( '' !== $done['why'] ) {
				return array( 'why' => $done['why'] . ( $sealed ? sprintf( '; the object is swapped, and run %s undoes all of it', $run ) : '; the object is swapped and its run could not be sealed for undo' ) ) + $out;
			}
			SwapPlan::forget( $kind, $id );
			Hooks::action( 'zero_lingua/role_swapped', $kind, $id, $from, $run );
		} finally {
			self::$busy = false;
		}
		return array(
			'ok'  => true,
			'why' => $sealed ? '' : 'swapped, but the final fingerprint could not be logged, so undo will refuse this run; WordPress\' revisions keep the text before the swap',
		) + $out;
	}

	/**
	 * The map every writer of one swap is handed: a value → its D text, dressed the way the L value was (⟦n⟧
	 * placeholders re-injected, outer whitespace kept), noting the hash it moved to.
	 *
	 * @param array<string,mixed>                         $units
	 * @param array<string,array{new:string,text:string}> $moved
	 * @return \Closure(string,bool=,bool=):(string|null)
	 */
	private function swapMap( array $units, array &$moved ): \Closure {
		return function ( string $value, bool $is_url = false, bool $refused = false ) use ( $units, &$moved ): ?string {
			if ( $refused || $is_url ) {
				return null;
			}
			$unit     = $this->extractor->unit( $value );
			$entry    = null !== $unit && is_array( $units[ $unit['hash'] ] ?? null ) ? $units[ $unit['hash'] ] : null;
			$proposal = null !== $entry ? ( $entry['proposal'] ?? null ) : null;
			if ( null === $unit || ! is_string( $proposal ) ) {
				return null;
			}
			$written = $this->hasher->reinject( $proposal, $unit['placeholders'] );
			$written = null === $written ? null : RoleSwapDeferred::withOuterWhitespace( $value, $written );
			$new     = null === $written ? null : $this->extractor->unit( $written );
			if ( null === $new ) {
				return null;
			}
			$moved[ $unit['hash'] ] = array(
				'new'  => $new['hash'],
				'text' => (string) $unit['skeleton'],
			);
			return $written;
		};
	}

	/**
	 * One post, swapped in memory: every post refusal checked first, then every surface written
	 * into a value nothing has stored yet.
	 *
	 * @param array<string,mixed> $plan
	 * @return array{object:string,meta:string,before:array<string,string>,fields:array<string,string>,metas:array<string,array{0:mixed,1:mixed}>,rows:list<array{0:string,1:mixed,2:mixed}>,moved:array<string,array{new:string,text:string}>,write:\Closure,meta_write:\Closure,row_write:\Closure,reread:\Closure}|string
	 */
	private function preparePost( array $plan ) {
		$id   = isset( $plan['id'] ) && is_numeric( $plan['id'] ) ? (int) $plan['id'] : 0;
		$from = isset( $plan['from'] ) && is_scalar( $plan['from'] ) ? (string) $plan['from'] : '';
		$fp   = isset( $plan['fingerprint'] ) && is_scalar( $plan['fingerprint'] ) ? (string) $plan['fingerprint'] : '';
		$post = get_post( $id );
		if ( ! is_object( $post ) ) {
			return sprintf( 'there is no post %d', $id );
		}
		$holder = RoleSwapDeferred::editing( $id );
		if ( $holder > 0 ) {
			return sprintf( 'user %d has this post open in an editor right now; a save from there would write over the swap', $holder );
		}
		if ( SwapPlan::fingerprint( $post ) !== $fp ) {
			return 'the post changed since this plan was made; make the plan again';
		}
		$fresh = $this->plans->build( SwapPlan::KIND_POST, $id, $from, array(), false, false );
		if ( '' !== $fresh['refused'] ) {
			return $fresh['refused'];
		}
		$units = array();
		foreach ( is_array( $plan['units'] ?? null ) ? $plan['units'] : array() as $uh => $uv ) {
			$units[ (string) $uh ] = $uv;
		}
		$moved    = array();
		$map      = $this->swapMap( $units, $moved );
		$surfaces = (array) ( $plan['surfaces'] ?? array() );
		$before   = array();
		foreach ( self::FIELDS as $field ) {
			$before[ $field ] = (string) ( $post->$field ?? '' );
		}
		$after = $before;
		if ( ! empty( $surfaces['title'] ) ) {
			$after['post_title'] = $this->writer->text( $before['post_title'], $map );
		}
		if ( ! empty( $surfaces['excerpt'] ) ) {
			$after['post_excerpt'] = $this->writer->text( $before['post_excerpt'], $map );
		}
		if ( ! empty( $surfaces['content'] ) ) {
			$body = $this->writer->content( $before['post_content'], $map );
			if ( null === $body ) {
				return 'the body does not come back byte for byte through WordPress\' block serializer';
			}
			$after['post_content'] = $body['document'];
		}
		// The meta surfaces, in memory beside the document: custom fields, the SEO title and
		// description, a product's custom attributes.
		$meta = $this->metaWrites( $post, $surfaces, $map );
		if ( is_string( $meta ) ) {
			return $meta;
		}
		$why = $this->whole( $units, $moved, $after, $surfaces, $meta );
		if ( '' !== $why ) {
			return $why;
		}
		$routes             = self::routes( $post, $from, get_post_meta( $id, RoutesCollector::OVERRIDES_META, true ), $after['post_title'] );
		$after['post_name'] = $routes['post_name'];
		$metas              = $meta['writes'];
		$rows               = $meta['rows'];
		if ( null !== $routes['overrides'] ) {
			$metas[ RoutesCollector::OVERRIDES_META ] = array( is_array( $routes['current'] ) ? $routes['current'] : null, $routes['overrides'] );
		}
		$written_in = get_post_meta( $id, ContentLanguages::WRITTEN_META, true );
		if ( '' !== $written_in && null !== $written_in ) {
			$metas[ ContentLanguages::WRITTEN_META ] = array( $written_in, null );
		}
		$langs = get_post_meta( $id, ContentLanguages::LANGS_META, true );
		$wider = self::widened( $langs, $from );
		if ( null !== $wider ) {
			$metas[ ContentLanguages::LANGS_META ] = array( $langs, $wider );
		}
		return array(
			'object'     => 'post',
			'meta'       => 'postmeta',
			'before'     => $before,
			'fields'     => array_diff_assoc( $after, $before ),
			'metas'      => $metas,
			'rows'       => $rows,
			'moved'      => $moved,
			'write'      => fn( array $fields ): bool => $this->writeFields( $id, $fields ),
			// Slashed, because update_metadata() unslashes what it is handed: a stored backslash
			// (in a Bricks tree's code, in a text) would otherwise be lost.
			'meta_write' => static function ( string $key, $value ) use ( $id ): void {
				null === $value ? delete_post_meta( $id, $key ) : update_post_meta( $id, $key, wp_slash( $value ) );
			},
			'row_write'  => static function ( string $key, $value, $old ) use ( $id ): void {
				update_post_meta( $id, $key, wp_slash( $value ), $old );
			},
			'reread'     => static fn(): ?object => is_object( get_post( $id ) ) ? get_post( $id ) : null,
		);
	}

	/**
	 * One term, swapped in memory — the sibling of preparePost().
	 *
	 * @param array<string,mixed> $plan
	 * @return array{object:string,meta:string,before:array<string,string>,fields:array<string,string>,metas:array<string,array{0:mixed,1:mixed}>,rows:list<array{0:string,1:mixed,2:mixed}>,moved:array<string,array{new:string,text:string}>,write:\Closure,meta_write:\Closure,row_write:\Closure,reread:\Closure}|string
	 */
	private function prepareTerm( array $plan ) {
		$id   = isset( $plan['id'] ) && is_numeric( $plan['id'] ) ? (int) $plan['id'] : 0;
		$from = isset( $plan['from'] ) && is_scalar( $plan['from'] ) ? (string) $plan['from'] : '';
		$fp   = isset( $plan['fingerprint'] ) && is_scalar( $plan['fingerprint'] ) ? (string) $plan['fingerprint'] : '';
		$term = SwapSources::term( $id );
		if ( ! $term instanceof \WP_Term ) {
			return sprintf( 'there is no term %d', $id );
		}
		if ( SwapPlan::termFingerprint( $term ) !== $fp ) {
			return 'the term changed since this plan was made; make the plan again';
		}
		$fresh = $this->plans->build( SwapPlan::KIND_TERM, $id, $from, array(), false, false );
		if ( '' !== $fresh['refused'] ) {
			return $fresh['refused'];
		}
		$units = array();
		foreach ( is_array( $plan['units'] ?? null ) ? $plan['units'] : array() as $uh => $uv ) {
			$units[ (string) $uh ] = $uv;
		}
		$moved    = array();
		$map      = $this->swapMap( $units, $moved );
		$surfaces = (array) ( $plan['surfaces'] ?? array() );
		$before   = array(
			'name'        => (string) $term->name,
			'description' => (string) $term->description,
		);
		$after = $before;
		foreach ( array( 'name', 'description' ) as $field ) {
			if ( ! empty( $surfaces[ $field ] ) ) {
				$after[ $field ] = $this->writer->text( $before[ $field ], $map );
			}
		}
		$sources = SwapSources::fieldsOfTerm( $id );
		$schema  = SwapSources::fieldSchema( 'term', $id );
		$metas   = array();
		$rows    = array();
		if ( ! empty( $surfaces['fields'] ) ) {
			$read = $this->writer->fields( $sources, $map, $schema );
			if ( array() !== $read['foreign'] ) {
				return sprintf( 'a custom field the swap cannot write appeared since the plan (%s); nothing was swapped', implode( ', ', $read['foreign'] ) );
			}
			foreach ( $read['writes'] as $key => $value ) {
				$metas[ $key ] = array( get_term_meta( $id, $key, true ), $value );
			}
			$rows    = $read['rows'];
			$sources = $read['sources'];
		}
		$why = $this->wholeFrom(
			$units,
			$moved,
			function ( \Closure $record ) use ( $after, $surfaces, $sources, $schema ): string {
				foreach ( array( 'name', 'description' ) as $field ) {
					if ( ! empty( $surfaces[ $field ] ) ) {
						$this->writer->text( $after[ $field ], $record );
					}
				}
				if ( ! empty( $surfaces['fields'] ) ) {
					$this->writer->fields( $sources, $record, $schema );
				}
				return '';
			}
		);
		if ( '' !== $why ) {
			return $why;
		}
		$overrides = self::termRoutes( $term, $from, get_term_meta( $id, TermRoutesCollector::OVERRIDES_META, true ) );
		if ( null !== $overrides['overrides'] ) {
			$metas[ TermRoutesCollector::OVERRIDES_META ] = array( is_array( $overrides['current'] ) ? $overrides['current'] : null, $overrides['overrides'] );
		}
		$written_in = get_term_meta( $id, ContentLanguages::WRITTEN_META, true );
		if ( '' !== $written_in && null !== $written_in ) {
			$metas[ ContentLanguages::WRITTEN_META ] = array( $written_in, null );
		}
		$langs = get_term_meta( $id, ContentLanguages::LANGS_META, true );
		$wider = self::widened( $langs, $from );
		if ( null !== $wider ) {
			$metas[ ContentLanguages::LANGS_META ] = array( $langs, $wider );
		}
		$taxonomy = (string) $term->taxonomy;
		return array(
			'object'     => 'term',
			'meta'       => 'termmeta',
			'before'     => $before,
			'fields'     => array_diff_assoc( $after, $before ),
			'metas'      => $metas,
			'rows'       => $rows,
			'moved'      => $moved,
			'write'      => fn( array $fields ): bool => $this->writeTerm( $id, $taxonomy, $fields ),
			'meta_write' => static function ( string $key, $value ) use ( $id ): void {
				null === $value ? delete_term_meta( $id, $key ) : update_term_meta( $id, $key, wp_slash( $value ) );
			},
			'row_write'  => static function ( string $key, $value, $old ) use ( $id ): void {
				update_term_meta( $id, $key, wp_slash( $value ), $old );
			},
			'reread'     => static fn(): ?object => SwapSources::term( $id ),
		);
	}

	/**
	 * Where a term answers after the swap. Pure. A term's archive has always been published, so its slug never
	 * moves.
	 *
	 * @param mixed $overrides the stored `_zl_slug_overrides`
	 * @return array{overrides:?array<string,string>,current:mixed} overrides null: unchanged
	 */
	public static function termRoutes( object $term, string $from, $overrides ): array {
		$out     = array(
			'overrides' => null,
			'current'   => $overrides,
		);
		$slug    = (string) ( $term->slug ?? '' );
		$current = is_array( $overrides ) ? $overrides : array();
		if ( '' !== $slug && '' === (string) ( $current[ $from ] ?? '' ) ) {
			$current[ $from ]  = $slug;
			$out['overrides'] = $current;
		}
		return $out;
	}

	/**
	 * Write a term's name and description and make sure they are the bytes asked for. Through wp_update_term(), so
	 * every rename hook runs (routes, caches, listeners).
	 *
	 * @param array<string,string> $fields
	 */
	private function writeTerm( int $id, string $taxonomy, array $fields ): bool {
		// The stub types `$args` without `name`; wp_update_term() takes it (it is the first thing
		// its body reads) and a rename through it is the only rename that runs the term hooks.
		/** @phpstan-ignore argument.type */
		$result = wp_update_term( $id, $taxonomy, $fields );
		if ( is_wp_error( $result ) ) {
			return false;
		}
		$off = self::differingTerm( $id, $fields );
		if ( array() === $off ) {
			return true;
		}
		global $wpdb;
		if ( isset( $off['name'] ) ) {
			$wpdb->update( $wpdb->terms, array( 'name' => $off['name'] ), array( 'term_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( isset( $off['description'] ) ) {
			$wpdb->update( $wpdb->term_taxonomy, array( 'description' => $off['description'] ), array( 'term_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( function_exists( 'clean_term_cache' ) ) {
			clean_term_cache( $id, $taxonomy );
		}
		return array() === self::differingTerm( $id, $fields );
	}

	/**
	 * @param array<string,string> $fields
	 * @return array<string,string> the fields the term does not hold as asked
	 */
	private static function differingTerm( int $id, array $fields ): array {
		$term = SwapSources::term( $id );
		$off  = array();
		foreach ( $fields as $field => $value ) {
			if ( ! in_array( $field, array( 'name', 'description' ), true ) ) {
				continue;
			}
			if ( ! is_object( $term ) || (string) ( $term->$field ?? '' ) !== $value ) {
				$off[ $field ] = $value;
			}
		}
		return $off;
	}

	/**
	 * The meta surfaces of one swap, computed and not yet written: custom fields, SEO, Bricks trees, a product's
	 * attributes, all post meta logged and undone as `postmeta`.
	 *
	 * @param array<string,mixed>                        $surfaces
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @return array{writes:array<string,array{0:mixed,1:mixed}>,rows:list<array{0:string,1:mixed,2:mixed}>,schema:array{metabox:array<string,array<string,mixed>>,acf:array<string,string>},after:array{fields:array<string,mixed>,seo:array<string,mixed>,attributes:array<mixed>,bricks:array<string,mixed>,elementor:array<int,array<string,mixed>>}}|string a string: the refusal
	 */
	private function metaWrites( object $post, array $surfaces, \Closure $map ) {
		$id     = (int) ( $post->ID ?? 0 );
		$writes = array();
		$rows   = array();
		$schema = SwapSources::fieldSchema( 'post', $id );
		$after  = array(
			'fields'     => array(),
			'seo'        => array(),
			'attributes' => array(),
			'bricks'     => array(),
			'elementor'  => array(),
		);
		if ( ! empty( $surfaces['fields'] ) ) {
			$read = $this->writer->fields( SwapSources::fieldsOfPost( $id ), $map, $schema );
			if ( array() !== $read['foreign'] ) {
				return sprintf( 'a custom field the swap cannot write appeared since the plan (%s); nothing was swapped', implode( ', ', $read['foreign'] ) );
			}
			foreach ( $read['writes'] as $key => $value ) {
				$writes[ $key ] = array( get_post_meta( $id, $key, true ), $value );
			}
			$rows            = $read['rows'];
			$after['fields'] = $read['sources'];
		}
		if ( ! empty( $surfaces['seo'] ) ) {
			// The plan's SEO units are exactly the owned texts the writer reached: the sub-keys of
			// an array row it may swap, and no other.
			$leaves    = SwapSources::seoLeaves( $id );
			$seo_owned = array();
			foreach ( (array) $surfaces['seo'] as $seo_hash ) {
				if ( is_scalar( $seo_hash ) ) {
					$seo_owned[ (string) $seo_hash ] = 'seo';
				}
			}
			foreach ( $this->writer->seo( $leaves, $seo_owned, $map )['writes'] as $key => $value ) {
				$writes[ $key ] = array( $leaves[ $key ] ?? null, $value );
				$leaves[ $key ] = $value;
			}
			$after['seo'] = $leaves;
		}
		if ( ! empty( $surfaces['bricks'] ) ) {
			$trees = SwapSources::bricksTrees( $id );
			$read  = $this->writer->bricks( $trees, $map );
			if ( array() !== $read['foreign'] ) {
				return sprintf( 'a Bricks element the swap cannot write appeared since the plan (%s); nothing was swapped', implode( ', ', $read['foreign'] ) );
			}
			foreach ( $read['writes'] as $key => $tree ) {
				$writes[ $key ] = array( $trees[ $key ] ?? null, $tree );
				$trees[ $key ]  = $tree;
			}
			$after['bricks'] = $trees;
		}
		if ( ! empty( $surfaces['elementor'] ) ) {
			$raw  = SwapSources::elementorRaw( $id );
			$read = $this->writer->elementor( SwapSources::elementorTree( $id ), $map );
			if ( array() !== $read['foreign'] ) {
				return sprintf( 'an Elementor widget the swap cannot write appeared since the plan (%s); nothing was swapped', implode( ', ', $read['foreign'] ) );
			}
			if ( $read['changed'] ) {
				$json = wp_json_encode( $read['tree'] );
				if ( ! is_string( $json ) ) {
					return 'the swapped Elementor tree could not be encoded as JSON; nothing was swapped';
				}
				$writes[ ElementorDocuments::META_DATA ] = array( $raw, $json );
			}
			$after['elementor'] = $read['tree'];
		}
		if ( ! empty( $surfaces['attributes'] ) ) {
			$woo  = SwapSources::attributesOf( $post );
			$read = $this->writer->attributes( $woo['meta'], $woo['variations'], $map );
			if ( null === $read ) {
				return 'this product has variations now, and a variation stores the value it was made with; nothing was swapped';
			}
			if ( $read['meta'] !== $woo['meta'] ) {
				$writes[ WooAttributes::META ] = array( $woo['meta'], $read['meta'] );
			}
			$after['attributes'] = $read['meta'];
		}
		return array(
			'writes' => $writes,
			'rows'   => $rows,
			'schema' => $schema,
			'after'  => $after,
		);
	}

	/**
	 * Did every unit move, and nothing else? The new values read again by the same writers:
	 * the units they find must be exactly the new keys, plus the links that stay.
	 *
	 * @param array<string,mixed>                     $units
	 * @param array<string,array{new:string,text:string}> $moved
	 * @param array<string,string>                    $after
	 * @param array<string,mixed>                     $surfaces
	 * @param array{writes:array<string,array{0:mixed,1:mixed}>,rows:list<array{0:string,1:mixed,2:mixed}>,schema:array{metabox:array<string,array<string,mixed>>,acf:array<string,string>},after:array{fields:array<string,mixed>,seo:array<string,mixed>,attributes:array<mixed>,bricks:array<string,mixed>,elementor:array<int,array<string,mixed>>}} $meta
	 */
	private function whole( array $units, array $moved, array $after, array $surfaces, array $meta ): string {
		return $this->wholeFrom(
			$units,
			$moved,
			function ( \Closure $record ) use ( $after, $surfaces, $meta, $moved ): string {
				if ( ! empty( $surfaces['title'] ) ) {
					$this->writer->text( $after['post_title'], $record );
				}
				if ( ! empty( $surfaces['excerpt'] ) ) {
					$this->writer->text( $after['post_excerpt'], $record );
				}
				if ( ! empty( $surfaces['content'] ) && null === $this->writer->content( $after['post_content'], $record ) ) {
					return 'the swapped body would not come back byte for byte through WordPress\' block serializer; nothing was swapped';
				}
				if ( ! empty( $surfaces['fields'] ) ) {
					$this->writer->fields( $meta['after']['fields'], $record, $meta['schema'] );
				}
				if ( ! empty( $surfaces['seo'] ) ) {
					// Read back by the texts the swap put there, which are what an array row's
					// sub-keys hold now.
					$now = array();
					foreach ( (array) $surfaces['seo'] as $hash ) {
						if ( isset( $moved[ $hash ] ) ) {
							$now[ $moved[ $hash ]['new'] ] = 'seo';
						}
					}
					$this->writer->seo( $meta['after']['seo'], $now, $record );
				}
				if ( ! empty( $surfaces['bricks'] ) ) {
					$this->writer->bricks( $meta['after']['bricks'], $record );
				}
				if ( ! empty( $surfaces['elementor'] ) ) {
					$this->writer->elementor( $meta['after']['elementor'], $record );
				}
				if ( ! empty( $surfaces['attributes'] ) ) {
					// False: variations were already checked (and refused on) in metaWrites().
					$this->writer->attributes( $meta['after']['attributes'], false, $record );
				}
				return '';
			}
		);
	}

	/**
	 * The object-independent half of whole(): what must be there afterwards, what is there, and the verdict.
	 *
	 * @param array<string,mixed>                         $units
	 * @param array<string,array{new:string,text:string}> $moved
	 * @param \Closure(\Closure):string                   $read
	 */
	private function wholeFrom( array $units, array $moved, \Closure $read ): string {
		$want = array();
		foreach ( $units as $hash => $unit ) {
			if ( is_array( $unit ) && ! empty( $unit['url'] ) ) {
				$want[ (string) $hash ] = true;
			} elseif ( ! isset( $moved[ $hash ] ) ) {
				$text = is_array( $unit ) && isset( $unit['text'] ) && is_scalar( $unit['text'] ) ? (string) $unit['text'] : '';
				return sprintf( 'a text could not be written into the document (%s…); nothing was swapped', mb_substr( $text, 0, 40 ) );
			} else {
				$want[ $moved[ $hash ]['new'] ] = true;
			}
		}
		$have   = array();
		$record = function ( string $value, bool $is_url = false ) use ( &$have ): ?string {
			$unit = $this->extractor->unit( $value, $is_url );
			if ( null !== $unit ) {
				$have[ $unit['hash'] ] = true;
			}
			return null;
		};
		$why = $read( $record );
		if ( '' !== $why ) {
			return $why;
		}
		ksort( $want );
		ksort( $have );
		return $want === $have ? '' : 'the swapped document would not carry exactly the swapped texts; nothing was swapped';
	}

	/**
	 * Write post fields and make sure they are the bytes asked for.
	 *
	 * @param array<string,string> $fields
	 */
	private function writeFields( int $id, array $fields ): bool {
		$kses = function_exists( 'kses_remove_filters' ) && false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			kses_remove_filters();
		}
		try {
			if ( function_exists( 'wp_save_post_revision' ) ) {
				// A post with no revision yet keeps the text before the swap as its first one.
				wp_save_post_revision( $id );
			}
			$result = wp_update_post( wp_slash( array( 'ID' => $id ) + $fields ), true );
		} finally {
			if ( $kses && function_exists( 'kses_init_filters' ) ) {
				kses_init_filters();
			}
		}
		if ( is_wp_error( $result ) ) {
			return false;
		}
		$off = self::differing( get_post( $id ), $fields );
		if ( array() === $off ) {
			return true;
		}
		global $wpdb;
		$sets = implode( ', ', array_map( static fn( string $field ): string => "{$field} = %s", array_keys( $off ) ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET {$sets} WHERE ID = %d", ...array_merge( array_values( $off ), array( $id ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- the column names are this class's own FIELDS
		clean_post_cache( $id );
		return array() === self::differing( get_post( $id ), $fields );
	}

	/**
	 * @param mixed                $post
	 * @param array<string,string> $fields
	 * @return array<string,string> the fields the post does not hold as asked
	 */
	private static function differing( $post, array $fields ): array {
		$off = array();
		foreach ( $fields as $field => $value ) {
			if ( ! in_array( $field, self::FIELDS, true ) ) {
				continue;
			}
			if ( ! is_object( $post ) || (string) ( $post->$field ?? '' ) !== $value ) {
				$off[ $field ] = $value;
			}
		}
		return $off;
	}

	/**
	 * @param list<array{pair:int,op:string,hash:string,lang:string,before:?array<string,mixed>,after:?array<string,mixed>,entry:?array<string,mixed>}> $ops
	 * @return array{copied:int,set_aside:int,why:string}
	 */
	private function writeMemory( string $run, array $ops ): array {
		$done   = array(
			'copied'    => 0,
			'set_aside' => 0,
			'why'       => '',
		);
		$groups = array();
		foreach ( $ops as $op ) {
			$groups[ $op['pair'] ][] = $op;
		}
		foreach ( $groups as $group ) {
			$why    = '';
			$counts = array(
				'copied'    => 0,
				'set_aside' => 0,
			);
			// One unit, all or nothing; each row written only over the row the plan read (L25352).
			$this->tm->writer()->atomically(
				function () use ( $run, $group, &$why, &$counts ): bool {
					foreach ( $group as $op ) {
						if ( 'refused' === $op['op'] ) {
							continue; // a copy the guards refuse is not made (counted by the caller)
						}
						if ( 'aside' === $op['op'] ) {
							$entry = is_array( $op['entry'] ) ? $op['entry'] : array();
							$ename = isset( $entry['name'] ) && is_scalar( $entry['name'] ) ? (string) $entry['name'] : '';
							if ( ! $this->log->append( $run, self::STEP, 'set_aside', $ename, null, $entry ) ) {
								$why = 'the write log refused an entry';
								return false;
							}
							if ( array() === $this->tm->setAside()->storeSetAside( array( $entry ), 'Role swap', 'the text is in the swap\'s write log' ) ) {
								$why = 'a text could not be set aside';
								return false;
							}
							++$counts['set_aside'];
							continue;
						}
						$after = is_array( $op['after'] ) ? $op['after'] : array();
						if ( ! $this->log->append( $run, self::STEP, 'translation', $op['hash'] . '|' . $op['lang'], $op['before'], $after ) ) {
							$why = 'the write log refused an entry';
							return false;
						}
						$a_text   = isset( $after['text'] ) && is_scalar( $after['text'] ) ? (string) $after['text'] : '';
						$a_origin = isset( $after['origin'] ) && is_scalar( $after['origin'] ) ? (string) $after['origin'] : '';
						$a_review = isset( $after['review'] ) && is_scalar( $after['review'] ) ? (string) $after['review'] : '';
						$a_model  = isset( $after['ai_model'] ) && is_string( $after['ai_model'] ) ? $after['ai_model'] : null;
						if ( ! $this->tm->writer()->setTranslation( $op['hash'], $op['lang'], $a_text, $a_origin, $a_review, $a_model, null, TranslationMemory::WRITE_IF_SAME, $op['before'] )
							|| ! $this->tm->writer()->setTranslationLocked( $op['hash'], $op['lang'], ! empty( $after['locked'] ) ) ) {
							$why = 'a translation row could not be written, or changed while the swap ran';
							return false;
						}
						if ( 'copy' === $op['op'] ) {
							++$counts['copied'];
						}
					}
					return true;
				}
			);
			if ( '' !== $why ) {
				return array( 'why' => 'the memory stopped: ' . $why ) + $done;
			}
			$done['copied']    += $counts['copied'];
			$done['set_aside'] += $counts['set_aside'];
		}
		return $done;
	}

	/* ---------------------------------------------------------------- undo == */

	private function undoer(): RoleSwapUndo {
		return new RoleSwapUndo(
			$this->tm,
			$this->log,
			$this->context,
			fn( int $id, string $taxonomy, array $fields ): bool => $this->writeTerm( $id, $taxonomy, $fields ),
			fn( int $id, array $fields ): bool => $this->writeFields( $id, $fields ),
			$this->recollect,
			$this->purge
		);
	}

	/** @return array{ok:bool,why:string,restored:int,post:int,kind:string,id:int} */
	public function undo( string $run ): array {
		return $this->undoer()->undo(
			$run,
			static function ( bool $undoing ): void {
				self::$undoing = $undoing;
			}
		);
	}

	private function rollback( string $run, string $kind, int $id ): void {
		$this->undoer()->rollback( $run, $kind, $id );
	}

	/* ------------------------------------------------------- pure decisions == */

	/**
	 * @param mixed $overrides the stored `_zl_slug_overrides`
	 * @return array{post_name:string,overrides:?array<string,string>,current:mixed}
	 */
	public static function routes( object $post, string $from, mixed $overrides, string $new_title ): array {
		return RoleSwapDeferred::routes( $post, $from, $overrides, $new_title );
	}

	public static function lockHolder( string $lock, int $last, int $me, int $now, int $window ): int {
		return RoleSwapDeferred::lockHolder( $lock, $last, $me, $now, $window );
	}
}
