<?php
/**
 * A paragraph translated whole: one call for all its runs, written back run by run. A piece of AiTranslator
 * (L26303): it obeys the AiRules a run of the translator obeys.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\AI;

use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\IdentityRekey;
use ZeroLingua\Translate\InlineHtml;
use ZeroLingua\Translate\Marks;

final class AiParagraph {

	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly AiClient $client,
		private readonly AiSettings $settings,
		private readonly Glossary $glossary,
		private readonly Registry $registry,
		private readonly AiRules $rules
	) {}

	/**
	 * Translate ONE PARAGRAPH as a sentence on the marked rail (`Marks`): its rows composed into one marked
	 * string, translated whole, split back by mark.
	 *
	 * @param array<int,array{hash:string,index?:int|null}> $rows          In document order.
	 * @param string                                        $marked_source The sentence as the page reads it.
	 * @param string                                        $max_review    Ceiling on the written review state.
	 * @param string|null                                   $post_type     Scope for the per-type auto-approve toggle.
	 * @param bool                                          $force         The re-translate verb: overwrite existing translations.
	 * @return array{translated:int,skipped:int,locked:int,frozen:int,refused:int,error:string,error_detail?:string,cause:string,glossary_review:int}
	 */
	public function translateParagraph( array $rows, string $lang, string $marked_source, string $max_review = 'approved', ?string $post_type = null, bool $force = false ): array {
		$hashes = array_map( static fn( $row ): string => (string) ( ( (array) $row )['hash'] ?? '' ), $rows );
		return OneRun::once( $hashes, $lang, fn(): array => $this->paragraphNow( $rows, $lang, $marked_source, $max_review, $post_type, $force ), fn(): array => OneRun::nothing( array( '' ) ) );
	}

	/**
	 * translateParagraph(), alone (OneRun).
	 *
	 * @param array<int,array{hash:string,index?:int|null}> $rows
	 * @return array{translated:int,skipped:int,locked:int,frozen:int,refused:int,error:string,error_detail?:string,cause:string,glossary_review:int}
	 */
	private function paragraphNow( array $rows, string $lang, string $marked_source, string $max_review, ?string $post_type, bool $force ): array {
		$result = array( 'translated' => 0, 'skipped' => 0, 'locked' => 0, 'frozen' => 0, 'refused' => 0, 'error' => '', 'cause' => '', 'glossary_review' => 0 );

		$check = $this->rules->precheck( $lang );
		if ( '' !== $check ) {
			$result['error'] = $check;
			$result['cause'] = $this->rules->cause();
			return $result;
		}
		// THE BUDGET, asked before the sentence is even read: see translateMap().
		$refusal = Usage::refusal( $this->settings );
		if ( '' !== $refusal ) {
			$result['error'] = $refusal;
			$result['cause'] = 'budget';
			return $result;
		}

		$rows = $this->paragraphRows( $rows );
		if ( null === $rows ) {
			$result['error'] = __( 'This paragraph could not be read as a sentence.', 'zero-lingua' );
			return $result;
		}
		$hashes = array_column( $rows, 'hash' );

		// THE RECONCILIATION. Anything that disagrees here means the page was painted
		// from a store that has since moved — someone edited a run, a re-extraction
		// re-hashed it — and translating on a stale shape writes one row's words into
		// another row's hash, silently and permanently.
		$claim = Marks::split( $marked_source, $marked_source, $rows );
		if ( null === $claim || array_map( 'trim', $claim ) !== $this->storedInRowOrder( $rows ) ) {
			$result['error'] = __( 'This paragraph changed since it was opened — reopen it and try again.', 'zero-lingua' );
			return $result;
		}

		// A LOCKED SOURCE STOPS THE WHOLE PARAGRAPH, and that is not this verb being
		// strict: there is no partial write available to it. Translating the rest
		// would compose a sentence around a run the site owner forbade, and the
		// split would then have no row to put the remainder in.
		$locked = $this->tm->sources()->lockedAmong( $hashes, $lang );
		if ( array() !== $locked ) {
			$result['locked'] = count( $locked );
			return $result;
		}
		// The language the sentence is written in (its first run's, L27077): already $lang, nothing owed.
		$def_code = $this->registry->default()['code'] ?? '';
		$from     = (string) ( $this->tm->sources()->writtenAmong( $hashes, is_scalar( $def_code ) ? (string) $def_code : '' )[ $hashes[0] ?? '' ] ?? '' );
		if ( $from === $lang ) {
			$result['skipped'] = count( $hashes );
			return $result;
		}

		// One read for the paragraph's rows, as translateHashes() asks (rowTexts()), not an
		// uncached SELECT per row.
		$done = array();
		$have = $this->tm->rows()->rowTexts( $hashes, $lang );
		foreach ( $hashes as $hash ) {
			if ( TranslationMemory::isTranslatedText( $have[ $hash ] ?? null ) ) {
				$done[] = $hash;
			}
		}
		if ( ! $force ) {
			// …and under the key a run may still hold while the identity re-key is owed
			// (IdentityRekey::oldTexts()): paying the model for it is waste, the re-key's collision rule
			// would set one aside. The sources are the claim just reconciled: no second read.
			foreach ( IdentityRekey::oldTexts( $this->tm, $claim, $lang ) as $hash => $text ) {
				if ( TranslationMemory::isTranslatedText( $text ) && ! in_array( $hash, $done, true ) ) {
					$done[] = (string) $hash;
				}
			}
			// The routine verb never writes over an existing translation — including a
			// draft awaiting review — and a paragraph cannot skip just the rows that
			// have one. So a paragraph with any translated row is already spoken for.
			if ( array() !== $done ) {
				$result['skipped'] = count( $done );
				return $result;
			}
			// …nor a paragraph with a row marked «no AI» before any translation (Marco 28-11): it is one
			// sentence, and it cannot be written around the row a person keeps.
			$frozen = $this->tm->rows()->lockedTranslationHashes( $hashes, $lang );
			if ( array() !== $frozen ) {
				$result['frozen'] = count( $frozen );
				return $result;
			}
		} else {
			$frozen = $this->tm->rows()->lockedTranslationHashes( $hashes, $lang );
			if ( array() !== $frozen ) {
				$result['frozen'] = count( $frozen );
				return $result;
			}
			// Parity, as the row path states it: a CAPPED caller (one who cannot
			// publish these hashes) must never overwrite an approved, live translation.
			if ( TranslationMemory::REVIEW_DRAFT === $max_review ) {
				$metas = $this->tm->rows()->translationMetaForHashes( $hashes );
				foreach ( $hashes as $hash ) {
					$meta = $metas[ $hash ][ $lang ] ?? null;
					if ( $meta && TranslationMemory::isApprovedState( (string) ( $meta['review'] ?? '' ) ) ) {
						$result['skipped'] = count( $hashes );
						return $result;
					}
				}
			}
		}

		// WHAT EACH RUN WAS BEFORE THE CALL: the model takes seconds (two attempts, here), and a
		// person may save, approve or lock a run meanwhile, or lock a SOURCE. Their answer stands,
		// and a paragraph is never half written: each run is written only over the row read here
		// (WRITE_IF_SAME, L25352), all in one transaction, so a run that moved leaves the whole
		// sentence unwritten (skipped), and a source locked meanwhile does too (locked).
		$before = $this->tm->rows()->rowsForUndo( $hashes, $lang );
		$map    = $this->paragraphAnswer( $marked_source, $lang, $rows, $result, $from );
		if ( null === $map ) {
			$result['refused'] = 1;
			return $result;
		}
		$locked = $this->tm->sources()->lockedAmong( $hashes, $lang );
		if ( array() !== $locked ) {
			$result['locked'] = count( $locked );
			return $result;
		}

		$review    = $this->rules->reviewFor( $max_review, $post_type );
		$model     = $this->settings->model();
		$preferred = $this->glossary->preferred( $lang );
		$sources   = $this->tm->rows()->sourcesForHashes( $hashes );
		$wrote     = true;
		// NO GUARD HERE, deliberately: runsAreWritable() has already judged every run. What
		// remains is a row that moved (null) or the database declining (false): either rolls
		// the whole paragraph back.
		$landed = $this->tm->writer()->atomically(
			function () use ( $map, $lang, $review, $model, $before, &$wrote ): bool {
				foreach ( $map as $hash => $text ) {
					$wrote = $this->tm->writer()->setTranslation( $hash, $lang, $text, TranslationMemory::ORIGIN_AI, $review, $model, null, TranslationMemory::WRITE_IF_SAME, $before[ $hash ] ?? null, true );
					if ( true !== $wrote ) {
						return false;
					}
				}
				return true;
			}
		);
		if ( ! $landed ) {
			$result['skipped'] = count( $hashes );
			if ( false === $wrote ) {
				$result['error'] = __( 'A translation could not be saved (database error).', 'zero-lingua' );
			}
			return $result;
		}
		foreach ( $map as $hash => $text ) {
			if ( $preferred && ! Glossary::glossaryOk( (string) ( $sources[ $hash ] ?? '' ), $text, $preferred ) ) {
				++$result['glossary_review'];
			}
		}
		$result['translated'] = count( $map );
		return $result;
	}

	/**
	 * The rows as `Marks` wants them (hash + index, document order), or null for a shape no paragraph can have.
	 *
	 * @param array<int,array{hash?:string,index?:int|null}> $rows
	 * @return array<int,array{hash:string,index:?int}>|null
	 */
	private function paragraphRows( array $rows ): ?array {
		$out  = array();
		$seen = array();
		foreach ( $rows as $row ) {
			$hash = (string) ( $row['hash'] ?? '' );
			if ( '' === $hash || isset( $seen[ 'h' . $hash ] ) ) {
				return null; // no hash, or one row twice: not a paragraph
			}
			$seen[ 'h' . $hash ] = true;
			$index               = $row['index'] ?? null;
			if ( null === $index ) {
				$out[] = array( 'hash' => $hash, 'index' => null );
				continue;
			}
			$index = (int) $index;
			if ( $index < 1 || isset( $seen[ 'i' . $index ] ) ) {
				return null; // an impossible mark, or two rows claiming one
			}
			$seen[ 'i' . $index ] = true;
			$out[]                = array( 'hash' => $hash, 'index' => $index );
		}
		return array() === $out ? null : $out;
	}

	/**
	 * What the store holds for these rows, keyed by hash IN THE ROWS' OWN ORDER — the shape `Marks::split()`
	 * answers in, so the two can be compared whole.
	 *
	 * @param array<int,array{hash:string,index:?int}> $rows
	 * @return array<string,string>
	 */
	private function storedInRowOrder( array $rows ): array {
		$sources = $this->tm->rows()->sourcesForHashes( array_column( $rows, 'hash' ) );
		$out     = array();
		foreach ( $rows as $row ) {
			if ( isset( $sources[ $row['hash'] ] ) ) {
				$out[ $row['hash'] ] = (string) $sources[ $row['hash'] ];
			}
		}
		return $out;
	}

	/**
	 * Ask the model for the marked sentence and hand back the split, or null. Two attempts: a local model often
	 * answers empty, even twice, and an empty or mangled answer is the same event (the guardian said no).
	 *
	 * @param array<int,array{hash:string,index:?int}>                                                     $rows
	 * @param array{translated:int,skipped:int,locked:int,frozen:int,refused:int,error:string,error_detail?:string,cause:string,glossary_review:int} $result
	 * @return array<string,string>|null hash => text
	 */
	private function paragraphAnswer( string $marked, string $lang, array $rows, array &$result, string $from = '' ): ?array {
		$entry     = (array) $this->registry->get( $lang );
		$raw_name  = $entry['english_name'] ?? $entry['native_name'] ?? $lang;
		$name      = is_scalar( $raw_name ) ? (string) $raw_name : $lang;
		$protect   = $this->glossary->doNotTranslate();
		$preferred = $this->glossary->preferred( $lang );
		$examples  = $this->client->canAsk() ? $this->tm->rows()->humanExamples( $lang, array_column( $rows, 'hash' ) ) : array();
		[ $context, $formality, $tone ] = $this->rules->briefFor( $entry );
		$raw_from  = '' === $from ? '' : ( $this->registry->get( $from )['english_name'] ?? $from );
		$from_name = is_scalar( $raw_from ) ? (string) $raw_from : $from;

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$out  = (array) $this->client->translateBatch( array( $marked ), $name, $protect, $preferred, $context, $formality, $lang, $tone, '', false, $from, $from_name, array(), $examples );
			$err  = $this->client->lastError();
			$text = $out[0] ?? null;
			if ( '' !== $err && '' === $result['error'] ) {
				// THE PHRASE ON TOP, THE RAW DETAIL BELOW. What the engine said is kept
				// whole for whoever unfolds the detail; what reaches the screen is the
				// phrase of the cause. A `cURL error 7` must never reach the screen, and
				// must not be thrown away either: it is the only thing that helps when
				// the problem has to be actually fixed.
				$result['error_detail'] = $err;
				$result['cause']        = $this->client->lastCause();
				$err                    = AiClient::saidFor( $this->client->lastCause() );
				// Kept even when a later attempt succeeds: the caller asked for one
				// paragraph, and «it worked, and here is what went wrong on the way» is
				// the honest shape when a rate limit is about to bite the next one too.
				$result['error'] = $err;
			}
			if ( null === $text || '' === trim( (string) $text ) ) {
				continue;
			}
			if ( ! Hasher::placeholderParity( $marked, (string) $text ) ) {
				continue;
			}
			$map = Marks::split( $marked, (string) $text, $rows );
			if ( null !== $map && $this->runsAreWritable( $map ) ) {
				// THE WHOLE SENTENCE is what is read for its language, not its runs: a run
				// is a fragment, and the sentence is the unit the model answered.
				if ( $this->rules->readsAsSource( (string) $text, $lang, '' !== $from ? $from : null ) ) {
					if ( '' === $result['cause'] ) {
						$result['cause'] = 'untranslated';
					}
					continue;
				}
				return $map;
			}
		}
		return null;
	}

	/**
	 * May every run of a split be written as it stands? Asked inside the guardian, before any row is written, so
	 * one bad run costs the paragraph its retry and then `refused`, never a half-translated paragraph.
	 *
	 * @param array<string,string> $map hash => translated run
	 */
	private function runsAreWritable( array $map ): bool {
		$sources = $this->tm->rows()->sourcesForHashes( array_keys( $map ) );
		foreach ( $map as $hash => $text ) {
			$source = (string) ( $sources[ $hash ] ?? '' );
			if ( '' === trim( $text ) || ! AiRules::survives( $source, $text ) ) {
				return false;
			}
		}
		return true;
	}
}
