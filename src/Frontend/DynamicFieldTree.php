<?php
/**
 * Pure/tree helpers for Frontend\DynamicFields: recursive field/label walking, ACF formatting,
 * and translated excerpt derivation.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Blocks\BlockFormats;
use ZeroLingua\Core\Hooks;
use ZeroLingua\Translate\ClassicContent;
use ZeroLingua\Translate\NoTranslate;
use ZeroLingua\Translate\Resolver;

final class DynamicFieldTree {

	/**
	 * Whether any field namespace in $data carries a non-internal, non-Etch key.
	 *
	 * @param array<string,mixed> $data
	 * @param list<string>        $namespaces
	 */
	public static function hasFieldKeys( array $data, array $namespaces ): bool {
		foreach ( $namespaces as $ns ) {
			$bucket = $data[ $ns ] ?? null;
			if ( ! is_array( $bucket ) ) {
				continue;
			}
			foreach ( $bucket as $key => $unused ) {
				if ( ! is_string( $key ) || ( ! str_starts_with( $key, '_' ) && ! DynamicFields::isNoTextMeta( $ns, $key ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * ACF `wysiwyg` formatter (`acf_the_content`, with or without `wpautop` for 1-level groups).
	 *
	 * @return (\Closure(string):string)|null
	 */
	public static function acfFormatter( bool $autop = true ): ?\Closure {
		$has_acf = function_exists( 'has_filter' ) && false !== has_filter( 'acf_the_content' );
		$helpers = '\Bricks\Helpers';
		if ( ! $has_acf && ! ( $autop && is_callable( array( $helpers, 'parse_editor_content' ) ) ) && ! ( $autop && function_exists( 'wpautop' ) ) && ! function_exists( 'wptexturize' ) ) {
			return null;
		}
		return static function ( string $value ) use ( $autop, $has_acf, $helpers ): string {
			if ( $has_acf ) {
				$had_autop = ! $autop && false !== has_filter( 'acf_the_content', 'wpautop' );
				if ( $had_autop ) {
					remove_filter( 'acf_the_content', 'wpautop' );
				}
				$filtered = apply_filters( 'acf_the_content', $value );
				$printed  = str_replace( ']]>', ']]&gt;', is_string( $filtered ) ? $filtered : $value );
				if ( $had_autop ) {
					add_filter( 'acf_the_content', 'wpautop' );
				}
				return $printed;
			}
			if ( $autop && is_callable( array( $helpers, 'parse_editor_content' ) ) ) {
				$raw     = $helpers::parse_editor_content( $value );
				$printed = is_string( $raw ) ? $raw : $value;
				return function_exists( 'wp_kses_post' ) ? wp_kses_post( $printed ) : $printed;
			}
			$text = function_exists( 'wptexturize' ) ? wptexturize( $value ) : $value;
			return $autop && function_exists( 'wpautop' ) ? wpautop( $text ) : $text;
		};
	}

	/**
	 * mapStrings()' walk, reading only: every string leaf except skipped keys.
	 *
	 * @param array<string|int,mixed> $arr
	 */
	public static function eachString( array $arr, string $ns, \Closure $fn, bool $root = true ): void {
		foreach ( $arr as $key => $value ) {
			if ( is_string( $key ) && ( str_starts_with( $key, '_' ) || ( $root && DynamicFields::isNoTextMeta( $ns, $key ) ) ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				self::eachString( $value, $ns, $fn, false );
			} elseif ( is_string( $value ) ) {
				$fn( $value );
			}
		}
	}

	/**
	 * mapLabels()' walk, reading only: every `label` of a description namespace.
	 *
	 * @param array<string|int,mixed> $arr
	 */
	public static function eachLabel( array $arr, \Closure $fn ): void {
		foreach ( $arr as $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}
			if ( isset( $value['label'] ) && is_string( $value['label'] ) && '' !== trim( $value['label'] ) ) {
				$fn( $value['label'] );
			}
			foreach ( $value as $sub_key => $sub ) {
				if ( is_array( $sub ) && 'label' !== $sub_key ) {
					self::eachLabel( array( $sub ), $fn );
				}
			}
		}
	}

	/**
	 * Walk a DESCRIPTION namespace (`<field> => [type, label, …]`) and map each non-empty `label`.
	 *
	 * @param array<string|int,mixed> $arr
	 * @return array<string|int,mixed>
	 */
	public static function mapLabels( array $arr, callable $fn, string $ns, string $path = '', ?bool $ask = null ): array {
		$ask ??= Hooks::has( 'zero_lingua/translatable_field' );
		foreach ( $arr as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}
			$leaf = '' === $path ? (string) $key : $path . '.' . $key;
			if ( isset( $value['label'] ) && is_string( $value['label'] ) && '' !== trim( $value['label'] ) ) {
				if ( ! $ask || (bool) Hooks::filter( 'zero_lingua/translatable_field', true, $leaf . '.label', $value['label'], $ns ) ) {
					$value['label'] = $fn( $value['label'], $leaf . '.label' );
				}
			}
			foreach ( $value as $sub_key => $sub ) {
				if ( is_array( $sub ) && 'label' !== $sub_key ) {
					$value[ $sub_key ] = self::mapLabels( array( $sub_key => $sub ), $fn, $ns, $leaf, $ask )[ $sub_key ];
				}
			}
			$arr[ $key ] = $value;
		}
		return $arr;
	}

	/**
	 * Recursively map string leaves through $fn, preserving structure, skipping `_` keys and ETCH_META.
	 *
	 * @param array<string|int,mixed> $arr
	 * @param bool|null               $ask
	 * @param \Closure|null           $refuse
	 * @return array<string|int,mixed>
	 */
	public static function mapStrings( array $arr, callable $fn, string $ns, string $path = '', ?bool $ask = null, ?\Closure $refuse = null ): array {
		$ask ??= Hooks::has( 'zero_lingua/translatable_field' );
		foreach ( $arr as $key => $value ) {
			if ( is_string( $key ) && ( str_starts_with( $key, '_' ) || ( '' === $path && DynamicFields::isNoTextMeta( $ns, $key ) ) ) ) {
				continue;
			}
			$leaf = '' === $path ? (string) $key : $path . '.' . $key;
			if ( is_array( $value ) ) {
				$arr[ $key ] = self::mapStrings( $value, $fn, $ns, $leaf, $ask, $refuse );
			} elseif ( ! is_string( $value ) ) {
				continue;
			} elseif ( ! $ask || (bool) Hooks::filter( 'zero_lingua/translatable_field', true, $leaf, $value, $ns ) ) {
				$arr[ $key ] = $fn( $value, $leaf );
			} elseif ( null !== $refuse ) {
				$refuse( $value );
			}
		}
		return $arr;
	}

	/** WP_Block_Parser's delimiter grammar for slicing top-level blocks incrementally. */
	private const BLOCK_DELIM_RE = '/<!--\s+(?P<closer>\/)?wp:(?P<name>(?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*)\s+(?:{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

	/** Current excerpt word limit, skipping apply_filters() when nobody listens. */
	public static function excerptLength(): int {
		if ( ! function_exists( 'has_filter' ) || false === has_filter( 'excerpt_length' ) ) {
			return 55;
		}
		$raw = apply_filters( 'excerpt_length', 55 );
		return is_numeric( $raw ) ? (int) $raw : 55;
	}

	/**
	 * Derive Etch's generated excerpt from the post's translated body.
	 */
	public static function deriveExcerpt( Resolver $resolver, \WP_Post $post, string $lang ): string {
		$trimmed = self::deriveExcerptTrimmed( $resolver, $post, $lang, self::excerptLength() );
		if ( '' === $trimmed ) {
			return '';
		}
		$filtered = apply_filters( 'get_the_excerpt', $trimmed, $post );
		return is_string( $filtered ) ? $filtered : $trimmed;
	}

	/**
	 * Pure pre-filter derived excerpt (before `get_the_excerpt`), cacheable per content + lang + length.
	 *
	 * @param bool $any also of a type that shows no excerpt: a page's description is made of its body all the same
	 */
	public static function deriveExcerptTrimmed( Resolver $resolver, \WP_Post $post, string $lang, int $length, bool $any = false ): string {
		$content = $post->post_content;
		if ( '' === trim( $content ) || ( ! $any && ! ClassicContent::excerptIsContent( $post ) ) ) {
			return '';
		}
		$has_blocks = str_contains( $content, '<!-- wp:' ) && function_exists( 'parse_blocks' );
		if ( $has_blocks && '' === trim( strip_tags( $content ) ) ) {
			return '';
		}
		$slot     = $post->ID > 0 ? 'post:' . $post->ID : null;
		$occ      = array();
		$slot_for = null !== $slot ? static function ( string $h ) use ( $slot, &$occ ): string {
			$occ[ $h ] = ( $occ[ $h ] ?? 0 ) + 1;
			return $slot . ':' . $occ[ $h ];
		} : null;
		if ( $has_blocks ) {
			$out             = '';
			$words           = 0;
			$formats         = $resolver->formats()->forBody( $content, $post->post_type );
			$may_notranslate = false !== stripos( $content, 'translate' );
			if ( defined( 'WPINC' ) && $length > 0 && strlen( $content ) > 1024 ) {
				self::excerptBlocksIncremental( $resolver, $content, $lang, $formats, $slot, $slot_for, $length, $out, $words, $may_notranslate );
			} else {
				self::excerptBlocks( $resolver, parse_blocks( $content ), $lang, $formats, $slot, $slot_for, $length, $out, $words, $may_notranslate );
			}
		} else {
			$res = $resolver->translateClassic( array( 'innerContent' => array( $content ) ), $lang, $slot, $slot_for );
			$ic  = is_array( $res['innerContent'] ?? null ) ? $res['innerContent'] : array();
			$out = is_string( $ic[0] ?? null ) ? $ic[0] : $content;
		}
		$plain = str_contains( $out, '<' ) ? (string) preg_replace( '/<\/?[^>]+>/', ' ', $out ) : $out;
		return wp_trim_words( $plain, $length );
	}

	/**
	 * Parse top-level blocks one slice at a time until $words > $limit, skipping the document tail.
	 *
	 * @param (callable(string):?string)|null $slot_for
	 */
	private static function excerptBlocksIncremental( Resolver $resolver, string $content, string $lang, BlockFormats $formats, ?string $slot, ?callable $slot_for, int $limit, string &$out, int &$words, bool $may_notranslate ): void {
		$len         = strlen( $content );
		$pos         = 0;
		$chunk_start = 0;
		$stack       = array();
		while ( $pos < $len && 1 === preg_match( self::BLOCK_DELIM_RE, $content, $m, PREG_OFFSET_CAPTURE, $pos ) ) {
			$tok_end   = (int) $m[0][1] + strlen( (string) $m[0][0] );
			$is_closer = '' !== ( $m['closer'][0] ?? '' );
			$is_void   = '' !== ( $m['void'][0] ?? '' );
			$raw_name  = (string) $m['name'][0];
			$bname     = str_contains( $raw_name, '/' ) ? $raw_name : 'core/' . $raw_name;
			$pos       = $tok_end;
			if ( $is_closer ) {
				if ( array() === $stack || end( $stack ) !== $bname ) {
					break;
				}
				array_pop( $stack );
			} elseif ( ! $is_void ) {
				$stack[] = $bname;
			}
			if ( array() !== $stack ) {
				continue;
			}
			$slice       = substr( $content, $chunk_start, $tok_end - $chunk_start );
			$chunk_start = $tok_end;
			if ( '' !== trim( strip_tags( $slice ) ) ) {
				self::excerptBlocks( $resolver, parse_blocks( $slice ), $lang, $formats, $slot, $slot_for, $limit, $out, $words, $may_notranslate );
				if ( $words > $limit ) {
					return;
				}
			}
		}
		if ( $chunk_start < $len && $words <= $limit ) {
			$tail = substr( $content, $chunk_start );
			if ( '' !== trim( strip_tags( $tail ) ) ) {
				self::excerptBlocks( $resolver, parse_blocks( $tail ), $lang, $formats, $slot, $slot_for, $limit, $out, $words, $may_notranslate );
			}
		}
	}

	/**
	 * @param array<int|string,mixed>         $blocks
	 * @param (callable(string):?string)|null $slot_for
	 */
	private static function excerptBlocks( Resolver $resolver, array $blocks, string $lang, BlockFormats $formats, ?string $slot, ?callable $slot_for, int $limit, string &$out, int &$words, bool $may_notranslate = true ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || ( $limit > 0 && $words > $limit ) ) {
				return;
			}
			$name     = is_string( $block['blockName'] ?? null ) ? $block['blockName'] : '';
			$chunks   = is_array( $block['innerContent'] ?? null ) ? $block['innerContent'] : array();
			$inner    = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			$has_text = array() !== $chunks && self::hasVisibleText( $chunks );
			if ( '' === $name ) {
				if ( ! $has_text && array() === $inner ) {
					if ( array() !== $chunks ) {
						$out .= ' ';
					}
					continue;
				}
				if ( $has_text ) {
					$res    = $resolver->translateClassic( $block, $lang, $slot, $slot_for );
					$chunks = is_array( $res['innerContent'] ?? null ) ? $res['innerContent'] : array();
				}
			} elseif ( $may_notranslate && empty( ( is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array() )[ Resolver::SERVED_BY_PARENT ] ) && NoTranslate::block( $block ) ) {
				$marked = NoTranslate::markInside( $block, static fn( string $n ): bool => $resolver->handles( $n, $formats ) );
				$inner  = is_array( $marked['innerBlocks'] ?? null ) ? $marked['innerBlocks'] : array();
			} elseif ( $has_text && $resolver->handles( $name, $formats ) ) {
				$block  = $resolver->translateBlock( $block, $lang, $formats, $slot, $slot_for );
				$chunks = is_array( $block['innerContent'] ?? null ) ? $block['innerContent'] : array();
				$inner  = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			}
			if ( array() === $chunks ) {
				if ( array() !== $inner ) {
					self::excerptBlocks( $resolver, $inner, $lang, $formats, $slot, $slot_for, $limit, $out, $words, $may_notranslate );
				}
				continue;
			}
			$idx = 0;
			foreach ( $chunks as $chunk ) {
				if ( is_string( $chunk ) ) {
					$out .= $chunk;
					if ( $has_text && '' !== trim( $chunk ) ) {
						$plain = str_contains( $chunk, '<' ) ? (string) preg_replace( '/<\/?[^>]+>/', ' ', $chunk ) : $chunk;
						if ( '' !== trim( $plain ) ) {
							$words += (int) preg_match_all( '/\S+/', $plain );
						}
					}
				} elseif ( isset( $inner[ $idx ] ) ) {
					self::excerptBlocks( $resolver, array( $inner[ $idx ] ), $lang, $formats, $slot, $slot_for, $limit, $out, $words, $may_notranslate );
					++$idx;
				}
				if ( $limit > 0 && $words > $limit ) {
					return;
				}
			}
		}
	}

	/** @param array<int|string,mixed> $chunks */
	private static function hasVisibleText( array $chunks ): bool {
		foreach ( $chunks as $chunk ) {
			if ( is_string( $chunk ) && '' !== $chunk && '' !== trim( str_contains( $chunk, '<' ) ? strip_tags( $chunk ) : $chunk ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The excerpt Etch generates for a post, or '' when none.
	 */
	public static function generatedExcerpt( \WP_Post $post ): string {
		if ( 'attachment' === $post->post_type || '' !== $post->post_excerpt || ! BlockFormats::etchActive() || ! ClassicContent::excerptIsContent( $post ) ) {
			return '';
		}
		$length  = self::excerptLength();
		$excerpt = wp_trim_words( (string) preg_replace( '/<\/?[^>]+>/', ' ', $post->post_content ), $length );
		if ( '' === $excerpt ) {
			return '';
		}
		$filtered = apply_filters( 'get_the_excerpt', $excerpt, $post );
		return is_string( $filtered ) ? $filtered : $excerpt;
	}
}
