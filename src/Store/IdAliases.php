<?php
/**
 * Retired ids and the canonical id each stands for (zl_id_aliases, DB_VERSION 14): a WPML copy merged into its
 * original leaves its id here, so zero_lingua_canonical_id() and old `?p=` redirects land on the content.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Persisted;

final class IdAliases {

	public const POST = 'p';
	public const TERM = 't';

	/** Autoloaded 0/1 flag: whether zl_id_aliases holds any rows. */
	public const FLAG = Persisted::ID_ALIASES_ON;

	/** Max rows preloadAll() loads in one read when aliases exist. */
	public const PRELOAD_CAP = 500;

	/** @var array<string,int> "kind:id" => canonical id, for this request */
	private static array $memo = array();

	/** null = preloadAll() untried, false = over cap/failed, true = whole table in $memo. */
	private static ?bool $preloaded = null;

	/** 0 = known empty, 1 = known non-empty, null = unseeded (query per id). */
	private static function flagState(): ?int {
		if ( ! function_exists( 'get_option' ) ) {
			return null;
		}
		$flag = get_option( self::FLAG, false );
		if ( false === $flag ) {
			return null;
		}
		return ( is_numeric( $flag ) && 0 === (int) $flag ) ? 0 : 1;
	}

	/** Load the whole table once when small so catalog loops never N+1. */
	private function preloadAll(): bool {
		if ( null !== self::$preloaded ) {
			return self::$preloaded;
		}
		global $wpdb;
		$table = Schema::idAliases();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT kind, alias_id, canonical_id FROM {$table} LIMIT %d", self::PRELOAD_CAP + 1 ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $rows ) || count( $rows ) > self::PRELOAD_CAP ) {
			return self::$preloaded = false;
		}
		foreach ( $rows as $row ) {
			self::$memo[ (string) $row['kind'] . ':' . (int) $row['alias_id'] ] = (int) $row['canonical_id'];
		}
		return self::$preloaded = true;
	}

	/** The storage code of a public kind name (`post`, `term`), or null for anything else. */
	public static function kind( string $name ): ?string {
		return match ( $name ) {
			'post' => self::POST,
			'term' => self::TERM,
			default => null,
		};
	}

	/** The id this one stands for: its canonical when it is an alias, itself otherwise. */
	public function canonical( string $kind, int $id ): int {
		// Before DB 14 lands (another request is running the upgrade) there are no
		// aliases to ask for, and the table is not there to ask (Schema::has()).
		if ( $id <= 0 || ! self::valid( $kind ) || ! Schema::has( Schema::ID_ALIASES_SINCE ) ) {
			return $id;
		}
		$flag = self::flagState();
		if ( 0 === $flag ) {
			return $id;
		}
		$key = $kind . ':' . $id;
		if ( array_key_exists( $key, self::$memo ) ) {
			return self::$memo[ $key ];
		}
		if ( 1 === $flag && $this->preloadAll() ) {
			return self::$memo[ $key ] ?? $id;
		}
		global $wpdb;
		$table              = Schema::idAliases();
		$found              = $wpdb->get_var( $wpdb->prepare( "SELECT canonical_id FROM {$table} WHERE kind = %s AND alias_id = %d", $kind, $id ) );
		self::$memo[ $key ] = null === $found ? $id : (int) $found;
		return self::$memo[ $key ];
	}

	/**
	 * canonical() for MANY ids in one read, into the same memo — for a caller that holds the ids before it asks
	 * for any (an order's lines, Woo\OrderItemText).
	 *
	 * @param int[] $ids
	 */
	public function prime( string $kind, array $ids ): void {
		if ( ! self::valid( $kind ) || ! Schema::has( Schema::ID_ALIASES_SINCE ) || 0 === self::flagState() || true === self::$preloaded ) {
			return;
		}
		$need = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! array_key_exists( $kind . ':' . $id, self::$memo ) ) {
				$need[ $id ] = true;
			}
		}
		if ( array() === $need ) {
			return;
		}
		global $wpdb;
		$table = Schema::idAliases();
		$in    = MemoryState::placeholders( count( $need ), '%d' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT alias_id, canonical_id FROM {$table} WHERE kind = %s AND alias_id IN ({$in})", $kind, ...array_keys( $need ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- the IN list is built of %d above
		foreach ( array_keys( $need ) as $id ) {
			self::$memo[ $kind . ':' . $id ] = $id;
		}
		foreach ( (array) $rows as $row ) {
			self::$memo[ $kind . ':' . (int) $row['alias_id'] ] = (int) $row['canonical_id'];
		}
	}

	/** The language $alias was a copy in: '' when none was recorded, or it stands for nothing. */
	public function lang( string $kind, int $alias ): string {
		if ( $alias <= 0 || ! self::valid( $kind ) || ! Schema::has( Schema::ID_ALIASES_SINCE ) || 0 === self::flagState() ) {
			return '';
		}
		global $wpdb;
		$table = Schema::idAliases();
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT lang FROM {$table} WHERE kind = %s AND alias_id = %d", $kind, $alias ) );
	}

	/**
	 * Record that $alias now stands for $canonical.
	 *
	 * @return bool false when the write would make an id its own alias (directly or
	 *              through an existing chain) or names an invalid kind or id.
	 */
	public function record( string $kind, int $alias, int $canonical, string $lang = '', string $origin = '' ): bool {
		if ( ! self::valid( $kind ) || $alias <= 0 || $canonical <= 0 || ! Schema::has( Schema::ID_ALIASES_SINCE ) ) {
			return false;
		}
		self::flush();
		$canonical = $this->canonical( $kind, $canonical );
		if ( $canonical === $alias ) {
			return false;
		}

		global $wpdb;
		$table = Schema::idAliases();
		// Whoever stood for the id being retired now stands for its new canonical.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET canonical_id = %d WHERE kind = %s AND canonical_id = %d", $canonical, $kind, $alias ) );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (kind, alias_id, canonical_id, lang, origin) VALUES (%s, %d, %d, %s, %s)
				 ON DUPLICATE KEY UPDATE canonical_id = VALUES(canonical_id), lang = VALUES(lang), origin = VALUES(origin)",
				$kind,
				$alias,
				$canonical,
				substr( $lang, 0, 10 ),
				substr( $origin, 0, 20 )
			)
		);
		self::flush();
		if ( 0 === self::flagState() && function_exists( 'update_option' ) ) {
			update_option( self::FLAG, 1, true );
		}
		return true;
	}

	/** Stop $alias standing for anything (the undo of record()). */
	public function forget( string $kind, int $alias ): void {
		if ( $alias <= 0 || ! self::valid( $kind ) || ! Schema::has( Schema::ID_ALIASES_SINCE ) ) {
			return;
		}
		global $wpdb;
		$table = Schema::idAliases();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE kind = %s AND alias_id = %d", $kind, $alias ) );
		self::flush();
		if ( 1 === self::flagState() && function_exists( 'update_option' ) && null === $wpdb->get_var( "SELECT 1 FROM {$table} LIMIT 1" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			update_option( self::FLAG, 0, true );
		}
	}

	/**
	 * The term copies recorded under $origin, outside the $park taxonomy, each with its original
	 * (`canonical_id`) and whether a post other than $copies holds it (`used`), in term_taxonomy order (Wpml\ImportRows::termCopies()).
	 * $origin and $park are the caller's constants, never input.
	 *
	 * @param list<int> $copies
	 * @return array<int,array<string,mixed>>
	 */
	public function termCopies( string $origin, string $park, array $copies ): array {
		global $wpdb;
		$aliases = Schema::idAliases();
		$not_in  = array() === $copies ? '0' : implode( ',', array_map( 'intval', $copies ) );
		return (array) $wpdb->get_results( "SELECT tt.term_taxonomy_id, tt.term_id, tt.taxonomy, t.slug, a.canonical_id, EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} r JOIN {$wpdb->posts} p ON p.ID = r.object_id WHERE r.term_taxonomy_id = tt.term_taxonomy_id AND r.object_id NOT IN ({$not_in}) ) AS used FROM {$aliases} a JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = a.alias_id JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE a.kind = '" . self::TERM . "' AND a.origin = '" . $origin . "' AND tt.taxonomy <> '" . $park . "' ORDER BY tt.term_taxonomy_id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- ints and constants.
	}

	/** Drop the request memo (tests, and a writer that changed the table another way). */
	public static function flush(): void {
		self::$memo      = array();
		self::$preloaded = null;
	}

	/** Seed the autoloaded presence flag once on upgraded installs (Core\Upgrader). */
	public static function seedFlag(): void {
		global $wpdb;
		$has = Schema::has( Schema::ID_ALIASES_SINCE ) && null !== $wpdb->get_var( 'SELECT 1 FROM ' . Schema::idAliases() . ' LIMIT 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		add_option( self::FLAG, $has ? 1 : 0, '', true );
	}

	private static function valid( string $kind ): bool {
		return self::POST === $kind || self::TERM === $kind;
	}
}
