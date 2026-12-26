<?php
/**
 * Translates the STORED SEO template, before the SEO plugin expands its own %%variables%% — the layer Slim SEO
 * already gives us for free, rebuilt for the plugins that expand first and filter second.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Lang\Context;
use ZeroLingua\Translate\MetaReadGate;
use ZeroLingua\Translate\Resolver;

/** Rank Math and SEOPress expand `%%vars%%` before MetaApplier::t() sees the string, so the rendered hash misses. */
final class MetaTemplateTranslator {

	/**
	 * The latch and writer gate live in Translate\MetaReadGate (one latch, or two seams
	 * re-enter each other). These statics only forward, for MetaCollector and SiteTemplates.
	 *
	 * @template T
	 * @param callable():T $read
	 * @return T
	 */
	public static function readingSource( callable $read ) {
		return MetaReadGate::readingSource( $read );
	}

	/** @see MetaReadGate::isFrontendRead() */
	public static function isFrontendRead(): bool {
		return MetaReadGate::isFrontendRead();
	}

	/**
	 * The intercepted keys as an isset() lookup, resolved once at register().
	 *
	 * @var array<string,true>
	 */
	private array $keys = array();

	/**
	 * May an empty read fall back to SEOPress's site-wide template? Resolved once at
	 * register(), off the hot path; also the seam tests steer (constants cannot be unset).
	 */
	private bool $global_fallback = false;

	public function __construct(
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	/**
	 * Hooks nothing when the active plugin needs no help, nor in wp-admin (a performance
	 * skip). Safety is isFrontendRead(), re-asked per call: REST_REQUEST is defined later,
	 * and a Gutenberg save arrives over REST with is_admin() false.
	 */
	public function register(): void {
		if ( is_admin() ) {
			return;
		}
		// Resolved ONCE and read twice: which keys to intercept and whether an empty
		// one may fall back to a site-wide template are the same branch decision, and
		// asking activeSeoPlugin() a second time would be a second chance to disagree.
		$plugin = MetaApplier::activeSeoPlugin();
		$keys   = self::keysFor( $plugin );
		if ( ! $keys ) {
			return;
		}
		$this->keys = array_fill_keys( $keys, true );
		// Only SEOPress keeps a per-post-type template the post itself does not carry
		// (Rank Math's global titles live in a different option in a different shape,
		// and are not covered — see GlobalTemplates). Asked through owns() so the
		// collector and this filter share ONE definition of "SEOPress is serving".
		$this->global_fallback = GlobalTemplates::owns( $plugin );
		add_filter( 'get_post_metadata', array( $this, 'filter' ), 10, 3 );
	}

	/**
	 * The keys intercepted for a given plugin: the descriptor's templateMetaKeys (empty for
	 * Yoast and Slim SEO). Its own method so tests assert it without defining constants.
	 *
	 * @return string[]
	 */
	private static function keysFor( ?string $plugin ): array {
		foreach ( SeoPlugin::all() as $descriptor ) {
			if ( $descriptor->name === $plugin ) {
				return $descriptor->templateMetaKeys;
			}
		}
		return array();
	}

	/**
	 * Returns `array( $translated )`, never a bare string: get_metadata_raw() takes `[0]` under `$single`, so the
	 * array form is right for both states.
	 *
	 * @param mixed  $value     Null until some filter short-circuits the read.
	 * @param mixed  $object_id Post the meta is being read for.
	 * @param mixed  $meta_key  Empty string when every key is being read at once.
	 * @return mixed Null to let WordPress answer, or a one-element array.
	 */
	public function filter( $value, $object_id, $meta_key ) {
		if ( ! is_string( $meta_key ) || ! isset( $this->keys[ $meta_key ] ) ) {
			return $value;
		}
		// Someone else already answered this read; do not fight them.
		if ( null !== $value || MetaReadGate::readingSourceNow() ) {
			return $value;
		}
		if ( ! self::isFrontendRead() || $this->context->isDefault() ) {
			return $value;
		}
		$post_id = is_numeric( $object_id ) ? (int) $object_id : 0;
		$stored  = self::readingSource(
			static fn(): mixed => get_post_meta( $post_id, $meta_key, true )
		);
		if ( ! is_string( $stored ) || '' === $stored ) {
			// No override: the page will render the type's site-wide template, so look that up
			// (otherwise SEOPress expands its own fallback). MetaCollector hashes the same.
			$stored = $this->global_fallback ? GlobalTemplates::forPost( $post_id, $meta_key ) : '';
		}
		if ( '' === $stored ) {
			return $value;
		}
		$translated = $this->resolver->translateText( $stored, $this->context->code() );
		if ( null === $translated || $translated === $stored ) {
			return $value;
		}
		// The belt to the save-time braces (PanelRoutes refuses to STORE a translation
		// that loses a variable): this catches rows that never went through that door —
		// an import, a direct DB edit, older rows. Serving the source template is the right
		// refusal: the wrong language, instead of printing `%%sitename%%` at a reader.
		if ( ! self::variablesSurvive( $stored, $translated ) ) {
			return $value;
		}
		return array( $translated );
	}

	/**
	 * What a template variable LOOKS like — the single definition, shared by the two
	 * readers below. Both spellings, because the plugins do not agree: `%%name%%`
	 * (SEOPress, Yoast, older Rank Math) and `%name%` (current Rank Math).
	 */
	private const VAR_RE = '/%%[^%\s]+%%|%[A-Za-z][A-Za-z0-9_]*(?:\([^%()]*\))?%/';

	/**
	 * The template variables in a string, as a sorted multiset: a dropped or invented variable prints literally in
	 * the search result.
	 *
	 * @return string[]
	 */
	public static function variablesOf( string $text ): array {
		preg_match_all( self::VAR_RE, $text, $m );
		$out = $m[0];
		sort( $out );
		return $out;
	}

	/**
	 * The string with its variables removed: the prose. Shares variablesOf()'s regex so
	 * GlobalTemplates::hasProse() and the save guard never drift.
	 */
	public static function stripVariables( string $text ): string {
		return (string) preg_replace( self::VAR_RE, '', $text );
	}

	/**
	 * May $translated stand in for $source? True when the source has no variables;
	 * otherwise both must carry the same multiset (an added variable is unreviewed text).
	 */
	public static function variablesSurvive( string $source, string $translated ): bool {
		$want = self::variablesOf( $source );
		if ( array() === $want ) {
			return true;
		}
		return $want === self::variablesOf( $translated );
	}

}
