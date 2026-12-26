<?php
/**
 * Skeleton/placeholder tokenizer + content hashing.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

final class Hasher {

	/**
	 * What is protected inside a string: Etch expressions (`{{…}}`, `{…}`) and shortcodes (L4012), so a
	 * shortcode-only value has no letters left and prose around one keeps it intact.
	 */
	private const EXPR_RE = '/\{\{.*?\}\}|\{[^{}]*\}|\[\/?[a-zA-Z_][a-zA-Z0-9_:-]*(?:[^\]]*)?\]/s';

	/**
	 * Matches an injected placeholder token ⟦n⟧. Public because Resolver's placeholder-inertness guard scans for
	 * the same tokens (with byte offsets) before it will reinject.
	 */
	public const TOKEN_RE = '/\x{27E6}(\d+)\x{27E7}/u';

	/**
	 * Tokenize text into a skeleton + ordered list of original expressions.
	 *
	 * @param ?callable(string):bool $literal
	 * @return array{0:string,1:array<int,string>} [skeleton, placeholders]
	 */
	public function skeleton( string $text, ?callable $literal = null ): array {
		if ( false === strpbrk( $text, '{[' ) ) {
			return array( $text, array() );
		}
		$placeholders = array();

		$skeleton = preg_replace_callback(
			self::EXPR_RE,
			static function ( array $m ) use ( &$placeholders, $literal ): string {
				if ( null !== $literal && $literal( $m[0] ) ) {
					return $m[0];
				}
				$index                  = count( $placeholders );
				$placeholders[ $index ] = $m[0];
				return "\u{27E6}" . $index . "\u{27E7}";
			},
			$text
		);

		return array( $skeleton ?? $text, $placeholders );
	}

	/** Remove placeholder tokens, leaving only the literal text (for filtering). */
	public function stripTokens( string $skeleton ): string {
		if ( ! str_contains( $skeleton, "\u{27E6}" ) ) {
			return trim( $skeleton );
		}
		return trim( (string) preg_replace( self::TOKEN_RE, '', $skeleton ) );
	}

	/**
	 * Re-inject original expressions into a translated skeleton, or null if it cannot be restored
	 * exactly (the caller serves the source): a token where the source has none (a stored skeleton
	 * fed back as a live value), an index nobody offered, or a dropped placeholder.
	 *
	 * @param array<int,string> $placeholders
	 */
	public function reinject( string $translatedSkeleton, array $placeholders ): ?string {
		if ( empty( $placeholders ) ) {
			if ( ! str_contains( $translatedSkeleton, "\u{27E6}" ) ) {
				return $translatedSkeleton;
			}
			return preg_match( self::TOKEN_RE, $translatedSkeleton ) ? null : $translatedSkeleton;
		}

		$used     = array();
		$invented = false;
		$result   = preg_replace_callback(
			self::TOKEN_RE,
			static function ( array $m ) use ( $placeholders, &$used, &$invented ): string {
				$index = (int) $m[1];
				if ( ! array_key_exists( $index, $placeholders ) ) {
					$invented = true;
					return '';
				}
				$used[ $index ] = true;
				return $placeholders[ $index ];
			},
			$translatedSkeleton
		);

		// A PCRE failure (invalid UTF-8 in a stored translation) answers null, and the
		// unused-placeholder loop below would catch it anyway — but only by accident,
		// through an empty $used. Say it, so the accident is a decision.
		if ( null === $result || $invented ) {
			return null;
		}

		// Every original placeholder must appear in the translation.
		foreach ( array_keys( $placeholders ) as $index ) {
			if ( empty( $used[ $index ] ) ) {
				return null;
			}
		}

		return $result;
	}

	/** The content key: md5 of the skeleton in its identity form, the single choke point every hash passes (L14678). */
	public function hash( string $skeleton ): string {
		return md5( InlineHtml::identityForm( $skeleton ) );
	}

	/**
	 * Do two skeletons say the same under the content key's rule (identity forms equal after
	 * Extractor::unit()'s trim)? Asked of two translations in one key (Rekey::collide(), re-key,
	 * import). Here, beside hash(), so the normaliser keeps its single caller.
	 */
	public static function sameIdentity( string $a, string $b ): bool {
		return InlineHtml::identityForm( trim( $a ) ) === InlineHtml::identityForm( trim( $b ) );
	}

	/**
	 * Whether two skeletons carry the exact same placeholder token set (⟦n⟧) — the load-bearing parity rule that
	 * keeps a translation from dropping or inventing dynamic expressions.
	 */
	public static function placeholderParity( string $a, string $b ): bool {
		preg_match_all( self::TOKEN_RE, $a, $ma );
		preg_match_all( self::TOKEN_RE, $b, $mb );
		sort( $ma[0] );
		sort( $mb[0] );
		return $ma[0] === $mb[0];
	}

	/**
	 * Fold typographic quotes/dashes/ellipsis and collapse whitespace for `⟦n⟧` hole matching.
	 * Pure PHP, zero WP calls; JS twin: `feHoleNorm()` in assets/src/panel/text-pure.ts.
	 */
	public static function foldHoleText( string $text ): string {
		$text = (string) preg_replace( array( '/[\x{2018}\x{2019}\x{201A}\x{201B}\x{2032}]/u', '/[\x{201C}\x{201D}\x{201E}\x{201F}\x{2033}]|\x{AB}\s*|\s*\x{BB}/u', '/[\x{2013}\x{2014}]|-{2,3}/u', '/\x{2026}/u', '/(?<=\d)\x{D7}(?=\d)/u', '/\s+/u' ), array( "'", '"', '-', '...', 'x', ' ' ), $text );
		return trim( $text );
	}

	/**
	 * Regex matching rendered plain text against a plain skeleton holding `⟦n⟧` holes
	 * (tags already stripped, whitespace collapsed). JS twin: `feHoleSpec()` in shared.js.
	 */
	public static function holePattern( string $text, bool $anchored = true ): ?string {
		$text = self::foldHoleText( $text );
		if ( ! str_contains( $text, "\u{27E6}" ) ) {
			return null;
		}
		$parts = preg_split( self::TOKEN_RE, $text );
		if ( ! is_array( $parts ) || count( $parts ) < 2 || 1 !== preg_match( '/\p{L}/u', implode( '', $parts ) ) ) {
			return null;
		}
		$last = count( $parts ) - 1;
		$segs = array();
		foreach ( $parts as $i => $p ) {
			$segs[] = $i < $last ? Elision::holePartPattern( $p ) : (string) preg_replace( '/\s+/u', '\\s+', preg_quote( $p, '/' ) );
		}
		$body = implode( $anchored ? '(.{0,80}?)' : '([^¦]{0,80}?)', $segs );
		return '/' . ( $anchored ? '^' : '' ) . $body . ( $anchored ? '$' : '' ) . '/us';
	}
}
