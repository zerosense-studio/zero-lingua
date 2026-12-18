<?php
/**
 * Make another language the source (L26709): the text stays, its label changes. Never a target (swapping one
 * is 0.13) (L26555).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Source;

use ZeroLingua\Admin\Settings;
use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Catalog;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Seo\StoreRepair;
use ZeroLingua\Store\LanguageRename;
use ZeroLingua\Store\TextIndex;
use ZeroLingua\Store\TranslationMemory;

final class SourceSwitch {

	public function __construct(
		private readonly Registry $registry,
		private readonly RoutesCollector $routes_collector,
		private readonly TranslationMemory $tm,
		private readonly UrlBases $bases,
		private readonly Settings $settings
	) {}

	/**
	 * The same code only lines WPLANG up.
	 *
	 * @return array<string,mixed> fresh snapshot, plus `refused` when nothing changed
	 */
	public function set( string $code ): array {
		$code   = Registry::sanitizeCode( $code );
		$source = $this->registry->default();
		$old    = is_scalar( $source['code'] ?? null ) ? (string) $source['code'] : '';
		$entry  = $code === $old ? $source : Catalog::entry( $code );
		$why    = '';
		if ( null === $entry || '' === $code ) {
			$why = __( 'Unknown language.', 'zero-lingua' );
		} elseif ( $code !== $old && null !== $this->registry->get( $code ) ) {
			/* translators: %s: a language's name, such as Polski */
			$native = is_scalar( $entry['native_name'] ?? null ) ? (string) $entry['native_name'] : $code;
			$why    = sprintf( __( '%s is one of the languages you translate into. Remove it from the languages first, then make it the source.', 'zero-lingua' ), $native );
		} elseif ( $code !== $old && in_array( $code, array_column( $this->registry->all(), 'prefix' ), true ) ) {
			/* translators: %s: a URL prefix, such as pl */
			$why = sprintf( __( 'Another language already uses the /%s/ prefix. Change its prefix first.', 'zero-lingua' ), $code );
		}
		// WordPress' own locale when it already is this language (its region kept), else the catalog's.
		$wplang        = get_option( 'WPLANG', '' );
		$wp            = is_string( $wplang ) && '' !== $wplang ? $wplang : 'en_US';
		$source_locale = is_scalar( $source['locale'] ?? null ) ? (string) $source['locale'] : $code;
		$entry_locale  = is_array( $entry ) && is_scalar( $entry['locale'] ?? null ) ? (string) $entry['locale'] : '';
		$locale        = $code === $old ? $source_locale : ( ( Catalog::forLocale( $wp )['code'] ?? '' ) === $code ? $wp : $entry_locale );
		if ( '' === $why && ! $this->settings->setSiteLocale( $locale ) ) {
			// translators: %s is a WordPress locale, e.g. "es_MX".
			$why = sprintf( __( 'WordPress could not download its %s language pack (this server does not allow it, or WordPress.org did not answer). Nothing changed.', 'zero-lingua' ), $locale );
		}
		if ( '' !== $why || $code === $old || null === $entry ) {
			return $this->settings->snapshot() + ( '' === $why ? array() : array( 'refused' => $why ) );
		}

		$this->rename( $old, $code );
		$this->registry->update(
			static function ( array $langs ) use ( $old, $code, $entry, $locale ): array {
				foreach ( $langs as &$lang ) {
					if ( ( $lang['code'] ?? null ) === $old ) {
						// The hreflang set by hand named the old language: back to automatic.
						$lang = array_merge( $lang, $entry, array( 'locale' => $locale, 'prefix' => $entry['code'] ?? $code, 'hreflang' => '' ) );
					}
				}
				unset( $lang );
				return $langs;
			}
		);
		$cells = $this->bases->byKind();
		foreach ( $cells as $kind => $langs ) {
			$cells[ $kind ] = array_combine( array_map( static fn( $l ): string => (string) $l === $old ? $code : (string) $l, array_keys( $langs ) ), $langs );
		}
		$this->bases->saveByKind( $cells );
		// The default-language bases' rewrite rules are built again on the next request.
		update_option( Persisted::URL_BASES_RULES, '', true );
		$this->routes_collector->rebuildAll();
		if ( $this->registry->defaultPrefixed() ) {
			Hooks::action( 'zero_lingua/routes_changed' );
			( new StoreRepair() )->run( 'stored with the source language prefix that just changed' );
		}
		Hooks::action( 'zero_lingua/languages_changed', $code, true );
		return $this->settings->snapshot();
	}

	/** What was kept under $old: the corrections and their marks, and every restricted set. */
	private function rename( string $old, string $new ): void {
		global $wpdb;
		( new LanguageRename( $this->tm->setAside(), $this->tm->history() ) )->move( $old, $new );
		Lock::around( 'zl_text_index_', static fn() => TextIndex::store( self::renamed( TextIndex::full(), $old, $new ) ) );
		foreach ( array( 'post' => $wpdb->postmeta, 'term' => $wpdb->termmeta ) as $type => $table ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT {$type}_id FROM {$table} WHERE meta_key = %s AND meta_value LIKE %s", ContentLanguages::LANGS_META, '%' . $wpdb->esc_like( '"' . $old . '"' ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			foreach ( array_map( 'intval', $ids ) as $id ) {
				$set = ContentLanguages::parseSet( get_metadata( $type, $id, ContentLanguages::LANGS_META, true ) );
				if ( null !== $set ) {
					update_metadata( $type, $id, ContentLanguages::LANGS_META, array_values( array_unique( array_map( static fn( string $c ): string => $c === $old ? $new : $c, $set ) ) ) );
				}
			}
		}
	}

	/**
	 * $tree with every leaf keyed $old (a language: leaves are 1|0) keyed $new.
	 *
	 * @param array<int|string,mixed> $tree
	 * @return array<int|string,mixed>
	 */
	private static function renamed( array $tree, string $old, string $new ): array {
		foreach ( $tree as $key => $value ) {
			if ( is_array( $value ) ) {
				$tree[ $key ] = self::renamed( $value, $old, $new );
			} elseif ( (string) $key === $old ) {
				$tree[ $new ] = $value;
				unset( $tree[ $old ] );
			}
		}
		return $tree;
	}
}
