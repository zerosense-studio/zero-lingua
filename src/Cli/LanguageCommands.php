<?php
/**
 * `wp zero-lingua language …`: which language the site's content is written in (detect, scan, list,
 * only, dismiss), per docs/LANGUAGE-DETECT-DESIGN.md §5.
 *
 * `manage_options` for the verbs that read or judge the whole site; `edit_post`/`edit_term` for those
 * that act on one object, in Commands::capRefusal()'s words.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Cli;

use ZeroLingua\Core\Lock;
use ZeroLingua\Detect\Detector;
use ZeroLingua\Detect\Judge;
use ZeroLingua\Detect\Scan;
use ZeroLingua\Detect\SiteProfiles;
use ZeroLingua\Detect\WrittenLanguage;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\Verdicts;

/**
 * Detect, store and act on the language content is written in.
 */
final class LanguageCommands {

	public function __construct(
		private readonly WrittenLanguage $written,
		private readonly SiteProfiles $profiles,
		private readonly ?Judge $judge = null,
		private readonly ?Scan $scan = null,
		private readonly ?Verdicts $verdicts = null,
		private readonly ?ContentLanguages $languages = null,
		private readonly ?Registry $registry = null
	) {}

	public static function register( WrittenLanguage $written, SiteProfiles $profiles, ?Judge $judge = null, ?Scan $scan = null, ?Verdicts $verdicts = null, ?ContentLanguages $languages = null, ?Registry $registry = null ): void {
		if ( ! defined( 'WP_CLI' ) || ! \WP_CLI ) {
			return;
		}
		\WP_CLI::add_command( 'zero-lingua language', new self( $written, $profiles, $judge, $scan, $verdicts, $languages, $registry ) );
	}

	/**
	 * Detect the language posts are written in. Writes nothing.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Post ids. Without ids, the newest posts of --type.
	 *
	 * [--type=<post_type>]
	 * : Post type to read when no ids are given.
	 * ---
	 * default: product
	 * ---
	 *
	 * [--limit=<n>]
	 * : How many posts of --type.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--rebuild-profiles]
	 * : Learn the site's language profiles again before detecting.
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp zero-lingua language detect 812 --user=1
	 *     wp zero-lingua language detect --type=product --limit=200 --format=csv --user=1
	 *
	 * @param list<string>          $args
	 * @param array<string,string> $assoc
	 */
	public function detect( array $args, array $assoc ): void {
		$refusal = Commands::capRefusal( 'manage_options', 'detect the language posts are written in' );
		if ( null !== $refusal ) {
			\WP_CLI::error( $refusal );
		}
		// Learned when stale (a save only reads what is kept): a measurement reads what a scan reads.
		isset( $assoc['rebuild-profiles'] ) ? $this->profiles->rebuild() : $this->profiles->all();
		$ids = array_map( 'intval', $args );
		if ( array() === $ids ) {
			$ids = array_map(
				'intval',
				get_posts(
					array(
						'post_type'        => (string) ( $assoc['type'] ?? 'product' ),
						'post_status'      => array( 'publish', 'draft', 'pending', 'private' ),
						'numberposts'      => max( 1, (int) ( $assoc['limit'] ?? 50 ) ),
						'orderby'          => 'modified',
						'fields'           => 'ids',
						'suppress_filters' => true,
					)
				)
			);
		}
		$rows = array();
		foreach ( $ids as $id ) {
			$v       = $this->written->ofPost( $id );
			$title   = get_post_field( 'post_title', $id );
			$profile = array();
			foreach ( $v['profile'] as $pk => $pv ) {
				$profile[ (string) $pk ] = (float) $pv;
			}
			$rows[]  = array(
				'id'        => $id,
				'title'     => mb_substr( is_scalar( $title ) ? (string) $title : '', 0, 40 ),
				'detected'  => $v['language'],
				'site'      => $v['site_language'] ?? '—',
				'level'     => $v['level'],
				'margin'    => (string) $v['margin'],
				'agreement' => (string) $v['agreement'],
				'letters'   => (string) $v['letters'],
				'mixed'     => $v['mixed'] ? 'yes' : '',
				'engines'   => implode( '+', (array) $v['engines'] ),
				'profile'   => self::profileCell( $profile ),
			);
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $rows, array_keys( $rows[0] ?? array( 'id' => 0 ) ) );
	}

	/**
	 * Judge posts and terms and store what the detector says about each.
	 *
	 * The same path a save takes (and the background scan): the verdict is stored, the notice
	 * and the list filter read it, and what is due is announced once per text — a candidate
	 * for the role swap when automatic mode is on, a question to the AI for a close pair.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : One post type or one taxonomy. Default: every type and taxonomy the plugin translates.
	 *
	 * [--limit=<n>]
	 * : Stop after this many objects. Default: all of them.
	 *
	 * [--dry-run]
	 * : Judge and print, storing and announcing nothing.
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua language scan
	 *     wp --user=1 zero-lingua language scan --type=product --limit=100 --dry-run
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function scan( array $args, array $assoc ): void {
		$refusal = Commands::capRefusal( 'manage_options', 'judge the language content is written in' );
		if ( null !== $refusal ) {
			\WP_CLI::error( $refusal );
		}
		if ( null === $this->judge || null === $this->scan ) {
			\WP_CLI::error( 'The plugin did not expose its written-language judge — is the engine booted here?' );
		}
		$store = ! isset( $assoc['dry-run'] );
		$limit = max( 0, (int) ( $assoc['limit'] ?? 0 ) );
		$type  = trim( (string) ( $assoc['type'] ?? '' ) );
		$this->profiles->all();

		// UNDER THE SCAN'S LOCK when it stores: the cron scan (Detect\Scan) judges the same
		// objects, and the two must not write their verdicts at once.
		if ( $store && ! Lock::take( 'zl_lang_scan_', 60 ) ) {
			\WP_CLI::error( 'The background language scan is running and kept its lock for a minute. Run this again when it is done, or with --dry-run.' );
		}
		try {
			$this->judgeAll( $store, $limit, $type, (string) ( $assoc['format'] ?? 'table' ) );
		} finally {
			if ( $store ) {
				Lock::release( 'zl_lang_scan_' );
			}
		}
	}

	/** scan()'s walk. */
	private function judgeAll( bool $store, int $limit, string $type, string $format ): void {
		if ( null === $this->scan || null === $this->judge ) {
			return;
		}
		$judged = 0;
		$shown  = array();
		$counts = array_fill_keys( array( Detector::NONE, Detector::POSSIBLE, Detector::PROBABLE, Detector::HIGH ), 0 );
		foreach ( self::kinds( $type ) as $kind => $only ) {
			$cursor = 0;
			while ( 0 === $limit || $judged < $limit ) {
				$ids = $this->scan->nextIds( $kind, $cursor, 100, $only );
				if ( array() === $ids ) {
					break;
				}
				foreach ( $ids as $id ) {
					$cursor = $id;
					$row    = $this->judge->judge( $kind, $id, $store );
					if ( null === $row ) {
						continue;
					}
					++$judged;
					++$counts[ $row['level'] ];
					// Only what has something to say is printed; the rest is counted.
					if ( Detector::NONE !== $row['level'] ) {
						$shown[] = self::rowCells( $row );
					}
					if ( 0 !== $limit && $judged >= $limit ) {
						break 2;
					}
				}
			}
		}
		if ( array() !== $shown ) {
			\WP_CLI\Utils\format_items( $format, $shown, array_keys( $shown[0] ) );
		}
		\WP_CLI::success(
			sprintf(
				'%d judged%s: %d high, %d probable, %d possible, %d with nothing to say.',
				$judged,
				$store ? '' : ' (dry run: nothing stored or announced)',
				$counts[ Detector::HIGH ],
				$counts[ Detector::PROBABLE ],
				$counts[ Detector::POSSIBLE ],
				$counts[ Detector::NONE ]
			)
		);
	}

	/**
	 * The stored verdicts.
	 *
	 * ## OPTIONS
	 *
	 * [--level=<level>]
	 * : possible, probable, high, none or all; several with commas.
	 * ---
	 * default: probable,high
	 * ---
	 *
	 * [--lang=<code>]
	 * : Only verdicts that detected this language (the engine's code or the site's).
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua language list
	 *     wp --user=1 zero-lingua language list --level=all --lang=en --format=json
	 *
	 * @subcommand list
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function list_( array $args, array $assoc ): void {
		$refusal = Commands::capRefusal( 'manage_options', 'list the language verdicts' );
		if ( null !== $refusal ) {
			\WP_CLI::error( $refusal );
		}
		if ( null === $this->verdicts ) {
			\WP_CLI::error( 'The plugin did not expose its verdicts store — is the engine booted here?' );
		}
		$levels = self::levels( (string) ( $assoc['level'] ?? 'probable,high' ) );
		if ( array() === $levels ) {
			\WP_CLI::error( 'Unknown level. Use possible, probable, high, none or all.' );
		}
		$rows = array_map( static fn( array $row ): array => self::rowCells( $row ), $this->verdicts->listed( $levels, Registry::sanitizeCode( (string) ( $assoc['lang'] ?? '' ) ) ) );
		if ( array() === $rows ) {
			\WP_CLI::success( 'No verdict matches.' );
			return;
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $rows, array_keys( $rows[0] ) );
	}

	/**
	 * Publish a post or a term only in one language: it exists only there and is written in it.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The post id (or the term id, with --term).
	 *
	 * --lang=<code>
	 * : One of the site's enabled languages other than the default.
	 *
	 * [--term]
	 * : The id is a term's.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua language only 812 --lang=en
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function only( array $args, array $assoc ): void {
		[ $kind, $id ] = $this->target( $args, $assoc, 'publish content only in one language' );
		if ( null === $this->languages || null === $this->registry ) {
			\WP_CLI::error( 'The plugin did not expose its content languages — is the engine booted here?' );
		}
		$lang        = Registry::sanitizeCode( (string) ( $assoc['lang'] ?? '' ) );
		$raw_default = $this->registry->default()['code'] ?? '';
		$default     = is_scalar( $raw_default ) ? (string) $raw_default : '';
		if ( '' === $lang || ! $this->registry->isEnabled( $lang ) || $lang === $default ) {
			\WP_CLI::error( sprintf( '"%s" is not one of this site\'s enabled languages other than the default.', $lang ) );
		}
		$this->languages->save( $kind, $id, array( $lang ) );
		$this->languages->saveWrittenIn( $kind, $id, $lang );
		\WP_CLI::success( sprintf( '%s %d now exists only in %s and is written in it.', PostAbsent::TERM === $kind ? 'Term' : 'Post', $id, $lang ) );
	}

	/**
	 * Say a post or a term is in the default language: its stored verdict is dismissed.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The post id (or the term id, with --term).
	 *
	 * [--term]
	 * : The id is a term's.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua language dismiss 812
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function dismiss( array $args, array $assoc ): void {
		[ $kind, $id ] = $this->target( $args, $assoc, 'dismiss a language verdict' );
		$row = null !== $this->verdicts ? $this->verdicts->get( $kind, $id ) : null;
		if ( null === $row || '' === $row['detected'] || '' === $row['fingerprint'] ) {
			\WP_CLI::error( sprintf( 'No stored verdict for %s %d. Judge it first: wp zero-lingua language scan.', PostAbsent::TERM === $kind ? 'term' : 'post', $id ) );
		}
		Judge::dismiss( $kind, $id, $row['fingerprint'], $row['detected'] );
		\WP_CLI::success( sprintf( 'Dismissed: %s %d is not said to be in %s until its text changes.', PostAbsent::TERM === $kind ? 'term' : 'post', $id, $row['detected'] ) );
	}

	/**
	 * The object a one-object verb names, and the capability core's own screen asks for it.
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 * @return array{0:string,1:int}
	 */
	private function target( array $args, array $assoc, string $verb ): array {
		$kind = isset( $assoc['term'] ) ? PostAbsent::TERM : PostAbsent::POST;
		$id   = (int) ( $args[0] ?? 0 );
		if ( $id <= 0 ) {
			\WP_CLI::error( 'Give the id of a post (or of a term, with --term).' );
		}
		$refusal = Commands::capRefusal( PostAbsent::TERM === $kind ? 'edit_term' : 'edit_post', $verb, $id );
		if ( null !== $refusal ) {
			\WP_CLI::error( $refusal );
		}
		return array( $kind, $id );
	}

	/**
	 * What `--type` names: one post type, one taxonomy, or everything.
	 *
	 * @return array<string,list<string>|null> kind => the only types to walk (null = every translated one)
	 */
	private static function kinds( string $type ): array {
		if ( '' === $type ) {
			return array(
				PostAbsent::POST => null,
				PostAbsent::TERM => null,
			);
		}
		return function_exists( 'taxonomy_exists' ) && taxonomy_exists( $type )
			? array( PostAbsent::TERM => array( $type ) )
			: array( PostAbsent::POST => array( $type ) );
	}

	/** @return list<string> */
	public static function levels( string $raw ): array {
		$all = array( Detector::NONE, Detector::POSSIBLE, Detector::PROBABLE, Detector::HIGH );
		$out = array();
		foreach ( explode( ',', strtolower( $raw ) ) as $level ) {
			$level = trim( $level );
			if ( 'all' === $level ) {
				return $all;
			}
			if ( ! in_array( $level, $all, true ) ) {
				return array();
			}
			$out[] = $level;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,string>
	 */
	private static function rowCells( array $row ): array {
		$kind      = is_scalar( $row['kind'] ?? null ) ? (string) $row['kind'] : '';
		$id        = is_numeric( $row['object_id'] ?? null ) ? (int) $row['object_id'] : 0;
		$name      = PostAbsent::TERM === $kind ? ( function_exists( 'get_term_field' ) ? get_term_field( 'name', $id ) : '' ) : ( function_exists( 'get_post_field' ) ? get_post_field( 'post_title', $id ) : '' );
		$site_lang = is_scalar( $row['site_lang'] ?? null ) ? (string) $row['site_lang'] : '';
		return array(
			'kind'     => PostAbsent::TERM === $kind ? 'term' : 'post',
			'id'       => (string) $id,
			'name'     => mb_substr( is_string( $name ) ? $name : '', 0, 40 ),
			'detected' => is_scalar( $row['detected'] ?? null ) ? (string) $row['detected'] : '',
			'site'     => '' === $site_lang ? '—' : $site_lang,
			'level'    => is_scalar( $row['level'] ?? null ) ? (string) $row['level'] : '',
			'margin'   => is_scalar( $row['margin'] ?? null ) ? (string) $row['margin'] : '',
			'letters'  => is_scalar( $row['letters'] ?? null ) ? (string) $row['letters'] : '',
			'mixed'    => ! empty( $row['mixed'] ) ? 'yes' : '',
			'engines'  => implode( '+', (array) $row['engines'] ),
		);
	}

	/** @param array<string,float> $scores */
	private static function profileCell( array $scores ): string {
		$cells = array();
		foreach ( array_slice( $scores, 0, 3, true ) as $lang => $score ) {
			$cells[] = $lang . ' ' . number_format( $score, 2 );
		}
		return implode( ', ', $cells );
	}
}
