<?php
/**
 * Anthropic's Message Batches: send a language's requests at once, land them up to 24 h later (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\AI;

final class AiClaudeBatch {

	/**
	 * The `custom_id`s the last submitBatch() actually SENT — every chunk, or the
	 * prefix of them that the month's allowance could cover at its worst case.
	 *
	 * @var string[]
	 */
	private array $last_batch_sent = array();

	/**
	 * The do-not-translate terms that masked what the last submitBatch() SENT, in the order it was given them: the
	 * list its landing masks with (fetchBatch()), whatever the glossary says by then.
	 *
	 * @var string[]
	 */
	private array $last_batch_protect = array();

	/**
	 * One short digest of each request the last submitBatch() SENT, by custom_id: of its masked "t" list as it
	 * went out (echoDigest()).
	 *
	 * @var array<string,string>
	 */
	private array $last_batch_digests = array();

	/**
	 * @param \Closure(string,array<string,mixed>,bool=):(array<string,mixed>|\WP_Error) $http    AiClient's door to a provider
	 * @param int                                                                        $timeout seconds an answer is waited for (AiClient::TIMEOUT)
	 */
	public function __construct(
		private readonly AiSettings $settings,
		private readonly AiExchange $exchange,
		private readonly AiPrompt $prompt,
		private readonly \Closure $http,
		private readonly int $timeout
	) {}

	/** @return string[] the custom_ids the last submitBatch() sent, in order */
	public function lastBatchSent(): array {
		return $this->last_batch_sent;
	}

	/** @return string[] the terms that masked what the last submitBatch() sent, in order */
	public function lastBatchProtect(): array {
		return $this->last_batch_protect;
	}

	/** @return array<string,string> custom_id => the digest of the "t" list that request sent (echoDigest()) */
	public function lastBatchDigests(): array {
		return $this->last_batch_digests;
	}

	/**
	 * Submit as a Message Batch: half the price, hours instead of seconds (queue only, never while somebody
	 * waits).
	 *
	 * @param  array<string,string[]> $chunks custom_id => that request's skeletons
	 * @param  string[]               $protect
	 * @param  array<string,string[]> $preferred
	 * @param  int|null               $allowance units the month still allows; null = no cap
	 * @param  array<string,string>                                                       $from_names custom_id => the language its strings are written in ('' unsaid)
	 * @param  array<string,array<int,array{prev_source?:string,prev_translation:string}>> $previous   custom_id => index => previous texts
	 * @param  array<int,array{source:string,translation:string}>                          $examples   approved human pairs for style matching
	 * @return string the batch id; '' = nothing was sent (lastError()/lastCause() say why)
	 */
	public function submitBatch( array $chunks, string $language_name, array $protect, array $preferred, string $context, string $formality, string $tone, string $model, ?int $allowance = null, array $from_names = array(), array $previous = array(), array $examples = array() ): string {
		$this->exchange->begin();
		$this->last_batch_sent    = array();
		$this->last_batch_protect = array();
		$this->last_batch_digests = array();

		if ( 'claude' !== $this->settings->provider() ) {
			// Not a fallback and not a silence: the caller asked for a batch and
			// there is no batch to be had here. DeepL, Gemini and the OpenAI-shaped
			// endpoints have no equivalent we may bill on the customer's behalf.
			$this->exchange->fail( __( 'Batched translation is an Anthropic feature — this site is configured for another engine.', 'zero-lingua' ) );
			return '';
		}
		if ( ! $this->settings->hasKey() ) {
			$this->exchange->fail( __( 'No API key configured.', 'zero-lingua' ), 'no_key' );
			return '';
		}

		$requests  = array();
		$committed = 0;
		$used      = array();
		$digests   = array();
		$examples_text = $this->prompt->examplesFragment( $examples );
		foreach ( $chunks as $custom_id => $skeletons ) {
			$skeletons = array_values( array_filter( (array) $skeletons, 'is_string' ) );
			if ( array() === $skeletons || 1 !== preg_match( '/^[a-zA-Z0-9_-]{1,64}$/', (string) $custom_id ) ) {
				continue;
			}
			[ $masked, $maps, $hit ] = $this->prompt->maskAll( $skeletons, $protect );
			[ $user, $has_prev ]     = $this->prompt->userPayload( $masked, $maps, (array) ( $previous[ $custom_id ] ?? array() ) );
			$system                  = $this->prompt->systemPrompt( $language_name, $this->prompt->glossaryFragment( $preferred, $skeletons ), $context, $formality, $tone, (string) ( $from_names[ $custom_id ] ?? '' ), $has_prev, $examples_text );
			// The queue's work, always: a batch is never what a person waits for.
			$params                  = $this->prompt->claudePayload( $system, $user, $model, $this->settings->effortFor( true ) );
			// A PREFIX, never a pick: the chunks are in queue order, and skipping a big
			// one to fit a small one after it would translate the job out of order.
			$ceiling = AiClient::requestCeiling( $params );
			if ( null !== $allowance && $committed + $ceiling > $allowance ) {
				break;
			}
			$committed  += $ceiling;
			$used       += $hit;
			$digests[ (string) $custom_id ] = AiPrompt::echoDigest( $masked );
			$requests[]  = array(
				'custom_id' => (string) $custom_id,
				'params'    => $params,
			);
		}
		if ( array() === $requests ) {
			return '';
		}

		$response = ( $this->http )(
			'https://api.anthropic.com/v1/messages/batches',
			array(
				'timeout'     => $this->timeout,
				'redirection' => 0, // as on /v1/messages: a followed 3xx re-sends the key
				'headers'     => $this->prompt->claudeHeaders(),
				'body'        => wp_json_encode( array( 'requests' => $requests ) ),
			),
			true
		);

		$body = $this->exchange->body( $response );
		if ( null === $body ) {
			return '';
		}
		$id = isset( $body['id'] ) && is_scalar( $body['id'] ) ? (string) $body['id'] : '';
		if ( '' === $id ) {
			$this->exchange->fail( __( 'Unexpected Claude batch response.', 'zero-lingua' ) );
		}
		if ( '' !== $id ) {
			$this->last_batch_sent    = array_column( $requests, 'custom_id' );
			$this->last_batch_protect = array_values( array_intersect_key( $protect, $used ) );
			$this->last_batch_digests = $digests;
		}
		// NOTHING IS BILLED YET. A submission reports no usage — the tokens are
		// counted when the requests run, and are read off each result when the
		// batch lands (fetchBatch). The meter is in TOKENS, so batch pricing (half)
		// needs no adjustment here: it is the invoice that halves, not the count.
		return $id;
	}

	/**
	 * Poll a batch and, once it has ended, parse each result like a live answer (finish()).
	 *
	 * @param  array<string,string[]> $chunks  custom_id => skeletons, as submitted
	 * @param  string[]               $protect the terms the batch was masked with
	 * @param  bool                   $meter   false: already metered by a landing that died (Core\AiQueue)
	 * @param  array<string,string>   $digests custom_id => digest of the "t" list sent; none = not kept
	 * @return array{status:string,results:array<string,array<int,?string>>,failed:array<string,string>} status 'ended' | 'waiting' | 'error' (lastError())
	 */
	public function fetchBatch( string $batch_id, array $chunks, array $protect, bool $meter = true, array $digests = array() ): array {
		$this->exchange->begin( false );
		$out              = array( 'status' => 'error', 'results' => array(), 'failed' => array() );
		if ( '' === $batch_id || 'claude' !== $this->settings->provider() || ! $this->settings->hasKey() ) {
			return $out;
		}

		$body = $this->exchange->body( $this->getFromClaude( 'https://api.anthropic.com/v1/messages/batches/' . rawurlencode( $batch_id ) ) );
		if ( null === $body ) {
			return $out; // unreachable / 404 / rate-limited — the caller's clock decides
		}
		$status = isset( $body['processing_status'] ) && is_scalar( $body['processing_status'] ) ? (string) $body['processing_status'] : '';
		if ( 'ended' !== $status ) {
			$out['status'] = 'waiting';
			return $out;
		}

		// «Because of the potentially large size of the results, it's recommended to
		// stream results back» — we take the whole file: one request's worth is
		// batchSize() strings, and a job is bounded by the queue, not by us.
		$url      = isset( $body['results_url'] ) && is_scalar( $body['results_url'] ) ? (string) $body['results_url'] : '';
		$url      = '' !== $url ? $url : 'https://api.anthropic.com/v1/messages/batches/' . rawurlencode( $batch_id ) . '/results';
		$response = $this->getFromClaude( $url );
		if ( is_wp_error( $response ) ) {
			$this->exchange->fail( $response->get_error_message(), $this->exchange->classify( $response->get_error_message(), 0, true ) );
			return $out;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		if ( $code < 200 || $code >= 300 ) {
			$this->exchange->fail( $this->exchange->surface( 'HTTP ' . $code, $code ), $this->exchange->classify( $raw, $code ) );
			return $out;
		}

		$in            = 0;
		$billed_out    = 0;
		$out['status'] = 'ended';
		foreach ( explode( "\n", $raw ) as $line ) {
			$line = trim( $line );
			$row  = '' === $line ? null : json_decode( $line, true );
			if ( ! is_array( $row ) ) {
				continue;
			}
			$custom_id = (string) ( $row['custom_id'] ?? '' );
			$type      = (string) ( $row['result']['type'] ?? '' );
			if ( ! isset( $chunks[ $custom_id ] ) ) {
				continue; // a result for something we did not send: not ours to write
			}
			if ( 'succeeded' !== $type ) {
				// PER-REQUEST, NOT PER-BATCH. `errored` (a validation error, an
				// internal one), `canceled` and `expired` are unbilled and belong to
				// THIS request; every other line in the file is still good, so the
				// caller fails that chunk's hashes back to the normal path and keeps
				// the rest. The whole batch is never thrown away for one bad line.
				$out['failed'][ $custom_id ] = '' !== $type ? $type : 'errored';
				continue;
			}
			$message     = is_array( $row['result']['message'] ?? null ) ? $row['result']['message'] : array();
			$in         += (int) ( $message['usage']['input_tokens'] ?? 0 );
			$billed_out += (int) ( $message['usage']['output_tokens'] ?? 0 );
			// Cut at max_tokens (with no whole answer in it: wholeAnswer()) or declined: billed
			// (summed above), and failed back to the normal path with that word rather than read
			// as a broken answer.
			[ $masked, $maps ] = $this->prompt->maskAll( (array) $chunks[ $custom_id ], $protect );
			$stop              = EngineStop::claude( $message );
			$whole             = 'truncated' === $stop ? $this->prompt->wholeAnswer( AiPrompt::claudeText( $message ), count( $maps ), array( $masked, (array) $chunks[ $custom_id ] ), (string) ( $digests[ $custom_id ] ?? '' ) ) : null;
			if ( '' !== $stop && null === $whole ) {
				$out['failed'][ $custom_id ] = $stop;
				continue;
			}

			$text         = $whole ?? (string) ( AiPrompt::claudeText( $message ) ?? '' );
			$translations = '' !== $text ? $this->prompt->finish( $text, $maps ) : null;
			if ( null === $translations ) {
				$out['failed'][ $custom_id ] = 'unreadable';
				continue;
			}
			$out['results'][ $custom_id ] = $translations;
		}
		// THE METER, ONCE, FOR THE WHOLE FILE — the same `usage.input_tokens` /
		// `usage.output_tokens` the live path reads, summed over every succeeded
		// result. A batch that lands and is not recorded is a month of translation
		// the budget guard never sees. …and one that is recorded twice is a cap that
		// stops the queue early: a caller that already metered this file says so.
		if ( $meter ) {
			$this->exchange->noteUsage( $in, $billed_out );
		}
		return $out;
	}

	/**
	 * A GET to Anthropic with the same headers and the same no-redirect rule as
	 * every POST here.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	private function getFromClaude( string $url ) {
		return ( $this->http )( $url, array( 'timeout' => 30, 'redirection' => 0, 'headers' => $this->prompt->claudeHeaders() ) );
	}
}
