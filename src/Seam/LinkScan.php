<?php
/**
 * The page's links, read once: the seam's tokenizer walk hands the served-link pass (Frontend\ServedLinks) the
 * `<a>`/`<area>` tags it wants, so the link pass need not walk the document again (L19152).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

final class LinkScan {

	/** The link pass's reading of one tag: the href it would re-point, or null. */
	private ?\Closure $read = null;

	/** The document the walk was over, once it finished; null until then. */
	private ?string $html = null;

	/**
	 * [ href, tag start, tag length ] of each tag the reading kept, in document order.
	 *
	 * @var array<int,array{0:string,1:int,2:int}>
	 */
	private array $found = array();

	/** A tag the reading kept but whose place could not be taken: the walk is unusable. */
	private bool $lost = false;

	/**
	 * The link pass will read this page: note how it reads a tag.
	 *
	 * @param \Closure(\WP_HTML_Tag_Processor):?string $read
	 */
	public function want( \Closure $read ): void {
		$this->read = $read;
	}

	/**
	 * What the walk calls on every opening `<a>` / `<area>` — or null when nobody
	 * wants the links, so a source render walks exactly as before.
	 *
	 * @return (\Closure(Tokens):void)|null
	 */
	public function visitor(): ?\Closure {
		if ( null === $this->read ) {
			return null;
		}
		$this->html  = null;
		$this->found = array();
		$this->lost  = false;
		$read        = $this->read;
		return function ( Tokens $tag ) use ( $read ): void {
			$href = $read( $tag );
			if ( null === $href ) {
				return;
			}
			[ $start, $length ] = $tag->span();
			if ( $start < 0 ) {
				$this->lost = true;
				return;
			}
			$this->found[] = array( $href, $start, $length );
		};
	}

	/** The walk the visitor was handed to has read $html to its end. */
	public function walked( string $html ): void {
		if ( null !== $this->read && ! $this->lost ) {
			$this->html = $html;
		}
	}

	/**
	 * Carries the walk over to the page the seam sends, each link shifted by the splice's edits
	 * (HtmlSeam::splice()).
	 *
	 * @param list<array{0:int,1:int,2:string,3:bool}> $edits
	 */
	public function spliced( string $from, string $to, array $edits ): void {
		if ( null === $this->html || $from !== $this->html || array() === $edits ) {
			return;
		}
		usort( $edits, static fn( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );
		$end  = 0;
		$grow = 0;
		foreach ( $edits as [ $start, $length, $bytes ] ) {
			if ( $start < $end ) {
				return;
			}
			$end   = $start + $length;
			$grow += strlen( $bytes ) - $length;
		}
		if ( strlen( $from ) + $grow !== strlen( $to ) ) {
			return;
		}
		// The cheap questions first — does an edit touch a link, is each tag where it moves
		// to — so a page whose translated paragraphs hold links gives up before reading any.
		$found = array();
		$next  = 0;
		$shift = 0;
		$count = count( $edits );
		foreach ( $this->found as [ $href, $start, $length ] ) {
			while ( $next < $count && $edits[ $next ][0] + $edits[ $next ][1] <= $start ) {
				$shift += strlen( $edits[ $next ][2] ) - $edits[ $next ][1];
				++$next;
			}
			if ( $next < $count && $edits[ $next ][0] < $start + $length ) {
				return;
			}
			if ( substr( $to, $start + $shift, $length ) !== substr( $from, $start, $length ) ) {
				return;
			}
			$found[] = array( $href, $start + $shift, $length );
		}
		foreach ( $edits as [ $start, $length, $bytes, $in_tag ] ) {
			$inert = $in_tag
				? false === strpbrk( $bytes, '"\'<>' )
				: self::inert( $bytes ) && self::inert( substr( $from, $start, $length ) );
			if ( ! $inert ) {
				return;
			}
		}
		$this->html  = $to;
		$this->found = $found;
	}

	/**
	 * Bytes the tokenizer reads to their end on their own, bringing no link: every tag,
	 * comment and raw-text element they open closes inside them, and none is an `<a>` or
	 * an `<area>`.
	 */
	private static function inert( string $bytes ): bool {
		if ( false === strpos( $bytes, '<' ) ) {
			return true;
		}
		$tokens = new \WP_HTML_Tag_Processor( $bytes );
		while ( $tokens->next_token() ) {
			if ( '#tag' === $tokens->get_token_type() && ! $tokens->is_tag_closer() && in_array( $tokens->get_tag(), array( 'A', 'AREA' ), true ) ) {
				return false;
			}
		}
		return ! $tokens->paused_at_incomplete_token();
	}

	/**
	 * The links found in exactly this document, or null: nothing walked it, or what
	 * was walked is not these bytes.
	 *
	 * @return array<int,array{0:string,1:int,2:int}>|null
	 */
	public function linksFor( string $html ): ?array {
		return null !== $this->html && $html === $this->html ? $this->found : null;
	}

	/**
	 * The walk's links for the HTML seam's memo (Seam\PassMemo) to keep with a pass that
	 * had nothing to do — or null when the link pass did not ask, or the walk is unusable.
	 *
	 * @return array<int,array{0:string,1:int,2:int}>|null
	 */
	public function taken( string $html ): ?array {
		return null !== $this->read ? $this->linksFor( $html ) : null;
	}

	/**
	 * A MEMOIZED WALK: the HTML seam skipped a pass it had remembered for exactly these bytes, and hands over the
	 * links that walk found.
	 *
	 * @param array<int,array{0:string,1:int,2:int}> $found
	 */
	public function recall( string $html, array $found ): void {
		if ( null === $this->read ) {
			return;
		}
		$this->html  = $html;
		$this->found = $found;
		$this->lost  = false;
	}
}
