<?php
/**
 * Pure-PHP fallback ContentAdapter for running Translate\Extractor outside WordPress.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

final class PlainContentAdapter implements ContentAdapter {

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function parseBlocks( string $content ): array {
		if ( '' === trim( $content ) ) {
			return array();
		}
		return array(
			array(
				'blockName'    => '',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => $content,
				'innerContent' => array( $content ),
			),
		);
	}

	public function postContent( int $post_id ): ?string {
		unset( $post_id );
		return null;
	}
}
