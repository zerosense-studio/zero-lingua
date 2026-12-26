<?php
/**
 * What a taxonomy term's translatable strings ARE (name, description, its custom fields), and their
 * translation at render. stringsFor() is the one definition, sibling of Status::postHashes(): what a
 * collector writes but leaves out of it is reachable by no UI. Fields are read from raw term meta, so
 * collection does not depend on rendering.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Lang\Context;
use ZeroLingua\Render\PrimeList;
use ZeroLingua\Render\SourceOnFailure;
use ZeroLingua\Seo\OriginalOnly;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\MetaStrings;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Store\Producer;

final class TaxonomyTranslator {

	/** Term meta: the term's DESCRIPTION hash. Single-valued, like the name. */
	public const DESC_HASH_META = '_zl_desc_hash';

	/**
	 * Term meta: ONE ROW PER HASH the term's own fields contribute, so the Strings pool's SQL EXISTS can
	 * prove a field as it proves a name (a serialized array cannot JOIN). DynamicFields keeps its own
	 * render stamp; neither set contains the other.
	 */
	public const STRINGS_META = '_zl_term_string';

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	public function registerCollector(): void {
		add_action( 'created_term', array( $this, 'collect' ), 10, 1 );
		add_action( 'edited_term', array( $this, 'collect' ), 10, 1 );
	}

	/**
	 * Collect every term of every panel taxonomy — the backfill for terms that predate
	 * a collector change, since collect() only fires on created_term/edited_term.
	 */
	public function rebuildAll(): void {
		$ids = get_terms(
			array(
				'taxonomy'   => self::panelTaxonomies(),
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		if ( is_wp_error( $ids ) ) {
			return;
		}
		foreach ( $ids as $id ) {
			$this->collect( (int) $id );
		}
	}

	public function registerApplier(): void {
		add_filter( 'get_term', array( $this, 'term' ) );
		// The main query's posts, before WordPress caches their terms one get_term() at a time.
		add_filter( 'posts_results', array( $this, 'primeQueried' ), PHP_INT_MAX, 2 );
		// …and any other fetch of MANY posts' terms (a split main query: archives, the blog
		// index), batched on its first name that would be a query (noteObjectTerms()).
		add_filter( 'terms_pre_query', array( $this, 'noteObjectTerms' ), 10, 2 );
		add_filter( 'single_term_title', array( $this, 'string' ) );
		add_filter( 'get_the_archive_title', array( $this, 'string' ) );
		// THE BELT for the read-seam above — see restoreName().
		add_filter( 'wp_update_term_data', array( $this, 'restoreName' ), 10, 3 );
	}

	public function collect( int $term_id ): void {
		$term = get_term( $term_id );
		// Only taxonomies the panel lists: a stamp is a CLAIM («some container shows
		// this») and a claim no container honours hides the string from every list.
		// `edited_term` also fires for nav_menu, post_format and private taxonomies.
		if ( $term instanceof \WP_Term && in_array( $term->taxonomy, self::panelTaxonomies(), true ) ) {
			$this->stringsFor( $term );
		}
	}

	/**
	 * The taxonomies the PANEL offers, as slugs: public AND with a UI. Routing keeps plain `public` (it must build
	 * a URL for anything a visitor lands on).
	 *
	 * @return string[]
	 */
	public static function panelTaxonomies(): array {
		$out = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $slug => $taxonomy ) {
			if ( ! empty( $taxonomy->show_ui ) ) {
				$out[] = (string) $slug;
			}
		}
		// WooCommerce's global attributes (`pa_*`) are public=false, show_ui=false, yet
		// their terms are values a shopper reads («Colour: Red»). Admitted by Woo's own
		// registry, never as «every non-public taxonomy» (that would let in
		// product_visibility, product_type and private bookkeeping).
		foreach ( WooAttributes::taxonomies() as $slug ) {
			if ( taxonomy_exists( $slug ) ) {
				$out[] = $slug;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Every source hash this term contributes, in reading order, labelled with its role (name, description, each
	 * field).
	 *
	 * @return array<string,string> hash => role label
	 */
	public function stringsFor( \WP_Term $term ): array {
		$units = $this->unitsFor( $term );
		$this->persist( $term, $units );

		$roles = array();
		foreach ( $units as $hash => $unit ) {
			$roles[ (string) $hash ] = (string) $unit['role'];
		}
		return $roles;
	}

	/**
	 * A list about to be collected: its names' source rows read once (TranslationMemory::primeSourceRows()), so
	 * persist() can skip names with nothing to write.
	 *
	 * @param \WP_Term[] $terms
	 * @return array<int,string> term_id => the hash of its name, for the terms whose name is text
	 */
	public function primeNames( array $terms ): array {
		$hashes = array();
		foreach ( $terms as $term ) {
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$raw  = $this->context->atSource( static fn() => get_term( $term->term_id, $term->taxonomy ) );
			$name = $this->extractor->unit( (string) ( $raw instanceof \WP_Term ? $raw : $term )->name );
			if ( $name ) {
				$hashes[ (int) $term->term_id ] = (string) $name['hash'];
			}
		}
		$this->tm->sources()->primeSourceRows( array_values( $hashes ) );
		return $hashes;
	}

	/**
	 * Every term's name and description hash, any taxonomy, raw from the tables (no filter, no registration):
	 * a live term claims its rows (Core\HistoryPrune, L27041).
	 *
	 * @return string[]
	 */
	public function allStrings(): array {
		global $wpdb;
		$out = array();
		for ( $at = 0; array() !== ( $rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT t.name, tt.description FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id ORDER BY tt.term_taxonomy_id LIMIT %d, 1000", $at ), ARRAY_N ) ); $at += 1000 ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, Generic.CodeAnalysis.AssignmentInCondition
			foreach ( array_merge( ...$rows ) as $text ) {
				$unit = $this->extractor->unit( (string) $text );
				if ( $unit ) {
					$out[ (string) $unit['hash'] ] = true;
				}
			}
		}
		return array_keys( $out );
	}

	/**
	 * Name, description and custom fields as hash => {skeleton, role, producer}. One row per TEXT: when name and a
	 * field hold the same words, the first role wins, in the order a human reads a term.
	 *
	 * @return array<string,array{skeleton:string,role:string,producer:int,stamp:string}>
	 */
	private function unitsFor( \WP_Term $term ): array {
		// The object handed in may already be translated (get_term() runs our own
		// filter): re-fetch at source; keep the caller's object only if that fails.
		$raw = $this->context->atSource( static fn() => get_term( $term->term_id, $term->taxonomy ) );
		if ( $raw instanceof \WP_Term ) {
			$term = $raw;
		}
		$units = array();

		// Site-global (upsertSource's third argument): a term's strings render on
		// archives and in any post's meta, never vouched for by one post.
		$name = $this->extractor->unit( (string) $term->name );
		if ( $name ) {
			$units[ (string) $name['hash'] ] = array(
				'skeleton' => (string) $name['skeleton'],
				'role'     => __( 'Name', 'zero-lingua' ),
				'producer' => Producer::TERM,
				'stamp'    => 'name',
			);
		}

		$description = $this->extractor->unit( (string) $term->description );
		if ( $description && ! isset( $units[ (string) $description['hash'] ] ) ) {
			$units[ (string) $description['hash'] ] = array(
				'skeleton' => (string) $description['skeleton'],
				'role'     => __( 'Description', 'zero-lingua' ),
				'producer' => Producer::TERM,
				'stamp'    => 'description',
			);
		}

		foreach ( $this->fieldUnits( $term ) as $hash => $unit ) {
			if ( ! isset( $units[ $hash ] ) ) {
				$units[ $hash ] = $unit;
			}
		}
		return $units;
	}

	/**
	 * Which FIELD slots each of this term's hashes comes from, for display (counters use stringsFor()): unitsFor()
	 * keeps one row per text.
	 *
	 * @return array<string,string[]> hash => field paths, in the order they were read
	 */
	public function fieldSlotsFor( \WP_Term $term ): array {
		// Every path matters here; the walk lives in MetaStrings::slots() because a
		// post's fields ask the same question (PanelItemRoutes::itemStrings).
		return MetaStrings::slots( $this->fieldMeta( $term ), $this->extractor );
	}

	/**
	 * The term's raw meta, less what a Meta Box field stores without it being text (FieldSources::textOnlyMeta();
	 * the same rule as a post's fields).
	 *
	 * @return array<string,mixed>
	 */
	private function fieldMeta( \WP_Term $term ): array {
		$meta = get_term_meta( $term->term_id );
		return is_array( $meta ) ? FieldSources::textOnlyMeta( $meta, 'term', (int) $term->term_id ) : array();
	}

	/**
	 * The term's own custom fields, read from RAW term meta. Not the render path: the sifting is stated once, in
	 * MetaStrings, shared with a post's fields.
	 *
	 * @return array<string,array{skeleton:string,role:string,producer:int,stamp:string}>
	 */
	private function fieldUnits( \WP_Term $term ): array {
		$out = array();
		foreach ( MetaStrings::from( $this->fieldMeta( $term ), $this->extractor ) as $hash => $found ) {
			$out[ (string) $hash ] = array(
				'skeleton' => (string) $found['skeleton'],
				'role'     => (string) $found['path'],
				'producer' => Producer::FIELD,
				'stamp'    => 'field',
			);
		}
		return $out;
	}

	/**
	 * Register the sources and stamp the set; a no-op when nothing changed.
	 *
	 * @param array<string,array{skeleton:string,role:string,producer:int,stamp:string}> $units
	 */
	private function persist( \WP_Term $term, array $units ): void {
		$description = '';
		$fields      = array();
		foreach ( $units as $hash => $unit ) {
			if ( 'name' === $unit['stamp'] ) {
				if ( ! $this->tm->sources()->sourceRowHolds( (string) $hash, (string) $unit['skeleton'], true, Producer::TERM ) ) {
					$this->tm->sources()->upsertSource( (string) $hash, (string) $unit['skeleton'], true, Producer::TERM );
				}
				continue;
			}
			if ( 'description' === $unit['stamp'] ) {
				$description = (string) $hash;
				continue;
			}
			$fields[] = (string) $hash;
		}

		$derived = $fields;
		if ( '' !== $description ) {
			$derived[] = $description;
		}
		sort( $derived );
		$stamped = $this->stamped( $term );
		sort( $stamped );
		if ( $derived === $stamped ) {
			return;   // unchanged -> no writes, so listing a page of terms costs none
		}

		// Each branch NAMES its producer bit rather than passing a variable: the drift
		// gate reads these call sites statically, and a row without a declared producer
		// is permanently un-sweepable.
		foreach ( $units as $hash => $unit ) {
			if ( 'field' === $unit['stamp'] ) {
				$this->tm->sources()->upsertSource( (string) $hash, (string) $unit['skeleton'], true, Producer::FIELD );
			} else {
				$this->tm->sources()->upsertSource( (string) $hash, (string) $unit['skeleton'], true, Producer::TERM );
			}
		}

		if ( '' !== $description ) {
			update_term_meta( $term->term_id, self::DESC_HASH_META, $description );
		} else {
			delete_term_meta( $term->term_id, self::DESC_HASH_META );
		}

		// Delete-then-insert, so a field whose text changed stops being claimed by
		// this term: the stamp is a live claim, not a history of one.
		delete_term_meta( $term->term_id, self::STRINGS_META );
		foreach ( $fields as $hash ) {
			add_term_meta( $term->term_id, self::STRINGS_META, $hash );
		}
	}

	/**
	 * What this term is currently stamped as contributing, name aside.
	 *
	 * @return string[]
	 */
	private function stamped( \WP_Term $term ): array {
		$out         = array();
		$description = get_term_meta( $term->term_id, self::DESC_HASH_META, true );
		if ( is_string( $description ) && '' !== $description ) {
			$out[] = $description;
		}
		foreach ( (array) get_term_meta( $term->term_id, self::STRINGS_META ) as $hash ) {
			if ( is_string( $hash ) && '' !== $hash ) {
				$out[] = $hash;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Core and WooCommerce internal bookkeeping taxonomies, read back as machine keys
	 * (`<theme>//<slug>`, `exclude-from-catalog`, `simple`), never shown to a reader.
	 * Translating them could only break them, and every shop query fetches them.
	 */
	private const INTERNAL_TAXONOMIES = array( 'wp_theme', 'wp_template_part_area', 'product_visibility', 'product_type' );

	/**
	 * term() hands the name through untouched while primeQueried() fills the term cache —
	 * a flag rather than remove_filter()/add_filter(), which would put this callback back
	 * at the END of its priority and change the order other get_term filters run in.
	 */
	private bool $passthrough = false;

	/**
	 * A fetch of MANY objects' terms under way (noteObjectTerms()): the objects and the
	 * taxonomies, until its first name that would cost a query primes them all.
	 *
	 * @var array{ids:int[],taxonomies:string[]}|null
	 */
	private ?array $fetching = null;

	/**
	 * How many terms a shop taxonomy may have and still be primed whole (primeTaxonomy());
	 * past it, reading it all would cost more than it saves.
	 */
	public const WHOLE_CAP = 500;

	/**
	 * `taxonomy|lang` => true: a shop taxonomy this request already read whole (or found
	 * past WHOLE_CAP). Per request, like the term memo it fills.
	 *
	 * @var array<string,true>
	 */
	private array $whole = array();

	/**
	 * `get_term`: the term with its name translated — or, when translating throws, the
	 * term as it came (SourceOnFailure), never a 500.
	 *
	 * @param mixed $term
	 * @return mixed
	 */
	public function term( $term ) {
		if ( $this->passthrough || ! $this->context->translating() || ! ( $term instanceof \WP_Term ) || '' === (string) $term->name ) {
			return $term;
		}
		if ( in_array( $term->taxonomy, self::INTERNAL_TAXONOMIES, true ) ) {
			return $term;
		}
		if ( in_array( $term->taxonomy, OriginalOnly::taxonomies(), true ) ) {
			$this->resolver->refuse( (string) $term->name );
			return $term;
		}
		$code = $this->context->code();
		try {
			if ( null !== $this->fetching && ! $this->resolver->answersWithoutQuery( (string) $term->name, $code ) ) {
				$this->primeFetching( $code );
			}
			if ( self::primedWhole( (string) $term->taxonomy ) && ! isset( $this->whole[ $term->taxonomy . '|' . $code ] ) && ! $this->listLearns( $code ) && ! $this->resolver->answersWithoutQuery( (string) $term->name, $code ) ) {
				$this->primeTaxonomy( (string) $term->taxonomy, $code );
			}
			$translated = $this->resolver->translateText( (string) $term->name, $code );
		} catch ( \Throwable $e ) {
			SourceOnFailure::log( 'term', $e );
			return $term;
		}
		if ( null !== $translated ) {
			$term->name = $translated;
		}
		return $term;
	}

	/**
	 * `terms_pre_query`: a term query about to fetch the terms of MANY objects — the one a
	 * SPLIT main query runs inside WP_Query, where primeQueried() cannot reach — after which
	 * WordPress hands each term through `get_term`, one lookup each. Only noted here; the
	 * first name that would cost a query primes every name of those objects in one
	 * statement (primeFetching()). Nothing is answered: WordPress runs its own query.
	 *
	 * @param mixed $terms
	 * @param mixed $query
	 * @return mixed
	 */
	public function noteObjectTerms( $terms, $query = null ) {
		$this->fetching = null;
		if ( null !== $terms || $this->passthrough || ! ( $query instanceof \WP_Term_Query ) || ! $this->context->translating() ) {
			return $terms;
		}
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $query->query_vars['object_ids'] ?? array() ) ) ) ) );
		if ( count( $ids ) < 2 ) {
			return $terms; // one object's terms: a batch would cost what it saves
		}
		$taxonomies = array_values( array_diff( array_filter( array_map( 'strval', (array) ( $query->query_vars['taxonomy'] ?? array() ) ) ), self::INTERNAL_TAXONOMIES ) );
		if ( array() !== $taxonomies ) {
			$this->fetching = array(
				'ids'        => $ids,
				'taxonomies' => $taxonomies,
			);
		}
		return $terms;
	}

	/** The names of every term the noted objects carry, primed in one read, and the note dropped. */
	private function primeFetching( string $code ): void {
		$fetching       = $this->fetching;
		$this->fetching = null;
		if ( null === $fetching || \ZeroLingua\Store\ServingPack::coversChain( $code ) ) {
			return;
		}
		global $wpdb;
		$tax   = implode( ',', array_fill( 0, count( $fetching['taxonomies'] ), '%s' ) );
		$names = array();
		foreach ( array_chunk( $fetching['ids'], 500 ) as $chunk ) {
			$in    = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$names = array_merge(
				$names,
				(array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT t.name FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id WHERE tr.object_id IN ({$in}) AND tt.taxonomy IN ({$tax})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the IN lists are built of placeholders above
						...array_merge( $chunk, $fetching['taxonomies'] )
					)
				) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			);
		}
		if ( array() !== $names ) {
			$this->resolver->primeTexts( array_values( array_unique( array_map( 'strval', $names ) ) ), $code );
		}
	}

	/**
	 * The shop's taxonomies are primed whole (product_cat, product_tag, pa_*): their names reach a page
	 * one `get_term` at a time from places no prime reaches. Not while the render learns the page's list
	 * (listLearns()), nor over a persistent object cache, where it would be up to WHOLE_CAP round trips.
	 */
	private static function primedWhole( string $taxonomy ): bool {
		return ( 'product_cat' === $taxonomy || 'product_tag' === $taxonomy || str_starts_with( $taxonomy, 'pa_' ) ) && ! wp_using_ext_object_cache();
	}

	/** Does this render learn the page's list — or will it, once `wp` opens it? From `wp` on, TranslationMemory::learningList() says. */
	private function listLearns( string $code ): bool {
		return $this->tm->primer()->learningList( $code ) || ( ! did_action( 'wp' ) && PrimeList::mayLearn() );
	}

	/**
	 * A shop taxonomy's names, read RAW (never through `get_term`, which is this filter) and
	 * primed in one read; every other name is then a memo hit, misses included. Past
	 * WHOLE_CAP it stays per term. Once per taxonomy and language a request.
	 */
	private function primeTaxonomy( string $taxonomy, string $code ): void {
		$this->whole[ $taxonomy . '|' . $code ] = true;
		if ( \ZeroLingua\Store\ServingPack::coversChain( $code ) ) {
			return;
		}
		global $wpdb;
		$names = (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT t.name FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$taxonomy,
				self::WHOLE_CAP + 1
			)
		);
		if ( array() === $names || count( $names ) > self::WHOLE_CAP ) {
			return;
		}
		$this->resolver->primeTexts( array_values( array_unique( array_map( 'strval', $names ) ) ), $code );
	}

	/**
	 * The names of the terms the main query's posts carry, primed in ONE read at `posts_results`, before WP_Query
	 * hands each through `get_term`.
	 *
	 * @param mixed $posts
	 * @param mixed $query
	 * @return mixed
	 */
	public function primeQueried( $posts, $query = null ) {
		if ( ! is_array( $posts ) || array() === $posts || ! ( $query instanceof \WP_Query ) || ! $query->is_main_query()
			|| false === $query->get( 'update_post_term_cache', true ) || ! $this->context->translating()
			|| \ZeroLingua\Store\ServingPack::coversChain( $this->context->code() ) ) {
			return $posts;
		}
		try {
			$this->primeNamesOf( $posts );
		} catch ( \Throwable $e ) {
			SourceOnFailure::log( 'term', $e );
		}
		return $posts;
	}

	/**
	 * primeQueried() itself, unguarded. primeQueried() is the only caller.
	 *
	 * @param mixed[] $posts
	 */
	private function primeNamesOf( array $posts ): void {
		$by_type = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post ) {
				$by_type[ $post->post_type ][] = (int) $post->ID;
			}
		}
		$names             = array();
		$this->passthrough = true;
		try {
			foreach ( $by_type as $type => $ids ) {
				update_object_term_cache( $ids, $type );
				foreach ( get_object_taxonomies( (string) $type ) as $taxonomy ) {
					if ( in_array( $taxonomy, self::INTERNAL_TAXONOMIES, true ) ) {
						continue;
					}
					foreach ( $ids as $id ) {
						foreach ( (array) wp_cache_get( $id, $taxonomy . '_relationships' ) as $term_id ) {
							$term = is_numeric( $term_id ) ? \WP_Term::get_instance( (int) $term_id, $taxonomy ) : null;
							if ( $term instanceof \WP_Term && '' !== (string) $term->name ) {
								$names[ (string) $term->name ] = true;
							}
						}
					}
				}
			}
		} finally {
			$this->passthrough = false;
		}
		if ( array() !== $names ) {
			$this->resolver->primeTexts( array_keys( $names ), $this->context->code() );
		}
	}

	/**
	 * THE BELT: a term about to be written keeps its SOURCE name when the name is exactly the translation
	 * term() served. term() is weak-gated, and wp_update_term() fills omitted arguments from get_term(),
	 * so a description-only update while translating would store the translated name
	 * (tests/weak-gate-write-back-check.php). Compared in core's 'db' form; inert when not translating.
	 *
	 * @param mixed $data     `name`, `slug`, `term_group`, as wp_update_term() will write them.
	 * @param mixed $term_id
	 * @param mixed $taxonomy
	 * @return mixed
	 */
	public function restoreName( $data, $term_id = 0, $taxonomy = '' ) {
		if ( ! is_array( $data ) || ! isset( $data['name'] ) || ! is_string( $data['name'] ) || ! $this->context->translating() ) {
			return $data;
		}
		$tid    = is_numeric( $term_id ) ? (int) $term_id : 0;
		$tax    = is_scalar( $taxonomy ) ? (string) $taxonomy : '';
		$stored = \WP_Term::get_instance( $tid, $tax );
		if ( ! $stored instanceof \WP_Term ) {
			return $data;
		}
		$source      = (string) $stored->name;
		$served_term = $this->term( clone $stored );
		$served      = $served_term instanceof \WP_Term ? (string) $served_term->name : $source;
		if ( $served === $source ) {
			return $data;
		}
		$as_written = static function ( string $name ) use ( $tid, $tax ): string {
			$sanitized = wp_unslash( sanitize_term_field( 'name', wp_slash( $name ), $tid, $tax, 'db' ) );
			return is_scalar( $sanitized ) ? (string) $sanitized : '';
		};
		if ( $data['name'] === $as_written( $served ) ) {
			$data['name'] = $as_written( $source );
		}
		return $data;
	}

	/**
	 * `single_term_title`, `get_the_archive_title`: the text translated, or as it came
	 * when translating throws (SourceOnFailure).
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public function string( $value ) {
		if ( ! $this->context->translating() || ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		try {
			return $this->resolver->translateText( $value, $this->context->code() ) ?? $value;
		} catch ( \Throwable $e ) {
			SourceOnFailure::log( 'term', $e );
			return $value;
		}
	}
}
