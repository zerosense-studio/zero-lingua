<?php
/**
 * Rows as stored, put back as they were: the undo of the WPML close, byte for byte.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

final class Rows {

	/** The meta wp_trash_post() writes, and the one wp_trash_post_comments() does. */
	public const TRASH_STATUS   = '_wp_trash_meta_status';
	public const TRASH_TIME     = '_wp_trash_meta_time';
	public const DESIRED_SLUG   = '_wp_desired_post_slug';
	public const TRASH_COMMENTS = '_wp_trash_meta_comments_status';

	/**
	 * A stored value, carried through JSON intact: itself, or `{b64: …}` when it is not UTF-8.
	 *
	 * @return string|array{b64:string}|null
	 */
	public static function carry( ?string $value ): string|array|null {
		if ( null === $value || mb_check_encoding( $value, 'UTF-8' ) ) {
			return $value;
		}
		return array( 'b64' => base64_encode( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- bytes JSON cannot carry
	}

	/**
	 * carry() undone.
	 *
	 * @param mixed $carried
	 */
	public static function bytes( $carried ): ?string {
		if ( null === $carried ) {
			return null;
		}
		if ( is_array( $carried ) && isset( $carried['b64'] ) ) {
			return (string) base64_decode( (string) $carried['b64'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		}
		return is_scalar( $carried ) ? (string) $carried : null;
	}

	/**
	 * What one post IS, as stored, for the write log.
	 *
	 * @param array<string,mixed>                                   $row      the posts row, every column
	 * @param list<array{meta_id:mixed,meta_key:mixed,meta_value:mixed}> $meta     its meta rows
	 * @param array<int|string,string>                              $comments comment id => comment_approved
	 * @return array{status:string,row:array<string,mixed>,meta:list<array{0:int,1:string,2:mixed}>,comments:array<int|string,string>}
	 */
	public static function snapshot( array $row, array $meta, array $comments ): array {
		$out = array(
			'status'   => is_scalar( $row['post_status'] ?? null ) ? (string) $row['post_status'] : '',
			'row'      => array(),
			'meta'     => array(),
			'comments' => $comments,
		);
		foreach ( $row as $column => $value ) {
			$out['row'][ (string) $column ] = self::carry( is_scalar( $value ) ? (string) $value : null );
		}
		foreach ( $meta as $m ) {
			$meta_id       = is_numeric( $m['meta_id'] ) ? (int) $m['meta_id'] : 0;
			$meta_key      = is_scalar( $m['meta_key'] ) ? (string) $m['meta_key'] : '';
			$meta_value    = is_scalar( $m['meta_value'] ) ? (string) $m['meta_value'] : null;
			$out['meta'][] = array( $meta_id, $meta_key, self::carry( $meta_value ) );
		}
		return $out;
	}

	/**
	 * What wp_trash_post() leaves on a post, without its hooks: `trash` and the `__trashed` name,
	 * the trash meta, and `post-trashed` comments. `post_modified` is left as it is. Pure.
	 *
	 * @param array{status:string,row:array<string,mixed>,comments:array<int|string,string>} $snapshot
	 * @return array{post:array<string,string>,meta:list<array{0:string,1:string}>,comments:bool}
	 */
	public static function trashWrites( array $snapshot, int $now ): array {
		$name = (string) self::bytes( $snapshot['row']['post_name'] ?? '' );
		$post = array( 'post_status' => 'trash' );
		$meta = array(
			array( self::TRASH_STATUS, $snapshot['status'] ),
			array( self::TRASH_TIME, (string) $now ),
		);
		if ( '' !== $name && ! str_ends_with( $name, '__trashed' ) ) {
			$meta[]            = array( self::DESIRED_SLUG, $name );
			$post['post_name'] = ( function_exists( '_truncate_post_slug' ) ? _truncate_post_slug( $name, 191 ) : rtrim( substr( $name, 0, 191 ), '-' ) ) . '__trashed';
		}
		$comments = array() !== $snapshot['comments'];
		if ( $comments ) {
			$meta[] = array( self::TRASH_COMMENTS, serialize( array_map( 'strval', $snapshot['comments'] ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- stored as add_post_meta() stores an array
		}
		return array(
			'post'     => $post,
			'meta'     => $meta,
			'comments' => $comments,
		);
	}

	/**
	 * What puts a post back as it was written down, given the meta rows it has now. Pure.
	 *
	 * @param array{row:array<string,mixed>,meta:list<array{0:int,1:string,2:mixed}>,comments:array<int|string,string>} $snapshot
	 * @param array<int,array{0:string,1:string|null}>                                                                   $now_meta meta id => [key, value] as stored now
	 * @return array{row:array<string,string|null>,delete:list<int>,update:array<int,array{0:string,1:string|null}>,insert:array<int,array{0:string,1:string|null}>,comments:array<int,string>}
	 */
	public static function restorePlan( array $snapshot, array $now_meta ): array {
		$plan = array(
			'row'      => array(),
			'delete'   => array(),
			'update'   => array(),
			'insert'   => array(),
			'comments' => array(),
		);
		foreach ( $snapshot['row'] as $column => $value ) {
			$plan['row'][ (string) $column ] = self::bytes( $value );
		}
		$plan = array_merge( $plan, self::metaPlan( $snapshot['meta'], $now_meta ) );
		foreach ( $snapshot['comments'] as $id => $approved ) {
			$plan['comments'][ (int) $id ] = (string) $approved;
		}
		return $plan;
	}

	/**
	 * The plugins the close took off, back on the list. Still as the close left it ($left, stored after its
	 * deactivation, since plugins may reorder on that save): the found list byte for byte (`same`).
	 *
	 * @param array<int|string,mixed>      $was  the list the close found
	 * @param array<int|string,mixed>      $now  the list as it is
	 * @param list<string>                 $gone what the close took off it
	 * @param array<int|string,mixed>|null $left the list the close left, when written down
	 * @return array{same:bool,list:list<string>}
	 */
	public static function pluginsBack( array $was, array $now, array $gone, ?array $left = null ): array {
		$to_string = static fn( $v ): string => is_scalar( $v ) ? (string) $v : '';
		$was       = array_values( array_map( $to_string, $was ) );
		$now       = array_values( array_map( $to_string, $now ) );
		$left      = null === $left ? array_values( array_diff( $was, $gone ) ) : array_values( array_map( $to_string, $left ) );
		if ( $now === $left ) {
			return array( 'same' => true, 'list' => $was );
		}
		$list = $now;
		foreach ( $gone as $plugin ) {
			if ( ! in_array( $plugin, $list, true ) ) {
				$list[] = $plugin;
			}
		}
		sort( $list );
		return array( 'same' => false, 'list' => $list );
	}

	/**
	 * pluginsBack() for a multisite NETWORK's list (`active_sitewide_plugins`, plugin => the time it was
	 * activated), where deactivate_plugins() takes a network-activated plugin from. Pure.
	 *
	 * @param array<string,mixed>      $was  the network's list the close found
	 * @param array<string,mixed>      $now  the network's list as it is
	 * @param list<string>             $gone what the close took off it
	 * @param array<string,mixed>|null $left the network's list the close left, when written down
	 * @return array{same:bool,list:array<string,mixed>}
	 */
	public static function networkBack( array $was, array $now, array $gone, ?array $left = null ): array {
		if ( $now === ( $left ?? array_diff_key( $was, array_flip( $gone ) ) ) ) {
			return array( 'same' => true, 'list' => $was );
		}
		$list = $now;
		foreach ( $gone as $plugin ) {
			if ( ! array_key_exists( $plugin, $list ) && array_key_exists( $plugin, $was ) ) {
				$list[ $plugin ] = $was[ $plugin ];
			}
		}
		return array( 'same' => false, 'list' => $list );
	}

	/**
	 * metaPlan() for rows somebody else may have moved since: only what is still as the close LEFT it goes back to
	 * how it was before; a row changed since, and one added since, stay. Pure.
	 *
	 * @param list<array{0:int,1:string,2:mixed}>      $had      the rows before the close, as snapshot() carries them
	 * @param list<array{0:int,1:string,2:mixed}>      $left     the rows the close left
	 * @param array<int,array{0:string,1:string|null}> $now_meta meta id => [key, value] as stored now
	 * @return array{delete:list<int>,update:array<int,array{0:string,1:string|null}>,insert:array<int,array{0:string,1:string|null}>,changed:bool}
	 */
	public static function metaBack( array $had, array $left, array $now_meta ): array {
		$plan  = array(
			'delete'  => array(),
			'update'  => array(),
			'insert'  => array(),
			'changed' => false,
		);
		$index = static function ( array $rows ): array {
			$out = array();
			foreach ( $rows as [ $id, $key, $value ] ) {
				$out[ (int) $id ] = array( (string) $key, self::bytes( $value ) );
			}
			return $out;
		};
		$was   = $index( $had );
		$after = $index( $left );
		foreach ( array_keys( $was + $after ) as $id ) {
			$before = $was[ $id ] ?? null;
			$now    = $now_meta[ $id ] ?? null;
			if ( ( $after[ $id ] ?? null ) !== $now ) {
				$plan['changed'] = $plan['changed'] || $before !== $now; // moved since the close: left
				continue;
			}
			if ( $before === $now ) {
				continue;
			}
			if ( null === $before ) {
				$plan['delete'][] = $id;
			} elseif ( null === $now ) {
				$plan['insert'][ $id ] = $before;
			} else {
				$plan['update'][ $id ] = $before;
			}
		}
		foreach ( array_keys( $now_meta ) as $id ) {
			if ( ! isset( $was[ (int) $id ] ) && ! isset( $after[ (int) $id ] ) ) {
				$plan['changed'] = true; // added since the close: left
			}
		}
		return $plan;
	}

	/**
	 * The meta half of restorePlan(), for a post's meta and a term's alike. Pure.
	 *
	 * @param list<array{0:int,1:string,2:mixed}>      $had      the rows written down, as snapshot() carries them
	 * @param array<int,array{0:string,1:string|null}> $now_meta meta id => [key, value] as stored now
	 * @return array{delete:list<int>,update:array<int,array{0:string,1:string|null}>,insert:array<int,array{0:string,1:string|null}>}
	 */
	public static function metaPlan( array $had, array $now_meta ): array {
		$plan = array(
			'delete' => array(),
			'update' => array(),
			'insert' => array(),
		);
		$was  = array();
		foreach ( $had as [ $id, $key, $value ] ) {
			$was[ (int) $id ] = array( (string) $key, self::bytes( $value ) );
		}
		foreach ( $now_meta as $id => $current ) {
			if ( ! isset( $was[ (int) $id ] ) ) {
				$plan['delete'][] = (int) $id;
			}
		}
		foreach ( $was as $id => $row ) {
			if ( ! isset( $now_meta[ $id ] ) ) {
				$plan['insert'][ $id ] = $row;
			} elseif ( $now_meta[ $id ] !== $row ) {
				$plan['update'][ $id ] = $row;
			}
		}
		return $plan;
	}
}
