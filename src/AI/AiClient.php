<?php
/**
 * Calls the configured provider (Claude, OpenAI or compatible, Gemini, DeepL) to translate a batch of
 * skeletons. Input/output are arrays of *skeletons* (placeholder form).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\AI;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Detect\Families;

final class AiClient {

	/** Tokens of envelope per message and per system block that no byte of ours accounts for (requestCeiling). */
	private const FRAMING = 32;

	/** The builders that talk to a CHAT model, so the ones ask() may use. DeepL's is a translation API. */
	private const CHAT_BUILDERS = array( 'callClaude', 'callOpenAi', 'callGemini', 'callWpAi' );

	/** Seconds a cloud engine's answer is waited for (a local one: 300, callOpenAi()). */
	private const TIMEOUT = 60;

	/**
	 * …and a request SENT at the reasoning effort 'high' (timeoutFor()): a reasoning model at
	 * high thinks several times as long as at low, and one batch can reach the edge of TIMEOUT.
	 */
	private const TIMEOUT_HIGH = 180;
	private const IMAGE_TIMEOUT      = 120;
	private const GEMINI_IMAGE_MODEL = 'gemini-2.5-flash-image';
	private const OPENAI_IMAGE_MODEL = 'gpt-image-1';
	private const IMAGE_MIMES        = array( 'image/jpeg', 'image/png', 'image/webp' );

	/** The pieces (L26303), built on first use: the exchange's outcome, the prompt, the model list and Message Batches. */
	private ?AiExchange $exchange = null;
	private ?AiPrompt $prompt = null;
	private ?AiModelList $models = null;
	private ?AiClaudeBatch $batches = null;

	public function __construct( private readonly AiSettings $settings ) {}

	private function exchange(): AiExchange { return $this->exchange ??= new AiExchange( $this->settings ); }
	private function prompt(): AiPrompt { return $this->prompt ??= new AiPrompt( $this->settings, $this->exchange() ); }
	private function models(): AiModelList { return $this->models ??= new AiModelList( $this->settings, $this->exchange(), $this->http() ); }
	private function batches(): AiClaudeBatch { return $this->batches ??= new AiClaudeBatch( $this->settings, $this->exchange(), $this->prompt(), $this->http(), self::TIMEOUT ); }

	/** The only door to a provider. Only a network admin can authorize a local subsite endpoint. */
	private function http(): \Closure {
		$settings = $this->settings;
		return static function ( string $url, array $args, bool $post = false ) use ( $settings ) {
			if ( $settings->subsiteBaseUrl() && ! $settings->trustedBaseUrl() ) {
				return \ZeroLingua\Security\PublicHttp::request( $url, $args, $post );
			}
			return $post ? wp_remote_post( $url, $args ) : wp_remote_get( $url, $args );
		};
	}

	public function lastError(): string {
		return $this->exchange()->lastError();
	}

	/** @return array{in:int,out:int} the units the last translateBatch() call was billed */
	public function lastUsage(): array {
		return $this->exchange()->lastUsage();
	}

	/** @return string[] the custom_ids the last submitBatch() sent, in order */
	public function lastBatchSent(): array {
		return $this->batches()->lastBatchSent();
	}

	/** @return string[] the terms that masked what the last submitBatch() sent, in order */
	public function lastBatchProtect(): array {
		return $this->batches()->lastBatchProtect();
	}

	/** @return array<string,string> custom_id => the digest of the "t" list that request sent (echoDigest()) */
	public function lastBatchDigests(): array {
		return $this->batches()->lastBatchDigests();
	}

	/**
	 * Why it failed, as a cause the product understands. lastError() keeps the engine's raw text
	 * (it may name an internal host and port) for debugging only; it never reaches a screen. The
	 * cause is classified once, here, where the failure is known first-hand.
	 */
	public function lastCause(): string {
		return $this->exchange()->lastCause();
	}

	/**
	 * The phrase a person is shown, by cause. One public map, so `test-connection` says exactly
	 * what a real failure says; a phrase says what to do when it can («load a model», «check the key»).
	 */
	public static function saidFor( string $cause ): string {
		switch ( $cause ) {
			case 'no_key':
				return /* translators: %s: where the key is entered, such as «Open console → settings → AI» */
				sprintf( __( 'No API key configured — add one in %s.', 'zero-lingua' ), \ZeroLingua\Admin\SettingsTabs::path( 'engine' ) );
			case 'no_model':
				return __( 'The engine has no model loaded — load one and try again.', 'zero-lingua' );
			case 'bad_model':
				return __( 'The selected model is not available on this account — pick another model below.', 'zero-lingua' );
			case 'unreachable':
				return __( 'AI did not answer. Try again or keep translating by hand.', 'zero-lingua' );
			case 'timeout':
				return __( 'The engine took too long to answer.', 'zero-lingua' );
			case 'auth':
				return __( 'The engine refused the API key.', 'zero-lingua' );
			case 'rate':
				return __( 'The engine is rate-limiting us — wait a moment and try again.', 'zero-lingua' );
			case 'credit':
				return __( 'Your account with the engine has no credit or quota left — top it up with the provider, then try again.', 'zero-lingua' );
			case 'http':
				return __( 'The engine answered with an error.', 'zero-lingua' );
			case 'unreadable':
				return __( 'The engine answered something we could not read.', 'zero-lingua' );
			case 'no_chat':
				return __( 'The configured engine only translates and cannot answer this question — Claude, OpenAI or Gemini can.', 'zero-lingua' );
			case 'truncated':
				return __( 'The engine ran out of room before it finished its answer — this text is too long for one request.', 'zero-lingua' );
			case 'declined':
				return __( 'The engine declined to translate this text.', 'zero-lingua' );
			case 'no_text':
				return __( 'No visible text found in this image.', 'zero-lingua' );
		}
		return __( 'The engine could not translate this.', 'zero-lingua' );
	}

	/**
	 * Cheap probe before the first click: the free model-list GET of an OpenAI-compatible endpoint.
	 *
	 * @return string cause, or '' when there is nothing to assert.
	 */
	public function probe(): string {
		if ( 'openai' !== $this->settings->provider() || '' === $this->settings->baseUrl() ) {
			return '';   // I don't know — this provider gives no free model list
		}
		$url  = rtrim( $this->settings->baseUrl(), '/' ) . '/models';
		$resp = ( $this->http() )( $url, array( 'timeout' => 4, 'redirection' => 0 ) );
		if ( is_wp_error( $resp ) ) {
			return $this->exchange()->classify( $resp->get_error_message(), 0, true );
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( $code < 200 || $code >= 300 ) {
			return $this->exchange()->classify( (string) wp_remote_retrieve_body( $resp ), $code );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		$data = is_array( $body ) ? ( $body['data'] ?? null ) : null;
		if ( ! is_array( $data ) ) {
			return 'unreadable';
		}
		// SERVER UP WITH NOTHING LOADED. This is LM Studio with the model
		// unloaded, and the most misleading case: everything answers, nothing
		// translates.
		return array() === $data ? 'no_model' : '';
	}

	/**
	 * Translate a batch of skeletons. Do-not-translate terms are masked as ⟦#n⟧ and restored after; preferred
	 * translations go into the prompt, only for terms in this batch.
	 *
	 * @param string[]              $skeletons
	 * @param string[]              $protect   do-not-translate terms (longest-first)
	 * @param array<string,string[]> $preferred source term => acceptable target forms
	 * @param string                $tone      the target language's own tone line ('' = none)
	 * @param string                $model     '' = the interactive one (AiSettings::model()); the queue
	 *                                         passes the bulk model, so the payload names what it asked
	 * @param bool                  $bulk      the queue's work: what the effort is resolved for (effortFor)
	 * @param string                $from_code the language the texts are written in, '' = unsaid (the default's)
	 * @param string                                                      $from_name …its name for the prompt; '' leaves the prompt as it always was
	 * @param array<int,array{prev_source?:string,prev_translation:string}> $previous  index => previous reference (chat models only)
	 * @param array<int,array{source:string,translation:string}>            $examples  approved human pairs for style matching
	 * @param string                                                        $refine    '' | 'shorten' | 'rephrase'
	 * @return array<int,?string> translations by index
	 */
	public function translateBatch( array $skeletons, string $language_name, array $protect, array $preferred, string $context = '', string $formality = '', string $target_code = '', string $tone = '', string $model = '', bool $bulk = false, string $from_code = '', string $from_name = '', array $previous = array(), array $examples = array(), string $refine = '' ): array {
		$this->exchange()->begin();
		$skeletons        = array_values( $skeletons );
		$miss             = array_fill( 0, count( $skeletons ), null );
		$model            = '' !== $model ? $model : $this->settings->model();

		if ( empty( $skeletons ) ) {
			return $miss;
		}
		if ( ! $this->settings->hasKey() ) {
			$this->exchange()->fail( $this->missingKeyError(), 'no_key' );
			return $miss;
		}

		[ $masked, $maps ] = $this->prompt()->maskAll( $skeletons, $protect );

		$provider = $this->settings->provider();
		$builder  = $this->builderFor( $provider );
		if ( '' === $builder ) {
			return $miss; // builderFor() recorded why. NEVER fall through to another vendor.
		}

		// DeepL is an MT API, not an LLM: it translates the masked array directly, with no brief or
		// preferred-term glossary; formality maps to its own param. Keyed off the routing table so
		// the table stays the single source of which provider reaches which builder.
		if ( 'callDeepl' === $builder ) {
			$out = $this->callDeepl( array_values( $masked ), $target_code, $formality, $from_code );
			if ( null === $out ) {
				return $miss;
			}
			foreach ( $out as $i => $text ) {
				$map       = $maps[ $i ] ?? array();
				$out[ $i ] = ( is_string( $text ) && $this->prompt()->masksSurvive( $text, $map ) ) ? $this->prompt()->unmask( $text, $map ) : null;
			}
			return array_replace( $miss, $out ); // pad to input length, defensively
		}

		[ $user, $has_prev ] = $this->prompt()->userPayload( $masked, $maps, $previous );
		$system              = $this->prompt()->systemPrompt( $language_name, $this->prompt()->glossaryFragment( $preferred, $skeletons ), $context, $formality, $tone, $from_name, $has_prev, $this->prompt()->examplesFragment( $examples ), $refine );

		$raw = $this->$builder( $system, $user, $model, $this->settings->effortFor( $bulk ), count( $masked ) );

		if ( null === $raw ) {
			return $miss;
		}

		return $this->prompt()->finish( $raw, $maps ) ?? $miss;
	}

	/**
	 * The routing table: which private builder talks to which provider, returned by NAME so the routing is a pure,
	 * testable function of the provider id.
	 *
	 * @return 'callClaude'|'callOpenAi'|'callGemini'|'callDeepl'|'callWpAi'|'' '' = unsupported (last_error set)
	 */
	private function builderFor( string $provider ): string {
		$builder = self::route( $provider );
		if ( '' === $builder ) {
			/* translators: %1$s: the configured AI provider id; %2$s: where the provider is chosen, such as «Open console → settings → AI». */
			$this->exchange()->fail( sprintf( __( 'Unsupported AI provider "%1$s" — no translation was requested. Pick a provider in %2$s.', 'zero-lingua' ), $provider, \ZeroLingua\Admin\SettingsTabs::path( 'engine' ) ) );
		}
		return $builder;
	}

	/**
	 * The routing table itself, with no side effect: builderFor() records a failure on
	 * an unknown id, and canAsk() has to ask the same table without recording one.
	 *
	 * @return 'callClaude'|'callOpenAi'|'callGemini'|'callDeepl'|'callWpAi'|''
	 */
	private static function route( string $provider ): string {
		return match ( $provider ) {
			'claude' => 'callClaude',
			'openai' => 'callOpenAi',
			'gemini' => 'callGemini',
			'deepl'  => 'callDeepl',
			'wp'     => 'callWpAi',
			default  => '',
		};
	}

	private function missingKeyError(): string {
		if ( 'wp' !== $this->settings->provider() ) {
			return __( 'No API key configured.', 'zero-lingua' );
		}
		return function_exists( 'wp_supports_ai' ) ? \ZeroLingua\WpAi\WpAiBridge::missingMessage() : __( 'WordPress AI requires WordPress 7.0 or later.', 'zero-lingua' );
	}

	/** Can the configured engine answer a question at all (ask())? DeepL cannot: it is a translation API with no model to talk to. */
	public function canAsk(): bool {
		return in_array( self::route( $this->settings->provider() ), self::CHAT_BUILDERS, true );
	}

	/**
	 * One question, one answer: a chat engine asked something that is not a translation (Detect\AiOpinion).
	 *
	 * @param string $model '' = the configured interactive model (AiSettings::model()).
	 * @param bool   $bulk  the queue's question, asked with the bulk model (the effort it gets).
	 * @return string|null the model's raw text; null = no answer (lastError()/lastCause() say why)
	 */
	public function ask( string $system, string $user, string $model = '', bool $bulk = false ): ?string {
		$this->exchange()->begin();
		if ( ! $this->settings->hasKey() ) {
			return $this->exchange()->fail( $this->missingKeyError(), 'no_key' );
		}
		$builder = $this->builderFor( $this->settings->provider() );
		if ( '' === $builder ) {
			return null; // builderFor() recorded why
		}
		if ( ! in_array( $builder, self::CHAT_BUILDERS, true ) ) {
			return $this->exchange()->fail( __( 'The configured engine only translates and cannot answer this question.', 'zero-lingua' ), 'no_chat' );
		}
		return $this->$builder( $system, $user, '' !== $model ? $model : $this->settings->model(), $this->settings->effortFor( $bulk ) );
	}

	/**
	 * How long a chat request waits: TIMEOUT_HIGH when the effort sent is 'high', TIMEOUT otherwise (none, low,
	 * medium).
	 *
	 * @param string $sent the effort in the request, '' when it carries none
	 */
	private static function timeoutFor( string $sent ): int {
		return 'high' === $sent ? self::TIMEOUT_HIGH : self::TIMEOUT;
	}

	/**
	 * Does a person's request carry 'high', and so wait TIMEOUT_HIGH? The decision claudePayload()
	 * and callOpenAi() make, for Selector\SetRoutes: the interactive model and effortFor( false ).
	 * A local endpoint waits its own 300 s. AiProviderRequestTest pins it.
	 */
	public static function sendsHigh( AiSettings $settings ): bool {
		$model = $settings->model();
		return 'high' === $settings->effortFor( false ) && match ( self::route( $settings->provider() ) ) {
			'callClaude' => AiPrompt::claudeTakesEffort( $model ),
			'callOpenAi' => '' === $settings->baseUrl() && self::openAiReasons( $model ),
			default      => false,
		};
	}

	/**
	 * The most one request can be billed, in tokens: a ceiling, not an estimate, because a batch commits the sum
	 * before any of it is known.
	 *
	 * @param array<string,mixed> $params one Messages request, as claudePayload() builds it
	 */
	public static function requestCeiling( array $params ): int {
		$system = isset( $params['system'] ) && is_scalar( $params['system'] ) ? (string) $params['system'] : '';
		$bytes  = strlen( $system );
		foreach ( (array) ( $params['messages'] ?? array() ) as $message ) {
			$bytes += strlen( is_array( $message ) ? (string) ( $message['content'] ?? '' ) : '' ) + self::FRAMING;
		}
		$max_tokens = isset( $params['max_tokens'] ) && is_numeric( $params['max_tokens'] ) ? (int) $params['max_tokens'] : 0;
		return $bytes + self::FRAMING + max( 0, $max_tokens );
	}

	/** @return array<int,mixed> */
	private static function sentList( string $user ): array {
		$decoded = json_decode( $user, true );
		return is_array( $decoded ) && is_array( $decoded['t'] ?? null ) ? array_values( $decoded['t'] ) : array();
	}

	/** @param int $asked translations a whole answer carries (wholeAnswer()); 0 = a question (ask()) */
	private function callClaude( string $system, string $user, string $model, string $effort, int $asked = 0 ): ?string {
		$payload    = $this->prompt()->claudePayload( $system, $user, $model, $effort );
		$out_cfg    = is_array( $payload['output_config'] ?? null ) ? $payload['output_config'] : array();
		$cfg_effort = isset( $out_cfg['effort'] ) && is_scalar( $out_cfg['effort'] ) ? (string) $out_cfg['effort'] : '';
		$response   = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			array(
				'timeout'     => self::timeoutFor( $cfg_effort ),
				// Never follow redirects: WP re-sends the auth header across a cross-host
				// 3xx, which would leak the API key. A translation API never redirects.
				'redirection' => 0,
				'headers'     => $this->prompt()->claudeHeaders(),
				'body'        => (string) wp_json_encode( $payload ),
			)
		);

		$body = $this->exchange()->body( $response );
		if ( null === $body ) {
			return null;
		}
		// The meter: `usage.input_tokens` / `usage.output_tokens` — the Messages API
		// response object, https://platform.claude.com/docs/en/api/messages. The
		// cache fields (`cache_creation_input_tokens`, `cache_read_input_tokens`) are
		// 0 for these requests, which set no cache_control, so they are not added.
		$usage = is_array( $body['usage'] ?? null ) ? $body['usage'] : array();
		$this->exchange()->noteUsage( (int) ( $usage['input_tokens'] ?? 0 ), (int) ( $usage['output_tokens'] ?? 0 ) );
		$stop  = EngineStop::claude( $body );
		$text  = AiPrompt::claudeText( $body );
		$whole = 'truncated' === $stop ? $this->prompt()->wholeAnswer( $text, $asked, array( self::sentList( $user ) ) ) : null;
		if ( '' !== $stop && null === $whole ) {
			// Metered above all the same: an answer cut short or declined is billed.
			$stop_reason = isset( $body['stop_reason'] ) && is_scalar( $body['stop_reason'] ) ? (string) $body['stop_reason'] : '';
			return $this->exchange()->fail( 'Claude stop_reason: ' . $stop_reason, $stop );
		}
		$text = $whole ?? $text;
		return null !== $text ? $text : $this->exchange()->fail( __( 'Unexpected Claude response.', 'zero-lingua' ) );
	}

	/**
	 * Is this OpenAI id a reasoning model (gpt-5*, gpt-6*, the o-series)? Those take `reasoning_effort` and, while
	 * reasoning, only the default temperature.
	 */
	private static function openAiReasons( string $model ): bool {
		return 1 === preg_match( '/^(?:gpt-[56]|o[134])(?![0-9])(?!.*-chat)/', $model );
	}

	/**
	 * Is this a reasoning model that does not reason unless asked (GPT-5.1, 5.2, 5.4 and 5.4's mini
	 * and nano: «none (default)»)? At 'none' it takes a temperature, so 'auto' sends no effort:
	 * auto only ever lowers a model's thinking.
	 */
	private static function openAiThinksOnlyWhenAsked( string $model ): bool {
		return 1 === preg_match( '/^gpt-5\.[124](?![0-9])/', $model );
	}

	/** @param int $asked translations a whole answer carries (wholeAnswer()); 0 = a question (ask()) */
	private function callOpenAi( string $system, string $user, string $model, string $effort, int $asked = 0 ): ?string {
		$base    = $this->settings->baseUrl();
		$local   = '' !== $base;
		$url     = ( $local ? $base : 'https://api.openai.com/v1' ) . '/chat/completions';
		$headers = array( 'content-type' => 'application/json' );
		$key     = $this->settings->apiKey();
		if ( '' !== $key && $this->exchange()->keyAllowed( $base ) ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}

		// THE REASONING EFFORT, '' when this request asks for none: a
		// model that does not reason, or, under 'auto', one that reasons only when asked
		// (openAiThinksOnlyWhenAsked()) — auto would raise its thinking from none.
		if ( ! self::openAiReasons( $model ) || ( 'auto' === $this->settings->effort() && self::openAiThinksOnlyWhenAsked( $model ) ) ) {
			$effort = '';
		}

		$payload = array( 'model' => $model );
		if ( '' === $effort ) {
			// A model that reasons refuses any temperature but its default (400, «Only the
			// default (1) value is supported»). A request that does not reason sends 0.2,
			// before `messages`.
			$payload['temperature'] = 0.2;
		}
		$payload['messages'] = array(
			array( 'role' => 'system', 'content' => $system ),
			array( 'role' => 'user', 'content' => $user ),
		);
		// Real OpenAI enforces JSON via response_format; many local OpenAI-compatible
		// servers reject/ignore it across versions, so we lean on the prompt + the
		// JSON-salvage in parse() there instead.
		if ( ! $local ) {
			$payload['response_format'] = array( 'type' => 'json_object' );
		}
		if ( '' !== $effort ) {
			// The chat/completions name for it. Only low/medium/high ever reach here
			// (AiSettings::effortFor): every current reasoning model takes those three,
			// while none/minimal/xhigh/max vary by model and an unsupported value is a 400.
			$payload['reasoning_effort'] = $effort;
		}

		$response = ( $this->http() )(
			$url,
			array(
				'timeout'     => $local ? 300 : self::timeoutFor( $effort ), // local models (esp. on CPU) can be slow
				// Don't follow redirects: WP preserves the Authorization header across a
				// cross-host 3xx, so even an allowed https endpoint couldn't bounce the key.
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => (string) wp_json_encode( $payload ),
			),
			true
		);

		$body = $this->exchange()->body( $response );
		if ( null === $body ) {
			return null;
		}
		// The meter: `usage.prompt_tokens` / `usage.completion_tokens` — the chat
		// completion object, https://platform.openai.com/docs/api-reference/chat/object.
		// The OpenAI-compatible local servers answer with the same keys, so a local
		// model is metered too — in tokens
		// nobody bills, which is still what a cap is expressed in.
		$usage = is_array( $body['usage'] ?? null ) ? $body['usage'] : array();
		$this->exchange()->noteUsage( (int) ( $usage['prompt_tokens'] ?? 0 ), (int) ( $usage['completion_tokens'] ?? 0 ) );
		$stop    = EngineStop::openAi( $body );
		$choices = is_array( $body['choices'] ?? null ) ? $body['choices'] : array();
		$first   = is_array( $choices[0] ?? null ) ? $choices[0] : array();
		$message = is_array( $first['message'] ?? null ) ? $first['message'] : array();
		$text    = is_string( $message['content'] ?? null ) ? $message['content'] : null;
		$whole   = 'truncated' === $stop ? $this->prompt()->wholeAnswer( $text, $asked, array( self::sentList( $user ) ) ) : null;
		if ( '' !== $stop && null === $whole ) {
			// Metered above all the same: an answer cut short or filtered is billed.
			$reason = is_string( $first['finish_reason'] ?? null ) ? $first['finish_reason'] : '';
			return $this->exchange()->fail( 'OpenAI finish_reason: ' . $reason, $stop );
		}
		$text = $whole ?? $text;
		return null !== $text ? $text : $this->exchange()->fail( __( 'Unexpected OpenAI response.', 'zero-lingua' ), 'unreadable' );
	}

	/** @param int $asked how many strings went out: an answer cut at MAX_TOKENS may still be whole (wholeAnswer()) */
	private function callGemini( string $system, string $user, string $model, string $effort, int $asked = 0 ): ?string {
		unset( $effort ); // Gemini's thinking is not this setting's: its request is unchanged
		$response = wp_remote_post(
			'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent',
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'content-type'   => 'application/json',
					'x-goog-api-key' => $this->settings->apiKey(),
				),
				'body' => (string) wp_json_encode(
					array(
						'systemInstruction' => array( 'parts' => array( array( 'text' => $system ) ) ),
						'contents'          => array( array( 'role' => 'user', 'parts' => array( array( 'text' => $user ) ) ) ),
						'generationConfig'  => array( 'temperature' => 0.2, 'responseMimeType' => 'application/json' ),
					)
				),
			)
		);

		$body = $this->exchange()->body( $response );
		if ( null === $body ) {
			return null;
		}
		// The meter: `usageMetadata.promptTokenCount` / `candidatesTokenCount` /
		// `totalTokenCount` — https://ai.google.dev/api/generate-content#UsageMetadata.
		// A thinking model's thoughts are billed as output and sit in the total but
		// not in `candidatesTokenCount`, so the output side is the larger of the two
		// readings: what the vendor charges, not what it printed.
		$meta = is_array( $body['usageMetadata'] ?? null ) ? $body['usageMetadata'] : array();
		$in   = (int) ( $meta['promptTokenCount'] ?? 0 );
		$this->exchange()->noteUsage( $in, max( (int) ( $meta['candidatesTokenCount'] ?? 0 ), (int) ( $meta['totalTokenCount'] ?? 0 ) - $in ) );
		$blocked = EngineStop::geminiBlock( $body );
		if ( '' !== $blocked ) {
			return $this->exchange()->fail( 'Gemini ' . $blocked, 'declined' );
		}
		$candidates = is_array( $body['candidates'] ?? null ) ? $body['candidates'] : array();
		$first      = is_array( $candidates[0] ?? null ) ? $candidates[0] : array();
		$content    = is_array( $first['content'] ?? null ) ? $first['content'] : array();
		$parts      = is_array( $content['parts'] ?? null ) ? $content['parts'] : array();
		$part0      = is_array( $parts[0] ?? null ) ? $parts[0] : array();
		$text       = is_string( $part0['text'] ?? null ) ? $part0['text'] : null;
		// Cut at its ceiling, as Claude's `max_tokens` (EngineStop::claude()): `truncated`, unless whole.
		if ( 'MAX_TOKENS' === ( is_string( $first['finishReason'] ?? null ) ? $first['finishReason'] : null ) ) {
			$text = $this->prompt()->wholeAnswer( $text, $asked, array( self::sentList( $user ) ) );
			if ( null === $text ) {
				return $this->exchange()->fail( 'Gemini finishReason: MAX_TOKENS', 'truncated' );
			}
		}
		return null !== $text ? $text : $this->exchange()->fail( __( 'Unexpected Gemini response.', 'zero-lingua' ), 'unreadable' );
	}

	/**
	 * DeepL translate: text[] in → translations[] out, same order. Returns an array
	 * indexed like the input (null where DeepL omitted one), or null on failure.
	 *
	 * @param string[] $texts
	 * @return array<int,?string>|null
	 */
	private function callDeepl( array $texts, string $target_code, string $formality, string $from_code = '' ): ?array {
		$target = $this->deeplTarget( $target_code );
		if ( '' === $target ) {
			$this->exchange()->fail( __( 'DeepL needs a target language.', 'zero-lingua' ) );
			return null;
		}
		$key  = $this->settings->apiKey();
		// Free-tier keys end in ':fx' and use a separate host.
		$host = str_ends_with( $key, ':fx' ) ? 'https://api-free.deepl.com' : 'https://api.deepl.com';

		$payload = array(
			'text'        => array_values( $texts ),
			'target_lang' => $target,
			// The meter: DeepL reports `billed_characters` per translation ONLY when
			// asked — https://developers.deepl.com/docs/api-reference/translate
			// («Only present if the show_billed_characters parameter is set to true»).
			'show_billed_characters' => true,
		);
		$f = $this->deeplFormality( $formality );
		if ( '' !== $f ) {
			$payload['formality'] = $f;
		}
		// The language written (L27077), only one DeepL reads as a source: an unknown one fails the whole request.
		$source = strtoupper( (string) strtok( $from_code, '-_' ) );
		if ( '' !== $source && in_array( $source, self::DEEPL_SOURCES, true ) && Families::base( $from_code ) !== Families::base( $target_code ) ) {
			$payload['source_lang'] = $source;
		}

		$response = wp_remote_post(
			$host . '/v2/translate',
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'content-type'  => 'application/json',
					'authorization' => 'DeepL-Auth-Key ' . $key,
				),
				'body' => (string) wp_json_encode( $payload ),
			)
		);

		$body = $this->exchange()->body( $response );
		if ( null === $body ) {
			return null;
		}
		if ( ! isset( $body['translations'] ) || ! is_array( $body['translations'] ) ) {
			$this->exchange()->fail( __( 'Unexpected DeepL response.', 'zero-lingua' ) );
			return null;
		}
		$out    = array();
		$billed = 0;
		foreach ( $body['translations'] as $t ) {
			$out[]   = isset( $t['text'] ) ? (string) $t['text'] : null;
			$billed += (int) ( $t['billed_characters'] ?? 0 );
		}
		// Characters, all on the input side: DeepL bills what it was handed, and the
		// cap for a DeepL site is expressed in characters (AiSettings::budgetUnit).
		$this->exchange()->noteUsage( $billed, 0 );
		return $out;
	}

	/** @param int $asked translations a whole answer carries (wholeAnswer()); 0 = a question (ask()) */
	private function callWpAi( string $system, string $user, string $model, string $effort, int $asked = 0 ): ?string {
		unset( $effort ); // WordPress AI Client exposes no portable reasoning-effort option.
		if ( ! function_exists( 'wp_supports_ai' ) ) {
			return $this->exchange()->fail( __( 'WordPress AI requires WordPress 7.0 or later.', 'zero-lingua' ), 'no_key' );
		}
		$res = \ZeroLingua\WpAi\WpAiBridge::generate( $system, $user, $model, $asked > 0, $this->exchange() );
		if ( ! is_wp_error( $res ) ) {
			return $res;
		}
		if ( 'truncated' === $res->get_error_code() ) {
			$data  = (array) $res->get_error_data();
			$text  = is_string( $data['text'] ?? null ) ? $data['text'] : null;
			$whole = $this->prompt()->wholeAnswer( $text, $asked, array( self::sentList( $user ) ) );
			return null !== $whole ? $whole : $this->exchange()->fail( $res->get_error_message(), 'truncated' );
		}
		return null;
	}

	/**
	 * Map a registry language code to a DeepL target_lang (uppercase; a few targets
	 * require a regional variant — EN, PT). Override per code via the
	 * `zero_lingua_deepl_target` filter.
	 */
	/** The source languages DeepL's /v2/translate takes (developers.deepl.com, «source_lang»). */
	private const DEEPL_SOURCES = array( 'AR', 'BG', 'CS', 'DA', 'DE', 'EL', 'EN', 'ES', 'ET', 'FI', 'FR', 'HE', 'HU', 'ID', 'IT', 'JA', 'KO', 'LT', 'LV', 'NB', 'NL', 'PL', 'PT', 'RO', 'RU', 'SK', 'SL', 'SV', 'TH', 'TR', 'UK', 'VI', 'ZH' );

	private function deeplTarget( string $code ): string {
		$code     = strtoupper( str_replace( '_', '-', trim( $code ) ) );
		$map      = array( 'EN' => 'EN-US', 'PT' => 'PT-PT' );
		$target   = $map[ $code ] ?? $code;
		$filtered = Hooks::filter( 'zero_lingua/deepl_target', $target, $code );
		return is_scalar( $filtered ) ? (string) $filtered : $target;
	}

	/** Map the plugin's formality to DeepL's (prefer_* is safe for langs without it). */
	private function deeplFormality( string $formality ): string {
		return match ( $formality ) {
			'formal'   => 'prefer_more',
			'informal' => 'prefer_less',
			default    => '',
		};
	}

	/**
	 * See AiExchange::classify().
	 *
	 * @param list<string> $kind
	 */
	public function classify( string $detail, int $code = 0, bool $transport = false, array $kind = array() ): string {
		return $this->exchange()->classify( $detail, $code, $transport, $kind );
	}

	/**
	 * See AiModelList::listModels().
	 *
	 * @return array<string,string>
	 */
	public function listModels( ?string $provider = null ): array {
		return $this->models()->listModels( $provider );
	}

	/**
	 * See AiClaudeBatch::submitBatch().
	 *
	 * @param array<string,string[]>                                                      $chunks
	 * @param string[]                                                                    $protect
	 * @param array<string,string[]>                                                      $preferred
	 * @param array<string,string>                                                        $from_names custom_id => the source language's name
	 * @param array<string,array<int,array{prev_source?:string,prev_translation:string}>> $previous   custom_id => index => previous texts
	 * @param array<int,array{source:string,translation:string}>                          $examples
	 */
	public function submitBatch( array $chunks, string $language_name, array $protect, array $preferred, string $context, string $formality, string $tone, string $model, ?int $allowance = null, array $from_names = array(), array $previous = array(), array $examples = array() ): string {
		return $this->batches()->submitBatch( $chunks, $language_name, $protect, $preferred, $context, $formality, $tone, $model, $allowance, $from_names, $previous, $examples );
	}

	/**
	 * See AiClaudeBatch::fetchBatch().
	 *
	 * @param array<string,string[]> $chunks
	 * @param string[]               $protect
	 * @param array<string,string>   $digests
	 * @return array{status:string,results:array<string,array<int,?string>>,failed:array<string,string>}
	 */
	public function fetchBatch( string $batch_id, array $chunks, array $protect, bool $meter = true, array $digests = array() ): array {
		return $this->batches()->fetchBatch( $batch_id, $chunks, $protect, $meter, $digests );
	}

	/** Whether the configured provider and endpoint can translate embedded text in images. */
	public function canTranslateImage(): bool {
		if ( ! $this->settings->hasKey() ) {
			return false;
		}
		$provider = $this->settings->provider();
		if ( 'gemini' === $provider ) {
			return true;
		}
		if ( 'openai' === $provider ) {
			$base = $this->settings->baseUrl();
			return '' === $base || ( '' !== (string) ( wp_parse_url( $base, PHP_URL_HOST ) ?? '' ) && $this->exchange()->keyAllowed( $base ) );
		}
		return false;
	}

	/**
	 * Translate visible text embedded inside an image while preserving visual layout and style.
	 *
	 * @return array{bytes:string,mime:string,model:string}|null
	 */
	public function translateImage( string $image_bytes, string $mime_type, string $target_language_name, string $target_code, string $context = '', string $glossary_hint = '' ): ?array {
		$this->exchange()->begin();
		if ( '' === $image_bytes || ! in_array( $mime_type, self::IMAGE_MIMES, true ) ) {
			return $this->exchange()->failNull( __( 'Unsupported image format.', 'zero-lingua' ), 'unreadable' );
		}
		if ( ! $this->settings->hasKey() ) {
			return $this->exchange()->failNull( $this->missingKeyError(), 'no_key' );
		}
		$provider = $this->settings->provider();
		if ( 'gemini' === $provider ) {
			$prompt = $this->imagePrompt( $target_language_name, $target_code, $context, $glossary_hint, true );
			return $this->geminiImage( $image_bytes, $mime_type, $prompt );
		}
		if ( 'openai' === $provider ) {
			$base = $this->settings->baseUrl();
			if ( '' !== $base && ( '' === (string) ( wp_parse_url( $base, PHP_URL_HOST ) ?? '' ) || ! $this->exchange()->keyAllowed( $base ) ) ) {
				return $this->exchange()->failNull( __( 'Invalid OpenAI endpoint URL.', 'zero-lingua' ), 'unreachable' );
			}
			$prompt = $this->imagePrompt( $target_language_name, $target_code, $context, $glossary_hint, false );
			return $this->openAiImage( $image_bytes, $mime_type, $prompt, $base );
		}
		return $this->exchange()->failNull( __( 'Image translation requires Gemini or OpenAI.', 'zero-lingua' ), 'no_chat' );
	}

	private function imagePrompt( string $language_name, string $target_code, string $context, string $glossary_hint, bool $allow_no_text = false ): string {
		$target = '' !== trim( $language_name ) ? trim( $language_name ) . " ({$target_code})" : $target_code;
		$lines  = array(
			"Edit this image by translating all visible embedded text naturally into {$target}.",
			'Preserve the exact visual layout, composition, typography, font weight, colors, lighting, background, logos, icons, and all objects unchanged.',
			'Do not add watermarks, borders, captions, or any text that does not appear in the source image.',
		);
		if ( $allow_no_text ) {
			$lines[] = 'If the image contains no visible readable text to translate, reply with only NO_TEXT and do not generate an image.';
		}
		if ( '' !== trim( $context ) ) {
			$lines[] = 'Site and brand context: ' . trim( $context );
		}
		if ( '' !== trim( $glossary_hint ) ) {
			$lines[] = 'Glossary rules: ' . trim( $glossary_hint );
		}
		return implode( "\n", $lines );
	}

	/** @return array{bytes:string,mime:string,model:string}|null */
	private function geminiImage( string $image_bytes, string $mime_type, string $prompt ): ?array {
		$response = wp_remote_post(
			'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( self::GEMINI_IMAGE_MODEL ) . ':generateContent',
			array(
				'timeout'     => self::IMAGE_TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'content-type'   => 'application/json',
					'x-goog-api-key' => $this->settings->apiKey(),
				),
				'body' => (string) wp_json_encode(
					array(
						'contents' => array(
							array(
								'role'  => 'user',
								'parts' => array(
									array(
										'inlineData' => array(
											'mimeType' => $mime_type,
											'data'     => base64_encode( $image_bytes ),
										),
									),
									array( 'text' => $prompt ),
								),
							),
						),
						'generationConfig' => array( 'responseModalities' => array( 'TEXT', 'IMAGE' ) ),
					)
				),
			)
		);
		$body = $this->exchange()->body( $response );
		if ( null === $body ) {
			return null;
		}
		$meta = is_array( $body['usageMetadata'] ?? null ) ? $body['usageMetadata'] : array();
		$in   = (int) ( $meta['promptTokenCount'] ?? 0 );
		$this->exchange()->noteUsage( $in, max( (int) ( $meta['candidatesTokenCount'] ?? 0 ), (int) ( $meta['totalTokenCount'] ?? 0 ) - $in ) );
		$blocked = EngineStop::geminiBlock( $body );
		if ( '' !== $blocked ) {
			return $this->exchange()->failNull( 'Gemini ' . $blocked, 'declined' );
		}
		$candidates = is_array( $body['candidates'] ?? null ) ? $body['candidates'] : array();
		$first      = is_array( $candidates[0] ?? null ) ? $candidates[0] : array();
		$content    = is_array( $first['content'] ?? null ) ? $first['content'] : array();
		$parts      = is_array( $content['parts'] ?? null ) ? $content['parts'] : array();
		$text_reply = '';
		foreach ( $parts as $part ) {
			if ( is_array( $part ) && is_string( $part['text'] ?? null ) ) {
				$text_reply .= ' ' . $part['text'];
			}
			$inline = is_array( $part ) ? ( $part['inlineData'] ?? $part['inline_data'] ?? null ) : null;
			$b64    = is_array( $inline ) && is_string( $inline['data'] ?? null ) ? $inline['data'] : '';
			if ( '' === $b64 || strlen( $b64 ) > 15728640 ) {
				continue;
			}
			$decoded = base64_decode( $b64, true );
			if ( is_string( $decoded ) && '' !== $decoded ) {
				$sniffed = self::sniffImageMime( $decoded );
				if ( null === $sniffed ) {
					return $this->exchange()->failNull( __( 'Unexpected Gemini response.', 'zero-lingua' ), 'unreadable' );
				}
				return array( 'bytes' => $decoded, 'mime' => $sniffed, 'model' => self::GEMINI_IMAGE_MODEL );
			}
		}
		if ( 1 === preg_match( '/^\s*NO_TEXT[.!]?\s*$/i', $text_reply ) ) {
			return $this->exchange()->failNull( __( 'No visible text found in this image.', 'zero-lingua' ), 'no_text' );
		}
		return $this->exchange()->failNull( __( 'Unexpected Gemini response.', 'zero-lingua' ), 'unreadable' );
	}

	/** @return array{bytes:string,mime:string,model:string}|null */
	private function openAiImage( string $image_bytes, string $mime_type, string $prompt, string $base ): ?array {
		$local    = '' !== $base;
		$url      = ( $local ? rtrim( $base, '/' ) : 'https://api.openai.com/v1' ) . '/images/edits';
		$boundary = '----ZeroLinguaImage' . bin2hex( random_bytes( 12 ) );
		$headers  = array( 'content-type' => 'multipart/form-data; boundary=' . $boundary );
		$key      = $this->settings->apiKey();
		if ( '' !== $key && $this->exchange()->keyAllowed( $base ) ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		$ext      = match ( $mime_type ) {
			'image/jpeg' => 'jpg',
			'image/webp' => 'webp',
			default      => 'png',
		};
		$response = ( $this->http() )(
			$url,
			array(
				'timeout'     => $local ? 300 : self::IMAGE_TIMEOUT,
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => self::multipartImageBody( $boundary, self::OPENAI_IMAGE_MODEL, $prompt, $image_bytes, $mime_type, 'source.' . $ext ),
			),
			true
		);
		$body = $this->exchange()->body( $response );
		if ( null === $body ) {
			return null;
		}
		$usage = is_array( $body['usage'] ?? null ) ? $body['usage'] : array();
		$this->exchange()->noteUsage( (int) ( $usage['input_tokens'] ?? $usage['prompt_tokens'] ?? 0 ), (int) ( $usage['output_tokens'] ?? $usage['completion_tokens'] ?? 0 ) );
		$data    = is_array( $body['data'] ?? null ) ? $body['data'] : array();
		$first   = is_array( $data[0] ?? null ) ? $data[0] : array();
		$b64     = is_string( $first['b64_json'] ?? null ) ? $first['b64_json'] : '';
		$decoded = ( '' !== $b64 && strlen( $b64 ) <= 15728640 ) ? base64_decode( $b64, true ) : false;
		if ( ! is_string( $decoded ) || '' === $decoded ) {
			return $this->exchange()->failNull( __( 'Unexpected OpenAI response.', 'zero-lingua' ), 'unreadable' );
		}
		$sniffed = self::sniffImageMime( $decoded );
		if ( null === $sniffed ) {
			return $this->exchange()->failNull( __( 'Unexpected OpenAI response.', 'zero-lingua' ), 'unreadable' );
		}
		return array( 'bytes' => $decoded, 'mime' => $sniffed, 'model' => self::OPENAI_IMAGE_MODEL );
	}

	private static function multipartImageBody( string $boundary, string $model, string $prompt, string $bytes, string $mime, string $filename ): string {
		$crlf  = "\r\n";
		$parts = array(
			"--{$boundary}{$crlf}Content-Disposition: form-data; name=\"model\"{$crlf}{$crlf}{$model}",
			"--{$boundary}{$crlf}Content-Disposition: form-data; name=\"prompt\"{$crlf}{$crlf}{$prompt}",
			"--{$boundary}{$crlf}Content-Disposition: form-data; name=\"image\"; filename=\"{$filename}\"{$crlf}Content-Type: {$mime}{$crlf}{$crlf}{$bytes}",
			"--{$boundary}--",
		);
		return implode( $crlf, $parts ) . $crlf;
	}

	public static function sniffImageMime( string $bytes ): ?string {
		if ( str_starts_with( $bytes, "\xFF\xD8\xFF" ) ) {
			return 'image/jpeg';
		}
		if ( str_starts_with( $bytes, "\x89PNG\r\n\x1A\n" ) ) {
			return 'image/png';
		}
		if ( strlen( $bytes ) >= 12 && str_starts_with( $bytes, 'RIFF' ) && 'WEBP' === substr( $bytes, 8, 4 ) ) {
			return 'image/webp';
		}
		return null;
	}
}
