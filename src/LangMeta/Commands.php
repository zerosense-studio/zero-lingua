<?php
/**
 * `wp zero-lingua lang-meta list|check`: inspect per-language non-text field values and detect
 * or clean broken attachment/post references. Requires `--user` like every CLI command.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\LangMeta;

use ZeroLingua\Cli\Commands as CoreCommands;
use ZeroLingua\Lang\Registry;

/**
 * Inspect per-language non-text field values and check for broken references.
 */
final class Commands {

	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! \WP_CLI ) {
			return;
		}
		\WP_CLI::add_command( 'zero-lingua lang-meta', new self() );
	}

	/**
	 * List per-language non-text field values stored in `_zl_by_lang`.
	 *
	 * ## OPTIONS
	 *
	 * [--post=<id>]
	 * : Only this post.
	 *
	 * [--key=<key>]
	 * : Only this field key.
	 *
	 * [--lang=<code>]
	 * : Only this language.
	 *
	 * [--broken]
	 * : Only missing or trashed references.
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua lang-meta list
	 *     wp --user=1 zero-lingua lang-meta list --post=42 --format=json
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args
	 * @param array<string,mixed>  $assoc
	 */
	public function list_( array $args, array $assoc ): void {
		$post_id = is_numeric( $assoc['post'] ?? null ) ? (int) $assoc['post'] : 0;
		$this->requireRead( $post_id, 'list per-language field values' );
		$key    = trim( is_scalar( $assoc['key'] ?? null ) ? (string) $assoc['key'] : '' );
		$lang   = Registry::sanitizeCode( is_scalar( $assoc['lang'] ?? null ) ? (string) $assoc['lang'] : '' );
		$broken = ! empty( $assoc['broken'] );
		$format = is_scalar( $assoc['format'] ?? null ) ? (string) $assoc['format'] : 'table';

		$res  = Integrity::scan( null, false, $post_id > 0 ? $post_id : null );
		$rows = self::filterRows( $res['rows'], $key, $lang, $broken );
		if ( array() === $rows ) {
			\WP_CLI::success( $broken ? 'No broken per-language references found.' : 'No per-language field values match.' );
			return;
		}
		if ( 'json' === $format ) {
			\WP_CLI::log( (string) wp_json_encode( $rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		\WP_CLI\Utils\format_items( 'csv' === $format ? 'csv' : 'table', $rows, array( 'post_id', 'title', 'key', 'type', 'type_source', 'lang', 'value', 'target', 'status' ) );
	}

	/**
	 * Check per-language references for deleted or trashed attachments/posts.
	 *
	 * Exits 0 when every reference is valid, 1 when any reference is missing or in the Trash.
	 * With `--fix`, cleans missing references (never Trash), purges caches and records the notice.
	 *
	 * ## OPTIONS
	 *
	 * [--post=<id>]
	 * : Only this post.
	 *
	 * [--fix]
	 * : Remove missing references from `_zl_by_lang` (requires manage_options). Trash is left alone.
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=1 zero-lingua lang-meta check
	 *     wp --user=1 zero-lingua lang-meta check --fix
	 *
	 * @param string[]             $args
	 * @param array<string,mixed>  $assoc
	 */
	public function check( array $args, array $assoc ): void {
		$post_id = is_numeric( $assoc['post'] ?? null ) ? (int) $assoc['post'] : 0;
		$fix     = ! empty( $assoc['fix'] );
		if ( $fix ) {
			$refusal = CoreCommands::capRefusal( 'manage_options', 'clean broken per-language references' );
			if ( null !== $refusal ) {
				\WP_CLI::error( $refusal );
			}
		} else {
			$this->requireRead( $post_id, 'check per-language references' );
		}
		$format = is_scalar( $assoc['format'] ?? null ) ? (string) $assoc['format'] : 'table';
		$res    = Integrity::scan( null, $fix, $post_id > 0 ? $post_id : null );
		$bad    = self::filterRows( $res['rows'], '', '', true );

		if ( $fix ) {
			if ( $res['cleaned'] > 0 ) {
				\WP_CLI::success( sprintf( 'Cleaned %d missing reference(s) across %d post(s) and purged page cache.', $res['cleaned'], count( $res['affected'] ) ) );
			} else {
				\WP_CLI::success( 'No missing references to clean.' );
			}
			$trashed = array_values( array_filter( $bad, static fn( array $r ): bool => 'trash' === $r['status'] ) );
			if ( array() !== $trashed ) {
				\WP_CLI::warning( sprintf( '%d reference(s) point to items in the Trash and were left alone.', count( $trashed ) ) );
			}
			return;
		}

		if ( array() === $bad ) {
			\WP_CLI::success( 'All per-language references are valid.' );
			return;
		}
		if ( 'json' === $format ) {
			\WP_CLI::log( (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		} else {
			\WP_CLI\Utils\format_items( 'csv' === $format ? 'csv' : 'table', $bad, array( 'post_id', 'title', 'key', 'type', 'lang', 'value', 'target', 'status' ) );
		}
		\WP_CLI::error( sprintf( '%d broken per-language reference(s) found.', count( $bad ) ) );
	}

	/**
	 * Filter scan rows by key, language, broken state and current user's edit access.
	 *
	 * @param list<array{post_id:int,title:string,key:string,label:string,type:string,type_source:string,lang:string,value:string,target:string,status:string}> $rows
	 * @return list<array{post_id:int,title:string,key:string,label:string,type:string,type_source:string,lang:string,value:string,target:string,status:string}>
	 */
	public static function filterRows( array $rows, string $key, string $lang, bool $broken ): array {
		$all = current_user_can( 'manage_options' );
		return array_values(
			array_filter(
				$rows,
				static fn( array $r ): bool => ( '' === $key || $key === $r['key'] )
					&& ( '' === $lang || $lang === $r['lang'] )
					&& ( ! $broken || 'missing' === $r['status'] || 'trash' === $r['status'] )
					&& ( $all || current_user_can( 'edit_post', $r['post_id'] ) )
			)
		);
	}

	private function requireRead( int $post_id, string $verb ): void {
		$refusal = CoreCommands::capRefusal( 'edit_posts', $verb );
		if ( null !== $refusal ) {
			\WP_CLI::error( $refusal );
		}
		if ( $post_id > 0 && ( ! CoreCommands::editable( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) ) {
			\WP_CLI::error( sprintf( 'Cannot read post %d.', $post_id ) );
		}
	}
}
