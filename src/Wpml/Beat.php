<?php
/**
 * THE RUN'S SIGN OF LIFE (Page::life(), L26853): while a job works — a plan, a dry pass, a step, an
 * undo — its row says when it last did something, at the pace of its own database work (the `query`
 * filter), at most one write every EVERY seconds. Only the run's row is written, never the store: a
 * dry check writes nothing else.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

final class Beat {

	/** At most one write of the row in this many seconds. */
	public const EVERY = 20;

	/**
	 * $work, with $option's row (an array) stamped `beat` as it goes; with $lock, stopped (a
	 * RuntimeException, which a step reports) once that lock is no longer this process's (W-09).
	 *
	 * @template T
	 * @param callable():T $work
	 * @return T
	 */
	public static function during( string $option, callable $work, ?string $lock = null ) {
		$last = time();
		$tick = static function ( $sql ) use ( $option, $lock, &$last ) {
			if ( time() - $last >= self::EVERY ) {
				$last = time(); // first: the write below runs queries of its own
				if ( null !== $lock && ! \ZeroLingua\Core\Lock::holds( $lock ) ) {
					throw new \RuntimeException( 'The import lost its database lock (the connection was reset) and another process holds it now; this step stopped. Continue it when that one ends.' );
				}
				$row  = get_option( $option );
				if ( is_array( $row ) ) {
					update_option( $option, array( 'beat' => $last ) + $row, false );
				}
			}
			return $sql;
		};
		add_filter( 'query', $tick );
		try {
			return $work();
		} finally {
			remove_filter( 'query', $tick );
		}
	}
}
