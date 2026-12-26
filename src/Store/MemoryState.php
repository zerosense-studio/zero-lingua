<?php
/**
 * The state the pieces share: every per-request memo, the object cache's helpers and the serving rule as SQL
 * (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\IdentityRekey;

final class MemoryState {

	/**
	 * Persistent object-cache group and TTL for hash+lang lookups. `zl_tm2`, not 0.8's
	 * `zl_tm`: 0.8 reads every array in its group as a pair, so after a rollback a cached
	 * miss would be an empty text. Neither version reads the other's entries.
	 */
	private const GROUP = 'zl_tm2';
	private const TTL   = DAY_IN_SECONDS;

	/**
	 * What the cache holds for a row with no translation: an empty array, never a scalar
	 * (phpredis without a serializer stores `false` as "", read back as an empty
	 * translation). No row is an array; a `false` still reads as a miss (fromCache()).
	 */
	private const MISS = array();

	/** What a writer leaves on a key it changed, and for how long (forget()). */
	private const DIRTY     = 'zl:dirty';
	private const DIRTY_TTL = 60;

	/**
	 * A gettext correction's `context`: this prefix plus md5( domain . "\x04" . context ), so `_x( 'Post', 'verb'
	 * )` and another plugin's same msgid are distinct rows (`\x04` is gettext's own separator).
	 */
	public const GETTEXT_PREFIX = 'gt:';

	/** @var array<string,?string> "lang|hash" => translated skeleton (or null). */
	public array $cache = array();

	/**
	 * "lang|hash" => the row a REVIEWER's read of the default context answers (primeRaw()): queryRow()'s row with
	 * no review gate and no lock, or null where there is none.
	 *
	 * @var array<string,array{text:string,order:?string}|null>
	 */
	public array $raw = array();

	/**
	 * "lang|hash" => the row's `mark_order` (PLAN-DEUDA D60), set beside `$cache` every time
	 * `$cache` is set and read only while `$cache` holds the same key — so an
	 * invalidation that unsets the text is an invalidation of the order too.
	 *
	 * @var array<string,?string>
	 */
	public array $orders = array();

	/**
	 * "post_id|lang" => the translated texts primeForPosts() read for that post, as the rows came: what
	 * servedTexts() would read back with a query of its own.
	 *
	 * @var array<string,string[]>
	 */
	public array $served_texts = array();

	/** @var array<string,?string> `lang|hash|slot:…` => that row's own text, null when it has none; unlike $cache, nothing is inherited here */
	public array $own = array();

	/**
	 * Posts the render said it is about to print and nobody has primed yet — see
	 * expectPosts(). Post id => true, in arrival order.
	 *
	 * @var array<int,true>
	 */
	public array $expected = array();

	/** @var array<string,bool> hash => is_global, memoized per request. */
	public array $global_memo = array();

	/**
	 * What each source row is KNOWN to hold, for sourceRowHolds(): primed in one read by primeSourceRows(), and
	 * after an upsert what the row holds at least. false = no row. Per request.
	 *
	 * @var array<string,array{source_text:string,is_global:int,producers:int,machine?:int,machine_rule?:int}|false>
	 */
	public array $source_rows = array();

	/** @var array<string,int[]> hash => owning post ids, memoized per request. */
	public array $owners_memo = array();

	/** @var array<string,array<string,true>> kind and id => the hashes it lists (Ownership::lists()) */
	public array $listed = array();

	/** @var array<string,array<int,array{url:string,review:string}>> `lang|hash` => mark => row, per request */
	public array $link_memo = array();

	/** Is the identity re-key still owed? Asked once per request, the first time a miss needs it (underOldKey()). */
	private ?bool $rekey_pending = null;

	/** Blog ID whose per-request memos are currently held (multisite isolation). */
	private ?int $blog_id = null;

	/** Drop shared per-request memos when WordPress switches blogs within a request. */
	public function syncBlog(): bool {
		$bid = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( null !== $this->blog_id && $this->blog_id !== $bid ) {
			$this->cache         = array();
			$this->raw           = array();
			$this->orders        = array();
			$this->served_texts  = array();
			$this->own           = array();
			$this->expected      = array();
			$this->global_memo   = array();
			$this->source_rows   = array();
			$this->owners_memo   = array();
			$this->listed        = array();
			$this->link_memo     = array();
			$this->rekey_pending = null;
			$this->blog_id       = $bid;
			return true;
		}
		$this->blog_id = $bid;
		return false;
	}

	/**
	 * Set the request memo (and the object cache, unless it is where the value came from) for one key.
	 *
	 * @return array{text:string,order:?string}|null
	 */
	public function remember( string $key, ?string $text, ?string $order, bool $to_object_cache = true ): ?array {
		$this->cache[ $key ]  = $text;
		$this->orders[ $key ] = null === $text ? null : $order;
		if ( $to_object_cache ) {
			wp_cache_add( $key, self::toCache( $text, $order ), self::GROUP, self::TTL ); // never over a writer's DIRTY (forget())
		}
		return self::row( $text, $this->orders[ $key ] );
	}

	/**
	 * What the object cache holds for a row: MISS a miss, the bare text, or `[ text, order ]`.
	 *
	 * @return string|array{}|array{0:string,1:string}
	 */
	public static function toCache( ?string $text, ?string $order ): string|array {
		return null === $text ? self::MISS : ( null === $order ? $text : array( $text, $order ) );
	}

	/**
	 * Leaves the object cache holding $values, writing only what it does not hold already (one get_multiple;
	 * primeForPosts() used to rewrite every row on every view).
	 *
	 * @param array<string,string|array{}|array{0:string,1:string}> $values
	 */
	public static function cacheRows( array $values ): void {
		if ( array() === $values ) {
			return;
		}
		$held = wp_cache_get_multiple( array_keys( $values ), self::GROUP );
		$set  = array();
		$add  = array();
		foreach ( $values as $key => $value ) {
			$now = $held[ $key ] ?? false;
			if ( $now === $value || self::DIRTY === $now ) {
				continue;
			}
			if ( self::MISS === $value && false === $now ) {
				$add[ $key ] = $value;
			} else {
				$set[ $key ] = $value;
			}
		}
		if ( array() !== $set ) {
			wp_cache_set_multiple( $set, self::GROUP, self::TTL );
		}
		if ( array() !== $add ) {
			wp_cache_add_multiple( $add, self::GROUP, self::TTL );
		}
	}

	/**
	 * Marks a key a writer just changed DIRTY for DIRTY_TTL, rather than deleting it: a read
	 * that queried the old row could put it back. Readers only add, so for DIRTY_TTL every
	 * read goes to the table and caches nothing (audit 03-10).
	 */
	public static function forget( string $key ): void {
		wp_cache_set( $key, self::DIRTY, self::GROUP, self::DIRTY_TTL );
		ServingPack::bump();
	}

	/** Every text and every gate the caches hold is of before (PackLook::expire()). */
	public static function flush(): void {
		update_option( Persisted::GATE_GENERATION, bin2hex( random_bytes( 8 ) ), true );
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( self::GROUP );
		} elseif ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			wp_cache_flush();
		}
	}

	/**
	 * wp_cache_get() of a key, DIRTY read as not found.
	 *
	 * @param-out bool $found
	 * @return mixed
	 */
	public static function cached( string $key, ?bool &$found ) {
		$value = wp_cache_get( $key, self::GROUP, false, $found );
		if ( self::DIRTY === $value ) {
			$found = false;
			return false;
		}
		return $value;
	}

	/**
	 * An object-cache value read back: MISS (or a `false`) a miss, a string an ordered
	 * text, a pair a text with its order.
	 *
	 * @param mixed $cached
	 * @return array{0:?string,1:?string}
	 */
	public static function fromCache( $cached ): array {
		if ( false === $cached || self::MISS === $cached ) {
			return array( null, null );
		}
		if ( is_array( $cached ) ) {
			return array( (string) ( $cached[0] ?? '' ), isset( $cached[1] ) ? (string) $cached[1] : null );
		}
		return array( is_scalar( $cached ) ? (string) $cached : '', null );
	}

	/** @return array{text:string,order:?string}|null */
	public static function row( ?string $text, ?string $order ): ?array {
		return null === $text ? null : array( 'text' => $text, 'order' => $order );
	}

	/**
	 * The lock as SQL: a locked source serves its source in every language. Every read that answers the public
	 * must call it (grep the name). $alias: the translations table's alias where the caller has one.
	 */
	public static function lockedOutSql( ?string $alias = null ): string {
		$t = $alias ?? Schema::translations();
		$s = Schema::strings();
		return " AND NOT EXISTS ( SELECT 1 FROM {$s} zls WHERE zls.hash = {$t}.hash AND zls.locked = 1 )";
	}

	/**
	 * The serving rule as SQL, leading " AND ": approved, not empty, source not locked. Every
	 * read that serves a translation asks exactly this (ServingPredicateTest). $alias names
	 * the joined translations table, when there is one.
	 */
	public static function servingSql( ?string $alias = null ): string {
		$col = null === $alias ? '' : $alias . '.';
		return ' AND ' . self::approvedSql( $col . 'review' ) . ' AND ' . self::hasTextSql( $col . 'text' ) . self::lockedOutSql( $alias );
	}

	/**
	 * The contexts a serving read of the default translation asks, no leading AND: `''`, and the
	 * previous text's carried row (PREVIOUS_CONTEXT) behind it. The caller keeps `''` when both
	 * come back (overHeld()); counts, approval and the panel pin `''` and never see it.
	 */
	public static function defaultSql( string $col = 'context' ): string {
		return "{$col} IN ('', '" . TranslationMemory::PREVIOUS_CONTEXT . "')";
	}

	/**
	 * Does a key's next served row (defaultSql()) replace the one held: nothing held, or the previous text's.
	 *
	 * @param array<string,mixed>|null $held
	 */
	public static function overHeld( ?array $held ): bool {
		return null === $held || TranslationMemory::PREVIOUS_CONTEXT === ( is_scalar( $held['context'] ?? null ) ? (string) $held['context'] : '' );
	}

	/**
	 * `mark_order` as a SELECT names it — or, on a schema stamped before DB_VERSION 13, NULL under the same name
	 * (Schema::has(): the race of the upgrade's first request).
	 */
	public static function orderColumn( string $alias = '' ): string {
		return Schema::has( Schema::MARK_ORDER_SINCE ) ? $alias . 'mark_order' : 'NULL AS mark_order';
	}

	/**
	 * How many READS the page's list entries (Primer's `$list_asked`) cost a render without the list: one per key asked
	 * alone (translateRowAt()), one per batch (prime()). A list that would replace one
	 * read with one read is not worth its write.
	 */
	public int $list_reads = 0;

	/**
	 * The verdict for one text (Extractor::verdict()), from its one definition. Built lazily
	 * and statically: TranslationMemory's constructor stays argument-less, and an Extractor
	 * costs nothing to build.
	 */
	private static ?Extractor $judge = null;

	public static function judge( string $source ): int {
		self::$judge ??= new Extractor( new Hasher() );
		return self::$judge->verdict( $source );
	}

	/** @var array<string,array<int,int>> lang => post id => `owes` there (0: nothing; postsOwedAmong()); emptied by markDirty() */
	public array $owed_posts = array();

	/**
	 * lang => ( hash => its review word, or null where no row serves ). Present only for a
	 * language somebody primed; absent means «ask the database».
	 *
	 * @var array<string,array<string,string|null>>
	 */
	public array $status_primed = array();

	/**
	 * lang => true for a language whose map was DERIVED from a scan (primeStatusForScan()): that map covers every
	 * hash of the scanned universe by construction, so a hash it lacks IS untranslated.
	 *
	 * @var array<string,true>
	 */
	public array $status_scanned = array();

	/** The old key a miss of this skeleton is asked under (underOldKey()), or null: no tag, no re-key owed, or the same key both ways. */
	public function oldKeyOwed( string $skeleton ): ?string {
		if ( ! str_contains( $skeleton, '<' ) ) {
			return null;
		}
		$this->rekey_pending ??= IdentityRekey::pending();
		return $this->rekey_pending ? IdentityRekey::oldKey( $skeleton ) : null;
	}

	/** SQL twin of isApprovedState(): predicate over $col, no leading AND. */
	public static function approvedSql( string $col = 'review' ): string {
		return "{$col} IN ('approved','auto')";
	}

	/**
	 * An empty text is not a translation: the predicate every «is this translated/approved?» reader puts on the
	 * row, no leading AND (PLAN-DEUDA D62, D67).
	 */
	public static function hasTextSql( string $col = 'text' ): string {
		return "{$col} <> ''";
	}

	/**
	 * Did the read just made fail? Its empty answer is then not «nothing there»: ask before the next query.
	 *
	 * @phpstan-impure
	 */
	public static function readFailed(): bool {
		global $wpdb;
		return '' !== (string) ( $wpdb->last_error ?? '' );
	}

	/**
	 * How many statements have failed in this request, core's own list: two answers around a stretch of reads say
	 * whether one of them did.
	 *
	 * @phpstan-impure
	 */
	public static function failures(): int {
		return count( (array) ( $GLOBALS['EZSQL_ERROR'] ?? array() ) );
	}

	/** Comma-separated SQL placeholders for IN() clauses. */
	public static function placeholders( int $n, string $fmt = '%s', string $sep = ',' ): string {
		return implode( $sep, array_fill( 0, $n, $fmt ) );
	}

	/**
	 * Unique non-empty strings.
	 *
	 * @param array<mixed> $items
	 * @return list<string>
	 */
	public static function cleanStrings( array $items ): array {
		return array_values( array_unique( array_filter( array_map( static fn( mixed $v ): string => is_scalar( $v ) ? (string) $v : '', $items ) ) ) );
	}

	/**
	 * Unique positive integers.
	 *
	 * @param array<mixed> $items
	 * @return list<int>
	 */
	public static function cleanIds( array $items ): array {
		return array_values( array_unique( array_filter( array_map( static fn( mixed $v ): int => is_numeric( $v ) ? (int) $v : 0, $items ), static fn( int $id ): bool => $id > 0 ) ) );
	}
}
