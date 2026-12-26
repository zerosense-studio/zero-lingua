<?php
/**
 * What every mutator repaints from (item hashes, per-language rows, composed paragraphs) (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Admin\Hub;
use ZeroLingua\Security\Authz;
use ZeroLingua\Admin\HubRows;
use ZeroLingua\Admin\LoopShown;
use ZeroLingua\Blocks\EtchParagraph;
use ZeroLingua\Frontend\LoopTranslator;
use ZeroLingua\Frontend\MenuTranslator;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Frontend\WsFormTranslator;
use ZeroLingua\Lang\Registry;
use ZeroLingua\ReviewerInvite\ReviewerInvite;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Consistency;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\NoTranslate;
use ZeroLingua\Translate\Status;

final class PanelRepaint {

	public function __construct(
		private readonly Hub $hub,
		private readonly Extractor $extractor,
		private readonly Status $status,
		private readonly Registry $registry,
		private readonly LoopTranslator $loops,
		private readonly TaxonomyTranslator $taxonomies,
		private readonly MenuTranslator $menus,
		private readonly ?WsFormTranslator $ws_forms,
		private readonly TranslationMemory $tm,
		private readonly ?Authz $authz = null
	) {}

	/**
	 * THE REPAINT ADDRESS a hash route was handed: the item the caller is looking at, never what to act on.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function repaintAddress( string $id, string $kind ): array {
		$kind = sanitize_key( $kind );
		if ( 'post' === $kind || 'component' === $kind ) {
			return Authz::canEditPost( (int) $id ) ? $this->repaint( (int) $id ) : array();
		}
		if ( 'string' === $kind ) {
			$authz = $this->authz ?? new Authz( $this->tm );
			return $authz->canTranslateHash( $id ) ? array( array( 'id' => $id, 'kind' => $kind, 'langs' => $this->itemLangs( $id, $kind ) ) ) : array();
		}
		if ( ! self::isOwnerless( $kind ) || ! Authz::siteWide() ) {
			return array();
		}
		return array( array( 'id' => $id, 'kind' => $kind, 'langs' => $this->itemLangs( $id, $kind ) ) );
	}

	/**
	 * An answer, plus `items[]` when the request named the item it came from — and
	 * exactly the answer when it did not.
	 *
	 * @param \WP_REST_Request     $request
	 * @param array<string,mixed> $answer
	 * @return array<string,mixed>
	 */
	public function withRepaint( $request, array $answer ): array {
		$raw_id   = $request->get_param( 'id' );
		$raw_kind = $request->get_param( 'kind' );
		$id       = is_scalar( $raw_id ) ? (string) $raw_id : '';
		return '' === $id ? $answer : $answer + array( 'items' => $this->repaintAddress( $id, is_scalar( $raw_kind ) ? (string) $raw_kind : '' ) );
	}

	/**
	 * The hashes an item is made of, whatever its kind: ONE resolver for the manager list,
	 * the repaint rows and the AI batch, so no kind lists strings it then refuses to translate.
	 *
	 * @param int|string|array<int,string> $id
	 * @return string[]
	 */
	public function itemHashes( $id, string $kind ): array {
		switch ( $kind ) {
			case 'loop':
				return array_keys( $this->loops->loopUnits( is_scalar( $id ) ? (string) $id : '' ) );
			case 'string':
				return array_values( array_map( 'strval', is_array( $id ) ? $id : array( $id ) ) );
			case 'term':
				$term = get_term( (int) $id );
				return $term instanceof \WP_Term ? array_keys( $this->taxonomies->stringsFor( $term ) ) : array();
			case 'menu':
				return $this->menus->stringsFor( (int) $id );
			case 'form':
				return $this->ws_forms?->stringsFor( (int) $id ) ?? array();
			case 'shared':
				return $this->hub->rows()->shared()['hashes'];
			default:
				return $this->status->postHashes( (int) $id );
		}
	}

	/** Kinds that belong to the SITE rather than to one post — no owner to ask. */
	public static function isOwnerless( string $kind ): bool {
		return in_array( $kind, array( 'loop', 'string', 'term', 'menu', 'form', 'shared' ), true );
	}

	/** @return array<string,string[]> hash => `menu:<id>` slots for one menu. */
	public function menuSlots( int $menu_id ): array {
		return $this->menus->slotsFor( $menu_id );
	}

	/**
	 * @param int[] $ids
	 * @return array<string,array{hash:string,source:string,slot:string}>
	 */
	public function menuSlotsForIds( array $ids ): array {
		return $this->menus->slotsForIds( $ids );
	}

	/**
	 * A post's paragraphs that are one row (own content and used components), with: `mixed`,
	 * the serving mix of the runs' translations where the composed row has none; `recalled`,
	 * the runs' old translations for a person to take; `holed`, languages where the row is
	 * a draft still carrying a name's source words.
	 *
	 * @return array<string,array{runs:array<int,string>,mixed:array<string,string>,recalled:array<string,string>,holed:array<int,string>}> composed hash => …
	 */
	public function composedParagraphs( int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}
		$blocks = array_values( parse_blocks( (string) $post->post_content ) );
		$trees  = array( $blocks );
		foreach ( $this->extractor->componentRefs( $blocks ) as $ref ) {
			$definition = get_post( $ref );
			if ( $definition instanceof \WP_Post ) {
				$trees[] = parse_blocks( (string) $definition->post_content );
			}
		}
		$paragraph = new EtchParagraph( $this->extractor );
		$found     = array();
		$walk      = function ( array $nodes ) use ( &$walk, &$found, $paragraph ): void {
			foreach ( $nodes as $node ) {
				// A `translate="no"` subtree is served as written and owns no row (NoTranslate).
				if ( ! is_array( $node ) || NoTranslate::block( $node ) ) {
					continue;
				}
				$composed = $paragraph->compose( $node );
				if ( null !== $composed ) {
					$unit = $this->extractor->unit( $composed['html'] );
					if ( null !== $unit ) {
						$found[ (string) $unit['hash'] ] = array(
							'block' => $node,
							'runs'  => $composed['runs'],
						);
					}
					continue;
				}
				if ( ! empty( $node['innerBlocks'] ) && is_array( $node['innerBlocks'] ) ) {
					$walk( $node['innerBlocks'] );
				}
			}
		};
		foreach ( $trees as $tree ) {
			$walk( $tree );
		}
		if ( array() === $found ) {
			return array();
		}

		$out       = array();
		$run_units = array();
		foreach ( $found as $hash => $item ) {
			$by_path = array();
			foreach ( $item['runs'] as $run ) {
				$unit = $this->extractor->unit( (string) $run['text'] );
				if ( null !== $unit ) {
					$by_path[ (string) $run['path'] ] = (string) $unit['hash'];
				}
			}
			$run_units[ $hash ] = $by_path;
			$out[ $hash ]       = array(
				'runs'     => array_values( array_unique( $by_path ) ),
				'mixed'    => array(),
				'recalled' => array(),
				'holed'    => array(),
			);
		}
		$all_runs = array();
		foreach ( $out as $item ) {
			$all_runs = array_merge( $all_runs, $item['runs'] );
		}
		$all_runs = array_values( array_unique( $all_runs ) );
		$run_lock = array_fill_keys( $this->tm->sources()->lockedAmong( $all_runs, '' ), true );
		$tr_rows  = $this->tm->rows()->translationRowsForHashes( array_merge( $all_runs, array_keys( $out ) ) );
		// What the children's fallback prints for a run in a language: its translation
		// when the source is not locked and the row is in a served state, else null —
		// and compose() keeps the source bytes for a null.
		$serves = static function ( string $run_hash, string $lang ) use ( $tr_rows, $run_lock ): ?string {
			$row = $tr_rows[ $run_hash ][ $lang ] ?? null;
			if ( null === $row || isset( $run_lock[ $run_hash ] ) || ! TranslationMemory::isApprovedState( (string) $row['review'] ) ) {
				return null;
			}
			return (string) $row['text'];
		};
		foreach ( $out as $hash => $item ) {
			$langs = array();
			foreach ( $item['runs'] as $run_hash ) {
				foreach ( array_keys( $tr_rows[ $run_hash ] ?? array() ) as $lang ) {
					$langs[ (string) $lang ] = true;
				}
			}
			foreach ( array_keys( $langs ) as $lang ) {
				// `recalled`: the runs' old translations, composed in the source's tags, offered
				// to a person and never written. Safe because run hashes are derived NOW from
				// this paragraph's runs (Extractor::unit()), not «rows with no owner». Every
				// stored translation, drafts too; a locked run keeps its source bytes.
				$by_path  = $run_units[ $hash ];
				$recalls  = 0;
				$recalled = $paragraph->compose(
					$found[ $hash ]['block'],
					static function ( string $path ) use ( $by_path, $lang, $tr_rows, $run_lock, &$recalls ): ?string {
						$run_hash = $by_path[ $path ] ?? '';
						$text     = '' !== $run_hash && ! isset( $run_lock[ $run_hash ] ) ? (string) ( $tr_rows[ $run_hash ][ $lang ]['text'] ?? '' ) : '';
						if ( '' === trim( $text ) ) {
							return null;
						}
						++$recalls;
						return $text;
					}
				);
				// …left out when it says what the composed row says, under the key's own rule
				// (Consistency::recallOffered), not byte for byte: attributes may differ.
				if ( null !== $recalled && $recalls > 0 && Consistency::recallOffered( (string) $recalled['html'], (string) ( $tr_rows[ $hash ][ $lang ]['text'] ?? '' ) ) ) {
					$out[ $hash ]['recalled'][ $lang ] = (string) $recalled['html'];
				}
				if ( isset( $tr_rows[ $hash ][ $lang ] ) ) {
					continue; // the composed row speaks for itself in this language
				}
				$by_path     = $run_units[ $hash ];
				$contributed = 0;
				$mixed       = $paragraph->compose(
					$found[ $hash ]['block'],
					static function ( string $path ) use ( $by_path, $lang, $serves, &$contributed ): ?string {
						$text = isset( $by_path[ $path ] ) ? $serves( $by_path[ $path ], $lang ) : null;
						if ( null !== $text ) {
							++$contributed;
						}
						return $text;
					}
				);
				// No run serves a translation → the page prints the source → no mixed
				// sentence to pair or to open on.
				if ( null !== $mixed && $contributed > 0 ) {
					$out[ $hash ]['mixed'][ $lang ] = (string) $mixed['html'];
				}
			}
		}

		// `holed`: languages where the composed row is a draft still carrying, as source
		// bytes, a run that has a row but no translation anywhere and is not locked. A bulk
		// approve holds these back and says so (`held`); approving the row alone stays open.
		// Derived, never stored.
		$run_rows = $this->tm->rows()->sourcesForHashes( $all_runs );
		foreach ( $out as $hash => $item ) {
			$names = array();
			foreach ( $found[ $hash ]['runs'] as $run ) {
				$run_hash = $run_units[ $hash ][ (string) $run['path'] ] ?? '';
				if ( '' === $run_hash || ! isset( $run_rows[ $run_hash ] ) || isset( $run_lock[ $run_hash ] ) || ! empty( $tr_rows[ $run_hash ] ) ) {
					continue;
				}
				$names[] = (string) $run['text'];
			}
			if ( array() === $names ) {
				continue;
			}
			foreach ( $tr_rows[ $hash ] ?? array() as $lang => $row ) {
				if ( TranslationMemory::isApprovedState( (string) $row['review'] ) ) {
					continue;
				}
				foreach ( $names as $name ) {
					if ( Consistency::occurrences( (string) $row['text'], $name ) > 0 ) {
						$out[ $hash ]['holed'][] = (string) $lang;
						break;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Every content-hash of the editing context (page + components + loops).
	 *
	 * @return string[]
	 */
	public function contextHashes( int $post_id ): array {
		$post   = get_post( $post_id );
		$blocks = $post ? array_values( parse_blocks( (string) $post->post_content ) ) : array();

		$hashes = $this->status->postHashes( $post_id );
		foreach ( $this->extractor->componentRefs( $blocks ) as $ref ) {
			if ( get_post( $ref ) ) {
				$hashes = array_merge( $hashes, $this->status->postHashes( $ref ) );
			}
		}
		foreach ( $this->extractor->loopIds( $blocks ) as $loop_id ) {
			$hashes = array_merge( $hashes, array_keys( $this->loops->loopUnits( (string) $loop_id ) ) );
		}
		return array_values( array_unique( $hashes ) );
	}

	/**
	 * Per-item, per-language completeness for the page + its components + loops.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function repaint( int $post_id ): array {
		$post   = get_post( $post_id );
		$blocks = $post ? array_values( parse_blocks( (string) $post->post_content ) ) : array();
		$refs   = array();
		foreach ( $this->extractor->componentRefs( $blocks ) as $ref ) {
			if ( get_post( $ref ) ) {
				$refs[] = (int) $ref;
			}
		}
		$this->hub->rows()->primePostRows( array_merge( array( $post_id ), $refs ), $this->hub->rows()->nonDefault() );

		$items   = array();
		$items[] = array( 'id' => $post_id, 'kind' => 'post', 'langs' => $this->itemLangs( $post_id, 'post' ) );
		foreach ( $refs as $ref ) {
			$items[] = array( 'id' => $ref, 'kind' => 'component', 'langs' => $this->itemLangs( $ref, 'component' ) );
		}
		foreach ( $this->extractor->loopIds( $blocks ) as $loop_id ) {
			$items[] = array( 'id' => (string) $loop_id, 'kind' => 'loop', 'langs' => $this->itemLangs( (string) $loop_id, 'loop' ) );
		}
		return $items;
	}

	/**
	 * …and the pages whose loops show a post these rows repaint (decision 16), via Status::pagesShowing(), MOST at
	 * most, each behind its edit right; for /approve, /undo, /resync and the set verbs.
	 *
	 * @param array<int,array<string,mixed>> $items
	 * @return array<int,array<string,mixed>>
	 */
	public function withShowing( array $items ): array {
		$posts = array();
		foreach ( $items as $item ) {
			if ( 'post' === ( $item['kind'] ?? '' ) ) {
				$posts[] = is_numeric( $item['id'] ?? null ) ? (int) $item['id'] : 0;
			}
		}
		$pages = array_values( array_filter( array_diff( $this->status->pagesShowing( $posts, LoopShown::MOST ), $posts ), static fn( int $page ): bool => Authz::canEditPost( $page ) ) );
		if ( array() === $pages ) {
			return $items;
		}
		$codes = array();
		foreach ( ReviewerInvite::scopeLanguages( $this->registry, $this->registry->enabled() ) as $lang ) {
			if ( empty( $lang['default'] ) && is_scalar( $lang['code'] ?? null ) ) {
				$codes[] = (string) $lang['code'];
			}
		}
		$this->hub->rows()->primePrevious( $this->status->primeRows( $pages, $codes ), $codes );
		foreach ( $pages as $page ) {
			$items[] = array( 'id' => $page, 'kind' => 'post', 'langs' => $this->itemLangs( $page, 'post' ) );
		}
		return $items;
	}

	/**
	 * Public for the set verbs (Selector\SetRoutes): their `items[]` are these rows,
	 * so a unit repaints the same way whichever verb touched it.
	 *
	 * @param int|string $id
	 * @return array<int,array<string,mixed>>
	 */
	public function itemLangs( $id, string $kind ): array {
		$rows = array();
		// Hash sets hoisted out of the per-language loop: completeness() re-parses
		// the post's content per call, so a 5-language site would parse everything
		// 5 times per repaint. Parse once, count per language (completenessOf).
		$own_hashes  = self::isOwnerless( $kind ) ? $this->itemHashes( $id, $kind ) : array();
		$post_hashes = self::isOwnerless( $kind ) ? array() : $this->status->postHashes( (int) $id );
		$langs       = array_values( array_filter( ReviewerInvite::scopeLanguages( $this->registry, $this->registry->enabled() ), static fn( array $l ): bool => empty( $l['default'] ) ) );
		if ( self::isOwnerless( $kind ) && array() !== $own_hashes && array() !== $langs ) {
			$this->status->primeHashes( $own_hashes, array_map( static fn( array $l ): string => is_scalar( $l['code'] ?? null ) ? (string) $l['code'] : '', $langs ) );
		}
		foreach ( $langs as $lang ) {
			$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			if ( self::isOwnerless( $kind ) ) {
				// completenessOf, exactly like Hub::loopItem / termItem / menuItem: the
				// real approved count (serving is approved-only for every kind, and AI
				// writes drafts, so an AI-translated container went green here while
				// /es/ still rendered source) plus the machine-value and lock discounts.
				// No post id: a container owns no SEO meta, so there is no orphan to drop.
				$c = $this->status->completenessOf( $own_hashes, $code, 0, 'term' === $kind ? (int) $id : 0 );
			} else {
				$pg = 'post' === $kind ? $this->status->pageHashes( (int) $id, $code ) : array( $post_hashes, true ); // L25803
				$c  = $this->status->completenessOf( $pg[0], $code, (int) $id );
			}
			// The wire word rides every repaint row, so the client paints what it is
			// told: one mapping (Hub::word) and one shape (HubRows::counts) for both payloads.
			$row = array(
				'code'   => $code,
				'status' => HubRows::word( $c ),
			) + HubRows::counts( $c );
			// URL extras ride along on every repaint so the panel's slug/esUrl
			// never go stale after a slug change or an approved title translation — and
			// what the post's loops show that owes work there, as Hub::langRow() sends it.
			if ( ! self::isOwnerless( $kind ) ) {
				$row += $this->hub->rows()->postLangExtras( (int) $id, $lang ) + array( 'loops' => $c['loops'] ?? array(), 'loopsDrafts' => $c['loopsDrafts'] ?? array(), 'printed' => $pg[1] ?? true, 'previous' => $this->hub->rows()->previousCount( $pg[0] ?? $post_hashes, $code ) ) + $this->hub->rows()->sharedLeft( (int) $id, $post_hashes, $code );
			}
			$rows[] = $row;
		}
		return $rows;
	}
}
