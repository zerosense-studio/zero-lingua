<?php
/**
 * The native tokenizer plus the token's offset in the original bytes, so the seam can splice instead of
 * re-serializing.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

/**
 * @phpstan-ignore-next-line class.extendsFinalByPhpDoc
 */
final class Tokens extends \WP_HTML_Tag_Processor {

	/** See the class docblock: one bookmark is live at a time; a refusal would drop a segment. */
	const MAX_BOOKMARKS = PHP_INT_MAX;

	/**
	 * The bookmark name, reused and released at once. A hyphen on purpose:
	 * tests/drift-check.php reads `zl_` literals as rows declared in Core\Persisted.
	 */
	private const AT = 'zl-seam';

	/**
	 * Where the current token sits in the ORIGINAL bytes.
	 *
	 * @return array{0:int,1:int} [start, length]; [-1, 0] when the processor is not
	 *                            paused on a concrete token (complete / incomplete
	 *                            input), which callers read as «no position, skip».
	 */
	public function span(): array {
		if ( self::STATE_COMPLETE === $this->parser_state || self::STATE_INCOMPLETE_INPUT === $this->parser_state ) {
			return array( -1, 0 );
		}
		if ( ! $this->set_bookmark( self::AT ) ) {
			return array( -1, 0 );
		}
		$at = $this->bookmarks[ self::AT ];
		return array( (int) $at->start, (int) $at->length );
	}
}
