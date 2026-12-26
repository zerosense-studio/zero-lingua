<?php
/**
 * The texts a page's scripts write, in the page's language: the dictionary inside the page and the observer that
 * applies it (assets/live-texts.js), ahead of any other script. No request, and nothing on a site that chose no text.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Live;

use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Lang\Context;
use ZeroLingua\Seam\HtmlSeam;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\TranslationMemory;

final class PageTexts {

	public const SCRIPT = 'assets/live-texts.js';

	/** On an editor's page: what its calls bring, kept for the bar's «hidden». */
	private const HEARD = 'assets/live-heard.js';

	/** What the optimizers that delay or move scripts read: late, the original would be seen first. */
	private const FIRST = array( 'data-cfasync' => 'false', 'data-no-optimize' => '1', 'data-no-defer' => '1', 'data-no-minify' => '1', 'data-noptimize' => '1', 'nowprocket' => true );

	public function __construct( private readonly Context $context, private readonly TranslationMemory $tm ) {}

	public function register(): void {
		add_action( 'wp_head', array( $this, 'print' ), 0 );
	}

	public static function hear( Context $context, Authz $authz ): void {
		$code = $context->translating() && Authz::barEnabled() && $authz->canApproveOwnerless() ? (string) file_get_contents( ZERO_LINGUA_DIR . self::HEARD ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of the plugin's own.
		if ( '' !== $code ) {
			wp_print_inline_script_tag( $code, array( 'id' => 'zl-js-heard' ) + self::FIRST );
		}
	}

	/** An answer this plugin has served already says so: the bar offers nothing of it. */
	public static function mark(): void {
		if ( ! headers_sent() ) {
			header( 'X-Zero-Lingua: served' );
		}
	}

	public function print(): void {
		$texts = $this->context->translating() && SiteOptions::liveTexts() && HtmlSeam::wanted() ? LiveTexts::stored()['texts'] : array();
		// What this page keeps in the original: the browser would translate it there.
		$texts = array_filter( $texts, fn( $hash ): bool => ! $this->tm->reader()->keptInOriginal( null, (string) $hash ), ARRAY_FILTER_USE_KEY );
		$pairs = array() === $texts ? array() : LiveTexts::dictionary( $this->tm, $texts, $this->context->code() );
		$code  = array() === $pairs ? '' : (string) file_get_contents( ZERO_LINGUA_DIR . self::SCRIPT ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of the plugin's own.
		if ( '' === $code ) {
			return;
		}
		wp_print_inline_script_tag( LiveTexts::encode( $pairs ), array( 'type' => 'application/json', 'id' => 'zl-js-texts' ) + self::FIRST );
		wp_print_inline_script_tag( $code, array( 'id' => 'zl-js-texts-run' ) + self::FIRST );
	}
}
