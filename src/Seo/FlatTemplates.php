<?php
/**
 * Yoast's and Rank Math's own templates and labels with words in them («Page not found %%sep%% %%sitename%%»,
 * «%%term_title%% Archives», «You searched for»): collected as site strings and served translated, as
 * Seo\SiteTemplates does for SEOPress. Only in the copy the vendor holds in memory: the option is never touched.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Lang\Context;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Resolver;

final class FlatTemplates {

	/** What Yoast's presentation of a page may say from a template stored on the page. */
	private const YOAST = array( 'title', 'meta_description', 'open_graph_title', 'open_graph_description', 'twitter_title', 'twitter_description' );

	private const RANK_MATH = 'rank-math-options-';

	/** The keys the vendor prints as HTML, without escaping them. */
	private const HTML = '/^(rss|breadcrumbs|bctitle)/';

	/** @param array<string,string> $options option => the pattern of its keys that hold one */
	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context,
		private readonly string $plugin,
		private readonly array $options
	) {}

	public function registerCollector(): void {
		if ( ! wp_doing_ajax() ) {
			add_action( 'admin_init', array( $this, 'collect' ) );
		}
		foreach ( array_keys( $this->options ) as $option ) {
			add_action( 'update_option_' . $option, array( $this, 'collect' ) );
		}
	}

	public function registerApplier(): void {
		add_action( 'template_redirect', array( $this, 'arm' ), 100 );
		if ( 'Yoast SEO' === $this->plugin ) {
			add_filter( 'wpseo_frontend_presentation', array( $this, 'page' ), 20 );
			add_filter( 'wpseo_breadcrumb_links', array( $this, 'crumbs' ), 1 ); // what the site makes of them comes after
		}
	}

	/** @return array<string,string> key => text, those with words in them */
	private function templates( string $option ): array {
		$all = get_option( $option );
		return array_filter(
			is_array( $all ) ? $all : array(),
			fn( $text, $key ): bool => is_string( $text ) && ! in_array( $text, array( 'on', 'off' ), true ) && 1 === preg_match( $this->options[ $option ], (string) $key ) && GlobalTemplates::hasProse( $text ) && self::living( (string) $key ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/** Not one of a post type or taxonomy the site no longer has: the vendor keeps those for ever. */
	private static function living( string $key ): bool {
		if ( 1 === preg_match( '/^(?:social-)?(?:title|metadesc|description)-(?!.*-wpseo$)(?:ptarchive-|tax-)?(.+)$|^bctitle-ptarchive-(.+)$|^(?:pt|tax)_(.+?)(?:_archive|_facebook)?_(?:title|description)$/', $key, $m ) ) {
			$type = (string) end( $m );
			return post_type_exists( $type ) || taxonomy_exists( $type );
		}
		return true;
	}

	/** Yoast fills what the site never saved in the language of whoever is in wp-admin: from another one, only what is saved. */
	public function collect(): void {
		$texts = array();
		foreach ( array_keys( $this->options ) as $option ) {
			$saved = determine_locale() === get_locale() ? null : maybe_unserialize( wp_load_alloptions()[ $option ] ?? '' );
			$found = $this->templates( $option );
			array_push( $texts, ...array_values( null === $saved ? $found : array_intersect_key( $found, is_array( $saved ) ? $saved : array() ) ) );
		}
		$units = array_filter( array_map( array( $this->extractor, 'unit' ), array_values( array_unique( $texts ) ) ) );
		$this->tm->sources()->primeSourceRows( array_map( 'strval', array_column( $units, 'hash' ) ) );
		foreach ( $units as $unit ) {
			if ( ! $this->tm->sources()->sourceRowHolds( (string) $unit['hash'], (string) $unit['skeleton'], true, Producer::SEO ) ) {
				$this->tm->sources()->upsertSource( (string) $unit['hash'], (string) $unit['skeleton'], true, Producer::SEO );
			}
		}
	}

	/** Once the page is routed: the vendor's settings, in memory, in this page's language. */
	public function arm(): void {
		if ( ! $this->context->translating() || $this->context->switched() ) { // a moment's switch would leave the page's own changed
			return;
		}
		foreach ( array_keys( $this->options ) as $option ) {
			$texts = $this->say( $this->templates( $option ) );
			if ( array() === $texts ) {
				continue;
			}
			if ( 'Rank Math' === $this->plugin ) {
				$settings = function_exists( 'rank_math' ) ? rank_math()->settings ?? null : null;
				if ( is_object( $settings ) && method_exists( $settings, 'set' ) && method_exists( $settings, 'all' ) ) {
					$settings->all(); // set() on settings nobody has read yet would be all there is
					foreach ( $texts as $key => $text ) {
						$settings->set( substr( $option, strlen( self::RANK_MATH ) ), $key, $text );
					}
				}
			} elseif ( is_callable( $forget = array( 'WPSEO_Options', 'clear_cache' ) ) && is_callable( $read = array( 'WPSEO_Options', 'get' ) ) ) {
				$swap = static fn( $all ) => is_array( $all ) ? array_replace( $all, $texts ) : $all;
				add_filter( 'option_' . $option, $swap );
				$forget();
				$read( array_key_first( $texts ) ); // reads them all, and keeps them
				remove_filter( 'option_' . $option, $swap );
			}
		}
	}

	/**
	 * All read before any is changed: Yoast compares the network's title with the page's to decide which to print.
	 *
	 * @param mixed $page Yoast\WP\SEO\Presentations\Indexable_Presentation
	 * @return mixed
	 */
	public function page( $page ) {
		if ( ! is_object( $page ) || ! $this->context->translating() ) {
			return $page;
		}
		$texts = array();
		foreach ( self::YOAST as $name ) {
			if ( isset( $page->$name ) && is_string( $page->$name ) ) {
				$texts[ $name ] = $page->$name;
			}
		}
		foreach ( $this->say( $texts ) as $name => $text ) {
			$page->$name = $text;
		}
		return $page;
	}

	/**
	 * Yoast stores a crumb's title as the page prints it (curly quotes, entities), which is no text of the memory: a
	 * post's is asked of WordPress, unless it has one of its own; a term's is its name.
	 *
	 * @param mixed $crumbs
	 * @return mixed
	 */
	public function crumbs( $crumbs ) {
		if ( ! is_array( $crumbs ) || ! $this->context->translating() ) {
			return $crumbs;
		}
		$front = get_option( 'page_on_front' );
		foreach ( $crumbs as $i => $crumb ) {
			$text = is_array( $crumb ) ? $crumb['text'] ?? null : null;
			if ( ! is_string( $text ) || '' === $text ) {
				continue;
			}
			$post = is_numeric( $crumb['id'] ?? null ) ? get_post( (int) $crumb['id'] ) : null;
			$own  = $post instanceof \WP_Post && in_array( get_post_meta( $post->ID, '_yoast_wpseo_bctitle', true ), array( '', false ), true );
			$home = $own && 0 === $i && is_numeric( $front ) && (int) $front === $post->ID; // named «Home» in the settings

			$crumbs[ $i ]['text'] = $own && ! $home ? wp_strip_all_tags( get_the_title( $post ), true ) : $this->resolver->translateText( $text, $this->context->code() ) ?? $text;
		}
		return $crumbs;
	}

	/**
	 * @param array<string,string> $texts
	 * @return array<string,string> those that change; none that would lose a variable
	 */
	private function say( array $texts ): array {
		$lang  = $this->context->code();
		$texts = array_filter( $texts, array( GlobalTemplates::class, 'hasProse' ) );
		$this->resolver->primeTexts( array_values( array_unique( $texts ) ), $lang );
		$out = array();
		foreach ( $texts as $key => $text ) {
			$to = $this->resolver->translateText( $text, $lang, false, false, null, 1 !== preg_match( self::HTML, $key ) );
			if ( null !== $to && '' !== $to && $to !== $text && substr_count( $to, '%s' ) === substr_count( $text, '%s' ) && MetaTemplateTranslator::variablesSurvive( $text, $to ) ) {
				$out[ $key ] = $to;
			}
		}
		return $out;
	}
}
