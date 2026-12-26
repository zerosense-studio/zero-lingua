<?php
/**
 * Strings that live in PHP: `zero_lingua_text()` registers a string the first time it renders and serves its
 * approved translation; the text is the key.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Context;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Store\Producer;

final class CodeStrings {

	/** hash => the day it was last seen, so a known string never touches the DB again. */
	private const OPTION = Persisted::CODE_STRINGS;

	/** group => hash => 1: the grouped registrations already written. Never swept. */
	private const GROUPS_OPTION = Persisted::CODE_GROUPS;

	/** Batch signatures (sig => 0 grouped, or day ungrouped), bounded for autoload; ungrouped refreshes inside GRACE_DAYS. */
	private const BATCHES_OPTION     = Persisted::CODE_BATCHES;
	private const BATCH_CAP          = 64;
	private const BATCH_REFRESH_DAYS = 30;

	/** Cron hook for the daily retirement sweep. */
	public const SWEEP_EVENT = Persisted::PRUNE_CODE_STRINGS;

	/** How long a string may go unprinted before it is a candidate for retirement. */
	private const GRACE_DAYS = 90;

	/** Ceiling on how many strings one site may register from code. Not a licensing limit — a blast radius. */
	private const CAP = 500;

	/**
	 * The instance the public function API reads. Published by Plugin::boot() with
	 * Context::publish()'s first-one-wins rule. Nothing inside src/ reads it back.
	 */
	private static ?self $published = null;

	/** @var array<string,int>|null hash => last-seen day, memoized for the request. */
	private ?array $known = null;

	/** @var array<string,string> hash => skeleton, discovered this request. */
	private array $pending = array();

	/** @var array<string,true> hashes seen this request whose last-seen day is stale. */
	private array $touched = array();

	/** @var array<string,array<string,int>>|null group => hash => 1, memoized for the request. */
	private ?array $known_groups = null;

	/** @var array<string,array<string,string>> group => hash => skeleton, registered this request. */
	private array $pending_groups = array();

	/** @var array<string,int>|null sig => 0 (grouped) or day (ungrouped), memoized. */
	private ?array $known_batches = null;
	/** @var array<string,int> batch signatures learned this request. */
	private array $pending_batches = array();

	private bool $reported_cap = false;

	/**
	 * Whether this request has already bound `flush` to `shutdown`. A flag, not "are the
	 * queues empty": that test is order-dependent and once dropped queued strings.
	 */
	private bool $armed_flush = false;

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context,
		private readonly ?TextGate $gate = null
	) {}

	/** The only hooks this class owns; everything else is a direct call from a template. */
	public function register(): void {
		add_action( self::SWEEP_EVENT, array( $this, 'onSweep' ) );
		add_action( 'admin_init', array( self::class, 'arm' ) );
	}

	/** On admin_init, not at plugins_loaded: scheduling asks WooCommerce for its cron intervals, whose names are translated. */
	public static function arm(): void {
		if ( ! wp_next_scheduled( self::SWEEP_EVENT ) ) {
			// A day out: never inside the activation request, and a new site has nothing to sweep.
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::SWEEP_EVENT );
		}
	}

	public function publish(): void {
		self::$published ??= $this;
	}

	public static function published(): ?self {
		return self::$published;
	}

	/**
	 * Register (once) and translate. Returns the source text unchanged whenever there is
	 * nothing better to say. With a $group, served from the group's own rows only, in any
	 * language the gate covers (the default one included).
	 */
	public function translate( string $text, string $group = '' ): string {
		$unit = $this->extractor->unit( $text );
		if ( null === $unit ) {
			// Not language — the same judgement every other collector applies.
			return $text;
		}
		// Registration BEFORE the default-language bail: the string must reach the panel
		// while the site renders in its source language.
		$this->record( $unit, $group );
		if ( '' !== $group ) {
			return null === $this->gate ? $text : ( $this->gate->group( $group, $unit, $text ) ?? $text );
		}
		$said = $this->context->translating() ? ( $this->resolver->translateText( $text, $this->context->code(), false, false, '' ) ?? $text ) : $text;
		PrintedPage::said( (string) $unit['hash'], $said ); // an editor's page looks for it in its scripts too
		return $said;
	}

	/** Register one string without translating it (skips TextGate, Resolver and PrintedPage). */
	public function registerText( string $text, string $group = '' ): void {
		$trimmed = trim( $text );
		if ( '' === $trimmed ) {
			return;
		}
		if ( false === strpbrk( $trimmed, '{[<' ) ) {
			$fast = md5( $trimmed );
			if ( '' !== $group && ( isset( $this->knownGroups()[ $group ][ $fast ] ) || isset( $this->pending_groups[ $group ][ $fast ] ) ) ) {
				return;
			}
			if ( '' === $group && ( isset( $this->knownHashes()[ $fast ] ) || isset( $this->pending[ $fast ] ) ) ) {
				$this->sight( $fast );
				return;
			}
		}
		$unit = $this->extractor->unit( $text );
		if ( null !== $unit ) {
			$this->record( $unit, $group );
		}
	}

	/** @param array{skeleton:string,placeholders:array<int,string>,hash:string} $unit */
	private function record( array $unit, string $group ): void {
		if ( '' !== $group ) {
			$this->queueGroup( $group, (string) $unit['hash'], (string) $unit['skeleton'] );
			return;
		}
		$this->queue( (string) $unit['hash'], (string) $unit['skeleton'] );
		$this->sight( (string) $unit['hash'] );
	}

	/**
	 * Register static strings in one batch without translating them; warm requests skip in O(1).
	 *
	 * @param array<int|string,mixed> $texts
	 */
	public function registerTexts( array $texts, string $group = '' ): void {
		$list = array_values( array_filter( $texts, static fn( $t ): bool => is_string( $t ) && '' !== $t ) );
		if ( array() === $list ) {
			return;
		}
		$sig   = md5( strlen( $group ) . ':' . $group . "\0" . implode( "\0", $list ) );
		$known = $this->knownBatches();
		if ( isset( $this->pending_batches[ $sig ] ) || ( isset( $known[ $sig ] ) && ( '' !== $group || ( self::today() - $known[ $sig ] ) < self::BATCH_REFRESH_DAYS ) ) ) {
			return;
		}
		foreach ( $list as $text ) {
			$this->registerText( $text, $group );
		}
		if ( isset( $known[ $sig ] ) || count( $known ) + count( $this->pending_batches ) < self::BATCH_CAP ) {
			$this->pending_batches[ $sig ] = '' === $group ? self::today() : 0;
			$this->armFlush();
		}
	}

	/** Write what this request learned: new strings and stale last-seen days. Bound to `shutdown` on demand only. */
	public function flush(): void {
		if ( empty( $this->pending ) && empty( $this->touched ) && empty( $this->pending_groups ) && empty( $this->pending_batches ) ) {
			return;
		}
		$pending               = $this->pending;
		$touched               = $this->touched;
		$groups                = $this->pending_groups;
		$batches               = $this->pending_batches;
		$this->pending         = array();
		$this->touched         = array();
		$this->pending_groups  = array();
		$this->pending_batches = array();
			// Disarmed, not spent: a late `shutdown` callback that renders arms its own flush.
		$this->armed_flush = false;

		if ( array() !== $groups ) {
			$this->flushGroups( $groups );
		}
		if ( ! empty( $pending ) || ! empty( $touched ) ) {
			foreach ( $pending as $hash => $skeleton ) {
					// SITE-GLOBAL provenance, a security decision: a template string belongs to no
					// post, so no post's publish capability can vouch for it — approving it takes the
					// editor tier (L26343). The flag is a one-way latch.
				$this->tm->sources()->upsertSource( $hash, $skeleton, true, Producer::CODE );
			}

				// Re-read: another request may have registered strings since this one started.
			$merged = $this->stored();
			$today  = self::today();
			foreach ( array_merge( array_keys( $pending ), array_keys( $touched ) ) as $hash ) {
				$merged[ $hash ] = $today;
			}
			$this->known = $merged;
			update_option( self::OPTION, $merged, false );
		}
		if ( array() !== $batches ) {
			$merged_batches = $this->knownBatches( true );
			foreach ( $batches as $sig => $day ) {
				if ( isset( $merged_batches[ $sig ] ) || count( $merged_batches ) < self::BATCH_CAP ) {
					$merged_batches[ $sig ] = $day;
				}
			}
			$this->known_batches = $merged_batches;
			update_option( self::BATCHES_OPTION, $merged_batches, true );
		}
	}

	/**
	 * Grouped registrations: stamped REGISTERED — never CODE, the one producer the sweep may
	 * delete — and remembered in the groups' own option, outside the sweep's index.
	 *
	 * @param array<string,array<string,string>> $groups group => hash => skeleton
	 */
	private function flushGroups( array $groups ): void {
		$merged = $this->storedGroups();
		foreach ( $groups as $group => $hashes ) {
			foreach ( $hashes as $hash => $skeleton ) {
				// SITE-GLOBAL, for flush()'s reason: a template string belongs to no post.
				$this->tm->sources()->upsertSource( (string) $hash, $skeleton, true, Producer::REGISTERED );
				$merged[ (string) $group ][ (string) $hash ] = 1;
			}
		}
		$this->known_groups = $merged;
		update_option( self::GROUPS_OPTION, $merged, false );
	}

	/** Cron entry point: an action callback returns nothing; sweep() returns its count. */
	public function onSweep(): void {
		$this->sweep();
	}

	/**
	 * Retire code strings nothing has printed in GRACE_DAYS. This chooses CANDIDATES;
	 * TranslationMemory::forgetUnusedSources() decides in SQL what may go.
	 */
	public function sweep(): int {
		$known = $this->stored();
		$stale = array();
		$today = self::today();
		foreach ( $known as $hash => $seen ) {
			if ( $today - $seen >= self::GRACE_DAYS ) {
				$stale[] = $hash;
			}
		}
		if ( empty( $stale ) ) {
			return 0;
		}

		$deleted = $this->tm->removal()->forgetUnusedSources( $stale );
		if ( $deleted > 0 ) {
			// A deleted source row fires no purge; tell the HTML seam's memo directly.
			\ZeroLingua\Seam\PassMemo::stale();
		}

			// Survivors stay in the index; deleted ones re-register if printed again.
		$survivors = $this->tm->rows()->sourcesForHashes( $stale );
		foreach ( $stale as $hash ) {
			if ( ! isset( $survivors[ $hash ] ) ) {
				unset( $known[ $hash ] );
			}
		}
		$this->known = $known;
		update_option( self::OPTION, $known, false );

		return $deleted;
	}

	private function queue( string $hash, string $skeleton ): void {
		$known = $this->knownHashes();
		if ( isset( $known[ $hash ] ) || isset( $this->pending[ $hash ] ) ) {
			return;
		}
		if ( count( $known ) + count( $this->pending ) >= self::CAP ) {
			$this->reportCap();
			return;
		}
		$this->armFlush();
		$this->pending[ $hash ] = $skeleton;
	}

	/** queue()'s twin for a grouped registration: once per (group, hash), bounded by the same ceiling, flushed by the same shutdown write. */
	private function queueGroup( string $group, string $hash, string $skeleton ): void {
		$known_groups = $this->knownGroups();
		if ( isset( $known_groups[ $group ][ $hash ] ) || isset( $this->pending_groups[ $group ][ $hash ] ) ) {
			return;
		}
		$count = 0;
		foreach ( array( $known_groups, $this->pending_groups ) as $registry ) {
			foreach ( $registry as $hashes ) {
				$count += count( $hashes );
			}
		}
		if ( $count >= self::CAP ) {
			$this->reportCap();
			return;
		}
		$this->armFlush();
		$this->pending_groups[ $group ][ $hash ] = $skeleton;
	}

	/** @return array<string,array<string,int>> group => hash => 1 */
	private function knownGroups(): array {
		return $this->known_groups ??= $this->storedGroups();
	}

	/** @return array<string,int> sig => 0 (grouped) or last-seen day (ungrouped) */
	private function knownBatches( bool $fresh = false ): array {
		if ( ! $fresh && null !== $this->known_batches ) {
			return $this->known_batches;
		}
		if ( function_exists( 'wp_load_alloptions' ) && ! array_key_exists( self::BATCHES_OPTION, wp_load_alloptions() ) ) {
			return $this->known_batches = array();
		}
		$stored = get_option( self::BATCHES_OPTION );
		return $this->known_batches = is_array( $stored ) ? array_map( 'intval', $stored ) : array();
	}

	/** @return array<string,array<string,int>> group => hash => 1 */
	private function storedGroups(): array {
		$stored = get_option( self::GROUPS_OPTION );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $group => $hashes ) {
			foreach ( is_array( $hashes ) ? $hashes : array() as $hash => $one ) {
				$out[ (string) $group ][ (string) $hash ] = 1;
			}
		}
		return $out;
	}

	/** Note that a known string was printed today. Day resolution, so a page view is not a write. */
	private function sight( string $hash ): void {
		$known = $this->knownHashes();
		if ( ! isset( $known[ $hash ] ) || $known[ $hash ] === self::today() ) {
			return;   // not registered (new, or past the ceiling), or already noted
		}
		$this->touched[ $hash ] = true;
		$this->armFlush();
	}

	/** @return array<string,int> hash => last-seen day */
	private function knownHashes(): array {
		if ( null === $this->known ) {
			$this->known = $this->stored();
		}
		return $this->known;
	}

	/**
	 * The index, as hash => last-seen day. Accepts the legacy flat list and dates it TODAY, so its grace period
	 * cannot retire a string in active use.
	 *
	 * @return array<string,int>
	 */
	private function stored(): array {
		$stored = get_option( self::OPTION );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$out = array();
		foreach ( $stored as $key => $value ) {
			if ( is_int( $key ) ) {
				$out[ (string) $value ] = self::today();
			} else {
				$out[ (string) $key ] = (int) $value;
			}
		}
		return $out;
	}

	/** Days since the epoch. Whole days is the whole point — see sight(). */
	private static function today(): int {
		return (int) floor( time() / DAY_IN_SECONDS );
	}

	private function armFlush(): void {
		if ( $this->armed_flush ) {
			return;
		}
		$this->armed_flush = true;
		add_action( 'shutdown', array( $this, 'flush' ) );
	}

	/**
	 * Hitting the ceiling is otherwise silent and looks like a broken function. Once per
	 * request, WP_DEBUG only — a developer's mistake in a developer's function.
	 */
	private function reportCap(): void {
		if ( $this->reported_cap ) {
			return;
		}
		$this->reported_cap = true;
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log(
				sprintf(
					'Zerø Lingua: zero_lingua_text() has hit its ceiling of %d registered strings. Further strings still translate but will not appear in the panel. This almost always means a VARIABLE is being passed where a literal belongs.',
					self::CAP
				)
			);
		}
	}
}
