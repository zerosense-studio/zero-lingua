<?php
/**
 * A translated base for the default language, registered the way WordPress registers its
 * own (`register_post_type_args`/`register_taxonomy_args`), since bare requests are
 * WordPress' URL space (Router::bareClaimant()). Only cells the owner saved
 * (UrlBases::activeDefaults()), only while the default is unprefixed. Keeps: a 301 from the
 * old address on 404, a CPT archive where it was, other languages' URLs, one flush per change.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Context;

final class DefaultBases {

	public const RULES_OPTION = Persisted::URL_BASES_RULES;

	/** The groups this class registers natively; endpoints are Woo\Endpoints'. */
	private const GROUPS = array( 'post', 'archive', 'tax' );

	private ?\Closure $served;

	/**
	 * @param callable|null $served kind => the full static prefix WordPress serves it
	 *                              under now (front included); null asks WordPress
	 */
	public function __construct(
		private readonly UrlBases $bases,
		private readonly Context $context,
		?callable $served = null
	) {
		$this->served = null === $served ? null : \Closure::fromCallable( $served );
	}

	public function register(): void {
		// Priority 20: after whatever the theme or another plugin filtered in at the
		// default priority, so the slug replaced is the slug the site really had.
		add_filter( 'register_post_type_args', array( $this, 'postTypeArgs' ), 20, 2 );
		add_filter( 'register_taxonomy_args', array( $this, 'taxonomyArgs' ), 20, 2 );
		// Before redirect_canonical() (10), whose redirect_guess_404_permalink() would
		// otherwise send an old archive URL to whatever post happens to share a slug.
		add_action( 'template_redirect', array( $this, 'redirect' ), 1 );
		// After every `init` registration and before the request is parsed.
		add_action( 'wp_loaded', array( $this, 'flushIfChanged' ) );
	}

	/**
	 * The post type's rewrite slug — and its archive — as the default language spells them.
	 *
	 * @param mixed $args
	 * @param mixed $post_type
	 * @return mixed
	 */
	public function postTypeArgs( $args, $post_type = '' ) {
		if ( ! is_array( $args ) || ! is_string( $post_type ) || '' === $post_type || ! empty( $args['_builtin'] ) ) {
			return $args;
		}
		$active  = $this->bases->activeDefaults();
		$post    = $active[ UrlBases::postKind( $post_type ) ] ?? null;
		$archive = $active[ UrlBases::archiveKind( $post_type ) ] ?? null;
		if ( null === $post && null === $archive ) {
			return $args;
		}
		$rewrite = $args['rewrite'] ?? true;
		if ( false === $rewrite ) {
			return $args;
		}
		$slug   = is_array( $rewrite ) && ! empty( $rewrite['slug'] ) ? trim( (string) $rewrite['slug'], '/' ) : $post_type;
		$static = UrlBases::staticPrefix( $slug );
		if ( '' === $static ) {
			return $args;
		}
		$has_archive = $args['has_archive'] ?? false;
		if ( null !== $post ) {
			$rewrite         = is_array( $rewrite ) ? $rewrite : array();
			$rewrite['slug'] = $post . substr( $slug, strlen( $static ) );
			$args['rewrite'] = $rewrite;
			UrlBases::rememberOriginal( UrlBases::postKind( $post_type ), $static );
			if ( true === $has_archive && null === $archive ) {
				// The archive followed the rewrite slug; its own kind has not moved, so
				// it is pinned to the slug it was served at.
				$args['has_archive'] = $slug;
			}
		}
		if ( null !== $archive && ! empty( $has_archive ) ) {
			UrlBases::rememberOriginal( UrlBases::archiveKind( $post_type ), true === $has_archive ? $static : trim( (string) $has_archive, '/' ) );
			$args['has_archive'] = $archive;
		}
		return $args;
	}

	/**
	 * A taxonomy's rewrite slug as the default language spells it.
	 *
	 * @param mixed $args
	 * @param mixed $taxonomy
	 * @return mixed
	 */
	public function taxonomyArgs( $args, $taxonomy = '' ) {
		if ( ! is_array( $args ) || ! is_string( $taxonomy ) || '' === $taxonomy || 'post_format' === $taxonomy ) {
			return $args;
		}
		$base = $this->bases->activeDefaults()[ UrlBases::taxKind( $taxonomy ) ] ?? null;
		if ( null === $base ) {
			return $args;
		}
		$rewrite = $args['rewrite'] ?? true;
		if ( false === $rewrite ) {
			return $args;
		}
		$slug   = is_array( $rewrite ) && ! empty( $rewrite['slug'] ) ? trim( (string) $rewrite['slug'], '/' ) : $taxonomy;
		$static = UrlBases::staticPrefix( $slug );
		if ( '' === $static ) {
			return $args;
		}
		$rewrite         = is_array( $rewrite ) ? $rewrite : array();
		$rewrite['slug'] = $base . substr( $slug, strlen( $static ) );
		$args['rewrite'] = $rewrite;
		UrlBases::rememberOriginal( UrlBases::taxKind( $taxonomy ), $static );
		return $args;
	}

	public function redirect(): void {
		$target = $this->verdict(
			function_exists( 'is_404' ) && is_404(),
			strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared against two literals.
			(string) ( $_SERVER['REQUEST_URI'] ?? '' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- parsed into a path and matched against registered prefixes only.
		);
		if ( null === $target ) {
			return;
		}
		wp_safe_redirect( $target, 301, 'Zero Lingua' );
		exit;
	}

	/**
	 * Where an old default-language address goes, or null. Only on a 404 (like AliasRedirect),
	 * only GET/HEAD, and only for a bare default-language request: a prefixed 404 is the
	 * Router's, and a bare 301 would drop its language.
	 */
	public function verdict( bool $is_404, string $method, string $uri ): ?string {
		if ( ! $is_404 || ( 'GET' !== $method && 'HEAD' !== $method ) || ! $this->context->isUnprefixedDefault() ) {
			return null;
		}
		$raw   = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$moved = self::movedPath( HomeUrl::relativeTo( $raw, HomeUrl::path() ), $this->moves() );
		if ( null === $moved ) {
			return null;
		}
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		return HomeUrl::root() . $moved . ( str_ends_with( $raw, '/' ) ? '/' : '' ) . ( '' !== $query ? '?' . $query : '' );
	}

	/**
	 * Every moved default-language address: [ full static prefix as registered, full static prefix served now,
	 * group ] — the permalink front included when the kind is served behind it.
	 *
	 * @return list<array{0:string,1:string,2:string}>
	 */
	public function moves(): array {
		$out = array();
		foreach ( $this->bases->kinds() as $kind => $row ) {
			if ( ! in_array( $row['group'], self::GROUPS, true ) || '' === $row['base'] || $row['base'] === $row['original'] ) {
				continue;
			}
			$full = null !== $this->served ? (string) ( ( $this->served )( $kind ) ) : self::servedPrefix( $row['group'], $row['name'] );
			if ( $full !== $row['base'] && ! str_ends_with( $full, '/' . $row['base'] ) ) {
				continue; // a shape we cannot subtract: no redirect rather than a wrong one
			}
			$out[] = array( substr( $full, 0, strlen( $full ) - strlen( $row['base'] ) ) . $row['original'], $full, $row['group'] );
		}
		return $out;
	}

	/**
	 * The path with its longest moved prefix replaced — whole segments only — or null when no moved prefix leads
	 * it.
	 *
	 * @param list<array{0:string,1:string,2:string}> $moves
	 */
	public static function movedPath( string $path, array $moves ): ?string {
		$path     = trim( $path, '/' );
		$longest  = -1;
		$first    = null;
		$fitting  = null;
		foreach ( $moves as $move ) {
			list( $from, $to, $group ) = $move;
			if ( '' === $from || ( $path !== $from && ! str_starts_with( $path, $from . '/' ) ) || strlen( $from ) < $longest ) {
				continue;
			}
			if ( strlen( $from ) > $longest ) {
				$longest = strlen( $from );
				$first   = array( $from, $to );
				$fitting = null;
			}
			$rest    = ltrim( substr( $path, strlen( $from ) ), '/' );
			$listing = '' === $rest || 1 === preg_match( '#^(page/\d+|(feed/)?(feed|rdf|rss|rss2|atom))$#', $rest );
			if ( null === $fitting && ( 'archive' === $group ) === $listing ) {
				$fitting = array( $from, $to );
			}
		}
		$hit = $fitting ?? $first;
		return null === $hit ? null : $hit[1] . substr( $path, strlen( $hit[0] ) );
	}

	/** The full static prefix WordPress serves a kind under, asked of its registration. */
	private static function servedPrefix( string $group, string $name ): string {
		global $wp_rewrite;
		if ( 'tax' === $group ) {
			return UrlBases::taxonomyBase( $name );
		}
		if ( ! $wp_rewrite instanceof \WP_Rewrite ) {
			return '';
		}
		if ( 'post' === $group ) {
			return UrlBases::staticPrefix( (string) $wp_rewrite->get_extra_permastruct( $name ) );
		}
		$type = get_post_type_object( $name );
		if ( ! $type instanceof \WP_Post_Type || empty( $type->has_archive ) || ! is_array( $type->rewrite ) ) {
			return '';
		}
		$slug = true === $type->has_archive ? (string) ( $type->rewrite['slug'] ?? '' ) : (string) $type->has_archive;
		$lead = ! empty( $type->rewrite['with_front'] ) ? substr( (string) $wp_rewrite->front, 1 ) : (string) $wp_rewrite->root;
		return UrlBases::staticPrefix( $lead . $slug );
	}

	/**
	 * Flush the rewrite rules when the applied default-language bases (or the default's
	 * prefix) changed since the last build; on `wp_loaded`, where registrations already
	 * carry the new arguments. Never on a request where nothing changed.
	 */
	public function flushIfChanged(): void {
		$signature = $this->signature();
		// A stored value that is not a string is simply not this signature: the rules
		// are rebuilt once and the row healed.
		if ( $this->current( $signature ) ) {
			return;
		}
		// One request rebuilds: concurrent requests that read the old signature would
		// otherwise all rewrite `rewrite_rules` in a race. Under the lock the signature is
		// read again past this request's cached copy, so the losers only read.
		Lock::run(
			'zl_rules_flush_',
			function () use ( $signature ): void {
				wp_cache_delete( 'alloptions', 'options' );
				if ( ! $this->current( $signature ) ) {
					update_option( self::RULES_OPTION, $signature, true );
					flush_rewrite_rules( false );
				}
			}
		);
	}

	/** Were the rules last built for $signature? */
	private function current( string $signature ): bool {
		$stored = get_option( self::RULES_OPTION, '' );
		return is_string( $stored ) && $stored === $signature;
	}

	/** What the rules depend on, in one string: '' when nothing is applied. */
	public function signature(): string {
		$active = $this->bases->activeDefaults();
		if ( array() === $active ) {
			return '';
		}
		ksort( $active );
		return md5( serialize( $active ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- a fingerprint, never unserialized.
	}
}
