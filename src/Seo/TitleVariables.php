<?php
/**
 * What `%%title%%`, `%%excerpt%%` and their kin say in the served language: Yoast, Rank Math and SEOPress fill
 * their templates from the raw post, which no filter of the page reaches.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Frontend\DynamicFieldTree;
use ZeroLingua\Lang\Context;
use ZeroLingua\Translate\Resolver;

final class TitleVariables {

	private const TITLES   = array( 'title', 'post_title' );
	private const EXCERPTS = array( 'excerpt', 'excerpt_only', 'post_excerpt', 'post_content', 'wc_shortdesc', 'wc_single_short_desc' );

	/** The rest that is prose. Never a date, a price, a name of a person or what the visitor searched for. */
	private const PROSE = '/^(parent_title|term|term_title|_?category|_?category_title|categories|primary_category|primary_taxonomy_terms|post_category|post_tag|tags?|tag_title|wc_(single_)?(cat|tag|brand)|(term|_?category|tag)_description|sitedesc|tagline|archive_title|pt_single|pt_plural|cpt_plural|caption|customterm.*|customfield.*|_?c[ft]_.+)$/';

	/** SEOPress's two lists. */
	private const NAMES  = 'seopress_titles_template_variables_array';
	private const VALUES = 'seopress_titles_template_replace_array';

	/** About what a search result shows of a description. */
	private const LENGTH = 156;

	/** @var array<string,string> post id and length => the start of its body, as this language's page says it */
	private array $bodies = array();

	public function __construct( private readonly Resolver $resolver, private readonly Context $context ) {}

	public function register( string $filter ): void {
		add_filter( $filter, array( $this, 'map' ), 20, 2 );
	}

	/**
	 * `%%title%%` => value, as Yoast and Rank Math have them.
	 *
	 * @param mixed $map
	 * @param mixed $of the post, term or person it is about, as an object; a person has an ID too
	 * @return mixed
	 */
	public function map( $map, $of = null ) {
		if ( ! is_array( $map ) || ! $this->context->translating() ) {
			return $map;
		}
		if ( isset( $map[ self::NAMES ] ) ) {
			return $this->pairs( $map );
		}
		$post = is_object( $of ) && ! empty( $of->post_type ) && is_numeric( $of->ID ?? null ) && $of->ID > 0 ? get_post( (int) $of->ID ) : null;
		foreach ( $map as $name => $value ) {
			$map[ $name ] = $this->say( (string) $name, $value, $post );
		}
		return $map;
	}

	/**
	 * SEOPress's: names and values in two lists, escaped already, and the excerpt it falls back to beside them.
	 *
	 * @param array<array-key,mixed> $all
	 * @return array<array-key,mixed>
	 */
	private function pairs( array $all ): array {
		if ( ! is_array( $all[ self::NAMES ] ) || ! is_array( $all[ self::VALUES ] ?? null ) ) {
			return $all;
		}
		$post = is_singular() && ( $all['post'] ?? null ) instanceof \WP_Post ? $all['post'] : null;
		foreach ( $all[ self::NAMES ] as $i => $name ) {
			$all[ self::VALUES ][ $i ] = $this->say( (string) $name, $all[ self::VALUES ][ $i ] ?? '', $post, true );
		}
		$all['seopress_get_the_excerpt'] = $this->say( 'excerpt', $all['seopress_get_the_excerpt'] ?? '', $post, true );
		return $all;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private function say( string $name, $value, ?\WP_Post $post, bool $escaped = false ) {
		$name = trim( $name, '%' );
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		$plain = $escaped ? wp_specialchars_decode( $value, ENT_QUOTES ) : $value;
		$text  = $plain;
		if ( in_array( $name, self::TITLES, true ) ) { // of an archive too: its type's name. Of a search, what was looked for
			$text = null === $post ? ( is_search() ? $plain : $this->t( $plain ) ) : $this->t( $post->post_title, 'post:' . $post->ID . ':title' );
			$text = $text === $post?->post_title ? $plain : wp_strip_all_tags( $text );
		} elseif ( null !== $post && in_array( $name, self::EXCERPTS, true ) ) {
			$text = $this->excerpt( $plain, $post, 'post_content' === $name );
		} elseif ( 1 === preg_match( self::PROSE, $name ) ) {
			$text = $this->t( $plain );
		}
		if ( $text === $plain ) {
			return $value;
		}
		return $escaped ? esc_attr( wp_strip_all_tags( $text ) ) : $text;
	}

	/** The whole of it where it is one text of the page; else as much of the translated excerpt or body as was asked for. */
	private function excerpt( string $value, \WP_Post $post, bool $body = false ): string {
		$whole = $this->t( $value, 'post:' . $post->ID . ':excerpt' );
		if ( $whole !== $value || post_password_required( $post ) ) {
			return $whole;
		}
		$max  = max( self::LENGTH, mb_strlen( $value ) );
		$text = $body || '' === trim( $post->post_excerpt )
			? $this->bodies[ $post->ID . '|' . $max ] ??= DynamicFieldTree::deriveExcerptTrimmed( $this->resolver, $post, $this->context->code(), $max, true )
			: $this->t( $post->post_excerpt, 'post:' . $post->ID . ':excerpt' );
		$text = trim( html_entity_decode( wp_strip_all_tags( $text, true ), ENT_QUOTES, 'UTF-8' ) );
		if ( mb_strlen( $text ) > $max ) {
			$mid  = 1 === preg_match( '/^\S/u', mb_substr( $text, $max, 1 ) );
			$text = mb_substr( $text, 0, $max );
			// Not half a word, where words have spaces between them.
			$text = rtrim( $mid ? (string) preg_replace( '/\s+[^\s\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}]{1,40}$/u', '', $text ) : $text );
		}
		return '' === $text ? $value : $text;
	}

	private function t( string $value, ?string $slot = null ): string {
		return $this->resolver->translateText( $value, $this->context->code(), false, false, $slot, true ) ?: $value;
	}
}
