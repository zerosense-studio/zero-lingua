<?php
/**
 * An order (or cart) line, stored in the product's language, shown in the order's.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Woo;

use ZeroLingua\Frontend\CodeStrings;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\IdAliases;
use ZeroLingua\Store\ServingPack;
use ZeroLingua\Translate\ClassicContent;

final class OrderItemText {

	/** @var \Closure(string,string):?string text, language → the served translation or null */
	private \Closure $translate;

	/** @var \Closure(string):string a label → registered and served like zero_lingua_text() */
	private \Closure $label;

	/** @var \Closure(int):string a post id → its stored title */
	private \Closure $title;

	/** @var (\Closure(array<int,string>,string):void)|null texts, language → asked in one read (the resolver's primeTexts()) */
	private ?\Closure $prime;

	/**
	 * The line items of each order this request handed out while translating (noteLines()),
	 * order id => item id => item — what warm() reads at the order's first name.
	 *
	 * @var array<int,array<int|string,object>>
	 */
	private array $lines = array();

	/** @var array<string,true> "order id|language" pairs warm() has done, and "cart|language" warmCart()'s */
	private array $warmed = array();

	/**
	 * The cart's lines as WooCommerce last handed them out while translating (noteCart()) —
	 * what warmCart() reads at the first cart name printed.
	 *
	 * @var array<int|string,mixed>|null
	 */
	private ?array $cart = null;

	/**
	 * @param callable(string,string):?string|null     $translate the resolver's translateText()
	 * @param callable(string):string|null             $label     CodeStrings' translate()
	 * @param callable(int):string|null                $title     a post's stored title
	 * @param callable(array<int,string>,string):void|null $prime the resolver's primeTexts(); none, no batch
	 */
	public function __construct(
		private readonly Context $context,
		?callable $translate = null,
		?callable $label = null,
		?callable $title = null,
		?callable $prime = null
	) {
		$this->prime     = null !== $prime ? \Closure::fromCallable( $prime ) : null;
		$this->title     = null !== $title ? \Closure::fromCallable( $title ) : static function ( int $id ): string {
			$raw = get_post_field( 'post_title', $id, 'raw' );
			return is_scalar( $raw ) ? (string) $raw : '';
		};
		$this->translate = null !== $translate ? \Closure::fromCallable( $translate ) : static fn( string $text, string $lang ): ?string => null;
		$this->label     = null !== $label
			? \Closure::fromCallable( $label )
			: static function ( string $text ): string {
				$strings = CodeStrings::published();
				return null === $strings ? $text : $strings->translate( $text );
			};
	}

	public function register(): void {
		add_filter( 'woocommerce_order_get_items', array( $this, 'noteLines' ), 10, 2 );
		add_filter( 'woocommerce_order_item_name', array( $this, 'name' ), 20, 2 );
		add_filter( 'woocommerce_order_item_display_meta_key', array( $this, 'metaKey' ), 20, 1 );
		add_filter( 'woocommerce_order_item_display_meta_value', array( $this, 'metaValue' ), 20, 1 );
		add_filter( 'woocommerce_get_cart_contents', array( $this, 'noteCart' ), 10, 1 );
		add_filter( 'woocommerce_cart_item_name', array( $this, 'cartName' ), 20, 2 );
		add_filter( 'woocommerce_cart_item_removed_title', array( $this, 'cartName' ), 20, 2 );
		add_filter( 'woocommerce_quantity_input_args', array( $this, 'quantityName' ), 20, 2 );
		add_action( 'loop_start', array( $this, 'primeProductNames' ) );
		add_filter( 'woocommerce_product_add_to_cart_description', array( $this, 'productText' ), 20, 2 );
		add_filter( 'woocommerce_product_add_to_cart_success_message', array( $this, 'productText' ), 20, 2 );
		add_filter( 'woocommerce_cart_fragment_name', array( $this, 'fragmentKey' ), 20, 1 );
		add_filter( 'woocommerce_cart_hash_key', array( $this, 'fragmentKey' ), 20, 1 );
		add_filter( 'woocommerce_cart_shipping_method_full_label', array( $this, 'rateLabel' ), 20, 2 );
		add_filter( 'woocommerce_order_shipping_method', array( $this, 'shippingMethod' ), 20, 2 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'storeApi' ), 20, 3 );
		add_filter( 'woocommerce_hydration_request_after_callbacks', array( $this, 'storeApi' ), 20, 3 );
	}

	/**
	 * The Store API as the blocks paint from it (the page's preload through the `hydration`
	 * filter, every repaint, All Products): product, line and rate names in the language
	 * being served — in the RESPONSE only, so the session's rates and the order keep the
	 * stored names (L25615). The request's language: Routing\PageCallLanguage.
	 *
	 * @param mixed $response WP_REST_Response
	 * @param mixed $handler
	 * @param mixed $request  WP_REST_Request
	 * @return mixed
	 */
	public function storeApi( $response, $handler = null, $request = null ) {
		if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) || ! method_exists( $response, 'set_data' ) || ! is_object( $request ) || ! method_exists( $request, 'get_route' ) || ! str_starts_with( (string) $request->get_route(), '/wc/store/' ) || ! $this->context->translating() ) {
			return $response;
		}
		$data    = $response->get_data();
		$objects = array();
		if ( is_array( $data ) ) {
			foreach ( array( '__experimentalCart', 'cart' ) as $nested ) {
				if ( ( $data[ $nested ] ?? null ) instanceof \stdClass ) {
					$data[ $nested ]    = (array) $data[ $nested ];
					$objects[ $nested ] = true;
				}
			}
		}
		$rows = is_array( $data ) ? self::storeRows( $data ) : array();
		if ( array() === $rows ) {
			return $response;
		}
		$names = array();
		foreach ( array_keys( $rows ) as $r ) {
			if ( is_array( $rows[ $r ] ) && is_string( $rows[ $r ]['name'] ?? null ) ) {
				$names[] = &$rows[ $r ]['name'];
			}
		}
		$lang   = $this->context->code();
		$stored = array_map( static fn( string $name ): string => html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $names );
		$posts  = $this->storePosts( $rows );
		if ( null !== $this->prime && ! ServingPack::coversChain( $lang ) ) {
			( $this->prime )( array_values( array_unique( array_merge( $stored, self::descriptionTexts( $posts ) ) ) ), $lang );
		}
		$this->storeDescriptions( $rows, $posts, $lang );
		foreach ( $stored as $k => $name ) {
			$names[ $k ] = ( $this->translate )( $name, $lang ) ?? $names[ $k ];
		}
		foreach ( array_keys( $objects ) as $nested ) {
			$data[ $nested ] = (object) $data[ $nested ];
		}
		$response->set_data( $data );
		return $response;
	}

	/**
	 * References to the rows a Store API answer carries: a product (`/products/<id>`) or a
	 * list of them (`/products`, `/cart/items`), the cart's `items` and `cross_sells`, and per
	 * package its `items` and `shipping_rates`. A bare list counts only rows with `prices`:
	 * a term list (`/products/categories`) is the term filters' business.
	 *
	 * @param array<mixed> $data
	 * @return array<int,mixed>
	 */
	private static function storeRows( array &$data ): array {
		$rows = array();
		if ( isset( $data['prices'] ) ) {
			$rows[] = &$data;
		} elseif ( array_is_list( $data ) ) {
			foreach ( array_keys( $data ) as $i ) {
				if ( isset( $data[ $i ]['prices'] ) ) {
					$rows[] = &$data[ $i ];
				}
			}
		}
		$lists = array( array( &$data, 'items' ), array( &$data, 'cross_sells' ) );
		foreach ( is_array( $data['shipping_rates'] ?? null ) ? array_keys( $data['shipping_rates'] ) : array() as $p ) {
			$lists[] = array( &$data['shipping_rates'][ $p ], 'items' );
			$lists[] = array( &$data['shipping_rates'][ $p ], 'shipping_rates' );
		}
		foreach ( $lists as $at ) {
			foreach ( is_array( $at[0] ) && is_array( $at[0][ $at[1] ] ?? null ) ? array_keys( $at[0][ $at[1] ] ) : array() as $k ) {
				$rows[] = &$at[0][ $at[1] ][ $k ];
			}
		}
		foreach ( array( '__experimentalCart', 'cart' ) as $nested ) {
			if ( is_array( $data[ $nested ] ?? null ) ) {
				$sub = self::storeRows( $data[ $nested ] );
				foreach ( array_keys( $sub ) as $sk ) {
					$rows[] = &$sub[ $sk ];
				}
			}
		}
		return $rows;
	}

	/**
	 * The product posts behind the Store API rows that carry descriptions, row => post: a
	 * product only (a variation's description is its own field), and none behind a password.
	 *
	 * @param array<int,mixed> $rows
	 * @return array<int,\WP_Post>
	 */
	private function storePosts( array $rows ): array {
		$ids = array();
		foreach ( $rows as $r => $row ) {
			$id = is_array( $row ) && isset( $row['short_description'], $row['description'] ) ? (int) ( $row['id'] ?? 0 ) : 0;
			if ( $id > 0 ) {
				$ids[ $r ] = $id;
			}
		}
		if ( array() !== $ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_values( array_unique( $ids ) ), false, false );
		}
		$posts = array();
		foreach ( $ids as $r => $id ) {
			$post = get_post( $id );
			if ( $post instanceof \WP_Post && 'product' === $post->post_type && ! post_password_required( $post ) ) {
				$posts[ $r ] = $post;
			}
		}
		return $posts;
	}

	/**
	 * The stored texts the descriptions are served from, as ClassicContentFilters asks them:
	 * the short description whole, the description by its pieces.
	 *
	 * @param array<int,\WP_Post> $posts
	 * @return list<string>
	 */
	private static function descriptionTexts( array $posts ): array {
		$texts = array();
		foreach ( $posts as $post ) {
			$texts[] = (string) $post->post_excerpt;
			if ( '' !== trim( (string) $post->post_content ) ) {
				ClassicContent::swap( (string) $post->post_content, static function ( string $piece ) use ( &$texts ): ?string { $texts[] = $piece; return null; } );
			}
		}
		return $texts;
	}

	/**
	 * The Store API formats the stored descriptions (All Products, the cart's lines): each is translated as stored
	 * and formatted again as ProductSchema and its HtmlFormatter do.
	 *
	 * @param array<int,mixed>     $rows
	 * @param array<int,\WP_Post> $posts
	 */
	private function storeDescriptions( array $rows, array $posts, string $lang ): void {
		foreach ( $posts as $r => $post ) {
			if ( ! isset( $rows[ $r ] ) || ! is_array( $rows[ $r ] ) ) {
				continue;
			}
			$short = (string) $post->post_excerpt;
			$body  = (string) $post->post_content;
			$texts = array(
				'short_description' => array( $short, '' === trim( $short ) ? $short : ( ( $this->translate )( $short, $lang ) ?? $short ) ),
				'description'       => array( $body, '' === trim( $body ) ? $body : ClassicContent::swap( $body, fn( string $v ): ?string => ( $this->translate )( $v, $lang ) ) ),
			);
			foreach ( $texts as $key => [ $stored, $served ] ) {
				if ( $served !== $stored && is_array( $rows[ $r ] ) ) {
					// At source: wc_format_content() fires woocommerce_short_description, whose
					// excerpt filter would translate the translation again.
					$html               = $this->context->atSource( static fn(): string => wc_format_content( wp_kses_post( $served ) ) );
					$rows[ $r ][ $key ] = wp_kses_post( trim( convert_chars( wptexturize( $html ) ) ) );
				}
			}
		}
	}

	/**
	 * A shipping rate's label (the merchant's title, a Woo\SettingsText row) before its price, on the cart and the
	 * checkout. Not `woocommerce_package_rates`: the checkout copies that label into the order.
	 *
	 * @param mixed $html the label, its cost after it
	 * @param mixed $rate WC_Shipping_Rate
	 * @return mixed
	 */
	public function rateLabel( $html, $rate = null ) {
		if ( ! is_string( $html ) || ! is_object( $rate ) || ! method_exists( $rate, 'get_label' ) || ! $this->context->translating() ) {
			return $html;
		}
		$stored     = (string) $rate->get_label();
		$at         = self::textAt( $html, $stored );
		$translated = null === $at ? null : ( $this->translate )( $stored, $this->context->code() );
		return null === $translated ? $html : substr_replace( $html, $translated, (int) $at, strlen( $stored ) );
	}

	/**
	 * An order's shipping methods, «A, B», as its totals print them: «order received», My
	 * Account and every email. Left alone when another filter already changed them.
	 *
	 * @param mixed $names
	 * @param mixed $order
	 * @return mixed
	 */
	public function shippingMethod( $names, $order = null ) {
		if ( ! is_string( $names ) || ! is_object( $order ) || ! method_exists( $order, 'get_shipping_methods' ) || ! $this->context->translating() ) {
			return $names;
		}
		$stored = array();
		$served = array();
		foreach ( (array) $order->get_shipping_methods() as $item ) {
			if ( is_object( $item ) && method_exists( $item, 'get_name' ) ) {
				$name     = (string) $item->get_name();
				$stored[] = $name;
				$served[] = ( $this->translate )( $name, $this->context->code() ) ?? $name;
			}
		}
		return implode( ', ', $stored ) === $names ? implode( ', ', $served ) : $names;
	}

	/**
	 * `woocommerce_cart_fragment_name` and `woocommerce_cart_hash_key`: suffixed with the language
	 * on a translated page, because WooCommerce replays the stored mini-cart from sessionStorage
	 * under keys with no language, so one language's cart would replay in another. The source
	 * language's keys stay WooCommerce's own, byte for byte.
	 *
	 * @param mixed $key
	 * @return mixed
	 */
	public function fragmentKey( $key ) {
		if ( ! is_string( $key ) || '' === $key || ! $this->context->translating() ) {
			return $key;
		}
		return $key . '_' . $this->context->code();
	}

	/**
	 * `woocommerce_cart_item_name`: a cart line's name in the language being served — the
	 * product title's translation, or a variation's «Parent - value, value» part by part —
	 * exactly as name() serves an order line's; also «“Name” removed»
	 * (`woocommerce_cart_item_removed_title`). A link around the name keeps its href.
	 *
	 * @param mixed $html      the name, or the name wrapped in a link
	 * @param mixed $cart_item the cart line: `data` (the product), `product_id`, `variation_id`
	 * @return mixed
	 */
	public function cartName( $html, $cart_item = array() ) {
		if ( ! is_string( $html ) || ! is_array( $cart_item ) || ! $this->context->translating() ) {
			return $html;
		}
		$line = self::cartLine( $cart_item );
		if ( null === $line || null === self::textAt( $html, self::lineName( $line ) ) ) {
			return $html;
		}
		$this->warmCart( $this->context->code() );
		return $this->withName( $html, $line );
	}

	/**
	 * Prime catalog names together before Woo builds a separate aria-label for each product.
	 *
	 * @param mixed $query \WP_Query, or nothing where a theme fires `loop_start` by hand
	 */
	public function primeProductNames( $query = null ): void {
		if ( ! $query instanceof \WP_Query || null === $this->prime || ! $this->context->translating() || ServingPack::coversChain( $this->context->code() ) ) {
			return;
		}
		$titles = array();
		foreach ( $query->posts as $post ) {
			if ( $post instanceof \WP_Post && 'product' === $post->post_type ) {
				$titles[] = $post->post_title;
			}
		}
		if ( $titles ) {
			( $this->prime )( $titles, $this->context->code() );
		}
	}

	/**
	 * Texts WooCommerce composes from get_name() around a product's name: the add-to-cart button's aria-label
	 * (`woocommerce_product_add_to_cart_description`) and its «added to your cart» notice.
	 *
	 * @param mixed $text
	 * @param mixed $product WC_Product
	 * @return mixed
	 */
	public function productText( $text, $product = null ) {
		if ( ! $this->context->translating() || ! is_object( $product ) || ! method_exists( $product, 'get_id' ) || ! method_exists( $product, 'get_parent_id' ) ) {
			return $text;
		}
		$parent = (int) $product->get_parent_id();
		// A catalog product already owns its current title. Only variations need the parent lookup.
		$id = $parent > 0 ? (int) $product->get_id() : 0;
		return $this->withName( $text, self::cartLine( array( 'data' => $product, 'product_id' => $parent, 'variation_id' => $id ) ) );
	}

	/**
	 * The quantity field's screen-reader label, «%s quantity» (global/quantity-input.php):
	 * its `product_name` served as productText() serves the name.
	 *
	 * @param mixed $args
	 * @param mixed $product WC_Product|null
	 * @return mixed
	 */
	public function quantityName( $args, $product = null ) {
		if ( is_array( $args ) && is_string( $args['product_name'] ?? null ) ) {
			$args['product_name'] = $this->productText( $args['product_name'], $product );
		}
		return $args;
	}

	/** $text with the line's name where it prints it as text, in the language being served. */
	private function withName( mixed $text, ?object $line ): mixed {
		if ( ! is_string( $text ) || null === $line || ! $this->context->translating() ) {
			return $text;
		}
		$stored     = self::lineName( $line );
		$at         = self::textAt( $text, $stored );
		$translated = null === $at ? null : $this->nameIn( $stored, $line, $this->context->code() );
		return null === $translated || $translated === $stored ? $text : substr_replace( $text, $translated, (int) $at, strlen( $stored ) );
	}

	/** Where $html prints $stored as TEXT — the first place that is not inside a tag — or null. */
	private static function textAt( string $html, string $stored ): ?int {
		if ( '' === $stored ) {
			return null;
		}
		for ( $at = strpos( $html, $stored ); false !== $at; $at = strpos( $html, $stored, $at + 1 ) ) {
			$before = substr( $html, 0, $at );
			$open   = strrpos( $before, '<' );
			$close  = strrpos( $before, '>' );
			if ( false === $open || ( false !== $close && $close > $open ) ) {
				return $at;
			}
		}
		return null;
	}

	/**
	 * `woocommerce_get_cart_contents`: note the cart's lines as WooCommerce hands them to
	 * whoever prints them (every template walks WC()->cart->get_cart()), so the first name
	 * printed can ask for all of them at once (warmCart()). Only while translating and with a
	 * batch to ask through; returns the lines untouched, and reads nothing.
	 *
	 * @param mixed $contents
	 * @return mixed
	 */
	public function noteCart( $contents ) {
		if ( null !== $this->prime && is_array( $contents ) && $this->context->translating() ) {
			$this->cart = $contents;
		}
		return $contents;
	}

	/** The cart's names asked in one read, at the first one printed in $lang (warmLines()). */
	private function warmCart( string $lang ): void {
		if ( null === $this->prime || null === $this->cart || isset( $this->warmed[ 'cart|' . $lang ] ) ) {
			return;
		}
		$this->warmed[ 'cart|' . $lang ] = true;
		$lines                           = array();
		foreach ( $this->cart as $cart_item ) {
			$line = is_array( $cart_item ) ? self::cartLine( $cart_item ) : null;
			if ( null !== $line ) {
				$lines[] = $line;
			}
		}
		$this->warmLines( $lines, $lang );
	}

	/**
	 * A cart line read as an order line is (nameIn(), warmLines()): the name the product
	 * prints, its product and its variation — or null when the line carries no product.
	 *
	 * @param array<mixed> $cart_item
	 */
	private static function cartLine( array $cart_item ): ?object {
		$product = $cart_item['data'] ?? null;
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_name' ) ) {
			return null;
		}
		return self::plainLine( (string) $product->get_name(), (int) ( $cart_item['product_id'] ?? 0 ), (int) ( $cart_item['variation_id'] ?? 0 ) );
	}

	private static function plainLine( string $name, int $product, int $variation ): object {
		return new class( $name, $product, $variation ) {
			public function __construct( private readonly string $name, private readonly int $product, private readonly int $variation ) {}
			public function get_name(): string { return $this->name; }
			public function get_product_id(): int { return $this->product; }
			public function get_variation_id(): int { return $this->variation; }
		};
	}

	/**
	 * Plain cart/order item rows (`name`, `product_id`, `variation_id`, e.g. Etch's `woo.cart.items` /
	 * `woo.order.items`) translated with warmLines() + nameIn() so variations and copies match Woo's own.
	 *
	 * @param array<int,mixed> $items
	 * @return array<int,mixed>
	 */
	public function lineNames( array $items, string $lang ): array {
		$lines = array();
		foreach ( $items as $i => $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['name'] ?? null ) || '' === $item['name'] ) {
				continue;
			}
			$pid         = is_numeric( $item['product_id'] ?? null ) ? (int) $item['product_id'] : 0;
			$vid         = is_numeric( $item['variation_id'] ?? null ) ? (int) $item['variation_id'] : 0;
			$lines[ $i ] = self::plainLine( $item['name'], $pid, $vid );
		}
		if ( array() === $lines ) {
			return $items;
		}
		$this->warmLines( $lines, $lang );
		foreach ( $lines as $i => $line ) {
			$orig   = self::lineName( $line );
			$served = $this->nameIn( $orig, $line, $lang );
			if ( null !== $served && $served !== $orig && isset( $items[ $i ] ) && is_array( $items[ $i ] ) ) {
				$items[ $i ]['name'] = $served;
			}
		}
		return $items;
	}

	/**
	 * @param mixed $html  the name, or the name wrapped in a link
	 * @param mixed $item
	 * @return mixed
	 */
	public function name( $html, $item ) {
		if ( ! is_string( $html ) || ! is_object( $item ) || ! method_exists( $item, 'get_name' ) ) {
			return $html;
		}
		// Not translating, the source language: only a line that is not its product's title moves.
		$lang   = $this->context->translating() ? $this->context->code() : self::source();
		$stored = (string) $item->get_name();
		$at     = self::textAt( $html, $stored );
		if ( null === $at || '' === $lang || ( self::source() === $lang && ! $this->renamed( $stored, $item ) ) ) {
			return $html;
		}
		$this->warm( $item, $lang );
		$translated = $this->nameIn( $stored, $item, $lang );
		if ( null === $translated || $translated === $stored ) {
			return $html;
		}
		return substr_replace( $html, $translated, $at, strlen( $stored ) );
	}

	/**
	 * `woocommerce_order_get_items`: note an order's line items as WooCommerce hands them to
	 * whoever prints them — the order details, the confirmation block, each email — so the
	 * first name printed can ask for all of them at once (warm()). Only with a batch to ask
	 * through; returns the items untouched, and reads nothing.
	 *
	 * @param mixed $items
	 * @param mixed $order
	 * @return mixed
	 */
	public function noteLines( $items, $order = null ) {
		if ( null === $this->prime || ! is_array( $items ) || ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return $items;
		}
		if ( ! $this->context->translating() ) {
			// A storefront order can still contain translated legacy copy names in the source language.
			$this->lines = array();
			if ( $this->context->adminSide() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
				return $items;
			}
		}
		$order_id = (int) $order->get_id();
		foreach ( $items as $key => $item ) {
			if ( $order_id > 0 && is_object( $item ) && method_exists( $item, 'get_name' ) && method_exists( $item, 'get_product_id' ) ) {
				$this->lines[ $order_id ][ method_exists( $item, 'get_id' ) ? (int) $item->get_id() : $key ] = $item;
			}
		}
		return $items;
	}

	/**
	 * Primes the order's lines at the first name printed: order pages and emails run no query over their products,
	 * so each lookup would be cold.
	 */
	private function warm( object $item, string $lang ): void {
		$order_id = method_exists( $item, 'get_order_id' ) ? (int) $item->get_order_id() : 0;
		if ( null === $this->prime || $order_id <= 0 || empty( $this->lines[ $order_id ] ) || isset( $this->warmed[ $order_id . '|' . $lang ] ) ) {
			return;
		}
		$this->warmed[ $order_id . '|' . $lang ] = true;
		$this->warmLines( $this->lines[ $order_id ], $lang );
	}

	/**
	 * warm()'s reads, for any set of lines — an order's, or the cart's (warmCart()).
	 *
	 * @param array<int|string,object> $lines
	 */
	private function warmLines( array $lines, string $lang ): void {
		if ( null === $this->prime || array() === $lines ) {
			return;
		}
		$source = self::source() === $lang;
		$texts  = array();
		foreach ( $source ? array() : $lines as $line ) {
			$texts[] = self::lineName( $line );
			foreach ( self::displayValues( $line ) as $value ) {
				$texts[] = $value;
			}
		}
		if ( array() !== $texts ) {
			( $this->prime )( $texts, $lang );
		}

		// The lines whose whole name has no row (in the source language: is not their product's
		// title): nameIn() takes a variation apart and checks a line against its product's title
		// in the other languages (a memo hit now).
		$split = array();
		foreach ( $lines as $line ) {
			$name    = self::lineName( $line );
			$product = self::lineProductId( $line );
			if ( $product > 0 && '' !== $name && ( $source ? $this->renamed( $name, $line ) : null === ( $this->translate )( $name, $lang ) ) ) {
				$split[] = array( $name, $product, method_exists( $line, 'get_variation_id' ) ? (int) $line->get_variation_id() : 0 );
			}
		}
		if ( array() === $split ) {
			return;
		}
		$aliases = new IdAliases();
		$ids     = array_filter( array_merge( array_column( $split, 1 ), array_column( $split, 2 ) ) );
		$aliases->prime( IdAliases::POST, $ids );
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_map( static fn( int $id ): int => $aliases->canonical( IdAliases::POST, $id ), $ids ), false, false );
		}
		$texts  = array();
		$titles = array();
		$copies = array();
		foreach ( $split as [ $stored, $product, $variation ] ) {
			$parent = ( $this->title )( $aliases->canonical( IdAliases::POST, $product ) );
			if ( '' === $parent || $parent === $stored ) {
				continue;
			}
			if ( $variation > 0 && str_starts_with( $stored, $parent . ' - ' ) ) {
				array_push( $texts, $parent, ...self::values( $stored, $parent ) );
				continue;
			}
			$titles[] = $parent;
			if ( $variation > 0 ) {
				$copies[] = array( $stored, $parent, $variation );
			}
		}
		foreach ( array() === $titles ? array() : self::copyLanguages( $lang ) as $code ) {
			( $this->prime )( $titles, $code );
		}
		foreach ( $copies as [ $stored, $parent, $variation ] ) {
			$own = ( $this->title )( $aliases->canonical( IdAliases::POST, $variation ) );
			if ( str_starts_with( $own, $parent . ' - ' ) && $this->copied( $stored, $parent, $lang, ' - ' ) ) {
				array_push( $texts, ...self::values( $own, $parent ) );
			}
		}
		$texts = array_merge( $texts, $titles );
		if ( array() !== $texts && ! $source ) {
			( $this->prime )( $texts, $lang );
		}
	}

	/**
	 * The meta values WooCommerce will show for a line, as it computes them before its
	 * `woocommerce_order_item_display_meta_value` filter (WC_Order_Item::
	 * get_formatted_meta_data()): visible scalar meta, the term's name for an attribute
	 * taxonomy (the same term read WooCommerce makes next), the value through wp_kses_post()
	 * otherwise. Only a hint for the batch — a value this misses is looked up on its own.
	 *
	 * @return array<int,string>
	 */
	private static function displayValues( object $line ): array {
		if ( ! method_exists( $line, 'get_meta_data' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) $line->get_meta_data() as $meta ) {
			if ( ! is_object( $meta ) || empty( $meta->id ) || ! isset( $meta->key, $meta->value ) || ! is_scalar( $meta->value ) || '' === $meta->value || str_starts_with( (string) $meta->key, '_' ) ) {
				continue;
			}
			$value    = rawurldecode( (string) $meta->value );
			$taxonomy = str_replace( 'attribute_', '', rawurldecode( (string) $meta->key ) );
			$shown    = function_exists( 'wp_kses_post' ) ? wp_kses_post( $value ) : $value;
			if ( function_exists( 'taxonomy_exists' ) && taxonomy_exists( $taxonomy ) ) {
				$term  = get_term_by( 'slug', $value, $taxonomy );
				$shown = $term instanceof \WP_Term && '' !== (string) $term->name ? (string) $term->name : $shown;
			}
			$out[] = $shown;
		}
		return $out;
	}

	/**
	 * @param mixed $key
	 * @return mixed
	 */
	public function metaKey( $key ) {
		if ( ! is_string( $key ) || '' === trim( $key ) ) {
			return $key;
		}
		// An attribute's label arrives ALREADY served: WooCommerce computes it with
		// wc_attribute_label(), which Frontend\WooAttributes::label() translated. It is not a
		// source to register in any language, and it is in the request's language already.
		if ( null !== \ZeroLingua\Frontend\WooAttributes::servedSource( $key ) ) {
			return $key;
		}
		return ( $this->label )( $key );
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public function metaValue( $value ) {
		if ( ! is_string( $value ) || '' === trim( $value ) || ! $this->context->translating() ) {
			return $value;
		}
		return ( $this->translate )( $value, $this->context->code() ) ?? $value;
	}

	/**
	 * The name in $lang, or null when nothing in it has a translation — the request's
	 * language on the way out, any language for zero_lingua_order_item_name().
	 */
	public function nameIn( string $stored, object $item, string $lang ): ?string {
		if ( self::source() === $lang && ! $this->renamed( $stored, $item ) ) {
			return null;
		}
		$whole = $this->in( $stored, $lang );
		if ( null !== $whole ) {
			return $whole;
		}
		$variation = method_exists( $item, 'get_variation_id' ) ? (int) $item->get_variation_id() : 0;
		$product   = method_exists( $item, 'get_product_id' ) ? (int) $item->get_product_id() : 0;
		if ( $product <= 0 ) {
			return null;
		}
		$aliases = new IdAliases();
		$parent  = ( $this->title )( $aliases->canonical( IdAliases::POST, $product ) );
		$name    = $stored;
		if ( $variation > 0 && '' !== $parent && ! str_starts_with( $stored, $parent . ' - ' ) && $this->copied( $stored, $parent, $lang, ' - ' ) ) {
			// Sold as a WPML copy's variation («Parent EN - values EN»): read as its own title.
			$name = ( $this->title )( $aliases->canonical( IdAliases::POST, $variation ) );
		}
		if ( $variation <= 0 || '' === $parent || ! str_starts_with( $name, $parent . ' - ' ) ) {
			return $this->copyTitle( $stored, $parent, $lang );
		}
		$values = array();
		foreach ( self::values( $name, $parent ) as $value ) {
			$values[] = $this->in( $value, $lang ) ?? $value;
		}
		$composed = ( $this->in( $parent, $lang ) ?? $parent ) . ' - ' . implode( ', ', $values );
		return $composed === $stored ? null : $composed;
	}

	/** @return list<string> the values of a variation's «Parent - value, value» name. */
	private static function values( string $name, string $parent ): array {
		return explode( ', ', substr( $name, strlen( $parent ) + 3 ) );
	}

	/**
	 * A line sold with WPML carries the title of the copy it was bought as (EN, CA), not its
	 * original's: when $stored is $title as served in another language, $title in $lang.
	 */
	private function copyTitle( string $stored, string $title, string $lang ): ?string {
		if ( '' === $title || $title === $stored || ! $this->copied( $stored, $title, $lang, '' ) ) {
			return null;
		}
		return $this->in( $title, $lang ) ?? $title;
	}

	/** Is $stored $title as served where a copy could have been sold — whole, or before $tail? */
	private function copied( string $stored, string $title, string $lang, string $tail ): bool {
		foreach ( self::copyLanguages( $lang ) as $code ) {
			$served = ( $this->translate )( $title, $code );
			if ( null !== $served && ( '' === $tail ? $served === $stored : str_starts_with( $stored, $served . $tail ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Is the line's name not the title of what it was sold as? The cheap test before any lookup
	 * in the source language: a new line is its product's title, read from the post WooCommerce
	 * loaded to print it. Renamed products and WPML copies' lines go on to nameIn().
	 */
	private function renamed( string $stored, object $item ): bool {
		$variation = method_exists( $item, 'get_variation_id' ) ? (int) $item->get_variation_id() : 0;
		$id        = $variation > 0 ? $variation : ( method_exists( $item, 'get_product_id' ) ? (int) $item->get_product_id() : 0 );
		return $id > 0 && ( $this->title )( $id ) !== $stored;
	}

	/** $text in $lang; never asked in the source language, which has no rows to ask for. */
	private function in( string $text, string $lang ): ?string {
		return self::source() === $lang ? null : ( $this->translate )( $text, $lang );
	}

	private static function lineName( object $line ): string {
		$name = method_exists( $line, 'get_name' ) ? $line->get_name() : '';
		return is_scalar( $name ) ? (string) $name : '';
	}

	private static function lineProductId( object $line ): int {
		$id = method_exists( $line, 'get_product_id' ) ? $line->get_product_id() : 0;
		return is_numeric( $id ) ? (int) $id : 0;
	}

	private static function source(): string {
		$code = ( new Registry() )->default()['code'] ?? '';
		return is_scalar( $code ) ? (string) $code : '';
	}

	/** @return list<string> the enabled languages besides $lang and the source: where a copy could have been sold. */
	private static function copyLanguages( string $lang ): array {
		$codes = array_map( static fn( array $l ): string => is_scalar( $l['code'] ?? null ) ? (string) $l['code'] : '', ( new Registry() )->enabled() );
		return array_values( array_diff( $codes, array( $lang, self::source() ) ) );
	}
}
