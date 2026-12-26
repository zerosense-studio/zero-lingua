<?php
/**
 * The HTML seam: rung 5 of the integrations ladder (docs/INTEGRATIONS.md).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Lang\Context;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Refused;
use ZeroLingua\Translate\Resolver;

final class HtmlSeam {

	/** Late enough that every other `template_redirect` listener has had its say. */
	private const PRIORITY = 200;

	/** @var array<int,string> Hashes this render turned into rows, announced at shutdown. */
	private array $promoted = array();

	/** The page being served, by the posts and menu items printed in it, and where in it the text being looked up is (rowOf()). */
	private ?PostRegions $regions = null;
	private int $at               = 0;

	/** Did this pass offer the candidate store anything? A pass that did is not «nothing» (Seam\PassMemo). */
	private bool $offered = false;

	/**
	 * …and did anything it offered get IN — a first sighting stored, a row made, a visitor's
	 * text? Only that is «found something» for auto (Seam\Mode): a text the store turned
	 * away is offered and not found.
	 */
	private bool $entered = false;

	/**
	 * What the last splice() did to the page it was handed, for the link pass's hand-off
	 * (LinkScan::spliced()): each edit that is not inside another — start and length in
	 * those bytes, the bytes now there, and whether it sits inside a tag (an attribute).
	 *
	 * @var list<array{0:int,1:int,2:string,3:bool}>
	 */
	private array $edits = array();

	/**
	 * What visitors wrote that this render saw and the memory did not have: hash => skeleton,
	 * written at shutdown as site-wide rows of their own (Producer::VISITOR).
	 *
	 * @var array<string,string>
	 */
	private array $visitor = array();

	/** See failure(). */
	private ?string $failure = null;

	/** The switch, and — in auto — what this request's pass tells it (Seam\Mode). */
	private readonly Mode $mode;

	/**
	 * @param LinkScan|null $links The served-link pass's hand-off: this walk records the
	 *                             page's links for it when it asked (Seam\LinkScan).
	 * @param PassMemo|null $memo  The passes that had nothing to do, remembered: a render of
	 *                             the same bytes under the same state skips the walk.
	 * @param Mode|null     $mode  Auto, always or off, and auto's books.
	 */
	public function __construct(
		private readonly Segmenter $segmenter,
		private readonly Identity $identity,
		private readonly Resolver $resolver,
		private readonly TranslationMemory $tm,
		private readonly Context $context,
		private readonly Observed $observed,
		private readonly ?LinkScan $links = null,
		private readonly ?PassMemo $memo = null,
		?Mode $mode = null
	) {
		$this->mode = $mode ?? new Mode();
	}

	/**
	 * Is the seam on — for a view that is not auto's probe? The constant, then the
	 * filter's false, then the setting and auto's state (Seam\Mode has the order and
	 * why).
	 */
	public static function enabled(): bool {
		return ( new Mode() )->enabled();
	}

	/**
	 * The constant's false is the one answer known at boot, and it registers nothing.
	 * Everything else is asked at `template_redirect` (start()): the filter, so a theme
	 * can use it, and auto's state, which needs to know whether the visitor is logged in.
	 */
	public function register(): void {
		if ( false === Mode::constant() ) {
			return;
		}
		add_action( 'template_redirect', array( $this, 'start' ), self::PRIORITY );
		add_action( 'shutdown', array( $this, 'settle' ), 1 );
	}

	/** Open the buffer, if this request is a page a reader is about to read and the seam is on for it. */
	public function start(): void {
		// The sweep's own request is not a visit (Seam\SweepRequest): nothing collected, no
		// sighting counted, auto's clock untouched.
		if ( null !== SweepRequest::current() ) {
			return;
		}
		if ( self::wanted() && Mode::SKIP !== $this->mode->plan( ! is_user_logged_in() ) ) {
			ob_start( array( $this, 'filter' ) );
		}
	}

	/**
	 * Persist what the render learned, once the bytes are gone. Both halves are deferred here on purpose: the
	 * candidate store is an option write, and the queue's hook is somebody else's code.
	 */
	public function settle(): void {
		self::flushOwnBuffer();
		// Auto's one write, when this pass owes it (Seam\Mode::settle()).
		$this->mode->settle();
		$this->observed->persist();
		if ( array() !== $this->visitor ) {
			// ONE SIGHTING is enough here, unlike the page's text (Seam\Observed): a review's body
			// is the same words on every load, and the digits a template prints are not in it.
			foreach ( $this->visitor as $hash => $skeleton ) {
				$this->tm->sources()->upsertSource( $hash, $skeleton, true, Producer::VISITOR );
			}
			$collected     = array_keys( $this->visitor );
			$this->visitor = array();
			/**
			 * What visitors wrote — review and comment bodies — that a render just stored.
			 * Seam\VisitorContent detects each one's language and queues its translation.
			 *
			 * @param string[] $hashes The source hashes that just became rows.
			 */
			Hooks::action( 'zero_lingua/visitor_content_collected', $collected );
		}
		if ( empty( $this->promoted ) ) {
			return;
		}
		$hashes         = $this->promoted;
		$this->promoted = array();
		/**
		 * Source strings a front-end render OBSERVED and the memory did not have — new rows, therefore untranslated in
		 * every language. The queue listens; the seam never translates inline. Documented in docs/HOOKS.md.
		 *
		 * @param string[] $hashes  The source hashes that just became rows.
		 * @param string   $context Where they were seen: `post:<id>` or `url:<path>`.
		 */
		Hooks::action( 'zero_lingua/observed_untranslated', $hashes, $this->contextLabel() );
	}

	/**
	 * Flushes our own buffer (and those opened inside it) before settle() persists what the
	 * pass learnt. A common snippet removes core's `shutdown` flush; without this, settle()
	 * would persist an empty candidate store and auto would switch the seam off.
	 */
	private static function flushOwnBuffer(): void {
		self::flushBuffer( self::class . '::filter' );
	}

	/**
	 * THE BUFFER OF $handler (as ob_list_handlers() names it) OUT NOW, with the buffers opened
	 * inside it, which leave first — or nothing, when it is gone already or one of those cannot
	 * be removed. flushOwnBuffer()'s rule, for any pass of ours that buffers the page: the link
	 * pass (Frontend\ServedLinks) asks it for its own at `shutdown` 1, because its buffer sits
	 * below this one and the seam leaves it.
	 */
	public static function flushBuffer( string $handler ): void {
		$at = array_search( $handler, ob_list_handlers(), true );
		if ( ! is_int( $at ) ) {
			return;
		}
		// Only buffers that can be removed: ob_end_flush() on one that cannot is a notice.
		foreach ( array_slice( ob_get_status( true ), $at ) as $buffer ) {
			if ( 0 === ( (int) ( $buffer['flags'] ?? 0 ) & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				return;
			}
		}
		while ( ob_get_level() > $at && ob_end_flush() ) {
			// down to, and including, the seam's own level
		}
	}

	/**
	 * A page a reader is about to read, and nothing else: not admin/AJAX/REST/CLI, a feed, robots, favicon,
	 * sitemap, an embed, the customizer preview or a builder's canvas.
	 */
	public static function wanted(): bool {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		if ( is_feed() || is_robots() || is_embed() || ( function_exists( 'is_favicon' ) && is_favicon() ) ) {
			return false;
		}
		if ( self::querySet( get_query_var( 'sitemap' ) ) || self::querySet( get_query_var( 'sitemap-stylesheet' ) ) ) {
			return false;
		}
		if ( is_customize_preview() ) {
			return false;
		}
		if ( function_exists( 'bricks_is_builder_main' ) && ( bricks_is_builder_main() || ( function_exists( 'bricks_is_builder' ) && bricks_is_builder() ) ) ) {
			return false;
		}
		// Elementor's preview frame, read from the request rather than from its
		// singleton: the query arg is the documented contract and is answerable
		// without the plugin being loaded at all.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['elementor-preview'] ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Is a query var the gate reads SET — `'' !== (string) $value`, without casting
	 * what cannot be cast: `?sitemap[]=1` arrives as an array (WP::parse_request keeps
	 * arrays), and casting it warns. An array counts as set.
	 */
	private static function querySet( mixed $value ): bool {
		return is_scalar( $value ) || null === $value ? '' !== (string) $value : true;
	}

	/**
	 * The pass.
	 *
	 * @param string $html The buffered document.
	 */
	public function filter( string $html ): string {
		try {
			return $this->pass( $html );
		} catch ( \Throwable $e ) {
			error_log( sprintf( '[ZeroLingua] The HTML seam failed on this render and served the page untouched: %s: %s at %s:%d', get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a seam that stood down is a defect somebody has to see.
			return $html;
		}
	}

	/**
	 * A piece of a page that an API answers with (a calendar's AJAX): served, never collected (L26740).
	 */
	public function fragment( string $html ): string {
		$this->failure = null;
		if ( ! $this->context->translating() || \ZeroLingua\Store\ServingPack::isEmptyForChain( $this->context->code() ) ) {
			return $html;
		}
		try {
			// Without a value, an <option>'s words are what its form sends back to the plugin.
			$segments = array_values( array_filter( $this->segmenter->segments( $html ), static fn( array $s ): bool => 'option' !== $s['tag'] || 'text' !== $s['kind'] || ! is_int( $s['v_start'] ) || 1 === preg_match( '/<option\b[^>]*\svalue\s*=[^<]*$/i', substr( substr( $html, 0, $s['v_start'] ), -1000 ) ) ) );
			return array() === $segments ? $html : $this->serve( $html, $segments );
		} catch ( \Throwable $e ) {
			$this->failure = $e->getMessage();
			error_log( sprintf( '[ZeroLingua] A piece of HTML was served untouched: %s: %s at %s:%d', get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- as filter().
			return $html;
		}
	}

	/** Why the last fragment() went out as it came, or null. */
	public function failure(): ?string {
		return $this->failure;
	}

	/**
	 * The pass itself, unguarded. `filter()` is the only caller.
	 *
	 * @param string $html The buffered document.
	 */
	private function pass( string $html ): string {
		if ( ! self::looksLikeDocument( $html ) ) {
			return $html;
		}
		// A source render of a page that prints one buyer's data has nothing to collect
		// and nothing to serve: decided before the page is even segmented, so it costs
		// neither the parse nor the memory's read.
		if ( $this->context->isDefault() && self::privateShopPage() ) {
			return $html;
		}
		if ( ! $this->context->isDefault() && \ZeroLingua\Store\ServingPack::isEmptyForChain( $this->context->code() ) ) {
			return $html;
		}
		// A PASS THAT HAD NOTHING TO DO FOR THESE BYTES UNDER THIS STATE, remembered: the
		// page goes out as it came, and the walk's links go to the link pass as that walk
		// found them. See Seam\PassMemo for the key — every input the pass reads — and for
		// what counts as «nothing».
		$served = null;
		$key    = $this->memoKey( $html, $served );
		if ( null !== $key ) {
			$kept = $this->memo?->recall( $key );
			if ( null !== $kept ) {
				if ( is_array( $kept ) ) {
					$this->links?->recall( $html, $kept );
				}
				return $html;
			}
		}
		$noted   = $this->resolver->urlVersions()->count();
		$out     = $this->walk( $html, $served );
		$changed = $out !== $html || $noted !== $this->resolver->urlVersions()->count();
		$nothing = ! $changed && ! $this->offered;
		if ( $changed || $this->entered ) {
			// «Found something», which keeps auto on and is the panel's «last found»: the page
			// changed, a link destination was noted, or a source pass put something in. A text
			// the candidate store only turned away is not that — nor is it «nothing» for the
			// memo, whose key does not hold the store.
			$this->mode->useful();
		} elseif ( $nothing && null !== $key ) {
			$this->memo?->remember( $key, $this->links?->taken( $html ) );
		}
		return $out;
	}

	/**
	 * The walk and what follows it: segment, then serve (a target render) or collect (the
	 * source). `pass()` is the only caller.
	 *
	 * @param array<string,true>|null $served what the structural layer served, when the memo already read it
	 */
	private function walk( string $html, ?array $served ): string {
		$this->offered = false;
		$this->entered = false;
		$this->edits   = array();
		// The same walk reads the page's links for the served-link pass, when it is going
		// to run: one tokenizer pass over the document instead of two (Seam\LinkScan).
		$segments = $this->segmenter->segments( $html, $this->links?->visitor() );
		$this->links?->walked( $html );
		if ( empty( $segments ) ) {
			return $html;
		}
		if ( ! $this->context->isDefault() ) {
			$out = $this->serve( $html, $segments, $served );
		} else {
			$units = $this->identify( $html, $segments );
			$out   = empty( $units ) ? $html : $this->serveVisitors( $this->collect( $html, $units ), $units );
		}
		// …and when this pass changed the page, the links go over to the page it sends, where
		// the edits cannot have moved one (LinkScan::spliced()); else the link pass walks.
		if ( $out !== $html ) {
			$this->links?->spliced( $html, $out, $this->edits );
		}
		return $out;
	}

	/**
	 * SOURCE render: what visitors wrote, in the site's default language when it was written in another
	 * (Seam\VisitorContent).
	 *
	 * @param array<int,array<string,mixed>> $units the identified segments; collect() returns
	 *                                              the page untouched, so their spans still hold
	 */
	private function serveVisitors( string $html, array $units ): string {
		$visitor = array();
		foreach ( $units as $u ) {
			if ( ! empty( $u['ugc'] ) ) {
				$visitor[] = $u;
			}
		}
		if ( array() === $visitor ) {
			return $html;
		}
		$hashes     = array();
		$visitor_id = array();
		foreach ( $visitor as $idx => $segment ) {
			$ids                = self::identitiesOf( $segment );
			$visitor_id[ $idx ] = $ids;
			foreach ( $ids as $candidate ) {
				$hashes[] = (string) $candidate['unit']['hash'];
			}
		}
		$rows = $this->tm->rows()->ownRows( $hashes, array( TranslationMemory::VISITOR_CONTEXT ) );
		if ( array() === $rows ) {
			return $html;
		}
		$default = $this->context->code();
		// ownRows() is not a serving read: the serving rule — approved, not locked, not empty —
		// is asked here, as every serving read asks it (TranslationMemory::lockedOutSql).
		$locked   = array_flip( $this->tm->sources()->lockedAmong( $hashes, $default ) );
		$plan     = array();
		$visitors = array();
		foreach ( $visitor as $idx => $segment ) {
			foreach ( $visitor_id[ $idx ] ?? array() as $candidate ) {
				$hash = (string) $candidate['unit']['hash'];
				$row  = $rows[ TranslationMemory::VISITOR_CONTEXT . '|' . $hash ][ $default ] ?? null;
				if ( null === $row || isset( $locked[ $hash ] ) || ! TranslationMemory::isApprovedState( (string) $row['review'] ) || ! TranslationMemory::isTranslatedText( (string) $row['text'] ) ) {
					continue;
				}
				$on     = (string) $candidate['span'];
				$plan[] = array(
					'start'    => 'm' === $on ? self::intVal( $segment, 'm_start' ) : self::intVal( $segment, 'v_start' ),
					'len'      => 'm' === $on ? self::intVal( $segment, 'm_len' ) : self::intVal( $segment, 'v_len' ),
					'kind'     => self::strVal( $segment, 'kind' ),
					'span'     => $on,
					'unit'     => $candidate['unit'],
					'skeleton' => (string) $row['text'],
					'order'    => null,
				);
				self::noteVisitor( $visitors, $html, $segment, $plan[ count( $plan ) - 1 ] );
				break;
			}
		}
		$plan = array_merge( $plan, $this->originals( $visitors, $default ) );
		return empty( $plan ) ? $html : $this->splice( $html, $plan );
	}

	/**
	 * The memo's key for this pass, or null when this request does not use the memo.
	 *
	 * @param array<string,true>|null $served out: the served set, read here so serve() does not read it twice
	 */
	private function memoKey( string $html, ?array &$served ): ?string {
		if ( null === $this->memo || ! $this->memo->applies() ) {
			return null;
		}
		$target   = ! $this->context->isDefault();
		$lang     = $this->context->code();
		$singular = is_singular();
		$post_id  = $singular ? (int) get_queried_object_id() : 0;
		$refused  = array_map( 'strval', array_keys( $this->resolver->refused()->texts() ) );
		sort( $refused, SORT_STRING );
		$texts = array();
		if ( $target ) {
			$served = $this->tm->primer()->servedTexts( $singular ? array( $post_id ) : array(), $lang );
			$texts  = array_map( 'strval', array_keys( $served ) );
			sort( $texts, SORT_STRING );
		}
		$mode = $target ? 'serve' : ( SiteOptions::foreignDefault() ? 'collect:fd' : 'collect' );
		return $this->memo->key( $html, array( $mode, $lang, $singular, $post_id, $this->segmenter->exclusions(), $refused, $texts ) );
	}

	/**
	 * A WooCommerce page that prints one buyer's data (cart, checkout, order pages, My
	 * Account). Collecting there would make the buyer's name and address into rows; serving
	 * is unchanged.
	 */
	private static function privateShopPage(): bool {
		return ( function_exists( 'is_checkout' ) && is_checkout() )
			|| ( function_exists( 'is_cart' ) && is_cart() )
			|| ( function_exists( 'is_account_page' ) && is_account_page() )
			|| ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() );
	}

	/**
	 * What the visitor typed on a search render, lowercased, or null. A segment that repeats
	 * the query is the visitor's words, not the site's, so it is not collected.
	 */
	private static function searchTyped(): ?string {
		if ( ! is_search() ) {
			return null;
		}
		$typed = trim( (string) get_search_query( false ) ); // core keeps `s` scalar (WP_Query::parse_query)
		return '' === $typed ? null : mb_strtolower( $typed );
	}

	/**
	 * Does this segment print $typed?
	 *
	 * @param array<string,mixed> $segment
	 */
	private static function repeatsTyped( string $html, array $segment, string $typed ): bool {
		$text = 'attr' === $segment['kind']
			? self::strVal( $segment, 'value' )
			: html_entity_decode( (string) preg_replace( '/<[^>]*>/s', '', substr( $html, self::intVal( $segment, 'm_start' ), self::intVal( $segment, 'm_len' ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return 1 === preg_match( '/(?<![\p{L}\p{M}\p{N}])' . preg_quote( $typed, '/' ) . '(?![\p{L}\p{M}\p{N}])/u', mb_strtolower( $text ) );
	}

	/**
	 * A rendered HTML document, and not a payload that merely came out of
	 * `template_redirect`. The sniff is deliberately the crudest one that cannot
	 * be wrong: a document starts with a doctype or an `<html>` tag.
	 */
	public static function looksLikeDocument( string $html ): bool {
		$head = ltrim( substr( $html, 0, 64 ) );
		return 0 === stripos( $head, '<!doctype' ) || 0 === stripos( $head, '<html' );
	}

	/**
	 * Give every segment its identities and drop the ones that have none.
	 *
	 * @param array<int,array<string,mixed>> $segments
	 * @return array<int,array<string,mixed>>
	 */
	private function identify( string $html, array $segments ): array {
		$out = array();
		foreach ( $segments as $segment ) {
			if ( 'attr' === $segment['kind'] ) {
				$unit = $this->identity->attribute( self::strVal( $segment, 'value' ) );
				if ( null === $unit ) {
					continue;
				}
				$segment['unit']      = $unit;
				$segment['twin']      = $this->identity->twin( (string) $unit['skeleton'] );
				$segment['dash_twin'] = $this->identity->dashTwin( (string) $unit['skeleton'] );
				$out[]                = $segment;
				continue;
			}
			$v_start  = self::intVal( $segment, 'v_start' );
			$v_len    = self::intVal( $segment, 'v_len' );
			$m_start  = self::intVal( $segment, 'm_start' );
			$m_len    = self::intVal( $segment, 'm_len' );
			$raw      = substr( $html, $v_start, $v_len );
			$same     = $v_start === $m_start && $v_len === $m_len;
			$has_amp  = str_contains( $raw, '&' );
			$verbatim = $this->identity->verbatim( $raw );
			$marks    = $same && ! $has_amp && ! str_contains( $raw, '<' )
				? ( null === $verbatim ? null : $verbatim + array( 'tags' => 0 ) )
				: $this->identity->marks( $same ? $raw : substr( $html, $m_start, $m_len ) );
			if ( null === $verbatim && null === $marks ) {
				continue;
			}
			// V's twins in EVERY run where wptexturize() wrote an entity: they are asked before
			// M, so their place in the order decides which row is served, and they fold apart
			// from M's where the author typed curly quotes, dashes or ellipses
			// (Identity::verbatimTwin()).
			$v_twin                 = ( null === $verbatim || ! $has_amp ) ? null : $this->identity->verbatimTwin( $raw );
			$v_dash_twin            = ( null === $verbatim || ! $has_amp ) ? null : $this->identity->verbatimDashTwin( $raw );
			$segment['v']           = $verbatim;
			$segment['v_twin']      = $v_twin;
			$segment['v_dash_twin'] = $v_dash_twin;
			// …and M's twins only where they are another hash: the same one again, further down
			// the order, could never answer what V's did not (Identity::twin()).
			$asked = array();
			if ( null !== $v_twin ) {
				$asked[] = (string) $v_twin['hash'];
			}
			if ( null !== $v_dash_twin ) {
				$asked[] = (string) $v_dash_twin['hash'];
			}
			$segment['m']         = $marks;
			$segment['m_num']     = null === $marks ? null : $this->identity->numericMarks( $marks );
			$segment['twin']      = null === $marks ? null : $this->identity->twin( (string) $marks['skeleton'], $asked );
			$segment['dash_twin'] = null === $marks ? null : $this->identity->dashTwin( (string) $marks['skeleton'], $asked );
			$out[]                = $segment;
		}
		return $out;
	}

	/**
	 * SOURCE render: offer what the memory does not have, and never change the page.
	 *
	 * @param array<int,array<string,mixed>> $segments
	 */
	private function collect( string $html, array $segments ): string {
		$refused   = $this->resolver->refused();
		$collector = new SeamCollector( $this->identity, $this->resolver, $this->tm, $this->context, $this->observed );
		$result    = $collector->collect(
			$html,
			$segments,
			static fn( array $segment ): bool => self::wasRefused( $segment, $refused ),
			static fn( array $segment ): array => self::identitiesOf( $segment ),
			self::searchTyped(),
			static fn( string $doc, array $segment, string $typed ): bool => self::repeatsTyped( $doc, $segment, $typed )
		);
		$this->visitor  = array_merge( $this->visitor, $result['visitor'] );
		$this->promoted = array_merge( $this->promoted, $result['promoted'] );
		$this->offered  = $result['offered'];
		$this->entered  = $result['entered'];
		return $html;
	}

	/**
	 * @param array<int,array<string,mixed>> $segments
	 * @return array<int,string>
	 */
	public static function ownRuns( array $segments ): array {
		return SeamCollector::ownRuns( $segments );
	}

	/**
	 * @param array<string,mixed> $segment
	 * @param array<int,string>   $own
	 */
	public static function joinsOwnSentences( array $segment, array $own ): bool {
		return SeamCollector::joinsOwnSentences( $segment, $own );
	}

	/**
	 * TARGET render: look up, then splice descending.
	 *
	 * @param array<int,array<string,mixed>> $segments
	 * @param array<string,true>|null        $served what the structural layer served, when already read
	 */
	private function serve( string $html, array $segments, ?array $served = null ): string {
		$lang          = $this->context->code();
		$this->regions = new PostRegions( $html );
		// What the structural layer was offered and refused stands a segment down, like
		// what it served: it decides first. Read once per page.
		$refused = $this->resolver->refused();
		$served ??= $this->tm->primer()->servedTexts( is_singular() ? array( (int) get_queried_object_id() ) : array(), $lang );

		// WHAT THE STRUCTURAL LAYER SERVED OR REFUSED NEVER ENTERS THE PLAN, so it is set
		// aside before its identities are hashed or primed. Both tests read only what the
		// Segmenter already gave the segment (its tokens, an attribute's value).
		$open = array();
		foreach ( $segments as $segment ) {
			if ( ( ! self::alreadyServed( $segment, $served ) || $this->saysItsOwn( $html, $segment, $lang ) ) && ! self::wasRefused( $segment, $refused ) ) {
				$open[] = $segment;
			}
		}
		if ( empty( $open ) ) {
			return $html;
		}
		if ( \ZeroLingua\Store\ServingPack::coversChain( $lang ) ) {
			return $this->servePacked( $html, $open, $lang );
		}
		$segments = $this->identify( $html, $open );
		if ( empty( $segments ) ) {
			return $html;
		}

		$hashes    = array();
		$skeletons = array();
		$seg_ids   = array();
		$places    = array(); // of the texts with words of their own somewhere: whose they are here
		foreach ( $segments as $idx => $segment ) {
			$ids             = self::identitiesOf( $segment );
			$seg_ids[ $idx ] = $ids;
			foreach ( $ids as $candidate ) {
				$hash            = (string) $candidate['unit']['hash'];
				$hashes[ $hash ] = true;
				$skeletons[]     = (string) $candidate['unit']['skeleton'];
				$place           = $this->tm->reader()->hasOwnWords( $hash, $lang ) ? $this->placeAt( self::intVal( $segment, 'v_start' ) ) : '';
				if ( '' !== $place ) {
					$places[ $hash ][] = $place;
				}
			}
		}
		$this->tm->reader()->primeOwn( $places, $lang );
		// One IN() for the page, so every per-segment lookup below is a memo hit — the
		// lookups under a key the identity re-key has not moved yet included.
		$this->tm->primer()->prime( array_keys( $hashes ), $lang, $skeletons );

		$plan     = array();
		$visitors = array();
		foreach ( $segments as $idx => $segment ) {
			$planned  = false;
			$this->at = self::intVal( $segment, 'v_start' );
			foreach ( $seg_ids[ $idx ] ?? array() as $candidate ) {
				// The LOOKUP only: the skeleton becomes servable bytes at splice time, against
				// the placeholders the page carries THEN (Resolver::translateUnit) — with the
				// row's `mark_order` (PLAN-DEUDA D60), so tags the translation moved are not re-guessed.
				$row      = $this->rowOf( (string) $candidate['unit']['hash'], $lang, (string) $candidate['unit']['skeleton'] );
				$skeleton = $row['text'] ?? null;
				if ( null === $skeleton ) {
					continue;
				}
				$on     = (string) $candidate['span'];
				$is_m   = 'm' === $on || 'm_num' === $on;
				$plan[] = array(
					'start'    => $is_m ? self::intVal( $segment, 'm_start' ) : self::intVal( $segment, 'v_start' ),
					'len'      => $is_m ? self::intVal( $segment, 'm_len' ) : self::intVal( $segment, 'v_len' ),
					'kind'     => self::strVal( $segment, 'kind' ),
					'span'     => $on,
					'unit'     => $candidate['unit'],
					'skeleton' => $skeleton,
					'order'    => $row['order'] ?? null,
				);
				self::noteVisitor( $visitors, $html, $segment, $plan[ count( $plan ) - 1 ] );
				$planned = true;
				break;
			}
			// NO TRANSLATION, BUT ITS LINKS MAY STILL HAVE A DESTINATION HERE: a paragraph
			// whose V identity is a markup row with a link destination for this language
			// (TranslationMemory::LINK_PREFIX) keeps its words and changes only those hrefs
			// (Resolver::withLinkVersions). The gate answers for every other paragraph
			// without a query.
			if ( ! $planned && 'attr' !== $segment['kind'] && is_array( $segment['v'] ) && str_contains( self::strVal( $segment['v'], 'skeleton' ), '<a' )
				&& array() !== $this->tm->gates()->linkVersions( self::strVal( $segment['v'], 'hash' ), $lang ) ) {
				$plan[] = array(
					'start' => self::intVal( $segment, 'v_start' ),
					'len'   => self::intVal( $segment, 'v_len' ),
					'kind'  => self::strVal( $segment, 'kind' ),
					'span'  => 'v',
					'unit'  => $segment['v'],
					'links' => true,
				);
			}
		}
		$plan = array_merge( $plan, $this->originals( $visitors, $lang ) );
		return empty( $plan ) ? $html : $this->splice( $html, $plan );
	}

	/**
	 * Fast target render when OPcache ServingPack covers $lang: checks verbatim first in O(1) RAM
	 * and skips computing marks, twins, and numeric variants unless needed.
	 *
	 * @param array<int,array<string,mixed>> $open
	 */
	private function servePacked( string $html, array $open, string $lang ): string {
		$plan     = array();
		$visitors = array();

		foreach ( $open as $segment ) {
			$this->at = self::intVal( $segment, 'v_start' );
			if ( ! empty( $segment['ugc'] ) ) {
				$identified = $this->identify( $html, array( $segment ) );
				if ( array() === $identified ) {
					continue;
				}
				$seg = $identified[0];
				foreach ( self::identitiesOf( $seg ) as $candidate ) {
					$row = $this->rowOf( (string) $candidate['unit']['hash'], $lang, (string) $candidate['unit']['skeleton'] );
					if ( null === $row ) {
						continue;
					}
					$on     = (string) $candidate['span'];
					$is_m   = 'm' === $on || 'm_num' === $on;
					$step   = array(
						'start'    => $is_m ? self::intVal( $seg, 'm_start' ) : self::intVal( $seg, 'v_start' ),
						'len'      => $is_m ? self::intVal( $seg, 'm_len' ) : self::intVal( $seg, 'v_len' ),
						'kind'     => self::strVal( $seg, 'kind' ),
						'span'     => $on,
						'unit'     => $candidate['unit'],
						'skeleton' => $row['text'],
						'order'    => $row['order'],
					);
					$plan[] = $step;
					self::noteVisitor( $visitors, $html, $seg, $step );
					break;
				}
				continue;
			}

			if ( 'attr' === $segment['kind'] ) {
				$unit = $this->identity->attribute( self::strVal( $segment, 'value' ) );
				if ( null === $unit ) {
					continue;
				}
				$skel = (string) $unit['skeleton'];
				$row  = $this->rowOf( (string) $unit['hash'], $lang, $skel );
				if ( null === $row && 1 === preg_match( '/[\x80-\xFF]/', $skel ) ) {
					$t1 = $this->identity->twin( $skel );
					if ( null !== $t1 ) {
						$row = $this->rowOf( $t1, $lang, $skel );
					}
					if ( null === $row ) {
						$t2 = $this->identity->dashTwin( $skel );
						if ( null !== $t2 && $t2 !== $t1 ) {
							$row = $this->rowOf( $t2, $lang, $skel );
						}
					}
				}
				if ( null !== $row ) {
					$plan[] = array(
						'start'    => self::intVal( $segment, 'v_start' ),
						'len'      => self::intVal( $segment, 'v_len' ),
						'kind'     => 'attr',
						'span'     => 'v',
						'unit'     => $unit,
						'skeleton' => $row['text'],
						'order'    => $row['order'],
					);
				}
				continue;
			}

			$v_start = self::intVal( $segment, 'v_start' );
			$v_len   = self::intVal( $segment, 'v_len' );
			$m_start = self::intVal( $segment, 'm_start' );
			$m_len   = self::intVal( $segment, 'm_len' );
			$raw     = substr( $html, $v_start, $v_len );
			$same    = $v_start === $m_start && $v_len === $m_len;
			$has_amp = str_contains( $raw, '&' );
			$v       = $this->identity->verbatim( $raw );
			$hit     = null;

			if ( null !== $v ) {
				$row = $this->rowOf( (string) $v['hash'], $lang, (string) $v['skeleton'] );
				if ( null !== $row ) {
					$hit = array( 'span' => 'v', 'unit' => $v, 'row' => $row );
				} elseif ( $has_amp ) {
					$seen = array();
					foreach ( array( $this->identity->verbatimTwin( $raw ), $this->identity->verbatimDashTwin( $raw ) ) as $vt ) {
						if ( ! is_array( $vt ) ) {
							continue;
						}
						$vh = (string) $vt['hash'];
						if ( '' === $vh || isset( $seen[ $vh ] ) ) {
							continue;
						}
						$seen[ $vh ] = true;
						$row         = $this->rowOf( $vh, $lang, (string) $vt['skeleton'] );
						if ( null !== $row ) {
							$hit = array(
								'span' => 'v',
								'unit' => array(
									'skeleton'     => (string) $vt['skeleton'],
									'placeholders' => $v['placeholders'],
									'hash'         => $vh,
								),
								'row'  => $row,
							);
							break;
						}
					}
				}
			}

			if ( null === $hit ) {
				$plain_same = $same && ! $has_amp && ! str_contains( $raw, '<' );
				$m          = $plain_same
					? ( null === $v ? null : $v + array( 'tags' => 0 ) )
					: $this->identity->marks( $same ? $raw : substr( $html, $m_start, $m_len ) );
				if ( null !== $m ) {
					$m_skel = (string) $m['skeleton'];
					$row    = $plain_same ? null : $this->rowOf( (string) $m['hash'], $lang, $m_skel );
					if ( null !== $row ) {
						$hit = array( 'span' => 'm', 'unit' => $m, 'row' => $row );
					}
					if ( null === $hit && 1 === preg_match( '/[\x80-\xFF]/', $m_skel ) ) {
						$t1 = $this->identity->twin( $m_skel );
						if ( null !== $t1 ) {
							$row = $this->rowOf( $t1, $lang, $m_skel );
							if ( null !== $row ) {
								$hit = array( 'span' => 'm', 'unit' => $m, 'row' => $row );
							}
						}
						if ( null === $hit ) {
							$t2 = $this->identity->dashTwin( $m_skel );
							if ( null !== $t2 && $t2 !== $t1 ) {
								$row = $this->rowOf( $t2, $lang, $m_skel );
								if ( null !== $row ) {
									$hit = array( 'span' => 'm', 'unit' => $m, 'row' => $row );
								}
							}
						}
					}
					if ( null === $hit && false !== strpbrk( $m_skel, '0123456789' ) ) {
						$m_num = $this->identity->numericMarks( $m );
						if ( null !== $m_num ) {
							$row = $this->rowOf( (string) $m_num['hash'], $lang, (string) $m_num['skeleton'] );
							if ( null !== $row ) {
								$hit = array( 'span' => 'm_num', 'unit' => $m_num, 'row' => $row );
							}
						}
					}
				}
			}

			if ( null !== $hit ) {
				$on     = $hit['span'];
				$is_m   = 'm' === $on || 'm_num' === $on;
				$plan[] = array(
					'start'    => $is_m ? $m_start : $v_start,
					'len'      => $is_m ? $m_len : $v_len,
					'kind'     => self::strVal( $segment, 'kind' ),
					'span'     => $on,
					'unit'     => $hit['unit'],
					'skeleton' => $hit['row']['text'],
					'order'    => $hit['row']['order'],
				);
			} elseif ( null !== $v && str_contains( (string) $v['skeleton'], '<a' ) && array() !== $this->tm->gates()->linkVersions( (string) $v['hash'], $lang ) ) {
				$plan[] = array(
					'start' => $v_start,
					'len'   => $v_len,
					'kind'  => self::strVal( $segment, 'kind' ),
					'span'  => 'v',
					'unit'  => $v,
					'links' => true,
				);
			}
		}

		$plan = array_merge( $plan, $this->originals( $visitors, $lang ) );
		return empty( $plan ) ? $html : $this->splice( $html, $plan );
	}

	/**
	 * A visitor's text just planned translated: its original piece, filed under where its body
	 * ends, for the «see original» block (Seam\SeeOriginal).
	 *
	 * @param array<int,list<array{hash:string,original:string,inside:bool}>> $visitors
	 * @param array<string,mixed>                                             $segment
	 * @param array<string,mixed>                                 $step
	 */
	private static function noteVisitor( array &$visitors, string $html, array $segment, array $step ): void {
		if ( empty( $segment['ugc'] ) || ! isset( $segment['ugc_after'] ) ) {
			return;
		}
		// Inside the body when it holds paragraphs (the theme styles those), else right after it.
		$raw_at            = $segment['ugc_inside'] ?? $segment['ugc_after'];
		$at                = is_numeric( $raw_at ) ? (int) $raw_at : 0;
		$seg_m             = is_array( $segment['m'] ?? null ) ? $segment['m'] : array();
		$step_u            = is_array( $step['unit'] ?? null ) ? $step['unit'] : array();
		$raw_hash          = $seg_m['hash'] ?? $step_u['hash'] ?? '';
		$visitors[ $at ][] = array(
			'hash'     => is_scalar( $raw_hash ) ? (string) $raw_hash : '',
			'original' => substr( $html, self::intVal( $step, 'start' ), self::intVal( $step, 'len' ) ),
			'inside'   => isset( $segment['ugc_inside'] ),
		);
	}

	/**
	 * One «see original» block after each translated body, in the language it was written in
	 * (Seam\VisitorContent's stamps, read only when there is a block to add).
	 *
	 * @param array<int,list<array{hash:string,original:string,inside:bool}>> $visitors
	 * @return list<array<string,mixed>>
	 */
	private function originals( array $visitors, string $page ): array {
		if ( array() === $visitors || ! SeeOriginal::enabled() ) {
			return array();
		}
		$langs = get_option( VisitorContent::LANGS );
		$langs = is_array( $langs ) ? $langs : array();
		$steps = array();
		foreach ( $visitors as $after => $pieces ) {
			$from = '';
			foreach ( $pieces as $piece ) {
				$from = '' !== $from ? $from : (string) ( $langs[ $piece['hash'] ] ?? '' );
			}
			$steps[] = array(
				'start' => (int) $after,
				'len'   => 0,
				'kind'  => 'insert',
				'html'  => SeeOriginal::html( array_column( $pieces, 'original' ), $from, $page, ! empty( $pieces[0]['inside'] ) ),
			);
		}
		return $steps;
	}

	/**
	 * Has the STRUCTURAL layer already put a translation in this segment?
	 *
	 * @param array<string,mixed> $segment
	 * @param array<string,true>  $served
	 */
	private static function alreadyServed( array $segment, array $served ): bool {
		if ( empty( $served ) ) {
			return false;
		}
		if ( 'attr' === $segment['kind'] ) {
			return isset( $served[ trim( self::strVal( $segment, 'value' ) ) ] );
		}
		foreach ( (array) $segment['tokens'] as $token ) {
			if ( is_scalar( $token ) && isset( $served[ (string) $token ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Did the structural layer refuse this text? Per text token, like alreadyServed(): a refused value sharing a
	 * run with prose stands the whole segment down.
	 *
	 * @param array<string,mixed> $segment
	 */
	private static function wasRefused( array $segment, Refused $refused ): bool {
		if ( $refused->isEmpty() ) {
			return false;
		}
		if ( 'attr' === $segment['kind'] ) {
			return $refused->has( trim( self::strVal( $segment, 'value' ) ) );
		}
		$texts = $refused->texts();
		foreach ( (array) $segment['tokens'] as $token ) {
			if ( is_scalar( $token ) && isset( $texts[ (string) $token ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A segment's identities in the order they are asked: V, V's two texturize twins (the author's stored bytes,
	 * Identity::verbatimTwin()), M, then M's two twins.
	 *
	 * @param array<string,mixed> $segment
	 * @return array<int,array{unit:array{skeleton:string,placeholders:array<int,string>,hash:string},span:string}>
	 */
	private static function identitiesOf( array $segment ): array {
		$out = array();
		if ( 'attr' === $segment['kind'] ) {
			$u = self::unitOf( $segment['unit'] ?? null );
			if ( null !== $u ) {
				$out[] = array(
					'unit' => $u,
					'span' => 'v',
				);
			}
		} else {
			$v = self::unitOf( $segment['v'] ?? null );
			if ( null !== $v ) {
				$out[] = array(
					'unit' => $v,
					'span' => 'v',
				);
				// V's own twins borrow V's placeholders and span: the fold touches entities in
				// the text, never a tag, so the bytes the splice re-reads are V's. Their SKELETON
				// is the fold's — the text the post stored — because a miss is asked again under
				// that text's old key while the identity re-key is owed (TranslationMemory::underOldKey()).
				$seen = array();
				foreach ( array( $segment['v_twin'] ?? null, $segment['v_dash_twin'] ?? null ) as $twin ) {
					if ( ! is_array( $twin ) ) {
						continue;
					}
					$twin_hash = self::strVal( $twin, 'hash' );
					if ( '' === $twin_hash || isset( $seen[ $twin_hash ] ) ) {
						continue;
					}
					$seen[ $twin_hash ] = true;
					$out[]              = array(
						'unit' => array(
							'skeleton'     => self::strVal( $twin, 'skeleton' ),
							'placeholders' => $v['placeholders'],
							'hash'         => $twin_hash,
						),
						'span' => 'v',
					);
				}
			}
			$m = self::unitOf( $segment['m'] ?? null );
			if ( null !== $m ) {
				$out[] = array(
					'unit' => $m,
					'span' => 'm',
				);
			}
		}
		if ( empty( $out ) ) {
			return $out;
		}
		// The twins borrow the placeholders AND the span of the identity they were folded
		// from — M where there is one (an attribute's own unit otherwise): the fold only
		// touches text, so the ⟦n⟧ tokens, and therefore what reinject() puts back, are the
		// same ones. The first twin, then the second (Identity::dashTwin()), each once. A
		// text segment with no M has no M twins (identify()).
		$from = $out[ count( $out ) - 1 ];
		$t1   = is_string( $segment['twin'] ?? null ) ? $segment['twin'] : '';
		$t2   = is_string( $segment['dash_twin'] ?? null ) ? $segment['dash_twin'] : '';
		foreach ( array( $t1, $t2 !== $t1 ? $t2 : '' ) as $twin ) {
			if ( '' !== $twin ) {
				$out[] = array(
					'unit' => array(
						'skeleton'     => $from['unit']['skeleton'],
						'placeholders' => $from['unit']['placeholders'],
						'hash'         => $twin,
					),
					'span' => $from['span'],
				);
			}
		}
		$m_num = 'attr' !== $segment['kind'] ? self::unitOf( $segment['m_num'] ?? null ) : null;
		if ( null !== $m_num ) {
			$out[] = array(
				'unit' => $m_num,
				'span' => 'm_num',
			);
		}
		return $out;
	}

	/**
	 * Descending splice over the original bytes.
	 *
	 * @param array<int,array<string,mixed>> $plan
	 */
	private function splice( string $html, array $plan ): string {
		usort( $plan, static fn( array $a, array $b ): int => self::intVal( $b, 'start' ) <=> self::intVal( $a, 'start' ) );

		$applied = array();
		$edits   = array();
		foreach ( $plan as $step ) {
			$start = self::intVal( $step, 'start' );
			$len   = self::intVal( $step, 'len' );
			$delta = 0;
			foreach ( $applied as $earlier ) {
				if ( $earlier[0] >= $start && $earlier[0] < $start + $len ) {
					$delta += $earlier[1];
				}
			}
			$current = substr( $html, $start, $len + $delta );

			if ( 'insert' === $step['kind'] ) {
				// Markup added where the page had none (Seam\SeeOriginal): nothing replaced.
				$replacement = self::strVal( $step, 'html' );
			} elseif ( ! empty( $step['links'] ) ) {
				// The paragraph's own bytes, only its links' hrefs moved (see serve()).
				$step_unit   = self::unitOf( $step['unit'] ?? null );
				$replacement = null === $step_unit ? null : $this->resolver->withLinkVersions( $current, $step_unit['hash'], $this->context->code() );
				if ( null === $replacement ) {
					continue;
				}
			} elseif ( 'attr' === $step['kind'] ) {
				// An attribute holds no tags, so nothing can have moved inside it; and the
				// sink escapes, so the translation is forced to plain text.
				$step_unit = self::unitOf( $step['unit'] ?? null );
				$order     = isset( $step['order'] ) && is_string( $step['order'] ) ? $step['order'] : null;
				$plain     = null === $step_unit ? null : $this->resolver->translateUnit( self::strVal( $step, 'skeleton' ), $step_unit, true, $order, $this->context->code() );
				if ( null === $plain ) {
					continue;
				}
				$replacement = esc_attr( $plain );
				// An unquoted value ends at its first space: quoted, a translation's words stay inside it (M1).
				if ( $start > 0 && '"' !== $html[ $start - 1 ] && "'" !== $html[ $start - 1 ] ) {
					$replacement = '"' . $replacement . '"';
				}
			} else {
				// Re-derive the identity from the CURRENT bytes: a nested attribute may
				// have moved under our feet, and the placeholders reinject() needs are the
				// tags that are there NOW, not the ones the page shipped with.
				if ( 'm_num' === $step['span'] ) {
					$marks = $this->identity->marks( $current );
					$unit  = null === $marks ? null : $this->identity->numericMarks( $marks );
				} elseif ( 'm' === $step['span'] ) {
					$unit = $this->identity->marks( $current );
				} else {
					$unit = $this->identity->verbatim( $current );
				}
				if ( null === $unit ) {
					continue;
				}
				// …and the page's language, which brings the paragraph's link destinations
				// (Resolver::linkVersionsOf): a V identity is the paragraph's own row.
				$order       = isset( $step['order'] ) && is_string( $step['order'] ) ? $step['order'] : null;
				$replacement = $this->resolver->translateUnit( self::strVal( $step, 'skeleton' ), $unit, false, $order, $this->context->code() );
				if ( null === $replacement ) {
					// Parity lost: serve the source. A partial answer is worse than the
					// source, because the source at least still works.
					continue;
				}
				// Where WordPress curled the page's quotes and dashes, it curls the translation's.
				if ( 1 === preg_match( Identity::CURLED, strip_tags( $current ) ) && function_exists( 'wptexturize' ) ) {
					$replacement = wptexturize( $replacement );
				}
			}
			// NOTHING A READER CAN SEE IS NEVER SPLICED: an empty answer (a persistent cache's ""
			// for a miss, a translation kses emptied) took a run's links with it — Peter's
			// selector, `<nav class="lang-switch"></nav>` (L25059). The source stays.
			if ( '' === trim( wp_strip_all_tags( $replacement ) ) ) {
				continue;
			}
			$html      = substr_replace( $html, $replacement, $start, $len + $delta );
			$applied[] = array( $start, strlen( $replacement ) - ( $len + $delta ) );
			// An earlier edit this one's span held is inside what it just put there. Edits come
			// last first, so those are the ones at the end of the list.
			while ( array() !== $edits && $edits[ count( $edits ) - 1 ][0] < $start + $len ) {
				array_pop( $edits );
			}
			$edits[] = array( $start, $len, $replacement, 'attr' === $step['kind'] );
		}
		$this->edits = $edits;
		return $html;
	}

	/**
	 * What the page serves for a text no builder door served. A custom field printed by Elementor, an ACF block or a
	 * shortcode comes here with no name: first the words of its own of the post it is printed in ($at, PostRegions), the
	 * page's outside any (ServingReader::ownFieldSlot()). A title or a menu item whose own words ARE the original comes
	 * here too, already served: it stays as it is.
	 *
	 * @return array{text:string,order:?string}|null
	 */
	private function rowOf( string $hash, string $lang, string $skeleton ): ?array {
		$row = $this->resolver->refused()->hasHash( $hash ) ? null : $this->wordsOf( $hash, $lang, $skeleton );
		// Neither an opted-out field nor a text of what is kept in the original.
		return null !== $row && array() !== SiteOptions::originalOnly() && $this->tm->reader()->keptInOriginal( $this->regions?->at( $this->at ) ?: null, $hash ) ? null : $row;
	}

	/** @return array{text:string,order:?string}|null */
	private function wordsOf( string $hash, string $lang, string $skeleton ): ?array {
		$reader = $this->tm->reader();
		if ( ! $reader->hasOwnWords( $hash, $lang ) ) {
			return $reader->translateRow( $hash, $lang, null, null, $skeleton );
		}
		$place = $this->placeAt( $this->at );
		$post  = str_starts_with( $place, 'post:' ) ? (int) substr( $place, 5 ) : 0;
		$slot  = $post > 0 ? $reader->ownFieldSlot( $hash, $lang, $post ) : $place;
		if ( null === $slot && $reader->keepsOriginal( $hash, $lang, $post, $skeleton ) ) {
			return array( 'text' => $skeleton, 'order' => null );
		}
		return null !== $slot && $reader->keptInOriginal( $slot, $hash ) ? null : $reader->translateRow( $hash, $lang, null, $slot, $skeleton );
	}

	/** Whose text a byte of the page is, as its slots begin: the post or menu item printed there, or the page's own post. */
	private function placeAt( int $offset ): string {
		$place = (string) $this->regions?->at( $offset );
		return '' !== $place ? $place : self::pagePlace();
	}

	/** The page's own post, as its slots begin, or ''. */
	private static function pagePlace(): string {
		return is_singular() ? 'post:' . (int) get_queried_object_id() : '';
	}

	/**
	 * A text that looks served because a translation on this page says the same («FAQ» kept as «FAQ»): it is still
	 * looked up where its post has words of its own for the field, or where another post or a menu printed it.
	 *
	 * @param array<string,mixed> $segment
	 */
	private function saysItsOwn( string $html, array $segment, string $lang ): bool {
		$reader = $this->tm->reader();
		if ( ! $reader->anyOwnWords( $lang ) ) {
			return false;
		}
		$page  = self::pagePlace();
		$place = $this->placeAt( self::intVal( $segment, 'v_start' ) );
		foreach ( $this->identify( $html, array( $segment ) ) as $known ) {
			foreach ( self::identitiesOf( $known ) as $one ) {
				$hash = (string) $one['unit']['hash'];
				if ( $reader->hasOwnWords( $hash, $lang ) && ( $place !== $page || null !== $reader->ownFieldSlot( $hash, $lang, (int) substr( $page, 5 ) ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Where this render's new rows were seen, for the queue's hook. */
	private function contextLabel(): string {
		if ( is_singular() ) {
			return 'post:' . (int) get_queried_object_id();
		}
		$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return 'url:' . ( '' === $path ? '/' : $path );
	}

	/** @param array<mixed,mixed> $row */
	private static function intVal( array $row, string $key ): int {
		return isset( $row[ $key ] ) && is_numeric( $row[ $key ] ) ? (int) $row[ $key ] : 0;
	}

	/** @param array<mixed,mixed> $row */
	private static function strVal( array $row, string $key ): string {
		return isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) ? (string) $row[ $key ] : '';
	}

	/** @return array{skeleton:string,placeholders:array<int,string>,hash:string}|null */
	private static function unitOf( mixed $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$ph = array();
		if ( isset( $raw['placeholders'] ) && is_array( $raw['placeholders'] ) && array() !== $raw['placeholders'] ) {
			foreach ( $raw['placeholders'] as $k => $v ) {
				if ( is_scalar( $v ) ) {
					$ph[ (int) $k ] = (string) $v;
				}
			}
		}
		return array(
			'skeleton'     => isset( $raw['skeleton'] ) && is_scalar( $raw['skeleton'] ) ? (string) $raw['skeleton'] : '',
			'placeholders' => $ph,
			'hash'         => isset( $raw['hash'] ) && is_scalar( $raw['hash'] ) ? (string) $raw['hash'] : '',
		);
	}
}
