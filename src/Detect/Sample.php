<?php
/**
 * What is read to decide which language a post is written in (docs/LANGUAGE-DETECT-DESIGN.md §2): the texts it
 * owns (Translate\Status::postHashes()) as stored source text (L17733).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\AI\Glossary;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\Status;

final class Sample {

	public function __construct(
		private readonly Status $status,
		private readonly TranslationMemory $tm,
		private readonly Hasher $hasher,
		private readonly Glossary $glossary
	) {}

	/**
	 * The cleaned texts of one post, longest first.
	 *
	 * @return list<string>
	 */
	public function forPost( int $post_id ): array {
		$hashes = $this->status->postHashes( $post_id );
		if ( array() === $hashes ) {
			return array();
		}
		// Site-global rows are the site's language, not this post's — and so is everything only
		// the HTML seam saw on the page (a product's «Add to cart», «Toggle fullscreen»…): theme
		// chrome that can outvote a short description.
		$skip    = array_fill_keys( $this->tm->ownership()->notThisPostsLanguage( $hashes ), true );
		$own     = array_values( array_filter( $hashes, static fn( string $h ): bool => ! isset( $skip[ $h ] ) ) );
		$terms   = $this->glossary->doNotTranslate();
		$texts   = array();
		foreach ( $this->tm->rows()->sourcesForHashes( $own ) as $source ) {
			$text = self::clean( $this->hasher->stripTokens( (string) $source ), $terms );
			if ( '' !== $text ) {
				$texts[] = $text;
			}
		}
		usort( $texts, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		return $texts;
	}

	/**
	 * The cleaned texts of one term, longest first: its name and description, read as the
	 * source rows the term collectors stamped (`_zl_name_hash`, `_zl_desc_hash`), so a term
	 * fetched on a translated request never hands the detector its translation. A term's
	 * custom fields are left out: far more often a colour, a code or a unit than prose
	 * (docs/LANGUAGE-DETECT-DESIGN.md §2).
	 *
	 * @return list<string>
	 */
	public function forTerm( int $term_id ): array {
		$hashes = array();
		foreach ( array( TermRoutesCollector::NAME_HASH_META, TaxonomyTranslator::DESC_HASH_META ) as $key ) {
			$hash = get_term_meta( $term_id, $key, true );
			if ( is_string( $hash ) && '' !== $hash ) {
				$hashes[] = $hash;
			}
		}
		if ( array() === $hashes ) {
			return array();
		}
		$terms = $this->glossary->doNotTranslate();
		$texts = array();
		foreach ( $this->tm->rows()->sourcesForHashes( $hashes ) as $source ) {
			$text = self::clean( $this->hasher->stripTokens( (string) $source ), $terms );
			if ( '' !== $text ) {
				$texts[] = $text;
			}
		}
		usort( $texts, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		return $texts;
	}

	/**
	 * One source text as the detector should read it.
	 *
	 * @param list<string> $do_not_translate glossary terms, longest first
	 */
	public static function clean( string $text, array $do_not_translate = array() ): string {
		$text = html_entity_decode( (string) preg_replace( '/<[^>]*>/', ' ', $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( '#\b(?:https?://|www\.)\S+#iu', ' ', $text );
		$text = (string) preg_replace( '/\S+@\S+\.\S+/u', ' ', $text );
		// A word with a digit in it is a code, a size or a date, in every language.
		$text = (string) preg_replace( '/\S*\d\S*/u', ' ', $text );
		foreach ( $do_not_translate as $term ) {
			if ( '' !== trim( $term ) ) {
				$text = (string) preg_replace( '/(?<![\p{L}\p{N}])' . preg_quote( $term, '/' ) . '(?![\p{L}\p{N}])/iu', ' ', $text );
			}
		}
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}
}
