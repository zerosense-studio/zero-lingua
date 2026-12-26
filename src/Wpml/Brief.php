<?php
/**
 * THE CHECK IN THE OWNER'S WORDS (Marco, chat 14-11, design B): the dry run's figures an owner
 * reads — languages by name and whether visitors see them, content, texts, what to approve after
 * the switch, what to do by hand before it, what changes for visitors, what does not come across.
 * Built once per check and kept; the import's page asks for one under a day old, of the site as
 * it is (Source::fingerprint()). The technical plan stays Commands::summary(), folded.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Catalog;

final class Brief {

	/** A check older than this no longer opens the import. */
	public const FRESH = 86400;

	/**
	 * The figures, from the plan's report and what the import, run dry, would serve unreviewed
	 * (Import::unreviewed()). Pure but for the names WordPress gives types.
	 *
	 * @param array<string,mixed>              $report   Plan::build()
	 * @param array<string,array<string,int>> $approve  Import::unreviewed()
	 * @param array<string,int>               $groups   Source::groupCounts()
	 * @return array<string,mixed>
	 */
	public static function build( array $report, array $approve, array $groups, string $state ): array {
		$names       = array(); // code => its name: the catalogue's, WPML's for one it lacks
		$langs       = array();
		$languages   = self::arr( $report['languages'] ?? null );
		$here        = self::arr( $languages['here'] ?? null );
		$kept_codes  = self::arr( $here['kept'] ?? null );
		foreach ( self::arr( $languages['active'] ?? null ) as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$code           = self::str( $l['code'] ?? '' );
			$names[ $code ] = Catalog::entry( $code )['native_name'] ?? self::str( $l['english_name'] ?? '' );
			$langs[]        = array( 'code' => $code, 'is' => ! empty( $l['default'] ) ? 'main' : ( ! empty( $l['hidden'] ) ? 'hidden' : ( in_array( $code, $kept_codes, true ) ? 'kept' : 'live' ) ) );
		}
		$content = array(); // what visitors open, by WPML's type, named when shown (label()); '' for the rest (templates, settings…)
		foreach ( array_diff_key( $groups, array_flip( array( 'post_attachment', 'post_nav_menu_item', 'tax_nav_menu' ) ) ) as $type => $n ) {
			$type             = '' === self::label( (string) $type ) ? '' : (string) $type;
			$content[ $type ] = ( $content[ $type ] ?? 0 ) + $n;
		}
		$strings_rep = self::arr( $report['strings'] ?? null );
		$strings     = array_intersect_key( self::arr( $strings_rep['by_kind'] ?? null ), array_flip( array( Source::STRING_GETTEXT, Source::STRING_OPTION, Source::STRING_REGISTERED ) ) );
		$conflicts   = self::arr( $report['conflicts'] ?? null );
		$urls_rep    = self::arr( $report['urls'] ?? null );
		$moved       = array();
		foreach ( self::arr( $urls_rep['changed'] ?? null ) as $r ) {
			if ( is_array( $r ) && null !== ( $r['wpml'] ?? null ) ) {
				$moved[] = self::str( $r['wpml'] ) . ' → ' . self::str( $r['zl'] ?? '' );
				if ( count( $moved ) >= 50 ) {
					break;
				}
			}
		}
		$content_rep = self::arr( $report['content'] ?? null );
		$prod_rep    = self::arr( $content_rep['product'] ?? null );
		$options_rep = self::arr( $report['options'] ?? null );
		$options_cnt = 0;
		foreach ( self::arr( $options_rep['multilingual'] ?? null ) as $m ) {
			if ( is_array( $m ) ) {
				$options_cnt += count( self::arr( $m['by_hand'] ?? null ) );
			}
		}
		return array(
			'at'       => time(),
			'state'    => $state,
			'names'    => $names,
			'langs'    => $langs,
			'content'  => array_filter( $content ),
			'menus'    => (int) ( $groups['tax_nav_menu'] ?? 0 ),
			'original' => array_values( array_intersect_key( array_column( \ZeroLingua\Core\SiteOptions::originalOnlyChoices(), 'label', 'key' ), array_flip( array_map( array( self::class, 'str' ), self::arr( $report['original_only'] ?? null ) ) ) ) ),
			'media'    => (int) ( $groups['post_attachment'] ?? 0 ),
			'texts'    => self::num( $conflicts['memory_rows'] ?? 0 ),
			'strings'  => array_sum( array_column( $strings, 'translations' ) ),
			'approve'  => $approve,
			'twice'    => self::num( $conflicts['conflicting_rows'] ?? 0 ),
			'own'      => self::num( $conflicts['own_rows'] ?? 0 ),
			'waits'    => array_values( array_map( array( self::class, 'str' ), self::arr( $report['not_served'] ?? null ) ) ),
			'hand'     => self::byHand( $report ),
			'urls'     => ! empty( $urls_rep['wpml_loaded'] ) ? ( $urls_rep['summary'] ?? null ) : null,
			'moved'    => $moved,
			'products' => self::num( $prod_rep['copies'] ?? 0 ) + count( self::arr( $report['products'] ?? null ) ), // …and the ones WPML lost track of (ProductMerge)
			'unpaired' => array_sum( array_column( $content_rep, 'unpaired_source' ) ),
			'pages'    => array_values( array_map( array( self::class, 'str' ), self::arr( $report['to_translate'] ?? null ) ) ),
			'options'  => $options_cnt,
			'plan'     => Commands::summary( $report ),
		);
	}

	/**
	 * What only a person can do, and only before the switch: each with a link to where it is done.
	 *
	 * @param array<string,mixed> $report
	 * @return array{total:int,items:list<array{0:string,1:list<mixed>,2:string}>}
	 */
	public static function byHand( array $report ): array {
		$u     = self::arr( $report['unresolved'] ?? null );
		$items = array(); // kind, its words' arguments, where it is done — said in the reader's language (said())
		foreach ( self::arr( self::arr( $u['menu_differs_per_language'] ?? null )['examples'] ?? null ) as $m ) {
			if ( ! is_array( $m ) ) {
				continue;
			}
			$menus_map = self::arr( $m['menus'] ?? null );
			$copies    = array_keys( $menus_map );
			$first_id  = isset( $copies[0] ) && isset( $menus_map[ $copies[0] ] ) ? self::num( $menus_map[ $copies[0] ] ) : self::num( $m['id'] ?? 0 );
			$items[]   = array( 'menu', array( $m['menu'] ?? '', $copies ), admin_url( 'nav-menus.php?action=edit&menu=' . $first_id ) );
		}
		foreach ( self::arr( self::arr( $u['term_copy_in_use'] ?? null )['examples'] ?? null ) as $t ) {
			if ( ! is_array( $t ) ) {
				continue;
			}
			$orig_id  = self::num( $t['original'] ?? 0 );
			$original = get_term( $orig_id );
			$items[]  = array( 'term', array( $t['title'] ?? '', $t['lang'] ?? '', count( self::arr( $t['posts'] ?? null ) ), $original instanceof \WP_Term ? $original->name : (string) $orig_id ), (string) get_edit_term_link( self::num( $t['id'] ?? 0 ), substr( self::str( $t['type'] ?? '' ), 4 ) ) );
		}
		foreach ( self::arr( self::arr( $u['product_copy_by_hand'] ?? null )['examples'] ?? null ) as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$items[] = array( 'product', array( $p['title'] ?? '' ), (string) get_edit_post_link( self::num( $p['id'] ?? 0 ), 'raw' ) );
		}
		$switchers = self::arr( $report['switchers'] ?? null );
		foreach ( self::arr( $switchers['menus'] ?? null ) as $menu ) {
			$items[] = array( 'switcher', array( $menu ), admin_url( 'nav-menus.php' ) );
		}
		foreach ( array_merge( self::arr( $switchers['by_hand'] ?? null ), array_keys( self::arr( $report['asks_wpml'] ?? null ) ) ) as $where ) {
			$where_s = self::str( $where );
			$items[] = array( 'asks', array( $where_s ), 1 === preg_match( '/^post (\d+)/', $where_s, $m ) ? (string) get_edit_post_link( (int) $m[1], 'raw' ) : '' );
		}
		$more = 0; // the plan keeps 15 examples of a kind and counts them all
		foreach ( array( 'menu_differs_per_language', 'term_copy_in_use', 'product_copy_by_hand' ) as $kind ) {
			$entry = self::arr( $u[ $kind ] ?? null );
			$more += self::num( $entry['count'] ?? 0 ) - count( self::arr( $entry['examples'] ?? null ) );
		}
		return array( 'total' => count( $items ) + $more, 'items' => $items );
	}

	/**
	 * One thing to do by hand, in the reader's words.
	 *
	 * @param array{0:string,1:list<mixed>,2:string} $item
	 * @param array<string,string>                   $names code => language name
	 */
	public static function said( array $item, array $names ): string {
		$a    = $item[1];
		$name = static fn( mixed $code ): string => $names[ self::str( $code ) ] ?? self::str( $code );
		$cnt  = self::num( $a[2] ?? 0 );
		return match ( $item[0] ) {
			/* translators: 1: a menu's name, 2: the languages whose copy has another number of items («Català and English») */
			'menu'     => sprintf( __( 'Menu «%1$s» has a different number of items in %2$s: make them match, or each stays a menu of its own.', 'zero-lingua' ), self::str( $a[0] ?? '' ), wp_sprintf_l( '%l', array_map( $name, self::arr( $a[1] ?? null ) ) ) ),
			/* translators: 1: a category's or tag's name in a language, 2: that language's name, 3: how many posts use it, 4: the name of the one it translates */
			'term'     => sprintf( _n( '«%1$s» (%2$s) is on %3$d entry that is not a translation: give it «%4$s» instead.', '«%1$s» (%2$s) is on %3$d entries that are not translations: give them «%4$s» instead.', $cnt, 'zero-lingua' ), self::str( $a[0] ?? '' ), $name( $a[1] ?? '' ), $cnt, self::str( $a[3] ?? '' ) ),
			/* translators: %s: a product's name */
			'product'  => sprintf( __( 'Product «%s» looks like a translation WPML lost track of: merge it into its original or unpublish it.', 'zero-lingua' ), self::str( $a[0] ?? '' ) ),
			/* translators: %s: a menu's name */
			'switcher' => sprintf( __( 'Menu «%s» showed WPML\'s language switcher: add Zerø Lingua\'s to it.', 'zero-lingua' ), self::str( $a[0] ?? '' ) ),
			/* translators: %s: where (a widget, a template, a code snippet) */
			default    => sprintf( __( '%s asks WPML for something: it stops answering after step 3.', 'zero-lingua' ), self::str( $a[0] ?? '' ) ),
		};
	}

	/** @return array<string,mixed>|null the last check */
	public static function saved(): ?array {
		$brief = get_option( Persisted::WPML_BRIEF );
		return is_array( $brief ) ? $brief : null;
	}

	/**
	 * Does this check open the import: under a day old, of the site as it is now? Pure.
	 *
	 * @param array<string,mixed>|null $brief
	 */
	public static function fresh( ?array $brief, string $state, int $now ): bool {
		return null !== $brief && ( $brief['state'] ?? '' ) === $state && $now - self::num( $brief['at'] ?? 0 ) < self::FRESH;
	}

	/**
	 * The check, as the page shows it.
	 *
	 * @param array<string,mixed> $b
	 */
	public static function html( array $b ): string {
		$n     = static fn( int $k ): string => number_format_i18n( $k );
		$names = array();
		foreach ( self::arr( $b['names'] ?? null ) as $k => $v ) {
			$names[ (string) $k ] = self::str( $v );
		}
		$langs = array();
		foreach ( self::arr( $b['langs'] ?? null ) as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$code    = self::str( $l['code'] ?? '' );
			$label   = $names[ $code ] ?? $code;
			$langs[] = esc_html(
				match ( self::str( $l['is'] ?? '' ) ) {
					/* translators: %s: a language's name */
					'main'   => sprintf( __( '%s (main)', 'zero-lingua' ), $label ),
					/* translators: %s: a language's name */
					'hidden' => sprintf( __( '%s — not live (WPML hid it from visitors)', 'zero-lingua' ), $label ),
					/* translators: %s: a language's name */
					'kept'   => sprintf( __( '%s — not live (you took it offline here)', 'zero-lingua' ), $label ),
					/* translators: %s: a language's name */
					default  => sprintf( __( '%s — live, as in WPML', 'zero-lingua' ), $label ),
				}
			);
		}
		$content_map = array();
		foreach ( self::arr( $b['content'] ?? null ) as $type => $k ) {
			$content_map[ (string) $type ] = self::num( $k );
		}
		$shown   = array_diff_key( $content_map, array( '' => 0 ) );
		$content = array();
		foreach ( $shown as $type => $k ) {
			$content[] = $n( $k ) . ' ' . self::label( (string) $type, 1 === $k );
		}
		if ( ! empty( $content_map[''] ) ) {
			/* translators: %s: how many items of kinds visitors do not open (templates, settings) */
			$content[] = sprintf( _n( '%s other item (templates, settings…)', '%s other items (templates, settings…)', $content_map[''], 'zero-lingua' ), $n( $content_map[''] ) );
		}
		$menus_cnt   = self::num( $b['menus'] ?? 0 );
		$media_cnt   = self::num( $b['media'] ?? 0 );
		$texts_cnt   = self::num( $b['texts'] ?? 0 );
		$strings_cnt = self::num( $b['strings'] ?? 0 );
		/* translators: %s: how many menus */
		$content[] = sprintf( _n( '%s menu', '%s menus', $menus_cnt, 'zero-lingua' ), $n( $menus_cnt ) );
		/* translators: %s: how many images and files */
		$content[] = sprintf( _n( '%s image or file', '%s images and files', $media_cnt, 'zero-lingua' ), $n( $media_cnt ) );
		$kept    = array_map( array( self::class, 'str' ), self::arr( $b['original'] ?? null ) );
		/* translators: 1: how many translations of the site's content, 2: how many texts of the theme and plugins */
		$out     = self::section( __( 'What comes across', 'zero-lingua' ), array( __( 'Languages', 'zero-lingua' ) => implode( '<br>', $langs ), __( 'Content', 'zero-lingua' ) => esc_html( implode( ' · ', $content ) ) . ' <small>' . esc_html__( '(including drafts)', 'zero-lingua' ) . '</small>', __( 'Texts', 'zero-lingua' ) => esc_html( sprintf( __( '%1$s translations of your content · %2$s theme and plugin texts', 'zero-lingua' ), $n( $texts_cnt ), $n( $strings_cnt ) ) ) ) + ( array() === $kept ? array() : array( __( 'Kept in the original', 'zero-lingua' ) => esc_html( implode( ' · ', $kept ) ) . ' <small>' . esc_html__( '(WPML did not translate them; change it in Settings → content)', 'zero-lingua' ) . '</small>' ) ) );
		$approve = array();
		foreach ( self::arr( $b['approve'] ?? null ) as $code => $counts ) {
			if ( is_array( $counts ) ) {
				$row_counts = array();
				foreach ( $counts as $k => $v ) {
					$row_counts[ (string) $k ] = self::num( $v );
				}
				$approve[ (string) $code ] = $row_counts;
			}
		}
		$lost = array_sum( array_column( $approve, 'lost' ) );
		$len  = array_sum( array_column( $approve, 'length' ) );
		$orig = array_sum( array_column( $approve, 'original' ) );
		$rows = array();
		if ( $lost + $len + $orig > 0 ) {
			$by_parts = array();
			foreach ( $approve as $code => $k ) {
				$c          = (string) $code;
				$by_parts[] = ( $names[ $c ] ?? $c ) . ' ' . array_sum( $k );
			}
			$by = implode( ' · ', $by_parts );
			/* translators: 1: how many texts lost a link or an emphasis, 2: how many were paired by length */
			$why = sprintf( __( '%1$s lost a link or emphasis · %2$s matched by length: read those first', 'zero-lingua' ), $n( $lost ), $n( $len ) );
			if ( $orig > 0 ) {
				/* translators: %s: how many imported texts still keep a long verbatim span of the original text */
				$why .= ' · ' . sprintf( __( '%s keep original text', 'zero-lingua' ), $n( $orig ) );
			}
			/* translators: %s: how many imported texts visitors will read before anyone approves them */
			$rows[ sprintf( _n( '%s text → to approve · live', '%s texts → to approve · live', $lost + $len + $orig, 'zero-lingua' ), $n( $lost + $len + $orig ) ) ] = esc_html( $by . ' — ' . __( 'visitors read them; approve them after step 3', 'zero-lingua' ) . ' (' . $why . ')' );
		}
		$waits = array_values( array_map( array( self::class, 'str' ), self::arr( $b['waits'] ?? null ) ) );
		if ( array() !== $waits ) {
			/* translators: %s: how many imported translations wait as drafts */
			$rows[ sprintf( _n( '%s translation → draft', '%s translations → drafts', count( $waits ), 'zero-lingua' ), $n( count( $waits ) ) ) ] = esc_html__( 'its links or emphasis are not the original\'s: the page shows the original until you adjust it and save', 'zero-lingua' ) . self::fold( __( 'which', 'zero-lingua' ), $waits );
		}
		$twice = self::num( $b['twice'] ?? 0 );
		if ( $twice > 0 ) {
			/* translators: %s: how many texts of the site's content WPML had two translations of */
			$rows[ sprintf( _n( '%s text of your content', '%s texts of your content', $twice, 'zero-lingua' ), $n( $twice ) ) ] = esc_html__( 'WPML had two translations; one comes in, the other waits next to it', 'zero-lingua' );
		}
		$own = self::num( $b['own'] ?? 0 );
		if ( $own > 0 ) {
			/* translators: %s: how many texts of the site's content WPML translated differently from page to page */
			$rows[ sprintf( _n( '%s text with words of its own', '%s texts with words of their own', $own, 'zero-lingua' ), $n( $own ) ) ] = esc_html__( 'WPML translated it differently from page to page; each page keeps its own', 'zero-lingua' );
		}
		$out       .= array() === $rows ? '' : self::section( __( 'What you check after the switch', 'zero-lingua' ), $rows );
		$hand       = self::arr( $b['hand'] ?? null );
		$hand_total = self::num( $hand['total'] ?? 0 );
		if ( $hand_total > 0 ) {
			$list = '';
			foreach ( self::arr( $hand['items'] ?? null ) as $raw_item ) {
				if ( ! is_array( $raw_item ) ) {
					continue;
				}
				$item  = array( self::str( $raw_item[0] ?? '' ), array_values( self::arr( $raw_item[1] ?? null ) ), self::str( $raw_item[2] ?? '' ) );
				$url   = $item[2];
				$list .= '<li>' . esc_html( self::said( $item, $names ) ) . ( '' === $url ? '' : ' <a class="button button-small" href="' . esc_url( $url ) . '">' . esc_html__( 'Edit', 'zero-lingua' ) . '</a>' ) . '</li>';
			}
			/* translators: %s: how many things are left to do by hand */
			$out .= '<section class="zlmig__part"><h3>' . esc_html__( 'Do these before step 3', 'zero-lingua' ) . ' <small>' . esc_html( sprintf( __( '%s left', 'zero-lingua' ), $n( $hand_total ) ) ) . '</small></h3><ul class="zlmig__hand">' . $list . '</ul></section>';
		}
		$visit = array();
		if ( is_array( $b['urls'] ?? null ) ) {
			$u       = $b['urls'];
			$checked = self::num( $u['checked'] ?? 0 );
			$same    = self::num( $u['same'] ?? 0 );
			$changed = self::num( $u['changed'] ?? 0 );
			$zl_only = self::num( $u['zl_only'] ?? 0 );
			$moved   = array_values( array_map( static fn( mixed $s ): string => self::str( $s ), self::arr( $b['moved'] ?? null ) ) );
			/* translators: 1: how many addresses were compared with WPML's, 2: how many stay the same, 3: how many change */
			$visit[ __( 'Addresses', 'zero-lingua' ) ] = esc_html( sprintf( __( '%1$s checked · %2$s the same · %3$s change', 'zero-lingua' ), $n( $checked ), $n( $same ), $n( $changed ) ) ) . self::fold( __( 'which', 'zero-lingua' ), $moved )
				/* translators: %s: how many pages have no translation in some language */
				. ( $zl_only > 0 ? '<br>' . esc_html( sprintf( _n( '%s page without a translation will show in the main language under that language\'s address.', '%s pages without a translation will show in the main language under that language\'s address.', $zl_only, 'zero-lingua' ), $n( $zl_only ) ) ) : '' );
		}
		$products = self::num( $b['products'] ?? 0 );
		if ( $products > 0 ) {
			/* translators: %s: how many product translations */
			$visit[ __( 'Carts', 'zero-lingua' ) ] = esc_html( sprintf( _n( 'A cart filled in another language before step 3 loses its product (%s product translation). Switch over at a quiet hour.', 'A cart filled in another language before step 3 loses its products (%s product translations). Switch over at a quiet hour.', $products, 'zero-lingua' ), $n( $products ) ) );
		}
		$out     .= array() === $visit ? '' : self::section( __( 'What changes for visitors', 'zero-lingua' ), $visit );
		$not      = array();
		$unpaired = self::num( $b['unpaired'] ?? 0 );
		if ( $unpaired > 0 ) {
			/* translators: %s: how many texts WPML's translations left out */
			$not[] = esc_html( sprintf( _n( '%s text WPML\'s translations left out → to translate', '%s texts WPML\'s translations left out → to translate', $unpaired, 'zero-lingua' ), $n( $unpaired ) ) ) . self::fold( __( 'which', 'zero-lingua' ), array_values( array_map( array( self::class, 'str' ), self::arr( $b['pages'] ?? null ) ) ) );
		}
		$options = self::num( $b['options'] ?? 0 );
		if ( $options > 0 ) {
			/* translators: %s: how many settings had a value per language */
			$not[] = esc_html( sprintf( _n( '%s setting with a different value per language (an image, a list): every language uses the main one', '%s settings with a different value per language (an image, a list): every language uses the main one', $options, 'zero-lingua' ), $n( $options ) ) );
		}
		$not[] = esc_html__( 'WPML\'s translation jobs and translator roles', 'zero-lingua' );
		$out  .= '<section class="zlmig__part"><h3>' . esc_html__( 'What does not come across', 'zero-lingua' ) . '</h3><ul><li>' . implode( '</li><li>', $not ) . '</li></ul></section>';
		return $out . self::fold( __( 'Full plan (technical)', 'zero-lingua' ), array( self::str( $b['plan'] ?? '' ) ), true );
	}

	/** WordPress' name of a WPML type (`post_page`, `tax_category`) visitors open, in the reader's language (singular for one); '' for one they do not. */
	private static function label( string $type, bool $one = false ): string {
		[ $kind, $name ] = explode( '_', $type, 2 ) + array( '', '' );
		$object          = 'tax' === $kind ? get_taxonomy( $name ) : get_post_type_object( $name );
		return is_object( $object ) && ( ! empty( $object->public ) || 'product_variation' === $name ) ? (string) ( $one ? $object->labels->singular_name : $object->labels->name ) : '';
	}

	/** @param array<string,string> $rows label => escaped HTML */
	private static function section( string $title, array $rows ): string {
		$dl = '';
		foreach ( $rows as $label => $html ) {
			$dl .= '<dt>' . esc_html( (string) $label ) . '</dt><dd>' . $html . '</dd>';
		}
		return '<section class="zlmig__part"><h3>' . esc_html( $title ) . '</h3><dl class="zlmig__facts">' . $dl . '</dl></section>';
	}

	/** @param list<string> $lines */
	private static function fold( string $summary, array $lines, bool $pre = false ): string {
		return array() === $lines ? '' : '<details class="zlmig__fold"><summary>' . esc_html( $summary ) . '</summary>' . ( $pre ? '<pre class="zlmig__plan">' . esc_html( implode( "\n", $lines ) ) . '</pre>' : '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $lines ) ) . '</li></ul>' ) . '</details>';
	}

	private static function str( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function num( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/** @return array<mixed,mixed> */
	private static function arr( mixed $value ): array {
		return is_array( $value ) ? $value : array();
	}
}
