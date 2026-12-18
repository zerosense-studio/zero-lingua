<?php
/**
 * The «Languages» control: one markup and one reading for the post box, term form and menu item
 * (Lang\ContentLanguages).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Brand;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;

final class LanguagesField {

	/**
	 * The state a form carries: `*` for every language or the sorted codes, `|`, the
	 * written-in code ('' for default), and optionally `|from>to,…` for custom 301 targets.
	 *
	 * @param string[]|null        $set
	 * @param array<string,string> $redirects
	 */
	public static function state( ?array $set, string $written = '', array $redirects = array() ): string {
		if ( null === $set ) {
			$head = '*|' . $written;
		} else {
			sort( $set );
			$head = implode( ',', $set ) . '|' . $written;
		}
		$clean = null === $set ? array() : ContentLanguages::parseRedirects( $redirects );
		if ( array() === $clean ) {
			return $head;
		}
		$pairs = array();
		foreach ( $clean as $from => $to ) {
			$pairs[] = $from . ':' . $to;
		}
		return $head . '|' . implode( ',', $pairs );
	}

	/**
	 * Inline 301 target `<select>` shared by PostMetabox and TermEditSection. The default
	 * landing language carries value="" (matching Written in) so unchanged defaults stay empty.
	 *
	 * @param string[] $active_codes active enabled codes for this object, in registry order
	 */
	public static function redirectSelect( string $name, string $data_attr, array $active_codes, string $row_code, string $lang_name, string $default_target, string $selected_target, bool $visible ): string {
		$opts = '';
		foreach ( $active_codes as $ac ) {
			if ( $ac === $row_code ) {
				continue;
			}
			$opts .= sprintf(
				'<option value="%s" data-code="%s"%s>%s</option>',
				esc_attr( $ac === $default_target ? '' : $ac ),
				esc_attr( $ac ),
				$ac === $selected_target ? ' selected' : '',
				esc_html( strtoupper( $ac ) )
			);
		}
		return sprintf(
			'<select class="zl-pb__r301-sel" name="%s[redirects][%s]" %s="%s" aria-label="%s"%s>%s</select>',
			esc_attr( $name ),
			esc_attr( $row_code ),
			$data_attr,
			esc_attr( $row_code ),
			/* translators: %s: language name (e.g. Català). */
			esc_attr( sprintf( __( '301 redirect target for %s', 'zero-lingua' ), $lang_name ) ),
			$visible ? '' : ' hidden disabled',
			$opts
		);
	}

	/** Declarative `?` help button + native HTML popover (`commandfor` + `popover`), shared by PostMetabox and TermEditSection. */
	public static function popButton( string $id, string $aria, string $heading, string $body, bool $live_body = false ): string {
		$body_html = $live_body ? '<span data-zl-pb-pop-body>' . esc_html( $body ) . '</span>' : esc_html( $body );
		return sprintf(
			'<button type="button" class="zl-q" commandfor="%1$s" command="toggle-popover" aria-expanded="false" aria-label="%2$s">?</button>'
			. '<div id="%1$s" popover class="zl-pop" role="dialog"><b>%3$s</b>%4$s</div>',
			esc_attr( $id ),
			esc_attr( $aria ),
			esc_html( $heading ),
			$body_html
		);
	}

	/**
	 * The control for menu items (`zl_menu_langs[42]`): `$written` null leaves Written in out.
	 *
	 * @param array<int,array<string,mixed>> $enabled the registry's enabled languages, in order
	 * @param array<string,mixed>            $default the default language row
	 * @param string[]|null                  $set     the stored set, null for every language
	 */
	public static function markup( string $name, array $enabled, array $default, ?array $set, ?string $written, string $note ): string {
		$label = static fn( array $lang ): string => self::str( $lang['native_name'] ?? $lang['english_name'] ?? $lang['code'] ?? '' );
		$only  = null !== $set;
		$src   = self::str( $default['code'] ?? '' );

		$out  = '<fieldset class="zl-langset">';
		$out .= sprintf( '<input type="hidden" name="%s[was]" value="%s">', esc_attr( $name ), esc_attr( self::state( $set, (string) $written ) ) );
		$out .= sprintf(
			'<label><input type="radio" name="%1$s[mode]" value="all"%2$s> %3$s</label><br><label><input type="radio" name="%1$s[mode]" value="only"%4$s> %5$s</label>',
			esc_attr( $name ),
			$only ? '' : ' checked',
			esc_html__( 'Every language', 'zero-lingua' ),
			$only ? ' checked' : '',
			esc_html__( 'Only these:', 'zero-lingua' )
		);
		$out .= '<span class="zl-langset__codes">';
		foreach ( $enabled as $lang ) {
			$code = self::str( $lang['code'] ?? '' );
			if ( '' === $code ) {
				continue;
			}
			$out .= sprintf(
				' <label><input type="checkbox" switch role="switch" class="zl-sw" name="%s[langs][]" value="%s"%s> %s</label>',
				esc_attr( $name ),
				esc_attr( $code ),
				( ! $only || in_array( $code, (array) $set, true ) ) ? ' checked' : '',
				esc_html( $label( $lang ) )
			);
		}
		$out .= '</span>';

		if ( null !== $written ) {
			$out .= sprintf( '<p><label>%s <select name="%s[written]">', esc_html__( 'Written in', 'zero-lingua' ), esc_attr( $name ) );
			$out .= sprintf( '<option value="">%s</option>', esc_html( $label( $default ) ) );
			foreach ( $enabled as $lang ) {
				$code = self::str( $lang['code'] ?? '' );
				if ( '' === $code || $code === $src ) {
					continue;
				}
				$out .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $code ), $code === $written ? ' selected' : '', esc_html( $label( $lang ) ) );
			}
			$out .= '</select></label></p>';
		}

		$out .= '<p class="description">' . esc_html( $note ) . '</p>';
		return $out . '</fieldset>';
	}

	/**
	 * What a submitted control says, or null when the form did not carry it. Pure —
	 * unit-tested.
	 *
	 * @param mixed $raw the control's slice of `$_POST`, already unslashed
	 * @return array{set:string[]|null,written:string,redirects:array<string,string>,set_changed:bool,written_changed:bool,redirects_changed:bool}|null
	 */
	public static function submitted( $raw ): ?array {
		if ( ! is_array( $raw ) || ! isset( $raw['mode'] ) ) {
			return null;
		}
		$set       = 'only' === (string) $raw['mode'] ? ContentLanguages::parseSet( (array) ( $raw['langs'] ?? array() ) ) : null;
		$written   = isset( $raw['written'] ) && is_scalar( $raw['written'] ) ? Registry::sanitizeCode( (string) $raw['written'] ) : '';
		$redirects = array();
		if ( null !== $set && isset( $raw['redirects'] ) && is_array( $raw['redirects'] ) ) {
			foreach ( ContentLanguages::parseRedirects( $raw['redirects'] ) as $from => $to ) {
				if ( ! in_array( $from, $set, true ) && in_array( $to, $set, true ) ) {
					$redirects[ $from ] = $to;
				}
			}
		}
		$was = explode( '|', is_scalar( $raw['was'] ?? null ) ? (string) $raw['was'] : '', 3 ) + array( '', '', '' );
		$now = explode( '|', self::state( $set, $written, $redirects ), 3 ) + array( '', '', '' );
		return array(
			'set'               => $set,
			'written'           => $written,
			'redirects'         => $redirects,
			'set_changed'       => $now[0] !== $was[0],
			'written_changed'   => isset( $raw['written'] ) && $now[1] !== $was[1],
			'redirects_changed' => $now[2] !== $was[2],
		);
	}

	/**
	 * Apply a submitted `zl_langs` slice to ContentLanguages, writing only changed parts.
	 *
	 * @param mixed $raw the control's slice of `$_POST`, already unslashed
	 */
	public static function saveSubmitted( ContentLanguages $languages, string $kind, int $id, $raw ): void {
		$field = self::submitted( $raw );
		if ( null === $field ) {
			return;
		}
		if ( $field['set_changed'] ) {
			$languages->save( $kind, $id, $field['set'] );
		}
		if ( $field['written_changed'] ) {
			$languages->saveWrittenIn( $kind, $id, $field['written'] );
		}
		if ( $field['redirects_changed'] || ( $field['set_changed'] && array() !== $field['redirects'] ) ) {
			$languages->saveRedirects( $kind, $id, $field['redirects'] );
		}
	}

	/**
	 * Split enabled languages into active codes and code => display-name map.
	 *
	 * @param array<int,array<string,mixed>> $enabled
	 * @param string[]|null                  $set
	 * @return array{0:string[],1:array<string,string>}
	 */
	public static function activeAndNames( array $enabled, ?array $set ): array {
		$active = array();
		$names  = array();
		$only   = null !== $set;
		foreach ( $enabled as $lang ) {
			$c = self::str( $lang['code'] ?? '' );
			if ( '' === $c ) {
				continue;
			}
			$names[ $c ] = self::str( $lang['native_name'] ?? $lang['english_name'] ?? $c, $c );
			if ( ! $only || in_array( $c, $set, true ) ) {
				$active[] = $c;
			}
		}
		return array( $active, $names );
	}

	/** Per-row language switch shared by PostMetabox and TermEditSection. */
	public static function switchHtml( string $code, bool $is_on, bool $is_last_on, string $aria_label ): string {
		return sprintf(
			'<input type="checkbox" switch role="switch" class="zl-sw" name="zl_langs[langs][]" value="%s"%s%s data-zl-pb-lang="%s" aria-label="%s">',
			esc_attr( $code ),
			$is_on ? ' checked' : '',
			( $is_on && $is_last_on ) ? ' aria-disabled="true"' : '',
			esc_attr( $code ),
			esc_attr( $aria_label )
		);
	}

	/**
	 * Per-row inline 301 redirect badge + optional target `<select>` + help popover.
	 *
	 * @param string[]             $active_codes
	 * @param array<string,string> $lang_names
	 * @param array<string,string> $redirects
	 */
	public static function redirectHtml( bool $has_ctrl, array $active_codes, array $lang_names, string $source_name, array $redirects, string $code, string $name, string $redirect_code, bool $is_on, bool $can_pick, string $pop_tpl ): string {
		$row_custom = ( ! $is_on && isset( $redirects[ $code ] ) && in_array( $redirects[ $code ], $active_codes, true ) && $redirects[ $code ] !== $code ) ? $redirects[ $code ] : '';
		$row_target = '' !== $row_custom ? $row_custom : $redirect_code;
		$show_sel   = ! $is_on && $can_pick;
		$pop_body   = sprintf( $pop_tpl, $name, $lang_names[ $row_target ] ?? $source_name );
		$sel_html   = $has_ctrl
			? self::redirectSelect( 'zl_langs', 'data-zl-pb-301-sel', $active_codes, $code, $name, $redirect_code, $row_target, $show_sel )
			: '';
		return sprintf(
			'<span class="zl-pb__r301"><span aria-hidden="true">→ 301</span><span data-zl-pb-301%s>%s</span>%s%s</span>',
			$show_sel ? ' hidden' : '',
			esc_html( strtoupper( $row_target ) ),
			$sel_html,
			self::popButton( 'zl-pop-301-' . sanitize_key( $code ), __( 'What does the 301 do?', 'zero-lingua' ), __( 'Permanent redirect (301)', 'zero-lingua' ), $pop_body, true )
		);
	}

	/** Micro progress summary bits shared by PostMetabox and TermEditSection. */
	public static function summaryHtml( int $n_review, int $n_left, int $n_off ): string {
		$bits = array();
		if ( $n_review > 0 ) {
			/* translators: %d: number of languages waiting for approval. */
			$bits[] = '<span class="zl-pb__sum-clay">' . esc_html( sprintf( _n( '%d language to approve', '%d languages to approve', $n_review, 'zero-lingua' ), $n_review ) ) . '</span>';
		}
		if ( $n_left > 0 ) {
			/* translators: %d: number of languages still needing translation. */
			$bits[] = '<span class="zl-pb__sum-sky">' . esc_html( sprintf( _n( '%d language to translate', '%d languages to translate', $n_left, 'zero-lingua' ), $n_left ) ) . '</span>';
		}
		if ( array() === $bits ) {
			$bits[] = '<span class="zl-pb__sum-done">' . esc_html__( 'All done', 'zero-lingua' ) . '</span>';
		}
		if ( $n_off > 0 ) {
			/* translators: %d: number of languages excluded from this object. */
			$bits[] = '<span>' . esc_html( sprintf( _n( '%d language off', '%d languages off', $n_off, 'zero-lingua' ), $n_off ) ) . '</span>';
		}
		return implode( ' <span aria-hidden="true">·</span> ', $bits );
	}

	/**
	 * Hidden state inputs + All/Selected mode toggle + help popover.
	 *
	 * @param string[]|null        $set
	 * @param array<string,string> $redirects
	 */
	public static function modeControlHtml( ?array $set, string $written, array $redirects, string $heading, string $body ): string {
		$only = null !== $set;
		return sprintf( '<input type="hidden" name="zl_langs[was]" value="%s">', esc_attr( self::state( $set, $written, $redirects ) ) )
			. sprintf( '<input type="hidden" name="zl_langs[mode]" value="%s" data-zl-pb-mode-input>', $only ? 'only' : 'all' )
			. '<div class="zl-pb__mode">'
			. '<div class="zl-pb__tgc" role="group" aria-label="' . esc_attr__( 'Languages', 'zero-lingua' ) . '">'
			. '<button type="button" data-zl-pb-mode="all" aria-pressed="' . ( $only ? 'false' : 'true' ) . '">' . esc_html__( 'All languages', 'zero-lingua' ) . '</button>'
			. '<button type="button" data-zl-pb-mode="only" aria-pressed="' . ( $only ? 'true' : 'false' ) . '">' . esc_html__( 'Selected', 'zero-lingua' ) . '</button>'
			. '</div>'
			. self::popButton( 'zl-pop-mode', __( 'About language availability', 'zero-lingua' ), $heading, $body )
			. '</div>';
	}

	/**
	 * «Written in» selector + help popover.
	 *
	 * @param array<int,array<string,mixed>> $enabled
	 * @param array<string,string>           $lang_names
	 */
	public static function writtenControlHtml( array $enabled, string $source_code, string $source_name, array $lang_names, string $written, string $body ): string {
		$opts = sprintf( '<option value="">%s</option>', esc_html( $source_name ) );
		foreach ( $enabled as $lang ) {
			$c = self::str( $lang['code'] ?? '' );
			if ( '' === $c || $c === $source_code ) {
				continue;
			}
			$opts .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $c ), $c === $written ? ' selected' : '', esc_html( $lang_names[ $c ] ?? $c ) );
		}
		return '<div class="zl-pb__wi">'
			. '<label for="zl-pb-written">' . esc_html__( 'Written in', 'zero-lingua' ) . '</label>'
			. '<select id="zl-pb-written" name="zl_langs[written]" class="zl-pb__sel" data-zl-pb-written>' . $opts . '</select>'
			. self::popButton( 'zl-pop-written', __( 'About Written in', 'zero-lingua' ), __( 'Language the text is written in', 'zero-lingua' ), $body )
			. '</div>';
	}

	/** «Open console» footer link shared by PostMetabox and TermEditSection. */
	public static function consoleDoorHtml( string $url ): string {
		return sprintf(
			'<a class="zl-pb__console" href="%s" target="_blank" rel="noopener">%s<span>%s</span><span aria-hidden="true">↗</span></a>',
			esc_url( $url ),
			Brand::svg( 'currentColor', 'width="14" height="14" aria-hidden="true" focusable="false"' ),
			esc_html__( 'Open console', 'zero-lingua' )
		);
	}

	private static function str( mixed $value, string $fallback = '' ): string {
		return is_scalar( $value ) ? (string) $value : $fallback;
	}
}
