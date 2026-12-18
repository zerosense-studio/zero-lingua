<?php
/**
 * Texts a WPML import brought in served but unreviewed (Wpml\Import::decide(), BY_LENGTH), read from the
 * store. Here, not in src/Wpml, because the review view (Store\ToReview) outlives the importer.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

final class ImportedUnreviewed {

	/** The `ai_model` mark a WPML import's rows carry (it names no model: it says who wrote them). */
	public const MODEL = 'wpml';

	/**
	 * …and the mark of a row the import PAIRED BY LENGTH (Wpml\Align::byLength()): a copy whose paragraphs were
	 * merged or split, which the shape could not pair — Paellas' legal pages.
	 */
	public const BY_LENGTH = 'wpml-length';

	/** …and a translation that kept a long verbatim span of its original (Wpml\LongOriginal). */
	public const LONG_ORIGINAL = 'wpml-original';

	/**
	 * The imported translations served unreviewed — what WPML served without a mark of its source (decide()) —,
	 * with their source, newest language first.
	 *
	 * @return list<array{hash:string,lang:string,source:string,text:string,by_length:bool,long_original:bool}>
	 */
	public static function rows( ?string $lang = null ): array {
		global $wpdb;
		$where = null === $lang ? '' : $wpdb->prepare( ' AND t.lang = %s', $lang );
		return array_map(
			static fn( array $row ): array => array(
				'hash'          => (string) $row['hash'],
				'lang'          => (string) $row['lang'],
				'source'        => (string) $row['source'],
				'text'          => (string) $row['text'],
				'by_length'     => self::BY_LENGTH === ( $row['ai_model'] ?? null ),
				'long_original' => self::LONG_ORIGINAL === ( $row['ai_model'] ?? null ),
			),
			(array) $wpdb->get_results( 'SELECT t.hash, t.lang, s.source_text AS source, t.text, t.ai_model ' . self::from() . "{$where} ORDER BY t.lang, s.source_text", ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- our tables, constants, and $where prepared above
		);
	}

	/** How many rows() lists — or, given a mark (MODEL, BY_LENGTH), how many wear it: no text read. */
	public static function count( ?string $mark = null ): int {
		global $wpdb;
		$only = null === $mark ? '' : $wpdb->prepare( ' AND t.ai_model = %s', $mark );
		return (int) $wpdb->get_var( 'SELECT COUNT(*) ' . self::from() . $only ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- our tables and constants
	}

	/**
	 * How many rows() lists per language and mark (MODEL, BY_LENGTH), in one read: what the
	 * import's sentence counts (Admin\ImportReview).
	 *
	 * @return list<array{lang:string,mark:string,n:int}>
	 */
	public static function byLang(): array {
		global $wpdb;
		return array_map(
			static fn( array $row ): array => array( 'lang' => (string) $row['lang'], 'mark' => (string) $row['mark'], 'n' => (int) $row['n'] ),
			(array) $wpdb->get_results( 'SELECT t.lang, t.ai_model AS mark, COUNT(*) AS n ' . self::from() . ' GROUP BY t.lang, t.ai_model ORDER BY t.lang', ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- our tables and constants
		);
	}

	/**
	 * The copies a WPML import SET ASIDE that are still there, per language — those of its own (`origin` import)
	 * —, in one read: what the import's sentence says (Admin\ImportReview).
	 *
	 * @param string[] $codes the languages to count
	 * @return array<string,int> code => how many, the ones with any
	 */
	public static function setAsideByLang( array $codes ): array {
		global $wpdb;
		$codes = array_values( array_map( 'strval', $codes ) );
		if ( array() === $codes ) {
			return array();
		}
		$sums = array_map( static fn( int $i ): string => "COALESCE( SUM( option_value LIKE %s ), 0 ) AS l{$i}", array_keys( $codes ) );
		$args = array_map( static fn( string $code ): string => '%' . $wpdb->esc_like( serialize( 'lang' ) . serialize( $code ) ) . '%', $codes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- how the entry is stored
		$row  = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT ' . implode( ', ', $sums ) . " FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value LIKE %s", ...array_merge( $args, array( $wpdb->esc_like( \ZeroLingua\Core\Persisted::SET_ASIDE ) . '%', '%' . $wpdb->esc_like( serialize( 'origin' ) . serialize( TranslationMemory::ORIGIN_IMPORT ) ) . '%' ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- one %s per language
		$out  = array();
		foreach ( $codes as $i => $code ) {
			$out[ $code ] = (int) ( $row[ "l{$i}" ] ?? 0 );
		}
		return array_filter( $out );
	}

	/**
	 * An import's approved GROUP rows whose text is their source's and that have no shared row in
	 * that language: what a WPML import before 0.10.7 left out of the memory (Paellas 20-10: ca
	 * «Postres» served as the source and counted pending). `grp:` is TranslationMemory::groupContext()'s prefix.
	 *
	 * @return list<array{hash:string,lang:string,text:string}>
	 */
	public static function identicalWithoutShared( string $default ): array {
		global $wpdb;
		$t = Schema::translations();
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT g.hash, g.lang, g.text FROM {$t} g JOIN " . Schema::strings() . " s ON s.hash = g.hash AND BINARY s.source_text = BINARY g.text LEFT JOIN {$t} m ON m.hash = g.hash AND m.lang = g.lang AND m.context = '' WHERE g.context LIKE %s AND g.origin = %s AND g.review = %s AND g.lang <> %s AND m.hash IS NULL ORDER BY g.lang, g.text", 'grp:%', TranslationMemory::ORIGIN_IMPORT, TranslationMemory::REVIEW_APPROVED, $default ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- our tables
	}

	/** The FROM … WHERE of rows() ($join: tables the caller adds): the one place that says which rows they are. */
	private static function from( string $join = '' ): string {
		$translations = Schema::translations();
		$strings      = Schema::strings();
		return "FROM {$translations} t JOIN {$strings} s ON s.hash = t.hash{$join} WHERE t.origin = '" . TranslationMemory::ORIGIN_IMPORT . "' AND t.review = '" . TranslationMemory::REVIEW_AUTO . "' AND t.ai_model IN ('" . self::MODEL . "', '" . self::BY_LENGTH . "', '" . self::LONG_ORIGINAL . "') AND t.context = ''";
	}
}
