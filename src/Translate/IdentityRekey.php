<?php
/**
 * The identity re-key (L14678, L14899): rows keyed on md5 of the skeleton with attributes move to the identity
 * form's key, with translations, locks, memberships and every stamp that remembers it.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\Recollector;
use ZeroLingua\Core\Upgrader;
use ZeroLingua\Frontend\DynamicFields;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\TranslationRows;

final class IdentityRekey {

	/** Candidate rows read per query. */
	private const CHUNK = 200;

	/** Term meta that holds ONE hash per row — the terms' claim. */
	private const TERM_HASH_KEYS = array(
		TermRoutesCollector::NAME_HASH_META,
		TaxonomyTranslator::DESC_HASH_META,
		TaxonomyTranslator::STRINGS_META,
	);

	/** Options whose value remembers hashes, as keys or as values. */
	private const HASH_OPTIONS = array(
		Persisted::SITESTRINGS_STAMP,
		Persisted::LOOPS_STAMP,
		Persisted::OPTION_FIELD_HASHES,
		Persisted::FIELD_LABEL_HASHES,
		Persisted::CODE_STRINGS,
		// group => hash. Persisted::TEXT_GATE is NOT here, on purpose: it is keyed by the
		// texts themselves (msgids, skeletons), which a change of the content key's rule
		// does not move — its readers hash them again with the rule of the day.
		Persisted::CODE_GROUPS,
		Persisted::WOO_ATTRIBUTE_LABELS,
		Persisted::BRICKS_FILTER_LABELS,
		Persisted::WOO_SETTINGS_TEXTS,
	);

	/**
	 * How many times a row may fail to move before it is GIVEN UP — named in Persisted::IDENTITY_REKEY and in the
	 * log, and not standing between the pass and its posts.
	 */
	public const MAX_TRIES = 3;

	/**
	 * What the last runs did, for a caller that reports.
	 *
	 * @var array{rows:int,moved:int,merged:int,set_aside:int,memberships:int,stamps:int,unprovable:int,duplicates:int,failed:int,given_up:int}
	 */
	public array $counts = array(
		'rows'        => 0,
		'moved'       => 0,
		'merged'      => 0,
		'set_aside'   => 0,
		'memberships' => 0,
		'stamps'      => 0,
		'unprovable'  => 0,
		'duplicates'  => 0,
		'failed'      => 0,
		'given_up'    => 0,
	);

	/**
	 * @param \Closure(array<int,array{hash:string,source_text:string}>):array<int,array{hash:string,source_text:string}>|null $scope
	 *        narrows the candidate rows a scan or a probe acts on — for a check that must
	 *        measure run() and probe() on its own rows without migrating the rest of the
	 *        site. The cursor and «the scan is done» still follow every row read. Null
	 *        (the plugin's wiring): every candidate.
	 */
	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly StringMembership $membership,
		private readonly Hasher $hasher,
		private readonly ?\Closure $scope = null
	) {}

	/**
	 * @param array<int,array{hash:string,source_text:string}> $rows
	 * @return array<int,array{hash:string,source_text:string}>
	 */
	private function scoped( array $rows ): array {
		return null === $this->scope ? $rows : array_values( (array) ( $this->scope )( $rows ) );
	}

	/** Move what has to move until the scan is done or the deadline passes; at least one chunk runs. */
	public function run( float $deadline ): bool {
		// NOT BEFORE THE SCHEMA IS CURRENT (Upgrader::schemaReady): the move reads and
		// writes columns only the current DDL has. «Not done», and nothing counted.
		if ( ! Upgrader::schemaReady() ) {
			return false;
		}
		$after = self::state()['after'];
		if ( '' === $after && '' === self::state()['started'] ) {
			// A scan begins: what the probe will later read as «already looked at» is
			// whatever was written before this moment — and what it could not prove is
			// counted again from nothing.
			self::saveState(
				array(
					'started'         => TranslationRows::databaseNow(),
					'unprovable'      => array(),
					'unprovable_more' => 0,
					'duplicates'      => array(),
					'duplicates_more' => 0,
				)
			);
		}
		do {
			$rows  = $this->tm->rekeys()->rekeyCandidates( $after, self::CHUNK );
			$given = self::givenUp();
			$map   = array();
			foreach ( $this->scoped( $rows ) as $row ) {
				$hash = (string) $row['hash'];
				if ( isset( $given[ $hash ] ) ) {
					continue;
				}
				$new = $this->newKey( $hash, (string) $row['source_text'] );
				if ( null !== $new ) {
					$map[ $hash ] = $new;
				}
			}
			if ( array() !== $map && ! $this->apply( $map ) ) {
				return false; // the schema moved under the chunk: the cursor stays where it was
			}
			if ( array() !== $rows ) {
				$after = (string) $rows[ count( $rows ) - 1 ]['hash'];
			}
			$scanned = count( $rows ) < self::CHUNK;
			self::saveState( array( 'after' => $scanned ? '' : $after ) + $this->unprovableState() );
			if ( $scanned ) {
				while ( array() !== ( $retry = self::retryable() ) && microtime( true ) < $deadline ) {
					if ( ! $this->apply( $retry ) ) {
						return false;
					}
				}
				if ( array() !== self::retryable() ) {
					return false;
				}
				// DONE: the rollback probe starts from the moment this scan began.
				$state = self::state();
				self::saveState(
					array(
						'since'     => '' !== $state['started'] ? $state['started'] : TranslationRows::databaseNow(),
						'started'   => '',
						'abandoned' => '',
					)
				);
				self::refreshSummary( $this->tm );
				self::purgeIfOwed( $this->tm );
				return true;
			}
		} while ( microtime( true ) < $deadline );
		return false;
	}

	/**
	 * One purge for the whole re-key: a moved row's old key reads as site-wide to the page-cache
	 * listener, so each request would purge everything. Moves only record that a purge is owed;
	 * it fires when the scan is done, or when the pass ends without it (Core\Plugin).
	 */
	public static function purgeIfOwed( TranslationMemory $tm ): void {
		if ( ! self::state()['purge'] ) {
			return;
		}
		self::saveState( array( 'purge' => false ) );
		$tm->rekeys()->purgeEverything();
	}

	/** @return array{unprovable:array<string,true>,unprovable_more:int,duplicates:array<string,string>,duplicates_more:int} the ledger's unprovable rows and older duplicates with this run's added */
	private function unprovableState(): array {
		$state = self::state();
		$known      = $state['unprovable'];
		$more       = $state['unprovable_more'];
		$twins      = $state['duplicates'];
		$twins_more = $state['duplicates_more'];
		foreach ( $this->unprovable as $hash => $source_text ) {
			$hash = (string) $hash;
			if ( isset( $known[ $hash ] ) ) {
				continue;
			}
			// AN OLDER COPY IS COUNTED WHERE IT IS NAMED. newKey() raised `unprovable` before the
			// scan could know (it stays a pure answer for the import and the probe); the count
			// moves here, with the copy — the one the ledger names already, or the one found now —
			// so what the run reports agrees with the ledger and the notice.
			if ( isset( $twins[ $hash ] ) ) {
				$this->countDuplicate();
				continue;
			}
			$current = $this->twinOf( $hash, (string) $source_text );
			if ( null !== $current ) {
				$this->countDuplicate();
				if ( count( $twins ) < self::UNPROVABLE_NAMED ) {
					$twins[ $hash ] = $current;
				} else {
					++$twins_more;
				}
				continue;
			}
			if ( count( $known ) < self::UNPROVABLE_NAMED ) {
				$known[ $hash ] = true;
			} else {
				++$more;
			}
		}
		$this->unprovable = array();
		return array(
			'unprovable'      => $known,
			'unprovable_more' => $more,
			'duplicates'      => $twins,
			'duplicates_more' => $twins_more,
		);
	}

	/** @var string[] the old keys whose move finished in this object's apply() runs: gone, everything at the new key */
	public array $landed = array();

	/**
	 * Rows another move took away (Translate\HomeRekey) are no longer «keyed in a way the update
	 * could not recognise»: their names go and the notice is recounted. Writes nothing when none was named.
	 *
	 * @param string[] $hashes old keys that are gone
	 */
	public static function forgetNamed( array $hashes, TranslationMemory $tm ): void {
		if ( array() === $hashes ) {
			return;
		}
		$state = self::state();
		$gone  = array_fill_keys( array_map( 'strval', $hashes ), true );
		$known = array_diff_key( $state['unprovable'], $gone );
		$twins = array_diff_key( $state['duplicates'], $gone );
		if ( count( $known ) === count( $state['unprovable'] ) && count( $twins ) === count( $state['duplicates'] ) ) {
			return;
		}
		self::saveState(
			array(
				'unprovable' => $known,
				'duplicates' => $twins,
			)
		);
		self::refreshSummary( $tm );
	}

	/** One row newKey() counted as unprovable is an older copy: its count moves to `duplicates`. */
	private function countDuplicate(): void {
		$this->counts['unprovable'] = max( 0, $this->counts['unprovable'] - 1 );
		++$this->counts['duplicates'];
	}

	/** How many unprovable rows — and, apart, how many older duplicates — the ledger names by hash; past it, only counted. */
	private const UNPROVABLE_NAMED = 500;

	/** @var array<string,string> the rows newKey() could not prove in this object's reads, hash => their source text, not yet in the ledger */
	private array $unprovable = array();

	/**
	 * Rows keyed neither way that are only an older copy of a row keyed the current way (L23354): hash => the key
	 * those bytes are served under.
	 *
	 * @return array{rows:array<string,string>,more:int}
	 */
	public static function duplicates(): array {
		$state = self::state();
		return array(
			'rows' => $state['duplicates'],
			'more' => $state['duplicates_more'],
		);
	}

	/**
	 * The rows the scan found keyed neither the old way nor the new one, and left where they are: their hashes (up
	 * to UNPROVABLE_NAMED) and how many more. Counted per scan, so a row is named once however many runs read it.
	 *
	 * @return array{hashes:array<int,string>,more:int}
	 */
	public static function unprovable(): array {
		$state = self::state();
		return array(
			'hashes' => array_keys( $state['unprovable'] ),
			'more'   => $state['unprovable_more'],
		);
	}

	/** When the scan that was ABANDONED began — '' when none was. */
	public static function abandoned(): string {
		return self::state()['abandoned'];
	}

	/**
	 * The rows the re-key could not move, old hash => {new, tries, why}: those still
	 * being retried and those given up (tries at MAX_TRIES).
	 *
	 * @return array<string,array{new:string,tries:int,why:string}>
	 */
	public static function failures(): array {
		$failed = self::state()['failed'];
		$out    = array();
		foreach ( $failed as $old => $entry ) {
			if ( is_array( $entry ) ) {
				$out[ (string) $old ] = array(
					'new'   => (string) ( $entry['new'] ?? '' ),
					'tries' => (int) ( $entry['tries'] ?? 0 ),
					'why'   => (string) ( $entry['why'] ?? '' ),
				);
			}
		}
		return $out;
	}

	/** @return array<string,true> the old hashes given up on */
	public static function givenUp(): array {
		$out = array();
		foreach ( self::failures() as $old => $entry ) {
			if ( $entry['tries'] >= self::MAX_TRIES ) {
				$out[ $old ] = true;
			}
		}
		return $out;
	}

	/** @return array<string,string> old => new, the failures still worth another try */
	private static function retryable(): array {
		$out = array();
		foreach ( self::failures() as $old => $entry ) {
			if ( $entry['tries'] < self::MAX_TRIES && '' !== $entry['new'] ) {
				$out[ $old ] = $entry['new'];
			}
		}
		return $out;
	}

	/**
	 * The rollback probe (Core\Recollector::probeIfDue): how many rows written since the last
	 * completed scan are keyed the old way. Given-up rows are not evidence. None found: the
	 * watermark moves to now. One read of the rows inserted since the watermark.
	 */
	public function probe(): int {
		$state = self::state();
		$now   = TranslationRows::databaseNow();
		$given = self::givenUp();
		$found = 0;
		$after = '';
		// A scan that began and never ended (the pass gave the re-key up): what it did not reach
		// is named, never evidence of a rollback, so the watermark is that scan's start.
		$since = $state['since'];
		if ( '' !== $state['started'] ) {
			$since = $state['started'] > $since ? $state['started'] : $since;
			if ( $state['abandoned'] !== $state['started'] ) {
				self::saveState( array( 'abandoned' => $state['started'] ) );
				self::refreshSummary( $this->tm );
			}
		}
		do {
			$rows = $this->tm->rekeys()->rekeyCandidatesSince( $since, $after, self::CHUNK );
			if ( array() !== $rows ) {
				$after = (string) $rows[ count( $rows ) - 1 ]['hash'];
			}
			foreach ( $this->scoped( $rows ) as $row ) {
				// A row GIVEN UP is named already; counting it would arm a whole pass every
				// PROBE_INTERVAL for a row that pass cannot move either.
				$hash = (string) $row['hash'];
				if ( ! isset( $given[ $hash ] ) && null !== $this->newKey( $hash, (string) $row['source_text'] ) ) {
					++$found;
				}
			}
		} while ( 0 === $found && count( $rows ) === self::CHUNK );
		if ( 0 === $found && '' !== $now ) {
			self::saveState( array( 'since' => $now ) );
		}
		return $found;
	}

	/** @return array{after:string,failed:array<string,mixed>,started:string,since:string,abandoned:string,unprovable:array<string,true>,unprovable_more:int,duplicates:array<string,string>,duplicates_more:int,purge:bool} */
	private static function state(): array {
		$state = get_option( Persisted::IDENTITY_REKEY, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'after'           => is_string( $state['after'] ?? null ) ? $state['after'] : '',
			'failed'          => is_array( $state['failed'] ?? null ) ? $state['failed'] : array(),
			// When the scan in flight began, and when the last completed one did — the
			// rollback probe's watermark (probe()), in the database's clock.
			'started'         => is_string( $state['started'] ?? null ) ? $state['started'] : '',
			'since'           => is_string( $state['since'] ?? null ) ? $state['since'] : '',
			// When the scan the pass gave up began (abandoned()), '' for none.
			'abandoned'       => is_string( $state['abandoned'] ?? null ) ? $state['abandoned'] : '',
			// What the scan could not prove (unprovable()): hash => true, and how many more.
			'unprovable'      => is_array( $state['unprovable'] ?? null ) ? array_fill_keys( array_map( 'strval', array_keys( $state['unprovable'] ) ), true ) : array(),
			'unprovable_more' => (int) ( $state['unprovable_more'] ?? 0 ),
			// …and apart from them, the older duplicates (duplicates()): hash => the current key.
			'duplicates'      => is_array( $state['duplicates'] ?? null ) ? array_combine( array_map( 'strval', array_keys( $state['duplicates'] ) ), array_map( 'strval', $state['duplicates'] ) ) : array(),
			'duplicates_more' => (int) ( $state['duplicates_more'] ?? 0 ),
			// A move landed since the last purge: one is owed (purgeIfOwed()).
			'purge'           => ! empty( $state['purge'] ),
		);
	}

	/** @param array<string,mixed> $changes */
	private static function saveState( array $changes ): void {
		update_option( Persisted::IDENTITY_REKEY, array_merge( self::state(), $changes ), false );
	}

	/** Its name among the steps before the first post of the re-collect pass (Core\Plugin). */
	public const STEP = 'rekey';

	/**
	 * Has the re-key still to run on this site? Asked by the serve path before it looks a missed
	 * string up under its old key (TranslationMemory::translateRow()), so translated pages do not
	 * show source until an administrator opens wp-admin. Free on a settled site (Recollector::owes()).
	 */
	public static function pending(): bool {
		return Recollector::owes( self::STEP );
	}

	/**
	 * THE KEY THE OLD RULE GAVE THIS SKELETON — md5 of its bytes, attributes and all — or null when that is its
	 * key now too (a skeleton with no attribute on an inline tag).
	 */
	public static function oldKey( string $skeleton ): ?string {
		$old = md5( $skeleton );
		return ( new Hasher() )->hash( $skeleton ) === $old ? null : $old;
	}

	/** The key this row must move to, or null: already current, or not provably keyed the old way (counted). */
	public function newKey( string $hash, string $source_text ): ?string {
		$forms = array( $source_text );
		if ( trim( $source_text ) !== $source_text ) {
			$forms[] = trim( $source_text );
		}
		foreach ( $forms as $skeleton ) {
			if ( $this->hasher->hash( $skeleton ) === $hash ) {
				return null;
			}
		}
		foreach ( $forms as $skeleton ) {
			if ( md5( $skeleton ) === $hash ) {
				return $this->hasher->hash( $skeleton );
			}
		}
		++$this->counts['unprovable'];
		$this->unprovable[ $hash ] = $source_text;
		return null;
	}

	/** AN OLDER COPY? */
	private function twinOf( string $hash, string $source_text ): ?string {
		$current = array();
		foreach ( array_unique( array( $source_text, trim( $source_text ) ) ) as $skeleton ) {
			$current[ $this->hasher->hash( $skeleton ) ] = $this->hasher->hash( $skeleton );
			$current[ md5( $skeleton ) ]                 = $this->hasher->hash( $skeleton );
		}
		$twin = $this->tm->rekeys()->identicalSourceAmong( $hash, $source_text, array_keys( $current ) );
		return null === $twin ? null : $current[ $twin ];
	}

	/**
	 * One chunk's moves: stamps, then rows, each row one transaction, so a retry starts from the state the first
	 * attempt saw.
	 *
	 * @param array<string,string> $map old hash => new hash
	 * @return bool false when the chunk stopped because the schema is not current
	 */
	public function apply( array $map, bool $remember = true ): bool {
		$this->remapStamps( $map );
		// THE LOSING TEXTS FIRST, for the whole chunk, in one write — and verified: a move
		// whose copy is not in $stored deletes nothing (TranslationMemory::rekey).
		$losers  = $this->tm->setAside()->rekeyLosers( $map );
		$stored  = $this->tm->setAside()->storeSetAside( $losers );
		$failed  = $remember ? self::state()['failed'] : array();
		$before  = count( $failed );
		$landed  = 0;
		$stopped = false;
		foreach ( $map as $old => $new ) {
			$moves_before = $this->counts['moved'] + $this->counts['merged'];
			$why          = $this->move( (string) $old, (string) $new, $stored );
			if ( null === $why ) {
				unset( $failed[ $old ] );
				$this->landed[] = (string) $old;
				$landed += $this->counts['moved'] + $this->counts['merged'] - $moves_before;
				continue;
			}
			if ( ! Upgrader::schemaReady() ) {
				$stopped = true;
				break;
			}
			if ( ! $remember ) {
				++$this->counts['failed'];
				continue;
			}
			$prev           = $failed[ $old ] ?? null;
			$tries          = ( is_array( $prev ) && is_numeric( $prev['tries'] ?? null ) ? (int) $prev['tries'] : 0 ) + 1;
			$failed[ $old ] = array(
				'new'   => (string) $new,
				'tries' => $tries,
				'why'   => substr( $why, 0, 300 ),
			);
			if ( $tries >= self::MAX_TRIES ) {
				++$this->counts['given_up'];
				error_log( sprintf( '[ZeroLingua] Identity re-key: %s could not be moved to %s after %d tries and is given up (%s). It is named in the %s option; the rest of the pass goes on.', $old, $new, $tries, $why, Persisted::IDENTITY_REKEY ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a translation that stays under a key nothing asks for is a defect somebody has to see.
			} else {
				++$this->counts['failed'];
			}
		}
		$changes = ( $remember ? array( 'failed' => $failed ) : array() ) + ( $landed > 0 ? array( 'purge' => true ) : array() );
		if ( array() !== $changes ) {
			self::saveState( $changes );
		}
		if ( array() !== $losers || count( $failed ) !== $before || $this->counts['given_up'] > 0 ) {
			self::refreshSummary( $this->tm );
		}
		if ( $stopped ) {
			error_log( '[ZeroLingua] Identity re-key: a move failed while the database schema is not current (another request is still upgrading it); nothing was counted against the row, and the re-key waits for the schema.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a pass that stops needs saying.
		}
		return ! $stopped;
	}

	/**
	 * What wp-admin says about the re-key (Admin\IdentityNotice): texts set aside and
	 * rows given up, recounted, with the pair an administrator dismissed kept. Written
	 * only when a chunk set something aside or the ledger moved, and by the CLI verbs.
	 */
	public static function refreshSummary( TranslationMemory $tm ): void {
		$now        = get_option( Persisted::IDENTITY_NOTICE, array() );
		$now        = is_array( $now ) ? $now : array();
		$counts     = $tm->setAside()->setAsideCounts();
		$unprovable = self::unprovable();
		update_option(
			Persisted::IDENTITY_NOTICE,
			array(
				// The texts two old keys of one sentence set aside, and — apart, because they
				// ask something else of a person — the translations that no longer fit their
				// source's markup (Translate\MarkupSetAside).
				'aside'      => $counts['all'] - $counts['markup'],
				'unfit'      => $counts['markup'],
				'lost'       => count( self::givenUp() ),
				'unprovable' => count( $unprovable['hashes'] ) + $unprovable['more'],
				'stopped'    => '' !== self::abandoned(),
				'dismissed'  => (string) ( $now['dismissed'] ?? '' ),
			),
			true
		);
	}

	/**
	 * One row's move, all or nothing. Null when the old row is gone and everything it
	 * held is at the new key; otherwise why not — the transaction rolled back.
	 *
	 * @param array<string,true> $stored the set-aside copies the chunk stored (TranslationMemory::storeSetAside)
	 */
	private function move( string $old, string $new, array $stored = array() ): ?string {
		global $wpdb;
		$transaction = false !== $wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$moved       = null;
		$members     = null;
		$forgot      = false;
		try {
			$moved = $this->tm->rekeys()->rekey( $old, $new, $stored );
			$why   = $moved['failed'];
			if ( '' === $why ) {
				$members = $this->membership->moveHash( $old, $new );
				$why     = null === $members ? 'a membership did not move' : '';
			}
			if ( '' === $why ) {
				$forgot = $this->tm->rekeys()->forgetRekeyed( $old );
				// forgetRekeyed() answers false both when it refused and when there was no
				// row left to delete; only the second is a finished move.
				$why = ( ! $forgot && $this->tm->sources()->sourceExists( $old ) ) ? 'the old source row is still referenced: a translation or a membership points at it' : '';
			}
		} catch ( \Throwable $e ) {
			$why = 'the move threw: ' . $e->getMessage();
		}
		if ( '' !== $why || null === $moved ) {
			if ( $transaction ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			$this->tm->rekeys()->forgetMoved( array( $old, $new ) );
			return '' !== $why ? $why : 'the move did not run';
		}
		if ( $transaction ) {
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		// THE CACHES ARE TOLD AFTER THE COMMIT, never inside the transaction. Forgotten
		// before it, a render on another connection could read the rows as they were —
		// nothing at the new key yet — and write that miss back into a persistent object
		// cache for a day, over a translation that had just moved there.
		$this->tm->rekeys()->forgetMoved( array( $old, $new ) );
		$this->counts['moved']       += $moved['moved'];
		$this->counts['merged']      += $moved['merged'];
		$this->counts['set_aside']   += $moved['set_aside'];
		$this->counts['memberships'] += (int) $members;
		$this->counts['rows']        += $forgot ? 1 : 0;
		return null;
	}

	/**
	 * Every stored stamp that remembers an old key, told the new one.
	 *
	 * @param array<string,string> $map
	 */
	private function remapStamps( array $map ): void {
		global $wpdb;
		$olds = array_keys( $map );
		$in   = implode( ', ', array_fill( 0, count( $olds ), '%s' ) );

		// THE TERMS' CLAIM, one hash per meta row — through the API, never $wpdb: the
		// write hooks on term meta are how other readers of that claim stay in step.
		$keys = implode( ', ', array_fill( 0, count( self::TERM_HASH_KEYS ), '%s' ) );
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT term_id, meta_key, meta_value FROM {$wpdb->termmeta} WHERE meta_key IN ({$keys}) AND meta_value IN ({$in})", ...array_merge( self::TERM_HASH_KEYS, $olds ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			$term = (int) $row['term_id'];
			$key  = (string) $row['meta_key'];
			$old  = (string) $row['meta_value'];
			$new  = $map[ $old ];
			if ( in_array( $new, array_map( static fn( mixed $v ): string => is_scalar( $v ) ? (string) $v : '', (array) get_term_meta( $term, $key, false ) ), true ) ) {
				delete_term_meta( $term, $key, $old ); // the term already claims the new key: one row, not two
			} else {
				update_term_meta( $term, $key, $new, $old );
			}
			++$this->counts['stamps'];
		}

		// THE DYNAMIC-FIELD STAMPS: one list of hashes per post, term or user — updated with
		// its exact previous value so an object holding two rows of the stamp keeps each apart.
		$likes = implode( ' OR ', array_fill( 0, count( $olds ), 'meta_value LIKE %s' ) );
		$needles = array_map( static fn( string $h ): string => '%' . $wpdb->esc_like( $h ) . '%', $olds );
		foreach ( array(
			'post' => array( $wpdb->postmeta, 'post_id' ),
			'term' => array( $wpdb->termmeta, 'term_id' ),
			'user' => array( $wpdb->usermeta, 'user_id' ),
		) as $type => [ $table, $id_column ] ) {
			$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT {$id_column} AS oid, meta_value FROM {$table} WHERE meta_key = %s AND ({$likes})", DynamicFields::HASHES_META, ...$needles ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$changed = false;
				$prev    = maybe_unserialize( (string) $row['meta_value'] );
				$next    = self::remap( $prev, $map, $changed );
				if ( $changed ) {
					update_metadata( $type, (int) $row['oid'], DynamicFields::HASHES_META, $next, $prev );
					++$this->counts['stamps'];
				}
			}
		}

		// THE OPTIONS that remember hashes, and every pending AI job's list.
		$names = self::HASH_OPTIONS;
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( Persisted::AI_JOB ) . '%' ) ) as $job ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$names[] = (string) $job;
		}
		foreach ( $names as $name ) {
			$value = get_option( $name, null );
			if ( ! is_array( $value ) ) {
				continue;
			}
			$changed = false;
			$next    = self::remap( $value, $map, $changed );
			// A MESSAGE BATCH OUT WITH THE ENGINE IS POSITIONAL: answer i of `chunks[id]` is
			// the translation of hash i (AI\AiTranslator::landBatch). The generic rule folds
			// a list that names one key twice, which would shift every later answer onto the
			// wrong hash — so the chunks keep every position.
			if ( is_array( $next ) && isset( $value['batch']['chunks'] ) && is_array( $value['batch']['chunks'] ) ) {
				$next['batch']['chunks'] = self::remap( $value['batch']['chunks'], $map, $changed, true );
			}
			if ( $changed ) {
				update_option( $name, $next, false );
				++$this->counts['stamps'];
			}
		}
	}

	/**
	 * Old keys → new keys, wherever a hash sits in a stored value: a string equal to an old key, an array key
	 * equal to one.
	 *
	 * @param mixed                $value
	 * @param array<string,string> $map
	 * @return mixed
	 */
	public static function remap( $value, array $map, bool &$changed, bool $positional = false ) {
		if ( is_string( $value ) ) {
			if ( isset( $map[ $value ] ) ) {
				$changed = true;
				return $map[ $value ];
			}
			return $value;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$list = array_is_list( $value );
		$out  = array();
		foreach ( $value as $key => $item ) {
			$item = self::remap( $item, $map, $changed, $positional );
			if ( is_string( $key ) && isset( $map[ $key ] ) ) {
				$changed = true;
				if ( ! array_key_exists( $map[ $key ], $value ) && ! array_key_exists( $map[ $key ], $out ) ) {
					$out[ $map[ $key ] ] = $item;
				}
				continue;
			}
			$out[ $key ] = $item;
		}
		if ( ! $list ) {
			return $out;
		}
		return $positional ? array_values( $out ) : array_values( array_unique( $out, SORT_REGULAR ) );
	}

	/**
	 * «Already translated?» under the key a row still has, while the re-key is owed (L23354): the last question
	 * before the model is paid, so the AI does not pay for a translation the re-key is about to bring.
	 *
	 * @param array<string,string> $sources hash => source text, as sourcesForHashes() reads them
	 * @return array<string,?string> hash => its row's text in $lang under its old key (null: no row there), only hashes with an old key while owed
	 */
	public static function oldTexts( TranslationMemory $tm, array $sources, string $lang ): array {
		$tagged = array_filter( $sources, static fn( string $source ): bool => str_contains( $source, '<' ) );
		if ( array() === $tagged || ! self::pending() ) {
			return array();
		}
		$old = array();
		foreach ( $tagged as $hash => $source ) {
			$key = self::oldKey( $source );
			if ( null !== $key ) {
				$old[ (string) $hash ] = $key;
			}
		}
		if ( array() === $old ) {
			return array();
		}
		$texts = $tm->rows()->rowTexts( array_values( array_unique( $old ) ), $lang );
		return array_map( static fn( string $key ): ?string => $texts[ $key ] ?? null, $old );
	}
}
