<?php
/**
 * Saving: /save-translations, /link-version, /set-aside/discard. A class of its own since 0.11 (L26303):
 * PanelRoutes builds it and registers its routes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Core\RequestText;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Seam\Identity;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\TranslationRows;
use ZeroLingua\Store\Gates;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\IdentityRekey;
use ZeroLingua\Translate\InlineHtml;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Translate\Status;
use ZeroLingua\Translate\TranslationWrite;

final class PanelSaveRoutes {

	/**
	 * Param key carrying the permission callback's skeleton+hash pairs (by entry index) into the save handler;
	 * always overwritten by the callback, so a client value never survives.
	 */
	public const SRC_SKELETON_PARAM = 'src_skeletons';

	public function __construct(
		private readonly Authz $authz,
		private readonly Hasher $hasher,
		private readonly Registry $registry,
		private readonly Status $status,
		private readonly TranslationMemory $tm,
		private readonly PanelRepaint $repaint,
		private readonly PanelRows $rows
	) {}

	/**
	 * Set or clear a paragraph link's destination for one language (/link-version).
	 *
	 * @param \WP_REST_Request $request
	 */
	public function linkVersion( $request ): \WP_REST_Response {
		$hash   = self::str( $request->get_param( 'hash' ) );
		$lang   = sanitize_key( self::str( $request->get_param( 'lang' ) ) );
		$mark   = self::num( $request->get_param( 'mark' ) );
		$url    = trim( self::str( $request->get_param( 'url' ) ) );
		$clear  = (bool) $request->get_param( 'clear' );
		$source = $this->tm->rows()->sourcesForHashes( array( $hash ) )[ $hash ] ?? null;
		$answer = static fn( ?string $refused, bool $saved = false, bool $cleared = false, ?array $link = null, ?array $undo = null ): \WP_REST_Response => rest_ensure_response(
			array(
				'saved'   => $saved,
				'cleared' => $cleared,
				'refused' => $refused,
				'link'    => $link,
				'undo'    => $undo,
			)
		);
		if ( null !== $source && null === InlineHtml::linkOfMark( (string) $source, $mark ) ) {
			return $answer( 'not_a_link' );
		}
		$prior       = null === $source ? null : $this->tm->gates()->linkRow( $hash, $lang, $mark );
		$prev_review = null === $prior ? '' : (string) $prior['review'];
		$decision    = TranslationWrite::decide(
			array(
				'lang_enabled'        => '' !== $lang && $this->registry->isEnabled( $lang ),
				'text'                => $clear ? '' : $url,
				'clear'               => $clear,
				'by_hash'             => true,
				'source_known'        => null !== $source,
				'placeholder_parity'  => true,
				// A destination is a MACHINE value by definition, so the destination guard
				// applies — with the serve path's own, stricter answer as its verdict.
				'source_is_machine'   => true,
				'text_is_destination' => Resolver::isServableLinkVersion( $url ),
				'template_survives'   => true,
			),
			array( 'prev_review' => $prev_review ),
			array(
				'can_approve' => null !== $source && $this->authz->canApproveHash( $hash ),
				'want_draft'  => 'draft' === sanitize_key( self::str( $request->get_param( 'review' ) ) ),
			)
		);
		if ( 'refuse' === $decision['action'] ) {
			return $answer( (string) $decision['guard'] );
		}
		$cleared = false;
		$wrote   = false;
		if ( 'delete' === $decision['action'] ) {
			$cleared = $this->tm->gates()->deleteLinkVersion( $hash, $lang, $mark );
		} elseif ( null === $prior || trim( $prior['text'] ) !== $url || $prior['review'] !== $decision['review'] ) {
			$wrote = $this->tm->gates()->setLinkVersion( $hash, $lang, $mark, $url, (string) $decision['review'] );
			if ( ! $wrote ) {
				return $answer( 'write_failed' ); // the database declined: never reported as saved
			}
		}
		if ( 'delete' === $decision['action'] && ! $cleared ) {
			return $answer( 'nothing_to_clear' ); // the row went between the read and the delete
		}
		// THE WAY BACK, filed inside the verb like every other (UndoLedger): a set and a
		// clear alike, keyed `hash|link:<n>` (PanelUndoRoutes::undo reads the prefix). The same
		// destination saved again changes nothing and files nothing.
		$undo = ( $wrote || $cleared )
			? \ZeroLingua\Selector\UndoLedger::file( '', 'link', array( $lang => array( \ZeroLingua\Selector\UndoLedger::key( $hash, Gates::linkContext( $mark ) ) => $prior ) ) )['wire']
			: null;
		$saved = 'save' === $decision['action'];
		return $answer( null, $saved, $cleared, $this->linkNow( $hash, (string) $source, $lang, $mark ), $undo );
	}

	/**
	 * The mark's `inline.links` entry as the store holds it NOW — the answer of
	 * /link-version, built by the same code item-strings uses.
	 *
	 * @return array{mark:int,source:string,served:string,version:?string,review:?string}|null
	 */
	private function linkNow( string $hash, string $source, string $lang, int $mark ): ?array {
		$string = array(
			'hash'   => $hash,
			'inline' => $this->rows->inlineShape( $source ),
			'locked' => $this->tm->sources()->isLocked( $hash, $lang ),
		);
		$enriched = $this->rows->withServedHrefs( array( $string ), $lang );
		$inline   = is_array( $enriched[0]['inline'] ?? null ) ? $enriched[0]['inline'] : array();
		$links    = is_array( $inline['links'] ?? null ) ? $inline['links'] : array();
		foreach ( $links as $link ) {
			if ( is_array( $link ) && self::num( $link['mark'] ?? 0 ) === $mark ) {
				return array(
					'mark'    => self::num( $link['mark'] ?? 0 ),
					'source'  => self::str( $link['source'] ?? '' ),
					'served'  => self::str( $link['served'] ?? '' ),
					'version' => isset( $link['version'] ) && is_scalar( $link['version'] ) ? (string) $link['version'] : null,
					'review'  => isset( $link['review'] ) && is_scalar( $link['review'] ) ? (string) $link['review'] : null,
				);
			}
		}
		return null;
	}

	/**
	 * /link-version's gate: the tier of /save-translations for one by-hash entry — edit_posts, the write budget,
	 * the per-hash translate right, and, when the caller names the post it is on, that the row belongs to it.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 * @return bool|\WP_Error
	 */
	public function canLinkVersionReq( $request ) {
		if ( ! Authz::translator() ) {
			return false;
		}
		$limited = RateLimit::check( 'write' );
		if ( true !== $limited ) {
			return $limited;
		}
		$hash    = RequestText::param( $request, 'hash' );
		$post_id = self::num( $request->get_param( 'post_id' ) );
		if ( $post_id > 0 && ( ! Authz::canEditPost( $post_id ) || ! in_array( $hash, $this->repaint->contextHashes( $post_id ), true ) ) ) {
			return false;
		}
		return $this->authz->canTranslateHash( $hash );
	}

	/**
	 * The executor of the manual-translation write: policy lives in Translate\TranslationWrite; this resolves each
	 * entry's row and prior state, pre-answers the rights, applies the Decision and reports what happened.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 */
	public function saveTranslations( $request ): \WP_REST_Response {
		$default_lang = sanitize_key( self::str( $request->get_param( 'lang' ) ) );
		$entries      = (array) $request->get_param( 'entries' );
		// Skeleton+hash pairs the permission callback already computed (hashed once per
		// request); safe because the callback overwrites this param unconditionally.
		$carried = $request->get_param( self::SRC_SKELETON_PARAM );
		$carried = is_array( $carried ) ? $carried : array();
		$saved   = 0;
		$skipped = 0;
		$cleared = 0;
		/**
		 * Which entries were refused, by request index (a refusal may precede any hash, and
		 * a hash may appear twice), so the canvas does not adopt a refused edit as saved.
		 *
		 * @var int[]
		 */
		$skipped_at = array();
		/**
		 * WHICH saved entries this write LOCKED, by index — the automatic «hand» lock (TranslationWrite::textChanged).
		 *
		 * @var int[]
		 */
		$locked_at = array();
		/** @var array<int,string> index => the text a refused `seen` entry's row holds now (L25339). */
		$changed = array();
		/**
		 * WHICH saved entries CONSUMED a set-aside text, by index — an entry that named one (`set_aside`: the id the
		 * panel's «use this» carries) and landed with that text.
		 *
		 * @var int[]
		 */
		$set_aside_at = array();
		/** @var array<int,string> index => the state a «still fits» entry landed in (unread AI stays `auto`) */
		$kept_at = array();
		/** @var array<int,string> the guard (TranslationWrite::GUARD_*) behind each refused entry */
		$skipped_why = array();
		// A person writes through this route; an agent through its MCP twin (this handler
		// behind /mcp/), and its text is a MACHINE's: never locks, stored as `ai` with
		// MODEL_MCP. The ROUTE decides, not the credential.
		$by_person = ! str_contains( strtolower( (string) $request->get_route() ), '/mcp/' );

		$any_draft   = false;
		$last_origin = 'human';
		// A deliberate "keep this out of sight for now", not a permission: it only
		// ever lowers what this caller would otherwise have written.
		$want_draft  = ( 'draft' === sanitize_key( self::str( $request->get_param( 'review' ) ) ) );
		$unpublished = 0;
		/** @var array<string,true> languages this batch actually wrote to. */
		$wrote_langs = array();
		// «CLEAR ALL» IS UNDOABLE FROM ITS OWN ANSWER (decision 12, 2026-09-16): every row
		// this request removes is photographed right before it goes, and the answer
		// carries the token — no `/undo-snapshot` asked beforehand, no row limit.
		/** @var array<string,array<string,array<string,mixed>|null>> lang => key => row */
		$cleared_rows = array();

		$media      = new MediaLibrary();
		$bh         = array_values( array_unique( array_filter( array_map( static fn( $e ): string => is_array( $e ) && ! empty( $e['hash'] ) ? self::str( $e['hash'] ) : '', $entries ) ) ) );
		$primed_src = count( $bh ) > 1 ? $this->tm->sources()->primeSourceRows( $bh ) : array();
		$batch_rows = count( $bh ) > 1 ? $this->tm->rows()->translationRowsForHashes( $bh ) : array();
		$dirty_rows = array();
		if ( count( $bh ) > 1 ) {
			$this->authz->primeApproval( $bh );
		}
		try {
		foreach ( $entries as $idx => $entry ) {
			$idx     = (int) $idx;
			$entry   = is_array( $entry ) ? $entry : array();
			$edges   = $by_person && ! empty( $entry['edges'] );
			$raw_txt = self::str( $entry['text'] ?? '' );
			$text    = $edges ? $raw_txt : trim( $raw_txt ); // a composed piece keeps its edges (Marks::split)
			$lang    = ! empty( $entry['lang'] ) ? sanitize_key( self::str( $entry['lang'] ) ) : $default_lang;
			$clear   = ! empty( $entry['clear'] );
			$by_hash = ! empty( $entry['hash'] );
			// The SLOT this entry addresses, or null for the default translation. Only on a
			// BY-HASH entry; refuse a slot too long for Gates::slotContext() so it never falls back to ''.
			$slot    = ( $by_hash && isset( $entry['slot'] ) ) ? RequestText::slot( $entry['slot'] ) : null;
			if ( null !== $slot && '' !== trim( $slot ) && ( '' === Gates::slotContext( $slot ) || ! Authz::canEditSlot( $slot ) ) ) {
				++$skipped;
				$skipped_at[]        = $idx;
				$skipped_why[ $idx ] = 'invalid_slot';
				continue;
			}
			$lang_ok = '' !== $lang && $this->registry->isEnabled( $lang );
			// Whether the entry gets as far as naming a row at all. Mirrors the
			// policy's first guard so that an entry refused outright leaves no
			// trace — the by-source branch below REGISTERS a source row, and an
			// entry with a disabled language must not.
			$addressable = $lang_ok && ( '' !== $text || $clear );

			// Resolve the row this entry addresses: by known hash, or by hashing the literal
			// source (which registers it, so a draft has a row). A clear is by hash only.
			$hash         = '';
			$src_skeleton = null;
			if ( $addressable && $by_hash ) {
				$hash         = self::str( $entry['hash'] );
				$src_skeleton = array() !== $primed_src
					? $this->tm->sources()->primedSource( $hash )
					: ( $this->tm->rows()->sourcesForHashes( array( $hash ) )[ $hash ] ?? null );
			} elseif ( $addressable && ! $clear ) {
				$source = trim( self::str( $entry['source'] ?? '' ) );
				if ( '' !== $source ) {
					$c = $carried[ $idx ] ?? null;
					if ( is_array( $c ) && isset( $c['hash'], $c['skeleton'] ) ) {
						$hash         = (string) $c['hash'];
						$src_skeleton = (string) $c['skeleton'];
					} else {
						// No carried value (a direct invocation that skipped the
						// permission callback): compute here, same inputs, same row.
						[ $src_skeleton ] = $this->hasher->skeleton( $source );
						$hash             = $this->hasher->hash( $src_skeleton );
					}
					$this->tm->sources()->upsertSource( $hash, $src_skeleton, false, Producer::POST );
				}
			}
			$source_known = null !== $src_skeleton;

			// Bind both the decision and the conditional write to the snapshot checked against seen.
			$check = $addressable && $by_hash && $source_known && is_string( $entry['seen'] ?? null )
				? $this->rows->seenCheck( $hash, $lang, (string) $slot, $entry['seen'], true ) : null;
			$now         = $check['changed'] ?? null;
			$expected    = $check['row'] ?? null;
			$use_batch   = array() !== $primed_src && null === $check && $addressable && $source_known
				&& ( null === $slot || '' === $slot ) && ! isset( $dirty_rows[ $hash . "\0" . $lang ] );
			$br          = $use_batch ? ( $batch_rows[ $hash ][ $lang ] ?? null ) : null;
			$prior       = $use_batch
				? ( null === $br ? null : array( 'review' => $br['review'], 'origin' => $br['origin'], 'model' => $br['ai_model'] ?? '' ) )
				: ( null === $check && $addressable && $source_known
					? ( $this->tm->rows()->translationMetaFor( $hash, (string) $slot )[ $lang ] ?? null ) : null );
			$prev_review = $expected['review'] ?? $prior['review'] ?? '';
			$prev_origin = $expected['origin'] ?? $prior['origin'] ?? '';
			$prev_model  = $expected['ai_model'] ?? $prior['model'] ?? null;
			// The overwrite's rights, asked only for text writes and removals of a live
			// row (cheap bulk clears of drafts). «Live» is isApprovedState(), so an
			// auto-approved row is protected and removable like an approved one.
			$can_approve = $source_known
				&& ( ! $clear || TranslationMemory::isApprovedState( $prev_review ) )
				&& $this->authz->canApproveHash( $hash );

			[ $text_skeleton ] = $this->hasher->skeleton( $text, array( TranslationWrite::class, 'literal' ) );
			// The marks the person removed (`cleared: [n, …]`): only then does the structure
			// clamp accept a translation that OMITS source tags. Per row and explicit; the
			// MCP twin strips it.
			// «Still fits» writes the prev row, admitted under the subset rule (PreviousText::carry).
			$keeps       = $by_person && $by_hash && ( null === $slot || '' === $slot ) && ! empty( $entry['kept'] );
			$has_cleared = false;
			foreach ( is_array( $entry['cleared'] ?? null ) ? $entry['cleared'] : array() as $n ) {
				if ( self::num( $n ) > 0 ) {
					$has_cleared = true;
					break;
				}
			}
			$subset = $keeps || $has_cleared;
			$verdicts = TranslationWrite::verdicts( (string) $src_skeleton, $text_skeleton, $subset );
			if ( $source_known && ! $clear && $media->isImageSource( (string) $src_skeleton ) ) {
				$verdicts['source_is_machine']   = true;
				$verdicts['text_is_destination'] = 1 === preg_match( '#^https?://[^\s\x00-\x1f\x7f"<>]+$#i', trim( $text ) );
			}
			$decision = TranslationWrite::decide(
				array(
					'lang_enabled'        => $lang_ok,
					'text'                => $text,
					'clear'               => $clear,
					'by_hash'             => $by_hash,
					'source_known'        => $source_known,
					'seen_holds'          => null === $now,
				)
				+ $verdicts,
				// «Lock» keeps a person's translation from the AI, and an agent is AI (0.13): as translate_set.
				array( 'prev_review' => $prev_review, 'locked' => ! $by_person && $source_known && ( $use_batch ? (bool) ( $br['locked'] ?? false ) : $this->tm->rows()->isTranslationLocked( $hash, $lang, $slot ) ) ),
				array(
					'can_approve'   => $can_approve,
					'want_draft'    => $want_draft,
					'agent'         => ! $by_person,
					'serves_unread' => ! $by_person && $can_approve && $this->servesUnread( $hash ),
				)
			);

			if ( 'refuse' === $decision['action'] ) {
				++$skipped;
				$skipped_at[]        = $idx;
				$skipped_why[ $idx ] = $decision['guard'];
				if ( null !== $now ) {
					$changed[ $idx ] = $now;
				}
				continue;
			}
			if ( 'delete' === $decision['action'] ) {
				$before = null !== $check ? $expected : ( $use_batch
					? ( null === $br ? null : array( 'text' => $br['text'], 'origin' => $br['origin'], 'review' => $br['review'], 'locked' => $br['locked'], 'ai_model' => $br['ai_model'], 'updated_at' => $br['updatedAt'] ) )
					: $this->tm->rows()->rowForUndo( $hash, $lang, $slot ) );
				// The store may still decline (the row vanished mid-request); a
				// removal that did not happen is a refusal, exactly as before.
				if ( ( null !== $check && null === $expected ) || ! $this->tm->writer()->deleteTranslation( $hash, $lang, $slot, $expected ) ) {
					++$skipped;
					$skipped_at[] = $idx;
					continue;
				}
				++$cleared;
				$dirty_rows[ $hash . "\0" . $lang ] = true;
				$wrote_langs[ $lang ] = true;
				$cleared_rows[ $lang ][ \ZeroLingua\Selector\UndoLedger::key( $hash, $slot ) ] ??= $before;
				continue;
			}

			// «STILL FITS» (DECISIONS L26977): the previous text's translation, kept as this text's own with its
			// origin and state, no hand lock. A person's only; `seen` when the text has its own row by now or the
			// previous one is no longer the text the guards judged.
			if ( $keeps ) {
				$kept = $this->tm->writer()->keepPrevious( $hash, $lang, (string) $decision['review'], $text );
				if ( null === $kept ) {
					++$skipped;
					$skipped_at[]        = $idx;
					$skipped_why[ $idx ] = TranslationWrite::GUARD_SEEN;
					continue;
				}
				$any_draft            = $any_draft || ! TranslationMemory::isApprovedState( $kept['review'] );
				$last_origin          = $kept['origin'];
				$kept_at[ $idx ]                    = $kept['review'];
				$dirty_rows[ $hash . "\0" . $lang ] = true;
				$wrote_langs[ $lang ]               = true;
				++$saved;
				continue;
			}
			$existing = $expected['text'] ?? null;
			if ( null === $check ) {
				$existing = $use_batch
					? ( $br['text'] ?? null )
					: ( null === $slot || '' === $slot
						? ( $this->tm->rows()->translationsFor( $hash )[ $lang ] ?? null )
						: ( $this->tm->rows()->slotTranslationsFor( $hash, (string) $slot )[ $lang ] ?? null ) );
			}
			// An agent's text a reader would call the same (folded, textChanged()) writes nothing: not
			// the text, the origin nor the state, whatever that state is (Marco, 14-11).
			if ( ! $by_person && null !== $existing && ! TranslationWrite::textChanged( $existing, $text_skeleton ) ) {
				$any_draft   = $any_draft || ! TranslationMemory::isApprovedState( $prev_review );
				$last_origin = $prev_origin;
				++$saved;
				continue;
			}
			// The same signal decides origin and lock (Marco, 2026-09-16): an MCP write is
			// a machine's (`ai`, MODEL_MCP), loses collisions to a person, never locks.
			$origin   = TranslationWrite::originFor( $existing, $prev_origin, $text_skeleton, $by_person );
			// The model travels with the origin, decided by the same reading of «nothing
			// was rewritten»: a save that keeps the origin keeps the model, this write
			// stamps MODEL_MCP when it is the agent's, and a person's write has none.
			$model    = TranslationWrite::modelFor( $existing, $prev_origin, $prev_model, $text_skeleton, $by_person );
			$when = null === $check ? TranslationMemory::WRITE_ALWAYS : TranslationMemory::WRITE_IF_SAME;
			// The slot rides to the store, which turns it into the row's `context`. A
			// null slot writes the default row exactly as before — this is the whole of
			// what changes for every caller that does not name one.
			// …and a save that changes nothing lands without a write (no «last change», no history).
			if ( TranslationWrite::changesNothing( $existing, $prev_origin, $text_skeleton, $prev_review, (string) $decision['review'] )
				|| $this->tm->writer()->setTranslation( $hash, $lang, $text_skeleton, $origin, (string) $decision['review'], $model, $slot, $when, $expected, $edges ) ) {
				$any_draft = $any_draft || ! TranslationMemory::isApprovedState( (string) $decision['review'] );
				// Only a draft that landed can replace the previous served text (L26423).
				if ( $decision['unpublishes'] && ! $by_person && null !== $existing && ( null === $slot || '' === $slot ) ) {
					$this->tm->writer()->setPrevious( $hash, $lang, $existing, $prev_origin, $prev_model, $prev_review );
				} elseif ( $decision['unpublishes'] ) {
					++$unpublished;
				}
				$last_origin                        = $origin;
				$dirty_rows[ $hash . "\0" . $lang ] = true;
				$wrote_langs[ $lang ]               = true;
				++$saved;
				// The automatic «hand» lock on this (hash, language, slot): a person changed
				// the text, so no re-translate may overwrite it. Only for someone who could
				// press the padlock (`$can_approve` = canApproveHash(), lockTranslation's gate).
				if ( $by_person && $can_approve && TranslationWrite::textChanged( $existing, $text_skeleton )
					&& $this->tm->writer()->setTranslationLocked( $hash, $lang, true, $slot, false ) ) {
					$locked_at[] = $idx;
				}
				// …and the set-aside text this save took, consumed in the same write, only if
				// the text that LANDED is that text (TranslationWrite::takesSetAside).
				if ( $by_hash && ! empty( $entry['set_aside'] )
					&& $this->consumeSetAside( $hash, $lang, $slot, self::str( $entry['set_aside'] ), (string) $src_skeleton, $text_skeleton ) ) {
					$set_aside_at[] = $idx;
				}
			} else {
				++$skipped;
				if ( null !== $check ) {
					$fresh = $this->rows->seenCheck( $hash, $lang, (string) $slot, (string) $existing, true );
					if ( $fresh['row'] !== $expected ) {
						$skipped_why[ $idx ] = TranslationWrite::GUARD_SEEN;
						$changed[ $idx ]     = $fresh['changed'] ?? $fresh['bound'] ?? '';
					}
				}
				$skipped_at[] = $idx;
			}
		}
		} finally {
			$this->tm->sources()->unprimeSourceRows( $primed_src );
		}

		// Effective review for the panel: 'approved' only when at least one entry was
		// saved and none were downgraded; any downgrade shows the conservative
		// "needs review" so the UI never optimistically claims published.
		$review = ( $saved > 0 && ! $any_draft ) ? 'approved' : 'draft';
		// Repaint first: PanelRepaint::repaint() primes the post for every target language,
		// so completeness() below reads the primed map with zero extra COUNT(*) queries.
		$repaint_id = self::str( $request->get_param( 'id' ) );
		$repaint    = '' !== $repaint_id
			? array( 'items' => $this->repaint->repaintAddress( $repaint_id, self::str( $request->get_param( 'kind' ) ) ) )
			: array();
		$post_id = self::num( $request->get_param( 'post_id' ) );
		$counts  = null;
		if ( $post_id && 1 === count( $wrote_langs ) ) {
			$wrote_lang = (string) array_key_first( $wrote_langs );
			if ( '' === $repaint_id ) {
				$this->status->primeRows( array( $post_id ), array( $wrote_lang ), false );
			}
			$counts = $this->status->completeness( $post_id, $wrote_lang );
		}
		if ( array() !== $set_aside_at ) {
			// The wp-admin notice counts what is set aside, and it follows the panel exactly
			// as it follows the command (Cli\Commands::set_aside).
			IdentityRekey::refreshSummary( $this->tm );
		}
		return rest_ensure_response(
			$repaint + array(
				'saved'        => $saved,
				'skipped'      => $skipped,
				// The indexes behind that number, so a caller can adopt exactly what
				// landed instead of assuming the whole batch did.
				'skipped_at'   => $skipped_at,
				'skipped_why'  => (object) $skipped_why,
				'changed'      => (object) $changed,
				'locked_at'    => $locked_at,
				// …and the entries whose set-aside text this write consumed, so the panel
				// drops exactly those suggestions and asks nothing else.
				'set_aside_at' => $set_aside_at,
				'kept_at'      => (object) $kept_at,
				'cleared'      => $cleared,
				// The way back from what was cleared, or null when nothing was.
				'undo'         => \ZeroLingua\Selector\UndoLedger::file( '', 'clear', $cleared_rows )['wire'],
				'unpublished'  => $unpublished,
				'review'       => $review,
				'origin'       => $last_origin,
				'counts'       => $counts,
				// L25339 (Marco, 04-10): the clock after this write; the manager and the row move
				// their `before` to it, so «approve all» does not call their own save late.
				'at'           => TranslationRows::databaseNow(),
			)
		);
	}

	/**
	 * May this caller let this set-aside copy go? The save's own policy (TranslationWrite::decide, clear branch)
	 * with the copy's review state as prior: «you may remove exactly what you could have written over».
	 *
	 * @return array{action:'save'|'delete'|'refuse',guard:?string,review:?string,unpublishes:bool}
	 */
	public static function setAsideGoes( string $review, bool $can_approve, bool $lang_enabled ): array {
		return TranslationWrite::decide(
			array(
				'lang_enabled'        => $lang_enabled,
				'text'                => '',
				'clear'               => true,
				'by_hash'             => true,
				'source_known'        => true,
				// The text guards are about a REPLACEMENT text and a removal has none; the
				// clear branch answers before any of them (TranslationWrite::GUARD_ORDER).
				'placeholder_parity'  => true,
				'source_is_machine'   => false,
				'text_is_destination' => false,
				'template_survives'   => true,
			),
			array( 'prev_review' => $review ),
			array(
				'can_approve' => $can_approve,
				'want_draft'  => false,
			)
		);
	}

	/**
	 * The set-aside text a save took, consumed: looked up by (key, id) and held to this
	 * entry's language and slot; it must BE the saved text (takesSetAside) and the caller
	 * must pass setAsideGoes. If not, the save still lands and the copy stays.
	 */
	private function consumeSetAside( string $hash, string $lang, ?string $slot, string $id, string $source, string $saved ): bool {
		$entry = $this->tm->setAside()->setAsideOf( $hash, $id );
		if ( null === $entry
			|| self::str( $entry['lang'] ?? null ) !== $lang
			|| self::str( $entry['context'] ?? null ) !== Gates::slotContext( $slot ) ) {
			return false;
		}
		if ( ! TranslationWrite::takesSetAside( $source, self::str( $entry['text'] ?? null ), $saved ) ) {
			return false;
		}
		$entry['review'] = self::str( $entry['review'] ?? null );
		if ( 'delete' !== self::setAsideGoes( (string) $entry['review'], $this->authz->canApproveHash( $hash ), $this->registry->isEnabled( $lang ) )['action'] ) {
			return false;
		}
		return $this->tm->setAside()->forgetSetAside( $entry );
	}

	/**
	 * Let a set-aside text go, from the panel (as `wp zero-lingua set-aside discard`); the row itself is
	 * untouched.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function discardSetAside( $request ): \WP_REST_Response {
		$hash  = self::str( $request->get_param( 'hash' ) );
		$lang  = sanitize_key( self::str( $request->get_param( 'lang' ) ) );
		$slot  = RequestText::slot( $request->get_param( 'slot' ) );
		$entry = $this->tm->setAside()->setAsideOf( $hash, self::str( $request->get_param( 'id' ) ) );
		if ( null === $entry
			|| self::str( $entry['lang'] ?? null ) !== $lang
			|| self::str( $entry['context'] ?? null ) !== Gates::slotContext( '' === $slot ? null : $slot ) ) {
			// GONE IS NOT AN ERROR: another tab, or the save that took it, got there first.
			// The panel drops the line either way, which is what the person asked for.
			return rest_ensure_response(
				array(
					'discarded' => false,
					'gone'      => true,
				)
			);
		}
		$decision = self::setAsideGoes( self::str( $entry['review'] ?? null ), $this->authz->canApproveHash( $hash ), $this->registry->isEnabled( $lang ) );
		if ( 'delete' !== $decision['action'] ) {
			// Spoken, like the padlock's refusal: a 200 with `error`, naming WHICH guard
			// refused.
			$why = TranslationWrite::GUARD_LANG === $decision['guard']
				? __( 'That language is switched off here, so nothing of it can be changed. Turn it on to discard this text.', 'zero-lingua' )
				: __( 'That translation was approved when it was set aside. Only somebody who can approve this row may discard it.', 'zero-lingua' );
			return rest_ensure_response(
				array(
					'discarded' => false,
					'guard'     => (string) $decision['guard'],
					'error'     => $why,
				)
			);
		}
		$gone = $this->tm->setAside()->forgetSetAside( $entry );
		if ( $gone ) {
			IdentityRekey::refreshSummary( $this->tm );
		}
		return rest_ensure_response(
			array(
				'discarded' => $gone,
				'hash'      => $hash,
				'lang'      => $lang,
				'id'        => self::str( $entry['id'] ?? null ),
			)
		);
	}

	/**
	 * permission_callback for /set-aside/discard: the same door a by-hash SAVE goes through — translator
	 * capability, the per-hash tier on the row named, and the write limiter.
	 *
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function canDiscardSetAsideReq( $request ) {
		if ( ! Authz::translator() || ! $this->authz->canTranslateHash( RequestText::param( $request, 'hash' ) ) || ! Authz::canEditSlot( RequestText::slot( $request->get_param( 'slot' ) ) ) ) {
			return false;
		}
		return RateLimit::check( 'write' );
	}

	/**
	 * permission_callback for /save-translations: existing hashes must be editable by the caller; source-only
	 * entries are tied to the edited post.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 * @return bool|\WP_Error
	 */
	public function canSaveTranslationsReq( $request ) {
		if ( ! Authz::translator() ) {
			return false;
		}
		$limited = RateLimit::check( 'write' );
		if ( true !== $limited ) {
			return $limited;
		}
		$post_id = self::num( $request->get_param( 'post_id' ) );
		$allowed = null;
		if ( $post_id > 0 ) {
			if ( ! Authz::canEditPost( $post_id ) ) {
				return false;
			}
			$allowed = array_fill_keys( $this->repaint->contextHashes( $post_id ), true );
		}
		$computed    = array();
		$hashes      = array();
		$raw_entries = (array) $request->get_param( 'entries' );
		$pre_hashes  = array_values( array_filter( array_map( static fn( $e ): string => is_array( $e ) && ! empty( $e['hash'] ) ? RequestText::text( $e['hash'] ) : '', $raw_entries ) ) );
		if ( count( $pre_hashes ) > 1 ) {
			$this->authz->primeApproval( $pre_hashes );
		}
		foreach ( $raw_entries as $idx => $entry ) {
			if ( ! is_array( $entry ) ) {
				return false;
			}
			if ( ! empty( $entry['hash'] ) ) {
				$hash = RequestText::text( $entry['hash'] );
				$slot = isset( $entry['slot'] ) ? RequestText::slot( $entry['slot'] ) : '';
				if ( ! $this->authz->canTranslateHash( $hash ) || ( null !== $allowed && ! isset( $allowed[ $hash ] ) ) || ( '' !== $slot && ! Authz::canEditSlot( $slot ) ) ) {
					return false;
				}
				$hashes[] = $hash;
				continue;
			}
			$source = trim( RequestText::text( $entry['source'] ?? '' ) );
			if ( null === $allowed || '' === $source ) {
				return false;
			}
			[ $skeleton ] = $this->hasher->skeleton( $source );
			$hash         = $this->hasher->hash( $skeleton );
			if ( ! isset( $allowed[ $hash ] ) ) {
				return false;
			}
			$computed[ (int) $idx ] = array(
				'hash'     => $hash,
				'skeleton' => $skeleton,
			);
		}
		// Replacing or clearing an image requires upload_files (reviewers cannot swap media).
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'upload_files' ) ) {
			$media   = new MediaLibrary();
			$sources = array() !== $hashes ? $this->tm->rows()->sourcesForHashes( $hashes ) : array();
			foreach ( $sources as $src ) {
				if ( $media->isImageSource( (string) $src ) ) {
					return new \WP_Error( 'zl_media_forbidden', __( 'You need media upload permission to change images.', 'zero-lingua' ), array( 'status' => 403 ) );
				}
			}
			foreach ( $computed as $c ) {
				if ( $media->isImageSource( (string) $c['skeleton'] ) ) {
					return new \WP_Error( 'zl_media_forbidden', __( 'You need media upload permission to change images.', 'zero-lingua' ), array( 'status' => 403 ) );
				}
			}
		}
		// Overwritten UNCONDITIONALLY, even when empty: request params include the
		// client's own body, so without this write a caller could smuggle a value
		// under this key and have the handler adopt a hash it never authorized.
		$request->set_param( self::SRC_SKELETON_PARAM, $computed );
		return true;
	}

	/**
	 * /seen-dynamic's gate: editor/approval tier for the source row plus write rate limit.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 * @return bool|\WP_Error
	 */
	public function canSeenDynamicReq( $request ) {
		if ( ! Authz::translator() ) {
			return false;
		}
		$limited = RateLimit::check( 'write' );
		if ( true !== $limited ) {
			return $limited;
		}
		$hash = RequestText::param( $request, 'hash' );
		return '' !== $hash && $this->authz->canApproveHash( $hash );
	}

	/**
	 * Promote an observed (`seen`) row with standalone numbers into a dynamic-number template
	 * (`m_num`) so changing counters (e.g. `172` → `173`) keep serving the same translation.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function seenDynamic( $request ): \WP_REST_Response {
		$hash   = RequestText::param( $request, 'hash' );
		$bundle = $this->tm->removal()->sourceRowsFor( array( $hash ) );
		if ( ! isset( $bundle[ $hash ] ) ) {
			return rest_ensure_response( array( 'ok' => false, 'refused' => 'unknown_hash' ) );
		}
		$row       = $bundle[ $hash ]['source'];
		$producers = (int) ( $row['producers'] ?? 0 );
		if ( 0 === ( $producers & Producer::OBSERVED ) || 0 !== ( $producers & ~( Producer::OBSERVED | Producer::IMPORT ) ) ) {
			return rest_ensure_response( array( 'ok' => false, 'refused' => 'not_seen' ) );
		}
		$source = (string) ( $row['source_text'] ?? '' );
		$masked = Identity::maskNumbersInSkeleton( $source );
		if ( null === $masked ) {
			return rest_ensure_response( array( 'ok' => false, 'refused' => 'no_numbers' ) );
		}
		$new_skeleton = $masked['skeleton'];
		$new_hash     = $this->hasher->hash( $new_skeleton );
		if ( $new_hash === $hash ) {
			return rest_ensure_response( array( 'ok' => false, 'refused' => 'no_numbers' ) );
		}
		$is_global = 1 === (int) ( $row['is_global'] ?? 0 );
		if ( ! $this->tm->sources()->upsertSource( $new_hash, $new_skeleton, $is_global, Producer::OBSERVED ) ) {
			return rest_ensure_response( array( 'ok' => false, 'refused' => 'write_failed' ) );
		}
		$written_in = (string) ( $row['written_in'] ?? '' );
		if ( '' !== $written_in ) {
			$this->tm->sources()->setWrittenIn( array( $new_hash ), $written_in );
		}
		if ( 1 === (int) ( $row['locked'] ?? 0 ) ) {
			$this->tm->sources()->setLocked( array( $new_hash ), true );
		}
		$migrated = 0;
		foreach ( (array) $bundle[ $hash ]['translations'] as $tr ) {
			$ctx = (string) ( $tr['context'] ?? '' );
			if ( '' !== $ctx && ! str_starts_with( $ctx, TranslationMemory::SLOT_PREFIX ) ) {
				continue;
			}
			$next_tr = Identity::migrateNumericTranslation( (string) ( $tr['text'] ?? '' ), $masked['nums'], $new_skeleton );
			if ( null === $next_tr ) {
				continue;
			}
			$slot   = '' === $ctx ? null : substr( $ctx, strlen( TranslationMemory::SLOT_PREFIX ) );
			$lang   = (string) ( $tr['lang'] ?? '' );
			$origin = (string) ( $tr['origin'] ?? TranslationMemory::ORIGIN_HUMAN );
			$review = (string) ( $tr['review'] ?? TranslationMemory::REVIEW_DRAFT );
			$model  = isset( $tr['ai_model'] ) && '' !== (string) $tr['ai_model'] ? (string) $tr['ai_model'] : null;
			$wrote  = $this->tm->writer()->setTranslation( $new_hash, $lang, $next_tr, $origin, $review, $model, $slot, TranslationMemory::WRITE_IF_ABSENT );
			if ( true === $wrote ) {
				++$migrated;
				if ( ! empty( $tr['locked'] ) ) {
					$this->tm->writer()->setTranslationLocked( $new_hash, $lang, true, $slot, false );
				}
			}
		}
		( new StringMembership() )->moveHash( $hash, $new_hash );
		$this->tm->removal()->forgetSourceRows( array( $hash ) );
		return rest_ensure_response(
			array(
				'ok'       => true,
				'oldHash'  => $hash,
				'hash'     => $new_hash,
				'source'   => $new_skeleton,
				'nums'     => $masked['nums'],
				'migrated' => $migrated,
			)
		);
	}

	/**
	 * Does the owner publish AI without review for this text? Everywhere, or on the type of
	 * EVERY post that holds it (translate_set's narrower-ceiling rule); site-wide texts: only everywhere.
	 */
	private function servesUnread( string $hash ): bool {
		$ai = new \ZeroLingua\AI\AiSettings();
		if ( $ai->autoApproveFor( null ) ) {
			return true;
		}
		$owners = $this->tm->ownership()->isGlobal( $hash ) ? array() : $this->tm->ownership()->owningPostIds( $hash );
		return array() !== $owners && array() === array_filter( $owners, static fn( $pid ): bool => ! $ai->autoApproveFor( (string) get_post_type( (int) $pid ) ) );
	}

	private static function str( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function num( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}
}
