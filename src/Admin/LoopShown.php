<?php
/**
 * The posts a page's query loops show (Etch, Gutenberg, Bricks), stored on the page and measured only after a
 * write that can change them (decision 16; what is read, stored and when: docs/ ESTADO-092.md §3, limits §14).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Bricks\Documents;
use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Frontend\LoopPages;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Translate\MembershipCollector;
use ZeroLingua\Translate\Status;

final class LoopShown {

	/** The most posts one loop is read for: its own limit when lower. */
	public const PER_LOOP = 20;

	/** The most distinct loops one page is measured by. */
	public const LOOPS = 20;

	/** The most pages one request's writes measure at its shutdown (flush()); the rest wait for the event. */
	public const MOST = 20;

	/** How many pages one round of the event measures off the queue, and as many of the walk (onSweep()). */
	public const BATCH = 50;

	/** Seconds one run of the event spends, round after round (Detect\Scan's and Core\Recollector's). */
	public const CRON_BUDGET = 20.0;

	/** The shutdown priority flush() runs at: past the default's writes (note()), before Seam\PassMemo's PHP_INT_MAX. */
	public const FLUSH_AT = 1000;

	/** How many posts past its limit a loop is read where a language's gaps may need filling. */
	private const SPARE = 10;

	/** How deep components inside components are followed. */
	private const DEPTH = 4;

	/** Where Etch keeps a component's property definitions, defaults included (CachedPattern::load_pattern()). */
	private const ETCH_COMPONENT_PROPERTIES = 'etch_component_properties';

	/** Etch's `$param ?? default` (LoopHandlerInterface::extract_default_params()). */
	private const DEFAULT_PARAM = '/(\$\w+)\s*\?\?\s*(-?\d+(?:\.\d+)?|true|false|\'[^\']*\')/';

	/** What a page's markup holds before it can hold a loop: nothing else is parsed, nor walked by sweep(). */
	public const MARKERS = array( '<!-- wp:etch/loop', '<!-- wp:etch/component', '<!-- wp:query', '<!-- wp:latest-posts', '<!-- wp:woocommerce/product-collection' );

	/** The query vars the read fixes itself: a loop's own value for them is not sent. */
	private const FIXED = array( 'post_type', 'post_status', 'posts_per_page', 'numberposts', 'nopaging', 'paged', 'page', 'fields', 'no_found_rows', 'suppress_filters', 'cache_results', 'update_post_meta_cache', 'update_post_term_cache', 'lazy_load_term_meta', 'ignore_sticky_posts', 'perm' );

	/** The orders core's WP_Query sorts by without a meta key or a seed. */
	private const ORDERS = array( 'date', 'title', 'modified', 'menu_order', 'ID', 'name', 'author', 'parent', 'comment_count' );

	/** @var \Closure(array<string,mixed>): int[] one loop's query, answered with post ids */
	private \Closure $query;

	/** @var \Closure(): string[] the types the panel lists */
	private \Closure $types;

	/** @var string[]|null */
	private ?array $listed = null;

	/** @var array<string, array{key: string, args: array<mixed>, measurable?: bool}>|null */
	private ?array $presets = null;

	/** @var array<int, list<array{types: string[], limit: int, args: array<string, mixed>}>> page id => its loops */
	private array $loops = array();

	/** @var array<string, int[]> a loop's signature => the posts it shows */
	private array $ran = array();

	/** @var array<int, array<string, string>> component id => its loop properties' defaults (loopProperties()) */
	private array $loop_properties = array();

	/** @var array<string, array{0: array<string, array{types: string[], limit: int, args: array<string, mixed>}>, 1: array<int, true>}> "component id:depth" => the loops its own document holds, and the components it walked */
	private array $inside = array();

	/** @var array<int, true> the components the walk in progress has reached */
	private array $walked = array();

	/** @var array<int, int[]> page id => the components its walk reached */
	private array $refs = array();

	/** @var array<string, true> the tokens this request's writes noted (note()), for flush() at shutdown */
	private static array $noted = array();

	/** flush() has run in this request: a later note() is flushed at once. */
	private static bool $flushed = false;

	/**
	 * @param \Closure|null $query One loop's query vars => the post ids it shows (WP_Query by default).
	 * @param \Closure|null $types The post types the panel lists (the public ones but attachments by default).
	 */
	public function __construct( ?\Closure $query = null, ?\Closure $types = null ) {
		$this->query = $query ?? static function ( array $vars ): array {
			$found = new \WP_Query( $vars );
			return array_map( static fn( $p ): int => $p instanceof \WP_Post ? (int) $p->ID : (int) $p, (array) $found->posts );
		};
		$this->types = $types ?? static fn(): array => array_values( array_diff( array_map( 'strval', array_values( (array) get_post_types( array( 'public' => true ) ) ) ), array( 'attachment' ) ) );
	}

	/**
	 * MEASURE ONE PAGE AND STORE WHAT ITS LOOPS SHOW (the two metas, see the class docblock):
	 * its loops, LOOPS at most, each read to its first page — per target language where the
	 * site restricts content — less the page itself.
	 */
	public function measure( int $post_id ): void {
		$post  = get_post( $post_id );
		$loops = $post && in_array( (string) $post->post_type, $this->listed(), true ) && in_array( $post->post_status, MembershipCollector::LIVE, true ) ? array_slice( $this->loopsOf( $post_id ), 0, self::LOOPS ) : array();
		$langs = array() === $loops || ! PostAbsent::has( PostAbsent::ROWS )
			? array()
			: array_values( array_map( static fn( array $l ): string => is_scalar( $l['code'] ?? null ) ? (string) $l['code'] : '', array_filter( ( new Registry() )->enabled(), static fn( array $l ): bool => empty( $l['default'] ) ) ) );
		$langs = array() === $langs ? array( '' ) : $langs; // '' — every language alike: nothing to trim
		$absent = new PostAbsent();
		$in     = array(); // post id => language => true
		$by     = array();
		foreach ( $loops as $loop ) {
			// A comment count moves only this order, and without save_post: a token of its own.
			$order = str_contains( (string) wp_json_encode( $loop['args']['orderby'] ?? '' ), 'comment_count' ) ? ':comments' : '';
			foreach ( $loop['types'] as $type ) {
				$by[ 't:' . $type ]          = true;
				$by[ 't:' . $type . $order ] = true;
			}
			$found = $this->run( $loop, array( '' ) === $langs ? 0 : self::SPARE );
			if ( array( '' ) !== $langs ) {
				$absent->prime( PostAbsent::POST, $found );
			}
			foreach ( $langs as $lang ) {
				$kept = array_filter( $found, static fn( int $id ): bool => '' === $lang || $absent->serves( PostAbsent::POST, $id, $lang ) );
				foreach ( array_slice( $kept, 0, $loop['limit'] ) as $id ) {
					$in[ $id ][ $lang ] = true;
				}
			}
		}
		unset( $in[ $post_id ] ); // a page that lists itself shows itself: its own text says it
		$shown = array();
		foreach ( $in as $id => $where ) {
			foreach ( count( $where ) === count( $langs ) ? array( '' ) : array_keys( $where ) as $lang ) {
				$shown[] = ( '' === $lang ? '' : $lang . ':' ) . $id;
			}
		}
		foreach ( array() === $loops ? array() : $this->refs[ $post_id ] ?? array() as $ref ) {
			$by[ 'c:' . $ref ] = true;
		}
		self::store( $post_id, Status::SHOWN_META, $shown );
		self::store( $post_id, Status::SHOWN_BY_META, array_keys( $by ) );
	}

	/** A write that can change some page's loops (`p:<id>`, `t:<type>`, `t:<type>:comments`, `c:<id>`), from Core\Plugin's closures. */
	public static function note( string $token ): void {
		$first                 = array() === self::$noted;
		self::$noted[ $token ] = true;
		if ( self::$flushed ) {
			( new self() )->flush();
		} elseif ( $first ) {
			add_action( 'shutdown', static fn() => ( new self() )->flush(), self::FLUSH_AT, 0 );
		}
	}

	/**
	 * At shutdown: the posts saved and the pages whose `_zl_shown_by` names a token (one indexed read), MOST at
	 * most measured here; the rest queued for the event.
	 */
	public function flush(): void {
		self::$flushed = true;
		$pages         = array();
		$named         = array();
		foreach ( array_keys( self::$noted ) as $token ) {
			if ( str_starts_with( $token, 'p:' ) ) {
				$pages[ (int) substr( $token, 2 ) ] = true;
			} else {
				$named[] = $token;
			}
		}
		self::$noted = array();
		if ( array() !== $named ) {
			global $wpdb;
			$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value IN (" . implode( ', ', array_fill( 0, count( $named ), '%s' ) ) . ')', array_merge( array( Status::SHOWN_BY_META ), $named ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.SlowDBQuery
			foreach ( $ids as $id ) {
				$pages[ (int) $id ] = true;
			}
		}
		unset( $pages[0] );
		$pages = array_keys( $pages );
		$here  = wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || current_user_can( 'edit_posts' ) ? self::MOST : 0;
		$this->each( array_slice( $pages, 0, $here ) );
		$rest = array_slice( $pages, $here );
		self::queue( array() === $rest ? array() : $this->pages( 'ID IN (' . implode( ', ', array_fill( 0, count( $rest ), '%d' ) ) . ')', $rest ) );
	}

	/**
	 * The walk: $limit pages past the cursor, each measured; true once over (or none pending). Only restart()
	 * writes a cursor (Persisted::SHOWN_SWEEP); a missing one is no walk.
	 */
	public function sweep( int $limit = self::BATCH ): bool {
		$walk = self::fresh( Persisted::SHOWN_SWEEP );
		if ( ! is_array( $walk ) ) {
			return true;
		}
		$limit = max( 1, $limit );
		$ids   = $this->pages( 'ID > %d', array( (int) ( $walk['after'] ?? 0 ) ), 'ORDER BY ID ASC LIMIT ' . $limit );
		$this->each( $ids );
		if ( self::fresh( Persisted::SHOWN_SWEEP ) !== $walk ) {
			return false;
		}
		if ( count( $ids ) < $limit ) {
			delete_option( Persisted::SHOWN_SWEEP );
			return true;
		}
		update_option( Persisted::SHOWN_SWEEP, array( 'after' => (int) end( $ids ) ) + $walk, false );
		return false;
	}

	/**
	 * EVERY PAGE MEASURED AGAIN on WP-cron, from the first, a walk in progress too: what every
	 * loop reads changed (a preset, a global query, `posts_per_page`, the languages it is trimmed
	 * for), or nothing watched the writes (an activation, the Upgrader's first pass). Without $arm
	 * (asleep: nothing would run it) the cursor waits for whoever wakes the engine (Setup::finish()).
	 */
	public static function restart( bool $arm = true ): void {
		update_option( Persisted::SHOWN_SWEEP, array( 'walk' => uniqid( '', true ), 'after' => 0 ), false );
		$arm && self::arm();
	}

	/**
	 * THE EVENT, or an administrator's page when cron is silent (Core\Plugin): rounds of a BATCH off
	 * the queue AND one of the walk, which a trickle of queued writes never holds back, until both
	 * are done or $budget is spent; armed again while either is left. A measurer per round.
	 */
	public static function onSweep( float $budget = self::CRON_BUDGET ): void {
		// One sweeper at a time: cron's and `wp zero-lingua status`'s would measure the same batch
		// twice and store its rows twice. The other one finds the work going.
		Lock::run(
			'zl_shown_sweep_',
			static function () use ( $budget ): void {
				$start = microtime( true );
				do {
					$shown = new self();
					$done  = $shown->drain();
					$done  = $shown->sweep() && $done;
				} while ( ! $done && microtime( true ) - $start < $budget );
				if ( ! $done ) {
					self::arm();
				}
			}
		);
	}

	/** The event for WP-cron's next run, unless one is armed (and from an administrator's page that finds it gone). */
	public static function arm(): void {
		if ( false === wp_next_scheduled( Persisted::SHOWN_SWEEP_RUN ) ) {
			wp_schedule_single_event( time(), Persisted::SHOWN_SWEEP_RUN );
		}
	}

	/** BATCH queued pages, taken off before they are measured (one queued again meanwhile stays); true when none waited. */
	private function drain(): bool {
		$take = array();
		Lock::around(
			'zl_shown_queue_',
			static function () use ( &$take ): void {
				$left = self::waiting();
				$rest = array_slice( $left, self::BATCH );
				$take = array_slice( $left, 0, self::BATCH );
				if ( array() !== $take ) {
					array() === $rest ? delete_option( Persisted::SHOWN_PENDING ) : update_option( Persisted::SHOWN_PENDING, $rest, false );
				}
			}
		);
		if ( array() === $take ) {
			return true;
		}
		$this->each( $take );
		return false;
	}

	/** @param int[] $ids pages for the event, added to those already waiting */
	private static function queue( array $ids ): void {
		if ( array() !== $ids ) {
			Lock::around(
				'zl_shown_queue_',
				static function () use ( $ids ): void {
					update_option( Persisted::SHOWN_PENDING, array_values( array_unique( array_merge( self::waiting(), $ids ) ) ), false );
				}
			);
			self::arm();
		}
	}


	/**
	 * THE POSTS measure() HAS WORK ON, of those $range picks: of a listed type in the membership
	 * statuses with a MARKER in their content or a "query" in a Bricks tree (content, header or
	 * footer) — or holding rows, whatever they are now (trashed, unlisted, their loop removed while
	 * the plugin was off): measure() deletes those. The walk reads it, and what a request queues.
	 *
	 * @param int[] $values $range's
	 * @return int[]
	 */
	private function pages( string $range, array $values, string $tail = '' ): array {
		global $wpdb;
		$types = $this->listed();
		$like  = array();
		foreach ( self::MARKERS as $marker ) {
			$like[] = '%' . $wpdb->esc_like( $marker ) . '%';
		}
		$bricks = Documents::present() ? array( Documents::META_CONTENT, Documents::META_HEADER, Documents::META_FOOTER, '%' . $wpdb->esc_like( '"query"' ) . '%' ) : array();
		$marks  = static fn( array $of ): string => implode( ', ', array_fill( 0, count( $of ), '%s' ) );
		return array() === $types ? array() : array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE {$range} AND ( ( post_type IN (" . $marks( $types ) . ') AND post_status IN (' . $marks( MembershipCollector::LIVE ) . ') AND ( ' . implode( ' OR ', array_fill( 0, count( $like ), 'post_content LIKE %s' ) ) . ( array() === $bricks ? '' : " OR ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s, %s ) AND meta_value LIKE %s )" ) . " ) ) OR ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ) ) {$tail}", array_merge( $values, $types, MembershipCollector::LIVE, $like, $bricks, array( Status::SHOWN_BY_META ) ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.SlowDBQuery -- a placeholder per value, every value in the one array
	}

	/** @return int[] the queued pages, read past this process's copy: a request and a cron run write them at once */
	private static function waiting(): array {
		return array_values( array_filter( array_map( static fn( $v ): int => is_numeric( $v ) ? (int) $v : 0, (array) self::fresh( Persisted::SHOWN_PENDING ) ) ) );
	}

	/** @return mixed an option as its row holds it now, past this process's copy and `notoptions` (AI\Usage::record()'s shape) */
	private static function fresh( string $name ) {
		wp_cache_delete( $name, 'options' );
		$absent = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $absent ) && isset( $absent[ $name ] ) ) {
			unset( $absent[ $name ] );
			wp_cache_set( 'notoptions', $absent, 'options' );
		}
		return get_option( $name );
	}

	/** @param int[] $ids these pages, measured after one prime of their posts and meta */
	private function each( array $ids ): void {
		_prime_post_caches( $ids, false, true );
		foreach ( $ids as $id ) {
			$this->measure( $id );
		}
	}

	/**
	 * One meta's rows brought to $values — only when the set changed, so a measure that finds what is stored
	 * writes nothing and wakes nobody's meta hook.
	 *
	 * @param string[] $values
	 */
	private static function store( int $post_id, string $key, array $values ): void {
		$stored = array_map( static fn( $v ): string => is_scalar( $v ) ? (string) $v : '', (array) get_post_meta( $post_id, $key ) );
		sort( $stored, SORT_STRING );
		sort( $values, SORT_STRING );
		if ( $stored === $values ) {
			return;
		}
		$gone = array_diff( $stored, $values );
		$new  = array_diff( $values, $stored );
		if ( ( array() === $gone && array() === $new ) || 2 * count( $gone ) + count( $new ) >= 2 + count( $values ) ) {
			delete_post_meta( $post_id, $key ); // …and a set that differs only by a doubled row
			$gone = array();
			$new  = $values;
		}
		foreach ( $gone as $value ) {
			delete_post_meta( $post_id, $key, $value );
		}
		foreach ( $new as $value ) {
			add_post_meta( $post_id, $key, $value );
		}
	}

	/**
	 * @return string[] the types the panel lists (public, as the set scope lists them), asked once:
	 *                  a loop over another type counts nothing, and a page of another keeps no rows
	 */
	private function listed(): array {
		$this->listed ??= array_map( 'strval', ( $this->types )() );
		return $this->listed;
	}

	/**
	 * The query loops in this page's own document, each as the types it shows, how many of them are read, and its
	 * other query vars.
	 *
	 * @return list<array{types: string[], limit: int, args: array<string, mixed>}>
	 */
	public function loopsOf( int $page_id ): array {
		if ( isset( $this->loops[ $page_id ] ) ) {
			return $this->loops[ $page_id ];
		}
		$found        = array();
		$this->walked = array();
		$post         = get_post( $page_id );
		if ( $post ) {
			$this->walkContent( (string) $post->post_content, $found, array( $page_id => true ), 0 );
			if ( Documents::present() ) {
				foreach ( Documents::nodes( $page_id ) as $node ) {
					$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
					if ( is_array( $settings['query'] ?? null ) ) {
						$this->add( $found, $this->bricksLoop( $settings['query'] ) );
					}
				}
			}
		}
		$this->loops[ $page_id ] = array_values( $found );
		$this->refs[ $page_id ]  = array_keys( $this->walked );
		return $this->loops[ $page_id ];
	}

	/**
	 * @param array<string, array{types: string[], limit: int, args: array<string, mixed>}> $found
	 * @param array<int, true>                                                                $visited
	 */
	private function walkContent( string $content, array &$found, array $visited, int $depth ): void {
		foreach ( self::MARKERS as $marker ) {
			if ( str_contains( $content, $marker ) ) {
				$this->walk( parse_blocks( $content ), $found, $visited, $depth );
				return;
			}
		}
	}

	/**
	 * @param array<int|string, mixed>                                                        $blocks
	 * @param array<string, array{types: string[], limit: int, args: array<string, mixed>}> $found
	 * @param array<int, true>                                                                $visited
	 */
	private function walk( array $blocks, array &$found, array $visited, int $depth ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			switch ( (string) ( $block['blockName'] ?? '' ) ) {
				case 'etch/loop':
					$this->add( $found, $this->etchLoop( (string) ( $attrs['loopId'] ?? '' ), is_array( $attrs['loopParams'] ?? null ) ? $attrs['loopParams'] : array() ) );
					break;
				case 'etch/component':
					$this->component( $attrs, $found, $visited, $depth );
					break;
				case 'core/query':
					$this->add( $found, $this->queryBlock( $attrs, null ) );
					break;
				case 'woocommerce/product-collection':
					$this->add( $found, $this->queryBlock( $attrs, 'product' ) );
					break;
				case 'core/latest-posts':
					$this->add( $found, $this->latestPosts( $attrs ) );
					break;
			}
			if ( is_array( $block['innerBlocks'] ?? null ) ) {
				$this->walk( $block['innerBlocks'], $found, $visited, $depth );
			}
		}
	}

	/**
	 * An Etch component on the page: the preset the instance passes in a LOOP property, or that property's default
	 * when it passes nothing, and the loops written inside the component's own document.
	 *
	 * @param array<string, mixed>                                                            $attrs
	 * @param array<string, array{types: string[], limit: int, args: array<string, mixed>}> $found
	 * @param array<int, true>                                                                $visited
	 */
	private function component( array $attrs, array &$found, array $visited, int $depth ): void {
		$props = is_array( $attrs['attributes'] ?? null ) ? $attrs['attributes'] : array();
		$ref   = is_numeric( $attrs['ref'] ?? null ) ? (int) $attrs['ref'] : 0;
		if ( $ref <= 0 ) {
			return;
		}
		$this->walked[ $ref ] = true;
		foreach ( $this->loopProperties( $ref ) as $key => $default ) {
			$given = $props[ $key ] ?? null;
			if ( is_string( $given ) && '' !== $given ) {
				$this->add( $found, $this->etchLoop( $given, array() ) );
			} elseif ( null === $given || '' === $given ) {
				$this->add( $found, $this->etchLoop( $default, array() ) ); // an array the instance passes is its own data, not a preset
			}
		}
		if ( isset( $visited[ $ref ] ) || $depth >= self::DEPTH ) {
			return;
		}
		// What the component's own document holds does not depend on the instance (a nested
		// instance's props are written in that document): read once per request and depth,
		// however many times the page — or a component in it — uses it. With it, the components
		// that document reaches, for the page's `c:` rows.
		$memo = $ref . ':' . $depth;
		if ( ! isset( $this->inside[ $memo ] ) ) {
			$inside          = array();
			$outer           = $this->walked;
			$this->walked    = array();
			$visited[ $ref ] = true;
			$component       = get_post( $ref );
			if ( $component ) {
				$this->walkContent( (string) $component->post_content, $inside, $visited, $depth + 1 );
			}
			$this->inside[ $memo ] = array( $inside, $this->walked );
			$this->walked          = $outer;
		}
		$found         = array_merge( $found, $this->inside[ $memo ][0] );
		$this->walked += $this->inside[ $memo ][1];
	}

	/**
	 * A component's LOOP properties, key => default ('' for none): the only ones Etch resolves a preset from
	 * (ComponentProperty::from_array(): primitive string, specialized array, a LoopProperty).
	 *
	 * @return array<string, string>
	 */
	private function loopProperties( int $ref ): array {
		if ( isset( $this->loop_properties[ $ref ] ) ) {
			return $this->loop_properties[ $ref ];
		}
		$out        = array();
		$properties = get_post_meta( $ref, self::ETCH_COMPONENT_PROPERTIES, true );
		foreach ( is_array( $properties ) ? $properties : array() as $property ) {
			$type = is_array( $property ) ? ( $property['type'] ?? null ) : null;
			$key  = is_array( $property ) && is_scalar( $property['key'] ?? null ) ? (string) $property['key'] : '';
			if ( '' !== $key && is_array( $type ) && 'string' === (string) ( $type['primitive'] ?? 'string' ) && 'array' === ( $type['specialized'] ?? null ) ) {
				$out[ $key ] = is_string( $property['default'] ?? null ) ? $property['default'] : '';
			}
		}
		$this->loop_properties[ $ref ] = $out;
		return $out;
	}

	/**
	 * A loop over the Etch preset $name names — its id or its friendly key, params in the name stripped as Etch
	 * strips them (`posts(count: 3)`) — or null when it names none Etch runs as a WP_Query.
	 *
	 * @param array<mixed> $params The block's `loopParams`: a literal value counts, an expression the render resolves does not.
	 * @return array{types: string[], limit: int, args: array<string, mixed>}|null
	 */
	private function etchLoop( string $name, array $params ): ?array {
		$given = array();
		$open  = strpos( $name, '(' );
		if ( false !== $open ) {
			$given = self::keywordArgs( substr( $name, $open + 1 ) );
			$name  = substr( $name, 0, $open );
		}
		$name = trim( $name );
		if ( '' === $name ) {
			return null;
		}
		$this->presets ??= LoopPages::etchQueryPresets();
		$preset          = $this->presets[ $name ] ?? null;
		if ( null === $preset ) {
			foreach ( $this->presets as $candidate ) {
				if ( $name === $candidate['key'] ) {
					$preset = $candidate;
					break;
				}
			}
		}
		if ( null === $preset || false === ( $preset['measurable'] ?? true ) ) {
			return null;
		}
		foreach ( $params as $key => $value ) {
			if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || ( is_string( $value ) && is_numeric( $value ) ) ) {
				$given[ '$' . ltrim( (string) $key, '$' ) ] = $value;
			}
		}
		$args = self::withParams( $preset['args'], $given );
		// No post_type is WP_Query's own default, posts.
		return $this->loop( $args['post_type'] ?? 'post', ! empty( $args['nopaging'] ) ? -1 : ( $args['posts_per_page'] ?? null ), $args );
	}

	/**
	 * A Query Loop, or WooCommerce's Product Collection ($type 'product'): the vars core's
	 * build_query_vars_from_query_block() reads from its `query` attribute, as far as they are
	 * stored rather than read from the request.
	 *
	 * @param array<string, mixed> $attrs
	 * @return array{types: string[], limit: int, args: array<string, mixed>}|null
	 */
	private function queryBlock( array $attrs, ?string $type ): ?array {
		$query = is_array( $attrs['query'] ?? null ) ? $attrs['query'] : array();
		if ( false !== ( $query['inherit'] ?? true ) ) {
			return null; // the template's main query: an archive, not this page's loop
		}
		$args = self::order( $query['order'] ?? null, $query['orderBy'] ?? null );
		if ( (int) ( $query['offset'] ?? 0 ) > 0 ) {
			$args['offset'] = (int) $query['offset'];
		}
		$exclude = array_values( array_filter( array_map( 'intval', (array) ( $query['exclude'] ?? array() ) ) ) );
		if ( array() !== $exclude ) {
			$args['post__not_in'] = $exclude;
		}
		$parents = array_values( array_filter( array_map( 'intval', (array) ( $query['parents'] ?? array() ) ) ) );
		if ( array() !== $parents ) {
			$args['post_parent__in'] = $parents;
		}
		$tax = array();
		foreach ( is_array( $query['taxQuery'] ?? null ) ? $query['taxQuery'] : array() as $taxonomy => $terms ) {
			$terms = array_values( array_filter( array_map( 'intval', (array) $terms ) ) );
			if ( is_string( $taxonomy ) && array() !== $terms ) {
				$tax[] = array(
					'taxonomy'         => $taxonomy,
					'terms'            => $terms,
					'include_children' => false,
				);
			}
		}
		if ( array() !== $tax ) {
			$args['tax_query'] = $tax; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the loop's own filter, on one bounded read
		}
		if ( is_scalar( $query['author'] ?? null ) && '' !== (string) $query['author'] ) {
			$args['author'] = (string) $query['author'];
		}
		if ( is_string( $query['search'] ?? null ) && '' !== $query['search'] ) {
			$args['s'] = $query['search'];
		}
		return $this->loop( $type ?? ( $query['postType'] ?? 'post' ), $query['perPage'] ?? null, $args );
	}

	/**
	 * Latest Posts: posts, five unless it says otherwise, its own order and categories.
	 *
	 * @param array<string, mixed> $attrs
	 * @return array{types: string[], limit: int, args: array<string, mixed>}|null
	 */
	private function latestPosts( array $attrs ): ?array {
		$args       = self::order( $attrs['order'] ?? null, $attrs['orderBy'] ?? null );
		$categories = array();
		foreach ( (array) ( $attrs['categories'] ?? array() ) as $category ) {
			$id = is_array( $category ) ? (int) ( $category['id'] ?? 0 ) : 0;
			if ( $id > 0 ) {
				$categories[] = $id;
			}
		}
		if ( array() !== $categories ) {
			$args['category__in'] = $categories;
		}
		return $this->loop( 'post', $attrs['postsToShow'] ?? 5, $args );
	}

	/**
	 * A Bricks query: its own, or the global one its `id` names (Helpers::maybe_get_global_query_settings()).
	 *
	 * @param array<mixed> $query
	 * @return array{types: string[], limit: int, args: array<string, mixed>}|null
	 */
	private function bricksLoop( array $query ): ?array {
		$id = is_scalar( $query['id'] ?? null ) ? (string) $query['id'] : '';
		if ( '' !== $id ) {
			foreach ( LoopPages::bricksGlobalQueries() as $global ) {
				if ( is_array( $global ) && $id === (string) ( $global['id'] ?? '' ) && is_array( $global['settings'] ?? null ) ) {
					$query = $global['settings'];
					break;
				}
			}
		}
		if ( 'post' !== (string) ( $query['objectType'] ?? 'post' ) || ! empty( $query['is_archive_main_query'] ) || ! empty( $query['useQueryEditor'] ) || empty( $query['post_type'] ) ) {
			return null;
		}
		$args = array();
		foreach ( array( 'orderby', 'order', 'offset' ) as $key ) {
			if ( is_scalar( $query[ $key ] ?? null ) && '' !== (string) $query[ $key ] ) {
				$args[ $key ] = $query[ $key ];
			}
		}
		return $this->loop( $query['post_type'], $query['posts_per_page'] ?? null, $args );
	}

	/**
	 * One loop: the listed types it covers, how many posts are read, and the vars a static
	 * value fills. Null when it covers no type the panel lists.
	 *
	 * @param mixed        $types
	 * @param mixed        $limit
	 * @param array<mixed> $args
	 * @return array{types: string[], limit: int, args: array<string, mixed>}|null
	 */
	private function loop( $types, $limit, array $args ): ?array {
		$named = array();
		foreach ( (array) $types as $type ) {
			if ( 'any' === $type ) {
				$named = array_merge( $named, $this->listed() );
			} elseif ( is_string( $type ) && in_array( $type, $this->listed(), true ) ) {
				$named[] = $type; // a type read at render ($param, {expression}) or one nobody lists is not this loop's
			}
		}
		$named = array_values( array_unique( $named ) );
		sort( $named );
		if ( array() === $named ) {
			return null;
		}
		$vars = array();
		foreach ( $args as $key => $value ) {
			if ( ! is_string( $key ) || in_array( $key, self::FIXED, true ) || self::dynamic( $value ) ) {
				continue;
			}
			if ( 'orderby' === $key && is_string( $value ) && 0 === stripos( $value, 'rand' ) ) {
				continue; // a random order may show any of them: read in date order, like every other
			}
			$vars[ $key ] = $value;
		}
		ksort( $vars );
		return array(
			'types' => $named,
			'limit' => self::limit( $limit ),
			'args'  => $vars,
		);
	}

	/**
	 * The posts a loop shows: its query, once per measurer for one same loop — $spare posts past
	 * its limit where a language's gaps may need them (measure()).
	 *
	 * @param array{types: string[], limit: int, args: array<string, mixed>} $loop
	 * @return int[]
	 */
	private function run( array $loop, int $spare = 0 ): array {
		$key = md5( (string) wp_json_encode( $loop ) ) . '+' . $spare;
		if ( ! isset( $this->ran[ $key ] ) ) {
			$this->ran[ $key ] = array_values( array_unique( array_filter( array_map( 'intval', ( $this->query )(
				array_merge(
					$loop['args'],
					array(
						'post_type'              => $loop['types'],
						'post_status'            => 'publish',
						'posts_per_page'         => $loop['limit'] + $spare,
						'fields'                 => 'ids',
						'no_found_rows'          => true,
						'ignore_sticky_posts'    => true,
						'suppress_filters'       => true,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
						'lazy_load_term_meta'    => false,
					)
				)
			) ) ) ) );
		}
		return $this->ran[ $key ];
	}

	/**
	 * @param array<string, array{types: string[], limit: int, args: array<string, mixed>}> $found
	 * @param array{types: string[], limit: int, args: array<string, mixed>}|null           $loop
	 */
	private function add( array &$found, ?array $loop ): void {
		if ( null !== $loop ) {
			$found[ md5( (string) wp_json_encode( $loop ) ) ] = $loop;
		}
	}

	/**
	 * How many posts a loop is read for. Unset is WP_Query's own default, the `posts_per_page`
	 * option; -1 is all of them; either way never more than PER_LOOP.
	 *
	 * @param mixed $limit
	 */
	private static function limit( $limit ): int {
		if ( null === $limit || '' === $limit || ! is_scalar( $limit ) || self::dynamic( $limit ) ) {
			$opt   = get_option( 'posts_per_page', 10 );
			$limit = is_numeric( $opt ) ? (int) $opt : 10;
		}
		$n = (int) $limit;
		if ( -1 === $n ) {
			return self::PER_LOOP;
		}
		return min( max( 1, abs( $n ) ), self::PER_LOOP );
	}

	/**
	 * A block's order, as WP_Query takes it.
	 *
	 * @param mixed $order
	 * @param mixed $orderby
	 * @return array<string, string>
	 */
	private static function order( $order, $orderby ): array {
		$args = array();
		if ( is_string( $order ) && in_array( strtolower( $order ), array( 'asc', 'desc' ), true ) ) {
			$args['order'] = strtoupper( $order );
		}
		if ( is_string( $orderby ) && in_array( $orderby, self::ORDERS, true ) ) {
			$args['orderby'] = $orderby;
		}
		return $args;
	}

	/**
	 * Does a value hold something the render fills in — a `$param` or an `{expression}`?
	 *
	 * @param mixed $value
	 */
	private static function dynamic( $value ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $one ) {
				if ( self::dynamic( $one ) ) {
					return true;
				}
			}
			return false;
		}
		return is_string( $value ) && ( str_contains( $value, '$' ) || str_contains( $value, '{' ) );
	}

	/**
	 * The preset's args with its params filled as Etch fills them (LoopHandlerInterface:: get_query_args()): each
	 * `$param ?? default` takes the value given, else its default; a value that is a param alone takes it typed.
	 *
	 * @param array<mixed>         $args
	 * @param array<string, mixed> $given
	 * @return array<mixed>
	 */
	private static function withParams( array $args, array $given ): array {
		$defaults = array();
		array_walk_recursive(
			$args,
			static function ( $value ) use ( &$defaults ): void {
				if ( is_string( $value ) && preg_match_all( self::DEFAULT_PARAM, $value, $found, PREG_SET_ORDER ) ) {
					foreach ( $found as $one ) {
						$defaults[ $one[1] ] ??= self::literal( $one[2] );
					}
				}
			}
		);
		$filled = self::fill( $args, array_merge( $defaults, $given ) );
		return is_array( $filled ) ? $filled : array();
	}

	/**
	 * @param mixed                $value
	 * @param array<string, mixed> $params
	 * @return mixed
	 */
	private static function fill( $value, array $params ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $one ) {
				$value[ $key ] = self::fill( $one, $params );
			}
			return $value;
		}
		if ( ! is_string( $value ) ) {
			return $value;
		}
		$out = (string) preg_replace_callback(
			self::DEFAULT_PARAM,
			static fn( array $m ): string => is_scalar( $params[ $m[1] ] ?? null ) ? (string) $params[ $m[1] ] : '',
			$value
		);
		return array_key_exists( $out, $params ) ? $params[ $out ] : $out;
	}

	/**
	 * Literal keyword args from a preset name's parentheses, `count: 3, kind: 'news'` → `$count`
	 * 3 and `$kind` 'news'; an expression the render resolves is left out.
	 *
	 * @return array<string, mixed>
	 */
	private static function keywordArgs( string $inside ): array {
		$given = array();
		foreach ( explode( ',', rtrim( trim( $inside ), ')' ) ) as $part ) {
			$pair = explode( ':', $part, 2 );
			if ( 2 === count( $pair ) && 1 === preg_match( '/^\s*(-?\d+(?:\.\d+)?|true|false|\'[^\']*\')\s*$/', $pair[1] ) ) {
				$given[ '$' . ltrim( trim( $pair[0] ), '$' ) ] = self::literal( trim( $pair[1] ) );
			}
		}
		return $given;
	}

	/**
	 * A default as Etch types it (LoopHandlerInterface::parse_default_value()).
	 *
	 * @return int|float|bool|string
	 */
	private static function literal( string $text ) {
		if ( 1 === preg_match( '/^-?\d+$/', $text ) ) {
			return (int) $text;
		}
		if ( 1 === preg_match( '/^-?\d+\.\d+$/', $text ) ) {
			return (float) $text;
		}
		if ( 'true' === $text || 'false' === $text ) {
			return 'true' === $text;
		}
		return ( strlen( $text ) >= 2 && "'" === $text[0] && "'" === substr( $text, -1 ) ) ? substr( $text, 1, -1 ) : $text;
	}
}
