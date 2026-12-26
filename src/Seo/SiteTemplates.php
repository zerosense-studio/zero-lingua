<?php
/**
 * SEOPress's site-wide templates for archives, home, search and 404 (no post to hang on): collected as site
 * strings (Producer::SEO) and served by translating inside the option read.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Lang\Context;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Resolver;

final class SiteTemplates {

	/**
	 * Has this request finished ROUTING and started RENDERING? Same contract, same
	 * hook and same priority as Routing\HomeUrl::arm(): behind core's redirects,
	 * behind every init-time writer, before the template.
	 */
	private bool $armed = false;

	/**
	 * Resolved once, at registration: does SEOPress serve SEO here? Reads a
	 * constant that a test process cannot unset, so — like MetaTemplateTranslator's
	 * $global_fallback — it lives in a property the tests can steer.
	 */
	private bool $active = false;

	/**
	 * source template => what this request served for it. The belt reads it backwards: a leaf arriving in a WRITE
	 * that equals a served translation is put back to its source.
	 *
	 * @var array<string,string>
	 */
	private array $served = array();

	/**
	 * The last option array translated and its answer, so SEOPress's dozens of getOption() calls per request pay
	 * for one walk. The option cannot change within a request without update_option() — which the belt sees.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $memo_source = null;

	/** @var array<string,mixed>|null */
	private ?array $memo_answer = null;

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	/** The collector half. */
	public function registerCollector(): void {
		$this->active = GlobalTemplates::owns( MetaApplier::activeSeoPlugin() );
		if ( ! $this->active ) {
			return;
		}
		if ( ! wp_doing_ajax() ) {
			add_action( 'admin_init', array( $this, 'collect' ) );
		}
		add_action( 'update_option_' . GlobalTemplates::OPTION, array( $this, 'collect' ) );
	}

	/**
	 * The serving half: option filter, arming point, belt. No is_admin() gate: translate()
	 * refuses all but an armed front-end read, and arm() fires only on `template_redirect`.
	 */
	public function registerApplier(): void {
		$this->active = GlobalTemplates::owns( MetaApplier::activeSeoPlugin() );
		if ( ! $this->active ) {
			return;
		}
		add_action( 'template_redirect', array( $this, 'arm' ), 100 );
		add_filter( 'option_' . GlobalTemplates::OPTION, array( $this, 'translate' ) );
		add_filter( 'pre_update_option_' . GlobalTemplates::OPTION, array( $this, 'restoreSources' ), 10, 2 );
	}

	public function arm(): void {
		$this->armed = true;
	}

	/** Registers every site-wide template as a site-global source. */
	public function collect(): void {
		if ( ! $this->active ) {
			return;
		}
		$this->tm->sources()->primeSourceRows( GlobalTemplates::sourceHashes( $this->extractor ) );
		foreach ( GlobalTemplates::sitewide() as $template ) {
			$unit = $this->extractor->unit( $template );
			if ( $unit && ! $this->tm->sources()->sourceRowHolds( (string) $unit['hash'], (string) $unit['skeleton'], true, Producer::SEO ) ) {
				$this->tm->sources()->upsertSource( (string) $unit['hash'], (string) $unit['skeleton'], true, Producer::SEO );
			}
		}
	}

	/**
	 * The option, with every site-wide template translated for the language being
	 * served — or untouched, for every request that is not a rendering one.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public function translate( $value ) {
		if ( ! is_array( $value ) || ! $this->serving() ) {
			return $value;
		}
		if ( null !== $this->memo_source && $this->memo_source === $value ) {
			return $this->memo_answer;
		}
		$lang = $this->context->code();
		// EVERY TEMPLATE IN ONE READ, then the walk: otherwise each leaf is a cold lookup of
		// its own, which PrimeList cannot learn (no page key) and nothing else primes (no
		// post owns these rows). primeTexts() keys by the same Extractor::unit() hash
		// translateText() asks, under the same serving rules, as JsonLd primes its graph.
		$leaves = array();
		GlobalTemplates::translateSitewide(
			$value,
			static function ( string $template ) use ( &$leaves ): ?string {
				$leaves[] = $template;
				return null;
			}
		);
		$this->resolver->primeTexts( $leaves, $lang );
		$answer = GlobalTemplates::translateSitewide(
			$value,
			function ( string $template ) use ( $lang ): ?string {
				$translated = $this->resolver->translateText( $template, $lang, false, false, null, true );
				if ( null === $translated || '' === $translated || $translated === $template ) {
					return null;
				}
				// The same refusal MetaTemplateTranslator makes for the per-post templates:
				// SEOPress prints an unknown or missing variable LITERALLY, and nothing
				// would go red.
				if ( ! MetaTemplateTranslator::variablesSurvive( $template, $translated ) ) {
					return null;
				}
				$this->served[ $template ] = $translated;
				return $translated;
			}
		);
		$this->memo_source = $value;
		$this->memo_answer = $answer;
		return $answer;
	}

	/**
	 * The belt: a value about to be WRITTEN to the option, with every leaf that carries a translation this request
	 * served put back to its source.
	 *
	 * @param mixed $value
	 * @param mixed $old_value Unused; WordPress passes it, the belt does not need it.
	 * @return mixed
	 */
	public function restoreSources( $value, $old_value = null ) {
		unset( $old_value );
		if ( ! is_array( $value ) || array() === $this->served ) {
			return $value;
		}
		$sources = array_flip( $this->served ); // translation => source
		return GlobalTemplates::translateSitewide(
			$value,
			static fn( string $leaf ): ?string => $sources[ $leaf ] ?? null
		);
	}

	/**
	 * Is this a request whose option reads may be answered with translations? All
	 * three of the answers to hazard 1, in one place: armed, translating, front-end.
	 */
	private function serving(): bool {
		return $this->active
			&& $this->armed
			&& $this->context->translating()
			&& MetaTemplateTranslator::isFrontendRead();
	}
}
