<?php
/**
 * A failure translating one piece of a page is that piece in the source language.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Render;

/**
 * A failure translating one piece serves that piece in the source language, never a 500
 * (L20964): the render's structural filters (blocks, titles, menus, terms, Bricks settings and
 * filter labels) run where nothing catches, so each catches and returns its input, as
 * Seam\HtmlSeam::filter() does for the document (L17349). One log line per request.
 */
final class SourceOnFailure {

	/** Logged already on this request (one line per request). */
	private static bool $logged = false;

	/**
	 * Say, once per request, that translating $piece failed and was served as source.
	 *
	 * @param string     $piece What was being translated: «block», «title», «menu», «term»,
	 *                          «Bricks element», «Bricks filter label», «Bricks field value», «Bricks excerpt».
	 * @param \Throwable $e     What it threw.
	 */
	public static function log( string $piece, \Throwable $e ): void {
		if ( self::$logged ) {
			return;
		}
		self::$logged = true;
		error_log( sprintf( '[ZeroLingua] Translating a %s failed on this render and served it in the source language: %s: %s at %s:%d', $piece, get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a piece served as source is a defect somebody has to see.
	}

	/** A new request starts without a line written (the unit suite's RequestMemosExtension). */
	public static function forget(): void {
		self::$logged = false;
	}
}
