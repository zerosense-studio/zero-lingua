<?php
/**
 * The readable text of a page's JSON-LD in the served language (rung 3, per vendor, on output). Allow-list
 * only (`name`, `description`, `headline`, `alternateName`), so a `price` never reaches Translate\Numbers. For
 * a vendor that prints stored addresses (Yoast's indexables, always the source's), its page addresses too.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Store\ServingPack;
use ZeroLingua\Translate\Resolver;

final class JsonLd {

	/** The readable members, and the whole of them. `alternateName` is the key schema.org gives a second, shorter title — prose by definition. */
	public const READABLE = array( 'name', 'description', 'headline', 'alternateName' );

	private const READABLE_MAP     = array( 'name' => true, 'description' => true, 'headline' => true, 'alternateName' => true );
	private const WOO_READABLE_MAP = array( 'name' => true, 'headline' => true, 'alternateName' => true );
	private const OPAQUE_MAP       = array( 'Person' => true );
	private const ADDRESS_MAP      = array( '@id' => true, 'url' => true, 'item' => true, 'target' => true );

	/** Priority 20: `Frontend\ClassicContentFilters` owns `description` at 10. */
	private const WOO_PRIORITY = 20;

	/** @param (\Closure(string[]):array<string,string>)|null $links The source addresses that change here (Routing\InternalLinks); null: the vendor prints live ones. */
	public function __construct(
		private readonly Resolver $resolver,
		private readonly Context $context,
		private readonly ?\Closure $links = null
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
		return $this->apply( $graph, self::READABLE_MAP );
	}

	/**
	 * A vendor's graph, translated only while `$action` runs (the page being printed). Yoast's schema aggregator
	 * applies the same filter and stores the result under a key with no language.
	 *
	 * @param mixed $graph
	 * @return mixed
	 */
	public function graphWhile( string $action, $graph ) {
		return doing_action( $action ) ? $this->graph( $this->addresses( $graph ) ) : $graph;
	}

	/**
	 * The graph with every page address in this language, `@id` included: a reference and what it names move
	 * together. A fragment on the home (`/#website`, `/#organization`) names the site, the same in every language.
	 *
	 * @param mixed $graph
	 * @return mixed
	 */
	private function addresses( $graph ) {
		if ( null === $this->links || ! is_array( $graph ) || ! $this->context->localizingLinks() ) {
			return $graph;
		}
		$ask   = array();
		$homes = array( '', Registry::prefixOf( ( new Registry() )->default() ) ); // `/en/#website` too
		self::readdress( $graph, $homes, $ask );
		$map = array() === $ask ? array() : ( $this->links )( array_map( 'strval', array_keys( $ask ) ) );
		return array() === $map ? $graph : self::readdress( $graph, $homes, $ask, $map );
	}

	/**
	 * @param array<mixed>         $node
	 * @param string[]             $homes the paths of the home
	 * @param array<string,true>   $ask the addresses met
	 * @param array<string,string> $map what they change to
	 * @return array<mixed>
	 */
	private static function readdress( array $node, array $homes, array &$ask, array $map = array(), bool $in = false ): array {
		foreach ( $node as $key => $value ) {
			$named = isset( self::ADDRESS_MAP[ (string) $key ] ) || ( $in && is_int( $key ) );
			if ( is_array( $value ) ) {
				$node[ $key ] = self::readdress( $value, $homes, $ask, $map, $named );
			} elseif ( $named && is_string( $value ) && ! ( str_contains( $value, '#' ) && in_array( HomeUrl::relativeTo( (string) wp_parse_url( $value, PHP_URL_PATH ), HomeUrl::path() ), $homes, true ) ) ) {
				$ask[ $value ] = true;
				$node[ $key ]  = $map[ $value ] ?? $value;
			}
		}
		return $node;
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
		return $this->apply( $markup, self::WOO_READABLE_MAP );
	}

	/**
	 * @param mixed              $graph
	 * @param array<string,true> $keys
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
		if ( ! ServingPack::coversChain( $lang ) ) {
			$leaves = array();
			self::leaves( $graph, $keys, $leaves );
			if ( array() === $leaves ) {
				return $graph;
			}
			$this->resolver->primeTexts( $leaves, $lang );
		}
		return $this->walk( $graph, $keys, $lang );
	}

	/**
	 * walk()'s own selection, reading only: the strings it would hand to translateText().
	 *
	 * @param array<mixed>       $node
	 * @param array<string,true> $keys
	 * @param string[]           $out
	 */
	private static function leaves( array $node, array $keys, array &$out ): void {
		$opaque = self::isOpaque( $node );
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				self::leaves( $value, $keys, $out );
				continue;
			}
			if ( $opaque || ! is_string( $value ) || '' === $value || ! isset( $keys[ (string) $key ] ) ) {
				continue;
			}
			$out[] = $value;
		}
	}

	/**
	 * Translate the readable leaves of one node and of everything below it.
	 *
	 * @param array<mixed>       $node
	 * @param array<string,true> $keys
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
			if ( $opaque || ! is_string( $value ) || '' === $value || ! isset( $keys[ (string) $key ] ) ) {
				continue;
			}
			// $plain: a JSON-LD value is data, not markup (class docblock). null is
			// «serve the source», as at every other call site in the product.
			$node[ $key ] = null !== OriginalOnly::subject() && $this->resolver->wasRefused( $value ) ? $value : $this->resolver->translateText( $value, $lang, false, false, null, true ) ?? $value;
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
		if ( is_string( $type ) ) {
			return isset( self::OPAQUE_MAP[ $type ] );
		}
		foreach ( is_array( $type ) ? $type : array() as $one ) {
			if ( is_string( $one ) && isset( self::OPAQUE_MAP[ $one ] ) ) {
				return true;
			}
		}
		return false;
	}
}
