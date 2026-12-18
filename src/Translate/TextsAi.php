<?php
/**
 * One step of an AiQueue job that drafts a domain's missing texts with AI.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\AI\AiClient;
use ZeroLingua\AI\AiSettings;
use ZeroLingua\AI\Usage;
use ZeroLingua\Store\TranslationMemory;

final class TextsAi {

	/** Texts per engine call. */
	public const BATCH = 25;

	/** The language msgids are written in. */
	public const SOURCE = 'en';

	/** A printf conversion: «%s», «%d», «%1$s», «%05.2f»… and never «%%». */
	private const PRINTF_RE = '/%(?:\d+\$)?[-+ 0\'#]*\d*(?:\.\d+)?[bcdeEfFgGhHosuxX]/';

	/**
	 * @param \Closure(list<string>,string,string):array{texts:array<int,?string>,cause:string,left?:list<int>,unusable?:array{why:string,cause:string,detail:string}} $draft
	 *        AiTranslator::draftTexts as the queue asks it (`$queued`), handed in so a unit test
	 *        can answer for the engine
	 */
	public function __construct(
		private readonly TextCorrections $corrections,
		private readonly AiSettings $settings,
		private readonly \Closure $draft
	) {}

	/**
	 * The `texts` part of a queue job for $domain's rows in $lang.
	 *
	 * @param list<array{context:string,msgid:string,plural:?string}> $rows
	 * @return array{domain:string,lang:string,nplurals:int,items:list<array{0:string,1:string,2:?string}>}|null
	 */
	public static function job( string $domain, string $lang, array $rows, int $nplurals ): ?array {
		if ( '' === $domain || '' === $lang || self::SOURCE === $lang ) {
			return null;
		}
		$items = array();
		foreach ( $rows as $row ) {
			if ( '' !== $row['msgid'] ) {
				$items[] = array( $row['context'], $row['msgid'], $row['plural'] );
			}
		}
		return array() === $items ? null : array(
			'domain'   => $domain,
			'lang'     => $lang,
			'nplurals' => max( 1, $nplurals ),
			'items'    => $items,
		);
	}

	/**
	 * One step of a job: the first batch of its items (BATCH, or `$size` while the queue cuts).
	 *
	 * @param array{domain:string,lang:string,nplurals:int,items:list<array{0:string,1:string,2:?string}>} $texts
	 * @return array{texts:array<string,mixed>,asked:int,written:int,skipped:int,error:string,cause:string,cut?:int,set_aside?:array<string,array{text:string,why:string,cause:string,detail:string}>}
	 *         `texts` is what is left; `cut` = items to cut in two, or `set_aside` = the one unanswerable item
	 */
	public function step( array $texts, int $size = self::BATCH ): array {
		$items = $texts['items'];
		$take  = array_splice( $items, 0, max( 1, $size ) );
		$kept  = array();
		$ask   = array();
		foreach ( $take as $i => $item ) {
			if ( isset( $this->corrections->gettext( $texts['domain'], $item[0], $item[1] )[ $texts['lang'] ] ) ) {
				continue;
			}
			$ask[ $i . 's' ] = $item[1];
			if ( null !== $item[2] && '' !== $item[2] ) {
				$ask[ $i . 'p' ] = $item[2];
			}
		}
		$out = array(
			'texts'   => $texts,
			'asked'   => 0,
			'written' => 0,
			'skipped' => count( $take ) - count( array_filter( array_keys( $ask ), static fn( $k ): bool => str_ends_with( (string) $k, 's' ) ) ),
			'error'   => '',
			'cause'   => '',
		);
		if ( array() !== $ask ) {
			$keys   = array_keys( $ask );
			$answer = ( $this->draft )( array_values( $ask ), self::SOURCE, $texts['lang'] );
			$got    = array();
			foreach ( $keys as $n => $k ) {
				$got[ $k ] = $answer['texts'][ $n ] ?? null;
			}
			// WHAT THE DRAFT LEFT UNANSWERED when it stopped part way — the batch it stopped on,
			// the ones never sent — is no skipped text: it stays on the job, first, for the next
			// step. Counted as skipped, it would leave the job unasked.
			$left = array();
			foreach ( (array) ( $answer['left'] ?? array() ) as $n ) {
				$left[ (string) ( $keys[ $n ] ?? '' ) ] = true;
			}
			$unusable = (array) ( $answer['unusable'] ?? array() );
			$drafted  = count( array_filter( $got, static fn( $t ): bool => null !== $t ) );
			if ( 0 === $drafted && array() === $unusable && ! in_array( $answer['cause'], array( '', 'refused', 'untranslated' ), true ) ) {
				$out['error'] = $this->said( $answer['cause'] );
				$out['cause'] = $answer['cause'];
				return $out;
			}
			$out['asked'] = count( $ask );
			$review       = $this->settings->autoApprove() ? TranslationMemory::REVIEW_APPROVED : TranslationMemory::REVIEW_DRAFT;
			foreach ( $take as $i => $item ) {
				if ( ! isset( $ask[ $i . 's' ] ) ) {
					continue;
				}
				if ( isset( $left[ $i . 's' ] ) || isset( $left[ $i . 'p' ] ) ) {
					$kept[] = $item;
					continue;
				}
				$one  = $got[ $i . 's' ];
				$many = isset( $ask[ $i . 'p' ] ) ? $got[ $i . 'p' ] : null;
				if ( null === $one || ! self::printfParity( $item[1], $one )
					|| ( isset( $ask[ $i . 'p' ] ) && ( null === $many || ! self::printfParity( (string) $item[2], $many ) ) ) ) {
					++$out['skipped'];
					continue;
				}
				// Asked again now: the engine took seconds, and a correction saved meanwhile
				// is the person's, not something to write over.
				if ( isset( $this->corrections->gettext( $texts['domain'], $item[0], $item[1] )[ $texts['lang'] ] ) ) {
					++$out['skipped'];
					continue;
				}
				$forms = null === $many ? $one : array_merge( array( $one ), array_fill( 0, max( 1, $texts['nplurals'] ) - 1, $many ) );
				if ( null === $this->corrections->setGettext( $texts['domain'], $item[0], $item[1], $texts['lang'], $forms, $review, TranslationMemory::ORIGIN_AI, $item[2] ) ) {
					++$out['written'];
				} else {
					++$out['skipped'];
				}
			}
			// THE ANSWER THAT COULD NOT BE USED: what it left goes back to the queue to cut, or,
			// alone, is the text that cannot be answered — set aside (the class header).
			if ( array() !== $unusable && count( $kept ) > 1 ) {
				$out['cut'] = count( $kept );
			} elseif ( array() !== $unusable && array() !== $kept ) {
				$item = (array) array_pop( $kept );
				$out['set_aside'][ ( new Hasher() )->hash( (string) $item[1] ) ] = array(
					'text'   => (string) $item[1],
					'why'    => (string) ( $unusable['why'] ?? '' ),
					'cause'  => (string) ( $unusable['cause'] ?? '' ),
					'detail' => (string) ( $unusable['detail'] ?? '' ),
				);
				++$out['skipped'];
			}
		}
		$out['texts']['items'] = array_merge( $kept, $items );
		return $out;
	}

	/**
	 * THE SENTENCE OF WHY NOTHING WAS DRAFTED, by its cause — as the language question says it
	 * (Detect\AiOpinion::said()): the licence and the month's cap, refused before any engine was
	 * asked, in their own words; an engine's failure in the phrase of its cause
	 * (AI\AiClient::saidFor()), never a bare machine word. A job's language gone from the site before its step (`lang`, and no engine
	 * asked) says so, as the language notice does: saidFor() would blame the engine.
	 */
	private function said( string $cause ): string {
		$said = match ( $cause ) {
			'license' => __( 'AI translation is a Zerø Lingua Pro feature — activate your license to unlock it.', 'zero-lingua' ),
			'budget'  => Usage::refusal( $this->settings ), // '' when the cap was raised meanwhile
			'lang'    => __( 'That language is not one of this site\'s other languages.', 'zero-lingua' ),
			default   => '',
		};
		return '' !== $said ? $said : AiClient::saidFor( $cause );
	}

	/** Whether $b keeps $a's printf placeholders: the same conversions, each as many times, in any order. Pure — unit-tested. */
	public static function printfParity( string $a, string $b ): bool {
		return self::placeholders( $a ) === self::placeholders( $b );
	}

	/**
	 * Whether $text keeps the placeholders of $msgid or, for a plural, of $plural: sprintf() never throws on it.
	 * A plural form whose plural msgid is unknown ($plural '') needs only no lone `%` nor unknown conversion.
	 */
	public static function printfFits( string $text, string $msgid, ?string $plural = null ): bool {
		return self::printfParity( $msgid, $text ) || ( '' === $plural ? ! in_array( '%', self::placeholders( $text ), true ) : null !== $plural && self::printfParity( $plural, $text ) );
	}

	/** @return list<string> The placeholders, and a lone `%` (end of text, unknown conversion) as '%'. */
	private static function placeholders( string $text ): array {
		$text = str_replace( '%%', '', $text );
		preg_match_all( self::PRINTF_RE, $text, $m );
		$list = $m[0];
		if ( str_contains( (string) preg_replace( self::PRINTF_RE, '', $text ), '%' ) ) {
			$list[] = '%';
		}
		sort( $list );
		return $list;
	}
}
