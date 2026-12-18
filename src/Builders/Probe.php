<?php
/**
 * THE BUILDER PROBE (L26722): the private Bricks, Etch and Elementor symbols each surface stands on, checked
 * only when a builder's version or ours changes (Probe::probeIfChanged()).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Builders;

use ZeroLingua\Admin\Notice;
use ZeroLingua\Bricks\Documents;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Elementor\Documents as ElementorDocuments;

final class Probe {

	/** @var array<string,mixed>|null The probe's stored surfaces turned off; null until asked. */
	private static ?array $off = null;

	/** True once run() executed in this process (tests/builder-probe-check.php). */
	private static bool $ran = false;

	/**
	 * Surface => the symbols it stands on: `Class`, `Class::$static`, `Class->$property` (for a
	 * subclass), `Class::static(n)` and `Class->method(n)` (callable with n arguments). The prefix names the builder.
	 *
	 * @var array<string,string[]>
	 */
	public const SURFACES = array(
		'bricks-elements'    => array( 'Bricks\Frontend::$elements' ),
		'bricks-loop-pages'  => array( 'Bricks\Api::$query_element_id', 'Bricks\Api::$request_data', 'Bricks\Helpers::get_element_data(2)' ),
		'bricks-templates'   => array( 'Bricks\Frontend::get_render_context(0)', 'Bricks\Database::$active_templates' ),
		'bricks-fields'      => array( 'Bricks\Integrations\Dynamic_Data\Providers::get_registered_provider(1)', 'Bricks\Query::is_any_looping(0)', 'Bricks\Query::get_loop_object_type(1)', 'Bricks\Query::get_loop_object(1)', 'Bricks\Helpers::get_queried_object(1)', 'Bricks\Helpers::parse_editor_content(1)' ),
		'bricks-excerpt'     => array( 'Bricks\Helpers::trim_words(4)' ),
		'bricks-filters'     => array( 'Bricks\Query_Filters', 'Bricks\Helpers::enabled_query_filters(0)' ),
		'bricks-switcher'    => array( 'Bricks\Element', 'Bricks\Elements::register_element(3)', 'Bricks\Element->render_attributes(1)', 'Bricks\Element->render_element_placeholder(1)', 'Bricks\Element->$settings', 'Bricks\Element->$post_id', 'Bricks\Element->$is_frontend', 'Bricks\Element->$controls', 'Bricks\Element->$icon' ),
		'bricks-loops'       => array( 'Bricks\Database::get_global_queries(0)', 'Bricks\Component_Repository::get_all(0)' ),
		'bricks-css'         => array( 'Bricks\Templates::get_template_type(1)', 'Bricks\Database::get_data(2)', self::CSS_FILES ),
		'bricks-media'       => array( 'Bricks\Helpers::resolve_attachment_id(1)' ),
		'etch-fields'        => array( 'Etch\Traits\DynamicData->get_dynamic_data(1)' ),
		'etch-switcher'      => array( 'Etch\Blocks\Global\DynamicContent\DeferredValue->__construct(1)' ),
		'etch-metabox'       => array( 'Etch\Adapters\MetaBoxDataAdapter->get_data_for_post(1)' ),
		'elementor-core'     => array( 'Elementor\Plugin::instance(0)', 'Elementor\Core\Base\Document' ),
		'elementor-switcher' => array( 'Elementor\Widget_Base', 'Elementor\Widgets_Manager->register(1)' ),
	);

	/** Loaded by Bricks only with «CSS loading: external files» (its autoloader cannot find it): asked only then. */
	public const CSS_FILES = 'Bricks\Assets_Files::generate_post_css_file(3)';

	/** Is this builder surface off because a symbol it stands on is gone? From autoloaded row: no query. */
	public static function off( string $surface ): bool {
		if ( null === self::$off ) {
			$stored    = function_exists( 'get_option' ) ? get_option( Persisted::BUILDER_PROBE ) : null;
			self::$off = is_array( $stored ) && is_array( $stored['off'] ?? null ) ? $stored['off'] : array();
		}
		return isset( self::$off[ $surface ] );
	}

	/** `init` 11: probe installed builders again only when the version key changed. */
	public static function probeIfChanged(): void {
		$etch      = defined( 'ETCH_PLUGIN_FILE' );
		$elementor = defined( 'ELEMENTOR_VERSION' );
		$bricks    = defined( 'BRICKS_VERSION' ) || ( function_exists( 'get_option' ) && 'bricks' === get_option( 'template' ) );
		if ( ( ! $etch && ! $elementor && ! $bricks ) || ( $bricks && ! defined( 'BRICKS_VERSION' ) ) ) {
			return;
		}
		$key    = self::probeKey( defined( 'BRICKS_VERSION' ) ? (string) constant( 'BRICKS_VERSION' ) : '', defined( 'BRICKS_VERSION' ) && Documents::cssFiles(), $etch ? (int) @filemtime( (string) constant( 'ETCH_PLUGIN_FILE' ) ) : 0, $elementor ? (string) constant( 'ELEMENTOR_VERSION' ) : '' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a stat, no file read.
		$stored = get_option( Persisted::BUILDER_PROBE );
		if ( ! is_array( $stored ) || ( $stored['key'] ?? null ) !== $key ) {
			self::$off = self::run( $key );
		}
		if ( is_admin() && ( self::off( '' ) || array() !== self::$off ) ) {
			add_action( 'admin_notices', array( self::class, 'notice' ) );
		}
	}

	/** What a probe is valid for: our version, Bricks + CSS mode, Etch's mtime, and Elementor's version. Pure. */
	public static function probeKey( string $bricks, bool $css_files, int $etch, string $elementor = '' ): string {
		return ZERO_LINGUA_VERSION . '|' . $bricks . ( $css_files ? '+files' : '' ) . '|' . ( $etch > 0 ? 'etch@' . $etch : '' ) . ( '' !== $elementor ? '|el@' . $elementor : '' );
	}

	/** For checks and tests: forget the memoised off-map. */
	public static function forget(): void {
		self::$off = null;
	}

	/** Whether run() executed during this request (checks). */
	public static function ran(): bool {
		return self::$ran;
	}

	/**
	 * Check every installed builder's symbols, store what is off under $key, log each surface turned
	 * off. $surfaces is SURFACES; a check passes a doctored one to simulate a symbol gone.
	 *
	 * @param array<string,string[]> $surfaces
	 * @return array<string,string[]> surface => its symbols that are gone
	 */
	public static function run( string $key, array $surfaces = self::SURFACES ): array {
		self::$ran = true;
		$installed = array(
			// Below the floor the lane is off already, and the panel says why (L13283).
			'bricks'    => defined( 'BRICKS_VERSION' ) && Documents::active() ? 'Bricks ' . BRICKS_VERSION : '',
			'etch'      => defined( 'ETCH_PLUGIN_FILE' ) ? trim( 'Etch ' . ( get_file_data( ETCH_PLUGIN_FILE, array( 'v' => 'Version' ) )['v'] ?? '' ) ) : '',
			'elementor' => defined( 'ELEMENTOR_VERSION' ) && ElementorDocuments::active() ? 'Elementor ' . (string) constant( 'ELEMENTOR_VERSION' ) : '',
		);
		$css_files = defined( 'BRICKS_VERSION' ) && Documents::cssFiles();
		$off       = array();
		foreach ( $surfaces as $surface => $symbols ) {
			$builder = $installed[ strtok( $surface, '-' ) ] ?? '';
			$gone    = '' === $builder ? array() : array_values( array_filter( self::asked( $symbols, $css_files ), static fn( string $s ): bool => ! self::holds( $s ) ) );
			if ( array() !== $gone ) {
				$off[ $surface ] = $gone;
				error_log( sprintf( '[ZeroLingua] %s no longer has %s: «%s» is off and serves its source (or its fallback) until Zerø Lingua is updated.', $builder, implode( ', ', $gone ), $surface ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a surface turned off is a defect somebody has to see.
			}
		}
		update_option( Persisted::BUILDER_PROBE, array( 'key' => $key, 'builders' => $installed, 'off' => $off ), true );
		self::$off = $off;
		return $off;
	}

	/**
	 * The symbols worth asking on this site: CSS_FILES only where Bricks loads it.
	 *
	 * @param string[] $symbols
	 * @return string[]
	 */
	public static function asked( array $symbols, bool $css_files ): array {
		return $css_files ? $symbols : array_values( array_diff( $symbols, array( self::CSS_FILES ) ) );
	}

	/** Does this symbol exist with the shape we call it with? Pure reflection, autoloading allowed. */
	public static function holds( string $symbol ): bool {
		if ( 1 !== preg_match( '/^([\w\\\\]+)(?:(::|->)(\$?)(\w+)(?:\((\d+)\))?)?$/', $symbol, $m ) || ! ( class_exists( $m[1] ) || trait_exists( $m[1] ) ) ) {
			return false;
		}
		if ( ! isset( $m[2] ) ) {
			return true;
		}
		$member = $m[4] ?? '';
		try {
			$class = new \ReflectionClass( $m[1] );
			if ( '$' === ( $m[3] ?? '' ) ) {
				$property = $class->getProperty( $member );
				return '::' === $m[2] ? $property->isStatic() && $property->isPublic() : ! $property->isStatic() && ! $property->isPrivate();
			}
			$method = $class->getMethod( $member );
		} catch ( \ReflectionException $e ) {
			return false;
		}
		$n      = (int) ( $m[5] ?? 0 );
		$static = '::' === $m[2];
		return $static === $method->isStatic() && ( $method->isPublic() || $class->isTrait() )
			&& $method->getNumberOfRequiredParameters() <= $n && ( $method->isVariadic() || $method->getNumberOfParameters() >= $n );
	}

	/** What an owner reads for each surface; '' = its fallback serves the same page, the log is enough. */
	private static function label( string $surface ): string {
		return match ( $surface ) {
			'bricks-elements'  => __( 'translating the text of Bricks elements', 'zero-lingua' ),
			'bricks-templates' => __( 'reaching Bricks templates from the translation bar', 'zero-lingua' ),
			'bricks-fields'    => __( 'translating custom-field values', 'zero-lingua' ),
			'bricks-excerpt'   => __( 'translating trimmed excerpts', 'zero-lingua' ),
			'bricks-filters'   => __( 'collecting new filter labels', 'zero-lingua' ),
			'bricks-switcher'    => __( 'the Language switcher element', 'zero-lingua' ),
			'etch-fields'        => __( 'collecting new custom-field texts of Etch pages', 'zero-lingua' ),
			'elementor-core'     => __( 'translating the text of Elementor widgets', 'zero-lingua' ),
			'elementor-switcher' => __( 'the Elementor Language switcher widget', 'zero-lingua' ),
			default              => '',
		};
	}

	/**
	 * The sentence, plain text, or '' when nothing an owner would miss is off.
	 *
	 * @param array<string,mixed>  $off      surface => symbols gone
	 * @param array<string,string> $builders builder => its name and version, «Bricks 2.5.0»
	 */
	public static function text( array $off, array $builders ): string {
		$by = array();
		foreach ( array_keys( $off ) as $surface ) {
			if ( '' !== self::label( (string) $surface ) ) {
				$by[ strtok( (string) $surface, '-' ) ][] = self::label( (string) $surface );
			}
		}
		$out = array();
		foreach ( $by as $builder => $labels ) {
			$out[] = sprintf(
				/* translators: 1: the builder and its version, «Bricks 2.5.0», 2: what was paused, a list. */
				__( 'The update to %1$s changed something Zerø Lingua relies on, so this is paused: %2$s. Everything else is still translated, and updating Zerø Lingua brings it back.', 'zero-lingua' ),
				(string) ( $builders[ $builder ] ?? ucfirst( (string) $builder ) ),
				implode( '; ', $labels )
			);
		}
		return implode( ' ', $out );
	}

	/** admin_notices, hooked only while something is off (Documents::probeIfChanged()). */
	public static function notice(): void {
		$stored   = get_option( Persisted::BUILDER_PROBE );
		$off      = is_array( $stored ) && is_array( $stored['off'] ?? null ) ? $stored['off'] : array();
		$builders = array();
		if ( is_array( $stored ) && is_array( $stored['builders'] ?? null ) ) {
			foreach ( $stored['builders'] as $bk => $bv ) {
				if ( is_string( $bk ) && is_scalar( $bv ) ) {
					$builders[ $bk ] = (string) $bv;
				}
			}
		}
		$text = self::text( $off, $builders );
		$key  = is_array( $stored ) && is_scalar( $stored['key'] ?? null ) ? (string) $stored['key'] : '';
		$said = $key . '|' . implode( ',', array_keys( $off ) );
		if ( '' === $text || ! current_user_can( 'manage_options' ) || Notice::dismissed( 'builders', $said ) ) {
			return;
		}
		echo Notice::html( 'notice-warning zl-builder-notice', esc_html( $text ), '', Notice::dismissUrl( 'builders', $said ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html() and here.
	}
}
