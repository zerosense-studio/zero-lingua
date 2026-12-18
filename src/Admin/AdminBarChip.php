<?php
/**
 * Front-end admin-bar status chip: the panel's door on ordinary pages. Its label reads the page being looked
 * at («ES · 3 pending», counted against APPROVED, since a live language serves only approved strings).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Brand;
use ZeroLingua\Security\Authz;
use ZeroLingua\Frontend\LinkLocalizer;
use ZeroLingua\Frontend\WsFormTranslator;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Translate\Status;
use WP_Admin_Bar;

final class AdminBarChip {

	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context,
		private readonly Status $status,
		private readonly Hub $hub,
		private readonly TaxonomyTranslator $taxonomies,
		private readonly ?WsFormTranslator $forms,
		private readonly ?\ZeroLingua\Frontend\PrintedPage $printed = null
	) {}

	/** @var array{0:int,1:string[],2:array<int,array<string,mixed>>}|null The post, its own rows and the languages, for reprint(). */
	private ?array $later = null;

	public function register(): void {
		// 90: after core's own nodes (the edit link registers at 80) so the chip
		// lands at the end of the left group instead of between core items.
		add_action( 'admin_bar_menu', array( $this, 'addNode' ), 90 );
		// WooCommerce hides the toolbar from whoever lacks `edit_posts`: a reviewer's door is in it.
		add_filter( 'woocommerce_disable_admin_bar', static fn( $off ) => $off && ! current_user_can( Authz::TRANSLATE ) );
		\ZeroLingua\Frontend\PrintedPage::onFinish( array( $this, 'reprint' ) );
	}

	/**
	 * THE CHIP SAYS WHAT THE PAGE PRINTS (DECISIONS «Cada página cuenta lo que imprime», 2026-10-19):
	 * at the end of an editor's page, the open bar's subject — the post's and its templates' rows that
	 * are on the page, the navigation's titles and the site-wide strings painted here, its SEO rows —
	 * counted per language and written over the chip and its rows. Nothing for visitors.
	 */
	public function reprint( string $html ): string {
		if ( null === $this->printed || ! \ZeroLingua\Frontend\PrintedPage::active() ) {
			return '';
		}
		if ( \ZeroLingua\Seam\SweepRequest::measuring() ) {
			$post_id  = is_singular() ? (int) get_queried_object_id() : 0;
			$raw_pass = $post_id > 0 ? get_post_field( 'post_password', $post_id, 'raw' ) : '';
			if ( $post_id > 0 && 'publish' === get_post_status( $post_id ) && '' === self::str( $raw_pass ) ) {
				$this->measure( $post_id, $this->formHashes( $post_id ), $html );
			}
			return '';
		}
		if ( null === $this->later ) {   // a shop, an archive: no count, but «hidden»'s links to the scripts' texts
			$js = self::scriptDomains();
			return array() === $js ? '' : '<script id="zl-chip-printed">window.ZL_JS_TEXTS=' . wp_json_encode( $js ) . ';</script>';
		}
		[ $post_id, $own, $langs ] = $this->later;
		[ $printed, $fresh ]       = $this->measure( $post_id, $own, $html );
		$hashes = array_map( 'strval', array_keys( $printed ) );
		$counts = $this->counts( $hashes, $langs, $post_id );
		// In the editor's own language, as the toolbar and the open bar speak (PanelLocale).
		PanelLocale::enter();
		[ $text, $pending ] = $this->label( $counts );
		$rows = array();
		foreach ( $langs as $lang ) {
			$code          = self::str( $lang['code'] ?? '' );
			$rows[ $code ] = $this->rowSays( $lang, $counts[ $code ] ?? null );
		}
		PanelLocale::leave();
		$shared = array_map( 'strval', array_keys( array_filter( $printed, static fn( string $from ): bool => '' !== $from ) ) ); // menu, header, site-wide… (L26119)
		$data   = wp_json_encode( array( 'text' => $text, 'pending' => $pending, 'rows' => $rows, 'printed' => $hashes, 'shared' => $shared, 'measured' => $fresh ? $post_id : 0, 'scripted' => (object) $this->printed->scripted(), 'jsTexts' => self::scriptDomains(), 'scriptHints' => $this->printed->scriptHints() ) );
		// …and the list itself, for the open bar: it claims only these (panel.js fePrinted).
		return '<script id="zl-chip-printed">(function(d){window.ZL_PRINTED=d.printed;window.ZL_SHARED=d.shared;window.ZL_MEASURED=d.measured;window.ZL_SCRIPTED=d.scripted;window.ZL_JS_TEXTS=d.jsTexts;window.ZL_SCRIPT_HINTS=d.scriptHints;var c=document.querySelector("#wp-admin-bar-zero-lingua .zl-bar__text");if(c){c.textContent=d.text;c.closest("li").classList.toggle("zl-bar--pending",!!d.pending);}'
			. 'Object.keys(d.rows).forEach(function(k){var a=document.querySelector("#wp-admin-bar-zero-lingua-canvas-"+k+" > .ab-item");if(a){a.textContent=d.rows[k].title;a.title=d.rows[k].title;}});})(' . $data . ');</script>'; // JSON from wp_json_encode, into a script of our own.
	}

	/**
	 * Measure what $post_id printed in this request and record `_zl_printed` (shared by editor views and PrintedSweep).
	 *
	 * @param string[] $own
	 * @return array{0:array<string,string>,1:bool}
	 */
	private function measure( int $post_id, array $own, string $html ): array {
		if ( null === $this->printed ) {
			return array( array(), false );
		}
		$mine    = $this->status->postHashes( $post_id );
		$origins = array_fill_keys( $mine, '' ) + array_fill_keys( $own, 'form' );
		foreach ( $this->hub->feTemplateIds() as $tid ) {
			$origins += array_fill_keys( $this->status->postHashes( (int) $tid ), 't:' . (int) $tid );
		}
		// …and every row of its forms a visitor can meet, drawn now or not (the bar lists the rest in «backstage»).
		$always = array_fill_keys( array_keys( $this->status->seoRoles( $post_id ) ), '' );
		if ( null !== $this->forms ) {
			$raw_content = get_post_field( 'post_content', $post_id, 'raw' );
			foreach ( WsFormTranslator::embeddedFormIds( self::str( $raw_content ) ) as $form_id ) {
				$always += array_fill_keys( array_keys( $this->forms->visibleRows( (int) $form_id ) ), 'form' );
			}
		}
		$printed = $this->printed->printed( $html, $origins, $always, $this->context->code() );
		return array( $printed, \ZeroLingua\Translate\PrintedSet::record( $post_id, $this->context->code(), $printed, $mine ) );
	}

	/**
	 * The themes and plugins whose scripts on this page carry `wp.i18n` texts, for «hidden»'s links to
	 * their editor (Theme & plugin texts, by domain). Not WordPress's own nor ours. Only for who edits there.
	 *
	 * @return list<array{name:string,url:string}>
	 */
	private static function scriptDomains(): array {
		$s    = wp_scripts();
		$here = array();
		foreach ( (array) $s->done as $h ) {
			$here[ (string) ( $s->registered[ $h ]->textdomain ?? '' ) ] = true;
		}
		unset( $here[''], $here['default'], $here['zero-lingua'] );
		if ( array() === $here || ! current_user_can( 'manage_options' ) ) {
			return array();
		}
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$names = array();   // the editor's own naming (TextCatalog::domains()), without reading its catalogs
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( ! is_string( $file ) || ! is_readable( WP_PLUGIN_DIR . '/' . $file ) ) {
				continue;
			}
			$p = get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false );   // the active ones only, never every header
			$names[ (string) ( $p['TextDomain'] ?: explode( '/', $file )[0] ) ] = (string) $p['Name'];
		}
		foreach ( array_filter( array( wp_get_theme(), wp_get_theme()->parent() ) ) as $t ) {
			$names[ (string) ( $t->get( 'TextDomain' ) ?: $t->get_stylesheet() ) ] = (string) $t->get( 'Name' );
		}
		$out = array();
		foreach ( array_intersect_key( $names, $here ) as $d => $name ) {
			$out[] = array( 'name' => $name, 'url' => add_query_arg( array( 'page' => TextsPage::SLUG, 'domain' => rawurlencode( (string) $d ) ), admin_url( 'admin.php' ) ) );
		}
		return $out;
	}

	/**
	 * A language row's words: «Català · 3 left · not live» and its tooltip.
	 *
	 * @param array<string,mixed>                                                       $lang
	 * @param array{total:int,translated:int,approved?:int,unread?:int,loops?:int[]}|null $c
	 * @return array{title:string,piles:string}
	 */
	private function rowSays( array $lang, ?array $c ): array {
		$code  = self::str( $lang['code'] ?? '' );
		$title = Status::leftLine( self::str( $lang['native_name'] ?? $code, $code ), $c );
		if ( ! $this->registry->isLive( $code ) ) {
			$title .= ' · ' . __( 'not live', 'zero-lingua' );
		}
		return array( 'title' => $title, 'piles' => Status::figures( $c ) );
	}

	/**
	 * The hashes of every form this post embeds with a shortcode.
	 *
	 * @return string[]
	 */
	private function formHashes( int $post_id ): array {
		if ( null === $this->forms ) {
			return array();
		}
		// RAW, not display: the display read of post_content is a seam that hands back the translated body, and a
		// derivation must never start from what an applier already touched.
		$content = self::str( get_post_field( 'post_content', $post_id, 'raw' ) );
		if ( '' === $content ) {
			return array();
		}
		$out = array();
		foreach ( WsFormTranslator::embeddedFormIds( $content ) as $form_id ) {
			// `stringsFor()` answers empty for a form whose owner has the toggle off —
			// which is right: those strings are not ours to count, and the page will
			// serve them in the source language by the owner's decision, not by ours.
			foreach ( $this->forms->stringsFor( $form_id ) as $hash ) { // a LIST of hashes, not a map
				$out[] = (string) $hash;
			}
		}
		return $out;
	}

	/** How many listed posts a listing page's context holds at most: a page of results, not a catalogue. */
	public const LISTED_MAX = 100;

	/**
	 * THE POSTS A LISTING PAGE SHOWS — the main query's, on a page that is not one post and
	 * not a term's archive (those have a subject of their own): a post type's archive (the
	 * FAQs, WooCommerce's shop), the blog, an author or date archive, a search. In the order
	 * the page lists them, this page of them only, at most LISTED_MAX. [] anywhere else.
	 *
	 * @return list<int>
	 */
	public static function listedPostIds(): array {
		if ( is_singular() || is_category() || is_tag() || is_tax() || is_404() ) {
			return array();
		}
		if ( ! ( is_archive() || is_home() || is_search() ) ) {
			return array();
		}
		global $wp_query;
		$ids = array();
		foreach ( (array) ( $wp_query->posts ?? array() ) as $post ) {
			if ( $post instanceof \WP_Post ) {
				$id = (int) $post->ID;
			} elseif ( is_object( $post ) && property_exists( $post, 'ID' ) && is_numeric( $post->ID ) ) {
				$id = (int) $post->ID;
			} else {
				$id = is_numeric( $post ) ? (int) $post : 0;
			}
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		return array_slice( array_values( $ids ), 0, self::LISTED_MAX );
	}

	public function addNode( WP_Admin_Bar $bar ): void {
		// Front end only: wp-admin has the plugin's menu page and the post-list
		// column; a second door there would just be noise.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview check.
		if ( is_admin() || isset( $_GET['elementor-preview'] ) || ! Authz::barHere() ) {
			return;
		}
		// The QUERIED OBJECT, not just a post: a term archive and a listing page are
		// places a person stands and looks at translated text too.
		$post_id = is_singular() ? (int) get_queried_object_id() : 0;
		$term    = ( ! $post_id && ( is_category() || is_tag() || is_tax() ) ) ? get_queried_object() : null;
		$term    = $term instanceof \WP_Term ? $term : null;
		$listed  = ( ! $post_id && null === $term ) ? self::listedPostIds() : array();
		$langs   = array_values(
			array_filter(
				$this->registry->all(),
				static fn( array $l ): bool => ! empty( $l['enabled'] ) && empty( $l['default'] )
			)
		);

		// Per-language completeness of THIS post — one parse (postHashes), then a
		// cheap count per language. Feeds both the chip label and the hover rows,
		// so the two can never disagree.
		$hashes = array();
		if ( $post_id ) {
			$hashes = $this->status->postHashes( $post_id );
			// …and the forms this page embeds: the bar counts what is seen (L4056), so the chip
			// must not say ✓ where the bar does not. Form strings are site-global, but they are
			// counted because they are words in front of the reader.
			foreach ( $this->formHashes( $post_id ) as $hash ) {
				$hashes[] = $hash;
			}
			$hashes = array_values( array_unique( $hashes ) );
			// WHAT THIS PAGE PRINTS is known only once it is written (the toolbar is drawn at the top
			// of <body>): the chip is said again at the end of the page — reprint() below.
			$this->later = array( $post_id, $hashes, $langs );
		} elseif ( null !== $term ) {
			// A term's own set — name, description, its custom fields. The chip speaks
			// about the TERM, not about the archive page: the post titles listed below
			// it belong to other containers, and a number that mixed them could not say
			// whose work it was describing.
			$hashes = array_keys( $this->taxonomies->stringsFor( $term ) );
		} else {
			// A LISTING PAGE — a post type's archive, the shop, the blog, a search: no
			// one post is the subject, the posts it LISTS are. Their texts together, the way
			// the console's «on this page» scope lists them.
			if ( array() !== $listed ) {
				$this->status->primeForPosts( $listed );
				foreach ( $listed as $listed_id ) {
					foreach ( $this->status->postHashes( $listed_id ) as $hash ) {
						$hashes[ $hash ] = true;
					}
				}
				$hashes = array_keys( $hashes );
			}
		}
		$counts = $this->counts( $hashes, $langs, $post_id );

		[ $text, $pending ] = $this->label( $counts );
		// The panel's door, pinned to the RAW root. This chip renders on the front end
		// with the home_url filter armed; a path-carrying call is not localized today,
		// but the panel is a site-wide tool and its door must not drift into whichever
		// language the visitor happens to be reading.
		$door               = HomeUrl::root() . '?zero-lingua'
			. ( $post_id ? '&post_id=' . $post_id : '' )
			. ( null !== $term ? '&zl_item=term%3A' . $term->term_id : '' );
		$bar->add_node(
			array(
				'id'    => 'zero-lingua',
				'title' => '<span class="zl-bar__seal">' . Brand::svg( 'currentColor', 'width="18" height="18"' ) . '</span>'
					. '<span class="zl-bar__text">' . esc_html( $text ) . '</span>',
				'href'  => $door,
				// The scope, stated where the numbers are, because two surfaces count
				// two different subjects with the same words and the smaller number is
				// the one you meet first.
				'meta'  => array(
					'class' => $pending ? 'zl-bar--pending' : '',
					'title' => Status::scopeNote(),
				),
			)
		);

			// The hover menu: a door into the bar for this page (same #zl-es= flow as the chip's
			// click), then the panel, then the languages. On the source the bar row points to the
			// first target (Marco, 15-10), or to the source itself when there is none.
			// $url_in: where this subject (post, term archive or listing) lives in a language,
			// asked once for both the row and the map below.
		$url_in = function ( array $lang ) use ( $post_id, $term, $listed ): string {
			if ( $post_id ) {
				return $this->hub->rows()->esUrl( $post_id, $lang );
			}
			if ( null !== $term ) {
				return $this->hub->esUrlForTerm( $term, $lang );
			}
			return array() !== $listed ? $this->hub->esUrlForListing( $lang ) : '';
		};
		$has_place = $post_id || null !== $term || array() !== $listed;
		if ( $has_place ) {
			$on_source = $this->context->isDefault();
			$here      = $on_source ? $this->registry->default() : (array) $this->context->current();
			// …BUT FROM THE SOURCE IT OPENS IN THE FIRST TARGET (Marco, 15-10): you open the
			// bar to translate. The source stays a place the language arrows reach.
			$first = $on_source && isset( $langs[0] ) ? $url_in( $langs[0] ) : '';
			if ( '' !== $first ) {
				$here = $langs[0];
			}
			// On the SOURCE a post answers with sourcePermalink (a plain permalink
			// would be rewritten back into the current language by LinkLocalizer); a
			// term archive has no such trap — LocalizedUrl builds it from the raw root.
			$href = '' !== $first ? $first : ( ( $on_source && $post_id ) ? LinkLocalizer::sourcePermalink( $post_id ) : $url_in( $here ) );
			$bar->add_node(
				array(
					'parent' => 'zero-lingua',
					'id'     => 'zero-lingua-canvas',
					'title'  => esc_html__( 'Open translation bar', 'zero-lingua' ),
					'href'   => $href . '#zl-es=' . rawurlencode( self::str( $here['code'] ?? '' ) ),
				)
			);
		}
		$bar->add_node(
			array(
				'parent' => 'zero-lingua',
				'id'     => 'zero-lingua-open',
				'title'  => esc_html__( 'Open console', 'zero-lingua' ),
				'href'   => $door,
			)
		);
		if ( array() === $langs && current_user_can( 'manage_options' ) ) {
			$bar->add_node(
				array(
					'parent' => 'zero-lingua',
					'id'     => 'zero-lingua-add-language',
					'title'  => esc_html__( 'Add a language', 'zero-lingua' ),
					'href'   => SettingsTabs::url( 'languages' ),
				)
			);
		}
		if ( ! $has_place || array() === $langs ) {
			return;
		}
		// The complete language list, a map with a you-are-here: source first, then every language
		// in registry order. The current one is a non-clickable highlighted row (its door is
		// «Open translation bar»). Offline languages are listed too: Availability::guard() lets the
		// editor preview them before they go live.
		$bar->add_group(
			array(
				'parent' => 'zero-lingua',
				'id'     => 'zero-lingua-langs',
				'meta'   => array( 'class' => 'ab-sub-secondary' ),
			)
		);
		// The group HEADING (no href → core renders a plain <div>).
		$bar->add_node(
			array(
				'parent' => 'zero-lingua-langs',
				'id'     => 'zero-lingua-langs-head',
				// THE SUBJECT, SHORT: what the counts are about, in three words;
				// what they cover and what they leave to the translation bar is the chip's
				// tooltip (Status::scopeNote()).
				'title'  => array() !== $listed
					? esc_html__( 'languages · listed items', 'zero-lingua' )
					: esc_html__( 'languages · this page', 'zero-lingua' ),
			)
		);
		// sourcePermalink, not get_permalink — on a translated URL LinkLocalizer
		// would rewrite the permalink right back into the current language.
		// ON the source page the row is the you-are-here (bold, no link — a
		// link to itself would read as a destination); on translations it is
		// the way back.
		$default     = $this->registry->default();
		$def_code    = self::str( $default['code'] ?? '' );
		$source_node = array(
			'parent' => 'zero-lingua-langs',
			'id'     => 'zero-lingua-source',
			'title'  => esc_html(
				sprintf(
					/* translators: %s: the main (source) language's native name (e.g. English). */
					__( '%s · source', 'zero-lingua' ),
					self::str( $default['native_name'] ?? strtoupper( $def_code ), strtoupper( $def_code ) )
				)
			),
		);
		if ( $this->context->isDefault() ) {
			$source_node['meta'] = array( 'class' => 'zl-bar__here' );
		} else {
			$source_node['href'] = $post_id ? LinkLocalizer::sourcePermalink( $post_id ) : $url_in( $default );
		}
		$bar->add_node( $source_node );
		$current_code = $this->context->isDefault() ? '' : self::str( $this->context->current()['code'] ?? '' );
		foreach ( $langs as $lang ) {
			$code = self::str( $lang['code'] ?? '' );
			// «· not live» only when it is not (rowSays): whether a visitor can read this language
			// decides whether the work reaches anybody; «live» on every row would hide the one that is not.
			[ 'title' => $title, 'piles' => $piles ] = $this->rowSays( $lang, $counts[ $code ] ?? null );
			$node = array(
				'parent' => 'zero-lingua-langs',
				'id'     => 'zero-lingua-canvas-' . $code,
				'title'  => esc_html( $title ),
				// The detail in words, on hover (drop 11-10).
				'meta'   => '' !== $piles ? array( 'title' => $piles ) : array(),
			);
			if ( $code === $current_code ) {
				$node['meta']['class'] = 'zl-bar__here'; // no href: you are here
			} else {
				$node['href'] = $url_in( $lang ) . '#zl-es=' . rawurlencode( $code );
			}
			$bar->add_node( $node );
		}
	}

	/**
	 * Every language's state of what the chip counts.
	 *
	 * @param string[]                       $hashes
	 * @param array<int,array<string,mixed>> $langs
	 * @return array<string,array{total:int,translated:int,approved:int,shown?:int,loops?:int[]}>
	 */
	private function counts( array $hashes, array $langs, int $post_id ): array {
		if ( array() === $langs || ( array() === $hashes && $post_id <= 0 ) ) {
			return array();
		}
		// Every language's counts, and the lock and machine verdict of every hash, in one
		// read each (Status::primeHashes()), before completenessOf() asks per language —
		// asked cold, it is several COUNTs per language for this chip alone.
		$this->status->primeHashes( $hashes, array_map( static fn( array $l ): string => self::str( $l['code'] ?? '' ), $langs ) );
		$counts = array();
		foreach ( $langs as $lang ) {
			$code            = self::str( $lang['code'] ?? '' );
			$counts[ $code ] = $this->status->completenessOf( $hashes, $code, $post_id );
		}
		return $counts;
	}

	/**
	 * The chip's text + whether it should carry the attention tint (L26722).
	 *
	 * @param array<string,array{total:int,translated:int,approved?:int,shown?:int,loops?:int[]}> $counts
	 * @return array{0:string,1:bool}
	 */
	private function label( array $counts ): array {
		$name = __( 'Zerø Lingua', 'zero-lingua' );

		if ( ! $this->context->isDefault() ) {
			$c = $counts[ $this->context->code() ] ?? null;
			if ( null === $c || 'none' === Status::label( $c ) ) {
				return array( $name, false );
			}
			return array( Status::leftLine( self::str( $this->context->current()['native_name'] ?? $this->context->code(), $this->context->code() ), $c ), self::owes( $c ) );
		}

		// The source page: brand only, tinted while any language still owes.
		return array( $name, array() !== array_filter( $counts, self::owes( ... ) ) );
	}

	/** @param array{total:int,translated:int,approved?:int,shown?:int,loops?:int[]}|null $c */
	private static function owes( ?array $c ): bool {
		return null !== $c && ( Status::left( $c ) > 0 || array() !== ( $c['loops'] ?? array() ) );
	}

	private static function str( mixed $value, string $fallback = '' ): string {
		return is_scalar( $value ) ? (string) $value : $fallback;
	}
}
