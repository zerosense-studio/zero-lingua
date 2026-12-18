<?php
/**
 * Lazy bridge to WordPress Core AI Client / Connectors API (WP 7.0+, optional `'wp'` provider).
 * Loaded only when WP 7.0+ AI is queried or used: zero files loaded on anonymous visits or WP < 7.0.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\WpAi;

use WordPress\AiClient\AiClient as CoreAiClient;
use WordPress\AiClient\Providers\DTO\ProviderModelsMetadata;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Models\DTO\ModelRequirements;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use ZeroLingua\AI\AiExchange;

final class WpAiBridge {

	/** Structured JSON schema for translateBatch() responses: {"t": ["...", ...]}. */
	private const TRANSLATION_SCHEMA = array(
		'type'       => 'object',
		'properties' => array(
			't' => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
		),
		'required'   => array( 't' ),
	);

	/** Whether this optional module is active in the current WordPress runtime. */
	public static function active(): bool {
		return self::supported();
	}

	/** Whether WordPress Core AI Client (WP 7.0+) is present and enabled. */
	public static function supported(): bool {
		return function_exists( 'wp_supports_ai' ) && function_exists( 'wp_ai_client_prompt' ) && wp_supports_ai();
	}

	/** Whether at least one WordPress AI connector is ready for text generation. */
	public static function ready(): bool {
		if ( ! self::supported() ) {
			return false;
		}
		try {
			return (bool) wp_ai_client_prompt()->is_supported_for_text_generation();
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Active text-generation connectors registered in WordPress' ProviderRegistry.
	 *
	 * @return array<string,string> provider_id => display name (e.g. ['anthropic' => 'Anthropic'])
	 */
	public static function connectors(): array {
		$out = array();
		foreach ( self::textProviders() as $entry ) {
			$provider = $entry->getProvider();
			$id       = $provider->getId();
			if ( '' !== $id ) {
				$name       = trim( $provider->getName() );
				$out[ $id ] = '' !== $name ? $name : $id;
			}
		}
		return $out;
	}

	/**
	 * Available text-generation models across configured WordPress AI connectors.
	 *
	 * @return array<string,string> "<provider_id>/<model_id>" => "<Provider> — <Model>"
	 */
	public static function models(): array {
		$out = array();
		foreach ( self::textProviders() as $entry ) {
			$provider = $entry->getProvider();
			$pid      = $provider->getId();
			if ( '' === $pid ) {
				continue;
			}
			$pname = trim( $provider->getName() ) ?: $pid;
			foreach ( $entry->getModels() as $model ) {
				$mid = $model->getId();
				if ( '' === $mid ) {
					continue;
				}
				$mname                    = trim( $model->getName() ) ?: $mid;
				$out[ $pid . '/' . $mid ] = $pname . ' — ' . $mname;
			}
		}
		return $out;
	}

	/** WordPress admin screen where site connectors and credentials are managed. */
	public static function connectorsUrl(): string {
		return esc_url_raw( admin_url( 'options-connectors.php' ) );
	}

	/**
	 * Snapshot payload for Settings → AI (`ai.wp_ai`).
	 *
	 * @return array{supported:bool,ready:bool,connectors:array<string,string>,connectors_url:string}
	 */
	public static function status(): array {
		if ( ! self::supported() ) {
			return array(
				'supported'      => false,
				'ready'          => false,
				'connectors'     => array(),
				'connectors_url' => '',
			);
		}
		$ready = self::ready();
		return array(
			'supported'      => true,
			'ready'          => $ready,
			'connectors'     => $ready ? self::connectors() : array(),
			'connectors_url' => self::connectorsUrl(),
		);
	}

	/** Human-readable error when `'wp'` is selected without WP 7.0+ or an active connector. */
	public static function missingMessage(): string {
		return self::supported()
			? __( 'No WordPress AI connector configured — set one up in Settings → Connectors.', 'zero-lingua' )
			: __( 'WordPress AI requires WordPress 7.0 or later.', 'zero-lingua' );
	}

	/**
	 * Attach `wp_ai` status and discovered `wp` models to a Settings snapshot's `ai` block.
	 *
	 * @param array<string,mixed> $snapshot
	 * @return array<string,mixed>
	 */
	public static function enrichSnapshot( array $snapshot ): array {
		if ( ! isset( $snapshot['ai'] ) || ! is_array( $snapshot['ai'] ) ) {
			return $snapshot;
		}
		$status                  = self::status();
		$snapshot['ai']['wp_ai'] = $status;
		if ( $status['ready'] && empty( $snapshot['ai']['choices']['wp'] ) ) {
			$snapshot['ai']['choices']['wp'] = self::models();
		}
		return $snapshot;
	}

	/**
	 * Send one text prompt through WordPress Core AI Client, metering real tokens and
	 * classifying stop reasons and WP_Error failures through AiExchange.
	 */
	public static function generate( string $system, string $user, string $model, bool $structured, AiExchange $exchange ): string|\WP_Error {
		if ( ! self::supported() ) {
			$msg = __( 'WordPress AI requires WordPress 7.0 or later.', 'zero-lingua' );
			$exchange->fail( $msg, 'no_key' );
			return new \WP_Error( 'no_key', $msg );
		}

		$prompt = wp_ai_client_prompt( $user )
			->using_system_instruction( $system )
			->using_temperature( 0.2 );

		if ( class_exists( RequestOptions::class ) ) {
			$prompt = $prompt->using_request_options(
				RequestOptions::fromArray(
					array(
						RequestOptions::KEY_TIMEOUT       => 60.0,
						RequestOptions::KEY_MAX_REDIRECTS => 0,
					)
				)
			);
		}

		$prompt = $structured
			? $prompt->as_json_response( self::TRANSLATION_SCHEMA )
			: $prompt->as_json_response();

		$model = trim( $model );
		if ( '' !== $model ) {
			if ( str_contains( $model, '/' ) ) {
				[ $provider_id, $model_id ] = explode( '/', $model, 2 );
				if ( 1 === preg_match( '/^[a-z0-9_-]+$/i', $provider_id ) && 1 === preg_match( '/^[^\s?#]+$/', $model_id ) && ! str_contains( $model_id, '..' ) ) {
					$prompt = $prompt->using_provider( $provider_id )->using_model_preference( $model_id );
				}
			} elseif ( 1 === preg_match( '/^[^\s?#]+$/', $model ) && ! str_contains( $model, '..' ) ) {
				$prompt = $prompt->using_model_preference( $model );
			}
		}

		try {
			$result = $prompt->generate_text_result();
		} catch ( \Throwable $e ) {
			$msg   = self::sanitizeError( $e->getMessage(), $exchange );
			$cause = $exchange->classify( $msg );
			if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
				error_log( '[ZeroLingua] WordPress AI error: ' . $msg );
				$msg = __( 'WordPress AI request failed.', 'zero-lingua' );
			}
			$exchange->fail( $msg, $cause );
			return new \WP_Error( 'prompt_builder_error', $msg );
		}

		if ( is_wp_error( $result ) ) {
			return self::failFromWpError( $result, $exchange );
		}

		$usage = $result->getTokenUsage();
		$exchange->noteUsage( $usage->getPromptTokens(), $usage->getCompletionTokens() );

		$candidates = $result->getCandidates();
		$reason     = isset( $candidates[0] ) ? $candidates[0]->getFinishReason() : null;
		$text       = self::extractText( $result );

		if ( null !== $reason ) {
			if ( $reason->isLength() ) {
				return new \WP_Error( 'truncated', 'WordPress AI finish_reason: length', array( 'text' => $text ) );
			}
			if ( $reason->isContentFilter() ) {
				$msg = 'WordPress AI finish_reason: content_filter';
				$exchange->fail( $msg, 'declined' );
				return new \WP_Error( 'declined', $msg );
			}
			if ( $reason->isError() ) {
				$msg = 'WordPress AI finish_reason: error';
				$exchange->fail( $msg, 'http' );
				return new \WP_Error( 'http', $msg );
			}
		}

		if ( null === $text ) {
			$msg = __( 'Unexpected WordPress AI response.', 'zero-lingua' );
			$exchange->fail( $msg, 'unreadable' );
			return new \WP_Error( 'unreadable', $msg );
		}

		return $text;
	}

	/** @return list<ProviderModelsMetadata> */
	private static function textProviders(): array {
		if ( ! self::supported() || ! class_exists( CoreAiClient::class ) || ! class_exists( ModelRequirements::class ) || ! class_exists( CapabilityEnum::class ) ) {
			return array();
		}
		try {
			$requirements = new ModelRequirements( array( CapabilityEnum::textGeneration() ), array() );
			return CoreAiClient::defaultRegistry()->findModelsMetadataForSupport( $requirements );
		} catch ( \Throwable ) {
			return array();
		}
	}

	/** Extract text from the first candidate without throwing when no content part exists. */
	private static function extractText( GenerativeAiResult $result ): ?string {
		try {
			return $result->toText();
		} catch ( \Throwable ) {
			return null;
		}
	}

	private static function failFromWpError( \WP_Error $error, AiExchange $exchange ): \WP_Error {
		$code   = (string) $error->get_error_code();
		$raw    = (string) $error->get_error_message();
		$data   = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
		$cause  = self::classifyError( $code, $raw, $status, $exchange );
		$safe   = self::sanitizeError( $raw, $exchange, $status );
		$exchange->fail( $safe, $cause );
		return new \WP_Error( '' !== $cause ? $cause : $code, $safe, array( 'cause' => $cause, 'code' => $code, 'status' => $status ) );
	}

	private static function classifyError( string $code, string $raw, int $status, AiExchange $exchange ): string {
		if ( 'prompt_network_error' === $code ) {
			return $exchange->classify( $raw, 0, true );
		}
		if ( 'prompt_client_error' === $code ) {
			$http = $status > 0 ? $status : 400;
			$kind = str_contains( strtolower( $raw ), 'insufficient_quota' ) ? array( 'insufficient_quota' ) : array();
			return $exchange->classify( $raw, $http, false, $kind );
		}
		if ( 'prompt_upstream_server_error' === $code ) {
			return $exchange->classify( $raw, $status > 0 ? $status : 500 );
		}
		if ( 'prompt_token_limit_reached' === $code ) {
			return 'truncated';
		}
		if ( 'prompt_prevented' === $code ) {
			return 'declined';
		}
		return $exchange->classify( $raw, $status );
	}

	/** Strip bearer/basic tokens, API keys and query credentials before storing/returning an error. */
	private static function sanitizeError( string $text, AiExchange $exchange, int $status = 0 ): string {
		$clean = (string) preg_replace(
			array(
				'/(Bearer\s+)\S+/i',
				'/(Basic\s+)\S+/i',
				'/((?:x-api-key|api-key|authorization)\s*[:=]\s*)\S+/i',
				'/\b(?:sk-[A-Za-z0-9_-]{8,}|AIza[A-Za-z0-9_-]{12,})\b/',
				'/([?&](?:key|api_key|token)=)[^&\s]+/i',
			),
			array( '$1[redacted]', '$1[redacted]', '$1[redacted]', '[redacted]', '$1[redacted]' ),
			$text
		);
		return $exchange->surface( $clean, $status );
	}
}
