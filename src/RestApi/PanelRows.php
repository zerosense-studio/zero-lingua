<?php
/**
 * The rows a panel payload is made of: their stored translations in the source's tags, their inline shape,
 * where their links go, and the seen-text check (L25339) (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\InternalLinks;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\TermRoutes;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\InlineHtml;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Translate\SeenText;

final class PanelRows {

	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly Registry $registry,
		private readonly ?\ZeroLingua\Lang\Availability $availability = null
	) {}

	/**
	 * SeenText::check() on the row the panel addressed (L25339).
	 *
	 * @return array{bound:?string,changed:?string,row:array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updated_at:string}|null}
	 */
	public function seenCheck( string $hash, string $lang, string $slot, string $seen, bool $approved_too = false ): array {
		$row = $this->tm->rows()->rowForUndo( $hash, $lang, '' === $slot ? null : $slot );
		return SeenText::check(
			$row,
			$seen,
			fn(): ?string => '' === $slot ? ( $this->translationsInOrder( array( $hash ), $this->tm->rows()->sourcesForHashes( array( $hash ) ) )[ $hash ][ $lang ] ?? null ) : null,
			$approved_too
		) + array( 'row' => $row );
	}

	/**
	 * `inline.served`: where the page sends each link of a markup row in the bar's language (source href => served
	 * href, only those that differ).
	 *
	 * @param array<int,array<string,mixed>> $strings
	 * @return array<int,array<string,mixed>>
	 */
	public function withServedHrefs( array $strings, string $lang ): array {
		$row = '' !== $lang ? $this->registry->get( $lang ) : null;
		if ( null === $row || empty( $row['enabled'] ) || $this->registry->servesBare( $row ) ) {
			return $strings;
		}
		$by   = array();
		$solo = array();
		$all  = array();
		foreach ( $strings as $i => $s ) {
			$inline = is_array( $s['inline'] ?? null ) ? $s['inline'] : array();
			$tags   = is_array( $inline['tags'] ?? null ) ? array_values( $inline['tags'] ) : array();
			foreach ( $tags as $k => $tag ) {
				$href = self::hrefOfTag( is_scalar( $tag ) ? (string) $tag : '' );
				if ( null !== $href ) {
					$by[ $i ][ $k + 1 ] = $href;
					$all[ $href ]       = true;
				}
			}
			// Standalone link rows (machine URLs): localize in the same batch so the bar matches
			// router-localized internal `<a href>` elements and can restore them on reset.
			if ( ! empty( $s['machine'] ) && is_string( $s['source'] ?? null ) && Extractor::isUrlOverrideCandidate( $s['source'] ) ) {
				$src          = trim( $s['source'] );
				$solo[ $i ]   = $src;
				$all[ $src ]  = true;
			}
		}
		if ( array() === $all ) {
			return $strings;
		}
		$routes = new Routes();
		$routes->preload( $lang ); // one query, and every route lookup below is a memo hit
		$term_routes = new TermRoutes();
		$bases       = new UrlBases();
		$links       = new InternalLinks( $this->registry, $routes, $term_routes, new LocalizedUrl( $this->registry, $routes, $term_routes, $bases ), $bases, null, null, $this->availability ?? null );
		$served      = $links->localizeAll( array_map( 'strval', array_keys( $all ) ), $row );
		foreach ( $solo as $i => $src ) {
			if ( isset( $served[ $src ] ) ) {
				$strings[ $i ]['servedHref'] = $served[ $src ];
			}
		}
		// …and the destinations a person chose for this language (one query for the lot).
		$chosen = array() === $by ? array() : $this->tm->gates()->linkRowsFor( array_map( static fn( int $i ): string => is_scalar( $strings[ $i ]['hash'] ?? null ) ? (string) $strings[ $i ]['hash'] : '', array_keys( $by ) ), $lang );
		foreach ( $by as $i => $hrefs ) {
			$map    = array_intersect_key( $served, array_flip( $hrefs ) );
			$inline = is_array( $strings[ $i ]['inline'] ?? null ) ? $strings[ $i ]['inline'] : array();
			if ( array() !== $map ) {
				$inline['served'] = $map;
			}
			$hash                    = is_scalar( $strings[ $i ]['hash'] ?? null ) ? (string) $strings[ $i ]['hash'] : '';
			$inline['links']         = self::linksWire( $strings[ $i ], $hrefs, $served, $chosen[ $hash ] ?? array() );
			$strings[ $i ]['inline'] = $inline;
		}
		return $strings;
	}

	/**
	 * `inline.links`: each link of a markup row in the bar's language: `mark` (1-based source
	 * tag), `source` href, `served` (a live chosen destination unless the source is locked,
	 * else the localized source href), `version` and its `review`, or null.
	 *
	 * @param array<string,mixed>                       $string one row of the payload (its `locked`)
	 * @param array<int,string>                         $hrefs  mark => source href
	 * @param array<string,string>                      $served source href => localized href (only those that differ)
	 * @param array<int,array{url:string,review:string}> $chosen mark => the destination row
	 * @return array<int,array{mark:int,source:string,served:string,version:?string,review:?string}>
	 */
	private static function linksWire( array $string, array $hrefs, array $served, array $chosen ): array {
		$serves = empty( $string['locked'] );
		$out    = array();
		foreach ( $hrefs as $mark => $href ) {
			$version = $chosen[ $mark ] ?? null;
			$live    = null !== $version && TranslationMemory::isApprovedState( $version['review'] ) && Resolver::isServableLinkVersion( $version['url'] );
			$out[]   = array(
				'mark'    => (int) $mark,
				'source'  => $href,
				'served'  => ( $live && $serves ) ? trim( $version['url'] ) : ( $served[ $href ] ?? $href ),
				'version' => null === $version ? null : $version['url'],
				'review'  => null === $version ? null : $version['review'],
			);
		}
		return $out;
	}

	/** The href of an `<a>` opening tag as a row stores it, decoded; null for anything else. */
	private static function hrefOfTag( string $tag ): ?string {
		if ( ! preg_match( '/^<a[\s>]/i', $tag ) || str_contains( $tag, "\u{27E6}" ) || ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return null; // not a link, or one whose href the page fills in (a hasher token)
		}
		$p = new \WP_HTML_Tag_Processor( $tag );
		if ( ! $p->next_tag() ) {
			return null;
		}
		$href = $p->get_attribute( 'href' );
		return is_string( $href ) && '' !== trim( $href ) ? $href : null;
	}

	/**
	 * The rows' stored translations for a panel payload; one whose tags MOVED (`mark_order`,
	 * PLAN-DEUDA D60) is dressed in its source's CURRENT tags by that order, since clients pair tags by
	 * bytes and would otherwise fall back to position. Rows in order travel as stored.
	 *
	 * @param string[]             $hashes
	 * @param array<string,string> $sources hash => source skeleton
	 * @return array<string,array<string,string>> hash => (lang => text)
	 */
	public function translationsInOrder( array $hashes, array $sources ): array {
		return $this->translationsAndMeta( $hashes, $sources )[0];
	}

	/**
	 * Stored translations (dressed in source tag order when moved) and panel meta in ONE query.
	 *
	 * @param string[]             $hashes
	 * @param array<string,string> $sources hash => source skeleton
	 * @return array{0:array<string,array<string,string>>,1:array<string,array<string,array{origin:string,review:string,locked:bool,model:string,updatedAt:string,by:int}>>}
	 */
	public function translationsAndMeta( array $hashes, array $sources ): array {
		$tr   = array();
		$meta = array();
		foreach ( $this->tm->rows()->translationRowsForHashes( $hashes ) as $hash => $langs ) {
			$src      = (string) ( $sources[ $hash ] ?? '' );
			$has_tags = '' !== $src && InlineHtml::hasTags( $src );
			foreach ( $langs as $lang => $row ) {
				$list                   = $has_tags && null !== $row['order'] ? InlineHtml::parseOrder( $row['order'] ) : null;
				$tr[ $hash ][ $lang ]   = ( null === $list ? null : InlineHtml::withSourceTags( $src, $row['text'], $list ) ) ?? $row['text'];
				$meta[ $hash ][ $lang ] = array( 'origin' => $row['origin'], 'review' => $row['review'], 'locked' => $row['locked'], 'model' => (string) ( $row['ai_model'] ?? '' ), 'updatedAt' => $row['updatedAt'], 'by' => $row['by'] );
			}
		}
		return array( $tr, $meta );
	}

	/**
	 * What the page serves for a changed text until its own translation is approved (L26423): hash => (lang => the
	 * previous translation, in the source's tags), for the languages that serve one.
	 *
	 * @param string[]             $hashes
	 * @param array<string,string> $sources hash => source skeleton
	 * @return array<string,array<string,string>>
	 */
	public function previousInOrder( array $hashes, array $sources ): array {
		$out = array();
		foreach ( $this->tm->rows()->servedRowsForHashes( $hashes ) as $hash => $langs ) {
			foreach ( $langs as $lang => $row ) {
				if ( TranslationMemory::PREVIOUS_CONTEXT !== $row['context'] ) {
					continue;
				}
				$list = InlineHtml::hasTags( (string) ( $sources[ $hash ] ?? '' ) ) ? InlineHtml::parseOrder( $row['order'] ) : null;
				$out[ $hash ][ $lang ] = ( null === $list ? null : InlineHtml::withSourceTags( (string) $sources[ $hash ], $row['text'], $list ) ) ?? $row['text'];
			}
		}
		return $out;
	}

	/**
	 * A row's inline structure for the surfaces that edit it: a Gutenberg span holds its own HTML, so the bar
	 * edits the sentence with tags as pills and rebuilds from the SOURCE's tags (see InlineHtml).
	 *
	 * @return array{marked?:string,tags?:string[],atoms?:list<array{raw:string,pre:string,post:string,holes:int[]}>}
	 */
	public function inlineShape( string $source, bool $with_atoms = true ): array {
		// NESTED MARKS ARE NOT DRAWABLE (measured 2026-09-11: a blank source line over a field
		// that could never rebuild), so such a row stays on the plain-textarea path.
		// InlineHtml::drawable() says which rows open with marks (folding dynamic atoms first).
		return InlineHtml::drawable( $source, $with_atoms ) ?? array();
	}

	/**
	 * Enrich image rows (`machine === true` and image URL / local attachment) with thumbnail,
	 * dimensions, target state and swap permission in one batched `_prime_post_caches()` call.
	 *
	 * @param array<int,array<string,mixed>> $strings
	 * @return array<int,array<string,mixed>>
	 */
	public function withMedia( array $strings, string $lang = '' ): array {
		$media   = new MediaLibrary();
		$rows    = array();
		$all_ids = array();
		foreach ( $strings as $i => $s ) {
			if ( empty( $s['machine'] ) ) {
				continue;
			}
			$source = is_scalar( $s['source'] ?? null ) ? (string) $s['source'] : '';
			if ( ! $media->isImageSource( $source ) ) {
				continue;
			}
			$src_id = $media->idFor( $source );
			if ( $src_id > 0 ) {
				$all_ids[] = $src_id;
			}
			$tr_map = array();
			$trs    = is_array( $s['translations'] ?? null ) ? $s['translations'] : array();
			foreach ( $trs as $code => $url ) {
				$url = trim( (string) $url );
				if ( '' === $url ) {
					continue;
				}
				$tid = $media->idFor( $url );
				if ( $tid > 0 ) {
					$all_ids[] = $tid;
				}
				$tr_map[ (string) $code ] = array(
					'url'     => $url,
					'id'      => $tid,
					'missing' => 0 === $tid && $media->isLocalUploadUrl( $url ),
				);
			}
			$rows[ $i ] = array(
				'source' => $source,
				'id'     => $src_id,
				'tr'     => $tr_map,
			);
		}
		if ( array() === $rows ) {
			return $strings;
		}
		$meta_map = $media->metaFor( $all_ids );
		$can_swap = function_exists( 'current_user_can' ) && current_user_can( 'upload_files' );
		$base_of  = static fn( string $u ): string => function_exists( 'wp_basename' ) ? wp_basename( (string) strtok( $u, '?#' ) ) : basename( (string) strtok( $u, '?#' ) );

		foreach ( $rows as $i => $info ) {
			$src_m   = $meta_map[ $info['id'] ] ?? null;
			$targets = array();
			foreach ( $info['tr'] as $code => $t ) {
				$tm               = $meta_map[ $t['id'] ] ?? null;
				$targets[ $code ] = array(
					'id'       => $t['id'],
					'thumb'    => null !== $tm ? $tm['thumb'] : ( $t['missing'] ? '' : $t['url'] ),
					'filename' => null !== $tm ? $tm['filename'] : $base_of( $t['url'] ),
					'width'    => null !== $tm ? $tm['width'] : 0,
					'height'   => null !== $tm ? $tm['height'] : 0,
					'missing'  => $t['missing'],
				);
			}
			$active                = '' !== $lang ? ( $targets[ $lang ] ?? null ) : null;
			$strings[ $i ]['media'] = array(
				'id'             => $info['id'],
				'thumb'          => null !== $src_m ? $src_m['thumb'] : $info['source'],
				'filename'       => null !== $src_m ? $src_m['filename'] : $base_of( $info['source'] ),
				'width'          => null !== $src_m ? $src_m['width'] : 0,
				'height'         => null !== $src_m ? $src_m['height'] : 0,
				'targetId'       => null !== $active ? $active['id'] : 0,
				'targetThumb'    => null !== $active ? $active['thumb'] : '',
				'targetFilename' => null !== $active ? $active['filename'] : '',
				'targetWidth'    => null !== $active ? $active['width'] : 0,
				'targetHeight'   => null !== $active ? $active['height'] : 0,
				'targetMissing'  => null !== $active ? $active['missing'] : false,
				'targets'        => (object) $targets,
				'canSwap'        => $can_swap,
			);
		}
		return $strings;
	}
}
