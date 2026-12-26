<?php
/**
 * A refusal by identity: `{ id, kind, lang, reason, message, in?, slot?, text? }` (L953, point 6). Never a
 * count or an index into what the client sent; `reason` is a machine word, `message` a sentence.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Selector;

final class Refusal {

	/** The contract's enum, in its order. The contract test reads this list. */
	public const REASONS = array(
		'not_found',
		'forbidden',
		'translate_tier',
		'approve_tier',
		'held_source_words',
		'marks_differ',
		'translation_locked',
		'paragraph_atomic',
		'source_locked',
		'answer_refused',
		'not_in_language',
		'written_in',
		'original_only',
	);

	/** How many refusals one answer carries; the rest are counted in `refused_total`. */
	public const MAX_LISTED = 200;

	/**
	 * How many characters of a refused text travel (opening()). The panel names the text in a sentence and cuts it
	 * again to its seat; this only keeps a 2 KB paragraph, times up to MAX_LISTED refusals, off the wire.
	 */
	public const OPENING = 60;

	/**
	 * The marks that sit INSIDE a line of text (opening()): their edges join the words they wrap. Every other tag
	 * — a paragraph, a list item, a heading, a `<br>`, an image — is an edge between words.
	 */
	public const INLINE = 'a|abbr|b|bdi|bdo|cite|code|data|del|dfn|em|font|i|ins|kbd|mark|q|s|samp|small|span|strong|sub|sup|time|u|var|wbr';

	/**
	 * @param int|string                          $id
	 * @param array{id:int|string,kind:string}|null $in   the unit a refused STRING belongs to
	 * @param string|null                           $slot the field override a refused row is
	 * @param string|null                           $text the refused string's SOURCE, said by its opening
	 * @return array<string,mixed>
	 */
	public static function make( $id, string $kind, string $lang, string $reason, ?array $in = null, ?string $slot = null, ?string $text = null ): array {
		$out = array(
			'id'      => $id,
			'kind'    => $kind,
			'lang'    => $lang,
			'reason'  => $reason,
			'message' => self::message( $reason ),
		);
		// A field's own override is its own row: the slot is part of its identity (PLAN-DEUDA D32).
		if ( null !== $slot && '' !== $slot ) {
			$out['slot'] = $slot;
		}
		if ( null !== $in && ! ( $in['kind'] === $kind && (string) $in['id'] === (string) $id ) ) {
			$out['in'] = array( 'id' => $in['id'], 'kind' => $in['kind'] );
		}
		// An opening with no words (an image, a lone tag) is not sent: «» names nothing.
		$opening = null === $text ? '' : self::opening( $text );
		if ( '' !== $opening ) {
			$out['text'] = $opening;
		}
		return $out;
	}

	/** The opening of a text as a person reads it. */
	public static function opening( string $source ): string {
		$plain = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $source );
		$plain = (string) preg_replace( '#<(?!/?(?:' . self::INLINE . ')\b)[^>]*>#i', ' ', $plain );
		$plain = html_entity_decode( wp_strip_all_tags( $plain ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$plain = trim( (string) preg_replace( '/\s+/u', ' ', $plain ) );
		if ( mb_strlen( $plain ) <= self::OPENING ) {
			return $plain;
		}
		$cut   = mb_substr( $plain, 0, self::OPENING + 1 );
		$space = mb_strrpos( $cut, ' ' );
		$cut   = ( false !== $space && $space > self::OPENING / 2 ) ? mb_substr( $cut, 0, $space ) : mb_substr( $cut, 0, self::OPENING );
		// The punctuation a cut can leave hanging goes, by character: a byte-wise rtrim()
		// with «–» in its list would eat the last byte of any letter ending in 0x93.
		return (string) preg_replace( '/[\s,;:.\-–—]+$/u', '', $cut ) . '…';
	}

	public static function message( string $reason ): string {
		switch ( $reason ) {
			case 'not_found':
				return __( 'This no longer exists, or it is not something the console lists.', 'zero-lingua' );
			case 'forbidden':
				return __( 'You cannot act on this item: it needs rights over the content you do not have.', 'zero-lingua' );
			case 'translate_tier':
				return __( 'This text is shared with content you cannot edit, so translating it needs an editor.', 'zero-lingua' );
			case 'approve_tier':
				return __( 'This text is site-wide or shared with content you cannot publish, so an editor has to approve or lock it.', 'zero-lingua' );
			case 'held_source_words':
				return __( 'This paragraph still carries words of the original — review it on its own row before approving it.', 'zero-lingua' );
			case 'marks_differ':
				return __( 'Adjust its links or emphasis to match the original and save it: it goes live then.', 'zero-lingua' );
			case 'translation_locked':
				return __( 'This translation is locked against re-translation.', 'zero-lingua' );
			case 'source_locked':
				return __( '«keep original» is on for this text — switch it off to translate it.', 'zero-lingua' );
			case 'answer_refused':
				return __( 'The engine answered, but its translation lost a mark or a link of the original, so it was not placed.', 'zero-lingua' );
			case 'not_in_language':
				return __( 'This content does not exist in this language, so there is nothing to translate or approve there.', 'zero-lingua' );
			case 'written_in':
				return __( 'This content is written in this language already, so nothing is owed in it.', 'zero-lingua' );
			case 'original_only':
				return __( 'This kind of content is kept in the original (Settings → content), so nothing is owed in any language.', 'zero-lingua' );
			case 'paragraph_atomic':
				return __( 'A paragraph and its pieces are locked together, and part of it is not yours to lock — nothing of it was locked.', 'zero-lingua' );
			default:
				return '';
		}
	}

	/**
	 * A list trimmed to MAX_LISTED, with the full count beside it.
	 *
	 * @param array<int,array<string,mixed>> $refused
	 * @return array{refused:array<int,array<string,mixed>>,refused_total:int}
	 */
	public static function bounded( array $refused ): array {
		return array(
			'refused'       => array_slice( array_values( $refused ), 0, self::MAX_LISTED ),
			'refused_total' => count( $refused ),
		);
	}
}
