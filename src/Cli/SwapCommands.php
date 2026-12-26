<?php
/**
 * `wp zero-lingua language swap` and `swap-undo`: the role swap from a shell
 * (docs/LANGUAGE-DETECT-DESIGN.md §3).
 *
 * Registered beside Cli\LanguageCommands rather than inside it, so the two classes stay apart. `swap`
 * builds the plan (Detect\SwapPlan) and applies it (Detect\RoleSwap); both ask `manage_options`.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Cli;

use ZeroLingua\Detect\RoleSwap;
use ZeroLingua\Detect\SwapPlan;

final class SwapCommands {

	public function __construct(
		private readonly SwapPlan $plans,
		private readonly RoleSwap $swap
	) {}

	public static function register( SwapPlan $plans, RoleSwap $swap ): void {
		if ( ! defined( 'WP_CLI' ) || ! \WP_CLI ) {
			return;
		}
		$commands = new self( $plans, $swap );
		// A method callable, so WP-CLI builds each command's synopsis from ITS docblock below;
		// the stub types the argument narrower than WP-CLI documents it (`callable`).
		/** @phpstan-ignore argument.type */
		\WP_CLI::add_command( 'zero-lingua language swap', array( $commands, 'swap' ) );
		/** @phpstan-ignore argument.type */
		\WP_CLI::add_command( 'zero-lingua language swap-undo', array( $commands, 'undo' ) );
	}

	/**
	 * Swap roles: a post or a term written in another language becomes the default language's,
	 * and its text becomes that language's translation.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The post, or the term with --kind=t.
	 *
	 * --from=<lang>
	 * : The language it is written in now.
	 *
	 * [--kind=<kind>]
	 * : `p` for a post (the default) or `t` for a term.
	 *
	 * [--texts=<file>]
	 * : A JSON object: the text in --from (or its hash) → the text in the default language.
	 * Keep the ⟦n⟧ tokens and the marks of the text in --from.
	 *
	 * [--dry-run]
	 * : Print the plan and keep it as the post's proposal; write nothing else.
	 *
	 * [--yes]
	 * : Do not ask.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zero-lingua language swap 812 --from=en --dry-run --user=1
	 *     wp zero-lingua language swap 812 --from=en --texts=texts.json --yes --user=1
	 *     wp zero-lingua language swap 44 --kind=t --from=en --dry-run --user=1
	 *
	 * @param list<string>          $args
	 * @param array<string,string> $assoc
	 */
	public function swap( array $args, array $assoc ): void {
		$refusal = Commands::capRefusal( 'manage_options', 'swap the language an object is written in' );
		if ( null !== $refusal ) {
			\WP_CLI::error( $refusal );
		}
		$texts = array();
		if ( isset( $assoc['texts'] ) ) {
			$file = (string) $assoc['texts'];
			if ( ! is_readable( $file ) ) {
				\WP_CLI::error( sprintf( 'Cannot read %s.', $file ) );
			}
			$texts = self::texts( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file the operator named
			if ( null === $texts ) {
				\WP_CLI::error( sprintf( '%s is not a JSON object of texts.', $file ) );
			}
		}
		$kind = SwapPlan::KIND_TERM === (string) ( $assoc['kind'] ?? SwapPlan::KIND_POST ) ? SwapPlan::KIND_TERM : SwapPlan::KIND_POST;
		$noun = SwapPlan::KIND_TERM === $kind ? 'Term' : 'Post';
		$plan = $this->plans->build( $kind, (int) ( $args[0] ?? 0 ), (string) ( $assoc['from'] ?? '' ), $texts );
		if ( '' !== $plan['refused'] ) {
			\WP_CLI::error( 'Refused: ' . $plan['refused'] . '.' );
		}
		\WP_CLI\Utils\format_items( 'table', self::rows( $plan ), array( 'surface', 'hash', 'from', 'to', 'by' ) );
		foreach ( self::sharedLines( (array) ( $plan['shared'] ?? array() ) ) as $line ) {
			\WP_CLI::log( $line );
		}
		SwapPlan::store( $plan );
		if ( isset( $assoc['dry-run'] ) ) {
			\WP_CLI::success( sprintf( 'Dry run: nothing written. %d of %d text(s) have a %s text; the plan is kept as the %s\'s proposal.', count( $plan['units'] ) - $plan['missing'], count( $plan['units'] ), $plan['to'], strtolower( $noun ) ) );
			return;
		}
		if ( ! $plan['complete'] ) {
			\WP_CLI::error( sprintf( '%d text(s) have no %s text yet. Write them in --texts (the text in %s → the text in %s) and run again.', $plan['missing'], $plan['to'], $plan['from'], $plan['to'] ) );
		}
		if ( ! isset( $assoc['yes'] ) ) {
			Commands::confirm( sprintf( '%s %d becomes %s and its %s text its %s translation. Go on?', $noun, $plan['id'], $plan['to'], $plan['from'], $plan['from'] ) );
		}
		$result = $this->swap->apply( $plan );
		if ( ! $result['ok'] ) {
			\WP_CLI::error( 'Refused: ' . $result['why'] . '.' );
		}
		\WP_CLI::success( sprintf( 'Swapped %d text(s): %d translation(s) copied, %d set aside. Run %s; undo with: wp zero-lingua language swap-undo --run=%s --yes', $result['units'], $result['copied'], $result['set_aside'], $result['run'], $result['run'] ) );
	}

	/**
	 * Undo a role swap while the object is still what the swap left.
	 *
	 * ## OPTIONS
	 *
	 * --run=<id>
	 * : The run `swap` printed.
	 *
	 * [--yes]
	 * : Do not ask.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zero-lingua language swap-undo --run=0a1b2c3d4e5f --yes --user=1
	 *
	 * @param list<string>          $args
	 * @param array<string,string> $assoc
	 */
	public function undo( array $args, array $assoc ): void {
		$refusal = Commands::capRefusal( 'manage_options', 'undo a role swap' );
		if ( null !== $refusal ) {
			\WP_CLI::error( $refusal );
		}
		$run = strtolower( (string) ( $assoc['run'] ?? '' ) );
		if ( 1 !== preg_match( '/^[a-f0-9]{12}$/', $run ) ) {
			\WP_CLI::error( '--run takes the 12-character run id that swap printed.' );
		}
		if ( ! isset( $assoc['yes'] ) ) {
			Commands::confirm( sprintf( 'Put back everything run %s wrote?', $run ) );
		}
		$result = $this->swap->undo( $run );
		if ( ! $result['ok'] ) {
			\WP_CLI::error( 'Refused: ' . $result['why'] . '.' );
		}
		\WP_CLI::success( sprintf( 'Run %s undone on %s %d: %d value(s) put back.', $run, SwapPlan::KIND_TERM === $result['kind'] ? 'term' : 'post', $result['id'], $result['restored'] ) );
	}

	/**
	 * `--texts`, read: a JSON object of strings, or null. Pure.
	 *
	 * @return array<string,string>|null
	 */
	public static function texts( string $json ): ?array {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || ( array() !== $data && array_is_list( $data ) ) ) {
			return null;
		}
		$out = array();
		foreach ( $data as $key => $value ) {
			if ( ! is_string( $value ) ) {
				return null;
			}
			$out[ (string) $key ] = $value;
		}
		return $out;
	}

	/**
	 * The plan as table rows, surface by surface. Pure.
	 *
	 * @param array<string,mixed> $plan
	 * @return list<array{surface:string,hash:string,from:string,to:string,by:string}>
	 */
	public static function rows( array $plan ): array {
		$rows  = array();
		$units = is_array( $plan['units'] ?? null ) ? $plan['units'] : array();
		foreach ( is_array( $plan['surfaces'] ?? null ) ? $plan['surfaces'] : array() as $surface => $hashes ) {
			foreach ( is_array( $hashes ) ? $hashes : array() as $hash ) {
				$hash_str = is_scalar( $hash ) ? (string) $hash : '';
				$unit     = is_array( $units[ $hash_str ] ?? null ) ? $units[ $hash_str ] : array();
				$text     = is_scalar( $unit['text'] ?? null ) ? (string) $unit['text'] : '';
				$why      = is_scalar( $unit['why'] ?? null ) ? (string) $unit['why'] : '';
				$by       = is_scalar( $unit['by'] ?? null ) ? (string) $unit['by'] : '';
				$rows[]   = array(
					'surface' => (string) $surface,
					'hash'    => substr( $hash_str, 0, 8 ),
					'from'    => self::cut( $text ),
					'to'      => ! empty( $unit['url'] ) ? '(a link: kept)' : ( is_string( $unit['proposal'] ?? null ) ? self::cut( $unit['proposal'] ) : '— ' . $why ),
					'by'      => $by,
				);
			}
		}
		return $rows;
	}

	private static function cut( string $text ): string {
		$flat = (string) preg_replace( '/\s+/u', ' ', $text );
		return mb_strlen( $flat ) > 60 ? mb_substr( $flat, 0, 59 ) . '…' : $flat;
	}

	/**
	 * What the page shows and the swap leaves alone, one line each — never silence. Pure.
	 *
	 * @param array<int,mixed> $shared SwapPlan's `shared`
	 * @return list<string>
	 */
	public static function sharedLines( array $shared ): array {
		$out = array();
		foreach ( $shared as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$id = (string) ( $item['id'] ?? '' );
			if ( 'template' === ( $item['kind'] ?? '' ) ) {
				$out[] = sprintf( 'Not switched with it: Bricks template %s («%s») is shown here — swap template %s on its own.', $id, (string) ( $item['title'] ?? '' ), $id );
				continue;
			}
			$level = (string) ( $item['level'] ?? 'none' );
			$texts = array_map( static fn( $t ): string => '«' . mb_substr( (string) $t, 0, 60 ) . '»', array_slice( (array) ( $item['texts'] ?? array() ), 0, 3 ) );
			$out[] = sprintf(
				'Not switched with it: Bricks component %s %s — on %d published page(s), language %s. Its text is the component\'s, served by its own translations.',
				$id,
				implode( ' · ', $texts ),
				(int) ( $item['pages'] ?? 0 ),
				'none' === $level ? 'unknown (too little text to tell)' : (string) ( $item['language'] ?? '' ) . ' (' . $level . ')'
			);
		}
		return $out;
	}
}
