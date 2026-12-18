<?php
/**
 * Where an Elementor document lives and the units it owns: the single definition shared by
 * ElementorTranslator, Collector, Status and SeamCarry.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Elementor;

use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Translate\Extractor;

final class Documents {

	public const META_DATA          = '_elementor_data';
	public const META_EDIT_MODE     = '_elementor_edit_mode';
	public const META_TEMPLATE_TYPE = '_elementor_template_type';

	public const TEMPLATE_POST_TYPE = 'elementor_library';
	public const FLOATING_POST_TYPE = 'e-floating-buttons';

	/** Minimum Elementor version supported by this lane (covers 3.2x and 4.x). */
	public const MIN_VERSION = '3.20';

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
	public function extractorUnit( string $raw ): ?array {
		return $this->extractor->unit( $raw );
	}

	/**
	 * Deterministic slot identifier for one Elementor element (`elementor:<post_id>:<el_id>`),
	 * capped to fit `Gates::slotContext()` (`VARCHAR(100)` minus `slot:` = 95 B).
	 */
	public static function elementSlot( int $post_id, string $element_id ): string {
		$element_id = trim( $element_id );
		if ( $post_id <= 0 || '' === $element_id ) {
			return '';
		}
		$slot = 'elementor:' . $post_id . ':' . $element_id;
		return strlen( $slot ) <= 95 ? $slot : 'elementor:' . $post_id . ':' . substr( md5( $element_id ), 0, 12 );
	}

	/** Is Elementor installed and loaded on this request, whatever its version? */
	public static function present(): bool {
		return defined( 'ELEMENTOR_VERSION' ) || class_exists( '\Elementor\Plugin', false );
	}

	/** The running Elementor version, or '' when Elementor is not loaded. */
	public static function version(): string {
		return defined( 'ELEMENTOR_VERSION' ) ? (string) constant( 'ELEMENTOR_VERSION' ) : '';
	}

	/**
	 * Does this version string clear the floor? Pure. Only the numeric head is compared so a
	 * pre-release (`3.20-beta1`) counts as `3.20`; an unparseable string returns false.
	 */
	public static function meetsFloor( string $version, string $floor = self::MIN_VERSION ): bool {
		return 1 === preg_match( '/^\d+(?:\.\d+)*/', trim( $version ), $m )
			&& version_compare( $m[0], $floor, '>=' );
	}

	/** THE GATE: is the Elementor first-class lane active on this site? */
	public static function active(): bool {
		return self::present() && self::meetsFloor( self::version() );
	}

	/** True inside Elementor's editor, preview iframe, or editor AJAX save/render calls. */
	public static function isEditorOrPreview(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only editor/preview check.
		if ( isset( $_GET['elementor-preview'] ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- read-only AJAX action equality check.
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() && 'elementor_ajax' === ( $_REQUEST['action'] ?? '' ) ) {
			return true;
		}
		if ( class_exists( '\Elementor\Plugin', false ) && isset( \Elementor\Plugin::$instance ) ) {
			$el = \Elementor\Plugin::$instance;
			if ( isset( $el->editor ) && method_exists( $el->editor, 'is_edit_mode' ) && $el->editor->is_edit_mode() ) {
				return true;
			}
			if ( isset( $el->preview ) && method_exists( $el->preview, 'is_preview_mode' ) && $el->preview->is_preview_mode() ) {
				return true;
			}
		}
		return false;
	}

	/** Elementor's Global Styles Kit holds only design tokens, never visitor prose. */
	public static function isKit( int $post_id ): bool {
		return $post_id > 0 && 'kit' === get_post_meta( $post_id, self::META_TEMPLATE_TYPE, true );
	}

	/**
	 * Decoded `_elementor_data` tree for a post, or [] when empty, invalid, or a Kit.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function tree( int $post_id ): array {
		if ( $post_id <= 0 || self::isKit( $post_id ) ) {
			return array();
		}
		$raw = get_post_meta( $post_id, self::META_DATA, true );
		if ( is_array( $raw ) ) {
			return self::filterNodes( $raw );
		}
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? self::filterNodes( $decoded ) : array();
	}

	/** Does this post hold a non-empty Elementor document (excluding Kits)? */
	public static function has( int $post_id ): bool {
		return array() !== self::tree( $post_id );
	}

	/**
	 * Does Elementor render this post INSTEAD of `post_content`? Elementor's `save_plain_text()`
	 * writes derived HTML into `post_content`, so Collector/Status must skip it whenever built
	 * with Elementor (`_elementor_edit_mode === 'builder'`). Uses `present()`, not `active()`.
	 */
	public static function rendersInsteadOfBlocks( int $post_id ): bool {
		return self::present()
			&& 'builder' === get_post_meta( $post_id, self::META_EDIT_MODE, true )
			&& self::has( $post_id );
	}

	/** Elementor template and floating-button titles are admin labels, never visitor content. */
	public static function titleIsAdminLabel( object $post ): bool {
		$type = (string) ( $post->post_type ?? '' );
		return self::TEMPLATE_POST_TYPE === $type || self::FLOATING_POST_TYPE === $type;
	}

	/**
	 * All translatable units owned by one Elementor post (prose, dynamic-tag affixes, media URLs,
	 * external link URLs).
	 *
	 * @return array<string,array{skeleton:string}>
	 */
	public function unitsFor( int $post_id ): array {
		return $this->unitsInTree( self::tree( $post_id ) );
	}

	/**
	 * All translatable units in a decoded Elementor tree (reused by priming and unit tests).
	 *
	 * @param array<int,array<string,mixed>> $tree
	 * @return array<string,array{skeleton:string}>
	 */
	public function unitsInTree( array $tree ): array {
		$units = array();
		foreach ( Frontier::piecesInTree( $tree ) as $raw ) {
			$unit = $this->extractor->unit( $raw );
			if ( null !== $unit ) {
				$units[ (string) $unit['hash'] ] = array( 'skeleton' => (string) $unit['skeleton'] );
			}
		}
		foreach ( Frontier::mediaUrlsInTree( $tree, $this->media() ) as $url ) {
			$unit = $this->extractor->unit( $url, true );
			if ( null !== $unit ) {
				$units[ (string) $unit['hash'] ] = array( 'skeleton' => (string) $unit['skeleton'] );
			}
		}
		foreach ( Frontier::linkUrlsInTree( $tree ) as $url ) {
			$unit = $this->extractor->unit( $url, true );
			if ( null !== $unit ) {
				$units[ (string) $unit['hash'] ] = array( 'skeleton' => (string) $unit['skeleton'] );
			}
		}
		return $units;
	}

	/**
	 * Element slot paths for one Elementor post: hash => list of `elementor:<post_id>:<el_id>`.
	 *
	 * @return array<string,string[]>
	 */
	public function slotsFor( int $post_id ): array {
		return $this->slotsInTree( $post_id, self::tree( $post_id ) );
	}

	/**
	 * Element slot paths in a decoded Elementor tree (shared by priming, panel and tests).
	 *
	 * @param array<int,array<string,mixed>> $tree
	 * @return array<string,string[]>
	 */
	public function slotsInTree( int $post_id, array $tree ): array {
		if ( $post_id <= 0 ) {
			return array();
		}
		$slots = array();
		$walk  = function ( array $nodes ) use ( &$walk, &$slots, $post_id ): void {
			foreach ( $nodes as $node ) {
				if ( ! is_array( $node ) || Frontier::refuses( $node ) ) {
					continue;
				}
				$el_id = is_string( $node['id'] ?? null ) ? trim( $node['id'] ) : '';
				$slot  = '' !== $el_id ? self::elementSlot( $post_id, $el_id ) : '';
				if ( '' !== $slot ) {
					foreach ( Frontier::stringsIn( $node ) as $found ) {
						foreach ( Frontier::pieces( $found['kind'], $found['value'] ) as $piece ) {
							$unit = $this->extractor->unit( $piece );
							if ( null !== $unit ) {
								$slots[ (string) $unit['hash'] ][ $slot ] = true;
							}
						}
					}
				}
				if ( is_array( $node['elements'] ?? null ) && array() !== $node['elements'] ) {
					$walk( $node['elements'] );
				}
			}
		};
		$walk( $tree );
		return array_map( static fn( array $s ): array => array_keys( $s ), $slots );
	}

	/**
	 * @param array<mixed> $nodes
	 * @return array<int,array<string,mixed>>
	 */
	private static function filterNodes( array $nodes ): array {
		$out = array();
		foreach ( $nodes as $node ) {
			if ( is_array( $node ) ) {
				$out[] = $node;
			}
		}
		return $out;
	}
}
