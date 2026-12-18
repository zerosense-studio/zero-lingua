<?php
/**
 * Texts a plugin fills from a printf template (`checkbox for %s`): the seam sees each copy as untranslated,
 * while the one thing to translate is the template.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

use ZeroLingua\Core\Persisted;

final class GettextTemplates {

	/** The kept templates: body => the last time a page printed it. */
	public const OPTION = Persisted::SEAM_TEMPLATES;

	/** A printf conversion; `%%` is split out first as the literal it is. */
	private const PRINTF = '/%%|%(?:\d+\$)?[-+ 0\'#]*\d*(?:\.\d+)?[bcdeEfFgGosuxX]/';

	/**
	 * The regex BODY a template's filled-in copies match, or null when it is no template (no
	 * placeholder, or fewer than two words of three letters of its own). Pure.
	 */
	public static function body( string $template ): ?string {
		$template = html_entity_decode( $template, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$parts    = array( '' );
		$holes    = 0;
		$offset   = 0;
		if ( false !== preg_match_all( self::PRINTF, $template, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[0] as [ $token, $at ] ) {
				$parts[ count( $parts ) - 1 ] .= substr( $template, $offset, $at - $offset );
				$offset                        = $at + strlen( $token );
				if ( '%%' === $token ) {
					$parts[ count( $parts ) - 1 ] .= '%';
					continue;
				}
				$parts[] = '';
				++$holes;
			}
		}
		$parts[ count( $parts ) - 1 ] .= substr( $template, $offset );
		if ( 0 === $holes || preg_match_all( '/\p{L}{3,}/u', implode( ' ', $parts ) ) < 2 ) {
			return null;
		}
		return implode( '(.+?)', array_map( static fn( string $p ): string => preg_quote( self::normalize( $p, false ), '/' ), $parts ) );
	}

	/**
	 * The bodies of every template among $texts, deduplicated. Pure.
	 *
	 * @param iterable<string> $texts
	 * @return list<string>
	 */
	public static function bodies( iterable $texts ): array {
		$out = array();
		foreach ( $texts as $text ) {
			if ( str_contains( (string) $text, '%' ) ) {
				$body = self::body( (string) $text );
				if ( null !== $body ) {
					$out[ $body ] = true;
				}
			}
		}
		return array_keys( $out );
	}

	/**
	 * Whether $text is a filled-in copy of one of $bodies — one combined match. Pure.
	 *
	 * @param list<string> $bodies
	 */
	public static function matches( string $text, array $bodies ): bool {
		if ( array() === $bodies ) {
			return false;
		}
		$text = self::text( $text );
		$hit  = @preg_match( '/^(?:' . implode( '|', $bodies ) . ')$/su', $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- too large to compile: asked one by one below.
		if ( false !== $hit ) {
			return 1 === $hit;
		}
		return null !== self::which( $text, $bodies );
	}

	/**
	 * The body $text is a copy of, or null. Pure.
	 *
	 * @param list<string> $bodies
	 */
	public static function which( string $text, array $bodies ): ?string {
		$text = self::text( $text );
		foreach ( $bodies as $body ) {
			if ( 1 === @preg_match( '/^' . $body . '$/su', $text ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a body that does not compile matches nothing.
				return $body;
			}
		}
		return null;
	}

	/** @return list<string> the bodies the seam refuses by */
	public static function stored(): array {
		$kept = get_option( self::OPTION );
		return is_array( $kept ) ? array_values( array_map( 'strval', array_keys( $kept ) ) ) : array();
	}

	/** A seam text as a template's copy is compared: ⟦n⟧ markup gone, whitespace one space. */
	private static function text( string $text ): string {
		return self::normalize( (string) preg_replace( '/⟦\d+⟧/u', '', $text ), true );
	}

	private static function normalize( string $text, bool $trim ): string {
		$text = (string) preg_replace( '/\s+/u', ' ', $text );
		return $trim ? trim( $text ) : $text;
	}
}
