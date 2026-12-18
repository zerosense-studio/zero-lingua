<?php
/**
 * Where a Meta Box definition keeps a label, for the strings step's swap into the default language (as
 * Import::swapOption does for options): without WPML nothing shows the default language's labels.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

final class MetaBoxDefinitions {

	/** A field attribute's suffix in WPML's string name => the attribute. */
	private const FIELD_PARTS = array(
		'_label_description' => 'label_description',
		'_placeholder'       => 'placeholder',
		'_name'              => 'name',
		'_desc'              => 'desc',
	);

	/**
	 * Where a string lives, or null when it is no definition label this writer knows. Pure.
	 *
	 * @return array{type:string,post:string,kind:string,key:string,attr?:string}|null
	 *         kind: `label` (key = the labels key), `title`, `field` (key = field id, attr)
	 */
	public static function where( string $context, string $name ): ?array {
		if ( 1 === preg_match( '/^meta-box-(post-type|taxonomy)-(.+)$/', $context, $m ) ) {
			if ( 1 !== preg_match( '/^label_([a-z_]+)$/', $name, $k ) ) {
				return null;
			}
			return array(
				'type' => 'post-type' === $m[1] ? 'mb-post-type' : 'mb-taxonomy',
				'post' => $m[2],
				'kind' => 'label',
				'key'  => $k[1],
			);
		}
		if ( 1 !== preg_match( '/^meta-box-field-group-(.+)$/', $context, $m ) ) {
			return null;
		}
		if ( 'title' === $name ) {
			return array( 'type' => 'meta-box', 'post' => $m[1], 'kind' => 'title', 'key' => '' );
		}
		foreach ( self::FIELD_PARTS as $suffix => $attr ) {
			if ( str_ends_with( $name, $suffix ) && strlen( $name ) > strlen( $suffix ) ) {
				return array( 'type' => 'meta-box', 'post' => $m[1], 'kind' => 'field', 'key' => substr( $name, 0, - strlen( $suffix ) ), 'attr' => $attr );
			}
		}
		return null;
	}

	/**
	 * The definition's post, or null.
	 *
	 * @param array{type:string,post:string,kind:string,key:string,attr?:string} $where
	 */
	public static function post( array $where ): ?\WP_Post {
		$post = get_page_by_path( (string) $where['post'], OBJECT, (string) $where['type'] );
		return $post instanceof \WP_Post ? $post : null;
	}

	/**
	 * What the definition holds there now, or null when it holds nothing.
	 *
	 * @param array{type:string,post:string,kind:string,key:string,attr?:string} $where
	 */
	public static function read( array $where ): ?string {
		$post = self::post( $where );
		if ( null === $post ) {
			return null;
		}
		if ( 'label' === $where['kind'] ) {
			$json = json_decode( $post->post_content, true );
			$text = is_array( $json ) ? ( $json['labels'][ $where['key'] ] ?? null ) : null;
			return is_string( $text ) ? $text : null;
		}
		if ( 'title' === $where['kind'] ) {
			return $post->post_title;
		}
		$found = self::findField( get_post_meta( $post->ID, 'meta_box', true ), (string) $where['key'], (string) ( $where['attr'] ?? '' ) );
		return is_string( $found ) ? $found : null;
	}

	/**
	 * Write $text there. Every change goes through $log first — (target, ref, before, after) —
	 * and nothing is written when it refuses.
	 *
	 * @param array{type:string,post:string,kind:string,key:string,attr?:string} $where
	 * @param callable(string,string,mixed,mixed):bool                           $log
	 * @return true|string true when written; the reason when not
	 */
	public static function write( array $where, string $text, callable $log ): bool|string {
		$post = self::post( $where );
		if ( null === $post ) {
			return 'The Meta Box definition is gone.';
		}
		global $wpdb;
		if ( 'label' === $where['kind'] ) {
			$json = json_decode( $post->post_content, true );
			if ( ! is_array( $json ) ) {
				return 'The Meta Box definition is not JSON.';
			}
			$json['labels'][ $where['key'] ] = $text;
			if ( 'name' === $where['key'] && isset( $json['label'] ) ) {
				$json['label'] = $text;
			}
			$after = (string) wp_json_encode( $json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! $log( 'post_content', (string) $post->ID, $post->post_content, $after ) ) {
				return 'The write log refused an entry.';
			}
			$wpdb->update( $wpdb->posts, array( 'post_content' => $after ), array( 'ID' => $post->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_post_cache( $post->ID );
			return true;
		}
		$meta = get_post_meta( $post->ID, 'meta_box', true );
		if ( 'title' === $where['kind'] ) {
			if ( ! $log( 'post_title', (string) $post->ID, $post->post_title, $text ) ) {
				return 'The write log refused an entry.';
			}
			$wpdb->update( $wpdb->posts, array( 'post_title' => $text ), array( 'ID' => $post->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_post_cache( $post->ID );
			if ( is_array( $meta ) && isset( $meta['title'] ) ) {
				$next          = $meta;
				$next['title'] = $text;
				if ( ! self::writeMeta( $post->ID, 'meta_box', $meta, $next, $log ) ) {
					return 'The write log refused an entry.';
				}
			}
			return true;
		}
		foreach ( array( 'meta_box', 'fields' ) as $key ) {
			$value = 'meta_box' === $key ? $meta : get_post_meta( $post->ID, $key, true );
			$next  = self::putField( $value, (string) $where['key'], (string) ( $where['attr'] ?? '' ), $text );
			if ( null !== $next && $next !== $value && ! self::writeMeta( $post->ID, $key, $value, $next, $log ) ) {
				return 'The write log refused an entry.';
			}
		}
		return true;
	}

	/**
	 * @param mixed                                    $before
	 * @param array<int|string,mixed>|string           $after
	 * @param callable(string,string,mixed,mixed):bool $log
	 */
	private static function writeMeta( int $post_id, string $key, $before, $after, callable $log ): bool {
		if ( ! $log( 'mbmeta', $post_id . '|' . $key, $before, $after ) ) {
			return false;
		}
		update_post_meta( $post_id, $key, wp_slash( $after ) );
		return true;
	}

	/**
	 * A field's attribute, looked for through every nested `fields` list (and the builder's
	 * map keyed by its own ids). Pure.
	 *
	 * @param mixed $tree
	 */
	public static function findField( $tree, string $id, string $attr ): ?string {
		if ( ! is_array( $tree ) ) {
			return null;
		}
		if ( ( $tree['id'] ?? null ) === $id && isset( $tree[ $attr ] ) && is_string( $tree[ $attr ] ) ) {
			return $tree[ $attr ];
		}
		foreach ( $tree as $child ) {
			if ( is_array( $child ) ) {
				$found = self::findField( $child, $id, $attr );
				if ( null !== $found ) {
					return $found;
				}
			}
		}
		return null;
	}

	/**
	 * $tree with $text as the attribute of every field of that id; null when there is none.
	 * Pure.
	 *
	 * @param mixed $tree
	 * @return array<int|string,mixed>|null
	 */
	public static function putField( $tree, string $id, string $attr, string $text ) {
		if ( ! is_array( $tree ) ) {
			return null;
		}
		$hit = false;
		if ( ( $tree['id'] ?? null ) === $id && isset( $tree[ $attr ] ) && is_string( $tree[ $attr ] ) ) {
			$tree[ $attr ] = $text;
			$hit           = true;
		}
		foreach ( $tree as $k => $child ) {
			if ( is_array( $child ) ) {
				$next = self::putField( $child, $id, $attr, $text );
				if ( null !== $next ) {
					$tree[ $k ] = $next;
					$hit        = true;
				}
			}
		}
		return $hit ? $tree : null;
	}
}
