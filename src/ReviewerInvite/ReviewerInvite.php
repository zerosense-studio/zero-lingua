<?php
/**
 * Magic reviewer invitations (no wp-admin): time-limited, SHA-256-hashed links that sign in a
 * dedicated `zero_lingua_reviewer` account scoped to specific languages and shield `wp-admin`.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\ReviewerInvite;

use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Routing\HostMap;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Security\Authz;

final class ReviewerInvite {

	public const QUERY_PARAM  = 'zl_invite';
	public const MIN_DAYS     = 1;
	public const MAX_DAYS     = 30;
	public const DEFAULT_DAYS = 7;

	private Registry $registry;

	/** @var (\Closure(string,int):void)|null */
	private ?\Closure $redirector;

	/** @var (\Closure(int):void)|null */
	private ?\Closure $session_destroyer;

	/**
	 * @param (callable(string,int):void)|null $redirector        Test seam replacing `wp_safe_redirect() + exit`.
	 * @param (callable(int):void)|null        $session_destroyer Test seam replacing `WP_Session_Tokens::destroy_all()`.
	 */
	public function __construct( ?Registry $registry = null, ?callable $redirector = null, ?callable $session_destroyer = null ) {
		$this->registry          = $registry ?? new Registry();
		$this->redirector        = null === $redirector ? null : \Closure::fromCallable( $redirector );
		$this->session_destroyer = null === $session_destroyer ? null : \Closure::fromCallable( $session_destroyer );
	}

	/** Whether this request needs the magic-invite module loaded (0 `$current_user` resolution, 0 SQL on anon front). */
	public static function active( bool $is_front = false ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only query-presence gate.
		if ( isset( $_GET[ self::QUERY_PARAM ] ) || self::isInviteRestRequest() || self::isAuthEndpoint() ) {
			return true;
		}
		if ( $is_front && ! self::hasLoginCookie() ) {
			return false;
		}
		return array() !== self::rawInvites() || self::optionExists();
	}

	private static function hasLoginCookie(): bool {
		if ( defined( 'LOGGED_IN_COOKIE' ) && isset( $_COOKIE[ LOGGED_IN_COOKIE ] ) ) {
			return true;
		}
		foreach ( array_keys( $_COOKIE ) as $k ) {
			if ( str_starts_with( (string) $k, 'wordpress_logged_in' ) ) {
				return true;
			}
		}
		return false;
	}

	public static function isMagicReviewer( int $user_id ): bool {
		return $user_id > 0 && function_exists( 'get_user_meta' ) && '1' === self::str( get_user_meta( $user_id, 'zl_magic_reviewer', true ) );
	}

	/**
	 * Keep only target languages allowed for an invited reviewer (default entries stay).
	 *
	 * @param array<int,array<string,mixed>> $langs
	 * @return array<int,array<string,mixed>>
	 */
	public static function scopeLanguages( Registry $registry, array $langs ): array {
		$uid = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		if ( ! self::isMagicReviewer( $uid ) ) {
			return $langs;
		}
		$allowed = array_flip( ( new self( $registry ) )->allowedLanguagesForUser( $uid ) );
		return array_values( array_filter( $langs, static fn( array $l ): bool => ! empty( $l['default'] ) || isset( $allowed[ self::str( $l['code'] ?? '' ) ] ) ) );
	}

	public function register(): void {
		( new InviteRoutes( $this ) )->register();
		// Before Availability::guard() (`wp`, 10), which sends a visitor of a language not live yet to the source.
		add_action( 'wp', array( $this, 'handleRedeem' ), 1 );
		add_action( 'admin_init', array( $this, 'shieldAdmin' ), 1 );
		add_filter( 'show_admin_bar', static fn( $show ) => $show && ! self::isMagicReviewer( get_current_user_id() ), 20 );
		add_filter( 'user_has_cap', array( $this, 'filterUserCaps' ), 20, 4 );
		add_filter( 'map_meta_cap', array( $this, 'filterMetaCap' ), 20, 4 );
		// Priority PHP_INT_MAX survives third-party rest_pre_dispatch filters (e.g. ACF returning null at 10);
		// rest_request_before_callbacks enforces the same guard right before dispatch as defense in depth.
		add_filter( 'rest_pre_dispatch', array( $this, 'guardRestLanguage' ), PHP_INT_MAX, 3 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'guardRestLanguage' ), 1, 3 );
		add_filter( 'wp_is_application_passwords_available_for_user', array( $this, 'filterAppPasswords' ), 20, 2 );
		add_filter( 'allow_password_reset', array( $this, 'filterPasswordReset' ), 20, 2 );
		add_filter( 'authenticate', array( $this, 'blockDirectAuth' ), 99, 1 );
	}

	/**
	 * Block profile edits, promotion, and deletion by or targeting magic-invited reviewer accounts.
	 *
	 * @param mixed $caps    list<string>
	 * @param mixed $cap     the capability asked: null from a plugin that names none
	 * @param mixed $user_id
	 * @param mixed $args    array<int,mixed>
	 * @return mixed
	 */
	public function filterMetaCap( $caps, $cap, $user_id = 0, $args = array() ) {
		// Core reads no list as «nothing is required»: a guest never gets in through another filter's slip.
		if ( ! is_array( $caps ) && self::isMagicReviewer( self::intVal( $user_id ) ) ) {
			return array( 'do_not_allow' );
		}
		if ( ! in_array( $cap, array( 'edit_user', 'promote_user', 'delete_user' ), true ) ) {
			return $caps;
		}
		$target_id = is_array( $args ) && isset( $args[0] ) && is_numeric( $args[0] ) ? (int) $args[0] : 0;
		if ( self::isMagicReviewer( self::intVal( $user_id ) ) || ( $target_id > 0 && self::isMagicReviewer( $target_id ) ) ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	}

	/**
	 * @param bool  $available
	 * @param mixed $user
	 */
	public function filterAppPasswords( $available, $user ): bool {
		if ( is_object( $user ) && ! ( $user instanceof \WP_Error ) && isset( $user->ID ) && self::isMagicReviewer( (int) $user->ID ) ) {
			return false;
		}
		return (bool) $available;
	}

	/**
	 * @param bool  $allow
	 * @param mixed $user_id
	 */
	public function filterPasswordReset( $allow, $user_id ): bool {
		if ( is_numeric( $user_id ) && self::isMagicReviewer( (int) $user_id ) ) {
			return false;
		}
		return (bool) $allow;
	}

	/**
	 * @param mixed $user
	 * @return mixed
	 */
	public function blockDirectAuth( $user ) {
		if ( is_object( $user ) && ! ( $user instanceof \WP_Error ) && isset( $user->ID ) && self::isMagicReviewer( (int) $user->ID ) ) {
			return new \WP_Error( 'zl_magic_only', 'Magic link required.' );
		}
		return $user;
	}

	/**
	 * List all stored invites (active and expired), newest first, without exposing token hashes.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function listInvites(): array {
		$rows = self::stored();
		uasort( $rows, static fn( array $a, array $b ): int => self::intVal( $b['created_at'] ?? 0 ) <=> self::intVal( $a['created_at'] ?? 0 ) );
		$now = time();
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = self::publicRecord( $row, $now );
		}
		return $out;
	}

	/**
	 * Create a scoped magic reviewer invite and return its time-limited shareable URL.
	 *
	 * @param array<string,mixed> $params
	 * @return array{invite:array<string,mixed>,url:string,link:string}|\WP_Error
	 */
	public function createInvite( array $params ) {
		$languages = $this->validateLanguages( $params['languages'] ?? null );
		if ( is_wp_error( $languages ) ) {
			return $languages;
		}
		$days_str = isset( $params['days'] ) && is_scalar( $params['days'] ) ? (string) $params['days'] : '';
		$days     = '' !== $days_str ? (int) $days_str : self::DEFAULT_DAYS;
		if ( $days < self::MIN_DAYS || $days > self::MAX_DAYS ) {
			return new \WP_Error( 'invalid_days', __( 'Invite duration must be between 1 and 30 days.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$raw_email = trim( self::str( $params['email'] ?? '' ) );
		$email     = '' === $raw_email ? '' : sanitize_email( $raw_email );
		if ( '' !== $raw_email && ( '' === $email || false === is_email( $email ) ) ) {
			return new \WP_Error( 'invalid_email', __( 'Enter a valid email address or leave it empty.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$raw_target = trim( self::str( $params['target_url'] ?? ( $params['targetUrl'] ?? '' ) ) );
		$target_url = $this->validateTargetUrl( $raw_target );
		if ( is_wp_error( $target_url ) ) {
			return $target_url;
		}

		$label = trim( sanitize_text_field( self::str( $params['label'] ?? '' ) ) );
		$label = '' !== $label ? mb_substr( $label, 0, 120 ) : ( '' !== $email ? $email : __( 'Reviewer', 'zero-lingua' ) );
		$id    = 'i' . bin2hex( random_bytes( 8 ) );
		$uid   = $this->provisionUser( $id, $label, $email, self::str( $this->registry->get( $languages[0] )['locale'] ?? '' ) );
		if ( is_wp_error( $uid ) ) {
			return $uid;
		}

		$raw_token = bin2hex( random_bytes( 24 ) );
		$now       = time();
		$record    = array(
			'id'           => $id,
			'token_hash'   => hash( 'sha256', $raw_token ),
			'user_id'      => $uid,
			'label'        => $label,
			'email'        => $email,
			'languages'    => $languages,
			'allow_ai'     => true === ( $params['allow_ai'] ?? false ),
			'target_url'   => $target_url,
			'created_at'   => $now,
			'expires_at'   => $now + ( $days * DAY_IN_SECONDS ),
			'last_used_at' => 0,
		);
		$saved = self::mutateStored(
			static function ( array $all ) use ( $id, $record ): array {
				$all[ $id ] = $record;
				return array( $all, true );
			},
			false
		);
		if ( ! $saved ) {
			$this->disableProvisionedUser( $uid );
			return new \WP_Error( 'invite_save_failed', __( 'Could not save reviewer invite. Please retry.', 'zero-lingua' ), array( 'status' => 503 ) );
		}

		$share_base = $target_url;
		$first_url  = explode( '#', $this->localizedBarUrl( $target_url, $languages[0] ), 2 )[0];
		if ( strtolower( (string) wp_parse_url( $first_url, PHP_URL_HOST ) ) !== strtolower( (string) wp_parse_url( $target_url, PHP_URL_HOST ) ) ) {
			$share_base = $first_url;
		}
		$share_url = add_query_arg( 'zl_invite', $raw_token, $share_base );
		return array(
			'invite' => self::publicRecord( $record, $now ),
			'url'    => $share_url,
			'link'   => $share_url,
		);
	}

	/**
	 * Revoke an invite by ID and destroy active sessions if the magic user has no remaining invites.
	 *
	 * @return array{revoked:bool,id:string,invites:list<array<string,mixed>>}|\WP_Error
	 */
	public function revokeInvite( string $id ) {
		$id  = strtolower( trim( $id ) );
		$res = self::mutateStored(
			static function ( array $all ) use ( $id ): array {
				if ( '' === $id || ! isset( $all[ $id ] ) ) {
					return array( null, array( 'status' => 'not_found', 'uid' => 0 ) );
				}
				$uid = self::intVal( $all[ $id ]['user_id'] ?? 0 );
				unset( $all[ $id ] );
				return array( $all, array( 'status' => 'revoked', 'uid' => $uid ) );
			},
			array( 'status' => 'locked', 'uid' => 0 )
		);
		if ( 'not_found' === $res['status'] ) {
			return new \WP_Error( 'not_found', __( 'Reviewer invite not found.', 'zero-lingua' ), array( 'status' => 404 ) );
		}
		if ( 'revoked' !== $res['status'] ) {
			return new \WP_Error( 'invite_save_failed', __( 'Could not revoke reviewer invite. Please retry.', 'zero-lingua' ), array( 'status' => 503 ) );
		}
		$uid = (int) $res['uid'];
		if ( $uid > 0 && self::isMagicReviewer( $uid ) && array() === $this->allowedLanguagesForUser( $uid ) ) {
			$this->disableProvisionedUser( $uid );
		}
		return array(
			'revoked' => true,
			'id'      => $id,
			'invites' => $this->listInvites(),
		);
	}

	/** Front-end `wp` listener redeeming `?zl_invite=...`. */
	public function handleRedeem(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified via SHA-256 token hash + expiry.
		if ( ! isset( $_GET[ self::QUERY_PARAM ] ) || is_admin() ) {
			return;
		}
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw = is_string( $_GET[ self::QUERY_PARAM ] ) ? trim( (string) wp_unslash( $_GET[ self::QUERY_PARAM ] ) ) : '';
		// Signing in takes a click on this page, posted from it: no other site can sign a visitor in (login CSRF).
		$post = self::sameOriginPost();
		$res  = $this->redeem( $raw, $post );
		$page = $res['ok'] && ! $post && get_current_user_id() !== $res['userId'] ? $this->confirmPage() : null;
		if ( ( null !== $page || ( ! $res['ok'] && 'already_logged_in' !== $res['error'] ) ) && null === $this->redirector && function_exists( 'wp_die' ) ) {
			if ( ! headers_sent() ) {
				header( 'X-Robots-Tag: noindex, nofollow', true );
				header( 'X-Frame-Options: DENY', true );
				header( "Content-Security-Policy: frame-ancestors 'none'", true );
			}
			$notice  = $page ?? $this->invalidInviteNotice( $res['error'] );
			$allowed = array(
				'h1'     => array(),
				'p'      => array(),
				'form'   => array( 'method' => true ),
				'button' => array( 'type' => true, 'class' => true ),
			);
			wp_die(
				null !== $page ? wp_kses( $notice['html'], $allowed ) : wp_kses_post( $notice['html'] ),
				esc_html( $notice['title'] ),
				array( 'response' => null !== $page ? 200 : 410 )
			);
		}
		if ( null === $page ) {
			$this->redirect( $res['redirect'] );
		}
	}

	/**
	 * The page a review link opens on: one button, posted back to this same URL.
	 *
	 * @return array{title:string,html:string}
	 */
	public function confirmPage(): array {
		$title = __( 'Review translations', 'zero-lingua' );
		return array(
			'title' => $title,
			'html'  => '<h1>' . esc_html( $title ) . '</h1><p>' . esc_html__( 'You are invited to review the translations of this site.', 'zero-lingua' ) . '</p><form method="post"><button type="submit" class="button">' . esc_html__( 'Start reviewing', 'zero-lingua' ) . '</button></form>',
		);
	}

	/** A POST the browser says came from this site: Sec-Fetch-Site, or the Origin where it is not sent. */
	private static function sameOriginPost(): bool {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- compared, never stored nor printed.
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			return false;
		}
		$site   = strtolower( (string) ( $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '' ) );
		$origin = rtrim( (string) ( $_SERVER['HTTP_ORIGIN'] ?? '' ), '/' );
		// phpcs:enable
		return '' !== $site ? 'same-origin' === $site : '' !== $origin && HomeUrl::owns( rtrim( $origin . '/' . HomeUrl::path(), '/' ) . '/' );
	}

	/**
	 * Human notice shown when a reviewer opens an expired or revoked invite link.
	 *
	 * @return array{title:string,html:string}
	 */
	public function invalidInviteNotice( string $error ): array {
		$expired = 'expired_token' === $error;
		$title   = $expired
			? __( 'Review link expired', 'zero-lingua' )
			: __( 'Review link no longer active', 'zero-lingua' );
		$body    = $expired
			? __( 'This review link has expired. Ask the site team for a new link.', 'zero-lingua' )
			: __( 'This review link is no longer active. Ask the site team for a new link.', 'zero-lingua' );
		$home    = esc_url( HomeUrl::root() );
		$link    = '<p><a href="' . $home . '">' . esc_html__( 'Go to site', 'zero-lingua' ) . '</a></p>';
		return array(
			'title' => $title,
			'html'  => '<h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $body ) . '</p>' . $link,
		);
	}

	/**
	 * Validate a raw invite token, sign in the scoped reviewer, stamp `last_used_at`, and compute redirect.
	 * With $sign_in false, only the validation: the reviewer's id and where the link leads.
	 *
	 * @return array{ok:bool,error:string,userId:int,redirect:string}
	 */
	public function redeem( string $raw_token, bool $sign_in = true ): array {
		$raw_token = trim( $raw_token );
		if ( 1 !== preg_match( '/^[a-f0-9]{32,96}$/', $raw_token ) ) {
			return array( 'ok' => false, 'error' => 'invalid_token', 'userId' => 0, 'redirect' => HomeUrl::root() );
		}
		$candidate  = hash( 'sha256', $raw_token );
		$all        = self::stored();
		$matched_id = '';
		foreach ( $all as $id => $row ) {
			$stored_hash = self::str( $row['token_hash'] ?? '' );
			if ( '' !== $stored_hash && hash_equals( $stored_hash, $candidate ) ) {
				$matched_id = (string) $id;
				break;
			}
		}
		if ( '' === $matched_id ) {
			return array( 'ok' => false, 'error' => 'invalid_token', 'userId' => 0, 'redirect' => HomeUrl::root() );
		}

		$row = $all[ $matched_id ];
		$now = time();
		$uid = self::intVal( $row['user_id'] ?? 0 );
		if ( self::intVal( $row['expires_at'] ?? 0 ) < $now ) {
			return array( 'ok' => false, 'error' => 'expired_token', 'userId' => 0, 'redirect' => HomeUrl::root() );
		}
		if ( $uid <= 0 || ! self::isMagicReviewer( $uid ) ) {
			return array( 'ok' => false, 'error' => 'invalid_user', 'userId' => 0, 'redirect' => HomeUrl::root() );
		}
		$langs = $this->enabledTargetsAmong( (array) ( $row['languages'] ?? array() ) );
		if ( array() === $langs ) {
			return array( 'ok' => false, 'error' => 'no_enabled_language', 'userId' => 0, 'redirect' => HomeUrl::root() );
		}

		$first_lang  = $langs[0];
		$base_url    = self::str( $row['target_url'] ?? HomeUrl::root() );
		$dest        = $this->localizedBarUrl( $base_url, $first_lang );
		$current_uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $current_uid > 0 && ! self::isMagicReviewer( $current_uid ) ) {
			return array(
				'ok'       => false,
				'error'    => 'already_logged_in',
				'userId'   => $current_uid,
				'redirect' => current_user_can( 'edit_posts' ) ? $dest : HomeUrl::root(),
			);
		}

		if ( ! $sign_in ) {
			return array( 'ok' => true, 'error' => '', 'userId' => $uid, 'redirect' => $dest );
		}
		self::mutateStored(
			static function ( array $fresh ) use ( $matched_id, $now ): array {
				if ( ! isset( $fresh[ $matched_id ] ) ) {
					return array( null, false );
				}
				$fresh[ $matched_id ]['last_used_at'] = $now;
				return array( $fresh, true );
			},
			false
		);

		wp_set_current_user( $uid );
		wp_set_auth_cookie( $uid, false, is_ssl() );

		return array( 'ok' => true, 'error' => '', 'userId' => $uid, 'redirect' => $dest );
	}

	/** `admin_init` shield keeping magic-invited reviewers out of `wp-admin` (except AJAX). */
	public function shieldAdmin(): void {
		if ( wp_doing_ajax() ) {
			return;
		}
		$uid = get_current_user_id();
		if ( ! self::isMagicReviewer( $uid ) ) {
			return;
		}
		$langs = $this->allowedLanguagesForUser( $uid );
		$dest  = array() !== $langs ? $this->localizedBarUrl( HomeUrl::root(), $langs[0] ) : HomeUrl::root();
		$this->redirect( $dest );
	}

	/** @return list<string> Active enabled target language codes allowed for `$user_id`. */
	public function allowedLanguagesForUser( int $user_id, bool $ai_only = false ): array {
		if ( ! self::isMagicReviewer( $user_id ) ) {
			return array();
		}
		$now   = time();
		$codes = array();
		foreach ( self::stored() as $row ) {
			if ( self::intVal( $row['user_id'] ?? 0 ) !== $user_id || self::intVal( $row['expires_at'] ?? 0 ) < $now ) {
				continue;
			}
			if ( $ai_only && true !== ( $row['allow_ai'] ?? false ) ) {
				continue;
			}
			foreach ( $this->enabledTargetsAmong( (array) ( $row['languages'] ?? array() ) ) as $code ) {
				$codes[ $code ] = true;
			}
		}
		return array_keys( $codes );
	}

	public function canUserWriteLanguage( int $user_id, string $lang ): bool {
		if ( ! self::isMagicReviewer( $user_id ) ) {
			return true;
		}
		$clean = Registry::sanitizeCode( $lang );
		return '' !== $clean && in_array( $clean, $this->allowedLanguagesForUser( $user_id ), true );
	}

	/**
	 * Strip translation capabilities when a magic reviewer's invites are expired/revoked or target another language.
	 *
	 * @param mixed $allcaps array<string,bool>
	 * @param mixed $caps    array<int,string>
	 * @param mixed $args    array<int,mixed>
	 * @param mixed $user
	 * @return mixed
	 */
	public function filterUserCaps( $allcaps, $caps, $args = array(), $user = null ) {
		$args = is_array( $args ) ? $args : array();
		$uid  = is_object( $user ) && isset( $user->ID ) ? (int) $user->ID : self::intVal( $args[1] ?? 0 );
		if ( $uid <= 0 || ! self::isMagicReviewer( $uid ) ) {
			return $allcaps;
		}
		if ( ! is_array( $allcaps ) || ! is_array( $caps ) ) {
			return array(); // what is asked cannot be read: a guest gets nothing
		}
		$ai      = in_array( Authz::TRANSLATE_AI, $caps, true );
		$allowed = $this->allowedLanguagesForUser( $uid, $ai );
		if ( $ai ) {
			$allcaps[ Authz::TRANSLATE_AI ] = array() !== $allowed;
		}
		if ( array() === $allowed ) {
			$allcaps[ Authz::TRANSLATE ]    = false;
			$allcaps[ Authz::TRANSLATE_AI ] = false;
			return $allcaps;
		}
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability restriction check only.
		$asked  = 'POST' === $method && isset( $_POST['lang'] ) && is_string( $_POST['lang'] ) ? Registry::sanitizeCode( sanitize_text_field( (string) wp_unslash( $_POST['lang'] ) ) ) : '';
		if ( '' !== $asked && ! in_array( $asked, $allowed, true ) ) {
			$allcaps[ Authz::TRANSLATE ]    = false;
			$allcaps[ Authz::TRANSLATE_AI ] = false;
		}
		return $allcaps;
	}

	/**
	 * Enforce language scope on `/zero-lingua/v1/*` REST requests for magic-invited reviewers.
	 *
	 * @param mixed            $result
	 * @param mixed            $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public function guardRestLanguage( $result, $server, $request ) {
		unset( $server );
		if ( null !== $result ) {
			return $result;
		}
		$uid = get_current_user_id();
		if ( ! self::isMagicReviewer( $uid ) ) {
			return $result;
		}
		// Core matches routes case-blind (`@i`): so do the guards below.
		$route  = strtolower( '/' . ltrim( (string) $request->get_route(), '/' ) );
		$method = strtoupper( (string) $request->get_method() );
		if ( in_array( $method, array( 'HEAD', 'OPTIONS' ), true ) ) {
			return $result;
		}
		if ( ! str_starts_with( $route, '/zero-lingua/v1/' ) ) {
			return new \WP_Error( 'zl_invite_rest_forbidden', __( 'This invite only allows translation requests.', 'zero-lingua' ), array( 'status' => 403 ) );
		}
		$allowed = $this->allowedLanguagesForUser( $uid );
		if ( array() === $allowed ) {
			return new \WP_Error( 'zl_invite_expired', __( 'Your review invitation has expired.', 'zero-lingua' ), array( 'status' => 403 ) );
		}
		if ( 'GET' !== $method && self::isGlobalMutationRoute( $route, $request ) ) {
			return new \WP_Error( 'zl_invite_global_forbidden', __( 'Reviewers cannot change site-wide settings or locks.', 'zero-lingua' ), array( 'status' => 403 ) );
		}
		foreach ( self::extractSelectors( $request, $route, $method ) as $sel ) {
			if ( array() === self::selectorLangs( $sel ) ) {
				$targets = $this->enabledTargetCodes();
				if ( array() === $targets || array() !== array_diff( $targets, $allowed ) ) {
					return new \WP_Error( 'zl_invite_lang_forbidden', __( 'Your review invitation does not include this language.', 'zero-lingua' ), array( 'status' => 403 ) );
				}
			}
		}
		foreach ( self::extractRequestLanguages( $request ) as $lang ) {
			if ( ! in_array( $lang, $allowed, true ) ) {
				return new \WP_Error( 'zl_invite_lang_forbidden', __( 'Your review invitation does not include this language.', 'zero-lingua' ), array( 'status' => 403 ) );
			}
		}
		return $result;
	}

	private static function isGlobalMutationRoute( string $route, \WP_REST_Request $request ): bool {
		if ( in_array(
			$route,
			array(
				'/zero-lingua/v1/lock-strings',
				'/zero-lingua/v1/set/lock',
				'/zero-lingua/v1/mcp/keep-original',
				'/zero-lingua/v1/written-in',
				'/zero-lingua/v1/seen-dynamic',
				'/zero-lingua/v1/keep-data',
				'/zero-lingua/v1/languages',
				'/zero-lingua/v1/languages/live',
				'/zero-lingua/v1/switcher-options',
				'/zero-lingua/v1/reviewer-options',
				'/zero-lingua/v1/ai-settings',
				'/zero-lingua/v1/ai-options',
				'/zero-lingua/v1/content-options',
				'/zero-lingua/v1/privacy-options',
				'/zero-lingua/v1/agents-options',
				'/zero-lingua/v1/html-seam',
				'/zero-lingua/v1/automation',
				'/zero-lingua/v1/default-prefix',
				'/zero-lingua/v1/x-default',
				'/zero-lingua/v1/switcher-query',
				'/zero-lingua/v1/glossary',
				'/zero-lingua/v1/glossary/add',
			),
			true
		) || str_starts_with( $route, '/zero-lingua/v1/written-language/' ) || str_starts_with( $route, '/zero-lingua/v1/languages/' ) ) {
			return true;
		}
		$params = $request->get_param( 'params' );
		return '/zero-lingua/v1/mcp' === $route && is_array( $params ) && 'keep_original' === ( $params['name'] ?? '' );
	}

	/** @return list<mixed> */
	private static function extractSelectors( \WP_REST_Request $request, string $route, string $method = 'POST' ): array {
		$out = array();
		if ( null !== $request->get_param( 'selector' ) ) {
			$out[] = $request->get_param( 'selector' );
		}
		$args = $request->get_param( 'arguments' );
		if ( is_array( $args ) && array_key_exists( 'selector', $args ) ) {
			$out[] = $args['selector'];
		}
		$params = $request->get_param( 'params' );
		if ( is_array( $params ) && is_array( $params['arguments'] ?? null ) && array_key_exists( 'selector', $params['arguments'] ) ) {
			$out[] = $params['arguments']['selector'];
		}
		$set_routes = array( '/zero-lingua/v1/mcp/approve-set', '/zero-lingua/v1/mcp/translate-set', '/zero-lingua/v1/mcp/preview-set' );
		if ( 'GET' !== $method && array() === $out && ( str_starts_with( $route, '/zero-lingua/v1/set/' ) || in_array( $route, $set_routes, true ) ) ) {
			$out[] = array();
		}
		return $out;
	}

	/**
	 * @param mixed $selector
	 * @return list<string>
	 */
	private static function selectorLangs( $selector ): array {
		if ( ! is_array( $selector ) || ! isset( $selector['langs'] ) ) {
			return array();
		}
		$raw   = is_string( $selector['langs'] ) ? explode( ',', $selector['langs'] ) : ( is_array( $selector['langs'] ) ? $selector['langs'] : array() );
		$clean = array();
		foreach ( $raw as $item ) {
			if ( is_scalar( $item ) && '' !== trim( (string) $item ) ) {
				$code = Registry::sanitizeCode( (string) $item );
				if ( '' !== $code ) {
					$clean[ $code ] = true;
				}
			}
		}
		return array_keys( $clean );
	}

	/** @return list<string> */
	private static function extractRequestLanguages( \WP_REST_Request $request ): array {
		$langs   = array();
		$params  = $request->get_param( 'params' );
		$rpc_arg = is_array( $params ) && is_array( $params['arguments'] ?? null ) ? $params['arguments'] : array();
		$bundles = array(
			array(
				'lang'     => $request->get_param( 'lang' ),
				'entries'  => $request->get_param( 'entries' ),
				'selector' => $request->get_param( 'selector' ),
			),
			is_array( $request->get_param( 'arguments' ) ) ? $request->get_param( 'arguments' ) : array(),
			$rpc_arg,
		);
		foreach ( $bundles as $b ) {
			if ( is_scalar( $b['lang'] ?? null ) && '' !== trim( (string) $b['lang'] ) ) {
				$langs[] = Registry::sanitizeCode( (string) $b['lang'] );
			}
			foreach ( is_array( $b['entries'] ?? null ) ? $b['entries'] : array() as $entry ) {
				if ( is_array( $entry ) && is_scalar( $entry['lang'] ?? null ) && '' !== trim( (string) $entry['lang'] ) ) {
					$langs[] = Registry::sanitizeCode( (string) $entry['lang'] );
				}
			}
			foreach ( self::selectorLangs( $b['selector'] ?? null ) as $code ) {
				$langs[] = $code;
			}
		}
		return array_values( array_unique( array_filter( $langs ) ) );
	}

	private function localizedBarUrl( string $url, string $lang_code ): string {
		$clean = explode( '#', $url, 2 )[0];
		$entry = $this->registry->get( $lang_code );
		if ( null === $entry ) {
			return HomeUrl::root() . '#zl-es=' . rawurlencode( $lang_code );
		}
		$mapped_code = HostMap::codeForUrl( $clean );
		if ( $mapped_code === $lang_code ) {
			return $clean . '#zl-es=' . rawurlencode( $lang_code );
		}
		$path     = (string) wp_parse_url( $clean, PHP_URL_PATH );
		$rel      = trim( HomeUrl::relativeTo( $path, HomeUrl::path() ), '/' );
		$prefix   = Registry::prefixOf( $entry );
		$prefixed = '' !== $prefix && ( $rel === $prefix || str_starts_with( $rel, $prefix . '/' ) );
		$base     = $prefixed ? $clean : LocalizedUrl::withPrefix( $entry, $rel );
		$query    = (string) wp_parse_url( $clean, PHP_URL_QUERY );
		if ( '' !== $query ) {
			parse_str( $query, $q );
			unset( $q['zl_invite'] );
			$base = array() === $q ? $base : ( explode( '?', $base, 2 )[0] . '?' . http_build_query( $q ) );
		}
		return $base . '#zl-es=' . rawurlencode( $lang_code );
	}

	/**
	 * @param mixed $raw
	 * @return list<string>|\WP_Error
	 */
	private function validateLanguages( $raw ) {
		if ( ! is_array( $raw ) || array() === $raw ) {
			return new \WP_Error( 'invalid_languages', __( 'Select at least one target language for this invite.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$default = self::str( $this->registry->default()['code'] ?? '' );
		$clean   = array();
		foreach ( $raw as $item ) {
			$code = is_scalar( $item ) ? Registry::sanitizeCode( (string) $item ) : '';
			if ( '' === $code || $code === $default || ! $this->registry->isEnabled( $code ) ) {
				return new \WP_Error( 'invalid_languages', __( 'Every invited language must be an enabled target language.', 'zero-lingua' ), array( 'status' => 400 ) );
			}
			$clean[ $code ] = true;
		}
		return array_keys( $clean );
	}

	/** @return list<string> */
	private function enabledTargetCodes(): array {
		$codes = array();
		foreach ( $this->registry->enabled() as $entry ) {
			$code = self::str( $entry['code'] ?? '' );
			if ( empty( $entry['default'] ) && '' !== $code ) {
				$codes[] = $code;
			}
		}
		return $codes;
	}

	/**
	 * @param array<mixed> $codes
	 * @return list<string>
	 */
	private function enabledTargetsAmong( array $codes ): array {
		$default = self::str( $this->registry->default()['code'] ?? '' );
		$out     = array();
		foreach ( $codes as $item ) {
			$code = is_scalar( $item ) ? Registry::sanitizeCode( (string) $item ) : '';
			if ( '' !== $code && $code !== $default && $this->registry->isEnabled( $code ) ) {
				$out[ $code ] = true;
			}
		}
		return array_keys( $out );
	}

	/** @return string|\WP_Error */
	private function validateTargetUrl( string $raw ) {
		if ( '' === $raw ) {
			return HomeUrl::root();
		}
		$no_frag = trim( explode( '#', $raw, 2 )[0] );
		if ( str_starts_with( $no_frag, '/' ) && ! str_starts_with( $no_frag, '//' ) ) {
			$no_frag = rtrim( HomeUrl::identity(), '/' ) . $no_frag;
		}
		if ( ! HomeUrl::owns( $no_frag ) ) {
			return new \WP_Error( 'invalid_target_url', __( 'Target URL must belong to this site.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$path = strtolower( (string) wp_parse_url( $no_frag, PHP_URL_PATH ) );
		if ( str_contains( $path, '/wp-admin' ) || str_contains( $path, 'wp-login.php' ) ) {
			return new \WP_Error( 'invalid_target_url', __( 'Target URL must be a front-end page.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		return esc_url_raw( $no_frag );
	}

	/** @return int|\WP_Error */
	private function provisionUser( string $id, string $label, string $email, string $locale ) {
		unset( $email );
		if ( ! get_role( Authz::ROLE ) ) {
			add_role( Authz::ROLE, 'Translation reviewer', array( 'read' => true, Authz::TRANSLATE => true ) );
		}
		$uid = wp_insert_user(
			array(
				'user_login'           => 'zl_rev_' . $id,
				'user_pass'            => wp_generate_password( 32, true, true ),
				'user_email'           => 'zl-rev-' . $id . '@reviewer.invalid',
				'display_name'         => $label,
				'role'                 => Authz::ROLE,
				'show_admin_bar_front' => 'false',
				'locale'               => $locale, // the bar in the language they review, as the page the link opens on
			)
		);
		if ( is_wp_error( $uid ) || (int) $uid <= 0 ) {
			return new \WP_Error( 'user_create_failed', __( 'Could not provision reviewer account.', 'zero-lingua' ), array( 'status' => 500 ) );
		}
		update_user_meta( (int) $uid, 'zl_magic_reviewer', '1' );
		return (int) $uid;
	}

	private function destroySessions( int $user_id ): void {
		if ( class_exists( \WP_Application_Passwords::class ) ) {
			\WP_Application_Passwords::delete_all_application_passwords( $user_id );
		}
		if ( null !== $this->session_destroyer ) {
			( $this->session_destroyer )( $user_id );
			return;
		}
		\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
	}

	private function redirect( string $url ): void {
		if ( null !== $this->redirector ) {
			( $this->redirector )( $url, 302 );
			return;
		}
		wp_safe_redirect( $url );
		exit;
	}

	private static function isAuthEndpoint(): bool {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only suffix check.
		$script = strtolower( str_replace( '\\', '/', (string) wp_unslash( $_SERVER['SCRIPT_NAME'] ?? '' ) ) );
		if ( str_ends_with( $script, '/wp-login.php' ) || 'wp-login.php' === $script || str_ends_with( $script, '/xmlrpc.php' ) || 'xmlrpc.php' === $script ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only suffix check.
		$path = strtolower( (string) wp_parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) );
		return str_ends_with( $path, '/wp-login.php' ) || str_ends_with( $path, '/xmlrpc.php' );
	}

	private static function optionExists(): bool {
		if ( isset( $GLOBALS['__zl_test_options'] ) && is_array( $GLOBALS['__zl_test_options'] ) ) {
			return array_key_exists( Persisted::REVIEWER_INVITES, $GLOBALS['__zl_test_options'] );
		}
		if ( function_exists( 'wp_load_alloptions' ) ) {
			return array_key_exists( Persisted::REVIEWER_INVITES, wp_load_alloptions() );
		}
		return false !== get_option( Persisted::REVIEWER_INVITES, false );
	}

	private static function isInviteRestRequest(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only route test.
		if ( isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) && str_contains( sanitize_text_field( (string) wp_unslash( $_GET['rest_route'] ) ), '/zero-lingua/v1/reviewer-invites' ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only substring test.
		$uri = rawurldecode( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) );
		return str_contains( $uri, '/zero-lingua/v1/reviewer-invites' );
	}

	/** @return array<string,array<string,mixed>> */
	public static function rawInvites(): array {
		return self::stored();
	}

	private function disableProvisionedUser( int $uid ): void {
		$u = function_exists( 'get_userdata' ) ? get_userdata( $uid ) : false;
		if ( $u instanceof \WP_User && method_exists( $u, 'set_role' ) ) {
			$u->set_role( '' );
		}
		if ( function_exists( 'wp_set_password' ) ) {
			wp_set_password( wp_generate_password( 64, true, true ), $uid );
		}
		$this->destroySessions( $uid );
	}

	/**
	 * @template T
	 * @param callable(array<string,array<string,mixed>>):array{0:array<string,array<string,mixed>>|null,1:T} $fn
	 * @param T $fallback
	 * @return T
	 */
	private static function mutateStored( callable $fn, mixed $fallback ) {
		$result = $fallback;
		$locked = Lock::run(
			'reviewer_invites',
			static function () use ( $fn, &$result ): void {
				if ( ! isset( $GLOBALS['__zl_test_options'] ) && function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( 'alloptions', 'options' );
					wp_cache_delete( Persisted::REVIEWER_INVITES, 'options' );
				}
				$all = self::stored();
				list( $next, $out ) = $fn( $all );
				if ( null !== $next && $next !== $all && ! update_option( Persisted::REVIEWER_INVITES, $next, true ) ) {
					return;
				}
				$result = $out;
			},
			5,
			15
		);
		return $locked ? $result : $fallback;
	}

	/** @return array<string,array<string,mixed>> */
	private static function stored(): array {
		if ( function_exists( 'wp_load_alloptions' ) && ! isset( $GLOBALS['__zl_test_options'] ) && ! array_key_exists( Persisted::REVIEWER_INVITES, wp_load_alloptions() ) ) {
			return array();
		}
		$raw = get_option( Persisted::REVIEWER_INVITES, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $id => $row ) {
			$key = (string) $id;
			if ( '' !== $key && is_array( $row ) ) {
				$out[ $key ] = $row;
			}
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private static function publicRecord( array $row, int $now ): array {
		$expires   = self::intVal( $row['expires_at'] ?? 0 );
		$languages = array();
		foreach ( (array) ( $row['languages'] ?? array() ) as $lang ) {
			if ( is_scalar( $lang ) ) {
				$languages[] = (string) $lang;
			}
		}
		return array(
			'id'         => self::str( $row['id'] ?? '' ),
			'label'      => self::str( $row['label'] ?? '' ),
			'email'      => self::str( $row['email'] ?? '' ),
			'languages'  => $languages,
			'allowAi'    => true === ( $row['allow_ai'] ?? false ),
			'targetUrl'  => self::str( $row['target_url'] ?? '' ),
			'createdAt'  => self::intVal( $row['created_at'] ?? 0 ),
			'expiresAt'  => $expires,
			'expired'    => $expires > 0 && $expires < $now,
			'lastUsedAt' => self::intVal( $row['last_used_at'] ?? 0 ),
		);
	}

	private static function str( mixed $v ): string {
		return is_scalar( $v ) ? (string) $v : '';
	}

	private static function intVal( mixed $v ): int {
		return is_numeric( $v ) ? (int) $v : 0;
	}
}
