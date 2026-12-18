<?php
/**
 * The readable text of a page's JSON-LD in the served language (rung 3, per vendor, on output). Allow-list
 * only (`name`, `description`, `headline`, `alternateName`), so a `price` never reaches Translate\Numbers.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Lang\Context;
use ZeroLingua\Translate\Resolver;

final class JsonLd {

	/** The readable members, and the whole of them. `alternateName` is the key schema.org gives a second, shorter title — prose by definition. */
	public const READABLE = array( 'name', 'description', 'headline', 'alternateName' );

	/** `@type` values whose leaves are an identity rather than prose — see the class docblock, rule 3. */
	private const OPAQUE_TYPES = array( 'Person' );

	/** WooCommerce's product node: READABLE minus `description`, which already has an owner. Keep in step with READABLE. */
	private const WOO_READABLE = array( 'name', 'headline', 'alternateName' );

	/** Priority 20: `Frontend\ClassicContentFilters` owns `description` at 10. */
	private const WOO_PRIORITY = 20;

	public function __construct(
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	public function register(): void {
		// WooCommerce: OUTPUT-ONLY (includes/class-wc-structured-data.php) — the filtered
		// product data goes into an in-memory array that only `output_structured_data()` on
		// `wp_footer` reads and echoes; nothing is stored. Hooked unconditionally: without
		// WooCommerce this never fires.
		add_filter( 'woocommerce_structured_data_product', array( $this, 'wooProduct' ), self::WOO_PRIORITY, 1 );
		$plugin = SeoPlugin::active();
		foreach ( self::vendorFilters( $plugin ) as $filter ) {
			$action = self::printAction( $plugin, $filter );
			if ( null === $action ) {
				add_filter( $filter, array( $this, 'graph' ), self::WOO_PRIORITY, 1 );
				continue;
			}
			add_filter( $filter, fn( $graph ) => $this->graphWhile( $action, $graph ), self::WOO_PRIORITY, 1 );
		}
	}

	/**
	 * The vendor graph filters to hook on this site — the ACTIVE SEO descriptor's, by the same precedence every
	 * other serving surface branches on (`SeoPlugin`).
	 *
	 * @return string[]
	 */
	private static function vendorFilters( ?SeoPlugin $plugin ): array {
		/** @var mixed $filters */
		$filters = Hooks::filter( 'zero_lingua/jsonld_filters', $plugin?->jsonLdFilters ?? array(), $plugin?->name );
		if ( ! is_array( $filters ) ) {
			return array();
		}
		$out = array();
		foreach ( $filters as $filter ) {
			if ( is_string( $filter ) && '' !== $filter ) {
				$out[ $filter ] = $filter;
			}
		}
		return array_values( $out );
	}

	/**
	 * A vendor's whole graph — `{'@context':…, '@graph':[…]}`, a bare list of nodes, or a single node.
	 *
	 * @param mixed $graph
	 * @return mixed
	 */
	public function graph( $graph ) {
		return $this->apply( $graph, self::READABLE );
	}

	/**
	 * A vendor's graph, translated only while `$action` runs (the page being printed). Yoast's schema aggregator
	 * applies the same filter and stores the result under a key with no language.
	 *
	 * @param mixed $graph
	 * @return mixed
	 */
	public function graphWhile( string $action, $graph ) {
		return doing_action( $action ) ? $this->graph( $graph ) : $graph;
	}

	/** The action this filter must be printing inside of, or null when the vendor applies it only on the way to the page. */
	private static function printAction( ?SeoPlugin $plugin, string $filter ): ?string {
		if ( null === $plugin || null === $plugin->jsonLdPrintAction || ! in_array( $filter, $plugin->jsonLdFilters, true ) ) {
			return null;
		}
		return $plugin->jsonLdPrintAction;
	}

	/**
	 * WooCommerce's Product node, whose `description` belongs to
	 * `Frontend\ClassicContentFilters` (class docblock, rule 4).
	 *
	 * @param mixed $markup
	 * @return mixed
	 */
	public function wooProduct( $markup ) {
		return $this->apply( $markup, self::WOO_READABLE );
	}

	/**
	 * @param mixed    $graph
	 * @param string[] $keys
	 * @return mixed
	 */
	private function apply( $graph, array $keys ) {
		// Inert in the admin, in the source language and wherever nothing is
		// translating — the same gate every render filter in this product takes, so a
		// vendor building its graph in wp-admin gets its own bytes back untouched.
		if ( ! is_array( $graph ) || ! $this->context->translating() ) {
			return $graph;
		}
		$lang = $this->context->code();
		// Every leaf the walk is about to translate, asked in ONE read first — the walk
		// then finds each in the memo instead of asking for it alone (Resolver::primeTexts()).
		$leaves = array();
		self::leaves( $graph, $keys, $leaves );
		$this->resolver->primeTexts( $leaves, $lang );
		return $this->walk( $graph, $keys, $lang );
	}

	/**
	 * walk()'s own selection, reading only: the strings it would hand to translateText().
	 *
	 * @param array<mixed> $node
	 * @param string[]     $keys
	 * @param string[]     $out
	 */
	private static function leaves( array $node, array $keys, array &$out ): void {
		$opaque = self::isOpaque( $node );
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				self::leaves( $value, $keys, $out );
				continue;
			}
			if ( $opaque || ! is_string( $value ) || '' === $value || ! in_array( (string) $key, $keys, true ) ) {
				continue;
			}
			$out[] = $value;
		}
	}

	/**
	 * Translate the readable leaves of one node and of everything below it.
	 *
	 * @param array<mixed> $node
	 * @param string[]     $keys
	 * @return array<mixed>
	 */
	private function walk( array $node, array $keys, string $lang ): array {
		// Judged per node, not inherited: an Organization nested under a Person is an
		// organization, and its name is the prose it always was.
		$opaque = self::isOpaque( $node );
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				$node[ $key ] = $this->walk( $value, $keys, $lang );
				continue;
			}
			if ( $opaque || ! is_string( $value ) || '' === $value || ! in_array( (string) $key, $keys, true ) ) {
				continue;
			}
			// $plain: a JSON-LD value is data, not markup (class docblock). null is
			// «serve the source», as at every other call site in the product.
			$node[ $key ] = $this->resolver->translateText( $value, $lang, false, false, null, true ) ?? $value;
		}
		return $node;
	}

	/**
	 * Is this node's `@type` one whose leaves are an identity?
	 *
	 * @param array<mixed> $node
	 */
	private static function isOpaque( array $node ): bool {
		$type = $node['@type'] ?? null;
		foreach ( is_array( $type ) ? $type : array( $type ) as $one ) {
			if ( is_string( $one ) && in_array( $one, self::OPAQUE_TYPES, true ) ) {
				return true;
			}
		}
		return false;
	}
}
