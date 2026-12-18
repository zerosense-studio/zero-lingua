<?php
/**
 * The zero-lingua-switcher Bricks element: Bricks' side of Bricks\SwitcherElement. It extends \Bricks\Element,
 * so it is loaded ONLY by Elements::register_element() at init 11 (never autoloaded earlier).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Bricks\Elements;

use ZeroLingua\Admin\SettingsTabs;
use ZeroLingua\Bricks\SwitcherElement;
use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Frontend\Switcher;

// phpcs:disable WordPress.NamingConventions.ValidVariableName -- Bricks' base class names its properties.
class LanguageSwitcher extends \Bricks\Element {

	public $category = 'general';
	public $name     = SwitcherElement::NAME;
	// Bricks' palette draws an icon CLASS (Themify / Ionicons / FontAwesome);
	// the Ø seal cannot go here — Brand.php is for surfaces that take markup.
	public $icon = 'ti-world';

	public function get_label() {
		return esc_html__( 'Language switcher', 'zero-lingua' );
	}

	public function get_description() {
		return 'Zerø Lingua';
	}

	public function get_keywords() {
		return array( 'language', 'switcher', 'translation', 'zero lingua', 'idioma' );
	}

	/** @return void */
	public function set_controls() {
		// Placements only say where; design, labels, position and languages live in Settings.
		$this->controls['zlInfo'] = SwitcherElement::infoControl();
	}

	/**
	 * The switcher's stylesheet, in the BUILDER only (a served page gets the design's sheet from the
	 * renderer). The builder enqueues before any render and the design can change without a reload,
	 * so there it is every design.
	 *
	 * @return void
	 */
	public function enqueue_scripts() {
		if ( ! $this->is_frontend ) {
			Switcher::enqueueStyles( ...Switcher::STYLES );
		}
	}

	/** @return void */
	public function render() {
		$switcher = SwitcherElement::switcher();
		if ( null === $switcher ) {
			// Registered without a renderer cannot happen (the registrar publishes
			// before it registers); a null here is the builder outliving a boot.
			$this->placeholder( esc_html__( 'Zerø Lingua is not running.', 'zero-lingua' ) );
			return;
		}

		// $this->post_id is the page on screen as far as Bricks knows: the post a
		// frontend render is in, or the postId a builder re-render was asked for.
		// The renderer ignores it wherever WordPress knows better (is_singular()).
		$opts = SiteOptions::switcherConfigured() ? array() : SwitcherElement::optionsFrom( (array) $this->settings );
		$html = $switcher->render( $opts, (int) $this->post_id );

		if ( SwitcherElement::offersNothing( $html ) ) {
			$sw = SiteOptions::switcher();
			if ( SiteOptions::switcherConfigured() && 'float' === $sw['position'] && empty( $sw['floatMobile'] ) ) {
				$this->placeholder( esc_html__( 'Your floating language switcher is active, so this placement stays hidden.', 'zero-lingua' ) );
				return;
			}
			/* translators: %s: where a language is added, such as «Open console → settings → languages» */
			$this->placeholder( esc_html( sprintf( __( 'Publish another language in %s to show the switcher here.', 'zero-lingua' ), SettingsTabs::path( 'languages' ) ) ) );
			return;
		}

		// $html is the renderer's own escaped markup (the same string the shortcode
		// and the block print); the root attributes are Bricks' escaped output.
		echo "<div {$this->render_attributes( '_root' )}>{$html}</div>"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/** A notice in the builder; nothing at all on the served page. */
	private function placeholder( string $title ): void {
		if ( $this->is_frontend ) {
			return;
		}
		$this->render_element_placeholder(
			array(
				'icon-class' => $this->icon,
				'title'      => $title,
			)
		);
	}
}
