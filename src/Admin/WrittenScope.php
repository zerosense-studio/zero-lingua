<?php
/**
 * The panel's «Written language» scope, reading half (LANGUAGE-DETECT-DESIGN.md §5): chips, items, scan state,
 * «Done without you», one object.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Detect\AutoMode;
use ZeroLingua\Detect\Detector;
use ZeroLingua\Detect\RoleSwap;
use ZeroLingua\Detect\Scan;
use ZeroLingua\Detect\SwapPlan;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\Verdicts;
use ZeroLingua\Store\WriteLog;

final class WrittenScope {

	/** Objects per page. The panel's other scopes ask for 30 too. */
	public const PER_PAGE = 30;

	/** How far back «Done without you» looks. */
	public const UNATTENDED = 25;

	/** @var \Closure(string,list<int>):array<int,array{title:string,type:string,typeLabel:string,edit:string}> */
	private \Closure $names;

	/**
	 * @param \Closure():Scan|Scan                                                                                   $scan
	 * @param callable(string,list<int>):array<int,array{title:string,type:string,typeLabel:string,edit:string}>|null $names
	 *        kind and ids → what each object is called, in ONE query for the lot. self::namesOf() by default.
	 */
	public function __construct(
		private readonly Registry $registry,
		private readonly Verdicts $verdicts,
		private readonly LanguageNotice $notice,
		private readonly \Closure|Scan $scan,
		private readonly WriteLog $log,
		?callable $names = null
	) {
		$this->names = null !== $names ? \Closure::fromCallable( $names ) : \Closure::fromCallable( array( self::class, 'namesOf' ) );
	}

	private function scanObj(): Scan {
		return $this->scan instanceof \Closure ? ( $this->scan )() : $this->scan;
	}

	/**
	 * Is there a scope at all? A site with one enabled language has nothing to say here: every
	 * verdict would read as the default language, and «publish it only in …» names nowhere.
	 */
	public function available(): bool {
		return count( ContentLanguages::enabledCodes( $this->registry ) ) > 1 && '' !== $this->default();
	}

	/**
	 * THE SCOPE'S FIRST PAINT: the chips, one page of objects, the scan's state and «Done
	 * without you» — four answers in one round trip, so opening the scope is one request.
	 *
	 * @return array{available:bool,default:string,defaultName:string,chips:list<array<string,mixed>>,total:int,items:list<array<string,mixed>>,offset:int,perPage:int,lang:string,scan:array<string,mixed>,unattended:list<array<string,mixed>>}
	 */
	public function snapshot( string $lang = '', int $offset = 0, int $limit = self::PER_PAGE ): array {
		$default = $this->default();
		if ( ! $this->available() ) {
			return array(
				'available'   => false,
				'default'     => $default,
				'defaultName' => '' === $default ? '' : $this->notice->name( $default ),
				'chips'       => array(),
				'total'       => 0,
				'items'       => array(),
				'offset'      => 0,
				'perPage'     => $limit,
				'lang'        => '',
				'scan'        => $this->scan(),
				'unattended'  => array(),
			);
		}
		$chips = $this->chips();
		$lang  = Registry::sanitizeCode( $lang );
		$total = 0;
		foreach ( $chips as $chip ) {
			if ( '' === $lang || $chip['lang'] === $lang || $chip['detected'] === $lang ) {
				$total += $chip['count'];
			}
		}
		return array(
			'available'   => true,
			'default'     => $default,
			'defaultName' => $this->notice->name( $default ),
			'chips'       => $chips,
			'total'       => $total,
			'items'       => $this->items( $lang, $offset, $limit ),
			'offset'      => max( 0, $offset ),
			'perPage'     => $limit,
			'lang'        => $lang,
			'scan'        => $this->scan(),
			'unattended'  => $this->unattended(),
		);
	}

	/**
	 * THE LANGUAGES THE SITE IS WRITTEN IN WHERE IT SHOULD NOT BE, one chip each, with how many of them the
	 * detector is sure about. One statement.
	 *
	 * @return list<array{detected:string,lang:string,name:string,onSite:bool,count:int,high:int}>
	 */
	public function chips(): array {
		$out = array();
		foreach ( $this->verdicts->offDefaultByLanguage( $this->default(), self::author() ) as $row ) {
			$key = $row['detected'];
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array(
					'detected' => $row['detected'],
					'lang'     => $row['site_lang'],
					'name'     => $this->notice->name( '' !== $row['site_lang'] ? $row['site_lang'] : $row['detected'] ),
					'onSite'   => '' !== $row['site_lang'],
					'count'    => 0,
					'high'     => 0,
				);
			}
			$out[ $key ]['count'] += $row['n'];
			if ( Detector::HIGH === $row['level'] ) {
				$out[ $key ]['high'] += $row['n'];
			}
		}
		usort(
			$out,
			static fn( array $a, array $b ): int => ( $b['count'] <=> $a['count'] ) ?: strcmp( $a['detected'], $b['detected'] )
		);
		return array_values( $out );
	}

	/**
	 * One page of verdicts, newest first: object, language, level, letters, and the two always-available actions.
	 * «Switch to the default language» costs a plan per object, so object() asks it.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function items( string $lang = '', int $offset = 0, int $limit = self::PER_PAGE ): array {
		$default = $this->default();
		if ( '' === $default ) {
			return array();
		}
		$rows = $this->verdicts->listed( Verdicts::SHOWN, Registry::sanitizeCode( $lang ), max( 1, $limit ), max( 0, $offset ), $default, self::author() );
		if ( array() === $rows ) {
			return array();
		}
		$ids = array(
			PostAbsent::POST => array(),
			PostAbsent::TERM => array(),
		);
		foreach ( $rows as $row ) {
			$kind = PostAbsent::TERM === $row['kind'] ? PostAbsent::TERM : PostAbsent::POST;
			$ids[ $kind ][] = self::int( $row['object_id'] ?? 0 );
		}
		$named = array();
		foreach ( $ids as $kind => $kind_ids ) {
			$named[ $kind ] = array() === $kind_ids ? array() : ( $this->names )( (string) $kind, array_values( array_unique( $kind_ids ) ) );
		}
		$enabled = ContentLanguages::enabledCodes( $this->registry );
		$items   = array();
		foreach ( $rows as $row ) {
			$kind = PostAbsent::TERM === $row['kind'] ? PostAbsent::TERM : PostAbsent::POST;
			$id   = self::int( $row['object_id'] ?? 0 );
			$site = \ZeroLingua\Detect\Verdict::siteLanguage( $row, $enabled );
			$name = $named[ $kind ][ $id ] ?? null;
			if ( null === $name ) {
				// The object is gone and its verdict has not been swept yet: a row with no title
				// is a row nobody can act on, and painting it would be an invitation to a 404.
				continue;
			}
			$detected = self::str( $row['detected'] ?? '' );
			$items[]  = array(
				'kind'      => $kind,
				'id'        => $id,
				'title'     => (string) $name['title'],
				'type'      => (string) $name['type'],
				'typeLabel' => (string) $name['typeLabel'],
				'editUrl'   => (string) $name['edit'],
				'detected'  => $detected,
				'lang'      => $site,
				'langName'  => $this->notice->name( '' !== $site ? $site : $detected ),
				'onSite'    => '' !== $site,
				'level'     => self::str( $row['level'] ?? '' ),
				'letters'   => self::int( $row['letters'] ?? 0 ),
				'mixed'     => ! empty( $row['mixed'] ),
				'may'       => LanguageNotice::may( $kind, $id ),
			);
		}
		return $items;
	}

	/** Whose posts the chips, the total and the page count: everyone's, or the published and this person's (Verdicts). */
	private static function author(): ?int {
		return current_user_can( 'edit_others_posts' ) ? null : get_current_user_id();
	}

	/**
	 * THE SCAN'S OWN STATE: what is pending, what was judged, and whether this person may start one.
	 *
	 * @return array{running:bool,pending:bool,kind:string,done:int,started:int,found:?int,scanned:?int,auto:bool,canScan:bool}
	 */
	public function scan(): array {
		$armed   = function_exists( 'wp_next_scheduled' ) && false !== wp_next_scheduled( Scan::EVENT );
		$state   = $armed ? $this->scanObj()->state() : null;
		$notice  = AutoMode::notice();
		$can     = current_user_can( 'manage_options' );
		return array(
			'running' => null !== $state,
			'pending' => $armed && $this->scanObj()->pending(),
			'kind'    => null === $state ? '' : $state['kind'],
			'done'    => null === $state ? 0 : $state['done'],
			'started' => null === $state ? 0 : $state['started'],
			'found'   => isset( $notice['found'] ) ? self::int( $notice['found'] ) : null,
			'scanned' => isset( $notice['scanned'] ) ? self::int( $notice['scanned'] ) : null,
			'auto'    => AutoMode::on(),
			'canScan' => $can,
		);
	}

	/**
	 * «Done without you»: objects the automatic mode swapped, newest first, each with its undo run
	 * (IdentityNotice's shape, as a list).
	 *
	 * @return list<array{run:string,kind:string,id:int,title:string,typeLabel:string,editUrl:string,lang:string,langName:string,at:string,may:bool}>
	 */
	public function unattended( int $limit = self::UNATTENDED ): array {
		$runs = $this->log->runsOf( RoleSwap::STEP, RoleSwap::AUTO, $limit );
		if ( array() === $runs ) {
			return array();
		}
		$ids = array(
			PostAbsent::POST => array(),
			PostAbsent::TERM => array(),
		);
		$seen = array();
		foreach ( $runs as $i => $run ) {
			[ $kind, $id ] = self::ref( (string) $run['ref'] );
			if ( $id <= 0 ) {
				continue;
			}
			$seen[ $i ]     = array( $kind, $id );
			$ids[ $kind ][] = $id;
		}
		$named = array();
		foreach ( $ids as $kind => $kind_ids ) {
			$named[ $kind ] = array() === $kind_ids ? array() : ( $this->names )( (string) $kind, array_values( array_unique( $kind_ids ) ) );
		}
		$out = array();
		foreach ( $seen as $i => [ $kind, $id ] ) {
			$name = $named[ $kind ][ $id ] ?? null;
			if ( null === $name ) {
				continue;
			}
			$lang  = Registry::sanitizeCode( is_string( $runs[ $i ]['after'] ?? null ) ? (string) $runs[ $i ]['after'] : '' );
			$out[] = array(
				'run'       => (string) $runs[ $i ]['run'],
				'kind'      => $kind,
				'id'        => $id,
				'title'     => (string) $name['title'],
				'typeLabel' => (string) $name['typeLabel'],
				'editUrl'   => (string) $name['edit'],
				'lang'      => $lang,
				'langName'  => '' === $lang ? '' : $this->notice->name( $lang ),
				'at'        => (string) $runs[ $i ]['at'],
				'may'       => LanguageNotice::may( $kind, $id ),
			);
		}
		return $out;
	}

	/**
	 * ONE OBJECT, when a person opens its row: may it swap roles, and what is already proposed.
	 *
	 * @return array{kind:string,id:int,lang:string,langName:string,default:string,defaultName:string,may:bool,swap:bool,proposal:?array<string,mixed>}
	 */
	public function object( string $kind, int $id ): array {
		$kind    = PostAbsent::TERM === $kind ? PostAbsent::TERM : PostAbsent::POST;
		$default = $this->default();
		$lang    = $this->languageOf( $kind, $id );
		$may     = LanguageNotice::may( $kind, $id );
		return array(
			'kind'        => $kind,
			'id'          => $id,
			'lang'        => $lang,
			'langName'    => '' === $lang ? '' : $this->notice->name( $lang ),
			'default'     => $default,
			'defaultName' => '' === $default ? '' : $this->notice->name( $default ),
			'may'         => $may,
			'swap'        => $may && '' !== $lang && $lang !== $default && true === Hooks::filter( 'zero_lingua/role_swap_available', false, $kind, $id, $lang ),
			'proposal'    => $this->proposal( $kind, $id ),
		);
	}

	/**
	 * THE PROPOSAL A PERSON READS BEFORE ANYTHING IS APPLIED: the units, what each D text would be and WHERE IT
	 * CAME FROM — the memory, an AI draft, or a text somebody wrote themselves (Detect\SwapPlan::BY_*).
	 *
	 * @return array<string,mixed>|null
	 */
	public function proposal( string $kind, int $id ): ?array {
		$plan = SwapPlan::proposal( $kind, $id );
		if ( null === $plan ) {
			return null;
		}
		$by       = array(
			SwapPlan::BY_MEMORY => 0,
			SwapPlan::BY_AI     => 0,
			SwapPlan::BY_CALLER => 0,
		);
		$surfaces   = array();
		$plan_units = is_array( $plan['units'] ?? null ) ? $plan['units'] : array();
		foreach ( (array) ( $plan['surfaces'] ?? array() ) as $surface => $hashes ) {
			$units = array();
			foreach ( (array) $hashes as $hash ) {
				$hash_str = self::str( $hash );
				$unit     = (array) ( $plan_units[ $hash_str ] ?? array() );
				$from     = self::str( $unit['text'] ?? '' );
				$to       = is_string( $unit['proposal'] ?? null ) ? $unit['proposal'] : null;
				$whose    = self::str( $unit['by'] ?? '' );
				if ( isset( $by[ $whose ] ) ) {
					++$by[ $whose ];
				}
				$units[] = array(
					'hash' => $hash_str,
					'from' => $from,
					'to'   => $to,
					'by'   => $whose,
					'why'  => self::str( $unit['why'] ?? '' ),
					'url'  => ! empty( $unit['url'] ),
					// Kept as it is for having no words at all, not for being a link.
					'bare' => ! empty( $unit['url'] ) && \ZeroLingua\Detect\SwapPlan::noWords( $from ),
				);
			}
			$surfaces[] = array(
				'key'   => (string) $surface,
				'units' => $units,
			);
		}
		$plan_from = self::str( $plan['from'] ?? '' );
		$plan_to   = self::str( $plan['to'] ?? '' );
		return array(
			'kind'     => self::str( $plan['kind'] ?? '' ),
			'id'       => self::int( $plan['id'] ?? 0 ),
			'from'     => $plan_from,
			'to'       => $plan_to,
			'fromName' => $this->notice->name( $plan_from ),
			'toName'   => $this->notice->name( $plan_to ),
			'seen'     => self::int( $plan['seen'] ?? 0 ),
			// What the page shows and the swap leaves alone (a Bricks component, a template),
			// never passed over in silence.
			'shared'   => array_map(
				function ( array $item ): array {
					$level = self::str( $item['level'] ?? 'none' );
					$lang  = self::str( $item['language'] ?? '' );
					return array(
						'kind'     => self::str( $item['kind'] ?? '' ),
						'id'       => self::str( $item['id'] ?? '' ),
						'title'    => self::str( $item['title'] ?? '' ),
						'texts'    => array_values( array_map( static fn( mixed $t ): string => self::str( $t ), (array) ( $item['texts'] ?? array() ) ) ),
						'pages'    => self::int( $item['pages'] ?? 0 ),
						'lang'     => 'none' === $level ? '' : $lang,
						'langName' => 'none' === $level ? '' : $this->notice->name( $lang ),
						'level'    => $level,
					);
				},
				array_filter( (array) ( $plan['shared'] ?? array() ), 'is_array' )
			),
			'missing'  => self::int( $plan['missing'] ?? 0 ),
			'complete' => ! empty( $plan['complete'] ),
			'at'       => self::str( $plan['at'] ?? '' ),
			'by'       => $by,
			'surfaces' => $surfaces,
		);
	}

	/**
	 * WHICH OF THE SITE'S LANGUAGES AN OBJECT READS AS, from its stored verdict — '' when there is none, or when
	 * the detector named a language the site does not have.
	 */
	public function languageOf( string $kind, int $id ): string {
		$row = $this->verdicts->get( PostAbsent::TERM === $kind ? PostAbsent::TERM : PostAbsent::POST, $id );
		return null === $row ? '' : \ZeroLingua\Detect\Verdict::siteLanguage( $row, ContentLanguages::enabledCodes( $this->registry ) );
	}

	/** The site's default language code. */
	private function default(): string {
		return self::str( $this->registry->default()['code'] ?? '' );
	}

	/**
	 * A write-log `ref`: `<kind>|<id>`.
	 *
	 * @return array{0:string,1:int}
	 */
	private static function ref( string $ref ): array {
		$parts = explode( '|', $ref, 2 );
		return isset( $parts[1] )
			? array( PostAbsent::TERM === $parts[0] ? PostAbsent::TERM : PostAbsent::POST, (int) $parts[1] )
			: array( PostAbsent::POST, (int) $parts[0] );
	}

	/**
	 * WHAT A LIST OF OBJECTS IS CALLED, in ONE query for the lot — the production `$names`. Posts through one
	 * WP_Query (`post__in`, every status and type, no pagination count), terms through one get_terms( include ).
	 *
	 * @param list<int> $ids
	 * @return array<int,array{title:string,type:string,typeLabel:string,edit:string}>
	 */
	public static function namesOf( string $kind, array $ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		if ( PostAbsent::TERM === $kind ) {
			$terms = get_terms(
				array(
					'include'    => $ids,
					'hide_empty' => false,
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( ! $term instanceof \WP_Term ) {
					continue;
				}
				$taxonomy          = get_taxonomy( $term->taxonomy );
				$out[ $term->term_id ] = array(
					'title'     => (string) $term->name,
					'type'      => (string) $term->taxonomy,
					'typeLabel' => false !== $taxonomy ? (string) ( $taxonomy->labels->singular_name ?? $term->taxonomy ) : (string) $term->taxonomy,
					'edit'      => (string) get_edit_term_link( $term->term_id, $term->taxonomy ),
				);
			}
			return $out;
		}
		$query = new \WP_Query(
			array(
				'post__in'            => $ids,
				'post_type'           => 'any',
				'post_status'         => 'any',
				'posts_per_page'      => count( $ids ),
				'orderby'             => 'post__in',
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
			)
		);
		foreach ( $query->posts as $post ) {
			// Someone else's draft or private post is not this person's to see named (0.12.3).
			if ( ! $post instanceof \WP_Post || ! Authz::canReadPost( $post->ID ) ) {
				continue;
			}
			$type            = get_post_type_object( $post->post_type );
			$out[ $post->ID ] = array(
				// html_entity_decode for the same reason Hub::plainTitle() does it: the client
				// escapes everything it paints, and core's wptexturize has already made `&`
				// an entity, so without this the panel reads a literal `&#038;`.
				'title'     => html_entity_decode( (string) get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'type'      => (string) $post->post_type,
				'typeLabel' => null !== $type ? (string) ( $type->labels->singular_name ?? $post->post_type ) : (string) $post->post_type,
				'edit'      => (string) get_edit_post_link( $post->ID, '' ),
			);
		}
		return $out;
	}

	/** Narrow a mixed value to string for strict casting. */
	private static function str( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/** Narrow a mixed value to int for strict casting. */
	private static function int( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}
}
