<?php
/**
 * The queue's stored rows: its job rows and its state row, read and written for AiQueue and
 * its pieces (AiQueueSelector, AiQueueBatch) since L26303, and the next run scheduled.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

use ZeroLingua\Routing\RoutesCollector;

final class AiQueueRows {

	public function __construct( private readonly RoutesCollector $routes ) {}

	/**
	 * Job row names, oldest first. Returns [] with 0 SQL when the autoloaded flag is '0'.
	 *
	 * @return string[]
	 */
	public function jobs(): array {
		$active = get_option( Persisted::AI_JOBS_ACTIVE );
		if ( '0' === $active ) {
			return array();
		}
		global $wpdb;
		$names = array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC", $wpdb->esc_like( AiQueue::JOB_STEM ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->syncActive( array() !== $names, $active );
		return $names;
	}

	public function pending(): bool {
		return array() !== $this->jobs();
	}

	/** @param array<string,mixed> $job */
	public function addJob( string $name, array $job ): bool {
		$added = add_option( $name, $job, '', false );
		if ( $added ) {
			$this->markActive( true );
		}
		return $added;
	}

	public function markActive( bool $active ): void {
		$this->syncActive( $active, get_option( Persisted::AI_JOBS_ACTIVE ) );
	}

	/** @param mixed $was */
	private function syncActive( bool $active, $was ): void {
		$want = $active ? '1' : '0';
		if ( $want !== $was ) {
			update_option( Persisted::AI_JOBS_ACTIVE, $want, true );
		}
	}

	/** @return array<string,mixed> every job row with its value, oldest first */
	public function jobRows(): array {
		$active = get_option( Persisted::AI_JOBS_ACTIVE );
		if ( '0' === $active ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC", $wpdb->esc_like( AiQueue::JOB_STEM ) . '%' ), ARRAY_A ) as $raw ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$out[ (string) $raw['option_name'] ] = maybe_unserialize( (string) $raw['option_value'] );
		}
		$this->syncActive( array() !== $out, $active );
		return $out;
	}

	/**
	 * The runner's own row (counters, stop, last step) and nothing of the jobs: runFromAdmin() runs on every
	 * manager's admin request and needs only `step` and `stopped`, while the job rows are a LIKE.
	 *
	 * @return array{done:int,skipped:int,refused:int,stopped:string,cause:string,retries:int,step:float,batch:string,retry_at:int,inside:string,died:string}
	 */
	public function row(): array {
		$row = get_option( AiQueue::STATE_OPTION );
		$row = is_array( $row ) ? $row : array();
		return array(
			'done'    => (int) ( $row['done'] ?? 0 ),
			'skipped' => (int) ( $row['skipped'] ?? 0 ),
			// The guardian's own number among the skipped: answers the model gave that
			// the write refused (a lost mark, an authored tag). Inside `skipped` too,
			// so `skipped` stays the total.
			'refused' => (int) ( $row['refused'] ?? 0 ),
			'stopped' => (string) ( $row['stopped'] ?? '' ),
			'cause'   => (string) ( $row['cause'] ?? '' ),
			'retries' => (int) ( $row['retries'] ?? 0 ),
			// Seconds the LAST step took — one model call. What the admin runner
			// reads before it starts one (see runFromAdmin).
			'step'    => (float) ( $row['step'] ?? 0 ),
			// §10 · WHAT THE BATCH PATH IS DOING — «waiting», or «it did not deliver and
			// the work went back» — as a BATCH_* word, the sentence a person reads said by
			// state() in the reader's language (batchSaid()). Its own field
			// and never `stopped`: nothing here needs a person, and a queue that
			// offered a «resume» button for a batch still in flight would be lying.
			'batch'   => (string) ( $row['batch'] ?? '' ),
			// THE RETRY'S WAIT: no runner asks the engine before this
			// time, and it exists only while a transient cause is being waited out — see
			// refuse() and saveState(). 0 = nothing to wait for.
			'retry_at' => (int) ( $row['retry_at'] ?? 0 ),
			// The job of the step running now, '' between steps: found by the next runner, which has
			// the lock, its process died (AiQueue::runBatch()). `died` = the job that happened to once.
			'inside'   => (string) ( $row['inside'] ?? '' ),
			'died'     => (string) ( $row['died'] ?? '' ),
		);
	}

	/**
	 * Write back a job the runner holds — only while its row still exists. clear() deletes the
	 * rows while a step may be waiting on the model, and update_option() on a missing row
	 * inserts it: «Clear» would empty the queue, the step put its job back, and the runner go on
	 * paying for it. A job cleared meanwhile stays cleared.
	 *
	 * @param array<string,mixed> $job
	 */
	public function putJob( string $name, array $job ): void {
		global $wpdb;
		if ( array() === (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name = %s", $name ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the row, not this process's cached copy of it.
			wp_cache_delete( $name, 'options' );
			return;
		}
		update_option( $name, $job, false );
	}

	/** @param array<string,mixed> $state */
	public function saveState( array $state ): void {
		// The finished selector jobs ride the same row and are written only by
		// finishSelector(); every other write keeps them as they are.
		$row      = get_option( AiQueue::STATE_OPTION );
		$finished = is_array( $row ) && is_array( $row['finished'] ?? null ) ? $row['finished'] : array();
		// …and so do the strings set aside: written by the step that set them aside (setAside()),
		// kept by every other write, and absent from a row that never had one.
		$aside    = array_key_exists( 'aside', $state ) ? (array) $state['aside'] : ( is_array( $row ) && is_array( $row['aside'] ?? null ) ? $row['aside'] : array() );
		// The retry's wait lives only while a retry is owed: anything that zeroes the
		// retries (a step that answered, a resume, new work clearing a stop) or stops the
		// queue drops it, so no caller has to remember to, and a queue that never met a rate
		// limit stores no `retry_at`.
		$int      = static fn( string $k ): int => isset( $state[ $k ] ) && is_numeric( $state[ $k ] ) ? (int) $state[ $k ] : 0;
		$str      = static fn( string $k ): string => isset( $state[ $k ] ) && is_scalar( $state[ $k ] ) ? (string) $state[ $k ] : '';
		$step     = isset( $state['step'] ) && is_numeric( $state['step'] ) ? (float) $state['step'] : 0.0;
		$retry_at = $int( 'retry_at' );
		$waiting  = $retry_at > 0 && $int( 'retries' ) > 0 && '' === $str( 'stopped' );
		update_option(
			AiQueue::STATE_OPTION,
			array(
				'done'    => $int( 'done' ),
				'skipped' => $int( 'skipped' ),
				'refused' => $int( 'refused' ),
				'stopped' => $str( 'stopped' ),
				'cause'   => $str( 'cause' ),
				'retries' => $int( 'retries' ),
				'step'    => round( $step, 1 ),
				'batch'   => $str( 'batch' ),
			) + ( $waiting ? array( 'retry_at' => $retry_at ) : array() ) + array_filter( array( 'inside' => $str( 'inside' ), 'died' => $str( 'died' ) ) ) + ( array() === $finished ? array() : array( 'finished' => $finished ) ) + ( array() === $aside ? array() : array( 'aside' => array_values( $aside ) ) ),
			false
		);
	}

	/**
	 * A job whose hashes have moved: keep the row when work remains, take it away
	 * when none does — and then rebuild the post's routes, same as the batch route
	 * and the normal step, because a translated title is a translated slug.
	 *
	 * @param array<string,mixed> $job
	 */
	public function settle( string $name, array $job, int $translated ): void {
		if ( array() !== (array) $job['hashes'] || ( isset( $job['selector'] ) && empty( $job['exhausted'] ) ) ) {
			$this->putJob( $name, $job );
			return;
		}
		if ( isset( $job['selector'] ) ) {
			$this->finishSelector( $name, $job );
		} else {
			delete_option( $name );
		}
		$post_id = isset( $job['post'] ) && is_numeric( $job['post'] ) ? (int) $job['post'] : 0;
		if ( $post_id > 0 && $translated > 0 ) {
			$post = get_post( $post_id );
			if ( $post instanceof \WP_Post ) {
				$this->routes->onSave( $post->ID, $post );
			}
		}
	}

	/**
	 * Arm the cron continuation while work remains, for NOW by default: WordPress throttles the spawn,
	 * so only the retry's delay means anything. The armed event (autoloaded) is asked before pending()
	 * (a LIKE), and an enqueue that just added its row ($queued) asks no LIKE at all.
	 */
	public function scheduleContinuation( int $delay = 0, bool $queued = false ): void {
		if ( ! wp_next_scheduled( AiQueue::EVENT ) && ( $queued || $this->pending() ) ) {
			wp_schedule_single_event( time() + $delay, AiQueue::EVENT );
		}
	}

	/** @param array<string,mixed> $job */
	public function finishSelector( string $name, array $job ): void {
		delete_option( $name );
		$row      = get_option( AiQueue::STATE_OPTION );
		$row      = is_array( $row ) ? $row : array();
		$finished = is_array( $row['finished'] ?? null ) ? $row['finished'] : array();
		$finished[ substr( $name, strlen( AiQueue::JOB_STEM ) ) ] = array(
			'user'   => isset( $job['user'] ) && is_numeric( $job['user'] ) ? (int) $job['user'] : 0,
			'at'     => time(),
			'sent'   => isset( $job['sent'] ) && is_numeric( $job['sent'] ) ? (int) $job['sent'] : 0,
			'capped' => ! empty( $job['capped'] ),
		);
		$row['finished'] = array_slice( $finished, -AiQueue::FINISHED_KEPT, null, true );
		update_option( AiQueue::STATE_OPTION, $row, false );
	}
}
