<?php
/**
 * Compiles a domain's corrections into a copy of its translation file (`.l10n.php`, L17940, L17940), so a
 * corrected domain costs a gettext call what an uncorrected one does.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Store\ServingPack;

final class TextPack {

	/** Part of every file's key: bump it and every site compiles its files again. 3: sanitized (0.12.3). */
	public const FORMAT = 3;

	/** What TextGate serves with no pack: «one, or other». */
	public const PLURAL_FORMS = 'nplurals=2; plural=n != 1;';

	private ?bool $writable = null;

	/** A question the database left unanswered in this request: TextGate remembers it as «no corrections». */
	private bool $unanswered = false;

	public function __construct( private readonly string $dir ) {}

	/** This site's directory. */
	public static function siteDir(): string {
		$dir = rtrim( (string) WP_LANG_DIR, '/' ) . '/zero-lingua';
		return function_exists( 'is_multisite' ) && is_multisite() ? $dir . '/' . get_current_blog_id() : $dir;
	}

	public function dir(): string {
		return $this->dir;
	}

	/** Can a file be written here? Asked once per request, and the directory made on the way. */
	public function writable(): bool {
		if ( null === $this->writable ) {
			$this->writable = ( is_dir( $this->dir ) || wp_mkdir_p( $this->dir ) ) && wp_is_writable( $this->dir );
		}
		return $this->writable;
	}

	/**
	 * The file WordPress would load for (domain, locale) — the candidates load_textdomain()
	 * builds from $mofile, through the same two filters, in the same order — or null when
	 * none of them is a translation file core can read.
	 */
	public static function pack( string $domain, string $mofile, string $locale ): ?string {
		$format = apply_filters( 'translation_file_format', 'php', $domain ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core's filter.
		if ( ! in_array( $format, array( 'php', 'mo' ), true ) ) {
			$format = 'php';
		}
		$candidates = array();
		if ( 'mo' !== $format ) {
			$candidates[] = substr_replace( $mofile, ".l10n.{$format}", - strlen( '.mo' ) );
		}
		$candidates[] = $mofile;
		foreach ( $candidates as $file ) {
			$file = (string) apply_filters( 'load_translation_file', $file, $domain, $locale ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core's filter.
			$read = \WP_Translation_File::create( $file );
			if ( false !== $read && null === $read->error() ) {
				return $file;
			}
		}
		return null;
	}

	/**
	 * The compiled file for (domain, locale): the one already on disk, or one written now. Null when it could not
	 * be written — the caller loads the pack and serves the corrections some other way.
	 *
	 * @param int|string                     $stamp       the domain's stamp in this language (Store\TextIndex)
	 * @param callable():array<string,string> $corrections called only to write the file: core's
	 *                                                     entry key («context\4msgid», or the
	 *                                                     msgid) => the correction, forms joined by NUL
	 */
	public function compile( string $domain, string $locale, ?string $pack, int|string $stamp, callable $corrections ): ?string {
		$stem = self::stem( $domain, $locale, $pack );
		$file = $this->dir . '/' . $stem . $this->key( $domain, $locale, $pack, $stamp ) . '.l10n.php';
		$build = function () use ( $pack, $corrections ): ?string {
			$said = $this->ask( $corrections );
			$read = null !== $pack ? \WP_Translation_File::create( $pack ) : null;
			$own  = $read ? $read->entries() : array();
			if ( null === $said || false === $read || null !== $read?->error() ) {
				return null; // the database or the pack did not answer: no file says «none» for them
			}
			return self::export( self::merge( $own, $read?->headers() ?? array(), $said ) );
		};
		if ( is_readable( $file ) && null !== ServingPack::read( $file ) ) {
			$this->watch( $stem, $file, $build );
			return $file; // read first: WordPress loads it with no guard, and a damaged one would be a 500
		}
		$php = $this->writable() ? $build() : null;
		return null !== $php && $this->write( $file, $stem, $php ) ? $file : null;
	}

	/**
	 * The corrections of a domain with NO pack in this locale, from their compiled file — read with one include
	 * (opcached like any PHP) instead of the index and a query on every request. Written now when missing.
	 *
	 * @param int|string                      $stamp
	 * @param callable():array<string,string> $corrections called only to write the file
	 * @return array<string,string>|null
	 */
	public function packless( string $domain, string $locale, int|string $stamp, callable $corrections ): ?array {
		$stem = self::stem( $domain, $locale, null );
		$file = $this->dir . '/' . $stem . $this->key( $domain, $locale, null, $stamp ) . '.l10n.php';
		$read = is_readable( $file ) ? ServingPack::read( $file ) : null;
		$said = $read['messages'] ?? null;
		$build = function () use ( $corrections, &$data ): ?string {
			$data = $this->ask( $corrections );
			return null === $data ? null : self::export( array( 'messages' => $data, 'plural-forms' => self::PLURAL_FORMS ) );
		};
		if ( ! is_array( $said ) ) {
			$php = $this->writable() ? $build() : null;
			return null !== $php && $this->write( $file, $stem, $php ) ? $data : null;
		}
		$this->watch( $stem, $file, $build );
		return array_map( 'strval', $said );
	}

	/**
	 * The corrections in a fixed order, or null when the database did not answer.
	 *
	 * @param callable():array<string,string> $corrections
	 * @return array<string,string>|null
	 */
	private function ask( callable $corrections ): ?array {
		global $wpdb;
		if ( isset( $wpdb ) ) {
			$wpdb->last_error = '';
		}
		$said = $corrections();
		ksort( $said, SORT_STRING );
		$this->unanswered = $this->unanswered || '' !== (string) ( $wpdb->last_error ?? '' );
		return $this->unanswered ? null : $said;
	}

	/** ServingPack::watch(), but not from another site of the network: this directory is of the one that booted. */
	private function watch( string $stem, string $file, \Closure $now ): void {
		if ( self::siteDir() === $this->dir ) {
			ServingPack::watch( $this->dir, $stem, $file, $now );
		}
	}

	/** A file's key: the format, the domain, the locale, the pack's path, size and mtime, and the stamp. */
	private function key( string $domain, string $locale, ?string $pack, int|string $stamp ): string {
		$stat = null !== $pack ? @stat( $pack ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a pack gone between two calls is a miss, not a warning.
		return substr(
			md5(
				implode(
					"\0",
					array(
						(string) self::FORMAT,
						$domain,
						$locale,
						(string) $pack,
						false === $stat ? '' : $stat['size'] . ':' . $stat['mtime'],
						(string) $stamp,
					)
				)
			),
			0,
			16
		);
	}

	/**
	 * Write $contents to $file via a temp name and rename; false when the disk refused.
	 * Deletes same-stem siblings only once older than ServingPack::STALE: an older-stamp request may
	 * compile after a newer file exists, and deleting that one would serve untranslated.
	 */
	private function write( string $file, string $stem, string $contents ): bool {
		if ( ! ServingPack::put( $file, $contents ) ) {
			return false;
		}
		ServingPack::looked( $this->dir, $stem );
		ServingPack::prune( $this->dir . '/' . $stem . '*.l10n.php*', $file );
		return true;
	}

	/**
	 * The pack's entries with the corrections written over them, and its headers. A plural may be keyed «singular»
	 * (.mo) or «singular NUL plural» (.po), and core tries the second first: a corrected singular replaces both.
	 *
	 * @param array<mixed>         $entries as WP_Translation_File::entries() hands them (text
	 *                                     per key, forms joined by NUL)
	 * @param array<mixed>         $headers lower-cased, as WP_Translation_File hands them
	 * @param array<string,string> $corrections
	 * @return array<string,mixed>
	 */
	public static function merge( array $entries, array $headers, array $corrections ): array {
		foreach ( $entries as $key => $unused ) {
			$key = (string) $key;
			$nul = strpos( $key, "\0" );
			if ( false !== $nul && isset( $corrections[ substr( $key, 0, $nul ) ] ) ) {
				$entries[ $key ] = $corrections[ substr( $key, 0, $nul ) ];
			}
		}
		foreach ( $corrections as $key => $text ) {
			$entries[ (string) $key ] = $text;
		}
		if ( ! isset( $headers['plural-forms'] ) ) {
			$headers['plural-forms'] = self::PLURAL_FORMS;
		}
		unset( $headers['messages'] );
		return array_merge( $headers, array( 'messages' => $entries ) );
	}

	/**
	 * Core's `.l10n.php` format: a PHP file that returns the array.
	 *
	 * @param array<int|string,mixed> $data
	 */
	public static function export( array $data ): string {
		return '<?php' . PHP_EOL . 'return ' . var_export( $data, true ) . ';' . PHP_EOL; // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- the file format.
	}

	/**
	 * Delete the files of every domain not in $domains — the ones whose last correction
	 * went. A domain that still has corrections keeps its files; compile() replaces those.
	 *
	 * @param string[] $domains
	 */
	public function sweep( array $domains ): void {
		if ( ! is_dir( $this->dir ) ) {
			return;
		}
		$keep = array();
		foreach ( $domains as $domain ) {
			$keep[ self::safe( (string) $domain ) ] = true;
		}
		foreach ( (array) glob( $this->dir . '/*.l10n.php' ) as $file ) {
			$name = is_string( $file ) ? basename( $file ) : '';
			$dot  = strpos( $name, '.' );
			if ( false !== $dot && ! isset( $keep[ substr( $name, 0, $dot ) ] ) ) {
				wp_delete_file( (string) $file );
			}
		}
	}

	/**
	 * «domain.locale.pack.» — the part of a file's name every version of it shares. The pack
	 * is in it because one (domain, locale) can load two files (core's `ms-<locale>.mo`, a
	 * custom translation over a pack); replacing one must not delete the other. No pack is `0`.
	 */
	private static function stem( string $domain, string $locale, ?string $pack ): string {
		return self::safe( $domain ) . '.' . self::safe( $locale ) . '.' . ( null === $pack ? '0' : substr( md5( $pack ), 0, 8 ) ) . '.';
	}

	/**
	 * A name part with no dot and nothing a path would read — and, when something had to be
	 * replaced, a hash of the original, so «a.b» and «a_b» never share a stem.
	 */
	private static function safe( string $part ): string {
		$safe = (string) preg_replace( '/[^A-Za-z0-9_-]/', '_', $part );
		return $safe === $part ? $part : $safe . '_' . substr( md5( $part ), 0, 6 );
	}
}
