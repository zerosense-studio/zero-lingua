<?php
/**
 * The slot and link gates: which hashes carry a slot or a link row, and the bulk scope that forgets them once
 * (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Registry;

final class Gates {

	/**
	 * The `context` column is VARCHAR(100). A slot path that would not fit is simply
	 * NOT slot-fixable and inherits the generic translation — one format, never two,
	 * and the failure falls on the «exactly as today» side.
	 */
	private const SLOT_CONTEXT_MAX = 100;

	/** The gate: the materialised set of hashes with at least one slot row. */
	private const SLOT_HASHES_OPTION = Persisted::SLOT_HASHES;

	/** The head of a stored gate: this prefix plus the generation the list was rebuilt under. No hash (32 hex) can be it. */
	private const GATE_GEN_MARK = 'gen:';

	/** The gate: hashes that carry at least one link row. See SLOT_HASHES_OPTION — same reasons. */
	private const LINK_HASHES_OPTION = Persisted::LINK_HASHES;

	/** The gate: image hashes that carry at least one per-language replacement. */
	private const MEDIA_HASHES_OPTION = Persisted::MEDIA_HASHES;

	/**
	 * The gate, flipped to hash => true, memoized per request. Null = not read yet;
	 * the read is lazy so a page that declares no slot never pays for it.
	 *
	 * @var array<string,true>|null
	 */
	private ?array $slotted = null;

	/**
	 * How many writingInBulk() scopes are open around this instance's writes, and whether
	 * a slot or link write inside them still owes the gates their forget (forgetSlotted()).
	 */
	private int $gate_bulk = 0;

	private bool $gate_owed = false;

	/** Whether this instance registered the shutdown that pays a forget a fatal left owed (writingInBulk()). */
	private bool $gate_shutdown = false;

	/** @var array<string,true>|null the link gate, flipped, per request; null = not read yet */
	private ?array $linked = null;

	/** @var array<string,true>|null the media gate, flipped, per request; null = not read yet */
	private ?array $media = null;

	/** Blog ID whose request-scoped gate memos are currently held. */
	private ?int $blog_id = null;

	public function __construct( private readonly MemoryState $state, private readonly PurgeQueue $purge, private readonly TranslationHistory $history ) {}

	/** Drop gate and shared link memos when WordPress switches blogs within a request. */
	private function syncBlog(): void {
		$this->state->syncBlog();
		$bid = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( null !== $this->blog_id && $this->blog_id !== $bid ) {
			$this->slotted = null;
			$this->linked  = null;
			$this->media   = null;
		}
		$this->blog_id = $bid;
	}

	/**
	 * The `context` this slot maps to, or '' when it cannot be slot-scoped (too long for the
	 * column). Public and static: writer and reader must agree byte for byte.
	 */
	public static function slotContext( ?string $slot ): string {
		$slot = null === $slot ? '' : trim( $slot );
		if ( '' === $slot ) {
			return '';
		}
		$context = TranslationMemory::SLOT_PREFIX . $slot;
		return strlen( $context ) <= self::SLOT_CONTEXT_MAX ? $context : '';
	}

	/**
	 * The context a read should use: '' unless this hash has a slot row somewhere. Asked before the serving cache,
	 * since the primers warm `lang|hash` and a slot reader asking after would get the generic.
	 */
	public function slotContextFor( string $hash, ?string $slot ): string {
		$context = self::slotContext( $slot );
		if ( '' === $context ) {
			return '';
		}
		$slotted = $this->slottedHashes();
		return isset( $slotted[ $hash ] ) ? $context : '';
	}

	/**
	 * The gate's set, read once per request and only when somebody declares a slot.
	 *
	 * @return array<string,true>
	 */
	public function slottedHashes(): array {
		$this->syncBlog();
		if ( null !== $this->slotted ) {
			return $this->slotted;
		}
		// The generation BEFORE the scan: see gateGeneration().
		$generation = self::gateGeneration();
		// Inside a bulk that has written (writingInBulk()), the stored set predates this
		// request's own rows: scan, and store nothing — the forget at the end of the bulk
		// would throw it away.
		$stored = $this->gate_owed ? null : self::storedGate( self::SLOT_HASHES_OPTION, $generation );
		if ( null === $stored ) {
			$stored = $this->rebuildSlotted( $generation, ! $this->gate_owed );
		}
		$set = array();
		foreach ( $stored as $hash ) {
			$set[ (string) $hash ] = true;
		}
		return $this->slotted = $set;
	}

	/**
	 * Recompute the set from the table and store it. The ONE place the unindexed scan is allowed to happen — on a
	 * miss after an override was written, not per request.
	 *
	 * @return string[]
	 */
	private function rebuildSlotted( string $generation, bool $store = true ): array {
		global $wpdb;
		$table  = Schema::translations();
		// SLOT ROWS ONLY, not «every row with a context»: since 0.9 a context can also be a
		// gettext correction's or a group's (standsAlone()), and a hash of one of those in
		// this set would send every slot reader of the same words down the two-row query
		// for an override that is not a slot's. `slot:` carries no LIKE wildcard.
		$hashes = array_map(
			'strval',
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT hash FROM {$table} WHERE context LIKE %s", TranslationMemory::SLOT_PREFIX . '%' ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- a link row (LINK_PREFIX) is not a slot
		);
		if ( $store ) {
			self::storeGate( self::SLOT_HASHES_OPTION, $generation, $hashes );
		}
		return $hashes;
	}

	/**
	 * The gates' generation: a random token every slot or link write turns (forgetSlotted()), stored at the head
	 * of each rebuilt set (storeGate()).
	 */
	private static function gateGeneration(): string {
		return (string) ( wp_load_alloptions()[ Persisted::GATE_GENERATION ] ?? '' );
	}

	/**
	 * Stores a gate's set as a flat list with its generation first: older releases read the
	 * gate as one list (rollback safety). `false` = not autoloaded.
	 *
	 * @param string[] $hashes
	 */
	private static function storeGate( string $option, string $generation, array $hashes ): void {
		update_option( $option, array_merge( array( self::GATE_GEN_MARK . $generation ), $hashes ), false );
	}

	/**
	 * A gate's stored set when rebuilt under $generation; null is a miss. A plain list with no head is the set of
	 * generation '' (trusted until the first write); an unreleased {gen, hashes} pair is a miss.
	 *
	 * @return string[]|null
	 */
	private static function storedGate( string $option, string $generation ): ?array {
		$stored = get_option( $option, false );
		if ( ! is_array( $stored ) || isset( $stored['hashes'] ) ) {
			return null;
		}
		$stored = array_values( $stored );
		$head   = $stored[0] ?? null;
		$built  = '';
		if ( is_string( $head ) && str_starts_with( $head, self::GATE_GEN_MARK ) ) {
			$built = substr( $head, strlen( self::GATE_GEN_MARK ) );
			array_shift( $stored );
		}
		return $generation === $built ? $stored : null;
	}

	/**
	 * Forget the gate. Called when a slot row is created or deleted — the only two events that can change the set,
	 * and both are human-initiated and rare.
	 */
	public function forgetSlotted(): void {
		$this->syncBlog();
		$this->slotted          = null;
		$this->linked           = null;
		$this->media            = null;
		$this->state->link_memo = array();
		$this->forgetGateOptions( self::SLOT_HASHES_OPTION, self::LINK_HASHES_OPTION, self::MEDIA_HASHES_OPTION );
		ServingPack::bump();
	}

	/** Forget the media gate after an image replacement is written or removed. */
	public function forgetMedia(): void {
		$this->syncBlog();
		$this->media = null;
		$this->forgetGateOptions( self::MEDIA_HASHES_OPTION );
		ServingPack::bump();
	}

	private function forgetGateOptions( string ...$options ): void {
		if ( $this->gate_bulk > 0 ) {
			$this->gate_owed = true;
			if ( ! $this->gate_shutdown ) {
				$this->gate_shutdown = true;
				register_shutdown_function( fn() => $this->payOwedForget() );
			}
			return;
		}
		update_option( Persisted::GATE_GENERATION, bin2hex( random_bytes( 8 ) ), true );
		foreach ( $options as $opt ) {
			delete_option( $opt );
		}
	}

	/** True when this site (or $lang's fallback chain when given) has at least one translated image replacement. */
	public function hasMedia( ?string $lang = null ): bool {
		return array() !== $this->mediaHashes( $lang );
	}

	/**
	 * Image hashes that carry a translation, read once per request and rebuilt only after a write.
	 *
	 * @return array<string,true>
	 */
	public function mediaHashes( ?string $lang = null ): array {
		$this->syncBlog();
		if ( null !== $lang && '' !== $lang && ! $this->gate_owed && ServingPack::coversChain( $lang ) ) {
			$out = array();
			foreach ( array_merge( array( $lang ), Registry::fallbacksFor( $lang ) ) as $code ) {
				$pack = ServingPack::forLang( $code );
				if ( null !== $pack && array() !== $pack['m'] ) {
					$out += $pack['m'];
				}
			}
			return $out;
		}
		if ( null !== $this->media ) {
			return $this->media;
		}
		$generation = self::gateGeneration();
		$stored     = $this->gate_owed ? null : self::storedGate( self::MEDIA_HASHES_OPTION, $generation );
		if ( null === $stored ) {
			global $wpdb;
			$stored = array();
			if ( isset( $wpdb ) && $wpdb instanceof \wpdb ) {
				$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
					'SELECT DISTINCT t.hash, s.source_text FROM ' . Schema::translations() . ' t JOIN ' . Schema::strings() . " s ON s.hash = t.hash WHERE t.context = '' AND t.text <> '' AND ( s.source_text LIKE 'http://%' OR s.source_text LIKE 'https://%' )",
					ARRAY_A
				);
				foreach ( $rows as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					$src = is_scalar( $row['source_text'] ?? null ) ? (string) $row['source_text'] : '';
					if ( MediaLibrary::looksLikeImageUrl( $src ) || str_contains( $src, '/uploads/' ) ) {
						$stored[] = is_scalar( $row['hash'] ?? null ) ? (string) $row['hash'] : '';
					}
				}
			}
			if ( ! $this->gate_owed ) {
				self::storeGate( self::MEDIA_HASHES_OPTION, $generation, $stored );
			}
		}
		$set = array();
		foreach ( $stored as $hash ) {
			$set[ (string) $hash ] = true;
		}
		return $this->media = $set;
	}

	/**
	 * A dump of slot or link writes forgets the gates once, at its end and after every row (the order
	 * gateGeneration() needs), instead of per write.
	 *
	 * @template T
	 * @param callable():T $writes
	 * @return T
	 */
	public function writingInBulk( callable $writes ) {
		++$this->gate_bulk;
		try {
			return $writes();
		} finally {
			--$this->gate_bulk;
			if ( 0 === $this->gate_bulk && $this->gate_owed ) {
				$this->gate_owed = false;
				$this->forgetSlotted();
			}
		}
	}

	/**
	 * At shutdown: the forget a bulk still owes — one the process died inside, of a fatal
	 * (writingInBulk()). Nothing when the bulk ended: its `finally` paid it.
	 */
	private function payOwedForget(): void {
		if ( ! $this->gate_owed ) {
			return;
		}
		$this->gate_owed = false;
		$this->gate_bulk = 0; // the scopes a fatal left open: forgetSlotted() then pays it now
		$this->forgetSlotted();
	}

	/** A link row's `context` for mark $mark (1-based). */
	public static function linkContext( int $mark ): string {
		return TranslationMemory::LINK_PREFIX . max( 1, $mark );
	}

	/** The mark a `context` names, or null when it is not a link row's. */
	public static function linkMark( string $context ): ?int {
		return 1 === preg_match( '/\Alink:([1-9]\d{0,3})\z/', $context, $m ) ? (int) $m[1] : null;
	}

	/**
	 * The destinations a paragraph's links carry in one language: mark => URL.
	 *
	 * @return array<int,string>
	 */
	public function linkVersions( string $hash, string $lang, bool $approved_only = true ): array {
		if ( $approved_only && ! $this->gate_owed && '' !== $lang && ServingPack::coversChain( $lang ) ) {
			$out = array();
			foreach ( array_merge( array( $lang ), Registry::fallbacksFor( $lang ) ) as $code ) {
				$pack = ServingPack::forLang( $code );
				if ( null === $pack || ! isset( $pack['l'][ $hash ] ) ) {
					continue;
				}
				foreach ( $pack['l'][ $hash ] as $mark => $url ) {
					if ( ! isset( $out[ $mark ] ) ) {
						$out[ $mark ] = $url;
					}
				}
			}
			return $out;
		}
		$out   = array();
		$langs = $approved_only ? array_merge( array( $lang ), Registry::fallbacksFor( $lang ) ) : array( $lang );
		foreach ( $langs as $code ) {
			foreach ( $this->linkRows( $hash, $code, true ) as $mark => $row ) {
				if ( ! isset( $out[ $mark ] ) && ( ! $approved_only || TranslationMemory::isApprovedState( $row['review'] ) ) ) {
					$out[ $mark ] = $row['url'];
				}
			}
		}
		return $out;
	}

	/**
	 * Every link row of these paragraphs in one language, review included — for the bar
	 * (PanelRoutes::withServedHrefs), which shows a draft as a draft. One query for the lot.
	 *
	 * @param string[] $hashes
	 * @return array<string,array<int,array{url:string,review:string}>> hash => mark => row
	 */
	public function linkRowsFor( array $hashes, string $lang, bool $serving = false ): array {
		$gate   = $this->linkedHashes();
		$hashes = array_values( array_filter( array_unique( array_map( 'strval', $hashes ) ), static fn( string $h ): bool => isset( $gate[ $h ] ) ) );
		if ( array() === $hashes ) {
			return array();
		}
		global $wpdb;
		$in   = MemoryState::placeholders( count( $hashes ) );
		$rows = (array) $wpdb->get_results(
			// SERVING leaves a LOCKED source out, as every served read does (lockedOutSql):
			// a locked paragraph is served as written, its links included.
			$wpdb->prepare( 'SELECT hash, context, text, review FROM ' . Schema::translations() . " WHERE hash IN ({$in}) AND lang = %s AND context LIKE %s" . ( $serving ? MemoryState::lockedOutSql() : '' ), ...array_merge( $hashes, array( $lang, TranslationMemory::LINK_PREFIX . '%' ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- the IN list is built of %s above
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$mark = self::linkMark( (string) ( $row['context'] ?? '' ) );
			if ( null !== $mark && '' !== trim( (string) $row['text'] ) ) {
				$out[ (string) $row['hash'] ][ $mark ] = array(
					'url'    => (string) $row['text'],
					'review' => (string) $row['review'],
				);
			}
		}
		return $out;
	}

	/**
	 * ONE link row, in the shape rowForUndo() photographs a translation — the prior
	 * state the write policy reads and the undo puts back. Null = no such row.
	 *
	 * @return array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updated_at:string}|null
	 */
	public function linkRow( string $hash, string $lang, int $mark ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT text, origin, review, locked, ai_model, updated_at FROM ' . Schema::translations() . ' WHERE hash = %s AND lang = %s AND context = %s', $hash, $lang, self::linkContext( $mark ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			ARRAY_A
		);
		return is_array( $row ) ? TranslationRows::undoRow( $row ) : null;
	}

	/** Write a link's destination for one language. */
	public function setLinkVersion( string $hash, string $lang, int $mark, string $url, string $review, string $origin = TranslationMemory::ORIGIN_HUMAN ): bool {
		$url = trim( $url );
		if ( $mark < 1 || '' === $url || strlen( $url ) > TranslationMemory::LINK_URL_MAX ) {
			return false;
		}
		global $wpdb;
		$ok = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . Schema::translations() . " (hash, lang, context, text, origin, review, ai_model, updated_by)
				 VALUES (%s, %s, %s, %s, %s, %s, NULL, %d)
				 ON DUPLICATE KEY UPDATE
					text = VALUES(text), origin = VALUES(origin), review = VALUES(review),
					ai_model = NULL, updated_by = VALUES(updated_by), updated_at = CURRENT_TIMESTAMP", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$hash,
				$lang,
				self::linkContext( $mark ),
				$url,
				$origin,
				$review,
				get_current_user_id()
			)
		);
		$this->forgetSlotted(); // the gate has to learn this hash, or the destination is stored and never served
		$this->purge->markDirty( $hash );
		if ( false !== $ok ) {
			$this->history->record( $hash, $lang, self::linkContext( $mark ), TranslationHistory::kindOf( $origin, null ), $review );
		}
		return false !== $ok;
	}

	/** Remove a link's destination for one language. Whether a row actually went. */
	public function deleteLinkVersion( string $hash, string $lang, int $mark ): bool {
		global $wpdb;
		$deleted = $wpdb->delete(
			Schema::translations(),
			array( 'hash' => $hash, 'lang' => $lang, 'context' => self::linkContext( $mark ) ),
			array( '%s', '%s', '%s' )
		);
		if ( $deleted ) {
			$this->forgetSlotted();
			$this->purge->markDirty( $hash );
			$this->history->record( $hash, $lang, self::linkContext( $mark ), TranslationHistory::CLEAR );
		}
		return (bool) $deleted;
	}

	/**
	 * Every link row, for the JSON export: lang => hash => mark => {url, review}.
	 *
	 * @return array<string,array<string,array<int,array{url:string,review:string}>>>
	 */
	public function allLinkVersionsByLang(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT hash, lang, context, text, review FROM ' . Schema::translations() . ' WHERE context LIKE %s', TranslationMemory::LINK_PREFIX . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$out  = array();
		foreach ( $rows as $row ) {
			$mark = self::linkMark( (string) ( $row['context'] ?? '' ) );
			if ( null !== $mark && '' !== trim( (string) $row['text'] ) ) {
				$out[ (string) $row['lang'] ][ (string) $row['hash'] ][ $mark ] = array(
					'url'    => (string) $row['text'],
					'review' => (string) $row['review'],
				);
			}
		}
		return $out;
	}

	/**
	 * One paragraph's link rows in one language, memoized for the request — no query at
	 * all for a hash outside the gate.
	 *
	 * @return array<int,array{url:string,review:string}>
	 */
	private function linkRows( string $hash, string $lang, bool $serving ): array {
		$this->syncBlog();
		$key = $lang . '|' . $hash . ( $serving ? '|served' : '' );
		if ( ! isset( $this->state->link_memo[ $key ] ) ) {
			$this->state->link_memo[ $key ] = $this->linkRowsFor( array( $hash ), $lang, $serving )[ $hash ] ?? array();
		}
		return $this->state->link_memo[ $key ];
	}

	/**
	 * The link gate's set, read once per request and only when a paragraph with a link is
	 * served. Rebuilt from the table on a miss (an unindexed scan, after a write only).
	 *
	 * @return array<string,true>
	 */
	private function linkedHashes(): array {
		$this->syncBlog();
		if ( null !== $this->linked ) {
			return $this->linked;
		}
		$generation = self::gateGeneration(); // before the scan, as the slot gate reads it
		$stored     = $this->gate_owed ? null : self::storedGate( self::LINK_HASHES_OPTION, $generation ); // a bulk that has written: see slottedHashes()
		if ( null === $stored ) {
			global $wpdb;
			$stored = array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT hash FROM ' . Schema::translations() . ' WHERE context LIKE %s', TranslationMemory::LINK_PREFIX . '%' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			if ( ! $this->gate_owed ) {
				self::storeGate( self::LINK_HASHES_OPTION, $generation, $stored ); // NOT autoloaded, like the slot gate
			}
		}
		$set = array();
		foreach ( $stored as $hash ) {
			$set[ (string) $hash ] = true;
		}
		return $this->linked = $set;
	}
}
