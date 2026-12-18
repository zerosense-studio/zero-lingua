<?php
/**
 * Single source of truth for the Zerø Lingua mark (the Ø seal), in PHP and, via forJs(), in JS.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua;

final class Brand {

	/** SVG viewBox the mark is drawn in. */
	public const VIEWBOX = '0 0 24 24';

	/**
	 * The mark's inner shapes: two overlapping rounded language frames via even-odd
	 * paths painted with $fill. Use 'currentColor' for inline/Etch (inherits text /
	 * theme colour) or a literal colour for contexts with no colour cascade.
	 */
	public static function body( string $fill = 'currentColor' ): string {
		return '<path fill-rule="evenodd" fill="' . $fill . '" d="M6 4h6.2a2.4 2.4 0 0 1 2.4 2.4v6.2a2.4 2.4 0 0 1-2.4 2.4H6a2.4 2.4 0 0 1-2.4-2.4V6.4A2.4 2.4 0 0 1 6 4zm.7 2.3a.8.8 0 0 0-.8.8v4.8a.8.8 0 0 0 .8.8h4.8a.8.8 0 0 0 .8-.8V7.1a.8.8 0 0 0-.8-.8z"/>'
			// Second language frame offset down-right, written as pure path arcs so
			// neither svg-painter.js nor #wpadminbar * { width: auto } can distort it.
			. '<path fill-rule="evenodd" fill="' . $fill . '" d="M11.8 9H18a2.4 2.4 0 0 1 2.4 2.4v6.2A2.4 2.4 0 0 1 18 20h-6.2a2.4 2.4 0 0 1-2.4-2.4v-6.2A2.4 2.4 0 0 1 11.8 9zm.7 2.3a.8.8 0 0 0-.8.8v4.8a.8.8 0 0 0 .8.8h4.8a.8.8 0 0 0 .8-.8v-4.8a.8.8 0 0 0-.8-.8z"/>';
	}

	/** Standalone <svg> markup. $attrs is appended raw to the root element (e.g. 'width="16" height="16" style="vertical-align:text-bottom;"'). */
	public static function svg( string $fill = 'currentColor', string $attrs = '' ): string {
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="' . self::VIEWBOX . '"'
			. ( '' !== $attrs ? ' ' . $attrs : '' ) . '>' . self::body( $fill ) . '</svg>';
	}

	/**
	 * A label with the mark in front, for a surface inside someone else's screen (a wp-admin column)
	 * that has to say whose it is. The mark is `aria-hidden`: the word carries the meaning.
	 */
	public static function markedLabel( string $text ): string {
		return '<span class="zl-colhead">'
			. self::svg( 'currentColor', 'width="13" height="13" aria-hidden="true" focusable="false"' )
			. '<span>' . $text . '</span></span>';
	}

	/** The mark and the name that OPEN a notice, with the colon that makes the sentence after them the plugin's own. */
	public static function noticeLabel(): string {
		return self::markedLabel( esc_html__( 'Zerø Lingua', 'zero-lingua' ) ) . ':';
	}

	/**
	 * data:image/svg+xml URI for add_menu_page(). The baked grey is only a
	 * fallback — WP's svg-painter recolors it to the admin scheme at runtime.
	 */
	public static function dataUri(): string {
		return 'data:image/svg+xml;base64,' . base64_encode( self::svg( '#a7aaad' ) );
	}

	/**
	 * Iconify inline-icon object for JS consumers (Etch toolbar + launcher). Etch's settingsBar `icon` accepts this shape directly.
	 *
	 * @return array{body: string, viewBox: string, left: int, top: int, width: int, height: int}
	 */
	public static function forJs(): array {
		return array(
			'body'    => self::body( 'currentColor' ),
			'viewBox' => self::VIEWBOX,
			'left'    => 0,
			'top'     => 0,
			'width'   => 24,
			'height'  => 24,
		);
	}
}
