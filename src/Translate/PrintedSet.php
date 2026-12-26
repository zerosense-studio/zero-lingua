<?php
/**
 * WHAT A PAGE PRINTS, the one list every count of a page reads (L25803, «una sola cuenta», Marco 23-10):
 * the editor's own request measures it (Frontend\PrintedPage, the chip) and keeps it here, per language,
 * on the page (`_zl_printed`, like `_zl_shown`); the console, wp-admin and «all texts» read it back.
 * A page nobody has looked at yet has no list: its own text stands in, and the surfaces say so.
 *
 * @package ZeroLingua\Translate
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

final class PrintedSet {

	public const META   = '_zl_printed';
	public const SHARED = 'zl_shared_printed';

	/** Postmeta rows scanned per query when building shared() (keeps peak RAM bounded on large sites). */
	private const SHARED_BATCH = 200;

	/**
	 * Keep what this request printed in $lang: hash => where it comes from ('' the post's, 'form', 't:<template
	 * id>', 'slot', 'nav', 'site'), and the post's own rows then, to correct the list after an edit.
	 *
	 * @param array<string,string> $printed
	 * @param string[]             $own
	 */
	public static function record( int $post_id, string $lang, array $printed, array $own ): bool {
		if ( $post_id <= 0 || '' === $lang ) {
			return false;
		}
		$all = self::stored( $post_id );
		$row = array( 'h' => $printed, 'own' => array_values( $own ) );
		if ( ( $all[ $lang ] ?? null ) === $row && array_key_last( $all ) === $lang ) {
			return false;
		}
		$prev_last    = array() === $all ? array() : self::sharedOnly( (array) ( end( $all )['h'] ?? array() ) );
		$prev_lang    = isset( $all[ $lang ] ) ? self::sharedOnly( (array) ( $all[ $lang ]['h'] ?? array() ) ) : null;
		$new_shared   = self::sharedOnly( $printed );
		$shared_moved = ( null === $prev_lang && array() !== $new_shared )
			|| ( null !== $prev_lang && $prev_lang !== $new_shared )
			|| ( array() !== $all && $prev_last !== $new_shared );
		unset( $all[ $lang ] );
		$all[ $lang ] = $row;   // last = the latest measured, the one a language never looked at borrows
		$wrote = (bool) update_post_meta( $post_id, self::META, $all );
		if ( $shared_moved ) {
			delete_transient( self::SHARED );   // after the write: a read in between would cache the old list
		}
		return $wrote;
	}

	/**
	 * What the page prints in $lang, hash => origin; null while it has never been looked at. A language not looked
	 * at yet borrows the latest one measured (the chip counts every language off one page, too).
	 *
	 * @param string[] $own the post's rows now (Status::postHashes())
	 * @return array<string,string>|null
	 */
	public static function of( int $post_id, string $lang, array $own ): ?array {
		$all = self::stored( $post_id );
		$row = $all[ $lang ] ?? ( array() === $all ? null : end( $all ) );
		if ( ! is_array( $row ) || ! is_array( $row['h'] ?? null ) ) {
			return null;
		}
		$then = array_flip( array_map( 'strval', (array) ( $row['own'] ?? array() ) ) );
		$now  = array_flip( array_map( 'strval', $own ) );
		$out  = array();
		foreach ( $row['h'] as $hash => $from ) {
			if ( '' !== $from || ! isset( $then[ (string) $hash ] ) || isset( $now[ (string) $hash ] ) ) {
				$out[ (string) $hash ] = (string) $from;
			}
		}
		return $out + array_fill_keys( array_keys( array_diff_key( $now, $then ) ), '' );
	}

	/**
	 * The rows a page is counted on in $lang: what it prints, or its own text while it has never been
	 * looked at — and which of the two it is.
	 *
	 * @param string[] $own
	 * @return array{0:string[],1:bool} the hashes, and whether they were measured
	 */
	public static function hashesFor( int $post_id, string $lang, array $own ): array {
		$printed = self::of( $post_id, $lang, $own );
		return null === $printed ? array( $own, false ) : array( array_map( 'strval', array_keys( $printed ) ), true );
	}

	/**
	 * «all texts» of a page (L25803): what it prints, hash => where from in words ('' the post's), and
	 * the post's rows it does not print as false (listed, never counted); null while never looked at.
	 *
	 * @param string[] $own
	 * @return array<string,string|false>|null
	 */
	public static function listed( int $post_id, string $lang, array $own ): ?array {
		$printed = self::of( $post_id, $lang, $own );
		return null === $printed ? null : array_map( array( self::class, 'label' ), $printed ) + array_fill_keys( array_map( 'strval', $own ), false );
	}

	/**
	 * THE CONSOLE'S «shared texts» (L26119): what published pages print from elsewhere (an origin: menu, template,
	 * site-wide, form) in the languages $langs, by of()'s rule among the lists of $enabled (its own list, else the
	 * latest measured), once; how many pages print one, and the origins found. Scanned in keyset batches and kept
	 * until a page's shared hashes or the published set changes.
	 *
	 * @param string[] $enabled every language on, the default one too (a page may only have its list)
	 * @param string[] $langs   the ones counted: the non-default among them
	 * @return array{enabled:string[],langs:string[],hashes:string[],pages:int,from:string[]}
	 */
	public static function shared( array $enabled, array $langs ): array {
		$got = get_transient( self::SHARED );
		if ( is_array( $got )
			&& ( $got['langs'] ?? null ) === $langs
			&& ( $got['enabled'] ?? null ) === $enabled
			&& is_array( $got['hashes'] ?? null )
			&& is_int( $got['pages'] ?? null )
			&& is_array( $got['from'] ?? null )
		) {
			$to_str = static fn( mixed $v ): string => is_scalar( $v ) ? (string) $v : '';
			return array(
				'enabled' => $enabled,
				'langs'   => $langs,
				'hashes'  => array_values( array_map( $to_str, $got['hashes'] ) ),
				'pages'   => $got['pages'],
				'from'    => array_values( array_map( $to_str, $got['from'] ) ),
			);
		}
		global $wpdb;
		$by    = array();
		$from  = array();
		$pages = 0;
		$after = 0;
		do {
			$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT m.meta_id, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_status = 'publish' WHERE m.meta_key = %s AND m.meta_id > %d ORDER BY m.meta_id ASC LIMIT %d",
					self::META,
					$after,
					self::SHARED_BATCH
				),
				ARRAY_A
			);
			foreach ( $rows as $item ) {
				$after = (int) $item['meta_id'];
				$all   = array_intersect_key( (array) maybe_unserialize( $item['meta_value'] ), array_flip( $enabled ) );   // a language off measures nothing
				$mine  = false;
				foreach ( array() === $all ? array() : $langs as $code ) {
					$row   = $all[ $code ] ?? end( $all );
					$out   = self::sharedOnly( is_array( $row ) && is_array( $row['h'] ?? null ) ? $row['h'] : array() );
					$mine  = $mine || array() !== $out;
					$by   += $out;
					$from += array_flip( $out );
				}
				$pages += $mine ? 1 : 0;
			}
			if ( is_object( $wpdb ) && method_exists( $wpdb, 'flush' ) ) {
				$wpdb->flush();
			}
		} while ( count( $rows ) === self::SHARED_BATCH );
		$out = array( 'enabled' => $enabled, 'langs' => $langs, 'hashes' => array_map( 'strval', array_keys( $by ) ), 'pages' => $pages, 'from' => array_map( 'strval', array_keys( $from ) ) );
		set_transient( self::SHARED, $out, DAY_IN_SECONDS );
		return $out;
	}

	/**
	 * @param array<mixed> $printed
	 * @return array<string,string>
	 */
	private static function sharedOnly( array $printed ): array {
		$out = array();
		foreach ( $printed as $hash => $from ) {
			$origin = is_scalar( $from ) ? (string) $from : '';
			if ( '' !== $origin ) {
				$out[ (string) $hash ] = $origin;
			}
		}
		return $out;
	}

	/** shared() forgets when a page enters or leaves the published set, or a published one goes (not a revision, a draft). */
	public static function watch(): void {
		add_action( 'transition_post_status', static fn( string $to, string $was ) => self::forget( $to !== $was && in_array( 'publish', array( $to, $was ), true ) ), 10, 2 );
		add_action( 'deleted_post', static fn( int $id, $post ) => self::forget( 'publish' === ( $post?->post_status ?? '' ) ), 10, 2 );
	}

	private static function forget( bool $moved = true ): void {
		if ( $moved ) {
			delete_transient( self::SHARED );
		}
	}

	/**
	 * Remove dropped hashes (e.g. machine names purged by Seam\StaleSweep) from every stored
	 * `_zl_printed` map so pages that are not re-rendered (or redirect) stop counting them.
	 *
	 * @param string[] $hashes
	 * @return int number of posts whose `_zl_printed` was updated
	 */
	public static function forgetHashes( array $hashes ): int {
		$drop = array_fill_keys( array_values( array_unique( array_filter( array_map( 'strval', $hashes ) ) ) ), true );
		if ( array() === $drop || ! function_exists( 'update_post_meta' ) ) {
			return 0;
		}
		global $wpdb;
		if ( '' === (string) $wpdb->postmeta ) {
			return 0;
		}
		$updated = 0;
		$after   = 0;
		do {
			$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id ASC LIMIT %d",
					self::META,
					$after,
					self::SHARED_BATCH
				),
				ARRAY_A
			);
			foreach ( $rows as $item ) {
				$after = (int) ( $item['meta_id'] ?? 0 );
				$pid   = (int) ( $item['post_id'] ?? 0 );
				$all   = maybe_unserialize( $item['meta_value'] ?? '' );
				if ( $pid <= 0 || ! is_array( $all ) ) {
					continue;
				}
				$changed = false;
				foreach ( $all as $lang => $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					if ( is_array( $row['h'] ?? null ) ) {
						$before = count( $row['h'] );
						$row['h'] = array_diff_key( $row['h'], $drop );
						if ( count( $row['h'] ) !== $before ) {
							$changed = true;
						}
					}
					if ( is_array( $row['own'] ?? null ) ) {
						$before     = count( $row['own'] );
						$row['own'] = array_values( array_filter( $row['own'], static fn( $h ): bool => ! isset( $drop[ (string) $h ] ) ) );
						if ( count( $row['own'] ) !== $before ) {
							$changed = true;
						}
					}
					$all[ $lang ] = $row;
				}
				if ( $changed ) {
					update_post_meta( $pid, self::META, $all );
					++$updated;
				}
			}
			if ( is_object( $wpdb ) && method_exists( $wpdb, 'flush' ) ) {
				$wpdb->flush();
			}
		} while ( count( $rows ) === self::SHARED_BATCH );
		if ( $updated > 0 ) {
			self::forget( true );
		}
		return $updated;
	}

	/**
	 * The rows a page prints from elsewhere in $lang (shared()), what its chip says «N shared · fix once» of.
	 *
	 * @param string[] $own
	 * @return string[]
	 */
	public static function sharedOf( int $post_id, string $lang, array $own ): array {
		return array_map( 'strval', array_keys( array_filter( self::of( $post_id, $lang, $own ) ?? array(), static fn( string $from ): bool => '' !== $from ) ) );
	}

	/** Where a printed row comes from, in the editor's words: «header», «site-wide», «menu», «form»; '' for the post's own. */
	public static function label( string $from ): string {
		if ( str_starts_with( $from, 't:' ) ) {
			return strtolower( wp_strip_all_tags( get_the_title( (int) substr( $from, 2 ) ) ) );
		}
		return match ( $from ) {
			'site', 'slot' => __( 'site-wide', 'zero-lingua' ),
			'nav'   => __( 'menu', 'zero-lingua' ),
			'form'  => __( 'form', 'zero-lingua' ),
			default => '',
		};
	}

	/** @return array<string,array{h:array<string,string>,own:string[]}> */
	private static function stored( int $post_id ): array {
		$all = get_post_meta( $post_id, self::META, true );
		return is_array( $all ) ? $all : array();
	}
}
