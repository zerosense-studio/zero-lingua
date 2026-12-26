<?php
/**
 * Approved translations that no longer fit their source's markup (withSourceTags() refuses them,
 * so the page silently serves the source): once, in the re-collect pass after the identity
 * re-key, each is copied into the set-aside store (verified), put to draft and counted in
 * wp-admin (Admin\IdentityNotice). Only rows written before the scan began; done for good once
 * read. Resumable by a (hash, language, slot) cursor; copy and draft are idempotent.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\TranslationRows;
use ZeroLingua\Store\SetAside;

final class MarkupSetAside {

	/** Translation rows read per query. */
	private const CHUNK = 200;

	public function __construct( private readonly TranslationMemory $tm ) {}

	/**
	 * Does this stored translation still fit its source's markup? The serve path's own
	 * question (InlineHtml::withSourceTags, with the row's `mark_order`), asked of the
	 * stored source — pure.
	 */
	public static function fits( string $source_text, string $text, ?string $mark_order ): bool {
		return null !== InlineHtml::withSourceTags( $source_text, $text, InlineHtml::parseOrder( $mark_order ) );
	}

	/** fits(), and over a source with no tag none of its own: some builders refuse one, others print it raw. */
	public static function serves( string $source, string $text, ?string $mark_order = null ): bool {
		return self::fits( $source, $text, $mark_order ) && ( InlineHtml::hasTags( $source ) || InlineHtml::namesSurvive( $source, $text ) );
	}

	/**
	 * Set aside and draft what does not fit, chunk by chunk, until the scan is done or the
	 * deadline passes. At least one chunk runs whatever the deadline. True when the scan is
	 * done — now or in an earlier run.
	 */
	public function run( float $deadline ): bool {
		$state = self::state();
		if ( $state['done'] ) {
			return true;
		}
		if ( '' === $state['started'] ) {
			$now = TranslationRows::databaseNow();
			if ( '' === $now ) {
				// No clock, no line between the past and what a clamped writer wrote. Thrown, so
				// the pass counts a failed attempt and gives the step up after its tries rather
				// than asking again on every run for ever.
				throw new \RuntimeException( 'the database clock could not be read, so the rows written before this scan cannot be told apart' );
			}
			$state = self::save( array( 'started' => $now ) );
		}
		do {
			$rows    = $this->tm->rekeys()->unfitCandidates( $state['after'], $state['started'], self::CHUNK );
			$unfit   = array();
			$entries = array();
			foreach ( $rows as $row ) {
				$text = self::str( $row, 'text' );
				if ( self::fits( self::str( $row, 'source_text' ), $text, isset( $row['mark_order'] ) ? self::str( $row, 'mark_order' ) : null ) ) {
					continue;
				}
				$hash      = self::str( $row, 'hash' );
				$entry     = SetAside::setAsideEntry( $row, $hash, $hash, $text ) + array( 'why' => TranslationMemory::SET_ASIDE_MARKUP );
				$entries[] = $entry;
				$unfit[]   = array( $row, self::str( $entry, 'name' ) );
			}
			$stored  = array() === $entries ? array() : $this->tm->setAside()->storeSetAside( $entries, 'Translations that no longer fit their markup', 'those rows stay approved and keep serving the source, as before' );
			$drafted = 0;
			foreach ( $unfit as [ $row, $name ] ) {
				// THE COPY FIRST, AND VERIFIED: a row whose text is not in the store is not drafted.
				if ( isset( $stored[ $name ] ) && $this->tm->rekeys()->draftUnfit( $row ) ) {
					++$drafted;
				}
			}
			$last  = array() === $rows ? null : $rows[ count( $rows ) - 1 ];
			$done  = count( $rows ) < self::CHUNK;
			$state = self::save(
				array(
					'after' => null === $last ? $state['after'] : array( self::str( $last, 'hash' ), self::str( $last, 'lang' ), self::str( $last, 'context' ) ),
					'count' => $state['count'] + $drafted,
					'done'  => $done,
				)
			);
			if ( $drafted > 0 ) {
				error_log( sprintf( '[ZeroLingua] %d approved translation(s) no longer fit their source\'s markup: each is set aside as it was and put to draft for review (wp zero-lingua set-aside list).', $drafted ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a paragraph that stopped being served needs saying.
				IdentityRekey::refreshSummary( $this->tm );
			}
			if ( $done ) {
				return true;
			}
		} while ( microtime( true ) < $deadline );
		return false;
	}

	/** @param array<string,mixed> $row */
	private static function str( array $row, string $key ): string {
		$v = $row[ $key ] ?? '';
		return is_scalar( $v ) ? (string) $v : '';
	}

	/** How many translations the scan set aside and drafted, over all its runs. */
	public static function count(): int {
		return self::state()['count'];
	}

	/** Has the scan read every row it was ever going to? */
	public static function done(): bool {
		return self::state()['done'];
	}

	/** @return array{started:string,after:array{0:string,1:string,2:string},count:int,done:bool} */
	private static function state(): array {
		$state = get_option( Persisted::MARKUP_ASIDE, array() );
		$state = is_array( $state ) ? $state : array();
		$after = is_array( $state['after'] ?? null ) ? array_values( $state['after'] ) : array();
		return array(
			// When the scan began, in the database's clock: the rows written before it are the past.
			'started' => is_string( $state['started'] ?? null ) ? $state['started'] : '',
			// The (hash, language, slot) of the last row read.
			'after'   => array( (string) ( $after[0] ?? '' ), (string) ( $after[1] ?? '' ), (string) ( $after[2] ?? '' ) ),
			'count'   => (int) ( $state['count'] ?? 0 ),
			'done'    => ! empty( $state['done'] ),
		);
	}

	/**
	 * @param array<string,mixed> $changes
	 * @return array{started:string,after:array{0:string,1:string,2:string},count:int,done:bool}
	 */
	private static function save( array $changes ): array {
		update_option( Persisted::MARKUP_ASIDE, array_merge( self::state(), $changes ), false );
		return self::state();
	}
}
