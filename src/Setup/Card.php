<?php
/**
 * The setup card's markup: one form, one submit (Setup::answer()). Radio sub-panels open via CSS `:has()`
 * (assets/setup.css). Pro license activates live via AJAX to unlock AI and MCP options.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Setup;

use ZeroLingua\AI\AiSettings;
use ZeroLingua\Brand;
use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Core\WpmlCompat;
use ZeroLingua\Lang\Catalog;
use ZeroLingua\Lang\Registry;
use ZeroLingua\License\License;
use ZeroLingua\Source\FirstSource;

final class Card {

	/** Where a license is bought. */
	private const BUY = 'https://zerolingua.studio/';

	/** Languages shown immediately as pills; the rest are added via the search box below. */
	private const COMMON = array( 'en', 'es', 'fr', 'de', 'it', 'pt', 'ca', 'nl' );

	/** @param array{source?:string,targets?:list<string>,ai?:bool|string,provider?:string,refused?:string} $kept */
	public static function render( Registry $registry, array $kept, bool $wpml, ?bool $pro_active = null ): void {
		$head = '<span class="zllaunch__seal">' . Brand::svg( 'currentColor', 'width="22" height="22"' ) . '</span>';
		if ( $wpml ) {
			echo '<section class="zlsetup">' . $head . '<h2 class="zlsetup__title">' . esc_html__( 'You’re coming from WPML', 'zero-lingua' ) . '</h2>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Brand::svg() is ours
				. '<p class="zlsetup__lead">' . esc_html__( 'Your languages, translations and menus come across in one import. Translation is paused until then.', 'zero-lingua' ) . '</p>'
				. '<p class="zlsetup__go"><a class="zlmig-btn zlmig-btn--ink zllaunch__cta" href="' . esc_url( admin_url( 'admin.php?page=zl-wpml-import' ) ) . '">' . esc_html__( 'Import from WPML →', 'zero-lingua' ) . '</a>'
				. '<a class="zlsetup__skip" href="' . esc_url( admin_url( 'admin.php?page=' . Setup::PAGE . '&fresh=1' ) ) . '">' . esc_html__( 'Start without importing', 'zero-lingua' ) . '</a></p></section>';
			return;
		}
		$kept_source = (string) ( $kept['source'] ?? '' );
		$guessed     = '' === $kept_source ? FirstSource::guess() : '';
		$def_code    = $registry->default()['code'] ?? '';
		$source      = '' !== $kept_source ? $kept_source : ( '' !== $guessed && count( $registry->all() ) <= 1 ? $guessed : ( is_string( $def_code ) ? $def_code : '' ) );
		$targets     = $kept['targets'] ?? array();
		$options     = '';
		$chips       = '';
		foreach ( Catalog::all() as $code => $entry ) {
			$options .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $code ), selected( $code, $source, false ), esc_html( $entry['native_name'] ) );
			$is_extra = ! in_array( $code, self::COMMON, true );
			$picked   = in_array( $code, $targets, true ) && $code !== $source;
			$hidden   = $code === $source || ( $is_extra && ! $picked );
			$meta     = ( $is_extra ? ' data-extra="1"' : '' ) . ' data-native="' . esc_attr( $entry['native_name'] ) . '" data-en="' . esc_attr( $entry['english_name'] ) . '"';
			$chips   .= sprintf( '<label class="zlsetup__chip"%s><input type="checkbox" name="targets[]" value="%s"%s%s><span>%s</span></label>', $hidden ? ' hidden' : '', esc_attr( $code ), checked( $picked, true, false ), $meta, esc_html( $entry['native_name'] ) );
		}
		$pro               = $pro_active ?? ( new License() )->knownUnlocked();
		$wp_ready          = function_exists( 'wp_supports_ai' ) && \ZeroLingua\WpAi\WpAiBridge::ready();
		$wp_connectors     = $wp_ready ? \ZeroLingua\WpAi\WpAiBridge::connectors() : array();
		$selected_provider = '' !== ( $kept['provider'] ?? '' ) ? (string) $kept['provider'] : ( $wp_ready ? 'wp' : '' );
		$provider_ids      = array_values( array_diff( AiSettings::PROVIDERS, array( 'wp' ) ) );
		if ( $wp_ready ) {
			array_unshift( $provider_ids, 'wp' );
		}
		$labels    = array(
			'wp'     => __( 'WordPress AI', 'zero-lingua' ),
			'openai' => 'OpenAI',
			'deepl'  => 'DeepL',
		);
		$providers = '';
		foreach ( $provider_ids as $id ) {
			$providers .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $id ), selected( $id, $selected_provider, false ), esc_html( $labels[ $id ] ?? ucfirst( $id ) ) );
		}
		$is_wp      = $wp_ready && 'wp' === $selected_provider;
		$conn_names = implode( ', ', array_values( $wp_connectors ) );
		if ( '' !== $conn_names ) {
			/* translators: %s: comma-separated list of active WordPress AI connectors, e.g. "Anthropic" or "Anthropic, OpenAI". */
			$wp_note = sprintf( __( 'Using your WordPress AI connector (%s). No API key needed here.', 'zero-lingua' ), $conn_names );
		} else {
			$wp_note = __( 'Using your WordPress AI connector. No API key needed here.', 'zero-lingua' );
		}
		$ai_yes_lbl = $wp_ready ? __( 'With AI', 'zero-lingua' ) : __( 'With my AI key', 'zero-lingua' );
		$ai_yes_sub = $wp_ready ? __( 'WordPress AI, Claude, OpenAI', 'zero-lingua' ) : 'Claude, OpenAI, Gemini, DeepL';
		$ai_raw     = $kept['ai'] ?? false;
		$ai_mode    = true === $ai_raw || 'yes' === $ai_raw ? 'yes' : ( 'mcp' === $ai_raw ? 'mcp' : 'no' );
		$follows    = '' !== $guessed && $guessed === $source
			? esc_html__( 'We read a few of your pages to guess.', 'zero-lingua' )
			: esc_html__( 'Matched your WordPress language.', 'zero-lingua' );
		$asleep     = WpmlCompat::importer() ? '' : '<p class="zlsetup__hint">' . esc_html__( 'Until you continue, Zerø Lingua reads nothing more and visitors see your site as it is.', 'zero-lingua' ) . '</p>';
		$go_home    = __( 'Translate my homepage →', 'zero-lingua' );
		$go_ai      = __( 'Translate my homepage with AI →', 'zero-lingua' );
		$go_mcp     = __( 'Save languages & open console →', 'zero-lingua' );
		$go_label   = 'mcp' === $ai_mode ? $go_mcp : ( 'yes' === $ai_mode ? $go_ai : $go_home );
		$search_ph  = __( 'Add another language…', 'zero-lingua' );
		$empty_lbl  = __( 'No matching languages', 'zero-lingua' );
		$search_ico = '<svg class="zlsetup__find-ico" viewBox="0 0 16 16" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="7" cy="7" r="4.5"/><path d="M10.5 10.5 14 14"/></svg>';
		$search_box = '<div class="zlsetup__search">' . $search_ico
			. '<input type="search" class="zlsetup__find" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="zlsetup-lang-results" placeholder="' . esc_attr( $search_ph ) . '" aria-label="' . esc_attr( $search_ph ) . '" autocomplete="off">'
			. '<div id="zlsetup-lang-results" class="zlsetup__results" hidden role="listbox" data-empty="' . esc_attr( $empty_lbl ) . '"></div>'
			. '</div>';
		$pro_lbl    = __( 'Pro', 'zero-lingua' );
		$pro_tag    = '<span class="zlsetup__tag zlsetup__tag--pro' . ( $pro ? ' is-on' : '' ) . '" data-pro-tag>' . ( $pro ? '✓ ' : '' ) . esc_html( $pro_lbl ) . '</span>';
		$free_tag   = '<span class="zlsetup__tag zlsetup__tag--free">' . esc_html__( 'Free', 'zero-lingua' ) . '</span>';
		$buy_link   = '<a href="' . esc_url( self::BUY ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get Pro ↗', 'zero-lingua' ) . '</a>';
		$ai_gate_tx = sprintf(
			/* translators: %s: «Get Pro ↗» link */
			esc_html__( 'Translate inside WordPress with your own Claude, OpenAI, Gemini, or DeepL key. Requires Pro. %s', 'zero-lingua' ),
			$buy_link
		);
		$mcp_gate_t = sprintf(
			/* translators: %s: «Get Pro ↗» link */
			esc_html__( 'Connect Claude Code, Cursor, or any MCP client directly to your site with no provider API key. Requires Pro. %s', 'zero-lingua' ),
			$buy_link
		);
		$lic_nonce  = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( Setup::ACTION . '_license' ) : '';
		$rest_nonce = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'wp_rest' ) : '';
		$gate_html  = static function ( string $copy, string $field_name ) use ( $pro ): string {
			return '<div class="zlsetup__gate"' . ( $pro ? ' hidden' : '' ) . '>'
				. '<p class="zlsetup__pane-lead">' . $copy . '</p>'
				. '<div class="zlsetup__pro-row">'
				. '<input type="text" name="' . esc_attr( $field_name ) . '" class="zlsetup__lic" autocomplete="off" placeholder="' . esc_attr__( 'Paste your Pro license key', 'zero-lingua' ) . '" aria-label="' . esc_attr__( 'Pro license key', 'zero-lingua' ) . '">'
				. '<button type="button" class="zlsetup__pro-btn">' . esc_html__( 'Activate', 'zero-lingua' ) . '</button>'
				. '</div>'
				. '<p class="zlsetup__pro-msg" role="status" aria-live="polite" hidden></p>'
				. '</div>';
		};
		$site_url   = function_exists( 'home_url' ) ? rtrim( (string) home_url(), '/' ) : '';
		$blogname   = get_option( 'blogname', '' );
		$site_name  = trim( wp_strip_all_tags( is_scalar( $blogname ) ? (string) $blogname : '' ) );
		$is_local   = self::isLocalSite( $site_url );
		$endpoint   = function_exists( 'rest_url' ) ? (string) rest_url( 'zero-lingua/v1/mcp' ) : $site_url . '/wp-json/zero-lingua/v1/mcp';
		$core_rest  = function_exists( 'rest_url' ) ? (string) rest_url( 'wp/v2/' ) : $site_url . '/wp-json/wp/v2/';
		$user_obj   = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$user_login = $user_obj && isset( $user_obj->user_login ) ? (string) $user_obj->user_login : '';
		$app_pw_ok  = $user_obj && function_exists( 'wp_is_application_passwords_available_for_user' ) ? (bool) wp_is_application_passwords_available_for_user( $user_obj ) : true;
		$is_https   = ( function_exists( 'is_ssl' ) && is_ssl() ) || str_starts_with( $site_url, 'https://' ) || $is_local;
		$mcp_rem_on = SiteOptions::mcpRemote();
		$local_lead = $is_local
			? __( 'This site is running locally, so cloud AI apps cannot reach its URL. Connect from your computer with Local MCP.', 'zero-lingua' )
			: __( 'Add this MCP server to your agent and generate a dedicated WordPress application password.', 'zero-lingua' );
		$to_local   = '<button type="button" class="zlsetup__link-btn" data-mcp-switch="local">' . esc_html__( 'Show local setup', 'zero-lingua' ) . '</button>';
		$to_remote  = '<button type="button" class="zlsetup__link-btn" data-mcp-switch="remote">' . esc_html( $is_local ? __( 'Show remote URL', 'zero-lingua' ) : __( 'Show remote setup', 'zero-lingua' ) ) . '</button>';
		$remote_alt = sprintf(
			/* translators: %s: «Show local setup» button */
			esc_html__( 'Need a local npx server? %s', 'zero-lingua' ),
			$to_local
		);
		$local_alt  = $is_local
			? sprintf(
				/* translators: %s: «Show remote URL» button */
				esc_html__( 'Using a local client over HTTPS? %s', 'zero-lingua' ),
				$to_remote
			)
			: sprintf(
				/* translators: %s: «Show remote setup» button */
				esc_html__( 'Prefer connecting by URL? %s', 'zero-lingua' ),
				$to_remote
			);
		$pw_cell    = $app_pw_ok
			? '<button type="button" class="zlsetup__mini-btn zlsetup__pw-btn">' . esc_html__( 'Create password', 'zero-lingua' ) . '</button>'
			: '<span class="zlsetup__pw-off">' . esc_html__( 'Application passwords require HTTPS.', 'zero-lingua' ) . '</span>';
		$panel_attr = ' data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '"'
			. ' data-nonce="' . esc_attr( $lic_nonce ) . '"'
			. ' data-checking="' . esc_attr__( 'Checking…', 'zero-lingua' ) . '"'
			. ' data-pro-label="' . esc_attr( $pro_lbl ) . '"'
			. ' data-err="' . esc_attr__( 'Could not reach the license server.', 'zero-lingua' ) . '"';
		$mcp_attr   = ' data-rest="' . esc_url( $core_rest ) . '"'
			. ' data-rest-nonce="' . esc_attr( $rest_nonce ) . '"'
			. ' data-site="' . esc_attr( $site_url ) . '"'
			. ' data-site-name="' . esc_attr( $site_name ) . '"'
			. ' data-endpoint="' . esc_url( $endpoint ) . '"'
			. ' data-user="' . esc_attr( $user_login ) . '"'
			. ' data-copy-label="' . esc_attr__( 'Copy', 'zero-lingua' ) . '"'
			. ' data-copy-error="' . esc_attr__( 'Select and copy manually', 'zero-lingua' ) . '" data-copied="' . esc_attr__( 'Copied', 'zero-lingua' ) . '"'
			. ' data-creating="' . esc_attr__( 'Creating…', 'zero-lingua' ) . '"'
			. ' data-pw-note="' . esc_attr__( 'Copy this password now. WordPress only shows it once.', 'zero-lingua' ) . '"'
			. ' data-pw-err="' . esc_attr__( 'WordPress refused to create the password.', 'zero-lingua' ) . '"';
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- every piece is escaped where it is built
		echo '<form class="zlsetup" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . $head
			. '<input type="hidden" name="action" value="' . esc_attr( Setup::ACTION ) . '">' . wp_nonce_field( Setup::ACTION, '_wpnonce', true, false )
			. '<h2 class="zlsetup__title">' . esc_html__( 'Let’s translate your site', 'zero-lingua' ) . '</h2>'
			. '<p class="zlsetup__lead">' . esc_html__( 'Three answers, then your site is ready to translate.', 'zero-lingua' ) . '</p>'
			. ( isset( $kept['refused'] ) ? '<p class="zlsetup__refused" role="alert">' . esc_html( $kept['refused'] ) . '</p>' : '' )
			. '<fieldset class="zlsetup__step"><legend>' . esc_html__( 'Your content is written in', 'zero-lingua' ) . '</legend>'
			. '<select name="source" aria-describedby="zlsetup-source-why">' . $options . '</select>'
			. '<p class="zlsetup__hint" id="zlsetup-source-why">' . $follows . '</p></fieldset>'
			. '<fieldset class="zlsetup__step"><legend>' . esc_html__( 'Translate it into', 'zero-lingua' ) . '</legend>'
			. '<div class="zlsetup__chips">' . $chips . '</div>' . $search_box
			. '<p class="zlsetup__hint">' . esc_html__( 'You can add or remove languages later. Nobody sees them until you show them to visitors.', 'zero-lingua' ) . '</p></fieldset>'
			. '<fieldset class="zlsetup__step zlsetup__ai"><legend>' . esc_html__( 'How will you translate?', 'zero-lingua' ) . '</legend>'
			. '<div class="zlsetup__modes">'
				. '<label class="zlsetup__mode"><input type="radio" name="ai" value="no" id="zlsetup-ai-no"' . checked( 'no', $ai_mode, false ) . '>'
					. '<span class="zlsetup__mode-top"><span class="zlsetup__mode-name">' . esc_html__( 'By hand', 'zero-lingua' ) . '</span>' . $free_tag . '</span>'
					. '<span class="zlsetup__mode-sub">' . esc_html__( 'Directly on your pages', 'zero-lingua' ) . '</span></label>'
				. '<label class="zlsetup__mode"><input type="radio" name="ai" value="yes" id="zlsetup-ai-yes"' . checked( 'yes', $ai_mode, false ) . '>'
					. '<span class="zlsetup__mode-top"><span class="zlsetup__mode-name">' . esc_html( $ai_yes_lbl ) . '</span>' . $pro_tag . '</span>'
					. '<span class="zlsetup__mode-sub">' . esc_html( $ai_yes_sub ) . '</span></label>'
				. '<label class="zlsetup__mode"><input type="radio" name="ai" value="mcp" id="zlsetup-ai-mcp"' . checked( 'mcp', $ai_mode, false ) . '>'
					. '<span class="zlsetup__mode-top"><span class="zlsetup__mode-name">' . esc_html__( 'AI agent (MCP)', 'zero-lingua' ) . '</span>' . $pro_tag . '</span>'
					. '<span class="zlsetup__mode-sub">Claude Code, Cursor, Codex</span></label>'
			. '</div>'
			. '<div class="zlsetup__panel"' . $panel_attr . '>'
				. '<div class="zlsetup__pane zlsetup__pane--no">'
					. '<p class="zlsetup__pane-lead"><strong>' . esc_html__( 'Translating by hand is always free.', 'zero-lingua' ) . '</strong> ' . esc_html__( 'Open any page on your site and translate text directly in place with the translation bar.', 'zero-lingua' ) . '</p>'
					. '<p class="zlsetup__hint">' . esc_html__( 'You can add an AI key or connect an MCP agent later anytime from the console.', 'zero-lingua' ) . '</p>'
				. '</div>'
				. '<div class="zlsetup__pane zlsetup__pane--yes">'
					. $gate_html( $ai_gate_tx, 'license' )
					. '<div class="zlsetup__keys"' . ( $pro ? '' : ' hidden' ) . '>'
						. '<div class="zlsetup__keys-row">'
							. '<label>' . esc_html__( 'Provider', 'zero-lingua' ) . ' <select name="provider">' . $providers . '</select></label>'
							. '<div class="zlsetup__key-wrap"' . ( $is_wp ? ' hidden' : '' ) . '><label>' . esc_html__( 'API key', 'zero-lingua' ) . ' <input type="password" name="key" autocomplete="off" placeholder="' . esc_attr( 'gemini' === $selected_provider ? 'AIza...' : ( 'deepl' === $selected_provider ? 'xxxxxxxx-xxxx-...:fx' : ( 'openai' === $selected_provider ? 'sk-...' : 'sk-ant-...' ) ) ) . '"></label></div>'
						. '</div>'
						. ( $wp_ready ? '<p class="zlsetup__hint zlsetup__wpai"' . ( $is_wp ? '' : ' hidden' ) . '>' . esc_html( $wp_note ) . '</p>' : '' )
						. '<p class="zlsetup__hint">' . esc_html__( 'Stored on your site only. You can leave it empty and add it later.', 'zero-lingua' ) . '</p>'
					. '</div>'
				. '</div>'
				. '<div class="zlsetup__pane zlsetup__pane--mcp">'
					. $gate_html( $mcp_gate_t, 'mcp_license' )
					. '<div class="zlsetup__mcp"' . ( $pro ? '' : ' hidden' ) . $mcp_attr . '>'
						. '<div class="zlsetup__mcp-pane" data-mcp-pane="remote"' . ( $is_local ? ' hidden' : '' ) . '>'
							. '<p class="zlsetup__pane-lead">' . esc_html__( 'Connect directly in one click or paste this endpoint into Claude, Cursor, or VS Code (OAuth over HTTPS):', 'zero-lingua' ) . '</p>'
							. '<div class="zlsetup__mcp-links">'
								. '<button type="button" class="zlsetup__act-main" data-mcp-open="claude">' . esc_html__( 'Connect in Claude ↗', 'zero-lingua' ) . '</button>'
								. '<button type="button" class="zlsetup__act-sec" data-mcp-open="cursor">Cursor ↗</button>'
								. '<button type="button" class="zlsetup__act-sec" data-mcp-open="vscode">VS Code ↗</button>'
							. '</div>'
							. '<div class="zlsetup__code-row"><code class="zlsetup__code">' . esc_html( $endpoint ) . '</code><button type="button" class="zlsetup__mini-btn" data-copy="' . esc_attr( $endpoint ) . '">' . esc_html__( 'Copy', 'zero-lingua' ) . '</button></div>'
							. '<label class="zlsetup__switch"><input type="checkbox" role="switch" name="mcp_remote" value="1"' . checked( $mcp_rem_on, true, false ) . '><span class="zlsetup__switch-track" aria-hidden="true"></span><span>' . esc_html__( 'Enable remote MCP endpoint', 'zero-lingua' ) . '</span></label>'
							. ( $is_https ? '' : '<p class="zlsetup__hint">' . esc_html__( 'Remote MCP requires HTTPS on live sites.', 'zero-lingua' ) . '</p>' )
							. '<p class="zlsetup__hint">' . $remote_alt . ' · ' . esc_html__( 'Manage anytime in Settings → Agents & CLI.', 'zero-lingua' ) . '</p>'
						. '</div>'
						. '<div class="zlsetup__mcp-pane" data-mcp-pane="local"' . ( $is_local ? '' : ' hidden' ) . '>'
							. '<p class="zlsetup__pane-lead">' . esc_html( $local_lead ) . '</p>'
							. '<details class="zlsetup__mcp-more">'
								. '<summary>' . esc_html__( 'Show connection details (JSON & app password)', 'zero-lingua' ) . '</summary>'
								. '<div class="zlsetup__mcp-grid">'
									. '<span class="zlsetup__mcp-k">' . esc_html__( 'command', 'zero-lingua' ) . '</span><span class="zlsetup__mcp-v">npx -y @zerolingua/mcp</span>'
									. '<span class="zlsetup__mcp-k">ZL_SITE_URL</span><span class="zlsetup__mcp-v">' . esc_html( $site_url ) . '</span>'
									. '<span class="zlsetup__mcp-k">ZL_USER</span><span class="zlsetup__mcp-v">' . esc_html( $user_login ) . '</span>'
									. '<span class="zlsetup__mcp-k">ZL_APP_PASSWORD</span><span class="zlsetup__mcp-v zlsetup__pw-cell">' . $pw_cell . '</span>'
								. '</div>'
								. '<div class="zlsetup__mcp-actions" hidden>'
									. '<button type="button" class="zlsetup__act-main" data-copy-kind="prompt">' . esc_html__( 'Copy prompt for agent', 'zero-lingua' ) . '</button>'
									. '<button type="button" class="zlsetup__act-sec" data-copy-kind="json">' . esc_html__( 'Copy JSON', 'zero-lingua' ) . '</button>'
								. '</div>'
								. '<p class="zlsetup__pw-note" role="status" aria-live="polite" hidden></p>'
							. '</details>'
							. '<p class="zlsetup__hint">' . $local_alt . ' · ' . esc_html__( 'Manage anytime in Settings → Agents & CLI.', 'zero-lingua' ) . '</p>'
						. '</div>'
					. '</div>'
				. '</div>'
			. '</div>'
			. '</fieldset>'
			. '<p class="zlsetup__go"><span class="zlsetup__go-main"><button type="submit" name="do" value="go" class="zlmig-btn zlmig-btn--ink zlsetup__submit" data-label-home="' . esc_attr( $go_home ) . '" data-label-ai="' . esc_attr( $go_ai ) . '" data-label-mcp="' . esc_attr( $go_mcp ) . '"' . ( array() === $targets ? ' disabled' : '' ) . '>' . esc_html( $go_label ) . '</button>'
			. '<span class="zlsetup__need" data-zl-need' . ( array() !== $targets ? ' hidden' : '' ) . '>' . esc_html__( 'Pick at least one language', 'zero-lingua' ) . '</span></span>'
			. '<button type="submit" name="do" value="skip" class="zlsetup__skip" formnovalidate>' . esc_html__( 'Set up languages later', 'zero-lingua' ) . '</button></p>'
			. $asleep
			. '</form>';
		// phpcs:enable
	}

	/** Whether this site runs on a local host that cloud AI apps cannot reach over public HTTPS. */
	public static function isLocalSite( string $site_url ): bool {
		if ( function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type() ) {
			return true;
		}
		$host = strtolower( trim( (string) ( function_exists( 'wp_parse_url' ) ? wp_parse_url( $site_url, PHP_URL_HOST ) : parse_url( $site_url, PHP_URL_HOST ) ), '[]' ) );
		if ( '' === $host || in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ) {
			return true;
		}
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) && false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return true;
		}
		foreach ( array( '.local', '.test', '.localhost', '.ddev.site', '.lndo.site', '.internal' ) as $suffix ) {
			if ( str_ends_with( $host, $suffix ) ) {
				return true;
			}
		}
		return false;
	}
}
