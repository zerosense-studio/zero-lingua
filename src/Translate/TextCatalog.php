<?php
/**
 * The texts of a theme or plugin for the texts editor, merged by core's entry key: the CATALOG
 * (scan() of its PHP and `wp.i18n` calls, a JSON file in TextPack::siteDir()), the language PACK
 * (WP_Translation_File) and the site's CORRECTIONS (Store\TextIndex). WP-admin only. A scan is
 * stepped (state in a non-autoloaded option): a plugin like WooCommerce is too big for one request.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Frontend\TextPack;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\TextIndex;
use ZeroLingua\Store\TranslationMemory;

final class TextCatalog {

	/**
	 * The translation functions, and where their arguments are: msgid, plural, context, domain
	 * (null when the function has none).
	 *
	 * @var array<string,array{0:int,1:?int,2:?int,3:int}>
	 */
	public const FUNCTIONS = array(
		'__'          => array( 0, null, null, 1 ),
		'_e'          => array( 0, null, null, 1 ),
		'esc_html__'  => array( 0, null, null, 1 ),
		'esc_html_e'  => array( 0, null, null, 1 ),
		'esc_attr__'  => array( 0, null, null, 1 ),
		'esc_attr_e'  => array( 0, null, null, 1 ),
		'_x'          => array( 0, null, 1, 2 ),
		'_ex'         => array( 0, null, 1, 2 ),
		'esc_html_x'  => array( 0, null, 1, 2 ),
		'esc_attr_x'  => array( 0, null, 1, 2 ),
		'_n'          => array( 0, 1, null, 3 ),
		'_nx'         => array( 0, 1, 3, 4 ),
		'_n_noop'     => array( 0, 1, null, 2 ),
		'_nx_noop'    => array( 0, 1, 2, 3 ),
	);

	/** The `wp.i18n` functions in JavaScript: msgid, plural, context, domain. */
	public const JS_FUNCTIONS = array(
		'__'  => array( 0, null, null, 1 ),
		'_x'  => array( 0, null, 1, 2 ),
		'_n'  => array( 0, 1, null, 3 ),
		'_nx' => array( 0, 1, 3, 4 ),
	);

	/** Directories a scan never walks. */
	private const SKIP_DIRS = array( 'node_modules', '.git', 'tests', 'test', 'vendor-bin' );

	/** Seconds a scan step may parse before it hands back. */
	public const STEP_BUDGET = 8.0;

	/** Rows per page of the editor's list. */
	public const PER_PAGE = 100;

	public function __construct(
		private readonly Registry $registry,
		private readonly TranslationMemory $tm,
		private readonly Hasher $hasher
	) {}

	// ---------------------------------------------------------------- domains ==

	/**
	 * The domains a site can correct: its active plugins and theme (with the text domain they
	 * declare), WordPress' own, and any other domain that already has corrections.
	 *
	 * @return list<array{domain:string,name:string,kind:string,path:string,version:string,corrected:bool,scanned:bool}>
	 */
	public function domains(): array {
		$out = array();
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = array_map( static fn( mixed $v ): string => is_scalar( $v ) ? (string) $v : '', (array) get_option( 'active_plugins', array() ) );
		foreach ( get_plugins() as $file => $data ) {
			if ( ! in_array( $file, $active, true ) ) {
				continue;
			}
			$slug   = explode( '/', (string) $file )[0];
			$domain = (string) ( $data['TextDomain'] ?? '' );
			$domain = '' !== $domain ? $domain : $slug;
			if ( 'zero-lingua' === $domain ) {
				continue;
			}
			$out[ $domain ] = array(
				'domain'  => $domain,
				'name'    => (string) ( $data['Name'] ?? $slug ),
				'kind'    => 'plugin',
				'path'    => str_contains( (string) $file, '/' ) ? WP_PLUGIN_DIR . '/' . $slug : WP_PLUGIN_DIR . '/' . $file,
				'version' => (string) ( $data['Version'] ?? '' ),
			);
		}
		$theme = wp_get_theme();
		foreach ( array_filter( array( $theme, $theme->parent() ) ) as $t ) {
			$domain = (string) $t->get( 'TextDomain' );
			$domain = '' !== $domain ? $domain : (string) $t->get_stylesheet();
			$out[ $domain ] = array(
				'domain'  => $domain,
				'name'    => (string) $t->get( 'Name' ),
				'kind'    => 'theme',
				'path'    => (string) $t->get_stylesheet_directory(),
				'version' => (string) $t->get( 'Version' ),
			);
		}
		$out['default'] = array(
			'domain'  => 'default',
			'name'    => 'WordPress',
			'kind'    => 'core',
			'path'    => '',
			'version' => (string) ( $GLOBALS['wp_version'] ?? '' ),
		);
		foreach ( TextIndex::domains() as $domain ) {
			$out[ $domain ] ??= array(
				'domain'  => $domain,
				'name'    => $domain,
				'kind'    => 'other',
				'path'    => '',
				'version' => '',
			);
		}
		$corrected = array_flip( TextIndex::domains() );
		$list      = array();
		foreach ( $out as $domain => $row ) {
			$list[] = $row + array(
				'corrected' => isset( $corrected[ $domain ] ),
				'scanned'   => null !== $this->catalogMeta( (string) $domain ),
			);
		}
		usort( $list, static fn( array $a, array $b ): int => array( (int) ! $a['corrected'], $a['name'] ) <=> array( (int) ! $b['corrected'], $b['name'] ) );
		return $list;
	}

	/** @return array{domain:string,name:string,kind:string,path:string,version:string}|null */
	public function domain( string $domain ): ?array {
		foreach ( $this->domains() as $row ) {
			if ( $row['domain'] === $domain ) {
				return $row;
			}
		}
		return null;
	}

	// ------------------------------------------------------------------- scan ==

	/**
	 * One step of the scan of $domain's code. Starts one when none is in progress (or $restart),
	 * and answers where it is; `done` when the catalog has been written.
	 *
	 * @return array{done:bool,files:int,scanned:int,found:int,error?:string}
	 */
	public function scanStep( string $domain, bool $restart = false, float $budget = self::STEP_BUDGET ): array {
		$info = $this->domain( $domain );
		if ( null === $info || '' === $info['path'] || ! is_dir( $info['path'] ) ) {
			return array(
				'done'    => true,
				'files'   => 0,
				'scanned' => 0,
				'found'   => 0,
				'error'   => 'There are no files to scan for this domain; its texts come from its language pack.',
			);
		}
		$option = Persisted::TEXT_SCAN_STEM . md5( $domain );
		$state  = $restart ? null : get_option( $option );
		if ( ! is_array( $state ) ) {
			$state = array(
				'files'   => self::files( $info['path'] ),
				'cursor'  => 0,
				'entries' => array(),
			);
		}
		$start = microtime( true );
		$files = (array) $state['files'];
		while ( $state['cursor'] < count( $files ) && ( microtime( true ) - $start ) < $budget ) {
			$file = (string) $files[ $state['cursor'] ];
			++$state['cursor'];
			$source = @file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- a file gone mid-scan is skipped.
			if ( false === $source ) {
				continue;
			}
			$found = str_ends_with( $file, '.php' ) ? self::fromPhp( $source, $domain ) : self::fromJs( $source, $domain );
			foreach ( $found as $key => $entry ) {
				$state['entries'][ $key ] = $entry;
			}
		}
		$done = $state['cursor'] >= count( $files );
		if ( $done ) {
			$this->writeCatalog( $domain, (string) $info['version'], array_values( $state['entries'] ) );
			delete_option( $option );
		} else {
			update_option( $option, $state, false );
		}
		return array(
			'done'    => $done,
			'files'   => count( $files ),
			'scanned' => (int) $state['cursor'],
			'found'   => count( $state['entries'] ),
		);
	}

	/**
	 * The files a scan reads under $dir: PHP, and JavaScript that is not a map or a minified
	 * copy of a file beside it.
	 *
	 * @return list<string>
	 */
	public static function files( string $dir ): array {
		$out = array();
		$it  = new \RecursiveIteratorIterator(
			new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
				static fn( \SplFileInfo $f ): bool => ! $f->isDir() || ! in_array( $f->getFilename(), self::SKIP_DIRS, true )
			)
		);
		foreach ( $it as $file ) {
			if ( ! $file instanceof \SplFileInfo ) {
				continue;
			}
			$path = $file->getPathname();
			if ( str_ends_with( $path, '.php' ) || ( str_ends_with( $path, '.js' ) && ! str_ends_with( $path, '.min.js' ) ) ) {
				$out[] = $path;
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * The texts one PHP source passes to a translation function under $domain, by core's entry key. Only literal
	 * strings: a variable is no text a catalog can know.
	 *
	 * @return array<string,array{0:string,1:string,2:?string}> key => [context, msgid, plural]
	 */
	public static function fromPhp( string $source, string $domain ): array {
		if ( ! str_contains( $source, $domain ) ) {
			return array();
		}
		$tokens = @token_get_all( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a file that does not parse yields what it can.
		$out    = array();
		$count  = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$t = $tokens[ $i ];
			if ( ! is_array( $t ) || T_STRING !== $t[0] || ! isset( self::FUNCTIONS[ $t[1] ] ) ) {
				continue;
			}
			$prev = self::neighbour( $tokens, $i, -1 );
			if ( is_array( $prev ) && in_array( $prev[0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NULLSAFE_OBJECT_OPERATOR ), true ) ) {
				continue;
			}
			$open = self::neighbourIndex( $tokens, $i, 1 );
			if ( null === $open || '(' !== $tokens[ $open ] ) {
				continue;
			}
			$args = self::phpArgs( $tokens, $open );
			$entry = self::entry( $args, self::FUNCTIONS[ $t[1] ], $domain );
			if ( null !== $entry ) {
				$out[ self::key( $entry[0], $entry[1] ) ] = $entry;
			}
		}
		return $out;
	}

	/**
	 * The texts one JavaScript source passes to `wp.i18n` under $domain. The same rule: literal
	 * strings only. Pure — unit-tested.
	 *
	 * @return array<string,array{0:string,1:string,2:?string}>
	 */
	public static function fromJs( string $source, string $domain ): array {
		if ( ! str_contains( $source, $domain ) ) {
			return array();
		}
		$out = array();
		// Bundled code calls through its import, `(0,o.__)(` or `Object(o.__)(`; a bare `obj.__(` is no call of ours.
		if ( ! preg_match_all( '/(?|(?<![\w$.])(?:i18n\.|wp\.i18n\.)?(__|_x|_nx|_n)|(?<=[\w$]\.)(__|_x|_nx|_n)\s*\))\s*\(/', $source, $m, PREG_OFFSET_CAPTURE ) ) {
			return $out;
		}
		foreach ( $m[1] as $k => [ $name, $at ] ) {
			$args  = self::jsArgs( $source, (int) $m[0][ $k ][1] + strlen( $m[0][ $k ][0] ) );
			$entry = self::entry( $args, self::JS_FUNCTIONS[ $name ], $domain );
			if ( null !== $entry ) {
				$out[ self::key( $entry[0], $entry[1] ) ] = $entry;
			}
		}
		return $out;
	}

	/** Core's entry key: «context\4msgid», or the msgid. */
	public static function key( string $context, string $msgid ): string {
		return '' === $context ? $msgid : $context . "\4" . $msgid;
	}

	/**
	 * @param list<?string>                         $args literal values, null for anything else
	 * @param array{0:int,1:?int,2:?int,3:int}      $at
	 * @return array{0:string,1:string,2:?string}|null
	 */
	private static function entry( array $args, array $at, string $domain ): ?array {
		[ $m, $p, $c, $d ] = $at;
		if ( ( $args[ $d ] ?? null ) !== $domain ) {
			return null;
		}
		$msgid = $args[ $m ] ?? null;
		if ( ! is_string( $msgid ) || '' === $msgid ) {
			return null;
		}
		$plural  = null === $p ? null : ( $args[ $p ] ?? null );
		$context = null === $c ? '' : ( $args[ $c ] ?? null );
		if ( ( null !== $p && ! is_string( $plural ) ) || ! is_string( $context ) ) {
			return null;
		}
		return array( $context, $msgid, $plural );
	}

	/**
	 * The arguments of a PHP call, each a literal string or null.
	 *
	 * @param array<int,mixed> $tokens
	 * @return list<?string>
	 */
	private static function phpArgs( array $tokens, int $open ): array {
		$args  = array();
		$parts = array();
		$depth = 0;
		$count = count( $tokens );
		for ( $j = $open + 1; $j < $count; $j++ ) {
			$t = $tokens[ $j ];
			if ( '(' === $t || '[' === $t || '{' === $t ) {
				++$depth;
			} elseif ( ')' === $t || ']' === $t || '}' === $t ) {
				if ( 0 === $depth ) {
					$args[] = self::literal( $parts );
					return $args;
				}
				--$depth;
			} elseif ( ',' === $t && 0 === $depth ) {
				$args[] = self::literal( $parts );
				$parts  = array();
				continue;
			}
			if ( is_array( $t ) && in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$parts[] = $t;
		}
		return $args;
	}

	/**
	 * One argument's tokens as a literal string, or null: a single quoted string (double-quoted
	 * only without interpolation).
	 *
	 * @param list<mixed> $parts
	 */
	private static function literal( array $parts ): ?string {
		if ( 1 !== count( $parts ) || ! is_array( $parts[0] ) || T_CONSTANT_ENCAPSED_STRING !== $parts[0][0] ) {
			return null;
		}
		$raw = (string) $parts[0][1];
		if ( "'" === $raw[0] ) {
			return str_replace( array( "\\\\", "\\'" ), array( '\\', "'" ), substr( $raw, 1, -1 ) );
		}
		return stripcslashes( substr( $raw, 1, -1 ) );
	}

	/**
	 * The arguments of a JavaScript call from $at (just after its parenthesis): each a string
	 * literal, or null for anything else.
	 *
	 * @return list<?string>
	 */
	private static function jsArgs( string $src, int $at ): array {
		$args  = array();
		$len   = strlen( $src );
		$depth = 0;
		$cur   = '';
		$lit   = null;
		$only  = true;
		for ( $i = $at; $i < $len; $i++ ) {
			$ch = $src[ $i ];
			if ( ( "'" === $ch || '"' === $ch || '`' === $ch ) ) {
				$q   = $ch;
				$buf = '';
				for ( ++$i; $i < $len && $src[ $i ] !== $q; $i++ ) {
					if ( '\\' === $src[ $i ] && $i + 1 < $len ) {
						++$i;
						$buf .= match ( $src[ $i ] ) {
							'n'     => "\n",
							't'     => "\t",
							default => $src[ $i ],
						};
						continue;
					}
					$buf .= $src[ $i ];
				}
				if ( 0 === $depth ) {
					$only = $only && null === $lit && '' === trim( $cur ) && ( '`' !== $q || ! str_contains( $buf, '${' ) );
					$lit  = $buf;
				}
				continue;
			}
			if ( '(' === $ch || '[' === $ch || '{' === $ch ) {
				++$depth;
			} elseif ( ')' === $ch || ']' === $ch || '}' === $ch ) {
				if ( 0 === $depth ) {
					$args[] = $only && '' === trim( $cur ) ? $lit : null;
					return $args;
				}
				--$depth;
			} elseif ( ',' === $ch && 0 === $depth ) {
				$args[] = $only && '' === trim( $cur ) ? $lit : null;
				$cur    = '';
				$lit    = null;
				$only   = true;
				continue;
			}
			if ( 0 === $depth ) {
				if ( null !== $lit && ! ctype_space( $ch ) ) {
					$only = false;
				}
				if ( null === $lit ) {
					$cur .= $ch;
				}
			} else {
				$only = false;
			}
			if ( $i - $at > 4000 ) {
				break; // a call that never closes is no call
			}
		}
		return $args;
	}

	/** @return non-empty-list<string> */
	private static function forms( mixed $text ): array {
		$list = is_array( $text )
			? array_values( array_map( static fn( mixed $v ): string => is_scalar( $v ) ? (string) $v : '', $text ) )
			: explode( "\0", is_scalar( $text ) ? (string) $text : '' );
		return array() === $list ? array( '' ) : $list;
	}

	/** @param array<int,mixed> $tokens */
	private static function neighbour( array $tokens, int $i, int $dir ): mixed {
		$j = self::neighbourIndex( $tokens, $i, $dir );
		return null === $j ? null : $tokens[ $j ];
	}

	/** @param array<int,mixed> $tokens */
	private static function neighbourIndex( array $tokens, int $i, int $dir ): ?int {
		for ( $j = $i + $dir; $j >= 0 && $j < count( $tokens ); $j += $dir ) {
			if ( ! is_array( $tokens[ $j ] ) || ! in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				return $j;
			}
		}
		return null;
	}

	// ---------------------------------------------------------------- catalog ==

	/** The catalog's file for a domain. */
	public static function catalogFile( string $domain ): string {
		return TextPack::siteDir() . '/catalog-' . preg_replace( '/[^A-Za-z0-9_-]/', '_', $domain ) . '-' . substr( md5( $domain ), 0, 8 ) . '.json';
	}

	/**
	 * @param list<array{0:string,1:string,2:?string}> $entries
	 */
	private function writeCatalog( string $domain, string $version, array $entries ): void {
		$dir = TextPack::siteDir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return;
		}
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions -- one file of ours, beside the compiled ones.
			self::catalogFile( $domain ),
			(string) wp_json_encode(
				array(
					'domain'  => $domain,
					'version' => $version,
					'at'      => time(),
					'entries' => $entries,
				)
			),
			LOCK_EX
		);
	}

	/** @return array{domain:string,version:string,at:int,entries:list<array{0:string,1:string,2:?string}>}|null */
	private function catalog( string $domain ): ?array {
		$file = self::catalogFile( $domain );
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $data ) || ! is_array( $data['entries'] ?? null ) ) {
			return null;
		}
		$entries = array();
		foreach ( $data['entries'] as $e ) {
			if ( is_array( $e ) ) {
				$entries[] = array(
					is_scalar( $e[0] ?? null ) ? (string) $e[0] : '',
					is_scalar( $e[1] ?? null ) ? (string) $e[1] : '',
					isset( $e[2] ) && is_scalar( $e[2] ) ? (string) $e[2] : null,
				);
			}
		}
		return array(
			'domain'  => is_scalar( $data['domain'] ?? null ) ? (string) $data['domain'] : $domain,
			'version' => is_scalar( $data['version'] ?? null ) ? (string) $data['version'] : '',
			'at'      => is_numeric( $data['at'] ?? null ) ? (int) $data['at'] : 0,
			'entries' => $entries,
		);
	}

	/** The plural msgid the scan found for $msgid, or null: what a plural correction's forms are checked against. */
	public function plural( string $domain, string $context, string $msgid ): ?string {
		foreach ( (array) ( $this->catalog( $domain )['entries'] ?? array() ) as $e ) {
			if ( $e[0] === $context && $e[1] === $msgid ) {
				return $e[2];
			}
		}
		return null;
	}

	/** @return array{version:string,at:int,count:int}|null */
	public function catalogMeta( string $domain ): ?array {
		return self::metaOf( $this->catalog( $domain ) );
	}

	/**
	 * catalogMeta() of a catalog already read.
	 *
	 * @param array{version:string,at:int,entries:list<mixed>}|null $data
	 * @return array{version:string,at:int,count:int}|null
	 */
	private static function metaOf( ?array $data ): ?array {
		return null === $data ? null : array(
			'version' => (string) $data['version'],
			'at'      => (int) $data['at'],
			'count'   => count( $data['entries'] ),
		);
	}

	// ----------------------------------------------------------------- entries ==

	/**
	 * The language pack of $domain in $lang's locale, as WordPress would find it: the plugins',
	 * themes' or core's directory under WP_LANG_DIR, or the plugin's or theme's own `languages`.
	 * Null when there is none.
	 */
	public function packFile( string $domain, string $lang ): ?string {
		$raw_locale = $this->registry->get( $lang )['locale'] ?? '';
		$locale     = is_scalar( $raw_locale ) ? (string) $raw_locale : '';
		if ( '' === $locale ) {
			return null;
		}
		$info  = $this->domain( $domain );
		$kind  = null === $info ? 'other' : $info['kind'];
		$bases = 'core' === $kind
			? array( WP_LANG_DIR . "/{$locale}" )
			: array( WP_LANG_DIR . "/plugins/{$domain}-{$locale}", WP_LANG_DIR . "/themes/{$domain}-{$locale}" );
		if ( null !== $info && '' !== $info['path'] ) {
			foreach ( array( '/languages/', '/lang/', '/i18n/languages/' ) as $sub ) {
				$bases[] = $info['path'] . $sub . ( 'theme' === $kind ? $locale : "{$domain}-{$locale}" );
			}
		}
		foreach ( $bases as $base ) {
			$pack = TextPack::pack( $domain, $base . '.mo', $locale );
			if ( null !== $pack ) {
				return $pack;
			}
		}
		return null;
	}

	/**
	 * The editor's rows for $domain in $lang: every text the catalog, the pack or a correction
	 * names, filtered, searched and paged.
	 *
	 * @param string $filter all | untranslated | corrected | draft | pack
	 * @return array{rows:list<array<string,mixed>>,total:int,counts:array<string,int>,nplurals:int,pack:bool,scanned:array{version:string,at:int,count:int}|null}
	 */
	public function entries( string $domain, string $lang, string $filter = 'all', string $search = '', int $page = 1 ): array {
		$built = $this->build( $domain, $lang, $filter, $search );
		$page  = max( 1, $page );
		return array(
			'rows'     => array_slice( $built['list'], ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE ),
			'total'    => count( $built['list'] ),
			'counts'   => $built['counts'],
			'nplurals' => $built['nplurals'],
			'pack'     => $built['pack'],
			'scanned'  => $built['scanned'],
		);
	}

	/**
	 * Every row of $domain in $lang that is not translated yet, unpaged — the AI's job — and the
	 * language's plural count, which the job writes its forms in.
	 *
	 * @return array{rows:list<array<string,mixed>>,nplurals:int}
	 */
	public function untranslated( string $domain, string $lang ): array {
		$built = $this->build( $domain, $lang, 'untranslated', '' );
		return array( 'rows' => $built['list'], 'nplurals' => $built['nplurals'] );
	}

	/**
	 * The filtered, searched, sorted list, built ONCE for whoever wants it whole (export, import,
	 * AI): per page it would re-read catalog, pack and corrections, and pages built apart could
	 * count a correction saved between them twice. usort() is stable, so the list IS the pages.
	 *
	 * @return array{list:list<array<string,mixed>>,counts:array<string,int>,nplurals:int,pack:bool,scanned:array{version:string,at:int,count:int}|null}
	 */
	private function build( string $domain, string $lang, string $filter, string $search ): array {
		$rows    = array();
		$catalog = $this->catalog( $domain );
		foreach ( (array) ( $catalog['entries'] ?? array() ) as $e ) {
			$rows[ self::key( (string) $e[0], (string) $e[1] ) ] = array(
				'context' => (string) $e[0],
				'msgid'   => (string) $e[1],
				'plural'  => isset( $e[2] ) ? (string) $e[2] : null,
				'pack'    => null,
			);
		}
		$nplurals  = 2;
		$pack_file = $this->packFile( $domain, $lang );
		if ( null !== $pack_file ) {
			$read = \WP_Translation_File::create( $pack_file );
			if ( false !== $read && null === $read->error() ) {
				foreach ( $read->entries() as $key => $text ) {
					$key = (string) $key;
					$nul = strpos( $key, "\0" );
					$one = false === $nul ? $key : substr( $key, 0, $nul );
					$ctx = '';
					$eot = strpos( $one, "\4" );
					if ( false !== $eot ) {
						$ctx = substr( $one, 0, $eot );
						$one = substr( $one, $eot + 1 );
					}
					$k           = self::key( $ctx, $one );
					$rows[ $k ]  = ( $rows[ $k ] ?? array(
						'context' => $ctx,
						'msgid'   => $one,
						'plural'  => false === $nul ? null : substr( $key, $nul + 1 ),
					) );
					// A plural's forms: a list, or (as core's readers keep them) one string joined by NUL.
					$forms              = self::forms( $text );
					$rows[ $k ]['pack'] = $forms[0];
					if ( count( $forms ) > 1 ) {
						$rows[ $k ]['forms'] = $forms;
					}
				}
				$header = (string) ( $read->headers()['plural-forms'] ?? '' );
				if ( 1 === preg_match( '/nplurals\s*=\s*(\d+)/', $header, $m ) ) {
					$nplurals = max( 1, (int) $m[1] );
				}
			}
		}
		// The corrections: every text of the domain the index names in this language.
		$index  = TextIndex::domain( $domain );
		$hashes = array();
		$ctxs   = array();
		foreach ( $index as $ctx => $texts ) {
			foreach ( $texts as $msgid => $langs ) {
				if ( isset( $langs[ $lang ] ) ) {
					$hashes[] = $this->hasher->hash( (string) $msgid );
					$ctxs[]   = TranslationMemory::gettextContext( $domain, (string) $ctx );
					$k        = self::key( (string) $ctx, (string) $msgid );
					$rows[ $k ] ??= array(
						'context' => (string) $ctx,
						'msgid'   => (string) $msgid,
						'plural'  => null,
						'pack'    => null,
					);
				}
			}
		}
		$stored = array() === $hashes ? array() : $this->tm->rows()->ownRows( $hashes, array_values( array_unique( $ctxs ) ) );
		$counts = array(
			'all'          => 0,
			'untranslated' => 0,
			'corrected'    => 0,
			'draft'        => 0,
			'pack'         => 0,
		);
		$needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( $search ) : strtolower( $search );
		$list   = array();
		foreach ( $rows as $key => $row ) {
			$fix = $stored[ TranslationMemory::gettextContext( $domain, $row['context'] ) . '|' . $this->hasher->hash( $row['msgid'] ) ][ $lang ] ?? null;
			$row['key']        = (string) $key;
			$row['correction'] = null === $fix ? null : array(
				'text'   => explode( "\0", (string) $fix['text'] )[0],
				'forms'  => explode( "\0", (string) $fix['text'] ),
				'review' => (string) $fix['review'],
				'origin' => (string) $fix['origin'],
			);
			$state = null !== $fix ? ( TranslationMemory::REVIEW_DRAFT === $fix['review'] ? 'draft' : 'corrected' ) : ( null !== $row['pack'] && '' !== $row['pack'] ? 'pack' : 'untranslated' );
			++$counts['all'];
			++$counts[ $state ];
			if ( 'all' !== $filter && $filter !== $state && ! ( 'corrected' === $filter && 'draft' === $state ) ) {
				continue;
			}
			if ( '' !== $needle ) {
				$hay = $row['msgid'] . "\n" . (string) $row['plural'] . "\n" . (string) $row['pack'] . "\n" . (string) ( $fix['text'] ?? '' ) . "\n" . $row['context'];
				$hay = function_exists( 'mb_strtolower' ) ? mb_strtolower( $hay ) : strtolower( $hay );
				if ( ! str_contains( $hay, $needle ) ) {
					continue;
				}
			}
			$row['state'] = $state;
			$list[]       = $row;
		}
		usort( $list, static fn( array $a, array $b ): int => strnatcasecmp( $a['msgid'], $b['msgid'] ) ?: strcmp( $a['context'], $b['context'] ) );
		return array(
			'list'     => $list,
			'counts'   => $counts,
			'nplurals' => $nplurals,
			'pack'     => null !== $pack_file,
			'scanned'  => self::metaOf( $catalog ),
		);
	}

	/**
	 * Every row of $domain in $lang, unpaged and unfiltered — for the export and the import.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function all( string $domain, string $lang ): array {
		return $this->build( $domain, $lang, 'all', '' )['list'];
	}
}
