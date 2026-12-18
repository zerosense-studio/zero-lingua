<?php
/**
 * The pages that print a post of a type through a QUERY LOOP, for the page-cache purge (L21750): read
 * at purge time only from what the builders store (Etch presets, Query Loop and Woo blocks, Elementor
 * Pro, JetEngine, Bricks), one LIKE scan per purge. A published page is purged by URL; a synced
 * pattern by the pages that insert it (using()); a template, a widget or more than MOST pages:
 * everything, once (L24747). Archives are CachePurge's (archivesOf()).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Bricks\Components;
use ZeroLingua\Bricks\Documents;
use ZeroLingua\Core\Hooks;

final class LoopPages {

	/**
	 * Beyond this many pages, the purge is everything, once: per-URL purges (one API call
	 * each on Cloudflare) cost more than starting over. The statement's LIMIT is this + 1.
	 */
	public const MOST = 20;

	/**
	 * Heads: the markup each kind of alternative opens with, put FIRST by conditions() so
	 * where() reads a body once per head, not once per post type or preset.
	 */
	private const QUERY_LOOP     = array( 'LIKE', '%<!-- wp:query {%' );
	private const ETCH_LOOP      = array( 'LIKE', '%"loopId":"%' );
	private const ETCH_COMPONENT = array( 'LIKE', '%<!-- wp:etch/component {%' );

	/**
	 * The longest row, in bytes, a REGEXP is asked to read; a longer one is answered by LIKEs
	 * (tests()). MySQL 8's `regexp_time_limit` is global and counts steps, not seconds, so
	 * no plugin may raise it and a faster server does not help.
	 */
	public const REGEXP_MOST = 1048576;

	/** Where Etch keeps a component's property definitions, defaults included (CachedPattern::load_pattern()). */
	private const ETCH_COMPONENT_PROPERTIES = 'etch_component_properties';

	/** Documents applied by rules, whose loop reaches pages nobody can list: everywhere. */
	public const EVERYWHERE = array( 'wp_template', 'wp_template_part', Documents::TEMPLATE_POST_TYPE, 'elementor_library' );

	/** JetEngine's listing items: the post type a Listing Grid names by `lisitng_id` (jetEngineRows()). */
	private const JET_LISTING = 'jet-engine';

	/**
	 * Elementor Pro's widgets that query posts, by widgetType => the group control whose
	 * `<name>_post_type` setting holds the type (elementorLoops()).
	 */
	private const ELEMENTOR_LOOPS = array(
		'loop-grid'     => 'post_query',
		'loop-carousel' => 'post_query',
		'posts'         => 'posts',
		'portfolio'     => 'posts',
	);

	/**
	 * A synced pattern — an Etch component is one — inserted into a document by its id
	 * (`"ref":<id>`): it answers by the documents that use it (using()), not everywhere.
	 */
	public const SYNCED = 'wp_block';

	/**
	 * Template, pattern, navigation and listing types no visitor lands on directly, even when
	 * registered viewable for an editor. Filtered via `zero_lingua/purge_template_types`.
	 */
	public const TEMPLATE_TYPES = array( 'wp_template', 'wp_template_part', self::SYNCED, 'wp_navigation', Documents::TEMPLATE_POST_TYPE, 'elementor_library', self::JET_LISTING );

	/** How many levels of patterns inside patterns using() follows before it answers everywhere. */
	public const DEPTH = 3;

	/**
	 * The head of every WooCommerce product loop (block, older blocks, shortcodes): each
	 * contains «product», so where() reads a body once for all of them.
	 */
	private const WOO_HEAD = array( 'LIKE', '%product%' );

	/**
	 * WooCommerce's server-rendered product grids (AbstractProductGrid's children) and its two
	 * single-product blocks. Matched with the trailing space so `product-category` never
	 * matches `product-categories`. All Products renders client-side: not in cached HTML.
	 */
	private const WOO_PRODUCT_BLOCKS = array( 'product-new', 'product-best-sellers', 'product-top-rated', 'product-on-sale', 'product-category', 'product-tag', 'products-by-attribute', 'handpicked-products', 'featured-product', 'single-product' );

	/**
	 * WooCommerce's product shortcodes (a classic page, or a Shortcode block), under WOO_HEAD.
	 * `[product_categories]` prints categories, no product, and is not here.
	 */
	private const WOO_SHORTCODES = array( '[products ', '[products]', '[product_category ', '[product_page ', '[product ', '[recent_products', '[featured_products', '[sale_products', '[best_selling_products', '[top_rated_products' );

	/** Classic widgets whose job is a list of one post type, by id base (widgetsLoop()). */
	private const WIDGETS_OVER = array(
		'recent-posts'                         => 'post',
		'woocommerce_products'                 => 'product',
		'woocommerce_top_rated_products'       => 'product',
		'woocommerce_recently_viewed_products' => 'product',
		'woocommerce_recent_reviews'           => 'product',
	);

	/** Classic widgets whose body is markup, by id base => the instance key that holds it (widgetsLoop()). */
	private const WIDGET_BODIES = array(
		'block'       => 'content',
		'text'        => 'text',
		'custom_html' => 'content',
	);

	/**
	 * Bricks' template-type meta (BRICKS_DB_TEMPLATE_TYPE), and the template types whose loops
	 * merge the main query of the page they print on (`bricks/posts/merge_query`, default
	 * true) unless the loop sets `disable_query_merge`.
	 */
	private const BRICKS_TEMPLATE_TYPE = '_bricks_template_type';
	private const BRICKS_MERGING       = array( 'archive', 'search' );

	/** A Bricks component instance in a tree, the head of the component alternatives (where() reads it once). */
	private const BRICKS_INSTANCE = array( 'LIKE', '%s:3:"cid";%' );

	/** A registered pattern inserted by its slug, a head where() reads once. */
	private const PATTERN_BY_SLUG = array( 'LIKE', '%<!-- wp:pattern {%' );

	/** The markup a synced pattern is inserted with, a head where() reads once (ETCH_COMPONENT is the other). */
	private const SYNCED_PATTERN = array( 'LIKE', '%<!-- wp:block {%' );

	/**
	 * The published pages whose own document loops over one of $post_types, or null for «every page may» (a
	 * template-like document, more than MOST, a refused statement).
	 *
	 * @return int[]|null
	 */
	public function of( string ...$post_types ): ?array {
		global $wpdb;
		$post_types = array_values( array_unique( array_filter( $post_types, static fn( string $type ): bool => '' !== $type ) ) );
		if ( array() === $post_types ) {
			return array();
		}
		$where = $this->conditions( ...$post_types );
		if ( self::widgetsLoop( $post_types, $where['content'] ) ) {
			return null;
		}
		$types = self::hostTypes();

		[ $content, $content_args ] = self::where( 'post_content', $where['content'] );
		$sql                        = "SELECT ID, post_type FROM {$wpdb->posts} WHERE post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ") AND post_status = 'publish' AND " . $content;
		$args                       = array_merge( $types, $content_args );
		if ( array() !== $where['bricks'] ) {
			[ $bricks, $bricks_args ] = self::where( 'm.meta_value', $where['bricks'] );
			$sql                     .= " UNION SELECT p.ID, p.post_type FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key IN (%s, %s, %s) AND p.post_status = 'publish' AND " . $bricks;
			$args                     = array_merge( $args, array( Documents::META_CONTENT, Documents::META_HEADER, Documents::META_FOOTER ), $bricks_args );
		}
		if ( array() !== $where['components'] ) {
			[ $components, $components_args ] = self::where( 'm.meta_value', $where['components'] );
			$sql                             .= " UNION SELECT p.ID, p.post_type FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_status = 'publish' AND " . $components;
			$args                             = array_merge( $args, array( self::ETCH_COMPONENT_PROPERTIES ), $components_args );
		}
		$rows = self::rows( $sql, $args );
		if ( null === $rows ) {
			return null;
		}
		if ( in_array( 'post', $post_types, true ) && Documents::present() ) {
			$unnamed = self::bricksUnnamedLoops( $post_types );
			if ( null === $unnamed ) {
				return null;
			}
			$rows = array_merge( $rows, $unnamed );
		}
		$elementor = self::elementorLoopRows( $post_types );
		if ( null === $elementor ) {
			return null;
		}
		$rows = array_merge( $rows, $elementor );
		$jet  = self::jetEngineRows( $post_types );
		if ( null === $jet ) {
			return null;
		}
		$rows   = array_merge( $rows, $jet );
		$pages  = array();
		$blocks = array();
		foreach ( $rows as $row ) {
			$type = is_scalar( $row['post_type'] ?? null ) ? (string) $row['post_type'] : '';
			$id   = is_numeric( $row['ID'] ?? null ) ? (int) $row['ID'] : 0;
			if ( self::SYNCED === $type ) {
				$blocks[] = $id;
				continue;
			}
			if ( ! self::landsOn( $type ) ) {
				return null;
			}
			$pages[ $id ] = true;
		}
		if ( array() !== $blocks ) {
			$used = $this->using( ...$blocks );
			if ( null === $used ) {
				return null;
			}
			$pages += array_fill_keys( $used, true );
		}
		unset( $pages[0] );
		return count( $pages ) > self::MOST ? null : array_keys( $pages );
	}

	/**
	 * The published documents that insert one of these synced patterns or Etch components by id, or null
	 * for «every page may» (a template, a Block widget, an unlandable document, past MOST or DEPTH):
	 * where pages cannot be listed it purges everything, never less. One statement per nesting level;
	 * over-matches on purpose.
	 *
	 * @return int[]|null
	 */
	public function using( int ...$block_ids ): ?array {
		global $wpdb;
		$todo  = array_values( array_unique( array_filter( $block_ids, static fn( int $id ): bool => $id > 0 ) ) );
		$seen  = array();
		$pages = array();
		$types = self::insertingTypes( self::hostTypes() );
		for ( $round = 0; array() !== $todo; $round++ ) {
			if ( $round >= self::DEPTH ) {
				return null;
			}
			$alternatives = array();
			foreach ( $todo as $id ) {
				$seen[ $id ] = true;
				foreach ( array( '}', ',' ) as $end ) {
					$alternatives[] = array( self::SYNCED_PATTERN, array( 'LIKE', '%<!-- wp:block {%"ref":' . $id . $end . '%' ) );
					$alternatives[] = array( self::ETCH_COMPONENT, array( 'LIKE', '%<!-- wp:etch/component {%"ref":' . $id . $end . '%' ) );
				}
			}
			// A Block widget that inserts one prints it on every page its sidebar shows.
			if ( self::widgetsLoop( array(), $alternatives ) ) {
				return null;
			}
			[ $where, $where_args ] = self::where( 'post_content', $alternatives );
			$rows                   = self::rows( "SELECT ID, post_type FROM {$wpdb->posts} WHERE post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ") AND post_status = 'publish' AND " . $where, array_merge( $types, $where_args ) );
			if ( null === $rows ) {
				return null;
			}
			$todo = array();
			foreach ( $rows as $row ) {
				$type = is_scalar( $row['post_type'] ?? null ) ? (string) $row['post_type'] : '';
				$id   = is_numeric( $row['ID'] ?? null ) ? (int) $row['ID'] : 0;
				if ( self::SYNCED === $type ) {
					if ( ! isset( $seen[ $id ] ) ) {
						$todo[] = $id;
					}
					continue;
				}
				// A type no visitor lands on shows the pattern where its URL is not: everywhere.
				if ( ! self::landsOn( $type ) ) {
					return null;
				}
				$pages[ $id ] = true;
			}
			unset( $pages[0] );
			if ( count( $pages ) > self::MOST ) {
				return null;
			}
		}
		return array_keys( $pages );
	}

	/**
	 * One statement's rows, bounded by LIMIT $most + 1 — or null for «every page may»: more than $most rows, or a
	 * refused statement.
	 *
	 * @param string[] $args
	 * @return array<int, array<string, mixed>>|null
	 */
	private static function rows( string $sql, array $args, int $most = self::MOST ): ?array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( $sql . ' LIMIT ' . ( $most + 1 ), $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- one %s per argument, built by the caller
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) || count( $rows ) > $most ) {
			return null;
		}
		return $rows;
	}

	/**
	 * What a document that loops over one of $post_types holds, per column: alternatives of [operator, pattern]
	 * tests.
	 *
	 * @return array{content: array<int, array<int, array{0: string, 1: string, 2?: string[]}>>, bricks: array<int, array<int, array{0: string, 1: string, 2?: string[]}>>, components: array<int, array<int, array{0: string, 1: string, 2?: string[]}>>}
	 */
	public function conditions( string ...$post_types ): array {
		$content = array();
		foreach ( $post_types as $post_type ) {
			$content[] = array(
				self::QUERY_LOOP,
				array( 'LIKE', '%<!-- wp:query {%"postType":"' . self::like( $post_type ) . '"%' ),
				array( 'LIKE', '%<!-- wp:query {%"inherit":false%' ),
			);
		}
		if ( in_array( 'post', $post_types, true ) ) {
			$content[] = array( array( 'LIKE', '%<!-- wp:latest-posts%' ) );
		}
		if ( in_array( 'product', $post_types, true ) ) {
			// Product Collection (an inheriting one is the catalog's main query), the older
			// product blocks, and the product shortcodes.
			$content[] = array( self::WOO_HEAD, array( 'LIKE', '%<!-- wp:woocommerce/product-collection {%"inherit":false%' ) );
			foreach ( self::WOO_PRODUCT_BLOCKS as $block ) {
				$content[] = array( self::WOO_HEAD, array( 'LIKE', '%<!-- wp:woocommerce/' . self::like( $block ) . ' %' ) );
			}
			foreach ( self::WOO_SHORTCODES as $tag ) {
				$content[] = array( self::WOO_HEAD, array( 'LIKE', '%' . self::like( $tag ) . '%' ) );
			}
		}
		$components = array();
		foreach ( self::etchLoopsOver( $post_types ) as $id => $key ) {
			$content[] = array( self::ETCH_LOOP, array( 'LIKE', '%"loopId":"' . self::like( (string) $id ) . '"%' ) );
			foreach ( array_unique( array_filter( array( (string) $id, $key ), static fn( string $name ): bool => '' !== $name ) ) as $name ) {
				$content[]    = array( self::ETCH_COMPONENT, array( 'LIKE', '%<!-- wp:etch/component {%":"' . self::like( $name ) . '"%' ) );
				$components[] = array( array( 'LIKE', '%' . self::like( 's:7:"default";s:' . strlen( $name ) . ':"' . $name . '";' ) . '%' ) );
			}
		}

		// A page that inserts by slug a registered pattern that loops over the batch.
		foreach ( self::patternsOver( $content ) as $slug ) {
			$content[] = array( self::PATTERN_BY_SLUG, array( 'LIKE', '%<!-- wp:pattern {%"slug":"' . self::like( $slug ) . '"%' ) );
		}

		$bricks = array();
		if ( Documents::present() ) {
			// A registered type is a sanitize_key(): nothing in it means anything to a regex.
			$named = array();
			foreach ( $post_types as $post_type ) {
				if ( 1 === preg_match( '/^[a-z0-9_-]+$/', $post_type ) ) {
					$named[] = 's:' . strlen( $post_type ) . ':"' . $post_type . '";';
				}
			}
			if ( array() !== $named ) {
				$likes    = array_map( static fn( string $one ): string => '%' . self::like( $one ) . '%', $named );
				$named    = 1 === count( $named ) ? $named[0] : '(' . implode( '|', $named ) . ')';
				$bricks[] = array(
					array( 'LIKE', '%' . self::like( 's:9:"post_type";' ) . '%' ),
					array( 'REGEXP', 's:9:"post_type";(' . $named . '|a:[0-9]+:[{](i:[0-9]+;s:[0-9]+:"[^"]*";)*i:[0-9]+;' . $named . ')', $likes ),
				);
			}
			foreach ( self::bricksQueriesOver( $post_types ) as $id ) {
				$bricks[] = array( array( 'LIKE', '%s:2:"id";s:' . strlen( $id ) . ':"' . self::like( $id ) . '";%' ) );
			}
			// A component's loop is in no page's tree: the page holds an instance, `cid` => its id.
			foreach ( self::bricksComponentsOver( $post_types ) as $cid ) {
				$bricks[] = array( self::BRICKS_INSTANCE, array( 'LIKE', '%' . self::like( 's:3:"cid";s:' . strlen( $cid ) . ':"' . $cid . '";' ) . '%' ) );
			}
			// WooCommerce's Products element forces its query to products and stores no type.
			if ( in_array( 'product', $post_types, true ) ) {
				$bricks[] = array( array( 'LIKE', '%' . self::like( 's:4:"name";s:20:"woocommerce-products";' ) . '%' ) );
			}
		}
		return array(
			'content'    => $content,
			'bricks'     => $bricks,
			'components' => $components,
		);
	}

	/**
	 * Does a classic widget print a loop over the batch? A widget prints on every page its sidebar shows, which no
	 * statement can list — everywhere.
	 *
	 * @param string[]                                                          $post_types
	 * @param array<int, array<int, array{0: string, 1: string, 2?: string[]}>> $content
	 */
	private static function widgetsLoop( array $post_types, array $content ): bool {
		$registered = $GLOBALS['wp_registered_sidebars'] ?? array();
		$sidebars   = is_array( $registered ) && array() !== $registered ? get_option( 'sidebars_widgets' ) : null;
		if ( ! is_array( $sidebars ) ) {
			return false;
		}
		foreach ( $sidebars as $sidebar => $widgets ) {
			if ( 'wp_inactive_widgets' === $sidebar || ! isset( $registered[ $sidebar ] ) || ! is_array( $widgets ) ) {
				continue;
			}
			foreach ( $widgets as $widget ) {
				if ( ! is_string( $widget ) || 1 !== preg_match( '/^(.+)-(\d+)$/', $widget, $m ) ) {
					continue;
				}
				$base = $m[1];
				if ( isset( self::WIDGETS_OVER[ $base ] ) && in_array( self::WIDGETS_OVER[ $base ], $post_types, true ) ) {
					return true;
				}
				if ( isset( self::WIDGET_BODIES[ $base ] ) ) {
					$instances = get_option( 'widget_' . $base );
					$instance  = is_array( $instances ) ? ( $instances[ (int) $m[2] ] ?? null ) : null;
					$body      = is_array( $instance ) && is_string( $instance[ self::WIDGET_BODIES[ $base ] ] ?? null ) ? $instance[ self::WIDGET_BODIES[ $base ] ] : '';
					if ( '' !== $body && self::holds( $content, $body ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * The registered patterns whose content loops over the batch, and, to a fixed point, those that insert one of
	 * them by slug. A page inserting one by slug prints that loop though no row holds it.
	 *
	 * @param array<int, array<int, array{0: string, 1: string, 2?: string[]}>> $alternatives
	 * @return string[]
	 */
	private static function patternsOver( array $alternatives ): array {
		if ( array() === $alternatives || ! class_exists( '\WP_Block_Patterns_Registry' ) || ! method_exists( '\WP_Block_Patterns_Registry', 'get_instance' ) ) {
			return array();
		}
		$contents = array();
		foreach ( (array) \WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern ) {
			$name = is_array( $pattern ) && is_string( $pattern['name'] ?? null ) ? $pattern['name'] : '';
			$text = is_array( $pattern ) && is_string( $pattern['content'] ?? null ) ? $pattern['content'] : '';
			if ( '' !== $name && '' !== $text ) {
				$contents[ $name ] = $text;
			}
		}
		$looping = array();
		foreach ( $contents as $name => $text ) {
			if ( self::holds( $alternatives, $text ) ) {
				$looping[ $name ] = true;
			}
		}
		do {
			$grew = false;
			foreach ( $contents as $name => $text ) {
				if ( isset( $looping[ $name ] ) || ! str_contains( $text, '<!-- wp:pattern {' ) ) {
					continue;
				}
				foreach ( array_keys( $looping ) as $inner ) {
					if ( str_contains( $text, '"slug":"' . $inner . '"' ) ) {
						$looping[ $name ] = true;
						$grew             = true;
						break;
					}
				}
			}
		} while ( $grew );
		return array_map( 'strval', array_keys( $looping ) );
	}

	/**
	 * Does $text satisfy one of the alternatives as the statement would? LIKE as MySQL's,
	 * REGEXP as PCRE (conditions() writes POSIX, read alike in both).
	 *
	 * @param array<int, array<int, array{0: string, 1: string, 2?: string[]}>> $alternatives
	 */
	private static function holds( array $alternatives, string $text ): bool {
		foreach ( $alternatives as $all ) {
			$ok = true;
			foreach ( $all as $test ) {
				if ( ! ( 'REGEXP' === $test[0] ? 1 === preg_match( '/' . str_replace( '/', '\/', $test[1] ) . '/', $text ) : self::likes( $test[1], $text ) ) ) {
					$ok = false;
					break;
				}
			}
			if ( $ok ) {
				return true;
			}
		}
		return false;
	}

	/** MySQL's LIKE with `\` as the escape character, read in PHP. */
	private static function likes( string $pattern, string $text ): bool {
		$re = '';
		$n  = strlen( $pattern );
		for ( $i = 0; $i < $n; $i++ ) {
			$c = $pattern[ $i ];
			if ( '\\' === $c && $i + 1 < $n ) {
				$re .= preg_quote( $pattern[ ++$i ], '/' );
			} elseif ( '%' === $c ) {
				$re .= '.*';
			} elseif ( '_' === $c ) {
				$re .= '.';
			} else {
				$re .= preg_quote( $c, '/' );
			}
		}
		return 1 === preg_match( '/^' . $re . '$/s', $text );
	}

	/**
	 * The `etch_loops` presets over one of $post_types: id (what `loopId` holds) => friendly
	 * `key` ('' if none), the two names a component's loop property accepts.
	 *
	 * @param string[] $post_types
	 * @return array<string, string>
	 */
	private static function etchLoopsOver( array $post_types ): array {
		$keys = array();
		foreach ( self::etchQueryPresets() as $id => $preset ) {
			if ( self::covers( $preset['args']['post_type'] ?? '', $post_types ) ) {
				$keys[ $id ] = $preset['key'];
			}
		}
		return $keys;
	}

	/**
	 * The `etch_loops` presets Etch runs as a WP_Query: id => friendly `key`, `args` and whether
	 * `Admin\LoopShown` can measure the concrete post list (`measurable`, false when a
	 * `woo-products` preset carries filters, relations, inherit mode or Woo lookup ordering — still
	 * returned here so `etchLoopsOver()` purges pages on product changes). Mirrors
	 * EtchDataGlobalLoop::extract_and_validate_data() (no type or no args: nothing printed).
	 *
	 * @return array<string, array{key: string, args: array<mixed>, measurable?: bool}>
	 */
	public static function etchQueryPresets(): array {
		$loops   = get_option( 'etch_loops' );
		$presets = array();
		foreach ( is_array( $loops ) ? $loops : array() as $key => $loop ) {
			$config = is_array( $loop ) && is_array( $loop['config'] ?? null ) ? $loop['config'] : array();
			$type   = $config['type'] ?? null;
			if ( 'wp-query' === $type && is_array( $config['args'] ?? null ) ) {
				$presets[ (string) $key ] = array(
					'key'  => is_string( $loop['key'] ?? null ) ? $loop['key'] : '',
					'args' => $config['args'],
				);
			} elseif ( 'woo-products' === $type ) {
				$raw        = is_array( $config['args'] ?? null ) ? $config['args'] : array();
				$measurable = 'inherit' !== ( $raw['mode'] ?? '' ) && ! self::wooProductsFiltered( $raw );
				$args       = array( 'post_type' => 'product' );
				if ( $measurable ) {
					$per                    = $raw['per_page'] ?? null;
					$args['posts_per_page'] = is_numeric( $per ) ? (int) $per : ( is_string( $per ) && '' !== $per ? $per : 12 );
					$default_order          = get_option( 'woocommerce_default_catalog_orderby', 'menu_order' );
					$raw_order              = is_string( $raw['orderby'] ?? null ) && '' !== $raw['orderby']
						? $raw['orderby']
						: ( is_scalar( $default_order ) ? (string) $default_order : '' );
					$orderby                = '' !== $raw_order ? strtolower( $raw_order ) : 'menu_order';
					if ( in_array( $orderby, array( 'menu_order', 'date', 'title', 'id' ), true ) ) {
						$map             = array(
							'menu_order' => 'menu_order title',
							'date'       => 'date ID',
							'title'      => 'title',
							'id'         => 'ID',
						);
						$args['orderby'] = $map[ $orderby ];
						$args['order']   = is_string( $raw['order'] ?? null ) && '' !== $raw['order']
							? strtoupper( $raw['order'] )
							: ( 'date' === $orderby ? 'DESC' : 'ASC' );
					} else {
						$measurable = false;
					}
					if ( is_numeric( $raw['offset'] ?? null ) && (int) $raw['offset'] > 0 ) {
						$args['offset'] = (int) $raw['offset'];
					}
					if ( $measurable ) {
						$hidden = array();
						$rv     = $raw['respect_visibility'] ?? true;
						if ( false !== $rv && 'false' !== $rv && 0 !== $rv && '0' !== $rv ) {
							$hidden[] = 'exclude-from-catalog';
						}
						if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
							$hidden[] = 'outofstock';
						}
						if ( array() !== $hidden ) {
							$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- mirrors Etch ProductsQuery::visibility_filters()
								array(
									'taxonomy' => 'product_visibility',
									'field'    => 'slug',
									'terms'    => $hidden,
									'operator' => 'NOT IN',
								),
							);
						}
					}
				}
				$presets[ (string) $key ] = array(
					'key'        => is_string( $loop['key'] ?? null ) ? $loop['key'] : '',
					'args'       => $args,
					'measurable' => $measurable,
				);
			}
		}
		return $presets;
	}

	/**
	 * Whether a `woo-products` preset carries filters, relations or paging args that plain
	 * `WP_Query` in `Admin\LoopShown` does not replicate (`Etch\WooCommerce\ProductsQuery`).
	 *
	 * @param array<mixed> $raw
	 */
	private static function wooProductsFiltered( array $raw ): bool {
		if ( array_key_exists( 'include', $raw ) ) {
			return true;
		}
		foreach ( array( 'featured', 'on_sale' ) as $flag ) {
			if ( ! empty( $raw[ $flag ] ) && 'false' !== $raw[ $flag ] ) {
				return true;
			}
		}
		foreach ( array( 'category', 'tag', 'brand', 'type', 'attribute', 'exclude', 'price_min', 'price_max', 'stock_status', 'relation', 'page' ) as $k ) {
			if ( isset( $raw[ $k ] ) && '' !== $raw[ $k ] && array() !== $raw[ $k ] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The Bricks global queries, read where Bricks reads them (Database::get_global_queries() honours the
	 * network's main-site setting; the option before 2.3.2). Public for Admin\LoopShown, like etchQueryPresets().
	 *
	 * @return array<mixed>
	 */
	public static function bricksGlobalQueries(): array {
		$queries = ! Documents::off( 'bricks-loops' ) && method_exists( '\Bricks\Database', 'get_global_queries' ) ? \Bricks\Database::get_global_queries() : get_option( 'bricks_global_queries' );
		return is_array( $queries ) ? $queries : array();
	}

	/**
	 * The ids of the Bricks global queries over one of $post_types (bricksGlobalQueries()).
	 *
	 * @param string[] $post_types
	 * @return string[]
	 */
	private static function bricksQueriesOver( array $post_types ): array {
		$ids = array();
		foreach ( self::bricksGlobalQueries() as $query ) {
			$settings = is_array( $query ) && is_array( $query['settings'] ?? null ) ? $query['settings'] : array();
			$id       = is_array( $query ) ? (string) ( $query['id'] ?? '' ) : '';
			if ( '' !== $id && 'post' === (string) ( $settings['objectType'] ?? 'post' ) && empty( $settings['is_archive_main_query'] ) && self::covers( $settings['post_type'] ?? '', $post_types ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * The published Bricks documents whose loop names no post type, for a batch with posts: SQL cannot scope the
	 * absence to one query, so documents with any loop are walked (bricksElementLoops(), at most 3 × MOST).
	 *
	 * @param string[] $post_types
	 * @return array<int, array{ID: mixed, post_type: mixed}>|null
	 */
	private static function bricksUnnamedLoops( array $post_types ): ?array {
		global $wpdb;
		[ $where, $where_args ] = self::where(
			'm.meta_value',
			array(
				array( array( 'LIKE', '%' . self::like( 's:7:"hasLoop";' ) . '%' ) ),
				array( array( 'LIKE', '%' . self::like( 's:4:"name";s:5:"posts";' ) . '%' ) ),
				array( array( 'LIKE', '%' . self::like( 's:4:"name";s:8:"carousel";' ) . '%' ) ),
			)
		);
		$rows = self::rows(
			"SELECT p.ID, p.post_type, m.meta_value, t.meta_value AS template_type FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = %s WHERE m.meta_key IN (%s, %s, %s) AND p.post_status = 'publish' AND " . $where,
			array_merge( array( self::BRICKS_TEMPLATE_TYPE, Documents::META_CONTENT, Documents::META_HEADER, Documents::META_FOOTER ), $where_args ),
			self::MOST * 3
		);
		if ( null === $rows ) {
			return null;
		}
		$global = self::bricksQueriesOver( $post_types );
		$out    = array();
		foreach ( $rows as $row ) {
			$row_type = is_scalar( $row['post_type'] ?? null ) ? (string) $row['post_type'] : '';
			$tpl_type = is_scalar( $row['template_type'] ?? null ) ? (string) $row['template_type'] : '';
			$merged   = Documents::TEMPLATE_POST_TYPE === $row_type && in_array( $tpl_type, self::BRICKS_MERGING, true );
			foreach ( self::tree( $row['meta_value'] ?? null ) as $element ) {
				if ( is_array( $element ) && self::bricksElementLoops( $element, $post_types, $global, $merged ) ) {
					$out[] = array(
						'ID'        => $row['ID'] ?? 0,
						'post_type' => $row['post_type'] ?? '',
					);
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * The published Elementor documents with a Pro widget that lists the batch, walked in PHP from
	 * `_elementor_data`: `<group>_post_type` is ABSENT at its default, `post`, which SQL cannot see.
	 *
	 * @param string[] $post_types
	 * @return array<int, array{ID: mixed, post_type: mixed}>|null
	 */
	private static function elementorLoopRows( array $post_types ): ?array {
		global $wpdb;
		if ( ! defined( 'ELEMENTOR_PRO_VERSION' ) ) {
			return array();
		}
		$alternatives = array();
		foreach ( array_keys( self::ELEMENTOR_LOOPS ) as $widget ) {
			$alternatives[] = array( array( 'LIKE', '%"widgetType":"' . self::like( $widget ) . '"%' ) );
		}
		[ $where, $where_args ] = self::where( 'm.meta_value', $alternatives );
		$rows                   = self::rows( "SELECT p.ID, p.post_type, m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_status = 'publish' AND " . $where, array_merge( array( '_elementor_data' ), $where_args ), self::MOST * 3 );
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $row ) {
			$data = is_string( $row['meta_value'] ?? null ) ? json_decode( $row['meta_value'], true ) : null;
			if ( is_array( $data ) && self::elementorLoops( $data, $post_types ) ) {
				$out[] = array(
					'ID'        => $row['ID'] ?? 0,
					'post_type' => $row['post_type'] ?? '',
				);
			}
		}
		return $out;
	}

	/**
	 * Does an Elementor element list, at any depth, hold a widget that lists one of $post_types? `current_query`
	 * is the archive's main query; `by_id` (posts picked by hand) and `related` may print any type.
	 *
	 * @param array<mixed> $elements
	 * @param string[]     $post_types
	 */
	private static function elementorLoops( array $elements, array $post_types ): bool {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$widget = is_string( $element['widgetType'] ?? null ) ? $element['widgetType'] : '';
			if ( isset( self::ELEMENTOR_LOOPS[ $widget ] ) ) {
				$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();
				$source   = $settings[ self::ELEMENTOR_LOOPS[ $widget ] . '_post_type' ] ?? 'post';
				if ( in_array( $source, array( 'by_id', 'related' ), true ) || ( 'current_query' !== $source && self::covers( $source, $post_types ) ) ) {
					return true;
				}
			}
			if ( is_array( $element['elements'] ?? null ) && self::elementorLoops( $element['elements'], $post_types ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The published documents whose JetEngine Listing Grid prints the batch: the listing names its type, the grid
	 * names the listing (`lisitng_id`, JetEngine's spelling).
	 *
	 * @param string[] $post_types
	 * @return array<int, array<string, mixed>>|null
	 */
	private static function jetEngineRows( array $post_types ): ?array {
		global $wpdb;
		if ( ! class_exists( '\Jet_Engine' ) ) {
			return array();
		}
		$alternatives = array();
		foreach ( $post_types as $post_type ) {
			if ( 1 === preg_match( '/^[a-z0-9_-]+$/', $post_type ) ) {
				$alternatives[] = array( array( 'LIKE', '%' . self::like( 's:17:"listing_post_type";s:' . strlen( $post_type ) . ':"' . $post_type . '";' ) . '%' ) );
				$alternatives[] = array( array( 'LIKE', '%' . self::like( 's:9:"post_type";s:' . strlen( $post_type ) . ':"' . $post_type . '";' ) . '%' ) );
			}
		}
		if ( array() === $alternatives ) {
			return array();
		}
		[ $where, $where_args ] = self::where( 'm.meta_value', $alternatives );
		$listings               = self::rows( "SELECT DISTINCT p.ID, p.post_type FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type = %s AND m.meta_key IN (%s, %s) AND p.post_status = 'publish' AND " . $where, array_merge( array( self::JET_LISTING, '_elementor_page_settings', '_listing_data' ), $where_args ), self::MOST * 3 );
		if ( null === $listings ) {
			return null;
		}
		$ids = array();
		foreach ( $listings as $listing ) {
			$id = is_numeric( $listing['ID'] ?? null ) ? (int) $listing['ID'] : 0;
			if ( $id > 0 ) {
				$ids[] = (string) $id;
			}
		}
		if ( array() === $ids ) {
			return array();
		}
		$content = array();
		$metas   = array();
		foreach ( $ids as $id ) {
			$content[] = array( array( 'LIKE', '%<!-- wp:jet-engine/listing-grid {%' ), array( 'LIKE', '%"lisitng_id":"' . $id . '"%' ) );
			$metas[]   = array( array( 'LIKE', '%"lisitng_id":"' . $id . '"%' ) );
			$metas[]   = array( array( 'LIKE', '%' . self::like( 's:10:"lisitng_id";s:' . strlen( $id ) . ':"' . $id . '";' ) . '%' ) );
		}
		$types                        = array_values( array_unique( array_merge( self::hostTypes(), array( self::JET_LISTING ) ) ) );
		[ $in_content, $content_args ] = self::where( 'post_content', $content );
		[ $in_meta, $meta_args ]       = self::where( 'm.meta_value', $metas );
		$rows                          = self::rows(
			"SELECT ID, post_type FROM {$wpdb->posts} WHERE post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ") AND post_status = 'publish' AND " . $in_content
			. " UNION SELECT p.ID, p.post_type FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key IN (%s, %s, %s, %s) AND p.post_status = 'publish' AND " . $in_meta,
			array_merge( $types, $content_args, array( '_elementor_data', Documents::META_CONTENT, Documents::META_HEADER, Documents::META_FOOTER ), $meta_args )
		);
		if ( null === $rows ) {
			return null;
		}
		foreach ( $rows as $row ) {
			if ( self::JET_LISTING === ( is_scalar( $row['post_type'] ?? null ) ? (string) $row['post_type'] : '' ) ) {
				return null;
			}
		}
		return $rows;
	}

	/**
	 * A stored Bricks tree as an array, unserialized with no class allowed.
	 *
	 * @param mixed $value
	 * @return array<mixed>
	 */
	private static function tree( $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) || ! str_starts_with( $value, 'a:' ) ) {
			return array();
		}
		$tree = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- a corrupt row is no tree, not a notice at shutdown
		return is_array( $tree ) ? $tree : array();
	}

	/**
	 * The ids of the Bricks components whose elements loop over one of $post_types, and, to a fixed point, of
	 * those holding an instance of one. A page carries only the instance (`cid`).
	 *
	 * @param string[] $post_types
	 * @return string[]
	 */
	private static function bricksComponentsOver( array $post_types ): array {
		$all      = ! Documents::off( 'bricks-loops' ) && method_exists( '\Bricks\Component_Repository', 'get_all' ) ? \Bricks\Component_Repository::get_all() : Components::all();
		$elements = array();
		foreach ( is_array( $all ) ? $all : array() as $component ) {
			$id = is_array( $component ) && is_scalar( $component['id'] ?? null ) ? (string) $component['id'] : '';
			if ( '' !== $id && is_array( $component['elements'] ?? null ) ) {
				$elements[ $id ] = $component['elements'];
			}
		}
		if ( array() === $elements ) {
			return array();
		}
		$global  = self::bricksQueriesOver( $post_types );
		$looping = array();
		foreach ( $elements as $id => $tree ) {
			foreach ( $tree as $element ) {
				if ( is_array( $element ) && self::bricksElementLoops( $element, $post_types, $global ) ) {
					$looping[ $id ] = true;
					break;
				}
			}
		}
		do {
			$grew = false;
			foreach ( $elements as $id => $tree ) {
				if ( isset( $looping[ $id ] ) ) {
					continue;
				}
				foreach ( $tree as $element ) {
					if ( is_array( $element ) && is_scalar( $element['cid'] ?? null ) && isset( $looping[ (string) $element['cid'] ] ) ) {
						$looping[ $id ] = true;
						$grew           = true;
						break;
					}
				}
			}
		} while ( $grew );
		return array_map( 'strval', array_keys( $looping ) );
	}

	/**
	 * Does one stored Bricks element print a loop over one of $post_types, read as Bricks runs it (`hasLoop`,
	 * Posts, a posts Carousel; Woo's Products forced to products)?
	 *
	 * @param array<mixed> $element
	 * @param string[]     $post_types
	 * @param string[]     $global_ids bricksQueriesOver( $post_types )
	 */
	private static function bricksElementLoops( array $element, array $post_types, array $global_ids, bool $merged = false ): bool {
		$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();
		$name     = is_string( $element['name'] ?? null ) ? $element['name'] : '';
		if ( 'woocommerce-products' === $name ) {
			return empty( $settings['is_archive_main_query'] ) && in_array( 'product', $post_types, true );
		}
		if ( empty( $settings['hasLoop'] ) && 'posts' !== $name && ! ( 'carousel' === $name && 'posts' === ( $settings['type'] ?? '' ) ) ) {
			return false;
		}
		$query = is_array( $settings['query'] ?? null ) ? $settings['query'] : array();
		if ( is_scalar( $query['id'] ?? null ) && '' !== (string) $query['id'] ) {
			return in_array( (string) $query['id'], $global_ids, true );
		}
		if ( 'post' !== (string) ( $query['objectType'] ?? 'post' ) || ! empty( $query['is_archive_main_query'] ) ) {
			return false;
		}
		if ( $merged && empty( $query['disable_query_merge'] ) && array() === array_filter( (array) ( $query['post_type'] ?? array() ), static fn( $one ): bool => is_scalar( $one ) && '' !== (string) $one ) ) {
			return false;
		}
		return self::covers( $query['post_type'] ?? '', $post_types );
	}

	/**
	 * Does a loop's post_type setting cover one of $post_types? None means posts; 'any' and a render-time value
	 * ($param, {expression}) cover every type.
	 *
	 * @param mixed    $setting
	 * @param string[] $post_types
	 */
	private static function covers( $setting, array $post_types ): bool {
		$named = array_filter( array_map( 'strval', array_filter( (array) $setting, 'is_scalar' ) ), static fn( string $one ): bool => '' !== $one );
		if ( array() === $named ) {
			return in_array( 'post', $post_types, true );
		}
		foreach ( $named as $one ) {
			if ( in_array( $one, $post_types, true ) || 'any' === $one || str_contains( $one, '$' ) || str_contains( $one, '{' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The types a loop can live in: every public type, the EVERYWHERE ones and SYNCED. Named,
	 * so the statement uses the (post_type, post_status) index and skips revisions.
	 *
	 * @return string[]
	 */
	private static function hostTypes(): array {
		$public = function_exists( 'get_post_types' ) ? array_map( 'strval', array_values( (array) get_post_types( array( 'public' => true ) ) ) ) : array( 'post', 'page' );
		return array_values( array_unique( array_merge( array_diff( $public, array( 'attachment' ) ), self::EVERYWHERE, array( self::SYNCED ) ) ) );
	}

	/**
	 * The types a synced pattern can be inserted in: the hosts and every other registered type, since a theme
	 * builder's element (no public type, hooked in by rules) may insert one — landsOn() then answers everywhere.
	 *
	 * @param string[] $hosts hostTypes()
	 * @return string[]
	 */
	private static function insertingTypes( array $hosts ): array {
		$all = function_exists( 'get_post_types' ) ? array_map( 'strval', array_values( (array) get_post_types() ) ) : array();
		return array_values( array_unique( array_merge( $hosts, array_diff( $all, array( 'attachment', 'revision' ) ) ) ) );
	}

	/**
	 * Is a document of this type a page a visitor lands on, so a loop or pattern it holds is on
	 * its own URL only? Not for explicit template/pattern types (`zero_lingua/purge_template_types`),
	 * nor for types WordPress deems non-viewable.
	 */
	public static function landsOn( string $type ): bool {
		if ( '' === $type || in_array( $type, self::templateTypes(), true ) ) {
			return false;
		}
		return ! function_exists( 'is_post_type_viewable' ) || is_post_type_viewable( $type );
	}

	/**
	 * Post types no visitor lands on directly (templates, patterns, navigation, listings),
	 * filtered via `zero_lingua/purge_template_types` and normalised to a list of strings.
	 *
	 * @return list<string>
	 */
	private static function templateTypes(): array {
		$types = function_exists( 'apply_filters' ) ? Hooks::filter( 'zero_lingua/purge_template_types', self::TEMPLATE_TYPES ) : self::TEMPLATE_TYPES;
		if ( ! is_array( $types ) ) {
			return self::TEMPLATE_TYPES;
		}
		$out = array();
		foreach ( $types as $type ) {
			if ( is_string( $type ) && '' !== $type ) {
				$out[] = $type;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The WHERE of one column, and its arguments in placeholder order.
	 *
	 * @param array<int, array<int, array{0: string, 1: string, 2?: string[]}>> $alternatives
	 * @return array{0: string, 1: string[]}
	 */
	private static function where( string $column, array $alternatives ): array {
		$groups = array();
		foreach ( $alternatives as $i => $all ) {
			$key              = count( $all ) > 1 ? $all[0][0] . ' ' . $all[0][1] : '#' . $i;
			$groups[ $key ][] = $all;
		}
		$any  = array();
		$args = array();
		foreach ( $groups as $members ) {
			if ( 1 === count( $members ) ) {
				$any[] = self::tests( $column, $members[0], $args );
				continue;
			}
			$head = self::tests( $column, array( $members[0][0] ), $args );
			$rest = array();
			foreach ( $members as $all ) {
				$rest[] = self::tests( $column, array_slice( $all, 1 ), $args );
			}
			$any[] = '(' . $head . ' AND (' . implode( ' OR ', $rest ) . '))';
		}
		return array( '(' . implode( ' OR ', $any ) . ')', $args );
	}

	/**
	 * One alternative's tests, ANDed; each pattern appended to $args in its placeholder's order.
	 *
	 * @param array<int, array{0: string, 1: string, 2?: string[]}> $all
	 * @param string[]                                             $args
	 */
	private static function tests( string $column, array $all, array &$args ): string {
		$each = array();
		foreach ( $all as $test ) {
			if ( 'REGEXP' !== $test[0] ) {
				$each[] = $column . ' LIKE CAST(%s AS BINARY)';
				$args[] = $test[1];
				continue;
			}
			if ( empty( $test[2] ) ) {
				$each[] = $column . ' REGEXP %s';
				$args[] = $test[1];
				continue;
			}
			// A row too long for the REGEXP (REGEXP_MOST) is answered by its LIKEs; CASE runs one branch.
			$likes = array();
			foreach ( $test[2] as $pattern ) {
				$likes[] = $column . ' LIKE CAST(%s AS BINARY)';
				$args[]  = $pattern;
			}
			$each[] = '(CASE WHEN LENGTH(' . $column . ') > ' . self::REGEXP_MOST . ' THEN (' . implode( ' OR ', $likes ) . ') ELSE ' . $column . ' REGEXP %s END)';
			$args[] = $test[1];
		}
		return '(' . implode( ' AND ', $each ) . ')';
	}

	/** wpdb::esc_like(), without asking for the instance. */
	private static function like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}
}
