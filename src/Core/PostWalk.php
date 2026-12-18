<?php
/**
 * What a full-site walk over posts lets go of as it goes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

final class PostWalk {

	/**
	 * A walk is done with this post: drop its row and meta from this process's runtime cache, or the rebuildAll()
	 * walks grow it with the site until memory runs out half-way (and a claimed sweep is not retried).
	 */
	public static function release( int $post_id ): void {
		if ( wp_using_ext_object_cache() ) {
			return;
		}
		wp_cache_delete( $post_id, 'posts' );
		wp_cache_delete( $post_id, 'post_meta' );
	}
}
