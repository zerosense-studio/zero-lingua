<?php
/**
 * The bar's one call for what appears after the page is served: what each text is in the memory, the ones taken
 * or let go, and which fields of an answer are translated. Editor tier: all of it is site-wide.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Live;

use ZeroLingua\Frontend\CachePurge;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Seam\Identity;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;

final class LiveRoutes {

	/** Most texts one call names. */
	private const MAX = 200;

	public function __construct( private readonly Authz $authz, private readonly Registry $registry, private readonly TranslationMemory $tm, private readonly Extractor $extractor, private readonly Hasher $hasher ) {}

	public function routes(): void {
		register_rest_route(
			'zero-lingua/v1',
			'/live-texts',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => fn() => $this->authz->canApproveOwnerless() ? RateLimit::check( 'write' ) : false,
				'args'                => array(
					'lang'    => array( 'type' => 'string', 'default' => '' ),
					'texts'   => array( 'type' => 'array', 'default' => array(), 'maxItems' => self::MAX, 'items' => array( 'type' => 'object' ) ),
					'drop'    => array( 'type' => 'string', 'default' => '' ),
					'answers' => array( 'type' => 'array', 'default' => array(), 'maxItems' => self::MAX, 'items' => array( 'type' => 'object' ) ),
				),
			)
		);
	}

	/**
	 * `texts`: { html, attr, take }; `drop`: a hash to let go; `answers`: { key, field, on } (without `on`, only asked).
	 *
	 * @param \WP_REST_Request $request
	 */
	public function handle( $request ): \WP_REST_Response {
		$lang    = Registry::sanitizeCode( (string) $request->get_param( 'lang' ) ); // @phpstan-ignore cast.string (its schema says string)
		$drop    = $request->get_param( 'drop' );
		$all     = LiveTexts::stored();
		$changed = false;
		if ( is_string( $drop ) && isset( $all['texts'][ $drop ] ) ) {
			unset( $all['texts'][ $drop ] );
			$changed = true;
		}
		$answers = array();
		foreach ( (array) $request->get_param( 'answers' ) as $i => $ask ) {
			$key   = is_array( $ask ) && is_string( $ask['key'] ?? null ) ? $ask['key'] : '';
			$field = is_array( $ask ) && is_string( $ask['field'] ?? null ) ? $ask['field'] : '';
			if ( 1 !== preg_match( '/^(?:ajax|wc|rest):.{1,190}$/', $key ) || '' === $field || strlen( $field ) > 190 ) {
				continue;
			}
			if ( is_array( $ask ) && isset( $ask['on'] ) && ( isset( $all['answers'][ $key ] ) || count( $all['answers'] ) < self::MAX ) ) {
				$all['answers'][ $key ][ $field ] = empty( $ask['on'] ) ? 0 : 1;
				$changed                          = true;
			}
			$answers[ $i ] = array( $key, $field );
		}
		if ( $changed ) {
			LiveTexts::store( $all );
		}
		// Let go, it is still a text of the site: the pages that print it themselves serve its translation (`kept`).
		$out = array( 'texts' => $this->texts( (array) $request->get_param( 'texts' ), $lang, $changed ), 'answers' => array(), 'kept' => is_string( $drop ) && '' !== $drop && null !== $this->tm->reader()->translate( $drop, $lang ) );
		foreach ( $answers as $i => [ $key, $field ] ) {
			$out['answers'][ $i ] = LiveTexts::covers( LiveTexts::fieldsOf( $key ), $field );
		}
		if ( $changed ) {
			( new CachePurge( $this->registry, $this->tm ) )->purgeAll(); // the dictionary, or the answer, is on any page
		}
		return rest_ensure_response( $out );
	}

	/**
	 * What each text is: `no` (nothing to translate), `served` (a translation already), `own` (some place says it in its own
	 * words), `on`, `full` (the dictionary has no room), `known` (in the memory, not for scripts) or `new`.
	 *
	 * @param array<mixed> $asked
	 * @return array<int|string,array{state:string,hash?:string,source?:string,moved?:bool}>
	 */
	private function texts( array $asked, string $lang, bool &$changed ): array {
		$identity = new Identity( $this->extractor, $this->hasher );
		$found    = array();
		foreach ( array_slice( $asked, 0, self::MAX, true ) as $i => $ask ) {
			$html        = is_array( $ask ) && is_string( $ask['html'] ?? null ) ? $ask['html'] : '';
			$found[ $i ] = LiveTexts::identify( $identity, fn( string $s ): string => $this->hasher->hash( $s ), $html, is_array( $ask ) && ! empty( $ask['attr'] ) );
		}
		$real  = array_filter( $found );
		$rows  = $this->tm->rows()->sourcesForHashes( array_merge( array_column( $real, 'hash' ), array_map( static fn( array $f ): string => $f['exact'][0], $real ) ) );
		$said  = $this->tm->rows()->hashesSaying( array_merge( array_column( $real, 'skeleton' ), array_map( static fn( array $f ): string => $f['exact'][1], $real ) ), $lang );
		$langs = array_values( array_diff( array_filter( array_column( $this->registry->enabled(), 'code' ), 'is_string' ), array( $this->registry->default()['code'] ?? '' ) ) );
		$out   = array();
		foreach ( $found as $i => $text ) {
			if ( null === $text ) {
				$out[ $i ] = array( 'state' => 'no' );
				continue;
			}
			$on = LiveTexts::stored()['texts'];
			// The number belongs to the words when the memory already holds them so («Route 66»).
			if ( $text['exact'][0] !== $text['hash'] && isset( $rows[ $text['exact'][0] ] ) && ! isset( $on[ $text['hash'] ] ) ) {
				[ $text['hash'], $text['skeleton'] ] = $text['exact'];
			}
			$take = is_array( $asked[ $i ] ) && ! empty( $asked[ $i ]['take'] );
			$from = array_values( array_unique( array_diff( array_merge( $said[ $text['skeleton'] ] ?? array(), $said[ $text['exact'][1] ] ?? array() ), array( $text['hash'] ) ) ) );
			if ( array() !== $from && ! isset( $on[ $text['hash'] ] ) ) {
				$chosen = array_values( array_filter( $from, static fn( string $hash ): bool => isset( $on[ $hash ] ) ) );
				$source = $take && 1 === count( $from ) ? $this->tm->rows()->sourcesForHashes( $from )[ $from[0] ] ?? null : null;
				if ( null === $source ) {
					$out[ $i ] = 1 === count( $chosen ) ? array( 'state' => 'on', 'hash' => $chosen[0], 'source' => $on[ $chosen[0] ][0] ) : array( 'state' => 'served' );
					continue;
				}
				[ $text['hash'], $text['skeleton'] ] = array( $from[0], $source ); // turned on again while the page still shows its translation
			}
			$state = isset( $on[ $text['hash'] ] ) ? 'on' : ( isset( $rows[ $text['hash'] ] ) ? 'known' : 'new' );
			if ( 'on' !== $state && array() !== array_filter( $langs, fn( string $code ): bool => $this->tm->reader()->hasOwnWords( $text['hash'], $code ) ) ) {
				$state = 'own';
			} elseif ( 'on' !== $state && $take ) {
				$state   = LiveTexts::take( $this->tm, $text, $langs ) ? 'on' : 'full';
				$changed = $changed || 'on' === $state;
			}
			$tr = 'on' === $state ? $this->tm->reader()->translate( $text['hash'], $lang ) : null;
			// As the dictionary holds it, and as it stands on this page: the same words may be between other tags.
			$pair      = null === $tr ? null : LiveTexts::pair( $text['skeleton'], $on[ $text['hash'] ][1] ?? $text['tags'], $tr );
			$out[ $i ] = array( 'state' => $state, 'hash' => $text['hash'], 'source' => $text['skeleton'], 'moved' => null !== $tr && ( null === $pair || LiveTexts::pair( $text['skeleton'], $text['tags'], $tr ) !== $pair ) );
		}
		return $out;
	}
}
