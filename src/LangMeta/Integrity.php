<?php
/**
 * Shared integrity engine for `_zl_by_lang`: scans references, cleans deleted attachments/posts,
 * purges affected page caches, feeds `display_post_states`, `attachment_fields_to_edit` and WP-CLI.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\LangMeta;

use ZeroLingua\Frontend\PerLanguageMeta;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Translate\MetaReadGate;

final class Integrity {

	/** @var array<int,list<array{post:int,title:string,key:string,label:string,lang:string}>>|null */
	private static ?array $uses_index = null;

	/** Clear per-request caches (tests and post-cleanup). */
	public static function resetCache(): void {
		self::$uses_index = null;
	}

	/**
	 * Batch-prime referenced attachment/post IDs for a list of queried posts (`the_posts` hook)
	 * so `liveValues()` hits the WP object cache instead of doing N+1 `get_post()` calls.
	 *
	 * @param array<mixed>         $posts
	 * @param array<string,true>   $keys
	 * @param array<string,string> $types
	 */
	public static function primeForPosts( array $posts, string $lang, array $keys, array $types ): void {
		if ( ! function_exists( '_prime_post_caches' ) ) {
			return;
		}
		$ids = array();
		foreach ( $posts as $post ) {
			$pid = $post instanceof \WP_Post ? (int) $post->ID : ( is_numeric( $post ) ? (int) $post : 0 );
			if ( $pid <= 0 ) {
				continue;
			}
			$map = get_post_meta( $pid, PerLanguageMeta::MAP, true );
			if ( ! is_array( $map ) ) {
				continue;
			}
			foreach ( array_intersect_key( $map, $keys ) as $key => $langs ) {
				$t = $types[ (string) $key ] ?? '';
				if ( Fields::TYPE_URL === $t || Fields::TYPE_TEXT === $t || ! is_array( $langs ) ) {
					continue;
				}
				if ( '' === $t ) {
					$orig = MetaReadGate::readingSource( static fn(): mixed => get_post_meta( $pid, (string) $key, true ) );
					if ( is_scalar( $orig ) && ctype_digit( (string) $orig ) && (int) $orig > 0 ) {
						$ids[] = (int) $orig;
					}
				}
				$chain = '' === $t ? $langs : array_intersect_key( $langs, array_flip( array_merge( array( $lang ), Registry::fallbacksFor( $lang ) ) ) );
				foreach ( $chain as $vals ) {
					if ( ! is_array( $vals ) ) {
						continue;
					}
					foreach ( self::flattenItems( $vals ) as $item ) {
						if ( ctype_digit( $item ) && (int) $item > 0 ) {
							$ids[] = (int) $item;
						}
					}
				}
			}
		}
		if ( array() !== $ids ) {
			_prime_post_caches( array_values( array_unique( $ids ) ), false, false );
		}
	}

	/**
	 * Read-time safety net (called by PerLanguageMeta::filter()): discard deleted or trashed
	 * attachment/post IDs so a translated page falls back to the original instead of a dead ref.
	 *
	 * @param list<mixed> $values
	 * @return list<mixed>
	 */
	public static function liveValues( int $post_id, string $key, string $type, array $values ): array {
		if ( ! function_exists( 'get_post' ) || Fields::TYPE_URL === $type || Fields::TYPE_TEXT === $type ) {
			return $values;
		}
		if ( '' === $type ) {
			$type = self::inferLiveType( $post_id, $key, $values );
		}
		if ( Fields::TYPE_ATTACHMENT !== $type && Fields::TYPE_POST !== $type ) {
			return $values;
		}
		$ids = array_values( array_unique( array_map( 'intval', array_filter( self::flattenItems( $values ), static fn( string $s ): bool => ctype_digit( $s ) && (int) $s > 0 ) ) ) );
		if ( array() !== $ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, false );
		}
		$alive = static function ( mixed $item ) use ( $type ): bool {
			if ( ! is_scalar( $item ) || ! ctype_digit( (string) $item ) || (int) $item <= 0 ) {
				return true;
			}
			$p = get_post( (int) $item );
			return $p instanceof \WP_Post && 'trash' !== $p->post_status && ( Fields::TYPE_ATTACHMENT !== $type || 'attachment' === $p->post_type );
		};
		$out = array();
		foreach ( $values as $v ) {
			if ( is_array( $v ) ) {
				$kept = array_values( array_filter( $v, $alive ) );
				if ( array() !== $kept ) {
					$out[] = $kept;
				}
			} elseif ( $alive( $v ) ) {
				$out[] = $v;
			}
		}
		return $out;
	}

	/**
	 * Infer attachment type on the fly for an untyped key (e.g. upgraded from 0.13.1): checks the
	 * original meta value first, then live sibling language values in `_zl_by_lang`.
	 *
	 * @param list<mixed> $values
	 */
	private static function inferLiveType( int $post_id, string $key, array $values ): string {
		$orig = MetaReadGate::readingSource( static fn(): mixed => get_post_meta( $post_id, $key, true ) );
		$pool = is_scalar( $orig ) ? array( (string) $orig ) : array();
		$pool = array_merge( $pool, self::flattenItems( $values ) );
		$map  = get_post_meta( $post_id, PerLanguageMeta::MAP, true );
		if ( is_array( $map ) && is_array( $map[ $key ] ?? null ) ) {
			foreach ( $map[ $key ] as $lvals ) {
				if ( is_array( $lvals ) ) {
					$pool = array_merge( $pool, self::flattenItems( $lvals ) );
				}
			}
		}
		foreach ( array_unique( $pool ) as $cand ) {
			if ( ctype_digit( $cand ) && (int) $cand > 0 ) {
				$op = get_post( (int) $cand );
				if ( $op instanceof \WP_Post && 'attachment' === $op->post_type ) {
					return Fields::TYPE_ATTACHMENT;
				}
			}
		}
		return '';
	}

	/**
	 * Scan `_zl_by_lang` rows, optionally filtered to one target ID or one owner post. With `$fix = true`, removes
	 * missing (or matching `$target_id`) references, purges caches and records GoneNotice entries.
	 *
	 * @return array{rows:list<array{post_id:int,title:string,key:string,label:string,type:string,type_source:string,lang:string,value:string,target:string,status:string}>,cleaned:int,affected:list<int>}
	 */
	public static function scan( ?int $target_id = null, bool $fix = false, ?int $only_post = null, string $deleted_label = '' ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return array( 'rows' => array(), 'cleaned' => 0, 'affected' => array() );
		}
		if ( null !== $only_post ) {
			$sql = $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id = %d", PerLanguageMeta::MAP, $only_post ); // phpcs:ignore WordPress.DB
		} elseif ( null !== $target_id ) {
			$esc      = static fn( string $s ): string => $wpdb instanceof \wpdb ? $wpdb->esc_like( $s ) : addcslashes( $s, '_%\\' );
			$like_str = '%' . $esc( '"' . $target_id . '"' ) . '%';
			$like_int = '%' . $esc( 'i:' . $target_id . ';' ) . '%';
			$sql      = $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND (meta_value LIKE %s OR meta_value LIKE %s) ORDER BY post_id ASC", PerLanguageMeta::MAP, $like_str, $like_int ); // phpcs:ignore WordPress.DB
		} else {
			$sql = $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id ASC", PerLanguageMeta::MAP ); // phpcs:ignore WordPress.DB
		}
		$raw_rows = (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB

		$declared = PerLanguageMeta::declared();
		$rows     = array();
		$cleaned  = 0;
		$affected = array();
		$notices  = array();

		foreach ( $raw_rows as $db_row ) {
			$post_id = (int) ( $db_row['post_id'] ?? 0 );
			$map     = maybe_unserialize( $db_row['meta_value'] ?? '' );
			if ( $post_id <= 0 || ! is_array( $map ) ) {
				continue;
			}
			$owner = get_post( $post_id );
			if ( ! $owner instanceof \WP_Post || 'trash' === $owner->post_status ) {
				continue;
			}
			$after   = $map;
			$dirty   = false;
			$title   = '' !== $owner->post_title ? $owner->post_title : '#' . $post_id;
			foreach ( $map as $key => $langs ) {
				$key = (string) $key;
				if ( ! isset( $declared[ $key ] ) || ! is_array( $langs ) ) {
					continue;
				}
				if ( null !== $target_id && ! self::langsContainId( $langs, $target_id ) ) {
					continue;
				}
				$meta   = Fields::resolveForPost( $key, $owner, $langs, $declared );
				$type   = $meta['type'];
				$is_ref = Fields::TYPE_ATTACHMENT === $type || Fields::TYPE_POST === $type;
				foreach ( $langs as $lang => $values ) {
					$lang = (string) $lang;
					if ( ! is_array( $values ) || array() === $values ) {
						continue;
					}
					$items = self::flattenItems( $values );
					if ( null !== $target_id && ( ! $is_ref || ! in_array( (string) $target_id, $items, true ) ) ) {
						continue;
					}
					foreach ( $items as $item ) {
						if ( null !== $target_id && (string) $target_id !== $item ) {
							continue;
						}
						[ $status, $target_name ] = self::inspectItem( $item, $type, $target_id, $deleted_label );
						$rows[] = array(
							'post_id'     => $post_id,
							'title'       => $title,
							'key'         => $key,
							'label'       => $meta['label'],
							'type'        => $type,
							'type_source' => $meta['source'],
							'lang'        => $lang,
							'value'       => $item,
							'target'      => $target_name,
							'status'      => $status,
						);
					}
					if ( $fix && $is_ref ) {
						$pruned = self::pruneValues( $values, $type, $target_id );
						if ( $pruned['removed'] > 0 ) {
							$dirty    = true;
							$cleaned += $pruned['removed'];
							if ( array() === $pruned['values'] ) {
								unset( $after[ $key ][ $lang ] );
								if ( isset( $after[ $key ] ) && array() === $after[ $key ] ) {
									unset( $after[ $key ] );
								}
							} else {
								$after[ $key ][ $lang ] = $pruned['values'];
							}
							$notices[] = array(
								'post' => $post_id,
								'key'  => $key,
								'lang' => $lang,
								'file' => '' !== $deleted_label ? $deleted_label : '#' . ( $target_id ?? $pruned['first_removed'] ),
								'type' => $type,
							);
						}
					}
				}
			}
			if ( $dirty ) {
				if ( array() === $after ) {
					delete_post_meta( $post_id, PerLanguageMeta::MAP );
				} else {
					update_post_meta( $post_id, PerLanguageMeta::MAP, wp_slash( $after ) );
				}
				$affected[] = $post_id;
			}
		}

		if ( array() !== $affected ) {
			self::$uses_index = null;
			do_action( 'zero_lingua/translation_purge', array_values( array_unique( $affected ) ), array() );
		}
		if ( array() !== $notices ) {
			GoneNotice::record( $notices );
		}
		return array( 'rows' => $rows, 'cleaned' => $cleaned, 'affected' => array_values( array_unique( $affected ) ) );
	}

	/**
	 * Listener for `delete_attachment` and `before_delete_post`: runs BEFORE the post row is
	 * removed, so we capture its filename/title, clean `_zl_by_lang`, purge cache and record notice.
	 *
	 * @param mixed $post
	 */
	public static function onDeletePost( int $target_id, $post = null ): void {
		if ( $target_id <= 0 ) {
			return;
		}
		$p = $post instanceof \WP_Post ? $post : get_post( $target_id );
		if ( ! $p instanceof \WP_Post || 'auto-draft' === $p->post_status || in_array( $p->post_type, array( 'revision', 'oembed_cache', 'customize_changeset', 'user_request' ), true ) ) {
			return;
		}
		if ( 'attachment' !== $p->post_type && ! self::hasPossiblePostKey() ) {
			return;
		}
		$label = 'attachment' === $p->post_type
			? ( wp_basename( (string) get_attached_file( $target_id ) ) ?: $p->post_title )
			: $p->post_title;
		self::scan( $target_id, true, null, $label );
	}

	/**
	 * Every non-trashed post whose `_zl_by_lang` references `$attachment_id`.
	 * Built once per request so Media Library grid AJAX (40 attachments) costs a single query.
	 *
	 * @return list<array{post:int,title:string,key:string,label:string,lang:string}>
	 */
	public static function usesOf( int $attachment_id ): array {
		if ( null === self::$uses_index ) {
			self::$uses_index = array();
			foreach ( self::scan( null, false )['rows'] as $row ) {
				if ( Fields::TYPE_ATTACHMENT === $row['type'] && ctype_digit( $row['value'] ) && (int) $row['value'] > 0 ) {
					self::$uses_index[ (int) $row['value'] ][] = array(
						'post'  => $row['post_id'],
						'title' => $row['title'],
						'key'   => $row['key'],
						'label' => $row['label'],
						'lang'  => $row['lang'],
					);
				}
			}
		}
		return self::$uses_index[ $attachment_id ] ?? array();
	}

	/**
	 * Screen-scoped broken reference check for `display_post_states`: reads `_zl_by_lang` in one
	 * query and primes all referenced IDs in one `_prime_post_caches()` call (zero N+1).
	 *
	 * @param list<int> $post_ids
	 * @return array<int,list<array{key:string,label:string,lang:string,type:string}>>
	 */
	public static function brokenForPosts( array $post_ids ): array {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $post_ids ) {
			return array();
		}
		$declared   = PerLanguageMeta::declared();
		$maps       = self::loadMapsForPosts( $post_ids );
		$candidates = array();
		$ref_ids    = array();

		foreach ( $maps as $pid => $map ) {
			$owner = get_post( $pid );
			if ( ! $owner instanceof \WP_Post ) {
				continue;
			}
			foreach ( $map as $key => $langs ) {
				$key = (string) $key;
				if ( ! isset( $declared[ $key ] ) || ! is_array( $langs ) ) {
					continue;
				}
				$meta = Fields::resolveForPost( $key, $owner, $langs, $declared );
				if ( Fields::TYPE_ATTACHMENT !== $meta['type'] && Fields::TYPE_POST !== $meta['type'] ) {
					continue;
				}
				foreach ( $langs as $lang => $values ) {
					foreach ( is_array( $values ) ? self::flattenItems( $values ) : array() as $item ) {
						if ( ctype_digit( $item ) && (int) $item > 0 ) {
							$ref_ids[]            = (int) $item;
							$candidates[ $pid ][] = array( 'key' => $key, 'label' => $meta['label'], 'lang' => (string) $lang, 'type' => $meta['type'], 'id' => (int) $item );
						}
					}
				}
			}
		}
		if ( array() !== $ref_ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_values( array_unique( $ref_ids ) ), false, false );
		}
		$broken = array();
		foreach ( $candidates as $pid => $items ) {
			foreach ( $items as $it ) {
				$t  = get_post( $it['id'] );
				$ok = $t instanceof \WP_Post && 'trash' !== $t->post_status && ( Fields::TYPE_ATTACHMENT !== $it['type'] || 'attachment' === $t->post_type );
				if ( ! $ok ) {
					$broken[ $pid ][] = array( 'key' => $it['key'], 'label' => $it['label'], 'lang' => $it['lang'], 'type' => $it['type'] );
				}
			}
		}
		return $broken;
	}

	/**
	 * @param list<int> $post_ids
	 * @return array<int,array<string,mixed>>
	 */
	private static function loadMapsForPosts( array $post_ids ): array {
		global $wpdb;
		$out = array();
		if ( isset( $wpdb ) ) {
			$in   = implode( ',', $post_ids );
			$sql  = $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ({$in})", PerLanguageMeta::MAP ); // phpcs:ignore WordPress.DB
			$rows = (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB
			foreach ( $rows as $row ) {
				$pid = (int) ( $row['post_id'] ?? 0 );
				$map = maybe_unserialize( $row['meta_value'] ?? '' );
				if ( $pid > 0 && is_array( $map ) && array() !== $map ) {
					$out[ $pid ] = $map;
				}
			}
			return $out;
		}
		foreach ( $post_ids as $pid ) {
			$map = get_post_meta( $pid, PerLanguageMeta::MAP, true );
			if ( is_array( $map ) && array() !== $map ) {
				$out[ $pid ] = $map;
			}
		}
		return $out;
	}

	/** Whether any declared key is typed `post` or still untyped (so non-attachment deletes matter). */
	private static function hasPossiblePostKey(): bool {
		foreach ( PerLanguageMeta::declared() as $spec ) {
			if ( '' === $spec['type'] || Fields::TYPE_POST === $spec['type'] ) {
				return true;
			}
		}
		return false;
	}

	/** @param array<mixed> $langs */
	private static function langsContainId( array $langs, int $target_id ): bool {
		$needle = (string) $target_id;
		foreach ( $langs as $values ) {
			if ( is_array( $values ) && in_array( $needle, self::flattenItems( $values ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remove dead (or matching `$target_id`) IDs from a meta list while preserving sibling items.
	 *
	 * @param list<mixed> $values
	 * @return array{values:list<mixed>,removed:int,first_removed:string}
	 */
	public static function pruneValues( array $values, string $type, ?int $target_id = null ): array {
		$removed = 0;
		$first   = '';
		$dead    = static function ( mixed $item ) use ( $type, $target_id, &$removed, &$first ): bool {
			if ( ! is_scalar( $item ) || ! ctype_digit( (string) $item ) || (int) $item <= 0 ) {
				return false;
			}
			$id = (int) $item;
			if ( null !== $target_id ) {
				$hit = $id === $target_id;
			} else {
				$p   = get_post( $id );
				$hit = ! ( $p instanceof \WP_Post ) || ( Fields::TYPE_ATTACHMENT === $type && 'attachment' !== $p->post_type );
			}
			if ( $hit ) {
				++$removed;
				$first = '' === $first ? (string) $id : $first;
			}
			return $hit;
		};
		$out = array();
		foreach ( $values as $v ) {
			if ( is_array( $v ) ) {
				$kept = array_values( array_filter( $v, static fn( $x ): bool => ! $dead( $x ) ) );
				if ( array() !== $kept ) {
					$out[] = $kept;
				}
			} elseif ( ! $dead( $v ) ) {
				$out[] = $v;
			}
		}
		return array( 'values' => $out, 'removed' => $removed, 'first_removed' => $first );
	}

	/**
	 * @param list<mixed> $values
	 * @return list<string>
	 */
	private static function flattenItems( array $values ): array {
		$out = array();
		foreach ( $values as $v ) {
			foreach ( is_array( $v ) ? $v : array( $v ) as $leaf ) {
				if ( is_scalar( $leaf ) ) {
					$out[] = (string) $leaf;
				}
			}
		}
		return $out;
	}

	/** @return array{0:string,1:string} [status, target_label] */
	private static function inspectItem( string $item, string $type, ?int $target_id, string $deleted_label ): array {
		if ( Fields::TYPE_ATTACHMENT !== $type && Fields::TYPE_POST !== $type ) {
			return array( 'ok', '' );
		}
		if ( ! ctype_digit( $item ) || (int) $item <= 0 ) {
			return array( 'unknown', '' );
		}
		$id = (int) $item;
		if ( null !== $target_id && $id === $target_id ) {
			return array( 'missing', $deleted_label );
		}
		$p = get_post( $id );
		if ( ! $p instanceof \WP_Post || ( Fields::TYPE_ATTACHMENT === $type && 'attachment' !== $p->post_type ) ) {
			return array( 'missing', '' );
		}
		$label = 'attachment' === $p->post_type
			? ( wp_basename( (string) get_attached_file( $id ) ) ?: $p->post_title )
			: $p->post_title;
		return array( 'trash' === $p->post_status ? 'trash' : 'ok', $label );
	}
}
