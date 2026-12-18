<?php
/**
 * What the detector said about each object (zl_lang_verdicts, DB_VERSION 16; docs/LANGUAGE-DETECT-DESIGN.md
 * §5, §7): one row per (kind, object, scope).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Detect\AutoMode;
use ZeroLingua\Detect\Detector;

final class Verdicts {

	/** The object's own text. `served:<lang>` is the room left for a served translation's check. */
	public const SOURCE = 'source';

	/** A candidate for the role swap was announced for this fingerprint (Detect\Judge). */
	public const FLAG_AUTO = 1;

	/** The AI's second opinion was asked for this fingerprint. */
	public const FLAG_ASKED = 2;

	/** The AI agreed with the site language for this fingerprint: the level was decided again with it. */
	public const FLAG_AGREED = 4;

	/** The levels a person is told about (`Detector::PROBABLE`, `Detector::HIGH`). Literal so loading Verdicts on a visit does not autoload Detect\Detector. */
	public const SHOWN = array( 'probable', 'high' );

	/** How many ids one prime() statement names. */
	private const CHUNK = 500;

	/** @var array<string,array{kind:string,object_id:int,scope:string,detected:string,site_lang:string,second:string,level:string,margin:float,letters:int,engines:list<string>,mixed:bool,fingerprint:string,counted:array<string,mixed>,flags:int,created_at:string}|null> "kind:id:scope" => the row, or null for «none» */
	private static array $memo = array();

	/**
	 * One object's verdict, or null.
	 *
	 * @return array{kind:string,object_id:int,scope:string,detected:string,site_lang:string,second:string,level:string,margin:float,letters:int,engines:list<string>,mixed:bool,fingerprint:string,counted:array<string,mixed>,flags:int,created_at:string}|null
	 */
	public function get( string $kind, int $id, string $scope = self::SOURCE ): ?array {
		if ( $id <= 0 || ! self::valid( $kind ) || ! self::ready() ) {
			return null;
		}
		$key = $kind . ':' . $id . ':' . $scope;
		if ( ! array_key_exists( $key, self::$memo ) ) {
			global $wpdb;
			$table = Schema::langVerdicts();
			$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE kind = %s AND object_id = %d AND scope = %s", $kind, $id, $scope ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			self::$memo[ $key ] = is_array( $row ) ? self::normalize( $row ) : null;
		}
		return self::$memo[ $key ];
	}

	/**
	 * Many objects' source verdicts in one statement per chunk, for a list screen. Nothing for
	 * an id already memoized.
	 *
	 * @param int[] $ids
	 */
	public function prime( string $kind, array $ids ): void {
		if ( ! self::valid( $kind ) || ! self::ready() ) {
			return;
		}
		$ids = array_values( array_filter( array_unique( array_map( 'intval', $ids ) ), static fn( int $id ): bool => $id > 0 && ! array_key_exists( $kind . ':' . $id . ':' . self::SOURCE, self::$memo ) ) );
		if ( array() === $ids ) {
			return;
		}
		global $wpdb;
		$table = Schema::langVerdicts();
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			foreach ( $chunk as $id ) {
				self::$memo[ $kind . ':' . $id . ':' . self::SOURCE ] = null;
			}
			$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE kind = %s AND scope = %s AND object_id IN (" . MemoryState::placeholders( count( $chunk ), '%d' ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					array_merge( array( $kind, self::SOURCE ), $chunk )
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				if ( is_array( $row ) ) {
					self::$memo[ $kind . ':' . (int) $row['object_id'] . ':' . self::SOURCE ] = self::normalize( $row );
				}
			}
		}
	}

	/**
	 * Store a verdict, replacing the one before for the same object and scope.
	 *
	 * @param array<string,mixed> $row Detect\Verdict::row()
	 */
	public function put( array $row ): void {
		$kind = self::str( $row, 'kind' );
		$id   = self::num( $row, 'object_id' );
		if ( $id <= 0 || ! self::valid( $kind ) || ! self::ready() ) {
			return;
		}
		$row = self::normalize( $row );
		$key = $kind . ':' . $id . ':' . $row['scope'];
		if ( self::SOURCE === $row['scope'] && ( ! is_array( self::$memo[ $key ] ?? null ) || self::countable( self::$memo[ $key ] ) !== self::countable( $row ) ) ) {
			// The notice's figure counts this row (countOffDefault()): it may have moved. A row
			// stored again as it was — every save of an unchanged object, a stock change of a
			// checkout — moves nothing, and Detect\Judge read it before it writes.
			AutoMode::figureMoved();
		}
		global $wpdb;
		$table = Schema::langVerdicts();
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"REPLACE INTO {$table} (kind, object_id, scope, detected, site_lang, second, level, margin, letters, engines, mixed, fingerprint, counted, flags) VALUES (%s, %d, %s, %s, %s, %s, %s, %f, %d, %s, %d, %s, %s, %d)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$kind,
				$id,
				$row['scope'],
				$row['detected'],
				$row['site_lang'],
				$row['second'],
				$row['level'],
				$row['margin'],
				$row['letters'],
				implode( '+', $row['engines'] ),
				$row['mixed'] ? 1 : 0,
				$row['fingerprint'],
				(string) wp_json_encode( $row['counted'] ),
				$row['flags']
			)
		);
		self::$memo[ $key ] = $row;
	}

	/**
	 * What of a row the notice's figure reads (countOffDefault(), offDefaultWhere()): the language it reads as,
	 * the site's code for it, the level, and the fingerprint a dismissal names.
	 *
	 * @param array<string,mixed> $row
	 * @return list<string>
	 */
	private static function countable( array $row ): array {
		return array( self::str( $row, 'detected' ), self::str( $row, 'site_lang' ), self::str( $row, 'level' ), self::str( $row, 'fingerprint' ) );
	}

	/** What was announced for a stored verdict — the only column a second write changes. */
	public function setFlags( string $kind, int $id, int $flags, string $scope = self::SOURCE ): void {
		if ( $id <= 0 || ! self::valid( $kind ) || ! self::ready() ) {
			return;
		}
		global $wpdb;
		$table = Schema::langVerdicts();
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET flags = %d WHERE kind = %s AND object_id = %d AND scope = %s", $flags, $kind, $id, $scope ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$key = $kind . ':' . $id . ':' . $scope;
		if ( is_array( self::$memo[ $key ] ?? null ) ) {
			self::$memo[ $key ]['flags'] = $flags;
		}
	}

	/** Every verdict of an object that is gone. */
	public function forget( string $kind, int $id ): void {
		if ( $id <= 0 || ! self::valid( $kind ) || ! self::ready() ) {
			return;
		}
		global $wpdb;
		// A forget that deleted nothing moved nothing: delete_term fires for every taxonomy, and
		// a burst of deleted tags or menus with no verdict must not make the next wp-admin page
		// pay a COUNT for the notice's figure.
		$deleted = $wpdb->delete( Schema::langVerdicts(), array( 'kind' => $kind, 'object_id' => $id ), array( '%s', '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( (int) $deleted > 0 ) {
			AutoMode::figureMoved();
		}
		foreach ( array_keys( self::$memo ) as $key ) {
			if ( str_starts_with( $key, $kind . ':' . $id . ':' ) ) {
				unset( self::$memo[ $key ] );
			}
		}
	}

	/**
	 * The list filter's subquery: ids of this kind whose source reads, at a level a person is told
	 * about, as a language other than the default (one the site lacks counts), not dismissed and not
	 * marked written in it. Those are read from meta by the notice's own key, so the two agree.
	 */
	public function flaggedIdsSql( string $kind, string $default ): string {
		if ( ! self::ready() ) {
			return 'SELECT 0 FROM DUAL WHERE 1 = 0'; // no verdicts yet: a list filtered by them is empty, and the table is not named
		}
		global $wpdb;
		$table = Schema::langVerdicts();
		[ $clause, $clause_args ] = self::undecided( self::valid( $kind ) ? $kind : PostAbsent::POST, false );
		return (string) $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the shared clause carries placeholders of its own; its values travel in the same array.
			"SELECT zlv.object_id FROM {$table} zlv WHERE zlv.kind = %s AND zlv.scope = %s AND zlv.level IN (%s, %s) AND zlv.detected <> '' AND zlv.site_lang <> %s" . $clause, // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the clause is this class' own, placeholders and all; its values travel in the array below.
			array_merge(
				array(
					self::valid( $kind ) ? $kind : PostAbsent::POST,
					self::SOURCE,
					self::SHOWN[0],
					self::SHOWN[1],
					$default,
				),
				$clause_args
			)
		);
	}

	/**
	 * The notice's rule about one kind, in SQL: not dismissed for this fingerprint and language, not marked
	 * written in the language it reads as.
	 *
	 * @return array{0:string,1:list<string>} the SQL, and what its placeholders take, in order
	 */
	private static function undecided( string $kind, bool $guard_kind ): array {
		global $wpdb;
		[ $meta, $column ] = PostAbsent::TERM === $kind ? array( $wpdb->termmeta, 'term_id' ) : array( $wpdb->postmeta, 'post_id' );
		$d     = 'zld' . ( $guard_kind ? $kind : '' );
		$w     = 'zlw' . ( $guard_kind ? $kind : '' );
		$guard = $guard_kind ? 'zlv.kind = %s AND ' : '';
		$args  = $guard_kind ? array( $kind, \ZeroLingua\Detect\Verdict::DISMISSED_META, $kind, \ZeroLingua\Lang\ContentLanguages::WRITTEN_META ) : array( \ZeroLingua\Detect\Verdict::DISMISSED_META, \ZeroLingua\Lang\ContentLanguages::WRITTEN_META );
		return array(
			" AND NOT EXISTS ( SELECT 1 FROM {$meta} {$d} WHERE {$guard}{$d}.{$column} = zlv.object_id AND {$d}.meta_key = %s AND {$d}.meta_value = CONCAT( zlv.fingerprint, '|', zlv.detected ) )"
				. " AND NOT ( zlv.site_lang <> '' AND EXISTS ( SELECT 1 FROM {$meta} {$w} WHERE {$guard}{$w}.{$column} = zlv.object_id AND {$w}.meta_key = %s AND {$w}.meta_value = zlv.site_lang ) )",
			$args
		);
	}

	/**
	 * THE PANEL SCOPE'S SUBJECT, in SQL: every object of either kind whose source reads, at a level a person is
	 * told about, as a language other than the default — and that nobody has decided about yet.
	 *
	 * @return array{0:string,1:list<string|int>}
	 */
	private static function offDefaultWhere( string $default, ?int $author = null ): array {
		global $wpdb;
		[ $posts, $post_args ] = self::undecided( PostAbsent::POST, true );
		[ $terms, $term_args ] = self::undecided( PostAbsent::TERM, true );
		// $author: someone who cannot read others' drafts and private posts sees the published and their own (0.12.3).
		$mine = null === $author ? '' : " AND ( zlv.kind <> '" . PostAbsent::POST . "' OR zlv.object_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' OR post_author = %d ) )";
		return array(
			" AND zlv.detected <> '' AND zlv.site_lang <> %s" . $posts . $terms . $mine,
			array_merge( array( $default ), $post_args, $term_args, null === $author ? array() : array( $author ) ),
		);
	}

	/**
	 * Stored verdicts for `wp zero-lingua language list` and for a page of the «Written language» scope: these
	 * levels, optionally one language, in one statement.
	 *
	 * @param string[] $levels
	 * @return list<array<string,mixed>>
	 */
	public function listed( array $levels, string $lang = '', int $limit = 200, int $offset = 0, string $off_default = '', ?int $author = null ): array {
		if ( ! self::ready() ) {
			return array();
		}
		$levels = array_values( array_intersect( array( Detector::NONE, Detector::POSSIBLE, Detector::PROBABLE, Detector::HIGH ), $levels ) );
		if ( array() === $levels ) {
			return array();
		}
		global $wpdb;
		$table = Schema::langVerdicts();
		$args  = array_merge( array( self::SOURCE ), $levels );
		$where = 'zlv.scope = %s AND zlv.level IN (' . MemoryState::placeholders( count( $levels ) ) . ')';
		if ( '' !== $lang ) {
			$where .= ' AND ( zlv.detected = %s OR zlv.site_lang = %s )';
			array_push( $args, $lang, $lang );
		}
		if ( '' !== $off_default ) {
			[ $clause, $clause_args ] = self::offDefaultWhere( $off_default, $author );
			$where                   .= $clause;
			$args                     = array_merge( $args, $clause_args );
		}
		$args[] = max( 1, $limit );
		$args[] = max( 0, $offset );
		$order  = ( '' === $off_default ? '' : 'zlv.detected ASC, ' ) . 'zlv.created_at DESC, zlv.object_id DESC, zlv.kind DESC';
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT zlv.* FROM {$table} zlv WHERE {$where} ORDER BY {$order} LIMIT %d OFFSET %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return array_values( array_map( static fn( $row ): array => self::normalize( (array) $row ), $rows ) );
	}

	/**
	 * HOW MANY OBJECTS READ AS EACH LANGUAGE OTHER THAN THE DEFAULT, and at which level — the «Written language»
	 * scope's own chips and its total, in ONE statement with no per-language round trip.
	 *
	 * @return list<array{detected:string,site_lang:string,level:string,n:int}>
	 */
	public function offDefaultByLanguage( string $default, ?int $author = null ): array {
		if ( ! self::ready() ) {
			return array();
		}
		global $wpdb;
		$table                    = Schema::langVerdicts();
		[ $clause, $clause_args ] = self::offDefaultWhere( $default, $author );
		$rows                     = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- as flaggedIdsSql() above.
				"SELECT zlv.detected, zlv.site_lang, zlv.level, COUNT(*) AS n FROM {$table} zlv WHERE zlv.scope = %s AND zlv.level IN (%s, %s)" . $clause . ' GROUP BY zlv.detected, zlv.site_lang, zlv.level ORDER BY n DESC, zlv.detected ASC', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				array_merge( array( self::SOURCE, self::SHOWN[0], self::SHOWN[1] ), $clause_args )
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'detected'  => substr( (string) ( $row['detected'] ?? '' ), 0, 10 ),
				'site_lang' => substr( (string) ( $row['site_lang'] ?? '' ), 0, 10 ),
				'level'     => (string) ( $row['level'] ?? Detector::NONE ),
				'n'         => max( 0, (int) ( $row['n'] ?? 0 ) ),
			);
		}
		return $out;
	}

	/**
	 * How many objects read, at a level a person is told about, as a language other than the
	 * default AND are still to decide — the figure the scan leaves for the notice, by the very
	 * rule the list it points to applies (offDefaultWhere()), so the notice never sends a
	 * person to a list with another number.
	 */
	public function countOffDefault( string $default ): int {
		if ( ! self::ready() ) {
			return 0;
		}
		global $wpdb;
		$table                    = Schema::langVerdicts();
		[ $clause, $clause_args ] = self::offDefaultWhere( $default );
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- as offDefaultByLanguage().
				"SELECT COUNT(*) FROM {$table} zlv WHERE zlv.scope = %s AND zlv.level IN (%s, %s)" . $clause, // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				...array_merge( array( self::SOURCE, self::SHOWN[0], self::SHOWN[1] ), $clause_args )
			)
		);
	}

	/**
	 * The site's code for every detected language, again — the registry changed, and a language added is one the
	 * detector's answers may now belong to. One UPDATE per detected code that moves.
	 *
	 * @param callable(string):string $site_of detected code → the site's code, '' when it has none
	 */
	public function remap( callable $site_of ): void {
		if ( ! self::ready() ) {
			return;
		}
		global $wpdb;
		$table = Schema::langVerdicts();
		$pairs = (array) $wpdb->get_results( "SELECT DISTINCT detected, site_lang FROM {$table} WHERE detected <> ''", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$moved = false;
		foreach ( $pairs as $pair ) {
			$detected = (string) ( $pair['detected'] ?? '' );
			$site     = (string) $site_of( $detected );
			if ( $site === (string) ( $pair['site_lang'] ?? '' ) ) {
				continue;
			}
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET site_lang = %s WHERE detected = %s AND site_lang = %s", $site, $detected, (string) ( $pair['site_lang'] ?? '' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$moved = true;
		}
		if ( $moved ) {
			self::flush();
			AutoMode::figureMoved();
		}
	}

	/** Is the table there? */
	private static function ready(): bool {
		return Schema::has( Schema::LANG_VERDICTS_SINCE );
	}

	/**
	 * Drop the request memo (tests, and a writer that changed the table another way) — the memo
	 * is static, so a caller that made ANOTHER process write (a command the CLI launches, a
	 * check driving `wp zero-lingua language …`) has to ask for this before reading again.
	 */
	public static function flush(): void {
		self::$memo = array();
	}

	/**
	 * A row as the store hands it out: typed, `engines` a list, `counted` decoded.
	 *
	 * @param array<string,mixed> $row
	 * @return array{kind:string,object_id:int,scope:string,detected:string,site_lang:string,second:string,level:string,margin:float,letters:int,engines:list<string>,mixed:bool,fingerprint:string,counted:array<string,mixed>,flags:int,created_at:string}
	 */
	public static function normalize( array $row ): array {
		$raw_engines = $row['engines'] ?? array();
		$engines     = is_array( $raw_engines ) ? $raw_engines : explode( '+', is_scalar( $raw_engines ) ? (string) $raw_engines : '' );
		$counted     = $row['counted'] ?? array();
		if ( is_string( $counted ) ) {
			$counted = json_decode( $counted, true );
		}
		$counted_map = array();
		if ( is_array( $counted ) ) {
			foreach ( $counted as $k => $v ) {
				if ( is_string( $k ) ) {
					$counted_map[ $k ] = $v;
				}
			}
		}
		$margin = $row['margin'] ?? 0.0;
		return array(
			'kind'        => self::str( $row, 'kind' ),
			'object_id'   => self::num( $row, 'object_id' ),
			'scope'       => self::str( $row, 'scope', self::SOURCE ),
			'detected'    => substr( self::str( $row, 'detected' ), 0, 10 ),
			'site_lang'   => substr( self::str( $row, 'site_lang' ), 0, 10 ),
			'second'      => substr( self::str( $row, 'second' ), 0, 10 ),
			'level'       => self::str( $row, 'level', Detector::NONE ),
			'margin'      => round( is_numeric( $margin ) ? (float) $margin : 0.0, 4 ),
			'letters'     => max( 0, self::num( $row, 'letters' ) ),
			'engines'     => array_values( array_filter( array_map( static fn( mixed $e ): string => is_scalar( $e ) ? (string) $e : '', $engines ), static fn( string $e ): bool => '' !== $e ) ),
			'mixed'       => ! empty( $row['mixed'] ),
			'fingerprint' => self::str( $row, 'fingerprint' ),
			'counted'     => $counted_map,
			'flags'       => max( 0, self::num( $row, 'flags' ) ),
			'created_at'  => self::str( $row, 'created_at' ),
		);
	}

	/** @param array<string,mixed> $row */
	private static function str( array $row, string $key, string $default = '' ): string {
		$v = $row[ $key ] ?? $default;
		return is_scalar( $v ) ? (string) $v : '';
	}

	/** @param array<string,mixed> $row */
	private static function num( array $row, string $key ): int {
		$v = $row[ $key ] ?? 0;
		return is_numeric( $v ) ? (int) $v : 0;
	}

	private static function valid( string $kind ): bool {
		return PostAbsent::POST === $kind || PostAbsent::TERM === $kind;
	}
}
