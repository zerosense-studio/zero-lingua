<?php
/**
 * Which active code asks WPML anything, and whether the bridge answers it.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Compat;

use ZeroLingua\Admin\Notice;
use ZeroLingua\Bricks\Documents;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\WpmlCompat;

final class BridgeScan {

	/** API names the bridge answers. */
	public const ANSWERED = array(
		'wpml_current_language', 'wpml_default_language', 'wpml_active_languages', 'wpml_object_id',
		'wpml_element_trid', 'wpml_get_element_translations', 'wpml_translate_single_string',
		'wpml_register_single_string', 'wpml_switch_language', 'wpml_clear_string_translation_cache',
		'icl_t', 'icl_register_string', 'ICL_LANGUAGE_CODE', 'wpml_language', 'wpml_add_language_selector',
	);

	/** What to write instead, per name (HOOKS.md, «WPML → Zerø Lingua»). */
	public const INSTEAD = array(
		'wpml_current_language'         => 'zero_lingua_current_language()',
		'wpml_default_language'         => 'zero_lingua_default_language()',
		'wpml_active_languages'         => 'zero_lingua_languages()',
		'wpml_object_id'                => 'zero_lingua_canonical_id()',
		'wpml_element_trid'             => 'zero_lingua_canonical_id()',
		'wpml_get_element_translations' => 'zero_lingua_languages() + zero_lingua_permalink()',
		'wpml_translate_single_string'  => 'zero_lingua_text() / zero_lingua_get_translation()',
		'wpml_register_single_string'   => 'zero_lingua_register_texts()',
		'wpml_switch_language'          => 'zero_lingua_switch_language() / zero_lingua_restore_language()',
		'icl_t'                         => 'zero_lingua_text()',
		'icl_register_string'           => 'zero_lingua_register_texts()',
		'ICL_LANGUAGE_CODE'             => 'zero_lingua_current_language()',
		'ICL_SITEPRESS_VERSION'         => 'function_exists( \'zero_lingua_current_language\' )',
		'wpml_language'                 => 'zero_lingua_order_language()',
		'wpml_add_language_selector'    => 'the Language switcher element, the zero-lingua/switcher block or [zero_lingua_switcher]',
		'icl_ls_languages'              => 'the switcher\'s kept parameters (settings → language switcher) or the zero_lingua/switcher/items filter',
		'icl_object_id'                 => 'zero_lingua_canonical_id()',
		'icl_get_languages'             => 'zero_lingua_languages()',
		'SitePress'                     => '(none: WPML\'s object)',
		'sitepress'                     => '(none: WPML\'s object)',
	);

	// Not `\b` in front: a word boundary needs a word character before the `$` of `$sitepress`,
	// so `global $sitepress;` would not match. «Not after a word character or a `$`» fences
	// the names the same way and works for it too.
	private const PATTERN = '/(?<![\w$])(wpml_[a-z_]+|icl_[a-z_]+|ICL_[A-Z_]+|SitePress|\$sitepress)\b/';

	/**
	 * Every WPML name in PHP files under the given directories, and in $stored (stored()), listed
	 * first: the site's own code, which the 400 sites must not cut.
	 *
	 * @param list<string>               $dirs
	 * @param array<string,list<string>> $stored where => names
	 * @return array{by_name:array<string,array{count:int,verdict:string,instead:string}>,sites:list<string>}
	 */
	public static function scan( array $dirs, array $stored = array() ): array {
		$by_name = array();
		$sites   = array();
		$add     = static function ( string $where, array $names ) use ( &$by_name, &$sites ): void {
			foreach ( $names as $name ) {
				$by_name[ $name ] ??= array( 'count' => 0, 'verdict' => self::verdict( $name ), 'instead' => self::INSTEAD[ ltrim( $name, '$' ) ] ?? '' );
				++$by_name[ $name ]['count'];
				if ( count( $sites ) < 400 ) {
					$sites[] = $where . ' ' . $name;
				}
			}
		};
		foreach ( $stored as $where => $names ) {
			$add( $where, $names );
		}
		foreach ( $dirs as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( ! $file instanceof \SplFileInfo || 'php' !== $file->getExtension() || str_contains( $file->getPathname(), '/vendor/' ) || str_contains( $file->getPathname(), '/node_modules/' ) ) {
					continue;
				}
				foreach ( self::findIn( (string) file_get_contents( $file->getPathname() ) ) as $line => $names ) {
					$add( $file->getPathname() . ':' . $line, $names );
				}
			}
		}
		ksort( $by_name );
		return array( 'by_name' => $by_name, 'sites' => $sites );
	}

	/**
	 * WPML names per line of one PHP source.
	 *
	 * @return array<int,list<string>>
	 */
	public static function findIn( string $php ): array {
		$out = array();
		foreach ( preg_split( '/\R/', $php ) ?: array() as $i => $line ) {
			if ( preg_match_all( self::PATTERN, $line, $m ) ) {
				$out[ $i + 1 ] = array_values( array_unique( $m[1] ) );
			}
		}
		return $out;
	}

	/**
	 * WPML names per element of a Bricks tree, in any of its settings (a code element's `code`,
	 * a loop's `queryEditor`, an echo tag). Pure.
	 *
	 * @param array<int|string,mixed> $tree
	 * @return array<string,list<string>> «element <id> (<name>)» => names
	 */
	public static function inTree( array $tree ): array {
		$out = array();
		foreach ( $tree as $i => $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$names = array();
			array_walk_recursive(
				$node,
				static function ( $value ) use ( &$names ): void {
					foreach ( is_string( $value ) ? self::findIn( $value ) : array() as $found ) {
						$names = array_merge( $names, $found );
					}
				}
			);
			if ( array() !== $names ) {
				$out[ sprintf( 'element %s (%s)', (string) ( $node['id'] ?? $i ), (string) ( $node['name'] ?? '?' ) ) ] = array_values( array_unique( $names ) );
			}
		}
		return $out;
	}

	/**
	 * WPML names in the code the site keeps in its database, where no file scan sees them: Bricks pages,
	 * templates, global elements and components; the active PHP snippets of WPCodeBox and Code Snippets.
	 *
	 * @return array<string,list<string>> where => names
	 */
	public static function stored(): array {
		global $wpdb;
		$out  = array();
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key IN (%s,%s,%s) AND p.post_status NOT IN ('trash','inherit','auto-draft') AND ( pm.meta_value LIKE %s OR pm.meta_value LIKE %s OR pm.meta_value LIKE %s )", Documents::META_HEADER, Documents::META_CONTENT, Documents::META_FOOTER, '%wpml\_%', '%icl\_%', '%sitepress%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $rows as $row ) {
			$id = (int) $row['post_id'];
			foreach ( self::inTree( (array) maybe_unserialize( (string) $row['meta_value'] ) ) as $where => $names ) {
				$out[ sprintf( 'post %d «%s», Bricks %s', $id, get_the_title( $id ), $where ) ] = $names;
			}
		}
		foreach ( self::inTree( (array) get_option( 'bricks_global_elements', array() ) ) as $where => $names ) {
			$out[ 'Bricks global ' . $where ] = $names;
		}
		foreach ( (array) get_option( 'bricks_components', array() ) as $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$raw_label = $c['label'] ?? $c['id'] ?? '';
			$label     = is_scalar( $raw_label ) ? (string) $raw_label : '';
			foreach ( self::inTree( (array) ( $c['elements'] ?? array() ) ) as $where => $names ) {
				$out[ sprintf( 'Bricks component «%s», %s', $label, $where ) ] = $names;
			}
		}
		$snippets = array(
			'WPCodeBox'     => array( $wpdb->prefix . 'wpcb_snippets', "title, code FROM {$wpdb->prefix}wpcb_snippets WHERE enabled = 1 AND codeType = 'php'" ),
			'Code Snippets' => array( $wpdb->prefix . 'snippets', "name, code FROM {$wpdb->prefix}snippets WHERE active = 1 AND scope IN ('global','admin','front-end','single-use')" ),
		);
		foreach ( $snippets as $plugin => [ $table, $from ] ) {
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				continue;
			}
			foreach ( (array) $wpdb->get_results( "SELECT id, {$from}", ARRAY_N ) as [ $id, $title, $code ] ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- no input
				foreach ( self::findIn( (string) $code ) as $line => $names ) {
					$out[ sprintf( '%s snippet %d «%s», line %d', $plugin, (int) $id, (string) $title, $line ) ] = $names;
				}
			}
		}
		return $out;
	}

	/**
	 * On Zerø Lingua's own page, after a WPML import, with WPML and the bridge off: the site's stored code that
	 * still asks WPML, which nothing answers now (Marco 31-10, L26273).
	 */
	public static function notice(): void {
		if ( ! is_array( get_option( Persisted::WPML_IMPORT ) ) || WpmlBridge::enabled() || WpmlCompat::wpmlActive() ) {
			return;
		}
		$stored = self::stored();
		$n      = count( $stored );
		if ( 0 === $n ) {
			Notice::forget( 'wpml-asks' );
			return;
		}
		if ( Notice::dismissed( 'wpml-asks', (string) $n ) ) {
			return;
		}
		$list = '';
		foreach ( $stored as $where => $names ) {
			$instead = array_filter( array_map( static fn( string $name ): string => self::INSTEAD[ ltrim( $name, '$' ) ] ?? '', $names ) );
			$list   .= '<li>' . esc_html( $where . ': ' . implode( ', ', $names ) . ( array() === $instead ? '' : ' → ' . implode( ', ', array_unique( $instead ) ) ) ) . '</li>';
		}
		/* translators: %d: how many places in the code saved on the site (Bricks elements, snippets) call WPML */
		$said = esc_html( sprintf( _n( '%d place in the code saved on this site asks WPML, and with WPML gone nothing answers it: it may show the wrong language.', '%d places in the code saved on this site ask WPML, and with WPML gone nothing answers them: they may show the wrong language.', $n, 'zero-lingua' ), $n ) );
		$help = esc_html__( 'Rewrite each one as the arrow says, or switch on the WPML bridge, which answers most of them: wp zero-lingua wpml bridge on', 'zero-lingua' );
		echo Notice::html( 'notice-warning', $said, '', Notice::dismissUrl( 'wpml-asks', (string) $n ), '<details><summary>' . esc_html__( 'Where', 'zero-lingua' ) . '</summary><ul>' . $list . '</ul><p>' . $help . '</p></details>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above and in html()
	}

	public static function verdict( string $name ): string {
		$bare = ltrim( $name, '$' );
		if ( in_array( $bare, WpmlBridge::NEVER, true ) ) {
			return 'never defined: code that checks it takes its no-WPML branch';
		}
		return in_array( $bare, self::ANSWERED, true ) ? 'answered' : 'not answered';
	}

	/**
	 * The active plugins' and theme's directories, minus this plugin and WPML's own.
	 *
	 * @return list<string>
	 */
	public static function activeCodeDirs(): array {
		$dirs = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
			if ( ! is_scalar( $plugin ) ) {
				continue;
			}
			$slug = explode( '/', (string) $plugin )[0];
			if ( in_array( $slug, array( 'zero-lingua', 'zero-lingua-wpml-import', 'sitepress-multilingual-cms', 'woocommerce-multilingual', 'wpml-string-translation' ), true ) ) {
				continue;
			}
			$dirs[] = WP_PLUGIN_DIR . '/' . $slug;
		}
		$dirs[] = get_stylesheet_directory();
		$dirs[] = get_template_directory();
		return array_values( array_unique( $dirs ) );
	}
}
