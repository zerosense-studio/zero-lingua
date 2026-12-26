<?php
/**
 * The selector resolved into units (`{ id, kind }`), in keyset order, a page at a time. A unit's hashes are
 * PanelRepaint::itemHashes()'s; its status is Hub::word() over Status::completenessOf().
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Selector;

use ZeroLingua\Admin\Hub;
use ZeroLingua\Admin\HubRows;
use ZeroLingua\Frontend\LoopTranslator;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Frontend\WsFormTranslator;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;
use ZeroLingua\RestApi\PanelRepaint;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Status;

final class Units {

	/** Kind → rank, the first half of every key. */
	public const RANK = array(
		'post'      => 0,
		'component' => 1,
		'term'      => 2,
		'menu'      => 3,
		'form'      => 4,
		'loop'      => 5,
		'string'    => 6,
	);

	/** @var array<string,string[]> unit key => hashes, for the request */
	private array $hashes = array();

	/** @var string[]|null memo: Hub::claimedElsewhere() */
	private ?array $claimed = null;

	/** @var array<string,array{units:array<int,array{id:int|string,kind:string,key:array<int,int|string>,post:int,media?:bool}>,missing:array<int,array{id:int|string,kind:string}>}> */
	private array $whole = array();

	private ?Authz $authz = null;

	public function __construct(
		private readonly Hub $hub,
		private readonly PanelRepaint $repaint,
		private readonly Status $status,
		private readonly TranslationMemory $tm,
		private readonly StringMembership $membership,
		private readonly LoopTranslator $loops,
		private readonly ?WsFormTranslator $ws_forms,
		private readonly Extractor $extractor,
		private readonly Registry $registry,
		private readonly ?ContentLanguages $languages = null
	) {}

	/**
	 * What exists on this site, for Selector::parse().
	 *
	 * @return array{langs:string[],types:string[],kinds:string[],taxonomies:string[],wide:bool}
	 */
	public function site(): array {
		$langs = array();
		foreach ( $this->registry->enabled() as $lang ) {
			$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			if ( empty( $lang['default'] ) && '' !== $code ) {
				$langs[] = $code;
			}
		}
		return array(
			'langs'      => $langs,
			// A reviewer alone names its own types and no scope of the site's (Authz::listsScope()).
			'types'      => array_values( array_filter( $this->hub->searcher()->searchTypes(), array( Authz::class, 'listsScope' ) ) ),
			'wide'       => Authz::siteWide(),
			'kinds'      => StringMembership::poolKinds(),
			'taxonomies' => TaxonomyTranslator::panelTaxonomies(),
		);
	}

	/**
	 * One page of candidate units after `$after`, in key order. `missing`: targets that do not exist (reported
	 * `not_found`); `sql`: the post-type SELECT, for primeStatusForScan().
	 *
	 * @param array<int,int|string>|null $after
	 * @return array{units:array<int,array{id:int|string,kind:string,key:array<int,int|string>,post:int,media?:bool}>,exhausted:bool,missing:array<int,array{id:int|string,kind:string}>,sql:string}
	 */
	public function page( Selector $s, ?array $after, int $limit, bool $shown = false ): array {
		$limit = max( 1, $limit );
		if ( null !== $s->type ) {
			return $this->typePage( $s, $after, $limit );
		}
		// The small scopes: resolved whole, then cut after the cursor.
		$memo = $s->fingerprint( 'units', array( 'shown' => $shown, 'user' => get_current_user_id() ) ); // what may be read is per person
		if ( ! isset( $this->whole[ $memo ] ) ) {
			$this->whole[ $memo ] = $this->whole( $s, $shown );
		}
		[ 'units' => $units, 'missing' => $missing ] = $this->whole[ $memo ];
		// A missing identity is reported once per run: on the page that starts it.
		if ( null !== $after ) {
			$missing = array();
		}
		$rest = array_values( array_filter( $units, static fn( array $u ): bool => Cursor::after( $u['key'], $after ) ) );
		return array(
			'units'     => array_slice( $rest, 0, $limit ),
			'exhausted' => count( $rest ) <= $limit,
			'missing'   => $missing,
			'sql'       => '',
		);
	}

	/**
	 * A document, the site identity or a list of targets, resolved whole and sorted.
	 *
	 * @return array{units:array<int,array{id:int|string,kind:string,key:array<int,int|string>,post:int}>,missing:array<int,array{id:int|string,kind:string}>}
	 */
	private function whole( Selector $s, bool $shown ): array {
		$missing = array();
		$units   = array();
		if ( $s->document > 0 ) {
			$post = get_post( $s->document );
			// What this person may not see is not there for any verb, dry-run or real: `not_found`, no oracle.
			if ( ! $post instanceof \WP_Post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) || ! self::canSeePost( $s->document ) ) {
				$missing[] = array( 'id' => $s->document, 'kind' => 'post' );
			} else {
				$units[] = self::unit( $s->document, 'post' );
				$blocks  = array_values( parse_blocks( (string) $post->post_content ) );
				foreach ( $this->extractor->componentRefs( $blocks ) as $ref ) {
					if ( get_post( (int) $ref ) && self::canSeePost( (int) $ref ) ) {
						$units[] = self::unit( (int) $ref, 'component' );
					}
				}
				if ( Authz::siteWide() ) {
					foreach ( $this->extractor->loopIds( $blocks ) as $loop_id ) {
						$units[] = self::unit( (string) $loop_id, 'loop' );
					}
				}
				$owed = array();
				foreach ( $shown ? $s->langs : array() as $lang ) {
					$owed += array_fill_keys( $this->status->completenessOf( $this->hashes( $units[0] ), $lang, $s->document )['loops'] ?? array(), true );
				}
				foreach ( array_keys( $owed ) as $id ) {
					if ( self::canSeePost( (int) $id ) ) {
						$units[] = self::unit( (int) $id, 'post' );
					}
				}
			}
		} elseif ( $s->site_identity ) {
			foreach ( (array) ( $this->hub->siteIdentity()['items'] ?? array() ) as $item ) {
				$id      = is_array( $item ) && is_scalar( $item['id'] ?? null ) ? (string) $item['id'] : '';
				$units[] = self::unit( $id, 'string' );
			}
		} else {
			$targets = (array) $s->targets;
			// One read per kind, not per target (up to 500, re-resolved every chunk). A term or
			// a menu is still asked alone: get_term() without a taxonomy treats an id shared by
			// two taxonomies as ambiguous, but a primed cache would hand back a row.
			$ids = array();
			foreach ( $targets as $target ) {
				$ids[ self::isPost( $target['kind'] ) ? 'post' : $target['kind'] ][] = $target['id'];
			}
			$sources = isset( $ids['string'] ) ? $this->tm->rows()->sourcesForHashes( array_map( 'strval', $ids['string'] ) ) : array();
			if ( array() !== $sources ) {
				$this->authz()->primeApproval( array_keys( $sources ) );
			}
			if ( isset( $ids['post'] ) && function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( array_map( 'intval', $ids['post'] ), false, false );
			}
			foreach ( $targets as $target ) {
				if ( $this->exists( $target['id'], $target['kind'], $sources ) ) {
					$units[] = self::unit( $target['id'], $target['kind'] );
				} else {
					$missing[] = $target;
				}
			}
		}
		return array( 'units' => self::sorted( $units ), 'missing' => $missing );
	}

	/**
	 * The hashes a unit is made of — PanelRepaint::itemHashes(), memoised per request.
	 *
	 * @param array{id:int|string,kind:string} $unit
	 * @return string[]
	 */
	public function hashes( array $unit ): array {
		$key = $unit['kind'] . '|' . $unit['id'];
		if ( ! isset( $this->hashes[ $key ] ) ) {
			$kind                 = 'component' === $unit['kind'] ? 'post' : $unit['kind'];
			$this->hashes[ $key ] = array_values( array_unique( array_map( 'strval', $this->repaint->itemHashes( $unit['id'], $kind ) ) ) );
		}
		return $this->hashes[ $key ];
	}

	/**
	 * The unit's panel word in a language (Hub::word), and the tuple behind it.
	 *
	 * @param array{id:int|string,kind:string,post:int} $unit
	 * @param bool                                      $own The word of its own text only, without what its loops show.
	 * @return array{word:string,c:array{total:int,translated:int,approved:int,unread?:int}}
	 */
	public function status( array $unit, string $lang, bool $own = false ): array {
		// A cell the unit does not owe reads «nothing owed» for every kind — a post's
		// tuple already does (Status::completenessOf), a term's is asked here.
		$c = null !== $this->refusal( $unit, $lang )
			? array( 'total' => 0, 'translated' => 0, 'approved' => 0 )
			: $this->status->completenessOf( 'post' === $unit['kind'] ? $this->status->pageHashes( (int) $unit['post'], $lang )[0] : $this->hashes( $unit ), $lang, (int) $unit['post'] );
		$word_in = $own
			? array( 'total' => $c['total'], 'translated' => $c['translated'], 'approved' => $c['approved'] )
			: $c;
		return array( 'word' => HubRows::word( $word_in ), 'c' => $c );
	}

	/**
	 * WHY THIS CELL IS NOT THE SELECTOR'S TO ACT ON — `not_in_language` (the unit does not exist in that language)
	 * or `written_in` (its text already is that language) — or null.
	 *
	 * @param array{id:int|string,kind:string} $unit
	 */
	public function refusal( array $unit, string $lang ): ?string {
		if ( null === $this->languages ) {
			return null;
		}
		$kind = self::isPost( (string) $unit['kind'] ) ? PostAbsent::POST : ( 'term' === $unit['kind'] ? PostAbsent::TERM : null );
		return null === $kind ? null : $this->languages->refusal( $kind, (int) $unit['id'], $lang );
	}

	/** Is this a post unit (a post or a component)? */
	public static function isPost( string $kind ): bool {
		return 'post' === $kind || 'component' === $kind;
	}

	/* ------------------------------------------------------------ scopes -- */

	/**
	 * @param array<int,int|string>|null $after
	 * @return array{units:array<int,array{id:int|string,kind:string,key:array<int,int|string>,post:int,media?:bool}>,exhausted:bool,missing:array<int,array{id:int|string,kind:string}>,sql:string}
	 */
	private function typePage( Selector $s, ?array $after, int $limit ): array {
		$type = (string) $s->type;
		$last = null === $after ? null : ( $after[1] ?? null );
		$sql  = '';
		switch ( $type ) {
			case 'terms':
				$ids   = $this->termIds( $s, (int) ( $last ?? 0 ), $limit + 1 );
				$units = array_map( static fn( int $id ): array => self::unit( $id, 'term' ), $ids );
				break;
			case 'menus':
				$ids = array();
				foreach ( wp_get_nav_menus() as $menu ) {
					if ( self::nameMatches( (string) $menu->name, $s->search ) ) {
						$ids[] = (int) $menu->term_id;
					}
				}
				$units = self::cut( array_map( static fn( int $id ): array => self::unit( $id, 'menu' ), $ids ), $after, $limit + 1 );
				break;
			case 'forms':
				$ids = array();
				foreach ( $this->ws_forms?->formsList() ?? array() as $form ) {
					if ( ! empty( $form['enabled'] ) && self::nameMatches( (string) $form['label'], $s->search ) ) {
						$ids[] = (int) $form['id'];
					}
				}
				$units = self::cut( array_map( static fn( int $id ): array => self::unit( $id, 'form' ), $ids ), $after, $limit + 1 );
				break;
			case 'json-loops':
				$ids = array();
				foreach ( $this->loops->loopList() as $loop ) {
					if ( self::nameMatches( (string) $loop['name'], $s->search ) ) {
						$ids[] = (string) $loop['id'];
					}
				}
				$units = self::cut( array_map( static fn( string $id ): array => self::unit( $id, 'loop' ), $ids ), $after, $limit + 1 );
				break;
			case 'strings':
				$this->claimed ??= $this->hub->claimedElsewhere();
				$units = array();
				foreach ( $this->membership->poolHashesAfter( (string) ( $last ?? '' ), $limit + 1, $s->search, $this->claimed, $s->kinds ) as $h => $media ) {
					$units[] = self::unit( (string) $h, 'string' ) + array( 'media' => $media ); // counted apart by an estimate
				}
				break;
			default:
				$types         = Selector::ALL === $type ? $this->hub->searcher()->searchTypes() : array( $type );
				[ $ids, $sql ] = $this->postIds( $types, $s->search, (int) ( $last ?? 0 ), $limit + 1 );
				$units         = array_map( static fn( int $id ): array => self::unit( $id, 'post' ), $ids );
		}
		return array(
			'units'     => array_slice( $units, 0, $limit ),
			'exhausted' => count( $units ) <= $limit,
			'missing'   => array(),
			'sql'       => $sql,
		);
	}

	/**
	 * Published posts of these types after an id — the pill's universe (Hub::pillItems:
	 * `publish`, WordPress' own search, the hidden `home` template out), by id.
	 *
	 * @param string[] $types
	 * @return array{0:int[],1:string} the ids and the SELECT WordPress ran
	 */
	private function postIds( array $types, string $search, int $after, int $limit ): array {
		$where = static function ( $sql, $query = null ) use ( $after ) {
			global $wpdb;
			return $query instanceof \WP_Query && $query->get( 'zl_selector_after' ) === $after ? ( is_string( $sql ) ? $sql : '' ) . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $after ) : $sql;
		};
		add_filter( 'posts_where', $where, 10, 2 );
		try {
			$query = new \WP_Query(
				Authz::listQuery(
					array(
						'post_type'         => $types,
						'post_status'       => 'publish',
						'posts_per_page'    => $limit,
						'fields'            => 'ids',
						'orderby'           => 'ID',
						'order'             => 'ASC',
						's'                 => $search,
						'no_found_rows'     => true,
						'suppress_filters'  => false,
						'zl_selector_after' => $after,
						'post__not_in'      => $this->hub->searcher()->hiddenIn( $types ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- one tiny fixed list.
					)
				)
			);
		} finally {
			remove_filter( 'posts_where', $where, 10 );
		}
		$ids = array();
		foreach ( $query->posts as $p ) {
			$ids[] = $p instanceof \WP_Post ? $p->ID : (int) $p;
		}
		return array( $ids, (string) $query->request );
	}

	/** @return int[] */
	private function termIds( Selector $s, int $after, int $limit ): array {
		$taxonomies = array() !== $s->taxonomies ? $s->taxonomies : TaxonomyTranslator::panelTaxonomies();
		if ( array() === $taxonomies ) {
			return array();
		}
		$clauses = static function ( $pieces ) use ( $after ) {
			global $wpdb;
			if ( is_array( $pieces ) && is_string( $pieces['where'] ?? null ) ) {
				$pieces['where'] .= $wpdb->prepare( ' AND t.term_id > %d', $after );
			}
			return $pieces;
		};
		add_filter( 'terms_clauses', $clauses );
		try {
			$args = array(
				'taxonomy'   => $taxonomies,
				'hide_empty' => false,
				'orderby'    => 'term_id',
				'order'      => 'ASC',
				'number'     => $limit,
				'fields'     => 'ids',
			);
			if ( '' !== $s->search ) {
				$args['search'] = $s->search;
			}
			$ids = get_terms( $args );
		} finally {
			remove_filter( 'terms_clauses', $clauses );
		}
		return is_array( $ids ) ? array_values( array_unique( array_map( 'intval', $ids ) ) ) : array();
	}

	/**
	 * @param int|string           $id
	 * @param array<string,string> $sources the pool's rows for every string target, read once by whole()
	 */
	private function exists( $id, string $kind, array $sources ): bool {
		switch ( $kind ) {
			case 'term':
				if ( ! Authz::siteWide() ) {
					return false;
				}
				$term = get_term( (int) $id );
				return $term instanceof \WP_Term && in_array( $term->taxonomy, TaxonomyTranslator::panelTaxonomies(), true );
			case 'menu':
				return Authz::siteWide() && false !== wp_get_nav_menu_object( (int) $id );
			case 'form':
				if ( ! Authz::siteWide() ) {
					return false;
				}
				foreach ( $this->ws_forms?->formsList() ?? array() as $form ) {
					if ( (int) $form['id'] === (int) $id && ! empty( $form['enabled'] ) ) {
						return true;
					}
				}
				return false;
			case 'loop':
				if ( ! Authz::siteWide() ) {
					return false;
				}
				foreach ( $this->loops->loopList() as $loop ) {
					if ( (string) $loop['id'] === (string) $id ) {
						return true;
					}
				}
				return false;
			case 'string':
				return isset( $sources[ (string) $id ] ) && $this->authz()->canTranslateHash( (string) $id );
			default:
				$post = get_post( (int) $id );
				return $post instanceof \WP_Post && ! in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) && self::canSeePost( (int) $id );
		}
	}

	private function authz(): Authz {
		return $this->authz ??= new Authz( $this->tm );
	}

	/** Post visible to this caller: readable by core, and never password-protected unless editable. */
	private static function canSeePost( int $post_id ): bool {
		$pw = get_post_field( 'post_password', $post_id );
		return Authz::canReadPost( $post_id ) && ( ! is_scalar( $pw ) || '' === (string) $pw || Authz::canEditPost( $post_id ) );
	}

	/* ----------------------------------------------------------- helpers -- */

	/**
	 * @param int|string $id
	 * @return array{id:int|string,kind:string,key:array<int,int|string>,post:int}
	 */
	private static function unit( $id, string $kind ): array {
		return array(
			'id'   => $id,
			'kind' => $kind,
			'key'  => array( self::RANK[ $kind ], $id ),
			'post' => self::isPost( $kind ) ? (int) $id : 0,
		);
	}

	/**
	 * @param array<int,array{id:int|string,kind:string,key:array<int,int|string>,post:int}> $units
	 * @return array<int,array{id:int|string,kind:string,key:array<int,int|string>,post:int}>
	 */
	private static function sorted( array $units ): array {
		usort( $units, static fn( array $a, array $b ): int => Cursor::after( $a['key'], $b['key'] ) ? 1 : ( Cursor::after( $b['key'], $a['key'] ) ? -1 : 0 ) );
		return $units;
	}

	/**
	 * @param array<int,array{id:int|string,kind:string,key:array<int,int|string>,post:int}> $units
	 * @param array<int,int|string>|null                                                   $after
	 * @return array<int,array{id:int|string,kind:string,key:array<int,int|string>,post:int}>
	 */
	private static function cut( array $units, ?array $after, int $limit ): array {
		$rest = array_values( array_filter( self::sorted( $units ), static fn( array $u ): bool => Cursor::after( $u['key'], $after ) ) );
		return array_slice( $rest, 0, $limit );
	}

	private static function nameMatches( string $name, string $search ): bool {
		return '' === $search || false !== mb_stripos( $name, $search );
	}
}
