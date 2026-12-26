<?php
/**
 * On-demand `FULLTEXT` search index coordinator for large sites (`ROADMAP.md` L83-84): zero
 * overhead on sites under `SearchSize::limit()`, populated in resumable batches via WP-CLI or
 * WP-cron once `SearchSize::over()` triggers or `zl_search_fulltext` is enabled.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Search;

use ZeroLingua\Cli\Commands as CoreCommands;
use ZeroLingua\Core\Lock;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\SearchIndexStore;

final class FulltextIndex {

	public const OPTION     = 'zl_search_fulltext';
	public const CRON_HOOK  = 'zl_search_fulltext_run';
	public const BATCH_SIZE = 200;

	private const EMPTY_STATE = array( 'enabled' => false, 'ready' => array(), 'cursor' => 0, 'langs' => array() );

	/** @var array<int,array<int,true>> blog_id => [post_id => true] */
	private static array $dirty_posts = array();

	/** @var array{0:int,1:mixed,2:array{enabled:bool,ready:array<string,int>,cursor:int,langs:string[]}}|null */
	private static ?array $state_memo = null;

	public static function register(): void {
		add_action( self::CRON_HOOK, array( self::class, 'runCron' ) );
		if ( self::hasAnyReady() ) {
			add_action( 'before_delete_post', array( self::class, 'onDeletedPost' ) );
			add_action( 'deleted_post', array( self::class, 'onDeletedPost' ) );
			add_action( 'wp_trash_post', array( self::class, 'onDeletedPost' ) );
			add_action( 'transition_post_status', static fn( $to, $from, $post = null ) => self::onTransitionPostStatus( $to, $from, $post ), 10, 3 );
			add_action( 'zero_lingua/translation_purge', array( self::class, 'onTranslationPurge' ), 20, 2 );
		}
		if ( defined( 'WP_CLI' ) && \WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'zero-lingua search-index', array( self::class, 'cliBuild' ) );
		}
	}

	/**
	 * Normalized index state from `zl_search_fulltext` (accepts bool/int opt-in or structured array).
	 *
	 * @return array{enabled:bool,ready:array<string,int>,cursor:int,langs:string[]}
	 */
	public static function state(): array {
		$all = function_exists( 'wp_load_alloptions' ) ? wp_load_alloptions() : array();
		if ( ! is_array( $all ) || ! array_key_exists( self::OPTION, $all ) ) {
			return self::EMPTY_STATE;
		}
		$blog = self::currentBlogId();
		$raw  = get_option( self::OPTION, false );
		if ( null !== self::$state_memo && self::$state_memo[0] === $blog && self::$state_memo[1] === $raw ) {
			return self::$state_memo[2];
		}
		if ( ! is_array( $raw ) ) {
			$on = true === $raw || 1 === $raw || '1' === $raw || 'on' === $raw || 'yes' === $raw;
			return ( self::$state_memo = array( $blog, $raw, array( 'enabled' => $on ) + self::EMPTY_STATE ) )[2];
		}
		$ready = array();
		foreach ( is_array( $raw['ready'] ?? null ) ? $raw['ready'] : array() as $k => $v ) {
			$lang = is_int( $k ) && is_string( $v ) ? $v : ( is_string( $k ) && ! empty( $v ) ? $k : null );
			if ( null !== $lang ) {
				$ready[ $lang ] = is_numeric( $v ) && ! is_int( $k ) ? max( 1, (int) $v ) : 1;
			}
		}
		$state = array(
			'enabled' => ! empty( $raw['enabled'] ) || array() !== $ready,
			'ready'   => $ready,
			'cursor'  => max( 0, (int) ( $raw['cursor'] ?? 0 ) ),
			'langs'   => array_values( array_unique( array_filter( is_array( $raw['langs'] ?? null ) ? $raw['langs'] : array(), 'is_string' ) ) ),
		);
		self::$state_memo = array( $blog, $raw, $state );
		return $state;
	}

	public static function enabled(): bool {
		return self::state()['enabled'];
	}

	/** Has `$lang` (`''` = source) completed at least one full build of `zl_search_index`? */
	public static function ready( string $lang ): bool {
		return ! empty( self::state()['ready'][ $lang ] );
	}

	public static function hasAnyReady(): bool {
		return array() !== self::state()['ready'];
	}

	/**
	 * Schedule a background build pass for `$langs` (defaults to over-limit or enabled languages).
	 *
	 * @param string[]|null $langs
	 */
	public static function arm( ?array $langs = null, bool $reset_cursor = false ): void {
		$targets = self::resolveTargets( $langs );
		if ( array() === $targets ) {
			return;
		}
		$state = self::state();
		$next  = array_values( array_unique( array_merge( $state['langs'], $targets ) ) );
		if ( $reset_cursor || $next !== $state['langs'] ) {
			$state['cursor'] = 0;
		}
		$state['enabled'] = true;
		$state['langs']   = $next;
		update_option( self::OPTION, $state, true );
		self::again( 0 );
	}

	/** The next build pass, $wait seconds from now, when none is scheduled. */
	private static function again( int $wait ): void {
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' ) && false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + $wait, self::CRON_HOOK );
		}
	}

	/**
	 * Build or resume building `zl_search_index` in batches of `$batch_size` until finished or `$deadline`.
	 *
	 * @param string[]|null $langs
	 * @return array{done:bool,indexed:int,cursor:int,langs:string[]}
	 */
	public static function build( ?array $langs = null, int $batch_size = self::BATCH_SIZE, ?float $deadline = null ): array {
		$state   = self::state();
		$targets = self::resolveTargets( $langs ?? ( array() !== $state['langs'] ? $state['langs'] : null ) );
		if ( array() === $targets || ! SearchIndexStore::ensureTable() ) {
			if ( null !== $deadline && array() !== $targets ) {
				self::again( HOUR_IN_SECONDS ); // no table or no key today: an hour, since a server may never have them
			}
			return array( 'done' => false, 'indexed' => 0, 'cursor' => $state['cursor'], 'langs' => $targets );
		}
		$explicit  = null !== $langs;
		$remaining = $explicit ? array_values( array_diff( $state['langs'], $targets ) ) : array();
		$cursor    = $explicit ? 0 : $state['cursor'];
		$indexed   = 0;
		$size      = max( 1, $batch_size );
		while ( true ) {
			$post_ids = SearchIndexStore::postBatch( $cursor, $size );
			if ( array() === $post_ids ) {
				$now = time();
				foreach ( $targets as $lang ) {
					$state['ready'][ $lang ] = $now;
				}
				$state['enabled'] = true;
				$state['cursor']  = array() !== $remaining ? $state['cursor'] : 0;
				$state['langs']   = $remaining;
				update_option( self::OPTION, $state, true );
				return array( 'done' => true, 'indexed' => $indexed, 'cursor' => 0, 'langs' => $targets );
			}
			$written = null === $post_ids ? null : SearchIndexStore::indexBatch( $post_ids, $targets );
			if ( null === $written && null === $deadline ) {
				return array( 'done' => false, 'indexed' => $indexed, 'cursor' => $cursor, 'langs' => $targets );
			}
			if ( null !== $post_ids && null !== $written ) {
				$indexed += $written;
				$cursor   = (int) end( $post_ids );
			}
			// A read that failed resumes from the last good batch, a minute later.
			if ( null === $written || ( null !== $deadline && microtime( true ) >= $deadline ) ) {
				$state['enabled'] = true;
				$state['cursor']  = $cursor;
				$state['langs']   = array_values( array_unique( array_merge( $targets, $remaining ) ) );
				update_option( self::OPTION, $state, true );
				self::again( null === $written ? 60 : 5 );
				return array( 'done' => false, 'indexed' => $indexed, 'cursor' => $cursor, 'langs' => $targets );
			}
		}
	}

	/** Cron worker: runs bounded batches under an advisory lock. */
	public static function runCron(): void {
		if ( ! Lock::take( 'zl_ft_idx_' ) ) {
			if ( array() !== self::state()['langs'] ) {
				self::again( 60 );
			}
			return;
		}
		try {
			self::build( null, self::BATCH_SIZE, microtime( true ) + 15.0 );
		} finally {
			Lock::release( 'zl_ft_idx_' );
		}
	}

	/** Keep `zl_search_index` clean when a post is permanently deleted or trashed. */
	public static function onDeletedPost( mixed $post_id ): void {
		if ( ! is_numeric( $post_id ) || (int) $post_id <= 0 ) {
			return;
		}
		$id = (int) $post_id;
		unset( self::$dirty_posts[ self::currentBlogId() ][ $id ] );
		if ( self::hasAnyReady() ) {
			SearchIndexStore::dropPost( $id );
		}
	}

	/** Drop indexed rows when a post leaves public status, or queue re-index when transitioning to publish. */
	public static function onTransitionPostStatus( mixed $new_status, mixed $old_status, mixed $post = null ): void {
		if ( ! ( $post instanceof \WP_Post ) || (int) $post->ID <= 0 || ! self::hasAnyReady() ) {
			return;
		}
		$pwd = property_exists( $post, 'post_password' ) ? (string) $post->post_password : '';
		if ( ( 'publish' === $old_status && 'publish' !== $new_status )
			|| ( 'publish' === $new_status && '' !== $pwd ) ) {
			$id = (int) $post->ID;
			unset( self::$dirty_posts[ self::currentBlogId() ][ $id ] );
			SearchIndexStore::dropPost( $id );
		} elseif ( 'publish' === $new_status && 'publish' !== $old_status && '' === $pwd ) {
			self::markPostDirty( (int) $post->ID );
		}
	}

	/** Queue a post whose membership was written or updated for batched end-of-request re-indexing. */
	public static function markPostDirty( int $post_id ): void {
		if ( $post_id <= 0 || ! self::hasAnyReady() ) {
			return;
		}
		self::$dirty_posts[ self::currentBlogId() ][ $post_id ] = true;
		if ( function_exists( 'add_action' ) && ( ! function_exists( 'has_action' ) || false === has_action( 'shutdown', array( self::class, 'flushDirtyPosts' ) ) ) ) {
			add_action( 'shutdown', array( self::class, 'flushDirtyPosts' ), 110, 0 );
		}
	}

	/** Batch-refresh all posts marked dirty during this request after collectors finish. */
	public static function flushDirtyPosts(): void {
		$by_blog           = self::$dirty_posts;
		self::$dirty_posts = array();
		if ( array() === $by_blog ) {
			return;
		}
		$current = self::currentBlogId();
		$ms      = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' );
		foreach ( $by_blog as $blog_id => $map ) {
			$ids = array_keys( $map );
			if ( array() === $ids ) {
				continue;
			}
			$switched = $ms && $blog_id !== $current;
			if ( $switched ) {
				switch_to_blog( $blog_id );
			}
			try {
				$ready = array_keys( self::state()['ready'] );
				if ( array() === $ready ) {
					continue;
				}
				if ( count( $ids ) > 25 || null === SearchIndexStore::indexBatch( $ids, $ready ) ) {
					self::arm( $ready, true );
				}
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}

	/** Refresh ready languages on post-scoped purges, or re-arm from 0 on site-wide `purgeEverything()`. */
	public static function onTranslationPurge( mixed $post_ids, mixed $hashes = null ): void {
		$ready = array_keys( self::state()['ready'] );
		if ( array() === $ready ) {
			return;
		}
		$ids = array_values( array_filter( array_map( static fn( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, (array) $post_ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			if ( is_array( $hashes ) && array() === $hashes ) {
				self::onPurgeEverything();
			}
			return;
		}
		$blog_id = self::currentBlogId();
		foreach ( $ids as $id ) {
			unset( self::$dirty_posts[ $blog_id ][ $id ] );
		}
		if ( count( $ids ) > 25 || null === SearchIndexStore::indexBatch( $ids, $ready ) ) {
			self::arm( $ready, true );
		}
	}

	/** Re-arm a full `cursor = 0` rebuild across ready languages after a site-wide rekey or backfill. */
	public static function onPurgeEverything(): void {
		$ready = array_keys( self::state()['ready'] );
		if ( array() === $ready ) {
			return;
		}
		unset( self::$dirty_posts[ self::currentBlogId() ] );
		self::arm( $ready, true );
	}

	private static function currentBlogId(): int {
		return function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
	}

	/** Test seam: clear queued dirty post IDs between runs. */
	public static function forget(): void {
		self::$dirty_posts = array();
		self::$state_memo  = null;
	}

	/**
	 * WP-CLI handler: `wp --user=<id> zero-lingua search-index [--lang=<code>]`.
	 *
	 * @param string[]            $args
	 * @param array<string,mixed> $assoc
	 */
	public static function cliBuild( array $args, array $assoc ): void {
		unset( $args );
		$refusal = CoreCommands::capRefusal( 'manage_options', 'build the full-text search index' );
		if ( null !== $refusal ) {
			\WP_CLI::error( $refusal );
		}
		$langs = null;
		if ( isset( $assoc['lang'] ) ) {
			$raw   = is_scalar( $assoc['lang'] ) ? trim( (string) $assoc['lang'] ) : '';
			$langs = array( 'source' === $raw || '' === $raw ? '' : Registry::sanitizeCode( $raw ) );
		}
		if ( null === $langs && ! self::enabled() ) {
			$state            = self::state();
			$state['enabled'] = true;
			update_option( self::OPTION, $state, true );
		}
		if ( ! Lock::take( 'zl_ft_idx_', 120 ) ) {
			\WP_CLI::error( 'Another search-index build is currently running.' );
		}
		try {
			$res = self::build( $langs );
		} finally {
			Lock::release( 'zl_ft_idx_' );
		}
		if ( ! $res['done'] ) {
			\WP_CLI::error( 'Could not build the full-text search index.' );
		}
		\WP_CLI::success( sprintf( 'Indexed %d post-language row(s) across %d language(s).', $res['indexed'], count( $res['langs'] ) ) );
	}

	/**
	 * Languages to index: explicit `$langs`, else `SearchSize::overLanguages()`, else all enabled languages when opted in.
	 *
	 * @param string[]|null $langs
	 * @return string[]
	 */
	private static function resolveTargets( ?array $langs ): array {
		if ( null !== $langs ) {
			$out = array();
			foreach ( $langs as $lang ) {
				if ( '' === $lang ) {
					$out[] = '';
				} elseif ( is_string( $lang ) ) {
					$clean = Registry::sanitizeCode( $lang );
					if ( '' !== $clean ) {
						$out[] = $clean;
					}
				}
			}
			return array_values( array_unique( $out ) );
		}
		$over = SearchSize::overLanguages();
		if ( array() !== $over ) {
			return $over;
		}
		if ( ! self::enabled() ) {
			return array();
		}
		$out = array( '' );
		foreach ( ( new Registry() )->enabled() as $row ) {
			$code = $row['code'] ?? '';
			if ( empty( $row['default'] ) && is_scalar( $code ) && '' !== (string) $code ) {
				$out[] = (string) $code;
			}
		}
		return array_values( array_unique( $out ) );
	}
}
