<?php
/**
 * Contextual Romance elision before dynamic `⟦n⟧` placeholders (`de ⟦0⟧` + `Eivissa` → `d'Eivissa`)
 * and explicit `<full>/<elided>⟦n⟧` variant notation in any language. Pure PHP: zero WordPress calls.
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

final class Elision {

	/** Unevaluated host expressions (`{…}`, `{{…}}`, `[shortcode]`) wait for `afterExpressions()`. */
	private const EXPR_RE = '/^(?:\{\{.*?\}\}|\{[^{}]*\}|\[\/?[a-zA-Z_][a-zA-Z0-9_:-]*(?:[^\]]*)?\])$/s';

	/** Inline opening HTML tags allowed between an elidable particle and `⟦n⟧` (or inside `⟦n⟧`). */
	private const INLINE_OPEN_RE = '(?:<(?:a|abbr|b|cite|code|em|i|mark|q|s|small|span|strong|sub|sup|time|u)\b[^>]*>)*';

	/** Single-letter Romance vowel words (`qu'à`, `n'y`, `d'a`). */
	private const ONE_LETTER_VOWELS = array( 'a' => true, 'à' => true, 'e' => true, 'è' => true, 'i' => true, 'o' => true, 'u' => true, 'y' => true );

	/** Explicit `<full>/<elided>` pairs (`lower_full => lower_elided_stem`) recognized in any language. */
	private const EXPLICIT_PAIRS = array(
		'de' => 'd', 'di' => 'd', 'da' => 'd', 'do' => 'd', 'el' => 'l', 'il' => 'l', 'la' => 'l', 'le' => 'l',
		'lo' => 'l', 'li' => 'l', 'gli' => 'gl', 'una' => 'un', 'que' => 'qu', 'che' => 'ch', 'ne' => 'n', 'se' => 's',
		'si' => 's', 'je' => 'j', 'me' => 'm', 'mi' => 'm', 'te' => 't', 'ti' => 't', 'ce' => 'c', 'ci' => 'c',
		'vi' => 'v', 'del' => 'dell', 'dello' => 'dell', 'della' => 'dell', 'al' => 'all', 'allo' => 'all',
		'alla' => 'all', 'dal' => 'dall', 'dallo' => 'dall', 'dalla' => 'dall', 'nel' => 'nell', 'nello' => 'nell',
		'nella' => 'nell', 'sul' => 'sull', 'sullo' => 'sull', 'sulla' => 'sull', 'bello' => 'bell', 'bella' => 'bell',
		'quello' => 'quell', 'quella' => 'quell', 'questo' => 'quest', 'questa' => 'quest', 'santo' => 'sant',
		'santa' => 'sant', 'jusque' => 'jusqu', 'puisque' => 'puisqu', 'lorsque' => 'lorsqu', 'quoique' => 'quoiqu',
	);

	/** Automatic Romance particles (`lang => [lower_particle => lower_stem]`). */
	private const AUTO_PARTICLES = array(
		'ca' => array( 'de' => 'd', 'el' => 'l', 'la' => 'l' ),
		'fr' => array( 'de' => 'd', 'le' => 'l', 'la' => 'l', 'que' => 'qu', 'ne' => 'n', 'se' => 's', 'je' => 'j', 'me' => 'm', 'te' => 't', 'ce' => 'c', 'jusque' => 'jusqu' ),
		'it' => array( 'lo' => 'l', 'la' => 'l', 'di' => 'd', 'una' => 'un' ),
	);

	/** Catalan feminine nouns with unaccented but stressed initial `(h)i`/`(h)u` where `la` → `l'`. */
	private const CA_STRESSED_IU = array( 'illa' => true, 'illes' => true, 'ungla' => true, 'ungles' => true, 'urna' => true, 'urnes' => true, 'urpa' => true, 'urpes' => true );

	/** French words starting with aspirate `h` (or non-eliding vowels/glides) that block elision. */
	private const FR_NON_ELIDING_EXACT = array( 'héros' => true, 'heros' => true, 'huit' => true, 'huitième' => true, 'huitièmes' => true, 'huitieme' => true, 'huitiemes' => true, 'onze' => true, 'onzième' => true, 'onzièmes' => true, 'oui' => true, 'ouistiti' => true, 'ouistitis' => true, 'uhlan' => true, 'uhlans' => true );

	/** French aspirate-`h` and consonantal-`y` word stems. */
	private const FR_NON_ELIDING_PREFIXES = array(
		'haut', 'hall', 'halte', 'hamac', 'hamburger', 'hambourg', 'hameau', 'hamster', 'hanche',
		'handicap', 'hangar', 'hanovre', 'hanter', 'harcel', 'hardi', 'hareng', 'haricot', 'harnais', 'harpe',
		'hasard', 'hâte', 'hatif', 'hâtif', 'hausse', 'havane', 'havre', 'haye', 'hibou', 'hideu', 'hiérarch',
		'hippie', 'hisser', 'hobby', 'hockey', 'holland', 'homard', 'honduras', 'hongr', 'honte', 'hoquet',
		'horde', 'hors', 'hotte', 'houblon', 'houle', 'housse', 'hublot', 'huée', 'huguenot', 'hulul', 'humer',
		'hurl', 'hussard', 'hutte', 'yacht', 'yaourt', 'yard', 'yeti', 'yéti', 'yen', 'yoga', 'yogourt',
		'yougoslav', 'yucca',
	);

	private static ?Hasher $hasher = null;

	/** Pure static utility. */
	private function __construct() {}

	private static function hasher(): Hasher {
		return self::$hasher ??= new Hasher();
	}

	/** Whether automatic Romance elision rules apply to `$lang` (`ca`, `fr`, `it`). */
	public static function isRomance( string $lang ): bool {
		return '' !== self::romanceCode( $lang );
	}

	/**
	 * Rewrite elidable particles before `⟦n⟧` in `$skeleton`, then reinject `$placeholders`.
	 *
	 * @param array<int,string> $placeholders
	 */
	public static function reinject( string $skeleton, array $placeholders, string $lang = '' ): ?string {
		if ( array() !== $placeholders ) {
			$skeleton = self::prepareSkeleton( $skeleton, $placeholders, $lang );
		}
		return self::hasher()->reinject( $skeleton, $placeholders );
	}

	/**
	 * Resolve explicit `<full>/<elided>⟦n⟧` variants (any language) and automatic Romance elisions.
	 * @param array<int,string> $placeholders
	 */
	public static function prepareSkeleton( string $skeleton, array $placeholders, string $lang = '' ): string {
		if ( array() === $placeholders || ! str_contains( $skeleton, "\u{27E6}" ) ) {
			return $skeleton;
		}
		$romance = self::romanceCode( $lang );
		if ( '' === $romance && ! str_contains( $skeleton, '/' ) ) {
			return $skeleton;
		}
		if ( ! preg_match_all( Hasher::TOKEN_RE, $skeleton, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $skeleton;
		}
		$apos = str_contains( $skeleton, "\u{2019}" ) ? "\u{2019}" : "'";
		for ( $i = count( $matches[0] ) - 1; $i >= 0; --$i ) {
			$idx = (int) $matches[1][ $i ][0];
			$off = (int) $matches[0][ $i ][1];
			if ( ! array_key_exists( $idx, $placeholders ) ) {
				continue;
			}
			$raw = $placeholders[ $idx ];
			if ( 1 === preg_match( self::EXPR_RE, trim( $raw ) ) ) {
				continue;
			}
			$spoken   = self::spokenSample( $raw, substr( $skeleton, $off + strlen( $matches[0][ $i ][0] ) ), $placeholders );
			$prefix   = substr( $skeleton, 0, $off );
			$rewrote  = self::rewritePrefix( $prefix, $spoken, $romance, $apos, false );
			$skeleton = $rewrote . substr( $skeleton, $off );
		}
		return $skeleton;
	}

	/**
	 * Resolve elision after deferred expressions (`{post_title}`, `{this.title}`, `[shortcode]`)
	 * have been expanded into `$rendered`. Preserves every non-particle byte in `$rendered`.
	 */
	public static function afterExpressions( string $template, string $rendered, string $lang = '' ): string {
		if ( '' === $template || '' === $rendered || $template === $rendered ) {
			return $rendered;
		}
		$romance = self::romanceCode( $lang );
		if ( '' === $romance && ! str_contains( $template, '/' ) ) {
			return $rendered;
		}
		[ $skel, $exprs ] = self::hasher()->skeleton( $template );
		if ( array() === $exprs || ! self::hasCandidateBeforeHole( $skel, $romance ) ) {
			return $rendered;
		}
		$parts = preg_split( Hasher::TOKEN_RE, $skel );
		if ( ! is_array( $parts ) || count( $parts ) < 2 ) {
			return $rendered;
		}
		$sub = array();
		foreach ( $parts as $i => $lit ) {
			$sub[] = '(' . self::literalPattern( $lit ) . ')';
			if ( $i < count( $parts ) - 1 ) {
				$sub[] = '(.*?)';
			}
		}
		if ( 1 !== preg_match( '/\A' . implode( '', $sub ) . '\z/su', $rendered, $m ) ) {
			return $rendered;
		}
		$holes    = count( $parts ) - 1;
		$all_lits = '';
		for ( $i = 0; $i <= $holes; ++$i ) {
			$all_lits .= $m[ 1 + ( 2 * $i ) ];
		}
		$apos = self::detectApostrophe( $all_lits, str_contains( $template, "\u{2019}" ) ? "\u{2019}" : "'" );
		$out  = '';
		for ( $i = 0; $i < $holes; ++$i ) {
			$lit_actual = $m[ 1 + ( 2 * $i ) ];
			$val_actual = $m[ 2 + ( 2 * $i ) ];
			$local_apos = self::detectApostrophe( $lit_actual, $apos );
			$out        = self::rewritePrefix( $out . $lit_actual, $val_actual, $romance, $local_apos, true ) . $val_actual;
		}
		return $out . $m[ 1 + ( 2 * $holes ) ];
	}

	/**
	 * True when `$skeleton` still holds an explicit pair or Romance particle before a `[shortcode]` token.
	 *
	 * @param array<int,string> $placeholders
	 */
	public static function needsDeferredShortcode( string $skeleton, array $placeholders, string $lang = '' ): bool {
		if ( array() === $placeholders || ! str_contains( $skeleton, "\u{27E6}" ) ) {
			return false;
		}
		$romance = self::romanceCode( $lang );
		if ( '' === $romance && ! str_contains( $skeleton, '/' ) ) {
			return false;
		}
		if ( ! preg_match_all( Hasher::TOKEN_RE, $skeleton, $matches, PREG_OFFSET_CAPTURE ) ) {
			return false;
		}
		foreach ( $matches[0] as $i => $match ) {
			$raw = trim( (string) ( $placeholders[ (int) $matches[1][ $i ][0] ] ?? '' ) );
			if ( ! str_starts_with( $raw, '[' ) || 1 !== preg_match( self::EXPR_RE, $raw ) ) {
				continue;
			}
			if ( self::prefixHasCandidate( substr( $skeleton, 0, (int) $match[1] ), $romance ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Regex fragment for a `Hasher::holePattern()` literal part preceding `⟦n⟧`, matching both
	 * un-elided (`de València`) and elided (`d'Eivissa`) outputs on the rendered page.
	 */
	public static function holePartPattern( string $part ): string {
		$explicit_re = '/^(.*?(?<![\p{L}\p{N}\'\x{2019}\/_-]))(?:(\p{L}+)\/(\p{L}+)[\'\x{2019}]|(\p{L}+)[\'\x{2019}]\/(\p{L}+))\s*$/u';
		if ( 1 === preg_match( $explicit_re, $part, $m ) ) {
			$m2   = $m[2] ?? '';
			$full = '' !== $m2 ? $m2 : ( $m[5] ?? '' );
			$stem = '' !== $m2 ? ( $m[3] ?? '' ) : ( $m[4] ?? '' );
			if ( self::isExplicitPair( $full, $stem ) ) {
				[ $unelided, $elided ] = self::explicitForms( $full, $stem, "'" );
				$head                  = (string) preg_replace( '/\s+/u', '\\s+', preg_quote( $m[1], '/' ) );
				$elided_re             = str_replace( "'", "['\\x{2019}]", preg_quote( $elided, '/' ) );
				return $head . '(?:' . preg_quote( $unelided, '/' ) . '\\s+|' . $elided_re . ')';
			}
		}
		$auto_re = '/^(.*?(?<![\p{L}\p{N}\'\x{2019}\/_-]))(\p{L}+)\s+$/u';
		if ( 1 === preg_match( $auto_re, $part, $m ) ) {
			$low  = mb_strtolower( $m[2], 'UTF-8' );
			$stem = self::AUTO_PARTICLES['ca'][ $low ] ?? self::AUTO_PARTICLES['fr'][ $low ] ?? self::AUTO_PARTICLES['it'][ $low ] ?? null;
			if ( null !== $stem ) {
				$head      = (string) preg_replace( '/\s+/u', '\\s+', preg_quote( $m[1], '/' ) );
				$elided    = self::applyCase( $m[2], $stem, "'" );
				$elided_re = str_replace( "'", "['\\x{2019}]", preg_quote( $elided, '/' ) );
				return $head . '(?:' . preg_quote( $m[2], '/' ) . '\\s+|' . $elided_re . ')';
			}
		}
		return (string) preg_replace( '/\s+/u', '\\s+', preg_quote( $part, '/' ) );
	}

	/** Rewrite the trailing particle of `$prefix` right before a dynamic value `$spoken`. */
	private static function rewritePrefix( string $prefix, string $spoken, string $family, string $apos, bool $allow_ent_apos ): string {
		$apos_re     = $allow_ent_apos ? "(?:['\x{2019}]|&rsquo;|&apos;|&#0*39;|&#x0*27;|&#0*8217;|&#x0*2019;)" : "['\x{2019}]";
		$explicit_re = '/(?<![\p{L}\p{N}\'\x{2019}\/_-])(?:(\p{L}+)\/(\p{L}+)(' . $apos_re . ')|(\p{L}+)(' . $apos_re . ')\/(\p{L}+))([ \t\x{00A0}]*)(' . self::INLINE_OPEN_RE . ')$/iu';
		if ( 1 === preg_match( $explicit_re, $prefix, $m, PREG_OFFSET_CAPTURE ) ) {
			$before   = substr( $prefix, 0, (int) $m[0][1] );
			$full     = '' !== $m[1][0] ? $m[1][0] : $m[6][0];
			$stem     = '' !== $m[1][0] ? $m[2][0] : $m[4][0];
			$use_apos = $allow_ent_apos ? ( '' !== $m[1][0] ? $m[3][0] : $m[5][0] ) : $apos;
			$tags     = $m[8][0];
			if ( ! self::inNonProseTag( $before ) && self::isExplicitPair( $full, $stem ) ) {
				[ $unelided, $elided ] = self::explicitForms( $full, $stem, $use_apos );
				$upper                 = mb_strlen( $unelided, 'UTF-8' ) > 1 && self::isAllCaps( $unelided );
				$elides                = self::shouldElide( $spoken, '' === $family ? 'romance' : $family, mb_strtolower( $full, 'UTF-8' ), true, $upper );
				return $before . ( $elides ? $elided . $tags : $unelided . ' ' . $tags );
			}
		}
		if ( '' === $family ) {
			return $prefix;
		}
		$auto_re = '/(?<![\p{L}\p{N}\'\x{2019}\/_-])(\p{L}+)([ \t\x{00A0}]+)(' . self::INLINE_OPEN_RE . ')$/u';
		if ( 1 !== preg_match( $auto_re, $prefix, $m, PREG_OFFSET_CAPTURE ) ) {
			return $prefix;
		}
		$before = substr( $prefix, 0, (int) $m[0][1] );
		$word   = $m[1][0];
		$low    = mb_strtolower( $word, 'UTF-8' );
		$stem   = self::AUTO_PARTICLES[ $family ][ $low ] ?? null;
		if ( null === $stem || self::inNonProseTag( $before ) ) {
			return $prefix;
		}
		if ( ! self::shouldElide( $spoken, $family, $low, false, self::isAllCaps( $word ) ) ) {
			return $prefix;
		}
		return $before . self::applyCase( $word, $stem, $apos ) . $m[3][0];
	}

	/**
	 * Extract spoken text at `⟦n⟧`; only peeks past `⟦n⟧` when `$raw` is inline opening tag(s).
	 * @param array<int,string> $placeholders
	 */
	private static function spokenSample( string $raw, string $after, array $placeholders ): string {
		if ( '' !== $raw && 1 === preg_match( '/\A(?:' . self::INLINE_OPEN_RE . ')+\z/u', $raw ) ) {
			$rest = (string) preg_replace_callback(
				Hasher::TOKEN_RE,
				static fn( array $m ): string => $placeholders[ (int) $m[1] ] ?? '',
				substr( $after, 0, 120 )
			);
			return $raw . $rest;
		}
		return $raw;
	}

	/** Decide whether `$spoken` starts with an elision-triggering vowel, mute `h`, or explicit numeral. */
	private static function shouldElide( string $spoken, string $family, string $particle, bool $explicit, bool $particle_upper ): bool {
		$stripped = (string) preg_replace( '/\A(?:<!--.*?-->|<[^>]+>)+/us', '', $spoken );
		if ( '' === $stripped || 1 === preg_match( '/\A(?:[\s\p{Z}\x{00A0}]|&(?:nbsp|#0*160|#x0*a0);)/iu', $stripped ) ) {
			return false;
		}
		$decoded = html_entity_decode( $stripped, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( '' === $decoded || 1 === preg_match( '/\A[\s\p{Z}\x{00A0}]/u', $decoded ) ) {
			return false;
		}
		if ( $explicit && 1 === preg_match( '/\A(11|1|8)(?![\p{L}\d.,])/u', $decoded, $dm ) ) {
			if ( 'ca' === $family ) {
				return ( '1' === $dm[1] && 'la' !== $particle ) || '11' === $dm[1];
			}
			return 'it' === $family || 'romance' === $family;
		}
		if ( 1 !== preg_match( '/\A(\p{L}+)/u', $decoded, $m ) ) {
			return false;
		}
		$word = $m[1];
		$w    = mb_strtolower( $word, 'UTF-8' );
		$len  = mb_strlen( $word, 'UTF-8' );
		if ( $len < 2 ) {
			if ( ! isset( self::ONE_LETTER_VOWELS[ $w ] ) || ( ! $particle_upper && self::isAllCaps( $word ) ) ) {
				return false;
			}
		} elseif ( ! $particle_upper && ! $explicit && $len < 4 && ! in_array( $w, array( 'onu', 'iva' ), true ) && self::isAllCaps( $word ) ) {
			return false;
		}
		if ( 'ca' === $family ) {
			return self::elidesCatalan( $w, $particle );
		}
		if ( 'fr' === $family ) {
			return self::elidesFrench( $w );
		}
		if ( 'it' === $family ) {
			return self::elidesItalian( $w, $particle, $explicit );
		}
		return 1 === preg_match( '/\Ah?[aeiouàáâäèéêëìíîïòóôöùúûüæœ]/u', $w )
			&& 1 !== preg_match( '/\Ah?[iu][aeiouàáâäèéêëìíîïòóôöùúûü]/u', $w )
			&& ! self::isFrenchNonEliding( $w );
	}

	/** Catalan (`ca*`): `de`/`el` before vowel or mute `h` (no rising diphthongs); `la` skips unstressed `(h)i`/`(h)u`. */
	private static function elidesCatalan( string $w, string $particle ): bool {
		if ( 1 !== preg_match( '/\Ah?[aeiouàáèéíïòóúü]/u', $w ) ) {
			return false;
		}
		if ( 1 === preg_match( '/\Ah?[iu][aeiouàáèéíïòóúü]/u', $w ) ) {
			return false;
		}
		if ( 'la' === $particle ) {
			if ( 'una' === $w || 'ira' === $w || 'host' === $w ) {
				return false;
			}
			if ( 1 === preg_match( '/\Ah?[iu]/u', $w ) ) {
				return isset( self::CA_STRESSED_IU[ $w ] );
			}
		}
		return true;
	}

	/** French (`fr*`): elide before vowels and mute `h`, skipping aspirate `h`, `onze`, `oui`, and consonantal `y`. */
	private static function elidesFrench( string $w ): bool {
		if ( 1 !== preg_match( '/\Ah?[aeiouyàáâäèéêëìíîïòóôöùúûüÿæœ]/u', $w ) ) {
			return false;
		}
		return ! self::isFrenchNonEliding( $w );
	}

	private static function isFrenchNonEliding( string $w ): bool {
		if ( isset( self::FR_NON_ELIDING_EXACT[ $w ] ) ) {
			return true;
		}
		foreach ( self::FR_NON_ELIDING_PREFIXES as $prefix ) {
			if ( str_starts_with( $w, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/** Italian (`it*`): `lo`/`la` (and explicit `di/d'`) before non-glide vowels; automatic `di` only before `i-`. */
	private static function elidesItalian( string $w, string $particle, bool $explicit ): bool {
		if ( 1 === preg_match( '/\Ai[aeiouàáèéìíòóùú]/u', $w ) ) {
			return false;
		}
		if ( 'di' === $particle && ! $explicit ) {
			return 1 === preg_match( '/\A[iìíîï]/u', $w );
		}
		return 1 === preg_match( '/\A(?:[aeiouàáèéìíòóùú]|h[aeiouàáèéìíòóùú])/u', $w );
	}

	/** Map BCP-47/WP language codes (`ca`, `ca-ES`, `ca_valencia`, `fr-CA`, `it_IT`) to `'ca'|'fr'|'it'|''`. */
	private static function romanceCode( string $lang ): string {
		$primary = strtolower( strtok( trim( $lang ), '-_' ) ?: '' );
		return isset( self::AUTO_PARTICLES[ $primary ] ) ? $primary : '';
	}

	private static function isExplicitPair( string $full, string $stem ): bool {
		$f = mb_strtolower( $full, 'UTF-8' );
		$s = mb_strtolower( $stem, 'UTF-8' );
		return isset( self::EXPLICIT_PAIRS[ $f ] ) && self::EXPLICIT_PAIRS[ $f ] === $s;
	}

	private static function isAllCaps( string $word ): bool {
		return $word === mb_strtoupper( $word, 'UTF-8' ) && $word !== mb_strtolower( $word, 'UTF-8' );
	}

	/** Preserve lowercase (`d'`), Titlecase (`D'`, `Qu'`), and ALL-CAPS (`D'`, `QU'`) from `$particle`. */
	private static function applyCase( string $particle, string $stem, string $apos ): string {
		if ( mb_strlen( $particle, 'UTF-8' ) > 1 && self::isAllCaps( $particle ) ) {
			return mb_strtoupper( $stem, 'UTF-8' ) . $apos;
		}
		$first = mb_substr( $particle, 0, 1, 'UTF-8' );
		if ( $first === mb_strtoupper( $first, 'UTF-8' ) && $first !== mb_strtolower( $first, 'UTF-8' ) ) {
			return mb_strtoupper( mb_substr( $stem, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_strtolower( mb_substr( $stem, 1, null, 'UTF-8' ), 'UTF-8' ) . $apos;
		}
		return mb_strtolower( $stem, 'UTF-8' ) . $apos;
	}

	/** @return array{0:string,1:string} [unelided, elided_with_apos] preserving capitalization across both sides. */
	private static function explicitForms( string $full, string $stem, string $apos ): array {
		$elided   = $stem === mb_strtolower( $stem, 'UTF-8' ) ? self::applyCase( $full, $stem, $apos ) : $stem . $apos;
		$unelided = $full === mb_strtolower( $full, 'UTF-8' ) ? self::applyCase( $stem, $full, '' ) : $full;
		return array( $unelided, $elided );
	}

	/** Build non-capturing regex matching `$lit` even after `htmlspecialchars` or `wptexturize`. */
	private static function literalPattern( string $lit ): string {
		if ( '' === $lit ) {
			return '';
		}
		$tokens = '/&(?:rsquo|lsquo|apos|#0*39|#x0*27|#0*8217|#0*8216|#x0*2019|#x0*2018);|&(?:nbsp|#0*160|#x0*a0);|&[a-zA-Z0-9#]+;|\.\.\.|\x{2026}|---|\x{2014}|--|\x{2013}|[\'\x{2018}\x{2019}]|["\x{201C}\x{201D}]|[&<>]/iu';
		$offset = 0;
		$out    = '';
		if ( preg_match_all( $tokens, $lit, $matches, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches[0] as $match ) {
				$tok = (string) $match[0];
				$pos = (int) $match[1];
				if ( $pos > $offset ) {
					$out .= preg_quote( substr( $lit, $offset, $pos - $offset ), '/' );
				}
				$offset = $pos + strlen( $tok );
				$low    = strtolower( $tok );
				if ( "'" === $tok || "\u{2019}" === $tok || "\u{2018}" === $tok || str_starts_with( $low, '&rsquo' ) || str_starts_with( $low, '&lsquo' ) || str_starts_with( $low, '&apos' ) || 1 === preg_match( '/\A&#(?:0*39|x0*27|0*8217|0*8216|x0*2019|x0*2018);\z/i', $tok ) ) {
					$out .= "(?:['\\x{2018}\\x{2019}]|&rsquo;|&lsquo;|&apos;|&#0*39;|&#x0*27;|&#0*8217;|&#0*8216;|&#x0*2019;|&#x0*2018;)";
				} elseif ( '"' === $tok || "\u{201C}" === $tok || "\u{201D}" === $tok ) {
					$out .= '(?:["\x{201C}\x{201D}]|&quot;|&ldquo;|&rdquo;|&#0*34;|&#x0*22;|&#0*8220;|&#0*8221;)';
				} elseif ( '...' === $tok || "\u{2026}" === $tok ) {
					$out .= '(?:\.\.\.|\x{2026}|&hellip;|&#0*8230;|&#x0*2026;)';
				} elseif ( '---' === $tok || "\u{2014}" === $tok ) {
					$out .= '(?:---|\x{2014}|&mdash;|&#0*8212;|&#x0*2014;)';
				} elseif ( '--' === $tok || "\u{2013}" === $tok ) {
					$out .= '(?:--|\x{2013}|&ndash;|&#0*8211;|&#x0*2013;)';
				} elseif ( str_starts_with( $low, '&nbsp' ) || 1 === preg_match( '/\A&#(?:0*160|x0*a0);\z/i', $tok ) ) {
					$out .= '(?:&nbsp;|\x{00A0}|&#0*160;|&#x0*a0;)';
				} elseif ( '&' === $tok ) {
					$out .= '(?:&|&amp;|&#0*38;|&#x0*26;)';
				} elseif ( '<' === $tok ) {
					$out .= '(?:<|&lt;)';
				} elseif ( '>' === $tok ) {
					$out .= '(?:>|&gt;)';
				} else {
					$esc  = htmlspecialchars( $tok, ENT_QUOTES, 'UTF-8' );
					$out .= $esc !== $tok ? '(?:' . preg_quote( $tok, '/' ) . '|' . preg_quote( $esc, '/' ) . ')' : preg_quote( $tok, '/' );
				}
			}
		}
		if ( $offset < strlen( $lit ) ) {
			$out .= preg_quote( substr( $lit, $offset ), '/' );
		}
		return $out;
	}

	/** Pick the apostrophe representation present in `$text` (`’`, `&rsquo;`, `&#8217;`, `&#x27;`, `&#039;`, `'`). */
	private static function detectApostrophe( string $text, string $default ): string {
		if ( 1 === preg_match( '/(&rsquo;|&apos;|&#0*39;|&#x0*27;|&#0*8217;|&#x0*2019;|\x{2019}|\')/iu', $text, $m ) ) {
			return $m[1];
		}
		return $default;
	}

	/** True when `$prefix` ends with an explicit elision pair or a Romance particle outside non-prose tags. */
	private static function prefixHasCandidate( string $prefix, string $family ): bool {
		$explicit_re = '/(?<![\p{L}\p{N}\'\x{2019}\/_-])(?:(\p{L}+)\/(\p{L}+)[\'\x{2019}]|(\p{L}+)[\'\x{2019}]\/(\p{L}+))([ \t\x{00A0}]*)(' . self::INLINE_OPEN_RE . ')$/u';
		if ( 1 === preg_match( $explicit_re, $prefix, $m, PREG_OFFSET_CAPTURE ) ) {
			$full = '' !== $m[1][0] ? $m[1][0] : $m[4][0];
			$stem = '' !== $m[1][0] ? $m[2][0] : $m[3][0];
			if ( self::isExplicitPair( $full, $stem ) && ! self::inNonProseTag( substr( $prefix, 0, (int) $m[0][1] ) ) ) {
				return true;
			}
		}
		if ( '' === $family ) {
			return false;
		}
		$auto_re = '/(?<![\p{L}\p{N}\'\x{2019}\/_-])(\p{L}+)([ \t\x{00A0}]+)(' . self::INLINE_OPEN_RE . ')$/u';
		if ( 1 !== preg_match( $auto_re, $prefix, $m, PREG_OFFSET_CAPTURE ) ) {
			return false;
		}
		$low = mb_strtolower( $m[1][0], 'UTF-8' );
		return isset( self::AUTO_PARTICLES[ $family ][ $low ] ) && ! self::inNonProseTag( substr( $prefix, 0, (int) $m[0][1] ) );
	}

	/** True when `$before` is inside an unclosed HTML `<tag ...` outside prose attributes. */
	private static function inNonProseTag( string $before ): bool {
		$lt = strrpos( $before, '<' );
		if ( false === $lt ) {
			return false;
		}
		$gt = strrpos( $before, '>' );
		if ( false !== $gt && $gt > $lt ) {
			return false;
		}
		$tail = substr( $before, $lt );
		return 1 !== preg_match( '/\b(?:title|alt|aria-label|aria-description|placeholder)\s*=\s*(?:"[^"]*|\'[^\']*)$/iu', $tail );
	}

	/** Fast pre-check before building a regex in `afterExpressions()`. */
	private static function hasCandidateBeforeHole( string $skel, string $family ): bool {
		if ( str_contains( $skel, '/' ) ) {
			return true;
		}
		return '' !== $family && 1 === preg_match( '/(?<![\p{L}\p{N}\'\x{2019}\/_-])\p{L}+[ \t\x{00A0}]+' . self::INLINE_OPEN_RE . '\x{27E6}\d+\x{27E7}/u', $skel );
	}
}
