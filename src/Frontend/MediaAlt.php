<?php
/**
 * The Media Library alt text, translated at `get_post_metadata`, the one seam every reader goes through
 * (Etch's three reads and core's), with Translate\MetaReadGate's latch and writer gate.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Lang\Context;
use ZeroLingua\Render\RenderAdapter;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\MetaReadGate;
use ZeroLingua\Translate\Resolver;

final class MediaAlt {

	/** The media-library alt key. */
	public const KEY = '_wp_attachment_image_alt';

	/** The featured-image attachment-id meta key. */
	public const THUMB_KEY = '_thumbnail_id';

	/**
	 * The alts this source render met, hash => skeleton, written in ONE ask at shutdown
	 * rather than one `unstamped()` SELECT per read.
	 *
	 * @var array<string,string>
	 */
	private array $pending = array();

	private ?MediaLibrary $media;

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context,
		// For primeLoopImages(); null (unit tests) reads each alt on its own.
		private readonly ?RenderAdapter $render = null,
		?MediaLibrary $media = null
	) {
		$this->media = $media;
	}

	private function media(): MediaLibrary {
		return $this->media ??= new MediaLibrary();
	}

	/**
	 * Not hooked in wp-admin for PERFORMANCE (admin reads this key constantly); safety is
	 * isFrontendRead(), re-asked on every call. A page's own admin-ajax call is not
	 * wp-admin (Context::adminSide()).
	 */
	public function register(): void {
		if ( $this->context->adminSide() ) {
			return;
		}
		add_filter( 'get_post_metadata', array( $this, 'filter' ), 10, 3 );
		add_filter( 'option_site_logo', array( $this, 'filterSiteLogo' ) );
		add_filter( 'theme_mod_custom_logo', array( $this, 'filterSiteLogo' ) );
	}

	/**
	 * Per-language site logo (`site_logo` option and `custom_logo` theme mod), behind the media gate.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public function filterSiteLogo( $value ) {
		if ( ! $this->context->translating() || ! MetaReadGate::isFrontendRead() || ! $this->tm->gates()->hasMedia( $this->context->code() ) ) {
			return $value;
		}
		$orig_id = is_numeric( $value ) ? (int) $value : 0;
		if ( $orig_id <= 0 ) {
			return $value;
		}
		$target = $this->swappedMediaId( $orig_id );
		return $target > 0 ? $target : $value;
	}

	/**
	 * @param mixed $value     Null until some filter short-circuits the read.
	 * @param mixed $object_id The attachment or post.
	 * @param mixed $meta_key  Empty string when every key is read at once.
	 * @return mixed Null to let WordPress answer, or a one-element array.
	 */
	public function filter( $value, $object_id, $meta_key ) {
		if ( self::KEY !== $meta_key && self::THUMB_KEY !== $meta_key ) {
			return $value;
		}
		if ( null !== $value || MetaReadGate::readingSourceNow() || ! MetaReadGate::isFrontendRead( $this->context ) ) {
			return $value;
		}
		$oid = is_numeric( $object_id ) ? (int) $object_id : 0;
		if ( self::THUMB_KEY === $meta_key ) {
			if ( $this->context->isDefault() || ! $this->tm->gates()->hasMedia( $this->context->code() ) ) {
				return $value;
			}
			$stored  = MetaReadGate::readingSource( static fn(): mixed => get_post_meta( $oid, self::THUMB_KEY, true ) );
			$orig_id = is_numeric( $stored ) ? (int) $stored : 0;
			if ( $orig_id <= 0 ) {
				return $value;
			}
			$this->primeLoopImages( $orig_id, true );
			$target = $this->swappedMediaId( $orig_id );
			return ( $target > 0 && $target !== $orig_id ) ? array( (string) $target ) : $value;
		}
		$stored = MetaReadGate::readingSource( static fn(): mixed => get_post_meta( $oid, self::KEY, true ) );
		if ( ! is_string( $stored ) || '' === trim( $stored ) ) {
			return $value;
		}
		if ( $this->context->isDefault() ) {
			if ( ! $this->context->pageCall() ) {
				$this->collect( $stored );
			}
			return $value;
		}
		$this->primeLoopImages( $oid, false );
		$translated = $this->resolver->translateText( $stored, $this->context->code() );
		return ( null === $translated || $translated === $stored ) ? $value : array( $translated );
	}

	/** Resolve a per-language replacement attachment id for $orig_id, or 0 to keep the original. */
	private function swappedMediaId( int $orig_id ): int {
		$media = $this->media();
		$url   = $media->urlFor( $orig_id );
		if ( '' === $url ) {
			return 0;
		}
		$unit = $this->extractor->unit( $url, true );
		if ( null === $unit || ! isset( $this->tm->gates()->mediaHashes( $this->context->code() )[ (string) $unit['hash'] ] ) ) {
			return 0;
		}
		$swapped = $this->resolver->translateText( $url, $this->context->code(), false, true );
		if ( null === $swapped || $swapped === $url ) {
			return 0;
		}
		$target = $media->idFor( $swapped );
		return $target > 0 ? $target : 0;
	}

	/** The first alt or featured image of a loop primes all of them (RenderAdapter::thumbnailWave()). */
	private function primeLoopImages( int $attachment_id, bool $with_urls = false ): void {
		$ids = null === $this->render ? array() : $this->render->thumbnailWave( $attachment_id );
		if ( array() === $ids ) {
			return;
		}
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, true );
		}
		$media  = $with_urls ? $this->media() : null;
		$urls   = array();
		$values    = MetaReadGate::readingSource(
			static function () use ( $ids, $media, &$urls ): array {
				$values = array();
				foreach ( $ids as $id ) {
					$alt    = get_post_meta( $id, self::KEY, true );
					$cached = wp_cache_get( $id, 'posts' );
					foreach ( array( $alt, is_object( $cached ) ? ( $cached->post_title ?? '' ) : '' ) as $value ) {
						if ( is_string( $value ) && '' !== trim( $value ) ) {
							$values[] = $value;
						}
					}
					if ( null !== $media ) {
						$u = $media->urlFor( $id );
						if ( '' !== $u ) {
							$urls[] = $u;
						}
					}
				}
				return $values;
			}
		);
		$this->resolver->primeTexts( $values, $this->context->code() );
		if ( array() !== $urls ) {
			$this->resolver->primeTexts( $urls, $this->context->code(), true );
		}
	}

	/** Queue this alt to be put in the memory as a source string, once per request. The first alt of the request arms the flush. */
	private function collect( string $stored ): void {
		$unit = $this->extractor->unit( $stored );
		if ( null === $unit ) {
			return;
		}
		if ( array() === $this->pending ) {
			// Priority 0: before core's wp_ob_end_flush_all (1) hands the page to the
			// HTML seam's buffer callback, so the seam already sees these rows.
			add_action( 'shutdown', array( $this, 'flushCollected' ), 0 );
		}
		$this->pending[ (string) $unit['hash'] ] = (string) $unit['skeleton'];
	}

	/**
	 * Write the request's alts: one `unstamped()` for all, an upsert for each not yet
	 * stamped. `unstamped()` rather than «does a row exist», because the write also
	 * sets the is_global latch and ORs the producer into an existing row.
	 */
	public function flushCollected(): void {
		$pending       = $this->pending;
		$this->pending = array();
		if ( array() === $pending ) {
			return;
		}
		foreach ( $this->tm->sources()->unstamped( array_keys( $pending ), Producer::MEDIA ) as $todo ) {
			$this->tm->sources()->upsertSource( $todo, $pending[ $todo ], true, Producer::MEDIA );
		}
	}
}
