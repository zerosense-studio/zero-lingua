<?php
/**
 * Inline host integration for per-language fields: detects fields owned by an active Meta Box
 * or ACF metabox on the post edit screen and injects their language versions right below the
 * original input inside the same field wrapper (so they never separate from the host metabox).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\LangMeta;

final class FieldHost {

	/** @var \Closure(int,string):string|null */
	private ?\Closure $render_inline = null;

	/** @var list<array{post_id:int,top_ids:array<string,true>}> */
	private array $mb_stack = array();

	/** @var array<string,int> ACF field key => post ID tracked during acf/pre_render_field. */
	private array $acf_posts = array();

	/** @param \Closure(int,string):string $render_inline */
	public function register( \Closure $render_inline ): void {
		$this->render_inline = $render_inline;

		// Meta Box: track post metaboxes and inject inline versions inside .rwmb-input.
		add_action( 'rwmb_before', array( $this, 'onMbBefore' ), 10, 1 );
		add_action( 'rwmb_after', array( $this, 'onMbAfter' ), 10, 1 );
		add_filter( 'rwmb_end_html', array( $this, 'onMbEndHtml' ), 10, 3 );

		// ACF / SCF: track numeric post renders and inject right after the field input.
		add_filter( 'acf/pre_render_field', array( $this, 'onAcfPreRender' ), 10, 2 );
		add_action( 'acf/render_field', array( $this, 'onAcfRender' ), 20, 1 );
	}

	/**
	 * Keys among `$fields` that belong to a visible Meta Box or ACF metabox on this post screen.
	 *
	 * @param list<array<string,mixed>> $fields
	 * @return array<string,true>
	 */
	public function hostedKeys( \WP_Post $post, array $fields ): array {
		$wanted = array();
		foreach ( $fields as $f ) {
			$k = is_scalar( $f['key'] ?? null ) ? (string) $f['key'] : '';
			if ( '' !== $k ) {
				$wanted[ $k ] = true;
			}
		}
		if ( array() === $wanted ) {
			return array();
		}
		$hosted = array();
		$this->collectMetaBoxHosted( $post, $wanted, $hosted );
		$this->collectAcfHosted( $post, $wanted, $hosted );
		return $hosted;
	}

	/** @param mixed $meta_box */
	public function onMbBefore( $meta_box ): void {
		if ( ! is_admin() || ! is_object( $meta_box ) ) {
			return;
		}
		$obj_type = method_exists( $meta_box, 'get_object_type' ) ? (string) $meta_box->get_object_type() : 'post';
		$post_id  = ( 'post' === $obj_type && isset( $meta_box->object_id ) && is_numeric( $meta_box->object_id ) )
			? (int) $meta_box->object_id
			: 0;
		$top_ids  = array();
		if ( $post_id > 0 ) {
			$raw = self::mbProp( $meta_box, 'fields' );
			foreach ( is_array( $raw ) ? $raw : array() as $f ) {
				if ( is_array( $f ) && isset( $f['id'] ) && is_string( $f['id'] ) && '' !== $f['id'] ) {
					$top_ids[ $f['id'] ] = true;
				}
			}
		}
		$this->mb_stack[] = array( 'post_id' => $post_id, 'top_ids' => $top_ids );
	}

	public function onMbAfter(): void {
		array_pop( $this->mb_stack );
	}

	/**
	 * Append inline language versions inside `.rwmb-input`, right before its closing `</div>`.
	 *
	 * @param mixed $end_html
	 * @param mixed $field array<string,mixed>
	 * @param mixed $meta
	 * @return mixed
	 */
	public function onMbEndHtml( $end_html, $field = array(), $meta = null ) {
		if ( ! is_string( $end_html ) || ! is_array( $field ) || null === $this->render_inline || array() === $this->mb_stack ) {
			return $end_html;
		}
		$frame = end( $this->mb_stack );
		$id    = is_string( $field['id'] ?? null ) ? $field['id'] : '';
		if ( $frame['post_id'] <= 0 || '' === $id || ! isset( $frame['top_ids'][ $id ] ) ) {
			return $end_html;
		}
		$inline = ( $this->render_inline )( $frame['post_id'], $id );
		if ( '' === $inline ) {
			return $end_html;
		}
		$pos = strrpos( $end_html, '</div>' );
		if ( false !== $pos ) {
			return substr_replace( $end_html, $inline . '</div>', $pos, 6 );
		}
		return $end_html . $inline;
	}

	/**
	 * Track numeric post renders for top-level ACF fields (skips options, terms, users and subfields).
	 *
	 * @param mixed $field
	 * @param mixed $post_id
	 * @return mixed
	 */
	public function onAcfPreRender( $field, $post_id ) {
		if ( is_admin() && is_array( $field ) && is_numeric( $post_id ) && (int) $post_id > 0 ) {
			$key    = is_string( $field['key'] ?? null ) ? $field['key'] : '';
			$prefix = is_string( $field['prefix'] ?? null ) ? $field['prefix'] : 'acf';
			if ( '' !== $key && 'acf' === $prefix && empty( $field['parent_repeater'] ) ) {
				$this->acf_posts[ $key ] = (int) $post_id;
			}
		}
		return $field;
	}

	/** @param mixed $field */
	public function onAcfRender( $field ): void {
		if ( null === $this->render_inline || ! is_admin() || ! is_array( $field ) ) {
			return;
		}
		$key = is_string( $field['key'] ?? null ) ? $field['key'] : '';
		if ( '' === $key || ! isset( $this->acf_posts[ $key ] ) ) {
			return;
		}
		$post_id = $this->acf_posts[ $key ];
		unset( $this->acf_posts[ $key ] );
		$prefix = is_string( $field['prefix'] ?? null ) ? $field['prefix'] : 'acf';
		if ( 'acf' !== $prefix ) {
			return;
		}
		$name = is_string( $field['_name'] ?? null ) && '' !== $field['_name']
			? $field['_name']
			: ( is_string( $field['name'] ?? null ) ? $field['name'] : '' );
		if ( '' === $name ) {
			return;
		}
		$inline = ( $this->render_inline )( $post_id, $name );
		if ( '' !== $inline ) {
			echo $inline; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside ValuesBox::renderInline().
		}
	}

	/**
	 * @param array<string,true> $wanted
	 * @param array<string,true> $hosted
	 */
	private function collectMetaBoxHosted( \WP_Post $post, array $wanted, array &$hosted ): void {
		if ( ! function_exists( 'rwmb_get_registry' ) ) {
			return;
		}
		$registry = rwmb_get_registry( 'meta_box' );
		if ( ! is_object( $registry ) || ! method_exists( $registry, 'all' ) ) {
			return;
		}
		foreach ( (array) $registry->all() as $box ) {
			if ( ! is_object( $box ) ) {
				continue;
			}
			$obj_type = method_exists( $box, 'get_object_type' ) ? (string) $box->get_object_type() : 'post';
			if ( 'post' !== $obj_type ) {
				continue;
			}
			$raw_types = self::mbProp( $box, 'post_types' );
			$types     = is_array( $raw_types ) ? $raw_types : array();
			if ( ! in_array( $post->post_type, $types, true ) ) {
				continue;
			}
			if ( method_exists( $box, 'is_shown' ) && ! $box->is_shown() ) {
				continue;
			}
			$raw_id = self::mbProp( $box, 'id' );
			$box_id = is_string( $raw_id ) ? $raw_id : '';
			if ( '' !== $box_id && ! self::isRegisteredMetaBox( $post->post_type, $box_id ) ) {
				continue;
			}
			$raw_fields = self::mbProp( $box, 'fields' );
			foreach ( is_array( $raw_fields ) ? $raw_fields : array() as $f ) {
				$id = is_array( $f ) && is_string( $f['id'] ?? null ) ? $f['id'] : '';
				if ( '' !== $id && isset( $wanted[ $id ] ) ) {
					$hosted[ $id ] = true;
				}
			}
		}
	}

	/**
	 * @param array<string,true> $wanted
	 * @param array<string,true> $hosted
	 */
	private function collectAcfHosted( \WP_Post $post, array $wanted, array &$hosted ): void {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return;
		}
		foreach ( (array) acf_get_field_groups( array( 'post_id' => $post->ID, 'post_type' => $post->post_type ) ) as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			$gkey = is_string( $group['key'] ?? null ) ? $group['key'] : '';
			if ( '' !== $gkey && ! self::isRegisteredMetaBox( $post->post_type, 'acf-' . $gkey ) ) {
				continue;
			}
			foreach ( (array) acf_get_fields( $group ) as $f ) {
				$name = is_array( $f ) && is_string( $f['name'] ?? null ) ? $f['name'] : '';
				if ( '' !== $name && isset( $wanted[ $name ] ) ) {
					$hosted[ $name ] = true;
				}
			}
		}
	}

	/**
	 * Read a Meta Box property safely: real `RW_Meta_Box` exposes `id`, `post_types` and `fields`
	 * via `__get()` over `public $meta_box` WITHOUT implementing `__isset()`.
	 *
	 * @return mixed
	 */
	private static function mbProp( object $box, string $key ) {
		if ( isset( $box->meta_box ) && is_array( $box->meta_box ) && array_key_exists( $key, $box->meta_box ) ) {
			return $box->meta_box[ $key ];
		}
		return property_exists( $box, $key ) ? $box->$key : null;
	}

	/**
	 * When WordPress's `$wp_meta_boxes` registry is populated for this screen, confirm the host
	 * metabox is actually registered (and not removed via `remove_meta_box()`).
	 */
	private static function isRegisteredMetaBox( string $post_type, string $box_id ): bool {
		$all = $GLOBALS['wp_meta_boxes'][ $post_type ] ?? null;
		if ( ! is_array( $all ) || array() === $all ) {
			return true;
		}
		foreach ( $all as $priorities ) {
			if ( ! is_array( $priorities ) ) {
				continue;
			}
			foreach ( $priorities as $boxes ) {
				if ( is_array( $boxes ) && isset( $boxes[ $box_id ] ) && false !== $boxes[ $box_id ] ) {
					return true;
				}
			}
		}
		return false;
	}
}
