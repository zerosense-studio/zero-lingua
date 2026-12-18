<?php
/**
 * Current-language context for the request. Set by the Router at parse time.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Lang;

final class Context {

	/** The Context this request's engine is driving, published by Plugin::boot() so the public function API (src/api.php) can reach it. */
	private static ?self $request = null;

	private ?string $code = null;

	public function __construct( private readonly Registry $registry ) {}

	/**
	 * Languages parked by an explicit switch, innermost last.
	 *
	 * @var array<int,array{0:?string,1:bool}>
	 */
	private array $switch_stack = array();

	/** Whether this request is a front-end page's own call, speaking that page's language (Routing\PageCallLanguage) — see setForPage(). */
	private bool $page_call = false;

	/** @var list<\Closure():void> One-shot listeners fired when this context first leaves the default language. */
	private array $on_translating = array();

	/**
	 * Run $fn once this context first speaks a non-default language (immediately if already there).
	 *
	 * @param \Closure():void $fn
	 */
	public function whenTranslating( \Closure $fn ): void {
		if ( ! $this->isDefault() ) {
			$fn();
			return;
		}
		$this->on_translating[] = $fn;
	}

	private function notifyTranslating(): void {
		if ( array() === $this->on_translating || $this->isDefault() ) {
			return;
		}
		$callbacks            = $this->on_translating;
		$this->on_translating = array();
		foreach ( $callbacks as $fn ) {
			$fn();
		}
	}

	public function set( string $code ): void {
		$this->code = $code;
		$this->notifyTranslating();
	}

	/**
	 * Speak $code as the language of the page that made this request: set(), plus the fact that the request is the
	 * PAGE's, the visitor's side of adminSide().
	 */
	public function setForPage( string $code ): void {
		$this->code      = $code;
		$this->page_call = true;
		$this->notifyTranslating();
	}

	/**
	 * Is this request a page's own call (setForPage())? Asked by the one read-seam that
	 * answers such a call when nobody is signed in (Translate\MetaReadGate::isFrontendRead()).
	 */
	public function pageCall(): bool {
		return $this->page_call;
	}

	/**
	 * The administrator's side of the boundary — wp-admin, and admin-ajax — except a
	 * page's own call (setForPage()), which is the visitor's. With no page call it is
	 * is_admin(), byte for byte.
	 */
	public function adminSide(): bool {
		return is_admin() && ! $this->page_call;
	}

	/** Park the current language and speak $code until restore(). */
	public function switchTo( string $code, bool $moved_wp_locale = false ): void {
		$this->switch_stack[] = array( $this->code, $moved_wp_locale );
		$this->code           = $code;
		$this->notifyTranslating();
	}

	/**
	 * Unwind one switch. Returns whether WordPress' locale was moved at that
	 * level (so the caller knows whether to restore it too), or null when there
	 * was nothing parked.
	 */
	public function restore(): ?bool {
		$parked = array_pop( $this->switch_stack );
		if ( null === $parked ) {
			return null;
		}
		$this->code = $parked[0];
		$this->notifyTranslating();
		return $parked[1];
	}

	/**
	 * Run $fn with the SOURCE language in force and return its result. The collector's read
	 * primitive: reads through WordPress filters would otherwise get our own translations back
	 * and store them as source rows. Built on switchTo/restore, so nesting and throws unwind.
	 *
	 * @template T
	 * @param callable(): T $fn
	 * @return T
	 */
	public function atSource( callable $fn ) {
		$raw_def = $this->registry->default()['code'] ?? 'en';
		$this->switchTo( is_scalar( $raw_def ) ? (string) $raw_def : 'en' );
		try {
			return $fn();
		} finally {
			$this->restore();
		}
	}

	/** Is an explicit switch in force? */
	public function switched(): bool {
		return ! empty( $this->switch_stack );
	}

	/** How deep, for the "you switched and never restored" warning. */
	public function switchDepth(): int {
		return count( $this->switch_stack );
	}

	/**
	 * Should the engine translate right now? Not in the default language, and not in wp-admin (adminSide()) unless
	 * a caller explicitly switched language — e.g. an email in the recipient's language sent from an admin screen.
	 */
	public function translating(): bool {
		return ! $this->isDefault() && ( $this->switched() || ! $this->adminSide() );
	}

	/**
	 * The URL-layer twin of translating(), gated on isUnprefixedDefault() for the
	 * reason that method exists: a prefixed default still needs its links
	 * localized. LinkLocalizer's four call sites read this.
	 */
	public function localizingLinks(): bool {
		return ! $this->isUnprefixedDefault() && ( $this->switched() || ! $this->adminSide() );
	}

	/**
	 * Publish this instance as the request's language context. First one wins: a second
	 * boot (the dormancy check) would otherwise swap in a Context nothing sets.
	 */
	public function publish(): void {
		self::$request ??= $this;
	}

	/** The published Context, or null when none was — the engine never booted, or booted dormant. */
	public static function published(): ?self {
		return self::$request;
	}

	public function code(): string {
		if ( null !== $this->code ) {
			return $this->code;
		}
		$raw_def = $this->registry->default()['code'] ?? 'en';
		return is_scalar( $raw_def ) ? (string) $raw_def : 'en';
	}

	public function isDefault(): bool {
		if ( null === $this->code ) {
			return true;
		}
		return $this->code === ( $this->registry->default()['code'] ?? null );
	}

	/** URL-layer twin of isDefault(): the default language served BARE (at the site root). */
	public function isUnprefixedDefault(): bool {
		return $this->isDefault()
			&& ! $this->registry->defaultPrefixed()
			&& null === \ZeroLingua\Routing\HostMap::defaultHostMove( $this->code() );
	}

	/**
	 * The language WordPress' $locale speaks on this site: the current one when it has that
	 * locale, else the first enabled language that does, else null.
	 */
	public function codeForLocale( string $locale ): ?string {
		if ( '' === $locale ) {
			return null;
		}
		if ( ( $this->current()['locale'] ?? null ) === $locale ) {
			return $this->code();
		}
		foreach ( $this->registry->enabled() as $lang ) {
			$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			if ( ( $lang['locale'] ?? null ) === $locale && '' !== $code ) {
				return $code;
			}
		}
		return null;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function current(): array {
		return $this->registry->get( $this->code() ) ?? $this->registry->default();
	}
}
