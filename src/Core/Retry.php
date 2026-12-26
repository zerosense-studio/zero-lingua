<?php
/**
 * What a failed database read, or a process that died, left undone in the addresses: done again a minute later.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

use ZeroLingua\Store\MemoryState;
use ZeroLingua\Store\ServingPack;

final class Retry {

	public const POST = 'p'; // a post's routes, by id (Routing\RoutesCollector)
	public const TERM = 't'; // a term's (Routing\TermRoutesCollector)
	public const HASH = 'h'; // a changed text whose pages could not be read, by hash (Store\PurgeQueue)
	public const ALL  = 'a'; // every post's
	public const TERMS = 's'; // every term's and then every post's (TermRoutesCollector): more than MANY were noted

	private const LOCK  = 'zl_retry_';
	private const WAIT  = 60;
	private const BATCH = 500;

	/** A note on disk of what a request has under way, beside the packs, locked while it lives. */
	private const NOTE  = '/serving-owed-';
	private const STALE = 300;
	private const MANY  = 5000;

	/** Past these, another plugin's query fails every time: the address is written as it comes. */
	public const TRIES = 10;

	/** @var array<int,array<string,int>> blog id => what this request leaves for later (kind + id => tries, 0) */
	private static array $owed = array();

	/** @var array<string,int> what run() is on: kind + id => its tries, 0 once it has failed again */
	private static array $trying = array();

	/** @var array<int,array{0:resource|false,1:string,2:array<string,true>}> blog id => its note: handle, file, what it says */
	private static array $notes = array();

	/** Whether save() has had its turn at `shutdown`: what comes after it is written at once. */
	private static bool $closed = false;

	/**
	 * Whether something failed since $since (MemoryState::failures()), so that what was read is no ground to write
	 * on: this object is then left for later.
	 *
	 * @phpstan-impure
	 */
	public static function held( string $kind, int $id, int $since ): bool {
		return MemoryState::failures() !== $since && self::later( $kind, (string) $id );
	}

	/** Leave it for the next run; false once it has had its tries. */
	public static function later( string $kind, string $id ): bool {
		$key = $kind . $id;
		if ( ( self::$trying[ $key ] ?? 0 ) >= self::TRIES ) {
			return false;
		}
		if ( function_exists( 'wp_cache_set_terms_last_changed' ) ) {
			wp_cache_set_terms_last_changed(); // core keeps a failed term query's empty answer
		}
		if ( isset( self::$trying[ $key ] ) ) {
			self::$trying[ $key ] = 0; // it is in the list already, with its tries
			return true;
		}
		self::$owed[ get_current_blog_id() ][ $key ] = 0;
		if ( self::$closed ) {
			self::save();
		} else {
			add_action( 'shutdown', array( self::class, 'save' ), PHP_INT_MAX );
		}
		return true;
	}

	/**
	 * Say on disk what is about to change, before the database is asked to: one that goes away, or a process that is
	 * killed, leaves the note behind (adopt()). save() deletes it once everything is done.
	 */
	public static function open( string $kind, string $id = '' ): void {
		$key  = $kind . $id;
		$blog = get_current_blog_id();
		if ( self::$closed || isset( self::$trying[ $key ] ) || isset( self::$notes[ $blog ][2][ $key ] ) ) {
			return;
		}
		if ( ! isset( self::$notes[ $blog ] ) ) {
			$dir                  = ServingPack::siteDir();
			$file                 = $dir . self::NOTE . bin2hex( random_bytes( 8 ) ) . '.php';
			$note                 = '' !== $dir && wp_mkdir_p( $dir ) ? @fopen( $file, 'xbe' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
			self::$notes[ $blog ] = array( $note, $file, array() );
			if ( false !== $note ) {
				flock( $note, LOCK_EX | LOCK_NB );
				fwrite( $note, "<?php __halt_compiler();\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				add_action( 'shutdown', array( self::class, 'save' ), PHP_INT_MAX );
			}
		}
		self::$notes[ $blog ][2][ $key ] = true;
		if ( false !== self::$notes[ $blog ][0] ) {
			fwrite( self::$notes[ $blog ][0], $key . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	/** Take up what dead requests of this site left noted (ServingPack::watch(): a visit a minute, its page sent). */
	public static function adopt(): void {
		$old = static fn( string $file ): bool => ( @filemtime( $file ) ?: PHP_INT_MAX ) <= time() - self::STALE; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$old = array_filter( glob( ServingPack::siteDir() . self::NOTE . '*.php' ) ?: array(), $old );
		if ( array() === $old || ! self::alive() ) {
			return;
		}
		$keys = array();
		foreach ( $old as $i => $file ) {
			$note = @fopen( $file, 'rbe' ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
			$busy = 0;
			if ( false === $note || ( ! flock( $note, LOCK_EX | LOCK_NB, $busy ) && $busy ) ) {
				unset( $old[ $i ] ); // its request is alive, however long it takes
				continue;
			}
			$keys += array_fill_keys( preg_grep( '/^([as]|[pt]\d+|h\w+)$/', explode( "\n", (string) stream_get_contents( $note ) ) ) ?: array(), 0 );
			fclose( $note ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		if ( self::add( count( $keys ) > self::MANY ? array( self::TERMS => 0 ) : $keys ) && self::alive() ) {
			array_map( 'wp_delete_file', $old );
		}
	}

	/**
	 * Past `template_redirect` core answers a lost connection with nothing, not with an error; and before it, it dies.
	 *
	 * @phpstan-impure
	 */
	private static function alive(): bool {
		/** @var \wpdb $wpdb */
		global $wpdb;
		return ! empty( $wpdb->dbh ) && $wpdb->check_connection( false );
	}

	/**
	 * Whether they were written: a server with no GET_LOCK answers the lock with an error, and that is not one of these.
	 *
	 * @param array<string,int> $keys
	 */
	private static function add( array $keys ): bool {
		$ok = true;
		if ( array() !== $keys ) {
			Lock::around(
				self::LOCK,
				static function () use ( $keys, &$ok ): void {
					$list = self::read() ?? self::read();
					$ok   = null !== $list; // a list it could not see is not written over
					if ( ! $ok ) {
						return;
					}
					$since = MemoryState::failures();
					self::write( array_replace( $list, $keys ) ); // asked anew: its tries again, and what runs now leaves it (run())
					$ok = MemoryState::failures() === $since;
				}
			);
		}
		return $ok;
	}

	/** Each blog's into its own list, beside what already waits there; then nothing is under way, and the notes go. */
	public static function save(): void {
		$owed         = self::$owed;
		self::$owed   = array();
		self::$closed = false; // open() may still be asked, below
		$alive        = self::alive();
		$written      = true;
		foreach ( $owed as $blog => $keys ) {
			$elsewhere = get_current_blog_id() !== $blog;
			if ( $elsewhere ) {
				switch_to_blog( $blog );
			}
			if ( $alive ) {
				$written = self::add( $keys ) && $written;
			} else {
				array_map( static fn( string $key ) => self::open( $key[0], substr( $key, 1 ) ), array_keys( $keys ) );
			}
			if ( $elsewhere ) {
				restore_current_blog();
			}
		}
		self::$closed = did_action( 'shutdown' ) > 0;
		$notes        = self::$notes;
		self::$notes  = array();
		$fatal        = ( error_get_last()['type'] ?? 0 ) & ( E_ERROR | E_PARSE | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR );
		$done         = $alive && $written && 0 === $fatal && self::alive();
		foreach ( $notes as list( $note, $file ) ) {
			if ( false !== $note ) {
				$done && wp_delete_file( $file );
				fclose( $note ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
	}

	/**
	 * One batch of a kind, and never two at a time: a slow one would write last what it read first.
	 *
	 * @param callable(string[]):void $again
	 */
	public static function run( string $kind, callable $again ): void {
		Lock::run( self::LOCK . 'run_' . $kind, static fn() => self::batch( $kind, $again ) ) || self::arm();
	}

	/**
	 * The try is counted before it is made, so what kills the process is not tried for ever.
	 *
	 * @param callable(string[]):void $again
	 */
	private static function batch( string $kind, callable $again ): void {
		$batch = array();
		Lock::around(
			self::LOCK,
			static function () use ( $kind, &$batch ): void {
				$list  = self::read() ?? array(); // unread, nothing is taken: the next run
				$batch = array_slice( array_filter( $list, static fn( string $key ): bool => $kind === $key[0], ARRAY_FILTER_USE_KEY ), 0, self::BATCH, true );
				$batch = array_map( static fn( int $tries ): int => $tries + 1, $batch );
				array() === $batch || self::write( array_replace( $list, $batch ) );
			}
		);
		if ( array() === $batch ) {
			return;
		}
		self::$trying = array_filter( $batch, static fn( int $tries ): bool => $tries <= self::TRIES );
		if ( array() !== self::$trying ) { // what has had its tries is only taken off the list
			$again( array_map( static fn( string $key ): string => substr( $key, 1 ), array_keys( self::$trying ) ) );
		}
		$again_later  = array_filter( self::$trying, static fn( int $tries ): bool => 0 === $tries );
		self::$trying = array();
		Lock::around(
			self::LOCK,
			static function () use ( $batch, $again_later ): void {
				$list = self::read();
				if ( null !== $list ) { // unread, it is all asked once more
					$done = array_diff_key( $batch, $again_later );
					self::write( array_filter( $list, static fn( int $tries, string $key ): bool => 0 === $tries || ! isset( $done[ $key ] ), ARRAY_FILTER_USE_BOTH ) ); // 0: another request has asked it anew meanwhile
				}
			}
		);
	}

	/**
	 * @return array<string,int>|null null: it could not be read, and is asked again in a minute
	 * @phpstan-impure
	 */
	private static function read(): ?array {
		wp_cache_delete( Persisted::RETRY, 'options' ); // another request may have written it since
		wp_cache_delete( 'notoptions', 'options' );
		$since = MemoryState::failures();
		$list  = get_option( Persisted::RETRY, array() );
		if ( MemoryState::failures() !== $since ) {
			wp_cache_delete( 'notoptions', 'options' ); // where core notes a failed read as «no such option»
			self::arm();
			return null;
		}
		return is_array( $list ) ? array_map( 'intval', $list ) : array();
	}

	/** @param array<string,int> $list */
	private static function write( array $list ): void {
		wp_cache_delete( 'alloptions', 'options' ); // since this request began: a setting saved, which may be what asks for it, or the run booked and gone
		if ( array() === $list ) {
			delete_option( Persisted::RETRY );
			wp_clear_scheduled_hook( Persisted::RETRY );
			return;
		}
		update_option( Persisted::RETRY, $list, false );
		self::arm();
	}

	private static function arm(): void {
		if ( ! wp_next_scheduled( Persisted::RETRY ) ) {
			wp_schedule_single_event( time() + self::WAIT, Persisted::RETRY );
		}
	}
}
