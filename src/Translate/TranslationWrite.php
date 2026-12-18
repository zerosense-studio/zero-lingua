<?php
/**
 * The write policy for manual translations. decide() is PURE (facts in, Decision out; the caller pre-computes
 * rights and guard verdicts) so its ORDER, which is load-bearing, is testable with plain arrays.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Frontend\WsFormTranslator;
use ZeroLingua\Seo\MetaTemplateTranslator;
use ZeroLingua\Store\TranslationMemory;

final class TranslationWrite {

	/**
	 * Guard identities, in PRECEDENCE ORDER: an entry failing two is refused by the first, so the panel's reason
	 * never depends on evaluation order. Tests pin this list.
	 */
	public const GUARD_LANG             = 'lang';
	public const GUARD_UNKNOWN_HASH     = 'unknown_hash';
	public const GUARD_SOURCE_SHAPE     = 'source_shape';
	public const GUARD_SEEN             = 'seen';
	public const GUARD_CLEAR_APPROVED   = 'clear_approved';
	public const GUARD_NOTHING_TO_CLEAR = 'nothing_to_clear';
	public const GUARD_BLANK            = 'blank';
	public const GUARD_PLACEHOLDERS     = 'placeholders';
	public const GUARD_VARIABLES        = 'variables';
	public const GUARD_STRUCTURE        = 'structure';
	public const GUARD_DESTINATION      = 'destination';
	public const GUARD_TEMPLATE         = 'template';
	public const GUARD_LIVE_ROW         = 'live_row';
	public const GUARD_LOCKED           = 'translation_locked';

	/** The precedence, as data, so a test can pin it instead of inferring it. */
	public const GUARD_ORDER = array(
		self::GUARD_LANG,
		self::GUARD_UNKNOWN_HASH,
		self::GUARD_SOURCE_SHAPE,
		self::GUARD_SEEN,
		self::GUARD_LOCKED,
		self::GUARD_CLEAR_APPROVED,
		self::GUARD_NOTHING_TO_CLEAR,
		self::GUARD_BLANK,
		self::GUARD_PLACEHOLDERS,
		self::GUARD_VARIABLES,
		self::GUARD_STRUCTURE,
		self::GUARD_DESTINATION,
		self::GUARD_TEMPLATE,
		self::GUARD_LIVE_ROW,
	);

	/** isMachineValue() is stateless; one instance serves every verdicts() call. */
	private static ?Extractor $machine = null;

	/** @var (callable(string):bool)|null Does this tag run? Plugin::boot() hands in `shortcode_exists`; null = every tag runs. */
	private static $shortcode_runs = null;

	/** Pure policy: never constructed. The seam is the argument shape. */
	private function __construct() {}

	/** @param ?callable(string):bool $runs */
	public static function shortcodesRun( ?callable $runs ): void {
		self::$shortcode_runs = $runs;
	}

	/**
	 * A bracket in a translation that no registered shortcode claims («bursztynu [A guide to amber
	 * imitations]», a bibliography's gloss): text, since WordPress runs only registered tags. For
	 * Hasher::skeleton()'s `$literal`, on the translation's side only.
	 */
	public static function literal( string $expr ): bool {
		return null !== self::$shortcode_runs
			&& 1 === preg_match( '/^\[\/?([^\s\]\/]+)/', $expr, $m )
			&& ! ( self::$shortcode_runs )( $m[1] );
	}

	/**
	 * Decide one entry's fate. `clear` is an explicit intent: an empty text without it is refused, so a blanked
	 * field cannot wipe a live translation.
	 *
	 * @param array{lang_enabled:bool,text:string,clear:bool,by_hash:bool,source_known:bool,placeholder_parity:bool,text_visible?:bool,variable_parity?:bool,structure_survives?:bool,source_is_machine:bool,text_is_destination:bool,template_survives:bool,seen_holds?:bool} $entry
	 * @param array{prev_review:string,locked?:bool} $prior
	 * @param array{can_approve:bool,want_draft:bool,agent?:bool,serves_unread?:bool} $rights
	 * @return array{action:'save'|'delete'|'refuse',guard:?string,review:?string,unpublishes:bool}
	 */
	public static function decide( array $entry, array $prior, array $rights ): array {
		// 1. The language must be real and the entry must carry either text or
		// the explicit removal intent — nothing below can be judged otherwise.
		if ( ! $entry['lang_enabled'] || ( '' === $entry['text'] && ! $entry['clear'] ) ) {
			return self::refuse( self::GUARD_LANG );
		}

		// 2. The entry must address a row. By hash: the hash must name a stored
		// source. By source: a clear must arrive by HASH (a clear names a row
		// that already exists; the source branch would register the very string
		// being removed) and the source itself must have been resolvable.
		if ( $entry['by_hash'] && ! $entry['source_known'] ) {
			return self::refuse( self::GUARD_UNKNOWN_HASH );
		}
		if ( ! $entry['by_hash'] && ( $entry['clear'] || ! $entry['source_known'] ) ) {
			return self::refuse( self::GUARD_SOURCE_SHAPE );
		}

		// 2b. L25339: somebody rewrote the row since the panel read it. Ahead of the removal,
		// which would wipe the newer text as surely as an overwrite.
		if ( false === ( $entry['seen_holds'] ?? true ) ) {
			return self::refuse( self::GUARD_SEEN );
		}

		// 2c. A locked translation is kept from the AI, and an agent is AI (0.13).
		if ( ! empty( $rights['agent'] ) && ! empty( $prior['locked'] ) ) {
			return self::refuse( self::GUARD_LOCKED );
		}

		// 3. REMOVE — ahead of every guard below (GUARD_ORDER). An approved row still needs
		// approve rights: you may remove exactly what you could have written over. Nothing
		// to remove is a refusal, so "removed 1" is never reported for a row that never existed.
		if ( $entry['clear'] ) {
			if ( TranslationMemory::isApprovedState( $prior['prev_review'] ) && ! $rights['can_approve'] ) {
				return self::refuse( self::GUARD_CLEAR_APPROVED );
			}
			if ( '' === $prior['prev_review'] ) {
				return self::refuse( self::GUARD_NOTHING_TO_CLEAR );
			}
			return array( 'action' => 'delete', 'guard' => null, 'review' => null, 'unpublishes' => false );
		}

		// 4.–6. The text guards, shared with the import path via guardText() —
		// see that method for what each one refuses and why.
		$text_guard = self::guardText( $entry );
		if ( null !== $text_guard ) {
			return self::refuse( $text_guard );
		}

		// 7. Protect a LIVE translation: the upsert rewrites text AND review, so a caller who
		// cannot approve could otherwise downgrade an approved row to draft and revert it to
		// the source site-wide.
		if ( ! $rights['can_approve'] && TranslationMemory::isApprovedState( $prior['prev_review'] ) ) {
			return self::refuse( self::GUARD_LIVE_ROW );
		}

		// Writing an APPROVED (publicly served) translation is a publish-tier
		// action, authorized per entry by ownership: a hash that provably
		// belongs to a post the user can publish lands 'approved'; an ownerless
		// or cross-author hash lands 'draft' and stays behind the review gate.
		$review = ( $rights['can_approve'] && ! $rights['want_draft'] )
			? TranslationMemory::REVIEW_APPROVED
			: TranslationMemory::REVIEW_DRAFT;
		if ( ! empty( $rights['agent'] ) && TranslationMemory::REVIEW_APPROVED === $review ) {
			$review = empty( $rights['serves_unread'] ) ? TranslationMemory::REVIEW_DRAFT : TranslationMemory::REVIEW_AUTO;
		}

		return array(
			'action' => 'save',
			'guard'  => null,
			'review' => $review,
			// Choosing "draft" over a row that is currently LIVE takes it
			// offline: serving is approved-only, so the visitor falls back to
			// the source until someone approves again. A legitimate thing to
			// want, but never a silent one — flagged so the caller can be told
			// in those words.
			'unpublishes' => TranslationMemory::REVIEW_DRAFT === $review && $rights['can_approve']
				&& TranslationMemory::isApprovedState( $prior['prev_review'] ),
		);
	}

	/**
	 * The TEXT guards (steps 4–6 of decide()), shared with the import path so they cannot drift.
	 * 4. Placeholders and host variables survive; optional verdicts read as «nothing to lose»
	 *    for callers that never compute them (same for inline structure).
	 * 5. A URL's twin must be a URL: prose in an href is a broken link.
	 * 6. A template (`%%sitename%% %%sep%%`) must keep its variables; see variablesSurvive().
	 *
	 * @param array{text_visible?:bool,placeholder_parity:bool,variable_parity?:bool,structure_survives?:bool,source_is_machine:bool,text_is_destination:bool,template_survives:bool} $entry
	 * @return ?string The refusing guard's identity, or null when the text may land.
	 */
	public static function guardText( array $entry ): ?string {
		// A text with nothing to read (a no-break space, a zero-width character) is
		// served as a blank title; a removal is `clear`, and the original is served.
		if ( isset( $entry['text_visible'] ) && ! $entry['text_visible'] ) {
			return self::GUARD_BLANK;
		}
		if ( ! $entry['placeholder_parity'] ) {
			return self::GUARD_PLACEHOLDERS;
		}
		if ( isset( $entry['variable_parity'] ) && ! $entry['variable_parity'] ) {
			return self::GUARD_VARIABLES;
		}
		if ( isset( $entry['structure_survives'] ) && ! $entry['structure_survives'] ) {
			return self::GUARD_STRUCTURE;
		}
		if ( $entry['source_is_machine'] && ! $entry['text_is_destination'] ) {
			return self::GUARD_DESTINATION;
		}
		if ( ! $entry['template_survives'] ) {
			return self::GUARD_TEMPLATE;
		}
		return null;
	}

	/**
	 * THE VERDICTS guardText() judges, computed in ONE place (DECISIONS L24927: one composition, every writer asks
	 * it).
	 *
	 * @return array{placeholder_parity:bool,variable_parity:bool,structure_survives:bool,source_is_machine:bool,text_is_destination:bool,template_survives:bool,text_visible:bool}
	 */
	public static function verdicts( string $source, string $text, bool $subset = false ): array {
		$machine = ( self::$machine ??= new Extractor( new Hasher() ) )->isMachineValue( $source );
		return array(
			// The raw skeleton AND its entity-decoded twin: `&#91;gallery&#93;` carries no
			// ⟦n⟧ and runs as a shortcode once an Etch paragraph is decoded at render.
			'placeholder_parity'  => Hasher::placeholderParity( $source, $text ) && InlineHtml::decodedPlaceholderParity( $source, $text ),
			// A machine destination (`#download`, `/about#team`, percent-encoded URLs) is never prose carrying WS Form `#vars` or SEO `%vars%`.
			'variable_parity'     => $machine || WsFormTranslator::variablesSurvive( $source, $text ),
			'structure_survives'  => InlineHtml::structureSurvives( $source, $text, $subset ),
			'source_is_machine'   => $machine,
			'text_is_destination' => self::isDestination( $text ),
			'template_survives'   => $machine || MetaTemplateTranslator::variablesSurvive( $source, $text ),
			'text_visible'        => self::visible( $text ) || ! self::visible( $source ),
		);
	}

	/**
	 * Does a theme or plugin text survive the translations' sanitizer (Resolver::sanitizeHtml) whole? Quotes,
	 * spaces, entities and a plural's NUL joints do not count.
	 */
	public static function markupKept( string $text ): bool {
		if ( 1 !== preg_match( '#<[a-z/!?]#i', $text ) ) {
			return true; // no tag a browser would open: prose `a < b` is not markup
		}
		$bare = static fn( string $s ): string => (string) preg_replace( '#[\s"\'/\x00]+#', '', html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$clean = Resolver::sanitizeHtml( $text );
		return $bare( $clean ) === $bare( $text )
			|| $bare( InlineHtml::sortedAttributes( $clean ) ) === $bare( InlineHtml::sortedAttributes( $text ) );
	}

	/** Does the text show anything once tags, entities, spaces and invisible characters are gone? */
	private static function visible( string $text ): bool {
		return 1 === preg_match( '/[^\p{Z}\p{C}\s]/u', html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Does a replacement text parse as a URL/destination? The `text_is_destination` verdict's one definition, so
	 * the panel route and the import path ask the same question of the same code. Pure string logic, no WP.
	 */
	public static function isDestination( string $value ): bool {
		$value = trim( $value );
		return Extractor::isSafeUrlToken( $value )
			&& 1 === preg_match( '#^(https?://|//|mailto:|tel:|/|\#|\?)#i', $value );
	}

	/**
	 * Origin honesty, kept apart so the existing text is read only for entries that SAVE. Only a genuine change
	 * makes a row 'human'; an unchanged re-save keeps its origin (L15656).
	 */
	public static function originFor( ?string $existing_text, string $prev_origin, string $text_skeleton, bool $by_person = true ): string {
		if ( self::keepsOrigin( $existing_text, $prev_origin, $text_skeleton ) ) {
			return $prev_origin;
		}
		return $by_person ? TranslationMemory::ORIGIN_HUMAN : TranslationMemory::ORIGIN_AI;
	}

	/**
	 * Does this save keep the row's recorded origin? — the ONE reading of «nothing was
	 * rewritten», so the origin and the model below can never disagree about it.
	 */
	public static function keepsOrigin( ?string $existing_text, string $prev_origin, string $text_skeleton ): bool {
		return null !== $existing_text && $existing_text === $text_skeleton && '' !== $prev_origin;
	}

	/**
	 * A save that changes nothing (same text and origin, same state) is not written, so neither
	 * the row's «last change» nor its history (Store\TranslationHistory) says it happened.
	 */
	public static function changesNothing( ?string $existing_text, string $prev_origin, string $text_skeleton, string $prev_review, string $review ): bool {
		return self::keepsOrigin( $existing_text, $prev_origin, $text_skeleton ) && $prev_review === $review;
	}

	/**
	 * What `ai_model` must say after this save. A save that keeps the origin keeps the model,
	 * because the upsert writes every column and `null` would erase it. Otherwise an agent's
	 * write is MODEL_MCP and a person's is no model.
	 */
	public static function modelFor( ?string $existing_text, string $prev_origin, ?string $prev_model, string $text_skeleton, bool $by_person = true ): ?string {
		if ( self::keepsOrigin( $existing_text, $prev_origin, $text_skeleton ) ) {
			return ( null === $prev_model || '' === $prev_model ) ? null : $prev_model;
		}
		return $by_person ? null : TranslationMemory::MODEL_MCP;
	}

	/** Whether a person's save CHANGED the text, which turns on its hand lock (L15034). */
	public static function textChanged( ?string $existing_text, string $text_skeleton ): bool {
		if ( null === $existing_text || '' === trim( $existing_text ) ) {
			return true;
		}
		return self::folded( $existing_text ) !== self::folded( $text_skeleton );
	}

	/** Did this save land the set-aside text, so «use this» can consume the copy in the same request? */
	public static function takesSetAside( string $source, string $set_aside, string $saved ): bool {
		if ( '' === trim( $set_aside ) || '' === trim( $saved ) ) {
			return false;
		}
		if ( Hasher::sameIdentity( $set_aside, $saved ) ) {
			return true;
		}
		return ! self::textChanged( InlineHtml::withSourceTags( $source, $set_aside ) ?? $set_aside, $saved );
	}

	/** A text with its entities decoded and its white space folded, for textChanged() only. */
	private static function folded( string $text ): string {
		$text   = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$folded = preg_replace( '/[\s\p{Z}]+/u', ' ', $text );
		return trim( null === $folded ? $text : $folded );
	}

	/** @return array{action:'refuse',guard:string,review:null,unpublishes:false} */
	private static function refuse( string $guard ): array {
		return array( 'action' => 'refuse', 'guard' => $guard, 'review' => null, 'unpublishes' => false );
	}
}
