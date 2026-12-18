<?php
/**
 * Global translation memory: content-hash → per-language text. Render lookups are batched per page and
 * memoized per request, so repeated strings cost one query at most.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

final class TranslationMemory {

	// The pieces (L26303), each built on first use with what it needs; MemoryState is what they share.
	private ?MemoryState $state = null;
	private ?PurgeQueue $purge = null;
	private ?Gates $gates = null;
	private ?Primer $primer = null;
	private ?ServingReader $reader = null;
	private ?SourceRows $sources = null;
	private ?StatusCounts $status = null;
	private ?Ownership $ownership = null;
	private ?TranslationWriter $writer = null;
	private ?TranslationRows $rows = null;
	private ?SetAside $setAside = null;
	private ?Rekey $rekeys = null;
	private ?Removal $removal = null;
	private ?TranslationHistory $history = null;
	/** @var (\Closure(string):?string)|null */
	private ?\Closure $servedAs = null;

	/** Wire Resolver::servedAs() lazily so SourceRows is not loaded on read-only requests. */
	public function setServedAs( \Closure $fn ): void {
		$this->servedAs = $fn;
		if ( null !== $this->sources ) {
			$this->sources->servedAs = $fn;
		}
	}

	private function state(): MemoryState { return $this->state ??= new MemoryState(); }
	public function purge(): PurgeQueue { return $this->purge ??= new PurgeQueue( $this->state() ); }
	public function gates(): Gates { return $this->gates ??= new Gates( $this->state(), $this->purge(), $this->history() ); }
	public function primer(): Primer { return $this->primer ??= new Primer( $this->state(), $this->gates() ); }
	public function reader(): ServingReader { return $this->reader ??= new ServingReader( $this->state(), $this->gates(), $this->primer() ); }
	public function sources(): SourceRows {
		if ( null === $this->sources ) {
			$this->sources           = new SourceRows( $this->state(), $this->purge() );
			$this->sources->servedAs = $this->servedAs;
		}
		return $this->sources;
	}
	public function status(): StatusCounts { return $this->status ??= new StatusCounts( $this->state() ); }
	public function ownership(): Ownership { return $this->ownership ??= new Ownership( $this->state() ); }
	public function writer(): TranslationWriter { return $this->writer ??= new TranslationWriter( $this->state(), $this->purge(), $this->gates(), $this->history() ); }
	public function rows(): TranslationRows { return $this->rows ??= new TranslationRows( $this->reader() ); }
	public function setAside(): SetAside { return $this->setAside ??= new SetAside( $this->sources(), $this->writer() ); }
	public function rekeys(): Rekey { return $this->rekeys ??= new Rekey( $this->state(), $this->gates(), $this->ownership(), $this->setAside(), $this->history() ); }
	public function history(): TranslationHistory { return $this->history ??= new TranslationHistory(); }
	public function removal(): Removal { return $this->removal ??= new Removal( $this->state(), $this->purge(), $this->gates(), $this->ownership(), $this->setAside() ); }

	/** setTranslation()'s conditions, checked by the statement. */
	public const WRITE_ALWAYS      = 'always';
	public const WRITE_IF_ABSENT   = 'absent';
	public const WRITE_IF_UNLOCKED = 'unlocked';
	public const WRITE_IF_SAME     = 'same';

	/**
	 * A slot-scoped translation's `context` value: this prefix plus the slot's path (L1193). The slot lets one
	 * string hold two translations (German plural spelled as the singular).
	 */
	public const SLOT_PREFIX = 'slot:';

	/** A string registered by code under a GROUP (`zero_lingua_text( $text, $group )`): this prefix plus md5( group ). */
	private const GROUP_PREFIX = 'grp:';

	/**
	 * WHAT A VISITOR WROTE, IN THE SITE'S DEFAULT LANGUAGE (0.9, Seam\VisitorContent): a review written in German,
	 * English or Catalan on a Spanish site is shown in Spanish on the Spanish pages too.
	 */
	public const VISITOR_CONTEXT = 'vis:';

	/** The `context` of a correction of $domain's text in gettext context $context. */
	public static function gettextContext( string $domain, string $context = '' ): string {
		return MemoryState::GETTEXT_PREFIX . md5( $domain . "\x04" . $context );
	}

	/** The `context` of a string registered under $group, or '' for no group. */
	public static function groupContext( string $group ): string {
		return '' === $group ? '' : self::GROUP_PREFIX . md5( $group );
	}

	/**
	 * Does a row under this context stand alone: never read through `''`, and allowed in the
	 * site's default language? The one predicate both rules ask. Elsewhere a default-language
	 * row cannot exist; under `gt:` and `grp:` it corrects a plugin's own words, read only by its own reader.
	 */
	public static function standsAlone( string $context ): bool {
		return str_starts_with( $context, MemoryState::GETTEXT_PREFIX ) || str_starts_with( $context, self::GROUP_PREFIX ) || self::VISITOR_CONTEXT === $context;
	}

	/** Review states (the `review` column). Approved = publicly served. */
	public const REVIEW_DRAFT    = 'draft';
	public const REVIEW_APPROVED = 'approved';

	/**
	 * Served like 'approved', but no human has read it (auto-approve), so the «AI, unreviewed»
	 * mark can tell them apart. approve() promotes 'auto' with no extra arm (`review <> 'approved'`).
	 */
	public const REVIEW_AUTO = 'auto';

	/** Translation origins (the `origin` column) — kept honest for the UI marker. */
	public const ORIGIN_HUMAN  = 'human';
	public const ORIGIN_AI     = 'ai';
	public const ORIGIN_IMPORT = 'import';

	/**
	 * WHAT AN AGENT'S WRITE WEARS IN `ai_model` (Marco, 2026-09-16): a write through the
	 * MCP twin (RestApi\McpRoutes) is a MACHINE's — origin `ai` — and this LABEL is what
	 * tells it from the engine's own work. It is not a model name on purpose: «re-translate
	 * every row of the cheap model» is a query about models, and it must not touch these.
	 */
	public const MODEL_MCP = 'mcp';

	/** Shortest text a language profile learns from (profileTexts). */
	public const PROFILE_MIN_CHARS = 40;

	/**
	 * Whether a review value is one the public render serves. THE one definition:
	 * every PHP comparison and (via approvedSql) every SQL predicate asks here,
	 * so 'auto' can never be live on one surface and invisible on another.
	 */
	public static function isApprovedState( string $review ): bool {
		return self::REVIEW_APPROVED === $review || self::REVIEW_AUTO === $review;
	}

	/**
	 * PHP twin of hasTextSql(): is this stored text a translation? The one definition for every
	 * PHP «already translated, skip it» (PLAN-DEUDA D67: an empty row is not done).
	 * Right-trimmed of spaces only, as the SQL twin: these collations are PAD SPACE.
	 */
	public static function isTranslatedText( ?string $text ): bool {
		return null !== $text && '' !== rtrim( $text, ' ' );
	}

	/* ------------------------------ a paragraph link's per-language destination == */

	/**
	 * The `context` of a paragraph link's destination in one language: this prefix plus the mark's number (the
	 * 1-based source opening tag, as in `mark_order`, PLAN-DEUDA D60).
	 */
	public const LINK_PREFIX = 'link:';

	/**
	 * The longest destination a link row may hold. Nothing a person types into the bar
	 * is longer; the cap is what stops the row being a place to store anything else.
	 */
	public const LINK_URL_MAX = 2048;

	/**
	 * The `context` of the translation a changed text carries from the text it replaced
	 * (Translate\PreviousText): served only while the text has no served row of its own
	 * (MemoryState::defaultSql()); never counted, approved or exported, since those pin `''`.
	 */
	public const PREVIOUS_CONTEXT = 'prev';

	/** A set-aside entry's reason when its text no longer fits its source's markup. */
	public const SET_ASIDE_MARKUP = 'markup';
}
