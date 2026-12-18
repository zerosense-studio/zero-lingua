<?php
/**
 * Normalized site-wide language switcher settings (SiteOptions::switcher()): shape, visible
 * parts, position and CSS aspect, with strict validation and capability-aware CSS sanitization.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

final class SwitcherConfig {

	public const SHAPES    = array( 'list', 'dropdown', 'auto' );
	public const TEXTS     = array( 'name', 'code', 'none' );
	public const POSITIONS = array( 'inline', 'float' );
	public const CORNERS   = array( 'br', 'bl', 'tr', 'tl' );
	public const ASPECTS   = array( 'inherit', 'custom' );

	public const BP_MIN        = 320;
	public const BP_MAX        = 1440;
	public const FLOAT_BP_MIN  = 320;
	public const FLOAT_BP_MAX  = 1600;
	public const CSS_MAX_BYTES = 16384;

	/** The 21 custom properties editable without `unfiltered_html`. */
	public const ALLOWED_VARS = array(
		'--zl-switcher-color',
		'--zl-switcher-current-color',
		'--zl-switcher-hover-color',
		'--zl-switcher-current-bg',
		'--zl-switcher-summary-bg',
		'--zl-switcher-border-color',
		'--zl-switcher-dd-bg',
		'--zl-switcher-float-bg',
		'--zl-switcher-font',
		'--zl-switcher-size',
		'--zl-switcher-weight',
		'--zl-switcher-current-weight',
		'--zl-switcher-current-decoration',
		'--zl-switcher-summary-weight',
		'--zl-switcher-gap',
		'--zl-switcher-item-pad',
		'--zl-switcher-box-pad',
		'--zl-switcher-border-width',
		'--zl-switcher-radius',
		'--zl-flag-size',
		'--zl-flag-radius',
	);

	/** @var array{shape:string,breakpoint:string,breakpointPx:int,text:string,flag:bool,hideActive:bool,position:string,corner:string,floatMobile:bool,floatBp:int,aspect:string,css:string} */
	public const DEFAULTS = array(
		'shape'        => 'list',
		'breakpoint'   => '767px',
		'breakpointPx' => 767,
		'text'         => 'name',
		'flag'         => false,
		'hideActive'   => false,
		'position'     => 'inline',
		'corner'       => 'br',
		'floatMobile'  => false,
		'floatBp'      => 767,
		'aspect'       => 'inherit',
		'css'          => '',
	);

	/**
	 * Fill defaults and coerce stored values without stripping already-authorized CSS.
	 *
	 * @param array<string,mixed> $stored
	 * @return array{shape:string,breakpoint:string,breakpointPx:int,text:string,flag:bool,hideActive:bool,position:string,corner:string,floatMobile:bool,floatBp:int,aspect:string,css:string}
	 */
	public static function normalize( array $stored ): array {
		return self::sanitize( $stored, true );
	}

	/**
	 * Validate every field and sanitize CSS according to the caller's `unfiltered_html` capability.
	 *
	 * @param array<string,mixed> $raw
	 * @return array{shape:string,breakpoint:string,breakpointPx:int,text:string,flag:bool,hideActive:bool,position:string,corner:string,floatMobile:bool,floatBp:int,aspect:string,css:string}
	 */
	public static function sanitize( array $raw, bool $can_unfiltered_html ): array {
		$shape  = self::enum( $raw['shape'] ?? null, self::SHAPES, self::DEFAULTS['shape'] );
		$text   = self::enum( $raw['text'] ?? null, self::TEXTS, self::DEFAULTS['text'] );
		$flag   = 'none' === $text ? true : ( array_key_exists( 'flag', $raw ) ? (bool) $raw['flag'] : self::DEFAULTS['flag'] );
		$pos    = self::enum( $raw['position'] ?? null, self::POSITIONS, self::DEFAULTS['position'] );
		$corner = self::enum( $raw['corner'] ?? null, self::CORNERS, self::DEFAULTS['corner'] );
		$aspect = self::enum( $raw['aspect'] ?? null, self::ASPECTS, self::DEFAULTS['aspect'] );

		$bp_px = self::clampInt( $raw['breakpointPx'] ?? null, self::BP_MIN, self::BP_MAX, self::DEFAULTS['breakpointPx'] );
		[ $bp, $bp_px ] = self::sanitizeBreakpoint( $raw['breakpoint'] ?? null, $bp_px );

		$float_bp = self::clampInt( $raw['floatBp'] ?? null, self::FLOAT_BP_MIN, self::FLOAT_BP_MAX, self::DEFAULTS['floatBp'] );
		$css      = self::sanitizeCss( is_string( $raw['css'] ?? null ) ? $raw['css'] : '', $can_unfiltered_html );

		return array(
			'shape'        => $shape,
			'breakpoint'   => $bp,
			'breakpointPx' => $bp_px,
			'text'         => $text,
			'flag'         => $flag,
			'hideActive'   => array_key_exists( 'hideActive', $raw ) ? (bool) $raw['hideActive'] : self::DEFAULTS['hideActive'],
			'position'     => $pos,
			'corner'       => $corner,
			'floatMobile'  => array_key_exists( 'floatMobile', $raw ) ? (bool) $raw['floatMobile'] : self::DEFAULTS['floatMobile'],
			'floatBp'      => $float_bp,
			'aspect'       => $aspect,
			'css'          => $css,
		);
	}

	/**
	 * Map a normalized config array onto Switcher::render() options.
	 *
	 * @param array<string,mixed> $cfg
	 * @return array<string,mixed>
	 */
	public static function toRenderOpts( array $cfg ): array {
		$cfg  = self::normalize( $cfg );
		$text = $cfg['text'];
		return array(
			'style'         => $cfg['shape'],
			'text'          => $text,
			'show_flags'    => 'none' === $text ? true : $cfg['flag'],
			'show_names'    => 'none' !== $text,
			'hide_active'   => $cfg['hideActive'],
			'breakpoint'    => $cfg['breakpoint'],
			'breakpoint_px' => $cfg['breakpointPx'],
			'position'      => $cfg['position'],
			'corner'        => $cfg['corner'],
			'float_mobile'  => $cfg['floatMobile'],
			'float_bp'      => $cfg['floatBp'],
			'aspect'        => $cfg['aspect'],
			'css'           => $cfg['css'],
		);
	}

	/**
	 * Sanitize CSS: allowlisted custom properties inside `.zl-switcher-nav` without
	 * `unfiltered_html`, or `<style>`/HTML/null-byte stripping up to 16 KB with it.
	 */
	public static function sanitizeCss( string $css, bool $can_unfiltered_html ): string {
		$css = str_replace( array( "\0", "\r\n", "\r" ), array( '', "\n", "\n" ), $css );
		if ( strlen( $css ) > self::CSS_MAX_BYTES ) {
			$css = substr( $css, 0, self::CSS_MAX_BYTES );
		}
		if ( '' === trim( $css ) ) {
			return '';
		}
		if ( $can_unfiltered_html ) {
			$css = (string) preg_replace( '/<!--.*?-->/s', '', $css );
			$css = (string) preg_replace( '/<\s*\/?\s*style\b[^>]*>?/i', '', $css );
			$css = (string) preg_replace( '/<\/?[a-z!][a-z0-9:_-]*(?:\s[^>]*)?>/i', '', $css );
			$css = (string) preg_replace( '/<\s*\/?\s*(?:style|script)\b/i', '', $css );
			return trim( $css );
		}
		return self::sanitizeVarBlock( $css );
	}

	/** Keep only allowlisted `--zl-switcher-*` / `--zl-flag-*` declarations in `.zl-switcher-nav`. */
	private static function sanitizeVarBlock( string $css ): string {
		if ( ! preg_match_all( '/\.zl-switcher-nav\s*\{([^}]*)\}/', $css, $blocks ) ) {
			return '';
		}
		$allowed = array_flip( self::ALLOWED_VARS );
		$vars    = array();
		foreach ( $blocks[1] as $body ) {
			$body = (string) preg_replace( '#/\*.*?\*/#s', '', $body );
			foreach ( explode( ';', $body ) as $decl ) {
				$pos = strpos( $decl, ':' );
				if ( false === $pos ) {
					continue;
				}
				$name = trim( substr( $decl, 0, $pos ) );
				$val  = trim( substr( $decl, $pos + 1 ) );
				if ( ! isset( $allowed[ $name ] ) || ! self::safeVarValue( $val ) ) {
					continue;
				}
				$vars[ $name ] = $val;
			}
		}
		if ( array() === $vars ) {
			return '';
		}
		$lines = array();
		foreach ( $vars as $name => $val ) {
			$lines[] = '  ' . $name . ': ' . $val . ';';
		}
		return ".zl-switcher-nav {\n" . implode( "\n", $lines ) . "\n}";
	}

	private static function safeVarValue( string $val ): bool {
		if ( '' === $val || strlen( $val ) > 200 ) {
			return false;
		}
		if ( 1 === preg_match( '/[\x00-\x1F\x7F;{}<>\\\\]|\/\*|\*\/|url\s*\(|expression\s*\(|@import|javascript\s*:/i', $val ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Validate a breakpoint (`px`, `em`, `rem` in 320–1440 px, or `var(--name)`).
	 *
	 * @param mixed $raw
	 * @return array{0:string,1:int}
	 */
	private static function sanitizeBreakpoint( $raw, int $fallback_px ): array {
		if ( ! is_string( $raw ) && ! is_int( $raw ) && ! is_float( $raw ) ) {
			return array( self::DEFAULTS['breakpoint'], self::DEFAULTS['breakpointPx'] );
		}
		$val = trim( (string) $raw );
		if ( 1 === preg_match( '/^\d+(?:\.\d+)?$/', $val ) ) {
			$val .= 'px';
		}
		if ( 1 === preg_match( '/^(\d+(?:\.\d+)?)(px|em|rem)$/i', $val, $m ) ) {
			$unit = strtolower( $m[2] );
			$num  = (float) $m[1];
			$px   = 'px' === $unit ? $num : $num * 16.0;
			if ( $px >= self::BP_MIN && $px <= self::BP_MAX ) {
				return array( $m[1] . $unit, (int) round( $px ) );
			}
			return array( self::DEFAULTS['breakpoint'], self::DEFAULTS['breakpointPx'] );
		}
		if ( 1 === preg_match( '/^var\((--[A-Za-z0-9_-]+)\)$/', $val, $m ) ) {
			return array( 'var(' . $m[1] . ')', $fallback_px );
		}
		return array( self::DEFAULTS['breakpoint'], self::DEFAULTS['breakpointPx'] );
	}

	/**
	 * @param mixed        $value
	 * @param list<string> $allowed
	 */
	private static function enum( $value, array $allowed, string $fallback ): string {
		$str = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		return in_array( $str, $allowed, true ) ? $str : $fallback;
	}

	/** @param mixed $value */
	private static function clampInt( $value, int $min, int $max, int $fallback ): int {
		if ( ! is_int( $value ) && ! is_float( $value ) && ! ( is_string( $value ) && is_numeric( $value ) ) ) {
			return $fallback;
		}
		return max( $min, min( $max, (int) round( (float) $value ) ) );
	}
}
