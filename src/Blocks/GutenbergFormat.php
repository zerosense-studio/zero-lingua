<?php
/**
 * The WordPress core block format (`core/paragraph`, `core/heading`, …); on Etch, by default only in a body
 * with no Etch block (BlockFormats::coreBlocksEnabled()).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Blocks;

use ZeroLingua\Translate\ClassicContent;

final class GutenbergFormat implements BlockFormat {

	/**
	 * Resolved LAZILY and injectable, for the reason EtchFormat gives: this class is
	 * unit-tested with plain arrays and no WordPress, and only the picture target
	 * ever asks the library anything.
	 */
	private ?MediaLibrary $media;

	public function __construct( ?MediaLibrary $media = null ) {
		$this->media = $media;
	}

	private function media(): MediaLibrary {
		if ( null === $this->media ) {
			$this->media = new MediaLibrary();
		}
		return $this->media;
	}

	/**
	 * Block name => where its translatable text lives: `tag` (text in an element; regex, closed by
	 * backreference), `tag`+`attr`, `prop` (attrs.label) or `media` (the first <img>'s picture, see
	 * swapMedia()); plus `url` (a link, scheme-guarded) and `nested` (only with inner blocks). A row is
	 * ALL-OR-NOTHING: a half-covered block reads complete while serving two languages, so
	 * core/navigation-submenu is out. tests/block-formats-check.php re-measures every row.
	 *
	 * @var array<string,array<int,array{tag?:string,attr?:string,prop?:string,url?:bool,raw?:bool,media?:string,nested?:bool,flat?:bool}>>
	 */
	private const TARGETS = array(
		'core/paragraph'      => array( array( 'tag' => 'p' ) ),
		'core/heading'        => array( array( 'tag' => 'h[1-6]' ) ),
		// Pre-WP-6.1 / pasted lists without inner core/list-item blocks; modern lists use core/list-item below.
		'core/list'           => array(
			array(
				'tag'  => 'li',
				'flat' => true,
			),
		),
		'core/list-item'      => array( array( 'tag' => 'li' ) ),
		'core/quote'          => array( array( 'tag' => 'cite' ) ),
		// Both of these need EVERY match in a chunk, not the first (innerSpans()): a
		// table holds its cells as many <th>/<td> in one chunk, and a pullquote keeps
		// its body in a bare <p> beside the <cite>.
		'core/pullquote'      => array( array( 'tag' => 'p' ), array( 'tag' => 'cite' ) ),
		'core/table'          => array( array( 'tag' => 'th|td' ), array( 'tag' => 'figcaption' ) ),
		'core/verse'          => array( array( 'tag' => 'pre' ) ),
		'core/preformatted'   => array( array( 'tag' => 'pre' ) ),
		'core/code'           => array( array( 'tag' => 'code' ) ),
		// The label AND the href: an external button URL is a per-language
		// override (url=true), the same capability etch/element's href has.
		'core/button'         => array(
			array( 'tag' => 'a' ),
			array(
				'tag'  => 'a',
				'attr' => 'href',
				'url'  => true,
			),
		),
		// Only its links' href (url=true, as core/button's): its words, title and aria-label are
		// the HTML seam's rows. `raw`: author HTML, read through ClassicContent::masked(), so a
		// link inside a script, a comment or a translate="no" region is never located.
		'core/html'           => array(
			array(
				'tag'  => 'a',
				'attr' => 'href',
				'url'  => true,
				'raw'  => true,
			),
		),
		'core/details'        => array( array( 'tag' => 'summary' ) ),
		'core/embed'          => array( array( 'tag' => 'figcaption' ) ),
		'core/audio'          => array( array( 'tag' => 'figcaption' ) ),
		'core/video'          => array( array( 'tag' => 'figcaption' ) ),
		// The alt, the caption — and the picture itself, which is not a string in
		// the markup but an attachment: see mediaSpan() for what crosses the seam and
		// swapMedia() for the three places the answer has to be written.
		'core/image'          => array(
			array( 'media' => 'img' ),
			array(
				'tag'  => 'a',
				'attr' => 'href',
				'url'  => true,
			),
			array(
				'tag'  => 'img',
				'attr' => 'alt',
			),
			array( 'tag' => 'figcaption' ),
		),
		// The gallery's OWN caption, only with inner blocks: since WP 5.9 each picture is its own
		// core/image (served above), so the caption after the last null marker is the one string it
		// adds. A pre-5.9 gallery (`ids`) would be covered by halves, so it is not claimed.
		'core/gallery'        => array(
			array(
				'tag'    => 'figcaption',
				'nested' => true,
			),
		),
		// Static cover image (skipped when useFeaturedImage is set; _thumbnail_id covers that).
		'core/cover'          => array(
			array( 'media' => 'cover' ),
			array(
				'tag'  => 'img',
				'attr' => 'alt',
			),
		),
		// Static media-text image (skipped for video or useFeaturedImage).
		'core/media-text'     => array(
			array( 'media' => 'media-text' ),
			array(
				'tag'  => 'img',
				'attr' => 'alt',
			),
		),
		// Block-based navigation keeps its label and URL in block attributes, not in
		// markup — the one place where core looks like Etch.
		'core/navigation-link'    => array(
			array( 'prop' => 'label' ),
			array(
				'prop' => 'url',
				'url'  => true,
			),
		),
		// No text of its own; claimed so refs() can report the synced pattern it
		// pulls in, exactly as etch/loop is claimed for its loop id.
		'core/block'          => array(),
	);

	/** @return string[] */
	public function blockNames(): array {
		return array_keys( self::TARGETS );
	}

	/**
	 * @param array<string,mixed> $block
	 * @return array<int,array{value:string,url:bool}>
	 */
	public function fields( array $block ): array {
		$values = array();
		foreach ( $this->spans( $block ) as $span ) {
			$values[] = array(
				'value' => $span['value'],
				'url'   => $span['url'],
			);
		}
		return $values;
	}

	/**
	 * @param array<string,mixed> $block
	 * @param callable(string,bool=,bool=):(string|null) $translate
	 * @param (callable(string[]):void)|null              $prime     not used: a core block's units are
	 *                                                               asked here, one by one, and have no
	 *                                                               later pass to announce.
	 * @return array<string,mixed>
	 */
	public function swap( array $block, callable $translate, ?callable $prime = null ): array {
		$spans = $this->spans( $block );
		if ( array() === $spans ) {
			return $block;
		}

		// Resolve translations in document order (so per-occurrence slots count forward), then
		// splice descending by (chunk, offset) so earlier replacements never shift later offsets.
		if ( count( $spans ) > 1 ) {
			usort(
				$spans,
				static fn( array $a, array $b ): int => array( $a['chunk'], $a['offset'] ) <=> array( $b['chunk'], $b['offset'] )
			);
		}
		foreach ( $spans as $k => $span ) {
			$spans[ $k ]['swapped'] = $translate( $span['value'], $span['url'] );
		}

		// Nesting is resolved at DISCOVERY (see spans()), so what arrives here is a
		// set of disjoint spans and the descending splice is provably safe.
		$touched = false;
		$picture = null;
		for ( $i = count( $spans ) - 1; $i >= 0; $i-- ) {
			$span    = $spans[ $i ];
			$swapped = $span['swapped'];
			if ( null === $swapped ) {
				continue; // Untranslated (or refused by a guard) → keep the source.
			}
			if ( '' !== $span['quote'] && ! self::fitsInsideAttribute( $swapped, $span['quote'] ) ) {
				continue;
			}
			if ( null !== $span['media'] ) {
				// Written LAST, once every text span is spliced: the picture rewrites
				// the whole <img> tag, and the alt span lives inside that same tag.
				$picture = array( $span, $swapped );
				continue;
			}
			if ( '' === $span['prop'] ) {
				$inner = is_array( $block['innerContent'] ?? null ) ? $block['innerContent'] : array();
				$chunk = $inner[ $span['chunk'] ] ?? null;
				if ( ! is_string( $chunk ) ) {
					continue;
				}
				$inner[ $span['chunk'] ] = substr_replace( $chunk, $swapped, $span['offset'], $span['length'] );
				$block['innerContent']   = $inner;
			} else {
				$attrs                  = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				$attrs[ $span['prop'] ] = $swapped;
				$block['attrs']         = $attrs;
			}
			$touched = true;
		}

		if ( null !== $picture ) {
			$before  = $block;
			$block   = $this->swapMedia( $block, $picture[0], $picture[1] );
			$touched = $touched || $before !== $block;
		}

		// innerHTML is the concatenation of the string chunks — the same thing the
		// block parser builds. WP_Block::render() reads inner_content, not
		// inner_html, so this is not what makes the swap visible; it keeps the
		// parsed block SELF-CONSISTENT for anything else reading it downstream.
		if ( $touched && isset( $block['innerHTML'] ) && is_array( $block['innerContent'] ?? null ) ) {
			$block['innerHTML'] = implode( '', array_filter( $block['innerContent'], 'is_string' ) );
		}

		return $block;
	}

	/**
	 * @param array<string,mixed> $block
	 * @return array{posts:array<int,int>,loops:array<int,string>}
	 */
	public function refs( array $block ): array {
		$posts = array();
		if ( 'core/block' === ( $block['blockName'] ?? '' ) ) {
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$ref   = is_numeric( $attrs['ref'] ?? null ) ? (int) $attrs['ref'] : 0;
			if ( $ref ) {
				$posts[] = $ref;
			}
		}
		return array(
			'posts' => $posts,
			'loops' => array(),
		);
	}

	/**
	 * A synced pattern is a plain `wp_block` post: its strings live in post_content and are found by the ordinary
	 * walk, so there is no separate definition layer the way Etch component props are.
	 *
	 * @return string[]
	 */
	public function definitionValues( int $post_id ): array {
		return array();
	}

	/**
	 * Every translatable span in a block, located ONCE for both halves, so the panel and the render never disagree
	 * about which strings exist.
	 *
	 * @param array<string,mixed> $block
	 * @return array<int,array{chunk:int,offset:int,length:int,value:string,prop:string,quote:string,url:bool,media:int|null}>
	 */
	private function spans( array $block ): array {
		$bname   = is_scalar( $block['blockName'] ?? null ) ? (string) $block['blockName'] : '';
		$targets = self::TARGETS[ $bname ] ?? null;
		if ( null === $targets || array() === $targets ) {
			return array();
		}

		$out    = array();
		$chunks = is_array( $block['innerContent'] ?? null ) ? $block['innerContent'] : array();
		$attrs  = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

		foreach ( $targets as $target ) {
			if ( ! empty( $target['nested'] ) && ! in_array( null, $chunks, true ) ) {
				continue; // No inner blocks: the shape this target does not cover.
			}
			if ( ! empty( $target['flat'] ) && in_array( null, $chunks, true ) ) {
				continue; // Inner blocks present (e.g. core/list-item): child blocks own the items.
			}
			if ( isset( $target['media'] ) ) {
				$picture = $this->mediaSpan( $block, $chunks, $target['media'] );
				if ( null !== $picture ) {
					$out[] = $picture;
				}
				continue;
			}
			$is_url = ! empty( $target['url'] );
			if ( isset( $target['prop'] ) ) {
				$value = $attrs[ $target['prop'] ] ?? null;
				if ( is_string( $value ) && '' !== $value ) {
					$out[] = array(
						'chunk'  => -1,
						'offset' => 0,
						'length' => 0,
						'value'  => $value,
						'prop'   => $target['prop'],
						'quote'  => '',
						'url'    => $is_url,
						'media'  => null,
					);
				}
				continue;
			}

			$tag = $target['tag'] ?? '';
			if ( '' === $tag ) {
				continue;
			}

			foreach ( $chunks as $i => $chunk ) {
				// null markers stand in for inner blocks; each of those is filtered
				// on its own pass through render_block_data.
				if ( ! is_string( $chunk ) ) {
					continue;
				}
				$read  = empty( $target['raw'] ) ? $chunk : ClassicContent::masked( $chunk );
				$found = isset( $target['attr'] )
					? self::attrSpans( $read, $tag, (string) $target['attr'] )
					: self::innerSpans( $read, $tag );
				foreach ( $found as $span ) {
					$out[] = array(
						'chunk'  => (int) $i,
						'offset' => $span[0],
						'length' => $span[1],
						'value'  => substr( $chunk, $span[0], $span[1] ),
						'prop'   => '',
						'quote'  => $span[2],
						'url'    => $is_url,
						'media'  => null,
					);
				}
			}
		}

		foreach ( self::zlTextAttrSpans( $chunks ) as $span ) {
			$out[] = $span;
		}

		return count( $out ) > 1 ? self::withoutNested( $out ) : $out;
	}

	/**
	 * Locate declarative `data-zl-text-*="..."` attributes in opening tags (fast-path when absent).
	 *
	 * @param array<int|string,mixed> $chunks
	 * @return array<int,array{chunk:int,offset:int,length:int,value:string,prop:string,quote:string,url:bool,media:int|null}>
	 */
	private static function zlTextAttrSpans( array $chunks ): array {
		$out = array();
		foreach ( $chunks as $i => $chunk ) {
			if ( ! is_string( $chunk ) || false === stripos( $chunk, 'data-zl-text-' ) ) {
				continue;
			}
			$masked = ClassicContent::masked( $chunk );
			if ( ! preg_match_all( '/<[a-z][a-z0-9:-]*\b[^>]*>/i', $masked, $tags, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $tags[0] as $tag_hit ) {
				$tag_str = $tag_hit[0];
				$tag_off = (int) $tag_hit[1];
				if ( false === stripos( $tag_str, 'data-zl-text-' ) ) {
					continue;
				}
				if ( ! preg_match_all( '/\bdata-zl-text-[a-z0-9][a-z0-9_-]*\s*=\s*(["\'])([^"\']*)\1/i', $tag_str, $attrs, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
					continue;
				}
				foreach ( $attrs as $m ) {
					$val = $m[2][0];
					if ( '' === trim( $val ) ) {
						continue;
					}
					$off   = $tag_off + (int) $m[2][1];
					$len   = strlen( $val );
					$out[] = array(
						'chunk'  => (int) $i,
						'offset' => $off,
						'length' => $len,
						'value'  => substr( $chunk, $off, $len ),
						'prop'   => '',
						'quote'  => $m[1][0],
						'url'    => false,
						'media'  => null,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * The picture a `core/image` shows, as one translatable, or null. As `etch/dynamic-image`: a library image
	 * crosses as the attachment's canonical URL, a bare src as itself; `url` true (discounted from completeness).
	 *
	 * @param array<string,mixed>    $block
	 * @param array<int|string,mixed> $chunks
	 * @return array{chunk:int,offset:int,length:int,value:string,prop:string,quote:string,url:bool,media:int}|null
	 */
	private function mediaSpan( array $block, array $chunks, string $kind ): ?array {
		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		if ( ( 'cover' === $kind || 'media-text' === $kind ) && ! empty( $attrs['useFeaturedImage'] ) ) {
			return null;
		}
		if ( 'media-text' === $kind && isset( $attrs['mediaType'] ) && 'image' !== $attrs['mediaType'] ) {
			return null;
		}
		$id_key  = 'media-text' === $kind ? 'mediaId' : 'id';
		$url_key = 'media-text' === $kind ? 'mediaUrl' : 'url';
		foreach ( $chunks as $i => $chunk ) {
			if ( ! is_string( $chunk ) ) {
				continue;
			}
			$tag = self::firstTag( $chunk, 'img' );
			if ( null !== $tag ) {
				$src = self::quotedAttr( $tag[1], 'src' );
				if ( null === $src ) {
					return null;
				}
				$id = (int) ( $attrs[ $id_key ] ?? 0 );
				if ( $id <= 0 && preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', (string) ( self::quotedAttr( $tag[1], 'class' )[1] ?? '' ), $m ) ) {
					$id = (int) $m[1];
				}
				$value = $id > 0 ? $this->media()->urlFor( $id ) : trim( $src[1] );
				if ( '' === $value || 0 === stripos( $value, 'data:' ) ) {
					return null;
				}
				return array(
					'chunk'  => (int) $i,
					'offset' => $tag[0] + $src[0],
					'length' => strlen( $src[1] ),
					'value'  => $value,
					'prop'   => '',
					'quote'  => $src[2],
					'url'    => true,
					'media'  => max( 0, $id ),
				);
			}
			// Cover with parallax/repeat uses style="background-image:url(...)".
			if ( 'cover' === $kind && preg_match( '/background-image\s*:\s*url\(\s*(["\']?)([^)"\']+)\1\s*\)/i', $chunk, $bg, PREG_OFFSET_CAPTURE ) ) {
				$id = (int) ( $attrs['id'] ?? 0 );
				if ( $id <= 0 && preg_match( '/\bwp-image-(\d+)\b/', $chunk, $m ) ) {
					$id = (int) $m[1];
				}
				$raw   = trim( (string) ( $attrs[ $url_key ] ?? $bg[2][0] ) );
				$value = $id > 0 ? $this->media()->urlFor( $id ) : $raw;
				if ( '' === $value || 0 === stripos( $value, 'data:' ) ) {
					return null;
				}
				return array(
					'chunk'  => (int) $i,
					'offset' => (int) $bg[2][1],
					'length' => strlen( (string) $bg[2][0] ),
					'value'  => $value,
					'prop'   => '',
					'quote'  => '"',
					'url'    => true,
					'media'  => max( 0, $id ),
				);
			}
		}
		return null;
	}

	/**
	 * Swap a translated picture across src, class token, width/height (if fixed) and block attrs.
	 * A deleted local upload falls back cleanly to the original block (0-byte diff).
	 *
	 * @param array<string,mixed>                                                                                   $block
	 * @param array{chunk:int,offset:int,length:int,value:string,prop:string,quote:string,url:bool,media:int|null} $span
	 * @return array<string,mixed>
	 */
	private function swapMedia( array $block, array $span, string $swapped ): array {
		if ( $swapped === $span['value'] ) {
			return $block;
		}
		$inner = is_array( $block['innerContent'] ?? null ) ? $block['innerContent'] : array();
		$chunk = $inner[ $span['chunk'] ] ?? null;
		if ( ! is_string( $chunk ) ) {
			return $block;
		}
		$target = $this->media()->idFor( $swapped );
		if ( 0 === $target && $this->media()->isLocalUploadUrl( $swapped ) ) {
			return $block;
		}
		$name     = is_scalar( $block['blockName'] ?? null ) ? (string) $block['blockName'] : '';
		$attrs    = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$is_mt    = 'core/media-text' === $name;
		$size_key = $is_mt ? 'mediaSizeSlug' : 'sizeSlug';
		$size     = is_string( $attrs[ $size_key ] ?? null ) ? $attrs[ $size_key ] : '';
		$src      = $swapped;
		if ( $target > 0 ) {
			$sized = $this->media()->sizedUrlFor( $target, $size );
			$src   = '' !== $sized ? $sized : $swapped;
		}

		$tag = self::firstTag( $chunk, 'img' );
		if ( null !== $tag ) {
			$new = self::withAttr( $tag[1], 'src', $src );
			if ( null === $new ) {
				return $block;
			}
			if ( (int) $span['media'] > 0 ) {
				$new = self::withImageToken( $new, $target );
			}
			if ( $target > 0 ) {
				$new = self::withFixedDimensions( $new, $target, $size );
			}
			$inner[ $span['chunk'] ] = substr_replace( $chunk, $new, $tag[0], strlen( $tag[1] ) );
			$block['innerContent']   = $inner;
		} elseif ( 'core/cover' === $name && preg_match( '/background-image\s*:\s*url\(\s*(["\']?)([^)"\']+)\1\s*\)/i', $chunk, $bg, PREG_OFFSET_CAPTURE ) ) {
			if ( ! self::fitsInsideAttribute( $src, '"' ) || ! self::fitsInsideAttribute( $src, "'" ) || str_contains( $src, ')' ) ) {
				return $block;
			}
			$replaced = substr_replace( $chunk, $src, (int) $bg[2][1], strlen( (string) $bg[2][0] ) );
			if ( (int) $span['media'] > 0 ) {
				$replaced = (string) preg_replace( '/\bwp-image-\d+\b/', $target > 0 ? 'wp-image-' . $target : '', $replaced );
			}
			$inner[ $span['chunk'] ] = $replaced;
			$block['innerContent']   = $inner;
		} else {
			return $block;
		}

		$id_keys       = $is_mt ? array( 'mediaId' ) : array( 'id', 'data-id' );
		$touched_attrs = false;
		foreach ( $id_keys as $key ) {
			if ( ! isset( $attrs[ $key ] ) ) {
				continue;
			}
			$touched_attrs = true;
			if ( $target > 0 ) {
				$attrs[ $key ] = 'data-id' === $key ? (string) $target : $target;
			} else {
				unset( $attrs[ $key ] );
			}
		}
		$url_key = $is_mt ? 'mediaUrl' : 'url';
		if ( ( $is_mt || 'core/cover' === $name ) && isset( $attrs[ $url_key ] ) ) {
			$attrs[ $url_key ] = $src;
			$touched_attrs     = true;
		}
		if ( $touched_attrs ) {
			$block['attrs'] = $attrs;
		}
		return $block;
	}

	/** Update fixed HTML width/height attributes on an <img> when the author/import wrote them. */
	private static function withFixedDimensions( string $tag, int $target, string $size ): string {
		if ( null === self::quotedAttr( $tag, 'width' ) && null === self::quotedAttr( $tag, 'height' ) ) {
			return $tag;
		}
		if ( ! function_exists( 'wp_get_attachment_metadata' ) ) {
			return $tag;
		}
		$meta = wp_get_attachment_metadata( $target );
		if ( ! is_array( $meta ) ) {
			return $tag;
		}
		$dims = ( '' !== $size && isset( $meta['sizes'][ $size ] ) && is_array( $meta['sizes'][ $size ] ) ) ? $meta['sizes'][ $size ] : $meta;
		$w    = (int) ( $dims['width'] ?? 0 );
		$h    = (int) ( $dims['height'] ?? 0 );
		if ( $w > 0 && $h > 0 ) {
			$tag = self::withAttr( $tag, 'width', (string) $w ) ?? $tag;
			$tag = self::withAttr( $tag, 'height', (string) $h ) ?? $tag;
		}
		return $tag;
	}

	/**
	 * The first `<$tag_re>` start tag in a chunk, as [offset, the tag's text].
	 *
	 * @return array{0:int,1:string}|null
	 */
	private static function firstTag( string $chunk, string $tag_re ): ?array {
		if ( ! preg_match( '#<(?:' . $tag_re . ')(?:\s[^>]*)?/?>#i', $chunk, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		return array( (int) $m[0][1], (string) $m[0][0] );
	}

	/**
	 * One QUOTED attribute of a tag's text, as [offset of the value, value, quote].
	 * Unquoted values are not located, for the reason attrSpans() gives.
	 *
	 * @return array{0:int,1:string,2:string}|null
	 */
	private static function quotedAttr( string $tag, string $attr ): ?array {
		if ( ! preg_match( '#\s' . preg_quote( $attr, '#' ) . '\s*=\s*(["\'])(.*?)\1#is', $tag, $a, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		return array( (int) $a[2][1], (string) $a[2][0], (string) $a[1][0] );
	}

	/** The tag with one quoted attribute's value replaced, or null when it is absent or the value cannot sit inside it. */
	private static function withAttr( string $tag, string $attr, string $value ): ?string {
		$found = self::quotedAttr( $tag, $attr );
		if ( null === $found || ! self::fitsInsideAttribute( $value, $found[2] ) ) {
			return null;
		}
		return substr_replace( $tag, $value, $found[0], strlen( $found[1] ) );
	}

	/**
	 * The tag with its `wp-image-{id}` token naming $id — or gone, when $id is 0.
	 *
	 * Every such token, not only the one matching the block's id: WordPress keys
	 * srcset on whatever the class says, and core's own binding code rewrites it the
	 * same way. The class attribute is dropped when the token was all it held.
	 */
	private static function withImageToken( string $tag, int $id ): string {
		$class = self::quotedAttr( $tag, 'class' );
		if ( null === $class ) {
			return $tag;
		}
		$tokens = preg_split( '/\s+/', trim( $class[1] ) );
		$tokens = is_array( $tokens ) ? $tokens : array();
		$kept   = array();
		foreach ( $tokens as $token ) {
			if ( preg_match( '/^wp-image-\d+$/', $token ) ) {
				if ( $id > 0 ) {
					$kept[] = 'wp-image-' . $id;
				}
				continue;
			}
			if ( '' !== $token ) {
				$kept[] = $token;
			}
		}
		if ( array() !== $kept ) {
			return substr_replace( $tag, implode( ' ', $kept ), $class[0], strlen( $class[1] ) );
		}
		// Drop ` class="…"` whole: the value's offset minus the name, `=` and quote.
		if ( preg_match( '#\sclass\s*=\s*(["\']).*?\1#is', $tag, $m, PREG_OFFSET_CAPTURE ) ) {
			return substr_replace( $tag, '', (int) $m[0][1], strlen( (string) $m[0][0] ) );
		}
		return $tag;
	}

	/**
	 * Drop any span wholly contained inside another (an `img` alt inside a `figcaption`). Here, not at splice
	 * time, so fields() and swap() read the same list. The CONTAINER wins: it already holds the nested text.
	 *
	 * @param array<int,array{chunk:int,offset:int,length:int,value:string,prop:string,quote:string,url:bool,media:int|null}> $spans
	 * @return array<int,array{chunk:int,offset:int,length:int,value:string,prop:string,quote:string,url:bool,media:int|null}>
	 */
	private static function withoutNested( array $spans ): array {
		// A block attribute or a picture cannot nest inside markup: only the rest are asked.
		$inline = array_filter( $spans, static fn( array $s ): bool => '' === $s['prop'] && null === $s['media'] );
		// In page order, the longer first where two begin together: what covers a span came before it, and
		// the one that reaches furthest answers for all (one pass: a table brings thousands).
		uasort( $inline, static fn( array $a, array $b ): int => array( $a['chunk'], $a['offset'], $b['length'] ) <=> array( $b['chunk'], $b['offset'], $a['length'] ) );
		$far = null;
		foreach ( $inline as $i => $span ) {
			$end = $span['offset'] + $span['length'];
			if ( null === $far || $far['chunk'] !== $span['chunk'] || $far['offset'] + $far['length'] < $end ) {
				$far = $span;
			} elseif ( $far['length'] > $span['length'] ) {
				unset( $spans[ $i ] );
			}
		}
		return array_values( $spans );
	}


	/**
	 * Every span of text inside a `<$tag_re>` in this chunk (a table has many cells). The close is matched by
	 * backreference and is the FIRST after the open, so `<p>One</p><p>Two</p>` stays two units.
	 *
	 * @return array<int,array{0:int,1:int,2:string}> [offset, length, quote]
	 */
	private static function innerSpans( string $chunk, string $tag_re ): array {
		if ( ! preg_match_all( '#<(' . $tag_re . ')(?:\s[^>]*)?>#i', $chunk, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			return array();
		}
		$out = array();
		foreach ( $matches as $m ) {
			$start = (int) $m[0][1] + strlen( (string) $m[0][0] );
			$close = stripos( $chunk, '</' . (string) $m[1][0] . '>', $start );
			$end   = ( false === $close ) ? strlen( $chunk ) : $close;
			if ( $end > $start ) {
				$out[] = array( $start, $end - $start, '' );
			}
		}
		return $out;
	}

	/**
	 * Every span of one attribute's VALUE on a `<$tag_re>` in this chunk, with the quote character delimiting
	 * each. Only quoted values are located.
	 *
	 * @return array<int,array{0:int,1:int,2:string}> [offset, length, quote]
	 */
	private static function attrSpans( string $chunk, string $tag_re, string $attr ): array {
		if ( ! preg_match_all( '#<(?:' . $tag_re . ')(?:\s[^>]*)?/?>#i', $chunk, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			return array();
		}
		$out = array();
		foreach ( $matches as $m ) {
			$tag_start = (int) $m[0][1];
			$tag_text  = (string) $m[0][0];
			if ( ! preg_match( '#\s' . preg_quote( $attr, '#' ) . '\s*=\s*(["\'])(.*?)\1#is', $tag_text, $a, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			$value = (string) $a[2][0];
			if ( '' !== $value ) {
				$out[] = array( $tag_start + (int) $a[2][1], strlen( $value ), (string) $a[1][0] );
			}
		}
		return $out;
	}

	/**
	 * ⚠️ SECURITY BOUNDARY. Can this translated value go inside an attribute delimited by $quote without escaping?
	 * kses lets `x" onload="alert(1)` through, a stored XSS from any translator, import or AI.
	 */
	private static function fitsInsideAttribute( string $value, string $quote ): bool {
		return strcspn( $value, $quote . '<>' ) === strlen( $value );
	}
}
