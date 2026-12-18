<?php
/**
 * The MCP tools as WordPress Abilities (6.9+), built only where the API exists. Eleven of the twelve: all
 * except keep_original, which stays with a person.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Abilities;

use ZeroLingua\AI\AiSettings;
use ZeroLingua\License\License;
use ZeroLingua\Security\Authz;

final class Abilities {

	public const CATEGORY = 'zero-lingua';

	private const DESCRIPTION = 'Read what is left to translate on this site, translate it directly, read or adjust its writing style, and optionally approve drafts within your publishing permissions. «Keep original» stays with a person.';

	private static ?License $license = null;

	public static function register( ?License $license = null ): void {
		self::$license = $license ?? new License();
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'category' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'abilities' ) );
		add_filter( 'wp_get_abilities_item_include', array( self::class, 'shown' ), 10, 2 );
		add_action( 'mcp_adapter_init', array( self::class, 'mcpAdapterServer' ) );
	}

	/**
	 * May the current user run this tool? One answer for every door (Abilities, Remote MCP): the
	 * licence first (L27155), then the tool's `cap` in tools.json. Unknown tool or cap: no.
	 */
	public static function allowed( string $tool_name, ?License $license = null ): bool {
		$license = $license ?? self::$license;
		if ( null === $license || ! $license->unlocked() ) {
			return false;
		}
		$cap = array_column( self::tools(), 'cap', 'name' )[ $tool_name ] ?? '';
		return match ( $cap ) {
			'configure' => current_user_can( 'manage_options' ),
			'approve'   => Authz::canApprove(),
			'ai'        => Authz::canAi() && ( new AiSettings() )->hasKey(),
			'translate' => Authz::translator(),
			default     => false,
		};
	}

	/**
	 * A listing (7.1+: /wp-abilities/v1, the MCP Adapter) shows ours only to who may run them.
	 *
	 * @param mixed       $include
	 * @param \WP_Ability $ability
	 */
	public static function shown( $include, $ability ): bool {
		return (bool) $include && ( ! str_starts_with( $ability->get_name(), self::CATEGORY . '/' ) || true === $ability->check_permissions() );
	}

	public static function category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => 'Zerø Lingua',
				// English, like the tool descriptions: an agent reads it.
				'description' => self::DESCRIPTION,
			)
		);
	}

	public static function abilities(): void {
		foreach ( self::tools() as $tool ) {
			$args = array(
				'label'               => $tool['title'],
				'description'         => $tool['description'],
				'category'            => self::CATEGORY,
				'execute_callback'    => static fn( $input = null ) => self::run( $tool, is_array( $input ) ? $input : array() ),
				'permission_callback' => static fn(): bool => self::allowed( $tool['name'] ),
				'meta'                => array(
					'annotations'  => $tool['annotations'],
					'public'       => true,
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
				),
			);
			if ( isset( $tool['input'] ) ) {
				$args['input_schema'] = $tool['input'];
			}
			if ( isset( $tool['output'] ) ) {
				$args['output_schema'] = $tool['output'];
			}
			wp_register_ability( self::abilityName( $tool['name'] ), $args );
		}
	}

	/**
	 * Optional dedicated server for `wordpress/mcp-adapter` (exposes the 11 abilities directly,
	 * skipping the default server's 3 meta-tools). Soft-coupled so sites without it pay nothing.
	 *
	 * @param mixed $adapter
	 */
	public static function mcpAdapterServer( $adapter ): void {
		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' ) ) {
			return;
		}
		if ( null === self::$license || ! self::$license->knownUnlocked() ) {
			return;
		}
		$transport     = 'WP\\MCP\\Transport\\HttpTransport';
		$error_handler = 'WP\\MCP\\Infrastructure\\ErrorHandling\\ErrorLogMcpErrorHandler';
		$observability = 'WP\\MCP\\Infrastructure\\Observability\\NullMcpObservabilityHandler';
		$tools         = array_map( static fn( array $tool ): string => self::abilityName( $tool['name'] ), self::tools() );
		try {
			$adapter->create_server(
				self::CATEGORY,
				'mcp',
				self::CATEGORY,
				'Zerø Lingua',
				self::DESCRIPTION,
				defined( 'ZERO_LINGUA_VERSION' ) ? (string) constant( 'ZERO_LINGUA_VERSION' ) : '0.0.0',
				class_exists( $transport ) ? array( $transport ) : array(),
				class_exists( $error_handler ) ? $error_handler : null,
				class_exists( $observability ) ? $observability : null,
				$tools,
				array(),
				array(),
				static fn(): bool => self::allowed( 'site_status' ) && true === \ZeroLingua\Security\RateLimit::check( 'mcp' )
			);
		} catch ( \Throwable $e ) {
			unset( $e ); // Never break a site on an optional third-party adapter mismatch.
		}
	}

	/** @return lowercase-string&non-falsy-string */
	private static function abilityName( string $tool_name ): string {
		return self::CATEGORY . '/' . strtolower( str_replace( '_', '-', $tool_name ) );
	}

	/**
	 * One ability, one internal request to its /mcp/* route as the current user.
	 *
	 * @param array{method:string,route:string,input?:array<string,mixed>} $tool
	 * @param array<string,mixed>                                          $input
	 * @return mixed|\WP_Error the route's body, or its error (code, message and status kept)
	 */
	public static function run( array $tool, array $input ) {
		// Only the keys tools.json declares: never trust that validation ran (7.1 lets a plugin relax it).
		$declared = self::declared( $input, $tool['input'] ?? array( 'properties' => array() ) );
		$params   = is_array( $declared ) ? $declared : array();
		$request  = new \WP_REST_Request( $tool['method'], '/zero-lingua/v1/mcp/' . $tool['route'] );
		if ( 'GET' === $tool['method'] ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		\ZeroLingua\Security\RateLimit::forget( 'write' ); // each run is a request: counted, while keeping an outer 'mcp' verdict
		\ZeroLingua\Security\RateLimit::forget( 'ai' );
		\ZeroLingua\Security\RateLimit::forget( 'settings' );
		$response = rest_do_request( $request );
		return $response->is_error() ? $response->as_error() : $response->get_data();
	}

	/**
	 * @param mixed               $value
	 * @param array<string,mixed> $schema
	 * @return mixed $value with only the keys its schema declares, at every depth
	 */
	private static function declared( $value, array $schema ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$extra = $schema['additionalProperties'] ?? false; // a record or an open level declares its other keys too
		$props = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : null;
		if ( null !== $props || false !== $extra ) {
			foreach ( $value as $key => $one ) {
				$prop = null !== $props && isset( $props[ $key ] ) ? $props[ $key ] : null;
				if ( null !== $prop || is_array( $extra ) ) {
					$value[ $key ] = self::declared( $one, self::schemaMap( null !== $prop ? $prop : $extra ) );
				} elseif ( true !== $extra ) {
					unset( $value[ $key ] );
				}
			}
		} elseif ( isset( $schema['items'] ) ) {
			$items = self::schemaMap( $schema['items'] );
			$value = array_map( static fn( $one ) => self::declared( $one, $items ), $value );
		}
		return $value;
	}

	/**
	 * @param mixed $raw
	 * @return array<string,mixed>
	 */
	private static function schemaMap( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $k => $v ) {
			if ( is_string( $k ) ) {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}

	/** @return list<array{name:string,title:string,description:string,method:string,route:string,cap:string,scope:string,input?:array<string,mixed>,output?:array<string,mixed>,annotations:array<string,bool>}> */
	public static function tools(): array {
		static $tools = null;
		return $tools ??= (array) json_decode( (string) file_get_contents( __DIR__ . '/tools.json' ), true );
	}
}
