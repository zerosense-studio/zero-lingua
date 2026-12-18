<?php
/**
 * What a stored verdict means for a person and for the code that acts on it, pure
 * (docs/LANGUAGE-DETECT-DESIGN.md §4, §5), so the notice, the list tag, the filter, the CLI and the
 * automatic mode agree: notice(), autoDue() and opinionCandidates(). The fingerprint is the md5 of the
 * sorted sample; a dismissal and every announcement are about one fingerprint.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\Store\Verdicts;

final class Verdict {

	/** Post and term meta: `<fingerprint>|<detected>` of the verdict a person said is wrong. */
	public const DISMISSED_META = '_zl_lang_dismissed';

	/** The notice for a language the site has. */
	public const OFFER = 'offer';

	/** The notice for a language the site does not have. */
	public const FOREIGN = 'foreign';

	/** The confidence an AI answer needs before it counts as the second engine. */
	public const OPINION_CONFIDENCE = 0.8;

	/** How much of the sample travels to the AI, in characters (docs/LANGUAGE-DETECT-DESIGN.md §2; same as AiOpinion::MAX_CHARS). */
	public const OPINION_CHARS = 1500;

	/** @param list<string> $texts the cleaned sample */
	public static function fingerprint( array $texts ): string {
		$texts = array_values( array_map( 'strval', $texts ) );
		sort( $texts, SORT_STRING );
		return md5( implode( "\n", $texts ) );
	}

	/**
	 * The row the store keeps, from what Detect\WrittenLanguage answered.
	 *
	 * @param array<string,mixed> $result WrittenLanguage::ofTexts()
	 * @return array<string,mixed>
	 */
	public static function row( string $kind, int $id, array $result, string $fingerprint, int $flags = 0 ): array {
		$str                 = static fn( string $k, string $d = '' ): string => isset( $result[ $k ] ) && is_scalar( $result[ $k ] ) ? (string) $result[ $k ] : $d;
		$flt                 = static fn( string $k ): float => isset( $result[ $k ] ) && is_numeric( $result[ $k ] ) ? (float) $result[ $k ] : 0.0;
		$int                 = static fn( string $k ): int => isset( $result[ $k ] ) && is_numeric( $result[ $k ] ) ? (int) $result[ $k ] : 0;
		$counted             = is_array( $result['counted'] ?? null ) ? $result['counted'] : array();
		$counted['reliable'] = $flt( 'reliable' );
		return Verdicts::normalize(
			array(
				'kind'        => $kind,
				'object_id'   => $id,
				'scope'       => Verdicts::SOURCE,
				'detected'    => $str( 'language' ),
				'site_lang'   => $str( 'site_language' ),
				'second'      => $str( 'second' ),
				'level'       => $str( 'level', Detector::NONE ),
				'margin'      => $flt( 'margin' ),
				'letters'     => $int( 'letters' ),
				'engines'     => (array) ( $result['engines'] ?? array() ),
				'mixed'       => ! empty( $result['mixed'] ),
				'fingerprint' => $fingerprint,
				'counted'     => $counted,
				'flags'       => $flags,
			)
		);
	}

	/**
	 * A stored row back in the shape Detector::withSecondOpinion() decides from, with the
	 * site's code beside it — so a second opinion that arrives later needs no sample.
	 *
	 * @param array<string,mixed> $row
	 * @return array{language:string,second:string,level:string,margin:float,letters:int,agreement:float,reliable:float,mixed:bool,engines:list<string>,shares:array<string,float>,counted:array{weights:array<string,int>,words:int,logographic:bool,close:bool},site_language:string}
	 */
	public static function result( array $row ): array {
		$str     = static fn( string $k, string $d = '' ): string => isset( $row[ $k ] ) && is_scalar( $row[ $k ] ) ? (string) $row[ $k ] : $d;
		$flt     = static fn( string $k ): float => isset( $row[ $k ] ) && is_numeric( $row[ $k ] ) ? (float) $row[ $k ] : 0.0;
		$int     = static fn( string $k ): int => isset( $row[ $k ] ) && is_numeric( $row[ $k ] ) ? (int) $row[ $k ] : 0;
		$counted = is_array( $row['counted'] ?? null ) ? $row['counted'] : array();
		$weights = array();
		foreach ( (array) ( $counted['weights'] ?? array() ) as $lang => $letters ) {
			$weights[ (string) $lang ] = (int) $letters;
		}
		return array(
			'language'      => $str( 'detected' ),
			'second'        => $str( 'second' ),
			'level'         => $str( 'level', Detector::NONE ),
			'margin'        => $flt( 'margin' ),
			'letters'       => $int( 'letters' ),
			'agreement'     => 0.0,
			'reliable'      => (float) ( $counted['reliable'] ?? 0.0 ),
			'mixed'         => ! empty( $row['mixed'] ),
			'engines'       => array_values( array_map( static fn( mixed $e ): string => is_scalar( $e ) ? (string) $e : '', (array) ( $row['engines'] ?? array() ) ) ),
			'shares'        => array(),
			'counted'       => array(
				'weights'     => $weights,
				'words'       => (int) ( $counted['words'] ?? 0 ),
				'logographic' => ! empty( $counted['logographic'] ),
				'close'       => ! empty( $counted['close'] ),
			),
			'site_language' => $str( 'site_lang' ),
		);
	}

	/**
	 * What a dismissal of this verdict stores, and what silences it.
	 *
	 * @param array<string,mixed> $row
	 */
	public static function dismissal( array $row ): string {
		$fp  = isset( $row['fingerprint'] ) && is_scalar( $row['fingerprint'] ) ? (string) $row['fingerprint'] : '';
		$det = isset( $row['detected'] ) && is_scalar( $row['detected'] ) ? (string) $row['detected'] : '';
		return $fp . '|' . $det;
	}

	/**
	 * The site's code for what the row detected, asked of the registry now: a language
	 * enabled since the verdict was stored is the site's from this request on.
	 *
	 * @param array<string,mixed> $row
	 * @param list<string>        $enabled
	 */
	public static function siteLanguage( array $row, array $enabled ): string {
		$detected = isset( $row['detected'] ) && is_scalar( $row['detected'] ) ? (string) $row['detected'] : '';
		return '' === $detected ? '' : (string) ( Families::onSite( $detected, $enabled ) ?? '' );
	}

	/**
	 * The notice: `offer`, `foreign`, or null for nothing to say.
	 *
	 * @param array<string,mixed>|null $row        the stored verdict
	 * @param list<string>             $enabled    the site's enabled codes
	 * @param string                   $default    the default language's code
	 * @param string                   $dismissed  the object's DISMISSED_META
	 * @param string                   $written_in the object's `_zl_written_in` ('' = the default)
	 */
	public static function notice( ?array $row, array $enabled, string $default, string $dismissed, string $written_in ): ?string {
		$level = null !== $row && isset( $row['level'] ) && is_scalar( $row['level'] ) ? (string) $row['level'] : '';
		if ( null === $row || ! in_array( $level, Verdicts::SHOWN, true ) || ! empty( $row['mixed'] ) ) {
			return null;
		}
		$detected = isset( $row['detected'] ) && is_scalar( $row['detected'] ) ? (string) $row['detected'] : '';
		if ( '' === $detected || self::dismissal( $row ) === $dismissed ) {
			return null;
		}
		$site = self::siteLanguage( $row, $enabled );
		if ( '' === $site ) {
			return self::FOREIGN;
		}
		if ( $site === $default || $site === $written_in ) {
			return null;
		}
		return self::OFFER;
	}

	/**
	 * May the automatic mode hand this verdict to the role swap? The announcement itself is
	 * once per fingerprint (Store\Verdicts::FLAG_AUTO), which is the caller's to remember.
	 *
	 * @param array<string,mixed> $row
	 * @param list<string>        $enabled
	 */
	public static function autoDue( array $row, array $enabled, string $default, string $dismissed, string $written_in, bool $auto ): bool {
		$level = isset( $row['level'] ) && is_scalar( $row['level'] ) ? (string) $row['level'] : '';
		return $auto
			&& Detector::HIGH === $level
			&& self::OFFER === self::notice( $row, $enabled, $default, $dismissed, $written_in );
	}

	/**
	 * The languages a second opinion has to choose between, the site's code for the detected
	 * one first — or [] when no second opinion is wanted: the level is not `possible` or
	 * `probable`, the text is mixed, the language is not one of the site's other languages,
	 * the site's profile already agreed (`second` among the engines), or no other enabled
	 * language is close to it.
	 *
	 * @param array<string,mixed> $row
	 * @param list<string>        $enabled
	 * @return list<string>
	 */
	public static function opinionCandidates( array $row, array $enabled, string $default ): array {
		$level = isset( $row['level'] ) && is_scalar( $row['level'] ) ? (string) $row['level'] : '';
		if ( ! in_array( $level, array( Detector::POSSIBLE, Detector::PROBABLE ), true ) || ! empty( $row['mixed'] ) ) {
			return array();
		}
		if ( in_array( 'second', (array) ( $row['engines'] ?? array() ), true ) ) {
			return array();
		}
		$site = self::siteLanguage( $row, $enabled );
		if ( '' === $site || $site === $default ) {
			return array();
		}
		$candidates = array( $site );
		foreach ( $enabled as $code ) {
			if ( $code !== $site && Families::closePair( $site, $code ) ) {
				$candidates[] = $code;
			}
		}
		return count( $candidates ) > 1 ? $candidates : array();
	}

	/**
	 * The sample as it travels to the AI: longest texts first, cut at OPINION_CHARS characters.
	 *
	 * @param list<string> $texts
	 * @return list<string>
	 */
	public static function opinionSample( array $texts, int $max = self::OPINION_CHARS ): array {
		$out  = array();
		$left = $max;
		foreach ( $texts as $text ) {
			if ( $left <= 0 ) {
				break;
			}
			$text = (string) $text;
			if ( mb_strlen( $text ) > $left ) {
				$text = mb_substr( $text, 0, $left );
			}
			$out[] = $text;
			$left -= mb_strlen( $text );
		}
		return $out;
	}
}
