<?php
/**
 * Host content adapter for the portable Translate core (block parsing + post body reads).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

interface ContentAdapter {

	/**
	 * Parse block markup into a block tree.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function parseBlocks( string $content ): array;

	/**
	 * Return the raw body markup of a referenced post, or null if absent/empty.
	 */
	public function postContent( int $post_id ): ?string;
}
