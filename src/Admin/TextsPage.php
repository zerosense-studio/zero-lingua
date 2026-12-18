<?php
/**
 * Zerø Lingua → Theme & plugin texts: the editor of what themes, plugins and WordPress itself say, per
 * language.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Brand;

final class TextsPage {

	public const SLUG = 'zero-lingua-texts';

	private string $hook = '';

	public function register(): void {
		// After SettingsPage's own admin_menu callback, which adds the parent.
		add_action( 'admin_menu', array( $this, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function menu(): void {
		$hook       = add_submenu_page(
			'zero-lingua',
			__( 'Theme & plugin texts', 'zero-lingua' ),
			__( 'Theme & plugin texts', 'zero-lingua' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
		$this->hook = is_string( $hook ) ? $hook : '';
	}

	public function enqueue( string $hook ): void {
		if ( '' === $this->hook || $hook !== $this->hook ) {
			return;
		}
		$ver = static fn( string $file ): string => (string) ( @filemtime( ZERO_LINGUA_DIR . $file ) ?: ZERO_LINGUA_VERSION ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		wp_enqueue_style( 'zl-tokens', ZERO_LINGUA_URL . 'assets/zl-tokens.css', array(), $ver( 'assets/zl-tokens.css' ) );
		wp_enqueue_style( 'zl-texts', ZERO_LINGUA_URL . 'assets/texts-admin.css', array( 'zl-tokens' ), $ver( 'assets/texts-admin.css' ) );
		wp_enqueue_script( 'zl-texts', ZERO_LINGUA_URL . 'assets/texts-admin.js', array( 'wp-api-fetch' ), $ver( 'assets/texts-admin.js' ), true );
		wp_localize_script(
			'zl-texts',
			'zlTexts',
			array(
				'i18n' => array(
					'domain'       => __( 'Theme or plugin', 'zero-lingua' ),
					'language'     => __( 'Language', 'zero-lingua' ),
					'search'       => __( 'Search texts', 'zero-lingua' ),
					'all'          => __( 'All', 'zero-lingua' ),
					'untranslated' => __( 'To translate', 'zero-lingua' ),
					'corrected'    => __( 'Corrected', 'zero-lingua' ),
					'draft'        => __( 'To approve', 'zero-lingua' ),
					'pack'         => __( 'From the language pack', 'zero-lingua' ),
					'original'     => __( 'Original', 'zero-lingua' ),
					'translation'  => __( 'Translation', 'zero-lingua' ),
					'context'      => __( 'Context', 'zero-lingua' ),
					'plural'       => __( 'Plural', 'zero-lingua' ),
					/* translators: number of a plural form */
					'form'         => __( 'Form %d', 'zero-lingua' ),
					'save'             => __( 'Save', 'zero-lingua' ),
					'saveDraft'        => __( 'Save as draft', 'zero-lingua' ),
					'cancel'           => __( 'Cancel', 'zero-lingua' ),
					'clickToTranslate' => __( 'Click to translate', 'zero-lingua' ),
					'approve'      => __( 'Approve', 'zero-lingua' ),
					'restore'      => __( 'Back to the pack', 'zero-lingua' ),
					'remove'       => __( 'Remove correction', 'zero-lingua' ),
					'scan'         => __( 'Scan the code', 'zero-lingua' ),
					'rescan'       => __( 'Scan again', 'zero-lingua' ),
					/* translators: 1: files scanned, 2: files in total */
					'scanning'     => __( 'Scanning… %1$d of %2$d files', 'zero-lingua' ),
					/* translators: 1: number of texts, 2: the plugin's or theme's version */
					'scanned'      => __( '%1$d texts found in the code (version %2$s).', 'zero-lingua' ),
					'notScanned'   => __( 'Only the texts of the language pack and your corrections are listed. Scan the code to list every text.', 'zero-lingua' ),
					'noPack'       => __( 'There is no language pack for this language.', 'zero-lingua' ),
					'ai'           => __( 'Translate untranslated with AI', 'zero-lingua' ),
					/* translators: number of texts */
					'aiQueued'     => __( '%d texts queued for the AI.', 'zero-lingua' ),
					'aiDone'       => __( 'The AI finished. Refresh to see its translations.', 'zero-lingua' ),
					'export'       => __( 'Export .po', 'zero-lingua' ),
					'import'       => __( 'Import .po', 'zero-lingua' ),
					/* translators: 1: texts written, 2: texts unchanged, 3: texts skipped */
					'imported'     => __( '%1$d written, %2$d unchanged, %3$d skipped.', 'zero-lingua' ),
					'empty'        => __( 'No texts here.', 'zero-lingua' ),
					'prev'         => __( 'Previous', 'zero-lingua' ),
					'next'         => __( 'Next', 'zero-lingua' ),
					/* translators: 1: page, 2: pages, 3: number of texts */
					'page'             => __( 'Page %1$d of %2$d · %3$d texts', 'zero-lingua' ),
					/* translators: 1: page, 2: pages (when there is exactly 1 text) */
					'pageOne'          => __( 'Page %1$d of %2$d · 1 text', 'zero-lingua' ),
					'showAll'          => __( 'Show all texts', 'zero-lingua' ),
					'viewCorrected'    => __( 'View corrected', 'zero-lingua' ),
					'corrections'  => __( 'has corrections', 'zero-lingua' ),
					'saved'            => __( 'Saved.', 'zero-lingua' ),
					'byAi'             => __( 'AI', 'zero-lingua' ),
					'title'            => __( 'Theme & plugin texts', 'zero-lingua' ),
					'subtitle'         => __( 'Translate and refine interface strings. Corrections stay across language pack updates.', 'zero-lingua' ),
					'pluginsAndThemes' => __( 'Plugins & themes', 'zero-lingua' ),
					'filterByStatus'   => __( 'Filter by status', 'zero-lingua' ),
					'allTexts'         => __( 'All texts', 'zero-lingua' ),
					'notLive'          => __( 'not live', 'zero-lingua' ),
					'consoleDark'      => __( 'Dark mode', 'zero-lingua' ),
					'pluginKind'       => __( 'Plugin', 'zero-lingua' ),
					'themeKind'        => __( 'Theme', 'zero-lingua' ),
					'coreKind'         => __( 'Core', 'zero-lingua' ),
					'otherKind'        => __( 'Other', 'zero-lingua' ),
					'yourCorrection'   => __( 'Your correction', 'zero-lingua' ),
					'aiDraft'          => __( 'AI draft', 'zero-lingua' ),
					'languagePack'     => __( 'Language pack', 'zero-lingua' ),
					'insertToken'      => __( 'Insert placeholder:', 'zero-lingua' ),
					'thenNext'         => __( 'Then the next one', 'zero-lingua' ),
				),
				'mark' => Brand::svg( 'currentColor', 'width="18" height="18" aria-hidden="true" focusable="false"' ),
			)
		);
	}

	public function render(): void {
		echo '<div class="wrap zl-texts zl-admin"><h1 class="screen-reader-text">' . esc_html__( 'Theme & plugin texts', 'zero-lingua' ) . '</h1>';
		echo '<div id="zl-texts-app"><p class="zl-ts__loading">' . esc_html__( 'Loading…', 'zero-lingua' ) . '</p></div></div>';
	}
}
