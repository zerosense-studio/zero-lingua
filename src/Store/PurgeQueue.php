<?php
/**
 * The hashes a write changed this request, and the one purge at shutdown they owe (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Retry;

final class PurgeQueue {

	/** @var array<string,true> source hashes written on the primary blog (for purge). */
	private array $dirty = array();

	/** Blog ID that `$dirty` belongs to (null before first markDirty). */
	private ?int $dirty_blog = null;

	/** @var array<int,array<string,true>> blog_id => source hashes written on other blogs. */
	private array $dirty_by_blog = array();

	/** Whether the shutdown purge flush is registered yet. */
	private bool $purge_hooked = false;

	public function __construct( private readonly MemoryState $state ) {}

	private static function blogId(): int {
		return function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
	}

	/** Note a source hash whose translation changed, and arm a single end-of-request purge. */
	public function markDirty( string $hash, bool $served = true ): void {
		// A write moved a review state, so any primed status map is now a copy of
		// something that is no longer true. Dropped wholesale rather than per hash:
		// this runs on every write and a prime is cheap to rebuild, while a memo that
		// is right about 99 hashes and stale about one is the worst of both.
		$this->state->status_primed  = array();
		$this->state->status_scanned = array();
		$this->state->served_texts   = array();
		$this->state->own            = array();
		$this->state->raw            = array();
		$this->state->owed_posts     = array();
		if ( ! $served ) {
			return;
		}
		Retry::open( Retry::HASH, $hash );
		ServingPack::bump();
		$bid = self::blogId();
		if ( null === $this->dirty_blog || $this->dirty_blog === $bid ) {
			$this->dirty_blog     = $bid;
			$this->dirty[ $hash ] = true;
		} else {
			$this->dirty_by_blog[ $bid ][ $hash ] = true;
		}
		if ( ! $this->purge_hooked ) {
			$this->purge_hooked = true;
			add_action( 'shutdown', array( $this, 'flushPurge' ), 100 );
		}
	}

	/** The cache-purge seam. */
	public function flushPurge(): void {
		if ( array() === $this->dirty && array() === $this->dirty_by_blog ) {
			return;
		}
		$current = self::blogId();
		$by_blog = $this->dirty_by_blog;
		if ( array() !== $this->dirty ) {
			$primary             = $this->dirty_blog ?? $current;
			$by_blog[ $primary ] = isset( $by_blog[ $primary ] ) ? array_merge( $this->dirty, $by_blog[ $primary ] ) : $this->dirty;
		}
		$this->dirty         = array();
		$this->dirty_blog    = null;
		$this->dirty_by_blog = array();
		$ms                  = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' );

		foreach ( $by_blog as $blog_id => $map ) {
			$hashes = array_map( 'strval', array_keys( $map ) );
			if ( array() === $hashes ) {
				continue;
			}
			$switched = $ms && $blog_id > 0 && $blog_id !== $current;
			if ( $switched ) {
				switch_to_blog( $blog_id );
			}
			try {
				$this->flushBlog( $hashes );
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}

	/**
	 * Flush dirty hashes in the currently active blog's context.
	 *
	 * @param string[] $hashes
	 */
	private function flushBlog( array $hashes ): void {
		global $wpdb;
		$map      = Schema::stringPost();
		$post_ids = array();
		// A thousand hashes a statement: a CLI drain or an import dirties thousands in one
		// process, and one IN() over all of them grew with the run (review of 2026-09-29).
		// The same posts, merged.
		foreach ( array_chunk( $hashes, 1000 ) as $chunk ) {
			$placeholders = MemoryState::placeholders( count( $chunk ) );
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$map} WHERE hash IN ({$placeholders})", ...$chunk ) ) as $post_id ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- the IN list is built of %s above
				$post_ids[ (int) $post_id ] = (int) $post_id;
			}
			if ( MemoryState::readFailed() ) { // whose pages these are is not known: a minute later, and not every page now
				$hashes = array_diff( $hashes, array_filter( $chunk, static fn( string $hash ): bool => Retry::later( Retry::HASH, $hash ) ) );
			}
		}
		if ( array() === $hashes ) {
			return;
		}
		$post_ids = array_values( $post_ids );

		// clean_post_cache() reads each post before it forgets it: one read for all of
		// them first, or a string many posts carry cost a get_post() per owner here.
		if ( array() !== $post_ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $post_ids, false, false );
		}
		foreach ( $post_ids as $post_id ) {
			clean_post_cache( $post_id );
		}

		/**
		 * Fires after translations change, with the affected post IDs and source
		 * hashes. Page / edge caches hook this to purge the affected localized URLs.
		 *
		 * @param int[]    $post_ids Posts whose translated pages are now stale.
		 * @param string[] $hashes   Source-string hashes that changed.
		 */
		Hooks::action( 'zero_lingua/translation_purge', $post_ids, array_values( $hashes ) );
	}
}
