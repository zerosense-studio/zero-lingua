<?php
/**
 * The answers a page's scripts ask for (admin-ajax, `wc-ajax`, REST), in the page's language: only the fields
 * LiveTexts::fieldsOf() names, the rest byte for byte. It serves; it never collects.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Live;

use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Lang\Context;
use ZeroLingua\Seam\HtmlSeam;

final class Answers {

	private const MAX_BYTES = 1048576;

	/** A header that says these bytes are counted, signed, packed, streamed or a file. */
	private const SEALED = '/^(?:content-length|content-encoding|content-disposition|digest|signature|etag|x-[\w-]*signature|content-type:\s*+(?!text\/html|application\/json|text\/plain))/i';

	private bool $whole = true;

	private ?HtmlSeam $built = null;

	/** @var array<string,int> the fields of the answer going out */
	private array $fields = array();

	private string $key = '';

	/** @param \Closure():HtmlSeam $seam Built only when a field has to be served. */
	public function __construct( private readonly Context $context, private readonly \Closure $seam ) {}

	public function register(): void {
		if ( ! SiteOptions::liveAnswers() ) {
			return;
		}
		add_action( 'init', array( $this, 'start' ), 0 );
		add_filter( 'rest_pre_echo_response', array( $this, 'rest' ), 20, 3 ); // after ServedLinks
	}

	/** `ajax:<action>` or `wc:<endpoint>`, or '' when this request is neither. */
	private static function asked(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- which answer, matched against names; nothing is written.
		$shop = $_GET['wc-ajax'] ?? ''; // first: WooCommerce says DOING_AJAX for these too
		$name = $_REQUEST['action'] ?? '';
		// phpcs:enable
		if ( is_string( $shop ) && '' !== $shop ) {
			return 'wc:' . $shop;
		}
		return wp_doing_ajax() && is_string( $name ) && '' !== $name ? 'ajax:' . $name : '';
	}

	public function start(): void {
		$this->key    = $this->context->translating() ? self::asked() : '';
		$this->fields = '' === $this->key ? array() : LiveTexts::fieldsOf( $this->key );
		if ( array() !== $this->fields ) {
			ob_start( array( $this, 'filter' ) );
		}
	}

	private static function sealed(): bool {
		return array() !== preg_grep( self::SEALED, headers_list() );
	}

	/** The buffer callback. An answer sent in parts, sealed or too long goes out as it came. */
	public function filter( string $body, int $phase ): string {
		$this->whole = $this->whole && 0 !== ( $phase & PHP_OUTPUT_HANDLER_FINAL );
		if ( ! $this->whole || strlen( $body ) > self::MAX_BYTES || '' === trim( $body ) || self::sealed() ) {
			return $body;
		}
		try {
			$first = ltrim( $body )[0];
			return in_array( $first, array( '{', '[', '"' ), true ) ? $this->json( $body ) : ( LiveTexts::covers( $this->fields, 'html' ) ? $this->html( $body ) : $body );
		} catch ( \Throwable $e ) {
			LiveTexts::failed( $this->key, $e->getMessage() );
			return $body;
		}
	}

	/**
	 * @param mixed $result
	 * @param mixed $server
	 * @param mixed $request
	 * @return mixed
	 */
	public function rest( $result, $server = null, $request = null ) {
		unset( $server );
		if ( ! $request instanceof \WP_REST_Request || ! $this->context->translating() || self::sealed() || 'edit' === $request->get_param( 'context' ) || str_starts_with( ltrim( $request->get_route(), '/' ), 'zero-lingua/' ) ) {
			return $result;
		}
		$this->key    = 'rest:' . preg_replace( '#/\d+(?=/|$)#', '/*', $request->get_route() );
		$this->fields = LiveTexts::fieldsOf( $this->key );
		if ( array() === $this->fields ) {
			return $result;
		}
		try {
			$this->walk( $result, '' );
		} catch ( \Throwable $e ) {
			LiveTexts::failed( $this->key, $e->getMessage() );
		}
		return $result;
	}

	/** @param mixed $node */
	private function walk( &$node, string $path, int $depth = 0 ): void {
		if ( is_string( $node ) ) {
			$node = LiveTexts::covers( $this->fields, '' === $path ? 'html' : $path ) ? $this->html( $node ) : $node;
		} elseif ( $depth < 32 && is_array( $node ) ) {
			foreach ( $node as $key => &$child ) {
				$this->walk( $child, LiveTexts::step( $path, (string) $key ), $depth + 1 );
			}
		} elseif ( $depth < 32 && $node instanceof \stdClass ) {
			foreach ( array_keys( get_object_vars( $node ) ) as $key ) {
				$this->walk( $node->$key, LiveTexts::step( $path, (string) $key ), $depth + 1 );
			}
		}
	}

	/** Only what the seam changes, in what reads as language: a word in lower case may be a plugin's own code («published»). */
	private function html( string $said ): string {
		if ( 1 !== preg_match( '/<[a-zA-Z]|\pL\s+\pL|\p{Lu}|[^\x00-\x7F]/u', $said ) || in_array( ltrim( $said )[0], array( '{', '[' ), true ) ) {
			return $said;
		}
		$this->built ??= ( $this->seam )();
		$out           = $this->built->fragment( $said );
		if ( null !== $this->built->failure() ) {
			LiveTexts::failed( $this->key, $this->built->failure() );
		}
		return $out;
	}

	/** Each covered string rewritten where it stands; every other byte as the plugin printed it. */
	private function json( string $body ): string {
		json_decode( $body );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return $body;
		}
		$found = array();
		$at    = 0;
		$this->strings( $body, $at, '', $found );
		foreach ( array_reverse( $found ) as [ $from, $length ] ) {
			$raw  = substr( $body, $from, $length );
			$said = json_decode( $raw );
			$out  = is_string( $said ) ? $this->html( $said ) : $said;
			if ( ! is_string( $out ) || $out === $said ) {
				continue;
			}
			// Written the way this plugin writes: its slashes, its accents, its angle brackets.
			$flags = ( str_contains( $raw, '\/' ) ? 0 : JSON_UNESCAPED_SLASHES ) | ( 1 === preg_match( '/[\x80-\xFF]/', $raw ) ? JSON_UNESCAPED_UNICODE : 0 ) | ( false !== stripos( $raw, '\u003c' ) ? JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT : 0 );
			$new   = json_encode( $out, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode() would repair what is not UTF-8, and those bytes must stay.
			$body  = false === $new ? $body : substr_replace( $body, $new, $from, $length );
		}
		return $body;
	}

	/**
	 * The covered strings of a JSON document json_decode() has accepted: where each starts and its length, quotes in.
	 *
	 * @param list<array{0:int,1:int}> $found
	 */
	private function strings( string $json, int &$at, string $path, array &$found ): void {
		$skip = static function () use ( $json, &$at ): string {
			$at += strspn( $json, " \t\r\n", $at );
			return $json[ $at ] ?? '';
		};
		$text = static function () use ( $json, &$at ): int {
			$from = $at++;
			while ( '"' !== $json[ $at ] ) {
				$at += '\\' === $json[ $at ] ? 2 : strcspn( $json, '"\\', $at );
			}
			++$at;
			return $from;
		};
		$open = $skip();
		if ( '"' === $open ) {
			$from = $text();
			if ( LiveTexts::covers( $this->fields, '' === $path ? 'html' : $path ) ) {
				$found[] = array( $from, $at - $from );
			}
		} elseif ( '{' === $open || '[' === $open ) {
			++$at;
			while ( ! in_array( $skip(), array( '}', ']' ), true ) ) {
				$key = '0';
				if ( '{' === $open ) {
					$from = $text();
					$key  = json_decode( substr( $json, $from, $at - $from ) );
					$skip();
					++$at; // the colon
				}
				$this->strings( $json, $at, LiveTexts::step( $path, is_string( $key ) ? $key : '' ), $found );
				$at += ',' === $skip() ? 1 : 0;
			}
			++$at;
		} else {
			$at += strcspn( $json, ",]} \t\r\n", $at );
		}
	}
}
