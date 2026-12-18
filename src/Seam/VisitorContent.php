<?php
/**
 * Reviews and comments, translated from the language each is written in (L19953) (L26722).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Detect\Detector;
use ZeroLingua\Detect\Families;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;

final class VisitorContent {

	/** The WP-cron event. */
	public const EVENT = Persisted::VISITOR_RUN;

	/** hash => the language it is written in ('' when the detector could not place it). */
	public const LANGS = Persisted::VISITOR_LANGS;

	/** Texts read per run. */
	public const BATCH = 500;

	/** hash => 1: already asked of the AI in the default language. */
	public const DEFAULT_DONE = Persisted::VISITOR_DEFAULT;

	/** Texts asked of the AI in the default language per run. */
	public const DEFAULT_BATCH = 100;

	/** Today (UTC): {day, n} translations asked (DAILY). */
	public const DAY = Persisted::VISITOR_DAY;

	/** Translations (a text into one language) asked per UTC day, `zero_lingua/visitor_ai_daily`. */
	public const DAILY = 200;

	/** The source language named for a text the detector could not place. */
	private const UNKNOWN = 'und';

	/** @var \Closure(string):string text → its language code, '' when unknown */
	private \Closure $detect;

	/**
	 * @param \Closure():bool                          $can     whether the AI would take work now
	 *                                                        (a licence, a key, budget left)
	 * @param \Closure(list<string>,string):mixed      $enqueue hashes, language → queued (AiQueue::enqueue,
	 *                                                        as work nobody asked for)
	 * @param \Closure(list<string>,string,string,bool):array<int,?string> $draft texts, from, to, whether
	 *                                                        nobody waits on them → the AI's drafts by
	 *                                                        index (AiTranslator::draftTexts)
	 * @param \Closure():bool                          $approve whether the AI's work lands approved
	 *                                                        (the automation)
	 * @param (\Closure(string):string)|null           $detect  the detector, replaceable in a test
	 */
	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly Registry $registry,
		private readonly \Closure $can,
		private readonly \Closure $enqueue,
		private readonly \Closure $draft,
		private readonly \Closure $approve,
		?\Closure $detect = null
	) {
		// The detector's FIRST CHOICE, whatever its level: its levels are calibrated on a whole
		// post, and a one-line review rarely reaches them, while its first choice is usually
		// right. A wrong guess costs one language the review is not translated into; no guess at all
		// sends it to every one.
		$this->detect = $detect ?? static function ( string $text ): string {
			return (string) ( ( new Detector() )->detect( array( $text ) )['language'] ?? '' );
		};
	}

	public function register(): void {
		add_action( 'zero_lingua/visitor_content_collected', array( $this, 'schedule' ) );
		add_action( self::EVENT, array( $this, 'onEvent' ) );
		add_action( 'transition_comment_status', array( $this, 'onCommentStatus' ), 10, 3 );
		add_action( 'delete_comment', array( $this, 'onCommentGone' ), 10, 2 );
	}

	/**
	 * A comment that stops being public — spam, trash, back to pending — takes its text along.
	 *
	 * @param mixed $comment
	 */
	public function onCommentStatus( string $to, string $from, $comment ): void {
		if ( 'approved' === $from && 'approved' !== $to ) {
			$this->onCommentGone( 0, $comment );
		}
	}

	/**
	 * WHAT A GONE COMMENT LEFT: the rows its body made, found by segmenting it as a page
	 * prints it, deleted with their translations when only a visitor wrote them — so a
	 * spammed or deleted comment is not kept, translated, for good (audit 03-10). A
	 * comment that comes back is collected again by the next public render.
	 *
	 * @param mixed $comment
	 */
	public function onCommentGone( int $id, $comment = null ): void {
		$comment = $comment instanceof \WP_Comment ? $comment : ( $id > 0 ? get_comment( $id ) : null );
		if ( ! $comment instanceof \WP_Comment || '' === trim( (string) $comment->comment_content ) ) {
			return;
		}
		$body = (string) apply_filters( 'comment_text', (string) $comment->comment_content, $comment, array() );
		$body = str_contains( $body, '<p' ) ? $body : '<p>' . $body . '</p>'; // as wpautop() leaves a one-line body
		$html = '<!DOCTYPE html><html><body><div class="comment-list"><div class="comment-content">' . $body . '</div></div></body></html>';
		$hasher = new Hasher();
		$hashes = array_keys( ( new Identity( new Extractor( $hasher ), $hasher ) )->hashesIn( $html, true ) );
		$gone = $this->tm->removal()->visitorOnly( $hashes );
		if ( array() !== $gone ) {
			$this->tm->removal()->forgetSourceRows( $gone );
		}
	}

	/** A render stored new texts: one run a minute from now, if none is waiting. */
	public function schedule(): void {
		if ( false === wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::EVENT );
		}
	}

	/** The cron event's callback. */
	public function onEvent(): void {
		$this->run();
	}

	/**
	 * Stamp the language of every visitor text not stamped yet, and queue each into the site's
	 * other languages. Returns how many texts were stamped.
	 */
	public function run(): int {
		// Nothing the AI could take — no licence, no key, no monthly budget set or left: nothing
		// is stamped, and the first run after it can reads them all as new.
		if ( ! ( $this->can )() ) {
			return 0;
		}
		$langs = get_option( self::LANGS );
		$langs = is_array( $langs ) ? $langs : array();
		$day   = get_option( self::DAY );
		$used  = is_array( $day ) && gmdate( 'Y-m-d' ) === ( $day['day'] ?? '' ) ? (int) ( $day['n'] ?? 0 ) : 0;
		$raw_daily = Hooks::filter( 'zero_lingua/visitor_ai_daily', self::DAILY );
		$daily     = is_scalar( $raw_daily ) ? (int) $raw_daily : ( null === $raw_daily ? 0 : self::DAILY );
		$left      = $daily - $used;
		$all   = $this->targets( true );
		$new   = array();
		$seen  = array();
		$cut   = false;
		$after = '';
		do {
			$rows = $this->tm->ownership()->visitorRows( $after, self::BATCH );
			foreach ( $rows as $hash => $text ) {
				$after         = (string) $hash;
				$seen[ $hash ] = true;
				if ( array_key_exists( $hash, $langs ) ) {
					continue;
				}
				$lang = self::siteLanguage( ( $this->detect )( self::plain( $text ) ), $all );
				$cost = count( array_diff( $all, array( $lang ) ) );
				// THE DAY'S CAP: what is left waits unstamped, read again by tomorrow's run (UTC).
				if ( $cost > $left ) {
					wp_schedule_single_event( ( intdiv( time(), DAY_IN_SECONDS ) + 1 ) * DAY_IN_SECONDS, self::EVENT );
					$cut = true;
					break 2;
				}
				$left        -= $cost;
				$used        += $cost;
				$new[ $hash ] = $lang;
			}
		} while ( count( $rows ) === self::BATCH && count( $new ) < self::BATCH );
		// BOUNDED BY WHAT EXISTS: a pass that read every visitor row keeps only those, so what the
		// sweep or a gone comment removed leaves the list too (never the oldest: it would be read again).
		$kept = ! $cut && count( $rows ) < self::BATCH ? array_intersect_key( $langs, $seen ) : $langs;
		if ( array() !== $new || count( $kept ) !== count( $langs ) ) {
			$langs = $kept + $new;
			update_option( self::LANGS, $langs, false );
		}
		if ( array() !== $new ) {
			update_option( self::DAY, array( 'day' => gmdate( 'Y-m-d' ), 'n' => $used ), false );
		}
		$this->intoDefault( $langs );
		if ( array() !== $new ) {
			foreach ( $this->targets( false ) as $target ) {
				$into = array_keys( array_filter( $new, static fn( string $written ): bool => $written !== $target ) );
				if ( array() !== $into ) {
					( $this->enqueue )( array_map( 'strval', $into ), $target );
				}
			}
		}
		return count( $new );
	}

	/**
	 * THE DEFAULT LANGUAGE'S PAGES TOO: every text written in another language — or in none
	 * the site has — asked of the AI in the default language, grouped by the language it is in,
	 * DEFAULT_BATCH per run, each once; the answer goes under TranslationMemory::VISITOR_CONTEXT,
	 * where the seam's source render reads it. Another run is scheduled while texts are left.
	 *
	 * @param array<string,string> $langs hash => the language it is written in
	 */
	private function intoDefault( array $langs ): void {
		$def_code = $this->registry->default()['code'] ?? '';
		$default  = is_scalar( $def_code ) ? (string) $def_code : '';
		if ( '' === $default ) {
			return;
		}
		$stored = get_option( self::DEFAULT_DONE );
		$stored = is_array( $stored ) ? $stored : array();
		$done   = array_intersect_key( $stored, $langs ); // no bigger than LANGS, which is bounded by the rows
		$todo   = array_slice( array_diff_key( array_filter( $langs, static fn( string $l ): bool => $l !== $default ), $done ), 0, self::DEFAULT_BATCH, true );
		if ( array() === $todo ) {
			if ( count( $done ) !== count( $stored ) ) {
				update_option( self::DEFAULT_DONE, $done, false );
			}
			return;
		}
		$texts  = $this->tm->rows()->sourcesForHashes( array_keys( $todo ) );
		$review = ( $this->approve )() ? TranslationMemory::REVIEW_APPROVED : TranslationMemory::REVIEW_DRAFT;
		$groups = array();
		foreach ( $todo as $hash => $lang ) {
			$done[ $hash ] = 1;
			$groups[ '' === $lang ? self::UNKNOWN : $lang ][] = (string) $hash;
		}
		foreach ( $groups as $from => $hashes ) {
			$sources = array_map( static fn( string $h ): string => (string) ( $texts[ $h ] ?? '' ), $hashes );
			// A WP-cron run: nobody waits on these drafts, so they ask for the queue's reasoning
			// effort.
			$drafts  = ( $this->draft )( $sources, (string) $from, $default, true );
			foreach ( $hashes as $i => $hash ) {
				$text = $drafts[ $i ] ?? null;
				if ( is_string( $text ) && '' !== trim( $text ) ) {
					$this->tm->writer()->setOwnTranslation( $hash, $default, TranslationMemory::VISITOR_CONTEXT, $text, TranslationMemory::ORIGIN_AI, $review );
				}
			}
		}
		update_option( self::DEFAULT_DONE, $done, false );
		if ( count( array_diff_key( array_filter( $langs, static fn( string $l ): bool => $l !== $default ), $done ) ) > 0 ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::EVENT );
		}
	}

	/**
	 * The language $detected is, as the site writes it: the site's own code when it is one of
	 * $site's by family ('es' for `es-ES`), else its family's code ('de') — a language the site
	 * does not have is still named («See original (German)») and sent to every language. ''
	 * when nothing was detected. Pure.
	 *
	 * @param list<string> $site
	 */
	public static function siteLanguage( string $detected, array $site ): string {
		if ( '' === $detected ) {
			return '';
		}
		$base = Families::base( $detected );
		// The detector's own rule, equivalents included (a review read as `no` on a site with `nb`).
		return Families::onSite( $base, $site ) ?? $base;
	}

	/**
	 * The languages a visitor text is translated into: every enabled one but the default — the
	 * default language's pages show what visitors wrote as written — or, with $all, every one.
	 *
	 * @return list<string>
	 */
	private function targets( bool $all ): array {
		$def_code = $this->registry->default()['code'] ?? '';
		$default  = is_scalar( $def_code ) ? (string) $def_code : '';
		$out      = array();
		foreach ( $this->registry->enabled() as $lang ) {
			$code = isset( $lang['code'] ) && is_scalar( $lang['code'] ) ? (string) $lang['code'] : '';
			if ( '' !== $code && ( $all || $code !== $default ) ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/** A stored skeleton as the detector reads it: no ⟦n⟧ tokens, no markup. */
	private static function plain( string $skeleton ): string {
		return trim( wp_strip_all_tags( (string) preg_replace( '/⟦\d+⟧/u', ' ', $skeleton ) ) );
	}
}
