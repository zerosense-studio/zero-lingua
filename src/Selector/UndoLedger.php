<?php
/**
 * The undo, filed inside the verb (decision 12; PLAN-DEUDA D55, L16639). A run is one token: each chunk files
 * the rows it touched, a row keeps its FIRST state, and the window restarts per chunk.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Selector;

use ZeroLingua\Core\Persisted;
use ZeroLingua\RestApi\PanelForgetRoutes;
use ZeroLingua\RestApi\PanelUndoRoutes;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\TranslationRows;

final class UndoLedger {

	/** A token is 24 hex characters (random_bytes( 12 )); anything else names no run. */
	private const TOKEN = '/^[a-f0-9]{24}$/';

	/** What a snapshot keeps in its head: the scalars. Everything array-shaped is a chunk's. */
	private const HEAD = array( 'kind', 'lang', 'user', 'post_id', 'until', 'live', 'at' );

	/**
	 * A run, put together: its head, and every chunk merged in order — a row keeps the state of the FIRST chunk
	 * that filed it, the units are every chunk's, once.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function get( string $token ): ?array {
		$head = self::head( $token );
		if ( null === $head ) {
			return null;
		}
		$snap   = array_diff_key( $head, array( 'chunks' => true ) );
		$units  = null; // a run filed by file() always carries its units, empty or not
		$seen   = array();
		$chunks = self::chunks( $token );
		// The run's `at` is the LATEST its head or a chunk holds: two requests of one run at
		// once (addChunk()) each write the head with what they read, the last not always the latest.
		$ats = array( is_scalar( $head['at'] ?? null ) ? (string) $head['at'] : '' );
		foreach ( $chunks as $chunk ) {
			if ( is_scalar( $chunk['at'] ?? null ) ) {
				$ats[] = (string) $chunk['at'];
			}
		}
		$at         = max( $ats );
		$langs_rows = is_array( $snap['langs_rows'] ?? null ) ? $snap['langs_rows'] : array();
		$has_langs  = isset( $snap['langs_rows'] );
		$tie         = is_array( $snap['tie'] ?? null ) ? $snap['tie'] : array();
		$has_tie     = isset( $snap['tie'] );
		$written     = is_array( $snap['written'] ?? null ) ? $snap['written'] : array();
		$has_written = isset( $snap['written'] );
		$forget     = is_array( $snap['forget'] ?? null ) ? $snap['forget'] : array();
		$has_forget = isset( $snap['forget'] );
		foreach ( $chunks as $chunk ) {
			foreach ( $chunk as $field => $value ) {
				if ( 'langs_rows' === $field ) {
					foreach ( (array) $value as $lang => $by_key ) {
						$lang_map = isset( $langs_rows[ $lang ] ) && is_array( $langs_rows[ $lang ] ) ? $langs_rows[ $lang ] : array();
						foreach ( (array) $by_key as $key => $row ) {
							if ( ! array_key_exists( (string) $key, $lang_map ) ) {
								$lang_map[ (string) $key ] = $row;
								$has_langs                 = true;
							}
						}
						if ( array() !== $lang_map ) {
							$langs_rows[ $lang ] = $lang_map;
						}
					}
				} elseif ( 'tie' === $field ) {
					// THE SAME SECOND (class docblock): only what chunks of the head's `at` left.
					foreach ( ( $chunk['at'] ?? '' ) === $at ? (array) $value : array() as $lang => $prints ) {
						$has_tie      = true;
						$existing     = isset( $tie[ $lang ] ) && is_array( $tie[ $lang ] ) ? $tie[ $lang ] : array();
						$tie[ $lang ] = (array) $prints + $existing;
					}
				} elseif ( 'written' === $field ) {
					foreach ( (array) $value as $lang => $prints ) {
						$has_written      = true;
						$existing         = isset( $written[ $lang ] ) && is_array( $written[ $lang ] ) ? $written[ $lang ] : array();
						$written[ $lang ] = (array) $prints + $existing;
					}
				} elseif ( 'forget' === $field ) {
					// A removal filed batch by batch (fileForget()): every batch's rows, the first kept.
					$has_forget = true;
					$forget     = $forget + (array) $value;
				} elseif ( 'units' === $field ) {
					$units = $units ?? array();
					foreach ( (array) $value as $unit ) {
						$u_kind = is_array( $unit ) && is_scalar( $unit['kind'] ?? null ) ? (string) $unit['kind'] : '';
						$u_id   = is_array( $unit ) && is_scalar( $unit['id'] ?? null ) ? (string) $unit['id'] : '';
						$id     = $u_kind . '|' . $u_id;
						if ( ! isset( $seen[ $id ] ) ) {
							$seen[ $id ] = true;
							$units[]     = $unit;
						}
					}
				} elseif ( ! array_key_exists( $field, $snap ) ) {
					$snap[ $field ] = $value;
				}
			}
		}
		if ( $has_langs ) {
			$snap['langs_rows'] = $langs_rows;
		}
		if ( $has_tie ) {
			$snap['tie'] = $tie;
		}
		if ( $has_written ) {
			$snap['written'] = $written;
		}
		if ( $has_forget ) {
			$snap['forget'] = $forget;
		}
		// PanelUndoRoutes::undo answers a set run's shape when `units` is there at all — a
		// «clear all» files none and is still a run.
		if ( null !== $units ) {
			$snap['units'] = $units;
		}
		if ( '' !== $at ) {
			$snap['at'] = $at;
		}
		return $snap;
	}

	/** Take a run away: its head, then every chunk it wrote. */
	public static function forget( string $token ): void {
		if ( 1 !== preg_match( self::TOKEN, $token ) ) {
			return;
		}
		delete_option( Persisted::UNDO_RUN . $token );
		foreach ( self::chunkNames( $token ) as $name ) {
			delete_option( $name );
		}
	}

	/**
	 * File a whole snapshot as a run of one chunk, and answer its token. The scalars go to
	 * the head; whatever is array-shaped (`rows`, `forget`, `langs_rows`, `units`) is the chunk.
	 *
	 * @param array<string,mixed> $snap
	 */
	public static function put( array $snap ): string {
		self::sweep();
		$token = bin2hex( random_bytes( 12 ) );
		$head  = array( 'chunks' => 0 );
		$chunk = array();
		foreach ( $snap as $field => $value ) {
			if ( in_array( $field, self::HEAD, true ) && ! is_array( $value ) ) {
				$head[ $field ] = $value;
			} else {
				$chunk[ $field ] = $value;
			}
		}
		$head += array(
			'user'    => get_current_user_id(),
			'until'   => time() + PanelUndoRoutes::UNDO_TTL,
			'post_id' => 0,
		);
		add_option( Persisted::UNDO_RUN . $token, $head, '', false );
		if ( array() !== $chunk ) {
			self::addChunk( $token, $head, $chunk );
		}
		return $token;
	}

	/**
	 * File rows into a run's token — creating it when there is none yet, or when the one
	 * named has closed (then `partial` says what the earlier chunks can no longer undo).
	 *
	 * @param array<string,array<string,array<string,mixed>|null>> $rows    lang => (hash | hash|slot) => row|null
	 * @param array<int,array{id:int|string,kind:string}>          $units   what a way back repaints
	 * @param array<string,array<string,array<string,mixed>>>      $written optional exact rows written (pins undo to this write)
	 * @return array{token:string,wire:?array<string,mixed>}
	 */
	public static function file( string $token, string $kind, array $rows, array $units = array(), array $written = array() ): array {
		$user    = get_current_user_id();
		$partial = false;
		$head    = '' !== $token ? self::head( $token ) : null;
		if ( '' !== $token && ( null === $head || ( is_numeric( $head['user'] ?? null ) ? (int) $head['user'] : 0 ) !== $user ) ) {
			$partial = true;
			$head    = null;
		}
		if ( null === $head ) {
			if ( array() === $rows ) {
				return array( 'token' => '', 'wire' => $partial ? array( 'token' => '', 'expires_in' => 0, 'partial' => true ) : null );
			}
			self::sweep();
			$token = bin2hex( random_bytes( 12 ) );
			$head  = array( 'kind' => $kind, 'lang' => (string) array_key_first( $rows ), 'user' => $user, 'post_id' => 0, 'until' => time() + PanelUndoRoutes::UNDO_TTL, 'chunks' => 0 );
			add_option( Persisted::UNDO_RUN . $token, $head, '', false );
		}
		if ( array() !== $rows || array() !== $units ) {
			$chunk = array( 'langs_rows' => $rows, 'units' => $units );
			if ( array() !== $rows ) {
				$head['at'] = TranslationRows::databaseNow(); // filed after the chunk's writes: its last one
				$chunk     += array( 'at' => $head['at'], 'tie' => self::prints( $rows, $head['at'] ) );
			}
			if ( array() !== $written ) {
				$pinned = array();
				foreach ( $written as $w_lang => $w_rows ) {
					foreach ( $w_rows as $w_key => $w_row ) {
						$pinned[ (string) $w_lang ][ (string) $w_key ] = TranslationRows::undoPrint( $w_row );
					}
				}
				if ( array() !== $pinned ) {
					$chunk['written'] = $pinned;
				}
			}
			$head = self::addChunk( $token, $head, $chunk );
		}
		$head['until'] = time() + PanelUndoRoutes::UNDO_TTL;
		update_option( Persisted::UNDO_RUN . $token, $head, false );
		$wire = array( 'token' => $token, 'expires_in' => PanelUndoRoutes::UNDO_TTL );
		if ( $partial ) {
			$wire['partial'] = true;
		}
		return array( 'token' => $token, 'wire' => $wire );
	}

	/**
	 * File one batch of a removal (PanelForgetRoutes::FORGET_KIND) into its run, opening one when
	 * `$token` names no open removal of this user's, and answer the token — or '' when the
	 * batch cannot be read back, and then nothing of that batch may go.
	 *
	 * @param array<string,array<string,mixed>> $rows hash => TranslationMemory::sourceRowsFor()'s row
	 */
	public static function fileForget( string $token, array $rows ): string {
		$head = '' !== $token ? self::head( $token ) : null;
		if ( null === $head || PanelForgetRoutes::FORGET_KIND !== ( $head['kind'] ?? '' ) || ( is_numeric( $head['user'] ?? null ) ? (int) $head['user'] : 0 ) !== get_current_user_id() ) {
			$token = self::put( array( 'kind' => PanelForgetRoutes::FORGET_KIND, 'lang' => '', 'forget' => $rows ) );
			$n     = 0; // put() leaves its head's count at 0: the next chunk steps over this one
		} else {
			$head          = self::addChunk( $token, $head, array( 'forget' => $rows ) );
			$head['until'] = time() + PanelUndoRoutes::UNDO_TTL;
			$n             = ( is_numeric( $head['chunks'] ?? null ) ? (int) $head['chunks'] : 0 ) - 1;
			update_option( Persisted::UNDO_RUN . $token, $head, false );
		}
		$chunk = get_option( self::chunkName( $token, $n ), null );
		return is_array( $chunk ) && array_keys( (array) ( $chunk['forget'] ?? array() ) ) === array_keys( $rows ) ? $token : '';
	}

	/**
	 * File a whole snapshot in the shape of the bar's snapshots (a language switch:
	 * `live`), and answer its wire.
	 *
	 * @param array<string,mixed> $snap
	 * @return array{token:string,expires_in:int}
	 */
	public static function fileSnapshot( array $snap ): array {
		// Filed after the switch, so its `at` is the switch's write. A removal's way back is
		// filed BEFORE the rows go (PanelForgetRoutes::forgetSource()): put() alone stamps nothing.
		return array( 'token' => self::put( $snap + array( 'at' => TranslationRows::databaseNow() ) ), 'expires_in' => PanelUndoRoutes::UNDO_TTL );
	}

	/**
	 * Every run past its window, and every chunk whose head is gone, removed. Asked when a
	 * run opens and once a day (Core\Plugin, `delete_expired_transients`); answers how
	 * many rows went.
	 */
	public static function sweep(): int {
		global $wpdb;
		$names = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( Persisted::UNDO_RUN ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$stem  = strlen( Persisted::UNDO_RUN );
		$known = array(); // token => true while its window is open, false once head() removed it
		$gone  = 0;
		foreach ( $names as $name ) {
			$name = (string) $name;
			if ( strlen( $name ) !== $stem + 24 ) {
				continue; // a chunk: asked below, once the heads are known
			}
			$token           = substr( $name, $stem );
			$known[ $token ] = null !== self::head( $token );
			$gone           += $known[ $token ] ? 0 : 1;
		}
		foreach ( $names as $name ) {
			$name = (string) $name;
			if ( strlen( $name ) === $stem + 24 || isset( $known[ substr( $name, $stem, 24 ) ] ) ) {
				continue; // a head, or a chunk of a run that is open or was just removed whole
			}
			$gone += delete_option( $name ) ? 1 : 0;
		}
		return $gone;
	}

	/**
	 * CHANGED AFTER THE RUN (class docblock): the row now carries another lock than the run
	 * found, or a later `updated_at`, or the run's own second with something else than the run
	 * left in it, or — for a run that never removes a row — it is gone. The undo leaves it and
	 * counts it as `kept`.
	 *
	 * @param array<string,mixed>      $snap get()'s run
	 * @param array<string,mixed>|null $was  the row as the run found it
	 * @param array<string,mixed>|null $cur  the row now, `updated_at` included (TranslationMemory::rowsForUndo())
	 */
	public static function changedAfter( array $snap, string $lang, string $key, ?array $was, ?array $cur ): bool {
		$at = is_scalar( $snap['at'] ?? null ) ? (string) $snap['at'] : '';
		if ( '' === $at ) {
			return false; // a run with no `at` (an older head): every row goes back
		}
		if ( null === $cur ) {
			// `approve` and `ai` never remove a row: one of theirs that is gone, somebody removed.
			$kind = is_scalar( $snap['kind'] ?? null ) ? (string) $snap['kind'] : '';
			return null !== $was && in_array( $kind, array( 'approve', 'ai' ), true );
		}
		// No run moves a lock, so a lock that is not what the run found was put on or taken off
		// after it. Read from the flag: a lock leaves `updated_at` alone (setTranslationLocked()).
		if ( (bool) ( $cur['locked'] ?? false ) !== (bool) ( $was['locked'] ?? false ) ) {
			return true;
		}
		$written_all  = is_array( $snap['written'] ?? null ) ? $snap['written'] : array();
		$written_lang = is_array( $written_all[ $lang ] ?? null ) ? $written_all[ $lang ] : array();
		if ( isset( $written_lang[ $key ] ) && is_string( $written_lang[ $key ] ) && $written_lang[ $key ] !== TranslationRows::undoPrint( $cur ) ) {
			return true;
		}
		$stamp    = is_scalar( $cur['updated_at'] ?? null ) ? (string) $cur['updated_at'] : '';
		$tie_all  = is_array( $snap['tie'] ?? null ) ? $snap['tie'] : array();
		$tie_lang = is_array( $tie_all[ $lang ] ?? null ) ? $tie_all[ $lang ] : array();
		return $stamp > $at || ( $stamp === $at && ( $tie_lang[ $key ] ?? '' ) !== TranslationRows::undoPrint( $cur ) );
	}

	/**
	 * A row key, split: `hash` → [hash, null]; `hash|slot` → [hash, slot].
	 *
	 * @return array{0:string,1:?string}
	 */
	public static function split( string $key ): array {
		$at = strpos( $key, '|' );
		return false === $at ? array( $key, null ) : array( substr( $key, 0, $at ), substr( $key, $at + 1 ) );
	}

	public static function key( string $hash, ?string $slot ): string {
		return null === $slot || '' === $slot ? $hash : $hash . '|' . $slot;
	}

	/**
	 * A run's head while its window is open; a closed one is removed here, with its chunks.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function head( string $token ): ?array {
		if ( 1 !== preg_match( self::TOKEN, $token ) ) {
			return null;
		}
		$head = get_option( Persisted::UNDO_RUN . $token, null );
		if ( ! is_array( $head ) ) {
			return null;
		}
		if ( (int) ( $head['until'] ?? 0 ) <= time() ) {
			self::forget( $token );
			return null;
		}
		return $head;
	}

	/**
	 * Write the next chunk of a run, once, and answer the head that counts it. A name
	 * already taken (two requests of one run at once) moves to the next number.
	 *
	 * @param array<string,mixed> $head
	 * @param array<string,mixed> $chunk
	 * @return array<string,mixed>
	 */
	private static function addChunk( string $token, array $head, array $chunk ): array {
		$n = is_numeric( $head['chunks'] ?? null ) ? (int) $head['chunks'] : 0;
		for ( $try = 0; $try < 8; $try++, $n++ ) {
			if ( add_option( self::chunkName( $token, $n ), $chunk, '', false ) ) {
				break;
			}
		}
		$head['chunks'] = $n + 1;
		return $head;
	}

	/**
	 * What the rows of a chunk that were stamped in its `at` second hold: lang => key =>
	 * TranslationRows::undoPrint() (THE SAME SECOND).
	 *
	 * @param array<string,array<string,mixed>> $rows lang => key => the row as the run found it
	 * @return array<string,array<string,string>>
	 */
	private static function prints( array $rows, string $at ): array {
		$out = array();
		foreach ( $rows as $lang => $by_key ) {
			$keys = array();
			foreach ( array_keys( $by_key ) as $key ) {
				[ $hash, $tail ] = self::split( (string) $key );
				$context         = TranslationRows::undoContext( $tail );
				if ( null === $tail || '' !== $context ) { // a slot too long to be a row is never one
					$keys[ $hash ][ $context ] = (string) $key;
				}
			}
			foreach ( TranslationRows::printsAt( array_map( 'strval', array_keys( $keys ) ), (string) $lang, $at ) as $row ) {
				if ( isset( $keys[ $row['hash'] ][ $row['context'] ] ) ) {
					$out[ $lang ][ $keys[ $row['hash'] ][ $row['context'] ] ] = $row['print'];
				}
			}
		}
		return $out;
	}

	private static function chunkName( string $token, int $n ): string {
		return Persisted::UNDO_RUN . $token . '_' . sprintf( '%05d', $n );
	}

	/** @return string[] a run's chunk rows, in the order they were filed */
	private static function chunkNames( string $token ): array {
		global $wpdb;
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name ASC", $wpdb->esc_like( Persisted::UNDO_RUN . $token . '_' ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * A run's chunks, in order — read in ONE statement, not one per chunk.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function chunks( string $token ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name ASC", $wpdb->esc_like( Persisted::UNDO_RUN . $token . '_' ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->flush(); // a removal's run is every row it took: keep one copy, not the result set too
		$out = array();
		foreach ( $rows as $i => $row ) {
			unset( $rows[ $i ] );
			$chunk = maybe_unserialize( (string) $row['option_value'] );
			if ( is_array( $chunk ) ) {
				$out[] = $chunk;
			}
		}
		return $out;
	}
}
