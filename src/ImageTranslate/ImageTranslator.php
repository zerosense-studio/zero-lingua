<?php
/**
 * Optional BYOK AI image text translation module (`POST /zero-lingua/v1/media/translate-image`).
 * Generates a localized image variant, saves it in the Media Library, and assigns it per language.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\ImageTranslate;

use ZeroLingua\AI\AiClient;
use ZeroLingua\AI\AiSettings;
use ZeroLingua\AI\Glossary;
use ZeroLingua\AI\Usage;
use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Core\RequestKind;
use ZeroLingua\Lang\Registry;
use ZeroLingua\License\License;
use ZeroLingua\RestApi\ValidatesLang;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;
use ZeroLingua\Selector\UndoLedger;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\TranslationWrite;

final class ImageTranslator {

	use ValidatesLang;

	private const NS            = 'zero-lingua/v1';
	public const MAX_BYTES      = 10485760; // 10 MB
	public const ALLOWED_MIMES  = array( 'image/jpeg', 'image/png', 'image/webp' );

	public function __construct(
		private readonly AiClient $ai_client,
		private readonly AiSettings $settings,
		private readonly License $license,
		private readonly Authz $authz,
		private readonly Registry $registry,
		private readonly TranslationMemory $tm,
		private readonly Extractor $extractor,
		private readonly ?Glossary $glossary = null,
		private readonly ?MediaLibrary $media = null
	) {}

	/** Active on REST or admin/panel requests; provider support is checked on the route, not at `rest_api_init`. */
	public static function active( ?AiSettings $settings = null ): bool {
		unset( $settings );
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'is_admin' ) && is_admin() ) || ! RequestKind::frontRead() ) {
			return true;
		}
		return function_exists( 'is_user_logged_in' ) && is_user_logged_in();
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		register_rest_route(
			self::NS,
			'/media/translate-image',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'translateImage' ),
				'permission_callback' => array( $this, 'canTranslateImage' ),
				'args'                => array(
					'attachment_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
					'lang'          => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => array( $this, 'validateLang' ),
					),
					'hash'          => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	public function canTranslateImage(): bool {
		return Authz::canAi() && current_user_can( 'upload_files' );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function translateImage( $request ) {
		if ( ! $this->license->unlocked() ) {
			return new \WP_Error(
				'license_required',
				__( 'AI image translation is a Zerø Lingua Pro feature. Activate your license to unlock it.', 'zero-lingua' ),
				array( 'status' => 403 )
			);
		}
		if ( ! $this->canTranslateImage() ) {
			return new \WP_Error(
				'zl_media_forbidden',
				__( 'You need media upload permission to translate images.', 'zero-lingua' ),
				array( 'status' => 403 )
			);
		}
		$limited = RateLimit::check( 'ai' );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$budget = Usage::refusal( $this->settings );
		if ( '' !== $budget ) {
			return new \WP_Error( 'zl_budget_reached', $budget, array( 'status' => 429 ) );
		}
		if ( ! $this->ai_client->canTranslateImage() ) {
			$msg = ! $this->settings->hasKey()
				? AiClient::saidFor( 'no_key' )
				: __( 'Image translation is available with Gemini or OpenAI.', 'zero-lingua' );
			return new \WP_Error( 'zl_image_ai_unavailable', $msg, array( 'status' => 400 ) );
		}

		$raw_lang   = $request->get_param( 'lang' );
		$lang       = sanitize_key( is_scalar( $raw_lang ) ? (string) $raw_lang : '' );
		$lang_entry = $this->registry->get( $lang );
		if ( ! is_array( $lang_entry ) || ! $this->registry->isEnabled( $lang ) || ! empty( $lang_entry['default'] ) ) {
			return new \WP_Error( 'zl_invalid_lang', __( 'Choose an enabled target language.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$raw_name  = $lang_entry['english_name'] ?? $lang_entry['native_name'] ?? $lang;
		$lang_name = trim( is_scalar( $raw_name ) ? (string) $raw_name : $lang );

		$raw_att   = $request->get_param( 'attachment_id' );
		$att_id    = is_numeric( $raw_att ) ? (int) $raw_att : 0;
		$validated = $this->validateSourceAttachment( $att_id );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$media      = $this->media ?? new MediaLibrary();
		$source_url = $media->urlFor( $att_id );
		if ( '' === $source_url ) {
			return new \WP_Error( 'zl_invalid_attachment', __( 'Attachment has no canonical image URL.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$unit = $this->extractor->unit( $source_url, true );
		if ( null === $unit ) {
			return new \WP_Error( 'zl_invalid_attachment', __( 'Could not index source image URL.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$hash        = (string) $unit['hash'];
		$skeleton    = (string) $unit['skeleton'];
		$raw_hash    = $request->get_param( 'hash' );
		$passed_hash = strtolower( trim( is_scalar( $raw_hash ) ? (string) $raw_hash : '' ) );
		if ( 1 === preg_match( '/^[a-f0-9]{32}$/', $passed_hash ) && $this->tm->sources()->sourceExists( $passed_hash ) ) {
			$stored_source = (string) ( $this->tm->rows()->sourcesForHashes( array( $passed_hash ) )[ $passed_hash ] ?? '' );
			if ( '' !== $stored_source && self::matchesAttachment( $media, $stored_source, $source_url, $att_id ) ) {
				$hash     = $passed_hash;
				$skeleton = $stored_source;
			}
		}
		$att_post  = $validated['post'];
		$parent_id = property_exists( $att_post, 'post_parent' ) ? (int) $att_post->post_parent : 0;
		if ( $this->tm->sources()->sourceExists( $hash ) ) {
			if ( ! $this->authz->canTranslateHash( $hash ) ) {
				return new \WP_Error( 'zl_media_forbidden', __( 'You do not have permission to translate this image.', 'zero-lingua' ), array( 'status' => 403 ) );
			}
			$prior = $this->tm->rows()->rowForUndo( $hash, $lang );
			if ( $this->tm->sources()->isLocked( $hash, $lang ) || ( null !== $prior && $prior['locked'] ) ) {
				return new \WP_Error( 'zl_locked', __( 'This image translation is locked.', 'zero-lingua' ), array( 'status' => 409 ) );
			}
			if ( null !== $prior && TranslationMemory::isApprovedState( $prior['review'] ) && ! $this->authz->canApproveHash( $hash ) ) {
				return new \WP_Error( 'zl_guard_live_row', __( 'You do not have permission to translate this image.', 'zero-lingua' ), array( 'status' => 403 ) );
			}
		} elseif ( ! Authz::siteWide() || ! Authz::canEditPost( $att_id ) || ( $parent_id > 0 && ! Authz::canEditPost( $parent_id ) ) ) {
			return new \WP_Error( 'zl_media_forbidden', __( 'You do not have permission to translate this image.', 'zero-lingua' ), array( 'status' => 403 ) );
		} else {
			$prior = $this->tm->rows()->rowForUndo( $hash, $lang );
			if ( null !== $prior && $prior['locked'] ) {
				return new \WP_Error( 'zl_locked', __( 'This image translation is locked.', 'zero-lingua' ), array( 'status' => 409 ) );
			}
		}

		$generated = $this->ai_client->translateImage(
			$validated['bytes'],
			$validated['mime'],
			$lang_name,
			$lang,
			$this->settings->context(),
			$this->glossaryHint( $lang )
		);
		if ( null === $generated ) {
			$cause = $this->ai_client->lastCause();
			return new \WP_Error(
				'no_text' === $cause ? 'zl_image_no_text' : 'zl_ai_image_failed',
				AiClient::saidFor( $cause ),
				array(
					'status' => 'no_text' === $cause ? 422 : 502,
					'cause'  => $cause,
					'detail' => current_user_can( 'manage_options' ) ? $this->ai_client->lastError() : '',
				)
			);
		}

		$saved = $this->saveVariantAttachment( $att_id, $validated['post'], $validated['file_real'], $validated['uploads'], $validated['basedir_real'], $lang, $generated, $media );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$guard = TranslationWrite::guardText( TranslationWrite::verdicts( $skeleton, (string) $saved['url'] ) );
		if ( null !== $guard ) {
			self::deleteAttachment( $saved['attachmentId'] );
			return new \WP_Error( 'zl_guard_' . $guard, __( 'Generated image URL did not pass validation.', 'zero-lingua' ), array( 'status' => 422 ) );
		}

		if ( $this->tm->sources()->isLocked( $hash, $lang ) ) {
			self::deleteAttachment( $saved['attachmentId'] );
			return new \WP_Error( 'zl_locked', __( 'This image translation is locked.', 'zero-lingua' ), array( 'status' => 409 ) );
		}
		if ( ! $this->tm->sources()->sourceExists( $hash ) ) {
			$this->tm->sources()->upsertSource( $hash, $skeleton, true, Producer::MEDIA );
		}
		$review = $this->settings->autoApprove() && $this->authz->canApproveHash( $hash )
			? TranslationMemory::REVIEW_AUTO
			: TranslationMemory::REVIEW_DRAFT;
		$wrote  = $this->tm->writer()->setTranslation( $hash, $lang, $saved['url'], TranslationMemory::ORIGIN_AI, $review, $generated['model'], null, TranslationMemory::WRITE_IF_SAME, $prior );
		if ( true !== $wrote ) {
			self::deleteAttachment( $saved['attachmentId'] );
			if ( null === $wrote ) {
				$locked = $this->tm->sources()->isLocked( $hash, $lang ) || $this->tm->rows()->isTranslationLocked( $hash, $lang );
				return new \WP_Error(
					$locked ? 'zl_locked' : 'zl_conflict',
					$locked ? __( 'This image translation is locked.', 'zero-lingua' ) : __( 'This image translation changed while generating. Refresh and try again.', 'zero-lingua' ),
					array( 'status' => 409 )
				);
			}
			return new \WP_Error( 'zl_write_failed', __( 'Could not save translated image.', 'zero-lingua' ), array( 'status' => 500 ) );
		}

		$written = array(
			'text'     => $saved['url'],
			'origin'   => TranslationMemory::ORIGIN_AI,
			'review'   => $review,
			'locked'   => (bool) ( $prior['locked'] ?? false ),
			'ai_model' => $generated['model'],
		);
		$undo    = UndoLedger::file( '', 'ai', array( $lang => array( $hash => $prior ) ), array(), array( $lang => array( $hash => $written ) ) )['wire'];
		return new \WP_REST_Response( $saved + array( 'review' => $review, 'hash' => $hash, 'undo' => $undo ), 200 );
	}

	private static function deleteAttachment( int $attachment_id ): void {
		if ( function_exists( 'wp_delete_attachment' ) && $attachment_id > 0 ) {
			wp_delete_attachment( $attachment_id, true );
		}
	}

	private static function matchesAttachment( MediaLibrary $media, string $stored_source, string $canonical_url, int $att_id ): bool {
		if ( $media->idFor( $stored_source ) === $att_id ) {
			return true;
		}
		$scheme = (string) wp_parse_url( $canonical_url, PHP_URL_SCHEME );
		if ( '' === $scheme ) {
			return false;
		}
		$aligned = (string) preg_replace( '#^https?(?=://)#i', $scheme, trim( $stored_source ) );
		return $aligned !== $stored_source && $media->idFor( $aligned ) === $att_id;
	}

	/**
	 * Validate attachment existence, MIME type, basedir containment, and <= 10 MB size.
	 *
	 * @return array{post:\WP_Post,file_real:string,basedir_real:string,uploads:array<string,mixed>,bytes:string,mime:string}|\WP_Error
	 */
	private function validateSourceAttachment( int $att_id ) {
		if ( $att_id <= 0 ) {
			return new \WP_Error( 'zl_invalid_attachment', __( 'Invalid attachment ID.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$post = function_exists( 'get_post' ) ? get_post( $att_id ) : null;
		if ( ! ( $post instanceof \WP_Post ) || 'attachment' !== $post->post_type ) {
			return new \WP_Error( 'zl_invalid_attachment', __( 'Attachment not found.', 'zero-lingua' ), array( 'status' => 404 ) );
		}
		$status = property_exists( $post, 'post_status' ) ? (string) $post->post_status : 'inherit';
		if ( ! in_array( $status, array( 'inherit', 'publish' ), true ) && ! Authz::canEditPost( $att_id ) ) {
			return new \WP_Error( 'zl_media_forbidden', __( 'You do not have permission to translate this image.', 'zero-lingua' ), array( 'status' => 403 ) );
		}
		$parent_id = property_exists( $post, 'post_parent' ) ? (int) $post->post_parent : 0;
		if ( $parent_id > 0 ) {
			$parent = function_exists( 'get_post' ) ? get_post( $parent_id ) : null;
			if ( $parent instanceof \WP_Post && 'publish' !== (string) $parent->post_status && ! Authz::canEditPost( $parent_id ) ) {
				return new \WP_Error( 'zl_media_forbidden', __( 'You do not have permission to translate this image.', 'zero-lingua' ), array( 'status' => 403 ) );
			}
		}
		$post_mime = strtolower( (string) get_post_mime_type( $att_id ) );
		if ( ! in_array( $post_mime, self::ALLOWED_MIMES, true ) ) {
			return new \WP_Error( 'zl_invalid_mime', __( 'Only JPEG, PNG, and WebP images can be translated.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$uploads      = wp_upload_dir();
		$basedir      = (string) ( $uploads['basedir'] ?? '' );
		$basedir_real = '' !== $basedir ? realpath( $basedir ) : false;
		if ( ! empty( $uploads['error'] ) || false === $basedir_real ) {
			return new \WP_Error( 'zl_upload_dir_error', __( 'Uploads directory is unavailable.', 'zero-lingua' ), array( 'status' => 500 ) );
		}
		$raw_file = function_exists( 'get_attached_file' ) ? (string) get_attached_file( $att_id, true ) : '';
		if ( '' === $raw_file || str_contains( $raw_file, "\0" ) || 1 === preg_match( '#(?:^|[/\\\\])\.\.(?:[/\\\\]|$)#', $raw_file ) ) {
			return new \WP_Error( 'zl_invalid_path', __( 'Image path must stay inside the uploads directory.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$file_real   = realpath( $raw_file );
		$base_prefix = rtrim( str_replace( '\\', '/', $basedir_real ), '/' ) . '/';
		$file_norm   = false !== $file_real ? str_replace( '\\', '/', $file_real ) : '';
		if ( '' === $file_norm || ! str_starts_with( $file_norm, $base_prefix ) || ! is_file( $file_real ) || ! is_readable( $file_real ) ) {
			return new \WP_Error( 'zl_invalid_path', __( 'Image path must stay inside the uploads directory.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$size = filesize( $file_real );
		if ( false === $size || $size <= 0 ) {
			return new \WP_Error( 'zl_empty_image', __( 'Source image file is empty.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		if ( $size > self::MAX_BYTES ) {
			return new \WP_Error( 'zl_image_too_large', __( 'Source image exceeds the 10 MB limit.', 'zero-lingua' ), array( 'status' => 413 ) );
		}
		$bytes = file_get_contents( $file_real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_string( $bytes ) || '' === $bytes ) {
			return new \WP_Error( 'zl_read_failed', __( 'Could not read source image.', 'zero-lingua' ), array( 'status' => 500 ) );
		}
		$actual_mime = AiClient::sniffImageMime( $bytes ) ?? '';
		if ( '' === $actual_mime ) {
			return new \WP_Error( 'zl_invalid_mime', __( 'Image file contents are not a valid JPEG, PNG, or WebP.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		return array(
			'post'         => $post,
			'file_real'    => $file_real,
			'basedir_real' => $basedir_real,
			'uploads'      => $uploads,
			'bytes'        => $bytes,
			'mime'         => $actual_mime,
		);
	}

	/**
	 * Write generated image into uploads (`<slug>-<lang>.<ext>`), insert attachment, and read metadata.
	 *
	 * @param array<string,mixed>                     $uploads
	 * @param array{bytes:string,mime:string,model:string} $generated
	 * @return array{attachmentId:int,url:string,width:int,height:int,alt:string}|\WP_Error
	 */
	private function saveVariantAttachment( int $source_id, \WP_Post $source_post, string $source_file, array $uploads, string $basedir_real, string $lang, array $generated, MediaLibrary $media ) {
		$raw_path   = $uploads['path'] ?? '';
		$target_dir = rtrim( is_scalar( $raw_path ) ? (string) $raw_path : '', '/\\' );
		if ( '' === $target_dir ) {
			$target_dir = $basedir_real;
		}
		if ( ! is_dir( $target_dir ) && function_exists( 'wp_mkdir_p' ) ) {
			wp_mkdir_p( $target_dir );
		}
		$target_real = realpath( $target_dir );
		$base_norm   = rtrim( str_replace( '\\', '/', $basedir_real ), '/' );
		$target_norm = false !== $target_real ? rtrim( str_replace( '\\', '/', $target_real ), '/' ) : '';
		if ( false === $target_real || '' === $target_norm || ( $target_norm !== $base_norm && ! str_starts_with( $target_norm, $base_norm . '/' ) ) ) {
			return new \WP_Error( 'zl_upload_dir_error', __( 'Invalid target uploads directory.', 'zero-lingua' ), array( 'status' => 500 ) );
		}

		if ( function_exists( 'getimagesizefromstring' ) ) {
			$dims = @getimagesizefromstring( $generated['bytes'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! is_array( $dims ) || (int) ( $dims[0] ?? 0 ) <= 0 || (int) ( $dims[1] ?? 0 ) <= 0 || ( (int) $dims[0] * (int) $dims[1] ) > 25000000 ) {
				return new \WP_Error( 'zl_invalid_image_dims', __( 'Image file contents are not a valid JPEG, PNG, or WebP.', 'zero-lingua' ), array( 'status' => 400 ) );
			}
		}
		$slug      = self::cleanSlug( pathinfo( $source_file, PATHINFO_FILENAME ) );
		$ext       = match ( $generated['mime'] ) {
			'image/jpeg' => 'jpg',
			'image/webp' => 'webp',
			default      => 'png',
		};
		$filename  = self::uniqueFilename( $target_real, "{$slug}-{$lang}.{$ext}" );
		$dest_path = rtrim( $target_real, '/\\' ) . '/' . $filename;
		$written   = file_put_contents( $dest_path, $generated['bytes'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === $written ) {
			return new \WP_Error( 'zl_write_failed', __( 'Could not write translated image file.', 'zero-lingua' ), array( 'status' => 500 ) );
		}

		$raw_url    = ( is_string( $uploads['url'] ?? null ) && '' !== $uploads['url'] )
			? $uploads['url']
			: ( is_string( $uploads['baseurl'] ?? null ) ? $uploads['baseurl'] : '' );
		$url_dir    = rtrim( $raw_url, '/' );
		$dest_url   = $url_dir . '/' . rawurlencode( $filename );
		$orig_title = trim( $source_post->post_title );
		$title      = '' !== $orig_title ? $orig_title . ' (' . strtoupper( $lang ) . ')' : "{$slug}-{$lang}";
		$parent_id  = property_exists( $source_post, 'post_parent' ) ? (int) $source_post->post_parent : 0;
		$new_id     = wp_insert_attachment(
			array(
				'guid'           => $dest_url,
				'post_mime_type' => $generated['mime'],
				'post_title'     => sanitize_text_field( $title ),
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			$dest_path,
			$parent_id,
			true
		);
		if ( is_wp_error( $new_id ) ) {
			if ( is_file( $dest_path ) ) {
				unlink( $dest_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
			return $new_id;
		}
		$new_id = (int) $new_id;

		if ( ! function_exists( 'wp_generate_attachment_metadata' ) && is_file( ABSPATH . 'wp-admin/includes/image.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		if ( function_exists( 'wp_generate_attachment_metadata' ) && function_exists( 'wp_update_attachment_metadata' ) ) {
			$att_meta = wp_generate_attachment_metadata( $new_id, $dest_path );
			if ( is_array( $att_meta ) ) {
				wp_update_attachment_metadata( $new_id, $att_meta );
			}
		}

		$src_alt = $media->altFor( $source_id );
		if ( '' !== $src_alt && function_exists( 'update_post_meta' ) ) {
			$alt_unit = $this->extractor->unit( $src_alt );
			$served   = null !== $alt_unit ? $this->tm->reader()->served( (string) $alt_unit['hash'], $lang ) : null;
			$tr_alt   = null !== $alt_unit && null !== $served && '' !== $served ? ( new \ZeroLingua\Translate\Hasher() )->reinject( $served, $alt_unit['placeholders'] ) : '';
			update_post_meta( $new_id, '_wp_attachment_image_alt', '' !== $tr_alt ? $tr_alt : $src_alt );
		}

		$final_url = $media->urlFor( $new_id );
		if ( '' === $final_url ) {
			$final_url = $dest_url;
		}
		$meta_map = $media->metaFor( array( $new_id ) );
		$width    = (int) ( $meta_map[ $new_id ]['width'] ?? 0 );
		$height   = (int) ( $meta_map[ $new_id ]['height'] ?? 0 );
		if ( ( 0 === $width || 0 === $height ) && function_exists( 'getimagesizefromstring' ) ) {
			$dims = @getimagesizefromstring( $generated['bytes'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( is_array( $dims ) ) {
				$width  = (int) ( $dims[0] ?? 0 );
				$height = (int) ( $dims[1] ?? 0 );
			}
		}

		return array(
			'attachmentId' => $new_id,
			'url'          => $final_url,
			'width'        => $width,
			'height'       => $height,
			'alt'          => $media->altFor( $new_id ),
		);
	}

	private function glossaryHint( string $lang ): string {
		$glossary = $this->glossary ?? new Glossary();
		$parts    = array();
		$keep     = array_slice( $glossary->doNotTranslate(), 0, 30 );
		if ( array() !== $keep ) {
			$parts[] = 'Keep verbatim (do not translate): ' . implode( ', ', $keep ) . '.';
		}
		$pref = array_slice( $glossary->preferred( $lang ), 0, 30, true );
		if ( array() !== $pref ) {
			$pairs = array();
			foreach ( $pref as $src => $forms ) {
				$pairs[] = $src . ' -> ' . implode( ' / ', $forms );
			}
			$parts[] = 'Preferred translations: ' . implode( '; ', $pairs ) . '.';
		}
		return implode( ' ', $parts );
	}

	private static function cleanSlug( string $raw ): string {
		$slug = strtolower( (string) preg_replace( '/[^a-zA-Z0-9_-]+/', '-', $raw ) );
		$slug = trim( (string) preg_replace( '/-+/', '-', $slug ), '-_' );
		return '' !== $slug ? substr( $slug, 0, 80 ) : 'image';
	}

	private static function uniqueFilename( string $dir, string $filename ): string {
		if ( function_exists( 'wp_unique_filename' ) ) {
			return wp_unique_filename( $dir, $filename );
		}
		$stem = pathinfo( $filename, PATHINFO_FILENAME );
		$ext  = pathinfo( $filename, PATHINFO_EXTENSION );
		$cand = $filename;
		$n    = 1;
		while ( is_file( rtrim( $dir, '/\\' ) . '/' . $cand ) ) {
			++$n;
			$cand = "{$stem}-{$n}.{$ext}";
		}
		return $cand;
	}
}
