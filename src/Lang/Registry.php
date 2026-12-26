<?php
/**
 * Self-managed, portable language registry (option-backed JSON). Single source of truth for routing, the TM's
 * language columns, hreflang and the switcher. No dependency on WPML or WP's installed-locale list.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Lang;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;

final class Registry {

	private const OPTION = Persisted::LANGUAGES;

	/** Site-wide switch: serve the DEFAULT language under its URL prefix too. */
	public const PREFIXED_OPTION = Persisted::DEFAULT_PREFIXED;

	/** Site-wide choice: which language hreflang's x-default points at. */
	public const XDEFAULT_OPTION = Persisted::XDEFAULT;

	/**
	 * The register a language may ask the AI for. '' = inherit the site-wide
	 * choice (AiSettings::formality()). The same three values that setting takes,
	 * so a language can only narrow the site's answer, never invent a fourth one.
	 */
	public const FORMALITIES = array( '', 'formal', 'informal' );

	/**
	 * The per-language tone is ONE short line («short sentences, no exclamation
	 * marks»), not a second site brief: it is appended to the prompt of every
	 * batch for that language, so a paragraph here would be paid for on every
	 * call. Characters, multibyte-safe.
	 */
	public const TONE_MAX = 240;

	/** ISO 3166-1 alpha-2, the 249 assigned codes run together (tzdata's iso3166.tab): `UK`, `EU` are not. */
	private const REGIONS = 'ADAEAFAGAIALAMAOAQARASATAUAWAXAZBABBBDBEBFBGBHBIBJBLBMBNBOBQBRBSBTBVBWBYBZCACCCDCFCGCHCICKCLCMCNCOCRCUCVCWCXCYCZDEDJDKDMDODZECEEEGEHERESETFIFJFKFMFOFRGAGBGDGEGFGGGHGIGLGMGNGPGQGRGSGTGUGWGYHKHMHNHRHTHUIDIEILIMINIOIQIRISITJEJMJOJPKEKGKHKIKMKNKPKRKWKYKZLALBLCLILKLRLSLTLULVLYMAMCMDMEMFMGMHMKMLMMMNMOMPMQMRMSMTMUMVMWMXMYMZNANCNENFNGNINLNONPNRNUNZOMPAPEPFPGPHPKPLPMPNPRPSPTPWPYQARERORSRURWSASBSCSDSESGSHSISJSKSLSMSNSOSRSSSTSVSXSYSZTCTDTFTGTHTJTKTLTMTNTOTRTTTVTWTZUAUGUMUSUYUZVAVCVEVGVIVNVUWFWSYEYTZAZMZW';

	/** @var array<int,array<string,mixed>>|null Decoded + sorted languages, memoized for the request. */
	private ?array $sorted = null;

	/** @var array<string,array<string,mixed>>|null */
	private ?array $by_code = null;
	/** @var array<int,array<string,mixed>>|null */
	private ?array $enabled_memo = null;
	/** @var array<int,array<string,mixed>>|null */
	private ?array $live_memo = null;
	/** @var array<string,mixed>|null */
	private ?array $default_memo = null;
	private static mixed $fb_raw = null;
	private static ?int $fb_bid  = null;
	private static bool $fb_any  = false;
	/** @var array<string,list<string>> */
	private static array $fb_map = array();

	/** @param array<string,mixed> $row */
	private static function str( array $row, string $key, string $default = '' ): string {
		return isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) ? (string) $row[ $key ] : $default;
	}

	/** @var array<string,list<string>>|null hreflangs(), memoized with $sorted. */
	private ?array $hreflangs = null;

	/** Blog ID whose `$sorted` / `$hreflangs` memos are currently held. */
	private ?int $blog_id = null;

	private static function blogId(): int {
		return function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function all(): array {
		$bid = self::blogId();
		if ( null !== $this->sorted && $this->blog_id === $bid ) {
			return $this->sorted;
		}
		if ( $this->blog_id !== $bid ) {
			$this->hreflangs    = null;
			$this->by_code      = null;
			$this->enabled_memo = null;
			$this->live_memo    = null;
			$this->default_memo = null;
			$this->blog_id      = $bid;
		}
		$value = get_option( self::OPTION );
		if ( ! is_array( $value ) ) {
			return $this->sorted = array();
		}
		// A ROW THAT IS NOT A LANGUAGE IS NOT READ AS ONE. Every consumer types its
		// argument as an array, so one scalar entry (a hand-edited option, a botched import)
		// would be a TypeError on every request, wp-admin included — the plugin could not
		// even be deactivated. A row without a code names no language either.
		$value = array_values(
			array_filter(
				$value,
				static fn( $lang ) => is_array( $lang ) && is_scalar( $lang['code'] ?? null ) && '' !== (string) $lang['code']
			)
		);
		usort( $value, static fn( $a, $b ) => ( (int) ( $a['order'] ?? 0 ) ) <=> ( (int) ( $b['order'] ?? 0 ) ) );
		return $this->sorted = $value;
	}

	/**
	 * Read the languages again on the next call: for a writer that put the option back by
	 * itself instead of through save() (the WPML import's undo) and then rebuilds routes in
	 * the same process — with the stale memo it would write routes for removed languages.
	 */
	public function forget(): void {
		$this->sorted       = null;
		$this->by_code      = null;
		$this->enabled_memo = null;
		$this->live_memo    = null;
		$this->default_memo = null;
		$this->hreflangs    = null;
		$this->blog_id      = null;
		self::$fb_bid       = null;
		self::$fb_raw       = null;
		self::$fb_any       = false;
		self::$fb_map       = array();
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function enabled(): array {
		$all = $this->all();
		return $this->enabled_memo ??= array_values( array_filter( $all, static fn( $l ) => ! empty( $l['enabled'] ) ) );
	}

	/**
	 * The languages the public sees — enabled and live (the default always), in order.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function live(): array {
		$enabled = $this->enabled();
		return $this->live_memo ??= array_values( array_filter( $enabled, static fn( array $l ): bool => ! empty( $l['default'] ) || ! empty( $l['live'] ) ) );
	}

	/**
	 * THE hreflang code of a language on this site: its alternates, the sitemap,
	 * the switcher's hreflang/lang and its pages' <html lang> all say it.
	 *
	 * @param array<string,mixed> $lang a registry language entry
	 */
	public function hreflang( array $lang ): string {
		return $this->hreflangTags( $lang )[0];
	}

	/**
	 * Every code a URL in this language is announced under: hreflang(), and the short
	 * catch-all when this variant carries it (`es-ES` + `es`, the same URL).
	 *
	 * @param array<string,mixed> $lang a registry language entry
	 * @return list<string>
	 */
	public function hreflangTags( array $lang ): array {
		return $this->hreflangs()[ self::str( $lang, 'code' ) ] ?? array( self::tagOf( $lang, false ) );
	}

	/**
	 * Every language's codes, code => tags (Google's rule): the short ISO 639-1 code; when
	 * LIVE languages share one, each carries its region and one keeps the short code as
	 * catch-all (own short code, else the default, else first live by `live_since`). Chinese
	 * always keeps its region. Going live only ADDS codes. No query.
	 *
	 * @return array<string,list<string>>
	 */
	private function hreflangs(): array {
		$live_codes = array_map( static fn( array $l ): string => self::str( $l, 'code' ), $this->live() );
		return $this->hreflangs ??= self::hreflangsOf( $this->all(), $live_codes, self::str( $this->default(), 'code' ) );
	}

	/** Would the rule leave $tag, as $code's own code, unprinted — because another live language is announced under it? */
	public function hreflangTaken( string $code, string $tag ): bool {
		return ! in_array( self::sanitizeHreflang( $tag ), $this->hreflangsWith( $code, $tag )[ $code ] ?? array(), true );
	}

	/**
	 * hreflangs() as they would be with $tag as $code's own code.
	 *
	 * @return array<string,list<string>>
	 */
	private function hreflangsWith( string $code, string $tag ): array {
		$rows = $this->all();
		foreach ( $rows as &$row ) {
			if ( self::str( $row, 'code' ) === $code ) {
				$row['hreflang'] = $tag;
			}
		}
		unset( $row );
		$live_codes = array_map( static fn( array $l ): string => self::str( $l, 'code' ), $this->live() );
		return self::hreflangsOf( $rows, $live_codes, self::str( $this->default(), 'code' ) );
	}

	/**
	 * hreflangs() for these rows, $live the codes the public sees. Pure.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param list<string>                   $live
	 * @return array<string,list<string>>
	 */
	private static function hreflangsOf( array $rows, array $live, string $default ): array {
		$groups = array();
		$since  = array();
		foreach ( $rows as $lang ) {
			$lcode = self::str( $lang, 'code' );
			if ( in_array( $lcode, $live, true ) ) {
				$groups[ self::tagOf( $lang, false, false ) ][] = $lcode;
				$since[ $lcode ]                                 = is_numeric( $lang['live_since'] ?? null ) ? (int) $lang['live_since'] : 0;
			}
		}
		$auto = array();
		$own  = array();
		foreach ( $rows as $lang ) {
			$code          = self::str( $lang, 'code' );
			$auto[ $code ] = self::tagOf( $lang, array() !== array_diff( $groups[ self::tagOf( $lang, false, false ) ] ?? array(), array( $code ) ) );
			$own[ $code ]  = self::sanitizeHreflang( self::str( $lang, 'hreflang' ) );
		}
		$catch_all = array();
		foreach ( $groups as $language => $codes ) {
			if ( count( $codes ) < 2 || 'zh' === $language || array() !== array_intersect( $codes, array_keys( $auto, $language, true ) ) ) {
				continue; // alone, Chinese, or a variant with no region to tell it apart says it already (es_419)
			}
			// The variant whose own code is the short one carries it, keeping its region; else the
			// default; else the one live first.
			$holder = in_array( $default, $codes, true ) ? $default : array_reduce( $codes, static fn( string $a, string $b ): string => $since[ $b ] < $since[ $a ] ? $b : $a, $codes[0] );
			foreach ( array_reverse( $codes ) as $code ) {
				if ( $own[ $code ] === $language ) {
					$holder       = $code;
					$own[ $code ] = '';
				}
			}
			$catch_all[ $holder ] = $language;
		}
		$map = array();
		foreach ( $auto as $code => $tag ) {
			$map[ $code ] = array_merge( array( $tag ), (array) ( $catch_all[ $code ] ?? array() ) );
		}
		// A row's own code, unless another live language is announced under it: a cluster with
		// two `en-GB` is broken, whoever wrote the override and whenever the other went live.
		foreach ( array_filter( $own ) as $code => $tag ) {
			$others = array_diff_key( array_intersect_key( $map, array_flip( $live ) ), array( $code => true ) );
			if ( ! in_array( $tag, array_merge( array(), ...array_values( $others ) ), true ) ) {
				$map[ $code ][0] = $tag;
			}
		}
		return $map;
	}

	/**
	 * A row's automatic code, from its locale (else its code): the language, plus a
	 * two-letter region — never a variant (`formal`, `ao90`) nor `419` — when $region,
	 * and for Chinese unless $chinese is false (the bare language variants group by).
	 *
	 * @param array<string,mixed> $lang
	 */
	private static function tagOf( array $lang, bool $region, bool $chinese = true ): string {
		$loc      = self::str( $lang, 'locale' );
		$parts    = preg_split( '/[_-]/', '' !== $loc ? $loc : self::str( $lang, 'code' ) ) ?: array( '' );
		$language = strtolower( (string) $parts[0] );
		if ( $region || ( $chinese && 'zh' === $language ) ) {
			foreach ( array_slice( $parts, 1 ) as $part ) {
				if ( 1 === preg_match( '/^[A-Za-z]{2}$/', (string) $part ) ) {
					return $language . '-' . strtoupper( (string) $part );
				}
			}
		}
		return $language;
	}

	/**
	 * An hreflang code as Google takes it — `ll`, `ll-RR`, `ll-Ssss`, `ll-Ssss-RR`: ISO 639-1,
	 * ISO 3166-1 alpha-2 (REGIONS) — with its case normalized (`EN_gb` → `en-GB`); '' for
	 * anything else (`x-default`, `es-419`, `en-UK`, `eng`).
	 */
	public static function sanitizeHreflang( string $tag ): string {
		if ( 1 !== preg_match( '/^([a-z]{2})(?:-([a-z]{4}))?(?:-([a-z]{2}))?$/i', str_replace( '_', '-', trim( $tag ) ), $m ) ) {
			return '';
		}
		$region = strtoupper( $m[3] ?? '' );
		if ( '' !== $region && ! in_array( $region, str_split( self::REGIONS, 2 ), true ) ) {
			return '';
		}
		return strtolower( $m[1] ) . ( '' !== ( $m[2] ?? '' ) ? '-' . ucfirst( strtolower( $m[2] ) ) : '' ) . ( '' !== $region ? '-' . $region : '' );
	}

	/**
	 * Whether $code is a known, enabled language. The canonical check for
	 * validating a `lang` param at the REST boundary, so an unknown code is
	 * rejected before any TM row can be written keyed by it.
	 */
	public function isEnabled( string $code ): bool {
		if ( '' === $code ) {
			return false;
		}
		foreach ( $this->enabled() as $lang ) {
			if ( self::str( $lang, 'code' ) === $code ) {
				return true;
			}
		}
		return false;
	}

	/** Sanitize a language CODE while PRESERVING case. */
	public static function sanitizeCode( string $code ): string {
		return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $code );
	}

	/** Whether $code is a CONFIGURED language (enabled or not). */
	public function isKnown( string $code ): bool {
		if ( '' === $code ) {
			return false;
		}
		foreach ( $this->all() as $lang ) {
			if ( self::str( $lang, 'code' ) === $code ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function default(): array {
		$all = $this->all();
		if ( null !== $this->default_memo ) {
			return $this->default_memo;
		}
		foreach ( $all as $lang ) {
			if ( ! empty( $lang['default'] ) ) {
				return $this->default_memo = $lang;
			}
		}
		$first = $all[0] ?? null;
		if ( $first ) {
			return $this->default_memo = $first;
		}

		// Last-resort synthetic default from the site locale — read RAW, never through
		// get_locale(): the router answers the `locale` filter by asking this very method,
		// so with no languages stored the two would recurse until the worker dies.
		$locale = self::siteLocale();
		$code   = substr( $locale, 0, 2 );
		return array(
			'code'    => $code,
			'locale'  => $locale,
			'prefix'  => $code,
			'rtl'     => false,
			'enabled' => true,
			'default' => true,
		);
	}

	/**
	 * The site's locale as core's get_locale() resolves it, WITHOUT the `locale` filter:
	 * the `$locale` global when set, else the same precedence (a STORED option wins even
	 * when '', the network option only when the site has none, then en_US).
	 */
	private static function siteLocale(): string {
		if ( isset( $GLOBALS['locale'] ) && is_string( $GLOBALS['locale'] ) && '' !== $GLOBALS['locale'] ) {
			return $GLOBALS['locale'];
		}
		$locale = '';
		if ( isset( $GLOBALS['wp_local_package'] ) && is_string( $GLOBALS['wp_local_package'] ) ) {
			$locale = $GLOBALS['wp_local_package'];
		}
		if ( defined( 'WPLANG' ) ) {
			$locale = (string) WPLANG;
		}
		$stored = get_option( 'WPLANG' );
		if ( false === $stored && is_multisite() ) {
			$stored = get_site_option( 'WPLANG' );
		}
		if ( false !== $stored && is_scalar( $stored ) ) {
			$locale = (string) $stored;
		}
		return '' !== $locale ? $locale : 'en_US';
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function get( string $code ): ?array {
		$all = $this->all();
		if ( null === $this->by_code ) {
			$map = array();
			foreach ( $all as $lang ) {
				$c = self::str( $lang, 'code' );
				if ( '' !== $c && ! isset( $map[ $c ] ) ) {
					$map[ $c ] = $lang;
				}
			}
			$this->by_code = $map;
		}
		return $this->by_code[ $code ] ?? null;
	}

	/** Whether a language is publicly live. */
	public function isLive( string $code ): bool {
		$lang = $this->get( $code );
		if ( null === $lang ) {
			return false;
		}
		if ( ! empty( $lang['default'] ) ) {
			return true;
		}
		return ! empty( $lang['enabled'] ) && ! empty( $lang['live'] );
	}

	/**
	 * Whether the DEFAULT language is served under its URL prefix (WPML's "directory for default language"
	 * parity). OFF by default: the source language lives at the site root.
	 */
	public function defaultPrefixed(): bool {
		return (bool) get_option( self::PREFIXED_OPTION );
	}

	/** Flip the prefixed-default switch. Purge/rebuild side effects live in Settings. */
	public function setDefaultPrefixed( bool $on ): void {
		update_option( self::PREFIXED_OPTION, $on ? 1 : 0 );
	}

	/**
	 * Whether this language serves at the BARE URL (the default, not prefixed): a bare language keeps WP's native
	 * permalink, every other re-bases under its prefix.
	 *
	 * @param array<string,mixed> $lang a registry language entry
	 */
	public function servesBare( array $lang ): bool {
		return ( self::str( $lang, 'code' ) === self::str( $this->default(), 'code' )
				|| ! empty( $lang['default'] ) )
			&& ! $this->defaultPrefixed();
	}

	/**
	 * Which language `hreflang="x-default"` points at: `''` (the default), `'none'`, or an
	 * enabled code. A stored code since removed or disabled reads as `''` without rewriting
	 * the option, so re-enabling the language restores the admin's choice.
	 */
	public function xDefault(): string {
		$raw    = get_option( self::XDEFAULT_OPTION, '' );
		$choice = is_scalar( $raw ) ? (string) $raw : '';
		if ( '' === $choice || 'none' === $choice ) {
			return $choice;
		}
		return $this->isEnabled( $choice ) ? $choice : '';
	}

	/**
	 * The language x-default points at for output, or null when the admin chose none. An offline choice falls back
	 * to the default (x-default must never redirect).
	 *
	 * @return array<string,mixed>|null
	 */
	public function xDefaultLang(): ?array {
		$choice = $this->xDefault();
		if ( 'none' === $choice ) {
			return null;
		}
		if ( '' !== $choice && $this->isLive( $choice ) ) {
			$lang = $this->get( $choice );
			if ( $lang ) {
				return $lang;
			}
		}
		return $this->default();
	}

	/** Store the x-default choice. Anything but '' / 'none' / an enabled code → ''. */
	public function setXDefault( string $choice ): void {
		if ( '' !== $choice && 'none' !== $choice && ! $this->isEnabled( $choice ) ) {
			$choice = '';
		}
		update_option( self::XDEFAULT_OPTION, $choice );
	}

	/**
	 * Flip a single language's `live` flag (the per-language go-live / take-offline
	 * switch). Read-modify-writes just that entry so a concurrent prefix/order save
	 * cannot clobber it.
	 */
	public function setLive( string $code, bool $live ): void {
		$this->setOwn( $code, array( 'live' => $live ) );
	}

	/**
	 * Store one language's own hreflang code — '' for the automatic one (hreflangs()).
	 * Saved sanitized; Admin\Settings refuses a code another language already carries.
	 */
	public function setHreflang( string $code, string $tag ): void {
		$tag = self::sanitizeHreflang( $tag );
		// The code the rule gives already is none of its own: stored, it would stay when the rule moves on.
		$this->setOwn( $code, array( 'hreflang' => $tag === ( $this->hreflangsWith( $code, '' )[ $code ][0] ?? '' ) ? '' : $tag ) );
	}

	/** Store one language's fallback language code ('' = site source). */
	public function setFallback( string $code, string $fallback ): void {
		$this->setOwn( $code, array( 'fallback' => $fallback ) );
	}

	/** Immediate stored enabled fallback for $code, or '' (source). */
	public function fallbackOf( string $code ): string {
		return self::chainFrom( $this->all(), $code, false )[0] ?? '';
	}

	/**
	 * Active (live, acyclic) fallback chain for $code. Zero DB queries; [] when unused.
	 *
	 * @return list<string>
	 */
	public static function fallbacksFor( string $code ): array {
		if ( '' === $code || ! function_exists( 'get_option' ) ) {
			return array();
		}
		$bid = self::blogId();
		$raw = null;
		$all = function_exists( 'wp_load_alloptions' )
			&& empty( $GLOBALS['wp_filter'][ 'pre_option_' . self::OPTION ] )
			&& empty( $GLOBALS['wp_filter'][ 'option_' . self::OPTION ] )
			? wp_load_alloptions()
			: array();
		$from_all = array_key_exists( self::OPTION, $all );
		$snap     = $from_all ? $all[ self::OPTION ] : get_option( self::OPTION );
		if ( self::$fb_bid !== $bid || self::$fb_raw !== $snap ) {
			$raw = $from_all ? maybe_unserialize( $snap ) : $snap;
			self::cacheFallbacks( $bid, $snap, is_array( $raw ) ? $raw : array() );
		}
		return self::$fb_any ? ( self::$fb_map[ $code ] ?? array() ) : array();
	}

	/** @param array<int,mixed> $rows */
	private static function cacheFallbacks( int $bid, mixed $snap, array $rows ): void {
		self::$fb_bid = $bid;
		self::$fb_raw = $snap;
		self::$fb_any = false;
		self::$fb_map = array();
		$codes        = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && is_scalar( $row['code'] ?? null ) && '' !== (string) $row['code'] ) {
				$codes[]      = (string) $row['code'];
				self::$fb_any = self::$fb_any || '' !== (string) ( $row['fallback'] ?? '' );
			}
		}
		if ( self::$fb_any ) {
			foreach ( $codes as $c ) {
				$chain = self::chainFrom( $rows, $c, true );
				if ( array() !== $chain ) {
					self::$fb_map[ $c ] = $chain;
				}
			}
		}
	}

	/** Whether pointing $code's fallback at $target would form a cycle. */
	public function wouldCycle( string $code, string $target ): bool {
		return '' !== $target && ( $target === $code || in_array( $code, self::chainFrom( $this->all(), $target, false, false ), true ) );
	}

	/** Whether any configured language depends on $code in its fallback chain. */
	public function hasFallbackOn( string $code ): bool {
		$all = $this->all();
		foreach ( $all as $lang ) {
			if ( in_array( $code, self::chainFrom( $all, self::str( $lang, 'code' ), false ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Acyclic fallback chain for $code (nearest first). $live_only: only live languages serve publicly.
	 *
	 * @param array<int,mixed> $rows
	 * @return list<string>
	 */
	private static function chainFrom( array $rows, string $code, bool $live_only, bool $enabled_only = true ): array {
		$by      = array();
		$default = '';
		$any     = false;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_scalar( $row['code'] ?? null ) || '' === (string) $row['code'] ) {
				continue;
			}
			$c        = (string) $row['code'];
			$by[ $c ] = $row;
			if ( ! empty( $row['default'] ) && '' === $default ) {
				$default = $c;
			}
			if ( '' !== (string) ( $row['fallback'] ?? '' ) ) {
				$any = true;
			}
		}
		if ( ! $any || ! isset( $by[ $code ] ) || $code === $default ) {
			return array();
		}
		$chain = array();
		$seen  = array( $code => true, $default => true );
		for ( $cur = $code; '' !== ( $next = (string) ( $by[ $cur ]['fallback'] ?? '' ) ); $cur = $next ) {
			if ( isset( $seen[ $next ] ) || ! isset( $by[ $next ] ) || ( $enabled_only && empty( $by[ $next ]['enabled'] ) ) ) {
				break;
			}
			$seen[ $next ] = true;
			if ( ! $live_only || ! empty( $by[ $next ]['live'] ) ) {
				$chain[] = $next;
			}
		}
		return $chain;
	}

	/**
	 * ONE row's own fields, through update(). Unknown code = nothing written.
	 *
	 * @param array<string,mixed> $fields
	 */
	private function setOwn( string $code, array $fields ): void {
		$this->update(
			static function ( array $langs ) use ( $code, $fields ): ?array {
				foreach ( $langs as $i => $lang ) {
					if ( ( $lang['code'] ?? null ) === $code ) {
						$langs[ $i ] = array_merge( $lang, $fields );
						return $langs;
					}
				}
				return null;
			}
		);
	}

	/**
	 * Edit the languages AS THEY ARE NOW and save them, under a lock: $edit gets the rows read again past this
	 * process's copy and returns them changed, or null to write nothing.
	 *
	 * @param callable(array<int,array<string,mixed>>):(array<int,array<string,mixed>>|null) $edit
	 */
	public function update( callable $edit ): bool {
		$wrote = false;
		$run   = function () use ( $edit, &$wrote ): void {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( self::OPTION, 'options' );
			$this->forget();
			$langs = $edit( $this->all() );
			if ( null !== $langs ) {
				$this->save( $langs );
				$wrote = true;
			}
		};
		Lock::around( 'zl_languages_', $run );
		return $wrote;
	}

	/**
	 * A language row's own register, validated on READ like xDefault(): the row is a JSON option anyone can
	 * hand-edit, and whatever is stored there ends up in a prompt. '' means «inherit the site-wide formality».
	 *
	 * @param array<string,mixed> $lang a registry language entry
	 */
	public static function formalityOf( array $lang ): string {
		return self::sanitizeFormality( self::str( $lang, 'formality' ) );
	}

	/**
	 * A language row's own tone line, or '' when it has none. Same read-side
	 * validation as formalityOf(), for the same reason.
	 *
	 * @param array<string,mixed> $lang a registry language entry
	 */
	public static function toneOf( array $lang ): string {
		return self::sanitizeTone( self::str( $lang, 'tone' ) );
	}

	/** Coerce to one of FORMALITIES; anything else is the inherit value. */
	public static function sanitizeFormality( string $formality ): string {
		return in_array( $formality, self::FORMALITIES, true ) ? $formality : '';
	}

	/**
	 * One line of plain text, capped at TONE_MAX. sanitize_text_field() strips
	 * the tags; the whitespace fold is spelled here as well so a pasted paragraph
	 * lands as ONE line whatever the sanitizer does with line breaks — the tone
	 * is a sentence, and a prompt line is where it goes.
	 */
	public static function sanitizeTone( string $tone ): string {
		$one_line = trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( $tone ) ) );
		return mb_substr( $one_line, 0, self::TONE_MAX );
	}

	/** Store one language's formality + tone — the panel's per-language brief. */
	public function setBrief( string $code, string $formality, string $tone ): void {
		$this->setOwn(
			$code,
			array(
				'formality' => self::sanitizeFormality( $formality ),
				'tone'      => self::sanitizeTone( $tone ),
			)
		);
	}

	/**
	 * Patch formality and/or tone for one or more target languages under one lock and one save.
	 *
	 * @param array<string,array{formality?:string,tone?:string}> $patches
	 * @return array{ok:bool,changed?:array<string,array{formality?:array{from:string,to:string},tone?:array{from:string,to:string}}>,refused?:list<array{path:string,code:string,message:string}>}
	 */
	public function patchBriefs( array $patches, bool $dry_run = false ): array {
		if ( array() === $patches ) {
			return array( 'ok' => true, 'changed' => array() );
		}
		if ( $dry_run ) {
			$langs = $this->all();
			return self::applyBriefPatches( $langs, $patches );
		}
		/** @var array{ok:bool,changed?:array<string,array{formality?:array{from:string,to:string},tone?:array{from:string,to:string}}>,refused?:list<array{path:string,code:string,message:string}>} $result */
		$result = array( 'ok' => true, 'changed' => array() );
		$this->update(
			static function ( array $langs ) use ( $patches, &$result ): ?array {
				$result = self::applyBriefPatches( $langs, $patches );
				if ( ! $result['ok'] || array() === ( $result['changed'] ?? array() ) ) {
					return null;
				}
				return $langs;
			}
		);
		return $result;
	}

	/**
	 * Validate all brief patches and apply them to $langs only when every entry passes.
	 *
	 * @param array<int,array<string,mixed>> $langs
	 * @param array<string,mixed>            $patches
	 * @return array{ok:bool,changed?:array<string,array{formality?:array{from:string,to:string},tone?:array{from:string,to:string}}>,refused?:list<array{path:string,code:string,message:string}>}
	 */
	private static function applyBriefPatches( array &$langs, array $patches ): array {
		$by_code      = array();
		$default_code = '';
		foreach ( $langs as $i => $row ) {
			$c             = self::str( $row, 'code' );
			$by_code[ $c ] = $i;
			if ( '' === $default_code && ! empty( $row['default'] ) ) {
				$default_code = $c;
			}
		}
		if ( '' === $default_code && isset( $langs[0] ) ) {
			$default_code = self::str( $langs[0], 'code' );
		}

		$refused = array();
		foreach ( $patches as $raw_code => $patch ) {
			$code = (string) $raw_code;
			if ( ! isset( $by_code[ $code ] ) ) {
				$refused[] = array( 'path' => "languages.{$code}", 'code' => 'unknown_language', 'message' => __( 'Unknown language.', 'zero-lingua' ) );
				continue;
			}
			if ( $code === $default_code ) {
				$refused[] = array( 'path' => "languages.{$code}", 'code' => 'source_language_not_allowed', 'message' => __( 'The source language cannot have a translation brief.', 'zero-lingua' ) );
				continue;
			}
			if ( ! is_array( $patch ) ) {
				$refused[] = array( 'path' => "languages.{$code}", 'code' => 'invalid_value', 'message' => __( 'Language brief patch must be an object.', 'zero-lingua' ) );
				continue;
			}
			foreach ( array_keys( $patch ) as $field ) {
				if ( ! in_array( $field, array( 'formality', 'tone' ), true ) ) {
					$refused[] = array( 'path' => "languages.{$code}.{$field}", 'code' => 'invalid_value', 'message' => __( 'Only formality and tone can be patched on a language.', 'zero-lingua' ) );
				}
			}
			if ( array_key_exists( 'formality', $patch ) && ( ! is_string( $patch['formality'] ) || ! in_array( $patch['formality'], self::FORMALITIES, true ) ) ) {
				$refused[] = array( 'path' => "languages.{$code}.formality", 'code' => 'invalid_value', 'message' => __( 'Formality must be empty, formal, or informal.', 'zero-lingua' ) );
			}
			if ( array_key_exists( 'tone', $patch ) ) {
				$tone_err = self::validateTone( $patch['tone'] );
				if ( null !== $tone_err ) {
					$refused[] = array( 'path' => "languages.{$code}.tone", 'code' => 'invalid_value', 'message' => $tone_err );
				}
			}
		}
		if ( array() !== $refused ) {
			return array( 'ok' => false, 'refused' => $refused );
		}

		$changed = array();
		foreach ( $patches as $raw_code => $patch ) {
			$code = (string) $raw_code;
			$i    = $by_code[ $code ];
			$diff = array();
			if ( is_array( $patch ) && array_key_exists( 'formality', $patch ) ) {
				$from = self::formalityOf( $langs[ $i ] );
				$to   = (string) $patch['formality'];
				if ( $from !== $to ) {
					$langs[ $i ]['formality'] = $to;
					$diff['formality']        = array( 'from' => $from, 'to' => $to );
				}
			}
			if ( is_array( $patch ) && array_key_exists( 'tone', $patch ) ) {
				$from = self::toneOf( $langs[ $i ] );
				$to   = self::sanitizeTone( (string) $patch['tone'] );
				if ( $from !== $to ) {
					$langs[ $i ]['tone'] = $to;
					$diff['tone']        = array( 'from' => $from, 'to' => $to );
				}
			}
			if ( array() !== $diff ) {
				$changed[ $code ] = $diff;
			}
		}
		return array( 'ok' => true, 'changed' => $changed );
	}

	/** Validate a per-language tone line without truncating or stripping HTML silently. */
	private static function validateTone( mixed $tone ): ?string {
		if ( ! is_string( $tone ) ) {
			return __( 'Language tone must be a string.', 'zero-lingua' );
		}
		if ( 1 === preg_match( '/<\/?[a-z][^>]*>/i', $tone ) ) {
			return __( 'Language tone cannot contain HTML tags.', 'zero-lingua' );
		}
		if ( 1 === preg_match( '/[\r\n]/', $tone ) ) {
			return __( 'Language tone must be a single line.', 'zero-lingua' );
		}
		if ( mb_strlen( $tone ) > self::TONE_MAX ) {
			/* translators: %d: maximum character length for language tone */
			return sprintf( __( 'Language tone cannot exceed %d characters.', 'zero-lingua' ), self::TONE_MAX );
		}
		return null;
	}

	/**
	 * Fold a file's per-language briefs in as a UNION, field by field (as Glossary::merge()): what the site lacks
	 * is taken, what it has is kept, so re-importing an export is a no-op.
	 *
	 * @param array<string,mixed> $briefs code => { formality?, tone? }
	 * @return int rows the file changed
	 */
	public function mergeBriefs( array $briefs ): int {
		$changed = 0;
		$this->update(
			static function ( array $langs ) use ( $briefs, &$changed ): ?array {
				return self::withBriefs( $langs, $briefs, $changed );
			}
		);
		return $changed;
	}

	/**
	 * mergeBriefs()'s edit: $langs with the briefs filled in, or null when none changed.
	 *
	 * @param array<int,array<string,mixed>> $langs
	 * @param array<string,mixed>            $briefs
	 * @return array<int,array<string,mixed>>|null
	 */
	private static function withBriefs( array $langs, array $briefs, int &$changed ): ?array {
		foreach ( $langs as &$lang ) {
			$brief = $briefs[ self::str( $lang, 'code' ) ] ?? null;
			if ( ! is_array( $brief ) ) {
				continue;
			}
			$formality = self::sanitizeFormality( (string) ( $brief['formality'] ?? '' ) );
			$tone      = self::sanitizeTone( (string) ( $brief['tone'] ?? '' ) );
			$touched   = false;
			if ( '' !== $formality && '' === self::formalityOf( $lang ) ) {
				$lang['formality'] = $formality;
				$touched           = true;
			}
			if ( '' !== $tone && '' === self::toneOf( $lang ) ) {
				$lang['tone'] = $tone;
				$touched      = true;
			}
			if ( $touched ) {
				++$changed;
			}
		}
		unset( $lang );
		return $changed > 0 ? $langs : null;
	}

	/**
	 * A language row's canonical URL prefix: the stored prefix, else the code.
	 *
	 * @param array<string,mixed> $lang
	 */
	public static function prefixOf( array $lang ): string {
		$raw = isset( $lang['prefix'] ) && is_scalar( $lang['prefix'] ) ? (string) $lang['prefix'] : self::str( $lang, 'code' );
		return trim( $raw, '/' );
	}

	/**
	 * Resolve a URL prefix segment to a language entry.
	 *
	 * @return array<string,mixed>|null
	 */
	public function byPrefix( string $prefix ): ?array {
		$prefix = trim( $prefix, '/' );
		if ( '' === $prefix ) {
			return null;
		}
		// Exact first, so a site that deliberately runs two prefixes differing only
		// in case still resolves each to itself.
		foreach ( $this->all() as $lang ) {
			if ( self::prefixOf( $lang ) === $prefix ) {
				return $lang;
			}
		}
		// Then case-insensitively: a typed `/ES/about/` must not quietly serve the SOURCE
		// under a URL that looks translated. Router::detect() answers in the right language
		// and sends the visitor on to the canonical lower-case URL.
		foreach ( $this->all() as $lang ) {
			if ( 0 === strcasecmp( self::prefixOf( $lang ), $prefix ) ) {
				return $lang;
			}
		}
		return null;
	}

	/**
	 * @param array<int,array<string,mixed>> $languages
	 */
	public function save( array $languages ): void {
		$languages = array_values( $languages );
		// Invariant: a non-empty registry ALWAYS has exactly one default, and the
		// default is enabled. Defends every writer (not just saveLanguages) against
		// persisting a registry with no default — which would make default() fall
		// back to the first target language and render its URLs as untranslated
		// source. If somehow more than one entry is flagged default, keep the first.
		if ( ! empty( $languages ) ) {
			$seen_default = false;
			foreach ( $languages as &$lang ) {
				if ( ! empty( $lang['default'] ) && ! $seen_default ) {
					$seen_default    = true;
					$lang['enabled'] = true;
				} else {
					$lang['default'] = false;
				}
			}
			unset( $lang );
			if ( ! $seen_default ) {
				$languages[0]['default'] = true;
				$languages[0]['enabled'] = true;
			}
		}
		// Normalize per-language fallback: never default, self, unknown or cyclic.
		$codes = array_fill_keys( array_filter( array_map( static fn( array $l ): string => self::str( $l, 'code' ), $languages ) ), true );
		$defs  = array_values( array_filter( $languages, static fn( array $l ): bool => ! empty( $l['default'] ) ) );
		$def   = isset( $defs[0] ) ? self::str( $defs[0], 'code' ) : '';
		foreach ( $languages as &$lang ) {
			$c  = self::str( $lang, 'code' );
			$fb = self::sanitizeCode( self::str( $lang, 'fallback' ) );
			if ( '' !== $fb ) {
				$lang['fallback'] = ( $c === $def || $fb === $c || $fb === $def || ! isset( $codes[ $fb ] ) || in_array( $c, self::chainFrom( $languages, $fb, false, false ), true ) ) ? '' : $fb;
			}
		}
		unset( $lang );
		// WHEN EACH LANGUAGE WENT PUBLIC, stamped in the one place every writer passes:
		// hreflangsOf() leaves a shared language's short catch-all with the variant live first.
		$was_live = array_column( $this->live(), 'code' );
		foreach ( $languages as &$lang ) {
			if ( ! empty( $lang['enabled'] ) && ( ! empty( $lang['default'] ) || ! empty( $lang['live'] ) ) && ! in_array( $lang['code'] ?? '', $was_live, true ) ) {
				$lang['live_since'] = time();
			}
		}
		unset( $lang );
		update_option( self::OPTION, $languages );
		$this->forget();

		/**
		 * The registry changed: the catch-all, fired where every writer passes. Admin\Settings fires more specific
		 * events too (only it knows which code was removed, which TermRoutesCollector needs to prune).
		 *
		 * @param string $code Language the caller changed, or '' for a bulk write.
		 * @param bool   $live Whether that language is now live (false when unknown).
		 */
		Hooks::action( 'zero_lingua/languages_changed', '', false );
	}
}
