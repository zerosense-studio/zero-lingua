<?php
/**
 * The zero-lingua/switcher block: the switcher's placement for block themes, rendered by the same
 * Switcher::render() as the shortcode, so they never disagree.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Admin\SettingsTabs;
use ZeroLingua\Brand;
use ZeroLingua\Core\SiteOptions;

final class SwitcherBlock {

	public function __construct( private readonly Switcher $switcher ) {}

	public function register( bool $front = false ): void {
		add_action( 'init', array( $this, $front ? 'registerFrontBlock' : 'registerBlock' ) );
	}

	/** Anonymous front-end read: register the block for SSR without loading editor-only brand/admin settings classes. */
	public function registerFrontBlock(): void {
		register_block_type(
			ZERO_LINGUA_DIR . 'assets/blocks/switcher',
			array( 'render_callback' => array( $this, 'render' ) )
		);
		add_action( 'enqueue_block_editor_assets', array( $this, 'localizeEditorScript' ) );
	}

	public function registerBlock(): void {
		register_block_type(
			ZERO_LINGUA_DIR . 'assets/blocks/switcher',
			array( 'render_callback' => array( $this, 'render' ) )
		);
		$this->localizeEditorScript();
	}

	public function localizeEditorScript(): void {
		// The Ø seal, Settings link and shared inspector notice on the block's editorScript handle.
		wp_localize_script(
			'zero-lingua-switcher-editor-script',
			'ZL_SWITCHER_BRAND',
			Brand::forJs() + array(
				'settingsUrl'        => SettingsTabs::url( 'switcher' ),
				'placementNote'      => self::placementNote(),
				'switcherConfigured' => SiteOptions::switcherConfigured(),
			)
		);
		// Core registered the editor script with our domain but no path, so its translations would be
		// looked for only in wp-content/languages/plugins/, where ours never land (not on wordpress.org).
		// Pointed at languages/ (bin/i18n.sh); read only when the editor prints the script.
		wp_set_script_translations( 'zero-lingua-switcher-editor-script', 'zero-lingua', ZERO_LINGUA_DIR . 'languages' );
	}

	/**
	 * Shared inspector notice for every placement (block, Bricks, Elementor): placements only say
	 * where; shape, labels, position and appearance live in Settings → language switcher.
	 */
	public static function placementNote( bool $linked = false ): string {
		$switcher  = $linked
			? self::settingsLink( SettingsTabs::url( 'switcher' ), SettingsTabs::path( 'switcher' ) )
			: SettingsTabs::path( 'switcher' );
		$languages = $linked
			? self::settingsLink( SettingsTabs::url( 'languages' ), SettingsTabs::path( 'languages' ) )
			: SettingsTabs::path( 'languages' );
		/* translators: 1: switcher settings path or link, 2: languages settings path or link */
		$template = __( 'Shape, labels, position and appearance are configured once in %1$s. Which languages are published, their order and their flags are set in %2$s.', 'zero-lingua' );
		return sprintf( $linked ? esc_html( $template ) : $template, $switcher, $languages );
	}

	private static function settingsLink( string $url, string $path ): string {
		return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $path ) . '</a>';
	}

	/**
	 * @param array<string,mixed> $attributes
	 */
	public function render( array $attributes ): string {
		$opts = SiteOptions::switcherConfigured() ? array() : self::optionsFrom( $attributes );
		return $this->switcher->render( $opts );
	}

	/**
	 * Legacy block attributes → switcher option overrides. Empty for new placements (no defaults in
	 * block.json) so Settings → language switcher applies; saved legacy attributes still pass through.
	 *
	 * @param array<string,mixed> $attributes
	 * @return array{style?:string,show_flags?:bool,show_names?:bool,hide_active?:bool}
	 */
	public static function optionsFrom( array $attributes ): array {
		$opts = array();
		if ( isset( $attributes['design'] ) && is_scalar( $attributes['design'] ) && '' !== trim( (string) $attributes['design'] ) ) {
			$opts['style'] = Switcher::styleFor( (string) $attributes['design'] );
		}
		if ( isset( $attributes['showFlags'] ) ) {
			$opts['show_flags'] = (bool) $attributes['showFlags'];
		}
		if ( isset( $attributes['showNames'] ) ) {
			$opts['show_names'] = (bool) $attributes['showNames'];
		}
		if ( isset( $attributes['hideActive'] ) ) {
			$opts['hide_active'] = (bool) $attributes['hideActive'];
		}
		return $opts;
	}
}
