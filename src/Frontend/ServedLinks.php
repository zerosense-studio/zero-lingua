<?php
/**
 * The internal links somebody WROTE on a translated page, pointed at that language on the way out, in its own
 * buffer one priority before the HTML seam's (so the seam reads source bytes) and behind the seam's gate.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Lang\Context;
use ZeroLingua\Routing\InternalLinks;
use ZeroLingua\Routing\Router;
use ZeroLingua\Seam\HtmlSeam;
use ZeroLingua\Seam\LinkScan;
use ZeroLingua\Seam\Tokens;
use ZeroLingua\Translate\Resolver;

final class ServedLinks {

	/** One before the seam's 200: this buffer is the OUTER one, so it runs after the seam's. */
	private const PRIORITY = 199;

	/** See assembled(). */
	private int $assembled = 0;

	/** See walked(). */
	private int $walked = 0;

	/**
	 * @param LinkScan|null $scan The HTML seam's walk of the same page, when it read it
	 *                            first (Seam\LinkScan): its links are taken instead of
	 *                            walking the document again.
	 */
	public function __construct(
		private readonly Context $context,
		private readonly InternalLinks $links,
		private readonly Resolver $resolver,
		private readonly Router $router,
		private readonly ?LinkScan $scan = null
	) {}

	public function register(): void {
		add_action( 'template_redirect', array( $this, 'start' ), self::PRIORITY );
		// …and a page call's REST answer (restAnswer()): after every `rest_post_dispatch`
		// listener and `_embed`, the last moment the answer is still data, not JSON.
		add_filter( 'rest_pre_echo_response', array( $this, 'restAnswer' ), 10, 3 );
		add_filter( 'woocommerce_hydration_request_after_callbacks', array( $this, 'hydrationAnswer' ), 25, 3 );
		// …and the HTML a cart refreshes by AJAX (fragments()). Late, so a theme's own
		// fragments are in the array by then. Inert without WooCommerce.
		add_filter( 'woocommerce_add_to_cart_fragments', array( $this, 'fragments' ), 100 );
		add_filter( 'woocommerce_update_order_review_fragments', array( $this, 'fragments' ), 100 );
	}

	/**
	 * Open the buffer on a page or feed in a language whose URLs wear its prefix (a prefixed default
	 * too: a bare link would only reach its page through a 301). Flushed before the destructors (flush()).
	 * A bare default's pages are WordPress' own URL space and stay unread.
	 */
	public function start(): void {
		if ( $this->context->isUnprefixedDefault() ) {
			return;
		}
		if ( is_feed() ) {
			ob_start( array( $this, 'feed' ) );
			add_action( 'shutdown', array( $this, 'flush' ), 1 );
			return;
		}
		if ( HtmlSeam::wanted() ) {
			ob_start( array( $this, 'filter' ) );
			$this->scan?->want( static fn( \WP_HTML_Tag_Processor $tag ): ?string => self::hrefOf( $tag ) );
			add_action( 'shutdown', array( $this, 'flush' ), 1 );
		}
	}

	/**
	 * `shutdown` 1: this buffer out while what its pass uses is alive. If a snippet removes core's
	 * wp_ob_end_flush_all(), PHP flushes after the destructors and the pass would hit destroyed objects;
	 * so it leaves here, with what was opened inside it (HtmlSeam::flushBuffer()).
	 */
	public function flush(): void {
		HtmlSeam::flushBuffer( self::class . '::filter' );
		HtmlSeam::flushBuffer( self::class . '::feed' );
	}

	/**
	 * The buffer callback: the page to send — and, whatever happens inside, a page.
	 * An exception here would be an uncaught fatal inside `ob_end` (as HtmlSeam::filter()).
	 */
	public function filter( string $html ): string {
		try {
			return $this->localize( $html );
		} catch ( \Throwable $e ) {
			error_log( sprintf( '[ZeroLingua] The link pass failed on this render and served the links as written: %s: %s at %s:%d', get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a pass that stood down is a defect somebody has to see.
			return $html;
		}
	}

	/** The feed's buffer callback: the feed to send — and, whatever happens inside, a feed. */
	public function feed( string $xml ): string {
		try {
			return $this->localizeFeed( $xml );
		} catch ( \Throwable $e ) {
			error_log( sprintf( '[ZeroLingua] The link pass failed on a feed and served its links as written: %s: %s at %s:%d', get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a pass that stood down is a defect somebody has to see.
			return $xml;
		}
	}

	/**
	 * The language's feed, with the links in its items localized: each CDATA section is one piece
	 * (localizePieces()), all asked in one question; everything outside leaves byte for byte, and HTML
	 * printed escaped is left as it is.
	 */
	public function localizeFeed( string $xml ): string {
		if ( false === stripos( $xml, 'href' ) || ! str_contains( $xml, '<![CDATA[' ) ) {
			return $xml;
		}
		// Found by position, not a lazy pattern: a full-content section can be long enough
		// to hit the backtracking limit.
		$pieces = array();
		$starts = array();
		$at     = 0;
		while ( false !== ( $open = strpos( $xml, '<![CDATA[', $at ) ) ) {
			$from  = $open + 9;
			$close = strpos( $xml, ']]>', $from );
			if ( false === $close ) {
				break;
			}
			$text = substr( $xml, $from, $close - $from );
			if ( false !== stripos( $text, 'href' ) ) {
				$pieces[] = $text;
				$starts[] = $from;
			}
			$at = $close + 3;
		}
		$out    = $this->localizePieces( $pieces );
		$parts  = array();
		$cursor = 0;
		foreach ( $pieces as $i => $text ) {
			if ( ! is_string( $out[ $i ] ?? null ) || $out[ $i ] === $text ) {
				continue;
			}
			$at      = $starts[ $i ];
			$parts[] = substr( $xml, $cursor, $at - $cursor );
			$parts[] = $out[ $i ];
			$cursor  = $at + strlen( $text );
		}
		if ( array() === $parts ) {
			return $xml;
		}
		$parts[] = substr( $xml, $cursor );
		return implode( '', $parts );
	}

	/**
	 * The pass: collect every candidate href, resolve them in one go, rewrite the ones that change. One
	 * walk at most, none when the seam's walk already read these bytes (Seam\LinkScan); changed tags are
	 * rewritten on their own bytes (rewrite()).
	 */
	public function localize( string $html ): string {
		if ( ! class_exists( '\WP_HTML_Tag_Processor' ) || ! HtmlSeam::looksLikeDocument( $html ) || false === stripos( $html, 'href' ) ) {
			return $html;
		}
		$this->assembled = 0;
		$this->walked    = 0;
		$found           = $this->scan?->linksFor( $html );
		if ( null === $found ) {
			// A PREFIXED DEFAULT'S PAGE IS WALKED ONLY WHEN SOMETHING ON IT MOVES: its links
			// are almost all built under the prefix already, and the walk is costly. The hrefs
			// are found first by one cheap pattern (hrefsIn()) and asked; the walk's own
			// question then hits InternalLinks' memo. A target language's page is always walked.
			if ( $this->context->isDefault() && array() === $this->mapFor( array( self::hrefsIn( $html ) ) ) ) {
				return $html;
			}
			$this->walked = strlen( $html );
			$found        = self::linksOf( $html );
		}
		$map = $this->mapFor( array( $found ) );
		if ( array() === $map ) {
			return $html;
		}
		$out = self::rewrite( $html, $found, $map );
		if ( null === $out ) {
			return $html;
		}
		$this->assembled = strlen( $out );
		return $out;
	}

	/**
	 * THE SAME PASS OVER PIECES OF HTML THAT ARE NOT A PAGE (a REST answer, a feed, a cart fragment): each piece
	 * walked alone, all hrefs asked in ONE question.
	 *
	 * @param array<array-key,mixed> $pieces the strings to re-point; anything else rides along
	 * @return array<array-key,mixed> the same keys, the same order
	 */
	public function localizePieces( array $pieces ): array {
		if ( ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return $pieces;
		}
		$found = array();
		foreach ( $pieces as $key => $piece ) {
			if ( is_string( $piece ) && false !== stripos( $piece, 'href' ) ) {
				$links = self::linksOf( $piece );
				if ( array() !== $links ) {
					$found[ $key ] = $links;
				}
			}
		}
		$map = array() === $found ? array() : $this->mapFor( $found );
		if ( array() === $map ) {
			return $pieces;
		}
		foreach ( $found as $key => $links ) {
			$pieces[ $key ] = self::rewrite( (string) $pieces[ $key ], $links, $map ) ?? $pieces[ $key ];
		}
		return $pieces;
	}

	/**
	 * The REST answer a page's own call gets (`rest_pre_echo_response`), links in the page's language
	 * (Routing\PageCallLanguage): every string with a link through localizePieces().
	 *
	 * @param mixed $result  the answer's data, as WP_REST_Server is about to encode it
	 * @param mixed $server  unused
	 * @param mixed $request the request it answers
	 * @return mixed
	 */
	public function restAnswer( $result, $server = null, $request = null, bool $hydrated = false ) {
		unset( $server );
		if ( ( ! is_array( $result ) && ! $result instanceof \stdClass ) || ! $request instanceof \WP_REST_Request || $this->context->isUnprefixedDefault() ) {
			return $result;
		}
		if ( str_starts_with( ltrim( (string) $request->get_route(), '/' ), 'zero-lingua/' ) || 'edit' === $request->get_param( 'context' ) || ( ! $hydrated && ! $this->fromAPage() ) ) {
			return $result;
		}
		try {
			$refs = array();
			self::htmlLeaves( $result, $refs );
			if ( array() === $refs ) {
				return $result;
			}
			$pieces = array();
			foreach ( $refs as $i => $leaf ) {
				$pieces[ $i ] = $leaf;
			}
			foreach ( $this->localizePieces( $pieces ) as $i => $piece ) {
				if ( $piece !== $pieces[ $i ] ) {
					$refs[ $i ] = $piece; // through the reference, into the answer
				}
			}
		} catch ( \Throwable $e ) {
			error_log( sprintf( '[ZeroLingua] The link pass failed on a REST answer and sent its links as written: %s: %s at %s:%d', get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a pass that stood down is a defect somebody has to see.
		}
		return $result;
	}

	/**
	 * WooCommerce Blocks server-side hydration (`woocommerce_hydration_request_after_callbacks`, after
	 * OrderItemText::storeApi at 20): localize internal links inside preloaded cart/checkout HTML.
	 *
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request
	 * @return mixed
	 */
	public function hydrationAnswer( $response, $handler = null, $request = null ) {
		unset( $handler );
		if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) || ! method_exists( $response, 'set_data' ) || ! $request instanceof \WP_REST_Request || $this->context->isUnprefixedDefault() ) {
			return $response;
		}
		$data = $response->get_data();
		$next = $this->restAnswer( $data, null, $request, true );
		$response->set_data( $next );
		return $response;
	}

	/**
	 * A cart's fragments (`woocommerce_add_to_cart_fragments`, `…_update_order_review_fragments`), with their
	 * written links localized, or they would revert to the source on an AJAX refresh.
	 *
	 * @param mixed $fragments selector => HTML
	 * @return mixed
	 */
	public function fragments( $fragments ) {
		if ( ! is_array( $fragments ) || $this->context->isUnprefixedDefault() ) {
			return $fragments;
		}
		try {
			return $this->localizePieces( $fragments );
		} catch ( \Throwable $e ) {
			error_log( sprintf( '[ZeroLingua] The link pass failed on a cart fragment and sent its links as written: %s: %s at %s:%d', get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a pass that stood down is a defect somebody has to see.
			return $fragments;
		}
	}

	/**
	 * Was this call made by a page a visitor reads in the call's language (Router::languageOfPage() of the
	 * Referer, as PageCallLanguage reads it)?
	 */
	private function fromAPage(): bool {
		$referer = (string) ( $_SERVER['HTTP_REFERER'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only parsed and compared (Router::languageOfPage()).
		return $this->context->code() === $this->router->languageOfPage( $referer ) || $this->context->code() === $this->router->languageAsked();
	}

	/**
	 * A reference to every string of a REST answer that may hold a link: a tag opens in it and `href` is in it,
	 * and its key is not `raw`.
	 *
	 * @param mixed                $node
	 * @param array<int,mixed>     $refs
	 */
	private static function htmlLeaves( &$node, array &$refs, string $key = '', int $depth = 0 ): void {
		if ( is_string( $node ) ) {
			if ( 'raw' !== $key && str_contains( $node, '<' ) && false !== stripos( $node, 'href' ) ) {
				$refs[] = &$node;
			}
			return;
		}
		if ( $depth >= 32 || ( ! is_array( $node ) && ! $node instanceof \stdClass ) ) {
			return;
		}
		if ( is_array( $node ) ) {
			foreach ( $node as $child_key => &$child ) {
				self::htmlLeaves( $child, $refs, (string) $child_key, $depth + 1 );
			}
			unset( $child );
			return;
		}
		foreach ( get_object_vars( $node ) as $child_key => $unused ) {
			self::htmlLeaves( $node->$child_key, $refs, (string) $child_key, $depth + 1 );
		}
	}

	/**
	 * Where each href found in these walks goes, in ONE question — except URLs a
	 * per-language version put on the page, which never reach the map.
	 *
	 * @param array<array-key,array<int,array{0:string,1:int,2:int}>> $walks
	 * @return array<string,string> href => localized href, only the ones that move
	 */
	private function mapFor( array $walks ): array {
		$versions = $this->resolver->urlVersions();
		$hrefs    = array();
		foreach ( $walks as $found ) {
			foreach ( $found as [ $href ] ) {
				if ( ! $versions->has( $href ) ) {
					$hrefs[ $href ] = true;
				}
			}
		}
		if ( array() === $hrefs ) {
			return array();
		}
		return $this->links->localizeAll( array_map( 'strval', array_keys( $hrefs ) ), $this->context->current() );
	}

	/**
	 * $html with the tags of $found whose href is in $map re-pointed — or null when none was.
	 *
	 * @param array<int,array{0:string,1:int,2:int}> $found
	 * @param array<string,string>                   $map
	 */
	private static function rewrite( string $html, array $found, array $map ): ?string {
		$parts  = array();
		$cursor = 0;
		foreach ( $found as [ $href, $start, $length ] ) {
			if ( ! isset( $map[ $href ] ) || $start < $cursor ) {
				continue;
			}
			$tag = new \WP_HTML_Tag_Processor( substr( $html, $start, $length ) );
			if ( $tag->next_tag() && $tag->set_attribute( 'href', $map[ $href ] ) ) {
				$parts[] = substr( $html, $cursor, $start - $cursor );
				$parts[] = $tag->get_updated_html();
				$cursor  = $start + $length;
			}
		}
		if ( array() === $parts ) {
			return null;
		}
		$parts[] = substr( $html, $cursor );
		return implode( '', $parts );
	}

	/**
	 * For the checks: the bytes of every whole document the last localize() built — one
	 * page's worth when it rewrote anything, 0 when it handed the page back as it came.
	 */
	public function assembled(): int {
		return $this->assembled;
	}

	/**
	 * For the checks: the bytes the last localize() walked itself with the tokenizer — 0
	 * when it took the seam's walk (Seam\LinkScan), or when nothing on the page could move.
	 */
	public function walked(): int {
		return $this->walked;
	}

	/**
	 * [ href, tag start, tag length ] of every link this pass may re-point, in document
	 * order — the walk the HTML seam did not do for it.
	 *
	 * @return array<int,array{0:string,1:int,2:int}>
	 */
	private static function linksOf( string $html ): array {
		$found = array();
		$scan  = new Tokens( $html );
		while ( $scan->next_tag() ) {
			$href = self::hrefOf( $scan );
			if ( null === $href ) {
				continue;
			}
			[ $start, $length ] = $scan->span();
			if ( $start >= 0 ) {
				$found[] = array( $href, $start, $length );
			}
		}
		return $found;
	}

	/**
	 * Every href value in $html, once each, in linksOf()'s shape — by one pattern, not the tokenizer: the question
	 * before the walk (localize()).
	 *
	 * @return array<int,array{0:string,1:int,2:int}>
	 */
	private static function hrefsIn( string $html ): array {
		if ( ! preg_match_all( '/\bhref\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $html, $m ) ) {
			return array();
		}
		$found = array();
		foreach ( array_keys( array_flip( $m[1] ) ) as $href ) {
			$href = (string) $href;
			if ( str_contains( $href, '&' ) ) {
				$href = html_entity_decode( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
			if ( '' !== trim( $href ) ) {
				$found[] = array( $href, -1, 0 );
			}
		}
		return $found;
	}

	/** The href of a link this pass may re-point, or null. */
	private static function hrefOf( \WP_HTML_Tag_Processor $p ): ?string {
		$tag = $p->get_tag();
		if ( ( 'A' !== $tag && 'AREA' !== $tag ) || $p->is_tag_closer() ) {
			return null;
		}
		// A link that says its language was pointed there on purpose.
		if ( null !== $p->get_attribute( 'hreflang' ) || null !== $p->get_attribute( 'lang' ) ) {
			return null;
		}
		if ( true === $p->has_class( 'ab-item' ) ) {
			return null;
		}
		$href = $p->get_attribute( 'href' );
		return is_string( $href ) && '' !== trim( $href ) ? $href : null;
	}
}
