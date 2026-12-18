<?php
/**
 * The set verbs: approve, translate and lock a selector, and read its numbers (docs/SELECTOR-CONTRACT.md;
 * L16335, L16522).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Selector;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a SelectorError message travels as JSON in a 400 WP_Error, never as HTML.

use ZeroLingua\Admin\Hub;
use ZeroLingua\AI\AiClient;
use ZeroLingua\AI\AiSettings;
use ZeroLingua\AI\AiTranslator;
use ZeroLingua\AI\Usage;
use ZeroLingua\Core\AiQueue;
use ZeroLingua\Core\Hooks;
use ZeroLingua\RestApi\PanelApprovalRoutes;
use ZeroLingua\RestApi\PanelItemRoutes;
use ZeroLingua\RestApi\PanelRepaint;
use ZeroLingua\RestApi\PanelUndoRoutes;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;
use ZeroLingua\Store\ImportedUnreviewed;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\TranslationRows;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Status;

final class SetRoutes {

	/** The panel's set routes and their methods, in the contract's order. */
	public const ROUTES = array(
		'/set/approve'   => 'POST',
		'/set/translate' => 'POST',
		'/set/lock'      => 'POST',
		'/set/counts'    => 'POST',
		'/set/job'       => 'GET',
	);

	/** MCP route => the panel route it is the twin of (McpRoutes registers them). */
	public const MCP_TWINS = array(
		'/mcp/approve-set'   => '/set/approve',
		'/mcp/translate-set' => '/set/translate',
		'/mcp/queue-status'  => '/set/job',
	);

	/**
	 * THE CHUNK: units one approve or lock request acts on — and the size a set of
	 * `targets` must fit in to be translated in the request (modeFor()).
	 */
	public const CHUNK = 50;

	/** Units one request may EXAMINE while it looks for a chunk's worth that match. */
	private const SCAN = 200;

	/**
	 * Units a dry-run, a count or a queue pre-scan reads before it says «at least» —
	 * the order of /mcp/pending-overview's 100 posts per type: a post's status is a
	 * parse of its content, and the bench has 6 GiB for everything.
	 */
	private const DRY_SCAN = 300;

	/** Units `remaining` reads after the cursor, on EVERY chunk, before it says «at least». */
	private const REMAIN_SCAN = 100;

	/** Units a queue job reads looking for its next slice before it gives the runner back. */
	private const REFILL_SCAN = 100;

	/** Seconds a request-mode translate asks the client to wait when the engine said «later». */
	private const RETRY_AFTER = 30;

	/** Engine causes worth waiting out (AiQueue's TRANSIENT_CAUSES) — a timeout at high is not: waitsOut(). */
	private const TRANSIENT = array( 'rate', 'timeout', 'unreachable' );

	/** @var array<string,mixed>|null */
	private ?array $page = null;

	private ?ApprovePlan $approve_plan = null;

	private ?TranslatePlan $translate_plan = null;

	private ?SetWalker $walker = null;

	public function __construct(
		private readonly Units $units,
		private readonly PanelRepaint $repaint,
		private readonly PanelItemRoutes $items,
		private readonly Hub $hub,
		private readonly Status $status,
		private readonly TranslationMemory $tm,
		private readonly Authz $authz,
		private readonly AiTranslator $translator,
		private readonly AiSettings $ai_settings,
		private readonly AiQueue $queue,
		private readonly Extractor $extractor,
		private readonly RoutesCollector $routes,
		private readonly TermRoutesCollector $term_routes
	) {}

	private function walker(): SetWalker {
		return $this->walker ??= new SetWalker(
			$this->units,
			isset( $this->repaint ) ? $this->repaint : null,
			isset( $this->status ) ? $this->status : null,
			isset( $this->tm ) ? $this->tm : null,
			isset( $this->authz ) ? $this->authz : null,
			isset( $this->routes ) ? $this->routes : null,
			isset( $this->term_routes ) ? $this->term_routes : null
		);
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		$this->queue->selector()->useSelectorRefill( \Closure::fromCallable( array( $this, 'refill' ) ) );
	}

	public function routes(): void {
		$ns   = 'zero-lingua/v1';
		$verb = array(
			'selector' => array( 'default' => null ),
			'dry_run'  => array( 'type' => 'boolean', 'default' => false ),
			'cursor'   => array( 'type' => 'string', 'default' => '' ),
		);
		register_rest_route( $ns, '/set/approve', array( 'methods' => 'POST', 'callback' => array( $this, 'approve' ), 'permission_callback' => array( $this, 'canApproveReq' ), 'args' => $verb ) );
		register_rest_route( $ns, '/set/translate', array( 'methods' => 'POST', 'callback' => array( $this, 'translate' ), 'permission_callback' => array( $this, 'canTranslateReq' ), 'args' => $verb + array( 'force' => array( 'type' => 'boolean', 'default' => false ), 'spare' => array( 'type' => 'boolean', 'default' => false ) ) ) );
		register_rest_route( $ns, '/set/lock', array( 'methods' => 'POST', 'callback' => array( $this, 'lock' ), 'permission_callback' => array( $this, 'canLockReq' ), 'args' => $verb + array( 'locked' => array( 'type' => 'boolean', 'required' => true ) ) ) );
		register_rest_route( $ns, '/set/counts', array( 'methods' => 'POST', 'callback' => array( $this, 'counts' ), 'permission_callback' => array( $this, 'canReadReq' ), 'args' => array( 'selector' => array( 'default' => null ) ) ) );
		register_rest_route( $ns, '/set/job', array( 'methods' => 'GET', 'callback' => array( $this, 'job' ), 'permission_callback' => array( $this, 'canReadReq' ), 'args' => array( 'id' => array( 'type' => 'string', 'default' => '' ) ) ) );
	}

	/* ------------------------------------------------------- permissions -- */

	/**
	 * The coarse door of every set verb: a translator, and the write budget.
	 *
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function canApproveReq( $request ) {
		unset( $request );
		return Authz::translator() ? RateLimit::check( 'write' ) : false;
	}

	/**
	 * Translating spends: the AI bucket, except for a dry-run, which reads.
	 *
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function canTranslateReq( $request ) {
		if ( ! Authz::canAi() ) {
			return false;
		}
		return RateLimit::check( $request->get_param( 'dry_run' ) ? 'write' : 'ai' );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function canLockReq( $request ) {
		unset( $request );
		return Authz::translator() ? RateLimit::check( 'write' ) : false;
	}

	/** @param \WP_REST_Request $request */
	public function canReadReq( $request ): bool {
		unset( $request );
		return Authz::translator();
	}

	/* ------------------------------------------------------------- mode -- */

	/**
	 * The one place deciding request or queue, by size (Marco, 2026-09-16): a document or `targets` fitting one
	 * chunk run now with the interactive model, the rest is queued.
	 */
	public static function modeFor( Selector $s, bool $force = false ): string {
		if ( $s->document > 0 ) {
			return 'request';
		}
		if ( $force ) {
			return null === $s->type ? 'request' : 'queue';
		}
		if ( null !== $s->targets && count( $s->targets ) <= self::CHUNK ) {
			return 'request';
		}
		return 'queue';
	}

	/* ---------------------------------------------------------- approve -- */

	/**
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function approve( $request ) {
		$this->approve_plan = null; // its memories are this request's: one process may serve many (WP-CLI, a batch)
		try {
			// THE CUT (Marco, 03-10, decision 13): `before`, the `at` of the dry-run whose N was
			// shown — no row written after it is promoted —, and `upto`, the last unit a dry-run
			// that stopped counting counted — no unit after it is. In the cursor's fingerprint too.
			$before              = self::cutOf( $request->get_param( 'before' ) );
			$upto                = self::uptoOf( $request->get_param( 'upto' ) );
			[ $s, $cursor, $fp ] = $this->open( $request, 'approve', array_filter( array( 'before' => $before, 'upto' => $upto ), static fn( $v ): bool => null !== $v ) );
		} catch ( SelectorError $e ) {
			return $e->toWpError();
		}

		if ( $request->get_param( 'dry_run' ) ) {
			return rest_ensure_response( $this->approveScan( $s ) );
		}

		$acted    = 0;
		$late     = array();
		$refused  = array();
		$touched  = array();
		$snapshot = array();
		// «Approve this page» approves the drafts of the posts its loops show too, each under its own
		// rights (Marco's answer 2 of 02-10, decision 16): they are units of the set (Units::page()).
		$walk     = $this->walk(
			$s,
			$cursor?->key,
			self::CHUNK,
			self::SCAN,
			function ( array $unit ) use ( $s, $before, &$acted, &$late, &$refused, &$touched, &$snapshot ): bool {
				$langs = $this->matching( $s, $unit, true );
				if ( array() === $langs ) {
					return false;
				}
				$wrote = 0;
				// Written after the cut: it waits for a person, out of the write and of its undo.
				$after = static fn( ?array $row ): bool => null !== $before && (string) ( $row['updated_at'] ?? '' ) > $before;
				foreach ( array_keys( $langs ) as $lang ) {
					$plan    = $this->approvePlan( $unit, $lang );
					$refused = array_merge( $refused, $plan['refused'] );
					// The photograph BEFORE the write, of exactly what this write touches.
					if ( array() !== $plan['allowed'] ) {
						$rows = $this->tm->rows()->rowsForUndo( $plan['allowed'], $lang );
						$now  = array();
						foreach ( $plan['allowed'] as $hash ) {
							if ( $after( $rows[ $hash ] ?? null ) ) {
								$late[ $lang . '|' . $hash ] = true;
								continue;
							}
							$snapshot[ $lang ][ $hash ] = $rows[ $hash ] ?? null;
							$now[]                      = $hash;
						}
						$wrote += array() === $now ? 0 : $this->tm->writer()->approve( $now, $lang, null, null, $before );
					}
					// …and a field's OWN override, with its slot (PLAN-DEUDA D32): never the shared row
					// in its place, never a field that inherits.
					foreach ( $plan['slots'] as [ $hash, $slot ] ) {
						$row = $this->tm->rows()->rowForUndo( $hash, $lang, $slot );
						if ( $after( $row ) ) {
							$late[ $lang . '|' . $hash . '|' . $slot ] = true;
							continue;
						}
						$snapshot[ $lang ][ UndoLedger::key( $hash, $slot ) ] = $row;
						$wrote += $this->tm->writer()->approve( array( $hash ), $lang, $slot, null, $before );
					}
				}
				$acted += $wrote;
				if ( $wrote > 0 ) {
					$this->afterWrite( $unit );
				}
				$touched[] = $unit;
				return true;
			},
			null,
			true,
			$upto
		);

		$undo = $this->fileUndo( $cursor?->undo ?? '', 'approve', $snapshot, $touched );
		return rest_ensure_response(
			array(
				'items'   => $this->items( $touched ),
				'refused' => array_merge( $this->missing( $walk['missing'], $s ), $refused ),
				'acted'   => $acted,
				// What the cut left: written after the N was counted, waiting for a person — rows, once.
				'late'    => count( $late ),
			) + $this->continuation( $s, $walk, $fp, $undo['token'], 0, 'cells', true, $upto ) + array( 'undo' => $undo['wire'] )
		);
	}

	/**
	 * The dry-run's reading of a set: how many units and cells match, how many drafts this caller could promote,
	 * and who may not — bounded. It writes nothing, so its walk reads a page at a time (primePage()).
	 *
	 * @return array{dry_run:true,units:int,cells:int,actionable:int,refused:array<int,array<string,mixed>>,refused_total:int,complete:bool,upto:?array<int,int|string>,langs:array<string,array<string,int>>,texts:array<string,array<string,int>>,at:string,by_lang:array<string,int>,served:array{auto:int,wpml:int,length:int}}
	 */
	private function approveScan( Selector $s ): array {
		$at         = TranslationRows::databaseNow(); // before any read: what is written after it, it did not count
		$units      = 0;
		$cells      = 0;
		$actionable = 0;
		$refused    = array();
		$seen       = array();
		$by_lang    = array_fill_keys( $s->langs, 0 );
		$auto       = array();
		$counted    = array();
		$walk       = $this->walk(
			$s,
			null,
			PHP_INT_MAX,
			self::DRY_SCAN,
			function ( array $unit ) use ( $s, &$units, &$cells, &$actionable, &$refused, &$seen, &$by_lang, &$auto, &$counted ): bool {
				$seen[] = $unit;
				$langs  = $this->matching( $s, $unit, true );
				foreach ( array_keys( $langs ) as $lang ) {
					$plan              = $this->approvePlan( $unit, $lang );
					$rows              = ApprovePlan::fresh( $counted, $lang, $plan ); // rows, not occurrences: the run approves each once
					$by_lang[ $lang ] += $rows;
					$actionable       += $rows;
					$refused           = array_merge( $refused, $plan['refused'] );
					foreach ( $plan['auto'] as $hash ) {
						$auto[ $hash ][ $lang ] = true;
					}
				}
				$cells += count( $langs );
				$units += array() === $langs ? 0 : 1;
				return array() !== $langs;
			},
			'approve',
			true
		);
		$tally = $this->tally( $s, $seen, $walk );
		return array(
			'dry_run'    => true,
			'units'      => $units,
			'cells'      => $cells,
			'actionable' => $actionable,
		) + Refusal::bounded( array_merge( $this->missing( $walk['missing'], $s ), $refused ) ) + array(
			'complete' => $walk['exhausted'],
			// Where it stopped counting: a run of this N carries it (`upto`) and goes no further.
			'upto'     => $walk['exhausted'] ? null : $walk['last'],
			'langs'    => $tally['langs'],
			'texts'    => $tally['texts'],
			// The cut a run of this N carries (`before`), the N per language, and how many of it
			// are served already — said apart by who wrote them (a WPML import's lost marks and
			// its pairs by length; the rest, the AI's auto-approved): one read, of those rows.
			'at'       => $at,
			'by_lang'  => $by_lang,
			'served'   => $this->served( $auto ),
		);
	}

	/**
	 * @param array<string,array<string,true>> $auto hash => the languages its row is `auto` and allowed in
	 * @return array{auto:int,wpml:int,length:int}
	 */
	private function served( array $auto ): array {
		$out  = array( 'auto' => 0, 'wpml' => 0, 'length' => 0 );
		$meta = array() === $auto ? array() : $this->tm->rows()->translationMetaForHashes( array_map( 'strval', array_keys( $auto ) ) );
		foreach ( $auto as $hash => $langs ) {
			foreach ( array_keys( $langs ) as $lang ) {
				$model = (string) ( $meta[ $hash ][ $lang ]['model'] ?? '' );
				++$out['auto'];
				$out['wpml']   += ImportedUnreviewed::MODEL === $model ? 1 : 0;
				$out['length'] += ImportedUnreviewed::BY_LENGTH === $model ? 1 : 0;
			}
		}
		return $out;
	}

	/**
	 * A run's cut: the dry-run's `at` as the store spells it, or null when none was sent (an older client, a
	 * script — the run approves as before). Anything else is refused, never read as «no cut».
	 *
	 * @param mixed $raw
	 * @throws SelectorError
	 */
	private static function cutOf( $raw ): ?string {
		if ( null === $raw ) {
			return null;
		}
		if ( ! is_string( $raw ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $raw ) ) {
			throw new SelectorError( 'zl_selector_before', __( '`before` is the dry-run\'s `at`: a «YYYY-MM-DD HH:MM:SS» stamp — ask the number again.', 'zero-lingua' ) );
		}
		return $raw;
	}

	/**
	 * A run's bound: the `upto` of a dry-run that stopped counting — a unit key, [rank, id] —, or
	 * null when none was sent. Anything else is refused, never read as «no bound».
	 *
	 * @param mixed $raw
	 * @return array{0:int,1:int|string}|null
	 * @throws SelectorError
	 */
	private static function uptoOf( $raw ): ?array {
		if ( null === $raw ) {
			return null;
		}
		if ( ! is_array( $raw ) || array( 0, 1 ) !== array_keys( $raw ) || ! is_int( $raw[0] ) || ! ( is_int( $raw[1] ) || is_string( $raw[1] ) ) ) {
			throw new SelectorError( 'zl_selector_upto', __( '`upto` is the dry-run\'s `upto`: the key of the last unit it counted — ask the number again.', 'zero-lingua' ) );
		}
		return $raw;
	}

	/**
	 * What approving one cell would do (ApprovePlan), with this walk's page read.
	 *
	 * @param array{id:int|string,kind:string,post:int} $unit
	 * @return array{allowed:string[],slots:array<int,array{0:string,1:string}>,refused:array<int,array<string,mixed>>,auto:string[]}
	 */
	private function approvePlan( array $unit, string $lang ): array {
		$this->approve_plan ??= new ApprovePlan( $this->units, $this->tm, $this->authz, $this->repaint, $this->items );
		return $this->approve_plan->of( $unit, $lang, fn( string $read, string $kind, array $hashes ): ?array => $this->fromPage( $read, $kind, $hashes ) );
	}

	/* -------------------------------------------------------- translate -- */

	/**
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function translate( $request ) {
		$force = (bool) $request->get_param( 'force' );
		// SPARE (Joerg, DECISIONS 2026-10-05): a forced run over a set leaves the locked and the
		// human-written translations as they are. A queued one always; the console asks it too.
		$asked = $force && (bool) $request->get_param( 'spare' );
		try {
			[ $s, $cursor, $fp ] = $this->open( $request, 'translate', array( 'force' => $force ) + ( $asked ? array( 'spare' => true ) : array() ) );
			$mode                = self::modeFor( $s, $force );
			$spare               = $asked || ( $force && 'queue' === $mode );
		} catch ( SelectorError $e ) {
			return $e->toWpError();
		}
		$cap = self::cap();

		if ( 'queue' === $mode || $request->get_param( 'dry_run' ) ) {
			if ( ! $request->get_param( 'dry_run' ) && ! $this->translator->licenseUnlocked() ) {
				return rest_ensure_response(
					array(
						'mode' => 'queue', 'jobs' => array(), 'refused' => array(), 'refused_total' => 0, 'complete' => true, 'cap' => $cap,
						'stopped' => array( 'reason' => 'license', 'message' => __( 'AI translation is a Zerø Lingua Pro feature — activate your license to unlock it.', 'zero-lingua' ), 'detail' => '' ),
						'queue' => $this->queue->state(), 'budget' => $this->queue->budget(),
					)
				);
			}
			$scan = $this->translateScan( $s, $force, $spare );
			if ( $request->get_param( 'dry_run' ) ) {
				return rest_ensure_response(
					array(
						'dry_run'      => true,
						'mode'         => $mode,
						'strings'      => $scan['strings'],
						'media'        => $scan['media'],
						// Of the strings, the figures with a unit (decision 17): sent, and in no count.
						'figures'      => $scan['figures'],
						// A whole scope re-translated: the locked and the human-written it leaves as they are.
						'spared'       => $scan['spared'],
						'source_chars' => $scan['chars'],
						'budget'       => $this->budgetFor( $scan['chars'], $scan['bytes'] ),
						'cap'          => $cap,
					) + Refusal::bounded( $scan['refused'] ) + array( 'complete' => $scan['complete'] )
				);
			}
			$user = get_current_user_id();
			$jobs = array();
			foreach ( $s->langs as $lang ) {
				$one    = $s->inLang( $lang );
				$job    = $this->queue->selector()->enqueueSelector( $one->fingerprint( 'translate', array( 'user' => $user ) + ( $force ? array( 'force' => true ) : array() ) ), $one->toArray() + array( 'force' => $force ), $lang, $user, $cap );
				$jobs[] = array( 'id' => $job['id'], 'lang' => $lang, 'reused' => $job['reused'] );
			}
			$out = array( 'mode' => 'queue', 'jobs' => $jobs ) + Refusal::bounded( $scan['refused'] ) + array( 'complete' => $scan['complete'], 'cap' => $cap );
			if ( null !== $cap && $scan['strings'] > $cap ) {
				$out['stopped'] = self::capStop( $cap );
			}
			return rest_ensure_response( $out + array( 'queue' => $this->queue->state(), 'budget' => $this->queue->budget() ) );
		}

		return $this->translateNow( $s, $cursor, $fp, $force, $cap, $spare );
	}

	/**
	 * THE REQUEST MODE: one engine call's worth of strings per request, with the
	 * interactive model, keyset by (language, hash) so a string is sent at most once per
	 * run — under `force` too, where nothing leaves the set as it is written.
	 *
	 * @return \WP_REST_Response
	 */
	private function translateNow( Selector $s, ?Cursor $cursor, string $fp, bool $force, ?int $cap, bool $spare = false ) {
		$plan    = $this->requestPlan( $s, $force, $spare );
		$after   = $cursor?->key;
		$pending = array_values( array_filter( $plan['entries'], static fn( array $e ): bool => Cursor::after( $e['key'], $after ) ) );
		$spent   = $cursor?->spent ?? 0;
		// Refusals are about the set, which this mode resolves whole: said once, on the
		// request that starts the run.
		$refused = null === $cursor ? $plan['refused'] : array();

		if ( null !== $cap && $spent >= $cap && array() !== $pending ) {
			return rest_ensure_response(
				array( 'mode' => 'request', 'items' => array(), 'refused' => $refused, 'acted' => 0, 'done' => false, 'remaining' => count( $pending ), 'remaining_complete' => true, 'cursor' => null, 'undo' => $this->undoWire( $cursor?->undo ?? '' ), 'stopped' => self::capStop( $cap ) )
			);
		}

		$take = array();
		$size = $this->translator->batchSize();
		if ( null !== $cap ) {
			$size = min( $size, $cap - $spent );
		}
		foreach ( $pending as $entry ) {
			if ( count( $take ) >= $size || ( array() !== $take && $entry['lang'] !== $take[0]['lang'] ) ) {
				break;
			}
			$take[] = $entry;
		}

		$acted    = 0;
		$snapshot = array();
		$error    = null;
		$groups   = array();
		$answers  = array();
		$lost     = array();
		foreach ( $take as $entry ) {
			$groups[ $entry['max'] . '|' . ( $entry['type'] ?? '' ) ][] = $entry;
		}
		foreach ( $groups as $group ) {
			$lang   = $group[0]['lang'];
			$hashes = array_column( $group, 'hash' );
			$rows   = $this->tm->rows()->rowsForUndo( $hashes, $lang );
			foreach ( $hashes as $hash ) {
				$snapshot[ $lang ][ $hash ] = $rows[ $hash ] ?? null;
			}
			$result = $force
				? $this->translator->retranslateHashes( $hashes, $lang, $group[0]['max'], $group[0]['type'], false, $spare )
				: $this->translator->translateHashes( $hashes, $lang, $group[0]['max'], $group[0]['type'] );
			$acted += (int) ( $result['translated'] ?? 0 );
			// A row a person saved while the model was thinking stays theirs (AiTranslator):
			// never the run's, so never its undo's either.
			foreach ( (array) ( $result['moved_hashes'] ?? array() ) as $hash ) {
				unset( $snapshot[ $lang ][ $hash ] );
			}
			// THE ANSWERS THE WRITE REFUSED (a lost mark, a lost link, a dropped variable —
			// AiTranslator::write()), by identity: the model was paid and nothing was placed.
			$units_of = array_column( $group, 'units', 'hash' );
			foreach ( array_unique( array_map( 'strval', (array) ( $result['refused_hashes'] ?? array() ) ) ) as $hash ) {
				$lost[] = array( $hash, $lang, $units_of[ $hash ][0] ?? null );
			}
			if ( '' !== (string) ( $result['error'] ?? '' ) ) {
				$error = $result;
				break;
			}
		}

		// …AND BY THEIR FIRST WORDS (a tester, 2026-10-01: «1 left as it was», after 226
		// drafts, and no way to tell which). The person has to go and fix each one — try
		// again, or write it by hand — so the refusal says what a person can find it by:
		// the opening of its source (Refusal::opening()). One read for the chunk, and only
		// for a chunk that refused something; a chunk that placed everything reads nothing.
		$texts = array() === $lost ? array() : $this->tm->rows()->sourcesForHashes( array_column( $lost, 0 ) );
		foreach ( $lost as [ $hash, $lang, $in ] ) {
			$answers[] = Refusal::make( $hash, 'string', $lang, 'answer_refused', $in, null, $texts[ $hash ] ?? null );
		}

		$touched = array();
		foreach ( $take as $entry ) {
			foreach ( $entry['units'] as $unit ) {
				$touched[ $unit['kind'] . '|' . $unit['id'] ] = $unit;
			}
		}
		if ( $acted > 0 ) {
			foreach ( $touched as $unit ) {
				$this->afterWrite( $unit );
			}
		}
		$undo = $this->fileUndo( $cursor?->undo ?? '', 'ai', $snapshot, array_values( $touched ) );
		$out  = array(
			'mode'    => 'request',
			'items'   => $this->items( array_values( $touched ) ),
			'refused' => array_merge( $refused, $answers ),
			'acted'   => $acted,
		);

		if ( null !== $error ) {
			$cause = (string) ( $error['cause'] ?? '' );
			if ( self::waitsOut( $cause, $this->ai_settings ) ) {
				// The SAME cursor back: nothing past it was settled, so the retry resends it.
				return rest_ensure_response( $out + array( 'done' => false, 'remaining' => count( $pending ), 'remaining_complete' => true, 'cursor' => null === $cursor ? null : $cursor->encode( $fp, self::secret() ), 'undo' => $undo['wire'], 'retry_after' => self::RETRY_AFTER ) );
			}
			return rest_ensure_response( $out + array( 'done' => false, 'remaining' => count( $pending ), 'remaining_complete' => true, 'cursor' => null, 'undo' => $undo['wire'], 'stopped' => array( 'reason' => '' !== $cause ? $cause : 'engine', 'message' => (string) $error['error'], 'detail' => (string) ( $error['error_detail'] ?? '' ) ) ) );
		}

		$last      = array() === $take ? null : $take[ count( $take ) - 1 ]['key'];
		$remaining = null === $last ? 0 : count( array_filter( $pending, static fn( array $e ): bool => Cursor::after( $e['key'], $last ) ) );
		$spent    += count( $take );
		$next      = $remaining > 0 ? ( new Cursor( (array) $last, $undo['token'], $spent ) )->encode( $fp, self::secret() ) : null;
		return rest_ensure_response( $out + array( 'done' => 0 === $remaining, 'remaining' => $remaining, 'remaining_complete' => true, 'cursor' => $next, 'undo' => $undo['wire'] ) );
	}

	/** Is this engine failure waited out (`retry_after`, up to five waits) or the run's stop? */
	public static function waitsOut( string $cause, AiSettings $ai ): bool {
		return in_array( $cause, self::TRANSIENT, true ) && ! ( 'timeout' === $cause && AiClient::sendsHigh( $ai ) );
	}

	/**
	 * Every (language, hash) the request mode would send, in key order, with the review
	 * ceiling and post type each is written under and the units it belongs to.
	 *
	 * @return array{entries:array<int,array{key:array<int,int|string>,lang:string,hash:string,max:string,type:?string,units:array<int,array{id:int|string,kind:string}>}>,refused:array<int,array<string,mixed>>}
	 */
	private function requestPlan( Selector $s, bool $force, bool $spare = false ): array {
		$entries = array();
		$refused = array();
		$index   = array_flip( $s->langs );
		// WHOLE: the request mode only ever holds a document, the identity or targets
		// (modeFor()), and targets are bounded by Selector::MAX_TARGETS. A document holds the
		// posts its loops show that owe work, each a unit of its own (Units::page(), decision 16).
		$walk    = $this->walk(
			$s,
			null,
			PHP_INT_MAX,
			Selector::MAX_TARGETS,
			function ( array $unit ) use ( $s, $force, $spare, $index, &$entries, &$refused ): bool {
				foreach ( array_keys( $this->matching( $s, $unit, true ) ) as $lang ) {
					$plan    = $this->translatePlan( $unit, $lang, $force, $spare );
					$refused = array_merge( $refused, $plan['refused'] );
					foreach ( $plan['todo'] as $hash => $meta ) {
						$key = $lang . '|' . $hash;
						if ( isset( $entries[ $key ] ) ) {
							// One string in two units: the narrower ceiling wins, and a post
							// type only when both agree.
							if ( TranslationMemory::REVIEW_DRAFT === $meta['max'] ) {
								$entries[ $key ]['max'] = TranslationMemory::REVIEW_DRAFT;
							}
							if ( $entries[ $key ]['type'] !== $meta['type'] ) {
								$entries[ $key ]['type'] = null;
							}
							$entries[ $key ]['units'][] = self::ident( $unit );
							continue;
						}
						$entries[ $key ] = array(
							'key'   => array( (int) $index[ $lang ], (string) $hash ),
							'lang'  => $lang,
							'hash'  => (string) $hash,
							'max'   => $meta['max'],
							'type'  => $meta['type'],
							'units' => array( self::ident( $unit ) ),
						);
					}
				}
				return true;
			},
			'translate',
			true
		);
		$entries = array_values( $entries );
		usort( $entries, static fn( array $a, array $b ): int => Cursor::after( $a['key'], $b['key'] ) ? 1 : -1 );
		return array( 'entries' => $entries, 'refused' => array_merge( $this->missing( $walk['missing'], $s ), $refused ) );
	}

	/**
	 * The queue's and the dry-run's reading of a set: how many strings would be paid for,
	 * how many of them are media texts (a unit of the Strings pool says so: Units), their
	 * source size, and who may not have them — bounded. A string is counted once per
	 * language, as requestPlan() sends it: the served bar names a card's title both as an
	 * observed string and inside the card (review of ESTADO-092 commit 8).
	 *
	 * @return array{strings:int,media:int,figures:int,chars:int,bytes:int,spared:int,refused:array<int,array<string,mixed>>,complete:bool}
	 */
	private function translateScan( Selector $s, bool $force, bool $spare = false ): array {
		$strings = 0;
		$media   = 0;
		$figures = 0;
		$chars   = 0;
		$bytes   = 0;
		$refused = array();
		$seen    = array();
		$spared  = array();
		$walk    = $this->walk(
			$s,
			null,
			PHP_INT_MAX,
			self::DRY_SCAN,
			function ( array $unit ) use ( $s, $force, $spare, &$strings, &$media, &$figures, &$chars, &$bytes, &$refused, &$seen, &$spared ): bool {
				foreach ( array_keys( $this->matching( $s, $unit, true ) ) as $lang ) {
					$plan    = $this->translatePlan( $unit, $lang, $force, $spare );
					$spared += array_fill_keys( array_map( static fn( string $h ): string => $lang . '|' . $h, $plan['spared'] ?? array() ), true );
					$refused = array_merge( $refused, $plan['refused'] );
					foreach ( array_diff_key( $plan['todo'], $seen[ $lang ] ?? array() ) as $meta ) {
						++$strings;
						$media   += empty( $unit['media'] ) ? 0 : 1;
						$chars   += $meta['chars'];
						$bytes   += $meta['bytes'];
						$figures += $meta['figure'] ? 1 : 0;
					}
					$seen[ $lang ] = ( $seen[ $lang ] ?? array() ) + $plan['todo'];
				}
				return true;
			},
			'translate',
			true
		);
		return array( 'strings' => $strings, 'media' => $media, 'figures' => $figures, 'chars' => $chars, 'bytes' => $bytes, 'spared' => count( $spared ), 'refused' => array_merge( $this->missing( $walk['missing'], $s ), $refused ), 'complete' => $walk['exhausted'] );
	}

	/**
	 * @param array{id:int|string,kind:string,post:int} $unit
	 * @return array{todo:array<string,array{max:string,type:?string,chars:int,bytes:int,figure:bool}>,refused:array<int,array<string,mixed>>,spared?:string[]}
	 */
	private function translatePlan( array $unit, string $lang, bool $force, bool $spare = false ): array {
		$this->translate_plan ??= new TranslatePlan( $this->units, $this->tm, $this->authz, $this->extractor );
		return $this->translate_plan->of( $unit, $lang, $force, fn( string $read, string $kind, array $hashes ): ?array => $this->fromPage( $read, $kind, $hashes ), $spare );
	}

	/**
	 * `fits` | `exceeds` | `uncapped`, against what the month has left — counted at the
	 * worst case the Batch path already uses for the same question: DeepL bills source
	 * characters; a token engine is charged the source's BYTES in (a byte is never
	 * fewer tokens) and as many out.
	 */
	private function budgetFor( int $chars, int $bytes ): string {
		$headroom = Usage::headroom( $this->ai_settings );
		if ( null === $headroom ) {
			return 'uncapped';
		}
		$worst = 'deepl' === $this->ai_settings->provider() ? $chars : 2 * $bytes;
		return $worst <= $headroom ? 'fits' : 'exceeds';
	}

	/**
	 * THE ACTION'S CEILING, only when somebody set one (decision 5, 2026-09-16): a
	 * filter on `zero_lingua/batch_hash_cap`, under either name. Unfiltered, a set verb
	 * has no ceiling.
	 */
	public static function cap(): ?int {
		if ( ! Hooks::has( 'zero_lingua/batch_hash_cap' ) ) {
			return null;
		}
		$val = Hooks::filter( 'zero_lingua/batch_hash_cap', 200 );
		return max( 0, is_numeric( $val ) ? (int) $val : 0 );
	}

	/** @return array{reason:string,message:string,detail:string} */
	private static function capStop( int $cap ): array {
		return array(
			'reason'  => 'hash_cap',
			/* translators: %d: the most strings one translate action may send, set by the zero_lingua/batch_hash_cap filter. */
			'message' => sprintf( _n( 'This site limits one translate action to %d string (zero_lingua/batch_hash_cap) — start it again for the rest.', 'This site limits one translate action to %d strings (zero_lingua/batch_hash_cap) — start it again for the rest.', $cap, 'zero-lingua' ), $cap ),
			'detail'  => '', // not the engine's: nothing was asked of it
		);
	}

	/**
	 * The queue's slice, asked by AiQueue at each slice of a selector job: re-resolved as
	 * whoever queued it, from the job's cursor, so work done meanwhile is not paid twice and a
	 * permission taken away since applies to the job too.
	 *
	 * @param array<string,mixed> $job
	 * @return array<string,mixed>
	 */
	public function refill( array $job ): array {
		$job['hashes'] = array();
		$cap           = isset( $job['cap'] ) && is_numeric( $job['cap'] ) ? (int) $job['cap'] : null;
		$sent          = is_numeric( $job['sent'] ?? null ) ? (int) $job['sent'] : 0;
		if ( null !== $cap && $sent >= $cap ) {
			$job['exhausted'] = true;
			$job['capped']    = true;
			return $job;
		}
		$previous = get_current_user_id();
		$user     = is_numeric( $job['user'] ?? null ) ? (int) $job['user'] : 0;
		if ( $user < 1 || ! get_userdata( $user ) ) {
			$job['exhausted'] = true; // nobody to act as: nothing may be translated
			return $job;
		}
		wp_set_current_user( $user );
		try {
			$selector = is_array( $job['selector'] ?? null ) ? $job['selector'] : array();
			$s        = Selector::fromStored( $selector );
			$lang     = is_scalar( $job['lang'] ?? null ) ? (string) $job['lang'] : '';
			$slice    = array();
			$unit     = null;
			$walk     = $this->walk(
				$s,
				is_array( $job['cursor'] ?? null ) ? $job['cursor'] : null,
				1,
				self::REFILL_SCAN,
				function ( array $candidate ) use ( $s, $lang, $selector, &$slice, &$unit ): bool {
					if ( ! isset( $this->matching( $s, $candidate )[ $lang ] ) ) {
						return false;
					}
					$force = ! empty( $selector['force'] ); // a whole scope re-translated: it spares
					$plan  = $this->translatePlan( $candidate, $lang, $force, $force );
					if ( array() === $plan['todo'] ) {
						return false;
					}
					$slice = $plan['todo'];
					$unit  = $candidate;
					return true;
				}
			);
		} finally {
			wp_set_current_user( $previous );
		}
		$job['cursor']    = $walk['last'];
		$job['exhausted'] = $walk['exhausted'];
		if ( null === $unit ) {
			return $job;
		}
		$hashes = array_keys( $slice );
		if ( null !== $cap && count( $hashes ) > $cap - $sent ) {
			$hashes           = array_slice( $hashes, 0, $cap - $sent );
			$job['exhausted'] = true;
			$job['capped']    = true;
		}
		$first         = $slice[ $hashes[0] ];
		$job['hashes'] = array_values( array_map( 'strval', $hashes ) );
		$job['max']    = $first['max'];
		$job['type']   = $first['type'];
		$job['post']   = 'post' === $unit['kind'] ? (int) $unit['id'] : 0;
		$job['sent']   = $sent + count( $hashes );
		return $job;
	}

	/* ------------------------------------------------------------- lock -- */

	/**
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function lock( $request ) {
		$locked = (bool) $request->get_param( 'locked' );
		try {
			[ $s, $cursor, $fp ] = $this->open( $request, 'lock', array( 'locked' => $locked ) );
		} catch ( SelectorError $e ) {
			return $e->toWpError();
		}
		$dry     = (bool) $request->get_param( 'dry_run' );
		$units   = 0;
		$strings = 0;
		$acted   = 0;
		$refused = array();
		$touched = array();
		$walk    = $this->walk(
			$s,
			$dry ? null : $cursor?->key,
			$dry ? PHP_INT_MAX : self::CHUNK,
			$dry ? self::DRY_SCAN : self::SCAN,
			function ( array $unit ) use ( $s, $locked, $dry, &$units, &$strings, &$acted, &$refused, &$touched ): bool {
				if ( array() === $this->matching( $s, $unit ) ) {
					return false;
				}
				$plan     = $this->lockPlan( $unit, $locked );
				$refused  = array_merge( $refused, $plan['refused'] );
				$strings += count( $plan['allowed'] );
				++$units;
				if ( ! $dry && array() !== $plan['allowed'] ) {
					$acted += $this->tm->sources()->setLocked( $plan['allowed'], $locked );
				}
				$touched[] = $unit;
				return true;
			},
			$dry ? 'lock' : null
		);
		$refused = array_merge( $this->missing( $walk['missing'], $s ), $refused );
		if ( $dry ) {
			return rest_ensure_response( array( 'dry_run' => true, 'units' => $units, 'strings' => $strings ) + Refusal::bounded( $refused ) + array( 'complete' => $walk['exhausted'] ) );
		}
		return rest_ensure_response(
			array(
				'locked'  => $locked,
				'items'   => $this->items( $touched ),
				'refused' => $refused,
				'acted'   => $acted,
			) + $this->continuation( $s, $walk, $fp, '', 0, 'units' )
		);
	}

	/**
	 * What locking one unit would write — /lock-strings' rule, asked per unit: the
	 * approve tier per hash, a composed paragraph and its runs as ONE group (the whole
	 * paragraph or none of it, a tombstone run forgiven through its allowed sentence —
	 * PanelApprovalRoutes::lockSet()), and every other string on its own. Only a string whose
	 * lock would CHANGE can be refused.
	 *
	 * @param array{id:int|string,kind:string,post:int} $unit
	 * @return array{allowed:string[],refused:array<int,array<string,mixed>>}
	 */
	private function lockPlan( array $unit, bool $locked ): array {
		$hashes   = $this->units->hashes( $unit );
		$paragraphs = array();
		if ( Units::isPost( $unit['kind'] ) && Authz::canEditPost( (int) $unit['id'] ) ) {
			foreach ( $this->repaint->composedParagraphs( (int) $unit['id'] ) as $hash => $paragraph ) {
				if ( in_array( (string) $hash, $hashes, true ) ) {
					$paragraphs[ (string) $hash ] = array_values( array_map( 'strval', $paragraph['runs'] ) );
				}
			}
		}
		$all = $hashes;
		foreach ( $paragraphs as $runs ) {
			$all = array_merge( $all, $runs );
		}
		$all     = array_values( array_unique( $all ) );
		$now     = $this->fromPage( 'locked', $unit['kind'], $all ) ?? array_flip( $this->tm->sources()->lockedAmong( $all, '' ) );
		$changes = static fn( string $h ): bool => $locked !== isset( $now[ $h ] );
		$ident   = self::ident( $unit );
		$allowed = array_fill_keys( array_filter( $all, array( $this->authz, 'canApproveHash' ) ), true );

		$out     = array();
		$refused = array();
		$grouped = array();
		foreach ( $paragraphs as $composed => $runs ) {
			$group      = array_values( array_unique( array_merge( array( $composed ), $runs ) ) );
			$grouped   += array_fill_keys( $group, true );
			$denied     = array_values( array_diff( $group, array_keys( $allowed ) ) );
			$tombstones = array_merge( $this->tm->ownership()->tombstoneHashes( $denied ), array_values( array_diff( $denied, array_keys( $this->tm->rows()->sourcesForHashes( $denied ) ) ) ) );
			$verdict    = PanelApprovalRoutes::lockSet( $group, array_intersect_key( $allowed, array_flip( $group ) ), $tombstones, array( $composed => $runs ), true );
			foreach ( $group as $hash ) {
				if ( ! $changes( $hash ) ) {
					continue;
				}
				if ( in_array( $hash, $verdict['allowed'], true ) ) {
					$out[] = $hash;
				} elseif ( in_array( $hash, $verdict['refused'], true ) ) {
					$refused[] = Refusal::make( $hash, 'string', '', 'approve_tier', $ident );
				} else {
					$refused[] = Refusal::make( $hash, 'string', '', 'paragraph_atomic', $ident );
				}
			}
		}
		foreach ( $hashes as $hash ) {
			if ( isset( $grouped[ $hash ] ) || ! $changes( $hash ) ) {
				continue;
			}
			if ( isset( $allowed[ $hash ] ) ) {
				$out[] = $hash;
			} else {
				$refused[] = Refusal::make( $hash, 'string', '', 'approve_tier', $ident );
			}
		}
		return array( 'allowed' => array_values( array_unique( $out ) ), 'refused' => $refused );
	}

	/* ----------------------------------------------------------- counts -- */

	/**
	 * THE RAIL'S NUMBERS — how many units of the set are in each of the panel's words, per language (decision 11,
	 * 2026-09-16).
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function counts( $request ) {
		try {
			$s = Selector::parse( $request->get_param( 'selector' ), $this->units->site() );
			if ( array() !== $s->status ) {
				throw new SelectorError( 'zl_selector_status_not_allowed', __( 'The counts are OF every status — send the selector without `status`.', 'zero-lingua' ) );
			}
		} catch ( SelectorError $e ) {
			return $e->toWpError();
		}
		$units = array();
		// A document's set holds the posts its loops show that owe work: the console lists them
		// as rows (askContextLoops), and the rail counts what the list lists.
		$walk = $this->walk(
			$s,
			null,
			PHP_INT_MAX,
			self::DRY_SCAN,
			static function ( array $unit ) use ( &$units ): bool {
				$units[] = $unit;
				return true;
			},
			null,
			true
		);
		return rest_ensure_response( $this->tally( $s, $units, $walk ) );
	}

	/**
	 * The words of the units a walk handed over, per language — /set/counts' answer, and the
	 * `langs` the approve dry-run carries (092 aprobar): the rail of a person who approves reads
	 * them there, one request and one walk fewer per scope change. Of every status: `$s->status`
	 * is not read. And `texts`: the same units' texts, each once per language (the console's line).
	 *
	 * @param array<int,array{id:int|string,kind:string,key:array<int,int|string>,post:int,media?:bool}> $units
	 * @param array{exhausted:bool,sql:string[]}                                                        $walk
	 * @return array{langs:array<string,array<string,int>>,texts:array<string,array<string,int>>,units:int,complete:bool}
	 */
	private function tally( Selector $s, array $units, array $walk ): array {
		$this->status->primeForPosts( array_values( array_filter( array_column( $units, 'post' ) ) ) );
		$all = array();
		foreach ( $units as $unit ) {
			$all = array_merge( $all, $this->units->hashes( $unit ) );
		}
		$all = array_values( array_unique( $all ) );
		$sql = array_values( array_filter( $walk['sql'] ) );
		if ( array() !== $sql ) {
			$this->status->primeCompletenessForScan( $sql, $all );
		} else {
			$this->status->primeCompleteness( $all );
		}
		$langs = array();
		$texts = array();
		foreach ( $s->langs as $lang ) {
			if ( array() !== $sql ) {
				$this->tm->status()->primeStatusForScan( $sql, $this->hub->searcher()->searchTypes(), $lang );
			} else {
				$this->tm->status()->primeStatus( $all, $lang );
			}
			$langs[ $lang ] = array_fill_keys( Selector::WORDS, 0 );
			$owed           = array();
			foreach ( $units as $unit ) {
				// A cell the unit does not owe is not a cell of work, in any word (0.9).
				if ( null !== $this->units->refusal( $unit, $lang ) ) {
					continue;
				}
				$owed = array_merge( $owed, $this->units->hashes( $unit ) );
				$word = $this->units->status( $unit, $lang )['word'];
				// Nothing to translate (`none`, Hub::word()) is no word of work either.
				if ( isset( $langs[ $lang ][ $word ] ) ) {
					++$langs[ $lang ][ $word ];
				}
			}
			// …and its TEXTS, each once, the rows the bulk acts walk (drop 23-10): the console's line of figures.
			$c               = $this->status->completenessOf( array_values( array_unique( $owed ) ), $lang );
			$texts[ $lang ] = array(
				'not_translated' => max( 0, $c['total'] - $c['translated'] ),
				'needs_review'   => max( 0, $c['translated'] - $c['approved'] ),
				'translated'     => $c['approved'],
				'unread'         => (int) ( $c['unread'] ?? 0 ),   // served, read by nobody: «to approve · live» (L26722)
			);
		}
		$this->tm->status()->forgetPrimedStatus(); // a dry-run goes on after it: nothing it primed outlives the count
		return array( 'langs' => $langs, 'texts' => $texts, 'units' => count( $units ), 'complete' => $walk['exhausted'] );
	}

	/* -------------------------------------------------------------- job -- */

	/**
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 * @return \WP_REST_Response
	 */
	public function job( $request ) {
		$raw_id = $request->get_param( 'id' );
		$id     = is_scalar( $raw_id ) ? (string) $raw_id : '';
		$jobs   = '' === $id ? $this->queue->rows()->jobRows() : null;
		$owner  = current_user_can( 'manage_options' ) ? null : get_current_user_id();
		$out    = null !== $jobs ? array( 'jobs' => $this->queue->selector()->selectorJobs( $jobs, $owner ) ) : $this->queue->selector()->selectorJob( $id, $owner );
		return rest_ensure_response( $out + array( 'queue' => $this->queue->state( false, $jobs ), 'budget' => $this->queue->budget() ) );
	}

	/* ---------------------------------------------------------- helpers -- */

	/**
	 * The selector, its run's cursor and fingerprint. The fingerprint carries the verb,
	 * its flags and the USER: a cursor is one person's run of one action on one set.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 * @param array<string,mixed>                   $extra
	 * @return array{0:Selector,1:?Cursor,2:string}
	 * @throws SelectorError
	 */
	private function open( $request, string $verb, array $extra = array() ): array {
		$s          = Selector::parse( $request->get_param( 'selector' ), $this->units->site() );
		$fp         = $s->fingerprint( $verb, $extra + array( 'user' => get_current_user_id() ) );
		$raw_cursor = $request->get_param( 'cursor' );
		$raw        = is_scalar( $raw_cursor ) ? (string) $raw_cursor : '';
		$cursor     = '' === $raw ? null : Cursor::decode( $raw, $fp, self::secret() );
		return array( $s, $cursor, $fp );
	}

	/**
	 * @param array<int,int|string>|null                                                                     $after
	 * @param callable(array{id:int|string,kind:string,key:array<int,int|string>,post:int,media?:bool}):bool $visit
	 * @param array<int,int|string>|null                                                                     $until
	 * @return array{last:?array<int,int|string>,exhausted:bool,scanned:int,matched:int,missing:array<int,array{id:int|string,kind:string}>,sql:string[]}
	 */
	private function walk( Selector $s, ?array $after, int $max_matched, int $max_scan, callable $visit, ?string $prime = null, bool $shown = false, ?array $until = null ): array {
		return $this->walker()->walk( $this->page, $s, $after, $max_matched, $max_scan, $visit, $prime, $shown, $until );
	}

	/**
	 * @internal
	 * @param array<int,array{id:int|string,kind:string,key:array<int,int|string>,post:int,media?:bool}> $units
	 */
	public function primePage( Selector $s, array $units, string $plan ): void {
		$this->walker()->primePage( $this->page, $s, $units, $plan );
	}

	/**
	 * @param string[] $hashes
	 * @return array<int|string,mixed>|null
	 */
	private function fromPage( string $read, string $kind, array $hashes ): ?array {
		return $this->walker()->fromPage( $this->page, $read, $kind, $hashes );
	}

	/**
	 * @param array{id:int|string,kind:string,post:int} $unit
	 * @return array<string,string>
	 */
	private function matching( Selector $s, array $unit, bool $shown = false ): array {
		return $this->walker()->matching( $s, $unit, $shown );
	}

	/**
	 * @param array{last:?array<int,int|string>,exhausted:bool} $walk
	 * @param array<int,int|string>|null                        $until
	 * @return array{done:bool,remaining:int,remaining_complete:bool,cursor:?string}
	 */
	private function continuation( Selector $s, array $walk, string $fp, string $undo, int $spent, string $unit_of_count, bool $shown = false, ?array $until = null ): array {
		return $this->walker()->continuation( $this->page, $s, $walk, $fp, $undo, $spent, $unit_of_count, self::REMAIN_SCAN, $shown, $until );
	}

	/**
	 * @param array<string,array<string,array<string,mixed>|null>> $rows
	 * @param array<int,array<string,mixed>>                       $units
	 * @return array{token:string,wire:?array<string,mixed>}
	 */
	private function fileUndo( string $token, string $kind, array $rows, array $units ): array {
		return UndoLedger::file( $token, $kind, $rows, array_map( static fn( array $unit ): array => self::ident( $unit ), $units ) );
	}

	/** @return array{token:string,expires_in:int}|null */
	private function undoWire( string $token ): ?array {
		return '' === $token ? null : array( 'token' => $token, 'expires_in' => PanelUndoRoutes::UNDO_TTL );
	}

	/** @param array{id:int|string,kind:string} $unit */
	private function afterWrite( array $unit ): void {
		$this->walker()->afterWrite( $unit );
	}

	/**
	 * @param array<int,array<string,mixed>> $units
	 * @return array<int,array<string,mixed>>
	 */
	private function items( array $units ): array {
		return $this->walker()->items( $units );
	}

	/**
	 * @param array<int,array{id:int|string,kind:string}> $missing
	 * @return array<int,array<string,mixed>>
	 */
	private function missing( array $missing, Selector $s ): array {
		return $this->walker()->missing( $missing, $s );
	}

	/**
	 * @param array<string,mixed> $unit
	 * @return array{id:int|string,kind:string}
	 */
	public static function ident( array $unit ): array {
		return SetWalker::ident( $unit );
	}

	private static function secret(): string {
		return SetWalker::secret();
	}
}
