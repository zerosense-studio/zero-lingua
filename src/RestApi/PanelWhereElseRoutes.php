<?php
/**
 * «Where else»: /where-else and /where-else/apply. A class of its own since 0.11 (L26303): PanelRoutes builds
 * it and registers its routes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Core\RequestText;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Consistency;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\InlineHtml;
use ZeroLingua\Translate\TranslationWrite;

final class PanelWhereElseRoutes {

	public function __construct(
		private readonly Authz $authz,
		private readonly Hasher $hasher,
		private readonly TranslationMemory $tm,
		private readonly PanelRepaint $repaint,
		private readonly PanelSaveRoutes $save
	) {}

	/**
	 * The sieve's bound. A word the store finds in more inline rows than this is
	 * common language before a single match has been run, and is said as such.
	 */
	private const WHERE_ELSE_SIEVE = 400;

	/**
	 * «Where else»: other composed paragraphs a saved correction fits. `after` is read from the store; `before` is
	 * what only the panel still holds.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function whereElse( $request ): \WP_REST_Response {
		$raw_hash   = $request->get_param( 'hash' );
		$raw_lang   = $request->get_param( 'lang' );
		$raw_before = $request->get_param( 'before' );
		$hash       = is_scalar( $raw_hash ) ? (string) $raw_hash : '';
		$lang       = sanitize_key( is_scalar( $raw_lang ) ? (string) $raw_lang : '' );
		$source     = (string) ( $this->tm->rows()->sourcesForHashes( array( $hash ) )[ $hash ] ?? '' );
		$after      = (string) ( $this->tm->rows()->translationsFor( $hash )[ $lang ] ?? '' );
		// Through the hasher like every stored text: a shortcode the panel holds
		// literally is a placeholder in the store, and the two must compare alike.
		[ $before ] = $this->hasher->skeleton( is_scalar( $raw_before ) ? (string) $raw_before : '' );

		$fragments = array();
		$terms     = array();
		foreach ( Consistency::corrections( $source, $before, $after ) as $correction ) {
			if ( ! Consistency::passesFloor( $correction['source'] ) ) {
				// The whole correction, so the panel can name the pair a glossary line
				// would add. Keyed by its source words: one line per term.
				$terms[ $correction['source'] ] = $correction;
				continue;
			}
			if ( count( $fragments ) >= Consistency::MAX_FRAGMENTS ) {
				break;
			}
			$fragments[] = $correction + $this->whereElseCandidates( $hash, $lang, $correction );
		}
		return rest_ensure_response(
			array(
				'fragments' => $fragments,
				'terms'     => array_values( $terms ),
			)
		);
	}

	/**
	 * One fragment's candidates; each filter a reason NOT to offer, cheapest first: inline
	 * structure and the words on word boundaries, something serves it, not served from source,
	 * translated with the old words as often as the source has the fragment, its clamp accepts
	 * the swap, and (a query per row, last) the caller may translate it.
	 *
	 * @param array{source:string,before:string,after:string} $c
	 * @return array{candidates:array<int,array<string,mixed>>,tooMany:bool}
	 */
	private function whereElseCandidates( string $hash, string $lang, array $c ): array {
		$rows = $this->tm->sources()->inlineSourcesContaining( Consistency::likeNeedle( $c['source'] ), self::WHERE_ELSE_SIEVE + 1 );
		if ( count( $rows ) > self::WHERE_ELSE_SIEVE ) {
			return array(
				'candidates' => array(),
				'tooMany'    => true,
			);
		}
		unset( $rows[ $hash ] );
		$want = array();
		foreach ( $rows as $h => $src ) {
			$n = InlineHtml::hasTags( $src ) ? Consistency::occurrences( $src, $c['source'] ) : 0;
			if ( $n > 0 ) {
				$want[ (string) $h ] = $n;
			}
		}
		if ( array() === $want ) {
			return array(
				'candidates' => array(),
				'tooMany'    => false,
			);
		}
		$hashes = array_keys( $want );
		$dead   = array_fill_keys( array_diff( $this->tm->ownership()->unownedHashes( $hashes ), $this->tm->ownership()->globalAmong( $hashes ) ), true );
		$locked = array_fill_keys( $this->tm->sources()->lockedAmong( $hashes, '' ), true );
		$tr     = $this->tm->rows()->translationsForHashes( $hashes );
		$orders = $this->tm->rows()->markOrdersForHashes( $hashes );
		$meta   = $this->tm->rows()->translationMetaForHashes( $hashes );
		$found  = array();
		foreach ( $hashes as $h ) {
			if ( isset( $dead[ $h ] ) || isset( $locked[ $h ] ) ) {
				continue;
			}
			$text     = (string) ( $tr[ $h ][ $lang ] ?? '' );
			$proposed = Consistency::proposal( $rows[ $h ], $text, $want[ $h ], $c, $orders[ $h ][ $lang ] ?? null );
			if ( null === $proposed || ! $this->authz->canTranslateHash( $h ) ) {
				continue;
			}
			$found[] = array(
				'hash'   => $h,
				'source' => Consistency::plain( $rows[ $h ] ),
				'before' => Consistency::plain( $text ),
				'after'  => Consistency::plain( $proposed ),
				'review' => (string) ( $meta[ $h ][ $lang ]['review'] ?? '' ),
				'where'  => $this->whereElsePlaces( $h ),
			);
			if ( count( $found ) > Consistency::CEILING ) {
				// THE CEILING: none is listed. A phrase in this many paragraphs is common
				// language, and a list this long is the site lighting up.
				return array(
					'candidates' => array(),
					'tooMany'    => true,
				);
			}
		}
		return array(
			'candidates' => $found,
			'tooMany'    => false,
		);
	}

	/**
	 * WHERE a candidate paragraph lives, in the words a person recognises: the titles of the posts that own it —
	 * only those the caller may edit, two at most, the rest counted — and whether it is site-wide.
	 *
	 * @return array{titles:string[],more:int,global:bool}
	 */
	private function whereElsePlaces( string $hash ): array {
		$titles = array();
		$more   = 0;
		foreach ( $this->tm->ownership()->owningPostIds( $hash ) as $pid ) {
			if ( count( $titles ) >= 2 || ! Authz::canEditPost( $pid ) ) {
				++$more;
				continue;
			}
			$title    = html_entity_decode( (string) get_the_title( $pid ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$titles[] = '' !== trim( $title ) ? $title : '#' . $pid;
		}
		return array(
			'titles' => $titles,
			'more'   => $more,
			'global' => $this->tm->ownership()->isGlobal( $hash ),
		);
	}

	/**
	 * Carry a correction to one paragraph, re-checked from the store (a candidate that moved is refused with a
	 * `reason`, never half-applied).
	 *
	 * @param \WP_REST_Request $request
	 */
	public function whereElseApply( $request ): \WP_REST_Response {
		$raw_hash   = $request->get_param( 'hash' );
		$raw_lang   = $request->get_param( 'lang' );
		$raw_source = $request->get_param( 'source' );
		$raw_before = $request->get_param( 'before' );
		$raw_after  = $request->get_param( 'after' );
		$hash       = is_scalar( $raw_hash ) ? (string) $raw_hash : '';
		$lang       = sanitize_key( is_scalar( $raw_lang ) ? (string) $raw_lang : '' );
		$c          = array(
			'source' => Consistency::squeeze( is_scalar( $raw_source ) ? (string) $raw_source : '' ),
			'before' => Consistency::squeeze( is_scalar( $raw_before ) ? (string) $raw_before : '' ),
			'after'  => Consistency::squeeze( is_scalar( $raw_after ) ? (string) $raw_after : '' ),
		);
		$refuse = fn( string $why ): \WP_REST_Response => rest_ensure_response(
			$this->repaint->withRepaint(
				$request,
				array(
					'applied' => false,
					'reason'  => $why,
				)
			)
		);
		if ( ! Consistency::passesFloor( $c['source'] ) || '' === $c['before'] || '' === $c['after'] ) {
			return $refuse( 'floor' );
		}
		$source = (string) ( $this->tm->rows()->sourcesForHashes( array( $hash ) )[ $hash ] ?? '' );
		$n      = InlineHtml::hasTags( $source ) ? Consistency::occurrences( $source, $c['source'] ) : 0;
		if ( 0 === $n ) {
			return $refuse( 'source' );
		}
		if ( array() !== $this->tm->ownership()->unownedHashes( array( $hash ) ) && ! $this->tm->ownership()->isGlobal( $hash ) ) {
			return $refuse( 'unowned' );
		}
		if ( array() !== $this->tm->sources()->lockedAmong( array( $hash ), '' ) ) {
			return $refuse( 'locked' );
		}
		$text     = (string) ( $this->tm->rows()->translationsFor( $hash )[ $lang ] ?? '' );
		$proposed = Consistency::proposal( $source, $text, $n, $c, $this->tm->rows()->markOrdersForHashes( array( $hash ) )[ $hash ][ $lang ] ?? null );
		if ( null === $proposed ) {
			return $refuse( 'changed' );
		}
		$entry   = array(
			'hash' => $hash,
			'lang' => $lang,
			'text' => $proposed,
		);
		// FROM THE PROPOSAL, not from the stored bytes: the proposal wears the stored
		// source's tags (Consistency::proposal dresses it), and this list must name the
		// marks the text BEING WRITTEN leaves out.
		$cleared = Consistency::clearedMarks( $source, $proposed );
		if ( ! empty( $cleared ) ) {
			$entry['cleared'] = $cleared;
		}
		$save = new \WP_REST_Request( 'POST', '/zero-lingua/v1/save-translations' );
		$save->set_param( 'lang', $lang );
		$save->set_param( 'post_id', 0 );
		$save->set_param( 'entries', array( $entry ) );
		$save->set_param( 'review', 'draft' === $request->get_param( 'review' ) ? 'draft' : '' );
		$save->set_param( PanelSaveRoutes::SRC_SKELETON_PARAM, array() );
		$data  = (array) $this->save->saveTranslations( $save )->get_data();
		$saved = is_numeric( $data['saved'] ?? null ) && (int) $data['saved'] > 0;
		return rest_ensure_response(
			$this->repaint->withRepaint(
				$request,
				array(
					'applied' => $saved,
					'reason'  => $saved ? '' : 'refused',
					'text'    => $saved ? $proposed : '',
					'review'  => $saved && is_scalar( $data['review'] ?? null ) ? (string) $data['review'] : '',
					// THE AUTOMATIC «HAND» LOCK IS PART OF WHAT THIS DID. Applying is that save
					// (TranslationWrite::textChanged, for a caller who could press the padlock),
					// so a person who may approve this row leaves it protected and one who may
					// not does not — and the panel must paint the padlock it caused rather than
					// let a reload be the first place it shows. The entry is index 0.
					'locked'  => $saved && in_array( 0, array_map( 'intval', (array) ( $data['locked_at'] ?? array() ) ), true ),
				)
			)
		);
	}

	/**
	 * permission_callback for /where-else and /where-else/apply: translator
	 * capability, the per-hash gate on the row named (the saved row for the read,
	 * the candidate for the write — each candidate the read lists is gated again
	 * inside it), and the write limiter, which the read spends too because its sieve
	 * is a scan of the strings table.
	 *
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function canWhereElseReq( $request ) {
		if ( ! Authz::translator() || ! $this->authz->canTranslateHash( RequestText::param( $request, 'hash' ) ) ) {
			return false;
		}
		return RateLimit::check( 'write' );
	}
}
