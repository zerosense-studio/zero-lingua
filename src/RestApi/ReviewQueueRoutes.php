<?php
/**
 * THE REVIEW QUEUE (L25595, Marco 13-10, opción B; forma del 21-10): /review-queue, the texts of
 * the whole site that are served and nobody has read (L26063), 50 at a time, in one language,
 * each with where it shows and its set-aside copies. The console walks it in «all texts»
 * (kind `review`); without a language, the route counts it for the «to review» pill (count()).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Admin\Hub;
use ZeroLingua\Core\RequestText;
use ZeroLingua\Lang\Registry;
use ZeroLingua\ReviewerInvite\ReviewerInvite;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\ToReview;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\TranslationRows;
use ZeroLingua\Translate\Extractor;

final class ReviewQueueRoutes {

	use ValidatesLang;

	public const PAGE = 50;

	/** How far the pill counts before it says «N+»: a big site's count stops there. */
	public const COUNT_CAP = 200;

	public function __construct(
		private readonly Authz $authz,
		private readonly TranslationMemory $tm,
		private readonly Extractor $extractor,
		private readonly Registry $registry,
		private readonly PanelRows $rows,
		private readonly Hub $hub
	) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		register_rest_route(
			'zero-lingua/v1',
			'/review-queue',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'page' ),
				// Any translator: each row is filtered by canTranslateHash() (visible()).
				'permission_callback' => static fn(): bool => Authz::translator(),
				'args'                => array(
					'lang'  => array(
						'type'              => 'string',
						'default'           => '',
						'validate_callback' => array( $this, 'validateLang' ),
					),
					'after' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	/**
	 * The next `$limit` texts to review that this caller may work on, the key to go on from ('' at the end) and
	 * their sources. A figure with a unit is no text to read (tmCountable).
	 *
	 * @param string[] $langs
	 * @return array{0:list<array{hash:string,lang:string}>,1:string,2:array<string,string>}
	 */
	public function visible( array $langs, string $after, int $limit, bool $with_aside = true ): array {
		$aside   = array();
		foreach ( $with_aside ? $this->tm->setAside()->setAsideAll() : array() as $entry ) {
			if ( '' === ( is_scalar( $entry['context'] ?? null ) ? (string) $entry['context'] : '' ) ) {
				$aside[] = array(
					is_scalar( $entry['hash'] ?? null ) ? (string) $entry['hash'] : '',
					is_scalar( $entry['lang'] ?? null ) ? (string) $entry['lang'] : '',
				);
			}
		}
		$types   = Authz::siteWide() ? null : Authz::reviewerTypes();
		$parts   = explode( '|', $after );
		$key     = array( $parts[0], $parts[1] ?? '' );
		$out     = array();
		$sources = array();
		for ( $reads = 0; $reads < 10 && count( $out ) < $limit; $reads++ ) {
			$found = ToReview::texts( $langs, $aside, $key, $limit, $types, null !== $types ); // a reviewer alone: its drafts too (L26699)
			$this->authz->primeApproval( array_column( $found, 'hash' ) );
			$sources += $this->tm->rows()->sourcesForHashes( array_column( $found, 'hash' ) );
			foreach ( $found as $row ) {
				if ( count( $out ) >= $limit ) {
					break 2;
				}
				$key    = array( $row['hash'], $row['lang'] );
				$source = $sources[ $row['hash'] ] ?? null;
				// A reviewer alone reads what it may approve: a text shared with a post of another type waits for an editor.
				$mine   = null !== $types ? $this->authz->canApproveHash( $row['hash'] ) : $this->authz->canTranslateHash( $row['hash'] );
				if ( null !== $source && Extractor::FIGURE !== $this->extractor->verdict( (string) $source ) && $mine ) {
					$out[] = $row;
				}
			}
			if ( count( $found ) < $limit ) {
				return array( $out, '', $sources );
			}
		}
		return array( $out, implode( '|', $key ), $sources );
	}

	/**
	 * The pill's figure: how many texts «approve» would sign this caller sees, in the site's languages, up to
	 * COUNT_CAP, and the language of the first (L26722).
	 *
	 * @return array{n:int,more:bool,lang:string,aside?:int}|array{}
	 */
	public function count(): array {
		$langs = array_values( array_map( static fn( array $l ): string => is_scalar( $l['code'] ?? null ) ? (string) $l['code'] : '', array_filter( $this->registry->enabled(), static fn( array $l ): bool => empty( $l['default'] ) ) ) );
		$uid   = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		if ( ReviewerInvite::isMagicReviewer( $uid ) ) {
			$langs = array_values( array_intersect( $langs, ( new ReviewerInvite( $this->registry ) )->allowedLanguagesForUser( $uid ) ) );
			if ( array() === $langs ) {
				return array();
			}
		}
		[ $found, $next ] = $this->visible( $langs, '', self::COUNT_CAP, false );
		if ( array() !== $found ) {
			return array( 'n' => count( $found ), 'more' => '' !== $next || count( $found ) >= self::COUNT_CAP, 'lang' => $found[0]['lang'] );
		}
		[ $held ] = $this->visible( $langs, '', 1 );
		return array() === $held ? array() : array( 'n' => 0, 'more' => false, 'lang' => $held[0]['lang'], 'aside' => 1 );
	}

	/** @param \WP_REST_Request $request */
	public function page( $request ): \WP_REST_Response {
		$at   = TranslationRows::databaseNow(); // «approve N» sends it as `before` (L25339)
		$lang = sanitize_key( RequestText::param( $request, 'lang' ) );
		if ( '' === $lang ) {
			return rest_ensure_response( $this->count() );
		}
		$uid = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		if ( ReviewerInvite::isMagicReviewer( $uid ) && ! in_array( $lang, ( new ReviewerInvite( $this->registry ) )->allowedLanguagesForUser( $uid ), true ) ) {
			return rest_ensure_response( array( 'strings' => array(), 'next' => '', 'at' => $at ) );
		}
		[ $found, $next, $sources ] = $this->visible( array( $lang ), RequestText::param( $request, 'after' ), self::PAGE );
		$hashes = array_column( $found, 'hash' );
		$all_tr = $this->rows->translationsInOrder( $hashes, $sources );
		$meta   = Writers::named( $this->tm->rows()->translationMetaForHashes( $hashes ) );
		$aside  = $this->tm->setAside()->setAsideFor( $hashes, $lang );
		$where  = $this->where( $hashes, $lang );
		$out    = array();
		foreach ( $hashes as $hash ) {
			$source = (string) $sources[ $hash ];
			$out[]  = array(
				'hash'         => $hash,
				'source'       => $source,
				'translations' => $all_tr[ $hash ] ?? array(),
				'meta'         => $meta[ $hash ] ?? array(),
				'machine'      => Extractor::MACHINE === $this->extractor->verdict( $source ),
				'inline'       => $this->rows->inlineShape( $source ),
				'lockable'     => $this->authz->canApproveHash( $hash ),
				'setAside'     => PanelItemRoutes::setAsideWire( $aside[ $hash ] ?? array(), $source, '' ),
				'where'        => $where[ $hash ],
			);
		}
		return rest_ensure_response(
			array(
				'strings' => $this->rows->withServedHrefs( PanelItemRoutes::clipReviewRows( $out, $this->registry ), $lang ),
				'next'    => $next,
				'at'      => $at,
			)
		);
	}

	/**
	 * Where each text shows: its first page, with its address in this language and how many pages
	 * hold it; a site-wide text (a menu, an option) names no page. Owners primed by visible().
	 *
	 * @param string[] $hashes
	 * @return array<string,array{name:string,url:string,pages:int}>
	 */
	private function where( array $hashes, string $lang ): array {
		$owners = array();
		foreach ( $hashes as $hash ) {
			// Only pages this person may see are named or counted: never someone else's draft or private post.
			$owners[ $hash ] = $this->tm->ownership()->isGlobal( $hash ) ? array() : array_values( array_filter( $this->tm->ownership()->owningPostIds( $hash ), static fn( $id ): bool => Authz::canReadPost( (int) $id ) ) );
		}
		$this->hub->rows()->primeUrls( array_merge( array(), ...array_values( $owners ) ) );
		$row = (array) $this->registry->get( $lang );
		$out = array();
		foreach ( $owners as $hash => $ids ) {
			$first        = (int) ( $ids[0] ?? 0 );
			$raw_title    = $first > 0 ? get_post_field( 'post_title', $first ) : '';
			$out[ $hash ] = array(
				'name'  => $first > 0 ? ( is_scalar( $raw_title ) ? (string) $raw_title : '' ) : __( 'site-wide', 'zero-lingua' ),
				'url'   => $first > 0 ? $this->hub->rows()->esUrl( $first, $row ) : '',
				'pages' => count( $ids ),
			);
		}
		return $out;
	}
}
