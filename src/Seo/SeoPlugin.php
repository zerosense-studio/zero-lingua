<?php
/**
 * One third-party SEO plugin as this engine knows it: a descriptor, not a service. Every consumer asks this
 * registry, so a new SEO plugin is one new descriptor, with any empty field's reason written beside it.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

final class SeoPlugin {

	/**
	 * The registry, memoized: descriptors are stateless and their fields are
	 * literals, so one set serves the whole process.
	 *
	 * @var self[]|null
	 */
	private static ?array $registry = null;

	/**
	 * Empty or null is a decision with its reason beside it, never a gap; a filter or key not read off an
	 * installed copy does not go in (an unverified literal is a silent no-op).
	 *
	 * @param string   $name             The one spelling: activeSeoPlugin()'s answer and MetaCollector's owner label.
	 * @param \Closure $detect           Is it present? Constants/classes, or options for a theme (it loads after us).
	 * @param string[] $outputFilters    Filters over its rendered title/description/social output (MetaApplier::t()).
	 * @param string[] $canonicalFilters The canonical filter, plus the social twin where emitted apart.
	 * @param string[] $jsonLdFilters    Filters over its finished JSON-LD graph (Seo\JsonLd).
	 * @param ?string  $jsonLdPrintAction The action while it prints the graph, where the filter also runs for a store.
	 * @param ?string  $saveFilter       Filter asked before it saves a row built during a request (Seo\SourceOnlyStore).
	 * @param ?\Closure $storeRepair     Its «rebuild every row» door, run once (Seo\StoreRepair); returns rows reset, 0 or null.
	 * @param ?string  $cacheReadFilter  Filter asked before reading a languageless output cache (Seo\SourceOnlyCache).
	 * @param ?string  $cacheKeyPrefix   The transient prefix of that cache, so an unasked write is dropped.
	 * @param array<string,string[]> $sharedMemo Fixed-key `wp_cache` entries by group holding a built object (Seo\SourceOnlyMemo).
	 * @param string[] $templateMetaKeys Post-meta keys holding the raw %%template%%: the two the reader stores.
	 * @param string[] $metaKeys         Top-level meta keys of its stored SEO, plus text keys it prints itself (PLAN-DEUDA D51, D33).
	 * @param \Closure $read             How its stored per-post meta is read, quirks included.
	 * @param \Closure $noindex          Whether it marks one post noindex (per post only).
	 * @param string   $noindexMetaKey   The meta key $noindex reads, for Seo\Sitemap's cache bust.
	 * @param ?\Closure $typeNoindex     Whether it noindexes a whole type; null where unread (`zero_lingua/sitemap_include`).
	 * @param ?string  $typeNoindexOption The option $typeNoindex reads, for the cache bust.
	 * @param ?\Closure $termNoindex     Whether it marks one term noindex, from term meta.
	 * @param ?\Closure $sitemapExcludes Whether its own sitemap leaves out a whole type or taxonomy.
	 * @param string[] $sitemapOptions   The site options it reads, for the cache bust.
	 * @param ?string  $variablesFilter  Filter over the values of its variables, before they go into a template (Seo\TitleVariables).
	 * @param array<string,string> $flatTemplates The options that hold its own templates and labels => which of their keys (Seo\FlatTemplates).
	 */
	private function __construct(
		public readonly string $name,
		private readonly \Closure $detect,
		public readonly array $outputFilters,
		public readonly array $canonicalFilters,
		public readonly array $jsonLdFilters,
		public readonly ?string $jsonLdPrintAction,
		public readonly ?string $saveFilter,
		public readonly ?\Closure $storeRepair,
		public readonly ?string $cacheReadFilter,
		public readonly ?string $cacheKeyPrefix,
		public readonly array $sharedMemo,
		public readonly array $templateMetaKeys,
		public readonly array $metaKeys,
		private readonly \Closure $read,
		private readonly \Closure $noindex,
		public readonly string $noindexMetaKey,
		private readonly ?\Closure $typeNoindex = null,
		public readonly ?string $typeNoindexOption = null,
		private readonly ?\Closure $termNoindex = null,
		private readonly ?\Closure $sitemapExcludes = null,
		public readonly array $sitemapOptions = array(),
		public readonly ?string $variablesFilter = null,
		public readonly array $flatTemplates = array(),
	) {}

	public function detect(): bool {
		return (bool) ( $this->detect )();
	}

	/**
	 * This plugin's stored SEO strings on a post, each carrying WHICH of the two SEO roles it fills. The owner is
	 * implicit — this descriptor.
	 *
	 * @return array<int,array{role:string,value:string}>
	 */
	public function ownedSources( int $post_id, bool $is_active ): array {
		return ( $this->read )( $post_id, $is_active );
	}

	/**
	 * Whether this plugin marks the post noindex — the per-post meta its own edit
	 * screen writes. (Yoast serves from its indexable table, which is off limits;
	 * the two only disagree after direct DB surgery.)
	 */
	public function isNoindex( int $post_id ): bool {
		return (bool) ( $this->noindex )( $post_id );
	}

	/**
	 * Whether this plugin marks every post of a TYPE noindex — the per-type switch the
	 * per-post read cannot see. False where unread (see $typeNoindex).
	 */
	public function isTypeNoindex( string $post_type ): bool {
		return null !== $this->typeNoindex && '' !== $post_type && (bool) ( $this->typeNoindex )( $post_type );
	}

	/** Whether this plugin marks one term noindex (see $termNoindex); false where unread. */
	public function isTermNoindex( int $term_id ): bool {
		return null !== $this->termNoindex && (bool) ( $this->termNoindex )( $term_id );
	}

	/** Whether this plugin's own sitemap leaves out a type or taxonomy (see $sitemapExcludes). */
	public function isSitemapExcluded( string $name ): bool {
		return null !== $this->sitemapExcludes && '' !== $name && (bool) ( $this->sitemapExcludes )( $name );
	}

	/**
	 * Every SEO plugin this engine knows, IN DETECTION PRECEDENCE ORDER — the order is load-bearing, because
	 * active() answers with the first hit and every serving surface branches on that single answer.
	 *
	 * @return self[]
	 */
	public static function all(): array {
		if ( null !== self::$registry ) {
			return self::$registry;
		}
		// Each plugin's stored keys, written ONCE and handed to both the `metaKeys`
		// field and the reader (and, where a plugin has them, to its template keys).
		$yoast_keys     = array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc' );
		$rank_math_keys = array( 'rank_math_title', 'rank_math_description' );
		// …and the text Rank Math prints ON ITS OWN (social and breadcrumb titles), which
		// only `metaKeys` gets (PLAN-DEUDA D51): not collected or templated — they inherit from the
		// pair when empty — but still SEO keys with no slot reader. Yoast's and SEOPress's
		// counterparts begin with `_` and are never walked; Slim SEO's live inside `slim_seo`.
		$rank_math_own = array( 'rank_math_facebook_title', 'rank_math_facebook_description', 'rank_math_twitter_title', 'rank_math_twitter_description', 'rank_math_breadcrumb_title' );
		$slim_key       = 'slim_seo';
		$seopress_keys  = array( '_seopress_titles_title', '_seopress_titles_desc' );
		self::$registry = array(
			new self(
				name: 'Yoast SEO',
				variablesFilter: 'wpseo_replacements',
				flatTemplates: array( 'wpseo_titles' => '/^(social-)?(title|metadesc|description)-|^open_graph_frontpage_(title|desc)$|^breadcrumbs-(home|prefix|archiveprefix|searchprefix|404crumb)$|^bctitle-ptarchive-|^rss(before|after)$/' ),
				detect: static fn(): bool => defined( 'WPSEO_VERSION' ),
				outputFilters: array( 'wpseo_title', 'wpseo_metadesc', 'wpseo_opengraph_title', 'wpseo_opengraph_desc', 'wpseo_twitter_title', 'wpseo_twitter_description' ),
				canonicalFilters: array( 'wpseo_canonical', 'wpseo_opengraph_url' ),
				// Applied once per build, also by the schema aggregator, which stores the graph
				// under a languageless key: so only while `wpseo_head` runs. Cost: the REST head
				// gets the source graph. tests/yoast-graph-check.php.
				jsonLdFilters: array( 'wpseo_schema_graph' ),
				jsonLdPrintAction: 'wpseo_head',
				// Yoast builds and saves a missing indexable during the view, from our localized
				// reads; refused while a translation is served, so a source view stores it.
				// Dynamic product permalinks reset rows with a bare UPDATE (nothing translated
				// stored). tests/yoast-canonical-check.php.
				saveFilter: 'wpseo_should_save_indexable',
				// Rows stored before the refusal stay contaminated, so reset the whole table with
				// Yoast's own reset_permalink_indexables() (a URL sweep would miss REST-built
				// rows). Counted first so an empty store never triggers «SEO data
				// optimization». One-time pass `zl_seo_store_repair_v1` in Core\Migration.
				storeRepair: static function (): ?int {
					global $wpdb;
					if ( ! function_exists( 'YoastSEO' ) ) {
						return null;
					}
					$table = $wpdb->prefix . 'yoast_indexable';
					$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
					if ( $table !== $found ) {
						return null; // Yoast is loaded but its store was never installed.
					}
					$rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
					if ( $rows < 1 ) {
						return 0;
					}
					// Defaults on purpose: no type, no subtype — every row — and the vendor's
					// own default reason, `permalink_settings_changed`, which is what this is:
					// the permalinks it stored were not the ones it should have stored.
					YoastSEO()->helpers->indexable->reset_permalink_indexables();
					return $rows;
				},
				// The aggregator caches a type's graph in a languageless transient; get() asks
				// this filter, set() does not, so Seo\SourceOnlyCache refuses the read and drops
				// what a translated request wrote.
				cacheReadFilter: 'wpseo_schema_aggregator_cache_enabled',
				cacheKeyPrefix: 'yoast_schema_aggregator',
				// The home indexable object sits in `wp_cache` with no language in the key;
				// Seo\SourceOnlyMemo evicts it and keeps the group off the shared store for the
				// translated request. Yoast's other `wp_cache` keys cannot carry a language.
				sharedMemo: array( 'yoast-seo-indexables' => array( 'home-page' ) ),
				// Empty: Yoast's front end reads its indexable table, built via get_post_custom()
				// (no key a filter matches), and the build saves. See MetaTemplateTranslator.
				templateMetaKeys: array(),
				metaKeys: $yoast_keys,
				read: static fn( int $post_id ): array => self::readKeys( $post_id, $yoast_keys ),
				// '1' is noindex, '2' is an explicit index, absent is "inherit" —
				// only the first may pull a page out of the sitemap.
				noindex: static fn( int $post_id ): bool => '1' === get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true ),
				noindexMetaKey: '_yoast_wpseo_meta-robots-noindex',
				// Its per-type and per-taxonomy switch, `wpseo_titles[ noindex-<type> ]` and
				// `[ noindex-tax-<taxonomy> ]` (Yoast 28.6, Post_Type_Helper::is_indexable()).
				typeNoindex: static function ( string $name ): bool {
					$option = get_option( 'wpseo_titles' );
					return is_array( $option ) && ! empty( $option[ ( taxonomy_exists( $name ) ? 'noindex-tax-' : 'noindex-' ) . $name ] );
				},
				typeNoindexOption: 'wpseo_titles',
				// Its sitemap keeps no list: it follows the noindex above, plus its two filters
				// (Yoast 28.8, WPSEO_*_Sitemap_Provider::is_valid_post_type()/is_valid_taxonomy()).
				sitemapExcludes: static function ( string $name ): bool {
					$option = get_option( 'wpseo' );
					return ! ( is_array( $option ) && isset( $option['enable_xml_sitemap'] ) && ! $option['enable_xml_sitemap'] )
						&& (bool) apply_filters( taxonomy_exists( $name ) ? 'wpseo_sitemap_exclude_taxonomy' : 'wpseo_sitemap_exclude_post_type', false, $name );
				},
				sitemapOptions: array( 'wpseo' ),
			),
			new self(
				name: 'Rank Math',
				variablesFilter: 'rank_math/replacements',
				flatTemplates: array(
					'rank-math-options-titles'  => '/_(title|description)$/',
					'rank-math-options-general' => '/^breadcrumbs_(home_label|prefix|archive_format|search_format|404_label)$|^rss_(before|after)_content$/',
				),
				detect: static fn(): bool => defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath\\Helper' ),
				outputFilters: array( 'rank_math/frontend/title', 'rank_math/frontend/description' ),
				// ONE filter, no social twin: Rank Math DERIVES `og:url` from the canonical
				// this filter already returned (`Facebook::url()` prints
				// `Paper::get()->get_canonical()`), so hooking `rank_math/opengraph/facebook/og_url`
				// or `rank_math/opengraph/url` as well would only be redundant.
				canonicalFilters: array( 'rank_math/frontend/canonical' ),
				// Read off an installed copy (`includes/modules/schema/class-frontend.php`).
				// tests/jsonld-check.php ZL-SKIPs wherever Rank Math is absent.
				jsonLdFilters: array( 'rank_math/json_ld' ),
				// Null: the graph filter runs only on the way to the page.
				jsonLdPrintAction: null,
				// Null: Rank Math has no indexable — its link tables are filled on `save_post`,
				// not by a view, and translated views and REST reads change no Rank Math row,
				// option or meta.
				saveFilter: null,
				// Null with the field above: no store of built rows, nothing to repair.
				storeRepair: null,
				// Null. Its sitemap FILE cache is keyed without language, but holds no
				// translated URL in either order and is not a transient this class could
				// recognise.
				cacheReadFilter: null,
				cacheKeyPrefix: null,
				// Empty: none of its `wp_cache` users (attachment URL→ID, link counter, analytics,
				// sitemap watcher) holds rendered text under a key with no language.
				sharedMemo: array(),
				templateMetaKeys: $rank_math_keys,
				metaKeys: array_merge( $rank_math_keys, $rank_math_own ),
				read: static fn( int $post_id ): array => self::readKeys( $post_id, $rank_math_keys ),
				// One meta row holding a list of robots words; noindex is one of them.
				noindex: static fn( int $post_id ): bool => in_array( 'noindex', (array) get_post_meta( $post_id, 'rank_math_robots', true ), true ),
				noindexMetaKey: 'rank_math_robots',
				// `rank-math-options-titles[ pt_<type>_robots ]` (`tax_` for a taxonomy), read only
				// with its `_custom_robots` on (Rank Math 1.0.280, Post_Type::is_post_type_indexable()).
				typeNoindex: static function ( string $name ): bool {
					$option = get_option( 'rank-math-options-titles' );
					$key    = ( taxonomy_exists( $name ) ? 'tax_' : 'pt_' ) . $name;
					return is_array( $option ) && ! empty( $option[ $key . '_custom_robots' ] ) && 'off' !== $option[ $key . '_custom_robots' ]
						&& in_array( 'noindex', (array) ( $option[ $key . '_robots' ] ?? array() ), true );
				},
				typeNoindexOption: 'rank-math-options-titles',
				// With its sitemap module on, `rank-math-options-sitemap[ pt_<type>_sitemap ]` (`tax_`)
				// 'off', or its exclude filter (1.0.280, sitemap/providers handles_type()). An absent key
				// reads as its screen's default: on, but a taxonomy other than category off.
				sitemapExcludes: static function ( string $name ): bool {
					$modules = get_option( 'rank_math_modules' );
					if ( ! is_array( $modules ) || ! in_array( 'sitemap', $modules, true ) ) {
						return false;
					}
					$option = get_option( 'rank-math-options-sitemap' );
					$tax    = taxonomy_exists( $name );
					return ( is_array( $option ) && 'off' === ( $option[ ( $tax ? 'tax_' : 'pt_' ) . $name . '_sitemap' ] ?? ( $tax && 'category' !== $name ? 'off' : 'on' ) ) )
						|| (bool) apply_filters( 'rank_math/sitemap/' . ( $tax ? 'exclude_taxonomy' : 'exclude_post_type' ), false, $name );
				},
				sitemapOptions: array( 'rank-math-options-sitemap', 'rank_math_modules' ),
			),
			new self(
				name: 'Slim SEO',
				detect: static fn(): bool => defined( 'SLIM_SEO_VER' ) || defined( 'SLIM_SEO_PRO_VER' ) || function_exists( 'slim_seo' ),
				outputFilters: array( 'slim_seo_meta_title', 'slim_seo_meta_description' ),
				canonicalFilters: array( 'slim_seo_canonical_url' ),
				// Output-only by construction (src/Schema/Manager.php): `output()` on
				// `wp_footer` builds the graph from live objects, applies the filter and echoes
				// it — nothing stored. Needed: `Types\Article` reads `$post->post_title` off the
				// object and never fires `the_title`. See `Seo\JsonLd`'s docblock.
				jsonLdFilters: array( 'slim_seo_schema_graph' ),
				// Null because the filter is applied inside `output()` and echoed there:
				// there is no second reader to tell apart from the page.
				jsonLdPrintAction: null,
				// Null: Slim SEO keeps no store of built rows. Its front-end writes are the
				// opt-in 404 log (the URL asked for, not rendered text); the rest are admin,
				// upgrade, upload or save paths.
				saveFilter: null,
				// Null with the field above: nothing stored, so nothing to repair.
				storeRepair: null,
				// Null: its graph is built from live objects and echoed in the same method,
				// so there is no cache of finished output to share.
				cacheReadFilter: null,
				cacheKeyPrefix: null,
				// Empty: its one `wp_cache` write primes core's `posts` group with raw rows
				// straight off `$wpdb` — source by construction.
				sharedMemo: array(),
				// Empty because Slim SEO is already correct at the template layer: it
				// filters the RAW template and renders afterwards
				// (MetaTags/Title.php::get_rendered_singular_value()). Intercepting its meta
				// as well would translate the template at the read and then the rendered
				// string again in MetaApplier::t().
				templateMetaKeys: array(),
				// The whole array row, every sub-key: title, description, noindex and the
				// social fields are all Slim SEO's, none of them a field with a slot.
				metaKeys: array( $slim_key ),
				// Slim SEO stores both halves inside ONE array-shaped meta row, so
				// its roles come from the sub-keys — the shape a flat key list
				// cannot express, and the reason this reader is a hook at all.
				read: static function ( int $post_id ) use ( $slim_key ): array {
					$out  = array();
					$slim = get_post_meta( $post_id, $slim_key, true );
					if ( is_array( $slim ) ) {
						foreach ( array( 'title', 'description' ) as $key ) {
							if ( ! empty( $slim[ $key ] ) && is_string( $slim[ $key ] ) ) {
								$out[] = array( 'role' => self::roleOf( $key ), 'value' => $slim[ $key ] );
							}
						}
					}
					return $out;
				},
				// The same array row, `noindex` sub-key (Robots::get_post_value() in
				// Slim SEO's MetaTags/Robots.php).
				noindex: static function ( int $post_id ) use ( $slim_key ): bool {
					$slim = get_post_meta( $post_id, $slim_key, true );
					return is_array( $slim ) && ! empty( $slim['noindex'] );
				},
				noindexMetaKey: $slim_key,
				// Its post TYPE switch: the `slim_seo` OPTION (not the meta of the same name),
				// `[ <type> ][ 'noindex' ]` — what MetaTags\Robots::get_singular_value() ORs
				// with the post's own, and what its own sitemap leaves out.
				typeNoindex: static function ( string $post_type ) use ( $slim_key ): bool {
					$option = get_option( $slim_key );
					return is_array( $option ) && is_array( $option[ $post_type ] ?? null ) && ! empty( $option[ $post_type ]['noindex'] );
				},
				typeNoindexOption: $slim_key,
				// A TAXONOMY's switch is the same option shape (`slim_seo[ <taxonomy> ][ noindex ]`),
				// so the one above answers it; a term's own is its `slim_seo` term meta, `noindex`
				// (MetaTags\Robots::get_term_value(), Sitemaps\Taxonomy::is_indexed()).
				termNoindex: static function ( int $term_id ) use ( $slim_key ): bool {
					$slim = get_term_meta( $term_id, $slim_key, true );
					return is_array( $slim ) && ! empty( $slim['noindex'] );
				},
			),
			new self(
				name: 'SEOPress',
				variablesFilter: 'seopress_titles_template_variables',
				detect: static fn(): bool => defined( 'SEOPRESS_VERSION' ),
				// SEOPress applies each of these AFTER expanding its %%variables%%, on
				// both its legacy wp_head path and its newer meta services, so one hook
				// covers a site either way. The two description tags are one filter on
				// its side: the Twitter card falls back to seopress_social_og_desc.
				outputFilters: array( 'seopress_titles_title', 'seopress_titles_desc', 'seopress_social_og_title', 'seopress_social_og_desc', 'seopress_social_twitter_card_title', 'seopress_social_twitter_card_desc' ),
				canonicalFilters: array( 'seopress_titles_canonical', 'seopress_social_og_url' ),
				// No single graph filter: the WebSite node and the knowledge-graph node(s) each
				// have one over the array. Not the template, per-schema or `_html` filters.
				// Guarded on `wp_head` (PRO unread). tests/seopress-graph-check.php.
				jsonLdFilters: array( 'seopress_schemas_website', 'seopress_json_schema_generator_get_jsons' ),
				jsonLdPrintAction: 'wp_head',
				// Null: translated views change no SEOPress row, option or meta. Its only
				// front-end transient caches sitemap lastmod dates, and its content-analysis
				// table is written from the editor. No store of built rows.
				saveFilter: null,
				storeRepair: null, // Null with it: no store, no repair.
				cacheReadFilter: null, // Null: the one cache found holds dates, not rendered text.
				cacheKeyPrefix: null,
				// Empty: its two `wp_cache` entries hold meta KEYS and wp-admin script
				// translations keyed by locale.
				sharedMemo: array(),

				templateMetaKeys: $seopress_keys,
				metaKeys: $seopress_keys,
				read: static function ( int $post_id, bool $is_active ) use ( $seopress_keys ): array {
					$out = array();
					foreach ( $seopress_keys as $key ) {
						$value = get_post_meta( $post_id, $key, true );
				// An empty key renders the type's site-wide template, so that is the string
				// this post owns (same substitution as MetaTemplateTranslator). Only while
				// SEOPress is live: a dead option would attach a dead string to every post.
						if ( ( ! is_string( $value ) || '' === $value ) && $is_active ) {
							$value = GlobalTemplates::forPost( $post_id, $key );
						}
						if ( is_string( $value ) && '' !== $value ) {
							$out[] = array( 'role' => self::roleOf( $key ), 'value' => $value );
						}
					}
					return $out;
				},
				// A literal 'yes' means noindex; '' / absent inherits the global setting,
				// which is not this post's answer. SEOPress's noindex output fires exactly
				// when this meta === 'yes' (options-titles-metas.php).
				noindex: static fn( int $post_id ): bool => 'yes' === get_post_meta( $post_id, '_seopress_robots_index', true ),
				noindexMetaKey: '_seopress_robots_index',
				// `seopress_titles_option_name[ seopress_titles_single_titles ][ <type> ][ noindex ]`
				// (`_tax_titles` for a taxonomy; SEOPress 10.3, TitleOption::getSingleCptNoIndex()).
				typeNoindex: static function ( string $name ): bool {
					$option = get_option( 'seopress_titles_option_name' );
					$group  = taxonomy_exists( $name ) ? 'seopress_titles_tax_titles' : 'seopress_titles_single_titles';
					return is_array( $option ) && ! empty( $option[ $group ][ $name ]['noindex'] );
				},
				typeNoindexOption: 'seopress_titles_option_name',
				// With its sitemap on (`seopress_xml_sitemap_general_enable` and the `xml-sitemap`
				// toggle), the lists `seopress_xml_sitemap_post_types_list` / `_taxonomies_list`:
				// in only with `[ <name> ][ include ]` '1', as its screen shows (10.3, SitemapOption).
				sitemapExcludes: static function ( string $name ): bool {
					$option = get_option( 'seopress_xml_sitemap_option_name' );
					$toggle = get_option( 'seopress_toggle' );
					if ( ! is_array( $option ) || '1' !== ( $option['seopress_xml_sitemap_general_enable'] ?? null ) || ! is_array( $toggle ) || '1' !== ( $toggle['toggle-xml-sitemap'] ?? null ) ) {
						return false;
					}
					$list  = $option[ taxonomy_exists( $name ) ? 'seopress_xml_sitemap_taxonomies_list' : 'seopress_xml_sitemap_post_types_list' ] ?? null;
					$entry = is_array( $list ) ? ( $list[ $name ] ?? null ) : null;
					// A bare '1' is the imported shape SEOPress normalizes to [ include => '1' ].
					return is_array( $list ) && '1' !== ( is_array( $entry ) ? ( $entry['include'] ?? null ) : $entry );
				},
				sitemapOptions: array( 'seopress_xml_sitemap_option_name', 'seopress_toggle' ),
			),
			// A theme, last on purpose: with an SEO plugin present, the plugin answers
			// (`disableSeo` also turns this off). Fields empty: Bricks has no seam, so
			// Seo\BricksPageSettings translates at the post-meta read. `og:url` and
			// canonicals are already right.
			new self(
				name: 'Bricks',
				detect: static fn(): bool => 'bricks' === get_option( 'template' ) && BricksPageSettings::serves(),
				outputFilters: array(),
				canonicalFilters: array(),
				// Empty because Bricks emits no JSON-LD at all — only meta tags.
				jsonLdFilters: array(),
				jsonLdPrintAction: null, // No graph, so nothing to guard.
				// Null: its tags are printed straight from the stored array on each request;
				// nothing is built and kept.
				saveFilter: null,
				storeRepair: null, // Null with it: nothing is built and kept, so nothing to repair.
				cacheReadFilter: null, // Null: the tags are printed per request; there is no cache.
				cacheKeyPrefix: null,
				sharedMemo: array(), // Empty: nothing is built and kept.

				templateMetaKeys: array(),
				metaKeys: array( '_bricks_page_settings' ),
				read: static fn( int $post_id ): array => BricksPageSettings::stored( $post_id ),
				noindex: static fn( int $post_id ): bool => BricksPageSettings::isNoindex( $post_id ),
				noindexMetaKey: '_bricks_page_settings',
				// Bricks keeps no per-type noindex: its switch is the page's own.
				typeNoindex: null,
			),
		);
		return self::$registry;
	}

	/**
	 * The plugin that owns SEO output on this site — the first descriptor whose detection answers, or null when
	 * nobody's does and our own fields are what actually gets served.
	 */
	public static function active(): ?self {
		foreach ( self::all() as $plugin ) {
			if ( $plugin->detect() ) {
				return $plugin;
			}
		}
		return null;
	}

	/**
	 * Whether a meta PATH — `slim_seo.title`, `rank_math_title`, the name MetaStrings gives a value — lives under
	 * an SEO plugin's key: its top-level key is some descriptor's `metaKeys`.
	 */
	public static function ownsMetaPath( string $path ): bool {
		static $keys = null;
		if ( null === $keys ) {
			$keys = array();
			foreach ( self::all() as $plugin ) {
				foreach ( $plugin->metaKeys as $meta_key ) {
					$keys[ $meta_key ] = true;
				}
			}
		}
		$dot = strpos( $path, '.' );
		return isset( $keys[ false === $dot ? $path : substr( $path, 0, $dot ) ] );
	}

	/**
	 * Title or description, read off the meta key itself rather than from a second map that would have to be kept
	 * in step with the readers above.
	 */
	public static function roleOf( string $key ): string {
		return str_ends_with( $key, 'title' ) ? 'title' : 'description';
	}

	/**
	 * The common reader: one flat meta key per role, present when non-empty.
	 * Plugins whose storage needs more than this write their own closure.
	 *
	 * @param string[] $keys
	 * @return array<int,array{role:string,value:string}>
	 */
	private static function readKeys( int $post_id, array $keys ): array {
		$out = array();
		foreach ( $keys as $key ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( is_string( $value ) && '' !== $value ) {
				$out[] = array( 'role' => self::roleOf( $key ), 'value' => $value );
			}
		}
		return $out;
	}
}
