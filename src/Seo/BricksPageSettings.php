<?php
/**
 * Bricks' page settings (`_bricks_page_settings`) as an SEO surface: Bricks prints title, description and Open
 * Graph straight from that array, with no filter in between.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Lang\Context;
use ZeroLingua\Translate\MetaReadGate;
use ZeroLingua\Translate\Resolver;

final class BricksPageSettings {

	/** The descriptor's name — the owner label, and what activeSeoPlugin() answers. */
	public const NAME = 'Bricks';

	/** `BRICKS_DB_PAGE_SETTINGS`, spelled here because the constant is the theme's. */
	public const KEY = '_bricks_page_settings';

	/**
	 * The strings in the array, each with the SEO role it fills — the five keys Bricks' Frontend prints as text,
	 * and no other.
	 *
	 * @var array<string,string>
	 */
	public const FIELDS = array(
		'documentTitle'      => 'title',
		'metaDescription'    => 'description',
		'metaKeywords'       => 'keywords',
		'sharingTitle'       => 'sharing-title',
		'sharingDescription' => 'sharing-description',
	);

	public function __construct(
		private readonly MetaCollector $collector,
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	/** Does Bricks print SEO tags here? Read from the options (`template`), not BRICKS_VERSION, which does not exist yet at our boot. */
	public static function serves(): bool {
		if ( 'bricks' !== get_option( 'template' ) ) {
			return false;
		}
		$global = get_option( 'bricks_global_settings' );
		return ! ( is_array( $global ) && ! empty( $global['disableSeo'] ) );
	}

	/**
	 * The stored strings of one post, each carrying its role — the descriptor's reader, so the collector never
	 * learns this array's shape by name.
	 *
	 * @return array<int,array{role:string,value:string}>
	 */
	public static function stored( int $post_id ): array {
		$settings = get_post_meta( $post_id, self::KEY, true );
		if ( ! is_array( $settings ) ) {
			return array();
		}
		$out = array();
		foreach ( self::FIELDS as $field => $role ) {
			$value = $settings[ $field ] ?? null;
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$out[] = array( 'role' => $role, 'value' => $value );
			}
		}
		return $out;
	}

	/**
	 * Bricks' per-post robots: a LIST of words (`['noindex', 'nofollow']`) it joins
	 * with `', '` into one `<meta name="robots">`. Noindex is one of the words.
	 */
	public static function isNoindex( int $post_id ): bool {
		$settings = get_post_meta( $post_id, self::KEY, true );
		return is_array( $settings ) && in_array( 'noindex', (array) ( $settings['metaRobots'] ?? array() ), true );
	}

	/**
	 * Collecting side, always on. On the meta write (add and update), not `save_post`: a
	 * builder save that only touched page settings never reaches wp_update_post().
	 */
	public function registerCollector(): void {
		// THE FLOOR (Bricks\Documents::MIN_VERSION), like every other surface of
		// the Bricks lane: under it this settings-only trigger collects nothing
		// that anything downstream would serve. The ordinary `save_post` road
		// through MetaCollector is untouched and still reads this key for EVERY
		// descriptor, so an old-Bricks site keeps whatever rows it had.
		if ( ! BricksDocuments::active() ) {
			return;
		}
		add_action( 'added_post_meta', array( $this, 'onMetaWrite' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'onMetaWrite' ), 10, 3 );
	}

	/**
	 * @param mixed $meta_id
	 * @param mixed $object_id
	 * @param mixed $meta_key
	 */
	public function onMetaWrite( $meta_id, $object_id, $meta_key ): void {
		if ( self::KEY !== $meta_key ) {
			return;
		}
		$post_id = is_numeric( $object_id ) ? (int) $object_id : 0;
		$post    = get_post( $post_id );
		if ( $post instanceof \WP_Post ) {
			// The whole post's SEO set, not just this row: onSave() is the one
			// collector for SEO meta, its upsert is idempotent, and re-reading the
			// other descriptors' keys costs nothing a settings save should mind.
			$this->collector->onSave( $post_id, $post );
		}
	}

	/**
	 * Serving side, inside the dormancy gate, hooked only when Bricks is the active descriptor
	 * (the same branch as MetaApplier, so «served» in the panel is what this rewrites).
	 * `is_admin()` is the performance skip; the safety gate is MetaReadGate::isFrontendRead().
	 */
	public function registerApplier(): void {
		if ( is_admin() || SeoPlugin::active()?->name !== self::NAME || ! BricksDocuments::active() ) {
			return;
		}
		add_filter( 'get_post_metadata', array( $this, 'filter' ), 10, 3 );
	}

	/**
	 * Returns `array( $settings )`, never the bare array: get_metadata_raw() takes `[0]` under `$single`, which
	 * would hand Bricks the first field as the whole settings.
	 *
	 * @param mixed $value     Null until some filter short-circuits the read.
	 * @param mixed $object_id The post whose settings are being read.
	 * @param mixed $meta_key  Empty string when every key is read at once.
	 * @return mixed Null to let WordPress answer, or a one-element array.
	 */
	public function filter( $value, $object_id, $meta_key ) {
		if ( self::KEY !== $meta_key ) {
			return $value;
		}
		// Someone else already answered this read; do not fight them. And never
		// answer our own raw read — see MetaReadGate for why the latch is one flag.
		if ( null !== $value || MetaReadGate::readingSourceNow() ) {
			return $value;
		}
		if ( ! MetaReadGate::isFrontendRead() || $this->context->isDefault() ) {
			return $value;
		}
		$post_id = is_numeric( $object_id ) ? (int) $object_id : 0;
		$stored  = MetaReadGate::readingSource(
			static fn(): mixed => get_post_meta( $post_id, self::KEY, true )
		);
		if ( ! is_array( $stored ) ) {
			return $value;
		}
		$lang    = $this->context->code();
		$changed = false;
		foreach ( array_keys( self::FIELDS ) as $field ) {
			$source = $stored[ $field ] ?? null;
			if ( ! is_string( $source ) || '' === $source ) {
				continue;
			}
			// `plain`: Bricks escapes what it prints, so the translation must be text, not
			// HTML-encoded. `{dynamic_data}` tags travel as placeholders; Bricks expands them
			// afterwards from our string.
			$translated = $this->resolver->translateText( $source, $lang, false, false, null, true );
			if ( null !== $translated && $translated !== $source ) {
				$stored[ $field ] = $translated;
				$changed          = true;
			}
		}
		return $changed ? array( $stored ) : $value;
	}
}
