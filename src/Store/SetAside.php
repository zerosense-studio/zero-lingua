<?php
/**
 * The set-aside texts: what a collision kept aside, listed, restored or discarded (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Persisted;

final class SetAside {

	/** …as serialize() writes that pair inside the stored entry — what setAsideCounts() looks for. */
	private const MARKUP_WHY_SERIALIZED = 's:3:"why";s:6:"markup";';

	public function __construct( private readonly SourceRows $sources, private readonly TranslationWriter $writer ) {}

	/* ------------------------------------------------------- the set-aside texts == */

	/**
	 * A losing text, as the row it is kept in — pure. Named by the key it lost under and a digest of (key,
	 * language, slot, text), so the same loss set aside twice is one row: a retried move adds nothing.
	 *
	 * @param array<string,mixed> $lost the losing row, as read
	 * @return array<string,mixed>
	 */
	public static function setAsideEntry( array $lost, string $old, string $new, string $kept ): array {
		$lang    = self::str( $lost, 'lang' );
		$context = self::str( $lost, 'context' );
		$text    = self::str( $lost, 'text' );
		$id      = substr( md5( $new . "\0" . $lang . "\0" . $context . "\0" . $text ), 0, 12 );
		return array(
			'name'       => Persisted::SET_ASIDE . $new . '_' . $id,
			'id'         => $id,
			'hash'       => $new,
			'old'        => $old,
			'lang'       => $lang,
			'context'    => $context,
			'text'       => $text,
			'origin'     => self::str( $lost, 'origin' ),
			'review'     => self::str( $lost, 'review' ),
			'locked'     => self::num( $lost, 'locked' ),
			'updated_at' => self::str( $lost, 'updated_at' ),
			'updated_by' => ( null === ( $lost['updated_by'] ?? null ) ) ? null : self::num( $lost, 'updated_by' ),
			'kept'       => $kept,
			'at'         => gmdate( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * One set-aside copy as an operator reads it in a log line — pure: the key it lost
	 * under and the one it moves to, language and slot, the option it would be kept in,
	 * and the start of the text with its size (the size is what a packet refuses).
	 *
	 * @param array<string,mixed> $entry a setAsideEntry()
	 */
	public static function setAsideLabel( array $entry ): string {
		$text    = self::str( $entry, 'text' );
		$context = self::str( $entry, 'context' );
		$flat    = (string) preg_replace( '/\s+/u', ' ', $text );
		$excerpt = function_exists( 'mb_substr' ) ? mb_substr( $flat, 0, 60 ) : substr( $flat, 0, 60 );
		return sprintf(
			'%s → %s %s%s «%s%s» (%d bytes) as %s',
			self::str( $entry, 'old' ),
			self::str( $entry, 'hash' ),
			self::str( $entry, 'lang' ),
			'' !== $context ? ' slot ' . $context : '',
			$excerpt,
			$excerpt !== $flat ? '…' : '',
			strlen( $text ),
			self::str( $entry, 'name' )
		);
	}

	/**
	 * Sets aside the texts a re-key chunk is about to delete, before any is deleted, in one statement; answers the
	 * names really stored, and the caller deletes no row whose copy is missing.
	 *
	 * @param array<int,array<string,mixed>> $entries setAsideEntry()s
	 * @param string                         $who     whose copies they are, for the log line
	 * @param string                         $then    what happens to the rows whose copy was refused, for the log line
	 * @return array<string,true> name => true, for every entry that is stored now
	 */
	public function storeSetAside( array $entries, string $who = 'Identity re-key', string $then = 'their rows are not deleted and the move is retried' ): array {
		global $wpdb;
		$by = array();
		foreach ( $entries as $entry ) {
			$by[ self::str( $entry, 'name' ) ] = $entry;
		}
		if ( array() === $by ) {
			return array();
		}
		$rows = array();
		foreach ( $by as $name => $entry ) {
			$rows[] = $wpdb->prepare( '(%s, %s, %s)', $name, maybe_serialize( $entry ), 'no' );
		}
		$table = $wpdb->options;
		$error = '';
		if ( false === $wpdb->query( "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES " . implode( ', ', $rows ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- each tuple prepared above
			$error = (string) $wpdb->last_error;
			foreach ( $rows as $row ) {
				if ( false === $wpdb->query( "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES {$row}" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
					$error = (string) $wpdb->last_error;
				}
			}
		}
		$names = array_keys( $by );
		$in    = MemoryState::placeholders( count( $names ), '%s', ', ' );
		$there = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$table} WHERE option_name IN ({$in})", ...$names ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$out   = array();
		foreach ( $there as $name ) {
			$out[ (string) $name ] = true;
		}
		if ( count( $out ) < count( $by ) ) {
			// WHICH texts, not how many. The line used to say «1 of 1», and the ledger names
			// the old key and the language but not the text nor what the database answered —
			// so an operator could not tell a refusal worth chasing (a packet too small for
			// one huge text, a charset the options table cannot hold) from any other.
			$refused = array();
			foreach ( $by as $name => $entry ) {
				if ( ! isset( $out[ $name ] ) ) {
					$refused[] = self::setAsideLabel( $entry );
				}
			}
			error_log( sprintf( '[ZeroLingua] %s: %d of %d text(s) could not be set aside; %s. Refused: %s%s.%s', $who, count( $refused ), count( $by ), $then, implode( '; ', array_slice( $refused, 0, 5 ) ), count( $refused ) > 5 ? sprintf( '; and %d more', count( $refused ) - 5 ) : '', '' !== $error ? ' The database said: ' . $error : '' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the store refused a copy of a person's text.
		}
		return $out;
	}

	/**
	 * THE LOSING TEXTS A CHUNK WILL SET ASIDE, decided before any move — the re-key's plan
	 * (Translate\IdentityRekey::apply).
	 *
	 * @param array<string,string> $map old => new, in the order the moves run
	 * @return array<int,array<string,mixed>> setAsideEntry()s
	 */
	public function rekeyLosers( array $map ): array {
		global $wpdb;
		if ( array() === $map ) {
			return array();
		}
		$hashes = array_values( array_unique( array_merge( array_keys( $map ), array_values( $map ) ) ) );
		$trans  = Schema::translations();
		$in     = MemoryState::placeholders( count( $hashes ), '%s', ', ' );
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT hash, lang, context, text, origin, review, ai_model, updated_by, updated_at, locked FROM {$trans} WHERE hash IN ({$in})", ...$hashes ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$at     = array(); // hash => lang\0context => row, as the moves leave it
		foreach ( $rows as $row ) {
			$at[ (string) $row['hash'] ][ (string) $row['lang'] . "\0" . (string) $row['context'] ] = $row;
		}
		$out = array();
		foreach ( $map as $old => $new ) {
			foreach ( $at[ (string) $old ] ?? array() as $slot => $a ) {
				$b = $at[ (string) $new ][ $slot ] ?? null;
				if ( null === $b ) {
					$at[ (string) $new ][ $slot ] = $a;
					continue;
				}
				$fold = Rekey::collide( $a, $b );
				if ( $fold['aside'] ) {
					$out[] = self::setAsideEntry( (array) $fold['lose'], (string) $old, (string) $new, self::str( $fold['keep'], 'text' ) );
				}
				$at[ (string) $new ][ $slot ] = array_merge( $fold['keep'], array( 'review' => $fold['review'], 'locked' => $fold['locked'] ) );
			}
			unset( $at[ (string) $old ] );
		}
		return $out;
	}

	/**
	 * THE SET-ASIDE TEXTS OF THESE KEYS — the read the panel offers as «use this» beside a row (by key and
	 * language; an empty language answers every language). One indexed prefix per key.
	 *
	 * @param string[] $hashes
	 * @return array<string,array<int,array<string,mixed>>> hash => entries, oldest first
	 */
	public function setAsideFor( array $hashes, string $lang = '' ): array {
		global $wpdb;
		$hashes = array_values( array_unique( array_filter( array_map( 'strval', $hashes ), static fn( string $h ): bool => 1 === preg_match( '/^[a-f0-9]{32}$/', $h ) ) ) );
		if ( array() === $hashes ) {
			return array();
		}
		if ( count( $hashes ) > 1 && null === $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1", $wpdb->esc_like( Persisted::SET_ASIDE ) . '%' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return array();
		}
		$out    = array();
		foreach ( array_chunk( $hashes, 100 ) as $chunk ) {
			$likes = implode( ' OR ', array_fill( 0, count( $chunk ), 'option_name LIKE %s' ) );
			$args  = array_map( static fn( string $h ): string => $wpdb->esc_like( Persisted::SET_ASIDE . $h . '_' ) . '%', $chunk );
			foreach ( $this->setAsideRows( "({$likes})", $args ) as $entry ) {
				if ( '' === $lang || $lang === $entry['lang'] ) {
					$out[ $entry['hash'] ][] = $entry;
				}
			}
		}
		return $out;
	}

	/**
	 * The hashes in ($after, $upto] with a text set aside (the orphan prune's batch): one range over
	 * the option names (`g` sorts past every hex digit and the `_` after a hash), $after's own dropped.
	 *
	 * @return string[]
	 */
	public function asideHashesIn( string $after, string $upto ): array {
		global $wpdb;
		$p = Persisted::SET_ASIDE;
		$names = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name > %s AND option_name < %s", $p . $after, $p . $upto . 'g' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return array_values( array_filter( array_unique( array_map( static fn( $name ): string => substr( (string) $name, strlen( $p ), 32 ), $names ) ), static fn( string $h ): bool => strcmp( $h, $after ) > 0 ) );
	}

	/** @return array<int,array<string,mixed>> every text set aside on this site, oldest first */
	public function setAsideAll(): array {
		global $wpdb;
		return $this->setAsideRows( 'option_name LIKE %s', array( $wpdb->esc_like( Persisted::SET_ASIDE ) . '%' ) );
	}

	/**
	 * How many texts are set aside, and how many of them for NOT FITTING their source's
	 * markup (Translate\MarkupSetAside, `why` markup) — one read, for the wp-admin notice,
	 * which says the two apart because they ask different things of a person.
	 *
	 * @return array{all:int,markup:int}
	 */
	public function setAsideCounts(): array {
		global $wpdb;
		$row = (array) $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS all_rows, COALESCE( SUM( option_value LIKE %s ), 0 ) AS markup FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( self::MARKUP_WHY_SERIALIZED ) . '%', $wpdb->esc_like( Persisted::SET_ASIDE ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array(
			'all'    => (int) ( $row['all_rows'] ?? 0 ),
			'markup' => (int) ( $row['markup'] ?? 0 ),
		);
	}

	/**
	 * One set-aside text by the id `wp zero-lingua set-aside list` prints, or null (none, or more than one).
	 *
	 * @return array<string,mixed>|null
	 */
	public function setAsideById( string $id ): ?array {
		global $wpdb;
		$id = strtolower( (string) preg_replace( '/[^a-fA-F0-9]/', '', $id ) );
		if ( 12 !== strlen( $id ) ) {
			return null;
		}
		$found = $this->setAsideRows( 'option_name LIKE %s', array( $wpdb->esc_like( Persisted::SET_ASIDE ) . '%' . $wpdb->esc_like( '_' . $id ) ) );
		return 1 === count( $found ) ? $found[0] : null;
	}

	/**
	 * One set-aside text of THIS key, by its id — the panel's lookup: the exact option
	 * name, so an id can only ever name a text of the row the caller was authorized for.
	 *
	 * @return array<string,mixed>|null
	 */
	public function setAsideOf( string $hash, string $id ): ?array {
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $hash ) || 1 !== preg_match( '/^[a-f0-9]{12}$/', $id ) ) {
			return null;
		}
		return $this->setAsideRows( 'option_name = %s', array( Persisted::SET_ASIDE . $hash . '_' . $id ) )[0] ?? null;
	}

	/**
	 * A set-aside text's row goes: discarded by a person, or consumed because its text is
	 * now the translation (restored, or saved from the panel's «use this»).
	 *
	 * @param array<string,mixed> $entry a setAsideRows() entry
	 */
	public function forgetSetAside( array $entry ): bool {
		global $wpdb;
		return (bool) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::str( $entry, 'name' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/** A set-aside text goes for good — the person decided it is not needed. */
	public function discardSetAside( string $id ): bool {
		$entry = $this->setAsideById( $id );
		return null !== $entry && $this->forgetSetAside( $entry );
	}

	/**
	 * A set-aside text becomes the translation of its key again, as a draft, and whatever stood there is set aside
	 * in its turn (verified first). Refused when the key has no source row.
	 *
	 * @return array{ok:bool,why:string,set_aside:string,same:bool,locked:bool,unpublished:bool}
	 */
	public function restoreSetAside( string $id ): array {
		global $wpdb;
		$out   = array(
			'ok'          => false,
			'why'         => '',
			'set_aside'   => '',
			'same'        => false,
			'locked'      => false,
			'unpublished' => false,
		);
		$entry = $this->setAsideById( $id );
		if ( null === $entry ) {
			return array( 'why' => 'no set-aside text has that id' ) + $out;
		}
		$hash    = self::str( $entry, 'hash' );
		$lang    = self::str( $entry, 'lang' );
		$context = self::str( $entry, 'context' );
		$text    = self::str( $entry, 'text' );
		$origin  = self::str( $entry, 'origin' );
		if ( ! $this->sources->sourceExists( $hash ) ) {
			return array( 'why' => 'its key has no source row any more: the text would serve nothing' ) + $out;
		}
		$trans   = Schema::translations();
		$current = $wpdb->get_row( $wpdb->prepare( "SELECT hash, lang, context, text, origin, review, ai_model, updated_by, updated_at, locked FROM {$trans} WHERE hash = %s AND lang = %s AND context = %s", $hash, $lang, $context ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( is_array( $current ) && \ZeroLingua\Translate\Hasher::sameIdentity( (string) $current['text'], $text ) ) {
			if ( ! $this->forgetSetAside( $entry ) ) {
				return array( 'why' => 'the translation already says the same, but the set-aside copy could not be removed' ) + $out;
			}
			return array(
				'ok'     => true,
				'same'   => true,
				'locked' => ! empty( $current['locked'] ),
			) + $out;
		}
		$aside = '';
		if ( is_array( $current ) ) {
			$put = self::setAsideEntry( $current, $hash, $hash, $text );
			if ( ! isset( $this->storeSetAside( array( $put ) )[ self::str( $put, 'name' ) ] ) ) {
				return array( 'why' => 'the translation standing there could not be set aside first: nothing was changed' ) + $out;
			}
			$aside = self::str( $put, 'id' );
		}
		$slot   = str_starts_with( $context, TranslationMemory::SLOT_PREFIX ) ? substr( $context, strlen( TranslationMemory::SLOT_PREFIX ) ) : null;
		$locked = ! empty( $entry['locked'] );
		if ( ! $this->writer->setTranslation( $hash, $lang, $text, $origin, TranslationMemory::REVIEW_DRAFT, null, $slot ) ) {
			return array(
				'why'       => 'the translation could not be written',
				'set_aside' => $aside,
			) + $out;
		}
		if ( ! $this->writer->setTranslationLocked( $hash, $lang, $locked, $slot ) ) {
			return array(
				'why'       => 'the text was written, but its own lock could not be: check the row\'s padlock',
				'set_aside' => $aside,
			) + $out;
		}
		$this->forgetSetAside( $entry );
		return array(
			'ok'          => true,
			'set_aside'   => $aside,
			'locked'      => $locked,
			'unpublished' => is_array( $current ) && TranslationMemory::isApprovedState( (string) $current['review'] ),
		) + $out;
	}

	/** @param array<string,mixed> $row */
	private static function str( array $row, string $key ): string {
		$v = $row[ $key ] ?? '';
		return is_scalar( $v ) ? (string) $v : '';
	}

	/** @param array<string,mixed> $row */
	private static function num( array $row, string $key ): int {
		$v = $row[ $key ] ?? 0;
		return is_bool( $v ) ? (int) $v : ( is_numeric( $v ) ? (int) $v : 0 );
	}

	/**
	 * @param array<int,string> $args
	 * @return array<int,array<string,mixed>>
	 */
	private function setAsideRows( string $where, array $args ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE {$where} ORDER BY option_id ASC", ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$out  = array();
		foreach ( $rows as $row ) {
			$entry = maybe_unserialize( (string) $row['option_value'] );
			if ( is_array( $entry ) && isset( $entry['hash'], $entry['lang'], $entry['text'] ) ) {
				$entry['name'] = (string) $row['option_name'];
				$out[]         = $entry;
			}
		}
		return $out;
	}
}
