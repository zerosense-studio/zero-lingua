<?php
/**
 * REST routes for the MCP surface (`/mcp/*`: site-status, pending-overview, list-items, item-strings,
 * save-translations, approve-item, approve-set, translate-set, queue-status, keep-original, settings).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Abilities\SettingsMap;
use ZeroLingua\Admin\Hub;
use ZeroLingua\Admin\Settings;
use ZeroLingua\AI\AiSettings;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Security\RateLimit;
use ZeroLingua\Security\Authz;
use ZeroLingua\Frontend\LoopTranslator;
use ZeroLingua\License\License;
use ZeroLingua\Selector\Selector;
use ZeroLingua\Selector\SetRoutes;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Status;

final class McpRoutes {

	/**
	 * Bounds for the pending-overview scan: per-item completeness is two count
	 * queries per language, and posts additionally parse their content once, so
	 * an unbounded scan on a big site is a self-inflicted denial of service. The
	 * response says what was scanned vs what exists (`complete`), so a capped
	 * answer is partial, never silently wrong.
	 */
	private const OVERVIEW_POSTS_PER_TYPE = 100;
	private const OVERVIEW_STRINGS_CAP    = 500;

	public function __construct(
		private readonly PanelRoutes $panel,
		private readonly PanelItemRoutes $items,
		private readonly PanelSaveRoutes $save,
		private readonly PanelApprovalRoutes $approval,
		private readonly License $license,
		private readonly Hub $hub,
		private readonly Status $status,
		private readonly LoopTranslator $loops,
		private readonly StringMembership $membership,
		// The SAME instance Status holds — the status primer is per object, so
		// priming a fresh TranslationMemory here would seed a map nobody reads.
		// Plugin::boot() builds exactly one and hands it to both.
		private readonly TranslationMemory $tm,
		// The selector's verbs: the three set tools are THEIR handlers behind this
		// namespace's licence gate, the way every other tool here is a panel handler.
		// Optional so a caller that builds this class for pending-overview alone
		// (tests/scale-check.php) does not have to wire the selector; Plugin always does.
		private readonly ?SetRoutes $sets = null,
		// get_settings / update_settings (L27841): the panel's Settings and the Registry it holds,
		// so a brief written here is the one its snapshot reads back. Without them, no route.
		private readonly ?Settings $settings = null,
		private readonly ?Registry $registry = null
	) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		$ns        = 'zero-lingua/v1';
		$can_tr    = static fn() => Authz::translator();
		$opt_str   = array( 'type' => 'string', 'default' => '' );
		$add       = function ( string $method, string $path, callable $cb, callable $perm, array $args = array() ) use ( $ns ): void {
			if ( '' === $path || '0' === $path ) {
				return;
			}
			$def = array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $this->gate( $perm ) );
			if ( array() !== $args ) {
				$def['args'] = $args;
			}
			register_rest_route( $ns, $path, $def );
		};

		$add( 'GET', '/mcp/site-status', array( $this, 'siteStatus' ), $can_tr );
		$add( 'GET', '/mcp/pending-overview', array( $this, 'pendingOverview' ), $can_tr );
		$add( 'GET', '/mcp/list-items', array( $this->panel, 'pill' ), $can_tr, array( 'type' => array( 'required' => true, 'type' => 'string' ), 'offset' => array( 'type' => 'integer', 'default' => 0 ), 'limit' => array( 'type' => 'integer', 'default' => 30 ), 'search' => $opt_str, 'kinds' => $opt_str, 'taxonomies' => $opt_str ) );
		$add( 'GET', '/mcp/item-strings', array( $this, 'itemStrings' ), array( $this->items, 'canReadItemReq' ), array( 'id' => array( 'required' => true, 'type' => 'string' ), 'kind' => array( 'type' => 'string', 'default' => 'post' ), 'lang' => $opt_str, 'status' => $opt_str, 'offset' => array( 'type' => 'integer', 'default' => 0 ), 'limit' => array( 'type' => 'integer', 'default' => 0 ) ) );
		$add(
			'POST',
			'/mcp/save-translations',
			array( $this->save, 'saveTranslations' ),
			function ( $request ) {
				// MCP saves use the per-hash gate only and strip human-only flags.
				$request->set_param( 'post_id', 0 );
				$entries = $request->get_param( 'entries' );
				if ( is_array( $entries ) ) {
					foreach ( $entries as &$entry ) {
						if ( is_array( $entry ) ) {
							unset( $entry['cleared'], $entry['set_aside'], $entry['clear'], $entry['slot'], $entry['edges'], $entry['kept'] );
						}
					}
					unset( $entry );
					$request->set_param( 'entries', $entries );
				}
				return $this->save->canSaveTranslationsReq( $request );
			},
			array( 'lang' => array( 'type' => 'string', 'default' => '', 'validate_callback' => array( $this->panel, 'validateLang' ) ), 'entries' => array( 'required' => true, 'type' => 'array', 'maxItems' => PanelRoutes::MAX_BATCH ) )
		);
		$add( 'POST', '/mcp/approve-item', array( $this->approval, 'approve' ), array( $this->approval, 'canApproveReq' ), array( 'post_id' => array( 'required' => true, 'type' => 'integer' ), 'lang' => array( 'required' => true, 'type' => 'string', 'validate_callback' => array( $this->panel, 'validateLang' ) ) ) );

		if ( null !== $this->settings && null !== $this->registry ) {
			$add( 'GET', '/mcp/settings', array( $this, 'getSettings' ), $can_tr, array( 'only' => array( 'type' => array( 'array', 'string' ), 'items' => array( 'type' => 'string' ) ), 'sample' => array( 'type' => 'boolean', 'default' => false ) ) );
			$add( 'POST', '/mcp/settings', array( $this, 'updateSettings' ), static fn() => current_user_can( 'manage_options' ) ? true : new \WP_Error( 'rest_forbidden', __( 'Only an administrator changes the writing style.', 'zero-lingua' ), array( 'status' => 403 ) ), array( 'patch' => array( 'required' => true, 'type' => 'object' ), 'dry_run' => array( 'type' => 'boolean', 'default' => false ) ) );
		}

		$sets = $this->sets;
		if ( null === $sets ) {
			return;
		}
		$verb = array( 'selector' => array( 'default' => null ), 'dry_run' => array( 'type' => 'boolean', 'default' => false ), 'cursor' => $opt_str );
		$add( 'POST', '/mcp/approve-set', array( $sets, 'approve' ), array( $sets, 'canApproveReq' ), $verb );
		$add(
			'POST',
			'/mcp/translate-set',
			array( $this, 'translateSet' ),
			static function ( $request ) use ( $sets ) {
				// An agent is AI (L26885): its `force` spares what a person wrote or locked (`spare`, L25389).
				$request->set_param( 'spare', true );
				return $sets->canTranslateReq( $request );
			},
			$verb + array( 'force' => array( 'type' => 'boolean', 'default' => false ) )
		);
		$add( 'GET', '/mcp/queue-status', array( $sets, 'job' ), array( $sets, 'canReadReq' ), array( 'id' => $opt_str ) );
		// «Keep original» (zl_strings.locked) for an agent (L26273).
		$add( 'POST', '/mcp/keep-original', array( $sets, 'lock' ), array( $sets, 'canLockReq' ), $verb + array( 'locked' => array( 'type' => 'boolean', 'default' => true ) ) );
	}

	/**
	 * item_strings for MCP: optional lang narrowing, status filter and pagination over the panel twin.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function itemStrings( $request ) {
		$raw_lang   = $request->get_param( 'lang' );
		$raw_status = $request->get_param( 'status' );
		$raw_offset = $request->get_param( 'offset' );
		$raw_limit  = $request->get_param( 'limit' );
		$lang       = sanitize_key( is_scalar( $raw_lang ) ? (string) $raw_lang : '' );
		$status     = sanitize_key( is_scalar( $raw_status ) ? (string) $raw_status : '' );
		$offset     = max( 0, is_numeric( $raw_offset ) ? (int) $raw_offset : 0 );
		$limit      = max( 0, min( 200, is_numeric( $raw_limit ) ? (int) $raw_limit : 0 ) );
		if ( '' !== $status && ! in_array( $status, array( 'all', 'untranslated', 'draft', 'needs_review', 'pending' ), true ) ) {
			return new \WP_Error( 'zl_invalid_status', __( 'status must be all, untranslated, draft, needs_review or pending.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		if ( '' !== $status && 'all' !== $status && '' === $lang ) {
			return new \WP_Error( 'zl_lang_required', __( 'Specify lang when filtering item_strings by status.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$res  = $this->items->itemStrings( $request );
		$data = $res->get_data();
		if ( ! is_array( $data ) || ! isset( $data['strings'] ) || ! is_array( $data['strings'] ) ) {
			return $res;
		}
		$rows = array();
		foreach ( $data['strings'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( '' !== $status && 'all' !== $status ) {
				$text   = trim( (string) ( ( $row['translations'] ?? array() )[ $lang ] ?? '' ) );
				$review = (string) ( ( $row['meta'] ?? array() )[ $lang ]['review'] ?? '' );
				$skip   = ! empty( $row['locked'] ) || ! empty( $row['machine'] ) || ( (string) ( $row['written'] ?? '' ) === $lang );
				$untr   = ! $skip && '' === $text;
				$draft  = empty( $row['locked'] ) && '' !== $text && TranslationMemory::REVIEW_APPROVED !== $review;
				$keep   = match ( $status ) {
					'untranslated'          => $untr,
					'draft', 'needs_review' => $draft,
					'pending'               => $untr || $draft,
				};
				if ( ! $keep ) {
					continue;
				}
			}
			if ( '' !== $lang ) {
				if ( isset( $row['translations'] ) && is_array( $row['translations'] ) ) {
					$row['translations'] = array_intersect_key( $row['translations'], array( $lang => true ) );
				}
				if ( isset( $row['meta'] ) && is_array( $row['meta'] ) ) {
					$row['meta'] = array_intersect_key( $row['meta'], array( $lang => true ) );
				}
			}
			$rows[] = $row;
		}
		$total = count( $rows );
		if ( $limit > 0 || $offset > 0 ) {
			$page_limit       = $limit > 0 ? $limit : 50;
			$rows             = array_slice( $rows, $offset, $page_limit );
			$data['offset']   = $offset;
			$data['limit']    = $page_limit;
			$data['has_more'] = ( $offset + count( $rows ) ) < $total;
		} else {
			$data['has_more'] = false;
		}
		$data['strings'] = $rows;
		$data['total']   = $total;
		return rest_ensure_response( $data );
	}

	/**
	 * translate_set for MCP: fail fast with a clear guidance error when no AI provider is configured.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function translateSet( $request ) {
		if ( ! ( new AiSettings() )->hasKey() ) {
			return new \WP_Error(
				'no_ai_provider',
				__( 'No AI provider is configured on this site. Translate the strings directly yourself and save them with save_translations instead.', 'zero-lingua' ),
				array( 'status' => 422 )
			);
		}
		return null === $this->sets ? rest_ensure_response( array() ) : $this->sets->translate( $request );
	}

	/**
	 * get_settings: the writing style for any translator, every readable group for an administrator.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function getSettings( $request ): \WP_REST_Response {
		$only       = $request->get_param( 'only' );
		$only       = is_string( $only ) ? explode( ',', $only ) : $only;
		$only       = is_array( $only ) && array() !== $only ? array_values( array_filter( array_map( 'trim', array_map( 'strval', $only ) ) ) ) : null;
		$is_admin   = current_user_can( 'manage_options' );
		$scopes     = class_exists( \ZeroLingua\McpRemote\OAuth::class, false ) ? \ZeroLingua\McpRemote\OAuth::activeScope() : null;
		$can_update = $is_admin && ( null === $scopes || in_array( \ZeroLingua\McpRemote\OAuth::SCOPE_CONFIGURE, $scopes, true ) );
		return rest_ensure_response( null === $this->settings ? array() : SettingsMap::read( $this->settings, $is_admin, $only, (bool) $request->get_param( 'sample' ), $this->tm, $can_update ) );
	}

	/**
	 * update_settings: a merge patch of the five writable settings, validated whole before a write.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function updateSettings( $request ) {
		$rate = RateLimit::check( 'settings' );
		if ( is_wp_error( $rate ) ) {
			return $rate;
		}
		if ( null === $this->settings || null === $this->registry ) {
			return rest_ensure_response( array() );
		}
		$raw_patch = $request->get_param( 'patch' );
		$patch     = array();
		if ( is_array( $raw_patch ) ) {
			foreach ( $raw_patch as $k => $v ) {
				if ( is_string( $k ) ) {
					$patch[ $k ] = $v;
				}
			}
		}
		return rest_ensure_response( SettingsMap::update( $this->settings, $this->registry, new AiSettings(), $patch, (bool) $request->get_param( 'dry_run' ) ) );
	}

	/**
	 * Status::label()'s counts folded into the panel's words — Hub::word()'s mapping:
	 * partial is in_progress, untranslated and none are both not_translated.
	 *
	 * @param array{translated:int,needs_review:int,partial:int,untranslated:int,none:int} $items
	 * @return array<string,int> Selector::WORDS order
	 */
	public static function words( array $items ): array {
		return array(
			Selector::WORDS[0] => (int) $items['translated'],
			Selector::WORDS[1] => (int) $items['needs_review'],
			Selector::WORDS[2] => (int) $items['partial'],
			Selector::WORDS[3] => (int) $items['untranslated'], // `none` is nothing to translate: in no word (Hub::word())
		);
	}

	/**
	 * Wrap a panel twin's permission callback with the Pro license gate, checked FIRST: a locked install answers
	 * 403 `license_required` uniformly (no capability probing).
	 *
	 * @param callable $twin The panel twin's authorization, unchanged.
	 */
	private function gate( callable $twin ): callable {
		return function ( $request ) use ( $twin ) {
			if ( ! $this->license->unlocked() ) {
				return new \WP_Error(
					'license_required',
					/* translators: %1$s: where the license is entered, such as «Open console → settings → license & privacy»; %2$s: its address */
					sprintf( __( 'The MCP surface is part of Zerø Lingua Pro. Activate a license in %1$s (%2$s); the free manual tooling keeps working without one.', 'zero-lingua' ), \ZeroLingua\Admin\SettingsTabs::path( 'license' ), \ZeroLingua\Admin\SettingsTabs::url( 'license' ) ),
					array( 'status' => 403 )
				);
			}
			return $twin( $request );
		};
	}

	/**
	 * The site's translation shape in one call: source language, every target
	 * language with its per-language `live` flag (the single visibility switch —
	 * offline languages 302 to source), reusing the panel's own chip builder so
	 * agent and panel can never describe the same site differently.
	 */
	public function siteStatus(): \WP_REST_Response {
		return rest_ensure_response(
			array(
				'source'    => $this->hub->sourceLang(),
				'languages' => $this->hub->languages(),
			)
		);
	}

	/**
	 * Per-language pending counts across the pill universe (MCP only: an agent's first
	 * question is «what's left, where?»): strings {total, translated, approved} and items by
	 * Status::label() word, over pill post types, JSON loops and the orphan pool (bounded;
	 * `scanned.complete` false when a bound was hit).
	 */
	public function pendingOverview(): \WP_REST_Response {
		// Hash sets first, then count per language — postHashes() parses content,
		// so the parse must happen once per item, not once per item per language.
		$sets        = array();
		$posts_seen  = 0;
		$posts_total = 0;
		$site_wide   = Authz::siteWide();
		$post_types  = array_values( array_filter( $this->hub->searcher()->searchTypes(), array( Authz::class, 'listsScope' ) ) );
		// The SELECTs WordPress ran to pick the posts, kept so the status primer can
		// derive its hash set from the very same rows instead of being handed one —
		// see TranslationMemory::primeStatusForScan(). SQL_CALC_FOUND_ROWS is stripped
		// because found_posts is already read below and a nested count would overwrite
		// it.
		$post_queries = array();
		$scanned      = array();
		foreach ( $post_types as $type ) {
			$query = new \WP_Query(
				Authz::listQuery(
					array(
						'post_type'      => $type,
						'post_status'    => 'publish',
						'posts_per_page' => self::OVERVIEW_POSTS_PER_TYPE,
						'fields'         => 'ids',
						'orderby'        => 'title',
						'order'          => 'ASC',
					)
				)
			);
			$post_queries[] = str_replace( 'SQL_CALC_FOUND_ROWS ', '', (string) $query->request );
			foreach ( $query->posts as $pid ) {
				$scanned[] = $pid instanceof \WP_Post ? $pid->ID : (int) $pid;
			}
			$posts_seen  += count( $query->posts );
			$posts_total += (int) $query->found_posts;
		}
		// THE SCAN IS READ BY SET, NOT BY POST. postHashes() parses one post at a time
		// and completenessOf() measures one set at a time, and under both sit per-post
		// reads: the post row, its meta, the seam's rows, and the lock and the source
		// text of its hashes. Primed here, the number of statements does not depend on
		// how many posts the scan holds; what each reader answers is untouched.
		$derivable = array() !== $post_queries
			&& array() === array_filter( $post_queries, static fn( string $sql ): bool => '' === trim( $sql ) );
		$this->status->primeForPosts( $scanned );
		foreach ( $scanned as $pid ) {
			// The post id rides along so completenessOf() can drop SEO meta left
			// by a deactivated plugin, exactly as the panel and the chip do. An
			// agent reading a debt the UI does not show is the same defect as two
			// UI surfaces disagreeing.
			$sets[] = array( 'hashes' => $this->status->postHashes( $pid ), 'post' => $pid );
		}

		$loop_list = $site_wide ? $this->loops->loopList() : array();
		foreach ( $loop_list as $loop ) {
			// Loops are not posts: no meta, so no orphan SEO to drop.
			$sets[] = array( 'hashes' => array_keys( $this->loops->loopUnits( (string) $loop['id'] ) ), 'post' => 0 );
		}

		// The SAME pool the panel shows, exclusions included, only for siteWide() callers.
		$claimed       = $site_wide ? $this->hub->claimedElsewhere() : array();
		$orphans       = $site_wide ? $this->membership->orphans( 0, self::OVERVIEW_STRINGS_CAP, '', $claimed ) : array( 'items' => array() );
		$orphan_hashes = array_map( static fn( $row ) => (string) $row['hash'], (array) $orphans['items'] );

		// One status query per language: prime every hash first, so completenessOf()
		// stays the single arithmetic. The set is DERIVED from the scan's SELECTs
		// (primeStatusForScan()), not listed; the literal list is the fallback when a
		// WP_Query never reached SQL (`posts_pre_query` short-circuit).
		$overview_hashes = $orphan_hashes;
		foreach ( $sets as $set ) {
			foreach ( (array) $set['hashes'] as $h ) {
				$overview_hashes[] = (string) $h;
			}
		}
		$overview_hashes = array_values( array_unique( array_filter( $overview_hashes ) ) );
		// completenessOf()'s lock and machine memos, for every scanned post's hashes at
		// once — derived from the scan like the status primer below, or from the
		// literal union when the scan never reached SQL.
		if ( $derivable ) {
			$this->status->primeCompletenessForScan( $post_queries, $overview_hashes );
		} else {
			$this->status->primeCompleteness( $overview_hashes );
		}
		foreach ( $this->hub->languages() as $chip ) {
			if ( $derivable ) {
				$this->tm->status()->primeStatusForScan( $post_queries, $post_types, (string) $chip['code'] );
			} else {
				$this->tm->status()->primeStatus( $overview_hashes, (string) $chip['code'] );
			}
		}

		$languages = array();
		foreach ( $this->hub->languages() as $chip ) {
			$code    = (string) $chip['code'];
			$strings = array( 'total' => 0, 'translated' => 0, 'approved' => 0 );
			$items   = array( 'translated' => 0, 'needs_review' => 0, 'partial' => 0, 'untranslated' => 0, 'none' => 0 );
			foreach ( $sets as $set ) {
				$c = $this->status->completenessOf( $set['hashes'], $code, $set['post'] );
				$strings['total']      += $c['total'];
				$strings['translated'] += $c['translated'];
				$strings['approved']   += $c['approved'];
				$lbl = Status::label( $c );
				if ( isset( $items[ $lbl ] ) ) {
					++$items[ $lbl ];
				}
			}
			// Orphan strings are single-hash items, so ONE aggregate count per pool
			// answers both levels: an approved string is a 'translated' item, a
			// translated-not-approved one is 'needs_review' (serving is
			// approved-only for every kind).
			$oc = $this->status->completenessOf( $orphan_hashes, $code );
			$strings['total']        += $oc['total'];
			$strings['translated']   += $oc['translated'];
			$strings['approved']     += $oc['approved'];
			$items['translated']     += $oc['approved'];
			$items['needs_review']   += $oc['translated'] - $oc['approved'];
			$items['untranslated']   += $oc['total'] - $oc['translated'];

			$languages[] = array(
				'code'    => $code,
				'name'    => $chip['name'],
				'live'    => $chip['live'],
				'strings' => $strings,
				'items'   => $items,
				// THE PANEL'S WORDS for the same items (the selector's decision 4):
				// beside Status::label()'s, never instead — an agent reading `items` keeps
				// reading it.
				'words'   => self::words( $items ),
			);
		}

		$strings_total = $site_wide ? $this->membership->countOrphans( $claimed ) : 0;
		return rest_ensure_response(
			array(
				'languages' => $languages,
				'scanned'   => array(
					'posts'         => $posts_seen,
					'posts_total'   => $posts_total,
					'loops'         => count( $loop_list ),
					'strings'       => count( $orphan_hashes ),
					'strings_total' => $strings_total,
					'complete'      => $posts_seen >= $posts_total && count( $orphan_hashes ) >= $strings_total,
				),
			)
		);
	}
}
