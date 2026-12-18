<?php
/**
 * THE SAME RUN IS PAID ONCE (L25265). A double click or a second tab asking for the same strings in the same
 * language sent the model the same request twice.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\AI;

use ZeroLingua\Core\Lock;

final class OneRun {

	/**
	 * $work alone for these strings in $lang; behind the same run in another request, $after()
	 * once that one is done (the store already holds what it wrote).
	 *
	 * @template T of array
	 * @param string[]      $hashes
	 * @param callable(): T $work
	 * @param callable(): T $after
	 * @return T
	 */
	public static function once( array $hashes, string $lang, callable $work, callable $after ): array {
		$hashes = array_values( array_unique( array_filter( array_map( 'strval', $hashes ) ) ) );
		sort( $hashes );
		$stem = 'zl_ai_' . substr( md5( $lang . '|' . implode( ',', $hashes ) ), 0, 16 ) . '_';
		if ( ! Lock::take( $stem ) ) {
			if ( Lock::take( $stem, MINUTE_IN_SECONDS ) ) {
				Lock::release( $stem );
			}
			return $after();
		}
		try {
			return $work();
		} finally {
			Lock::release( $stem );
		}
	}

	/**
	 * What a forced run answers behind the same run: nothing written here, nothing refused, no error.
	 *
	 * @param string[] $hashes
	 * @return array{translated:int,skipped:int,refused:int,locked:int,frozen:int,error:string,error_detail:string,cause:string,glossary_review:int}
	 */
	public static function nothing( array $hashes ): array {
		return array( 'translated' => 0, 'skipped' => count( $hashes ), 'refused' => 0, 'locked' => 0, 'frozen' => 0, 'error' => '', 'error_detail' => '', 'cause' => '', 'glossary_review' => 0 );
	}
}
