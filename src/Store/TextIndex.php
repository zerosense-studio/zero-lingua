<?php
/**
 * Where the corrected texts are recorded: a small autoloaded summary (Persisted::TEXT_GATE:
 * gettext domain => lang => stamp, and group strings), and one non-autoloaded index per text
 * domain (`zl_text_idx_<md5(domain)>`), read only where the domain is served through the
 * filters or its compiled file is written. The stamp moves on every write to a (domain,
 * language), so a compiled file (Frontend\TextPack) is never stale.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;

final class TextIndex {

	public const SUMMARY = Persisted::TEXT_GATE;

	/** The stem of every domain's index option. */
	public const DOMAIN_PREFIX = Persisted::TEXT_INDEX_STEM;

	public const VERSION = 2;

	/** The option that holds a domain's index. */
	public static function optionFor( string $domain ): string {
		return self::DOMAIN_PREFIX . md5( $domain );
	}

	/**
	 * The summary, normalized: every level that is not what it should be dropped.
	 *
	 * @return array{gettext:array<string,array<string,int>>,group:array<string,array<string,array<string,int>>>}
	 */
	public static function summary(): array {
		$stored = get_option( self::SUMMARY );
		$stored = is_array( $stored ) ? $stored : array();
		$out    = array(
			'gettext' => array(),
			'group'   => self::groups( $stored['group'] ?? null ),
		);
		foreach ( is_array( $stored['gettext'] ?? null ) ? $stored['gettext'] : array() as $domain => $langs ) {
			$out['gettext'][ (string) $domain ] = array();
			foreach ( is_array( $langs ) ? $langs : array() as $lang => $stamp ) {
				if ( is_int( $stamp ) || ctype_digit( (string) $stamp ) ) {
					$out['gettext'][ (string) $domain ][ (string) $lang ] = (int) $stamp;
				}
			}
		}
		return $out;
	}

	/**
	 * One domain's index: gettext context => msgid => lang => 1|0.
	 *
	 * @return array<string,array<string,array<string,int>>>
	 */
	public static function domain( string $domain ): array {
		$stored = get_option( self::optionFor( $domain ) );
		return is_array( $stored ) && is_array( $stored['texts'] ?? null ) ? self::texts( $stored['texts'] ) : array();
	}

	/**
	 * Every correction recorded, in the first shape's tree — for the listing, the command
	 * line and the checks, never for serving.
	 *
	 * @return array{gettext:array<string,array<string,array<string,array<string,int>>>>,group:array<string,array<string,array<string,int>>>}
	 */
	public static function full(): array {
		$summary = self::summary();
		$out     = array(
			'gettext' => array(),
			'group'   => $summary['group'],
		);
		foreach ( array_keys( $summary['gettext'] ) as $domain ) {
			$texts = self::domain( (string) $domain );
			if ( array() !== $texts ) {
				$out['gettext'][ (string) $domain ] = $texts;
			}
		}
		return $out;
	}

	/** Put $lang of one text at $served (1 serves, 0 stored only), or take it out (null). A gettext write always moves the domain's stamp. */
	public static function mark( string $kind, string $scope, string $context, string $key, string $lang, ?int $served ): bool {
		$out  = false;
		$mark = static function () use ( &$out, $kind, $scope, $context, $key, $lang, $served ): void {
			$out = self::markNow( $kind, $scope, $context, $key, $lang, $served );
		};
		Lock::around( 'zl_text_index_', $mark );
		return $out;
	}

	private static function markNow( string $kind, string $scope, string $context, string $key, string $lang, ?int $served ): bool {
		self::fresh( self::SUMMARY );
		$summary = self::summary();
		if ( 'group' === $kind ) {
			$before = $summary['group'];
			if ( null === $served ) {
				unset( $summary['group'][ $scope ][ $key ][ $lang ] );
			} else {
				$summary['group'][ $scope ][ $key ][ $lang ] = $served;
			}
			$summary['group'] = self::prune( $summary['group'] );
			if ( $summary['group'] === $before ) {
				return false;
			}
			self::writeSummary( $summary );
			return true;
		}
		self::fresh( self::optionFor( $scope ) );
		$texts  = self::domain( $scope );
		$before = $texts;
		if ( null === $served ) {
			unset( $texts[ $context ][ $key ][ $lang ] );
		} else {
			$texts[ $context ][ $key ][ $lang ] = $served;
		}
		$texts = self::prune( $texts );
		if ( $texts === $before && null === $served ) {
			return false;
		}
		self::writeDomain( $scope, $texts, $summary );
		return true;
	}

	/**
	 * Write a whole tree in the first shape — the migration's, and the unit tests' way to
	 * set a site up.
	 *
	 * @param array<mixed> $tree gettext => domain => ctx => msgid => lang => 1|0, group => …
	 */
	public static function store( array $tree ): void {
		$summary = array(
			'gettext' => array(),
			'group'   => self::groups( $tree['group'] ?? null ),
		);
		foreach ( self::legacyTree( $tree + array( 'v' => 0 ) ) as $domain => $texts ) {
			self::writeDomain( (string) $domain, $texts, $summary, false );
		}
		self::writeSummary( $summary );
	}

	/** Somebody else wrote the corrections' rows (PackLook::expire()): the compiled file of every domain is of before. */
	public static function restamp(): void {
		if ( array() === self::domains() ) {
			return;
		}
		Lock::around(
			'zl_text_index_',
			static function (): void {
				self::fresh( self::SUMMARY );
				$summary            = self::summary();
				$summary['gettext'] = array_map( static fn( array $line ): array => array_fill_keys( array_keys( $line ), self::stamp( $line ) ), $summary['gettext'] );
				self::writeSummary( $summary );
			}
		);
	}

	/**
	 * The domains with an index of their own on this site, from the summary.
	 *
	 * @return list<string>
	 */
	public static function domains(): array {
		return array_map( 'strval', array_keys( self::summary()['gettext'] ) );
	}

	// ---------------------------------------------------------------- writing ==

	/** Drop this process's copy of one option row so get_option()/update_option() read it as it is now. */
	private static function fresh( string $option ): void {
		wp_cache_delete( $option, 'options' );
		$absent = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $absent ) && isset( $absent[ $option ] ) ) {
			$shared = wp_cache_get( 'notoptions', 'options', true );
			if ( ! is_array( $shared ) ) {
				// Nothing shared to read it off (flushed, evicted, the backend down), and a
				// forced miss leaves this process's copy in place: dropped, or the option would
				// still read as absent and the mark rebuild the index from nothing over its row.
				wp_cache_delete( 'notoptions', 'options' );
			} elseif ( isset( $shared[ $option ] ) ) {
				unset( $shared[ $option ] );
				wp_cache_set( 'notoptions', $shared, 'options' );
			}
		}
		$all = wp_cache_get( 'alloptions', 'options' );
		if ( ! is_array( $all ) || ! array_key_exists( $option, $all ) ) {
			return;
		}
		// The shared copy BEFORE the row: a summary another process writes between the two
		// then lands in this read of the row, never under it.
		$all = wp_cache_get( 'alloptions', 'options', true );
		if ( ! is_array( $all ) ) {
			wp_cache_delete( 'alloptions', 'options' );
			return;
		}
		if ( ! array_key_exists( $option, $all ) ) {
			return; // not autoloaded as every process sees it: get_option() reads the row by name
		}
		global $wpdb;
		$now = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( null === $now && '' !== (string) $wpdb->last_error ) {
			return;
		}
		if ( null === $now ) {
			unset( $all[ $option ] );
		} else {
			$all[ $option ] = $now;
		}
		wp_cache_set( 'alloptions', $all, 'options' );
	}

	/**
	 * Write a domain's index and its line of the summary. A domain left with nothing is
	 * removed from both.
	 *
	 * @param array<string,array<string,array<string,int>>>                                                 $texts
	 * @param array{gettext:array<string,array<string,int>>,group:array<string,array<string,array<string,int>>>} $summary in and out
	 */
	private static function writeDomain( string $domain, array $texts, array &$summary, bool $write_summary = true ): void {
		$old    = $summary['gettext'][ $domain ] ?? array();
		$langs  = array();
		foreach ( $texts as $by_msgid ) {
			foreach ( $by_msgid as $by_lang ) {
				foreach ( $by_lang as $lang => $served ) {
					if ( 1 === $served ) {
						$langs[ $lang ] = true;
					}
				}
			}
		}
		$line  = array();
		$stamp = self::stamp( $old );
		foreach ( array_keys( $langs ) as $lang ) {
			// A new stamp for every language this domain serves in: any change to the domain
			// may change its compiled file in every one of them, and a stamp costs nothing.
			$line[ (string) $lang ] = $stamp;
		}
		if ( array() === $texts ) {
			delete_option( self::optionFor( $domain ) );
			unset( $summary['gettext'][ $domain ] );
		} else {
			// NOT autoloaded: see the class docblock.
			update_option(
				self::optionFor( $domain ),
				array(
					'domain' => $domain,
					'texts'  => $texts,
				),
				false
			);
			$summary['gettext'][ $domain ] = $line;
		}
		if ( $write_summary ) {
			self::writeSummary( $summary );
		}
	}

	/** @param array<mixed> $summary */
	private static function writeSummary( array $summary ): void {
		// AUTOLOADED, explicitly: read on every request, and a row created here before any
		// front-end request seeded it must not be born with WordPress' «auto».
		update_option(
			self::SUMMARY,
			array(
				'v'       => self::VERSION,
				'gettext' => $summary['gettext'] ?? array(),
				'group'   => $summary['group'] ?? array(),
			),
			true
		);
	}

	/**
	 * A stamp newer than every stamp this domain carried: milliseconds, or one more than the
	 * newest when two writes land in the same millisecond.
	 *
	 * @param array<string,int> $old
	 */
	private static function stamp( array $old ): int {
		$now = (int) floor( microtime( true ) * 1000 );
		return array() === $old ? $now : max( $now, max( $old ) + 1 );
	}

	// ---------------------------------------------------------------- reading ==

	/**
	 * The first shape's gettext tree, every level checked.
	 *
	 * @param array<mixed> $stored
	 * @return array<string,array<string,array<string,array<string,int>>>>
	 */
	private static function legacyTree( array $stored ): array {
		$out = array();
		foreach ( is_array( $stored['gettext'] ?? null ) ? $stored['gettext'] : array() as $domain => $contexts ) {
			$texts = self::texts( $contexts );
			if ( array() !== $texts ) {
				$out[ (string) $domain ] = $texts;
			}
		}
		return $out;
	}

	/**
	 * @param mixed $contexts
	 * @return array<string,array<string,array<string,int>>>
	 */
	private static function texts( $contexts ): array {
		$out = array();
		foreach ( is_array( $contexts ) ? $contexts : array() as $ctx => $texts ) {
			foreach ( is_array( $texts ) ? $texts : array() as $msgid => $langs ) {
				if ( is_array( $langs ) && array() !== $langs ) {
					$out[ (string) $ctx ][ (string) $msgid ] = array_map( 'intval', $langs );
				}
			}
		}
		return $out;
	}

	/**
	 * @param mixed $groups
	 * @return array<string,array<string,array<string,int>>>
	 */
	private static function groups( $groups ): array {
		$out = array();
		foreach ( is_array( $groups ) ? $groups : array() as $group => $texts ) {
			foreach ( is_array( $texts ) ? $texts : array() as $skeleton => $langs ) {
				if ( is_array( $langs ) && array() !== $langs ) {
					$out[ (string) $group ][ (string) $skeleton ] = array_map( 'intval', $langs );
				}
			}
		}
		return $out;
	}

	/**
	 * Drop every array level left empty.
	 *
	 * @param array<string,array<string,array<string,int>>> $tree
	 * @return array<string,array<string,array<string,int>>>
	 */
	private static function prune( array $tree ): array {
		foreach ( $tree as $k1 => $b1 ) {
			foreach ( $b1 as $k2 => $b2 ) {
				if ( array() === $b2 ) {
					unset( $b1[ $k2 ] );
				}
			}
			if ( array() === $b1 ) {
				unset( $tree[ $k1 ] );
			} else {
				$tree[ $k1 ] = $b1;
			}
		}
		return $tree;
	}
}
