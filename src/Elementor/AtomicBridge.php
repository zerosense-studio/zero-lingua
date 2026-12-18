<?php
/**
 * Elementor Atomic Widgets V4 bridge (Elementor 4.2.4, `modules/atomic-widgets/`, L27155):
 * covers the 4 basic atomic widgets (`e-heading`, `e-paragraph`, `e-button`, `e-image`) with typed
 * `$$type` props (`html-v3`, `image`, `link`, `attributes`, `classes`). V4 Components (`e-component`)
 * stay out of scope. Loaded lazily only when a document actually holds V4 widgets or props.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Elementor;

use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Translate\NoTranslate;

final class AtomicBridge {

	/**
	 * The 4 supported Atomic V4 widgets => [prose prop key => kind ('text'|'html'), or null for image].
	 *
	 * @var array<string,array{prop:string,kind:string}>
	 */
	public const WIDGETS = array(
		'e-heading'   => array( 'prop' => 'title', 'kind' => 'text' ),
		'e-paragraph' => array( 'prop' => 'paragraph', 'kind' => 'html' ),
		'e-button'    => array( 'prop' => 'text', 'kind' => 'text' ),
		'e-image'     => array( 'prop' => 'image', 'kind' => 'media' ),
	);

	/**
	 * Resolve the atomic element type from either `widgetType` or `elType`.
	 *
	 * @param array<string,mixed> $node
	 */
	public static function widgetType( array $node ): string {
		if ( is_string( $node['widgetType'] ?? null ) && '' !== $node['widgetType'] ) {
			return $node['widgetType'];
		}
		return is_string( $node['elType'] ?? null ) ? $node['elType'] : '';
	}

	/**
	 * Does this V4 settings array say `translate="no"` via `classes` or `attributes`?
	 *
	 * @param array<string,mixed> $settings
	 */
	public static function refuses( array $settings ): bool {
		$classes = is_array( $settings['classes'] ?? null ) ? $settings['classes'] : null;
		if ( null !== $classes && 'classes' === ( $classes['$$type'] ?? null ) && is_array( $classes['value'] ?? null ) ) {
			$joined = implode( ' ', array_filter( $classes['value'], 'is_string' ) );
			if ( NoTranslate::says( null, $joined ) ) {
				return true;
			}
		}
		$attrs = is_array( $settings['attributes'] ?? null ) ? $settings['attributes'] : null;
		if ( null !== $attrs && 'attributes' === ( $attrs['$$type'] ?? null ) && is_array( $attrs['value'] ?? null ) ) {
			foreach ( $attrs['value'] as $item ) {
				$pair = self::attrPair( $item );
				if ( null !== $pair && 'translate' === strtolower( $pair[0] ) && NoTranslate::says( $pair[1], null ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Extract displayable prose strings from ONE Atomic V4 node (`html-v3`, external image alt,
	 * and V4 `attributes` in `Frontier::TEXT_ATTRS`). Caller already checked `Frontier::refuses()`.
	 *
	 * @param array<string,mixed> $node
	 * @return list<array{path:string,value:string,kind:string}>
	 */
	public static function stringsIn( array $node ): array {
		$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
		if ( array() === $settings ) {
			return array();
		}
		$type = self::widgetType( $node );
		$out  = array();
		if ( isset( self::WIDGETS[ $type ] ) ) {
			$spec = self::WIDGETS[ $type ];
			if ( 'media' === $spec['kind'] ) {
				$alt = self::externalImageAlt( $settings['image'] ?? null );
				if ( '' !== $alt ) {
					$out[] = array( 'path' => 'image.src.alt', 'value' => $alt, 'kind' => 'text' );
				}
			} else {
				$text = self::htmlPropText( $settings[ $spec['prop'] ] ?? null );
				if ( '' !== trim( $text ) ) {
					$out[] = array( 'path' => $spec['prop'], 'value' => $text, 'kind' => $spec['kind'] );
				}
			}
		}
		if ( 'attributes' === ( $settings['attributes']['$$type'] ?? null ) && is_array( $settings['attributes']['value'] ?? null ) ) {
			foreach ( $settings['attributes']['value'] as $item ) {
				$pair = self::attrPair( $item );
				if ( null !== $pair && Frontier::isTextAttr( $pair[0] ) && '' !== trim( $pair[1] ) ) {
					$out[] = array( 'path' => 'attributes', 'value' => $pair[1], 'kind' => 'text' );
				}
			}
		}
		return $out;
	}

	/**
	 * Canonical media URL owned by an `e-image` node (empty for non-`e-image` or placeholder).
	 *
	 * @param array<string,mixed> $node
	 * @return list<string>
	 */
	public static function mediaUrlsIn( array $node, MediaLibrary $media ): array {
		if ( 'e-image' !== self::widgetType( $node ) ) {
			return array();
		}
		$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
		$url      = self::imageUrlOf( $settings['image'] ?? null, $media );
		return '' === $url ? array() : array( $url );
	}

	/**
	 * Resolve an Atomic V4 `image` prop (`$$type: 'image'`) to its canonical URL or ''.
	 *
	 * @param mixed $prop
	 */
	public static function imageUrlOf( $prop, MediaLibrary $media ): string {
		if ( ! is_array( $prop ) || 'image' !== ( $prop['$$type'] ?? null ) ) {
			return '';
		}
		$src = $prop['value']['src'] ?? null;
		if ( ! is_array( $src ) || 'image-src' !== ( $src['$$type'] ?? null ) || ! is_array( $src['value'] ?? null ) ) {
			return '';
		}
		$v  = $src['value'];
		$id = self::unwrappedInt( $v['id'] ?? null );
		if ( $id > 0 ) {
			return $media->urlFor( $id );
		}
		$raw = trim( self::unwrappedString( $v['url'] ?? null ) );
		if ( '' === $raw || str_contains( $raw, '/assets/images/placeholder.png' ) || str_contains( $raw, 'placeholder-image' ) ) {
			return '';
		}
		if ( $media->isLocalUploadUrl( $raw ) ) {
			$resolved = $media->idFor( $raw );
			return $resolved > 0 ? $media->urlFor( $resolved ) : '';
		}
		return $media->isImageSource( $raw ) ? $raw : '';
	}

	/**
	 * Attachment ID from an Atomic V4 `image` prop (`$$type: 'image'`), or 0 when external/absent.
	 *
	 * @param mixed $prop
	 */
	public static function imageIdOf( $prop ): int {
		if ( ! is_array( $prop ) || 'image' !== ( $prop['$$type'] ?? null ) ) {
			return 0;
		}
		$val = is_array( $prop['value'] ?? null ) ? $prop['value'] : null;
		$src = is_array( $val['src'] ?? null ) ? $val['src'] : null;
		$sv  = is_array( $src['value'] ?? null ) ? $src['value'] : null;
		return null !== $sv ? max( 0, self::unwrappedInt( $sv['id'] ?? null ) ) : 0;
	}

	/**
	 * Raw `link` destination URL owned by one Atomic V4 widget.
	 *
	 * @param array<string,mixed> $node
	 * @return list<string>
	 */
	public static function rawLinkUrlsIn( array $node ): array {
		if ( ! isset( self::WIDGETS[ self::widgetType( $node ) ] ) ) {
			return array();
		}
		$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
		$url      = self::linkUrlOf( $settings['link'] ?? null );
		return '' !== $url ? array( $url ) : array();
	}

	/**
	 * External `link` destination URL owned by one Atomic V4 widget (`! HomeUrl::owns()`).
	 *
	 * @param array<string,mixed>          $node
	 * @param (callable(string):bool)|null $owns
	 * @return list<string>
	 */
	public static function externalUrlsIn( array $node, ?callable $owns = null ): array {
		$urls = self::rawLinkUrlsIn( $node );
		return array() !== $urls && Frontier::isExternalUrl( $urls[0], $owns ) ? $urls : array();
	}

	/**
	 * Rewrite an Atomic V4 node's settings in memory on serve: prose (`html-v3`), V4 `attributes`,
	 * external `link` destination, and `e-image` per-language media replacement.
	 *
	 * @param array<string,mixed>                                            $node
	 * @param callable(string):(?string)                                     $one        Prose translator (already clamps via InlineHtml::namesSurvive).
	 * @param callable(string):(?string)                                     $swap_url   External URL translator.
	 * @param (callable(array<string,mixed>):(?array{id:int,url:string,alt?:string}))|null $swap_image Image prop resolver (null when media swap gate is off).
	 * @return array<string,mixed>
	 */
	public static function rewriteSettings( array $node, callable $one, callable $swap_url, ?callable $swap_image ): array {
		$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
		$type     = self::widgetType( $node );
		if ( isset( self::WIDGETS[ $type ] ) ) {
			$spec = self::WIDGETS[ $type ];
			if ( 'media' === $spec['kind'] ) {
				if ( is_array( $settings['image'] ?? null ) ) {
					$settings['image'] = self::rewriteImageProp( $settings['image'], $one, $swap_image );
				}
			} elseif ( isset( $settings[ $spec['prop'] ] ) ) {
				$settings[ $spec['prop'] ] = self::rewriteHtmlProp( $settings[ $spec['prop'] ], $spec['kind'], $one );
			}
			if ( is_array( $settings['link'] ?? null ) ) {
				$settings['link'] = self::rewriteLinkProp( $settings['link'], $swap_url );
			}
		}
		if ( 'attributes' === ( $settings['attributes']['$$type'] ?? null ) && is_array( $settings['attributes']['value'] ?? null ) ) {
			$settings['attributes']['value'] = self::rewriteAttributes( $settings['attributes']['value'], $one );
		}
		return $settings;
	}

	/**
	 * Append `data-zl-slot` to an Atomic V4 widget's `attributes` prop (editor-only, rendered by
	 * Twig's `render_custom_attributes` macro). Never called for anonymous visitors.
	 *
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	public static function withSlotAttr( array $settings, string $slot ): array {
		if ( '' === $slot ) {
			return $settings;
		}
		$attrs = is_array( $settings['attributes'] ?? null ) ? $settings['attributes'] : null;
		$items = ( null !== $attrs && 'attributes' === ( $attrs['$$type'] ?? null ) && is_array( $attrs['value'] ?? null ) )
			? $attrs['value']
			: array();
		foreach ( $items as $item ) {
			$pair = self::attrPair( $item );
			if ( null !== $pair && 'data-zl-slot' === strtolower( $pair[0] ) ) {
				return $settings;
			}
		}
		$items[]                = array(
			'$$type' => 'key-value',
			'value'  => array(
				'key'   => array( '$$type' => 'string', 'value' => 'data-zl-slot' ),
				'value' => array( '$$type' => 'string', 'value' => $slot ),
			),
		);
		$settings['attributes'] = array( '$$type' => 'attributes', 'value' => $items );
		return $settings;
	}

	/** @param mixed $prop */
	private static function htmlPropText( $prop ): string {
		if ( ! is_array( $prop ) ) {
			return '';
		}
		$t = $prop['$$type'] ?? null;
		if ( 'html-v3' === $t || 'html-v2' === $t ) {
			return self::unwrappedString( $prop['value']['content'] ?? null );
		}
		if ( 'html' === $t || 'string' === $t ) {
			return is_string( $prop['value'] ?? null ) ? $prop['value'] : '';
		}
		return '';
	}

	/**
	 * @param mixed                      $prop
	 * @param callable(string):(?string) $one
	 * @return mixed
	 */
	private static function rewriteHtmlProp( $prop, string $kind, callable $one ) {
		if ( ! is_array( $prop ) ) {
			return $prop;
		}
		$t = $prop['$$type'] ?? null;
		if ( 'html-v3' === $t || 'html-v2' === $t ) {
			$content = $prop['value']['content'] ?? null;
			if ( is_array( $content ) && 'string' === ( $content['$$type'] ?? null ) && is_string( $content['value'] ?? null ) && '' !== trim( $content['value'] ) ) {
				$prop['value']['content']['value'] = Frontier::rewrite( $kind, $content['value'], $one );
			} elseif ( is_string( $content ) && '' !== trim( $content ) ) {
				$prop['value']['content'] = Frontier::rewrite( $kind, $content, $one );
			}
			return $prop;
		}
		if ( ( 'html' === $t || 'string' === $t ) && is_string( $prop['value'] ?? null ) && '' !== trim( $prop['value'] ) ) {
			$prop['value'] = Frontier::rewrite( $kind, $prop['value'], $one );
		}
		return $prop;
	}

	/**
	 * @param array<string,mixed>                                            $prop
	 * @param callable(string):(?string)                                     $one
	 * @param (callable(array<string,mixed>):(?array{id:int,url:string,alt?:string}))|null $swap_image
	 * @return array<string,mixed>
	 */
	private static function rewriteImageProp( array $prop, callable $one, ?callable $swap_image ): array {
		if ( 'image' !== ( $prop['$$type'] ?? null ) || ! is_array( $prop['value'] ?? null ) ) {
			return $prop;
		}
		$val = $prop['value'];
		if ( ! is_array( $val['src'] ?? null ) ) {
			return $prop;
		}
		$src = $val['src'];
		if ( 'image-src' !== ( $src['$$type'] ?? null ) || ! is_array( $src['value'] ?? null ) ) {
			return $prop;
		}
		$sv          = $src['value'];
		$carried_alt = false;
		if ( null !== $swap_image ) {
			$swapped = $swap_image( $prop );
			if ( is_array( $swapped ) ) {
				if ( $swapped['id'] > 0 ) {
					// Image_Src_Prop_Type validates `$has_id xor $has_url`; clear url when setting id.
					$sv['id']  = array( '$$type' => 'image-attachment-id', 'value' => $swapped['id'] );
					$sv['url'] = null;
					unset( $sv['alt'] );
				} else {
					$sv['id']  = null;
					$sv['url'] = array( '$$type' => 'url', 'value' => $swapped['url'] );
					if ( ! array_key_exists( 'alt', $sv ) && '' !== ( $swapped['alt'] ?? '' ) ) {
						$sv['alt']   = array( '$$type' => 'string', 'value' => $swapped['alt'] );
						$carried_alt = true;
					}
				}
				$src['value']  = $sv;
				$val['src']    = $src;
				$prop['value'] = $val;
			}
		}
		if ( ! $carried_alt ) {
			$alt = self::externalImageAlt( $prop );
			if ( '' !== $alt ) {
				$tr = $one( $alt );
				if ( is_string( $tr ) && $tr !== $alt ) {
					if ( is_array( $sv['alt'] ?? null ) ) {
						$sv['alt']['value'] = $tr;
					} else {
						$sv['alt'] = $tr;
					}
					$src['value']  = $sv;
					$val['src']    = $src;
					$prop['value'] = $val;
				}
			}
		}
		return $prop;
	}

	/** @param mixed $prop */
	private static function externalImageAlt( $prop ): string {
		if ( ! is_array( $prop ) || 'image' !== ( $prop['$$type'] ?? null ) ) {
			return '';
		}
		$src = $prop['value']['src']['value'] ?? null;
		if ( ! is_array( $src ) || self::unwrappedInt( $src['id'] ?? null ) > 0 ) {
			return '';
		}
		return trim( self::unwrappedString( $src['alt'] ?? null ) );
	}

	/** @param mixed $prop */
	private static function linkUrlOf( $prop ): string {
		if ( ! is_array( $prop ) || 'link' !== ( $prop['$$type'] ?? null ) ) {
			return '';
		}
		$dest = $prop['value']['destination'] ?? null;
		if ( is_array( $dest ) && 'url' === ( $dest['$$type'] ?? null ) && is_string( $dest['value'] ?? null ) ) {
			return trim( $dest['value'] );
		}
		return '';
	}

	/**
	 * @param array<string,mixed>        $prop
	 * @param callable(string):(?string) $swap_url
	 * @return array<string,mixed>
	 */
	private static function rewriteLinkProp( array $prop, callable $swap_url ): array {
		$url = self::linkUrlOf( $prop );
		if ( '' === $url ) {
			return $prop;
		}
		$swapped = $swap_url( $url );
		if ( is_string( $swapped ) && '' !== $swapped && is_array( $prop['value'] ?? null ) && is_array( $prop['value']['destination'] ?? null ) ) {
			$val                = $prop['value'];
			$dest               = $val['destination'];
			$dest['value']      = $swapped;
			$val['destination'] = $dest;
			$prop['value']      = $val;
		}
		return $prop;
	}

	/**
	 * @param array<int,mixed>           $items
	 * @param callable(string):(?string) $one
	 * @return array<int,mixed>
	 */
	private static function rewriteAttributes( array $items, callable $one ): array {
		foreach ( $items as $i => $item ) {
			$pair = self::attrPair( $item );
			if ( null === $pair || ! Frontier::isTextAttr( $pair[0] ) || '' === trim( $pair[1] ) ) {
				continue;
			}
			$tr = $one( $pair[1] );
			if ( is_string( $tr ) && $tr !== $pair[1] && is_array( $item ) && is_array( $item['value'] ?? null ) ) {
				$iv = $item['value'];
				if ( is_array( $iv['value'] ?? null ) ) {
					$iv['value']['value'] = $tr;
				} else {
					$iv['value'] = $tr;
				}
				$item['value'] = $iv;
				$items[ $i ]   = $item;
			}
		}
		return $items;
	}

	/**
	 * Unwrap one `key-value` attribute item into `[key, value]`, or null.
	 *
	 * @param mixed $item
	 * @return array{0:string,1:string}|null
	 */
	private static function attrPair( $item ): ?array {
		if ( ! is_array( $item ) || 'key-value' !== ( $item['$$type'] ?? null ) || ! is_array( $item['value'] ?? null ) ) {
			return null;
		}
		$key = trim( self::unwrappedString( $item['value']['key'] ?? null ) );
		$val = self::unwrappedString( $item['value']['value'] ?? null );
		return '' === $key ? null : array( $key, $val );
	}

	/** @param mixed $v */
	private static function unwrappedString( $v ): string {
		if ( is_string( $v ) ) {
			return $v;
		}
		if ( is_array( $v ) && is_string( $v['value'] ?? null ) ) {
			return $v['value'];
		}
		return '';
	}

	/** @param mixed $v */
	private static function unwrappedInt( $v ): int {
		if ( is_numeric( $v ) ) {
			return (int) $v;
		}
		if ( is_array( $v ) && is_numeric( $v['value'] ?? null ) ) {
			return (int) $v['value'];
		}
		return 0;
	}
}
