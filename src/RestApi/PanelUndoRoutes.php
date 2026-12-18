<?php
/**
 * The bar's undo: /undo/{id}. A class of its own since 0.11 (L26303): PanelRoutes builds it and registers its
 * routes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Admin\Settings;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\TranslationRows;
use ZeroLingua\Store\Gates;

final class PanelUndoRoutes {

	// The undo's window: thirty minutes (Marco, 03-10; five since One Band L, 0.9), the
	// server's safety net under the panel's stack of the last five actions. Seconds rather
	// than MINUTE_IN_SECONDS so the constant needs nothing WordPress defines at runtime.
	// Which batches can be taken back, and with how many rows, is no longer a list here:
	// each verb files its own (Selector\UndoLedger).
	public const UNDO_TTL = 1800;

	public function __construct(
		private readonly Authz $authz,
		private readonly RoutesCollector $routes,
		private readonly Settings $settings,
		private readonly TranslationMemory $tm,
		private readonly PanelRepaint $repaint,
		private readonly PanelForgetRoutes $forget
	) {}

	/* ------------------------------------------------------ the bar's undo == */

	/**
	 * permission_callback for /undo/{id}: the coarse gate only.
	 *
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function canUndoReq( $request ) {
		if ( ! Authz::translator() ) {
			return false;
		}
		return RateLimit::check( 'write' );
	}

	/**
	 * Put the rows back as the snapshot holds them, and drop it. The tier is the action's, per row (publish-tier
	 * wherever an approved row is involved); a row the caller may not restore is counted and left.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function undo( $request ) {
		wp_raise_memory_limit( 'admin' ); // a run, or «remove all», comes back whole in this request
		$raw_id = $request->get_param( 'id' );
		$id     = is_scalar( $raw_id ) ? (string) $raw_id : '';
		$snap   = $this->undoRead( $id );
		if ( ! is_array( $snap ) ) {
			// SAID, not 404'd: the bar has to tell the person their window closed, in
			// the deck's own words, and a status code is not a sentence.
			return rest_ensure_response( array( 'expired' => true, 'restored' => 0, 'refused' => __( 'The undo window closed — what was done stays.', 'zero-lingua' ) ) );
		}
		if ( ( is_numeric( $snap['user'] ?? null ) ? (int) $snap['user'] : 0 ) !== get_current_user_id() ) {
			return new \WP_Error( 'zl_undo_not_yours', __( 'This undo belongs to whoever ran the batch.', 'zero-lingua' ), array( 'status' => 403 ) );
		}
		$kind = is_scalar( $snap['kind'] ?? null ) ? (string) $snap['kind'] : '';
		$lang = is_scalar( $snap['lang'] ?? null ) ? (string) $snap['lang'] : '';

		if ( PanelForgetRoutes::FORGET_KIND === $kind ) {
			// A REMOVAL OF ROWS NOTHING OWNS — see undoForget(). Its tier is the removal's,
			// asked before the snapshot is spent, like the language switch's below.
			if ( ! $this->authz->canApproveOwnerless() ) {
				return new \WP_Error( 'zl_undo_forbidden', __( 'Putting a removed row back needs an editor.', 'zero-lingua' ), array( 'status' => 403 ) );
			}
			$this->undoSpend( $id );
			return $this->forget->undoForget( $snap );
		}

		if ( 'live' === $kind ) {
			if ( ! $this->authz->canApproveOwnerless() ) {
				return new \WP_Error( 'zl_undo_forbidden', __( 'Taking a language offline needs an editor.', 'zero-lingua' ), array( 'status' => 403 ) );
			}
			$this->undoSpend( $id );
			$snapshot = $this->settings->setLanguageLive( $lang, (bool) ( $snap['live'] ?? false ) );
			return rest_ensure_response(
				array(
					'kind'      => 'live',
					'lang'      => $lang,
					'restored'  => isset( $snapshot['refused'] ) || isset( $snapshot['unchanged'] ) ? 0 : 1,
					'refused'   => is_scalar( $snapshot['refused'] ?? null ) ? (string) $snapshot['refused'] : '',
					'languages' => $snapshot['languages'] ?? array(),
				)
			);
		}

		// A SET RUN (Selector\SetRoutes) files its rows PER LANGUAGE, every chunk of the
		// run into the one token; the bar's snapshot is one language. Same restore either
		// way, row by row, at the tier of the action being undone.
		$by_lang  = is_array( $snap['langs_rows'] ?? null )
			? (array) $snap['langs_rows']
			: array( $lang => (array) ( $snap['rows'] ?? array() ) );
		$restored = 0;
		$declined = 0;
		$kept     = 0;
		$registry = new \ZeroLingua\Lang\Registry();
		$uid      = get_current_user_id();
		$invites  = \ZeroLingua\ReviewerInvite\ReviewerInvite::isMagicReviewer( $uid )
			? new \ZeroLingua\ReviewerInvite\ReviewerInvite( $registry )
			: null;
		// A run's undo is a dump of rows put back — a set run's can be hundreds of slot and
		// link rows — so the slot and link gates are forgotten once, after the last one
		// (TranslationMemory::writingInBulk()).
		$this->tm->gates()->writingInBulk(
			function () use ( $by_lang, $kind, $snap, $registry, $uid, $invites, &$restored, &$declined, &$kept ): void {
				foreach ( $by_lang as $row_lang => $rows ) {
					$row_lang = (string) $row_lang;
					$rows     = (array) $rows;
					if ( ! $registry->isEnabled( $row_lang ) || ( null !== $invites && ! $invites->canUserWriteLanguage( $uid, $row_lang ) ) ) {
						$declined += count( $rows );
						continue;
					}
					$now      = $this->tm->rows()->rowsForUndo( array_map( 'strval', array_keys( $rows ) ), $row_lang );
					foreach ( $rows as $key => $was ) {
						// `hash`, or `hash|slot` for a field's own override (UndoLedger::key()), or
						// `hash|link:<n>` for a paragraph link's destination (/link-version).
						[ $hash, $slot ] = \ZeroLingua\Selector\UndoLedger::split( (string) $key );
						$was             = is_array( $was ) ? $was : null;
						$mark            = null === $slot ? null : Gates::linkMark( $slot );
						$cur             = null !== $mark ? $this->tm->gates()->linkRow( $hash, $row_lang, $mark ) : ( null === $slot ? ( $now[ $hash ] ?? null ) : $this->tm->rows()->rowForUndo( $hash, $row_lang, $slot ) );
						if ( TranslationRows::undoPrint( $was ) === TranslationRows::undoPrint( $cur ) ) {
							continue;
						}
						if ( \ZeroLingua\Selector\UndoLedger::changedAfter( $snap, $row_lang, (string) $key, $was, $cur ) ) {
							++$kept;
							continue;
						}
						$publishes = 'approve' === $kind
							|| ( null !== $was && TranslationMemory::isApprovedState( (string) $was['review'] ) )
							|| ( null !== $cur && TranslationMemory::isApprovedState( (string) $cur['review'] ) );
						if ( ! ( $publishes ? $this->authz->canApproveHash( $hash ) : $this->authz->canTranslateHash( $hash ) ) ) {
							++$declined;
							continue;
						}
						if ( null === $was ) {
							$gone = null !== $mark ? $this->tm->gates()->deleteLinkVersion( $hash, $row_lang, $mark ) : $this->tm->writer()->deleteTranslation( $hash, $row_lang, $slot, $cur );
							if ( $gone ) {
								++$restored;
							} elseif ( null !== $cur ) {
								++$kept;
							}
							continue;
						}
						$back = null !== $mark
							? $this->tm->gates()->setLinkVersion( $hash, $row_lang, $mark, (string) $was['text'], (string) $was['review'], (string) $was['origin'] )
							: $this->tm->writer()->setTranslation( $hash, $row_lang, (string) $was['text'], (string) $was['origin'], (string) $was['review'], isset( $was['ai_model'] ) ? (string) $was['ai_model'] : null, $slot, TranslationMemory::WRITE_IF_SAME, $cur );
						if ( null === $back ) {
							++$kept;
							continue;
						}
						if ( ! $back ) {
							continue;
						}
						// setTranslation leaves the lock alone on an existing row and a fresh row
						// is born unlocked, so the lock is put back on its own.
						if ( null === $mark && ( null === $cur || (bool) $cur['locked'] !== (bool) $was['locked'] ) ) {
							$this->tm->writer()->setTranslationLocked( $hash, $row_lang, (bool) $was['locked'], $slot );
						}
						if ( '' !== (string) ( $was['updated_at'] ?? '' ) ) {
							$this->tm->rows()->restamp( $hash, $row_lang, TranslationRows::undoContext( $slot ), (string) $was['updated_at'], null === $mark ? $was : null );
						}
						++$restored;
					}
				}
			}
		);
		$this->undoSpend( $id );

		if ( is_array( $snap['units'] ?? null ) ) {
			// A set run names its units: every post's routes follow its titles back, and
			// every unit repaints — the same rows the run's own answers carried.
			$items = array();
			foreach ( (array) $snap['units'] as $unit ) {
				$unit_id   = $unit['id'] ?? null;
				$unit_kind = (string) ( $unit['kind'] ?? '' );
				if ( null === $unit_id ) {
					continue;
				}
				if ( ! PanelRepaint::isOwnerless( $unit_kind ) ) {
					if ( ! Authz::canEditPost( (int) $unit_id ) ) {
						continue;
					}
					$unit_post = get_post( (int) $unit_id );
					if ( $unit_post ) {
						$this->routes->onSave( (int) $unit_id, $unit_post );
					}
				}
				$items[] = array( 'id' => $unit_id, 'kind' => $unit_kind, 'langs' => $this->repaint->itemLangs( $unit_id, $unit_kind ) );
			}
			return rest_ensure_response(
				array(
					'kind'     => $kind,
					'langs'    => array_keys( $by_lang ),
					'restored' => $restored,
					'declined' => $declined,
					'kept'     => $kept,
					'items'    => $this->repaint->withShowing( $items ),
				)
			);
		}

		// An approval may have changed a slug-defining title; routes follow it back,
		// exactly as /approve rebuilt them on the way there.
		$post_id = is_numeric( $snap['post_id'] ?? null ) ? (int) $snap['post_id'] : 0;
		$items   = array();
		if ( $post_id > 0 && Authz::canEditPost( $post_id ) ) {
			$post = get_post( $post_id );
			if ( $post ) {
				$this->routes->onSave( $post_id, $post );
			}
			$items = $this->repaint->withShowing( $this->repaint->repaint( $post_id ) );
		}

		return rest_ensure_response(
			array(
				'kind'     => $kind,
				'lang'     => $lang,
				'restored' => $restored,
				'declined' => $declined,
				'kept'     => $kept,
				'items'    => $items,
			)
		);
	}

	/**
	 * A snapshot while its window is open, put together; null once it has closed.
	 *
	 * @return array<string,mixed>|null
	 */
	private function undoRead( string $id ): ?array {
		return \ZeroLingua\Selector\UndoLedger::get( $id );
	}

	/** Spend a snapshot: it is gone from the ledger, every row of it. */
	private function undoSpend( string $id ): void {
		\ZeroLingua\Selector\UndoLedger::forget( $id );
	}
}
