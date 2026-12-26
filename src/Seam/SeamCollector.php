<?php
/**
 * Source-language HTML seam collection: filters candidates against owned texts and joined sentences,
 * then offers new observations to Observed. Loaded only on source-language collection passes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

use ZeroLingua\Frontend\DynamicFields;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\Resolver;

final class SeamCollector {

	private const SENTENCE_MIN = 12;
	private const TILE_MIN     = 3;

	public function __construct(
		private readonly Identity $identity,
		private readonly Resolver $resolver,
		private readonly TranslationMemory $tm,
		private readonly Context $context,
		private readonly Observed $observed
	) {}

	/**
	 * Run the source-language collection pass over identified segments.
	 *
	 * @param array<int,array<string,mixed>> $segments
	 * @param callable(array<string,mixed>):bool $was_refused
	 * @param callable(array<string,mixed>):array<int,array{unit:array{skeleton:string,placeholders:array<int,string>,hash:string},span:string}> $identities_of
	 * @param callable(string,array<string,mixed>,string):bool $repeats_typed
	 * @return array{visitor:array<string,string>,promoted:array<int,string>,offered:bool,entered:bool}
	 */
	public function collect(
		string $html,
		array $segments,
		callable $was_refused,
		callable $identities_of,
		?string $typed,
		callable $repeats_typed
	): array {
		$hashes = array();
		$open   = array();
		foreach ( $segments as $segment ) {
			if ( $was_refused( $segment ) ) {
				continue;
			}
			$ids = $identities_of( $segment );
			foreach ( $ids as $candidate ) {
				if ( null !== $this->resolver->servedAs( $candidate['unit']['skeleton'] ) ) {
					continue 2;
				}
			}
			$open[] = array( $segment, $ids );
			foreach ( $ids as $candidate ) {
				$hashes[ $candidate['unit']['hash'] ] = true;
			}
		}
		$singular = is_singular();
		$post_id  = $singular ? (int) get_queried_object_id() : 0;
		$read     = $this->tm->rows()->seamSourcesForHashes( array_keys( $hashes ), $post_id );
		$known    = $read['sources'];
		$this->tm->ownership()->settle( $read['site'], $read['guess'] );

		$own        = null;
		$candidates = array();
		$spoken     = array();
		$visitor    = array();
		$templates  = null;
		$ugc_public = null;

		foreach ( $open as [ $segment, $ids ] ) {
			$unit = 'attr' === ( $segment['kind'] ?? '' ) ? ( $segment['unit'] ?? null ) : ( $segment['m'] ?? null );
			if ( ! is_array( $unit ) ) {
				continue;
			}
			foreach ( $ids as $candidate ) {
				if ( isset( $known[ $candidate['unit']['hash'] ] ) ) {
					continue 2;
				}
			}
			if ( 'attr' === ( $segment['kind'] ?? '' ) && 'meta' === ( $segment['tag'] ?? '' ) ) {
				$own ??= self::ownRuns( $segments );
				if ( self::joinsOwnSentences( $segment, $own ) ) {
					continue;
				}
			}
			$hash     = is_string( $unit['hash'] ?? null ) ? $unit['hash'] : '';
			$skeleton = is_string( $unit['skeleton'] ?? null ) ? $unit['skeleton'] : '';
			if ( ! empty( $segment['ugc'] ) ) {
				$ugc_public ??= ! is_user_logged_in() && '' === (string) wp_get_unapproved_comment_author_email();
				if ( $ugc_public ) {
					$visitor[ $hash ] = $skeleton;
				}
				continue;
			}
			if ( NotText::isMachineName( $skeleton ) ) {
				continue;
			}
			if ( null !== $typed && $repeats_typed( $html, $segment, $typed ) ) {
				continue;
			}
			$templates ??= GettextTemplates::stored();
			if ( array() !== $templates && GettextTemplates::matches( $skeleton, $templates ) ) {
				continue;
			}
			$candidates[ $hash ] = array(
				'hash'     => $hash,
				'skeleton' => $skeleton,
			);
			if ( 'text' === ( $segment['kind'] ?? '' ) && is_array( $segment['tokens'] ?? null ) ) {
				$spoken[ $hash ] = $segment['tokens'];
			}
		}

		$offered_flag = array() !== $candidates || array() !== $visitor;
		$offered_num  = count( $candidates );
		$candidates   = $this->withoutOwnedPieces( $candidates, $spoken, $segments, $post_id );
		$owner        = $post_id > 0 && array() !== $candidates && $this->atOwnAddress( $post_id ) ? $post_id : 0;
		$method       = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( array() !== $candidates && ( ( is_user_logged_in()
			&& ! ( $post_id > 0 ? $owner > 0 && current_user_can( 'edit_post', $owner ) : current_user_can( 'edit_posts' ) ) )
			|| is_404() || ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) ) {
			$candidates = array();
		}
		$promoted = $this->observed->offer( array_values( $candidates ), $owner <= 0, $owner );
		$entered  = array() !== $visitor || $this->observed->took();
		$offered  = $offered_flag && ! ( array() === $visitor && count( $candidates ) === $offered_num && $this->observed->onlyTombstones() );

		return array(
			'visitor'  => $visitor,
			'promoted' => $promoted,
			'offered'  => $offered,
			'entered'  => $entered,
		);
	}

	private function atOwnAddress( int $post_id ): bool {
		$link = get_permalink( $post_id );
		if ( ! is_string( $link ) || '' === $link ) {
			return false;
		}
		$uri   = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$asked = (string) preg_replace( '#(?:^|/)(?:page/\d+|comment-page-\d+)$#', '', $this->addressOf( $uri ) );
		$page  = get_query_var( 'page' );
		if ( 1 === preg_match( '#(?:^|/)([1-9]\d*)$#', $asked, $m ) && is_numeric( $page ) && (int) $m[1] === (int) $page ) {
			$asked = substr( $asked, 0, -strlen( $m[0] ) );
		}
		return mb_strtolower( $asked ) === mb_strtolower( $this->addressOf( $link ) );
	}

	private function addressOf( string $url ): string {
		$parsed = wp_parse_url( $url, PHP_URL_PATH );
		$path   = HomeUrl::relativeTo( rawurldecode( is_string( $parsed ) ? $parsed : '' ), HomeUrl::path() );
		$prefix = $this->context->isUnprefixedDefault() ? '' : Registry::prefixOf( $this->context->current() );
		if ( '' !== $prefix && ( $path === $prefix || str_starts_with( $path, $prefix . '/' ) ) ) {
			$path = ltrim( substr( $path, strlen( $prefix ) ), '/' );
		}
		return $path;
	}

	/**
	 * A piece of a text the page owns is not a new string (L13638): a run INSIDE that text and printed there (outsideOf()).
	 *
	 * @param array<string,array{hash:string,skeleton:string}> $candidates
	 * @param array<string,array<int,mixed>>                   $spoken
	 * @param array<int,array<string,mixed>>                   $segments
	 * @return array<string,array{hash:string,skeleton:string}>
	 */
	private function withoutOwnedPieces( array $candidates, array $spoken, array $segments, int $post_id ): array {
		if ( array() === $candidates || array() === $spoken || $post_id <= 0 ) {
			return $candidates;
		}
		$post      = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		$generated = $post instanceof \WP_Post ? (string) $this->context->atSource( static fn(): string => DynamicFields::generatedExcerpt( $post ) ) : '';
		$join_unit = '' !== $generated ? $this->identity->attribute( $generated ) : null;
		$join      = null !== $join_unit ? self::spelling( $join_unit['skeleton'] ) : '';

		$owned = array();
		foreach ( $this->tm->primer()->ownedTexts( array( $post_id ) ) as $unit ) {
			$spelled = self::spelling( $unit );
			if ( '' !== $join && $spelled === $join ) {
				continue;
			}
			$owned[] = $spelled;
		}
		if ( array() === $owned ) {
			return $candidates;
		}
		$page  = '';
		$spots = array();
		foreach ( $segments as $segment ) {
			if ( 'text' === ( $segment['kind'] ?? '' ) && is_array( $segment['tokens'] ?? null ) ) {
				$from  = strlen( $page );
				$page .= self::letters( implode( '', array_map( static fn( mixed $t ): string => is_scalar( $t ) ? (string) $t : '', $segment['tokens'] ) ) );
				$hash  = is_array( $segment['m'] ?? null ) && is_string( $segment['m']['hash'] ?? null ) ? $segment['m']['hash'] : '';
				$spots[ $hash ][] = array( $from, strlen( $page ) );
			}
		}
		$holes = array();
		foreach ( array_keys( $candidates ) as $hash ) {
			if ( isset( $spoken[ $hash ] ) && self::isPieceOf( $spoken[ $hash ], $owned, $holes, $page, $spots[ $hash ] ?? array() ) ) {
				unset( $candidates[ $hash ] );
			}
		}
		return $candidates;
	}

	/**
	 * @param array<int,mixed>   $tokens
	 * @param array<int,string>  $owned
	 * @param array<int,?string> $holes
	 * @param string             $page  the page's text, end to end (letters())
	 * @param array<int,array{0:int,1:int}> $spots where the run is in it
	 */
	private static function isPieceOf( array $tokens, array $owned, array &$holes, string $page, array $spots ): bool {
		if ( array() === $tokens ) {
			return false;
		}
		$strs      = array();
		$spelled   = array();
		$has_empty = false;
		foreach ( $tokens as $t ) {
			$raw    = is_scalar( $t ) ? (string) $t : '';
			$strs[] = $raw;
			$tok    = self::spelling( $raw );
			if ( '' === $tok ) {
				$has_empty = true;
			} else {
				$spelled[] = $tok;
			}
		}
		$joined = null;
		$spaced = null;
		foreach ( $owned as $idx => $unit ) {
			if ( ! $has_empty ) {
				$whole = true;
				foreach ( $spelled as $token ) {
					if ( ! str_contains( $unit, $token ) ) {
						$whole = false;
						break;
					}
				}
				if ( $whole ) {
					$spots = self::outsideOf( $unit, $page, $spots );
					if ( array() === $spots ) {
						return true;
					}
				}
			}
			if ( str_contains( $unit, "\u{27E6}" ) ) {
				if ( ! array_key_exists( $idx, $holes ) ) {
					$holes[ $idx ] = Hasher::holePattern( self::spelling( strip_tags( $unit ) ), true );
				}
				$re = $holes[ $idx ];
				if ( null !== $re ) {
					$joined ??= Hasher::foldHoleText( self::spelling( implode( '', $strs ) ) );
					$spaced ??= Hasher::foldHoleText( self::spelling( implode( ' ', $strs ) ) );
					if ( ( '' !== $joined && 1 === preg_match( $re, $joined ) ) || ( '' !== $spaced && 1 === preg_match( $re, $spaced ) ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * The spots of a run that are NOT inside this text as the page printed it: a title that is also a word of the
	 * sentence below it. The text is looked for whole, by its letters and figures; a hole,
	 * a tag's code or a part the page never says is a gap, and what follows it must follow in the page too.
	 *
	 * @param array<int,array{0:int,1:int}> $spots
	 * @return array<int,array{0:int,1:int}>
	 */
	private static function outsideOf( string $unit, string $page, array $spots ): array {
		$parts  = preg_split( '/(\x{27E6}\d+\x{27E7}|<(?:script|style)\b.*?<\/(?:script|style)\s*>)|<[^>]*>/isu', $unit, -1, PREG_SPLIT_DELIM_CAPTURE );
		$groups = array( '' );
		foreach ( is_array( $parts ) ? $parts : array() as $part ) {
			$said = 1 === preg_match( '/^(?:\x{27E6}|<)/u', $part ) ? null : self::letters( $part );
			if ( null === $said || ( '' !== $said && ! str_contains( $page, $said ) ) ) {
				$groups[] = '';
			} else {
				$groups[ array_key_last( $groups ) ] .= $said;
			}
		}
		$groups = array_values( array_filter( $groups, static fn( string $g ): bool => '' !== $g ) );
		return array_filter(
			$spots,
			static function ( array $spot ) use ( $groups, $page ): bool {
				$end = 0;
				foreach ( $groups as $i => $group ) {
					$at = 0 === $i ? strrpos( substr( $page, 0, $spot[0] + strlen( $group ) ), $group ) : strpos( $page, $group, $end );
					if ( false === $at ) {
						return true;
					}
					$end = $at + strlen( $group );
				}
				// The closest one: a heading before the sentence is not its first words, those are nearer the rest.
				foreach ( array_reverse( $groups ) as $group ) {
					$at = (int) strrpos( substr( $page, 0, $end ), $group );
					if ( $at <= $spot[0] && $at + strlen( $group ) >= $spot[1] ) {
						return false;
					}
					$end = $at;
				}
				return true;
			}
		);
	}

	/** A text's letters and figures alone: no segment holds the «&» between two spans, and quotes change as they are printed. */
	private static function letters( string $text ): string {
		return (string) preg_replace( '/[^\p{L}\p{M}\p{N}]+/u', '', self::spelling( $text ) );
	}

	private static function spelling( string $text ): string {
		$decoded = str_contains( $text, '&' ) ? html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $text;
		return trim( (string) preg_replace( '/\s+/u', ' ', $decoded ) );
	}

	/**
	 * Every text run this render printed, deduplicated and longest first.
	 *
	 * @param array<int,array<string,mixed>> $segments
	 * @return array<int,string>
	 */
	public static function ownRuns( array $segments ): array {
		$out = array();
		foreach ( $segments as $segment ) {
			if ( 'text' !== ( $segment['kind'] ?? '' ) || ! is_array( $segment['tokens'] ?? null ) ) {
				continue;
			}
			foreach ( $segment['tokens'] as $token ) {
				if ( is_scalar( $token ) ) {
					$s = (string) $token;
					if ( ! isset( $out[ $s ] ) ) {
						$out[ $s ] = mb_strlen( $s );
					}
				}
			}
		}
		arsort( $out, SORT_NUMERIC );
		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * Is this prose meta the page's own words joined (e.g. auto-generated `og:description`)?
	 *
	 * @param array<string,mixed> $segment
	 * @param array<int,string>   $own
	 */
	public static function joinsOwnSentences( array $segment, array $own ): bool {
		if ( 'attr' !== ( $segment['kind'] ?? '' ) || 'meta' !== ( $segment['tag'] ?? '' ) || count( $own ) < 2 ) {
			return false;
		}
		$raw   = $segment['value'] ?? '';
		$value = is_string( $raw ) ? trim( $raw ) : '';
		if ( '' === $value ) {
			return false;
		}
		return self::quotesTwoSentences( $value, $own ) || self::tiledByTheRender( $value, $own );
	}

	/** @param array<int,string> $own */
	private static function quotesTwoSentences( string $value, array $own ): bool {
		$hits = 0;
		foreach ( $own as $sentence ) {
			if ( mb_strlen( $sentence ) < self::SENTENCE_MIN ) {
				continue;
			}
			if ( str_contains( $value, $sentence ) && ++$hits >= 2 ) {
				return true;
			}
		}
		return false;
	}

	/** @param array<int,string> $own */
	private static function tiledByTheRender( string $value, array $own ): bool {
		$rest = $value;
		$hits = 0;
		foreach ( $own as $run ) {
			if ( mb_strlen( $run ) < self::TILE_MIN ) {
				continue;
			}
			$at = strpos( $rest, $run );
			if ( false === $at ) {
				continue;
			}
			$rest = substr( $rest, 0, $at ) . ' ' . substr( $rest, $at + strlen( $run ) );
			++$hits;
		}
		return $hits >= 2 && '' === (string) preg_replace( '/[\s\p{P}\p{S}]+/u', '', $rest );
	}
}
