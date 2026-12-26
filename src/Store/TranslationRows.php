<?php
/**
 * The batch readers of translation rows for the panel, the export and the undo. A piece of TranslationMemory
 * (L26303): its own state and its collaborators by constructor; what the pieces share lives in MemoryState.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Lang\Registry;

final class TranslationRows {

	/**
	 * Texts per sourcesForTranslations() statement, and bytes of them. Each text is sent twice,
	 * and a host's max_allowed_packet can be 1 MB; the count stays far under MariaDB's
	 * in_predicate_conversion_threshold (1 000), past which an IN list becomes a derived table.
	 */
	private const SOURCES_CHUNK       = 200;

	private const SOURCES_CHUNK_BYTES = 131072;

	public function __construct( private readonly ServingReader $reader ) {}

	/**
	 * The source whose translation in this language is exactly this text, or null: for
	 * Frontend\LoopTranslator::restoreSources, which puts a translated value back before it is written.
	 */
	public function sourceForTranslation( string $text, string $lang ): ?string {
		$text = trim( $text );
		$lang = trim( $lang );
		if ( '' === $text || '' === $lang ) {
			return null;
		}
		global $wpdb;
		$tr  = Schema::translations();
		$str = Schema::strings();
		$row = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT s.source_text FROM {$tr} t INNER JOIN {$str} s ON s.hash = t.hash WHERE t.lang = %s AND t.text = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$lang,
				$text
			)
		);
		return ( null === $row ) ? null : (string) $row;
	}

	/**
	 * sourceForTranslation() for many texts, one scan per chunk of up to 200 instead of one per text
	 * (Detect\SwapPlan).
	 *
	 * @param array<array-key,string> $texts any key => a translated text
	 * @return array<array-key,?string> the same keys => its source, or null
	 */
	public function sourcesForTranslations( array $texts, string $lang ): array {
		$out  = array_fill_keys( array_keys( $texts ), null );
		$lang = trim( $lang );
		$want = array(); // text => the keys that asked for it
		foreach ( $texts as $key => $text ) {
			$text = trim( (string) $text );
			if ( '' !== $text && '' !== $lang ) {
				$want[ $text ][] = $key;
			}
		}
		$chunks = array();
		$bytes  = PHP_INT_MAX;
		foreach ( array_keys( $want ) as $text ) {
			$text = (string) $text;
			$size = strlen( $text );
			if ( $size > self::SOURCES_CHUNK_BYTES ) {
				$source = $this->sourceForTranslation( $text, $lang );
				foreach ( $want[ $text ] as $key ) {
					$out[ $key ] = $source;
				}
				continue;
			}
			if ( $bytes + $size > self::SOURCES_CHUNK_BYTES || self::SOURCES_CHUNK === count( (array) end( $chunks ) ) ) {
				$chunks[] = array();
				$bytes    = 0;
			}
			$chunks[ array_key_last( $chunks ) ][] = $text;
			$bytes                                += $size;
		}
		global $wpdb;
		$tr  = Schema::translations();
		$str = Schema::strings();
		foreach ( $chunks as $chunk ) {
			$ifs = array();
			foreach ( array_keys( $chunk ) as $n ) {
				$ifs[] = 'IF( t.text = %s, ' . (int) $n . ', NULL )';
			}
			$in   = MemoryState::placeholders( count( $chunk ), '%s', ', ' );
			$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT CONCAT_WS( ',', " . implode( ', ', $ifs ) . " ) AS i, s.source_text FROM {$tr} t INNER JOIN {$str} s ON s.hash = t.hash WHERE t.lang = %s AND t.text IN ({$in}) ORDER BY t.hash", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- one %s per text, twice; the indexes are ints
					...array_merge( $chunk, array( $lang ), $chunk )
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				foreach ( explode( ',', (string) ( $row['i'] ?? '' ) ) as $n ) {
					if ( '' === $n || ! isset( $chunk[ (int) $n ] ) ) {
						continue;
					}
					foreach ( $want[ $chunk[ (int) $n ] ] as $key ) {
						$out[ $key ] ??= (string) $row['source_text']; // the smallest hash first
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Every standing-alone row under these hashes and contexts, in every language and every state — what the write
	 * API lists and a command prints. One query; never used to serve.
	 *
	 * @param string[] $hashes
	 * @param string[] $contexts
	 * @return array<string,array<string,array{text:string,origin:string,review:string,locked:bool,updated_at:string}>> "context|hash" => lang => row
	 */
	public function ownRows( array $hashes, array $contexts ): array {
		$hashes   = MemoryState::cleanStrings( $hashes );
		$contexts = array_values( array_unique( array_filter( array_map( 'strval', $contexts ), array( TranslationMemory::class, 'standsAlone' ) ) ) );
		if ( array() === $hashes || array() === $contexts ) {
			return array();
		}
		global $wpdb;
		$table = Schema::translations();
		$in_h  = MemoryState::placeholders( count( $hashes ) );
		$in_c  = MemoryState::placeholders( count( $contexts ) );
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT hash, lang, context, text, origin, review, locked, updated_at FROM {$table} WHERE hash IN ({$in_h}) AND context IN ({$in_c})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				...array_merge( $hashes, $contexts )
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['context'] . '|' . (string) $row['hash'] ][ (string) $row['lang'] ] = array(
				'text'       => (string) $row['text'],
				'origin'     => (string) $row['origin'],
				'review'     => (string) $row['review'],
				'locked'     => ! empty( $row['locked'] ),
				'updated_at' => (string) $row['updated_at'],
			);
		}
		return $out;
	}


	/**
	 * Review state per hash for one language, in a single query (a canvas asks about every string
	 * on a page at once). Presence in the result is «translated»; the value is the review state.
	 *
	 * @param  string[] $hashes
	 * @return array<string,string> hash => review
	 */
	public function reviewsForHashes( array $hashes, string $lang ): array {
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( empty( $hashes ) || '' === $lang ) {
			return array();
		}
		global $wpdb;
		$table        = Schema::translations();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		$args         = array_merge( $hashes, array( $lang ) );
		$rows         = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT hash, review FROM {$table} WHERE hash IN ({$placeholders}) AND lang = %s AND context = '' AND " . MemoryState::hasTextSql(), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				...$args
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['hash'] ] = (string) $row['review'];
		}
		return $out;
	}

	/**
	 * What the public is served for each hash in every language, `''` over the previous text's
	 * (defaultSql()), with what Translate\PreviousText carries: mark order, origin, state, model.
	 *
	 * @param string[] $hashes
	 * @return array<string,array<string,array{context:string,text:string,order:?string,origin:string,review:string,ai_model:?string}>> hash => lang => row
	 */
	public function servedRowsForHashes( array $hashes ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( array() === $hashes ) {
			return array();
		}
		global $wpdb;
		$table = Schema::translations();
		$in    = MemoryState::placeholders( count( $hashes ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT hash, lang, context, text, origin, review, ai_model, ' . MemoryState::orderColumn() . " FROM {$table} WHERE hash IN ({$in}) AND " . MemoryState::defaultSql() . MemoryState::servingSql(), ...$hashes ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- one %s per hash
		$best  = array();
		foreach ( $rows as $row ) {
			if ( MemoryState::overHeld( $best[ $row['hash'] . '|' . $row['lang'] ] ?? null ) ) {
				$best[ $row['hash'] . '|' . $row['lang'] ] = $row;
			}
		}
		$out = array();
		foreach ( $best as $row ) {
			$out[ (string) $row['hash'] ][ (string) $row['lang'] ] = array(
				'context'  => (string) $row['context'],
				'text'     => (string) $row['text'],
				'order'    => isset( $row['mark_order'] ) ? (string) $row['mark_order'] : null,
				'origin'   => (string) $row['origin'],
				'review'   => (string) $row['review'],
				'ai_model' => null === $row['ai_model'] ? null : (string) $row['ai_model'],
			);
		}
		return $out;
	}

	/**
	 * Which of these hashes the public reads in their previous text's translation (L26423), per language: a served
	 * PREVIOUS_CONTEXT row and no served row of their own.
	 *
	 * @param string[] $hashes
	 * @return array<string,array<string,true>> hash => lang => true
	 */
	public function servingPreviousAmong( array $hashes ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( array() === $hashes ) {
			return array();
		}
		global $wpdb;
		$table = Schema::translations();
		$in    = MemoryState::placeholders( count( $hashes ) );
		$out   = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT hash, lang FROM {$table} WHERE hash IN ({$in}) AND context = %s" . MemoryState::servingSql(), ...array_merge( $hashes, array( TranslationMemory::PREVIOUS_CONTEXT ) ) ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- one %s per hash
			$out[ (string) $row['hash'] ][ (string) $row['lang'] ] = true;
		}
		if ( array() === $out ) {
			return $out;
		}
		$in = MemoryState::placeholders( count( $out ) );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT hash, lang FROM {$table} WHERE hash IN ({$in}) AND context = ''" . MemoryState::servingSql(), ...array_map( 'strval', array_keys( $out ) ) ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- one %s per hash
			unset( $out[ (string) $row['hash'] ][ (string) $row['lang'] ] );
		}
		return array_filter( $out );
	}

	/**
	 * @param string[] $hashes
	 * @return array<string,string>
	 */
	public function sourcesForHashes( array $hashes ): array {
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( empty( $hashes ) ) {
			return array();
		}
		global $wpdb;
		$table        = Schema::strings();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		$rows         = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT hash, source_text FROM {$table} WHERE hash IN ({$placeholders})", ...$hashes ),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['hash'] ] = (string) $row['source_text'];
		}
		return $out;
	}

	/**
	 * The texts that are, letter for letter, what some row serves in $lang, its own or a fallback language's: what a page
	 * shows already translated (Live\LiveRoutes, for the bar).
	 *
	 * @param string[] $texts
	 * @return array<string,list<string>> text => the hashes it translates
	 */
	public function hashesSaying( array $texts, string $lang ): array {
		$texts = MemoryState::cleanStrings( $texts );
		if ( array() === $texts || '' === $lang ) {
			return array();
		}
		global $wpdb;
		$langs = array_merge( array( $lang ), Registry::fallbacksFor( $lang ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT hash, text FROM ' . Schema::translations() . ' WHERE lang IN (' . MemoryState::placeholders( count( $langs ) ) . ') AND text IN (' . MemoryState::placeholders( count( $texts ) ) . ') AND ' . MemoryState::defaultSql() . MemoryState::servingSql(), ...array_merge( $langs, $texts ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- one %s per text
		$out  = array();
		foreach ( $this->servedRowsForHashes( array_column( $rows, 'hash' ) ) as $hash => $by ) {
			foreach ( $langs as $code ) {
				if ( isset( $by[ $code ] ) ) {
					if ( in_array( $by[ $code ]['text'], $texts, true ) ) { // the database compares without case or accents
						$out[ $by[ $code ]['text'] ][] = (string) $hash;
					}
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Source text and lock bit for a hash set in one read (Status::completenessOf()).
	 *
	 * @param string[] $hashes
	 * @return array<string,array{source:string,locked:bool}>
	 */
	public function sourceFactsForHashes( array $hashes ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( array() === $hashes ) {
			return array();
		}
		global $wpdb;
		$in   = MemoryState::placeholders( count( $hashes ) );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT hash, source_text, locked FROM ' . Schema::strings() . " WHERE hash IN ({$in})", ...$hashes ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- placeholders built above
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['hash'] ] = array( 'source' => (string) ( $row['source_text'] ?? '' ), 'locked' => 1 === (int) ( $row['locked'] ?? 0 ) );
		}
		return $out;
	}

	/**
	 * sourcesForHashes() for the HTML seam, plus what a singular render of `$post_id` needs to
	 * settle the theme's chrome (Ownership::settling()'s two EXISTS), in one statement: the seam's promise
	 * is one query for a settled page's source render. Which hashes are known, answered with '' (the
	 * seam only asks isset). The CASE keeps settled or non-seam rows from paying for the subqueries.
	 *
	 * @param string[] $hashes
	 * @return array{sources:array<string,string>,site:list<string>,guess:list<string>} sources is hash => '', site and guess are settle()'s two lists, empty without a post
	 */
	public function seamSourcesForHashes( array $hashes, int $post_id = 0 ): array {
		$out    = array(
			'sources' => array(),
			'site'    => array(),
			'guess'   => array(),
		);
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( empty( $hashes ) ) {
			return $out;
		}
		global $wpdb;
		$table        = Schema::strings();
		$map          = Schema::stringPost();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		// phpcs:disable WordPress.DB -- table names and a placeholder list, every value prepared.
		if ( $post_id > 0 ) {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT s.hash, s.producers, s.is_global,
					        CASE WHEN s.is_global = 0 AND ( s.producers & %d ) > 0
					             THEN EXISTS ( SELECT 1 FROM {$map} a WHERE a.hash = s.hash AND a.post_id <> %d ) END AS elsewhere,
					        CASE WHEN s.is_global = 0 AND ( s.producers & %d ) > 0
					             THEN EXISTS ( SELECT 1 FROM {$map} b WHERE b.hash = s.hash ) END AS owned
					 FROM {$table} s WHERE s.hash IN ({$placeholders})",
					...array_merge( array( Producer::OBSERVED, $post_id, Producer::OBSERVED ), $hashes )
				),
				ARRAY_A
			);
		} else {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare( "SELECT hash, producers, is_global FROM {$table} WHERE hash IN ({$placeholders})", ...$hashes ),
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB
		foreach ( $rows as $row ) {
			$out['sources'][ (string) $row['hash'] ] = '';
		}
		if ( $post_id > 0 ) {
			[ $out['site'], $out['guess'] ] = Ownership::settling( $rows );
		}
		return $out;
	}

	/**
	 * translationsFor() and translationMetaFor(), asked about many hashes at once (the panel's
	 * item-strings and fe-titles loops). Default context only: slot rows are slotRowsFor()'s.
	 *
	 * @param string[] $hashes
	 * @return array<string,array<string,string>> hash => (lang => text)
	 */
	public function translationsForHashes( array $hashes ): array {
		return $this->byHash( $hashes, 'SELECT hash, lang, text', static fn( array $row ): string => self::str( $row, 'text' ) );
	}

	/**
	 * The `mark_order` of each translation (PLAN-DEUDA D60), batched like translationsForHashes():
	 * for a reader that dresses a STORED text in its source's tags outside the serve path
	 * (a consistency proposal) and must follow the order the row was written with.
	 *
	 * @param string[] $hashes
	 * @return array<string,array<string,?string>> hash => (lang => order, null when in order)
	 */
	public function markOrdersForHashes( array $hashes ): array {
		return $this->byHash( $hashes, 'SELECT hash, lang, ' . MemoryState::orderColumn(), static fn( array $row ): ?string => isset( $row['mark_order'] ) ? self::str( $row, 'mark_order' ) : null );
	}

	/**
	 * translate( $hash, $lang, false ) for many hashes in one read: each default-context row's text in `$lang`,
	 * any review or lock, read fresh, or null (AiTranslator's «already translated?»).
	 *
	 * @param string[] $hashes
	 * @return array<string,?string> every hash asked => the row's text; null = no row
	 */
	public function rowTexts( array $hashes, string $lang ): array {
		$out   = array();
		$batch = array();
		foreach ( array_unique( array_map( 'strval', $hashes ) ) as $hash ) {
			if ( 1 === preg_match( '/^[a-f0-9]{32}$/', $hash ) ) {
				$out[ $hash ] = null;
				$batch[]      = $hash;
			} else {
				$out[ $hash ] = $this->reader->translate( $hash, $lang, false );
			}
		}
		global $wpdb;
		$table = Schema::translations();
		foreach ( array_chunk( $batch, 500 ) as $chunk ) {
			$in = MemoryState::placeholders( count( $chunk ) );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT hash, text FROM {$table} WHERE hash IN ({$in}) AND lang = %s AND context = ''", ...array_merge( $chunk, array( $lang ) ) ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- one %s per hash
				$hash = strtolower( (string) $row['hash'] );
				if ( array_key_exists( $hash, $out ) ) {
					$out[ $hash ] = (string) $row['text'];
				}
			}
		}
		return $out;
	}

	/**
	 * @param string[] $hashes
	 * @return array<string,array<string,array{origin:string,review:string,locked:bool,model:string,updatedAt:string,by:int}>>
	 */
	public function translationMetaForHashes( array $hashes ): array {
		return $this->byHash(
			$hashes,
			// `locked` rides the meta the panel already reads per language, rather than
			// a second map to keep in step with the first: it is a fact about THIS
			// row in THIS language, which is exactly what this shape is.
			'SELECT hash, lang, origin, review, locked, ai_model, updated_at, updated_by',
			self::metaRow( ... )
		);
	}

	/**
	 * translationsForHashes() and translationMetaForHashes() in ONE read: each default-context
	 * row of these hashes, in every language and every state, with its text, mark_order and meta.
	 * One statement per 500 hashes.
	 *
	 * @param string[] $hashes
	 * @return array<string,array<string,array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updatedAt:string,by:int,order:?string}>> hash => (lang => row)
	 */
	public function translationRowsForHashes( array $hashes ): array {
		$out = array();
		foreach ( array_chunk( MemoryState::cleanStrings( $hashes ), 500 ) as $chunk ) {
			$out += $this->byHash(
				$chunk,
				'SELECT hash, lang, text, origin, review, locked, ai_model, updated_at, updated_by, ' . MemoryState::orderColumn(),
				static fn( array $row ): array => array(
					'text'      => self::str( $row, 'text' ),
					'origin'    => self::str( $row, 'origin' ),
					'review'    => self::str( $row, 'review' ),
					'locked'    => ! empty( $row['locked'] ),
					'ai_model'  => null === ( $row['ai_model'] ?? null ) ? null : self::str( $row, 'ai_model' ),
					'updatedAt' => self::str( $row, 'updated_at' ),
					'by'        => self::num( $row, 'updated_by' ),
					'order'     => isset( $row['mark_order'] ) ? self::str( $row, 'mark_order' ) : null,
				)
			);
		}
		return $out;
	}

	/**
	 * One row's «who wrote this translation, and is it approved» — THE one mapping every
	 * meta reader hands back (translationMetaFor(), translationMetaForHashes(), slotRowsFor()).
	 *
	 * @param array<string,mixed> $row
	 * @return array{origin:string,review:string,locked:bool,model:string,updatedAt:string,by:int}
	 */
	private static function metaRow( array $row ): array {
		return array(
			'origin'    => self::str( $row, 'origin' ),
			'review'    => self::str( $row, 'review' ),
			'locked'    => (bool) $row['locked'],
			// WHICH machine, when the origin is one: the engine's model name, or the
			// MODEL_MCP label an agent's write wears. The panel says «AI» for one and
			// «an agent» for the other, and nothing can say it without this.
			'model'     => self::str( $row, 'ai_model' ),
			// Raw MySQL DATETIME, in the site's timezone as the column stores it.
			// NOT formatted here: a store does not know whether its caller wants
			// «14:03», «hace 3 min» or an ISO stamp, and formatting it would make
			// this the second place that decides how a date reads.
			'updatedAt' => self::str( $row, 'updated_at' ),
			'by'        => self::num( $row, 'updated_by' ), // who wrote it last: an id, named at the REST edge (RestApi\Writers)
		);
	}

	/**
	 * The database's own clock, in `updated_at`'s format, for stamps later compared with
	 * `updated_at` (ParagraphCarry's «settled at», Selector\UndoLedger's `at`): PHP's and
	 * WordPress' clocks live in other time zones on many hosts.
	 */
	public static function databaseNow(): string {
		global $wpdb;
		return (string) $wpdb->get_var( 'SELECT CURRENT_TIMESTAMP' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The rows a mass batch is about to touch, as they stand: the undo snapshot (Selector\UndoLedger).
	 *
	 * @param string[] $hashes
	 * @return array<string,array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updated_at:string}>
	 */
	public function rowsForUndo( array $hashes, string $lang ): array {
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( empty( $hashes ) ) {
			return array();
		}
		global $wpdb;
		$table        = Schema::translations();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		$rows         = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT hash, text, origin, review, locked, ai_model, updated_at FROM {$table} WHERE lang = %s AND context = '' AND hash IN ({$placeholders})", $lang, ...$hashes ), // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['hash'] ] = self::undoRow( $row );
		}
		return $out;
	}

	/**
	 * A row as the undo photographs it (rowsForUndo(), rowForUndo(), linkRow()).
	 *
	 * @param array<string,mixed> $row
	 * @return array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updated_at:string}
	 */
	public static function undoRow( array $row ): array {
		return array(
			'text'       => self::str( $row, 'text' ),
			'origin'     => self::str( $row, 'origin' ),
			'review'     => self::str( $row, 'review' ),
			'locked'     => (bool) $row['locked'],
			'ai_model'   => null === ( $row['ai_model'] ?? null ) ? null : self::str( $row, 'ai_model' ),
			'updated_at' => self::str( $row, 'updated_at' ),
		);
	}

	/**
	 * WHAT AN UNDO PUTS BACK of a row, as one string: two rows alike for the undo print
	 * alike. `updated_at` is not in it, and no row prints ''.
	 *
	 * @param array<string,mixed>|null $row
	 */
	public static function undoPrint( ?array $row ): string {
		return null === $row ? '' : md5( implode( "\0", array( self::str( $row, 'text' ), self::str( $row, 'origin' ), self::str( $row, 'review' ), (int) (bool) $row['locked'], self::str( $row, 'ai_model' ) ) ) );
	}

	/**
	 * THE ROWS STAMPED IN ONE SECOND among these hashes, in one language and any context: hash, context and
	 * undoPrint() — what a run left in the second of its last write (Selector\UndoLedger, THE SAME SECOND).
	 *
	 * @param string[] $hashes
	 * @return list<array{hash:string,context:string,print:string}>
	 */
	public static function printsAt( array $hashes, string $lang, string $at ): array {
		if ( array() === $hashes || '' === $at ) {
			return array();
		}
		global $wpdb;
		$in   = MemoryState::placeholders( count( $hashes ) );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT hash, context, text, origin, review, locked, ai_model FROM ' . Schema::translations() . " WHERE hash IN ({$in}) AND lang = %s AND updated_at = %s", ...array_merge( $hashes, array( $lang, $at ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- the IN list is built of %s above
		return array_map( static fn( array $row ): array => array( 'hash' => (string) $row['hash'], 'context' => (string) $row['context'], 'print' => self::undoPrint( $row ) ), $rows );
	}

	/** The `context` of an undo key's tail (Selector\UndoLedger::split()): a link's `link:<n>` as it is, a slot's, or ''. */
	public static function undoContext( ?string $tail ): string {
		return null !== $tail && null !== Gates::linkMark( $tail ) ? $tail : Gates::slotContext( $tail );
	}

	/**
	 * Put a row's `updated_at` back (PanelRoutes::undo): a row an undo restored reads as
	 * written when its text was, so an older run in the stack still finds it as it left it.
	 */
	/** @param array<string,mixed>|null $expected when given, restamps only if the row still matches (atomic undo) */
	public function restamp( string $hash, string $lang, string $context, string $at, ?array $expected = null ): void {
		global $wpdb;
		$table = Schema::translations();
		if ( null === $expected ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET updated_at = %s WHERE hash = %s AND lang = %s AND context = %s", $at, $hash, $lang, $context ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			return;
		}
		$model = isset( $expected['ai_model'] ) && is_scalar( $expected['ai_model'] ) ? (string) $expected['ai_model'] : '';
		$m_sql = '' === $model ? " AND (ai_model IS NULL OR ai_model = '')" : ' AND ai_model = %s';
		$args  = array(
			$at,
			$hash,
			$lang,
			$context,
			self::str( $expected, 'text' ),
			self::str( $expected, 'origin' ),
			self::str( $expected, 'review' ),
			(int) (bool) ( $expected['locked'] ?? false ),
		);
		if ( '' !== $model ) {
			$args[] = $model;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET updated_at = %s WHERE hash = %s AND lang = %s AND context = %s AND BINARY text = %s AND origin = %s AND review = %s AND locked = %d{$m_sql}", ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * ONE ROW, as rowsForUndo() photographs it — for a SLOT row too.
	 *
	 * @return array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updated_at:string}|null null = no such row
	 */
	public function rowForUndo( string $hash, string $lang, ?string $slot = null ): ?array {
		$context = Gates::slotContext( $slot );
		if ( null !== $slot && '' !== trim( $slot ) && '' === $context ) {
			return null; // a slot too long to be one is never a row of its own
		}
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT text, origin, review, locked, ai_model, updated_at FROM ' . Schema::translations() . ' WHERE hash = %s AND lang = %s AND context = %s', $hash, $lang, $context ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			ARRAY_A
		);
		return is_array( $row ) ? self::undoRow( $row ) : null;
	}

	/**
	 * The SLOT rows among these hashes not yet approved in a language (drafts and `auto`, the set approve's «C»,
	 * Marco 03-10) — hash => the slots.
	 *
	 * @param string[] $hashes
	 * @return array<string,string[]>
	 */
	public function slotDraftsAmong( array $hashes, string $lang ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( array() === $hashes || '' === $lang ) {
			return array();
		}
		global $wpdb;
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		$rows         = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT hash, context FROM ' . Schema::translations() . " WHERE hash IN ({$placeholders}) AND lang = %s AND context LIKE %s AND text <> '' AND review <> '" . TranslationMemory::REVIEW_APPROVED . "'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
				...array_merge( $hashes, array( $lang, $wpdb->esc_like( TranslationMemory::SLOT_PREFIX ) . '%' ) )
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['hash'] ][] = substr( (string) $row['context'], strlen( TranslationMemory::SLOT_PREFIX ) );
		}
		return $out;
	}

	/**
	 * The one query shape both batch readers share: default-context rows for a set
	 * of hashes, folded into hash => lang => whatever $value makes of the row.
	 *
	 * @template T
	 * @param string[]                        $hashes
	 * @param callable(array<string,mixed>):T $value
	 * @return array<string,array<string,T>>
	 */
	private function byHash( array $hashes, string $select, callable $value ): array {
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( empty( $hashes ) ) {
			return array();
		}
		global $wpdb;
		$table        = Schema::translations();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		$rows         = (array) $wpdb->get_results(
			$wpdb->prepare( "{$select} FROM {$table} WHERE hash IN ({$placeholders}) AND context = ''", ...$hashes ), // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['hash'] ][ (string) $row['lang'] ] = $value( $row );
		}
		return $out;
	}

	/**
	 * The text a language's profile is learned from (Detect\SiteProfiles): the site's own writing, newest first,
	 * at least MIN_CHARS long.
	 *
	 * @return list<string>
	 */
	public function profileTexts( string $lang, bool $is_default, int $limit = 3000 ): array {
		global $wpdb;
		$strings      = Schema::strings();
		$translations = Schema::translations();
		$limit        = max( 1, $limit );
		if ( $is_default ) {
			$sql = $wpdb->prepare(
				"SELECT s.source_text FROM {$strings} s WHERE CHAR_LENGTH(s.source_text) >= %d AND NOT EXISTS ( SELECT 1 FROM {$translations} t WHERE t.hash = s.hash AND t.context = '' AND t.text = s.source_text ) ORDER BY s.updated_at DESC LIMIT %d",
				TranslationMemory::PROFILE_MIN_CHARS,
				$limit
			);
		} else {
			$sql = $wpdb->prepare(
				"SELECT text FROM {$translations} WHERE lang = %s AND context = '' AND CHAR_LENGTH(text) >= %d AND " . MemoryState::approvedSql() . ' ORDER BY updated_at DESC LIMIT %d',
				$lang,
				TranslationMemory::PROFILE_MIN_CHARS,
				$limit
			);
		}
		return array_map( 'strval', (array) $wpdb->get_col( $sql ) );
	}

	/**
	 * Recent human-approved prose pairs for few-shot AI style matching (0.15.4).
	 *
	 * @param  string[] $exclude_hashes
	 * @return list<array{source:string,translation:string}>
	 */
	public function humanExamples( string $lang, array $exclude_hashes = array(), int $limit = 8 ): array {
		global $wpdb;
		$strings      = Schema::strings();
		$translations = Schema::translations();
		$limit        = max( 1, min( 16, $limit ) );
		$sql          = $wpdb->prepare(
			"SELECT t.hash, s.source_text, t.text FROM {$translations} t INNER JOIN {$strings} s ON s.hash = t.hash WHERE t.lang = %s AND t.context = '' AND t.origin = %s AND t.review = %s AND CHAR_LENGTH(s.source_text) BETWEEN 15 AND 180 AND CHAR_LENGTH(t.text) BETWEEN 15 AND 220 AND t.text <> s.source_text ORDER BY t.updated_at DESC LIMIT %d",
			$lang,
			TranslationMemory::ORIGIN_HUMAN,
			TranslationMemory::REVIEW_APPROVED,
			$limit * 3
		);
		$skip = array_flip( array_map( 'strval', $exclude_hashes ) );
		$out  = array();
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $row ) {
			if ( ! is_array( $row ) || isset( $skip[ (string) ( $row['hash'] ?? '' ) ] ) ) {
				continue;
			}
			$src = trim( (string) ( $row['source_text'] ?? '' ) );
			$tr  = trim( (string) ( $row['text'] ?? '' ) );
			if ( '' === $src || '' === $tr || $src === $tr || str_contains( $src, '<' ) || str_contains( $tr, '<' ) || str_contains( $src, "\u{27E6}" ) || str_contains( $src, '%%' ) ) {
				continue;
			}
			$out[] = array( 'source' => $src, 'translation' => $tr );
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Every translation grouped by language (for export).
	 *
	 * @return array<string,array<string,string>> lang => (hash => text)
	 */
	public function allTranslationsByLang(): array {
		global $wpdb;
		$table = Schema::translations();
		$rows  = (array) $wpdb->get_results( "SELECT hash, lang, text FROM {$table} WHERE context = ''", ARRAY_A );
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ $row['lang'] ][ $row['hash'] ] = (string) $row['text'];
		}
		return $out;
	}

	public function isTranslationLocked( string $hash, string $lang, ?string $slot = null ): bool {
		global $wpdb;
		$table = Schema::translations();
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT locked FROM {$table} WHERE hash = %s AND lang = %s AND context = %s",
				$hash,
				$lang,
				Gates::slotContext( $slot )
			)
		);
	}

	/**
	 * Which of these hashes hold a LOCKED translation in this language — asked once for a whole batch, because the
	 * force verbs work on sets and a question per hash inside a loop is the N+1 this codebase keeps writing down.
	 *
	 * @param string[] $hashes
	 * @return string[]
	 */
	public function lockedTranslationHashes( array $hashes, string $lang ): array {
		global $wpdb;
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( array() === $hashes ) {
			return array();
		}
		$table  = Schema::translations();
		$in     = MemoryState::placeholders( count( $hashes ) );
		$params = array_merge( $hashes, array( $lang ) );
		return array_map(
			'strval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
					"SELECT hash FROM {$table} WHERE hash IN ({$in}) AND lang = %s AND context = '' AND locked = 1",
					...$params
				)
			)
		);
	}

	/**
	 * Every slot translation (`slot:<path>` context), grouped by language and hash, with meta. A separate reader:
	 * the exports above are «one text per hash», this is several per hash.
	 *
	 * @return array<string,array<string,array<string,array{text:string,origin:string,review:string,locked:int}>>> lang => hash => slot => row
	 */
	public function allSlotTranslationsByLang(): array {
		global $wpdb;
		$table = Schema::translations();
		$rows  = (array) $wpdb->get_results( "SELECT hash, lang, context, text, origin, review, locked FROM {$table} WHERE context <> ''", ARRAY_A );
		$out   = array();
		foreach ( $rows as $row ) {
			$context = (string) $row['context'];
			if ( ! str_starts_with( $context, TranslationMemory::SLOT_PREFIX ) ) {
				continue;
			}
			$slot = substr( $context, strlen( TranslationMemory::SLOT_PREFIX ) );
			$out[ (string) $row['lang'] ][ (string) $row['hash'] ][ $slot ] = array(
				'text'   => (string) $row['text'],
				'origin' => (string) $row['origin'],
				'review' => (string) $row['review'],
				'locked' => ( (int) $row['locked'] ) ? 1 : 0,
			);
		}
		return $out;
	}

	/**
	 * Origin + review for every translation, grouped by language — rides along the JSON export so a dump →
	 * re-import round-trip keeps approved rows approved instead of downgrading everything to draft.
	 *
	 * @return array<string,array<string,array{origin:string,review:string,locked:int,model?:string}>> lang => (hash => meta)
	 */
	public function allTranslationMetaByLang(): array {
		global $wpdb;
		$table = Schema::translations();
		$rows  = (array) $wpdb->get_results( "SELECT hash, lang, origin, review, locked, ai_model FROM {$table} WHERE context = ''", ARRAY_A );
		$out   = array();
		foreach ( $rows as $row ) {
			$meta = array(
				'origin' => (string) $row['origin'],
				'review' => (string) $row['review'],
				// IT TRAVELS. The beta → 1.0 path is export → clean install → import,
				// and a protection that did not survive it would be dropped at exactly
				// the moment the site is rebuilt — the moment its owner is least able
				// to notice. Only when set, so a file stays readable and an older one
				// still means «not locked».
				'locked' => ( (int) $row['locked'] ) ? 1 : 0,
			);
			// …and which machine wrote it, when one did (model name or MODEL_MCP). Only our JSON
			// dump carries it (XLIFF and CSV have no field); only when set.
			if ( null !== $row['ai_model'] && '' !== (string) $row['ai_model'] ) {
				$meta['model'] = (string) $row['ai_model'];
			}
			$out[ (string) $row['lang'] ][ (string) $row['hash'] ] = $meta;
		}
		return $out;
	}

	/**
	 * Stored-translation count per language — feeds the exchange export table. Counts every row regardless of
	 * review status (a freshly imported, not-yet reviewed string still exists in the memory).
	 *
	 * @return array<string,int> lang => count
	 */
	public function countsByLang(): array {
		global $wpdb;
		$table = Schema::translations();
		// EVERY row, slots included. The number under this count is printed beside
		// «the full memory is every string in every language», and while it filtered
		// by context it agreed with an export that was itself blind to slots: two
		// numbers wrong in the same direction read as one number right. The count and
		// the file move together or they part again.
		$rows  = (array) $wpdb->get_results( "SELECT lang, COUNT(*) AS n FROM {$table} GROUP BY lang", ARRAY_A );
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['lang'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * The overrides a hash carries for one slot: lang => text, empty when the slot inherits.
	 *
	 * @return array<string,string> lang => override text
	 */
	public function slotTranslationsFor( string $hash, string $slot ): array {
		$context = Gates::slotContext( $slot );
		if ( '' === $context ) {
			return array();
		}
		global $wpdb;
		$table = Schema::translations();
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT lang, text FROM {$table} WHERE hash = %s AND context = %s", $hash, $context ),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['lang'] ] = (string) $row['text'];
		}
		return $out;
	}

	/** @return array<string,string> */
	public function translationsFor( string $hash ): array {
		global $wpdb;
		$table = Schema::translations();
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT lang, text FROM {$table} WHERE hash = %s AND context = ''", $hash ),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['lang'] ] = (string) $row['text'];
		}
		return $out;
	}

	/** @param array<string,mixed> $row */
	private static function str( array $row, string $key ): string {
		$v = $row[ $key ] ?? '';
		return is_scalar( $v ) ? (string) $v : '';
	}

	/** @param array<string,mixed> $row */
	private static function num( array $row, string $key ): int {
		$v = $row[ $key ] ?? 0;
		return is_numeric( $v ) ? (int) $v : 0;
	}

	/**
	 * Per-language origin + review for a hash, for the editor's "AI / pending" markers. Kept separate from
	 * translationsFor() so the text map stays a plain lang => string the panel already consumes.
	 *
	 * @return array<string,array{origin:string,review:string,locked:bool,model:string,updatedAt:string}>
	 */
	public function translationMetaFor( string $hash, string $slot = '' ): array {
		global $wpdb;
		$table = Schema::translations();
		// One answerer for «who wrote this translation, and is it approved», across both
		// axes: a slot row reports its own meta, never the default row's.
		$context = '' === $slot ? '' : Gates::slotContext( $slot );
		// `updated_at` rides along: when a translation was written is half of «who wrote it».
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT lang, origin, review, locked, ai_model, updated_at, updated_by FROM {$table} WHERE hash = %s AND context = %s", $hash, $context ),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ $row['lang'] ] = self::metaRow( $row );
		}
		return $out;
	}

	/**
	 * slotTranslationsFor() and translationMetaFor() for every slot row of an item at once, in one read: hash =>
	 * path => overrides and meta, empty where the slot inherits.
	 *
	 * @param array<string,string[]> $slots hash => the field paths it is read from
	 * @return array<string,array<string,array{translations:array<string,string>,meta:array<string,array<string,mixed>>}>>
	 */
	public function slotRowsFor( array $slots ): array {
		$asked    = array();
		$contexts = array();
		foreach ( $slots as $hash => $paths ) {
			foreach ( (array) $paths as $path ) {
				$context = Gates::slotContext( (string) $path );
				if ( '' !== $context ) {
					$asked[ (string) $hash ][ $context ][] = (string) $path;
					$contexts[ $context ]                  = true;
				}
			}
		}
		if ( array() === $asked ) {
			return array();
		}
		global $wpdb;
		$table  = Schema::translations();
		$hashes = array_map( 'strval', array_keys( $asked ) );
		$in_h   = MemoryState::placeholders( count( $hashes ) );
		$in_c   = MemoryState::placeholders( count( $contexts ) );
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT hash, context, lang, text, origin, review, locked, ai_model, updated_at, updated_by FROM {$table} WHERE hash IN ({$in_h}) AND context IN ({$in_c}) ORDER BY hash, lang", ...array_merge( $hashes, array_map( 'strval', array_keys( $contexts ) ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- one %s per hash and per context
		$out    = array();
		foreach ( $rows as $row ) {
			foreach ( $asked[ (string) $row['hash'] ][ (string) $row['context'] ] ?? array() as $path ) {
				$out[ (string) $row['hash'] ][ $path ]['translations'][ (string) $row['lang'] ] = (string) $row['text'];
				$out[ (string) $row['hash'] ][ $path ]['meta'][ (string) $row['lang'] ]         = self::metaRow( $row );
			}
		}
		return $out;
	}

	/**
	 * Every `post:<id>` and `post:<id>:*` override text for `$hashes` in `$lang` (PrintedPage), what is served apart from the drafts.
	 *
	 * @param string[] $hashes
	 * @return array<string,array{served?:list<string>,drafts?:list<string>}> hash => texts
	 */
	public function postSlotTexts( array $hashes, int $post_id, string $lang ): array {
		if ( array() === $hashes || $post_id <= 0 || '' === $lang ) {
			return array();
		}
		global $wpdb;
		$table = Schema::translations();
		$in_h  = MemoryState::placeholders( count( $hashes ) );
		$base  = TranslationMemory::SLOT_PREFIX . 'post:' . $post_id;
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT hash, text, ( 1 = 1" . MemoryState::servingSql() . " ) AS served FROM {$table} WHERE hash IN ({$in_h}) AND lang = %s AND ( context = %s OR context LIKE %s )", ...array_merge( array_values( $hashes ), array( $lang, $base, $base . ':%' ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['hash'] ][ empty( $row['served'] ) ? 'drafts' : 'served' ][] = (string) $row['text'];
		}
		return $out;
	}

	/**
	 * Foreign `written_in` string hashes that have a served translation into `$default_lang`,
	 * scoped deterministically to `$post_id` (+ globals) when positive, or globals when 0.
	 *
	 * @return string[]
	 */
	public function foreignHashesForDefault( string $default_lang, int $post_id = 0 ): array {
		if ( '' === $default_lang || ! Schema::has( Schema::WRITTEN_IN_SINCE ) ) {
			return array();
		}
		global $wpdb;
		$s       = Schema::strings();
		$tr      = Schema::translations();
		$ctx_sql = MemoryState::defaultSql( 't.context' );
		$srv_sql = MemoryState::servingSql( 't' );
		if ( $post_id > 0 ) {
			$sp  = Schema::stringPost();
			$sql = $wpdb->prepare(
				"( SELECT s.hash AS hash FROM {$s} s JOIN {$tr} t ON t.hash = s.hash AND t.lang = %s AND {$ctx_sql} WHERE s.is_global = 1 AND s.written_in <> '' AND s.written_in <> %s{$srv_sql} )
				 UNION
				 ( SELECT s.hash AS hash FROM {$sp} sp JOIN {$s} s ON s.hash = sp.hash JOIN {$tr} t ON t.hash = s.hash AND t.lang = %s AND {$ctx_sql} WHERE sp.post_id = %d AND s.written_in <> '' AND s.written_in <> %s{$srv_sql} )
				 ORDER BY hash ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$default_lang,
				$default_lang,
				$default_lang,
				$post_id,
				$default_lang
			);
			return array_map( 'strval', (array) $wpdb->get_col( $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		}
		return array_map(
			'strval',
			(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT DISTINCT s.hash FROM {$s} s JOIN {$tr} t ON t.hash = s.hash AND t.lang = %s AND {$ctx_sql} WHERE s.is_global = 1 AND s.written_in <> '' AND s.written_in <> %s{$srv_sql} ORDER BY s.hash ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$default_lang,
					$default_lang
				)
			)
		);
	}
}
