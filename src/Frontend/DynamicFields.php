<?php
/**
 * Custom-field translation via Etch's dynamic-data seam (`etch/dynamic_data/{post,user,term,option}`):
 * translated languages are served from the TM, the default language is collected and stamped per object.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Blocks\BlockFormats;
use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\PostWalk;
use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Seo\OriginalOnly;
use ZeroLingua\Seo\SeoPlugin;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Store\Producer;
use ZeroLingua\Translate\AdminLabels;
use ZeroLingua\Translate\ClassicContent;

final class DynamicFields {

	/** Field namespaces in Etch's $data we translate/collect (not post body). */
	private const NAMESPACES = array( 'meta', 'etch', 'acf', 'metabox', 'jetengine' );

	/** Top-level post display fields Etch exposes raw (bypassing the_title). */
	private const DISPLAY_FIELDS = array( 'title', 'excerpt' );

	/**
	 * The featured image's texts Etch reads raw off the attachment (get_base_image_data()):
	 * each the attachment's own site-global row, served by identity, never collected as the
	 * post's (PLAN-DEUDA D47). The alt is MediaAlt's.
	 */
	private const IMAGE_TEXTS = array( 'title', 'caption' );

	/** Namespaces that DESCRIBE fields rather than hold values (Etch's `acf_meta.<field>.label`, filled for users and terms). */
	private const LABEL_NAMESPACES = array( 'acf_meta' );

	/** Union of NAMESPACES and LABEL_NAMESPACES for fingerprint() without per-call array_merge(). */
	private const FINGERPRINT_NAMESPACES = array( 'meta', 'etch', 'acf', 'metabox', 'jetengine', 'acf_meta' );

	/** Object-cache group for derived excerpts (persistent object cache only; keyed by SEAM_GEN). */
	private const EXCERPT_CACHE_GROUP = 'zl-excerpt';

	/** Bound on per-request handle()/collect() memo entries. */
	private const MEMO_CAP = 256;

	/**
	 * Etch's own post meta, which describes a component and is never text a reader sees. A LIST, not a
	 * prefix: a site's own `etch_hero_title` must keep translating; tests/drift-check.php names new
	 * keys from Etch's source. `meta` namespace, top-level key only, skipped like a `_` key.
	 */
	public const ETCH_META = array( 'etch_component_html_key', 'etch_component_properties', 'etch_component_legacy_id' );

	/**
	 * An SEO plugin's own post meta (robots, keywords, «off»), whether or not the plugin is still here. What of it a
	 * page prints, its descriptor names (SeoPlugin::ownsMetaPath()) or goes in the structured data (`rank_math_schema_…`).
	 */
	private const SEO_META = '/^(?:slim_seo|rank_math|yoast|seopress|aioseo|autodescription)(?!\w*_(?:schema|snippet)_)/i';

	/** Is this leaf a tool's own post meta (ETCH_META, SEO_META) — never a field of the site's? */
	public static function isNoTextMeta( string $ns, string $key ): bool {
		return 'meta' === $ns && ( in_array( $key, self::ETCH_META, true ) || ( 1 === preg_match( self::SEO_META, $key ) && ! SeoPlugin::ownsMetaPath( $key ) ) );
	}

	/** Post/user/term meta key caching that object's collected field-string hashes. */
	public const HASHES_META = '_zl_field_hashes';

	/**
	 * A POST'S FINGERPRINT (DECISIONS «la huella por post en los listados»): what produced its
	 * stamp, so a render that hands the same inputs skips the Extractor and displayUnits().
	 */
	public const PRINT_META = '_zl_field_print';

	/** @var array<int,string> blog_id => site configuration hash, once per request (configuration()) */
	private static array $configuration = array();

	/** Drop static configuration memo (multisite blog switch / tests). */
	public static function forgetConfiguration(): void {
		self::$configuration = array();
	}

	/** Option caching the option-pages' collected field-string hashes. */
	private const HASHES_OPTION = Persisted::OPTION_FIELD_HASHES;

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	/**
	 * Residue queue: blog_id => "type|id" => [ hash => skeleton ], flushed once at shutdown.
	 *
	 * @var array<int,array<string,array<string,string>>>
	 */
	private array $served = array();

	/** Blog ID whose per-request read memos are currently held. */
	private ?int $blog_id = null;

	/**
	 * Per-request memo of each object's stamp, so a loop of 200 reads it once each.
	 *
	 * @var array<string,array<string,true>>
	 */
	private array $stamps = array();

	/** @var string[]|null Stamp seen or written by the last collect() call in handle(). */
	private ?array $last_stamp = null;

	/**
	 * Per-request memo: "lang|post_id|len" => derived excerpt from translated post_content.
	 *
	 * @var array<string,string>
	 */
	private array $excerpts = array();

	/** @var array<string,string> lang => excerpt cache key prefix */
	private array $excerpt_salts = array();

	/** @var array<string,array{in:array<string,mixed>,stamp:?array<int,string>,sig:string}> */
	private array $collected = array();

	/** @var array<string,array{in:array<string,mixed>,out:array<string,mixed>,sig:string}> */
	private array $handled = array();

	/**
	 * Per-request memo: "type|id" => hash => [ source text, its letters ], the object's own rows (storedFormsOf()).
	 *
	 * @var array<string,array<string,array{0:string,1:string}>>
	 */
	private array $own_rows = array();

	/**
	 * Per-request memo: "type|id|printed hash" => the stored texts it is the printing of (storedFormsOf()).
	 *
	 * @var array<string,list<string>>
	 */
	private array $printings = array();

	/**
	 * Posts a text meta value was written to in this request, keyed by blog ID, collected at shutdown (onMetaWritten()).
	 *
	 * @var array<int,array<int,true>>
	 */
	private array $written = array();

	/** What a render runs when it wrote a post's stamp: the post's membership, recomputed (PLAN-DEUDA D71). */
	private ?\Closure $post_stamped = null;

	/**
	 * Wire the membership sync a render owes when it changes a post's stamp:
	 * MembershipCollector::onStamped(), the save's own path. Unwired (unit tests), a
	 * render only stamps.
	 */
	public function whenPostStamped( \Closure $sync ): void {
		$this->post_stamped = $sync;
	}

	public function register(): void {
		add_filter( 'etch/dynamic_data/post', array( $this, 'onPost' ), 10, 2 );
		add_filter( 'etch/dynamic_data/user', array( $this, 'onUser' ), 10, 2 );
		add_filter( 'etch/dynamic_data/term', array( $this, 'onTerm' ), 10, 3 );
		add_filter( 'etch/dynamic_data/option', array( $this, 'onOption' ), 10, 1 );
		// One residue queue and one flush for every door adapter.
		add_action( 'shutdown', array( $this, 'flushServed' ) );
		add_action( 'added_post_meta', array( $this, 'onMetaWritten' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'onMetaWritten' ), 10, 4 );
		add_action( 'wp_after_insert_post', array( $this, 'onAfterInsert' ) );
		add_action( 'created_term', array( $this, 'onTermSaved' ), 20, 1 );
		add_action( 'edited_term', array( $this, 'onTermSaved' ), 20, 1 );
		add_action( 'shutdown', array( $this, 'collectWritten' ), 9 );
		add_action( 'zero_lingua/translation_purge', array( $this, 'clearMemos' ), 10, 0 );
		add_action( 'zero_lingua/languages_changed', array( $this, 'clearMemos' ), 10, 0 );
	}

	/** Drop per-request translated memos when translations change mid-request. */
	public function clearMemos(): void {
		$this->handled       = array();
		$this->excerpts      = array();
		$this->excerpt_salts = array();
	}

	private static function blogId(): int {
		return function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
	}

	/** Drop per-request read memos when WordPress switches blogs within a request. */
	private function syncBlog(): void {
		$bid = self::blogId();
		if ( null !== $this->blog_id && $this->blog_id !== $bid ) {
			$this->stamps        = array();
			$this->last_stamp    = null;
			$this->excerpts      = array();
			$this->excerpt_salts = array();
			$this->collected     = array();
			$this->handled       = array();
			$this->own_rows      = array();
			$this->printings     = array();
		}
		$this->blog_id = $bid;
	}

	/** @param mixed $term_id */
	public function onTermSaved( $term_id ): void {
		$id = is_numeric( $term_id ) ? (int) $term_id : 0;
		if ( $id > 0 ) {
			$this->collectObject( 'term', $id );
		}
	}

	/**
	 * A text value written to a post's meta with no save after it (`wp post meta add`, an import, REST meta,
	 * a metabox saved after ours): the post is collected at shutdown, so it owns the field without a visit
	 * in the source language (trinksportgruppe.wine, 11-11). Only what collect() could own queues the post.
	 *
	 * @param mixed $meta_id
	 * @param mixed $post_id
	 * @param mixed $key
	 * @param mixed $value
	 */
	public function onMetaWritten( $meta_id, $post_id, $key, $value ): void {
		if ( is_string( $key ) && ! str_starts_with( $key, '_' ) && ! self::isNoTextMeta( 'meta', $key ) && is_string( $value ) && '' !== trim( $value ) && ! is_numeric( $value ) && null !== $this->extractor->unit( $value ) ) {
			$this->written[ self::blogId() ][ is_numeric( $post_id ) ? (int) $post_id : 0 ] = true;
		}
	}

	/**
	 * The posts onMetaWritten() queued, collected as their save would (storage door), or on Etch through
	 * Etch's own array, which our seam collects as a render (L26622). A stamp that changed brings membership.
	 */
	public function collectWritten(): void {
		$by_blog       = $this->written;
		$this->written = array();
		if ( array() === $by_blog ) {
			return;
		}
		$current = self::blogId();
		$ms      = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' );
		foreach ( $by_blog as $blog_id => $ids ) {
			$switched = $ms && $blog_id > 0 && $blog_id !== $current;
			if ( $switched ) {
				switch_to_blog( $blog_id );
			}
			try {
				foreach ( array_keys( $ids ) as $id ) {
					$this->collectWrittenPost( $id );
				}
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}

	/** A queued post, collected now: its save is over (`wp_after_insert_post`, after every save_post's meta). */
	public function onAfterInsert( int $id ): void {
		$bid = self::blogId();
		if ( ! isset( $this->written[ $bid ][ $id ] ) ) {
			return;
		}
		unset( $this->written[ $bid ][ $id ] );
		$this->collectWrittenPost( $id );
	}

	private function collectWrittenPost( int $id ): void {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $id ) || wp_is_post_autosave( $id ) || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		if ( self::storageDoorOpen() ) {
			$this->collectObject( 'post', $id ) && $this->stampedOnRender( 'post', $id );
		} elseif ( trait_exists( '\Etch\Traits\DynamicData' ) && ! BricksDocuments::off( 'etch-fields' ) ) {
			$this->context->atSource( static fn() => self::etchData( $post ) );
		}
		PostWalk::release( $id );
	}

	/** Etch's array for a post, built by Etch's own trait as its render builds it: its filter runs onPost(). */
	private static function etchData( \WP_Post $post ): void {
		try {
			( new class() {
				use \Etch\Traits\DynamicData;

				/** @return array<string,mixed> */
				public function of( \WP_Post $post ): array {
					return $this->get_dynamic_data( $post );
				}
			} )->of( $post );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Zerø Lingua DynamicFields::etchData: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	/** @param mixed $post See Translate\Collector::onSave() — core can hand null. */
	public function onSavePost( int $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( 'trash' === $post->post_status || 'auto-draft' === $post->post_status ) {
			return;
		}
		if ( ! self::storageDoorOpen() ) {
			// On Etch the save collects Etch's own array once its meta is all written (onAfterInsert());
			// the pass, which is no save_post, at once (L26622).
			$this->forgetWhatNoFieldOwns( $post );
			$this->written[ self::blogId() ][ $post_id ] = true;
			doing_action( 'save_post' ) || $this->onAfterInsert( $post_id );
			return;
		}
		$this->collectObject( 'post', $post_id );
		unset( $this->written[ self::blogId() ][ $post_id ] );   // what its meta writes queued, this save collected
	}

	/**
	 * A stamp that still holds what no field owns, where no save rewrites it (an Etch site: the render
	 * is its only writer): what is no text (isNoTextMeta(), a machine value) and Meta Box types with no text (FieldSources::textOnlyFields()),
	 * dropped as the save does. ONLY REMOVES: adding is the render's job; readers run only while a hash
	 * is unexplained.
	 */
	private function forgetWhatNoFieldOwns( \WP_Post $post ): void {
		$stamp = $this->stampGet( 'post', $post->ID );
		if ( array() === $stamp ) {
			return;
		}
		$data = FieldSources::forPost( $post->ID, BricksDocuments::active() );
		// What a collect from storage would stamp: the fields the filter keeps, and the display fields.
		$kept  = array_merge( array_keys( $this->fieldPairs( FieldSources::textOnlyFields( $data, 'post', $post->ID ) ) ), array_keys( $this->displayUnits( $post ) ) );
		$loose = array_diff( $stamp, array_map( 'strval', $kept ) );
		if ( array() === $loose ) {
			return;
		}
		$gone = array();
		$meta = is_array( $data['meta'] ?? null ) ? $data['meta'] : array();
		$sum  = new Hasher();
		foreach ( $meta as $key => $values ) {
			foreach ( (array) $values as $value ) {
				if ( is_string( $value ) && ( self::isNoTextMeta( 'meta', (string) $key ) || $this->extractor->isMachineValue( $value ) ) ) {
					$gone[] = $sum->hash( $sum->skeleton( trim( $value ) )[0] );
				}
			}
		}
		$drop  = array_intersect( $loose, $gone );
		$loose = array_diff( $loose, $drop );
		if ( array() !== $loose && isset( $data['acf'] ) ) {
			$acf_gone = array_diff( array_keys( $this->fieldPairs( $data ) ), array_keys( $this->fieldPairs( FieldSources::textOnlyFields( $data, 'post', $post->ID ) ) ) );
			$acf_hit  = array_intersect( $loose, array_map( 'strval', $acf_gone ) );
			$drop     = array_merge( $drop, $acf_hit );
			$loose    = array_diff( $loose, $acf_hit );
		}
		// Per reading: what it holds, less what the type filter leaves of it.
		foreach ( FieldSources::metaboxEveryType( $post ) as $reader ) {
			if ( array() === $loose ) {
				break;
			}
			$all   = array(
				'meta'    => $data['meta'] ?? array(),
				'metabox' => $reader(),
			);
			$gone  = array_diff( array_keys( $this->fieldPairs( $all ) ), array_keys( $this->fieldPairs( FieldSources::textOnlyFields( $all, 'post', $post->ID ) ) ) );
			$hit   = array_intersect( $loose, array_map( 'strval', $gone ) );
			$drop  = array_merge( $drop, $hit );
			$loose = array_diff( $loose, $hit );
		}
		if ( array() === $drop ) {
			return;
		}
		$hashes = array_values( array_diff( $stamp, $drop ) );
		sort( $hashes );
		$this->stampSet( 'post', $post->ID, $hashes );
		$this->forgetObject( 'post', $post->ID );
	}

	/**
	 * Is there a render door on this site that cannot collect for itself? Bricks (values
	 * arrive one at a time) and core blocks when we translate them (a bound paragraph
	 * carries a link, not text). On Etch alone, Etch's seam collects at render.
	 */
	public static function storageDoorOpen(): bool {
		return BricksDocuments::active() || BlockFormats::coreBlocksEnabled();
	}

	/**
	 * Register an object's field strings from STORAGE through the same collect() Etch's
	 * array goes through, so what a post owns does not depend on which host renders it. True when its stamp changed.
	 */
	public function collectObject( string $type, int $id ): bool {
		try {
			$labels = BricksDocuments::active();
			$data   = match ( $type ) {
				'post'  => FieldSources::forPost( $id, $labels ),
				'term'  => FieldSources::forTerm( $id, $labels ),
				'user'  => FieldSources::forUser( $id, $labels ),
				default => array(),
			};
			if ( array() !== $data ) {
				// collect() also stamps the DISPLAY fields (displayUnits()), as the render does,
				// so a save never drops the title and excerpt from the stamp (PLAN-DEUDA D69).
				$changed = $this->collect( $data, $type, $id );
				$this->forgetObject( $type, $id );
				return $changed;
			}
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Zerø Lingua DynamicFields::collectObject: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
		return false;
	}

	/**
	 * The source backfill for the storage doors, over the same posts the sources backfill
	 * walks, so imported content owns its field strings without a render.
	 */
	public function rebuildAll( bool $force = false ): void {
		if ( ! $force && ! self::storageDoorOpen() ) {
			return;
		}
		$types = array_values( get_post_types( array( 'public' => true ) ) );
		$ids   = get_posts(
			array(
				'post_type'        => $types,
				'post_status'      => 'any',
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		foreach ( $ids as $id ) {
			$this->collectObject( 'post', (int) $id );
			PostWalk::release( (int) $id );
		}
		if ( function_exists( 'get_taxonomies' ) && function_exists( 'get_terms' ) ) {
			$taxonomies = array_values( get_taxonomies( array( 'public' => true ) ) );
			if ( array() !== $taxonomies ) {
				$terms = get_terms(
					array(
						'taxonomy'   => $taxonomies,
						'hide_empty' => false,
						'fields'     => 'ids',
						'number'     => 1000,
					)
				);
				if ( is_array( $terms ) ) {
					foreach ( $terms as $term ) {
						$tid = (int) $term;
						if ( $tid > 0 ) {
							$this->collectObject( 'term', $tid );
						}
					}
				}
			}
		}
	}

	/**
	 * ONE value, through a door that hands values one at a time: translated by content identity (`$leaf`
	 * is the slot), or in the source language noted for the residue. The per-field opt-out is asked here.
	 *
	 * @param bool                         $plain  The sink escapes on its own: hand the translation over decoded.
	 * @param (\Closure(string):string)|null $format The door's formatter of the STORED value, when known: see storedFormsOf().
	 * @param bool                         $text   False when the field's type holds no text (FieldSources::metaboxFieldNotText()).
	 * @param bool|null                    $editor Is it an editor field? Null when its type is not known (curled()).
	 */
	public function serveValue( string $value, string $ns, string $leaf, string $type, int $id, bool $plain = false, ?\Closure $format = null, bool $text = true, bool $require_p = true, ?bool $editor = null ): string {
		if ( '' === trim( $value ) ) {
			return $value;
		}
		try {
			$this->syncBlog();
			// ETCH_META is refused like an opted-out field, before the filter is asked.
			if ( self::isNoTextMeta( $ns, $leaf ) || ! (bool) Hooks::filter( 'zero_lingua/translatable_field', true, $leaf, $value, $ns ) ) {
				// HOOKS.md promises an excluded field never picks up a translation stored
				// under the same text; refusing it keeps that true at the HTML seam too
				// (Translate\Resolver::refuse()).
				$this->resolver->refuse( $value );
				return $value;
			}
			if ( $this->context->isDefault() ) {
				if ( $text ) {
					$this->noteServed( $type, $id, $value, $format, $require_p );
				}
				return $value;
			}
			$lang = $this->context->code();
			if ( 'post' === $type && $id > 0 && ! $this->tm->primer()->isPrimed( $id, $lang ) ) {
				// One prime per post per request, as the Etch path takes per object.
				$this->tm->primer()->primeForPost( $id, $lang );
			}
			// What it prints may be, letter by letter, the post's excerpt: the field's own words go first.
			$served = null !== $format && 'post' === $type && ( $this->extractor->unit( $value )['hash'] ?? null ) === $this->excerptHash( $id )
				? $this->servePrinting( $value, $type, $id, $lang, $leaf, $plain, $format, $require_p ) : null;
			$served ??= self::curled( $this->resolver->translateText( $value, $lang, false, false, $this->slotOf( $value, $type, $id, $leaf, $lang ), $plain ), $value, null === $format ? false : $editor );
			if ( null === $served && null !== $format ) {
				$served = $this->servePrinting( $value, $type, $id, $lang, $leaf, $plain, $format, $require_p );
			}
			return $served ?? $value;
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Zerø Lingua DynamicFields::serveValue: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			return $value;
		}
	}

	/**
	 * The slot a field's text is read from: its post's own words for it first (ServingReader::ownFieldSlot()), then the
	 * field's path. Of a kind kept in the original, the post or term it is of, which is what serves it as written.
	 */
	private function slotOf( string $value, string $type, int $id, string $leaf, string $lang ): string {
		$kind = array( 'post' => PostAbsent::POST, 'term' => PostAbsent::TERM )[ $type ] ?? null;
		if ( null !== $kind && OriginalOnly::covers( $kind, $id ) ) {
			return $type . ':' . $id . ':field';
		}
		$unit = 'post' === $type && $id > 0 ? $this->extractor->unit( $value ) : null;
		return null === $unit ? $leaf : ( $this->tm->reader()->ownFieldSlot( (string) $unit['hash'], $lang, $id, $leaf ) ?? $leaf );
	}

	/** Active target language code when rendering a translation, or `''` on the default language. */
	public function translatingLanguage(): string {
		return $this->context->translating() ? $this->context->code() : '';
	}

	/** The residue: a value the SOURCE page printed that the object's stamp does not hold. Queued, not written, to avoid a write per loop item. */
	private function noteServed( string $type, int $id, string $value, ?\Closure $format = null, bool $require_p = true ): void {
		$this->syncBlog();
		if ( ! $this->context->isDefault() || ( 'option' !== $type && $id <= 0 ) ) {
			return;
		}
		$unit = $this->extractor->unit( $value );
		if ( null === $unit ) {
			return;
		}
		$bid  = self::blogId();
		$key  = $type . '|' . $id;
		$hash = (string) $unit['hash'];
		if ( ! isset( $this->stamps[ $key ] ) ) {
			$this->stamps[ $key ] = array_fill_keys( $this->stampGet( $type, $id ), true );
		}
		if ( isset( $this->stamps[ $key ][ $hash ] ) || isset( $this->served[ $bid ][ $key ][ $hash ] ) ) {
			return;
		}
		// A printing of a text the object already stores would be its twin (storedFormsOf()).
		if ( null !== $format && array() !== $this->storedFormsOf( $type, $id, $value, $unit, $format, $require_p ) ) {
			return;
		}
		$this->served[ $bid ][ $key ][ $hash ] = (string) $unit['skeleton'];
	}

	/** @return (\Closure(string):string)|null */
	public static function acfFormatter( bool $autop = true ): ?\Closure {
		return DynamicFieldTree::acfFormatter( $autop );
	}

	/**
	 * A printed value that is the builder's formatting of a stored one (a Meta Box wysiwyg through Bricks'
	 * parse_editor_content()), resolved to the stored row on both sides.
	 *
	 * @param array{skeleton:string,placeholders:array<int,string>,hash:string} $unit $printed's own unit
	 * @param \Closure(string):string                                            $format
	 * @return list<string> The source texts of the object's rows that $printed is the printing of, a post's excerpt last: no field is it.
	 */
	private function storedFormsOf( string $type, int $id, string $printed, array $unit, \Closure $format, bool $require_p = true ): array {
		if ( $require_p && false === strpos( $printed, '<' ) ) {
			return array();
		}
		$key  = $type . '|' . $id;
		$memo = $key . '|' . $unit['hash'];
		if ( array_key_exists( $memo, $this->printings ) ) {
			return $this->printings[ $memo ];
		}
		if ( ! isset( $this->own_rows[ $key ] ) ) {
			$this->own_rows[ $key ] = array();
			foreach ( $this->tm->rows()->sourcesForHashes( $this->stampGet( $type, $id ) ) as $hash => $source ) {
				$this->own_rows[ $key ][ (string) $hash ] = array( (string) $source, self::letters( (string) $source ) );
			}
		}
		$letters = self::letters( $printed );
		$found   = array();
		foreach ( $this->own_rows[ $key ] as $hash => list( $source, $source_letters ) ) {
			// Not the printed row itself, which an older stamp may still hold.
			if ( (string) $hash === $unit['hash'] || $source_letters !== $letters ) {
				continue;
			}
			$formatted = $this->extractor->unit( (string) $format( $source ) );
			if ( null !== $formatted && $formatted['hash'] === $unit['hash'] ) {
				$found[ (string) $hash ] = $source;
			}
		}
		if ( count( $found ) > 1 && 'post' === $type ) {
			$found = array_diff_key( $found, array( $this->excerptHash( $id ) => true ) ) + $found;
		}
		$found = array_values( $found );
		return $this->printings[ $memo ] = $found;
	}

	/**
	 * Serving's half of storedFormsOf(): the stored row's translation, run through the same
	 * formatter as its source. Null when there is no stored form or no translation.
	 *
	 * @param \Closure(string):string $format
	 */
	private function servePrinting( string $value, string $type, int $id, string $lang, string $leaf, bool $plain, \Closure $format, bool $require_p = true ): ?string {
		$unit = $this->extractor->unit( $value );
		foreach ( null === $unit ? array() : $this->storedFormsOf( $type, $id, $value, $unit, $format, $require_p ) as $stored ) {
			$slot       = $this->slotOf( $stored, $type, $id, $leaf, $lang );
			$translated = $this->resolver->translateText( $stored, $lang, false, false, $slot, $plain );
			if ( null === $translated && $slot === $leaf && str_contains( $leaf, '.' ) ) {
				$translated = $this->resolver->translateText( $stored, $lang, false, false, str_replace( '.', '_', $leaf ), $plain );
			}
			if ( null !== $translated ) {
				return (string) $format( $translated );
			}
		}
		return null;
	}

	/**
	 * The translation of an editor field that prints as it is stored: its own quotes and dashes curl as the source's
	 * would (leandreclown, 12-2026). A field of an unknown type is an editor's when it prints paragraphs.
	 */
	private static function curled( ?string $served, string $value, ?bool $editor ): ?string {
		return null !== $served && ( $editor ?? false !== stripos( $value, '</p>' ) ) && function_exists( 'wptexturize' ) ? wptexturize( $served ) : $served;
	}

	private function excerptHash( int $id ): string {
		return (string) ( $this->extractor->unit( (string) ( get_post( $id )->post_excerpt ?? '' ) )['hash'] ?? '' );
	}

	/** What formatting never moves: the letters and digits of a text, tags and entities aside («24×7» is 24x7). */
	private static function letters( string $text ): string {
		return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', Hasher::foldHoleText( html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	/**
	 * Flush the residue: one upsert per NEW hash, the stamp grown by union, so the next
	 * request writes nothing. Source surface only — the guard makes that a property.
	 */
	public function flushServed(): void {
		if ( array() === $this->served ) {
			return;
		}
		$by_blog      = $this->served;
		$this->served = array();
		$current      = self::blogId();
		$ms      = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' );
		try {
			foreach ( $by_blog as $blog_id => $entries ) {
				$switched = $ms && $blog_id > 0 && $blog_id !== $current;
				if ( $switched ) {
					switch_to_blog( $blog_id );
				}
				try {
					$this->syncBlog();
					foreach ( $entries as $key => $pairs ) {
						[ $type, $id ] = explode( '|', $key, 2 );
						$id     = (int) $id;
						$global = 'post' !== $type;
						foreach ( $pairs as $hash => $skeleton ) {
							$this->tm->sources()->upsertSource( (string) $hash, $skeleton, $global, Producer::FIELD );
						}
						$hashes = array_values( array_unique( array_merge( $this->stampGet( $type, $id ), array_map( 'strval', array_keys( $pairs ) ) ) ) );
						sort( $hashes );
						$this->stampSet( $type, $id, $hashes );
						$this->forgetObject( $type, $id );
						$this->stampedOnRender( $type, $id );
					}
				} finally {
					if ( $switched ) {
						restore_current_blog();
					}
				}
			}
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Zerø Lingua DynamicFields::flushServed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	/**
	 * A render wrote a post's stamp: membership follows now, not at the next save (PLAN-DEUDA D71). Only when the
	 * stamp CHANGED; AT SOURCE, since the collector's reads would hand back our own translations. Inside
	 * handle()'s and flushServed()'s try guards, so the page always renders.
	 */
	private function stampedOnRender( string $type, int $id ): void {
		if ( 'post' !== $type || $id <= 0 || null === $this->post_stamped ) {
			return;
		}
		$sync = $this->post_stamped;
		$this->context->atSource( static fn() => $sync( $id ) );
	}

	/**
	 * @param mixed $data
	 * @param mixed $post_id
	 * @return mixed
	 */
	public function onPost( $data, $post_id ) {
		return $this->handle( $data, 'post', is_numeric( $post_id ) ? (int) $post_id : 0 );
	}

	/**
	 * @param mixed $data
	 * @param mixed $user_id
	 * @return mixed
	 */
	public function onUser( $data, $user_id ) {
		return $this->handle( $data, 'user', is_numeric( $user_id ) ? (int) $user_id : 0 );
	}

	/**
	 * @param mixed $data
	 * @param mixed $term_id
	 * @param mixed $taxonomy
	 * @return mixed
	 */
	public function onTerm( $data, $term_id, $taxonomy = '' ) {
		return $this->handle( $data, 'term', is_numeric( $term_id ) ? (int) $term_id : 0 );
	}

	/**
	 * @param mixed $data
	 * @return mixed
	 */
	public function onOption( $data ) {
		return $this->handle( $data, 'option', 0 );
	}

	private function forgetObject( string $type, int $id ): void {
		$this->syncBlog();
		$key = $type . '|' . $id;
		unset( $this->stamps[ $key ], $this->collected[ $key ] );
		$this->handled  = array();
		$this->excerpts = array();
	}

	/**
	 * Collect, then translate (non-default). On any failure Etch's original $data is
	 * returned untouched, so a translation error never breaks a render.
	 *
	 * @param mixed $data
	 * @return mixed
	 */
	private function handle( $data, string $type, int $id ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		try {
			$this->syncBlog();
			$is_default = $this->context->isDefault();
			$lang       = $is_default ? '' : $this->context->code();
			$raw_post   = ( 'post' === $type && $id > 0 && function_exists( 'get_post' ) ) ? get_post( $id ) : null;
			$post       = $raw_post instanceof \WP_Post ? $raw_post : null;
			$gen        = $post instanceof \WP_Post && '' === trim( (string) $post->post_excerpt );
			$has_trim   = $gen && function_exists( 'has_filter' ) && false !== has_filter( 'wp_trim_words' );
			$memo_ok    = ( 'option' === $type || $id > 0 ) && ! $has_trim;
			$hkey       = $lang . '|' . $type . '|' . $id;
			$has_filter = ! $is_default && Hooks::has( 'zero_lingua/translatable_field' );
			$ex_len     = ( ! $is_default && $gen ) ? DynamicFieldTree::excerptLength() : 0;
			$post_sig   = $post instanceof \WP_Post ? $post->post_title . "\0" . $post->post_excerpt . "\0" . $post->post_type : '';
			$body_sig   = ( $gen && $post instanceof \WP_Post ) ? hash( 'xxh128', $post->post_content ) : '';
			$handle_sig = $post_sig . "\0" . $body_sig . "\0" . $ex_len . ( $has_filter ? '1' : '0' );
			if ( ! $is_default && $memo_ok && isset( $this->handled[ $hkey ] ) && $this->handled[ $hkey ]['sig'] === $handle_sig && $this->handled[ $hkey ]['in'] === $data ) {
				return $this->handled[ $hkey ]['out'];
			}
			// REGISTRATION DOES NOT DEPEND ON THE LANGUAGE VIEWED: a field only ever seen on
			// a translated page must still be registered (same rule as CodeStrings). Cheap:
			// collect() returns before any write when the stamp is unchanged.
			$has_keys         = self::hasFieldKeys( $data );
			$this->last_stamp = null;
			if ( $this->collect( $data, $type, $id, true, $post, $has_keys ) ) {
				$this->stampedOnRender( $type, $id );
			}
			if ( $is_default ) {
				return $data;
			}
			$skip_ns = ! $has_keys || ( 'post' === $type && $id > 0 && array() === $this->last_stamp && empty( $data['metabox'] ) );
			if ( ! \ZeroLingua\Store\ServingPack::coversChain( $lang, false ) ) {
				// Skip already-primed posts; skip NAMESPACES when there are no public keys or the stamp is empty.
				if ( 'post' === $type && $id > 0 && ! $this->tm->primer()->isPrimed( $id, $lang ) ) {
					$this->tm->primer()->primeForPost( $id, $lang );
				}
				$hashes = $this->servedHashes( $data, $gen, $skip_ns );
				if ( 'post' !== $type && ! empty( $this->last_stamp ) ) {
					$hashes = array_values( array_unique( array_merge( $hashes, $this->last_stamp ) ) );
				}
				if ( array() !== $hashes ) {
					$this->tm->primer()->prime( $hashes, $lang );
				}
			}
			$out = $data;
			foreach ( $skip_ns ? array() : self::NAMESPACES as $ns ) {
				if ( isset( $out[ $ns ] ) && is_array( $out[ $ns ] ) ) {
					$acf_fmt    = 'acf' === $ns ? self::acfFormatter( true ) : null;
					$out[ $ns ] = self::mapStrings(
						$out[ $ns ],
						// The leaf is the slot: a per-field translation leaves the generic one alone.
						// Keep in step with MetaStrings::from(), or the slot row is silently missed.
						// `plain`: Etch escapes plain text itself; HTML ACF wysiwyg (`<`) keeps markup.
						function ( string $s, string $leaf ) use ( $ns, $acf_fmt, $type, $id, $lang ): string {
							$rich = 'acf' === $ns && false !== strpos( $s, '<' );
							$hit  = self::curled( $this->resolver->translateText( $s, $lang, false, false, $this->slotOf( $s, $type, $id, $leaf, $lang ), ! $rich ), $s, $rich ? null : false );
							if ( null === $hit && $rich && null !== $acf_fmt ) {
								$hit = $this->servePrinting( $s, $type, $id, $lang, $leaf, false, $acf_fmt );
							}
							return $hit ?? $s;
						},
						$ns,
						'',
						$has_filter,
						fn( string $s ) => $this->resolver->refuse( $s )   // an opted-out field, as serveValue() does
					);
				}
			}
			$post_slot = 'post' === $type && $id > 0 ? 'post:' . $id : null;
			foreach ( self::DISPLAY_FIELDS as $field ) {
				if ( ! isset( $out[ $field ] ) || ! is_string( $out[ $field ] ) || '' === $out[ $field ] ) {
					continue;
				}
				if ( 'excerpt' === $field && $gen && $post instanceof \WP_Post && '' !== trim( $out['excerpt'] ) ) {
					$derived = $this->deriveExcerpt( $post, $lang, $ex_len );
					if ( '' !== $derived ) {
						$out['excerpt'] = $derived;
					}
					continue;
				}
				$fslot         = null !== $post_slot ? $post_slot . ':' . $field : null;
				$out[ $field ] = $this->resolver->translateText( $out[ $field ], $lang, false, false, $fslot, true ) ?? $out[ $field ];
			}
			// The featured image's title and caption (PLAN-DEUDA D47), which Etch reads raw off the
			// attachment. SERVED ONLY: the rows are the attachment's own site-global ones
			// (Translate\Collector), never this post's, so collect() does not walk `image`.
			if ( isset( $out['image'] ) && is_array( $out['image'] ) ) {
				foreach ( self::IMAGE_TEXTS as $key ) {
					if ( isset( $out['image'][ $key ] ) && is_string( $out['image'][ $key ] ) && '' !== $out['image'][ $key ] ) {
						$out['image'][ $key ] = $this->resolver->translateText( $out['image'][ $key ], $lang, false, false, null, true ) ?? $out['image'][ $key ];
					}
				}
			}
			// Field LABELS, where Etch exposes them: by identity, plain (Etch escapes).
			foreach ( self::LABEL_NAMESPACES as $ns ) {
				if ( isset( $out[ $ns ] ) && is_array( $out[ $ns ] ) ) {
					$out[ $ns ] = $this->mapLabels(
						$out[ $ns ],
						fn( string $label, string $leaf ): string => $this->resolver->translateText( $label, $lang, false, false, $leaf, true ) ?? $label,
						$ns
					);
				}
			}
			if ( $memo_ok ) {
				if ( count( $this->handled ) >= self::MEMO_CAP ) {
					$this->handled = array();
				}
				$this->handled[ $hkey ] = array(
					'in'  => $data,
					'out' => $out,
					'sig' => $handle_sig,
				);
			}
			return $out;
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Zerø Lingua DynamicFields: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			return $data;
		}
	}

	/** @param array<string,mixed> $data */
	private static function hasFieldKeys( array $data ): bool {
		return DynamicFieldTree::hasFieldKeys( $data, self::NAMESPACES );
	}

	/**
	 * Every hash the translated pass of handle() will ask for, primed in one query instead of one per unowned
	 * leaf. Nothing served changes (prime() stores what queryRow() would answer).
	 *
	 * @param array<string,mixed> $data
	 * @return string[]
	 */
	private function servedHashes( array $data, bool $skip_excerpt = false, bool $skip_namespaces = false ): array {
		$hashes = array();
		$add    = function ( mixed $value ) use ( &$hashes ): void {
			$unit = is_string( $value ) && '' !== $value ? $this->extractor->unit( $value ) : null;
			if ( $unit ) {
				$hashes[ $unit['hash'] ] = true;
			}
		};
		if ( ! $skip_namespaces ) {
			foreach ( self::NAMESPACES as $ns ) {
				if ( isset( $data[ $ns ] ) && is_array( $data[ $ns ] ) ) {
					DynamicFieldTree::eachString( $data[ $ns ], $ns, $add );
				}
			}
		}
		foreach ( self::DISPLAY_FIELDS as $field ) {
			if ( ! ( $skip_excerpt && 'excerpt' === $field ) && isset( $data[ $field ] ) ) {
				$add( $data[ $field ] );
			}
		}
		if ( isset( $data['image'] ) && is_array( $data['image'] ) ) {
			foreach ( self::IMAGE_TEXTS as $key ) {
				if ( isset( $data['image'][ $key ] ) ) {
					$add( $data['image'][ $key ] );
				}
			}
		}
		foreach ( self::LABEL_NAMESPACES as $ns ) {
			if ( isset( $data[ $ns ] ) && is_array( $data[ $ns ] ) ) {
				DynamicFieldTree::eachLabel( $data[ $ns ], $add );
			}
		}
		return array_map( 'strval', array_keys( $hashes ) );
	}

	/**
	 * Register the object's field strings as TM sources and stamp their hash set; no writes when nothing changed.
	 * Display fields come from displayUnits() on both paths.
	 *
	 * @param array<string,mixed> $data
	 * @param bool                $render Etch's array of a render (the fingerprint applies).
	 * @return bool Whether the stamp was written (it differed from the stored one).
	 */
	private function collect( array $data, string $type, int $id, bool $render = false, ?\WP_Post $post = null, ?bool $has_keys = null ): bool {
		$this->syncBlog();
		if ( 'option' !== $type && $id <= 0 ) {
			return false;
		}
		if ( null === $post && 'post' === $type && $id > 0 && function_exists( 'get_post' ) ) {
			$raw_post = get_post( $id );
			$post     = $raw_post instanceof \WP_Post ? $raw_post : null;
		}
		$ckey     = $type . '|' . $id;
		$post_sig = $post instanceof \WP_Post ? $post->post_title . "\0" . $post->post_excerpt . "\0" . $post->post_type : '';
		if ( $render && isset( $this->collected[ $ckey ] ) && $this->collected[ $ckey ]['sig'] === $post_sig && $this->collected[ $ckey ]['in'] === $data ) {
			$this->last_stamp = $this->collected[ $ckey ]['stamp'];
			return false;
		}
		$raw_data = $data;
		// Meta Box types that hold no text of the object's are owned by neither door.
		// Removed here, where both arrays pass, on the collect side only. The residue
		// decides the same at the door (serveValue()'s `$text`, Bricks\FieldValues).
		if ( $has_keys ?? self::hasFieldKeys( $data ) ) {
			$data = FieldSources::textOnlyFields( $data, $type, $id );
		}
		$print = null;
		$had   = '';
		$stamp = null;
		if ( $render && $post instanceof \WP_Post ) {
			$stamp   = $this->stampGet( $type, $id );
			$print   = $this->fingerprint( $data, $post, $stamp );
			$raw_had = get_post_meta( $id, self::PRINT_META, true );
			$had     = is_scalar( $raw_had ) ? (string) $raw_had : '';
			if ( $had === $print ) {
				$this->last_stamp = $stamp;
				$this->rememberCollected( $ckey, $raw_data, $stamp, $post_sig );
				return false;
			}
		}
		$pairs = $this->fieldPairs( $data );   // hash => skeleton
		$bits  = array_fill_keys( array_keys( $pairs ), Producer::FIELD );   // hash => producer bits the row is written with

		if ( $post instanceof \WP_Post ) {
			foreach ( $this->displayUnits( $post ) as $hash => $unit ) {
				$pairs[ $hash ] = $unit['skeleton'];
				$bits[ $hash ]  = ( $bits[ $hash ] ?? 0 ) | $unit['producer'];
			}
		}

		// Labels go on their own stamp as site-global rows: stamped on the object, the
		// object would OWN them.
		$labels = array();
		foreach ( self::LABEL_NAMESPACES as $ns ) {
			if ( isset( $data[ $ns ] ) && is_array( $data[ $ns ] ) ) {
				$this->mapLabels(
					$data[ $ns ],
					function ( string $label, string $leaf ) use ( &$labels ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
						$unit = $this->extractor->unit( $label );
						if ( $unit ) {
							$labels[ (string) $unit['hash'] ] = (string) $unit['skeleton'];
						}
						return $label;
					},
					$ns
				);
			}
		}
		if ( array() !== $labels ) {
			$this->collectLabels( $labels );
		}

		$hashes = array_keys( $pairs );
		sort( $hashes );
		$this->last_stamp = $hashes;
		$existing         = $stamp ?? $this->stampGet( $type, $id );
		sort( $existing );
		if ( $hashes === $existing ) {
			if ( null !== $print ) {
				$this->printSet( $id, $had, $print );   // the first render that finds none
			}
			if ( $render ) {
				$this->rememberCollected( $ckey, $raw_data, $hashes, $post_sig );
			}
			return false;   // unchanged → no other writes
		}

		// `post` fields belong to the post via membership (MembershipCollector unions
		// this HASHES_META stamp). user / term / option fields have no owning post, so
		// they are site-global, or they would look like tombstones. See L26343.
		$global  = 'post' !== $type;
		$sources = $this->tm->sources();
		$primed  = array() !== $existing ? $sources->primeSourceRows( array_map( 'strval', array_keys( $pairs ) ) ) : array();
		foreach ( $pairs as $hash => $skeleton ) {
			$bit = $bits[ $hash ] ?? Producer::FIELD;
			if ( array() === $primed || ! $sources->sourceRowHolds( (string) $hash, $skeleton, $global, $bit ) ) {
				$sources->upsertSource( (string) $hash, $skeleton, $global, $bit );
			}
		}
		if ( array() !== $primed ) {
			$sources->unprimeSourceRows( $primed );
		}
		$this->stampSet( $type, $id, $hashes );
		if ( null !== $print && $post instanceof \WP_Post ) {
			$this->printSet( $id, $had, $this->fingerprint( $data, $post, $hashes ) );
		}
		if ( $render ) {
			$this->rememberCollected( $ckey, $raw_data, $hashes, $post_sig );
		}
		return true;
	}

	/**
	 * @param array<string,mixed> $raw_data
	 * @param string[]|null       $stamp
	 */
	private function rememberCollected( string $key, array $raw_data, ?array $stamp, string $sig ): void {
		if ( count( $this->collected ) >= self::MEMO_CAP ) {
			$this->collected = array();
		}
		$this->collected[ $key ] = array(
			'in'    => $raw_data,
			'stamp' => $stamp,
			'sig'   => $sig,
		);
	}

	/**
	 * What a post's stamp is a function of: its field namespaces as Etch handed them (but
	 * the `_` keys, which collection skips and among which the fingerprint itself arrives),
	 * the stored title, excerpt and content displayUnits() reads, the stamp itself, so any
	 * writer of the stamp invalidates it, and the site's configuration().
	 *
	 * @param array<string,mixed> $data
	 * @param string[]            $stamp
	 */
	private function fingerprint( array $data, \WP_Post $post, array $stamp ): string {
		$in = array();
		foreach ( self::FINGERPRINT_NAMESPACES as $ns ) {
			$bucket = $data[ $ns ] ?? null;
			if ( ! is_array( $bucket ) ) {
				$in[ $ns ] = null;
				continue;
			}
			$filtered = array();
			foreach ( $bucket as $k => $v ) {
				if ( ! is_string( $k ) || ! str_starts_with( $k, '_' ) ) {
					$filtered[ $k ] = $v;
				}
			}
			$in[ $ns ] = $filtered;
		}
		sort( $stamp );
		return md5( serialize( array( $in, $post->post_title, $post->post_excerpt, $post->post_type, $stamp, self::configuration() ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hashed, never stored or read back
	}

	/**
	 * The decisions displayUnits() takes through filters $data does not carry (an admin-label
	 * title, a type's excerpt support and visibility, excerpt_length, get_the_excerpt): they
	 * change with the code, so with our served-output version, the theme, the active plugins or
	 * the fields never translated (L26612). A filter edited by hand in a theme that stays active
	 * is not seen: the post's stamp is put right by its next save, or by `wp zero-lingua recollect`.
	 */
	private static function configuration(): string {
		$bid = self::blogId();
		return self::$configuration[ $bid ] ??= md5( (string) wp_json_encode( array( get_option( Persisted::OUTPUT_VERSION ), get_option( 'stylesheet' ), get_option( 'template' ), get_option( 'active_plugins' ) ) + array_filter( array( 4 => SiteOptions::neverFields() ) ) ) );
	}

	/** One write: an insert where the render found none, an update where it found another. */
	private function printSet( int $id, string $had, string $print ): void {
		'' === $had ? add_post_meta( $id, self::PRINT_META, $print ) : update_post_meta( $id, self::PRINT_META, $print );
	}

	/**
	 * The field strings an Etch-shaped array holds, hash => skeleton: every namespace through mapStrings()' skips
	 * — the `_` keys, ETCH_META — and its opt-out filter when somebody listens on it.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,string>
	 */
	private function fieldPairs( array $data ): array {
		$pairs = array();
		// With nobody listening on the filter, the cheaper read-only walk (eachString()),
		// which offers the same leaves: this runs for every loop item of every render.
		if ( ! Hooks::has( 'zero_lingua/translatable_field' ) ) {
			$add = function ( string $s ) use ( &$pairs ): void {
				$unit = $this->extractor->unit( $s );
				if ( $unit ) {
					$pairs[ (string) $unit['hash'] ] = (string) $unit['skeleton'];
				}
			};
			foreach ( self::NAMESPACES as $ns ) {
				if ( isset( $data[ $ns ] ) && is_array( $data[ $ns ] ) ) {
					DynamicFieldTree::eachString( $data[ $ns ], $ns, $add );
				}
			}
			return $pairs;
		}
		foreach ( self::NAMESPACES as $ns ) {
			if ( ! isset( $data[ $ns ] ) || ! is_array( $data[ $ns ] ) ) {
				continue;
			}
			self::mapStrings(
				$data[ $ns ],
				// Leaf ignored: collection is per hash; a slot never creates a source row.
				function ( string $s, string $leaf ) use ( &$pairs ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
					$unit = $this->extractor->unit( $s );
					if ( $unit ) {
						$pairs[ (string) $unit['hash'] ] = (string) $unit['skeleton'];
					}
					return $s;
				},
				$ns
			);
		}
		return $pairs;
	}

	/**
	 * The display fields a post owns (`title`, manual `excerpt`), derived from STORAGE: one definition for the
	 * render and the save (D69).
	 *
	 * @return array<string,array{skeleton:string,producer:int}> hash => unit
	 */
	public function displayUnits( \WP_Post $post ): array {
		if ( 'attachment' === $post->post_type ) {
			return array();
		}
		$values = array();
		if ( ! AdminLabels::titleIsAdminLabel( $post ) ) {
			$values[] = array( (string) $post->post_title, Producer::POST );
		}
		if ( ClassicContent::excerptIsContent( $post ) && '' !== trim( (string) $post->post_excerpt ) ) {
			$values[] = array( (string) $post->post_excerpt, Producer::POST );
		}
		$units = array();
		foreach ( $values as list( $value, $producer ) ) {
			$unit = '' !== $value ? $this->extractor->unit( $value ) : null;
			if ( $unit ) {
				$units[ (string) $unit['hash'] ] = array(
					'skeleton' => (string) $unit['skeleton'],
					'producer' => ( $units[ (string) $unit['hash'] ]['producer'] ?? 0 ) | $producer,
				);
			}
		}
		return $units;
	}

	private function deriveExcerpt( \WP_Post $post, string $lang, int $length ): string {
		$has_trim   = function_exists( 'has_filter' ) && false !== has_filter( 'wp_trim_words' );
		$body_hash  = hash( 'xxh128', $post->post_content );
		$memo       = $lang . '|' . $post->ID . '|' . $post->post_type . '|' . $length . '|' . $body_hash;
		$trimmed    = ! $has_trim && isset( $this->excerpts[ $memo ] ) ? $this->excerpts[ $memo ] : null;
		$persistent = null === $trimmed && ! $has_trim && function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
		$ckey       = '';
		if ( $persistent ) {
			if ( ! isset( $this->excerpt_salts[ $lang ] ) ) {
				$gen                          = get_option( Persisted::SEAM_GEN, '' );
				$this->excerpt_salts[ $lang ] = substr( hash( 'xxh128', (string) wp_json_encode( array( is_scalar( $gen ) ? (string) $gen : '', self::configuration(), SiteOptions::coreBlocks(), $lang, Registry::fallbacksFor( $lang ) ) ) ), 0, 16 );
			}
			$ckey   = $this->excerpt_salts[ $lang ] . ':' . $post->ID . ':' . $post->post_type . ':' . $length . ':' . $body_hash;
			$found  = false;
			$cached = wp_cache_get( $ckey, self::EXCERPT_CACHE_GROUP, false, $found );
			if ( $found && is_array( $cached ) && isset( $cached[0] ) && is_string( $cached[0] ) ) {
				$trimmed = $cached[0];
			}
		}
		if ( null === $trimmed ) {
			$trimmed = DynamicFieldTree::deriveExcerptTrimmed( $this->resolver, $post, $lang, $length );
			if ( $persistent ) {
				wp_cache_set( $ckey, array( $trimmed ), self::EXCERPT_CACHE_GROUP, DAY_IN_SECONDS );
			}
		}
		if ( ! $has_trim ) {
			$this->excerpts[ $memo ] = $trimmed;
		}
		if ( '' === $trimmed ) {
			return '';
		}
		$filtered = apply_filters( 'get_the_excerpt', $trimmed, $post );
		return is_string( $filtered ) ? $filtered : $trimmed;
	}

	public static function generatedExcerpt( \WP_Post $post ): string {
		return DynamicFieldTree::generatedExcerpt( $post );
	}

	/** @return string[] */
	private function stampGet( string $type, int $id ): array {
		$value = match ( $type ) {
			'post'   => get_post_meta( $id, self::HASHES_META, true ),
			'user'   => get_user_meta( $id, self::HASHES_META, true ),
			'term'   => get_term_meta( $id, self::HASHES_META, true ),
			'option' => $this->optionStamp(),
			default  => array(),
		};
		return is_array( $value ) ? array_map( 'strval', $value ) : array();
	}

	/**
	 * The options pages' stamp, SEEDED where it is read: a missing row gets an empty, autoloaded one so later
	 * reads are free. A row with hashes is not autoloaded: a translated page has it in its serving pack.
	 *
	 * @return mixed
	 */
	private function optionStamp() {
		$pack = $this->context->translating() ? \ZeroLingua\Store\ServingPack::forLang( $this->context->code(), false ) : null;
		if ( null !== $pack ) {
			return $pack['f'];
		}
		$value = get_option( self::HASHES_OPTION, null );
		if ( null === $value ) {
			add_option( self::HASHES_OPTION, array(), '', true );
			return array();
		}
		return $value;
	}

	/** @param string[] $hashes */
	private function stampSet( string $type, int $id, array $hashes ): void {
		switch ( $type ) {
			case 'post':
				empty( $hashes ) ? delete_post_meta( $id, self::HASHES_META ) : update_post_meta( $id, self::HASHES_META, $hashes );
				break;
			case 'user':
				update_user_meta( $id, self::HASHES_META, $hashes );
				break;
			case 'term':
				update_term_meta( $id, self::HASHES_META, $hashes );
				break;
			case 'option':
				update_option( self::HASHES_OPTION, $hashes, false );
				\ZeroLingua\Store\ServingPack::bump();
				break;
		}
	}

	/** Option caching the collected field-LABEL hashes (site-global, one stamp). */
	private const LABELS_OPTION = Persisted::FIELD_LABEL_HASHES;

	/**
	 * @param array<string|int,mixed> $arr
	 * @return array<string|int,mixed>
	 */
	private function mapLabels( array $arr, callable $fn, string $ns, string $path = '' ): array {
		return DynamicFieldTree::mapLabels( $arr, $fn, $ns, $path );
	}

	/**
	 * Register field labels as SITE-GLOBAL rows under one option stamp, written only when
	 * a new label appears.
	 *
	 * @param array<string,string> $labels hash => skeleton
	 */
	private function collectLabels( array $labels ): void {
		$known = get_option( self::LABELS_OPTION );
		$known = is_array( $known ) ? array_map( 'strval', $known ) : array();
		$new   = array_diff( array_keys( $labels ), $known );
		if ( array() === $new ) {
			return;
		}
		foreach ( $new as $hash ) {
			$this->tm->sources()->upsertSource( (string) $hash, $labels[ $hash ], true, Producer::FIELD );
		}
		$all = array_values( array_unique( array_merge( $known, array_map( 'strval', $new ) ) ) );
		sort( $all );
		update_option( self::LABELS_OPTION, $all, false );
	}

	/**
	 * @param array<string|int,mixed> $arr
	 * @param bool|null               $ask
	 * @param \Closure|null           $refuse
	 * @return array<string|int,mixed>
	 */
	public static function mapStrings( array $arr, callable $fn, string $ns, string $path = '', ?bool $ask = null, ?\Closure $refuse = null ): array {
		return DynamicFieldTree::mapStrings( $arr, $fn, $ns, $path, $ask, $refuse );
	}
}
