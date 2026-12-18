<?php
/**
 * Import / export the translation memory: JSON (full dump), XLIFF and CSV (per language).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\IO;

use ZeroLingua\AI\Glossary;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\InternalLinks;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\Rekey;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\TermRoutes;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\IdentityRekey;
use ZeroLingua\Translate\InlineHtml;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Translate\TranslationWrite;

final class TranslationIo {

	/**
	 * What separates a hash from a slot in an XLIFF id and a CSV context cell.
	 * `#` because it is not in a hash's alphabet and not in a slot path's, so the
	 * split can never be ambiguous.
	 */
	private const XLIFF_SLOT_SEP = '#';

	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly Registry $registry,
		private readonly Glossary $glossary
	) {}

	private const IMPORT_BATCH = 500;

	/** Lazy: asked once per unit whose file carries its source (currentKey). */
	private ?IdentityRekey $rekey = null;

	/** Lazy: built for the first unit whose link the file wrote at the language's address. */
	private ?InternalLinks $links = null;

	/**
	 * The key a file's unit has today: a unit under its old attribute-carrying key
	 * (outside Translate\IdentityRekey) lands under the identity key only when its source
	 * PROVES the old key; anything else keeps its id.
	 */
	private function currentKey( string $hash, string $source ): string {
		if ( '' === $source ) {
			return $hash;
		}
		$this->rekey ??= new IdentityRekey( $this->tm, new StringMembership(), new Hasher() );
		return $this->rekey->newKey( $hash, $source ) ?? $hash;
	}

	private static function matchesSource( string $hash, string $source ): bool {
		$hasher = new Hasher();
		return $hasher->hash( $source ) === $hash || ( trim( $source ) !== $source && $hasher->hash( trim( $source ) ) === $hash );
	}

	/**
	 * Would the write guards refuse this text, against the STORED (or verified file) source?
	 * Without a known source, still refuse stray/unsafe markup and entity-hidden placeholders.
	 * `$subset` is for the JSON restore only; XLIFF/CSV stay strict.
	 */
	private function refusedByWriteGuards( string $hash, string $text, ?string $source, bool $subset, string $file_source ): bool {
		if ( null === $source && '' !== $file_source && self::matchesSource( $hash, $file_source ) ) {
			$source = $file_source;
		}
		if ( null === $source ) {
			return InlineHtml::hasStrayMarkup( $text ) || ! TranslationWrite::markupKept( $text ) || ! InlineHtml::decodedPlaceholderParity( '', $text );
		}
		return null !== TranslationWrite::guardText( TranslationWrite::verdicts( $source, $text, $subset ) );
	}

	/**
	 * A translation clamped to its own source, dressed in the tags of the source STORED under
	 * the same key, before the guards run — only when the file proves it: one identity with the
	 * stored source and tags that survive against its own (as InlineHtml::withSourceTags does
	 * at serving). A translation that repoints a link is not dressed and meets the guards.
	 */
	private function dressed( ?string $stored, string $text, string $file_source, bool $subset, string $lang ): string {
		$text = $this->sourceHrefs( $stored, $text, $lang );
		if ( '' === $file_source || ! InlineHtml::hasTags( $file_source ) ) {
			return $text;
		}
		if ( null === $stored || $stored === $file_source || ! Hasher::sameIdentity( $stored, $file_source ) ) {
			return $text;
		}
		if ( ! InlineHtml::structureSurvives( $file_source, $text, $subset ) ) {
			return $text;
		}
		// THE ORDER IS READ AGAINST THE UNIT'S OWN SOURCE (PLAN-DEUDA D60): the file's translation was
		// clamped to it, so its tags are that source's byte for byte and markOrder() says
		// exactly which is which. The write then recomputes the order against the stored
		// source (TranslationMemory::setTranslation): a file carries no order column.
		return InlineHtml::withSourceTags( $stored, $text, InlineHtml::parseOrder( InlineHtml::markOrder( $file_source, $text ) ) ) ?? $text;
	}

	/**
	 * A link the file wrote at the language's own address (`/ca/taller/` for the source's `/taller/`)
	 * is the source's link: served, it is localized anyway (Routing\InternalLinks, L18321, L26433). Put back
	 * to the source's href so the guards read the same structure; any other address still meets them.
	 */
	private function sourceHrefs( ?string $source, string $text, string $lang ): string {
		$row    = $this->registry->get( $lang );
		if ( null === $source || null === $row || ! str_contains( $text, 'href' ) || ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return $text;
		}
		$hrefs = static function ( string $html ): array {
			$out = array();
			$p   = new \WP_HTML_Tag_Processor( $html );
			while ( $p->next_tag( array( 'tag_name' => 'a' ) ) ) {
				$href = $p->get_attribute( 'href' );
				if ( is_string( $href ) && '' !== trim( $href ) ) {
					$out[ $href ] = true;
				}
			}
			return $out;
		};
		$own = $hrefs( $source );
		if ( array() === $own || array() === array_diff_key( $hrefs( $text ), $own ) ) {
			return $text;
		}
		if ( null === $this->links ) {
			$routes      = new Routes();
			$term_routes = new TermRoutes();
			$bases       = new UrlBases();
			$this->links = new InternalLinks( $this->registry, $routes, $term_routes, new LocalizedUrl( $this->registry, $routes, $term_routes, $bases ), $bases );
		}
		$back = array();
		foreach ( $this->links->localizeAll( array_map( 'strval', array_keys( $own ) ), $row ) as $href => $localized ) {
			$back[ (string) InternalLinks::pageKey( $localized ) ] = (string) $href;
		}
		$p       = new \WP_HTML_Tag_Processor( $text );
		$changed = false;
		while ( $p->next_tag( array( 'tag_name' => 'a' ) ) ) {
			$href = $p->get_attribute( 'href' );
			$key  = is_string( $href ) && ! isset( $own[ $href ] ) ? InternalLinks::pageKey( $href ) : null;
			if ( null !== $key && isset( $back[ $key ] ) ) {
				$p->set_attribute( 'href', $back[ $key ] );
				$changed = true;
			}
		}
		return $changed ? $p->get_updated_html() : $text;
	}

	/**
	 * Two units of one file naming one row, folded by Rekey::collide()'s policy: the same translation keeps the
	 * higher review state; different ones keep the survivor as a DRAFT.
	 *
	 * @param list<array<string,mixed>> $units in file order; `key` names the row a unit writes (language, slot, hash)
	 * @return list<array<string,mixed>> one unit per key, in the order its key first appeared
	 */
	private static function foldCollisions( array $units, int &$collided ): array {
		$by       = array();
		$disagree = array();
		foreach ( $units as $unit ) {
			$unit += array( 'updated_at' => '' );
			$key   = is_scalar( $unit['key'] ?? null ) ? (string) $unit['key'] : '';
			if ( ! isset( $by[ $key ] ) ) {
				$by[ $key ] = $unit;
				continue;
			}
			++$collided;
			$fold           = Rekey::collide( $by[ $key ], $unit );
			$keep           = $fold['keep'];
			$disagree[ $key ] = ! empty( $disagree[ $key ] ) || ! $fold['agree'];
			$keep['review'] = $disagree[ $key ] ? TranslationMemory::REVIEW_DRAFT : $fold['review'];
			$keep['locked'] = $fold['locked'];
			$by[ $key ]     = $keep;
		}
		return array_values( $by );
	}

	public function exportJson(): string {
		$strings = array();
		$flags   = array();
		foreach ( $this->tm->sources()->allStrings() as $row ) {
			$hash             = (string) $row['hash'];
			$strings[ $hash ] = $row['source_text'];
			// Only what differs from the defaults, so the file stays readable and a
			// hand-edited one keeps working: absent means global 0, producers 0,
			// unlocked — exactly what a v2 file already means.
			$flag = array();
			if ( ! empty( $row['is_global'] ) ) {
				$flag['g'] = 1;
			}
			if ( ! empty( $row['producers'] ) ) {
				$flag['p'] = (int) $row['producers'];
			}
			if ( ! empty( $row['locked'] ) ) {
				$flag['l'] = 1;
			}
			if ( array() !== $flag ) {
				$flags[ $hash ] = $flag;
			}
		}
		return (string) wp_json_encode(
			array(
				'version'      => 5,
				'strings'      => $strings,
				'translations' => $this->tm->rows()->allTranslationsByLang(),
				// v2: per-row origin/review so a dump → re-import round-trip restores
				// state faithfully instead of downgrading approved rows to draft.
				'meta'         => $this->tm->rows()->allTranslationMetaByLang(),
				// v3: the three facts about a SOURCE that live nowhere but our own
				// table — is_global, producers, locked. Without them a clean-install
				// round trip births every row is_global = 0 (a TOMBSTONE the pool hides
				// and Authz refuses) and unlocks every lock. A parallel map rather than
				// a richer `strings` shape, so a v2 reader still reads a v3 file.
				'flags'        => $flags,
				// v4: slot overrides `lang => hash => slot => {t,o,r}`, in their own key:
				// inside `translations` (`hash => string`) older readers would write «Array».
				// An unknown key is ignored; a v3 reader just loses the slots.
				'slots'        => $this->tm->rows()->allSlotTranslationsByLang(),
				// v5: the glossary (one option row), so the export → clean install →
				// import path keeps the terms the AI must keep verbatim and the
				// renderings a human typed. Raw text, exactly as stored; a v4 reader
				// ignores the key.
				'glossary'     => $this->glossary->raw(),
				// The per-language AI briefs: `code => {formality, tone}`, only for the
				// languages that carry one. They live on the registry row, which the
				// file does not carry (a clean install adds its languages by hand first
				// — importJson only accepts codes the registry knows). NO version bump:
				// no reader keys on the number, and a v5 reader ignores the key.
				'languages'    => $this->languageBriefs(),
				// Paragraph link destinations (LINK_PREFIX) `lang => hash => mark => {url,
				// review}`: rows countsByLang() counts, and chosen URLs a restore must keep.
				// No version bump: an unknown key is ignored by every reader.
				'links'        => $this->tm->gates()->allLinkVersionsByLang(),
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}

	/**
	 * The registry rows that carry a brief, projected to the two fields the file carries — never the whole row
	 * (prefix, live, order are this site's, not the next one's).
	 *
	 * @return array<string,array{formality?:string,tone?:string}>
	 */
	private function languageBriefs(): array {
		$out = array();
		foreach ( $this->registry->all() as $lang ) {
			$brief = array();
			if ( '' !== Registry::formalityOf( $lang ) ) {
				$brief['formality'] = Registry::formalityOf( $lang );
			}
			if ( '' !== Registry::toneOf( $lang ) ) {
				$brief['tone'] = Registry::toneOf( $lang );
			}
			if ( array() !== $brief ) {
				$code         = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
				$out[ $code ] = $brief;
			}
		}
		return $out;
	}

	/**
	 * @return array{imported:int,refused?:int,locked?:int,collided?:int,glossary?:int,briefs?:int,error:string}
	 */
	public function importJson( string $content ): array {
		$data = json_decode( $content, true );
		if ( ! is_array( $data ) ) {
			return array( 'imported' => 0, 'error' => __( 'Invalid JSON.', 'zero-lingua' ) );
		}
		$flags   = (array) ( $data['flags'] ?? array() );
		$locked  = array();
		$refused = 0;
		$invalid = array();
		$keys    = array(); // the file's key => the key it has today (currentKey)
		foreach ( (array) ( $data['strings'] ?? array() ) as $hash => $source ) {
			if ( ! $this->validHash( (string) $hash ) || ! is_string( $source ) ) {
				$invalid[ $hash ] = true;
				continue;
			}
			$file_hash = (string) $hash;
			$hash      = $this->currentKey( $file_hash, $source );
			if ( ! self::matchesSource( $hash, $source ) ) {
				$invalid[ $file_hash ] = true;
				++$refused;
				continue;
			}
			$keys[ $file_hash ] = $hash;
			$flag = (array) ( $flags[ (string) $file_hash ] ?? array() );
			// IMPORT is OR-ed onto whatever provenance the file carried rather than
			// replacing it: the bit makes a row un-sweepable (never delete what we
			// cannot account for). A v2 file carries no flags: not global, IMPORT only.
			$this->tm->sources()->upsertSource( (string) $hash, $source, ! empty( $flag['g'] ), Producer::IMPORT | (int) ( $flag['p'] ?? 0 ) );
			if ( ! empty( $flag['l'] ) ) {
				$locked[] = (string) $hash;
			}
		}
		if ( array() !== $locked ) {
			$this->tm->sources()->setLocked( $locked, true );
		}
		$count    = 0;
		$kept     = 0;
		$collided = 0;
		$meta     = (array) ( $data['meta'] ?? array() );
		$origins  = array( TranslationMemory::ORIGIN_HUMAN, TranslationMemory::ORIGIN_AI, TranslationMemory::ORIGIN_IMPORT );
		foreach ( (array) ( $data['translations'] ?? array() ) as $lang => $map ) {
			$lang = sanitize_key( (string) $lang );
			// The lang here comes from file content, not a registry-validated request
			// param — reject unknown/bogus codes so an import can't seed TM rows under
			// a non-language. A known-but-disabled language is allowed (its rows simply
			// don't serve until it is re-enabled — no data loss on re-import).
			if ( ! $this->registry->isKnown( $lang ) ) {
				continue;
			}
			$units = array();
			foreach ( (array) $map as $file_hash => $text ) {
				if ( isset( $invalid[ $file_hash ] ) || ! $this->validHash( (string) $file_hash ) || ! is_string( $text ) || '' === $text ) {
					continue;
				}
				// A v2 dump carries origin/review per row; without them (v1 / foreign
				// files) the row is unvetted → draft, per the review-before-publish rule.
				$m       = (array) ( $meta[ $lang ][ (string) $file_hash ] ?? array() );
				$units[] = array(
					'key'    => $keys[ (string) $file_hash ] ?? (string) $file_hash,
					'hash'   => $keys[ (string) $file_hash ] ?? (string) $file_hash,
					'slot'   => '',
					'text'   => $text,
					'source' => (string) ( $data['strings'][ (string) $file_hash ] ?? '' ),
					'origin' => in_array( $m['origin'] ?? '', $origins, true ) ? (string) $m['origin'] : TranslationMemory::ORIGIN_IMPORT,
					'review' => TranslationMemory::REVIEW_APPROVED === ( $m['review'] ?? '' ) ? TranslationMemory::REVIEW_APPROVED : TranslationMemory::REVIEW_DRAFT,
					'locked' => empty( $m['locked'] ) ? 0 : 1,
					// WHICH MACHINE, when the file says and the origin is one: the engine's
					// model or the agent's MODEL_MCP label. A row whose origin the file does
					// not vouch for lands as `import`, and an imported row has no model.
					// Cut to the column's own width (varchar(60)), so a file that invents a
					// long value cannot make the write warn.
					'model'  => ( isset( $m['model'] ) && is_string( $m['model'] ) && TranslationMemory::ORIGIN_AI === ( $m['origin'] ?? '' ) ) ? substr( (string) $m['model'], 0, 60 ) : null,
				);
			}
			$this->landUnits( $units, $lang, $count, $refused, $kept, $collided, true );
		}
		foreach ( (array) ( $data['slots'] ?? array() ) as $lang => $by_hash ) {
			$lang = sanitize_key( (string) $lang );
			if ( ! $this->registry->isKnown( $lang ) ) {
				continue;
			}
			$units = array();
			foreach ( (array) $by_hash as $file_hash => $by_slot ) {
				if ( isset( $invalid[ $file_hash ] ) || ! $this->validHash( (string) $file_hash ) ) {
					continue;
				}
				$hash = $keys[ (string) $file_hash ] ?? (string) $file_hash;
				foreach ( (array) $by_slot as $slot => $row ) {
					$slot = $this->slotName( (string) $slot );
					$text = is_array( $row ) ? (string) ( $row['text'] ?? '' ) : (string) $row;
					if ( '' === $slot || '' === trim( $text ) ) {
						continue;
					}
					$units[] = array(
						'key'    => $hash . "\0" . $slot,
						'hash'   => $hash,
						'slot'   => $slot,
						'text'   => $text,
						'source' => (string) ( $data['strings'][ (string) $file_hash ] ?? '' ),
						'origin' => in_array( is_array( $row ) ? ( $row['origin'] ?? '' ) : '', $origins, true ) ? (string) $row['origin'] : TranslationMemory::ORIGIN_IMPORT,
						'review' => ( is_array( $row ) && TranslationMemory::REVIEW_APPROVED === ( $row['review'] ?? '' ) ) ? TranslationMemory::REVIEW_APPROVED : TranslationMemory::REVIEW_DRAFT,
						'locked' => ( is_array( $row ) && ! empty( $row['locked'] ) ) ? 1 : 0,
					);
				}
			}
			$this->landUnits( $units, $lang, $count, $refused, $kept, $collided, true );
		}
		// …and the paragraph links' destinations (`links`), by the rules of the rows above
		// and the guards of the route that writes them (PanelSaveRoutes::linkVersion): a known
		// language, a hash the file carries (moved to the key it has today), a mark that IS
		// a link of the stored source, a value this plugin would serve
		// (Resolver::isServableLinkVersion), and live only when the file says approved.
		$count += $this->importLinks( (array) ( $data['links'] ?? array() ), $keys, $refused );
		// v5: the glossary, folded in as a UNION — Glossary::merge() adds what the
		// file has and the site lacks, and where both carry a pair the STORED one
		// wins. A file is a suggestion; the live glossary is the truth; re-importing
		// your own export is a no-op. A v4 file has no key and changes nothing.
		$glossary = 0;
		if ( isset( $data['glossary'] ) && is_string( $data['glossary'] ) ) {
			$glossary = $this->glossary->merge( $data['glossary'] );
		}
		return array( 'imported' => $count, 'refused' => $refused, 'locked' => $kept, 'collided' => $collided, 'glossary' => $glossary, 'briefs' => $this->importLanguageBriefs( $data ), 'error' => '' );
	}

	/**
	 * The `links` key of a JSON file into the store. Answers how many rows landed (an identical one counts as
	 * landed and is left alone, review included); what the guards refuse is added to $refused.
	 *
	 * @param array<mixed>         $links the file's `links`
	 * @param array<string,string> $keys  the file's key => the key it has today
	 */
	private function importLinks( array $links, array $keys, int &$refused ): int {
		$count = 0;
		foreach ( $links as $lang => $by_hash ) {
			$lang = sanitize_key( (string) $lang );
			if ( ! $this->registry->isKnown( $lang ) || ! is_array( $by_hash ) ) {
				continue;
			}
			foreach ( array_chunk( $by_hash, self::IMPORT_BATCH, true ) as $batch ) {
				$hashes   = array_values( array_intersect_key( $keys, $batch ) );
				$existing = $this->tm->gates()->linkRowsFor( $hashes, $lang );
				$sources  = $this->tm->rows()->sourcesForHashes( $hashes );
				foreach ( $batch as $file_hash => $by_mark ) {
					if ( ! $this->validHash( (string) $file_hash ) || ! isset( $keys[ (string) $file_hash ] ) || ! is_array( $by_mark ) ) {
						continue;
					}
					$hash = $keys[ (string) $file_hash ];
					foreach ( $by_mark as $mark => $row ) {
						$mark   = (int) $mark;
						$url    = trim( (string) ( is_array( $row ) ? ( $row['url'] ?? '' ) : $row ) );
						$review = ( is_array( $row ) && TranslationMemory::REVIEW_APPROVED === ( $row['review'] ?? '' ) ) ? TranslationMemory::REVIEW_APPROVED : TranslationMemory::REVIEW_DRAFT;
						if ( $mark < 1 || null === InlineHtml::linkOfMark( (string) ( $sources[ $hash ] ?? '' ), $mark ) || ! Resolver::isServableLinkVersion( $url ) ) {
							++$refused;
							continue;
						}
						if ( ( $existing[ $hash ][ $mark ]['url'] ?? null ) === $url ) {
							++$count;
							continue;
						}
						if ( $this->tm->gates()->setLinkVersion( $hash, $lang, $mark, $url, $review, TranslationMemory::ORIGIN_IMPORT ) ) {
							++$count;
						}
					}
				}
			}
		}
		return $count;
	}

	/**
	 * The per-language briefs, folded in by the glossary's rule: field by field, what the site lacks is taken,
	 * what it has is kept (Registry::mergeBriefs).
	 *
	 * @param array<string,mixed> $data the decoded file
	 * @return int registry rows the file changed
	 */
	private function importLanguageBriefs( array $data ): int {
		if ( ! isset( $data['languages'] ) || ! is_array( $data['languages'] ) ) {
			return 0;
		}
		return $this->registry->mergeBriefs( $data['languages'] );
	}

	public function exportXliff( string $lang ): string {
		$raw_default = $this->registry->default()['code'] ?? 'en';
		$source      = is_scalar( $raw_default ) ? (string) $raw_default : 'en';
		$targets = $this->tm->rows()->allTranslationsByLang()[ $lang ] ?? array();

		$xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$xml .= '<xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2"><file original="zero-lingua" source-language="'
			. esc_attr( $source ) . '" target-language="' . esc_attr( $lang )
			. '" datatype="plaintext"><body>' . "\n";
		// A slot override is a SECOND translation of the same source, so it needs a
		// unit of its own: XLIFF ids are unique within a file. The default keeps the
		// bare hash and a slot row is `hash#slot`, with `resname` carrying the slot on its own so a
		// CAT tool shows the translator a name instead of a mangled id.
		$slots = $this->tm->rows()->allSlotTranslationsByLang()[ $lang ] ?? array();
		// A LOCKED TRANSLATION GOES OUT AS `translate="no"` — XLIFF 1.2's own attribute on
		// the unit, the one CAT tools honour by protecting the segment — because the
		// import leaves a locked row as it was (landFileUnit). Per ROW: the generic unit
		// wears its generic row's lock, a `hash#slot` unit its own slot's. A courtesy to
		// the tool only: coming back in, the lock is read from the row, never the file.
		$meta  = $this->tm->rows()->allTranslationMetaByLang()[ $lang ] ?? array();
		$rows  = $this->tm->sources()->allStrings();
		// A TOMBSTONE is not handed to an agency: a row no post owns and nobody
		// declared site-wide is a sentence the site no longer prints (e.g. the runs
		// of a composed Etch paragraph, beside the whole sentence that replaced them),
		// and exporting it hands out text twice. The JSON export keeps them: it is the
		// backup, not the handoff.
		$dead  = array_fill_keys( $this->tm->ownership()->tombstoneHashes( array_map( static fn( array $r ): string => (string) $r['hash'], $rows ) ), true );
		foreach ( $rows as $row ) {
			$hash = (string) $row['hash'];
			if ( isset( $dead[ $hash ] ) ) {
				continue;
			}
			$xml .= '<trans-unit id="' . esc_attr( $hash ) . '"' . ( empty( $meta[ $hash ]['locked'] ) ? '' : ' translate="no"' ) . '><source>'
				. $this->xml( (string) $row['source_text'] ) . '</source><target>'
				. $this->xml( (string) ( $targets[ $hash ] ?? '' ) ) . '</target></trans-unit>' . "\n";
			foreach ( (array) ( $slots[ $hash ] ?? array() ) as $slot => $srow ) {
				$xml .= '<trans-unit id="' . esc_attr( $hash . self::XLIFF_SLOT_SEP . $slot )
					. '" resname="' . esc_attr( (string) $slot ) . '"' . ( empty( $srow['locked'] ) ? '' : ' translate="no"' ) . '><source>'
					. $this->xml( (string) $row['source_text'] ) . '</source><target>'
					. $this->xml( (string) ( $srow['text'] ?? '' ) ) . '</target></trans-unit>' . "\n";
			}
		}
		$xml .= '</body></file></xliff>';
		return $xml;
	}

	/**
	 * The import does not skip tombstones: that shape also matches CODE strings, trashed posts and every row of a
	 * not-yet-collected clean install. A stray draft is harmless; refusing a translator's file is not.
	 *
	 * @return array{imported:int,refused:int,locked:int,collided?:int,error:string}
	 */
	public function importXliff( string $content ): array {
		if ( 1 === preg_match( '/<!(?:DOCTYPE|ENTITY)\b/i', $content ) ) {
			return array( 'imported' => 0, 'refused' => 0, 'locked' => 0, 'error' => __( 'Invalid XLIFF.', 'zero-lingua' ) );
		}
		$previous = libxml_use_internal_errors( true );
		// LIBXML_NONET makes the no-network intent explicit (resilient if a libxml
		// default ever changes). Do NOT add LIBXML_NOENT — it would re-enable entity
		// substitution and reintroduce the XXE that the absence of that flag prevents.
		$xml = simplexml_load_string( $content, 'SimpleXMLElement', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( false === $xml ) {
			return array( 'imported' => 0, 'refused' => 0, 'locked' => 0, 'error' => __( 'Invalid XLIFF.', 'zero-lingua' ) );
		}

		$count    = 0;
		$refused  = 0;
		$locked   = 0;
		$collided = 0;
		foreach ( $xml->file as $file ) {
			$lang = sanitize_key( (string) $file['target-language'] );
			// File-derived lang (not a registry-validated request param): reject
			// unknown/bogus codes. A known-but-disabled language is allowed (no data
			// loss on re-import; it just won't serve until re-enabled).
			if ( '' === $lang || ! $this->registry->isKnown( $lang ) ) {
				continue;
			}
			$units = array();
			foreach ( $file->body->{'trans-unit'} as $unit ) {
				// THE SLOT IS READ BEFORE THE ID IS SCRUBBED: the scrub keeps only
				// [a-f0-9], so a compound id scrubbed first becomes the BARE HASH and the
				// slot's text would silently overwrite the default translation. Split
				// first, sanitise each half after.
				$raw  = (string) $unit['id'];
				$slot = '';
				$cut  = strpos( $raw, self::XLIFF_SLOT_SEP );
				if ( false !== $cut ) {
					$slot = $this->slotName( substr( $raw, $cut + strlen( self::XLIFF_SLOT_SEP ) ) );
					$raw  = substr( $raw, 0, $cut );
				}
				$hash = (string) preg_replace( '/[^a-f0-9]/', '', $raw );
				$text = isset( $unit->target ) ? dom_import_simplexml( $unit->target )->textContent : '';
				if ( 32 !== strlen( $hash ) || '' === trim( $text ) ) {
					continue;
				}
				$source  = isset( $unit->source ) ? dom_import_simplexml( $unit->source )->textContent : '';
				$hash    = $this->currentKey( $hash, $source );
				$units[] = self::fileUnit( $hash, $slot, $text, $source );
			}
			$this->landUnits( $units, $lang, $count, $refused, $locked, $collided );
		}
		return array( 'imported' => $count, 'refused' => $refused, 'locked' => $locked, 'collided' => $collided, 'error' => '' );
	}

	/**
	 * One unit of an agency file (XLIFF or CSV): no origin, no review, no lock — a
	 * file from outside is unvetted, so every one lands as an imported DRAFT.
	 *
	 * @return array<string,mixed>
	 */
	private static function fileUnit( string $hash, string $slot, string $text, string $source ): array {
		return array(
			'key'    => $hash . "\0" . $slot,
			'hash'   => $hash,
			'slot'   => $slot,
			'text'   => $text,
			'source' => $source,
			'origin' => TranslationMemory::ORIGIN_IMPORT,
			'review' => TranslationMemory::REVIEW_DRAFT,
			'locked' => 0,
		);
	}

	/**
	 * Fold old keys before batching so collisions across a batch boundary still meet.
	 * @param list<array<string,mixed>> $units
	 */
	private function landUnits( array $units, string $lang, int &$count, int &$refused, int &$locked, int &$collided, bool $backup = false ): void {
		$rows = $this->tm->rows();
		foreach ( array_chunk( self::foldCollisions( $units, $collided ), self::IMPORT_BATCH ) as $batch ) {
			$hashes = array();
			$slots  = array();
			foreach ( $batch as $unit ) {
				$hash     = is_string( $unit['hash'] ) ? $unit['hash'] : '';
				$hashes[] = $hash;
				if ( is_string( $unit['slot'] ) && '' !== $unit['slot'] ) {
					$slots[ $hash ][] = $unit['slot'];
				}
			}
			$existing = $rows->translationsForHashes( $hashes );
			$variants = $rows->slotRowsFor( $slots );
			$meta     = $backup ? array() : $rows->translationMetaForHashes( $hashes );
			$sources  = $rows->sourcesForHashes( $hashes );
			foreach ( $batch as $unit ) {
				$hash   = is_string( $unit['hash'] ) ? $unit['hash'] : '';
				$slot   = is_string( $unit['slot'] ) && '' !== $unit['slot'] ? $unit['slot'] : null;
				$have   = null === $slot ? ( $existing[ $hash ][ $lang ] ?? null ) : ( $variants[ $hash ][ $slot ]['translations'][ $lang ] ?? null );
				$was  = null === $slot ? ( $meta[ $hash ][ $lang ] ?? array() ) : ( $variants[ $hash ][ $slot ]['meta'][ $lang ] ?? array() );
				$src  = is_string( $unit['source'] ) ? $unit['source'] : '';
				$stored = $sources[ $hash ] ?? null;
				$text   = $this->dressed( $stored, is_string( $unit['text'] ) ? $unit['text'] : '', $src, $backup, $lang );
				if ( $have === $text ) {
					++$count;
					continue;
				}
				if ( ! empty( $was['locked'] ) ) {
					++$locked;
					continue;
				}
				if ( $this->refusedByWriteGuards( $hash, $text, $stored, $backup, $src ) ) {
					++$refused;
					continue;
				}
				$origin = is_string( $unit['origin'] ) ? $unit['origin'] : TranslationMemory::ORIGIN_IMPORT;
				$review = is_string( $unit['review'] ) ? $unit['review'] : TranslationMemory::REVIEW_DRAFT;
				$model  = is_string( $unit['model'] ?? null ) ? $unit['model'] : null;
				// Slots have no previous row. A manager's agency file keeps a served slot live (R2-06).
				$old_review = is_string( $was['review'] ?? null ) ? $was['review'] : '';
				$served     = ! $backup && TranslationMemory::isApprovedState( $old_review );
				if ( $served && null !== $slot && current_user_can( 'manage_options' ) ) {
					$review = $old_review;
				}
				if ( ! $this->tm->writer()->setTranslation( $hash, $lang, $text, $origin, $review, $model, $slot, TranslationMemory::WRITE_IF_UNLOCKED ) ) {
					if ( $rows->isTranslationLocked( $hash, $lang, $slot ) ) {
						++$locked;
					}
					continue;
				}
				++$count;
				if ( $served && null === $slot && null !== $have ) {
					$previous = $meta[ $hash ][ $lang ];
					$this->tm->writer()->setPrevious( $hash, $lang, $have, $previous['origin'], $previous['model'] ?: null, $old_review );
				}
				if ( $backup && ! empty( $unit['locked'] ) ) {
					$this->tm->writer()->setTranslationLocked( $hash, $lang, true, $slot );
				}
			}
		}
	}

	public function exportCsv( string $lang ): string {
		$targets = $this->tm->rows()->allTranslationsByLang()[ $lang ] ?? array();
		$slots   = $this->tm->rows()->allSlotTranslationsByLang()[ $lang ] ?? array();
		$handle  = fopen( 'php://temp', 'r+' );
		if ( false === $handle ) {
			return '';
		}
		// A FOURTH column, empty on the ordinary row and carrying the slot on an
		// override — one line per translation, which is what a translator's tool
		// expects. Explicit escape param: the default is deprecated in PHP 8.4.
		fwrite( $handle, "\xEF\xBB\xBF" );
		fputcsv( $handle, array( 'hash', 'source', 'target', 'slot' ), ',', '"', '' );
		$rows = $this->tm->sources()->allStrings();
		$dead = array_fill_keys( $this->tm->ownership()->tombstoneHashes( array_map( static fn( array $r ): string => (string) $r['hash'], $rows ) ), true ); // see exportXliff
		foreach ( $rows as $row ) {
			$hash = (string) $row['hash'];
			if ( isset( $dead[ $hash ] ) ) {
				continue;
			}
			fputcsv(
				$handle,
				array(
					$hash,
					$this->csvGuard( (string) $row['source_text'] ),
					$this->csvGuard( (string) ( $targets[ $hash ] ?? '' ) ),
					'',
				),
				',',
				'"',
				''
			);
			foreach ( (array) ( $slots[ $hash ] ?? array() ) as $slot => $srow ) {
				fputcsv(
					$handle,
					array(
						$hash,
						$this->csvGuard( (string) $row['source_text'] ),
						$this->csvGuard( (string) ( $srow['text'] ?? '' ) ),
						(string) $slot,
					),
					',',
					'"',
					''
				);
			}
		}
		rewind( $handle );
		$out = (string) stream_get_contents( $handle );
		fclose( $handle );
		return $out;
	}

	/**
	 * Tombstones are NOT skipped here either — see importXliff for why.
	 *
	 * @return array{imported:int,refused:int,locked:int,collided?:int,error:string}
	 */
	public function importCsv( string $content, string $lang ): array {
		$lang = sanitize_key( $lang );
		if ( '' === $lang || ! $this->registry->isKnown( $lang ) ) {
			return array( 'imported' => 0, 'refused' => 0, 'locked' => 0, 'error' => __( 'Select a target language for CSV import.', 'zero-lingua' ) );
		}
		$handle = fopen( 'php://temp', 'r+' );
		if ( false === $handle ) {
			return array( 'imported' => 0, 'refused' => 0, 'locked' => 0, 'error' => 'Could not open temporary CSV stream.' );
		}
		if ( str_starts_with( $content, "\xEF\xBB\xBF" ) ) {
			$content = substr( $content, 3 );
		}
		$delimiter = preg_match( '/^\s*"?hash"?\s*;/i', $content ) ? ';' : ',';
		fwrite( $handle, $content );
		rewind( $handle );
		// THE HEADER DECIDES how wide the file is: a translator may send back an older
		// three-column file. Read the slot column only where the header names one — a
		// fixed index would read the third comma of a legacy row as a slot name.
		$header   = (array) fgetcsv( $handle, null, $delimiter, '"', '' );
		$slot_col = array_search( 'slot', array_map( static fn( $c ): string => strtolower( trim( (string) $c ) ), $header ), true );
		$count    = 0;
		$refused  = 0;
		$locked   = 0;
		$units    = array();
		$collided = 0;
		while ( ( $row = fgetcsv( $handle, null, $delimiter, '"', '' ) ) !== false ) {
			$hash = (string) preg_replace( '/[^a-f0-9]/', '', (string) ( $row[0] ?? '' ) );
			$text = $this->csvUnguard( (string) ( $row[2] ?? '' ) );
			$slot = ( false !== $slot_col ) ? $this->slotName( (string) ( $row[ $slot_col ] ?? '' ) ) : '';
			if ( 32 !== strlen( $hash ) || '' === trim( $text ) ) {
				continue;
			}
			$source  = $this->csvUnguard( (string) ( $row[1] ?? '' ) );
			$units[] = self::fileUnit( $this->currentKey( $hash, $source ), $slot, $text, $source );
		}
		fclose( $handle );
		$this->landUnits( $units, $lang, $count, $refused, $locked, $collided );
		return array( 'imported' => $count, 'refused' => $refused, 'locked' => $locked, 'collided' => $collided, 'error' => '' );
	}

	/**
	 * Auto-detect the format from the filename and dispatch to the right importer. `$format` of 'auto' / '' sniffs
	 * the extension (.xliff/.xlf → xliff, .csv → csv, else json); 'json' | 'xliff' | 'csv' force it.
	 *
	 * @return array{imported:int,refused?:int,locked?:int,collided?:int,glossary?:int,briefs?:int,error:string}
	 */
	public function import( string $content, string $format, string $filename, string $lang ): array {
		$format = strtolower( trim( $format ) );
		if ( '' === $format || 'auto' === $format ) {
			$name   = strtolower( $filename );
			$format = ( str_ends_with( $name, '.xliff' ) || str_ends_with( $name, '.xlf' ) ) ? 'xliff'
				: ( str_ends_with( $name, '.csv' ) ? 'csv' : 'json' );
		}

		// A FILE IS A DUMP: its slot overrides and link destinations land row by row, and
		// the gates that let a reader find them are forgotten once, after the last one —
		// not once per row (TranslationMemory::writingInBulk()).
		return $this->tm->gates()->writingInBulk(
			fn(): array => match ( $format ) {
				'xliff' => $this->importXliff( $content ),
				'csv'   => $this->importCsv( $content, $lang ),
				default => $this->importJson( $content ),
			}
		);
	}

	/**
	 * A slot path as this file is willing to trust one: the same alphabet the
	 * engine writes (`zl_plural`, `field.subfield`), nothing that could smuggle a
	 * prefix or a separator back in, and short enough that TranslationMemory's own
	 * context limit will not truncate it into a different slot.
	 */
	private function slotName( string $slot ): string {
		$slot = (string) preg_replace( '/[^A-Za-z0-9_.:-]/', '', $slot );
		return strlen( $slot ) > 80 ? '' : $slot;
	}

	private function validHash( string $hash ): bool {
		return 1 === preg_match( '/^[a-f0-9]{32}$/', $hash );
	}

	/**
	 * Neutralize spreadsheet formula injection on CSV export: a cell starting with = + - @ (or a tab/CR) is
	 * evaluated as a formula by Excel/Sheets.
	 */
	private function csvGuard( string $value ): string {
		return preg_match( "/^'*[=+@\\t\\r-]/", $value ) ? "'" . $value : $value;
	}

	/** Escape a literal leading apostrophe on export too, then remove exactly one guard. */
	private function csvUnguard( string $value ): string {
		return str_starts_with( $value, "'" ) && $this->csvGuard( $value ) !== $value ? substr( $value, 1 ) : $value;
	}

	private function xml( string $string ): string {
		$string = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $string );
		return htmlspecialchars( $string, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8' );
	}
}
