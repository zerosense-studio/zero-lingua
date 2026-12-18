<?php
/**
 * WordPress implementation of Translate\ContentAdapter.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Render;

use ZeroLingua\Translate\ContentAdapter;

final class WordPressContentAdapter implements ContentAdapter {

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function parseBlocks( string $content ): array {
		if ( ! function_exists( 'parse_blocks' ) ) {
			return array();
		}
		/** @var array<int,array<string,mixed>> $blocks */
		$blocks = parse_blocks( $content );
		return $blocks;
	}

	public function postContent( int $post_id ): ?string {
		if ( ! function_exists( 'get_post' ) ) {
			return null;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || '' === $post->post_content ) {
			return null;
		}
		return $post->post_content;
	}
}
