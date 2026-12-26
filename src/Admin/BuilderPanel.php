<?php
/**
 * The panel's enqueue and payload, for every door it has: the Etch builder (?etch=magic), the standalone mount
 * (?zero-lingua), the admin-bar chip and Bricks' builder.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\AI\AiSettings;
use ZeroLingua\Blocks\BlockFormats;
use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Bricks\Frontier as BricksFrontier;
use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\RequestText;
use ZeroLingua\Frontend\OverlayRequest;
use ZeroLingua\Brand;
use ZeroLingua\Frontend\LinkLocalizer;
use ZeroLingua\Lang\Context;
use ZeroLingua\License\License;
use ZeroLingua\License\UpdateChecker;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\TranslationMemory;

final class BuilderPanel {

	private const ETCH_MAGIC = 'magic';
	private const FONTS_URL  = 'https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&family=Hanken+Grotesk:wght@400;500&display=swap';
	// Host-chrome styles for #wpadminbar #wp-admin-bar-zero-lingua (mirrors assets/panel-mount.css while deferred).
	private const CHIP_CSS   = '#wpadminbar #wp-admin-bar-zero-lingua>.ab-item{display:flex;align-items:center;gap:6px}#wpadminbar #wp-admin-bar-zero-lingua .zl-bar__seal{display:inline-flex;align-items:center;line-height:1}#wpadminbar #wp-admin-bar-zero-lingua .zl-bar__seal svg{display:block;width:18px;height:18px}#wpadminbar #wp-admin-bar-zero-lingua .zl-bar__text{letter-spacing:.02em}#wpadminbar #wp-admin-bar-zero-lingua.zl-bar--pending>.ab-item .zl-bar__text{color:#e8b482}#wpadminbar #wp-admin-bar-zero-lingua.zl-bar--pending:hover>.ab-item .zl-bar__text{color:#f0c89e}#wpadminbar #wp-admin-bar-zero-lingua-langs-head .ab-item{font-size:10px;text-transform:uppercase;letter-spacing:.07em;color:#8c8f94;pointer-events:none}#wpadminbar #wp-admin-bar-zero-lingua-langs .zl-bar__here .ab-item{color:#f0f0f1;font-weight:600;pointer-events:none}#wpadminbar{@media (max-width: 782px){li#wp-admin-bar-zero-lingua{display:block;position:static}#wp-admin-bar-zero-lingua>.ab-sub-wrapper{inset-inline:0}#wp-admin-bar-zero-lingua>.ab-item{inline-size:52px;padding:0;justify-content:center}#wp-admin-bar-zero-lingua .zl-bar__seal svg{width:26px;height:26px}#wp-admin-bar-zero-lingua .zl-bar__text{position:absolute;clip-path:inset(50%)}}}';

	private static ?self $shell_owner = null;

	public function __construct(
		private readonly Hub $hub,
		private readonly AiSettings $ai_settings,
		private readonly License $license,
		private readonly Authz $authz,
		private readonly Context $context,
		private readonly TranslationMemory $tm,
		private readonly ?\ZeroLingua\Frontend\WsFormTranslator $forms = null
	) {}

	/** @return array<int,array<string,mixed>> each visible row of the page's embedded forms, in the bar's row shape plus its WS Form name. */
	private function formRows( int $post_id ): array {
		$names = array();
		if ( null !== $this->forms ) {
			$raw = get_post_field( 'post_content', $post_id, 'raw' );
			foreach ( \ZeroLingua\Frontend\WsFormTranslator::embeddedFormIds( is_scalar( $raw ) ? (string) $raw : '' ) as $form_id ) {
				$names += $this->forms->visibleRows( (int) $form_id );
			}
		}
		$hashes = array_keys( $names );
		$src    = $this->tm->rows()->sourcesForHashes( $hashes );
		$tr     = $this->tm->rows()->translationsForHashes( $hashes );
		$meta   = $this->tm->rows()->translationMetaForHashes( $hashes );
		return array_values( array_map( static fn( string $h ): array => array( 'hash' => $h, 'source' => (string) ( $src[ $h ] ?? '' ), 'translations' => $tr[ $h ] ?? array(), 'meta' => $meta[ $h ] ?? array(), 'formRole' => $names[ $h ] ), array_filter( $hashes, static fn( string $h ): bool => isset( $src[ $h ] ) ) ) );
	}

	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 100 );
		add_filter( 'template_include', array( $this, 'standaloneTemplate' ), 999 );
		add_action( 'rest_api_init', array( $this, 'registerBootRoute' ) );
	}

	/** Whether `?zero-lingua` should render the minimal shell (root console, never page-context or anonymous). */
	public static function shouldUseShell( bool $standalone, bool $in_builder, bool $in_elementor, bool $singular, bool $front ): bool {
		return $standalone && ! $in_builder && ! $in_elementor && ! self::pageIsContext( true, false, false, $singular, $front );
	}

	/** Whether front-end bar mode should defer panel assets and context until the editor opens it. */
	public static function shouldDeferBar( bool $bar, bool $overlay, bool $reviewer_auto, string $deep_item, string $deep_settings, string $deep_scope, bool $force_open ): bool {
		return $bar && ! $overlay && ! $reviewer_auto && '' === $deep_item && '' === $deep_settings && '' === $deep_scope && ! $force_open;
	}

	/**
	 * @param mixed $template the path, or what another plugin's callback made of it
	 * @return mixed
	 */
	public function standaloneTemplate( $template ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only console door check.
		if ( is_admin() || ! self::shouldUseShell( isset( $_GET['zero-lingua'] ), self::ETCH_MAGIC === RequestText::query( 'etch' ), isset( $_GET['elementor-preview'] ), is_singular(), is_front_page() ) || ! Authz::translator() ) {
			return $template;
		}
		self::$shell_owner = $this;
		return __DIR__ . '/standalone-shell.php';
	}

	public static function renderShell(): void {
		self::$shell_owner?->outputShell();
	}

	/** Internal boot route for the deferred front-end bar loader (PanelLocale switches locale automatically). */
	public function registerBootRoute(): void {
		register_rest_route(
			'zero-lingua/v1',
			'/panel-boot',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'restBoot' ),
				'permission_callback' => static fn(): bool => Authz::translator(),
				'args'                => array(
					'post_id'      => array( 'type' => 'integer', 'default' => 0 ),
					'on_source'    => array( 'type' => 'boolean', 'default' => false ),
					'open_item'    => array( 'type' => 'string', 'default' => '' ),
					'open_name'    => array( 'type' => 'string', 'default' => '' ),
					'page_items'   => array( 'type' => 'string', 'default' => '' ),
					'page_title'   => array( 'type' => 'string', 'default' => '' ),
					'page_type'    => array( 'type' => 'string', 'default' => '' ),
					'fe_templates' => array( 'type' => 'string', 'default' => '' ),
				),
			)
		);
	}

	/** @param \WP_REST_Request<array<string,mixed>> $request */
	public function restBoot( \WP_REST_Request $request ): \WP_REST_Response {
		$p          = static function ( string $key ) use ( $request ): string {
			$v = $request->get_param( $key );
			return is_scalar( $v ) ? (string) $v : '';
		};
		$raw_pid    = $request->get_param( 'post_id' );
		$post_id    = is_scalar( $raw_pid ) ? absint( $raw_pid ) : 0;
		$on_source  = (bool) $request->get_param( 'on_source' );
		$raw_item   = sanitize_text_field( $p( 'open_item' ) );
		$open_item  = 1 === preg_match( '/^[a-z_]+:[0-9]+$/', $raw_item ) ? $raw_item : '';
		$open_name  = '' !== $open_item ? sanitize_text_field( $p( 'open_name' ) ) : '';
		$list_ids   = array_slice( array_values( array_filter( array_map( 'intval', explode( ',', $p( 'page_items' ) ) ) ) ), 0, AdminBarChip::LISTED_MAX );
		$page_items = array() !== $list_ids ? self::setItems( $list_ids, sanitize_text_field( $p( 'page_title' ) ) ) + array( 'type' => sanitize_key( $p( 'page_type' ) ) ) : array();
		$extra_tpls = array_slice( array_values( array_filter( array_map( 'intval', explode( ',', $p( 'fe_templates' ) ) ) ) ), 0, 50 );
		$payload    = $this->buildPayload( $post_id, false, true, false, $on_source, $open_item, $open_name, '', '', $page_items, $extra_tpls );
		wp_register_script( 'zl-panel', ZERO_LINGUA_URL . 'assets/panel.js', array( 'wp-i18n' ), $this->assetVer( 'assets/panel.js' ), true );
		$raw_i18n = load_script_textdomain( 'zl-panel', 'zero-lingua', ZERO_LINGUA_DIR . 'languages' );
		$i18n     = is_string( $raw_i18n ) && '' !== $raw_i18n ? json_decode( $raw_i18n, true ) : null;
		return rest_ensure_response( array( 'panel' => $payload, 'i18n' => is_array( $i18n ) ? $i18n : null ) );
	}

	/** The panel's item deep link, `?zl_item=kind:id`, or '' when there is none. A STRING OR NOTHING (Core\RequestText). */
	public static function deepLinkItem(): string {
		$item = sanitize_text_field( RequestText::query( 'zl_item' ) );
		return 1 === preg_match( '/^[a-z_]+:[0-9]+$/', $item ) ? $item : '';
	}

	/**
	 * The settings-tab deep link, `?zero-lingua&zl_settings=engine`, or ''. Only a tab
	 * the drawer has; a string or nothing, for the reason deepLinkItem() gives.
	 */
	public static function deepLinkSettings(): string {
		$tab = sanitize_key( RequestText::query( 'zl_settings' ) );
		// The drawer's tabs, plus the old names it still answers to (`context` and
		// `glossary` land on the writing style) — a link in a mail keeps working.
		return in_array( $tab, array_merge( array_keys( SettingsTabs::names() ), array( 'context', 'glossary' ) ), true ) ? $tab : '';
	}

	/**
	 * The scope deep link, `?zero-lingua&zl_scope=<scope>`, or '': `written` (the written-language
	 * notice), `review` (the WPML import's end: the review queue) or `aside` (the same queue). A string
	 * or nothing, for the reason deepLinkItem() gives.
	 */
	public static function deepLinkScope(): string {
		$scope = sanitize_key( RequestText::query( 'zl_scope' ) );
		return in_array( $scope, array( 'written', 'review', 'aside' ), true ) ? $scope : '';
	}

	/** Is the page being looked at the console's context? */
	public static function pageIsContext( bool $standalone, bool $bar, bool $in_bricks, bool $singular, bool $front ): bool {
		return $singular && ( $bar || $in_bricks || ( $standalone && ! $front ) );
	}

	/**
	 * The scope bar the console is built from (`/scopes`): its pills and its post types. The
	 * «to review» pill counts the queue apart (RestApi\ReviewQueueRoutes::count()).
	 *
	 * @return array<string,mixed>
	 */
	public static function scopes( Hub $hub ): array {
		// A reviewer alone sees only its types: the site-wide scopes are Authz::siteWide()'s.
		$mine = static fn( array $list ): array => Authz::siteWide() ? $list
			: array_values( array_filter( $list, static fn( array $p ): bool => in_array( $p['key'], Authz::reviewerTypes(), true ) ) );
		return array(
			'pills'     => $mine( $hub->pillDescriptors() ),
			'postTypes' => $mine( $hub->postTypeDescriptors() ),
		);
	}

	/**
	 * The console's SET scope as it lands on one (cfg.pageItems, panel.js landOnPage()): the post
	 * ids, the scope's title, and its chip's count.
	 *
	 * @param list<int> $ids
	 * @return array{ids:list<int>,title:string,label:string}
	 */
	private static function setItems( array $ids, string $title ): array {
		return array(
			'ids'   => $ids,
			'title' => $title,
			/* translators: %d is how many items (pages, posts, menus…) the scope holds. */
			'label' => sprintf( _n( '%d item', '%d items', count( $ids ), 'zero-lingua' ), count( $ids ) ),
		);
	}

	/** The console opened on a scope (deepLinkScope()), for a wp-admin notice or WP-CLI to link. */
	public static function scopeUrl( string $scope ): string {
		return HomeUrl::root() . '?zero-lingua&zl_scope=' . rawurlencode( $scope );
	}

	/** The console opened on one post's texts, for the post's metabox or a wp-admin notice. */
	public static function postUrl( int $post_id ): string {
		return HomeUrl::root() . '?zero-lingua&post_id=' . $post_id;
	}

	public function enqueue(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- builder context, not a form submission.
		if ( isset( $_GET['elementor-preview'] ) ) {
			return;
		}
		$standalone = isset( $_GET['zero-lingua'] );
		$in_builder = self::ETCH_MAGIC === RequestText::query( 'etch' );
		$in_bricks  = ! is_admin() && function_exists( 'bricks_is_builder_main' ) && bricks_is_builder_main();
		$overlay    = OverlayRequest::isOverlay();
		$bar        = ! $standalone && ! $in_builder && ! is_admin() && Authz::barEnabled();
		if ( ! $standalone && ! $in_builder && ! $bar && ! $in_bricks ) {
			return;
		}
		$force_open = isset( $_GET['zl_bar'] ) || isset( $_GET['zl_open'] ) || \ZeroLingua\Setup\Setup::isWelcoming();
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! ( $bar ? Authz::barHere() : Authz::translator() ) ) {
			return;
		}
		if ( $bar && ! $this->context->isDefault()
			&& \ZeroLingua\ReviewerInvite\ReviewerInvite::isMagicReviewer( function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0 )
			&& ! in_array( $this->context->code(), array_column( $this->hub->languages(), 'code' ), true ) ) {
			return;
		}
		$req           = $this->resolveRequest( $standalone, $bar, $in_bricks );
		$on_source     = $bar && $this->context->isDefault();
		$reviewer_auto = $bar && $req['post_id'] > 0 && ! $on_source && ! Authz::siteWide() && Authz::canEditPost( $req['post_id'] ) && (bool) get_post( $req['post_id'] );
		if ( self::shouldDeferBar( $bar, $overlay, $reviewer_auto, $req['deep_item'], $req['open_settings'], $req['open_scope'], $force_open ) ) {
			$this->deferBar( $req['post_id'], $on_source, $req['open_item'], $req['open_name'] );
			return;
		}
		PanelLocale::enter();
		$page_items = array();
		if ( $bar && ! $req['post_id'] && '' === $req['open_item'] && '' === $req['open_scope'] && '' === $req['open_settings'] ) {
			$listed = AdminBarChip::listedPostIds();
			if ( array() !== $listed ) {
				$listing    = get_queried_object();
				$page_items = self::setItems( $listed, self::listingTitle() ) + array( 'type' => $listing instanceof \WP_Post_Type ? $listing->name : '' );
			}
		}
		$payload = $this->buildPayload( $req['post_id'], $standalone, $bar, $in_bricks, $on_source, $req['open_item'], $req['open_name'], $req['open_settings'], $req['open_scope'], $page_items, array(), $reviewer_auto ? $this->context->code() : '' );
		$this->enqueueAssets( $payload, $bar );
		PanelLocale::scriptTranslations( 'zl-panel', 'zero-lingua', ZERO_LINGUA_DIR . 'languages' );
		PanelLocale::leave();
	}

	/** Minimal standalone HTML shell for root `/?zero-lingua` (skips theme/builder rendering). */
	private function outputShell(): void {
		$req = $this->resolveRequest( true, false, false );
		PanelLocale::enter();
		$payload = $this->buildPayload( $req['post_id'], true, false, false, false, $req['open_item'], $req['open_name'], $req['open_settings'], $req['open_scope'], array() );
		$styles  = $this->enqueueAssets( $payload, false );
		PanelLocale::scriptTranslations( 'zl-panel', 'zero-lingua', ZERO_LINGUA_DIR . 'languages' );
		$title   = 'Zerø Lingua — ' . get_bloginfo( 'name' );
		PanelLocale::leave();
		$fonts_hints = in_array( 'zl-fonts', $styles, true )
			? '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
			: '';
		echo '<!doctype html><html ';
		language_attributes();
		echo '><head><meta charset="' . esc_attr( (string) get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="dark light">' . $fonts_hints . '<title>' . esc_html( $title ) . '</title><style>html,body{margin:0;background:#16140f;color-scheme:dark light}</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant preconnect links.
		wp_print_styles( $styles );
		echo '</head><body class="zl-shell">';
		wp_print_scripts( array( 'zl-panel' ) );
		echo '</body></html>';
	}

	/** Defer panel assets and Hub context on front-end pages until the chip, hash, zlOpenPanel or ⌘K opens it. */
	private function deferBar( int $post_id, bool $on_source, string $open_item, string $open_name ): void {
		wp_add_inline_style( 'admin-bar', self::CHIP_CSS );
		$post_id    = ( $post_id > 0 && Authz::canEditPost( $post_id ) && get_post( $post_id ) ) ? $post_id : 0;
		$page_items = array();
		$page_title = '';
		$page_type  = '';
		if ( ! $post_id && '' === $open_item ) {
			$page_items = AdminBarChip::listedPostIds();
			if ( array() !== $page_items ) {
				$listing    = get_queried_object();
				$page_type  = $listing instanceof \WP_Post_Type ? $listing->name : '';
				$page_title = PanelLocale::speak( static fn(): string => self::listingTitle() );
			}
		}
		$fonts_on = (bool) Hooks::filter( 'zero_lingua/load_builder_fonts', \ZeroLingua\Core\SiteOptions::fonts() );
		add_action(
			'wp_footer',
			function () use ( $post_id, $on_source, $open_item, $open_name, $page_items, $page_title, $page_type, $fonts_on ): void {
				$fe_tpls = array();
				if ( BricksDocuments::active() ) {
					$fe_tpls = array_merge( $fe_tpls, \ZeroLingua\Bricks\Templates::ids() );
				}
				if ( defined( 'ELEMENTOR_VERSION' ) && \ZeroLingua\Elementor\Documents::active() ) {
					$fe_tpls = array_merge( $fe_tpls, \ZeroLingua\Elementor\Templates::ids() );
				}
				$boot = array(
					'restBase'    => esc_url_raw( rest_url( 'zero-lingua/v1/' ) ),
					'nonce'       => wp_create_nonce( 'wp_rest' ),
					'nonceUrl'    => admin_url( 'admin-ajax.php?action=rest-nonce', 'relative' ),
					'postId'      => $post_id,
					'onSource'    => $on_source,
					'openItem'    => $open_item,
					'openName'    => $open_name,
					'pageItems'   => $page_items,
					'pageTitle'   => $page_title,
					'pageType'    => $page_type,
					'feTemplates' => array_values( array_unique( array_map( 'intval', $fe_tpls ) ) ),
					'license'     => array( 'configured' => $this->license->isConfigured(), 'status' => $this->license->knownStatus() ),
					'fonts'       => $fonts_on ? self::FONTS_URL : '',
					'css'         => array(
						ZERO_LINGUA_URL . 'assets/zl-tokens.css?ver=' . rawurlencode( $this->assetVer( 'assets/zl-tokens.css' ) ),
						ZERO_LINGUA_URL . 'assets/panel.css?ver=' . rawurlencode( $this->assetVer( 'assets/panel.css' ) ),
						ZERO_LINGUA_URL . 'assets/panel-mount.css?ver=' . rawurlencode( $this->assetVer( 'assets/panel-mount.css' ) ),
					),
					'deps'        => $this->scriptDepUrls( 'wp-i18n' ),
					'panel'       => ZERO_LINGUA_URL . 'assets/panel.js?ver=' . rawurlencode( $this->assetVer( 'assets/panel.js' ) ),
					'bar'         => ZERO_LINGUA_URL . 'assets/panel.bar.js?ver=' . rawurlencode( $this->assetVer( 'assets/panel.js' ) ),
					'barCss'      => ZERO_LINGUA_URL . 'assets/panel.bar.css?ver=' . rawurlencode( $this->assetVer( 'assets/panel.bar.css' ) ),
				);
				$js   = '(function(c){var d=document,w=window,p=null,done=false;w.ZL_PANEL={restBase:c.restBase,nonce:c.nonce,postId:c.postId};'
					. 'function css(u,wt,pt){var l=d.createElement("link");l.rel="stylesheet";l.href=u;if(pt)l.setAttribute("data-zl-part-css",pt);if(!wt){d.head.appendChild(l);return Promise.resolve();}return new Promise(function(r){var f=0,go=function(v){if(f)return;f=1;clearTimeout(tm);l.setAttribute("data-zl-loaded",v);if(v==="err"&&pt)l.remove();r();};var tm=setTimeout(function(){go("err");},3000);l.onload=function(){go("1");};l.onerror=function(){go("err");};d.head.appendChild(l);});}'
					. 'function js(u){return new Promise(function(ok,ko){var s=d.createElement("script");s.src=u;s.onload=ok;s.onerror=ko;d.head.appendChild(s);});}'
					. 'function load(wb){if(done)return Promise.resolve();if(wb&&c.bar&&!d.querySelector("link[data-zl-bar]")){var pl=d.createElement("link");pl.rel="preload";pl.as="script";pl.href=c.bar;pl.setAttribute("data-zl-bar","1");d.head.appendChild(pl);}if(wb&&p&&c.barCss&&!d.querySelector("link[data-zl-bar-css],link[data-zl-part-css=bar]")){var pc=d.createElement("link");pc.rel="preload";pc.as="style";pc.href=c.barCss;pc.setAttribute("data-zl-bar-css","1");d.head.appendChild(pc);}if(p)return p;if(c.fonts)css(c.fonts,false);'
					. 'var sh=wb&&c.barCss?[[c.css[0]],[c.css[1]],[c.barCss,"bar"],[c.css[2]]]:c.css.map(function(u){return[u];});'
					. 'var st=Promise.all(sh.map(function(x){return css(x[0],true,x[1]);}));'
					. 'var dp=(w.wp&&w.wp.i18n)?Promise.resolve():c.deps.reduce(function(q,u){return q.then(function(){return js(u);});},Promise.resolve());'
					. 'var q=new URLSearchParams({post_id:String(c.postId),on_source:c.onSource?"1":"0"});'
					. 'if(c.openItem)q.set("open_item",c.openItem);if(c.openName)q.set("open_name",c.openName);'
					. 'if(c.pageItems.length){q.set("page_items",c.pageItems.join(","));if(c.pageTitle)q.set("page_title",c.pageTitle);if(c.pageType)q.set("page_type",c.pageType);}'
					. 'if(c.feTemplates.length)q.set("fe_templates",c.feTemplates.join(","));'
					. 'var ask=function(){return fetch(c.restBase+"panel-boot?"+q.toString(),{credentials:"same-origin",headers:{"X-WP-Nonce":c.nonce}});};'
					// A page left open outlives its nonce: rest.ts::restFetch() does the same once the panel is here.
					. 'var bt=ask().then(function(r){return 403!==r.status?r:fetch(c.nonceUrl,{credentials:"same-origin"}).then(function(n){return n.text();}).then(function(t){t=t.trim();if(!/^[a-f0-9]{10}$/.test(t))return r;c.nonce=t;return ask();});}).then(function(r){if(!r.ok)throw new Error("HTTP "+r.status);return r.json();});'
					. 'return p=Promise.all([st,dp,bt]).then(function(res){var b=res[2];'
					. 'if(b.i18n&&w.wp&&w.wp.i18n){var ld=b.i18n.locale_data["zero-lingua"]||b.i18n.locale_data.messages;if(ld){ld[""]=ld[""]||{};ld[""].domain="zero-lingua";w.wp.i18n.setLocaleData(ld,"zero-lingua");}}'
					. 'w.ZL_PANEL=b.panel;return js(c.panel);}).then(function(){done=true;}).catch(function(e){p=null;throw e;});}'
					. 'var hh=function(){return /(?:^|[#&])zl-es=[a-z0-9_-]+/i.test(location.hash||"");};'
					. 'w.zlOpenPanel=function(f){return load(false).then(function(){if(done)w.zlOpenPanel(!!f);});};'
					. 'w.addEventListener("hashchange",function(){if(!done&&hh())load(true);});'
					. 'd.addEventListener("click",function(e){if(done)return;var a=e.target&&e.target.closest&&e.target.closest("#wp-admin-bar-zero-lingua a");if(!a)return;'
					. 'if(/(?:^|[#&])zl-es=/i.test(a.hash||"")){if(a.origin===location.origin&&a.pathname.replace(/\/+$/,"")===location.pathname.replace(/\/+$/,"")&&a.search===location.search){e.preventDefault();location.hash=a.hash;load(true);}return;}'
					. 'var li=a.closest("li");if(!li)return;if("wp-admin-bar-zero-lingua-open"===li.id){e.preventDefault();load(false).then(function(){w.zlOpenPanel(true);});return;}'
					. 'if("wp-admin-bar-zero-lingua"===li.id){e.preventDefault();var f=li.querySelector(".ab-sub-wrapper a");if(f)f.click();}});'
					. 'w.addEventListener("keydown",function(e){if(done||!(e.metaKey||e.ctrlKey)||e.altKey||e.shiftKey||(e.key!=="k"&&e.key!=="K"))return;e.preventDefault();e.stopImmediatePropagation();'
					. 'load(false).then(function(){w.dispatchEvent(new KeyboardEvent("keydown",{key:"k",metaKey:e.metaKey,ctrlKey:e.ctrlKey,bubbles:true,cancelable:true}));});},true);'
					. 'if(hh())load(true);})(' . wp_json_encode( $boot ) . ');';
				wp_print_inline_script_tag( $js, array( 'id' => 'zl-panel-loader' ) );
			},
			20
		);
	}

	/** @return array{post_id:int,deep_item:string,open_item:string,open_name:string,open_settings:string,open_scope:string} */
	private function resolveRequest( bool $standalone, bool $bar, bool $in_bricks ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only context selection.
		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		if ( ! $post_id && self::pageIsContext( $standalone, $bar, $in_bricks, is_singular(), is_front_page() ) ) {
			$post_id = (int) get_queried_object_id();
		}
		$deep_item     = self::deepLinkItem();
		$open_item     = $deep_item;
		$open_settings = self::deepLinkSettings();
		$open_scope    = self::deepLinkScope();
		$open_scope    = 'aside' === $open_scope ? 'review' : $open_scope;
		if ( '' === $open_item && ! $post_id && $bar && ( is_category() || is_tag() || is_tax() ) ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Term ) {
				$open_item = 'term:' . $queried->term_id;
			}
		}
		$open_name = '';
		if ( '' !== $open_item && str_starts_with( $open_item, 'term:' ) ) {
			$linked    = get_term( (int) substr( $open_item, 5 ) );
			$open_name = $linked instanceof \WP_Term ? (string) $linked->name : '';
			if ( '' === $open_name ) {
				$open_item = '';
			}
		} elseif ( '' !== $open_item && str_starts_with( $open_item, 'menu:' ) ) {
			$linked    = wp_get_nav_menu_object( (int) substr( $open_item, 5 ) );
			$open_name = $linked ? (string) $linked->name : '';
			if ( '' === $open_name ) {
				$open_item = '';
			}
		}
		return compact( 'post_id', 'deep_item', 'open_item', 'open_name', 'open_settings', 'open_scope' );
	}

	private function assetVer( string $rel ): string {
		return (string) ( @filemtime( ZERO_LINGUA_DIR . $rel ) ?: ZERO_LINGUA_VERSION ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	/** @return list<string> ordered script URLs for $handle and its dependencies. */
	private function scriptDepUrls( string $handle ): array {
		$scripts = wp_scripts();
		$urls    = array();
		$walk    = static function ( string $h ) use ( &$walk, $scripts, &$urls ): void {
			$obj = $scripts->registered[ $h ] ?? null;
			if ( ! $obj ) {
				return;
			}
			foreach ( (array) $obj->deps as $dep ) {
				$walk( (string) $dep );
			}
			if ( is_string( $obj->src ) && '' !== $obj->src && ! isset( $urls[ $h ] ) ) {
				$src        = str_starts_with( $obj->src, 'http' ) || str_starts_with( $obj->src, '//' ) ? $obj->src : $scripts->base_url . $obj->src;
				$ver        = is_string( $obj->ver ) && '' !== $obj->ver ? $obj->ver : (string) $scripts->default_version;
				$urls[ $h ] = '' !== $ver ? add_query_arg( 'ver', $ver, $src ) : $src;
			}
		};
		$walk( $handle );
		return array_values( $urls );
	}

	/**
	 * Enqueue the panel's CSS, JS and ZL_PANEL payload; returns enqueued style handles.
	 * @param array<string,mixed> $payload
	 * @return list<string>
	 */
	private function enqueueAssets( array $payload, bool $bar ): array {
		$styles = array();
		if ( (bool) Hooks::filter( 'zero_lingua/load_builder_fonts', \ZeroLingua\Core\SiteOptions::fonts() ) ) {
			wp_enqueue_style( 'zl-fonts', self::FONTS_URL, array(), null );
			$styles[] = 'zl-fonts';
		}
		wp_enqueue_style( 'zl-tokens', ZERO_LINGUA_URL . 'assets/zl-tokens.css', array(), $this->assetVer( 'assets/zl-tokens.css' ) );
		wp_enqueue_style( 'zl-panel', ZERO_LINGUA_URL . 'assets/panel.css', array( 'zl-tokens' ), $this->assetVer( 'assets/panel.css' ) );
		$mount_deps = array( 'zl-panel' );
		array_push( $styles, 'zl-tokens', 'zl-panel' );
		if ( $bar ) {
			wp_enqueue_style( 'zl-panel-bar', ZERO_LINGUA_URL . 'assets/panel.bar.css', array( 'zl-panel' ), $this->assetVer( 'assets/panel.bar.css' ) );
			$mount_deps = array( 'zl-panel-bar' );
			$styles[]   = 'zl-panel-bar';
		}
		wp_enqueue_style( 'zl-panel-mount', ZERO_LINGUA_URL . 'assets/panel-mount.css', $mount_deps, $this->assetVer( 'assets/panel-mount.css' ) );
		$styles[] = 'zl-panel-mount';
		wp_enqueue_script( 'zl-panel', ZERO_LINGUA_URL . 'assets/panel.js', array( 'wp-i18n' ), $this->assetVer( 'assets/panel.js' ), true );
		if ( $bar && ( BricksDocuments::active() || ( defined( 'ELEMENTOR_VERSION' ) && \ZeroLingua\Elementor\Documents::active() ) ) ) {
			add_action(
				'wp_footer',
				function (): void {
					wp_add_inline_script( 'zl-panel', 'if ( window.ZL_PANEL ) { window.ZL_PANEL.feTemplates = ' . wp_json_encode( $this->hub->feTemplateIds() ) . '; }', 'before' );
				},
				15
			);
		}
		wp_localize_script( 'zl-panel', 'ZL_PANEL', $payload );
		return $styles;
	}

	/**
	 * Build the ZL_PANEL payload (eager enqueue, standalone shell and /panel-boot).
	 * @param array<string,mixed> $page_items
	 * @param list<int>           $extra_templates
	 * @return array<string,mixed>
	 */
	private function buildPayload( int $post_id, bool $standalone, bool $bar, bool $in_bricks, bool $on_source, string $open_item, string $open_name, string $open_settings, string $open_scope, array $page_items, array $extra_templates = array(), string $reviewer_lang = '' ): array {
		$context = null;
		if ( $post_id && Authz::canEditPost( $post_id ) && get_post( $post_id ) ) {
			$context = $this->hub->currentContext( $post_id );
		} else {
			$post_id = 0;
		}
		$updates = new UpdateChecker();
		$langs   = $this->hub->languages();
		$uid     = get_current_user_id();
		if ( \ZeroLingua\ReviewerInvite\ReviewerInvite::isMagicReviewer( $uid ) ) {
			$allowed = array_flip( ( new \ZeroLingua\ReviewerInvite\ReviewerInvite( new \ZeroLingua\Lang\Registry() ) )->allowedLanguagesForUser( $uid ) );
			$langs   = array_values( array_filter( $langs, static fn( array $l ): bool => isset( $allowed[ (string) ( $l['code'] ?? '' ) ] ) ) );
			if ( is_array( $context ) && is_array( $context['items'] ?? null ) ) {
				foreach ( $context['items'] as $idx => $item ) {
					if ( is_array( $item ) && is_array( $item['langs'] ?? null ) ) {
						$context['items'][ $idx ]['langs'] = array_values( array_filter( $item['langs'], static fn( array $l ): bool => isset( $allowed[ (string) ( $l['code'] ?? '' ) ] ) ) );
					}
				}
			}
		}
		$fe_tpls = $bar ? array_values( array_unique( array_merge( $this->hub->feTemplateIds(), $extra_templates ) ) ) : array();
		return array(
			'restBase'         => esc_url_raw( rest_url( 'zero-lingua/v1/' ) ),
			'nonce'            => wp_create_nonce( 'wp_rest' ),
			'nonceUrl'         => admin_url( 'admin-ajax.php?action=rest-nonce', 'relative' ),
			'partUrl'          => ZERO_LINGUA_URL . 'assets/panel.{part}.js?ver=' . rawurlencode( $this->assetVer( 'assets/panel.js' ) ),
			'partCss'          => array(
				'bar'      => ZERO_LINGUA_URL . 'assets/panel.bar.css?ver=' . rawurlencode( $this->assetVer( 'assets/panel.bar.css' ) ),
				'settings' => ZERO_LINGUA_URL . 'assets/panel.settings.css?ver=' . rawurlencode( $this->assetVer( 'assets/panel.settings.css' ) ),
			),
			'postId'           => $post_id,
			'workKey'          => SettingsPage::workKey(),
			'openItem'         => $open_item,
			'openName'         => $open_name,
			'openSettings'     => $open_settings,
			'openScope'        => $open_scope,
			'pageItems'        => $page_items,
			'hasKey'           => $this->ai_settings->hasKey(),
			'aiLocal'          => '' !== $this->ai_settings->baseUrl(),
			'aiCanChat'         => 'deepl' !== $this->ai_settings->provider(),
			'canTranslateImage' => self::canTranslateImage( $this->ai_settings ),
			'voiceHint'         => $this->voiceHint( $langs ),
			'canManage'        => current_user_can( 'manage_options' ),
			'neverFields'      => \ZeroLingua\Core\SiteOptions::neverFields(),
			'reviewMode'       => true,
			'canApprove'       => Authz::canApprove(),
			'canAi'            => Authz::canAi(),
			'canSite'          => Authz::siteWide(),
			'canApproveGlobal' => $this->authz->canApproveOwnerless(),
			'license'          => array(
				'configured'       => $this->license->isConfigured(),
				'connectAvailable' => \ZeroLingua\License\LicenseConnect::available(),
				'status'           => $this->license->knownStatus(),
				'active'           => 'active' === $this->license->knownStatus(),
				'unlocked'         => $this->license->knownUnlocked(),
				'hasKey'           => '' !== $this->license->key(),
				'expires'          => $this->license->expires(),
			),
			'updates'          => array(
				'host'     => $updates->host(),
				'counted'  => $updates->statsEnabled(),
				'checkUrl' => $updates->checkUrl(),
			),
			'adminUrl'         => esc_url_raw( admin_url( 'admin.php?page=zero-lingua' ) ),
			'mcp'              => array(
				'site'       => esc_url_raw( HomeUrl::identity() ),
				'user'       => wp_get_current_user()->user_login,
				'profileUrl' => esc_url_raw( admin_url( 'profile.php#application-passwords-section' ) ),
				'available'  => wp_is_application_passwords_available_for_user( wp_get_current_user() ),
				'coreRest'   => esc_url_raw( rest_url( 'wp/v2/' ) ),
			),
			'exportBase'       => esc_url_raw( admin_url( 'admin-post.php' ) ),
			'exportNonce'      => wp_create_nonce( 'zl_export' ),
			'brand'            => Brand::forJs(),
			'langs'            => $langs,
			'source'           => $this->hub->sourceLang(),
			'automation'       => array(
				'autoApproveAi'    => $this->ai_settings->autoApprove(),
				'autoApproveTypes' => $this->ai_settings->autoApproveTypes(),
				'autoQueueAi'      => $this->ai_settings->autoQueue(),
				'autoQueueTypes'   => $this->ai_settings->autoQueueTypes(),
				'budget'           => \ZeroLingua\AI\Usage::visible( $this->ai_settings ),
				'queueObserved'    => $this->ai_settings->queueObserved(),
			),
			'context'          => $context,
			'feTemplates'      => $fe_tpls,
			'sourceUrl'        => ( $bar && $post_id ) ? esc_url_raw( LinkLocalizer::sourcePermalink( $post_id ) ) : '',
			'onSource'         => $on_source,
			'homePath'         => $bar ? HomeUrl::path() : '',
			'formRows'         => $bar && $post_id && ! $on_source ? $this->formRows( $post_id ) : array(),
			'sourceEdit'       => ( $on_source && $post_id ) ? (string) get_edit_post_link( $post_id, 'raw' ) : '',
			'written'          => Authz::siteWide() && array() !== $this->hub->languages(),
			'wpmlImport'       => \ZeroLingua\Core\WpmlCompat::importer() && current_user_can( 'manage_options' ) ? admin_url( 'admin.php?page=zl-wpml-import' ) : '',
			'flags'            => array(
				'hasEtch'      => BlockFormats::etchActive(),
				'hasBricks'    => BricksDocuments::active(),
				'hasElementor' => defined( 'ELEMENTOR_VERSION' ) && \ZeroLingua\Elementor\Documents::active(),
				'standalone'   => $standalone,
				'bar'          => $bar,
				'reviewerBar'  => $reviewer_lang,
				'bricks'       => $in_bricks,
			),
			'bricksLimits'     => BricksFrontier::notes( class_exists( 'WooCommerce', false ) ),
			'elementorLimits'  => defined( 'ELEMENTOR_VERSION' ) ? \ZeroLingua\Elementor\Frontier::notes() : array(),
		);
	}

	/**
	 * Whether to invite a Pro site that translates by AI or by an agent to set its voice
	 * (L27841): no brief, no register and no language with its own register or tone yet.
	 * @param array<int,array<string,mixed>> $langs the panel's language chips.
	 */
	private function voiceHint( array $langs ): bool {
		if ( ! current_user_can( 'manage_options' ) || ! $this->license->knownUnlocked() ) {
			return false;
		}
		if ( '' !== trim( $this->ai_settings->context() ) || '' !== $this->ai_settings->formality() ) {
			return false;
		}
		foreach ( $langs as $l ) {
			$formality = is_scalar( $l['formality'] ?? null ) ? (string) $l['formality'] : '';
			$tone      = is_scalar( $l['tone'] ?? null ) ? (string) $l['tone'] : '';
			if ( '' !== $formality || '' !== $tone ) {
				return false;
			}
		}
		return $this->ai_settings->hasKey() || \ZeroLingua\Core\SiteOptions::mcpRemote() || $this->hasMcpPassword();
	}

	/** Whether the current user holds the application password the panel makes for agents (user meta, already cached). */
	private function hasMcpPassword(): bool {
		if ( ! class_exists( '\WP_Application_Passwords' ) ) {
			return false;
		}
		foreach ( \WP_Application_Passwords::get_user_application_passwords( get_current_user_id() ) as $pw ) {
			if ( 'Zerø Lingua MCP' === ( $pw['name'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What a listing page is, in the words WordPress gives it — the post type's own name on
	 * its archive («FAQs», «Products»), the archive title elsewhere — for the console's title
	 * over the posts it lists.
	 */
	private static function listingTitle(): string {
		if ( is_post_type_archive() ) {
			$type = get_queried_object();
			$name = $type instanceof \WP_Post_Type ? (string) $type->labels->name : '';
		} elseif ( is_search() ) {
			$name = __( 'Search results', 'zero-lingua' );
		} elseif ( is_home() ) {
			$name = __( 'Posts', 'zero-lingua' );
		} else {
			$name = wp_strip_all_tags( (string) get_the_archive_title() );
		}
		/* translators: %s: what the page lists, in WordPress's own words (FAQs, Products, an archive's title). */
		return '' === $name ? __( 'On this page', 'zero-lingua' ) : sprintf( __( 'On this page: %s', 'zero-lingua' ), $name );
	}

	public static function canTranslateImage( AiSettings $settings ): bool {
		return Authz::canAi() && current_user_can( 'upload_files' ) && ( new \ZeroLingua\AI\AiClient( $settings ) )->canTranslateImage();
	}
}
