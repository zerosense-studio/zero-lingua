<?php
/**
 * The site owner's small switches, in one autoloaded row (four are read on a served page): ai_batch,
 * fonts, update_stats, core_blocks, visitor_apart, browser_bar, return_bar, seam_exclusions, reviewer_types, never_fields, original_only, plus the WPML import's lists
 * option_texts (Frontend\OptionTexts) and lang_meta (Frontend\PerLanguageMeta). Each filter still has
 * the last word: the stored value is its DEFAULT. A wp-config constant beats its switch, and the
 * drawer says so. Absent keys read as the defaults.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

final class SiteOptions {

	private const OPTION = Persisted::SITE_OPTIONS;

	/** The core-blocks setting's three values. */
	public const CORE_BLOCKS = array( 'auto', 'on', 'off' );

	/** Supported types for per-language meta keys (LangMeta\Fields). */
	public const LANG_META_TYPES = array( 'attachment', 'post', 'url', 'text' );

	/** @var array<string,mixed> What an untouched site reads. */
	private const DEFAULTS = array(
		'ai_batch'          => false,
		'fonts'             => true,
		'update_stats'      => true,
		'core_blocks'       => 'auto',
		'visitor_apart'     => true,
		'foreign_default'   => false,
		'browser_bar'       => false,
		'return_bar'        => false,
		'abilities_enabled' => true,
		'mcp_remote'        => false,
		'live_answers'      => true,
		'live_texts'        => true,
		'seam_exclusions'   => array(),
		'reviewer_types'    => null, // null: every public type, new ones too
		'never_fields'      => array(),
		'original_only'     => array(),
		'option_texts'      => array(),
		'lang_meta'         => array(),
		'lang_meta_types'   => array(),
		'switcher'          => array(),
	);

	/** @return array<string,mixed> every switch, stored values over the defaults. */
	public static function all(): array {
		if ( ! function_exists( 'get_option' ) ) {
			return self::DEFAULTS; // the unit suite, where WordPress is not loaded
		}
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array_merge( self::DEFAULTS, array_intersect_key( $stored, self::DEFAULTS ) );
	}

	public static function aiBatch(): bool {
		return (bool) self::all()['ai_batch'];
	}

	public static function fonts(): bool {
		return (bool) self::all()['fonts'];
	}

	public static function updateStats(): bool {
		return (bool) self::all()['update_stats'];
	}

	public static function coreBlocks(): string {
		$raw  = self::all()['core_blocks'];
		$mode = is_scalar( $raw ) ? (string) $raw : '';
		return in_array( $mode, self::CORE_BLOCKS, true ) ? $mode : 'auto';
	}

	public static function visitorApart(): bool {
		return (bool) self::all()['visitor_apart'];
	}

	/** Whether texts marked `written_in` another language serve translated on default-language pages. */
	public static function foreignDefault(): bool {
		return (bool) self::all()['foreign_default'];
	}

	/** The bar that offers the page in the visitor's browser language (BrowserBar). */
	public static function browserBar(): bool {
		return (bool) self::all()['browser_bar'];
	}

	/** The bar that offers a return when a page is unavailable in the visitor's language (BrowserBar). */
	public static function returnBar(): bool {
		return (bool) self::all()['return_bar'];
	}

	/** @return array<string,mixed> normalized language switcher config (Frontend\SwitcherConfig). */
	public static function switcher(): array {
		$stored = self::all()['switcher'];
		return \ZeroLingua\Frontend\SwitcherConfig::normalize( is_array( $stored ) ? $stored : array() );
	}

	/** Whether the owner has saved a site-wide switcher config in Settings → language switcher. */
	public static function switcherConfigured(): bool {
		$stored = self::all()['switcher'];
		return is_array( $stored ) && array() !== $stored;
	}

	/** Whether the answers a page's scripts ask for are translated (Live\Answers). */
	public static function liveAnswers(): bool {
		return (bool) self::all()['live_answers'];
	}

	/** Whether the texts chosen from a page's scripts are translated (Live\PageTexts). */
	public static function liveTexts(): bool {
		return (bool) self::all()['live_texts'];
	}

	/** Whether WordPress Abilities (6.9+) are registered for this site. */
	public static function abilitiesEnabled(): bool {
		return (bool) self::all()['abilities_enabled'];
	}

	public static function mcpRemote(): bool {
		return (bool) self::all()['mcp_remote'];
	}

	/** @return list<string> the site's own entries, never the shipped defaults. */
	public static function seamExclusions(): array {
		$list = self::all()['seam_exclusions'];
		return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : array();
	}

	/** @return list<array{key:string,ns:string}> the fields never translated (L26612), as the field filter names them. */
	public static function neverFields(): array {
		$list = self::all()['never_fields'];
		return is_array( $list ) ? self::parseNeverFields( $list ) : array();
	}

	/** @return list<string> the kinds of content kept in the original, `post:<type>` or `tax:<taxonomy>` (Seo\OriginalOnly). */
	public static function originalOnly(): array {
		$stored = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		$list   = is_array( $stored ) ? $stored['original_only'] ?? array() : array(); // not all(): asked per row of a list
		return is_array( $list ) && array() !== $list ? array_values( array_filter( $list, static fn( $key ): bool => is_string( $key ) && 1 === preg_match( '/^(post|tax):[\w-]+$/', $key ) ) ) : array();
	}

	/** @param array<mixed> $keys originalOnly() exactly as given, also one whose plugin is off now: what an import's undo puts back */
	public static function restoreOriginalOnly( array $keys ): void {
		$stored = get_option( self::OPTION, array() );
		if ( is_array( $stored ) && self::originalOnly() !== $keys ) {
			update_option( self::OPTION, array( 'original_only' => array_values( $keys ) ) + $stored, true );
		}
	}

	/** @return list<array{key:string,label:string}> what can be kept so: the types and taxonomies a visitor opens (a builder's templates are none), by their menu name. */
	public static function originalOnlyChoices(): array {
		$types = array_filter( get_post_types( array( 'public' => true ), 'objects' ), static fn( $t ): bool => is_post_type_viewable( $t ) && ! in_array( $t->name, array( 'attachment', 'bricks_template', 'elementor_library' ), true ) );
		$taxes = array_filter( get_taxonomies( array( 'public' => true ), 'objects' ), static fn( $t ): bool => is_taxonomy_viewable( $t ) && ! in_array( $t->name, array( 'post_format', 'translation_priority' ), true ) && ! str_starts_with( $t->name, 'pa_' ) && array() !== array_intersect( (array) $t->object_type, array_keys( $types ) ) );
		$out   = array();
		foreach ( array( 'post' => $types, 'tax' => $taxes ) as $group => $objects ) {
			foreach ( $objects as $name => $object ) {
				$out[] = array( 'key' => $group . ':' . $name, 'label' => (string) $object->labels->name );
			}
		}
		return $out;
	}

	/** @var array<string,true>|null «ns|key» of neverFields(), memoised for the per-leaf filter. */
	private static ?array $never = null;

	/** Drop the per-request memo (multisite `switch_blog` and tests). */
	public static function forget(): void {
		self::$never = null;
	}

	/**
	 * neverFields() as a listener of `zero_lingua/translatable_field`, at 0 so a site's own filter
	 * keeps the last word; none with the list empty (DynamicFields' Hooks::has() shortcut stays).
	 * A `meta` entry is the stored field, which acf / jetengine / metabox… read too.
	 */
	public static function listenNeverFields(): void {
		if ( array() !== self::neverFields() ) {
			add_filter( 'zero_lingua/translatable_field', array( self::class, 'translatable' ), 0, 4 );
		}
	}

	/**
	 * @param mixed $ok
	 * @param mixed $key
	 * @param mixed $value
	 * @param mixed $ns
	 */
	public static function translatable( $ok, $key, $value, $ns ): bool { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		self::$never ??= array_fill_keys( array_map( static fn( array $f ): string => $f['ns'] . '|' . $f['key'], self::neverFields() ), true );
		$key_s         = is_scalar( $key ) ? (string) $key : '';
		$ns_s          = is_scalar( $ns ) ? (string) $ns : '';
		return (bool) $ok && ! isset( self::$never[ 'meta|' . $key_s ] ) && ! isset( self::$never[ $ns_s . '|' . $key_s ] );
	}

	/** @return list<string> the post types a translation reviewer works on (Security\Authz). */
	public static function reviewerTypes(): array {
		$list = self::all()['reviewer_types'];
		return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : array_values( get_post_types( array( 'public' => true ) ) );
	}

	/**
	 * The option paths served in the page's language: option => path => kind, each part
	 * checked (a name, a path of keys joined by Frontend\OptionTexts::SEPARATOR, `t` or `u`).
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function optionTexts(): array {
		$list = self::all()['option_texts'];
		$out  = array();
		foreach ( is_array( $list ) ? $list : array() as $option => $paths ) {
			if ( ! is_string( $option ) || '' === $option || ! is_array( $paths ) ) {
				continue;
			}
			foreach ( $paths as $path => $kind ) {
				if ( 't' === $kind || 'u' === $kind ) {
					$out[ $option ][ (string) $path ] = $kind;
				}
			}
		}
		return $out;
	}

	/** @return list<string> the post meta keys held per language (Frontend\PerLanguageMeta). */
	public static function langMeta(): array {
		$list = self::all()['lang_meta'];
		return is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : array();
	}

	/** @return array<string,string> key => type for per-language meta keys (apart from lang_meta so WPML imports keep them). */
	public static function langMetaTypes(): array {
		$raw = self::all()['lang_meta_types'];
		return is_array( $raw ) ? array_filter( $raw, static fn( $t, $k ): bool => is_string( $k ) && '' !== $k && is_string( $t ) && in_array( $t, self::LANG_META_TYPES, true ), ARRAY_FILTER_USE_BOTH ) : array();
	}

	/** @param array<string,string> $types */
	public static function saveLangMetaTypes( array $types ): void {
		$stored = get_option( self::OPTION, array() );
		$next   = is_array( $stored ) ? $stored : array();
		$cur    = array_replace( self::langMetaTypes(), array_filter( $types, static fn( $t, $k ): bool => is_string( $k ) && '' !== $k && in_array( $t, self::LANG_META_TYPES, true ), ARRAY_FILTER_USE_BOTH ) );
		if ( array() === $cur ) { unset( $next['lang_meta_types'] ); } else { $next['lang_meta_types'] = $cur; }
		if ( $next !== $stored ) { update_option( self::OPTION, $next, true ); }
	}

	/**
	 * Store the post meta keys held per language; the other switches are left as they are.
	 *
	 * @param list<string> $keys
	 */
	public static function saveLangMeta( array $keys ): void {
		$stored = get_option( self::OPTION, array() );
		$next   = is_array( $stored ) ? $stored : array();
		$keys   = array_values( array_unique( array_filter( $keys, static fn( $key ): bool => is_string( $key ) && '' !== $key ) ) );
		if ( array() === $keys ) {
			unset( $next['lang_meta'] );
		} else {
			$next['lang_meta'] = $keys;
		}
		if ( $next !== $stored ) {
			update_option( self::OPTION, $next, true );
		}
	}

	/**
	 * Store the option paths served in the page's language (optionTexts()'s shape, checked the
	 * same way); the other switches are left as they are.
	 *
	 * @param array<mixed> $paths
	 */
	public static function saveOptionTexts( array $paths ): void {
		$stored               = get_option( self::OPTION, array() );
		$next                 = is_array( $stored ) ? $stored : array();
		$next['option_texts'] = array();
		foreach ( $paths as $option => $by_path ) {
			if ( ! is_string( $option ) || '' === $option || ! is_array( $by_path ) ) {
				continue;
			}
			foreach ( $by_path as $path => $kind ) {
				if ( 't' === $kind || 'u' === $kind ) {
					$next['option_texts'][ $option ][ (string) $path ] = $kind;
				}
			}
		}
		if ( array() === $next['option_texts'] ) {
			unset( $next['option_texts'] );
		}
		if ( $next !== $stored && ( array() !== $next || is_array( $stored ) ) ) {
			update_option( self::OPTION, $next, true );
		}
	}

	/**
	 * Store the switches given, each checked against what it may be; a key that is not a switch, or a value that
	 * is not one of its values, is dropped.
	 *
	 * @param array<string,mixed> $changes
	 */
	public static function save( array $changes ): bool {
		$next = self::all();
		$was  = $next;
		foreach ( array( 'ai_batch', 'fonts', 'update_stats', 'visitor_apart', 'foreign_default', 'browser_bar', 'return_bar', 'abilities_enabled', 'mcp_remote', 'live_answers', 'live_texts' ) as $key ) {
			if ( array_key_exists( $key, $changes ) ) {
				$next[ $key ] = (bool) $changes[ $key ];
			}
		}
		if ( isset( $changes['core_blocks'] ) && is_scalar( $changes['core_blocks'] ) && in_array( (string) $changes['core_blocks'], self::CORE_BLOCKS, true ) ) {
			$next['core_blocks'] = (string) $changes['core_blocks'];
		}
		if ( array_key_exists( 'seam_exclusions', $changes ) ) {
			$next['seam_exclusions'] = self::parseExclusions( $changes['seam_exclusions'] );
		}
		if ( array_key_exists( 'never_fields', $changes ) ) {
			$next['never_fields'] = self::parseNeverFields( (array) $changes['never_fields'] );
			self::$never          = null;
		}
		if ( array_key_exists( 'original_only', $changes ) ) {
			// One whose plugin is off for now is not on the list the owner saw: it stays.
			$shown                 = array_column( self::originalOnlyChoices(), 'key' );
			$asked                 = array_filter( (array) $changes['original_only'], 'is_string' );
			$next['original_only'] = array_values( array_unique( array_merge( array_diff( self::originalOnly(), $shown ), array_intersect( $shown, $asked ) ) ) );
		}
		if ( array_key_exists( 'lang_fields', $changes ) ) {
			[ $keys, $types ]        = self::parseLangFields( (array) $changes['lang_fields'] );
			$next['lang_meta']       = $keys;
			$next['lang_meta_types'] = $types;
		}
		if ( array_key_exists( 'reviewer_types', $changes ) ) {
			$public                 = array_values( get_post_types( array( 'public' => true ) ) );
			$raw_types              = array_map( static fn( mixed $v ): string => is_scalar( $v ) ? (string) $v : '', (array) $changes['reviewer_types'] );
			$ticked                 = array_values( array_intersect( $public, $raw_types ) );
			$next['reviewer_types'] = $ticked === $public ? null : $ticked;
		}
		if ( array_key_exists( 'switcher', $changes ) && is_array( $changes['switcher'] ) ) {
			$next['switcher'] = \ZeroLingua\Frontend\SwitcherConfig::sanitize( $changes['switcher'], ! empty( $changes['switcher_unfiltered'] ) );
		}
		if ( $next !== $was ) {
			update_option( self::OPTION, $next, true );
		}
		return $next['visitor_apart'] !== $was['visitor_apart']
			|| $next['foreign_default'] !== $was['foreign_default']
			|| $next['seam_exclusions'] !== $was['seam_exclusions']
			|| $next['core_blocks'] !== $was['core_blocks'];
	}

	/**
	 * @param array<mixed> $raw
	 * @return array{0:list<string>,1:array<string,string>}
	 */
	private static function parseLangFields( array $raw ): array {
		$keys  = array();
		$types = array();
		foreach ( $raw as $entry ) {
			$key  = is_array( $entry ) && is_string( $entry['key'] ?? null ) ? trim( $entry['key'] ) : '';
			$type = is_array( $entry ) && is_string( $entry['type'] ?? null ) ? strtolower( trim( $entry['type'] ) ) : '';
			if ( '' !== $key && ! str_starts_with( $key, '_' ) ) {
				$keys[ $key ] = $key;
				if ( in_array( $type, self::LANG_META_TYPES, true ) ) { $types[ $key ] = $type; }
			}
		}
		return array( array_values( $keys ), $types );
	}

	/**
	 * Fields as {key, ns}, each part a non-empty string, without repeats; anything else is dropped.
	 *
	 * @param array<mixed> $raw
	 * @return list<array{key:string,ns:string}>
	 */
	private static function parseNeverFields( array $raw ): array {
		$out = array();
		foreach ( $raw as $f ) {
			$key = is_array( $f ) && is_string( $f['key'] ?? null ) ? trim( $f['key'] ) : '';
			$ns  = is_array( $f ) ? sanitize_key( (string) ( $f['ns'] ?? '' ) ) : '';
			if ( '' !== $key && '' !== $ns ) {
				$out[ $ns . '|' . $key ] = array( 'key' => $key, 'ns' => $ns );
			}
		}
		return array_values( $out );
	}

	/**
	 * `.class` or `tag.class`, one per line or comma — the only shapes the seam's matcher reads (Seam\Segmenter:
	 * not a CSS selector engine). Anything else is dropped rather than stored as an entry that matches nothing.
	 *
	 * @param mixed $raw a string, or a list of strings.
	 * @return list<string>
	 */
	public static function parseExclusions( $raw ): array {
		$parts = is_array( $raw ) ? $raw : preg_split( '/[\r\n,]+/', is_scalar( $raw ) ? (string) $raw : '' );
		$out   = array();
		foreach ( (array) $parts as $part ) {
			// Class names are case-sensitive in HTML: kept as typed.
			$entry = trim( is_scalar( $part ) ? (string) $part : '' );
			if ( '' !== $entry && preg_match( '/^([a-z][a-z0-9-]*)?\.[a-z0-9_-]+$/i', $entry ) && ! in_array( $entry, $out, true ) ) {
				$out[] = $entry;
			}
		}
		return array_slice( $out, 0, 50 );
	}
}
