<?php
/**
 * What is translatable in an Elementor document: curated allow-list by widgetType + path (Free 4.2.4
 * verified in live code + Pro standard subset under Box C, L27155), media & external-link paths,
 * NoTranslate subtree refusal, __dynamic__ dead-text skip + tag affixes, and WYSIWYG paragraph split.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Elementor;

use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Builders\Probe;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Translate\ClassicContent;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\NoTranslate;

final class Frontier {

	/**
	 * Displayable prose by widgetType and path (`[]` = repeater item). Values are `'text'` or `'html'`.
	 * Includes Free 4.2.4 widgets and the standard Elementor Pro subset (Box C, docs/INTEGRATIONS.md).
	 *
	 * @var array<string,array<string,string>>
	 */
	public const ALLOW = array(
		// ── Elementor Free 4.2.4 (verified against includes/widgets/ & modules/nested-*/) ──
		'heading'              => array( 'title' => 'text' ),
		'text-editor'          => array( 'editor' => 'html' ),
		'button'               => array( 'text' => 'text' ),
		'image'                => array( 'caption' => 'text' ),
		'image-box'            => array( 'title_text' => 'text', 'description_text' => 'text' ),
		'icon-box'             => array( 'title_text' => 'text', 'description_text' => 'text' ),
		'icon-list'            => array( 'icon_list[].text' => 'text' ),
		'accordion'            => array( 'tabs[].tab_title' => 'text', 'tabs[].tab_content' => 'html' ),
		'tabs'                 => array( 'tabs[].tab_title' => 'text', 'tabs[].tab_content' => 'html' ),
		'toggle'               => array( 'tabs[].tab_title' => 'text', 'tabs[].tab_content' => 'html' ),
		'nested-accordion'     => array( 'items[].item_title' => 'text' ),
		'nested-tabs'          => array( 'tabs[].tab_title' => 'text' ),
		'alert'                => array( 'alert_title' => 'text', 'alert_description' => 'text' ),
		'counter'              => array( 'prefix' => 'text', 'suffix' => 'text', 'title' => 'text' ),
		'progress'             => array( 'title' => 'text', 'inner_text' => 'text' ),
		'testimonial'          => array( 'testimonial_content' => 'text', 'testimonial_name' => 'text', 'testimonial_job' => 'text' ),
		'divider'              => array( 'text' => 'text' ),
		'star-rating'          => array( 'title' => 'text' ),
		'image-carousel'       => array( 'carousel_name' => 'text' ),

		// ── Elementor Pro standard subset (Box C — unit-fixture verified, pending live Pro lab) ──
		'form'                 => array(
			'form_fields[].field_label'     => 'text',
			'form_fields[].placeholder'     => 'text',
			'form_fields[].field_options'   => 'text',
			'form_fields[].field_html'      => 'html',
			'form_fields[].acceptance_text' => 'text',
			'step_next_label'               => 'text',
			'step_previous_label'           => 'text',
			'button_text'                   => 'text',
			'success_message'               => 'text',
			'error_message'                 => 'text',
			'required_field_message'        => 'text',
			'invalid_message'               => 'text',
		),
		'slides'               => array(
			'slides[].heading'     => 'text',
			'slides[].description' => 'text',
			'slides[].button_text' => 'text',
		),
		'call-to-action'       => array(
			'title'        => 'text',
			'description'  => 'text',
			'button'       => 'text',
			'ribbon_title' => 'text',
		),
		'price-table'          => array(
			'heading'                  => 'text',
			'sub_heading'              => 'text',
			'period'                   => 'text',
			'features_list[].item_text' => 'text',
			'button_text'              => 'text',
			'footer_additional_info'   => 'text',
			'ribbon_title'             => 'text',
		),
		'price-list'           => array(
			'price_list[].title'            => 'text',
			'price_list[].item_description' => 'text',
		),
		'flip-box'             => array(
			'title_text_a'       => 'text',
			'description_text_a' => 'text',
			'title_text_b'       => 'text',
			'description_text_b' => 'text',
			'button_text'        => 'text',
		),
		'animated-headline'    => array(
			'before_text'      => 'text',
			'highlighted_text' => 'text',
			'rotating_text'    => 'text',
			'after_text'       => 'text',
		),
		'blockquote'           => array(
			'blockquote_content' => 'text',
			'author_name'        => 'text',
			'tweet_button_label' => 'text',
		),
		'testimonial-carousel' => array(
			'slides[].content' => 'text',
			'slides[].name'    => 'text',
			'slides[].title'   => 'text',
		),
		'reviews'              => array(
			'slides[].content' => 'text',
			'slides[].name'    => 'text',
			'slides[].title'   => 'text',
		),
		'posts'                => array(
			'classic_read_more_text'          => 'text',
			'cards_read_more_text'            => 'text',
			'pagination_prev_label'           => 'text',
			'pagination_next_label'           => 'text',
			'load_more_button_text'           => 'text',
			'load_more_no_posts_custom_message' => 'text',
			'nothing_found_message'           => 'text',
		),
		'archive-posts'        => array(
			'classic_read_more_text'          => 'text',
			'cards_read_more_text'            => 'text',
			'pagination_prev_label'           => 'text',
			'pagination_next_label'           => 'text',
			'load_more_button_text'           => 'text',
			'load_more_no_posts_custom_message' => 'text',
			'nothing_found_message'           => 'text',
		),
		'loop-grid'            => array(
			'pagination_prev_label'           => 'text',
			'pagination_next_label'           => 'text',
			'load_more_button_text'           => 'text',
			'load_more_no_posts_custom_message' => 'text',
			'nothing_found_message'           => 'text',
		),
		'loop-carousel'        => array( 'nothing_found_message' => 'text' ),
		'search-form'          => array( 'placeholder' => 'text', 'submit_button_text' => 'text' ),
		'search'               => array( 'placeholder' => 'text', 'submit_button_text' => 'text' ),
		'table-of-contents'    => array( 'title' => 'text' ),
		'countdown'            => array(
			'label_days'          => 'text',
			'label_hours'         => 'text',
			'label_minutes'       => 'text',
			'label_seconds'       => 'text',
			'message_after_expire' => 'text',
		),
		'hotspot'              => array(
			'hotspot[].hotspot_label'           => 'text',
			'hotspot[].hotspot_tooltip_content' => 'html',
		),
		'login'                => array(
			'user_label'           => 'text',
			'user_placeholder'     => 'text',
			'password_label'       => 'text',
			'password_placeholder' => 'text',
			'button_text'          => 'text',
			'label_remember_me'    => 'text',
			'label_lost_password'  => 'text',
		),
	);

	/**
	 * Widgets belonging to Elementor Pro (Box C): expected absent on a Free-only lab.
	 *
	 * @var list<string>
	 */
	public const PRO_WIDGETS = array(
		'form', 'slides', 'call-to-action', 'price-table', 'price-list', 'flip-box',
		'animated-headline', 'blockquote', 'testimonial-carousel', 'reviews', 'posts',
		'archive-posts', 'loop-grid', 'loop-carousel', 'search-form', 'search',
		'table-of-contents', 'countdown', 'hotspot', 'login',
		'gallery', 'media-carousel', 'theme-site-logo',
	);

	/**
	 * Media controls (`'single'` = `{id, url}`, `'gallery'` = list of `{id, url}`, also in `[].` repeaters).
	 * Section/container CSS backgrounds are excluded because they live in shared `Post_CSS` (NOT_YET).
	 *
	 * @var array<string,array<string,string>>
	 */
	public const MEDIA = array(
		// ── Elementor Free 4.2.4 ──
		'image'                => array( 'image' => 'single' ),
		'image-box'            => array( 'image' => 'single' ),
		'testimonial'          => array( 'testimonial_image' => 'single' ),
		'image-gallery'        => array( 'wp_gallery' => 'gallery' ),
		'image-carousel'       => array( 'carousel' => 'gallery' ),
		'video'                => array( 'image_overlay' => 'single', 'poster' => 'single' ),
		// ── Elementor Pro standard subset (Box C, L27155) ──
		'call-to-action'       => array( 'bg_image' => 'single', 'graphic_image' => 'single' ),
		'gallery'              => array( 'gallery' => 'gallery', 'galleries[].multiple_gallery' => 'gallery' ),
		'media-carousel'       => array( 'slides[].image' => 'single' ),
		'slides'               => array( 'slides[].background_image' => 'single' ),
		'hotspot'              => array( 'image' => 'single' ),
		'theme-site-logo'      => array( 'image' => 'single' ),
		'price-list'           => array( 'price_list[].image' => 'single' ),
		'flip-box'             => array( 'image' => 'single' ),
		'testimonial-carousel' => array( 'slides[].image' => 'single' ),
		'reviews'              => array( 'slides[].image' => 'single' ),
	);

	/**
	 * Link URL paths overridable per language when external (`! HomeUrl::owns($url)`).
	 * Internal links are localized by `Frontend\ServedLinks`.
	 *
	 * @var array<string,list<string>>
	 */
	public const LINKS = array(
		'heading'        => array( 'link.url' ),
		'button'         => array( 'link.url' ),
		'image'          => array( 'link.url' ),
		'image-box'      => array( 'link.url' ),
		'icon-box'       => array( 'link.url' ),
		'icon-list'      => array( 'icon_list[].link.url' ),
		'testimonial'    => array( 'link.url' ),
		'image-carousel' => array( 'link.url' ),
		'icon'           => array( 'link.url' ),
		'social-icons'   => array( 'social_icon_list[].link.url' ),
		'slides'         => array( 'slides[].link.url' ),
		'call-to-action' => array( 'link.url' ),
		'price-table'    => array( 'link.url' ),
		'price-list'     => array( 'price_list[].link.url' ),
		'flip-box'       => array( 'link.url' ),
	);

	/** Custom-attribute names (`_attributes` lines `key|value`) whose values are visitor prose. */
	public const TEXT_ATTRS = array( 'aria-label', 'aria-description', 'title', 'alt', 'placeholder' );

	public static function isTextAttr( string $name ): bool {
		$lower = strtolower( trim( $name ) );
		return in_array( $lower, self::TEXT_ATTRS, true ) || \ZeroLingua\Translate\Extractor::isZlTextAttr( $lower );
	}

	/** Dynamic tag settings keys that carry author-written prose affixes or fallbacks. */
	public const DYNAMIC_TEXT_KEYS = array( 'before', 'after', 'fallback' );

	/**
	 * Denied keys on claimed widgets (style, layout, behaviour, IDs, email/service config, numbers).
	 *
	 * @var list<string>
	 */
	public const DENY = array(
		'header_size', 'size', 'drop_cap', 'button_css_id', 'button_type', 'caption_source',
		'image_size', 'link_to', 'title_size', 'position', 'selected_icon', 'view',
		'title_html_tag', 'faq_schema', 'type', 'element_css_id', 'element_id', 'alert_type',
		'show_dismiss', 'starting_number', 'ending_number', 'thousand_separator_char',
		'progress_type', 'display_percentage', 'style', 'look', 'html_tag', 'rating_scale',
		'rating', 'star_style', 'navigation', 'slides_to_show', 'gallery_link', 'gallery_rand',
		'shape', '_element_id', '_css_classes', 'css_classes', '_element_cache', 'custom_css',
		'__globals__', '__dynamic__', 'custom_id', 'redirect_to', 'webhooks', 'field_value',
		'price', 'currency_symbol', 'currency_symbol_custom', 'original_price', 'youtube_url',
		'vimeo_url', 'address', 'shortcode', 'anchor', 'html', 'css_id', 'link', 'image',
		'wp_gallery', 'carousel', 'testimonial_image', 'align', 'text_align', 'icon_align',
		'image_position', 'open_lightbox', 'hover_animation', 'duration', 'thousand_separator',
		'percent', 'title_tag', 'description_size', 'icon_position', 'space_between',
		'caption_type', 'slides_to_scroll', 'image_stretch', 'autoplay', 'pause_on_hover',
		'pause_on_interaction', 'autoplay_speed', 'infinite', 'effect', 'speed', 'direction',
		'lazyload', 'gallery_columns', 'thumbnail_size', 'order_by', 'divider_position',
		'icon_view', 'text_position', 'unmarked_star_style', 'rating_value', 'default_state',
		'max_questions', 'tabs_direction', 'tabs_justify_horizontal', 'tabs_justify_vertical',
		'breakpoint_selector', 'horizontal_scroll', 'title_text_align', 'selected_active_icon',
		'icon_indent', 'button_icon_align', 'selected_icon_active', 'testimonial_image_position',
		'testimonial_alignment', 'add_element', 'css_classes', 'custom_attributes',
		'add_element_id', 'items[].element_css_id', 'tabs[].element_id', 'tabs[].tab_css_id',
		'icon_list[].link', 'social_icon_list[].link', 'social_icon_list[].social_icon',
		'social_icon_list[].item_icon_color', 'social_icon_list[].item_icon_primary_color',
		'social_icon_list[].item_icon_secondary_color',
	);

	/**
	 * Denied patterns: Elementor responsive suffixes (`_tablet`, `_mobile`, ...) and style/layout keys.
	 *
	 * @var list<string>
	 */
	public const DENY_PATTERNS = array(
		'#_(tablet|mobile|laptop|widescreen)(_extra)?$#',
		'#^(margin|padding|border|background|typography|box_shadow|text_shadow|z_index|motion_fx|sticky|hide_|_margin|_padding|_border|_background|_animation|_transform|_position|_offset)#',
		'#^email_#',
		'#_(color|size|width|height|align|position|spacing|gap|radius|border|shadow|icon|image|url|id|tag|type|class|classes|css|animation|duration|delay|offset|scale|opacity|speed|direction|order|columns|ratio|style|unit|units|dimension|custom_dimension|weight|transform|decoration|indent)$#',
		'#_video_link$#',
		'#^_#',
	);

	/** Supported Elementor 4.2.4 Atomic Widgets V4 (handled lazily by AtomicBridge). */
	public const ATOMIC_WIDGETS = array( 'e-heading', 'e-paragraph', 'e-button', 'e-image' );

	/** Declared limits painted in the panel when Elementor is active (Box C & CSS backgrounds). */
	public const NOT_YET = array(
		'css-backgrounds' => 'Elementor background images live in compiled CSS and stay shared across languages',
	);

	/** One-sentence panel note when the installed Elementor is below MIN_VERSION. */
	public static function belowFloor( string $version, string $floor ): string {
		return sprintf(
			'Elementor widgets are not listed on this site: the Elementor integration needs Elementor %1$s or newer, and this site runs %2$s. Everything else (pages, menus, terms, SEO, the switcher) is translated as usual.',
			$floor,
			'' === $version ? 'an older Elementor' : 'Elementor ' . $version
		);
	}

	/**
	 * One-sentence panel note when Builders\Probe paused one or more Elementor surfaces.
	 *
	 * @param list<string> $surfaces Elementor surface names currently off (`elementor-core`, `elementor-switcher`).
	 */
	public static function probePaused( string $version, array $surfaces ): string {
		$what = in_array( 'elementor-core', $surfaces, true )
			? 'Elementor widget translation is paused'
			: 'The Elementor Language switcher widget is paused';
		return sprintf(
			'%1$s because %2$s changed an internal symbol Zerø Lingua relies on. Everything else is still translated, and updating Zerø Lingua brings it back.',
			$what,
			'' === $version ? 'this Elementor update' : 'Elementor ' . $version
		);
	}

	/**
	 * What the panel says about Elementor on this site: empty when absent, belowFloor() under the
	 * floor, probePaused() when the probe turned off a surface, or NOT_YET when active.
	 *
	 * @return list<string>
	 */
	public static function notes(): array {
		if ( ! Documents::present() ) {
			return array();
		}
		if ( ! Documents::active() ) {
			return array( self::belowFloor( Documents::version(), Documents::MIN_VERSION ) );
		}
		$paused = array_values( array_filter( array( 'elementor-core', 'elementor-switcher' ), static fn( string $s ): bool => Probe::off( $s ) ) );
		if ( array() !== $paused ) {
			return array( self::probePaused( Documents::version(), $paused ) );
		}
		return array(
			function_exists( '__' )
				? __( 'Elementor background images live in compiled CSS and stay shared across languages', 'zero-lingua' )
				: self::NOT_YET['css-backgrounds'],
		);
	}

	/** Fingerprint of the frontier tables for Core\Recollector (triggers batched re-collect on change). */
	public static function shape(): string {
		return md5( (string) json_encode( array( self::ALLOW, self::ATOMIC_WIDGETS, self::MEDIA, self::LINKS, self::TEXT_ATTRS, self::DENY, self::DENY_PATTERNS ) ) );
	}

	/** Is $path denied by name or responsive/style pattern? (Not called for `_attributes`.) */
	public static function denies( string $path ): bool {
		if ( in_array( $path, self::DENY, true ) ) {
			return true;
		}
		foreach ( self::DENY_PATTERNS as $rx ) {
			if ( 1 === preg_match( $rx, $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Is $path claimed as translatable prose on $widget? Enforces widget-specific conditions
	 * (`image.caption` only when `caption_source === 'custom'`).
	 *
	 * @param array<string,mixed> $settings Widget settings (root).
	 */
	public static function allows( string $widget, string $path, array $settings = array() ): bool {
		if ( ! isset( self::ALLOW[ $widget ][ $path ] ) ) {
			return false;
		}
		if ( 'image' === $widget && 'caption' === $path ) {
			return 'custom' === ( $settings['caption_source'] ?? '' );
		}
		return true;
	}

	/** Is this claimed path rich text (`WYSIWYG`), split by paragraph? */
	public static function isHtml( string $widget, string $path ): bool {
		return 'html' === ( self::ALLOW[ $widget ][ $path ] ?? '' );
	}

	/**
	 * Is media control $path active on $widget for $settings?
	 *
	 * @param array<string,mixed> $settings Widget settings (root).
	 */
	public static function allowsMedia( string $widget, string $path, array $settings = array() ): bool {
		if ( ! isset( self::MEDIA[ $widget ][ $path ] ) ) {
			return false;
		}
		if ( 'video' === $widget && 'image_overlay' === $path ) {
			return 'yes' === ( $settings['show_image_overlay'] ?? '' );
		}
		if ( 'video' === $widget && 'poster' === $path ) {
			return 'hosted' === ( $settings['video_type'] ?? '' );
		}
		if ( ( 'call-to-action' === $widget && 'graphic_image' === $path ) || ( 'flip-box' === $widget && 'image' === $path ) ) {
			return ! isset( $settings['graphic_element'] ) || 'image' === $settings['graphic_element'];
		}
		if ( 'gallery' === $widget && 'gallery' === $path ) {
			return 'multiple' !== ( $settings['gallery_type'] ?? '' );
		}
		if ( 'gallery' === $widget && 'galleries[].multiple_gallery' === $path ) {
			return 'multiple' === ( $settings['gallery_type'] ?? '' );
		}
		return true;
	}

	/**
	 * Does this node say `translate="no"` (`_css_classes`, `css_classes`, `_attributes` `translate|no`)?
	 * When true, both extraction and serving skip this node and its entire `elements[]` subtree.
	 *
	 * @param array<string,mixed> $node
	 */
	public static function refuses( array $node ): bool {
		$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
		if ( NoTranslate::says( null, $settings['_css_classes'] ?? null ) || NoTranslate::says( null, $settings['css_classes'] ?? null ) ) {
			return true;
		}
		if ( is_string( $settings['_attributes'] ?? null ) && '' !== trim( $settings['_attributes'] ) ) {
			foreach ( self::parseAttributeLines( $settings['_attributes'] ) as $attr ) {
				if ( 'translate' === strtolower( $attr['name'] ) && NoTranslate::says( $attr['value'], null ) ) {
					return true;
				}
			}
		}
		if ( ( isset( $settings['attributes']['$$type'] ) || isset( $settings['classes']['$$type'] ) ) && AtomicBridge::refuses( $settings ) ) {
			return true;
		}
		if ( is_array( $settings['attributes'] ?? null ) && ! isset( $settings['attributes']['$$type'] ) ) {
			foreach ( $settings['attributes'] as $attr ) {
				if ( is_array( $attr ) && 'translate' === strtolower( trim( (string) ( $attr['key'] ?? $attr['name'] ?? '' ) ) ) && NoTranslate::says( $attr['value'] ?? null, null ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * True when this node uses Atomic V4 widgets or V4 typed `attributes` (keeps V3 at 0 autoload).
	 *
	 * @param array<string,mixed> $node
	 */
	public static function hasAtomic( array $node ): bool {
		$type = is_string( $node['widgetType'] ?? null ) && '' !== $node['widgetType']
			? $node['widgetType']
			: ( is_string( $node['elType'] ?? null ) ? $node['elType'] : '' );
		if ( in_array( $type, self::ATOMIC_WIDGETS, true ) ) {
			return true;
		}
		return is_array( $node['settings'] ?? null ) && is_array( $node['settings']['attributes'] ?? null ) && isset( $node['settings']['attributes']['$$type'] );
	}

	/**
	 * Every displayable prose string in ONE node's settings (not its children): claimed paths,
	 * `_attributes` prose lines, `__dynamic__` tag affixes, and Atomic V4 props when present.
	 *
	 * @param array<string,mixed> $node
	 * @return list<array{path:string,value:string,kind:string}>
	 */
	public static function stringsIn( array $node ): array {
		$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
		if ( array() === $settings || self::refuses( $node ) ) {
			return array();
		}
		if ( self::hasAtomic( $node ) ) {
			return AtomicBridge::stringsIn( $node );
		}
		$widget = is_string( $node['widgetType'] ?? null ) ? $node['widgetType'] : '';
		$out    = array();
		if ( '' !== $widget && isset( self::ALLOW[ $widget ] ) ) {
			self::walkText( $widget, $settings, $settings, '', $out );
		}
		if ( '' !== $widget && isset( self::MEDIA[ $widget ] ) ) {
			foreach ( self::mediaEntriesIn( $widget, $settings ) as $found ) {
				$entry = $found['entry'];
				$id    = is_numeric( $entry['id'] ?? null ) ? (int) $entry['id'] : 0;
				$raw   = is_string( $entry['url'] ?? null ) ? trim( $entry['url'] ) : '';
				$alt   = is_string( $entry['alt'] ?? null ) ? trim( $entry['alt'] ) : '';
				if ( 0 === $id && '' !== $alt && '' !== $raw && ! self::isPlaceholderUrl( $raw ) ) {
					$out[] = array( 'path' => $found['path'] . '.alt', 'value' => $alt, 'kind' => 'text' );
				}
			}
		}
		if ( is_string( $settings['_attributes'] ?? null ) && '' !== trim( $settings['_attributes'] ) ) {
			foreach ( self::parseAttributeLines( $settings['_attributes'] ) as $attr ) {
				if ( self::isTextAttr( $attr['name'] ) && '' !== trim( $attr['value'] ) ) {
					$out[] = array( 'path' => '_attributes', 'value' => $attr['value'], 'kind' => 'text' );
				}
			}
		}
		self::collectDynamicAffixes( $widget, $settings, '', $out );
		return $out;
	}

	/**
	 * Split one claimed value into storage/serving units (paragraph-split for `html`, whole for `text`).
	 *
	 * @return list<string>
	 */
	public static function pieces( string $kind, string $value ): array {
		if ( 'html' !== $kind ) {
			return array( $value );
		}
		return array_map( static fn( array $span ): string => substr( $value, $span[0], $span[1] ), ClassicContent::spans( $value ) );
	}

	/**
	 * Rewrite one claimed value using $one (paragraph-by-paragraph for `html`, whole for `text`).
	 *
	 * @param callable(string):(?string) $one
	 */
	public static function rewrite( string $kind, string $value, callable $one ): string {
		if ( 'html' === $kind ) {
			return ClassicContent::swap( $value, $one );
		}
		$out = $one( $value );
		return is_string( $out ) ? $out : $value;
	}

	/**
	 * All prose pieces across an entire nested Elementor tree, honouring `NoTranslate` subtrees.
	 *
	 * @param array<int,array<string,mixed>> $tree
	 * @return list<string>
	 */
	public static function piecesInTree( array $tree ): array {
		$out = array();
		self::walkTree(
			$tree,
			static function ( array $node ) use ( &$out ): void {
				foreach ( self::stringsIn( $node ) as $found ) {
					array_push( $out, ...self::pieces( $found['kind'], $found['value'] ) );
				}
			}
		);
		return $out;
	}

	/**
	 * Canonical media URLs across an entire nested Elementor tree (excluding placeholders & dynamic).
	 *
	 * @param array<int,array<string,mixed>> $tree
	 * @return list<string>
	 */
	public static function mediaUrlsInTree( array $tree, MediaLibrary $media ): array {
		$out = array();
		self::walkTree(
			$tree,
			static function ( array $node ) use ( $media, &$out ): void {
				foreach ( self::mediaUrlsIn( $node, $media ) as $url ) {
					$out[ $url ] = true;
				}
			}
		);
		return array_keys( $out );
	}

	/**
	 * Canonical media URLs owned by ONE Elementor widget node.
	 *
	 * @param array<string,mixed> $node
	 * @return list<string>
	 */
	public static function mediaUrlsIn( array $node, MediaLibrary $media ): array {
		if ( self::refuses( $node ) ) {
			return array();
		}
		if ( 'e-image' === ( $node['widgetType'] ?? '' ) || 'e-image' === ( $node['elType'] ?? '' ) ) {
			return AtomicBridge::mediaUrlsIn( $node, $media );
		}
		$widget   = is_string( $node['widgetType'] ?? null ) ? $node['widgetType'] : '';
		$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
		if ( '' === $widget || ! isset( self::MEDIA[ $widget ] ) ) {
			return array();
		}
		$out = array();
		foreach ( self::mediaEntriesIn( $widget, $settings ) as $found ) {
			$url = self::mediaUrlOf( $found['entry'], $media );
			if ( '' !== $url ) {
				$out[ $url ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Active non-dynamic image entries (`{id, url, alt?}`) on one widget across single, gallery and repeater paths.
	 *
	 * @param array<string,mixed> $settings
	 * @return list<array{path:string,entry:array<string,mixed>}>
	 */
	private static function mediaEntriesIn( string $widget, array $settings ): array {
		$out = array();
		foreach ( self::MEDIA[ $widget ] as $path => $mode ) {
			if ( ! self::allowsMedia( $widget, $path, $settings ) ) {
				continue;
			}
			if ( str_contains( $path, '[].' ) ) {
				[ $list_key, $leaf ] = explode( '[].', $path, 2 );
				if ( ! is_array( $settings[ $list_key ] ?? null ) ) {
					continue;
				}
				foreach ( $settings[ $list_key ] as $item ) {
					if ( ! is_array( $item ) || self::isDynamic( $item, $leaf ) || ! is_array( $item[ $leaf ] ?? null ) ) {
						continue;
					}
					if ( 'gallery' === $mode ) {
						foreach ( $item[ $leaf ] as $sub ) {
							if ( is_array( $sub ) ) {
								$out[] = array( 'path' => $path, 'entry' => $sub );
							}
						}
					} else {
						$out[] = array( 'path' => $path, 'entry' => $item[ $leaf ] );
					}
				}
				continue;
			}
			if ( self::isDynamic( $settings, $path ) || ! is_array( $settings[ $path ] ?? null ) ) {
				continue;
			}
			if ( 'gallery' === $mode ) {
				foreach ( $settings[ $path ] as $item ) {
					if ( is_array( $item ) ) {
						$out[] = array( 'path' => $path, 'entry' => $item );
					}
				}
			} else {
				$out[] = array( 'path' => $path, 'entry' => $settings[ $path ] );
			}
		}
		return $out;
	}

	/**
	 * Resolve one Elementor image array (`['id' => ..., 'url' => ...]`) to its canonical URL or ''.
	 *
	 * @param mixed $entry
	 */
	public static function mediaUrlOf( $entry, MediaLibrary $media ): string {
		if ( ! is_array( $entry ) ) {
			return '';
		}
		$id = is_numeric( $entry['id'] ?? null ) ? (int) $entry['id'] : 0;
		if ( $id > 0 ) {
			return $media->urlFor( $id );
		}
		$raw = is_string( $entry['url'] ?? null ) ? trim( $entry['url'] ) : '';
		if ( '' === $raw || self::isPlaceholderUrl( $raw ) ) {
			return '';
		}
		if ( $media->isLocalUploadUrl( $raw ) ) {
			$resolved = $media->idFor( $raw );
			return $resolved > 0 ? $media->urlFor( $resolved ) : '';
		}
		return $media->isImageSource( $raw ) ? $raw : '';
	}

	/** True when $url points to Elementor's built-in placeholder image. */
	private static function isPlaceholderUrl( string $url ): bool {
		return str_contains( $url, '/assets/images/placeholder.png' ) || str_contains( $url, 'placeholder-image' );
	}

	/**
	 * Overridable link URLs across an entire nested Elementor tree (external, internal paths and fragments).
	 *
	 * @param array<int,array<string,mixed>> $tree
	 * @return list<string>
	 */
	public static function linkUrlsInTree( array $tree ): array {
		$out = array();
		self::walkTree(
			$tree,
			static function ( array $node ) use ( &$out ): void {
				foreach ( self::linkUrlsIn( $node ) as $url ) {
					$out[ $url ] = true;
				}
			}
		);
		return array_keys( $out );
	}

	/**
	 * Overridable link URLs owned by ONE Elementor widget node (Extractor::isUrlOverrideCandidate()).
	 *
	 * @param array<string,mixed> $node
	 * @return list<string>
	 */
	public static function linkUrlsIn( array $node ): array {
		$out = array();
		foreach ( self::rawLinkUrlsIn( $node ) as $url ) {
			if ( Extractor::isUrlOverrideCandidate( $url ) ) {
				$out[ $url ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * External link URLs across an entire nested Elementor tree (`! HomeUrl::owns($url)`).
	 *
	 * @param array<int,array<string,mixed>> $tree
	 * @param (callable(string):bool)|null   $owns Optional ownership predicate for unit tests.
	 * @return list<string>
	 */
	public static function externalUrlsInTree( array $tree, ?callable $owns = null ): array {
		$out = array();
		self::walkTree(
			$tree,
			static function ( array $node ) use ( $owns, &$out ): void {
				foreach ( self::externalUrlsIn( $node, $owns ) as $url ) {
					$out[ $url ] = true;
				}
			}
		);
		return array_keys( $out );
	}

	/**
	 * External link URLs owned by ONE Elementor widget node.
	 *
	 * @param array<string,mixed>          $node
	 * @param (callable(string):bool)|null $owns
	 * @return list<string>
	 */
	public static function externalUrlsIn( array $node, ?callable $owns = null ): array {
		$out = array();
		foreach ( self::rawLinkUrlsIn( $node ) as $url ) {
			if ( self::isExternalUrl( $url, $owns ) ) {
				$out[ $url ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Raw non-dynamic link URLs on one Elementor widget node (classic V3 or Atomic V4).
	 *
	 * @param array<string,mixed> $node
	 * @return list<string>
	 */
	private static function rawLinkUrlsIn( array $node ): array {
		if ( self::refuses( $node ) ) {
			return array();
		}
		if ( self::hasAtomic( $node ) ) {
			return AtomicBridge::rawLinkUrlsIn( $node );
		}
		$widget   = is_string( $node['widgetType'] ?? null ) ? $node['widgetType'] : '';
		$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
		if ( '' === $widget || ! isset( self::LINKS[ $widget ] ) ) {
			return array();
		}
		if ( ( 'image' === $widget || 'image-carousel' === $widget ) && 'custom' !== ( $settings['link_to'] ?? '' ) ) {
			return array();
		}
		$urls = array();
		foreach ( self::LINKS[ $widget ] as $path ) {
			if ( str_contains( $path, '[].' ) ) {
				[ $list_key, $rest ] = explode( '[].', $path, 2 );
				[ $link_key, $leaf ] = explode( '.', $rest, 2 );
				if ( is_array( $settings[ $list_key ] ?? null ) ) {
					foreach ( $settings[ $list_key ] as $item ) {
						if ( is_array( $item ) && ! self::isDynamic( $item, $link_key ) && is_string( $item[ $link_key ][ $leaf ] ?? null ) ) {
							$urls[] = trim( $item[ $link_key ][ $leaf ] );
						}
					}
				}
				continue;
			}
			[ $link_key, $leaf ] = explode( '.', $path, 2 );
			if ( ! self::isDynamic( $settings, $link_key ) && is_string( $settings[ $link_key ][ $leaf ] ?? null ) ) {
				$urls[] = trim( $settings[ $link_key ][ $leaf ] );
			}
		}
		return $urls;
	}

	/**
	 * True when $url is an absolute http(s) URL outside this site (using HomeUrl::owns()).
	 *
	 * @param (callable(string):bool)|null $owns
	 */
	public static function isExternalUrl( string $url, ?callable $owns = null ): bool {
		$url = trim( $url );
		if ( '' === $url || 1 !== preg_match( '#^https?://[^\s\x00-\x1f\x7f"<>]+$#i', $url ) ) {
			return false;
		}
		if ( null !== $owns ) {
			return ! $owns( $url );
		}
		return ! ( function_exists( 'home_url' ) && function_exists( 'wp_parse_url' ) && HomeUrl::owns( $url ) );
	}

	/**
	 * Rewrite `_attributes` multiline string, translating only TEXT_ATTRS values via $one.
	 *
	 * @param callable(string):(?string) $one
	 */
	public static function rewriteAttributes( string $raw, callable $one ): string {
		$lines   = preg_split( '/(\r\n|\r|\n)/', $raw, -1, PREG_SPLIT_DELIM_CAPTURE );
		$changed = false;
		if ( ! is_array( $lines ) ) {
			return $raw;
		}
		for ( $i = 0, $n = count( $lines ); $i < $n; $i += 2 ) {
			$line = $lines[ $i ];
			if ( ! str_contains( $line, '|' ) ) {
				continue;
			}
			[ $name, $val ] = explode( '|', $line, 2 );
			if ( ! self::isTextAttr( $name ) || '' === trim( $val ) ) {
				continue;
			}
			$tr = $one( $val );
			if ( is_string( $tr ) && $tr !== $val ) {
				$lines[ $i ] = $name . '|' . str_replace( array( "\r", "\n" ), ' ', $tr );
				$changed     = true;
			}
		}
		return $changed ? implode( '', $lines ) : $raw;
	}

	/**
	 * Parse an `[elementor-tag id="..." name="..." settings="..."]` string into decoded settings, or null.
	 *
	 * @return array{raw_settings:string,settings:array<string,mixed>}|null
	 */
	public static function parseDynamicTag( string $tag ): ?array {
		if ( ! str_contains( $tag, '[elementor-tag' ) ) {
			return null;
		}
		if ( 1 !== preg_match( '/settings="([^"]*)"\]/', $tag, $m ) ) {
			return null;
		}
		$decoded = json_decode( urldecode( $m[1] ), true );
		return is_array( $decoded ) ? array( 'raw_settings' => $m[1], 'settings' => $decoded ) : null;
	}

	/**
	 * Rewrite `before`, `after`, `fallback` inside an `[elementor-tag ...]` string using $one.
	 *
	 * @param callable(string):(?string) $one
	 */
	public static function rewriteDynamicTag( string $tag, callable $one ): string {
		$parsed = self::parseDynamicTag( $tag );
		if ( null === $parsed ) {
			return $tag;
		}
		$settings = $parsed['settings'];
		$changed  = false;
		foreach ( self::DYNAMIC_TEXT_KEYS as $k ) {
			if ( ! is_string( $settings[ $k ] ?? null ) || '' === trim( $settings[ $k ] ) ) {
				continue;
			}
			$tr = $one( $settings[ $k ] );
			if ( is_string( $tr ) && $tr !== $settings[ $k ] ) {
				$settings[ $k ] = $tr;
				$changed        = true;
			}
		}
		if ( ! $changed ) {
			return $tag;
		}
		$json = function_exists( 'wp_json_encode' )
			? (string) wp_json_encode( $settings, JSON_FORCE_OBJECT )
			: (string) json_encode( $settings, JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return str_replace( 'settings="' . $parsed['raw_settings'] . '"]', 'settings="' . urlencode( $json ) . '"]', $tag );
	}

	/**
	 * Is $key currently driven by a dynamic tag in $container (`$container['__dynamic__'][$key]`)?
	 *
	 * @param array<string,mixed> $container
	 */
	public static function isDynamic( array $container, string $key ): bool {
		return is_array( $container['__dynamic__'] ?? null )
			&& is_string( $container['__dynamic__'][ $key ] ?? null )
			&& '' !== trim( $container['__dynamic__'][ $key ] );
	}

	/**
	 * Walk a nested Elementor tree, invoking $visit on each non-refused node (skips refused subtrees).
	 *
	 * @param array<int,array<string,mixed>> $nodes
	 * @param callable(array<string,mixed>):void $visit
	 */
	private static function walkTree( array $nodes, callable $visit ): void {
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || self::refuses( $node ) ) {
				continue;
			}
			$visit( $node );
			if ( is_array( $node['elements'] ?? null ) && array() !== $node['elements'] ) {
				self::walkTree( $node['elements'], $visit );
			}
		}
	}

	/**
	 * @param array<string,mixed>                               $root
	 * @param array<string,mixed>                               $branch
	 * @param list<array{path:string,value:string,kind:string}> $out
	 */
	private static function walkText( string $widget, array $root, array $branch, string $prefix, array &$out ): void {
		foreach ( $branch as $k => $v ) {
			$key = (string) $k;
			if ( '__dynamic__' === $key || '__globals__' === $key || self::isDynamic( $branch, $key ) ) {
				continue;
			}
			$path = '' === $prefix ? $key : $prefix . '.' . $key;
			if ( is_string( $v ) ) {
				if ( '' !== trim( $v ) && self::allows( $widget, $path, $root ) ) {
					$out[] = array( 'path' => $path, 'value' => $v, 'kind' => self::ALLOW[ $widget ][ $path ] );
				}
				continue;
			}
			if ( is_array( $v ) && array_is_list( $v ) && '' === $prefix ) {
				foreach ( $v as $item ) {
					if ( is_array( $item ) ) {
						self::walkText( $widget, $root, $item, $key . '[]', $out );
					}
				}
			}
		}
	}

	/**
	 * Extract `before`/`after`/`fallback` from `__dynamic__` tags on settings and repeater items.
	 *
	 * @param array<string,mixed>                               $settings
	 * @param list<array{path:string,value:string,kind:string}> $out
	 */
	private static function collectDynamicAffixes( string $widget, array $settings, string $prefix, array &$out ): void {
		$media_keys = array_keys( self::MEDIA[ $widget ] ?? array() );
		if ( is_array( $settings['__dynamic__'] ?? null ) ) {
			foreach ( $settings['__dynamic__'] as $k => $tag ) {
				$key  = (string) $k;
				$full = '' === $prefix ? $key : $prefix . '.' . $key;
				if ( ! is_string( $tag ) || '' === trim( $tag ) || 'link' === $key || in_array( $full, $media_keys, true ) ) {
					continue;
				}
				$parsed = self::parseDynamicTag( $tag );
				if ( null === $parsed ) {
					continue;
				}
				$path = ( '' === $prefix ? '' : $prefix . '.' ) . '__dynamic__.' . $key;
				foreach ( self::DYNAMIC_TEXT_KEYS as $dk ) {
					if ( is_string( $parsed['settings'][ $dk ] ?? null ) && '' !== trim( $parsed['settings'][ $dk ] ) ) {
						$out[] = array( 'path' => $path, 'value' => $parsed['settings'][ $dk ], 'kind' => 'text' );
					}
				}
			}
		}
		if ( '' !== $prefix ) {
			return;
		}
		foreach ( $settings as $k => $v ) {
			if ( is_array( $v ) && array_is_list( $v ) ) {
				foreach ( $v as $item ) {
					if ( is_array( $item ) && is_array( $item['__dynamic__'] ?? null ) ) {
						self::collectDynamicAffixes( $widget, $item, $k . '[]', $out );
					}
				}
			}
		}
	}

	/** @return list<array{name:string,value:string}> */
	private static function parseAttributeLines( string $raw ): array {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) ?: array() as $line ) {
			if ( ! str_contains( $line, '|' ) ) {
				continue;
			}
			[ $name, $value ] = explode( '|', $line, 2 );
			$name = trim( $name );
			if ( '' !== $name ) {
				$out[] = array( 'name' => $name, 'value' => $value );
			}
		}
		return $out;
	}
}
