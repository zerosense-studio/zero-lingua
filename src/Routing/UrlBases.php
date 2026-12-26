<?php
/**
 * Per-language URL bases (taxonomy, CPT, author, search, permalink front, Woo endpoints), stored by KIND (kind
 * => lang => base; source bases always asked of WordPress); a v1 option is expanded in memory (expandV1()).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Registry;

final class UrlBases {

	private const OPTION = Persisted::URL_BASES;

	public const FRONT  = 'front';
	public const AUTHOR = 'author';
	public const SEARCH = 'search';

	/**
	 * The groups whose base the DEFAULT language may translate: the ones WordPress (and WooCommerce) register from
	 * arguments a filter can reach.
	 */
	public const DEFAULT_GROUPS = array( 'post', 'archive', 'tax', 'endpoint' );

	/** Groups whose address a visitor lands on as a listing — two may not share one. */
	private const ARCHIVE_GROUPS = array( 'archive', 'tax', 'author', 'search' );

	private const KIND_PATTERN = '#^(?:front|author|search|(?:post|archive|tax|endpoint|segment):\S+)$#';

	/**
	 * The base each kind had BEFORE this plugin changed its registration, for the request: DefaultBases (post
	 * types, taxonomies) and Woo\Endpoints (query vars) write it from inside the registration filters.
	 *
	 * @var array<string,string>
	 */
	private static array $originals = array();

	/** @var array<string,array<string,string>>|null option cache (kind => lang => base). */
	private ?array $cells = null;

	/** @var array<string,array{group:string,name:string,base:string,original:string,label:string,derived:bool}>|null */
	private ?array $table = null;

	/** What the memoized $table was read under — see registrationKey(). */
	private string $table_key = '';

	/** @var array<string,string>|null the default language's applied cells, see activeDefaults(). */
	private ?array $active = null;

	/** @var array<string,array<string,string>> per-lang cellsOf() and pre-sorted walk/reversed maps. */
	private array $walk_memo = array();

	private ?\Closure $reader;

	/**
	 * @param callable|null $kinds    returns the kinds table (see kinds()); null reads WordPress
	 * @param Registry|null $registry the language registry; null builds one on first use
	 */
	public function __construct( ?callable $kinds = null, private ?Registry $registry = null ) {
		$this->reader = null === $kinds ? null : \Closure::fromCallable( $kinds );
	}

	// --- kinds -------------------------------------------------------------------

	public static function postKind( string $post_type ): string {
		return 'post:' . $post_type;
	}

	public static function archiveKind( string $post_type ): string {
		return 'archive:' . $post_type;
	}

	public static function taxKind( string $taxonomy ): string {
		return 'tax:' . $taxonomy;
	}

	public static function endpointKind( string $key ): string {
		return 'endpoint:' . $key;
	}

	public static function isKind( string $kind ): bool {
		return 1 === preg_match( self::KIND_PATTERN, $kind );
	}

	/** `post:product` → `post`; `front` → `front`. */
	public static function groupOf( string $kind ): string {
		$colon = strpos( $kind, ':' );
		return false === $colon ? $kind : substr( $kind, 0, $colon );
	}

	/** `post:product` → `product`; `front` → ''. */
	public static function nameOf( string $kind ): string {
		$colon = strpos( $kind, ':' );
		return false === $colon ? '' : substr( $kind, $colon + 1 );
	}

	/** Record the base a registration filter replaced (see $originals). */
	public static function rememberOriginal( string $kind, string $original ): void {
		self::$originals[ $kind ] = $original;
	}

	/** Forget every recorded original — a new request, or a test. */
	public static function forgetOriginals(): void {
		self::$originals = array();
	}

	/**
	 * Every kind this site has, with its served `base` and its `original` (before a default-language translation).
	 * Endpoint kinds only with WooCommerce.
	 *
	 * @return array<string,array{group:string,name:string,base:string,original:string,label:string,derived:bool}>
	 */
	public function kinds(): array {
		$key = null === $this->reader ? self::registrationKey() : '';
		if ( null !== $this->table && $key === $this->table_key ) {
			return $this->table;
		}
		$table = array();
		foreach ( ( null !== $this->reader ? (array) ( $this->reader )() : self::registered() ) as $kind => $row ) {
			if ( ! is_array( $row ) || ! self::isKind( (string) $kind ) ) {
				continue;
			}
			$base                   = (string) ( $row['base'] ?? '' );
			$table[ (string) $kind ] = array(
				'group'    => self::groupOf( (string) $kind ),
				'name'     => self::nameOf( (string) $kind ),
				'base'     => $base,
				'original' => self::$originals[ (string) $kind ] ?? (string) ( $row['original'] ?? $base ),
				'label'    => (string) ( $row['label'] ?? $kind ),
				'derived'  => ! empty( $row['derived'] ),
			);
		}
		if ( null === $this->reader ) {
			$this->table     = $table;
			$this->table_key = $key;
		}
		return $table;
	}

	/**
	 * Everything the kinds table is read from that can change within a request,
	 * cheaply: registry sizes and `$wp_rewrite` properties (no option read, no
	 * filter), and how many bases a registration filter has replaced so far.
	 */
	private static function registrationKey(): string {
		global $wp_post_types, $wp_taxonomies, $wp_rewrite;
		$rewrite = is_object( $wp_rewrite )
			? (string) ( $wp_rewrite->permalink_structure ?? '' ) . '|' . (string) ( $wp_rewrite->category_base ?? '' ) . '|' . (string) ( $wp_rewrite->tag_base ?? '' )
			: '';
		return ( is_array( $wp_post_types ) ? count( $wp_post_types ) : 0 )
			. '|' . ( is_array( $wp_taxonomies ) ? count( $wp_taxonomies ) : 0 )
			. '|' . count( self::$originals )
			. '|' . ( function_exists( 'did_action' ) ? (int) did_action( 'init' ) : 0 )
			. '|' . $rewrite;
	}

	/**
	 * The kinds table as WordPress reports it, in the order the Settings → URLs
	 * table lists its rows (category, tag, other taxonomies, post types, author,
	 * search, permalink prefix) — detected() keeps its labels by relying on it.
	 *
	 * @return array<string,array{base:string,label:string,derived?:bool}>
	 */
	private static function registered(): array {
		global $wp_rewrite;
		$out = array();

		$raw_cat                 = get_option( 'category_base' );
		$raw_tag                 = get_option( 'tag_base' );
		$category                = trim( is_scalar( $raw_cat ) ? (string) $raw_cat : '', '/' );
		$tag                     = trim( is_scalar( $raw_tag ) ? (string) $raw_tag : '', '/' );
		$out['tax:category']     = array(
			'base'  => self::registeredSlug( 'category', '' !== $category ? $category : 'category' ),
			'label' => __( 'Category archives', 'zero-lingua' ),
		);
		$out['tax:post_tag']     = array(
			'base'  => self::registeredSlug( 'post_tag', '' !== $tag ? $tag : 'tag' ),
			'label' => __( 'Tag archives', 'zero-lingua' ),
		);
		$out                     = array_filter( $out, static fn( array $row ): bool => '' !== $row['base'] );

		$taxonomies = function_exists( 'get_taxonomies' ) ? (array) get_taxonomies( array( 'public' => true ), 'objects' ) : array();
		foreach ( $taxonomies as $slug => $tax ) {
			if ( ! is_object( $tax ) || in_array( (string) $slug, array( 'category', 'post_tag', 'post_format' ), true ) ) {
				continue;
			}
			$base = is_array( $tax->rewrite ) ? self::staticPrefix( (string) ( $tax->rewrite['slug'] ?? '' ) ) : '';
			if ( '' !== $base ) {
				$out[ self::taxKind( (string) $slug ) ] = array(
					'base'  => $base,
					'label' => (string) ( $tax->labels->name ?? $slug ),
				);
			}
		}

		$types = function_exists( 'get_post_types' ) ? (array) get_post_types( array( 'public' => true ), 'objects' ) : array();
		foreach ( $types as $slug => $type ) {
			if ( ! is_object( $type ) || ! empty( $type->_builtin ) ) {
				continue;
			}
			$label = (string) ( $type->labels->name ?? $slug );
			$base  = is_array( $type->rewrite ) ? self::staticPrefix( (string) ( $type->rewrite['slug'] ?? '' ) ) : '';
			if ( '' !== $base ) {
				$out[ self::postKind( (string) $slug ) ] = array(
					'base'  => $base,
					'label' => $label,
				);
			}
			$archive = $type->has_archive;
			if ( is_string( $archive ) && '' !== trim( $archive, '/' ) ) {
				$out[ self::archiveKind( (string) $slug ) ] = array(
					'base'  => trim( $archive, '/' ),
					'label' => $label . ' — ' . __( 'archive', 'zero-lingua' ),
				);
			} elseif ( true === $archive && '' !== $base ) {
				// The archive lives at the rewrite base itself: same segment, its own
				// kind — so the two can be translated apart, and a v1 row covering
				// the segment covers both.
				$out[ self::archiveKind( (string) $slug ) ] = array(
					'base'    => $base,
					'label'   => $label . ' — ' . __( 'archive', 'zero-lingua' ),
					'derived' => true,
				);
			}
		}

		if ( is_object( $wp_rewrite ) ) {
			$out[ self::AUTHOR ] = array(
				'base'  => trim( (string) ( $wp_rewrite->author_base ?? '' ), '/' ) ?: 'author',
				'label' => __( 'Author archives', 'zero-lingua' ),
			);
			$out[ self::SEARCH ] = array(
				'base'  => trim( (string) ( $wp_rewrite->search_base ?? '' ), '/' ) ?: 'search',
				'label' => __( 'Search results', 'zero-lingua' ),
			);
		}

		// Static prefix of the permalink structure (/blog/%postname%/ → blog).
		$raw_perm = get_option( 'permalink_structure' );
		$front    = self::staticPrefix( is_scalar( $raw_perm ) ? (string) $raw_perm : '' );
		if ( '' !== $front ) {
			$out[ self::FRONT ] = array(
				'base'  => $front,
				'label' => __( 'Posts permalink prefix', 'zero-lingua' ),
			);
		}

		foreach ( self::wooEndpoints() as $key => $slug ) {
			$out[ self::endpointKind( $key ) ] = array(
				'base'  => $slug,
				'label' => $key,
			);
		}

		return $out;
	}

	/** A core taxonomy's registered rewrite slug, the option-derived fallback before `init`, '' when base-less. */
	private static function registeredSlug( string $taxonomy, string $fallback ): string {
		if ( '' === self::taxonomyBase( $taxonomy ) ) {
			return ''; // no base to translate: its row would rename nothing a visitor sees
		}
		$tax = function_exists( 'get_taxonomy' ) ? get_taxonomy( $taxonomy ) : null;
		if ( is_object( $tax ) && is_array( $tax->rewrite ) ) {
			$slug = self::staticPrefix( (string) ( $tax->rewrite['slug'] ?? '' ) );
			if ( '' !== $slug ) {
				return $slug;
			}
		}
		return $fallback;
	}

	/**
	 * WooCommerce's endpoint slugs as it serves them (key => slug), or nothing where
	 * WooCommerce is not.
	 *
	 * @return array<string,string>
	 */
	private static function wooEndpoints(): array {
		if ( ! function_exists( 'WC' ) ) {
			return array();
		}
		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->query ) || ! is_object( $wc->query ) || ! method_exists( $wc->query, 'get_query_vars' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) $wc->query->get_query_vars() as $key => $slug ) {
			if ( is_string( $key ) && is_string( $slug ) && '' !== trim( $slug, '/' ) ) {
				$out[ $key ] = trim( $slug, '/' );
			}
		}
		return $out;
	}

	/**
	 * The site's translatable URL bases for the v1 Settings → URLs table, keyed by source base; value is a UI
	 * label. The panel's per-segment contract: one row per segment, the later kind's label winning.
	 *
	 * @return array<string,string> source base => label
	 */
	public function detected(): array {
		$out = array();
		foreach ( $this->kinds() as $row ) {
			if ( 'endpoint' === $row['group'] || $row['derived'] ) {
				continue;
			}
			$out[ $row['original'] ] = $row['label'];
		}
		return $out;
	}

	// --- storage -----------------------------------------------------------------

	/**
	 * The stored cells, kind => lang => translated base. A v1 option not yet rewritten by its rung is read through
	 * expandV1() — which depends on what is registered, so it is memoized only once `wp_loaded` has fired.
	 *
	 * @return array<string,array<string,string>>
	 */
	public function byKind(): array {
		if ( null !== $this->cells ) {
			return $this->cells;
		}
		$raw = get_option( self::OPTION );
		$raw = is_array( $raw ) ? $raw : array();
		if ( self::isV2( $raw ) ) {
			return $this->cells = self::cleanCells( $raw );
		}
		$cells = self::expandV1( $raw, $this->kinds(), $this->defaultCode() );
		if ( null !== $this->reader || ( function_exists( 'did_action' ) && did_action( 'wp_loaded' ) ) ) {
			$this->cells = $cells;
		}
		return $cells;
	}

	/**
	 * The v1 VIEW — lang => (source base => translated base) — which is what the pre-kinds panel reads and what a
	 * v1 caller of save() round-trips.
	 *
	 * @return array<string,array<string,string>>
	 */
	public function all(): array {
		$table = $this->kinds();
		$out   = array();
		foreach ( $this->byKind() as $kind => $langs ) {
			$source = 'segment' === self::groupOf( $kind ) ? self::nameOf( $kind ) : (string) ( $table[ $kind ]['original'] ?? '' );
			if ( '' === $source || 'endpoint' === self::groupOf( $kind ) ) {
				continue;
			}
			foreach ( $langs as $lang => $base ) {
				if ( ! isset( $out[ $lang ][ $source ] ) ) {
					$out[ (string) $lang ][ $source ] = $base;
				}
			}
		}
		return $out;
	}

	/**
	 * Persist a v1-shaped map (lang => source => translated), sanitized, source-equal entries dropped.
	 *
	 * @param array<string,array<string,string>> $map lang => (source => translated)
	 */
	public function save( array $map ): void {
		$default = sanitize_key( $this->defaultCode() );
		$want    = array();
		foreach ( $map as $lang => $bases ) {
			$lang = sanitize_key( (string) $lang );
			if ( '' === $lang || ! is_array( $bases ) ) {
				continue;
			}
			foreach ( $bases as $source => $translated ) {
				$source     = self::sanitizeBase( (string) $source );
				$translated = self::sanitizeBase( (string) $translated );
				if ( '' !== $source && '' !== $translated && $source !== $translated ) {
					$want[ $lang ][ $source ] = $translated;
				}
			}
		}

		$shown = $this->all();
		$cells = $this->byKind();
		$index = $this->kindsBySource();
		foreach ( array_unique( array_map( 'strval', array_merge( array_keys( $want ), array_keys( $shown ) ) ) ) as $lang ) {
			$sources = array_unique( array_map( 'strval', array_merge( array_keys( $want[ $lang ] ?? array() ), array_keys( $shown[ $lang ] ?? array() ) ) ) );
			foreach ( $sources as $source ) {
				$new = $want[ $lang ][ $source ] ?? '';
				$old = $shown[ $lang ][ $source ] ?? '';
				if ( $new === $old ) {
					continue;
				}
				unset( $cells[ 'segment:' . $source ][ $lang ] );
				$kinds = $lang === $default ? array( 'segment:' . $source ) : ( $index[ $source ] ?? array( 'segment:' . $source ) );
				foreach ( $kinds as $kind ) {
					if ( '' === $new ) {
						unset( $cells[ $kind ][ $lang ] );
					} else {
						$cells[ $kind ][ $lang ] = $new;
					}
				}
			}
		}
		$this->store( $cells );
	}

	/**
	 * Persist cells by kind: each kind sent is REPLACED, absent kinds keep theirs, unknown kinds are ignored.
	 *
	 * @param array<string,mixed> $by_kind kind => lang => base
	 * @return list<array{kind:string,lang:string,reason:string,other?:string}> the refusals; empty when saved
	 */
	public function saveByKind( array $by_kind ): array {
		$table   = $this->kinds();
		$default = $this->defaultCode();
		$cells   = $this->byKind();
		$refused = array();
		foreach ( $by_kind as $kind => $langs ) {
			$kind = (string) $kind;
			if ( ! self::isKind( $kind ) || ! is_array( $langs ) || ( ! isset( $table[ $kind ] ) && ! isset( $cells[ $kind ] ) ) ) {
				continue;
			}
			$group = self::groupOf( $kind );
			$next  = array();
			foreach ( $langs as $lang => $base ) {
				$lang = Registry::sanitizeCode( (string) $lang );
				$base = is_scalar( $base ) ? self::sanitizeFor( $group, (string) $base ) : '';
				if ( '' === $lang || '' === $base || $base === ( $table[ $kind ]['original'] ?? ( 'segment' === $group ? self::nameOf( $kind ) : null ) ) ) {
					continue;
				}
				if ( $lang === $default && ! in_array( $group, self::DEFAULT_GROUPS, true ) ) {
					$refused[] = array(
						'kind'   => $kind,
						'lang'   => $lang,
						'reason' => 'default_unsupported',
					);
					continue;
				}
				$next[ $lang ] = $base;
			}
			$cells[ $kind ] = $next;
		}
		$refused = array_merge( $refused, self::collisions( $cells, $table ) );
		if ( array() !== $refused ) {
			return $refused;
		}
		$this->store( $cells );
		return array();
	}

	/** @param array<string,array<string,string>> $cells */
	private function store( array $cells ): void {
		$cells = self::cleanCells( $cells );
		update_option( self::OPTION, $cells );
		$this->cells     = $cells;
		$this->active    = null;
		$this->walk_memo = array();
	}

	/**
	 * The rung's work: rewrite a v1 option in the v2 shape, against the kinds this
	 * request has registered (admin_init, so every `init` registration is in). A v2
	 * option is left alone, so running it twice is a no-op.
	 */
	public function migrateV1(): void {
		$raw = get_option( self::OPTION );
		if ( is_array( $raw ) && ! self::isV2( $raw ) ) {
			$this->store( self::expandV1( $raw, $this->kinds(), $this->defaultCode() ) );
		}
	}

	/**
	 * v1 → v2, shared by the rung and the read path: each pair goes to EVERY kind registered at
	 * its segment; unclaimed pairs, and every default-language pair, stay `segment:<source>`
	 * (a kind cell for the default would move URLs natively via DefaultBases).
	 *
	 * @param array<mixed,mixed>                                         $v1
	 * @param array<string,array{group:string,base:string,original:string}> $table
	 * @param string                                                      $default_code the default language's code
	 * @return array<string,array<string,string>>
	 */
	public static function expandV1( array $v1, array $table, string $default_code = '' ): array {
		$index = self::indexBySource( $table );
		$out   = array();
		foreach ( $v1 as $lang => $pairs ) {
			if ( ! is_array( $pairs ) || '' === (string) $lang ) {
				continue;
			}
			foreach ( $pairs as $source => $translated ) {
				$source     = (string) $source;
				$translated = (string) $translated;
				if ( '' === $source || '' === $translated || $source === $translated ) {
					continue;
				}
				$kinds = (string) $lang === $default_code ? array( 'segment:' . $source ) : ( $index[ $source ] ?? array( 'segment:' . $source ) );
				foreach ( $kinds as $kind ) {
					$out[ $kind ][ (string) $lang ] = $translated;
				}
			}
		}
		return $out;
	}

	/**
	 * A v2 map is keyed by kinds only. A v1 map is keyed by language codes, which can never carry a colon and are
	 * never `front`, `author` or `search` — so one key that is not a kind is enough to call it v1.
	 *
	 * @param array<mixed,mixed> $raw
	 */
	private static function isV2( array $raw ): bool {
		foreach ( $raw as $key => $value ) {
			if ( ! is_array( $value ) || ! self::isKind( (string) $key ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array<mixed,mixed> $cells
	 * @return array<string,array<string,string>>
	 */
	private static function cleanCells( array $cells ): array {
		$out = array();
		foreach ( $cells as $kind => $langs ) {
			if ( ! is_array( $langs ) || ! self::isKind( (string) $kind ) ) {
				continue;
			}
			foreach ( $langs as $lang => $base ) {
				if ( is_scalar( $base ) && '' !== (string) $base && '' !== (string) $lang ) {
					$out[ (string) $kind ][ (string) $lang ] = (string) $base;
				}
			}
		}
		return $out;
	}

	/** @return array<string,list<string>> source base => kinds registered at it (endpoints excluded) */
	private function kindsBySource(): array {
		return self::indexBySource( $this->kinds() );
	}

	/**
	 * @param array<string,array{group:string,base:string,original:string}> $table
	 * @return array<string,list<string>>
	 */
	private static function indexBySource( array $table ): array {
		$index = array();
		foreach ( $table as $kind => $row ) {
			if ( 'endpoint' === $row['group'] || '' === $row['original'] ) {
				continue;
			}
			$index[ $row['original'] ][] = (string) $kind;
		}
		return $index;
	}

	/**
	 * @param array<string,array<string,string>>                                  $cells
	 * @param array<string,array{group:string,base:string,original:string}> $table
	 * @return list<array{kind:string,lang:string,reason:string,other:string}>
	 */
	private static function collisions( array $cells, array $table ): array {
		$langs = array();
		foreach ( $cells as $langs_of_kind ) {
			foreach ( array_keys( $langs_of_kind ) as $lang ) {
				$langs[ (string) $lang ] = true;
			}
		}
		$refused = array();
		foreach ( array_keys( $langs ) as $lang ) {
			$seen = array();
			foreach ( $table as $kind => $row ) {
				$bucket = in_array( $row['group'], self::ARCHIVE_GROUPS, true ) ? 'archive' : ( 'endpoint' === $row['group'] ? 'endpoint' : '' );
				if ( '' === $bucket ) {
					continue;
				}
				$cell    = $cells[ $kind ][ $lang ] ?? null;
				$address = $bucket . '|' . ( $cell ?? $row['original'] );
				$other   = $seen[ $address ] ?? null;
				if ( null === $other ) {
					$seen[ $address ] = (string) $kind;
					continue;
				}
				if ( $table[ $other ]['original'] === $row['original'] || ( null === $cell && ! isset( $cells[ $other ][ $lang ] ) ) ) {
					continue; // one registration shared by two kinds, or nothing we were asked to store
				}
				$refused[] = array(
					'kind'   => (string) $kind,
					'lang'   => (string) $lang,
					'reason' => 'endpoint' === $bucket ? 'duplicate_endpoint' : 'duplicate_archive',
					'other'  => $other,
				);
			}
		}
		return $refused;
	}

	// --- the default language ------------------------------------------------------

	/**
	 * The default language's code as the registry STORES it, or '' — never the
	 * locale-synthesized fallback Registry::default() answers with an empty
	 * registry, because a cell keyed by a code nobody chose is not a default cell.
	 */
	public function defaultCode(): string {
		foreach ( $this->registry()->all() as $lang ) {
			if ( ! empty( $lang['default'] ) ) {
				return is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			}
		}
		return '';
	}

	/**
	 * The default language's cells that apply now (kind => base), only for argument-registered groups and only
	 * while the default is unprefixed.
	 *
	 * @return array<string,string>
	 */
	public function activeDefaults(): array {
		if ( null !== $this->active ) {
			return $this->active;
		}
		$code = $this->defaultCode();
		$out  = array();
		$raw  = null !== $this->cells ? $this->cells : get_option( self::OPTION );
		$raw  = is_array( $raw ) && self::isV2( $raw ) ? self::cleanCells( $raw ) : array();
		if ( '' !== $code && ! $this->registry()->defaultPrefixed() ) {
			foreach ( $raw as $kind => $langs ) {
				if ( isset( $langs[ $code ] ) && in_array( self::groupOf( $kind ), self::DEFAULT_GROUPS, true ) ) {
					$out[ $kind ] = $langs[ $code ];
				}
			}
		}
		return $this->active = $out;
	}

	/**
	 * Which default-language bases a kind map would move, before it is saved: the panel counts the URLs behind
	 * each one and asks.
	 *
	 * @param array<string,mixed> $by_kind kind => lang => base
	 * @return list<array{kind:string,group:string,name:string,from:string,to:string}>
	 */
	public function defaultChanges( array $by_kind ): array {
		$code  = $this->defaultCode();
		$table = $this->kinds();
		$cells = $this->byKind();
		$out   = array();
		if ( '' === $code ) {
			return $out;
		}
		foreach ( $by_kind as $kind => $langs ) {
			$kind = (string) $kind;
			$row  = $table[ $kind ] ?? null;
			if ( null === $row || ! is_array( $langs ) || ! in_array( $row['group'], self::DEFAULT_GROUPS, true ) ) {
				continue;
			}
			$sent = isset( $langs[ $code ] ) && is_scalar( $langs[ $code ] ) ? self::sanitizeFor( $row['group'], (string) $langs[ $code ] ) : '';
			$to   = '' === $sent ? $row['original'] : $sent;
			$from = $cells[ $kind ][ $code ] ?? $row['original'];
			if ( $to !== $from ) {
				$out[] = array(
					'kind'  => $kind,
					'group' => $row['group'],
					'name'  => $row['name'],
					'from'  => $from,
					'to'    => $to,
				);
			}
		}
		return $out;
	}

	private function registry(): Registry {
		return $this->registry ??= new Registry();
	}

	// --- the walks -----------------------------------------------------------------

	/**
	 * Forward-map the leading base of a path whose TAIL IS CONTENT — a term path, a post's slug chain.
	 *
	 * @param string[] $kinds the kinds the path's bases belong to, when known
	 */
	public function localizePath( string $lang, string $path, array $kinds = array() ): string {
		return $this->isWalkNoop( $path ) ? $path : $this->swapLeading( $this->asRegistered( $path, $kinds ), $this->walkMap( $lang, $kinds ) );
	}

	/**
	 * Forward-map a path that is NOTHING BUT bases, swapping every one (they stack: `/blog/company/item/` has
	 * two). Only pass a run you KNOW is static; anything with a slug goes to localizePath().
	 *
	 * @param string[] $kinds the kinds the path's bases belong to, when known
	 */
	public function localizeBase( string $lang, string $path, array $kinds = array() ): string {
		return $this->isWalkNoop( $path ) ? $path : $this->swapEveryLeading( $this->asRegistered( $path, $kinds ), $this->walkMap( $lang, $kinds ) );
	}

	/** The reverse of localizeBase(), for a request arriving at an archive path. */
	public function sourceBase( string $lang, string $path ): string {
		return $this->isWalkNoop( $path ) ? $path : $this->asServed( $this->swapEveryLeading( $path, $this->reversed( $lang ) ) );
	}

	private function isWalkNoop( string $path ): bool {
		return '' === $path || ( array() === $this->byKind() && array() === self::$originals && null === $this->reader );
	}

	/**
	 * The forward map one walk uses, in REGISTERED space (asRegistered()), so a default-language move never
	 * changes other languages. Pre-sorted longest-first and memoized per registration key.
	 *
	 * @param string[] $kinds
	 * @return array<string,string>
	 */
	private function walkMap( string $lang, array $kinds ): array {
		$table = $this->kinds();
		$mkey  = null === $this->reader ? 'w|' . $this->table_key . '|' . $lang . '|' . implode( ',', $kinds ) : '';
		if ( '' !== $mkey && isset( $this->walk_memo[ $mkey ] ) ) {
			return $this->walk_memo[ $mkey ];
		}
		$own              = $this->cellsOf( $lang );
		list( $seg, $map ) = self::langMaps( $own, $table, false );
		foreach ( $kinds as $kind ) {
			$row = $table[ (string) $kind ] ?? null;
			if ( null === $row || 'endpoint' === $row['group'] || '' === $row['original'] ) {
				continue;
			}
			if ( isset( $own[ (string) $kind ] ) ) {
				$map[ $row['original'] ] = $own[ (string) $kind ];
			} elseif ( isset( $seg[ $row['original'] ] ) ) {
				$map[ $row['original'] ] = $seg[ $row['original'] ];
			} else {
				unset( $map[ $row['original'] ] );
			}
		}
		$map = self::sortLongest( $map );
		return '' !== $mkey ? ( $this->walk_memo[ $mkey ] = $map ) : $map;
	}

	/** @return array<string,string> translated base => base as registered, pre-sorted longest-first */
	private function reversed( string $lang ): array {
		$table = $this->kinds();
		$mkey  = null === $this->reader ? 'r|' . $this->table_key . '|' . $lang : '';
		if ( '' !== $mkey && isset( $this->walk_memo[ $mkey ] ) ) {
			return $this->walk_memo[ $mkey ];
		}
		$out = self::sortLongest( self::langMaps( $this->cellsOf( $lang ), $table, true )[1] );
		return '' !== $mkey ? ( $this->walk_memo[ $mkey ] = $out ) : $out;
	}

	/**
	 * @param array<string,string>                                        $own
	 * @param array<string,array{group:string,base:string,original:string}> $table
	 * @return array{0:array<string,string>,1:array<string,string>} [segments, base map]
	 */
	private static function langMaps( array $own, array $table, bool $reverse ): array {
		$seg = array();
		foreach ( $own as $kind => $base ) {
			if ( 'segment' === self::groupOf( $kind ) ) {
				$seg[ $reverse ? $base : self::nameOf( $kind ) ] = $reverse ? self::nameOf( $kind ) : $base;
			}
		}
		$map = $seg;
		foreach ( $table as $kind => $row ) {
			if ( 'endpoint' !== $row['group'] && '' !== $row['original'] && isset( $own[ $kind ] ) ) {
				$map[ $reverse ? $own[ $kind ] : $row['original'] ] = $reverse ? $row['original'] : $own[ $kind ];
			}
		}
		return array( $seg, $map );
	}

	/**
	 * @param array<string,string> $map
	 * @return array<string,string>
	 */
	private static function sortLongest( array $map ): array {
		if ( count( $map ) > 1 ) {
			uksort( $map, static fn( $a, $b ): int => strlen( (string) $b ) <=> strlen( (string) $a ) );
		}
		return $map;
	}

	/**
	 * A WordPress-built path re-spelled with REGISTERED bases: a leading base the default language moved goes back
	 * to the one it replaced (behind the front if any).
	 *
	 * @param string[] $kinds
	 */
	private function asRegistered( string $path, array $kinds ): string {
		if ( array() === self::$originals && null === $this->reader ) {
			return $path;
		}
		$table = $this->kinds();
		$moves = array();
		foreach ( array() === $kinds ? array_keys( $table ) : $kinds as $kind ) {
			$row = $table[ (string) $kind ] ?? null;
			if ( null !== $row && 'endpoint' !== $row['group'] && '' !== $row['base'] && $row['base'] !== $row['original'] ) {
				$moves[ $row['base'] ] = $row['original'];
			}
		}
		if ( array() === $moves ) {
			return $path;
		}
		$front = ( array() === $kinds || in_array( self::FRONT, $kinds, true ) ) ? (string) ( $table[ self::FRONT ]['base'] ?? '' ) : '';
		return self::swapBehindFront( $path, $front, $moves );
	}

	/**
	 * The reverse of asRegistered(), after the reverse walk: a registered base the default language moved becomes
	 * the base WordPress serves now.
	 */
	private function asServed( string $path ): string {
		if ( array() === self::$originals && null === $this->reader ) {
			return $path;
		}
		$claims = array();
		foreach ( array( 'archive', 'tax', 'author', 'search', 'post' ) as $group ) {
			foreach ( $this->kinds() as $row ) {
				if ( $group === $row['group'] && '' !== $row['original'] && ! isset( $claims[ $row['original'] ] ) ) {
					$claims[ $row['original'] ] = $row['base'];
				}
			}
		}
		$moves = array_filter( $claims, static fn( string $base, $original ): bool => $base !== (string) $original, ARRAY_FILTER_USE_BOTH );
		if ( array() === $moves ) {
			return $path;
		}
		return self::swapBehindFront( $path, (string) ( $this->kinds()[ self::FRONT ]['base'] ?? '' ), $moves );
	}

	/**
	 * Swap the leading base of $path — or of what follows $front, when $path starts
	 * with it — through $map. Whole segments only, longest first.
	 *
	 * @param array<string,string> $map
	 */
	private static function swapBehindFront( string $path, string $front, array $map ): string {
		$lead = '';
		$rest = $path;
		if ( '' !== $front && ( $path === $front || str_starts_with( $path, $front . '/' ) ) ) {
			$lead = $front . '/';
			$rest = ltrim( substr( $path, strlen( $front ) ), '/' );
		}
		$hit = self::matchLeading( $rest, $map );
		if ( null === $hit ) {
			$hit  = self::matchLeading( $path, $map );
			$lead = '';
			$rest = $path;
			if ( null === $hit ) {
				return $path;
			}
		}
		return $lead . $hit[1] . substr( $rest, strlen( $hit[0] ) );
	}

	/**
	 * Kind => this language's translated base, as the walks may use it.
	 *
	 * @return array<string,string>
	 */
	private function cellsOf( string $lang ): array {
		$ckey = 'c|' . $lang;
		if ( null !== $this->cells && isset( $this->walk_memo[ $ckey ] ) ) {
			return $this->walk_memo[ $ckey ];
		}
		$default = $lang === $this->defaultCode();
		$out     = array();
		foreach ( $this->byKind() as $kind => $langs ) {
			if ( isset( $langs[ $lang ] ) && ( ! $default || 'segment' === self::groupOf( $kind ) ) ) {
				$out[ $kind ] = $langs[ $lang ];
			}
		}
		return null !== $this->cells ? ( $this->walk_memo[ $ckey ] = $out ) : $out;
	}

	// --- endpoints -----------------------------------------------------------------

	/** OUTWARD: the slug a WooCommerce endpoint wears in $lang, given the slug it is registered under — or null when it wears that one. */
	public function localizeEndpoint( string $lang, string $slug ): ?string {
		if ( '' === $slug || $lang === $this->defaultCode() ) {
			return null;
		}
		foreach ( $this->kinds() as $kind => $row ) {
			if ( 'endpoint' !== $row['group'] || $row['base'] !== $slug ) {
				continue;
			}
			$to = $this->cellsOf( $lang )[ $kind ] ?? $row['original'];
			return $to !== $slug ? $to : null;
		}
		return null;
	}

	/** INWARD: the registered slug a path segment arriving under $lang stands for, or null when it is no endpoint of WooCommerce's. */
	public function endpointSlug( string $lang, string $segment ): ?string {
		if ( '' === $segment ) {
			return null;
		}
		$own = $this->cellsOf( $lang );
		foreach ( $this->kinds() as $kind => $row ) {
			if ( 'endpoint' !== $row['group'] ) {
				continue;
			}
			if ( $segment === $row['base'] || $segment === ( $own[ $kind ] ?? null ) || $segment === $row['original'] ) {
				return $row['base'];
			}
		}
		return null;
	}

	/**
	 * The kinds a main-query archive is made of — what a caller holding only the parsed request path (hreflang,
	 * the switcher) passes to the walk. Empty when the page is no archive this can name.
	 *
	 * @return string[]
	 */
	public static function kindsOfQuery(): array {
		if ( function_exists( 'is_post_type_archive' ) && is_post_type_archive() ) {
			$raw_type = function_exists( 'get_query_var' ) ? get_query_var( 'post_type' ) : '';
			$first    = is_array( $raw_type ) ? reset( $raw_type ) : $raw_type;
			$type     = is_scalar( $first ) ? (string) $first : '';
			return '' !== $type ? array( self::FRONT, self::archiveKind( $type ) ) : array( self::FRONT );
		}
		if ( function_exists( 'is_author' ) && is_author() ) {
			return array( self::FRONT, self::AUTHOR );
		}
		if ( function_exists( 'is_search' ) && is_search() ) {
			return array( self::SEARCH );
		}
		if ( function_exists( 'is_date' ) && is_date() ) {
			return array( self::FRONT );
		}
		return array();
	}

	// --- the walk machinery ----------------------------------------------------------

	/** @param array<string,string> $map from-base => to-base (pre-sorted longest-first) */
	private function swapLeading( string $path, array $map ): string {
		$hit = self::matchLeading( $path, $map, true );
		return null === $hit ? $path : $hit[1] . substr( $path, strlen( $hit[0] ) );
	}

	/** @param array<string,string> $map from-base => to-base (pre-sorted longest-first) */
	private function swapEveryLeading( string $path, array $map ): string {
		if ( array() === $map ) {
			return $path;
		}
		$swapped = array();
		while ( '' !== $path ) {
			$hit = self::matchLeading( $path, $map, true );
			if ( null === $hit ) {
				break;
			}
			$swapped[] = $hit[1];
			$path      = ltrim( substr( $path, strlen( $hit[0] ) ), '/' );
		}
		if ( '' !== $path ) {
			$swapped[] = $path;
		}
		// Filtered on '' EXPLICITLY, never on falsiness: `0` is a legal slug
		// (sanitize_title('0') === '0') and must keep its segment.
		return implode( '/', array_filter( $swapped, static fn( string $segment ): bool => '' !== $segment ) );
	}

	/**
	 * The longest map entry that is a leading WHOLE-SEGMENT prefix of $path — longest first, so a nested base
	 * (genre/subgenre) wins over its own parent, and `categorywide` is never read as `category`.
	 *
	 * @param  array<string,string> $map    from-base => to-base
	 * @param  bool                 $sorted true when $map is already ordered longest-key-first
	 * @return array{0:string,1:string}|null matched from-base, its replacement
	 */
	private static function matchLeading( string $path, array $map, bool $sorted = false ): ?array {
		if ( empty( $map ) || '' === $path ) {
			return null;
		}
		foreach ( $sorted ? $map : self::sortLongest( $map ) as $from => $to ) {
			// A base that spells an integer (`2024`) is an INT key; cast so `===` works.
			$from = (string) $from;
			if ( $path === $from || str_starts_with( $path, $from . '/' ) ) {
				return array( $from, (string) $to );
			}
		}
		return null;
	}

	/**
	 * A taxonomy's SOURCE base: the registered permastruct cut at its first token, which already
	 * carries the front, category_base/tag_base and filters (`rewrite['slug']` is only the last
	 * segment). Slug-based derivation is the fallback without a permastruct.
	 */
	public static function taxonomyBase( string $taxonomy ): string {
		global $wp_rewrite;
		$struct = is_object( $wp_rewrite ) && method_exists( $wp_rewrite, 'get_extra_permastruct' ) ? $wp_rewrite->get_extra_permastruct( $taxonomy ) : false;
		if ( is_string( $struct ) && '' !== $struct ) {
			// '' is an answer: a base-less `%category%` («strip category base» in Slim SEO, Yoast, Rank Math).
			return self::staticPrefix( $struct );
		}
		if ( 'category' === $taxonomy || 'post_tag' === $taxonomy ) {
			$raw_base = get_option( 'category' === $taxonomy ? 'category_base' : 'tag_base' );
			$base     = trim( is_scalar( $raw_base ) ? (string) $raw_base : '', '/' );
			return '' !== $base ? $base : ( 'category' === $taxonomy ? 'category' : 'tag' );
		}
		$tax  = get_taxonomy( $taxonomy );
		$slug = ( $tax && is_array( $tax->rewrite ) ) ? trim( (string) ( $tax->rewrite['slug'] ?? '' ), '/' ) : '';
		return '' !== $slug ? $slug : $taxonomy;
	}

	/** A base and the path under it, as one path: a base-less taxonomy adds no segment. */
	public static function under( string $base, string $path ): string {
		return '' !== $base ? $base . '/' . $path : $path;
	}

	/**
	 * The leading, token-free segments of a permalink structure — where the static
	 * part of a URL ends and WordPress' own placeholders begin.
	 * `/blog/category/%category%` → `blog/category`; `%pagename%` → ''.
	 */
	public static function staticPrefix( string $structure ): string {
		$static = array();
		foreach ( explode( '/', trim( $structure, '/' ) ) as $segment ) {
			if ( '' === $segment || str_contains( $segment, '%' ) ) {
				break;
			}
			$static[] = $segment;
		}
		return implode( '/', $static );
	}

	/** A cell's value, sanitized the way its group is addressed: one slug for an endpoint, segments for a base. */
	private static function sanitizeFor( string $group, string $base ): string {
		return 'endpoint' === $group ? sanitize_title( trim( $base, '/' ) ) : self::sanitizeBase( $base );
	}

	/**
	 * Slash-separated base, each segment sanitized as a slug. The empty test is explicit for the same reason as in
	 * swapEveryLeading(): `0` is a legal segment.
	 */
	private static function sanitizeBase( string $base ): string {
		$segments = array_filter(
			array_map( 'sanitize_title', explode( '/', trim( $base, '/' ) ) ),
			static fn( string $segment ): bool => '' !== $segment
		);
		return implode( '/', $segments );
	}
}
