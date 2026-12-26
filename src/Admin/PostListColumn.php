<?php
/**
 * Read-only language status in the post list (edit.php): a "Languages" column of
 * per-language chips (TermListColumn::chip(): «Español · 8 left», the chip's and
 * metabox's wording) and a "needs / done" filter per language. Model B has no
 * per-language posts; this only projects the TM and membership tables, never writes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Brand;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Seo\OriginalOnly;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Translate\Status;

final class PostListColumn {

	private const COL    = 'zl_langs';
	private const FILTER = 'zl_lang_status';

	/** @var array<int,string[]> per-request memo of a post's hash set. */
	private array $hashes = array();

	/** @var bool whether this screen's verdicts were read in one query already */
	private bool $primed = false;

	/** @var int[]|null the post ids this screen prints, worked out once (screenIds()) */
	private ?array $screen_ids = null;

	public function __construct(
		private readonly Registry $registry,
		private readonly Status $status,
		/** «EN?» and «Written in another language»; null while the plugin is dormant. */
		private readonly ?LanguageNotice $written = null,
		private readonly ?ContentLanguages $languages = null
	) {}

	public function register(): void {
		// No non-default languages → nothing to show.
		if ( empty( $this->targets() ) ) {
			return;
		}
		// Columns register on `admin_init`, not now: at `plugins_loaded` only core's post
		// types exist, and renderFilter()/applyFilter() re-ask postTypes() later, so the
		// column must see the same set. Not a late `init` priority (a race): `admin_init`
		// fires after `init` is done and before any list table builds its columns.
		add_action( 'admin_init', array( $this, 'registerColumns' ) );
		add_action( 'restrict_manage_posts', array( $this, 'renderFilter' ) );
		add_action( 'pre_get_posts', array( $this, 'applyFilter' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueueAssets' ) );
	}

	/** Hook the column onto every post type that exists — asked once `init` is done. */
	public function registerColumns(): void {
		foreach ( $this->postTypes() as $type ) {
			$is_page = ( 'page' === $type );
			add_filter( $is_page ? 'manage_pages_columns' : "manage_{$type}_posts_columns", array( $this, 'addColumn' ) );
			add_action(
				$is_page ? 'manage_pages_custom_column' : "manage_{$type}_posts_custom_column",
				array( $this, 'renderColumn' ),
				10,
				2
			);
		}
	}

	/** Language-chip styling, only on the post-list screen. */
	public function enqueueAssets( string $hook ): void {
		if ( 'edit.php' === $hook ) {
			self::chipStyles();
		}
	}

	/**
	 * The language chips' stylesheets, for every list and section that paints them. The tokens
	 * are a DEPENDENCY: admin-posts.css reads --zl-clay and --zl-sky, and without them falls
	 * back silently to its own hardcoded values.
	 */
	public static function chipStyles(): void {
		wp_enqueue_style(
			'zl-tokens',
			ZERO_LINGUA_URL . 'assets/zl-tokens.css',
			array(),
			(string) ( @filemtime( ZERO_LINGUA_DIR . 'assets/zl-tokens.css' ) ?: ZERO_LINGUA_VERSION )
		);
		wp_enqueue_style(
			'zl-admin-posts',
			ZERO_LINGUA_URL . 'assets/admin-posts.css',
			array( 'zl-tokens' ),
			(string) ( @filemtime( ZERO_LINGUA_DIR . 'assets/admin-posts.css' ) ?: ZERO_LINGUA_VERSION )
		);
	}

	/**
	 * Public post types we annotate (skip media).
	 *
	 * @return list<string>
	 */
	private function postTypes(): array {
		$types = array_filter( get_post_types( array( 'public' => true ) ), 'is_string' );
		return array_values( array_diff( $types, array( 'attachment' ) ) );
	}

	/**
	 * Enabled non-default languages (the columns/filter operate on these).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function targets(): array {
		return array_values( array_filter( $this->registry->enabled(), static fn( $l ) => empty( $l['default'] ) ) );
	}

	/**
	 * @param mixed $columns array<string,string>
	 * @return mixed
	 */
	public function addColumn( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns; // another plugin's callback returned nothing
		}
		// Insert before the date column when present, else append.
		$out = array();
		foreach ( $columns as $key => $label ) {
			if ( 'date' === $key ) {
				$out[ self::COL ] = Brand::markedLabel( esc_html__( 'Languages', 'zero-lingua' ) );
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out[ self::COL ] ) ) {
			$out[ self::COL ] = Brand::markedLabel( esc_html__( 'Languages', 'zero-lingua' ) );
		}
		return $out;
	}

	public function renderColumn( string $column, int $post_id ): void {
		if ( self::COL !== $column ) {
			return;
		}
		// The screen's rows are read once (Status::primeRows()), only the rows it PRINTS:
		// a hierarchical type in default order loads every post and slices one screen in
		// PHP, and priming all of them would parse the site per visit, so ListSlice works
		// out the shown rows the way WordPress does.
		if ( array() === $this->hashes && array() !== $this->screenIds() ) {
			$this->hashes = $this->status->primeRows( $this->screenIds(), array_map( static fn( array $lang ): string => isset( $lang['code'] ) && is_scalar( $lang['code'] ) ? (string) $lang['code'] : '', $this->targets() ), false );
		}
		$set   = null !== $this->languages ? $this->languages->setOf( PostAbsent::POST, $post_id ) : null;
		$r301  = null !== $set && null !== $this->languages ? $this->languages->redirectsOf( PostAbsent::POST, $post_id ) : array();
		$def_r = $this->registry->default()['code'] ?? '';
		$def   = is_scalar( $def_r ) ? (string) $def_r : '';
		$pub   = 'publish' === get_post_status( $post_id );
		$rel   = $pub ? trim( (string) wp_parse_url( (string) get_permalink( $post_id ), PHP_URL_PATH ), '/' ) : '';
		$items = array();
		$mine  = $this->hashes[ $post_id ] ?? $this->status->postHashes( $post_id );
		foreach ( $this->targets() as $lang ) {
			$code = isset( $lang['code'] ) && is_scalar( $lang['code'] ) ? (string) $lang['code'] : '';
			$c    = $this->status->completenessOf( $mine, $code, $post_id );
			if ( null !== $set && ! in_array( $code, $set, true ) ) {
				$items[] = array( 'lang' => $lang, 'c' => $c, 'off' => true, 'to' => $r301[ $code ] ?? $def );
			} elseif ( 'none' !== Status::label( $c ) ) {
				$url     = $pub
					? LocalizedUrl::withPrefix( $lang, $rel ) . '#zl-es=' . rawurlencode( $code )
					: add_query_arg( array( 'zero-lingua' => '1', 'post_id' => $post_id ), home_url( '/' ) );
				$items[] = array( 'lang' => $lang, 'c' => $c, 'url' => $url );
			}
		}

		// «EN?»: the text reads as another language. Every verdict of the screen is read
		// in one query, the first time a row asks.
		$tag = '';
		if ( null !== $this->written ) {
			if ( ! $this->primed ) {
				$this->primed = true;
				$this->written->prime( PostAbsent::POST, $this->screenIds() );
			}
			$tag = wp_kses_post( $this->written->tag( PostAbsent::POST, $post_id ) );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside TermListColumn::listCell()
		echo TermListColumn::listCell( $items, $tag, __( 'Open in Zerø Lingua (new tab) · counts this page’s own texts', 'zero-lingua' ), OriginalOnly::covers( PostAbsent::POST, $post_id ) );
	}

	/**
	 * The post ids this screen prints: the query's own posts when they are one screen, else
	 * the screen WordPress deals out of them (ListSlice). [] with no list table to ask.
	 *
	 * @return int[]
	 */
	private function screenIds(): array {
		if ( null !== $this->screen_ids ) {
			return $this->screen_ids;
		}
		$posts = (array) ( $GLOBALS['wp_query']->posts ?? array() );
		$ids   = array_map( static fn( $p ): int => (int) ( $p->ID ?? 0 ), $posts );
		$per   = self::perPage();
		if ( $per <= 0 ) {
			return $this->screen_ids = count( $ids ) <= 100 ? $ids : array();
		}
		if ( count( $ids ) > $per ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which rows WordPress is about to print, the same test it makes
			$ids = ListSlice::posts( $posts, (int) $GLOBALS['wp_list_table']->get_pagenum(), $per, ! empty( $_REQUEST['s'] ), static fn( int $id ): int => (int) ( get_post( $id )->post_parent ?? 0 ) );
		}
		return $this->screen_ids = $ids;
	}

	/**
	 * The rows the screen's list table prints per page — 0 when there is no list table
	 * to ask, which no set of rows fits, so nothing is primed ahead of its rows.
	 */
	public static function perPage(): int {
		$table = $GLOBALS['wp_list_table'] ?? null;
		return $table instanceof \WP_List_Table ? max( 0, (int) $table->get_pagination_arg( 'per_page' ) ) : 0;
	}

	/** The "needs translation / fully translated in <lang>" dropdown. */
	public function renderFilter( string $post_type ): void {
		if ( ! in_array( $post_type, $this->postTypes(), true ) ) {
			return;
		}
		$current = isset( $_GET[ self::FILTER ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::FILTER ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<select name="' . esc_attr( self::FILTER ) . '">';
		echo '<option value="">' . esc_html__( 'All languages', 'zero-lingua' ) . '</option>';
		foreach ( $this->targets() as $lang ) {
			$code     = isset( $lang['code'] ) && is_scalar( $lang['code'] ) ? (string) $lang['code'] : '';
			$name_raw = $lang['native_name'] ?? $lang['english_name'] ?? $code;
			$name     = is_scalar( $name_raw ) ? (string) $name_raw : $code;
			foreach ( array( 'todo' => __( 'needs translation', 'zero-lingua' ), 'done' => __( 'fully translated', 'zero-lingua' ) ) as $state => $phrase ) {
				$value = $code . ':' . $state;
				printf(
					'<option value="%s"%s>%s</option>',
					esc_attr( $value ),
					selected( $current, $value, false ),
					esc_html( $name . ' · ' . $phrase )
				);
			}
		}
		if ( null !== $this->written ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( LanguageNotice::FILTER_VALUE ),
				selected( $current, LanguageNotice::FILTER_VALUE, false ),
				esc_html__( 'Written in another language', 'zero-lingua' )
			);
		}
		echo '</select>';
	}

	/** Constrain the list to posts matching the chosen language/state. */
	public function applyFilter( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}
		global $pagenow;
		if ( 'edit.php' !== $pagenow ) {
			return;
		}
		$raw = isset( $_GET[ self::FILTER ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::FILTER ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( LanguageNotice::FILTER_VALUE === $raw ) {
			$this->applyWrittenFilter( $query );
			return;
		}
		if ( '' === $raw || false === strpos( $raw, ':' ) ) {
			return;
		}
		list( $code, $state ) = explode( ':', $raw, 2 );
		$codes = wp_list_pluck( $this->targets(), 'code' );
		if ( ! in_array( $code, $codes, true ) || ! in_array( $state, array( 'todo', 'done' ), true ) ) {
			return;
		}

		// Status answers, not our own SQL, so the filter and the chip agree (the
		// orphan-SEO skew is documented on Status::postIdsMatching()). The listed type
		// narrows the membership read; `edit.php` with no post_type is the `post` list.
		$raw_type    = $query->get( 'post_type' );
		$screen_type = is_scalar( $raw_type ) && '' !== (string) $raw_type ? (string) $raw_type : 'post';

		// A subquery in the WHERE, not post__in: no site-wide id list in PHP and in the
		// SQL, and it ANDs with whatever else narrows the query. Scoped by identity: the
		// filter answers only for THIS query and is never removed, because WP_Query may
		// build its SQL more than once and a self-removing filter would narrow the list
		// but count the whole table. The SQL is built once.
		$sql = null;
		add_filter(
			'posts_where',
			function ( $where, $q ) use ( $query, $code, $state, $screen_type, &$sql ) {
				if ( $q !== $query || ! is_string( $where ) ) {
					return $where;
				}
				global $wpdb;
				$sql ??= $this->status->owedPostIdsSql( $code, $state, array( $screen_type ) );
				return $where . ' AND ' . $wpdb->posts . '.ID IN ( ' . $sql . ' )';
			},
			10,
			2
		);
	}

	/**
	 * «Written in another language»: the posts whose stored verdict reads, at a level a
	 * person is told about, as a language other than the default — not dismissed, not already
	 * marked written in it (Store\Verdicts::flaggedIdsSql, the notice's own rule). The same
	 * `posts_where` shape and the same identity scoping as the language filter above.
	 */
	private function applyWrittenFilter( \WP_Query $query ): void {
		if ( null === $this->written ) {
			return;
		}
		$sql = null;
		add_filter(
			'posts_where',
			function ( $where, $q ) use ( $query, &$sql ) {
				if ( $q !== $query || ! is_string( $where ) || null === $this->written ) {
					return $where;
				}
				global $wpdb;
				$sql ??= $this->written->flaggedIdsSql( PostAbsent::POST );
				return $where . ' AND ' . $wpdb->posts . '.ID IN ( ' . $sql . ' )';
			},
			10,
			2
		);
	}
}