<?php
/**
 * The look at the tables a visit owes a compiled file, once its page is sent (ServingPack::watch()): SQL that did
 * not go through WordPress moved no generation. Loaded only by the one visit a minute that looks.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Frontend\CachePurge;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Seam\PassMemo;
use ZeroLingua\Search\FulltextIndex;
use ZeroLingua\Seo\Sitemap;
use ZeroLingua\Woo\CacheKeys;

final class PackLook {

	private const GENS = array( Persisted::SERVING_GEN, Persisted::ROUTES_GEN, Persisted::TERM_ROUTES_GEN );

	/** @var array<int,true> blogs a look of this request already put out of date: their other files are still compared. */
	private static array $told = array();

	/** @var array<string,string> the generations as they were when the file was read */
	private readonly array $held;

	/** @param \Closure():?string $now what the file would say if compiled now, or null when it cannot be told */
	public function __construct( private readonly int $blog_id, private readonly string $file, private readonly \Closure $now ) {
		$this->held = array_map( static fn( $gen ): string => is_scalar( $gen ) ? (string) $gen : '', array_intersect_key( wp_load_alloptions(), array_flip( self::GENS ) ) );
	}

	/** Test seam: a new request. */
	public static function forget(): void {
		self::$told = array();
	}

	/** A file that no longer says what the tables do puts its whole site out of date. */
	public function take(): void {
		$switched = function_exists( 'switch_to_blog' ) && get_current_blog_id() !== $this->blog_id;
		if ( $switched ) {
			switch_to_blog( $this->blog_id );
		}
		try {
			$told = isset( self::$told[ $this->blog_id ] );
			if ( ! $told && array() !== array_filter( self::GENS, array( ServingPack::class, 'moved' ) ) ) {
				return; // a request that wrote read a file that is already old
			}
			$close = array_values( array_filter( array( 'fastcgi_finish_request', 'litespeed_finish_request' ), 'function_exists' ) )[0] ?? null;
			if ( null !== $close ) {
				$close(); // the page is the visitor's; this is not
			}
			$php = ( $this->now )();
			if ( null === $php || ! is_readable( $this->file ) || file_get_contents( $this->file ) === $php || ( ! $told && $this->savedMeanwhile() ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
				return;
			}
			// Written first: where the disk refuses it, the same look would purge every minute.
			if ( ServingPack::put( $this->file, $php ) && ! $told ) {
				self::$told[ $this->blog_id ] = true;
				self::expire();
			}
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/** Has a generation moved in the database since? Then a save did, and it told everybody. An unanswered question says yes. */
	private function savedMeanwhile(): bool {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ( %s, %s, %s )", ...self::GENS ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return true;
		}
		foreach ( $rows as $row ) {
			if ( ( $this->held[ $row['option_name'] ] ?? '' ) !== (string) $row['option_value'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Somebody else wrote this site's tables: every generation and every cache is of before. Each is told by name: a
	 * visit, and the main site of a network with no languages of its own, carry none of the purge's listeners.
	 */
	public static function expire(): void {
		ServingPack::bump();
		Routes::bumpGen();
		TermRoutes::bumpGen();
		TextIndex::restamp();
		MemoryState::flush();
		PassMemo::stale();
		Sitemap::purge();
		FulltextIndex::onPurgeEverything();
		if ( class_exists( 'WooCommerce', false ) ) {
			CacheKeys::stale();
		}
		( new CachePurge( new Registry(), new TranslationMemory() ) )->purgeAll();
		Hooks::action( 'zero_lingua/translation_purge', array(), array() );
	}
}
