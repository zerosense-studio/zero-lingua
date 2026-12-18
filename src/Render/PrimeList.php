<?php
/**
 * A translated page's prime list: the keys its last render looked up ALONE, so the
 * next render asks them in one read.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Render;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Seam\HtmlSeam;
use ZeroLingua\Store\TranslationMemory;

/**
 * Per page and language, the keys a translated render asks that no post owns (site name, JSON-LD, pieces,
 * unowned fields, the seam), primed in one query at `wp` (L19345).
 */
final class PrimeList {

	/**
	 * Entries per list (L21022): large enough for a listing, whose items' field residue is
	 * known only once Etch builds each item; items past the cut pay one read each.
	 * primeListed() reads 500 a statement, keys asked alone first (listedAsked()).
	 */
	public const CAP = 1000;

	/** Long enough that a page read monthly keeps its list; the expiry is also the GC. */
	private const TTL = 30 * DAY_IN_SECONDS;

	/** A list that replaces one read with one read is not worth its write. */
	private const MIN_READS = 2;

	/** A list rewritten less than this ago waits. */
	private const COOLDOWN = HOUR_IN_SECONDS;

	/** The transient this request reads and may write, or null: no list for this page. */
	private ?string $name = null;

	/** May this render write the list? (learnable()) */
	private bool $learn = false;

	/** @var string[] The entries as stored when this request read them. */
	private array $stored = array();

	/** When the stored list was written (0: never). */
	private int $written = 0;

	public function __construct( private readonly TranslationMemory $tm ) {}

	/**
	 * At `wp`, on a translated render, before the render's option prime: decide which list this page reads, and
	 * hand back the two option rows get_transient() will ask for, so they ride in that one query.
	 *
	 * @return string[]
	 */
	public function open( string $lang ): array {
		$object      = '' === $lang ? null : self::pageKey();
		$this->name  = null === $object ? null : self::transient( $lang, $object );
		$this->learn = null !== $this->name && self::learnable();
		if ( null === $this->name || wp_using_ext_object_cache() ) {
			return array();
		}
		return array( '_transient_' . $this->name, '_transient_timeout_' . $this->name );
	}

	/**
	 * After the page's own primes: read the list (a cache hit by now), prime its keys in
	 * one read, and, when this render may write the list, start noting what it asks.
	 */
	public function prime( string $lang ): void {
		if ( null === $this->name ) {
			return;
		}
		[ $this->stored, $this->written ] = self::decode( get_transient( $this->name ) );
		$this->tm->primer()->primeListed( $this->stored, $lang );
		if ( $this->learn ) {
			$this->tm->primer()->recordListed( $lang );
			// After the output buffers (core flushes them at priority 1): the HTML seam
			// asks its keys from inside its buffer's callback.
			add_action( 'shutdown', array( $this, 'settle' ), 20 );
		}
	}

	/** `shutdown`: keep what this render asked alone — if the render was the page. */
	public function settle(): void {
		[ $asked, $reads ] = $this->tm->primer()->listedAsked();
		// A redirect, an error, a request that stopped before the page: what it asked is
		// not what the page asks, and the list is the page's.
		if ( 200 !== http_response_code() ) {
			return;
		}
		$this->store( $asked, $reads );
	}

	/**
	 * Write the list, only if what this render asked differs from what is stored.
	 *
	 * @param string[] $asked
	 */
	public function store( array $asked, int $reads ): void {
		if ( null === $this->name ) {
			return;
		}
		$want = self::decide( $this->stored, $asked, $reads );
		if ( null === $want || time() - $this->written < self::COOLDOWN ) {
			return;
		}
		if ( array() === $want ) {
			delete_transient( $this->name );
		} else {
			set_transient( $this->name, self::encode( $want, time() ), self::TTL );
		}
		$this->stored  = $want;
		$this->written = array() === $want ? 0 : time();
	}

	/**
	 * What the list should hold after a render that asked $asked in $reads reads, or null when the stored list
	 * already says it. Compared as SETS: the order a render asks in is not a change worth a write.
	 *
	 * @param string[] $stored
	 * @param string[] $asked
	 * @return string[]|null
	 */
	public static function decide( array $stored, array $asked, int $reads ): ?array {
		$want = $reads >= self::MIN_READS ? array_slice( array_values( $asked ), 0, self::CAP ) : array();
		$a    = $want;
		$b    = $stored;
		sort( $a );
		sort( $b );
		return $a === $b ? null : $want;
	}

	/**
	 * The transient a page's list lives in: `zl_pl_<lang>_<object>`, the stem taken from
	 * the purge's own declaration (Persisted::PRIME_LIST) so the two cannot drift apart.
	 */
	public static function transient( string $lang, string $object ): string {
		return substr( Persisted::PRIME_LIST, strlen( '_transient_' ) ) . sanitize_key( $lang ) . '_' . $object;
	}

	/**
	 * The stored form: the time it was written, the plain entries — md5 keys, nearly all of them — packed 16 bytes
	 * each (half the size of hex strings), and the rest (slot reads) as they are. Pure.
	 *
	 * @param string[] $entries
	 * @return array{t:int,h:string,s:string[]}
	 */
	public static function encode( array $entries, int $time ): array {
		$packed = '';
		$other  = array();
		foreach ( $entries as $entry ) {
			if ( 32 === strlen( $entry ) && ctype_xdigit( $entry ) && strtolower( $entry ) === $entry ) {
				$packed .= (string) hex2bin( $entry );
			} else {
				$other[] = $entry;
			}
		}
		return array(
			't' => $time,
			'h' => base64_encode( $packed ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary keys in a text column, not obfuscation
			's' => $other,
		);
	}

	/**
	 * A stored value read back: its entries (capped) and when it was written. Anything that is not the stored form
	 * — a missing list is `false` — is none, written never. Pure.
	 *
	 * @param mixed $stored
	 * @return array{0:string[],1:int}
	 */
	public static function decode( $stored ): array {
		if ( ! is_array( $stored ) || ! is_string( $stored['h'] ?? null ) || ! is_array( $stored['s'] ?? null ) ) {
			return array( array(), 0 );
		}
		$binary  = (string) base64_decode( $stored['h'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- see encode()
		$entries = '' === $binary ? array() : str_split( bin2hex( $binary ), 32 );
		foreach ( $stored['s'] as $entry ) {
			if ( is_string( $entry ) && '' !== $entry ) {
				$entries[] = $entry;
			}
		}
		return array( array_slice( $entries, 0, self::CAP ), (int) ( $stored['t'] ?? 0 ) );
	}

	/** WHICH PAGE THIS IS, as the queried object — or null: no list. */
	private static function pageKey(): ?string {
		if ( ! HtmlSeam::wanted() || is_404() || is_search() ) {
			return null;
		}
		$paged = get_query_var( 'paged' );
		$p     = get_query_var( 'page' );
		$page  = max( 1, is_numeric( $paged ) ? (int) $paged : 0, is_numeric( $p ) ? (int) $p : 0 );
		$tail = $page > 1 ? '_' . $page : '';
		if ( is_singular() ) {
			$id = get_queried_object_id();
			return $id > 0 ? 'p' . $id . $tail : null;
		}
		if ( is_category() || is_tag() || is_tax() ) {
			$id = get_queried_object_id();
			return $id > 0 ? 't' . $id . $tail : null;
		}
		if ( is_post_type_archive() ) {
			$type = get_query_var( 'post_type' );
			return is_string( $type ) && '' !== sanitize_key( $type ) ? 'a' . sanitize_key( $type ) . $tail : null;
		}
		return is_home() ? 'h' . $tail : null;
	}

	/** Will this request's render learn a list, asked before `wp` opens one (L22387)? */
	public static function mayLearn(): bool {
		return ! is_admin() && ! wp_doing_cron() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) && self::learnable();
	}

	/** May this render WRITE the list? An anonymous visitor's GET of a clean URL. */
	private static function learnable(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		$query  = isset( $_SERVER['QUERY_STRING'] ) ? (string) $_SERVER['QUERY_STRING'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only compared with ''
		return ( 'GET' === $method || 'HEAD' === $method ) && '' === $query && ! is_user_logged_in();
	}
}
