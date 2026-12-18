<?php
/**
 * What a chat model is sent and how its answer is read back: the masks, the glossary and the
 * system prompt, Claude's payload and headers, and the whole-answer check — shared by AiClient
 * and its Message Batches (AiClaudeBatch) since L26303.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\AI;

final class AiPrompt {

	/** Longest previous text sent as minimal-edit reference; longer entries are omitted to bound tokens. */
	private const PREV_MAX_CHARS = 2000;

	public function __construct( private readonly AiSettings $settings, private readonly AiExchange $exchange ) {}

	/**
	 * Mask a whole request's worth of skeletons in one go.
	 *
	 * @param  string[] $skeletons
	 * @param  string[] $protect
	 * @return array{0:array<int,string>,1:array<int,array<int,string>>,2:array<array-key,string>} [masked, maps, the terms used (mask())]
	 */
	public function maskAll( array $skeletons, array $protect ): array {
		$masked = array();
		$maps   = array();
		$used   = array();
		foreach ( array_values( $skeletons ) as $i => $skeleton ) {
			[ $masked[ $i ], $maps[ $i ], $hit ] = $this->mask( $skeleton, $protect );
			$used += $hit;
		}
		return array( $masked, $maps, $used );
	}

	/**
	 * A model's raw answer → translations by index.
	 *
	 * @param  array<int,array<int,string>> $maps index => the mask map for that item
	 * @return array<int,?string>|null      null = unparseable (lastError() says so)
	 */
	public function finish( string $raw, array $maps ): ?array {
		$parsed = $this->exchange->parse( $raw, count( $maps ) );
		if ( null === $parsed ) {
			return null;
		}
		foreach ( $parsed as $i => $text ) {
			if ( is_string( $text ) ) {
				$map          = $maps[ $i ] ?? array();
				$parsed[ $i ] = $this->masksSurvive( $text, $map ) ? $this->unmask( $text, $map ) : null;
			}
		}
		return $parsed;
	}

	/**
	 * Every protected-term mask must survive the round-trip.
	 *
	 * @param array<int,string> $map
	 */
	public function masksSurvive( string $text, array $map ): bool {
		foreach ( array_keys( $map ) as $index ) {
			if ( ! str_contains( $text, "\u{27E6}#" . $index . "\u{27E7}" ) ) {
				return false;
			}
		}
		// …AND NO TOKEN THE MAP CANNOT RESOLVE. unmask() replaces an unknown ⟦#n⟧
		// with NOTHING, so a model that invents an index deletes a word nobody can
		// see was deleted. A Message Batch is masked now and un-masked hours later,
		// so a glossary term removed in between would renumber the map and silently
		// swallow whatever the model put there.
		preg_match_all( '/\x{27E6}#(\d+)\x{27E7}/u', $text, $found );
		foreach ( $found[1] as $index ) {
			if ( ! isset( $map[ (int) $index ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Replace each protected term with a ⟦#n⟧ token the model is told to keep. Matching is case-insensitive but
	 * the original casing is restored verbatim.
	 *
	 * @param string[] $protect
	 * @return array{0:string,1:array<int,string>,2:array<array-key,string>} [masked text, index => original, the terms used]
	 */
	public function mask( string $text, array $protect ): array {
		$map  = array();
		$used = array();
		foreach ( $protect as $key => $term ) {
			if ( '' === $term ) {
				continue;
			}
			$pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $term, '/' ) . '(?![\p{L}\p{N}])/iu';
			$next    = preg_replace_callback(
				$pattern,
				static function ( array $m ) use ( &$map ): string {
					$index         = count( $map );
					$map[ $index ] = $m[0];
					return "\u{27E6}#" . $index . "\u{27E7}";
				},
				$text,
				-1,
				$count
			);
			if ( $count > 0 || null === $next ) {
				$used[ $key ] = $term; // null (text that is not UTF-8) empties it: a step that did something
			}
			$text = (string) $next;
		}
		return array( $text, $map, $used );
	}

	/**
	 * @param array<int,string> $map
	 */
	public function unmask( string $text, array $map ): string {
		if ( empty( $map ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/\x{27E6}#(\d+)\x{27E7}/u',
			static fn( array $m ): string => $map[ (int) $m[1] ] ?? '',
			$text
		);
	}

	/**
	 * Build the preferred-translations rule, scoped to terms present in this batch.
	 *
	 * @param array<string,string[]> $preferred source term => acceptable target forms
	 * @param string[]               $skeletons
	 */
	public function glossaryFragment( array $preferred, array $skeletons ): string {
		if ( empty( $preferred ) ) {
			return '';
		}
		$blob  = implode( "\n", $skeletons );
		$pairs = array();
		foreach ( $preferred as $source => $forms ) {
			// A term that spells an integer (`911 => es: …`) is an INT key by the time it
			// gets here — PHP's rule for array keys — and mb_stripos() under strict types
			// throws on it, taking the whole batch down with it.
			$source = (string) $source;
			if ( '' === $source || false === mb_stripos( $blob, $source ) ) {
				continue;
			}
			$forms = array_filter( (array) $forms, static fn( $f ): bool => '' !== $f );
			if ( empty( $forms ) ) {
				continue;
			}
			$target  = implode( ' or ', array_map( static fn( $f ): string => '"' . $f . '"', $forms ) );
			$pairs[] = '"' . $source . '" → ' . $target;
		}
		if ( empty( $pairs ) ) {
			return '';
		}
		// Ask for the preferred TARGET wording but let the model inflect it to the
		// grammar the sentence needs (number/gender/case) — forcing one fixed form is
		// what yields "paver" where "pavers" is required. When several forms are
		// listed, the model picks the one the grammar requires.
		$lead = 'For the listed terms, use the given translation in the grammatically correct form (number, gender, case) the sentence requires — pick the right listed form / inflect as needed, never an unrelated word: ';
		return $lead . implode( '; ', $pairs ) . '.';
	}

	/**
	 * User JSON message: `{"t":[...]}` alone when no usable `$previous` applies, else with `"prev"` by index.
	 *
	 * @param string[]                                                   $masked
	 * @param array<int,array<int,string>>                               $maps
	 * @param array<int,array{prev_source?:string,prev_translation:string}> $previous
	 * @return array{0:string,1:bool}
	 */
	public function userPayload( array $masked, array $maps = array(), array $previous = array() ): array {
		$masked = array_values( $masked );
		$prev   = array();
		foreach ( $previous as $i => $entry ) {
			if ( ! is_int( $i ) || ! isset( $masked[ $i ] ) || ! is_array( $entry ) ) {
				continue;
			}
			$tr = trim( (string) ( $entry['prev_translation'] ?? '' ) );
			if ( '' === $tr || mb_strlen( $tr, 'UTF-8' ) > self::PREV_MAX_CHARS ) {
				continue;
			}
			$map   = $maps[ $i ] ?? array();
			$align = static function ( string $text ) use ( $map ): string {
				foreach ( $map as $index => $term ) {
					$text = '' === $term ? $text : (string) ( preg_replace( '/(?<![\p{L}\p{N}])' . preg_quote( $term, '/' ) . '(?![\p{L}\p{N}])/iu', "\u{27E6}#" . $index . "\u{27E7}", $text, 1 ) ?? $text );
				}
				return $text;
			};
			$src        = trim( (string) ( $entry['prev_source'] ?? '' ) );
			$src        = '' !== $src && mb_strlen( $src, 'UTF-8' ) <= self::PREV_MAX_CHARS ? $align( $src ) : '';
			$prev[ $i ] = ( '' !== $src && $src !== trim( $masked[ $i ] ) ? array( 'prev_source' => $src ) : array() ) + array( 'prev_translation' => $align( $tr ) );
		}
		return array( (string) wp_json_encode( array( 't' => $masked ) + ( array() !== $prev ? array( 'prev' => (object) $prev ) : array() ) ), array() !== $prev );
	}

	/**
	 * Format up to 8 approved human source → translation pairs for few-shot style matching.
	 *
	 * @param array<int,array{source:string,translation:string}> $examples
	 */
	public function examplesFragment( array $examples ): string {
		$lines = array();
		foreach ( $examples as $ex ) {
			$src = trim( (string) preg_replace( '/\s+/', ' ', (string) ( $ex['source'] ?? '' ) ) );
			$tr  = trim( (string) preg_replace( '/\s+/', ' ', (string) ( $ex['translation'] ?? '' ) ) );
			if ( '' === $src || '' === $tr ) {
				continue;
			}
			$lines[] = '- "' . mb_substr( $src, 0, 180, 'UTF-8' ) . '" → "' . mb_substr( $tr, 0, 220, 'UTF-8' ) . '"';
			if ( count( $lines ) >= 8 ) {
				break;
			}
		}
		return implode( "\n", $lines );
	}

	public function systemPrompt( string $language_name, string $glossary, string $context = '', string $formality = '', string $tone = '', string $from_name = '', bool $has_previous = false, string $examples = '', string $refine = '' ): string {
		$prev_rule = '';
		if ( 'shorten' === $refine ) {
			$prev_rule = "- SHORTEN mode: rewrite `prev_translation` to be noticeably shorter and tighter (for buttons, menus or headlines) while preserving the exact meaning, brand tone, placeholders and tags.\n";
		} elseif ( 'rephrase' === $refine ) {
			$prev_rule = "- REPHRASE mode: rewrite `prev_translation` with fresh, natural phrasing in {$language_name} that differs from `prev_translation` while preserving the exact meaning, brand tone, placeholders and tags.\n";
		} elseif ( $has_previous ) {
			$prev_rule = "- When `prev` has an entry for an index in `t` (`prev_translation`, and optionally `prev_source`), it is an update to an already-translated text: keep `prev_translation` as the base (preserving its wording, tone and human edits) and change only what differs between `prev_source` (when given) and the new text in `t`.\n";
		}
		return "You are a professional website translator. Translate each string in the input "
			. "JSON array `t` into {$language_name}.\n"
			// The language the strings are written in, said only when it is not the site's (L27077).
			. ( '' !== $from_name ? "The strings are written in {$from_name}.\n" : '' )
			. ( '' !== trim( $context ) ? "Site context (use it for terminology, tone and register): {$context}\n" : '' )
			// The language's own line comes AFTER the site brief so it reads as the
			// refinement it is: the brief describes the site, this line describes how
			// THIS language should sound, and where they disagree the nearer one wins.
			. ( '' !== trim( $tone ) ? "Tone for {$language_name}: {$tone}\n" : '' )
			. $this->registerLine( $formality )
			. "Rules:\n"
			. "- Return ONLY a JSON object: {\"t\": [ ...translations in the same order and length... ]}.\n"
			. "- Preserve every token wrapped in ⟦ ⟧ (e.g. ⟦0⟧, ⟦#1⟧) EXACTLY; never translate, alter or drop them (they may be reordered to fit grammar).\n"
			. "- Preserve any HTML tags and entities.\n"
			// Paired marks (Translate\Marks): a paragraph broken by a link is several rows and one
			// sentence, so the marks are the rows' boundaries. They may move (Marks::marksOf() compares a
			// sorted multiset); the prose runs between them may not. This line informs and Marks::split()
			// decides, on every answer: never soften it into an instruction the code relies on.
			. "- Text may contain paired marks like {1}…{/1}: keep every one of them exactly, never invent or drop one; you may move them if the grammar of the target language requires it.\n"
			. "- Translate natural language only; do not add or remove content, do not add quotes.\n"
			. $prev_rule
			. ( '' !== $glossary ? "- Glossary: {$glossary}\n" : '' )
			. ( '' !== $examples ? "Approved human translations from this site (match their tone, vocabulary and phrasing):\n{$examples}\n" : '' );
	}

	/**
	 * One line steering the register/formality. '' (auto) adds nothing — the model
	 * picks per language. Each named register is rendered in the target language's
	 * own forms (the examples just anchor the intent).
	 */
	private function registerLine( string $formality ): string {
		switch ( $formality ) {
			case 'formal':
				return "Address the reader in the FORMAL register, consistently (e.g. usted in Spanish, Sie in German, vous in French).\n";
			case 'informal':
				return "Address the reader in the INFORMAL register, consistently (e.g. tú in Spanish, du in German, tu in French).\n";
			default:
				return '';
		}
	}

	/**
	 * Which Claude models still take a sampling `temperature`. From 4.7 on (Opus 4.7/4.8, Opus 5,
	 * Sonnet 5, Fable 5, the default model among them) it answers 400. An allow-list on purpose: an
	 * unknown id goes out without the parameter, which never errors. Pinned in AiProviderRequestTest.
	 */
	private static function claudeTakesTemperature( string $model ): bool {
		return 1 === preg_match( '/^claude-(?:3-|haiku-4-5|(?:opus|sonnet)-4-(?:[0-6](?![0-9])|20))/', $model );
	}

	/**
	 * Which Claude models take a reasoning effort (`output_config.effort`): Opus 4.5, Opus and
	 * Sonnet 4.6 on, and every Opus, Sonnet and Fable from 5; older ones answer 400. An allow-list,
	 * as claudeTakesTemperature(). Pinned in AiProviderRequestTest.
	 */
	public static function claudeTakesEffort( string $model ): bool {
		return 1 === preg_match( '/^claude-(?:opus-4-5|(?:opus|sonnet)-4-[6-9]|(?:opus|sonnet|fable)-(?:[5-9]|[1-9][0-9]))(?![0-9])/', $model );
	}

	/**
	 * One Messages request as Anthropic takes it. Its own method because the Message Batches API
	 * takes this exact object as each entry's `params`, so a batched request is the live one.
	 *
	 * @param string $effort low|medium|high (AiSettings::effortFor); sent only to a model that takes it
	 * @return array<string,mixed>
	 */
	public function claudePayload( string $system, string $user, string $model, string $effort ): array {
		$payload = array(
			'model'      => $model,
			// ≥ 1 in a batch, too: `max_tokens: 0` (cache pre-warming) is the one
			// Messages parameter a batch rejects, alongside `stream` and `speed`.
			'max_tokens' => 8192,
			'system'     => $system,
			'messages'   => array( array( 'role' => 'user', 'content' => $user ) ),
		);
		if ( self::claudeTakesTemperature( $model ) ) {
			// Deterministic output on the families that still sample; the newer
			// ones refuse the parameter outright — see claudeTakesTemperature().
			$payload['temperature'] = 0;
		}
		if ( self::claudeTakesEffort( $model ) ) {
			// THE REASONING EFFORT. Without it Opus 5 and Sonnet 5
			// think at their default, high — the slowest and dearest level, spent out of
			// the same max_tokens as the answer. Inside output_config, not top-level.
			// No `thinking` parameter, ever: Opus 5.5 and Sonnet 5.5 answer 400 to
			// switching it off, and the effort is what steers it.
			$payload['output_config'] = array( 'effort' => $effort );
		}
		return $payload;
	}

	/**
	 * The headers every Anthropic call carries.
	 *
	 * @return array<string,string>
	 */
	public function claudeHeaders(): array {
		return array(
			'x-api-key'         => $this->settings->apiKey(),
			'anthropic-version' => '2023-06-01',
			'content-type'      => 'application/json',
		);
	}

	/**
	 * The answer is the first `text` block (a block with no type counts), not the first block: a
	 * thinking model (Opus 5, Sonnet 5 by default) puts a `thinking` block first, and thinking
	 * cannot be switched off (5.5 answers 400 to `thinking: disabled`).
	 *
	 * @param array<string,mixed> $message a Messages response, or a batch result's `message`
	 */
	public static function claudeText( array $message ): ?string {
		foreach ( (array) ( $message['content'] ?? array() ) as $block ) {
			if ( is_array( $block ) && isset( $block['text'] ) && 'text' === ( $block['type'] ?? 'text' ) ) {
				return (string) $block['text'];
			}
		}
		return null;
	}

	/**
	 * A cut answer (`length` / `max_tokens`) that is whole all the same: it counts only when, after
	 * whitespace and a fence, it OPENS with an object (read to its own closing brace) holding a "t"
	 * list keyed 0, 1, … with a string for every one asked, and that list is not the request echoed
	 * ($sent, or a landed batch's `$digest`). Anything else stays `truncated` and is asked again; a
	 * question's ($asked 0) never counts. An answer that was not cut is parsed as ever.
	 *
	 * @param int       $asked  the translations a whole answer carries
	 * @param mixed[][] $sent   the "t" lists the request may have sent (masked; a landed batch's unmasked too)
	 * @param string    $digest a landed batch's digest of the "t" list sent (echoDigest()); '' = none
	 * @return string|null the answer object, or null: `truncated` stands
	 */
	public function wholeAnswer( ?string $text, int $asked, array $sent, string $digest = '' ): ?string {
		// A fence, then one balanced object: a string (its escapes too) or anything but a brace
		// or a quote, or an object inside it. Possessive, so a cut one fails at once.
		if ( $asked < 1 || null === $text || 1 !== preg_match( '/^\s*(?:```[\w-]*\s*)?(\{(?:[^{}"]++|"(?:[^"\\\\]++|\\\\.)*+"|(?1))*+\})/s', $text, $m ) ) {
			return null;
		}
		$object = json_decode( $m[1], true );
		if ( ! is_array( $object ) || ! is_array( $object['t'] ?? null ) || ! array_is_list( $object['t'] ) ) {
			return null;
		}
		$parsed = $this->exchange->parse( $m[1], $asked ); // the object alone, its "t" list: nothing is salvaged from prose, and nothing fails
		if ( null === $parsed || in_array( null, $parsed, true ) || in_array( $parsed, array_map( 'array_values', $sent ), true ) ) {
			return null;
		}
		return '' === $digest || self::echoDigest( $parsed ) !== $digest ? $m[1] : null;
	}

	/**
	 * A "t" list, digested: what a Message Batch keeps of each request
	 * it sent (submitBatch()), so its landing knows a cut echo of that list (wholeAnswer()) without
	 * keeping the texts. 16 hex characters of a SHA-256 over the list's serialised strings: the
	 * same list gives the same digest, and the record grows by one per request.
	 *
	 * @param array<int,?string> $list
	 */
	public static function echoDigest( array $list ): string {
		return substr( hash( 'sha256', serialize( array_values( $list ) ) ), 0, 16 );
	}
}
