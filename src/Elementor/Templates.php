<?php
/**
 * Elementor templates rendered on the current page (`elementor_library`, excluding Kits), so the
 * translation bar (`ZL_PANEL.feTemplates`) and `PrintedPage` can reach Header, Footer, Popup and
 * shortcode-embedded templates from the served page.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Elementor;

final class Templates {

	/** @var array<int,true> template ids seen rendering in this request */
	private static array $rendered = array();

	/** @var array<int,bool> post id => is a published non-kit elementor_library post (memo) */
	private static array $is_template = array();

	/** Record $post_id if it is a published non-kit Elementor template (called on source and target). */
	public static function track( int $post_id ): void {
		if ( $post_id > 0 && self::isTemplate( $post_id ) ) {
			self::$rendered[ $post_id ] = true;
		}
	}

	/**
	 * Every Elementor template rendered so far in this request.
	 *
	 * @return list<int>
	 */
	public static function ids(): array {
		if ( ! Documents::active() ) {
			return array();
		}
		return array_keys( self::$rendered );
	}

	/** True for a published `elementor_library` post that is not a global styles Kit. */
	public static function isTemplate( int $id ): bool {
		if ( $id <= 0 ) {
			return false;
		}
		if ( ! isset( self::$is_template[ $id ] ) ) {
			$post                     = get_post( $id );
			self::$is_template[ $id ] = $post instanceof \WP_Post
				&& Documents::TEMPLATE_POST_TYPE === $post->post_type
				&& 'publish' === $post->post_status
				&& ! Documents::isKit( $id );
		}
		return self::$is_template[ $id ];
	}

	/** For checks and tests: forget what this process has seen. */
	public static function reset(): void {
		self::$rendered    = array();
		self::$is_template = array();
	}
}
