<?php
/**
 * Which document a resync rescans: the builder's id is vouched by nothing, so resolve() maps
 * it (≤0 → 400; retired id → its canonical post via Store\IdAliases; revision → its post;
 * else itself), then asks `edit_post` of that document, granting nothing more. A refusal names
 * the document only to a caller who may see it (`read_post` or `manage_options`); others get
 * one 403 echoing their id. Pure, four callables (tests/unit/ResyncTargetTest.php).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

final class ResyncTarget {

	/** The builder sent no id (0 or less). 400. */
	public const NO_DOCUMENT = 'zl_resync_no_document';

	/** No post behind the id, nor behind what it stands for. 404. */
	public const MISSING = 'zl_resync_missing';

	/**
	 * `edit_post` refused — and, to a caller who may not see the document, a missing one too.
	 * WordPress' own code for its bare refusal, so anything keyed on it (a client, a log)
	 * reads this one the same: only the message differs.
	 */
	public const FORBIDDEN = 'rest_forbidden';

	/** The id was retired: its canonical post was rescanned. */
	public const VIA_ALIAS = 'alias';

	/** The id was a revision or an autosave: its post was rescanned. */
	public const VIA_REVISION = 'revision';

	/**
	 * @param int                 $asked        The id the builder sent.
	 * @param callable(int):mixed $post_of      get_post(): the post, or null.
	 * @param callable(int):int   $canonical_of The id a retired id stands for; the id itself when none.
	 * @param callable(int):bool  $can_edit     current_user_can( 'edit_post', $id ).
	 * @param callable(int):bool  $may_see      Whether the caller may be told what document $id is:
	 *                                          manage_options, or current_user_can( 'read_post', $id ).
	 * @return array{id:int,asked:int,via:string}|array{refuse:string,status:int,message:string}
	 */
	public static function resolve( int $asked, callable $post_of, callable $canonical_of, callable $can_edit, callable $may_see ): array {
		if ( $asked <= 0 ) {
			return self::refuse(
				self::NO_DOCUMENT,
				400,
				/* translators: %d is the post id the builder sent (0 when it sent none). */
				sprintf( __( 'The builder sent no document to rescan (post #%d). Open a page, a template or a component, then try again.', 'zero-lingua' ), $asked )
			);
		}

		$id   = $asked;
		$via  = '';
		$post = $post_of( $asked );
		if ( ! is_object( $post ) ) {
			$canonical = $canonical_of( $asked );
			if ( $canonical <= 0 || $canonical === $asked ) {
				return self::told(
					$may_see,
					$asked,
					$asked,
					self::refuse(
						self::MISSING,
						404,
						/* translators: %d is the post id the builder sent. */
						sprintf( __( 'Document #%d does not exist: it was deleted, or the builder holds an id that is not a post. Reload the builder.', 'zero-lingua' ), $asked )
					)
				);
			}
			$post = $post_of( $canonical );
			if ( ! is_object( $post ) ) {
				return self::told(
					$may_see,
					$canonical,
					$asked,
					self::refuse(
						self::MISSING,
						404,
						/* translators: 1: the post id the builder sent, 2: the post it was merged into. */
						sprintf( __( 'Document #%1$d was merged into #%2$d, which does not exist any more.', 'zero-lingua' ), $asked, $canonical )
					)
				);
			}
			$id  = $canonical;
			$via = self::VIA_ALIAS;
		}

		if ( 'revision' === (string) ( $post->post_type ?? '' ) ) {
			$parent = (int) ( $post->post_parent ?? 0 );
			$post   = $parent > 0 ? $post_of( $parent ) : null;
			if ( ! is_object( $post ) ) {
				return self::told(
					$may_see,
					$parent,
					$asked,
					self::refuse(
						self::MISSING,
						404,
						/* translators: 1: the post id the builder sent, 2: the post it is a revision of. */
						sprintf( __( 'Document #%1$d is a revision of #%2$d, which does not exist any more.', 'zero-lingua' ), $id, $parent )
					)
				);
			}
			$id  = $parent;
			$via = self::VIA_REVISION;
		}

		if ( ! $can_edit( $id ) ) {
			/* translators: 1: a post id, 2: its post type (a slug such as page or wp_template). */
			$message = sprintf( __( 'WordPress says you may not edit document #%1$d (post type «%2$s»), so it cannot be rescanned.', 'zero-lingua' ), $id, (string) ( $post->post_type ?? '' ) );
			if ( $id !== $asked ) {
				/* translators: %d is the post id the builder sent, a revision of the document or a retired copy of it. */
				$message .= ' ' . sprintf( __( 'The builder sent #%d, which stands for it.', 'zero-lingua' ), $asked );
			}
			return self::told( $may_see, $id, $asked, self::refuse( self::FORBIDDEN, 403, $message ) );
		}

		return array(
			'id'    => $id,
			'asked' => $asked,
			'via'   => $via,
		);
	}

	/**
	 * The named refusal, to a caller who may see document $doc (the one the id arrived at).
	 *
	 * @param callable(int):bool                             $may_see
	 * @param array{refuse:string,status:int,message:string} $named
	 * @return array{refuse:string,status:int,message:string}
	 */
	private static function told( callable $may_see, int $doc, int $asked, array $named ): array {
		if ( $may_see( $doc ) ) {
			return $named;
		}
		return self::refuse(
			self::FORBIDDEN,
			403,
			/* translators: %d is the post id the builder sent. */
			sprintf( __( 'Sorry, you cannot rescan document #%d: WordPress says you may not edit it.', 'zero-lingua' ), $asked )
		);
	}

	/** @return array{refuse:string,status:int,message:string} */
	private static function refuse( string $code, int $status, string $message ): array {
		return array(
			'refuse'  => $code,
			'status'  => $status,
			'message' => $message,
		);
	}
}
