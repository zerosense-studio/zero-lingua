<?php
/**
 * A search finds the text the visitor reads (L26722 point 8): in a language other than the
 * default, each term core matches (`posts_search`) also matches the text served in that language
 * (Woo's Store API title search too), and a served title ranks as core ranks its own
 * (`posts_search_orderby`). In the default, the text the plugin collected (a Bricks page keeps none
 * in `post_content`). Only adds an OR inside core's own term group, so status, type, password and
 * absence stay outside it.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Search;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Context;
use ZeroLingua\Store\SearchClause;

final class ServedSearch {

	private const COLUMNS = array( 'post_title', 'post_excerpt', 'post_content' );

	public function __construct( private readonly Context $context ) {}

	/** Two filters; nothing is built or asked until a query searches. */
	public static function register( Context $context ): void {
		$self = null;
		$get  = static function () use ( &$self, $context ): self {
			return $self ??= new self( $context );
		};
		add_filter( 'posts_search', static fn( $search, $query ) => $get()->search( $search, $query ), 20, 2 );
		add_filter( 'posts_search_orderby', static fn( $orderby, $query ) => $get()->orderby( $orderby, $query ), 20, 2 );
		add_filter(
			'posts_clauses',
			static function ( $clauses, $query ) use ( $get ) {
				if ( ! $query instanceof \WP_Query ) {
					return $clauses;
				}
				$search = $query->get( 'search' );
				return is_scalar( $search ) && '' !== (string) $search ? $get()->storeSearch( $clauses, $query ) : $clauses;
			},
			11,
			2
		);
	}

	/**
	 * Woo's Store API searches products by itself (ProductQuery, `posts_clauses` at 10): its
	 * `post_title LIKE '%phrase%'` also matches the title served in this language, as core's does.
	 *
	 * @param mixed $clauses
	 * @return mixed
	 */
	public function storeSearch( $clauses, \WP_Query $query ) {
		if ( ! is_array( $clauses ) ) {
			return $clauses;
		}
		$where = $clauses['where'] ?? '';
		if ( ! is_string( $where ) ) {
			return $clauses;
		}
		$lang = $this->language( $where, $query );
		if ( null === $lang || '' === $lang ) {
			return $clauses;
		}
		global $wpdb;
		$raw_term = $query->get( 'search' );
		$term     = is_scalar( $raw_term ) ? (string) $raw_term : '';
		$like     = '%' . $wpdb->esc_like( $term ) . '%';
		$title    = (string) $wpdb->prepare( "{$wpdb->posts}.post_title LIKE %s", $like );
		$extra    = SearchSize::over( $lang ) ? SearchClause::fulltext( $lang, $term ) : SearchClause::served( $lang, $like, array( 'post_title' ) );
		if ( '' !== $extra ) {
			$clauses['where'] = str_replace( $title, "({$title} OR {$extra})", $where );
		}
		return $clauses;
	}

	/**
	 * Core's `(col LIKE 'x')` for each term becomes `((col LIKE 'x') OR <served>)`, once per term, on the columns
	 * core matched it on.
	 *
	 * @param mixed $search
	 * @param mixed $query
	 * @return mixed
	 */
	public function search( $search, $query ) {
		if ( ! is_string( $search ) || ! $query instanceof \WP_Query ) {
			return $search;
		}
		$lang = $this->language( $search, $query );
		if ( null === $lang ) {
			return $search;
		}
		global $wpdb;
		$over  = SearchSize::over( $lang );
		$n     = $query->get( 'exact' ) ? '' : '%';
		$terms = array_unique( array_map( static fn( mixed $t ): string => is_scalar( $t ) ? (string) $t : '', (array) $query->get( 'search_terms' ) ) );
		foreach ( $terms as $term ) {
			$like  = $n . $wpdb->esc_like( $term ) . $n;
			$parts = array();
			foreach ( self::COLUMNS as $column ) {
				$part = (string) $wpdb->prepare( "({$wpdb->posts}.{$column} LIKE %s)", $like ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one of COLUMNS, as core writes it
				if ( str_contains( $search, $part ) ) {
					$parts[ $column ] = $part;
				}
			}
			$whole  = isset( $parts['post_content'] );
			$many   = SearchSize::over( '' );
			$source = $whole && ( ! $many || FulltextIndex::ready( '' ) ) ? ( $many ? SearchClause::fulltext( '', $term ) : SearchClause::source( $like ) ) : '';
			$extra  = match ( true ) {
				array() === $parts => array(),
				'' === $lang       => array( $source ),
				default            => array( $over && $whole ? SearchClause::fulltext( $lang, $term ) : SearchClause::served( $lang, $like, array_keys( $parts ) ), SearchClause::kept( $source ) ),
			};
			$extra  = implode( ' OR ', array_filter( $extra ) );
			$first  = reset( $parts );
			if ( '' !== $extra && is_string( $first ) ) {
				$search = str_replace( $first, "({$first} OR {$extra})", $search ); // core's atom intact inside, for whoever rewrites it later
			}
		}
		return $search;
	}

	/**
	 * Every `post_title LIKE 'x'` core ranks by (a term, or the whole phrase) also counts when the
	 * title served in this language matches: one probe per post on the title's own row.
	 *
	 * @param mixed $orderby
	 * @param mixed $query
	 * @return mixed
	 */
	public function orderby( $orderby, $query ) {
		if ( ! is_string( $orderby ) || ! $query instanceof \WP_Query ) {
			return $orderby;
		}
		$lang = $this->language( $orderby, $query );
		if ( null === $lang || '' === $lang ) {
			return $orderby;
		}
		global $wpdb;
		$raw_s = $query->get( 's' );
		$likes = array( '%' . $wpdb->esc_like( is_scalar( $raw_s ) ? (string) $raw_s : '' ) . '%' );
		foreach ( (array) $query->get( 'search_terms' ) as $term ) {
			$likes[] = '%' . $wpdb->esc_like( is_scalar( $term ) ? (string) $term : '' ) . '%';
		}
		foreach ( array_unique( $likes ) as $like ) {
			$title   = (string) $wpdb->prepare( "{$wpdb->posts}.post_title LIKE %s", $like );
			$orderby = str_contains( $orderby, $title ) ? str_replace( $title, "({$title} OR " . SearchClause::served( $lang, $like, array( 'post_title' ) ) . ')', $orderby ) : $orderby;
		}
		return $orderby;
	}

	/**
	 * The language to search in, '' for the default (its text as collected; `zero_lingua/search_source`),
	 * or null: not a search, wp-admin (a REST call from it too: the editor's link search), a switch.
	 *
	 * @param mixed $sql
	 * @param mixed $query
	 */
	private function language( $sql, $query ): ?string {
		if ( ! is_string( $sql ) || '' === $sql || ! $query instanceof \WP_Query || $this->context->adminSide() || $this->context->switched() ) {
			return null;
		}
		if ( ! get_option( Persisted::DB_VERSION ) ) {
			return null; // a blog switched to without our tables (multisite): the autoloaded stamp, no query
		}
		if ( ! $this->context->isDefault() ) {
			$code = $this->context->code();
			return SearchSize::over( $code ) && ! FulltextIndex::ready( $code ) ? null : $code;
		}
		$admin = defined( 'REST_REQUEST' ) && REST_REQUEST && str_starts_with( (string) wp_get_raw_referer(), admin_url() );
		if ( $admin ) {
			return null;
		}
		// The visitor's side only: not WP-CLI (`wp post list --s=`) nor cron, unless the filter says.
		$visitor = ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! wp_doing_cron();
		$within  = ! SearchSize::over( '' ) || FulltextIndex::ready( '' );
		return Hooks::filter( 'zero_lingua/search_source', $visitor, $query ) && $within ? '' : null;
	}
}
