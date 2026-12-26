<?php
/**
 * Reading one item's texts: /item-strings, /link-targets, /fe-titles, /fe-globals. A class of its own since
 * 0.11 (L26303): PanelRoutes builds it and registers its routes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Admin\Hub;
use ZeroLingua\Admin\HubRows;
use ZeroLingua\Blocks\EtchParagraph;
use ZeroLingua\Core\RequestText;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Lang\Registry;
use ZeroLingua\ReviewerInvite\ReviewerInvite;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Security\Authz;
use ZeroLingua\Seo\SeoPlugin;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\TermRoutes;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\TranslationRows;
use ZeroLingua\Store\Gates;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\InlineHtml;
use ZeroLingua\Translate\MetaStrings;
use ZeroLingua\Translate\Status;

final class PanelItemRoutes {

	public const MAX_BATCH_IDS = 20;

	public function __construct(
		private readonly Authz $authz,
		private readonly Extractor $extractor,
		private readonly Hub $hub,
		private readonly Registry $registry,
		private readonly Status $status,
		private readonly TaxonomyTranslator $taxonomies,
		private readonly TermRoutesCollector $term_routes_collector,
		private readonly TranslationMemory $tm,
		private readonly PanelRepaint $repaint,
		private readonly PanelRows $rows
	) {}

	/**
	 * Per-language completeness of what a set of internal URLs points AT: the admin-bar chip's measurement
	 * (postHashes → completenessOf), asked about the pages linked to.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function linkTargets( $request ): \WP_REST_Response {
		$lang   = sanitize_key( self::str( $request->get_param( 'lang' ) ) );
		$behind = new \ZeroLingua\Routing\PostBehindUrl( $this->registry, new \ZeroLingua\Store\Routes(), new UrlBases() );
		// Which post each distinct URL is, first and for all of them; then the posts are read,
		// parsed and counted once for the page (one URL at a time it was about eight statements
		// a post, again for each other URL of it — 2026-09-29). Same answers: the primes only
		// fill the memos completenessOf() reads.
		$posts = array();
		foreach ( (array) $request->get_param( 'urls' ) as $raw ) {
			$url = esc_url_raw( self::str( $raw ) );
			if ( '' === $url || isset( $posts[ $url ] ) ) {
				continue;
			}
			$posts[ $url ] = $behind->behind( $url, $lang );
		}
		$ids = array_values( array_unique( array_filter( $posts ) ) );
		if ( array() !== $ids ) {
			// The posts before the capability asks about them (edit_post reads each one),
			// and only the ones this caller may edit are parsed.
			_prime_post_caches( $ids, false, false );
		}
		$editable = array_values( array_filter( $ids, static fn( int $id ): bool => Authz::canEditPost( $id ) ) );
		$langs    = ReviewerInvite::scopeLanguages( $this->registry, array_values( array_filter( $this->registry->enabled(), static fn( array $l ): bool => empty( $l['default'] ) ) ) );
		$this->hub->rows()->primePostRows( $editable, $langs ); // counts of every language and the routes, one read each
		// PROTOTIPO «PLIEGO»: each target's title, the original and as $lang serves it (one read for all).
		$titles = array();
		foreach ( $ids as $id ) {
			$p    = get_post( $id );
			$unit = $p ? $this->extractor->unit( (string) $p->post_title ) : null;
			$titles[ $id ] = array( $unit ? $unit['hash'] : '', $p ? (string) $p->post_title : '' );
		}
		$served = $this->tm->reader()->servedMany( array_filter( array_column( $titles, 0 ) ), array( $lang ) );
		$out    = array();
		$done = array();
		foreach ( $posts as $url => $post_id ) {
			// Not editable. A post with no text of its own is asked too: its loops may hold it (decision 16).
			if ( ! $post_id || ! in_array( $post_id, $editable, true ) ) {
				continue;
			}
			if ( ! isset( $done[ $post_id ] ) ) {
				$count = function ( string $code ) use ( $post_id ): array {
					$c = $this->status->completenessOf( $this->status->pageHashes( $post_id, $code )[0], $code, $post_id ); // L25803
					return array( 'total' => (int) ( $c['total'] ?? 0 ), 'approved' => (int) ( $c['approved'] ?? 0 ), 'translated' => (int) ( $c['translated'] ?? 0 ), 'loops' => $c['loops'] ?? array(), 'loopsDrafts' => $c['loopsDrafts'] ?? array(), 'status' => HubRows::word( $c ) );
				};
				$done[ $post_id ] = array( 'postId' => $post_id ) + array_slice( $count( $lang ), 0, 4 ) + array(
					'title'    => $served[ $titles[ $post_id ][0] ?? '' ][ $lang ] ?? '',
					'srcTitle' => $titles[ $post_id ][1] ?? '',
					'srcPath'  => (string) wp_parse_url( (string) get_permalink( $post_id ), PHP_URL_PATH ), // the original's address, for the bar card
					// The console's chips (linkedHtml()): one row per language, as itemLangs() shapes them.
					'langs'    => array_map( fn( array $l ): array => array( 'code' => self::str( $l['code'] ?? '' ) ) + $count( self::str( $l['code'] ?? '' ) ) + array( 'esUrl' => $this->hub->rows()->esUrl( $post_id, $l ) ), $langs ),
				);
			}
			$out[ $url ] = $done[ $post_id ];
		}
		// Whether the linked-pages door lists it: the set scope's own rule (Hub::setMembers()), one
		// query, so the bar's «N linked pages» is what the door opens (9 → 8 on Paellas, 2026-09-29).
		$listed = array_flip( $this->hub->setMembers( array_column( $out, 'postId' ) ) );
		foreach ( $out as $url => $row ) {
			$out[ $url ]['listed'] = isset( $listed[ (int) $row['postId'] ] );
		}
		return rest_ensure_response( array( 'targets' => $out ) );
	}

	/** @return list<int> */
	public static function batchPostIds( string $kind, string $raw_id ): array {
		if ( ( '' !== $kind && 'post' !== $kind ) || ! str_contains( $raw_id, ',' ) ) {
			return array();
		}
		$ids = array();
		foreach ( explode( ',', $raw_id ) as $part ) {
			$n = (int) trim( $part );
			if ( $n > 0 ) {
				$ids[ $n ] = $n;
			}
		}
		return array_slice( array_values( $ids ), 0, self::MAX_BATCH_IDS );
	}

	/** @return array{hashes:string[],roles:array<string,mixed>,labels:array<string,string>,slotmap:array<string,string[]>,places:array<string,int>,body_occ:array<string,int>} */
	private function postItemParts( int $post_id ): array {
		$hashes   = $this->status->postHashes( $post_id );
		$roles    = $this->status->seoRoles( $post_id );
		$labels   = array();
		$places   = array();
		$body_occ = array();
		$meta     = get_post_meta( $post_id );
		$meta     = is_array( $meta ) ? $meta : array();
		$owns     = array_flip( $hashes );
		foreach ( MetaStrings::from( $meta, $this->extractor ) as $hash => $found ) {
			if ( isset( $owns[ (string) $hash ] ) ) {
				$labels[ (string) $hash ] = (string) $found['path'];
			}
		}
		$stamp       = get_post_meta( $post_id, \ZeroLingua\Frontend\DynamicFields::HASHES_META, true );
		$in_fields   = MetaStrings::slots( $meta, $this->extractor );
		$stamped_map = array_intersect_key(
			$in_fields,
			array_flip( array_map( 'strval', is_array( $stamp ) ? $stamp : array() ) )
		);
		$slotmap     = self::withoutSeoKeys( $stamped_map );
		foreach ( $stamped_map as $h => $paths ) {
			$fields                = count( $slotmap[ (string) $h ] ?? array() );
			$places[ (string) $h ] = $fields + ( $fields < count( $paths ) ? 1 : 0 );
		}
		$fielded      = $slotmap;
		$builder_body = false;
		$add_slots    = static function ( array $more ) use ( &$slotmap, &$places ): void {
			foreach ( $more as $h => $paths ) {
				$slotmap[ (string) $h ] = array_values( array_unique( array_merge( $slotmap[ (string) $h ] ?? array(), $paths ) ) );
				$places[ (string) $h ]  = ( $places[ (string) $h ] ?? 0 ) + count( $paths );
			}
		};
		if ( \ZeroLingua\Bricks\Documents::has( $post_id ) ) {
			$builder_body = \ZeroLingua\Bricks\Documents::rendersInsteadOfBlocks( $post_id );
			$add_slots( ( new \ZeroLingua\Bricks\Documents( $this->extractor ) )->slotsFor( $post_id ) );
		}
		if ( defined( 'ELEMENTOR_VERSION' ) && \ZeroLingua\Elementor\Documents::active() && \ZeroLingua\Elementor\Documents::has( $post_id ) ) {
			$builder_body = $builder_body || \ZeroLingua\Elementor\Documents::rendersInsteadOfBlocks( $post_id );
			$add_slots( ( new \ZeroLingua\Elementor\Documents( $this->extractor ) )->slotsFor( $post_id ) );
		}
		$post_obj = $post_id > 0 ? get_post( $post_id ) : null;
		if ( is_object( $post_obj ) ) {
			if ( ! $builder_body && ! \ZeroLingua\Translate\AdminLabels::bodyIsConfiguration( $post_obj ) ) {
				$this->extractor->collectBody( (string) $post_obj->post_content, (string) $post_obj->post_type, $body_occ );
				foreach ( $body_occ as $h => $cnt ) {
					$list = array();
					for ( $k = 1; $k <= $cnt; $k++ ) {
						$list[] = 'post:' . $post_id . ':' . $k;
					}
					$add_slots( array( (string) $h => $list ) );
					$slotmap[ (string) $h ][] = 'post:' . $post_id;
				}
			}
			if ( ! \ZeroLingua\Translate\AdminLabels::titleIsAdminLabel( $post_obj ) ) {
				$tu = $this->extractor->unit( (string) $post_obj->post_title );
				if ( $tu ) {
					$add_slots( array( (string) $tu['hash'] => array( 'post:' . $post_id . ':title' ) ) );
					$slotmap[ (string) $tu['hash'] ][] = 'post:' . $post_id;
				}
			}
			if ( \ZeroLingua\Translate\ClassicContent::excerptIsContent( $post_obj ) ) {
				$eu = $this->extractor->unit( (string) $post_obj->post_excerpt );
				if ( $eu ) {
					$add_slots( array( (string) $eu['hash'] => array( 'post:' . $post_id . ':excerpt' ) ) );
					$slotmap[ (string) $eu['hash'] ][] = 'post:' . $post_id;
				}
			}
		}
		// The post's own words for a field's text, the same in every builder: a field a builder's door stamped, or one
		// the finished page printed (Elementor, an ACF block) that is nothing else of the post, or has such words already.
		$field  = \ZeroLingua\Store\ServingReader::fieldSlot( $post_id );
		$fields = array_keys( self::withoutSeoKeys( array_intersect_key( $in_fields, $owns ) ) );
		$worded = array_filter( $fields, fn( $h ): bool => isset( $slotmap[ $h ] ) && ! isset( $fielded[ $h ] ) && '' !== $this->tm->gates()->slotContextFor( (string) $h, $field ) );
		$worded = array() === $worded ? array() : $this->tm->rows()->slotRowsFor( array_fill_keys( $worded, array( $field ) ) );
		foreach ( $fields as $h ) {
			if ( isset( $fielded[ $h ] ) || ! isset( $slotmap[ $h ] ) || isset( $worded[ $h ] ) ) {
				$slotmap[ (string) $h ][] = $field;
			}
		}
		foreach ( $slotmap as $h => $paths ) {
			$slotmap[ (string) $h ] = array_values( array_unique( $paths ) );
		}
		return compact( 'hashes', 'roles', 'labels', 'slotmap', 'places', 'body_occ' );
	}

	/** @param \WP_REST_Request $request */
	public function itemStrings( $request ): \WP_REST_Response {
		$at      = TranslationRows::databaseNow(); // L25339: before any read, like the dry-run's (SetRoutes)
		$kind    = sanitize_key( self::str( $request->get_param( 'kind' ) ) );
		$id      = self::str( $request->get_param( 'id' ) );
		$lang_q  = sanitize_key( RequestText::param( $request, 'lang' ) );
		$printed = (bool) $request->get_param( 'printed' );
		$every   = (bool) $request->get_param( 'places' );
		$tids_q  = $every ? RequestText::param( $request, 'tids' ) : '';
		$batch   = self::batchPostIds( $kind, $id );

		if ( array() !== $batch || ( $every && '' !== $tids_q ) ) {
			$editable = array();
			if ( array() !== $batch ) {
				_prime_post_caches( $batch, false, true );
				$editable = array_values( array_filter( $batch, static fn( int $pid ): bool => Authz::canEditPost( $pid ) ) );
			}
			$terms = '' !== $tids_q ? $this->termPlaces( $tids_q, $lang_q ) : array();
			if ( array() === $editable && array() === $terms ) {
				return rest_ensure_response( array( 'strings' => array(), 'slug' => array(), 'at' => $at, 'printed' => false, 'terms' => array() ) );
			}
			$entries = array();
			foreach ( $editable as $pid ) {
				$parts   = $this->postItemParts( $pid );
				$listed  = $printed ? \ZeroLingua\Translate\PrintedSet::listed( $pid, $lang_q, $parts['hashes'] ) : null;
				$hashes  = null === $listed ? $parts['hashes'] : array_values( array_unique( array_merge( $parts['hashes'], array_map( 'strval', array_keys( $listed ) ) ) ) );
				$raw_content = get_post_field( 'post_content', $pid );
				$entries[]   = $parts + array(
					'pid'      => $pid,
					'kind'     => 'post',
					'hashes'   => $hashes,
					'listed'   => $listed,
					'composed' => $this->repaint->composedParagraphs( $pid ),
					'owners'   => ( new \ZeroLingua\Blocks\AttributeOwners( $this->extractor ) )->of( array_values( parse_blocks( is_scalar( $raw_content ) ? (string) $raw_content : '' ) ) ),
				);
			}
			$slug = array() !== $editable && $editable[0] === $batch[0] ? $this->slugRows( (string) $editable[0], 'post' ) : array();
			$urls = array();
			if ( $every ) {
				foreach ( $editable as $pid ) {
					if ( ! is_post_type_viewable( (string) get_post_type( $pid ) ) ) {
						continue;
					}
					$u = ( '' !== $lang_q && function_exists( 'zero_lingua_permalink' ) ? zero_lingua_permalink( $pid, $lang_q ) : null )
						?? ( get_permalink( $pid ) ?: '' );
					if ( is_string( $u ) && '' !== $u ) {
						$urls[ $pid ] = $u;
					}
				}
			}
			return rest_ensure_response(
				array(
					'strings' => array() !== $entries ? $this->buildItemRows( $entries, $lang_q, true, $every ) : array(),
					'slug'    => $slug,
					'at'      => $at,
					'printed' => $printed,
					'titles'  => $every && array() !== $editable ? array_map( static fn( int $pid ): string => html_entity_decode( get_the_title( $pid ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), array_combine( $editable, $editable ) ) : array(),
					'urls'    => $urls,
					'terms'   => $terms,
				)
			);
		}

		// Which rows are the post's SEO title / description. The list is otherwise
		// bare text, and these two are the only entries in it an editor cannot find
		// on the page — a meta description renders nowhere, and an SEO title reads
		// like a second copy of the post title. Empty for loops and single strings:
		// SEO meta belongs to a post.
		$roles   = array();
		$labels  = array();
		/** @var array<string,string[]> hash => the field paths it is read from. */
		$slotmap  = array();
		/** @var array<string,int> hash => how many distinct places produce it. */
		$places   = array();
		$body_occ = array();
		if ( 'string' === $kind ) {
			$hashes = array( $id );
		} elseif ( 'term' === $kind ) {
			$term    = get_term( (int) $id );
			$labels  = $term instanceof \WP_Term ? $this->taxonomies->stringsFor( $term ) : array();
			$hashes  = array_keys( $labels );
			$in_meta = $term instanceof \WP_Term ? $this->taxonomies->fieldSlotsFor( $term ) : array();
			$slotmap = self::withoutSeoKeys( $in_meta );
			foreach ( $in_meta as $h => $paths ) {
				$fields                = count( $slotmap[ (string) $h ] ?? array() );
				$places[ (string) $h ] = $fields + ( $fields < count( $paths ) ? 1 : 0 );
			}
			if ( $term instanceof \WP_Term ) {
				foreach ( array( $term->name, $term->description ) as $own_text ) {
					$own_unit = $this->extractor->unit( (string) $own_text );
					if ( $own_unit ) {
						$oh            = (string) $own_unit['hash'];
						$places[ $oh ] = ( $places[ $oh ] ?? 0 ) + 1;
					}
				}
			}
		} elseif ( 'loop' === $kind || 'menu' === $kind || 'form' === $kind || 'shared' === $kind ) {
			$hashes = $this->repaint->itemHashes( $id, $kind );
			if ( 'menu' === $kind ) {
				$slotmap = $this->repaint->menuSlots( (int) $id );
				foreach ( $slotmap as $h => $paths ) {
					$places[ (string) $h ] = count( $paths );
				}
			}
		} else {
			$parts   = $this->postItemParts( (int) $id );
			$hashes  = $parts['hashes'];
			$roles   = $parts['roles'];
			$labels  = $parts['labels'];
			$slotmap  = $parts['slotmap'];
			$places   = $parts['places'];
			$body_occ = $parts['body_occ'];
		}

		$listed      = 'post' === $kind && $printed ? \ZeroLingua\Translate\PrintedSet::listed( (int) $id, $lang_q, $hashes ) : null; // excepción L26051, a revisar
		$hashes      = null === $listed ? $hashes : array_values( array_unique( array_merge( $hashes, array_map( 'strval', array_keys( $listed ) ) ) ) );
		$raw_content = ( 'post' === $kind || 'component' === $kind ) ? get_post_field( 'post_content', (int) $id ) : '';
		$entry       = array(
			'pid'      => (int) $id,
			'kind'     => $kind,
			'hashes'   => $hashes,
			'roles'    => $roles,
			'labels'   => $labels,
			'slotmap'  => $slotmap,
			'places'   => $places,
			'body_occ' => $body_occ,
			'listed'   => $listed,
			'composed' => ( 'post' === $kind || 'component' === $kind ) ? $this->repaint->composedParagraphs( (int) $id ) : array(),
			'owners'   => ( 'post' === $kind || 'component' === $kind ) ? ( new \ZeroLingua\Blocks\AttributeOwners( $this->extractor ) )->of( array_values( parse_blocks( is_scalar( $raw_content ) ? (string) $raw_content : '' ) ) ) : array(),
		);
		return rest_ensure_response(
			array(
				'strings' => $this->buildItemRows( array( $entry ), $lang_q, false ),
				'slug'    => $this->slugRows( $id, $kind ),
				'at'      => $at,
				'printed' => null !== $listed,
			)
		);
	}

	/**
	 * Resolve claimed term IDs for places=1: label ("Bagger (category)") + archive URL (or «All texts» fallback).
	 *
	 * @return array<int,array{name:string,url:string,manager:bool}>
	 */
	private function termPlaces( string $raw_tids, string $lang_q ): array {
		if ( ! Authz::siteWide() ) {
			return array();
		}
		$ids = array();
		foreach ( explode( ',', $raw_tids ) as $part ) {
			$n = (int) trim( $part );
			if ( $n > 0 ) {
				$ids[ $n ] = $n;
			}
		}
		$ids = array_slice( array_values( $ids ), 0, self::MAX_BATCH_IDS );
		if ( array() === $ids ) {
			return array();
		}
		$lang = ( '' !== $lang_q ? $this->registry->get( $lang_q ) : null ) ?? $this->registry->default();
		$urls = new LocalizedUrl( $this->registry, new Routes(), new TermRoutes(), new UrlBases() );
		$out  = array();
		foreach ( $ids as $tid ) {
			$t = get_term( $tid );
			if ( ! $t instanceof \WP_Term ) {
				continue;
			}
			$tax  = get_taxonomy( $t->taxonomy );
			$kind = strtolower( (string) ( $tax instanceof \WP_Taxonomy && ! empty( $tax->labels->singular_name ) ? $tax->labels->singular_name : $t->taxonomy ) );
			$pub  = is_taxonomy_viewable( $t->taxonomy );
			$url  = $pub ? $urls->forTerm( $t, $lang ) : '';
			$out[ $tid ] = array(
				'name'    => sprintf( '%s (%s)', (string) $t->name, $kind ),
				'url'     => '' !== $url ? $url : home_url( '/?zero-lingua=1&zl_item=term%3A' . $tid ),
				'manager' => '' === $url,
			);
		}
		return $out;
	}

	/**
	 * Build item-strings rows for one or more entries with one batched set of store reads.
	 *
	 * @param array<int,array{pid:int,kind:string,hashes:string[],roles:array<string,mixed>,labels:array<string,string>,slotmap:array<string,string[]>,places:array<string,int>,body_occ:array<string,int>,listed:array<string,string|false>|null,composed:array<string,array{runs:array<int,string>,mixed:array<string,string>,recalled:array<string,string>,holed:array<int,string>}>,owners:array<string,array{owner:string,attr:string,el:int}>}> $entries
	 * @return array<int,array<string,mixed>>
	 */
	private function buildItemRows( array $entries, string $lang_q, bool $tag_post, bool $every = false ): array {
		$all_hashes = array();
		foreach ( $entries as $e ) {
			foreach ( $e['hashes'] as $h ) {
				$all_hashes[ $h ] = $h;
			}
		}
		$all_hashes = array_values( $all_hashes );
		$flags     = $this->tm->ownership()->sourceFlagsAmong( $all_hashes );
		$sources   = $flags['sources'];
		$seen      = $flags['seen'];
		$site_wide = $flags['siteWide'];
		$term_ids  = array() !== $flags['terms'] ? $this->tm->ownership()->termIdsByHashes( $flags['terms'] ) : array();
		$locked    = $flags['locked'];
		$written   = $this->tm->sources()->writtenAmong( $all_hashes, '', false );
		[ $all_tr, $raw_meta ] = $this->rows->translationsAndMeta( $all_hashes, $sources );
		$all_prev  = $this->rows->previousInOrder( $all_hashes, $sources );
		$all_meta  = Writers::named( $raw_meta );
		$set_aside = $this->tm->setAside()->setAsideFor( $all_hashes );
		$this->authz->primeApproval( $all_hashes );

		$slotted = array();
		$exts    = array();
		foreach ( $entries as $idx => $e ) {
			$pid     = $e['pid'];
			$kind    = $e['kind'];
			$slotmap = $e['slotmap'];
			$places  = $e['places'];
			$ext     = array();
			foreach ( $e['hashes'] as $hash ) {
				if ( ! isset( $sources[ $hash ] ) ) {
					continue;
				}
				$owning      = $this->tm->ownership()->owningPostIds( $hash );
				$other_posts = 'post' === $kind ? count( array_diff( $owning, $pid > 0 ? array( $pid ) : array() ) ) : 0;
				$other_terms = count( array_diff( $term_ids[ $hash ] ?? array(), 'term' === $kind && $pid > 0 ? array( $pid ) : array() ) );
				$is_global   = 'post' === $kind ? max( isset( $site_wide[ $hash ] ) ? 1 : 0, $other_terms ) : $other_terms;
				$local       = $places[ $hash ] ?? 0;
				$ext[ $hash ] = array(
					'other' => $other_posts,
					'total' => max( 1, ( $local > 0 ? $local : ( in_array( $pid, $owning, true ) ? 1 : 0 ) ) + $other_posts + $is_global ),
				);
				if ( isset( $slotmap[ $hash ] ) ) {
					$has_placed = array() !== array_filter( $slotmap[ $hash ], array( self::class, 'isPlacedSlot' ) );
					if ( $local >= 2 || $has_placed ) {
						$slotted[ $hash ] = array_values( array_unique( array_merge( $slotted[ $hash ] ?? array(), $slotmap[ $hash ] ) ) );
					}
				}
			}
			$exts[ $idx ] = $ext;
		}
		$slot_rows = $this->tm->rows()->slotRowsFor( $slotted );

		$strings = array();
		foreach ( $entries as $idx => $e ) {
			$pid      = $e['pid'];
			$kind     = $e['kind'];
			$roles    = $e['roles'];
			$labels   = $e['labels'];
			$slotmap  = $e['slotmap'];
			$places   = $e['places'];
			$ext      = $exts[ $idx ] ?? array();
			$body_occ = $e['body_occ'];
			$listed   = $e['listed'];
			$composed = $e['composed'];
			$owners   = $e['owners'];
			$gen_exc    = 'post' === $kind ? $this->status->generatedExcerptHash( $pid ) : '';
			$field_meta = array();
			if ( 'term' !== $kind && array() !== $labels ) {
				$fkeys = array();
				foreach ( $labels as $lh => $lk ) {
					$lks = (string) $lk;
					if ( ! isset( $roles[ $lh ] ) && ! \ZeroLingua\Seo\SeoPlugin::ownsMetaPath( $lks ) ) {
						$fkeys[ $lks ] = true;
					}
				}
				if ( array() !== $fkeys ) {
					$stats = $this->tm->sources()->postMetaFieldStats( array_keys( $fkeys ) );
					$provs = \ZeroLingua\Admin\Settings::customFieldProviders();
					foreach ( array_keys( $fkeys ) as $fk ) {
						$field_meta[ $fk ] = array(
							'provider' => $provs[ $fk ] ?? 'native',
							'posts'    => (int) ( $stats[ $fk ]['posts'] ?? 0 ),
						);
					}
				}
			}

			foreach ( $e['hashes'] as $hash ) {
				if ( ! isset( $sources[ $hash ] ) ) {
					continue;
				}
				$verdict = $this->extractor->verdict( (string) $sources[ $hash ] );
				$kept    = ! Extractor::isUrlOverrideCandidate( (string) $sources[ $hash ] ) && $this->tm->reader()->keptInOriginal( $kind . ':' . $pid, (string) $hash ); // no translation is served here; a link's address or an image, yes
				$row     = array(
					'hash'         => $hash,
					'source'       => $sources[ $hash ],
					'translations' => $all_tr[ $hash ] ?? array(),
					'previous'     => (object) ( $all_prev[ $hash ] ?? array() ),
					'meta'         => $all_meta[ $hash ] ?? array(),
					'machine'      => Extractor::MACHINE === $verdict,
					'pages'        => count( $this->tm->ownership()->owningPostIds( $hash ) ),
					// …and which, for the card's places on other pages (L27609); never more than 12.
					'pageIds'      => array_slice( $this->tm->ownership()->owningPostIds( $hash ), 0, 12 ),
					'places'       => (int) ( $ext[ $hash ]['total'] ?? max( 1, (int) ( $places[ $hash ] ?? 1 ) ) ),
					'from'         => $listed[ $hash ] ?? null,
					'figure'       => Extractor::FIGURE === $verdict,
					'inline'       => $this->rows->inlineShape( (string) $sources[ $hash ], ! isset( $seen[ $hash ] ) ),
					'locked'       => $kept || isset( $locked[ $hash ] ),
					'kept'         => $kept ? array( 'locked' => isset( $locked[ $hash ] ), 'lockable' => $this->authz->canApproveHash( $hash ) ) : null, // what it is in any other page
					'written'      => $written[ $hash ] ?? '',
					'lockable'     => ! $kept && $this->authz->canApproveHash( $hash ),
					'seen'         => isset( $seen[ $hash ] ),
					'excerpt'      => 'post' === $kind && $hash === $gen_exc,
					'attrOf'       => $owners[ $hash ] ?? null,
					// …and whether the body says it: -1 where the title or the excerpt does too, for unmarked on the page it may be either.
					'inBody'       => empty( $body_occ[ $hash ] ) ? 0 : ( array_intersect( array( 'post:' . $pid . ':title', 'post:' . $pid . ':excerpt' ), $slotmap[ $hash ] ?? array() ) ? -1 : 1 ),
				);
				if ( ! empty( $term_ids[ $hash ] ) ) {
					$row['termIds'] = array_slice( $term_ids[ $hash ], 0, 12 );
				}
				if ( $tag_post ) {
					$row['post'] = $pid;
				}
				if ( isset( $set_aside[ $hash ] ) ) {
					$row['setAside'] = self::setAsideWire( $set_aside[ $hash ], (string) $sources[ $hash ], '' );
				}
				if ( isset( $composed[ $hash ] ) ) {
					$row['runs']     = $composed[ $hash ]['runs'];
					$row['mixed']    = $composed[ $hash ]['mixed'];
					$row['recalled'] = $composed[ $hash ]['recalled'];
					$row['holed']    = $composed[ $hash ]['holed'];
				}
				if ( isset( $labels[ $hash ] ) ) {
					$fkey        = (string) $labels[ $hash ];
					$row['role'] = $fkey;
					if ( 'term' !== $kind && ! isset( $roles[ $hash ] ) && ! \ZeroLingua\Seo\SeoPlugin::ownsMetaPath( $fkey ) ) {
						$row['field'] = array( 'key' => $fkey, 'ns' => 'meta' );
						if ( isset( $field_meta[ $fkey ] ) ) {
							$row['fieldMeta'] = $field_meta[ $fkey ];
						}
					}
				}
				if ( isset( $roles[ $hash ] ) ) {
					$row['seo'] = $roles[ $hash ];
				}
				$strings[] = $row;

				$local_n = (int) ( $places[ $hash ] ?? 0 );
				$other_n = (int) ( $ext[ $hash ]['other'] ?? 0 );
				foreach ( $slotmap[ $hash ] ?? array() as $path ) {
					$path      = (string) $path;
					$own       = $slot_rows[ $hash ][ $path ]['translations'] ?? array();
					$is_placed = self::isPlacedSlot( $path );
					if ( str_starts_with( $path, 'post:' ) ) {
						if ( array() === $own ) {
							if ( 1 === preg_match( '/^post:\d+:\d+$/', $path ) ) {
								$same_field = in_array( 'post:' . $pid . ':title', $slotmap[ $hash ] ?? array(), true )
									|| in_array( 'post:' . $pid . ':excerpt', $slotmap[ $hash ] ?? array(), true );
								if ( ( $body_occ[ $hash ] ?? 0 ) < 2 && ! $same_field && $other_n < 1 ) {
									continue;
								}
							} elseif ( str_ends_with( $path, ':field' ) ) { // on this page alone, the field's own path says it already
								if ( $other_n < 1 || isset( $roles[ $hash ] ) ) {
									continue;
								}
							} elseif ( 1 === preg_match( '/^post:\d+:(?:title|excerpt)$/', $path ) ) {
								if ( ( ( $body_occ[ $hash ] ?? 0 ) < 1 && $other_n < 1 ) || isset( $roles[ $hash ] ) ) {
									continue;
								}
							} else {
								// Legacy whole-post `post:<id>` appears only when it holds an existing override.
								continue;
							}
						}
						$shared_n = (int) ( $ext[ $hash ]['total'] ?? max( 2, $local_n ) );
					} else {
						$shared_n = ( $is_placed && $other_n > 0 ) ? (int) ( $ext[ $hash ]['total'] ?? max( 2, $local_n + $other_n ) ) : $local_n;
						if ( $shared_n < 2 && array() === $own && ! $every ) {
							continue;
						}
					}
					$effective = $row['translations'];
					foreach ( $own as $own_lang => $own_text ) {
						$effective[ $own_lang ] = $own_text;
					}
					$slot_meta      = $slot_rows[ $hash ][ $path ]['meta'] ?? array();
					if ( array() !== $slot_meta ) {
						$slot_meta = Writers::named( array( $hash => $slot_meta ) )[ $hash ] ?? $slot_meta;
					}
					$effective_meta = $row['meta'];
					foreach ( $own as $own_lang => $unused_text ) {
						if ( isset( $slot_meta[ $own_lang ] ) ) {
							$effective_meta[ $own_lang ] = $slot_meta[ $own_lang ];
						}
					}
					$slot_row = array(
						'hash'         => $hash,
						'slot'         => $path,
						'source'       => $sources[ $hash ],
						'translations' => $effective,
						'from'         => $row['from'],
						'meta'         => $effective_meta,
						'machine'      => $row['machine'],
						'figure'       => $row['figure'],
						'locked'       => $row['locked'],
						'kept'         => $row['kept'],
						'written'      => $row['written'],
						'lockable'     => $row['lockable'],
						'seen'         => $row['seen'],
						'role'         => $path,
						'slotOwn'      => array_keys( $own ),
						'inherits'     => array() === $own,
						'shared'       => max( 2, $shared_n ),
						'setAside'     => self::setAsideWire( $set_aside[ $hash ] ?? array(), (string) $sources[ $hash ], Gates::slotContext( $path ) ),
					);
					if ( 1 === preg_match( '/^post:\d+:\d+$/', $path ) && ( $body_occ[ $hash ] ?? 0 ) > 1 ) {
						$slot_row['occTotal'] = (int) $body_occ[ $hash ];
					}
					if ( ! empty( $term_ids[ $hash ] ) ) {
						$slot_row['termIds'] = array_slice( $term_ids[ $hash ], 0, 12 );
					}
					if ( $tag_post ) {
						$slot_row['post'] = $pid;
					}
					$strings[] = $slot_row;
				}
			}
		}
		return ( new \ZeroLingua\AI\Glossary() )->withHits( $this->rows->withMedia( $this->rows->withServedHrefs( $this->reviewRows( $strings ), $lang_q ), $lang_q ), $lang_q );
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	private function reviewRows( array $rows ): array {
		$uid = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		return ReviewerInvite::isMagicReviewer( $uid ) ? self::clipReviewRows( $rows, $this->registry ) : $rows;
	}

	/**
	 * Keep only languages granted to an invited reviewer across every per-language map and list.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	public static function clipReviewRows( array $rows, Registry $registry ): array {
		$uid = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		if ( ! ReviewerInvite::isMagicReviewer( $uid ) ) {
			return $rows;
		}
		$allowed_list = ( new ReviewerInvite( $registry ) )->allowedLanguagesForUser( $uid );
		$allowed      = array_flip( $allowed_list );
		foreach ( $rows as &$row ) {
			foreach ( array( 'translations', 'meta', 'setAside', 'previous', 'recalled', 'mixed' ) as $key ) {
				if ( isset( $row[ $key ] ) ) {
					$values      = array_intersect_key( (array) $row[ $key ], $allowed );
					$row[ $key ] = 'previous' === $key ? (object) $values : $values;
				}
			}
			if ( is_array( $row['slotOwn'] ?? null ) ) {
				$row['slotOwn']  = array_values( array_intersect( $row['slotOwn'], $allowed_list ) );
				$row['inherits'] = array() === $row['slotOwn'];
			}
			if ( is_array( $row['holed'] ?? null ) ) {
				$row['holed'] = array_values( array_intersect( $row['holed'], $allowed_list ) );
			}
		}
		return $rows;
	}

	private static function isPlacedSlot( string $slot ): bool {
		return str_starts_with( $slot, 'menu:' ) || str_starts_with( $slot, 'bricks:' ) || str_starts_with( $slot, 'elementor:' ) || str_starts_with( $slot, 'post:' );
	}

	/**
	 * A slot map without the SEO plugins' keys (PLAN-DEUDA D33): the SEO output declares no slot, so an override
	 * there changed nothing. Keys come from SeoPlugin::ownsMetaPath; a hash left with no path is dropped.
	 *
	 * @param array<string,string[]> $slotmap
	 * @return array<string,string[]>
	 */
	private static function withoutSeoKeys( array $slotmap ): array {
		$out = array();
		foreach ( $slotmap as $hash => $paths ) {
			$fields = array_values( array_filter( $paths, static fn( $path ): bool => ! SeoPlugin::ownsMetaPath( (string) $path ) ) );
			if ( array() !== $fields ) {
				$out[ (string) $hash ] = $fields;
			}
		}
		return $out;
	}

	/**
	 * One row's set-aside texts for the panel, by language and this slot, with who wrote them and whether they
	 * were served.
	 *
	 * @param array<int,array<string,mixed>> $entries setAsideFor() entries of this key
	 * @return array<string,array<int,array{id:string,text:string,usable:bool,origin:string,review:string,locked:bool,why:string}>> lang => entries
	 */
	public static function setAsideWire( array $entries, string $source, string $context ): array {
		$out = array();
		foreach ( $entries as $entry ) {
			if ( self::str( $entry['context'] ?? '' ) !== $context ) {
				continue;
			}
			$text         = self::str( $entry['text'] ?? '' );
			$dressed      = InlineHtml::withSourceTags( $source, $text, InlineHtml::parseOrder( InlineHtml::markOrder( $source, $text ) ) );
			$entry_lang   = self::str( $entry['lang'] ?? '' );
			$entry_origin = self::str( $entry['origin'] ?? '' );
			$entry_review = self::str( $entry['review'] ?? '' );
			$why_fallback = ( 'import' === $entry_origin && 'draft' === $entry_review && ( $entry['hash'] ?? null ) === ( $entry['old'] ?? '' ) && ( $entry['updated_at'] ?? null ) === ( $entry['at'] ?? '' ) ) ? 'wpml' : '';
			$out[ $entry_lang ][] = array(
				'id'     => self::str( $entry['id'] ?? '' ),
				'text'   => null === $dressed ? $text : $dressed,
				'usable' => null !== $dressed,
				'origin' => $entry_origin,
				'review' => $entry_review,
				'locked' => ! empty( $entry['locked'] ),
				// WHY: '' two old keys collided, `markup` its marks no longer fit (MarkupSetAside), `wpml` what WPML
				// served (Wpml\Import::storeAside; one stored before 13-10 is known by its shape: no why, import draft, set aside as written).
				'why'    => isset( $entry['why'] ) ? self::str( $entry['why'] ) : $why_fallback,
			);
		}
		return $out;
	}

	/**
	 * The translated ADDRESS of an item per language: beside the strings (a slug lives in meta, with no review,
	 * origin, lock or AI).
	 *
	 * @param int|string|array<int,string> $id
	 * @return array<string,mixed>
	 */
	private function slugRows( $id, string $kind ): array {
		// TERMS ARE ASKED FIRST: `isOwnerless()` means «no owning POST» (authorization), and
		// lists `term`; it does NOT mean «addresses nothing» — a term's archive is the address
		// this describes. Read the other way, every term got an empty payload (as slugImpact()).
		$oid = (int) $id;

		if ( 'term' !== $kind && PanelRepaint::isOwnerless( $kind ) ) {
			return array();
		}

		if ( 'term' === $kind ) {
			$term = get_term( $oid );
			if ( ! $term instanceof \WP_Term ) {
				return array();
			}
			$tax       = get_taxonomy( $term->taxonomy );
			$editable  = (bool) ( $tax && current_user_can( (string) ( $tax->cap->manage_terms ?? 'manage_categories' ) ) );
			$overrides = get_term_meta( $oid, TermRoutesCollector::OVERRIDES_META, true );
			$store     = new TermRoutes();
			// The SOURCE slug, so the panel can show this the way it shows a string:
			// the original above, the translation below. Without it the field would be
			// the only editable thing in the manager with nothing to compare against.
			$source    = (string) $term->slug;
			$name      = (string) $term->name;
			$url       = ( new LocalizedUrl( $this->registry, new Routes(), new TermRoutes(), new UrlBases() ) )->forTerm( $term, $this->registry->default() );
		} else {
			$post = get_post( $oid );
			// A non-routable type has no address, and the static front page serves at
			// the bare language root — it has no slug in any language, so a field for
			// one would be a control with nothing behind it.
			if ( ! $post || ! is_post_type_viewable( (string) $post->post_type ) || RoutesCollector::isFrontPage( $oid ) ) {
				return array();
			}
			$editable  = $this->authz->canSlugPost( $oid );
			$overrides = get_post_meta( $oid, RoutesCollector::OVERRIDES_META, true );
			$store     = new Routes();
			$source    = (string) $post->post_name;
			$name      = (string) $post->post_title;
			$url       = ( new LocalizedUrl( $this->registry, new Routes(), new TermRoutes(), new UrlBases() ) )->forPost( $oid, $this->registry->default(), \ZeroLingua\Frontend\LinkLocalizer::sourcePermalink( $oid ) );
		}
		$overrides = is_array( $overrides ) ? $overrides : array();

		$uid     = get_current_user_id();
		$allowed = ReviewerInvite::isMagicReviewer( $uid )
			? array_flip( ( new ReviewerInvite( $this->registry ) )->allowedLanguagesForUser( $uid ) )
			: null;
		$langs = array();
		foreach ( $this->registry->enabled() as $lang ) {
			if ( ! empty( $lang['default'] ) ) {
				continue;
			}
			$code = self::str( $lang['code'] ?? '' );
			if ( null !== $allowed && ! isset( $allowed[ $code ] ) ) {
				continue;
			}
			$path           = (string) ( $store->pathFor( $oid, $code ) ?? '' );
			$langs[ $code ] = array(
				'override' => (string) ( $overrides[ $code ] ?? '' ),
				'served'   => '' !== $path ? (string) substr( strrchr( '/' . $path, '/' ) ?: '', 1 ) : '',
				'auto'     => isset( $overrides[ $code ] ) ? $this->term_routes_collector->translatedSlug( $name, $code, 'term' === $kind ? PostAbsent::TERM : PostAbsent::POST, $oid ) : null,
			);
		}

		return array(
			'kind'     => $kind,
			'id'       => $oid,
			'editable' => $editable,
			'source'   => $source,
			'url'      => $url,
			'langs'    => $langs,
		);
	}

	/**
	 * Title strings of every published public post the caller may edit, so dynamic title
	 * renders ({item.title}, {post.title}) become in-place segments. Cheap: a title hash
	 * needs no parse, and the gate is item-strings' edit_post.
	 */
	public function feTitles(): \WP_REST_Response {
		$at  = TranslationRows::databaseNow(); // L25339, as item-strings
		$ids = get_posts(
			array(
				'post_type'        => \ZeroLingua\Seo\OriginalOnly::owedTitleTypes(),
				'post_status'      => 'publish',
				'numberposts'      => 300,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		// The posts in one read (`fields => ids` leaves the cache cold, and the loop below
		// reads each title): up to 300 get_post() queries on a panel that re-fetches this
		// route after every save (zl-shard-9, 2026-09-28: 92 → 182 → 272 statements as the
		// site grew by 30 and 60 posts).
		_prime_post_caches( array_map( 'intval', $ids ), false, false );
		$hashes = array();
		foreach ( $ids as $id ) {
			if ( ! Authz::canEditPost( (int) $id ) ) {
				continue;
			}
			$post = get_post( (int) $id );
			$unit = $post ? $this->extractor->unit( (string) $post->post_title ) : null;
			if ( $unit ) {
				$hashes[ $unit['hash'] ] = true;
			}
		}
		$hashes   = array_keys( $hashes );
		$flags    = $this->tm->ownership()->sourceFlagsAmong( $hashes );
		$sources  = $flags['sources'];
		$locked   = $flags['locked'];
		$written  = $this->tm->sources()->writtenAmong( $hashes, '', false ); // the language each is written in (L27077)
		[ $all_tr, $raw_meta ] = $this->rows->translationsAndMeta( $hashes, $sources );
		$all_prev = $this->rows->previousInOrder( $hashes, $sources );
		$all_meta = Writers::named( $raw_meta );
		$seen     = $flags['seen'];
		$term_ids = array() !== $flags['terms'] ? $this->tm->ownership()->termIdsByHashes( $flags['terms'] ) : array();
		// `lockable` below asks canApproveHash() per row — owners primed once (`global_memo` already filled above).
		$this->authz->primeApproval( $hashes );
		$strings = array();
		foreach ( $hashes as $hash ) {
			if ( ! isset( $sources[ $hash ] ) ) {
				continue;
			}
			$verdict   = $this->extractor->verdict( (string) $sources[ $hash ] );
			$owning    = $this->tm->ownership()->owningPostIds( $hash );
			$tids      = $term_ids[ $hash ] ?? array();
			$strings[] = array(
				'hash'         => $hash,
				'source'       => $sources[ $hash ],
				'translations' => $all_tr[ $hash ] ?? array(),
				'previous'     => (object) ( $all_prev[ $hash ] ?? array() ), // what the page serves meanwhile (L26423)
				'meta'         => $all_meta[ $hash ] ?? array(),
				// Same server-stamped verdict item-strings carries. A title is prose in every sane site, but the
				// fe map is built from BOTH routes' rows and reads one shape.
				'machine'      => Extractor::MACHINE === $verdict,
				'figure'       => Extractor::FIGURE === $verdict,
				// The row's own inline structure, when it has one. Empty for prose, which
				// is nearly every row: no surface pays for this rail unless it must.
				'inline'       => $this->rows->inlineShape( (string) $sources[ $hash ], ! isset( $seen[ $hash ] ) ),
				// …and for the same reason, the lock. A locked string is not work
				// either, so the bar's piles must skip it exactly as they skip a
				// machine value — otherwise the number offers a button the AI gate
				// refuses, which is the one thing that bar may never do.
				'locked'       => isset( $locked[ $hash ] ),
				'written'      => $written[ $hash ] ?? '',
				// Whether this caller may change the lock, as its twin sends: these rows are
				// titles, whose lock moves a public address.
				'lockable'     => $this->authz->canApproveHash( $hash ),
				'pages'        => count( $owning ),
				'pageIds'      => array_slice( $owning, 0, 12 ),
				'termIds'      => array_slice( $tids, 0, 12 ),
				'places'       => max( 1, count( $owning ) + count( $tids ) ),
				// THE ROW WAS READ OFF A FINISHED PAGE — see item-strings.
				'seen'         => isset( $seen[ $hash ] ),
			);
		}
		return rest_ensure_response( array( 'strings' => $this->reviewRows( $strings ), 'at' => $at ) );
	}

	/**
	 * Leftover page texts matched to global rows whose source carries a `#variable`.
	 *
	 * @param string[]           $texts   The page's unaccounted-for texts.
	 * @param array<string,int|bool> $claimed Hashes the exact pass actually claimed.
	 * @return array<string,string> hash => the text as the page shows it
	 */
	private function variableMatches( array $texts, array $claimed ): array {
		$rows = $this->tm->ownership()->globalWithVariables();
		if ( ! $rows ) {
			return array();
		}
		// Only the texts the exact pass could not place: a text that already IS a row
		// is that row, and re-matching it by pattern is how one string would arrive
		// twice under two hashes.
		$left = array();
		foreach ( $texts as $text ) {
			$unit = $this->extractor->unit( $text );
			if ( $unit && isset( $claimed[ (string) $unit['hash'] ] ) ) {
				continue;
			}
			$left[] = $text;
		}
		if ( ! $left ) {
			return array();
		}
		$patterns = array();
		foreach ( $rows as $hash => $source ) {
			$parts = preg_split( '/#[a-zA-Z_][a-zA-Z0-9_]*/', $source );
			if ( ! is_array( $parts ) || count( $parts ) < 2 ) {
				continue;
			}
			// A variable stands for a NON-EMPTY run: an empty match would let
			// «I consent to  storing» claim a row it is not.
			$quoted                     = array_map( static fn( $p ) => preg_quote( $p, '/' ), $parts );
			$patterns[ (string) $hash ] = '/^' . implode( '.+?', $quoted ) . '$/su';
		}
		$out = array();
		foreach ( $left as $text ) {
			$hit = '';
			foreach ( $patterns as $hash => $re ) {
				if ( ! preg_match( $re, trim( $text ) ) ) {
					continue;
				}
				if ( '' !== $hit ) {
					$hit = '';
					break; // two rows claim it: no station rather than the wrong one
				}
				$hit = (string) $hash;
			}
			if ( '' !== $hit && ! isset( $out[ $hit ] ) ) {
				$out[ $hit ] = trim( $text );
			}
		}
		return $out;
	}

	/**
	 * The site-global strings a served page paints (form labels, menu words, site title) in the bar's map shape:
	 * global rows have no membership in the post.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function feGlobals( $request ): \WP_REST_Response {
		$at     = TranslationRows::databaseNow(); // L25339, as item-strings
		$lang   = sanitize_key( self::str( $request->get_param( 'lang' ) ) );
		$raw_tx = (array) $request->get_param( 'texts' );
		$texts  = array();
		foreach ( $raw_tx as $t ) {
			$s = self::str( $t );
			if ( '' !== $s && '0' !== $s ) {
				$texts[ $s ] = $s;
			}
		}
		// Bounded by the page, and then bounded again: a document with ten thousand
		// text nodes is somebody's log viewer, not a page being translated.
		$texts = array_slice( array_values( $texts ), 0, 400 );

		$by_hash = array();
		foreach ( $texts as $text ) {
			$unit = $this->extractor->unit( $text, \ZeroLingua\Blocks\MediaLibrary::looksLikeImageUrl( $text ) );
			if ( $unit ) {
				$by_hash[ (string) $unit['hash'] ] = true;
			}
		}
		// `said`: what somebody clicked, brought after the page; it may be a translation already.
		foreach ( $request->get_param( 'said' ) ? $this->tm->rows()->hashesSaying( $texts, $lang ) : array() as $among ) {
			$by_hash += array_fill_keys( $among, true );
		}
		// Menu item slots visible on this page (`menu:<id>`): resolve at source so overridden menu
		// labels still match their source hash even when the override differs from source and generic.
		$menu_ids = array();
		foreach ( array_slice( (array) $request->get_param( 'slots' ), 0, 200 ) as $raw_slot ) {
			if ( is_string( $raw_slot ) && 1 === preg_match( '/^menu:([1-9][0-9]*)$/', trim( $raw_slot ), $sm ) ) {
				$menu_ids[] = (int) $sm[1];
			}
		}
		$menu_slots   = array() !== $menu_ids ? $this->repaint->menuSlotsForIds( $menu_ids ) : array();
		$menu_slotmap = array();
		foreach ( $menu_slots as $ms ) {
			$by_hash[ $ms['hash'] ]        = true;
			$menu_slotmap[ $ms['hash'] ][] = $ms['slot'];
		}
		if ( ! $by_hash ) {
			return rest_ensure_response( array( 'strings' => array(), 'at' => $at ) );
		}
		// GLOBAL ONLY. A row that belongs to a post reaches the bar through that
		// post's own payload; answering with it here would put the same station on
		// the page twice, from two sources that can disagree.
		// What visitors wrote is on the page but is no work of it (Producer::VISITOR): no station.
		$hashes = $this->tm->ownership()->globalAmong( array_keys( $by_hash ), false );
		// Texts no hash can find: a host that expands `#variables` in the browser (WS
		// Form) paints words its stored source lacks (L4652). Matched by pattern against
		// rows with a variable, only when EXACTLY ONE matches. Fed the hashes that actually
		// matched, never `$by_hash` (which would leave nothing to match).
		$expanded = $this->variableMatches( $texts, array_flip( $hashes ) );
		$hashes   = array_values( array_unique( array_merge( $hashes, array_keys( $expanded ) ) ) );
		if ( ! $hashes ) {
			return rest_ensure_response( array( 'strings' => array(), 'at' => $at ) );
		}

		$flags    = $this->tm->ownership()->sourceFlagsAmong( $hashes );
		$sources  = $flags['sources'];
		$locked   = $flags['locked'];
		$written  = $this->tm->sources()->writtenAmong( $hashes, '', false ); // the language each is written in (L27077)
		[ $all_tr, $raw_meta ] = $this->rows->translationsAndMeta( $hashes, $sources );
		$all_prev = $this->rows->previousInOrder( $hashes, $sources );
		$all_meta = Writers::named( $raw_meta );
		$seen     = $flags['seen'];
		$term_ids = array() !== $flags['terms'] ? $this->tm->ownership()->termIdsByHashes( $flags['terms'] ) : array();
		// `lockable` below asks canApproveHash() per row — owners primed once (`global_memo` already filled above).
		$this->authz->primeApproval( $hashes );
		$slot_rows = array() !== $menu_slotmap ? $this->tm->rows()->slotRowsFor( array_intersect_key( $menu_slotmap, $sources ) ) : array();
		$strings   = array();
		foreach ( $hashes as $hash ) {
			if ( ! isset( $sources[ $hash ] ) ) {
				continue;
			}
			// THE SAME ROW SHAPE the other two routes send, field for field. The bar's
			// map is built from all of them and reads ONE shape — a third shape here
			// would be a third place for a verdict to go missing, which is exactly how
			// `lockable` came to be absent from fe-titles for a whole release.
			$verdict = $this->extractor->verdict( (string) $sources[ $hash ] );
			$tids    = $term_ids[ $hash ] ?? array();
			$row     = array(
				'hash'         => $hash,
				'source'       => $sources[ $hash ],
				// WHAT THE PAGE SHOWS, when that is not the source. The walker keys its
				// map by what the DOM says; without this the row would come back and
				// still never be found — the same bug, one layer further in.
				'shown'        => $expanded[ $hash ] ?? '',
				'translations' => $all_tr[ $hash ] ?? array(),
				'previous'     => (object) ( $all_prev[ $hash ] ?? array() ), // what the page serves meanwhile (L26423)
				'meta'         => $all_meta[ $hash ] ?? array(),
				'machine'      => Extractor::MACHINE === $verdict,
				'figure'       => Extractor::FIGURE === $verdict,
				// The row's own inline structure, when it has one. Empty for prose, which
				// is nearly every row: no surface pays for this rail unless it must.
				'inline'       => $this->rows->inlineShape( (string) $sources[ $hash ], ! isset( $seen[ $hash ] ) ),
				'locked'       => isset( $locked[ $hash ] ),
				'written'      => $written[ $hash ] ?? '',
				// The authorization the bar must not re-derive. `is_global` is the
				// SECURITY frontier — a row nobody owns is approved at editor tier — so
				// this is the server's answer and the only one the card consults.
				'lockable'     => $this->authz->canApproveHash( $hash ),
				'pages'        => count( $this->tm->ownership()->owningPostIds( $hash ) ),
				'pageIds'      => array_slice( $this->tm->ownership()->owningPostIds( $hash ), 0, 12 ),
				'termIds'      => array_slice( $tids, 0, 12 ),
				'places'       => max( 1, count( $this->tm->ownership()->owningPostIds( $hash ) ) + max( 1, count( $menu_slotmap[ $hash ] ?? array() ), count( $tids ) ) ),
				// …and what the card has to SAY before anybody approves: this string is
				// served wherever it is painted, so translating it here changes the whole
				// site. A person must know that before, not after.
				'siteWide'     => true,
				// THE ROW WAS READ OFF A FINISHED PAGE — see item-strings.
				'seen'         => isset( $seen[ $hash ] ),
			);
			$strings[] = $row;
			foreach ( $menu_slotmap[ $hash ] ?? array() as $path ) {
				$own = $slot_rows[ $hash ][ (string) $path ]['translations'] ?? array();
				if ( array() === $own ) {
					continue;
				}
				$effective      = $row['translations'];
				$effective_meta = $row['meta'];
				$slot_meta      = $slot_rows[ $hash ][ (string) $path ]['meta'] ?? array();
				if ( array() !== $slot_meta ) {
					$slot_meta = Writers::named( array( $hash => $slot_meta ) )[ $hash ] ?? $slot_meta;
				}
				foreach ( $own as $own_lang => $own_text ) {
					$effective[ $own_lang ] = $own_text;
					if ( isset( $slot_meta[ $own_lang ] ) ) {
						$effective_meta[ $own_lang ] = $slot_meta[ $own_lang ];
					}
				}
				$strings[] = array(
					'hash'         => $hash,
					'slot'         => (string) $path,
					'source'       => $sources[ $hash ],
					'translations' => $effective,
					'meta'         => $effective_meta,
					'machine'      => $row['machine'],
					'figure'       => $row['figure'],
					'locked'       => $row['locked'],
					'written'      => $row['written'],
					'lockable'     => $row['lockable'],
					'siteWide'     => true,
					'seen'         => $row['seen'],
					'role'         => (string) $path,
					'slotOwn'      => array_keys( $own ),
					'inherits'     => false,
				);
			}
		}
		return rest_ensure_response( array( 'strings' => $this->rows->withMedia( $this->reviewRows( $strings ), $lang ), 'lang' => $lang, 'at' => $at ) );
	}

	/**
	 * permission_callback for /history: who may work on the hash may read its history
	 * (Authz::canTranslateHash), so a known hash is no oracle into who edits private content.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function canReadHistoryReq( $request ): bool {
		return Authz::translator() && $this->authz->canTranslateHash( RequestText::param( $request, 'hash' ) );
	}

	/**
	 * /history: one translation's changes, newest first, each `by` named as `who`.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function history( $request ): \WP_REST_Response {
		$hash    = RequestText::param( $request, 'hash' );
		$lang    = sanitize_key( RequestText::param( $request, 'lang' ) );
		$entries = $this->tm->history()->of( $hash, $lang, Gates::slotContext( RequestText::param( $request, 'slot' ) ) );
		return rest_ensure_response( array( 'entries' => array_values( Writers::named( array( $hash => $entries ) )[ $hash ] ?? array() ) ) );
	}

	/**
	 * permission_callback for /item-strings, so a known hash is no oracle into private
	 * content: kind=post needs edit access to that post; kind=string an ownerless hash or
	 * edit access to an owning post; loops are site-global.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function canReadItemReq( $request ): bool {
		if ( ! Authz::translator() ) {
			return false;
		}
		// RAW params, not validated ones: core's rest_send_allow_header() calls every
		// permission callback of the route again after the response — also after the
		// args layer answered 400 — so `kind[]=post` arrived here as an array and the
		// (string) cast was a warning (logged-in crawl on zl-shard-4, 2026-09-28). The same
		// holds for every can*Req in this class; they read text through Core\RequestText.
		$kind   = sanitize_key( RequestText::param( $request, 'kind' ) );
		$raw_id = RequestText::param( $request, 'id' );
		if ( 'string' === $kind ) {
			return $this->authz->canTranslateHash( $raw_id );
		}
		// Site-global containers (loop, term, menu): their `id` is not a post, so
		// edit_post() would ask about an unrelated post. The site-wide tier is their gate.
		if ( PanelRepaint::isOwnerless( $kind ) ) {
			return Authz::siteWide();
		}
		if ( '' === $raw_id && '' !== RequestText::param( $request, 'tids' ) ) {
			return Authz::siteWide();
		}
		$batch = self::batchPostIds( $kind, $raw_id );
		if ( array() !== $batch ) {
			_prime_post_caches( $batch, false, false );
			foreach ( $batch as $pid ) {
				if ( Authz::canEditPost( $pid ) ) {
					return true;
				}
			}
			return false;
		}
		return Authz::canEditPost( (int) $raw_id );
	}

	private static function str( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
