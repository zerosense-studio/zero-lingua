<?php
/**
 * WHY THE ENGINE STOPPED, when it is a reason the answer cannot be used: each vendor's own word, read as
 * AiClient's cause (`truncated`, `declined`) or as the raw detail.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\AI;

final class EngineStop {

	/**
	 * Why Claude stopped, when the answer cannot be used: cut at `max_tokens` (thinking counts inside it) is
	 * `truncated`, a request a caller can cut in two; `refusal` is `declined`.
	 *
	 * @param array<string,mixed> $message a Messages response, or a batch result's `message`
	 * @return string 'truncated' | 'declined' | ''
	 */
	public static function claude( array $message ): string {
		return match ( $message['stop_reason'] ?? null ) {
			'max_tokens' => 'truncated',
			'refusal'    => 'declined',
			default      => '',
		};
	}

	/**
	 * Why OpenAI stopped, claude()'s twin: `length` (reasoning counts inside it, sometimes leaving no text) is
	 * `truncated`, so a person's batch is cut in two; `content_filter` is `declined`.
	 *
	 * @param array<string,mixed> $body a chat/completions response
	 * @return string 'truncated' | 'declined' | ''
	 */
	public static function openAi( array $body ): string {
		$choices = is_array( $body['choices'] ?? null ) ? $body['choices'] : array();
		$first   = is_array( $choices[0] ?? null ) ? $choices[0] : array();
		$reason  = is_string( $first['finish_reason'] ?? null ) ? $first['finish_reason'] : null;
		return match ( $reason ) {
			'length'         => 'truncated',
			'content_filter' => 'declined',
			default          => '',
		};
	}

	/**
	 * Gemini's safety filter, read: a blocked prompt has `promptFeedback.blockReason` and no
	 * candidate; a stopped answer a `finishReason` naming the filter (SAFETY, BLOCKLIST,
	 * PROHIBITED_CONTENT, SPII, RECITATION, IMAGE_*) and no text. Unread, the queue would resend
	 * the same batch on every resume (AiTranslator::unusable()), so the caller hears `declined`.
	 * MAX_TOKENS is AiClient::callGemini()'s; any other stop is '' and the answer is read.
	 *
	 * @param array<string,mixed> $body a generateContent response
	 * @return string the raw detail («promptFeedback.blockReason: SAFETY»), '' when not blocked
	 */
	public static function geminiBlock( array $body ): string {
		$feedback = is_array( $body['promptFeedback'] ?? null ) ? $body['promptFeedback'] : array();
		$prompt   = is_string( $feedback['blockReason'] ?? null ) ? $feedback['blockReason'] : '';
		if ( '' !== $prompt ) {
			return 'promptFeedback.blockReason: ' . $prompt;
		}
		$candidates = is_array( $body['candidates'] ?? null ) ? $body['candidates'] : array();
		$first      = is_array( $candidates[0] ?? null ) ? $candidates[0] : array();
		$finish     = is_string( $first['finishReason'] ?? null ) ? $first['finishReason'] : '';
		$blocks     = array( 'SAFETY', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'RECITATION', 'IMAGE_SAFETY', 'IMAGE_PROHIBITED_CONTENT', 'IMAGE_RECITATION', 'IMAGE_OTHER' );
		return in_array( $finish, $blocks, true ) ? 'finishReason: ' . $finish : '';
	}
}
