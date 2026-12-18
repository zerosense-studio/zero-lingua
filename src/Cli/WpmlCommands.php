<?php
/**
 * `wp zero-lingua wpml bridge …` — the WPML API bridge, from a shell.
 *
 * The migration verbs (plan, import, undo, status, unreviewed, identical, routes, confirm) live in
 * Wpml\Commands, which Core\Plugin adds to this same command.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Cli;

use ZeroLingua\Core\Persisted;

/**
 * The WPML API bridge (Wpml\Commands adds the migration verbs here).
 */
final class WpmlCommands {

	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! \WP_CLI ) {
			return;
		}
		\WP_CLI::add_command( 'zero-lingua wpml', new self() );
	}

	/**
	 * The WPML API bridge: switch it on or off, or find the code that needs it.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : on, off or scan.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zero-lingua wpml bridge scan --user=1
	 *     wp zero-lingua wpml bridge on --user=1
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $assoc
	 */
	public function bridge( array $args, array $assoc ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			\WP_CLI::error( 'The bridge changes what the whole site answers: run it as an administrator (--user=<id|login>).' );
		}
		$action = (string) ( $args[0] ?? '' );
		if ( 'on' === $action || 'off' === $action ) {
			update_option( Persisted::WPML_BRIDGE, 'on' === $action ? 1 : 0, true );
			\WP_CLI::success( 'on' === $action ? 'The WPML API bridge answers from the next request (never while WPML itself is active).' : 'The WPML API bridge is off.' );
			return;
		}
		if ( 'scan' !== $action ) {
			\WP_CLI::error( 'Say on, off or scan.' );
		}
		$found = \ZeroLingua\Compat\BridgeScan::scan( \ZeroLingua\Compat\BridgeScan::activeCodeDirs(), \ZeroLingua\Compat\BridgeScan::stored() );
		\WP_CLI::log( (string) wp_json_encode( $found, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}
}
