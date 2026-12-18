<?php
/**
 * A component's prop trees and their values: the translatable-leaf and defaults trees, the values an instance
 * and the defaults hold, and the translation of each (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Blocks;

final class EtchPropValues {

	/** Tree sentinel: a list/repeater prop whose elements share a schema subtree or ANY_NODE. */
	public const LIST_NODE = '__zl_list';
	/** Tree sentinel: an untyped object/array whose text leaves are walked recursively with key/value guards. */
	public const ANY_NODE = '__zl_any';
	/** Defaults sentinel: per-item sub-property defaults for a typed repeater prop. */
	private const LIST_ITEM_DEFAULTS = '__zl_item_defaults';

	/** Lowercase keys skipped when walking untyped JSON/array/object component props. */
	private const SKIP_KEYS = array(
		'id' => true, 'key' => true, 'slug' => true, 'type' => true, 'kind' => true,
		'variant' => true, 'theme' => true, 'color' => true, 'bg' => true, 'background' => true,
		'icon' => true, 'class' => true, 'classname' => true, 'classes' => true, 'style' => true,
		'href' => true, 'url' => true, 'src' => true, 'email' => true, 'mail' => true,
		'phone' => true, 'tel' => true, 'target' => true, 'rel' => true, 'align' => true,
		'size' => true, 'layout' => true, 'status' => true, 'format' => true, 'code' => true,
		'lang' => true, 'locale' => true, 'ref' => true, 'uid' => true, 'uuid' => true, 'tag' => true,
	);

	/** @var array<int,array<string,mixed>> ref => translatable-leaf tree (true = leaf, array = group). */
	private array $tree_cache = array();

	/** @var array<int,true> the components whose tree is being decided right now (translatableTree()). */
	private array $deciding = array();

	/** @var int[] every component decided since the outermost decision began (settleCycle()). */
	private array $decided = array();

	/** Did a decision since the outermost one began read a tree still being decided? */
	private bool $read_undecided = false;

	/** @var array<int,array<string,mixed>> ref => prop defaults in the same tree shape. */
	private array $defaults_cache = array();

	/** @var array<int,array<int,array<string,mixed>>> component ref => raw props meta. */
	private array $props_meta_cache = array();

	/** Which props are identifiers (withoutIdentifiers()). */
	private readonly EtchPropUses $uses;

	public function __construct() {
		$this->uses = new EtchPropUses( $this );
	}

	/**
	 * Translatable-leaf tree for a component ref, in the shape of INSTANCE attribute values: `key => true` (string
	 * leaf) or `key => array(...)` (group).
	 *
	 * @return array<string,mixed>
	 */
	public function translatableTree( int $component_id ): array {
		if ( isset( $this->tree_cache[ $component_id ] ) ) {
			if ( isset( $this->deciding[ $component_id ] ) ) {
				$this->read_undecided = true;
			}
			return $this->tree_cache[ $component_id ];
		}
		$tree = $this->buildTranslatableTree( $this->propsMeta( $component_id ) );
		// Stored BEFORE the definition is read: a component that nests itself, directly
		// or through others, asks for its own tree while it is being decided and is
		// handed the type-gated one — each of its props read as text, the side that
		// changes nothing — and the recursion ends there; settleCycle() then decides the
		// cycle whole, so the answer does not depend on where the request came in.
		$this->tree_cache[ $component_id ] = $tree;
		if ( array() === $tree ) {
			return $tree;
		}
		$outermost                         = array() === $this->deciding;
		$this->deciding[ $component_id ]   = true;
		$this->decided[]                   = $component_id;
		$this->tree_cache[ $component_id ] = $this->uses->withoutIdentifiers( $component_id, $tree );
		unset( $this->deciding[ $component_id ] );
		if ( $outermost ) {
			if ( $this->read_undecided ) {
				$this->settleCycle();
			}
			$this->decided        = array();
			$this->read_undecided = false;
		}
		return $this->tree_cache[ $component_id ];
	}

	/**
	 * A cycle is decided whole: a decision that read a component still being decided read it as all text, so a
	 * memoized answer would depend on which component the request reached first.
	 */
	private function settleCycle(): void {
		$ids = $this->decided;
		do {
			$moved = false;
			foreach ( $ids as $id ) {
				$tree = $this->uses->withoutIdentifiers( $id, $this->buildTranslatableTree( $this->propsMeta( $id ) ) );
				if ( $tree !== $this->tree_cache[ $id ] ) {
					$this->tree_cache[ $id ] = $tree;
					$moved                   = true;
				}
			}
		} while ( $moved );
	}

	/**
	 * Prop DEFAULT values for a component ref, in the same shape as
	 * translatableTree() but carrying every scalar default (translatable or
	 * not) — swap() synthesizes full group values from it, so non-translatable
	 * siblings must ride along untouched.
	 *
	 * @return array<string,mixed>
	 */
	public function defaultsTree( int $component_id ): array {
		if ( ! isset( $this->defaults_cache[ $component_id ] ) ) {
			$this->defaults_cache[ $component_id ] = $this->buildDefaultsTree( $this->propsMeta( $component_id ) );
		}
		return $this->defaults_cache[ $component_id ];
	}

	/**
	 * A component's raw property definitions, read once per request. Several render-path methods need them;
	 * without this each call re-fetches the meta and re-scans the array.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function propsMeta( int $component_id ): array {
		if ( isset( $this->props_meta_cache[ $component_id ] ) ) {
			return $this->props_meta_cache[ $component_id ];
		}
		$props = get_post_meta( $component_id, 'etch_component_properties', true );
		return $this->props_meta_cache[ $component_id ] = ( is_array( $props ) ? $props : array() );
	}

	/**
	 * @param array<int,array<string,mixed>> $props
	 * @return array<string,mixed>
	 */
	private function buildTranslatableTree( array $props ): array {
		$tree = array();
		foreach ( $props as $prop ) {
			if ( ! is_array( $prop ) ) {
				continue;
			}
			$type        = is_array( $prop['type'] ?? null ) ? $prop['type'] : array();
			$primitive   = $type['primitive'] ?? '';
			$specialized = $type['specialized'] ?? '';

			if ( 'condition' === $specialized ) {
				$children = $prop['properties'] ?? array();
				if ( is_array( $children ) ) {
					$tree = $tree + $this->buildTranslatableTree( $children );
				}
				continue;
			}

			$key = is_scalar( $prop['key'] ?? null ) ? (string) $prop['key'] : '';
			if ( '' === $key ) {
				continue;
			}

			if ( 'object' === $primitive && 'group' === $specialized ) {
				$children = $prop['properties'] ?? array();
				$subtree  = is_array( $children ) ? $this->buildTranslatableTree( $children ) : array();
				if ( ! empty( $subtree ) ) {
					$tree[ $key ] = $subtree;
				}
				continue;
			}

			if ( 'array' === $primitive && 'repeater' === $specialized ) {
				$children = $prop['properties'] ?? array();
				$subtree  = is_array( $children ) ? $this->buildTranslatableTree( $children ) : array();
				if ( ! empty( $subtree ) ) {
					$tree[ $key ] = array( self::LIST_NODE => $subtree );
				}
				continue;
			}

			if ( ( 'array' === $primitive && '' === $specialized ) || ( 'string' === $primitive && 'array' === $specialized ) ) {
				$tree[ $key ] = array( self::LIST_NODE => self::ANY_NODE );
				continue;
			}

			if ( 'object' === $primitive && '' === $specialized ) {
				$tree[ $key ] = array( self::ANY_NODE => true );
				continue;
			}

			if ( self::is_translatable_prop_type( $prop ) ) {
				$tree[ $key ] = true;
			}
		}
		return $tree;
	}

	/**
	 * @param array<int,array<string,mixed>> $props
	 * @return array<string,mixed>
	 */
	private function buildDefaultsTree( array $props ): array {
		$tree = array();
		foreach ( $props as $prop ) {
			if ( ! is_array( $prop ) ) {
				continue;
			}
			$type        = is_array( $prop['type'] ?? null ) ? $prop['type'] : array();
			$primitive   = $type['primitive'] ?? '';
			$specialized = $type['specialized'] ?? '';

			if ( 'condition' === $specialized ) {
				// The condition's own default is its expression — never carried.
				$children = $prop['properties'] ?? array();
				if ( is_array( $children ) ) {
					$tree = $tree + $this->buildDefaultsTree( $children );
				}
				continue;
			}

			$key = is_scalar( $prop['key'] ?? null ) ? (string) $prop['key'] : '';
			if ( '' === $key ) {
				continue;
			}

			if ( 'object' === $primitive && 'group' === $specialized ) {
				$children = $prop['properties'] ?? array();
				$sub      = is_array( $children ) ? $this->buildDefaultsTree( $children ) : array();
				if ( ! empty( $sub ) ) {
					$tree[ $key ] = $sub;
				}
				continue;
			}

			if ( 'array' === $primitive && 'repeater' === $specialized ) {
				$children      = $prop['properties'] ?? array();
				$item_defaults = is_array( $children ) ? $this->buildDefaultsTree( $children ) : array();
				$default       = $prop['default'] ?? null;
				$entry         = array();
				if ( is_array( $default ) || is_string( $default ) ) {
					$entry[ self::LIST_NODE ] = $default;
				}
				if ( ! empty( $item_defaults ) ) {
					$entry[ self::LIST_ITEM_DEFAULTS ] = $item_defaults;
				}
				if ( ! empty( $entry ) ) {
					$tree[ $key ] = $entry;
				}
				continue;
			}

			$default = $prop['default'] ?? null;
			if ( is_scalar( $default ) || is_array( $default ) ) {
				$tree[ $key ] = $default;
			}
		}
		return $tree;
	}

	/**
	 * Collect raw candidate values from component INSTANCE attributes, decoding Etch's group serialization.
	 *
	 * @param array<int|string,mixed> $attrs
	 * @param array<int|string,mixed> $tree
	 * @param string[]                $values
	 */
	public function collectInstanceValues( array $attrs, array $tree, array &$values ): void {
		foreach ( $attrs as $key => $value ) {
			$node = $tree[ $key ] ?? null;
			if ( null === $node ) {
				continue;
			}
			if ( is_array( $node ) && array_key_exists( self::LIST_NODE, $node ) ) {
				$this->collectListValue( $value, $node[ self::LIST_NODE ], $values );
				continue;
			}
			if ( is_array( $node ) && array_key_exists( self::ANY_NODE, $node ) ) {
				$this->collectAnyValue( $value, $values );
				continue;
			}
			// OBJECT-form group: the block JSON held a real object, not Etch's "{{…}}" string, so there
			// is no serialization to guard. Etch reads this shape (imports, hand-authored blocks).
			if ( is_array( $value ) ) {
				if ( is_array( $node ) ) {
					$this->collectInstanceValues( $value, $node, $values );
				}
				continue;
			}
			if ( ! is_string( $value ) ) {
				continue;
			}
			if ( true === $node ) {
				if ( null !== self::decodeListValue( $value ) ) {
					$this->collectListValue( $value, self::ANY_NODE, $values );
				} else {
					$values[] = $value;
				}
				continue;
			}
			$decoded = EtchFormat::decodeGroupValue( $value );
			if ( is_array( $decoded ) && is_array( $node ) && EtchFormat::encodeGroupValue( $decoded ) === $value ) {
				$this->collectInstanceValues( $decoded, $node, $values );
			}
		}
	}

	/**
	 * @param array<string,mixed> $tree
	 * @param array<string,mixed> $defaults
	 * @param string[] $out
	 */
	public function collectDefaultValues( array $tree, array $defaults, array &$out ): void {
		foreach ( $tree as $key => $node ) {
			$default = $defaults[ $key ] ?? null;
			if ( true === $node ) {
				if ( is_string( $default ) ) {
					if ( null !== self::decodeListValue( $default ) ) {
						$this->collectListValue( $default, self::ANY_NODE, $out );
					} else {
						$out[] = $default;
					}
				}
			} elseif ( is_array( $node ) && array_key_exists( self::LIST_NODE, $node ) ) {
				$item_node = $node[ self::LIST_NODE ];
				if ( is_array( $default ) && ( array_key_exists( self::LIST_NODE, $default ) || array_key_exists( self::LIST_ITEM_DEFAULTS, $default ) ) ) {
					if ( array_key_exists( self::LIST_NODE, $default ) ) {
						$this->collectListValue( $default[ self::LIST_NODE ], $item_node, $out );
					}
					if ( is_array( $item_node ) && is_array( $default[ self::LIST_ITEM_DEFAULTS ] ?? null ) ) {
						$this->collectDefaultValues( $item_node, $default[ self::LIST_ITEM_DEFAULTS ], $out );
					}
				} elseif ( null !== $default ) {
					$this->collectListValue( $default, $item_node, $out );
				}
			} elseif ( is_array( $node ) && array_key_exists( self::ANY_NODE, $node ) ) {
				if ( null !== $default ) {
					$this->collectAnyValue( $default, $out );
				}
			} elseif ( is_array( $node ) && is_array( $default ) ) {
				$this->collectDefaultValues( $node, $default, $out );
			}
		}
	}

	/**
	 * Translate a component instance-attribute value against its tree node, recursing into "{{...}}" groups.
	 *
	 * @param mixed $node
	 * @param mixed $default defaults subtree for $node
	 * @param callable(string,bool=,bool=,array<int,int>|null=,array<int,string>|null=):(string|null) $translate
	 */
	public function translatePropValue( string $value, $node, $default, callable $translate, bool $as_written = false ): ?string {
		if ( true === $node ) {
			$list = self::decodeListValue( $value );
			if ( null !== $list ) {
				$changed = false;
				$swapped = $this->translateListItems( $list['items'], self::ANY_NODE, null, $translate, $changed, $as_written );
				return $changed ? self::encodeListValue( $swapped, $list['wrap'] ) : null;
			}
			return $as_written ? null : $translate( $value, false );
		}
		if ( ! is_array( $node ) ) {
			return null;
		}
		if ( array_key_exists( self::LIST_NODE, $node ) ) {
			$list = self::decodeListValue( $value );
			if ( null === $list ) {
				return null;
			}
			$item_defaults = is_array( $default ) && is_array( $default[ self::LIST_ITEM_DEFAULTS ] ?? null ) ? $default[ self::LIST_ITEM_DEFAULTS ] : null;
			$changed       = false;
			$swapped       = $this->translateListItems( $list['items'], $node[ self::LIST_NODE ], $item_defaults, $translate, $changed, $as_written );
			return $changed ? self::encodeListValue( $swapped, $list['wrap'] ) : null;
		}
		if ( array_key_exists( self::ANY_NODE, $node ) ) {
			return $this->translateAnyString( $value, $translate, $as_written );
		}
		$decoded = EtchFormat::decodeGroupValue( $value );
		if ( null === $decoded || EtchFormat::encodeGroupValue( $decoded ) !== $value ) {
			return null;
		}
		$default_arr = is_array( $default ) ? $default : array();
		// This group's own refusals, before the walk that cannot see them: the loop
		// below iterates the TREE, so a sub-prop the gate refused (the select inside
		// a group) is passed over in silence.
		self::noteRefused( $decoded, $node, $default_arr, $translate );
		$changed     = false;
		foreach ( $node as $key => $child ) {
			$child_default = $default_arr[ $key ] ?? null;
			if ( array_key_exists( $key, $decoded ) ) {
				// Set on the instance → translate the page's own value.
				// A nested OBJECT inside a string-form group: collection descends into it, so render
				// must too, or it is collected but unservable. It goes back as an object.
				if ( is_array( $decoded[ $key ] ) ) {
					if ( is_array( $child ) ) {
						$inner            = false;
						$decoded[ $key ]  = $this->translatePropArray( $decoded[ $key ], $child, $child_default, $translate, $inner, $as_written );
						$changed          = $changed || $inner;
					}
					continue;
				}
				if ( ! is_string( $decoded[ $key ] ) ) {
					continue;
				}
				$new = $this->translatePropValue( $decoded[ $key ], $child, $child_default, $translate, $as_written );
				if ( null !== $new && $new !== $decoded[ $key ] ) {
					$decoded[ $key ] = $new;
					$changed         = true;
				}
			} elseif ( true === $child && is_string( $child_default ) ) {
				// Omitted leaf → Etch would serve the source default; inject the
				// translated default instead (null = untranslated → leave absent
				// so Etch's own source fallback applies).
				$t = $translate( $child_default, false );
				if ( null !== $t ) {
					$decoded[ $key ] = $t;
					$changed         = true;
				}
			} elseif ( is_array( $child ) && is_array( $child_default ) ) {
				// Omitted nested group → synthesize its translated defaults.
				$inner = false;
				$sub   = $this->translateDefaultGroup( $child_default, $child, $translate, $inner );
				if ( $inner ) {
					$decoded[ $key ] = EtchFormat::encodeGroupValue( $sub );
					$changed         = true;
				}
			}
		}
		return $changed ? EtchFormat::encodeGroupValue( $decoded ) : null;
	}

	/**
	 * translatePropValue's group branch for a value that is already an ARRAY: same cases, each level handed back
	 * in the shape it arrived in.
	 *
	 * @param array<int|string,mixed> $value
	 * @param mixed                   $node
	 * @param mixed                   $default
	 * @return array<int|string,mixed>
	 */
	public function translatePropArray( array $value, $node, $default, callable $translate, bool &$changed, bool $as_written = false ): array {
		if ( ! is_array( $node ) ) {
			return $value;
		}
		if ( array_key_exists( self::LIST_NODE, $node ) ) {
			$item_defaults = is_array( $default ) && is_array( $default[ self::LIST_ITEM_DEFAULTS ] ?? null ) ? $default[ self::LIST_ITEM_DEFAULTS ] : null;
			return $this->translateListItems( $value, $node[ self::LIST_NODE ], $item_defaults, $translate, $changed, $as_written );
		}
		if ( array_key_exists( self::ANY_NODE, $node ) ) {
			return $this->translateAnyArray( $value, $translate, $changed, $as_written );
		}
		$default_arr = is_array( $default ) ? $default : array();
		// Object form, same rule as the string form beside it: the walk is over the
		// tree, so what the tree does not hold is named here or nowhere.
		self::noteRefused( $value, $node, $default_arr, $translate );
		foreach ( $node as $key => $child ) {
			$child_default = $default_arr[ $key ] ?? null;
			if ( array_key_exists( $key, $value ) ) {
				if ( is_array( $value[ $key ] ) ) {
					$inner          = false;
					$value[ $key ]  = $this->translatePropArray( $value[ $key ], $child, $child_default, $translate, $inner, $as_written );
					$changed        = $changed || $inner;
					continue;
				}
				if ( ! is_string( $value[ $key ] ) ) {
					continue;
				}
				$new = $this->translatePropValue( $value[ $key ], $child, $child_default, $translate, $as_written );
				if ( null !== $new && $new !== $value[ $key ] ) {
					$value[ $key ] = $new;
					$changed       = true;
				}
			} elseif ( true === $child && is_string( $child_default ) ) {
				$t = $translate( $child_default, false );
				if ( null !== $t ) {
					$value[ $key ] = $t;
					$changed       = true;
				}
			} elseif ( is_array( $child ) && is_array( $child_default ) ) {
				// Omitted nested group, injected as an ARRAY — the shape of the level it
				// is being injected INTO, not Etch's string form.
				$inner = false;
				$sub   = $this->translateDefaultGroup( $child_default, $child, $translate, $inner );
				if ( $inner ) {
					$value[ $key ] = $sub;
					$changed       = true;
				}
			}
		}
		return $value;
	}

	/**
	 * Translate a group's DEFAULT values into the shape of an instance attribute: nested groups become
	 * "{{...}}" strings, leaves are swapped. $changed false lets the caller skip the synthesis.
	 *
	 * @param array<int|string,mixed> $defaults
	 * @param array<int|string,mixed> $tree
	 * @param callable(string,bool=,bool=,array<int,int>|null=,array<int,string>|null=):(string|null) $translate
	 * @return array<int|string,mixed>
	 */
	public function translateDefaultGroup( array $defaults, array $tree, callable $translate, bool &$changed ): array {
		$out = array();
		foreach ( $defaults as $key => $value ) {
			$node = $tree[ $key ] ?? null;
			if ( is_array( $value ) ) {
				$inner       = false;
				$sub         = $this->translateDefaultGroup( $value, is_array( $node ) ? $node : array(), $translate, $inner );
				$out[ $key ] = EtchFormat::encodeGroupValue( $sub );
				$changed     = $changed || $inner;
			} elseif ( true === $node && is_string( $value ) ) {
				$swapped     = $translate( $value, false );
				$out[ $key ] = $swapped ?? $value;
				$changed     = $changed || ( null !== $swapped );
			} else {
				// A DEFAULT the gate refused, and this branch is where it is printed:
				// the instance omitted the prop, so Etch serves this value verbatim.
				// It rides along untouched, which is right — and it must also be
				// named, or the seam translates the very default the gate refused.
				self::noteRefusedValue( $value, $translate );
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $prop
	 */
	private static function is_translatable_prop_type( array $prop ): bool {
		$type        = is_array( $prop['type'] ?? null ) ? $prop['type'] : array();
		$primitive   = $type['primitive'] ?? '';
		$specialized = $type['specialized'] ?? '';
		return 'string' === $primitive && '' === $specialized;
	}

	/**
	 * Say what the type gate refused, one level of one prop bag.
	 *
	 * @param array<int|string,mixed> $values   what this level of the instance holds
	 * @param array<int|string,mixed> $tree     the translatable subtree for this level
	 * @param mixed                   $defaults the defaults subtree for this level
	 * @param callable(string,bool=,bool=,array<int,int>|null=,array<int,string>|null=):(string|null) $translate
	 */
	public static function noteRefused( array $values, array $tree, $defaults, callable $translate ): void {
		foreach ( $values as $key => $value ) {
			if ( ! array_key_exists( $key, $tree ) ) {
				self::noteRefusedValue( $value, $translate );
			}
		}
		if ( ! is_array( $defaults ) ) {
			return;
		}
		foreach ( $defaults as $key => $value ) {
			if ( ! array_key_exists( $key, $tree ) && ! array_key_exists( $key, $values ) ) {
				self::noteRefusedValue( $value, $translate );
			}
		}
	}

	/**
	 * One refused value, whatever shape it arrived in. A refused GROUP is real (all its leaves fail
	 * the gate, so it has no subtree); "{{…}}" string or array, it is descended for its leaves.
	 *
	 * @param mixed $value
	 * @param callable(string,bool=,bool=,array<int,int>|null=,array<int,string>|null=):(string|null) $translate
	 */
	private static function noteRefusedValue( $value, callable $translate ): void {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				self::noteRefusedValue( $item, $translate );
			}
			return;
		}
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return;
		}
		$decoded = EtchFormat::decodeGroupValue( $value );
		if ( is_array( $decoded ) ) {
			foreach ( $decoded as $item ) {
				self::noteRefusedValue( $item, $translate );
			}
			return;
		}
		$translate( $value, false, true );
	}

	/**
	 * Decode a JSON array string (`"[...]"` or Etch-wrapped `"{[...]}"`). Returns null for any other string.
	 *
	 * @return array{items:array<int|string,mixed>,wrap:bool}|null
	 */
	public static function decodeListValue( string $value ): ?array {
		$trimmed = trim( $value );
		if ( str_starts_with( $trimmed, '{[' ) && str_ends_with( $trimmed, ']}' ) ) {
			$inner = substr( $trimmed, 1, -1 );
			$wrap  = true;
		} elseif ( str_starts_with( $trimmed, '[' ) && str_ends_with( $trimmed, ']' ) ) {
			$inner = $trimmed;
			$wrap  = false;
		} else {
			return null;
		}
		$decoded = json_decode( $inner, true );
		if ( ! is_array( $decoded ) || JSON_ERROR_NONE !== json_last_error() ) {
			return null;
		}
		return array( 'items' => $decoded, 'wrap' => $wrap );
	}

	/**
	 * @param array<int|string,mixed> $items
	 */
	public static function encodeListValue( array $items, bool $wrap ): string {
		$json = (string) wp_json_encode( $items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return $wrap ? '{' . $json . '}' : $json;
	}

	/**
	 * Translate an omitted list/repeater prop's default value (array or JSON string), preserving shape.
	 *
	 * @param array<string,mixed> $node
	 * @param mixed               $default
	 * @param callable(string,bool=,bool=,array<int,int>|null=,array<int,string>|null=):(string|null) $translate
	 * @return mixed
	 */
	public function translateDefaultList( array $node, $default, callable $translate ) {
		$item_node     = $node[ self::LIST_NODE ];
		$item_defaults = null;
		$raw_list      = $default;
		if ( is_array( $default ) && ( array_key_exists( self::LIST_NODE, $default ) || array_key_exists( self::LIST_ITEM_DEFAULTS, $default ) ) ) {
			$raw_list      = $default[ self::LIST_NODE ] ?? null;
			$item_defaults = is_array( $default[ self::LIST_ITEM_DEFAULTS ] ?? null ) ? $default[ self::LIST_ITEM_DEFAULTS ] : null;
		}
		if ( is_array( $raw_list ) ) {
			$changed = false;
			$swapped = $this->translateListItems( $raw_list, $item_node, $item_defaults, $translate, $changed, false );
			return $changed ? $swapped : null;
		}
		if ( is_string( $raw_list ) ) {
			$list = self::decodeListValue( $raw_list );
			if ( null !== $list ) {
				$changed = false;
				$swapped = $this->translateListItems( $list['items'], $item_node, $item_defaults, $translate, $changed, false );
				return $changed ? self::encodeListValue( $swapped, $list['wrap'] ) : null;
			}
		}
		return null;
	}

	/**
	 * @param mixed               $value
	 * @param array<string,mixed>|string $item_node
	 * @param string[]            $values
	 */
	private function collectListValue( $value, $item_node, array &$values ): void {
		if ( is_string( $value ) ) {
			$list = self::decodeListValue( $value );
			if ( null === $list ) {
				return;
			}
			$value = $list['items'];
		}
		if ( ! is_array( $value ) ) {
			return;
		}
		foreach ( $value as $item ) {
			if ( self::ANY_NODE === $item_node ) {
				$this->collectAnyNode( $item, null, $values );
			} elseif ( is_array( $item ) && is_array( $item_node ) ) {
				$this->collectInstanceValues( $item, $item_node, $values );
			}
		}
	}

	/**
	 * @param mixed    $value
	 * @param string[] $values
	 */
	private function collectAnyValue( $value, array &$values ): void {
		if ( is_string( $value ) ) {
			$decoded = EtchFormat::decodeGroupValue( $value );
			if ( ! is_array( $decoded ) ) {
				$trimmed = trim( $value );
				if ( str_starts_with( $trimmed, '{' ) && str_ends_with( $trimmed, '}' ) ) {
					$json = json_decode( $trimmed, true );
					if ( is_array( $json ) && JSON_ERROR_NONE === json_last_error() ) {
						$decoded = $json;
					}
				}
			}
			if ( is_array( $decoded ) ) {
				$this->collectAnyNode( $decoded, null, $values );
			}
			return;
		}
		if ( is_array( $value ) ) {
			$this->collectAnyNode( $value, null, $values );
		}
	}

	/**
	 * @param mixed           $value
	 * @param int|string|null $key
	 * @param string[]        $values
	 */
	private function collectAnyNode( $value, $key, array &$values ): void {
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $child ) {
				$this->collectAnyNode( $child, $k, $values );
			}
			return;
		}
		if ( is_string( $value ) && self::isTranslatableUntypedLeaf( $key, $value ) ) {
			$values[] = $value;
		}
	}

	/**
	 * @param array<int|string,mixed>      $items
	 * @param mixed                        $item_node
	 * @param array<int|string,mixed>|null $item_defaults
	 * @param callable(string,bool=,bool=,array<int,int>|null=,array<int,string>|null=):(string|null) $translate
	 * @return array<int|string,mixed>
	 */
	private function translateListItems( array $items, $item_node, ?array $item_defaults, callable $translate, bool &$changed, bool $as_written ): array {
		foreach ( $items as $i => $item ) {
			if ( self::ANY_NODE === $item_node ) {
				if ( is_array( $item ) ) {
					$inner       = false;
					$items[ $i ] = $this->translateAnyArray( $item, $translate, $inner, $as_written );
					$changed     = $changed || $inner;
				} elseif ( ! $as_written && is_string( $item ) && self::isTranslatableUntypedLeaf( null, $item ) ) {
					$t = $translate( $item, false );
					if ( null !== $t && $t !== $item ) {
						$items[ $i ] = $t;
						$changed     = true;
					}
				}
			} elseif ( is_array( $item ) && is_array( $item_node ) ) {
				$inner       = false;
				$items[ $i ] = $this->translatePropArray( $item, $item_node, $item_defaults, $translate, $inner, $as_written );
				$changed     = $changed || $inner;
			}
		}
		return $items;
	}

	/**
	 * @param array<int|string,mixed> $value
	 * @param callable(string,bool=,bool=,array<int,int>|null=,array<int,string>|null=):(string|null) $translate
	 * @return array<int|string,mixed>
	 */
	private function translateAnyArray( array $value, callable $translate, bool &$changed, bool $as_written ): array {
		if ( $as_written ) {
			return $value;
		}
		foreach ( $value as $k => $child ) {
			if ( is_array( $child ) ) {
				$inner       = false;
				$value[ $k ] = $this->translateAnyArray( $child, $translate, $inner, false );
				$changed     = $changed || $inner;
			} elseif ( is_string( $child ) && self::isTranslatableUntypedLeaf( $k, $child ) ) {
				$t = $translate( $child, false );
				if ( null !== $t && $t !== $child ) {
					$value[ $k ] = $t;
					$changed     = true;
				}
			}
		}
		return $value;
	}

	/**
	 * @param callable(string,bool=,bool=,array<int,int>|null=,array<int,string>|null=):(string|null) $translate
	 */
	private function translateAnyString( string $value, callable $translate, bool $as_written ): ?string {
		if ( $as_written ) {
			return null;
		}
		$decoded = EtchFormat::decodeGroupValue( $value );
		if ( is_array( $decoded ) && EtchFormat::encodeGroupValue( $decoded ) === $value ) {
			$changed = false;
			$swapped = $this->translateAnyArray( $decoded, $translate, $changed, false );
			return $changed ? EtchFormat::encodeGroupValue( $swapped ) : null;
		}
		$trimmed = trim( $value );
		if ( str_starts_with( $trimmed, '{' ) && str_ends_with( $trimmed, '}' ) ) {
			$json = json_decode( $trimmed, true );
			if ( is_array( $json ) && JSON_ERROR_NONE === json_last_error() ) {
				$changed = false;
				$swapped = $this->translateAnyArray( $json, $translate, $changed, false );
				return $changed ? (string) wp_json_encode( $swapped, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : null;
			}
		}
		return null;
	}

	/**
	 * Guard for untyped JSON/array/object leaves: skips URLs, emails, booleans, numbers and technical keys/tokens.
	 *
	 * @param int|string|null $key
	 * @param mixed           $value
	 */
	public static function isTranslatableUntypedLeaf( $key, $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$trimmed = trim( $value );
		if ( '' === $trimmed ) {
			return false;
		}
		if ( is_string( $key ) && '' !== $key ) {
			$lower = strtolower( $key );
			if ( isset( self::SKIP_KEYS[ $lower ] ) || 1 === preg_match( '/(?:_id|_url|_href|_src|_class|_slug|_key|_email|_icon)$/', $lower ) ) {
				return false;
			}
		}
		if ( 1 === preg_match( '~^(?:https?://|mailto:|tel:|/|#)~i', $trimmed ) ) {
			return false;
		}
		if ( false !== filter_var( $trimmed, FILTER_VALIDATE_EMAIL ) ) {
			return false;
		}
		if ( 1 === preg_match( '/^#[0-9a-f]{3,8}$/i', $trimmed ) ) {
			return false;
		}
		// Skip machine tokens without spaces: snake_case, kebab-case, camelCase.
		if ( ! str_contains( $trimmed, ' ' ) && ( 1 === preg_match( '/^[a-z][a-z0-9]*(?:[-_][a-z0-9]+)+$/', $trimmed ) || 1 === preg_match( '/^[a-z]+[A-Z][a-zA-Z0-9]*$/', $trimmed ) ) ) {
			return false;
		}
		return true;
	}
}
