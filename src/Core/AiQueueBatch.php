<?php
/**
 * The queue's batch step: a job sent as one provider batch and landed when it comes back. A piece of AiQueue
 * (L26303): its jobs live in the AiQueueRows they share.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

use ZeroLingua\AI\AiSettings;
use ZeroLingua\AI\AiTranslator;
use ZeroLingua\AI\Usage;

final class AiQueueBatch {

	/**
	 * §10 · What the batch path is doing, as the row keeps it — a word, said for the reader by
	 * batchSaid(): the budget leaves no room for a batch; part of the work is out; all
	 * of it is out; it expired; it landed with BATCH_FAILED<n> requests in error.
	 */
	public const BATCH_TIGHT   = 'tight';
	public const BATCH_PARTIAL = 'partial';
	public const BATCH_OUT     = 'out';
	public const BATCH_EXPIRED = 'expired';
	public const BATCH_FAILED  = 'failed:';

	public function __construct(
		private readonly AiQueueRows $rows,
		private readonly AiSettings $settings,
		private readonly AiTranslator $translator
	) {}

	/**
	 * Is the batch path on here? Off unless the owner switches it on in Settings → AI (half the price,
	 * the answer within the hour); the `zero_lingua/ai_batch` filter has the last word. Claude only:
	 * the Message Batches API is Anthropic's, and AiClient::submitBatch() refuses the others out loud.
	 */
	public function batchOn(): bool {
		return 'claude' === $this->settings->provider() && (bool) Hooks::filter( 'zero_lingua/ai_batch', SiteOptions::aiBatch() );
	}

	/**
	 * One job's turn on the batch path: submit, poll, land, or give the work back. A second way to EXECUTE the
	 * queue's jobs, never a second queue: same rows, FIFO, lock, counters and cron event.
	 *
	 * @param  array<string,mixed> $job the head job's row, as read
	 * @return string '' = run the normal step; 'waiting' = a batch is out, poll later;
	 *                'landed' | 'freed' = the row changed, re-read it
	 */
	public function batchStep( string $name, array $job ): string {
		if ( ! $this->batchOn() || ( is_array( $job['selector'] ?? null ) && ! empty( $job['selector']['force'] ) ) ) { // a batch only sends what is owed
			return '';
		}
		$batch = is_array( $job['batch'] ?? null ) ? $job['batch'] : array();

		if ( array() === $batch ) {
			if ( ! empty( $job['batched'] ) ) {
				return ''; // this job has had its batch; the rest goes the normal way
			}
			// THE BUDGET IS ASKED BEFORE THE BATCH IS SUBMITTED, not after it lands.
			// A batch is spending — a hundred requests authorised in one POST — and a
			// month already over its cap must not be able to authorise them. Answered
			// with a plain '' so the normal step below runs and stops the queue with
			// the meter's own reason, which is the phrase the panel already paints.
			if ( '' !== Usage::refusal( $this->settings ) ) {
				return '';
			}
			// …AND WHAT IT MAY AUTHORISE IS WHAT THE MONTH HAS LEFT. «Not over yet» alone
			// would let a batch sent at 79 % of the cap land hours later at twice it. The allowance is counted at the batch's worst case
			// (AiClient::requestCeiling): what fits is sent, what does not stays on the
			// job for the normal path, which is checked call by call and stops at the cap.
			$hashes = array_values( array_map( static fn( mixed $h ): string => is_scalar( $h ) ? (string) $h : '', (array) $job['hashes'] ) );
			$lang   = isset( $job['lang'] ) && is_scalar( $job['lang'] ) ? (string) $job['lang'] : '';
			$max    = isset( $job['max'] ) && is_scalar( $job['max'] ) ? (string) $job['max'] : 'approved';
			$sent   = $this->translator->submitBatch( $hashes, $lang, $max, Usage::headroom( $this->settings ) );
			if ( '' === $sent['id'] ) {
				if ( $sent['held'] > 0 && '' === $sent['error'] ) {
					// Not even one request fits. The job gives up its batch — asking again
					// on every step would rebuild the whole request set for nothing — and
					// goes on the normal way; the meter stops it at the cap.
					$job['batched'] = true;
					$this->rows->putJob( $name, $job );
					$this->noteBatch( self::BATCH_TIGHT );
				}
				// Nothing was sent (no work, a refused key, an unreachable API, no room).
				// The normal step runs and reports it through the existing machinery.
				return '';
			}
			// `polled` starts now: a batch just submitted has nothing to report. `protect`: the terms
			// that masked what was sent, so the landing reads against them, not an edited glossary;
			// `digests`: one per request, so the landing knows a cut echo (AiClient::fetchBatch()).
			$job['batch']   = array( 'id' => $sent['id'], 'sent' => time(), 'polled' => time(), 'model' => $sent['model'], 'chunks' => $sent['chunks'], 'protect' => $sent['protect'], 'digests' => $sent['digests'] );
			$job['batched'] = true;
			$this->rows->putJob( $name, $job );
			$this->noteBatch( $sent['held'] > 0 ? self::BATCH_PARTIAL : self::BATCH_OUT );
			return 'waiting';
		}

		// A batch lands from cron (an admin page only when cron is past its grace, runFromAdmin()), or a
		// site whose cron never fires would hold a billed batch for ever. Polling is rate-limited here:
		// the cron event can respawn within a minute, and a batch takes an hour.
		if ( time() - (int) ( $batch['polled'] ?? 0 ) < AiQueue::BATCH_POLL ) {
			return 'waiting';
		}
		$batch['polled'] = time();
		$job['batch']    = $batch;
		$this->rows->putJob( $name, $job );

		// A landed file is metered once: the job records `metered` after the meter and before the
		// writes, so a landing that dies in between re-lands what is left without metering the file
		// again (and stopping the queue early). The flag goes with `batch` when the landing settles.
		$metered = ! empty( $batch['metered'] );
		$lang   = isset( $job['lang'] ) && is_scalar( $job['lang'] ) ? (string) $job['lang'] : '';
		$max    = isset( $job['max'] ) && is_scalar( $job['max'] ) ? (string) $job['max'] : 'approved';
		$type   = isset( $job['type'] ) && is_string( $job['type'] ) ? $job['type'] : null;
		$landed = $this->translator->landBatch(
			(string) $batch['id'],
			(array) ( $batch['chunks'] ?? array() ),
			$lang,
			$max,
			$type,
			(string) ( $batch['model'] ?? '' ),
			! $metered,
			$metered ? null : function () use ( $name, $job ): void {
				$job['batch']['metered'] = true;
				$this->rows->putJob( $name, $job );
			},
			is_array( $batch['protect'] ?? null ) ? array_map( 'strval', $batch['protect'] ) : null, // none: submitted by a version that did not keep it
			is_array( $batch['digests'] ?? null ) ? array_map( 'strval', $batch['digests'] ) : null  // …nor these
		);

		if ( 'ended' !== $landed['status'] ) {
			if ( time() - (int) ( $batch['sent'] ?? 0 ) < AiQueue::BATCH_WINDOW ) {
				return 'waiting';
			}
			// The expiry is product behaviour: 24 hours with no result hands the work back, as
			// Anthropic expires the batch and bills nothing unrun. The hashes stay in the row while a
			// batch is out, so giving them back is dropping the batch record.
			unset( $job['batch'] );
			$this->rows->putJob( $name, $job );
			$this->noteBatch( self::BATCH_EXPIRED );
			return 'freed';
		}

		unset( $job['batch'] );
		$job['hashes'] = array_values( array_diff( (array) $job['hashes'], $landed['resolved'] ) );

		$state             = $this->rows->row();
		$state['done']    += $landed['translated'];
		$state['skipped'] += $landed['skipped'] + $landed['locked'] + (int) ( $landed['refused'] ?? 0 );
		$state['refused']  = (int) ( $state['refused'] ?? 0 ) + (int) ( $landed['refused'] ?? 0 );
		$state['batch']    = $landed['failed'] > 0 ? self::BATCH_FAILED . (int) $landed['failed'] : '';
		$this->rows->saveState( $state );
		$this->rows->settle( $name, $job, (int) $landed['translated'] );
		return 'landed';
	}

	/** Say what the batch path is doing — a BATCH_* word — without touching the stop reason. */
	private function noteBatch( string $what ): void {
		$this->rows->saveState( array_merge( $this->rows->row(), array( 'batch' => $what ) ) );
	}
}
