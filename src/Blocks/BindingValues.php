<?php
/**
 * Custom-field values bound to a core block (Block Bindings, WP 6.5+): the saved markup is empty and the value
 * resolves inside WP_Block::render(), after the block pipeline, so it would serve in the source language.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Blocks;

use ZeroLingua\Frontend\DynamicFields;

final class BindingValues {

	/** Attribute → whether the sink escapes (so the translation must arrive plain). */
	public const ATTRIBUTES = array(
		'content' => false,
		'text'    => false,
		'alt'     => true,
		'title'   => true,
	);

	/** The one source whose values are custom fields. Pattern overrides are template text, not fields. */
	public const SOURCE = 'core/post-meta';

	public function __construct( private readonly DynamicFields $fields ) {}

	/** Serving side. The hook only fires for a block that carries bindings: inert elsewhere. */
	public function registerApplier(): void {
		add_filter( 'block_bindings_source_value', array( $this, 'sourceValue' ), 20, 5 );
	}

	/**
	 * @param mixed  $value
	 * @param mixed  $name
	 * @param mixed  $args
	 * @param mixed  $block_instance
	 * @param mixed  $attribute_name
	 * @return mixed
	 */
	public function sourceValue( $value, $name, $args, $block_instance, $attribute_name ) {
		if ( ! self::accepts( $name, $attribute_name, $value ) || ! is_string( $value ) || ! is_string( $attribute_name ) ) {
			return $value;
		}
		$context = is_object( $block_instance ) && isset( $block_instance->context ) && is_array( $block_instance->context ) ? $block_instance->context : array();
		$post_id = (int) ( $context['postId'] ?? 0 );
		$leaf    = is_array( $args ) && isset( $args['key'] ) && is_string( $args['key'] ) ? $args['key'] : '';
		return $this->fields->serveValue( $value, 'meta', $leaf, 'post', $post_id, (bool) ( self::ATTRIBUTES[ $attribute_name ] ?? false ) );
	}

	/**
	 * Pure: which (source, attribute, value) triples are ours. Kept separate
	 * from the filter callback so the routing is testable without WordPress.
	 *
	 * @param mixed $source
	 * @param mixed $attribute
	 * @param mixed $value
	 */
	public static function accepts( $source, $attribute, $value ): bool {
		return self::SOURCE === $source
			&& is_string( $attribute ) && array_key_exists( $attribute, self::ATTRIBUTES )
			&& is_string( $value ) && '' !== trim( $value );
	}
}
