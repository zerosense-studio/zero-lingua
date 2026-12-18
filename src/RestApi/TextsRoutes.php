<?php
/**
 * REST routes of the theme & plugin texts editor (Admin\TextsPage): domains, entries, correct/delete/approve
 * one text, scan, AI drafts, .po export/import.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Core\AiQueue;
use ZeroLingua\Core\Hooks;
use ZeroLingua\Lang\Registry;
use ZeroLingua\License\License;
use ZeroLingua\ReviewerInvite\ReviewerInvite;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\TextCatalog;
use ZeroLingua\Translate\TextCorrections;
use ZeroLingua\Translate\TextPo;
use ZeroLingua\Translate\TextsAi;

final class TextsRoutes {

	use ValidatesLang;

	public function __construct(
		private readonly TextCatalog $catalog,
		private readonly TextCorrections $corrections,
		private readonly TextPo $po,
		private readonly Registry $registry,
		private readonly ?AiQueue $queue,
		private readonly ?License $license = null
	) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		$ns     = 'zero-lingua/v1';
		$can    = static fn(): bool => current_user_can( 'manage_options' );
		$domain = array( 'required' => true, 'type' => 'string' );
		$lang   = array(
			'required'          => true,
			'type'              => 'string',
			'validate_callback' => array( $this, 'validateLang' ),
		);
		$text   = array(
			'domain'  => $domain,
			'lang'    => $lang,
			'context' => array( 'type' => 'string', 'default' => '' ),
			'msgid'   => array( 'required' => true, 'type' => 'string' ),
		);
		$routes = array(
			'/texts/domains'       => array( 'GET', 'domains', array() ),
			'/texts/entries'       => array(
				'GET',
				'entries',
				array(
					'domain' => $domain,
					'lang'   => $lang,
					'filter' => array( 'type' => 'string', 'default' => 'all', 'enum' => array( 'all', 'untranslated', 'corrected', 'draft', 'pack' ) ),
					'search' => array( 'type' => 'string', 'default' => '' ),
					'page'   => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
				),
			),
			'/texts/entry'         => array(
				'POST',
				'set',
				$text + array(
					'forms'  => array( 'required' => true, 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					'review' => array( 'type' => 'string', 'default' => TranslationMemory::REVIEW_APPROVED, 'enum' => TextCorrections::REVIEWS ),
				),
			),
			'/texts/entry/delete'  => array( 'POST', 'delete', $text ),
			'/texts/entry/approve' => array( 'POST', 'approve', $text ),
			'/texts/scan'          => array(
				'POST',
				'scan',
				array(
					'domain'  => $domain,
					'restart' => array( 'type' => 'boolean', 'default' => false ),
				),
			),
			'/texts/ai'            => array(
				array( 'GET', 'POST' ),
				'ai',
				array(
					'domain' => $domain,
					'lang'   => $lang,
				),
			),
			'/texts/export'        => array(
				'GET',
				'export',
				array(
					'domain' => $domain,
					'lang'   => $lang,
				),
			),
			'/texts/import'        => array(
				'POST',
				'import',
				array(
					'domain'  => $domain,
					'lang'    => $lang,
					'content' => array( 'required' => true, 'type' => 'string' ),
				),
			),
		);
		foreach ( $routes as $path => [ $methods, $callback, $args ] ) {
			register_rest_route(
				$ns,
				$path,
				array(
					'methods'             => $methods,
					'callback'            => array( $this, $callback ),
					'permission_callback' => $can,
					'args'                => $args,
				)
			);
		}
	}

	public function domains(): \WP_REST_Response {
		$langs = array();
		foreach ( ReviewerInvite::scopeLanguages( $this->registry, $this->registry->enabled() ) as $l ) {
			$code    = self::str( $l['code'] ?? '' );
			$langs[] = array(
				'code'    => $code,
				'name'    => self::str( $l['native_name'] ?? $l['english_name'] ?? $code ),
				'default' => ! empty( $l['default'] ),
				'live'    => $this->registry->isLive( $code ),
			);
		}
		return new \WP_REST_Response(
			array(
				'domains' => $this->catalog->domains(),
				'langs'   => $langs,
				'ai'      => null !== $this->queue && ( $this->license ?? new License() )->knownUnlocked() && ( new \ZeroLingua\AI\AiSettings() )->hasKey(),
			)
		);
	}

	public function entries( \WP_REST_Request $req ): \WP_REST_Response {
		return new \WP_REST_Response( $this->catalog->entries( self::str( $req['domain'] ), self::str( $req['lang'] ), self::str( $req['filter'] ), self::str( $req['search'] ), self::num( $req['page'] ) ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function set( \WP_REST_Request $req ) {
		$forms = array();
		foreach ( (array) $req['forms'] as $f ) {
			$forms[] = self::str( $f );
		}
		$said = $this->corrections->setGettext( self::str( $req['domain'] ), self::str( $req['context'] ), self::str( $req['msgid'] ), self::str( $req['lang'] ), count( $forms ) > 1 ? $forms : ( $forms[0] ?? '' ), self::str( $req['review'] ), plural: $this->pluralOf( $req ) );
		return null === $said ? $this->row( $req ) : new \WP_Error( 'zl_text_refused', $said, array( 'status' => 400 ) );
	}

	public function delete( \WP_REST_Request $req ): \WP_REST_Response {
		$this->corrections->deleteGettext( self::str( $req['domain'] ), self::str( $req['context'] ), self::str( $req['msgid'] ), self::str( $req['lang'] ) );
		return $this->row( $req );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function approve( \WP_REST_Request $req ) {
		$row = $this->corrections->gettext( self::str( $req['domain'] ), self::str( $req['context'] ), self::str( $req['msgid'] ) )[ self::str( $req['lang'] ) ] ?? null;
		if ( null === $row ) {
			return new \WP_Error( 'zl_text_missing', __( 'There is no correction to approve.', 'zero-lingua' ), array( 'status' => 404 ) );
		}
		$forms = explode( "\0", $row['text'] );
		$said  = $this->corrections->setGettext( self::str( $req['domain'] ), self::str( $req['context'] ), self::str( $req['msgid'] ), self::str( $req['lang'] ), count( $forms ) > 1 ? $forms : $forms[0], TranslationMemory::REVIEW_APPROVED, $row['origin'], $this->pluralOf( $req ) );
		return null === $said ? $this->row( $req ) : new \WP_Error( 'zl_text_refused', $said, array( 'status' => 400 ) );
	}

	private function pluralOf( \WP_REST_Request $req ): ?string {
		return $this->catalog->plural( self::str( $req['domain'] ), self::str( $req['context'] ), self::str( $req['msgid'] ) );
	}

	public function scan( \WP_REST_Request $req ): \WP_REST_Response {
		return new \WP_REST_Response( $this->catalog->scanStep( self::str( $req['domain'] ), (bool) $req['restart'] ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function ai( \WP_REST_Request $req ) {
		if ( null === $this->queue ) {
			return new \WP_Error( 'zl_text_no_ai', __( 'The AI queue is not running on this site.', 'zero-lingua' ), array( 'status' => 409 ) );
		}
		$domain = self::str( $req['domain'] );
		$lang   = self::str( $req['lang'] );
		if ( 'POST' === $req->get_method() ) {
			if ( ! ( $this->license ?? new License() )->unlocked() ) {
				return new \WP_Error( 'license_required', __( 'AI translation is a Zerø Lingua Pro feature — activate your license to unlock it.', 'zero-lingua' ), array( 'status' => 403 ) );
			}
			if ( TextsAi::SOURCE === $lang ) {
				return new \WP_Error( 'zl_text_source', __( 'These texts are written in English: there is nothing to translate into English.', 'zero-lingua' ), array( 'status' => 400 ) );
			}
			// Whole, in one build of the list: paging would rebuild and sort the domain's
			// list once per page (TextCatalog::build()).
			$todo = $this->catalog->untranslated( $domain, $lang );
			$rows = array();
			foreach ( $todo['rows'] as $r ) {
				$plural = $r['plural'] ?? null;
				$rows[] = array(
					'context' => self::str( $r['context'] ?? '' ),
					'msgid'   => self::str( $r['msgid'] ?? '' ),
					'plural'  => null === $plural ? null : self::str( $plural ),
				);
			}
			$this->queue->enqueueTexts( TextsAi::job( $domain, $lang, $rows, $todo['nplurals'] ) );
		}
		return new \WP_REST_Response(
			array(
				'left'  => $this->queue->textsLeft( $domain, $lang ),
				'queue' => $this->queue->state(),
			)
		);
	}

	public function export( \WP_REST_Request $req ): \WP_REST_Response {
		$lang   = self::str( $req['lang'] );
		$locale = self::str( $this->registry->get( $lang )['locale'] ?? null, $lang );
		$domain = self::str( $req['domain'] );
		return new \WP_REST_Response(
			array(
				'filename' => sanitize_file_name( $domain . '-' . $locale . '.po' ),
				'content'  => $this->po->export( $domain, $lang, $locale ),
			)
		);
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function import( \WP_REST_Request $req ) {
		$content = self::str( $req['content'] );
		$max     = self::num( Hooks::filter( 'zero_lingua/import_max_bytes', 8 * 1024 * 1024 ) );
		if ( strlen( $content ) > $max ) {
			/* translators: %d: the import size limit in MB (filter zero_lingua_import_max_bytes). */
			return new \WP_Error( 'zl_import_too_large', sprintf( __( 'Import is too large (max %d MB).', 'zero-lingua' ), max( 1, (int) round( $max / 1048576 ) ) ), array( 'status' => 413 ) );
		}
		$out = $this->po->import( self::str( $req['domain'] ), self::str( $req['lang'] ), $content );
		return '' === $out['error'] ? new \WP_REST_Response( $out ) : new \WP_Error( 'zl_text_po', $out['error'], array( 'status' => 400 ) );
	}

	/** The text's correction as it stands now, per the request's language. */
	private function row( \WP_REST_Request $req ): \WP_REST_Response {
		$row = $this->corrections->gettext( self::str( $req['domain'] ), self::str( $req['context'] ), self::str( $req['msgid'] ) )[ self::str( $req['lang'] ) ] ?? null;
		return new \WP_REST_Response(
			array(
				'correction' => null === $row ? null : array(
					'text'   => explode( "\0", $row['text'] )[0],
					'forms'  => explode( "\0", $row['text'] ),
					'review' => $row['review'],
					'origin' => $row['origin'],
				),
			)
		);
	}

	private static function str( mixed $value, string $default = '' ): string {
		return is_scalar( $value ) ? (string) $value : $default;
	}

	private static function num( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}
}
