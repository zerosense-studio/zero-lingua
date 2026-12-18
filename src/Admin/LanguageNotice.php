<?php
/**
 * «This content looks written in English», said where a person edits it, in the four places a
 * stored verdict shows (post box, term form, list column tag, list filter), all asking
 * Detect\Verdict::notice() (docs/LANGUAGE-DETECT-DESIGN.md §5). The role swap is offered only
 * via its hooks; this class writes no document. Each action is a nonce'd admin-post with core's
 * capability. Built only while the plugin is awake: under WPML the buttons would change nothing.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Detect\Judge;
use ZeroLingua\Detect\Verdict;
use ZeroLingua\Detect\Detector;
use ZeroLingua\Detect\SwapPlan;
use ZeroLingua\Lang\Catalog;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\Verdicts;

final class LanguageNotice {

	/** «Publish it only in L». */
	public const ONLY = 'zero_lingua_language_only';

	/** «It is in D». */
	public const DISMISS = 'zero_lingua_language_dismiss';

	/** «Switch to D and keep L as a translation». */
	public const SWAP = 'zero_lingua_language_swap';

	/** The post list filter's value. */
	public const FILTER_VALUE = 'written:other';

	public function __construct(
		private readonly Registry $registry,
		private readonly Verdicts $verdicts,
		private readonly ContentLanguages $languages
	) {}

	public function register(): void {
		foreach ( array( self::ONLY, self::DISMISS, self::SWAP ) as $action ) {
			add_action( 'admin_post_' . $action, array( $this, 'onAction' ) );
		}
	}

	/**
	 * Which notice this object has, or null.
	 *
	 * @return array{notice:string,row:array<string,mixed>,site:string,default:string}|null
	 */
	public function decide( string $kind, int $id ): ?array {
		$row = $this->verdicts->get( $kind, $id );
		if ( null === $row ) {
			return null;
		}
		$enabled = ContentLanguages::enabledCodes( $this->registry );
		$default = self::str( $this->registry->default()['code'] ?? '' );
		$notice  = Verdict::notice( $row, $enabled, $default, Judge::dismissed( $kind, $id ), $this->languages->writtenIn( $kind, $id ) );
		if ( null === $notice ) {
			return null;
		}
		return array(
			'notice'  => $notice,
			'row'     => $row,
			'site'    => Verdict::siteLanguage( $row, $enabled ),
			'default' => $default,
		);
	}

	/** The notice with its buttons, or '' when there is nothing to say. */
	public function html( string $kind, int $id ): string {
		$decided = $this->decide( $kind, $id );
		if ( null === $decided ) {
			return '';
		}
		$row     = $decided['row'];
		$default = $this->name( $decided['default'] );
		$dismiss = sprintf(
			'<a class="zl-written__dismiss" href="%s">%s</a>',
			esc_url( $this->actionUrl( self::DISMISS, $kind, $id, array( 'fingerprint' => self::str( $row['fingerprint'] ?? '' ), 'detected' => self::str( $row['detected'] ?? '' ) ) ) ),
			/* translators: %s: the site's default language, in its own name. */
			esc_html( sprintf( __( 'It is in %s', 'zero-lingua' ), $default ) )
		);

		if ( Verdict::FOREIGN === $decided['notice'] ) {
			$lang = $this->name( self::str( $row['detected'] ?? '' ) );
			return sprintf(
				'<div class="zl-written zl-written--foreign"><p>%s</p><p><a href="%s">%s</a> · %s</p></div>',
				/* translators: %s: a language the site does not have, by name (Deutsch). */
				esc_html( sprintf( __( 'This looks like %s, which is not on your site.', 'zero-lingua' ), $lang ) ),
				esc_url( admin_url( 'admin.php?page=zero-lingua' ) ),
				/* translators: %s: a language the site does not have, by name. */
				esc_html( sprintf( __( 'Add %s', 'zero-lingua' ), $lang ) ),
				$dismiss
			);
		}

		$site    = $decided['site'];
		$lang    = $this->name( $site );
		$buttons = sprintf(
			'<a class="button button-small" href="%s">%s</a>',
			esc_url( $this->actionUrl( self::ONLY, $kind, $id, array( 'lang' => $site ) ) ),
			/* translators: %s: the language the content looks written in, by name. */
			esc_html( sprintf( __( 'Publish it only in %s', 'zero-lingua' ), $lang ) )
		);
		if ( null !== SwapPlan::proposal( $kind, $id ) ) {
			// «Switch» only keeps a proposal (RoleSwap::onRequested); say where it waits.
			$buttons .= ' ' . sprintf(
				'%s <a href="%s">%s</a>',
				/* translators: %s: the site's default language, by name. */
				esc_html( sprintf( __( 'The switch to %s is waiting for your review in the console.', 'zero-lingua' ), $default ) ),
				esc_url( BuilderPanel::scopeUrl( 'written' ) ),
				esc_html__( 'Open console', 'zero-lingua' )
			);
		} elseif ( $this->swapAvailable( $kind, $id, $site ) ) {
			$buttons .= ' ' . sprintf(
				'<a class="button button-small" href="%s">%s</a>',
				esc_url( $this->actionUrl( self::SWAP, $kind, $id, array( 'lang' => $site ) ) ),
				/* translators: 1: the site's default language, by name; 2: the language the content looks written in. */
				esc_html( sprintf( __( 'Switch to %1$s and keep %2$s as a translation', 'zero-lingua' ), $default, $lang ) )
			);
		}
		return sprintf(
			'<div class="zl-written zl-written--offer"><p>%s</p><p>%s %s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: the language the content looks written in; 2: how sure the detector is (probable, high confidence); 3: the site's default language. */
					__( 'This content looks written in %1$s (%2$s). Your main language is %3$s.', 'zero-lingua' ),
					$lang,
					Detector::HIGH === $row['level'] ? __( 'high confidence', 'zero-lingua' ) : __( 'probable', 'zero-lingua' ),
					$default
				)
			),
			$buttons,
			$dismiss
		);
	}

	/** The list column's tag — «English?», the language by its name (L26722) — or ''. */
	public function tag( string $kind, int $id ): string {
		$decided = $this->decide( $kind, $id );
		if ( null === $decided ) {
			return '';
		}
		$code = Verdict::FOREIGN === $decided['notice'] ? self::str( $decided['row']['detected'] ?? '' ) : $decided['site'];
		return sprintf(
			'<span class="zl-langchip zl-langchip--written" title="%s">%s</span>',
			/* translators: %s: the language the content looks written in, by name. */
			esc_attr( sprintf( __( 'Looks written in %s', 'zero-lingua' ), $this->name( $code ) ) ),
			esc_html( $this->name( $code ) . '?' )
		);
	}

	/**
	 * Read every verdict a list screen is about to show, in one query.
	 *
	 * @param int[] $ids
	 */
	public function prime( string $kind, array $ids ): void {
		$this->verdicts->prime( $kind, $ids );
	}

	/** The post list filter's subquery (Admin\PostListColumn). */
	public function flaggedIdsSql( string $kind = PostAbsent::POST ): string {
		return $this->verdicts->flaggedIdsSql( $kind, self::str( $this->registry->default()['code'] ?? '' ) );
	}

	/** `admin_post_*`: the nonce and the capability, then handle(), then back where the person was. */
	public function onAction(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below, per action and object.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$kind   = isset( $_GET['kind'] ) && PostAbsent::TERM === $_GET['kind'] ? PostAbsent::TERM : PostAbsent::POST;
		$id     = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		$args   = array();
		foreach ( array( 'lang', 'fingerprint', 'detected' ) as $key ) {
			$args[ $key ] = isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		// phpcs:enable
		check_admin_referer( self::nonceAction( $action, $kind, $id, $args ) );
		if ( ! self::may( $kind, $id ) ) {
			wp_die( esc_html__( 'You cannot do that.', 'zero-lingua' ), '', array( 'response' => 403 ) );
		}
		$refused = $this->handle( $action, $kind, $id, $args );
		if ( null !== $refused ) {
			wp_die( esc_html( $refused ), '', array( 'response' => 400 ) );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * THE ACTION, once its nonce and capability were checked: null when done, else why not.
	 *
	 * @param array<string,string> $args lang | fingerprint, detected
	 */
	public function handle( string $action, string $kind, int $id, array $args ): ?string {
		if ( $id <= 0 ) {
			return __( 'Nothing to act on.', 'zero-lingua' );
		}
		if ( self::DISMISS === $action ) {
			$fingerprint = (string) ( $args['fingerprint'] ?? '' );
			$detected    = Registry::sanitizeCode( (string) ( $args['detected'] ?? '' ) );
			if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $fingerprint ) || '' === $detected ) {
				return __( 'That notice is not there any more.', 'zero-lingua' );
			}
			Judge::dismiss( $kind, $id, $fingerprint, $detected );
			return null;
		}
		$lang = Registry::sanitizeCode( (string) ( $args['lang'] ?? '' ) );
		if ( '' === $lang || ! $this->registry->isEnabled( $lang ) || $lang === self::str( $this->registry->default()['code'] ?? '' ) ) {
			return __( 'That language is not one of this site\'s other languages.', 'zero-lingua' );
		}
		if ( self::ONLY === $action ) {
			$this->languages->save( $kind, $id, array( $lang ) );
			$this->languages->saveWrittenIn( $kind, $id, $lang );
			return null;
		}
		if ( self::SWAP === $action ) {
			if ( ! $this->swapAvailable( $kind, $id, $lang ) ) {
				return __( 'Switching languages is not available for this content.', 'zero-lingua' );
			}
			Hooks::action( 'zero_lingua/role_swap_requested', $kind, $id, $lang );
			return null;
		}
		return __( 'Unknown action.', 'zero-lingua' );
	}

	/** May the current user act on this object? The capability core's own edit screen asks. */
	public static function may( string $kind, int $id ): bool {
		return $id > 0 && current_user_can( PostAbsent::TERM === $kind ? 'edit_term' : 'edit_post', $id );
	}

	/**
	 * The nonce action of one button: the action, the object and what it would write — a nonce
	 * for «only in English» on post 12 is not a nonce for «only in Catalan», nor for post 13.
	 *
	 * @param array<string,string> $args
	 */
	public static function nonceAction( string $action, string $kind, int $id, array $args ): string {
		$what = self::DISMISS === $action ? (string) ( $args['fingerprint'] ?? '' ) . '|' . (string) ( $args['detected'] ?? '' ) : (string) ( $args['lang'] ?? '' );
		return $action . ':' . $kind . ':' . $id . ':' . $what;
	}

	private function swapAvailable( string $kind, int $id, string $lang ): bool {
		return true === Hooks::filter( 'zero_lingua/role_swap_available', false, $kind, $id, $lang );
	}

	/** @param array<string,string> $args */
	private function actionUrl( string $action, string $kind, int $id, array $args ): string {
		$query = array(
			'action' => $action,
			'kind'   => $kind,
			'id'     => $id,
		) + $args;
		return wp_nonce_url( admin_url( 'admin-post.php?' . http_build_query( $query ) ), self::nonceAction( $action, $kind, $id, $args ) );
	}

	/** A language by its own name: the site's, the catalog's, PHP's, or its code. */
	public function name( string $code ): string {
		$lang   = $this->registry->get( $code ) ?? Catalog::entry( $code );
		$native = is_array( $lang ) ? self::str( $lang['native_name'] ?? '' ) : '';
		if ( '' !== $native ) {
			return $native;
		}
		if ( class_exists( '\Locale' ) ) {
			$named = \Locale::getDisplayLanguage( $code, $code );
			if ( '' !== $named && $named !== $code ) {
				return $named;
			}
		}
		return strtoupper( $code );
	}

	private static function str( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
