<?php
/**
 * What a WPML import left for a person, in one sentence (092 aprobar, Marco 03-10), said by
 * `wp zero-lingua wpml import`, the import's page and our own page: texts served unreviewed,
 * those that lost markup or were paired by length, set-aside translations and trashed product
 * copies. Live figures come from the store (ImportedUnreviewed); the rest from the run's report.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\WpmlCompat;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\ImportedUnreviewed;

final class ImportReview {

	/**
	 * The sentence, '' when nothing is left to look at (no text served unreviewed and none set
	 * aside). Pure.
	 *
	 * @param array{langs:array<string,int>,wpml:int,length:int,original?:int,pages:string[],aside:array<string,int>,products:int} $c
	 * @param string $review where to review them: the console's review view, or a sentence while WPML still routes the site
	 * @param bool   $open   the import can still be undone: keeping it deletes the set-aside copies
	 */
	public static function said( array $c, string $review, bool $open = false ): string {
		$n     = array_sum( $c['langs'] );
		$aside = array_sum( $c['aside'] );
		if ( 0 === $n && 0 === $aside ) {
			return '';
		}
		$by   = static fn( array $counts ): string => implode( ' · ', array_map( static fn( string $name, int $k ): string => $name . ' ' . $k, array_keys( $counts ), $counts ) );
		$said = array();
		if ( $n > 0 ) {
			$why = array();
			if ( $c['wpml'] > 0 ) {
				/* translators: %d: how many of the imported texts lost a link or an emphasis of the original. */
				$why[] = sprintf( _n( '%d lost a link or emphasis', '%d lost a link or emphasis', $c['wpml'], 'zero-lingua' ), $c['wpml'] );
			}
			if ( $c['length'] > 0 ) {
				/* translators: %d: how many of the imported texts were paired with the original by their length. */
				$why[] = sprintf( _n( '%d paired by length', '%d paired by length', $c['length'], 'zero-lingua' ), $c['length'] ) . ( array() === $c['pages'] ? '' : ' (' . implode( '; ', $c['pages'] ) . ')' );
			}
			if ( ! empty( $c['original'] ) ) {
				/* translators: %d: how many of the imported texts still keep a long verbatim span of the original text. */
				$why[] = sprintf( _n( '%d keeps original text', '%d keep original text', $c['original'], 'zero-lingua' ), $c['original'] );
			}
			/* translators: 1: how many imported texts visitors read and nobody approved, 2: how many per language («Català 4 · English 8»), 3: what they are («3 lost a link or emphasis, 9 paired by length (…)»), 4: where to approve them. */
			$said[] = sprintf( _n( '%1$d imported text is «to approve · live» (%2$s)%3$s. Approve it: %4$s', '%1$d imported texts are «to approve · live» (%2$s)%3$s. Approve them: %4$s', $n, 'zero-lingua' ), $n, $by( $c['langs'] ), array() === $why ? '' : ': ' . implode( ', ', $why ), $review );
		}
		// On legal text a wrong pair weighs more than an untranslated paragraph (Marco, migra 2).
		if ( $c['length'] > 0 ) {
			$said[] = ( $open ? __( 'Read the texts paired by length before you keep the import.', 'zero-lingua' ) . ' ' : '' ) . __( 'What could not be paired keeps the original\'s language until it is translated.', 'zero-lingua' );
		}
		if ( $aside > 0 ) {
			/* translators: 1: how many WPML translations the import set aside, 2: how many per language, 3: the command that lists them. */
			$said[] = sprintf( _n( '%1$d WPML translation was set aside (%2$s): %3$s', '%1$d WPML translations were set aside (%2$s): %3$s', $aside, 'zero-lingua' ), $aside, $by( $c['aside'] ), 'wp zero-lingua set-aside list' );
		}
		if ( $c['products'] > 0 ) {
			/* translators: %d: how many of WPML's product copies the close moved to the Trash. */
			$said[] = sprintf( _n( '%d product copy went to the Trash: a cart filled in another language before the close lost it.', '%d product copies went to the Trash: a cart filled in another language before the close lost them.', $c['products'], 'zero-lingua' ), $c['products'] );
		}
		return implode( ' · ', $said );
	}

	/**
	 * The figures said() reads: live from the store — the texts served unreviewed, and the copies
	 * set aside that are still there —, the pages and the products from the run's report.
	 *
	 * @param array<string,mixed> $report the last run's report (Persisted::WPML_IMPORT)
	 * @return array{langs:array<string,int>,wpml:int,length:int,original:int,pages:string[],aside:array<string,int>,products:int}
	 */
	public static function figures( array $report ): array {
		$names   = array();
		$default = '';
		foreach ( ( new Registry() )->enabled() as $lang ) {
			$code           = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			$names[ $code ] = is_scalar( $lang['native_name'] ?? null ) ? (string) $lang['native_name'] : $code;
			$default        = empty( $lang['default'] ) ? $default : $code;
		}
		$memory   = is_array( $report['memory'] ?? null ) ? $report['memory'] : array();
		$close    = is_array( $report['close'] ?? null ) ? $report['close'] : array();
		$pages    = array_map( static fn( $p ): string => is_scalar( $p ) ? (string) $p : '', is_array( $memory['by_length_pages'] ?? null ) ? $memory['by_length_pages'] : array() );
		$products = is_numeric( $close['products'] ?? null ) ? (int) $close['products'] : 0;
		$out      = array( 'langs' => array(), 'wpml' => 0, 'length' => 0, 'original' => 0, 'pages' => $pages, 'aside' => array(), 'products' => $products );
		foreach ( ImportedUnreviewed::byLang() as $row ) {
			$name                   = $names[ $row['lang'] ] ?? $row['lang'];
			$out['langs'][ $name ]  = ( $out['langs'][ $name ] ?? 0 ) + $row['n'];
			$out['wpml']           += ImportedUnreviewed::MODEL === $row['mark'] ? $row['n'] : 0;
			$out['length']         += ImportedUnreviewed::BY_LENGTH === $row['mark'] ? $row['n'] : 0;
			$out['original']       += ImportedUnreviewed::LONG_ORIGINAL === $row['mark'] ? $row['n'] : 0;
		}
		foreach ( ImportedUnreviewed::setAsideByLang( array_keys( array_diff_key( $names, array( $default => true ) ) ) ) as $code => $k ) {
			$out['aside'][ $names[ $code ] ] = $k;
		}
		return $out;
	}

	/**
	 * The same figures as a wp-admin notice, in words for whoever edits the site (Marco, 05-10): at most two
	 * sentences and one button.
	 *
	 * @param array{langs:array<string,int>,wpml:int,length:int,original?:int,pages:string[],aside:array<string,int>,products:int} $c
	 * @param string $review  the console's review view, '' while WPML still routes the site
	 * @param string $dismiss «Dismiss» (Notice::dismissUrl()), '' for none
	 */
	public static function notice( array $c, string $review, string $dismiss = '' ): string {
		$n     = array_sum( $c['langs'] );
		$aside = array_sum( $c['aside'] );
		if ( 0 === $n && 0 === $aside ) {
			return '';
		}
		$said = array();
		if ( $n > 0 ) {
			/* translators: %s: how many imported translations visitors read before anyone approved them. */
			$said[] = esc_html( sprintf( _n( '%s translation imported from WPML is to approve · live: visitors read it, nobody approved it yet.', '%s translations imported from WPML are to approve · live: visitors read them, nobody approved them yet.', $n, 'zero-lingua' ), number_format_i18n( $n ) ) );
			if ( $c['length'] > 0 ) {
				/* translators: %s: how many of them were matched to the original by their length. */
				$said[] = esc_html( sprintf( _n( '%s of them was matched by length: read it first.', '%s of them were matched by length: read those first.', $c['length'], 'zero-lingua' ), number_format_i18n( $c['length'] ) ) );
			} elseif ( '' === $review ) {
				$said[] = esc_html__( 'You can approve them once you switch over to Zerø Lingua.', 'zero-lingua' );
			}
		} else {
			/* translators: %s: how many WPML translations the import set aside. */
			$said[] = esc_html( sprintf( _n( '%s WPML translation was set aside: it waits next to its text on the translation bar, to use or discard.', '%s WPML translations were set aside: each waits next to its text on the translation bar, to use or discard.', $aside, 'zero-lingua' ), number_format_i18n( $aside ) ) );
		}
		$button = $n > 0 && '' !== $review ? Notice::button( $review, __( 'Review them', 'zero-lingua' ) ) : '';
		return Notice::html( 'notice-warning', implode( ' ', $said ), $button, $dismiss );
	}

	/**
	 * notice(), unless dismissed for these figures (Notice): new figures are said again.
	 *
	 * @param array{langs:array<string,int>,wpml:int,length:int,original?:int,pages:string[],aside:array<string,int>,products:int} $c
	 */
	public static function show( array $c, string $review ): string {
		$said = array_sum( $c['langs'] ) . '|' . array_sum( $c['aside'] ) . '|' . $c['length'];
		if ( '0|0|0' === $said ) {
			Notice::forget( 'import' );
		}
		return Notice::dismissed( 'import', $said ) ? '' : self::notice( $c, $review, Notice::dismissUrl( 'import', $said ) );
	}

	/**
	 * On Zerø Lingua's own page (Marco, 03-10: there only — two reads, never on every screen):
	 * the notice of the last import, once WPML is off and the console can open.
	 */
	public static function render(): void {
		$last = get_option( Persisted::WPML_IMPORT );
		if ( ! is_array( $last ) || ! is_array( $last['report'] ?? null ) || WpmlCompat::wpmlActive() ) {
			return;
		}
		$review = self::show( self::figures( $last['report'] ), BuilderPanel::scopeUrl( 'review' ) );
		echo \ZeroLingua\Wpml\HiddenNotice::html( new Registry() ) . $review; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in notice() and Notice::html()
	}
}
