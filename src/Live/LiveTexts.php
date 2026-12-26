<?php
/**
 * What the site translates of what appears after the page is served: which fields of which answers (Live\Answers)
 * and which texts its scripts write (Live\PageTexts). One autoloaded row, absent until somebody chooses something.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Live;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Seam\Identity;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;

final class LiveTexts {

	/** The ceiling of the dictionary a page carries, compressed. */
	public const MAX_BYTES = 8192;

	/** The longest text chosen from a script. */
	private const MAX_TEXT = 1000;

	/** A number standing alone: never part of an amount, a date, a time or an identifier. assets/src/live/run.ts has the same. */
	private const NUMBER = '/(?<![\p{L}\p{N}.,:\/#€$£¥+-]|[€$£¥]\s)\d+(?![\p{L}\p{N}%€$£¥]|[.,:\/-]\d|\s?[€$£¥%])/u';

	/** Answers checked by hand (P1, 2026-12-24): read by a visitor, never saved back. */
	private const KNOWN = array(
		'wc:get_refreshed_fragments' => array( 'fragments.*' ),
		'wc:add_to_cart'             => array( 'fragments.*' ),
		'wc:remove_from_cart'        => array( 'fragments.*' ),
		'wc:update_order_review'     => array( 'fragments.*' ),
		'wc:get_variation'           => array( 'variation_description' ),
		'wc:dgwt_wcas_ajax_search'   => array( 'suggestions.*.value' ),
		'ajax:alm_get_posts'         => array( 'html' ),
		'ajax:wpdLoadMoreComments'   => array( 'data.comment_list' ),
		'ajax:wpdSorting'            => array( 'data.message' ),
		'ajax:wpdShowReplies'        => array( 'data.comments' ),
		'ajax:wpdMostReactedComment' => array( 'data.message' ),
		'ajax:wpdHottestThread'      => array( 'data.message' ),
		'ajax:wpdGetSingleComment'   => array( 'data.message' ),
	);

	/** @return array{answers:array<string,array<string,int>>,texts:array<string,array{0:string,1:string}>,failed:array<string,array{0:int,1:string}>} each text with its tags (see identify()) */
	public static function stored(): array {
		// Asked on every translated page: a row that is not there would cost a query each time.
		$raw = function_exists( 'wp_load_alloptions' ) && ! array_key_exists( Persisted::LIVE_TEXTS, wp_load_alloptions() ) ? array() : get_option( Persisted::LIVE_TEXTS, array() );
		$raw = is_array( $raw ) ? $raw : array();
		$out = array( 'answers' => array(), 'texts' => array(), 'failed' => array() );
		foreach ( is_array( $raw['answers'] ?? null ) ? $raw['answers'] : array() as $key => $fields ) {
			foreach ( is_array( $fields ) ? $fields : array() as $field => $on ) {
				$out['answers'][ (string) $key ][ (string) $field ] = empty( $on ) ? 0 : 1;
			}
		}
		foreach ( is_array( $raw['texts'] ?? null ) ? $raw['texts'] : array() as $hash => $text ) {
			if ( is_array( $text ) && is_string( $text[0] ?? null ) && is_string( $text[1] ?? null ) ) {
				$out['texts'][ (string) $hash ] = array( $text[0], $text[1] );
			}
		}
		foreach ( is_array( $raw['failed'] ?? null ) ? $raw['failed'] : array() as $key => $why ) {
			if ( is_array( $why ) && is_int( $why[0] ?? null ) && is_string( $why[1] ?? null ) ) {
				$out['failed'][ (string) $key ] = array( $why[0], $why[1] );
			}
		}
		return $out;
	}

	/** Has this site chosen a script's text? */
	public static function active(): bool {
		return array() !== self::stored()['texts'];
	}

	/** @param array{answers:array<string,array<string,int>>,texts:array<string,array{0:string,1:string}>,failed:array<string,array{0:int,1:string}>} $all */
	public static function store( array $all ): void {
		update_option( Persisted::LIVE_TEXTS, $all, true );
	}

	/**
	 * Is one of these texts in the dictionary every translated page carries (Frontend\CachePurge)?
	 *
	 * @param string[] $hashes
	 */
	public static function holdsAny( array $hashes ): bool {
		return array() !== array_intersect_key( self::stored()['texts'], array_flip( $hashes ) );
	}

	/**
	 * What an answer has turned on (1) and off (0): the fields known, a developer's, the ones chosen in the bar.
	 * Empty when nothing of it is translated.
	 *
	 * @return array<string,int>
	 */
	public static function fieldsOf( string $key ): array {
		/**
		 * The fields of an answer (AJAX action, `wc-ajax` endpoint or REST route) served in the page's language.
		 * Only what a visitor reads and no script sends back to be saved. Documented in docs/HOOKS.md.
		 *
		 * @param string[] $fields `data.html`, `items.*.title`; `html` for an answer that is HTML itself.
		 * @param string   $key    `ajax:<action>`, `wc:<endpoint>` or `rest:<route>` (its ids as `*`).
		 */
		$said   = Hooks::filter( 'zero_lingua/live_answers', self::KNOWN[ $key ] ?? array(), $key );
		$fields = array_replace( array_fill_keys( array_filter( is_array( $said ) ? $said : array(), 'is_string' ), 1 ), self::stored()['answers'][ $key ] ?? array() );
		return in_array( 1, $fields, true ) ? $fields : array();
	}

	/**
	 * Is this field translated? Its own choice first; then a `*`, which stands for one step, never for what is inside it.
	 *
	 * @param array<string,int> $fields
	 */
	public static function covers( array $fields, string $path ): bool {
		if ( isset( $fields[ $path ] ) ) {
			return 1 === $fields[ $path ];
		}
		$on = false;
		foreach ( $fields as $field => $is ) {
			if ( str_contains( (string) $field, '*' ) && 1 === preg_match( '/^' . str_replace( '\*', '(?:[^.\\\\]|\\\\.)+', preg_quote( (string) $field, '/' ) ) . '$/s', $path ) ) {
				if ( 0 === $is ) {
					return false;
				}
				$on = true;
			}
		}
		return $on;
	}

	/** A step of a field's path: a list's place, or an id used as a key, is `*`; a dot inside a key, `\.`. */
	public static function step( string $path, string $key ): string {
		$key = 1 === preg_match( '/^\d+$/', $key ) ? '*' : str_replace( '.', '\.', $key );
		return '' === $path ? $key : $path . '.' . $key;
	}

	/**
	 * What a script's text is in the memory: the seam's identity (inner tags as `⟦n⟧`), with its loose numbers as holes too.
	 *
	 * @return array{hash:string,skeleton:string,tags:string,exact:array{0:string,1:string}}|null `tags`: one sign each, `(` opens, `)` closes, `|` stands alone; `exact`: hash and words before the numbers became holes
	 */
	public static function identify( Identity $identity, \Closure $hash, string $html, bool $attr = false ): ?array {
		if ( strlen( $html ) > self::MAX_TEXT || 1 === preg_match( '/[^\s@<>]+@[^\s@<>]+\.\w|https?:\/\/|www\./i', wp_strip_all_tags( $html ) ) ) {
			return null;
		}
		$unit = $attr ? $identity->attribute( $html ) : $identity->marks( (string) preg_replace( '/\s+/u', ' ', $html ) );
		$tags = $attr ? 0 : (int) ( $unit['tags'] ?? 0 );
		if ( null === $unit || count( $unit['placeholders'] ) !== $tags ) {
			return null; // no language in it, or an expression only a builder resolves
		}
		$n    = $tags;
		$kind = static fn( string $tag ): string => str_starts_with( $tag, '</' ) ? ')' : ( 1 === preg_match( '/^<(?:!|(?:br|hr|img|input|wbr)[\s\/>])/i', $tag ) ? '|' : '(' );
		$held = (string) preg_replace_callback( '/\x{27E6}\d+\x{27E7}|' . substr( self::NUMBER, 1, -2 ) . '/u', static function ( array $m ) use ( &$n ): string {
			return str_starts_with( $m[0], "\u{27E6}" ) ? $m[0] : "\u{27E6}" . $n++ . "\u{27E7}";
		}, (string) $unit['skeleton'] );
		return array( 'hash' => $n > $tags ? (string) $hash( $held ) : (string) $unit['hash'], 'skeleton' => $held, 'tags' => $attr ? '' : implode( '', array_map( $kind, $unit['placeholders'] ) ), 'exact' => array( (string) $unit['hash'], (string) $unit['skeleton'] ) );
	}

	/**
	 * A text and its translation as the page's script takes them: the words between the tags, in the order the browser
	 * finds them. Null when it moves a tag, has one of its own or words where there were none, or leaves a link or a bold
	 * without any: then the original stays whole. The third: the tags before, between and after them, when there are.
	 *
	 * @return array{0:list<string>,1:list<string>,2?:string}|null
	 */
	public static function pair( string $source, string $tags, string $said ): ?array {
		[ $from, $order ] = self::pieces( $source, strlen( $tags ) );
		[ $to, $moved ]   = self::pieces( html_entity_decode( $said, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), strlen( $tags ) );
		if ( $order !== $moved || 1 === preg_match( '/<[a-z\/!]/i', $said ) ) {
			return null;
		}
		$pair = array( array(), array() );
		$held = array();
		foreach ( $from as $i => $words ) {
			if ( '' !== trim( $words ) ) {
				$pair[0][] = trim( $words );
				$pair[1][] = $to[ $i ];
				$held[]    = $i;
			} elseif ( '' !== trim( $to[ $i ] ) ) {
				return null;
			}
		}
		if ( '' === trim( implode( '', $pair[1] ) ) ) {
			return null;
		}
		$open = array();
		foreach ( '' === $tags ? array() : str_split( $tags ) as $i => $tag ) {
			if ( '(' === $tag ) {
				$open[] = $i + 1;
			} elseif ( ')' === $tag ) {
				$at     = (int) array_pop( $open );
				$inside = static fn( array $words ): string => trim( implode( '', array_slice( $words, $at, $i + 1 - $at ) ) );
				if ( '' !== $inside( $from ) && '' === $inside( $to ) ) {
					return null;
				}
			}
		}
		$last             = count( $pair[1] ) - 1;
		$pair[1][0]       = ltrim( $pair[1][0] );
		$pair[1][ $last ] = rtrim( $pair[1][ $last ] );
		$around           = array_map( static fn( int $at, int $to ): string => substr( $tags, $at, $to - $at ), array( 0, ...$held ), array( ...$held, strlen( $tags ) ) );
		return '' === $tags ? $pair : array( ...$pair, implode( ' ', $around ) );
	}

	/** @return array{0:list<string>,1:list<int>} the words between the tags, their numbers counted from 0, and the tags' order */
	private static function pieces( string $skeleton, int $tags ): array {
		$words = array( '' );
		$order = array();
		foreach ( (array) preg_split( '/\x{27E6}(\d+)\x{27E7}/u', (string) preg_replace( '/\s+/u', ' ', $skeleton ), -1, PREG_SPLIT_DELIM_CAPTURE ) as $i => $part ) {
			if ( 0 === $i % 2 ) {
				$words[ count( $words ) - 1 ] .= $part;
			} elseif ( (int) $part < $tags ) {
				$order[] = (int) $part;
				$words[] = '';
			} else {
				$words[ count( $words ) - 1 ] .= "\u{27E6}" . ( (int) $part - $tags ) . "\u{27E7}";
			}
		}
		return array( $words, $order );
	}

	/**
	 * The dictionary of a language, as a page carries it. A text some place of the site says in its own words is not in it:
	 * the browser cannot tell the places apart.
	 *
	 * @param array<string,array{0:string,1:string}> $texts
	 * @param bool                                   $all   what is not translated too, as its original: the size it may reach
	 * @return list<array{0:list<string>,1:list<string>,2?:string}>
	 */
	public static function dictionary( TranslationMemory $tm, array $texts, string $lang, bool $all = false ): array {
		$out = array();
		$tm->primer()->prime( array_map( 'strval', array_keys( $texts ) ), $lang );
		foreach ( $texts as $hash => [ $source, $tags ] ) {
			$said = $tm->reader()->hasOwnWords( (string) $hash, $lang ) ? null : ( $tm->reader()->translate( (string) $hash, $lang ) ?? ( $all ? $source : null ) );
			$pair = null === $said || '' === trim( $said ) ? null : self::pair( $source, $tags, $said );
			if ( null !== $pair && ( $all || $pair[0] !== array_map( 'trim', $pair[1] ) ) ) {
				$out[] = $pair;
			}
		}
		return $out;
	}

	public static function encode( mixed $data ): string {
		return (string) wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Take a text into the dictionary, unless the dictionary would pass its ceiling in some language.
	 *
	 * @param array{hash:string,skeleton:string,tags:string} $text
	 * @param string[]                                       $langs
	 */
	public static function take( TranslationMemory $tm, array $text, array $langs ): bool {
		$all                            = self::stored();
		$all['texts'][ $text['hash'] ] = array( $text['skeleton'], $text['tags'] );
		foreach ( $langs as $lang ) {
			if ( strlen( (string) gzencode( self::encode( self::dictionary( $tm, $all['texts'], $lang, true ) ) ) ) > self::MAX_BYTES ) {
				return false;
			}
		}
		if ( ! $tm->sources()->upsertSource( $text['hash'], $text['skeleton'], true, Producer::SCRIPT ) ) {
			return false;
		}
		self::store( $all );
		return true;
	}

	/** An answer that could not be translated and went out in the original, for the settings: the last five, once a day each. */
	public static function failed( string $key, string $why ): void {
		$all = self::stored();
		$day = (int) floor( time() / DAY_IN_SECONDS );
		if ( $day === ( $all['failed'][ $key ][0] ?? 0 ) ) {
			return;
		}
		unset( $all['failed'][ $key ] );
		$all['failed'][ $key ] = array( $day, substr( $why, 0, 200 ) );
		$all['failed']         = array_slice( $all['failed'], -5, null, true );
		self::store( $all );
	}
}
