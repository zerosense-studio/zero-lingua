<?php
/**
 * A comment or a product review is posted to wp-comments-post.php, which names no language: the page that sent
 * it does (its Referer, Router::languageOfPage()).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\Router;

final class CommentRedirect {

	/** @param (\Closure(int,string):?string)|null $permalink zero_lingua_permalink, replaceable in a test */
	public function __construct(
		private readonly Registry $registry,
		private readonly Router $router,
		private readonly ?\Closure $permalink = null
	) {}

	/** At `plugins_loaded`, like PageCallLanguage: translations load right after, in this locale. */
	public function register(): void {
		$code = 'wp-comments-post.php' === ( $GLOBALS['pagenow'] ?? '' ) ? $this->pageLanguage() : null;
		if ( null === $code ) {
			return;
		}
		$raw_locale = $this->registry->get( $code )['locale'] ?? '';
		$locale     = is_scalar( $raw_locale ) ? (string) $raw_locale : '';
		if ( '' !== $locale ) {
			add_filter( 'determine_locale', static fn() => $locale );
		}
		add_filter( 'comment_post_redirect', fn( $location, $comment ) => $this->localize( $location, $comment, $code ), 10, 2 );
	}

	/**
	 * The comment's own page in $code, wearing what core added after it (comment page,
	 * moderation query, fragment). Anything else — a theme's redirect_to — passes untouched.
	 *
	 * @param mixed $location
	 * @param mixed $comment
	 * @return mixed
	 */
	public function localize( $location, $comment, string $code ) {
		$post_id = $comment instanceof \WP_Comment ? (int) $comment->comment_post_ID : 0;
		$source  = $post_id > 0 ? (string) get_permalink( $post_id ) : '';
		// A plain permalink (`?p=`) has no URL under a language to rebase onto.
		if ( ! is_string( $location ) || '' === $source || str_contains( $source, '?' ) || ! str_starts_with( $location, $source ) ) {
			return $location;
		}
		$localized = ( $this->permalink ?? zero_lingua_permalink( ... ) )( $post_id, $code );
		if ( null === $localized || '' === $localized ) {
			return $location;
		}
		// Same slash as the source, so the tail (`comment-page-2/`, `?unapproved=`, `#comment-`) fits.
		return rtrim( $localized, '/' ) . ( str_ends_with( $source, '/' ) ? '/' : '' ) . substr( $location, strlen( $source ) );
	}

	/** The Referer's language when it is live and not the default (that one needs nothing). */
	private function pageLanguage(): ?string {
		$referer = (string) ( $_SERVER['HTTP_REFERER'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- read before wp_magic_quotes(); only its host, port and path are compared.
		$code    = $this->router->languageOfPage( $referer );
		$default = $this->registry->default()['code'] ?? '';
		if ( null === $code || ! $this->registry->isLive( $code ) || $code === ( is_scalar( $default ) ? (string) $default : '' ) ) {
			return null;
		}
		return $code;
	}
}
