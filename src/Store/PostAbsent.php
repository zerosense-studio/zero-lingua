<?php
/**
 * Where content does not exist (zl_post_absent, DB_VERSION 15): one row per language an object is NOT in (the
 * inverse of `_zl_langs`), asked from the language's side.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Registry;

final class PostAbsent {

	public const POST = 'p';
	public const TERM = 't';

	/** The autoloaded option holding the bits below. */
	public const FLAG = Persisted::POST_ABSENT_ON;

	/** zl_post_absent has rows. */
	public const ROWS = 1;

	/** Some post, menu item or term carries `_zl_langs`. */
	public const SETS = 2;

	/** Some post, menu item or term carries `_zl_written_in`. */
	public const WRITTEN = 4;

	/** Some source text carries `zl_strings.written_in` (SourceRows::setWrittenIn); never cleared. */
	public const TEXT_WRITTEN = 8;

	/** Some post or term carries `_zl_lang_redirects` (custom 301 targets). */
	public const REDIRECTS = 16;

	/** How many ids one prime() statement names, and max rows preloadAll() loads at once. */
	private const CHUNK      = 500;
	public const PRELOAD_CAP = 500;

	/** @var array<string,array<string,?string>> "kind:id" => [absent lang => redirect_to|null] */
	private static array $memo = array();

	/** null = preloadAll() untried, false = over cap/failed, true = whole table in $memo. */
	private static ?bool $preloaded = null;

	/** The bits, read from the autoloaded row — never a query. */
	public static function flags(): int {
		$v = get_option( self::FLAG, 0 );
		return is_numeric( $v ) ? (int) $v : 0;
	}

	/** Is this bit on? */
	public static function has( int $bit ): bool {
		return 0 !== ( self::flags() & $bit );
	}

	/**
	 * Turns one bit on or off in the row itself, in one statement (`| bit`, or `& ~bit` with its $proof in the
	 * same statement), never from this process's autoloaded copy, which a long process would write back stale.
	 *
	 * @param string $proof for a clear: a prepared SQL condition true only while nothing is left
	 */
	public static function setFlag( int $bit, bool $on, string $proof = '' ): void {
		global $wpdb;
		$value = $on ? 'CAST( option_value AS UNSIGNED ) | %d' : 'CAST( option_value AS UNSIGNED ) & ~%d';
		$sql   = $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = {$value} WHERE option_name = %s", $bit, self::FLAG ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $value carries the bit's %d
		$moved = (int) $wpdb->query( $sql . ( $on || '' === $proof ? '' : ' AND ' . $proof ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- $proof is prepared by its caller
		// Nothing moved and this process never saw the bit: set elsewhere since the copy was
		// read, or no row at all — the Upgrader seeds it, and a raw UPDATE cannot create it.
		if ( $on && 0 === $moved && ! self::has( $bit ) && null === $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", self::FLAG ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			add_option( self::FLAG, $bit, '', true ); // …which keeps every cache, as core does
			return;
		}
		if ( $on || $moved > 0 ) {
			self::see( $bit, $on, $moved > 0 );
		}
	}

	/**
	 * Patches this process's `alloptions` copy for the one bit after a statement, so flags()
	 * stays one get_option(). With a persistent object cache, a moved row drops `alloptions`
	 * instead, so no process spreads a stale copy.
	 */
	private static function see( int $bit, bool $on, bool $moved ): void {
		$all = wp_cache_get( 'alloptions', 'options' );
		if ( ! is_array( $all ) || ! array_key_exists( self::FLAG, $all ) ) {
			// Not in this process's autoload, or no row when it looked: the next read asks the
			// row — out of the option's own key and of `notoptions`, as AI\Usage::record() does.
			wp_cache_delete( self::FLAG, 'options' );
			$absent = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $absent ) && isset( $absent[ self::FLAG ] ) ) {
				unset( $absent[ self::FLAG ] );
				wp_cache_set( 'notoptions', $absent, 'options' );
			}
			return;
		}
		$was = (int) $all[ self::FLAG ];
		$now = $on ? ( $was | $bit ) : ( $was & ~$bit );
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			if ( $moved || $now !== $was ) {
				wp_cache_delete( 'alloptions', 'options' );
			}
			return;
		}
		if ( $now !== $was ) {
			$all[ self::FLAG ] = (string) $now;
			wp_cache_set( 'alloptions', $all, 'options' );
		}
	}

	/** The storage code of a public kind name (`post`, `term`), or null. */
	public static function kind( string $name ): ?string {
		return match ( $name ) {
			'post' => self::POST,
			'term' => self::TERM,
			default => null,
		};
	}

	/**
	 * Does anything on this site live in fewer languages than the site has? Never before DB
	 * 15 lands (Schema::has()): while another request runs the upgrade the table is not
	 * there, and every read and every listing's clause is gated on this answer.
	 */
	public function hasRows(): bool {
		return Schema::has( Schema::POST_ABSENT_SINCE ) && self::has( self::ROWS );
	}

	/** Load the whole table in one query while it fits in PRELOAD_CAP; past the cap, fall back to prime(). */
	public function preloadAll(): void {
		if ( null !== self::$preloaded || ! $this->hasRows() ) {
			return;
		}
		self::$preloaded = false;
		global $wpdb;
		$table = Schema::postAbsent();
		$cols  = self::hasRedirectCol() ? 'kind, object_id, lang, redirect_to' : 'kind, object_id, lang';
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT {$cols} FROM {$table} LIMIT %d", self::PRELOAD_CAP + 1 ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) || count( $rows ) > self::PRELOAD_CAP ) {
			return;
		}
		self::$memo = array();
		foreach ( $rows as $row ) {
			self::$memo[ (string) $row['kind'] . ':' . (int) $row['object_id'] ][ (string) $row['lang'] ] = self::cleanTarget( $row['redirect_to'] ?? null );
		}
		self::$preloaded = true;
	}

	/**
	 * The languages this object does not exist in — [] for an object that exists in
	 * all of them, and without a query while the table is empty.
	 *
	 * @return string[]
	 */
	public function absentIn( string $kind, int $id ): array {
		return array_keys( $this->load( $kind, $id ) );
	}

	/** May this language show this object? True for everything while the table is empty. */
	public function serves( string $kind, int $id, string $lang ): bool {
		return ! array_key_exists( $lang, $this->load( $kind, $id ) );
	}

	/** Custom 301 destination for an absent language, or null for the default landing language. */
	public function redirectTo( string $kind, int $id, string $lang ): ?string {
		return $this->load( $kind, $id )[ $lang ] ?? null;
	}

	/** @return array<string,?string> absent lang => redirect_to|null */
	private function load( string $kind, int $id ): array {
		if ( $id <= 0 || ! self::valid( $kind ) || ! $this->hasRows() ) {
			return array();
		}
		$key = $kind . ':' . $id;
		if ( isset( self::$memo[ $key ] ) || true === self::$preloaded ) {
			return self::$memo[ $key ] ?? array();
		}
		global $wpdb;
		$table              = Schema::postAbsent();
		self::$memo[ $key ] = self::readObject( $wpdb, $table, $kind, $id );
		return self::$memo[ $key ];
	}

	/**
	 * Read many objects' rows in one statement per chunk, so a menu, a sitemap or a switcher over a loop asks once
	 * instead of once per object. Nothing while the table is empty; nothing for an id already memoized.
	 *
	 * @param int[] $ids
	 */
	public function prime( string $kind, array $ids ): void {
		if ( true === self::$preloaded || ! self::valid( $kind ) || ! $this->hasRows() ) {
			return;
		}
		$ids = array_values( array_filter( array_unique( array_map( 'intval', $ids ) ), static fn( int $id ): bool => $id > 0 && ! isset( self::$memo[ $kind . ':' . $id ] ) ) );
		if ( array() === $ids ) {
			return;
		}
		global $wpdb;
		$table = Schema::postAbsent();
		$cols  = self::hasRedirectCol() ? 'object_id, lang, redirect_to' : 'object_id, lang';
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			foreach ( $chunk as $id ) {
				self::$memo[ $kind . ':' . $id ] = array();
			}
			$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT {$cols} FROM {$table} WHERE kind = %s AND object_id IN (" . MemoryState::placeholders( count( $chunk ), '%d' ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					array_merge( array( $kind ), $chunk )
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				self::$memo[ $kind . ':' . (int) $row['object_id'] ][ (string) $row['lang'] ] = self::cleanTarget( $row['redirect_to'] ?? null );
			}
		}
	}

	/**
	 * THE LISTING'S CLAUSE: `AND NOT EXISTS` a row for this language and this column's id.
	 * An index probe per candidate row on the primary key's (lang, kind, object_id). The
	 * caller decides whether a listing gets it at all — only while the table has rows.
	 */
	public function antiJoin( string $column, string $lang, string $kind = self::POST ): string {
		if ( ! Schema::has( Schema::POST_ABSENT_SINCE ) ) {
			return '';
		}
		global $wpdb;
		$table = Schema::postAbsent();
		return (string) $wpdb->prepare( " AND NOT EXISTS ( SELECT 1 FROM {$table} zl_absent WHERE zl_absent.lang = %s AND zl_absent.kind = %s AND zl_absent.object_id = {$column} )", $lang, $kind ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Make this object's rows exactly $langs (and optional custom 301 targets). Reads first
	 * and writes nothing when unchanged, so a no-op meta write stays one SELECT.
	 *
	 * @param string[]             $langs     the languages it is absent from
	 * @param array<string,string> $redirects optional map absent lang => active target lang
	 * @return bool whether anything changed
	 */
	public function replace( string $kind, int $id, array $langs, array $redirects = array() ): bool {
		if ( $id <= 0 || ! self::valid( $kind ) || ! Schema::has( Schema::POST_ABSENT_SINCE ) ) {
			return false;
		}
		global $wpdb;
		$table   = Schema::postAbsent();
		$codes   = self::codes( $langs );
		$has_col = self::hasRedirectCol();
		$next    = array();
		foreach ( $codes as $code ) {
			$to            = $has_col ? self::cleanTarget( $redirects[ $code ] ?? null ) : null;
			$next[ $code ] = ( null !== $to && $to !== $code && ! in_array( $to, $codes, true ) ) ? $to : null;
		}
		$was = self::readObject( $wpdb, $table, $kind, $id );
		ksort( $was );

		self::$memo[ $kind . ':' . $id ] = $next;
		if ( $was === $next ) {
			return false;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE kind = %s AND object_id = %d", $kind, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( array() !== $next ) {
			$rows = array();
			foreach ( $next as $lang => $to ) {
				$rows[] = array( $lang, $kind, $id, $to );
			}
			$this->insert( $rows );
			self::setFlag( self::ROWS, true );
		} else {
			$this->refreshRows();
		}
		return true;
	}

	/**
	 * Replace the WHOLE table — the registry changed, so every restricted object's
	 * absent set may have. One DELETE and chunked INSERTs; the memo is dropped.
	 *
	 * @param array<int,array{0:string,1:string,2:int}|array{0:string,1:string,2:int,3:?string}> $rows [lang, kind, id, ?redirect_to]
	 * @return bool whether the table held anything before or after
	 */
	public function replaceAll( array $rows ): bool {
		if ( ! Schema::has( Schema::POST_ABSENT_SINCE ) ) {
			return false;
		}
		global $wpdb;
		$table  = Schema::postAbsent();
		$before = $this->hasRows();
		$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		self::flush();
		$this->insert( $rows );
		self::setFlag( self::ROWS, array() !== $rows, self::emptyTable() );
		return $before || array() !== $rows;
	}

	/** Clear ROWS once a query proves the table is empty; set it if it is not. */
	public function refreshRows(): void {
		if ( ! Schema::has( Schema::POST_ABSENT_SINCE ) ) {
			return;
		}
		global $wpdb;
		$table = Schema::postAbsent();
		self::setFlag( self::ROWS, null !== $wpdb->get_var( "SELECT 1 FROM {$table} LIMIT 1" ), self::emptyTable() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** ROWS' proof, asked again by the statement that clears it (setFlag()). */
	private static function emptyTable(): string {
		return 'NOT EXISTS ( SELECT 1 FROM ' . Schema::postAbsent() . ' )';
	}

	/** Drop the request memo (tests, and a writer that changed the table another way). */
	public static function flush(): void {
		self::$memo      = array();
		self::$preloaded = null;
	}

	/**
	 * @param array<int,array{0:string,1:string,2:int}|array{0:string,1:string,2:int,3:?string}> $rows [lang, kind, id, ?redirect_to]
	 */
	private function insert( array $rows ): void {
		global $wpdb;
		$table   = Schema::postAbsent();
		$has_col = self::hasRedirectCol();
		foreach ( array_chunk( $rows, self::CHUNK ) as $chunk ) {
			$values = array();
			$args   = array();
			foreach ( $chunk as $row ) {
				if ( $has_col ) {
					$to = self::cleanTarget( $row[3] ?? null );
					if ( null === $to ) {
						$values[] = '(%s, %s, %d, NULL)';
						array_push( $args, $row[0], $row[1], $row[2] );
					} else {
						$values[] = '(%s, %s, %d, %s)';
						array_push( $args, $row[0], $row[1], $row[2], $to );
					}
				} else {
					$values[] = '(%s, %s, %d)';
					array_push( $args, $row[0], $row[1], $row[2] );
				}
			}
			$cols = $has_col ? '(lang, kind, object_id, redirect_to)' : '(lang, kind, object_id)';
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} {$cols} VALUES " . implode( ', ', $values ), $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}
	}

	/**
	 * Read one object's absent rows as sorted [lang => redirect_to|null].
	 *
	 * @param \wpdb $wpdb
	 * @return array<string,?string>
	 */
	private static function readObject( $wpdb, string $table, string $kind, int $id ): array {
		/** @var literal-string $table */
		$rows = self::hasRedirectCol()
			? (array) $wpdb->get_results( (string) $wpdb->prepare( "SELECT lang, redirect_to FROM {$table} WHERE kind = %s AND object_id = %d", $kind, $id ), ARRAY_A ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			: (array) $wpdb->get_col( (string) $wpdb->prepare( "SELECT lang FROM {$table} WHERE kind = %s AND object_id = %d", $kind, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out  = array();
		foreach ( $rows as $row ) {
			$code = self::cleanTarget( is_array( $row ) ? ( $row['lang'] ?? null ) : $row );
			if ( null !== $code ) {
				$out[ $code ] = is_array( $row ) ? self::cleanTarget( $row['redirect_to'] ?? null ) : null;
			}
		}
		ksort( $out );
		return $out;
	}

	private static function hasRedirectCol(): bool {
		return Schema::has( Schema::POST_ABSENT_REDIRECT_SINCE );
	}

	/** @param mixed $value */
	private static function cleanTarget( $value ): ?string {
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$code = substr( Registry::sanitizeCode( (string) $value ), 0, 10 );
		return '' !== $code ? $code : null;
	}

	/**
	 * Language codes as the table stores them: sanitized, unique, sorted, at most the
	 * column's ten characters.
	 *
	 * @param array<int,mixed> $langs
	 * @return string[]
	 */
	private static function codes( array $langs ): array {
		$out = array();
		foreach ( $langs as $lang ) {
			if ( ! is_scalar( $lang ) ) {
				continue;
			}
			$code = substr( Registry::sanitizeCode( (string) $lang ), 0, 10 );
			if ( '' !== $code ) {
				$out[ $code ] = $code;
			}
		}
		$out = array_values( $out );
		sort( $out );
		return $out;
	}

	private static function valid( string $kind ): bool {
		return self::POST === $kind || self::TERM === $kind;
	}
}
