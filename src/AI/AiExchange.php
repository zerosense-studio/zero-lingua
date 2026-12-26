<?php
/**
 * One exchange with a provider, as AiClient and its pieces (AiModelList, AiClaudeBatch) read it: what the last
 * call failed with and what it cost, and the helpers that read a response into those (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\AI;

final class AiExchange {

	private string $last_error = '';
	private string $last_cause = '';

	/**
	 * What the last call COST, as the vendor reported it: input and output units (tokens; billed characters for
	 * DeepL, all on the input side).
	 *
	 * @var array{in:int,out:int}
	 */
	private array $last_usage = array( 'in' => 0, 'out' => 0 );

	public function __construct( private readonly AiSettings $settings ) {}

	/** A new call: no error, no cause — and, unless told otherwise, nothing billed yet. */
	public function begin( bool $usage = true ): void {
		$this->last_error = '';
		$this->last_cause = '';
		if ( $usage ) {
			$this->last_usage = array( 'in' => 0, 'out' => 0 );
		}
	}

	public function lastError(): string {
		return $this->last_error;
	}

	public function lastCause(): string {
		return $this->last_cause;
	}

	/** @return array{in:int,out:int} */
	public function lastUsage(): array {
		return $this->last_usage;
	}

	/**
	 * Classify by what is known (transport, HTTP code) and only then by the body, which is still
	 * read: LM Studio says «no models loaded» with a 200. A timeout means the answer did not come
	 * (cURL transfer or stream read timeout); a lookup or connect timeout reached nothing and is
	 * `unreachable`, so an outage stops the queue with every string kept (AiQueue::outlasted()).
	 *
	 * @param list<string> $kind the error's own machine words (`error.type`, `error.code`), for outOfCredit()
	 */
	public function classify( string $detail, int $code = 0, bool $transport = false, array $kind = array() ): string {
		$d = strtolower( $detail );
		if ( $transport ) {
			$late = ( false !== strpos( $d, 'timed out after' ) && false !== strpos( $d, 'bytes received' ) ) || false !== strpos( $d, 'fsocket timed out' );
			return $late ? 'timeout' : 'unreachable';
		}
		if ( self::outOfCredit( $d, $code, $kind ) ) {
			return 'credit';
		}
		if ( 401 === $code || 403 === $code ) {
			return 'auth';
		}
		if ( 429 === $code ) {
			return 'rate';
		}
		// The provider is down or overloaded (a gateway, «service unavailable», Anthropic's 529):
		// a wait mends it, so the unattended queue retries instead of stopping until somebody
		// presses resume (audit 03-10).
		if ( in_array( $code, array( 502, 503, 504, 529 ), true ) ) {
			return 'unreachable';
		}
		if ( false !== strpos( $d, 'no models loaded' ) || false !== strpos( $d, 'no model' ) ) {
			return 'no_model';
		}
		if ( false !== strpos( $d, 'model_not_found' ) || ( 404 === $code && ( in_array( 'not_found_error', $kind, true ) || false !== strpos( $d, 'model' ) ) ) ) {
			return ( 'openai' === $this->settings->provider() && '' !== $this->settings->baseUrl() ) ? 'no_model' : 'bad_model';
		}
		if ( $code > 0 ) {
			return 'http';
		}
		return '';
	}

	/**
	 * An account out of credit: every request fails until somebody pays, so the queue stops with its own phrase
	 * instead of waiting or retrying.
	 *
	 * @param string       $detail the error text, lowercased
	 * @param list<string> $kind   the error's own machine words (classify())
	 */
	private static function outOfCredit( string $detail, int $code, array $kind ): bool {
		return 402 === $code
			|| 456 === $code
			|| ( 429 === $code && in_array( 'insufficient_quota', $kind, true ) )
			|| ( 400 === $code && str_contains( $detail, 'credit balance is too low' ) );
	}

	/** Keep the last call's cost and add it to the month's meter (AI\Usage). */
	public function noteUsage( int $in, int $out ): void {
		$this->last_usage = array( 'in' => max( 0, $in ), 'out' => max( 0, $out ) );
		Usage::record( $this->settings->provider(), $in, $out );
	}

	/**
	 * Whether the API key may go to this endpoint: the official OpenAI API, any https endpoint, or a
	 * loopback host (LM Studio, Ollama). Never in plaintext to a remote http host, so pointing
	 * base_url at another server cannot exfiltrate the key. Local models usually need no key.
	 */
	public function keyAllowed( string $base ): bool {
		if ( '' === $base ) {
			return true; // official OpenAI (https)
		}
		$parts  = wp_parse_url( $base );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( 'https' === $scheme ) {
			return true;
		}
		$host = trim( strtolower( (string) ( $parts['host'] ?? '' ) ), '[]' ); // strip IPv6 brackets, e.g. [::1]
		return in_array( $host, array( 'localhost', '127.0.0.1', '::1', 'host.docker.internal' ), true )
			|| str_ends_with( $host, '.local' );
	}

	/**
	 * @param array<string,mixed>|\WP_Error $response
	 * @return array<string,mixed>|null
	 */
	public function body( $response ): ?array {
		if ( is_wp_error( $response ) ) {
			// TRANSPORT: there was no response. Said here, where it is on record,
			// instead of deduced later from a «cURL error 7» — the same fact read
			// out of a text is the same fact with a layer of guessing on top.
			$this->fail( $response->get_error_message(), $this->classify( $response->get_error_message(), 0, true ) );
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$body = json_decode( $raw, true );

		// An `error` field (a string, or an object with `message`) means the provider
		// or local server rejected the request — surface its text (e.g. "Context size
		// has been exceeded") instead of a generic parse failure downstream. Local
		// OpenAI-compatible servers often return such errors with HTTP 200.
		if ( is_array( $body ) && isset( $body['error'] ) ) {
			$err = is_array( $body['error'] ) ? (string) ( $body['error']['message'] ?? '' ) : (string) $body['error'];
			// Its machine words beside it: OpenAI says `insufficient_quota` only there (outOfCredit()).
			$kind = is_array( $body['error'] ) ? array_values( array_filter( array( $body['error']['type'] ?? null, $body['error']['code'] ?? null ), 'is_string' ) ) : array();
			// The cause is classified from the raw body, not from what surface() lets through (which may
			// hide «no models loaded» behind «Upstream error»): hidden from the caller is not unread here.
			$this->fail( $this->surface( '' !== $err ? $err : 'HTTP ' . $code, $code ), $this->classify( $err, $code, false, $kind ) );
			return null;
		}
		if ( $code < 200 || $code >= 300 ) {
			$this->fail( $this->surface( 'HTTP ' . $code . ( '' !== $raw ? ': ' . mb_substr( $raw, 0, 200 ) : '' ), $code ), $this->classify( $raw, $code ) );
			return null;
		}
		if ( ! is_array( $body ) ) {
			// A 2xx with a non-JSON body (proxy error page, truncated stream) must
			// still set lastError(), or the caller sees a silent all-null batch and
			// keeps firing the remaining chunks at a broken endpoint.
			$this->fail( $this->surface( 'Unexpected non-JSON response (HTTP ' . $code . ')' . ( '' !== $raw ? ': ' . mb_substr( $raw, 0, 200 ) : '' ), $code ), 'unreadable' );
			return null;
		}
		return $body;
	}

	/**
	 * @return array<int,?string>|null
	 */
	public function parse( string $raw, int $expected ): ?array {
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			// Try to salvage a JSON object embedded in prose.
			if ( preg_match( '/\{.*\}/s', $raw, $m ) ) {
				$data = json_decode( $m[0], true );
			}
		}
		$list = is_array( $data ) ? ( $data['t'] ?? $data ) : null;
		if ( ! is_array( $list ) ) {
			$snippet = trim( (string) preg_replace( '/\s+/', ' ', $raw ) );
			/* translators: %s: a truncated snippet of the raw model output. */
			return $this->failNull( sprintf( __( 'Could not parse model output: %s', 'zero-lingua' ), mb_substr( $snippet, 0, 200 ) ) );
		}

		$out  = array();
		$list = array_values( $list );
		for ( $i = 0; $i < $expected; $i++ ) {
			$value     = $list[ $i ] ?? null;
			$out[ $i ] = is_string( $value ) ? $value : null;
		}
		return $out;
	}

	/**
	 * What upstream-error text reaches the caller. Official providers' messages pass through. A
	 * custom base_url may reflect an internal service, so a non-admin caller gets a generic
	 * "upstream error (HTTP N)" and the detail is logged; the admin who set base_url still sees it.
	 */
	public function surface( string $detail, int $code ): string {
		if ( 'openai' === $this->settings->provider()
			&& '' !== $this->settings->baseUrl()
			&& ! current_user_can( 'manage_options' ) ) {
			error_log( '[ZeroLingua] AI upstream error (HTTP ' . $code . '): ' . $this->redactKey( $detail ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			/* translators: %d: the upstream HTTP status code. */
			return sprintf( __( 'Upstream error (HTTP %d).', 'zero-lingua' ), $code );
		}
		// Official vendors get their body passed through (their errors are the useful
		// ones), but never verbatim: a provider that echoes the submitted credential
		// back in an error would put it straight into last_error → the panel → a
		// support-ticket screenshot. Cheap, unconditional, and it costs nothing when
		// the body is clean.
		return $this->redactKey( $detail );
	}

	/**
	 * Remove the configured API key from anything on its way to a human. Belt to the masking braces' suspenders:
	 * masking protects the CONTENT we send, this protects the CREDENTIAL in what we get back.
	 */
	private function redactKey( string $text ): string {
		$key = $this->settings->apiKey();
		if ( '' === $key || strlen( $key ) < 8 || ! str_contains( $text, $key ) ) {
			return $text;
		}
		return str_replace( $key, '[redacted]', $text );
	}

	public function fail( string $message, string $cause = '' ): ?string {
		$this->last_error = $message;
		$this->last_cause = '' !== $cause ? $cause : $this->classify( $message );
		return null;
	}

	public function failNull( string $message, string $cause = '' ): null {
		$this->last_error = $message;
		$this->last_cause = '' !== $cause ? $cause : $this->classify( $message );
		return null;
	}
}
