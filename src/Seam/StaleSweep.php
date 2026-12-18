<?php
/**
 * Lets go of seam-only, untranslated rows a post's page stopped showing, and of rows that were never text
 * (L19953).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;

/**
 * @phpstan-type SweepLast array{at:int,posts:int,failed:int,released:int,templates:int}
 * @phpstan-type SweepState array{busy:bool,phase:string,front:bool,cursor:int,after:string,posts:int,failed:int,released:int,learned:array<string,bool>,copies:array<string,list<string>>,dropped?:list<string>,last:SweepLast}
 */
final class StaleSweep {

	/** The WP-cron event. */
	public const EVENT = Persisted::SEAM_SWEEP_RUN;

	/** The pass's state, and the last pass's summary. */
	public const STATE = Persisted::SEAM_SWEEP;

	/** Misses per candidate: post id => hash => passes in a row. */
	public const MISSES_OPTION = Persisted::SEAM_SWEEP_MISSES;

	/** Posts read per run, at most. */
	public const POSTS_PER_RUN = 8;

	/** Rows read per batch of the second phase. */
	public const ROW_BATCH = 1000;

	/** Seconds a run may work before it hands over to the next one. */
	public const RUN_BUDGET = 20.0;

	/** Seconds a page may take to answer. */
	public const FETCH_TIMEOUT = 10;

	/** Passes in a row a candidate must be missing from its page before it goes. */
	public const MISSES = 2;

	/** Distinct copies a template needs in a pass before it acts. */
	public const MIN_COPIES = 3;

	/** Templates kept for the seam, at most. */
	public const TEMPLATES_KEPT = 500;

	/** A kept template no page printed for this long is dropped. */
	public const TEMPLATE_TTL = 30 * DAY_IN_SECONDS;

	/** Seconds between two passes. */
	public const INTERVAL = DAY_IN_SECONDS;

	/** @var \Closure(string,string):?string url, request id → the page's HTML, or null */
	private \Closure $fetch;

	/**
	 * @param (\Closure(string,string):?string)|null $fetch the loopback, replaceable in a test
	 */
	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly Extractor $extractor,
		private readonly Hasher $hasher,
		?\Closure $fetch = null
	) {
		$this->fetch = $fetch ?? \Closure::fromCallable( array( self::class, 'fetch' ) );
	}

	public function register(): void {
		add_action( self::EVENT, array( $this, 'onEvent' ) );
		// Armed from wp-admin, never from a visit: an update is followed by an administrator
		// opening wp-admin, which is when the first pass — the clean-up — should start.
		add_action( 'admin_init', array( $this, 'arm' ) );
	}

	/**
	 * The cron event's callback. One run at a time: two overlapping runs would read the same
	 * page in one pass and each count a miss, letting a row go after one pass instead of two.
	 * The other run finds the work going.
	 */
	public function onEvent(): void {
		Lock::run(
			'zl_stale_sweep_',
			function (): void {
				$this->run();
			}
		);
	}

	/** Schedule the next run when none is. */
	public function arm(): void {
		if ( false === wp_next_scheduled( self::EVENT ) ) {
			$state = self::state();
			$due   = $state['busy'] || 0 === $state['last']['at'] ? time() : $state['last']['at'] + self::INTERVAL;
			wp_schedule_single_event( max( time() + MINUTE_IN_SECONDS, $due ), self::EVENT );
		}
	}

	/**
	 * One run: as much of the pass as RUN_BUDGET allows, saved as it goes.
	 *
	 * @return array{phase:string,done:bool}
	 */
	public function run( float $budget = self::RUN_BUDGET ): array {
		$start = microtime( true );
		$state = self::state();
		if ( ! $state['busy'] ) {
			$state = self::fresh( $state['last'] );
		}
		$left = static fn(): bool => ( microtime( true ) - $start ) < $budget;

		if ( 'pages' === $state['phase'] ) {
			if ( empty( $state['front'] ) ) {
				$state['front'] = true;
				$this->read( (string) home_url( '/' ), $state );
				self::save( $state );
			}
			while ( $left() ) {
				$batch = $this->tm->ownership()->seamOnlyUntranslated( $state['cursor'], self::POSTS_PER_RUN );
				if ( array() === $batch ) {
					$state['phase'] = 'rows';
					self::save( $state );
					break;
				}
				foreach ( $batch as $post_id => $candidates ) {
					if ( microtime( true ) - $start >= $budget ) {
						break;
					}
					$this->page( (int) $post_id, $candidates, $state );
					$state['cursor'] = (int) $post_id;
					self::save( $state );
				}
			}
		}

		if ( 'rows' === $state['phase'] ) {
			while ( $left() ) {
				$rows = $this->tm->ownership()->seamOnlyUntranslatedTexts( $state['after'], self::ROW_BATCH );
				if ( array() === $rows ) {
					$this->finish( $state );
					return array( 'phase' => 'done', 'done' => true );
				}
				$bodies  = array_map( 'strval', array_keys( $state['learned'] ) );
				$machine = array();
				foreach ( $rows as $hash => $text ) {
					$state['after'] = (string) $hash;
					if ( NotText::isMachineName( $text ) ) {
						$machine[] = (string) $hash;
						continue;
					}
					if ( array() !== $bodies && GettextTemplates::matches( $text, $bodies ) ) {
						$body = GettextTemplates::which( $text, $bodies );
						if ( null !== $body ) {
							$state['copies'][ $body ][] = (string) $hash;
						}
					}
				}
				$dropped = $this->tm->ownership()->dropSeamRows( $machine );
				$state['released'] += $dropped;
				if ( $dropped > 0 ) {
					$state['dropped'] = array_values( array_unique( array_merge( $state['dropped'] ?? array(), $machine ) ) );
				}
				self::save( $state );
			}
		}

		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::EVENT );
		return array( 'phase' => $state['phase'], 'done' => false );
	}

	/**
	 * One post: read its page, count its candidates' misses, let go of those at MISSES.
	 *
	 * @param array<string,string> $candidates hash => source text
	 * @param SweepState           $state
	 * @param-out SweepState       $state
	 */
	private function page( int $post_id, array $candidates, array &$state ): void {
		$status = get_post_status( $post_id );
		if ( false === $status || 'trash' === $status ) {
			$state['released'] += $this->tm->ownership()->releaseSeamRows( $post_id, array_keys( $candidates ) );
			self::forgetMisses( $post_id );
			return;
		}
		$raw_content = get_post_field( 'post_content', $post_id );
		if ( 'publish' !== $status || ( is_string( $raw_content ) && str_contains( $raw_content, '<!--nextpage-->' ) ) ) {
			return;
		}
		$url   = get_permalink( $post_id );
		$shown = is_string( $url ) ? $this->read( $url, $state ) : null;
		if ( null === $shown ) {
			return;
		}
		$misses = get_option( self::MISSES_OPTION );
		$misses = is_array( $misses ) ? $misses : array();
		$before = (array) ( $misses[ $post_id ] ?? array() );
		$now    = array();
		$gone   = array();
		foreach ( array_keys( $candidates ) as $hash ) {
			if ( isset( $shown[ $hash ] ) ) {
				continue;
			}
			$count = (int) ( $before[ $hash ] ?? 0 ) + 1;
			if ( $count >= self::MISSES ) {
				$gone[] = (string) $hash;
			} else {
				$now[ $hash ] = $count;
			}
		}
		if ( array() !== $gone ) {
			$state['released'] += $this->tm->ownership()->releaseSeamRows( $post_id, $gone );
		}
		if ( array() === $now ) {
			unset( $misses[ $post_id ] );
		} else {
			$misses[ $post_id ] = $now;
		}
		update_option( self::MISSES_OPTION, $misses, false );
	}

	/**
	 * Read one page as the sweep: its identities, and the templates it printed into the pass.
	 * Null when it could not be read (counted).
	 *
	 * @param SweepState     $state
	 * @param-out SweepState $state
	 * @return array<string,true>|null
	 */
	private function read( string $url, array &$state ): ?array {
		$id   = bin2hex( random_bytes( 8 ) );
		$html = ( $this->fetch )( $url, $id );
		if ( null === $html ) {
			++$state['failed'];
			return null;
		}
		++$state['posts'];
		foreach ( GettextTemplates::bodies( SweepRequest::learned( $id ) ) as $body ) {
			$state['learned'][ $body ] = true;
		}
		return $this->hashesOf( $html );
	}

	/**
	 * The pass's end: the templates with MIN_COPIES copies take them away and join the kept
	 * list; kept templates the pages printed again are refreshed; the summary is written.
	 *
	 * @param SweepState $state
	 */
	private function finish( array $state ): void {
		$now            = time();
		$kept           = get_option( GettextTemplates::OPTION );
		$kept           = is_array( $kept ) ? array_map( 'intval', $kept ) : array();
		$dropped_hashes = $state['dropped'] ?? array();
		foreach ( $state['copies'] as $body => $hashes ) {
			$hashes = array_values( array_unique( $hashes ) );
			if ( count( $hashes ) >= self::MIN_COPIES ) {
				$dropped            = $this->tm->ownership()->dropSeamRows( $hashes );
				$state['released'] += $dropped;
				if ( $dropped > 0 ) {
					$dropped_hashes = array_merge( $dropped_hashes, $hashes );
				}
				$kept[ (string) $body ] = $now;
			}
		}
		if ( array() !== $dropped_hashes ) {
			\ZeroLingua\Translate\PrintedSet::forgetHashes( $dropped_hashes );
		}
		foreach ( array_keys( $state['learned'] ) as $body ) {
			if ( isset( $kept[ $body ] ) ) {
				$kept[ $body ] = $now;
			}
		}
		$kept = array_filter( $kept, static fn( int $at ): bool => $now - $at < self::TEMPLATE_TTL );
		arsort( $kept );
		update_option( GettextTemplates::OPTION, array_slice( $kept, 0, self::TEMPLATES_KEPT, true ), false );
		update_option(
			self::STATE,
			array(
				'busy' => false,
				'last' => array(
					'at'        => $now,
					'posts'     => $state['posts'],
					'failed'    => $state['failed'],
					'released'  => $state['released'],
					'templates' => count( $kept ),
				),
			),
			false
		);
		wp_schedule_single_event( $now + self::INTERVAL, self::EVENT );
	}

	/**
	 * What the last pass did, for the settings: when, pages read, pages that could not be read,
	 * rows let go, templates kept. Zeros before the first pass ends.
	 *
	 * @return array{at:int,posts:int,failed:int,released:int,templates:int}
	 */
	public static function summary(): array {
		return self::state()['last'];
	}

	/**
	 * Every identity the seam would give the page texts of $html (Identity::hashesIn(), what
	 * visitors wrote left out): what a collect of this page could make a row of.
	 *
	 * @return array<string,true>
	 */
	public function hashesOf( string $html ): array {
		return ( new Identity( $this->extractor, $this->hasher ) )->hashesIn( $html, false );
	}

	/**
	 * The page as a visitor gets it — but marked as the sweep's (Seam\SweepRequest) and past a
	 * page cache (a query string of its own) — or null when it did not answer 200 with a document.
	 */
	public static function fetch( string $url, string $id ): ?string {
		$response = wp_remote_get(
			add_query_arg( 'zl_sweep', $id, $url ),
			array(
				'timeout'   => self::FETCH_TIMEOUT,
				'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core's filter for a loopback.
				'headers'   => array(
					SweepRequest::HEADER => SweepRequest::header( $id ),
					'Cache-Control'      => 'no-cache',
				),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$html = (string) wp_remote_retrieve_body( $response );
		return HtmlSeam::looksLikeDocument( $html ) ? $html : null;
	}

	private static function forgetMisses( int $post_id ): void {
		$misses = get_option( self::MISSES_OPTION );
		if ( is_array( $misses ) && isset( $misses[ $post_id ] ) ) {
			unset( $misses[ $post_id ] );
			update_option( self::MISSES_OPTION, $misses, false );
		}
	}

	/**
	 * @param SweepLast $last
	 * @return SweepState
	 */
	private static function fresh( array $last ): array {
		return array(
			'busy'     => true,
			'phase'    => 'pages',
			'front'    => false,
			'cursor'   => 0,
			'after'    => '',
			'posts'    => 0,
			'failed'   => 0,
			'released' => 0,
			'learned'  => array(),
			'copies'   => array(),
			'last'     => $last,
		);
	}

	/** @param SweepState $state */
	private static function save( array $state ): void {
		update_option( self::STATE, $state, false );
	}

	/** @return SweepState */
	private static function state(): array {
		$row       = get_option( self::STATE );
		$row       = is_array( $row ) ? $row : array();
		$last      = is_array( $row['last'] ?? null ) ? $row['last'] : array();
		$last_norm = array(
			'at'        => (int) ( $last['at'] ?? 0 ),
			'posts'     => (int) ( $last['posts'] ?? 0 ),
			'failed'    => (int) ( $last['failed'] ?? 0 ),
			'released'  => (int) ( $last['released'] ?? 0 ),
			'templates' => (int) ( $last['templates'] ?? 0 ),
		);
		$learned = array();
		foreach ( is_array( $row['learned'] ?? null ) ? $row['learned'] : array() as $k => $v ) {
			$learned[ (string) $k ] = (bool) $v;
		}
		$copies = array();
		foreach ( is_array( $row['copies'] ?? null ) ? $row['copies'] : array() as $k => $list ) {
			$copies[ (string) $k ] = array_values( array_map( static fn( mixed $h ): string => is_scalar( $h ) ? (string) $h : '', (array) $list ) );
		}
		$state = array(
			'busy'     => ! empty( $row['busy'] ),
			'phase'    => is_string( $row['phase'] ?? null ) ? $row['phase'] : 'pages',
			'front'    => ! empty( $row['front'] ),
			'cursor'   => isset( $row['cursor'] ) && is_numeric( $row['cursor'] ) ? (int) $row['cursor'] : 0,
			'after'    => isset( $row['after'] ) && is_scalar( $row['after'] ) ? (string) $row['after'] : '',
			'posts'    => isset( $row['posts'] ) && is_numeric( $row['posts'] ) ? (int) $row['posts'] : 0,
			'failed'   => isset( $row['failed'] ) && is_numeric( $row['failed'] ) ? (int) $row['failed'] : 0,
			'released' => isset( $row['released'] ) && is_numeric( $row['released'] ) ? (int) $row['released'] : 0,
			'learned'  => $learned,
			'copies'   => $copies,
			'last'     => $last_norm,
		);
		if ( is_array( $row['dropped'] ?? null ) ) {
			$state['dropped'] = array_values( array_map( static fn( mixed $h ): string => is_scalar( $h ) ? (string) $h : '', $row['dropped'] ) );
		}
		return $state;
	}
}
