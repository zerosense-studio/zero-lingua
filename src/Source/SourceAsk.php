<?php
/**
 * «Your content is taken to be written in Polski»: asked once a fresh install has seeded its source (L26709),
 * one sentence with the language select and «Use this».
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Source;

use ZeroLingua\Admin\Notice;
use ZeroLingua\Admin\Settings;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Catalog;
use ZeroLingua\Lang\Registry;

final class SourceAsk {

	/** The admin-post action and its nonce action. */
	public const ACTION = 'zero_lingua_source_ask';

	public function __construct( private readonly Settings $settings ) {}

	/** The code a fresh install proposed and nobody has answered yet, or ''. */
	public static function pending(): string {
		$raw = get_option( Persisted::SOURCE_ASK, '' );
		return is_scalar( $raw ) ? (string) $raw : '';
	}

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'answer' ) );
	}

	public function render(): void {
		$code = self::pending();
		if ( '' === $code || ! current_user_can( 'manage_options' ) || Notice::dismissed( 'source_ask', $code ) ) {
			return;
		}
		$options = '';
		foreach ( Catalog::all() as $each => $entry ) {
			$options .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $each ), selected( $each, $code, false ), esc_html( $entry['native_name'] ) );
		}
		$name        = (string) ( Catalog::entry( $code )['native_name'] ?? $code );
		$raw_refused = get_transient( self::ACTION . get_current_user_id() );
		$refused     = is_scalar( $raw_refused ) ? (string) $raw_refused : '';
		/* translators: %s: a language's name, such as Polski */
		$sentence = sprintf( esc_html__( 'Your content is taken to be written in %s. If it is written in another language, pick it: WordPress’ own language follows your answer.', 'zero-lingua' ), '<strong>' . esc_html( $name ) . '</strong>' );
		$form     = '<form id="zl-source-ask" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . self::ACTION . '">' . wp_nonce_field( self::ACTION, '_wpnonce', true, false ) . '</form>';
		$controls = '<select name="code" form="zl-source-ask" aria-label="' . esc_attr__( 'Source language', 'zero-lingua' ) . '">' . $options . '</select>'
			. ' <button type="submit" class="button button-small" form="zl-source-ask">' . esc_html__( 'Use this', 'zero-lingua' ) . '</button>';
		echo Notice::html( 'notice-info', $sentence . ( '' === $refused ? '' : ' <em>' . esc_html( $refused ) . '</em>' ), $controls, Notice::dismissUrl( 'source_ask', $code ), $form ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above and in html()
	}

	/** «Use this»: the chosen language becomes the source; a refusal is said on the next screen. */
	public function answer(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot do that.', 'zero-lingua' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$code = Registry::sanitizeCode( wp_unslash( (string) ( $_POST['code'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitizeCode() keeps [A-Za-z0-9_-]
		$out  = $this->settings->setSourceLanguage( $code );
		if ( isset( $out['refused'] ) ) {
			set_transient( self::ACTION . get_current_user_id(), is_scalar( $out['refused'] ) ? (string) $out['refused'] : '', MINUTE_IN_SECONDS );
		} else {
			update_option( Persisted::SOURCE_ASK, '', true );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
