<?php
/**
 * What the import's memory, strings and options steps share: the texts WPML left as their
 * source, waiting for another text (asideSame()), the run's last memory step, and what this
 * run last wrote of each row (decideAfter()).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\SetAside;
use ZeroLingua\Store\WriteLog;

final class ImportAside {

	/** @var array<string,array<string,string>> hash => lang => source a copy left as is, waiting for another text (asideSame()) */
	private array $same = array();

	/** @var array<string,array<string,bool>> hash|lang => a text of WPML's => every place that had it keeps it as its own */
	private array $placed = array();

	/** @var array<string,string> hash|lang => a site text left as its source: a place with no words of its own (wait()) */
	private array $loose = array();
	private string $last = ''; // the run's last step that writes the memory: what is left in $same is written there

	/** @var array<string,mixed>|null hash|lang => what this run last wrote of the row (decideAfter()) */
	private ?array $ours = null;

	/** Did the table take the last put()? A row someone changed meanwhile keeps its own text. */
	private bool $stored = true;

	/** A DRY run (Brief, L26853): the steps decide as they import, and what they would write is only kept, in $wet. */
	public bool $dry = false;

	/** @var array<string,array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updated_at?:string}> hash|lang => the row a dry run would leave */
	private array $wet = array();

	public function __construct( private readonly Plan $plan, private readonly TranslationMemory $tm, private readonly WriteLog $log ) {
		foreach ( $plan->same() as $hash => $langs ) {
			$this->same[ $hash ] = array_fill_keys( $langs, $plan->sources()[ $hash ] );
		}
	}

	/** The run's last step that writes the memory (Import::run()). */
	public function lastStep( string $step ): void {
		$this->last = $step;
	}

	/** A text WPML left as its source, waiting for another text. */
	public function wait( string $hash, string $lang, string $source ): void {
		$this->same[ $hash ][ $lang ]  = $source;
		$this->loose[ $hash . '|' . $lang ] = $source;
	}

	/** Does every place WPML had this text in keep it as its own now (writeSlots())? Then nothing of it waits for a person. */
	public function placed( string $hash, string $lang, string $text ): bool {
		return $this->placed[ $hash . '|' . $lang ][ $text ] ?? false;
	}

	/** @return list<string|int> the hashes holding a text that waits */
	public function waiting(): array {
		return array_keys( $this->same );
	}

	/**
	 * The row as the store holds it — or as this dry run would leave it.
	 *
	 * @return array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updated_at?:string}|null
	 */
	public function row( string $hash, string $lang, ?string $slot = null ): ?array {
		$key = $hash . '|' . $lang . ( null !== $slot && '' !== $slot ? '|' . $slot : '' );
		return $this->wet[ $key ] ?? $this->tm->rows()->rowForUndo( $hash, $lang, $slot );
	}

	/** A source the memory needs, unless the run is dry. */
	public function source( string $hash, string $source, ?bool $global = null ): void {
		if ( ! $this->dry ) {
			$this->tm->sources()->upsertSource( $hash, $source, $global ?? array() === $this->tm->rows()->sourcesForHashes( array( $hash ) ), Producer::IMPORT );
		}
	}

	/**
	 * One translation, logged first and written — or, dry, only kept.
	 *
	 * @param array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updated_at?:string}|null $existing
	 * @param array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updated_at?:string}      $after
	 */
	public function put( string $run, string $step, string $hash, string $lang, ?array $existing, array $after, ?string $slot = null ): bool {
		$ref          = $hash . '|' . $lang . ( null !== $slot && '' !== $slot ? '|' . $slot : '' );
		$this->stored = true;
		if ( $this->dry ) {
			$this->wet[ $ref ] = $after;
		} elseif ( ! $this->log->append( $run, $step, 'translation', $ref, $existing, $after ) ) {
			return false;
		} else {
			$this->stored = true === $this->tm->writer()->setTranslation( $hash, $lang, (string) $after['text'], TranslationMemory::ORIGIN_IMPORT, (string) $after['review'], (string) $after['ai_model'], $slot, TranslationMemory::WRITE_IF_SAME, $existing );
		}
		if ( $this->stored ) {
			$this->ours = array( $ref => $after ) + $this->ours( $run ); // mine(), a dry run's too
		}
		return true;
	}

	/**
	 * What a dry run would serve unreviewed, as ImportedUnreviewed counts it: the shared translations, not a place's own words.
	 *
	 * @return array<string,array<string,int>> code => lost|length|original => how many
	 */
	public function unreviewed(): array {
		$out = array();
		foreach ( $this->wet as $key => $after ) {
			$mark = (string) ( $after['ai_model'] ?? '' );
			if ( 1 === substr_count( (string) $key, '|' ) && TranslationMemory::REVIEW_AUTO === $after['review'] && in_array( $mark, array( Import::MODEL, \ZeroLingua\Store\ImportedUnreviewed::BY_LENGTH, \ZeroLingua\Store\ImportedUnreviewed::LONG_ORIGINAL ), true ) ) {
				$lang                = explode( '|', (string) $key, 3 )[1] ?? '';
				$why                 = \ZeroLingua\Store\ImportedUnreviewed::BY_LENGTH === $mark ? 'length' : ( \ZeroLingua\Store\ImportedUnreviewed::LONG_ORIGINAL === $mark ? 'original' : 'lost' );
				$out[ $lang ][ $why ] = ( $out[ $lang ][ $why ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	/**
	 * The translations this run left as DRAFTS, because the page could not serve them (Import::decide(), L28258),
	 * for a person to read: «ca · About us (1217): the translation's first words».
	 *
	 * @return list<string>
	 */
	public function notServed( string $run ): array {
		$out = array();
		foreach ( $this->ours( $run ) as $ref => $after ) {
			if ( ! is_array( $after ) || TranslationMemory::REVIEW_DRAFT !== ( $after['review'] ?? '' ) ) {
				continue;
			}
			[ $hash, $lang ] = explode( '|', (string) $ref, 3 ) + array( '', '' );
			$text            = is_scalar( $after['text'] ?? null ) ? (string) $after['text'] : '';
			$out[]           = $lang . ' · ' . $this->plan->pagesOf( $hash, $lang, $text ) . ': ' . Plan::words( $text );
		}
		return $out;
	}

	/**
	 * Did this run write the row (`hash|lang[|slot]`), and is it still as it left it? Then it may write it again; an
	 * approved row it did not, never (W-03). The log is written before the row, so a write the table refused is in it too.
	 *
	 * @param array<string,mixed>|null $existing
	 */
	public function mine( string $run, string $ref, ?array $existing ): bool {
		$after = $this->ours( $run )[ $ref ] ?? null;
		return is_array( $after ) && null !== $existing && array_intersect_key( $existing, $after ) === $after;
	}

	/** @return array<string,mixed> ref => what this run last wrote of the row, read from its log once */
	private function ours( string $run ): array {
		return $this->ours ??= $this->log->lastAfters( $run, array( 'memory', 'strings', 'options' ), 'translation' );
	}

	/**
	 * A TEXT WPML LEFT AS ITS SOURCE (L25547; Paellas 11-10: a Bricks header's «FAQs» lost to a
	 * Meta Box label's «Preguntes freqüents») is set aside once another text holds the row,
	 * whichever step wrote it; alone at the run's last memory step, it is written (Paellas 20-10).
	 * @param array<string,int> $counts
	 */
	public function asideSame( string $run, string $step, array &$counts ): int {
		$items = array();
		foreach ( $this->same as $hash => $langs ) {
			foreach ( $langs as $lang => $source ) {
				$existing = $this->row( (string) $hash, (string) $lang );
				$decision = Import::decide( $source, $existing, array( $source ), $step === $this->last );
				if ( array() !== $decision['aside'] && $this->placed( (string) $hash, (string) $lang, (string) $source ) ) {
					unset( $this->same[ $hash ][ $lang ] );
				} elseif ( array() !== $decision['aside'] ) {
					$items[] = array( (string) $hash, (string) $lang, $source, null !== $existing ? $existing['text'] : '' );
					unset( $this->same[ $hash ][ $lang ] );
				} elseif ( null !== $decision['write'] && $this->writeSiteText( $run, $step, (string) $hash, $source, (string) $lang, $existing, $decision, $counts ) ) {
					++$counts['written'];
				}
			}
		}
		return $this->storeAside( $run, $step, $items );
	}

	/**
	 * A PLACE'S OWN WORDS (L27125, L28324): where WPML served another text than the shared translation — a menu item, a
	 * builder's element, a post's title, body or field —, that place keeps it. Not over a shared text someone wrote.
	 *
	 * @param array<string,int> $counts
	 */
	public function writeSlots( string $run, string $step, array &$counts, string $default = '' ): int {
		$slotted = $this->plan->slotted();
		if ( array() === $slotted ) {
			return 0;
		}
		$sources = $this->plan->sources();
		return (int) $this->tm->gates()->writingInBulk(
			function () use ( $run, $step, $slotted, $sources, &$counts, $default ): int {
				$written = 0;
				foreach ( $slotted as $hash => $langs ) {
					$source = (string) ( $sources[ $hash ] ?? '' );
					if ( '' === $source ) {
						continue;
					}
					$src_lang = $this->plan->sourceLang( (string) $hash );
					$src_lang = '' !== $src_lang ? $src_lang : $default;
					foreach ( $langs as $lang => $slots ) {
						$generic = $this->row( (string) $hash, (string) $lang );
						if ( null === $generic ) {
							continue;
						}
						$ref    = $hash . '|' . $lang;
						$speak  = static fn( mixed $t ): string => Import::sourceEncoding( $source, is_scalar( $t ) ? (string) $t : '' );
						$theirs = array_map( $speak, array_merge( array( $source ), array_keys( $this->plan->translations()[ $hash ][ $lang ] ?? array() ) ) );
						if ( ! $this->mine( $run, $ref, $generic ) && ( TranslationMemory::ORIGIN_HUMAN === $generic['origin'] || ! in_array( (string) $generic['text'], $theirs, true ) ) ) {
							continue;
						}
						$bare      = array_merge( array_map( $speak, $this->plan->placeless( (string) $hash, (string) $lang ) ), array( $this->loose[ $ref ] ?? null ) );
						$same_lang = LongOriginal::sameLanguage( $src_lang, (string) $lang );
						foreach ( $slots as $slot => $target ) {
							if ( (string) $generic['text'] === Import::sourceEncoding( $source, (string) $target ) ) {
								continue;
							}
							$existing = $this->row( (string) $hash, (string) $lang, (string) $slot );
							$decision = Import::decide( $source, $existing, array( (string) $target ), true, $same_lang, $this->mine( $run, $hash . '|' . $lang . '|' . $slot, $existing ) );
							$own      = $speak( $target );
							$this->placed[ $ref ][ $own ] = ( $this->placed[ $ref ][ $own ] ?? true ) && ! in_array( $own, $bare, true )
								&& in_array( $decision['outcome'], array( 'written', 'same' ), true ) && array() === $decision['aside'];
							if ( null === $decision['write'] || ( null === $existing && $decision['write'] === (string) $generic['text'] ) ) {
								continue;
							}
							$length = $this->plan->byLength( (string) $hash, (string) $lang, (string) $target ); // unreviewed, as in the shared translation
							$review = $length && TranslationMemory::REVIEW_DRAFT !== $decision['review'] ? TranslationMemory::REVIEW_AUTO : $decision['review'];
							$after  = array( 'text' => $decision['write'], 'origin' => TranslationMemory::ORIGIN_IMPORT, 'review' => $review, 'locked' => false, 'ai_model' => $length ? \ZeroLingua\Store\ImportedUnreviewed::BY_LENGTH : $decision['model'] );
							$this->source( (string) $hash, $source, false );
							if ( $this->put( $run, $step, (string) $hash, (string) $lang, $existing, $after, (string) $slot ) && $this->stored ) {
								++$written;
								$counts['slots'] = ( $counts['slots'] ?? 0 ) + 1;
							} else {
								$this->placed[ $ref ][ $own ] = false; // not stored: it is set aside, never lost
							}
						}
					}
				}
				return $written;
			}
		);
	}

	/**
	 * decide() behind the row this run wrote: a later step never overwrites it (L25587), nor does
	 * memory once someone changed it since (Paellas 13-10: a set-aside restored and approved).
	 *
	 * @param array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updated_at?:string}|null $existing
	 * @param list<string>                                                                                        $texts
	 * @return array{outcome:string,write:?string,review:string,model:string,aside:list<string>}
	 */
	public function decideAfter( string $run, string $step, string $hash, string $lang, string $source, ?array $existing, array $texts, bool $same_lang = false ): array {
		$after        = $this->ours( $run )[ $hash . '|' . $lang ] ?? null;
		$hold         = null !== $existing && is_array( $after ) && ( 'memory' !== $step || array_intersect_key( $existing, $after ) !== $after );
		if ( $hold && $existing['text'] === $source && $this->plan->wholeCaption( $hash, $lang ) ) {
			return array( 'outcome' => 'kept', 'aside' => array_values( array_diff( $texts, array( $source ) ) ) ) + Import::decide( $source, $existing, array( $source ) );
		}
		return Import::decide( $source, $existing, array_merge( $hold ? array( $existing['text'] ) : array(), $texts ), false, $same_lang, $this->mine( $run, $hash . '|' . $lang, $existing ) );
	}

	/**
	 * A site-wide text decide() wrote, logged first: a global row (one that exists keeps it).
	 *
	 * @param array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updated_at?:string}|null $existing
	 * @param array{outcome:string,write:?string,review:string,model:string,aside:list<string>}                   $decision
	 * @param array<string,int>                                                                                   $counts
	 */
	public function writeSiteText( string $run, string $step, string $hash, string $source, string $lang, ?array $existing, array $decision, array &$counts ): bool {
		$model = (string) ( $decision['model'] ?? Import::MODEL );
		$after = array( 'text' => (string) $decision['write'], 'origin' => TranslationMemory::ORIGIN_IMPORT, 'review' => $decision['review'], 'locked' => false, 'ai_model' => $model );
		$this->source( $hash, $source );
		if ( ! $this->put( $run, $step, $hash, $lang, $existing, $after ) ) {
			return false;
		}
		if ( TranslationMemory::REVIEW_AUTO === $decision['review'] ) {
			if ( \ZeroLingua\Store\ImportedUnreviewed::LONG_ORIGINAL === $model ) {
				$counts['long_original'] = ( $counts['long_original'] ?? 0 ) + 1;
			} else {
				++$counts['unreviewed'];
			}
		}
		return true;
	}

	/** @param list<array{0:string,1:string,2:string,3:string}> $items hash, language, text set aside, text kept; each logged for the undo */
	public function storeAside( string $run, string $step, array $items ): int {
		$by_name = array();
		foreach ( $items as [ $hash, $lang, $text, $kept ] ) {
			$entry = SetAside::setAsideEntry( array( 'lang' => $lang, 'context' => '', 'text' => $text, 'origin' => TranslationMemory::ORIGIN_IMPORT, 'review' => TranslationMemory::REVIEW_DRAFT, 'locked' => 0, 'updated_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_by' => null ), $hash, $hash, $kept ) + array( 'why' => 'wpml' ); // what WPML served (panel.js asideWhyWords)
			$name = is_scalar( $entry['name'] ?? null ) ? (string) $entry['name'] : '';
			if ( $this->dry || false === get_option( $name, false ) ) {
				$by_name[ $name ] = $entry;
			}
		}
		if ( $this->dry ) {
			return count( $by_name );
		}
		foreach ( $by_name as $name => $entry ) {
			if ( ! $this->log->append( $run, $step, 'set_aside', $name, null, $entry ) ) {
				throw new \RuntimeException( 'The write log refused a set-aside entry; the step stopped before writing it.' ); // Import::run() reports it (W-04)
			}
		}
		return array() === $by_name ? 0 : count( $this->tm->setAside()->storeSetAside( array_values( $by_name ), 'WPML import', 'the WPML text is listed in the import log' ) );
	}
}
