<?php
/**
 * What a role swap writes in the memory, decided before a row is written.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\SetAside;
use ZeroLingua\Store\Rekey;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\TranslationWrite;

/**
 * The pure decisions of Detect\RoleSwap over the memory: what each unit's rows become at the
 * new key (memoryWrites()), whose row there is kept (protects()), and the stored rows in the
 * shape they are decided on (rows()). No database and no WordPress: RoleSwap reads the rows,
 * asks here, and writes what comes back.
 */
final class SwapMemory {

	/**
	 * What the memory becomes, decided before a row is written. Pure.
	 *
	 * @param list<array{old:string,new:string,text:string}>                                                    $pairs
	 * @param array<string,array<string,array{text:string,origin:string,review:string,locked:bool,ai_model:?string}>> $rows hash => lang => row, as stored before the swap
	 * @param array<string,string>                                                                               $sources new key => its stored source (sourcesForHashes())
	 * @return list<array{pair:int,op:string,hash:string,lang:string,before:?array<string,mixed>,after:?array<string,mixed>,entry:?array<string,mixed>}> op: write | copy | aside | refused
	 */
	public static function memoryWrites( array $pairs, array $rows, string $from, string $default, string $origin, array $sources = array() ): array {
		$refuses = static fn( string $hash, string $text ): bool => isset( $sources[ $hash ] ) && null !== TranslationWrite::guardText( TranslationWrite::verdicts( $sources[ $hash ], $text ) );
		$ops = array();
		foreach ( $pairs as $i => $pair ) {
			$old  = (string) $pair['old'];
			$new  = (string) $pair['new'];
			$ours = array(
				'text'     => (string) $pair['text'],
				'origin'   => $origin,
				'review'   => TranslationMemory::REVIEW_APPROVED,
				'locked'   => true,
				'ai_model' => null,
			);
			$there = $rows[ $new ][ $from ] ?? null;
			if ( $refuses( $new, $ours['text'] ) || ( null !== $there && ! Hasher::sameIdentity( (string) $there['text'], $ours['text'] ) && self::protects( $there ) ) ) {
				$ops[] = array(
					'pair'   => $i,
					'op'     => 'aside',
					'hash'   => $new,
					'lang'   => $from,
					'before' => null,
					'after'  => null,
					'entry'  => SetAside::setAsideEntry(
						array(
							'lang'       => $from,
							'context'    => '',
							'text'       => $ours['text'],
							'origin'     => $origin,
							'review'     => TranslationMemory::REVIEW_DRAFT,
							'locked'     => 0,
							'updated_at' => gmdate( 'Y-m-d H:i:s' ),
							'updated_by' => null,
						),
						$old,
						$new,
						(string) ( $there['text'] ?? '' )
					),
				);
			} elseif ( null === $there || array_diff_key( $there, array( 'updated_at' => 1 ) ) !== $ours ) {
				$ops[]                  = array(
					'pair'   => $i,
					'op'     => 'write',
					'hash'   => $new,
					'lang'   => $from,
					'before' => $there,
					'after'  => $ours,
					'entry'  => null,
				);
				$rows[ $new ][ $from ] = $ours;
			}
			foreach ( $rows[ $old ] ?? array() as $lang => $row ) {
				$lang = (string) $lang;
				if ( $lang === $from || $lang === $default || isset( $rows[ $new ][ $lang ] ) ) {
					continue;
				}
				$refused               = $refuses( $new, (string) $row['text'] );
				$ops[]                 = array(
					'pair'   => $i,
					'op'     => $refused ? 'refused' : 'copy',
					'hash'   => $new,
					'lang'   => $lang,
					'before' => null,
					'after'  => $refused ? null : $row,
					'entry'  => null,
				);
				if ( ! $refused ) {
					$rows[ $new ][ $lang ] = $row;
				}
			}
		}
		return $ops;
	}

	/**
	 * Is an L row already at the new key somebody's to keep? Locked, or not an unapproved
	 * model draft (Rekey::keepsLoser(): a person's or a file's text, or an approved one).
	 *
	 * @param array<string,mixed> $row
	 */
	public static function protects( array $row ): bool {
		return ! empty( $row['locked'] ) || Rekey::keepsLoser( $row );
	}

	/**
	 * translationsForHashes() and translationMetaForHashes() as rowForUndo()-shaped rows.
	 *
	 * @param array<string,array<string,string>>              $texts
	 * @param array<string,array<string,array<string,mixed>>> $meta
	 * @return array<string,array<string,array{text:string,origin:string,review:string,locked:bool,ai_model:?string,updated_at:string}>>
	 */
	public static function rows( array $texts, array $meta ): array {
		$out = array();
		foreach ( $texts as $hash => $langs ) {
			foreach ( $langs as $lang => $text ) {
				$m                    = (array) ( $meta[ $hash ][ $lang ] ?? array() );
				$str                  = static fn( string $k, string $d = '' ): string => isset( $m[ $k ] ) && is_scalar( $m[ $k ] ) ? (string) $m[ $k ] : $d;
				$model                = $str( 'model' );
				$out[ $hash ][ $lang ] = array(
					'text'       => (string) $text,
					'origin'     => $str( 'origin', TranslationMemory::ORIGIN_HUMAN ),
					'review'     => $str( 'review', TranslationMemory::REVIEW_DRAFT ),
					'locked'     => ! empty( $m['locked'] ),
					'ai_model'   => '' === $model ? null : $model,
					// The stamp WRITE_IF_SAME asks the row to still carry (L25352).
					'updated_at' => $str( 'updatedAt' ),
				);
			}
		}
		return $out;
	}
}
