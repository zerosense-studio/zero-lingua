<?php
/**
 * REST routes for the panel's «Written language» scope (`/written-language` and its object, only, dismiss,
 * swap, apply, undo, scan, auto).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Admin\DetectAutoNotice;
use ZeroLingua\Admin\LanguageNotice;
use ZeroLingua\Admin\WrittenScope;
use ZeroLingua\Detect\AutoMode;
use ZeroLingua\Detect\RoleSwap;
use ZeroLingua\Detect\Scan;
use ZeroLingua\Detect\SwapPlan;
use ZeroLingua\Security\RateLimit;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\Verdicts;
use ZeroLingua\Store\WriteLog;

final class WrittenRoutes {

	use ValidatesLang;

	/**
	 * The guard that refuses an undo of a run that changed a DIFFERENT object — the capability was checked against
	 * the object the caller named, so the run had better be that object's.
	 */
	public const UNDO_ELSEWHERE = 'zl_undo_elsewhere';

	/**
	 * @param \Closure():Scan|Scan            $scan
	 * @param \Closure():?RoleSwap|RoleSwap|null $swap
	 */
	public function __construct(
		private readonly WrittenScope $scope,
		private readonly LanguageNotice $notice,
		private readonly Verdicts $verdicts,
		private readonly \Closure|Scan $scan,
		private readonly WriteLog $log,
		private readonly \Closure|RoleSwap|null $swap = null
	) {}

	private function scanObj(): Scan {
		return $this->scan instanceof \Closure ? ( $this->scan )() : $this->scan;
	}

	private function swapObj(): ?RoleSwap {
		return $this->swap instanceof \Closure ? ( $this->swap )() : $this->swap;
	}

	public function routes(): void {
		$ns = 'zero-lingua/v1';
		// Reading the scope is the same tier as reading any other list the panel paints.
		$can_read = static fn(): bool => current_user_can( 'edit_posts' );
		$object   = array(
			'kind' => array( 'type' => 'string', 'default' => PostAbsent::POST, 'enum' => array( PostAbsent::POST, PostAbsent::TERM ) ),
			'id'   => array( 'required' => true, 'type' => 'integer' ),
		);
		// Where the caller was standing, so a mutator answers with the same page. `lang` is
		// NOT validated: a chip may name a language the site lacks; it only filters, and
		// sanitizeCode() strips it. `only_lang` (what gets written) is validated.
		$page = array(
			'lang'   => array( 'type' => 'string', 'default' => '' ),
			'offset' => array( 'type' => 'integer', 'default' => 0 ),
		);

		register_rest_route(
			$ns,
			'/written-language',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'read' ),
				'permission_callback' => $can_read,
				'args'                => $page,
			)
		);

		register_rest_route(
			$ns,
			'/written-language/object',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'object' ),
				'permission_callback' => array( $this, 'canActReq' ),
				'args'                => $object,
			)
		);

		register_rest_route(
			$ns,
			'/written-language/only',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'only' ),
				'permission_callback' => array( $this, 'canActReq' ),
				'args'                => $object + $page + array(
					'only_lang' => array( 'required' => true, 'type' => 'string', 'validate_callback' => array( $this, 'validateLang' ) ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/written-language/dismiss',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'dismiss' ),
				'permission_callback' => array( $this, 'canActReq' ),
				'args'                => $object + $page,
			)
		);

		// A plan is built here (every text the object owns, read through every writer), so this
		// one is throttled like the panel's other write routes.
		register_rest_route(
			$ns,
			'/written-language/swap',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'swap' ),
				'permission_callback' => array( $this, 'canWriteReq' ),
				'args'                => $object,
			)
		);

		register_rest_route(
			$ns,
			'/written-language/apply',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'apply' ),
				'permission_callback' => array( $this, 'canWriteReq' ),
				'args'                => $object + $page,
			)
		);

		register_rest_route(
			$ns,
			'/written-language/undo',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'undo' ),
				'permission_callback' => array( $this, 'canWriteReq' ),
				'args'                => $object + $page + array(
					'run' => array( 'required' => true, 'type' => 'string' ),
				),
			)
		);

		// A scan reads every post and term of the site: site-wide work, site-wide capability,
		// the same one Admin\DetectAutoNotice's «Show me which pages» asks for.
		register_rest_route(
			$ns,
			'/written-language/scan',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'startScan' ),
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'args'                => $page,
			)
		);

		// The automatic mode switches content for the whole site: the site-wide capability, the
		// one the notice's «Turn on automatic mode» asks.
		register_rest_route(
			$ns,
			'/written-language/auto',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'auto' ),
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'args'                => $page + array(
					'on' => array( 'required' => true, 'type' => 'boolean' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------ the guards == */

	/**
	 * The capability core's own edit screen asks for THIS object — never a blanket
	 * `manage_options`: an editor who may edit a product may say which language it is in.
	 *
	 * @param \WP_REST_Request<array{id?:int|string,kind?:string}> $request
	 */
	public function canActReq( $request ): bool {
		return LanguageNotice::may( self::kindOf( $request ), (int) $request->get_param( 'id' ) );
	}

	/**
	 * The same capability, plus the panel's write budget: these three build a plan, write a
	 * document or put one back.
	 *
	 * @param \WP_REST_Request<array{id?:int|string,kind?:string}> $request
	 * @return true|\WP_Error|false
	 */
	public function canWriteReq( $request ) {
		if ( ! $this->canActReq( $request ) ) {
			return false;
		}
		return RateLimit::check( 'write' );
	}

	/* ------------------------------------------------------------ the answers == */

	/** @param \WP_REST_Request $request */
	public function read( $request ): \WP_REST_Response {
		return rest_ensure_response( $this->page( $request ) );
	}

	/** @param \WP_REST_Request $request */
	public function object( $request ): \WP_REST_Response {
		return rest_ensure_response( $this->scope->object( self::kindOf( $request ), self::num( $request->get_param( 'id' ) ) ) );
	}

	/**
	 * «Publish it only in ‹L›»: the object exists only there and is written in it. The notice's
	 * own door, so the panel and the post box write the same two metas.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function only( $request ): \WP_REST_Response {
		return $this->done(
			$request,
			$this->notice->handle(
				LanguageNotice::ONLY,
				self::kindOf( $request ),
				self::num( $request->get_param( 'id' ) ),
				array( 'lang' => self::str( $request->get_param( 'only_lang' ) ) )
			)
		);
	}

	/**
	 * «It is in ‹D›»: this fingerprint and this language are dismissed, and nothing says it again until the text
	 * changes.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function dismiss( $request ): \WP_REST_Response {
		$kind = self::kindOf( $request );
		$id   = self::num( $request->get_param( 'id' ) );
		$row  = $this->verdicts->get( $kind, $id );
		if ( null === $row || '' === $row['detected'] || '' === $row['fingerprint'] ) {
			return $this->done( $request, __( 'That notice is not there any more.', 'zero-lingua' ) );
		}
		return $this->done(
			$request,
			$this->notice->handle(
				LanguageNotice::DISMISS,
				$kind,
				$id,
				array(
					'fingerprint' => (string) $row['fingerprint'],
					'detected'    => (string) $row['detected'],
				)
			)
		);
	}

	/**
	 * «Switch to ‹D›…»: the click goes to `zero_lingua/role_swap_requested`, which KEEPS a
	 * proposal and applies nothing — and then the proposal is read back and shown, so a person
	 * sees the units and what each text would become before anything is written.
	 *
	 * The language is the verdict's, not the client's: it is what the row was painted from.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function swap( $request ): \WP_REST_Response {
		$kind    = self::kindOf( $request );
		$id      = self::num( $request->get_param( 'id' ) );
		$refusal = $this->notice->handle( LanguageNotice::SWAP, $kind, $id, array( 'lang' => $this->scope->languageOf( $kind, $id ) ) );
		$object  = $this->scope->object( $kind, $id );
		return rest_ensure_response( null === $refusal ? $object : array( 'error' => $refusal ) + $object );
	}

	/**
	 * APPLY THE KEPT PROPOSAL — through Detect\RoleSwap, which is the swap's own command and the only thing in
	 * this plugin that writes a canonical document.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function apply( $request ): \WP_REST_Response {
		$kind = self::kindOf( $request );
		$id   = self::num( $request->get_param( 'id' ) );
		$swap = $this->swapObj();
		if ( null === $swap ) {
			return $this->done( $request, __( 'Switching languages is not available for this content.', 'zero-lingua' ) );
		}
		$plan = SwapPlan::proposal( $kind, $id );
		if ( null === $plan ) {
			return $this->done( $request, __( 'There is nothing proposed for this content any more — its text changed. Ask for the switch again.', 'zero-lingua' ) );
		}
		if ( empty( $plan['complete'] ) ) {
			return $this->done( $request, __( 'Some texts still have no text in your main language. Write them first.', 'zero-lingua' ) );
		}
		$result = $swap->apply( $plan );
		return $this->done( $request, $result['ok'] ? null : (string) $result['why'] );
	}

	/**
	 * UNDO ONE RUN of «Done without you».
	 *
	 * @param \WP_REST_Request $request
	 */
	public function undo( $request ): \WP_REST_Response {
		$kind = self::kindOf( $request );
		$id   = self::num( $request->get_param( 'id' ) );
		$run  = strtolower( trim( self::str( $request->get_param( 'run' ) ) ) );
		$swap = $this->swapObj();
		if ( null === $swap || 1 !== preg_match( '/^[a-f0-9]{12}$/', $run ) ) {
			return $this->done( $request, __( 'That run is not there any more.', 'zero-lingua' ) );
		}
		if ( ! $this->runIsOf( $run, $kind, $id ) ) {
			return $this->done( $request, __( 'That run did not change this content.', 'zero-lingua' ), self::UNDO_ELSEWHERE );
		}
		$result = $swap->undo( $run );
		return $this->done( $request, $result['ok'] ? null : (string) $result['why'] );
	}

	/**
	 * The scan of existing content: the owner starts it and the runner drains it in batches, on admin_init for an
	 * administrator and from WP-cron for nobody.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function startScan( $request ): \WP_REST_Response {
		$scan = $this->scanObj();
		if ( ! $scan->running() ) {
			$scan->start();
		}
		return $this->done( $request, null );
	}

	/**
	 * The detector's automatic mode, on or off (off by default).
	 *
	 * @param \WP_REST_Request $request
	 */
	public function auto( $request ): \WP_REST_Response {
		$on = (bool) $request->get_param( 'on' );
		AutoMode::set( $on );
		DetectAutoNotice::answered( $on );
		return $this->done( $request, null );
	}

	/* ------------------------------------------------------------- the shapes == */

	/**
	 * Is this run the one that changed this object? Read from the log's own `fingerprint`
	 * entry, which is what Detect\RoleSwap::undo() reads to decide the same thing.
	 */
	private function runIsOf( string $run, string $kind, int $id ): bool {
		foreach ( $this->log->entries( $run, 200 ) as $entry ) {
			if ( RoleSwap::STEP !== $entry['step'] || 'fingerprint' !== $entry['target'] ) {
				continue;
			}
			$parts = explode( '|', (string) $entry['ref'], 2 );
			$was   = isset( $parts[1] ) ? array( PostAbsent::TERM === $parts[0] ? PostAbsent::TERM : PostAbsent::POST, (int) $parts[1] ) : array( PostAbsent::POST, (int) $parts[0] );
			return $was === array( $kind, $id );
		}
		return false;
	}

	/**
	 * What a mutator answers: the refusal (in the words every other surface uses) and the scope
	 * repainted from the database, never from what the client hoped happened.
	 *
	 * @param \WP_REST_Request $request
	 */
	private function done( $request, ?string $refusal, string $guard = '' ): \WP_REST_Response {
		$answer = $this->page( $request );
		return rest_ensure_response( null === $refusal ? $answer : array( 'error' => $refusal, 'guard' => $guard ) + $answer );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return array<string,mixed>
	 */
	private function page( $request ): array {
		return $this->scope->snapshot(
			self::str( $request->get_param( 'lang' ) ),
			max( 0, self::num( $request->get_param( 'offset' ) ) ),
			WrittenScope::PER_PAGE
		);
	}

	/** @param \WP_REST_Request $request */
	private static function kindOf( $request ): string {
		return PostAbsent::TERM === self::str( $request->get_param( 'kind' ) ) ? PostAbsent::TERM : PostAbsent::POST;
	}

	private static function str( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function num( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}
}
