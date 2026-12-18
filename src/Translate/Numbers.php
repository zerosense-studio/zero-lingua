<?php
/**
 * Numbers follow the language (L21156): a value with no letters (or one short unit after a space),
 * whose only run of digits is well formed in the source notation and carries a separator, is re-written
 * in the target notation (`10.000` → `10,000`); `2022`, dates, versions, ranges, IPv4 addresses (unless an
 * octet is `000`) and space-grouped phones are not. Serve-only, never invents grouping, its own table (not
 * the active locale, not `intl`); an unknown locale is untouched. Escape: `zero_lingua_localize_numbers`.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Core\Hooks;

final class Numbers {

	/** Emitted for every space-grouping locale: font-safe and never breaks a line. */
	private const NBSP = "\u{00A0}";

	/** Swiss grouping. The typographic apostrophe is emitted; the ASCII one is read. */
	private const APOSTROPHE = "\u{2019}";

	private const COMMA_POINT = array( ',', '.' );
	private const POINT_COMMA = array( '.', ',' );
	private const SPACE_COMMA = array( self::NBSP, ',' );
	private const APOS_POINT  = array( self::APOSTROPHE, '.' );

	/**
	 * One short unit after a figure (`h`, `kg`, `t/h`, `°C`, `Stk.`): at most five letters, `/`,
	 * `²`, `³` or dots, opening with a letter or `°`; shared by convert() and isFigureWithUnit().
	 * A combining mark rides on its letter («ชิ้น», «किलो», a decomposed «Stück»).
	 */
	private const UNIT = '[\p{L}°](?:\p{M}*[\p{L}\/²³.]){0,4}\p{M}*';

	/** A unit in Han, kana or Hangul — 个, 件, 公斤, 時間, 개: written against the figure, one or two characters. */
	private const CJK_UNIT = '[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]';

	/** The currencies written BEFORE a figure («CHF 49.–», «EUR 19,99»): a closed list, so «No. 5» or «Top 10» never pass for one. */
	private const CURRENCY_FIRST = '(?:CHF|S?Fr\.|EUR|USD|GBP)';

	/**
	 * Regional exceptions, consulted before the language row: `[group, decimal]`.
	 * A locale is normalised to `ll_RR` before lookup (see separators()).
	 *
	 * @var array<string,array{0:string,1:string}>
	 */
	private const BY_LOCALE = array(
		'de_CH'  => self::APOS_POINT,
		'de_LI'  => self::APOS_POINT,
		'it_CH'  => self::APOS_POINT,
		'fr_CH'  => array( self::NBSP, '.' ),
		'en_ZA'  => self::SPACE_COMMA,
		'pt_PT'  => self::SPACE_COMMA,
		'pt_AO'  => self::SPACE_COMMA,
		'pt_MZ'  => self::SPACE_COMMA,
		'es_MX'  => self::COMMA_POINT,
		'es_US'  => self::COMMA_POINT,
		'es_419' => self::COMMA_POINT,
		'es_DO'  => self::COMMA_POINT,
		'es_GT'  => self::COMMA_POINT,
		'es_HN'  => self::COMMA_POINT,
		'es_NI'  => self::COMMA_POINT,
		'es_PA'  => self::COMMA_POINT,
		'es_PR'  => self::COMMA_POINT,
		'es_SV'  => self::COMMA_POINT,
	);

	/**
	 * The language row: `[group, decimal]` for the language subtag.
	 *
	 * @var array<string,array{0:string,1:string}>
	 */
	private const BY_LANGUAGE = array(
		'en' => self::COMMA_POINT,
		'ja' => self::COMMA_POINT,
		'zh' => self::COMMA_POINT,
		'ko' => self::COMMA_POINT,
		'th' => self::COMMA_POINT,
		'he' => self::COMMA_POINT,
		'ms' => self::COMMA_POINT,
		'hi' => self::COMMA_POINT,
		'ga' => self::COMMA_POINT,
		'cy' => self::COMMA_POINT,
		'sw' => self::COMMA_POINT,
		'de' => self::POINT_COMMA,
		'es' => self::POINT_COMMA,
		'ca' => self::POINT_COMMA,
		'it' => self::POINT_COMMA,
		'nl' => self::POINT_COMMA,
		'pt' => self::POINT_COMMA,
		'da' => self::POINT_COMMA,
		'el' => self::POINT_COMMA,
		'tr' => self::POINT_COMMA,
		'id' => self::POINT_COMMA,
		'vi' => self::POINT_COMMA,
		'ro' => self::POINT_COMMA,
		'hr' => self::POINT_COMMA,
		'sl' => self::POINT_COMMA,
		'sr' => self::POINT_COMMA,
		'bs' => self::POINT_COMMA,
		'mk' => self::POINT_COMMA,
		'is' => self::POINT_COMMA,
		'eu' => self::POINT_COMMA,
		'gl' => self::POINT_COMMA,
		'lb' => self::POINT_COMMA,
		'fr' => self::SPACE_COMMA,
		'ru' => self::SPACE_COMMA,
		'pl' => self::SPACE_COMMA,
		'cs' => self::SPACE_COMMA,
		'sk' => self::SPACE_COMMA,
		'hu' => self::SPACE_COMMA,
		'uk' => self::SPACE_COMMA,
		'bg' => self::SPACE_COMMA,
		'sv' => self::SPACE_COMMA,
		'nb' => self::SPACE_COMMA,
		'nn' => self::SPACE_COMMA,
		'no' => self::SPACE_COMMA,
		'fi' => self::SPACE_COMMA,
		'lt' => self::SPACE_COMMA,
		'lv' => self::SPACE_COMMA,
		'et' => self::SPACE_COMMA,
		'af' => self::SPACE_COMMA,
		'be' => self::SPACE_COMMA,
		'kk' => self::SPACE_COMMA,
	);

	/**
	 * What is READ as a grouping character for a locale that emits the given one.
	 *
	 * @var array<string,string> emitted group char → character class (regex body)
	 */
	private const GROUP_READ = array(
		'.'              => '\.',
		','              => ',',
		self::NBSP       => '[\x{00A0}\x{202F} ]',
		self::APOSTROPHE => '[\x{2019}\']',
	);

	/** @var callable():string */
	private $source_locale;

	/** @var callable(string):string */
	private $locale_of;

	/**
	 * Every figure this class has written this request (digits and separators only). One instance
	 * per request, shared by the Resolver and TemplateNumbers. Read only through wrote().
	 *
	 * @var array<string,true>
	 */
	private array $emitted = array();

	/**
	 * Both callables rather than values, and both LAZY on purpose: this is built at
	 * the composition root, before the language registry has been read, and the
	 * registry is what knows the source language's locale and every target's.
	 * Resolver stays free of WordPress by construction — it is handed a function,
	 * not an option table.
	 *
	 * @param callable():string       $source_locale The locale content is WRITTEN in (the default language's).
	 * @param callable(string):string $locale_of     Language code → its locale ('' when unknown).
	 */
	public function __construct( callable $source_locale, callable $locale_of ) {
		$this->source_locale = $source_locale;
		$this->locale_of     = $locale_of;
	}

	/**
	 * $value re-written in $lang's notation, or null when there is nothing to say — it is not a bare figure, it
	 * carries no separator, either locale is unknown, or both notations agree.
	 */
	public function localize( string $value, string $lang ): ?string {
		$from = (string) ( $this->source_locale )();
		$to   = (string) ( $this->locale_of )( $lang );
		if ( '' === $from || '' === $to ) {
			return null;
		}
		$localized = self::convert( $value, $from, $to );
		if ( null === $localized ) {
			return null;
		}
		/**
		 * Whether a bare figure is served in the target language's notation.
		 *
		 * @since 0.6.2
		 * @param bool   $localize  Return false to keep the source figure as written.
		 * @param string $value     The value as the source holds it, e.g. "10.000+".
		 * @param string $localized The value in the target notation, e.g. "10,000+".
		 * @param string $lang      Target language code.
		 */
		if ( function_exists( 'apply_filters' ) && ! Hooks::filter( 'zero_lingua/localize_numbers', true, $value, $localized, $lang ) ) {
			return null;
		}
		$figure = self::figureOf( $localized );
		if ( null !== $figure ) {
			$this->emitted[ $figure ] = true;
		}
		return $localized;
	}

	/**
	 * Did this class write the figure inside $value earlier in this request? Asked only by TemplateNumbers, which
	 * gets finished text and would otherwise convert the field seam's output back.
	 */
	public function wrote( string $value ): bool {
		$figure = self::figureOf( $value );
		return null !== $figure && isset( $this->emitted[ $figure ] );
	}

	/**
	 * The first run of digits-and-separators in $value, or null (`3,074 h` → `3,074`).
	 * Notation-agnostic, since it reads values in both notations; anchored on a digit at both
	 * ends so a unit is never dragged in.
	 */
	private static function figureOf( string $value ): ?string {
		$sep = '.,\x{2019}\'\x{00A0}\x{202F} ';
		return 1 === preg_match( '/\d[' . $sep . '\d]*\d|\d/u', $value, $m ) ? $m[0] : null;
	}

	/**
	 * A figure with at most one short unit and no other word («126 Stk.», «-5,5 °C»): not counted as work owed
	 * (decision 17, `zl_strings.machine` = 2), still collected and sent to the AI.
	 */
	public static function isFigureWithUnit( string $skeleton ): bool {
		$text = (string) preg_replace( Hasher::TOKEN_RE, '', $skeleton );
		$text = trim( html_entity_decode( (string) preg_replace( '#</?[a-zA-Z][^>]*>#', '', $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$sp   = '[\s\x{00A0}\x{202F}]';
		$fig  = '[^\p{L}]*\d[^\p{L}]*';
		if ( 1 === preg_match( '/' . self::CJK_UNIT . '/u', $text ) ) {
			return 1 === preg_match( '/^' . $fig . self::CJK_UNIT . '{1,2}[^\p{L}\p{N}]*$/u', $text );
		}
		return 1 === preg_match( '/^(?:' . self::CURRENCY_FIRST . $sp . '*)?' . $fig . '(?:(?:(?<=' . $sp . ')(?<!\d\.' . $sp . ')|(?<=[^\p{L}\p{N}\s]\/))' . self::UNIT . '[^\p{L}\p{N}]*)?$/u', $text );
	}

	/**
	 * The pure step: $value in $from's notation → $to's, or null when the rule does
	 * not apply or nothing changes. See the class docblock for the rule.
	 */
	public static function convert( string $value, string $from, string $to ): ?string {
		$source = self::separators( $from );
		$target = self::separators( $to );
		if ( null === $source || null === $target ) {
			return null;
		}
		[ $group, $decimal ] = $source;
		$g = self::GROUP_READ[ $group ];
		$d = preg_quote( $decimal, '/' );

		// The whole value: a symbol-only lead, one figure with a required separator (lookarounds
		// keep it from being carved out of something longer), then a symbol-only trail with at
		// most one unit token set off by whitespace; nothing else may be a letter.
		$trail = '(?<trail>[^\p{L}\p{N}]*(?:(?<=[\s\x{00A0}\x{202F}])(?<unit>' . self::UNIT . ')[^\p{L}\p{N}]*)?)';
		$re = '/^(?<lead>[^\p{L}\p{N}]*?)'
			. '(?<![\p{N}.,\x{2019}\'])'
			. '(?<int>\d{1,3}(?:' . $g . '\d{3})+)(?:' . $d . '(?<dec>\d+))?'
			. '(?![\p{N}.,\x{2019}\'])'
			. $trail . '$/u';
		$re_plain = '/^(?<lead>[^\p{L}\p{N}]*?)'
			. '(?<![\p{N}.,\x{2019}\'])'
			. '(?<int>\d+)' . $d . '(?<dec>\d+)'
			. '(?![\p{N}.,\x{2019}\'])'
			. $trail . '$/u';

		if ( preg_match( $re, $value, $m ) ) {
			if ( '' === ( $m['dec'] ?? '' ) && ( '.' === $group ? self::isIpv4( $m['int'] ) : ( self::NBSP === $group && self::isPhone( $m['lead'], $m['int'], $g ) ) ) ) {
				return null;
			}
			$digits  = (string) preg_replace( '/' . $g . '/u', '', $m['int'] );
			$grouped = true;
		} elseif ( preg_match( $re_plain, $value, $m ) ) {
			$digits  = $m['int'];
			$grouped = false;
		} else {
			return null;
		}

		[ $to_group, $to_decimal ] = $target;
		$integer = $grouped ? self::group( $digits, $to_group ) : $digits;
		$figure  = $integer . ( isset( $m['dec'] ) && '' !== $m['dec'] ? $to_decimal . $m['dec'] : '' );
		$out     = $m['lead'] . $figure . $m['trail'];

		return $out === $value ? null : $out;
	}

	/**
	 * The regional exceptions this table knows for one base language — the locales whose NOTATION differs from the
	 * language row (es_MX beside es).
	 *
	 * @return string[] locales, in table order
	 */
	public static function regionalLocales( string $base ): array {
		$base = strtolower( trim( $base ) );
		if ( '' === $base ) {
			return array();
		}
		return array_values(
			array_filter(
				array_keys( self::BY_LOCALE ),
				static fn( string $locale ): bool => str_starts_with( $locale, $base . '_' )
			)
		);
	}

	/**
	 * `[group, decimal]` for a locale, or null for one this class does not know. Accepts `de_DE`, `de-DE`, `de`,
	 * and any casing; a region wins over its language only where the table says so.
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function separators( string $locale ): ?array {
		$parts    = explode( '_', str_replace( '-', '_', trim( $locale ) ), 3 );
		$language = strtolower( $parts[0] );
		if ( '' === $language ) {
			return null;
		}
		if ( isset( $parts[1] ) && '' !== $parts[1] ) {
			$regional = self::BY_LOCALE[ $language . '_' . strtoupper( $parts[1] ) ] ?? null;
			if ( null !== $regional ) {
				return $regional;
			}
		}
		return self::BY_LANGUAGE[ $language ] ?? null;
	}

	/**
	 * Four dot-separated groups that each fit an octet, none of them `000` — an IPv4 address as people actually
	 * write one, and not a round billion.
	 */
	private static function isIpv4( string $grouped ): bool {
		$octets = explode( '.', $grouped );
		if ( 4 !== count( $octets ) ) {
			return false;
		}
		foreach ( $octets as $octet ) {
			if ( '000' === $octet || (int) $octet > 255 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Where the group is a space, a phone and a figure share one shape (pl «+48 513 511 512»): a leading zero, a
	 * «+» against three groups or more, or nine digits or more with no `000` group after the first is a phone.
	 */
	private static function isPhone( string $lead, string $grouped, string $g ): bool {
		$groups = (array) preg_split( '/' . $g . '/u', $grouped );
		return '0' === $grouped[0]
			|| ( str_ends_with( $lead, '+' ) && count( $groups ) >= 3 )
			|| ( strlen( implode( '', $groups ) ) >= 9 && ! in_array( '000', array_slice( $groups, 1 ), true ) );
	}

	/** Thousands grouping of a digit string, from the right, with $sep. */
	private static function group( string $digits, string $sep ): string {
		$out = '';
		$len = strlen( $digits );
		for ( $i = 0; $i < $len; $i++ ) {
			if ( $i > 0 && 0 === ( $len - $i ) % 3 ) {
				$out .= $sep;
			}
			$out .= $digits[ $i ];
		}
		return $out;
	}
}
