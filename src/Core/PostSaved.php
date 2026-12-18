<?php
/**
 * What saving a post does, once, in one order.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

/**
 * THE ONE LIST of what a post's content writes when it is saved, run in this order by every path that collects
 * a post: `save_post`, the re-collect pass and WooCommerce's late «product saved» hooks.
 */
final class PostSaved {

	/** A save from WordPress (`save_post`). */
	public const SAVE = 'save';

	/** The re-collect pass: never a visitor's request, so it asks no capability. */
	public const PASS = 'pass';

	/** WooCommerce's own «product saved», after `save_post`: it writes attribute meta late. */
	public const WOO = 'woo';

	/**
	 * @param array<string,callable(\WP_Post,string):void> $steps name => step, in run order
	 */
	public function __construct( private readonly array $steps ) {}

	public function register(): void {
		add_action( 'save_post', array( $this, 'onSave' ), PHP_INT_MAX, 2 );
	}

	/** @param mixed $post See Translate\Collector::onSave(): core can hand null, and $post_id is then a stale insert_id. */
	public function onSave( int $post_id, $post ): void {
		if ( $post instanceof \WP_Post ) {
			$this->run( $post, self::SAVE );
		}
	}

	/**
	 * Every step, in order — or only the ones $only names, still in order.
	 *
	 * @param string[]|null $only
	 */
	public function run( \WP_Post $post, string $why, ?array $only = null ): void {
		foreach ( $this->steps as $name => $step ) {
			if ( null === $only || in_array( $name, $only, true ) ) {
				$step( $post, $why );
			}
		}
	}
}
