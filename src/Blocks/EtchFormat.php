<?php
/**
 * The Etch block format: where translatable text lives in an `etch/*` block, and how to put it back.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Blocks;

use ZeroLingua\Translate\Resolver;

final class EtchFormat implements BlockFormat {

	/**
	 * Resolved LAZILY and injectable, the same shape Extractor uses for its
	 * BlockFormats: this class is unit-tested with plain arrays and no WordPress,
	 * and a `new MediaLibrary()` in a property initialiser would drag the whole of
	 * WordPress into every one of those tests.
	 */
	private ?MediaLibrary $media;

	/** The paragraph composer — pure, no WordPress; see Blocks\EtchParagraph. */
	private EtchParagraph $paragraph;

	/** A component's prop trees and their values, with their per-request memos (L26303). */
	private readonly EtchPropValues $props;

	public function __construct( ?MediaLibrary $media = null, ?EtchParagraph $paragraph = null ) {
		$this->media     = $media;
		$this->paragraph = $paragraph ?? new EtchParagraph();
		$this->props     = new EtchPropValues();
	}

	private function media(): MediaLibrary {
		if ( null === $this->media ) {
			$this->media = new MediaLibrary();
		}
		return $this->media;
	}

	/**
	 * Which image this block shows, as one string: `mediaId` or a bare `src` are one translatable, one row.
	 *
	 * @param array<string,mixed> $attrs the block's `attributes` object
	 */
	private function imageSource( array $attrs ): string {
		$id = is_numeric( $attrs['mediaId'] ?? null ) ? (int) $attrs['mediaId'] : 0;
		if ( $id > 0 ) {
			return $this->media()->urlFor( $id );
		}
		$src = $attrs['src'] ?? '';
		return is_string( $src ) ? trim( $src ) : '';
	}

	/**
	 * Which drawing this block shows: a pointer, never the drawing.
	 *
	 * @param array<string,mixed> $attrs the block's `attributes` object
	 */
	private function svgSource( array $attrs ): string {
		$src = $attrs['src'] ?? '';
		if ( ! is_string( $src ) ) {
			return '';
		}
		$src = trim( $src );
		if ( '' === $src || 0 === stripos( $src, 'data:' ) ) {
			return '';
		}
		return ctype_digit( $src ) ? $this->media()->urlFor( (int) $src ) : $src;
	}

	/**
	 * The `attrs` object of a block, as an array.
	 *
	 * @param array<string,mixed> $block
	 * @return array<string,mixed>
	 */
	private static function blockAttrs( array $block ): array {
		$attrs = $block['attrs'] ?? null;
		return is_array( $attrs ) ? $attrs : array();
	}

	/**
	 * The `attributes` object of a block, as an array, whatever it actually is.
	 *
	 * @param array<string,mixed> $block
	 * @return array<string,mixed>
	 */
	private static function attrsOf( array $block ): array {
		$attrs = self::blockAttrs( $block )['attributes'] ?? null;
		return is_array( $attrs ) ? $attrs : array();
	}

	/**
	 * Write a block's `attrs.attributes` array back onto `$block`.
	 *
	 * @param array<string,mixed> $block
	 * @param array<string,mixed> $el_attrs
	 * @return array<string,mixed>
	 */
	private static function withElAttrs( array $block, array $el_attrs ): array {
		$b_attrs               = self::blockAttrs( $block );
		$b_attrs['attributes'] = $el_attrs;
		$block['attrs']        = $b_attrs;
		return $block;
	}

	/**
	 * Every `etch/*` block this format claims — the routing table.
	 *
	 * @var string[]
	 */
	public const BLOCK_NAMES = array( 'etch/text', 'etch/raw-html', 'etch/element', 'etch/component', 'etch/loop', 'etch/dynamic-image', 'etch/svg', 'etch/dynamic-element', 'etch/woo-cart', 'etch/woo-product', 'etch/woo-checkout' );

	/**
	 * The subset whose fields carry translatable content.
	 *
	 * @var string[]
	 */
	public const FIELD_BLOCKS = array( 'etch/text', 'etch/raw-html', 'etch/element', 'etch/component', 'etch/dynamic-image', 'etch/svg', 'etch/dynamic-element', 'etch/woo-cart', 'etch/woo-product', 'etch/woo-checkout' );

	/**
	 * URL attributes of an `etch/element` with a per-language value: a button's link, a media resource.
	 *
	 * @var string[]
	 */
	public const URL_ATTRS = array( 'href', 'src' );

	/** Tags whose `src` may change by language: media only, never a script, frame, embed or object. */
	public const SRC_TAGS = array( 'img', 'source', 'video', 'audio', 'track' );

	/** True when `src` on this tag is a per-language value, false for one that loads code or a page. */
	public static function isSrcTag( string $tag ): bool {
		return in_array( strtolower( $tag ), self::SRC_TAGS, true );
	}

	/** Tags whose `href` attribute is never a navigable link (SVG symbols, stylesheets, document base). */
	public const NON_LINK_HREF_TAGS = array( 'use', 'link', 'base' );

	/** True unless the tag's `href` is a non-link asset reference (`<use>`, `<link>`, `<base>`). */
	public static function isLinkTag( string $tag ): bool {
		return ! in_array( strtolower( $tag ), self::NON_LINK_HREF_TAGS, true );
	}

	/**
	 * Text attributes of an `etch/element`: prose a visitor perceives (alt, aria-label, title, placeholder).
	 *
	 * @var string[]
	 */
	public const TEXT_ATTRS = array( 'alt', 'aria-label', 'title', 'placeholder' );

	/**
	 * The mark an `etch/component` gets under `translate="no"` (NoTranslate::markInside()), instead of
	 * Resolver::SERVED_BY_PARENT, for one render.
	 */
	public const INSTANCE_AS_WRITTEN = 'zlInstanceAsWritten';

	/** @return string[] */
	public function blockNames(): array {
		return self::BLOCK_NAMES;
	}

	/**
	 * Raw translatable values declared directly on a block. Keep FIELD_BLOCKS authoritative: a block not listed
	 * there carries no translatable fields (the chain below would no-op anyway).
	 *
	 * @param array<string,mixed> $block
	 * @return array<int,array{value:string,url:bool}>
	 */
	public function fields( array $block ): array {
		$name   = is_scalar( $block['blockName'] ?? null ) ? (string) $block['blockName'] : '';
		$values = array();

		if ( ! in_array( $name, self::FIELD_BLOCKS, true ) ) {
			return $values;
		}

		if ( 'etch/text' === $name || 'etch/raw-html' === $name ) {
			$b_attrs = self::blockAttrs( $block );
			$content = $b_attrs['content'] ?? '';
			// Unsafe raw-html is served RAW by Etch (embeds/scripts intact) — do
			// not offer it for translation: the render path would kses-strip
			// exactly that markup on translated languages only. Safe-mode
			// raw-html is kses'd by Etch on every language, so its prose is
			// translated normally (symmetric). See rawHtmlServesRaw().
			if ( is_string( $content )
				&& ( 'etch/raw-html' !== $name || ! self::rawHtmlServesRaw( $b_attrs ) ) ) {
				$values[] = array(
					'value' => $content,
					'url'   => false,
				);
			}
		} elseif ( in_array( $name, array( 'etch/element', 'etch/dynamic-element', 'etch/woo-cart', 'etch/woo-product', 'etch/woo-checkout' ), true ) ) {
			// A composing paragraph: one value that IS the subtree (`subtree` => true, so
			// the walker skips the runs). Which elements compose, and the bytes, are
			// Blocks\EtchParagraph's; the rest declare run by run.
			$composed = $this->paragraph->compose( $block );
			if ( null !== $composed ) {
				$values[] = array(
					'value'   => $composed['html'],
					'url'     => false,
					'subtree' => true,
				);
				// The walker will not descend into a composed paragraph, so the inline
				// wrappers' OWN attributes — a link's href (its per-language row), a
				// title — are declared here, by the element that owns the subtree.
				// The runs are inside the sentence; the attributes never were.
				$inner_blocks = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
				foreach ( $inner_blocks as $child ) {
					if ( is_array( $child ) && 'etch/element' === ( $child['blockName'] ?? '' ) ) {
						$values = array_merge( $values, $this->attributeFields( $child ) );
					}
				}
			}
			$values = array_merge( $values, $this->attributeFields( $block ) );
		} elseif ( 'etch/dynamic-image' === $name ) {
			// One row for the picture, carried as the attachment URL (see MediaLibrary).
			// `url` true, as for an href: past the machine-value filter, discounted from
			// completeness, scheme allowlist on the way out.
			$attrs = self::attrsOf( $block );
			$image = $this->imageSource( $attrs );
			if ( '' !== $image ) {
				$values[] = array(
					'value' => $image,
					'url'   => true,
				);
			}
			// …and the block's OWN alt, when it has one. A library image usually has
			// none — Etch fills it from the attachment — and that is a different
			// surface, not a missing feature: see the note on the downgrade in swap().
			foreach ( self::TEXT_ATTRS as $attr ) {
				$value = $attrs[ $attr ] ?? '';
				if ( is_string( $value ) && '' !== trim( $value ) ) {
					$values[] = array( 'value' => $value, 'url' => false );
				}
			}
			foreach ( $attrs as $attr => $value ) {
				if ( \ZeroLingua\Translate\Extractor::isZlTextAttr( (string) $attr ) && is_string( $value ) && '' !== trim( $value ) ) {
					$values[] = array( 'value' => $value, 'url' => false );
				}
			}
		} elseif ( 'etch/svg' === $name ) {
			// ONE field, and no TEXT_ATTRS: `alt` is not an attribute an <svg> has, and
			// the accessible text that matters here lives inside the FILE — which is
			// precisely why swapping the pointer is enough.
			$svg = $this->svgSource( self::attrsOf( $block ) );
			if ( '' !== $svg ) {
				$values[] = array(
					'value' => $svg,
					'url'   => true,
				);
			}
		} elseif ( 'etch/component' === $name ) {
			$b_attrs = self::blockAttrs( $block );
			$ref     = is_numeric( $b_attrs['ref'] ?? null ) ? (int) $b_attrs['ref'] : 0;
			$attrs   = $b_attrs['attributes'] ?? array();
			if ( $ref && is_array( $attrs ) ) {
				$raw = array();
				$this->props->collectInstanceValues( $attrs, $this->props->translatableTree( $ref ), $raw );
				$urls   = EtchUrlProps::values( $ref, $attrs, $this->props->translatableTree( $ref ), $this->props->defaultsTree( $ref ) ); // a link prop is a URL (L24997)
				$values = array_merge( $values, array_map( static fn( string $v ): array => array( 'value' => $v, 'url' => isset( $urls[ $v ] ) ), array_unique( array_merge( $raw, array_map( 'strval', array_keys( $urls ) ) ) ) ) );
			}
		}

		return $values;
	}

	/**
	 * An element's own translatable attributes, URL_ATTRS and TEXT_ATTRS. Absent ones are skipped, not declared
	 * empty: fields() is the block's declaration of what it carries.
	 *
	 * @param array<string,mixed> $block
	 * @return array<int,array{value:string,url:bool}>
	 */
	private function attributeFields( array $block ): array {
		$values      = array();
		$is_img      = self::isImgElement( $block );
		$is_link     = self::isLinkElement( $block );
		$is_src      = self::isSrcElement( $block );
		$block_attrs = self::attrsOf( $block );
		foreach ( self::URL_ATTRS as $attr ) {
			$value = $block_attrs[ $attr ] ?? '';
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				continue;
			}
			if ( ( 'href' === $attr && ! $is_link ) || ( 'src' === $attr && ! $is_src ) ) {
				continue;
			}
			if ( 'src' === $attr ) {
				if ( $is_img ) {
					$id = $this->media()->idFor( $value );
					if ( $id > 0 ) {
						$canonical = $this->media()->urlFor( $id );
						$value     = '' !== $canonical ? $canonical : $value;
					}
				} elseif ( self::isLocalPathOrFragment( $value ) ) {
					continue;
				}
			}
			$values[] = array(
				'value' => $value,
				'url'   => true,
			);
		}
		foreach ( self::TEXT_ATTRS as $attr ) {
			$value = $block_attrs[ $attr ] ?? '';
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$values[] = array( 'value' => $value, 'url' => false );
			}
		}
		foreach ( $block_attrs as $attr => $value ) {
			if ( \ZeroLingua\Translate\Extractor::isZlTextAttr( (string) $attr ) && is_string( $value ) && '' !== trim( $value ) ) {
				$values[] = array( 'value' => $value, 'url' => false );
			}
		}
		return $values;
	}

	/** Whether an element attribute carries visitor-visible text (core TEXT_ATTRS or declarative data-zl-text-*). */
	public static function isTextAttr( string $name ): bool {
		return in_array( $name, self::TEXT_ATTRS, true ) || \ZeroLingua\Translate\Extractor::isZlTextAttr( $name );
	}

	/** @param array<string,mixed> $block */
	private static function isImgElement( array $block ): bool {
		$tag = self::blockAttrs( $block )['tag'] ?? '';
		return 'img' === strtolower( is_scalar( $tag ) ? (string) $tag : '' );
	}

	/**
	 * True unless the tag's `href` is a non-link asset reference (`<use>`, `<link>`, `<base>`).
	 *
	 * @param array<string,mixed> $block
	 */
	private static function isLinkElement( array $block ): bool {
		$tag = self::blockAttrs( $block )['tag'] ?? '';
		return self::isLinkTag( is_scalar( $tag ) ? (string) $tag : '' );
	}

	/** @param array<string,mixed> $block */
	private static function isSrcElement( array $block ): bool {
		$tag = self::blockAttrs( $block )['tag'] ?? '';
		return self::isSrcTag( is_scalar( $tag ) ? (string) $tag : '' );
	}

	/** True for a site-relative path (`/…`, not `//…`) or fragment (`#…`) — never a non-img `src`. */
	private static function isLocalPathOrFragment( string $value ): bool {
		$t = trim( $value );
		return '' !== $t && ( '#' === $t[0] || ( '/' === $t[0] && ! str_starts_with( $t, '//' ) ) );
	}

	/**
	 * A composed paragraph is served at the parent and written into the children: on a hit the translation is
	 * split() and the children rebuilt in its order, so prose may move across a link.
	 *
	 * @param array<string,mixed>                               $block
	 * @param callable(string,bool=,bool=,array<int,int>|null=,array<int,string>|null=):(string|null)        $translate
	 * @param (callable(string[]):void)|null                    $prime
	 * @return array<string,mixed>
	 */
	private function swapParagraph( array $block, callable $translate, ?callable $prime = null ): array {
		$composed = $this->paragraph->compose( $block );
		if ( null === $composed ) {
			return $block;
		}
		// $openers: which source wrapper each served tag was dressed in, from the row's own
		// `mark_order` (PLAN-DEUDA D60) — so the split follows the order the row was WRITTEN with and
		// never re-guesses it from bytes wp_kses has since rewritten.
		$openers = null;
		$links   = null;
		$swapped = $translate( $composed['html'], false, false, $openers, $links );
		if ( null === $swapped ) {
			if ( null !== $prime ) {
				$prime( self::runContents( $block ) );
			}
			return $block;
		}
		/** @var array<int,int>|null $openers written by reference inside $translate, which the analyser cannot see */
		/** @var array<int,string>|null $links */
		if ( null === $openers && is_array( $links ) ) {
			// Not a translation: the row missed and the engine served the source with this
			// language's link destinations (Resolver::withLinkVersions). Runs keep their own
			// pass; only the wrappers learn where they go.
			return self::withWrapperHrefs( $block, $links );
		}
		$pieces = $this->paragraph->split( $block, $swapped, $openers );
		if ( null === $pieces ) {
			foreach ( $composed['runs'] as $run ) {
				$translate( (string) $run['text'], false, true );
			}
			return $block;
		}

		// The source children, sorted into what the pieces will be built from.
		$wrappers     = array();
		$plain        = array();
		$blank        = null;
		$inner_blocks = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
		foreach ( $inner_blocks as $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}
			if ( 'etch/element' === ( $child['blockName'] ?? '' ) ) {
				$wrappers[] = $child;
				continue;
			}
			$c_content = self::blockAttrs( $child )['content'] ?? '';
			if ( '' === trim( is_scalar( $c_content ) ? (string) $c_content : '' ) ) {
				$blank = $blank ?? $child;
				continue;
			}
			$plain[] = $child;
		}
		$first = $plain[0] ?? null;
		$last  = null; // the last plain run consumed: rule (b)'s first choice of template
		// A paragraph link's destination in this language (TranslationMemory::LINK_PREFIX),
		// by source wrapper number: the rebuild prints the source wrapper, so it is carried
		// onto that wrapper's `href`; other links keep their own row and pass.
		/** @var array<int,string>|null $links written by reference inside $translate, which the analyser cannot see */
		$hrefs = is_array( $links ) ? $links : array();

		$written = static function ( array $run, string $text ): array {
			$run_attrs                               = self::blockAttrs( $run );
			$run_attrs['content']                    = $text;
			$run_attrs[ Resolver::SERVED_BY_PARENT ] = true;
			$run['attrs']                            = $run_attrs;
			return $run;
		};
		// Rule (b): ONE template for the prose and the whitespace branch alike. The
		// last run CONSUMED travels as an argument rather than by reference: a
		// closure reading `&$last` is analysed at its declaration, where the
		// variable is still null, and the `??` chain would read as dead there — the
		// mutation only happens later, in the loop below.
		$template = static function ( ?array $last ) use ( $blank, $first ): array {
			return $last ?? $blank ?? $first ?? array(
				'blockName' => 'etch/text',
				'attrs'     => array( 'content' => '' ),
			);
		};
		$children = array();
		foreach ( $pieces as $piece ) {
			if ( null !== $piece['index'] ) {
				$wrapper = $wrappers[ $piece['index'] - 1 ] ?? null;
				if ( null === $wrapper ) {
					return $block; // split() maps onto the source's own wrappers; unreachable, kept as the belt
				}
				$w_inner = is_array( $wrapper['innerBlocks'] ?? null ) ? $wrapper['innerBlocks'] : array();
				$w_first = reset( $w_inner );
				if ( ! is_array( $w_first ) ) {
					return $block;
				}
				$wrapper['innerBlocks'] = array( $written( $w_first, $piece['text'] ) );
				$w_el_attrs             = self::attrsOf( $wrapper );
				if ( isset( $hrefs[ $piece['index'] ] ) && is_string( $w_el_attrs['href'] ?? null ) ) {
					$w_el_attrs['href'] = (string) $hrefs[ $piece['index'] ];
					$wrapper            = self::withElAttrs( $wrapper, $w_el_attrs );
				}
				$children[] = $wrapper;
				continue;
			}
			if ( '' === trim( $piece['text'] ) ) {
				$children[] = $written( $template( $last ), $piece['text'] );
				continue;
			}
			$run = array_shift( $plain );
			if ( null !== $run ) {
				$last = $run;
			}
			$children[] = $written( $run ?? $template( $last ), $piece['text'] );
		}
		$block['innerBlocks'] = $children;
		if ( isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
			// WP_Block reads inner_content for core blocks only (Etch's containers skip
			// it); kept in step so the parsed block stays self-consistent for anything
			// else reading it downstream, the way GutenbergFormat rebuilds innerHTML.
			$block['innerContent'] = array_fill( 0, count( $children ), null );
		}
		return $block;
	}

	/**
	 * A composed paragraph whose link wrappers point where the engine served them — by wrapper number, which is
	 * the source opening tag number (a composed paragraph has no nesting and no void tag, EtchParagraph rule 2).
	 *
	 * @param array<string,mixed> $block
	 * @param array<int,string>   $hrefs wrapper (1-based) => href
	 * @return array<string,mixed>
	 */
	private static function withWrapperHrefs( array $block, array $hrefs ): array {
		$n     = 0;
		$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
		foreach ( $inner as $i => $child ) {
			if ( ! is_array( $child ) || 'etch/element' !== ( $child['blockName'] ?? '' ) ) {
				continue;
			}
			++$n;
			$el_attrs = self::attrsOf( $child );
			if ( isset( $hrefs[ $n ] ) && is_string( $el_attrs['href'] ?? null ) ) {
				$el_attrs['href']     = (string) $hrefs[ $n ];
				$inner[ $i ]          = self::withElAttrs( $child, $el_attrs );
				$block['innerBlocks'] = $inner;
			}
		}
		return $block;
	}

	/**
	 * The text of each run of a composed paragraph as its own block holds it — a direct
	 * `etch/text` child's `content`, or the one `etch/text` inside an inline wrapper —
	 * which is the value that child's own pass hands to $translate (swap(), `etch/text`).
	 * compose() has already refused every other shape.
	 *
	 * @param array<string,mixed> $block
	 * @return string[]
	 */
	private static function runContents( array $block ): array {
		$out   = array();
		$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
		foreach ( $inner as $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}
			$c_inner = is_array( $child['innerBlocks'] ?? null ) ? $child['innerBlocks'] : array();
			$text    = 'etch/element' === ( $child['blockName'] ?? '' ) ? ( is_array( $c_inner[0] ?? null ) ? $c_inner[0] : array() ) : $child;
			$value   = self::blockAttrs( $text )['content'] ?? null;
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$out[] = $value;
			}
		}
		return $out;
	}

	/**
	 * The text attributes, swapped, for the two blocks that carry them. Empty is skipped: fields() never declared
	 * it, and an empty `alt` means «decorative», which a filled one would break for screen readers.
	 *
	 * @param array<string,mixed> $block
	 * @return array<string,mixed>
	 */
	private static function swapTextAttrs( array $block, callable $translate ): array {
		$attrs   = self::attrsOf( $block );
		$names   = self::TEXT_ATTRS;
		$changed = false;
		foreach ( array_keys( $attrs ) as $attr ) {
			if ( \ZeroLingua\Translate\Extractor::isZlTextAttr( (string) $attr ) ) {
				$names[] = (string) $attr;
			}
		}
		foreach ( $names as $attr ) {
			$value = $attrs[ $attr ] ?? null;
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				continue;
			}
			// url=false: prose, so it takes the same sanitizer every other translated
			// string takes. The scheme allowlist that rides the URL path would be
			// meaningless here and its absence is not an omission.
			$swapped = $translate( $value, false );
			if ( null !== $swapped ) {
				$attrs[ $attr ] = $swapped;
				$changed        = true;
			}
		}
		return $changed ? self::withElAttrs( $block, $attrs ) : $block;
	}

	/**
	 * @param array<string,mixed>            $block
	 * @param callable(string,bool=,bool=,array<int,int>|null=,array<int,string>|null=):(string|null) $translate
	 * @param (callable(string[]):void)|null $prime Ask the memory for several texts in one read,
	 *                                              ahead of the lookups that will follow for them
	 *                                              (Resolver::primeTexts()); optional, and past the
	 *                                              interface's two, so a caller without one is
	 *                                              served the same, one lookup at a time.
	 * @return array<string,mixed>
	 */
	public function swap( array $block, callable $translate, ?callable $prime = null ): array {
		$name = is_scalar( $block['blockName'] ?? null ) ? (string) $block['blockName'] : '';

		switch ( $name ) {
			case 'etch/text':
			case 'etch/raw-html':
				$b_attrs = self::blockAttrs( $block );
				$value   = $b_attrs['content'] ?? null;
				// Unsafe raw-html is served verbatim by Etch: translating it would strip
				// the embed via our kses on translated languages only. Safe-mode raw-html
				// is kses'd by Etch everywhere, so it translates (see rawHtmlServesRaw).
				if ( ! is_string( $value ) ) {
					break;
				}
				if ( 'etch/raw-html' === $name && self::rawHtmlServesRaw( $b_attrs ) ) {
					// Refused, and reported like the prop type gate does. Partial reach: only
					// a raw-html body the seam sees as one run matches this note.
					$translate( $value, false, true );
					break;
				}
				$swapped = $translate( $value, false );
				if ( null !== $swapped ) {
					$b_attrs['content'] = $swapped;
					$block['attrs']     = $b_attrs;
				}
				break;

			case 'etch/svg':
				$svg = $this->svgSource( self::attrsOf( $block ) );
				if ( '' !== $svg ) {
					$swapped = $translate( $svg, true );
					// Written back as a URL even from an attachment id; a deleted local upload falls back cleanly.
					if ( null !== $swapped && $swapped !== $svg && ! $this->media()->isDeletedLocal( $swapped ) ) {
						$el_attrs        = self::attrsOf( $block );
						$el_attrs['src'] = $swapped;
						$block           = self::withElAttrs( $block, $el_attrs );
					}
				}
				break;

			case 'etch/dynamic-image':
				$attrs  = self::attrsOf( $block );
				$id     = is_numeric( $attrs['mediaId'] ?? null ) ? (int) $attrs['mediaId'] : 0;
				$source = $this->imageSource( $attrs );
				if ( '' !== $source ) {
					$swapped = $translate( $source, true );
					if ( null !== $swapped && $swapped !== $source ) {
						$target = $this->media()->idFor( $swapped );
						if ( $target > 0 ) {
							$attrs['mediaId'] = (string) $target;
							unset( $attrs['src'] );
							$block = self::withElAttrs( $block, $attrs );
						} elseif ( ! $this->media()->isLocalUploadUrl( $swapped ) ) {
							// External/CDN URL: drop mediaId so Etch does not keep the source picture/srcset.
							unset( $attrs['mediaId'] );
							$attrs['src'] = $swapped;
							if ( $id > 0 && ! array_key_exists( 'alt', $attrs ) ) {
								$alt = $this->media()->altFor( $id );
								if ( '' !== $alt ) {
									$attrs['alt'] = $alt;
								}
							}
							$block = self::withElAttrs( $block, $attrs );
						}
					}
				}
				// The block's own alt, translated like any prose — AFTER the image.
				$block = self::swapTextAttrs( $block, $translate );
				break;

			case 'etch/dynamic-element':
			case 'etch/element':
			case 'etch/woo-cart':
			case 'etch/woo-product':
			case 'etch/woo-checkout':
				$is_img   = self::isImgElement( $block );
				$is_link  = self::isLinkElement( $block );
				$is_src   = self::isSrcElement( $block );
				$el_attrs = self::attrsOf( $block );
				foreach ( self::URL_ATTRS as $attr ) {
					$value = $el_attrs[ $attr ] ?? null;
					if ( ! is_string( $value ) || ( 'href' === $attr && ! $is_link ) || ( 'src' === $attr && ! $is_src ) ) {
						continue;
					}
					if ( $is_img && 'src' === $attr ) {
						$orig_id = $this->media()->idFor( $value );
						$lookup  = $orig_id > 0 ? ( $this->media()->urlFor( $orig_id ) ?: $value ) : $value;
						$swapped = $translate( $lookup, true );
						if ( ( null === $swapped || $swapped === $lookup ) && $lookup !== $value ) {
							$swapped = $translate( $value, true );
						}
						if ( null !== $swapped && $swapped !== $lookup && $swapped !== $value ) {
							$block = $this->swapElementImg( $block, $swapped );
						}
						continue;
					}
					if ( 'src' === $attr && self::isLocalPathOrFragment( $value ) ) {
						continue;
					}
					$swapped = $translate( $value, true );
					if ( null !== $swapped ) {
						$cur_attrs          = self::attrsOf( $block );
						$cur_attrs[ $attr ] = $swapped;
						$block              = self::withElAttrs( $block, $cur_attrs );
					}
				}
				$block = self::swapTextAttrs( $block, $translate );
				$block = $this->swapParagraph( $block, $translate, $prime );
				break;

			case 'etch/component':
				$b_attrs = self::blockAttrs( $block );
				$ref     = is_numeric( $b_attrs['ref'] ?? null ) ? (int) $b_attrs['ref'] : 0;
				if ( $ref ) {
					$attrs    = self::attrsOf( $block );
					$tree     = $this->props->translatableTree( $ref );
					$defaults = $this->props->defaultsTree( $ref );
					// Under `translate="no"` (INSTANCE_AS_WRITTEN): the instance's own values stay
					// as written, at every level of a group; the defaults it left out are filled
					// in translated all the same.
					$as_written = ! empty( $b_attrs[ self::INSTANCE_AS_WRITTEN ] );
					$translate  = EtchUrlProps::wrap( $translate, EtchUrlProps::values( $ref, $attrs, $tree, $defaults ) );
					// THE TOP LEVEL'S REFUSALS. The loop below walks the TREE, so a prop
					// the gate kept out of it is never visited at all — which is exactly
					// why it has to be named before the loop rather than inside it.
					EtchPropValues::noteRefused( $attrs, $tree, $defaults, $translate );
					foreach ( $tree as $key => $node ) {
						$swapped = null;
						$default = $defaults[ $key ] ?? null;
						if ( isset( $attrs[ $key ] ) ) {
							// Instance override present. Only Etch's string shape (a
							// plain leaf or a "{{...}}" group) is one we understand;
							// any other shape (a decoded array/object from an import
							// or a different Etch version) is left UNTOUCHED, never
							// clobbered with defaults.
							if ( is_string( $attrs[ $key ] ) ) {
								$swapped = $this->props->translatePropValue( $attrs[ $key ], $node, $default, $translate, $as_written );
							} elseif ( is_array( $attrs[ $key ] ) && is_array( $node ) ) {
								// Object form. Answered as an ARRAY: the shape a value arrived
								// in is the author's, and rewriting it into Etch's string form
								// would edit their markup for our convenience.
								$changed = false;
								$arr     = $this->props->translatePropArray( $attrs[ $key ], $node, $default, $translate, $changed, $as_written );
								$swapped = $changed ? $arr : null;
							}
						} elseif ( true === $node ) {
							// Not overridden → translate the component's default value.
							$swapped = is_string( $default ) ? $this->props->translatePropValue( $default, true, null, $translate, false ) : null;
						} elseif ( is_array( $node ) && array_key_exists( EtchPropValues::LIST_NODE, $node ) ) {
							$swapped = $this->props->translateDefaultList( $node, $default, $translate );
						} elseif ( is_array( $node ) && array_key_exists( EtchPropValues::ANY_NODE, $node ) ) {
							if ( is_string( $default ) ) {
								$swapped = $this->props->translatePropValue( $default, $node, null, $translate, false );
							} elseif ( is_array( $default ) ) {
								$changed = false;
								$arr     = $this->props->translatePropArray( $default, $node, null, $translate, $changed, false );
								$swapped = $changed ? $arr : null;
							}
						} elseif ( is_array( $node ) && is_array( $default ) ) {
							// Group prop with no instance value → synthesize the full
							// group from prop defaults so translated leaves reach the
							// renderer (Etch falls back per sub-prop, so untouched
							// siblings resolve identically either way).
							$changed    = false;
							$translated = $this->props->translateDefaultGroup( $default, $node, $translate, $changed );
							if ( $changed ) {
								$swapped = self::encodeGroupValue( $translated );
							}
						}
						if ( null !== $swapped ) {
							$attrs[ $key ] = $swapped;
							$block         = self::withElAttrs( $block, $attrs );
						}
					}
				}
				break;
		}

		return $block;
	}

	/**
	 * Swap `src` (and keep `srcset`, `sizes`, `width`, `height` consistent) on an `etch/element` `<img>`.
	 *
	 * @param array<string,mixed> $block
	 * @return array<string,mixed>
	 */
	private function swapElementImg( array $block, string $swapped ): array {
		$target = $this->media()->idFor( $swapped );
		if ( 0 === $target && $this->media()->isLocalUploadUrl( $swapped ) ) {
			return $block;
		}
		$attrs        = self::attrsOf( $block );
		$attrs['src'] = $swapped;
		if ( $target > 0 ) {
			if ( array_key_exists( 'srcset', $attrs ) ) {
				$srcset = function_exists( 'wp_get_attachment_image_srcset' ) ? wp_get_attachment_image_srcset( $target, 'full' ) : false;
				if ( is_string( $srcset ) && '' !== $srcset ) {
					$attrs['srcset'] = $srcset;
				} else {
					unset( $attrs['srcset'] );
				}
			}
			if ( array_key_exists( 'sizes', $attrs ) ) {
				$sizes = function_exists( 'wp_get_attachment_image_sizes' ) ? wp_get_attachment_image_sizes( $target, 'full' ) : false;
				if ( is_string( $sizes ) && '' !== $sizes ) {
					$attrs['sizes'] = $sizes;
				} else {
					unset( $attrs['sizes'] );
				}
			}
			if ( ( array_key_exists( 'width', $attrs ) || array_key_exists( 'height', $attrs ) ) && function_exists( 'wp_get_attachment_metadata' ) ) {
				$meta = wp_get_attachment_metadata( $target );
				if ( is_array( $meta ) && ! empty( $meta['width'] ) && ! empty( $meta['height'] ) ) {
					if ( array_key_exists( 'width', $attrs ) ) {
						$attrs['width'] = (string) (int) $meta['width'];
					}
					if ( array_key_exists( 'height', $attrs ) ) {
						$attrs['height'] = (string) (int) $meta['height'];
					}
				}
			}
		} else {
			unset( $attrs['srcset'], $attrs['sizes'] );
		}
		return self::withElAttrs( $block, $attrs );
	}

	/**
	 * @param array<string,mixed> $block
	 * @return array{posts:array<int,int>,loops:array<int,string>}
	 */
	public function refs( array $block ): array {
		$name    = is_scalar( $block['blockName'] ?? null ) ? (string) $block['blockName'] : '';
		$b_attrs = self::blockAttrs( $block );
		$posts   = array();
		$loops   = array();

		if ( 'etch/component' === $name ) {
			$ref = is_numeric( $b_attrs['ref'] ?? null ) ? (int) $b_attrs['ref'] : 0;
			if ( $ref ) {
				$posts[] = $ref;
			}
		} elseif ( 'etch/loop' === $name && ! empty( $b_attrs['loopId'] ) && is_scalar( $b_attrs['loopId'] ) ) {
			$loops[] = (string) $b_attrs['loopId'];
		}

		return array(
			'posts' => $posts,
			'loops' => $loops,
		);
	}

	/**
	 * Raw default strings a component (wp_block) declares on its properties,
	 * walking group nesting and condition hoisting like the instance side.
	 *
	 * @return string[]
	 */
	public function definitionValues( int $post_id ): array {
		$out = array();
		$this->props->collectDefaultValues( $this->props->translatableTree( $post_id ), $this->props->defaultsTree( $post_id ), $out );
		return $out;
	}

	/**
	 * Does Etch serve this raw-html block verbatim (unsafe mode)? Etch renders it raw only with `unsafe` on (and
	 * the site setting on); we mirror the attribute half, portably.
	 *
	 * @param array<string,mixed> $attrs the block's `attrs`
	 */
	public static function rawHtmlServesRaw( array $attrs ): bool {
		$unsafe = $attrs['unsafe'] ?? '';
		return is_string( $unsafe )
			&& in_array( strtolower( trim( $unsafe ) ), array( 'true', '1', 'yes', 'on' ), true );
	}

	/**
	 * Decode an Etch group-prop value ("{{...json...}}") into an array.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function decodeGroupValue( string $value ): ?array {
		if ( ! str_starts_with( $value, '{{' ) || ! str_ends_with( $value, '}}' ) ) {
			return null;
		}
		$decoded = json_decode( substr( $value, 1, -1 ), true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Re-serialize a decoded group value in Etch's exact format. JSON_UNESCAPED_SLASHES + JSON_UNESCAPED_UNICODE
	 * match Etch's builder output; callers must round-trip-verify before rewriting stored values.
	 *
	 * @param array<int|string,mixed> $data
	 */
	public static function encodeGroupValue( array $data ): string {
		return '{' . json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . '}';
	}
}
