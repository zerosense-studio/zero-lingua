<?php
/**
 * Localises a figure the TEMPLATE formatted (Etch `numberFormat`), which `Translate\Numbers`
 * cannot see upstream: reads the finished `etch/text` value on `etch_process_shortcodes` and
 * hands it to Numbers unchanged — same rule, traps and `zero_lingua_localize_numbers` veto.
 * Only `etch/text` (attributes are data). Only a whole-value figure, so a changed return never
 * meets a shortcode (the filter skips do_shortcode() when the value changes). Nothing stored.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Lang\Context;
use ZeroLingua\Translate\Numbers;

final class TemplateNumbers {

	/** The one block whose value is text a person reads. See the class docblock. */
	private const TEXT_BLOCK = 'etch/text';

	public function __construct(
		private readonly Context $context,
		private readonly Numbers $numbers
	) {}

	public function register(): void {
		add_filter( 'etch_process_shortcodes', array( $this, 'localize' ), 10, 2 );
	}

	/**
	 * @param string|mixed $html       The block's resolved text.
	 * @param string|mixed $block_name The block Etch is processing.
	 * @return string|mixed
	 */
	public function localize( $html, $block_name = '' ) {
		if ( ! is_string( $html ) || self::TEXT_BLOCK !== $block_name ) {
			return $html;
		}
		// The same gate every serving surface reads: not the admin, not the source
		// language, not REST, not a builder document — «is this request rendering a
		// translation». A switched language counts, so a PDF composed by hand gets
		// its figures right too.
		if ( ! $this->context->translating() ) {
			return $html;
		}
		// Numbers matches the WHOLE value, so the padding a template may have left
		// around it is set aside and put back byte for byte.
		$figure = trim( $html );
		if ( '' === $figure ) {
			return $html;
		}
		// A FIGURE WE ALREADY WROTE IS NOT OURS TO WRITE AGAIN. This seam cannot tell a
		// figure the TEMPLATE formatted from one the field seam or the block's own text
		// already converted; reading the second kind again runs the rule backwards
		// (`10.000+` out, `10,000+` back). The template composes around it (`{hours} h`
		// arrives as `3,074 h`), which is why Numbers remembers the FIGURE, not the string.
		if ( $this->numbers->wrote( $figure ) ) {
			return $html;
		}
		$localized = $this->numbers->localize( $figure, $this->context->code() );
		if ( null === $localized ) {
			return $html;
		}
		$lead = substr( $html, 0, strlen( $html ) - strlen( ltrim( $html ) ) );
		$tail = substr( $html, strlen( rtrim( $html ) ) );
		return $lead . $localized . $tail;
	}
}
