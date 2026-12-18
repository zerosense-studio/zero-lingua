<?php
/**
 * Records string → post membership on every post save, and clears it on trash / delete.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Core\PostWalk;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Store\TranslationMemory;

final class MembershipCollector {

	/** Post statuses whose strings count as "live in a post" (and whose loops Admin\LoopShown measures). */
	public const LIVE = array( 'publish', 'draft', 'pending', 'private', 'future' );

	private bool $rebuilding = false;

	/**
	 * `$tm` is the instance whose owners memo every write here clears
	 * (TranslationMemory::owningPostIds()) — the shared one, or the clearing is a no-op.
	 */
	public function __construct(
		private readonly StringMembership $membership,
		private readonly Status $status,
		private readonly TranslationMemory $tm
	) {}

	public function register(): void {
		// save_post reaches onSave() through Core\PostSaved, in its order.
		add_action( 'wp_trash_post', array( $this, 'onRemove' ) );
		add_action( 'before_delete_post', array( $this, 'onRemove' ) );
		// An attachment is deleted without `before_delete_post` (wp_delete_attachment()
		// fires `delete_attachment`); forgetting is cheap and idempotent.
		add_action( 'delete_attachment', array( $this, 'onRemove' ) );
	}

	/**
	 * What the post owns is re-read here, never recalled: the Status::postHashes() memo is dropped
	 * first, since two saves of one post in one request are ordinary (Woo variations, importers,
	 * `wp post update` loops) and replacePost() would write the old set. Here, so every caller
	 * (onStamped() too, PLAN-DEUDA D71) gets it; before the status gate, since a trashed post's memo is stale too.
	 *
	 * @param mixed $post
	 */
	public function onSave( int $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$this->status->forgetPost( $post_id );
		if ( ! in_array( $post->post_status, self::LIVE, true ) ) {
			$this->onRemove( $post_id );
			return;
		}
		$hashes = $this->postHashSet( $post_id );
		// A set that is already the stored one is not written (replacePost()), and then
		// nothing the owners memo holds has moved either.
		if ( $this->membership->replacePost( $post_id, $hashes, $moved ) ) {
			$this->tm->ownership()->forgetOwners( $hashes, $post_id );
			// A text the save changed keeps serving its old translation until its own is approved.
			( new PreviousText( $this->tm ) )->carry( $moved[0], $moved[1], $post_id );
		}
		if ( ! $this->rebuilding ) {
			\ZeroLingua\Search\FulltextIndex::markPostDirty( $post_id );
		}
		// And after, so a process saving posts in a loop (recollect drain, rebuildAll(), an
		// importer) does not hold every post's parsed units until it exits.
		$this->status->forgetPost( $post_id );
	}

	/**
	 * The post types the backfill builds membership for: every public type, every non-core type a person edits in
	 * wp-admin (`show_ui`, L25007) minus NOT_CONTENT, plus component, template and template part.
	 *
	 * @return string[]
	 */
	public static function postTypes(): array {
		$edited = array_diff( array_values( get_post_types( array( '_builtin' => false, 'show_ui' => true ) ) ), self::NOT_CONTENT );
		return array_values( array_unique( array_merge( array_values( get_post_types( array( 'public' => true ) ) ), $edited, array( 'wp_block', 'wp_template', 'wp_template_part' ) ) ) );
	}

	/**
	 * Types a person sees in wp-admin that are not content (Marco, 03-10): WooCommerce's
	 * orders, refunds, HPOS placeholders and coupons (class-wc-post-types.php,
	 * DataSynchronizer::PLACEHOLDER_ORDER_POST_TYPE), ACF's definitions (local-fields.php),
	 * Contact Form 7's and WPForms' forms. WS Form and Gravity Forms register none.
	 */
	private const NOT_CONTENT = array( 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_coupon', 'acf-field-group', 'acf-field', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page', 'wpcf7_contact_form', 'wpforms' );

	/**
	 * A render changed the post's field stamp (DynamicFields::stampedOnRender): the save's own path, over a Status
	 * that forgets what it memoised for the post earlier in the request — before the stamp moved (PLAN-DEUDA D71).
	 */
	public function onStamped( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$this->onSave( $post_id, $post );
	}

	/** @param int $post_id */
	public function onRemove( $post_id ): void {
		$this->membership->forget( (int) $post_id );
		$this->tm->ownership()->forgetOwners( array(), (int) $post_id );
		if ( ! $this->rebuilding ) {
			\ZeroLingua\Search\FulltextIndex::onDeletedPost( (int) $post_id );
		}
	}

	/**
	 * Rebuild membership for every existing post (the Upgrader's backfill). Every post goes through
	 * onSave(), status gate included, so the backfill writes exactly what the live writer would; an
	 * attachment (`inherit`) owns nothing and any pairs it holds are forgotten.
	 */
	public function rebuildAll(): void {
		$ids = get_posts(
			array(
				'post_type'        => self::postTypes(),
				'post_status'      => 'any',
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		$this->rebuilding = true;
		try {
			foreach ( $ids as $id ) {
				$post = get_post( (int) $id );
				if ( $post ) {
					$this->onSave( (int) $id, $post );
				}
				PostWalk::release( (int) $id );
			}
		} finally {
			$this->rebuilding = false;
		}
		\ZeroLingua\Search\FulltextIndex::onPurgeEverything();
	}

	/**
	 * A post's complete contributing hash set: exactly Status::postHashes(), so membership, panel,
	 * completeness and AI batching never disagree about what belongs to a post.
	 *
	 * @return string[]
	 */
	private function postHashSet( int $post_id ): array {
		return $this->status->postHashes( $post_id );
	}
}
