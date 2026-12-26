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

use ZeroLingua\Blocks\EtchPropUses;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Seam\Segmenter;
use ZeroLingua\Selector\Refusal;
use ZeroLingua\Seo\OriginalOnly;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Security\Authz;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\Resolver;

final class PrintedPage {

	/** Where a tag was, in line(): a private-use character no text holds. */
	private const EDGE = "\u{E000}";

	/** …and where it was no inline one: what fills a `⟦n⟧` does not go on past it. */
	private const BLOCK = "\u{E001}";

	/** A letter of a script that tells its words apart with spaces (Korean attaches particles to them). */
	private const LETTER = '(?:[^\P{L}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]|[\p{N}\p{M}])';

	/** An element marked «do not translate», whole: those of its name inside it have their own closers. On <body> it only stops the browser's translator. */
	private const KEPT = '#<(?!body\b)([\w-]+)(?=\s)[^>]*?\s(?:translate\s*=\s*["\']?no(?=["\'\s>/])|class\s*=\s*["\']?[^"\'>]*(?<![\w-])(?:zl-)?notranslate(?![\w-]))[^>]*>(?<in>(?:[^<]++|<(?!/?\1(?![\w-]))|<\1(?![\w-])[^>]*>(?&in)</\1>)*+)</\1>#is';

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

	/** @var array<string,string> hash => source of the site-wide ones printed translated: the bar finds them by it (L28505). */
	private array $site = array();

	/** @var list<string> short samples of visible text written by inline author scripts (editor-only hint). */
	private array $script_hints = array();

	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly Extractor $extractor,
		private readonly ?Resolver $resolver = null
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

	/** @return array<string,string> hash => source: the site-wide texts printed() found. */
	public function site(): array {
		return $this->site;
	}

	public static function onFinish( callable $finisher ): void {
		self::$finisher = $finisher;
	}

	public static function finish( string $chunk, int $phase ): string {
		self::$kept .= $chunk;
		if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) || null === self::$finisher ) {
			return $chunk;
		}
		try {
			$add = (string) call_user_func( self::$finisher, self::$kept );
		} catch ( \Throwable $e ) { // inside ob_end it would be a blank page (as Seam\HtmlSeam::filter())
			error_log( sprintf( '[ZeroLingua] The bar\'s count of the page failed on this render: %s at %s:%d', $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a count that stood down is a defect somebody has to see.
			return $chunk;
		}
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
		$html = (string) preg_replace( array( '#<!--zl-bar-->.*?<!--/zl-bar-->#s', '#<(script|style|template)\b[^>]*>.*?</\1>#is' ), ' ', substr( $html, (int) stripos( $html, '<body' ) ) );
		$html = preg_replace( self::KEPT, ' <br> ', $html ) ?? $html;
		$norm = static fn( string $s ): string => trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		// The value a field shows is read as its placeholder is.
		$labels = (string) preg_replace( '#(<input\b(?![^>]*\stype\s*=\s*["\']?(?!(?:' . implode( '|', array_filter( EtchPropUses::READ_VALUE_TYPES ) ) . ')\b)\w)[^>]*?\s)value(?=\s*=)#i', '$1placeholder', $html );
		preg_match_all( '#\s(alt|title|aria-label|placeholder|value|content|href|data-[a-z0-9_-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $labels, $m );
		$words = self::line( (string) preg_replace( array( '#</?(?:br|img|' . Refusal::INLINE . ')\b[^>]*>#i', '#<[^>]+>#' ), array( self::EDGE, self::BLOCK ), $html ) );
		$read  = array();
		$codes = array(); // what no reader reads: a lone lowercase word there is a setting («off»), and so is a colour («ECECEC»)
		foreach ( $m[1] as $i => $name ) {
			$value = $m[2][ $i ] . $m[3][ $i ];
			if ( in_array( strtolower( $name ), Segmenter::ATTRS, true ) ) {
				$read[] = $value;
			} else {
				$data = json_decode( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), true );
				$data = is_array( $data ) ? $data : array( $value );
				array_walk_recursive( $data, static function ( $said ) use ( &$codes ): void {
					if ( is_string( $said ) && 1 !== preg_match( '/^\s*(?:[a-z0-9_-]*|#?(?:[0-9a-f]{6}|[0-9A-F]{6}))\s*$/', $said ) ) {
						$codes[] = $said;
					}
				} );
			}
		}
		$attrs = self::line( implode( self::EDGE . '¦' . self::EDGE, array_merge( $read, $codes ) ) );
		preg_match_all( '#\s(?:src|data-src|poster)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')|background-image\s*:\s*url\(\s*["\']?([^"\')]+)["\']?\s*\)#i', $html, $mm );
		$m_urls = array();
		foreach ( array_filter( array_merge( $mm[1], $mm[2], $mm[3] ) ) as $mu ) {
			$clean    = (string) strtok( trim( html_entity_decode( $mu, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), '?#' );
			$m_urls[] = $clean;
			$m_urls[] = (string) preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $clean );
		}
		$media_hay = ' ' . implode( ' ', array_unique( $m_urls ) ) . ' ';
		// The bar's walker again: what is said in a <noscript> or a <textarea> is no text node of its.
		$chunks = array_unique( array_filter( array_map( $norm, preg_split( '#<[^>]+>#', (string) preg_replace( '#<(noscript|textarea)\b[^>]*>.*?</\1>#is', ' <br> ', $html ) ) ?: array() ) ) );
		$hash  = fn( string $t ): string => (string) ( $this->extractor->unit( $t )['hash'] ?? '' );
		$titles = array_map(
			static function ( int $id ): string {
				$raw = get_post_field( 'post_title', $id );
				return is_scalar( $raw ) ? (string) $raw : '';
			},
			get_posts( array( 'post_type' => OriginalOnly::owedTitleTypes(), 'post_status' => 'publish', 'numberposts' => 300, 'fields' => 'ids', 'suppress_filters' => true ) )
		);
		// What was served in a place of its own is what is printed there, before another page's title translated alike.
		$origins += array_fill_keys( array_keys( self::$slotted ), 'slot' );
		$origins += array_fill_keys( array_filter( array_map( $hash, $titles ) ), 'nav' );
		$site     = $this->tm->ownership()->globalAmong( array_filter( array_map( $hash, array_slice( $chunks, 0, 2000 ) ) ), false );
		// …and those this request served translated, by their row (L28505), where one fills a place, as the bar's walker reads it.
		$fold     = static fn( string $s ): string => Hasher::foldHoleText( $norm( $s ) );
		$told     = array_map( $fold, $this->resolver?->said( $lang ) ?? array() );
		$filled   = array_flip( array_map( $fold, array_slice( $chunks, 0, 2000 ) ) );
		$brought  = array_diff_key( array_filter( $told, static fn( string $s ): bool => isset( $filled[ $s ] ) ), $origins, array_flip( $site ) );
		$brought  = array_intersect_key( $brought, array_flip( $this->tm->ownership()->globalAmong( array_keys( $brought ), false ) ) );
		$site     = array_merge( $site, array_keys( $brought ) );
		$origins += array_fill_keys( array_diff( $site, $this->tm->ownership()->onlyTermsOf( $site, OriginalOnly::taxonomies() ) ), 'site' );
		$hashes = array_keys( $origins );
		$src    = $this->tm->rows()->sourcesForHashes( $hashes );
		$tr     = $this->tm->rows()->translationsForHashes( $hashes );
		// …and what is served: of a changed text, its previous one's translation until its own is approved (L26423).
		$served = $this->tm->rows()->servedRowsForHashes( $hashes );
		// A row the bar could take for another is not brought: whatever either may say here (what was served, its original, this language's or a fallback's).
		$codes = array_flip( array_merge( array( $lang ), Registry::fallbacksFor( $lang ) ) );
		$may   = array();
		foreach ( $told + array_fill_keys( $hashes, '' ) as $h => $text ) {
			$may[ $h ] = array_filter( array_unique( array_map( $fold, array_merge( array( $text, (string) ( $src[ $h ] ?? '' ) ), array_column( array_intersect_key( $served[ $h ] ?? array(), $codes ), 'text' ) ) ) ) );
		}
		$twice   = array_filter( array_count_values( array_merge( ...array_values( $may ) ) ), static fn( int $n ): bool => $n > 1 );
		$alone   = array_filter( $may, static fn( array $of ): bool => array() === array_intersect_key( array_flip( $of ), $twice ) );
		$origins = array_diff_key( $origins, array_diff_key( $brought, $alone ) );
		$pid    = function_exists( 'is_singular' ) && is_singular() ? (int) get_queried_object_id() : 0;
		$s_set  = $pid > 0 ? array_intersect( $hashes, array_keys( $this->tm->gates()->slottedHashes() ) ) : array();
		$pslots = array() !== $s_set ? $this->tm->rows()->postSlotTexts( $s_set, $pid, $lang ) : array();
		// Every way the page may say each row, [the row, as written, as compared, which]: as served, its original, its draft.
		$seen  = array_flip( $this->tm->ownership()->observedAmong( $hashes ) );
		$turn  = array_flip( array_values( array_unique( $origins ) ) );
		$plain = array();
		$holes = array( array(), array() ); // rows with a `⟦n⟧`: owned, and the folds only seen on a page
		foreach ( $origins as $h => $from ) {
			$holed = str_contains( (string) ( $src[ $h ] ?? '' ), "\u{27E6}" );
			$had   = array( '' => true );
			foreach ( array( array_merge( self::$slotted[ $h ] ?? array(), $pslots[ $h ]['served'] ?? array(), array( $brought[ $h ] ?? $served[ $h ][ $lang ]['text'] ?? '' ) ), array( $src[ $h ] ?? '' ), array_merge( $pslots[ $h ]['drafts'] ?? array(), array( $tr[ $h ][ $lang ] ?? '' ) ) ) as $which => $says ) {
				foreach ( $says as $said ) {
					$file = $norm( wp_strip_all_tags( (string) $said ) );
					$text = Hasher::foldHoleText( $file );
					if ( isset( $had[ $text ] ) ) {
						continue;
					}
					$had[ $text ] = true;
					$row          = array( (string) $h, $file, $text, $which );
					if ( $holed ) {
						$holes[ isset( $seen[ $h ] ) ? 1 : 0 ][] = $row;
					} else {
						$plain[] = $row;
					}
				}
			}
		}
		// An origin before the next, in each the longest first, and of two rows that say the same, the one served so.
		$first = static fn( array $a, array $b ): int => array( $turn[ $origins[ $a[0] ] ], strlen( $b[2] ), $a[3] ) <=> array( $turn[ $origins[ $b[0] ] ], strlen( $a[2] ), $b[3] );
		usort( $plain, $first );
		usort( $holes[0], $first );
		usort( $holes[1], $first );
		$out = array();
		// A text that fills its place, from tag to tag, before one said inside another («Questions», «Frequent questions»).
		foreach ( array( array( $holes[0], false ), array( $plain, true ), array( $plain, false ), array( $holes[1], false ) ) as [ $rows, $whole ] ) {
			foreach ( $rows as [ $h, $file, $text ] ) {
				$from = $origins[ $h ];
				if ( isset( $out[ $h ] ) || ( 'nav' === $from && ! $whole ) ) { // another page's title inside a sentence is that sentence's word
					continue;
				}
				if ( self::take( $words, $text, $whole ) || ( ( '' === $from || 'form' === $from ) && self::take( $attrs, $text, $whole ) ) || str_contains( $media_hay, ' ' . $file . ' ' ) ) {
					$out[ $h ] = $from;
				}
			}
		}
		$this->site = array_map( 'strval', array_intersect_key( $src, array_intersect( $out, array( 'site' ) ), $alone ) );
		return $this->inScripts( $page, $always + array_intersect_key( $origins, $out ) ); // in the page's order: «all texts» lists it
	}

	/**
	 * Words as compared — read as typed: WordPress may have curled the quotes and dashes a row holds — on one line,
	 * and where in it a tag, or an attribute's value, begins or ends (true: a BLOCK's).
	 *
	 * @return array{0:string,1:array<int,bool>}
	 */
	private static function line( string $marked ): array {
		$text  = '';
		$edges = array( 0 => true );
		$typed = Hasher::foldHoleText( html_entity_decode( $marked, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		foreach ( (array) preg_split( '/(\s*(?:[' . self::EDGE . self::BLOCK . ']\s*)+)/u', $typed, -1, PREG_SPLIT_DELIM_CAPTURE ) as $i => $part ) {
			if ( 0 === $i % 2 ) {
				$text .= $part;
				continue;
			}
			$block                    = str_contains( (string) $part, self::BLOCK );
			$edges[ strlen( $text ) ] = $block;
			$text                    .= str_contains( (string) $part, ' ' ) ? ' ' : '';
			$edges[ strlen( $text ) ] = $block;
		}
		$edges[ strlen( $text ) ] = true;
		return array( $text, $edges );
	}

	/**
	 * Take $text out of a line() once: where it fills the place between two edges ($whole), or anywhere but inside
	 * a word. What is taken keeps its length, so the edges stay where they were.
	 *
	 * @param array{0:string,1:array<int,bool>} $line
	 */
	private static function take( array &$line, string $text, bool $whole ): bool {
		$hole = $whole ? null : Hasher::holePattern( $text, false );
		if ( null !== $hole ) {
			$from = 0;
			do {
				if ( 1 !== preg_match( $hole, $line[0], $m, PREG_OFFSET_CAPTURE, $from ) ) {
					return false;
				}
				[ $text, $at ] = $m[0];
				$from          = $at + max( 1, strlen( mb_substr( $text, 0, 1 ) ) );
				$past          = false;
				foreach ( array_slice( $m, 1 ) as [ $fill, $k ] ) {
					for ( $end = $k + strlen( $fill ), ++$k; $k < $end; $k++ ) {
						$past = $past || ( $line[1][ $k ] ?? false );
					}
				}
			} while ( $past );
		} else {
			$at = strpos( $line[0], $text );
			while ( false !== $at && ( ! self::ends( $line, $at, $whole ) || ! self::ends( $line, $at + strlen( $text ), $whole ) ) ) {
				$at = strpos( $line[0], $text, $at + 1 );
			}
		}
		if ( false === $at || '' === $text ) {
			return false;
		}
		$line[0] = substr_replace( $line[0], strlen( $text ) > 1 ? str_pad( '¦', strlen( $text ) ) : ' ', $at, strlen( $text ) );
		return true;
	}

	/**
	 * May a text begin or end here? At an edge, and unless $edge is asked for, wherever no word goes on (told only
	 * in the scripts that put spaces between words).
	 *
	 * @param array{0:string,1:array<int,bool>} $line
	 */
	private static function ends( array $line, int $at, bool $edge ): bool {
		return isset( $line[1][ $at ] ) || ( ! $edge && 1 !== preg_match( '/\G(?<=' . self::LETTER . ')' . self::LETTER . '/u', $line[0], $m, 0, $at ) );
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
