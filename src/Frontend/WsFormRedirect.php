<?php
/**
 * A WS Form Redirect action lands the visitor on the page in THEIR language: the URL is resolved to its post
 * (PostBehindUrl) and re-asked via zero_lingua_permalink, never translated as a string.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Lang\Context;
use ZeroLingua\Routing\PostBehindUrl;
use ZeroLingua\Routing\Router;

final class WsFormRedirect {

	public function __construct(
		private readonly Context $context,
		private readonly Router $router,
		private readonly PostBehindUrl $posts
	) {}

	/** Inside the dormancy gate, like every applier: the filter only fires from WS Form. */
	public function register(): void {
		add_filter( 'wsf_action_redirect_url', array( $this, 'localize' ), 10, 2 );
	}

	/**
	 * @param mixed $url  The action's URL — variables expanded and the action's
	 *                    query-string parameters already appended by WS Form.
	 * @param mixed $form The form object, for the per-form toggle.
	 * @return mixed
	 */
	public function localize( $url, $form = null ) {
		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			return $url;
		}
		if ( ! WsFormTranslator::hostActive() || ! is_object( $form )
			|| ! \WS_Form_Translate::is_plugin_translation_enabled( $form, WsFormTranslator::PLUGIN_ID ) ) {
			return $url;
		}
		$lang = $this->visitorLanguage();
		if ( null === $lang ) {
			return $url;
		}
		$post_id = $this->posts->behind( $url );
		if ( $post_id < 1 ) {
			return $url;
		}
		$localized = function_exists( 'zero_lingua_permalink' ) ? zero_lingua_permalink( $post_id, $lang ) : null;
		if ( null === $localized || '' === $localized ) {
			return $url;
		}
		return self::rebase( $url, $localized );
	}

	/** The language the visitor was reading in, or null when the request carries no evidence of one — see the class note for the two sources. */
	private function visitorLanguage(): ?string {
		if ( $this->context->translating() ) {
			return $this->context->code();
		}
		$referer = wp_get_referer();
		return is_string( $referer ) ? $this->router->languageOfPage( $referer ) : null;
	}

	/** The localized URL wearing the original's query string and fragment. */
	public static function rebase( string $original, string $localized ): string {
		$query    = (string) wp_parse_url( $original, PHP_URL_QUERY );
		$fragment = (string) wp_parse_url( $original, PHP_URL_FRAGMENT );
		$out      = $localized;
		if ( '' !== $query ) {
			$out .= ( str_contains( $out, '?' ) ? '&' : '?' ) . $query;
		}
		if ( '' !== $fragment ) {
			$out .= '#' . $fragment;
		}
		return $out;
	}
}
