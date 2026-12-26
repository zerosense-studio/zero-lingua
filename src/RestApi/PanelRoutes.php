<?php
/**
 * REST routes for the in-Etch panel (hub-pill, approve, save, where-else, set-aside, forget, resync…).
 * Mutators return per-item, per-language completeness, so the panel repaints from server truth (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Admin\Hub;
use ZeroLingua\Admin\LoopShown;
use ZeroLingua\Admin\Settings;
use ZeroLingua\AI\AiTranslator;
use ZeroLingua\Core\AiQueue;
use ZeroLingua\Core\RequestText;
use ZeroLingua\Frontend\LoopTranslator;
use ZeroLingua\Frontend\MenuTranslator;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Frontend\WsFormTranslator;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;
use ZeroLingua\Store\IdAliases;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\TranslationRows;
use ZeroLingua\Translate\Collector;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Translate\Status;
use ZeroLingua\Translate\TranslationWrite;

final class PanelRoutes {

	use ValidatesLang;

	/**
	 * Hard ceiling on any array argument: a DoS bound, enforced by maxItems BEFORE the
	 * O(entries) permission callback. Public so the MCP twins declare the SAME bound.
	 */
	public const MAX_BATCH = 500;
	/** The most runs one paragraph may claim. Not a DoS bound like MAX_BATCH — it is a statement about the subject. */
	public const MAX_PARAGRAPH_ROWS = 40;

	/**
	 * Param key carrying the document /resync's permission callback vetted (ResyncTarget) into
	 * the handler, maybe another id than `post_id`. Overwritten by the callback, so a value
	 * smuggled under it is never the one rescanned.
	 */
	private const RESYNC_TARGET_PARAM = 'resync_target';

	/** The route classes, built here; public for the callers that share them (MCP, the selector). */
	public readonly PanelRepaint $repaint;
	public readonly PanelItemRoutes $items;
	public readonly PanelSaveRoutes $save;
	public readonly PanelForgetRoutes $forget;
	public readonly PanelApprovalRoutes $approval;
	public readonly PanelAiRoutes $ai;
	public readonly PanelWhereElseRoutes $where_else;
	public readonly PanelUndoRoutes $undo;
	public readonly PanelSlugRoutes $slug;

	public function __construct(
		private readonly Hub $hub,
		private readonly Collector $collector,
		private readonly Extractor $extractor,
		private readonly RoutesCollector $routes,
		Status $status,
		private readonly Registry $registry,
		AiTranslator $translator,
		LoopTranslator $loops,
		private readonly TranslationMemory $tm,
		Hasher $hasher,
		Resolver $resolver,
		TermRoutesCollector $term_routes_collector,
		Authz $authz,
		TaxonomyTranslator $taxonomies,
		MenuTranslator $menus,
		?WsFormTranslator $ws_forms,
		AiQueue $queue,
		// One Band L (0.9): the bar's «publish ca» is the language switch, and its
		// undo has to put the flag back through the SAME service the switch used
		// (routes rebuilt, the site-wide purge fired) — not through a Registry write
		// that would leave half of what publishing did standing.
		Settings $settings,
		?\ZeroLingua\Lang\Availability $availability = null,
		public readonly ?ReviewQueueRoutes $review_queue = null,
		public readonly ?TombstoneRoutes $tombstones = null
	) {
		$this->repaint    = new PanelRepaint( $hub, $extractor, $status, $registry, $loops, $taxonomies, $menus, $ws_forms, $tm, $authz );
		$rows             = new PanelRows( $tm, $registry, $availability );
		$this->items      = new PanelItemRoutes( $authz, $extractor, $hub, $registry, $status, $taxonomies, $term_routes_collector, $tm, $this->repaint, $rows );
		$this->save       = new PanelSaveRoutes( $authz, $hasher, $registry, $status, $tm, $this->repaint, $rows );
		$this->forget     = new PanelForgetRoutes( $authz, $extractor, $hub, $registry, $resolver, $tm );
		$this->approval   = new PanelApprovalRoutes( $authz, $extractor, $registry, $routes, $tm, $this->repaint, $rows );
		$this->ai         = new PanelAiRoutes( $authz, $queue, $tm, $translator, $this->repaint );
		$this->where_else = new PanelWhereElseRoutes( $authz, $hasher, $tm, $this->repaint, $this->save );
		$this->undo       = new PanelUndoRoutes( $authz, $routes, $settings, $tm, $this->repaint, $this->forget );
		$this->slug       = new PanelSlugRoutes( $authz, $routes, $term_routes_collector, $this->repaint );
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		$ns       = 'zero-lingua/v1';
		$can_edit = static fn() => Authz::translator();
		// /resync's own door: the builder's id is vouched by nothing, so ResyncTarget says
		// which document it stands for (revision, retired id) and refuses by name to a caller
		// who may see it (manage_options or read_post); anyone else gets one 403 repeating
		// the id. Then `edit_post` on that document and the rate limit.
		$can_resync = static function ( $request ) {
			if ( ! current_user_can( 'edit_posts' ) ) {
				return false;
			}
			$target = ResyncTarget::resolve(
				(int) $request->get_param( 'post_id' ),
				static fn( int $id ) => get_post( $id ),
				static fn( int $id ): int => ( new IdAliases() )->canonical( IdAliases::POST, $id ),
				static fn( int $id ): bool => current_user_can( 'edit_post', $id ),
				// $id > 0: get_post( 0 ) is the global post, which read_post would answer for.
				static fn( int $id ): bool => current_user_can( 'manage_options' ) || ( $id > 0 && current_user_can( 'read_post', $id ) )
			);
			if ( array_key_exists( 'refuse', $target ) ) {
				return new \WP_Error(
					$target['refuse'],
					$target['message'],
					array(
						// A refused edit keeps WordPress' own status (401 to nobody, 403 to a user).
						'status'  => ResyncTarget::FORBIDDEN === $target['refuse'] ? rest_authorization_required_code() : $target['status'],
						'post_id' => (int) $request->get_param( 'post_id' ),
					)
				);
			}
			$request->set_param( self::RESYNC_TARGET_PARAM, $target['id'] );
			return RateLimit::check( 'write' );
		};

		$req_str  = array( 'required' => true, 'type' => 'string' );
		$opt_str  = array( 'type' => 'string', 'default' => '' );
		$lang_req = array( 'required' => true, 'type' => 'string', 'validate_callback' => array( $this, 'validateLang' ) );
		$lang_opt = array( 'type' => 'string', 'default' => '', 'validate_callback' => array( $this, 'validateLang' ) );
		$repaint  = array( 'id' => array( 'type' => array( 'string', 'integer' ), 'default' => '' ), 'kind' => array( 'type' => 'string', 'default' => 'post' ) );
		$review   = array( 'type' => 'string', 'default' => '', 'enum' => array( '', 'draft' ) );
		$can_adm  = static fn() => current_user_can( 'manage_options' );
		$add      = static function ( string $method, string $path, callable $cb, callable $perm, array $args = array() ) use ( $ns ): void {
			if ( '' === $path || '0' === $path ) {
				return;
			}
			$def = array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $perm );
			if ( array() !== $args ) {
				$def['args'] = $args;
			}
			register_rest_route( $ns, $path, $def );
		};

		$add( 'GET', '/hub-pill', array( $this, 'pill' ), $can_edit, array( 'type' => $req_str, 'offset' => array( 'type' => 'integer', 'default' => 0 ), 'limit' => array( 'type' => 'integer', 'default' => 30 ), 'search' => $opt_str, 'kinds' => $opt_str, 'taxonomies' => $opt_str ) );
		$add( 'GET', '/scopes', array( $this, 'scopes' ), $can_edit, array( 'bundle' => array( 'type' => 'boolean', 'default' => false ) ) );
		$add( 'GET', '/site-identity', array( $this, 'siteIdentity' ), $can_edit );
		$add( 'POST', '/site-identity', array( $this, 'saveSiteIdentity' ), $can_adm, array( 'field' => array( 'required' => true, 'type' => 'string', 'enum' => array( 'name', 'tagline' ) ), 'value' => $req_str ) );
		$add( 'GET', '/search', array( $this, 'search' ), $can_edit, array( 'q' => $req_str ) );
		$add( 'POST', '/approve', array( $this->approval, 'approve' ), array( $this->approval, 'canApproveReq' ), array( 'post_id' => array( 'required' => true, 'type' => 'integer' ), 'lang' => $lang_req ) );
		$add( 'POST', '/approve-string', array( $this->approval, 'approveString' ), array( $this->approval, 'canApproveStringReq' ), array( 'hash' => $req_str, 'lang' => $lang_req, 'slot' => $opt_str, 'seen' => array( 'type' => 'string' ), 'approved' => array( 'type' => 'boolean', 'default' => true ) ) + $repaint );
		$add( 'POST', '/undo/(?P<id>[a-f0-9]{16,40})', array( $this->undo, 'undo' ), array( $this->undo, 'canUndoReq' ), array( 'id' => $req_str ) );
		$add( 'POST', '/lock-translation', array( $this->approval, 'lockTranslation' ), static fn() => Authz::translator() ? RateLimit::check( 'write' ) : false, array( 'hash' => $req_str, 'lang' => $lang_req, 'locked' => array( 'required' => true, 'type' => 'boolean' ), 'slot' => $opt_str ) );
		// The language a SOURCE text is written in (L27077): a fact about the text, at the lock's tier.
		$add( 'POST', '/written-in', array( $this->approval, 'writtenIn' ), array( $this->approval, 'canApproveStringReq' ), array( 'hash' => $req_str, 'lang' => $lang_req ) + $repaint );
		$add( 'POST', '/seen-dynamic', array( $this->save, 'seenDynamic' ), array( $this->save, 'canSeenDynamicReq' ), array( 'hash' => $req_str ) );
		$add( 'POST', '/lock-strings', array( $this->approval, 'lockStrings' ), array( $this->approval, 'canLockStringsReq' ), array( 'hashes' => array( 'required' => true, 'type' => 'array', 'maxItems' => self::MAX_BATCH ), 'locked' => array( 'required' => true, 'type' => 'boolean' ), 'post_id' => array( 'type' => 'integer', 'default' => 0 ) ) + $repaint );
		$add( 'GET', '/lock-impact', array( $this->approval, 'lockImpact' ), array( $this->approval, 'canReadLockImpactReq' ), array( 'hashes' => array( 'required' => true, 'type' => 'array', 'maxItems' => self::MAX_BATCH ), 'id' => $opt_str, 'kind' => array( 'type' => 'string', 'default' => 'post' ) ) );
		$add( 'POST', '/translate-string', array( $this->ai, 'translateString' ), array( $this->ai, 'canTranslateStringReq' ), array( 'hash' => $req_str, 'lang' => $lang_req, 'mode' => array( 'type' => 'string', 'default' => '', 'enum' => array( '', 'shorten', 'rephrase' ) ) ) + $repaint );
		$add( 'POST', '/draft-context', array( $this->ai, 'draftContext' ), array( $this->ai, 'canDraftContextReq' ) );

		register_rest_route(
			$ns,
			'/ai-queue',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this->ai, 'queueState' ), 'permission_callback' => $can_edit ),
				array( 'methods' => 'DELETE', 'callback' => array( $this->ai, 'queueClear' ), 'permission_callback' => $can_adm ),
			)
		);
		$add( 'POST', '/ai-queue-resume', array( $this->ai, 'queueResume' ), $can_adm );
		$add( 'POST', '/translate-paragraph', array( $this->ai, 'translateParagraph' ), array( $this->ai, 'canTranslateParagraphReq' ), array( 'rows' => array( 'required' => true, 'type' => 'array', 'maxItems' => self::MAX_PARAGRAPH_ROWS ), 'source' => $req_str, 'lang' => $lang_req, 'force' => array( 'type' => 'boolean', 'default' => false ) ) );
		// `printed`: what the page prints (L25803); `places`: card slots & titles on other pages (L27609).
		$add( 'GET', '/item-strings', array( $this->items, 'itemStrings' ), array( $this->items, 'canReadItemReq' ), array( 'id' => $req_str, 'kind' => array( 'type' => 'string', 'default' => 'post' ), 'lang' => $opt_str, 'printed' => array( 'type' => 'boolean', 'default' => false ), 'places' => array( 'type' => 'boolean', 'default' => false ), 'tids' => $opt_str ) );
		$add( 'GET', '/history', array( $this->items, 'history' ), array( $this->items, 'canReadHistoryReq' ), array( 'hash' => $req_str, 'lang' => $lang_req, 'slot' => $opt_str ) );
		$add( 'POST', '/link-targets', array( $this->items, 'linkTargets' ), $can_edit, array( 'urls' => array( 'required' => true, 'type' => 'array', 'maxItems' => self::MAX_BATCH ), 'lang' => $lang_req ) );
		$add( 'GET', '/fe-titles', array( $this->items, 'feTitles' ), $can_edit );
		$add( 'POST', '/fe-globals', array( $this->items, 'feGlobals' ), $can_edit, array( 'texts' => array( 'required' => true, 'type' => 'array', 'maxItems' => self::MAX_BATCH ), 'lang' => $lang_req, 'said' => array( 'type' => 'boolean', 'default' => false ) ) );
		$add( 'POST', '/save-translations', array( $this->save, 'saveTranslations' ), array( $this->save, 'canSaveTranslationsReq' ), array( 'post_id' => array( 'type' => 'integer', 'default' => 0 ), 'lang' => $lang_opt, 'entries' => array( 'required' => true, 'type' => 'array', 'maxItems' => self::MAX_BATCH ), 'review' => $review ) + $repaint );
		$add( 'POST', '/link-version', array( $this->save, 'linkVersion' ), array( $this->save, 'canLinkVersionReq' ), array( 'hash' => array( 'required' => true, 'type' => 'string', 'pattern' => '^[a-f0-9]{32}$' ), 'lang' => $lang_req, 'mark' => array( 'required' => true, 'type' => 'integer', 'minimum' => 1, 'maximum' => 9999 ), 'url' => array( 'type' => 'string', 'default' => '', 'maxLength' => TranslationMemory::LINK_URL_MAX + 64 ), 'clear' => array( 'type' => 'boolean', 'default' => false ), 'post_id' => array( 'type' => 'integer', 'default' => 0 ), 'review' => $review ) );
		$add( 'POST', '/where-else', array( $this->where_else, 'whereElse' ), array( $this->where_else, 'canWhereElseReq' ), array( 'hash' => $req_str, 'lang' => $lang_req, 'before' => $req_str ) );
		$add( 'POST', '/where-else/apply', array( $this->where_else, 'whereElseApply' ), array( $this->where_else, 'canWhereElseReq' ), array( 'hash' => $req_str, 'lang' => $lang_req, 'source' => $req_str, 'before' => $req_str, 'after' => $req_str, 'review' => $review ) + $repaint );
		$add( 'POST', '/set-aside/discard', array( $this->save, 'discardSetAside' ), array( $this->save, 'canDiscardSetAsideReq' ), array( 'hash' => $req_str, 'lang' => $lang_req, 'id' => $req_str, 'slot' => $opt_str ) );
		$add( 'POST', '/source-rows/forget', array( $this->forget, 'forgetSource' ), array( $this->forget, 'canForgetSourceReq' ), array( 'hashes' => array( 'required' => true, 'type' => 'array', 'maxItems' => self::MAX_PARAGRAPH_ROWS ), 'pieces' => array( 'type' => 'boolean', 'default' => false ), 'post_id' => array( 'type' => 'integer', 'default' => 0 ), 'paragraph' => $opt_str, 'dry' => array( 'type' => 'boolean', 'default' => false ) ) );
		$add( 'POST', '/slug', array( $this->slug, 'setSlug' ), array( $this->slug, 'canEditSlugReq' ), array( 'kind' => array( 'required' => true, 'type' => 'string', 'enum' => array( 'post', 'term' ) ), 'id' => array( 'required' => true, 'type' => 'integer' ), 'lang' => $lang_req, 'slug' => $opt_str ) );
		$add( 'POST', '/resync', array( $this, 'resync' ), $can_resync, array( 'post_id' => array( 'required' => true, 'type' => 'integer' ) ) );
	}

	/** @param \WP_REST_Request<array<string,mixed>> $request */
	public function pill( $request ): \WP_REST_Response {
		$at         = TranslationRows::databaseNow(); // L25339: taken BEFORE the read, the row's «approve» sends it as `before`
		$raw_type   = $request->get_param( 'type' );
		$raw_offset = $request->get_param( 'offset' );
		$raw_limit  = $request->get_param( 'limit' );
		$raw_search = $request->get_param( 'search' );
		$raw_kinds  = $request->get_param( 'kinds' );
		$raw_taxes  = $request->get_param( 'taxonomies' );
		return rest_ensure_response(
			$this->hub->pillItems(
				\ZeroLingua\Selector\Selector::ALL === $raw_type ? \ZeroLingua\Selector\Selector::ALL : sanitize_key( is_scalar( $raw_type ) ? (string) $raw_type : '' ),
				max( 0, is_numeric( $raw_offset ) ? (int) $raw_offset : 0 ),
				min( 100, max( 1, is_numeric( $raw_limit ) ? (int) $raw_limit : 0 ) ),
				sanitize_text_field( is_scalar( $raw_search ) ? (string) $raw_search : '' ),
				array_values( array_filter( array_map( 'sanitize_key', explode( ',', is_scalar( $raw_kinds ) ? (string) $raw_kinds : '' ) ) ) ),
				array_values( array_filter( array_map( 'sanitize_key', explode( ',', is_scalar( $raw_taxes ) ? (string) $raw_taxes : '' ) ) ) ),
				// type=set only: the explicit post ids the caller is asking about.
				array_values( array_filter( array_map( 'intval', explode( ',', RequestText::param( $request, 'ids' ) ) ) ) )
			) + array( 'at' => $at )
		);
	}

	/**
	 * The scope bar: Admin\BuilderPanel::scopes(), optionally bundled with initial console metadata (`bundle=1`).
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 */
	public function scopes( $request ): \WP_REST_Response {
		if ( \ZeroLingua\PrintedSweep\PrintedSweep::active( $this->registry ) ) {
			\ZeroLingua\PrintedSweep\PrintedSweep::arm();
		}
		$data = $this->repaint->withRepaint( $request, \ZeroLingua\Admin\BuilderPanel::scopes( $this->hub ) );
		if ( filter_var( $request->get_param( 'bundle' ), FILTER_VALIDATE_BOOLEAN ) ) {
			$data['bundle'] = $this->scopesBundle();
		}
		return new \WP_REST_Response( $data );
	}

	/**
	 * Initial console metadata bundled into `/scopes?bundle=1`, gated per caller like each individual route.
	 *
	 * @return array<string,mixed>
	 */
	private function scopesBundle(): array {
		$bundle = array();
		if ( Authz::translator() ) {
			if ( null !== $this->review_queue ) {
				$bundle['review'] = $this->review_queue->count();
			}
			$bundle['siteIdentity'] = $this->hub->siteIdentity();
		}
		if ( null !== $this->tombstones ) {
			$tombstones = $this->tombstones->countForBundle();
			if ( null !== $tombstones ) {
				$bundle['tombstones'] = $tombstones;
			}
		}
		if ( Authz::siteWide() ) {
			$at               = TranslationRows::databaseNow();
			$bundle['shared'] = $this->hub->pillItems( 'shared', 0, 30, '' ) + array( 'at' => $at );
		}
		return $bundle;
	}

	public function siteIdentity(): \WP_REST_Response {
		return rest_ensure_response( $this->hub->siteIdentity() );
	}

	/**
	 * Update the SOURCE site name / tagline (the WP options) from the panel's identity cards.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 */
	public function saveSiteIdentity( $request ): \WP_REST_Response {
		$raw_field = $request->get_param( 'field' );
		$raw_value = $request->get_param( 'value' );
		$field     = is_scalar( $raw_field ) ? (string) $raw_field : '';
		$value     = trim( sanitize_text_field( is_scalar( $raw_value ) ? (string) $raw_value : '' ) );
		if ( '' === $value ) {
			// Emptying the name/tagline would drop its card entirely — that is a
			// WP Settings decision, not an inline-edit one.
			return rest_ensure_response( array( 'error' => __( 'The value cannot be empty — clear it in WP Settings → General if you really mean to.', 'zero-lingua' ) ) + $this->hub->siteIdentity() );
		}
		update_option( 'name' === $field ? 'blogname' : 'blogdescription', $value );
		return rest_ensure_response( $this->hub->siteIdentity() );
	}

	/** @param \WP_REST_Request<array<string,mixed>> $request */
	public function search( $request ): \WP_REST_Response {
		$raw_q = $request->get_param( 'q' );
		return rest_ensure_response(
			$this->hub->searcher()->search( sanitize_text_field( is_scalar( $raw_q ) ? (string) $raw_q : '' ) )
		);
	}

	/** @param \WP_REST_Request<array<string,mixed>> $request */
	public function resync( $request ): \WP_REST_Response {
		// The document the permission callback vetted — the body's post_id may name a
		// revision of it or a retired copy (ResyncTarget).
		$raw_pid = $request->get_param( self::RESYNC_TARGET_PARAM );
		$post_id = is_numeric( $raw_pid ) ? (int) $raw_pid : 0;
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return rest_ensure_response( array( 'error' => __( 'Post not found', 'zero-lingua' ) ) );
		}

		$this->collector->onSave( $post_id, $post );
		( new \ZeroLingua\Seo\MetaCollector( $this->extractor, $this->tm ) )->onSave( $post_id, $post );
		foreach ( $this->extractor->componentRefs( array_values( parse_blocks( (string) $post->post_content ) ) ) as $ref ) {
			$component = get_post( $ref );
			if ( $component ) {
				$this->collector->onSave( $ref, $component );
			}
		}
		$this->routes->onSave( $post_id, $post );
		// What its loops show, measured again and stored on it (decision 16): the panel opening in
		// the builder re-measures, as the repaint below has always done for its flag.
		( new LoopShown() )->measure( $post_id );

		// `items` patches rows on screen; `context` re-seats the panel when Etch swapped the
		// document in place (same builder as BuilderPanel). `post_id` says which document
		// was rescanned.
		return rest_ensure_response(
			array(
				'items'   => $this->repaint->withShowing( $this->repaint->repaint( $post_id ) ),
				'context' => $this->hub->currentContext( $post_id ),
				'post_id' => $post_id,
			)
		);
	}

	// The four authorization predicates (canTranslateHash / canApproveHash /
	// canApproveOwnerless / canPublishPost) live in Security\Authz — one
	// injectable module answering the routes, the panel bootstrap, the metabox
	// and the tests alike. The tiers' written law moved with them.

}
