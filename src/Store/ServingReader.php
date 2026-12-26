<?php
/**
 * What the public is served for one key, through the two cache tiers, and the one-row reads (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Seo\OriginalOnly;

final class ServingReader {

	public function __construct( private readonly MemoryState $state, private readonly Gates $gates, private readonly Primer $primer ) {}

	/** Translated skeleton for a hash+lang, or null if untranslated. */
	public function translate( string $hash, string $lang, ?bool $approvedOnly = null, ?string $slot = null ): ?string {
		return $this->translateRow( $hash, $lang, $approvedOnly, $slot )['text'] ?? null;
	}

	/**
	 * translate(), with the row's `mark_order` beside the text (PLAN-DEUDA D60), for the HTML seam.
	 *
	 * @return array{text:string,order:?string}|null
	 */
	public function translateRow( string $hash, string $lang, ?bool $approvedOnly = null, ?string $slot = null, ?string $skeleton = null ): ?array {
		$fallbacks = null === $approvedOnly ? Registry::fallbacksFor( $lang ) : array();
		if ( array() === $fallbacks ) {
			$row = $this->translateRowAt( $hash, $lang, $approvedOnly, $slot );
			if ( null === $row && null !== $skeleton ) {
				$row = $this->underOldKey( $skeleton, $lang, $approvedOnly, $slot );
			}
			return $row;
		}
		array_unshift( $fallbacks, $lang );
		foreach ( $fallbacks as $code ) {
			$row = $this->translateRowAt( $hash, $code, $approvedOnly, $slot );
			if ( null === $row && null !== $skeleton ) {
				$row = $this->underOldKey( $skeleton, $code, $approvedOnly, $slot );
			}
			if ( null !== $row ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * The slot of a post's own words for a text of its custom fields (`post:<id>:field`), or null when it has none
	 * and the field's path ($path), then the shared translation, answer. The pack answers, or the post's prime. A
	 * language that says the text its own way goes before the post's words in the one it falls back to.
	 */
	public function ownFieldSlot( string $hash, string $lang, int $post_id, ?string $path = null ): ?string {
		if ( $post_id <= 0 || ! $this->hasOwnWords( $hash, $lang ) ) {
			return null;
		}
		$codes = array_merge( array( $lang ), Registry::fallbacksFor( $lang ) );
		foreach ( $codes as $i => $code ) {
			if ( null !== $this->ownText( $hash, $code, $post_id, 'field' ) ) {
				return self::fieldSlot( $post_id );
			}
			if ( isset( $codes[ $i + 1 ] ) && null !== $this->translateRowAt( $hash, $code, null, $path ) ) {
				return null;
			}
		}
		return null;
	}

	/** Did the title or the excerpt of this post keep the original as its own words? Its door served it so, and nothing else may. */
	public function keepsOriginal( string $hash, string $lang, int $post_id, string $text ): bool {
		$parts = array( 'title', 'excerpt' );
		foreach ( array_merge( array( $lang ), Registry::fallbacksFor( $lang ) ) as $code ) {
			foreach ( $parts as $i => $part ) {
				$own = $this->ownText( $hash, $code, $post_id, $part );
				if ( $own === $text ) {
					return true;
				}
				if ( null !== $own ) {
					unset( $parts[ $i ] );
				}
			}
			if ( array() === $parts || null !== $this->translateRowAt( $hash, $code, null, null ) ) {
				return false;
			}
		}
		return false;
	}

	/** One post's own row for a text in one language, exactly (`post:<id>:$part`): never what it would inherit. */
	private function ownText( string $hash, string $code, int $post_id, string $part ): ?string {
		$this->state->syncBlog();
		$body = $code . '|' . $hash . '|' . Gates::slotContext( 'post:' . $post_id );
		$pack = ServingPack::forLang( $code, false );
		if ( null === $pack && ! array_key_exists( $body . ':' . $part, $this->state->own ) && ! $this->primer->isPrimed( $post_id, $code ) ) {
			$this->primer->primeForPost( $post_id, $code );
			$pack = ServingPack::forLang( $code, false );
		}
		if ( null !== $pack ) {
			return ServingPack::decode( $pack['s'][ $hash ][ Gates::slotContext( 'post:' . $post_id . ':' . $part ) ] ?? null )['text'] ?? null;
		}
		$this->primeOwn( array( $hash => array( 'post:' . $post_id ) ), $code );
		return $this->state->own[ $body . ':' . $part ] ?? null;
	}

	/**
	 * The words of its own each place of a finished page has for its texts, in one read, but for what a post's prime has
	 * read (a text it lists has its key in $own). A text no post lists, a field only its builder prints, is in none.
	 *
	 * @param array<string,array<int,string>> $places hash => `post:7`, `menu:42`
	 */
	public function primeOwn( array $places, string $lang ): void {
		$this->state->syncBlog();
		$langs  = ServingPack::coversChain( $lang ) ? array() : array_merge( array( $lang ), Registry::fallbacksFor( $lang ) );
		$hashes = array();
		$slots  = array();
		foreach ( $places as $hash => $names ) {
			foreach ( $langs as $code ) {
				foreach ( $names as $place ) {
					$place = Gates::slotContext( $place );
					$key   = $code . '|' . $hash . '|' . $place;
					$parts = str_starts_with( $place, 'slot:post:' ) ? array( ':field', ':title', ':excerpt' ) : array( '' );
					if ( array_key_exists( $key, $this->state->own ) || array_key_exists( $key . $parts[0], $this->state->own ) ) {
						continue;
					}
					$hashes[ $hash ] = (string) $hash;
					foreach ( $parts as $part ) {
						$this->state->own[ $key . $part ] = null;
						$slots[ $place . $part ]          = $place . $part;
					}
				}
			}
		}
		if ( array() === $hashes ) {
			return;
		}
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT hash, lang, context, text, ' . MemoryState::orderColumn() . ' FROM ' . Schema::translations() . ' WHERE hash IN (' . MemoryState::placeholders( count( $hashes ) ) . ') AND lang IN (' . MemoryState::placeholders( count( $langs ) ) . ') AND context IN (' . MemoryState::placeholders( count( $slots ) ) . ')' . MemoryState::servingSql(), ...array_merge( array_values( $hashes ), $langs, array_values( $slots ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- one %s per value
		foreach ( $rows as $row ) {
			$key                      = $row['lang'] . '|' . $row['hash'] . '|' . $row['context'];
			$this->state->own[ $key ] = (string) $row['text'];
			$this->state->remember( $key, (string) $row['text'], isset( $row['mark_order'] ) ? (string) $row['mark_order'] : null, false );
		}
	}

	/** Has any place of the site words of its own for any text? */
	public function anyOwnWords( string $lang ): bool {
		$pack = ServingPack::forLang( $lang, false );
		return null !== $pack && array() === Registry::fallbacksFor( $lang ) ? array() !== $pack['s'] : array() !== $this->gates->slottedHashes();
	}

	/** Has any place of the site words of its own for this text? Then whose words these are is worth finding out. */
	public function hasOwnWords( string $hash, string $lang ): bool {
		$pack = ServingPack::forLang( $lang, false );
		return isset( $pack['s'][ $hash ] ) || ( ( null === $pack || array() !== Registry::fallbacksFor( $lang ) ) && isset( $this->gates->slottedHashes()[ $hash ] ) );
	}

	/** Every custom field of one post that prints the text: what «only here» on a field means, in any builder. Not the post's body: it never inherits `post:<id>`. */
	public static function fieldSlot( int $post_id ): string {
		return 'post:' . $post_id . ':field';
	}

	/**
	 * Is it a text of a post or term the owner keeps in the original? Then no translation of it is served, not even another
	 * page's. `post:7:title` and `post:7:2` (its body) are its own; `post:7` is only where it was printed. A text its place
	 * does not list, a template's body too, or with no place said (null), is the page's on screen when that one lists it.
	 */
	public function keptInOriginal( ?string $slot, string $hash ): bool {
		if ( array() === SiteOptions::originalOnly() || ( null !== $slot && 1 !== preg_match( '/^(post|term|bricks|elementor):([1-9]\d*)(:.+)?$/', $slot, $m ) ) ) {
			return false;
		}
		$owns = new Ownership( $this->state );
		$kind = 'term' === ( $m[1] ?? '' ) ? PostAbsent::TERM : PostAbsent::POST;
		$id   = (int) ( $m[2] ?? 0 );
		$part = $m[3] ?? '';
		if ( OriginalOnly::covers( $kind, $id ) && ( '' !== $part || $owns->lists( $kind, $id, $hash ) ) ) {
			return true;
		}
		$page = OriginalOnly::subject();
		return null !== $page && ( '' === $part || ctype_digit( substr( $part, 1 ) ) ) && ! ( $id > 0 && $owns->lists( $kind, $id, $hash ) ) && $owns->lists( $page[0], $page[1], $hash );
	}

	/**
	 * A row the identity re-key has not moved yet, under the key it had before (IdentityRekey::oldKey()).
	 *
	 * @return array{text:string,order:?string}|null
	 */
	private function underOldKey( string $skeleton, string $lang, ?bool $approvedOnly, ?string $slot ): ?array {
		$old = $this->state->oldKeyOwed( $skeleton );
		return null === $old ? null : $this->translateRowAt( $old, $lang, $approvedOnly, $slot );
	}

	/**
	 * translateRow() for one key, and nothing else.
	 *
	 * @return array{text:string,order:?string}|null
	 */
	private function translateRowAt( string $hash, string $lang, ?bool $approvedOnly, ?string $slot ): ?array {
		$this->state->syncBlog();
		if ( null === $approvedOnly ) {
			$pack = ServingPack::forLang( $lang, false );
			if ( null !== $pack ) {
				return self::fromPack( $pack, $hash, $slot );
			}
		}
		if ( null === $approvedOnly && null !== $slot && '' !== $slot ) {
			$skey = $lang . '|' . $hash . '|' . Gates::slotContext( $slot );
			if ( array_key_exists( $skey, $this->state->cache ) ) {
				$this->state->list_reads += $this->primer->listNote( $skey, true ) ? 1 : 0;
				return MemoryState::row( $this->state->cache[ $skey ], $this->state->orders[ $skey ] ?? null );
			}
			// Primed post already loaded all `slot:post:<id>` and `slot:post:<id>:%` rows in one query.
			if ( 1 === preg_match( '/^post:([1-9]\d*):(?!field$).+$/', $slot, $pm ) && $this->primer->isPrimed( (int) $pm[1], $lang ) ) {
				$pkey = $lang . '|' . $hash . '|slot:post:' . $pm[1];
				if ( array_key_exists( $pkey, $this->state->cache ) ) {
					return MemoryState::row( $this->state->cache[ $pkey ], $this->state->orders[ $pkey ] ?? null );
				}
			}
		}
		// THE GATE, AND IT RUNS BEFORE THE CACHE KEY IS BUILT. A reader that declares
		// no slot, or whose hash has no slot row anywhere, gets '' here and from this
		// line on pays and behaves exactly as it did before slots existed. See
		// slotContextFor() for why the order is the whole trick.
		$context = $this->gates->slotContextFor( $hash, $slot );

		if ( null !== $approvedOnly ) {
			// A reviewer's read its surface primed for the whole page (primeRaw()): the row
			// the query below would return, read with the others.
			if ( false === $approvedOnly && '' === $context && array_key_exists( $lang . '|' . $hash, $this->state->raw ) ) {
				return $this->state->raw[ $lang . '|' . $hash ];
			}
			return $this->queryRow( $hash, $lang, $approvedOnly, false, $context );
		}

		$key = $lang . '|' . $hash . ( '' === $context ? '' : '|' . $context );
		if ( array_key_exists( $key, $this->state->cache ) ) {
			$this->state->list_reads += $this->primer->listNote( $key, true ) ? 1 : 0; // PrimeList: see listNote()
			return MemoryState::row( $this->state->cache[ $key ], $this->state->orders[ $key ] ?? null );
		}

		$found  = false;
		$cached = MemoryState::cached( $key, $found );
		if ( $found ) {
			$this->state->list_reads += $this->primer->listNote( $key, false ) ? 1 : 0;
			[ $text, $order ] = MemoryState::fromCache( $cached );
			return $this->state->remember( $key, $text, $order, false );
		}

		// Cold miss on a language with ServingPack enabled: compile once into OPcache.
		$pack = ServingPack::forLang( $lang, true );
		if ( null !== $pack ) {
			return self::fromPack( $pack, $hash, $slot );
		}

		// A COLD MISS FIRST TAKES THE POSTS THE RENDER ANNOUNCED (expectPosts()), in one
		// query: a template's or a loop item's strings are then memo hits, and only a
		// string no announced post owns reaches its own lookup below. The primer answers
		// the question queryRow answers, for `context = ''` only — a slot key still asks.
		if ( '' === $context && array() !== $this->state->expected ) {
			$this->primer->primeForPosts( array(), $lang );
			if ( array_key_exists( $key, $this->state->cache ) ) {
				return MemoryState::row( $this->state->cache[ $key ], $this->state->orders[ $key ] ?? null );
			}
		}

		$this->state->list_reads += $this->primer->listNote( $key, false ) ? 1 : 0;
		$result            = $this->queryRow( $hash, $lang, true, true, $context );
		return $this->state->remember( $key, $result['text'] ?? null, $result['order'] ?? null );
	}

	/**
	 * Resolve a hash (with optional slot precedence) from a loaded ServingPack.
	 *
	 * @param array{d:array<string,string|array{0:string,1:string}>,s:array<string,array<string,string|array{0:string,1:string}>>,l:array<string,array<int,string>>,m:array<string,true>,o:array<string,string|array{0:string,1:string}>,p:array<int,list<string>>|null,f:list<string>} $pack
	 * @return array{text:string,order:?string}|null
	 */
	private static function fromPack( array $pack, string $hash, ?string $slot ): ?array {
		if ( null !== $slot && '' !== $slot ) {
			$sctx = Gates::slotContext( $slot );
			if ( '' !== $sctx && isset( $pack['s'][ $hash ] ) ) {
				if ( isset( $pack['s'][ $hash ][ $sctx ] ) ) {
					return ServingPack::decode( $pack['s'][ $hash ][ $sctx ] );
				}
				if ( 1 === preg_match( '/^(slot:post:[1-9]\d*):(?!field$).+$/', $sctx, $pm ) && isset( $pack['s'][ $hash ][ $pm[1] ] ) ) {
					return ServingPack::decode( $pack['s'][ $hash ][ $pm[1] ] );
				}
			}
		}
		return isset( $pack['d'][ $hash ] ) ? ServingPack::decode( $pack['d'][ $hash ] ) : null;
	}

	/**
	 * translateRow( $hash, $lang, false ) for many hashes at once: a raw read passes both caches, so each hash was
	 * a query of its own.
	 *
	 * @param string[] $hashes
	 */
	public function primeRaw( array $hashes, string $lang ): void {
		$this->state->syncBlog();
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( array() === $hashes || '' === $lang ) {
			return;
		}
		global $wpdb;
		$table = Schema::translations();
		$order = MemoryState::orderColumn();
		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			$in   = MemoryState::placeholders( count( $chunk ) );
			$rows = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT hash, text, {$order} FROM {$table} WHERE hash IN ({$in}) AND lang = %s AND context = ''", ...array_merge( $chunk, array( $lang ) ) ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- one %s per hash
				$rows[ (string) $row['hash'] ] = MemoryState::row( (string) $row['text'], isset( $row['mark_order'] ) ? (string) $row['mark_order'] : null );
			}
			foreach ( $chunk as $hash ) {
				$this->state->raw[ $lang . '|' . $hash ] = $rows[ $hash ] ?? null;
			}
		}
	}

	/** What the public actually gets for this hash: approved AND not locked, or null. */
	public function served( string $hash, string $lang ): ?string {
		foreach ( array_merge( array( $lang ), Registry::fallbacksFor( $lang ) ) as $code ) {
			$text = $this->queryRow( $hash, $code, true, true )['text'] ?? null;
			if ( null !== $text ) {
				return $text;
			}
		}
		return null;
	}

	/**
	 * served() for MANY hashes and languages in one read — the same rule (approved, not
	 * locked, the default context) and the same freshness (no memo, no object cache), for a
	 * list that shows a derived slug per row and language (Admin\Hub's term rows).
	 *
	 * @param string[] $hashes
	 * @param string[] $langs
	 * @return array<string,array<string,string>> hash => lang => text; absent = no served text
	 */
	public function servedMany( array $hashes, array $langs ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		$langs  = MemoryState::cleanStrings( $langs );
		if ( array() === $hashes || array() === $langs ) {
			return array();
		}
		$chains = array();
		$query  = $langs;
		foreach ( $langs as $code ) {
			$fb = Registry::fallbacksFor( $code );
			if ( array() !== $fb ) {
				$chains[ $code ] = $fb;
				$query           = array_merge( $query, $fb );
			}
		}
		$query = array_values( array_unique( $query ) );
		global $wpdb;
		$table = Schema::translations();
		$in_l  = MemoryState::placeholders( count( $query ) );
		$raw   = array();
		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			$in_h = MemoryState::placeholders( count( $chunk ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT hash, lang, text FROM {$table} WHERE hash IN ({$in_h}) AND lang IN ({$in_l}) AND context = ''" . MemoryState::servingSql(), ...array_merge( $chunk, $query ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- the IN lists are built of placeholders above
			foreach ( (array) $rows as $row ) {
				$raw[ (string) $row['hash'] ][ (string) $row['lang'] ] = (string) $row['text'];
			}
		}
		if ( array() === $chains ) {
			return $raw;
		}
		$out = array();
		foreach ( $raw as $hash => $by_lang ) {
			foreach ( $langs as $code ) {
				foreach ( array_merge( array( $code ), $chains[ $code ] ?? array() ) as $try ) {
					if ( isset( $by_lang[ $try ] ) ) {
						$out[ $hash ][ $code ] = $by_lang[ $try ];
						break;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Raw DB read of a translated skeleton; $approvedOnly carries the serving policy.
	 * $serving: the public render must not serve a locked string's translation, while the TM
	 * editor must still see it. The row is never deleted, so unlocking brings it straight back.
	 *
	 * @return array{text:string,order:?string}|null
	 */
	private function queryRow( string $hash, string $lang, bool $approvedOnly, bool $serving = false, string $context = '' ): ?array {
		global $wpdb;
		$table = Schema::translations();
		// context='' is the default translation; a non-empty $context is a slot read that asks
		// for both rows in one query: ordering by `context = ''` puts the slot row first and
		// LIMIT 1 takes it, so a slot with no row of its own serves the default (never untranslated).
		// Reserved precedence: occurrence > page > slot > default.
		$order = MemoryState::orderColumn();
		// What the public is served also takes the previous text's carried row, last (defaultSql()).
		$serve   = $approvedOnly && $serving;
		$default = $serve ? MemoryState::defaultSql() : "context = ''";
		$parent = '' !== $context && 1 === preg_match( '/^(slot:post:[1-9]\d*):(?!field$).+$/', $context, $pm ) ? $pm[1] : '';
		if ( '' !== $parent ) {
			$sql  = "SELECT text, {$order} FROM {$table} WHERE hash = %s AND lang = %s AND ( context = %s OR context = %s OR {$default} )";
			$args = array( $hash, $lang, $context, $parent );
		} elseif ( '' !== $context ) {
			$sql  = "SELECT text, {$order} FROM {$table} WHERE hash = %s AND lang = %s AND ( context = %s OR {$default} )";
			$args = array( $hash, $lang, $context );
		} else {
			$sql  = "SELECT text, {$order} FROM {$table} WHERE hash = %s AND lang = %s AND {$default}";
			$args = array( $hash, $lang );
		}
		if ( $serve ) {
			$sql .= MemoryState::servingSql();
		} else {
			$sql .= ( $approvedOnly ? ' AND ' . MemoryState::approvedSql() : '' ) . ( $serving ? MemoryState::lockedOutSql() : '' );
		}
		if ( '' !== $parent ) {
			$sql   .= " ORDER BY context = '" . TranslationMemory::PREVIOUS_CONTEXT . "' ASC, context = '' ASC, context = %s ASC LIMIT 1";
			$args[] = $parent;
		} elseif ( '' !== $context || $serve ) {
			// Applied AFTER the filters, so a slot row that is unapproved or locked out
			// falls through to the default rather than suppressing it. Losing that would
			// make an unapproved override hide an approved translation. Slot, '', previous.
			$sql .= " ORDER BY context = '" . TranslationMemory::PREVIOUS_CONTEXT . "' ASC, context = '' ASC LIMIT 1";
		}
		$value = $wpdb->get_row( $wpdb->prepare( $sql, ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $value ) ? MemoryState::row( (string) $value['text'], isset( $value['mark_order'] ) ? (string) $value['mark_order'] : null ) : null;
	}

	/**
	 * The served texts of standing-alone rows in one language, in one query (Frontend\TextGate). Exactly the
	 * contexts asked for, never `''` beside them (standsAlone()'s no-fallback rule, kept in SQL).
	 *
	 * @param string[] $hashes
	 * @param string[] $contexts
	 * @return array<string,array{text:string,order:?string}> "context|hash" => the row
	 */
	public function ownTexts( array $hashes, string $lang, array $contexts ): array {
		$hashes   = MemoryState::cleanStrings( $hashes );
		$contexts = array_values( array_unique( array_filter( array_map( 'strval', $contexts ), array( TranslationMemory::class, 'standsAlone' ) ) ) );
		if ( array() === $hashes || array() === $contexts || '' === $lang ) {
			return array();
		}
		$pack = ServingPack::forLang( $lang );
		if ( null !== $pack ) {
			$all_packed = true;
			foreach ( $contexts as $ctx ) {
				if ( str_starts_with( $ctx, MemoryState::GETTEXT_PREFIX ) ) {
					$all_packed = false;
					break;
				}
			}
			if ( $all_packed ) {
				$out = array();
				foreach ( $contexts as $ctx ) {
					foreach ( $hashes as $hash ) {
						$k = $ctx . '|' . $hash;
						if ( isset( $pack['o'][ $k ] ) ) {
							$row = ServingPack::decode( $pack['o'][ $k ] );
							if ( null !== $row ) {
								$out[ $k ] = $row;
							}
						}
					}
				}
				return $out;
			}
		}
		global $wpdb;
		$table = Schema::translations();
		$order = MemoryState::orderColumn();
		$in_h  = MemoryState::placeholders( count( $hashes ) );
		$in_c  = MemoryState::placeholders( count( $contexts ) );
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT hash, context, text, {$order} FROM {$table} WHERE hash IN ({$in_h}) AND lang = %s AND context IN ({$in_c})" . MemoryState::servingSql(), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
				...array_merge( $hashes, array( $lang ), $contexts )
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['context'] . '|' . (string) $row['hash'] ] = array(
				'text'  => (string) $row['text'],
				'order' => isset( $row['mark_order'] ) ? (string) $row['mark_order'] : null,
			);
		}
		return $out;
	}
}
