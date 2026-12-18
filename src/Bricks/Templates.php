<?php
/**
 * The Bricks templates a served page is made of, so the bar can reach their strings from that page. Ids only:
 * ownership does not move, and a save lands on the template's row by content hash.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Bricks;

final class Templates {

	/** The keys of $active_templates that hold ONE id; `popup` holds a list. */
	public const PARTS = array( 'header', 'footer', 'content', 'archive', 'error', 'search', 'section', 'password_protection' );

	/** @var array<int,true> template ids seen rendering in this request */
	private static array $rendered = array();

	/** @var array<int,bool> post id => is a published bricks_template (memo) */
	private static array $is_template = array();

	public function register(): void {
		// THE FLOOR: track() calls `\Bricks\Frontend::get_render_context()`, which
		// is `@since 2.4`, on every rendered element.
		if ( ! Documents::active() ) {
			return;
		}
		// Priority 1: before any applier rewrites the HTML; the HTML is returned as it came.
		add_filter( 'bricks/frontend/render_element', array( $this, 'track' ), 1, 2 );
	}

	/**
	 * Note the template the element being rendered belongs to.
	 *
	 * @param mixed $html    The element's HTML, returned untouched.
	 * @param mixed $element The element instance (unused; the context stack knows the source).
	 * @return mixed
	 */
	public function track( $html, $element = null ) {
		// method_exists and not class_exists: before Bricks 2.4 the CLASS is there and
		// the METHOD is not, and calling it is a fatal on every front-end URL. The floor
		// in register() keeps this filter unhooked below 2.4; this is the belt under it.
		if ( ! Documents::off( 'bricks-templates' ) && method_exists( '\Bricks\Frontend', 'get_render_context' ) ) {
			$context = \Bricks\Frontend::get_render_context();
			$source  = is_numeric( $context['source_post_id'] ?? null ) ? (int) $context['source_post_id'] : 0;
			if ( $source > 0 && self::isTemplate( $source ) ) {
				self::$rendered[ $source ] = true;
			}
		}
		return $html;
	}

	/**
	 * Every template this request is made of, as far as is known at the moment of asking.
	 *
	 * @return array<int,int>
	 */
	public static function ids(): array {
		if ( ! Documents::active() ) {
			return array();
		}
		$ids = self::activeIds();
		foreach ( array_keys( self::$rendered ) as $id ) {
			if ( ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * The templates Bricks resolved on `wp` (header, footer, popups…).
	 *
	 * @return array<int,int>
	 */
	public static function activeIds(): array {
		$active = ! Documents::off( 'bricks-templates' ) && class_exists( '\Bricks\Database' ) && isset( \Bricks\Database::$active_templates ) && is_array( \Bricks\Database::$active_templates )
			? \Bricks\Database::$active_templates
			: array();
		return self::fromActive( $active, array( self::class, 'isTemplate' ) );
	}

	/**
	 * The pure half: the ids in an $active_templates array that ARE templates. Zeros (no template for that part)
	 * and the page itself under `content` fall out; `popup` is a list. Distinct, in order of first appearance.
	 *
	 * @param array<string,mixed>  $active     Bricks' $active_templates shape.
	 * @param callable(int):bool   $isTemplate Is this id a published bricks_template?
	 * @return array<int,int>
	 */
	public static function fromActive( array $active, callable $isTemplate ): array {
		$candidates = array();
		foreach ( self::PARTS as $part ) {
			$candidates[] = is_numeric( $active[ $part ] ?? null ) ? (int) $active[ $part ] : 0;
		}
		foreach ( (array) ( $active['popup'] ?? array() ) as $id ) {
			$candidates[] = is_numeric( $id ) ? (int) $id : 0;
		}
		$out = array();
		foreach ( $candidates as $id ) {
			if ( $id > 0 && ! in_array( $id, $out, true ) && $isTemplate( $id ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/** A published bricks_template post — memoised, the render seam asks per element. */
	public static function isTemplate( int $id ): bool {
		if ( ! isset( self::$is_template[ $id ] ) ) {
			$post                     = get_post( $id );
			self::$is_template[ $id ] = $post instanceof \WP_Post && Documents::TEMPLATE_POST_TYPE === $post->post_type && 'publish' === $post->post_status;
		}
		return self::$is_template[ $id ];
	}

	/** For the checks: forget what this process has seen. */
	public static function reset(): void {
		self::$rendered    = array();
		self::$is_template = array();
	}
}
