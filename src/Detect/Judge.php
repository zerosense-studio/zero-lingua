<?php
/**
 * One object judged: read its sample, detect, store the verdict, announce what is due
 * (docs/LANGUAGE-DETECT-DESIGN.md §2, §6), for the save, the scan and the CLI alike.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\Verdicts;

final class Judge {

	/** @var \Closure():bool is the automatic mode on (and the plugin awake)? */
	private \Closure $auto;

	/** @var \Closure():bool may the announcements fire at all (the plugin is awake)? */
	private \Closure $awake;

	/**
	 * @param callable():bool|null $auto  AutoMode::on() by default
	 * @param callable():bool|null $awake true by default; Core\Plugin hands «not dormant»
	 */
	public function __construct(
		private readonly WrittenLanguage $written,
		private readonly Verdicts $verdicts,
		private readonly Registry $registry,
		private readonly ContentLanguages $languages,
		?callable $auto = null,
		?callable $awake = null
	) {
		$this->auto  = null !== $auto ? \Closure::fromCallable( $auto ) : static fn(): bool => AutoMode::on();
		$this->awake = null !== $awake ? \Closure::fromCallable( $awake ) : static fn(): bool => true;
	}

	public function register(): void {
		add_action( 'zero_lingua/language_opinion', array( $this, 'onOpinion' ), 10, 5 );
		// A language added may be the one a stored verdict detected: its site code follows the
		// registry.
		add_action( 'zero_lingua/languages_changed', array( $this, 'remap' ), 20, 0 );
	}

	/**
	 * Judge one object. Stores the verdict and announces what is due, unless `$store` is false
	 * (`wp zero-lingua language scan --dry-run`), which only answers.
	 *
	 * @return array<string,mixed>|null the verdict row; null for an unknown kind
	 */
	public function judge( string $kind, int $id, bool $store = true ): ?array {
		if ( $id <= 0 || ( PostAbsent::POST !== $kind && PostAbsent::TERM !== $kind ) ) {
			return null;
		}
		$texts       = $this->written->sampleOf( $kind, $id );
		$result      = $this->written->ofTexts( $texts );
		$fingerprint = Verdict::fingerprint( $texts );
		$before      = $this->verdicts->get( $kind, $id );
		// The same text keeps what was already said about it — and what the AI agreed with.
		$flags = null !== $before && $before['fingerprint'] === $fingerprint ? (int) $before['flags'] : 0;
		if ( 0 !== ( $flags & Verdicts::FLAG_AGREED ) && null !== $before && $before['site_lang'] === (string) ( $result['site_language'] ?? '' ) && empty( $result['mixed'] ) ) {
			$result = Detector::withSecondOpinion( $result ) + array( 'site_language' => $result['site_language'] );
		}
		$row = Verdict::row( $kind, $id, $result, $fingerprint, $flags );
		if ( ! $store ) {
			return $row;
		}
		$this->verdicts->put( $row );
		return $this->announce( $row, static fn(): array => $texts );
	}

	/**
	 * `zero_lingua/language_opinion`: a second, independent engine answered.
	 *
	 * @param mixed $kind
	 * @param mixed $id
	 * @param mixed $lang
	 * @param mixed $confidence
	 * @param mixed $fingerprint
	 */
	public function onOpinion( $kind, $id = 0, $lang = '', $confidence = 0.0, $fingerprint = '' ): void {
		$kind_s = is_scalar( $kind ) ? (string) $kind : '';
		$id_i   = is_numeric( $id ) ? (int) $id : 0;
		$fp_s   = is_scalar( $fingerprint ) ? (string) $fingerprint : '';
		$row    = $this->verdicts->get( $kind_s, $id_i );
		if ( null === $row || '' === $row['fingerprint'] || $fp_s !== $row['fingerprint'] ) {
			return;
		}
		$conf_f = is_numeric( $confidence ) ? (float) $confidence : 0.0;
		$lang_s = is_scalar( $lang ) ? (string) $lang : '';
		if ( $conf_f < Verdict::OPINION_CONFIDENCE || '' === $row['site_lang'] || $lang_s !== $row['site_lang'] || $row['mixed'] ) {
			return;
		}
		$result = Detector::withSecondOpinion( Verdict::result( $row ) ) + array( 'site_language' => $row['site_lang'] );
		$next   = Verdict::row( $row['kind'], $row['object_id'], $result, $row['fingerprint'], $row['flags'] | Verdicts::FLAG_AGREED );
		$this->verdicts->put( $next );
		$this->announce( $next, fn(): array => $this->written->sampleOf( $row['kind'], $row['object_id'] ) );
	}

	/** Is this candidate still due? */
	public function stillDue( string $kind, int $id, string $fingerprint ): bool {
		if ( '' === $fingerprint || ! ( $this->awake )() ) {
			return false;
		}
		$row = $this->verdicts->get( $kind, $id );
		if ( null === $row || $row['fingerprint'] !== $fingerprint ) {
			return false;
		}
		$enabled  = ContentLanguages::enabledCodes( $this->registry );
		$def_code = $this->registry->default()['code'] ?? '';
		$default  = is_scalar( $def_code ) ? (string) $def_code : '';
		return Verdict::autoDue( $row, $enabled, $default, self::dismissed( $kind, $id ), $this->languages->writtenIn( $kind, $id ), ( $this->auto )() );
	}

	/** `zero_lingua/languages_changed`: every stored site code, asked of the registry again. */
	public function remap(): void {
		$enabled = ContentLanguages::enabledCodes( new Registry() );
		$this->verdicts->remap( static fn( string $detected ): string => (string) ( Families::onSite( $detected, $enabled ) ?? '' ) );
	}

	/** The object's dismissal meta, '' when nobody dismissed anything. */
	public static function dismissed( string $kind, int $id ): string {
		$raw = PostAbsent::TERM === $kind ? get_term_meta( $id, Verdict::DISMISSED_META, true ) : get_post_meta( $id, Verdict::DISMISSED_META, true );
		return is_string( $raw ) ? $raw : '';
	}

	/** Store a dismissal of this verdict: its fingerprint and its language. */
	public static function dismiss( string $kind, int $id, string $fingerprint, string $detected ): void {
		$value = $fingerprint . '|' . $detected;
		if ( PostAbsent::TERM === $kind ) {
			update_term_meta( $id, Verdict::DISMISSED_META, $value );
		} else {
			update_post_meta( $id, Verdict::DISMISSED_META, $value );
		}
		AutoMode::figureMoved(); // a dismissed verdict leaves the notice's figure
	}

	/**
	 * Fire what is due for a stored row, each once per fingerprint.
	 *
	 * @param array<string,mixed>     $row
	 * @param \Closure():list<string> $texts the sample, read only if an opinion is wanted
	 * @return array<string,mixed> the row with its flags as stored
	 */
	private function announce( array $row, \Closure $texts ): array {
		if ( ! ( $this->awake )() ) {
			return $row;
		}
		$enabled  = ContentLanguages::enabledCodes( $this->registry );
		$def_code = $this->registry->default()['code'] ?? '';
		$default  = is_scalar( $def_code ) ? (string) $def_code : '';
		$kind     = isset( $row['kind'] ) && is_scalar( $row['kind'] ) ? (string) $row['kind'] : '';
		$id       = isset( $row['object_id'] ) && is_numeric( $row['object_id'] ) ? (int) $row['object_id'] : 0;
		$flags    = isset( $row['flags'] ) && is_numeric( $row['flags'] ) ? (int) $row['flags'] : 0;

		$auto = 0 === ( $flags & Verdicts::FLAG_AUTO )
			&& Verdict::autoDue( $row, $enabled, $default, self::dismissed( $kind, $id ), $this->languages->writtenIn( $kind, $id ), ( $this->auto )() );
		$candidates = 0 === ( $flags & Verdicts::FLAG_ASKED ) ? Verdict::opinionCandidates( $row, $enabled, $default ) : array();

		$next = $flags | ( $auto ? Verdicts::FLAG_AUTO : 0 ) | ( array() !== $candidates ? Verdicts::FLAG_ASKED : 0 );
		if ( $next === $flags ) {
			return $row;
		}
		$this->verdicts->setFlags( $kind, $id, $next );
		$row['flags'] = $next;
		if ( $auto ) {
			Hooks::action( 'zero_lingua/language_auto_candidate', $kind, $id, Verdict::siteLanguage( $row, $enabled ), $row );
		}
		if ( array() !== $candidates ) {
			$fp = isset( $row['fingerprint'] ) && is_scalar( $row['fingerprint'] ) ? (string) $row['fingerprint'] : '';
			Hooks::action( 'zero_lingua/language_opinion_wanted', $kind, $id, Verdict::opinionSample( $texts() ), $candidates, $fp );
		}
		return $row;
	}
}
