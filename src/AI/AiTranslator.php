<?php
/**
 * Orchestrates AI translation: gather untranslated strings (site-wide or for a
 * single post), batch them through the AI client, validate placeholders, write
 * to the TM (origin=ai, review per auto-approve), then refresh routes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\AI;

use ZeroLingua\Lang\Registry;
use ZeroLingua\License\License;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\IdentityRekey;
use ZeroLingua\Translate\InlineHtml;
use ZeroLingua\Translate\Marks;
use ZeroLingua\Translate\TranslationWrite;

final class AiTranslator {

	private const BATCH       = 40;
	private const BATCH_LOCAL = 8; // local models have small context windows — keep batches short.

	private ?AiRules $rules = null;
	private ?AiParagraph $paragraph = null;

	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly AiClient $client,
		private readonly AiSettings $settings,
		private readonly Glossary $glossary,
		private readonly Registry $registry,
		private readonly Extractor $extractor,
		private readonly License $license
	) {}

	// The pieces over the collaborators (L26303), built on first use: the rules a run obeys, and the paragraph path.
	private function rules(): AiRules { return $this->rules ??= new AiRules( $this->settings, $this->license, $this->registry, $this->glossary ); }
	public function paragraph(): AiParagraph { return $this->paragraph ??= new AiParagraph( $this->tm, $this->client, $this->settings, $this->glossary, $this->registry, $this->rules() ); }

	/**
	 * Translate the untranslated members of a hash set (page + components + loops, for the panel's
	 * "translate context"/"batch" actions). Callers own any route rebuild.
	 *
	 * @param string[]    $hashes
	 * @param string      $max_review ceiling on the written review state; 'draft' when the caller cannot publish
	 * @param string|null $post_type  the type the run is scoped to, for the per-type auto-approve; null = global only
	 * @param bool        $bulk       the queue's flag (Core\AiQueue): AiSettings::bulkModel() instead of model()
	 * @return array{translated:int,skipped:int,refused:int,locked:int,frozen:int,error:string,error_detail:string,cause:string,glossary_review:int,refused_hashes?:string[],moved_hashes?:string[],cut?:int,set_aside?:array<string,array{text:string,why:string,cause:string,detail:string}>}
	 */
	public function translateHashes( array $hashes, string $lang, string $max_review = 'approved', ?string $post_type = null, bool $bulk = false ): array {
		// Behind the same run it runs once that one is done: what it wrote is no longer owed.
		$run = fn(): array => $this->translateOwed( $hashes, $lang, $max_review, $post_type, $bulk );
		return OneRun::once( $hashes, $lang, $run, $run );
	}

	/**
	 * translateHashes(), alone (OneRun).
	 *
	 * @param string[] $hashes
	 * @return array{translated:int,skipped:int,refused:int,locked:int,frozen:int,error:string,error_detail:string,cause:string,glossary_review:int,refused_hashes?:string[],moved_hashes?:string[],cut?:int,set_aside?:array<string,array{text:string,why:string,cause:string,detail:string}>}
	 */
	private function translateOwed( array $hashes, string $lang, string $max_review, ?string $post_type, bool $bulk ): array {
		$check = $this->rules()->precheck( $lang );
		if ( '' !== $check ) {
			return array( 'translated' => 0, 'skipped' => 0, 'refused' => 0, 'locked' => 0, 'frozen' => 0, 'error' => $check, 'error_detail' => '', 'cause' => $this->rules()->cause(), 'glossary_review' => 0 );
		}

		$todo = array();
		// One read for the set, not an uncached SELECT per hash (rowTexts(): the same row
		// translate( $hash, $lang, false ) reads).
		$have = $this->tm->rows()->rowTexts( array_filter( $hashes ), $lang );
		foreach ( array_unique( array_filter( $hashes ) ) as $hash ) {
			// Any existing translation (incl. an unapproved draft) counts as done —
			// don't re-translate over a draft awaiting review. An EMPTY row is not a
			// translation, so it is still owed (TranslationMemory::isTranslatedText, PLAN-DEUDA D67).
			if ( ! TranslationMemory::isTranslatedText( $have[ $hash ] ?? null ) ) {
				$todo[] = $hash;
			}
		}
		// «No AI» on a text with no translation yet (Marco 28-11): an empty row marked locked is owed to a
		// person, not to this verb. Left out and counted as `frozen`, as the force verb counts its refusals.
		$frozen  = $this->tm->rows()->lockedTranslationHashes( $todo, $lang );
		$sources = $this->tm->rows()->sourcesForHashes( array_values( array_diff( $todo, $frozen ) ) );
		// …and under the key the row may still have (IdentityRekey::oldTexts()): the same rule.
		foreach ( IdentityRekey::oldTexts( $this->tm, $sources, $lang ) as $hash => $text ) {
			if ( TranslationMemory::isTranslatedText( $text ) ) {
				unset( $sources[ $hash ] );
			}
		}
		$result           = $this->translateMap( $sources, $lang, $max_review, $post_type, $bulk );
		$result['frozen'] = (int) ( $result['frozen'] ?? 0 ) + count( $frozen );
		return $result;
	}

	/**
	 * Force re-translation of all hashes for an item (the panel's "re-translate with AI"), overwriting existing
	 * translations.
	 *
	 * @param string[] $hashes
	 * @return array{translated:int,skipped:int,refused:int,locked:int,frozen:int,error:string,error_detail:string,cause:string,glossary_review:int,refused_hashes?:string[],moved_hashes?:string[],cut?:int,set_aside?:array<string,array{text:string,why:string,cause:string,detail:string}>}
	 */
	public function retranslateHashes( array $hashes, string $lang, string $max_review = 'approved', ?string $post_type = null, bool $bulk = false, bool $spare = false ): array {
		return OneRun::once( $hashes, $lang, fn(): array => $this->retranslateNow( $hashes, $lang, $max_review, $post_type, $bulk, $spare ), fn(): array => OneRun::nothing( $hashes ) );
	}

	/**
	 * retranslateHashes(), alone (OneRun).
	 *
	 * @param string[] $hashes
	 * @return array{translated:int,skipped:int,refused:int,locked:int,frozen:int,error:string,error_detail:string,cause:string,glossary_review:int,refused_hashes?:string[],moved_hashes?:string[],cut?:int,set_aside?:array<string,array{text:string,why:string,cause:string,detail:string}>}
	 */
	private function retranslateNow( array $hashes, string $lang, string $max_review, ?string $post_type, bool $bulk, bool $spare ): array {
		$check = $this->rules()->precheck( $lang );
		if ( '' !== $check ) {
			return array( 'translated' => 0, 'skipped' => 0, 'refused' => 0, 'locked' => 0, 'frozen' => 0, 'error' => $check, 'error_detail' => '', 'cause' => $this->rules()->cause(), 'glossary_review' => 0 );
		}
		$todo   = array_values( array_unique( array_filter( $hashes ) ) );
		$frozen = $this->tm->rows()->lockedTranslationHashes( $todo, $lang );
		// A locked translation refuses the force verb, counted and reported, never a silent skip: this
		// is the only path that could overwrite a person's words. A set re-translated (`$spare`) also
		// leaves what a person stands behind (TranslatePlan::byPerson()), asked again at the step.
		$human  = $spare ? array_keys( array_filter( $this->tm->rows()->translationMetaForHashes( $todo ), static fn( array $m ): bool => \ZeroLingua\Selector\TranslatePlan::byPerson( (array) ( $m[ $lang ] ?? array() ) ) ) ) : array();
		$todo   = array_values( array_diff( $todo, $frozen, $human ) );
		$result = $this->translateMap( $this->tm->rows()->sourcesForHashes( $todo ), $lang, $max_review, $post_type, $bulk );
		$result['frozen'] = count( $frozen );
		return $result;
	}

	/**
	 * Force a re-translation of a single hash, overwriting any existing draft / approved translation (the
	 * Translation Manager's per-segment "re-translate").
	 *
	 * @return array{translated:int,skipped:int,refused:int,locked:int,frozen:int,error:string,error_detail:string,cause:string,glossary_review:int,refused_hashes?:string[],moved_hashes?:string[]}
	 */
	public function retranslate( string $hash, string $lang, string $max_review = 'approved', string $mode = '' ): array {
		$mode  = in_array( $mode, array( 'shorten', 'rephrase' ), true ) ? $mode : '';
		$check = $this->rules()->precheck( $lang );
		if ( '' !== $check ) {
			return array( 'translated' => 0, 'skipped' => 0, 'refused' => 0, 'locked' => 0, 'frozen' => 0, 'error' => $check, 'error_detail' => '', 'cause' => $this->rules()->cause(), 'glossary_review' => 0 );
		}
		if ( '' !== $mode && ! $this->client->canAsk() ) {
			return array( 'translated' => 0, 'skipped' => 0, 'refused' => 0, 'locked' => 0, 'frozen' => 0, 'error' => AiClient::saidFor( 'no_chat' ), 'error_detail' => '', 'cause' => 'no_chat', 'glossary_review' => 0 );
		}
		if ( $this->tm->rows()->isTranslationLocked( $hash, $lang ) ) {
			// Named in `error` as well as counted: a single-row verb has one subject,
			// and «nothing happened» with a number beside it is not an answer.
			return array(
				'translated' => 0,
				'skipped'    => 0,
				'refused'    => 0,
				'locked'     => 0,
				'frozen'     => 1,
				'error'      => __( 'Locked translation — unlock it to re-translate.', 'zero-lingua' ),
				// No detail ON PURPOSE: this refusal does not come from the engine, it
				// comes from a decision somebody made in this house. There is nothing
				// raw to unfold, and an empty key says that better than an absent one.
				'error_detail' => '',
				'cause'        => 'frozen',
				'glossary_review' => 0,
			);
		}
		return OneRun::once( array( $hash ), $lang, fn(): array => array( 'frozen' => 0 ) + $this->translateMap( $this->tm->rows()->sourcesForHashes( array( $hash ) ), $lang, $max_review, null, false, $mode ), fn(): array => OneRun::nothing( array( $hash ) ) );
	}

	/**
	 * Why a paid call would be refused now — no licence, no key — in a sentence, or '' when it
	 * would go out. For a caller deciding whether to queue work at all (Seam\VisitorContent).
	 */
	public function refusal(): string {
		return $this->rules()->paidGate();
	}

	/** Single license owner (License::unlocked()), exposed for callers that already hold the translator. */
	public function licenseUnlocked(): bool {
		return $this->license->unlocked();
	}

	/**
	 * Strings per AI request — smaller for a local endpoint (limited context).
	 *
	 * @return positive-int
	 */
	public function batchSize(): int {
		// base_url only affects the openai call path — a leftover local URL must
		// not shrink cloud batches (5× the requests/cost) on another provider.
		return 'openai' === $this->settings->provider() && '' !== $this->settings->baseUrl()
			? self::BATCH_LOCAL
			: self::BATCH;
	}

	/* ------------------------------------------ §10 · the Message Batches path -- */

	/**
	 * Submit this hash set as one Anthropic Message Batch (half the price, results in hours). Only the queue calls
	 * it, so nobody waiting is handed tomorrow's answer; always the bulk model.
	 *
	 * @param  string[] $hashes
	 * @param  int|null $allowance units the month still allows (Usage::headroom); null = no cap
	 * @return array{id:string,chunks:array<string,string[]>,protect:string[],digests:array<string,string>,model:string,error:string,cause:string,held:int}
	 */
	public function submitBatch( array $hashes, string $lang, string $max_review = 'approved', ?int $allowance = null ): array {
		$out   = array( 'id' => '', 'chunks' => array(), 'protect' => array(), 'digests' => array(), 'model' => '', 'error' => '', 'cause' => '', 'held' => 0 );
		$check = $this->rules()->precheck( $lang );
		if ( '' !== $check ) {
			return array_merge( $out, array( 'error' => $check, 'cause' => $this->rules()->cause() ) );
		}
		$todo = array();
		$have = $this->tm->rows()->rowTexts( array_filter( $hashes ), $lang );
		foreach ( array_unique( array_filter( $hashes ) ) as $hash ) {
			if ( null === ( $have[ $hash ] ?? null ) ) {
				$todo[] = $hash;
			}
		}
		$sources = $this->tm->rows()->sourcesForHashes( $todo );
		// …and under the key the row may still have, while the re-key is owed (IdentityRekey::oldTexts()):
		// this path's rule, any row there is there.
		foreach ( IdentityRekey::oldTexts( $this->tm, $sources, $lang ) as $hash => $text ) {
			if ( null !== $text ) {
				unset( $sources[ $hash ] );
			}
		}
		$ignored = array( 'translated' => 0, 'skipped' => 0, 'refused' => 0, 'locked' => 0, 'frozen' => 0, 'error' => '', 'error_detail' => '', 'cause' => '', 'glossary_review' => 0 );
		$from    = array();
		$rows    = $this->payable( $sources, $lang, $max_review, $ignored, $from );
		if ( empty( $rows ) ) {
			return $out; // nothing to pay for is not a failure
		}

		$entry  = (array) $this->registry->get( $lang );
		$name   = $this->nameOf( $lang );
		$model  = $this->settings->bulkModel();
		[ $context, $formality, $tone ] = $this->rules()->briefFor( $entry );

		// ONE REQUEST PER CHUNK, exactly as the live path would have made them: the
		// same batchSize(), so the two paths ask the model the same question and a
		// chunk that fails over here can be retried over there without re-cutting.
		$chunks   = array();
		$skel     = array();
		$names    = array();
		$prev_map = array();
		$previous = $this->previousFor( $rows, $lang );
		$i        = 0;
		foreach ( $this->chunked( $rows, $from ) as $chunk ) {
			// `custom_id` is Anthropic's ^[a-zA-Z0-9_-]{1,64}$ and the ONLY way a
			// result finds its request back (results come in any order).
			$custom_id              = 'zl-' . $i++;
			$chunks[ $custom_id ]   = array_map( 'strval', array_keys( $chunk ) );
			// As marks where there are tags, exactly as the live path sends them; the
			// landing rebuilds from the sources' own tags (landBatch).
			$skel[ $custom_id ]     = self::sendable( array_values( $chunk ), $this->marksFor( array_values( $chunk ) ) );
			$names[ $custom_id ]    = $this->nameOf( $from[ (string) array_key_first( $chunk ) ] ?? '' );
			$prev_map[ $custom_id ] = self::chunkPrevious( $chunks[ $custom_id ], $previous );
		}
		$examples = $this->humanExamplesFor( $lang, array_map( 'strval', array_keys( $rows ) ) );
		$id = $this->client->submitBatch( $skel, $name, $this->glossary->doNotTranslate(), $this->glossary->preferred( $lang ), $context, $formality, $tone, $model, $allowance, $names, $prev_map, $examples );
		if ( '' === $id ) {
			// No id and no error: nothing fitted the allowance. Not a failure — the
			// caller translates the job the normal way, one guarded call at a time.
			if ( '' === $this->client->lastError() ) {
				return array_merge( $out, array( 'held' => count( $chunks ) ) );
			}
			return array_merge(
				$out,
				array(
					'error' => AiClient::saidFor( $this->client->lastCause() ),
					'cause' => $this->client->lastCause(),
				)
			);
		}
		$sent = array_intersect_key( $chunks, array_flip( $this->client->lastBatchSent() ) );
		return array( 'id' => $id, 'chunks' => $sent, 'protect' => $this->client->lastBatchProtect(), 'digests' => $this->client->lastBatchDigests(), 'model' => $model, 'error' => '', 'cause' => '', 'held' => count( $chunks ) - count( $sent ) );
	}

	/**
	 * Land a submitted batch: poll it and, once ended, push every succeeded result through write(), the same gate
	 * as a live answer.
	 *
	 * @param  array<string,string[]> $chunks  custom_id => hashes, as submitBatch returned them
	 * @param  string                 $model   the model the batch was SUBMITTED with (the row records what wrote it)
	 * @param  bool                   $meter   false: this file was metered by an earlier landing
	 * @param  (\Closure():void)|null $metered runs once the file has ended and been metered, before the writes
	 * @param  string[]|null          $protect the terms that masked the batch; null = not kept
	 * @param  array<string,string>|null $digests custom_id => digest of the "t" list sent; null = not kept
	 * @return array{status:string,resolved:string[],translated:int,skipped:int,refused:int,locked:int,failed:int,glossary_review:int,error:string,cause:string}
	 */
	public function landBatch( string $batch_id, array $chunks, string $lang, string $max_review, ?string $post_type, string $model, bool $meter = true, ?\Closure $metered = null, ?array $protect = null, ?array $digests = null ): array {
		$out = array( 'status' => 'error', 'resolved' => array(), 'translated' => 0, 'skipped' => 0, 'refused' => 0, 'locked' => 0, 'failed' => 0, 'glossary_review' => 0, 'error' => '', 'cause' => '' );

		// The sources, read back by hash — a hash IS its text, so what comes back is
		// what was masked and sent, whatever has happened to the site in between.
		$all  = array();
		foreach ( $chunks as $hashes ) {
			$all = array_merge( $all, array_map( 'strval', (array) $hashes ) );
		}
		$rows = $this->tm->rows()->sourcesForHashes( array_values( array_unique( $all ) ) );
		$skel = array();
		foreach ( $chunks as $custom_id => $hashes ) {
			$sources_of                  = array_values( array_map( static fn( string $h ): string => (string) ( $rows[ $h ] ?? '' ), array_map( 'strval', (array) $hashes ) ) );
			$skel[ (string) $custom_id ] = self::sendable( $sources_of, $this->marksFor( $sources_of ) ); // what was sent: the masks are re-derived from it
		}

		$fetched = $this->client->fetchBatch( $batch_id, $skel, $protect ?? $this->glossary->doNotTranslate(), $meter, $digests ?? array() );
		$out['status'] = $fetched['status'];
		if ( 'ended' !== $fetched['status'] ) {
			$out['error'] = $this->client->lastError();
			$out['cause'] = $this->client->lastCause();
			return $out;
		}
		if ( $meter && null !== $metered ) {
			$metered();
		}

		$preferred = $this->glossary->preferred( $lang );
		$review    = $this->rules()->reviewFor( $max_review, $post_type );
		// A person may have translated one of these by hand while the batch was out
		// for hours. The live path can filter that before it sends; here the money is
		// already spent, so the guard moves to the write: their words win.
		$have      = $this->tm->rows()->translationsForHashes( array_values( array_unique( $all ) ) );
		// …and a string locked while it was out is not translated either: the lock is the
		// owner's «never translate this», and it outranks money already spent.
		$locked    = array_flip( $this->tm->sources()->lockedAmong( array_values( array_unique( $all ) ), $lang ) );
		$from      = $this->writtenOf( $all );

		foreach ( $fetched['results'] as $custom_id => $translations ) {
			$hashes  = array_values( array_map( 'strval', (array) ( $chunks[ $custom_id ] ?? array() ) ) );
			$sources = array_values( array_map( static fn( string $h ): string => (string) ( $rows[ $h ] ?? '' ), $hashes ) );
			foreach ( $hashes as $i => $hash ) {
				if ( isset( $locked[ $hash ] ) ) {
					$translations[ $i ] = null;
					++$out['locked'];
					continue;
				}
				if ( TranslationMemory::isTranslatedText( $have[ $hash ][ $lang ] ?? null ) || '' === $sources[ $i ] ) {
					$translations[ $i ] = null;
				}
			}
			$counters = array( 'translated' => 0, 'skipped' => 0, 'refused' => 0, 'locked' => 0, 'frozen' => 0, 'error' => '', 'error_detail' => '', 'cause' => '', 'glossary_review' => 0 );
			$this->write( $hashes, $sources, $this->rebuilt( (array) $translations, $this->marksFor( $sources ), $counters ), $lang, $review, $model, $preferred, $counters, TranslationMemory::WRITE_IF_ABSENT, array(), $from[ $hashes[0] ?? '' ] ?? '' );
			$out['translated']      += $counters['translated'];
			$out['skipped']         += $counters['skipped'];
			$out['refused']         += $counters['refused'];
			$out['glossary_review'] += $counters['glossary_review'];
			if ( '' !== $counters['error'] && '' === $out['error'] ) {
				$out['error'] = $counters['error'];
			}
			if ( '' !== $counters['cause'] && '' === $out['cause'] ) {
				$out['cause'] = $counters['cause']; // write()'s own word: 'untranslated'
			}
			$out['resolved'] = array_merge( $out['resolved'], $hashes );
		}
		$out['failed'] = count( $fetched['failed'] );
		return $out;
	}

	/**
	 * The rows a run may actually spend money on, and the counters that say what it withheld.
	 *
	 * @param  array<string,string> $rows   hash => source
	 * @param  array<string,mixed>  $result counters, by reference
	 * @param  array<string,string> $from   hash => source language code, by reference
	 * @return array<string,string>
	 */
	private function payable( array $rows, string $lang, string $max_review, array &$result, array &$from = array() ): array {
		// External link URLs are overridable strings but have no AI translation —
		// leave them for manual per-language override (sending a URL to the model
		// just burns tokens and risks mangling it).
		$rows = array_filter( $rows, fn( string $source ): bool => ! $this->extractor->isMachineValue( $source ) );
		// $from: the language each row is written in (writtenOf()); one already written in $lang owes nothing there.
		$from = $this->writtenOf( array_keys( $rows ) );
		$rows = array_diff_key( $rows, array_flip( array_keys( $from, $lang, true ) ) );

		// A LOCKED source is counted and handed back, unlike the machine-value filter above, which
		// discounts silently: a person made this call, and a run where every string was locked must
		// not read like a run with nothing to do. After that filter, so the count means «would have
		// been translated but for the lock». One query (TranslationMemory::lockedAmong).
		$locked = $this->tm->sources()->lockedAmong( array_keys( $rows ), $lang );
		if ( ! empty( $locked ) ) {
			$result['locked'] = count( $locked );
			$rows             = array_diff_key( $rows, array_flip( $locked ) );
		}

		// Parity: a capped caller ($max_review forced to draft) must never overwrite or downgrade
		// an APPROVED live translation, which the force-retranslate paths would otherwise allow.
		// Those hashes are dropped; the meta comes in one read, since every selector step is capped.
		if ( TranslationMemory::REVIEW_DRAFT === $max_review ) {
			$metas = $this->tm->rows()->translationMetaForHashes( array_keys( $rows ) );
			$rows  = array_filter(
				$rows,
				static function ( string $source, string $hash ) use ( $lang, $metas ): bool {
					$meta = $metas[ $hash ][ $lang ] ?? null;
					return ! ( $meta && TranslationMemory::isApprovedState( (string) ( $meta['review'] ?? '' ) ) );
				},
				ARRAY_FILTER_USE_BOTH
			);
		}
		return $rows;
	}

	/**
	 * `frozen` is always 0 here (callers that refuse locked translations fill it).
	 *
	 * @param array<string,string> $rows       hash => source
	 * @param string               $max_review ceiling on the written review state ('draft' forces draft)
	 * @param string|null          $post_type  scope for the per-type auto-approve toggle; null = global only
	 * @param bool                 $bulk       translate with the bulk model (queue and site-wide runs)
	 * @return array{translated:int,skipped:int,refused:int,locked:int,frozen:int,error:string,error_detail:string,cause:string,glossary_review:int,refused_hashes?:string[],moved_hashes?:string[],cut?:int,set_aside?:array<string,array{text:string,why:string,cause:string,detail:string}>}
	 */
	private function translateMap( array $rows, string $lang, string $max_review = 'approved', ?string $post_type = null, bool $bulk = false, string $refine = '' ): array {
		// Every key is born here, so no reader guesses: `frozen` (callers fill it), `cause` (the
		// machine twin of `error`, for the queue to decide on: a budget stops, a rate limit retries)
		// and `refused` (the guardian refused the answer), apart from `skipped` (nothing usable came back).
		$result = array( 'translated' => 0, 'skipped' => 0, 'refused' => 0, 'locked' => 0, 'frozen' => 0, 'error' => '', 'error_detail' => '', 'cause' => '', 'glossary_review' => 0 );
		$from   = array();
		$rows   = $this->payable( $rows, $lang, $max_review, $result, $from );
		if ( empty( $rows ) ) {
			return $result;
		}

		$entry     = (array) $this->registry->get( $lang );
		$name      = $this->nameOf( $lang );
		$protect   = $this->glossary->doNotTranslate();
		$preferred = $this->glossary->preferred( $lang );
		[ $context, $formality, $tone ] = $this->rules()->briefFor( $entry );
		// Auto-approve is the site owner trusting the model — globally, or for ONE
		// post type (machines land live, pages keep the gate), and the panel wears the «AI, unreviewed» mark for what it writes.
		// The rule itself lives in reviewFor(), because the paragraph path asks the
		// same question and two copies of it would answer differently one day.
		$review    = $this->rules()->reviewFor( $max_review, $post_type );
		// THE MODEL IS DECIDED HERE and travels to BOTH the request and the row —
		// `ai_model` on every translation is what makes the bulk/interactive split
		// safe to have: a row says which of the two wrote it, so «re-translate the
		// bulk rows with the better model» is a query and not a guess. The same flag
		// goes to the client for the reasoning effort (AiSettings::effortFor).
		$model     = $bulk ? $this->settings->bulkModel() : $this->settings->model();

		// A WORK LIST rather than a foreach over the chunks, so a chunk can come back to it: see
		// the cut below. Without a cut it is the same chunks, in the same order.
		$previous = '' !== $refine ? $this->currentFor( $rows, $lang ) : $this->previousFor( $rows, $lang );
		if ( '' !== $refine && array() === $previous ) {
			$refine = '';
		}
		$examples = $this->humanExamplesFor( $lang, array_map( 'strval', array_keys( $rows ) ) );
		$work     = $this->chunked( $rows, $from );
		$lone = 0;
		while ( array() !== $work ) {
			$chunk   = (array) array_shift( $work );
			$hashes  = array_keys( $chunk );
			$sources = array_values( $chunk );
			$src     = $from[ (string) $hashes[0] ] ?? ''; // one source language per chunk (chunked())

			// THE BUDGET, BEFORE EVERY BATCH — not once per run. A cap reached by the
			// previous chunk stops this one; a cap lowered mid-queue stops the next
			// step. And it is a REASON, not an empty result: a run that translated
			// nothing because the month is spent must read differently from a run
			// that found nothing to do, or the panel says «done» over a stopped engine.
			$refusal = Usage::refusal( $this->settings );
			if ( '' !== $refusal ) {
				if ( '' === $result['error'] ) {
					$result['error'] = $refusal;
					$result['cause'] = 'budget';
				}
				break;
			}

			// A row with tags travels as marks («Read our {1}privacy policy{/1}»), never as an `<a href>`
			// the model could repoint or drop; the HTML is rebuilt from the source's own tags
			// (InlineHtml::fromMarks), so write()'s clamp holds by construction.
			$shapes       = $this->marksFor( $sources );
			// WHAT EACH ROW WAS BEFORE THE CALL, the only row write() may write over (L25352): the model
			// takes seconds to minutes, and a person may save, lock or approve one meanwhile.
			$before       = $this->tm->rows()->rowsForUndo( $hashes, $lang );
			$translations = (array) $this->client->translateBatch( self::sendable( $sources, $shapes ), $name, $protect, $preferred, $context, $formality, $lang, $tone, $model, $bulk, $src, $this->nameOf( $src ), self::chunkPrevious( $hashes, $previous ), $examples, $refine );
			$err          = $this->client->lastError();
			// The queue's run is never cut here: a queue step is ONE request (batchSize()), so
			// its time budget is checked between model calls, and the queue cuts across its steps.
			if ( '' !== $err && ! $bulk && $this->cutTruncated( $work, $chunk ) ) {
				continue;
			}
			if ( '' !== $err && $bulk && $this->unusable() ) {
				// The queue sets aside what the engine cannot answer (declined, cut short, not JSON): stopping
				// would make the next resume pay for the same batch. It cuts the step (`cut`) or names the
				// lone string (`set_aside`, kept by Core\AiQueue). A person's run is told at once.
				if ( count( $chunk ) > 1 ) {
					$result['cut'] = count( $chunk );
				} else {
					$result['set_aside'][ (string) $hashes[0] ] = array(
						'text'   => (string) $sources[0],
						'why'    => AiClient::saidFor( $this->client->lastCause() ),
						'cause'  => $this->client->lastCause(),
						'detail' => $err,
					);
					++$result['skipped'];
				}
				break; // what comes next is the queue's to decide
			}
			if ( '' !== $err ) {
				if ( '' === $result['error'] ) {
					$result['error_detail'] = $err;
					$result['cause']        = $this->client->lastCause();
					$result['error']        = AiClient::saidFor( $this->client->lastCause() );
				}
				// A lone string that still did not fit is its own reason, not the engine's: the
				// strings behind it are asked (goesOn()).
				if ( $this->goesOn( $chunk, $lone ) ) {
					continue;
				}
				// Hard upstream failure (rate limit / auth / context-exceeded): if this
				// whole chunk came back empty, STOP rather than firing the remaining
				// chunks back-to-back — they'd fail the same way and only deepen a 429.
				// Strings already written stay; the caller/panel surfaces the error.
				$got = array_filter( $translations, static fn( $t ): bool => null !== $t && '' !== trim( (string) $t ) );
				if ( array() === $got ) {
					break;
				}
			}
			$lone = 0;

			$translations = $this->rebuilt( $translations, $shapes, $result );
			// The same for a STRING locked meanwhile (zl_strings.locked, «not prose: never
			// translate»): payable() asked before the call, and a lock the owner sets while
			// the model answers must not be written over.
			foreach ( $this->tm->sources()->lockedAmong( $hashes, $lang ) as $hash ) {
				$i = array_search( $hash, $hashes, true );
				if ( false !== $i ) {
					$translations[ $i ] = null;
				}
			}
			$this->write( $hashes, $sources, $translations, $lang, $review, $model, $preferred, $result, TranslationMemory::WRITE_IF_SAME, $before, $src );
		}
		return $result;
	}

	/**
	 * Previous translations carried by changed texts (PreviousText, L26423), read in bulk. DeepL has no prompt.
	 *
	 * @param array<string,string> $rows
	 * @return array<string,array{prev_source?:string,prev_translation:string}>
	 */
	private function previousFor( array $rows, string $lang ): array {
		if ( array() === $rows || ! $this->client->canAsk() ) {
			return array();
		}
		$prev = array();
		foreach ( array_chunk( array_map( 'strval', array_keys( $rows ) ), 500 ) as $batch ) {
			foreach ( $this->tm->rows()->servedRowsForHashes( $batch ) as $hash => $langs ) {
				if ( TranslationMemory::PREVIOUS_CONTEXT === ( $langs[ $lang ]['context'] ?? '' ) ) {
					$prev[ (string) $hash ] = (string) $langs[ $lang ]['text'];
				}
			}
		}
		if ( array() === $prev ) {
			return array();
		}
		$as_marks    = static fn( string $t ): ?string => InlineHtml::hasTags( $t ) ? ( InlineHtml::toMarks( $t )['marked'] ?? null ) : $t;
		$old_sources = $this->tm->rows()->sourcesForTranslations( $prev, $lang );
		$out         = array();
		foreach ( $prev as $hash => $tr ) {
			$source = (string) ( $rows[ $hash ] ?? '' );
			$marked = InlineHtml::hasTags( $source ) && null !== InlineHtml::toMarks( $source );
			$tr     = $marked ? $as_marks( $tr ) : $tr;
			if ( null === $tr ) {
				continue;
			}
			$old          = $old_sources[ $hash ] ?? null;
			$old          = is_string( $old ) && '' !== trim( $old ) && $old !== $source ? ( $marked ? $as_marks( $old ) : $old ) : null;
			$out[ $hash ] = ( null !== $old ? array( 'prev_source' => $old ) : array() ) + array( 'prev_translation' => $tr );
		}
		return $out;
	}

	/**
	 * Slice previous references for one chunk by 0-based index.
	 *
	 * @param array<int,int|string>                                             $hashes
	 * @param array<string,array{prev_source?:string,prev_translation:string}> $previous
	 * @return array<int,array{prev_source?:string,prev_translation:string}>
	 */
	private static function chunkPrevious( array $hashes, array $previous ): array {
		return array() === $previous ? array() : array_filter( array_map( static fn( $h ): ?array => $previous[ (string) $h ] ?? null, array_values( $hashes ) ) );
	}

	/**
	 * Current translations for shorten/rephrase mode, aligned to marks when the source carries tags.
	 *
	 * @param array<string,string> $rows
	 * @return array<string,array{prev_translation:string}>
	 */
	private function currentFor( array $rows, string $lang ): array {
		$out  = array();
		$have = $this->tm->rows()->rowTexts( array_map( 'strval', array_keys( $rows ) ), $lang );
		foreach ( $rows as $hash => $source ) {
			$tr = trim( (string) ( $have[ (string) $hash ] ?? '' ) );
			if ( '' === $tr ) {
				continue;
			}
			$marked = InlineHtml::hasTags( $source ) && null !== InlineHtml::toMarks( $source );
			$tr     = $marked ? ( InlineHtml::hasTags( $tr ) ? ( InlineHtml::toMarks( $tr )['marked'] ?? null ) : $tr ) : $tr;
			if ( is_string( $tr ) && '' !== $tr ) {
				$out[ (string) $hash ] = array( 'prev_translation' => $tr );
			}
		}
		return $out;
	}

	/**
	 * Recent human-approved pairs for few-shot style matching (chat models only).
	 *
	 * @param string[] $exclude
	 * @return list<array{source:string,translation:string}>
	 */
	private function humanExamplesFor( string $lang, array $exclude ): array {
		return $this->client->canAsk() ? $this->tm->rows()->humanExamples( $lang, $exclude ) : array();
	}

	/**
	 * The language each row is written in when not the default, enabled codes only (SourceRows::writtenAmong).
	 *
	 * @param string[] $hashes
	 * @return array<string,string>
	 */
	private function writtenOf( array $hashes ): array {
		$def_code = $this->registry->default()['code'] ?? '';
		return array_filter( $this->tm->sources()->writtenAmong( $hashes, is_scalar( $def_code ) ? (string) $def_code : '' ), fn( string $code ): bool => null !== $this->registry->get( $code ) );
	}

	/**
	 * batchSize() chunks that never mix two source languages: the chunks of before while nothing is marked.
	 *
	 * @param array<string,string> $rows
	 * @param array<string,string> $from
	 * @return list<array<string,string>>
	 */
	private function chunked( array $rows, array $from ): array {
		$groups = array();
		foreach ( $rows as $hash => $source ) {
			$groups[ $from[ (string) $hash ] ?? '' ][ $hash ] = $source;
		}
		return array_merge( array(), ...array_map( fn( array $g ): array => array_chunk( $g, $this->batchSize(), true ), array_values( $groups ) ) );
	}

	/** The name the prompt gives a registry language; '' for ''. */
	private function nameOf( string $code ): string {
		$entry = '' === $code ? null : $this->registry->get( $code );
		$raw   = $entry['english_name'] ?? $entry['native_name'] ?? $code;
		return '' === $code ? '' : ( is_scalar( $raw ) ? (string) $raw : $code );
	}

	/**
	 * A batch that ran out of room (`truncated`: the answer hit `max_tokens`, reasoning included) is too long, not
	 * a broken engine: its halves go to the front of the work list and are asked again, down to one string.
	 *
	 * @param array<int,array<int|string,string>> $work  the chunks still to send, by reference
	 * @param array<int|string,string>            $chunk the one the engine could not answer whole
	 * @return bool true = its halves are at the front of $work; false = nothing to cut
	 */
	private function cutTruncated( array &$work, array $chunk ): bool {
		if ( 'truncated' !== $this->client->lastCause() || count( $chunk ) < 2 ) {
			return false;
		}
		array_unshift( $work, ...array_chunk( $chunk, max( 1, (int) ceil( count( $chunk ) / 2 ) ), true ) );
		return true;
	}

	/**
	 * A lone string that still ran out of room is about itself: the run goes on with the rest.
	 *
	 * @param array<int|string,string> $chunk the one the engine could not answer
	 * @param int                      $lone  lone strings that ran out of room since the last answer, by reference
	 * @return bool true = go on with the rest of the work list
	 */
	private function goesOn( array $chunk, int &$lone ): bool {
		return 'truncated' === $this->client->lastCause() && 1 === count( $chunk ) && ++$lone < 2;
	}

	/** DID THE ENGINE ANSWER, AND NOTHING IN THE ANSWER COULD BE USED? */
	private function unusable(): bool {
		$cause = $this->client->lastCause();
		return in_array( $cause, array( 'truncated', 'declined' ), true )
			|| ( '' === $cause && $this->client->lastUsage()['out'] > 0 );
	}

	/**
	 * The marked shape of every source that carries tags — null for prose, and for
	 * everything when the provider is DeepL, which stays outside the marks rail by
	 * decision (L6263): a dedicated MT engine has its own tag handling and must not be
	 * handed braces it does not know.
	 *
	 * @param string[] $sources
	 * @return array<int,array{marked:string,tags:string[]}|null>
	 */
	private function marksFor( array $sources ): array {
		$deepl = 'deepl' === $this->settings->provider();
		$out   = array();
		foreach ( array_values( $sources ) as $i => $source ) {
			$out[ $i ] = ( ! $deepl && InlineHtml::hasTags( $source ) ) ? InlineHtml::toMarks( $source ) : null;
		}
		return $out;
	}

	/**
	 * What the model is shown: the marked sentence where there is one, the source otherwise.
	 *
	 * @param string[]                                          $sources
	 * @param array<int,array{marked:string,tags:string[]}|null> $shapes
	 * @return string[]
	 */
	private static function sendable( array $sources, array $shapes ): array {
		$out = array();
		foreach ( array_values( $sources ) as $i => $source ) {
			$out[ $i ] = null === $shapes[ $i ] ? $source : $shapes[ $i ]['marked'];
		}
		return $out;
	}

	/**
	 * The answers back in HTML where they went out as marks, or refused.
	 *
	 * @param array<int,?string>                                  $translations
	 * @param array<int,array{marked:string,tags:string[]}|null>  $shapes
	 * @param array<string,mixed>                                 $result
	 * @return array<int,?string>
	 */
	private function rebuilt( array $translations, array $shapes, array &$result ): array {
		foreach ( $shapes as $i => $shape ) {
			if ( null === $shape ) {
				continue;
			}
			$answer = $translations[ $i ] ?? null;
			if ( null === $answer || '' === trim( (string) $answer ) ) {
				continue; // nothing came back: write() counts it as skipped
			}
			$html = Marks::survive( $shape['marked'], (string) $answer ) ? InlineHtml::fromMarks( (string) $answer, $shape['tags'] ) : null;
			if ( null === $html ) {
				++$result['refused'];
				$translations[ $i ] = self::REFUSED;
				continue;
			}
			$translations[ $i ] = $html;
		}
		return $translations;
	}

	/** A sentinel write() recognises as «already refused and counted» — never a translation. */
	private const REFUSED = "\0refused\0";

	/**
	 * The gate, the only copy on the AI path: the live chunk and a landed Message Batch (landBatch)
	 * both pass here, so a batch can never write what the live path would refuse (a dropped
	 * `%%sep%%`, an invented `<a href>`, a lost ⟦0⟧).
	 *
	 * @param string[]              $hashes       in request order
	 * @param string[]              $sources      the same order
	 * @param array<int,?string>    $translations by index; null = nothing usable came back
	 * @param array<string,string[]> $preferred
	 * @param array<string,mixed>   $result       counters, by reference
	 * @param array<string,array<string,mixed>> $before rowsForUndo() before the call: WRITE_IF_SAME's rows
	 */
	private function write( array $hashes, array $sources, array $translations, string $lang, string $review, string $model, array $preferred, array &$result, string $when, array $before = array(), string $from = '' ): void {
		foreach ( $sources as $i => $source ) {
			$text = $translations[ $i ] ?? null;
			// The text guards are the save's own (TranslationWrite::verdicts(), STRICT:
			// a model that lost a tag made an accident, «Las marcas en reposo»).
			if ( self::REFUSED === $text ) {
				// Counted where it was refused (rebuilt); NAMED here, where the hash is known:
				// a set verb reports it by identity (Selector\SetRoutes, `answer_refused`).
				$refused_hashes           = is_array( $result['refused_hashes'] ?? null ) ? $result['refused_hashes'] : array();
				$refused_hashes[]         = (string) $hashes[ $i ];
				$result['refused_hashes'] = $refused_hashes;
				continue;
			}
			if ( null === $text || '' === trim( $text ) ) {
				++$result['skipped'];
				continue;
			}
			if ( ! AiRules::survives( $source, $text ) ) {
				// The model answered and the guardian said no: its own number, so the
				// bar can name the refusal instead of reading it as «nothing to do» —
				// and its hash, so a set verb can name WHICH one.
				$result['refused']        = ( isset( $result['refused'] ) && is_numeric( $result['refused'] ) ? (int) $result['refused'] : 0 ) + 1;
				$refused_hashes           = is_array( $result['refused_hashes'] ?? null ) ? $result['refused_hashes'] : array();
				$refused_hashes[]         = (string) $hashes[ $i ];
				$result['refused_hashes'] = $refused_hashes;
				continue;
			}
			if ( $this->rules()->readsAsSource( $text, $lang, '' !== $from ? $from : null ) ) {
				// An answer in the language it was asked to leave: everything survived because nothing was
				// translated. Refused like the guardian's, with its own `cause`, which no caller stops on
				// (a stop reads `cause` only beside an `error`).
				$result['refused']        = ( isset( $result['refused'] ) && is_numeric( $result['refused'] ) ? (int) $result['refused'] : 0 ) + 1;
				$refused_hashes           = is_array( $result['refused_hashes'] ?? null ) ? $result['refused_hashes'] : array();
				$refused_hashes[]         = (string) $hashes[ $i ];
				$result['refused_hashes'] = $refused_hashes;
				$cause                    = isset( $result['cause'] ) && is_scalar( $result['cause'] ) ? (string) $result['cause'] : '';
				if ( '' === $cause ) {
					$result['cause'] = 'untranslated';
				}
				continue;
			}
			// Glossary adherence is advisory: the check cannot confirm stem-changing inflection
			// (Häuser↔Haus), so a miss only counts toward "review recommended". Do-not-translate
			// terms are hard-masked in AiClient regardless.
			if ( $preferred && ! Glossary::glossaryOk( $source, $text, $preferred ) ) {
				++$result['glossary_review'];
			}
			$wrote = $this->tm->writer()->setTranslation( $hashes[ $i ], $lang, $text, TranslationMemory::ORIGIN_AI, $review, $model, null, $when, $before[ $hashes[ $i ] ] ?? null );
			if ( true === $wrote ) {
				++$result['translated'];
				// A draft over a served text leaves that one served as the previous translation (L26423).
				$old = $before[ $hashes[ $i ] ] ?? null;
				if ( null !== $old ) {
					$old_review = isset( $old['review'] ) && is_scalar( $old['review'] ) ? (string) $old['review'] : '';
					if ( TranslationMemory::isApprovedState( $old_review ) && ! TranslationMemory::isApprovedState( $review ) ) {
						$old_text   = isset( $old['text'] ) && is_scalar( $old['text'] ) ? (string) $old['text'] : '';
						$old_origin = isset( $old['origin'] ) && is_scalar( $old['origin'] ) ? (string) $old['origin'] : '';
						$old_model  = isset( $old['ai_model'] ) && is_scalar( $old['ai_model'] ) ? (string) $old['ai_model'] : null;
						$this->tm->writer()->setPrevious( $hashes[ $i ], $lang, $old_text, $old_origin, $old_model, $old_review );
					}
				}
			} elseif ( null === $wrote ) {
				// Someone else answered it while the model was thinking, and theirs stands:
				// skipped and named (`moved_hashes`), so a run's undo leaves it too.
				++$result['skipped'];
				$moved_hashes           = is_array( $result['moved_hashes'] ?? null ) ? $result['moved_hashes'] : array();
				$moved_hashes[]         = (string) $hashes[ $i ];
				$result['moved_hashes'] = $moved_hashes;
			} else {
				++$result['skipped'];
				if ( '' === $result['error'] ) {
					$result['error'] = __( 'A translation could not be saved (database error).', 'zero-lingua' );
				}
			}
		}
	}

	/**
	 * Drafts for the role swap (docs/LANGUAGE-DETECT-DESIGN.md §3): translations handed back, never stored.
	 *
	 * @param list<string> $texts     the unit texts in L, as stored (tags and tokens included)
	 * @param string       $from      L, the language the texts are written in
	 * @param string       $to        D, the language to draft into (a registry code)
	 * @param string|null  $post_type accepted for the swap's contract; nothing here is decided by it
	 * @param bool         $queued    the queue's draft (TextsAi): its effort; an unusable batch stops it with `unusable`
	 * @param bool         $unattended nobody waits on it (RoleSwap under cron, VisitorContent): the queue's effort only
	 * @return array{texts:array<int,?string>,cause:string,left?:list<int>,unusable?:array{why:string,cause:string,detail:string}} texts by the input's index
	 */
	public function draftTexts( array $texts, string $from, string $to, ?string $post_type = null, bool $queued = false, bool $unattended = false ): array {
		unset( $post_type );
		$texts = array_values( array_map( 'strval', $texts ) );
		$out   = array_fill( 0, count( $texts ), null );
		$entry = $this->registry->get( $to );
		if ( null === $entry || '' === $from || $from === $to ) {
			return array( 'texts' => $out, 'cause' => 'lang' );
		}
		if ( '' !== $this->rules()->paidGate() ) {
			return array( 'texts' => $out, 'cause' => $this->rules()->cause() );
		}
		$rows = array();
		foreach ( $texts as $i => $text ) {
			if ( '' !== trim( $text ) && ! $this->extractor->isMachineValue( $text ) ) {
				$rows[ $i ] = $text;
			}
		}

		$raw_name  = $entry['english_name'] ?? $entry['native_name'] ?? $to;
		$name      = is_scalar( $raw_name ) ? (string) $raw_name : $to;
		$protect   = $this->glossary->doNotTranslate();
		$preferred = $this->glossary->preferred( $to );
		[ $context, $formality, $tone ] = $this->rules()->briefFor( $entry );
		$model     = $this->settings->model();
		$stop      = '';
		$refused   = '';
		$lone      = 0;
		$answered  = false;
		$unusable  = array();
		$work      = array_chunk( $rows, $this->batchSize(), true );
		while ( array() !== $work ) {
			$chunk = (array) array_shift( $work );
			if ( '' !== Usage::refusal( $this->settings ) ) {
				$stop = 'budget';
				array_unshift( $work, $chunk ); // never sent: `left`
				break;
			}
			$indexes  = array_keys( $chunk );
			$sources  = array_values( $chunk );
			$shapes   = $this->marksFor( $sources );
			$answers  = (array) $this->client->translateBatch( self::sendable( $sources, $shapes ), $name, $protect, $preferred, $context, $formality, $to, $tone, $model, $queued || $unattended, $from, $this->nameOf( $from ) );
			$failed   = '' !== $this->client->lastError();
			if ( $failed && ! $queued && $this->cutTruncated( $work, $chunk ) ) {
				continue; // translateMap's cut: each half asked again
			}
			if ( $failed && '' === $stop ) {
				$stop = '' !== $this->client->lastCause() ? $this->client->lastCause() : 'engine';
			}
			if ( $failed && $queued && $this->unusable() ) {
				$unusable = array(
					'why'    => AiClient::saidFor( $this->client->lastCause() ),
					'cause'  => $this->client->lastCause(),
					'detail' => $this->client->lastError(),
				);
				array_unshift( $work, $chunk );
				break; // what comes next is the queue's to decide
			}
			$counters = array( 'refused' => 0 );
			$answers  = $this->rebuilt( $answers, $shapes, $counters );
			$drafted  = 0;
			foreach ( $sources as $k => $source ) {
				$text = $answers[ $k ] ?? null;
				if ( null === $text || self::REFUSED === $text || '' === trim( $text ) || ! AiRules::survives( $source, $text ) ) {
					$refused = '' !== $refused ? $refused : 'refused';
					continue;
				}
				if ( $this->rules()->readsAsSource( $text, $to, $from ) ) {
					$refused = '' !== $refused ? $refused : 'untranslated';
					continue;
				}
				$out[ $indexes[ $k ] ] = $text;
				++$drafted;
			}
			if ( $failed && 0 === $drafted ) {
				if ( $this->goesOn( $chunk, $lone ) ) {
					continue;
				}
				array_unshift( $work, $chunk ); // answered nothing: `left`, with what comes after it
				break; // the same upstream failure would meet every chunk left (translateMap's rule)
			}
			$lone     = 0;
			$answered = true;
		}
		$left = $answered || array() !== $unusable ? array_merge( array(), ...array_map( 'array_keys', $work ) ) : array();
		return array( 'texts' => $out, 'cause' => '' !== $stop ? $stop : $refused )
			+ ( array() === $left ? array() : array( 'left' => $left ) )
			+ ( array() === $unusable ? array() : array( 'unusable' => $unusable ) );
	}

	/**
	 * Draft a concise site style brief from the site's title, tagline and sample source copy (0.15.4).
	 *
	 * @return array{context:string,error:string,error_detail:string,cause:string}
	 */
	public function draftSiteContext(): array {
		$check = $this->rules()->paidGate();
		if ( '' !== $check ) {
			return array( 'context' => '', 'error' => $check, 'error_detail' => '', 'cause' => $this->rules()->cause() );
		}
		if ( ! $this->client->canAsk() ) {
			return array( 'context' => '', 'error' => AiClient::saidFor( 'no_chat' ), 'error_detail' => '', 'cause' => 'no_chat' );
		}
		$refusal = Usage::refusal( $this->settings );
		if ( '' !== $refusal ) {
			return array( 'context' => '', 'error' => $refusal, 'error_detail' => '', 'cause' => 'budget' );
		}
		$def_code    = $this->registry->default()['code'] ?? '';
		$source_code = is_scalar( $def_code ) ? (string) $def_code : '';
		$samples     = array_slice( array_values( array_filter( array_map( static fn( string $t ): string => mb_substr( trim( (string) preg_replace( '/\s+/', ' ', strip_tags( $t ) ) ), 0, 220, 'UTF-8' ), $this->tm->rows()->profileTexts( $source_code, true, 12 ) ) ) ), 0, 12 );
		$system      = "You write concise translation style briefs for websites. Return ONLY a JSON object: {\"context\": \"...\"}.\n"
			. "Write 3-4 short plain sentences (max 600 chars) in the same language as the site copy covering: what the site/business is, its target audience, its voice/tone, and any obvious brand/product terms to keep untranslated. No markdown, no bullets.";
		$tagline  = get_option( 'blogdescription', '' );
		$user     = (string) wp_json_encode(
			array(
				'site_name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'tagline'   => is_scalar( $tagline ) ? (string) $tagline : '',
				'samples'   => $samples,
			)
		);
		$raw  = $this->client->ask( $system, $user );
		if ( null === $raw ) {
			return array( 'context' => '', 'error' => AiClient::saidFor( $this->client->lastCause() ), 'error_detail' => $this->client->lastError(), 'cause' => $this->client->lastCause() );
		}
		$clean   = preg_replace( '/^\s*```(?:json)?\s*|\s*```\s*$/i', '', trim( $raw ) );
		$decoded = json_decode( (string) $clean, true );
		$brief   = is_array( $decoded ) && is_string( $decoded['context'] ?? null ) ? trim( $decoded['context'] ) : '';
		if ( '' === $brief ) {
			return array( 'context' => '', 'error' => AiClient::saidFor( 'unreadable' ), 'error_detail' => mb_substr( $raw, 0, 200, 'UTF-8' ), 'cause' => 'unreadable' );
		}
		return array( 'context' => $brief, 'error' => '', 'error_detail' => '', 'cause' => '' );
	}
}
