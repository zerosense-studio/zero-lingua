<?php
/**
 * Selector jobs: a job that names a set of posts and refills itself from it, chunk by chunk. A piece of
 * AiQueue (L26303): its jobs live in the AiQueueRows they share.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

use ZeroLingua\Store\TranslationMemory;

final class AiQueueSelector {

	/**
	 * SELECTOR JOBS (docs/SELECTOR-CONTRACT.md): a job that holds a SET, not a list of hashes, and re-resolves it
	 * at the start of every slice — so what somebody else translated in the meantime is never paid for twice.
	 *
	 * @var (\Closure(array<string,mixed>):array<string,mixed>)|null
	 */
	private ?\Closure $refill = null;

	public function __construct( private readonly AiQueueRows $rows ) {}

	/** Is the selector's resolution wired (a unit harness leaves it out)? */
	public function wired(): bool {
		return null !== $this->refill;
	}

	/** Wire the selector's resolution (Core\Plugin does, once). */
	public function useSelectorRefill( \Closure $refill ): void {
		$this->refill = $refill;
	}

	/**
	 * Put a SELECTOR job on the queue — or answer the live one it already is.
	 *
	 * @param array<string,mixed> $selector Selector::toArray(), one language
	 * @param int|null            $cap      strings this job may send; null = no ceiling
	 * @return array{id:string,reused:bool} id '' when the lang is empty
	 */
	public function enqueueSelector( string $key, array $selector, string $lang, int $user, ?int $cap ): array {
		if ( '' === $lang || '' === $key ) {
			return array( 'id' => '', 'reused' => false );
		}
		// Looked for and added under one lock (L25265): two tabs both missed it and queued
		// it twice. The live job is looked for in ONE read of the rows, not a get_option() each.
		$held = Lock::take( 'zl_selector_job_', 5, MINUTE_IN_SECONDS );
		try {
			foreach ( $this->rows->jobRows() as $name => $job ) {
				if ( is_array( $job ) && ( $job['key'] ?? '' ) === $key ) {
					return array( 'id' => substr( $name, strlen( AiQueue::JOB_STEM ) ), 'reused' => true );
				}
			}
			$id    = sprintf( '%.0f', microtime( true ) * 1000 ) . '_' . bin2hex( random_bytes( 4 ) );
			$added = $this->rows->addJob(
				AiQueue::JOB_STEM . $id,
				array(
					'lang'      => $lang,
					'hashes'    => array(),
					'max'       => TranslationMemory::REVIEW_DRAFT,
					'type'      => null,
					'post'      => 0,
					'key'       => $key,
					'selector'  => $selector,
					'user'      => $user,
					'cursor'    => null,
					'sent'      => 0,
					'cap'       => $cap,
					'exhausted' => false,
				)
			);
		} finally {
			if ( $held ) {
				Lock::release( 'zl_selector_job_' );
			}
		}
		$state = $this->rows->row();
		if ( '' !== $state['stopped'] && 'budget' !== $state['cause'] ) {
			$this->rows->saveState( array_merge( $state, array( 'stopped' => '', 'cause' => '', 'retries' => 0 ) ) );
		}
		$this->rows->scheduleContinuation( 0, $added );
		return array( 'id' => $id, 'reused' => false );
	}

	/**
	 * One selector job, as `/set/job` reads it.
	 *
	 * @return array{state:string,job?:array<string,mixed>,finished?:array<string,mixed>}
	 */
	public function selectorJob( string $id, ?int $owner = null ): array {
		if ( '' !== $id && 1 === preg_match( '/^[0-9]+_[a-f0-9]{8}$/', $id ) ) {
			$job = get_option( AiQueue::JOB_STEM . $id );
			if ( is_array( $job ) && isset( $job['selector'] ) && self::visible( $job, $owner ) ) {
				return array(
					'state' => 'queued',
					'job'   => array(
						'id'        => $id,
						'lang'      => (string) $job['lang'],
						'slice'     => count( (array) $job['hashes'] ),
						'sent'      => (int) ( $job['sent'] ?? 0 ),
						'cap'       => isset( $job['cap'] ) ? (int) $job['cap'] : null,
						'exhausted' => ! empty( $job['exhausted'] ),
					),
				);
			}
			$row      = get_option( AiQueue::STATE_OPTION );
			$finished = is_array( $row ) && is_array( $row['finished'] ?? null ) ? $row['finished'] : array();
			if ( isset( $finished[ $id ] ) && is_array( $finished[ $id ] ) && self::visible( $finished[ $id ], $owner ) ) {
				unset( $finished[ $id ]['user'] );
				return array( 'state' => 'finished', 'finished' => $finished[ $id ] );
			}
		}
		return array( 'state' => 'unknown' );
	}

	/**
	 * @param array<string,mixed>|null $jobs
	 * @return array<int,array{id:string,lang:string}> the live selector jobs, oldest first
	 */
	public function selectorJobs( ?array $jobs = null, ?int $owner = null ): array {
		$out = array();
		foreach ( $jobs ?? $this->rows->jobRows() as $name => $job ) {
			if ( is_array( $job ) && isset( $job['selector'] ) && self::visible( $job, $owner ) ) {
				$lang  = isset( $job['lang'] ) && is_scalar( $job['lang'] ) ? (string) $job['lang'] : '';
				$out[] = array( 'id' => substr( $name, strlen( AiQueue::JOB_STEM ) ), 'lang' => $lang );
			}
		}
		return $out;
	}

	/** @param array<string,mixed> $job */
	private static function visible( array $job, ?int $owner ): bool {
		if ( is_array( $job['selector'] ?? null ) && '@posts' === ( $job['selector']['type'] ?? '' ) ) {
			return false;
		}
		$user = isset( $job['user'] ) && is_numeric( $job['user'] ) ? (int) $job['user'] : 0;
		return null === $owner || ( $owner > 0 && $user === $owner );
	}

	/**
	 * A selector job whose slice is spent asks its selector for the next one; a job with nothing left is finished
	 * and remembered.
	 *
	 * @param array<string,mixed> $job
	 * @return array<string,mixed>|null
	 */
	public function refillSelector( string $name, array $job ): ?array {
		if ( null === $this->refill ) {
			return null; // not wired (a unit harness): leave the row for a runner that is
		}
		if ( empty( $job['exhausted'] ) ) {
			$job = ( $this->refill )( $job );
		}
		if ( array() === (array) $job['hashes'] ) {
			if ( ! empty( $job['exhausted'] ) ) {
				$this->rows->finishSelector( $name, $job );
				return null;
			}
			update_option( $name, $job, false );
			return null;
		}
		// A NEW SLICE IS NEW WORK, not a leftover: it gets its own batch on the batch
		// path (§10). «One batch per job» is about the leftovers of a landing; a slice
		// is the next unit of the set, and the cursor — not a counter — ends the loop.
		unset( $job['batch'] );
		$job['batched'] = false;
		update_option( $name, $job, false );
		return $job;
	}
}
