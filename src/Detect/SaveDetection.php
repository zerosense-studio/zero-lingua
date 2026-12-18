<?php
/**
 * Which language a post or term is written in, judged when a person saves it from wp-admin or REST
 * (docs/LANGUAGE-DETECT-DESIGN.md §2: never on a visit, cron, import or WP-CLI).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\Verdicts;

final class SaveDetection {

	/** Seconds of detection one request may spend before the rest is left for the scan. */
	public const BUDGET = 0.020;

	/** @var array<string,array{0:string,1:int}> "kind:id" => [kind, id], in the order saved */
	private array $queue = array();

	private bool $armed = false;

	/** @var \Closure():list<string> */
	private \Closure $post_types;

	/** @var \Closure():list<string> */
	private \Closure $taxonomies;

	/** @var \Closure():array{autosave:bool,cron:bool,import:bool,cli:bool,admin:bool,rest:bool} */
	private \Closure $request;

	/** @var \Closure():float */
	private \Closure $clock;

	/**
	 * @param callable():list<string>                                                              $post_types the types the plugin translates
	 * @param callable():list<string>                                                              $taxonomies the taxonomies the plugin translates
	 * @param callable():array{autosave:bool,cron:bool,import:bool,cli:bool,admin:bool,rest:bool}|null $request    self::request() by default
	 * @param callable():float|null                                                                $clock      microtime( true ) by default
	 */
	public function __construct(
		private readonly Judge $judge,
		private readonly Scan $scan,
		private readonly Verdicts $verdicts,
		private readonly Registry $registry,
		callable $post_types,
		callable $taxonomies,
		?callable $request = null,
		?callable $clock = null
	) {
		$this->post_types = \Closure::fromCallable( $post_types );
		$this->taxonomies = \Closure::fromCallable( $taxonomies );
		$this->request    = null !== $request ? \Closure::fromCallable( $request ) : static fn(): array => self::request();
		$this->clock      = null !== $clock ? \Closure::fromCallable( $clock ) : static fn(): float => microtime( true );
	}

	/**
	 * What kind of request this is, read from WordPress.
	 *
	 * @return array{autosave:bool,cron:bool,import:bool,cli:bool,admin:bool,rest:bool}
	 */
	public static function request(): array {
		return array(
			'autosave' => defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE,
			'cron'     => function_exists( 'wp_doing_cron' ) && wp_doing_cron(),
			'import'   => defined( 'WP_IMPORTING' ) && WP_IMPORTING,
			'cli'      => defined( 'WP_CLI' ) && WP_CLI,
			'admin'    => is_admin(),
			'rest'     => defined( 'REST_REQUEST' ) && REST_REQUEST,
		);
	}

	/**
	 * May a save in this request be judged? Pure.
	 *
	 * @param array{autosave:bool,cron:bool,import:bool,cli:bool,admin:bool,rest:bool} $request
	 */
	public static function allowed( array $request ): bool {
		if ( ! empty( $request['autosave'] ) || ! empty( $request['cron'] ) || ! empty( $request['import'] ) || ! empty( $request['cli'] ) ) {
			return false;
		}
		return ! empty( $request['admin'] ) || ! empty( $request['rest'] );
	}

	/**
	 * `save_post`, after every collector. Core can hand null for the post
	 * (tests/unit/PostHookNullPostTest.php): nothing to judge then.
	 *
	 * @param mixed $post_id
	 * @param mixed $post
	 */
	public function onSavePost( $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) || ! in_array( $post->post_type, ( $this->post_types )(), true ) ) {
			return;
		}
		$this->queue( PostAbsent::POST, $post_id );
	}

	/**
	 * `created_term` / `edited_term`.
	 *
	 * @param mixed $term_id
	 * @param mixed $tt_id
	 * @param mixed $taxonomy
	 */
	public function onTerm( $term_id, $tt_id = 0, $taxonomy = '' ): void {
		$tax = is_scalar( $taxonomy ) ? (string) $taxonomy : '';
		if ( ! in_array( $tax, ( $this->taxonomies )(), true ) ) {
			return;
		}
		$this->queue( PostAbsent::TERM, is_numeric( $term_id ) ? (int) $term_id : 0 );
	}

	/**
	 * `before_delete_post`: a deleted post takes its verdict with it — only for a type that can
	 * have one, so emptying a trash of revisions costs nothing.
	 *
	 * @param mixed $post_id
	 * @param mixed $post
	 */
	public function onDeletePost( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && ! in_array( $post->post_type, ( $this->post_types )(), true ) ) {
			return;
		}
		$this->verdicts->forget( PostAbsent::POST, is_numeric( $post_id ) ? (int) $post_id : 0 );
	}

	/** @param mixed $term_id */
	public function onDeleteTerm( $term_id ): void {
		$this->verdicts->forget( PostAbsent::TERM, is_numeric( $term_id ) ? (int) $term_id : 0 );
	}

	/** `shutdown`: judge the queue within the request's budget; leave the rest for the scan. */
	public function run(): void {
		$spent = 0.0;
		while ( array() !== $this->queue ) {
			[ $kind, $id ] = array_shift( $this->queue );
			if ( $spent >= self::BUDGET ) {
				$this->scan->defer( $kind, $id );
				continue;
			}
			$started = ( $this->clock )();
			try {
				$this->judge->judge( $kind, $id );
			} catch ( \Throwable $e ) {
				error_log( '[ZeroLingua] Written-language detection at save: ' . $kind . ':' . $id . ' is left for the scan: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a detection that fails is a defect somebody has to see.
				$this->scan->defer( $kind, $id );
			}
			$spent += ( $this->clock )() - $started;
		}
		$this->armed = false;
	}

	private function queue( string $kind, int $id ): void {
		if ( $id <= 0 || ! self::allowed( ( $this->request )() ) || count( $this->registry->enabled() ) < 2 ) {
			return;
		}
		$this->queue[ $kind . ':' . $id ] = array( $kind, $id );
		if ( ! $this->armed ) {
			$this->armed = true;
			add_action( 'shutdown', array( $this, 'run' ) );
		}
	}
}
