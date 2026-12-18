<?php
/**
 * Translates post titles on the frontend (display + document <title>).
 * Titles are ordinary translatable strings in the same TM.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Render;

use ZeroLingua\Lang\Context;
use ZeroLingua\Translate\Resolver;

final class TitleTranslator {

	public function __construct(
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	/**
	 * Priority 5, BEFORE core's wptexturize/convert_chars/trim at 10: we translate the RAW
	 * title (the hash the collector stored, ` & ` not ` &#038; `), and core then texturizes
	 * our output in the displayed language.
	 */
	public function register(): void {
		add_filter( 'the_title', array( $this, 'title' ), 5, 2 );
		add_filter( 'single_post_title', array( $this, 'title' ), 5, 2 );
		add_filter( 'document_title_parts', array( $this, 'documentTitle' ) );
		// THE BELT for the one core writer that persists `the_title` — see
		// restoreMenuItemTitle().
		add_filter( 'wp_insert_post_data', array( $this, 'restoreMenuItemTitle' ), 10, 2 );
	}

	/**
	 * The belt: an inheriting menu item is never saved with its page title's TRANSLATION (core fills its `title`
	 * via `the_title`, and REST/wp_update_nav_menu_item() write it back; tests/weak-gate-write-back-check.php).
	 *
	 * @param mixed $data    Slashed post row about to be written.
	 * @param mixed $postarr The sanitized arguments, `ID` included on an update.
	 * @return mixed
	 */
	public function restoreMenuItemTitle( $data, $postarr = array() ) {
		if ( ! is_array( $data ) || 'nav_menu_item' !== ( $data['post_type'] ?? '' ) || ! is_string( $data['post_title'] ?? null ) || ! $this->context->translating() ) {
			return $data;
		}
		$item_id = is_array( $postarr ) ? (int) ( $postarr['ID'] ?? 0 ) : 0;
		if ( $item_id <= 0 || 'post_type' !== get_post_meta( $item_id, '_menu_item_type', true ) ) {
			return $data;
		}
		$raw_obj_id = get_post_meta( $item_id, '_menu_item_object_id', true );
		$object     = get_post( is_numeric( $raw_obj_id ) ? (int) $raw_obj_id : 0 );
		if ( ! $object instanceof \WP_Post || '' === $object->post_title ) {
			return $data;
		}
		$served = (string) apply_filters( 'the_title', $object->post_title, $object->ID ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, re-asked exactly as wp_setup_nav_menu_item() asks it.
		$source = (string) $this->context->atSource( static fn() => apply_filters( 'the_title', $object->post_title, $object->ID ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- as above, at source.
		if ( $served === $source ) {
			return $data;
		}
		$as_written = static function ( string $title ) use ( $item_id ): string {
			$san = sanitize_post_field( 'post_title', wp_slash( $title ), $item_id, 'db' );
			return is_scalar( $san ) ? (string) $san : '';
		};
		if ( wp_unslash( $data['post_title'] ) === wp_unslash( $as_written( $served ) ) ) {
			$data['post_title'] = $as_written( $source );
		}
		return $data;
	}

	/**
	 * The title, translated — or, when translating it throws, the title as it came
	 * (SourceOnFailure).
	 *
	 * @param string $title
	 * @param mixed  $post
	 * @return string
	 */
	public function title( $title, $post = 0 ) {
		if ( ! $this->context->translating() || ! is_string( $title ) || '' === $title ) {
			return $title;
		}
		$id   = $post instanceof \WP_Post ? (int) $post->ID : ( is_numeric( $post ) ? (int) $post : 0 );
		$slot = $id > 0 ? 'post:' . $id . ':title' : null;
		try {
			return $this->resolver->translateText( $title, $this->context->code(), false, false, $slot ) ?? $title;
		} catch ( \Throwable $e ) {
			SourceOnFailure::log( 'title', $e );
			return $title;
		}
	}

	/**
	 * @param array<string,string> $parts
	 * @return array<string,string>
	 */
	public function documentTitle( $parts ) {
		if ( is_array( $parts ) && ! empty( $parts['title'] ) ) {
			$id             = function_exists( 'is_singular' ) && is_singular() ? (int) get_queried_object_id() : 0;
			$parts['title'] = $this->title( (string) $parts['title'], $id );
		}
		return $parts;
	}
}
