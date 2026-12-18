<?php
/**
 * The carry (L13769): when an Etch paragraph becomes one row, its composed translation is built per language
 * from the per-run ones, so nothing is lost.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Blocks\EtchParagraph;
use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\Recollector;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\TranslationRows;

final class ParagraphCarry {

	/**
	 * The carry's OWN version — never the claim's. Bump only when the past needs carrying again (see the class
	 * docblock, WHEN IT RUNS). 1 — the stamp is `{v, at}`; after it, carry on evidence only.
	 */
	public const VERSION = 1;

	/** Runs carried as their SOURCE bytes (names, locked runs) since this object was built — reported, never hidden. */
	public int $holes = 0;

	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly Extractor $extractor,
		private readonly EtchParagraph $paragraph
	) {}

	/**
	 * The save_post (and per-post pass) entry: the past before the stamp, evidence after it. Answers nothing.
	 *
	 * @param mixed $post See Translate\Collector::onSave(): core can hand null, and $post_id is then a stale insert_id.
	 */
	public function onSave( int $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		// The source collector's own gates, mirrored: a translation must never be
		// written for a composed hash whose source row the collector refuses to write.
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( 'trash' === $post->post_status || 'auto-draft' === $post->post_status ) {
			return;
		}
		if ( BricksDocuments::rendersInsteadOfBlocks( $post_id ) ) {
			return;
		}
		if ( ! is_string( $post->post_content ) || '' === $post->post_content ) {
			return;
		}
		$this->carryBlocks( parse_blocks( $post->post_content ), $this->sinceFor( (int) $post->ID ), $this->skippedSince( (int) $post->ID ) );
		Recollector::forgive( (int) $post->ID );
	}

	/**
	 * For a post the pass skipped on a site settled since: the stamp, else null. Its past is carried
	 * as a draft and not re-locked, since a person may have deleted or unlocked something meanwhile.
	 */
	public function skippedSince( int $post_id ): ?string {
		return isset( Recollector::skipped()[ $post_id ] ) ? $this->since() : null;
	}

	/**
	 * What a save of this post carries against: null (the whole past) before the site
	 * ever settled, and for a post the pass SKIPPED — its past was never carried — or
	 * the settled stamp, after which only a language with a newer piece is carried.
	 */
	public function sinceFor( int $post_id ): ?string {
		return isset( Recollector::skipped()[ $post_id ] ) ? null : $this->since();
	}

	/**
	 * Has the past been carried on this site? True for a current stamp; false for nothing,
	 * for the old `1` and for a stamp of an older VERSION.
	 */
	public static function settled(): bool {
		$stamp = get_option( Persisted::PARAGRAPH_CARRIED, '' );
		return is_array( $stamp ) && self::VERSION === (int) ( $stamp['v'] ?? 0 ) && is_string( $stamp['at'] ?? null ) && '' !== $stamp['at'];
	}

	/** WHEN the past was settled, in the database's clock — null when it never was (the whole past is then carried). */
	private function since(): ?string {
		if ( ! self::settled() ) {
			return null;
		}
		$stamp = get_option( Persisted::PARAGRAPH_CARRIED );
		return is_array( $stamp ) && is_string( $stamp['at'] ?? null ) ? $stamp['at'] : null;
	}

	/** A pass completed: the past is carried as of NOW, by the database's clock. Called by the Recollector. */
	public function settle(): void {
		$now = TranslationRows::databaseNow();
		if ( '' === $now ) {
			return; // no clock, no stamp: an unstamped site carries the past again, which is the safe way to be wrong
		}
		update_option(
			Persisted::PARAGRAPH_CARRIED,
			array(
				'v'  => self::VERSION,
				'at' => $now,
			),
			true
		);
	}

	/** The UNBOUNDED entry — for the seed, the real-DB check and a restored post, which say what they mean. */
	public function carryPost( \WP_Post $post ): int {
		if ( ! is_string( $post->post_content ) || '' === $post->post_content ) {
			return 0;
		}
		return $this->carryBlocks( parse_blocks( $post->post_content ) );
	}

	/**
	 * @param array<int|string,mixed> $blocks
	 * @param string|null             $since   null carries the past; a stamp carries only a language with a piece written after it
	 * @param string|null             $skipped the stamp a SKIPPED post's past is carried under (skippedSince()): drafts, no lock
	 */
	public function carryBlocks( array $blocks, ?string $since = null, ?string $skipped = null ): int {
		$written = 0;
		foreach ( $blocks as $block ) {
			// A `translate="no"` subtree is nobody's source text (NoTranslate): its paragraphs
			// have no row to carry into, and their runs' old rows are not the page's work.
			if ( ! is_array( $block ) || NoTranslate::block( $block ) ) {
				continue;
			}
			$composed = $this->paragraph->compose( $block );
			if ( null !== $composed ) {
				$written += $this->carry( $block, $composed, $since, $skipped );
				continue; // the runs are inside; nothing below is walked as its own unit
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$written += $this->carryBlocks( $block['innerBlocks'], $since, $skipped );
			}
		}
		return $written;
	}

	/**
	 * The composed rows a tree holds — for a caller that needs to reset them before
	 * carrying (the fixtures' seed) or to count them (a check).
	 *
	 * @param array<int,mixed> $blocks
	 * @return array<int,string>
	 */
	public function composedHashes( array $blocks ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || NoTranslate::block( $block ) ) {
				continue;
			}
			$composed = $this->paragraph->compose( $block );
			if ( null !== $composed ) {
				$unit = $this->extractor->unit( $composed['html'] );
				if ( null !== $unit ) {
					$out[] = (string) $unit['hash'];
				}
				continue;
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$out = array_merge( $out, $this->composedHashes( $block['innerBlocks'] ) );
			}
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $block
	 * @param array{html:string,runs:array<int,array{path:string,text:string,lead:string,trail:string,index:int|null}>,tags:array<int,string>} $composed
	 */
	private function carry( array $block, array $composed, ?string $since = null, ?string $skipped = null ): int {
		$whole = $this->extractor->unit( $composed['html'] );
		if ( null === $whole ) {
			return 0;
		}
		$whole_hash = (string) $whole['hash'];

		// The runs' own identities — exactly what the per-run walker stored.
		$by_path = array();
		foreach ( $composed['runs'] as $run ) {
			$unit = $this->extractor->unit( $run['text'] );
			if ( null === $unit ) {
				// A ROWLESS RUN — a lone `.` after a bold, a `«`. It never had a row,
				// so it has nothing to carry and no hash to look up: its source bytes
				// go into the composed translation untouched (the composer's `textFor`
				// answers null for a path nobody named). Refusing the whole paragraph
				// here would leave every sentence that ends after a mark uncarried.
				continue;
			}
			$by_path[ $run['path'] ] = (string) $unit['hash'];
		}
		$run_hashes = array_values( array_unique( $by_path ) );

		// THE LOCK FIRST. A paragraph whose every run is «serve source» is usually
		// one nobody ever translated — that is what the lock is for — so the decision
		// cannot wait behind «is there anything to carry»: otherwise its composed row
		// comes out unlocked and untranslated, the shape the AI queue translates.
		$source_locked = array_fill_keys( $this->tm->sources()->lockedAmong( $run_hashes, '' ), true );
		$all_locked    = count( $source_locked ) === count( $run_hashes );

		// The composed row is upserted by the source collector a moment earlier in
		// the closure; from the seed, or from a check, it may not be — so make sure,
		// idempotently, with the producer that owns paragraphs. Only before the first
		// write of THIS call: the carry runs on every save, and a save that carries
		// nothing writes nothing.
		$prepared = false;
		$prepare  = function () use ( &$prepared, $whole_hash, $whole ): void {
			if ( ! $prepared ) {
				$this->tm->sources()->upsertSource( $whole_hash, (string) $whole['skeleton'], false, Producer::POST );
				$prepared = true;
			}
		};

		// THE LOCK belongs to carrying the PAST: after the stamp a person may have
		// unlocked the composed row on purpose, and nothing re-locks it — not even while
		// carrying a skipped post's past on a site that settled since.
		$lock_the_whole = $all_locked && null === $since && null === $skipped;

		$texts = $this->tm->rows()->translationsForHashes( $run_hashes );
		if ( array() === $texts ) {
			if ( $lock_the_whole ) {
				$prepare();
				$this->tm->sources()->setLocked( array( $whole_hash ), true );
			}
			return 0; // nothing was ever translated here: nothing to carry, nothing to invent
		}
		$langs = array();
		foreach ( $texts as $per_lang ) {
			foreach ( array_keys( $per_lang ) as $lang ) {
				$langs[ (string) $lang ] = true;
			}
		}
		$never = array(); // runs with a translation in NO language: names
		foreach ( $run_hashes as $hash ) {
			if ( ! isset( $texts[ $hash ] ) || array() === $texts[ $hash ] ) {
				$never[ $hash ] = true;
			}
		}

		$already = $this->tm->rows()->translationsForHashes( array( $whole_hash ) )[ $whole_hash ] ?? array();
		// When each piece's translation was written — asked only after the stamp, when
		// it is the whole question.
		$written_at = null === $since ? array() : $this->tm->rows()->translationMetaForHashes( $run_hashes );

		if ( $lock_the_whole ) {
			$prepare();
			$this->tm->sources()->setLocked( array( $whole_hash ), true );
		}

		$written = 0;
		foreach ( array_keys( $langs ) as $lang ) {
			if ( isset( $already[ $lang ] ) ) {
				continue; // never over a later hand
			}
			$rows      = $this->tm->rows()->rowsForUndo( $run_hashes, $lang );
			$named     = 0; // runs resolved as names: source bytes, and a draft to look at
			$locked_in = 0; // runs resolved by their own source lock: source bytes, by decision
			$newer     = 0; // pieces whose translation was written after the stamp: the evidence
			$older     = 0; // …and pieces from before it, which ride along only as a proposal
			foreach ( $run_hashes as $hash ) {
				if ( isset( $source_locked[ $hash ] ) ) {
					++$locked_in; // its source bytes go in whatever translation it has
					continue;
				}
				if ( isset( $rows[ $hash ] ) && '' !== trim( (string) $rows[ $hash ]['text'] ) ) {
					if ( null !== $since ) {
						// `>=`, THE STAMP'S OWN SECOND INCLUDED: a DATETIME cannot say whether a
						// write in that second came before or after the stamp, and `>` would read
						// an edit made in it as old for ever. Erring towards
						// carrying costs nothing a person did: a composed row that already has
						// a translation is never written over.
						if ( (string) ( $written_at[ $hash ][ $lang ]['updatedAt'] ?? '' ) >= $since ) {
							++$newer;
						} else {
							++$older;
						}
					}
					continue; // translated in this language
				}
				if ( isset( $never[ $hash ] ) ) {
					++$named;
					continue;
				}
				continue 2; // unfinished in this language: nothing is written for it
			}
			if ( null !== $since && 0 === $newer ) {
				continue; // the past was carried, or deliberately left: no piece moved since
			}
			$translated = $this->paragraph->compose(
				$block,
				static function ( string $path ) use ( $by_path, $rows, $source_locked ): ?string {
					$hash = $by_path[ $path ] ?? '';
					if ( isset( $source_locked[ $hash ] ) || ! isset( $rows[ $hash ] ) ) {
						return null; // keep the source bytes
					}
					return (string) $rows[ $hash ]['text'];
				}
			);
			if ( null === $translated ) {
				continue;
			}
			$text = (string) $translated['html'];
			if ( null !== TranslationWrite::guardText( TranslationWrite::verdicts( (string) $whole['skeleton'], $text ) ) ) {
				continue; // by construction impossible; asserted because a write is a write
			}
			$fold = self::fold( array_values( array_intersect_key( $rows, array_fill_keys( $run_hashes, true ) ) ) );
			// A name carried as source bytes, or — after the stamp — an OLD piece riding
			// along with a newer one, or a skipped post's past on a site that settled since:
			// a draft a person approves (THE EDGE, class docblock).
			$review = ( $named > 0 || $older > 0 || null !== $skipped ) ? TranslationMemory::REVIEW_DRAFT : $fold['review'];
			$prepare();
			// Only where the composed row is STILL absent: «never over a later hand» was checked
			// above, and an AI translation may have landed since.
			if ( $this->tm->writer()->setTranslation( $whole_hash, $lang, $text, $fold['origin'], $review, $fold['ai_model'], null, TranslationMemory::WRITE_IF_ABSENT ) ) {
				++$written;
				$this->holes += $named + $locked_in;
				// «Human only» on the composed translation when a run was, or when it
				// holds a locked run's source bytes that no verb may rewrite.
				if ( $fold['locked'] || ( $locked_in > 0 && ! $all_locked ) ) {
					$this->tm->writer()->setTranslationLocked( $whole_hash, $lang, true );
				}
			}
		}
		return $written;
	}

	/**
	 * THE FOLD of N per-run states into one — always the lowest.
	 *
	 * @param array<int,array{text:string,origin:string,review:string,locked:bool,ai_model:string|null}> $rows
	 * @return array{origin:string,review:string,ai_model:string|null,locked:bool}
	 */
	public static function fold( array $rows ): array {
		$review   = TranslationMemory::REVIEW_APPROVED;
		$origin   = TranslationMemory::ORIGIN_HUMAN;
		$ai_model = null;
		$locked   = false;
		$any_ai   = false;
		foreach ( $rows as $row ) {
			if ( TranslationMemory::REVIEW_DRAFT === $row['review'] ) {
				$review = TranslationMemory::REVIEW_DRAFT;
			} elseif ( TranslationMemory::REVIEW_AUTO === $row['review'] && TranslationMemory::REVIEW_DRAFT !== $review ) {
				$review = TranslationMemory::REVIEW_AUTO;
			}
			if ( TranslationMemory::ORIGIN_AI === $row['origin'] ) {
				$any_ai = true;
			} elseif ( TranslationMemory::ORIGIN_HUMAN !== $row['origin'] && TranslationMemory::ORIGIN_HUMAN === $origin ) {
				$origin = (string) $row['origin'];
			}
			// Which machine the composed row names: the engine beats the agent's `mcp` label, so
			// a paragraph with one agent run names the model; the first engine model wins.
			$row_model = ( null !== $row['ai_model'] && '' !== $row['ai_model'] ) ? (string) $row['ai_model'] : null;
			if ( null !== $row_model && ( null === $ai_model || TranslationMemory::MODEL_MCP === $ai_model ) ) {
				if ( null === $ai_model || TranslationMemory::MODEL_MCP !== $row_model ) {
					$ai_model = $row_model;
				}
			}
			if ( ! empty( $row['locked'] ) ) {
				$locked = true;
			}
		}
		if ( $any_ai ) {
			$origin = TranslationMemory::ORIGIN_AI;
		}
		return array(
			'origin'   => $origin,
			'review'   => $review,
			'ai_model' => TranslationMemory::ORIGIN_AI === $origin ? $ai_model : null,
			'locked'   => $locked,
		);
	}
}
