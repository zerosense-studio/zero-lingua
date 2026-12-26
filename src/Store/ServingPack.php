<?php
/**
 * Compiles a language's served translations, gates and routes into immutable PHP files under
 * `WP_LANG_DIR/zero-lingua` so OPcache answers front-end reads in RAM with zero SQL (fallback to DB
 * when unwritable, dirty in-request, or above size caps).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\Retry;
use ZeroLingua\Lang\Registry;

final class ServingPack {

	/** Format stamp: bump to force every site to recompile its serving packs (2: route packs beta.2 and beta.3 left stale). */
	public const FORMAT = 2;

	/** How often one request moves a generation as it writes; past it, once more at its end (an import under traffic). */
	private const MAX_MOVES = 100;

	/** Per-language translation cap (protects OPcache RAM on huge catalogs). */
	public const MAX_ROWS = 5000;

	/** Per-language text payload cap in bytes (2 MiB). */
	public const MAX_BYTES = 2097152;

	/** Max `wp_zl_string_post` rows cached for `Primer::servedTexts()`. */
	public const MAX_MEMBERSHIP = 10000;

	/** Max route rows per table (`Routes` / `TermRoutes`). */
	public const MAX_ROUTES = 5000;

	/** Seconds an older generation file stays on disk for in-flight requests. */
	private const STALE = 300;

	/** Seconds between two looks at the tables behind a compiled file (watch()). */
	public const RECHECK = 60;

	/** @var array<string,array<string,mixed>|false> "blog|kind|key|gen" => loaded pack or false. */
	private static array $loaded = array();

	/** @var array<string,bool> dir => writable. */
	private static array $writable = array();

	/** @var array<int,true> blog_id => translation write happened this request (bypass pack). */
	private static array $dirty = array();

	/** @var array<int,array<string,true>> blog_id => generation options owed one last move at shutdown. */
	private static array $again = array();

	/** @var array<int,array<string,array{0:int,1:string}>> blog_id => generation option => times moved this request, and the folder's files at the last. */
	private static array $moved = array();

	private static bool $settle_hooked = false;

	/** Optional directory override for unit tests. */
	private static ?string $dir_override = null;

	public static function register(): void {
		add_action( 'zero_lingua/translation_purge', array( self::class, 'bump' ), 1, 0 );
		add_action( 'upgrader_process_complete', array( self::class, 'bump' ), 1, 0 );
	}

	/** Test seam: point compiled files at a temp directory and reset per-request state. */
	public static function setDir( ?string $dir ): void {
		self::forget();
		self::$dir_override = $dir;
	}

	/** Test seam: clear all per-request caches and latches. */
	public static function forget(): void {
		self::$loaded        = array();
		self::$writable      = array();
		self::$dirty         = array();
		self::$again         = array();
		self::$moved         = array();
		self::$settle_hooked = false;
		PackLook::forget();
	}

	/** Directory where this blog's compiled packs live (shared with Frontend\TextPack). */
	public static function siteDir(): string {
		if ( null !== self::$dir_override ) {
			return rtrim( self::$dir_override, '/' );
		}
		$base = defined( 'WP_LANG_DIR' ) ? rtrim( (string) WP_LANG_DIR, '/' ) : '';
		if ( '' === $base ) {
			return '';
		}
		$dir = $base . '/zero-lingua';
		return function_exists( 'is_multisite' ) && is_multisite() ? $dir . '/' . self::blogId() : $dir;
	}

	/** Mark current blog dirty for this request and move `Persisted::SERVING_GEN`. */
	public static function bump(): void {
		self::$dirty[ self::blogId() ] = true;
		self::$loaded                  = array();
		if ( function_exists( 'update_option' ) && '' !== self::gen() ) {
			self::move( Persisted::SERVING_GEN );
		}
	}

	/** Whether this request already moved this generation option on this blog: a route table is then read, not its pack. */
	public static function moved( string $option ): bool {
		return isset( self::$moved[ self::blogId() ][ $option ] );
	}

	/**
	 * A write moves the generation of its packs: the request's first always, a later one when a visit has compiled
	 * something since (the folder lists it, whatever generation that visit had). Otherwise it is owed to settle():
	 * a visit may be compiling at this moment.
	 */
	public static function move( string $option ): void {
		$bid               = self::blogId();
		[ $times, $files ] = self::$moved[ $bid ][ $option ] ?? array( 0, '' );
		$now               = $times < self::MAX_MOVES && is_dir( self::siteDir() ) ? implode( '|', (array) preg_grep( '/^serving-owed-/', (array) scandir( self::siteDir() ), PREG_GREP_INVERT ) ) : '';
		if ( $times >= self::MAX_MOVES || ( $times > 0 && $now === $files ) ) {
			self::$again[ $bid ][ $option ] = true;
			return;
		}
		self::$moved[ $bid ][ $option ] = array( $times + 1, $now );
		unset( self::$again[ $bid ][ $option ] );
		self::writeGen( $option );
		if ( ! self::$settle_hooked && function_exists( 'add_action' ) ) {
			self::$settle_hooked = true;
			add_action( 'shutdown', array( self::class, 'settle' ), PHP_INT_MAX, 0 );
		}
	}

	/** Final end-of-request move of every generation that later writes still owe (move()). */
	public static function settle(): void {
		if ( array() === self::$again ) {
			return;
		}
		$blogs       = self::$again;
		self::$again = array();
		$current     = self::blogId();
		$ms          = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' );
		foreach ( $blogs as $blog_id => $options ) {
			$switched = $ms && $blog_id > 0 && $blog_id !== $current;
			if ( $switched ) {
				switch_to_blog( $blog_id );
			}
			try {
				array_map( array( self::class, 'writeGen' ), array_keys( $options ) );
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}

	/**
	 * What wrote the tables without WordPress (phpMyAdmin, a database import) moved no generation: once per RECHECK,
	 * a visit that read $file compares it with them when its page is already sent (PackLook).
	 *
	 * @param \Closure():?string $now what the file would say if compiled now, or null when it cannot be told
	 */
	public static function watch( string $dir, string $stem, string $file, \Closure $now ): void {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) {
			return; // a visit looks: OPcache answers to no command, and a save's reply is not cut short
		}
		if ( (int) @filemtime( self::mark( $dir, $stem ) ) > time() - self::RECHECK || ! self::looked( $dir, $stem ) || ! function_exists( 'add_action' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return;
		}
		$look = new PackLook( self::blogId(), $file, $now );
		add_action( 'shutdown', array( $look, 'take' ), PHP_INT_MAX - 1, 0 ); // before CachePurge::flush() and settle()
		add_action( 'shutdown', array( Retry::class, 'adopt' ), PHP_INT_MAX - 1, 0 );
	}

	/** What a pack named $stem says is what the tables do now; false when the disk refuses the mark (a command's own is replaced). */
	public static function looked( string $dir, string $stem ): bool {
		$mark = self::mark( $dir, $stem );
		return @touch( $mark ) || ( @unlink( $mark ) && @touch( $mark ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
	}

	/** The file whose date is the last look at them. */
	private static function mark( string $dir, string $stem ): string {
		return $dir . '/serving-seen-' . rtrim( $stem, '-.' ) . '.php';
	}

	/**
	 * Load (or compile once when $compile is true) the serving translation pack for $lang, or null.
	 *
	 * @return array{d:array<string,string|array{0:string,1:string}>,s:array<string,array<string,string|array{0:string,1:string}>>,l:array<string,array<int,string>>,m:array<string,true>,o:array<string,string|array{0:string,1:string}>,p:array<int,list<string>>|null,f:list<string>}|null
	 */
	public static function forLang( string $lang, bool $compile = true ): ?array {
		$bid = self::blogId();
		if ( '' === $lang || isset( self::$dirty[ $bid ] ) ) {
			return null;
		}
		$gen = self::gen();
		if ( '' === $gen ) {
			return null;
		}
		$cache_key = $bid . '|t|' . $lang . '|' . $gen;
		if ( array_key_exists( $cache_key, self::$loaded ) ) {
			$held = self::$loaded[ $cache_key ];
			/** @var array{d:array<string,string|array{0:string,1:string}>,s:array<string,array<string,string|array{0:string,1:string}>>,l:array<string,array<int,string>>,m:array<string,true>,o:array<string,string|array{0:string,1:string}>,p:array<int,list<string>>|null,f:list<string>}|null */
			return is_array( $held ) ? $held : null;
		}
		$dir = self::siteDir();
		if ( '' === $dir ) {
			self::$loaded[ $cache_key ] = false;
			return null;
		}
		$safe = preg_replace( '/[^a-zA-Z0-9_-]/', '_', $lang );
		$stem = 'serving-t-' . ( is_string( $safe ) && '' !== $safe ? $safe : 'x' ) . '-';
		$file = $dir . '/' . $stem . self::digest( 't', $lang, $gen ) . '.php';
		if ( ! $compile && ! is_readable( $file ) ) {
			return null;
		}
		$data = self::loadOrCompile( $dir, $stem, $file, static fn(): ?array => self::compileLang( $lang ) );
		if ( ! is_array( $data ) || ! empty( $data['over'] ) || ! isset( $data['d'], $data['s'], $data['l'], $data['m'], $data['o'], $data['f'] ) ) {
			self::$loaded[ $cache_key ] = false;
			return null;
		}
		self::$loaded[ $cache_key ] = $data;
		/** @var array{d:array<string,string|array{0:string,1:string}>,s:array<string,array<string,string|array{0:string,1:string}>>,l:array<string,array<int,string>>,m:array<string,true>,o:array<string,string|array{0:string,1:string}>,p:array<int,list<string>>|null,f:list<string>} $data */
		return $data;
	}

	/** True when $lang and every language in its fallback chain have an active compiled pack. */
	public static function coversChain( string $lang, bool $compile = true ): bool {
		if ( '' === $lang || null === self::forLang( $lang, $compile ) ) {
			return false;
		}
		foreach ( Registry::fallbacksFor( $lang ) as $fb ) {
			if ( null === self::forLang( $fb, $compile ) ) {
				return false;
			}
		}
		return true;
	}

	/** True when the whole fallback chain is packed and carries zero served translations or links. */
	public static function isEmptyForChain( string $lang ): bool {
		if ( '' === $lang ) {
			return false;
		}
		$chain = array_merge( array( $lang ), Registry::fallbacksFor( $lang ) );
		foreach ( $chain as $code ) {
			$pack = self::forLang( $code );
			if ( null === $pack || array() !== $pack['d'] || array() !== $pack['s'] || array() !== $pack['l'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Decode a compact pack value (`string` or `[text, order]`) to `MemoryState::row()`.
	 *
	 * @param mixed $entry
	 * @return array{text:string,order:?string}|null
	 */
	public static function decode( mixed $entry ): ?array {
		if ( is_string( $entry ) ) {
			return MemoryState::row( $entry, null );
		}
		if ( is_array( $entry ) && isset( $entry[0] ) && is_string( $entry[0] ) ) {
			return MemoryState::row( $entry[0], isset( $entry[1] ) && is_string( $entry[1] ) ? $entry[1] : null );
		}
		return null;
	}

	/** True when the compiled serving pack is active for this site (autoloaded generation present). */
	public static function enabled(): bool {
		return '' !== self::gen();
	}

	/**
	 * Read a small auxiliary OPcache PHP array file (`serving-<name>.php`) for this blog, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function readRaw( string $name ): ?array {
		if ( ! self::enabled() ) {
			return null;
		}
		$dir = self::siteDir();
		if ( '' === $dir ) {
			return null;
		}
		$safe = preg_replace( '/[^a-zA-Z0-9_-]/', '_', $name );
		$file = $dir . '/serving-' . ( is_string( $safe ) && '' !== $safe ? $safe : 'x' ) . '.php';
		if ( ! is_readable( $file ) ) {
			return null;
		}
		return self::read( $file );
	}

	/**
	 * A compiled file's array, or null once a damaged one (cut by a copy or a crash) is out of the way: its
	 * parse error would otherwise answer 500 on every page until the next write.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function read( string $file ): ?array {
		try {
			$read = @include $file; // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPressVIPMinimum.Files.IncludingFile.UsingVariable -- own compiled file; another request may delete it now.
		} catch ( \Throwable $e ) {
			$read = null;
		}
		if ( is_array( $read ) ) {
			return $read;
		}
		self::discard( $file );
		return null;
	}

	/** Delete a compiled file and the memory OPcache holds for it, which it never gives back by itself. */
	private static function discard( string $file ): void {
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $file, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		@unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
	}

	/** Put $php at $file through a temporary name; false, and nothing left behind, when the disk refused. */
	public static function put( string $file, string $php ): bool {
		$tmp = $file . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		if ( strlen( $php ) !== @file_put_contents( $tmp, $php ) || ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
			@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
			return false;
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $file, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- it may hold the damaged file this one replaces.
		}
		return true;
	}

	/** Delete what $glob names but $keep, once older than STALE: a request in flight may still read it. */
	public static function prune( string $glob, string $keep ): void {
		foreach ( glob( $glob ) ?: array() as $old ) {
			if ( $old !== $keep && (int) @filemtime( $old ) < time() - self::STALE ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				self::discard( $old );
			}
		}
	}

	/**
	 * Atomically write a small auxiliary OPcache PHP array file (`serving-<name>.php`) for this blog.
	 *
	 * @param array<string,mixed> $data
	 */
	public static function writeRaw( string $name, array $data ): bool {
		if ( ! self::enabled() ) {
			return false;
		}
		$dir = self::siteDir();
		if ( '' === $dir || ! self::writable( $dir ) ) {
			return false;
		}
		$safe = preg_replace( '/[^a-zA-Z0-9_-]/', '_', $name );
		$file = $dir . '/serving-' . ( is_string( $safe ) && '' !== $safe ? $safe : 'x' ) . '.php';
		return self::put( $file, self::php( $data ) );
	}

	/**
	 * Load (or compile once when $compile is true) the route table pack (`p` or `t`), or null.
	 *
	 * @return array{by_id:array<int,array<string,string>>,by_path:array<string,array<string,list<int>>>,ascii:bool,has_old:bool,old?:array<string,array<string,list<int>>>|null,slugs?:array<string,array<string,true>>}|null
	 */
	public static function routes( string $kind, string $gen, string $table, ?string $old_table, string $id_col, bool $compile = true ): ?array {
		if ( '' === $gen || ! self::enabled() ) {
			return null;
		}
		$bid       = self::blogId();
		$cache_key = $bid . '|r|' . $kind . '|' . $gen;
		if ( array_key_exists( $cache_key, self::$loaded ) ) {
			$held = self::$loaded[ $cache_key ];
			/** @var array{by_id:array<int,array<string,string>>,by_path:array<string,array<string,list<int>>>,ascii:bool,has_old:bool,old?:array<string,array<string,list<int>>>|null,slugs?:array<string,array<string,true>>}|null */
			return is_array( $held ) ? $held : null;
		}
		$dir = self::siteDir();
		if ( '' === $dir ) {
			self::$loaded[ $cache_key ] = false;
			return null;
		}
		$stem = 'serving-r-' . $kind . '-';
		$file = $dir . '/' . $stem . self::digest( 'r', $kind, $gen ) . '.php';
		if ( ! $compile && ! is_readable( $file ) ) {
			return null;
		}
		$data = self::loadOrCompile( $dir, $stem, $file, static fn(): ?array => self::compileRoutes( $table, $old_table, $id_col ) );
		if ( ! is_array( $data ) || ! empty( $data['over'] ) || ! isset( $data['by_id'], $data['by_path'], $data['ascii'], $data['has_old'] ) ) {
			self::$loaded[ $cache_key ] = false;
			return null;
		}
		self::$loaded[ $cache_key ] = $data;
		/** @var array{by_id:array<int,array<string,string>>,by_path:array<string,array<string,list<int>>>,ascii:bool,has_old:bool,old?:array<string,array<string,list<int>>>|null,slugs?:array<string,array<string,true>>} $data */
		return $data;
	}

	/**
	 * Did the query just asked fail? wpdb then answers an empty array: a pack compiled from it would say
	 * «nothing here» until the next write, so no pack is made and the visit reads the tables.
	 *
	 * @phpstan-assert-if-false array<int,array<string,mixed>> $rows
	 */
	private static function failed( mixed $rows ): bool {
		/** @var \wpdb $wpdb */
		global $wpdb;
		return ! is_array( $rows ) || '' !== $wpdb->last_error;
	}

	/**
	 * Too much for a pack, so visits read the tables, through the object cache: the sum of the rows is what
	 * PackLook compares then.
	 *
	 * @return array{over:true,sum:string}|null
	 */
	private static function over( string $from, string $columns, string ...$args ): ?array {
		global $wpdb;
		$sql  = "SELECT CONCAT( COUNT(*), ':', BIT_XOR( CRC32( CONCAT_WS( '|', {$columns} ) ) ) ) AS s FROM {$from}";
		$rows = $wpdb->get_results( array() === $args ? $sql : $wpdb->prepare( $sql, ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		if ( self::failed( $rows ) ) {
			return null;
		}
		return array(
			'over' => true,
			'sum'  => is_scalar( $rows[0]['s'] ?? null ) ? (string) $rows[0]['s'] : '',
		);
	}

	/**
	 * Every read of a compile is ordered: PackLook compares the files, and the same rows must write the same one.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function compileLang( string $lang ): ?array {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return null;
		}
		$table   = Schema::translations();
		$order   = MemoryState::orderColumn( 't.' );
		$serving = MemoryState::servingSql( 't' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.hash, t.context, t.text, {$order} FROM {$table} t WHERE t.lang = %s{$serving} ORDER BY t.hash, t.context LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
				$lang,
				self::MAX_ROWS + 1
			),
			ARRAY_A
		);
		if ( self::failed( $rows ) ) {
			return null;
		}
		$over = static fn(): ?array => self::over( "{$table} t WHERE t.lang = %s{$serving}", "t.hash, t.context, t.text, " . str_replace( ' AS mark_order', '', $order ), $lang );
		if ( count( $rows ) > self::MAX_ROWS ) {
			return $over();
		}

		$d      = array();
		$d_own  = array();
		$s      = array();
		$l      = array();
		$o      = array();
		$bytes  = 0;
		foreach ( $rows as $row ) {
			$hash  = is_scalar( $row['hash'] ?? null ) ? (string) $row['hash'] : '';
			$ctx   = is_scalar( $row['context'] ?? null ) ? (string) $row['context'] : '';
			$text  = is_scalar( $row['text'] ?? null ) ? (string) $row['text'] : '';
			$mord  = isset( $row['mark_order'] ) && is_string( $row['mark_order'] ) ? $row['mark_order'] : null;
			$entry = null === $mord ? $text : array( $text, $mord );
			$bytes += strlen( $text );
			if ( $bytes > self::MAX_BYTES ) {
				return $over();
			}
			if ( '' === $ctx ) {
				$d[ $hash ]     = $entry;
				$d_own[ $hash ] = true;
			} elseif ( TranslationMemory::PREVIOUS_CONTEXT === $ctx ) {
				if ( ! isset( $d_own[ $hash ] ) ) {
					$d[ $hash ] = $entry;
				}
			} elseif ( str_starts_with( $ctx, TranslationMemory::SLOT_PREFIX ) ) {
				$s[ $hash ][ $ctx ] = $entry;
			} elseif ( str_starts_with( $ctx, TranslationMemory::LINK_PREFIX ) ) {
				$mark = Gates::linkMark( $ctx );
				if ( null !== $mark && '' !== trim( $text ) ) {
					$l[ $hash ][ $mark ] = $text;
				}
			} elseif ( TranslationMemory::standsAlone( $ctx ) && ! str_starts_with( $ctx, MemoryState::GETTEXT_PREFIX ) ) {
				$o[ $ctx . '|' . $hash ] = $entry;
			}
		}

		$m = array();
		if ( array() !== $d ) {
			$mrows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT DISTINCT t.hash, s.source_text FROM ' . Schema::translations() . ' t JOIN ' . Schema::strings() . " s ON s.hash = t.hash WHERE t.lang = %s AND t.context = '' AND t.text <> '' AND ( s.source_text LIKE 'http://%%' OR s.source_text LIKE 'https://%%' ) ORDER BY t.hash", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
					$lang
				),
				ARRAY_A
			);
			if ( self::failed( $mrows ) ) {
				return null;
			}
			foreach ( $mrows as $mrow ) {
				$src = is_scalar( $mrow['source_text'] ?? null ) ? (string) $mrow['source_text'] : '';
				if ( is_scalar( $mrow['hash'] ?? null ) && ( MediaLibrary::looksLikeImageUrl( $src ) || str_contains( $src, '/uploads/' ) ) ) {
					$m[ (string) $mrow['hash'] ] = true;
				}
			}
		}

		$p = array();
		if ( array() !== $d || array() !== $s ) {
			$sp_rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT post_id, hash FROM ' . Schema::stringPost() . ' ORDER BY post_id, hash LIMIT %d', self::MAX_MEMBERSHIP + 1 ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
				ARRAY_A
			);
			if ( self::failed( $sp_rows ) ) {
				return null;
			}
			if ( count( $sp_rows ) > self::MAX_MEMBERSHIP ) {
				$p = null;
			} else {
				foreach ( $sp_rows as $sp ) {
					$h = is_scalar( $sp['hash'] ?? null ) ? (string) $sp['hash'] : '';
					if ( isset( $d[ $h ] ) || isset( $s[ $h ] ) ) {
						$p[ is_numeric( $sp['post_id'] ?? null ) ? (int) $sp['post_id'] : 0 ][] = $h;
					}
				}
			}
		}

		return array(
			'd' => $d,
			's' => $s,
			'l' => $l,
			'm' => $m,
			'o' => $o,
			'p' => $p,
			// The options pages' stamp (Frontend\DynamicFields), which their every render reads.
			'f' => array_values( array_map( 'strval', array_filter( (array) get_option( Persisted::OPTION_FIELD_HASHES, array() ), 'is_scalar' ) ) ),
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private static function compileRoutes( string $table, ?string $old_table, string $id_col ): ?array {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return null;
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT {$id_col}, lang, full_path FROM {$table} ORDER BY {$id_col}, lang LIMIT %d", self::MAX_ROUTES + 1 ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			ARRAY_A
		);
		if ( self::failed( $rows ) ) {
			return null;
		}
		if ( count( $rows ) > self::MAX_ROUTES ) {
			return self::over( $table, "{$id_col}, lang, full_path" );
		}
		$by_id   = array();
		$by_path = array();
		$ascii   = true;
		foreach ( $rows as $row ) {
			$id   = is_numeric( $row[ $id_col ] ?? null ) ? (int) $row[ $id_col ] : 0;
			$lang = is_scalar( $row['lang'] ?? null ) ? (string) $row['lang'] : '';
			$path = is_scalar( $row['full_path'] ?? null ) ? (string) $row['full_path'] : '';
			if ( $id <= 0 || '' === $lang ) {
				continue;
			}
			$by_id[ $id ][ $lang ] = $path;
			$trim                  = trim( $path, '/' );
			if ( $ascii && 1 === preg_match( '/[^\x00-\x7F]/', $trim ) ) {
				$ascii = false;
			}
			$key = $ascii ? strtolower( $trim ) : mb_strtolower( $trim, 'UTF-8' );
			$by_path[ $lang ][ $key ][] = $id;
		}
		$has_old = false;
		$old_map = array();
		if ( null !== $old_table ) {
			$orows = $wpdb->get_results(
				$wpdb->prepare( "SELECT lang, full_path, {$id_col} FROM {$old_table} ORDER BY retired_at DESC, {$id_col}, lang, full_path LIMIT %d", self::MAX_ROUTES + 1 ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				ARRAY_A
			);
			if ( self::failed( $orows ) ) {
				return null;
			}
			if ( count( $orows ) > self::MAX_ROUTES ) {
				$has_old = true;
				$old_map = null;
			} else {
				foreach ( $orows as $orow ) {
					$oid   = is_numeric( $orow[ $id_col ] ?? null ) ? (int) $orow[ $id_col ] : 0;
					$olang = is_scalar( $orow['lang'] ?? null ) ? (string) $orow['lang'] : '';
					$opath = is_scalar( $orow['full_path'] ?? null ) ? trim( (string) $orow['full_path'], '/' ) : '';
					if ( $oid <= 0 || '' === $olang ) {
						continue;
					}
					$has_old = true;
					if ( $ascii && 1 === preg_match( '/[^\x00-\x7F]/', $opath ) ) {
						$ascii = false;
					}
					$okey = $ascii ? strtolower( $opath ) : mb_strtolower( $opath, 'UTF-8' );
					$old_map[ $olang ][ $okey ][] = $oid;
				}
			}
		}
		$slugs = array();
		if ( 'post_id' === $id_col && array() !== $by_id ) {
			$posts_table = is_string( $wpdb->posts ) ? $wpdb->posts : '';
			if ( '' !== $posts_table ) {
				$ids = array_keys( $by_id );
				foreach ( array_chunk( $ids, 500 ) as $chunk ) {
					$in    = implode( ',', array_map( 'intval', $chunk ) );
					$prows = $wpdb->get_results( "SELECT ID, post_name FROM {$posts_table} WHERE ID IN ({$in}) ORDER BY ID", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
					if ( self::failed( $prows ) ) {
						return null;
					}
					foreach ( $prows as $pr ) {
						$pid   = is_numeric( $pr['ID'] ?? null ) ? (int) $pr['ID'] : 0;
						$sname = is_scalar( $pr['post_name'] ?? null ) ? strtolower( (string) $pr['post_name'] ) : '';
						if ( $pid <= 0 || '' === $sname || ! isset( $by_id[ $pid ] ) ) {
							continue;
						}
						foreach ( array_keys( $by_id[ $pid ] ) as $rl ) {
							$slugs[ $rl ][ $sname ] = true;
						}
					}
				}
			}
		}
		$out = array(
			'by_id'   => $by_id,
			'by_path' => $by_path,
			'ascii'   => $ascii,
			'has_old' => $has_old,
			'old'     => $old_map,
		);
		if ( 'post_id' === $id_col ) {
			$out['slugs'] = $slugs;
		}
		return $out;
	}

	/**
	 * @param callable():(?array<string,mixed>) $build
	 * @return array<string,mixed>|null
	 */
	private static function loadOrCompile( string $dir, string $stem, string $file, callable $build ): ?array {
		if ( is_readable( $file ) ) {
			$read = self::read( $file );
			if ( null !== $read ) {
				self::watch(
					$dir,
					$stem,
					$file,
					static function () use ( $build ): ?string {
						$data = $build();
						return null === $data ? null : self::php( $data );
					}
				);
				return $read;
			}
		}
		if ( ! self::writable( $dir ) ) {
			return null;
		}
		$data = $build();
		if ( null === $data ) {
			return null;
		}
		self::write( $dir, $file, $stem, $data );
		return $data;
	}

	/** @param array<string,mixed> $data */
	private static function php( array $data ): string {
		return "<?php\nreturn " . var_export( $data, true ) . ";\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- compiled OPcache array.
	}

	/** @param array<string,mixed> $data */
	private static function write( string $dir, string $file, string $stem, array $data ): bool {
		if ( ! self::put( $file, self::php( $data ) ) ) {
			return false;
		}
		self::looked( $dir, $stem );
		self::prune( $dir . '/' . $stem . '*.php*', $file ); // `.php.….tmp` too: a process that died writing
		return true;
	}

	private static function writable( string $dir ): bool {
		if ( ! array_key_exists( $dir, self::$writable ) ) {
			$ok = is_dir( $dir ) || ( function_exists( 'wp_mkdir_p' ) ? wp_mkdir_p( $dir ) : @mkdir( $dir, 0755, true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
			self::$writable[ $dir ] = $ok && ( function_exists( 'wp_is_writable' ) ? wp_is_writable( $dir ) : is_writable( $dir ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return self::$writable[ $dir ];
	}

	private static function gen(): string {
		if ( function_exists( 'wp_load_alloptions' ) ) {
			$val = wp_load_alloptions()[ Persisted::SERVING_GEN ] ?? '';
			return is_scalar( $val ) ? (string) $val : '';
		}
		if ( ! function_exists( 'get_option' ) ) {
			return '';
		}
		$val = get_option( Persisted::SERVING_GEN, false );
		return false !== $val && is_scalar( $val ) ? (string) $val : '';
	}

	/** Random, never the next number: two requests at once would both write it, and the first one's pack would answer for both. */
	private static function writeGen( string $option ): void {
		update_option( $option, random_int( 1, PHP_INT_MAX ), true );
	}

	private static function digest( string $kind, string $key, string $gen ): string {
		$all    = function_exists( 'wp_load_alloptions' ) ? wp_load_alloptions() : array();
		$db_ver = $all[ Persisted::DB_VERSION ] ?? ( function_exists( 'get_option' ) ? get_option( Persisted::DB_VERSION, 0 ) : 0 );
		$home   = $all['home'] ?? '';
		return substr(
			md5(
				implode(
					"\0",
					array(
						(string) self::FORMAT,
						(string) self::blogId(),
						$kind,
						$key,
						$gen,
						is_scalar( $db_ver ) ? (string) $db_ver : '0',
						is_scalar( $home ) ? (string) $home : '', // files copied to a new address with the database
					)
				)
			),
			0,
			16
		);
	}

	private static function blogId(): int {
		return function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
	}
}
