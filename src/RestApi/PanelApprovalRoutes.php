<?php
/**
 * Approving and locking: /approve, /approve-string, /lock-strings, /lock-translation, /lock-impact. A class of
 * its own since 0.11 (L26303): PanelRoutes builds it and registers its routes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Core\RequestText;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;
use ZeroLingua\Store\Gates;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\SeenText;
use ZeroLingua\Translate\Status;

final class PanelApprovalRoutes {

	public function __construct(
		private readonly Authz $authz,
		private readonly Extractor $extractor,
		private readonly Registry $registry,
		private readonly RoutesCollector $routes,
		private readonly TranslationMemory $tm,
		private readonly PanelRepaint $repaint,
		private readonly PanelRows $rows
	) {}


	/**
	 * Approve a page+language: promote the page's context drafts (page + components + loops) to approved.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function approve( $request ): \WP_REST_Response {
		$post_id = self::num( $request->get_param( 'post_id' ) );
		$lang    = sanitize_key( self::str( $request->get_param( 'lang' ) ) );
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return rest_ensure_response( array( 'error' => __( 'Post not found', 'zero-lingua' ) ) );
		}

		// Per-hash authorization, same gate as /approve-string and /save-translations:
		// the page context unions site-global hashes (loop/component units, but also
		// any body text that matches a menu label, a term name or the site tagline),
		// which a page-publishing Author must NOT be able to push live just by owning
		// a page that references them. Only the hashes they may approve are promoted.
		$context = $this->repaint->contextHashes( $post_id );
		$this->authz->primeApproval( $context );
		$allowed = array_values( array_filter( $context, array( $this->authz, 'canApproveHash' ) ) );
		$denied  = array_values( array_diff( $context, $allowed ) );

		// What still carries the original's words is not this act's to publish: a composed
		// paragraph left `holed` stays a draft and is counted as `held`, only among hashes
		// this caller could approve (the others are already `skipped`).
		$held = array();
		foreach ( $this->repaint->composedParagraphs( $post_id ) as $hash => $item ) {
			if ( in_array( $lang, $item['holed'], true ) ) {
				$held[] = (string) $hash;
			}
		}
		$held    = array_values( array_intersect( $allowed, $held ) );
		$allowed = array_values( array_diff( $allowed, $held ) );
		$unfit   = $this->tm->writer()->unservable( $allowed, $lang ); // the page would show the original: approve() leaves them drafts

		$approved = $this->tm->writer()->approve( $allowed, $lang );
		$this->routes->onSave( $post_id, $post );

		// Report what we refused, so a partial approval is never silent. Count only denied
		// hashes that had something to approve (headings often collide with nav labels).
		$skipped = 0;
		if ( ! empty( $denied ) ) {
			$skipped = $this->tm->status()->countTranslatedAmong( $denied, $lang )
				- $this->tm->status()->countApprovedAmong( $denied, $lang );
		}

		// …AND BY IDENTITY, beside the numbers (0.8.0, the selector's contract): which
		// strings, and why. The same two piles `skipped` and `held` count — a denied
		// hash only when it had a draft to approve, a held one only among the allowed —
		// so the list and the numbers cannot disagree. Additive: the numbers stay for
		// the agents already reading them (`approve_item`).
		$refused = array();
		$unit    = array( 'id' => $post_id, 'kind' => 'post' );
		foreach ( array( 'approve_tier' => $denied, 'held_source_words' => $held, 'marks_differ' => $unfit ) as $reason => $hashes ) {
			if ( array() === $hashes ) {
				continue;
			}
			foreach ( $this->tm->rows()->reviewsForHashes( $hashes, $lang ) as $hash => $review ) {
				if ( ! TranslationMemory::isApprovedState( (string) $review ) ) {
					$refused[] = \ZeroLingua\Selector\Refusal::make( (string) $hash, 'string', $lang, $reason, $unit );
				}
			}
		}

		return rest_ensure_response(
			array(
				'approved' => $approved,
				'skipped'  => max( 0, $skipped ),
				'held'     => count( $held ),
				'refused'  => $refused,
				'items'    => $this->repaint->withShowing( $this->repaint->repaint( $post_id ) ),
			)
		);
	}

	/**
	 * Which language a source is written in (L27077): what the AI translates from and the language it owes nothing
	 * in. The default language, or '', clears it; nothing served changes.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function writtenIn( $request ): \WP_REST_Response {
		$hash = RequestText::param( $request, 'hash' );
		$code = sanitize_key( self::str( $request->get_param( 'lang' ) ) );
		$code = $code === self::str( $this->registry->default()['code'] ?? '' ) ? '' : $code;
		$here = array() !== $this->tm->rows()->sourcesForHashes( array( $hash ) );
		if ( $here ) {
			$this->tm->sources()->setWrittenIn( array( $hash ), $code );
		}
		$id = RequestText::param( $request, 'id' );
		return rest_ensure_response( array( 'hash' => $hash, 'items' => '' === $id ? array() : $this->repaint->repaintAddress( $id, self::str( $request->get_param( 'kind' ) ) ) ) + ( $here ? array( 'written' => $code ) : array() ) );
	}

	/**
	 * permission_callback for /lock-strings: the coarse gate only (capability + limiter).
	 * Which hashes may be locked is decided per hash in the handler and REPORTED, like /approve.
	 *
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function canLockStringsReq( $request ) {
		if ( ! Authz::translator() ) {
			return false;
		}
		return RateLimit::check( 'write' );
	}

	/**
	 * Lock (or unlock) source rows against machine translation. The tier is APPROVAL: locking decides what the
	 * site will never say in another language, so a caller may lock exactly what they could have approved.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function lockStrings( $request ): \WP_REST_Response {
		$locked  = (bool) $request->get_param( 'locked' );
		$hashes  = array_values( array_unique( array_filter( RequestText::params( $request, 'hashes' ) ) ) );
		$this->authz->primeApproval( $hashes );
		$allowed = array_fill_keys( array_filter( $hashes, array( $this->authz, 'canApproveHash' ) ), true );
		$refused = array_values( array_diff( $hashes, array_keys( $allowed ) ) );

		// THE PADLOCK THROUGH THE PARAGRAPH. A hash refused ONLY because nobody owns
		// it (a tombstone) may be a run of a composed paragraph of the named post;
		// then the paragraph's own verdict is its verdict. Any other refusal stands.
		$composed_runs = array();
		$tombstones    = array();
		$post_id       = self::num( $request->get_param( 'post_id' ) );
		// The post's tree maps runs to paragraphs (never answered), behind the post's edit
		// right like /item-strings. Read whenever a post is named: it also holds a request
		// to the WHOLE paragraph, whatever runs the client sent.
		if ( $post_id > 0 && Authz::canEditPost( $post_id ) ) {
			foreach ( $this->repaint->composedParagraphs( $post_id ) as $hash => $paragraph ) {
				$composed_runs[ (string) $hash ] = $paragraph['runs'];
			}
			if ( array() !== $refused ) {
				$tombstones = $this->tm->ownership()->tombstoneHashes( $refused );
			}
		}
		// A RUN THAT HAS NO ROW AT ALL is forgiven like a tombstone: a paragraph
		// composed after this feature shipped never had per-run rows, so its runs
		// are hashes that exist nowhere — and refusing them left the paragraph
		// unlockable by its own author for ever (measured 2026-09-11).
		if ( array() !== $refused && array() !== $composed_runs ) {
			$known = $this->tm->rows()->sourcesForHashes( $refused );
			foreach ( $refused as $hash ) {
				if ( ! isset( $known[ $hash ] ) ) {
					$tombstones[] = $hash;
				}
			}
			$tombstones = array_values( array_unique( $tombstones ) );
		}
		// THE WHOLE PARAGRAPH OR NONE OF IT, judged by the server and not by the
		// caller's `atomic`: when a composed sentence is in the request and one of
		// its runs is not, the set is refused — the half-lock is the same whichever
		// half is missing, and a client is not the place to enforce it.
		$missing = array();
		foreach ( $composed_runs as $composed => $runs ) {
			if ( ! in_array( (string) $composed, $hashes, true ) ) {
				continue;
			}
			foreach ( $runs as $run ) {
				if ( ! in_array( (string) $run, $hashes, true ) ) {
					$missing[] = (string) $run;
				}
			}
		}
		$atomic = (bool) $request->get_param( 'atomic' ) || array() !== $missing;
		[ 'allowed' => $allowed, 'refused' => $refused ] = self::lockSet( $hashes, $allowed, $tombstones, $composed_runs, $atomic );
		if ( array() !== $missing ) {
			$allowed = array();
			$refused = array_values( array_unique( array_merge( $refused, $missing ) ) );
		}

		// WRITE FIRST, MEASURE AFTER, and the order is load-bearing: Status memoizes
		// its lock verdict per hash for the life of the instance, so counts taken
		// before the write would answer about the world that existed a moment ago and
		// would not say so. ALL OR NOTHING: lockSet() empties `allowed` when anything
		// is still refused, so a half-lock never lands.
		$changed = $this->tm->sources()->setLocked( $allowed, $locked );

		// A lock changes the numbers (a locked string leaves Status::completenessOf), so
		// the answer carries the fresh counts like /approve does: one number, one button,
		// one mark.
		$items = array();
		$id    = self::str( $request->get_param( 'id' ) );
		if ( '' !== $id ) {
			// The repaint address is caller-supplied and was OBEYED: this branch once
			// answered per-language counts, the slug and the localized URL of ANY post —
			// another author's private draft included — to any edit_posts caller. The
			// lock itself already happened per-hash above; an unauthorized address only
			// costs the caller the repaint payload (repaintAddress()).
			$items = $this->repaint->repaintAddress( $id, self::str( $request->get_param( 'kind' ) ) );
		}

		return rest_ensure_response(
			array(
				'locked'  => $locked,
				// What actually CHANGED, read back from the write — never the size of
				// what was sent. Locking an already-locked row is a legitimate no-op
				// and must not be reported as work done.
				'changed' => $changed,
				// Non-empty means NOTHING was written (all or nothing): the caller must
				// not flip a single row on it. The hashes named are the ones this caller
				// may not lock — the cause, not the whole request.
				'refused' => $refused,
				'items'   => $items,
			)
		);
	}

	/**
	 * The decision of /lock-strings, pure. A refused hash is forgiven only when it is a TOMBSTONE run of a
	 * composed paragraph whose hash is in the request and allowed.
	 *
	 * @param string[]                    $hashes        The request, deduplicated.
	 * @param array<string,true>          $allowed       Hashes the per-hash gate allowed.
	 * @param string[]                    $tombstones    Which of the refused hashes have no owner and are not site-wide.
	 * @param array<string,array<int,string>> $composed_runs composed hash => its runs' hashes, for the named post.
	 * @param bool                            $atomic        The caller says this set must move together (a padlock that appended a paragraph's runs).
	 * @return array{allowed:string[],refused:string[]}
	 */
	public static function lockSet( array $hashes, array $allowed, array $tombstones, array $composed_runs, bool $atomic = false ): array {
		$tomb = array_fill_keys( $tombstones, true );
		// Which composed hash each run belongs to — only for paragraphs whose composed
		// hash is in THIS request, so a run is never authorized through a sentence the
		// caller did not ask to lock.
		$parent_of = array();
		foreach ( $composed_runs as $composed => $runs ) {
			if ( ! in_array( (string) $composed, $hashes, true ) ) {
				continue;
			}
			foreach ( $runs as $run ) {
				$parent_of[ (string) $run ] = (string) $composed;
			}
		}
		// Is a composed paragraph in play at all? The server sees it whenever a run
		// maps to a sentence in the request; the CALLER says it in the one case the
		// server cannot see — a set sent without a post, where no run can be mapped
		// to anything and three hashes look like three strangers.
		$atomic = $atomic || array() !== $parent_of;
		$refused = array();
		foreach ( $hashes as $hash ) {
			if ( isset( $allowed[ $hash ] ) ) {
				continue;
			}
			$parent = $parent_of[ $hash ] ?? null;
			if ( isset( $tomb[ $hash ] ) && null !== $parent && isset( $allowed[ $parent ] ) ) {
				$allowed[ $hash ] = true;
				continue;
			}
			$refused[] = $hash;
		}
		$none = $atomic && array() !== $refused;
		return array(
			'allowed' => $none ? array() : array_values( array_keys( $allowed ) ),
			'refused' => $refused,
		);
	}

	/**
	 * Approve ONE string in a language. With `seen` (the text the card showed), a draft rewritten since is not put
	 * live under the reviewer's name: 409 with the current text, and the panel repaints.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function approveString( $request ) {
		$hash = self::str( $request->get_param( 'hash' ) );
		$lang = sanitize_key( self::str( $request->get_param( 'lang' ) ) );
		$slot = RequestText::slot( $request->get_param( 'slot' ) );
		if ( '' !== trim( $slot ) && '' === Gates::slotContext( $slot ) ) {
			return new \WP_Error( 'zl_invalid_slot', __( 'Unknown translation.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$want  = false !== $request->get_param( 'approved' );
		$seen  = $request->get_param( 'seen' );
		$bound = null;
		if ( is_string( $seen ) ) {
			$check = $this->rows->seenCheck( $hash, $lang, $slot, $seen, ! $want );
			if ( null !== $check['changed'] ) {
				return SeenText::changedError( $check['changed'] );
			}
			$bound = $check['bound'];
		}
		$count = $want
			? $this->tm->writer()->approve( array( $hash ), $lang, '' === $slot ? null : $slot, $bound )
			: $this->tm->writer()->unapprove( array( $hash ), $lang, '' === $slot ? null : $slot, $bound );
		if ( $want && 0 === $count && array() !== $this->tm->writer()->unservable( array( $hash ), $lang, '' === $slot ? null : $slot ) ) {
			return new \WP_Error( 'zl_marks_differ', \ZeroLingua\Selector\Refusal::message( 'marks_differ' ), array( 'status' => 409 ) );
		}
		// Bound and nothing moved: the row moved between the read and the write. Asked
		// once more, so a rewrite that landed in that instant is said, not swallowed.
		if ( null !== $bound && 0 === $count && is_string( $seen ) ) {
			$check = $this->rows->seenCheck( $hash, $lang, $slot, $seen, ! $want );
			if ( null !== $check['changed'] ) {
				return SeenText::changedError( $check['changed'] );
			}
		}

		$out = $want ? array( 'approved' => $count ) : array( 'unapproved' => $count );
		$id  = self::str( $request->get_param( 'id' ) );
		if ( '' !== $id ) {
			// The row's fresh counts, when the caller named its item — the panel repaints
			// from server truth instead of patching a copy (SELECTOR-DESIGN: «rutas por
			// hash contestan items[]»).
			$out['items'] = $this->repaint->repaintAddress( $id, self::str( $request->get_param( 'kind' ) ) );
		}
		return rest_ensure_response( $out );
	}

	/**
	 * Lock or unlock ONE translation. The gate is the same one the string lock uses for this hash — deciding that
	 * a translation must not be overwritten is the same weight of decision as deciding it may serve.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 */
	public function lockTranslation( $request ): \WP_REST_Response {
		$hash = (string) preg_replace( '/[^a-f0-9]/', '', self::str( $request->get_param( 'hash' ) ) );
		$lang = sanitize_key( self::str( $request->get_param( 'lang' ) ) );
		$slot = RequestText::slot( $request->get_param( 'slot' ) );
		if ( 32 !== strlen( $hash ) || '' === $lang || ( '' !== trim( $slot ) && '' === Gates::slotContext( $slot ) ) ) {
			return rest_ensure_response( array( 'error' => __( 'Unknown translation.', 'zero-lingua' ) ) );
		}
		if ( ! $this->authz->canApproveHash( $hash ) ) {
			return rest_ensure_response( array( 'error' => __( 'You cannot change that translation.', 'zero-lingua' ) ) );
		}
		if ( ! Authz::canEditSlot( $slot ) ) {
			return rest_ensure_response( array( 'error' => __( 'You cannot change that translation.', 'zero-lingua' ) ) );
		}
		$locked = (bool) $request->get_param( 'locked' );
		$this->tm->writer()->setTranslationLocked( $hash, $lang, $locked, '' !== $slot ? $slot : null );
		return rest_ensure_response(
			array(
				'hash'   => $hash,
				'lang'   => $lang,
				'slot'   => $slot,
				// The STORED answer, asked back rather than echoed: the panel repaints
				// from what the row says, not from what it asked for.
				'locked' => $this->tm->rows()->isTranslationLocked( $hash, $lang, '' !== $slot ? $slot : null ),
			)
		);
	}

	/**
	 * Which string on this item DRIVES its public address, and how many languages would change address if that
	 * string were LOCKED. permission_callback for /lock-impact.
	 *
	 * @param \WP_REST_Request $request
	 * @return bool
	 */
	public function canReadLockImpactReq( $request ): bool {
		unset( $request );
		return Authz::translator();
	}

	/**
	 * How many languages' addresses a lock on each hash would move (slugImpact() decides). With `id`/`kind` (the
	 * manager) one exact lookup; without (the bar) the hash is resolved to its owning posts and each is tested.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function lockImpact( $request ): \WP_REST_Response {
		$hashes = array_slice( array_values( array_unique( RequestText::params( $request, 'hashes' ) ) ), 0, PanelRoutes::MAX_BATCH );
		$id     = self::str( $request->get_param( 'id' ) );
		$kind   = sanitize_key( self::str( $request->get_param( 'kind' ) ) );
		$driver = ( '' !== $id ) ? $this->slugImpact( $id, '' !== $kind ? $kind : 'post' ) : null;

		$out = array();
		foreach ( $hashes as $hash ) {
			// Shape-checked before it reaches a query: a hash is a 32-char hex digest,
			// and anything else is not a row this site could ever have stored.
			if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $hash ) ) {
				continue;
			}
			if ( null !== $driver ) {
				$out[ $hash ] = ( $hash === $driver['hash'] ) ? (int) $driver['langs'] : 0;
				continue;
			}
			$langs = 0;
			foreach ( $this->tm->ownership()->owningPostIds( $hash ) as $post_id ) {
				$impact = $this->slugImpact( $post_id, 'post' );
				if ( $impact['hash'] === $hash ) {
					$langs = max( $langs, (int) $impact['langs'] );
				}
			}
			$out[ $hash ] = $langs;
		}
		return rest_ensure_response( array( 'impact' => $out ) );
	}

	/**
	 * Locking a name/title sends its derived slug back to the source, and the old address 404s (route tables
	 * upsert on (id, lang); no history for a 301).
	 *
	 * @param int|string|array<int,string> $id
	 * @return array{hash:string,langs:int}
	 */
	private function slugImpact( $id, string $kind ): array {
		$none = array( 'hash' => '', 'langs' => 0 );
		if ( 'term' === $kind ) {
			if ( ! Authz::siteWide() ) {
				return $none;
			}
			$hash      = self::str( get_term_meta( (int) $id, TermRoutesCollector::NAME_HASH_META, true ) );
			$overrides = get_term_meta( (int) $id, TermRoutesCollector::OVERRIDES_META, true );
		} elseif ( PanelRepaint::isOwnerless( $kind ) ) {
			return $none;   // loops, menus and bare strings address nothing
		} else {
			if ( ! Authz::canEditPost( (int) $id ) ) {
				return $none;
			}
			$post = get_post( (int) $id );
			// A non-routable type has no address to change, and the static front page
			// has no slug in any language — it serves at the bare language root, so
			// its title drives nothing.
			if ( ! $post || ! is_post_type_viewable( (string) $post->post_type ) || RoutesCollector::isFrontPage( (int) $id ) ) {
				return $none;
			}
			$unit      = $this->extractor->unit( (string) $post->post_title );
			$hash      = $unit ? (string) $unit['hash'] : '';
			$overrides = get_post_meta( (int) $id, RoutesCollector::OVERRIDES_META, true );
		}
		if ( '' === $hash ) {
			return $none;
		}
		$overrides = is_array( $overrides ) ? $overrides : array();

		$langs = 0;
		foreach ( $this->registry->enabled() as $lang ) {
			if ( ! empty( $lang['default'] ) ) {
				continue;
			}
			$code = self::str( $lang['code'] ?? '' );
			if ( isset( $overrides[ $code ] ) ) {
				continue;   // a hand-set slug ignores the name entirely
			}
			if ( null !== $this->tm->reader()->served( $hash, $code ) ) {
				++$langs;
			}
		}
		return array( 'hash' => $hash, 'langs' => $langs );
	}

	/**
	 * permission_callback for /approve (and its MCP twin): approving makes a translation public, so the post
	 * type's publish capability plus the write budget («translator drafts, editor approves»).
	 *
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function canApproveReq( $request ) {
		if ( ! $this->authz->canPublishPost( self::num( $request->get_param( 'post_id' ) ) ) ) {
			return false;
		}
		return RateLimit::check( 'write' );
	}

	/**
	 * permission_callback for /approve-string: requires translator-level read access AND per-hash approval
	 * authorization.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 * @return bool|\WP_Error
	 */
	public function canApproveStringReq( $request ) {
		if ( ! Authz::translator() || ! $this->authz->canApproveHash( RequestText::param( $request, 'hash' ) ) || ! Authz::canEditSlot( RequestText::slot( $request->get_param( 'slot' ) ) ) ) {
			return false;
		}
		return RateLimit::check( 'write' );
	}

	private static function str( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function num( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}
}
