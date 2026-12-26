<?php
/**
 * The public function API; documented for callers in docs/HOOKS.md. Grows slowly: adding is compatible,
 * removing is not.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

use ZeroLingua\Frontend\CodeStrings;
use ZeroLingua\Frontend\LinkLocalizer;
use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\LanguageSwitch;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HostMap;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Store\IdAliases;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\TermRoutes;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\Resolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'zero_lingua_current_language' ) ) {
	/**
	 * The language code this request is SERVED in (`de`), never '' or null; WPML's `icl_get_current_language()`.
	 * Known from `plugins_loaded` 20 (Router::primeLanguage()).
	 */
	function zero_lingua_current_language(): string {
		return ( Context::published() ?? new Context( new Registry() ) )->code();
	}
}

if ( ! function_exists( 'zero_lingua_is_default_language' ) ) {
	/**
	 * Whether this request is served in the site's DEFAULT (source) language. A question about
	 * the language, not the URL: true under a prefixed default too. Same WHEN/WHERE caveats as
	 * zero_lingua_current_language().
	 */
	function zero_lingua_is_default_language(): bool {
		return ( Context::published() ?? new Context( new Registry() ) )->isDefault();
	}
}

if ( ! function_exists( 'zero_lingua_languages' ) ) {
	/**
	 * The LIVE languages, in the admin's order: a merely enabled language's URLs bounce, so it is left out. A
	 * list, not a map: "what do I loop over".
	 *
	 * @return array<int,array{code:string,name:string,locale:string,hreflang:string,default:bool}>
	 */
	function zero_lingua_languages(): array {
		$registry = new Registry();
		$out      = array();
		foreach ( $registry->live() as $lang ) {
			$code        = isset( $lang['code'] ) && is_scalar( $lang['code'] ) ? (string) $lang['code'] : '';
			$native_name = isset( $lang['native_name'] ) && is_scalar( $lang['native_name'] ) ? (string) $lang['native_name'] : $code;
			$locale      = isset( $lang['locale'] ) && is_scalar( $lang['locale'] ) ? (string) $lang['locale'] : $code;
			$out[]       = array(
				'code'     => $code,
				'name'     => $native_name,
				'locale'   => $locale,
				'hreflang' => $registry->hreflang( $lang ),
				'default'  => ! empty( $lang['default'] ),
			);
		}
		return $out;
	}
}

if ( ! function_exists( 'zero_lingua_text' ) ) {
	/**
	 * Translate (and register, site-global) a string that lives in PHP; WPML's `icl_t()`. Returns the approved
	 * translation or the string unchanged; it cannot fail.
	 *
	 * @param string|null $text  The string, exactly as it should read in the source; null is empty text.
	 * @param string      $group A name of your own that the string belongs to, or '' for none.
	 */
	function zero_lingua_text( ?string $text, string $group = '' ): string {
		if ( null === $text ) {
			return '';
		}
		$strings = CodeStrings::published();
		return null === $strings ? $text : $strings->translate( $text, $group );
	}
}

if ( ! function_exists( 'zero_lingua_register_texts' ) ) {
	/**
	 * Register static PHP strings in one batch without translating them (no TextGate/Resolver work).
	 * Warm requests short-circuit in O(1); safe to call on `init` or `admin_init`.
	 *
	 * @param array<int|string,mixed> $texts Source strings to register; non-strings and empty values are ignored.
	 * @param string                  $group Optional group name, or '' for none.
	 */
	function zero_lingua_register_texts( array $texts, string $group = '' ): void {
		CodeStrings::published()?->registerTexts( $texts, $group );
	}
}

if ( ! function_exists( 'zero_lingua_get_translation' ) ) {
	/**
	 * LOOK UP the stored translation of a string, without registering it: for generators (PDF, CSV) that read raw
	 * values. Names its language and answers plain TEXT when the source has no markup.
	 *
	 * @param string|null $text  The SOURCE string, exactly as it is stored (as it was registered).
	 * @param string      $lang  Language code to answer in.
	 * @param string      $group The group it was registered under, or '' for none.
	 * @return string|null The approved translation, or null.
	 */
	function zero_lingua_get_translation( ?string $text, string $lang, string $group = '' ): ?string {
		if ( null === $text || '' === $text ) {
			return null;
		}
		// sanitizeCode, not sanitize_key — same reason zero_lingua_permalink() uses
		// it: codes carry case (a regional es_MX), and sanitize_key() lowercases,
		// which answers null for a language the site actually serves.
		$lang = Registry::sanitizeCode( $lang );
		if ( '' === $lang ) {
			return null;
		}
		$registry = new Registry();
		if ( ! $registry->isEnabled( $lang ) ) {
			return null;
		}
		$hasher    = new Hasher();
		$extractor = new Extractor( $hasher );
		if ( '' !== $group ) {
			// The group's own row, read the way Frontend\TextGate serves it (one standing-alone
			// context, approved only), and put back through the same tail.
			$unit = $extractor->unit( $text );
			if ( null === $unit ) {
				return null;
			}
			$tm      = new TranslationMemory();
			$context = TranslationMemory::groupContext( $group );
			$row     = $tm->reader()->ownTexts( array( (string) $unit['hash'] ), $lang, array( $context ) )[ $context . '|' . (string) $unit['hash'] ] ?? null;
			if ( null === $row ) {
				return null;
			}
			$out = ( new Resolver( $extractor, $tm, $hasher ) )->translateStored( $text, $unit, $row['text'], $row['order'] );
			// Text, as below: the source carries no tag, so neither does the answer.
			return null !== $out && false === strpos( $text, '<' ) ? html_entity_decode( wp_strip_all_tags( $out ), ENT_QUOTES, 'UTF-8' ) : $out;
		}
		// The DEFAULT language is the source: there is no translation row to find,
		// and answering the source here would contradict the null contract above.
		$default      = $registry->default();
		$default_code = isset( $default['code'] ) && is_scalar( $default['code'] ) ? (string) $default['code'] : '';
		if ( $default_code === $lang ) {
			return null;
		}
		$resolver  = new Resolver( $extractor, new TranslationMemory(), $hasher );
		// `plain` — the caller is not writing HTML. Same narrowing the dynamic-data
		// seam uses: when the SOURCE carries no markup the answer is forced to text,
		// which is both the shape the source arrived in and inert wherever it lands.
		// '' and not null: a text of no place, which the page being served has no say in.
		return $resolver->translateText( $text, $lang, false, false, '', true );
	}
}

if ( ! function_exists( 'zero_lingua_permalink' ) ) {
	/**
	 * The URL this site SERVES for a post in a language (get_permalink()'s translated twin): the translated slug
	 * or the prefixed source path, both real.
	 */
	function zero_lingua_permalink( int $post_id, string $lang ): ?string {
		// sanitizeCode, not sanitize_key: codes carry case (a regional es_MX),
		// and lowercasing one would answer null for a language the site serves.
		$lang = Registry::sanitizeCode( $lang );
		if ( $post_id <= 0 || '' === $lang ) {
			return null;
		}
		$registry = new Registry();
		$row      = $registry->get( $lang );
		if ( null === $row ) {
			return null;
		}
		// The default language is its get_permalink(), so null; except under the prefixed-default
		// switch or a dedicated default host, where the served URL (forPost()) is the answer.
		$default_code = $registry->default()['code'] ?? '';
		if ( ( is_scalar( $default_code ) ? (string) $default_code : '' ) === $lang && ! $registry->defaultPrefixed() && null === HostMap::defaultHostMove( $lang ) ) {
			return null;
		}
		if ( ! $registry->isLive( $lang ) ) {
			return null;
		}
		// A post that does not exist in this language has no URL there: it 301s. One
		// autoloaded option read on a site that restricted nothing, and no query.
		if ( ! ( new PostAbsent() )->serves( PostAbsent::POST, $post_id, $lang ) ) {
			return null;
		}
		// The routes table indexes drafts ON PURPOSE (so the router can refuse
		// them by name); a URL nobody can visit is not an answer.
		if ( ! is_post_publicly_viewable( $post_id ) ) {
			return null;
		}
		$permalink_structure = get_option( 'permalink_structure' );
		if ( ! is_scalar( $permalink_structure ) || '' === (string) $permalink_structure ) {
			return null;
		}
		$source = LinkLocalizer::sourcePermalink( $post_id );
		if ( '' === $source ) {
			return null;
		}
		$urls = new LocalizedUrl( $registry, new Routes(), new TermRoutes(), new UrlBases() );
		$url  = $urls->forPost( $post_id, $row, $source );
		$host = HostMap::hostFor( $lang );
		// forPost() hands $source back verbatim in its refuse branches, or when $source already
		// sits on this language's dedicated host.
		return ( $url !== $source || ( null !== $host && HostMap::authorityOfUrl( $url ) === $host ) ) ? $url : null;
	}
}

if ( ! function_exists( 'zero_lingua_post_languages' ) ) {
	/**
	 * The ENABLED languages a post exists in, in the admin's order (all, unless its owner or a WPML import
	 * narrowed it). Enabled, not live: intersect with zero_lingua_languages(), or ask zero_lingua_permalink().
	 *
	 * @return string[]
	 */
	function zero_lingua_post_languages( int $post_id ): array {
		if ( $post_id <= 0 || ! get_post( $post_id ) ) {
			return array();
		}
		return ( new ContentLanguages( new Registry(), new PostAbsent() ) )->languagesOf( PostAbsent::POST, $post_id );
	}
}

if ( ! function_exists( 'zero_lingua_switch_language' ) ) {
	/**
	 * Speak $code until zero_lingua_restore_language(), for rendering something that is not the current page (an
	 * email, a PDF). False for a language not enabled.
	 */
	function zero_lingua_switch_language( string $code ): bool {
		$switch = LanguageSwitch::published();
		return null !== $switch && $switch->to( $code );
	}
}

if ( ! function_exists( 'zero_lingua_restore_language' ) ) {
	/**
	 * Unwind one `zero_lingua_switch_language()`. Returns false when there was
	 * nothing to unwind, so an unbalanced restore is a no-op rather than a way to
	 * pop somebody else's switch.
	 */
	function zero_lingua_restore_language(): bool {
		$switch = LanguageSwitch::published();
		return null !== $switch && $switch->back();
	}
}

if ( ! function_exists( 'zero_lingua_recollector' ) ) {
	/** The re-collect pass this boot wired (Core\Recollector), or null before boot or while dormant. */
	function zero_lingua_recollector(): ?\ZeroLingua\Core\Recollector {
		return \ZeroLingua\Core\Plugin::recollector();
	}
}

if ( ! function_exists( 'zero_lingua_ai_queue' ) ) {
	/**
	 * The AI work queue this boot wired (Core\AiQueue), or null before boot or while dormant. Same reason as
	 * zero_lingua_recollector(): WP-CLI (`wp eval 'zero_lingua_ai_queue()->drain();'`) and the regression checks.
	 */
	function zero_lingua_ai_queue(): ?\ZeroLingua\Core\AiQueue {
		return \ZeroLingua\Core\Plugin::aiQueue();
	}
}

if ( ! function_exists( 'zero_lingua_default_language' ) ) {
	/**
	 * The site's default language code — the language content is written in and the one served without a prefix
	 * (unless the prefixed-default switch is on). The equivalent of WPML's `wpml_default_language` filter.
	 */
	function zero_lingua_default_language(): string {
		$code = ( new Registry() )->default()['code'] ?? '';
		return is_scalar( $code ) ? (string) $code : '';
	}
}

if ( ! function_exists( 'zero_lingua_canonical_id' ) ) {
	/**
	 * The id that answers for $id now: its canonical id when $id is a merged WPML copy (Store\IdAliases), $id
	 * otherwise; memoized per request. `post` and `term` are separate id sequences; any other kind answers `$id`.
	 *
	 * @param int    $id   A post or term id.
	 * @param string $kind `post` or `term`.
	 */
	function zero_lingua_canonical_id( int $id, string $kind = 'post' ): int {
		$code = IdAliases::kind( $kind );
		return null === $code || $id <= 0 ? $id : ( new IdAliases() )->canonical( $code, $id );
	}
}

if ( ! function_exists( 'zero_lingua_order_language' ) ) {
	/**
	 * The language a WooCommerce order was placed in, or '' when it names none (an order older than the plugin's
	 * order language).
	 *
	 * @param int|\WC_Order $order
	 */
	function zero_lingua_order_language( $order ): string {
		return \ZeroLingua\Woo\OrderLanguage::of( $order );
	}
}

if ( ! function_exists( 'zero_lingua_set_order_language' ) ) {
	/**
	 * Put a language on an order and save it. False for a language not enabled or a non-order. With `$save =
	 * false` the language is only set on the object you pass (a WC_Order), for code that saves it itself.
	 *
	 * @param int|\WC_Order $order
	 * @param bool          $save  Save the order now (the default), or leave it to the caller.
	 */
	function zero_lingua_set_order_language( $order, string $lang, bool $save = true ): bool {
		$registry = new Registry();
		return ( new \ZeroLingua\Woo\OrderLanguage( $registry, Context::published() ?? new Context( $registry ) ) )->set( $order, $lang, $save );
	}
}

if ( ! function_exists( 'zero_lingua_order_item_name' ) ) {
	/**
	 * An order line's name in a language (the order's, or `$lang`), as the site serves it, as TEXT, for documents
	 * built outside the emails. The stored name when there is nothing better.
	 *
	 * @param object      $item A WC_Order_Item (a product line, usually).
	 * @param string|null $lang A language code, or null for the order's own.
	 */
	function zero_lingua_order_item_name( $item, ?string $lang = null ): string {
		if ( ! is_object( $item ) || ! method_exists( $item, 'get_name' ) ) {
			return '';
		}
		$name = (string) $item->get_name();
		if ( null === $lang ) {
			$lang = method_exists( $item, 'get_order_id' ) ? \ZeroLingua\Woo\OrderLanguage::of( (int) $item->get_order_id() ) : '';
		}
		$lang     = Registry::sanitizeCode( $lang );
		$registry = new Registry();
		if ( '' === $name || '' === $lang || ! $registry->isEnabled( $lang ) ) {
			return $name;
		}
		$hasher   = new Hasher();
		$resolver = new Resolver( new Extractor( $hasher ), new TranslationMemory(), $hasher );
		$texts    = new \ZeroLingua\Woo\OrderItemText(
			Context::published() ?? new Context( $registry ),
			// `plain`, as zero_lingua_get_translation() answers: a document is not HTML.
			static fn( string $text, string $in ): ?string => $resolver->translateText( $text, $in, false, false, '', true )
		);
		return $texts->nameIn( $name, $item, $lang ) ?? $name;
	}
}

if ( ! function_exists( 'zero_lingua_post_title' ) ) {
	/**
	 * A post's RAW title as served in a language (approved translation, or as written), without
	 * the_title's formatting. A retired WPML id answers for its canonical post. Null for a
	 * non-post or a language not enabled. Registers nothing; context-free.
	 */
	function zero_lingua_post_title( int $post_id, string $lang ): ?string {
		$lang = Registry::sanitizeCode( $lang );
		if ( $post_id <= 0 || '' === $lang || ! ( new Registry() )->isEnabled( $lang ) ) {
			return null;
		}
		$post = get_post( zero_lingua_canonical_id( $post_id ) );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		$title = (string) $post->post_title;
		// A post kept in the original has no other title.
		return '' === $title || \ZeroLingua\Seo\OriginalOnly::covers( PostAbsent::POST, $post->ID ) ? $title : ( zero_lingua_get_translation( $title, $lang ) ?? $title );
	}
}

if ( ! function_exists( 'zero_lingua_post_search_text' ) ) {
	/**
	 * A post's text as a language shows it, plain, one text per line, for a search index of its
	 * own (SearchWP, Relevanssi, FiboSearch): what a visitor gets served, or in the default language
	 * the texts the plugin collected. '' for a non-post, a language not live or one the post is
	 * absent from. Does not ask who may read the post. Registers nothing; context-free. See docs/HOOKS.md.
	 */
	function zero_lingua_post_search_text( int $post_id, string $lang ): string {
		$lang     = Registry::sanitizeCode( $lang );
		$registry = new Registry();
		$id       = $post_id > 0 ? zero_lingua_canonical_id( $post_id ) : 0;
		if ( $id <= 0 || '' === $lang || ! $registry->isLive( $lang ) || ! get_post( $id ) || ! ( new PostAbsent() )->serves( PostAbsent::POST, $id, $lang ) ) {
			return '';
		}
		$default_code = $registry->default()['code'] ?? '';
		$texts        = $lang === ( is_scalar( $default_code ) ? (string) $default_code : '' ) || \ZeroLingua\Seo\OriginalOnly::covers( PostAbsent::POST, $id ) ? \ZeroLingua\Store\SearchClause::sourceTexts( $id ) : \ZeroLingua\Store\SearchClause::servedTexts( $id, $lang );
		return implode( "\n", array_filter( array_map( static fn( $text ): string => trim( html_entity_decode( wp_strip_all_tags( (string) preg_replace( Hasher::TOKEN_RE, ' ', (string) $text ) ), ENT_QUOTES, 'UTF-8' ) ), $texts ) ) );
	}
}

if ( ! function_exists( 'zero_lingua_switch_to_order' ) ) {
	/**
	 * Switch the request to an order's language, for a document built outside the checkout (a PDF, an export, a
	 * message sent from cron). Undo it with zero_lingua_restore_language(), as for zero_lingua_switch_language().
	 *
	 * @param int|\WC_Order $order
	 */
	function zero_lingua_switch_to_order( $order ): bool {
		$lang = \ZeroLingua\Woo\OrderLanguage::of( $order );
		return '' !== $lang && zero_lingua_switch_language( $lang );
	}
}

