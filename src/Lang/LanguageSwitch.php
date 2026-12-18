<?php
/**
 * Speaking a language the request did not ask for, both ways: `zero_lingua_switch_language()`
 * (an email, feed or export in the recipient's language), and following core's
 * `switch_to_locale()` (e.g. WooCommerce's customer emails). One class because they share one
 * stack: our own switch fires core's action, so a flag makes the listener park `false`
 * instead of pushing twice; both stacks stay the same height.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Lang;

use ZeroLingua\Frontend\TextGate;
use ZeroLingua\Render\RenderAdapter;

final class LanguageSwitch {

	/** The instance the public function API reads — see Context::publish(). */
	private static ?self $published = null;

	/**
	 * One entry per core locale switch, in order: did WE follow it?
	 *
	 * @var bool[]
	 */
	private array $followed = array();

	/** True only while we are mirroring our own switch into WordPress. */
	private bool $mirroring = false;

	private bool $armed_warning = false;

	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context,
		private readonly RenderAdapter $render
	) {}

	public function register(): void {
		add_action( 'switch_locale', array( $this, 'onCoreSwitch' ) );
		add_action( 'restore_previous_locale', array( $this, 'onCoreRestore' ) );
	}

	public function publish(): void {
		self::$published ??= $this;
	}

	public static function published(): ?self {
		return self::$published;
	}

	/** Speak $code until back(). False — and nothing switched — for a language this site has not enabled. */
	public function to( string $code ): bool {
		if ( ! $this->registry->isEnabled( $code ) ) {
			return false;
		}

		$this->mirroring = true;
		$moved           = $this->moveWordPressLocale( $code );
		$this->mirroring = false;

		$this->context->switchTo( $code, $moved );
		// The corrected texts are compiled into the files of the locale WordPress loaded; when
		// that is not this language, the gate's filters serve until back().
		TextGate::published()?->followSwitch();
		// The per-block swap normally arms at `wp`, which never fires where a
		// switch is most useful (wp-admin, admin-ajax, cron, WP-CLI). Without this
		// an email's title and links come out translated and its BODY does not.
		$this->render->arm();
		$this->armWarning();
		return true;
	}

	/** Unwind one switch. False when there was nothing to unwind. */
	public function back(): bool {
		$moved = $this->context->restore();
		if ( null === $moved ) {
			return false;
		}
		TextGate::published()?->followBack();
		if ( $moved ) {
			$this->mirroring = true;
			restore_previous_locale();
			$this->mirroring = false;
		}
		return true;
	}

	/** Move WordPress' own locale with us, so `__()` follows too. */
	private function moveWordPressLocale( string $code ): bool {
		$raw_loc = $this->registry->get( $code )['locale'] ?? '';
		$locale  = is_scalar( $raw_loc ) ? (string) $raw_loc : '';
		if ( '' !== $locale && switch_to_locale( $locale ) ) {
			return true;
		}
		// `false` is not always a refusal: switch_to_locale() also returns false when core
		// ALREADY speaks $locale (a plugin switched to de_DE, then calls our switch). The
		// fallback below would drag core to the source mid-email. Nothing was pushed, so
		// back() correctly does not restore.
		if ( '' !== $locale && determine_locale() === $locale ) {
			return false;
		}
		if ( ! is_locale_switched() ) {
			return false;
		}
		$raw_def_loc = $this->registry->default()['locale'] ?? '';
		$def_loc     = is_scalar( $raw_def_loc ) ? (string) $raw_def_loc : '';
		foreach ( array( $def_loc, 'en_US' ) as $fallback ) {
			if ( '' !== $fallback && switch_to_locale( $fallback ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Suspended follow: a core switch about the editor's CHROME (panel, toolbar; see
	 * Admin\PanelLocale), not content. Counted, so a nested block cannot un-suspend its
	 * parent; the switch is still recorded (`followed[] = false`) to keep restores balanced.
	 */
	private static int $follow_suspended = 0;

	public static function suspendFollow(): void {
		++self::$follow_suspended;
	}

	public static function resumeFollow(): void {
		if ( self::$follow_suspended > 0 ) {
			--self::$follow_suspended;
		}
	}

	/**
	 * WordPress switched its own locale: follow it. Every core switch is recorded,
	 * followed or not, so onCoreRestore() pops the entry of the switch being unwound.
	 *
	 * @param string $locale
	 */
	public function onCoreSwitch( $locale ): void {
		$code = ( $this->mirroring || self::$follow_suspended > 0 ) ? null : $this->codeForLocale( (string) $locale );
		if ( null === $code ) {
			$this->followed[] = false;
			return;
		}
		$this->context->switchTo( $code, false );
		$this->followed[] = true;
		$this->render->arm();
		// Armed here too, and this is the case that needs it MOST: the switch is
		// somebody else's, so a missing restore_previous_locale() is their bug —
		// but the symptom is ours. Half a page in German, links included, and
		// nothing anywhere saying why.
		$this->armWarning();
	}

	/** WordPress unwound a switch. Unwind ours if we followed that one. */
	public function onCoreRestore(): void {
		if ( true === array_pop( $this->followed ) ) {
			$this->context->restore();
		}
		// One action is not always one switch: restore_current_locale() unwinds N nested
		// switches with ONE `restore_previous_locale`. Core pops before firing, so
		// is_locale_switched() is the settled answer: false means unwind all of ours.
		if ( is_locale_switched() ) {
			return;
		}
		while ( array() !== $this->followed ) {
			if ( true === array_pop( $this->followed ) ) {
				$this->context->restore();
			}
		}
	}

	/**
	 * Which of our languages is this WordPress locale? Exact match first, then the primary
	 * subtag only when exactly one enabled language claims it (`de_DE` → `de`, but `pt` plus
	 * `pt_BR` gives no answer). Unmatched → null: not a language this site publishes.
	 */
	public function codeForLocale( string $locale ): ?string {
		if ( '' === $locale ) {
			return null;
		}
		foreach ( $this->registry->enabled() as $lang ) {
			$lang_loc  = is_scalar( $lang['locale'] ?? null ) ? (string) $lang['locale'] : '';
			$lang_code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			if ( 0 === strcasecmp( $lang_loc, $locale ) ) {
				return $lang_code;
			}
		}
		$subtag  = strtolower( explode( '_', str_replace( '-', '_', $locale ) )[0] );
		$matches = array();
		foreach ( $this->registry->enabled() as $lang ) {
			$raw_their = $lang['locale'] ?? $lang['code'] ?? '';
			$their_str = is_scalar( $raw_their ) ? (string) $raw_their : '';
			$their     = strtolower( explode( '_', str_replace( '-', '_', $their_str ) )[0] );
			if ( $their === $subtag ) {
				$matches[] = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			}
		}
		return 1 === count( $matches ) ? $matches[0] : null;
	}

	/**
	 * A switch left in force is not an error anyone sees — the rest of the request
	 * simply renders in the wrong language. Say so once, to the developer who can
	 * fix it.
	 */
	private function armWarning(): void {
		if ( $this->armed_warning ) {
			return;
		}
		$this->armed_warning = true;
		add_action(
			'shutdown',
			function (): void {
				if ( $this->context->switchDepth() > 0 && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log(
						sprintf(
							'Zerø Lingua: %d language switch(es) reached the end of the request unrestored. Everything rendered after the switch was in the switched language. Look for a zero_lingua_switch_language() without its zero_lingua_restore_language(), or a switch_to_locale() without its restore_previous_locale() — the engine follows those too.',
							$this->context->switchDepth()
						)
					);
				}
			},
			0
		);
	}
}
