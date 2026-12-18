<?php
/**
 * Source collector: on every post save, register the post's translatable source strings into the TM so they
 * appear for translation.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Elementor\Documents as ElementorDocuments;
use ZeroLingua\Frontend\WooAttributes;
use ZeroLingua\Store\Producer;

final class Collector {

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm
	) {}

	public function register(): void {
		// save_post reaches onSave() through Core\PostSaved, in its order.
		// AN ATTACHMENT NEVER REACHES `save_post`: wp_insert_post() fires
		// `add_attachment` / `edit_attachment` for it and returns first. So the live
		// path listens there, and collects exactly what onSave() collects for an
		// attachment's title and caption when the backfill or the re-collect pass walks it.
		add_action( 'add_attachment', array( $this, 'onAttachment' ) );
		add_action( 'edit_attachment', array( $this, 'onAttachment' ) );
	}

	/**
	 * The live path for an attachment: its title and its caption, site-global, the
	 * moment it is uploaded or edited — see collectAttachment().
	 *
	 * @param int $post_id
	 */
	public function onAttachment( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
			return;
		}
		if ( 'trash' === $post->post_status || 'auto-draft' === $post->post_status ) {
			return;
		}
		$this->collectAttachment( $post );
	}

	/**
	 * An attachment's title and caption are site-global, like its alt (Producer::MEDIA, L16429, L23058): no page
	 * owns an image, and as a post row it would be born a tombstone.
	 */
	private function collectAttachment( \WP_Post $post ): void {
		foreach ( array( (string) $post->post_title, (string) $post->post_excerpt ) as $text ) {
			$unit = '' === $text ? null : $this->extractor->unit( $text );
			if ( null !== $unit ) {
				$this->tm->sources()->upsertSource( (string) $unit['hash'], (string) $unit['skeleton'], true, Producer::MEDIA );
			}
		}
	}

	/**
	 * A save without a post is not a save of ours: wp_insert_post() can hand null to these hooks,
	 * so the post is untyped and anything else returns (tests/unit/PostHookNullPostTest.php).
	 *
	 * @param mixed $post
	 */
	public function onSave( int $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		// auto-draft: WP inserts new posts titled "Auto Draft" — junk for the TM.
		if ( 'trash' === $post->post_status || 'auto-draft' === $post->post_status ) {
			return;
		}

		// Single source per post: a Bricks `post_content` copy is not collected
		// (Bricks\Documents::rendersInsteadOfBlocks()), nor a definition's configuration
		// body; mirrored in Status::ownHashes() (Translate\AdminLabels).
		$units = BricksDocuments::rendersInsteadOfBlocks( $post_id ) || ( defined( 'ELEMENTOR_VERSION' ) && ElementorDocuments::rendersInsteadOfBlocks( $post_id ) ) || AdminLabels::bodyIsConfiguration( $post )
			? array()
			: $this->extractor->collectBody( (string) $post->post_content, (string) $post->post_type );

		if ( 'wp_block' === $post->post_type ) {
			foreach ( $this->extractor->defaultUnits( $post_id ) as $hash => $unit ) {
				$units[ $hash ] = $unit;
			}
		} elseif ( 'attachment' === $post->post_type ) {
			// Title and caption: site-global, never a POST row — see collectAttachment().
			$this->collectAttachment( $post );
		} elseif ( ! AdminLabels::titleIsAdminLabel( $post ) ) {
			// Post/page title is a translatable string (powers <title> + slugs) —
			// unless the post is a DEFINITION or a CONTAINER (an ACF field, a Pods
			// pod, a coupon, a Bricks template), whose title is an administration
			// label that renders nowhere. See Translate\AdminLabels.
			$title_unit = $this->extractor->unit( (string) $post->post_title );
			if ( $title_unit ) {
				$units[ $title_unit['hash'] ] = array( 'skeleton' => $title_unit['skeleton'] );
			}
		}

		// The excerpt, one unit whole (as DynamicFields serves {post_excerpt}); mirrored in
		// Status::ownHashes(). Not for an admin description (ClassicContent says which), nor an
		// attachment's: its excerpt is the caption, the MEDIA row collectAttachment() writes.
		$excerpt_unit = 'attachment' !== $post->post_type && ClassicContent::excerptIsContent( $post ) ? $this->extractor->unit( (string) $post->post_excerpt ) : null;
		if ( $excerpt_unit ) {
			$units[ $excerpt_unit['hash'] ] = array( 'skeleton' => $excerpt_unit['skeleton'] );
		}

		// Featured image (_thumbnail_id) as a canonical URL unit (url=true, machine). Mirrored in Status::ownHashes().
		if ( 'attachment' !== $post->post_type && ! AdminLabels::bodyIsConfiguration( $post ) && function_exists( 'get_post_thumbnail_id' ) ) {
			$thumb_id = MetaReadGate::readingSource( static fn(): int => (int) get_post_thumbnail_id( $post_id ) );
			if ( $thumb_id > 0 ) {
				$thumb_url  = ( new MediaLibrary() )->urlFor( $thumb_id );
				$thumb_unit = '' !== $thumb_url ? $this->extractor->unit( $thumb_url, true ) : null;
				if ( $thumb_unit ) {
					$units[ $thumb_unit['hash'] ] = array( 'skeleton' => $thumb_unit['skeleton'] );
				}
			}
		}

		// A product's CUSTOM attributes (name and values, `_product_attributes`):
		// the `_` prefix keeps them out of the generic meta sweep, so they enter
		// here, from the stored meta. Mirrored in Status::ownHashes().
		foreach ( WooAttributes::productUnits( $post, $this->extractor ) as $hash => $unit ) {
			$units[ $hash ] = $unit;
		}

		// A row that already holds what the upsert would write is not written again: saves repeat
		// (block editor twice, Woo on every stock change). One fresh read per 500 units
		// (sourceRowHolds()); a deleted row still comes back on the next save. What it learned is
		// forgotten after the loop, since a re-collect drain saves every post in one process.
		$hashes = array_map( 'strval', array_keys( $units ) );
		$this->tm->sources()->unprimeSourceRows( $hashes );
		$this->tm->sources()->primeSourceRows( $hashes );
		foreach ( $units as $hash => $unit ) {
			if ( ! $this->tm->sources()->sourceRowHolds( (string) $hash, (string) $unit['skeleton'], false, Producer::POST ) ) {
				$this->tm->sources()->upsertSource( $hash, $unit['skeleton'], false, Producer::POST );
			}
		}
		$this->tm->sources()->unprimeSourceRows( $hashes );
	}
}
