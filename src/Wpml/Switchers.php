<?php
/**
 * The `switchers` step: WPML's switchers replaced by ours, drawn per WPML's own settings, so they need no
 * bridge.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Bricks\Documents;
use ZeroLingua\Bricks\SwitcherElement;
use ZeroLingua\Compat\WpmlBridge;
use ZeroLingua\Elementor\Documents as ElementorDocuments;
use ZeroLingua\Store\WriteLog;

final class Switchers {

	/** Bricks' own element for WPML's switcher: it prints the action and nothing else, with the styles of any element. */
	private const BRICKS_ELEMENT = 'wpml-language-switcher';

	/** The Bricks metas a document keeps its trees in. */
	public const BRICKS_METAS = array( '_bricks_page_header_2', '_bricks_page_content_2', '_bricks_page_footer_2' );

	/** WPML's shortcodes that print a switcher. */
	public const SHORTCODES = array( 'wpml_language_selector_widget', 'wpml_language_selector_footer', 'wpml_language_switcher' );

	/** WPML's legacy widget id base. */
	public const WIDGET = 'icl_lang_sel_widget';

	/** Code that only calls WPML's switcher action. Pure — unit-tested. */
	public static function isSelectorCall( string $code ): bool {
		return 1 === preg_match( '/^\s*(?:<\?php)?\s*do_action\s*\(\s*([\'"])wpml_add_language_selector\1\s*\)\s*;?\s*(?:\?>)?\s*$/i', $code );
	}

	/**
	 * The switcher's options (Frontend\Switcher) as the Bricks element's settings: only the
	 * boxes that are ticked, as Bricks stores a checkbox. Pure.
	 *
	 * @param array{style?:string,show_flags?:bool,show_names?:bool,hide_active?:bool} $opts
	 * @return array<string,mixed>
	 */
	public static function bricksSettings( array $opts ): array {
		$out = array();
		if ( 'list' !== ( $opts['style'] ?? 'list' ) ) {
			$out['design'] = (string) $opts['style'];
		}
		if ( false === ( $opts['show_flags'] ?? true ) ) {
			$out['hideFlags'] = true;
		}
		if ( false === ( $opts['show_names'] ?? true ) ) {
			$out['hideNames'] = true;
		}
		if ( ! empty( $opts['hide_active'] ) ) {
			$out['hideActive'] = true;
		}
		return $out;
	}

	/** @param array{style?:string,show_flags?:bool,show_names?:bool,hide_active?:bool} $opts */
	public static function shortcode( array $opts ): string {
		$atts = '';
		if ( 'list' !== ( $opts['style'] ?? 'list' ) ) {
			$atts .= ' style="' . $opts['style'] . '"';
		}
		if ( false === ( $opts['show_flags'] ?? true ) ) {
			$atts .= ' show_flags="0"';
		}
		if ( false === ( $opts['show_names'] ?? true ) ) {
			$atts .= ' show_names="0"';
		}
		if ( ! empty( $opts['hide_active'] ) ) {
			$atts .= ' hide_active="1"';
		}
		return '[zero_lingua_switcher' . $atts . ']';
	}

	/** @param array{style?:string,show_flags?:bool,show_names?:bool,hide_active?:bool} $opts */
	public static function block( array $opts ): string {
		$attrs = array();
		if ( 'list' !== ( $opts['style'] ?? 'list' ) ) {
			$attrs['design'] = (string) $opts['style'];
		}
		if ( false === ( $opts['show_flags'] ?? true ) ) {
			$attrs['showFlags'] = false;
		}
		if ( false === ( $opts['show_names'] ?? true ) ) {
			$attrs['showNames'] = false;
		}
		if ( ! empty( $opts['hide_active'] ) ) {
			$attrs['hideActive'] = true;
		}
		return '<!-- wp:zero-lingua/switcher ' . ( array() === $attrs ? '' : wp_json_encode( $attrs ) . ' ' ) . '/-->';
	}

	/**
	 * A text with WPML's switcher shortcodes and blocks replaced by ours. Pure — unit-tested.
	 * An enclosing `[wpml_language_switcher]…[/wpml_language_switcher]` is left as it is.
	 *
	 * @param array{style?:string,show_flags?:bool,show_names?:bool,hide_active?:bool} $opts
	 */
	public static function inText( string $text, array $opts ): string {
		if ( ! str_contains( $text, 'wpml_language_s' ) && ! str_contains( $text, 'wp:wpml/language-switcher' ) ) {
			return $text;
		}
		// The block first: its inner content may carry nothing we should see as a shortcode.
		$text = (string) preg_replace_callback(
			'#<!--\s+wp:wpml/language-switcher(?:\s+\{.*?\})?\s*/-->|<!--\s+wp:wpml/language-switcher(?:\s+\{.*?\})?\s*-->.*?<!--\s+/wp:wpml/language-switcher\s+-->#s',
			static fn(): string => self::block( $opts ),
			$text
		);
		if ( str_contains( $text, '[/wpml_language_switcher]' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/\[(?:' . implode( '|', self::SHORTCODES ) . ')(?:\s[^\]]*)?\]/',
			static fn(): string => self::shortcode( $opts ),
			$text
		);
	}

	/**
	 * A Bricks tree with every WPML switcher replaced: Bricks' element for it (which keeps its styles) and the code
	 * elements that only call the action become our element, and the shortcodes in any string setting become ours.
	 *
	 * @param array<int|string,mixed>                                                  $tree
	 * @param array{style?:string,show_flags?:bool,show_names?:bool,hide_active?:bool} $opts
	 * @return array{0:array<int|string,mixed>,1:int,2:list<string>} the tree, how many replaced, the ones left
	 */
	public static function inTree( array $tree, array $opts ): array {
		$replaced = 0;
		$left     = array();
		foreach ( $tree as $i => $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			if ( self::BRICKS_ELEMENT === ( $node['name'] ?? '' ) ) {
				$node['name']     = SwitcherElement::NAME;
				$node['settings'] = self::bricksSettings( $opts ) + (array) ( $node['settings'] ?? array() );
				$tree[ $i ]       = $node;
				++$replaced;
				continue;
			}
			$code = is_array( $node['settings'] ?? null ) ? (string) ( $node['settings']['code'] ?? '' ) : '';
			if ( 'code' === ( $node['name'] ?? '' ) && str_contains( $code, 'wpml_add_language_selector' ) ) {
				if ( ! self::isSelectorCall( $code ) ) {
					$left[] = (string) ( $node['id'] ?? $i );
					continue;
				}
				$tree[ $i ] = array(
					'id'       => $node['id'] ?? '',
					'name'     => SwitcherElement::NAME,
					'parent'   => $node['parent'] ?? 0,
					'children' => array(),
					'settings' => self::bricksSettings( $opts ),
				) + ( isset( $node['label'] ) ? array( 'label' => $node['label'] ) : array() );
				++$replaced;
				continue;
			}
			if ( is_array( $node['settings'] ?? null ) ) {
				$before           = $node['settings'];
				$node['settings'] = self::inSettings( $node['settings'], $opts );
				if ( $node['settings'] !== $before ) {
					$tree[ $i ] = $node;
					++$replaced;
				}
			}
		}
		return array( $tree, $replaced, $left );
	}

	/**
	 * @param array<mixed>                                                             $settings
	 * @param array{style?:string,show_flags?:bool,show_names?:bool,hide_active?:bool} $opts
	 * @return array<mixed>
	 */
	private static function inSettings( array $settings, array $opts ): array {
		foreach ( $settings as $key => $value ) {
			if ( is_string( $value ) ) {
				$settings[ $key ] = self::inText( $value, $opts );
			} elseif ( is_array( $value ) ) {
				$settings[ $key ] = self::inSettings( $value, $opts );
			}
		}
		return $settings;
	}

	/**
	 * An Elementor `_elementor_data` tree with WPML switcher shortcodes replaced by ours inside widget settings
	 * (`shortcode`, `text-editor`, etc.).
	 *
	 * @param array<int,mixed>                                                         $tree
	 * @param array{style?:string,show_flags?:bool,show_names?:bool,hide_active?:bool} $opts
	 * @return array{0:array<int,mixed>,1:int,2:list<string>} the tree, how many replaced, the ones left
	 */
	public static function inElementorTree( array $tree, array $opts ): array {
		$replaced = 0;
		$left     = array();
		$walk     = static function ( array $nodes ) use ( &$walk, $opts, &$replaced, &$left ): array {
			foreach ( $nodes as $i => $node ) {
				if ( ! is_array( $node ) ) {
					continue;
				}
				if ( is_array( $node['settings'] ?? null ) ) {
					$before                  = $node['settings'];
					$nodes[ $i ]['settings'] = self::inSettings( $node['settings'], $opts );
					if ( $nodes[ $i ]['settings'] !== $before ) {
						++$replaced;
					}
					$encoded = (string) wp_json_encode( $nodes[ $i ]['settings'] );
					if ( str_contains( $encoded, 'wpml_language_s' ) || str_contains( $encoded, 'wpml_add_language_selector' ) ) {
						$left[] = (string) ( $node['id'] ?? $i );
					}
				}
				if ( is_array( $node['elements'] ?? null ) && array() !== $node['elements'] ) {
					$nodes[ $i ]['elements'] = $walk( $node['elements'] );
				}
			}
			return $nodes;
		};
		return array( $walk( $tree ), $replaced, $left );
	}

	// ----------------------------------------------------------- the site ==

	/**
	 * What the step would do here, and what it leaves to a person: the plan's section.
	 *
	 * @return array{bricks:int,elementor:int,content:int,widgets:int,by_hand:list<string>,menus:list<string>}
	 */
	public function plan(): array {
		$res = $this->walk( null );
		return array(
			'bricks'    => $res['bricks'],
			'elementor' => $res['elementor'],
			'content'   => $res['content'],
			'widgets'   => $res['widgets'],
			'by_hand'   => $res['by_hand'],
			'menus'     => $res['menus'],
		);
	}

	/**
	 * Do it, logged under $run.
	 *
	 * @return array{bricks:int,elementor:int,content:int,widgets:int,by_hand:list<string>,menus:list<string>,error?:string} counts, or `error` when the log refused an entry
	 */
	public function run( WriteLog $log, string $run ): array {
		return $this->walk( $log, $run );
	}

	/**
	 * @return array{bricks:int,elementor:int,content:int,widgets:int,by_hand:list<string>,menus:list<string>,error?:string}
	 */
	private function walk( ?WriteLog $log, string $run = '' ): array {
		global $wpdb;
		$opts = WpmlBridge::wpmlSelectorOptions();
		$out  = array(
			'bricks'    => 0,
			'elementor' => 0,
			'content'   => 0,
			'widgets'   => 0,
			'by_hand'   => array(),
			'menus'     => self::menusWithWpmlSwitcher(),
		);

		// BRICKS DOCUMENTS: every tree that names the element, the action or a shortcode.
		$in   = implode( ',', array_fill( 0, count( self::BRICKS_METAS ), '%s' ) );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT pm.post_id, pm.meta_key FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key IN ({$in}) AND p.post_status NOT IN ('trash','inherit','auto-draft') AND ( pm.meta_value LIKE %s OR pm.meta_value LIKE %s OR pm.meta_value LIKE %s )", ...array_merge( self::BRICKS_METAS, array( '%wpml_add_language_selector%', '%wpml_language_s%', '%' . $wpdb->esc_like( self::BRICKS_ELEMENT ) . '%' ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		foreach ( $rows as $row ) {
			$id   = (int) $row['post_id'];
			$key  = (string) $row['meta_key'];
			$tree = get_post_meta( $id, $key, true );
			if ( ! is_array( $tree ) ) {
				continue;
			}
			[ $after, $n, $left ] = self::inTree( $tree, $opts );
			foreach ( $left as $node_id ) {
				$out['by_hand'][] = sprintf( 'post %d (%s), Bricks code element %s: does more than print the switcher', $id, (string) get_the_title( $id ), $node_id );
			}
			if ( 0 === $n ) {
				continue;
			}
			$out['bricks'] += $n;
			if ( null === $log ) {
				continue;
			}
			if ( ! $log->append( $run, 'switchers', 'bricksmeta', $id . '|' . $key, $tree, $after ) ) {
				return $out + array( 'error' => 'The write log refused a Bricks tree; it was not changed.' );
			}
			update_post_meta( $id, $key, wp_slash( $after ) );
			self::bricksSaved( $id );
		}

		// BRICKS OPTIONS: global elements (a flat list of nodes) and components (each with its own).
		foreach ( array( 'bricks_global_elements', 'bricks_components' ) as $option ) {
			$value = get_option( $option );
			if ( ! is_array( $value ) || 1 !== preg_match( '/wpml[_-]/', (string) wp_json_encode( $value ) ) ) {
				continue;
			}
			$after = $value;
			$n     = 0;
			if ( 'bricks_global_elements' === $option ) {
				[ $after, $n ] = self::inTree( $value, $opts );
			} else {
				foreach ( $after as $c => $component ) {
					if ( is_array( $component ) && is_array( $component['elements'] ?? null ) ) {
						[ $after[ $c ]['elements'], $m ] = self::inTree( $component['elements'], $opts );
						$n                              += $m;
					}
				}
			}
			if ( 0 === $n ) {
				continue;
			}
			$out['bricks'] += $n;
			if ( null === $log ) {
				continue;
			}
			if ( ! $log->append( $run, 'switchers', 'option', $option, $value, $after ) ) {
				return $out + array( 'error' => 'The write log refused a Bricks option; it was not changed.' );
			}
			update_option( $option, $after );
		}

		// ELEMENTOR DOCUMENTS: `_elementor_data` JSON trees mentioning a WPML switcher.
		$el_rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_status NOT IN ('trash','inherit','auto-draft') AND ( pm.meta_value LIKE %s OR pm.meta_value LIKE %s )", ElementorDocuments::META_DATA, '%wpml_language_s%', '%wpml_add_language_selector%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $el_rows as $row ) {
			$id   = (int) $row['post_id'];
			$raw  = (string) $row['meta_value'];
			$tree = json_decode( $raw, true );
			if ( ! is_array( $tree ) ) {
				continue;
			}
			[ $after, $n, $left ] = self::inElementorTree( $tree, $opts );
			foreach ( $left as $node_id ) {
				$out['by_hand'][] = sprintf( 'post %d (%s), Elementor widget %s: custom WPML switcher markup', $id, (string) get_the_title( $id ), $node_id );
			}
			if ( 0 === $n ) {
				continue;
			}
			$out['elementor'] += $n;
			if ( null === $log ) {
				continue;
			}
			$after_json = wp_json_encode( $after );
			if ( ! is_string( $after_json ) ) {
				continue;
			}
			if ( ! $log->append( $run, 'switchers', 'elementormeta', $id . '|' . ElementorDocuments::META_DATA, $raw, $after_json ) ) {
				return $out + array( 'error' => 'The write log refused an Elementor tree; it was not changed.' );
			}
			update_post_meta( $id, ElementorDocuments::META_DATA, wp_slash( $after_json ) );
		}

		// POST CONTENT: posts, pages, templates, reusable blocks.
		$posts = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','inherit','auto-draft') AND ( post_content LIKE %s OR post_content LIKE %s )", '%wpml_language_s%', '%wp:wpml/language-switcher%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $posts as $post ) {
			$before = (string) $post['post_content'];
			$after  = self::inText( $before, $opts );
			if ( $after === $before ) {
				continue;
			}
			++$out['content'];
			if ( null === $log ) {
				continue;
			}
			if ( ! $log->append( $run, 'switchers', 'post_content', (string) $post['ID'], $before, $after ) ) {
				return $out + array( 'error' => 'The write log refused a post\'s content; it was not changed.' );
			}
			$wpdb->update( $wpdb->posts, array( 'post_content' => $after ), array( 'ID' => (int) $post['ID'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_post_cache( (int) $post['ID'] );
		}

		// WIDGETS: WPML's legacy widget, replaced by a block widget holding our block.
		$sidebars = get_option( 'sidebars_widgets' );
		if ( is_array( $sidebars ) && str_contains( (string) wp_json_encode( $sidebars ), self::WIDGET . '-' ) ) {
			$blocks       = get_option( 'widget_block' );
			$blocks       = is_array( $blocks ) ? $blocks : array( '_multiwidget' => 1 );
			$new_sidebars = $sidebars;
			$new_blocks   = $blocks;
			$next         = max( array_merge( array( 0 ), array_filter( array_keys( $blocks ), 'is_int' ) ) ) + 1;
			foreach ( $new_sidebars as $sidebar => $widgets ) {
				if ( ! is_array( $widgets ) ) {
					continue;
				}
				foreach ( $widgets as $w => $widget_id ) {
					if ( is_string( $widget_id ) && str_starts_with( $widget_id, self::WIDGET . '-' ) ) {
						$new_blocks[ $next ]            = array( 'content' => self::block( $opts ) );
						$new_sidebars[ $sidebar ][ $w ] = 'block-' . $next;
						++$next;
						++$out['widgets'];
					}
				}
			}
			if ( null !== $log && $out['widgets'] > 0 ) {
				if ( ! $log->append( $run, 'switchers', 'option', 'widget_block', get_option( 'widget_block', null ), $new_blocks )
					|| ! $log->append( $run, 'switchers', 'option', 'sidebars_widgets', $sidebars, $new_sidebars ) ) {
					return $out + array( 'error' => 'The write log refused the widgets; they were not changed.' );
				}
				update_option( 'widget_block', $new_blocks );
				update_option( 'sidebars_widgets', $new_sidebars );
			}
		}
		return $out;
	}

	/**
	 * The menus WPML added its switcher to by its own setting — no element to rewrite, so the
	 * plan says where it was.
	 *
	 * @return list<string>
	 */
	private static function menusWithWpmlSwitcher(): array {
		$stored = get_option( 'wpml_language_switcher' );
		$out    = array();
		foreach ( is_array( $stored ) && is_array( $stored['menus'] ?? null ) ? $stored['menus'] : array() as $menu_id => $unused ) {
			$menu  = wp_get_nav_menu_object( (int) $menu_id );
			$out[] = $menu ? (string) $menu->name : 'menu ' . (int) $menu_id;
		}
		return $out;
	}

	/**
	 * What Bricks regenerates on a save of its own: the post's CSS file (a no-op unless the
	 * site loads CSS from files). Guarded by method_exists, as the role swap does.
	 */
	private static function bricksSaved( int $id ): void {
		if ( Documents::off( 'bricks-css' ) || ! method_exists( '\Bricks\Assets_Files', 'generate_post_css_file' )
			|| ! method_exists( '\Bricks\Templates', 'get_template_type' )
			|| ! method_exists( '\Bricks\Database', 'get_data' ) ) {
			return;
		}
		$area = (string) \Bricks\Templates::get_template_type( $id );
		\Bricks\Assets_Files::generate_post_css_file( $id, $area, \Bricks\Database::get_data( $id, $area ) );
	}
}
