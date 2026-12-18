<?php
/**
 * AI translation and its queue: /translate-string, /translate-paragraph, /ai-queue. A class of its own since
 * 0.11 (L26303): PanelRoutes builds it and registers its routes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\AI\AiTranslator;
use ZeroLingua\Core\AiQueue;
use ZeroLingua\Core\RequestText;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;
use ZeroLingua\Store\TranslationMemory;

final class PanelAiRoutes {

	public function __construct(
		private readonly Authz $authz,
		private readonly AiQueue $queue,
		private readonly TranslationMemory $tm,
		private readonly AiTranslator $translator,
		private readonly PanelRepaint $repaint
	) {}

	/**
	 * Every hash in the paragraph, or the request is not one. Asked PER HASH as the row
	 * routes ask it; one forbidden row refuses all (this verb cannot write a subset).
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 * @return bool|\WP_Error
	 */
	public function canTranslateParagraphReq( $request ) {
		if ( ! Authz::canAi() ) {
			return false;
		}
		$hashes = $this->paragraphHashes( $request );
		if ( array() === $hashes ) {
			return false;
		}
		foreach ( $hashes as $hash ) {
			if ( ! $this->authz->canTranslateHash( $hash ) ) {
				return false;
			}
		}
		return RateLimit::check();
	}

	/**
	 * The hashes a paragraph request names, in order (`array()` when not row-shaped). One
	 * reader for the permission callback and the handler, so they cannot disagree.
	 *
	 * @param \WP_REST_Request $request
	 * @return string[]
	 */
	private function paragraphHashes( $request ): array {
		$out = array();
		foreach ( (array) $request->get_param( 'rows' ) as $row ) {
			$hash = is_array( $row ) ? RequestText::text( $row['hash'] ?? '' ) : '';
			if ( '' === $hash ) {
				return array();
			}
			$out[] = $hash;
		}
		return $out;
	}

	/**
	 * @param \WP_REST_Request $request
	 */
	public function translateParagraph( $request ): \WP_REST_Response {
		$raw_lang   = $request->get_param( 'lang' );
		$raw_source = $request->get_param( 'source' );
		$lang       = sanitize_key( is_scalar( $raw_lang ) ? (string) $raw_lang : '' );
		$source     = is_scalar( $raw_source ) ? (string) $raw_source : '';
		$force      = (bool) $request->get_param( 'force' );
		$rows       = array();
		foreach ( (array) $request->get_param( 'rows' ) as $row ) {
			$row     = (array) $row;
			$index   = $row['index'] ?? null;
			$rows[]  = array(
				'hash'  => (string) ( $row['hash'] ?? '' ),
				'index' => null === $index || '' === $index ? null : ( is_numeric( $index ) ? (int) $index : 0 ),
			);
		}

		// THE CEILING IS THE WEAKEST RIGHT IN THE PARAGRAPH. A sentence written in one
		// go cannot land half approved and half draft — they are one act — so a caller
		// who may not publish ANY row of it writes the whole thing as draft.
		$max = TranslationMemory::REVIEW_APPROVED;
		foreach ( $this->paragraphHashes( $request ) as $hash ) {
			if ( ! $this->authz->canApproveHash( $hash ) ) {
				$max = TranslationMemory::REVIEW_DRAFT;
				break;
			}
		}

		$res = $this->translator->paragraph()->translateParagraph( $rows, $lang, $source, $max, null, $force );

		// The written text rides back so the field can repaint without a second trip —
		// and only for the rows that were actually written, because a map with a key
		// per requested row would say «done» about a paragraph that refused.
		$texts = array();
		if ( ( $res['translated'] ?? 0 ) > 0 ) {
			foreach ( $rows as $row ) {
				$text = $this->tm->rows()->translationsFor( $row['hash'] )[ $lang ] ?? '';
				if ( '' !== $text ) {
					$texts[ $row['hash'] ] = $text;
				}
			}
		}

		// All three refusals ride out named. A paragraph that came back untranslated
		// with nothing but a zero is indistinguishable from one nobody asked about,
		// and the bar has to say WHICH no this was.
		return rest_ensure_response(
			array(
				'texts'      => $texts,
				'translated' => $res['translated'] ?? 0,
				'skipped'    => $res['skipped'] ?? 0,
				'locked'     => $res['locked'] ?? 0,
				'frozen'     => $res['frozen'] ?? 0,
				'refused'      => $res['refused'] ?? 0,
				'cause'        => (string) ( $res['cause'] ?? '' ),
				'error'        => $res['error'] ?? '',
				// PIECE C · the raw detail, for the folded disclosure. `error` is the
				// product phrase; this is what the engine said, word for word, for
				// whoever has to fix it. Added, not substituted: an old client that
				// only reads `error` still reads a valid phrase.
				'error_detail' => self::safeErrorDetail( (string) ( $res['error_detail'] ?? '' ) ),
			)
		);
	}

	private static function safeErrorDetail( string $detail ): string {
		if ( '' === $detail || current_user_can( 'manage_options' ) ) {
			return $detail;
		}
		$ai = new \ZeroLingua\AI\AiSettings();
		if ( 'openai' === $ai->provider() && '' !== $ai->baseUrl() && ! str_starts_with( $detail, 'Upstream error' ) ) {
			return '';
		}
		return $detail;
	}

	/**
	 * Force a re-translation of one string and return the fresh text.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function translateString( $request ): \WP_REST_Response {
		$raw_hash = $request->get_param( 'hash' );
		$raw_lang = $request->get_param( 'lang' );
		$raw_mode = $request->get_param( 'mode' );
		$hash     = is_scalar( $raw_hash ) ? (string) $raw_hash : '';
		$lang     = sanitize_key( is_scalar( $raw_lang ) ? (string) $raw_lang : '' );
		$mode     = is_scalar( $raw_mode ) ? (string) $raw_mode : '';
		// Cap the review state to the caller's approval rights on this hash, so a
		// forced re-translate can't push AI text live for content they can't publish
		// even when global auto-approve is on.
		$max  = $this->authz->canApproveHash( $hash ) ? TranslationMemory::REVIEW_APPROVED : TranslationMemory::REVIEW_DRAFT;
		$res  = $this->translator->retranslate( $hash, $lang, $max, $mode );
		$text = $this->tm->rows()->translationsFor( $hash )[ $lang ] ?? '';
		// `frozen` rides out too: a refusal the caller cannot see is a silent no-op,
		// and this verb's whole job is to be louder than the routine run.
		return rest_ensure_response( $this->repaint->withRepaint( $request, array( 'text' => $text, 'translated' => $res['translated'] ?? 0, 'frozen' => $res['frozen'] ?? 0, 'cause' => (string) ( $res['cause'] ?? '' ), 'error' => $res['error'] ?? '', 'error_detail' => self::safeErrorDetail( (string) ( $res['error_detail'] ?? '' ) ) ) ) );
	}

	/** @param \WP_REST_Request $request */
	public function draftContext( $request ): \WP_REST_Response {
		unset( $request );
		return rest_ensure_response( $this->translator->draftSiteContext() );
	}

	/** @return bool|\WP_Error */
	public function canDraftContextReq() {
		return current_user_can( 'manage_options' ) ? RateLimit::check() : false;
	}

	/** @param \WP_REST_Request $request */
	public function queueState( $request ): \WP_REST_Response {
		return rest_ensure_response( $this->queuePayload() );
	}

	/** @param \WP_REST_Request $request */
	public function queueResume( $request ): \WP_REST_Response {
		$this->queue->resume();
		return rest_ensure_response( array( 'ok' => true ) + $this->queuePayload() );
	}

	/** @param \WP_REST_Request $request */
	public function queueClear( $request ): \WP_REST_Response {
		$this->queue->clear();
		return rest_ensure_response( array( 'ok' => true ) + $this->queuePayload() );
	}

	/**
	 * «N queued · M done · stopped: why», plus the month's meter — the two facts
	 * the panel paints together, because a stop is usually the meter's doing.
	 *
	 * @return array{queue:array<string,mixed>,budget:array<string,mixed>}
	 */
	private function queuePayload(): array {
		return array( 'queue' => $this->queue->state(), 'budget' => $this->queue->budget() );
	}

	/**
	 * permission_callback for /translate-string: translator capability + per-hash object authorization + the AI
	 * rate limit.
	 *
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function canTranslateStringReq( $request ) {
		if ( ! Authz::canAi() || ! $this->authz->canTranslateHash( RequestText::param( $request, 'hash' ) ) ) {
			return false;
		}
		return RateLimit::check();
	}
}
