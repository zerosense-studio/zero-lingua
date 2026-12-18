<?php
/**
 * What is TEXT in a Bricks document, and what only looks like it: the whole declaration (L8548).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Bricks;

use ZeroLingua\Frontend\LinkLocalizer;
use ZeroLingua\Translate\ClassicContent;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\NoTranslate;

final class Frontier {

	/**
	 * Displayable text, by element and by settings path. `[]` means every item of a repeater;
	 * paths are matched after the responsive suffix is stripped (stripBreakpoint()).
	 *
	 * @var array<string,array<string,string>>
	 */
	private const ALLOW = array(
		// ── Basic text ────────────────────────────────────────────────────────
		'heading'         => array( 'text' => 'text' ),
		'text-basic'      => array( 'text' => 'text', 'readMore' => 'text' ),
		// Rich text: the value is HTML and Bricks runs it through wpautop. Each
		// paragraph of it is one row, cut on what is STORED (pieces(), L25569).
		'text'            => array( 'text' => 'html', 'readMore' => 'text' ),
		'text-link'       => array( 'text' => 'text' ),
		'button'          => array( 'text' => 'text' ),
		'alert'           => array( 'content' => 'html' ),
		'icon-box'        => array( 'content' => 'html' ),
		'animated-typing' => array( 'prefix' => 'text', 'suffix' => 'text', 'strings[].text' => 'text' ),

		// ── Repeaters whose items are prose ───────────────────────────────────
		'list'           => array(
			'items[].title'          => 'text',
			'items[].description'    => 'text',
			'items[].highlightLabel' => 'text',
			'items[].meta'           => 'text',
		),
		'accordion'      => array(
			'accordions[].title'    => 'text',
			'accordions[].subtitle' => 'text',
			'accordions[].content'  => 'html',
		),
		'tabs'           => array(
			'tabs[].title'   => 'text',
			'tabs[].content' => 'html',
		),
		'slider'         => array(
			'items[].title'      => 'text',
			'items[].content'    => 'html',
			'items[].buttonText' => 'text',
		),
		'testimonials'   => array(
			'items[].content' => 'text',
			'items[].name'    => 'text',
			'items[].title'   => 'text',
		),
		'team-members'   => array(
			'items[].title'       => 'text',
			'items[].subtitle'    => 'text',
			'items[].description' => 'text',
		),
		'pricing-tables' => array(
			'tab1Label'                      => 'text',
			'tab2Label'                      => 'text',
			'pricingTables[].title'          => 'text',
			'pricingTables[].subtitle'       => 'text',
			'pricingTables[].pricePrefix'    => 'text',
			'pricingTables[].price'          => 'text',
			'pricingTables[].priceSuffix'    => 'text',
			'pricingTables[].priceMeta'      => 'text',
			'pricingTables[].priceOriginal'  => 'text',
			'pricingTables[].features'       => 'text',
			'pricingTables[].buttonText'     => 'text',
			'pricingTables[].additionalInfo' => 'text',
			'pricingTables[].ribbonText'     => 'text',
		),
		'progress-bar'   => array( 'bars[].title' => 'text' ),
		'social-icons'   => array( 'icons[].label' => 'text' ),

		// ── Forms: on-page strings only ───────────────────────────────────────
		// What a visitor reads ON THE PAGE is ours; what travels in an email or to a service is
		// not (the WS Form ruling), so the email, confirmation, mailchimp/sendgrid and redirect
		// keys are denied below, even though Bricks' own WPML walk registers them.
		'form' => array(
			'fields[].label'                  => 'text',
			'fields[].placeholder'            => 'text',
			'submitButtonText'                => 'text',
			'submitButtonAriaLabel'           => 'text',
			'successMessage'                  => 'text',
			'emailErrorMessage'               => 'text',
			'webhookErrorMessage'             => 'text',
			'loginErrorMessage'               => 'text',
			'createPostErrorMessage'          => 'text',
			'updatePostErrorMessage'          => 'text',
			'passwordProtectionErrorMessage'  => 'text',
			'submissionMaxEntriesErrorMessage' => 'text',
			'submissionDupEntriesErrorMessage' => 'text',
			'turnstileLabel'                  => 'text',
			// More leaves of `fields[]`: select/radio/checkbox options (one unit, lines kept; a
			// `key: label` line travels whole), the validation and mismatch messages, the upload
			// button's text and `title` (the tooltip). Not `value`: it is what the form SUBMITS,
			// so translating it changes the data, not the page (the Woo ruling).
			'fields[].options'                => 'text',
			'fields[].errorMessage'           => 'text',
			'fields[].passwordConfirmationErrorMessage' => 'text',
			'fields[].fileUploadButtonText'   => 'text',
			'fields[].title'                  => 'text',
		),

		// ── Media: the a11y half ──────────────────────────────────────────────
		// `caption` is a SELECT (none/attachment/custom), not a caption — the text
		// is `captionCustom`. The lightbox pair is genuinely read aloud.
		'image' => array(
			'altText'           => 'text',
			'captionCustom'     => 'text',
			'lightboxAriaLabel' => 'text',
			'lightboxTitle'     => 'text',
		),
		'video' => array(
			'iframeTitle'      => 'text',
			'overlayAriaLabel' => 'text',
		),
		'audio' => array( 'titleCustom' => 'text' ),
		'file'  => array(
			'customFileName'     => 'text',
			'downloadButtonText' => 'text',
			'previewTitle'       => 'text',
		),
		'map'   => array(
			'addresses[].infoTitle'        => 'text',
			'addresses[].infoSubtitle'     => 'text',
			'addresses[].infoOpeningHours' => 'text',
			'addresses[].markerAriaLabel'  => 'text',
			'addresses[].markerText'       => 'text',
			'addresses[].markerTextActive' => 'text',
			'markerAriaLabel'              => 'text',
			'markerText'                   => 'text',
			'markerTextActive'             => 'text',
			'mapNoResultsText'             => 'text',
		),
		'map-connector' => array(
			'markerAriaLabel'  => 'text',
			'markerText'       => 'text',
			'markerTextActive' => 'text',
		),
		'map-leaflet' => array(
			'layers[].attribution' => 'text',
			'markers[].popupText'  => 'html',
		),

		// ── Small displayable bits ────────────────────────────────────────────
		'counter'               => array( 'prefix' => 'text', 'suffix' => 'text' ),
		'countdown'             => array(
			'actionText'      => 'text',
			'fields[].prefix' => 'text',
			'fields[].suffix' => 'text',
		),
		'pie-chart'             => array( 'text' => 'text' ),
		'post-reading-time'     => array( 'prefix' => 'text', 'suffix' => 'text' ),
		'post-title'            => array( 'prefix' => 'text', 'suffix' => 'text' ),
		'post-excerpt'          => array( 'more' => 'text' ),
		'post-author'           => array( 'postsText' => 'text' ),
		'post-navigation'       => array( 'prevLabel' => 'text', 'nextLabel' => 'text' ),
		'post-comments'         => array(
			'formTitleText'    => 'text',
			'cookiesText'      => 'text',
			'submitButtonText' => 'text',
		),
		'posts'                 => array( 'imageLinkAlt' => 'text' ),
		'related-posts'         => array( 'title' => 'text' ),
		'query-results-summary' => array(
			'statsFormat'   => 'text',
			'oneResultText' => 'text',
			'noResultsText' => 'text',
		),
		'search'                => array(
			'ariaLabel'          => 'text',
			'placeholder'        => 'text',
			'labelText'          => 'text',
			'buttonAriaLabel'    => 'text',
			'buttonText'         => 'text',
			'searchOverlayTitle' => 'text',
		),
		'wordpress'             => array( 'title' => 'text' ),
		'breadcrumbs'           => array(
			'homeLabel'                                => 'text',
			'singularStructure[].postTypeArchiveLabel' => 'text',
		),
		'toggle'                => array( 'ariaLabel' => 'text' ),
		'toggle-mode'           => array( 'ariaLabel' => 'text' ),
		'back-to-top'           => array( 'ariaLabel' => 'text' ),
		'offcanvas'             => array( 'ariaLabel' => 'text' ),
		'nav-menu'              => array(
			'ariaLabel'                 => 'text',
			'mobileMenuAriaLabel'       => 'text',
			'mobileMenuToggleAriaLabel' => 'text',
			'multiLevelBackText'        => 'text',
		),
		'nav-nested'            => array(
			'ariaLabel'          => 'text',
			'multiLevelBackText' => 'text',
		),
		// The nav dropdown: its label, its toggle button's aria-label, and the
		// multilevel «Back» (data-back-text). The *Transition keys are CSS.
		'dropdown'          => array( 'text' => 'text', 'ariaLabel' => 'text', 'multiLevelBackText' => 'text' ),
		'instagram-feed'    => array( 'followText' => 'text' ),
		// The logo's TEXT: printed as the link's text when no image is set, and as
		// the image's alt when one is (logo.php) — the merchant's words either way,
		// read by a visitor. Its default is the site title, so the hash may be shared with a SITE row —
		// correct, one text is one row. `logoUrl` is a link control (DENY_PATTERNS).
		'logo'              => array( 'logoText' => 'text' ),

		// ── WooCommerce: what the MERCHANT wrote, never what Woo says ─────────
		// A key is claimed only where the STORED value is the merchant's sentence; an empty label
		// renders Woo's gettext, which the language pack translates. Not claimed: punctuation, CSS,
		// anchors, links and the currency symbol (the numbers axis). The product's description,
		// excerpt and attributes are not in the tree (see NOT_YET).
		'product-add-to-cart'            => array(
			'buttonText'       => 'text',
			'variableText'     => 'text',
			'groupedText'      => 'text',
			'externalText'     => 'text',
			'addingButtonText' => 'text',
			'addedButtonText'  => 'text',
		),
		'product-additional-information' => array( 'headingText' => 'text' ),
		'product-related'                => array( 'headingText' => 'text' ),
		'product-upsells'                => array( 'headingText' => 'text' ),
		'product-title'                  => array( 'prefix' => 'text', 'suffix' => 'text' ),
		'product-meta'                   => array( 'fields[].prefix' => 'text', 'fields[].suffix' => 'text' ),
		'product-rating'                 => array(
			'reviewsLinkTextSingle' => 'text',
			'reviewsLinkTextPlural' => 'text',
			'noRatingsText'         => 'text',
		),
		'product-stock'                  => array(
			'inStockText'    => 'text',
			'lowStockText'   => 'text',
			'outOfStockText' => 'text',
		),
		'woocommerce-breadcrumbs'        => array(
			'beforeLabel' => 'text',
			'homeLabel'   => 'text',
			'prefix'      => 'text',
			'suffix'      => 'text',
		),
		'woocommerce-cart-collaterals'   => array( 'buttonText' => 'text' ),
		'woocommerce-cart-coupon'        => array( 'inputPlaceholder' => 'text', 'buttonText' => 'text' ),
		'woocommerce-cart-quantity'      => array( 'inputAriaLabel' => 'text' ),
		'woocommerce-checkout-order-review' => array( 'orderTitle' => 'text' ),
		'woocommerce-checkout-thankyou'  => array( 'message' => 'text' ),
		'woocommerce-checkout-place-order' => array( 'buttonText' => 'text' ),
		'woocommerce-checkout-step'      => array( 'stepLabel' => 'text' ),
		'woocommerce-checkout-login'     => array(
			'toggleText'       => 'text',
			'toggleButtonText' => 'text',
			'loginMessage'     => 'text',
		),
		'woocommerce-checkout-coupon'    => array(
			'toggleText'       => 'text',
			'toggleButtonText' => 'text',
			'couponMessage'    => 'text',
			'applyButtonText'  => 'text',
		),
		'woocommerce-form-field'         => array( 'label' => 'text', 'placeholder' => 'text' ),
		'woocommerce-form-submit'        => array( 'buttonText' => 'text' ),
		'form-checkbox'                  => array( 'text' => 'text' ),
		'woocommerce-shipping-options'   => array( 'emptyMessage' => 'text' ),
		'woocommerce-account-orders-pagination' => array( 'prevText' => 'text', 'nextText' => 'text' ),
		'woocommerce-products-filter'    => array(
			'filters[].title'         => 'text',
			'filters[].anyOptionText' => 'text',
			'filters[].resetText'     => 'text',
		),

		// ── Query filters: the keys ONE member of the family has ──────────────
		// Shared keys live in ALLOW_BY_ELEMENT_PATTERN; a family-wide claim of these would be
		// reported gone on every sibling. Each is read in its element's render (filter-range.php,
		// filter-select.php).
		'filter-range'  => array(
			'labelMin'       => 'text',
			'labelMax'       => 'text',
			'placeholderMin' => 'text',
			'placeholderMax' => 'text',
		),
		'filter-select' => array(
			'choicesSearchPlaceholder' => 'text',
			'choicesNoResultsText'     => 'text',
			'choicesNoChoicesText'     => 'text',
		),
		'filter-search' => array( 'label' => 'text' ),
		'filter-submit' => array( 'text' => 'text' ),

		// ── Other plugins' elements: the key they print, and no other ─────────
		// Frames' table of contents prints its heading and its nav's aria-label
		// from it (Paellas 13-10); its two selectors fall to `#Selector$#`.
		'fr-table-of-contents' => array( 'frTocHeaderText' => 'text' ),
	);

	/**
	 * Whole FAMILIES of elements that share a key set, matched by pattern: the query-filter elements exist only
	 * when `enableQueryFilters` is on, so a drift-check run with it off is blind to them.
	 *
	 * @var array<string,array<string,string>>
	 */
	private const ALLOW_BY_ELEMENT_PATTERN = array(
		'#^filter-#' => array(
			'filterLabelAll'            => 'text',
			'filterActivePrefix'        => 'text',
			'filterActiveSuffix'        => 'text',
			'filterActiveTitle'         => 'text',
			'showMoreText'              => 'text',
			'showLessText'              => 'text',
			'placeholder'               => 'text',
			// The heading a checkbox or radio filter prints above its group of
			// options (Bricks 2.4): the merchant's own wording, shown to the visitor.
			// Declared on the family, because Bricks may put it on the rest.
			'filterGroupLabel'          => 'text',
			// The merchant's own option labels: `optionLabel` is the repeater field
			// (filter-base.php, `titleProperty`), read for select, radio, checkbox and
			// the active-filters list; its meta-value twin is denied by pattern.
			'customLabelMapping[].optionLabel' => 'text',
			// «Price: low to high» — a sort option's label is the merchant's; its
			// source, meta key and order are configuration (DENY_PATTERNS).
			'sortOptions[].optionLabel'        => 'text',
		),
	);

	/**
	 * Keys that carry text on ANY element. `link.ariaLabel` is common in real content and Bricks' own WPML
	 * integration loses it (its process_control() takes only `link['url']`).
	 *
	 * @var array<string,string>
	 */
	private const ALLOW_ANY_ELEMENT = array(
		'link.ariaLabel'                      => 'text',
		'link.title'                          => 'text',
		'query.no_results_text'               => 'loop-no-results',
		'_attributes[].value'                 => 'attr-by-name',
		'_interactions[].actionAttributeValue' => 'attr-by-name',
	);

	/**
	 * An attribute's value is a sentence only when its name says so. Without this rule the repeater either loses
	 * an `aria-label` or translates `true` — the same reason Etch's walker keeps TEXT_ATTRS.
	 *
	 * @var array<int,string>
	 */
	private const TEXT_ATTRS = array( 'aria-label', 'aria-description', 'title', 'alt', 'placeholder' );

	/**
	 * Denied by name. Every entry is a key that HOLDS letters in real content and
	 * would otherwise look like prose.
	 *
	 * @var array<int,string>
	 */
	private const DENY = array(
		// The dominant false positive: ids of global classes (`fhecky`), with NO
		// control definition — a schema-driven frontier is blind to it.
		'_cssGlobalClasses',
		'_cssClasses', '_cssId', '_cssCustom', '_cssTransition',
		'tag', 'customTag', 'titleTag', 'nameTag', 'searchOverlayTitleTag', 'targetSelector', 'lightboxId', 'anchorId',
		// Comparison values, exactly as `etch/condition`'s rightHand: a condition
		// decides IF something renders, and translating it changes the page.
		'_conditions',
		'query', 'dynamicData', 'useDynamicData', 'external',
		'style', 'caption', 'loading', 'expandItem', 'openTab', 'cursorChar', 'format',
		'youTubeId', 'youtubeLanguage', 'youtubeCcLang', 'vimeoId', 'vimeoHash',
		'transitionTimingFunction', 'postsImageWidth', 'postsImageHeight',
		'actionURL', 'additionalParams',
		'address', 'latitude', 'longitude', 'center', 'coordinates',
		'googleMapId', 'mapCenterLat', 'mapCenterLng', 'mapCenterAddress',
		// Email / service side — the WS Form ruling.
		'emailSubject', 'emailTo', 'emailToCustom', 'emailBcc', 'fromName', 'fromEmail',
		'replyToEmail', 'emailContent', 'htmlEmail', 'webhooks', 'redirect',
		'mailchimpPendingMessage', 'mailchimpErrorMessage', 'sendgridPendingMessage', 'sendgridErrorMessage',
		'actionConditions', 'createPostMeta', 'createPostTaxonomies',
		'updatePostMeta', 'updatePostTaxonomies',
		'submissionFormName', 'submissionDupEntries',
		// Executable code: translating it changes behaviour. Bricks excludes it
		// from its own WPML walk for the same reason.
		'javascriptCode', 'cssCode', 'phpCode', 'htmlCode', 'code',
		'countFrom', 'countTo', 'toggleAttribute', 'toggleValue',
		'filterSource', 'filterTaxonomy', 'filterNiceName', 'customFieldKey',
		'headingSelectors', 'taxonomy', 'perPageOptions',
		'homeURL',
		// Art-direction sources: `{ media, image }` pairs, a media reference per
		// breakpoint. No sentence in it.
		'sources',
		// The counter's thousands separator: displayable but NOT a translation-memory row. It
		// answers the LOCALE (`zero_lingua_localize_numbers`), and a row would let one language's
		// «.» be approved as another's «,».
		'separatorText',
		// WooCommerce neighbours that carry letters in real content: the meta
		// separator and the cart-item label suffix are punctuation (« | », «:»),
		// `formFlexBasis` is a CSS length, `stepId` is the anchor of a checkout
		// step. Each sits next to a claimed key on the same element, which is
		// exactly where a generous walk would take it.
		'separator', 'labelSuffix', 'formFlexBasis', 'stepId',
		// Query filters: the child-option indent prefix and the range's
		// min–max separator are punctuation (the `separator` ruling above); then
		// a redirect URL, filter ids, flatpickr's locale code and date format, and
		// a Choices.js border shorthand.
		'filterChildIndentation', 'labelSeparatorText', 'redirectTo', 'excludeIds', 'l10n', 'dateFormat',
		'choicesBorderBase',
	);

	/**
	 * Denied by shape. `^_` is the big one and it is Bricks' own convention: the underscore prefix is their
	 * namespace for element-level settings (style, layout, behaviour).
	 *
	 * @var array<int,string>
	 */
	private const DENY_PATTERNS = array(
		'#^_#',
		'#Selector(Vertical)?$#', '#QueryId$#', '#queryId$#',
		'#^dynamic#', '#dynamicData$#', '#\.useDynamicData$#',
		'#Type$#', '#^type$#', '#\.type$#', '#Size$#', '#\.size$#', '#Ratio$#',
		'#^layout$#', '#^direction$#', '#^gutter$#', '#^options$#', '#Style$#',
		'#Icon\.#', '#^icon\.#', '#^image\.#', '#^file\.#', '#^fill\.#', '#Arrow\.#',
		'#^url$#', '#\.url$#', '#Transition$#',
		'#Color\.(id|name|raw)$#', '#\[\]\.id$#', '#^id$#', '#\.tag$#', '#^link$#',
		'#\.radius\.#', '#Typography.*\.#', '#Background.*\.(raw|id|name)$#',
		'#Margin\.(top|right|bottom|left)$#',
		'#^layers\[\]\.(id|name|url)$#',
		'#^markers\[\]\.label$#',
		'#^confirmation#', '#^emailTo#', '#Taxonomies$#', '#PostMeta$#',
		'#^height$#', '#^width$#', '#^latitude$#', '#^longitude$#',
		'#^sidebar$#', '#^syncQuery$#', '#^dataSource$#', '#^previewType$#',
		'#^displayMode$#', '#^buttonSize$#', '#^buttonGap$#', '#^separatorType$#',
		'#^imageSize$#', '#^thumbnailPosition$#', '#^titleHeight$#', '#^iconSize$#',
		// Query filters: meta keys, the mapping's meta VALUE, the search element's
		// weighted-field repeaters, Choices.js CSS lengths.
		'#MetaKey$#', '#\.optionMetaValue$#', '#^search(Post|Term|User)#', '#Padding$#',
		// A store's currency answers the store, not the language (see the Woo block).
		'#currencySymbol$#',
		// A `…Url` control is a link (logo.logoUrl); the site's home is `homeURL`, in DENY.
		'#Url$#',
		// The form field's leaves that are data, not sentences: what the field
		// submits (`value`, `name`), browser hints, a regex, the password field it
		// confirms, upload storage and types, the date picker's locale and bounds,
		// the rich editor's sizes and file types.
		'#^fields\[\]\.(value|name|autocomplete|spellcheck|pattern|passwordMainFieldId|fileUploadStorageDirectory|fileUploadAllowedTypes|l10n|minTime|maxTime|tinyMce\w+)$#',
	);

	/**
	 * Exceptions to DENY_PATTERNS, because `^_` would otherwise eat them.
	 *
	 * @var array<int,string>
	 */
	private const DENY_EXCEPTIONS = array(
		'#^_attributes\[\]\.value$#',
		'#^_interactions\[\]\.actionAttributeValue$#',
	);

	/**
	 * DECLARED LIMITS, said out loud rather than left as an absence.
	 *
	 * · The active-filter CHIP of a range or date filter: Bricks composes it from the labels and
	 *   the chosen numbers, so it has no row of its own. Declared, unresolved.
	 * Woo product text, index-read filter labels (Bricks\FilterLabels) and `_bricks_page_settings`
	 * (Seo\BricksPageSettings) are served elsewhere: not limits, so not listed.
	 *
	 * @var array<string,string>
	 */
	public const NOT_YET = array(
		'filter-composed' => 'Range and date active-filter chips use Bricks’ composed label format and stay in the source language.',
	);

	/**
	 * The one sentence a site below the Bricks floor reads, in the panel next to the strings, like
	 * NOT_YET; not an admin notice, which would nag on every screen for a fact that matters on one.
	 * It names the installed version, or says it is unreadable.
	 */
	public static function belowFloor( string $version, string $floor ): string {
		return sprintf(
			'Bricks elements are not listed on this site: the Bricks integration needs Bricks %1$s or newer, and this site runs %2$s. Everything else (pages, menus, terms, SEO, the switcher) is translated as usual.',
			$floor,
			'' === $version ? 'an older Bricks' : 'Bricks ' . $version
		);
	}

	/**
	 * What the panel says about Bricks on THIS site: nothing where Bricks is not the theme, the floor sentence
	 * where it is too old, the limits list where the lane is on.
	 *
	 * @return array<int,string>
	 */
	public static function notes( bool $woocommerce ): array {
		if ( ! Documents::present() ) {
			return array();
		}
		if ( ! Documents::active() ) {
			return array( self::belowFloor( Documents::version(), Documents::MIN_VERSION ) );
		}
		return self::painted( $woocommerce );
	}

	/**
	 * The limits worth PAINTING on this site. A limit about product data means nothing on a Bricks site without a
	 * shop, and a note that reads as noise teaches the client to stop reading notes.
	 *
	 * @return array<int,string>
	 */
	public static function painted( bool $woocommerce ): array {
		$out = array();
		foreach ( self::NOT_YET as $key => $reason ) {
			// A `woo-` limit means nothing on a site without a shop. None is listed
			// now; the rule stays so the next one is painted where it is true.
			if ( str_starts_with( $key, 'woo-' ) && ! $woocommerce ) {
				continue;
			}
			// …and a `filter-` one on a site whose query filters are off (Bricks' own switch).
			if ( str_starts_with( $key, 'filter-' ) && ! FilterLabels::queryFiltersOn() ) {
				continue;
			}
			$out[] = 'filter-composed' === $key && function_exists( '__' )
				? __( 'Range and date active-filter chips use Bricks’ composed label format and stay in the source language.', 'zero-lingua' )
				: $reason;
		}
		return $out;
	}

	/** The SHAPE of this frontier: a fingerprint of every table that decides what is claimed. */
	public static function shape(): string {
		return md5( (string) json_encode( array( self::ALLOW, self::ALLOW_BY_ELEMENT_PATTERN, self::ALLOW_ANY_ELEMENT, self::TEXT_ATTRS, self::DENY, self::DENY_PATTERNS, self::DENY_EXCEPTIONS ) ) );
	}

	/** Bricks appends `:<breakpoint>` to responsive keys — strip before matching. */
	public static function stripBreakpoint( string $path ): string {
		return (string) preg_replace( '/:[a-z_]+(?=$|\.)/', '', $path );
	}

	/**
	 * Is this settings path displayable text on this element?
	 *
	 * @param array<string,mixed> $siblings The object the leaf lives in, so an
	 *                                      attribute value can read its own `name`.
	 */
	public static function allows( string $element, string $path, array $siblings = array() ): bool {
		$p = self::stripBreakpoint( $path );

		foreach ( self::DENY_EXCEPTIONS as $rx ) {
			if ( preg_match( $rx, $p ) ) {
				return self::attrIsText( $p, $siblings );
			}
		}
		if ( isset( self::ALLOW[ $element ][ $p ] ) ) {
			return true;
		}
		foreach ( self::ALLOW_BY_ELEMENT_PATTERN as $el_rx => $keys ) {
			if ( preg_match( $el_rx, $element ) && isset( $keys[ $p ] ) ) {
				return true;
			}
		}
		if ( isset( self::ALLOW_ANY_ELEMENT[ $p ] ) ) {
			return 'attr-by-name' === self::ALLOW_ANY_ELEMENT[ $p ]
				? self::attrIsText( $p, $siblings )
				: true;
		}
		if ( isset( $siblings['type'] ) && is_string( $siblings['type'] ) && 1 === preg_match( '/(?:^|\.)(?:link|buttonLink|logoUrl|url)\.(?:ariaLabel|title)$/', $p ) ) {
			return true;
		}
		return false;
	}

	/**
	 * An attribute value is text only when its sibling name says it is.
	 *
	 * @param array<mixed> $siblings
	 */
	private static function attrIsText( string $path, array $siblings ): bool {
		$name = '';
		if ( isset( $siblings['name'] ) && is_string( $siblings['name'] ) ) {
			$name = strtolower( trim( $siblings['name'] ) );
		} elseif ( isset( $siblings['actionAttributeKey'] ) && is_string( $siblings['actionAttributeKey'] ) ) {
			$name = strtolower( trim( $siblings['actionAttributeKey'] ) );
		}
		return '' !== $name && ( in_array( $name, self::TEXT_ATTRS, true ) || \ZeroLingua\Translate\Extractor::isZlTextAttr( $name ) );
	}

	/**
	 * Does this node say `translate="no"`?
	 *
	 * @param array<string,mixed> $node A Bricks node, or `array( 'settings' => … )`.
	 */
	public static function refuses( array $node ): bool {
		$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : array();
		foreach ( isset( $settings['_attributes'] ) && is_array( $settings['_attributes'] ) ? $settings['_attributes'] : array() as $attribute ) {
			if ( is_array( $attribute ) && is_string( $attribute['name'] ?? null ) && 'translate' === strtolower( trim( $attribute['name'] ) )
				&& NoTranslate::says( $attribute['value'] ?? null, null ) ) {
				return true;
			}
		}
		return NoTranslate::says( null, $settings['_cssClasses'] ?? null );
	}

	/**
	 * The ids of a STORED tree's nodes that are out: each node that refuses() and every node under it, by the
	 * `parent` each node names.
	 *
	 * @param array<int|string,mixed> $nodes a flat list of nodes, as Bricks stores a tree
	 * @return array<string,true>
	 */
	public static function refusedIn( array $nodes ): array {
		$parents = array();
		$own     = array();
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || ! is_scalar( $node['id'] ?? null ) ) {
				continue;
			}
			$id             = (string) $node['id'];
			$parents[ $id ] = is_scalar( $node['parent'] ?? null ) ? (string) $node['parent'] : '';
			if ( self::refuses( $node ) ) {
				$own[ $id ] = true;
			}
		}
		if ( array() === $own ) {
			return array();
		}
		$out = array();
		foreach ( array_keys( $parents ) as $id ) {
			// Up the parents, a bounded number of steps: a tree that names a cycle ends here.
			for ( $at = (string) $id, $hops = 0; isset( $parents[ $at ] ) && $hops <= 64; $at = $parents[ $at ], ++$hops ) {
				if ( isset( $own[ $at ] ) ) {
					$out[ (string) $id ] = true;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Every displayable string in one node's settings, as a LIST of `[path, value]` pairs: one repeater path
	 * addresses many leaves, and a `path => value` map would drop all but the last in silence.
	 *
	 * @param array<string,mixed> $node A Bricks node (`name`, `settings`, …).
	 * @return array<int,array{path:string,value:string}>
	 */
	public static function stringsIn( array $node ): array {
		$element  = isset( $node['name'] ) && is_string( $node['name'] ) ? $node['name'] : '';
		$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : array();
		if ( '' === $element || array() === $settings ) {
			return array();
		}
		if ( empty( $settings['hasLoop'] ) || ! empty( $settings['query']['no_results_template'] ) ) {
			unset( $settings['query']['no_results_text'] );
		}

		// A setting wired to a component property is DEAD TEXT: the property
		// overwrites it before render, so what is stored there is never served.
		// Collecting it would manufacture residue by construction.
		$connected = self::connectedKeys( $node );

		$out = array();
		self::walk( $element, $settings, '', $settings, $connected, $out );
		return $out;
	}

	/**
	 * The rows one claimed value is collected and served as (L25569).
	 *
	 * @return list<string>
	 */
	public static function pieces( string $element, string $path, string $value ): array {
		if ( ! self::isHtml( $element, $path ) ) {
			return array( $value );
		}
		return array_map( static fn( array $span ): string => substr( $value, $span[0], $span[1] ), ClassicContent::spans( $value ) );
	}

	/**
	 * Every row of one node, pieces() of each of its strings.
	 *
	 * @param array<string,mixed> $node
	 * @return list<string>
	 */
	public static function piecesIn( array $node ): array {
		$element = is_string( $node['name'] ?? null ) ? $node['name'] : '';
		$out     = array();
		foreach ( self::stringsIn( $node ) as $found ) {
			array_push( $out, ...self::pieces( $element, $found['path'], $found['value'] ) );
		}
		return $out;
	}

	/**
	 * The value with each of its pieces() replaced by what $one answers for it (null, or the
	 * same string, keeps the piece) — the one walk the render and the role swap share.
	 *
	 * @param callable(string):(string|null) $one
	 */
	public static function rewrite( string $element, string $path, string $value, callable $one ): string {
		if ( self::isHtml( $element, $path ) ) {
			return ClassicContent::swap( $value, $one );
		}
		$out = $one( $value );
		return is_string( $out ) ? $out : $value;
	}

	/** Is this claimed path rich text, held by paragraph? */
	public static function isHtml( string $element, string $path ): bool {
		return 'html' === ( self::ALLOW[ $element ][ self::stripBreakpoint( $path ) ] ?? '' );
	}

	/**
	 * Overridable link URLs declared by one Bricks element (`link`, `logoUrl` and repeater `*.link`),
	 * covering external URLs, relative paths, fragments and internal post links (resolved to source permalink).
	 *
	 * @param array<string,mixed> $node
	 * @return list<string>
	 */
	public static function linkUrlsIn( array $node ): array {
		$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
		if ( array() === $settings ) {
			return array();
		}
		$out = array();
		foreach ( array( 'link', 'logoUrl', 'url' ) as $key ) {
			$url = self::linkControlUrl( $settings[ $key ] ?? null );
			if ( '' !== $url ) {
				$out[ $url ] = true;
			}
		}
		foreach ( $settings as $val ) {
			if ( ! is_array( $val ) || ! array_is_list( $val ) ) {
				continue;
			}
			foreach ( $val as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				foreach ( array( 'link', 'buttonLink' ) as $lkey ) {
					if ( isset( $item[ $lkey ] ) ) {
						$url = self::linkControlUrl( $item[ $lkey ] );
						if ( '' !== $url ) {
							$out[ $url ] = true;
						}
					}
				}
			}
		}
		return array_keys( $out );
	}

	/**
	 * Resolve one Bricks link control (`['type' => 'external'|'internal', 'url' => ..., 'postId' => ...]`)
	 * to its canonical source URL, or '' when dynamic/non-overridable.
	 *
	 * @param mixed $control
	 */
	public static function linkControlUrl( $control ): string {
		if ( ! is_array( $control ) ) {
			return '';
		}
		$type = is_string( $control['type'] ?? null ) ? $control['type'] : '';
		if ( 'external' === $type ) {
			$url = is_string( $control['url'] ?? null ) ? trim( $control['url'] ) : '';
			return '' !== $url && Extractor::isUrlOverrideCandidate( $url ) ? $url : '';
		}
		if ( 'internal' === $type ) {
			$post_id = is_numeric( $control['postId'] ?? null ) ? (int) $control['postId'] : 0;
			if ( $post_id > 0 && function_exists( 'get_permalink' ) ) {
				$src = LinkLocalizer::sourcePermalink( $post_id );
				return '' !== $src && Extractor::isUrlOverrideCandidate( $src ) ? $src : '';
			}
		}
		return '';
	}

	/**
	 * @param mixed                $value    a leaf (string) or a branch (array)
	 * @param array<string,mixed>  $siblings
	 * @param array<int,string>    $connected
	 * @param array<int,array{path:string,value:string}> $out
	 */
	private static function walk( string $element, $value, string $path, array $siblings, array $connected, array &$out ): void {
		if ( is_string( $value ) ) {
			if ( '' === trim( $value ) ) {
				return;
			}
			$root = explode( '.', explode( '[', self::stripBreakpoint( $path ) )[0] )[0];
			if ( in_array( $root, $connected, true ) ) {
				return;
			}
			if ( self::allows( $element, $path, $siblings ) ) {
				$out[] = array( 'path' => $path, 'value' => $value );
			}
			return;
		}
		if ( ! is_array( $value ) ) {
			return;
		}
		$is_list = array_is_list( $value );
		foreach ( $value as $k => $v ) {
			$next = $is_list ? $path . '[]' : ( '' === $path ? (string) $k : $path . '.' . $k );
			self::walk( $element, $v, $next, is_array( $v ) ? $v : $value, $connected, $out );
		}
	}

	/**
	 * Setting keys of this node that a component property drives.
	 *
	 * @param array<string,mixed> $node
	 * @return array<int,string>
	 */
	private static function connectedKeys( array $node ): array {
		$cid = isset( $node['cid'] ) && is_string( $node['cid'] ) ? $node['cid'] : '';
		$id  = isset( $node['id'] ) && is_string( $node['id'] ) ? $node['id'] : '';
		if ( '' === $id ) {
			return array();
		}
		// The components that connect this element (Components::connectionsOf(), an index
		// built once): the instance's own, and any other that holds the element.
		$keys = array();
		foreach ( Components::connectionsOf( $id ) as [ $component, $holds, $setting_keys ] ) {
			if ( '' !== $cid && $component !== $cid && ! $holds ) {
				continue;
			}
			foreach ( $setting_keys as $key ) {
				$keys[] = $key;
			}
		}
		return array_values( array_unique( $keys ) );
	}
}
