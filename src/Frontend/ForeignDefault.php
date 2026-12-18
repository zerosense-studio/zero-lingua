<?php
/**
 * Opt-in serving of translations into the site's default language for isolated strings explicitly
 * marked `written_in` a foreign language (`SiteOptions::foreignDefault()`, ROADMAP L82).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Blocks\BlockFormats;
use ZeroLingua\Lang\Context;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\NoTranslate;
use ZeroLingua\Translate\Resolver;

final class ForeignDefault {

	private const RAW_HTML = -1;

	/** @var array<string,array<string,true>> */
	private array $foreign = array();

	/** @var array<string,array<string,true>> */
	private array $primed = array();

	/** @var BlockFormats[] */
	private array $bodies = array();

	/** @var int[] */
	private array $openers = array();

	/** @var int[] */
	private array $scope_posts = array();

	/** @var array<string,int> */
	private array $etch_bodies = array();

	public function __construct(
		private readonly Context $context,
		private readonly TranslationMemory $tm,
		private readonly Extractor $extractor,
		private readonly Resolver $resolver
	) {}

	public function register(): void {
		add_filter( 'render_block_data', array( $this, 'filterBlock' ), 20 );
		if ( $this->extractor->formats()->splitsBodies() ) {
			add_filter( 'the_content', array( $this, 'enterBody' ), 8, 1 );
			add_filter( 'the_content', array( $this, 'leaveBody' ), 10, 1 );
			add_filter( 'get_the_excerpt', array( $this, 'enterExcerpt' ), 9, 2 );
			add_filter( 'get_the_excerpt', array( $this, 'leaveBody' ), 11, 1 );
			add_filter( 'render_block_core/block', array( $this, 'leavePattern' ), 10, 2 );
			add_filter( 'etch/dynamic_data/post', array( $this, 'noteEtchPost' ), 1000, 2 );
			add_filter( 'etch_process_shortcodes', array( $this, 'enterEtchBody' ), 10, 2 );
			add_filter( 'render_block_etch/raw-html', array( $this, 'leaveRawHtml' ), 10, 1 );
		}
	}

	/**
	 * @param array<string,mixed> $block
	 * @return array<string,mixed>
	 */
	public function filterBlock( $block ) {
		if ( ! is_array( $block ) || ! $this->context->isDefault() || $this->context->adminSide() ) {
			return $block;
		}
		$default = $this->context->code();
		if ( '' === $default ) {
			return $block;
		}
		$name = is_scalar( $block['blockName'] ?? null ) ? (string) $block['blockName'] : '';
		if ( 'core/block' === $name ) {
			$this->enterPattern( $block );
		} elseif ( 'etch/raw-html' === $name ) {
			$this->enterRawHtml();
		}
		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		if ( ! empty( $attrs[ Resolver::SERVED_BY_PARENT ] ) ) {
			return $block;
		}
		$set = $this->foreignSet( $default, $this->activePostId() );
		if ( array() === $set ) {
			return $block;
		}
		$formats = array() === $this->bodies ? $this->extractor->formats() : $this->bodies[ array_key_last( $this->bodies ) ];
		if ( '' !== $name ) {
			if ( NoTranslate::block( $block ) ) {
				return NoTranslate::markInside( $block, static fn( string $n ): bool => $formats->handles( $n ) );
			}
			$format = $formats->format( $name );
			if ( null === $format ) {
				return $block;
			}
			foreach ( $format->fields( $block ) as $field ) {
				$unit = $this->extractor->unit( (string) $field['value'], ! empty( $field['url'] ) );
				if ( null !== $unit && isset( $set[ $unit['hash'] ] ) ) {
					return $this->resolver->translateBlock( $block, $default, $formats );
				}
			}
			return $block;
		}
		$shallow                = $block;
		$shallow['innerBlocks'] = array();
		foreach ( array_keys( $this->extractor->collectUnits( array( $shallow ) ) ) as $hash ) {
			if ( isset( $set[ $hash ] ) ) {
				return $this->resolver->translateClassic( $block, $default );
			}
		}
		return $block;
	}

	public function enterBody( mixed $content ): mixed {
		$this->bodies[]      = $this->extractor->formats()->forBody( is_string( $content ) ? $content : '' );
		$this->openers[]     = 0;
		$this->scope_posts[] = 0;
		return $content;
	}

	public function enterExcerpt( mixed $excerpt, mixed $post = null ): mixed {
		$post                = $post instanceof \WP_Post ? $post : ( function_exists( 'get_post' ) ? get_post( is_numeric( $post ) ? (int) $post : null ) : null );
		$this->bodies[]      = $post instanceof \WP_Post
			? $this->extractor->formats()->forBody( (string) $post->post_content, (string) $post->post_type )
			: $this->extractor->formats();
		$this->openers[]     = 0;
		$this->scope_posts[] = $post instanceof \WP_Post ? max( 0, (int) $post->ID ) : 0;
		return $excerpt;
	}

	public function leaveBody( mixed $content ): mixed {
		array_pop( $this->bodies );
		array_pop( $this->openers );
		array_pop( $this->scope_posts );
		return $content;
	}

	/** @param array<string,mixed> $block */
	private function enterPattern( array $block ): void {
		$attrs   = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$ref     = is_numeric( $attrs['ref'] ?? null ) ? (int) $attrs['ref'] : 0;
		$pattern = $ref > 0 && $this->extractor->formats()->splitsBodies() && function_exists( 'get_post' ) ? get_post( $ref ) : null;
		if ( $pattern instanceof \WP_Post && 'wp_block' === $pattern->post_type ) {
			$this->bodies[]      = $this->extractor->formats()->forBody( (string) $pattern->post_content, 'wp_block' );
			$this->openers[]     = $ref;
			$this->scope_posts[] = $ref;
		}
	}

	public function leavePattern( mixed $content, mixed $block = array() ): mixed {
		$ref = is_array( $block ) ? (int) ( $block['attrs']['ref'] ?? 0 ) : 0;
		if ( $ref > 0 && array() !== $this->openers && $ref === $this->openers[ array_key_last( $this->openers ) ] ) {
			array_pop( $this->bodies );
			array_pop( $this->openers );
			array_pop( $this->scope_posts );
		}
		return $content;
	}

	private function enterRawHtml(): void {
		if ( $this->extractor->formats()->splitsBodies() ) {
			$this->bodies[]      = array() === $this->bodies ? $this->extractor->formats() : $this->bodies[ array_key_last( $this->bodies ) ];
			$this->openers[]     = self::RAW_HTML;
			$this->scope_posts[] = 0;
		}
	}

	public function noteEtchPost( mixed $data, mixed $post_id = 0 ): mixed {
		$pid = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( is_array( $data ) && is_string( $data['content'] ?? null ) && '' !== $data['content'] && $pid > 0 && $this->extractor->formats()->splitsBodies() ) {
			$this->etch_bodies[ $data['content'] ] = $pid;
		}
		return $data;
	}

	public function enterEtchBody( mixed $html, mixed $block_name = '' ): mixed {
		if ( 'etch/raw-html' === $block_name && is_string( $html ) && '' !== $html && array() !== $this->openers && self::RAW_HTML === $this->openers[ array_key_last( $this->openers ) ] ) {
			$post_id = $this->etch_bodies[ $html ] ?? 0;
			if ( $post_id > 0 ) {
				$type                                                  = function_exists( 'get_post_type' ) ? (string) get_post_type( $post_id ) : '';
				$this->bodies[ array_key_last( $this->bodies ) ]       = $this->extractor->formats()->forBody( $html, $type );
				$this->scope_posts[ array_key_last( $this->scope_posts ) ] = $post_id;
			}
		}
		return $html;
	}

	public function leaveRawHtml( mixed $content ): mixed {
		if ( array() !== $this->openers && self::RAW_HTML === $this->openers[ array_key_last( $this->openers ) ] ) {
			array_pop( $this->bodies );
			array_pop( $this->openers );
			array_pop( $this->scope_posts );
		}
		return $content;
	}

	private function activePostId(): int {
		for ( $i = count( $this->scope_posts ) - 1; $i >= 0; --$i ) {
			if ( $this->scope_posts[ $i ] > 0 ) {
				return $this->scope_posts[ $i ];
			}
		}
		$loop_id = function_exists( 'get_the_ID' ) ? max( 0, (int) get_the_ID() ) : 0;
		if ( $loop_id > 0 ) {
			return $loop_id;
		}
		return function_exists( 'get_queried_object_id' ) ? max( 0, (int) get_queried_object_id() ) : 0;
	}

	/** @return array<string,true> */
	private function foreignSet( string $default, int $post_id ): array {
		$key = $default . '|' . $post_id;
		if ( ! array_key_exists( $key, $this->foreign ) ) {
			if ( function_exists( 'wp_load_alloptions' ) && ! isset( $GLOBALS['__zl_test_options'] ) ) {
				$all = wp_load_alloptions();
				if ( ! array_key_exists( PostAbsent::FLAG, $all ) || 0 === ( PostAbsent::flags() & PostAbsent::TEXT_WRITTEN ) ) {
					$this->foreign[ $key ] = array();
					return array();
				}
			}
			$hashes                = $this->tm->rows()->foreignHashesForDefault( $default, $post_id );
			$this->foreign[ $key ] = array_fill_keys( $hashes, true );
			$to_prime              = array();
			foreach ( $hashes as $h ) {
				if ( ! isset( $this->primed[ $default ][ $h ] ) ) {
					$this->primed[ $default ][ $h ] = true;
					$to_prime[]                     = $h;
				}
			}
			if ( array() !== $to_prime ) {
				$this->tm->primer()->prime( $to_prime, $default );
			}
		}
		return $this->foreign[ $key ];
	}
}
