<?php
/**
 * THE SHAPE OF OUR WP-ADMIN NOTICES (Marco, 06-10: «Dismiss en todos»): the mark and the sentence,
 * then a small button and «Dismiss» under it. A dismissal is for the site and for what the notice
 * says (its signature): a new signature is said again, and a notice with nothing left to say forgets
 * it (forget()), so the same news coming back later is said again. One autoloaded row, no query.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Brand;
use ZeroLingua\Core\Persisted;

final class Notice {

	/** The admin-post action that dismisses one notice; its nonce action carries the notice's id. */
	public const DISMISS = 'zero_lingua_notice_dismiss';

	public static function register(): void {
		add_action( 'admin_post_' . self::DISMISS, array( self::class, 'dismiss' ) );
	}

	/** The markup, pure: $sentence and $button already escaped; $after (a folded detail) between them. */
	public static function html( string $class, string $sentence, string $button = '', string $dismiss = '', string $after = '' ): string {
		$actions = trim( $button . ( '' === $dismiss ? '' : sprintf( ' <a href="%s">%s</a>', esc_url( $dismiss ), esc_html__( 'Dismiss', 'zero-lingua' ) ) ) );
		return '<div class="notice ' . esc_attr( $class ) . '"><p>' . wp_kses_post( Brand::noticeLabel() ) . ' ' . $sentence . '</p>' . $after . ( '' === $actions ? '' : '<p style="display:flex;gap:.75em;align-items:center">' . $actions . '</p>' ) . '</div>';
	}

	/** The one button, small: under the sentence it is the next step, not the headline. */
	public static function button( string $url, string $label, bool $new_tab = false ): string {
		return sprintf( '<a class="button button-small" href="%s"%s>%s</a>', esc_url( $url ), $new_tab ? ' target="_blank" rel="noopener"' : '', esc_html( $label ) );
	}

	public static function dismissed( string $id, string $signature ): bool {
		$all = get_option( Persisted::NOTICES, array() );
		return is_array( $all ) && ( $all[ $id ] ?? null ) === $signature;
	}

	/** Where «Dismiss» goes, '' for whoever cannot dismiss for the site. */
	public static function dismissUrl( string $id, string $signature ): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			return '';
		}
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS . '&notice=' . $id . '&said=' . rawurlencode( $signature ) ), self::DISMISS . $id );
	}

	/** Nothing left to say: the dismissal goes with it. Writes only when there was one. */
	public static function forget( string $id ): void {
		$all = get_option( Persisted::NOTICES, array() );
		if ( is_array( $all ) && isset( $all[ $id ] ) ) {
			unset( $all[ $id ] );
			update_option( Persisted::NOTICES, $all, true );
		}
	}

	public static function dismiss(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- checked by check_admin_referer() below.
		$id   = sanitize_key( wp_unslash( (string) ( $_GET['notice'] ?? '' ) ) );
		$said = sanitize_text_field( wp_unslash( (string) ( $_GET['said'] ?? '' ) ) );
		// phpcs:enable
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot do that.', 'zero-lingua' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::DISMISS . $id );
		$all        = get_option( Persisted::NOTICES, array() );
		$all        = is_array( $all ) ? $all : array();
		$all[ $id ] = $said;
		update_option( Persisted::NOTICES, $all, true );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
