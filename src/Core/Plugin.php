<?php
/**
 * Plugin orchestrator: wires the engine to WordPress.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

use ZeroLingua\Admin\AdminBarChip;
use ZeroLingua\Admin\BuilderPanel;
use ZeroLingua\Admin\Hub;
use ZeroLingua\Admin\PanelLocale;
use ZeroLingua\AI\AiSettings;
use ZeroLingua\Frontend\ClassicContentFilters;
use ZeroLingua\Frontend\CodeStrings;
use ZeroLingua\Frontend\DynamicFields;
use ZeroLingua\Frontend\PriceFormat;
use ZeroLingua\Frontend\LinkLocalizer;
use ZeroLingua\Frontend\ServedLinks;
use ZeroLingua\Frontend\LoopTranslator;
use ZeroLingua\Frontend\CookieBanner;
use ZeroLingua\Frontend\MediaAlt;
use ZeroLingua\Frontend\MenuTranslator;
use ZeroLingua\Frontend\OverlayRequest;
use ZeroLingua\Frontend\SiteStrings;
use ZeroLingua\Frontend\Switcher;
use ZeroLingua\Frontend\SwitcherBlock;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Frontend\TextGate;
use ZeroLingua\Frontend\TextPack;
use ZeroLingua\Frontend\WooAttributes;
use ZeroLingua\Frontend\WooEmails;
use ZeroLingua\Frontend\TemplateNumbers;
use ZeroLingua\Blocks\BindingValues;
use ZeroLingua\Bricks\BricksTranslator;
use ZeroLingua\Bricks\FieldValues;
use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Bricks\RestUrl as BricksRestUrl;
use ZeroLingua\Bricks\Templates as BricksTemplates;
use ZeroLingua\Bricks\FilterLabels as BricksFilterLabels;
use ZeroLingua\Bricks\SwitcherElement as BricksSwitcherElement;
use ZeroLingua\Bricks\LanguageCondition as BricksLanguageCondition;
use ZeroLingua\Elementor\Documents as ElementorDocuments;
use ZeroLingua\Elementor\ElementorTranslator;
use ZeroLingua\Elementor\SwitcherWidget as ElementorSwitcherWidget;
use ZeroLingua\Frontend\WsFormTranslator;
use ZeroLingua\Lang\Availability;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\LanguageSwitch;
use ZeroLingua\Lang\Registry;
use ZeroLingua\License\License;
use ZeroLingua\Render\PrimeList;
use ZeroLingua\Render\RenderAdapter;
use ZeroLingua\Render\WordPressContentAdapter;
use ZeroLingua\Render\WordPressHtmlSanitizer;
use ZeroLingua\Seam\HtmlSeam;
use ZeroLingua\Seam\Identity as SeamIdentity;
use ZeroLingua\Seam\Observed as SeamObserved;
use ZeroLingua\Seam\Segmenter as SeamSegmenter;
use ZeroLingua\Render\TitleTranslator;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Routing\InternalLinks;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Routing\Router;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Security\Authz;
use ZeroLingua\Seo\BricksPageSettings;
use ZeroLingua\Seo\FlatTemplates;
use ZeroLingua\Seo\Head;
use ZeroLingua\Seo\CanonicalLocalizer;
use ZeroLingua\Seo\JsonLd;
use ZeroLingua\Seo\MetaApplier;
use ZeroLingua\Seo\MetaCollector;
use ZeroLingua\Seo\SeoPlugin;
use ZeroLingua\Seo\SiteTemplates;
use ZeroLingua\Seo\MetaTemplateTranslator;
use ZeroLingua\Seo\Sitemap;
use ZeroLingua\Seo\SourceOnlyCache;
use ZeroLingua\Seo\SourceOnlyMemo;
use ZeroLingua\Seo\SourceOnlyStore;
use ZeroLingua\Seo\TitleVariables;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Store\TermRoutes;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\Numbers;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Translate\Status;

/** Composition root. Builds the pure core once and registers the thin WordPress adapters around it. */
final class Plugin {

	/** The re-collect pass this boot wired, for WP-CLI and the checks (zero_lingua_recollector()). */
	private static ?Recollector $recollector = null;

	public static function recollector(): ?Recollector {
		return self::$recollector;
	}

	/** The AI work queue this boot wired, for WP-CLI and the checks (zero_lingua_ai_queue()). */
	private static ?AiQueue $ai_queue = null;

	public static function aiQueue(): ?AiQueue {
		return self::$ai_queue;
	}

	/** @var (\Closure():\ZeroLingua\Detect\Boot)|null Lazy detector boot wired by this request, for checks. */
	private static ?\Closure $detect = null;

	public static function detect(): ?\ZeroLingua\Detect\Boot {
		return null === self::$detect ? null : ( self::$detect )();
	}

	/** The locale each language is shipped in (languages/, bin/i18n.sh); a variant reads it. */
	public const FAMILY = array(
		'ca' => 'ca',
		'de' => 'de_DE',
		'es' => 'es_ES',
		'fr' => 'fr_FR',
		'it' => 'it_IT',
	);

	/**
	 * `load_textdomain_mofile`: …/zero-lingua-de_CH.mo → …-de_DE.mo when de_CH has no file of its own there and
	 * de_DE has. Core derives the .l10n.php from this path, so one rewrite covers both formats.
	 *
	 * @param mixed $mofile
	 * @param mixed $domain
	 * @return mixed
	 */
	public static function mofileOfFamily( $mofile, $domain ) {
		if ( 'zero-lingua' !== $domain || ! is_string( $mofile ) ) {
			return $mofile;
		}
		$to = self::toFamily( $mofile, '\.mo' );
		// WordPress' own directory is left alone: 6.5/6.6 try it first and register our path only
		// when it fails, so rewriting there would skip that registration (and differ from 6.7+).
		if ( null === $to || ( defined( 'WP_LANG_DIR' ) && dirname( $mofile ) === WP_LANG_DIR . '/plugins' )
			|| is_readable( substr( $mofile, 0, -3 ) . '.l10n.php' ) || is_readable( $mofile ) ) {
			return $mofile;
		}
		return is_readable( substr( $to, 0, -3 ) . '.l10n.php' ) || is_readable( $to ) ? $to : $mofile;
	}

	/**
	 * `load_script_translation_file`: the same for a script's JSON (panel.js, the switcher block).
	 *
	 * @param mixed $file
	 * @param mixed $handle
	 * @param mixed $domain
	 * @return mixed
	 */
	public static function jsonOfFamily( $file, $handle, $domain ) {
		if ( 'zero-lingua' !== $domain || ! is_string( $file ) ) {
			return $file;
		}
		$to = self::toFamily( $file, '-[^/]+\.json' );
		if ( null === $to || is_readable( $file ) || ! is_readable( $to ) ) {
			return $file;
		}
		// Core tries WordPress' own directory after ours, under the same name: a variant file the
		// site keeps there (Loco Translate's «System») is its own, and wins over the family.
		return defined( 'WP_LANG_DIR' ) && is_readable( WP_LANG_DIR . '/plugins/' . basename( $file ) ) ? $file : $to;
	}

	/** The family's path for a variant's file of ours, or null (not ours, not a variant, no family). */
	private static function toFamily( string $path, string $tail ): ?string {
		if ( 1 !== preg_match( '#/zero-lingua-(([a-z]{2,3})_\w+)' . $tail . '$#', $path, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$to = self::FAMILY[ $m[2][0] ] ?? null;
		return null === $to || $to === $m[1][0] ? null : substr_replace( $path, $to, $m[1][1], strlen( $m[1][0] ) );
	}

	public static function watchShown(): void {
		NonFrontWiring::watchShown();
	}

	/** Registers Remote MCP and its `/.well-known/oauth-*` discovery only when opted in. */
	public static function registerMcpRemote( License $license ): void {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- prefix check only.
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		if ( SiteOptions::mcpRemote() && is_string( $path ) && str_starts_with( $path, '/.well-known/oauth-' ) ) {
			\ZeroLingua\McpRemote\OAuth::registerWellKnown();
		}
		if ( ! RequestKind::frontRead() && SiteOptions::mcpRemote() ) {
			( new \ZeroLingua\McpRemote\Server( $license ) )->register();
		}
	}

	/** Where our own words are read from: registered last in the boot, after the request's language is known. */
	private static function words(): void {
		// OUR OWN WORDS, ON EVERY REQUEST: languages/ beside this file is the only place they exist (no
		// wordpress.org pack, DECISIONS «La interfaz del plugin en cinco idiomas»), and this call is what
		// registers the path; it reads no file until a string is asked for (6.7+). A regional variant
		// reads its family's file (decision 9: de_CH → de_DE, es_MX → es_ES), before the call.
		add_filter( 'load_textdomain_mofile', array( self::class, 'mofileOfFamily' ), 10, 2 );
		add_filter( 'load_script_translation_file', array( self::class, 'jsonOfFamily' ), 10, 3 );
		load_plugin_textdomain(
			'zero-lingua',
			false,
			dirname( plugin_basename( ZERO_LINGUA_FILE ) ) . '/languages'
		);
	}

	/** Wire multisite lifecycle hooks on both front-end (`wp-signup.php`) and admin requests. */
	public static function wireMultisite( bool $front ): void {
		if ( ! is_multisite() ) {
			return;
		}
		if ( $front ) {
			add_action( 'switch_blog', array( \ZeroLingua\Multisite\Network::class, 'onSwitchBlog' ), 10, 2 );
			add_filter( 'wpmu_drop_tables', static fn( $tables, $blog_id = 0 ): array => ( new \ZeroLingua\Multisite\Network() )->onDropTables( $tables, $blog_id ), 10, 2 );
			add_action(
				'wp_uninitialize_site',
				static function ( $old_site ): void {
					( new \ZeroLingua\Multisite\Network() )->onUninitializeSite( $old_site );
				},
				10,
				1
			);
			if ( \ZeroLingua\Multisite\Network::isNetworkActive() ) {
				add_action(
					'wp_initialize_site',
					static function ( $new_site ): void {
						( new \ZeroLingua\Multisite\Network() )->onInitializeSite( $new_site );
					},
					20,
					1
				);
			}
			return;
		}
		if ( \ZeroLingua\Multisite\Network::active() ) {
			( new \ZeroLingua\Multisite\Network() )->register();
		}
	}

	/** Shared collaborators built in boot() and reused lazily by wireChrome() / wireNonFront(). */
	private Registry $registry;
	private Context $context;
	private TranslationMemory $tm;
	private Hasher $hasher;
	private Extractor $extractor;
	private Numbers $numbers;
	private Resolver $resolver;
	private Routes $routes;
	private \ZeroLingua\Store\PostAbsent $post_absent;
	private TermRoutes $term_routes;
	private UrlBases $url_bases;
	private LocalizedUrl $localized_urls;
	private Availability $avail;
	private ?MenuTranslator $menus                       = null;
	private ?TaxonomyTranslator $taxonomies              = null;
	private bool $woo                                    = false;
	private ?WooAttributes $woo_attributes               = null;
	private ?\ZeroLingua\Woo\SettingsText $woo_settings  = null;
	private ?\ZeroLingua\Woo\OrderItemText $order_items  = null;
	private ?SiteStrings $site_strings                   = null;
	private SiteTemplates|FlatTemplates|null $seo_templates = null;
	private ?LoopTranslator $loops                       = null;
	private ?WsFormTranslator $ws_forms                  = null;
	private bool $bricks_lane                            = false;
	private ?BricksTranslator $bricks                    = null;
	private ?BricksPageSettings $bricks_settings         = null;
	private ?ElementorTranslator $elementor              = null;
	private DynamicFields $dynamic_fields;
	private ?Router $router                              = null;
	private ?RenderAdapter $render_adapter               = null;
	private ?\ZeroLingua\Seam\LinkScan $link_scan        = null;
	private ?InternalLinks $internal_links               = null;
	private ?SeoPlugin $seo                              = null;
	private bool $dormant                                = false;
	private bool $card                                   = false;
	private bool $chrome_wired                           = false;
	private bool $url_front_wired                        = false;
	private bool $target_front_wired                     = false;
	private bool $non_front_wired                        = false;
	private ?Authz $authz                                = null;
	private ?StringMembership $membership                = null;
	private ?MetaCollector $meta_collector               = null;
	private ?\ZeroLingua\Lang\ContentLanguages $langs    = null;
	private ?Status $status                              = null;
	private ?AiSettings $ai_settings                     = null;
	private ?License $license                            = null;
	private ?TermRoutesCollector $term_routes_collector  = null;
	private ?Hub $hub                                    = null;

	private function menus(): MenuTranslator { return $this->menus ??= new MenuTranslator( $this->extractor, $this->tm, $this->resolver, $this->context ); }
	private function taxonomies(): TaxonomyTranslator { return $this->taxonomies ??= new TaxonomyTranslator( $this->extractor, $this->tm, $this->resolver, $this->context ); }
	private function siteStrings(): SiteStrings { return $this->site_strings ??= new SiteStrings( $this->extractor, $this->tm, $this->resolver, $this->context ); }
	private function loops(): LoopTranslator { return $this->loops ??= new LoopTranslator( $this->extractor, $this->tm, $this->resolver, $this->context ); }
	private function wooAttributes(): ?WooAttributes { return $this->woo ? ( $this->woo_attributes ??= new WooAttributes( $this->extractor, $this->tm, $this->resolver, $this->context ) ) : null; }
	private function seoTemplates(): SiteTemplates|FlatTemplates|null {
		$plugin = null === $this->seo_templates ? SeoPlugin::active() : null;
		if ( 'SEOPress' === $plugin?->name ) {
			$this->seo_templates = new SiteTemplates( $this->extractor, $this->tm, $this->resolver, $this->context );
		} elseif ( null !== $plugin && array() !== $plugin->flatTemplates ) {
			$this->seo_templates = new FlatTemplates( $this->extractor, $this->tm, $this->resolver, $this->context, $plugin->name, $plugin->flatTemplates );
		}
		return $this->seo_templates;
	}
	private function bricksSettings(): ?BricksPageSettings { return $this->bricks_lane ? ( $this->bricks_settings ??= new BricksPageSettings( $this->metaCollector(), $this->resolver, $this->context ) ) : null; }
	private function internalLinks(): InternalLinks { return $this->internal_links ??= new InternalLinks( $this->registry, $this->routes, $this->term_routes, $this->localized_urls, $this->url_bases, null, null, $this->avail ); }
	private function authz(): Authz { return $this->authz ??= new Authz( $this->tm ); }
	private function membership(): StringMembership { return $this->membership ??= new StringMembership(); }
	private function metaCollector(): MetaCollector { return $this->meta_collector ??= new MetaCollector( $this->extractor, $this->tm ); }
	private function contentLanguages(): \ZeroLingua\Lang\ContentLanguages { return $this->langs ??= new \ZeroLingua\Lang\ContentLanguages( $this->registry, $this->post_absent ); }
	private function status(): Status { return $this->status ??= new Status( $this->extractor, $this->tm, $this->metaCollector(), $this->contentLanguages() ); }
	private function aiSettings(): AiSettings { return $this->ai_settings ??= new AiSettings(); }
	private function license(): License { return $this->license ??= new License(); }
	private function termRoutesCollector(): TermRoutesCollector { return $this->term_routes_collector ??= new TermRoutesCollector( $this->registry, $this->term_routes, $this->extractor, $this->tm, $this->hasher ); }
	private function hub(): Hub { return $this->hub ??= new Hub( $this->registry, $this->status(), $this->routes, $this->extractor, $this->tm, $this->loops(), $this->membership(), $this->termRoutesCollector(), $this->taxonomies(), $this->menus(), $this->localized_urls, $this->ws_forms ); }

	public function boot(): void {
		$raw_db_ver    = get_option( Persisted::DB_VERSION, 0 );
		$db_ver        = is_numeric( $raw_db_ver ) ? (int) $raw_db_ver : 0;
		$maybe_blocked = ( $db_ver > 0 && $db_ver < 18 ) || ( 0 === $db_ver && false !== get_option( 'zs_lxe_db_version', false ) );
		if ( $maybe_blocked && Upgrader::floorBlocked() ) {
			self::words();
			add_action( 'admin_notices', array( Upgrader::class, 'floorBlockedNotice' ) );
			add_action( 'network_admin_notices', array( Upgrader::class, 'floorBlockedNotice' ) );
			return;
		}
		if ( 0 === $db_ver && ! $maybe_blocked && is_multisite() ) {
			( new Upgrader() )->schema();
		}
		$front           = RequestKind::frontRead();
		$registry        = new Registry();
		$context         = new Context( $registry );
		$tm              = new TranslationMemory();
		$hasher          = new Hasher();
		$content_adapter = new WordPressContentAdapter();
		$html_sanitizer  = new WordPressHtmlSanitizer();
		Extractor::setDefaultContent( $content_adapter );
		Resolver::setDefaultSanitizer( $html_sanitizer );
		$extractor       = new Extractor( $hasher, null, $content_adapter );
		$numbers         = new Numbers(
			static function () use ( $registry ): string {
				$loc = $registry->default()['locale'] ?? '';
				return is_scalar( $loc ) ? (string) $loc : '';
			},
			static function ( string $code ) use ( $registry ): string {
				$loc = $registry->get( $code )['locale'] ?? '';
				return is_scalar( $loc ) ? (string) $loc : '';
			}
		);
		$resolver        = new Resolver( $extractor, $tm, $hasher, $numbers, $html_sanitizer );
		$tm->setServedAs( \Closure::fromCallable( array( $resolver, 'servedAs' ) ) );
		$routes          = new Routes();
		$post_absent     = new \ZeroLingua\Store\PostAbsent();
		$term_routes     = new TermRoutes();
		$url_bases       = new UrlBases();
		$localized_urls  = new LocalizedUrl( $registry, $routes, $term_routes, $url_bases );
		$avail           = new Availability(
			$registry,
			$context,
			$post_absent,
			static function ( int $id, string $kind, array $lang ) use ( $localized_urls ): string {
				if ( \ZeroLingua\Store\PostAbsent::TERM === $kind ) {
					$term = get_term( $id );
					return $term instanceof \WP_Term ? $localized_urls->forTerm( $term, $lang ) : '';
				}
				$source = LinkLocalizer::sourcePermalink( $id );
				return '' === $source ? '' : $localized_urls->forPost( $id, $lang, $source );
			}
		);

		// WooCommerce and builder lanes load only when their host is present.
		$woo = class_exists( 'WooCommerce', false );
		$woo_settings_text = ! $woo ? null : new \ZeroLingua\Woo\SettingsText(
			$extractor,
			$context,
			static function ( string $hash, string $skeleton ) use ( $tm ): void {
				$tm->sources()->upsertSource( $hash, $skeleton, true, \ZeroLingua\Store\Producer::OPTION );
			},
			static fn( string $text, string $lang ): ?string => $resolver->translateText( $text, $lang ),
			null,
			static function ( array $texts, string $lang ) use ( $resolver ): void {
				$resolver->primeTexts( $texts, $lang );
			}
		);
		$ws_forms       = class_exists( '\WS_Form_Translate' ) ? new WsFormTranslator( $extractor, $tm, $resolver, $context ) : null;
		$template       = get_option( 'template' );
		$bricks_lane    = ( defined( 'BRICKS_VERSION' ) || ( is_string( $template ) && 'bricks' === $template ) ) && BricksDocuments::active();
		$elementor_lane = defined( 'ELEMENTOR_VERSION' ) && ElementorDocuments::active();
		$elementor      = $elementor_lane ? new ElementorTranslator( new ElementorDocuments( $extractor ), $tm, $resolver, $context ) : null;
		$bricks         = $bricks_lane ? new BricksTranslator( new BricksDocuments( $extractor ), $tm, $resolver, $context ) : null;
		$dynamic_fields = new DynamicFields( $extractor, $tm, $resolver, $context );
		SiteOptions::listenNeverFields(); // «never translate this field» (L26612)
		$field_values   = $bricks_lane ? new FieldValues( $dynamic_fields, $resolver ) : null;
		$binding_values = new BindingValues( $dynamic_fields );

		$this->registry       = $registry;
		$this->context        = $context;
		$this->tm             = $tm;
		$this->hasher         = $hasher;
		$this->extractor      = $extractor;
		$this->numbers        = $numbers;
		$this->resolver       = $resolver;
		$this->routes         = $routes;
		$this->post_absent    = $post_absent;
		$this->term_routes    = $term_routes;
		$this->url_bases      = $url_bases;
		$this->localized_urls = $localized_urls;
		$this->avail          = $avail;
		$this->woo            = $woo;
		$this->woo_settings   = $woo_settings_text;
		$this->ws_forms       = $ws_forms;
		$this->bricks_lane    = $bricks_lane;
		$this->bricks         = $bricks;
		$this->elementor      = $elementor;
		$this->dynamic_fields = $dynamic_fields;

		$dormant = WpmlCompat::wpmlActive();
		self::wireMultisite( $front );
		// Under WPML too: its guards keep a reviewer to the posts it reviews, whoever translates (B5).
		if ( \ZeroLingua\ReviewerInvite\ReviewerInvite::active( $front ) ) {
			( new \ZeroLingua\ReviewerInvite\ReviewerInvite( $registry ) )->register();
		}

		// A fresh install sleeps until its owner answers the setup card (src/Setup).
		$setup = (string) ( wp_load_alloptions()[ Persisted::SETUP ] ?? '' );
		$card  = in_array( $setup, array( 'pending', 'redirect' ), true ) && \ZeroLingua\Setup\Setup::pending();
		if ( $card ) {
			( new \ZeroLingua\Setup\Setup( $registry, $this->aiSettings(), $this->license() ) )->register();
			if ( ! $dormant && ! WpmlCompat::importer() ) {
				if ( ! $front ) { // only while the card waits: otherwise wireNonFront() registers them, once (P2-1)
					( new WpmlCompat() )->register();
					( new \ZeroLingua\License\UpdateChecker() )->register();
					( new \ZeroLingua\Admin\PluginRowNote() )->register();
					( new \ZeroLingua\License\LicenseRoutes( $this->license() ) )->register();
					$this->license()->register();
				}
				self::registerMcpRemote( $this->license() );
				require_once ZERO_LINGUA_DIR . 'src/api.php';
				add_shortcode( 'zero_lingua_switcher', '__return_empty_string' );
				self::words();
				if ( defined( 'WP_CLI' ) && WP_CLI ) {
					\ZeroLingua\Setup\Setup::refuseCli();
				}
				( new Upgrader() )->schema(); // an update while it waits: the tables; the sweeps wait for the card
				return;
			}
			$dormant = true;
		} elseif ( '' !== $setup ) { // answered: the bar's one welcome, for an administrator (Setup::welcome())
			add_action(
				'wp',
				function (): void {
					if ( current_user_can( 'manage_options' ) ) {
						\ZeroLingua\Setup\Setup::welcome(
							function (): ?Recollector {
								$this->wireNonFront();
								return self::$recollector;
							}
						);
					}
				},
				20
			);
			if ( ! $front ) {
				add_action( 'zero_lingua/languages_changed', array( \ZeroLingua\Setup\Setup::class, 'shown' ), 20, 0 );
				add_action( 'wp_ajax_' . \ZeroLingua\Setup\Setup::ACTION . '_seen', array( \ZeroLingua\Setup\Setup::class, 'seen' ) );
			}
		}
		if ( ! $front ) {
			add_action( Persisted::SETUP_PACKS, array( \ZeroLingua\Setup\Packs::class, 'run' ), 10, 0 );
			add_action( Persisted::EXTENSION_PACKS, array( \ZeroLingua\Lang\LanguagePacks::class, 'extensions' ), 10, 0 );
		}
		$this->dormant = $dormant;
		$this->card    = $card;

		if ( ! $dormant ) {
			require_once ZERO_LINGUA_DIR . 'src/api.php';
			$context->publish();
			$text_gate = new TextGate( $context, $tm, $hasher, $resolver, new TextPack( TextPack::siteDir() ) );
			$text_gate->register();
			$text_gate->publish();
			$code_strings = new CodeStrings( $extractor, $tm, $resolver, $context, $text_gate );
			$code_strings->register();
			$code_strings->publish();
			( new \ZeroLingua\Frontend\SiteFormats( $extractor, $context, $text_gate ) )->register();

			$router = new Router( $registry, $context, $routes, $term_routes, $url_bases );
			$router->register();
			$this->router = $router;
			( new \ZeroLingua\Routing\DefaultBases( $url_bases, $context ) )->register();
			if ( ! $front ) {
				( new \ZeroLingua\Routing\AliasRedirect( new \ZeroLingua\Store\IdAliases() ) )->register();
			} else {
				add_action(
					'template_redirect',
					static function (): void {
						if ( is_404() ) {
							( new \ZeroLingua\Routing\AliasRedirect( new \ZeroLingua\Store\IdAliases() ) )->redirect();
						}
					},
					1
				);
				if ( $woo ) {
					add_filter( 'woocommerce_add_to_cart_product_id', static fn( $id ) => ( new \ZeroLingua\Routing\AliasRedirect( new \ZeroLingua\Store\IdAliases() ) )->addToCart( $id ) );
				}
			}
			$render_adapter       = new RenderAdapter( $resolver, $context, fn(): Status => $this->status(), $tm, static fn(): PrimeList => new PrimeList( $tm ) );
			$render_adapter->register();
			$this->render_adapter = $render_adapter;
			$language_switch      = new LanguageSwitch( $registry, $context, $render_adapter );
			$language_switch->register();
			$language_switch->publish();
			$oembed_instance = null;
			$oembed          = static function () use ( &$oembed_instance, $registry, $context, $router, $avail, $language_switch, $routes, $url_bases ): \ZeroLingua\Routing\Oembed {
				return $oembed_instance ??= new \ZeroLingua\Routing\Oembed( $registry, $context, $router, $avail, $language_switch, new \ZeroLingua\Routing\PostBehindUrl( $registry, $routes, $url_bases ) );
			};
			add_filter( 'oembed_request_post_id', static fn( $post_id, $url ): int => $oembed()->postId( is_numeric( $post_id ) ? (int) $post_id : 0, is_string( $url ) ? $url : '' ), 10, 2 );
			add_filter( 'pre_oembed_result', static fn( $result, $url, $args ) => $oembed()->preResult( $result, is_string( $url ) ? $url : '', is_array( $args ) ? $args : array() ), 11, 3 );
			$non_page = is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI );
			if ( ! $non_page ) {
				( new Head( $registry, $context, $localized_urls, $avail ) )->register();
			}
			$seo       = SeoPlugin::active();
			$this->seo = $seo;
			( new MediaAlt( $extractor, $tm, $resolver, $context, $render_adapter ) )->register();
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only.
			if ( ! $front || isset( $_GET['zl_overlay'] ) ) {
				( new OverlayRequest() )->register();
			}
			if ( defined( 'SURECOOKIE_VERSION' ) ) {
				( new CookieBanner( $extractor, $tm, $resolver, $context ) )->register();
			}
			if ( class_exists( '\EventON', false ) ) {
				( new \ZeroLingua\Frontend\EventOn( $resolver, $context, $this->pieceSeam( ... ) ) )->register();
			}
			if ( SiteOptions::browserBar() || ( SiteOptions::returnBar() && $avail->restricts() ) ) {
				( new \ZeroLingua\BrowserBar\BrowserBar( $registry, $localized_urls, $avail ) )->register();
			}
			( new Sitemap( $registry, $routes, $localized_urls, $avail ) )->register( $front );
			if ( $post_absent->hasRows() ) {
				( new \ZeroLingua\Frontend\ContentPresence( $context, $post_absent, $this->contentLanguages() ) )->register( $woo );
			}
			\ZeroLingua\Search\ServedSearch::register( $context );
			if ( SiteOptions::foreignDefault() ) {
				( new \ZeroLingua\Frontend\ForeignDefault( $context, $tm, $extractor, $resolver ) )->register();
			}
			$register_graphql = static function () use ( $registry, $context, $router, $avail, $routes, $term_routes, $render_adapter ): void {
				static $wired = false;
				if ( ! $wired && \ZeroLingua\GraphQL\GraphqlLang::active() ) {
					$wired = true;
					( new \ZeroLingua\GraphQL\GraphqlLang(
						$registry,
						$context,
						$router,
						$avail,
						$routes,
						$term_routes,
						\Closure::fromCallable( array( $render_adapter, 'armPageCall' ) )
					) )->register();
				}
			};
			add_action( 'init_graphql_request', $register_graphql, 1 );
			add_action( 'graphql_register_types', $register_graphql, 1 );
			add_filter(
				'graphql_is_graphql_http_request',
				static function ( $is ) use ( $register_graphql ) {
					$register_graphql();
					return $is;
				},
				1
			);
			if ( null !== $woo_settings_text ) {
				$order_language = new \ZeroLingua\Woo\OrderLanguage( $registry, $context, $router );
				$order_language->register();
				$woo_settings_text->registerApplier();
				( new WooEmails( $context, $language_switch, $order_language, $woo_settings_text ) )->register();
				( new \ZeroLingua\Woo\OrderUrls( $registry, $context, $language_switch ) )->register();
				( new \ZeroLingua\Woo\Endpoints( $url_bases, $context ) )->register();
				( new \ZeroLingua\Woo\PermalinkDefaults( $context ) )->register();
				$cache_keys = new \ZeroLingua\Woo\CacheKeys( $context );
				$cache_keys->register();
				$wire_multi_currency = static function () use ( $registry, $context, $router, $cache_keys ): void {
					static $wired = false;
					if ( ! $wired && \ZeroLingua\Woo\MultiCurrency::active( true ) ) {
						$wired          = true;
						$multi_currency = new \ZeroLingua\Woo\MultiCurrency( $registry, $context, $router );
						$multi_currency->register();
						$cache_keys->useCurrency( $multi_currency );
					}
				};
				if ( \ZeroLingua\Woo\MultiCurrency::active( true ) ) {
					$wire_multi_currency();
				} else {
					add_action( 'after_setup_theme', $wire_multi_currency, PHP_INT_MAX, 0 );
					add_action( 'init', $wire_multi_currency, 1, 0 );
				}
				$woo_translate     = static fn( string $text, string $lang ): ?string => $resolver->translateText( $text, $lang );
				$woo_prime         = static function ( array $texts, string $lang ) use ( $resolver ): void {
					$resolver->primeTexts( $texts, $lang );
				};
				$order_item_text   = new \ZeroLingua\Woo\OrderItemText( $context, $woo_translate, null, null, $woo_prime );
				$order_item_text->register();
				$this->order_items = $order_item_text;
			}

			// RUNG 5, the HTML seam: buffered at 200; invalidation listeners only run outside front reads.
			if ( ! $front ) {
				\ZeroLingua\Seam\PassMemo::register();
				\ZeroLingua\Seam\Mode::register();
				\ZeroLingua\Store\ServingPack::register();
			}
			if ( ! $non_page ) {
				$link_scan       = new \ZeroLingua\Seam\LinkScan();
				$this->link_scan = $link_scan;
				if ( $front ) {
					if ( false !== \ZeroLingua\Seam\Mode::constant() ) {
						add_action(
							'template_redirect',
							function () use ( $extractor, $hasher, $resolver, $tm, $context, $link_scan ): void {
								if ( null !== \ZeroLingua\Seam\SweepRequest::current() || ! HtmlSeam::wanted() ) {
									return;
								}
								if ( ! $context->isDefault() && \ZeroLingua\Store\ServingPack::isEmptyForChain( $context->code() ) ) {
									return;
								}
								$mode = new \ZeroLingua\Seam\Mode();
								if ( \ZeroLingua\Seam\Mode::SKIP === $mode->plan( ! is_user_logged_in() ) ) {
									return;
								}
								$seam = new HtmlSeam(
									new SeamSegmenter(),
									new SeamIdentity( $extractor, $hasher ),
									$resolver,
									$tm,
									$context,
									new SeamObserved( $tm, $this->membership() ),
									$link_scan,
									new \ZeroLingua\Seam\PassMemo(),
									$mode
								);
								ob_start( array( $seam, 'filter' ) );
								add_action( 'shutdown', array( $seam, 'settle' ), 1 );
							},
							200
						);
					}
				} else {
					( new HtmlSeam(
						new SeamSegmenter(),
						new SeamIdentity( $extractor, $hasher ),
						$resolver,
						$tm,
						$context,
						new SeamObserved( $tm, $this->membership() ),
						$link_scan,
						new \ZeroLingua\Seam\PassMemo(),
						new \ZeroLingua\Seam\Mode()
					) )->register();
				}
			}
			if ( isset( $_SERVER['HTTP_X_ZERO_LINGUA_SWEEP'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- presence check only.
				\ZeroLingua\Seam\SweepRequest::boot();
			}
			$switcher = new Switcher( $registry, $context, $localized_urls, $avail );
			$switcher->register();
			( new SwitcherBlock( $switcher ) )->register( $front );
			if ( $bricks_lane ) {
				( new BricksSwitcherElement( $switcher ) )->register();
				( new BricksLanguageCondition( $registry, $context ) )->register();
			}
			if ( get_option( Persisted::WPML_BRIDGE ) && \ZeroLingua\Compat\WpmlBridge::enabled() ) {
				( new \ZeroLingua\Compat\WpmlBridge( $registry, $context, $language_switch, new \ZeroLingua\Store\IdAliases(), null, null, static fn( array $opts ): string => $switcher->render( $opts ), $avail ) )->register();
			}
			if ( $bricks_lane ) {
				$bricks?->registerApplier();
				( new BricksRestUrl( $context ) )->register();
				( new BricksTemplates() )->register();
			}
			if ( $elementor_lane ) {
				$elementor?->registerApplier();
				( new ElementorSwitcherWidget( $switcher ) )->register();
			}
			$dynamic_fields->register();
			$field_values?->registerApplier();
			$binding_values->registerApplier();
			( new HomeUrl( $context ) )->register();
			$avail->register();
			if ( ! $front ) {
				$this->wireTargetFront();
			} else {
				if ( ! $context->isUnprefixedDefault() ) {
					$this->wireUrlFront();
				}
				$context->whenTranslating( $this->wireTargetFront( ... ) );
			}
			// Without an SEO plugin, MetaApplier also emits own tags on source (priority 11 on document_title_parts, after TitleTranslator).
			if ( null === $seo ) {
				( new MetaApplier( $resolver, $context ) )->register();
			}
		}

		if ( ! $front ) {
			$this->wireNonFront();
		} else {
			// WS Form reads its `wsf_config_meta_keys` / `wsf_translate_plugins` filters on front-end renders too.
			$ws_forms?->registerCollector();
			if ( ! $dormant ) {
				if ( SiteOptions::mcpRemote() && str_starts_with( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/.well-known/oauth-' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- prefix check only.
					\ZeroLingua\McpRemote\OAuth::registerWellKnown();
				}
				// Schedule visitor-content detection without loading VisitorContent/AI on front reads.
				add_action(
					'zero_lingua/visitor_content_collected',
					static function (): void {
						if ( false === wp_next_scheduled( Persisted::VISITOR_RUN ) ) {
							wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Persisted::VISITOR_RUN );
						}
					},
					10,
					0
				);
				// Logged-in front-end chrome (panel, admin-bar chip, printed-page counter) and PrintedSweep measure.
				add_action(
					'init',
					function (): void {
						// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only; gated by manage_options.
						if ( isset( $_GET['zl_sw_preview'] ) && current_user_can( 'manage_options' ) ) {
							( new \ZeroLingua\Frontend\SwitcherPreview( $this->registry, $this->context ) )->register();
							return;
						}
						if ( is_user_logged_in() ) {
							$this->wireChrome( false );
						} elseif ( isset( $_SERVER['HTTP_X_ZERO_LINGUA_SWEEP'] ) && \ZeroLingua\Seam\SweepRequest::measuring() ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- presence check only.
							$this->wireChrome( true );
						}
					},
					1,
					0
				);
			}
			$dynamic_fields->whenPostStamped(
				function ( int $post_id ): void {
					( new \ZeroLingua\Translate\MembershipCollector( $this->membership(), $this->status(), $this->tm ) )->onStamped( $post_id );
				}
			);
			// Fallback for sites whose theme overrides `rest_url_prefix` after `plugins_loaded`.
			add_action( 'rest_api_init', array( $this, 'wireNonFront' ), 0, 0 );
		}

		self::words();

		if ( ! $dormant ) {
			Hooks::action( 'zero_lingua/loaded', ZERO_LINGUA_VERSION );
		}
	}

	/** URL-layer appliers skipped on unprefixed default-language front reads until Context leaves default. */
	private function wireUrlFront(): void {
		if ( $this->url_front_wired ) {
			return;
		}
		$this->url_front_wired = true;
		if ( array() !== ( $this->seo?->canonicalFilters ?? array() ) ) {
			( new CanonicalLocalizer( $this->context, $this->registry ) )->register();
		}
		if ( array() !== SiteOptions::originalOnly() ) {
			( new \ZeroLingua\Seo\OriginalOnly( $this->context, $this->avail ) )->register( $this->seo );
		}
		( new LinkLocalizer( $this->context, $this->routes, $this->term_routes, $this->localized_urls, $this->avail ) )->register();
		// Only a vendor that stores its rows prints addresses no permalink filter reached.
		$links = null === $this->seo?->saveFilter ? null : fn( array $urls ): array => $this->internalLinks()->localizeAll( $urls, $this->context->current() );
		( new JsonLd( $this->resolver, $this->context, $links ) )->register();
		if ( null !== $this->router ) {
			( new ServedLinks( $this->context, $this->internalLinks(), $this->resolver, $this->router, $this->link_scan ) )->register();
		}
	}

	/** The seam for a piece of HTML that is not a page (HtmlSeam::fragment()). */
	private function pieceSeam(): HtmlSeam {
		return new HtmlSeam( new SeamSegmenter(), new SeamIdentity( $this->extractor, $this->hasher ), $this->resolver, $this->tm, $this->context, new SeamObserved( $this->tm, $this->membership() ) );
	}

	/** Target-language-only translation appliers, deferred on default-language front reads. */
	private function wireTargetFront(): void {
		if ( $this->target_front_wired ) {
			return;
		}
		$this->target_front_wired = true;
		$this->wireUrlFront();
		$registry = $this->registry;
		$context  = $this->context;
		$resolver = $this->resolver;
		$seo      = $this->seo;
		$woo      = $this->woo;

		( new TitleTranslator( $resolver, $context ) )->register();
		if ( null !== $seo ) {
			( new MetaApplier( $resolver, $context ) )->register();
			if ( null !== $seo->variablesFilter ) {
				( new TitleVariables( $resolver, $context ) )->register( $seo->variablesFilter );
			}
		}
		if ( null !== $seo?->saveFilter ) {
			( new SourceOnlyStore( $context ) )->register();
		}
		if ( null !== $seo?->cacheReadFilter && null !== $seo->cacheKeyPrefix ) {
			( new SourceOnlyCache( $context ) )->register();
		}
		if ( array() !== ( $seo?->sharedMemo ?? array() ) ) {
			( new SourceOnlyMemo( $context ) )->register();
		}
		if ( array() !== ( $seo?->templateMetaKeys ?? array() ) ) {
			( new MetaTemplateTranslator( $resolver, $context ) )->register();
		}
		$this->bricksSettings()?->registerApplier();
		( new \ZeroLingua\Frontend\PerLanguageMeta( $context ) )->register();
		// Etch 1.9.2 SEO RenderCache keys transients by post ID only (no language); skip it while translating.
		if ( \ZeroLingua\Blocks\BlockFormats::etchActive() ) {
			add_filter( 'etch/seo/render_cache_ttl', static fn( $ttl ) => $context->translating() ? 0 : $ttl );
		}
		if ( null !== $this->order_items && \ZeroLingua\Blocks\BlockFormats::etchActive() ) {
			$woo_translate = static fn( string $text, string $lang ): ?string => $resolver->translateText( $text, $lang );
			$woo_prime     = static function ( array $texts, string $lang ) use ( $resolver ): void {
				$resolver->primeTexts( $texts, $lang );
			};
			( new \ZeroLingua\Woo\EtchWooData( $context, $this->order_items, $woo_translate, $woo_prime ) )->register();
		}
		$this->menus()->registerApplier();
		( new \ZeroLingua\Frontend\BlockStylesByLocale( $context ) )->register();
		$this->taxonomies()->registerApplier();
		$this->wooAttributes()?->registerApplier();
		$this->siteStrings()->registerApplier();
		if ( array() !== SiteOptions::optionTexts() ) {
			$internal_links = $this->internalLinks();
			( new \ZeroLingua\Frontend\OptionTexts(
				static function ( array $texts, string $lang ) use ( $resolver ): void {
					$resolver->primeTexts( $texts, $lang );
				},
				static fn( string $text, string $lang ): ?string => $resolver->translateText( $text, $lang ),
				static fn( array $urls, string $lang ): array => $internal_links->localizeAll( $urls, $registry->get( $lang ) ?? array() )
			) )->register( $context );
		}
		$seo_templates = $this->seoTemplates();
		if ( null !== $seo_templates ) {
			$seo_templates->registerApplier();
			if ( did_action( 'template_redirect' ) ) {
				$seo_templates->arm();
			}
		}
		$this->loops()->registerApplier();
		$this->ws_forms?->registerApplier();
		if ( $this->bricks_lane ) {
			( new BricksFilterLabels( $this->extractor, $this->tm, $resolver, $context ) )->register();
		}
		if ( $woo ) {
			( new PriceFormat( $registry, $context ) )->register();
		}
		( new ClassicContentFilters( $resolver, $context ) )->register( $this->bricks_lane );
		( new TemplateNumbers( $context, $this->numbers ) )->register();
		if ( \ZeroLingua\Live\LiveTexts::active() ) {
			( new \ZeroLingua\Live\PageTexts( $context, $this->tm ) )->register();
		}
	}

	/** Logged-in front-end chrome (panel, admin-bar chip, printed-page counter) or PrintedSweep measure only. */
	private function wireChrome( bool $sweep_only ): void {
		if ( $this->chrome_wired ) {
			return;
		}
		$this->chrome_wired = true;
		$ws_forms           = $this->ws_forms;
		if ( ! $sweep_only ) {
			PanelLocale::register();
			( new BuilderPanel( $this->hub(), $this->aiSettings(), $this->license(), $this->authz(), $this->context, $this->tm, $ws_forms ) )->register();
			add_action( 'wp_head', fn() => \ZeroLingua\Live\PageTexts::hear( $this->context, $this->authz() ), 0 );
		}
		$printed_page = new \ZeroLingua\Frontend\PrintedPage( $this->tm, $this->extractor, $this->resolver );
		$printed_page->register();
		( new AdminBarChip( $this->registry, $this->context, $this->status(), $this->hub(), $ws_forms, $printed_page ) )->register();
	}

	/** Non-front wiring: writers, collectors, AI, REST, admin, CLI, cron, Upgrader, Recollector, Detect. */
	public function wireNonFront(): void {
		if ( $this->non_front_wired ) {
			return;
		}
		$this->non_front_wired = true;
		if ( ! $this->dormant ) {
			\ZeroLingua\Seam\PassMemo::register();
			\ZeroLingua\Seam\Mode::register();
			\ZeroLingua\Store\ServingPack::register();
			$this->wireTargetFront();
			( new \ZeroLingua\Live\Answers( $this->context, $this->pieceSeam( ... ) ) )->register();
		}
		$handles               = NonFrontWiring::wire(
			$this->registry,
			$this->context,
			$this->tm,
			$this->hasher,
			$this->extractor,
			$this->resolver,
			$this->routes,
			$this->term_routes,
			$this->url_bases,
			$this->localized_urls,
			$this->avail,
			$this->menus(),
			$this->taxonomies(),
			$this->loops(),
			$this->ws_forms,
			$this->bricks_lane,
			$this->bricks,
			$this->bricksSettings(),
			$this->elementor,
			$this->dynamic_fields,
			$this->wooAttributes(),
			$this->woo_settings,
			$this->siteStrings(),
			$this->seoTemplates(),
			$this->router,
			$this->render_adapter,
			$this->dormant,
			$this->card,
			fn(): Authz => $this->authz(),
			fn(): StringMembership => $this->membership(),
			fn(): MetaCollector => $this->metaCollector(),
			fn(): \ZeroLingua\Lang\ContentLanguages => $this->contentLanguages(),
			fn(): Status => $this->status(),
			fn(): AiSettings => $this->aiSettings(),
			fn(): License => $this->license(),
			fn(): TermRoutesCollector => $this->termRoutesCollector(),
			fn(): Hub => $this->hub(),
			fn( bool $sweep_only ) => $this->wireChrome( $sweep_only )
		);
		self::$ai_queue        = $handles['ai_queue'];
		self::$recollector     = $handles['recollector'];
		self::$detect          = $handles['detect'];
	}
}
