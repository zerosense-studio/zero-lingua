<?php
/**
 * The labels Bricks' query filters read from their own index (`filter_value_display`), collected at the index
 * write and served in the page's language (L10133).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Bricks;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Context;
use ZeroLingua\Render\SourceOnFailure;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Resolver;

final class FilterLabels {

	/** The stamp of collected label hashes, so an indexer run over a known index writes nothing. */
	public const STAMP_OPTION = Persisted::BRICKS_FILTER_LABELS;

	/** The element whose labels only seam B can reach. */
	public const ACTIVE_FILTERS = 'filter-active-filters';

	/** @var array<string,true>|null hash => known, loaded once per request */
	private ?array $stamp = null;

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	public function register(): void {
		// THE FLOOR (Bricks\Documents::MIN_VERSION). «Inert without Bricks» is not
		// «inert on an OLD Bricks»: an older Bricks fires both filters below.
		if ( ! Documents::active() ) {
			return;
		}
		// Both are `bricks/*` filters only Bricks fires: inert without it.
		add_filter( 'bricks/filter_element/populated_options', array( $this, 'options' ), 10, 2 );
		add_filter( 'bricks/frontend/render_element', array( $this, 'activeFilters' ), 10, 2 );
		// The index is the write event: after Bricks' own batch (priority 10) on an
		// indexer run, and right after its synchronous index of a saved post.
		add_action( 'bricks_indexer', array( $this, 'collectFromIndex' ), PHP_INT_MAX );
		add_action( 'save_post', array( $this, 'collectForPost' ), PHP_INT_MAX - 5 );
	}

	/**
	 * The write event for ONE post: Bricks just re-indexed it on this same save.
	 *
	 * @param mixed $post_id
	 */
	public function collectForPost( $post_id ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( $post_id <= 0 || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$this->collectWhere( 'object_id = %d', array( $post_id ) );
	}

	/** The write event: after an indexer run, register every display value of a non-taxonomy filter that the stamp does not know yet. */
	public function collectFromIndex(): void {
		$this->collectWhere( '1 = %d', array( 1 ) );
	}

	/**
	 * The distinct display values of every non-taxonomy filter, within a scope.
	 *
	 * @param string           $where An extra prepared clause on the index table.
	 * @param array<int,mixed> $args  Its arguments.
	 */
	private function collectWhere( string $where, array $args ): void {
		// `save_post` fires on every site; Bricks' two tables exist only where Bricks
		// is the theme with query filters on. Without this guard a plain WordPress
		// save would query a table that is not there. The `bricks/*` hooks need no
		// guard: only Bricks fires them. «Query filters on» is Bricks' own switch
		// (queryFiltersOn()), not its class, which is there either way.
		if ( ! Documents::active() || Documents::off( 'bricks-filters' ) || ! class_exists( '\Bricks\Query_Filters' ) || ! self::queryFiltersOn() ) {
			return;
		}
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT filter_id, indexable, settings FROM {$wpdb->prefix}bricks_filters_element", ARRAY_A );
		$ids  = self::labelFilters( is_array( $rows ) ? $rows : array() );
		if ( array() === $ids ) {
			return;
		}
		$in     = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$labels = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT filter_value_display FROM {$wpdb->prefix}bricks_filters_index WHERE {$where} AND filter_id IN ({$in})", ...array_merge( $args, $ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->collect( array_map( 'strval', is_array( $labels ) ? $labels : array() ) );
	}

	/**
	 * Bricks' own switch for query filters: `Query_Filters` autoloads either way, but tables, indexer and elements
	 * exist only while `Helpers::enabled_query_filters()` is on (off by default).
	 */
	public static function queryFiltersOn(): bool {
		$helpers = '\Bricks\Helpers';
		return is_callable( array( $helpers, 'enabled_query_filters' ) ) && (bool) $helpers::enabled_query_filters();
	}

	/**
	 * The filter ids whose labels come from the index: indexable, and not a
	 * taxonomy (a term's label is the term collector's, served by get_term; its
	 * index display is the SOURCE name, but registering it here would stamp the
	 * term's row with a bit it does not own).
	 *
	 * @param array<int,array<string,mixed>> $rows `bricks_filters_element` rows
	 * @return array<int,string>
	 */
	public static function labelFilters( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$id = isset( $row['filter_id'] ) && is_scalar( $row['filter_id'] ) ? (string) $row['filter_id'] : '';
			if ( '' === $id || empty( $row['indexable'] ) ) {
				continue;
			}
			$settings = $row['settings'] ?? array();
			if ( is_string( $settings ) ) {
				$decoded  = json_decode( $settings, true );
				$settings = is_array( $decoded ) ? $decoded : ( function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $settings ) : array() );
			}
			if ( ! is_array( $settings ) || 'taxonomy' === (string) ( $settings['filterSource'] ?? '' ) ) {
				continue;
			}
			if ( ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Seam A. Serves on a translated render; a source render is left as it came.
	 *
	 * @param mixed $options The populated option list.
	 * @param mixed $element The filter element instance (name, settings).
	 * @return mixed
	 */
	public function options( $options, $element = null ) {
		if ( ! is_array( $options ) || ! is_object( $element ) ) {
			return $options;
		}
		$settings = isset( $element->settings ) && is_array( $element->settings ) ? $element->settings : array();
		if ( 'taxonomy' === (string) ( $settings['filterSource'] ?? '' ) ) {
			return $options; // the term's own label, served by get_term already
		}
		if ( ! $this->context->translating() ) {
			return $options;
		}
		$texts = self::optionTexts( $options );
		if ( array() === $texts ) {
			return $options;
		}
		return self::withTexts( $options, $this->translations( $texts ) );
	}

	/**
	 * Seam B. The active-filter chips, rewritten inside their buttons.
	 *
	 * @param mixed $html    The element's rendered HTML.
	 * @param mixed $element The element instance.
	 * @return mixed
	 */
	public function activeFilters( $html, $element = null ) {
		if ( ! is_string( $html ) || ! is_object( $element ) || self::ACTIVE_FILTERS !== (string) ( $element->name ?? '' ) ) {
			return $html;
		}
		if ( ! $this->context->translating() || ! str_contains( $html, 'data-filter-id' ) ) {
			return $html;
		}
		return self::rewriteButtons( $html, fn( array $labels ): array => $this->translations( $labels ) );
	}

	/**
	 * text => translation, for the texts that HAVE one — or none at all when asking
	 * throws: both seams then print the labels as Bricks built them, in the source
	 * language, with the request's one line (Render\SourceOnFailure). Each runs inside
	 * Bricks' render, where nothing above it catches.
	 *
	 * @param array<int,string> $texts
	 * @return array<string,string>
	 */
	private function translations( array $texts ): array {
		try {
			return $this->translationsOf( $texts );
		} catch ( \Throwable $e ) {
			SourceOnFailure::log( 'Bricks filter label', $e );
			return array();
		}
	}

	/**
	 * translations() itself, unguarded: one prime for the batch, then the Resolver's
	 * answer per text (lock, review state and slots included).
	 *
	 * @param array<int,string> $texts
	 * @return array<string,string>
	 */
	private function translationsOf( array $texts ): array {
		$lang   = $this->context->code();
		$hashes = array();
		foreach ( $texts as $text ) {
			$unit = $this->extractor->unit( $text );
			if ( null !== $unit ) {
				$hashes[] = (string) $unit['hash'];
			}
		}
		if ( array() === $hashes ) {
			return array();
		}
		$this->tm->primer()->prime( $hashes, $lang );
		$map = array();
		foreach ( $texts as $text ) {
			$translated = $this->resolver->translateText( $text, $lang );
			if ( null !== $translated && $translated !== $text ) {
				$map[ $text ] = $translated;
			}
		}
		return $map;
	}

	/**
	 * Register labels as site-global rows; a no-op for every hash the stamp
	 * already holds, so an indexer run over a known index writes nothing.
	 *
	 * @param array<int,string> $texts
	 */
	private function collect( array $texts ): void {
		if ( null === $this->stamp ) {
			$stored      = get_option( self::STAMP_OPTION );
			$this->stamp = is_array( $stored ) ? array_fill_keys( array_map( 'strval', $stored ), true ) : array();
		}
		$added = false;
		foreach ( $texts as $text ) {
			$unit = $this->extractor->unit( $text );
			if ( null === $unit ) {
				continue; // a figure, a slug, a machine value: not a string
			}
			$hash = (string) $unit['hash'];
			if ( isset( $this->stamp[ $hash ] ) ) {
				continue;
			}
			$this->tm->sources()->upsertSource( $hash, (string) $unit['skeleton'], true, Producer::BRICKS );
			$this->stamp[ $hash ] = true;
			$added                = true;
		}
		if ( $added ) {
			update_option( self::STAMP_OPTION, array_keys( $this->stamp ), false );
		}
	}

	// ── The pure halves, held by unit tests ─────────────────────────────────

	/**
	 * The option texts that are LABELS: not the «All …» row, not the placeholder,
	 * not an empty string. Distinct, in order.
	 *
	 * @param array<int,mixed> $options
	 * @return array<int,string>
	 */
	public static function optionTexts( array $options ): array {
		$out = array();
		foreach ( $options as $option ) {
			if ( ! is_array( $option ) || ! empty( $option['is_all'] ) || ! empty( $option['is_placeholder'] ) ) {
				continue;
			}
			$text = isset( $option['text'] ) && is_string( $option['text'] ) ? trim( $option['text'] ) : '';
			if ( '' !== $text && ! in_array( $text, $out, true ) ) {
				$out[] = $text;
			}
		}
		return $out;
	}

	/**
	 * The same option list with each `text` that has a translation replaced by it — and NOTHING else touched:
	 * `value` is the URL parameter and the index key, `count`, `parent`, `children` are Bricks' own.
	 *
	 * @param array<int,mixed>     $options
	 * @param array<string,string> $map text => translation
	 * @return array<int,mixed>
	 */
	public static function withTexts( array $options, array $map ): array {
		if ( array() === $map ) {
			return $options;
		}
		foreach ( $options as $i => $option ) {
			if ( ! is_array( $option ) || ! empty( $option['is_all'] ) || ! empty( $option['is_placeholder'] ) ) {
				continue;
			}
			$text = isset( $option['text'] ) && is_string( $option['text'] ) ? trim( $option['text'] ) : '';
			if ( '' !== $text && isset( $map[ $text ] ) ) {
				$option['text'] = $map[ $text ];
			}
			// Bricks nests child terms under `children`; a taxonomy element never
			// reaches here, but a nested option keeps the same contract.
			if ( isset( $option['children'] ) && is_array( $option['children'] ) && array() !== $option['children'] ) {
				$option['children'] = self::withTexts( $option['children'], $map );
			}
			$options[ $i ] = $option;
		}
		return $options;
	}

	/**
	 * Rewrite the TEXT of every `<button … data-filter-id="…">` in an active-filters element; attributes and any
	 * icon markup inside the button are kept.
	 *
	 * @param callable(array<int,string>):array<string,string> $translate
	 */
	public static function rewriteButtons( string $html, callable $translate ): string {
		$rx = '#(<button\b[^>]*\bdata-filter-id="[^"]*"[^>]*>)(.*?)(</button>)#s';
		if ( ! preg_match_all( $rx, $html, $found, PREG_SET_ORDER ) ) {
			return $html;
		}
		$labels = array();
		foreach ( $found as $button ) {
			$label = self::buttonLabel( $button[2] );
			if ( '' !== $label && ! in_array( $label, $labels, true ) ) {
				$labels[] = $label;
			}
		}
		if ( array() === $labels ) {
			return $html;
		}
		$map = $translate( $labels );
		if ( ! is_array( $map ) || array() === $map ) {
			return $html;
		}
		$out = preg_replace_callback(
			$rx,
			static function ( array $button ) use ( $map ): string {
				$label = self::buttonLabel( $button[2] );
				if ( '' === $label || ! isset( $map[ $label ] ) ) {
					return $button[0];
				}
				$escaped = htmlspecialchars( $label, ENT_QUOTES, 'UTF-8' );
				$inner   = $button[2];
				// The label as Bricks printed it: escaped, or raw when nothing needed escaping.
				foreach ( array_unique( array( $escaped, $label ) ) as $printed ) {
					if ( str_contains( $inner, $printed ) ) {
						$inner = str_replace( $printed, htmlspecialchars( $map[ $label ], ENT_QUOTES, 'UTF-8' ), $inner );
						break;
					}
				}
				return $button[1] . $inner . $button[3];
			},
			$html
		);
		return is_string( $out ) ? $out : $html;
	}

	/**
	 * The visible label of a chip: the icon's whole SUBTREE removed (an `<i>`, an
	 * inline `<svg>` or a `<span>` may carry text of its own — a «×», a title),
	 * then tags stripped, entities decoded, trimmed.
	 */
	private static function buttonLabel( string $inner ): string {
		$without_icons = (string) preg_replace( '#<(svg|i|span)\b[^>]*>.*?</\1>#is', '', $inner );
		return trim( html_entity_decode( strip_tags( $without_icons ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
