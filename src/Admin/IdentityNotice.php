<?php
/**
 * What the identity re-key kept, said to `manage_options` on every wp-admin screen: texts set
 * aside instead of deleted (TranslationMemory::storeSetAside), rows given up, approved texts
 * that no longer fit their markup (MarkupSetAside), rows left unkeyed and an unfinished pass,
 * with «Review them» into the console. Dismissable until the numbers change; the CLI is in
 * docs/HOOKS.md (Marco, 05-10). No query: one autoloaded row (Persisted::IDENTITY_NOTICE).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Core\Persisted;

final class IdentityNotice {

	/** The admin-post action (and nonce action) that dismisses the notice for these numbers. */
	public const DISMISS = 'zero_lingua_identity_notice_dismiss';

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::DISMISS, array( $this, 'dismiss' ) );
	}

	/**
	 * THE DECISION, pure: is there something to say that nobody dismissed?
	 *
	 * @param mixed $state the stored summary: {aside:int, lost:int, dismissed:string}
	 */
	public static function due( $state ): bool {
		$state = is_array( $state ) ? $state : array();
		if ( (int) ( $state['aside'] ?? 0 ) <= 0 && (int) ( $state['lost'] ?? 0 ) <= 0 && (int) ( $state['unfit'] ?? 0 ) <= 0 && (int) ( $state['unprovable'] ?? 0 ) <= 0 && empty( $state['stopped'] ) ) {
			return false;
		}
		return self::signature( $state ) !== (string) ( $state['dismissed'] ?? '' );
	}

	/**
	 * The numbers a dismissal is about: different numbers are a different notice. The first
	 * two alone while the rest are nothing, so a dismissal written before they existed holds.
	 *
	 * @param array<string,mixed> $state
	 */
	public static function signature( array $state ): string {
		$signature = self::int( $state['aside'] ?? 0 ) . '|' . self::int( $state['lost'] ?? 0 );
		$more      = array( self::int( $state['unfit'] ?? 0 ), self::int( $state['unprovable'] ?? 0 ), empty( $state['stopped'] ) ? 0 : 1 );
		return array( 0, 0, 0 ) === $more ? $signature : $signature . '|' . implode( '|', $more );
	}

	/**
	 * The sentences, without markup: at most two, in words for whoever edits the site (Marco, 05-10) — what waits
	 * for a person beside its row, and what no longer shows translated.
	 *
	 * @param array<string,mixed> $state
	 */
	public static function text( array $state ): string {
		$aside = self::int( $state['aside'] ?? 0 ) + self::int( $state['unfit'] ?? 0 );
		$lost  = self::int( $state['lost'] ?? 0 ) + self::int( $state['unprovable'] ?? 0 );
		$parts = array();
		if ( $aside > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: how many translations the update set aside for a person to look at. */
				_n( '%s translation was set aside during the update: a second version of a text that already had one, waiting for you to keep or discard it.', '%s translations were set aside during the update: second versions of texts that already had one, waiting for you to keep or discard.', $aside, 'zero-lingua' ),
				number_format_i18n( $aside )
			);
		}
		if ( $lost > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: how many translations the update could not carry over. */
				_n( '%s translation could not be carried over and its text shows untranslated: translate it again from the translation bar.', '%s translations could not be carried over and their texts show untranslated: translate them again from the translation bar.', $lost, 'zero-lingua' ),
				number_format_i18n( $lost )
			);
		} elseif ( ! empty( $state['stopped'] ) ) {
			$parts[] = __( 'The update could not carry every translation over, so some texts show untranslated: translate them again from the translation bar.', 'zero-lingua' );
		}
		return implode( ' ', $parts );
	}

	/**
	 * «Review them»: the console on the pages holding a set-aside text (`zl_scope=aside`), or ''
	 * when nothing is set aside. One button, as every notice (DECISIONS L25369).
	 *
	 * @param array<string,mixed> $state
	 */
	public static function button( array $state ): string {
		if ( self::int( $state['aside'] ?? 0 ) + self::int( $state['unfit'] ?? 0 ) <= 0 ) {
			return '';
		}
		return Notice::button( BuilderPanel::scopeUrl( 'aside' ), __( 'Review them', 'zero-lingua' ) );
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$raw = get_option( Persisted::IDENTITY_NOTICE, array() );
		if ( ! is_array( $raw ) || ! self::due( $raw ) ) {
			return;
		}
		$state = array();
		foreach ( $raw as $k => $v ) {
			$state[ (string) $k ] = $v;
		}
		echo Notice::html( 'notice-warning zl-identity-notice', esc_html( self::text( $state ) ), self::button( $state ), wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS ), self::DISMISS ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html()
	}

	private static function int( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/** Dismissed for THESE numbers, for the whole site. */
	public function dismiss(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot do that.', 'zero-lingua' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::DISMISS );
		$state = get_option( Persisted::IDENTITY_NOTICE, array() );
		$state = is_array( $state ) ? $state : array();
		$state['dismissed'] = self::signature( $state );
		update_option( Persisted::IDENTITY_NOTICE, $state, true );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
