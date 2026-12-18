<?php
/**
 * ONE `_n()` IS ONE CORRECTION: String Translation keeps an `_n()`'s singular and plural as two strings, and
 * Frontend\TextGate serves `_n()` by the singular, its forms joined by NUL.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Translate\TextCatalog;

final class Plurals {

	/**
	 * $rows with each `_n()` the domains' code declares joined; a form ST did not translate is
	 * its `.mo` text in ST, else the msgid, as WPML printed it.
	 *
	 * @param list<array{context:string,name:string,source:string,source_language:string,gettext_context:string,package_kind:string,lang:string,text:string}> $rows Source::manualStringRows()
	 * @return list<array{context:string,name:string,source:string,source_language:string,gettext_context:string,package_kind:string,lang:string,text:string}>
	 */
	public static function fromSite( array $rows, Source $wpml, TextCatalog $catalog ): array {
		return self::join( $rows, self::declared( $rows, $catalog ), static fn( string $d, string $c, string $msgid, string $lang ): string => $wpml->gettextTranslations( $d, $msgid, $c )[ $lang ] ?? $msgid );
	}

	/**
	 * Each pair in $plurals (domain => context => plural => singular) becomes one row per language
	 * under the singular, its text «one\0many»; a form with no row is $other's. Pure.
	 *
	 * @param list<array{context:string,name:string,source:string,source_language:string,gettext_context:string,package_kind:string,lang:string,text:string}> $rows
	 * @param array<string,array<string,array<string,string>>>                                                                                                 $plurals
	 * @param callable(string,string,string,string):string                                                                                                     $other domain, context, msgid, lang
	 * @return list<array{context:string,name:string,source:string,source_language:string,gettext_context:string,package_kind:string,lang:string,text:string}>
	 */
	public static function join( array $rows, array $plurals, callable $other ): array {
		$out = array();
		/** @var array<string,array{row:array{context:string,name:string,source:string,source_language:string,gettext_context:string,package_kind:string,lang:string,text:string},plural:string,one:?string,many:?string}> $joint */
		$joint = array();
		foreach ( $rows as $row ) {
			$pairs  = $plurals[ $row['context'] ][ $row['gettext_context'] ] ?? array();
			$single = $pairs[ $row['source'] ] ?? null; // this row is a plural
			$plural = array_search( $row['source'], $pairs, true );
			$plural = false === $plural ? null : (string) $plural;
			if ( Source::STRING_GETTEXT !== Source::stringKind( $row ) || ( null === $single && null === $plural ) ) {
				$out[] = $row;
				continue;
			}
			$key             = implode( "\0", array( $row['context'], $row['gettext_context'], $single ?? $row['source'], $row['lang'] ) );
			$joint[ $key ] ??= array(
				'row'    => array_merge( $row, array( 'source' => $single ?? $row['source'], 'name' => md5( $single ?? $row['source'] ) ) ),
				'plural' => $plural ?? $row['source'],
				'one'    => null,
				'many'   => null,
			);
			if ( null === $single ) {
				$joint[ $key ]['one'] = $row['text'];
			} else {
				$joint[ $key ]['many'] = $row['text'];
			}
		}
		foreach ( $joint as $j ) {
			$row         = $j['row'];
			$one         = $j['one'] ?? $other( $row['context'], $row['gettext_context'], $row['source'], $row['lang'] );
			$many        = $j['many'] ?? $other( $row['context'], $row['gettext_context'], $j['plural'], $row['lang'] );
			$row['text'] = $one . "\0" . $many;
			$out[]       = $row;
		}
		return $out;
	}

	/**
	 * The `_n()` pairs the code of each domain ST holds gettext texts of declares, from
	 * TextCatalog's scan of its files: domain => context => plural => singular.
	 *
	 * @param list<array{context:string,name:string,source:string,source_language:string,gettext_context:string,package_kind:string,lang:string,text:string}> $rows
	 * @return array<string,array<string,array<string,string>>>
	 */
	private static function declared( array $rows, TextCatalog $catalog ): array {
		$wanted = array_flip( array_column( array_filter( $rows, static fn( array $r ): bool => Source::STRING_GETTEXT === Source::stringKind( $r ) ), 'context' ) );
		$out    = array();
		foreach ( array() === $wanted ? array() : $catalog->domains() as $info ) {
			if ( ! isset( $wanted[ $info['domain'] ] ) || '' === $info['path'] || ! is_dir( $info['path'] ) ) {
				continue;
			}
			foreach ( TextCatalog::files( $info['path'] ) as $file ) {
				$src = (string) @file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- a file gone mid-scan is skipped.
				foreach ( str_ends_with( $file, '.php' ) ? TextCatalog::fromPhp( $src, $info['domain'] ) : TextCatalog::fromJs( $src, $info['domain'] ) as [ $context, $msgid, $plural ] ) {
					if ( null !== $plural && $plural !== $msgid ) {
						$out[ $info['domain'] ][ $context ][ $plural ] = $msgid;
					}
				}
			}
		}
		return $out;
	}
}
