<?php
/**
 * Which languages a piece of content exists in (`_zl_langs`; absent or empty = every one) and which one it is
 * written in (`_zl_written_in`; absent = default), on posts, menu items and terms.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Lang;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Detect\AutoMode;
use ZeroLingua\Seo\Sitemap;
use ZeroLingua\Store\MemoryState;
use ZeroLingua\Seo\OriginalOnly;
use ZeroLingua\Store\PostAbsent;

final class ContentLanguages {

	/** The languages an object exists in. Absent = every language. */
	public const LANGS_META = '_zl_langs';

	/** Optional per-excluded-language 301 target map (`excluded => active`). Absent = default landing. */
	public const REDIRECTS_META = '_zl_lang_redirects';

	/** The language an object's own text is written in. Absent = the default language. */
	public const WRITTEN_META = '_zl_written_in';

	/** The selector's refusal words (Selector\Refusal::REASONS) for a cell this object does not owe. */
	public const NOT_IN_LANGUAGE = 'not_in_language';
	public const WRITTEN_IN      = 'written_in';
	public const ORIGINAL_ONLY   = 'original_only';

	/** Whether this request already owes the announcement at `shutdown` (changed()). */
	private bool $announce_armed = false;

	public function __construct(
		private readonly Registry $registry,
		private readonly PostAbsent $absent
	) {}

	public function register(): void {
		foreach ( array( 'post', 'term' ) as $type ) {
			add_action( "added_{$type}_meta", array( $this, 'post' === $type ? 'onPostMeta' : 'onTermMeta' ), 10, 4 );
			add_action( "updated_{$type}_meta", array( $this, 'post' === $type ? 'onPostMeta' : 'onTermMeta' ), 10, 4 );
			add_action( "deleted_{$type}_meta", array( $this, 'post' === $type ? 'onPostMetaDeleted' : 'onTermMetaDeleted' ), 10, 3 );
		}
		// A language added is absent from every restricted object; one removed leaves rows
		// nothing reads. Registry::save() fires this for every writer of the registry.
		add_action( 'zero_lingua/languages_changed', array( $this, 'rebuildAll' ), 10, 0 );
	}

	/* ------------------------------------------------------------ reads -- */

	/**
	 * The object's own set, or null for «every language». Never inherited: a menu item's
	 * inheritance is the menu's business (Frontend\ContentPresence).
	 *
	 * @return string[]|null
	 */
	public function setOf( string $kind, int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		return self::parseSet( PostAbsent::TERM === $kind ? get_term_meta( $id, self::LANGS_META, true ) : get_post_meta( $id, self::LANGS_META, true ) );
	}

	/**
	 * Custom per-excluded-language 301 targets (`excluded => active`). Empty when default landing applies.
	 *
	 * @return array<string,string>
	 */
	public function redirectsOf( string $kind, int $id ): array {
		if ( $id <= 0 ) {
			return array();
		}
		$raw = PostAbsent::TERM === $kind ? get_term_meta( $id, self::REDIRECTS_META, true ) : get_post_meta( $id, self::REDIRECTS_META, true );
		return self::parseRedirects( $raw );
	}

	/** @return array<string,string> excluded lang code => '→ 301 XX' label for admin boxes */
	public function redirectLabels( string $kind, int $id ): array {
		$active = $this->languagesOf( $kind, $id );
		$custom = $this->redirectsOf( $kind, $id );
		$def_to = self::defaultRedirectTarget( $active, $this->registry );
		$out    = array();
		foreach ( self::enabledCodes( $this->registry ) as $c ) {
			if ( ! in_array( $c, $active, true ) ) {
				$to        = isset( $custom[ $c ] ) && in_array( $custom[ $c ], $active, true ) ? $custom[ $c ] : $def_to;
				$out[ $c ] = '' !== $to ? '→ 301 ' . strtoupper( $to ) : '';
			}
		}
		return $out;
	}

	/** The language the object's text is written in, or '' for the default language. */
	public function writtenIn( string $kind, int $id ): string {
		if ( $id <= 0 ) {
			return '';
		}
		$raw = PostAbsent::TERM === $kind ? get_term_meta( $id, self::WRITTEN_META, true ) : get_post_meta( $id, self::WRITTEN_META, true );
		return is_string( $raw ) ? Registry::sanitizeCode( $raw ) : '';
	}

	/**
	 * The enabled languages this object exists in, in the registry's order — the answer of
	 * zero_lingua_post_languages(). Every enabled language when it carries no set.
	 *
	 * @return string[]
	 */
	public function languagesOf( string $kind, int $id ): array {
		$codes = self::enabledCodes( $this->registry );
		$set   = $this->setOf( $kind, $id );
		return null === $set ? $codes : array_values( array_intersect( $codes, $set ) );
	}

	/** WHY THIS OBJECT OWES NOTHING IN THIS LANGUAGE — `original_only`, `not_in_language`, `written_in`, or null when it owes the usual. */
	public function refusal( string $kind, int $id, string $lang ): ?string {
		if ( OriginalOnly::covers( $kind, $id ) ) {
			return self::ORIGINAL_ONLY;
		}
		$flags = PostAbsent::flags();
		if ( $id <= 0 || '' === $lang || 0 === ( $flags & ( PostAbsent::ROWS | PostAbsent::WRITTEN ) ) ) {
			return null;
		}
		if ( 0 !== ( $flags & PostAbsent::ROWS ) && ! $this->absent->serves( $kind, $id, $lang ) ) {
			return self::NOT_IN_LANGUAGE;
		}
		if ( 0 !== ( $flags & PostAbsent::WRITTEN ) && $lang === $this->writtenIn( $kind, $id ) ) {
			return self::WRITTEN_IN;
		}
		return null;
	}

	/**
	 * Read many objects' absent rows in one statement (PostAbsent::prime()), so a list
	 * that asks refusal() per row asks the table once. Nothing while nothing is restricted.
	 *
	 * @param int[] $ids
	 */
	public function prime( string $kind, array $ids ): void {
		$this->absent->prime( $kind, $ids );
	}

	/** Does this object owe work in this language? */
	public function owes( string $kind, int $id, string $lang ): bool {
		return null === $this->refusal( $kind, $id, $lang );
	}

	/* ----------------------------------------------------------- writes -- */

	/**
	 * Store an object's set: null (or every enabled language named, or nothing named)
	 * deletes the meta — «every language» is the absence of a restriction, never a list
	 * that would silently become one the day a language is added.
	 *
	 * @param string[]|null $langs
	 */
	public function save( string $kind, int $id, ?array $langs ): void {
		$set = null === $langs ? null : self::parseSet( $langs );
		if ( null !== $set ) {
			// Known codes, in the registry's order — a language switched off for an
			// afternoon keeps its place in a set, only a code the site never had is dropped.
			$known = array_values( array_filter( array_map( static fn( array $l ): string => is_scalar( $l['code'] ?? null ) ? (string) $l['code'] : '', $this->registry->all() ) ) );
			$set   = array_values( array_intersect( $known, $set ) );
			if ( array() === $set || array() === array_diff( self::enabledCodes( $this->registry ), $set ) ) {
				$set = null;
			}
		}
		if ( PostAbsent::TERM === $kind ) {
			null === $set ? delete_term_meta( $id, self::LANGS_META ) : update_term_meta( $id, self::LANGS_META, $set );
		} else {
			null === $set ? delete_post_meta( $id, self::LANGS_META ) : update_post_meta( $id, self::LANGS_META, $set );
		}
		// Prune stored 301 overrides invalidated by the new set (all languages, re-enabled source, or disabled target).
		$had = $this->redirectsOf( $kind, $id );
		if ( array() !== $had ) {
			$clean = self::normalizeRedirects( $set, $had, $this->registry );
			if ( $clean !== $had ) {
				$this->writeRedirects( $kind, $id, $clean );
			}
		}
	}

	/**
	 * Store per-excluded-language 301 targets, normalized against the object's active set:
	 * invalid targets, loops and default-target entries are stripped; an empty map deletes the meta.
	 *
	 * @param array<string,string> $redirects
	 */
	public function saveRedirects( string $kind, int $id, array $redirects ): void {
		$clean = self::normalizeRedirects( $this->setOf( $kind, $id ), $redirects, $this->registry );
		$this->writeRedirects( $kind, $id, $clean );
	}

	/** @param array<string,string> $redirects */
	private function writeRedirects( string $kind, int $id, array $redirects ): void {
		if ( PostAbsent::TERM === $kind ) {
			array() === $redirects ? delete_term_meta( $id, self::REDIRECTS_META ) : update_term_meta( $id, self::REDIRECTS_META, $redirects );
		} else {
			array() === $redirects ? delete_post_meta( $id, self::REDIRECTS_META ) : update_post_meta( $id, self::REDIRECTS_META, $redirects );
		}
	}

	/** Store the written-in language: '' or the default language deletes the meta. */
	public function saveWrittenIn( string $kind, int $id, string $code ): void {
		$code    = Registry::sanitizeCode( $code );
		$raw_def = $this->registry->default()['code'] ?? '';
		$default = is_scalar( $raw_def ) ? (string) $raw_def : '';
		if ( '' !== $code && ( ! $this->registry->isEnabled( $code ) || $code === $default ) ) {
			$code = '';
		}
		if ( PostAbsent::TERM === $kind ) {
			'' === $code ? delete_term_meta( $id, self::WRITTEN_META ) : update_term_meta( $id, self::WRITTEN_META, $code );
		} else {
			'' === $code ? delete_post_meta( $id, self::WRITTEN_META ) : update_post_meta( $id, self::WRITTEN_META, $code );
		}
	}

	/* ------------------------------------------------------------ hooks -- */

	/**
	 * `added_post_meta` / `updated_post_meta`: the value arrives with the hook, so the
	 * rebuild reads nothing back. Any other key returns on one comparison.
	 *
	 * @param mixed $meta_id
	 * @param mixed $object_id
	 * @param mixed $meta_key
	 * @param mixed $value
	 */
	public function onPostMeta( $meta_id, $object_id, $meta_key, $value = null ): void {
		$this->written( PostAbsent::POST, is_numeric( $object_id ) ? (int) $object_id : 0, is_scalar( $meta_key ) ? (string) $meta_key : '', $value );
	}

	/**
	 * @param mixed $meta_id
	 * @param mixed $object_id
	 * @param mixed $meta_key
	 * @param mixed $value
	 */
	public function onTermMeta( $meta_id, $object_id, $meta_key, $value = null ): void {
		$this->written( PostAbsent::TERM, is_numeric( $object_id ) ? (int) $object_id : 0, is_scalar( $meta_key ) ? (string) $meta_key : '', $value );
	}

	/**
	 * @param mixed $meta_ids
	 * @param mixed $object_id
	 * @param mixed $meta_key
	 */
	public function onPostMetaDeleted( $meta_ids, $object_id, $meta_key ): void {
		$this->deleted( PostAbsent::POST, is_numeric( $object_id ) ? (int) $object_id : 0, is_scalar( $meta_key ) ? (string) $meta_key : '' );
	}

	/**
	 * @param mixed $meta_ids
	 * @param mixed $object_id
	 * @param mixed $meta_key
	 */
	public function onTermMetaDeleted( $meta_ids, $object_id, $meta_key ): void {
		$this->deleted( PostAbsent::TERM, is_numeric( $object_id ) ? (int) $object_id : 0, is_scalar( $meta_key ) ? (string) $meta_key : '' );
	}

	/** @param mixed $value */
	private function written( string $kind, int $id, string $key, $value ): void {
		if ( self::LANGS_META === $key ) {
			PostAbsent::setFlag( PostAbsent::SETS, true );
			$this->rebuild( $kind, $id, self::parseSet( $value ) );
		} elseif ( self::REDIRECTS_META === $key ) {
			PostAbsent::setFlag( PostAbsent::REDIRECTS, true );
			$this->rebuild( $kind, $id, $this->setOf( $kind, $id ), self::parseRedirects( $value ) );
		} elseif ( self::WRITTEN_META === $key ) {
			PostAbsent::setFlag( PostAbsent::WRITTEN, true );
			AutoMode::figureMoved(); // an object marked written in its language leaves the notice's figure
		}
	}

	private function deleted( string $kind, int $id, string $key ): void {
		if ( self::LANGS_META === $key ) {
			$this->rebuild( $kind, $id, null, array() );
			PostAbsent::setFlag( PostAbsent::SETS, $this->anyMeta( self::LANGS_META ), self::noMeta( self::LANGS_META ) );
		} elseif ( self::REDIRECTS_META === $key ) {
			$this->rebuild( $kind, $id, $this->setOf( $kind, $id ), array() );
			PostAbsent::setFlag( PostAbsent::REDIRECTS, $this->anyMeta( self::REDIRECTS_META ), self::noMeta( self::REDIRECTS_META ) );
		} elseif ( self::WRITTEN_META === $key ) {
			PostAbsent::setFlag( PostAbsent::WRITTEN, $this->anyMeta( self::WRITTEN_META ), self::noMeta( self::WRITTEN_META ) );
			AutoMode::figureMoved();
		}
	}

	/* ---------------------------------------------------------- rebuild -- */

	/**
	 * One object's rows from its set. A change is a change of what every page may link to (its 301, its hreflang,
	 * the menus and listings that carried it), so it is said the way a route change is said (changed()).
	 *
	 * @param string[]|null             $set
	 * @param array<string,string>|null $redirects
	 */
	public function rebuild( string $kind, int $id, ?array $set, ?array $redirects = null ): void {
		$fresh  = new Registry();
		$absent = null === $set ? array() : self::absentFrom( $set, self::enabledCodes( $fresh ) );
		$raw    = null !== $redirects ? $redirects : ( null !== $set && PostAbsent::has( PostAbsent::REDIRECTS ) ? $this->redirectsOf( $kind, $id ) : array() );
		$map    = null === $set || array() === $raw ? array() : self::normalizeRedirects( $set, $raw, $fresh );
		if ( $this->absent->replace( $kind, $id, $absent, $map ) ) {
			$this->changed();
		}
	}

	/**
	 * Every restricted object's rows, on a registry change; reads nothing until some object
	 * carried a set (the SETS bit). The registry is read fresh: only the instance that saved
	 * dropped its memo.
	 */
	public function rebuildAll(): void {
		if ( ! PostAbsent::has( PostAbsent::SETS ) ) {
			return;
		}
		global $wpdb;
		$fresh   = new Registry();
		$codes   = self::enabledCodes( $fresh );
		$has_red = PostAbsent::has( PostAbsent::REDIRECTS );
		$rows    = array();
		$sets    = 0;
		$reds    = 0;
		foreach ( array( PostAbsent::POST => array( $wpdb->postmeta, 'post_id' ), PostAbsent::TERM => array( $wpdb->termmeta, 'term_id' ) ) as $kind => [ $table, $column ] ) {
			$found = (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$column} AS id, meta_value FROM {$table} WHERE meta_key = %s", self::LANGS_META ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			if ( MemoryState::readFailed() ) {
				return; // unread is not «nothing is restricted»: what stands keeps standing
			}
			$rmap  = array();
			if ( $has_red ) {
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$column} AS id, meta_value FROM {$table} WHERE meta_key = %s", self::REDIRECTS_META ), ARRAY_A ) as $rrow ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					$parsed = self::parseRedirects( maybe_unserialize( $rrow['meta_value'] ?? '' ) );
					if ( array() !== $parsed ) {
						$rmap[ (int) $rrow['id'] ] = $parsed;
						++$reds;
					}
				}
				if ( MemoryState::readFailed() ) {
					return;
				}
			}
			foreach ( $found as $row ) {
				$set = self::parseSet( maybe_unserialize( $row['meta_value'] ?? '' ) );
				if ( null === $set ) {
					continue;
				}
				++$sets;
				$oid  = (int) $row['id'];
				$norm = isset( $rmap[ $oid ] ) ? self::normalizeRedirects( $set, $rmap[ $oid ], $fresh ) : array();
				foreach ( self::absentFrom( $set, $codes ) as $lang ) {
					$rows[] = isset( $norm[ $lang ] )
						? array( $lang, (string) $kind, $oid, $norm[ $lang ] )
						: array( $lang, (string) $kind, $oid );
				}
			}
		}
		if ( $this->absent->replaceAll( $rows ) ) {
			$this->changed();
		}
		PostAbsent::setFlag( PostAbsent::SETS, $sets > 0, self::noMeta( self::LANGS_META ) );
		if ( $has_red ) {
			PostAbsent::setFlag( PostAbsent::REDIRECTS, $reds > 0, self::noMeta( self::REDIRECTS_META ) );
		}
	}

	/* ------------------------------------------------------------ pure -- */

	/**
	 * A stored or submitted set as a list of codes, or null for «every language».
	 *
	 * @param mixed $value
	 * @return string[]|null
	 */
	public static function parseSet( $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}
		$out = array();
		foreach ( $value as $code ) {
			$code = is_scalar( $code ) ? Registry::sanitizeCode( (string) $code ) : '';
			if ( '' !== $code ) {
				$out[ $code ] = $code;
			}
		}
		return array() === $out ? null : array_values( $out );
	}

	/**
	 * A stored or submitted redirect map (`excluded => target`), sanitized and sorted; drops self-loops.
	 *
	 * @param mixed $value
	 * @return array<string,string>
	 */
	public static function parseRedirects( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $from => $to ) {
			if ( ! is_scalar( $from ) || ! is_scalar( $to ) ) {
				continue;
			}
			$f = Registry::sanitizeCode( (string) $from );
			$t = Registry::sanitizeCode( (string) $to );
			if ( '' !== $f && '' !== $t && $f !== $t ) {
				$out[ $f ] = $t;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Default 301 destination among $active codes: source language if active, else first live
	 * active language (matching Availability::landingLanguage()), else first active code.
	 *
	 * @param string[] $active enabled codes where the object exists, in registry order
	 */
	public static function defaultRedirectTarget( array $active, Registry $registry ): string {
		return self::defaultRedirectFrom( $registry->enabled(), $registry->default(), $active );
	}

	/**
	 * Pure variant of defaultRedirectTarget() for callers that already hold $enabled and $default.
	 *
	 * @param array<int,array<string,mixed>> $enabled
	 * @param array<string,mixed>            $default
	 * @param string[]                       $active
	 */
	public static function defaultRedirectFrom( array $enabled, array $default, array $active ): string {
		$source = is_scalar( $default['code'] ?? null ) ? (string) $default['code'] : '';
		if ( '' !== $source && in_array( $source, $active, true ) ) {
			return $source;
		}
		foreach ( $enabled as $lang ) {
			$c = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			if ( '' !== $c && in_array( $c, $active, true ) && ! empty( $lang['live'] ) ) {
				return $c;
			}
		}
		return $active[0] ?? '';
	}

	/**
	 * Keep only valid non-default overrides: excluded enabled language => active enabled language
	 * that differs from defaultRedirectTarget().
	 *
	 * @param string[]|null        $set
	 * @param array<string,string> $redirects
	 * @return array<string,string>
	 */
	public static function normalizeRedirects( ?array $set, array $redirects, Registry $registry ): array {
		if ( null === $set ) {
			return array();
		}
		$enabled = self::enabledCodes( $registry );
		$active  = array_values( array_intersect( $enabled, $set ) );
		$absent  = self::absentFrom( $set, $enabled );
		if ( count( $active ) < 2 || array() === $absent ) {
			return array();
		}
		$default = self::defaultRedirectTarget( $active, $registry );
		$out     = array();
		foreach ( self::parseRedirects( $redirects ) as $from => $to ) {
			if ( in_array( $from, $absent, true ) && in_array( $to, $active, true ) && $to !== $default ) {
				$out[ $from ] = $to;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * The languages of $codes an object with this set does not exist in.
	 *
	 * @param string[] $set
	 * @param string[] $codes
	 * @return string[]
	 */
	public static function absentFrom( array $set, array $codes ): array {
		return array_values( array_diff( $codes, $set ) );
	}

	/**
	 * @return string[] every enabled language code, in the registry's order
	 */
	public static function enabledCodes( Registry $registry ): array {
		$out = array();
		foreach ( $registry->enabled() as $lang ) {
			$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			if ( '' !== $code ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/** Is any row of this meta key left, on posts or on terms? One probe each. */
	private function anyMeta( string $key ): bool {
		global $wpdb;
		foreach ( array( $wpdb->postmeta, $wpdb->termmeta ) as $table ) {
			if ( null !== $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE meta_key = %s LIMIT 1", $key ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				return true;
			}
		}
		return false;
	}

	/**
	 * anyMeta()'s «none», as the condition the statement that clears the bit asks again
	 * (PostAbsent::setFlag()): a meta written after anyMeta() looked keeps the bit on.
	 */
	private static function noMeta( string $key ): string {
		global $wpdb;
		return (string) $wpdb->prepare( "NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s ) AND NOT EXISTS ( SELECT 1 FROM {$wpdb->termmeta} WHERE meta_key = %s )", $key, $key ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Where the content of a language changed: the sitemap is dropped and `zero_lingua/routes_changed` purges
	 * every cached page that may link to it — ONCE per request, at `shutdown`.
	 */
	private function changed(): void {
		if ( $this->announce_armed ) {
			return;
		}
		$this->announce_armed = true;
		add_action(
			'shutdown',
			function (): void {
				$this->announce_armed = false;
				Sitemap::purge();
				Hooks::action( 'zero_lingua/routes_changed' );
			}
		);
	}
}
