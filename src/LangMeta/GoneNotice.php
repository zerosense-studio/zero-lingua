<?php
/**
 * Admin notice for deleted attachments/posts whose per-language references were automatically cleared so the
 * page keeps serving the original.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\LangMeta;

use ZeroLingua\Admin\Notice;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Frontend\PerLanguageMeta;
use ZeroLingua\Lang\Registry;

final class GoneNotice {

	private const NOTICE_ID = 'lang-meta-gone';
	private const CAP       = 20;

	public function __construct( private readonly Registry $registry ) {}

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Append cleared references (deduped by post+key+lang), capped at CAP.
	 *
	 * @param list<array{post:int,key:string,lang:string,file:string,type?:string}> $entries
	 */
	public static function record( array $entries ): void {
		if ( array() === $entries ) {
			return;
		}
		$all = self::all();
		foreach ( $entries as $entry ) {
			$sig         = $entry['post'] . '|' . $entry['key'] . '|' . $entry['lang'];
			$all[ $sig ] = array(
				'post' => (int) $entry['post'],
				'key'  => (string) $entry['key'],
				'lang' => (string) $entry['lang'],
				'file' => (string) $entry['file'],
				'type' => (string) ( $entry['type'] ?? Fields::TYPE_ATTACHMENT ),
			);
		}
		if ( count( $all ) > self::CAP ) {
			$all = array_slice( $all, - self::CAP, null, true );
		}
		update_option( Persisted::LANG_META_GONE, $all, false );
		Notice::forget( self::NOTICE_ID );
	}

	/** Remove one entry once the editor replaces the value or dismisses it. */
	public static function forget( int $post_id, string $key, string $lang ): void {
		$all = self::all();
		$sig = $post_id . '|' . $key . '|' . $lang;
		if ( ! isset( $all[ $sig ] ) ) {
			return;
		}
		unset( $all[ $sig ] );
		self::persist( $all );
	}

	/** @return array<string,array{post:int,key:string,lang:string,file:string,type?:string}> */
	public static function all(): array {
		$raw = get_option( Persisted::LANG_META_GONE, array() );
		return is_array( $raw ) ? $raw : array();
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$all = self::all();
		if ( array() === $all ) {
			return;
		}
		$pruned = false;
		$shown  = array();
		foreach ( $all as $sig => $row ) {
			$post = get_post( (int) ( $row['post'] ?? 0 ) );
			if ( ! $post instanceof \WP_Post || 'trash' === $post->post_status ) {
				unset( $all[ $sig ] );
				$pruned = true;
				continue;
			}
			$map = get_post_meta( $post->ID, PerLanguageMeta::MAP, true );
			if ( is_array( $map ) && ! empty( $map[ $row['key'] ][ $row['lang'] ] ) ) {
				unset( $all[ $sig ] );
				$pruned = true;
				continue;
			}
			$shown[ $sig ] = array( 'row' => $row, 'post' => $post );
		}
		if ( $pruned ) {
			self::persist( $all );
		}
		if ( array() === $shown ) {
			return;
		}
		$digest = md5( implode( ',', array_keys( $shown ) ) );
		if ( Notice::dismissed( self::NOTICE_ID, $digest ) ) {
			return;
		}
		$first   = reset( $shown );
		$row     = $first['row'];
		$post    = $first['post'];
		$is_post = Fields::TYPE_POST === ( $row['type'] ?? Fields::TYPE_ATTACHMENT );
		$lang      = $this->registry->get( (string) $row['lang'] );
		$raw_lname = $lang['native_name'] ?? $lang['english_name'] ?? $row['lang'];
		$lname     = is_scalar( $raw_lname ) ? (string) $raw_lname : (string) $row['lang'];
		$title   = '' !== $post->post_title ? $post->post_title : '#' . $post->ID;
		$extra   = count( $shown ) - 1;
		$text    = $is_post
			? sprintf(
				/* translators: 1: deleted item title, 2: post title, 3: language name. */
				__( '“%1$s” was deleted; %2$s (%3$s) now serves the original.', 'zero-lingua' ),
				(string) $row['file'],
				$title,
				$lname
			)
			: sprintf(
				/* translators: 1: deleted filename, 2: post title, 3: language name. */
				__( '“%1$s” was deleted; %2$s (%3$s) now serves the original until you choose another file.', 'zero-lingua' ),
				(string) $row['file'],
				$title,
				$lname
			);
		if ( $extra > 0 ) {
			/* translators: %d: number of additional affected language versions. */
			$text .= ' ' . sprintf( _n( '(%d more version affected.)', '(%d more versions affected.)', $extra, 'zero-lingua' ), $extra );
		}
		$edit = get_edit_post_link( $post->ID, 'raw' );
		$btn  = $edit && ! $is_post ? Notice::button( $edit . '#zl-lm-field-' . sanitize_html_class( (string) $row['key'] ), __( 'Choose another file', 'zero-lingua' ) ) : '';
		echo Notice::html( 'notice-warning zl-lang-meta-notice', esc_html( $text ), $btn, Notice::dismissUrl( self::NOTICE_ID, $digest ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html() and above.
	}

	/** @param array<string,array{post:int,key:string,lang:string,file:string,type?:string}> $all */
	private static function persist( array $all ): void {
		if ( array() === $all ) {
			delete_option( Persisted::LANG_META_GONE );
			Notice::forget( self::NOTICE_ID );
		} else {
			update_option( Persisted::LANG_META_GONE, $all, false );
		}
	}
}
