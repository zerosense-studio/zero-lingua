<?php
/**
 * Derived translation status. Never stores authoritative flags — completeness
 * is computed from the post's current string set vs the TM.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Elementor\Documents as ElementorDocuments;
use ZeroLingua\Frontend\DynamicFields;
use ZeroLingua\Frontend\WooAttributes;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Seo\MetaCollector;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\TranslationMemory;

final class Status {

	/**
	 * WHAT A PAGE'S LOOPS SHOW (decision 16), one row per value: a post id, or `es:123` for a
	 * post shown only in some languages — and, under the second key, what can change that list
	 * (`t:<type>`, `t:<type>:comments`, `c:<component id>`). Written by Admin\LoopShown::measure();
	 * declared here, where the status reads them, so Translate never depends on Admin.
	 */
	public const SHOWN_META    = '_zl_shown';
	public const SHOWN_BY_META = '_zl_shown_by';

	/**
	 * hash => Extractor::verdict() of its source: OWED, MACHINE ("the engine refuses to translate this") or FIGURE
	 * (a figure with a unit, decision 17).
	 *
	 * @var array<string,int>
	 */
	private array $verdict = array();

	/**
	 * hash => "the site owner locked this text".
	 *
	 * @var array<string,bool>
	 */
	private array $locked = array();

	/** @var array<string,string> hash => the language its source is written in ('' default), filled with $locked (L27077) */
	private array $written = array();

	/**
	 * post id => hashes that only a deactivated SEO plugin's leftovers contribute. Memoised for the same reason
	 * $verdict is: completenessOf() runs once per language over one post, and this answer cannot vary by language.
	 *
	 * @var array<int,string[]>
	 */
	private array $orphans = array();

	/**
	 * post id => the post's own (non-SEO) units. Memoised because it parses
	 * post_content and completenessOf() runs once per language over one post.
	 *
	 * @var array<int,array<string,true|array<string,mixed>>>
	 */
	private array $own = array();

	/**
	 * post id => hash => how many of the post's OWN surfaces other than its custom fields produce that text (the
	 * body, the title, the excerpt, a product's attributes, a Bricks tree, what the seam saw).
	 *
	 * @var array<int,array<string,int>>
	 */
	private array $beside = array();

	/**
	 * post id => the seam's rows for it, read for a whole scan at once by
	 * primeForPosts(). ownHashes() takes a post's rows from here when they were
	 * primed and asks TranslationMemory::observedForPost() when they were not.
	 *
	 * @var array<int,string[]>
	 */
	private array $observed = array();

	/** @var array<int,true> the pages a list primed: completenessOf() asks what all their loops show at once */
	private array $pages = array();

	/** @var array<int,string> post id => generatedExcerptHash() */
	private array $excerpt = array();

	/**
	 * @param ContentLanguages|null $languages Which languages a post exists in and is written in.
	 *                                         Null — every caller that builds this class by hand,
	 *                                         the checks among them — counts every language.
	 */
	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly MetaCollector $meta,
		private readonly ?ContentLanguages $languages = null
	) {}

	/**
	 * Content-hashes that make up a post: blocks + title (or component defaults) + dynamic custom fields + SEO
	 * meta.
	 *
	 * @return string[]
	 */
	public function postHashes( int $post_id ): array {
		// The post's existence is the guard, NOT whether it has strings of its own:
		// a post whose title and content are empty still owns its SEO meta
		// (tests/drift-check.php).
		if ( ! get_post( $post_id ) ) {
			return array();
		}
		$units = $this->ownHashes( $post_id );

		// SEO title / description (own fields + Yoast / Rank Math / SlimSEO /
		// SEOPress), so every panel surface offers them for translation.
		foreach ( $this->meta->metaHashes( $post_id ) as $hash ) {
			$units[ $hash ] = true;
		}

		return array_keys( $units );
	}

	/**
	 * Drop what this request memoised about one post (its own units, the places
	 * beside its fields, the seam's rows, its SEO leftovers), for a caller that has
	 * just changed what the post owns in the same request — a render that re-stamped
	 * its fields (PLAN-DEUDA D71). Without it the membership that render recomputes would be
	 * the set this object read BEFORE the stamp moved.
	 */
	public function forgetPost( int $post_id ): void {
		unset( $this->own[ $post_id ], $this->beside[ $post_id ], $this->observed[ $post_id ], $this->orphans[ $post_id ], $this->excerpt[ $post_id ] );
	}

	/**
	 * THE EXCERPT ETCH GENERATES for this post (PLAN-DEUDA D69), '' when none or when the same text is also read
	 * in a place of the page's own (its body, title…).
	 */
	public function generatedExcerptHash( int $post_id ): string {
		if ( ! isset( $this->excerpt[ $post_id ] ) ) {
			$post = $post_id > 0 ? get_post( $post_id ) : null;
			$unit = $post instanceof \WP_Post ? $this->extractor->unit( DynamicFields::generatedExcerpt( $post ) ) : null;
			$hash = $unit ? (string) $unit['hash'] : '';
			$this->excerpt[ $post_id ] = '' !== $hash && ! isset( $this->placesBesideFields( $post_id )[ $hash ] ) ? $hash : '';
		}
		return $this->excerpt[ $post_id ];
	}

	/**
	 * Everything this post owns except its SEO meta, so the orphan discount can ask «is this hash also a real
	 * string of this page?» (one row per text: a title and an SEO title both «Contacto»).
	 *
	 * @return array<string,true|array<string,mixed>> hash => unit
	 */
	private function ownHashes( int $post_id ): array {
		if ( isset( $this->own[ $post_id ] ) ) {
			return $this->own[ $post_id ];
		}
		$post = get_post( $post_id );
		if ( ! $post ) {
			$this->own[ $post_id ]    = array();
			$this->beside[ $post_id ] = array();
			return array();
		}
		// Each contributor below except the field stamp is one PLACE a text is read
		// from by a surface that declares no slot; counted per contributor, the way a
		// term counts its name and its description (PanelItemRoutes::itemStrings).
		$beside = array();
		$place  = static function ( iterable $hashes ) use ( &$beside ): void {
			foreach ( $hashes as $hash ) {
				$beside[ (string) $hash ] = ( $beside[ (string) $hash ] ?? 0 ) + 1;
			}
		};
		// A post Bricks renders owns its tree, not its `post_content` copy (Bricks\Documents::
		// rendersInsteadOfBlocks()); a definition's body is configuration. Mirrored in
		// Collector::onSave() (Translate\AdminLabels).
		$units = BricksDocuments::rendersInsteadOfBlocks( $post_id ) || ( defined( 'ELEMENTOR_VERSION' ) && ElementorDocuments::rendersInsteadOfBlocks( $post_id ) ) || AdminLabels::bodyIsConfiguration( $post )
			? array()
			: $this->extractor->collectBody( (string) $post->post_content, (string) $post->post_type );
		$place( array_keys( $units ) );

		if ( 'wp_block' === $post->post_type ) {
			$defaults = $this->extractor->defaultUnits( $post_id );
			foreach ( $defaults as $hash => $unit ) {
				$units[ $hash ] = $unit;
			}
			$place( array_keys( $defaults ) );
		} elseif ( ! AdminLabels::titleIsAdminLabel( $post ) ) {
			// A definition's or a container's title is an administration label, not
			// content — mirrored in Collector::onSave(); see Translate\AdminLabels.
			$title_unit = $this->extractor->unit( (string) $post->post_title );
			if ( $title_unit ) {
				$units[ $title_unit['hash'] ] = true;
				$place( array( $title_unit['hash'] ) );
			}
		}

		// The EXCERPT, one unit whole — the mirror of Collector::onSave(). A post's
		// short description (WooCommerce) or manual excerpt is served by
		// ClassicContentFilters and by DynamicFields under the same hash.
		$excerpt_unit = ClassicContent::excerptIsContent( $post ) ? $this->extractor->unit( (string) $post->post_excerpt ) : null;
		if ( $excerpt_unit ) {
			$units[ $excerpt_unit['hash'] ] = true;
			$place( array( $excerpt_unit['hash'] ) );
		}

		// Featured image (_thumbnail_id) — mirror of Collector::onSave().
		if ( 'attachment' !== $post->post_type && ! AdminLabels::bodyIsConfiguration( $post ) && function_exists( 'get_post_thumbnail_id' ) ) {
			$thumb_id = MetaReadGate::readingSource( static fn(): int => (int) get_post_thumbnail_id( $post_id ) );
			if ( $thumb_id > 0 ) {
				$thumb_url  = ( new MediaLibrary() )->urlFor( $thumb_id );
				$thumb_unit = '' !== $thumb_url ? $this->extractor->unit( $thumb_url, true ) : null;
				if ( $thumb_unit ) {
					$units[ $thumb_unit['hash'] ] = true;
					$place( array( $thumb_unit['hash'] ) );
				}
			}
		}

		// A product's CUSTOM attributes — the mirror of Collector::onSave().
		$attributes = array_keys( WooAttributes::productUnits( $post, $this->extractor ) );
		foreach ( $attributes as $hash ) {
			$units[ $hash ] = true;
		}
		$place( $attributes );

		// A Bricks document, when the site runs Bricks. Its text lives in postmeta
		// (`_bricks_page_content_2` and the header/footer metas), not in
		// `post_content`, so nothing above can see it — and entering HERE is what
		// keeps membership, the panel, completeness and AI batching from
		// disagreeing about what this post owns.
		if ( BricksDocuments::active() ) {
			$tree = ( new BricksDocuments( $this->extractor ) )->unitsFor( $post_id );
			foreach ( $tree as $hash => $unit ) {
				$units[ $hash ] = $unit;
			}
			$place( array_keys( $tree ) );
		}
		if ( defined( 'ELEMENTOR_VERSION' ) && ElementorDocuments::active() ) {
			$el = ( new ElementorDocuments( $this->extractor ) )->unitsFor( $post_id );
			foreach ( $el as $hash => $unit ) {
				$units[ $hash ] = $unit;
			}
			$place( array_keys( $el ) );
		}

		// Dynamic custom-field strings (collected by DynamicFields from Etch's
		// dynamic-data seam) so completeness / membership / AI cover them too.
		$field_hashes = get_post_meta( $post_id, DynamicFields::HASHES_META, true );
		if ( is_array( $field_hashes ) ) {
			foreach ( $field_hashes as $hash ) {
				$units[ (string) $hash ] = true;
			}
		}

		// The HTML seam's rows: the one contributor not computed from storage (a builder with no
		// integration keeps its text only in the HTML). Read back so MembershipCollector::onSave(),
		// which replaces the post's set with this one, keeps them: a fixpoint.
		$observed = $this->observed[ $post_id ] ?? $this->tm->ownership()->observedForPost( $post_id );
		foreach ( $observed as $hash ) {
			$units[ (string) $hash ] = true;
		}
		$place( $observed );

		$this->own[ $post_id ]    = $units;
		$this->beside[ $post_id ] = $beside;
		return $units;
	}

	/**
	 * How many places beside its custom fields each of this post's texts is read from (hash => count, at least
	 * one), for the slot axis's «shared by N places» (PanelItemRoutes::itemStrings).
	 *
	 * @return array<string,int>
	 */
	public function placesBesideFields( int $post_id ): array {
		$this->ownHashes( $post_id );
		$out = $this->beside[ $post_id ] ?? array();
		foreach ( array_unique( array_map( 'strval', $this->meta->metaHashes( $post_id ) ) ) as $hash ) {
			$out[ $hash ] = ( $out[ $hash ] ?? 0 ) + 1;
		}
		return $out;
	}

	/**
	 * What a page is counted on in $lang (L25803, PrintedSet): what it prints, or its own text while
	 * nobody has looked at it — and which of the two (the surfaces say so).
	 *
	 * @return array{0:string[],1:bool}
	 */
	public function pageHashes( int $post_id, string $lang ): array {
		return PrintedSet::hashesFor( $post_id, $lang, $this->postHashes( $post_id ) );
	}

	/**
	 * What each SEO hash of this post IS (title / description, and whether anyone serves it).
	 *
	 * @return array<string,array{role:string,owner:?string,live:bool}>
	 */
	public function seoRoles( int $post_id ): array {
		return $this->meta->metaRoles( $post_id );
	}

	/**
	 * Read a scan's posts once, before postHashes() reads them one by one: core's primer fills the post and meta
	 * caches in two statements, the seam's rows in one. What postHashes() answers does not change.
	 *
	 * @param int[] $post_ids
	 */
	public function primeForPosts( array $post_ids ): void {
		// Whether each post exists in each language: completenessOf() asks refusal() per
		// post, one read each while the site restricts any post. Read once here, for
		// every list that primes; nothing while nothing is restricted.
		$this->languages?->prime( PostAbsent::POST, array_map( 'intval', $post_ids ) );
		$this->pages += array_fill_keys( array_filter( array_map( 'intval', $post_ids ) ), true );
		// A post already parsed in this request reads nothing again, so it needs no prime.
		$post_ids = array_values( array_filter( array_unique( array_map( 'intval', $post_ids ) ), fn( int $id ): bool => $id > 0 && ! isset( $this->own[ $id ] ) ) );
		if ( array() === $post_ids ) {
			return;
		}
		_prime_post_caches( $post_ids, false, true );
		$this->primeReferenced( $post_ids );
		foreach ( $this->tm->ownership()->observedForPosts( $post_ids ) as $post_id => $hashes ) {
			$this->observed[ $post_id ] = $hashes;
		}
	}

	/**
	 * Prime featured images, inline attachments and referenced components (`wp_block`) in one cache pass.
	 *
	 * @param int[] $post_ids
	 */
	private function primeReferenced( array $post_ids ): void {
		$seen = array_fill_keys( $post_ids, true );
		$refs = array();
		foreach ( $post_ids as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				continue;
			}
			$body = $post->post_content;
			$ids  = MediaLibrary::referencedIds( $body );
			$ids[] = MetaReadGate::readingSource(
				static function () use ( $post_id ): int {
					$v = get_post_meta( $post_id, '_thumbnail_id', true );
					return is_numeric( $v ) ? (int) $v : 0;
				}
			);
			if ( str_contains( $body, '"ref"' ) && preg_match_all( '/"ref"\s*:\s*(\d+)/', $body, $m ) ) {
				$ids = array_merge( $ids, array_map( 'intval', $m[1] ) );
			}
			foreach ( $ids as $id ) {
				if ( $id > 0 && ! isset( $seen[ $id ] ) ) {
					$refs[ $id ] = $id;
				}
			}
		}
		if ( array() !== $refs ) {
			_prime_post_caches( array_values( $refs ), false, true );
		}
	}

	/**
	 * A LIST OF POSTS ABOUT TO BE MEASURED ROW BY ROW, read once: their posts, meta and
	 * seam rows (primeForPosts()), the lock and machine verdict of every hash they carry
	 * (primeCompleteness()), and each language's counts (TranslationMemory::primeStatus()),
	 * so every completenessOf() the rows then ask is answered from memory instead of
	 * about ten statements a row.
	 *
	 * @param int[]    $post_ids
	 * @param string[] $langs    The language codes the rows will be measured in.
	 * @return array<int,string[]> post id => its hashes (postHashes()), for the caller to reuse
	 */
	public function primeRows( array $post_ids, array $langs, bool $with_printed = true ): array {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		if ( array() === $post_ids ) {
			return array();
		}
		$this->primeForPosts( $post_ids );
		$sets = array();
		$all  = array();
		foreach ( $post_ids as $post_id ) {
			$sets[ $post_id ] = $this->postHashes( $post_id );
			$row_hashes       = $with_printed
				? array_merge( $sets[ $post_id ], ...array_map( fn( string $code ): array => $this->pageHashes( $post_id, $code )[0], $langs ) )
				: $sets[ $post_id ];
			foreach ( $row_hashes as $hash ) {
				$all[ (string) $hash ] = true;
			}
		}
		$this->primeHashes( array_keys( $all ), $langs );
		return $sets;
	}

	/**
	 * Whether each of these terms exists in each language, read once for a list: completenessOf() asks per term.
	 *
	 * @param array<mixed> $terms
	 */
	public function primeTerms( array $terms ): void {
		$this->languages?->prime( PostAbsent::TERM, array_map( static fn( mixed $t ): int => $t instanceof \WP_Term ? $t->term_id : 0, $terms ) );
	}

	/**
	 * primeRows() for rows that are not posts (a term list): the lock and machine verdict
	 * of every hash, and each language's counts, in one read each.
	 *
	 * @param string[] $hashes
	 * @param string[] $langs
	 */
	public function primeHashes( array $hashes, array $langs ): void {
		$hashes = array_values( array_unique( array_filter( array_map( 'strval', $hashes ) ) ) );
		if ( array() === $hashes ) {
			return;
		}
		$this->primeCompleteness( $hashes );
		$this->tm->status()->primeStatusMany( $hashes, $langs );
	}

	/**
	 * Fill completenessOf()'s lock and verdict memos for a whole scan in one read, derived in SQL from the scan's
	 * own SELECTs (TranslationMemory::lockAndSourceForScan()).
	 *
	 * @param string[] $post_queries `WP_Query::$request` of every scanned type, SQL_CALC_FOUND_ROWS already stripped.
	 * @param string[] $hashes       The hashes about to be measured: when all are memoised, nothing is read.
	 */
	public function primeCompletenessForScan( array $post_queries, array $hashes = array() ): void {
		if ( array() !== $hashes && array() === array_diff( $hashes, array_keys( $this->locked ) ) && array() === array_diff( $hashes, array_keys( $this->verdict ) ) ) {
			return;
		}
		foreach ( $this->tm->status()->lockAndSourceForScan( $post_queries ) as $hash => $facts ) {
			$this->locked[ $hash ]  ??= $facts['locked'];
			$this->written[ $hash ] ??= $facts['written'];
			$this->verdict[ $hash ] ??= null !== $facts['source'] ? $this->extractor->verdict( $facts['source'] ) : Extractor::OWED;
		}
	}

	/**
	 * Fill completenessOf()'s lock and verdict memos from a literal hash set in one zl_strings read.
	 *
	 * @param string[] $hashes
	 */
	public function primeCompleteness( array $hashes ): void {
		$this->loadSourceFacts( $hashes );
	}

	/**
	 * @return array{total:int,translated:int,approved:int,unread?:int,shown?:int,loops?:int[],loopsDrafts?:int[]}
	 */
	public function completeness( int $post_id, string $lang ): array {
		return $this->completenessOf( $this->postHashes( $post_id ), $lang, $post_id );
	}

	/**
	 * The state of a post in one language, the one function every surface reads (decision 16): its own
	 * text's counts and, for a page whose loops show posts, `shown` and `loops` (those owing work, by
	 * postsOwedAmong()), from what Admin\LoopShown stored. A language the post or term does not owe
	 * (Lang\ContentLanguages::refusal()) is «nothing owed» before anything is read.
	 *
	 * @param string[] $hashes
	 * @return array{total:int,translated:int,approved:int,unread?:int,shown?:int,loops?:int[],loopsDrafts?:int[]}
	 */
	public function completenessOf( array $hashes, string $lang, int $post_id = 0, int $term_id = 0 ): array {
		if ( null !== $this->languages && null !== $this->languages->refusal( $term_id > 0 ? PostAbsent::TERM : PostAbsent::POST, $term_id > 0 ? $term_id : $post_id, $lang ) ) {
			return array( 'total' => 0, 'translated' => 0, 'approved' => 0 );
		}
		$c     = $this->own( $hashes, $lang, $post_id );
		$shown = $post_id > 0 ? $this->shownOf( $post_id, $lang ) : array();
		if ( array() === $shown ) {
			return $c;
		}
		// Asked with what every page a list primed shows, whenever this page's are not known: one
		// statement per language for the whole list, and one more after a write emptied the memo.
		$this->pages[ $post_id ] = true;
		return $c + array(
			'shown'       => count( $shown ),
			'loops'       => $this->tm->status()->postsOwedAmong( $shown, $lang, fn(): array => array_merge( ...array_map( fn( int $page ): array => $this->shownOf( $page, $lang ), array_keys( $this->pages ) ) ) ),
			// …and those whose whole debt is drafts (from the same statement): no AI run sends them anything, approve does.
			'loopsDrafts' => $this->tm->status()->postsOwedAmong( $shown, $lang, null, true ),
		);
	}

	/**
	 * @return int[] the posts this page's loops show in $lang (SHOWN_META: `123` in every language,
	 *               `es:123` in es only), from the meta cache the page's own reads filled.
	 */
	private function shownOf( int $post_id, string $lang ): array {
		$out = array();
		foreach ( (array) get_post_meta( $post_id, self::SHOWN_META ) as $value ) {
			$at = explode( ':', is_scalar( $value ) ? (string) $value : '', 2 );
			$id = (int) end( $at );
			if ( $id > 0 && ( 1 === count( $at ) || $lang === $at[0] ) ) {
				$out[ $id ] = $id;
			}
		}
		return array_values( $out );
	}

	/**
	 * The pages whose loops show one of these posts, $limit at most, in one read by the meta_key
	 * index: a write to a card moves their state (RestApi\PanelRepaint::withShowing()).
	 *
	 * @param int[] $post_ids
	 * @return int[]
	 */
	public function pagesShowing( array $post_ids, int $limit ): array {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		if ( array() === $post_ids ) {
			return array();
		}
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND CAST( SUBSTRING_INDEX( meta_value, ':', -1 ) AS UNSIGNED ) IN ( " . implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) ) . ' ) LIMIT %d', array_merge( array( self::SHOWN_META ), $post_ids, array( $limit ) ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.SlowDBQuery
	}

	/**
	 * @param string[] $hashes
	 * @return array{total:int,translated:int,approved:int,unread?:int} the post's own text: completenessOf() without its loops
	 */
	private function own( array $hashes, string $lang, int $post_id ): array {
		// A locked string leaves the set, not just the denominator: it serves its source in every
		// language, and a lock on an already translated string would otherwise read «translated».
		$hashes = array_values( array_diff( $hashes, $this->lockedHashes( $hashes, $lang ) ) );
		// A FIGURE WITH A UNIT leaves the set the same way (decision 17):
		// «126 Stk.» goes to the AI with the rest but is not work a page owes, translated
		// or not. Out of the denominator only, like a machine value, it would come back
		// as «1 to approve» the moment the AI drafted it. Numbers::isFigureWithUnit().
		$hashes = array_values( array_diff( $hashes, $this->verdictHashes( $hashes, Extractor::FIGURE ) ) );
		// …and so does the excerpt Etch generates for it: counted on the cards that print it.
		$hashes = $post_id > 0 ? array_values( array_diff( $hashes, array( $this->generatedExcerptHash( $post_id ) ) ) ) : $hashes;

		$total = count( $hashes );
		if ( 0 === $total ) {
			return array( 'total' => 0, 'translated' => 0, 'approved' => 0 );
		}
		// A machine value with no row is not owed work (the source is the finished state); once
		// someone types a per-language URL it is an ordinary string (same rule as the bar's
		// fePileOf()). SEO meta of a deactivated plugin joins it, but needs $post_id: orphanhood
		// is a property of (post, hash). Omitting it only leaves those strings counted.
		$idle_set = $this->verdictHashes( $hashes, Extractor::MACHINE );
		// …and so is a text written in $lang (L27077) until it has a row there: the bar's rule (fePileOf()).
		$idle_set = array_merge( $idle_set, array_keys( array_intersect( array_intersect_key( $this->written, array_flip( $hashes ) ), array( $lang ) ) ) );
		if ( $post_id > 0 ) {
			$orphans = $this->orphans[ $post_id ] ??= $this->meta->orphanHashes( $post_id );
			// …but never a hash the page itself also owns (an SEO title repeating the post title):
			// discounting it would report the post complete while it serves an untranslated title.
			$orphans  = array_diff( $orphans, array_keys( $this->ownHashes( $post_id ) ) );
			$idle_set = array_merge( $idle_set, array_intersect( $orphans, $hashes ) );
		}
		// One set, deduplicated: a hash that is BOTH a machine value and an orphan
		// must leave the denominator once, not twice.
		$idle_set = array_values( array_unique( $idle_set ) );
		$idle     = array() === $idle_set
			? 0
			: count( $idle_set ) - $this->tm->status()->countTranslatedAmong( $idle_set, $lang );

		return array(
			'total'      => max( 0, $total - $idle ),
			'translated' => $this->tm->status()->countTranslatedAmong( $hashes, $lang ),
			'approved'   => $this->tm->status()->countApprovedAmong( $hashes, $lang ),
			'unread'     => $this->tm->status()->countApprovedAmong( $hashes, $lang, true ),
		);
	}

	/** @param string[] $hashes */
	private function loadSourceFacts( array $hashes ): void {
		$unknown = array_values( array_unique( array_filter( array_map( 'strval', $hashes ), fn( string $h ): bool => '' !== $h && ( ! array_key_exists( $h, $this->locked ) || ! array_key_exists( $h, $this->verdict ) ) ) ) );
		if ( array() === $unknown ) {
			return;
		}
		$written = $this->tm->sources()->writtenAmong( $unknown, '', false ); // no read on a site that marked nothing
		$facts   = $this->tm->rows()->sourceFactsForHashes( $unknown );
		foreach ( $unknown as $hash ) {
			$row                    = $facts[ $hash ] ?? null;
			$this->locked[ $hash ]  = (bool) ( $row['locked'] ?? false );
			$this->written[ $hash ] = $written[ $hash ] ?? '';
			$this->verdict[ $hash ] = null !== $row ? $this->extractor->verdict( $row['source'] ) : Extractor::OWED;
		}
	}

	/**
	 * @param string[] $hashes
	 * @return string[]
	 */
	private function verdictHashes( array $hashes, int $verdict ): array {
		$this->loadSourceFacts( $hashes );
		return array_values( array_filter( $hashes, fn( string $hash ): bool => $verdict === ( $this->verdict[ $hash ] ?? Extractor::OWED ) ) );
	}

	/**
	 * @param string[] $hashes
	 * @return string[]
	 */
	private function lockedHashes( array $hashes, string $lang ): array {
		unset( $lang );
		$this->loadSourceFacts( $hashes );
		return array_values( array_filter( $hashes, fn( string $hash ): bool => $this->locked[ $hash ] ?? false ) );
	}

	/**
	 * Post ids done (or not) in one language: the wp-admin filter's question, answered here so it
	 * agrees with the chip. Done: every membership hash approved, locked, or a machine value nobody
	 * translated, in one SQL read (L15388), sealing first. Not the orphan-SEO discount (an N+1): such
	 * a post paints green but stays in «todo». $work keeps figures with a unit (decision 17).
	 *
	 * @param 'done'|'todo' $state
	 * @param string[]      $post_types
	 * @return int[]
	 */
	public function postIdsMatching( string $lang, string $state, array $post_types = array(), bool $work = false ): array {
		$this->tm->sources()->sealUnsealed();
		// The screen's post type rides through when the caller knows it: the wp-admin
		// filter always does, and it narrows the read from «every post on the site»
		// to «this type's».
		return $this->tm->status()->postIdsOwed( $lang, 'done' === $state, $post_types, $work, self::SHOWN_META );
	}

	/**
	 * The same question as a subquery for a WP_Query's WHERE (Admin\PostListColumn::applyFilter),
	 * here because the discounts are this class's definition of «done».
	 *
	 * @param 'done'|'todo' $state
	 * @param string[]      $post_types
	 */
	public function owedPostIdsSql( string $lang, string $state, array $post_types = array() ): string {
		$this->tm->sources()->sealUnsealed();
		return $this->tm->status()->owedPostIdsSql( $lang, 'done' === $state, $post_types, false, self::SHOWN_META );
	}

	/**
	 * Map a completeness tuple to a status word (none | untranslated | partial | needs_review | translated); a
	 * live language serves only approved strings, so unapproved reads `needs_review`.
	 *
	 * @param array{total:int,translated:int,approved?:int,shown?:int,loops?:int[]} $c
	 */
	public static function label( array $c ): string {
		$shown      = (int) ( $c['shown'] ?? 0 );
		$done       = $shown - count( (array) ( $c['loops'] ?? array() ) );
		$total      = (int) ( $c['total'] ?? 0 ) + $shown;
		$translated = (int) ( $c['translated'] ?? 0 );
		$approved   = (int) ( $c['approved'] ?? $translated ) + $done;
		$translated += $done;
		if ( 0 === $total ) {
			return 'none';
		}
		if ( $translated >= $total ) {
			return $approved >= $total ? 'translated' : 'needs_review';
		}
		return $translated > 0 ? 'partial' : 'untranslated';
	}

	/**
	 * THE ONE FIGURE PER LANGUAGE (Marco 13-11, L26722): what a visitor does not read translated yet —
	 * to translate and drafts. What is served and nobody read (`auto`) is «to approve · live», not left.
	 *
	 * @param array{total:int,translated:int,approved?:int}|null $c
	 */
	public static function left( ?array $c ): int {
		return null === $c ? 0 : max( 0, (int) ( $c['total'] ?? 0 ) - (int) ( $c['approved'] ?? $c['translated'] ?? 0 ) );
	}

	/**
	 * «Español · 8 left», the same words on the admin-bar chip, its rows, the list column and the metabox,
	 * and the posts its loops show still owing work, by their own number (decision 16).
	 *
	 * @param array{total:int,translated:int,approved?:int,loops?:int[]}|null $c
	 */
	public static function leftLine( string $name, ?array $c ): string {
		return $name . ' · ' . self::leftWords( $c );
	}

	/**
	 * «8 left» (and «· 3 in loops»), leftLine() without the language's name. Nothing left but served and read by
	 * nobody: the page's state in words, «to approve», not a second figure.
	 *
	 * @param array{total:int,translated:int,approved?:int,unread?:int,shown?:int,loops?:int[],loopsDrafts?:int[]}|null $c
	 */
	public static function leftWords( ?array $c ): string {
		$n     = self::left( $c );
		$loops = count( (array) ( $c['loops'] ?? array() ) );
		if ( 0 === $n ) {
			if ( (int) ( $c['unread'] ?? 0 ) > 0 ) {
				$line = __( 'to approve', 'zero-lingua' );
			} else {
				/* translators: status label when every text in a language is translated and approved: «Español · done». */
				return $loops > 0 ? sprintf( __( '%d in loops', 'zero-lingua' ), $loops ) : __( 'done', 'zero-lingua' );
			}
		} elseif ( null !== $c && (int) ( $c['total'] ?? 0 ) > 0 && (int) ( $c['translated'] ?? 0 ) >= (int) ( $c['total'] ?? 0 ) ) {
			/* translators: %d: how many drafts in a language are waiting for approval when nothing is untranslated: «Español · 1 to approve». */
			$line = sprintf( _n( '%d to approve', '%d to approve', $n, 'zero-lingua' ), $n );
		} else {
			/* translators: %d: how many texts a visitor does not read translated yet (untranslated or drafts): «Español · 8 left». */
			$line = sprintf( _n( '%d left', '%d left', $n, 'zero-lingua' ), $n );
		}
		/* translators: %d: how many posts this page's loops show that still owe work, after «8 left». */
		return $loops > 0 ? $line . ' · ' . sprintf( __( '%d in loops', 'zero-lingua' ), $loops ) : $line;
	}

	/**
	 * The page's state for whoever edits (juego A): label(), except what is all served with some of it
	 * read by nobody, which is `review` — «to approve · live». label() itself is API and keeps its words.
	 *
	 * @param array{total:int,translated:int,approved?:int,unread?:int,shown?:int,loops?:int[]} $c
	 */
	public static function shown( array $c ): string {
		$word = self::label( $c );
		return 'translated' === $word && (int) ( $c['unread'] ?? 0 ) > 0 ? 'review' : $word;
	}

	/** shown()'s words, as the panel's stateHtml() says them: «to approve · live» for `review`. */
	public static function stateWord( string $shown ): string {
		return match ( $shown ) {
			'translated'   => __( 'approved', 'zero-lingua' ),
			'needs_review' => __( 'to approve', 'zero-lingua' ),
			/* translators: the state of a translation visitors already read and nobody approved (AI, imported, an agent). */
			'review'       => __( 'to approve', 'zero-lingua' ) . ' · ' . _x( 'live', 'served and read by nobody', 'zero-lingua' ),
			'none'         => '—',
			default        => __( 'to translate', 'zero-lingua' ),
		};
	}

	/**
	 * A language's line of figures, for a tooltip: «1 to translate · 2 to approve · 5 approved», where
	 * «to approve» holds drafts and what is served unread, and «approved» what a person approved.
	 *
	 * @param array{total:int,translated:int,approved?:int,unread?:int,loops?:int[]}|null $c
	 */
	public static function figures( ?array $c ): string {
		$total = (int) ( $c['total'] ?? 0 );
		$loops = count( (array) ( $c['loops'] ?? array() ) );
		/* translators: %d: how many posts a page's query loops show that are not translated in this language. */
		$cards      = $loops > 0 ? array( sprintf( _n( '%d item its loops show is pending', '%d items its loops show are pending', $loops, 'zero-lingua' ), $loops ) ) : array();
		$translated = (int) ( $c['translated'] ?? 0 );
		$approved   = min( $translated, (int) ( $c['approved'] ?? $translated ) ) - (int) ( $c['unread'] ?? 0 );
		return null === $c || 0 === $total ? implode( ' · ', $cards ) : implode(
			' · ',
			array_merge(
				array(
					/* translators: %d: how many texts have no translation yet, in a status summary («to translate · to approve»). */
					sprintf( _n( '%d to translate', '%d to translate', max( 0, $total - $translated ), 'zero-lingua' ), max( 0, $total - $translated ) ),
					/* translators: %d: number of translations waiting on the review gate. */
					sprintf( _n( '%d to approve', '%d to approve', $translated - $approved, 'zero-lingua' ), $translated - $approved ),
					/* translators: %d: how many texts are approved, in a line of figures («to translate · to approve · approved»). */
					sprintf( _n( '%d approved', '%d approved', $approved, 'zero-lingua' ), $approved ),
				),
				$cards
			)
		);
	}

	/** What a page's numbers count, said once for every surface that shows them beside the bar's (L25803). */
	public static function scopeNote(): string {
		return __( 'What this page prints in each language (its text, templates, menus, site-wide texts, SEO and hidden texts) and the posts its loops show, each counted once: the translation bar’s numbers.', 'zero-lingua' );
	}

	/** Said beside a page's numbers while nobody has looked at it yet (PrintedSet): they are its own text only. */
	public static function unmeasured(): string {
		return __( 'counted from its own text — open the page once to count what it prints', 'zero-lingua' );
	}
}
