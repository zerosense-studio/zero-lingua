<?php
/**
 * Etch 1.9.2 WooCommerce dynamic data (`this.woo.*`, `woo.*`), translated in memory on Etch's
 * filters so raw Woo getters (product/cart/order names, shipping labels, custom attribute options)
 * serve in the visitor's language without touching getters or resolving DeferredValue eagerly.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Woo;

use ZeroLingua\Lang\Context;

final class EtchWooData {

	/** @var \Closure(string,string):?string */
	private \Closure $translate;

	/** @var (\Closure(array<int,string>,string):void)|null */
	private ?\Closure $prime;

	public function __construct(
		private readonly Context $context,
		private readonly OrderItemText $order_items,
		callable $translate,
		?callable $prime = null
	) {
		$this->translate = \Closure::fromCallable( $translate );
		$this->prime     = null !== $prime ? \Closure::fromCallable( $prime ) : null;
	}

	public function register(): void {
		add_filter( 'etch/dynamic_data/post', array( $this, 'onPost' ), 20, 1 );
		add_filter( 'etch/dynamic_data/global_context', array( $this, 'onGlobalContext' ), 20, 1 );
	}

	public function onPost( mixed $data ): mixed {
		if ( ! $this->context->translating() || ! is_array( $data ) || ! is_array( $data['woo'] ?? null ) ) {
			return $data;
		}
		$data['woo'] = $this->productWoo( $data['woo'], $this->context->code() );
		return $data;
	}

	public function onGlobalContext( mixed $global ): mixed {
		if ( ! $this->context->translating() || ! is_array( $global ) || ! is_array( $global['woo'] ?? null ) ) {
			return $global;
		}
		$woo = $global['woo'];
		foreach ( array( 'shop', 'cart', 'order', 'account' ) as $root ) {
			if ( array_key_exists( $root, $woo ) ) {
				$woo[ $root ] = self::wrap( $woo[ $root ], fn( $v ) => $this->$root( $v ) );
			}
		}
		$global['woo'] = $woo;
		return $global;
	}

	/**
	 * @param array<string,mixed> $woo
	 * @return array<string,mixed>
	 */
	private function productWoo( array $woo, string $lang ): array {
		if ( is_array( $woo['attributes'] ?? null ) ) {
			$woo['attributes'] = $this->nestedKey( $woo['attributes'], 'options', 'name', $lang, self::isCustomAttr( ... ) );
		}
		if ( array_key_exists( 'related_products', $woo ) ) {
			$woo['related_products'] = self::wrap( $woo['related_products'], fn( $c ) => $this->rowsKey( $c, 'title' ), true );
		}
		return $woo;
	}

	private static function isCustomAttr( mixed $attr ): bool {
		$slug = is_array( $attr ) && is_string( $attr['slug'] ?? null ) ? $attr['slug'] : '';
		return '' === $slug || ( ! str_starts_with( $slug, 'pa_' ) && ! ( function_exists( 'taxonomy_exists' ) && taxonomy_exists( $slug ) ) );
	}

	private function shop( mixed $shop ): mixed {
		if ( is_array( $shop ) && array_key_exists( 'products', $shop ) ) {
			$shop['products'] = self::wrap( $shop['products'], fn( $c ) => $this->rowsKey( $c, 'title' ) );
		}
		return $shop;
	}

	private function cart( mixed $cart ): mixed {
		if ( ! is_array( $cart ) ) {
			return $cart;
		}
		if ( $this->context->translating() && is_array( $cart['items'] ?? null ) ) {
			$lang  = $this->context->code();
			$items = $this->order_items->lineNames( $cart['items'], $lang );
			foreach ( $items as $i => $item ) {
				if ( is_array( $item ) && is_array( $item['woo'] ?? null ) ) {
					$item['woo'] = $this->productWoo( $item['woo'], $lang );
					$items[ $i ] = $item;
				}
			}
			$cart['items'] = $items;
		}
		if ( array_key_exists( 'shipping_rates', $cart ) ) {
			$cart['shipping_rates'] = self::wrap( $cart['shipping_rates'], fn( $p ) => is_array( $p ) && $this->context->translating() ? $this->nestedKey( $p, 'rates', 'name', $this->context->code() ) : $p );
		}
		return $cart;
	}

	private function order( mixed $order ): mixed {
		if ( $this->context->translating() && is_array( $order ) && is_array( $order['items'] ?? null ) ) {
			$order['items'] = $this->order_items->lineNames( $order['items'], $this->context->code() );
		}
		return $order;
	}

	private function account( mixed $account ): mixed {
		if ( is_array( $account ) && array_key_exists( 'orders', $account ) ) {
			$account['orders'] = self::wrap( $account['orders'], fn( $o ) => is_array( $o ) ? array_map( $this->order( ... ), $o ) : $o );
		}
		return $account;
	}

	private function rowsKey( mixed $rows, string $key ): mixed {
		if ( ! $this->context->translating() || ! is_array( $rows ) ) {
			return $rows;
		}
		$first = $this->nestedKey( array( array( 'rows' => $rows ) ), 'rows', $key, $this->context->code() )[0] ?? null;
		return is_array( $first ) ? ( $first['rows'] ?? $rows ) : $rows;
	}

	/**
	 * @param array<int,mixed> $groups
	 * @return array<int,mixed>
	 */
	private function nestedKey( array $groups, string $list_key, string $field, string $lang, ?callable $allow = null ): array {
		$texts = array();
		foreach ( $groups as $g ) {
			if ( ! is_array( $g ) || ! is_array( $g[ $list_key ] ?? null ) || ( null !== $allow && ! $allow( $g ) ) ) {
				continue;
			}
			foreach ( $g[ $list_key ] as $row ) {
				if ( is_array( $row ) && is_string( $row[ $field ] ?? null ) && '' !== $row[ $field ] ) {
					$texts[] = $row[ $field ];
				}
			}
		}
		if ( array() === $texts ) {
			return $groups;
		}
		if ( null !== $this->prime ) {
			( $this->prime )( array_values( array_unique( $texts ) ), $lang );
		}
		foreach ( $groups as $i => $g ) {
			if ( ! is_array( $g ) || ! is_array( $g[ $list_key ] ?? null ) || ( null !== $allow && ! $allow( $g ) ) ) {
				continue;
			}
			$list = $g[ $list_key ];
			foreach ( $list as $j => $row ) {
				if ( is_array( $row ) && is_string( $row[ $field ] ?? null ) && '' !== $row[ $field ] ) {
					$row[ $field ] = ( $this->translate )( $row[ $field ], $lang ) ?? $row[ $field ];
					$list[ $j ]    = $row;
				}
			}
			$g[ $list_key ] = $list;
			$groups[ $i ]   = $g;
		}
		return $groups;
	}

	private static function wrap( mixed $value, callable $fn, bool $encode = false ): mixed {
		if ( is_object( $value ) && method_exists( $value, 'resolve' ) ) {
			$deferred = '\Etch\Blocks\Global\DynamicContent\DeferredValue';
			return class_exists( $deferred )
				? new $deferred( static fn() => $fn( $value->resolve() ), $encode )
				: $fn( $value->resolve() );
		}
		return $fn( $value );
	}
}
