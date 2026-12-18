<?php
/**
 * Network Admin settings screen (`network_admin_menu`, `manage_network_options`): shared license
 * key, AI provider/model/encrypted keys/budget, network glossary, uninstall retention switch, and
 * per-subsite overview table (`docs/MULTISITE.md` §4).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Multisite;

use ZeroLingua\AI\AiSettings;
use ZeroLingua\AI\Glossary;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Security\Secret;
use ZeroLingua\Store\Schema;

final class NetworkAdminPage {

	public const SLUG         = 'zero-lingua-network';
	public const SAVE_ACTION  = 'zl_network_save';
	public const NONCE_ACTION = 'zl_network_save';
	private const SITE_CAP    = 200;

	public function register(): void {
		add_action( 'network_admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'handleSave' ) );
	}

	public function menu(): void {
		if ( ! Network::isNetworkActive() ) {
			return;
		}
		add_submenu_page(
			'settings.php',
			'Zerø Lingua',
			'Zerø Lingua',
			'manage_network_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function handleSave(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage network settings.', 'zero-lingua' ), 403 );
		}
		check_admin_referer( self::NONCE_ACTION );
		$limited = $this->saveFromPost( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized field by field in saveFromPost()
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'updated' => '1', 'license_limited' => $limited ? '1' : false ), network_admin_url( 'settings.php' ) ) );
		exit;
	}

	/**
	 * Validate and persist network-wide Zerø Lingua settings from an unslashed POST payload.
	 *
	 * @param array<string,mixed> $post
	 */
	public function saveFromPost( array $post ): bool {
		$limited = false;
		if ( ! empty( $post['clear_license'] ) ) {
			delete_site_option( Network::OPT_LICENSE );
			$limited = self::flushSubsiteLicenseCaches();
		} else {
			$license_plain = sanitize_text_field( trim( is_scalar( $post['license_key'] ?? null ) ? (string) $post['license_key'] : '' ) );
			if ( '' !== $license_plain ) {
				$enc = Secret::encrypt( $license_plain );
				if ( '' !== $enc ) {
					update_site_option( Network::OPT_LICENSE, array( 'key' => $enc, 'updated_at' => time() ) );
					$limited = self::flushSubsiteLicenseCaches();
				}
			}
		}

		$existing = get_site_option( Network::OPT_AI, array() );
		$ai       = is_array( $existing ) ? $existing : array();
		if ( array_key_exists( 'ai_provider', $post ) ) {
			$prov           = is_scalar( $post['ai_provider'] ) ? (string) $post['ai_provider'] : '';
			$ai['provider'] = in_array( $prov, AiSettings::PROVIDERS, true ) ? $prov : 'claude';
		}
		if ( array_key_exists( 'ai_model', $post ) ) {
			$ai['model'] = sanitize_text_field( trim( is_scalar( $post['ai_model'] ) ? (string) $post['ai_model'] : '' ) );
		}
		if ( array_key_exists( 'ai_bulk_model', $post ) ) {
			$ai['bulk_model'] = sanitize_text_field( trim( is_scalar( $post['ai_bulk_model'] ) ? (string) $post['ai_bulk_model'] : '' ) );
		}
		if ( array_key_exists( 'ai_base_url', $post ) ) {
			$ai['base_url'] = esc_url_raw( trim( is_scalar( $post['ai_base_url'] ) ? (string) $post['ai_base_url'] : '' ) );
		}
		$keys  = is_array( $ai['keys'] ?? null ) ? $ai['keys'] : array();
		$in_k  = is_array( $post['ai_keys'] ?? null ) ? $post['ai_keys'] : array();
		$clr_k = is_array( $post['clear_ai_keys'] ?? null ) ? $post['clear_ai_keys'] : array();
		foreach ( AiSettings::PROVIDERS as $provider ) {
			if ( 'wp' === $provider ) {
				continue;
			}
			if ( ! empty( $clr_k[ $provider ] ) ) {
				unset( $keys[ $provider ] );
				continue;
			}
			$raw_key = trim( (string) ( $in_k[ $provider ] ?? '' ) );
			if ( '' !== $raw_key ) {
				$enc = Secret::encrypt( $raw_key );
				if ( '' !== $enc ) {
					$keys[ $provider ] = $enc;
				}
			}
		}
		$ai['keys'] = $keys;
		if ( array_key_exists( 'ai_budget_cap', $post ) ) {
			$active_prov             = in_array( $ai['provider'] ?? null, AiSettings::PROVIDERS, true ) ? (string) $ai['provider'] : 'claude';
			$budgets                 = is_array( $ai['budgets'] ?? null ) ? $ai['budgets'] : array();
			$prev_price              = is_array( $budgets[ $active_prov ] ?? null ) ? (float) ( $budgets[ $active_prov ]['price'] ?? 0.0 ) : 0.0;
			$cap_in                  = is_numeric( $post['ai_budget_cap'] ) ? (int) $post['ai_budget_cap'] : 0;
			$budgets[ $active_prov ] = array( 'cap' => max( 0, $cap_in ), 'price' => $prev_price );
			$ai['budgets']           = $budgets;
		}
		update_site_option( Network::OPT_AI, $ai );

		if ( array_key_exists( 'network_glossary', $post ) ) {
			$raw_gloss = is_scalar( $post['network_glossary'] ) ? (string) $post['network_glossary'] : '';
			$glossary  = mb_substr( sanitize_textarea_field( $raw_gloss ), 0, Glossary::MAX_RAW_BYTES );
			if ( '' === trim( $glossary ) ) {
				delete_site_option( Network::OPT_GLOSSARY );
			} else {
				update_site_option( Network::OPT_GLOSSARY, $glossary );
			}
		}

		if ( ! empty( $post['network_keep_data'] ) ) {
			update_site_option( Network::OPT_KEEP_DATA, 1 );
		} else {
			delete_site_option( Network::OPT_KEEP_DATA );
		}
		return $limited;
	}

	/**
	 * Collect per-subsite overview rows (URL, configured language codes, DB schema version, console link).
	 *
	 * @return list<array{blog_id:int,url:string,languages:string[],db_version:int,console_url:string}>
	 */
	public function subsiteRows( ?bool &$limited = null ): array {
		$rows = array();
		foreach ( Network::sites( self::SITE_CAP, $limited ) as $blog_id ) {
			$raw_home = get_option( 'home', '' );
			$home     = rtrim( is_scalar( $raw_home ) ? (string) $raw_home : '', '/' );
			$langs    = array();
			foreach ( (array) get_option( Persisted::LANGUAGES, array() ) as $entry ) {
				if ( is_array( $entry ) && ! empty( $entry['enabled'] ) && '' !== (string) ( $entry['code'] ?? '' ) ) {
					$langs[] = (string) $entry['code'];
				}
			}
			$raw_dbv = get_option( Persisted::DB_VERSION, 0 );
			$rows[]  = array(
				'blog_id'     => $blog_id,
				'url'         => '' !== $home ? $home . '/' : '',
				'languages'   => $langs,
				'db_version'  => is_numeric( $raw_dbv ) ? (int) $raw_dbv : 0,
				'console_url' => '' !== $home ? $home . '/?zero-lingua' : '',
			);
		}
		return $rows;
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage network settings.', 'zero-lingua' ), 403 );
		}
		$lic      = get_site_option( Network::OPT_LICENSE, array() );
		$has_lic  = is_array( $lic ) && '' !== Secret::decrypt( (string) ( $lic['key'] ?? '' ) );
		$ai       = get_site_option( Network::OPT_AI, array() );
		$ai       = is_array( $ai ) ? $ai : array();
		$provider = in_array( $ai['provider'] ?? null, AiSettings::PROVIDERS, true ) ? (string) $ai['provider'] : 'claude';
		$model    = (string) ( $ai['model'] ?? '' );
		$cap      = is_array( $ai['budgets'][ $provider ] ?? null ) ? (int) ( $ai['budgets'][ $provider ]['cap'] ?? 0 ) : 0;
		$raw_gloss = get_site_option( Network::OPT_GLOSSARY, '' );
		$glossary  = is_scalar( $raw_gloss ) ? (string) $raw_gloss : '';
		$keep     = ! empty( get_site_option( Network::OPT_KEEP_DATA, 0 ) );
		$sites    = $this->subsiteRows( $limited );

		echo '<div class="wrap zlnet-wrap">';
		echo '<style>.zlnet-sw{display:inline-flex;align-items:center;gap:8px;cursor:pointer}.zlnet-sw input[role="switch"]{position:absolute;opacity:0;width:1px;height:1px}.zlnet-sw-track{position:relative;display:inline-block;width:36px;height:20px;border-radius:999px;background:#8c8f94;transition:background .15s}.zlnet-sw-track::after{content:"";position:absolute;top:2px;left:2px;width:16px;height:16px;border-radius:50%;background:#fff;transition:transform .15s}.zlnet-sw input[role="switch"]:checked+.zlnet-sw-track{background:#2271b1}.zlnet-sw input[role="switch"]:checked+.zlnet-sw-track::after{transform:translateX(16px)}.zlnet-sw input[role="switch"]:focus-visible+.zlnet-sw-track{outline:2px solid #2271b1;outline-offset:2px}</style>';
		echo '<h1>' . esc_html__( 'Zerø Lingua Network Settings', 'zero-lingua' ) . '</h1>';
		if ( ! empty( $_GET['updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Network settings saved.', 'zero-lingua' ) . '</p></div>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE_ACTION ) . '">';
		wp_nonce_field( self::NONCE_ACTION );

		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="zl-net-license">' . esc_html__( 'Network license key', 'zero-lingua' ) . '</label></th><td>';
		echo '<input type="password" id="zl-net-license" name="license_key" value="" class="regular-text" autocomplete="off" placeholder="' . esc_attr( $has_lic ? __( 'Saved on network (enter a new key to replace)', 'zero-lingua' ) : __( 'Paste your network license key', 'zero-lingua' ) ) . '">';
		echo '<p class="description">' . esc_html__( 'Shared across sites in this network so each site can activate its own seat automatically.', 'zero-lingua' ) . '</p>';
		if ( $has_lic ) {
			echo '<p><label class="zlnet-sw"><input type="checkbox" role="switch" name="clear_license" value="1"><span class="zlnet-sw-track" aria-hidden="true"></span><span>' . esc_html__( 'Remove saved network license key', 'zero-lingua' ) . '</span></label></p>';
		}
		echo '</td></tr>';

		$labels = array(
			'claude' => 'Claude',
			'openai' => 'OpenAI',
			'gemini' => 'Gemini',
			'deepl'  => 'DeepL',
			'wp'     => __( 'WordPress AI', 'zero-lingua' ),
		);
		echo '<tr><th scope="row"><label for="zl-net-provider">' . esc_html__( 'Network AI provider', 'zero-lingua' ) . '</label></th><td>';
		echo '<select id="zl-net-provider" name="ai_provider">';
		foreach ( AiSettings::PROVIDERS as $p ) {
			echo '<option value="' . esc_attr( $p ) . '"' . selected( $provider, $p, false ) . '>' . esc_html( $labels[ $p ] ?? $p ) . '</option>';
		}
		echo '</select> ';
		echo '<input type="text" name="ai_model" aria-label="Model" value="' . esc_attr( $model ) . '" class="regular-text" placeholder="' . esc_attr__( 'Default model (optional)', 'zero-lingua' ) . '">';
		echo '<p class="description">' . esc_html__( 'Sites use this AI configuration automatically unless they configure their own key.', 'zero-lingua' ) . '</p>';
		foreach ( AiSettings::PROVIDERS as $p ) {
			if ( 'wp' === $p ) {
				continue;
			}
			$has_key = is_array( $ai['keys'] ?? null ) && '' !== Secret::decrypt( (string) ( $ai['keys'][ $p ] ?? '' ) );
			echo '<p><label><strong>' . esc_html( $labels[ $p ] ?? $p ) . ':</strong> ';
			echo '<input type="password" name="ai_keys[' . esc_attr( $p ) . ']" value="" class="regular-text" autocomplete="off" placeholder="' . esc_attr( $has_key ? __( 'Saved on network', 'zero-lingua' ) : __( 'API key', 'zero-lingua' ) ) . '"></label>';
			if ( $has_key ) {
				echo ' <label class="zlnet-sw"><input type="checkbox" role="switch" name="clear_ai_keys[' . esc_attr( $p ) . ']" value="1"><span class="zlnet-sw-track" aria-hidden="true"></span><span>' . esc_html__( 'Remove', 'zero-lingua' ) . '</span></label>';
			}
			echo '</p>';
		}
		echo '<p><label for="zl-net-budget">' . esc_html__( 'Default monthly budget cap per site (0 for unlimited):', 'zero-lingua' ) . ' </label>';
		echo '<input type="number" id="zl-net-budget" name="ai_budget_cap" min="0" step="1" value="' . esc_attr( (string) $cap ) . '" class="small-text"></p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="zl-net-glossary">' . esc_html__( 'Network glossary', 'zero-lingua' ) . '</label></th><td>';
		echo '<textarea id="zl-net-glossary" name="network_glossary" rows="6" class="large-text code">' . esc_textarea( $glossary ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'One rule per line. Combined with each site glossary while keeping site-specific terms first.', 'zero-lingua' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Keep data on uninstall', 'zero-lingua' ) . '</th><td>';
		echo '<label class="zlnet-sw"><input type="checkbox" role="switch" name="network_keep_data" value="1"' . checked( $keep, true, false ) . '><span class="zlnet-sw-track" aria-hidden="true"></span><span>' . esc_html__( 'Keep translations and settings across all sites if the plugin is deleted', 'zero-lingua' ) . '</span></label>';
		echo '</td></tr>';
		echo '</tbody></table>';

		submit_button( __( 'Save network settings', 'zero-lingua' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Sites in this network', 'zero-lingua' ) . '</h2>';
		if ( $limited ) {
			/* translators: %d is the maximum number of sites in the overview. */
			echo '<p>' . esc_html( sprintf( __( 'Showing the first %d sites in this network.', 'zero-lingua' ), self::SITE_CAP ) ) . '</p>';
		}
		if ( ! empty( $_GET['license_limited'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			/* translators: %d is the number of sites refreshed immediately. */
			echo '<p>' . esc_html( sprintf( __( 'License caches refreshed for the first %d sites. Other sites refresh when their caches expire.', 'zero-lingua' ), self::SITE_CAP ) ) . '</p>';
		}
		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Site', 'zero-lingua' ) . '</th>';
		echo '<th>' . esc_html__( 'Languages', 'zero-lingua' ) . '</th>';
		echo '<th>' . esc_html__( 'Schema', 'zero-lingua' ) . '</th>';
		echo '<th>' . esc_html__( 'Console', 'zero-lingua' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $sites as $site ) {
			$langs_label = array() !== $site['languages'] ? implode( ', ', $site['languages'] ) : __( 'Ready for setup', 'zero-lingua' );
			$db_label    = $site['db_version'] > 0 ? 'v' . $site['db_version'] . ( Schema::DB_VERSION === $site['db_version'] ? ' (current)' : '' ) : __( 'Ready on first visit', 'zero-lingua' );
			echo '<tr>';
			echo '<td>' . esc_html( '' !== $site['url'] ? $site['url'] : '#' . $site['blog_id'] ) . '</td>';
			echo '<td>' . esc_html( $langs_label ) . '</td>';
			echo '<td>' . esc_html( $db_label ) . '</td>';
			echo '<td>' . ( '' !== $site['console_url'] ? '<a href="' . esc_url( $site['console_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open console', 'zero-lingua' ) . '</a>' : '' ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function flushSubsiteLicenseCaches(): bool {
		foreach ( Network::sites( self::SITE_CAP, $limited, active_only: false ) as $blog_id ) {
			delete_transient( Persisted::LICENSE_STATE );
		}
		return (bool) $limited;
	}
}
