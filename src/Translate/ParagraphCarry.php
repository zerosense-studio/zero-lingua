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
		if ( str_contains( $post->post_content, 'wp:etch/' ) ) {
			$this->carryBlocks( parse_blocks( $post->post_content ), $this->sinceFor( (int) $post->ID ), $this->skippedSince( (int) $post->ID ) );
		}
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
		if ( ! is_string( $post->post_content ) || '' === $post->post_content || ! str_contains( $post->post_content, 'wp:etch/' ) ) {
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
		$items = array();
		$this->collectComposed( $blocks, $items );
		if ( array() === $items ) {
			return 0;
		}
		$all_runs   = array();
		$all_wholes = array();
		foreach ( $items as $item ) {
			$all_wholes[ $item['whole_hash'] ] = true;
			foreach ( $item['run_hashes'] as $h ) {
				$all_runs[ $h ] = true;
			}
		}
		$run_list     = array_keys( $all_runs );
		$whole_list   = array_keys( $all_wholes );
		$all_locked   = array() !== $run_list ? array_fill_keys( $this->tm->sources()->lockedAmong( $run_list, '' ), true ) : array();
		$all_run_rows = array() !== $run_list ? $this->tm->rows()->translationRowsForHashes( $run_list ) : array();
		$all_already  = array() !== $all_run_rows ? $this->tm->rows()->translationsForHashes( $whole_list ) : array();
		$primed       = false;
		$written      = 0;
		try {
			foreach ( $items as $item ) {
				$written += $this->carry( $item, $all_locked, $all_run_rows, $all_already, $primed, $whole_list, $since, $skipped );
			}
		} finally {
			if ( $primed ) {
				$this->tm->sources()->unprimeSourceRows( $whole_list );
			}
		}
		return $written;
	}

	/**
	 * @param array<int|string,mixed> $blocks
	 * @param list<array{block:array<string,mixed>,whole:array{skeleton:string,placeholders:array<int,string>,hash:string},whole_hash:string,by_path:array<string,string>,run_hashes:list<string>}> $items
	 */
	private function collectComposed( array $blocks, array &$items ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || NoTranslate::block( $block ) ) {
				continue;
			}
			$composed = $this->paragraph->compose( $block );
			if ( null !== $composed ) {
				$whole = $this->extractor->unit( $composed['html'] );
				if ( null !== $whole ) {
					$by_path = array();
					foreach ( $composed['runs'] as $run ) {
						$unit = $this->extractor->unit( $run['text'] );
						if ( null !== $unit ) {
							$by_path[ $run['path'] ] = (string) $unit['hash'];
						}
					}
					$items[] = array(
						'block'      => $block,
						'whole'      => $whole,
						'whole_hash' => (string) $whole['hash'],
						'by_path'    => $by_path,
						'run_hashes' => array_values( array_unique( $by_path ) ),
					);
				}
				continue;
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$this->collectComposed( $block['innerBlocks'], $items );
			}
		}
	}

	/**
	 * The composed rows a tree holds — for a caller that needs to reset them before
	 * carrying (the fixtures' seed) or to count them (a check).
	 *
	 * @param array<int,mixed> $blocks
	 * @return array<int,string>
	 */
	public function composedHashes( array $blocks ): array {
		$items = array();
		$this->collectComposed( $blocks, $items );
		return array_column( $items, 'whole_hash' );
	}

	/**
	 * @param array{block:array<string,mixed>,whole:array{skeleton:string,placeholders:array<int,string>,hash:string},whole_hash:string,by_path:array<string,string>,run_hashes:list<string>} $item
	 * @param array<string,true>                                                                                                                                                            $all_locked
	 * @param array<string,array<string,array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updatedAt:string}>>                                                      $all_run_rows
	 * @param array<string,array<string,string>>                                                                                                                                            $all_already
	 * @param string[]                                                                                                                                                                      $whole_list
	 */
	private function carry( array $item, array $all_locked, array $all_run_rows, array &$all_already, bool &$primed, array $whole_list, ?string $since = null, ?string $skipped = null ): int {
		$block      = $item['block'];
		$whole      = $item['whole'];
		$whole_hash = $item['whole_hash'];
		$by_path    = $item['by_path'];
		$run_hashes = $item['run_hashes'];

		$source_locked = array_intersect_key( $all_locked, array_flip( $run_hashes ) );
		$all_is_locked = count( $source_locked ) === count( $run_hashes );

		$prepared = false;
		$prepare  = function () use ( &$prepared, &$primed, $whole_list, $whole_hash, $whole ): void {
			if ( ! $prepared ) {
				if ( ! $primed ) {
					$this->tm->sources()->primeSourceRows( $whole_list );
					$primed = true;
				}
				if ( ! $this->tm->sources()->sourceRowHolds( $whole_hash, (string) $whole['skeleton'], false, Producer::POST ) ) {
					$this->tm->sources()->upsertSource( $whole_hash, (string) $whole['skeleton'], false, Producer::POST );
				}
				$prepared = true;
			}
		};

		$lock_the_whole = $all_is_locked && null === $since && null === $skipped;

		$langs = array();
		$never = array();
		foreach ( $run_hashes as $hash ) {
			$per_lang = $all_run_rows[ $hash ] ?? array();
			if ( array() === $per_lang ) {
				$never[ $hash ] = true;
			} else {
				foreach ( array_keys( $per_lang ) as $lang ) {
					$langs[ (string) $lang ] = true;
				}
			}
		}
		if ( $lock_the_whole ) {
			$prepare();
			$this->tm->sources()->setLocked( array( $whole_hash ), true );
		}
		if ( array() === $langs ) {
			return 0;
		}

		$already = $all_already[ $whole_hash ] ?? array();

		$written = 0;
		foreach ( array_keys( $langs ) as $lang ) {
			if ( isset( $already[ $lang ] ) ) {
				continue;
			}
			$rows      = array();
			$named     = 0;
			$locked_in = 0;
			$newer     = 0;
			$older     = 0;
			foreach ( $run_hashes as $hash ) {
				if ( isset( $source_locked[ $hash ] ) ) {
					++$locked_in;
					continue;
				}
				$row = $all_run_rows[ $hash ][ $lang ] ?? null;
				if ( null !== $row && '' !== trim( (string) $row['text'] ) ) {
					$rows[ $hash ] = $row;
					if ( null !== $since ) {
						if ( (string) $row['updatedAt'] >= $since ) {
							++$newer;
						} else {
							++$older;
						}
					}
					continue;
				}
				if ( isset( $never[ $hash ] ) ) {
					++$named;
					continue;
				}
				continue 2;
			}
			if ( null !== $since && 0 === $newer ) {
				continue;
			}
			$translated = $this->paragraph->compose(
				$block,
				static function ( string $path ) use ( $by_path, $rows, $source_locked ): ?string {
					$hash = $by_path[ $path ] ?? '';
					if ( isset( $source_locked[ $hash ] ) || ! isset( $rows[ $hash ] ) ) {
						return null;
					}
					return (string) $rows[ $hash ]['text'];
				}
			);
			if ( null === $translated ) {
				continue;
			}
			$text = (string) $translated['html'];
			if ( null !== TranslationWrite::guardText( TranslationWrite::verdicts( (string) $whole['skeleton'], $text ) ) ) {
				continue;
			}
			$fold   = self::fold( array_values( $rows ) );
			$review = ( $named > 0 || $older > 0 || null !== $skipped ) ? TranslationMemory::REVIEW_DRAFT : $fold['review'];
			$prepare();
			if ( $this->tm->writer()->setTranslation( $whole_hash, $lang, $text, $fold['origin'], $review, $fold['ai_model'], null, TranslationMemory::WRITE_IF_ABSENT ) ) {
				++$written;
				$all_already[ $whole_hash ][ $lang ] = $text;
				$this->holes += $named + $locked_in;
				if ( $fold['locked'] || ( $locked_in > 0 && ! $all_is_locked ) ) {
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
