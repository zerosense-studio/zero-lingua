<?php
/**
 * The re-key after a search-replace (L23372, L23403, L23434): for $from → $to it rewrites the
 * translations that still say $from (each follows its own source, never the address alone) and
 * moves every source row the change provably reached onto a key the content asks for, only when
 * nothing asks for the old one (IdentityRekey::apply()). Doors: the CLI command, and the probe on
 * the stored `home` (not home_url(): `WP_HOME` changes no content). Known limits: L26353.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\Recollector;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\Rekey;

final class HomeRekey {

	/** Rows read per query. */
	private const CHUNK = 200;

	/**
	 * What the runs of this object did, for a caller that reports: rows read, posts collected,
	 * rows moved (`keys`), translations rewritten, the moves' results (IdentityRekey::apply()),
	 * `left` provable rows that stay (`held`: still asked for, nothing says the new text yet),
	 * `shared`/`copied` rows asked for under both keys, `watched` posts, `unread` collects that threw.
	 *
	 * @var array{rows:int,posts:int,keys:int,translations:int,moved:int,merged:int,set_aside:int,failed:int,given_up:int,left:int,held:int,shared:int,copied:int,watched:int,unread:int}
	 */
	public array $counts = array(
		'rows'         => 0,
		'posts'        => 0,
		'keys'         => 0,
		'translations' => 0,
		'moved'        => 0,
		'merged'       => 0,
		'set_aside'    => 0,
		'failed'       => 0,
		'given_up'     => 0,
		'left'         => 0,
		'held'         => 0,
		'shared'       => 0,
		'copied'       => 0,
		'watched'      => 0,
		'unread'       => 0,
	);

	/**
	 * @param \Closure(int):void|null $collect what a save does for one post (Core\Recollector::
	 *        collectPost()), for the command: the posts that own a row the change would move are
	 *        collected before the content is asked. Null for the pass's last step, where every
	 *        post has just been collected.
	 */
	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly StringMembership $membership,
		private readonly Hasher $hasher,
		private readonly ?\Closure $collect = null
	) {}

	/** @var array<int,true> the posts collect() has run on in this object's runs: each once. */
	private array $collected = array();

	/** @var array<int,string> post ID => why its collect threw, the first ten (collectOwners()) */
	public array $unread = array();

	/** How many posts the probe watches after a move the content had not made yet (conclude()). */
	private const WATCHED = 50;

	/** How many passes retry a move that failed before it is left as it is (conclude()). */
	private const MAX_TRIES = 3;

	/** Whether conclude() left a failed move as it is, its passes spent (report()). */
	private bool $exhausted = false;

	/** @var int[] the posts that still say $from where nothing says $to yet, up to WATCHED (wait()) */
	private array $waiting = array();

	/* ------------------------------------------------------------ the decision == */

	/**
	 * Where one row goes once $from became $to, or null: it stays. A pure answer. `key` is its text's key after
	 * the change; `text` what it would say, or null when it already says it (reached).
	 *
	 * @return array{key:string,text:?string}|null
	 */
	public function after( string $hash, string $text, string $from, string $to ): ?array {
		if ( '' === $from || $from === $to ) {
			return null;
		}
		$forms   = array_values( array_unique( array( $text, trim( $text ) ) ) );
		$current = null;
		foreach ( $forms as $form ) {
			if ( $this->hasher->hash( $form ) === $hash ) {
				$current = $form;
				break;
			}
		}
		// REACHED: the replace rewrote these bytes and not their key. Proved by the key itself —
		// the one its text had with $from, under today's rule or the older md5 one.
		if ( null === $current ) {
			if ( '' === $to || ! str_contains( $text, $to ) ) {
				return null;
			}
			foreach ( $forms as $form ) {
				$was = str_replace( $to, $from, $form );
				if ( $this->hasher->hash( $was ) === $hash || md5( $was ) === $hash ) {
					return array(
						'key'  => $this->hasher->hash( $form ),
						'text' => null,
					);
				}
			}
			return null; // keyed by no rule we know: never guessed (IdentityRekey counts such rows)
		}
		// NOT REACHED: it says $from and is keyed on what it says.
		$now = Rekey::replaced( $text, $from, $to );
		if ( null === $now ) {
			return null;
		}
		return array(
			'key'  => $this->hasher->hash( Rekey::replaced( $current, $from, $to ) ?? $current ),
			'text' => $now,
		);
	}

	/**
	 * The content's word for it: which planned moves stand.
	 *
	 * @param array<string,array{key:string,text:?string}> $plan     old key => after()
	 * @param array<string,mixed>                          $existing the new keys that have a source row
	 * @param string[]                                     $unowned  the old keys nothing asks for: no post owns them, none is site-wide
	 *
	 * @return array{plan:array<string,array{key:string,text:?string}>,copy:array<string,string>,held:string[],left:int}
	 */
	public static function evidenced( array $plan, array $existing, array $unowned ): array {
		$free = array_fill_keys( $unowned, true );
		$out  = array();
		$copy = array();
		$held = array();
		$left = 0;
		foreach ( $plan as $old => $move ) {
			if ( $move['key'] === (string) $old ) {
				continue; // only its text would change, and the next collection of its post writes that
			}
			if ( ! isset( $existing[ $move['key'] ] ) ) {
				++$left;
				if ( ! isset( $free[ $old ] ) ) {
					$held[] = (string) $old; // still asked for, and nothing says the new text yet
				}
				continue;
			}
			if ( isset( $free[ $old ] ) ) {
				$out[ $old ] = array(
					'key'  => $move['key'],
					'text' => null,
				);
				continue;
			}
			$copy[ (string) $old ] = $move['key'];
		}
		return array(
			'plan' => $out,
			'copy' => $copy,
			'held' => $held,
			'left' => $left,
		);
	}

	/* ------------------------------------------------- the door a person opens == */

	/**
	 * `wp zero-lingua search-replace`: the translations that still say $from say $to, and every row the change
	 * reached and the content let go moves — now, with the owners collected first.
	 */
	public function replace( string $from, string $to ): bool {
		$after = array();
		do {
			$read            = $this->tm->rekeys()->replaceInTranslations( $from, $to, $after, self::CHUNK );
			$after           = $read['after'];
			$this->counts['translations'] += $read['written'];
		} while ( self::CHUNK === $read['read'] );
		$cursor = '';
		do {
			$rows = $this->tm->rekeys()->rowsCarrying( array( $from, $to ), $cursor, self::CHUNK );
			if ( ! $this->applyChunk( $rows, $from, $to ) ) {
				return false;
			}
			$cursor = array() === $rows ? $cursor : (string) $rows[ count( $rows ) - 1 ]['hash'];
		} while ( self::CHUNK === count( $rows ) );
		$this->finish();
		// The rows are keyed under $to now: when that is the site's address, it is the one the
		// probe compares against, and no pass is armed for a change already made — unless a post
		// still says $from where a later replace will reach it: then the probe watches it
		// (conclude()), as after the pass.
		if ( '' !== self::storedHome() && rtrim( $to, '/\\' ) === self::storedHome() ) {
			$this->conclude( $from, $to, $this->waiting, $this->counts['failed'] );
		}
		return true;
	}

	/**
	 * What a change from $from to $to would do, written nowhere: the translations that still say $from, the rows
	 * the replace already reached, and the rows that still say $from under a key the change would move.
	 *
	 * @return array{translations:int,reached:int,waiting:int}
	 */
	public function plan( string $from, string $to ): array {
		$out    = array(
			'translations' => 0,
			'reached'      => 0,
			'waiting'      => 0,
		);
		$cursor = '';
		do {
			$rows = $this->tm->rekeys()->rowsCarrying( array( $from, $to ), $cursor, self::CHUNK );
			foreach ( $rows as $row ) {
				$move = $this->after( (string) $row['hash'], (string) $row['source_text'], $from, $to );
				if ( null === $move ) {
					continue;
				}
				if ( $move['key'] === (string) $row['hash'] ) {
					continue; // only its text would change, and its post's next collection writes that
				}
				++$out[ null === $move['text'] ? 'reached' : 'waiting' ];
			}
			$cursor = array() === $rows ? $cursor : (string) $rows[ count( $rows ) - 1 ]['hash'];
		} while ( self::CHUNK === count( $rows ) );
		$out['translations'] = $this->tm->rekeys()->countCarrying( $from, $to )['translations'];
		return $out;
	}

	/* ----------------------------------- the door the site's own address opens == */

	/** The site's address as the database stores it: the `home` row, before WP_HOME or any filter — what a search-replace rewrites with the content. */
	public static function storedHome(): string {
		$all = wp_load_alloptions();
		return rtrim( (string) ( $all['home'] ?? get_option( 'home', '' ) ), '/\\' );
	}

	/** The address the rows were last keyed under, '' when none was recorded yet. KEPT ENCODED, on purpose. */
	public static function keyedHome(): string {
		$stored = get_option( Persisted::KEYED_HOME, '' );
		if ( ! is_string( $stored ) || ! str_starts_with( $stored, 'hex:' ) ) {
			return '';
		}
		$home = hex2bin( substr( $stored, 4 ) );
		return false === $home ? '' : rtrim( $home, '/\\' );
	}

	/** Record the address the rows are keyed under now (keyedHome(): encoded). */
	public static function record( string $home ): void {
		update_option( Persisted::KEYED_HOME, 'hex:' . bin2hex( rtrim( $home, '/\\' ) ), false );
	}

	/**
	 * The probe's question (Core\Recollector::probeIfDue): has the address the rows were keyed under
	 * moved? The rows carrying either address, or 0 (not moved, nothing recorded yet, or no row
	 * carries either: then today's is recorded). While posts are watched, only those are read.
	 */
	public function stale(): int {
		$to   = self::storedHome();
		$from = self::keyedHome();
		if ( '' === $to || $from === $to ) {
			return 0;
		}
		if ( '' === $from ) {
			self::record( $to );
			return 0;
		}
		// A PASS ALREADY FOLLOWED THIS MOVE and some posts still said the old address (conclude()):
		// only their stored content is read — a pass is armed when one of them now says the new
		// address and not the old one, the trace of a search-replace that came after the change of
		// `home` (the order the codex gives). Two reads over at most WATCHED posts.
		$state = get_option( Persisted::HOME_REKEY, array() );
		if ( is_array( $state ) && ( $state['pair'] ?? '' ) === md5( $from . "\0" . $to ) && is_array( $state['watch'] ?? null ) ) {
			$moved = array_keys( array_filter( self::carrying( $state['watch'], $from, $to ), static fn( array $c ): bool => ! $c['from'] && $c['to'] ) );
			if ( array() === $moved ) {
				return 0;
			}
			error_log( sprintf( '[ZeroLingua] %d post(s) that still said %s when the pass followed the site\'s move to %s say the new address now (a search-replace after the change of address?): a re-collect pass is armed, and its last step re-keys what they let go (Translate\\HomeRekey).', count( $moved ), $from, $to ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a pass armed by itself needs saying.
			return count( $moved );
		}
		$found = array_sum( $this->tm->rekeys()->countCarrying( $from, $to ) );
		if ( 0 === $found ) {
			self::record( $to );
			return 0;
		}
		error_log( sprintf( '[ZeroLingua] The site\'s address moved from %s to %s and %d row(s) carry one of them: a re-collect pass is armed, and its last step re-keys them (Translate\HomeRekey).', $from, $to, $found ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a pass armed by itself needs saying.
		return $found;
	}

	/**
	 * The pass's last step: follow the change of address with the content's word (evidenced()). Resumable from its
	 * ledger; at least one chunk runs.
	 */
	public function settle( float $deadline ): bool {
		$to   = self::storedHome();
		$from = self::keyedHome();
		if ( '' === $to ) {
			return true;
		}
		if ( '' === $from || $from === $to ) {
			if ( $from !== $to ) {
				self::record( $to );
			}
			delete_option( Persisted::HOME_REKEY );
			return true;
		}
		// The ledger names its pair by a digest, for keyedHome()'s reason: a search-replace in
		// the middle of the scan is a new pair, and the scan starts again.
		$pair  = md5( $from . "\0" . $to );
		$state = get_option( Persisted::HOME_REKEY, array() );
		// A scan in flight goes on; a pair a pass already followed (its `watch`) is read again from
		// the start — this is the end of a new pass, and the content has spoken again.
		$state = is_array( $state ) && ( $state['pair'] ?? '' ) === $pair && is_string( $state['after'] ?? null ) && ! isset( $state['watch'] ) ? $state : array(
			'pair'  => $pair,
			'after' => '',
		);
		$this->waiting = array_map( 'intval', (array) ( $state['waiting'] ?? array() ) );
		$before        = array_map( 'intval', (array) ( $state['counts'] ?? array() ) ); // what earlier runs of this scan did
		do {
			$rows    = $this->tm->rekeys()->rowsCarrying( array( $from, $to ), (string) $state['after'], self::CHUNK );
			$written = $this->counts['translations'] + $this->counts['copied'];
			if ( ! $this->applyChunk( $rows, $from, $to, true ) ) {
				return false; // the schema moved under the chunk: the cursor stays where it was
			}
			// A rewritten text changes a page: the purge is owed by the scan, not by the run that
			// happens to finish it.
			$state['purge']   = ! empty( $state['purge'] ) || $this->counts['translations'] + $this->counts['copied'] > $written;
			$state['waiting'] = $this->waiting;
			$state['counts']  = self::summed( $before, $this->counts );
			if ( array() !== $rows ) {
				$state['after'] = (string) $rows[ count( $rows ) - 1 ]['hash'];
			}
			if ( count( $rows ) < self::CHUNK ) {
				$this->conclude( $from, $to, $this->waiting, (int) ( $state['counts']['failed'] ?? 0 ) );
				$this->finish( ! empty( $state['purge'] ) );
				self::report( $from, $to, self::summed( $state['counts'], array( 'watched' => $this->counts['watched'] ) ), $this->exhausted );
				return true;
			}
			update_option( Persisted::HOME_REKEY, $state, false );
		} while ( microtime( true ) < $deadline );
		return false;
	}

	/**
	 * WHAT THE STEP DID, SAID ONCE, when its scan ends — a pass the probe armed by itself (stale()
	 * logs why) ends with a line that says what it did and what it left, so nobody has to guess
	 * which per-language images stayed under the old address. Nothing when there was nothing to do.
	 *
	 * @param array<string,int> $c         the scan's counts, summed over its runs
	 * @param bool              $exhausted a move that failed is left as it is, its passes spent
	 */
	private static function report( string $from, string $to, array $c, bool $exhausted = false ): void {
		$c += array_fill_keys( array( 'keys', 'shared', 'copied', 'translations', 'left', 'held', 'failed', 'given_up', 'watched' ), 0 );
		if ( 0 === $c['keys'] + $c['shared'] + $c['translations'] + $c['left'] + $c['failed'] + $c['given_up'] ) {
			return;
		}
		error_log( sprintf( '[ZeroLingua] The site\'s move from %s to %s was followed (Translate\\HomeRekey): %d text(s) moved to their new key, %d asked for under both keys lending %d translation(s), %d translation(s) rewritten; %d left as they were — %d still asked for under the old address with nothing saying the new one, the rest asked for by nothing — %d could not be moved%s%s.', $from, $to, $c['keys'], $c['shared'], $c['copied'], $c['translations'], $c['left'], $c['held'], $c['failed'] + $c['given_up'], $c['failed'] + $c['given_up'] > 0 ? ( $exhausted ? sprintf( ' and are left as they are after %d passes', self::MAX_TRIES ) : ' — the next pass asks the content again and retries them' ) : '', $c['watched'] > 0 ? sprintf( '; %d post(s) still say the old address and are watched for a later replace', $c['watched'] ) : '' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a step that ran by itself says what it did.
	}

	/**
	 * @param array<string,int> $a
	 * @param array<string,int> $b
	 * @return array<string,int> the two counts, key by key
	 */
	private static function summed( array $a, array $b ): array {
		foreach ( $b as $key => $value ) {
			$a[ $key ] = (int) ( $a[ $key ] ?? 0 ) + (int) $value;
		}
		return $a;
	}

	/**
	 * `update_option_home`: the address changed through WordPress (Settings → General, `wp option
	 * update home`, a migration plugin that writes options the WordPress way) — the probe is due
	 * now, and cron is asked for it, instead of up to PROBE_INTERVAL later. A search-replace
	 * writes the row without this hook; the probe finds it on its own round.
	 */
	public static function onHomeChanged(): void {
		update_option( Persisted::IDENTITY_PROBE, 0, true );
		if ( ! wp_next_scheduled( Recollector::EVENT ) || wp_next_scheduled( Recollector::EVENT ) > time() + MINUTE_IN_SECONDS ) {
			wp_schedule_single_event( time(), Recollector::EVENT );
		}
	}

	/* ------------------------------------------------------------ the moves == */

	/**
	 * One chunk: the plan, the content's word (owners collected first for the command), then the moves
	 * (IdentityRekey::apply()).
	 *
	 * @param array<int,array{hash:string,source_text:string}> $rows
	 */
	private function applyChunk( array $rows, string $from, string $to, bool $follow = false ): bool {
		$this->counts['rows'] += count( $rows );
		$plan                  = array();
		$moved_on              = array(); // the rows whose source no longer says $from: their translations follow
		foreach ( $rows as $row ) {
			$move = $this->after( (string) $row['hash'], (string) $row['source_text'], $from, $to );
			if ( null !== $move ) {
				$plan[ (string) $row['hash'] ] = $move;
			}
			if ( null === Rekey::replaced( (string) $row['source_text'], $from, $to ) ) {
				$moved_on[] = (string) $row['hash'];
			}
		}
		if ( array() === $plan ) {
			if ( $follow ) {
				$this->counts['translations'] += $this->tm->rekeys()->replaceInTranslationsOf( $moved_on, $from, $to );
			}
			return true;
		}
		// Every row whose key the change moves, reached or not: the content answers for all of them.
		$moving = array_map( 'strval', array_keys( array_filter( $plan, static fn( array $m, int|string $old ): bool => $m['key'] !== (string) $old, ARRAY_FILTER_USE_BOTH ) ) );
		if ( array() !== $moving && null !== $this->collect ) {
			$this->collectOwners( $moving );
		}
		$news    = array_values( array_unique( array_map( static fn( string $old ): string => $plan[ $old ]['key'], $moving ) ) );
		$decided = self::evidenced(
			$plan,
			array() === $news ? array() : $this->tm->rows()->sourcesForHashes( $news ),
			// FREE: no post owns it AND it is not a site-wide text. A site-wide row (an options page's
			// image, a menu, a Bricks component, a loop field) has no post membership by definition,
			// so «no post owns it» says nothing about it — a POST showing the same new URL must not
			// take it while the option still shows the old one. The tombstones are the rows nothing
			// asks for.
			array() === $moving ? array() : $this->tm->ownership()->tombstoneHashes( $moving )
		);
		$this->counts['left'] += $decided['left'];
		$this->counts['held'] += count( $decided['held'] );
		$this->wait( $decided['held'] );
		$map                   = array();
		foreach ( $decided['plan'] as $old => $move ) {
			$map[ (string) $old ] = $move['key'];
		}
		if ( $follow ) {
			// Before the moves, so a moved row's translation and one already at its new key
			// compare as the same text in the collision policy.
			$this->counts['translations'] += $this->tm->rekeys()->replaceInTranslationsOf( array_merge( $moved_on, array_keys( $map ), array_values( $map ), array_values( $decided['copy'] ) ), $from, $to );
		}
		// ASKED FOR UNDER BOTH KEYS: the new key gets the old one's translations where it has none,
		// and the old one keeps them — its page still asks for it (evidenced()).
		if ( array() !== $decided['copy'] ) {
			$this->counts['shared'] += count( $decided['copy'] );
			$this->counts['copied'] += $this->tm->rekeys()->copyTranslations( $decided['copy'], $from, $to );
		}
		if ( array() === $map ) {
			return true;
		}
		$rekey = new IdentityRekey( $this->tm, $this->membership, $this->hasher );
		// NOT IN THE IDENTITY RE-KEY'S LEDGER: its retries do not ask the content; a failure here is
		// retried by this step's next pass (conclude()).
		$ok    = $rekey->apply( $map, false );
		// A row the identity re-key's scan named (keyed by neither of its rules — `--all-tables`
		// rewrote it under its old key) and that moved here is named no more.
		IdentityRekey::forgetNamed( $rekey->landed, $this->tm );
		$this->counts['keys'] += $rekey->counts['rows'];
		foreach ( array( 'moved', 'merged', 'set_aside', 'failed', 'given_up' ) as $count ) {
			$this->counts[ $count ] += $rekey->counts[ $count ];
		}
		return $ok;
	}

	/**
	 * The posts that own these rows, collected — what a save does — so their content answers for them now: the
	 * rows it asks for today are written and the membership follows. Each post once per run.
	 *
	 * @param string[] $hashes
	 */
	private function collectOwners( array $hashes ): void {
		$collect = $this->collect;
		if ( null === $collect ) {
			return;
		}
		$this->tm->ownership()->primeOwnership( $hashes );
		$posts = array();
		foreach ( $hashes as $hash ) {
			foreach ( $this->tm->ownership()->owningPostIds( $hash ) as $post_id ) {
				if ( ! isset( $this->collected[ $post_id ] ) ) {
					$posts[ $post_id ] = true;
				}
			}
		}
		foreach ( array_keys( $posts ) as $post_id ) {
			$this->collected[ $post_id ] = true;
			// ONE POST WHOSE COLLECTOR THROWS does not stop the run, as it does not stop the pass
			// (Core\Recollector): aborting half way — after the translations were rewritten and some
			// chunks moved — would stop every run again at the same post. Its rows stay owned, so
			// they stay where they are; the post is named for the person.
			try {
				$collect( (int) $post_id );
				++$this->counts['posts'];
			} catch ( \Throwable $e ) {
				++$this->counts['unread'];
				if ( count( $this->unread ) < 10 ) {
					$this->unread[ (int) $post_id ] = substr( $e->getMessage(), 0, 200 );
				}
			}
		}
		$this->tm->ownership()->forgetOwners( $hashes );
	}

	/**
	 * The posts that own rows still asked for under $from while nothing says $to yet — up to WATCHED, across
	 * chunks and runs (settle() keeps them in its ledger). Two reads, only for a chunk that left such a row.
	 *
	 * @param string[] $held
	 */
	private function wait( array $held ): void {
		if ( array() === $held || count( $this->waiting ) >= self::WATCHED ) {
			return;
		}
		$this->tm->ownership()->primeOwnership( $held );
		foreach ( $held as $hash ) {
			foreach ( $this->tm->ownership()->owningPostIds( $hash ) as $post_id ) {
				if ( count( $this->waiting ) < self::WATCHED && ! in_array( (int) $post_id, $this->waiting, true ) ) {
					$this->waiting[] = (int) $post_id;
				}
			}
		}
	}

	/**
	 * The end of a scan that followed the site's move: is it over?
	 *
	 * @param int[] $owners the posts that own a row still asked for under $from (wait())
	 */
	private function conclude( string $from, string $to, array $owners, int $failed = 0 ): void {
		$from = rtrim( $from, '/\\' );
		$to   = rtrim( $to, '/\\' );
		$pair = md5( $from . "\0" . $to );
		// A MOVE THAT FAILED (a concurrent writer, a refused delete) is not over either: the old
		// address stays recorded, the probe counts the rows again and arms a pass, and that pass's
		// last step asks the content again before it retries — MAX_TRIES passes, then the move is
		// left as it is, said in the log (report()).
		if ( $failed > 0 ) {
			$state = get_option( Persisted::HOME_REKEY, array() );
			$tries = ( is_array( $state ) && ( $state['pair'] ?? '' ) === $pair ? (int) ( $state['tries'] ?? 0 ) : 0 ) + 1;
			if ( $tries < self::MAX_TRIES ) {
				self::record( $from );
				update_option(
					Persisted::HOME_REKEY,
					array(
						'pair'  => $pair,
						'after' => '',
						'tries' => $tries,
					),
					false
				);
				return;
			}
			$this->exhausted = true;
		}
		$watch = array_keys( array_filter( self::carrying( $owners, $from, $to ), static fn( array $c ): bool => $c['from'] ) );
		if ( array() === $watch ) {
			self::record( $to );
			delete_option( Persisted::HOME_REKEY );
			return;
		}
		self::record( $from );
		$this->counts['watched'] = count( $watch );
		update_option(
			Persisted::HOME_REKEY,
			array(
				'pair'  => $pair,
				'watch' => $watch,
			),
			false
		);
	}

	/**
	 * Whether each post's stored content or meta carries $from and $to, also JSON-escaped (`https:\/\/`); $from
	 * outside $to when $to contains it (a move into a subdirectory). Two reads, by ID, never a scan of the site.
	 *
	 * @param int[] $ids
	 * @return array<int,array{from:bool,to:bool}>
	 */
	private static function carrying( array $ids, string $from, string $to ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids || '' === $from || '' === $to ) {
			return array();
		}
		$out = array();
		foreach ( array( array( $wpdb->posts, 'ID', 'post_content', false ), array( $wpdb->postmeta, 'post_id', 'meta_value', true ) ) as [ $table, $id, $column, $grouped ] ) {
			$asked = $grouped ? array_keys( $out ) : $ids;
			if ( array() === $asked ) {
				break; // none of them exists
			}
			[ $says_from, $from_args ] = self::carriesSql( $column, $from, $to );
			[ $says_to, $to_args ]     = self::carriesSql( $column, $to, '' ); // read only where it no longer says $from
			if ( $grouped ) {
				$says_from = "MAX({$says_from})";
				$says_to   = "MAX({$says_to})";
			}
			$in    = implode( ',', array_fill( 0, count( $asked ), '%d' ) );
			$group = $grouped ? " GROUP BY {$id}" : '';
			$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the probe's read of the posts it watches, every PROBE_INTERVAL at most
				$wpdb->prepare( "SELECT {$id} AS id, {$says_from} AS f, {$says_to} AS t FROM {$table} WHERE {$id} IN ({$in}){$group}", ...array_merge( $from_args, $to_args, $asked ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the expressions carry their own %s
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$post         = (int) $row['id'];
				$out[ $post ] = array(
					'from' => ! empty( $out[ $post ]['from'] ) || 1 === (int) $row['f'],
					'to'   => ! empty( $out[ $post ]['to'] ) || 1 === (int) $row['t'],
				);
			}
		}
		return $out;
	}

	/**
	 * «$column carries $needle» as SQL, with its values: plain and JSON-escaped, and outside $around when $around
	 * contains it (REPLACE() strips $around first; LIKE alone would read `example.com/site` as an `example.com`).
	 *
	 * @return array{0:string,1:string[]}
	 */
	private static function carriesSql( string $column, string $needle, string $around ): array {
		global $wpdb;
		$terms = array();
		$args  = array();
		$forms = array( $needle => $around );
		$forms[ str_replace( '/', '\\/', $needle ) ] = str_replace( '/', '\\/', $around );
		foreach ( $forms as $form => $outer ) {
			$form = (string) $form;
			if ( '' !== $outer && $outer !== $form && str_contains( $outer, $form ) ) {
				$terms[] = "REPLACE({$column}, %s, '') LIKE %s";
				$args[]  = $outer;
			} else {
				$terms[] = "{$column} LIKE %s";
			}
			$args[] = '%' . $wpdb->esc_like( $form ) . '%';
		}
		return array( '(' . implode( ' OR ', $terms ) . ')', $args );
	}

	/** The page cache, told once: the moves owe it the identity re-key's one purge, and a rewritten text changes a page too ($owed: an earlier run of the same scan rewrote some). */
	private function finish( bool $owed = false ): void {
		IdentityRekey::purgeIfOwed( $this->tm );
		if ( $owed || $this->counts['translations'] + $this->counts['copied'] > 0 ) {
			$this->tm->rekeys()->purgeEverything();
		}
	}
}
