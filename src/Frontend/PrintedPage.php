<?php
/**
 * WHAT THIS VERY REQUEST PRINTS, the closed chip's subject (DECISIONS 2026-10-19): for an editor only,
 * the page is kept as it is written (a buffer that passes it through, adding the chip's words before
 * </body>), and the rows whose words are in it are the page's — the open bar's question. Nothing for visitors.
 *
 * @package ZeroLingua\Frontend
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Security\Authz;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;

final class PrintedPage {

	private static bool $on = false;

	/** What has been written so far (a buffer flushed early arrives in parts). */
	private static string $kept = '';

	/** @var callable|null fn( string $html ): string — what to add before </body>. */
	private static $finisher = null;

	/** @var array<string,string> hash => what zero_lingua_text() returned this request (CodeStrings), looked for in its scripts too. */
	private static array $said = array();

	/** @var array<string,list<string>> hash => texts served from a slot override this request (menu, Bricks), so printed() matches them. */
	private static array $slotted = array();

	/** @var array<string,string> hash => source of those printed inside a <script>, for the bar's «hidden» (L27029). */
	private array $scripted = array();

	/** @var list<string> short samples of visible text written by inline author scripts (editor-only hint). */
	private array $script_hints = array();

	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly Extractor $extractor
	) {}

	public function register(): void {
		add_action( 'template_redirect', array( self::class, 'start' ), PHP_INT_MAX );
	}

	/** The outermost buffer of an editor's page (later ones flush into it); the toolbar is marked, it is not the page's. */
	public static function start(): void {
		$sweep = \ZeroLingua\Seam\SweepRequest::measuring();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview check.
		if ( self::$on || is_admin() || is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || isset( $_GET['elementor-preview'] ) ) {
			return;
		}
		if ( $sweep ? ! is_singular() : ( ! Authz::barEnabled() || ! Authz::barHere() ) ) {
			return;
		}
		self::$on = ob_start( array( self::class, 'finish' ) );
		if ( ! $sweep ) {
			add_action( 'wp_before_admin_bar_render', static function (): void { echo '<!--zl-bar-->'; }, PHP_INT_MIN );
			add_action( 'wp_after_admin_bar_render', static function (): void { echo '<!--/zl-bar-->'; }, PHP_INT_MAX );
		}
	}

	public static function active(): bool {
		return self::$on;
	}

	public static function said( string $hash, string $returned ): void {
		if ( self::$on ) {
			self::$said[ $hash ] = $returned;
		}
	}

	/** Records a slot-overridden text served on an editor's page so printed() claims its hash. */
	public static function slotted( string $hash, string $served ): void {
		if ( self::$on && '' !== $hash && '' !== $served ) {
			self::$slotted[ $hash ][] = $served;
		}
	}

	/** @return array<string,string> hash => source: what printed() found only inside a <script>. */
	public function scripted(): array {
		return $this->scripted;
	}

	public static function onFinish( callable $finisher ): void {
		self::$finisher = $finisher;
	}

	public static function finish( string $chunk, int $phase ): string {
		self::$kept .= $chunk;
		if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) || null === self::$finisher ) {
			return $chunk;
		}
		$add = (string) call_user_func( self::$finisher, self::$kept );
		$at  = strripos( $chunk, '</body>' );
		return false === $at ? $chunk . $add : substr( $chunk, 0, $at ) . $add . substr( $chunk, $at );
	}

	/**
	 * Of $origins (the post's rows, its forms', its templates' — hash => where it comes from, in that
	 * order), plus the navigation's titles and the site-wide strings in the page's text: the rows whose
	 * words — served, drafted or original — are in the body, each text taken once (as the bar's walker
	 * claims), with where each comes from (PrintedSet). Attributes and links: the post's and its forms' rows only.
	 *
	 * @param array<string,string> $origins hash => '' (the post's), 'form', 't:<template id>'
	 * @param array<string,string> $always  rows counted as printed (SEO, forms), hash => origin
	 * @return array<string,string> hash => origin
	 */
	public function printed( string $html, array $origins, array $always, string $lang ): array {
		$page = $html;
		// The bar's walker's rules: no toolbar, no code, nothing marked «do not translate» (a language switcher).
		$html = (string) preg_replace( array( '#<!--zl-bar-->.*?<!--/zl-bar-->#s', '#<(script|style|template)\b[^>]*>.*?</\1>#is', '#<(\w+)\b[^>]*(?:\btranslate\s*=\s*["\']no["\']|\bclass\s*=\s*["\'][^"\']*\b(?:zl-)?notranslate\b)[^>]*>.*?</\1>#is' ), ' ', substr( $html, (int) stripos( $html, '<body' ) ) );
		$norm = static fn( string $s ): string => trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		preg_match_all( '#\s(?:alt|title|aria-label|placeholder|value|content|href|data-[a-z0-9_-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $html, $m );
		$attrs  = ' ' . $norm( implode( ' ', array_merge( $m[1], $m[2] ) ) ) . ' ';
		preg_match_all( '#\s(?:src|data-src|poster)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')|background-image\s*:\s*url\(\s*["\']?([^"\')]+)["\']?\s*\)#i', $html, $mm );
		$m_urls = array();
		foreach ( array_filter( array_merge( $mm[1], $mm[2], $mm[3] ) ) as $mu ) {
			$clean    = (string) strtok( trim( html_entity_decode( $mu, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), '?#' );
			$m_urls[] = $clean;
			$m_urls[] = (string) preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $clean );
		}
		$media_hay = ' ' . implode( ' ', array_unique( $m_urls ) ) . ' ';
		$chunks = array_unique( array_filter( array_map( $norm, preg_split( '#<[^>]+>#', $html ) ?: array() ) ) );
		// Glued across inline tags (a link inside a sentence): the sentence is one text.
		$glued = ' ' . $norm( (string) preg_replace( '#<[^>]+>#', '', $html ) ) . ' ';
		$hash  = fn( string $t ): string => (string) ( $this->extractor->unit( $t )['hash'] ?? '' );
		$titles = array_map(
			static function ( int $id ): string {
				$raw = get_post_field( 'post_title', $id );
				return is_scalar( $raw ) ? (string) $raw : '';
			},
			get_posts( array( 'post_type' => array_values( get_post_types( array( 'public' => true ) ) ), 'post_status' => 'publish', 'numberposts' => 300, 'fields' => 'ids', 'suppress_filters' => true ) )
		);
		$origins += array_fill_keys( array_filter( array_map( $hash, $titles ) ), 'nav' );
		$origins += array_fill_keys( $this->tm->ownership()->globalAmong( array_filter( array_map( $hash, array_slice( $chunks, 0, 2000 ) ) ), false ), 'site' );
		$origins += array_fill_keys( array_keys( self::$slotted ), 'site' );
		$hashes = array_keys( $origins );
		$src    = $this->tm->rows()->sourcesForHashes( $hashes );
		$tr     = $this->tm->rows()->translationsForHashes( $hashes );
		// …and a changed text, read in its previous text's translation until its own is approved (L26423).
		$prev   = $this->tm->rows()->servedRowsForHashes( array_keys( $this->tm->rows()->servingPreviousAmong( $hashes ) ) );
		$pid    = function_exists( 'is_singular' ) && is_singular() ? (int) get_queried_object_id() : 0;
		$s_set  = $pid > 0 ? array_intersect( $hashes, array_keys( $this->tm->gates()->slottedHashes() ) ) : array();
		$pslots = array() !== $s_set ? $this->tm->rows()->postSlotTexts( $s_set, $pid, $lang ) : array();
		$out    = $always;
		$take   = static function ( string &$hay, string $text ): bool {
			$at  = '' === $text ? false : strpos( $hay, $text );
			$hay = false === $at ? $hay : substr( $hay, 0, $at ) . ' ¦ ' . substr( $hay, $at + strlen( $text ) );
			return false !== $at;
		};
		$take_hole = static function ( string &$hay, string $text ): bool {
			$re = Hasher::holePattern( $text, false );
			if ( null === $re ) {
				return false;
			}
			$folded = Hasher::foldHoleText( $hay );
			if ( 1 !== preg_match( $re, $folded, $hm, PREG_OFFSET_CAPTURE ) ) {
				return false;
			}
			$at  = (int) $hm[0][1];
			$hay = substr( $folded, 0, $at ) . ' ¦ ' . substr( $folded, $at + strlen( (string) $hm[0][0] ) );
			return true;
		};
		// Match owned `⟦n⟧` rows first, plain rows second, and observed `seen` folds last (mirrors bar-fe.js).
		$seen    = array_flip( $this->tm->ownership()->observedAmong( $hashes ) );
		$buckets = array( array(), array(), array() );
		foreach ( $origins as $h => $from ) {
			$b                   = str_contains( (string) ( $src[ $h ] ?? '' ), "\u{27E6}" ) ? ( isset( $seen[ $h ] ) ? 2 : 0 ) : 1;
			$buckets[ $b ][ $h ] = $from;
		}
		foreach ( $buckets[0] + $buckets[1] + $buckets[2] as $h => $from ) {
			$candidates = array_merge( self::$slotted[ $h ] ?? array(), $pslots[ $h ] ?? array(), array( $tr[ $h ][ $lang ] ?? '', $prev[ $h ][ $lang ]['text'] ?? '', $src[ $h ] ?? '' ) );
			foreach ( array_unique( $candidates ) as $said ) {
				$text = $norm( wp_strip_all_tags( (string) $said ) );
				$hit  = str_contains( $text, "\u{27E6}" )
					? ( $take_hole( $glued, $text ) || ( ( '' === $from || 'form' === $from ) && $take_hole( $attrs, $text ) ) )
					: ( $take( $glued, $text ) || ( ( '' === $from || 'form' === $from ) && $take( $attrs, $text ) ) || ( '' !== $text && str_contains( $media_hay, ' ' . $text . ' ' ) ) );
				if ( $hit ) {
					$out[ $h ] ??= $from;
					break;
				}
			}
		}
		return $this->inScripts( $page, $out );
	}

	/** @return list<string> short samples of visible text literals detected inside inline author scripts. */
	public function scriptHints(): array {
		return $this->script_hints;
	}

	/**
	 * …and what zero_lingua_text() returned that the page printed nowhere else but as a whole literal of
	 * one of its scripts (a banner from PHP, L27029): wp_json_encode's two forms or esc_js, in the raw
	 * script, never a decoded one. Not the plugin's own scripts nor WordPress's translation JSON.
	 *
	 * @param array<string,string> $out hash => origin
	 * @return array<string,string>
	 */
	private function inScripts( string $page, array $out ): array {
		$this->script_hints = \ZeroLingua\Translate\ScriptTextDetector::inHtml( $page );
		$said               = array_diff_key( self::$said, $out );
		preg_match_all( '#<script\b(?![^>]*\bid\s*=\s*["\'](?:zl-|[^"\']*-js-translations["\']))[^>]*>(.*?)</script>#is', array() === $said ? '' : $page, $sm );
		$js  = implode( "\n", $sm[1] ?? array() );
		$src = '' === $js ? array() : $this->tm->rows()->sourcesForHashes( array_keys( $said ) );
		foreach ( array_intersect_key( $said, $src ) as $h => $text ) {
			$esc = esc_js( $text );
			foreach ( array( wp_json_encode( $text ), wp_json_encode( $text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), "'{$esc}'", "\"{$esc}\"" ) as $literal ) {
				if ( is_string( $literal ) && str_contains( $js, $literal ) ) {
					$out[ $h ]            = 'site';
					$this->scripted[ $h ] = (string) $src[ $h ];
					break;
				}
			}
		}
		return $out;
	}
}
