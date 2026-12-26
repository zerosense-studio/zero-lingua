<?php
/**
 * REST routes for the in-builder Settings view (settings snapshot, languages, AI settings, glossary,
 * automation, prefixes, x-default, hreflang, keep-data, HTML seam, site options, URL bases, import).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Admin\Settings;
use ZeroLingua\AI\AiSettings;
use ZeroLingua\AI\Glossary;
use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\IO\TranslationIo;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Seam\Mode;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;

final class SettingsRoutes {

	use ValidatesLang;

	public function __construct(
		private readonly Settings $settings,
		private readonly AiSettings $ai_settings,
		private readonly Glossary $glossary,
		private readonly TranslationIo $io,
		private readonly Authz $authz
	) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		$ns      = 'zero-lingua/v1';
		$can_cfg = static fn() => current_user_can( 'manage_options' );
		$req_str = array( 'required' => true, 'type' => 'string' );
		$opt_str = array( 'type' => 'string', 'default' => '' );
		$add     = static function ( string $path, callable $cb, array $args = array(), ?callable $perm = null, string $method = 'POST' ) use ( $ns, $can_cfg ): void {
			if ( '' === $path || '0' === $path ) {
				return;
			}
			$def = array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $perm ?? $can_cfg );
			if ( array() !== $args ) {
				$def['args'] = $args;
			}
			register_rest_route( $ns, $path, $def );
		};

		$add( '/settings', array( $this, 'getSettings' ), array(), null, 'GET' );
		$add( '/languages', array( $this, 'saveLanguages' ), array( 'languages' => array( 'required' => true, 'type' => 'array', 'items' => array( 'type' => 'object' ) ), 'default' => $req_str ) );
		$add( '/languages/add', array( $this, 'addLanguage' ), array( 'code' => $req_str, 'prefix' => $opt_str ) );
		$add( '/languages/remove', array( $this, 'removeLanguage' ), array( 'code' => $req_str ) );
		$add( '/languages/live', array( $this, 'setLanguageLive' ), array( 'code' => $req_str, 'live' => array( 'required' => true, 'type' => 'boolean' ) ), fn(): bool => $this->authz->canApproveOwnerless() );
		$add( '/languages/locale', array( $this, 'setLanguageLocale' ), array( 'code' => $req_str, 'locale' => $req_str ) );
		// The source language itself (L26709): it rewrites WordPress' language, so the same wall.
		$add( '/languages/source', fn( $request ) => rest_ensure_response( $this->settings->setSourceLanguage( (string) $request->get_param( 'code' ) ) ), array( 'code' => $req_str ) );
		$add( '/languages/fallback', fn( $request ) => rest_ensure_response( $this->settings->setLanguageFallback( (string) $request->get_param( 'code' ), (string) $request->get_param( 'fallback' ) ) ), array( 'code' => $req_str, 'fallback' => $opt_str ) );
		$add( '/languages/brief', array( $this, 'setLanguageBrief' ), array( 'code' => $req_str, 'formality' => array( 'type' => 'string' ), 'tone' => array( 'type' => 'string' ) ) );
		$add( '/languages/hreflang', array( $this, 'setLanguageHreflang' ), array( 'code' => $req_str, 'hreflang' => $opt_str ) );
		$add( '/ai-settings', array( $this, 'saveAi' ) );
		$add( '/test-connection', array( $this, 'testConnection' ) );
		$add( '/ai-models', array( $this, 'aiModels' ), array( 'refresh' => array( 'type' => 'boolean', 'default' => false ), 'provider' => array( 'type' => 'string', 'default' => '' ) ) );
		$add( '/glossary', array( $this, 'saveGlossary' ), array( 'glossary' => $opt_str ) );

		// Kept verbatim for AuthzReviewerTest static contract check.
		register_rest_route(
			$ns,
			'/glossary/add',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'addGlossaryTerm' ),
				'permission_callback' => $can_cfg,
				'args'                => array( 'term' => $req_str, 'lang' => $req_str, 'value' => $req_str ),
			)
		);

		$add( '/keep-data', array( $this, 'saveKeepData' ), array( 'keepData' => array( 'type' => 'boolean', 'default' => false ) ) );

		foreach ( array(
			'/ai-options'       => array( 'batch' => array( 'type' => 'boolean' ) ),
			'/content-options'  => array(
				'visitorApart'   => array( 'type' => 'boolean' ),
				'foreignDefault' => array( 'type' => 'boolean' ),
				'coreBlocks'     => array( 'type' => 'string', 'enum' => \ZeroLingua\Core\SiteOptions::CORE_BLOCKS ),
				'exclusions'     => array( 'type' => 'string' ),
				'liveAnswers'    => array( 'type' => 'boolean' ),
				'liveTexts'      => array( 'type' => 'boolean' ),
				'neverFields'    => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ), // fields never translated (L26612)
				'langFields'     => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
				'originalOnly'   => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ), // Seo\OriginalOnly
			),
			'/reviewer-options' => array( 'reviewerTypes' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ) ),
			'/switcher-options' => array( 'browserBar' => array( 'type' => 'boolean' ), 'returnBar' => array( 'type' => 'boolean' ), 'switcher' => array( 'type' => 'object' ) ),
			'/privacy-options'  => array( 'updateStats' => array( 'type' => 'boolean' ), 'fonts' => array( 'type' => 'boolean' ) ),
			'/agents-options'   => array( 'mcpRemote' => array( 'type' => 'boolean' ), 'abilitiesEnabled' => array( 'type' => 'boolean' ) ),
		) as $route => $args ) {
			$add( $route, array( $this, 'saveSiteOptions' ), $args );
		}

		$add( '/html-seam', array( $this, 'saveHtmlSeam' ), array( 'mode' => array( 'type' => 'string', 'enum' => Mode::MODES ), 'restart' => array( 'type' => 'boolean', 'default' => false ), 'visitorOriginal' => array( 'type' => 'string', 'enum' => \ZeroLingua\Seam\SeeOriginal::MODES ) ) );
		$add(
			'/automation',
			array( $this, 'saveAutomation' ),
			array(
				'autoApproveAi'    => array( 'type' => 'boolean' ),
				'autoApproveTypes' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'autoQueue'        => array( 'type' => 'boolean' ),
				'auto_queue'       => array( 'type' => 'boolean' ),
				'autoQueueTypes'   => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'auto_queue_types' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'queueObserved'    => array( 'type' => 'boolean' ),
			)
		);
		$add( '/default-prefix', array( $this, 'saveDefaultPrefix' ), array( 'defaultPrefixed' => array( 'type' => 'boolean', 'default' => false ) ) );
		$add( '/x-default', array( $this, 'saveXDefault' ), array( 'xDefault' => $opt_str ) );
		$add( '/switcher-query', array( $this, 'saveSwitcherQuery' ), array( 'params' => $opt_str ) );
		$add( '/url-bases', array( $this, 'saveUrlBases' ), array( 'kinds' => array( 'required' => true, 'type' => 'object' ) ) );
		$add( '/url-bases/preview', array( $this, 'previewUrlBases' ), array( 'kinds' => array( 'required' => true, 'type' => 'object' ) ) );
		$add( '/import', array( $this, 'importFile' ), array( 'content' => $req_str, 'format' => array( 'type' => 'string', 'default' => 'auto' ), 'filename' => $opt_str, 'lang' => array( 'type' => 'string', 'default' => '', 'validate_callback' => array( $this, 'validateLang' ) ) ) );

		register_rest_route(
			$ns,
			'/style-pack',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'exportStylePack' ),
					'permission_callback' => $can_cfg,
					'args'                => array( 'includeShared' => array( 'type' => 'boolean' ), 'include_shared' => array( 'type' => 'boolean' ) ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'importStylePack' ),
					'permission_callback' => $can_cfg,
					'args'                => array( 'pack' => array( 'required' => true ), 'dry_run' => array( 'type' => 'boolean' ), 'dryRun' => array( 'type' => 'boolean' ), 'overwrite' => array( 'type' => 'boolean', 'default' => false ) ),
				),
			)
		);

		$add( '/option-texts', array( $this, 'saveOptionTexts' ) );
		$add( '/lang-hosts', array( $this, 'saveLangHosts' ), array( 'hosts' => array( 'type' => 'object' ), 'langHosts' => array( 'type' => 'object' ), 'currencies' => array( 'type' => 'object' ), 'langCurrencies' => array( 'type' => 'object' ) ) );
	}

	public function getSettings(): \WP_REST_Response {
		return rest_ensure_response( $this->withWpAi( $this->settings->snapshot() ) );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function saveUrlBases( $request ) {
		return rest_ensure_response( $this->settings->saveUrlBasesByKind( self::map( $request->get_param( 'kinds' ) ) ) );
	}

	/** @param \WP_REST_Request $request */
	public function previewUrlBases( $request ): \WP_REST_Response {
		return rest_ensure_response( $this->settings->previewUrlBases( self::map( $request->get_param( 'kinds' ) ) ) );
	}

	/** @param \WP_REST_Request $request */
	public function saveLanguages( $request ): \WP_REST_Response {
		$rows = (array) $request->get_param( 'languages' );
		$out  = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$code = is_scalar( $row['code'] ?? null ) ? Registry::sanitizeCode( (string) $row['code'] ) : '';
			if ( '' === $code ) {
				continue;
			}
			$prefix       = is_scalar( $row['prefix'] ?? null ) ? (string) $row['prefix'] : $code;
			$out[ $code ] = array(
				'prefix'  => sanitize_title( $prefix ),
				'enabled' => ! empty( $row['enabled'] ),
			);
		}
		$raw_default = $request->get_param( 'default' );
		$refused     = $this->settings->saveLanguages( $out, is_scalar( $raw_default ) ? (string) $raw_default : '' );
		return rest_ensure_response( $this->settings->snapshot() + ( '' !== $refused ? array( 'refused' => $refused ) : array() ) );
	}

	/** @param \WP_REST_Request $request */
	public function addLanguage( $request ): \WP_REST_Response {
		$added = $this->settings->addLanguage( self::str( $request->get_param( 'code' ) ), self::str( $request->get_param( 'prefix' ) ) );
		return rest_ensure_response( $this->settings->snapshot() + array( 'added' => $added ) );
	}

	/** @param \WP_REST_Request $request */
	public function removeLanguage( $request ): \WP_REST_Response {
		$removed = $this->settings->removeLanguage( self::str( $request->get_param( 'code' ) ) );
		if ( ! $removed ) {
			return rest_ensure_response( array( 'removed' => false, 'message' => __( 'Cannot remove the source language.', 'zero-lingua' ) ) );
		}
		return rest_ensure_response( $this->settings->snapshot() );
	}

	/**
	 * Toggle a language's public live/offline state — the single per-language
	 * visibility switch (go live / take offline). Returns a fresh snapshot.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function setLanguageLive( $request ): \WP_REST_Response {
		$raw_code = self::str( $request->get_param( 'code' ) );
		$code     = sanitize_key( $raw_code );
		$live     = (bool) $request->get_param( 'live' );
		$was      = ( new \ZeroLingua\Lang\Registry() )->isLive( $code );
		$snapshot = $this->settings->setLanguageLive( $raw_code, $live );
		// «PUBLISH» IS UNDOABLE FROM ITS OWN ANSWER (decision 12): when the
		// switch actually moved, the answer carries the token that moves it back — the
		// snapshot PanelUndoRoutes::undo() already restores (`live`), filed here instead of
		// by a separate `/undo-snapshot`. A refused or idle switch has nothing to undo.
		$moved            = ! isset( $snapshot['refused'] ) && $was !== ( new \ZeroLingua\Lang\Registry() )->isLive( $code );
		$snapshot['undo'] = $moved ? \ZeroLingua\Selector\UndoLedger::fileSnapshot( array( 'kind' => 'live', 'lang' => $code, 'live' => $was ) ) : null;
		return rest_ensure_response( $snapshot );
	}

	/**
	 * Store a target language's locale (its region) — the panel's per-language
	 * region picker. Refusals ride the snapshot as `refused` (see Settings).
	 *
	 * @param \WP_REST_Request $request
	 */
	public function setLanguageLocale( $request ): \WP_REST_Response {
		$snapshot = $this->settings->setLanguageLocale(
			self::str( $request->get_param( 'code' ) ),
			self::str( $request->get_param( 'locale' ) )
		);
		return rest_ensure_response( $snapshot );
	}

	/**
	 * Store a target language's AI brief (formality and/or tone). Refusals ride the snapshot as `refused`.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function setLanguageBrief( $request ): \WP_REST_Response {
		$code  = Registry::sanitizeCode( self::str( $request->get_param( 'code' ) ) );
		$patch = array();
		if ( null !== $request->get_param( 'formality' ) ) {
			$patch['formality'] = self::str( $request->get_param( 'formality' ) );
		}
		if ( null !== $request->get_param( 'tone' ) ) {
			$patch['tone'] = self::str( $request->get_param( 'tone' ) );
		}
		if ( array() === $patch ) {
			return rest_ensure_response( $this->settings->snapshot() );
		}
		$res = ( new Registry() )->patchBriefs( array( $code => $patch ) );
		if ( ! $res['ok'] ) {
			$msg = (string) ( $res['refused'][0]['message'] ?? __( 'Could not update language brief.', 'zero-lingua' ) );
			return rest_ensure_response( $this->settings->snapshot() + array( 'refused' => $msg ) );
		}
		return rest_ensure_response( $this->settings->snapshot() );
	}

	/**
	 * Store one language's own hreflang code — Settings → URLs & SEO. Refusals ride the
	 * snapshot as `refused` (see Settings).
	 *
	 * @param \WP_REST_Request $request
	 */
	public function setLanguageHreflang( $request ): \WP_REST_Response {
		return rest_ensure_response( $this->settings->setLanguageHreflang( self::str( $request->get_param( 'code' ) ), self::str( $request->get_param( 'hreflang' ) ) ) );
	}

	/** @param \WP_REST_Request $request */
	public function saveAi( $request ): \WP_REST_Response {
		$this->ai_settings->save( self::map( $request->get_param( 'ai' ) ) );
		$snap    = $this->withWpAi( $this->settings->snapshot() );
		$refusal = $this->ai_settings->lastRefusal();
		if ( '' !== $refusal ) {
			$snap['refused'] = $refusal;
		}
		return rest_ensure_response( $snap );
	}

	/**
	 * Attach WordPress Core AI Client status (WP 7.0+) to a settings snapshot without loading WpAi on WP < 7.0.
	 *
	 * @param array<string,mixed> $snapshot
	 * @return array<string,mixed>
	 */
	private function withWpAi( array $snapshot ): array {
		if ( function_exists( 'wp_supports_ai' ) ) {
			return \ZeroLingua\WpAi\WpAiBridge::enrichSnapshot( $snapshot );
		}
		if ( isset( $snapshot['ai'] ) && is_array( $snapshot['ai'] ) ) {
			$snapshot['ai']['wp_ai'] = array( 'supported' => false, 'ready' => false, 'connectors' => array(), 'connectors_url' => '' );
		}
		return $snapshot;
	}

	private function noKeyMessage(): string {
		if ( 'wp' !== $this->ai_settings->provider() ) {
			return \ZeroLingua\AI\AiClient::saidFor( 'no_key' );
		}
		return function_exists( 'wp_supports_ai' ) ? \ZeroLingua\WpAi\WpAiBridge::missingMessage() : __( 'WordPress AI requires WordPress 7.0 or later.', 'zero-lingua' );
	}

	/**
	 * The one door that asks a vendor for its model list (Settings::snapshot() only reads the
	 * cache, so no save or panel boot makes an HTTP call). Asks only when stale(), or on
	 * `refresh: true`. Always answers the full choices map: an old dropdown beats an empty one.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request
	 */
	public function aiModels( $request ): \WP_REST_Response {
		$asked    = self::str( $request->get_param( 'provider' ) );
		$provider = in_array( $asked, AiSettings::PROVIDERS, true ) ? $asked : $this->ai_settings->provider();
		$force    = (bool) $request->get_param( 'refresh' );
		$cause    = '';

		if ( $force || \ZeroLingua\AI\ModelCatalog::stale( $provider ) ) {
			$cause = \ZeroLingua\AI\ModelCatalog::refresh( new \ZeroLingua\AI\AiClient( $this->ai_settings ), $provider );
		}

		return rest_ensure_response(
			array(
				'choices' => \ZeroLingua\AI\ModelCatalog::choices(),
				'cause'   => $cause,
				// The SAME phrase a real failure says (AiClient::saidFor), for the same
				// reason test-connection uses it: two vocabularies for one fault leave
				// the reader wondering whether they have one problem or two.
				'error'   => '' === $cause ? '' : \ZeroLingua\AI\AiClient::saidFor( $cause ),
			)
		);
	}

	/**
	 * Does the engine answer? Through the door actually used (a minimal translation with the configured AiClient),
	 * and in the same words as a real failure (`AiClient::saidFor`), so the button diagnoses what really fails.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function testConnection( $request ): \WP_REST_Response {
		$client = new \ZeroLingua\AI\AiClient( $this->ai_settings );

		// The cheap mode, for the proactive notice: ask for the free model list instead of
		// a translation, cached two minutes (not every tab, not stale after a fix).
		if ( $request->get_param( 'light' ) ) {
			$cached = get_transient( Persisted::ENGINE_PROBE );
			if ( false !== $cached ) {
				$cause = self::str( $cached );
			} else {
				$cause = $this->ai_settings->hasKey() ? $client->probe() : 'no_key';
				set_transient( Persisted::ENGINE_PROBE, $cause, 120 );
			}
			return rest_ensure_response( array(
				// `ok` is null when nothing can be asserted: staying silent is NOT
				// saying all is well, and whoever reads this must be able to tell
				// «fine» from «I don't know». An optimistic `false` here would be a
				// false alarm; a `true`, worse.
				'ok'           => ( '' === $cause ) ? null : false,
				'cause'        => $cause,
				'error'        => ( '' === $cause ) ? '' : ( 'no_key' === $cause ? $this->noKeyMessage() : \ZeroLingua\AI\AiClient::saidFor( $cause ) ),
				'error_detail' => '',
				'light'        => true,
			) );
		}

		if ( ! $this->ai_settings->hasKey() ) {
			return rest_ensure_response( array(
				'ok'           => false,
				'cause'        => 'no_key',
				'error'        => $this->noKeyMessage(),
				'error_detail' => '',
			) );
		}
		// One short, neutral sentence: what is being tested is the PATH, not quality.
		$out = (array) $client->translateBatch( array( 'ok' ), 'Spanish', array(), array(), '', '', 'es' );
		$err = $client->lastError();
		if ( '' !== $err ) {
			$cause = $client->lastCause();
			$extra = array();
			if ( 'bad_model' === $cause ) {
				\ZeroLingua\AI\ModelCatalog::refresh( $client, $this->ai_settings->provider() );
				$extra['choices'] = \ZeroLingua\AI\ModelCatalog::choices();
			}
			return rest_ensure_response( array(
				'ok'           => false,
				'cause'        => $cause,
				'error'        => \ZeroLingua\AI\AiClient::saidFor( $cause ),
				'error_detail' => $err,
			) + $extra );
		}
		$text = $out[0] ?? null;
		if ( null === $text || '' === trim( (string) $text ) ) {
			return rest_ensure_response( array(
				'ok'           => false,
				'cause'        => 'unreadable',
				'error'        => \ZeroLingua\AI\AiClient::saidFor( 'unreadable' ),
				'error_detail' => '',
			) );
		}
		$prov = $this->ai_settings->provider();
		if ( 'deepl' !== $prov && \ZeroLingua\AI\ModelCatalog::stale( $prov ) ) {
			\ZeroLingua\AI\ModelCatalog::refresh( $client, $prov );
		}
		return rest_ensure_response( array( 'ok' => true, 'cause' => '', 'error' => '', 'error_detail' => '', 'choices' => \ZeroLingua\AI\ModelCatalog::choices() ) );
	}

	/** @param \WP_REST_Request<array<string,mixed>> $request */
	public function saveGlossary( $request ): \WP_REST_Response {
		$this->glossary->save( self::str( $request->get_param( 'glossary' ) ) );
		return rest_ensure_response( $this->settings->snapshot() );
	}

	/**
	 * One preferred translation for one term, from the editor's «+ glossary». Merged into the stored text on the
	 * server — see the route's note.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function addGlossaryTerm( $request ): \WP_REST_Response {
		$this->glossary->add(
			self::str( $request->get_param( 'term' ) ),
			self::str( $request->get_param( 'lang' ) ),
			self::str( $request->get_param( 'value' ) )
		);
		return rest_ensure_response( $this->settings->snapshot() );
	}

	/**
	 * Keep (or purge) the data when the plugin is deleted from wp-admin. Returns a
	 * fresh snapshot so the panel repaints from server truth.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function saveKeepData( $request ): \WP_REST_Response {
		return rest_ensure_response( $this->settings->setKeepDataOnUninstall( (bool) $request->get_param( 'keepData' ) ) );
	}

	/**
	 * The HTML seam's switch, or auto's «turn back on». Returns a fresh snapshot (with
	 * `refused` when the mode is not one of the three).
	 *
	 * @param \WP_REST_Request $request
	 */
	public function saveHtmlSeam( $request ): \WP_REST_Response {
		if ( null !== $request->get_param( 'visitorOriginal' ) ) {
			\ZeroLingua\Seam\SeeOriginal::save( self::str( $request->get_param( 'visitorOriginal' ) ) );
			return rest_ensure_response( $this->settings->snapshot() );
		}
		if ( (bool) $request->get_param( 'restart' ) ) {
			return rest_ensure_response( $this->settings->restartHtmlSeam() );
		}
		return rest_ensure_response( $this->settings->setHtmlSeamMode( self::str( $request->get_param( 'mode' ) ) ) );
	}

	/**
	 * Persist the "auto-approve AI" toggles (zl_ai.auto_approve + .auto_approve_types): global, and per post type.
	 * AI output under either lands as REVIEW_AUTO — served, but wearing the «AI, unreviewed» mark.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function saveAutomation( $request ): \WP_REST_Response {
		$public        = array_values( get_post_types( array( 'public' => true ) ) );
		$has_queue     = null !== $request->get_param( 'autoQueue' ) || null !== $request->get_param( 'auto_queue' )
			|| null !== $request->get_param( 'autoQueueTypes' ) || null !== $request->get_param( 'auto_queue_types' );
		$has_observed  = null !== $request->get_param( 'queueObserved' );
		$approve_param = $request->get_param( 'autoApproveAi' );
		$types_param   = $request->get_param( 'autoApproveTypes' );

		if ( null !== $approve_param || ( ! $has_queue && ! $has_observed ) ) {
			$this->ai_settings->setAutoApprove( (bool) $approve_param );
		}
		if ( null !== $types_param || ( ! $has_queue && ! $has_observed ) ) {
			$raw_types = is_array( $types_param ) ? array_filter( $types_param, 'is_scalar' ) : array();
			$types     = array_values( array_intersect( array_map( 'sanitize_key', array_map( 'strval', $raw_types ) ), $public ) );
			$this->ai_settings->setAutoApproveTypes( $types );
		}
		$raw_auto_queue = $request->get_param( 'autoQueue' ) ?? $request->get_param( 'auto_queue' );
		if ( null !== $raw_auto_queue ) {
			$this->ai_settings->setAutoQueue( (bool) $raw_auto_queue );
		}
		$raw_queue_types = $request->get_param( 'autoQueueTypes' ) ?? $request->get_param( 'auto_queue_types' );
		if ( null !== $raw_queue_types ) {
			$filtered = is_array( $raw_queue_types ) ? array_filter( $raw_queue_types, 'is_scalar' ) : array();
			$q_types  = array_values( array_intersect( array_map( 'sanitize_key', array_map( 'strval', $filtered ) ), $public ) );
			$this->ai_settings->setAutoQueueTypes( $q_types );
		}
		if ( $has_observed ) {
			$this->ai_settings->setQueueObserved( (bool) $request->get_param( 'queueObserved' ) );
		}
		return rest_ensure_response(
			array(
				'ok'               => true,
				'autoApproveAi'    => $this->ai_settings->autoApprove(),
				'autoApproveTypes' => $this->ai_settings->autoApproveTypes(),
				'autoQueue'        => $this->ai_settings->autoQueue(),
				'autoQueueTypes'   => $this->ai_settings->autoQueueTypes(),
				'queueObserved'    => $this->ai_settings->queueObserved(),
				'budget'           => \ZeroLingua\AI\Usage::state( $this->ai_settings ),
			)
		);
	}

	/**
	 * Flip the prefixed-default switch: serve the source language under its URL prefix (/en/…) instead of at the
	 * site root. Returns a fresh snapshot so the panel repaints from server truth.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function saveDefaultPrefix( $request ): \WP_REST_Response {
		return rest_ensure_response( $this->settings->setDefaultPrefixed( (bool) $request->get_param( 'defaultPrefixed' ) ) );
	}

	/**
	 * Point hreflang's x-default at a chosen language ('' = the default language, 'none' = emit none). Returns a
	 * fresh snapshot so the panel repaints from server truth.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function saveXDefault( $request ): \WP_REST_Response {
		return rest_ensure_response( $this->settings->saveXDefault( self::str( $request->get_param( 'xDefault' ) ) ) );
	}

	/**
	 * One of the site owner's small switches (Core\SiteOptions). The wire's names are the panel's; the stored ones
	 * are the option's.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function saveSiteOptions( $request ): \WP_REST_Response {
		$map     = array(
			'batch'            => 'ai_batch',
			'visitorApart'     => 'visitor_apart',
			'foreignDefault'   => 'foreign_default',
			'coreBlocks'       => 'core_blocks',
			'exclusions'   => 'seam_exclusions',
			'liveAnswers'  => 'live_answers',
			'liveTexts'    => 'live_texts',
			'updateStats'  => 'update_stats',
			'fonts'        => 'fonts',
			'browserBar'   => 'browser_bar',
			'returnBar'    => 'return_bar',
			'reviewerTypes' => 'reviewer_types',
			'neverFields'   => 'never_fields',
			'langFields'    => 'lang_fields',
			'originalOnly'  => 'original_only',
			'mcpRemote'        => 'mcp_remote',
			'abilitiesEnabled' => 'abilities_enabled',
		);
		$changes = array();
		foreach ( $map as $wire => $key ) {
			if ( null !== $request->get_param( $wire ) ) {
				$changes[ $key ] = $request->get_param( $wire );
			}
		}
		$switcher = $request->get_param( 'switcher' );
		if ( is_array( $switcher ) ) {
			$unfiltered                     = current_user_can( 'unfiltered_html' );
			$changes['switcher']            = \ZeroLingua\Frontend\SwitcherConfig::sanitize( $switcher, $unfiltered );
			$changes['switcher_unfiltered'] = $unfiltered;
		}
		return rest_ensure_response( $this->settings->saveSiteOptions( $changes ) );
	}

	/**
	 * Keep these query parameters on the switcher's links. Returns a fresh snapshot, with
	 * the names the input came to.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function saveSwitcherQuery( $request ): \WP_REST_Response {
		return rest_ensure_response( $this->settings->saveSwitcherQuery( self::str( $request->get_param( 'params' ) ) ) );
	}

	/**
	 * Import a translated file's text (JSON / XLIFF / CSV) from the exchange tab.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function importFile( $request ): \WP_REST_Response {
		$content = self::str( $request->get_param( 'content' ) );
		// Reject oversized payloads before parsing (JSON/XLIFF/CSV all load the whole
		// string into memory). Default 8 MB; filterable for very large catalogs.
		// Surface it through the existing ioerror channel (a 200 the panel's import
		// handler already renders) rather than a bare HTTP error the UI mishandles.
		$max = self::num( Hooks::filter( 'zero_lingua/import_max_bytes', 8 * 1024 * 1024 ) );
		if ( strlen( $content ) > $max ) {
			return rest_ensure_response(
				$this->settings->snapshot() + array(
					'imported' => 0,
					/* translators: %d: the import size limit in MB (filter zero_lingua_import_max_bytes). */
					'ioerror'  => sprintf( __( 'Import is too large (max %d MB).', 'zero-lingua' ), max( 1, (int) round( $max / 1048576 ) ) ),
				)
			);
		}

		$res     = $this->io->import(
			$content,
			self::str( $request->get_param( 'format' ) ),
			self::str( $request->get_param( 'filename' ) ),
			sanitize_key( self::str( $request->get_param( 'lang' ) ) )
		);
		$refused = (int) ( $res['refused'] ?? 0 );
		$locked  = (int) ( $res['locked'] ?? 0 );
		$error   = (string) $res['error'];
		// A NOTE IS NOT AN ERROR: `ioerror` is the panel's FAILURE channel — it stops
		// the import report and keeps the file in the field — so what the import
		// merely has to SAY travels beside it, or a successful import reads as a failure.
		$notes = array();
		if ( $refused > 0 ) {
			$notes[] = sprintf(
				/* translators: %d: number of refused rows */
				_n(
					'%d row was refused by the write guards (placeholders, inline HTML, URL or SEO-template shape) and was not imported.',
					'%d rows were refused by the write guards (placeholders, inline HTML, URL or SEO-template shape) and were not imported.',
					$refused,
					'zero-lingua'
				),
				$refused
			);
		}
		// An agency file (XLIFF, CSV) leaves a LOCKED translation as it was: that is
		// mostly text a person wrote, and the way to take the file's
		// text instead is the same padlock (TranslationIo::landFileUnit).
		if ( $locked > 0 ) {
			$notes[] = sprintf(
				/* translators: %d: number of locked translations the import left alone */
				_n(
					'%d locked translation was left as it was — unlock it to import.',
					'%d locked translations were left as they were — unlock them to import.',
					$locked,
					'zero-lingua'
				),
				$locked
			);
		}
		return rest_ensure_response(
			$this->settings->snapshot() + array(
				'imported' => $res['imported'],
				'refused'  => $refused,
				'locked'   => $locked,
				// NOTES ARE NOT AN ERROR (see above): a parse failure owns `ioerror`.
				'notes'    => $notes,
				// v5 JSON carries the glossary; this is how many lines/pairs it added.
				'glossary' => (int) ( $res['glossary'] ?? 0 ),
				'ioerror'  => $error,
			)
		);
	}

	/** @param \WP_REST_Request $request */
	public function exportStylePack( $request ): \WP_REST_Response {
		$inc = $request->get_param( 'includeShared' ) ?? $request->get_param( 'include_shared' );
		return rest_ensure_response(
			$this->settings->stylePack()->export( null === $inc ? array() : array( 'includeShared' => (bool) $inc ) )
		);
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function importStylePack( $request ) {
		$limited = RateLimit::check( 'settings' );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$max = self::num( Hooks::filter( 'zero_lingua/import_max_bytes', 8 * 1024 * 1024 ) );
		if ( strlen( (string) $request->get_body() ) > $max ) {
			return new \WP_Error( 'pack_too_large', __( 'Style pack exceeds maximum size.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$raw_pack = $request->get_param( 'pack' );
		if ( is_string( $raw_pack ) ) {
			if ( strlen( $raw_pack ) > $max ) {
				return new \WP_Error( 'pack_too_large', __( 'Style pack exceeds maximum size.', 'zero-lingua' ), array( 'status' => 400 ) );
			}
			$raw_pack = json_decode( $raw_pack, true );
		} elseif ( is_array( $raw_pack ) && strlen( (string) wp_json_encode( $raw_pack ) ) > $max ) {
			return new \WP_Error( 'pack_too_large', __( 'Style pack exceeds maximum size.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		if ( ! is_array( $raw_pack ) ) {
			return new \WP_Error( 'invalid_pack', __( 'Style pack must be a valid JSON object.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$dry_run   = (bool) ( $request->get_param( 'dry_run' ) ?? ( $request->get_param( 'dryRun' ) ?? false ) );
		$overwrite = (bool) $request->get_param( 'overwrite' );
		$res       = $this->settings->stylePack()->import( $raw_pack, $dry_run, $overwrite );
		if ( empty( $res['ok'] ) ) {
			return new \WP_Error( self::str( $res['error'] ?? null, 'invalid_pack' ), self::str( $res['message'] ?? null, __( 'Invalid style pack.', 'zero-lingua' ) ), array( 'status' => 400 ) );
		}
		return $dry_run ? rest_ensure_response( $res ) : rest_ensure_response( $this->withWpAi( $this->settings->snapshot() ) + $res );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function saveOptionTexts( $request ) {
		$json   = method_exists( $request, 'get_json_params' ) ? $request->get_json_params() : null;
		$params = is_array( $json ) && array() !== $json ? $json : $request->get_params();
		$res    = $this->settings->saveOptionTexts( $params );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $this->withWpAi( $res ) );
	}

	/** @param \WP_REST_Request $request */
	public function saveLangHosts( $request ): \WP_REST_Response {
		$raw_hosts      = $request->get_param( 'hosts' ) ?? $request->get_param( 'langHosts' );
		$raw_currencies = $request->get_param( 'currencies' ) ?? $request->get_param( 'langCurrencies' );
		$res            = $this->settings->saveLangHosts(
			is_array( $raw_hosts ) ? $raw_hosts : null,
			is_array( $raw_currencies ) ? $raw_currencies : null
		);
		return rest_ensure_response( $this->withWpAi( $res ) );
	}

	private static function str( mixed $value, string $default = '' ): string {
		return is_scalar( $value ) ? (string) $value : $default;
	}

	private static function num( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/** @return array<string,mixed> */
	private static function map( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $k => $v ) {
			if ( is_string( $k ) ) {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}
}
