<?php
/**
 * Remembers a seam pass that had nothing to do, so the next render of the same bytes under the same state
 * skips it (L19421).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

use ZeroLingua\Core\Persisted;

final class PassMemo {

	/** The object-cache group. Per site on a network, like every non-global group. */
	private const GROUP = 'zl_seam';

	/** One day: the same bound the memory's own cached rows live under (TranslationMemory::TTL). */
	private const TTL = DAY_IN_SECONDS;

	/** What the entry holds when there are no links to hand over. */
	private const NOTHING = 1;

	/** @var array<int,true> blog_id => generation already replaced once this request. */
	private static array $bumped = array();

	/** @var array<int,true> blog_id => owes one more end-of-request replacement. */
	private static array $again = array();

	/** Whether shutdown settle() is hooked this request. */
	private static bool $settle_hooked = false;

	/** @var array<int,string> blog_id => generation read on first sight (at boot for the initial blog). */
	private array $generations = array();

	/**
	 * @param (\Closure(string):array{0:bool,1:mixed})|null $apcu_get Test seam returning [found, value].
	 * @param (\Closure(string,mixed,int):void)|null        $apcu_put Test seam storing (key, value, ttl).
	 */
	public function __construct(
		private readonly ?\Closure $apcu_get = null,
		private readonly ?\Closure $apcu_put = null
	) {
		$gen                                   = get_option( Persisted::SEAM_GEN, '' );
		$this->generations[ self::blogId() ]   = is_scalar( $gen ) ? (string) $gen : '';
	}

	private static function blogId(): int {
		return function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
	}

	/**
	 * The listeners that keep the generation honest. Registered on EVERY request, not
	 * only where the seam runs: the writes happen in wp-admin, REST, WP-CLI and cron.
	 */
	public static function register(): void {
		add_action( 'zero_lingua/translation_purge', array( self::class, 'stale' ), 1, 0 );
		add_action( 'upgrader_process_complete', array( self::class, 'stale' ), 1, 0 );
	}

	/**
	 * Every memo is now stale. The generation is replaced now and again at the end of the
	 * request if something went stale after, so an entry keyed mid-batch dies with the batch.
	 * A random token, not a counter, so two concurrent writers cannot land on the same value.
	 */
	public static function stale(): void {
		$bid = self::blogId();
		if ( isset( self::$bumped[ $bid ] ) ) {
			self::$again[ $bid ] = true;
			return;
		}
		self::$bumped[ $bid ] = true;
		self::bump();
		if ( ! self::$settle_hooked ) {
			self::$settle_hooked = true;
			add_action( 'shutdown', array( self::class, 'settle' ), PHP_INT_MAX, 0 );
		}
	}

	/** The end-of-request replacement stale() owes, if anything went stale after the first. */
	public static function settle(): void {
		if ( array() === self::$again ) {
			return;
		}
		$blogs       = array_keys( self::$again );
		self::$again = array();
		$current     = self::blogId();
		$ms          = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' );
		foreach ( $blogs as $blog_id ) {
			$switched = $ms && $blog_id > 0 && $blog_id !== $current;
			if ( $switched ) {
				switch_to_blog( $blog_id );
			}
			try {
				self::bump();
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}

	/** Test seam: a new request starts with neither flag. */
	public static function forget(): void {
		self::$bumped        = array();
		self::$again         = array();
		self::$settle_hooked = false;
	}

	private function generation(): string {
		$bid = self::blogId();
		if ( ! array_key_exists( $bid, $this->generations ) ) {
			$gen                       = get_option( Persisted::SEAM_GEN, '' );
			$this->generations[ $bid ] = is_scalar( $gen ) ? (string) $gen : '';
		}
		return $this->generations[ $bid ];
	}

	private static function bump(): void {
		update_option( Persisted::SEAM_GEN, bin2hex( random_bytes( 8 ) ), true );
	}

	/** May THIS request use the memo at all? A persistent object cache or APCu to keep it in, and an anonymous visitor to keep it for. */
	public function applies(): bool {
		return function_exists( 'is_user_logged_in' ) && ! is_user_logged_in() && ( self::useExtCache() || $this->hasApcu() );
	}

	private static function useExtCache(): bool {
		return function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
	}

	private function hasApcu(): bool {
		return ( null !== $this->apcu_get && null !== $this->apcu_put )
			|| ( 'cli' !== php_sapi_name() && function_exists( 'apcu_fetch' ) && function_exists( 'apcu_store' ) && function_exists( 'apcu_enabled' ) && apcu_enabled() );
	}

	private static function apcuKey( string $key ): string {
		$blog   = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		$site   = get_option( 'siteurl', '' );
		$prefix = is_string( $GLOBALS['table_prefix'] ?? null ) ? $GLOBALS['table_prefix'] : '';
		return self::GROUP . ':' . md5( ABSPATH . '|' . ( is_scalar( $site ) ? (string) $site : '' ) . '|' . $prefix . '|' . $blog ) . ':' . $key;
	}

	/**
	 * The key: the document and every other input of the pass (see the class docblock).
	 *
	 * @param array<int|string,mixed> $inputs the request's inputs, in a fixed shape per pass
	 */
	public function key( string $html, array $inputs ): string {
		$context = hash_init( 'xxh128' );
		hash_update( $context, self::stableHtml( $html ) );
		hash_update( $context, "\0" . $this->generation() . "\0" . self::code() . "\0" . serialize( $inputs ) );
		return hash_final( $context );
	}

	/**
	 * Mask opaque `<script>` / `<style>` bodies by their byte length so fixed-width nonces and
	 * timestamps keep cache hits while any byte-length shift still invalidates link offsets.
	 */
	private static function stableHtml( string $html ): string {
		if ( false === stripos( $html, '<script' ) && false === stripos( $html, '<style' ) ) {
			return $html;
		}
		return (string) preg_replace_callback(
			'#(<(?:script|style)\b[^>]*>)(.*?)(</(?:script|style)\s*>)#is',
			static fn( array $m ): string => $m[1] . "\0" . strlen( $m[2] ) . "\0" . $m[3],
			$html
		);
	}

	/**
	 * What a pass that had nothing to do left behind: null when this key was never
	 * remembered, true when it was and there are no links to hand over, or the links the
	 * link pass would have taken from the walk (Seam\LinkScan).
	 *
	 * @return true|array<int,array{0:string,1:int,2:int}>|null
	 */
	public function recall( string $key ): true|array|null {
		$found = false;
		if ( self::useExtCache() ) {
			$value = wp_cache_get( $key, self::GROUP, false, $found );
		} elseif ( $this->hasApcu() ) {
			$apcu_key = self::apcuKey( $key );
			if ( null !== $this->apcu_get ) {
				[ $found, $value ] = ( $this->apcu_get )( $apcu_key );
			} else {
				$value = apcu_fetch( $apcu_key, $found );
			}
		} else {
			return null;
		}
		return $found ? ( is_array( $value ) ? $value : true ) : null;
	}

	/**
	 * Remember that this key had nothing to do.
	 *
	 * @param array<int,array{0:string,1:int,2:int}>|null $links the walk's links, when the link pass took them
	 */
	public function remember( string $key, ?array $links ): void {
		$payload = $links ?? self::NOTHING;
		if ( self::useExtCache() ) {
			wp_cache_set( $key, $payload, self::GROUP, self::TTL );
		} elseif ( $this->hasApcu() ) {
			$apcu_key = self::apcuKey( $key );
			if ( null !== $this->apcu_put ) {
				( $this->apcu_put )( $apcu_key, $payload, self::TTL );
			} else {
				apcu_store( $apcu_key, $payload, self::TTL );
			}
		}
	}

	/**
	 * What the code and the configuration are: see the class docblock. Every value is a
	 * constant or an autoloaded option, so this costs no query; it is asked only by a
	 * render that uses the memo.
	 */
	private static function code(): string {
		$str = static fn( mixed $v ): string => is_scalar( $v ) ? (string) $v : '';
		return implode(
			'|',
			array(
				defined( 'ZERO_LINGUA_VERSION' ) ? $str( constant( 'ZERO_LINGUA_VERSION' ) ) : '',
				$str( get_option( Persisted::DB_VERSION, '' ) ),
				$str( $GLOBALS['wp_version'] ?? '' ),
				md5( serialize( get_option( 'active_plugins', array() ) ) . ( is_multisite() ? serialize( get_site_option( 'active_sitewide_plugins', array() ) ) : '' ) ),
				$str( get_option( 'stylesheet', '' ) ) . '/' . $str( get_option( 'template', '' ) ),
				md5( serialize( get_option( Persisted::LANGUAGES, array() ) ) ),
			)
		);
	}
}
