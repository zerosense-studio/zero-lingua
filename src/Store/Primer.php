<?php
/**
 * The batch primes before a render: a post's rows, the posts it announced, a batch of hashes and the page's
 * prime list (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Lang\Registry;

final class Primer {

	/** Cap on posts batch-primed in one call (protects memory + the IN() list on a "show everything" archive). */
	private const PRIME_CAP = 100;

	/**
	 * Keys per statement when a page's prime list is read (primeListed()): a list holds up to
	 * Render\PrimeList::CAP (1,000), read five hundred at a time like this plugin's other big IN()s.
	 */
	private const LIST_CHUNK = 500;

	/** Most ids the backlog keeps; a result set bigger than this primes its tail one by one, as before. */
	private const BACKLOG_CAP = 10000;

	/** @var array<string,int> "post_id|lang" already primed this request. */
	private array $primed_posts = array();

	/** How many ids expectPosts() took this request; it stops at PRIME_CAP. */
	private int $expected_taken = 0;

	/**
	 * Announced posts past the request's cap, in announcement order (post_id => true):
	 * never taken by a cold miss, only by a post that is ITSELF asked — see primeForPosts().
	 *
	 * @var array<int,true>
	 */
	private array $backlog = array();

	/**
	 * Memo keys the page's list primed (primeListed()) and no post's prime has answered
	 * since: a hit on one of them is a key the list is still worth keeping.
	 *
	 * @var array<string,true>
	 */
	private array $listed = array();

	/**
	 * What this render asked alone, as list entries (`hash`, or `hash|slot:<path>` for a
	 * slot read), in the order it first asked — each saying whether it was asked ALONE
	 * (true: translateRowAt()) or inside a batch (false: prime()) — null when this request
	 * is not learning a list (recordListed()).
	 *
	 * @var array<string,bool>|null
	 */
	private ?array $list_asked = null;

	/** The language the list is learned in; a lookup in another one is not the page's. */
	private string $list_lang = '';

	/** Blog ID whose primer memos are currently held. */
	private ?int $blog_id = null;

	public function __construct( private readonly MemoryState $state, private readonly Gates $gates ) {}

	/** Drop primer and shared state memos when WordPress switches blogs within a request. */
	private function syncBlog(): void {
		$this->state->syncBlog();
		$bid = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( null !== $this->blog_id && $this->blog_id !== $bid ) {
			$this->primed_posts   = array();
			$this->expected_taken = 0;
			$this->backlog        = array();
			$this->listed         = array();
			$this->list_asked     = null;
			$this->list_lang      = '';
		}
		$this->blog_id = $bid;
	}

	/** Has this post's membership already been primed for $lang this request? */
	public function isPrimed( int $post_id, string $lang ): bool {
		$this->syncBlog();
		return isset( $this->primed_posts[ $post_id . '|' . $lang ] );
	}

	/**
	 * Prime a whole post's translations in ONE query — the single-post form of
	 * primeForPosts(). Returns the number of membership hashes the post has; zero
	 * means membership is not built yet, so the caller can fall back to parsing.
	 */
	public function primeForPost( int $post_id, string $lang ): int {
		return $this->primeForPosts( array( $post_id ), $lang )[ $post_id ] ?? 0;
	}

	/**
	 * Batch-primes posts' translations in one query (membership LEFT JOIN translations; NULL is cached as a miss).
	 * Past PRIME_CAP the rest stays unprimed (slower, never wrong), and is never marked primed.
	 *
	 * @param int[] $post_ids
	 * @return array<int,int> post_id => membership-hash count (only for posts primed)
	 */
	public function primeForPosts( array $post_ids, string $lang ): array {
		$this->syncBlog();
		if ( '' !== $lang && ServingPack::coversChain( $lang ) ) {
			$out = array();
			foreach ( self::primeIds( $post_ids ) as $post_id ) {
				$this->primed_posts[ $post_id . '|' . $lang ] = 1;
				unset( $this->state->expected[ $post_id ] );
				$out[ $post_id ] = 1;
			}
			$this->state->expected = array();
			return $out;
		}
		$out   = array();
		$need  = array();
		$asked = array();
		foreach ( self::primeIds( $post_ids ) as $post_id ) {
			// Once per request per post+lang: the render adapter AND the dynamic-data
			// seam (once per loop item) both prime, and re-priming is a wasted query.
			$memo = $post_id . '|' . $lang;
			if ( isset( $this->primed_posts[ $memo ] ) ) {
				$out[ $post_id ] = $this->primed_posts[ $memo ];
			} else {
				$need[]              = $post_id;
				$asked[ $post_id ] = true;
			}
		}
		foreach ( array_keys( $this->state->expected ) as $post_id ) {
			if ( isset( $this->primed_posts[ $post_id . '|' . $lang ] ) ) {
				unset( $this->state->expected[ $post_id ] );
			} elseif ( ! isset( $asked[ $post_id ] ) ) {
				$need[] = $post_id;
			}
		}
		// A loop past the cap: an asked post left out of the announcement takes the posts
		// announced after it (up to the cap) into this read, so item 101 primes the next
		// hundred. Only an asked post takes from the backlog, never a cold miss, and only from
		// where it stands (posts announced before it are not its loop).
		$in_backlog = array() !== $this->backlog ? array_intersect_key( $asked, $this->backlog ) : array();
		if ( array() !== $in_backlog ) {
			$keys = array_keys( $this->backlog );
			$from = min( array_map( static fn( $id ): int => (int) array_search( $id, $keys, true ), array_keys( $in_backlog ) ) );
			foreach ( array_slice( $keys, $from ) as $post_id ) {
				if ( count( $need ) >= self::PRIME_CAP ) {
					break;
				}
				unset( $this->backlog[ $post_id ] );
				if ( ! isset( $asked[ $post_id ] ) && ! isset( $this->primed_posts[ $post_id . '|' . $lang ] ) ) {
					$need[] = $post_id;
				}
			}
		}
		// Cap AFTER the memo filter, so already-primed posts never consume budget and
		// a second call on the same page picks up where the first one stopped.
		$need = array_slice( $need, 0, self::PRIME_CAP );
		if ( empty( $need ) ) {
			return $out;
		}

		global $wpdb;
		$string_post  = Schema::stringPost();
		$translations = Schema::translations();
		// The render path for a post: serves only what queryRow() would (approved, unlocked),
		// or the lock would lapse on a warm cache. Aliased so the fragment correlates.
		$serving_join = MemoryState::servingSql( 't' );
		$placeholders = MemoryState::placeholders( count( $need ), '%d' );
		$order        = MemoryState::orderColumn( 't.' );
		$langs        = self::langChain( $lang );
		$multi        = count( $langs ) > 1;
		$lang_col     = $multi ? 't.lang, ' : '';
		$lang_sql     = self::langSql( $langs, 't.lang' );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sp.post_id, sp.hash, {$lang_col}t.context, t.text, {$order}
				 FROM {$string_post} sp
				 LEFT JOIN {$translations} t ON t.hash = sp.hash AND {$lang_sql} AND ( " . MemoryState::defaultSql( 't.context' ) . " OR t.context = CONCAT('slot:post:', sp.post_id) OR t.context LIKE CONCAT('slot:post:', sp.post_id, ':%') ){$serving_join}
				 WHERE sp.post_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				...array_merge( $langs, $need )
			),
			ARRAY_A
		);

		$counts   = array_fill_keys( $need, 0 );
		$cached   = array();
		$pairs    = array();
		$best     = array();
		$by_slot  = array();
		$slots_of = array();
		foreach ( (array) $rows as $row ) {
			$pk           = $row['post_id'] . '|' . $row['hash'];
			$pairs[ $pk ] = array( (int) $row['post_id'], (string) $row['hash'] );
			$rl           = (string) ( $row['lang'] ?? ( $multi ? '' : $lang ) );
			if ( '' === $rl || null === $row['text'] ) {
				continue;
			}
			$ctx = (string) ( $row['context'] ?? '' );
			if ( str_starts_with( $ctx, TranslationMemory::SLOT_PREFIX ) ) {
				$by_slot[ $rl ][ $pk ][ $ctx ] = $row;
				$slots_of[ $pk ][ $ctx ]       = true;
			} elseif ( MemoryState::overHeld( $best[ $rl ][ $pk ] ?? null ) ) {
				$best[ $rl ][ $pk ] = $row;
			}
		}
		foreach ( $pairs as $pk => [ $owner, $hash ] ) {
			$counts[ $owner ] = ( $counts[ $owner ] ?? 0 ) + 1;
			$post_ctx         = TranslationMemory::SLOT_PREFIX . 'post:' . $owner;
			$def_served       = null;
			$post_served      = null;
			foreach ( $langs as $l ) {
				$row   = $best[ $l ][ $pk ] ?? null;
				$key   = $l . '|' . $hash;
				$text  = null !== $row ? (string) $row['text'] : null;
				$order = null !== $row && isset( $row['mark_order'] ) ? (string) $row['mark_order'] : null;
				$this->state->remember( $key, $text, $order, false );
				$cached[ $key ] = MemoryState::toCache( $text, $order );
				if ( $l === $lang ) {
					unset( $this->listed[ $key ] );
				}
				$srow   = $by_slot[ $l ][ $pk ][ $post_ctx ] ?? null;
				$skey   = $key . '|' . $post_ctx;
				$stext  = null !== $srow ? (string) $srow['text'] : $text;
				$sorder = null !== $srow ? ( isset( $srow['mark_order'] ) ? (string) $srow['mark_order'] : null ) : $order;
				$this->state->remember( $skey, $stext, $sorder, false );
				$this->state->own[ $skey ] = null !== $srow ? $stext : null; // and with it: every row this post has for the text is read
				if ( null !== $srow ) {
					$cached[ $skey ] = MemoryState::toCache( $stext, $sorder );
					if ( null === $post_served && ( null === $def_served || $l === $lang ) ) {
						$post_served = (string) $srow['text'];
					}
				}
				if ( null === $def_served && null !== $text ) {
					$def_served = $text;
				}
				foreach ( $by_slot[ $l ][ $pk ] ?? array() as $ctx => $crow ) {
					if ( $ctx === $post_ctx ) {
						continue;
					}
					$ckey   = $key . '|' . $ctx;
					$ctext  = (string) $crow['text'];
					$corder = isset( $crow['mark_order'] ) ? (string) $crow['mark_order'] : null;
					$this->state->remember( $ckey, $ctext, $corder, false );
					$this->state->own[ $ckey ] = $ctext;
					$cached[ $ckey ] = MemoryState::toCache( $ctext, $corder );
				}
			}
			foreach ( array( $def_served, $post_served ) as $t ) {
				if ( null !== $t && '' !== trim( $t, ' ' ) ) {
					$this->state->served_texts[ $owner . '|' . $lang ][] = $t;
				}
			}
			foreach ( array_keys( $slots_of[ $pk ] ?? array() ) as $ctx ) {
				if ( $ctx === $post_ctx ) {
					continue;
				}
				foreach ( $langs as $l ) {
					$crow = $by_slot[ $l ][ $pk ][ $ctx ] ?? null;
					if ( null !== $crow && '' !== trim( (string) $crow['text'], ' ' ) ) {
						$this->state->served_texts[ $owner . '|' . $lang ][] = (string) $crow['text'];
						break;
					}
					if ( isset( $best[ $l ][ $pk ] ) ) {
						break; // this language says it: what a post keeps in the one it falls back to is not served
					}
				}
			}
		}
		MemoryState::cacheRows( $cached );

		foreach ( $counts as $post_id => $count ) {
			foreach ( $langs as $l ) {
				$this->primed_posts[ $post_id . '|' . $l ] = $count;
			}
			$this->state->served_texts[ $post_id . '|' . $lang ] ??= array();
			unset( $this->state->expected[ $post_id ] );
			if ( isset( $asked[ $post_id ] ) ) {
				$out[ $post_id ] = $count;
			}
		}
		return $out;
	}

	/**
	 * Notes posts the render is about to print, without a query, so the next prime takes them in one. Only a hint.
	 *
	 * @param int[] $post_ids
	 */
	public function expectPosts( array $post_ids ): void {
		$this->syncBlog();
		foreach ( self::primeIds( $post_ids ) as $post_id ) {
			if ( $this->expected_taken >= self::PRIME_CAP ) {
				// Past the cap: kept for a loop that reaches it (primeForPosts()).
				if ( count( $this->backlog ) < self::BACKLOG_CAP && ! isset( $this->state->expected[ $post_id ] ) ) {
					$this->backlog[ $post_id ] = true;
				}
				continue;
			}
			if ( ! isset( $this->state->expected[ $post_id ] ) ) {
				$this->state->expected[ $post_id ] = true;
				++$this->expected_taken;
			}
		}
	}

	/**
	 * Normalise a caller's post-id list into the ids worth priming: ints, positive,
	 * de-duplicated, order preserved. Pure, so the batch rules are unit-testable.
	 *
	 * @param int[] $post_ids
	 * @return int[]
	 */
	private static function primeIds( array $post_ids ): array {
		$ids = array();
		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id > 0 ) {
				$ids[ $post_id ] = true;
			}
		}
		return array_keys( $ids );
	}

	/**
	 * The exact texts the structural layer already served in $lang for these posts, so the HTML seam can stand
	 * down (it asks per text token: a served translation can share a run with a localized figure).
	 *
	 * @param int[] $post_ids
	 * @return array<string,true> translated text => true
	 */
	public function servedTexts( array $post_ids, string $lang ): array {
		$this->syncBlog();
		$ids = self::primeIds( $post_ids );
		if ( empty( $ids ) || '' === $lang ) {
			return array();
		}
		// A post primed for this language is already read: primeForPosts() ran the same
		// join under the same conditions, so its rows ($served_texts) are this answer.
		// A post nobody primed is asked as before.
		$rows = array();
		$ask  = array();
		$from_pack = $this->servedTextsFromPack( $ids, $lang );
		if ( null !== $from_pack ) {
			$rows = $from_pack;
		} else {
			foreach ( $ids as $id ) {
				if ( isset( $this->state->served_texts[ $id . '|' . $lang ] ) ) {
					array_push( $rows, ...$this->state->served_texts[ $id . '|' . $lang ] );
				} else {
					$ask[] = $id;
				}
			}
		}
		if ( array() !== $ask ) {
			global $wpdb;
			$string_post  = Schema::stringPost();
			$translations = Schema::translations();
			$serving      = MemoryState::servingSql( 't' );
			$placeholders = MemoryState::placeholders( count( $ask ), '%d' );
			$langs        = self::langChain( $lang );
			$lang_sql     = self::langSql( $langs, 't.lang' );
			$marks        = MemoryState::placeholders( count( $langs ) );
			$first        = count( $langs ) > 1 ? " AND NOT EXISTS ( SELECT 1 FROM {$translations} f WHERE f.hash = t.hash AND FIELD( f.lang, {$marks} ) BETWEEN 1 AND FIELD( t.lang, {$marks} ) - 1 AND ( f.context = t.context OR " . MemoryState::defaultSql( 'f.context' ) . ' )' . MemoryState::servingSql( 'f' ) . ' )' : ''; // a language that says it goes before the ones it falls back to
			array_push(
				$rows,
				...(array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT t.text
						 FROM {$string_post} sp
						 JOIN {$translations} t ON t.hash = sp.hash AND {$lang_sql} AND ( " . MemoryState::defaultSql( 't.context' ) . " OR t.context = CONCAT('slot:post:', sp.post_id) OR t.context LIKE CONCAT('slot:post:', sp.post_id, ':%') ){$serving}{$first}
						 WHERE sp.post_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
						...array_merge( $langs, '' !== $first ? array_merge( $langs, $langs ) : array(), $ask )
					)
				)
			);
		}
		$out = array();
		foreach ( $rows as $text ) {
			$text         = trim( (string) $text );
			$out[ $text ] = true;
		// A tagged translation prints as several text nodes, so each tag-free piece is
		// registered too, decoded as Seam\Segmenter::mark() decodes a token.
			if ( false === strpos( $text, '<' ) ) {
				continue;
			}
			foreach ( preg_split( '/<[^>]*>/', $text ) ?: array() as $piece ) {
				$piece = trim( html_entity_decode( $piece, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				if ( '' !== $piece ) {
					$out[ $piece ] = true;
				}
			}
		}
		return $out;
	}

	/**
	 * The source text of every unit these posts own, so the seam does not collect pieces of them on a source
	 * render (the cutters disagree on unit edges, L13638). By membership: one small indexed query.
	 *
	 * @param int[] $post_ids
	 * @return array<int,string> The raw source text of each row, deduplicated.
	 */
	public function ownedTexts( array $post_ids ): array {
		$ids = self::primeIds( $post_ids );
		if ( empty( $ids ) ) {
			return array();
		}
		global $wpdb;
		$strings      = Schema::strings();
		$string_post  = Schema::stringPost();
		$placeholders = MemoryState::placeholders( count( $ids ), '%d' );
		$rows         = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT s.source_text
				 FROM {$string_post} sp
				 JOIN {$strings} s ON s.hash = sp.hash
				 WHERE sp.post_id IN ({$placeholders}) AND s.source_text <> ''", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...$ids
			)
		);
		$out = array();
		foreach ( $rows as $text ) {
			$text = trim( (string) $text );
			if ( '' !== $text ) {
				$out[] = $text;
			}
		}
		return $out;
	}

	/**
	 * Would translate() answer this hash in $lang without asking the database (request memo
	 * or object cache)? For a caller deciding whether a batch read is worth it
	 * (TaxonomyTranslator::term()).
	 */
	public function answersWithoutQuery( string $hash, string $lang ): bool {
		if ( '' !== $lang && ServingPack::coversChain( $lang ) ) {
			return true;
		}
		foreach ( self::langChain( $lang ) as $code ) {
			$key = $code . '|' . $hash;
			if ( array_key_exists( $key, $this->state->cache ) ) {
				if ( null !== $this->state->cache[ $key ] ) {
					return true;
				}
				continue;
			}
			$found  = false;
			$cached = MemoryState::cached( $key, $found );
			if ( ! $found ) {
				return false;
			}
			if ( null !== MemoryState::fromCache( $cached )[0] ) {
				return true;
			}
		}
		return true;
	}

	/**
	 * Batch-primes the request memo for a set of hashes: object cache first, then one query
	 * for what is still missing. $skeletons: while identity re-key is owed, each tagged old
	 * key joins the same IN(). $slots (hash => slot[]): slot contexts for slotted hashes join
	 * the same query (0 extra queries when empty or no hash is slotted).
	 *
	 * @param string[]               $hashes
	 * @param string[]               $skeletons
	 * @param array<string,string[]> $slots
	 */
	public function prime( array $hashes, string $lang, array $skeletons = array(), array $slots = array() ): void {
		$this->syncBlog();
		if ( '' !== $lang && ServingPack::coversChain( $lang ) ) {
			return;
		}
		foreach ( $skeletons as $skeleton ) {
			$hashes[] = (string) $this->state->oldKeyOwed( (string) $skeleton );
		}
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( empty( $hashes ) ) {
			return;
		}

		// Serve what the object cache already has; collect the rest across $lang and its fallbacks.
		$langs      = self::langChain( $lang );
		$need       = array();
		$need_slots = array();
		$noted      = false; // PrimeList: this batch is one read the page's list can take over (listNote()).
		$slotted    = array() !== $slots ? $this->gates->slottedHashes() : array();
		foreach ( $langs as $code ) {
			foreach ( $hashes as $hash ) {
				$key = $code . '|' . $hash;
				if ( array_key_exists( $key, $this->state->cache ) ) {
					$noted = $this->listNote( $key, true, false ) || $noted;
					continue;
				}
				$noted  = $this->listNote( $key, false, false ) || $noted;
				$found  = false;
				$cached = MemoryState::cached( $key, $found );
				if ( $found ) {
					[ $text, $order ] = MemoryState::fromCache( $cached );
					$this->state->remember( $key, $text, $order, false );
				} else {
					$need[ $key ] = array( $code, (string) $hash );
				}
			}
			foreach ( $slots as $hash => $raw_slots ) {
				if ( ! isset( $slotted[ $hash ] ) ) {
					continue;
				}
				foreach ( array_unique( array_filter( array_map( 'strval', $raw_slots ) ) ) as $raw ) {
					$context = Gates::slotContext( $raw );
					if ( '' === $context ) {
						continue;
					}
					$key = $code . '|' . $hash . '|' . $context;
					if ( array_key_exists( $key, $this->state->cache ) ) {
						$noted = $this->listNote( $key, true, false ) || $noted;
						continue;
					}
					$noted  = $this->listNote( $key, false, false ) || $noted;
					$found  = false;
					$cached = MemoryState::cached( $key, $found );
					if ( $found ) {
						[ $text, $order ] = MemoryState::fromCache( $cached );
						$this->state->remember( $key, $text, $order, false );
					} else {
						$need_slots[ $key ] = array( $code, (string) $hash, $context );
					}
				}
			}
		}
		$this->state->list_reads += $noted ? 1 : 0;
		if ( empty( $need ) && empty( $need_slots ) ) {
			return;
		}

		global $wpdb;
		$table          = Schema::translations();
		$query_hashes   = array_values( array_unique( array_merge( array_column( $need, 1 ), array_column( $need_slots, 1 ) ) ) );
		$query_langs    = array_values( array_unique( array_merge( array_column( $need, 0 ), array_column( $need_slots, 0 ) ) ) );
		$extra_contexts = empty( $need_slots ) ? array() : array_values( array_unique( array_column( $need_slots, 2 ) ) );
		$placeholders   = MemoryState::placeholders( count( $query_hashes ) );
		$multi          = count( $query_langs ) > 1;
		$lang_col       = $multi ? 'lang, ' : '';
		$lang_sql       = self::langSql( $query_langs );
		$args           = array_merge( $query_hashes, $query_langs, $extra_contexts );
		// The primer warms what the render will ask for, so it must answer the same
		// question the render would — see servingSql().
		$serving_sql = MemoryState::servingSql();
		$order       = MemoryState::orderColumn();
		$context_sql = empty( $extra_contexts )
			? MemoryState::defaultSql()
			: "context IN ('', '" . TranslationMemory::PREVIOUS_CONTEXT . "'" . str_repeat( ', %s', count( $extra_contexts ) ) . ')';

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT hash, {$lang_col}context, text, {$order} FROM {$table} WHERE hash IN ({$placeholders}) AND {$lang_sql} AND {$context_sql}{$serving_sql}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				...$args
			),
			ARRAY_A
		);

		$best    = array(); // `''` over the previous text's (defaultSql())
		$by_slot = array();
		foreach ( (array) $rows as $row ) {
			$rl  = (string) ( $row['lang'] ?? $query_langs[0] );
			$ctx = (string) ( $row['context'] ?? '' );
			if ( str_starts_with( $ctx, TranslationMemory::SLOT_PREFIX ) ) {
				$by_slot[ $rl . '|' . (string) $row['hash'] . '|' . $ctx ] = $row;
			} elseif ( MemoryState::overHeld( $best[ $rl . '|' . $row['hash'] ] ?? null ) ) {
				$best[ $rl . '|' . $row['hash'] ] = $row;
			}
		}
		// Cache default hits and misses, so neither this request nor the next re-queries them.
		foreach ( $need as $key => [ $code, $hash ] ) {
			$row = $best[ $code . '|' . $hash ] ?? null;
			$this->state->remember( $key, null === $row ? null : (string) $row['text'], isset( $row['mark_order'] ) ? (string) $row['mark_order'] : null );
		}
		foreach ( $need_slots as $key => [ $code, $hash, $context ] ) {
			$row = $by_slot[ $code . '|' . $hash . '|' . $context ] ?? $best[ $code . '|' . $hash ] ?? null;
			$this->state->remember( $key, null === $row ? null : (string) $row['text'], isset( $row['mark_order'] ) ? (string) $row['mark_order'] : null );
		}
	}

	/**
	 * Primes in one read the keys the last render of this page looked up alone (Render\PrimeList: `hash` or
	 * `hash|slot:<path>`).
	 *
	 * @param string[] $entries
	 */
	public function primeListed( array $entries, string $lang ): void {
		$this->syncBlog();
		if ( '' !== $lang && ServingPack::coversChain( $lang ) ) {
			return;
		}
		$langs = '' === $lang ? array() : self::langChain( $lang );
		$need  = array();
		foreach ( $entries as $entry ) {
			[ $hash, $context ] = array_pad( explode( '|', (string) $entry, 2 ), 2, '' );
			if ( '' === $hash || array() === $langs || ( '' !== $context && ( ! str_starts_with( $context, TranslationMemory::SLOT_PREFIX ) || ! isset( $this->gates->slottedHashes()[ $hash ] ) ) ) ) {
				continue;
			}
			foreach ( $langs as $code ) {
				$key = $code . '|' . $hash . ( '' === $context ? '' : '|' . $context );
				if ( array_key_exists( $key, $this->state->cache ) ) {
					continue;
				}
				$found  = false;
				$cached = MemoryState::cached( $key, $found );
				if ( $found ) {
					[ $text, $order ] = MemoryState::fromCache( $cached );
					$this->state->remember( $key, $text, $order, false );
					if ( $code === $lang ) {
						$this->listed[ $key ] = true;
					}
					continue;
				}
				$need[ $key ] = array( $code, $hash, $context );
			}
		}
		if ( array() === $need ) {
			return;
		}

		global $wpdb;
		$order = MemoryState::orderColumn();
		// A chunk asks '' beside its own slots for its own hashes: a slot entry and the
		// default it inherits are answered by the same statement, whichever chunk it is in.
		foreach ( array_chunk( $need, self::LIST_CHUNK, true ) as $chunk ) {
			$hashes   = array_values( array_unique( array_column( $chunk, 1 ) ) );
			$q_langs  = array_values( array_unique( array_column( $chunk, 0 ) ) );
			$contexts = array_values( array_unique( array_filter( array_column( $chunk, 2 ) ) ) );
			$in       = MemoryState::placeholders( count( $hashes ) );
			$slots    = str_repeat( ', %s', count( $contexts ) );
			$lang_col = count( $q_langs ) > 1 ? 'lang, ' : '';
			$lang_sql = self::langSql( $q_langs );
			$rows     = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT hash, ' . $lang_col . 'context, text, ' . $order . ' FROM ' . Schema::translations() . " WHERE hash IN ({$in}) AND {$lang_sql} AND context IN ('', '" . TranslationMemory::PREVIOUS_CONTEXT . "'{$slots})" . MemoryState::servingSql(), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					...array_merge( $hashes, $q_langs, $contexts )
				),
				ARRAY_A
			);
			$by = array();
			foreach ( $rows as $row ) {
				$rl = (string) ( $row['lang'] ?? $q_langs[0] );
				$by[ $rl . '|' . (string) $row['hash'] . '|' . (string) $row['context'] ] = $row;
			}
			foreach ( $chunk as $key => [ $code, $hash, $context ] ) {
				$row = ( '' !== $context ? ( $by[ $code . '|' . $hash . '|' . $context ] ?? null ) : null ) ?? ( $by[ $code . '|' . $hash . '|' ] ?? null ) ?? ( $by[ $code . '|' . $hash . '|' . TranslationMemory::PREVIOUS_CONTEXT ] ?? null );
				$this->state->remember( $key, null === $row ? null : (string) $row['text'], isset( $row['mark_order'] ) ? (string) $row['mark_order'] : null );
				if ( $code === $lang ) {
					$this->listed[ $key ] = true;
				}
			}
		}
	}

	/** @return list<string> $lang followed by its active fallback chain. */
	private static function langChain( string $lang ): array {
		return array_merge( array( $lang ), Registry::fallbacksFor( $lang ) );
	}

	/**
	 * Served texts for $ids in $lang read directly from OPcache ServingPack, or null to use SQL.
	 *
	 * @param int[] $ids
	 * @return list<string>|null
	 */
	private function servedTextsFromPack( array $ids, string $lang ): ?array {
		$langs = self::langChain( $lang );
		$packs = array();
		foreach ( $langs as $code ) {
			$pack = ServingPack::forLang( $code );
			if ( null === $pack || null === $pack['p'] ) {
				return null;
			}
			$packs[ $code ] = $pack;
		}
		$rows = array();
		foreach ( $ids as $id ) {
			$post_ctx = TranslationMemory::SLOT_PREFIX . 'post:' . $id;
			$sub_pfx  = $post_ctx . ':';
			$seen_h   = array();
			foreach ( $packs as $pack ) {
				foreach ( $pack['p'][ $id ] ?? array() as $h ) {
					$seen_h[ $h ] = true;
				}
			}
			foreach ( array_keys( $seen_h ) as $h ) {
				$said = array();
				foreach ( $packs as $pack ) {
					if ( isset( $pack['d'][ $h ] ) ) {
						$row = ServingPack::decode( $pack['d'][ $h ] );
						if ( null !== $row && '' !== trim( $row['text'], ' ' ) ) {
							$rows[] = $row['text'];
						}
					}
					foreach ( $pack['s'][ $h ] ?? array() as $ctx => $entry ) {
						if ( ! isset( $said[ $ctx ] ) && ( $ctx === $post_ctx || str_starts_with( $ctx, $sub_pfx ) ) ) {
							$said[ $ctx ] = true;
							$row          = ServingPack::decode( $entry );
							if ( null !== $row && '' !== trim( $row['text'], ' ' ) ) {
								$rows[] = $row['text'];
							}
						}
					}
					if ( isset( $pack['d'][ $h ] ) ) {
						break; // this language says it: the ones it falls back to are not served
					}
				}
			}
		}
		return $rows;
	}

	/** @param list<string> $langs */
	private static function langSql( array $langs, string $col = 'lang' ): string {
		return 1 === count( $langs ) ? "{$col} = %s" : "{$col} IN (" . MemoryState::placeholders( count( $langs ) ) . ')';
	}

	/** Start learning the page's list: from here on, every serving lookup in $lang that no post's prime answered is noted (listNote()). */
	public function recordListed( string $lang ): void {
		$this->list_asked = array();
		$this->list_lang  = $lang;
		$this->state->list_reads = 0;
	}

	/**
	 * Is this render learning the page's list in $lang (recordListed())? Every anonymous clean GET of a translated
	 * page is: what it asks alone becomes the list, and its warm views answer it in the list's one read.
	 */
	public function learningList( string $lang ): bool {
		return null !== $this->list_asked && $lang === $this->list_lang;
	}

	/**
	 * What this render asked alone and how many reads that was; stops learning. Single lookups come first, then
	 * batches' keys, so a big batch cut at PrimeList::CAP cannot push out the keys that cost a read each.
	 *
	 * @return array{0:string[],1:int}
	 */
	public function listedAsked(): array {
		$noted            = $this->list_asked ?? array();
		$asked            = array_merge( array_keys( array_filter( $noted ) ), array_keys( array_diff_key( $noted, array_filter( $noted ) ) ) );
		$reads            = $this->state->list_reads;
		$this->list_asked = null;
		$this->state->list_reads = 0;
		return array( $asked, $reads );
	}

	/**
	 * Notes a serving lookup of $key for the page's list; true when new to it. A key reached
	 * without a memo hit is residual; a memo hit counts only if the list primed it. First
	 * sightings only, so the list does not flip. $alone: a lookup of its own or a batch key.
	 */
	public function listNote( string $key, bool $memo, bool $alone = true ): bool {
		if ( null === $this->list_asked || ( $memo && ! isset( $this->listed[ $key ] ) ) || ! str_starts_with( $key, $this->list_lang . '|' ) ) {
			return false;
		}
		$entry = substr( $key, strlen( $this->list_lang ) + 1 );
		if ( isset( $this->list_asked[ $entry ] ) ) {
			return false;
		}
		$this->list_asked[ $entry ] = $alone;
		return true;
	}
}
