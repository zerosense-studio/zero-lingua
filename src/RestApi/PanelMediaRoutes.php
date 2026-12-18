<?php
/**
 * Internal media-picker REST routes for the panel: list images with optional folder filtering
 * (attachment taxonomies like HappyFiles/Premio/Wicked Folders, FileBird, Real Media Library)
 * and assign a newly uploaded attachment to the active folder.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;

final class PanelMediaRoutes {

	private const NS               = 'zero-lingua/v1';
	private const KNOWN_TAXONOMIES = array( 'happyfiles_category', 'media_folder', 'wf_attachment_folders', 'media_category' );
	private const SKIP_TAXONOMIES  = array( 'language', 'term_language', 'post_translations', 'term_translations' );

	private ?bool $has_filebird = null;

	public function routes(): void {
		register_rest_route( self::NS, '/media', array( 'methods' => 'GET', 'callback' => array( $this, 'listMedia' ), 'permission_callback' => array( $this, 'canRead' ) ) );
		register_rest_route( self::NS, '/media/folder', array( 'methods' => 'POST', 'callback' => array( $this, 'assignFolder' ), 'permission_callback' => array( $this, 'canAssign' ) ) );
	}

	public function canRead(): bool {
		return Authz::translator() && current_user_can( 'upload_files' );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function canAssign( $request ) {
		$raw_att = $request->get_param( 'attachment_id' );
		$att_id  = is_numeric( $raw_att ) ? (int) $raw_att : 0;
		if ( ! Authz::translator() || ! current_user_can( 'upload_files' ) || $att_id <= 0 || ! Authz::canEditPost( $att_id ) ) {
			return false;
		}
		return RateLimit::check( 'write' );
	}

	/** @param \WP_REST_Request<array<string,mixed>> $request */
	public function listMedia( $request ): \WP_REST_Response {
		$raw_search = $request->get_param( 'search' );
		$raw_folder = $request->get_param( 'folder' );
		$raw_page   = $request->get_param( 'page' );
		$per_raw    = $request->get_param( 'per_page' ) ?: 24;
		$search     = sanitize_text_field( is_scalar( $raw_search ) ? (string) $raw_search : '' );
		$folder     = sanitize_text_field( is_scalar( $raw_folder ) ? (string) $raw_folder : '' );
		$page       = max( 1, is_numeric( $raw_page ) ? (int) $raw_page : 0 );
		$per_page   = min( 48, max( 1, is_numeric( $per_raw ) ? (int) $per_raw : 24 ) );

		[ $provider, $folders ] = $this->detectFolders();

		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image',
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'fields'         => 'ids',
		);
		if ( '' !== $search ) {
			$args['s'] = $search;
		}
		if ( '' !== $provider && '' !== $folder && 'all' !== $folder && ! $this->applyFolderFilter( $args, $provider, $folder ) ) {
			return rest_ensure_response( array( 'items' => array(), 'folders' => $folders, 'folderProvider' => $provider, 'hasMore' => false, 'total' => 0 ) );
		}

		$query = new \WP_Query( $args );
		$ids   = array();
		foreach ( $query->posts as $p ) {
			$ids[] = $p instanceof \WP_Post ? $p->ID : (int) $p;
		}
		$media    = new MediaLibrary();
		$meta_map = $media->metaFor( $ids );
		$items    = array();
		foreach ( $ids as $id ) {
			if ( isset( $meta_map[ $id ] ) ) {
				$items[] = $meta_map[ $id ] + array( 'alt' => $media->altFor( $id ) );
			}
		}

		return rest_ensure_response(
			array(
				'items'          => $items,
				'folders'        => $folders,
				'folderProvider' => $provider,
				'hasMore'        => $page < (int) $query->max_num_pages,
				'total'          => (int) $query->found_posts,
			)
		);
	}

	/** @param \WP_REST_Request $request */
	public function assignFolder( $request ): \WP_REST_Response {
		$raw_att        = $request->get_param( 'attachment_id' );
		$raw_folder     = $request->get_param( 'folder' );
		$att_id         = is_numeric( $raw_att ) ? (int) $raw_att : 0;
		$folder         = sanitize_text_field( is_scalar( $raw_folder ) ? (string) $raw_folder : '' );
		[ $kind, $fid ] = self::parseFolder( $folder );
		if ( $att_id <= 0 || $fid <= 0 ) {
			return rest_ensure_response( array( 'assigned' => false ) );
		}
		[ $provider ] = $this->detectFolders();
		$assigned     = false;

		if ( 'tax' === $kind && str_starts_with( $provider, 'tax:' ) && taxonomy_exists( substr( $provider, 4 ) ) ) {
			$assigned = ! is_wp_error( wp_set_object_terms( $att_id, array( $fid ), substr( $provider, 4 ), false ) );
		} elseif ( 'fbv' === $kind && 'fbv' === $provider && $this->hasFileBird() ) {
			global $wpdb;
			$assigned = false !== $wpdb->replace( $wpdb->prefix . 'fbv_attachment_folder', array( 'folder_id' => $fid, 'attachment_id' => $att_id ), array( '%d', '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} elseif ( 'rml' === $kind && 'rml' === $provider && function_exists( 'wp_rml_move' ) ) {
			$assigned = true === wp_rml_move( $fid, array( $att_id ) );
		}
		return rest_ensure_response( array( 'assigned' => $assigned ) );
	}

	/** @return array{0:string,1:int} */
	private static function parseFolder( string $folder ): array {
		if ( 1 === preg_match( '/^(tax|fbv|rml):(\d+)$/', $folder, $m ) ) {
			return array( $m[1], (int) $m[2] );
		}
		return array( $folder, 0 );
	}

	/** @return array{0:string,1:array<int,array{id:string,name:string,parent:string,count:int}>} */
	private function detectFolders(): array {
		$tax = $this->detectTaxonomy( true );
		if ( '' !== $tax ) {
			return array( 'tax:' . $tax, $this->taxonomyFolders( $tax ) );
		}
		if ( $this->hasFileBird() ) {
			return array( 'fbv', $this->fileBirdFolders() );
		}
		if ( function_exists( 'wp_rml_get_tree' ) && function_exists( 'wp_rml_get_attachments' ) ) {
			return array( 'rml', $this->rmlFolders() );
		}
		$tax = $this->detectTaxonomy( false );
		if ( '' !== $tax ) {
			return array( 'tax:' . $tax, $this->taxonomyFolders( $tax ) );
		}
		return array( '', array() );
	}

	/** @return array<int,array{id:string,name:string,parent:string,count:int}> */
	private function taxonomyFolders( string $tax ): array {
		$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) );
		$out   = array();
		foreach ( is_array( $terms ) ? $terms : array() as $t ) {
			if ( $t instanceof \WP_Term ) {
				$out[] = array( 'id' => 'tax:' . $t->term_id, 'name' => (string) $t->name, 'parent' => $t->parent > 0 ? 'tax:' . $t->parent : '', 'count' => (int) $t->count );
			}
		}
		return $out;
	}

	private function detectTaxonomy( bool $known_only ): string {
		$objs = get_object_taxonomies( 'attachment', 'objects' );
		if ( ! is_array( $objs ) || array() === $objs ) {
			return '';
		}
		if ( $known_only ) {
			foreach ( self::KNOWN_TAXONOMIES as $slug ) {
				if ( isset( $objs[ $slug ] ) && ! empty( $objs[ $slug ]->hierarchical ) ) {
					return $slug;
				}
			}
			return '';
		}
		foreach ( $objs as $slug => $obj ) {
			if ( ! empty( $obj->hierarchical ) && ( ! empty( $obj->show_ui ) || ! empty( $obj->public ) ) && ! in_array( (string) $slug, self::SKIP_TAXONOMIES, true ) ) {
				return (string) $slug;
			}
		}
		return '';
	}

	private function hasFileBird(): bool {
		if ( null !== $this->has_filebird ) {
			return $this->has_filebird;
		}
		global $wpdb;
		$fbv = $wpdb->prefix . 'fbv';
		$rel = $wpdb->prefix . 'fbv_attachment_folder';
		return $this->has_filebird = (
			$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $fbv ) ) ) === $fbv // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			&& $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $rel ) ) ) === $rel // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		);
	}

	/** @return array<int,array{id:string,name:string,parent:string,count:int}> */
	private function fileBirdFolders(): array {
		global $wpdb;
		$fbv    = $wpdb->prefix . 'fbv';
		$rel    = $wpdb->prefix . 'fbv_attachment_folder';
		$counts = array();
		foreach ( (array) $wpdb->get_results( "SELECT folder_id, COUNT(*) AS cnt FROM {$rel} GROUP BY folder_id", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$counts[ (int) $r['folder_id'] ] = (int) $r['cnt'];
		}
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT id, name, parent FROM {$fbv} ORDER BY ord ASC, name ASC", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$id    = (int) $row['id'];
			$par   = (int) $row['parent'];
			$out[] = array( 'id' => 'fbv:' . $id, 'name' => (string) $row['name'], 'parent' => $par > 0 ? 'fbv:' . $par : '', 'count' => $counts[ $id ] ?? 0 );
		}
		return $out;
	}

	/** @return array<int,array{id:string,name:string,parent:string,count:int}> */
	private function rmlFolders(): array {
		$out  = array();
		$walk = static function ( array $nodes ) use ( &$walk, &$out ): void {
			foreach ( $nodes as $n ) {
				if ( ! is_object( $n ) || ! method_exists( $n, 'getId' ) ) {
					continue;
				}
				$id = (int) $n->getId();
				if ( $id > 0 ) {
					$par   = method_exists( $n, 'getParent' ) ? (int) $n->getParent() : 0;
					$out[] = array( 'id' => 'rml:' . $id, 'name' => method_exists( $n, 'getName' ) ? (string) $n->getName() : '', 'parent' => $par > 0 ? 'rml:' . $par : '', 'count' => method_exists( $n, 'getCnt' ) ? (int) $n->getCnt() : 0 );
				}
				if ( method_exists( $n, 'getChildren' ) ) {
					$walk( (array) $n->getChildren() );
				}
			}
		};
		$tree = function_exists( 'wp_rml_get_tree' ) ? wp_rml_get_tree() : array();
		if ( is_array( $tree ) ) {
			$walk( $tree );
		}
		return $out;
	}

	/** @param array<string,mixed> $args */
	private function applyFolderFilter( array &$args, string $provider, string $folder ): bool {
		[ $kind, $fid ] = self::parseFolder( $folder );
		if ( str_starts_with( $provider, 'tax:' ) ) {
			$tax = substr( $provider, 4 );
			if ( 'unassigned' === $kind ) {
				$args['tax_query'] = array( array( 'taxonomy' => $tax, 'operator' => 'NOT EXISTS' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			} elseif ( 'tax' === $kind && $fid > 0 ) {
				$args['tax_query'] = array( array( 'taxonomy' => $tax, 'field' => 'term_id', 'terms' => array( $fid ), 'include_children' => false ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			}
			return true;
		}
		if ( 'fbv' === $provider ) {
			global $wpdb;
			$rel = $wpdb->prefix . 'fbv_attachment_folder';
			if ( 'unassigned' === $kind ) {
				$assigned = array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT attachment_id FROM {$rel}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				if ( array() !== $assigned ) {
					$args['post__not_in'] = $assigned;
				}
				return true;
			}
			$ids = ( 'fbv' === $kind && $fid > 0 ) ? array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT attachment_id FROM {$rel} WHERE folder_id = %d", $fid ) ) ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			if ( array() === $ids ) {
				return false;
			}
			$args['post__in'] = $ids;
			return true;
		}
		if ( 'rml' === $provider && function_exists( 'wp_rml_get_attachments' ) ) {
			$rml_id = 'unassigned' === $kind ? -1 : ( 'rml' === $kind ? $fid : 0 );
			if ( 0 !== $rml_id ) {
				$ids = array_values( array_filter( array_map( 'intval', (array) wp_rml_get_attachments( $rml_id ) ) ) );
				if ( array() === $ids ) {
					return false;
				}
				$args['post__in'] = $ids;
			}
		}
		return true;
	}
}
