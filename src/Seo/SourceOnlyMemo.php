<?php
/**
 * A built object an SEO plugin keeps in `wp_cache` under a languageless key (Yoast's `home-page` indexable,
 * `SeoPlugin::$sharedMemo`) neither outlives nor is handed to a translated request (L15430, L16772).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Lang\Context;

final class SourceOnlyMemo {

	/**
	 * The way in: ONE BELOW core's `rest_api_loaded`, which sits on `parse_request` at the
	 * default 10 and serves a REST request and `die()`s inside that same hook — so a later
	 * priority never runs for `/es/wp-json/…` at all.
	 */
	private const WAY_IN = 9;

	/** The way out: last, after anything that might have written the entry during `shutdown`. */
	private const WAY_OUT = PHP_INT_MAX;

	/** @var array<string,string[]> group => keys, resolved once from the active descriptor. */
	private array $entries = array();

	public function __construct( private readonly Context $context ) {}

	public function register(): void {
		$plugin = SeoPlugin::active();
		if ( null === $plugin || array() === $plugin->sharedMemo ) {
			return;
		}
		$this->entries = $plugin->sharedMemo;
		add_action( 'parse_request', array( $this, 'evict' ), self::WAY_IN );
		add_action( 'shutdown', array( $this, 'evict' ), self::WAY_OUT );
	}

	/**
	 * Clear the vendor's shared entries, and keep the rest of this request's writes to their
	 * groups out of the shared store — but only while a translation is being served, re-asked
	 * on every call, because the two points are far apart in the request and a switch can
	 * happen between them.
	 */
	public function evict(): void {
		if ( ! $this->context->translating() ) {
			return;
		}
		foreach ( $this->entries as $group => $keys ) {
			foreach ( $keys as $key ) {
				wp_cache_delete( $key, (string) $group );
			}
		}
		// After the deletes, never before: once a group is non-persistent a drop-in no longer
		// sends a delete for it to the shared store either, and the heal above needs it sent.
		wp_cache_add_non_persistent_groups( array_keys( $this->entries ) );
	}
}
