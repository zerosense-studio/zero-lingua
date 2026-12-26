<?php
/**
 * The provider's own model list: what each vendor's API says it serves, read to widen the model dropdown and
 * never to choose (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\AI;

final class AiModelList {

	/** @param \Closure(string,array<string,mixed>,bool=):(array<string,mixed>|\WP_Error) $http AiClient's door to a provider */
	public function __construct( private readonly AiSettings $settings, private readonly AiExchange $exchange, private readonly \Closure $http ) {}

	/**
	 * Ask the vendor which models it has (claude /v1/models, openai {base}/models, gemini /v1beta/models; DeepL
	 * has none), so the dropdown does not age with a hand-written list.
	 *
	 * @return array<string,string> model id => label; empty on failure (lastCause() says why)
	 */
	public function listModels( ?string $provider = null ): array {
		$this->exchange->begin( false );

		$provider = ( null !== $provider && '' !== $provider ) ? $provider : $this->settings->provider();
		// DeepL has no model list (`/v2/models` answers like a missing path) and `/translate` takes no
		// model, so this returns nothing to say, not an error.
		if ( 'deepl' === $provider ) {
			return array();
		}
		if ( 'wp' === $provider ) {
			return function_exists( 'wp_supports_ai' ) ? \ZeroLingua\WpAi\WpAiBridge::models() : array();
		}
		if ( ! $this->settings->hasKey( $provider ) ) {
			$this->exchange->failNull( __( 'No API key configured.', 'zero-lingua' ), 'no_key' );
			return array();
		}

		return match ( $provider ) {
			'claude' => $this->modelsClaude(),
			'openai' => $this->modelsOpenAi(),
			'gemini' => $this->modelsGemini(),
			// Same reasoning as builderFor(): no fallback arm. A provider this build
			// does not know gets no list rather than another vendor's.
			default  => array(),
		};
	}

	/** @return array<string,string> */
	private function modelsClaude(): array {
		$body = $this->exchange->body(
			( $this->http )(
				'https://api.anthropic.com/v1/models?limit=100',
				array(
					'timeout' => 15,
					// Same reason as callClaude(): WP re-sends the auth header across a
					// cross-host 3xx, which would leak the API key.
					'redirection' => 0,
					'headers'     => array(
						'x-api-key'         => $this->settings->apiKey( 'claude' ),
						'anthropic-version' => '2023-06-01',
					),
				)
			)
		);
		$data = is_array( $body ) ? ( $body['data'] ?? null ) : null;
		if ( ! is_array( $data ) ) {
			return $this->unreadableList( $body );
		}
		// Every entry of this list is a text model callable through /v1/messages, so
		// there is nothing to filter. `display_name` is the vendor's own label.
		$out = array();
		foreach ( $data as $model ) {
			$id = is_array( $model ) ? (string) ( $model['id'] ?? '' ) : '';
			if ( '' === $id ) {
				continue;
			}
			$label       = trim( (string) ( $model['display_name'] ?? '' ) );
			$out[ $id ] = '' !== $label ? $label : $id;
		}
		return $out;
	}

	/** @return array<string,string> */
	private function modelsOpenAi(): array {
		$base    = $this->settings->baseUrl();
		$url     = ( '' !== $base ? $base : 'https://api.openai.com/v1' ) . '/models';
		$headers = array();
		$key     = $this->settings->apiKey( 'openai' );
		// keyAllowed() is the SAME gate callOpenAi() uses: a key never travels to a
		// plaintext endpoint that is not local. A model list is not worth a key.
		if ( '' !== $key && $this->exchange->keyAllowed( $base ) ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		$body = $this->exchange->body( ( $this->http )( $url, array( 'timeout' => 15, 'redirection' => 0, 'headers' => $headers ) ) );
		$data = is_array( $body ) ? ( $body['data'] ?? null ) : null;
		if ( ! is_array( $data ) ) {
			return $this->unreadableList( $body );
		}
		$out = array();
		foreach ( $data as $model ) {
			$id = is_array( $model ) ? (string) ( $model['id'] ?? '' ) : '';
			// OpenAI gives no display name here, so the id IS the label — and unlike
			// the other two, its list is not all chat models (see nonChat()).
			if ( '' !== $id && ! self::nonChat( $id ) ) {
				$out[ $id ] = $id;
			}
		}
		return $out;
	}

	/** @return array<string,string> */
	private function modelsGemini(): array {
		$body = $this->exchange->body(
			( $this->http )(
				// pageSize is capped at 1000 and the catalogue is far smaller, so one
				// page is the whole list; nextPageToken is deliberately not followed.
				'https://generativelanguage.googleapis.com/v1beta/models?pageSize=1000',
				array(
					'timeout'     => 15,
					'redirection' => 0,
					// The header, not `?key=`: both authenticate, and a key in a query
					// string is a key in every access log between here and Google.
					'headers'     => array( 'x-goog-api-key' => $this->settings->apiKey( 'gemini' ) ),
				)
			)
		);
		$data = is_array( $body ) ? ( $body['models'] ?? null ) : null;
		if ( ! is_array( $data ) ) {
			return $this->unreadableList( $body );
		}
		$out = array();
		foreach ( $data as $model ) {
			if ( ! is_array( $model ) ) {
				continue;
			}
			// THE API ITSELF SAYS WHICH ONES GENERATE — no guessing from the id: the
			// same list carries embedding models (embedContent) that would fail on the
			// first translation if they reached the dropdown.
			$methods = $model['supportedGenerationMethods'] ?? array();
			if ( ! is_array( $methods ) || ! in_array( 'generateContent', $methods, true ) ) {
				continue;
			}
			// `name` is "models/gemini-2.5-flash"; callGemini() puts the bare id back
			// into that same path, so the prefix comes off here.
			$id = (string) ( $model['name'] ?? '' );
			$id = str_starts_with( $id, 'models/' ) ? substr( $id, 7 ) : $id;
			if ( '' === $id || self::nonChat( $id ) ) {
				continue;
			}
			$label      = trim( (string) ( $model['displayName'] ?? '' ) );
			$out[ $id ] = '' !== $label ? $label : $id;
		}
		return $out;
	}

	/**
	 * A 2xx whose JSON has no list where the list belongs.
	 *
	 * @param array<string,mixed>|null $body
	 * @return array<string,string> always empty — it exists for the cause it sets
	 */
	private function unreadableList( ?array $body ): array {
		if ( null !== $body ) {
			$this->exchange->failNull( __( 'The engine listed no models we could read.', 'zero-lingua' ), 'unreadable' );
		}
		return array();
	}

	/**
	 * Is this OpenAI id something other than a chat model? `/v1/models` on an OpenAI-compatible server mixes
	 * embeddings, speech and image models with chat ones (LM Studio lists text-embedding-*).
	 */
	private static function nonChat( string $id ): bool {
		foreach ( array( 'embed', 'whisper', 'tts-', '-tts', 'dall-e', 'moderation', 'rerank', 'stable-diffusion', 'clip-', 'sora', 'realtime', 'transcribe', '-audio', '-live', '-image', 'imagen', 'veo', 'aqa' ) as $marker ) {
			if ( false !== strpos( strtolower( $id ), $marker ) ) {
				return true;
			}
		}
		return false;
	}
}
