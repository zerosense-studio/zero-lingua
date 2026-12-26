<?php
/**
 * Site name + tagline (blogname / blogdescription): register as source strings
 * and translate on the frontend. Covers the document <title>, bloginfo(), etc.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Context;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Store\Producer;

final class SiteStrings {

	/** Option holding the last-collected hash set, so an unchanged admin load skips writes. */
	private const STAMP = Persisted::SITESTRINGS_STAMP;

	/** Re-entrancy counter for reading raw source blogname/blogdescription while translating. */
	private static int $raw_depth = 0;

	/**
	 * Run $fn without translating blogname/blogdescription.
	 *
	 * @template T
	 * @param callable():T $fn
	 * @return T
	 */
	public static function readingSource( callable $fn ) {
		++self::$raw_depth;
		try {
			return $fn();
		} finally {
			--self::$raw_depth;
		}
	}

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	public function registerCollector(): void {
		if ( ! wp_doing_ajax() ) {
			add_action( 'admin_init', array( $this, 'collect' ) );
		}
		add_action( 'update_option_blogname', array( $this, 'collect' ) );
		add_action( 'update_option_blogdescription', array( $this, 'collect' ) );
		add_action( 'update_option_site_logo', array( $this, 'collectWithLogo' ) );
		add_action( 'add_option_site_logo', array( $this, 'collectWithLogo' ) );
	}

	public function collectWithLogo(): void {
		$this->collect( true );
	}

	public function registerApplier(): void {
		add_filter( 'option_blogname', array( $this, 'translate' ) );
		add_filter( 'option_blogdescription', array( $this, 'translate' ) );
	}

	public function collect( bool $force_logo = false ): void {
		// AT SOURCE, or the collector eats its own output: a settings write made while translating
		// (REST under /es/wp-json/, a language switch) would register the other option's translation
		// as a SOURCE row (tests/weak-gate-write-back-check.php).
		$values = $this->context->atSource( static fn(): array => array( get_option( 'blogname' ), get_option( 'blogdescription' ) ) );
		$pairs  = array();
		foreach ( $values as $value ) {
			$unit = $this->extractor->unit( is_scalar( $value ) ? (string) $value : '' );
			if ( $unit ) {
				$pairs[ (string) $unit['hash'] ] = (string) $unit['skeleton'];
			}
		}
		// Site logo (core/site-logo & custom_logo) as canonical image URL, site-global.
		// Avoid lone DB reads on admin_init: get_theme_mod('custom_logo') triggers WP's
		// _override_custom_logo_theme_mod() which queries non-autoloaded `site_logo`.
		$has_logo_opt = $force_logo || ( function_exists( 'wp_load_alloptions' ) && array_key_exists( 'site_logo', wp_load_alloptions() ) );
		$logo_id      = (int) $this->context->atSource(
			static function () use ( $has_logo_opt ): int {
				$raw_logo = $has_logo_opt ? get_option( 'site_logo' ) : 0;
				$id       = is_numeric( $raw_logo ) ? (int) $raw_logo : 0;
				if ( $id > 0 ) {
					return $id;
				}
				$mods = function_exists( 'get_theme_mods' ) ? get_theme_mods() : array();
				return is_array( $mods ) && isset( $mods['custom_logo'] ) ? (int) $mods['custom_logo'] : 0;
			}
		);
		if ( $logo_id > 0 ) {
			$logo_url  = ( new MediaLibrary() )->urlFor( $logo_id );
			$logo_unit = '' !== $logo_url ? $this->extractor->unit( $logo_url, true ) : null;
			if ( $logo_unit ) {
				$pairs[ (string) $logo_unit['hash'] ] = (string) $logo_unit['skeleton'];
			}
		}
		// Skip the writes when unchanged: this runs on every wp-admin load, and
		// re-upserting the same two source rows each time is pure write churn.
		$hashes = array_keys( $pairs );
		sort( $hashes );
		$stamp = get_option( self::STAMP );
		if ( is_array( $stamp ) ) {
			sort( $stamp );
			if ( $hashes === $stamp ) {
				return;
			}
		}
		foreach ( $pairs as $hash => $skeleton ) {
			// Site-global: the site name / tagline is the most site-wide string there
			// is. Editor tier to approve. See L26343.
			$this->tm->sources()->upsertSource( $hash, $skeleton, true, Producer::SITE );
		}
		update_option( self::STAMP, $hashes, false );
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public function translate( $value ) {
		if ( self::$raw_depth > 0 || ! $this->context->translating() || ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		$this->prime();
		return $this->resolver->translateText( $value, $this->context->code(), false, false, null, true ) ?? $value;
	}

	/** @var array<string,true> languages whose two strings were primed this request. */
	private array $primed = array();

	/**
	 * Both strings in ONE query, the first time either is read in a language: every
	 * page reads the name (the document title) and the tagline. The values are read AT
	 * SOURCE, as collect() reads them — their raw autoloaded options, no query.
	 */
	private function prime(): void {
		$lang = $this->context->code();
		if ( isset( $this->primed[ $lang ] ) ) {
			return;
		}
		$this->primed[ $lang ] = true;
		$units                 = array();
		foreach ( $this->context->atSource( static fn(): array => array( get_option( 'blogname' ), get_option( 'blogdescription' ) ) ) as $value ) {
			$unit = $this->extractor->unit( is_scalar( $value ) ? (string) $value : '' );
			if ( $unit ) {
				$units[ (string) $unit['hash'] ] = (string) $unit['skeleton'];
			}
		}
		$this->tm->primer()->prime( array_keys( $units ), $lang, array_values( $units ) );
	}
}
