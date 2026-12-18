<?php
/**
 * A translation saved back as the original (Store\SavedBack, L26873), said in wp-admin to an administrator or
 * to whoever edits that post: the newest, with «It is right as it is».
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\SavedBack;

use ZeroLingua\Admin\BuilderPanel;
use ZeroLingua\Admin\Notice;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Store\SavedBack;
use ZeroLingua\Store\TranslationMemory;

final class SavedBackNotice {

	/** @param \Closure(string):string $name a language's name from its code (LanguageNotice::name()) */
	public function __construct( private readonly TranslationMemory $tm, private readonly \Closure $name ) {}

	/** Is there anything to say? The autoloaded flag, never the findings: no query. */
	public static function active(): bool {
		$on = get_option( Persisted::SAVED_BACK_ON );
		return is_scalar( $on ) && 1 === (int) $on;
	}

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/** The sentence, plain text; the quote drops its own final full stop (the sentence's closes it). */
	public static function text( string $language, string $text, string $title ): string {
		$text = rtrim( mb_strimwidth( wp_strip_all_tags( $text ), 0, 80, '…' ), '.' );
		return '' === $title
			/* translators: 1: a language's name, 2: the text saved as the original. */
			? sprintf( __( 'This original looks like its %1$s translation, saved back as the original: “%2$s”.', 'zero-lingua' ), $language, $text )
			/* translators: 1: a language's name, 2: the text saved as the original, 3: the page's title. */
			: sprintf( __( 'This original on “%3$s” looks like its %1$s translation, saved back as the original: “%2$s”.', 'zero-lingua' ), $language, $text, $title );
	}

	public function render(): void {
		foreach ( current_user_can( 'edit_posts' ) ? SavedBack::all()['found'] : array() as $hash => $row ) {
			$hash = (string) $hash;
			$post = (int) $row['post'];
			$text = Notice::dismissed( 'saved-back', $hash ) || ( current_user_can( 'manage_options' ) || ( $post > 0 && current_user_can( 'edit_post', $post ) ) ) ? $this->tm->rows()->sourcesForHashes( array( $hash ) )[ $hash ] ?? null : '';
			if ( null === $text || Notice::dismissed( 'saved-back', $hash ) ) {
				SavedBack::forget( $hash, null !== $text );
				Notice::forget( 'saved-back' );
			} elseif ( '' !== $text ) {
				$right = Notice::dismissUrl( 'saved-back', $hash );
				$open  = $post > 0 ? Notice::button( BuilderPanel::postUrl( $post ), __( 'Open it', 'zero-lingua' ) ) . ' ' : '';
				echo Notice::html( 'notice-warning zl-saved-back-notice', esc_html( self::text( ( $this->name )( (string) $row['lang'] ), $text, $post > 0 ? get_the_title( $post ) : '' ) ), $open . ( '' === $right ? '' : Notice::button( $right, __( 'It is right as it is', 'zero-lingua' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html() and here.
				return;
			}
		}
	}
}
