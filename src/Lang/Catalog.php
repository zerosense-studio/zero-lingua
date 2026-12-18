<?php
/**
 * Built-in catalog of WordPress locales for the language picker and setup.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Lang;

final class Catalog {

	/**
	 * @return array<string,array{code:string,locale:string,native_name:string,english_name:string,flag:string,rtl:bool}>
	 */
	public static function all(): array {
		return array(
			'en'    => self::make( 'en', 'en_US', 'English', 'English', '🇺🇸' ),
			'es'    => self::make( 'es', 'es_ES', 'Español', 'Spanish', '🇪🇸' ),
			'ca'    => self::make( 'ca', 'ca', 'Català', 'Catalan', '🏴' ),
			'fr'    => self::make( 'fr', 'fr_FR', 'Français', 'French', '🇫🇷' ),
			'de'    => self::make( 'de', 'de_DE', 'Deutsch', 'German', '🇩🇪' ),
			'it'    => self::make( 'it', 'it_IT', 'Italiano', 'Italian', '🇮🇹' ),
			'pt'    => self::make( 'pt', 'pt_PT', 'Português', 'Portuguese', '🇵🇹' ),
			'pt-br' => self::make( 'pt-br', 'pt_BR', 'Português (Brasil)', 'Portuguese (Brazil)', '🇧🇷' ),
			'nl'    => self::make( 'nl', 'nl_NL', 'Nederlands', 'Dutch', '🇳🇱' ),
			'pl'    => self::make( 'pl', 'pl_PL', 'Polski', 'Polish', '🇵🇱' ),
			'ru'    => self::make( 'ru', 'ru_RU', 'Русский', 'Russian', '🇷🇺' ),
			'sv'    => self::make( 'sv', 'sv_SE', 'Svenska', 'Swedish', '🇸🇪' ),
			'da'    => self::make( 'da', 'da_DK', 'Dansk', 'Danish', '🇩🇰' ),
			'no'    => self::make( 'no', 'nb_NO', 'Norsk', 'Norwegian', '🇳🇴' ),
			'fi'    => self::make( 'fi', 'fi', 'Suomi', 'Finnish', '🇫🇮' ),
			'el'    => self::make( 'el', 'el', 'Ελληνικά', 'Greek', '🇬🇷' ),
			'tr'    => self::make( 'tr', 'tr_TR', 'Türkçe', 'Turkish', '🇹🇷' ),
			'ar'    => self::make( 'ar', 'ar', 'العربية', 'Arabic', '🇸🇦', true ),
			'he'    => self::make( 'he', 'he_IL', 'עברית', 'Hebrew', '🇮🇱', true ),
			'zh'    => self::make( 'zh', 'zh_CN', '简体中文', 'Chinese (Simplified)', '🇨🇳' ),
			'zh-tw' => self::make( 'zh-tw', 'zh_TW', '繁體中文', 'Chinese (Traditional)', '🇹🇼' ),
			'ja'    => self::make( 'ja', 'ja', '日本語', 'Japanese', '🇯🇵' ),
			'ko'    => self::make( 'ko', 'ko_KR', '한국어', 'Korean', '🇰🇷' ),
			'eu'    => self::make( 'eu', 'eu', 'Euskara', 'Basque', '🏴' ),
			'gl'    => self::make( 'gl', 'gl_ES', 'Galego', 'Galician', '🏴' ),
			'en-gb' => self::make( 'en-gb', 'en_GB', 'English (UK)', 'English (UK)', '🇬🇧' ),
			'es-mx' => self::make( 'es-mx', 'es_MX', 'Español (México)', 'Spanish (Mexico)', '🇲🇽' ),
			'es-ar' => self::make( 'es-ar', 'es_AR', 'Español (Argentina)', 'Spanish (Argentina)', '🇦🇷' ),
			'es-co' => self::make( 'es-co', 'es_CO', 'Español (Colombia)', 'Spanish (Colombia)', '🇨🇴' ),
			'fr-ca' => self::make( 'fr-ca', 'fr_CA', 'Français (Canada)', 'French (Canada)', '🇨🇦' ),
			'de-at' => self::make( 'de-at', 'de_AT', 'Deutsch (Österreich)', 'German (Austria)', '🇦🇹' ),
			'de-ch' => self::make( 'de-ch', 'de_CH', 'Deutsch (Schweiz)', 'German (Switzerland)', '🇨🇭' ),
			'ro'    => self::make( 'ro', 'ro_RO', 'Română', 'Romanian', '🇷🇴' ),
			'cs'    => self::make( 'cs', 'cs_CZ', 'Čeština', 'Czech', '🇨🇿' ),
			'sk'    => self::make( 'sk', 'sk_SK', 'Slovenčina', 'Slovak', '🇸🇰' ),
			'hu'    => self::make( 'hu', 'hu_HU', 'Magyar', 'Hungarian', '🇭🇺' ),
			'hr'    => self::make( 'hr', 'hr', 'Hrvatski', 'Croatian', '🇭🇷' ),
			'bg'    => self::make( 'bg', 'bg_BG', 'Български', 'Bulgarian', '🇧🇬' ),
			'uk'    => self::make( 'uk', 'uk', 'Українська', 'Ukrainian', '🇺🇦' ),
			'sr'    => self::make( 'sr', 'sr_RS', 'Српски', 'Serbian', '🇷🇸' ),
			'sl'    => self::make( 'sl', 'sl_SI', 'Slovenščina', 'Slovenian', '🇸🇮' ),
			'lt'    => self::make( 'lt', 'lt_LT', 'Lietuvių', 'Lithuanian', '🇱🇹' ),
			'lv'    => self::make( 'lv', 'lv', 'Latviešu', 'Latvian', '🇱🇻' ),
			'et'    => self::make( 'et', 'et', 'Eesti', 'Estonian', '🇪🇪' ),
			'is'    => self::make( 'is', 'is_IS', 'Íslenska', 'Icelandic', '🇮🇸' ),
			'sq'    => self::make( 'sq', 'sq', 'Shqip', 'Albanian', '🇦🇱' ),
			'bs'    => self::make( 'bs', 'bs_BA', 'Bosanski', 'Bosnian', '🇧🇦' ),
			'mk'    => self::make( 'mk', 'mk_MK', 'Македонски', 'Macedonian', '🇲🇰' ),
			'ga'    => self::make( 'ga', 'ga', 'Gaeilge', 'Irish', '🇮🇪' ),
			'cy'    => self::make( 'cy', 'cy', 'Cymraeg', 'Welsh', '🏴' ),
			'ka'    => self::make( 'ka', 'ka_GE', 'ქართული', 'Georgian', '🇬🇪' ),
			'hy'    => self::make( 'hy', 'hy', 'Հայերեն', 'Armenian', '🇦🇲' ),
			'az'    => self::make( 'az', 'az', 'Azərbaycan', 'Azerbaijani', '🇦🇿' ),
			'kk'    => self::make( 'kk', 'kk', 'Қазақ тілі', 'Kazakh', '🇰🇿' ),
			'fa'    => self::make( 'fa', 'fa_IR', 'فارسی', 'Persian', '🇮🇷', true ),
			'ur'    => self::make( 'ur', 'ur', 'اردو', 'Urdu', '🇵🇰', true ),
			'hi'    => self::make( 'hi', 'hi_IN', 'हिन्दी', 'Hindi', '🇮🇳' ),
			'bn'    => self::make( 'bn', 'bn_BD', 'বাংলা', 'Bengali', '🇧🇩' ),
			'mr'    => self::make( 'mr', 'mr', 'मराठी', 'Marathi', '🇮🇳' ),
			'ta'    => self::make( 'ta', 'ta_IN', 'தமிழ்', 'Tamil', '🇮🇳' ),
			'th'    => self::make( 'th', 'th', 'ไทย', 'Thai', '🇹🇭' ),
			'vi'    => self::make( 'vi', 'vi', 'Tiếng Việt', 'Vietnamese', '🇻🇳' ),
			'id'    => self::make( 'id', 'id_ID', 'Bahasa Indonesia', 'Indonesian', '🇮🇩' ),
			'ms'    => self::make( 'ms', 'ms_MY', 'Bahasa Melayu', 'Malay', '🇲🇾' ),
			'tl'    => self::make( 'tl', 'tl', 'Tagalog', 'Tagalog', '🇵🇭' ),
			'af'    => self::make( 'af', 'af', 'Afrikaans', 'Afrikaans', '🇿🇦' ),
			'sw'    => self::make( 'sw', 'sw', 'Kiswahili', 'Swahili', '🇰🇪' ),
		);
	}

	/**
	 * @return array{code:string,locale:string,native_name:string,english_name:string,flag:string,rtl:bool}|null
	 */
	public static function entry( string $code ): ?array {
		return self::all()[ strtolower( $code ) ] ?? null;
	}

	/**
	 * The catalog entry for a SITE's locale, keeping the site's own region: entry() carries one canned locale per
	 * code (pt → pt_PT), which would turn pt_BR into pt_PT.
	 *
	 * @return array{code:string,locale:string,native_name:string,english_name:string,flag:string,rtl:bool}|null
	 */
	public static function forLocale( string $site_locale ): ?array {
		$site_locale = trim( $site_locale );
		$entry       = self::entry( substr( $site_locale, 0, 2 ) );
		if ( null === $entry ) {
			return null;
		}
		// Only when the site really names a region. A bare `de` must keep the
		// catalog's de_DE rather than become a locale WordPress does not know.
		if ( 1 === preg_match( '/^[a-z]{2}_[A-Z]{2}$/', $site_locale ) ) {
			$entry['locale'] = $site_locale;
		}
		return $entry;
	}

	/**
	 * @return array{code:string,locale:string,native_name:string,english_name:string,flag:string,rtl:bool}
	 */
	private static function make( string $code, string $locale, string $native, string $english, string $flag, bool $rtl = false ): array {
		return array(
			'code'         => $code,
			'locale'       => $locale,
			'native_name'  => $native,
			'english_name' => $english,
			'flag'         => $flag,
			'rtl'          => $rtl,
		);
	}
}
