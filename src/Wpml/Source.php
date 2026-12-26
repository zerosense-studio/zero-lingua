<?php
/**
 * What WPML knows, read straight from its tables and options: read-only and independent of WPML's code, so it
 * works with WPML deactivated.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

final class Source {

	/** ICL_TM_COMPLETE */
	public const COMPLETE = 10;

	/** A post type WPML translates; 2 is «display as translated», 0 not translated. */
	public const MODE_TRANSLATE = 1;

	/** WPML field mode that means «translate». */
	public const FIELD_TRANSLATE = 2;

	/** @var array<string,mixed>|null */
	private ?array $settings = null;

	/** @var array<string,array<string,array<int,array{type:string,original:?array{id:int,lang:string},copies:list<array{id:int,lang:string}>}>>> prefix => groups, read once per run */
	private array $groups = array();

	/** What a run reads of `icl_sitepress_settings` (snapshot()). */
	private const RUN_SETTINGS = array( 'default_language', 'icl_lang_sel_copy_parameters', 'language_negotiation_type', 'urls', 'custom_posts_sync_option', 'taxonomies_sync_option', 'hidden_languages' );

	/** @param array{settings?:array<string,mixed>,fields?:array<string,int>}|null $frozen a run's snapshot() */
	public function __construct( private readonly ?array $frozen = null ) {}

	/**
	 * WPML as a run first read it, kept in the run's row for every later step and re-run of it
	 * (forRun()): with WPML off after the close its options no longer say the same (Paellas, 13-10).
	 *
	 * @return array{settings:array<string,mixed>,fields:array<string,int>}
	 */
	public function snapshot(): array {
		return array(
			'settings' => array_intersect_key( $this->settings(), array_flip( self::RUN_SETTINGS ) ),
			'fields'   => $this->fieldModes(),
		);
	}

	/** One run's Source: its snapshot if it kept one, WPML's options as they are if not. */
	public static function forRun( string $run ): self {
		$row = get_option( \ZeroLingua\Core\Persisted::WPML_IMPORT );
		return new self( is_array( $row ) && ( $row['run'] ?? '' ) === $run && is_array( $row['wpml'] ?? null ) ? $row['wpml'] : null );
	}

	/**
	 * What would change a line of the check (Brief, L26853): WPML's languages and settings, its rows and
	 * groups, the last edit of a translated post that is no product (an order saves products), String
	 * Translation's texts by content (a cron that rewrites the same text moves nothing), the permalinks,
	 * translated terms, WPML's add-ons, our languages.
	 */
	public function fingerprint(): string {
		global $wpdb;
		$t       = $wpdb->prefix . 'icl_translations';
		$rows    = $wpdb->get_row( "SELECT COUNT(*), MAX(t.translation_id), MAX(IF(p.post_type IN ('product', 'product_variation'), NULL, p.post_modified_gmt)) FROM {$t} t LEFT JOIN {$wpdb->posts} p ON p.ID = t.element_id AND t.element_type = CONCAT('post_', p.post_type)", ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WPML's table and core's
		$strings = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'icl_string_translations' ) ) ? $wpdb->get_row( "SELECT COUNT(*), MAX(id), SUM(CRC32(CONCAT(language, '|', status, '|', COALESCE(value, '')))) FROM {$wpdb->prefix}icl_string_translations", ARRAY_N ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WPML's table
		$terms   = $wpdb->get_row( "SELECT SUM(CRC32(CONCAT(w.term_id, '|', w.name, '|', w.slug))), SUM(x.count) FROM {$t} t JOIN {$wpdb->term_taxonomy} x ON x.term_taxonomy_id = t.element_id AND t.element_type = CONCAT('tax_', x.taxonomy) JOIN {$wpdb->terms} w ON w.term_id = x.term_id", ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WPML's table and core's
		$links   = array_map( 'get_option', array( 'permalink_structure', 'category_base', 'tag_base', 'woocommerce_permalinks' ) );
		$addons  = preg_grep( '/^(wpml-|sitepress|woocommerce-multilingual|acfml\/)/', (array) get_option( 'active_plugins', array() ) );
		return md5( (string) wp_json_encode( array( $this->snapshot(), $this->languages(), $rows, $this->groupCounts(), $strings, $terms, $links, array_values( (array) $addons ), get_option( \ZeroLingua\Core\Persisted::LANGUAGES ) ) ) );
	}

	/** @return array<string,int> WPML's element type => its groups whose original is not in the Trash */
	public function groupCounts(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( "SELECT t.element_type, COUNT(DISTINCT t.trid) AS n FROM {$wpdb->prefix}icl_translations t LEFT JOIN {$wpdb->posts} p ON p.ID = t.element_id AND t.element_type LIKE 'post\\_%' WHERE t.source_language_code IS NULL AND ( p.ID IS NULL OR p.post_status NOT IN ( 'trash', 'auto-draft' ) ) GROUP BY t.element_type", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WPML's table and core's
		$out  = array_map( 'intval', array_column( $rows, 'n', 'element_type' ) );
		ksort( $out ); // the same site, the same fingerprint: GROUP BY promises no order
		return $out;
	}

	public function present(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'icl_translations' ) );
	}

	/** @return array<string,mixed> */
	private function settings(): array {
		if ( null === $this->settings ) {
			$value          = $this->frozen['settings'] ?? get_option( 'icl_sitepress_settings' );
			$this->settings = is_array( $value ) ? $value : array();
		}
		return $this->settings;
	}

	public function defaultLanguage(): string {
		$val = $this->settings()['default_language'] ?? '';
		return is_scalar( $val ) ? (string) $val : '';
	}

	/**
	 * The query parameters WPML's language switcher copied to the other languages
	 * (`icl_lang_sel_copy_parameters`, «pay_for_order, city»), as WPML stored them.
	 */
	public function copyParameters(): string {
		$value = $this->settings()['icl_lang_sel_copy_parameters'] ?? '';
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Active languages with their locale, the hreflang WPML printed (`tag`) and whether WPML hid it from visitors
	 * (its «hidden languages»), default first and the rest in the order its switcher showed them.
	 *
	 * @return list<array{code:string,locale:string,english_name:string,tag:string,default:bool,hidden:bool,unknown:bool}>
	 */
	public function languages(): array {
		global $wpdb;
		$rows    = (array) $wpdb->get_results( "SELECT code, default_locale, english_name, tag FROM {$wpdb->prefix}icl_languages WHERE active = 1", ARRAY_A );
		$default = $this->defaultLanguage();
		$now     = null !== $this->frozen && ! array_key_exists( 'hidden_languages', $this->settings() ) ? get_option( 'icl_sitepress_settings' ) : $this->settings();
		$unknown = ! is_array( $now );
		$hidden  = is_array( $now ) ? (array) ( $now['hidden_languages'] ?? array() ) : array();
		$out     = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'code'         => (string) $row['code'],
				'locale'       => (string) $row['default_locale'],
				'english_name' => (string) $row['english_name'],
				'tag'          => (string) ( $row['tag'] ?? '' ),
				'default'      => (string) $row['code'] === $default,
				'hidden'       => in_array( (string) $row['code'], $hidden, true ) || ( $unknown && (string) $row['code'] !== $default ),
				'unknown'      => $unknown && (string) $row['code'] !== $default,
			);
		}
		$order = array_flip( array_filter( (array) ( $this->settings()['languages_order'] ?? array() ), 'is_string' ) );
		usort( $out, static fn( array $a, array $b ): int => array( ! $a['default'], $order[ $a['code'] ] ?? 99 ) <=> array( ! $b['default'], $order[ $b['code'] ] ?? 99 ) );
		return $out;
	}

	/**
	 * How the URL carries the language: negotiation 1 = directory; whether the
	 * default language has one too.
	 *
	 * @return array{negotiation:int,default_in_directory:bool}
	 */
	public function urlMode(): array {
		$settings = $this->settings();
		$neg      = $settings['language_negotiation_type'] ?? 0;
		$urls     = is_array( $settings['urls'] ?? null ) ? $settings['urls'] : array();
		return array(
			'negotiation'          => is_numeric( $neg ) ? (int) $neg : 0,
			'default_in_directory' => ! empty( $urls['directory_for_default_language'] ),
		);
	}

	public function postTypeMode( string $type ): int {
		$map = $this->settings()['custom_posts_sync_option'] ?? null;
		$val = is_array( $map ) ? ( $map[ $type ] ?? 0 ) : 0;
		return is_numeric( $val ) ? (int) $val : 0;
	}

	public function taxonomyMode( string $taxonomy ): int {
		$map = $this->settings()['taxonomies_sync_option'] ?? null;
		$val = is_array( $map ) ? ( $map[ $taxonomy ] ?? 0 ) : 0;
		return is_numeric( $val ) ? (int) $val : 0;
	}

	/**
	 * Every place WPML keeps a field's mode: the settings' map (WPML 4); the `icl_meta_settings`
	 * table of a site migrated to WPML 5 (its CustomFieldSettingsRollback reads it back); and,
	 * for a key neither names, the fields WPML last saw set to translate (`WPML(TM)`).
	 *
	 * @return array<string,int> meta key => mode
	 */
	public function fieldModes(): array {
		if ( isset( $this->frozen['fields'] ) ) {
			return array_map( 'intval', (array) $this->frozen['fields'] );
		}
		$tm_settings = $this->settings()['translation-management'] ?? null;
		$raw_modes   = is_array( $tm_settings ) && is_array( $tm_settings['custom_fields_translation'] ?? null ) ? $tm_settings['custom_fields_translation'] : array();
		$modes       = array();
		foreach ( $raw_modes as $k => $v ) {
			$modes[ (string) $k ] = is_numeric( $v ) ? (int) $v : 0;
		}
		if ( get_option( 'wpml_meta_settings_migrated' ) ) {
			global $wpdb;
			$rows  = (array) $wpdb->get_results( "SELECT name, mode FROM {$wpdb->prefix}icl_meta_settings WHERE element_type = 'post'", ARRAY_A );
			$modes = array_map( 'intval', array_column( $rows, 'mode', 'name' ) ) + $modes;
		}
		$tm   = get_option( 'WPML(TM)' );
		$twin = get_option( 'WPML(TM/previous-custom-fields-to-translate)' );
		$last = ( is_array( $tm ) ? ( $tm['previous-custom-fields-to-translate'] ?? null ) : null )
			?? ( is_array( $twin ) ? ( $twin['v'] ?? null ) : null )
			?? array();
		if ( is_array( $last ) ) {
			foreach ( $last as $key ) {
				$k = is_scalar( $key ) ? (string) $key : '';
				if ( ! isset( $modes[ $k ] ) ) {
					$modes[ $k ] = self::FIELD_TRANSLATE;
				}
			}
		}
		return $modes;
	}

	/**
	 * Every translation group of one element kind, keyed by trid.
	 *
	 * @param string $prefix `post_` or `tax_`
	 * @return array<string,array<int,array{type:string,original:?array{id:int,lang:string},copies:list<array{id:int,lang:string}>}>>
	 *         element type (without prefix) => trid => group
	 */
	public function groups( string $prefix ): array {
		if ( isset( $this->groups[ $prefix ] ) ) {
			return $this->groups[ $prefix ];
		}
		global $wpdb;
		$out = array();
		$at  = array( 0, 0 ); // trid, translation_id: a page at a time, in the order the groups are read (W-05)
		do {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT translation_id, trid, element_id, element_type, language_code, source_language_code
					 FROM {$wpdb->prefix}icl_translations
					 WHERE element_type LIKE %s AND element_id IS NOT NULL AND ( trid > %d OR ( trid = %d AND translation_id > %d ) )
					 ORDER BY trid, translation_id LIMIT 5000",
					...array( $wpdb->esc_like( $prefix ) . '%', $at[0], $at[0], $at[1] )
				),
				ARRAY_A
			);
			$from = $at;
			foreach ( $rows as $row ) {
				$type = substr( (string) $row['element_type'], strlen( $prefix ) );
				$trid = (int) $row['trid'];
				$at   = array( $trid, (int) ( $row['translation_id'] ?? 0 ) );
				$out[ $type ][ $trid ] ??= array( 'type' => $type, 'original' => null, 'copies' => array() );
				$member = array( 'id' => (int) $row['element_id'], 'lang' => (string) $row['language_code'] );
				if ( ( null === $row['source_language_code'] || '' === $row['source_language_code'] ) && null === $out[ $type ][ $trid ]['original'] ) {
					$out[ $type ][ $trid ]['original'] = $member;
					continue;
				}
				$out[ $type ][ $trid ]['copies'][] = $member;
			}
		} while ( 5000 === count( $rows ) && $at !== $from );
		$this->groups[ $prefix ] = $out;
		return $out;
	}

	/**
	 * Translated URL segments per language.
	 *
	 * @return array<string,array{source:string,translations:array<string,string>}> kind => …
	 *         kind is `post:<type>`, `tax:<taxonomy>` or `attribute`
	 */
	public function bases(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			"SELECT s.id, s.name, s.value, s.language AS source_language, t.language, t.value AS translation, t.status
			 FROM {$wpdb->prefix}icl_strings s
			 LEFT JOIN {$wpdb->prefix}icl_string_translations t ON t.string_id = s.id
			 WHERE s.name LIKE 'URL slug: %' OR s.name LIKE 'URL % tax slug' OR s.name = 'URL attribute slug'",
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$name = (string) $row['name'];
			if ( str_starts_with( $name, 'URL slug: ' ) ) {
				$kind = 'post:' . substr( $name, strlen( 'URL slug: ' ) );
			} elseif ( 1 === preg_match( '/^URL (.+) tax slug$/', $name, $m ) ) {
				$kind = 'tax:' . $m[1];
			} else {
				$kind = 'attribute';
			}
			$out[ $kind ] ??= array( 'source' => (string) $row['value'], 'translations' => array() );
			$value = trim( (string) $row['translation'], '/' );
			if ( null !== $row['language'] && '' !== $value && self::COMPLETE === (int) $row['status'] ) {
				$out[ $kind ]['translations'][ (string) $row['language'] ] = $value;
			}
			$sources[ $kind ] = array( (string) $row['source_language'], trim( (string) $row['value'], '/' ) );
		}
		return self::withSourceValues( $out, $sources ?? array(), $this->defaultLanguage() );
	}

	/**
	 * WPML serves a string's own value in the string's language (a base registered in English answers in English
	 * under /en/).
	 *
	 * @param array<string,array{source:string,translations:array<string,string>}> $bases
	 * @param array<string,array{0:string,1:string}>                                $sources kind => [language, value]
	 * @return array<string,array{source:string,translations:array<string,string>}>
	 */
	private static function withSourceValues( array $bases, array $sources, string $default ): array {
		foreach ( $sources as $kind => [ $lang, $value ] ) {
			if ( '' !== $lang && $lang !== $default && '' !== $value && ! isset( $bases[ $kind ]['translations'][ $lang ] ) ) {
				$bases[ $kind ]['translations'][ $lang ] = $value;
			}
		}
		return $bases;
	}

	/**
	 * WooCommerce endpoints as String Translation holds them: the endpoint option value (source, English) =>
	 * language => slug. The default language is a language like any other here.
	 *
	 * @return array<string,array<string,string>>
	 */
	public function endpoints(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			"SELECT s.name, s.context, s.value AS source, s.language AS source_language, t.language, t.value, t.status
			 FROM {$wpdb->prefix}icl_strings s
			 JOIN {$wpdb->prefix}icl_string_translations t ON t.string_id = s.id
			 WHERE s.context LIKE '%Endpoints%'",
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$value = trim( (string) $row['value'], '/' );
			if ( '' !== $value && self::COMPLETE === (int) $row['status'] ) {
				$out[ (string) $row['name'] ][ (string) $row['language'] ] = $value;
				$sources[ (string) $row['name'] ] = array( (string) $row['source_language'], trim( (string) $row['source'], '/' ) );
			}
		}
		$default = $this->defaultLanguage();
		foreach ( $sources ?? array() as $name => [ $lang, $value ] ) {
			if ( '' !== $lang && $lang !== $default && '' !== $value && ! isset( $out[ $name ][ $lang ] ) ) {
				$out[ $name ][ $lang ] = $value;
			}
		}
		return $out;
	}

	/**
	 * String Translation, per context: how many strings, and per language how many translations a PERSON wrote
	 * versus how many are a `.mo` file's text copied in (`mo_string` equal to the value; never an option's text or
	 * a date format, which no `.mo` translates).
	 *
	 * @return list<array{context:string,source_language:string,strings:int,package:bool,manual:array<string,int>,mo:array<string,int>}>
	 */
	public function stringContexts(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			"SELECT s.context, s.language AS source_language, COUNT(DISTINCT s.id) AS strings,
			        MAX(s.string_package_id IS NOT NULL) AS package
			 FROM {$wpdb->prefix}icl_strings s GROUP BY s.context, s.language",
			ARRAY_A
		);
		$split = (array) $wpdb->get_results(
			"SELECT s.context, t.language,
			        SUM(t.mo_string IS NULL OR t.mo_string = '' OR t.mo_string <> t.value OR LEFT( s.context, 12 ) = 'admin_texts_' OR s.context = 'Formats') AS manual,
			        SUM(t.mo_string <> '' AND t.mo_string = t.value AND LEFT( s.context, 12 ) <> 'admin_texts_' AND s.context <> 'Formats') AS mo
			 FROM {$wpdb->prefix}icl_strings s
			 JOIN {$wpdb->prefix}icl_string_translations t ON t.string_id = s.id
			 WHERE t.status = 10 AND t.value IS NOT NULL AND t.value <> ''
			 GROUP BY s.context, t.language",
			ARRAY_A
		);
		$by = array();
		foreach ( $split as $row ) {
			$by[ (string) $row['context'] ]['manual'][ (string) $row['language'] ] = (int) $row['manual'];
			$by[ (string) $row['context'] ]['mo'][ (string) $row['language'] ]     = (int) $row['mo'];
		}
		$out = array();
		foreach ( $rows as $row ) {
			$context = (string) $row['context'];
			$out[]   = array(
				'context'         => $context,
				'source_language' => (string) $row['source_language'],
				'strings'         => (int) $row['strings'],
				'package'         => (bool) $row['package'],
				'manual'          => $by[ $context ]['manual'] ?? array(),
				'mo'              => $by[ $context ]['mo'] ?? array(),
			);
		}
		usort( $out, static fn( array $a, array $b ): int => $b['strings'] <=> $a['strings'] );
		return $out;
	}

	/**
	 * WPML's multilingual options (`<option>_<language>` beside `<option>`), read off the options table since WPML
	 * keeps no list. A copy stores only what differs; WPML serves the merge.
	 *
	 * @param list<string> $langs the languages copies may be in (WPML's, the default one aside)
	 * @return array<string,array{value:mixed,copies:array<string,mixed>}> option => its value and lang => copy
	 */
	public function multilingualOptions( array $langs ): array {
		global $wpdb;
		$langs = array_values( array_filter( array_map( 'strval', $langs ), static fn( string $l ): bool => 1 === preg_match( '/^[a-z]{2,3}(?:[-_][a-z0-9]+)?$/i', $l ) ) );
		if ( array() === $langs ) {
			return array();
		}
		$likes  = implode( ' OR ', array_map( static fn( string $l ): string => $wpdb->prepare( 'option_name LIKE %s', '%' . $wpdb->esc_like( '_' . $l ) ), $langs ) );
		$copies = array();
		foreach ( (array) $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE ( {$likes} ) AND option_name NOT LIKE '\\_%' AND option_name NOT LIKE 'zl\\_%'", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- each LIKE prepared above
			foreach ( $langs as $lang ) {
				$suffix = '_' . $lang;
				$name   = (string) $row['option_name'];
				if ( str_ends_with( $name, $suffix ) && strlen( $name ) > strlen( $suffix ) ) {
					$copies[ substr( $name, 0, -strlen( $suffix ) ) ][ $lang ] = maybe_unserialize( (string) $row['option_value'] );
				}
			}
		}
		if ( array() === $copies ) {
			return array();
		}
		$in  = implode( ',', array_map( static fn( string $n ): string => $wpdb->prepare( '%s', $n ), array_keys( $copies ) ) );
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ({$in})", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- each name prepared above
			$name         = (string) $row['option_name'];
			$out[ $name ] = array(
				'value'  => maybe_unserialize( (string) $row['option_value'] ),
				'copies' => $copies[ $name ],
			);
		}
		ksort( $out );
		return $out;
	}

	/** What a String Translation string is to this plugin (stringKind()). */
	public const STRING_CONTENT    = 'content';
	public const STRING_URL        = 'url';
	public const STRING_GETTEXT    = 'gettext';
	public const STRING_OPTION     = 'option';
	public const STRING_REGISTERED = 'registered';
	public const STRING_RUNTIME    = 'runtime';

	/** Where WPML keeps the date and time formats when they are translated as option texts: they are the `Formats` group's. */
	private const FORMATS = array( 'admin_texts_date_format', 'admin_texts_time_format' );

	/** Package kinds whose texts are a post's content, paired with the copies already. */
	private const CONTENT_PACKAGES = array( 'gutenberg', 'bricks', 'bricks-components', 'elementor', 'block' );

	/**
	 * Every manual translation in String Translation, one row per (string, language): what a
	 * person wrote, not a `.mo` file's text copied in (stringContexts()).
	 *
	 * @return list<array{context:string,name:string,source:string,source_language:string,gettext_context:string,package_kind:string,lang:string,text:string}>
	 */
	public function manualStringRows(): array {
		global $wpdb;
		$out = array();
		$at  = array( 0, '' ); // string id, language: a page at a time, in the order they are read (W-05)
		do {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT s.id, s.context, s.name, s.value AS source, s.language AS source_language, s.gettext_context, COALESCE(p.kind_slug, '') AS package_kind, t.language AS lang, t.value AS text
					 FROM {$wpdb->prefix}icl_strings s
					 JOIN {$wpdb->prefix}icl_string_translations t ON t.string_id = s.id
					 LEFT JOIN {$wpdb->prefix}icl_string_packages p ON p.ID = s.string_package_id
					 WHERE t.status = 10 AND t.value IS NOT NULL AND t.value <> ''
					   AND (t.mo_string IS NULL OR t.mo_string = '' OR t.mo_string <> t.value OR LEFT( s.context, 12 ) = 'admin_texts_' OR s.context = 'Formats')
					   AND ( s.id > %d OR ( s.id = %d AND t.language > %s ) )
					 ORDER BY s.id, t.language LIMIT 5000",
					...array( $at[0], $at[0], $at[1] )
				),
				ARRAY_A
			);
			$from = $at;
			foreach ( $rows as $r ) {
				$at    = array( (int) ( $r['id'] ?? 0 ), (string) ( $r['lang'] ?? '' ) );
				$out[] = array(
					'context'         => in_array( $r['context'] ?? '', self::FORMATS, true ) ? \ZeroLingua\Translate\TextCorrections::FORMATS : (string) ( $r['context'] ?? '' ),
					'name'            => (string) ( $r['name'] ?? '' ),
					'source'          => (string) ( $r['source'] ?? '' ),
					'source_language' => (string) ( $r['source_language'] ?? '' ),
					'gettext_context' => (string) ( $r['gettext_context'] ?? '' ),
					'package_kind'    => (string) ( $r['package_kind'] ?? '' ),
					'lang'            => $at[1],
					'text'            => (string) ( $r['text'] ?? '' ),
				);
			}
		} while ( 5000 === count( $rows ) && $at !== $from );
		return $out;
	}

	/**
	 * Where one String Translation string goes. Pure.
	 *
	 * @param array{context:string,name:string,package_kind:string,source?:string} $row
	 */
	public static function stringKind( array $row ): string {
		$context = $row['context'];
		$name    = $row['name'];
		$package = $row['package_kind'];
		return match ( true ) {
			in_array( $package, self::CONTENT_PACKAGES, true ) || 1 === preg_match( '/^(?:gutenberg|bricks|elementor)-\d+$/', $context ) => self::STRING_CONTENT,
			'menu-name' === $name && str_starts_with( $context, 'classic-menu-' ) => self::STRING_CONTENT, // «Menu - French»: a menu's name in wp-admin, no text
			1 === preg_match( '/^URL (?:slug: .+|.+ tax slug|attribute slug)$/', $name ) || str_contains( $context, 'Endpoints' ) => self::STRING_URL,
			isset( $row['source'] ) && '' === $package && $name === $row['source'] => self::STRING_RUNTIME,
			'' !== $package || str_starts_with( $context, 'admin_texts_' ) || 1 === preg_match( '/^(?:Meta Box$|metabox$|meta-box-(?:field-group|post-type|taxonomy|settings-page|relationship)-)/', $context ) => self::STRING_OPTION,
			1 === preg_match( '/^[a-f0-9]{32}$/', $name ) => self::STRING_GETTEXT,
			default => self::STRING_REGISTERED,
		};
	}

	/**
	 * WooCommerce Multilingual's gateway strings (`<id>_gateway_<key>`), one per text it translated.
	 *
	 * @return list<string>
	 */
	public function gatewayStrings(): array {
		global $wpdb;
		return array_map( 'strval', (array) $wpdb->get_col( "SELECT DISTINCT name FROM {$wpdb->prefix}icl_strings WHERE context = 'admin_texts_woocommerce_gateways'" ) );
	}

	/**
	 * The text domains String Translation holds gettext strings of (named by the msgid's md5): a
	 * package's strings — a page's, a form's — are no text domain.
	 *
	 * @return list<string>
	 */
	public function gettextDomains(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT DISTINCT s.context, COALESCE(p.kind_slug, '') AS package_kind FROM {$wpdb->prefix}icl_strings s LEFT JOIN {$wpdb->prefix}icl_string_packages p ON p.ID = s.string_package_id WHERE s.name REGEXP '^[a-f0-9]{32}$'", ARRAY_A ) as $row ) {
			if ( self::STRING_GETTEXT === self::stringKind( array( 'context' => (string) $row['context'], 'name' => md5( '' ), 'package_kind' => (string) $row['package_kind'] ) ) ) {
				$out[] = (string) $row['context'];
			}
		}
		return $out;
	}

	/**
	 * What String Translation answers for one gettext text — a `.mo` file's text included, which
	 * WPML serves the same way: language => text.
	 *
	 * @return array<string,string>
	 */
	public function gettextTranslations( string $domain, string $msgid, string $gettext_context = '' ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT t.language, t.value FROM {$wpdb->prefix}icl_strings s JOIN {$wpdb->prefix}icl_string_translations t ON t.string_id = s.id WHERE s.context = %s AND s.value = %s AND s.gettext_context = %s AND t.status = 10 AND t.value <> ''", $domain, $msgid, $gettext_context ), ARRAY_A );
		return array_column( $rows, 'value', 'language' );
	}
}
