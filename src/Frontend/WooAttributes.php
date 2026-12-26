<?php
/**
 * WooCommerce product attributes. Global VALUES are `pa_*` terms (TaxonomyTranslator admits them by Woo's
 * registry). Global LABELS live in Woo's attribute table, served on `woocommerce_attribute_label`.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Context;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Resolver;

final class WooAttributes {

	/** The stamp of label hashes, so steady-state admin loads write nothing. */
	public const LABELS_OPTION = Persisted::WOO_ATTRIBUTE_LABELS;

	/** The protected meta WooCommerce keeps a product's custom attributes in. */
	public const META = '_product_attributes';

	/** @var callable(int,\WP_Post):void|null */
	private $recollect = null;

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	/**
	 * A product finished saving, attributes included: run the post collectors again so the source rows and the
	 * membership carry what save_post could not see. Idempotent — both halves upsert.
	 *
	 * @param mixed $product_id
	 */
	public function productSaved( $product_id ): void {
		$id   = is_numeric( $product_id ) ? (int) $product_id : 0;
		$post = get_post( $id );
		if ( $post instanceof \WP_Post && null !== $this->recollect ) {
			( $this->recollect )( $id, $post );
		}
	}

	/** WooCommerce's attribute registry is readable here. */
	public static function active(): bool {
		return function_exists( 'wc_get_attribute_taxonomies' ) && function_exists( 'wc_attribute_taxonomy_name' );
	}

	/**
	 * The registry rows. active() is what says the functions exist at runtime;
	 * bin/phpstan-bootstrap.php is what tells the analyser their shape.
	 *
	 * @return array<int,object>
	 */
	private static function registry(): array {
		if ( ! self::active() ) {
			return array();
		}
		$rows = wc_get_attribute_taxonomies();
		return array_values( array_filter( $rows, 'is_object' ) );
	}

	/**
	 * The `pa_*` taxonomy slugs of WooCommerce's GLOBAL attributes, by WooCommerce's
	 * own registry — the opt-in TaxonomyTranslator::panelTaxonomies() admits.
	 *
	 * @return string[]
	 */
	public static function taxonomies(): array {
		if ( ! self::active() ) {
			return array();
		}
		$out = array();
		foreach ( self::registry() as $row ) {
			$name = isset( $row->attribute_name ) ? (string) $row->attribute_name : '';
			if ( '' !== $name ) {
				$out[] = wc_attribute_taxonomy_name( $name );
			}
		}
		return $out;
	}

	// ------------------------------------------------------------ collection ==

	/**
	 * @param callable(int,\WP_Post):void|null $recollect The post collectors, both
	 *        mirror halves — see productSaved().
	 */
	public function registerCollector( ?callable $recollect = null ): void {
		if ( null !== $recollect ) {
			// WooCommerce writes `_product_attributes` AFTER wp_insert_post(), so it is not
			// there at save_post; these hooks fire once every meta is written.
			$this->recollect = $recollect;
			add_action( 'woocommerce_new_product', array( $this, 'productSaved' ), 10, 1 );
			add_action( 'woocommerce_update_product', array( $this, 'productSaved' ), 10, 1 );
		}
		add_action( 'woocommerce_attribute_added', array( $this, 'collectLabels' ), 10, 0 );
		add_action( 'woocommerce_attribute_updated', array( $this, 'collectLabels' ), 10, 0 );
		add_action( 'woocommerce_attribute_deleted', array( $this, 'collectLabels' ), 10, 0 );
			// Backfill and self-heal for attributes that predate the plugin; the stamp
			// compare returns before any write.
		if ( ! wp_doing_ajax() ) {
			add_action( 'admin_init', array( $this, 'collectLabels' ) );
		}
	}

	/**
	 * Every global attribute's label as hash => skeleton, from the registry.
	 *
	 * @return array<string,string>
	 */
	public function labelUnits(): array {
		if ( ! self::active() ) {
			return array();
		}
		$out = array();
		foreach ( self::registry() as $row ) {
			$label = isset( $row->attribute_label ) ? (string) $row->attribute_label : '';
			$unit  = '' !== $label ? $this->extractor->unit( $label ) : null;
			if ( $unit ) {
				$out[ (string) $unit['hash'] ] = (string) $unit['skeleton'];
			}
		}
		return $out;
	}

	/** Register the labels as site-global rows; a no-op when the stamp matches. */
	public function collectLabels(): void {
		// No WooCommerce: skip even the stamp read.
		if ( ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
			return;
		}
		$units  = $this->labelUnits();
		$hashes = array_keys( $units );
		sort( $hashes );
		$stamped = get_option( self::LABELS_OPTION );
		$stamped = is_array( $stamped ) ? array_map( 'strval', $stamped ) : array();
		sort( $stamped );
		if ( $hashes === $stamped ) {
			return;
		}
		foreach ( $units as $hash => $skeleton ) {
			$this->tm->sources()->upsertSource( $hash, $skeleton, true, Producer::WOO );
		}
		update_option( self::LABELS_OPTION, $hashes, false );
	}

	/**
	 * A product's CUSTOM attributes — the name and each value — as hash => unit,
	 * for the two mirror halves. From the stored meta, never through a filter.
	 *
	 * @return array<string,array{skeleton:string}>
	 */
	public static function productUnits( object $post, Extractor $extractor ): array {
		if ( 'product' !== (string) ( $post->post_type ?? '' ) || empty( $post->ID ) || ! function_exists( 'get_post_meta' ) ) {
			return array();
		}
		$meta = get_post_meta( (int) $post->ID, self::META, true );
		return self::unitsFromMeta( is_array( $meta ) ? $meta : array(), $extractor );
	}

	/**
	 * The pure half of productUnits(): what one `_product_attributes` blob holds.
	 *
	 * @param array<mixed> $meta
	 * @return array<string,array{skeleton:string}>
	 */
	public static function unitsFromMeta( array $meta, Extractor $extractor ): array {
		$out = array();
		foreach ( $meta as $attribute ) {
			if ( ! is_array( $attribute ) || ! empty( $attribute['is_taxonomy'] ) ) {
				continue;
			}
			$texts = array_merge(
				array( (string) ( $attribute['name'] ?? '' ) ),
				self::splitValues( (string) ( $attribute['value'] ?? '' ) )
			);
			foreach ( $texts as $text ) {
				$unit = '' !== trim( $text ) ? $extractor->unit( $text ) : null;
				if ( $unit ) {
					$out[ (string) $unit['hash'] ] = array( 'skeleton' => (string) $unit['skeleton'] );
				}
			}
		}
		return $out;
	}

	/**
	 * `Wood | Steel` → [Wood, Steel]: WooCommerce's own split (wc_get_text_attributes),
	 * repeated here without the WordPress dependency so the pure suite can run it.
	 *
	 * @return string[]
	 */
	public static function splitValues( string $raw ): array {
		$delimiter = defined( 'WC_DELIMITER' ) && '' !== (string) WC_DELIMITER ? (string) WC_DELIMITER : '|';
		$decoded   = html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' );
		return array_values( array_filter( array_map( 'trim', explode( $delimiter, $decoded ) ), static fn( string $v ): bool => '' !== $v ) );
	}

	// --------------------------------------------------------------- serving ==

	public function registerApplier(): void {
		add_filter( 'woocommerce_attribute_label', array( $this, 'label' ), 10, 3 );
		add_filter( 'woocommerce_attribute', array( $this, 'values' ), 10, 3 );
		add_filter( 'woocommerce_variation_option_name', array( $this, 'option' ), 10, 4 );
		add_filter( 'render_block_woocommerce/product-specifications', array( $this, 'specifications' ), 10, 3 );
	}

	/**
	 * A global attribute's label, or a custom attribute's name — one row either way.
	 *
	 * @param mixed $label
	 * @param mixed $name
	 * @param mixed $product
	 * @return mixed
	 */
	public function label( $label, $name = '', $product = '' ) {
		if ( ! $this->context->translating() || ! is_string( $label ) || '' === trim( $label ) ) {
			return $label;
		}
		$served = $this->resolver->translateText( $label, $this->context->code() );
		if ( null === $served ) {
			return $label;
		}
		self::served( $served, $label );
		return $served;
	}

	/** @var array<string,string> this request's served labels: translation => source */
	private static array $served = array();

	/**
	 * A label this class served, remembered for the request, so a later layer handed the
	 * TRANSLATION (Woo\OrderItemText, after wc_attribute_label()) does not register it as
	 * a source.
	 */
	public static function served( string $translation, string $source ): void {
		self::$served[ $translation ] = $source;
	}

	/** The source of a label this request served, or null when it served none such. */
	public static function servedSource( string $text ): ?string {
		return self::$served[ $text ] ?? null;
	}

	/**
	 * The values cell of the attributes table.
	 *
	 * @param mixed $html
	 * @param mixed $attribute
	 * @param mixed $values
	 * @return mixed
	 */
	public function values( $html, $attribute = null, $values = array() ) {
		if ( ! $this->context->translating() || ! is_object( $attribute ) || ! method_exists( $attribute, 'is_taxonomy' ) || ! method_exists( $attribute, 'get_options' ) ) {
			return $html;
		}
		if ( call_user_func( array( $attribute, 'is_taxonomy' ) ) ) {
			return $html;
		}
		$raw = (array) call_user_func( array( $attribute, 'get_options' ) );
		if ( array() === $raw ) {
			return $html;
		}
		$lang = $this->context->code();
		return self::cell( array_map( fn( $value ): string => $this->resolver->translateText( (string) $value, $lang ) ?? (string) $value, $raw ) );
	}

	/** @param array<mixed> $values One values cell, built the way WooCommerce builds it. */
	private static function cell( array $values ): string {
		return wpautop( wptexturize( implode( ', ', array_map( static fn( $v ): string => make_clickable( esc_html( is_scalar( $v ) ? (string) $v : '' ) ), $values ) ) ) );
	}

	/**
	 * The Product Specifications block builds the same cell from get_options() and never fires
	 * `woocommerce_attribute`, so a custom attribute's values reached a translated page in the source (03-10).
	 *
	 * @param mixed $html
	 * @param mixed $block
	 * @param mixed $instance
	 * @return mixed
	 */
	public function specifications( $html, $block = array(), $instance = null ) {
		$id = $instance instanceof \WP_Block ? (int) ( $instance->context['postId'] ?? 0 ) : 0;
		if ( ! is_string( $html ) || 0 === $id || ! $this->context->translating() || ! function_exists( 'wc_get_product' ) ) {
			return $html;
		}
		$product = wc_get_product( $id );
		foreach ( $product ? $product->get_attributes() : array() as $attribute ) {
			if ( is_object( $attribute ) && method_exists( $attribute, 'is_taxonomy' ) && method_exists( $attribute, 'get_options' ) && ! $attribute->is_taxonomy() ) {
				$opts   = $attribute->get_options();
				$served = $this->values( '', $attribute );
				$html   = str_replace( wp_kses_post( self::cell( is_array( $opts ) ? $opts : array() ) ), wp_kses_post( is_scalar( $served ) ? (string) $served : '' ), $html );
			}
		}
		return $html;
	}

	/**
	 * One option of a variation dropdown or cart line. A term arrives already translated;
	 * a raw custom value is the one this answers for.
	 *
	 * @param mixed $name
	 * @param mixed $term
	 * @param mixed $attribute
	 * @param mixed $product
	 * @return mixed
	 */
	public function option( $name, $term = null, $attribute = '', $product = null ) {
		if ( null !== $term || ! $this->context->translating() || ! is_string( $name ) || '' === trim( $name ) ) {
			return $name;
		}
		return $this->resolver->translateText( $name, $this->context->code() ) ?? $name;
	}
}
