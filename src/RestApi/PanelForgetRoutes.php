<?php
/**
 * Removing a source row nothing owns: /source-rows/forget, and its undo. A class of its own since 0.11
 * (L26303): PanelRoutes builds it and registers its routes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Admin\Hub;
use ZeroLingua\Blocks\EtchParagraph;
use ZeroLingua\Core\RequestText;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;
use ZeroLingua\Selector\UndoLedger;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\IdentityRekey;
use ZeroLingua\Translate\ParagraphPieces;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Translate\TranslationWrite;

final class PanelForgetRoutes {

	/* ------------------------------------------ a source row nothing owns, removed == */

	/** The undo snapshot of a removal. Never a verb's kind (approve, ai, clear, live): only the removal files it, before it deletes. */
	public const FORGET_KIND = 'forget';

	/** The two refusals that are the removal's own; any other guard is the save's (TranslationWrite). */
	public const FORGET_OWNED = 'owned';
	public const FORGET_TIER  = 'tier';

	/** The pieces were named without the paragraph they belong to, or the paragraph is not on that post's tree as named. */
	public const FORGET_PARAGRAPH = 'paragraph';

	/** ONE row that is a run of a paragraph some tree still holds: it is removed from that paragraph's line, or not at all. */
	public const FORGET_PIECE = 'piece';

	/** A re-collect pass is pending or the carry has not settled: which paragraphs hold a run cannot be answered exactly yet. */
	public const FORGET_UNSETTLED = 'unsettled';

	public function __construct(
		private readonly Authz $authz,
		private readonly Extractor $extractor,
		private readonly Hub $hub,
		private readonly Registry $registry,
		private readonly Resolver $resolver,
		private readonly TranslationMemory $tm
	) {}

	/**
	 * May this caller remove this source row and all that hangs from it? Pure and public, like setAsideGoes().
	 *
	 * @param array<int,array{review:string,lang_enabled:bool}> $dependents every translation and set-aside text of the row
	 * @return array{action:'delete'|'refuse',guard:?string}
	 */
	public static function sourceRowGoes( bool $owned, bool $can_approve_ownerless, array $dependents ): array {
		if ( $owned ) {
			return array( 'action' => 'refuse', 'guard' => self::FORGET_OWNED );
		}
		if ( ! $can_approve_ownerless ) {
			return array( 'action' => 'refuse', 'guard' => self::FORGET_TIER );
		}
		foreach ( $dependents as $dependent ) {
			$decision = PanelSaveRoutes::setAsideGoes( (string) $dependent['review'], $can_approve_ownerless, (bool) $dependent['lang_enabled'] );
			if ( 'delete' !== $decision['action'] ) {
				return array( 'action' => 'refuse', 'guard' => (string) $decision['guard'] );
			}
		}
		return array( 'action' => 'delete', 'guard' => null );
	}

	/**
	 * permission_callback for /source-rows/forget: the door a by-hash save goes through — Authz::siteWide()
	 * (cleanup, not review), the per-hash tier on EVERY row named, and the write limiter.
	 *
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function canForgetSourceReq( $request ) {
		if ( ! Authz::siteWide() ) {
			return false;
		}
		$hashes = array_filter( RequestText::params( $request, 'hashes' ) );
		if ( array() === $hashes ) {
			return false;
		}
		foreach ( $hashes as $hash ) {
			if ( ! $this->authz->canTranslateHash( $hash ) ) {
				return false;
			}
		}
		return RateLimit::check( 'write' );
	}

	/**
	 * Remove source rows nothing owns, with their translations and set-aside texts, filing the undo first in one
	 * transaction (`FOR UPDATE`, ownership asked fresh).
	 *
	 * @param \WP_REST_Request $request
	 */
	public function forgetSource( $request ): \WP_REST_Response {
		global $wpdb;
		$pieces = (bool) $request->get_param( 'pieces' );
		$dry    = (bool) $request->get_param( 'dry' );
		$hashes = array_values( array_unique( array_filter( RequestText::params( $request, 'hashes' ), static fn( string $h ): bool => 1 === preg_match( '/^[a-f0-9]{32}$/', $h ) ) ) );
		if ( ! $pieces && 1 !== count( $hashes ) ) {
			return rest_ensure_response( array( 'forgotten' => 0, 'error' => __( 'One row at a time.', 'zero-lingua' ) ) );
		}
		// WHICH PARAGRAPHS HOLD THESE ROWS AS RUNS, anywhere on the site — read off the trees
		// (Translate\ParagraphPieces), before the transaction: it only reads.
		$paragraphs    = new ParagraphPieces( $this->extractor );
		$holding       = $paragraphs->holding( $hashes );
		$raw_paragraph = $request->get_param( 'paragraph' );
		$paragraph     = is_scalar( $raw_paragraph ) ? (string) $raw_paragraph : '';
		// THE PARAGRAPH, FROM ITS TREE — never from the list the panel sent. See forgetPiecesScope().
		$scope = array();
		if ( $pieces ) {
			$raw_post_id = $request->get_param( 'post_id' );
			$scope       = $this->forgetPiecesScope( is_numeric( $raw_post_id ) ? (int) $raw_post_id : 0, $paragraph, $hashes, $paragraphs );
			if ( isset( $scope['error'] ) ) {
				return rest_ensure_response(
					array(
						'forgotten' => 0,
						'guard'     => self::FORGET_PARAGRAPH,
						'error'     => $scope['error'],
					)
				);
			}
		}

		$transaction = ! $dry && false !== $wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$end         = static function ( bool $commit ) use ( $wpdb, &$transaction ): void {
			if ( $transaction ) {
				$wpdb->query( $commit ? 'COMMIT' : 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- a literal, one of two
				$transaction = false;
			}
		};

		$rows = $this->tm->removal()->sourceRowsFor( $hashes, ! $dry );
		if ( ! $pieces && array() === $rows ) {
			$end( false );
			return rest_ensure_response( array( 'forgotten' => 0, 'gone' => true ) );
		}
		if ( null === $holding ) {
			// NOT WHILE THE SITE IS MOVING (ParagraphPieces::settled()): a pass half-way through
			// the posts, or a carry that has not settled, is exactly when a run of a paragraph
			// that is not composed yet reads as a row nobody owns.
			$end( false );
			return rest_ensure_response(
				array(
					'forgotten' => 0,
					'guard'     => self::FORGET_UNSETTLED,
					'error'     => __( 'Nothing was removed: the site is still re-reading its pages after an update, and until that finishes it cannot say which paragraphs use these words. Try again once it is done.', 'zero-lingua' ),
				)
			);
		}
		if ( $pieces && ! $dry ) {
			// The paragraph's own rows are read `FOR UPDATE` too: whether its page prints the
			// pieces is decided on them, and an approval landing between that decision and the
			// commit waits for it instead of making a kept piece's absence visible.
			$this->tm->removal()->sourceRowsFor( array( $paragraph ), true );
		}
		$held      = array_fill_keys( $this->tm->removal()->heldByPosts( array_keys( $rows ), ! $dry ), true );
		$elsewhere = null; // Hub::claimedElsewhere(), asked at most once: it walks every menu, loop and form
		$skipped   = 0;
		$kept      = 0;
		$printed   = 0;
		$shared    = 0;
		$going     = array();
		foreach ( $rows as $hash => $row ) {
			$owner = isset( $held[ $hash ] ) ? 'post' : $this->forgetClaim( (string) $hash, ! empty( $row['source']['is_global'] ), $elsewhere );
			if ( $pieces && '' !== $owner ) {
				++$kept;
				continue;
			}
			if ( $pieces && array() === $row['translations'] && array() === $row['aside'] ) {
				++$skipped;
				continue;
			}
			$holders = $holding[ $hash ] ?? array();
			if ( $pieces ) {
				// A PIECE ANOTHER PARAGRAPH ALSO HAS is not an old piece of THIS one: that
				// paragraph's page may print it and its carry may still compose it, and without
				// the row the carry would take the words for a name, with no witness left.
				if ( array() !== array_filter( $holders, static fn( array $o ): bool => $o['hash'] !== $paragraph ) ) {
					++$kept;
					++$shared;
					continue;
				}
				// …and one this paragraph's page prints — on the post named or on any other
				// page this sentence is on.
				$own = array_merge( $scope['occurrences'] ?? array(), array_filter( $holders, static fn( array $o ): bool => $o['hash'] === $paragraph ) );
				if ( $this->piecePrinted( (string) $hash, $row, $own ) ) {
					++$kept;
					++$printed;
					continue;
				}
			} elseif ( '' === $owner ) {
				if ( array() !== $holders ) {
					// ONE ROW that is a run of a paragraph a tree still holds: not from here.
					$end( false );
					return rest_ensure_response( $this->forgetRefusal( self::FORGET_PIECE, (string) $hash, (string) $row['source']['source_text'], $owner, array() ) );
				}
				if ( empty( $row['source']['is_global'] ) && array() === $row['translations'] && array() === $row['aside'] ) {
					// A TOMBSTONE WITH NOTHING HANGING FROM IT stays, as it does among a paragraph's
					// pieces: removing it loses nothing and gains nothing, and a row with no
					// translation anywhere is the shape of the carry's «name».
					++$skipped;
					continue;
				}
			}
			$dependents = array();
			foreach ( array_merge( $row['translations'], $row['aside'] ) as $dependent ) {
				$entry = isset( $dependent['option_value'] ) ? maybe_unserialize( (string) $dependent['option_value'] ) : $dependent;
				$lang  = (string) ( is_array( $entry ) ? ( $entry['lang'] ?? '' ) : '' );
				$dependents[] = array(
					'review'       => (string) ( is_array( $entry ) ? ( $entry['review'] ?? '' ) : '' ),
					'lang_enabled' => $this->registry->isEnabled( $lang ),
					'lang'         => $lang,
				);
			}
			// canApproveOwnerless() and not canApproveHash(): for a row nobody owns the two
			// are the same answer (Authz, both branches), and the second would read the owner
			// memo the permission callback filled a moment ago — the read that counts is the
			// fresh one above.
			$decision = self::sourceRowGoes( '' !== $owner, $this->authz->canApproveOwnerless(), $dependents );
			if ( 'delete' !== $decision['action'] ) {
				$end( false );
				return rest_ensure_response( $this->forgetRefusal( (string) $decision['guard'], (string) $hash, (string) $row['source']['source_text'], $owner, $dependents ) );
			}
			$going[ $hash ] = $row;
		}

		$translations = 0;
		$served       = 0;
		$aside        = 0;
		$langs        = array();
		foreach ( $going as $row ) {
			$aside += count( $row['aside'] );
			foreach ( $row['translations'] as $tr ) {
				++$translations;
				$langs[ (string) $tr['lang'] ] = true;
				if ( TranslationMemory::isApprovedState( (string) $tr['review'] ) ) {
					++$served;
				}
			}
		}
		$answer = array(
			'rows'         => count( $going ),
			'translations' => $translations,
			'served'       => $served,
			'langs'        => array_keys( $langs ),
			'aside'        => $aside,
			'kept'         => $kept,
			// …of which, the pieces the paragraph's page still prints (piecePrinted()),
			'printed'      => $printed,
			// …and the pieces another paragraph also has (ParagraphPieces).
			'shared'       => $shared,
			'skipped'      => $skipped,
		);
		if ( $dry || array() === $going ) {
			$end( false );
			return rest_ensure_response( array( 'forgotten' => 0, 'dry' => $dry ) + $answer );
		}

		// THE WAY BACK FIRST, and read back: a removal whose undo did not land removes nothing.
		$id = UndoLedger::put(
			array(
				'kind'    => self::FORGET_KIND,
				'lang'    => '',
				'user'    => get_current_user_id(),
				'until'   => time() + PanelUndoRoutes::UNDO_TTL,
				'post_id' => 0,
				'forget'  => $going,
			)
		);
		if ( null === UndoLedger::get( $id ) ) {
			$end( false );
			return rest_ensure_response( array( 'forgotten' => 0, 'error' => __( 'The way back could not be kept, so nothing was removed.', 'zero-lingua' ) ) );
		}
		$gone = $this->tm->removal()->forgetSourceRows( array_keys( $going ) );
		if ( null === $gone ) {
			$end( false );
			return rest_ensure_response( array( 'forgotten' => 0, 'error' => __( 'The database refused the removal, so nothing was removed.', 'zero-lingua' ) ) );
		}
		$end( true );
		if ( $aside > 0 ) {
			// The wp-admin notice counts what is set aside, and follows a removal as it
			// follows a discard.
			IdentityRekey::refreshSummary( $this->tm );
		}
		return rest_ensure_response(
			array(
				'forgotten'  => $gone,
				'hashes'     => array_keys( $going ),
				'undo'       => $id,
				'expires_in' => PanelUndoRoutes::UNDO_TTL,
			) + $answer
		);
	}

	/**
	 * WHO CLAIMS A SITE-GLOBAL ROW that no post holds: '' for nobody, 'container' for a
	 * live term, menu, loop, form or the site identity — the Strings pool's own claim
	 * (StringMembership::claimJoin and Hub::claimedElsewhere), asked of one row. A
	 * tombstone is claimed by nothing of the kind: those producers write global rows.
	 *
	 * @param array<string,true>|null $elsewhere the request's claimedElsewhere(), filled on first need
	 */
	private function forgetClaim( string $hash, bool $is_global, ?array &$elsewhere ): string {
		if ( ! $is_global ) {
			return '';
		}
		if ( ( new \ZeroLingua\Store\StringMembership() )->claimedByTerm( $hash ) ) {
			return 'container';
		}
		if ( null === $elsewhere ) {
			$elsewhere = array_fill_keys( $this->hub->claimedElsewhere(), true );
		}
		return isset( $elsewhere[ $hash ] ) ? 'container' : '';
	}

	/**
	 * Which paragraph these pieces are, read off the post's tree (and its components) behind its edit right, like
	 * `/lock-strings`.
	 *
	 * @param string[] $hashes the pieces the request names
	 * @return array{error?:string,occurrences?:array<int,array{post:int,hash:string,html:string,block:array<string,mixed>,runs:array<int,string>}>}
	 */
	private function forgetPiecesScope( int $post_id, string $paragraph, array $hashes, ParagraphPieces $paragraphs ): array {
		if ( $post_id <= 0 || 1 !== preg_match( '/^[a-f0-9]{32}$/', $paragraph ) || ! Authz::canEditPost( $post_id ) ) {
			return array( 'error' => __( 'Nothing was discarded: the old pieces of a paragraph are discarded from the page that holds it.', 'zero-lingua' ) );
		}
		$post = get_post( $post_id );
		$ids  = array( $post_id );
		if ( $post instanceof \WP_Post ) {
			foreach ( $this->extractor->componentRefs( array_values( parse_blocks( (string) $post->post_content ) ) ) as $ref ) {
				$ids[] = (int) $ref;
			}
		}
		$occurrences = array_values( array_filter( $paragraphs->occurrences( $ids ), static fn( array $o ): bool => $o['hash'] === $paragraph ) );
		$runs        = array();
		foreach ( $occurrences as $occurrence ) {
			$runs = array_merge( $runs, $occurrence['runs'] );
		}
		if ( array() === $occurrences || array() !== array_diff( $hashes, $runs ) ) {
			return array( 'error' => __( 'Nothing was discarded: this paragraph is not on its page the way it was when the line was drawn. Open it again and look.', 'zero-lingua' ) );
		}
		return array( 'occurrences' => $occurrences );
	}

	/**
	 * Does the page print this piece in some language?
	 *
	 * @param array{source:array<string,?string>,translations:array<int,array<string,?string>>,aside:array<int,mixed>} $row
	 * @param array<int,array{post:int,hash:string,html:string,block:array<string,mixed>,runs:array<int,string>}> $occurrences
	 */
	private function piecePrinted( string $hash, array $row, array $occurrences ): bool {
		if ( ! empty( $row['source']['locked'] ) ) {
			return false; // a source-locked piece prints its source whatever it holds
		}
		$paragraph = new EtchParagraph( $this->extractor );
		foreach ( $row['translations'] as $tr ) {
			$lang = (string) $tr['lang'];
			if ( '' !== (string) $tr['context'] || ! TranslationMemory::isApprovedState( (string) $tr['review'] ) || ! $this->registry->isEnabled( $lang ) ) {
				continue;
			}
			foreach ( $occurrences as $occurrence ) {
				if ( ! in_array( $hash, $occurrence['runs'], true ) ) {
					continue;
				}
				$served = $this->resolver->translateText( $occurrence['html'], $lang );
				if ( null === $served || null === $paragraph->split( $occurrence['block'], $served ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * A removal refused, SAID — which row, and which of the refusals it is.
	 *
	 * @param array<int,array{review:string,lang_enabled:bool,lang:string}> $dependents
	 * @return array<string,mixed>
	 */
	private function forgetRefusal( string $guard, string $hash, string $source, string $owner, array $dependents ): array {
		$text  = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $source ) ) );
		$short = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 60 ) : substr( $text, 0, 60 );
		$short = $short !== $text ? $short . '…' : $short;
		if ( self::FORGET_OWNED === $guard ) {
			$why = 'post' === $owner
				// translators: %s is the start of the text that was not removed.
				? sprintf( __( 'Nothing was removed: a page holds «%s» again, so it stays.', 'zero-lingua' ), $short )
				// translators: %s is the start of the text that was not removed.
				: sprintf( __( 'Nothing was removed: «%s» belongs to a term, a menu, a loop or a form now, so it stays.', 'zero-lingua' ), $short );
		} elseif ( self::FORGET_PIECE === $guard ) {
			// translators: %s is the start of the text that was not removed.
			$why = sprintf( __( 'Nothing was removed: «%s» is a piece of a paragraph a page still has, and that paragraph reads it. Its old pieces are discarded from the paragraph\'s own line.', 'zero-lingua' ), $short );
		} elseif ( self::FORGET_TIER === $guard ) {
			$why = __( 'Removing a row from the memory reaches every page those words could be on, so it needs somebody who can approve site-wide text.', 'zero-lingua' );
		} elseif ( TranslationWrite::GUARD_LANG === $guard ) {
			$off = '';
			foreach ( $dependents as $dependent ) {
				if ( ! $dependent['lang_enabled'] ) {
					$off = (string) $dependent['lang'];
					break;
				}
			}
			// translators: %1$s is the start of the text, %2$s a language code.
			$why = sprintf( __( 'Nothing was removed: «%1$s» has a translation in %2$s, a language switched off here, and nothing of it can be changed. Turn it on to remove the row.', 'zero-lingua' ), $short, $off );
		} else {
			// translators: %s is the start of the text that was not removed.
			$why = sprintf( __( 'Nothing was removed: «%s» has a translation that is being served, and only somebody who can approve it may remove it.', 'zero-lingua' ), $short );
		}
		return array(
			'forgotten' => 0,
			'guard'     => $guard,
			'hash'      => $hash,
			// WHO holds it, when that is the refusal: 'post' or 'container'.
			'by'        => $owner,
			'error'     => $why,
		);
	}

	/**
	 * THE WAY BACK FROM A REMOVAL: every row the snapshot holds goes back, each column as
	 * it was (TranslationMemory::restoreSourceRows) — and nothing that came after is
	 * written over: a source row a collector registered again and a translation somebody
	 * wrote since stay theirs, and are counted in `kept`. The tier was asked by undo().
	 *
	 * @param array<string,mixed> $snap
	 */
	public function undoForget( array $snap ): \WP_REST_Response {
		global $wpdb;
		$rows = array();
		foreach ( is_array( $snap['forget'] ?? null ) ? $snap['forget'] : array() as $hash => $row ) {
			if ( ! is_string( $hash ) || ! is_array( $row ) ) {
				continue;
			}
			$source = array();
			foreach ( is_array( $row['source'] ?? null ) ? $row['source'] : array() as $k => $v ) {
				if ( is_string( $k ) ) {
					$source[ $k ] = null === $v ? null : ( is_scalar( $v ) ? (string) $v : '' );
				}
			}
			$translations = array();
			foreach ( is_array( $row['translations'] ?? null ) ? $row['translations'] : array() as $tr ) {
				if ( ! is_array( $tr ) ) {
					continue;
				}
				$tr_row = array();
				foreach ( $tr as $k => $v ) {
					if ( is_string( $k ) ) {
						$tr_row[ $k ] = null === $v ? null : ( is_scalar( $v ) ? (string) $v : '' );
					}
				}
				$translations[] = $tr_row;
			}
			$aside = array();
			foreach ( is_array( $row['aside'] ?? null ) ? $row['aside'] : array() as $as ) {
				if ( is_array( $as ) ) {
					$aside[] = array(
						'option_name'  => is_scalar( $as['option_name'] ?? null ) ? (string) $as['option_name'] : '',
						'option_value' => is_scalar( $as['option_value'] ?? null ) ? (string) $as['option_value'] : '',
					);
				}
			}
			$rows[ $hash ] = array( 'source' => $source, 'translations' => $translations, 'aside' => $aside );
		}
		$transaction = false !== $wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$back        = $this->tm->removal()->restoreSourceRows( $rows );
		if ( $transaction ) {
			$wpdb->query( $back['failed'] ? 'ROLLBACK' : 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- a literal, one of two
		}
		if ( $back['failed'] ) {
			return rest_ensure_response(
				array(
					'kind'     => self::FORGET_KIND,
					'restored' => 0,
					'refused'  => __( 'The database refused to put the rows back.', 'zero-lingua' ),
				)
			);
		}
		if ( $back['aside'] > 0 ) {
			IdentityRekey::refreshSummary( $this->tm );
		}
		return rest_ensure_response(
			array(
				'kind'         => self::FORGET_KIND,
				'lang'         => '',
				'restored'     => $back['rows'],
				'sources'      => $back['sources'],
				'translations' => $back['translations'],
				'aside'        => $back['aside'],
				'kept'         => $back['kept'],
				'declined'     => 0,
				'items'        => array(),
			)
		);
	}
}
