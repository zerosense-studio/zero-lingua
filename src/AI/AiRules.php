<?php
/**
 * The rules every AiTranslator run obeys, shared with its paragraph path (AiParagraph) since
 * L26303: may it go (the licence, the key, the target language), the brief and the review a
 * written text gets, and whether an answer survives the guards or reads as its source.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\AI;

use ZeroLingua\Detect\Detector;
use ZeroLingua\Detect\Families;
use ZeroLingua\Detect\Sample;
use ZeroLingua\Detect\Script;
use ZeroLingua\Lang\Registry;
use ZeroLingua\License\License;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\TranslationWrite;

final class AiRules {

	/**
	 * THE UNTRANSLATED GUARD'S FLOOR, in letters (docs/LANGUAGE-DETECT-DESIGN.md §6): an answer shorter than this
	 * is never read for its language.
	 */
	private const UNTRANSLATED_LETTERS = 200;

	/**
	 * Built on the first answer long enough to be read (readsAsSource), never before: ELD
	 * loads its n-gram table on first use, and a run of short strings must not pay for it.
		 */
	private ?Detector $detector = null;

	/**
	 * WHY the last precheck() refused, in a word — 'lang' | 'license' | 'no_key' — so a caller that has to DECIDE
	 * (the queue: stop, or retry later) never has to read the phrase back.
	 */
	private string $precheck_cause = '';

	public function __construct(
		private readonly AiSettings $settings,
		private readonly License $license,
		private readonly Registry $registry,
		private readonly Glossary $glossary
	) {}

	/** Why the last precheck() or paidGate() refused: 'lang' | 'license' | 'no_key' | ''. */
	public function cause(): string {
		return $this->precheck_cause;
	}

	/**
	 * What the model is told about how to write for one language: the site brief, the register that rules this
	 * language and its tone line.
	 *
	 * @param array<string,mixed> $entry the registry row of the target language
	 * @return array{0:string,1:string,2:string} context, formality, tone
	 */
	public function briefFor( array $entry ): array {
		$formality = Registry::formalityOf( $entry );
		return array(
			$this->settings->context(),
			'' !== $formality ? $formality : $this->settings->formality(),
			Registry::toneOf( $entry ),
		);
	}

	/**
	 * The review state a written translation gets, shared by the row and paragraph paths.
	 * Auto-approve writes REVIEW_AUTO (served the same, but marked as read by no human); the
	 * $max_review ceiling forces draft when the caller cannot publish, so AI cannot bypass review.
	 */
	public function reviewFor( string $max_review, ?string $post_type ): string {
		return ( TranslationMemory::REVIEW_APPROVED === $max_review && $this->settings->autoApproveFor( $post_type ) )
			? TranslationMemory::REVIEW_AUTO
			: TranslationMemory::REVIEW_DRAFT;
	}

	public function precheck( string $lang ): string {
		$this->precheck_cause = '';
		$entry                = $this->registry->get( $lang );
		if ( ! $entry || ! empty( $entry['default'] ) ) {
			$this->precheck_cause = 'lang';
			return __( 'Invalid target language.', 'zero-lingua' );
		}
		return $this->paidGate();
	}

	/**
	 * The licence and the key — precheck() without its target-language rule, which
	 * refuses the default language because the memory never stores a translation into it.
	 * draftTexts() writes no row and drafts INTO the default language on purpose, so it
	 * asks this half and not that one.
	 */
	public function paidGate(): string {
		$this->precheck_cause = '';
		// The single gate for the paid feature: every AI-generation path funnels
		// through precheck(). License first (it's the more fundamental block), then
		// the API-key check. The manager/frontend never reach here.
		if ( ! $this->license->unlocked() ) {
			$this->precheck_cause = 'license';
			return __( 'AI translation is a Zerø Lingua Pro feature — activate your license to unlock it.', 'zero-lingua' );
		}
		if ( ! $this->settings->hasKey() ) {
			$this->precheck_cause = 'no_key';
			// Through the same map as an engine failure: one fact, one phrase, so «no key» reads the
			// same on translate and on test-connection. AiClient::saidFor() decides what gets said.
			return AiClient::saidFor( 'no_key' );
		}
		return '';
	}

	/**
	 * The save's text guards (TranslationWrite::guardText), asked of one answer against its
	 * own source. Two callers: write(), and draftTexts(), whose answers are never stored but
	 * are written into a document by whoever asked for them, which is the same trust.
	 */
	public static function survives( string $source, string $text ): bool {
		return null === TranslationWrite::guardText( TranslationWrite::verdicts( $source, $text ) );
	}

	/**
	 * Does this answer read as the language it was asked to leave? The untranslated guard
	 * (docs/LANGUAGE-DETECT-DESIGN.md §6).
	 *
	 * @param string|null $from the language the answer must NOT read as; null = the site's default
	 */
	public function readsAsSource( string $text, string $to, ?string $from = null ): bool {
		if ( Script::letterCount( $text ) < self::UNTRANSLATED_LETTERS ) {
			return false;
		}
		$def_code = $this->registry->default()['code'] ?? '';
		$from   ??= is_scalar( $def_code ) ? (string) $def_code : '';
		if ( '' === $from || '' === $to || Families::base( $from ) === Families::base( $to ) || Families::closePair( $from, $to ) ) {
			return false;
		}
		$clean = Sample::clean( $text, $this->glossary->doNotTranslate() );
		if ( Script::letterCount( $clean ) < self::UNTRANSLATED_LETTERS ) {
			return false;
		}
		$this->detector ??= new Detector();
		$read    = $this->detector->detect( array( $clean ) );
		$counted = $read['counted'];
		$level   = Detector::verdict( $counted['weights'], $read['letters'], $counted['words'], $counted['logographic'], $read['margin'], $read['reliable'], $read['engines'] )['level'];
		return in_array( $level, array( Detector::PROBABLE, Detector::HIGH ), true )
			&& Families::onSite( $read['language'], array( $from ) ) === $from;
	}
}
