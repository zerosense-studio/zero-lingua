<?php
/**
 * Role-swap undo and half-way rollback over Store\WriteLog entries.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\Lang\Context;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\WriteLog;
use ZeroLingua\Translate\IdentityRekey;

final class RoleSwapUndo {

	/**
	 * @param \Closure(int,string,array<string,string>):bool $write_term
	 * @param \Closure(int,array<string,string>):bool        $write_fields
	 * @param \Closure(string,int):void                      $recollect
	 * @param \Closure(string,int):void                      $purge
	 */
	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly WriteLog $log,
		private readonly Context $context,
		private readonly \Closure $write_term,
		private readonly \Closure $write_fields,
		private readonly \Closure $recollect,
		private readonly \Closure $purge
	) {}

	/**
	 * Undo a swap run while the object is what the swap left.
	 *
	 * @param \Closure(bool):void $set_undoing
	 * @return array{ok:bool,why:string,restored:int,post:int,kind:string,id:int}
	 */
	public function undo( string $run, \Closure $set_undoing ): array {
		$out     = array(
			'ok'       => false,
			'why'      => '',
			'restored' => 0,
			'post'     => 0,
			'kind'     => '',
			'id'       => 0,
		);
		$entries = $this->entries( $run );
		if ( array() === $entries ) {
			return array( 'why' => sprintf( 'the write log has no run %s', $run ) ) + $out;
		}
		$final = null;
		foreach ( $entries as $entry ) {
			if ( RoleSwap::STEP === $entry['step'] && 'fingerprint' === $entry['target'] ) {
				$final = $entry;
				break;
			}
		}
		if ( null === $final ) {
			return array( 'why' => sprintf( 'run %s is not a finished role swap', $run ) ) + $out;
		}
		[ $kind, $id ] = self::refOf( $final['ref'] );
		$noun          = SwapPlan::KIND_TERM === $kind ? 'term' : 'post';
		$out           = array(
			'kind' => $kind,
			'id'   => $id,
			'post' => SwapPlan::KIND_TERM === $kind ? 0 : $id,
		) + $out;
		$object        = SwapPlan::KIND_TERM === $kind ? SwapSources::term( $id ) : get_post( $id );
		if ( ! is_object( $object ) ) {
			return array( 'why' => sprintf( '%s %d is gone', $noun, $id ) ) + $out;
		}
		$expected = is_string( $final['after'] ) ? $final['after'] : '';
		if ( SwapPlan::fingerprintOf( $kind, $object ) !== $expected ) {
			return array(
				'why' => sprintf( '%s %d was edited after the swap, and undoing it would throw that edit away; the text it had before the swap is in its WordPress revisions', $noun, $id ),
			) + $out;
		}
		$set_undoing( true );
		$restored = $this->restore( $entries, $kind, $id );
		$set_undoing( false );
		if ( null === $restored ) {
			return array( 'why' => sprintf( 'WordPress did not store the %s as it was; the run is kept, try again', $noun ) ) + $out;
		}
		$this->log->forgetRun( $run );
		return array(
			'ok'       => true,
			'restored' => $restored,
		) + $out;
	}

	/** A run that stopped half way, put back without asking for a final fingerprint it never wrote. */
	public function rollback( string $run, string $kind, int $id ): void {
		if ( null !== $this->restore( $this->entries( $run ), $kind, $id ) ) {
			$this->log->forgetRun( $run );
		}
	}

	/** @return array{0:string,1:int} */
	private static function refOf( string $ref ): array {
		$parts = explode( '|', $ref, 2 );
		return isset( $parts[1] )
			? array( SwapPlan::KIND_TERM === $parts[0] ? SwapPlan::KIND_TERM : SwapPlan::KIND_POST, (int) $parts[1] )
			: array( SwapPlan::KIND_POST, (int) $parts[0] );
	}

	/**
	 * @return list<array{id:int,step:string,target:string,ref:string,before:mixed,after:mixed}>
	 */
	private function entries( string $run ): array {
		$all   = array();
		$below = 0;
		do {
			$page = $this->log->entries( $run, 200, $below );
			$all  = array_merge( $all, $page );
			if ( array() !== $page ) {
				$below = (int) end( $page )['id'];
			}
		} while ( 200 === count( $page ) );
		return $all;
	}

	/**
	 * Every logged value back, newest first; the post's own fields last, in one write.
	 *
	 * @param list<array{id:int,step:string,target:string,ref:string,before:mixed,after:mixed}> $entries
	 * @return int|null how many entries were put back; null when the object could not be written
	 */
	private function restore( array $entries, string $kind, int $id ): ?int {
		$term   = SwapPlan::KIND_TERM === $kind ? SwapSources::term( $id ) : null;
		$fields = array();
		$n      = 0;
		$asides = false;
		foreach ( $entries as $entry ) {
			if ( RoleSwap::STEP !== $entry['step'] ) {
				continue;
			}
			$before = $entry['before'];
			switch ( $entry['target'] ) {
				case 'translation':
					[ $hash, $lang ] = explode( '|', $entry['ref'], 2 );
					// Only over the row the swap left, written or created: a person's edit since then stays (B7, R2-10).
					$now   = $this->tm->rows()->rowForUndo( $hash, $lang );
					$after = is_array( $entry['after'] ) ? $entry['after'] : array();
					if ( null === $now || $now['text'] !== ( $after['text'] ?? null ) || $now['origin'] !== ( $after['origin'] ?? null ) ) {
						continue 2;
					}
					if ( null === $before ) {
						$this->tm->writer()->deleteTranslation( $hash, $lang, null, $now );
					} elseif ( is_array( $before ) ) {
						$text     = is_string( $before['text'] ?? null ) ? $before['text'] : '';
						$origin   = is_string( $before['origin'] ?? null ) ? $before['origin'] : TranslationMemory::ORIGIN_HUMAN;
						$review   = is_string( $before['review'] ?? null ) ? $before['review'] : TranslationMemory::REVIEW_DRAFT;
						$ai_model = is_string( $before['ai_model'] ?? null ) ? $before['ai_model'] : null;
						if ( $this->tm->writer()->setTranslation( $hash, $lang, $text, $origin, $review, $ai_model, null, TranslationMemory::WRITE_IF_SAME, $now ) ) {
							$this->tm->writer()->setTranslationLocked( $hash, $lang, ! empty( $before['locked'] ) );
						}
					}
					break;
				case 'set_aside':
					delete_option( $entry['ref'] );
					$asides = true;
					break;
				case 'postmeta':
					[ $post_id, $key ] = explode( '|', $entry['ref'], 2 );
					null === $before ? delete_post_meta( (int) $post_id, $key ) : update_post_meta( (int) $post_id, $key, self::slash( $before ) );
					break;
				case 'termmeta':
					[ $term_id, $key ] = explode( '|', $entry['ref'], 2 );
					null === $before ? delete_term_meta( (int) $term_id, $key ) : update_term_meta( (int) $term_id, $key, self::slash( $before ) );
					break;
				case 'postmeta' . RoleSwap::ROW:
				case 'termmeta' . RoleSwap::ROW:
					[ $object_id, $key ] = RoleSwap::rowRef( $entry['ref'] );
					'postmeta' . RoleSwap::ROW === $entry['target']
						? update_post_meta( $object_id, $key, self::slash( $before ), $entry['after'] )
						: update_term_meta( $object_id, $key, self::slash( $before ), $entry['after'] );
					break;
				case 'post':
				case 'term':
					[ , $field ]      = explode( '|', $entry['ref'], 2 );
					$fields[ $field ] = is_scalar( $before ) ? (string) $before : '';
					break;
				default:
					continue 2;
			}
			++$n;
		}
		$taxonomy = null !== $term ? $term->taxonomy : '';
		$write    = null !== $term
			? fn(): bool => ( $this->write_term )( $id, $taxonomy, $fields )
			: fn(): bool => ( $this->write_fields )( $id, $fields );
		if ( array() !== $fields && ! $this->context->atSource( $write ) ) {
			return null;
		}
		( $this->recollect )( $kind, $id );
		( $this->purge )( $kind, $id );
		if ( $asides ) {
			IdentityRekey::refreshSummary( $this->tm );
		}
		return $n;
	}

	private static function slash( mixed $value ): mixed {
		return is_array( $value ) || is_string( $value ) ? wp_slash( $value ) : $value;
	}
}
