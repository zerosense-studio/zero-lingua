<?php
/**
 * Settings service behind the panel's Settings view and the wp-admin page: pure data
 * in and out. snapshot() gives languages, addable catalog, AI config and glossary;
 * the save methods mutate the registry and rebuild routes where URLs move. API keys
 * never leave the server: only presence and whether a constant pins them.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\AI\AiSettings;
use ZeroLingua\AI\Glossary;
use ZeroLingua\AI\ModelCatalog;
use ZeroLingua\AI\Usage;
use ZeroLingua\Core\Hooks;
use ZeroLingua\Blocks\BlockFormats;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\Retry;
use ZeroLingua\Core\SiteOptions;
use ZeroLingua\IO\StylePack;
use ZeroLingua\Seo\StoreRepair;
use ZeroLingua\License\UpdateChecker;
use ZeroLingua\Seam\Segmenter;
use ZeroLingua\Lang\Catalog;
use ZeroLingua\Lang\LanguagePacks;
use ZeroLingua\Lang\Flag;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HostMap;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Seam\Mode;
use ZeroLingua\Seo\Sitemap;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Numbers;
use ZeroLingua\Woo\MultiCurrency;

final class Settings {

	/**
	 * Truthy = uninstall.php leaves every table, option and meta row in place when
	 * the plugin is deleted from wp-admin. Spelled once, in Core\Persisted, which
	 * uninstall.php loads by path: the guard there and the purge list both read it.
	 */
	public const KEEP_DATA_OPTION = Persisted::KEEP_DATA_ON_UNINSTALL;

	/** Set for an hour after api.wordpress.org did not hand over its translations list. */
	private const CORE_TRANSLATIONS_WAIT = Persisted::CORE_TRANSLATIONS_WAIT;

	/** @var array<string,string>|null availableCoreTranslations(), once per request. */
	private ?array $core_translations = null;

	public function __construct(
		private readonly Registry $registry,
		private readonly RoutesCollector $routes_collector,
		private readonly AiSettings $ai_settings,
		private readonly Glossary $glossary,
		private readonly TranslationMemory $tm,
		private readonly UrlBases $bases
	) {}

	/**
	 * Give the synchronous route rebuilds (which scale with post count × languages)
	 * more headroom, so a mid-size site doesn't time out mid-rebuild and leave
	 * routes half-built. No-op where the host forbids it.
	 */
	private function raiseLimits(): void {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.set_time_limit
		}
	}

	/**
	 * Everything the panel's Settings view renders. Safe to ship to the client:
	 * AI keys are reported as presence + source only.
	 *
	 * @return array<string,mixed>
	 */
	public function snapshot(): array {
		return array(
			'languages'       => $this->languageRows(),
			'catalog'         => $this->addableCatalog(),
			'ai'              => $this->aiSnapshot(),
			'glossary'        => $this->glossary->raw(),
			// Per-language stored-string counts for the exchange tab's export table.
			'counts'          => $this->tm->rows()->countsByLang(),
			// URL bases (Settings → URLs): the kinds, the stored cells by kind and whether
			// a default-language base applies — see UrlBasesPanel.
			'urlBases'        => $this->urlBasesPanel()->snapshot(),
			'langHosts'        => HostMap::all(),
			'langCurrencies'   => MultiCurrency::currencyMap(),
			'wooMultiCurrency' => MultiCurrency::canSwitchCurrency(),
			// Site-wide switch: serve the default language under its URL prefix.
			'defaultPrefixed' => $this->registry->defaultPrefixed(),
			// Site-wide choice: which language hreflang's x-default points at
			// ('' = the default language, 'none' = emit none).
			'xDefault'        => $this->registry->xDefault(),
			// Settings → routes: the query parameters the switcher keeps.
			'switcherKeepQuery' => \ZeroLingua\Frontend\SwitcherQuery::names(),
			// Settings → language switcher: browser bar, return bar, unified switcher config and live preview URL.
			'browserBar'         => SiteOptions::browserBar(),
			'returnBar'          => SiteOptions::returnBar(),
			'switcher'           => SiteOptions::switcher(),
			'switcherCanCode'    => current_user_can( 'unfiltered_html' ),
			'switcherPreviewUrl' => add_query_arg( 'zl_sw_preview', '1', home_url( '/' ) ),
			// Settings → exchange: what deleting the plugin does to the data.
			'keepDataOnUninstall' => (bool) get_option( self::KEEP_DATA_OPTION, 0 ),
			// Settings → automation: the HTML seam's switch (auto / on / off), who pins it
			// when it is not the setting, and — read-only — what auto has seen.
			'htmlSeam'        => ( new Mode() )->status() + array(
				'sweep'    => \ZeroLingua\Seam\StaleSweep::summary(),
				'original' => \ZeroLingua\Seam\SeeOriginal::mode(),
			),
			// Settings → URLs & SEO: the sitemap robots.txt advertises ('' while there is none: no row).
			'sitemapUrl'      => Sitemap::url(),
			// Settings → content: the site owner's switches (Core\SiteOptions).
			'content'         => array(
				'coreBlocks'        => SiteOptions::coreBlocks(),
				'coreBlocksAuto'    => BlockFormats::coreBlocksAuto(),
				'visitorApart'      => SiteOptions::visitorApart(),
				'foreignDefault'    => SiteOptions::foreignDefault(),
				'exclusions'        => SiteOptions::seamExclusions(),
				'liveAnswers'       => SiteOptions::liveAnswers(),
				'liveTexts'         => SiteOptions::liveTexts(),
				'liveFailed'        => array_map( static fn( array $why ): string => $why[1], \ZeroLingua\Live\LiveTexts::stored()['failed'] ),
				'neverFields'       => SiteOptions::neverFields(),
				'neverFieldChoices' => $this->neverFieldChoices(),
				'originalOnly'      => SiteOptions::originalOnly(),
				'originalOnlyChoices' => SiteOptions::originalOnlyChoices(),
				'langFields'        => \ZeroLingua\LangMeta\Fields::configured(),
				'langFieldChoices'  => \ZeroLingua\LangMeta\Fields::choices(),
				'optionTexts'       => OptionTextChoices::configured(),
				'optionTextChoices' => $this->optionTextChoices(),
				'exclusionsDefault' => Segmenter::DEFAULT_EXCLUSIONS,
			),
			// Settings → automation: the types a «Translation reviewer» works on, out of the public ones.
			'reviewers'       => array(
				'types'  => SiteOptions::reviewerTypes(),
				'public' => array_values( array_map( static fn( $t ) => array( 'key' => $t->name, 'label' => $t->labels->name ), get_post_types( array( 'public' => true ), 'objects' ) ) ),
			),
			// Settings → license & privacy: the install count and the panel's font.
			'privacy'         => array(
				'updateStats'       => UpdateChecker::statsOn(),
				'updateStatsPinned' => UpdateChecker::statsPinned(),
				'fonts'             => SiteOptions::fonts(),
			),
			'agents'          => array(
				'mcpRemote'        => SiteOptions::mcpRemote(),
				'abilitiesEnabled' => SiteOptions::abilitiesEnabled(),
				'endpoint'         => esc_url_raw( rest_url( 'zero-lingua/v1/mcp' ) ),
				'siteName'         => trim( wp_strip_all_tags( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) ),
				'abilities'        => function_exists( 'wp_register_ability' ),
				'mcpAdapter'       => did_action( 'mcp_adapter_init' ) > 0 || class_exists( 'WP\\MCP\\Core\\McpAdapter' ),
				'mcpAdapterUrl'    => esc_url_raw( rest_url( 'mcp/zero-lingua' ) ),
				'https'            => is_ssl() || in_array( trim( strtolower( (string) wp_parse_url( \ZeroLingua\Routing\HomeUrl::identity(), PHP_URL_HOST ) ), '[]' ), array( 'localhost', '127.0.0.1', '::1' ), true ),
			),
		);
	}

	/**
	 * Map of registered text custom-field meta keys to their provider ('Meta Box' or 'ACF').
	 *
	 * @return array<string,string>
	 */
	public static function customFieldProviders(): array {
		static $cache = null;
		if ( is_array( $cache ) ) {
			return $cache;
		}
		$out = array();
		if ( function_exists( 'rwmb_get_registry' ) ) {
			$reg = rwmb_get_registry( 'field' );
			if ( is_object( $reg ) && method_exists( $reg, 'get_by_object_type' ) ) {
				$grouped = $reg->get_by_object_type( 'post' );
				foreach ( is_array( $grouped ) ? $grouped : array() as $fields ) {
					foreach ( is_array( $fields ) ? $fields : array() as $key => $field ) {
						$k = (string) $key;
						if ( is_array( $field ) && '' !== $k && ! str_starts_with( $k, '_' ) && ! \ZeroLingua\Frontend\FieldSources::metaboxNotText( (string) ( $field['type'] ?? '' ) ) ) {
							$out[ $k ] = 'Meta Box';
						}
					}
				}
			}
		}
		if ( function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ) ) {
			$text_types = array( 'text', 'textarea', 'wysiwyg', 'email', 'url', 'password', 'oembed' );
			foreach ( (array) acf_get_field_groups() as $group ) {
				if ( ! is_array( $group ) ) {
					continue;
				}
				foreach ( (array) acf_get_fields( $group ) as $field ) {
					if ( ! is_array( $field ) ) {
						continue;
					}
					$k = is_string( $field['name'] ?? null ) ? trim( $field['name'] ) : '';
					$t = (string) ( $field['type'] ?? '' );
					if ( '' !== $k && ! str_starts_with( $k, '_' ) && in_array( $t, $text_types, true ) ) {
						$out[ $k ] = 'ACF';
					}
				}
			}
		}
		return $cache = $out;
	}

	/**
	 * Custom fields discovered on the site for Settings -> Content -> «fields never translated».
	 * Excludes SEO plugin keys and non-text per-language meta keys.
	 *
	 * @return list<array{key:string,ns:string,provider:string,posts:int,sample:string}>
	 */
	private function neverFieldChoices(): array {
		$stats    = $this->tm->sources()->postMetaFieldStats();
		$provs    = self::customFieldProviders();
		$per_lang = \ZeroLingua\Frontend\PerLanguageMeta::declared();
		$keys     = array_unique( array_merge( array_keys( $stats ), array_keys( $provs ) ) );
		$out      = array();
		foreach ( $keys as $k ) {
			$k = (string) $k;
			if ( '' === $k || str_starts_with( $k, '_' ) || isset( $per_lang[ $k ] ) ) {
				continue;
			}
			if ( \ZeroLingua\Seo\SeoPlugin::ownsMetaPath( $k ) || \ZeroLingua\Frontend\DynamicFields::isNoTextMeta( 'meta', $k ) || 1 === preg_match( '/^(?:etch_|wp_)/i', $k ) ) {
				continue;
			}
			$sample = (string) ( $stats[ $k ]['sample'] ?? '' );
			if ( ! isset( $provs[ $k ] ) && ( '' === $sample || is_serialized( $sample ) ) ) {
				continue;
			}
			$out[] = array(
				'key'      => $k,
				'ns'       => 'meta',
				'provider' => $provs[ $k ] ?? 'native',
				'posts'    => (int) ( $stats[ $k ]['posts'] ?? 0 ),
				'sample'   => $sample,
			);
		}
		usort( $out, static fn( array $a, array $b ): int => ( $b['posts'] <=> $a['posts'] ) ?: strcasecmp( $a['key'], $b['key'] ) );
		return $out;
	}

	/**
	 * The site owner's small switches (Core\SiteOptions).
	 *
	 * @param array<string,mixed> $changes
	 * @return array<string,mixed> fresh snapshot
	 */
	public function saveSiteOptions( array $changes ): array {
		$bar = array( SiteOptions::browserBar(), SiteOptions::returnBar(), SiteOptions::foreignDefault(), SiteOptions::liveAnswers(), SiteOptions::liveTexts() );
		$sw  = SiteOptions::switcher();
		$lm  = array( SiteOptions::langMeta(), SiteOptions::langMetaTypes(), SiteOptions::originalOnly() );
		array_key_exists( 'original_only', $changes ) && Retry::open( Retry::TERMS ); // a process that dies here leaves the note
		SiteOptions::save( $changes );
		// BrowserBar, Switcher, foreignDefault, per-language meta and what is kept in the original affect served pages site-wide: purge once when changed.
		if ( $bar !== array( SiteOptions::browserBar(), SiteOptions::returnBar(), SiteOptions::foreignDefault(), SiteOptions::liveAnswers(), SiteOptions::liveTexts() ) || $sw !== SiteOptions::switcher() || $lm !== array( SiteOptions::langMeta(), SiteOptions::langMetaTypes(), SiteOptions::originalOnly() ) ) {
			\ZeroLingua\Seam\PassMemo::stale();
			( new \ZeroLingua\Frontend\CachePurge( $this->registry, $this->tm ) )->purgeAll();
		}
		if ( $lm[2] !== SiteOptions::originalOnly() ) { // the addresses of what is now kept, or no longer, off this request
			Retry::later( Retry::TERMS, '' );
		}
		return $this->snapshot();
	}

	/**
	 * Candidate translatable text/URL options from active plugins for Settings -> Content.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function optionTextChoices(): array {
		return OptionTextChoices::choices();
	}

	public function stylePack(): StylePack {
		return new StylePack( $this->ai_settings, $this->registry, $this->glossary, $this->tm );
	}

	/**
	 * Add, remove, or replace plugin option keys in `SiteOptions::optionTexts()`.
	 *
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>|\WP_Error
	 */
	public function saveOptionTexts( array $params ) {
		$was = SiteOptions::optionTexts();
		$res = OptionTextChoices::mutate( $params, $this->tm );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( $was !== $res ) {
			( new \ZeroLingua\Frontend\CachePurge( $this->registry, $this->tm ) )->purgeAll();
		}
		return $this->snapshot();
	}

	/**
	 * Persist dedicated per-language hosts (`HostMap`) and/or Woo currencies (`MultiCurrency`).
	 *
	 * @param array<mixed>|null $hosts
	 * @param array<mixed>|null $currencies
	 * @return array<string,mixed>
	 */
	public function saveLangHosts( ?array $hosts, ?array $currencies ): array {
		$clean_hosts = null;
		if ( null !== $hosts ) {
			$clean_hosts = array();
			$seen_hosts  = array();
			foreach ( $hosts as $raw_code => $raw_host ) {
				$code = Registry::sanitizeCode( (string) $raw_code );
				if ( '' === $code || ! $this->registry->isKnown( $code ) ) {
					return $this->snapshot() + array( 'refused' => __( 'Unknown language.', 'zero-lingua' ) );
				}
				$trimmed = is_scalar( $raw_host ) ? trim( (string) $raw_host ) : '';
				if ( '' === $trimmed ) {
					continue;
				}
				$host = HostMap::sanitizeHost( $trimmed );
				if ( '' === $host ) {
					return $this->snapshot() + array( 'refused' => __( 'Enter a valid domain or subdomain (for example fr.example.com).', 'zero-lingua' ) );
				}
				if ( isset( $seen_hosts[ $host ] ) ) {
					return $this->snapshot() + array( 'refused' => __( 'Two languages cannot share the same dedicated host.', 'zero-lingua' ) );
				}
				$seen_hosts[ $host ]  = true;
				$clean_hosts[ $code ] = $host;
			}
		}

		$clean_currencies = null;
		if ( null !== $currencies ) {
			$clean_currencies = array();
			foreach ( $currencies as $raw_code => $raw_cur ) {
				$code = Registry::sanitizeCode( (string) $raw_code );
				if ( '' === $code || ! $this->registry->isKnown( $code ) ) {
					return $this->snapshot() + array( 'refused' => __( 'Unknown language.', 'zero-lingua' ) );
				}
				$trimmed = is_scalar( $raw_cur ) ? trim( (string) $raw_cur ) : '';
				if ( '' === $trimmed ) {
					continue;
				}
				$cur = MultiCurrency::sanitizeCurrency( $trimmed );
				if ( '' === $cur ) {
					return $this->snapshot() + array( 'refused' => __( 'Enter a 3-letter ISO 4217 currency code (for example EUR or USD).', 'zero-lingua' ) );
				}
				$clean_currencies[ $code ] = $cur;
			}
		}

		if ( null !== $clean_hosts && $clean_hosts !== HostMap::all() ) {
			HostMap::save( $clean_hosts );
			Hooks::action( 'zero_lingua/routes_changed' );
			( new StoreRepair() )->run( 'stored with the URL shape the per-language host map just changed' );
		}
		if ( null !== $clean_currencies && $clean_currencies !== MultiCurrency::currencyMap() ) {
			MultiCurrency::save( $clean_currencies );
			( new \ZeroLingua\Frontend\CachePurge( $this->registry, $this->tm ) )->purgeAll();
		}
		return $this->snapshot();
	}

	/**
	 * The HTML seam's switch: auto, on or off (Seam\Mode). Refused out loud when the value
	 * is not one of the three — a stale client or a typo — like the other settings.
	 *
	 * @return array<string,mixed> fresh snapshot
	 */
	public function setHtmlSeamMode( string $mode ): array {
		if ( ! ( new Mode() )->save( $mode ) ) {
			return $this->snapshot() + array( 'refused' => __( 'That is not a setting for text from other plugins.', 'zero-lingua' ) );
		}
		return $this->snapshot();
	}

	/**
	 * «Turn back on»: auto goes back to watching, and the 30-day window starts again.
	 *
	 * @return array<string,mixed> fresh snapshot
	 */
	public function restartHtmlSeam(): array {
		( new Mode() )->reset();
		return $this->snapshot();
	}

	/**
	 * Keep the data when the plugin is deleted. The row is written not-autoloaded:
	 * nothing reads it on a page render, and uninstall.php reads it exactly once.
	 *
	 * @return array<string,mixed> fresh snapshot
	 */
	public function setKeepDataOnUninstall( bool $keep ): array {
		update_option( self::KEEP_DATA_OPTION, $keep ? 1 : 0, false );
		return $this->snapshot();
	}

	/**
	 * Flip the prefixed-default switch. No route rebuild (stored paths are prefix-free), only
	 * `zero_lingua_routes_changed`; not `languages_changed`, whose term-route rebuild is a costly no-op here.
	 *
	 * @return array<string,mixed> fresh snapshot
	 */
	public function setDefaultPrefixed( bool $on ): array {
		if ( $on !== $this->registry->defaultPrefixed() ) {
			$this->registry->setDefaultPrefixed( $on );
			Hooks::action( 'zero_lingua/routes_changed' );
			( new StoreRepair() )->run( 'stored with the URL shape the source-language prefix switch just changed' );
		}
		return $this->snapshot();
	}

	/**
	 * Point hreflang's x-default at a language ('' = default, 'none' = emit none; an unknown code lands as '').
	 *
	 * @return array<string,mixed> fresh snapshot
	 */
	public function saveXDefault( string $choice ): array {
		$this->registry->setXDefault( $choice );
		Sitemap::purge();
		return $this->snapshot();
	}

	/**
	 * The query parameters the language switcher keeps (Frontend\SwitcherQuery): what the site owner typed,
	 * reduced to the names it holds.
	 *
	 * @return array<string,mixed> fresh snapshot
	 */
	public function saveSwitcherQuery( string $raw ): array {
		\ZeroLingua\Frontend\SwitcherQuery::save( $raw );
		return $this->snapshot();
	}

	/**
	 * Persist bases by kind (kind => lang => base), default language included, then rebuild post routes. Refused
	 * whole when UrlBases refuses anything: the snapshot returns unchanged with `urlBasesRefused`.
	 *
	 * @param array<string,mixed> $by_kind
	 * @return array<string,mixed> fresh snapshot
	 */
	public function saveUrlBasesByKind( array $by_kind ): array {
		$this->raiseLimits();
		$before  = $this->bases->activeDefaults();
		$refused = $this->bases->saveByKind( $by_kind );
		if ( array() !== $refused ) {
			return $this->snapshot() + array( 'urlBasesRefused' => $refused );
		}
		$this->routes_collector->rebuildAll();
		if ( $before !== $this->bases->activeDefaults() ) {
			Hooks::action( 'zero_lingua/routes_changed' );
		}
		return $this->snapshot();
	}

	/**
	 * How many default-language URLs a kind map would move — asked by the panel
	 * before it saves one.
	 *
	 * @param array<string,mixed> $by_kind
	 * @return array<string,mixed>
	 */
	public function previewUrlBases( array $by_kind ): array {
		return $this->urlBasesPanel()->preview( $by_kind );
	}

	private function urlBasesPanel(): UrlBasesPanel {
		return new UrlBasesPanel( $this->bases, $this->registry );
	}

	/**
	 * Current languages in display order, with flag + the editable fields.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function languageRows(): array {
		$default = $this->registry->default();
		$out     = array();
		foreach ( $this->registry->all() as $lang ) {
			$code   = self::str( $lang['code'] ?? '' );
			$is_def = $code === ( $default['code'] ?? '' );
			$out[]  = array(
				'code'    => $code,
				'name'    => self::str( $lang['native_name'] ?? $code ),
				'flag'    => Flag::url( $code, self::str( $lang['locale'] ?? '' ), self::str( $lang['flag'] ?? '' ) ),
				// locale + region mirror Hub::langChip so a snapshot the panel applies
				// after add/remove/live-toggle keeps the locale chip + region subtitle.
				'locale'  => self::str( $lang['locale'] ?? $code ),
				'region'  => Flag::regionName( $code, self::str( $lang['locale'] ?? '' ) ),
				'prefix'  => self::str( $lang['prefix'] ?? $code ),
				'enabled' => ! empty( $lang['enabled'] ),
				'default' => $is_def,
				'live'    => $this->registry->isLive( $code ),
				// Whether WordPress' own translations for this locale are on disk —
				// without the pack, dates, number_format_i18n and core strings keep
				// serving in the SOURCE language beside our translated content, and
				// the panel says so.
				'pack'    => LanguagePacks::installed( self::str( $lang['locale'] ?? '' ) ),
				// The region choices this language may switch to; the source's are
				// WordPress' own locale, so only those it can take (see regionChoicesFor()).
				'regions' => $this->regionChoicesFor( $lang, $is_def ),
				// The language's own AI brief — its register ('' = inherit the
				// site-wide formality) and its tone line. Mirrored in Hub::langChip
				// like locale/region, so the langedit popover reads the same values
				// from the boot chip and from an applied snapshot. The source row
				// carries them empty: it is the text the site is written in.
				'formality' => Registry::formalityOf( $lang ),
				'tone'      => Registry::toneOf( $lang ),
				// Its hreflang codes (Registry::hreflangTags(): the first is its own,
				// a second the short catch-all) — a LIST, so not `hreflang`, the string
				// zero_lingua_languages() and the switcher items carry — and the one set by
				// hand ('' = automatic). Settings-only: Settings → URLs & SEO, source included.
				'hreflangs'   => $this->registry->hreflangTags( $lang ),
				'hreflangOwn' => Registry::sanitizeHreflang( self::str( $lang['hreflang'] ?? '' ) ),
				'fallback'    => $this->registry->fallbackOf( $code ),
			);
		}
		return $out;
	}

	/**
	 * The locales a language may store, derived, never curated (decision 3, L1788): the catalog's, Numbers'
	 * regional exceptions and WordPress' packs (on disk or offered) for its base language, plus the stored one.
	 *
	 * @param array<string,mixed> $lang a registry language entry
	 * @return array<int,array{locale:string,label:string,pack:bool}>
	 */
	private function regionChoicesFor( array $lang, bool $source = false ): array {
		$code = self::str( $lang['code'] ?? '' );
		$base = strtolower( explode( '_', str_replace( '-', '_', $code ) )[0] );

		$locales = array();
		$entry   = Catalog::entry( $code );
		if ( $entry ) {
			$locales[ (string) $entry['locale'] ] = '';
		}
		$installed = function_exists( 'get_available_languages' ) ? get_available_languages() : array();
		foreach ( array_merge( Numbers::regionalLocales( $base ), $installed ) as $regional ) {
			if ( strtolower( explode( '_', $regional )[0] ) === $base ) {
				$locales[ $regional ] = '';
			}
		}
		foreach ( $this->availableCoreTranslations() as $locale => $label ) {
			if ( strtolower( explode( '_', $locale )[0] ) === $base ) {
				$locales[ $locale ] = (string) $label;
			}
		}
		$current = self::str( $lang['locale'] ?? '' );
		if ( '' !== $current && ! isset( $locales[ $current ] ) ) {
			$locales[ $current ] = '';
		}

		$out = array();
		foreach ( $locales as $locale => $label ) {
			$out[] = array(
				'locale' => (string) $locale,
				// Native name when WP knows one; the region name otherwise; the
				// bare locale as the last resort — never an empty option label.
				'label'  => '' !== $label ? $label : ( Flag::regionName( $base, (string) $locale ) ?: (string) $locale ),
				'pack'   => LanguagePacks::installed( (string) $locale ),
			);
		}
		if ( $source ) {
			$out = array_values( array_filter( $out, fn( array $o ): bool => $o['pack'] || isset( $this->availableCoreTranslations()[ $o['locale'] ] ) ) );
		}
		usort( $out, static fn( array $a, array $b ): int => strcasecmp( $a['locale'], $b['locale'] ) );
		return $out;
	}

	/**
	 * WordPress' installable translations, locale => native name; empty when api.wordpress.org is unreachable.
	 *
	 * @return array<string,string>
	 */
	private function availableCoreTranslations(): array {
		if ( null !== $this->core_translations ) {
			return $this->core_translations;
		}
		$this->core_translations = array();
		if ( false !== get_transient( self::CORE_TRANSLATIONS_WAIT ) ) {
			return $this->core_translations;
		}
		if ( ! function_exists( 'wp_get_available_translations' ) ) {
			require_once ABSPATH . 'wp-admin/includes/translation-install.php';
		}
		if ( ! function_exists( 'wp_get_available_translations' ) ) {
			return $this->core_translations;
		}
		$list = (array) wp_get_available_translations();
		if ( array() === $list ) {
			set_transient( self::CORE_TRANSLATIONS_WAIT, 1, HOUR_IN_SECONDS );
		}
		foreach ( $list as $locale => $data ) {
			$this->core_translations[ (string) $locale ] = (string) ( $data['native_name'] ?? '' );
		}
		return $this->core_translations;
	}

	/**
	 * Store one language's locale (region picker). Single-entry read-modify-write like setLive(), and refusals
	 * return the snapshot plus why.
	 *
	 * @return array<string,mixed>
	 */
	public function setLanguageLocale( string $code, string $locale ): array {
		$code   = Registry::sanitizeCode( $code );
		$locale = trim( $locale );
		$lang   = '' !== $code ? $this->registry->get( $code ) : null;

		if ( null === $lang ) {
			return $this->snapshot() + array( 'refused' => __( 'Unknown language.', 'zero-lingua' ) );
		}
		$source  = $code === ( $this->registry->default()['code'] ?? '' );
		$offered = array_column( $this->regionChoicesFor( $lang, $source ), 'locale' );
		if ( ! in_array( $locale, $offered, true ) ) {
			// Not an offered choice = a typo, a stale client or another language family,
			// refused out loud. Free text was never the interface; see regionChoicesFor().
			return $this->snapshot() + array( 'refused' => __( 'That locale is not one this language can offer.', 'zero-lingua' ) );
		}
		foreach ( $this->registry->all() as $other ) {
			if ( $code !== ( $other['code'] ?? '' ) && $locale === ( $other['locale'] ?? '' ) ) {
				return $this->snapshot() + array( 'refused' => __( 'Another language on this site already uses that region.', 'zero-lingua' ) );
			}
		}
		if ( $source && ! $this->setSiteLocale( $locale ) ) {
			// translators: %s is a WordPress locale, e.g. "es_MX".
			return $this->snapshot() + array( 'refused' => sprintf( __( 'WordPress could not download its %s language pack (this server does not allow it, or WordPress.org did not answer). Nothing changed.', 'zero-lingua' ), $locale ) );
		}

		$this->registry->update(
			static function ( array $langs ) use ( $code, $locale ): array {
				foreach ( $langs as &$entry ) {
					if ( ( $entry['code'] ?? null ) === $code ) {
						$entry['locale'] = $locale;
						break;
					}
				}
				unset( $entry );
				return $langs;
			}
		);

		// WordPress' own translations for the NEW locale, best effort — the same
		// promise add/enable makes, kept on the third door that changes a locale.
		LanguagePacks::install( $locale );

		/** Same site-wide purge signal as a live flip; see the docblock above. */
		Hooks::action( 'zero_lingua/languages_changed', $code, $this->registry->isLive( $code ) );

		return $this->snapshot();
	}

	/**
	 * WordPress' own language (WPLANG; en_US is stored as '', as core does), with its pack
	 * fetched first: core's sanitize_option() keeps the old value for a locale not on disk.
	 */
	public function setSiteLocale( string $locale ): bool {
		if ( ! LanguagePacks::install( $locale ) ) {
			return false;
		}
		$value = 'en_US' === $locale ? '' : $locale;
		update_option( 'WPLANG', $value );
		return get_option( 'WPLANG' ) === $value;
	}

	/**
	 * Make another language the source (L26709): the text stays, its label changes. Never a target (swapping one
	 * is 0.13) (L26555).
	 *
	 * @return array<string,mixed> fresh snapshot, plus `refused` when nothing changed
	 */
	public function setSourceLanguage( string $code ): array {
		return ( new \ZeroLingua\Source\SourceSwitch( $this->registry, $this->routes_collector, $this->tm, $this->bases, $this ) )->set( $code );
	}

	/**
	 * Store one target language's fallback language ('' = site source). Refuses self,
	 * disabled targets and cycles; rebuilds routes and purges caches when it changes.
	 *
	 * @return array<string,mixed>
	 */
	public function setLanguageFallback( string $code, string $fallback ): array {
		$code     = Registry::sanitizeCode( $code );
		$fallback = Registry::sanitizeCode( $fallback );
		$default  = self::str( $this->registry->default()['code'] ?? '' );
		if ( '' === $code || null === $this->registry->get( $code ) ) {
			return $this->snapshot() + array( 'refused' => __( 'Unknown language.', 'zero-lingua' ) );
		}
		if ( $code === $default ) {
			return $this->snapshot() + array( 'refused' => __( 'The source language cannot have a fallback language.', 'zero-lingua' ) );
		}
		if ( $fallback === $default ) {
			$fallback = '';
		}
		if ( '' !== $fallback ) {
			if ( $fallback === $code ) {
				return $this->snapshot() + array( 'refused' => __( 'A language cannot fall back to itself.', 'zero-lingua' ) );
			}
			if ( ! $this->registry->isEnabled( $fallback ) ) {
				return $this->snapshot() + array( 'refused' => __( 'Choose an enabled language as fallback.', 'zero-lingua' ) );
			}
			if ( $this->registry->wouldCycle( $code, $fallback ) ) {
				return $this->snapshot() + array( 'refused' => __( 'That fallback would create a loop between languages.', 'zero-lingua' ) );
			}
		}
		if ( $fallback !== $this->registry->fallbackOf( $code ) ) {
			$this->raiseLimits();
			$this->registry->setFallback( $code, $fallback );
			$this->routes_collector->rebuildAll();
			Hooks::action( 'zero_lingua/routes_changed' );
		}
		return $this->snapshot();
	}

	/**
	 * Store one language's own hreflang code ('' = back to automatic), the source language included — a site in
	 * English for the UK says `en-GB` of its source.
	 *
	 * @return array<string,mixed>
	 */
	public function setLanguageHreflang( string $code, string $tag ): array {
		$code = Registry::sanitizeCode( $code );
		$why  = $this->hreflangRefusal( $code, $tag );
		if ( '' === $why ) {
			$this->registry->setHreflang( $code, $tag );
		}
		return $this->snapshot() + ( '' === $why ? array() : array( 'refused' => $why ) );
	}

	/** Why setLanguageHreflang() stores nothing, or ''. */
	private function hreflangRefusal( string $code, string $tag ): string {
		$clean = Registry::sanitizeHreflang( $tag );
		if ( '' === $code || null === $this->registry->get( $code ) ) {
			return __( 'Unknown language.', 'zero-lingua' );
		}
		if ( '' !== trim( $tag ) && '' === $clean ) {
			return __( 'That is not an hreflang code: a two-letter language, optionally with its country code (es, es-MX, en-GB — not en-UK).', 'zero-lingua' );
		}
		if ( '' !== $clean && $this->registry->hreflangTaken( $code, $clean ) ) {
			/* translators: %s: an hreflang code, such as en-GB */
			return sprintf( __( 'Another language on this site is already announced as %s.', 'zero-lingua' ), $clean );
		}
		return '';
	}

	/**
	 * Catalog entries not yet added, for the "add a language" picker. `locale` is
	 * shown as the code chip (e.g. es_ES); `name` is the human label (no flag).
	 *
	 * @return array<int,array{code:string,locale:string,name:string,label:string}>
	 */
	private function addableCatalog(): array {
		$present = array_column( $this->registry->all(), 'code' );
		$out     = array();
		foreach ( Catalog::all() as $code => $entry ) {
			if ( in_array( $code, $present, true ) ) {
				continue;
			}
			$out[] = array(
				'code'   => $code,
				'locale' => $entry['locale'],
				'name'   => $entry['english_name'],
				'label'  => $entry['flag'] . ' ' . $entry['english_name'] . ' (' . $code . ')',
			);
		}
		return $out;
	}

	/**
	 * AI config for the panel: provider, model, model choices, auto-approve and,
	 * per provider, whether a key exists and whether it is pinned by a constant.
	 *
	 * @return array<string,mixed>
	 */
	private function aiSnapshot(): array {
		$keys = array();
		foreach ( AiSettings::PROVIDERS as $provider ) {
			$const             = 'ZERO_LINGUA_' . strtoupper( $provider ) . '_API_KEY';
			$keys[ $provider ] = array(
				'hasKey'   => $this->ai_settings->hasKey( $provider ),
				'constant' => defined( $const ) ? $const : '',
			);
		}
		return array(
			'provider'   => $this->ai_settings->provider(),
			'configured' => $this->ai_settings->hasKey(),
			'model'      => $this->ai_settings->model(),
			// The bulk model (the queue's, and the site-wide runs'): what is STORED,
			// which may be '' («decide for me»), and what that resolves to, so the
			// engine tab can show the pairing it would use without re-deriving it.
			// Anthropic Message Batches for the queue (Settings → AI, Core\SiteOptions).
			'batch'        => SiteOptions::aiBatch(),
			'bulk_model'   => self::str( $this->ai_settings->all()['bulk_model'] ?? '' ),
			'bulk_default' => AiSettings::defaultBulkModel( $this->ai_settings->model() ),
			// The reasoning effort, as the requests read it ('auto' when never saved).
			'effort'       => $this->ai_settings->effort(),
			// The month's meter against the CONFIGURED provider's cap — what the
			// automation tab and the bar read, because it is what a stop is about…
			'budget'   => Usage::state( $this->ai_settings ),
			// …and every provider's, for the engine tab: its budget block follows the
			// provider select before a save, and each cap is counted in its own unit.
			'budgets'  => array_combine( AiSettings::PROVIDERS, array_map( fn( string $p ): array => Usage::state( $this->ai_settings, $p ), AiSettings::PROVIDERS ) ),
			'context'  => $this->ai_settings->context(),
			'formality' => $this->ai_settings->formality(),
			// Auto-approve AI toggles: global, plus the per-post-type trust list.
			'auto_approve'       => $this->ai_settings->autoApprove(),
			'auto_approve_types' => $this->ai_settings->autoApproveTypes(),
			'auto_queue'         => $this->ai_settings->autoQueue(),
			'auto_queue_types'   => $this->ai_settings->autoQueueTypes(),
			// May what the HTML seam OBSERVED be queued for translation? Off by
			// default: see AiSettings::queueObserved().
			'queue_observed'     => $this->ai_settings->queueObserved(),
			// Custom OpenAI-compatible endpoint (local models). 'pinned' = fixed by
			// a wp-config constant, so the panel field should be read-only.
			'base_url'        => $this->ai_settings->baseUrl(),
			'base_url_pinned' => defined( 'ZERO_LINGUA_OPENAI_BASE_URL' ) && (bool) constant( 'ZERO_LINGUA_OPENAI_BASE_URL' ),
			// The hand-written list WIDENED by whatever the vendor last told us —
			// cache-only, no network: this snapshot is the answer to a dozen routes
			// (saving a language, editing a prefix) and none of them may dial out.
			// The asking lives behind `POST /ai-models`; see ModelCatalog.
			'choices'  => ModelCatalog::choices(),
			'keys'     => $keys,
		);
	}

	/**
	 * Persist the languages table (prefix / enabled / default), then rebuild routes.
	 *
	 * @param array<string,array<string,mixed>> $rows  code => { prefix, enabled }
	 * @return string The refusal, said to the caller, or '' (L25339).
	 */
	public function saveLanguages( array $rows, string $default ): string {
		$default = Registry::sanitizeCode( $default );

		// Index the current registry by code so unsent languages survive the save.
		$by_code = array();
		foreach ( $this->registry->all() as $lang ) {
			$code = Registry::sanitizeCode( self::str( $lang['code'] ?? '' ) );
			if ( '' !== $code ) {
				$by_code[ $code ] = $lang;
			}
		}

		// Apply the submitted edits (prefix / enabled) onto the existing entries,
		// creating a catalog-backed entry for any genuinely new code.
		foreach ( $rows as $code => $row ) {
			$code = Registry::sanitizeCode( (string) $code );
			if ( '' === $code ) {
				continue;
			}
			$entry            = $by_code[ $code ] ?? Catalog::entry( $code ) ?? array( 'code' => $code, 'locale' => $code );
			$entry['code']    = $code;
			$entry['prefix']  = sanitize_title( self::str( $row['prefix'] ?? ( $entry['prefix'] ?? $code ) ) ) ?: $code;
			$entry['enabled'] = ! empty( $row['enabled'] );
			$by_code[ $code ] = $entry;
		}

		if ( empty( $by_code ) ) {
			return ''; // Never wipe the registry to nothing.
		}

		// Resolve the default: the requested code when it's a known language, else
		// keep the current default, else the first entry — so there is ALWAYS a
		// default row.
		if ( '' === $default || ! isset( $by_code[ $default ] ) ) {
			$default = Registry::sanitizeCode( self::str( $this->registry->default()['code'] ?? '' ) );
		}
		if ( '' === $default || ! isset( $by_code[ $default ] ) ) {
			$default = (string) array_key_first( $by_code );
		}

		// Refuse to move the default once content exists: it is the language the
		// documents are written in and hashes do not move. Accepting it would stop
		// every existing translation in the new default and serve the source under the
		// wrong <html lang>. No migration: it would mean duplicating every document,
		// which Model B exists to avoid.
		$current_default = Registry::sanitizeCode( self::str( $this->registry->default()['code'] ?? '' ) );
		$refused         = '';
		if ( '' !== $current_default && $default !== $current_default && $this->tm->sources()->hasSources() ) {
			$default = $current_default;
			$refused = __( 'The source language cannot be changed once content has been collected: it is the language your documents are written in, not a display setting. Existing translations are keyed to the current source.', 'zero-lingua' );
		}

		// Order: default/source first, then submitted rows in submitted order, then
		// any remaining (unsent / disabled) languages — cosmetic, but keeps the
		// source pinned to the top of the panel list.
		$ordered = array();
		if ( isset( $by_code[ $default ] ) ) {
			$ordered[ $default ] = $by_code[ $default ];
		}
		foreach ( $rows as $code => $row ) {
			$code = Registry::sanitizeCode( (string) $code );
			if ( '' !== $code && isset( $by_code[ $code ] ) && ! isset( $ordered[ $code ] ) ) {
				$ordered[ $code ] = $by_code[ $code ];
			}
		}
		foreach ( $by_code as $code => $entry ) {
			if ( ! isset( $ordered[ $code ] ) ) {
				$ordered[ $code ] = $entry;
			}
		}

		$order = 0;
		$out   = array();
		foreach ( $ordered as $code => $entry ) {
			$entry['default'] = ( $code === $default );
			if ( $entry['default'] ) {
				$entry['enabled'] = true; // the default language is always enabled.
			}
			$entry['order'] = $order++;
			$out[]          = $entry;
		}

		$this->raiseLimits();
		// WordPress' own translations for every language that is enabled by this
		// save and was not before — best effort, after the registry write so a slow
		// or refused download can never cost the save. See LanguagePacks.
		$was_enabled = array();
		foreach ( $this->registry->all() as $lang ) {
			if ( ! empty( $lang['enabled'] ) ) {
				$was_enabled[ self::str( $lang['code'] ?? '' ) ] = true;
			}
		}
		$this->registry->save( $out );
		foreach ( $out as $entry ) {
			if ( ! empty( $entry['enabled'] ) && empty( $was_enabled[ self::str( $entry['code'] ?? '' ) ] ) ) {
				LanguagePacks::install( self::str( $entry['locale'] ?? '' ) );
			}
		}
		$this->routes_collector->rebuildAll();
		// A prefix / enabled / default change rewrites URLs site-wide → same
		// site-wide signal as a live toggle, so caches (incl. the sitemap) purge.
		Hooks::action( 'zero_lingua/languages_changed', $default, true );
		return $refused;
	}

	/**
	 * Flip one language's live/offline state, then rebuild routes and signal caches. Says no out loud: a refusal
	 * returns the snapshot plus a `refused` sentence, never a silent 200.
	 *
	 * @return array<string,mixed>
	 */
	public function setLanguageLive( string $code, bool $live ): array {
		$code = Registry::sanitizeCode( $code );

		if ( '' === $code || ! $this->registry->isKnown( $code ) ) {
			return $this->refusedLive( __( 'Unknown language.', 'zero-lingua' ) );
		}
		if ( $code === ( $this->registry->default()['code'] ?? '' ) ) {
			return $this->refusedLive( __( 'The source language is always live — it is what every other language falls back to.', 'zero-lingua' ) );
		}
		// isLive() is `enabled AND live`, but setLive() writes only the `live` half.
		// Sending a disabled language live would store a flag that isLive() ignores:
		// a 200 whose snapshot still reads «not live». Refuse instead, and name the
		// switch that actually stands in the way.
		if ( $live && ! $this->registry->isEnabled( $code ) ) {
			return $this->refusedLive( __( 'That language is disabled — enable it before taking it live.', 'zero-lingua' ) );
		}
		// A SWITCH THAT CHANGES NOTHING DOES NOTHING: an undo whose language was switched back
		// since, or another tab, may ask for the flag already stored, and rebuilding every route
		// and firing languages_changed — a site-wide purge — would be for nothing. The STORED flag, not
		// isLive(): a disabled language with live=true must still be able to go off. Read as stored
		// NOW (forget()): a writer with a registry of its own may have moved it since this one read.
		$this->registry->forget();
		if ( $live === ! empty( $this->registry->get( $code )['live'] ) ) {
			return $this->snapshot() + array( 'unchanged' => true );
		}

		{
			$this->raiseLimits();
			$had_fallback = $this->registry->hasFallbackOn( $code );
			if ( $live ) {
				// Build routes BEFORE flipping the language live, so if the rebuild times
				// out the language stays OFFLINE (consistent — nothing served) rather than
				// live with half-built routes (some URLs resolve, others 404).
				$this->routes_collector->rebuildAll();
				$this->registry->setLive( $code, true );
			} else {
				$this->registry->setLive( $code, false );
				$this->routes_collector->rebuildAll();
			}
			if ( $had_fallback ) {
				if ( $live ) {
					$this->routes_collector->rebuildAll();
				}
				Hooks::action( 'zero_lingua/routes_changed' );
			}

			/**
			 * Fires when a language's public visibility changes.
			 *
			 * @param string $code The language code toggled.
			 * @param bool   $live Its new live state.
			 */
			Hooks::action( 'zero_lingua/languages_changed', $code, $live );
		}
		return $this->snapshot();
	}

	/**
	 * A refusal from setLanguageLive: server truth, plus the sentence explaining why nothing moved. Same envelope
	 * as a success so the caller repaints from the snapshot either way and only has to look for one extra key.
	 *
	 * @return array<string,mixed>
	 */
	private function refusedLive( string $why ): array {
		return $this->snapshot() + array( 'refused' => $why );
	}

	/**
	 * Add a catalog language by code (enabled, non-default). The URL prefix is
	 * chosen at add time (defaults to the code when blank). Returns false if the
	 * code is unknown or already present.
	 */
	public function addLanguage( string $code, string $prefix = '' ): bool {
		$code  = Registry::sanitizeCode( $code );
		$entry = Catalog::entry( $code );
		if ( ! $entry || $this->registry->get( $code ) ) {
			return false;
		}
		$prefix           = sanitize_title( '' !== trim( $prefix ) ? $prefix : $code );
		$entry['prefix']  = '' !== $prefix ? $prefix : $code;
		$entry['enabled'] = true;
		$entry['default'] = false;
		$added            = $this->registry->update(
			static function ( array $langs ) use ( $entry, $code ): ?array {
				if ( in_array( $code, array_column( $langs, 'code' ), true ) ) {
					return null; // another request added it meanwhile
				}
				$entry['order'] = count( $langs );
				$langs[]        = $entry;
				return $langs;
			}
		);
		if ( ! $added ) {
			return false;
		}
		// …and WordPress' own translations for it, best effort (see LanguagePacks).
		LanguagePacks::install( (string) ( $entry['locale'] ?? '' ) );
		return true;
	}

	/**
	 * Remove a language by code, then rebuild routes (its localized routes go away). Refuses the default/source
	 * language — that must be changed first via the languages save (which forces the new default enabled).
	 */
	public function removeLanguage( string $code ): bool {
		$code = Registry::sanitizeCode( $code );
		if ( $code === ( $this->registry->default()['code'] ?? '' ) ) {
			return false;
		}
		$this->raiseLimits();
		$had_fallback = $this->registry->hasFallbackOn( $code );
		$found        = $this->registry->update(
			static function ( array $langs ) use ( $code ): ?array {
				$out   = array();
				$order = 0;
				foreach ( $langs as $lang ) {
					if ( ( $lang['code'] ?? '' ) !== $code ) {
						$lang['order'] = $order++;
						$out[]         = $lang;
					}
				}
				return count( $out ) === count( $langs ) ? null : $out;
			}
		);
		if ( ! $found ) {
			return false;
		}
		// Drop the removed language's route rows (rebuildAll only upserts enabled
		// languages and never deletes a removed one's), then rebuild the rest.
		$this->routes_collector->deleteLang( $code );
		$this->routes_collector->rebuildAll();
		// Removing a language drops its URLs site-wide → purge caches / sitemap.
		if ( $had_fallback ) {
			Hooks::action( 'zero_lingua/routes_changed' );
		}
		Hooks::action( 'zero_lingua/languages_changed', $code, false );
		return true;
	}

	/** Narrow a mixed value to string for strict casting. */
	private static function str( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
