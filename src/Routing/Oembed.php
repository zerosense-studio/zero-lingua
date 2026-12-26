<?php
/**
 * Localized oEmbed for core's consumers (`oembed/1.0/{embed,proxy}` and `WP_Embed` via
 * `pre_oembed_result`): resolves `oembed_request_post_id` via PostBehindUrl and re-renders
 * cross-language embeds in the URL's own language.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

use ZeroLingua\Lang\Availability;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\LanguageSwitch;
use ZeroLingua\Lang\Registry;

final class Oembed {

	/** @param (\Closure(string,array<string,mixed>):(string|false|null))|null $render Optional renderer for unit tests. */
	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context,
		private readonly Router $router,
		private readonly Availability $avail,
		private readonly LanguageSwitch $switch,
		private readonly PostBehindUrl $posts,
		private readonly ?\Closure $render = null
	) {}

	/** `oembed_request_post_id`: map a localized URL of this site to its post ID. */
	public function postId( int $post_id, string $url ): int {
		if ( '' === $url || ! HomeUrl::owns( $url ) ) {
			return $post_id;
		}
		$code = $this->router->languageOf( $url );
		$lang = $this->urlLanguage( $code );
		if ( null === $lang ) {
			return 0;
		}
		if ( null !== $code ) {
			$post_id = $this->posts->behind( $url, $code );
		} elseif ( $post_id <= 0 ) {
			HomeUrl::suspend();
			try {
				$post_id = (int) url_to_postid( $url );
			} finally {
				HomeUrl::resume();
			}
		}
		return $post_id > 0 && ! $this->avail->serves( $post_id, $lang ) ? 0 : $post_id;
	}

	/**
	 * `pre_oembed_result` (priority 11, after core's 10): re-render a local embed in the URL's
	 * language when the surrounding request speaks another, then restore the outer context.
	 *
	 * @param mixed               $result
	 * @param array<string,mixed> $args
	 * @return mixed
	 */
	public function preResult( $result, string $url, array $args ) {
		if ( ! is_string( $result ) || '' === $url || ! HomeUrl::owns( $url ) ) {
			return $result;
		}
		$lang = $this->urlLanguage( $this->router->languageOf( $url ) );
		if ( null === $lang || $lang === $this->context->code() || ! $this->switch->to( $lang ) ) {
			return $result;
		}
		try {
			if ( null !== $this->render ) {
				$html = ( $this->render )( $url, $args );
			} else {
				$data = get_oembed_response_data_for_url( $url, $args );
				$html = $data ? _wp_oembed_get_object()->data2html( $data, $url ) : false;
			}
			return is_string( $html ) ? $html : $result;
		} finally {
			$this->switch->back();
		}
	}

	private function urlLanguage( ?string $code ): ?string {
		$raw_default  = $this->registry->default()['code'] ?? '';
		$default_code = is_scalar( $raw_default ) ? (string) $raw_default : '';
		if ( null === $code ) {
			return '' !== $default_code ? $default_code : null;
		}
		return $code === $default_code || $this->registry->isLive( $code ) ? $code : null;
	}
}
