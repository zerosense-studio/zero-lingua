<?php
/**
 * The language switcher as a Bricks element: the switcher's third placement, beside the block and the
 * shortcode, all option-mappers over Frontend\Switcher::render(), so no placement can disagree.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Bricks;

use ZeroLingua\Frontend\Switcher;
use ZeroLingua\Frontend\SwitcherBlock;

final class SwitcherElement {

	/** Bricks' element name — the `data-element-name` in the palette, `brxe-<name>` on the canvas. */
	public const NAME = 'zero-lingua-switcher';

	/** The element class, as a string: it must NOT be autoloaded before \Bricks\Element exists. */
	public const ELEMENT_CLASS = '\ZeroLingua\Bricks\Elements\LanguageSwitcher';

	/** The renderer the element reads — published by registerElement(). */
	private static ?Switcher $published = null;

	public function __construct( private readonly Switcher $switcher ) {}

	public function register(): void {
		// THE FLOOR (Bricks\Documents::MIN_VERSION), asked here as well as in
		// registerElement(): under it no element of ours joins Bricks' palette.
		if ( ! Documents::active() ) {
			return;
		}
		// After Bricks' own init_elements() (init 10) and before its load_elements()
		// (`wp`), which is when the palette and the frontend read the registry.
		add_action( 'init', array( $this, 'registerElement' ), 11 );
	}

	public function registerElement(): void {
		Documents::probeIfChanged(); // the first use of a probed symbol: probed first, whatever the order at init 11
		if ( ! Documents::active() || Documents::off( 'bricks-switcher' ) || ! class_exists( '\Bricks\Elements' ) || ! class_exists( '\Bricks\Element' ) ) {
			return;
		}
		self::$published = $this->switcher;
		\Bricks\Elements::register_element( ZERO_LINGUA_DIR . 'src/Bricks/Elements/LanguageSwitcher.php', self::NAME, self::ELEMENT_CLASS );
	}

	/** The published renderer, or null when no registrar ran (no Bricks, or dormant). */
	public static function switcher(): ?Switcher {
		return self::$published;
	}

	/**
	 * Legacy Bricks settings → switcher option overrides. Empty for new placements so Settings →
	 * language switcher applies; saved legacy keys still pass through. Pure, unit-tested.
	 *
	 * @param array<string,mixed> $settings the element's settings as Bricks stores them
	 * @return array{style?:string,show_flags?:bool,show_names?:bool,hide_active?:bool}
	 */
	public static function optionsFrom( array $settings ): array {
		$opts = array();
		if ( isset( $settings['design'] ) && is_scalar( $settings['design'] ) && '' !== trim( (string) $settings['design'] ) ) {
			$opts['style'] = Switcher::styleFor( (string) $settings['design'] );
		}
		if ( ! empty( $settings['hideFlags'] ) ) {
			$opts['show_flags'] = false;
		}
		if ( ! empty( $settings['hideNames'] ) ) {
			$opts['show_names'] = false;
		}
		if ( ! empty( $settings['hideActive'] ) ) {
			$opts['hide_active'] = true;
		}
		return $opts;
	}

	/**
	 * The element's single inspector notice: placements only say where, never how. Pure, unit-tested
	 * (Elements/LanguageSwitcher.php cannot load without Bricks).
	 *
	 * @return array{tab:string,type:string,content:string}
	 */
	public static function infoControl(): array {
		return array(
			'tab'     => 'content',
			'type'    => 'info',
			'content' => SwitcherBlock::placementNote( true ),
		);
	}

	/**
	 * Whether a rendered switcher offers nothing at all (one published language, or the only one hidden
	 * as current): the builder then gets a placeholder and the visitor nothing. Asked of the LINKS, not
	 * the list items: the toggle design has no `<li>`.
	 */
	public static function offersNothing( string $html ): bool {
		return ! str_contains( $html, '<a ' );
	}
}
