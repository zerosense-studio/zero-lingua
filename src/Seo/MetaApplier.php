<?php
/**
 * Translates SEO output at render. If a known SEO plugin is active we translate its output through the TM;
 * otherwise we emit our own meta description + OG from the per-post fields.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Admin\PostMetabox;
use ZeroLingua\Lang\Context;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Translate\Resolver;

final class MetaApplier {

	/**
	 * Normalized text/HTML already rendered (and translated) inside `slim_seo_post_content`
	 * during this request, so Slim SEO's subsequent `Helper::normalize()` `do_blocks()` passes
	 * (full text and truncated auto-description) do not re-translate it as a classic block.
	 *
	 * @var string[]
	 */
	private array $rendered_slim_seo = array();

	public function __construct(
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	/** Which SEO plugin owns title/description here (null: our own fields are served), by the precedence register() applies. */
	public static function activeSeoPlugin(): ?string {
		return SeoPlugin::active()?->name;
	}

	public function register(): void {
		// One branch decision, taken once, in activeSeoPlugin(): what we hook here
		// and what the metabox tells the user about its own fields are the same
		// fact, and a site where those two disagree is a site where the metabox
		// lies about which control is live.
		$plugin = SeoPlugin::active();
		if ( null === $plugin ) {
			add_filter( 'document_title_parts', array( $this, 'titleParts' ), 11 );
			add_action( 'wp_head', array( $this, 'emitOwn' ), 5 );
			return;
		}
		foreach ( $plugin->outputFilters as $filter ) {
			add_filter( $filter, array( $this, 't' ) );
		}
		if ( 'Slim SEO' === $plugin->name ) {
			add_filter( 'slim_seo_data', array( $this, 'slimSeoData' ), 10, 3 );
			add_filter( 'slim_seo_post_content', array( $this, 'noteRenderedSlimSeo' ), 99, 2 );
			add_filter( 'pre_render_block', array( $this, 'skipRenderedSlimSeoBlock' ), 20, 2 );
		}
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public function t( $value, ?string $slot = null ) {
		if ( $this->context->isDefault() || ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		return $this->resolver->translateText( $value, $this->context->code(), false, false, $slot, true ) ?? $value;
	}

	/**
	 * Translate Slim SEO's dynamic data bag (`site.title`, `site.description`, raw `post.title` /
	 * `post.excerpt`, `term.name` / `term.description`, and `post_type.labels`) on translated pages.
	 *
	 * @param mixed $data
	 * @param int   $post_id
	 * @param int   $term_id
	 * @return mixed
	 */
	public function slimSeoData( $data, int $post_id = 0, int $term_id = 0 ) {
		if ( $this->context->isDefault() || ! is_array( $data ) ) {
			return $data;
		}
		if ( isset( $data['site'] ) && is_array( $data['site'] ) ) {
			foreach ( array( 'title', 'description' ) as $k ) {
				if ( isset( $data['site'][ $k ] ) && is_string( $data['site'][ $k ] ) && '' !== $data['site'][ $k ] ) {
					$tr                  = $this->t( $data['site'][ $k ] );
					$data['site'][ $k ]  = is_string( $tr ) ? $tr : $data['site'][ $k ];
				}
			}
		}
		if ( isset( $data['post_type']['labels'] ) && is_array( $data['post_type']['labels'] ) ) {
			foreach ( array( 'singular', 'plural' ) as $k ) {
				if ( isset( $data['post_type']['labels'][ $k ] ) && is_string( $data['post_type']['labels'][ $k ] ) && '' !== $data['post_type']['labels'][ $k ] ) {
					$tr                                 = $this->t( $data['post_type']['labels'][ $k ] );
					$data['post_type']['labels'][ $k ] = is_string( $tr ) ? $tr : $data['post_type']['labels'][ $k ];
				}
			}
		}
		if ( isset( $data['post'] ) && is_object( $data['post'] ) ) {
			$pid          = $post_id > 0 ? $post_id : (int) get_queried_object_id();
			$inner        = $data['post'];
			$applier      = $this;
			$data['post'] = new class( $inner, $pid, $applier ) {
				public function __construct(
					private readonly object $inner,
					private readonly int $pid,
					private readonly MetaApplier $applier
				) {}
				public function __isset( string $name ): bool {
					return isset( $this->inner->$name );
				}
				/** @return mixed */
				public function __get( string $name ) {
					$val = $this->inner->$name;
					if ( ! is_string( $val ) || '' === $val ) {
						return $val;
					}
					if ( 'title' === $name ) {
						$tr = $this->applier->t( $val, $this->pid > 0 ? 'post:' . $this->pid . ':title' : null );
						return is_string( $tr ) ? $tr : $val;
					}
					if ( 'excerpt' === $name ) {
						$tr = $this->applier->t( $val, $this->pid > 0 ? 'post:' . $this->pid . ':excerpt' : null );
						return is_string( $tr ) ? $tr : $val;
					}
					return 'auto_description' === $name ? $this->applier->slimAuto( $val, $this->inner->excerpt ?? '', $this->pid > 0 ? 'post:' . $this->pid . ':excerpt' : null ) : $val;
				}
			};
		}
		if ( isset( $data['term'] ) && is_object( $data['term'] ) ) {
			unset( $term_id );
			$inner        = $data['term'];
			$applier      = $this;
			$data['term'] = new class( $inner, $applier ) {
				public function __construct(
					private readonly object $inner,
					private readonly MetaApplier $applier
				) {}
				public function __isset( string $name ): bool {
					return isset( $this->inner->$name );
				}
				/** @return mixed */
				public function __get( string $name ) {
					$val = $this->inner->$name;
					if ( is_string( $val ) && '' !== $val && in_array( $name, array( 'name', 'description' ), true ) ) {
						$tr = $this->applier->t( $val );
						return is_string( $tr ) ? $tr : $val;
					}
					return 'auto_description' === $name ? $this->applier->slimAuto( $val, $this->inner->description ?? '' ) : $val;
				}
			};
		}
		return $data;
	}

	/**
	 * Slim SEO's automatic description: $from (the excerpt, the term's description) on one line and cut short, so its
	 * hash is no longer $from's. A translation of the printed words first; else $from's, cut by the same hand.
	 */
	public function slimAuto( string $printed, mixed $from, ?string $slot = null ): string {
		$own = $this->t( $printed, $printed === $from ? $slot : null );
		$cut = array( '\SlimSEO\MetaTags\Helper', 'truncate' );
		if ( ! is_string( $from ) || '' === $from || $own !== $printed || ! is_callable( $cut ) ) {
			return is_string( $own ) ? $own : $printed;
		}
		$whole = $this->t( $from, $slot );
		$short = $whole === $from ? $printed : $cut( $whole );
		return is_string( $short ) ? $short : $printed;
	}

	/**
	 * Remember text/HTML a page builder (Etch 1.9.2+, Bricks) already rendered — and we already
	 * translated — inside `slim_seo_post_content`, so Slim SEO's subsequent `do_blocks()` pass
	 * does not feed the whole rendered page back into `ClassicContent::swap()`.
	 *
	 * @param mixed $content
	 * @param mixed $post
	 * @return mixed
	 */
	public function noteRenderedSlimSeo( $content, $post ) {
		if ( is_string( $content ) && $post instanceof \WP_Post && $this->context->translating() && OriginalOnly::covers( PostAbsent::POST, $post->ID ) ) {
			$content = $this->context->atSource( static fn(): string => do_blocks( $content ) );
		}
		if (
			$this->context->translating()
			&& is_string( $content )
			&& '' !== $content
			&& $post instanceof \WP_Post
			&& $content !== $post->post_content
			&& ! str_contains( $content, '<!-- wp:' )
		) {
			$norm = trim( (string) preg_replace( '/\s+/', ' ', $content ) );
			if ( '' !== $norm && ! in_array( $norm, $this->rendered_slim_seo, true ) ) {
				$this->rendered_slim_seo[] = $norm;
			}
		}
		return $content;
	}

	/**
	 * Short-circuit `render_block()` (priority 20, after WP core's `_wp_add_block_level_preset_styles`
	 * at 10 which returns `null` verbatim) when Slim SEO's `Helper::normalize()` feeds already-rendered
	 * builder text — or its truncated `auto_description` prefix — back into `do_blocks()`.
	 *
	 * @param string|null         $pre
	 * @param array<string,mixed> $block
	 * @return string|null
	 */
	public function skipRenderedSlimSeoBlock( $pre, $block ) {
		if (
			null !== $pre
			|| array() === $this->rendered_slim_seo
			|| ! is_array( $block )
			|| ! empty( $block['blockName'] )
			|| ! has_filter( 'pre_render_block', array( 'SlimSEO\\MetaTags\\Helper', 'maybe_skip_block' ) )
		) {
			return $pre;
		}
		$html = $block['innerHTML'] ?? null;
		if ( ! is_string( $html ) || '' === $html ) {
			return $pre;
		}
		$norm = trim( (string) preg_replace( '/\s+/', ' ', $html ) );
		if ( '' === $norm ) {
			return $pre;
		}
		foreach ( $this->rendered_slim_seo as $rendered ) {
			if ( $norm === $rendered || str_starts_with( $rendered, $norm ) ) {
				return $html;
			}
		}
		return $pre;
	}

	/**
	 * @param array<string,string> $parts
	 * @return array<string,string>
	 */
	public function titleParts( $parts ) {
		// is_singular() guard: on archives get_queried_object_id() is a TERM/user id,
		// and an unrelated post with that id could hijack the archive's <title>.
		if ( is_array( $parts ) && is_singular() ) {
			$post_id = get_queried_object_id();
			$raw_own = $post_id ? get_post_meta( $post_id, PostMetabox::SEO_TITLE, true ) : '';
			$own     = is_scalar( $raw_own ) ? (string) $raw_own : '';
			if ( '' !== $own ) {
				$tr             = $this->t( $own );
				$parts['title'] = is_string( $tr ) ? $tr : $own;
			}
		}
		return $parts;
	}

	public function emitOwn(): void {
		if ( ! is_singular() ) {
			return;
		}
		$post_id = get_queried_object_id();
		if ( ! $post_id ) {
			return;
		}
		$raw_desc = get_post_meta( $post_id, PostMetabox::SEO_DESC, true );
		$desc     = is_scalar( $raw_desc ) ? (string) $raw_desc : '';
		if ( '' === $desc ) {
			$desc = (string) get_the_excerpt( $post_id );
		}
		$tr_desc = $this->t( $desc );
		$desc    = is_string( $tr_desc ) ? $tr_desc : $desc;
		$title = wp_get_document_title();
		$url   = get_permalink( $post_id );

		if ( '' !== $desc ) {
			printf( '<meta name="description" content="%s" />' . "\n", esc_attr( $desc ) );
			printf( '<meta property="og:description" content="%s" />' . "\n", esc_attr( $desc ) );
		}
		printf( '<meta property="og:title" content="%s" />' . "\n", esc_attr( $title ) );
		printf( '<meta property="og:type" content="%s" />' . "\n", 'article' );
		if ( $url ) {
			printf( '<meta property="og:url" content="%s" />' . "\n", esc_url( $url ) );
		}
	}

}
