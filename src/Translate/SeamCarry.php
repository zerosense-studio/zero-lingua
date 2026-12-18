<?php
/**
 * The seam carry (L21904, L22210): when a plain body is collected (never on a visit), what the HTML seam
 * served for its printed text (keys M and twins) is copied onto the post's V rows where they have none.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Blocks\BlockFormats;
use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\Recollector;
use ZeroLingua\Lang\LanguageSwitch;
use ZeroLingua\Seam\Identity;
use ZeroLingua\Seam\Segmenter;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\TranslationRows;

final class SeamCarry {

	/**
	 * The carry's own version. Bump only when the past needs carrying again.
	 *
	 * 1 — the seam's translations of a body, onto the rows the post owns.
	 */
	public const VERSION = 1;

	/**
	 * Post meta: up to WHEN (the database's clock) the seam's translations of this post's body
	 * were offered to it after the stamp — what was written at or before it is spent there.
	 */
	public const OFFERED_META = '_zl_seam_offered';

	/** `<p>`: what a unit is printed inside, to be cut as the seam cut the page. */
	private const OPEN = '<p>';

	private ?Identity $identity = null;

	private ?Segmenter $segmenter = null;

	/** @var array<int,int> post id => when it went to the trash (Unix time, 0 unknown), read on `untrash_post` */
	private array $trashed = array();

	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly Extractor $extractor,
		private readonly Hasher $hasher
	) {}

	/**
	 * The save_post entry, for a save a person who can edit the post made (byAnEditor()): the past before the stamp, evidence after it.
	 *
	 * @param mixed $post See Translate\Collector::onSave(): core can hand null, and $post_id is then a stale insert_id.
	 */
	public function onSave( int $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || ! self::byAnEditor( $post ) ) {
			return;
		}
		$this->onPass( $post );
	}

	/**
	 * The pass's entry (Recollector's per-post closure), also run by a save that passed the editor's
	 * gate. No capability asked: the pass is never a visit, and a per-post check would leave posts
	 * the administrator cannot edit uncarried under the stamp.
	 */
	public function onPass( \WP_Post $post ): void {
		$id = (int) $post->ID;
		if ( self::carriesElementor( $post ) ) {
			$skipped = $this->skippedSince( $id );
			$this->carryUnits( ( new \ZeroLingua\Elementor\Documents( $this->extractor ) )->unitsFor( $id ), $this->sinceFor( $id ), $skipped, $id, false );
			if ( null !== $skipped ) {
				$this->paid( $id );
			}
			return;
		}
		if ( ! self::carries( $post ) ) {
			return;
		}
		$skipped = $this->skippedSince( $id );
		$this->carryBody( (string) $post->post_content, (string) $post->post_type, $this->sinceFor( $id ), $skipped, $id );
		if ( null !== $skipped ) {
			$this->paid( $id );
		}
	}

	/**
	 * `untrash_post`: WHEN the post went to the trash, read for onUntrash() — core deletes `_wp_trash_meta_time`
	 * right after this action, before it saves the post and fires `untrashed_post`.
	 *
	 * @param int|string $post_id
	 */
	public function onUntrashing( $post_id ): void {
		$at = get_post_meta( (int) $post_id, '_wp_trash_meta_time', true );
		$this->trashed[ (int) $post_id ] = is_numeric( $at ) ? (int) $at : 0;
	}

	/**
	 * A post in the trash while the pass ran is outside it: its past and locks are carried when it comes back
	 * (`untrashed_post`, after save_post), as drafts once settled.
	 *
	 * @param int|string $post_id
	 */
	public function onUntrash( $post_id ): void {
		$post    = get_post( (int) $post_id );
		$trashed = $this->trashed[ (int) $post_id ] ?? 0;
		unset( $this->trashed[ (int) $post_id ] );
		if ( ! $post instanceof \WP_Post || ! self::byAnEditor( $post ) || ( ! self::carries( $post ) && ! self::carriesElementor( $post ) ) ) {
			return;
		}
		$stamp = $this->stamp();
		$at    = (int) ( $stamp['t'] ?? 0 );
		if ( null !== $stamp && $trashed > 0 && $at > 0 && $trashed >= $at ) {
			return;
		}
		$first = null === $stamp ? null : (string) ( $stamp['first'] ?? $stamp['at'] );
		if ( self::carriesElementor( $post ) ) {
			$this->carryUnits( ( new \ZeroLingua\Elementor\Documents( $this->extractor ) )->unitsFor( (int) $post->ID ), null, $first, (int) $post->ID, true );
		} else {
			$this->carryBody( (string) $post->post_content, (string) $post->post_type, null, $first, (int) $post->ID, true );
		}
		$this->paid( (int) $post->ID );
	}

	/**
	 * For a post the pass SKIPPED, on a site that has settled since: the stamp. Null otherwise. Its
	 * past is carried (sinceFor() answers null), as drafts.
	 */
	public function skippedSince( int $post_id ): ?string {
		return $this->owes( $post_id ) ? $this->since() : null;
	}

	/** What a save of this post carries against: null (the whole past) before the stamp and for a skipped post; the stamp after it. */
	public function sinceFor( int $post_id ): ?string {
		return $this->owes( $post_id ) ? null : $this->since();
	}

	/** Has the past been carried on this site? */
	public static function settled(): bool {
		return self::isStamp( get_option( Persisted::SEAM_CARRIED, null ) );
	}

	/**
	 * A pass completed: the past is carried as of NOW, by the database's clock — except the posts
	 * the pass SKIPPED (Recollector::skipped()), written into the stamp as this carry's own debt
	 * (`owed`). Called by the pass's end (Core\Plugin).
	 */
	public function settle(): void {
		$now = TranslationRows::databaseNow();
		if ( '' === $now ) {
			return; // no clock, no stamp: an unstamped site carries the past again, the safe way to be wrong
		}
		$was = get_option( Persisted::SEAM_CARRIED, null );
		update_option(
			Persisted::SEAM_CARRIED,
			array(
				'v'     => self::VERSION,
				'at'    => $now,
				// PHP's clock too, the one core writes a post's trash time in (onUntrash()).
				't'     => time(),
				'owed'  => array_values( array_map( 'intval', array_keys( Recollector::skipped() ) ) ),
				'locks' => true, // the locks of the past carried too (locksOwed())
				// When the past was first carried: a restored post's later hand counts from it (onUntrash()).
				'first' => self::isStamp( $was ) ? (string) ( $was['first'] ?? $was['at'] ) : $now,
			),
			false
		);
	}

	/**
	 * Carry a body's seam translations onto its own rows.
	 *
	 * @param string|null $since   null carries the past; a stamp carries only a seam translation written at or after it
	 * @param string|null $skipped the stamp a skipped post's past is carried under (skippedSince()), a restored one's the first: drafts
	 * @param int         $post_id the post whose body it is: once the site has settled, what was offered to it is spent (OFFERED_META)
	 * @param bool        $restored back from the trash (onUntrash()): its past locks as ParagraphCarry's restore locks, drafts or not
	 * @return int translations written
	 */
	public function carryBody( string $content, string $post_type = '', ?string $since = null, ?string $skipped = null, int $post_id = 0, bool $restored = false ): int {
		if ( '' === $content || BlockFormats::isEtchDocument( $content ) ) {
			return 0;
		}
		return $this->carryUnits( $this->extractor->collectBody( $content, $post_type ), $since, $skipped, $post_id, $restored );
	}

	/**
	 * Carry M→V seam translations onto pre-extracted $units (shared by plain bodies and Elementor).
	 *
	 * @param array<string,array{skeleton:string}> $units
	 */
	public function carryUnits( array $units, ?string $since = null, ?string $skipped = null, int $post_id = 0, bool $restored = false ): int {
		if ( array() === $units ) {
			return 0;
		}
		$printed = array();
		$asked   = array();
		$this->inTheSitesLanguage(
			function () use ( $units, &$printed, &$asked ): void {
				foreach ( $units as $hash => $unit ) {
					$seen = $this->printed( (string) $unit['skeleton'], (string) $hash );
					if ( null === $seen ) {
						continue;
					}
					$printed[ (string) $hash ] = $seen;
					$asked[]                   = (string) $hash;
					array_push( $asked, ...$seen['keys'] );
				}
			}
		);
		if ( array() === $printed ) {
			return 0;
		}
		$rows    = $this->tm->rows()->translationRowsForHashes( $asked );
		$locked  = array_fill_keys( $this->tm->sources()->lockedAmong( $asked, '' ), true );
		$lock    = array();
		$written = 0;
		// Once the site has settled, what the seam wrote is evidence ONCE per post: the post
		// remembers up to when it was offered (read only when something passes the stamp).
		$remembers = $post_id > 0 && ( null !== $since || null !== $skipped );
		$offered   = false;
		$mark      = null;
		foreach ( $printed as $hash => $seen ) {
			$hash = (string) $hash;
			$own  = $rows[ $hash ] ?? array();
			if ( array() !== array_intersect_key( $locked, array_flip( $seen['keys'] ) ) ) {
				$copies = array_map( fn( array $row ): ?string => $this->asStored( $row['text'], $seen ), self::served( $seen['keys'], $rows ) );
				if ( ! self::byAPersonAfter( $own, $since ?? $skipped, $copies ) ) {
					$lock[] = $hash; // «serve the original» (class docblock): nothing of it is copied
				}
				continue;
			}
			foreach ( self::served( $seen['keys'], $rows ) as $lang => $row ) {
				if ( null !== $since && $row['updatedAt'] < $since ) {
					continue; // carried by the pass, or removed since: old seam work is not evidence
				}
				if ( $remembers ) {
					if ( null === $mark ) {
						$raw_mark = get_post_meta( $post_id, self::OFFERED_META, true );
						$mark     = is_scalar( $raw_mark ) ? (string) $raw_mark : '';
					}
					if ( '' !== $mark && $row['updatedAt'] <= $mark ) {
						continue; // offered to this post already (its own second included): spent
					}
					$offered = true;
				}
				if ( isset( $own[ $lang ] ) ) {
					continue; // never over a later hand
				}
				$text = $this->asStored( $row['text'], $seen );
				if ( null === $text ) {
					continue;
				}
				$review = null !== $skipped ? TranslationMemory::REVIEW_DRAFT : $row['review'];
				// Still absent when written, not only when checked.
				if ( $this->tm->writer()->setTranslation( $hash, (string) $lang, $text, $row['origin'], $review, $row['ai_model'], null, TranslationMemory::WRITE_IF_ABSENT ) ) {
					++$written;
					if ( $row['locked'] ) {
						$this->tm->writer()->setTranslationLocked( $hash, (string) $lang, true );
					}
				}
			}
		}
		if ( array() !== $lock && ( ( null === $since && ( null === $skipped || $restored ) ) || self::locksOwed() ) ) {
			$this->tm->sources()->setLocked( $lock, true ); // ParagraphCarry's rule: the lock belongs to the past
		}
		if ( $offered ) {
			$now = TranslationRows::databaseNow();
			if ( '' !== $now ) {
				update_post_meta( $post_id, self::OFFERED_META, $now );
			}
		}
		return $written;
	}

	/**
	 * Run $compute with wptexturize() curling in the site's language, as the source page did (a profile language
	 * curls other quotes). Otherwise free.
	 */
	private function inTheSitesLanguage( \Closure $compute ): void {
		if ( ! function_exists( 'determine_locale' ) || ! function_exists( 'switch_to_locale' ) || ! function_exists( 'wptexturize' ) ) {
			$compute();
			return;
		}
		$site = (string) get_locale();
		if ( '' === $site || determine_locale() === $site ) {
			$compute();
			return;
		}
		LanguageSwitch::suspendFollow();
		$switched = switch_to_locale( $site );
		LanguageSwitch::resumeFollow();
		if ( ! $switched ) {
			$compute();
			return;
		}
		wptexturize( 'x', true );
		try {
			$compute();
		} finally {
			LanguageSwitch::suspendFollow();
			restore_previous_locale();
			LanguageSwitch::resumeFollow();
			wptexturize( 'x', true );
		}
	}

	/**
	 * The keys the seam gave this unit's printed text, in its order (M, twin, second twin), with the tags that put
	 * an M translation back into the stored bytes. Null when printed as one key with V, or not answerable.
	 *
	 * @return array{verbatim:string,keys:list<string>,tags:array<int,string>,before:string,after:string}|null
	 */
	private function printed( string $verbatim, string $hash ): ?array {
		if ( 1 === preg_match( Hasher::TOKEN_RE, $verbatim ) ) {
			return null; // an expression or a shortcode: the page printed what it resolved to
		}
		$stored = self::OPEN . $verbatim . '</p>';
		$prints = self::prints( $stored );
		if ( array( $stored ) === $prints && ! str_contains( $verbatim, '<' ) && ! str_contains( $verbatim, '&' ) ) {
			return null; // printed as stored: M is V
		}
		$seen = null;
		$keys = array();
		foreach ( $prints as $html ) {
			$cut = $this->cut( $html );
			if ( null === $cut ) {
				continue;
			}
			if ( null === $seen ) {
				$seen = $cut;
			} elseif ( array( $cut['tags'], $cut['before'], $cut['after'] ) !== array( $seen['tags'], $seen['before'], $seen['after'] ) ) {
				continue; // not the same tags around the same words: not the post's bytes either
			}
			foreach ( $cut['keys'] as $key ) {
				if ( $hash !== $key && ! in_array( $key, $keys, true ) ) {
					$keys[] = $key;
				}
			}
		}
		if ( null === $seen || array() === $keys ) {
			return null;
		}
		return array(
			'verbatim' => $verbatim,
			'keys'     => $keys,
			'tags'     => $seen['tags'],
			'before'   => $seen['before'],
			'after'    => $seen['after'],
		);
	}

	/**
	 * $stored (a unit inside its `<p>`) as pages print a plain body, the block template's first:
	 * wptexturize() then convert_smilies(); then `the_content`, which differs only by capital_P_dangit()
	 * (asked on the `<p>` form, as on the page). Each filter only where WordPress has it.
	 *
	 * @return list<string>
	 */
	private static function prints( string $stored ): array {
		$template = function_exists( 'wptexturize' ) ? (string) wptexturize( $stored ) : $stored;
		$prints   = array( $template );
		if ( function_exists( 'capital_P_dangit' ) ) {
			$dangit = (string) capital_P_dangit( $template );
			if ( $dangit !== $template ) {
				$prints[] = $dangit;
			}
		}
		return function_exists( 'convert_smilies' ) ? array_map( static fn( string $print ): string => (string) convert_smilies( $print ), $prints ) : $prints;
	}

	/**
	 * The seam's cut of one print: its M and M's two twins, the tags M numbered and the tags its
	 * span left outside — or null when the page cut it in pieces, its span leaves the paragraph,
	 * or its M holds a placeholder of the Hasher's own.
	 *
	 * @return array{keys:list<string>,tags:array<int,string>,before:string,after:string}|null
	 */
	private function cut( string $html ): ?array {
		$text = array_values( array_filter( $this->segmenter()->segments( $html ), static fn( array $s ): bool => 'text' === $s['kind'] ) );
		if ( 1 !== count( $text ) ) {
			return null; // cut in pieces on the page: no one key holds the paragraph
		}
		$open  = strlen( self::OPEN );
		$close = strlen( $html ) - strlen( '</p>' );
		$start = is_numeric( $text[0]['m_start'] ?? null ) ? (int) $text[0]['m_start'] : 0;
		$end   = $start + ( is_numeric( $text[0]['m_len'] ?? null ) ? (int) $text[0]['m_len'] : 0 );
		if ( $start < $open || $end > $close ) {
			return null;
		}
		$marks = $this->identity()->marks( substr( $html, $start, $end - $start ) );
		if ( null === $marks || count( $marks['placeholders'] ) !== $marks['tags'] ) {
			return null; // a placeholder of the Hasher's own in the printed text: not the post's bytes
		}
		$keys = array();
		foreach ( array( $marks['hash'], $this->identity()->twin( $marks['skeleton'] ), $this->identity()->dashTwin( $marks['skeleton'] ) ) as $key ) {
			if ( is_string( $key ) && '' !== $key ) {
				$keys[] = $key;
			}
		}
		return array(
			'keys'   => $keys,
			'tags'   => $marks['placeholders'],
			'before' => substr( $html, $open, $start - $open ),
			'after'  => substr( $html, $end, $close - $end ),
		);
	}

	/**
	 * Per language, the translation the seam would have served: the first key, in its order, with
	 * an approved (or auto) text.
	 *
	 * @param list<string>                                                                                                                         $keys
	 * @param array<string,array<string,array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updatedAt:string}>> $rows
	 * @return array<string,array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updatedAt:string}>
	 */
	private static function served( array $keys, array $rows ): array {
		$out = array();
		foreach ( $keys as $key ) {
			foreach ( $rows[ $key ] ?? array() as $lang => $row ) {
				if ( ! isset( $out[ $lang ] ) && TranslationMemory::isApprovedState( $row['review'] ) && '' !== trim( $row['text'] ) ) {
					$out[ $lang ] = $row;
				}
			}
		}
		return $out;
	}

	/**
	 * An M translation in the stored bytes: each ⟦n⟧ back to its tag, the words between them as
	 * HTML (`&`, `<`, `>` escaped, an entity already written kept), between the tags M left
	 * outside — or null, when it is not one the post can hold (class docblock, WHAT IT WILL NOT COPY).
	 *
	 * @param array{verbatim:string,keys:list<string>,tags:array<int,string>,before:string,after:string} $seen
	 */
	private function asStored( string $translation, array $seen ): ?string {
		if ( InlineHtml::hasTags( $translation ) ) {
			return null; // M's tags are tokens: a tag in the text was never the page's
		}
		$parts = preg_split( Hasher::TOKEN_RE, $translation, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			return null;
		}
		$out = '';
		foreach ( $parts as $i => $part ) {
			if ( 1 === $i % 2 ) {
				if ( ! isset( $seen['tags'][ (int) $part ] ) ) {
					return null; // a token M did not hand out
				}
				$out .= $seen['tags'][ (int) $part ];
				continue;
			}
			$out .= htmlspecialchars( $part, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8', false );
		}
		$text = $seen['before'] . $out . $seen['after'];
		// The save's guards against the stored paragraph AS THE SEAM SAW IT (never the hash's
		// skeleton, whose ⟦n⟧ are not M's): the post's own tags, each once, no `{…}` or `[…]`,
		// encoded or not, it does not already hold, and its host and template variables.
		return null === TranslationWrite::guardText( TranslationWrite::verdicts( $seen['verbatim'], $text ) ) ? $text : null;
	}

	/** A body this carry walks: the Collector's own gates, and no Etch document (class docblock, WHERE). */
	private static function carries( \WP_Post $post ): bool {
		$content = (string) $post->post_content;
		if ( '' === $content || 'trash' === $post->post_status || 'auto-draft' === $post->post_status || BlockFormats::isEtchDocument( $content ) ) {
			return false;
		}
		if ( wp_is_post_revision( (int) $post->ID ) || wp_is_post_autosave( (int) $post->ID ) ) {
			return false;
		}
		return ! BricksDocuments::rendersInsteadOfBlocks( (int) $post->ID )
			&& ! ( defined( 'ELEMENTOR_VERSION' ) && \ZeroLingua\Elementor\Documents::rendersInsteadOfBlocks( (int) $post->ID ) )
			&& ! AdminLabels::bodyIsConfiguration( $post );
	}

	/** Elementor document eligible for 0.14 (HtmlSeam M) → 0.15 (ElementorTranslator V) carry. */
	private static function carriesElementor( \WP_Post $post ): bool {
		if ( ! defined( 'ELEMENTOR_VERSION' ) || 'trash' === $post->post_status || 'auto-draft' === $post->post_status ) {
			return false;
		}
		if ( wp_is_post_revision( (int) $post->ID ) || wp_is_post_autosave( (int) $post->ID ) ) {
			return false;
		}
		return \ZeroLingua\Elementor\Documents::active() && \ZeroLingua\Elementor\Documents::rendersInsteadOfBlocks( (int) $post->ID );
	}

	/**
	 * A SAVE A VISITOR'S REQUEST MADE IS NOT CARRIED: WooCommerce saves a product on every stock change of a
	 * checkout, and nothing of a visit may write here. A person who can edit the post, WP-cron and WP-CLI.
	 */
	private static function byAnEditor( \WP_Post $post ): bool {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return true;
		}
		return post_type_exists( (string) $post->post_type ) && current_user_can( 'edit_post', (int) $post->ID );
	}

	/**
	 * The stamp — null while the past is owed. A claim a pass already collected with no stamp of
	 * this carry's (a prerelease bench) is settled now.
	 *
	 * @return array{v:int,at:string,t?:int,owed?:array<int,int>,locks?:bool,first?:string}|null
	 */
	private function stamp(): ?array {
		$stamp = get_option( Persisted::SEAM_CARRIED, null );
		if ( self::isStamp( $stamp ) ) {
			return $stamp;
		}
		if ( self::passOwed() ) {
			return null; // a pass is owed: it carries the past, and settles at its end
		}
		$this->settle();
		$stamp = get_option( Persisted::SEAM_CARRIED, null );
		return self::isStamp( $stamp ) ? $stamp : null;
	}

	/** WHEN the past was settled, in the database's clock — null while it is owed. */
	private function since(): ?string {
		$stamp = $this->stamp();
		return null === $stamp ? null : (string) $stamp['at'];
	}

	/** Is this post's past still owed — skipped by the pass that settled, and not carried since? */
	private function owes( int $post_id ): bool {
		$stamp = $this->stamp();
		return null !== $stamp && in_array( $post_id, array_map( 'intval', (array) ( $stamp['owed'] ?? array() ) ), true );
	}

	/** This post's past has been carried: struck off the debt, from now on evidence only. */
	private function paid( int $post_id ): void {
		$stamp = get_option( Persisted::SEAM_CARRIED, null );
		if ( ! self::isStamp( $stamp ) ) {
			return;
		}
		$owed = array_map( 'intval', (array) ( $stamp['owed'] ?? array() ) );
		if ( ! in_array( $post_id, $owed, true ) ) {
			return;
		}
		$stamp['owed'] = array_values( array_diff( $owed, array( $post_id ) ) );
		update_option( Persisted::SEAM_CARRIED, $stamp, false );
	}

	/**
	 * Did a person write or approve one of the post row's translations strictly after the stamp?
	 *
	 * @param array<string,array{text:string,origin:string,review:string,updatedAt:string}> $own
	 * @param array<string,?string>                                                           $copies
	 */
	private static function byAPersonAfter( array $own, ?string $stamp, array $copies ): bool {
		foreach ( $own as $lang => $row ) {
			if ( null !== $stamp && $row['updatedAt'] > $stamp && TranslationMemory::isTranslatedText( $row['text'] ) && ( $copies[ $lang ] ?? null ) !== $row['text'] && ( TranslationMemory::ORIGIN_AI !== $row['origin'] || TranslationMemory::REVIEW_APPROVED === $row['review'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** A stamp written before the locks were carried (no `locks`, class docblock), and a pass to carry them. */
	private static function locksOwed(): bool {
		$stamp = get_option( Persisted::SEAM_CARRIED, null );
		return self::isStamp( $stamp ) && empty( $stamp['locks'] ) && self::passOwed();
	}

	/** Is a pass owed — the claim's shape not stamped yet (Core\Recollector)? */
	private static function passOwed(): bool {
		return get_option( Recollector::SHAPE_OPTION, null ) !== Recollector::shape();
	}

	/**
	 * @param mixed $stamp
	 * @phpstan-assert-if-true array{v:int,at:string,t?:int,owed?:array<int,int>,locks?:bool,first?:string} $stamp
	 */
	private static function isStamp( $stamp ): bool {
		return is_array( $stamp ) && self::VERSION === (int) ( $stamp['v'] ?? 0 ) && is_string( $stamp['at'] ?? null ) && '' !== $stamp['at'];
	}

	private function identity(): Identity {
		return $this->identity ??= new Identity( $this->extractor, $this->hasher );
	}

	private function segmenter(): Segmenter {
		return $this->segmenter ??= new Segmenter();
	}
}
