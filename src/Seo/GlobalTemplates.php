<?php
/**
 * SEOPress's site-wide title/description templates (`seopress_titles_option_name`): the one place that knows
 * where they live, for MetaCollector and MetaTemplateTranslator alike.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Translate\Extractor;

final class GlobalTemplates {

	/** SEOPress keeps every Titles & Metas setting in this ONE array option. */
	public const OPTION = 'seopress_titles_option_name';

	/** The per-post-type map inside it: [ $post_type ][ 'title' | 'description' ]. */
	private const SINGLE = 'seopress_titles_single_titles';

	/**
	 * Post-meta key => the leaf that stands in for it when the post overrides nothing: only
	 * the two keys we collect and serve. The description has two spellings because SEOPress
	 * uses `description` in the option and `desc` in the meta.
	 */
	private const LEAVES = array(
		'_seopress_titles_title' => array( 'title' ),
		'_seopress_titles_desc'  => array( 'description', 'desc' ),
	);

	/**
	 * Is this `MetaApplier::activeSeoPlugin()` answer the plugin whose templates we read? One
	 * comparison for both halves, so nothing is collected that is not served or vice versa.
	 * Takes the answer so each caller resolves it when it can afford to.
	 */
	public static function owns( ?string $plugin ): bool {
		return 'SEOPress' === $plugin;
	}

	/**
	 * The template this post's type would render for $meta_key, or '' when there is none
	 * worth translating. Not gated on owns(), so tests need not define SEOPRESS_VERSION.
	 */
	public static function forPost( int $post_id, string $meta_key ): string {
		if ( ! isset( self::LEAVES[ $meta_key ] ) ) {
			return '';
		}
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post ) {
			return '';
		}
		return self::templateFor( (string) $post->post_type, $meta_key );
	}

	/** The same lookup for a post type that is already known. */
	public static function templateFor( string $post_type, string $meta_key ): string {
		$leaves = self::LEAVES[ $meta_key ] ?? null;
		if ( null === $leaves || '' === $post_type ) {
			return '';
		}
		$node = self::singles()[ $post_type ] ?? null;
		return is_array( $node ) ? self::leaf( $node, $leaves ) : '';
	}

	/**
	 * Every single-post template worth collecting, deduplicated. Types that no longer exist
	 * are skipped: SEOPress never prunes its option, and their rows could never be served.
	 *
	 * @return string[]
	 */
	public static function templates(): array {
		$out = array();
		foreach ( self::singles() as $post_type => $node ) {
			if ( ! is_array( $node ) || ! post_type_exists( (string) $post_type ) ) {
				continue;
			}
			foreach ( self::LEAVES as $leaves ) {
				$template = self::leaf( $node, $leaves );
				if ( '' !== $template ) {
					$out[ $template ] = true;
				}
			}
		}
		return array_keys( $out );
	}

	/**
	 * The hash of every template either collector writes — the per-post-type ones
	 * (MetaCollector) and the site-wide ones (SiteTemplates) — for the ONE read of their
	 * rows the two share (TranslationMemory::primeSourceRows()): both run on the same
	 * `admin_init` against the same memory, so whichever runs first pays the read and the
	 * other finds every row already known.
	 *
	 * @return string[]
	 */
	public static function sourceHashes( Extractor $extractor ): array {
		$out = array();
		foreach ( array_merge( self::templates(), self::sitewide() ) as $template ) {
			$unit = $extractor->unit( (string) $template );
			if ( null !== $unit ) {
				$out[] = (string) $unit['hash'];
			}
		}
		return $out;
	}

	/**
	 * Where SEOPress keeps each site-wide template: a path inside the option, `*` for every child (per post type,
	 * per taxonomy), read from its TitleOption.php (mind the singular `archive_titles`).
	 *
	 * @var string[][]
	 */
	private const SITEWIDE = array(
		array( 'seopress_titles_home_site_title' ),
		array( 'seopress_titles_home_site_desc' ),
		array( 'seopress_titles_archive_titles', '*', 'title' ),
		array( 'seopress_titles_archive_titles', '*', 'description' ),
		array( 'seopress_titles_tax_titles', '*', 'title' ),
		array( 'seopress_titles_tax_titles', '*', 'description' ),
		array( 'seopress_titles_archives_author_title' ),
		array( 'seopress_titles_archives_author_desc' ),
		array( 'seopress_titles_archives_date_title' ),
		array( 'seopress_titles_archives_date_desc' ),
		array( 'seopress_titles_archives_search_title' ),
		array( 'seopress_titles_archives_search_desc' ),
		array( 'seopress_titles_archives_404_title' ),
	);

	/**
	 * Which `*` children are alive: a post type / taxonomy that still exists. SEOPress
	 * never prunes its option (see templates()), and a template for a type nothing can
	 * render would be a Strings row nobody can ever see served.
	 */
	private static function childLives( string $parent, string $child ): bool {
		if ( 'seopress_titles_archive_titles' === $parent ) {
			return post_type_exists( $child );
		}
		if ( 'seopress_titles_tax_titles' === $parent ) {
			return taxonomy_exists( $child );
		}
		return true;
	}

	/**
	 * Every site-wide template worth collecting, deduplicated — the sitewide half of the collector's universe.
	 * Judged by hasProse() at the one door (leafAt()), like templates().
	 *
	 * @return string[]
	 */
	public static function sitewide(): array {
		$option = get_option( self::OPTION );
		if ( ! is_array( $option ) ) {
			return array();
		}
		$out = array();
		self::walk(
			$option,
			static function ( string $template ) use ( &$out ): ?string {
				$out[ $template ] = true;
				return null;
			}
		);
		return array_keys( $out );
	}

	/**
	 * The option with every site-wide template replaced by what $translate answers for it — a string to serve, or
	 * null to leave the source in place.
	 *
	 * @param array<string,mixed>            $option
	 * @param callable(string):(string|null) $translate
	 * @return array<string,mixed>
	 */
	public static function translateSitewide( array $option, callable $translate ): array {
		self::walk( $option, $translate );
		return $option;
	}

	/**
	 * Visit every live site-wide leaf; a non-null answer from $visit replaces it IN PLACE. One walker for both
	 * halves, so the set collected and the set served are the same set by construction.
	 *
	 * @param array<string,mixed>            $option by reference
	 * @param callable(string):(string|null) $visit
	 */
	private static function walk( array &$option, callable $visit ): void {
		foreach ( self::SITEWIDE as $path ) {
			if ( 1 === count( $path ) ) {
				self::visitLeaf( $option, $path[0], $visit );
				continue;
			}
			// [ parent, '*', leaf ]: one node per post type / taxonomy.
			[ $parent, , $leaf ] = $path;
			if ( ! isset( $option[ $parent ] ) || ! is_array( $option[ $parent ] ) ) {
				continue;
			}
			foreach ( $option[ $parent ] as $child => $node ) {
				if ( ! is_array( $node ) || ! self::childLives( $parent, (string) $child ) ) {
					continue;
				}
				self::visitLeaf( $option[ $parent ][ $child ], $leaf, $visit );
			}
		}
	}

	/**
	 * @param array<string,mixed>            $node by reference
	 * @param callable(string):(string|null) $visit
	 */
	private static function visitLeaf( array &$node, string $key, callable $visit ): void {
		$value = $node[ $key ] ?? null;
		if ( ! is_string( $value ) || '' === trim( $value ) || ! self::hasProse( $value ) ) {
			return;
		}
		$answer = $visit( $value );
		if ( is_string( $answer ) && '' !== $answer && $answer !== $value ) {
			$node[ $key ] = $answer;
		}
	}

	/** Is there prose left once the `%%variables%%` are gone? */
	public static function hasProse( string $template ): bool {
		return 1 === preg_match( '/\p{L}/u', MetaTemplateTranslator::stripVariables( $template ) );
	}

	/**
	 * The per-post-type map, defensively (a changed shape makes us quiet).
	 *
	 * @return array<string,mixed>
	 */
	private static function singles(): array {
		$option = get_option( self::OPTION );
		if ( ! is_array( $option ) ) {
			return array();
		}
		$singles = $option[ self::SINGLE ] ?? null;
		return is_array( $singles ) ? $singles : array();
	}

	/**
	 * The first spelling of a leaf that holds a template worth translating.
	 *
	 * @param array<string,mixed> $node
	 * @param string[]            $names
	 */
	private static function leaf( array $node, array $names ): string {
		foreach ( $names as $name ) {
			$value = $node[ $name ] ?? null;
			if ( is_string( $value ) && '' !== trim( $value ) && self::hasProse( $value ) ) {
				return $value;
			}
		}
		return '';
	}
}
