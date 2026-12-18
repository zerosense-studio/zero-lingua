<?php
/**
 * The `zero-lingua-switcher` Elementor widget: extends `\Elementor\Widget_Base`, loaded lazily by
 * `Elementor\SwitcherWidget::registerWidget()` on `elementor/widgets/register`.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Elementor\Widgets;

use Elementor\Controls_Manager;
use Elementor\Widget_Base;
use ZeroLingua\Admin\SettingsTabs;
use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Elementor\Documents;
use ZeroLingua\Elementor\SwitcherWidget;
use ZeroLingua\Frontend\Switcher;

class LanguageSwitcher extends Widget_Base {

	public function get_name(): string {
		return SwitcherWidget::NAME;
	}

	public function get_title(): string {
		return esc_html__( 'Language switcher', 'zero-lingua' );
	}

	public function get_icon(): string {
		return 'eicon-globe';
	}

	/** @return array<int,string> */
	public function get_categories(): array {
		return array( 'general' );
	}

	/** @return array<int,string> */
	public function get_keywords(): array {
		return array( 'language', 'switcher', 'translation', 'zero lingua', 'idioma' );
	}

	/** Never cache switcher output in `_elementor_element_cache`: links depend on page & language. */
	protected function is_dynamic_content(): bool {
		return true;
	}

	protected function register_controls(): void {
		$this->start_controls_section(
			'section_content',
			array(
				'label' => esc_html__( 'Content', 'zero-lingua' ),
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'zl_info',
			array(
				'type'            => Controls_Manager::RAW_HTML,
				'raw'             => SwitcherWidget::infoHtml(),
				'content_classes' => 'elementor-descriptor',
			)
		);

		$this->end_controls_section();
	}

	protected function render(): void {
		$in_editor = Documents::isEditorOrPreview();
		if ( $in_editor ) {
			Switcher::enqueueStyles( ...Switcher::STYLES );
		}

		$switcher = SwitcherWidget::switcher();
		if ( null === $switcher ) {
			$this->placeholder( esc_html__( 'Zerø Lingua is not running.', 'zero-lingua' ), $in_editor );
			return;
		}

		$settings = (array) $this->get_settings_for_display();
		$opts     = SiteOptions::switcherConfigured() ? array() : SwitcherWidget::optionsFrom( $settings );
		$html     = $switcher->render( $opts, (int) get_the_ID() );

		if ( SwitcherWidget::offersNothing( $html ) ) {
			$sw = SiteOptions::switcher();
			if ( SiteOptions::switcherConfigured() && 'float' === $sw['position'] && empty( $sw['floatMobile'] ) ) {
				$this->placeholder( esc_html__( 'Your floating language switcher is active, so this placement stays hidden.', 'zero-lingua' ), $in_editor );
				return;
			}
			/* translators: %s: where a language is added, such as «Open console → settings → languages» */
			$this->placeholder( esc_html( sprintf( __( 'Publish another language in %s to show the switcher here.', 'zero-lingua' ), SettingsTabs::path( 'languages' ) ) ), $in_editor );
			return;
		}

		// $html is Switcher::render()'s own escaped markup.
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/** A notice in Elementor's editor only; nothing at all on the served page. */
	private function placeholder( string $message, bool $in_editor ): void {
		if ( ! $in_editor ) {
			return;
		}
		echo '<div class="elementor-alert elementor-alert-info">' . esc_html( $message ) . '</div>';
	}
}
