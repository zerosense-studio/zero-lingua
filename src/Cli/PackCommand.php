<?php
/**
 * `wp zero-lingua pack export|import`: CLI twin of Agency Style & Memory Packs (`.zl-pack.json`).
 * Requires `--user` (`manage_options`), matching `AGENTS.md` § Seguridad y API pública.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Cli;

use ZeroLingua\AI\AiSettings;
use ZeroLingua\AI\Glossary;
use ZeroLingua\IO\StylePack;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Hasher;

final class PackCommand {

	public function __construct( private readonly StylePack $pack ) {}

	public static function register( AiSettings $ai_settings, Registry $registry, Glossary $glossary, TranslationMemory $tm, Hasher $hasher ): void {
		if ( ! defined( 'WP_CLI' ) || ! \WP_CLI ) {
			return;
		}
		\WP_CLI::add_command( 'zero-lingua pack', new self( new StylePack( $ai_settings, $registry, $glossary, $tm, $hasher ) ) );
	}

	/**
	 * Export an agency style & shared-memory pack (`.zl-pack.json`).
	 *
	 * ## OPTIONS
	 *
	 * [--file=<path>]
	 * : Write JSON output to a file instead of stdout (`-` or `php://stdout` writes to stdout).
	 *
	 * [--force]
	 * : Overwrite an existing output file.
	 *
	 * [--no-shared]
	 * : Export only Brand Profile and Glossary without shared human translations.
	 *
	 * @subcommand export
	 * @param string[]             $args
	 * @param array<string,mixed>  $assoc_args
	 */
	public function export( array $args, array $assoc_args ): void {
		$this->requireAdmin();
		$include_shared = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'shared', true );
		$json           = (string) wp_json_encode( $this->pack->export( array( 'includeShared' => $include_shared ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$file           = trim( (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'file', '' ) );
		if ( '' === $file || '-' === $file || 'php://stdout' === $file ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI JSON stdout.
			echo $json . "\n";
			return;
		}
		$dir = dirname( $file );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- CLI local path check.
		if ( is_dir( $file ) || ! is_dir( $dir ) || ! is_writable( $dir ) ) {
			\WP_CLI::error( "Output directory is missing or not writable for {$file}." );
		}
		if ( file_exists( $file ) && ! (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false ) ) {
			\WP_CLI::error( "Refusing to overwrite existing file without --force: {$file}" );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI file output.
		if ( false === file_put_contents( $file, $json . "\n" ) ) {
			\WP_CLI::error( "Could not write pack to {$file}." );
		}
		\WP_CLI::success( "Exported style pack to {$file}." );
	}

	/**
	 * Import an agency style & shared-memory pack (`.zl-pack.json`).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to the `.zl-pack.json` file.
	 *
	 * [--dry-run]
	 * : Validate and preview counts without writing changes.
	 *
	 * [--overwrite]
	 * : Overwrite existing glossary pairs and unlocked translations.
	 *
	 * @subcommand import
	 * @param string[]             $args
	 * @param array<string,mixed>  $assoc_args
	 */
	public function import( array $args, array $assoc_args ): void {
		$this->requireAdmin();
		$file = (string) ( $args[0] ?? '' );
		if ( '' === $file || is_dir( $file ) || ! is_readable( $file ) ) {
			\WP_CLI::error( "Pack file is missing or unreadable: {$file}" );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI local file read.
		$decoded = json_decode( (string) file_get_contents( $file ), true );
		if ( ! is_array( $decoded ) ) {
			\WP_CLI::error( 'Invalid JSON in style pack file.' );
		}
		$dry_run   = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$overwrite = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'overwrite', false );
		$res       = $this->pack->import( $decoded, $dry_run, $overwrite );
		if ( empty( $res['ok'] ) ) {
			$msg = $res['message'] ?? $res['error'] ?? 'Import refused.';
			\WP_CLI::error( is_scalar( $msg ) ? (string) $msg : 'Import refused.' );
		}
		\WP_CLI::success( ( $dry_run ? 'Dry run passed: ' : 'Imported style pack: ' ) . (string) wp_json_encode( $res ) );
	}

	private function requireAdmin(): void {
		if ( 0 === get_current_user_id() || ! current_user_can( 'manage_options' ) ) {
			\WP_CLI::error( 'Pass --user=<admin> with manage_options capability.' );
		}
	}
}
