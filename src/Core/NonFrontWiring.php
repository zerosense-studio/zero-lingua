<?php
/**
 * Non-front wiring for Core\Plugin: writers, collectors, AI, REST, admin, CLI, cron, Upgrader, Recollector, Detect.
 * Autoloaded only on non-front requests (never on anonymous frontend page views).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

use ZeroLingua\Admin\Hub;
use ZeroLingua\Admin\LoopShown;
use ZeroLingua\Admin\PluginRowNote;
use ZeroLingua\Admin\PostListColumn;
use ZeroLingua\Admin\PostMetabox;
use ZeroLingua\Admin\Settings;
use ZeroLingua\Admin\SettingsPage;
use ZeroLingua\AI\AiClient;
use ZeroLingua\AI\AiSettings;
use ZeroLingua\AI\AiTranslator;
use ZeroLingua\AI\Glossary;
use ZeroLingua\Blocks\EtchParagraph;
use ZeroLingua\Bricks\BricksTranslator;
use ZeroLingua\Bricks\Components as BricksComponents;
use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Bricks\GlobalElements as BricksGlobalElements;
use ZeroLingua\Bricks\ParagraphSplit as BricksParagraphSplit;
use ZeroLingua\Builders\Probe as BuilderProbe;
use ZeroLingua\Elementor\ElementorTranslator;
use ZeroLingua\Frontend\CachePurge;
use ZeroLingua\Frontend\DynamicFields;
use ZeroLingua\Frontend\LoopTranslator;
use ZeroLingua\Frontend\MenuTranslator;
use ZeroLingua\Frontend\SiteStrings;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Frontend\WooAttributes;
use ZeroLingua\Frontend\WsFormRedirect;
use ZeroLingua\Frontend\WsFormTranslator;
use ZeroLingua\IO\TranslationIo;
use ZeroLingua\Lang\Availability;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\License\License;
use ZeroLingua\License\LicenseRoutes;
use ZeroLingua\License\UpdateChecker;
use ZeroLingua\Render\RenderAdapter;
use ZeroLingua\RestApi\McpRoutes;
use ZeroLingua\RestApi\PanelRoutes;
use ZeroLingua\RestApi\SettingsRoutes;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Routing\PostBehindUrl;
use ZeroLingua\Routing\Router;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Security\Authz;
use ZeroLingua\Seo\BricksPageSettings;
use ZeroLingua\Seo\FlatTemplates;
use ZeroLingua\Seo\MetaCollector;
use ZeroLingua\Seo\SiteTemplates;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Store\TermClaims;
use ZeroLingua\Store\TermRoutes;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Collector;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\HomeRekey;
use ZeroLingua\Translate\IdentityRekey;
use ZeroLingua\Translate\MembershipCollector;
use ZeroLingua\Translate\ParagraphCarry;
use ZeroLingua\Translate\ParagraphPieces;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Translate\SeamCarry;
use ZeroLingua\Translate\Status;
use ZeroLingua\Translate\TranslationWrite;

final class NonFrontWiring {

	/**
	 * Wire all non-front subsystems and return the three runtime handles Plugin exposes statically.
	 *
	 * @param \Closure():Authz                      $authz_fn
	 * @param \Closure():StringMembership           $membership_fn
	 * @param \Closure():MetaCollector              $meta_collector_fn
	 * @param \Closure():ContentLanguages           $content_languages_fn
	 * @param \Closure():Status                     $status_fn
	 * @param \Closure():AiSettings                 $ai_settings_fn
	 * @param \Closure():License                    $license_fn
	 * @param \Closure():TermRoutesCollector        $term_routes_collector_fn
	 * @param \Closure():Hub                        $hub_fn
	 * @param \Closure(bool):void                   $wire_chrome_fn
	 * @return array{ai_queue:?AiQueue,recollector:Recollector,detect:\Closure():\ZeroLingua\Detect\Boot}
	 */
	public static function wire(
		Registry $registry,
		Context $context,
		TranslationMemory $tm,
		Hasher $hasher,
		Extractor $extractor,
		Resolver $resolver,
		Routes $routes,
		TermRoutes $term_routes,
		UrlBases $url_bases,
		LocalizedUrl $localized_urls,
		Availability $avail,
		MenuTranslator $menus,
		TaxonomyTranslator $taxonomies,
		LoopTranslator $loops,
		?WsFormTranslator $ws_forms,
		bool $bricks_lane,
		?BricksTranslator $bricks,
		?BricksPageSettings $bricks_settings,
		?ElementorTranslator $elementor,
		DynamicFields $dynamic_fields,
		?WooAttributes $woo_attributes,
		?\ZeroLingua\Woo\SettingsText $woo_settings,
		SiteStrings $site_strings,
		SiteTemplates|FlatTemplates|null $seo_templates,
		?Router $router,
		?RenderAdapter $render_adapter,
		bool $dormant,
		bool $card,
		\Closure $authz_fn,
		\Closure $membership_fn,
		\Closure $meta_collector_fn,
		\Closure $content_languages_fn,
		\Closure $status_fn,
		\Closure $ai_settings_fn,
		\Closure $license_fn,
		\Closure $term_routes_collector_fn,
		\Closure $hub_fn,
		\Closure $wire_chrome_fn
	): array {
		$ajax = wp_doing_ajax();
		TranslationWrite::shortcodesRun( 'shortcode_exists' );
		if ( ! $ajax ) {
			add_action( 'init', array( BuilderProbe::class, 'probeIfChanged' ), 11 );
		}
		( new WpmlCompat() )->register();
		$authz                 = $authz_fn();
		$membership            = $membership_fn();
		$meta_collector        = $meta_collector_fn();
		$content_languages     = $content_languages_fn();
		$verdicts              = new \ZeroLingua\Store\Verdicts();
		$status                = $status_fn();
		$collector             = new Collector( $extractor, $tm );
		$routes_collector      = new RoutesCollector( $registry, $routes, $extractor, $tm, $hasher, $url_bases, $term_routes );
		$term_routes_collector = $term_routes_collector_fn();
		$bricks_split          = $bricks_lane ? new BricksParagraphSplit( $tm, $extractor ) : null;
		$ai_settings           = $ai_settings_fn();
		$glossary              = new Glossary();
		$license               = $license_fn();
		$ai_client             = new AiClient( $ai_settings );
		$ai_translator         = new AiTranslator( $tm, $ai_client, $ai_settings, $glossary, $registry, $extractor, $license );
		$io                    = new TranslationIo( $tm, $registry, $glossary );
		( new UpdateChecker() )->register();
		if ( ! $ajax ) {
			( new PluginRowNote() )->register();
			( new LicenseRoutes( $license ) )->register();
		}
		$license->register();

		$hub             = null;
		$language_notice = null;
		$settings        = null;
		$ai_queue        = null;
		if ( ! $dormant ) {
			\ZeroLingua\Search\SearchSize::register();
			if ( null !== $router && null !== $render_adapter ) {
				$rest_lang = static function ( string $code ) use ( $registry, $avail, $routes, $term_routes ): void {
					$def    = $registry->default()['code'] ?? '';
					$target = $code !== ( is_scalar( $def ) ? (string) $def : '' );
					( new \ZeroLingua\RestLang\RestLanguage( $code, $target, $avail, $routes, $term_routes ) )->register();
				};
				( new \ZeroLingua\Routing\PageCallLanguage( $registry, $context, $router, $render_adapter->armPageCall( ... ), null, $rest_lang ) )->register();
				( new \ZeroLingua\Frontend\CommentRedirect( $registry, $router ) )->register();
				if ( null !== $ws_forms ) {
					( new WsFormRedirect( $context, $router, new PostBehindUrl( $registry, $routes, $url_bases ) ) )->register();
				}
			}
			( new CachePurge( $registry, $tm ) )->register();
			( new \ZeroLingua\Seam\StaleSweep( $tm, $extractor, $hasher ) )->register();
			$hub = $ajax ? null : $hub_fn();
			( new HistoryPrune( $tm, static function () use ( $hub_fn, $taxonomies, $loops ): array {
				$filters = $GLOBALS['wp_filter']['wp_get_nav_menu_items'] ?? null;
				unset( $GLOBALS['wp_filter']['wp_get_nav_menu_items'] );
				try {
					return array_merge( $hub_fn()->claimedElsewhere(), $taxonomies->allStrings(), array_keys( $loops->units() ) );
				} finally {
					if ( null !== $filters ) {
						$GLOBALS['wp_filter']['wp_get_nav_menu_items'] = $filters;
					}
				}
			} ) )->register();
			if ( ! $ajax ) {
				$language_notice = new \ZeroLingua\Admin\LanguageNotice( $registry, $verdicts, $content_languages );
				$language_notice->register();
				$settings = new Settings( $registry, $routes_collector, $ai_settings, $glossary, $tm, $url_bases );
			}
			$ai_queue = new AiQueue(
				$ai_translator,
				$ai_settings,
				$registry,
				$tm,
				$routes_collector,
				static fn( int $post_id ): array => $status->postHashes( $post_id ),
				static fn( int $post_id, string $lang ): bool => $content_languages->owes( \ZeroLingua\Store\PostAbsent::POST, $post_id, $lang )
			);
			$ai_queue->register();
			( new \ZeroLingua\Seam\VisitorContent(
				$tm,
				$registry,
				static fn(): bool => '' === $ai_translator->refusal() && 0 < (int) \ZeroLingua\AI\Usage::headroom( $ai_settings ),
				static fn( array $hashes, string $lang ): string => $ai_queue->enqueue( $hashes, $lang, 'approved', null, 0, true ),
				static fn( array $texts, string $from, string $to, bool $unattended = false ): array => $ai_translator->draftTexts( $texts, $from, $to, null, false, $unattended )['texts'],
				static fn(): bool => $ai_settings->autoApprove()
			) )->register();
			if ( ! $ajax && null !== $settings ) {
				$text_corrections = new \ZeroLingua\Translate\TextCorrections( $registry, $tm, $extractor, $hasher, new CachePurge( $registry, $tm ) );
				$text_catalog     = new \ZeroLingua\Translate\TextCatalog( $registry, $tm, $hasher );
				$ai_queue->useTexts( new \ZeroLingua\Translate\TextsAi( $text_corrections, $ai_settings, static fn( array $texts, string $from, string $to ): array => $ai_translator->draftTexts( $texts, $from, $to, null, true ) ) );
				$panel_surface = new \ZeroLingua\RestApi\PanelSurface(
					static function () use ( $hub_fn, $collector, $extractor, $routes_collector, $status, $registry, $ai_translator, $loops, $tm, $hasher, $resolver, $term_routes_collector, $authz, $taxonomies, $menus, $ws_forms, $settings, $membership, $content_languages, $ai_settings, $avail, $ai_queue ): array {
						$hub          = $hub_fn();
						$review_queue = new \ZeroLingua\RestApi\ReviewQueueRoutes( $authz, $tm, $extractor, $registry, new \ZeroLingua\RestApi\PanelRows( $tm, $registry, $avail ), $hub );
						$tombstones   = new \ZeroLingua\RestApi\TombstoneRoutes( $tm, $extractor, $authz, $registry );
						$panel_routes = new PanelRoutes( $hub, $collector, $extractor, $routes_collector, $status, $registry, $ai_translator, $loops, $tm, $hasher, $resolver, $term_routes_collector, $authz, $taxonomies, $menus, $ws_forms, $ai_queue, $settings, $avail, $review_queue, $tombstones );
						$set_routes   = new \ZeroLingua\Selector\SetRoutes(
							new \ZeroLingua\Selector\Units( $hub, $panel_routes->repaint, $status, $tm, $membership, $loops, $ws_forms, $extractor, $registry, $content_languages ),
							$panel_routes->repaint,
							$panel_routes->items,
							$hub,
							$status,
							$tm,
							$authz,
							$ai_translator,
							$ai_settings,
							$ai_queue,
							$extractor,
							$routes_collector,
							$term_routes_collector
						);
						return array( $panel_routes, $set_routes );
					},
					static fn( PanelRoutes $panel_routes, \ZeroLingua\Selector\SetRoutes $set_routes ): array => array(
						new McpRoutes( $panel_routes, $panel_routes->items, $panel_routes->save, $panel_routes->approval, $license, $hub_fn(), $status, $loops, $membership, $tm, $set_routes, $settings, $registry ),
						new SettingsRoutes( $settings, $ai_settings, $glossary, $io, $authz ),
						new \ZeroLingua\RestApi\TextsRoutes( $text_catalog, $text_corrections, new \ZeroLingua\Translate\TextPo( $text_catalog, $text_corrections ), $registry, $ai_queue, $license ),
						$panel_routes->tombstones ?? new \ZeroLingua\RestApi\TombstoneRoutes( $tm, $extractor, $authz, $registry ),
						$panel_routes->review_queue ?? new \ZeroLingua\RestApi\ReviewQueueRoutes( $authz, $tm, $extractor, $registry, new \ZeroLingua\RestApi\PanelRows( $tm, $registry, $avail ), $hub_fn() ),
						new \ZeroLingua\RestApi\PanelMediaRoutes(),
						new \ZeroLingua\Live\LiveRoutes( $authz, $registry, $tm, $extractor, $hasher ),
						new \ZeroLingua\RestApi\QualityRoutes( $authz, $tm, $ai_client, $ai_settings, $license, $registry, $glossary ),
					)
				);
				$panel_surface->register();
				$ai_queue->selector()->useSelectorRefill( \Closure::fromCallable( array( $panel_surface, 'refill' ) ) );
			}
			if ( ! RequestKind::frontRead() ) {
				add_action(
					'rest_api_init',
					static function () use ( $ai_client, $ai_settings, $license, $authz, $registry, $tm, $extractor, $glossary ): void {
						if ( \ZeroLingua\ImageTranslate\ImageTranslator::active( $ai_settings ) ) {
							( new \ZeroLingua\ImageTranslate\ImageTranslator( $ai_client, $ai_settings, $license, $authz, $registry, $tm, $extractor, $glossary ) )->routes();
						}
					}
				);
			}
			if ( ! RequestKind::frontRead() && function_exists( 'wp_register_ability' ) && SiteOptions::abilitiesEnabled() ) {
				\ZeroLingua\Abilities\Abilities::register( $license );
			}
			Plugin::registerMcpRemote( $license );
			if ( ! $ajax ) {
				$wire_chrome_fn( false );
				add_action( 'admin_init', static function () use ( $registry ): void { if ( \ZeroLingua\PrintedSweep\PrintedSweep::active( $registry ) ) { \ZeroLingua\PrintedSweep\PrintedSweep::arm(); } } );
			}
			add_action( Persisted::PRINTED_SWEEP_RUN, static function () use ( $registry, $avail, $localized_urls ): void { ( new \ZeroLingua\PrintedSweep\PrintedSweep( $registry, $avail, $localized_urls ) )->onEvent(); }, 10, 0 );
			add_action( 'transition_post_status', static fn( string $to, string $was, $post ) => \ZeroLingua\PrintedSweep\PrintedSweep::onTransition( $to, $was, $post ), 10, 3 );
			add_action( 'zero_lingua/languages_changed', static function (): void { \ZeroLingua\PrintedSweep\PrintedSweep::arm( true ); }, 20, 0 );
		}

		// Collectors run even while dormant (write/save/admin/cron/CLI requests only).
		$collector->register();
		$content_languages->register();
		$meta_collector->register();
		self::watchShown();
		\ZeroLingua\Translate\PrintedSet::watch();
		$seam_carry = new SeamCarry( $tm, $extractor, $hasher );
		add_action( 'untrash_post', array( $seam_carry, 'onUntrashing' ) );
		add_action( 'untrashed_post', array( $seam_carry, 'onUntrash' ) );
		$paragraph_carry = new ParagraphCarry( $tm, $extractor, new EtchParagraph( $extractor ) );
		add_action(
			'untrashed_post',
			static function ( int $post_id ) use ( $paragraph_carry ): void {
				$post = get_post( $post_id );
				if ( $post instanceof \WP_Post ) {
					$paragraph_carry->carryPost( $post );
				}
			}
		);
		$membership_collector = new MembershipCollector( $membership, $status, $tm );
		$membership_collector->register();
		$meta_collector->whenWritten( static fn( int $post_id ) => $membership_collector->onStamped( $post_id ) );
		$dynamic_fields->whenPostStamped(
			static function ( int $post_id ) use ( $membership_collector, $ai_queue ): void {
				$membership_collector->onStamped( $post_id );
				$post = get_post( $post_id );
				if ( null !== $ai_queue && $post instanceof \WP_Post ) {
					$ai_queue->onTransition( $post->post_status, $post->post_status, $post );
				}
			}
		);
		add_action(
			'delete_expired_transients',
			static function (): void {
				\ZeroLingua\Selector\UndoLedger::sweep();
				\ZeroLingua\Security\RateLimit::sweep();
			},
			10,
			0
		);
		$paragraph_pieces = new ParagraphPieces( $extractor );
		add_action( 'before_delete_post', array( $paragraph_pieces, 'onDelete' ) );
		$post_saved = new PostSaved(
			array(
				'sources'         => static fn( \WP_Post $p ) => $collector->onSave( $p->ID, $p ),
				'seam_carry'      => static fn( \WP_Post $p, string $why ) => PostSaved::PASS === $why ? $seam_carry->onPass( $p ) : $seam_carry->onSave( $p->ID, $p ),
				'paragraph_carry' => static fn( \WP_Post $p ) => $paragraph_carry->onSave( $p->ID, $p ),
				'seo_meta'        => static fn( \WP_Post $p ) => $meta_collector->onSave( $p->ID, $p ),
				'bricks'          => static function ( \WP_Post $p, string $why ) use ( $bricks, $bricks_split ): void {
					$bricks?->onSave( $p->ID, $p );
					if ( PostSaved::PASS === $why ) {
						$bricks_split?->carry( BricksDocuments::nodes( $p->ID ) );
					}
				},
				'elementor'       => static fn( \WP_Post $p ) => $elementor?->onSave( $p->ID, $p ),
				'fields'          => static fn( \WP_Post $p ) => $dynamic_fields->onSavePost( $p->ID, $p ),
				'membership'      => static fn( \WP_Post $p ) => $membership_collector->onSave( $p->ID, $p ),
				'pieces'          => static fn( \WP_Post $p ) => $paragraph_pieces->onSave( $p->ID, $p ),
			)
		);
		$post_saved->register();
		$routes_collector->register();
		( new TermClaims() )->register();
		$term_routes_collector->register();
		$menus->registerCollector();
		$taxonomies->registerCollector();
		$woo_attributes?->registerCollector(
			static function ( int $post_id, \WP_Post $post ) use ( $post_saved ): void {
				$post_saved->run( $post, PostSaved::WOO, array( 'sources', 'paragraph_carry', 'membership', 'pieces' ) );
			}
		);
		$woo_settings?->registerCollector();
		$site_strings->registerCollector();
		$seo_templates?->registerCollector();
		$loops->registerCollector();
		$ws_forms?->registerCollector();
		$bricks?->registerCollector();
		$elementor?->registerCollector( static fn( \WP_Post $p ) => $post_saved->run( $p, PostSaved::SAVE ) );
		$recollector = new Recollector(
			static function ( \WP_Post $post ) use ( $post_saved ): void {
				$post_saved->run( $post, PostSaved::PASS );
			},
			static function ( float $deadline ) use ( $paragraph_carry, $seam_carry, $paragraph_pieces, $bricks_split, $tm, $membership, $hasher, $context ): bool {
				if ( ! $paragraph_pieces->fillTrash( $deadline ) ) {
					return false;
				}
				if ( ! (bool) $context->atSource( static fn(): bool => ( new HomeRekey( $tm, $membership, $hasher ) )->settle( $deadline ) ) ) {
					return false;
				}
				$paragraph_carry->settle();
				$seam_carry->settle();
				$bricks_split?->settle();
				\ZeroLingua\Store\ParagraphRuns::markFilled();
				\ZeroLingua\Translate\ParagraphPieces::forgetTrashFill();
				IdentityRekey::purgeIfOwed( $tm );
				return true;
			},
			array(
				IdentityRekey::STEP => static function ( float $deadline ) use ( $tm, $membership, $hasher, $context ): bool {
					return (bool) $context->atSource( static fn(): bool => ( new IdentityRekey( $tm, $membership, $hasher ) )->run( $deadline ) );
				},
				'markup' => static function ( float $deadline ) use ( $tm ): bool {
					return ( new \ZeroLingua\Translate\MarkupSetAside( $tm ) )->run( $deadline );
				},
				'components' => static function () use ( $bricks, $bricks_split, $context ): bool {
					$context->atSource(
						static function () use ( $bricks, $bricks_split ): void {
							$bricks?->onComponents();
							foreach ( null === $bricks_split ? array() : BricksComponents::all() as $component ) {
								$elements = is_array( $component['elements'] ?? null ) ? $component['elements'] : array();
								$bricks_split?->carry( $elements );
							}
						}
					);
					return true;
				},
				'global-elements' => static function () use ( $bricks, $bricks_split, $context ): bool {
					$context->atSource(
						static function () use ( $bricks, $bricks_split ): void {
							$bricks?->onGlobalElements();
							$bricks_split?->carry( BricksGlobalElements::all() );
						}
					);
					return true;
				},
				'forms' => static function () use ( $ws_forms, $registry ): bool {
					$ws_forms?->forgetForeignRows( array_values( array_filter( array_column( $registry->enabled(), 'locale' ), 'is_string' ) ) );
					return true;
				},
			),
			static function () use ( $tm, $membership, $hasher, $context ): int {
				return $context->atSource( static fn(): int => ( new IdentityRekey( $tm, $membership, $hasher ) )->probe() + ( new HomeRekey( $tm, $membership, $hasher ) )->stale() );
			}
		);
		$recollector->register();
		add_action( 'update_option_home', array( HomeRekey::class, 'onHomeChanged' ), 10, 0 );
		$bricks_settings?->registerCollector();

		$detect_boot = null;
		$detect      = static function () use ( &$detect_boot, $extractor, $hasher, $tm, $registry, $context, $status, $verdicts, $content_languages, $ai_translator, $ai_settings, $glossary, $license, $routes_collector, $taxonomies, $term_routes_collector, $recollector, $dormant ): \ZeroLingua\Detect\Boot {
			return $detect_boot ??= new \ZeroLingua\Detect\Boot( $extractor, $hasher, $tm, $registry, $context, $status, $verdicts, $content_languages, $ai_translator, $ai_settings, $glossary, $license, $routes_collector, $taxonomies, $term_routes_collector, $recollector, $dormant );
		};
		$ai_queue?->useOpinion( static fn(): \ZeroLingua\Detect\AiOpinion => $detect()->opinion() );
		self::wireDetect( $detect, $registry, $verdicts, $language_notice, $dormant );

		( new Upgrader() )->run( $membership_collector, $collector, $extractor, $tm, $registry, $ai_settings, $term_routes_collector, $menus, $taxonomies, $dynamic_fields );
		if ( ! $ajax ) {
			( new PostMetabox( $registry, $status, $authz, $hub, $content_languages, $language_notice ) )->register();
		}

		self::wireCli( $registry, $status, $tm, $io, $authz, $ai_queue, $recollector, $license, $extractor, $hasher, $ai_settings, $glossary, $membership, $context, $detect );

		if ( ! $dormant ) {
			$arm_lang_meta = static function () use ( $registry, $content_languages, $ajax ): void {
				if ( \ZeroLingua\LangMeta\LangMeta::active() ) {
					( new \ZeroLingua\LangMeta\LangMeta( $registry, $content_languages ) )->register();
				} elseif ( is_admin() && ! $ajax && false !== get_option( Persisted::LANG_META_GONE ) ) {
					( new \ZeroLingua\LangMeta\GoneNotice( $registry ) )->register();
				}
			};
			did_action( 'after_setup_theme' ) ? $arm_lang_meta() : add_action( 'after_setup_theme', $arm_lang_meta, PHP_INT_MAX, 0 );
		}

		if ( is_admin() && ! $ajax && function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches(
				array(
					Persisted::MIGRATION_PENDING, Persisted::AI_QUEUE, Persisted::AI, \ZeroLingua\AI\Usage::key(),
					Persisted::RECOLLECT_CURSOR, Persisted::RECOLLECT_STEP, Persisted::DETECT_SCAN, Persisted::DETECT_PENDING,
					Persisted::SHOWN_SWEEP, Persisted::SHOWN_PENDING, Persisted::PRINTED_SWEEP, Persisted::SITESTRINGS_STAMP,
					Persisted::LOOPS_STAMP, Persisted::WOO_ATTRIBUTE_LABELS, Persisted::WOO_SETTINGS_TEXTS, Persisted::WPML_LEFT,
					Persisted::WPML_IMPORT, Persisted::SOURCE_ASK, Persisted::SETUP_PACKS, Persisted::FRESH_VER, Persisted::LANG_META_GONE,
				)
			);
		}

		$wpml_cli   = defined( 'WP_CLI' ) && WP_CLI;
		$wpml_admin = is_admin() && ! $ajax;
		if ( WpmlCompat::importer() || $wpml_cli ) {
			\ZeroLingua\Wpml\Confirm::register();
			$wpml = $wpml_cli || $wpml_admin ? new \ZeroLingua\Wpml\Commands( $extractor, $tm, $registry, $routes_collector, $term_routes_collector, $membership_collector, $dynamic_fields ) : null;
			if ( null !== $wpml && $wpml_admin ) {
				( new \ZeroLingua\Wpml\Page( $wpml ) )->register();
			}
			if ( null !== $wpml && $wpml_cli ) {
				foreach ( array( 'plan', 'import', 'undo', 'status', 'unreviewed', 'identical', 'routes', 'confirm' ) as $verb ) {
					\WP_CLI::add_command( "zero-lingua wpml {$verb}", array( $wpml, $verb ) );
				}
			}
		}

		if ( is_admin() ) {
			self::wireAdmin( $io, $registry, $status, $taxonomies, $tm, $extractor, $term_routes, $content_languages, $language_notice, $ai_settings, $ai_queue, $settings, $license, $detect, $dormant, $card );
		}

		return array(
			'ai_queue'    => $ai_queue,
			'recollector' => $recollector,
			'detect'      => $detect,
		);
	}

	/** @param \Closure():\ZeroLingua\Detect\Boot $detect */
	private static function wireDetect( \Closure $detect, Registry $registry, \ZeroLingua\Store\Verdicts $verdicts, ?\ZeroLingua\Admin\LanguageNotice $language_notice, bool $dormant ): void {
		if ( ! $dormant ) {
			add_filter( 'zero_lingua/role_swap_available', static fn( mixed $v, mixed $kind = '', mixed $id = 0, mixed $lang = '' ): bool => (bool) $v || $detect()->swapPlans()->available( is_string( $kind ) ? $kind : '', is_numeric( $id ) ? (int) $id : 0, is_string( $lang ) ? $lang : '' ), 10, 4 );
			add_action( 'zero_lingua/role_swap_requested', static function ( mixed $kind, mixed $id = 0, mixed $lang = '' ) use ( $detect ): void { $detect()->roleSwap()->onRequested( $kind, $id, $lang ); }, 10, 3 );
			add_action( 'zero_lingua/language_auto_candidate', static function ( mixed $kind, mixed $id = 0, mixed $lang = '', mixed $verdict_row = null ) use ( $detect ): void { $detect()->roleSwap()->onAutoCandidate( $kind, $id, $lang, $verdict_row ); }, 10, 4 );
			add_action( Persisted::DETECT_AUTO_RUN, static function () use ( $detect ): void { $detect()->roleSwap()->runDeferred(); } );
		}
		add_action( 'zero_lingua/language_opinion', static function ( mixed $kind, mixed $id = 0, mixed $lang = '', mixed $conf = '', mixed $fp = '' ) use ( $detect ): void { $detect()->judge()->onOpinion( $kind, $id, $lang, $conf, $fp ); }, 10, 5 );
		add_action( 'zero_lingua/languages_changed', static function () use ( $detect ): void { $detect()->judge()->remap(); }, 20, 0 );
		if ( ! wp_doing_ajax() ) {
			add_action( 'admin_init', static function () use ( $detect ): void {
				if ( false !== get_option( Persisted::DETECT_SCAN ) || false !== get_option( Persisted::DETECT_PENDING ) ) {
					$detect()->scan()->runFromAdmin();
				}
			} );
		}
		add_action( Persisted::DETECT_SCAN_RUN, static function () use ( $detect ): void { $detect()->scan()->runFromCron(); } );
		add_action( 'save_post', static fn( mixed $id, mixed $post = null ) => $detect()->saveDetection()->onSavePost( $id, $post ), PHP_INT_MAX, 2 );
		foreach ( array( 'created_term', 'edited_term' ) as $term_hook ) {
			add_action( $term_hook, static function ( mixed $tid, mixed $tt = 0, mixed $tax = '' ) use ( $detect ): void { $detect()->saveDetection()->onTerm( $tid, $tt, $tax ); }, PHP_INT_MAX, 3 );
		}
		add_action( 'before_delete_post', static function ( mixed $id, mixed $post = null ) use ( $detect ): void { $detect()->saveDetection()->onDeletePost( $id, $post ); }, 10, 2 );
		add_action( 'delete_term', static function ( mixed $tid ) use ( $detect ): void { $detect()->saveDetection()->onDeleteTerm( $tid ); }, 10, 1 );
		if ( ! $dormant && null !== $language_notice ) {
			add_action( 'rest_api_init', static function () use ( $detect, $registry, $verdicts, $language_notice ): void {
				$log   = new \ZeroLingua\Store\WriteLog();
				$scan  = static fn(): \ZeroLingua\Detect\Scan => $detect()->scan();
				$swap  = static fn(): \ZeroLingua\Detect\RoleSwap => $detect()->roleSwap();
				$scope = new \ZeroLingua\Admin\WrittenScope( $registry, $verdicts, $language_notice, $scan, $log );
				( new \ZeroLingua\RestApi\WrittenRoutes( $scope, $language_notice, $verdicts, $scan, $log, $swap ) )->routes();
			} );
		}
	}

	/** @param \Closure():\ZeroLingua\Detect\Boot $detect */
	private static function wireCli( Registry $registry, Status $status, TranslationMemory $tm, TranslationIo $io, Authz $authz, ?AiQueue $ai_queue, Recollector $recollector, License $license, Extractor $extractor, Hasher $hasher, AiSettings $ai_settings, Glossary $glossary, StringMembership $membership, Context $context, \Closure $detect ): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		\ZeroLingua\Cli\Commands::register( $registry, $status, $tm, $io, $authz, $ai_queue, $recollector, $license );
		\ZeroLingua\Cli\WpmlCommands::register();
		$detect()->registerCli();
		\ZeroLingua\Cli\TextCommands::register( new \ZeroLingua\Translate\TextCorrections( $registry, $tm, $extractor, $hasher, new CachePurge( $registry, $tm ) ) );
		\ZeroLingua\LangMeta\Commands::register();
		\ZeroLingua\Cli\PackCommand::register( $ai_settings, $registry, $glossary, $tm, $hasher );
		\ZeroLingua\Cli\SearchReplaceCommand::register(
			$tm,
			$membership,
			$hasher,
			$context,
			static function ( int $post_id ) use ( $recollector ): void {
				$recollector->collectStored( $post_id );
			}
		);
	}

	/** @param \Closure():\ZeroLingua\Detect\Boot $detect */
	private static function wireAdmin( TranslationIo $io, Registry $registry, Status $status, TaxonomyTranslator $taxonomies, TranslationMemory $tm, Extractor $extractor, TermRoutes $term_routes, ContentLanguages $content_languages, ?\ZeroLingua\Admin\LanguageNotice $language_notice, AiSettings $ai_settings, ?AiQueue $ai_queue, ?Settings $settings, License $license, \Closure $detect, bool $dormant, bool $card ): void {
		if ( wp_doing_ajax() ) {
			// Core's list-table quick-edit / add-tag / add-menu-item AJAX actions render our columns/fields.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- compared against fixed core action names only.
			$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? $_REQUEST['action'] : '';
			if ( 'inline-save' === $action ) {
				( new PostListColumn( $registry, $status, $language_notice, $content_languages ) )->register();
			} elseif ( 'add-tag' === $action || 'inline-save-tax' === $action ) {
				( new \ZeroLingua\Admin\TermListColumn( $registry, $status, $taxonomies, $language_notice, $tm ) )->register();
			} elseif ( 'add-menu-item' === $action ) {
				( new \ZeroLingua\Admin\MenuItemLanguages( $registry, $content_languages ) )->register();
			}
			return;
		}
		if ( false !== get_option( Persisted::SETUP_PACKS ) ) {
			add_action( 'admin_init', array( \ZeroLingua\Setup\Packs::class, 'fallback' ) );
			add_action( 'admin_notices', array( \ZeroLingua\Setup\Packs::class, 'notice' ) );
		}
		if ( ! $card ) {
			( new SettingsPage( $io, $registry ) )->register();
			add_filter(
				'plugin_action_links_' . plugin_basename( ZERO_LINGUA_FILE ),
				static function ( $links ) use ( $dormant ): array {
					$ours = array_filter(
						array(
							$dormant ? '' : '<a href="' . esc_url( admin_url( 'admin.php?page=' . SettingsPage::CONSOLE_SLUG ) ) . '">' . esc_html__( 'Console', 'zero-lingua' ) . '</a>',
							'<a href="' . esc_url( admin_url( 'admin.php?page=zero-lingua' ) ) . '">' . esc_html__( 'Overview', 'zero-lingua' ) . '</a>',
						)
					);
					return array_merge( $ours, (array) $links );
				}
			);
		}
		if ( ! $dormant ) {
			( new \ZeroLingua\Admin\TextsPage() )->register();
		}
		( new PostListColumn( $registry, $status, $language_notice, $content_languages ) )->register();
		( new \ZeroLingua\Admin\TermListColumn( $registry, $status, $taxonomies, $language_notice, $tm ) )->register();
		( new \ZeroLingua\Admin\TermEditSection( $registry, $tm, $extractor, $term_routes, $content_languages, $language_notice ) )->register();
		( new \ZeroLingua\Admin\MenuSignpost( $registry ) )->register();
		( new \ZeroLingua\Admin\MenuItemLanguages( $registry, $content_languages ) )->register();
		( new \ZeroLingua\Admin\BudgetNotice( $ai_settings, $ai_queue ) )->register();
		( new \ZeroLingua\Admin\IdentityNotice() )->register();
		if ( null !== $settings && '' !== \ZeroLingua\Source\SourceAsk::pending() ) {
			( new \ZeroLingua\Source\SourceAsk( $settings ) )->register();
		}
		if ( null !== $settings && is_array( get_option( Persisted::WPML_IMPORT ) ) ) {
			\ZeroLingua\Wpml\HiddenNotice::register( $settings );
		}
		\ZeroLingua\Admin\Notice::register();
		( new \ZeroLingua\Admin\CronNotice() )->register();
		if ( null !== $language_notice && \ZeroLingua\SavedBack\SavedBackNotice::active() ) {
			( new \ZeroLingua\SavedBack\SavedBackNotice( $tm, \Closure::fromCallable( array( $language_notice, 'name' ) ) ) )->register();
		}
		if ( null !== $language_notice ) {
			( new \ZeroLingua\Admin\DetectAutoNotice( static fn(): \ZeroLingua\Detect\Scan => $detect()->scan(), $registry ) )->register();
		}
		$unlicensed = $license->isConfigured() && $license->hasKey() && 'active' !== $license->knownStatus();
		add_action(
			'admin_notices',
			static function () use ( $unlicensed ): void {
				if ( ! $unlicensed ) {
					\ZeroLingua\Admin\Notice::forget( 'license' );
					return;
				}
				$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
				if ( null !== $screen && str_ends_with( (string) $screen->id, '_page_' . SettingsPage::CONSOLE_SLUG ) ) {
					return;
				}
				if ( ! \ZeroLingua\Admin\Notice::dismissed( 'license', '1' ) ) {
					echo \ZeroLingua\Admin\Notice::html( 'notice-warning', esc_html__( 'AI translation needs a license on this site.', 'zero-lingua' ), \ZeroLingua\Admin\Notice::button( \ZeroLingua\Admin\SettingsTabs::url( 'license' ), __( 'Activate license', 'zero-lingua' ) ), \ZeroLingua\Admin\Notice::dismissUrl( 'license', '1' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html()
				}
			}
		);
	}

	/** The writes that change what some page's loops show, each noted for Admin\LoopShown. */
	public static function watchShown(): void {
		$note = static function ( string $token ): void {
			if ( '' !== $token ) {
				LoopShown::note( $token );
			}
		};
		$listed    = static fn( string $type ): bool => 'attachment' !== $type && (bool) get_post_type_object( $type )?->public;
		$published = static fn( int $id, string $what = '' ): string => 'publish' === get_post_status( $id ) && $listed( (string) get_post_type( $id ) ) ? 't:' . (string) get_post_type( $id ) . $what : '';
		add_action( 'save_post', static fn( int $id ) => $note( 'auto-draft' !== get_post_status( $id ) && $listed( (string) get_post_type( $id ) ) ? 'p:' . $id : '' ) );
		add_action( 'transition_post_status', static fn( string $to, string $from, mixed $post ) => $note( $post instanceof \WP_Post && in_array( 'publish', array( $to, $from ), true ) && $listed( $post->post_type ) ? 't:' . $post->post_type : '' ), 10, 3 );
		foreach ( array( 'set_object_terms', 'deleted_term_relationships' ) as $hook ) {
			add_action( $hook, static fn( int $id ) => $note( $published( $id ) ) );
		}
		add_action( 'deleted_post', static fn( int $id, mixed $post ) => $note( $post instanceof \WP_Post && 'publish' === $post->post_status && $listed( $post->post_type ) ? 't:' . $post->post_type : '' ), 10, 2 );
		add_action( 'wp_update_comment_count', static fn( int $id ) => $note( $published( $id, ':comments' ) ) );
		add_action( 'save_post_wp_block', static fn( int $id ) => $note( 'c:' . $id ) );
		$meta = static fn( mixed $mid, int $id, string $key ) => $note(
			match ( $key ) {
				'_bricks_page_content_2', '_bricks_page_header_2', '_bricks_page_footer_2', '_elementor_data' => 'p:' . $id,
				'_zl_langs'                 => $published( $id ),
				'etch_component_properties' => 'c:' . $id,
				default                     => '',
			}
		);
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, $meta, 10, 3 );
		}
		foreach ( array( 'etch_loops', 'bricks_global_queries', 'posts_per_page' ) as $option ) {
			add_action( 'update_option_' . $option, static fn() => LoopShown::restart(), 10, 0 );
		}
		add_action(
			'zero_lingua/languages_changed',
			static function (): void {
				if ( \ZeroLingua\Store\PostAbsent::has( \ZeroLingua\Store\PostAbsent::SETS | \ZeroLingua\Store\PostAbsent::ROWS ) ) {
					LoopShown::restart();
				}
			},
			20,
			0
		);
		add_action( Persisted::SHOWN_SWEEP_RUN, static fn() => LoopShown::onSweep(), 10, 0 );
		add_action(
			'admin_init',
			static function (): void {
				$do = CronFallback::admin( Persisted::SHOWN_SWEEP_RUN );
				if ( '' !== $do && ( false !== get_option( Persisted::SHOWN_SWEEP ) || false !== get_option( Persisted::SHOWN_PENDING ) ) ) {
					CronFallback::RUN === $do ? LoopShown::onSweep( CronFallback::BUDGET ) : LoopShown::arm();
				}
			}
		);
	}
}
