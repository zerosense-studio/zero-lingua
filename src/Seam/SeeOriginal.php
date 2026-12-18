<?php
/**
 * «Automatic translation · See original» under a visitor's text served translated: one `<details>` (no script)
 * holding the original with its own `lang` (WCAG 3.1.2); the engine is not named.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;

final class SeeOriginal {

	/** The summary in the common languages, by language family; %s is the original's language. */
	private const LABELS = array(
		'en' => 'Automatic translation · See original (%s)',
		'es' => 'Traducción automática · Ver original (%s)',
		'ca' => 'Traducció automàtica · Veure l\'original (%s)',
		'fr' => 'Traduction automatique · Voir l\'original (%s)',
		'de' => 'Automatische Übersetzung · Original anzeigen (%s)',
		'it' => 'Traduzione automatica · Mostra l\'originale (%s)',
		'pt' => 'Tradução automática · Ver original (%s)',
		'nl' => 'Automatische vertaling · Origineel tonen (%s)',
		'eu' => 'Itzulpen automatikoa · Ikusi jatorrizkoa (%s)',
		'gl' => 'Tradución automática · Ver o orixinal (%s)',
	);

	/** «See original» alone, when the site chose it; %s is the original's language. */
	private const ORIGINAL_LABELS = array(
		'en' => 'See original (%s)',
		'es' => 'Ver original (%s)',
		'ca' => 'Veure l\'original (%s)',
		'fr' => 'Voir l\'original (%s)',
		'de' => 'Original anzeigen (%s)',
		'it' => 'Mostra l\'originale (%s)',
		'pt' => 'Ver original (%s)',
		'nl' => 'Origineel tonen (%s)',
		'eu' => 'Ikusi jatorrizkoa (%s)',
		'gl' => 'Ver o orixinal (%s)',
	);

	/** The site owner's choice (Settings → HTML layer). */
	public const OPTION = Persisted::VISITOR_ORIGINAL;

	/** Both words / «See original» only / nothing. */
	public const MODES = array( 'both', 'original', 'off' );

	/**
	 * Printed once per page, before the first block — THE LEAST THAT WORKS, and nothing a page
	 * already says: no colour, no opacity, no typeface, so the block wears the page's own; a
	 * little room above, a slightly smaller size, a hand on the summary. Every selector is
	 * `:where()`, specificity zero: any rule of a theme wins without `!important`.
	 */
	private const STYLE = '<style id="zl-original-css">:where(.zl-original){margin-block-start:.5em;font-size:.875em}:where(.zl-original>summary){cursor:pointer}:where(.zl-original>div){margin-block-start:.5em}</style>';

	private static bool $styled = false;

	/** The site owner's choice: `both` (the default), `original` or `off`. */
	public static function mode(): string {
		$mode = get_option( self::OPTION, 'both' );
		return is_string( $mode ) && in_array( $mode, self::MODES, true ) ? $mode : 'both';
	}

	/** Store the site owner's choice; false for a value that is none of MODES. */
	public static function save( string $mode ): bool {
		if ( ! in_array( $mode, self::MODES, true ) ) {
			return false;
		}
		update_option( self::OPTION, $mode, false );
		return true;
	}

	/** Whether the block is added at all. */
	public static function enabled(): bool {
		/**
		 * Whether a visitor's text served translated carries «Automatic translation · See
		 * original» under it. Defaults to the site owner's choice in Settings.
		 *
		 * @param bool $on True unless the setting says «nothing».
		 */
		return (bool) Hooks::filter( 'zero_lingua/visitor_see_original', 'off' !== self::mode() );
	}

	/**
	 * The block for one translated body.
	 *
	 * @param list<string> $originals  the body's original pieces, as the page had them (HTML)
	 * @param string       $from       the language they are written in ('' when unknown)
	 * @param string       $page       the page's language
	 * @param bool         $paragraphs each piece in a `<p>`, as the review's own text is — the block
	 *                                 sits inside the body, so the theme's paragraph rules reach it
	 */
	public static function html( array $originals, string $from, string $page, bool $paragraphs = false ): string {
		$original = $paragraphs
			? implode( '', array_map( static fn( string $piece ): string => '<p>' . $piece . '</p>', $originals ) )
			: implode( '<br>', $originals );
		$name     = self::languageName( $from, $page );
		$label    = sprintf( self::label( $page ), $name );
		if ( '' === $name ) {
			$label = trim( (string) preg_replace( '/\s*\(\s*\)\s*$/u', '', $label ) );
		}
		$block = '<details class="zl-original" translate="no"><summary>' . esc_html( $label ) . '</summary>'
			. '<div' . ( '' !== $from ? ' lang="' . esc_attr( $from ) . '"' : '' ) . '>' . $original . '</div></details>';
		/**
		 * The markup added after a visitor's text served translated.
		 *
		 * @param string $block    The `<details>` block.
		 * @param string $original The original text, as the page had it (HTML).
		 * @param string $from     The language it is written in ('' when unknown).
		 * @param string $page     The page's language.
		 */
		$filtered = Hooks::filter( 'zero_lingua/visitor_original_html', $block, $original, $from, $page );
		$block    = is_scalar( $filtered ) ? (string) $filtered : ( null === $filtered ? '' : $block );
		if ( '' !== $block && ! self::$styled ) {
			self::$styled = true;
			$block        = self::STYLE . $block;
		}
		return $block;
	}

	/** The summary's words in $page's language, with one %s for the original's language. */
	public static function label( string $page ): string {
		$base = strtolower( substr( $page, 0, 2 ) );
		if ( 'original' === self::mode() ) {
			$english = self::ORIGINAL_LABELS['en'];
			// translators: the summary under a review served translated, when the site shows only this; %s is the language the review was written in.
			$said = __( 'See original (%s)', 'zero-lingua' );
			$said = $said !== $english ? $said : ( self::ORIGINAL_LABELS[ $base ] ?? $english );
		} else {
			$english = self::LABELS['en'];
			// translators: the summary under a review served translated; %s is the language the review was written in.
			$said = __( 'Automatic translation · See original (%s)', 'zero-lingua' );
			$said = $said !== $english ? $said : ( self::LABELS[ $base ] ?? $english );
		}
		/**
		 * The words of «Automatic translation · See original (%s)» on a page in $page.
		 *
		 * @param string $label The words, with one %s for the original's language.
		 * @param string $page  The page's language.
		 */
		$filtered = Hooks::filter( 'zero_lingua/visitor_original_label', $said, $page );
		$said     = is_scalar( $filtered ) ? (string) $filtered : ( null === $filtered ? '' : $said );
		return 1 === substr_count( $said, '%s' ) ? $said : $said . ' (%s)';
	}

	/** The languages that write a language's name in lower case, as a common noun («catalán»). */
	private const LOWER_CASE_NAMES = array( 'es', 'ca', 'fr', 'it', 'pt', 'gl', 'eu' );

	/** $code's name in $page's language; '' when unknown. */
	public static function languageName( string $code, string $page ): string {
		if ( '' === $code ) {
			return '';
		}
		if ( class_exists( '\Locale' ) ) {
			$name = (string) \Locale::getDisplayLanguage( $code, $page );
			if ( '' !== $name && strtolower( $name ) !== strtolower( $code ) ) {
				return in_array( strtolower( substr( $page, 0, 2 ) ), self::LOWER_CASE_NAMES, true ) && function_exists( 'mb_strtolower' ) ? mb_strtolower( $name ) : $name;
			}
		}
		return strtoupper( $code );
	}

	/** Forget the per-page style flag (a test, a second document in one request). */
	public static function reset(): void {
		self::$styled = false;
	}
}
