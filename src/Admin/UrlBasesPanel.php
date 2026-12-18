<?php
/**
 * What the Settings → URLs tab reads, and what it asks before saving (L17270).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\UrlBases;

final class UrlBasesPanel {

	/** The order the tab lists groups in. */
	private const GROUP_ORDER = array( 'front', 'post', 'archive', 'tax', 'author', 'search', 'endpoint', 'segment' );

	private ?\Closure $count;

	/**
	 * @param callable|null $count (group, name) => how many URLs that kind serves, or null
	 *                             when it cannot be counted; null asks WordPress
	 */
	public function __construct(
		private readonly UrlBases $bases,
		private readonly Registry $registry,
		?callable $count = null
	) {
		$this->count = null === $count ? null : \Closure::fromCallable( $count );
	}

	/** @return array<string,mixed> */
	public function snapshot(): array {
		$rows = array();
		foreach ( $this->bases->kinds() as $kind => $row ) {
			$rows[] = array(
				'kind'           => $kind,
				'group'          => $row['group'],
				'name'           => $row['name'],
				'base'           => $row['base'],
				'original'       => $row['original'],
				'label'          => $row['label'],
				'defaultAllowed' => in_array( $row['group'], UrlBases::DEFAULT_GROUPS, true ),
			);
		}
		$by_kind = $this->bases->byKind();
		// A v1 row no registered kind claimed: still stored, still applied, and shown so
		// it can be edited or removed rather than living on where nobody can see it.
		foreach ( array_keys( $by_kind ) as $kind ) {
			if ( 'segment' === UrlBases::groupOf( $kind ) ) {
				$rows[] = array(
					'kind'           => $kind,
					'group'          => 'segment',
					'name'           => UrlBases::nameOf( $kind ),
					'base'           => UrlBases::nameOf( $kind ),
					'original'       => UrlBases::nameOf( $kind ),
					'label'          => __( 'Unassigned base', 'zero-lingua' ),
					'defaultAllowed' => false,
				);
			}
		}
		$rank = array_flip( self::GROUP_ORDER );
		usort( $rows, static fn( array $a, array $b ): int => ( $rank[ $a['group'] ] ?? 99 ) <=> ( $rank[ $b['group'] ] ?? 99 ) );

		return array(
			'kinds'         => $rows,
			'byKind'        => array() === $by_kind ? new \stdClass() : $by_kind,
			'defaultCode'   => $this->bases->defaultCode(),
			// Whether a default-language base applies right now: only while the default
			// language is served without a prefix (UrlBases::activeDefaults()).
			'defaultActive' => ! $this->registry->defaultPrefixed(),
		);
	}

	/**
	 * The default-language URLs a kind map would move, counted.
	 *
	 * @param array<string,mixed> $by_kind kind => lang => base
	 * @return array{active:bool,changes:list<array<string,mixed>>,total:int,uncounted:bool}
	 */
	public function preview( array $by_kind ): array {
		$changes   = array();
		$total     = 0;
		$uncounted = false;
		foreach ( $this->bases->defaultChanges( $by_kind ) as $change ) {
			$urls = null !== $this->count ? ( $this->count )( $change['group'], $change['name'] ) : self::countUrls( $change['group'], $change['name'] );
			if ( null === $urls ) {
				$uncounted = true;
			} else {
				$total += (int) $urls;
			}
			$changes[] = $change + array( 'urls' => $urls );
		}
		return array(
			// With a prefixed default nothing moves until the prefix is switched off; the
			// count is still what WILL move then.
			'active'    => ! $this->registry->defaultPrefixed(),
			'changes'   => $changes,
			'total'     => $total,
			'uncounted' => $uncounted,
		);
	}

	/** How many URLs a kind serves in the default language, or null for «one per order». */
	private static function countUrls( string $group, string $name ): ?int {
		if ( 'post' === $group ) {
			return (int) ( wp_count_posts( $name )->publish ?? 0 );
		}
		if ( 'archive' === $group ) {
			return 1;
		}
		if ( 'tax' === $group ) {
			$terms = wp_count_terms(
				array(
					'taxonomy'   => $name,
					'hide_empty' => false,
				)
			);
			return is_numeric( $terms ) ? (int) $terms : 0;
		}
		return null;
	}
}
