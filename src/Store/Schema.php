<?php
/**
 * Table names and DDL for the translation memory + routes. The TM is the indexed runtime store (not JSON).
 * JSON is export-only. `hash` is the md5 (hex, 32 chars) of the string *skeleton* (placeholder form).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Persisted;

final class Schema {

	/**
	 * Bump when the DDL below changes so existing installs upgrade on boot. A bump re-collects
	 * nothing (L26722): a change that needs every post walked again (rows, fields, membership)
	 * bumps Core\Recollector::SHAPE_VERSION too, whose pass does it by batches.
	 */
	public const DB_VERSION = 22;

	/**
	 * The type `zl_strings.producers` must carry since DB_VERSION 11: the post-condition that the widening landed
	 * (Upgrader::schemaCurrent), since it adds no column for the probe to see.
	 */
	public const PRODUCERS_TYPE = 'int unsigned';

	/** `information_schema.COLUMN_TYPE`, reduced to the part that is a decision. */
	public static function normalizeColumnType( string $type ): string {
		return trim( (string) preg_replace( array( '/\(\d+(,\d+)?\)/', '/\s+/' ), array( '', ' ' ), strtolower( $type ) ) );
	}

	/**
	 * THE DB_VERSION EACH PIECE OF DDL ARRIVED IN, for the serve and collect paths that
	 * name it — asked through has(), never by comparing the stamp at a call site.
	 * (`zl_paragraph_runs` keeps its own, ParagraphRuns::DB_VERSION, which predates these.)
	 */
	public const ROUTES_OLD_SINCE  = 10; // the table zl_routes_old
	public const TERM_CLAIMS_SINCE = 12; // the table zl_term_claims
	public const MACHINE_SINCE     = 12; // zl_strings.machine and machine_rule
	public const MARK_ORDER_SINCE  = 13; // zl_translations.mark_order
	public const ID_ALIASES_SINCE    = 14; // the table zl_id_aliases
	public const WRITE_LOG_SINCE     = 14; // the table zl_write_log
	public const POST_ABSENT_SINCE   = 15; // the table zl_post_absent
	public const LANG_VERDICTS_SINCE = 16; // the table zl_lang_verdicts
	public const TERM_ROUTES_OLD_SINCE = 17; // the table zl_term_routes_old
	public const HISTORY_SINCE         = 18; // the table zl_history
	public const WRITTEN_IN_SINCE           = 19; // zl_strings.written_in
	public const POST_ABSENT_REDIRECT_SINCE = 20; // zl_post_absent.redirect_to
	public const SEARCH_INDEX_SINCE         = 21; // the table zl_search_index

	/**
	 * Does the stamped schema have what DB_VERSION $since added? During an upgrade, requests
	 * run new code on old tables until the DDL lands, so queries name new columns only when
	 * this says so (L18207). Unstamped `0` passes only when no legacy `zs_lxe_*` install exists.
	 */
	public static function has( int $since ): bool {
		$raw     = get_option( Persisted::DB_VERSION, 0 );
		$stamped = is_numeric( $raw ) ? (int) $raw : 0;
		if ( 0 !== $stamped ) {
			return $stamped >= $since;
		}
		if ( function_exists( 'wp_load_alloptions' ) ) {
			$all = wp_load_alloptions();
			if ( array_key_exists( 'zs_lxe_db_version', $all ) ) {
				return false === $all['zs_lxe_db_version'];
			}
			if ( function_exists( 'wp_cache_get' ) && false !== wp_cache_get( 'zs_lxe_db_version', 'options' ) ) {
				return false;
			}
			return true;
		}
		return false === get_option( 'zs_lxe_db_version', false );
	}

	public static function strings(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_strings';
	}

	public static function translations(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_translations';
	}

	public static function routes(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_routes';
	}

	/**
	 * The width of `full_path` (VARCHAR(255) chars in the three route tables): a longer path
	 * is no route. PATH_PREFIXES is the most prefixes of one path that fit, the bound
	 * Routes::resolveRanked() and its term copy apply.
	 */
	public const PATH_CHARS    = 255;
	public const PATH_PREFIXES = 128;

	/** Can $path (edge slashes trimmed, as the tables store it) be a route at all? */
	public static function holdsPath( string $path ): bool {
		return mb_strlen( $path, 'UTF-8' ) <= self::PATH_CHARS;
	}

	/** Maps a source-string hash to the post(s) it appears in (for orphan detection). */
	public static function stringPost(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_string_post';
	}

	/** Translated-slug routes for taxonomy TERMS (mirror of routes, keyed by term). */
	public static function termRoutes(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_term_routes';
	}

	/** The paths a post USED to answer at in a language — what the Router 301s from (Routes::retire / lookupOld). */
	public static function routesOld(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_routes_old';
	}

	/** routesOld() for TERMS (DB_VERSION 17, L24987): what TermRoutes::retire() writes and the Router 301s from. */
	public static function termRoutesOld(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_term_routes_old';
	}

	/** Which hashes a live term stamps, materialized (`wp_termmeta.meta_value` has no index). */
	public static function termClaims(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_term_claims';
	}

	/**
	 * Which paragraph each old piece belongs to, materialized (DB_VERSION 13, PLAN-DEUDA D35), so «which
	 * paragraphs have this run?» is one query, not a walk of every Etch tree.
	 */
	public static function paragraphRuns(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_paragraph_runs';
	}

	/**
	 * Which id a retired id stands for (DB_VERSION 14), e.g. a merged WPML copy whose id lives
	 * on in exports and old links. Outlives the object on purpose. Read by
	 * zero_lingua_canonical_id() and Routing\AliasRedirect (Store\IdAliases).
	 */
	public static function idAliases(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_id_aliases';
	}

	/** WHAT A BULK WRITER CHANGED, SO IT CAN BE UNDONE (DB_VERSION 14). */
	public static function writeLog(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_write_log';
	}

	/**
	 * In which languages a post or term does not exist (DB_VERSION 15): `_zl_langs` turned
	 * inside out, so a listing's anti-join costs an index probe per row. Derived and
	 * disposable, rebuilt on meta or registry change. Store\PostAbsent owns it.
	 */
	public static function postAbsent(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_post_absent';
	}

	/**
	 * Which language an object is written in, as the detector last said (DB_VERSION 16), per
	 * (object, scope). Never the truth (that is `_zl_written_in`, `_zl_langs` and
	 * `_zl_lang_dismissed`). Derived and disposable. Store\Verdicts owns it.
	 */
	public static function langVerdicts(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_lang_verdicts';
	}

	/** A translation's history (DB_VERSION 18): one row per change. Store\TranslationHistory owns it. */
	public static function history(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_history';
	}

	/** Optional FULLTEXT search index for sites past SearchSize::limit() (Store\SearchIndexStore). */
	public static function searchIndex(): string {
		global $wpdb;
		return $wpdb->prefix . 'zl_search_index';
	}

	/**
	 * Every Zerø Lingua table name for a given blog ID or table prefix (multisite `wpmu_drop_tables`).
	 *
	 * @param int|string $blog_or_prefix Blog ID or explicit table prefix.
	 * @return string[]
	 */
	public static function blogTables( int|string $blog_or_prefix ): array {
		global $wpdb;
		if ( is_int( $blog_or_prefix ) ) {
			$prefix = is_object( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' )
				? (string) $wpdb->get_blog_prefix( $blog_or_prefix )
				: 'wp_' . ( $blog_or_prefix > 1 ? $blog_or_prefix . '_' : '' );
		} else {
			$prefix = $blog_or_prefix;
		}
		$cur = is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : 'wp_';
		$out = array();
		foreach ( self::tables() as $table ) {
			$out[] = $prefix . substr( $table, strlen( $cur ) );
		}
		return $out;
	}

	/**
	 * Create every table, or grow it to the current shape: dbDelta over each
	 * statement of ddl(), in its order. dbDelta creates a missing table and adds a
	 * missing column in place, and swallows its own failures — which is why the
	 * Upgrader asks schemaCurrent() before it stamps a version.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		foreach ( self::ddl( $wpdb->get_charset_collate() ) as $statement ) {
			dbDelta( $statement );
		}
	}

	/**
	 * Every table the DDL creates, full names under the current prefix, in creation order: the keys of ddl(),
	 * never a hand-typed list (tests/unit/SchemaTablesTest.php).
	 *
	 * @return string[]
	 */
	public static function tables(): array {
		return array_keys( self::ddl( '' ) );
	}

	/**
	 * The DDL: table name => its CREATE TABLE, in creation order. The only place a table is
	 * declared, so install() and tables() cannot disagree.
	 *
	 * @param string $charset `$wpdb->get_charset_collate()` for install(); tables() passes '' (keys only).
	 * @return array<string,string>
	 */
	public static function ddl( string $charset ): array {
		$strings     = self::strings();
		$trans       = self::translations();
		$routes      = self::routes();
		$string_post = self::stringPost();
		$ddl         = array();

		// zl_strings columns (L26343): `is_global` provenance and security boundary, a one-way latch;
		// `producers` who wrote the row (Store\Producer, OR'd); `locked` the owner's «never machine-translate»;
		// `machine` + `machine_rule` cache isMachineValue() with its rule, never read to delete; `written_in`
		// the language the source is written in, '' the default (DB 19). A new column goes LAST, named by
		// Upgrader::NEWEST_COLUMN (L26333).
		$ddl[ $strings ] = "CREATE TABLE {$strings} (
				hash CHAR(32) NOT NULL,
				source_text LONGTEXT NOT NULL,
				is_global TINYINT(1) NOT NULL DEFAULT 0,
				producers INT UNSIGNED NOT NULL DEFAULT 0,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				locked TINYINT(1) NOT NULL DEFAULT 0,
				machine TINYINT(1) NOT NULL DEFAULT 0,
				machine_rule SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				written_in VARCHAR(10) NOT NULL DEFAULT '',
				PRIMARY KEY  (hash),
				KEY is_global (is_global),
				KEY machine_rule (machine_rule)
			) {$charset};";

		// `context`: '' the shared translation, `slot:<path>` a field's override (falls back to
		// ''); VARCHAR(100) utf8mb4 keeps the PK under 767 bytes. `locked` (DB 9): do not
		// re-translate this translation, an axis apart from `review`. `mark_order` (DB 13, PLAN-DEUDA D60):
		// which source tag each inline tag is when reordered, set at write; NULL = in order.
		// Notes live outside the string: dbDelta would read SQL comments as columns.
		$ddl[ $trans ] = "CREATE TABLE {$trans} (
				hash CHAR(32) NOT NULL,
				lang VARCHAR(10) NOT NULL,
				context VARCHAR(100) NOT NULL DEFAULT '',
				text LONGTEXT NOT NULL,
				origin VARCHAR(10) NOT NULL DEFAULT 'human',
				review VARCHAR(10) NOT NULL DEFAULT 'draft',
				ai_model VARCHAR(60) DEFAULT NULL,
				updated_by BIGINT(20) UNSIGNED DEFAULT NULL,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				locked TINYINT(1) NOT NULL DEFAULT 0,
				mark_order TEXT DEFAULT NULL,
				PRIMARY KEY  (hash, lang, context),
				KEY lang_review (lang, review, context)
			) {$charset};";

		// `full_path` is indexed as a PREFIX (lang 10 + full_path 180, all utf8mb4 =
		// 40 + 720 = 760 B) to stay under the 767-byte legacy index limit (MySQL 5.6
		// / MariaDB ≤10.1, COMPACT row format). A full-column key would be ~1060 B and
		// the whole CREATE TABLE would fail there — dbDelta swallows the error and the
		// routes table would silently never exist, so translated slugs never resolve.
		$ddl[ $routes ] = "CREATE TABLE {$routes} (
				post_id BIGINT(20) UNSIGNED NOT NULL,
				lang VARCHAR(10) NOT NULL,
				slug VARCHAR(200) NOT NULL,
				full_path VARCHAR(255) NOT NULL,
				PRIMARY KEY  (post_id, lang),
				KEY lang_path (lang, full_path(180))
			) {$charset};";

		$ddl[ $string_post ] = "CREATE TABLE {$string_post} (
				hash CHAR(32) NOT NULL,
				post_id BIGINT(20) UNSIGNED NOT NULL,
				PRIMARY KEY  (hash, post_id),
				KEY post_id (post_id)
			) {$charset};";

		// Same shape as routes (v4 prefix-index rationale applies identically):
		// full_path is the term's hierarchical slug chain, WITHOUT the taxonomy
		// base — the base is mapped separately (per-language URL bases).
		$term_routes = self::termRoutes();
		$ddl[ $term_routes ] = "CREATE TABLE {$term_routes} (
				term_id BIGINT(20) UNSIGNED NOT NULL,
				lang VARCHAR(10) NOT NULL,
				slug VARCHAR(200) NOT NULL,
				full_path VARCHAR(255) NOT NULL,
				PRIMARY KEY  (term_id, lang),
				KEY lang_path (lang, full_path(180))
			) {$charset};";

		// DB_VERSION 10: addresses a post retired, so a changed translated slug is a 301 (as
		// `_wp_old_slug`), read only after zl_routes missed. No primary key (a path can be
		// retired by several posts; lookupOld() takes the newest), but one row per (language,
		// path, post): Routes::retire() drops the post's earlier row. No expiry.
		$routes_old = self::routesOld();
		$ddl[ $routes_old ] = "CREATE TABLE {$routes_old} (
				lang VARCHAR(10) NOT NULL,
				full_path VARCHAR(255) NOT NULL,
				post_id BIGINT(20) UNSIGNED NOT NULL,
				retired_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				KEY lang_path (lang, full_path(180)),
				KEY post_id (post_id)
			) {$charset};";

		// DB_VERSION 12 — THE TERMS' CLAIM (see termClaims() above for why it is a
		// table). `hash` leads the primary key because the ONE read is an
		// anti-join on it (StringMembership::claimJoin()); `term` carries the
		// maintenance writes, which are always «this term's rows», or «this term's
		// rows for this stamp key» (Store\TermClaims).
		$term_claims = self::termClaims();
		$ddl[ $term_claims ] = "CREATE TABLE {$term_claims} (
				hash CHAR(32) NOT NULL,
				term_id BIGINT(20) UNSIGNED NOT NULL,
				meta_key VARCHAR(20) NOT NULL,
				PRIMARY KEY  (hash, term_id, meta_key),
				KEY term (term_id, meta_key)
			) {$charset};";

		// DB_VERSION 13 — WHICH PARAGRAPH EACH OLD PIECE BELONGS TO (paragraphRuns()). `run`
		// leads the primary key because every read is «these runs»; `post_id` carries the
		// maintenance writes, always «this post's rows». 128 + 128 + 8 B on utf8mb4, far
		// under the 767-byte legacy index limit.
		$paragraph_runs         = self::paragraphRuns();
		$ddl[ $paragraph_runs ] = "CREATE TABLE {$paragraph_runs} (
				run CHAR(32) NOT NULL,
				paragraph CHAR(32) NOT NULL,
				post_id BIGINT(20) UNSIGNED NOT NULL,
				PRIMARY KEY  (run, paragraph, post_id),
				KEY post_id (post_id)
			) {$charset};";

		// DB_VERSION 14, retired ids (idAliases()). `kind` `p`/`t`: post and term ids can
		// collide. The PK is the read; `canonical` serves the chain-flattening write. `lang`
		// and `origin` are for the panel and the undo.
		$id_aliases         = self::idAliases();
		$ddl[ $id_aliases ] = "CREATE TABLE {$id_aliases} (
				kind CHAR(1) NOT NULL,
				alias_id BIGINT(20) UNSIGNED NOT NULL,
				canonical_id BIGINT(20) UNSIGNED NOT NULL,
				lang VARCHAR(10) NOT NULL DEFAULT '',
				origin VARCHAR(20) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (kind, alias_id),
				KEY canonical (kind, canonical_id)
			) {$charset};";

		// DB_VERSION 14 — THE WRITE LOG (writeLog()). `run` is the 12-character id of one
		// import or one swap; `step` names the stage; `target` the storage (post, postmeta,
		// order item meta, a translation row…) and `ref` the key inside it. Values are
		// LONGTEXT and nullable: «did not exist» is a value the undo has to restore. `id`
		// orders the undo (newest first).
		$write_log         = self::writeLog();
		$ddl[ $write_log ] = "CREATE TABLE {$write_log} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				run CHAR(12) NOT NULL,
				step VARCHAR(32) NOT NULL,
				target VARCHAR(20) NOT NULL,
				ref VARCHAR(191) NOT NULL,
				before_value LONGTEXT NULL,
				after_value LONGTEXT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY run_step (run, step)
			) {$charset};";

		// DB_VERSION 15, absence (postAbsent()). `lang` leads the PK for the listing's
		// anti-join; `object` serves per-object reads and writes. `kind` `p` or `t`.
		// `redirect_to` (DB 20): optional target language code for this row's 301; NULL = default landing.
		$post_absent         = self::postAbsent();
		$ddl[ $post_absent ] = "CREATE TABLE {$post_absent} (
				lang VARCHAR(10) NOT NULL,
				kind CHAR(1) NOT NULL,
				object_id BIGINT(20) UNSIGNED NOT NULL,
				redirect_to VARCHAR(10) DEFAULT NULL,
				PRIMARY KEY  (lang, kind, object_id),
				KEY object (kind, object_id)
			) {$charset};";

		// DB_VERSION 16, detector verdicts (langVerdicts()). PK = (object, scope);
		// `scope_lang_level` serves the wp-admin filter and the CLI list. `counted` (JSON)
		// lets a later AI decide again; `flags` remembers what was announced (Verdicts::FLAG_*).
		$lang_verdicts         = self::langVerdicts();
		$ddl[ $lang_verdicts ] = "CREATE TABLE {$lang_verdicts} (
				kind CHAR(1) NOT NULL,
				object_id BIGINT(20) UNSIGNED NOT NULL,
				scope VARCHAR(20) NOT NULL DEFAULT 'source',
				detected VARCHAR(10) NOT NULL DEFAULT '',
				site_lang VARCHAR(10) NOT NULL DEFAULT '',
				second VARCHAR(10) NOT NULL DEFAULT '',
				level VARCHAR(10) NOT NULL DEFAULT 'none',
				margin DECIMAL(5,4) NOT NULL DEFAULT 0,
				letters INT UNSIGNED NOT NULL DEFAULT 0,
				engines VARCHAR(40) NOT NULL DEFAULT '',
				mixed TINYINT(1) NOT NULL DEFAULT 0,
				fingerprint CHAR(32) NOT NULL DEFAULT '',
				counted TEXT NULL,
				flags TINYINT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (kind, object_id, scope),
				KEY scope_lang_level (scope, site_lang, level)
			) {$charset};";

		// DB_VERSION 17 — THE ADDRESSES A TERM HAS RETIRED (L24987): zl_routes_old for terms,
		// the same shape and the same rules. `full_path` is the term's path without its
		// taxonomy base, as in zl_term_routes, so a category and a tag can share one; the
		// Router keeps the term whose base the request carries.
		$term_routes_old         = self::termRoutesOld();
		$ddl[ $term_routes_old ] = "CREATE TABLE {$term_routes_old} (
				lang VARCHAR(10) NOT NULL,
				full_path VARCHAR(255) NOT NULL,
				term_id BIGINT(20) UNSIGNED NOT NULL,
				retired_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				KEY lang_path (lang, full_path(180)),
				KEY term_id (term_id)
			) {$charset};";

		// DB_VERSION 18, a translation's history (history()): the row it changed, what the change
		// was and who, no text. `row_key` is the one read (568 B on utf8mb4); `id` orders it. The
		// newest column of the schema is this table's last one (Upgrader::NEWEST_TABLE / NEWEST_COLUMN).
		$history         = self::history();
		$ddl[ $history ] = "CREATE TABLE {$history} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				hash CHAR(32) NOT NULL,
				lang VARCHAR(10) NOT NULL,
				context VARCHAR(100) NOT NULL DEFAULT '',
				kind VARCHAR(10) NOT NULL,
				review VARCHAR(10) NOT NULL DEFAULT '',
				user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY row_key (hash, lang, context)
			) {$charset};";

		// Optional FULLTEXT search index (searchIndex()): populated only on demand when a site passes
		// SearchSize::limit() or enables zl_search_fulltext; its FULLTEXT key is added on demand by
		// SearchIndexStore::ensureTable() so a host without FULLTEXT support never blocks schema install.
		$search_index         = self::searchIndex();
		$ddl[ $search_index ] = "CREATE TABLE {$search_index} (
				post_id BIGINT(20) UNSIGNED NOT NULL,
				lang VARCHAR(16) NOT NULL,
				content MEDIUMTEXT NOT NULL,
				PRIMARY KEY  (post_id, lang)
			) {$charset};";

		return $ddl;
	}

	/** First DB_VERSION 22 secondary index absent from `information_schema.STATISTICS`, or null when all exist. */
	public static function missingIndex(): ?string {
		global $wpdb;
		foreach ( array(
			array( self::translations(), 'lang_review' ),
			array( self::routesOld(), 'post_id' ),
			array( self::termRoutesOld(), 'term_id' ),
		) as [ $table, $index ] ) {
			$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare(
					'SELECT INDEX_NAME FROM information_schema.STATISTICS
					 WHERE table_schema = DATABASE() AND table_name = %s AND index_name = %s LIMIT 1',
					$table,
					$index
				)
			);
			if ( null === $found ) {
				return $table . '.' . $index;
			}
		}
		return null;
	}
}
