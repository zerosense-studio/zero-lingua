<?php
/**
 * The classic body and the excerpt, on the reads that do NOT go through do_blocks: Bricks'
 * `product-content` (the `post_content` field filter), and the raw excerpt read by Woo's short
 * description and `get_the_excerpt` (before the generated fallback). The excerpt is ONE unit, as
 * DynamicFields hashes it. Inert wherever nothing translates; every answer goes through
 * Resolver::translateText(), null keeps the source.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Bricks\Documents;
use ZeroLingua\Lang\Context;
use ZeroLingua\Render\SourceOnFailure;
use ZeroLingua\Translate\ClassicContent;
use ZeroLingua\Translate\Elision;
use ZeroLingua\Translate\Resolver;

final class ClassicContentFilters {

	/** The last `excerpt_more` answer: what Bricks appends to a trimmed excerpt. */
	private string $more = '&hellip;';

	public function __construct(
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	public function register( bool $bricks = false ): void {
		// sanitize_post_field( 'post_content', …, 'display' ): what get_post_field()
		// fires. Priority 9 so a later filter sees the translated body, as with
		// do_blocks on the_content.
		add_filter( 'post_content', array( $this, 'body' ), 9, 3 );
		add_filter( 'the_content', array( $this, 'elideDeferred' ), 12, 1 );
		add_filter( 'widget_text_content', array( $this, 'elideDeferred' ), 12, 1 );
		// Before wp_trim_excerpt (10) turns an empty excerpt into a trim of the body.
		add_filter( 'get_the_excerpt', array( $this, 'excerpt' ), 5, 2 );
		add_filter( 'woocommerce_short_description', array( $this, 'excerpt' ), 5, 1 );
		// WooCommerce's JSON-LD reads the product object directly — no excerpt
		// filter, no the_content — and its `description` is what a search engine
		// files the translated page under.
		add_filter( 'woocommerce_structured_data_product', array( $this, 'structuredData' ), 10, 2 );
		if ( $bricks ) {
			add_filter( 'excerpt_more', array( $this, 'noteMore' ), PHP_INT_MAX );
			add_filter( 'wp_trim_excerpt', array( $this, 'bricksExcerpt' ), 5, 2 );
		}
	}

	/**
	 * @param mixed $more
	 * @return mixed
	 */
	public function noteMore( $more ) {
		$this->more = is_string( $more ) ? $more : $this->more;
		return $more;
	}

	/**
	 * BRICKS' EXCERPT (`{post_excerpt}`, `{woo_product_excerpt}`, the Excerpt element) reads
	 * `post_excerpt` itself and hands it here already trimmed — wpautop'd with `:format` —
	 * so a stored excerpt of several lines reaches the page cut by `<br>`, in pieces no row
	 * matches. The stored text comes as `$raw`: it is translated WHOLE, and the same trim
	 * Bricks made of it is made of the translation. A trim it cannot reproduce stays.
	 *
	 * @param mixed $text
	 * @param mixed $raw
	 * @return mixed
	 */
	public function bricksExcerpt( $text, $raw = '' ) {
		// Bricks' own trim, asked only where it exists (WP-CLI `--skip-themes` keeps the lane's answer).
		$trim = array( '\Bricks\Helpers', 'trim_words' );
		if ( ! is_string( $text ) || ! is_string( $raw ) || '' === trim( $raw ) || $text === $raw || ! is_callable( $trim ) || Documents::off( 'bricks-excerpt' ) || ! $this->context->translating() ) {
			return $text;
		}
		$id         = function_exists( 'get_the_ID' ) ? (int) get_the_ID() : 0;
		$translated = $this->resolver->translateText( $raw, $this->context->code(), false, false, $id > 0 ? 'post:' . $id . ':excerpt' : null );
		if ( null === $translated ) {
			return $text;
		}
		$words = count( preg_split( '/[\n\r\t ]+/', wp_strip_all_tags( $text ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() );
		try {
			foreach ( array( false, true ) as $keep ) {
				foreach ( array( PHP_INT_MAX - 1, $words, $words - 1 ) as $length ) {
					if ( $length > 0 && $trim( $raw, $length, $this->more, $keep ) === $text ) {
						return $trim( $translated, $length, $this->more, $keep );
					}
				}
			}
		} catch ( \Throwable $e ) {
			SourceOnFailure::log( 'Bricks excerpt', $e );
		}
		return $text;
	}

	/**
	 * @param mixed $value
	 * @param mixed $post_id
	 * @param mixed $field_context
	 * @return mixed
	 */
	public function body( $value, $post_id = 0, $field_context = 'display' ) {
		if ( 'display' !== $field_context || ! is_string( $value ) || '' === $value || ! $this->context->translating() ) {
			return $value;
		}
		$pid  = is_numeric( $post_id ) ? (int) $post_id : 0;
		$slot = $pid > 0 ? 'post:' . $pid : null;
		$occ  = array();
		$for  = $pid > 0 ? static function ( string $h ) use ( $pid, &$occ ): string {
			$occ[ $h ] = ( $occ[ $h ] ?? 0 ) + 1;
			return 'post:' . $pid . ':' . $occ[ $h ];
		} : null;
		$out  = $this->resolver->translateClassic( array( 'innerContent' => array( $value ) ), $this->context->code(), $slot, $for );
		$ic   = is_array( $out['innerContent'] ?? null ) ? $out['innerContent'] : array();
		return is_string( $ic[0] ?? null ) ? $ic[0] : $value;
	}

	/**
	 * The Product schema's `description`, derived the way WooCommerce derives it
	 * (WC_Structured_Data::generate_product_data: the short description, else the
	 * description; shortcodes run, tags stripped) — but from the TRANSLATED raw
	 * text, so the derivation lands on the same bytes the page prints.
	 *
	 * @param mixed $markup
	 * @param mixed $product
	 * @return mixed
	 */
	public function structuredData( $markup, $product = null ) {
		if ( ! is_array( $markup ) || ! is_object( $product ) || ! method_exists( $product, 'get_short_description' ) || ! method_exists( $product, 'get_description' ) || ! $this->context->translating() ) {
			return $markup;
		}
		// Called by name rather than typed: WC_Product is not a class this plugin
		// declares or stubs, and the guard above is what says it is one.
		$short = (string) call_user_func( array( $product, 'get_short_description' ) );
		$raw   = '' !== $short ? $short : (string) call_user_func( array( $product, 'get_description' ) );
		if ( '' === trim( $raw ) ) {
			return $markup;
		}
		$lang       = $this->context->code();
		$slot       = method_exists( $product, 'get_id' ) && (int) $product->get_id() > 0 ? 'post:' . (int) $product->get_id() : null;
		$translated = '' !== $short
			? ( $this->resolver->translateText( $raw, $lang, false, false, $slot ) ?? $raw )
			: ClassicContent::swap( $raw, fn( string $v ): ?string => $this->resolver->translateText( $v, $lang, false, false, $slot ) );
		$rendered = do_shortcode( $translated );
		if ( '' !== $short && $rendered !== $translated ) {
			$rendered = Elision::afterExpressions( $translated, $rendered, $lang );
		}
		$markup['description'] = wp_strip_all_tags( $rendered );
		return $markup;
	}

	/**
	 * Apply deferred elisions after `do_shortcode` (priority 12). Zero overhead when none were recorded.
	 * @param mixed $content
	 * @return mixed
	 */
	public function elideDeferred( $content ) {
		$deferred = $this->resolver->deferredElisions();
		if ( array() === $deferred || ! is_string( $content ) || '' === $content ) {
			return $content;
		}
		$fallback = $this->context->code();
		return ClassicContent::swap(
			$content,
			static function ( string $span ) use ( $deferred, $fallback ): ?string {
				$cur = $span;
				foreach ( $deferred as $template => $lang ) {
					$cur = Elision::afterExpressions( $template, $cur, '' !== $lang ? $lang : $fallback );
				}
				if ( $cur === $span && 1 === preg_match( '/\A(<a\b[^>]*>)(.*)(<\/a>)\z/isu', $span, $m ) ) {
					$inner = $m[2];
					foreach ( $deferred as $template => $lang ) {
						$inner = Elision::afterExpressions( $template, $inner, '' !== $lang ? $lang : $fallback );
					}
					if ( $inner !== $m[2] ) {
						return $m[1] . $inner . $m[3];
					}
				}
				return $cur !== $span ? $cur : null;
			}
		);
	}

	/**
	 * THE MANUAL EXCERPT ONLY — the raw `post_excerpt` field, verbatim.
	 *
	 * @param mixed $value
	 * @param mixed $post
	 * @return mixed
	 */
	public function excerpt( $value, $post = null ) {
		if ( ! $this->context->translating() || ! is_string( $value ) || '' === trim( $value ) ) {
			return $value;
		}
		$post = $post instanceof \WP_Post ? $post : get_post();
		if ( ! $post instanceof \WP_Post || $value !== (string) $post->post_excerpt ) {
			return $value;
		}
		return $this->resolver->translateText( $value, $this->context->code(), false, false, $post->ID > 0 ? 'post:' . $post->ID . ':excerpt' : null ) ?? $value;
	}
}
