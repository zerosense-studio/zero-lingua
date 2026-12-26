<?php
/**
 * Registers SEO strings (our fields and the active SEO plugin's meta) as sources, plus SEOPress's per-type
 * templates as sources of the posts that render them, never global (Seo\GlobalTemplates has the reasoning).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Admin\PostMetabox;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Store\Producer;

final class MetaCollector {

	/**
	 * Who serves SEO here: `false` until asked, then the plugin name or null. Memoized per
	 * instance (read from constants, fixed per request) so storedOwnedSources(),
	 * orphanHashes() and metaRoles() take the same branch; also the seam tests steer.
	 */
	private string|false|null $active = false;

	/** @var (\Closure(int):void)|null Optional listener notified after an SEO meta write (syncs membership). */
	private ?\Closure $on_written = null;

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm
	) {}

	/** @param \Closure(int):void $fn */
	public function whenWritten( \Closure $fn ): void {
		$this->on_written = $fn;
	}

	private function activePlugin(): ?string {
		if ( false === $this->active ) {
			$this->active = MetaApplier::activeSeoPlugin();
		}
		return $this->active;
	}

	private function seopressLive(): bool {
		return GlobalTemplates::owns( $this->activePlugin() );
	}

	/**
	 * Two collection moments: `save_post` for what a post carries, and for SEOPress's templates `admin_init`
	 * (backfill, self-heal) plus `update_option_…` (also CLI and importers).
	 */
	public function register(): void {
		// save_post reaches onSave() through Core\PostSaved, in its order.
		// REST / Bulk AI / direct update_post_meta() write SEO meta after save_post (or without it).
		add_action( 'added_post_meta', array( $this, 'onMetaWrite' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'onMetaWrite' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'onMetaDelete' ), 10, 3 );
		if ( ! wp_doing_ajax() ) {
			add_action( 'admin_init', array( $this, 'collectGlobalTemplates' ) );
		}
		add_action( 'update_option_' . GlobalTemplates::OPTION, array( $this, 'collectGlobalTemplates' ) );
	}

	/**
	 * Collect SEO post meta written directly (REST API, Slim SEO Bulk AI, WP-CLI) and refresh membership.
	 *
	 * @param mixed $meta_id
	 * @param mixed $object_id
	 * @param mixed $meta_key
	 */
	public function onMetaWrite( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id );
		if ( ! $this->isSeoMetaKey( $meta_key ) ) {
			return;
		}
		$post_id = is_numeric( $object_id ) ? (int) $object_id : 0;
		$post    = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$this->onSave( $post->ID, $post );
		if ( null !== $this->on_written ) {
			( $this->on_written )( $post->ID );
		}
	}

	/**
	 * Refresh post membership when an SEO meta row is removed.
	 *
	 * @param mixed $meta_ids
	 * @param mixed $object_id
	 * @param mixed $meta_key
	 */
	public function onMetaDelete( $meta_ids, $object_id, $meta_key ): void {
		unset( $meta_ids );
		$post_id = is_numeric( $object_id ) ? (int) $object_id : 0;
		if ( ! $this->isSeoMetaKey( $meta_key ) || $post_id <= 0 ) {
			return;
		}
		if ( null !== $this->on_written ) {
			( $this->on_written )( $post_id );
		}
	}

	/** @param mixed $meta_key */
	private function isSeoMetaKey( $meta_key ): bool {
		if ( ! is_string( $meta_key ) || '' === $meta_key ) {
			return false;
		}
		return PostMetabox::SEO_TITLE === $meta_key
			|| PostMetabox::SEO_DESC === $meta_key
			|| SeoPlugin::ownsMetaPath( $meta_key );
	}

	/**
	 * Registers SEOPress's site-wide templates as sources, Producer::POST and never global:
	 * `is_global` is a one-way authorization latch canTranslateHash() trusts, and a collision
	 * with a private post's SEO title would widen read access. Each post reaches its template
	 * through storedOwnedSources().
	 */
	public function collectGlobalTemplates(): void {
		if ( ! $this->seopressLive() ) {
			return;
		}
		// The rows in one read, shared with SiteTemplates::collect() (same hook, same
		// memory); a row that already holds all this upsert writes is not written again
		// (TranslationMemory::sourceRowHolds()).
		$this->tm->sources()->primeSourceRows( GlobalTemplates::sourceHashes( $this->extractor ) );
		foreach ( GlobalTemplates::templates() as $template ) {
			$unit = $this->extractor->unit( $template );
			if ( $unit && ! $this->tm->sources()->sourceRowHolds( $unit['hash'], $unit['skeleton'], false, Producer::POST ) ) {
				$this->tm->sources()->upsertSource( $unit['hash'], $unit['skeleton'], false, Producer::POST );
			}
		}
	}

	/**
	 * @param mixed $post See Translate\Collector::onSave() — core can hand null.
	 *
	 * NOT A POST IN THE TRASH, NOR AN AUTO-DRAFT — Collector::onSave()'s own rule.
	 * wp_trash_post() saves the post, and the WPML import's close trashes its copies, each
	 * with its SEO title and description in ITS language: collected, every one would become
	 * a source row of the default language. A post that comes back from the trash is saved
	 * again, and collected then.
	 */
	public function onSave( int $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( 'trash' === $post->post_status || 'auto-draft' === $post->post_status ) {
			return;
		}
		$units = array();
		foreach ( $this->sources( $post_id ) as $value ) {
			$unit = $this->extractor->unit( $value );
			if ( $unit ) {
				$units[ (string) $unit['hash'] ] = (string) $unit['skeleton'];
			}
		}
		if ( array() === $units ) {
			return;
		}
		$hashes = array_keys( $units );
		$this->tm->sources()->primeSourceRows( $hashes );
		foreach ( $units as $hash => $skeleton ) {
			if ( ! $this->tm->sources()->sourceRowHolds( $hash, $skeleton, false, Producer::POST ) ) {
				$this->tm->sources()->upsertSource( $hash, $skeleton, false, Producer::POST );
			}
		}
		$this->tm->sources()->unprimeSourceRows( $hashes );
	}

	/**
	 * The source-hashes this collector contributes for a post (SEO meta), so
	 * membership tracking can count meta strings as "part of the post".
	 *
	 * @return string[]
	 */
	public function metaHashes( int $post_id ): array {
		$hashes = array();
		foreach ( $this->sources( $post_id ) as $value ) {
			$unit = $this->extractor->unit( $value );
			if ( $unit ) {
				$hashes[] = (string) $unit['hash'];
			}
		}
		return $hashes;
	}

	/**
	 * Hashes this post carries only because a deactivated SEO plugin left its meta.
	 *
	 * @return string[]
	 */
	public function orphanHashes( int $post_id ): array {
		$active = $this->activePlugin();
		$live   = array();
		$dead   = array();
		foreach ( $this->ownedSources( $post_id ) as $source ) {
			$unit = $this->extractor->unit( (string) $source['value'] );
			if ( ! $unit ) {
				continue;
			}
			// Our own two fields carry owner null, and activeSeoPlugin() answers null
			// when nobody else is in charge — so they are live exactly when they are
			// the branch MetaApplier took, by the same comparison as everyone else.
			if ( $source['owner'] === $active ) {
				$live[] = (string) $unit['hash'];
			} else {
				$dead[] = (string) $unit['hash'];
			}
		}
		return array_values( array_diff( array_unique( $dead ), $live ) );
	}

	/**
	 * What each SEO hash is (role, owner, live), so the panel can label strings no editor can point at, including
	 * whether a field is served at all. One entry per hash; a live copy wins.
	 *
	 * @return array<string,array{role:string,owner:?string,live:bool}>
	 */
	public function metaRoles( int $post_id ): array {
		$active = $this->activePlugin();
		$out    = array();
		foreach ( $this->ownedSources( $post_id ) as $source ) {
			$unit = $this->extractor->unit( (string) $source['value'] );
			if ( ! $unit ) {
				continue;
			}
			$hash = (string) $unit['hash'];
			$live = $source['owner'] === $active;
			if ( ! isset( $out[ $hash ] ) || ( $live && ! $out[ $hash ]['live'] ) ) {
				$out[ $hash ] = array(
					'role'  => (string) $source['role'],
					'owner' => $source['owner'],
					'live'  => $live,
				);
			}
		}
		return $out;
	}

	/**
	 * Every hash this class contributes, read from the stored source.
	 *
	 * @return string[]
	 */
	private function sources( int $post_id ): array {
		return array_column( $this->ownedSources( $post_id ), 'value' );
	}

	/**
	 * The same reads, each one carrying WHO owns it — the plugin whose name MetaApplier::activeSeoPlugin() would
	 * return, or null for our own two fields — and WHICH of the two SEO fields it is.
	 *
	 * @return array<int,array{owner:?string,role:string,value:string}>
	 */
	private function ownedSources( int $post_id ): array {
		return MetaTemplateTranslator::readingSource(
			fn(): array => $this->storedOwnedSources( $post_id )
		);
	}

	/**
	 * Our two fields (owner null), then every descriptor's reader in registry order, active or not: orphanHashes()
	 * judges leftovers.
	 *
	 * @return array<int,array{owner:?string,role:string,value:string}>
	 */
	private function storedOwnedSources( int $post_id ): array {
		$out    = array();
		$active = $this->activePlugin();
		foreach ( array( PostMetabox::SEO_TITLE, PostMetabox::SEO_DESC ) as $key ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( is_string( $value ) && '' !== $value ) {
				$out[] = array( 'owner' => null, 'role' => SeoPlugin::roleOf( $key ), 'value' => $value );
			}
		}
		foreach ( SeoPlugin::all() as $plugin ) {
			foreach ( $plugin->ownedSources( $post_id, $plugin->name === $active ) as $source ) {
				$out[] = array( 'owner' => $plugin->name, 'role' => $source['role'], 'value' => $source['value'] );
			}
		}
		return $out;
	}
}
