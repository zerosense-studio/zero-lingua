<?php
/**
 * Where a Bricks document lives, and the units it owns: THE one definition, so collector and
 * Status::postHashes() cannot disagree.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Bricks;

use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Builders\Probe;
use ZeroLingua\Translate\Extractor;

final class Documents {

	public const META_CONTENT = '_bricks_page_content_2';
	public const META_HEADER  = '_bricks_page_header_2';
	public const META_FOOTER  = '_bricks_page_footer_2';

	public const TEMPLATE_POST_TYPE = 'bricks_template';

	/** The theme directory, as `get_option( 'template' )` spells it. */
	public const DIRECTORY = 'bricks';

	/**
	 * The floor: Bricks 2.4. Three surfaces the design stands on are `@since 2.4` (Frontend::get_render_context(),
	 * `bricks/wpml/translatable_control_types`, process_page_settings()); below it the lane would fatal.
	 */
	public const MIN_VERSION = '2.4';

	/** Memo for the theme-header read; null until asked. */
	private static ?string $header_version = null;

	private ?MediaLibrary $media;

	public function __construct( private readonly Extractor $extractor, ?MediaLibrary $media = null ) {
		$this->media = $media;
	}

	/** Shared MediaLibrary instance (memoises attachment lookups across extraction and serving). */
	public function media(): MediaLibrary {
		return $this->media ??= new MediaLibrary();
	}

	/** @return array{skeleton:string,placeholders:array<int,string>,hash:string}|null */
	public function mediaUnit( string $url ): ?array {
		return '' === $url ? null : $this->extractor->unit( $url, true );
	}

	/** @return array{skeleton:string,placeholders:array<int,string>,hash:string}|null */
	public function extractorUnit( string $text ): ?array {
		return '' === $text ? null : $this->extractor->unit( $text );
	}

	/**
	 * Is Bricks the theme here AT ALL, whatever its version? For rendersInsteadOfBlocks,
	 * Seo\BricksPageSettings::serves and Frontier::notes, which must answer on an old Bricks too.
	 */
	public static function present(): bool {
		return defined( 'BRICKS_VERSION' )
			|| class_exists( '\Bricks\Frontend' )
			|| ( function_exists( 'get_option' ) && self::DIRECTORY === get_option( 'template' ) );
	}

	/**
	 * The version of Bricks on this site, or '' when it cannot be read: `BRICKS_VERSION`, or before
	 * the theme loads, its `style.css` `Version:`. Memoised (asked once per registered surface).
	 */
	public static function version(): string {
		if ( defined( 'BRICKS_VERSION' ) ) {
			return (string) BRICKS_VERSION;
		}
		if ( null === self::$header_version ) {
			self::$header_version = '';
			if ( function_exists( 'wp_get_theme' ) ) {
				$theme = wp_get_theme( self::DIRECTORY );
				if ( $theme->exists() ) {
					self::$header_version = (string) $theme->get( 'Version' );
				}
			}
		}
		return self::$header_version;
	}

	/** Does this version string clear the floor? Pure. */
	public static function meetsFloor( string $version, string $floor = self::MIN_VERSION ): bool {
		return 1 === preg_match( '/^\d+(?:\.\d+)*/', trim( $version ), $m )
			&& version_compare( $m[0], $floor, '>=' );
	}

	/** THE GATE, and the only one. Is the Bricks lane on for this site? */
	public static function active(): bool {
		// Once the theme had its turn, Bricks is the theme only if it LOADED: WP-CLI's `--skip-themes`
		// keeps `template` and the header, and every `\Bricks\*` call would be a fatal.
		$skipped = ! defined( 'BRICKS_VERSION' ) && function_exists( 'did_action' ) && did_action( 'after_setup_theme' );
		return ! $skipped && self::present() && self::meetsFloor( self::version() );
	}

	/** Thin delegates to Builders\Probe for Bricks callers and existing tests. */
	public static function off( string $surface ): bool {
		return Probe::off( $surface );
	}

	public static function probeIfChanged(): void {
		Probe::probeIfChanged();
	}

	public static function probeKey( string $bricks, bool $css_files, int $etch, string $elementor = '' ): string {
		return Probe::probeKey( $bricks, $css_files, $etch, $elementor );
	}

	/** Bricks prints its CSS to files («CSS loading method»)? From its autoloaded settings row. */
	public static function cssFiles(): bool {
		$settings = function_exists( 'get_option' ) ? get_option( 'bricks_global_settings' ) : null;
		return is_array( $settings ) && 'file' === ( $settings['cssLoading'] ?? '' );
	}

	/** For the checks: forget the memoised theme-header read and probe off-map. */
	public static function forgetVersion(): void {
		self::$header_version = null;
		Probe::forget();
	}

	/**
	 * One of Bricks' site-wide libraries (`bricks_components`, `bricks_global_elements`), read where
	 * Bricks reads it: on a network with `$shared` on, the MAIN site's option (a subsite's own would be
	 * empty and serve source text). From the cache; rows still land in each site's own memory.
	 *
	 * @return mixed the stored value, or array() when there is none
	 */
	public static function library( string $option, string $shared ) {
		if ( is_multisite() && defined( $shared ) && constant( $shared ) ) {
			return get_blog_option( get_main_site_id(), $option, array() );
		}
		return get_option( $option, array() );
	}

	/**
	 * Every node of every area a post stores, flattened.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function nodes( int $post_id ): array {
		$nodes = array();
		foreach ( array( self::META_CONTENT, self::META_HEADER, self::META_FOOTER ) as $key ) {
			$tree = get_post_meta( $post_id, $key, true );
			if ( ! is_array( $tree ) ) {
				continue;
			}
			foreach ( $tree as $node ) {
				if ( is_array( $node ) ) {
					$nodes[] = $node;
				}
			}
		}
		return $nodes;
	}

	/** Does this post hold a Bricks document at all? */
	public static function has( int $post_id ): bool {
		return array() !== self::nodes( $post_id );
	}

	/** Is this post's TITLE an administration label rather than something a reader sees? */
	public static function titleIsAdminLabel( object $post ): bool {
		return self::TEMPLATE_POST_TYPE === ( $post->post_type ?? '' );
	}

	/**
	 * Does Bricks render this post INSTEAD of its `post_content`? With `bricks_to_wp` on, the tree is also
	 * serialized into `post_content`, and collecting both would count every sentence twice.
	 */
	public static function rendersInsteadOfBlocks( int $post_id ): bool {
		return self::present() && self::has( $post_id );
	}

	/**
	 * Deterministic slot for a Bricks element (`bricks:<post_id>:<element_id>`), capped at 95 bytes
	 * (L27101: `slot:` + 95 <= VARCHAR(100)). Unusual or overlong IDs fall back to a clean hash
	 * suffix so the key is always valid, stable, and safe for `|`-delimited ledgers.
	 */
	public static function elementSlot( int $post_id, string $element_id ): string {
		$element_id = trim( $element_id );
		if ( $post_id <= 0 || '' === $element_id ) {
			return '';
		}
		$clean = (string) preg_replace( '/[^a-zA-Z0-9_-]/', '', $element_id );
		$slot  = 'bricks:' . $post_id . ':' . $clean;
		if ( $clean === $element_id && '' !== $clean && strlen( $slot ) <= 95 ) {
			return $slot;
		}
		return 'bricks:' . $post_id . ':' . substr( $clean, 0, 24 ) . '~' . substr( md5( $element_id ), 0, 12 );
	}

	/**
	 * Slot map for one post's Bricks document: hash => deduplicated list of `bricks:<post_id>:<id>`.
	 *
	 * @return array<string,string[]>
	 */
	public function slotsFor( int $post_id ): array {
		$slots   = array();
		$nodes   = self::nodes( $post_id );
		$refused = Frontier::refusedIn( $nodes );
		foreach ( $nodes as $node ) {
			$el_id = is_scalar( $node['id'] ?? null ) ? (string) $node['id'] : '';
			if ( '' === $el_id || isset( $refused[ $el_id ] ) ) {
				continue;
			}
			$slot = self::elementSlot( $post_id, $el_id );
			if ( '' === $slot ) {
				continue;
			}
			$values = GlobalElements::rendersInPlaceOf( $node ) ? array() : Frontier::piecesIn( $node );
			foreach ( Components::instanceStrings( $node ) as $override ) {
				$values[] = $override;
			}
			foreach ( $values as $raw ) {
				$unit = $this->extractor->unit( (string) $raw );
				if ( $unit ) {
					$slots[ (string) $unit['hash'] ][ $slot ] = true;
				}
			}
		}
		return array_map( 'array_keys', $slots );
	}

	/**
	 * The translatable units of one post's Bricks document.
	 *
	 * @return array<string,array{skeleton:string}> hash => unit
	 */
	public function unitsFor( int $post_id ): array {
		$units   = array();
		$nodes   = self::nodes( $post_id );
		$refused = Frontier::refusedIn( $nodes ); // `translate="no"` and what is under it
		foreach ( $nodes as $node ) {
			if ( is_scalar( $node['id'] ?? null ) && isset( $refused[ (string) $node['id'] ] ) ) {
				continue;
			}
			$is_global = GlobalElements::rendersInPlaceOf( $node );
			$values    = $is_global ? array() : Frontier::piecesIn( $node );
			foreach ( Components::instanceStrings( $node ) as $override ) {
				$values[] = $override;
			}
			foreach ( $values as $raw ) {
				$unit = $this->extractor->unit( (string) $raw );
				if ( $unit ) {
					$units[ $unit['hash'] ] = array( 'skeleton' => $unit['skeleton'] );
				}
			}
			if ( ! $is_global ) {
				$this->collectNodeMedia( $node, $units );
				$this->collectNodeLinks( $node, $units );
			}
		}
		return $units;
	}

	/**
	 * The units of every component — site-global, no post owns them.
	 *
	 * @return array<string,array{skeleton:string}>
	 */
	public function componentUnits(): array {
		$units = array();
		foreach ( Components::strings() as $raw ) {
			$unit = $this->extractor->unit( (string) $raw );
			if ( $unit ) {
				$units[ $unit['hash'] ] = array( 'skeleton' => $unit['skeleton'] );
			}
		}
		foreach ( Components::all() as $component ) {
			$els     = (array) ( $component['elements'] ?? array() );
			$refused = Frontier::refusedIn( $els );
			foreach ( $els as $node ) {
				if ( is_array( $node ) && ! ( is_scalar( $node['id'] ?? null ) && isset( $refused[ (string) $node['id'] ] ) ) ) {
					$this->collectNodeMedia( $node, $units );
					$this->collectNodeLinks( $node, $units );
				}
			}
		}
		return $units;
	}

	/**
	 * The units of the global elements — site-global like a component's, no post owns them (GlobalElements). All
	 * of them, or the ones whose id is in `$only`: the prime asks only for the ones the trees it reads place.
	 *
	 * @param string[]|null $only global ids
	 * @return array<string,array{skeleton:string}>
	 */
	public function globalElementUnits( ?array $only = null ): array {
		$units = array();
		foreach ( GlobalElements::strings( $only ) as $raw ) {
			$unit = $this->extractor->unit( (string) $raw );
			if ( $unit ) {
				$units[ $unit['hash'] ] = array( 'skeleton' => $unit['skeleton'] );
			}
		}
		$wanted = null === $only ? null : array_fill_keys( array_map( 'strval', $only ), true );
		foreach ( GlobalElements::all() as $node ) {
			$gid = is_scalar( $node['global'] ?? null ) && '' !== (string) $node['global'] ? (string) $node['global'] : ( is_scalar( $node['id'] ?? null ) ? (string) $node['id'] : '' );
			if ( '' !== $gid && ( null === $wanted || isset( $wanted[ $gid ] ) ) && ! Frontier::refuses( $node ) ) {
				$this->collectNodeMedia( $node, $units );
				$this->collectNodeLinks( $node, $units );
			}
		}
		return $units;
	}

	/**
	 * Canonical media URLs owned by one Bricks element (image, logo, gallery, carousel, slider,
	 * testimonials, team-members). Excludes CSS `_background.image` (L27135) and dynamic tags.
	 *
	 * @param array<string,mixed> $node
	 * @return list<string>
	 */
	public static function mediaUrlsIn( array $node, MediaLibrary $media ): array {
		$name     = is_scalar( $node['name'] ?? null ) ? (string) $node['name'] : '';
		$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
		$entries  = array();
		if ( 'image' === $name ) {
			$entries[] = $settings['image'] ?? null;
			foreach ( is_array( $settings['sources'] ?? null ) ? $settings['sources'] : array() as $src ) {
				$entries[] = is_array( $src ) ? ( $src['image'] ?? null ) : null;
			}
		} elseif ( 'logo' === $name ) {
			$entries = array( $settings['logo'] ?? null, $settings['logoDark'] ?? null, $settings['logoInverse'] ?? null );
		} elseif ( 'image-gallery' === $name || ( 'carousel' === $name && ( ! isset( $settings['type'] ) || 'media' === $settings['type'] ) ) ) {
			$items = $settings['items'] ?? null;
			if ( is_array( $items ) && empty( $items['useDynamicData'] ) ) {
				$entries = is_array( $items['images'] ?? null ) ? $items['images'] : $items;
			}
		} elseif ( 'testimonials' === $name || 'team-members' === $name || 'slider' === $name ) {
			foreach ( is_array( $settings['items'] ?? null ) ? $settings['items'] : array() as $item ) {
				if ( is_array( $item ) ) {
					$entries[] = 'slider' === $name ? ( is_array( $item['background'] ?? null ) ? ( $item['background']['image'] ?? null ) : null ) : ( $item['image'] ?? null );
				}
			}
		}
		$out = array();
		foreach ( $entries as $entry ) {
			$url = self::mediaUrlOf( $entry, $media );
			if ( '' !== $url ) {
				$out[ $url ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Resolve one Bricks image setting (`['id' => ..., 'url' => ...]`) to its canonical URL or ''.
	 *
	 * @param mixed $entry
	 */
	public static function mediaUrlOf( $entry, MediaLibrary $media ): string {
		if ( ! is_array( $entry ) || ! empty( $entry['useDynamicData'] ) ) {
			return '';
		}
		$id = is_numeric( $entry['id'] ?? null ) ? (int) $entry['id'] : 0;
		if ( $id > 0 ) {
			return $media->urlFor( $id );
		}
		$raw = is_string( $entry['url'] ?? null ) && '' !== trim( $entry['url'] )
			? trim( $entry['url'] )
			: ( is_string( $entry['external'] ?? null ) ? trim( $entry['external'] ) : '' );
		return '' !== $raw && ! str_contains( $raw, '{' ) && $media->isImageSource( $raw ) ? $raw : '';
	}

	/**
	 * @param array<string,mixed>                  $node
	 * @param array<string,array{skeleton:string}> $units
	 */
	private function collectNodeMedia( array $node, array &$units ): void {
		foreach ( self::mediaUrlsIn( $node, $this->media() ) as $url ) {
			$unit = $this->extractor->unit( $url, true );
			if ( $unit ) {
				$units[ $unit['hash'] ] = array( 'skeleton' => $unit['skeleton'] );
			}
		}
	}

	/**
	 * @param array<string,mixed>                  $node
	 * @param array<string,array{skeleton:string}> $units
	 */
	private function collectNodeLinks( array $node, array &$units ): void {
		foreach ( Frontier::linkUrlsIn( $node ) as $url ) {
			$unit = $this->extractor->unit( $url, true );
			if ( $unit ) {
				$units[ $unit['hash'] ] = array( 'skeleton' => $unit['skeleton'] );
			}
		}
	}
}
