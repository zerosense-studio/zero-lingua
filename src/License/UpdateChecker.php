<?php
/**
 * Self-hosted updates from a public JSON manifest, for every install (one build; the license gates only AI).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\License;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;

final class UpdateChecker {

	private const CACHE        = Persisted::UPDATE_INFO; // transient: last manifest payload
	private const TTL          = 6 * HOUR_IN_SECONDS;
	private const PUBKEY_CONST = 'ZERO_LINGUA_UPDATE_PUBKEY'; // required base64 Ed25519 public key
	private const CHECK_ACTION = 'zero_lingua_check_updates';

	private string $basename;
	private string $slug;

	public function __construct() {
		$this->basename = defined( 'ZERO_LINGUA_FILE' ) ? plugin_basename( ZERO_LINGUA_FILE ) : 'zero-lingua/zero-lingua.php';
		$this->slug     = dirname( $this->basename ); // 'zero-lingua'
	}

	public function register(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject' ) );
		add_filter( 'plugins_api', array( $this, 'details' ), 20, 3 );
		// Drop the cached payload on upgrade, WP transient clear, or «Check again» (force-check=1).
		add_action( 'upgrader_process_complete', array( $this, 'flush' ) );
		add_action( 'delete_site_transient_update_plugins', array( $this, 'flush' ) );
		add_action( 'load-update-core.php', array( $this, 'flushOnForceCheck' ), 5 );
		add_filter( 'plugin_row_meta', array( $this, 'rowLink' ), 10, 2 );
		add_action( 'admin_post_' . self::CHECK_ACTION, array( $this, 'handleManualCheck' ) );
		add_action( 'admin_notices', array( $this, 'checkNotice' ) );
		add_action( 'network_admin_notices', array( $this, 'checkNotice' ) );
		// Download the package ourselves and verify its origin + SHA-256 before WP
		// unzips and installs it as admin — the integrity gate for self-hosted updates.
		add_filter( 'upgrader_pre_download', array( $this, 'verifyPackage' ), 10, 4 );
		// Settings → Privacy → Policy Guide: the one external call this plugin makes
		// on its own, in the place WordPress gives plugins to disclose exactly that.
		add_action( 'admin_init', array( $this, 'privacyPolicy' ) );
	}

	/**
	 * @param mixed $transient
	 * @return mixed
	 */
	public function inject( $transient ) {
		if ( ! $transient instanceof \stdClass ) {
			return $transient;
		}
		$info = $this->remote();
		if ( null === $info ) {
			return $transient;
		}
		// Prefer $transient->checked over ZERO_LINGUA_VERSION: during the upgrade request itself
		// the old PHP constant is still in memory while WP already wrote the new version to disk.
		$checked = isset( $transient->checked ) && is_array( $transient->checked ) ? (string) ( $transient->checked[ $this->basename ] ?? '' ) : '';
		$current = '' !== $checked ? $checked : ( defined( 'ZERO_LINGUA_VERSION' ) ? ZERO_LINGUA_VERSION : '0' );
		$latest  = $this->field( $info, 'version' );
		if ( '' === $latest || version_compare( $latest, $current, '<=' ) ) {
			if ( isset( $transient->response ) && is_array( $transient->response ) ) {
				unset( $transient->response[ $this->basename ] );
			}
			if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
				$transient->no_update = array();
			}
			$transient->no_update[ $this->basename ] = (object) array(
				'slug'        => $this->slug,
				'plugin'      => $this->basename,
				'new_version' => $current,
				'url'         => $this->field( $info, 'homepage' ),
				'package'     => '',
				'icons'       => $this->icons(),
			);
			return $transient;
		}

		$package = $this->field( $info, 'download_url', 'package' );
		// Fail-safe: never OFFER an update we can't safely install. A package on a
		// foreign host (or plain http) is an arbitrary ZIP that WP would install as
		// admin — RCE — and an update whose requires_php exceeds this runtime would
		// fatal on every request after upgrade. In any of those cases: no offer.
		if ( ! $this->packageAllowed( $package ) || ! $this->validSha256( $info ) ) {
			return $transient;
		}
		$req_php = $this->field( $info, 'requires_php' );
		if ( '' !== $req_php && version_compare( PHP_VERSION, $req_php, '<' ) ) {
			return $transient;
		}

		$item = (object) array(
			'slug'         => $this->slug,
			'plugin'       => $this->basename,
			'new_version'  => $latest,
			'package'      => $package,
			'url'          => $this->field( $info, 'homepage' ),
			'tested'       => $this->field( $info, 'tested' ),
			'requires'     => $this->field( $info, 'requires' ),
			'requires_php' => $req_php,
			'icons'        => $this->icons(),
		);
		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		$transient->response[ $this->basename ] = $item;
		return $transient;
	}

	/**
	 * @param mixed  $result
	 * @param string $action
	 * @param object $args
	 * @return mixed
	 */
	public function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || $args->slug !== $this->slug ) {
			return $result;
		}
		$info = $this->remote();
		if ( null === $info ) {
			return $result;
		}
		// The modal's "Install" button uses download_link, so it gets the same host
		// pin as the offer — an off-origin package URL is dropped, not rendered.
		$package = $this->field( $info, 'download_url', 'package' );
		return (object) array(
			'name'          => 'Zerø Lingua',
			'slug'          => $this->slug,
			'version'       => $this->field( $info, 'version' ),
			'author'        => $this->field( $info, 'author' ) ?: 'Zerø Sense',
			'homepage'      => $this->field( $info, 'homepage' ),
			'requires'      => $this->field( $info, 'requires' ),
			'tested'        => $this->field( $info, 'tested' ),
			'requires_php'  => $this->field( $info, 'requires_php' ),
			'download_link' => $this->packageAllowed( $package ) ? $package : '',
			'sections'      => array_intersect_key( array_filter( (array) ( $info['sections'] ?? array() ), 'is_string' ), array_flip( array( 'description', 'installation', 'faq', 'screenshots', 'changelog', 'other_notes', 'reviews' ) ) ),
			'banners'       => (array) ( $info['banners'] ?? array() ),
			'icons'         => $this->icons(),
		);
	}

	/** @return array<string,string> */
	private function icons(): array {
		if ( ! defined( 'ZERO_LINGUA_FILE' ) || ! function_exists( 'plugins_url' ) ) {
			return array();
		}
		$url = plugins_url( 'assets/icon.svg', ZERO_LINGUA_FILE );
		return array(
			'svg'     => $url,
			'default' => $url,
		);
	}

	public function flush(): void {
		if ( function_exists( 'delete_site_transient' ) ) {
			delete_site_transient( self::CACHE );
			return;
		}
		delete_transient( self::CACHE );
	}

	/** Clear our manifest cache when WordPress's own «Check again» runs on update-core.php. */
	public function flushOnForceCheck(): void {
		if ( ! empty( $_GET['force-check'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$this->flush();
		}
	}

	/** Nonced «Check for updates» URL for wp-admin/plugins.php and Settings → license & privacy. */
	public function checkUrl( bool $network = false ): string {
		if ( '' === $this->manifest() || ! current_user_can( 'update_plugins' ) ) {
			return '';
		}
		$args = array( 'action' => self::CHECK_ACTION );
		if ( $network ) {
			$args['network'] = '1';
		}
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::CHECK_ACTION );
	}

	/**
	 * Append «Check for updates» to the plugin's row on wp-admin/plugins.php.
	 *
	 * @param mixed $meta
	 * @param mixed $file
	 * @return mixed
	 */
	public function rowLink( $meta, $file ) {
		if ( ! is_array( $meta ) || $file !== $this->basename ) {
			return $meta;
		}
		$url = $this->checkUrl( function_exists( 'is_network_admin' ) && is_network_admin() );
		if ( '' !== $url ) {
			$meta[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Check for updates', 'zero-lingua' ) . '</a>';
		}
		return $meta;
	}

	/**
	 * Force a live manifest fetch and refresh WordPress's plugin update transient.
	 *
	 * @return array{status:string,version:string}
	 */
	public function checkNow(): array {
		$this->flush();
		if ( function_exists( 'delete_site_transient' ) ) {
			delete_site_transient( 'update_plugins' );
		}
		if ( function_exists( 'wp_update_plugins' ) ) {
			wp_update_plugins();
		}
		$info = $this->remote();
		if ( null === $info ) {
			return array( 'status' => 'error', 'version' => '' );
		}
		$current = defined( 'ZERO_LINGUA_VERSION' ) ? (string) ZERO_LINGUA_VERSION : '0';
		$latest  = $this->field( $info, 'version' );
		$pkg     = $this->field( $info, 'download_url', 'package' );
		$req_php = $this->field( $info, 'requires_php' );
		if ( '' !== $latest && version_compare( $latest, $current, '>' ) && $this->packageAllowed( $pkg ) && $this->validSha256( $info ) && ( '' === $req_php || version_compare( PHP_VERSION, $req_php, '>=' ) ) ) {
			return array( 'status' => 'available', 'version' => $latest );
		}
		return array( 'status' => 'current', 'version' => $current );
	}

	/** admin-post handler for «Check for updates»: refreshes the manifest and returns to plugins.php. */
	public function handleManualCheck(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to check for updates.', 'zero-lingua' ), 403 );
		}
		check_admin_referer( self::CHECK_ACTION );
		$res     = $this->checkNow();
		$network = ! empty( $_GET['network'] ) && is_multisite(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above
		$base    = $network ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' );
		$args    = array( 'zl_update_check' => $res['status'] );
		if ( '' !== $res['version'] ) {
			$args['zl_update_ver'] = $res['version'];
		}
		wp_safe_redirect( add_query_arg( $args, $base ) );
		exit;
	}

	/** Admin notice on plugins.php right after a manual «Check for updates». */
	public function checkNotice(): void {
		global $pagenow;
		if ( 'plugins.php' !== $pagenow || ! current_user_can( 'update_plugins' ) || ! isset( $_GET['zl_update_check'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$status = sanitize_key( (string) wp_unslash( $_GET['zl_update_check'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$ver    = isset( $_GET['zl_update_ver'] ) ? trim( (string) wp_unslash( $_GET['zl_update_ver'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$ver    = 1 === preg_match( '/^[0-9][0-9A-Za-z._-]{0,31}\z/', $ver ) ? $ver : '';
		if ( 'available' === $status && '' !== $ver ) {
			/* translators: %s: available Zerø Lingua version, e.g. 0.15.4 */
			$msg  = sprintf( __( 'Zerø Lingua %s is available.', 'zero-lingua' ), $ver );
			$tone = 'notice-info';
		} elseif ( 'current' === $status ) {
			/* translators: %s: installed Zerø Lingua version, e.g. 0.15.4 */
			$msg  = '' !== $ver ? sprintf( __( 'Zerø Lingua is up to date (%s).', 'zero-lingua' ), $ver ) : __( 'Zerø Lingua is up to date.', 'zero-lingua' );
			$tone = 'notice-success';
		} elseif ( 'error' === $status ) {
			$msg  = __( 'Could not reach the Zerø Lingua update server. Try again later.', 'zero-lingua' );
			$tone = 'notice-warning';
		} else {
			return;
		}
		echo '<div class="notice ' . esc_attr( $tone ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
	}

	/** The update server's hostname as configured ('' when there is none) — for the disclosure. */
	public function host(): string {
		return $this->hostOf( $this->manifest() );
	}

	/** Public, un-gated manifest URL (your store), overridable via filter. */
	private function manifest(): string {
		$url      = defined( 'ZERO_LINGUA_UPDATE_MANIFEST' ) ? (string) constant( 'ZERO_LINGUA_UPDATE_MANIFEST' ) : '';
		$filtered = Hooks::filter( 'zero_lingua/update_manifest', $url );
		return is_scalar( $filtered ) ? (string) $filtered : '';
	}

	/**
	 * The cached manifest payload, or null when unavailable (manifest unset / transport or parse error).
	 *
	 * @return array<string,mixed>|null
	 */
	private function remote(): ?array {
		$cached = $this->getCache();
		if ( is_array( $cached ) ) {
			return array() === $cached ? null : $cached; // array() = cached miss.
		}
		$url = $this->manifest();
		if ( '' === $url ) {
			$this->setCache( array() );
			return null;
		}
		// The manifest itself must come over TLS — a plain-http manifest can be
		// MITM'd into a poisoned update offer (bumped version + attacker download_url).
		if ( ! $this->isHttps( $url ) ) {
			$this->setCache( array() );
			return null;
		}
		$response = wp_remote_get( $this->fetchUrl( $url ), $this->requestArgs() );
		if ( is_wp_error( $response ) ) {
			$this->setCache( array() ); // cache the miss briefly.
			return null;
		}
		$info = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $info ) || empty( $info['version'] ) ) {
			$this->setCache( array() );
			return null;
		}
		// An unsigned/forged manifest is ignored entirely — the real defense against
		// a compromised manifest host. Required, never optional (see signatureVerified).
		if ( ! $this->signatureVerified( $info ) ) {
			error_log( '[ZeroLingua] Update manifest rejected: no valid Ed25519 signature — ignoring the update offer.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			$this->setCache( array() );
			return null;
		}
		$this->setCache( $info );
		return $info;
	}

	/** Read the cached update manifest payload (network-wide via site transient when available). */
	private function getCache(): mixed {
		return function_exists( 'get_site_transient' ) ? get_site_transient( self::CACHE ) : get_transient( self::CACHE );
	}

	/**
	 * Store the cached update manifest payload (network-wide via site transient when available).
	 *
	 * @param array<string,mixed> $value
	 */
	private function setCache( array $value ): void {
		if ( function_exists( 'set_site_transient' ) ) {
			set_site_transient( self::CACHE, $value, self::TTL );
			return;
		}
		set_transient( self::CACHE, $value, self::TTL );
	}

	/** Whether this install takes part in the anonymous active-install count. */
	public function statsEnabled(): bool {
		return self::statsOn();
	}

	/** The same answer without an instance: the panel's snapshot asks it too. */
	public static function statsOn(): bool {
		$on = self::statsPinned() ? (bool) constant( 'ZERO_LINGUA_UPDATE_STATS' ) : \ZeroLingua\Core\SiteOptions::updateStats();
		return (bool) Hooks::filter( 'zero_lingua/update_stats', $on );
	}

	/** A wp-config constant decides, and the panel's switch (Settings → license & privacy) says so. */
	public static function statsPinned(): bool {
		return defined( 'ZERO_LINGUA_UPDATE_STATS' );
	}

	/**
	 * The manifest URL as fetched: plus `v` and `php` (facts about the software, not a
	 * person) so the server can count installs, or `stats=off`. See docs/LICENSING.md,
	 * «Update stats». No security gate reads the query string.
	 */
	private function fetchUrl( string $manifest ): string {
		if ( $this->statsEnabled() ) {
			$args = array( 'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION );
			if ( defined( 'ZERO_LINGUA_VERSION' ) ) {
				$args = array( 'v' => (string) constant( 'ZERO_LINGUA_VERSION' ) ) + $args;
			}
		} else {
			$args = array( 'stats' => 'off' );
		}
		return $manifest . ( str_contains( $manifest, '?' ) ? '&' : '?' ) . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/** The user agent an opted-out site sends to the update server: the bare product name — no version, no address. */
	private const OPT_OUT_UA = 'WordPress';

	/**
	 * Arguments for the manifest fetch. Stats off replaces core's user agent (which carries
	 * the home URL) with the bare product name: the opt-out is enforced on our side of the wire.
	 *
	 * @return array{timeout:int|float,redirection:int,user-agent?:string}
	 */
	private function requestArgs(): array {
		$args = array( 'timeout' => 15, 'redirection' => 2 );
		if ( ! $this->statsEnabled() ) {
			$args['user-agent'] = self::OPT_OUT_UA;
		}
		return $args;
	}

	/**
	 * `http_request_args` callback: the same bare user agent on the package download when stats are off, and only
	 * for the download of OUR package — every other request on the site keeps WordPress's defaults.
	 *
	 * @param mixed  $args
	 * @param string $url
	 * @return mixed
	 */
	public function optOutDownloadArgs( $args, $url ) {
		if ( is_array( $args ) && is_string( $url ) && $url === $this->package_in_flight && ! $this->statsEnabled() ) {
			$args['user-agent'] = self::OPT_OUT_UA;
		}
		return $args;
	}

	/** The package URL currently being downloaded by verifyPackage(), else ''. */
	private string $package_in_flight = '';

	/**
	 * Suggested text for the site's privacy policy (Settings → Privacy → Policy Guide), describing the update
	 * check — the only request this plugin makes to us on its own.
	 */
	public function privacyPolicy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = $this->privacyText();
		if ( '' !== $text ) {
			wp_add_privacy_policy_content( 'Zerø Lingua', $text );
		}
	}

	/** The disclosure paragraph, or '' when there is no update server to disclose. */
	private function privacyText(): string {
		$host = $this->host();
		if ( '' === $host ) {
			return '';
		}
		$intro = sprintf(
			/* translators: %s: hostname of the update server, e.g. updates.zerolingua.studio */
			__( 'Zerø Lingua checks for its own updates by requesting a manifest from %s.', 'zero-lingua' ),
			'<code>' . esc_html( $host ) . '</code>'
		);
		$body = $this->statsEnabled()
			? __( 'Like every WordPress plugin update check, that request carries the site address and WordPress version in the standard WordPress user agent, plus the Zerø Lingua and PHP versions. The update server, run by Zerø Sense on Cloudflare with its data stored in the European Union, keeps a daily count of active sites: for each day it stores a hash of the site address under a random key that is discarded at the end of that day, together with the version numbers and the country of the request. It does not store the site address or the IP address, it does not identify any person, and once the day’s key is gone the stored hash cannot be linked to any site; the per-day totals are kept as history.', 'zero-lingua' )
			: __( 'This site has update statistics switched off (ZERO_LINGUA_UPDATE_STATS): the request carries neither the site address nor any version number, and the update server counts nothing for it.', 'zero-lingua' );
		return '<p>' . $intro . ' ' . $body . ' ' . __( 'No visitor data is involved.', 'zero-lingua' ) . '</p>';
	}

	/**
	 * Verify the package on `upgrader_pre_download`: we download and hash it ourselves and hand WordPress that
	 * file, so the hashed bytes are the installed bytes.
	 *
	 * @param mixed $reply      Short-circuit value (false = let WP download).
	 * @param mixed $package    The package URL WP is about to fetch (filterable: assume nothing).
	 * @param mixed $upgrader   The WP_Upgrader instance (unused).
	 * @param mixed $hook_extra Upgrade context; carries 'plugin' for plugin updates.
	 * @return mixed Local file path (verified), WP_Error (abort), or $reply (pass through).
	 */
	public function verifyPackage( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		$package = is_string( $package ) ? $package : '';
		$plugin  = is_array( $hook_extra ) && isset( $hook_extra['plugin'] ) && is_string( $hook_extra['plugin'] )
			? $hook_extra['plugin']
			: '';
		$info    = $this->remote();
		$ours    = null === $info ? '' : $this->field( $info, 'download_url', 'package' );

		// Ours when WordPress is upgrading THIS plugin, or when the URL is the one
		// our (signature-verified) manifest advertises. Anything else belongs to
		// another plugin's updater — pass it through untouched.
		if ( $plugin !== $this->basename && ( '' === $package || $package !== $ours ) ) {
			return $reply;
		}
		if ( null === $info ) {
			return new \WP_Error(
				'zl_update_manifest',
				__( 'Zerø Lingua update aborted: the signed update manifest could not be read, so the package cannot be verified.', 'zero-lingua' )
			);
		}
		if ( '' === $package || $package !== $ours ) {
			return new \WP_Error(
				'zl_update_stale_offer',
				__( 'Zerø Lingua update aborted: this download does not match the current signed manifest. Re-check for updates and try again.', 'zero-lingua' )
			);
		}
		if ( ! $this->packageAllowed( $package ) ) {
			return new \WP_Error(
				'zl_update_package_host',
				__( 'Zerø Lingua update aborted: the package is not served over https from the update server.', 'zero-lingua' )
			);
		}
		if ( ! $this->validSha256( $info ) ) {
			return new \WP_Error(
				'zl_update_integrity',
				__( 'Zerø Lingua update aborted: the update manifest is missing a valid SHA-256 checksum.', 'zero-lingua' )
			);
		}
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		// An opted-out site sends its bare user agent on the download too (see
		// optOutDownloadArgs) — the address does not travel to the update host on
		// either of the two requests this class makes. Scoped to this one URL and
		// removed right after, whatever download_url() returns.
		$this->package_in_flight = $package;
		add_filter( 'http_request_args', array( $this, 'optOutDownloadArgs' ), 10, 2 );
		try {
			$file = download_url( $package );
		} finally {
			remove_filter( 'http_request_args', array( $this, 'optOutDownloadArgs' ), 10 );
			$this->package_in_flight = '';
		}
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$sha = strtolower( $this->field( $info, 'sha256', 'checksum' ) );
		$got = strtolower( (string) hash_file( 'sha256', (string) $file ) );
		if ( ! hash_equals( $sha, $got ) ) {
			wp_delete_file( (string) $file );
			return new \WP_Error(
				'zl_update_checksum',
				__( 'Zerø Lingua update aborted: the downloaded package failed its integrity (SHA-256) check.', 'zero-lingua' )
			);
		}
		return $file; // hand WP the verified file so it doesn't re-download.
	}

	/** True only for an https:// URL. */
	private function isHttps( string $url ): bool {
		return '' !== $url && 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
	}

	/** Lower-cased host of $url, or '' when absent/unparsable. */
	private function hostOf( string $url ): string {
		$host = '' === $url ? null : wp_parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) ? strtolower( $host ) : '';
	}

	/**
	 * A package URL we will download: https and EXACTLY the manifest's host (whole-host match,
	 * so look-alike suffixes fail). Without the pin a forged manifest could point anywhere;
	 * an unconfigured manifest allows nothing.
	 */
	private function packageAllowed( string $url ): bool {
		if ( ! $this->isHttps( $url ) ) {
			return false;
		}
		$origin = $this->hostOf( $this->manifest() );
		return '' !== $origin && $this->hostOf( $url ) === $origin;
	}

	/**
	 * A manifest field as a trimmed string, first key that has one; non-scalars read as '' (attacker-controlled
	 * JSON). Every gate uses the same trimmed bytes, so padding cannot make two gates disagree.
	 *
	 * @param array<string,mixed> $info
	 */
	private function field( array $info, string ...$keys ): string {
		foreach ( $keys as $key ) {
			$value = $info[ $key ] ?? null;
			if ( 'requires_php' === $key && ( ! is_scalar( $value ) || ! preg_match( '/^\d+(?:\.\d+){0,3}\z/', (string) $value ) ) ) {
				continue;
			}
			if ( is_string( $value ) ) {
				return trim( $value );
			}
			if ( is_int( $value ) || is_float( $value ) ) {
				return (string) $value;
			}
		}
		return '';
	}

	/** The base64 Ed25519 public key baked into the build (constant, filterable), or ''. */
	private function pubKey(): string {
		$key      = defined( self::PUBKEY_CONST ) ? (string) constant( self::PUBKEY_CONST ) : '';
		$filtered = Hooks::filter( 'zero_lingua/update_pubkey', $key );
		return trim( is_scalar( $filtered ) ? (string) $filtered : '' );
	}

	/**
	 * The manifest MUST carry a valid Ed25519 signature over «version|download_url|sha256»: the one gate a
	 * compromised host cannot forge. No public key or no libsodium → refuse.
	 *
	 * @param array<string,mixed> $info
	 */
	private function signatureVerified( array $info ): bool {
		$pub = $this->pubKey();
		if ( '' === $pub ) {
			error_log( '[ZeroLingua] No update signing key configured (ZERO_LINGUA_UPDATE_PUBKEY is empty) — updates are refused because the manifest cannot be verified. Bake the public key into the build (see bin/sign-manifest.php).' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return false;
		}
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			error_log( '[ZeroLingua] libsodium is unavailable on this host — update manifest signatures cannot be verified, so updates are refused.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return false;
		}
		$sig     = base64_decode( $this->field( $info, 'signature' ), true );
		$pub_raw = base64_decode( $pub, true );
		if ( false === $sig || false === $pub_raw
			|| SODIUM_CRYPTO_SIGN_BYTES !== strlen( $sig )
			|| SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $pub_raw ) ) {
			return false;
		}
		$signed = $this->field( $info, 'version' )
			. '|' . $this->field( $info, 'download_url', 'package' )
			. '|' . $this->field( $info, 'sha256', 'checksum' );
		return sodium_crypto_sign_verify_detached( $sig, $signed, $pub_raw );
	}

	/**
	 * A SHA-256 checksum is exactly 64 hexadecimal characters and nothing else. Anchored with \z rather than $,
	 * which also matches before a trailing newline.
	 *
	 * @param array<string,mixed> $info
	 */
	private function validSha256( array $info ): bool {
		return 1 === preg_match( '/^[a-f0-9]{64}\z/i', $this->field( $info, 'sha256', 'checksum' ) );
	}
}
