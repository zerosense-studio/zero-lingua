<?php
/**
 * Whose markup a byte of the finished page is in: the innermost element WordPress's own classes mark with its post
 * (a list's item, a theme's article, Elementor's loop) or its menu item. Read the first time a text with words of its
 * own asks.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

final class PostRegions {

	/** post_class() prints both, in this order (a theme's own `post-2` alone is no post); a menu, its item's. */
	private const MARK = '/(?:^|\s)(?:post-([1-9]\d*)\s(?:.*\s)?type-|menu-item-([1-9]\d*)(?:\s|$))/s';

	/** What HTML lets go unclosed ends at its next sibling or with its list: the lists open inside are counted, not the items. */
	private const LISTS = array( 'LI' => array( 'UL', 'OL', 'MENU' ), 'TR' => array( 'TABLE' ) );

	/** @var list<array{0:int,1:int,2:string}>|null [from, to, place], in document order */
	private ?array $spans = null;

	public function __construct( private readonly string $html ) {}

	/** Whose element holds this byte, as its slots begin (`post:7`, `menu:42`), or ''. */
	public function at( int $offset ): string {
		$place = '';
		foreach ( $this->spans ??= $this->read() as [ $from, $to, $slot ] ) {
			$place = $from <= $offset && $offset < $to ? $slot : $place; // the last one that holds it is the innermost
		}
		return $place;
	}

	/** @return list<array{0:int,1:int,2:string}> */
	private function read(): array {
		$spans = array();
		if ( 1 !== preg_match( '/\bpost-[1-9]\d*\s[^>]*\btype-|\bmenu-item-[1-9]/', $this->html ) || ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return $spans;
		}
		$open = array(); // span => [tag, how many of the same name, or of its LISTS, are open inside]
		$tags = new Tokens( $this->html );
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag    = (string) $tags->get_tag();
			$closer = $tags->is_tag_closer();
			foreach ( $open as $i => [ $name, $inside ] ) {
				$lists = self::LISTS[ $name ] ?? null;
				$count = null === $lists ? $name === $tag : in_array( $tag, $lists, true );
				if ( 0 === $inside && ( $count ? $closer : null !== $lists && $name === $tag ) ) {
					$spans[ $i ][1] = $tags->span()[0];
					unset( $open[ $i ] );
				} elseif ( $count ) {
					$open[ $i ][1] += $closer ? -1 : 1;
				}
			}
			$class = $closer ? null : $tags->get_attribute( 'class' );
			if ( is_string( $class ) && 1 === preg_match( self::MARK, $class, $m ) ) {
				[ $from, $length ] = $tags->span();
				$void              = isset( Segmenter::VOID[ strtolower( $tag ) ] );
				if ( ! $void ) {
					$open[ count( $spans ) ] = array( $tag, 0 );
				}
				$spans[] = array( $from, $void ? $from + $length : strlen( $this->html ), '' !== $m[1] ? 'post:' . $m[1] : 'menu:' . $m[2] );
			}
		}
		return $spans;
	}
}
