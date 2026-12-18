<?php
/**
 * A row an SEO plugin builds during a view (Yoast's indexable) is stored only from a
 * source-language view (L14642): its save filter (`SeoPlugin::$saveFilter`) answers false
 * while a translation is served; the page still renders from the in-memory row. Gate:
 * Context::translating(), the one those reads ask (isFrontendRead() would let REST through).
 * Old rows are Seo\StoreRepair's; a bare UPDATE and the prefixed default (PLAN-DEUDA D19) are not ours.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Lang\Context;

final class SourceOnlyStore {

	/**
	 * Late, so a filter at the default priority that turns saving back ON (a staging
	 * helper, `__return_true`) cannot re-open the defect. A filter later than this one
	 * still can — that is the vendor's contract, not ours to override.
	 */
	private const PRIORITY = 1000;

	public function __construct( private readonly Context $context ) {}

	public function register(): void {
		$plugin = SeoPlugin::active();
		if ( null === $plugin || null === $plugin->saveFilter ) {
			return;
		}
		add_filter( $plugin->saveFilter, array( $this, 'save' ), self::PRIORITY, 1 );
	}

	/**
	 * The vendor's own intent, unless a translation is being served — re-asked on every call, because a switch, a
	 * REST request and a view all change the answer within one process.
	 *
	 * @param mixed $save
	 * @return mixed
	 */
	public function save( $save ) {
		return $this->context->translating() ? false : $save;
	}
}
