<?php
/**
 * THE QUEUE'S ENGINE CAUSES, SAID FOR THIS READER: the phrase of a stored cause, and the
 * strings set aside with it. Pure; AiQueue::state() asks them (out of it for its size, 03-10).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

final class QueueSaid {

	/**
	 * The phrase of an engine's cause, or '' for a cause AiClient::saidFor() does not name —
	 * known by its answer: an unknown cause gets the generic phrase, which only '' owns. No
	 * second list of causes to fall out of step with the switch in saidFor().
	 */
	public static function engine( string $cause ): string {
		$said = \ZeroLingua\AI\AiClient::saidFor( $cause );
		return '' === $cause || \ZeroLingua\AI\AiClient::saidFor( '' ) !== $said ? $said : '';
	}

	/**
	 * …and why each string was set aside, by the same rule: every writer said it in the phrase of the engine's
	 * cause (AiTranslator, TextsAi, timedOut()).
	 *
	 * @param list<array{hash:string,lang:string,text:string,why:string,cause:string,detail:string,at:int}> $aside
	 * @return list<array{hash:string,lang:string,text:string,why:string,cause:string,detail:string,at:int}>
	 */
	public static function aside( array $aside ): array {
		foreach ( $aside as $i => $entry ) {
			$said = self::engine( (string) ( $entry['cause'] ?? '' ) );
			if ( '' !== $said ) {
				$aside[ $i ]['why'] = $said;
			}
		}
		return $aside;
	}
}
