<?php
/**
 * A value per language for a field that is no text (an id, a list, an address: a PDF per language), kept in
 * one meta row (MAP) for the keys SiteOptions::langMeta() and `zero_lingua/per_language_meta` list (L24891).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Translate\MetaReadGate;

final class PerLanguageMeta {

	/** The post meta that holds a post's values per language. */
	public const MAP = '_zl_by_lang';

	/** @var array<string,true> the listed keys, for an isset(): read once the theme is set up (arm()) */
	private array $keys = array();

	/** @var array<string,string> explicit/stored types for the listed keys (read in arm()). */
	private array $types = array();

	/** @var array<string,array{0:mixed,1:mixed}> "blog:post_id" => [raw wp_cache value, decoded MAP] */
	private array $map_memo = array();

	public function __construct( private readonly Context $context ) {}

	/**
	 * Declared per-language keys, accepting plain strings and associative entries (`key => [type,label,mime]`).
	 *
	 * @return array<string,array{type:string,label:string,mime:string,pinned:bool,saved:bool}>
	 */
	public static function declared(): array {
		$stored = SiteOptions::langMeta();
		$types  = SiteOptions::langMetaTypes();
		$saved  = array_fill_keys( $stored, true );
		$out    = array();
		foreach ( (array) Hooks::filter( 'zero_lingua/per_language_meta', $stored ) as $k => $entry ) {
			if ( is_string( $entry ) && '' !== $entry ) {
				$out[ $entry ] = array( 'type' => $types[ $entry ] ?? '', 'label' => '', 'mime' => '', 'pinned' => ! isset( $saved[ $entry ] ), 'saved' => isset( $saved[ $entry ] ) );
			} elseif ( is_string( $k ) && '' !== $k && is_array( $entry ) ) {
				$t         = is_string( $entry['type'] ?? null ) && in_array( $entry['type'], SiteOptions::LANG_META_TYPES, true ) ? $entry['type'] : ( $types[ $k ] ?? '' );
				$out[ $k ] = array( 'type' => $t, 'label' => is_string( $entry['label'] ?? null ) ? trim( $entry['label'] ) : '', 'mime' => is_string( $entry['mime'] ?? null ) ? trim( $entry['mime'] ) : '', 'pinned' => ! isset( $saved[ $k ] ) || '' !== (string) ( $entry['type'] ?? '' ) || '' !== (string) ( $entry['label'] ?? '' ), 'saved' => isset( $saved[ $k ] ) );
			}
		}
		unset( $out[ self::MAP ] );
		return $out;
	}

	/** @return list<string> the meta keys held per language. */
	public static function keys(): array { return array_keys( self::declared() ); }

	/** @return array<string,string> key => type for keys with an explicit or stored type. */
	public static function types(): array {
		return array_filter( array_map( static fn( array $s ): string => $s['type'], self::declared() ), static fn( string $t ): bool => '' !== $t );
	}

	/**
	 * Nothing in wp-admin (MediaAlt says why). The list is read on after_setup_theme, not at boot
	 * (plugins_loaded): a theme's functions.php adds its keys through the filter, and loads after.
	 */
	public function register(): void {
		if ( ! $this->context->adminSide() ) {
			did_action( 'after_setup_theme' ) ? $this->arm() : add_action( 'after_setup_theme', array( $this, 'arm' ), PHP_INT_MAX, 0 );
		}
	}

	/** The list, and the read filter where it names a key: a site that lists none hooks nothing. */
	public function arm(): void {
		$d           = self::declared();
		$this->keys  = array_fill_keys( array_keys( $d ), true );
		$this->types = array_filter( array_map( static fn( array $s ): string => $s['type'], $d ), static fn( string $t ): bool => '' !== $t );
		if ( array() !== $this->keys ) {
			add_filter( 'get_post_metadata', array( $this, 'filter' ), 10, 4 );
			add_filter( 'the_posts', array( $this, 'primeTargets' ), 10, 1 );
		}
	}

	/**
	 * Batch-prime referenced IDs on translated archives.
	 *
	 * @param mixed $posts
	 * @return mixed
	 */
	public function primeTargets( $posts ) {
		if ( is_array( $posts ) && array() !== $posts && $this->context->translating() && MetaReadGate::isFrontendRead() ) {
			\ZeroLingua\LangMeta\Integrity::primeForPosts( $posts, $this->context->code(), $this->keys, $this->types );
		}
		return $posts;
	}

	/**
	 * @param mixed $value     Null until a filter answers the read.
	 * @param mixed $object_id The post.
	 * @param mixed $meta_key  The key ('' when every key is read).
	 * @param mixed $single    Whether the caller takes one value.
	 * @return mixed The language's values (WordPress takes [0] for a single read), or $value.
	 */
	public function filter( $value, $object_id, $meta_key, $single = false ) {
		if ( '' !== $meta_key && ( ! is_string( $meta_key ) || ! isset( $this->keys[ $meta_key ] ) ) ) {
			return $value;
		}
		if ( null !== $value || MetaReadGate::readingSourceNow() || ! $this->context->translating() || ! MetaReadGate::isFrontendRead() ) {
			return $value;
		}
		$post_id = is_numeric( $object_id ) ? (int) $object_id : 0;
		$map     = $this->mapFor( $post_id );
		$lang    = $this->context->code();
		$fbs     = Registry::fallbacksFor( $lang );
		$langs   = array() === $fbs ? array( $lang ) : array_merge( array( $lang ), $fbs );
		if ( '' !== $meta_key ) {
			$live = is_array( $map ) ? $this->liveFor( $post_id, $meta_key, $map[ $meta_key ] ?? null, $langs ) : array();
			return array() !== $live ? $live : $value;
		}
		// Every key: the stored rows, each listed key's in this language (or its fallback), serialized as stored.
		$own = array();
		foreach ( is_array( $map ) ? array_intersect_key( $map, $this->keys ) : array() as $key => $by_lang ) {
			$live = $this->liveFor( $post_id, (string) $key, $by_lang, $langs );
			if ( array() !== $live ) {
				$own[ $key ] = array_map( 'maybe_serialize', $live );
			}
		}
		if ( array() === $own ) {
			return $value;
		}
		$all = array_replace( (array) MetaReadGate::readingSource( static fn(): mixed => get_post_meta( $post_id ) ), $own );
		return $single ? array( $all ) : $all; // WordPress hands a single read [0]
	}

	/**
	 * @param list<string> $langs
	 * @return list<mixed>
	 */
	private function liveFor( int $post_id, string $key, mixed $by_lang, array $langs ): array {
		if ( ! is_array( $by_lang ) ) {
			return array();
		}
		foreach ( $langs as $code ) {
			$values = $by_lang[ $code ] ?? null;
			$live   = is_array( $values ) && array() !== $values ? \ZeroLingua\LangMeta\Integrity::liveValues( $post_id, $key, $this->types[ $key ] ?? '', array_values( $values ) ) : array();
			if ( array() !== $live ) {
				return $live;
			}
		}
		return array();
	}

	private function mapFor( int $post_id ): mixed {
		$cached = $post_id > 0 && function_exists( 'wp_cache_get' ) ? wp_cache_get( $post_id, 'post_meta' ) : false;
		if ( ! is_array( $cached ) ) {
			return get_post_meta( $post_id, self::MAP, true );
		}
		if ( ! isset( $cached[ self::MAP ][0] ) ) {
			return '';
		}
		$raw = $cached[ self::MAP ][0];
		$key = ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0 ) . ':' . $post_id;
		if ( isset( $this->map_memo[ $key ] ) && $this->map_memo[ $key ][0] === $raw ) {
			return $this->map_memo[ $key ][1];
		}
		return ( $this->map_memo[ $key ] = array( $raw, is_array( $raw ) ? $raw : maybe_unserialize( $raw ) ) )[1];
	}
}
