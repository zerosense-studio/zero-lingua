<?php
/**
 * Safe discovery and mutation for Settings -> Content -> plugin option texts (`SiteOptions::optionTexts()`).
 * Rejects core, internal, and secret/credential option names and leaf keys at both discovery and save time.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Frontend\OptionTexts;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\MetaReadGate;

final class OptionTextChoices {

	private const MAX_DEPTH   = 3;
	private const MAX_CHOICES = 200;

	/** Core and already-handled options that must never enter `option_texts`. */
	private const FORBIDDEN_EXACT = array(
		'active_plugins',
		'active_sitewide_plugins',
		'recently_activated',
		'uninstall_plugins',
		'auto_update_plugins',
		'auto_update_themes',
		'siteurl',
		'home',
		'blogname',
		'blogdescription',
		'users_can_register',
		'admin_email',
		'new_admin_email',
		'default_role',
		'cron',
		'doing_cron',
		'rewrite_rules',
		'permalink_structure',
		'category_base',
		'tag_base',
		'wplang',
		'template',
		'stylesheet',
		'current_theme',
		'sidebars_widgets',
		'can_compress_scripts',
		'db_version',
		'initial_db_version',
		'db_upgraded',
		'html_type',
		'blog_charset',
		'upload_path',
		'upload_url_path',
		'uploads_use_yearmonth_folders',
		'mailserver_url',
		'mailserver_login',
		'mailserver_pass',
		'mailserver_port',
		'recovery_mode_email_last_sent',
		'site_icon',
		'site_logo',
		'page_on_front',
		'page_for_posts',
		'show_on_front',
		'posts_per_page',
		'default_category',
		'sticky_posts',
		'etch_loops',
		'surecookie_settings',
		'seopress_titles_option_name',
		'wpseo_titles',
		'rank-math-options-titles',
		'slim_seo',
	);

	private const GENERIC_TOKENS = array(
		'wp',
		'wordpress',
		'woo',
		'woocommerce',
		'plugin',
		'plugins',
		'custom',
		'simple',
		'easy',
		'free',
		'pro',
		'core',
		'main',
		'site',
		'post',
		'page',
		'user',
		'admin',
	);

	/** Sensitive pattern rejected on both option names and nested array keys. */
	private const SENSITIVE_RE = '/(?:key|secret|token|password|passwd|passphrase|pwd|jwt|dsn|auth|salt|nonce|credential|oauth|license|licence|session|private|webhook|signing|signature|cipher|encrypt|encryption|bearer|client[-_]?id|cookie|(?:^|[^a-z]|db|smtp|user|admin|ftp|mail|api|redis|proxy)pass(?![a-z])|(?<![a-z])(?:sig|sid|pat)(?![a-z]))/';

	public static function isSensitiveKey( string $key ): bool {
		$norm = strtolower( (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', trim( $key ) ) );
		return '' !== $norm && 1 === preg_match( self::SENSITIVE_RE, $norm );
	}

	/** Whether `$option` is safe to expose or store in `SiteOptions::optionTexts()`. */
	public static function isAllowedOption( string $option ): bool {
		$option = trim( $option );
		if ( '' === $option || strlen( $option ) > 191 || 1 !== preg_match( '/^[A-Za-z0-9_.\-]+$/', $option ) ) {
			return false;
		}
		if ( str_starts_with( $option, '_' ) ) {
			return false;
		}
		$lower = strtolower( $option );
		if ( in_array( $lower, self::FORBIDDEN_EXACT, true ) ) {
			return false;
		}
		foreach ( array( 'zl_', 'zero_lingua', 'zs_lxe_', 'transient_', 'site_transient_', 'theme_mods_' ) as $prefix ) {
			if ( str_starts_with( $lower, $prefix ) ) {
				return false;
			}
		}
		if ( 1 === preg_match( '/(^|_)(user_roles|capabilities)$/i', $option ) ) {
			return false;
		}
		return ! self::isSensitiveKey( $option );
	}

	/** Whether a nested array key inside an option may be exposed or translated. */
	public static function isAllowedLeafKey( string $key ): bool {
		$key = trim( $key );
		if ( '' === $key || strlen( $key ) > 120 || 1 === preg_match( '/[\x00-\x1F]/', $key ) ) {
			return false;
		}
		return ! self::isSensitiveKey( $key );
	}

	/**
	 * Current configured `SiteOptions::optionTexts()` formatted as UI rows.
	 *
	 * @return list<array{option:string,path:string,keys:list<string>,displayPath:string,kind:string}>
	 */
	public static function configured(): array {
		$out = array();
		foreach ( SiteOptions::optionTexts() as $option => $by_path ) {
			foreach ( $by_path as $path => $kind ) {
				$keys  = OptionTexts::keys( (string) $path );
				$out[] = array(
					'option'      => $option,
					'path'        => (string) $path,
					'keys'        => $keys,
					'displayPath' => implode( '.', $keys ),
					'kind'        => $kind,
				);
			}
		}
		return $out;
	}

	/**
	 * Candidate translatable text/URL options discovered safely from active plugins.
	 *
	 * @return list<array{option:string,plugin:string,path:string,keys:list<string>,displayPath:string,kind:string,sample:string,configured:bool}>
	 */
	public static function choices(): array {
		$prefixes = self::activePluginPrefixes();
		if ( array() === $prefixes ) {
			return array();
		}
		$all_options = function_exists( 'wp_load_alloptions' ) ? wp_load_alloptions() : array();
		if ( ! is_array( $all_options ) || array() === $all_options ) {
			return array();
		}
		$configured = SiteOptions::optionTexts();
		$found      = array();

		foreach ( $all_options as $raw_name => $raw_val ) {
			$option = (string) $raw_name;
			if ( ! self::isAllowedOption( $option ) ) {
				continue;
			}
			$plugin = self::matchPluginLabel( $option, $prefixes );
			if ( null === $plugin ) {
				continue;
			}
			if ( is_string( $raw_val ) && ( function_exists( 'is_serialized' ) ? is_serialized( $raw_val ) : 1 === preg_match( '/^(?:[aObisC]:\d+:|d:[^;]+;|N;)/', trim( $raw_val ) ) ) ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- safe read without instantiating classes.
				$val = @unserialize( trim( $raw_val ), array( 'allowed_classes' => false ) );
			} else {
				$val = $raw_val;
			}
			if ( is_object( $val ) ) {
				continue;
			}
			self::collectOptionLeaves( $option, $plugin, $val, array(), $configured, $found );
			if ( count( $found ) >= self::MAX_CHOICES ) {
				break;
			}
		}

		usort(
			$found,
			static fn( array $a, array $b ): int => strcasecmp( $a['plugin'], $b['plugin'] )
				?: strcasecmp( $a['option'], $b['option'] )
				?: strcasecmp( $a['displayPath'], $b['displayPath'] )
		);
		return array_slice( $found, 0, self::MAX_CHOICES );
	}

	/**
	 * Apply an add / remove / set mutation to `SiteOptions::optionTexts()`, rejecting unsafe keys.
	 *
	 * @param array<string,mixed> $params
	 * @return array<string,array<string,string>>|\WP_Error Updated `option_texts` map or error.
	 */
	public static function mutate( array $params, ?TranslationMemory $tm = null ) {
		$current = SiteOptions::optionTexts();
		if ( array_key_exists( 'action', $params ) && null !== $params['action'] && ! is_scalar( $params['action'] ) ) {
			return new \WP_Error( 'invalid_action', __( 'Action must be add, remove, or set.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$action = isset( $params['action'] ) && is_scalar( $params['action'] ) ? strtolower( trim( (string) $params['action'] ) ) : '';
		if ( '' === $action ) {
			if ( ! empty( $params['remove'] ) ) {
				$action = 'remove';
			} elseif ( isset( $params['entries'] ) || isset( $params['optionTexts'] ) ) {
				$action = 'set';
			} else {
				$action = 'add';
			}
		}

		if ( 'set' === $action ) {
			$next = self::buildFullMap( $params );
			if ( is_wp_error( $next ) ) {
				return $next;
			}
			SiteOptions::saveOptionTexts( $next );
			self::stampConfiguredTexts( $next, $tm );
			return SiteOptions::optionTexts();
		}

		if ( array_key_exists( 'option', $params ) && null !== $params['option'] && ! is_scalar( $params['option'] ) ) {
			return new \WP_Error( 'invalid_option', __( 'Option name must be a string.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$option = isset( $params['option'] ) && is_scalar( $params['option'] ) ? trim( (string) $params['option'] ) : '';
		if ( ! self::isAllowedOption( $option ) ) {
			return self::forbiddenError();
		}

		$has_path = array_key_exists( 'keys', $params ) || ( array_key_exists( 'path', $params ) && null !== $params['path'] );
		$path     = $has_path ? self::normalizePath( $params['keys'] ?? null, $params['path'] ?? '' ) : '';
		if ( is_wp_error( $path ) ) {
			return $path;
		}

		if ( 'remove' === $action ) {
			if ( ! empty( $params['all'] ) || ( ! $has_path && ! isset( $current[ $option ][''] ) ) ) {
				unset( $current[ $option ] );
			} else {
				unset( $current[ $option ][ $path ] );
				if ( empty( $current[ $option ] ) ) {
					unset( $current[ $option ] );
				}
			}
			SiteOptions::saveOptionTexts( $current );
			return SiteOptions::optionTexts();
		}

		if ( 'add' !== $action ) {
			return new \WP_Error( 'invalid_action', __( 'Action must be add, remove, or set.', 'zero-lingua' ), array( 'status' => 400 ) );
		}

		if ( array_key_exists( 'kind', $params ) && null !== $params['kind'] && ! is_scalar( $params['kind'] ) ) {
			return new \WP_Error( 'invalid_kind', __( 'Option text kind must be t (text) or u (URL).', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$kind = self::normalizeKind( isset( $params['kind'] ) && is_scalar( $params['kind'] ) ? (string) $params['kind'] : 't' );
		if ( null === $kind ) {
			return new \WP_Error( 'invalid_kind', __( 'Option text kind must be t (text) or u (URL).', 'zero-lingua' ), array( 'status' => 400 ) );
		}

		$current[ $option ][ $path ] = $kind;
		SiteOptions::saveOptionTexts( $current );
		if ( OptionTexts::TEXT === $kind ) {
			self::stampConfiguredTexts( array( $option => array( $path => $kind ) ), $tm );
		}
		return SiteOptions::optionTexts();
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,array<string,string>>|\WP_Error
	 */
	private static function buildFullMap( array $params ) {
		$next = array();
		if ( array_key_exists( 'entries', $params ) ) {
			if ( ! is_array( $params['entries'] ) ) {
				return new \WP_Error( 'invalid_entry', __( 'Option text entries must be an array.', 'zero-lingua' ), array( 'status' => 400 ) );
			}
			foreach ( $params['entries'] as $entry ) {
				if ( ! is_array( $entry ) ) {
					return new \WP_Error( 'invalid_entry', __( 'Each option text entry must be an object.', 'zero-lingua' ), array( 'status' => 400 ) );
				}
				if ( array_key_exists( 'option', $entry ) && null !== $entry['option'] && ! is_scalar( $entry['option'] ) ) {
					return new \WP_Error( 'invalid_option', __( 'Option name must be a string.', 'zero-lingua' ), array( 'status' => 400 ) );
				}
				$opt = trim( (string) ( $entry['option'] ?? '' ) );
				if ( ! self::isAllowedOption( $opt ) ) {
					return self::forbiddenError();
				}
				$path = self::normalizePath( $entry['keys'] ?? null, $entry['path'] ?? '' );
				if ( is_wp_error( $path ) ) {
					return $path;
				}
				if ( array_key_exists( 'kind', $entry ) && null !== $entry['kind'] && ! is_scalar( $entry['kind'] ) ) {
					return new \WP_Error( 'invalid_kind', __( 'Option text kind must be t (text) or u (URL).', 'zero-lingua' ), array( 'status' => 400 ) );
				}
				$kind = self::normalizeKind( (string) ( $entry['kind'] ?? 't' ) );
				if ( null === $kind ) {
					return new \WP_Error( 'invalid_kind', __( 'Option text kind must be t (text) or u (URL).', 'zero-lingua' ), array( 'status' => 400 ) );
				}
				$next[ $opt ][ $path ] = $kind;
			}
			return $next;
		}

		if ( array_key_exists( 'optionTexts', $params ) && ! is_array( $params['optionTexts'] ) ) {
			return new \WP_Error( 'invalid_entry', __( 'Option texts map must be an object.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$map = is_array( $params['optionTexts'] ?? null ) ? $params['optionTexts'] : array();
		foreach ( $map as $raw_opt => $by_path ) {
			$opt = trim( (string) $raw_opt );
			if ( ! self::isAllowedOption( $opt ) || ! is_array( $by_path ) ) {
				return self::forbiddenError();
			}
			foreach ( $by_path as $raw_path => $raw_kind ) {
				$path = self::normalizePath( null, (string) $raw_path );
				if ( is_wp_error( $path ) ) {
					return $path;
				}
				if ( ! is_scalar( $raw_kind ) ) {
					return new \WP_Error( 'invalid_kind', __( 'Option text kind must be t (text) or u (URL).', 'zero-lingua' ), array( 'status' => 400 ) );
				}
				$kind = self::normalizeKind( (string) $raw_kind );
				if ( null === $kind ) {
					return new \WP_Error( 'invalid_kind', __( 'Option text kind must be t (text) or u (URL).', 'zero-lingua' ), array( 'status' => 400 ) );
				}
				$next[ $opt ][ $path ] = $kind;
			}
		}
		return $next;
	}

	/**
	 * @param mixed $keys
	 * @param mixed $raw_path
	 * @return string|\WP_Error
	 */
	private static function normalizePath( $keys, $raw_path ) {
		$parts = array();
		if ( null !== $keys ) {
			if ( ! is_array( $keys ) ) {
				return new \WP_Error( 'invalid_path', __( 'Option path keys must be an array.', 'zero-lingua' ), array( 'status' => 400 ) );
			}
			foreach ( $keys as $seg ) {
				if ( ! is_scalar( $seg ) ) {
					return new \WP_Error( 'invalid_path', __( 'Option path keys must be strings.', 'zero-lingua' ), array( 'status' => 400 ) );
				}
				$parts[] = trim( (string) $seg );
			}
		} else {
			if ( null !== $raw_path && ! is_scalar( $raw_path ) ) {
				return new \WP_Error( 'invalid_path', __( 'Option path must be a string.', 'zero-lingua' ), array( 'status' => 400 ) );
			}
			$str = trim( (string) ( $raw_path ?? '' ) );
			if ( '' !== $str ) {
				$parts = str_contains( $str, OptionTexts::SEPARATOR )
					? explode( OptionTexts::SEPARATOR, $str )
					: explode( '.', $str );
			}
		}
		if ( count( $parts ) > self::MAX_DEPTH + 1 ) {
			return new \WP_Error( 'invalid_path', __( 'Option path exceeds maximum nesting depth.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		foreach ( $parts as $seg ) {
			if ( self::isSensitiveKey( $seg ) || ! self::isAllowedLeafKey( $seg ) ) {
				return self::forbiddenError();
			}
		}
		return implode( OptionTexts::SEPARATOR, $parts );
	}

	private static function normalizeKind( string $raw ): ?string {
		return match ( strtolower( trim( $raw ) ) ) {
			't', 'text' => OptionTexts::TEXT,
			'u', 'url'  => OptionTexts::URL,
			default     => null,
		};
	}

	private static function forbiddenError(): \WP_Error {
		return new \WP_Error(
			'forbidden_option',
			__( 'That option key cannot be registered for translation.', 'zero-lingua' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * @param array<string,array<string,string>> $paths
	 */
	private static function stampConfiguredTexts( array $paths, ?TranslationMemory $tm ): void {
		if ( null === $tm || array() === $paths ) {
			return;
		}
		$hasher = new Hasher();
		foreach ( $paths as $option => $by_path ) {
			$opt = (string) $option;
			if ( ! self::isAllowedOption( $opt ) || self::isSensitiveKey( $opt ) ) {
				continue;
			}
			$value = MetaReadGate::readingSource( static fn() => get_option( $opt ) );
			foreach ( $by_path as $path => $kind ) {
				if ( OptionTexts::TEXT !== $kind ) {
					continue;
				}
				$segs    = OptionTexts::keys( (string) $path );
				$blocked = false;
				foreach ( $segs as $seg ) {
					if ( self::isSensitiveKey( $seg ) || ! self::isAllowedLeafKey( $seg ) ) {
						$blocked = true;
						break;
					}
				}
				if ( $blocked ) {
					continue;
				}
				$leaf = OptionTexts::dig( $value, $segs );
				if ( ! is_string( $leaf ) || '' === trim( $leaf ) ) {
					continue;
				}
				[ $skeleton ] = $hasher->skeleton( $leaf );
				if ( '' !== $hasher->stripTokens( $skeleton ) ) {
					$tm->sources()->upsertSource( $hasher->hash( $skeleton ), $skeleton, true, Producer::OPTION );
				}
			}
		}
	}

	/** @return array<string,string> lowercase prefix => human plugin label */
	private static function activePluginPrefixes(): array {
		$files = array();
		$site  = get_option( 'active_plugins', array() );
		if ( is_array( $site ) ) {
			$files = array_merge( $files, $site );
		}
		if ( is_multisite() ) {
			$net = get_site_option( 'active_sitewide_plugins', array() );
			if ( is_array( $net ) ) {
				$files = array_merge( $files, array_keys( $net ) );
			}
		}
		$out = array();
		foreach ( $files as $plugin_file ) {
			$slug = strtolower( trim( explode( '/', (string) $plugin_file, 2 )[0] ) );
			$slug = (string) preg_replace( '/\.php$/i', '', $slug );
			if ( '' === $slug || 'zero-lingua' === $slug ) {
				continue;
			}
			$label = ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );
			$norm  = str_replace( '-', '_', $slug );
			if ( strlen( $norm ) >= 3 && ! in_array( $norm, self::GENERIC_TOKENS, true ) ) {
				$out[ $norm ] = $label;
				$out[ $slug ] = $label;
			}
			$head = explode( '_', $norm, 2 )[0];
			if ( strlen( $head ) >= 4 && ! in_array( $head, self::GENERIC_TOKENS, true ) ) {
				$out[ $head ] ??= $label;
			}
		}
		uksort( $out, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		return $out;
	}

	/** @param array<string,string> $prefixes */
	private static function matchPluginLabel( string $option, array $prefixes ): ?string {
		$lower = strtolower( $option );
		foreach ( $prefixes as $prefix => $label ) {
			if ( $lower === $prefix || str_starts_with( $lower, $prefix . '_' ) || str_starts_with( $lower, $prefix . '-' ) ) {
				return $label;
			}
		}
		return null;
	}

	/**
	 * @param mixed                                       $val
	 * @param list<string>                                $keys
	 * @param array<string,array<string,string>>          $configured
	 * @param list<array<string,mixed>>                   $found
	 */
	private static function collectOptionLeaves( string $option, string $plugin, $val, array $keys, array $configured, array &$found ): void {
		if ( count( $found ) >= self::MAX_CHOICES ) {
			return;
		}
		if ( is_string( $val ) ) {
			$kind = self::classifyLeafValue( $val );
			if ( null === $kind ) {
				return;
			}
			$path    = implode( OptionTexts::SEPARATOR, $keys );
			$found[] = array(
				'option'      => $option,
				'plugin'      => $plugin,
				'path'        => $path,
				'keys'        => $keys,
				'displayPath' => implode( '.', $keys ),
				'kind'        => $kind,
				'sample'      => mb_substr( trim( wp_strip_all_tags( $val ) ), 0, 80 ),
				'configured'  => isset( $configured[ $option ][ $path ] ),
			);
			return;
		}
		if ( ! is_array( $val ) || count( $keys ) >= self::MAX_DEPTH ) {
			return;
		}
		foreach ( $val as $k => $child ) {
			$seg = (string) $k;
			if ( ! self::isAllowedLeafKey( $seg ) ) {
				continue;
			}
			self::collectOptionLeaves( $option, $plugin, $child, array_merge( $keys, array( $seg ) ), $configured, $found );
			if ( count( $found ) >= self::MAX_CHOICES ) {
				break;
			}
		}
	}

	private static function classifyLeafValue( string $val ): ?string {
		$trimmed = trim( $val );
		$len     = mb_strlen( $trimmed );
		if ( $len < 2 || $len > 500 || 1 === preg_match( '/^(?:[adObisC]:\d+:|N;)/', $trimmed ) ) {
			return null;
		}
		if ( str_starts_with( $trimmed, '{' ) || str_starts_with( $trimmed, '[' ) || false !== filter_var( $trimmed, FILTER_VALIDATE_EMAIL ) ) {
			return null;
		}
		if ( 1 === preg_match( '/^(?:sk[-_]|pk_|rk_|whsec_|AIza|AKIA|ASIA|SG\.|EAA|gh[pousr]_|xox[baprs]-|glpat-)/', $trimmed ) ) {
			return null;
		}
		if ( ( str_starts_with( $trimmed, '/' ) && ! str_starts_with( $trimmed, '//' ) && 1 === preg_match( '#^/[A-Za-z0-9/_.\-]+$#', $trimmed ) )
			|| ( str_contains( $trimmed, '://' ) && HomeUrl::owns( $trimmed ) ) ) {
			return OptionTexts::URL;
		}
		if ( str_contains( $trimmed, '://' ) || 1 === preg_match( '/^[0-9a-f]{24,}$/i', $trimmed ) ) {
			return null;
		}
		if ( ! str_contains( $trimmed, ' ' ) && strlen( $trimmed ) >= 16 && 1 === preg_match( '/^[A-Za-z0-9+_.:\/@=!$-]+$/', $trimmed ) && 1 === preg_match( '/[0-9+_.:\/@=!$-]|[a-z][A-Z]/', $trimmed ) ) {
			return null;
		}
		if ( 1 !== preg_match( '/\p{L}{2,}/u', $trimmed ) ) {
			return null;
		}
		if ( ! str_contains( $trimmed, ' ' ) && 1 !== preg_match( '/^\p{Lu}/u', $trimmed ) && 1 !== preg_match( '/[^\x00-\x7F]/', $trimmed ) ) {
			return null;
		}
		return OptionTexts::TEXT;
	}
}
