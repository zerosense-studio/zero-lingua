<?php
/**
 *  GET  /source-rows/tombstones         the rows no page prints any more that carry work
 *  POST /source-rows/tombstones/forget  remove EVERY row that list holds, undoable as one
 *
 * «Remove all» is the list's own set, decided here by the rule that lists it, never from
 * hashes the panel sends (docs/DECISIONS.md «Borrar todo lo listado en limpieza», 13-10).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Core\RequestText;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;
use ZeroLingua\Selector\UndoLedger;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\IdentityRekey;
use ZeroLingua\Translate\ParagraphPieces;

final class TombstoneRoutes {

	/** How many tombstones the list carries at most; `total` says how many there are. */
	public const TOMBSTONES_SHOWN = 100;

	/** Rows per transaction (and per undo chunk) of «remove all»: one chunk stays far below `max_allowed_packet`. */
	public const BATCH = 100;

	/** Seconds one «remove all» request works before it answers `more`; the panel calls again with its token. */
	public const BUDGET = 15;

	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly Extractor $extractor,
		private readonly Authz $authz,
		private readonly Registry $registry
	) {}

	public function routes(): void {
		$ns = 'zero-lingua/v1';
		// Its text is private or deleted copy (the A2 finding of SECURITY-AUDIT-2), so the
		// door is narrower than the one-row removal's: manage_options AND the editor tier.
		register_rest_route(
			$ns,
			'/source-rows/tombstones',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'listTombstones' ),
				'permission_callback' => array( $this, 'canListTombstonesReq' ),
				// The console's tools icon asks only how many (Marco 20-10): no row is read.
				'args'                => array( 'count' => array( 'type' => 'boolean', 'default' => false ) ),
			)
		);
		register_rest_route(
			$ns,
			'/source-rows/tombstones/forget',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'forgetAll' ),
				'permission_callback' => array( $this, 'canListTombstonesReq' ),
				'args'                => array(
					// Ask what it would take, and remove nothing: the confirmation's numbers.
					'dry'  => array( 'type' => 'boolean', 'default' => false ),
					// The run this request continues: its batches file into one undo.
					'undo' => array( 'type' => 'string', 'default' => '' ),
					// Rows an earlier request of the run kept: only ever LEFT OUT, never added.
					'skip' => array( 'type' => 'array', 'default' => array(), 'maxItems' => 10000 ),
				),
			)
		);
	}

	/**
	 * Whether the current caller may read tombstone counts (same gate as GET /source-rows/tombstones).
	 */
	public function canCount(): bool {
		return current_user_can( 'manage_options' ) && $this->authz->canApproveOwnerless();
	}

	/**
	 * Rate-limited tombstone count for `/scopes?bundle=1`: matches GET /source-rows/tombstones?count=1
	 * authz + rate-limit gate and returns null when denied or throttled.
	 *
	 * @return array{total:int,unsettled?:bool}|null
	 */
	public function countForBundle(): ?array {
		if ( ! $this->canCount() || is_wp_error( RateLimit::check( 'write' ) ) ) {
			return null;
		}
		return $this->countSummary();
	}

	/**
	 * Tombstone count payload, matching GET /source-rows/tombstones?count=1.
	 *
	 * @return array{total:int,unsettled?:bool}
	 */
	public function countSummary(): array {
		if ( ! ParagraphPieces::settled() ) {
			return array(
				'total'     => 0,
				'unsettled' => true,
			);
		}
		$paragraphs = new ParagraphPieces( $this->extractor );
		$hashes     = $this->tm->removal()->tombstoneHashesWithWork( $paragraphs->notAPieceSql( 's' ) );
		if ( array() === $hashes ) {
			return array( 'total' => 0 );
		}
		$pieces = $paragraphs->piecesAmong( $hashes );
		if ( null === $pieces ) {
			return array(
				'total'     => 0,
				'unsettled' => true,
			);
		}
		return array( 'total' => count( $hashes ) - count( $pieces ) );
	}

	/**
	 * permission_callback for both routes: `manage_options` AND the editor tier, both asked, and the write
	 * limiter.
	 *
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function canListTombstonesReq( $request ) {
		if ( ! $this->canCount() ) {
			return false;
		}
		return RateLimit::check( 'write' );
	}

	/**
	 * THE ROWS NO PAGE PRINTS ANY MORE THAT CARRY SOMEBODY'S WORK — one line each, newest work
	 * first, each removed by `/source-rows/forget`, or all of them by forgetAll().
	 *
	 * @param \WP_REST_Request $request
	 */
	public function listTombstones( $request ): \WP_REST_Response {
		if ( $request->get_param( 'count' ) ) {
			return rest_ensure_response( $this->countSummary() );
		}
		$work = $this->listed();
		if ( null === $work ) {
			return rest_ensure_response(
				array(
					'items'     => array(),
					'total'     => 0,
					'unsettled' => true,
				)
			);
		}
		// What a person reads about a row, for the rows shown and no other.
		$shown   = array_slice( $work, 0, self::TOMBSTONES_SHOWN, true );
		$hashes  = array_map( 'strval', array_keys( $shown ) );
		$sources = $this->tm->rows()->sourcesForHashes( $hashes );
		$meta    = $this->tm->rows()->translationRowsForHashes( $hashes );
		$aside   = $this->tm->setAside()->setAsideFor( $hashes );
		$items   = array();
		foreach ( $shown as $hash => $at ) {
			$text  = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) ( $sources[ $hash ] ?? '' ) ) ) );
			$short = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 120 ) : substr( $text, 0, 120 );
			$langs = array();
			foreach ( $meta[ $hash ] ?? array() as $code => $m ) {
				$tr   = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) ( $m['text'] ?? '' ) ) ) );
				$tr_s = function_exists( 'mb_substr' ) ? mb_substr( $tr, 0, 140 ) : substr( $tr, 0, 140 );
				$langs[] = array(
					'code'   => (string) $code,
					'served' => TranslationMemory::isApprovedState( (string) ( $m['review'] ?? '' ) ),
					'text'   => $tr_s !== $tr ? $tr_s . '…' : $tr_s,
				);
			}
			$items[] = array(
				'hash'   => (string) $hash,
				'source' => $short !== $text ? $short . '…' : $short,
				'langs'  => $langs,
				'aside'  => count( $aside[ $hash ] ?? array() ),
				'at'     => (string) $at,
			);
		}
		return rest_ensure_response(
			array(
				'items' => $items,
				'total' => count( $work ),
			)
		);
	}

	/**
	 * «REMOVE ALL»: batches of BATCH, each one transaction whose rows are read `FOR UPDATE`, asked again
	 * (decide()), filed into ONE undo run (UndoLedger::fileForget()) and only then removed.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function forgetAll( $request ): \WP_REST_Response {
		global $wpdb;
		wp_raise_memory_limit( 'admin' );
		$start = microtime( true );
		$dry      = (bool) $request->get_param( 'dry' );
		$raw_undo = $request->get_param( 'undo' );
		$token    = is_scalar( $raw_undo ) ? (string) $raw_undo : '';
		$skip  = array_fill_keys( RequestText::params( $request, 'skip' ), true );
		$work  = $this->listed();
		if ( null === $work ) {
			return rest_ensure_response(
				array(
					'forgotten' => 0,
					'guard'     => PanelForgetRoutes::FORGET_UNSETTLED,
					'error'     => __( 'Nothing was removed: the site is still re-reading its pages after an update, and until that finishes it cannot say which paragraphs use these words. Try again once it is done.', 'zero-lingua' ),
				)
			);
		}
		$hashes = array_values( array_filter( array_map( 'strval', array_keys( $work ) ), static fn( string $h ): bool => ! isset( $skip[ $h ] ) ) );
		$out    = array(
			'rows'         => 0,
			'forgotten'    => 0,
			'translations' => 0,
			'served'       => 0,
			'aside'        => 0,
			'kept'         => array(),
		);
		$asked = 0;
		foreach ( array_chunk( $hashes, self::BATCH ) as $batch ) {
			if ( ! $dry && $asked > 0 && microtime( true ) - $start > self::BUDGET ) {
				break;
			}
			$asked      += count( $batch );
			$transaction = ! $dry && false !== $wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows        = $this->tm->removal()->sourceRowsFor( $batch, ! $dry );
			$held        = $this->tm->removal()->heldByPosts( array_keys( $rows ), ! $dry );
			[ 'going' => $going, 'kept' => $kept ] = self::decide( $rows, $held, $this->authz->canApproveOwnerless(), fn( string $lang ): bool => $this->registry->isEnabled( $lang ) );
			$out['kept'] = array_merge( $out['kept'], $kept );
			$out['rows'] += count( $going );
			foreach ( $going as $row ) {
				$out['aside'] += count( $row['aside'] );
				foreach ( $row['translations'] as $tr ) {
					++$out['translations'];
					$out['served'] += TranslationMemory::isApprovedState( (string) $tr['review'] ) ? 1 : 0;
				}
			}
			if ( $dry || array() === $going ) {
				if ( $transaction ) {
					$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
				continue;
			}
			// THE WAY BACK FIRST, and read back: a batch whose undo did not land removes nothing.
			$filed = UndoLedger::fileForget( $token, $going );
			$gone  = '' === $filed ? null : $this->tm->removal()->forgetSourceRows( array_keys( $going ) );
			if ( null === $gone ) {
				if ( $transaction ) {
					$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
				return rest_ensure_response( $this->answer( $out, $token, false ) + array( 'error' => __( 'The database refused the removal, so the last batch was not removed.', 'zero-lingua' ) ) );
			}
			if ( $transaction ) {
				$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			$token             = $filed;
			$out['forgotten'] += $gone;
		}
		if ( ! $dry && $out['aside'] > 0 ) {
			IdentityRekey::refreshSummary( $this->tm ); // the wp-admin notice counts what is set aside
		}
		return rest_ensure_response( $this->answer( $out, $token, $asked < count( $hashes ) ) + array( 'dry' => $dry ) );
	}

	/**
	 * WHICH OF THESE ROWS GO, asked of each as it stands now (pure, pinned without a site).
	 *
	 * @param array<string,array{source:array<string,?string>,translations:array<int,array<string,?string>>,aside:array<int,array{option_name:string,option_value:string}>}> $rows TranslationMemory::sourceRowsFor()
	 * @param string[]                $held      the hashes a post holds now
	 * @param callable(string): bool  $lang_on   is this language enabled
	 * @return array{going:array<string,array{source:array<string,?string>,translations:array<int,array<string,?string>>,aside:array<int,array{option_name:string,option_value:string}>}>,kept:string[]}
	 */
	public static function decide( array $rows, array $held, bool $can_approve_ownerless, callable $lang_on ): array {
		$held  = array_fill_keys( array_map( 'strval', $held ), true );
		$going = array();
		$kept  = array();
		foreach ( $rows as $hash => $row ) {
			$hash = (string) $hash;
			if ( isset( $held[ $hash ] ) || ! empty( $row['source']['is_global'] ) || ( array() === $row['translations'] && array() === $row['aside'] ) ) {
				$kept[] = $hash;
				continue;
			}
			$dependents = array();
			foreach ( array_merge( $row['translations'], $row['aside'] ) as $dependent ) {
				$entry        = isset( $dependent['option_value'] ) ? maybe_unserialize( (string) $dependent['option_value'] ) : $dependent;
				$lang         = (string) ( is_array( $entry ) ? ( $entry['lang'] ?? '' ) : '' );
				$dependents[] = array(
					'review'       => (string) ( is_array( $entry ) ? ( $entry['review'] ?? '' ) : '' ),
					'lang_enabled' => $lang_on( $lang ),
				);
			}
			if ( 'delete' !== PanelForgetRoutes::sourceRowGoes( false, $can_approve_ownerless, $dependents )['action'] ) {
				$kept[] = $hash;
				continue;
			}
			$going[ $hash ] = $row;
		}
		return array(
			'going' => $going,
			'kept'  => $kept,
		);
	}

	/**
	 * THE LIST'S RULE, and «remove all»'s: tombstones with work (tombstonesWithWork()) minus every RUN of a
	 * paragraph some tree still holds (ParagraphPieces) — removing one would put a page back in English.
	 *
	 * @return array<string,string>|null hash => when its work was last written, newest first
	 */
	private function listed(): ?array {
		if ( ! ParagraphPieces::settled() ) {
			return null;
		}
		$paragraphs = new ParagraphPieces( $this->extractor );
		$work       = $this->tm->removal()->tombstonesWithWork( $paragraphs->notAPieceSql( 's' ) );
		if ( array() === $work ) {
			return array();
		}
		$pieces = $paragraphs->piecesAmong( array_keys( $work ) );
		if ( null === $pieces ) {
			return null;
		}
		foreach ( $pieces as $hash ) {
			unset( $work[ $hash ] );
		}
		return $work;
	}

	/**
	 * @param array{rows:int,forgotten:int,translations:int,served:int,aside:int,kept:string[]} $out
	 * @return array<string,mixed>
	 */
	private function answer( array $out, string $token, bool $more ): array {
		return array(
			'rows'         => $out['rows'],
			'forgotten'    => $out['forgotten'],
			'translations' => $out['translations'],
			'served'       => $out['served'],
			'aside'        => $out['aside'],
			'kept'         => count( $out['kept'] ),
			'skip'         => $out['kept'],
			'more'         => $more,
			'undo'         => '' === $token ? null : $token,
			'expires_in'   => PanelUndoRoutes::UNDO_TTL,
		);
	}
}
