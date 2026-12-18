<?php
/**
 * A languageless cache of finished SEO output (Yoast's schema aggregator transient) only ever holds the
 * source, and a translated request is never handed it (L15430).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Lang\Context;

final class SourceOnlyCache {

	/**
	 * Late, so a filter at the default priority that turns the cache back on cannot
	 * re-open the defect. A filter later than this one still can — the vendor's
	 * contract, not ours to override.
	 */
	private const PRIORITY = 1000;

	private string $prefix = '';

	public function __construct( private readonly Context $context ) {}

	public function register(): void {
		$plugin = SeoPlugin::active();
		if ( null === $plugin || null === $plugin->cacheReadFilter || null === $plugin->cacheKeyPrefix ) {
			return;
		}
		$this->prefix = $plugin->cacheKeyPrefix;
		add_filter( $plugin->cacheReadFilter, array( $this, 'read' ), self::PRIORITY, 1 );
		// `set_transient` is the generic action, and it only exists from WordPress 6.8;
		// below that the same place is `setted_transient`, which 6.8 still fires — but
		// through `do_action_deprecated()`, so hooking it there would write a deprecation
		// notice into every debug.log on every transient write. One name or the other,
		// never both.
		add_action(
			version_compare( (string) get_bloginfo( 'version' ), '6.8', '>=' ) ? 'set_transient' : 'setted_transient',
			array( $this, 'written' ),
			self::PRIORITY,
			1
		);
	}

	/**
	 * The vendor's own intent, unless a translation is being served — re-asked on every
	 * call, because a REST request and a view change the answer within one process.
	 *
	 * @param mixed $enabled
	 * @return mixed
	 */
	public function read( $enabled ) {
		return $this->context->translating() ? false : $enabled;
	}

	/**
	 * A transient of this vendor's shared cache, written while a translation was being
	 * served, is dropped again: the key has no language in it, so what it holds would be
	 * served to every other language.
	 */
	public function written( mixed $name ): void {
		if ( '' === $this->prefix || ! is_string( $name ) || ! str_starts_with( $name, $this->prefix ) ) {
			return;
		}
		if ( ! $this->context->translating() ) {
			return;
		}
		delete_transient( $name );
	}
}
