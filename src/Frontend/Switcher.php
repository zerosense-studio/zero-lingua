<?php
/**
 * Language switcher: the per-request language list (translated URLs for the current page), exposed as
 * Etch dynamic data ({options.zeroLingua.languages}, `.current`, `.default`), the [zero_lingua_switcher]
 * shortcode, the zero-lingua/switcher block (SwitcherBlock) and a Bricks element (SwitcherElement).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Lang\Availability;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Flag;
use ZeroLingua\Lang\LanguageSwitch;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\InternalLinks;
use ZeroLingua\Routing\ListingPage;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Routing\Router;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Store\PostAbsent;

final class Switcher {

	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context,
		private readonly LocalizedUrl $urls,
		private readonly ?Availability $availability = null
	) {}

	/** Whether a floating switcher has already been rendered in this request. */
	private bool $floating_printed = false;

	public function register(): void {
		add_filter( 'etch/dynamic_data/option', array( $this, 'dynamicData' ) );
		add_filter( 'render_block_etch/loop', array( $this, 'sayLanguage' ), 10, 2 );
		add_shortcode( 'zero_lingua_switcher', array( $this, 'shortcode' ) );
		if ( 'float' === SiteOptions::switcher()['position'] ) {
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueueFloating' ) );
			add_action( 'wp_footer', array( $this, 'printFloating' ), 5 );
		}
	}

	/** The float's styles in <head>: some builders print the footer's before a late enqueue reaches them (M6). */
	public function enqueueFloating(): void {
		if ( ! SwitcherPreview::active() && ! self::inBuilderCanvas() ) {
			$opts = SwitcherConfig::toRenderOpts( SiteOptions::switcher() );
			self::enqueueDesign( $opts, self::drawn( array(), $opts ) );
		}
	}

	/** Print the global corner-pinned switcher once in wp_footer when position is `float`. */
	public function printFloating(): void {
		if ( $this->floating_printed || SwitcherPreview::active() || self::inBuilderCanvas() ) {
			return;
		}
		$cfg = SiteOptions::switcher();
		if ( 'float' !== $cfg['position'] ) {
			return;
		}
		$html = $this->render( SwitcherConfig::toRenderOpts( $cfg ) + array( '_slot' => 'float' ) );
		if ( '' !== $html ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by Switcher::markup().
		}
	}

	/** True inside Bricks or Elementor builder/preview canvases, where a floating switcher would cover the editor. */
	private static function inBuilderCanvas(): bool {
		if ( ! ( function_exists( 'is_admin' ) && is_admin() ) && ( isset( $_GET['bricks'] ) || ( function_exists( 'bricks_is_builder' ) && bricks_is_builder() ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only builder check, as bricks_is_builder() does.
			return true;
		}
		return defined( 'ELEMENTOR_VERSION' ) && \ZeroLingua\Elementor\Documents::isEditorOrPreview();
	}

	/**
	 * What an Etch loop over our list (`options.zeroLingua.languages`) printed: each `<a>`/`<area>` to
	 * one of the list's URLs (as a page: any spelling, `?…`, `#…`) says where it leads, `hreflang`,
	 * unless it says so already; however the link was built (element, component prop, raw-html, a
	 * branch). The link pass leaves such a link as written. On failure, the loop as it came.
	 *
	 * @param mixed $html
	 * @param mixed $block
	 * @return mixed
	 */
	public function sayLanguage( $html, $block ) {
		$target = is_array( $block ) && 'etch/loop' === ( $block['blockName'] ?? '' ) ? ( $block['attrs']['target'] ?? null ) : null;
		if ( ! is_string( $html ) || ! is_string( $target ) || ! str_starts_with( trim( $target ), 'options.zeroLingua.languages' ) || false === stripos( $html, 'href' ) ) {
			return $html;
		}
		try {
			$langs = array();
			foreach ( $this->items() as $item ) {
				$url      = self::str( $item['url'] ?? '' );
				$hreflang = self::str( $item['hreflang'] ?? '' );
				$key      = InternalLinks::pageKey( $url );
				if ( null !== $key && '' !== $hreflang ) {
					$langs[ explode( '?', $key, 2 )[0] ] = $hreflang;
				}
			}
			$tags = new \WP_HTML_Tag_Processor( $html );
			while ( $tags->next_tag() ) {
				$href = in_array( $tags->get_tag(), array( 'A', 'AREA' ), true ) && null === $tags->get_attribute( 'hreflang' ) && null === $tags->get_attribute( 'lang' ) ? $tags->get_attribute( 'href' ) : null;
				$key  = is_string( $href ) ? InternalLinks::pageKey( $href ) : null;
				$key  = null === $key ? null : explode( '?', $key, 2 )[0];
				if ( null !== $key && isset( $langs[ $key ] ) ) {
					$tags->set_attribute( 'hreflang', $langs[ $key ] );
				}
			}
			return $tags->get_updated_html();
		} catch ( \Throwable $e ) {
			error_log( sprintf( '[ZeroLingua] An Etch loop over the language list was left without hreflang (its links get localized): %s: %s', get_class( $e ), $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a switcher that stood down is a defect somebody has to see.
			return $html;
		}
	}

	/**
	 * Etch's `options` source: the list plus `current` and `default` (the default where no URL named a language,
	 * so the builder previews the source).
	 *
	 * @param mixed $data
	 * @return mixed
	 */
	public function dynamicData( $data ) {
		if ( ! is_array( $data ) ) {
			$data = array();
		}
		$rest               = ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'wp_is_rest_endpoint' ) && wp_is_rest_endpoint() );
		$data['zeroLingua'] = array(
			'languages' => $rest ? $this->items() : self::forEtch( fn(): array => $this->items(), self::ETCH_DEFERRED ),
			'current'   => $this->context->code(),
			'default'   => self::str( $this->registry->default()['code'] ?? '' ),
		);
		return $data;
	}

	/** Etch's lazy value (1.6.6+): built on the first read of the path that reaches it, never on a sibling's. */
	public const ETCH_DEFERRED = '\Etch\Blocks\Global\DynamicContent\DeferredValue';

	/**
	 * $build as Etch's lazy value when this Etch has one, else what it builds, now.
	 *
	 * @param callable():array<int,array<string,mixed>> $build
	 * @param string                                    $deferred the class, ETCH_DEFERRED
	 * @return mixed
	 */
	public static function forEtch( callable $build, string $deferred ) {
		return class_exists( $deferred ) && ! \ZeroLingua\Builders\Probe::off( 'etch-switcher' ) ? new $deferred( $build ) : $build();
	}

	/**
	 * The lists built this request, by what each was built for — see items().
	 *
	 * @var array<string,array<int,array<string,mixed>>>
	 */
	private array $built = array();

	/**
	 * The language list for the page on screen, built once per key whoever asks. The key holds what can change
	 * within one process: the language (a switch), the caller's page, the page on screen.
	 *
	 * @param int $page_on_screen The page on screen when WordPress does not know (pageOnScreen()); 0 asks WordPress.
	 * @return array<int,array<string,mixed>>
	 */
	public function items( int $page_on_screen = 0 ): array {
		$key = $this->context->code() . '|' . $page_on_screen . '|' . ( is_singular() ? 1 : 0 ) . '|' . (int) get_queried_object_id() . '|' . Router::sourceRequest();
		return $this->built[ $key ] ??= $this->build( $page_on_screen );
	}

	/**
	 * @param int $page_on_screen see items()
	 * @return array<int,array<string,mixed>>
	 */
	private function build( int $page_on_screen ): array {
		$current = $this->context->code();
		$items   = array();
		// A listing a page stands behind (blog index on a static page, Woo's shop page) is
		// offered at that page's address, page number kept — the address hreflang names.
		$listing = self::pageOnScreen( is_singular(), (int) get_queried_object_id(), $page_on_screen ) > 0 ? null : ListingPage::onScreen();
		// A live language the page does not exist in links to its home page (marked fallback);
		// an offline language stays hidden. Asked only on a site that restricts something.
		$object = null !== $this->availability && $this->availability->restricts() ? $this->objectOnScreen( $page_on_screen, $listing ) : null;
		// The query is read only when the site keeps some parameter (SwitcherQuery). On a
		// WooCommerce endpoint (paying an order) it is the same page: every parameter, `key` too.
		$endpoint = self::wooEndpoint();
		$keep     = SwitcherQuery::kept();
		$query    = array() !== $keep || null !== $endpoint ? (array) wp_unslash( $_GET ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read to carry, as the visitor typed it; every value is escaped where the link is printed.
		$keep     = null !== $endpoint ? array_keys( $query ) : $keep;
		foreach ( $this->registry->enabled() as $lang ) {
			$code     = self::str( $lang['code'] ?? '' );
			$is_live  = $this->registry->isLive( $code );
			$serves   = null === $object || null === $this->availability || $this->availability->serves( $object[0], $code, $object[1] );
			$fallback = $is_live && ! $serves;
			$url      = $fallback
				? $this->urls->forArchive( '', $lang )
				: SwitcherQuery::carry( $this->urlFor( $lang, $page_on_screen, $listing, $endpoint ), $keep, $query );
			$items[]  = array(
				'code'      => $code,
				'name'      => '' !== self::str( $lang['native_name'] ?? '' ) ? self::str( $lang['native_name'] ?? '' ) : ( '' !== self::str( $lang['name'] ?? '' ) ? self::str( $lang['name'] ?? '' ) : $code ),
				'english'   => self::str( $lang['english_name'] ?? $code, $code ),
				'flag'      => Flag::url( $code, self::str( $lang['locale'] ?? '' ), self::str( $lang['flag'] ?? '' ) ),
				'locale'    => self::str( $lang['locale'] ?? $code, $code ),
				'hreflang'  => $this->registry->hreflang( $lang ),
				'rtl'       => ! empty( $lang['rtl'] ),
				'url'       => $url,
				'current'   => $code === $current,
				'available' => $is_live,
				'fallback'  => $fallback,
			);
		}
		// The list every placement draws (WPML's `icl_ls_languages` equivalent). Anything
		// but an array keeps the list as built.
		$filtered = Hooks::filter( 'zero_lingua/switcher/items', $items, $page_on_screen );
		return is_array( $filtered ) ? array_values( $filtered ) : $items;
	}

	/**
	 * The object whose languages the switcher offers — the page on screen, the page a listing stands behind, or
	 * the term of a term archive — as [id, kind], or null for a listing that is no one object.
	 *
	 * @param array{id:int,tail:string}|null $listing ListingPage::onScreen(), as build() asked it
	 * @return array{0:int,1:string}|null
	 */
	private function objectOnScreen( int $page_on_screen, ?array $listing = null ): ?array {
		$post_id = self::pageOnScreen( is_singular(), (int) get_queried_object_id(), $page_on_screen );
		if ( $post_id > 0 ) {
			return array( $post_id, PostAbsent::POST );
		}
		if ( null !== $listing ) {
			return array( $listing['id'], PostAbsent::POST );
		}
		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			return $term instanceof \WP_Term ? array( (int) $term->term_id, PostAbsent::TERM ) : null;
		}
		return null;
	}

	/**
	 * The post whose URLs the switcher offers: WordPress's answer when it has one, the caller's hint only when it
	 * has none (a Bricks `render_element` over REST). Pure.
	 *
	 * @param bool $singular is_singular() for the current request
	 * @param int  $queried  get_queried_object_id() — meaningful only when $singular
	 * @param int  $hint     the caller's page on screen, 0 for none
	 * @return int the post id to build URLs for, 0 for «not a post»
	 */
	public static function pageOnScreen( bool $singular, int $queried, int $hint ): int {
		if ( $singular ) {
			return max( 0, $queried );
		}
		return max( 0, $hint );
	}

	/**
	 * The WooCommerce endpoint on screen as [registered slug, value, Woo's key] (`order-pay`, `21638`,
	 * `order-pay`), or null. Paellas, 12-10: the switcher offered the bare checkout and the order was lost.
	 *
	 * @return array{0:string,1:string,2:string}|null
	 */
	private static function wooEndpoint(): ?array {
		$query = function_exists( 'WC' ) ? WC()->query : null;
		if ( ! is_object( $query ) || ! method_exists( $query, 'get_current_endpoint' ) ) {
			return null;
		}
		$key = self::str( $query->get_current_endpoint() );
		if ( '' === $key ) {
			return null;
		}
		global $wp;
		$qvars = method_exists( $query, 'get_query_vars' ) ? $query->get_query_vars() : array();
		$slug  = is_array( $qvars ) ? self::str( $qvars[ $key ] ?? $key, $key ) : $key;
		$val   = is_object( $wp ) && isset( $wp->query_vars ) && is_array( $wp->query_vars ) ? self::str( $wp->query_vars[ $key ] ?? '' ) : '';
		return array( $slug, $val, $key );
	}

	/**
	 * The endpoint's value as $locale spells it. Only edit-address has one WooCommerce
	 * translates (`facturacion` under es_ES is `billing` under en_US); any other is kept.
	 *
	 * @param array{0:string,1:string,2:string} $endpoint wooEndpoint()
	 */
	private static function endpointValue( array $endpoint, string $locale ): string {
		if ( 'edit-address' !== $endpoint[2] || '' === $endpoint[1] || ! function_exists( 'wc_edit_address_i18n' ) ) {
			return $endpoint[1];
		}
		return self::addressValue( $endpoint[1], self::addressSlugs( determine_locale() ), self::addressSlugs( $locale ) );
	}

	/**
	 * $value, an edit-address slug as $here spells it, as $there spells it; any other kept. Pure.
	 *
	 * @param array<string,string> $here  addressSlugs() of the page's locale
	 * @param array<string,string> $there addressSlugs() of the link's locale
	 */
	public static function addressValue( string $value, array $here, array $there ): string {
		$key = array_search( rawurldecode( $value ), $here, true );
		return false !== $key && isset( $there[ $key ] ) ? $there[ $key ] : $value;
	}

	/**
	 * WooCommerce's edit-address slugs under $locale, read with WordPress' locale switched there and back (the
	 * engine does not follow: no content switch, as SeamCarry).
	 *
	 * @return array<string,string>
	 */
	public static function addressSlugs( string $locale ): array {
		$here = '' === $locale || determine_locale() === $locale;
		LanguageSwitch::suspendFollow();
		$switched = ! $here && switch_to_locale( $locale );
		$slugs    = array();
		foreach ( array( 'billing', 'shipping' ) as $key ) {
			$slugs[ $key ] = $here || $switched ? (string) wc_edit_address_i18n( $key ) : $key;
		}
		if ( $switched ) {
			restore_previous_locale();
		}
		LanguageSwitch::resumeFollow();
		return $slugs;
	}

	/**
	 * @param array<string,mixed>                    $lang
	 * @param int                                    $page_on_screen see pageOnScreen()
	 * @param array{id:int,tail:string}|null         $listing        ListingPage::onScreen(), as build() asked it
	 * @param array{0:string,1:string,2:string}|null $endpoint       wooEndpoint(), as build() asked it
	 */
	private function urlFor( array $lang, int $page_on_screen = 0, ?array $listing = null, ?array $endpoint = null ): string {
		// Every branch builds through LocalizedUrl (raw home, Registry::servesBare()); this
		// method only names WHAT is on screen. Never decide bare-vs-prefixed here.

		$post_id = self::pageOnScreen( is_singular(), (int) get_queried_object_id(), $page_on_screen );
		if ( $post_id > 0 ) {
			$permalink = LinkLocalizer::sourcePermalink( $post_id );
			if ( $permalink ) {
				$url = $this->urls->forPost( $post_id, $lang, $permalink );
				return null !== $endpoint ? $this->urls->forEndpoint( $url, $lang, $endpoint[0], self::endpointValue( $endpoint, self::str( $lang['locale'] ?? '' ) ) ) : $url;
			}
		}

		// A listing a page stands behind: that page's address, the listing's page number kept.
		if ( null !== $listing ) {
			$permalink = LinkLocalizer::sourcePermalink( $listing['id'] );
			if ( $permalink ) {
				return ListingPage::withTail( $this->urls->forPost( $listing['id'], $lang, $permalink ), $listing['tail'] );
			}
		}

		// Term archives: link each language to ITS translated base + term path.
		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				return $this->urls->forTerm( $term, $lang );
			}
		}

		// Generic: the source path through forArchive(), the same walk as
		// LinkLocalizer::localizeArchive(), so switcher and site links never disagree.
		// Router::sourceRequest(), never `$wp->request`: by render time that is the visitor's
		// path again (Router::restoreParsedRequest()), which would offer every language
		// the current one's path.
		return $this->urls->forArchive( Router::sourceRequest(), $lang, UrlBases::kindsOfQuery() );
	}

	/**
	 * @param array<string,mixed>|string $atts
	 */
	public function shortcode( $atts ): string {
		$raw = is_array( $atts ) ? $atts : array();
		if ( array() === $raw ) {
			return $this->render();
		}
		$parsed   = self::optionsFromAtts( shortcode_atts( self::SHORTCODE_ATTS, $raw, 'zero_lingua_switcher' ) );
		$explicit = array();
		foreach ( array_keys( self::SHORTCODE_ATTS ) as $key ) {
			if ( array_key_exists( $key, $raw ) ) {
				$explicit[ $key ] = $parsed[ $key ];
			}
		}
		return $this->render( $explicit );
	}

	/** The shortcode's attributes and their defaults — the panel's popover documents these. */
	public const SHORTCODE_ATTS = array(
		'style'       => 'list',
		'show_flags'  => '1',
		'show_names'  => '1',
		'hide_active' => '0',
	);

	/**
	 * `[zero_lingua_switcher]`'s attributes → the switcher's options. Pure; same shape as
	 * Bricks\SwitcherElement::optionsFrom() — keep in step.
	 *
	 * @param array<string,mixed> $atts already through shortcode_atts()
	 * @return array{style:string,show_flags:bool,show_names:bool,hide_active:bool}
	 */
	public static function optionsFromAtts( array $atts ): array {
		return array(
			'style'       => self::styleFor( self::str( $atts['style'] ?? '' ) ),
			'show_flags'  => '1' === self::str( $atts['show_flags'] ?? '1', '1' ),
			'show_names'  => '1' === self::str( $atts['show_names'] ?? '1', '1' ),
			'hide_active' => '1' === self::str( $atts['hide_active'] ?? '0', '0' ),
		);
	}

	/**
	 * The ONE switcher renderer: shortcode, block, Bricks and Elementor placements map onto it.
	 * Empty $opts inherits SiteOptions::switcher(); explicit keys override site defaults.
	 *
	 * @param array<string,mixed> $opts
	 * @param int                 $page_on_screen
	 */
	public function render( array $opts = array(), int $page_on_screen = 0 ): string {
		$cfg           = SiteOptions::switcher();
		$is_float_slot = 'float' === ( $opts['_slot'] ?? '' );
		$has_explicit  = ! $is_float_slot && array() !== $opts;
		if ( ! $is_float_slot && ! $has_explicit && 'float' === $cfg['position'] && ! $cfg['floatMobile'] && ! SwitcherPreview::active() ) {
			return '';
		}
		$effective = self::mergeOpts( $cfg, $opts, $is_float_slot, $has_explicit );
		$items     = $this->items( $page_on_screen );
		$html      = self::markup( $items, $effective );
		if ( '' !== $html ) {
			$drawn = self::drawn( $items, $effective );
			if ( self::enqueueDesign( $effective, $drawn ) ) {
				$this->floating_printed = true;
			}
		}
		return $html;
	}

	/** @param array<string,mixed> $opts */
	private static function enqueueDesign( array $opts, string $drawn ): bool {
		$designs = 'list' === $drawn ? array() : array( 'auto' === $drawn ? 'dropdown' : $drawn );
		if ( 'float' === ( $opts['position'] ?? 'inline' ) && empty( $opts['_inflow'] ) && 'floating' !== $drawn ) {
			$designs[] = 'floating';
		}
		self::enqueueStyles( ...$designs );
		self::enqueueDynamicAssets( $opts, $drawn, $designs );
		return in_array( 'floating', $designs, true );
	}

	/**
	 * Merge site-wide SwitcherConfig defaults with explicit caller overrides.
	 *
	 * @param array<string,mixed> $cfg
	 * @param array<string,mixed> $opts
	 * @return array<string,mixed>
	 */
	private static function mergeOpts( array $cfg, array $opts, bool $is_float_slot, bool $has_explicit ): array {
		$base = SwitcherConfig::toRenderOpts( $cfg );
		if ( $is_float_slot ) {
			return $base;
		}
		if ( $has_explicit ) {
			$merged = array_merge( $base, $opts );
			if ( ! array_key_exists( 'position', $opts ) ) {
				$merged['position'] = 'inline';
			}
			if ( ! array_key_exists( 'text', $opts ) && array_key_exists( 'show_names', $opts ) ) {
				$merged['text'] = $opts['show_names'] ? ( 'none' === $base['text'] ? 'name' : $base['text'] ) : 'none';
			}
			if ( 'none' === ( $merged['text'] ?? '' ) && ! array_key_exists( 'show_flags', $opts ) ) {
				$merged['show_flags'] = true;
			}
			return $merged;
		}
		if ( 'float' === $cfg['position'] ) {
			if ( $cfg['floatMobile'] ) {
				$base['_inflow'] = true;
			} else {
				$base['position'] = 'inline';
			}
		}
		return $base;
	}

	/**
	 * Enqueue dynamic rules only when used: `auto` breakpoint, `floatMobile`, or custom CSS.
	 *
	 * @param array<string,mixed> $opts
	 * @param list<string>        $designs
	 */
	private static function enqueueDynamicAssets( array $opts, string $drawn, array $designs ): void {
		if ( 'auto' === $drawn && ! wp_style_is( self::STYLE_HANDLE . '-auto', 'registered' ) ) {
			$bp    = self::str( $opts['breakpoint'] ?? SwitcherConfig::DEFAULTS['breakpoint'], SwitcherConfig::DEFAULTS['breakpoint'] );
			$bp_px = max( SwitcherConfig::BP_MIN, min( SwitcherConfig::BP_MAX, self::int( $opts['breakpoint_px'] ?? SwitcherConfig::DEFAULTS['breakpointPx'], SwitcherConfig::DEFAULTS['breakpointPx'] ) ) );
			if ( str_starts_with( $bp, 'var(--' ) ) {
				$css = ".zl-switcher-nav--auto:not(.is-var-ready)>.zl-switcher-dd{display:none}@media (max-width:{$bp_px}px){.zl-switcher-nav--auto:not(.is-var-ready)>.zl-switcher--inline{display:none}.zl-switcher-nav--auto:not(.is-var-ready)>.zl-switcher-dd{display:inline-block}}.zl-switcher-nav--auto.is-var-ready:not(.is-dd)>.zl-switcher-dd{display:none}.zl-switcher-nav--auto.is-var-ready.is-dd>.zl-switcher--inline{display:none}.zl-switcher-nav--auto.is-var-ready.is-dd>.zl-switcher-dd{display:inline-block}";
				self::enqueueAutoVarScript();
			} else {
				$css = ".zl-switcher-nav--auto>.zl-switcher-dd{display:none}@media (max-width:{$bp}){.zl-switcher-nav--auto>.zl-switcher--inline{display:none}.zl-switcher-nav--auto>.zl-switcher-dd{display:inline-block}}";
			}
			wp_register_style( self::STYLE_HANDLE . '-auto', false, array( self::STYLE_HANDLE . '-dropdown' ), null );
			wp_add_inline_style( self::STYLE_HANDLE . '-auto', $css );
			wp_enqueue_style( self::STYLE_HANDLE . '-auto' );
		}
		if ( ! empty( $opts['float_mobile'] ) && 'float' === ( $opts['position'] ?? 'inline' ) && ! wp_style_is( self::STYLE_HANDLE . '-float-mob', 'registered' ) ) {
			$fbp = max( SwitcherConfig::FLOAT_BP_MIN, min( SwitcherConfig::FLOAT_BP_MAX, self::int( $opts['float_bp'] ?? SwitcherConfig::DEFAULTS['floatBp'], SwitcherConfig::DEFAULTS['floatBp'] ) ) );
			$css = ".zl-switcher-nav--float-mob{display:none}@media (max-width:{$fbp}px){.zl-switcher-nav--float-mob{display:block}.zl-switcher-nav--inflow{display:none}}";
			wp_register_style( self::STYLE_HANDLE . '-float-mob', false, array( self::STYLE_HANDLE ), null );
			wp_add_inline_style( self::STYLE_HANDLE . '-float-mob', $css );
			wp_enqueue_style( self::STYLE_HANDLE . '-float-mob' );
		}
		$custom = ! SwitcherPreview::active() && 'custom' === ( $opts['aspect'] ?? 'inherit' ) ? trim( self::str( $opts['css'] ?? '' ) ) : '';
		if ( '' !== $custom && ! wp_style_is( self::STYLE_HANDLE . '-custom', 'registered' ) ) {
			$deps = array( self::STYLE_HANDLE );
			foreach ( $designs as $design ) {
				$deps[] = self::STYLE_HANDLE . '-' . $design;
			}
			wp_register_style( self::STYLE_HANDLE . '-custom', false, $deps, null );
			wp_add_inline_style( self::STYLE_HANDLE . '-custom', self::minify( $custom ) );
			wp_enqueue_style( self::STYLE_HANDLE . '-custom' );
		}
	}

	/** ~10-line inline script loaded only when `auto` breakpoint uses a CSS custom property. */
	private static function enqueueAutoVarScript(): void {
		$handle = 'zl-switcher-bp';
		if ( wp_script_is( $handle, 'registered' ) ) {
			wp_enqueue_script( $handle );
			return;
		}
		$js = '(function(){function px(v,fb){var m;v=String(v||"").trim();if(/^\d+(\.\d+)?$/.test(v))v+="px";if((m=/^(\d+(?:\.\d+)?)(px|r?em)$/i.exec(v)))return parseFloat(m[1])*(m[2].toLowerCase()==="px"?1:(parseFloat(getComputedStyle(document.documentElement).fontSize)||16));return fb;}var raf=0;function run(){raf=0;document.querySelectorAll(\'.zl-switcher-nav--auto[data-zl-bp^="var(--"]\').forEach(function(n){var m=/^var\((--[\w-]+)\)$/.exec(n.dataset.zlBp||"");if(!m)return;var fb=parseInt(n.dataset.zlBpPx||"767",10)||767;var v=getComputedStyle(n).getPropertyValue(m[1]);n.classList.add("is-var-ready");n.classList.toggle("is-dd",window.innerWidth<=px(v,fb));});}run();window.addEventListener("resize",function(){raf=raf||requestAnimationFrame(run);},{passive:true});})();';
		wp_register_script( $handle, false, array(), null, true );
		wp_add_inline_script( $handle, $js );
		wp_enqueue_script( $handle );
	}

	/* ---------------------------------------------------------------------------
	 * THE STYLESHEET. A base every design draws on (assets/frontend.css) and one
	 * sheet per design that adds anything (assets/frontend-<design>.css).
	 * ------------------------------------------------------------------------- */

	/** The base sheet's handle; a design's own is `zl-frontend-<design>`, which depends on it. */
	public const STYLE_HANDLE = 'zl-frontend';

	/**
	 * Put the switcher's CSS for these designs on the page: the base plus each design's sheet, minified and INLINE
	 * (no extra request, only the designs drawn), once per page.
	 */
	public static function enqueueStyles( string ...$designs ): void {
		foreach ( array_merge( array( '' ), $designs ) as $design ) {
			$handle = '' === $design ? self::STYLE_HANDLE : self::STYLE_HANDLE . '-' . $design;
			if ( ! wp_style_is( $handle, 'registered' ) ) {
				$file = ZERO_LINGUA_DIR . 'assets/frontend' . ( '' === $design ? '' : '-' . $design ) . '.css';
				if ( ! is_readable( $file ) ) {
					continue;
				}
				wp_register_style( $handle, false, '' === $design ? array() : array( self::STYLE_HANDLE ), null );
				wp_add_inline_style( $handle, self::minify( (string) file_get_contents( $file ) ) );
			}
			wp_enqueue_style( $handle );
		}
	}

	/**
	 * Comments out, whitespace collapsed. Only safe for our own sheets (no string or url()
	 * carrying a comment marker or meaningful spaces) — not a general minifier. Pure.
	 */
	public static function minify( string $css ): string {
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		$css = (string) preg_replace( '/\s+/', ' ', $css );
		return trim( (string) preg_replace( '/\s*([{};:,>])\s*/', '$1', $css ) );
	}

	/* ---------------------------------------------------------------------------
	 * THE DESIGNS. Four values of ONE option on ONE renderer — never a second
	 * markup path per placement; each door only hands `style` down.
	 * ------------------------------------------------------------------------- */

	/**
	 * The designs the renderer draws. The FIRST is the default and the fallback. `floating` is `list` pinned to a
	 * corner — same markup, the difference is CSS only.
	 */
	public const STYLES = array( 'list', 'toggle', 'dropdown', 'floating' );

	/**
	 * The four designs (short name + explanation): shared by Bricks and Elementor placements;
	 * same msgids as panel.js switcherDesigns() and the block inspector (SwitcherDesignWordsTest).
	 *
	 * @return array<string,array{0:string,1:string}> design => [name, explanation], escaped
	 */
	public static function designs(): array {
		return array(
			'list'     => array( esc_html__( 'list', 'zero-lingua' ), esc_html__( 'every language, side by side.', 'zero-lingua' ) ),
			'dropdown' => array( esc_html__( 'dropdown', 'zero-lingua' ), esc_html__( 'the current language opens the rest.', 'zero-lingua' ) ),
			'toggle'   => array( esc_html__( 'toggle', 'zero-lingua' ), esc_html__( 'one control to the other language; with three or more languages it draws the list.', 'zero-lingua' ) ),
			'floating' => array( esc_html__( 'floating', 'zero-lingua' ), esc_html__( 'the list, pinned to a corner of the window.', 'zero-lingua' ) ),
		);
	}

	/**
	 * The design a caller asked for, or the list. Pure. An unknown value (a typo) falls
	 * back to `list`, never to nothing: a hole in a header goes unnoticed.
	 */
	public static function styleFor( string $asked ): string {
		$asked = strtolower( trim( $asked ) );
		return in_array( $asked, self::STYLES, true ) ? $asked : self::STYLES[0];
	}

	/**
	 * The switcher's markup, from items already resolved. Pure.
	 *
	 * @param array<int,array<string,mixed>> $items Switcher::items()
	 * @param array<string,mixed>            $opts
	 */
	public static function markup( array $items, array $opts = array() ): string {
		$show_flags  = (bool) ( $opts['show_flags'] ?? true );
		$text        = self::textMode( $opts );
		$hide_active = (bool) ( $opts['hide_active'] ?? false );
		$style       = self::drawn( $items, $opts );
		$offered     = self::offered( $items );
		$others      = array_values( array_filter( $offered, static fn( array $i ): bool => empty( $i['current'] ) ) );

		// The toggle goes to the other language; it never shows the current one.
		$shown = ( 'toggle' === $style || $hide_active ) ? $others : $offered;

		// Nothing to offer is '' — an empty <ul> is an empty landmark and a stray box.
		if ( array() === $shown ) {
			return '';
		}

		$extra = self::positionClasses( $opts );

		if ( 'toggle' === $style ) {
			return self::nav( $style, self::link( $shown[0], $show_flags, $text, 'zl-switcher__toggle' ), $extra );
		}

		if ( 'auto' === $style ) {
			$bp    = self::str( $opts['breakpoint'] ?? SwitcherConfig::DEFAULTS['breakpoint'], SwitcherConfig::DEFAULTS['breakpoint'] );
			$attrs = array( 'data-zl-bp' => $bp );
			if ( str_starts_with( $bp, 'var(--' ) ) {
				$attrs['data-zl-bp-px'] = (string) self::int( $opts['breakpoint_px'] ?? SwitcherConfig::DEFAULTS['breakpointPx'], SwitcherConfig::DEFAULTS['breakpointPx'] );
			}
			$inline = self::listOf( $shown, $show_flags, $text, 'zl-switcher zl-switcher--inline' );
			$dd     = '<details class="zl-switcher-dd"><summary class="zl-switcher__summary">'
				. self::summary( $items, $show_flags, $text ) . '</summary>' . self::listOf( $shown, $show_flags, $text ) . '</details>';
			return self::nav( $style, $inline . $dd, $extra, $attrs );
		}

		$list = self::listOf( $shown, $show_flags, $text );

		if ( 'dropdown' === $style ) {
			// Native <details>/<summary>, zero JS; summary is always the current language.
			return self::nav(
				$style,
				'<details class="zl-switcher-dd"><summary class="zl-switcher__summary">'
				. self::summary( $items, $show_flags, $text ) . '</summary>' . $list . '</details>',
				$extra
			);
		}

		return self::nav( $style, $list, $extra );
	}

	/**
	 * The design markup() draws: `auto` when requested, else the design asked for (toggle falls
	 * back to `list` unless there is exactly one other offered language). Pure.
	 *
	 * @param array<int,array<string,mixed>> $items Switcher::items()
	 * @param array<string,mixed>            $opts
	 */
	public static function drawn( array $items, array $opts = array() ): string {
		$asked = strtolower( trim( self::str( $opts['style'] ?? '' ) ) );
		if ( 'auto' === $asked ) {
			return 'auto';
		}
		$style = self::styleFor( $asked );
		if ( 'toggle' !== $style ) {
			return $style;
		}
		$others = array_filter( self::offered( $items ), static fn( array $i ): bool => empty( $i['current'] ) );
		return 1 === count( $others ) ? 'toggle' : 'list';
	}

	/**
	 * Resolve text display mode (`name` | `code` | `none`), staying compatible with `show_names`.
	 *
	 * @param array<string,mixed> $opts
	 */
	private static function textMode( array $opts ): string {
		if ( isset( $opts['text'] ) && is_string( $opts['text'] ) && in_array( $opts['text'], SwitcherConfig::TEXTS, true ) ) {
			return $opts['text'];
		}
		return array_key_exists( 'show_names', $opts ) && ! $opts['show_names'] ? 'none' : 'name';
	}

	/**
	 * Extra `<nav>` classes for global floating position and mobile-only floating mode.
	 *
	 * @param array<string,mixed> $opts
	 * @return list<string>
	 */
	private static function positionClasses( array $opts ): array {
		if ( 'float' !== ( $opts['position'] ?? 'inline' ) ) {
			return array();
		}
		if ( ! empty( $opts['_inflow'] ) ) {
			return array( 'zl-switcher-nav--inflow' );
		}
		$raw_corner = self::str( $opts['corner'] ?? '' );
		$corner     = in_array( $raw_corner, SwitcherConfig::CORNERS, true ) ? $raw_corner : SwitcherConfig::DEFAULTS['corner'];
		$classes = array( 'zl-switcher-nav--float', 'zl-switcher-nav--c-' . $corner );
		if ( ! empty( $opts['float_mobile'] ) ) {
			$classes[] = 'zl-switcher-nav--float-mob';
		}
		return $classes;
	}

	/**
	 * What the switcher may offer at all: items() marked available (Registry::isLive()).
	 *
	 * @param array<int,array<string,mixed>> $items
	 * @return array<int,array<string,mixed>>
	 */
	private static function offered( array $items ): array {
		return array_values( array_filter( $items, static fn( array $i ): bool => ! empty( $i['available'] ) ) );
	}

	/**
	 * What a closed dropdown says: the current language, or «Language» when none is current.
	 *
	 * @param array<int,array<string,mixed>> $items
	 */
	private static function summary( array $items, bool $show_flags, string $text ): string {
		foreach ( $items as $item ) {
			if ( ! empty( $item['current'] ) ) {
				$label = self::label( $item, $show_flags, $text );
				return '' === $label ? esc_html( self::str( $item['name'] ?? '' ) ) : $label;
			}
		}
		return esc_html__( 'Language', 'zero-lingua' );
	}

	/**
	 * The labelled group every design is wrapped in; `translate="no"` keeps it out of the HTML seam.
	 *
	 * @param list<string>         $extra_classes
	 * @param array<string,string> $attrs
	 */
	private static function nav( string $style, string $inner, array $extra_classes = array(), array $attrs = array() ): string {
		$classes = array_merge( array( 'zl-switcher-nav', 'zl-switcher-nav--' . $style ), $extra_classes );
		$extra   = '';
		foreach ( $attrs as $k => $v ) {
			$extra .= ' ' . $k . '="' . esc_attr( $v ) . '"';
		}
		return '<nav class="' . esc_attr( implode( ' ', $classes ) ) . '"' . $extra . ' translate="no" aria-label="'
			. esc_attr__( 'Language', 'zero-lingua' ) . '">' . $inner . '</nav>';
	}

	/**
	 * @param array<int,array<string,mixed>> $items already filtered to what is shown
	 */
	private static function listOf( array $items, bool $show_flags, string $text, string $class = 'zl-switcher' ): string {
		$out = '<ul class="' . esc_attr( $class ) . '">';
		foreach ( $items as $item ) {
			$cls  = 'zl-switcher__item'
				. ( ! empty( $item['current'] ) ? ' is-current' : '' )
				. ( ! empty( $item['fallback'] ) ? ' is-unavailable' : '' );
			$out .= '<li class="' . $cls . '">' . self::link( $item, $show_flags, $text ) . '</li>';
		}
		return $out . '</ul>';
	}

	/**
	 * One language's link. `href` stays FIRST; `translate="no"` keeps the native name intact.
	 *
	 * @param array<string,mixed> $item
	 */
	private static function link( array $item, bool $show_flags, string $text, string $class = '' ): string {
		$name     = self::str( $item['name'] ?? '' );
		$label    = self::label( $item, $show_flags, $text );
		$tag      = esc_attr( self::str( $item['hreflang'] ?? $item['code'] ?? '' ) );
		$fallback = ! empty( $item['fallback'] );
		if ( $fallback ) {
			$class = '' === $class ? 'is-unavailable' : $class . ' is-unavailable';
		}
		$extra = ! empty( $item['current'] ) ? ' aria-current="true"' : '';
		if ( $fallback ) {
			/* translators: %s: language name in that language, e.g. "Català" */
			$note   = sprintf( __( 'Not available on this page — go to %s home', 'zero-lingua' ), $name );
			$extra .= ' title="' . esc_attr( $note ) . '" aria-description="' . esc_attr( $note ) . '"';
		}
		return sprintf(
			'<a href="%s"%s hreflang="%s" lang="%s" translate="no"%s>%s</a>',
			esc_url( self::str( $item['url'] ?? '' ) ),
			'' === $class ? '' : ' class="' . esc_attr( $class ) . '"',
			$tag,
			$tag,
			$extra,
			'' === $label ? esc_html( $name ) : $label
		);
	}

	/**
	 * Flag, name or code, or both. Empty when nothing would print so callers fall back to name.
	 *
	 * @param array<string,mixed> $item
	 */
	private static function label( array $item, bool $show_flags, string $text ): string {
		$name  = self::str( $item['name'] ?? '' );
		$flag  = self::str( $item['flag'] ?? '' );
		$label = '';
		if ( $show_flags && '' !== $flag ) {
			$label .= '<img class="zl-flag" src="' . esc_url( $flag ) . '" alt="'
				. esc_attr( 'none' === $text ? $name : '' ) . '" width="20" height="15" decoding="async" /> ';
		}
		if ( 'name' === $text ) {
			$label .= esc_html( $name );
		} elseif ( 'code' === $text ) {
			$label .= esc_html( strtoupper( self::str( $item['code'] ?? $name, $name ) ) );
		}
		return $label;
	}

	private static function str( mixed $value, string $fallback = '' ): string {
		return is_scalar( $value ) ? (string) $value : $fallback;
	}

	private static function int( mixed $value, int $fallback = 0 ): int {
		return is_numeric( $value ) ? (int) $value : $fallback;
	}
}
