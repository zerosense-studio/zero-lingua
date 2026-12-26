<?php
/**
 * Selector cursor walking, per-page store priming, status matching, continuation tokens, and repaint/refusal helpers.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Selector;

use ZeroLingua\RestApi\PanelRepaint;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Status;

final class SetWalker {

	public function __construct(
		private readonly Units $units,
		private readonly ?PanelRepaint $repaint,
		private readonly ?Status $status,
		private readonly ?TranslationMemory $tm,
		private readonly ?Authz $authz,
		private readonly ?RoutesCollector $routes,
		private readonly ?TermRoutesCollector $term_routes
	) {}

	/**
	 * Walks the set in key order from `$after` until `$max_matched` matched or `$max_scan` examined.
	 *
	 * @param array<string,mixed>|null                                                                  $page_cache
	 * @param array<int,int|string>|null                                                                $after
	 * @param callable(array{id:int|string,kind:string,key:array<int,int|string>,post:int,media?:bool}):bool $visit
	 * @param array<int,int|string>|null                                                                $until
	 * @return array{last:?array<int,int|string>,exhausted:bool,scanned:int,matched:int,missing:array<int,array{id:int|string,kind:string}>,sql:string[]}
	 */
	public function walk( ?array &$page_cache, Selector $s, ?array $after, int $max_matched, int $max_scan, callable $visit, ?string $prime = null, bool $shown = false, ?array $until = null ): array {
		$out = array( 'last' => $after, 'exhausted' => false, 'scanned' => 0, 'matched' => 0, 'missing' => array(), 'sql' => array() );
		try {
			while ( true ) {
				$page           = $this->units->page( $s, $out['last'], min( 50, max( 1, $max_scan - $out['scanned'] ) ), $shown );
				$out['missing'] = array_merge( $out['missing'], $page['missing'] );
				$out['sql'][]   = $page['sql'];
				$count          = count( $page['units'] );
				if ( null !== $prime ) {
					$this->primePage( $page_cache, $s, $page['units'], $prime );
				}
				foreach ( $page['units'] as $i => $unit ) {
					if ( null !== $until && Cursor::after( $unit['key'], $until ) ) {
						$out['exhausted'] = true;
						return $out;
					}
					++$out['scanned'];
					$out['last'] = $unit['key'];
					if ( $visit( $unit ) ) {
						++$out['matched'];
					}
					if ( $out['matched'] >= $max_matched || $out['scanned'] >= $max_scan ) {
						$out['exhausted'] = $page['exhausted'] && $i === $count - 1;
						return $out;
					}
				}
				if ( $page['exhausted'] || 0 === $count ) {
					$out['exhausted'] = true;
					return $out;
				}
			}
		} finally {
			if ( null !== $prime ) {
				$page_cache = null;
				if ( array() !== $s->status && null !== $this->tm ) {
					$this->tm->status()->forgetPrimedStatus();
				}
			}
		}
	}

	/**
	 * Reads one page (<= 50 units) of a walk that writes nothing in one statement per question.
	 *
	 * @param array<string,mixed>|null                                                                  $page_cache
	 * @param array<int,array{id:int|string,kind:string,key:array<int,int|string>,post:int,media?:bool}> $units
	 */
	public function primePage( ?array &$page_cache, Selector $s, array $units, string $plan ): void {
		$filtered = array() !== $s->status;
		if ( array() === $units || ( 'status' === $plan && ! $filtered ) ) {
			return;
		}
		$posts = array();
		foreach ( $units as $u ) {
			$pid = $u['post'];
			if ( $pid > 0 ) {
				$posts[] = $pid;
			}
		}
		if ( array() !== $posts && null !== $this->status ) {
			$this->status->primeForPosts( $posts );
		}
		$all     = array();
		$strings = array();
		$whole   = true;
		$terms   = false;
		foreach ( $units as $unit ) {
			$kind = $unit['kind'];
			if ( ! self::pageReads( $kind ) ) {
				$whole = false;
				if ( 'approve' === $plan && 'term' === $kind && ! $filtered ) {
					$all  += array_fill_keys( $this->units->hashes( $unit ), true );
					$terms = true;
				}
				continue;
			}
			foreach ( $this->units->hashes( $unit ) as $hash ) {
				$all[ $hash ] = true;
				if ( 'string' === $kind ) {
					$strings[ $hash ] = true;
				}
			}
		}
		$hashes     = array_map( 'strval', array_keys( $all ) );
		$page_cache = array( 'hashes' => $all ) + ( $terms ? array( 'terms' => array() ) : array() );
		if ( null === $this->tm || null === $this->authz ) {
			return;
		}
		if ( $filtered ) {
			$this->status?->primeCompleteness( $hashes );
			if ( $whole ) {
				foreach ( $s->langs as $lang ) {
					$this->tm->status()->primeStatus( $hashes, $lang );
				}
			} else {
				$this->tm->status()->forgetPrimedStatus();
			}
		}
		if ( 'translate' === $plan || ( 'approve' === $plan && array() !== $strings ) ) {
			$page_cache['sources'] = $this->tm->rows()->sourcesForHashes( $hashes );
		}
		if ( 'translate' === $plan || 'lock' === $plan ) {
			$page_cache['locked'] = array_fill_keys( $this->tm->sources()->lockedAmong( $hashes, '' ), true );
		}
		if ( 'translate' === $plan ) {
			$page_cache['have']    = $this->tm->rows()->translationsForHashes( $hashes );
			$page_cache['written'] = $this->tm->sources()->writtenAmong( $hashes, '' );
			$this->authz->primeApproval( array_map( 'strval', array_keys( $strings ) ) );
		} elseif ( 'lock' === $plan ) {
			$this->authz->primeApproval( $hashes );
		} elseif ( 'approve' === $plan ) {
			$drafts = array();
			foreach ( $s->langs as $lang ) {
				$reviews                          = $this->tm->rows()->reviewsForHashes( $hashes, $lang );
				$slot_drafts                      = $this->tm->rows()->slotDraftsAmong( $hashes, $lang );
				$page_cache[ 'reviews|' . $lang ] = $reviews;
				$page_cache[ 'slots|' . $lang ]   = $slot_drafts;
				$waiting                          = array_filter( $reviews, static fn( $review ): bool => TranslationMemory::REVIEW_APPROVED !== $review );
				$page_cache[ 'unfit|' . $lang ]   = array() === $waiting ? array() : array_fill_keys( $this->tm->writer()->unservable( array_map( 'strval', array_keys( $waiting ) ), $lang ), true );
				$drafts                          += array_fill_keys( array_keys( $waiting ), true );
				foreach ( array_keys( $slot_drafts ) as $hash ) {
					$drafts[ $hash ] = true;
				}
			}
			$this->authz->primeApproval( array_map( 'strval', array_keys( $drafts ) ) );
		}
	}

	private static function pageReads( string $kind ): bool {
		return Units::isPost( $kind ) || 'string' === $kind;
	}

	/**
	 * The page's read cut to these hashes, or null (the caller asks the store).
	 *
	 * @param array<string,mixed>|null $page_cache
	 * @param string[]                 $hashes
	 * @return array<int|string,mixed>|null
	 */
	public function fromPage( ?array $page_cache, string $read, string $kind, array $hashes ): ?array {
		$page_hashes = is_array( $page_cache['hashes'] ?? null ) ? $page_cache['hashes'] : array();
		$bucket      = $page_cache[ $read ] ?? null;
		if ( ! ( self::pageReads( $kind ) || ( 'term' === $kind && isset( $page_cache['terms'] ) ) ) || ! is_array( $bucket ) || array() !== array_diff_key( array_flip( $hashes ), $page_hashes ) ) {
			return null;
		}
		return array_intersect_key( $bucket, array_flip( $hashes ) );
	}

	/**
	 * The languages of the selector in which this unit's word matches its `status`.
	 *
	 * @param array{id:int|string,kind:string,post:int} $unit
	 * @return array<string,string> lang => word
	 */
	public function matching( Selector $s, array $unit, bool $shown = false ): array {
		$out = array();
		$own = $shown && 'post' === $unit['kind'] && (int) $unit['id'] === $s->document;
		foreach ( $s->langs as $lang ) {
			$st   = array() === $s->status ? null : $this->units->status( $unit, $lang, $own );
			$word = null === $st ? '' : $st['word'];
			if ( $s->matches( 'unread' ) ) {
				$c          = is_array( $st['c'] ?? null ) ? $st['c'] : array();
				$unread     = is_numeric( $c['unread'] ?? null ) ? (int) $c['unread'] : 0;
				$translated = is_numeric( $c['translated'] ?? null ) ? (int) $c['translated'] : 0;
				$approved   = is_numeric( $c['approved'] ?? null ) ? (int) $c['approved'] : 0;
				if ( 'translated' === $word && $unread > 0 ) {
					$word = 'needs_review';
				} elseif ( 'in_progress' === $word && ( $translated > $approved || $unread > 0 ) ) {
					$word = 'needs_review';
				}
			}
			if ( '' === $word || $s->matches( $word ) ) {
				$out[ $lang ] = $word;
			}
		}
		return $out;
	}

	/**
	 * `done`, `remaining` (re-derived, bounded) and the next cursor.
	 *
	 * @param array<string,mixed>|null                          $page_cache
	 * @param array{last:?array<int,int|string>,exhausted:bool} $walk
	 * @param array<int,int|string>|null                        $until
	 * @return array{done:bool,remaining:int,remaining_complete:bool,cursor:?string}
	 */
	public function continuation( ?array &$page_cache, Selector $s, array $walk, string $fp, string $undo, int $spent, string $unit_of_count, int $remain_scan, bool $shown = false, ?array $until = null ): array {
		if ( $walk['exhausted'] ) {
			return array( 'done' => true, 'remaining' => 0, 'remaining_complete' => true, 'cursor' => null );
		}
		$remaining = 0;
		$rest      = $this->walk(
			$page_cache,
			$s,
			$walk['last'],
			PHP_INT_MAX,
			$remain_scan,
			function ( array $unit ) use ( $s, $unit_of_count, $shown, &$remaining ): bool {
				/** @var array{id:int|string,kind:string,post:int} $unit */
				$langs      = count( $this->matching( $s, $unit, $shown ) );
				$remaining += 'cells' === $unit_of_count ? $langs : ( $langs > 0 ? 1 : 0 );
				return $langs > 0;
			},
			'status',
			$shown,
			$until
		);
		if ( $rest['exhausted'] && 0 === $remaining ) {
			return array( 'done' => true, 'remaining' => 0, 'remaining_complete' => true, 'cursor' => null );
		}
		return array(
			'done'               => false,
			'remaining'          => $remaining,
			'remaining_complete' => $rest['exhausted'],
			'cursor'             => ( new Cursor( $walk['last'] ?? array(), $undo, $spent ) )->encode( $fp, self::secret() ),
		);
	}

	/**
	 * A write moved something a slug is derived from: rebuild what /approve rebuilds.
	 *
	 * @param array{id:int|string,kind:string} $unit
	 */
	public function afterWrite( array $unit ): void {
		if ( Units::isPost( $unit['kind'] ) && null !== $this->routes ) {
			$post = get_post( (int) $unit['id'] );
			if ( $post instanceof \WP_Post ) {
				$this->routes->onSave( $post->ID, $post );
			}
		} elseif ( 'term' === $unit['kind'] && null !== $this->term_routes ) {
			$this->term_routes->onEditTerm( (int) $unit['id'] );
		}
	}

	/**
	 * The repaint rows of the units an answer touched (PanelRepaint::itemLangs()).
	 *
	 * @param array<int,array<string,mixed>> $units
	 * @return array<int,array<string,mixed>>
	 */
	public function items( array $units ): array {
		if ( null === $this->repaint || null === $this->authz ) {
			return array();
		}
		$out = array();
		foreach ( $units as $unit ) {
			$kind = is_string( $unit['kind'] ?? null ) ? $unit['kind'] : '';
			$id   = is_int( $unit['id'] ?? null ) || is_string( $unit['id'] ?? null ) ? $unit['id'] : 0;
			if ( Units::isPost( $kind ) ? ! Authz::canEditPost( (int) $id ) : ( 'string' === $kind ? ! $this->authz->canTranslateHash( (string) $id ) : ! Authz::siteWide() ) ) {
				continue;
			}
			$out[] = array( 'id' => $id, 'kind' => $kind, 'langs' => $this->repaint->itemLangs( $id, 'component' === $kind ? 'component' : $kind ) );
		}
		return $this->repaint->withShowing( $out );
	}

	/**
	 * `not_found` refusals for what the selector named and does not exist, one per language.
	 *
	 * @param array<int,array{id:int|string,kind:string}> $missing
	 * @return array<int,array<string,mixed>>
	 */
	public function missing( array $missing, Selector $s ): array {
		$out = array();
		foreach ( $missing as $identity ) {
			foreach ( $s->langs as $lang ) {
				$out[] = Refusal::make( $identity['id'], $identity['kind'], $lang, 'not_found' );
			}
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $unit
	 * @return array{id:int|string,kind:string}
	 */
	public static function ident( array $unit ): array {
		$id   = is_int( $unit['id'] ?? null ) || is_string( $unit['id'] ?? null ) ? $unit['id'] : 0;
		$kind = is_string( $unit['kind'] ?? null ) ? $unit['kind'] : '';
		return array( 'id' => $id, 'kind' => $kind );
	}

	public static function secret(): string {
		return function_exists( 'wp_salt' ) ? wp_salt( 'nonce' ) : 'zero-lingua-selector';
	}
}
