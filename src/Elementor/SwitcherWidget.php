<?php
/**
 * The language switcher as a native Elementor widget: placements only say where; design lives in Settings →
 * language switcher while legacy saved overrides still pass through.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Elementor;

use ZeroLingua\Builders\Probe;
use ZeroLingua\Frontend\Switcher;
use ZeroLingua\Frontend\SwitcherBlock;

final class SwitcherWidget {

	/** Elementor widget name (`elementor-widget-zero-lingua-switcher`). */
	public const NAME = 'zero-lingua-switcher';

	/** The widget class, loaded lazily inside registerWidget() once `\Elementor\Widget_Base` exists. */
	public const WIDGET_CLASS = '\ZeroLingua\Elementor\Widgets\LanguageSwitcher';

	/** The renderer the widget reads — published by registerWidget(). */
	private static ?Switcher $published = null;

	public function __construct( private readonly Switcher $switcher ) {}

	public function register(): void {
		if ( ! Documents::active() ) {
			return;
		}
		add_action( 'elementor/widgets/register', array( $this, 'registerWidget' ) );
	}

	/**
	 * `elementor/widgets/register`: register the Language Switcher widget when Elementor and the probe allow it.
	 *
	 * @param mixed $widgets_manager Elementor\Widgets_Manager instance.
	 */
	public function registerWidget( $widgets_manager ): void {
		Probe::probeIfChanged();
		if (
			! Documents::active()
			|| Probe::off( 'elementor-switcher' )
			|| ! is_object( $widgets_manager )
			|| ! method_exists( $widgets_manager, 'register' )
			|| ! class_exists( '\Elementor\Widget_Base' )
		) {
			return;
		}
		self::$published = $this->switcher;
		$widgets_manager->register( new Widgets\LanguageSwitcher() );
	}

	/** The published renderer, or null when no registrar ran (no Elementor, paused, or dormant). */
	public static function switcher(): ?Switcher {
		return self::$published;
	}

	/**
	 * Legacy Elementor widget settings → switcher option overrides. Empty for new placements so
	 * Settings → language switcher applies; saved legacy keys still pass through. Pure, unit-tested.
	 *
	 * @param array<string,mixed> $settings Widget settings as Elementor stores them.
	 * @return array{style?:string,show_flags?:bool,show_names?:bool,hide_active?:bool}
	 */
	public static function optionsFrom( array $settings ): array {
		$opts = array();
		if ( isset( $settings['design'] ) && is_scalar( $settings['design'] ) && '' !== trim( (string) $settings['design'] ) ) {
			$opts['style'] = Switcher::styleFor( (string) $settings['design'] );
		}
		if ( self::isOn( $settings['hide_flags'] ?? '' ) ) {
			$opts['show_flags'] = false;
		}
		if ( self::isOn( $settings['hide_names'] ?? '' ) ) {
			$opts['show_names'] = false;
		}
		if ( self::isOn( $settings['hide_active'] ?? '' ) ) {
			$opts['hide_active'] = true;
		}
		return $opts;
	}

	/** Single inspector notice shared with the block and Bricks placements. Pure, unit-tested. */
	public static function infoHtml(): string {
		return SwitcherBlock::placementNote( true );
	}

	/** Whether a rendered switcher offers no language link (placeholder in editor, nothing on front). */
	public static function offersNothing( string $html ): bool {
		return ! str_contains( $html, '<a ' );
	}

	/** @param mixed $value */
	private static function isOn( $value ): bool {
		return true === $value || 'yes' === $value || '1' === $value || 1 === $value;
	}
}
