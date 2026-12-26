<?php
/**
 * WP render adapter: runs the Resolver on each claimed block at render_block_data, so the
 * builders render translated HTML server-side while Etch's dynamic data still resolves
 * (Etch's text is in `attrs`, core's in `innerContent`). Also primes the TM once per request.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Render;

use ZeroLingua\Blocks\BlockFormats;
use ZeroLingua\Bricks\RestUrl;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Context;
use ZeroLingua\Seam\SweepRequest;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Elision;
use ZeroLingua\Translate\MembershipCollector;
use ZeroLingua\Translate\NoTranslate;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Translate\Status;

final class RenderAdapter {

	/** @var array<string,true>|null MembershipCollector::postTypes(), flipped, once per request. */
	private ?array $types = null;

	/**
	 * The posts each query of this render found — the main one at `wp`, then each
	 * `the_posts` — not yet read for their featured images (thumbnailWave()).
	 *
	 * @var array<int,int[]>
	 */
	private array $waves = array();

	/** @var array<int,int> featured image id => the batch of its query it was found in (thumbnailWave()) */
	private array $thumb_batch = array();

	/** @var array<int,int[]> batch => its featured image ids, until one of them is asked for */
	private array $thumb_batches = array();

	/**
	 * The registry of each post body being served — one per `the_content`, generated
	 * excerpt, synced pattern or Etch raw-html block in progress, innermost last
	 * (enterBody(), enterExcerpt(), enterPattern(), enterRawHtml()). Empty outside every
	 * body: a template's own blocks.
	 *
	 * @var BlockFormats[]
	 */
	private array $bodies = array();

	/**
	 * Beside each entry of $bodies, the synced pattern that opened it — its `ref` — or 0
	 * for a `the_content` or an excerpt, or RAW_HTML for an Etch raw-html block: a
	 * pattern's render and a raw-html's close their own entry and nothing else
	 * (leavePattern(), leaveRawHtml()).
	 *
	 * @var int[]
	 */
	private array $openers = array();

	/** @var array<string,int> Template-part slug => DB post ID seen in expectPosts(). */
	private array $part_ids = array();

	/** @var array<string,int> Block-template slug => DB post ID seen in expectPosts(). */
	private array $tpl_ids = array();

	/** @var array<int,array{0:int,1:int,2:array<string,int>}> Active [opener, post_id, occ] stack for `post:<id>:<n>` slots. */
	private array $slot_posts = array();

	/** @var array<int,list<string>> Editor-only per-block slot stack for `data-zl-slot` stamping (0 B for visitors). */
	private array $block_slots = array();

	/** Nesting depth inside `core/post-template` loops while stamping editor slots (L27731). */
	private int $query_depth = 0;

	/** The opener an Etch raw-html block's render leaves beside its entry (enterRawHtml()). */
	private const RAW_HTML = -1;

	/**
	 * The content of each post Etch built its dynamic data for on this render — a loop's items, the page's own
	 * `this` — keyed by its bytes, to the post's id and the wave it was noted in (noteEtchPost()).
	 *
	 * @var array<string|int,array{0:int,1:int}>
	 */
	private array $etch_bodies = array();

	/**
	 * Bodies noted per wave whose images are not loaded yet (content => post id), keyed by
	 * did_filter( 'render_block_data' ): Etch builds all of a loop's items before its first
	 * card renders, so a wave is one loop's items. Its first printed body loads them all
	 * (primeWave()). This request only.
	 *
	 * @var array<int,array<string|int,int>>
	 */
	private array $etch_waves = array();

	/**
	 * The literal of the Etch raw-html block whose render is under way, when a `translate="no"` subtree marked it
	 * (Resolver::SERVED_BY_PARENT, NoTranslate::markInside()); null otherwise.
	 */
	private ?string $marked_literal = null;

	/** How many Etch raw-html blocks are rendering, one inside another (translateBlock(), leaveRawHtml()). */
	private int $raw_depth = 0;

	/**
	 * THE BLOCKS A MARKED RAW-HTML'S LITERAL TYPES, one entry per such raw-html, innermost last: its depth, and
	 * the top-level blocks Etch is about to parse out of the literal (printedInBranch()).
	 *
	 * @var array<int,array{depth:int,queue:array<int,array<string,mixed>>}>
	 */
	private array $literals = array();

	/**
	 * AN ETCH EXPRESSION THAT CAN PRINT A POST'S BODY: a path into data — `{item.content}`,
	 * `{this.content}`, `{props.body}`, `{item["content"]}` — read where printedInBranch() cannot
	 * tell a body from typed blocks (a site that does not split bodies). Not any `{`: a
	 * `<style>` rule beside the typed blocks (`.legal a{color:red}`) prints no body.
	 */
	private const PRINTS_DATA = '/\{\s*[A-Za-z_$][\w$]*\s*(?:\.\s*[A-Za-z_$]|\[)/';

	/** The most featured images one batch loads: the memory's own cap on a batch (TranslationMemory::PRIME_CAP). */
	private const THUMB_BATCH = 100;

	/**
	 * Not-autoloaded options a translated render reads, primed in ONE query at `wp` (and in onRest()); each owner
	 * still reads its own, now a cache hit. Only on a translated render: not autoloaded so other pages do not pay.
	 */
	private const RENDER_OPTIONS = array(
		Persisted::SLOT_HASHES,
		Persisted::LINK_HASHES,
		Persisted::MEDIA_HASHES,
		Persisted::OPTION_FIELD_HASHES,
		Persisted::ROUTES_GEN,
		Persisted::TERM_ROUTES_GEN,
		Persisted::CLAIM_SHAPE,
		Persisted::RECOLLECT_STEP,
	);

	/** WooCommerce's templates that print products it loaded WITHOUT a query, and the argument that hands them over — see expectProducts(). */
	private const PRODUCT_LISTS = array(
		'single-product/related.php'  => 'related_products',
		'single-product/up-sells.php' => 'upsells',
		'cart/cross-sells.php'        => 'cross_sells',
	);

	/**
	 * @param Status|\Closure():Status        $status
	 * @param PrimeList|\Closure():PrimeList|null $list
	 */
	public function __construct(
		private readonly Resolver $resolver,
		private readonly Context $context,
		private readonly Status|\Closure $status,
		private readonly TranslationMemory $tm,
		// The page's prime list (PrimeList): what its last render looked up alone, primed
		// in one read. Null where a caller builds the adapter without it (unit tests),
		// which then renders without a list.
		private PrimeList|\Closure|null $list = null
	) {}

	private function primeList(): ?PrimeList {
		if ( $this->list instanceof \Closure ) {
			$this->list = ( $this->list )();
		}
		return $this->list;
	}

	public function register(): void {
		// Decide at `wp` (once the language is known) whether this request needs
		// translation at all. Default-language pages then never register the
		// per-block render filter, so they pay zero per-block overhead.
		add_action( 'wp', array( $this, 'onWp' ) );
		// …and REST, which never fires `wp`: Bricks' AJAX answers (onRest()).
		add_filter( 'rest_pre_dispatch', array( $this, 'onRest' ), 10, 3 );
	}

	/**
	 * `rest_pre_dispatch`: a translated Bricks AJAX answer gets what `wp` gives a page — the render options in one
	 * read and its loop's posts announced (REST never fires `wp`).
	 *
	 * @param mixed $result  What an earlier filter answered instead of dispatching; untouched.
	 * @param mixed $server  The REST server (unused).
	 * @param mixed $request The request being dispatched.
	 * @return mixed
	 */
	public function onRest( $result, $server = null, $request = null ) {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) || ! RestUrl::isBricks( (string) $request->get_route() ) || ! $this->context->translating() ) {
			return $result;
		}
		if ( function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( self::RENDER_OPTIONS );
		}
		add_filter( 'the_posts', array( $this, 'expectPosts' ), 10, 1 );
		return $result;
	}

	/**
	 * On a localized request: batch-prime the page (one query, singular OR archive)
	 * and arm the per-block swap. Default-language / admin requests return
	 * immediately and the render_block_data filter is never added.
	 */
	public function onWp(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview check.
		if ( ! $this->context->translating() || isset( $_GET['elementor-preview'] ) ) {
			return;
		}

		$lang   = $this->context->code();
		$packed = \ZeroLingua\Store\ServingPack::coversChain( $lang );
		// The page's prime list rides in the same one query: its two option rows (none on
		// a persistent object cache), read back by PrimeList::prime() below as cache hits.
		// When the OPcache serving pack covers $lang, gates, routes and translations are already in RAM.
		if ( ! $packed ) {
			$plist     = $this->primeList();
			$list_rows = null === $plist ? array() : $plist->open( $lang );
			if ( function_exists( 'wp_prime_option_caches' ) ) {
				// …and this locale's copy of core's per-block CSS cache (Frontend\BlockStylesByLocale),
				// which core asks for later in the same request.
				wp_prime_option_caches( array_merge( self::RENDER_OPTIONS, $list_rows, array( \ZeroLingua\Frontend\BlockStylesByLocale::optionFor( (string) get_locale() ) ) ) );
			}
		}

		if ( is_singular() ) {
			$post_id = get_queried_object_id();
			if ( $post_id ) {
				// The components its content pulls in, announced first so their strings ride
				// the post's own read below; with the pack too, which holds no post nor its props.
				$this->announceRefs( array( (string) ( get_post( $post_id )?->post_content ?? '' ) ) );
				// One LEFT JOIN; only if membership is unbuilt (pre-backfill) do we
				// fall back to parsing the post to build the prime list.
				if ( 0 === $this->tm->primer()->primeForPost( $post_id, $lang ) ) {
					$status = $this->status instanceof \Closure ? ( $this->status )() : $this->status;
					$this->tm->primer()->prime( $status->postHashes( $post_id ), $lang );
				}
			}
		} else {
			// Archives (blog index, category/tag/CPT/date/author/search) render a whole
			// loop, and each item's dynamic data primes itself — one query per item.
			// Prime the loop as a SET first so those all become memo hits. No
			// postHashes() fallback here: that is one block-parse per item, and the
			// membership backfill makes it moot.
			$this->tm->primer()->primeForPosts( self::queriedPostIds(), $lang );
		}
		// The main query's posts, for their featured images (thumbnailWave()).
		$this->waves[] = self::queriedPostIds();
		// …and what the page's last render asked that no post owns, in one read AFTER the
		// posts' primes, so a key a post answers is not the list's (TranslationMemory::primeListed()).
		if ( ! $packed ) {
			$this->primeList()?->prime( $lang );
		}

		// Every query that runs from here on — the block template WordPress resolves at
		// `template_include`, each Etch loop — announces its posts, and the first prime
		// or cold miss after it takes them all in one IN() (TranslationMemory::expectPosts()).
		add_filter( 'the_posts', array( $this, 'expectPosts' ), 10, 1 );
		// …and the products WooCommerce lists without one (related, upsells, cross-sells).
		add_action( 'woocommerce_before_template_part', array( $this, 'expectProducts' ), 10, 4 );

		// A core/image is asked for its attachment at render_block_data, image by image
		// (primeImages()) — only where the Gutenberg format claims it, everywhere or in a
		// plain post body (BlockFormats::forBody()).
		if ( $this->resolver->handles( 'core/image' ) || $this->resolver->formats()->splitsBodies() ) {
			add_filter( 'the_content', array( $this, 'primeImages' ), 8, 1 );
			add_filter( 'template_include', array( $this, 'primeTemplateImages' ), 10, 1 );
		}

		add_filter( 'template_include', array( $this, 'enterTemplate' ), 10, 1 );
		$this->arm();
	}

	/**
	 * `template_include`: push the resolved DB block-template post onto $slot_posts so
	 * literal blocks living directly in `wp_template` (e.g. an Etch header/footer) get
	 * `post:<tpl_id>:<n>` slots alongside template-parts and patterns.
	 *
	 * @param mixed $template
	 * @return mixed
	 */
	public function enterTemplate( $template ) {
		global $_wp_current_template_id;
		if ( array() === $this->slot_posts && is_string( $_wp_current_template_id ) && '' !== $_wp_current_template_id ) {
			$pos  = strpos( $_wp_current_template_id, '//' );
			$slug = false !== $pos ? substr( $_wp_current_template_id, $pos + 2 ) : $_wp_current_template_id;
			$tid  = $this->tpl_ids[ $slug ] ?? 0;
			if ( $tid > 0 ) {
				$this->slot_posts[] = array( -4, $tid, array() );
			}
		}
		return $template;
	}

	/**
	 * `the_content` at 8, before do_blocks(): load the attachments of the body's core/image
	 * blocks in one call, since GutenbergFormat::mediaSpan() asks each image at
	 * render_block_data, before core's own prime at 12. Nothing served changes. Returns
	 * the content untouched.
	 *
	 * @param mixed $content
	 * @return mixed
	 */
	public function primeImages( $content ) {
		if ( is_string( $content ) && $this->context->translating() ) {
			self::primeAttachments( $content );
		}
		return $content;
	}

	/**
	 * `template_include`: the same, for a BLOCK template's own core/image blocks, which
	 * never pass through `the_content` — do_blocks() renders the template directly, from
	 * the markup core resolved just before this filter (locate_block_template()).
	 *
	 * @param mixed $template
	 * @return mixed
	 */
	public function primeTemplateImages( $template ) {
		global $_wp_current_template_content;
		if ( is_string( $_wp_current_template_content ) && $this->context->translating() ) {
			self::primeAttachments( $_wp_current_template_content );
		}
		return $template;
	}

	/** The attachments the core/image blocks of these markups show, loaded with their meta in one call. */
	private static function primeAttachments( string ...$markups ): void {
		$ids = array();
		foreach ( $markups as $markup ) {
			if ( str_contains( $markup, 'wp-image-' ) || str_contains( $markup, 'wp:image' ) || str_contains( $markup, 'wp:cover' ) || str_contains( $markup, 'wp:media-text' ) ) {
				preg_match_all( '/<!--\s+wp:(?:image|cover|media-text)\s+\{[^}]*?"(?:mediaId|id)":(\d+)|\bwp-image-(\d+)\b/', $markup, $m );
				array_push( $ids, ...$m[1], ...$m[2] );
			}
		}
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() !== $ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, true );
		}
	}

	/**
	 * `the_posts`: note the posts a query found as posts this render may print; changes and queries nothing. Only
	 * MembershipCollector::postTypes(): core's own queries (`wp_global_styles`) own no string.
	 *
	 * @param mixed $posts
	 * @return mixed
	 */
	public function expectPosts( $posts ) {
		if ( ! is_array( $posts ) || array() === $posts || ! $this->context->translating() ) {
			return $posts;
		}
		$this->types ??= array_fill_keys( MembershipCollector::postTypes(), true );
		$ids           = array();
		$markups       = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post && isset( $this->types[ $post->post_type ] ) ) {
				$ids[] = (int) $post->ID;
				// A block template or part is RENDERED, whole: the header's and the footer's
				// components are in it, and join its read (announceRefs()).
				if ( 'wp_template' === $post->post_type || 'wp_template_part' === $post->post_type ) {
					$markups[] = (string) $post->post_content;
					$slug      = (string) $post->post_name;
					if ( '' !== $slug ) {
						if ( 'wp_template_part' === $post->post_type ) {
							$this->part_ids[ $slug ] = (int) $post->ID;
						} else {
							$this->tpl_ids[ $slug ] = (int) $post->ID;
						}
					}
				}
			}
		}
		if ( array() === $ids ) {
			return $posts;
		}
		$this->tm->primer()->expectPosts( $ids );
		if ( array() !== $markups ) {
			$this->announceRefs( $markups );
		}
		$this->waves[] = $ids; // …and their featured images (thumbnailWave())
		return $posts;
	}

	/**
	 * The featured images of the query whose post shows $attachment_id, handed out once to the first alt read
	 * (Frontend\MediaAlt) so the whole query's alts come in one go (Etch reads every item's image).
	 *
	 * @return int[] attachment ids, $attachment_id among them — or none: it is no queried
	 *               post's featured image, or its batch was handed out already
	 */
	public function thumbnailWave( int $attachment_id ): array {
		foreach ( $this->waves as $wave ) {
			foreach ( array_chunk( $wave, self::THUMB_BATCH ) as $chunk ) {
				$batch  = count( $this->thumb_batches );
				$thumbs = array();
				foreach ( wp_cache_get_multiple( $chunk, 'post_meta' ) as $meta ) {
					$thumb = is_array( $meta ) ? (int) ( $meta['_thumbnail_id'][0] ?? 0 ) : 0;
					if ( $thumb > 0 && ! isset( $this->thumb_batch[ $thumb ] ) ) {
						$this->thumb_batch[ $thumb ] = $batch;
						$thumbs[]                    = $thumb;
					}
				}
				$this->thumb_batches[ $batch ] = $thumbs;
			}
		}
		$this->waves = array();
		$batch       = $this->thumb_batch[ $attachment_id ] ?? null;
		if ( null === $batch ) {
			return array();
		}
		$thumbs                        = $this->thumb_batches[ $batch ];
		$this->thumb_batches[ $batch ] = array(); // handed out: the next of its images asks nothing
		return $thumbs;
	}

	/**
	 * The components this markup pulls in (Resolver::postRefsIn()), announced and loaded in core's one call, since
	 * each distinct component would otherwise cost its own reads and the prime list never learns them (L18878).
	 *
	 * @param string[] $markups
	 */
	private function announceRefs( array $markups ): void {
		$seen = array();
		while ( array() !== $markups ) {
			$refs = array();
			foreach ( $markups as $markup ) {
				foreach ( $this->resolver->postRefsIn( $markup ) as $ref ) {
					if ( ! isset( $seen[ $ref ] ) ) {
						$seen[ $ref ] = true;
						$refs[]       = $ref;
					}
				}
			}
			if ( array() === $refs ) {
				return;
			}
			$this->tm->primer()->expectPosts( $refs );
			if ( function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $refs, false, true );
			}
			$markups = array();
			foreach ( $refs as $ref ) {
				$cached = wp_cache_get( $ref, 'posts' );
				if ( is_object( $cached ) && isset( $cached->post_content ) ) {
					$markups[] = (string) $cached->post_content;
				}
			}
		}
	}

	/**
	 * `woocommerce_before_template_part`: the products a related / upsells / cross-sells
	 * template will print, announced like expectPosts() (Woo loads them without WP_Query and
	 * shuffles related ids, so no prime list holds them). Changes and queries nothing.
	 *
	 * @param mixed $template_name
	 * @param mixed $template_path
	 * @param mixed $located
	 * @param mixed $args
	 */
	public function expectProducts( $template_name, $template_path = '', $located = '', $args = array() ): void {
		$key = is_string( $template_name ) ? ( self::PRODUCT_LISTS[ $template_name ] ?? null ) : null;
		if ( null === $key || ! is_array( $args ) || ! is_array( $args[ $key ] ?? null ) || ! $this->context->translating() ) {
			return;
		}
		$this->types ??= array_fill_keys( MembershipCollector::postTypes(), true );
		$ids           = array();
		foreach ( $args[ $key ] as $product ) {
			$id = is_object( $product ) && method_exists( $product, 'get_id' ) ? (int) $product->get_id() : 0;
			if ( $id > 0 && isset( $this->types[ (string) get_post_type( $id ) ] ) ) {
				$ids[] = $id;
			}
		}
		$this->tm->primer()->expectPosts( $ids );
	}

	/**
	 * Arm the per-block swap. Reached from onWp(), so a default-language page pays nothing; an explicit language
	 * switch arms it itself, since `wp` never fires in wp-admin, ajax, cron or WP-CLI. Idempotent.
	 */
	public function arm(): void {
		add_filter( 'render_block_data', array( $this, 'translate' ), 10, 1 );
		add_filter( 'render_block', array( $this, 'barSlotAttr' ), 10, 3 );
		add_filter( 'the_content', array( $this, 'enterBody' ), 8, 1 );
		add_filter( 'the_content', array( $this, 'leaveBody' ), 10, 1 );
		add_filter( 'get_the_excerpt', array( $this, 'enterExcerpt' ), 9, 2 );
		add_filter( 'get_the_excerpt', array( $this, 'leaveBody' ), 11, 1 );
		add_filter( 'render_block_core/block', array( $this, 'leavePattern' ), 10, 2 );
		add_filter( 'render_block_core/template-part', array( $this, 'leaveSlotPost' ), 10, 2 );
		add_filter( 'render_block_etch/component', array( $this, 'leaveSlotPost' ), 10, 2 );
		add_filter( 'etch/dynamic_data/post', array( $this, 'noteEtchPost' ), 1000, 2 );
		add_filter( 'etch_process_shortcodes', array( $this, 'enterEtchBody' ), 10, 2 );
		add_filter( 'render_block_etch/raw-html', array( $this, 'leaveRawHtml' ), 10, 2 );
	}

	/**
	 * A page's own call (Routing\PageCallLanguage) is armed like its page: the per-block swap
	 * and the posts its queries find announced, so the first card primes the whole loop and
	 * its images (thumbnailWave()). No prime list and no options: a call is not a page.
	 */
	public function armPageCall(): void {
		$this->arm();
		add_filter( 'the_posts', array( $this, 'expectPosts' ), 10, 1 );
	}

	/**
	 * `the_content` at 8, before do_blocks(): the blocks about to render are this body's, served with the registry
	 * its own bytes call for (BlockFormats::forBody()); nested bodies stack. Returns the content untouched.
	 *
	 * @param mixed $content
	 * @return mixed
	 */
	public function enterBody( $content ) {
		$this->bodies[]     = $this->resolver->formats()->forBody( is_string( $content ) ? $content : '' );
		$this->openers[]    = 0;
		$this->slot_posts[] = array( 0, function_exists( 'get_the_ID' ) ? (int) get_the_ID() : 0, array() );
		return $content;
	}

	/**
	 * `get_the_excerpt` at 9: a generated excerpt renders the body's blocks outside enterBody(), so they get the
	 * post's own registry here — its meta description is in the language its body is served in.
	 *
	 * @param mixed $excerpt
	 * @param mixed $post    The post whose excerpt it is; a caller that passes none means the global one, as wp_trim_excerpt() reads it.
	 * @return mixed
	 */
	public function enterExcerpt( $excerpt, $post = null ) {
		$post               = $post instanceof \WP_Post ? $post : get_post( is_numeric( $post ) ? (int) $post : null );
		$this->bodies[]     = $post instanceof \WP_Post
			? $this->resolver->formats()->forBody( (string) $post->post_content, (string) $post->post_type )
			: $this->resolver->formats();
		$this->openers[]    = 0;
		$this->slot_posts[] = array( 0, $post instanceof \WP_Post ? (int) $post->ID : 0, array() );
		return $excerpt;
	}

	/**
	 * `the_content`, priority 10 — do_blocks() has rendered the body: its registry leaves.
	 * And `get_the_excerpt`, priority 11 — wp_trim_excerpt() has rendered the excerpt.
	 *
	 * @param mixed $content
	 * @return mixed
	 */
	public function leaveBody( $content ) {
		array_pop( $this->bodies );
		array_pop( $this->openers );
		$this->popSlot( 0 );
		return $content;
	}

	/** @param array<string,mixed> $block */
	private function enterPattern( array $block ): void {
		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$ref   = is_numeric( $attrs['ref'] ?? null ) ? (int) $attrs['ref'] : 0;
		if ( $ref <= 0 ) {
			return;
		}
		$this->slot_posts[] = array( $ref, $ref, array() );
		$pattern            = $this->resolver->formats()->splitsBodies() ? get_post( $ref ) : null;
		if ( $pattern instanceof \WP_Post && 'wp_block' === $pattern->post_type ) {
			$this->bodies[]  = $this->resolver->formats()->forBody( (string) $pattern->post_content, 'wp_block' );
			$this->openers[] = $ref;
		}
	}

	/**
	 * @param mixed $content
	 * @param mixed $block
	 * @return mixed
	 */
	public function leavePattern( $content, $block = array() ) {
		$ref = is_array( $block ) ? (int) ( $block['attrs']['ref'] ?? 0 ) : 0;
		if ( $ref > 0 && array() !== $this->openers && $ref === $this->openers[ array_key_last( $this->openers ) ] ) {
			array_pop( $this->bodies );
			array_pop( $this->openers );
		}
		if ( $ref > 0 ) {
			$this->popSlot( $ref );
		}
		return $content;
	}

	/**
	 * @param mixed $content
	 * @param mixed $block
	 * @return mixed
	 */
	public function leaveSlotPost( $content, $block = array() ) {
		$this->popSlot( is_array( $block ) && 'etch/component' === ( $block['blockName'] ?? '' ) ? -3 : -2 );
		return $content;
	}

	private function popSlot( int $tag ): void {
		if ( array() !== $this->slot_posts && $tag === $this->slot_posts[ array_key_last( $this->slot_posts ) ][0] ) {
			array_pop( $this->slot_posts );
		}
	}

	/**
	 * An Etch template's post body (`etch/raw-html` printing `{item.content}`) is a body too: rendered block by
	 * block outside `the_content`, served before wptexturize() (L21813, L23264).
	 */
	private function enterRawHtml(): void {
		if ( ! $this->resolver->formats()->splitsBodies() ) {
			return;
		}
		$this->bodies[]     = array() === $this->bodies ? $this->resolver->formats() : $this->bodies[ array_key_last( $this->bodies ) ];
		$this->openers[]    = self::RAW_HTML;
		$this->slot_posts[] = array( self::RAW_HTML, array() === $this->slot_posts ? 0 : $this->slot_posts[ array_key_last( $this->slot_posts ) ][1], array() );
	}

	/**
	 * `etch/dynamic_data/post`, late: note the content of each post Etch builds its data for
	 * — a loop's items, the page's `this` — so enterEtchBody() can tell a post's body from
	 * anything else a raw-html block prints, and with it the wave it came in ($etch_waves).
	 * Two array entries per post, keyed by the bytes Etch already holds; it reads nothing
	 * and queries nothing, and only where bodies are split. Hands the data back untouched.
	 *
	 * @param mixed $data
	 * @param mixed $post_id
	 * @return mixed
	 */
	public function noteEtchPost( $data, $post_id = 0 ) {
		$pid = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( is_array( $data ) && is_string( $data['content'] ?? null ) && '' !== $data['content'] && $pid > 0 && $this->resolver->formats()->splitsBodies() ) {
			$wave = function_exists( 'did_filter' ) ? (int) did_filter( 'render_block_data' ) : 0;
			$this->etch_bodies[ $data['content'] ]         = array( $pid, $wave );
			$this->etch_waves[ $wave ][ $data['content'] ] = $pid;
		}
		return $data;
	}

	/**
	 * `etch_process_shortcodes`: when an open raw-html resolved to exactly a post's content
	 * (noteEtchPost()), what renders next is that body, served with its registry; the wave's
	 * first body loads all its images (primeWave()). Returns the content untouched.
	 *
	 * @param mixed $html
	 * @param mixed $block_name
	 * @return mixed
	 */
	public function enterEtchBody( $html, $block_name = '' ) {
		if ( 'etch/raw-html' !== $block_name ) {
			return $html;
		}
		$literal              = $this->marked_literal;
		$this->marked_literal = null;
		if ( ! is_string( $html ) || '' === $html ) {
			return $html;
		}
		$open = array() !== $this->openers && self::RAW_HTML === $this->openers[ array_key_last( $this->openers ) ];
		[ $post_id, $wave ] = $open ? ( $this->etch_bodies[ $html ] ?? array( 0, 0 ) ) : array( 0, 0 );
		if ( $post_id > 0 ) {
			$last_body = array_key_last( $this->bodies );
			if ( null !== $last_body ) {
				$this->bodies[ $last_body ] = $this->resolver->formats()->forBody( $html, (string) get_post_type( $post_id ) );
			}
			$last_slot = array_key_last( $this->slot_posts );
			if ( null !== $last_slot ) {
				$this->slot_posts[ $last_slot ] = array( self::RAW_HTML, $post_id, array() );
			}
			$this->primeWave( $wave );
		} elseif ( null !== $literal && str_contains( $html, '<!-- wp:' ) ) {
			return $this->printedInBranch( $html, $literal, $open );
		}
		return $html;
	}

	/**
	 * What a raw-html in a `translate="no"` branch prints by parsing it afresh, unmarked: a
	 * body WRAPPED in markup still gets its registry (longest noted body found inside, L21813),
	 * and BLOCK MARKUP typed in the literal is queued and marked as written (writtenInLiteral()).
	 * Where bodies are not split, a literal that PRINTS_DATA is left as before. Only for a
	 * marked raw-html whose content holds block markup.
	 */
	private function printedInBranch( string $html, string $literal, bool $open ): string {
		$parts = array( $html );
		$body  = '';
		foreach ( $open ? $this->etch_bodies : array() as $content => [ $post_id, $wave ] ) {
			$content = (string) $content;
			// Only a body with block markup: RawHtmlBlock parses nothing else into blocks, and a
			// short plain body could be found inside a typed sentence, cutting the literal in two.
			if ( strlen( $content ) > strlen( $body ) && str_contains( $content, '<!-- wp:' ) && str_contains( $html, $content ) ) {
				$body  = $content;
				$found = array( $post_id, $wave );
			}
		}
		if ( '' !== $body && isset( $found ) ) {
			$last_body = array_key_last( $this->bodies );
			if ( null !== $last_body ) {
				$this->bodies[ $last_body ] = $this->resolver->formats()->forBody( $body, (string) get_post_type( $found[0] ) );
			}
			$last_slot = array_key_last( $this->slot_posts );
			if ( null !== $last_slot ) {
				$this->slot_posts[ $last_slot ] = array( self::RAW_HTML, $found[0], array() );
			}
			$this->primeWave( $found[1] );
			$at    = (int) strpos( $html, $body );
			$parts = array( substr( $html, 0, $at ), substr( $html, $at + strlen( $body ) ) );
		} elseif ( ! $open && 1 === preg_match( self::PRINTS_DATA, (string) preg_replace( '/<!--.*?-->/s', '', $literal ) ) ) {
			return $html; // an expression outside the block comments may print a body: left as before
		}
		// Etch parses what its shortcodes make of this (do_shortcode, shortcode_unautop),
		// so run them here once per part, and Etch, seeing a changed value, will not run
		// them again. Parts apart so a found body stays its own part.
		$ran = str_contains( $html, '[' );
		if ( $ran ) {
			$parts = array_map( static fn( string $part ): string => shortcode_unautop( do_shortcode( $part ) ), $parts );
		}
		$queue = array();
		foreach ( $parts as $part ) {
			if ( ! str_contains( $part, '<!-- wp:' ) ) {
				continue;
			}
			foreach ( parse_blocks( $part ) as $block ) {
				if ( is_array( $block ) && ! empty( $block['blockName'] ) ) {
					$queue[] = $block;
				}
			}
		}
		if ( array() !== $queue ) {
			$this->literals[] = array(
				'depth' => $this->raw_depth,
				'queue' => $queue,
			);
		}
		if ( ! $ran ) {
			return $html;
		}
		return 2 === count( $parts ) ? $parts[0] . shortcode_unautop( do_shortcode( $body ) ) . $parts[1] : $parts[0];
	}

	/**
	 * A block Etch parsed out of a marked raw-html's literal (printedInBranch()), marked as written
	 * with what is under it — compared whole with what parse_blocks() read, so a block the literal
	 * does not hold (a pattern's or a component's own, rendered from its own post) is never taken
	 * for one. Any other block comes back as it came.
	 *
	 * @param array<string,mixed> $block
	 * @return array<string,mixed>
	 */
	private function writtenInLiteral( array $block, ?BlockFormats $formats ): array {
		$top = array_key_last( $this->literals );
		if ( null === $top ) {
			return $block;
		}
		foreach ( $this->literals[ $top ]['queue'] as $i => $expected ) {
			if ( $expected == $block ) { // phpcs:ignore Universal.Operators.StrictComparisons -- two parsed blocks, compared as values.
				unset( $this->literals[ $top ]['queue'][ $i ] );
				$marked = NoTranslate::markInside(
					array( 'innerBlocks' => array( $block ) ),
					fn( string $name ): bool => $this->resolver->handles( $name, $formats )
				);
				$inner = is_array( $marked['innerBlocks'] ?? null ) ? $marked['innerBlocks'] : array();
				$first = $inner[0] ?? null;
				if ( is_array( $first ) ) {
					$out = array();
					foreach ( $first as $k => $v ) {
						if ( is_string( $k ) ) {
							$out[ $k ] = $v;
						}
					}
					return $out;
				}
				return $block;
			}
		}
		return $block;
	}

	/** The images of every body in $wave the plain registry serves, in ONE call, the first time one is printed; the wave then leaves. */
	private function primeWave( int $wave ): void {
		if ( ! isset( $this->etch_waves[ $wave ] ) ) {
			return;
		}
		$site    = $this->resolver->formats();
		$markups = array();
		foreach ( $this->etch_waves[ $wave ] as $content => $post_id ) {
			$content = (string) $content;
			if ( str_contains( $content, '<!-- wp:' ) && $site->forBody( $content, (string) get_post_type( $post_id ) ) !== $site ) {
				$markups[] = $content;
			}
		}
		unset( $this->etch_waves[ $wave ] );
		self::primeAttachments( ...$markups );
	}

	/**
	 * `render_block_etch/raw-html` — the raw-html block has rendered: the entry it opened leaves (enterRawHtml()).
	 *
	 * @param mixed $content
	 * @param mixed $block
	 * @return mixed
	 */
	public function leaveRawHtml( $content, $block = array() ) {
		if ( array() !== $this->openers && self::RAW_HTML === $this->openers[ array_key_last( $this->openers ) ] ) {
			array_pop( $this->bodies );
			array_pop( $this->openers );
		}
		$this->popSlot( self::RAW_HTML );
		// The blocks its literal queued leave with it (printedInBranch()), whether or not each rendered.
		if ( $this->raw_depth > 0 ) {
			while ( array() !== $this->literals && $this->literals[ array_key_last( $this->literals ) ]['depth'] >= $this->raw_depth ) {
				array_pop( $this->literals );
			}
			--$this->raw_depth;
		}
		return $content;
	}

	/**
	 * The main query's post IDs at `wp` — WP has already run the query by then.
	 * Cap-and-truncation discipline lives in TranslationMemory::primeForPosts().
	 *
	 * @return int[]
	 */
	private static function queriedPostIds(): array {
		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query || empty( $wp_query->posts ) ) {
			return array();
		}
		// wp_list_pluck() returns the list unchanged for an ids-only query
		// (fields=ids), so intval covers both WP_Post objects and bare IDs.
		return array_map( 'intval', (array) wp_list_pluck( $wp_query->posts, 'ID' ) );
	}

	/**
	 * `render_block_data`: the block, translated — or, when translating it throws, the block as it came, in the
	 * source language (SourceOnFailure).
	 *
	 * @param array<string,mixed> $block
	 * @return array<string,mixed>
	 */
	public function translate( $block ) {
		try {
			return $this->translateBlock( $block );
		} catch ( \Throwable $e ) {
			SourceOnFailure::log( 'block', $e );
			return $block;
		}
	}

	/**
	 * translate() itself, unguarded. translate() is the only caller.
	 *
	 * @param array<string,mixed> $block
	 * @return array<string,mixed>
	 */
	private function translateBlock( $block ) {
		// Asked per block rather than assumed from the filter's presence: arm() can be
		// reached from a language switch, and that switch can be RESTORED while the
		// filter stays registered for the rest of the request.
		if ( ! $this->context->translating() ) {
			return $block;
		}
		if ( ! is_array( $block ) ) {
			return $block;
		}
		// A block a marked raw-html's literal types (printedInBranch()) is the branch's: marked as
		// written, with what is under it, before anything else reads it.
		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		if ( array() !== $this->literals && ! empty( $block['blockName'] ) && empty( $attrs[ Resolver::SERVED_BY_PARENT ] ) ) {
			$block = $this->writtenInLiteral( $block, array() === $this->bodies ? null : $this->bodies[ array_key_last( $this->bodies ) ] );
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		}
		// A synced pattern opens its own body before its blocks render (enterPattern()), and
		// so does an Etch raw-html block, which may print a post's (enterRawHtml()), inside a
		// `translate="no"` subtree too — where it is noted for enterEtchBody() (printedInBranch()).
		$bname = is_scalar( $block['blockName'] ?? null ) ? (string) $block['blockName'] : '';
		if ( 'core/block' === $bname ) {
			$this->enterPattern( $block );
		} elseif ( 'core/template-part' === $bname ) {
			$slug               = is_string( $attrs['slug'] ?? null ) ? $attrs['slug'] : '';
			$this->slot_posts[] = array( -2, $this->part_ids[ $slug ] ?? 0, array() );
		} elseif ( 'etch/raw-html' === $bname ) {
			$this->enterRawHtml();
			++$this->raw_depth;
			$this->marked_literal = ! empty( $attrs[ Resolver::SERVED_BY_PARENT ] ) && is_string( $attrs['content'] ?? null ) ? $attrs['content'] : null;
		}
		$stamp = self::stampSlots();
		if ( $stamp ) {
			$this->block_slots[] = array();
			if ( 'core/post-template' === $bname ) {
				++$this->query_depth;
			}
		}
		$slot = $this->currentSlot();
		if ( empty( $block['blockName'] ) ) {
			return $this->resolver->translateClassic( $block, $this->context->code(), $slot, $this->slotCallback( $slot, $stamp ) );
		}
		// Inside a post body, the body's registry answers (enterBody(), enterExcerpt(),
		// enterPattern()); outside every body — a template's own blocks — the site's does.
		$formats = array() === $this->bodies ? null : $this->bodies[ array_key_last( $this->bodies ) ];
		if ( empty( $attrs[ Resolver::SERVED_BY_PARENT ] ) && NoTranslate::block( $block ) ) {
			$out = NoTranslate::markInside( $block, fn( string $name ): bool => $this->resolver->handles( $name, $formats ) );
		} elseif ( $this->resolver->handles( $bname, $formats ) ) {
			$out = $this->resolver->translateBlock( $block, $this->context->code(), $formats, $slot, $this->slotCallback( $slot, $stamp ) );
		} else {
			$out = $block;
		}
		if ( 'etch/component' === $bname ) {
			$this->slot_posts[] = array( -3, is_numeric( $attrs['ref'] ?? null ) ? (int) $attrs['ref'] : 0, array() );
		}
		return $out;
	}

	/**
	 * `render_block`: stamps `data-zl-slot="post:<id>:<n|title>"` on single-slot blocks on an
	 * editor's page only — 0 bytes for anonymous visitors and SweepRequest.
	 *
	 * @param mixed $content
	 * @param mixed $block
	 * @param mixed $instance
	 * @return mixed
	 */
	public function barSlotAttr( $content, $block = array(), $instance = null ) {
		if ( $this->context->translating() && is_string( $content ) && '' !== $content && is_array( $block ) ) {
			$content = self::elideRenderedBlock( $content, $block, $this->context->code() );
		}
		if ( ! self::stampSlots() || array() === $this->block_slots ) {
			return $content;
		}
		$used  = array_values( array_unique( array_pop( $this->block_slots ) ) );
		$bname = is_array( $block ) ? (string) ( $block['blockName'] ?? '' ) : '';
		if ( 'core/post-template' === $bname && $this->query_depth > 0 ) {
			--$this->query_depth;
		}
		$field = 'core/post-title' === $bname ? 'title' : ( 'core/post-excerpt' === $bname ? 'excerpt' : '' );
		if ( '' === $field && 'etch/text' === $bname && is_array( $block ) ) {
			$raw = trim( (string) ( $block['attrs']['content'] ?? '' ) );
			if ( '{this.title}' === $raw || '{this.excerpt}' === $raw ) {
				$field = '{this.title}' === $raw ? 'title' : 'excerpt';
			} elseif ( 1 === preg_match( '/^\{(?:this|item)\.(meta|etch|acf|metabox|jetengine)\.([A-Za-z0-9_.-]+)\}$/', $raw, $fm )
				&& ! str_starts_with( $fm[2], '_' )
				&& ! \ZeroLingua\Frontend\DynamicFields::isNoTextMeta( $fm[1], $fm[2] ) ) {
				$used = array( ( str_starts_with( $raw, '{item.' ) ? 'loop:' : '' ) . $fm[2] );
			}
		}
		if ( array() === $used && is_array( $block ) && is_array( $block['attrs']['metadata']['bindings'] ?? null ) ) {
			foreach ( array( 'content', 'text' ) as $attr ) {
				$bind = $block['attrs']['metadata']['bindings'][ $attr ] ?? null;
				if ( is_array( $bind ) && 'core/post-meta' === ( $bind['source'] ?? '' ) && is_string( $bind['args']['key'] ?? null ) && '' !== trim( $bind['args']['key'] ) ) {
					$used = array( trim( $bind['args']['key'] ) );
					break;
				}
			}
		}
		if ( $this->query_depth > 0 && 1 === count( $used ) && ! str_contains( $used[0], ':' ) ) {
			$used = array( 'loop:' . $used[0] );
		}
		if ( '' !== $field ) {
			if ( $this->query_depth > 0 ) {
				$used = array();
			} else {
				$ctx_pid = is_object( $instance ) && is_array( $instance->context ?? null ) && is_numeric( $instance->context['postId'] ?? null ) ? (int) $instance->context['postId'] : 0;
				if ( $ctx_pid <= 0 && 'etch/text' === $bname && function_exists( 'is_singular' ) && is_singular() && function_exists( 'get_queried_object_id' ) ) {
					$ctx_pid = (int) get_queried_object_id();
				}
				if ( $ctx_pid > 0 ) {
					$base = 'post:' . $ctx_pid;
				} else {
					$top  = array() !== $this->slot_posts ? $this->slot_posts[ array_key_last( $this->slot_posts ) ] : null;
					$base = ( null !== $top && -4 !== $top[0] ) ? $this->currentSlot() : ( function_exists( 'get_the_ID' ) && get_the_ID() > 0 ? 'post:' . (int) get_the_ID() : null );
				}
				if ( null !== $base ) {
					$used = array( $base . ':' . $field );
				}
			}
		}
		if ( 1 !== count( $used ) || ! is_string( $content ) || '' === trim( $content ) ) {
			return $content;
		}
		if ( 1 === preg_match( '/^\s*<([a-z][a-z0-9:-]*)\b[^>]*>/i', $content, $tm ) ) {
			$inner_blocks = is_array( $block ) && is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			$is_wrap      = array() !== $inner_blocks && in_array( strtolower( $tm[1] ), array( 'nav', 'header', 'footer', 'aside', 'main', 'section', 'article', 'ul', 'ol', 'div' ), true )
				&& array() !== array_filter( $inner_blocks, static fn( $ib ): bool => is_array( $ib ) && 'etch/text' !== ( $ib['blockName'] ?? '' ) );
			if ( ! $is_wrap && ! str_contains( $content, 'data-zl-slot=' ) ) {
				$loop    = str_starts_with( $used[0], 'loop:' ); // a field of another post of the list: no «only here» of this page's
				$attr    = ' data-zl-slot="' . esc_attr( $loop ? substr( $used[0], 5 ) : $used[0] ) . '"' . ( $loop ? ' data-zl-loop' : '' );
				$content = (string) preg_replace( '/^(\s*<[a-z][a-z0-9:-]*\b)([^>]*>)/i', '$1' . $attr . '$2', $content, 1 );
			}
		} elseif ( array() !== $this->block_slots ) {
			// Bare text block (e.g. `etch/text`): bubble slot up to enclosing `etch/element`.
			$this->block_slots[ array_key_last( $this->block_slots ) ][] = $used[0];
		}
		return $content;
	}

	private static function stampSlots(): bool {
		return ! is_admin() && ! SweepRequest::measuring() && Authz::barEnabled() && Authz::barHere();
	}

	/** Reused EtchParagraph instance for elideRenderedBlock() (avoids per-block Hasher/Extractor allocations). */
	private static ?\ZeroLingua\Blocks\EtchParagraph $elision_paragraph = null;

	/** @param array<string,mixed> $block */
	private static function elideRenderedBlock( string $content, array $block, string $lang ): string {
		$bname = is_scalar( $block['blockName'] ?? null ) ? (string) $block['blockName'] : '';
		if ( 'etch/text' === $bname || 'etch/raw-html' === $bname ) {
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$tpl   = $attrs['content'] ?? '';
			if ( ! empty( $attrs[ Resolver::SERVED_BY_PARENT ] ) || ! is_string( $tpl ) || false === strpbrk( $tpl, '{[' ) ) {
				return $content;
			}
			if ( ! Elision::isRomance( $lang ) && ! str_contains( $tpl, '/' ) ) {
				return $content;
			}
			if ( NoTranslate::block( $block ) || ( 'etch/raw-html' === $bname && 1 === preg_match( '/<(?:script|style)\b/i', $content ) ) ) {
				return $content;
			}
			return Elision::afterExpressions( $tpl, $content, $lang );
		}
		if ( ( 'etch/element' !== $bname && 'etch/dynamic-element' !== $bname ) || empty( $block['innerBlocks'] ) ) {
			return $content;
		}
		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$tag   = is_scalar( $attrs['tag'] ?? null ) ? strtolower( (string) $attrs['tag'] ) : '';
		if ( '' === $tag || ! \ZeroLingua\Translate\ClassicContent::isUnitTag( $tag ) || ! empty( $attrs[ Resolver::SERVED_BY_PARENT ] ) ) {
			return $content;
		}
		if ( ! Elision::isRomance( $lang ) && ( ! str_contains( $content, '/' ) || false === strpbrk( $content, "'&\xE2" ) ) ) {
			return $content;
		}
		if ( NoTranslate::block( $block ) || ! self::blockHoldsExpr( $block ) ) {
			return $content;
		}
		self::$elision_paragraph ??= new \ZeroLingua\Blocks\EtchParagraph();
		$composed = self::$elision_paragraph->compose( $block, null, true );
		if ( null !== $composed && 1 === preg_match( '/\A(\s*<[a-z][a-z0-9:-]*\b[^>]*>)(.*)(<\/[a-z][a-z0-9:-]*>\s*)\z/isu', $content, $m ) ) {
			return $m[1] . Elision::afterExpressions( $composed['html'], $m[2], $lang ) . $m[3];
		}
		return $content;
	}

	/** @param array<string,mixed> $block */
	private static function blockHoldsExpr( array $block ): bool {
		foreach ( (array) ( $block['innerBlocks'] ?? array() ) as $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}
			$txt = $child['attrs']['content'] ?? '';
			if ( ( is_string( $txt ) && ( str_contains( $txt, '{' ) || str_contains( $txt, '[' ) ) ) || self::blockHoldsExpr( $child ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return (\Closure(string):string)|null */
	private function slotCallback( ?string $slot, bool $stamp ): ?\Closure {
		if ( null === $slot || array() === $this->slot_posts ) {
			return null;
		}
		return function ( string $hash ) use ( $slot, $stamp ): string {
			$occ = $this->nextBodySlot( $slot, $hash );
			if ( $stamp && array() !== $this->block_slots ) {
				$this->block_slots[ array_key_last( $this->block_slots ) ][] = $occ;
			}
			return $occ;
		};
	}

	private function nextBodySlot( string $base, string $hash ): string {
		$top = array_key_last( $this->slot_posts );
		if ( null === $top ) {
			return $base . ':1';
		}
		$n                                   = ( $this->slot_posts[ $top ][2][ $hash ] ?? 0 ) + 1;
		$this->slot_posts[ $top ][2][ $hash ] = $n;
		return $base . ':' . $n;
	}

	private function currentSlot(): ?string {
		$id = array() !== $this->slot_posts ? $this->slot_posts[ array_key_last( $this->slot_posts ) ][1] : ( function_exists( 'get_the_ID' ) ? (int) get_the_ID() : 0 );
		return $id > 0 ? 'post:' . $id : null;
	}
}
