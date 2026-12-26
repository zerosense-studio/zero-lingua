<?php
/**
 * Read-only language status in the term list (edit-tags.php), PostListColumn's mirror: chips say what is owed,
 * the link hands the job to the panel. No "needs / done" filter (no pre_get_posts equivalent for terms).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Seo\OriginalOnly;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Status;

use ZeroLingua\Brand;

final class TermListColumn {

	private const COL = 'zl_langs';

	/** The query var of the screen's language choice (PLAN-DEUDA R6). Not a filter: every row stays. */
	public const PARAM = 'zl_col_lang';

	/** @var string|false|null the chosen language's code; false = none chosen; null = not asked yet */
	private string|false|null $chosen = null;

	/** @var array<int,string> term_id => its name's hash, for the screen's rows (one language chosen) */
	private array $names = array();

	/** Whether this screen's verdicts were read in one query already. */
	private bool $primed = false;

	/** @var array<int,string[]>|null the screen's term sets, read the first time a row asks */
	private ?array $sets = null;

	/** @var \WP_Term[]|null the terms this screen prints, worked out once (screenTerms()) */
	private ?array $screen_terms = null;

	public function __construct(
		private readonly Registry $registry,
		private readonly Status $status,
		private readonly TaxonomyTranslator $taxonomies,
		/** «EN?»; null while the plugin is dormant. */
		private readonly ?LanguageNotice $written = null,
		/** The name's text in the chosen language (PLAN-DEUDA R6), read for the whole screen at once. */
		private readonly ?TranslationMemory $tm = null
	) {}

	public function register(): void {
		// No non-default languages → nothing to show.
		if ( empty( $this->targets() ) ) {
			return;
		}
		// Columns register on `admin_init`, not now: at `plugins_loaded` only category
		// and post_tag exist, every other taxonomy comes on `init`. Not a late `init`
		// priority (a race): `admin_init` fires after `init` is done, before any list renders.
		add_action( 'admin_init', array( $this, 'registerColumns' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueueAssets' ) );
	}

	/** Hook the column onto every taxonomy that exists — asked once `init` is done. */
	public function registerColumns(): void {
		foreach ( TaxonomyTranslator::panelTaxonomies() as $taxonomy ) {
			add_filter( "manage_edit-{$taxonomy}_columns", array( $this, 'addColumn' ) );
			add_filter( "manage_{$taxonomy}_custom_column", array( $this, 'renderColumn' ), 10, 3 );
			// The screen's language choice, where WordPress lists a table's views: above
			// the table and outside its form (edit-tags.php prints the views before
			// `#posts-filter`), so the choice is a small GET form of its own and nests in
			// nothing. A term list has no `restrict_manage_posts` to borrow.
			add_filter( "views_edit-{$taxonomy}", array( $this, 'addView' ) );
		}
	}

	/** The language the column speaks of — null for all of them. */
	private function chosen(): ?string {
		if ( null === $this->chosen ) {
			$codes = array_map( static fn( array $lang ): string => self::str( $lang['code'] ?? '' ), $this->targets() );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which language a list shows, validated against the enabled ones below
			$found        = self::chosenIn( wp_unslash( $_GET ), wp_doing_ajax() ? (string) wp_get_referer() : '', $codes );
			$this->chosen = null === $found ? false : $found;
		}
		return false === $this->chosen ? null : $this->chosen;
	}

	/**
	 * The chosen language out of a request's query, or out of the URL of the screen an AJAX
	 * row was asked from — only ever one of the enabled non-default codes, else null.
	 *
	 * @param array<string,mixed> $query   the request's query (`$_GET`, unslashed)
	 * @param string              $referer the asking screen's URL, '' when the request is not AJAX
	 * @param string[]            $codes   the enabled non-default languages
	 */
	public static function chosenIn( array $query, string $referer, array $codes ): ?string {
		$raw = $query[ self::PARAM ] ?? null;
		if ( null === $raw && '' !== $referer ) {
			parse_str( (string) wp_parse_url( $referer, PHP_URL_QUERY ), $from );
			$raw = $from[ self::PARAM ] ?? null;
		}
		$raw = is_string( $raw ) ? $raw : '';
		return '' !== $raw && in_array( $raw, $codes, true ) ? $raw : null;
	}

	/**
	 * `views_edit-{taxonomy}`: the screen's language dropdown.
	 *
	 * @param mixed $views array<string,string>
	 * @return mixed
	 */
	public function addView( $views ) {
		if ( ! is_array( $views ) ) {
			return $views; // another plugin's callback returned nothing
		}
		// The rows stay what WordPress was showing — the page, the search, the sort —
		// because the choice changes what the column says, not which terms are listed.
		$keep = array();
		foreach ( array( 'taxonomy', 'post_type', 's', 'orderby', 'order', 'paged' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: carried back into the same GET screen
			$value = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
			if ( '' !== $value ) {
				$keep[ $key ] = $value;
			}
		}
		$views['zl-langview'] = self::viewHtml( $this->targets(), $this->chosen(), $keep );
		return $views;
	}

	/**
	 * The dropdown itself: «All languages» and each enabled non-default language by its own
	 * name — the post lists' first option, so the two screens open the same way — and a
	 * button, because the choice is a GET form like core's own «Filter».
	 *
	 * @param array<int,array<string,mixed>> $targets the enabled non-default languages
	 * @param array<string,string>           $keep    query vars carried back as they were
	 */
	public static function viewHtml( array $targets, ?string $chosen, array $keep ): string {
		$out = '<form method="get" class="zl-admin zl-langview">';
		foreach ( $keep as $key => $value ) {
			$out .= '<input type="hidden" name="' . esc_attr( (string) $key ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}
		$out .= '<label class="screen-reader-text" for="zl-col-lang">' . esc_html__( 'Language shown in the Languages column', 'zero-lingua' ) . '</label>'
			. '<select name="' . esc_attr( self::PARAM ) . '" id="zl-col-lang">'
			. '<option value="">' . esc_html__( 'All languages', 'zero-lingua' ) . '</option>';
		foreach ( $targets as $lang ) {
			$code = self::str( $lang['code'] ?? '' );
			if ( '' === $code ) {
				continue;
			}
			$out .= '<option value="' . esc_attr( $code ) . '"' . ( $chosen === $code ? ' selected="selected"' : '' ) . '>'
				. esc_html( self::str( $lang['native_name'] ?? $lang['english_name'] ?? $code ) ) . '</option>';
		}
		return $out . '</select> <button type="submit" class="button">' . esc_html__( 'Show', 'zero-lingua' ) . '</button></form>';
	}

	/** The same chip styling edit.php uses — one vocabulary, one stylesheet. */
	public function enqueueAssets( string $hook ): void {
		if ( 'edit-tags.php' === $hook || 'term.php' === $hook ) {
			PostListColumn::chipStyles();
		}
	}

	/**
	 * Enabled non-default languages.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function targets(): array {
		return array_values( array_filter( $this->registry->enabled(), static fn( $l ) => empty( $l['default'] ) ) );
	}

	/**
	 * @param mixed $columns array<string,string>
	 * @return mixed
	 */
	public function addColumn( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns; // another plugin's callback returned nothing
		}
		// With one language chosen the header NAMES it: the column speaks of that one only,
		// and a header still saying «Languages» would promise the others.
		$head = esc_html__( 'Languages', 'zero-lingua' );
		if ( null !== $this->chosen() ) {
			foreach ( $this->targets() as $lang ) {
				if ( self::str( $lang['code'] ?? '' ) === $this->chosen() ) {
					$head = esc_html( self::str( $lang['native_name'] ?? $lang['english_name'] ?? $this->chosen() ) );
				}
			}
		}
		// Before the count column when present, else appended — the same "sit next to
		// the numbers, not at the far right" placement the post list uses.
		$out = array();
		foreach ( $columns as $key => $label ) {
			if ( 'posts' === $key ) {
				$out[ self::COL ] = Brand::markedLabel( $head );
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out[ self::COL ] ) ) {
			$out[ self::COL ] = Brand::markedLabel( $head );
		}
		return $out;
	}

	/**
	 * Term columns are FILTERS, not actions: whatever is returned is printed. A
	 * column that echoed instead would print above the row it belongs to.
	 *
	 * @param mixed $content
	 * @return mixed
	 */
	public function renderColumn( $content, string $column, int $term_id ) {
		if ( self::COL !== $column ) {
			return $content;
		}
		$term = get_term( $term_id );
		if ( ! $term instanceof \WP_Term ) {
			return $content;
		}

		// The screen's rows are read once, only the rows it PRINTS: a hierarchical
		// taxonomy in default order holds every term and slices one screen in PHP, and
		// priming all of them would work out the whole taxonomy per visit, so ListSlice
		// works out the shown rows the way WordPress does.
		$chosen = $this->chosen();
		$langs  = null !== $chosen
			? array( $chosen )
			: array_map( static fn( array $lang ): string => self::str( $lang['code'] ?? '' ), $this->targets() );
		if ( null === $this->sets ) {
			$this->sets = array();
			$items      = $this->screenTerms();
			if ( array() !== $items ) {
				$this->names = $this->taxonomies->primeNames( $items );
				$this->status->primeTerms( $items );
				$all         = array();
				foreach ( $items as $item ) {
					if ( $item instanceof \WP_Term ) {
						$this->sets[ (int) $item->term_id ] = array_keys( $this->taxonomies->stringsFor( $item ) );
						$all = array_merge( $all, $this->sets[ (int) $item->term_id ] );
						// A name with nothing to translate has no hash: '' says it was asked,
						// so its row does not ask again (oneLanguage()).
						$this->names[ (int) $item->term_id ] ??= '';
					}
				}
				// One language chosen: only its counts are asked, and the names' text in it
				// is read here, for every row at once: read row by row, the translation is one
				// statement per term — invisible at six categories, a wall at eight hundred.
				$this->status->primeHashes( $all, $langs );
				if ( null !== $chosen && null !== $this->tm ) {
					$this->tm->reader()->primeRaw( array_values( array_filter( $this->names, static fn( string $h ): bool => '' !== $h ) ), $chosen );
				}
			}
		}
		// The term's whole set — name, description and its own custom fields — from
		// the one definition of it, so this column and the panel's row can never
		// count different things about the same category.
		$hashes = $this->sets[ $term_id ] ?? array_keys( $this->taxonomies->stringsFor( $term ) );

		if ( null !== $chosen ) {
			return $this->oneLanguage( $term, $hashes, $chosen );
		}

		$items = array();
		$url   = self::panelUrl( $term_id );
		foreach ( $this->targets() as $lang ) {
			$code = self::str( $lang['code'] ?? '' );
			// One completeness read per (term × language), reused for the colour AND
			// the tooltip: a second call for the wording would double the query count
			// on a paginated screen.
			$c = $this->status->completenessOf( $hashes, $code, 0, $term_id );
			if ( 'none' !== Status::label( $c ) ) {
				$items[] = array( 'lang' => $lang, 'c' => $c, 'url' => $url );
			}
		}

		$tag = $this->writtenTag( $term_id );
		return self::listCell( $items, $tag, __( 'Open this term in Zerø Lingua (new tab)', 'zero-lingua' ), OriginalOnly::covers( PostAbsent::TERM, $term_id ) );
	}

	/**
	 * «EN?»: the name and description read as another language. Every verdict of the
	 * screen is read in one query, the first time a row asks, from the list table's own rows.
	 */
	private function writtenTag( int $term_id ): string {
		if ( null === $this->written ) {
			return '';
		}
		if ( ! $this->primed ) {
			$this->primed = true;
			$this->written->prime( PostAbsent::TERM, array_map( static fn( \WP_Term $t ): int => (int) $t->term_id, $this->screenTerms() ) );
		}
		return wp_kses_post( $this->written->tag( PostAbsent::TERM, $term_id ) );
	}

	/**
	 * The cell when the screen speaks of ONE language: its chip and what the name says in it.
	 *
	 * @param string[] $hashes the term's set
	 */
	private function oneLanguage( \WP_Term $term, array $hashes, string $code ): string {
		$lang = array( 'code' => $code );
		foreach ( $this->targets() as $target ) {
			if ( self::str( $target['code'] ?? '' ) === $code ) {
				$lang = $target;
			}
		}
		$term_id = (int) $term->term_id;
		$c       = $this->status->completenessOf( $hashes, $code, 0, $term_id );
		$text    = null;
		if ( null !== $this->tm ) {
			if ( ! array_key_exists( $term_id, $this->names ) ) {
				$this->names[ $term_id ] = $this->taxonomies->primeNames( array( $term ) )[ $term_id ] ?? '';
				if ( '' !== $this->names[ $term_id ] ) {
					$this->tm->reader()->primeRaw( array( $this->names[ $term_id ] ), $code );
				}
			}
			$name = $this->names[ $term_id ];
			$text = self::nameSays( (string) $term->name, $name, '' !== $name ? $this->tm->reader()->translate( $name, $code, false ) : null );
		}
		return self::oneLanguageCell( $lang, $c, $text, self::panelUrl( $term_id ), $this->writtenTag( $term_id ) );
	}

	/**
	 * What the term's name says in the chosen language: its translation, null while it has none — or, for a name
	 * with NOTHING TO TRANSLATE, the name itself.
	 *
	 * @param string      $name       the term's name, as the source has it
	 * @param string      $hash       the name's hash, '' when it has no unit
	 * @param string|null $translated the name's text in that language, null when none
	 */
	public static function nameSays( string $name, string $hash, ?string $translated ): ?string {
		if ( '' === $hash ) {
			return $name;
		}
		return ( null !== $translated && '' !== $translated ) ? $translated : null;
	}

	/**
	 * A LANGUAGE'S MINI-ROW in wp-admin, one piece for posts and terms: «Español · 8 left» (Status::leftLine),
	 * coloured by its state (Status::shown), the state and its figures as the tooltip.
	 *
	 * @param array<string,mixed>                                                         $lang        the language
	 * @param array{total:int,translated:int,approved?:int,unread?:int,shown?:int,loops?:int[]} $c     Status::completenessOf()
	 * @param bool                                                                        $excluded    true when this post/term is off in this language
	 * @param string                                                                      $redirect_to optional 301 target code when excluded
	 */
	public static function chip( array $lang, array $c, bool $excluded = false, string $redirect_to = '' ): string {
		$name = self::str( $lang['native_name'] ?? $lang['english_name'] ?? $lang['code'] ?? '' );
		if ( $excluded ) {
			$st = '' !== $redirect_to
				? sprintf( 'off · 301 %s', strtoupper( $redirect_to ) )
				: __( 'off', 'zero-lingua' );
			return sprintf(
				'<span title="%s" class="zl-langchip zl-langchip--off"><span class="zl-langchip__name">%s<span class="zl-langchip__sep"> · </span></span><span class="zl-langchip__st">%s</span></span>',
				esc_attr( $name . ' · ' . $st ),
				esc_html( $name ),
				esc_html( $st )
			);
		}
		$shown   = Status::shown( $c );
		$figures = Status::figures( $c );
		$words   = Status::leftWords( $c );
		$off_att = array_key_exists( 'live', $lang ) && empty( $lang['live'] ) ? ' data-offline="' . esc_attr__( 'not live', 'zero-lingua' ) . '"' : '';
		return sprintf(
			'<span title="%s" class="zl-langchip zl-langchip--%s"><span class="zl-langchip__name"%s>%s<span class="zl-langchip__sep"> · </span></span><span class="zl-langchip__st">%s</span></span>',
			esc_attr( '' !== $figures ? $figures : Status::stateWord( $shown ) ),
			esc_attr( str_replace( '_', '-', $shown ) ),
			$off_att,
			esc_html( $name ),
			esc_html( $words )
		);
	}

	/**
	 * Shared Zerø Studio cell for edit.php and edit-tags.php: segmented 3px progress bar, silent
	 * mini-rows with Console glyphs, single-line collapse when done, and fold on 4+ languages.
	 *
	 * @param list<array{lang:array<string,mixed>,c:array{total:int,translated:int,approved?:int,unread?:int,shown?:int,loops?:int[]},url?:string,off?:bool,to?:string}> $items
	 */
	public static function listCell( array $items, string $tag = '', string $link_title = '', bool $original = false ): string {
		if ( array() === $items ) {
			return '<span class="zl-admin"><span class="zl-langchip__empty">' . ( $original ? esc_html__( 'Original', 'zero-lingua' ) : '-' ) . '</span>' . $tag . '</span>';
		}
		$segs = '';
		$rows = '';
		$n    = array( 'ok' => 0, 'clay' => 0, 'sky' => 0, 'off' => 0 );
		foreach ( $items as $it ) {
			$off  = ! empty( $it['off'] );
			$chip = self::chip( $it['lang'], $it['c'], $off, self::str( $it['to'] ?? '' ) );
			$url  = $off ? '' : self::str( $it['url'] ?? '' );
			$seg  = $off ? 'off' : match ( Status::shown( $it['c'] ) ) {
				'translated'             => 'ok',
				'needs_review', 'review' => 'clay',
				default                  => 'sky',
			};
			++$n[ $seg ];
			$segs .= '<span class="zl-pb__seg zl-pb__seg--' . $seg . '"></span>';
			$rows .= '' !== $url
				? sprintf( '<a class="zl-col__link" href="%s" target="_blank" rel="noopener" title="%s">%s</a>', esc_url( $url ), esc_attr( $link_title ), $chip )
				: '<span class="zl-col__row">' . $chip . '</span>';
		}
		$count = count( $items );
		$bar   = '<div class="zl-pb__bar zl-col__bar" aria-hidden="true">' . $segs . '</div>';
		if ( $count > 1 && $n['ok'] === $count ) {
			/* translators: %d: number of target languages */
			$label = sprintf( _n( 'All done · %d language', 'All done · %d languages', $count, 'zero-lingua' ), $count );
			$body  = '<details class="zl-col__fold zl-col__fold--done"><summary><span class="zl-col__done-dot" aria-hidden="true"></span>' . esc_html( $label ) . '</summary><div class="zl-col__rows">' . $rows . '</div></details>';
		} elseif ( $count >= 4 ) {
			$parts = array_filter(
				array(
					/* translators: %d: number of languages waiting for approval */
					$n['clay'] > 0 ? '<span class="zl-pb__sum-clay">' . esc_html( sprintf( __( '%d to approve', 'zero-lingua' ), $n['clay'] ) ) . '</span>' : '',
					/* translators: %d: number of languages with pending texts */
					$n['sky'] > 0 ? '<span class="zl-pb__sum-sky">' . esc_html( sprintf( __( '%d to translate', 'zero-lingua' ), $n['sky'] ) ) . '</span>' : '',
					/* translators: %d: number of excluded languages */
					$n['off'] > 0 ? '<span class="zl-pb__sum-done">' . esc_html( sprintf( __( '%d off', 'zero-lingua' ), $n['off'] ) ) . '</span>' : '',
				)
			);
			/* translators: %d: total target languages */
			$more = sprintf( _n( '%d language', '%d languages', $count, 'zero-lingua' ), $count );
			$body = '<details class="zl-col__fold"><summary><span class="zl-col__sum">' . implode( ' · ', $parts ) . '</span><span class="zl-col__more">' . esc_html( $more ) . '</span></summary><div class="zl-col__rows">' . $rows . '</div></details>';
		} else {
			$body = '<div class="zl-col__rows">' . $rows . '</div>';
		}
		return '<div class="zl-admin zl-col">' . $bar . $body . $tag . '</div>';
	}

	/**
	 * One language's cell: the chip (the term's whole set, coloured and worded as every other
	 * surface does) as the door to the panel, and beside it the name's text in that language
	 * — or that it has none yet, which on this screen is the point of looking.
	 *
	 * @param array<string,mixed>                                                               $lang the language
	 * @param array{total:int,translated:int,approved?:int,unread?:int,shown?:int,loops?:int[]} $c    Status::completenessOf() of the term's set
	 * @param string|null                                                                       $text the name's text in that language, null when it has none
	 * @param string                                                                            $url  the panel, opened on this term
	 * @param string                                                                            $tag  «EN?», already escaped (writtenTag())
	 */
	public static function oneLanguageCell( array $lang, array $c, ?string $text, string $url, string $tag = '' ): string {
		if ( 'none' === Status::label( $c ) ) {
			return '<span class="zl-admin"><span class="zl-langchip__empty">—</span>' . $tag . '</span>';
		}
		$code = self::str( $lang['code'] ?? '' );
		$chip = self::chip( $lang, $c );
		$said = ( null !== $text && '' !== $text )
			? '<span class="zl-langcol__text" lang="' . esc_attr( $code ) . '">' . esc_html( $text ) . '</span>'
			: '<span class="zl-langcol__text zl-langcol__text--none">' . esc_html__( 'to translate', 'zero-lingua' ) . '</span>';
		// The chip is the door, as with every language shown (new tab: see renderColumn());
		// the text stays plain so it can be read and copied.
		return sprintf(
			'<span class="zl-admin zl-langcol"><a href="%s" target="_blank" rel="noopener" title="%s">%s</a>%s%s</span>',
			esc_url( $url ),
			esc_attr__( 'Open this term in Zerø Lingua (new tab)', 'zero-lingua' ),
			$chip,
			$said,
			$tag
		);
	}

	/**
	 * The panel, opened ON this term. `?zero-lingua` is the product's own standalone door (BuilderPanel), and it
	 * deliberately carries no builder's name: on a site without Etch it is the front door.
	 */
	public static function panelUrl( int $term_id ): string {
		return add_query_arg(
			array(
				'zero-lingua' => '1',
				'zl_item'     => 'term:' . $term_id,
			),
			home_url( '/' )
		);
	}
	/**
	 * The terms this screen prints: the table's own items when they are one screen, else the
	 * screen WordPress deals out of them (ListSlice). [] with no list table to ask.
	 *
	 * @return \WP_Term[]
	 */
	private function screenTerms(): array {
		if ( null !== $this->screen_terms ) {
			return $this->screen_terms;
		}
		$table = $GLOBALS['wp_list_table'] ?? null;
		$items = $table->items ?? array();
		$items = array_values( array_filter( is_array( $items ) ? $items : array(), static fn( $t ): bool => $t instanceof \WP_Term ) );
		$per   = PostListColumn::perPage();
		if ( $per <= 0 ) {
			return $this->screen_terms = array();
		}
		if ( count( $items ) > $per && $table instanceof \WP_Terms_List_Table ) {
			$args     = (array) $table->callback_args;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which rows WordPress is about to print, the same test it makes
			$search   = ! empty( $_REQUEST['s'] );
			$taxonomy = (string) ( $args['taxonomy'] ?? '' );
			if ( is_taxonomy_hierarchical( $taxonomy ) && ! isset( $args['orderby'] ) ) {
				$shown = array_flip( ListSlice::terms( $items, $search ? array() : _get_term_hierarchy( $taxonomy ), (int) ( $args['offset'] ?? 0 ), (int) ( $args['number'] ?? $per ), $search, static fn( int $id ): int => (int) ( get_term( $id, $taxonomy )->parent ?? 0 ) ) );
				$items = array_values( array_filter( $items, static fn( \WP_Term $t ): bool => isset( $shown[ (int) $t->term_id ] ) ) );
			}
		}
		return $this->screen_terms = $items;
	}

	/** Narrow a mixed value to string for strict casting. */
	private static function str( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
