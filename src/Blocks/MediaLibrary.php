<?php
/**
 * The media library, as the four questions a block format asks it, so `EtchFormat` stays a pure function
 * testable with a fake.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Blocks;

class MediaLibrary {

	/** Most URLs idFor() remembers before it starts over (see idFor()). */
	private const IDS_CAP = 1024;

	/** Object-cache group (hyphenated so drift-check does not treat it as a wp_options row). */
	private const CACHE_GROUP = 'zl-media-id';

	/** @var array<string,int> "blog|url" => attachment id (0 = not a library image), shared per request. */
	private static array $shared_ids = array();

	/** Whether attachment mutation hooks have been registered to clear $shared_ids. */
	private static bool $watching = false;

	/** @var array<int,string> blog id => normalized upload baseurl (scheme-less, no trailing slash). */
	private array $upload_bases = array();

	/** Reset the request-level shared memo (tests and attachment mutations). */
	public static function forget(): void {
		self::$shared_ids = array();
		self::$watching   = false;
	}

	/**
	 * Attachment IDs referenced in block markup (mediaId, core image/cover id, wp-image-*, numeric svg src).
	 *
	 * @return int[]
	 */
	public static function referencedIds( string $content ): array {
		if ( '' === $content || ! preg_match_all( '/"(?:mediaId|id)"\s*:\s*"?(\d+)"?|\bwp-image-(\d+)\b|"src"\s*:\s*"(\d+)"/', $content, $m ) ) {
			return array();
		}
		return array_values( array_unique( array_filter( array_map( 'intval', array_merge( $m[1], $m[2], $m[3] ) ) ) ) );
	}

	/** True when $url looks like an image address (http/https with an image extension). */
	public static function looksLikeImageUrl( string $url ): bool {
		$url = trim( $url );
		return '' !== $url
			&& 1 === preg_match( '#^https?://[^\s\x00-\x1f\x7f"<>]+$#i', $url )
			&& 1 === preg_match( '/\.(?:jpe?g|png|gif|webp|avif|svg|bmp|ico)(?:[?#]|$)/i', $url );
	}

	/** True when $url points into this site's uploads directory (scheme http/https normalized). */
	public function isLocalUploadUrl( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url ) {
			return false;
		}
		$base = $this->uploadBase();
		if ( '' === $base ) {
			return false;
		}
		$norm = self::stripScheme( (string) strtok( $url, '?#' ) );
		return str_starts_with( $norm, $base . '/' );
	}

	private function uploadBase(): string {
		$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( ! isset( $this->upload_bases[ $blog ] ) ) {
			$base                         = function_exists( 'wp_upload_dir' ) ? (string) ( wp_upload_dir()['baseurl'] ?? '' ) : '';
			$this->upload_bases[ $blog ] = '' === $base ? '' : rtrim( self::stripScheme( $base ), '/' );
		}
		return $this->upload_bases[ $blog ];
	}

	/** True when $url names a local upload whose attachment no longer exists (or is not an image). */
	public function isDeletedLocal( string $url ): bool {
		return $this->isLocalUploadUrl( $url ) && 0 === $this->idFor( $url );
	}

	/** True when $url is an image source (image URL or local upload resolving to an image attachment). */
	public function isImageSource( string $url ): bool {
		if ( self::looksLikeImageUrl( $url ) ) {
			return true;
		}
		return $this->isLocalUploadUrl( $url ) && $this->idFor( $url ) > 0;
	}

	private static function stripScheme( string $url ): string {
		return (string) preg_replace( '#^https?://#i', '//', $url );
	}

	/**
	 * The canonical (FULL-SIZE) URL of an image attachment, or '' if this id is not one. '' means the
	 * block declares no translatable image, so no row that can never be served. Full size: it is the
	 * attachment's identity and the only form idFor() resolves back.
	 */
	public function urlFor( int $id ): string {
		if ( $id <= 0 || ! function_exists( 'wp_attachment_is_image' ) || ! wp_attachment_is_image( $id ) ) {
			return '';
		}
		$url = wp_get_attachment_url( $id );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * The URL of one registered SIZE of an image attachment, or '' if the id is not one. For a format
	 * that writes its own `src` (`core/image`, `sizeSlug`): same size keeps the layout and the srcset.
	 * A size never generated falls back to the original, as image_downsize does.
	 */
	public function sizedUrlFor( int $id, string $size ): string {
		if ( '' === $this->urlFor( $id ) ) {
			return '';
		}
		if ( '' === $size || ! function_exists( 'wp_get_attachment_image_url' ) ) {
			return $this->urlFor( $id );
		}
		$url = wp_get_attachment_image_url( $id, $size );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * The attachment id a URL names, or 0 if it names nothing on this site; 0 lets the swap serve a
	 * CDN or foreign URL as a plain `src`. Query and fragment are trimmed (pasted addresses). A SIZED
	 * file does not resolve, so it downgrades to «not local»; collection always stores the canonical URL.
	 */
	public function idFor( string $url ): int {
		$url = trim( $url );
		if ( '' === $url || ! function_exists( 'attachment_url_to_postid' ) ) {
			return 0;
		}
		// Cast rather than branched on: for a non-empty subject strtok only returns
		// false when there is nothing before the first delimiter, so a guard would be
		// unreachable.
		$file          = (string) strtok( $url, '?#' );
		$custom_filter = function_exists( 'has_filter' )
			&& ( false !== has_filter( 'pre_attachment_url_to_postid' ) || false !== has_filter( 'attachment_url_to_postid' ) );
		$memo_key      = ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0 ) . '|' . ( $custom_filter ? 'f|' : '' ) . $file;
		if ( isset( self::$shared_ids[ $memo_key ] ) ) {
			return self::$shared_ids[ $memo_key ];
		}
		self::watchAttachments();
		$ext_cache = ! $custom_filter && function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && function_exists( 'wp_cache_get' ) && function_exists( 'wp_cache_set' ) && function_exists( 'wp_cache_get_last_changed' );
		$cache_key = $ext_cache ? md5( wp_cache_get_last_changed( 'posts' ) . '|' . $file ) : '';
		if ( $ext_cache ) {
			$found  = false;
			$cached = wp_cache_get( $cache_key, self::CACHE_GROUP, false, $found );
			if ( $found && is_int( $cached ) ) {
				return self::memoStore( $memo_key, $cached );
			}
		}
		$skip_local = ! $custom_filter && '' !== $this->uploadBase() && ! $this->isLocalUploadUrl( $file );
		if ( $skip_local ) {
			$id = 0;
		} else {
			$id = (int) attachment_url_to_postid( $file );
			if ( $id <= 0 && $this->isLocalUploadUrl( $file ) && 1 === preg_match( '/-\d+x\d+\.[a-z0-9]+$/i', $file ) ) {
				$id = (int) attachment_url_to_postid( (string) preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $file ) );
			}
			$id = ( $id > 0 && wp_attachment_is_image( $id ) ) ? $id : 0;
		}
		if ( $ext_cache ) {
			wp_cache_set( $cache_key, $id, self::CACHE_GROUP, DAY_IN_SECONDS );
		}
		return self::memoStore( $memo_key, $id );
	}

	private static function memoStore( string $key, int $id ): int {
		if ( count( self::$shared_ids ) >= self::IDS_CAP ) {
			self::$shared_ids = array();
		}
		return self::$shared_ids[ $key ] = $id;
	}

	private static function watchAttachments(): void {
		if ( self::$watching || ! function_exists( 'add_action' ) ) {
			return;
		}
		self::$watching = true;
		foreach ( array( 'add_attachment', 'edit_attachment', 'delete_attachment' ) as $hook ) {
			add_action( $hook, array( self::class, 'forget' ), 10, 0 );
		}
	}

	/** Thumbnail URL for an image attachment (medium → thumbnail → fallback). */
	public function thumbFor( int $id, string $fallback = '' ): string {
		if ( $id <= 0 || ! function_exists( 'wp_get_attachment_image_url' ) ) {
			return $fallback;
		}
		$thumb = wp_get_attachment_image_url( $id, 'medium' );
		if ( ! is_string( $thumb ) || '' === $thumb ) {
			$thumb = wp_get_attachment_image_url( $id, 'thumbnail' );
		}
		return is_string( $thumb ) && '' !== $thumb ? $thumb : $fallback;
	}

	/**
	 * Batch thumbnail and dimension metadata for a list of attachment IDs.
	 *
	 * @param int[] $ids
	 * @return array<int,array{id:int,url:string,thumb:string,filename:string,width:int,height:int}>
	 */
	public function metaFor( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, true );
		}
		$out = array();
		foreach ( $ids as $id ) {
			$url = $this->urlFor( $id );
			if ( '' === $url ) {
				continue;
			}
			$meta       = function_exists( 'wp_get_attachment_metadata' ) ? wp_get_attachment_metadata( $id ) : array();
			$meta       = is_array( $meta ) ? $meta : array();
			$path       = (string) strtok( $url, '?#' );
			$out[ $id ] = array(
				'id'       => $id,
				'url'      => $url,
				'thumb'    => $this->thumbFor( $id, $url ),
				'filename' => function_exists( 'wp_basename' ) ? wp_basename( $path ) : basename( $path ),
				'width'    => (int) ( $meta['width'] ?? 0 ),
				'height'   => (int) ( $meta['height'] ?? 0 ),
			);
		}
		return $out;
	}

	/** An attachment's own alt text, or ''. */
	public function altFor( int $id ): string {
		if ( $id <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return '';
		}
		$alt = get_post_meta( $id, '_wp_attachment_image_alt', true );
		return is_string( $alt ) ? trim( $alt ) : '';
	}
}
