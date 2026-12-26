<?php
/**
 * Serves the gettext texts a site corrected (Translate\TextCorrections writes them) without
 * taxing the ones it did not: only corrected domains get a `gettext_<domain>` callback, and an
 * uncorrected text costs one `isset` (budget held by tests/unit/TextGateTest.php). Index in
 * Store\TextIndex, keyed by text (not hash). Outside wp-admin on WP 6.6+ corrections are compiled
 * into the loaded file instead (TextPack, preLoad(), langDir(); L17940); filters cover the rest.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Context;
use ZeroLingua\Store\TextIndex;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Translate\TextsAi;
use ZeroLingua\Translate\TranslationWrite;

final class TextGate {

	public const OPTION = Persisted::TEXT_GATE;

	/**
	 * After the callbacks at the default priority: a correction is the site owner's last
	 * word on a text, over a translation another plugin substituted on the same filter.
	 */
	public const PRIORITY = 20;

	/** Published by Plugin::boot() for the write API, with the first-one-wins rule of Context::publish(). */
	private static ?self $published = null;

	/**
	 * domain => lang => stamp, from the summary (Store\TextIndex) — all a request needs until
	 * a text is served through the filters or a file has to be written.
	 *
	 * @var array<string,array<string,int>>
	 */
	private array $stamps = array();

	/**
	 * domain => gettext context => msgid => lang => 1|0, for the domains this request loaded
	 * (loadDomain()).
	 *
	 * @var array<string,array<string,array<string,array<string,int>>>>
	 */
	private array $gettext = array();

	/**
	 * group => skeleton => lang => 1|0, as stored.
	 *
	 * @var array<string,array<string,array<string,int>>>
	 */
	private array $groups = array();

	/**
	 * The one query's answer, per language: "context|hash" => row.
	 *
	 * @var array<string,array<string,array{text:string,order:?string}>>
	 */
	private array $loaded = array();

	/** @var array<string,true> the filters already added this request */
	private array $hooked = array();

	/** The pack compiler when this request compiles (L17940), null when the filters serve everything. */
	private ?TextPack $pack = null;

	/** @var array<string,true> domains the filters serve for the whole request although the pack is on */
	private array $pinned = array();

	/** @var array<string,array<string,array<string,string>>> domain => locale => compiled file this request loaded => the pack it copies */
	private array $compiled = array();

	/** @var array<string,array<string,list<string>>> "locale|domain" => its corrections as `wp.i18n` keys them (scriptFixes()) */
	private array $scriptFixes = array();

	/** @var array<string,true> "locale|domain" whose whole set a printed script carried (scriptMark()) */
	private array $scriptSent = array();

	/** @var array<string,list<string>> handle => the "locale|domain" sets put in its `before`, not printed yet */
	private array $scriptPending = array();

	/** @var list<bool> per LanguageSwitch in force: whether it needed the filters */
	private array $covering = array();

	/** Whether the four script-translation filters are already hooked in this request. */
	private bool $scripts_hooked = false;

	/** @var array<string,\Plural_Forms|false> "lang|domain" => its plural rule, false for none */
	private array $plurals = array();

	public function __construct(
		private readonly Context $context,
		private readonly TranslationMemory $tm,
		private readonly Hasher $hasher,
		private readonly Resolver $resolver,
		private readonly ?TextPack $textPack = null
	) {}

	/**
	 * Seed the index when missing and hook what serves it: the L17940 loader where this request
	 * compiles, the domains' filters where it cannot. Inside the dormancy gate.
	 */
	public function register(): void {
		if ( ! is_array( get_option( self::OPTION ) ) ) {
			// AUTOLOADED, only when missing (add_option() never overwrites): see the class doc.
			add_option( self::OPTION, array(), '', true );
		}
		$this->pack = $this->compiles() ? $this->textPack : null;
		if ( null !== $this->pack ) {
			// LAST, both: whatever another plugin decides about a load comes first.
			add_filter( 'pre_load_textdomain', array( $this, 'preLoad' ), PHP_INT_MAX, 4 );
			add_filter( 'lang_dir_for_domain', array( $this, 'langDir' ), PHP_INT_MAX, 3 );
		}
		$summary = TextIndex::summary();
		// The domains the pin below will read, primed with the ones read() hooks (see read()).
		$loaded = array();
		if ( null !== $this->pack ) {
			foreach ( array_map( 'strval', array_keys( $summary['gettext'] ) ) as $domain ) {
				if ( is_textdomain_loaded( $domain ) ) {
					$loaded[] = $domain;
				}
			}
		}
		$this->read( $summary, $loaded );
		if ( array() !== $this->stamps ) {
			$this->hookScripts();
		}
		if ( null !== $this->pack ) {
			global $l10n;
			foreach ( array_map( 'strval', array_keys( $this->stamps ) ) as $domain ) {
				if ( is_textdomain_loaded( $domain ) ) {
					// Loaded before this plugin booted: its pack is first in the controller,
					// where a compiled file loaded after it would never be read.
					$this->pin( $domain );
				} elseif ( isset( $l10n[ $domain ] ) ) {
					// Asked for before this plugin booted and found nothing: the NOOP it got would
					// answer for the rest of the request. Reset, as load_plugin_textdomain() does.
					unset( $l10n[ $domain ] );
				}
			}
		}
	}

	/** L17940 here? Outside wp-admin, with a compiler, on a WordPress that has what it needs. */
	private function compiles(): bool {
		return null !== $this->textPack
			&& ! is_admin()
			&& class_exists( '\WP_Translation_Controller' )
			&& class_exists( '\WP_Translations' )
			&& version_compare( (string) ( $GLOBALS['wp_version'] ?? '0' ), '6.6', '>=' );
	}

	/** For the checks: does this request compile (L17940)? */
	public function compiling(): bool {
		return null !== $this->pack;
	}

	/**
	 * For the checks: the domains the filters serve for the whole request although the pack
	 * is on, and the compiled files this request loaded.
	 *
	 * @return array{pinned:string[],compiled:array<string,array<string,array<string,string>>>}
	 */
	public function served(): array {
		return array(
			'pinned'   => array_map( 'strval', array_keys( $this->pinned ) ),
			'compiled' => $this->compiled,
		);
	}

	public function publish(): void {
		self::$published ??= $this;
	}

	public static function published(): ?self {
		return self::$published;
	}

	private function hookScripts(): void {
		if ( $this->scripts_hooked ) {
			return;
		}
		$this->scripts_hooked = true;
		// The same corrections in what `wp.i18n` reads (L27053): LAST, over a JSON another plugin chose.
		add_filter( 'load_script_translations', array( $this, 'scriptJson' ), PHP_INT_MAX, 4 );
		add_filter( 'pre_load_script_translations', array( $this, 'scriptJson' ), PHP_INT_MAX, 4 );
		add_filter( 'print_scripts_array', array( $this, 'scriptSet' ), PHP_INT_MAX );
		add_filter( 'script_loader_tag', array( $this, 'scriptMark' ), PHP_INT_MAX, 2 );
	}

	/**
	 * The index changed in this request (Translate\TextCorrections): re-read it, hook new domains, forget what was
	 * loaded. A domain that lost its last correction keeps its callback and finds nothing.
	 *
	 * @param string|null $domain the gettext domain the write touched; null for a group
	 */
	public function refresh( ?string $domain = null ): void {
		$this->loaded      = array();
		$this->plurals     = array();
		$this->gettext     = array();
		$this->scriptFixes = array();
		$this->read( TextIndex::summary() );
		if ( array() !== $this->stamps ) {
			$this->hookScripts();
		}
		if ( null !== $this->pack && null !== $domain && ( is_textdomain_loaded( $domain ) || ( $GLOBALS['l10n'][ $domain ] ?? null ) instanceof PacklessCorrections ) ) {
			$this->reload( $domain );
		}
	}

	/**
	 * $domain unloaded — every file, every locale, because the controller reads the first file
	 * with an entry and a reload only appends — and reloaded through preLoad() when next
	 * needed (core never loads `default` just in time, so that one now). A bulk import thus
	 * compiles a domain once.
	 */
	private function reload( string $domain ): void {
		unset( $this->compiled[ $domain ] );
		\WP_Translation_Controller::get_instance()->unload_textdomain( $domain );
		if ( 'default' === $domain ) {
			load_default_textdomain( determine_locale() );
			return;
		}
		unload_textdomain( $domain, true );
	}

	/**
	 * The files of domains that lost their last correction, deleted on `shutdown` of a request
	 * that wrote one (Translate\TextCorrections). Others keep theirs until recompiled.
	 */
	public static function sweepFiles(): void {
		if ( ! defined( 'WP_LANG_DIR' ) ) {
			return;
		}
		( new TextPack( TextPack::siteDir() ) )->sweep( TextIndex::domains() );
	}

	/**
	 * The summary, and the filters of its domains — every domain with the pack off, only the pinned ones (and a
	 * switch the files cannot serve) with it on.
	 *
	 * @param array{gettext:array<string,array<string,int>>,group:array<string,array<string,array<string,int>>>} $summary Store\TextIndex::summary()
	 * @param string[]                                                                                           $also    domains the caller reads next, primed in the same call
	 */
	private function read( array $summary, array $also = array() ): void {
		$this->stamps = $summary['gettext'];
		$this->groups = $summary['group'];
		$hook         = array();
		foreach ( array_keys( $this->stamps ) as $domain ) {
			if ( null === $this->pack || isset( $this->pinned[ (string) $domain ] ) || in_array( true, $this->covering, true ) ) {
				$hook[] = (string) $domain;
			}
		}
		$this->primeIndexes( array_merge( $hook, $also ) );
		foreach ( $hook as $domain ) {
			$this->hookDomain( $domain );
		}
	}

	/**
	 * The indexes of these domains that loadDomain() has yet to read, in one query.
	 *
	 * @param string[] $domains
	 */
	private function primeIndexes( array $domains ): void {
		$options = array();
		foreach ( $domains as $domain ) {
			if ( isset( $this->stamps[ $domain ] ) && ! isset( $this->gettext[ $domain ] ) ) {
				$options[ TextIndex::optionFor( $domain ) ] = true;
			}
		}
		if ( array() !== $options && function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( array_keys( $options ) );
		}
	}

	/**
	 * A domain's texts, read from its own index the first time this request needs them. A
	 * domain loaded after the rows of a language were read makes that language read again.
	 *
	 * @return array<string,array<string,array<string,int>>>
	 */
	private function loadDomain( string $domain ): array {
		if ( ! isset( $this->gettext[ $domain ] ) ) {
			$this->gettext[ $domain ] = isset( $this->stamps[ $domain ] ) ? TextIndex::domain( $domain ) : array();
			$this->loaded             = array();
		}
		return $this->gettext[ $domain ];
	}

	/** The filters one domain's corrections need — only the families they use. */
	private function hookDomain( string $domain ): void {
		$contexts = $this->loadDomain( $domain );
		$plain    = isset( $contexts[''] );
		if ( $plain ) {
			$this->hook( 'gettext_' . $domain, 'gettext', 3 );
			$this->hook( 'ngettext_' . $domain, 'ngettext', 5 );
		}
		if ( count( $contexts ) > ( $plain ? 1 : 0 ) ) {
			$this->hook( 'gettext_with_context_' . $domain, 'gettextWithContext', 4 );
			$this->hook( 'ngettext_with_context_' . $domain, 'ngettextWithContext', 6 );
		}
	}

	/** A domain the filters serve for the rest of the request, whatever the pack does. */
	private function pin( string $domain ): void {
		$this->pinned[ $domain ] = true;
		$this->hookDomain( $domain );
	}

	/** @param 'gettext'|'ngettext'|'gettextWithContext'|'ngettextWithContext' $method */
	private function hook( string $filter, string $method, int $args ): void {
		if ( isset( $this->hooked[ $filter ] ) ) {
			return;
		}
		$this->hooked[ $filter ] = true;
		add_filter( $filter, array( $this, $method ), self::PRIORITY, $args );
	}

	/** Every filter of a domain that is not pinned, taken off again. */
	private function unhookUnpinned(): void {
		$methods = array(
			'gettext_'               => 'gettext',
			'ngettext_'              => 'ngettext',
			'gettext_with_context_'  => 'gettextWithContext',
			'ngettext_with_context_' => 'ngettextWithContext',
		);
		foreach ( array_keys( $this->stamps ) as $domain ) {
			if ( isset( $this->pinned[ (string) $domain ] ) ) {
				continue;
			}
			foreach ( $methods as $prefix => $method ) {
				if ( isset( $this->hooked[ $prefix . $domain ] ) ) {
					remove_filter( $prefix . $domain, array( $this, $method ), self::PRIORITY );
					unset( $this->hooked[ $prefix . $domain ] );
				}
			}
		}
	}

	// ------------------------------------------------------------- L17940 ======

	/**
	 * `pre_load_textdomain`, last.
	 *
	 * @param mixed $loaded
	 * @param mixed $domain
	 * @param mixed $mofile
	 * @param mixed $locale
	 * @return mixed
	 */
	public function preLoad( $loaded, $domain = '', $mofile = '', $locale = null ) {
		if ( null !== $loaded || null === $this->pack || ! is_string( $domain ) || ! is_string( $mofile ) || '' === $mofile ) {
			return $loaded;
		}
		$locale = is_string( $locale ) && '' !== $locale ? $locale : determine_locale();
		$lang   = $this->langOf( $locale );
		if ( null === $lang || ! $this->servesIn( $domain, $lang ) || isset( $this->pinned[ $domain ] ) ) {
			return $loaded;
		}
		global $l10n, $wp_textdomain_registry;
		if ( true === (bool) apply_filters( 'override_load_textdomain', false, $domain, $mofile, $locale ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core's filter.
			return true;
		}
		do_action( 'load_textdomain', $domain, $mofile ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core's action.
		$mofile     = (string) apply_filters( 'load_textdomain_mofile', $mofile, $domain ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core's filter.
		$controller = \WP_Translation_Controller::get_instance();
		$controller->set_locale( $locale );
		$pack = TextPack::pack( $domain, $mofile, $locale );
		if ( null === $pack ) {
			// No file in this locale: the corrections in front of the NOOP (PacklessCorrections).
			// A real file already loaded is left, answering false, as core would.
			if ( isset( $l10n[ $domain ] ) && ! $l10n[ $domain ] instanceof \NOOP_Translations ) {
				return false;
			}
			unset( $l10n[ $domain ] );
			$corrections     = $this->pack->packless( $domain, $locale, $this->stamps[ $domain ][ $lang ], fn(): array => $this->corrections( $domain, $lang ) )
				?? $this->corrections( $domain, $lang );
			$l10n[ $domain ] = new PacklessCorrections( $corrections ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- what load_textdomain() does.
			return true;
		}
		$file = $this->pack->compile( $domain, $locale, $pack, $this->stamps[ $domain ][ $lang ], fn(): array => $this->corrections( $domain, $lang ) );
		if ( null === $file ) {
			// Nowhere to write it: WordPress' own file, and the filters serve this domain.
			$this->pin( $domain );
			$file = $pack;
		}
		if ( ! $controller->load_file( $file, $domain, $locale ) ) {
			return false;
		}
		if ( isset( $l10n[ $domain ] ) && $l10n[ $domain ] instanceof \MO ) {
			$controller->load_file( $l10n[ $domain ]->get_filename(), $domain, $locale );
		}
		unset( $l10n[ $domain ] );
		$l10n[ $domain ] = new \WP_Translations( $controller, $domain ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- what load_textdomain() does.
		if ( is_object( $wp_textdomain_registry ) && method_exists( $wp_textdomain_registry, 'set' ) ) {
			$wp_textdomain_registry->set( $domain, $locale, dirname( $pack ) );
		}
		if ( $file !== $pack ) {
			$this->compiled[ $domain ][ $locale ][ $file ] = $pack;
		}
		return true;
	}

	/**
	 * `load_script_translations`, and a string `pre_load_script_translations` got from another plugin: the keys
	 * this JSON holds, corrected (or a later block would undo the whole set).
	 *
	 * @param mixed $json
	 * @param mixed $file
	 * @param mixed $handle
	 * @param mixed $domain
	 * @return mixed
	 */
	public function scriptJson( $json, $file = '', $handle = '', $domain = '' ) {
		if ( ! is_string( $json ) || ! is_string( $domain ) ) {
			return $json;
		}
		$fixes = $this->scriptFixes( $domain );
		if ( array() === $fixes ) {
			return $json;
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || ! is_array( $data['locale_data'] ?? null ) ) {
			return $json;
		}
		$key    = isset( $data['locale_data'][ $domain ] ) ? $domain : 'messages';
		$bucket = $data['locale_data'][ $key ] ?? null;
		if ( ! is_array( $bucket ) ) {
			return $json;
		}
		$hit = array_intersect_key( $fixes, $bucket );
		if ( array() === $hit ) {
			return $json;
		}
		$data['locale_data'][ $key ] = array_replace( $bucket, $hit );
		return wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ) ?: $json;
	}

	/**
	 * `print_scripts_array`, last: what is about to print. The first script of a corrected
	 * domain (its textdomain, or the JSON core's print_translations() left in its `before`)
	 * carries the domain's whole set once per page, with no header, so the pack's plural rule
	 * stays: a key no JSON holds (the source language, a thin pack, a chunk) still arrives.
	 * Sent only once its script printed (scriptMark()); until then a later batch places it again.
	 *
	 * @param mixed $todo
	 * @return mixed
	 */
	public function scriptSet( $todo ) {
		if ( ! is_array( $todo ) || ! function_exists( 'wp_scripts' ) ) {
			return $todo;
		}
		$scripts = wp_scripts();
		$placed  = array();
		foreach ( $todo as $handle ) {
			$dep = $scripts->registered[ $handle ] ?? null;
			if ( ! is_object( $dep ) ) {
				continue;
			}
			// Core's own print_translations() template, never any IIFE that names a string.
			preg_match_all( '/wp\.i18n\.setLocaleData\( localeData, domain \);\s*\}\s*\)\(\s*"([^"\\\\]+)",/', implode( "\n", (array) ( $dep->extra['before'] ?? array() ) ), $m );
			foreach ( array_unique( array_filter( array_merge( array( (string) $dep->textdomain ), $m[1] ) ) ) as $domain ) {
				$fixes = $this->scriptFixes( $domain );
				$sent  = determine_locale() . '|' . $domain;
				$code  = array() === $fixes || isset( $this->scriptSent[ $sent ] ) || isset( $placed[ $sent ] ) || in_array( $sent, $this->scriptPending[ $handle ] ?? array(), true )
					? false : wp_json_encode( (object) $fixes, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );
				if ( is_string( $code ) ) {
					$placed[ $sent ]                    = true;
					$this->scriptPending[ $handle ][] = $sent;
					$scripts->add_inline_script( $handle, sprintf( 'wp.i18n.setLocaleData( %s, %s );', $code, wp_json_encode( $domain ) ), 'before' );
				}
			}
		}
		return $todo;
	}

	/**
	 * `script_loader_tag`, last: this script printed, and the sets placed in its `before` with it.
	 *
	 * @param mixed $tag
	 * @param mixed $handle
	 * @return mixed
	 */
	public function scriptMark( $tag, $handle = '' ) {
		$key = is_scalar( $handle ) ? (string) $handle : '';
		foreach ( $this->scriptPending[ $key ] ?? array() as $sent ) {
			$this->scriptSent[ $sent ] = true;
		}
		unset( $this->scriptPending[ $key ] );
		return $tag;
	}

	/**
	 * $domain's corrections in the page's language, keyed as `wp.i18n` keys them, forms as a list. From the
	 * compiled file packless() keeps per domain, locale and stamp (one include, no query).
	 *
	 * @return array<string,list<string>>
	 */
	private function scriptFixes( string $domain ): array {
		if ( empty( $this->stamps[ $domain ] ) ) {
			return array();
		}
		$locale = determine_locale();
		$lang   = $this->serving() ? $this->langOf( $locale ) : null;
		if ( null === $lang || ! $this->servesIn( $domain, $lang ) ) {
			return array();
		}
		if ( ! isset( $this->scriptFixes[ $locale . '|' . $domain ] ) ) {
			$read = fn(): array => $this->corrections( $domain, $lang );
			$all  = $this->textPack?->packless( $domain, $locale, $this->stamps[ $domain ][ $lang ], $read ) ?? $read();
			$this->scriptFixes[ $locale . '|' . $domain ] = array_map( static fn( $t ): array => explode( "\0", (string) $t ), $all );
		}
		return $this->scriptFixes[ $locale . '|' . $domain ];
	}

	/**
	 * `lang_dir_for_domain`, last: a domain with no language pack in $locale would never load, nor its
	 * corrections.
	 *
	 * @param mixed $path
	 * @param mixed $domain
	 * @param mixed $locale
	 * @return mixed
	 */
	public function langDir( $path, $domain = '', $locale = '' ) {
		if ( ( is_string( $path ) && '' !== $path ) || null === $this->pack || ! is_string( $domain ) || ! is_string( $locale ) || isset( $this->pinned[ $domain ] ) ) {
			return $path;
		}
		$lang = $this->langOf( $locale );
		return null !== $lang && $this->servesIn( $domain, $lang ) ? $this->pack->dir() . '/' : $path;
	}

	/**
	 * A LanguageSwitch just moved the language (Lang\LanguageSwitch::to()). When WordPress's
	 * locale is not the switch's (core refused or fell back), the loaded files hold another
	 * language's corrections, so the filters serve for the length of the switch.
	 */
	public function followSwitch(): void {
		if ( null === $this->pack ) {
			return;
		}
		$raw_locale       = $this->context->current()['locale'] ?? '';
		$covers           = \WP_Translation_Controller::get_instance()->get_locale() !== ( is_scalar( $raw_locale ) ? (string) $raw_locale : '' );
		$this->covering[] = $covers;
		if ( $covers ) {
			$this->primeIndexes( array_map( 'strval', array_keys( $this->stamps ) ) );
			foreach ( array_keys( $this->stamps ) as $domain ) {
				$this->hookDomain( (string) $domain );
			}
		}
	}

	/** That switch was unwound (Lang\LanguageSwitch::back()). */
	public function followBack(): void {
		if ( null === $this->pack || null === array_pop( $this->covering ) ) {
			return;
		}
		if ( ! in_array( true, $this->covering, true ) ) {
			$this->unhookUnpinned();
		}
	}

	/** The language WordPress' $locale is loaded for — the current one when nothing else has it. */
	private function langOf( string $locale ): ?string {
		return $this->context->codeForLocale( $locale ) ?? ( determine_locale() === $locale ? $this->context->code() : null );
	}

	/** Has $domain a correction that serves in $lang? The summary says, with no index read. */
	private function servesIn( string $domain, string $lang ): bool {
		return ! empty( $this->stamps[ $domain ][ $lang ] );
	}

	/**
	 * Every correction of $domain that serves in $lang, keyed the way a translation file
	 * keys its entries: «context\4msgid», or the msgid. From the language's one query.
	 *
	 * @return array<string,string>
	 */
	private function corrections( string $domain, string $lang ): array {
		$texts_of = $this->loadDomain( $domain );
		$rows     = $this->texts( $lang );
		$out      = array();
		foreach ( $texts_of as $ctx => $texts ) {
			foreach ( $texts as $msgid => $langs ) {
				if ( empty( $langs[ $lang ] ) ) {
					continue;
				}
				$row = $rows[ TranslationMemory::gettextContext( $domain, (string) $ctx ) . '|' . $this->hasher->hash( (string) $msgid ) ] ?? null;
				// A correction the sanitizer would cut, or sprintf() throw on, is left out: the pack's own entry serves (0.12.3).
				if ( null !== $row && '' !== $row['text'] && TranslationWrite::markupKept( $row['text'] ) && self::printfKept( $row['text'], (string) $msgid ) ) {
					$out[ ( '' === (string) $ctx ? '' : $ctx . "\4" ) . $msgid ] = $row['text'];
				}
			}
		}
		return $out;
	}

	/** Every form of $text fits $msgid's placeholders; a plural's, its plural msgid unknown here, at least never throws. */
	private static function printfKept( string $text, string $msgid ): bool {
		$forms = explode( "\0", $text );
		foreach ( $forms as $form ) {
			if ( ! TextsAi::printfFits( $form, $msgid, count( $forms ) > 1 ? '' : null ) ) {
				return false;
			}
		}
		return true;
	}

	// ------------------------------------------------------------- the filters ==

	/**
	 * `gettext_{$domain}`. The `isset` is the whole cost of a text nobody corrected.
	 *
	 * @param mixed $translation
	 * @param mixed $text
	 * @param mixed $domain
	 * @return mixed
	 */
	public function gettext( $translation, $text = '', $domain = '' ) {
		if ( ! is_string( $text ) || ! is_string( $domain ) || ! isset( $this->gettext[ $domain ][''][ $text ] ) ) {
			return $translation;
		}
		return $this->corrected( $domain, '', $text, null ) ?? $translation;
	}

	/**
	 * `gettext_with_context_{$domain}`.
	 *
	 * @param mixed $translation
	 * @param mixed $text
	 * @param mixed $context
	 * @param mixed $domain
	 * @return mixed
	 */
	public function gettextWithContext( $translation, $text = '', $context = '', $domain = '' ) {
		if ( ! is_string( $text ) || ! is_string( $context ) || ! is_string( $domain ) || ! isset( $this->gettext[ $domain ][ $context ][ $text ] ) ) {
			return $translation;
		}
		return $this->corrected( $domain, $context, $text, null ) ?? $translation;
	}

	/**
	 * `ngettext_{$domain}` — keyed by the SINGULAR, as a `.mo` file keys a plural entry.
	 *
	 * @param mixed $translation
	 * @param mixed $single
	 * @param mixed $plural
	 * @param mixed $number
	 * @param mixed $domain
	 * @return mixed
	 */
	public function ngettext( $translation, $single = '', $plural = '', $number = 1, $domain = '' ) {
		if ( ! is_string( $single ) || ! is_string( $domain ) || ! isset( $this->gettext[ $domain ][''][ $single ] ) ) {
			return $translation;
		}
		return $this->corrected( $domain, '', $single, is_numeric( $number ) ? (int) $number : 0, is_string( $plural ) ? $plural : null ) ?? $translation;
	}

	/**
	 * `ngettext_with_context_{$domain}`.
	 *
	 * @param mixed $translation
	 * @param mixed $single
	 * @param mixed $plural
	 * @param mixed $number
	 * @param mixed $context
	 * @param mixed $domain
	 * @return mixed
	 */
	public function ngettextWithContext( $translation, $single = '', $plural = '', $number = 1, $context = '', $domain = '' ) {
		if ( ! is_string( $single ) || ! is_string( $context ) || ! is_string( $domain ) || ! isset( $this->gettext[ $domain ][ $context ][ $single ] ) ) {
			return $translation;
		}
		return $this->corrected( $domain, $context, $single, is_numeric( $number ) ? (int) $number : 0, is_string( $plural ) ? $plural : null ) ?? $translation;
	}

	/** Whether any text of $group is corrected in some language. */
	public function hasGroup( string $group ): bool {
		return isset( $this->groups[ $group ] );
	}

	/**
	 * A text registered under $group, served in the current language — or null (the caller serves it as written).
	 * Asked by CodeStrings::translate(); the `isset` is the whole cost of an uncorrected string.
	 *
	 * @param array{skeleton:string,placeholders:array<int,string>,hash:string} $unit Extractor::unit( $text )
	 */
	public function group( string $group, array $unit, string $text ): ?string {
		$skeleton = (string) $unit['skeleton'];
		if ( ! isset( $this->groups[ $group ][ $skeleton ] ) ) {
			return null;
		}
		$lang = $this->context->code();
		if ( empty( $this->groups[ $group ][ $skeleton ][ $lang ] ) || ! $this->serving() ) {
			return null;
		}
		$row = $this->texts( $lang )[ TranslationMemory::groupContext( $group ) . '|' . (string) $unit['hash'] ] ?? null;
		return null === $row ? null : $this->resolver->translateStored( $text, $unit, $row['text'], $row['order'], $lang );
	}

	// ---------------------------------------------------------------- serving ==

	private function corrected( string $domain, string $ctx, string $msgid, ?int $number, ?string $plural = null ): ?string {
		$lang = $this->context->code();
		if ( empty( $this->gettext[ $domain ][ $ctx ][ $msgid ][ $lang ] ) || ! $this->serving() ) {
			return null;
		}
		$row = $this->texts( $lang )[ TranslationMemory::gettextContext( $domain, $ctx ) . '|' . $this->hasher->hash( $msgid ) ] ?? null;
		if ( null === $row ) {
			return null;
		}
		// A row stored before the write refused it: never served cut, the original serves instead.
		if ( ! TranslationWrite::markupKept( $row['text'] ) ) {
			return null;
		}
		$forms = explode( "\0", $row['text'] );
		$text  = $forms[ null === $number ? 0 : $this->pluralForm( $lang, $domain, $number ) ] ?? $forms[0];
		// Nor one sprintf() would throw on, stored before the write checked it: the original serves.
		return TextsAi::printfFits( $text, $msgid, $plural ) ? $text : null;
	}

	/**
	 * wp-admin is the administrator's unless a caller switched the language on purpose —
	 * Context::translating() without its «not the default language» term. A page's own
	 * admin-ajax call is the visitor's (Context::adminSide()).
	 */
	private function serving(): bool {
		return $this->context->switched() || ! $this->context->adminSide();
	}

	/**
	 * THE ONE QUERY: every correction served in $lang, gettext and group alike, read the
	 * first time one of them is printed in this request.
	 *
	 * @return array<string,array{text:string,order:?string}>
	 */
	private function texts( string $lang ): array {
		if ( isset( $this->loaded[ $lang ] ) ) {
			return $this->loaded[ $lang ];
		}
		// Claimed BEFORE the query: a database error prints through gettext, and a
		// correction of core's own domain must not load itself again from inside that.
		$this->loaded[ $lang ] = array();
		$hashes                = array();
		$contexts              = array();
		foreach ( $this->gettext as $domain => $by_context ) {
			foreach ( $by_context as $ctx => $texts ) {
				foreach ( $texts as $msgid => $langs ) {
					if ( ! empty( $langs[ $lang ] ) ) {
						$hashes[ $this->hasher->hash( (string) $msgid ) ] = true;
						$contexts[ TranslationMemory::gettextContext( (string) $domain, (string) $ctx ) ] = true;
					}
				}
			}
		}
		foreach ( $this->groups as $group => $texts ) {
			foreach ( $texts as $skeleton => $langs ) {
				if ( is_array( $langs ) && ! empty( $langs[ $lang ] ) ) {
					$hashes[ $this->hasher->hash( (string) $skeleton ) ] = true;
					$contexts[ TranslationMemory::groupContext( (string) $group ) ] = true;
				}
			}
		}
		return $this->loaded[ $lang ] = $this->tm->reader()->ownTexts( array_keys( $hashes ), $lang, array_keys( $contexts ) );
	}

	/**
	 * Which plural form serves $number: the domain's loaded `Plural-Forms` rule, else «one, or
	 * other». Memoized per language and domain, since a switch moves the locale and the file.
	 */
	private function pluralForm( string $lang, string $domain, int $number ): int {
		$key = $lang . '|' . $domain;
		if ( ! isset( $this->plurals[ $key ] ) ) {
			$this->plurals[ $key ] = false;
			if ( class_exists( '\WP_Translation_Controller' ) && class_exists( '\Plural_Forms' ) ) {
				$header = (string) ( \WP_Translation_Controller::get_instance()->get_headers( $domain )['Plural-Forms'] ?? '' );
				if ( 1 === preg_match( '/plural\s*=\s*([^;]+)/', $header, $m ) ) {
					try {
						$this->plurals[ $key ] = new \Plural_Forms( trim( $m[1] ) );
					} catch ( \Exception $e ) {
						$this->plurals[ $key ] = false;
					}
				}
			}
		}
		$rule = $this->plurals[ $key ];
		return false === $rule ? ( 1 === $number ? 0 : 1 ) : (int) $rule->get( $number );
	}
}
