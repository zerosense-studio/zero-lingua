<?php
/**
 * Bricks documents: collect from the stored tree, translate at render through the seam Bricks
 * documents for translation plugins, `bricks/element/settings` (once per node, in tree order, also on
 * the REST popup and loop-page renders). Conditions run first, so translating never changes what
 * renders, and a hidden element never reaches it: collection reads the STORED tree. In a query loop it
 * fires N times per node, so prime() keeps it one query per request.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Bricks;

use ZeroLingua\Frontend\PrintedPage;
use ZeroLingua\Lang\Context;
use ZeroLingua\Render\SourceOnFailure;
use ZeroLingua\Seam\SweepRequest;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\InlineHtml;
use ZeroLingua\Translate\MetaReadGate;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Translate\TranslationWrite;

final class BricksTranslator {

	/** Elements whose settings carry external or inline-URL images handled in translateNode(). */
	private const MEDIA_SWAP_ELEMENTS = array( 'image', 'logo', 'image-gallery', 'carousel', 'testimonials', 'team-members', 'slider' );

	/** Guards the primer: one sweep per request, not one per node. */
	private bool $primed = false;

	/** Whether slot contexts were included in the prime (deferred if first node had no slot). */
	private bool $primed_slots = false;

	/** Cheap per-request gate: false when prime() proved no URL unit on this page has a translation. */
	private ?bool $has_link_overrides = null;

	/** @var array<string,string> element_id => slot for text-bearing elements on an editor's page. */
	private array $slotted_elements = array();

	/** @var array<string,bool> …and whether its `text` is typed, not brought by a `{tag}`: it is not the title of its page. */
	private array $typed_elements = array();

	/**
	 * The nodes Bricks is rendering, by id — `\Bricks\Frontend::$elements`, the flat map it renders children from,
	 * where each node names its `parent`.
	 *
	 * @var \Closure():array<mixed>
	 */
	private readonly \Closure $rendering;

	/** @var array<string,bool> node id => it, or a node above it, says `translate="no"`, this request (refusedFrom()) */
	private array $refusing = array();

	/**
	 * Does a node ABOVE this root of the render, in the STORED tree, say `translate="no"`? — asked where the walk
	 * reaches a root of what Bricks renders (aboveRoot()).
	 *
	 * @var \Closure(string):bool
	 */
	private readonly \Closure $above;

	/** @var array<string,bool> root id => the stored tree refuses above it, this request (aboveRoot()) */
	private array $above_memo = array();

	/**
	 * @param (\Closure():array<mixed>)|null  $rendering See $rendering.
	 * @param (\Closure(string):bool)|null    $above     See $above.
	 */
	public function __construct(
		private readonly Documents $documents,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context,
		?\Closure $rendering = null,
		?\Closure $above = null
	) {
		$this->rendering = $rendering ?? static fn(): array => class_exists( '\Bricks\Frontend' ) && is_array( \Bricks\Frontend::$elements ) ? \Bricks\Frontend::$elements : array();
		$this->above     = $above ?? static fn( string $root ): bool => self::storedAbove( $root );
	}

	/** Collecting side. Always on — like every collector, it runs whether or not this request is serving a translation. */
	public function registerCollector(): void {
		// THE FLOOR. A THEME loads AFTER plugins, so `BRICKS_VERSION` does not exist
		// yet at our boot; Documents::present() reads the theme WordPress is ABOUT to
		// load, so the gate can be asked right here. The guards inside onSave() and
		// onComponents() are load-bearing too: Core\Recollector calls them DIRECTLY,
		// not through these hooks.
		if ( ! Documents::active() ) {
			return;
		}
		// A post's save reaches onSave() through Core\PostSaved (its own guards keep it inert
		// where Bricks is not the builder).
		// Components live in an option, so their collection is event-driven on
		// that option — the same shape as menus and terms, and for the same
		// reason: there is no post save to hang it on.
		add_action( 'update_option_' . Components::OPTION, array( $this, 'onComponents' ), 10, 0 );
		add_action( 'add_option_' . Components::OPTION, array( $this, 'onComponents' ), 10, 0 );
		// …and the global elements, which live in an option too (GlobalElements).
		add_action( 'update_option_' . GlobalElements::OPTION, array( $this, 'onGlobalElements' ), 10, 0 );
		add_action( 'add_option_' . GlobalElements::OPTION, array( $this, 'onGlobalElements' ), 10, 0 );
	}

	/** Serving side. Inside the dormancy gate, like every applier. */
	public function registerApplier(): void {
		// THE FLOOR, before anything else: «every filter below is a `bricks/*` hook
		// only Bricks fires» is not enough — a Bricks under the floor fires them too,
		// and would be answered by an integration built against surfaces it has not got.
		if ( ! Documents::active() ) {
			return;
		}
		add_filter( 'bricks/element/settings', array( $this, 'translateSettings' ), 20, 2 );
		add_filter( 'bricks/element/render_attributes', array( $this, 'barSlotAttr' ), 10, 3 );
		add_filter( 'bricks/query/no_results_content', array( $this, 'translateNoResults' ), 10, 2 );
		// Arm per-language media at `wp` (real frontend requests only — never REST/AJAX/admin/builder).
		add_action( 'wp', array( $this, 'armMedia' ) );

		// Bricks caches query results and template lookups, and its cache keys
		// know nothing about language — WPML's integration adds it, and so must
		// we, because we serve MANY languages from the SAME post. Without this a
		// cached query answers the first visitor's language to everyone.
		foreach ( array( 'bricks/query/cache_key', 'bricks/get_templates_query/cache_key', 'bricks/database/get_all_templates_cache_key' ) as $filter ) {
			add_filter( $filter, array( $this, 'languageCacheKey' ) );
		}
	}

	/**
	 * @param mixed $key
	 * @return mixed
	 */
	public function languageCacheKey( $key ) {
		return is_string( $key ) || is_numeric( $key )
			? (string) $key . '|zl:' . $this->context->code()
			: $key;
	}

	/** @param mixed $post See Translate\Collector::onSave() — core can hand null. */
	public function onSave( int $post_id, $post ): void {
		if ( ! $post instanceof \WP_Post || ! Documents::active() ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( 'trash' === $post->post_status || 'auto-draft' === $post->post_status ) {
			return;
		}
		$this->upsertUnits( $this->documents->unitsFor( $post_id ), false );
	}

	/**
	 * A component changed: re-collect its site-global strings. `is_global = true` here only: a component is placed
	 * on many pages and no page owns it; an instance's override is post-scoped (onSave()).
	 */
	public function onComponents(): void {
		if ( ! Documents::active() ) {
			return;
		}
		Components::forget();
		$this->upsertUnits( $this->documents->componentUnits(), true );
	}

	/**
	 * The global elements changed: re-collect their site-global strings — onComponents()'s
	 * twin, for the same reasons and with the same two callers: the option's own write hooks,
	 * and the re-collect pass (Core\Recollector, the `global-elements` step Plugin wires),
	 * which is what reaches a global element made before Zerø Lingua (GlobalElements).
	 */
	public function onGlobalElements(): void {
		if ( ! Documents::active() ) {
			return;
		}
		GlobalElements::forget();
		$this->upsertUnits( $this->documents->globalElementUnits(), true );
	}

	/**
	 * Prime existing rows once and skip unchanged upserts.
	 *
	 * @param array<string,array{skeleton:string,placeholders?:array<int,string>}> $units
	 */
	private function upsertUnits( array $units, bool $global ): void {
		$sources = $this->tm->sources();
		$primed  = $sources->primeSourceRows( array_map( 'strval', array_keys( $units ) ) );
		foreach ( $units as $hash => $unit ) {
			if ( ! $sources->sourceRowHolds( (string) $hash, $unit['skeleton'], $global, Producer::BRICKS ) ) {
				$sources->upsertSource( (string) $hash, $unit['skeleton'], $global, Producer::BRICKS );
			}
		}
		$sources->unprimeSourceRows( $primed );
	}

	/**
	 * The applier: rewrite the displayable settings of one node — or, when translating them throws, the node as
	 * Bricks stored it, in the source language (Render\ SourceOnFailure).
	 *
	 * @param mixed $settings
	 * @param mixed $element
	 * @return mixed
	 */
	public function translateSettings( $settings, $element = null ) {
		if ( Documents::off( 'bricks-elements' ) ) {
			return $settings;
		}
		try {
			return $this->translateNode( $settings, $element );
		} catch ( \Throwable $e ) {
			SourceOnFailure::log( 'Bricks element', $e );
			return $settings;
		}
	}

	/**
	 * translateSettings() itself, unguarded. translateSettings() is the only caller.
	 *
	 * @param mixed $settings
	 * @param mixed $element
	 * @return mixed
	 */
	private function translateNode( $settings, $element ) {
		if ( ! is_array( $settings ) || ! $this->context->translating() ) {
			return $settings;
		}
		$name = is_object( $element ) && isset( $element->name ) ? (string) $element->name : '';
		if ( '' === $name ) {
			return $settings;
		}
		// `translate="no"` on this node or on one above it (Frontier::refuses()): served as Bricks
		// stored it, as it was never collected.
		if ( $this->refusedAt( $settings, $element ) ) {
			return $settings;
		}

		$slot = self::elementSlot( $element );
		$this->prime( '' !== $slot );

		$node    = array( 'name' => $name, 'settings' => $settings );
		$lang    = $this->context->code();
		$seen    = array();
		$printed = PrintedPage::active();
		$found_strings = Frontier::stringsIn( $node );
		if ( array() !== $found_strings ) {
			if ( '' !== $slot && ! is_admin() && ! SweepRequest::measuring() && ! self::inBuilder() && Authz::barEnabled() && Authz::barHere() ) {
				$el_id = self::elementIdOf( $element );
				if ( '' !== $el_id ) {
					$this->slotted_elements[ $el_id ] = $slot;
					$this->typed_elements[ $el_id ]   = ! str_contains( array_column( $found_strings, 'value', 'path' )['text'] ?? '{', '{' );
				}
			}
			// Piece by piece (a rich text by paragraph, Frontier::pieces()). THE STRUCTURE CLAMP
			// (servable()), the only one on this rail: the resolver's kses keeps the protocols
			// honest and says nothing about structure; refusing leaves the SOURCE piece.
			$one = function ( string $piece ) use ( $lang, $slot, $printed ): ?string {
				$out = $this->resolver->translateText( $piece, $lang, false, false, '' === $slot ? null : $slot );
				if ( null === $out || ! self::servable( $piece, $out ) ) {
					return null;
				}
				if ( $printed && '' !== $slot ) {
					$unit = $this->documents->extractorUnit( $piece );
					if ( null !== $unit && isset( $this->tm->gates()->slottedHashes()[ (string) $unit['hash'] ] ) ) {
						PrintedPage::slotted( (string) $unit['hash'], $out );
					}
				}
				return $out;
			};
			foreach ( $found_strings as $found ) {
				$value = $found['value'];
				// One repeater path carries many values; each distinct value is
				// rewritten once, and setPath() only touches the leaves that still
				// hold that exact source — which is what keeps two items sharing a
				// path from overwriting each other.
				if ( isset( $seen[ $found['path'] . "\0" . $value ] ) ) {
					continue;
				}
				$seen[ $found['path'] . "\0" . $value ] = true;
				$translated = Frontier::rewrite( $name, $found['path'], $value, $one );
				if ( $translated !== $value ) {
					$settings = self::setPath( $settings, $found['path'], $value, $translated );
				}
			}
		}
		if ( false !== $this->has_link_overrides ) {
			$settings = $this->swapNodeLinks( $settings, $lang );
		}
		if ( in_array( $name, self::MEDIA_SWAP_ELEMENTS, true ) && MetaReadGate::isFrontendRead() && ! self::inBuilder() && $this->tm->gates()->hasMedia( $lang ) ) {
			$settings = $this->swapNodeMedia( $name, $settings );
		}
		return $settings;
	}

	/**
	 * Swap per-language link overrides on `link`, `logoUrl` and repeater `*.link` controls and note
	 * each served override in `urlVersions()` so `ServedLinks` leaves it untouched.
	 *
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	private function swapNodeLinks( array $settings, string $lang ): array {
		foreach ( array( 'link', 'logoUrl', 'url' ) as $key ) {
			if ( is_array( $settings[ $key ] ?? null ) ) {
				$settings[ $key ] = $this->swapLinkControl( $settings[ $key ], $lang );
			}
		}
		foreach ( $settings as $k => $val ) {
			if ( ! is_array( $val ) || ! array_is_list( $val ) ) {
				continue;
			}
			foreach ( $val as $idx => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				foreach ( array( 'link', 'buttonLink' ) as $lkey ) {
					if ( is_array( $item[ $lkey ] ?? null ) ) {
						$item[ $lkey ] = $this->swapLinkControl( $item[ $lkey ], $lang );
						$val[ $idx ]   = $item;
					}
				}
			}
			$settings[ $k ] = $val;
		}
		return $settings;
	}

	/**
	 * @param mixed $content
	 * @param mixed $settings
	 * @return mixed
	 */
	public function translateNoResults( $content, $settings = array() ) {
		if ( ! $this->context->translating() || self::inBuilder() || Documents::off( 'bricks-elements' ) || ! is_string( $content ) || '' === $content || ! is_array( $settings ) ) {
			return $content;
		}
		if ( Frontier::refuses( array( 'settings' => $settings ) ) ) {
			return $content;
		}
		$text = $settings['query']['no_results_text'] ?? '';
		if ( ! empty( $settings['query']['no_results_template'] ) || ! is_string( $text ) || '' === trim( $text ) ) {
			return $content;
		}
		$this->prime( false );
		$out = $this->resolver->translateText( $text, $this->context->code() );
		if ( null === $out || $out === $text || ! self::servable( $text, $out ) ) {
			return $content;
		}
		if ( str_contains( $out, '{' ) && class_exists( '\Bricks\Integrations\Dynamic_Data\Providers' ) ) {
			$out = (string) \Bricks\Integrations\Dynamic_Data\Providers::render_content( $out, get_the_ID() ?: 0 );
		}
		return 1 === preg_match( '/\A(<[^>]+class="[^"]*\bbricks-posts-nothing-found\b[^"]*"[^>]*>(?:<td[^>]*>)?)(.*?)((?:<\/td>)?<\/[a-z0-9:-]+>)\z/su', $content, $m )
			? $m[1] . $out . $m[3]
			: $content;
	}

	/**
	 * @param array<string,mixed> $control
	 * @return array<string,mixed>
	 */
	private function swapLinkControl( array $control, string $lang ): array {
		$src = Frontier::linkControlUrl( $control );
		if ( '' === $src ) {
			return $control;
		}
		$swapped = $this->resolver->translateText( $src, $lang, false, true );
		if ( null === $swapped || trim( $swapped ) === $src || ! TranslationWrite::isDestination( $swapped ) || ! Resolver::isSafeHref( $swapped ) ) {
			return $control;
		}
		$this->resolver->urlVersions()->note( $swapped );
		$control['type'] = 'external';
		$control['url']  = $swapped;
		unset( $control['postId'] );
		return $control;
	}

	/**
	 * `wp`: register `bricks/resolve_attachment_id` only on translated frontend requests when
	 * the site has swapped media (0 overhead in default language, builder, wp-admin, REST, or 0 media).
	 */
	public function armMedia(): void {
		if ( ! Documents::off( 'bricks-media' ) && $this->context->translating() && MetaReadGate::isFrontendRead() && ! self::inBuilder() && $this->tm->gates()->hasMedia( $this->context->code() ) ) {
			add_filter( 'bricks/resolve_attachment_id', array( $this, 'resolveAttachmentId' ), 10, 1 );
		}
	}

	/**
	 * `bricks/resolve_attachment_id`: swap an attachment ID to its per-language replacement.
	 * Falls back to the original ID if untranslated, external, or the target upload was deleted.
	 *
	 * @param mixed $attachment_id
	 * @return mixed
	 */
	public function resolveAttachmentId( $attachment_id ) {
		if ( Documents::off( 'bricks-media' ) || ! $this->context->translating() || ! MetaReadGate::isFrontendRead() || self::inBuilder() || ! $this->tm->gates()->hasMedia( $this->context->code() ) ) {
			return $attachment_id;
		}
		$orig_id = is_numeric( $attachment_id ) ? (int) $attachment_id : 0;
		if ( $orig_id <= 0 ) {
			return $attachment_id;
		}
		$media = $this->documents->media();
		$url   = $media->urlFor( $orig_id );
		if ( '' === $url ) {
			return $attachment_id;
		}
		$swapped = $this->swappedMediaUrl( $url );
		if ( null === $swapped || $media->isDeletedLocal( $swapped ) ) {
			return $attachment_id;
		}
		$target = $media->idFor( $swapped );
		return $target > 0 ? $target : $attachment_id;
	}

	/** Resolve a per-language media URL behind the media gate, or null to keep the original. */
	private function swappedMediaUrl( string $url ): ?string {
		$unit = $this->documents->mediaUnit( $url );
		if ( null === $unit || ! isset( $this->tm->gates()->mediaHashes( $this->context->code() )[ (string) $unit['hash'] ] ) ) {
			return null;
		}
		$this->prime();
		$swapped = $this->resolver->translateText( $url, $this->context->code(), false, true );
		if ( null === $swapped || $swapped === $url ) {
			return null;
		}
		$swapped = trim( $swapped );
		return 1 === preg_match( '#^https?://[^\s\x00-\x1f\x7f"<>]+$#i', $swapped ) ? $swapped : null;
	}

	/**
	 * External-image fallback and inline-URL elements in `bricks/element/settings`:
	 * rewrites external URLs (or attachments swapped to CDN URLs) and elements that read `url` directly.
	 *
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	private function swapNodeMedia( string $name, array $settings ): array {
		if ( 'image' === $name ) {
			if ( is_array( $settings['image'] ?? null ) ) {
				$settings['image'] = $this->swapImageEntry( $settings['image'] );
			}
			if ( is_array( $settings['sources'] ?? null ) ) {
				foreach ( $settings['sources'] as $i => $src ) {
					if ( is_array( $src ) && is_array( $src['image'] ?? null ) ) {
						$settings['sources'][ $i ]['image'] = $this->swapImageEntry( $src['image'] );
					}
				}
			}
		} elseif ( 'logo' === $name ) {
			foreach ( array( 'logo', 'logoDark', 'logoInverse' ) as $k ) {
				if ( is_array( $settings[ $k ] ?? null ) ) {
					$settings[ $k ] = $this->swapImageEntry( $settings[ $k ] );
				}
			}
		} elseif ( 'image-gallery' === $name || ( 'carousel' === $name && ( ! isset( $settings['type'] ) || 'media' === $settings['type'] ) ) ) {
			if ( is_array( $settings['items'] ?? null ) && empty( $settings['items']['useDynamicData'] ) ) {
				if ( is_array( $settings['items']['images'] ?? null ) ) {
					foreach ( $settings['items']['images'] as $i => $img ) {
						if ( is_array( $img ) ) {
							$settings['items']['images'][ $i ] = $this->swapImageEntry( $img );
						}
					}
				} elseif ( array_is_list( $settings['items'] ) ) {
					foreach ( $settings['items'] as $i => $img ) {
						if ( is_array( $img ) ) {
							$settings['items'][ $i ] = $this->swapImageEntry( $img );
						}
					}
				}
			}
		} elseif ( ( 'testimonials' === $name || 'team-members' === $name || 'slider' === $name ) && is_array( $settings['items'] ?? null ) ) {
			foreach ( $settings['items'] as $i => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				if ( 'slider' === $name && is_array( $item['background']['image'] ?? null ) ) {
					$settings['items'][ $i ]['background']['image'] = $this->swapImageEntry( $item['background']['image'], true );
				} elseif ( 'slider' !== $name && is_array( $item['image'] ?? null ) ) {
					$settings['items'][ $i ]['image'] = $this->swapImageEntry( $item['image'], true );
				}
			}
		}
		return $settings;
	}

	/**
	 * Rewrite one Bricks image array when swapped to an external URL, from an external URL, or on an inline-URL
	 * element (`$inline_url = true`).
	 *
	 * @param array<string,mixed> $img
	 * @return array<string,mixed>
	 */
	private function swapImageEntry( array $img, bool $inline_url = false ): array {
		$media = $this->documents->media();
		$src   = Documents::mediaUrlOf( $img, $media );
		if ( '' === $src ) {
			return $img;
		}
		$swapped = $this->swappedMediaUrl( $src );
		if ( null === $swapped || $media->isDeletedLocal( $swapped ) ) {
			return $img;
		}
		$target = $media->idFor( $swapped );
		if ( $target > 0 ) {
			if ( is_numeric( $img['id'] ?? null ) && (int) $img['id'] > 0 && ! $inline_url ) {
				return $img;
			}
			$sized      = $media->sizedUrlFor( $target, is_string( $img['size'] ?? null ) ? $img['size'] : '' );
			$img['id']  = $target;
			$img['url'] = '' !== $sized ? $sized : $swapped;
			unset( $img['external'] );
			return $img;
		}
		unset( $img['id'] );
		$img['url']      = $swapped;
		$img['external'] = $swapped;
		return $img;
	}

	/** True on Bricks' visual builder page or iframe (without calling bricks_is_builder_call()). */
	private static function inBuilder(): bool {
		return ( ! is_admin() && isset( $_GET[ LanguageCondition::BUILDER_PARAM ] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only builder check, as bricks_is_builder() does.
			|| ( function_exists( 'bricks_is_builder' ) && bricks_is_builder() );
	}

	/**
	 * Does this node, or one above it, say `translate="no"`? The node answers from its settings, its ancestors
	 * from the map Bricks renders from (one answer per request).
	 *
	 * @param array<string,mixed> $settings
	 * @param mixed               $element
	 */
	private function refusedAt( array $settings, $element ): bool {
		if ( Frontier::refuses( array( 'settings' => $settings ) ) ) {
			return true;
		}
		$node = is_object( $element ) && isset( $element->element ) && is_array( $element->element ) ? $element->element : array();
		if ( ! empty( $node['cid'] ) ) {
			return false;
		}
		$parent = $node['parent'] ?? null;
		return self::isRoot( $parent ) ? is_scalar( $node['id'] ?? null ) && $this->aboveRoot( (string) $node['id'] ) : $this->refusedFrom( $parent );
	}

	/** @param mixed $id A node id, or the `0` / '' a root names as its parent. */
	private function refusedFrom( $id, int $depth = 0 ): bool {
		if ( ! is_scalar( $id ) || self::isRoot( $id ) || $depth > 64 ) {
			return false;
		}
		$id = (string) $id;
		if ( isset( $this->refusing[ $id ] ) ) {
			return $this->refusing[ $id ];
		}
		$node = ( $this->rendering )()[ $id ] ?? null;
		if ( ! is_array( $node ) ) {
			return false;
		}
		$parent = $node['parent'] ?? null;
		return $this->refusing[ $id ] = Frontier::refuses( $node ) || ( self::isRoot( $parent ) ? $this->aboveRoot( $id ) : $this->refusedFrom( $parent, $depth + 1 ) );
	}

	/** @param mixed $parent What a node names as its parent: a root names `0` or ''. */
	private static function isRoot( $parent ): bool {
		return ! is_scalar( $parent ) || '' === (string) $parent || '0' === (string) $parent;
	}

	/** Does the stored tree refuse above this root of the render? Once a root, a request. */
	private function aboveRoot( string $root ): bool {
		return $this->above_memo[ $root ] ??= ( $this->above )( $root );
	}

	/**
	 * The stored tree above a loop's next page: when $root is the loop Bricks renders alone
	 * (`Api::$query_element_id`, post in `Api::$request_data['postId']`), read the post's stored nodes
	 * as Bricks just did and ask Frontier::refusedIn() for the loop or a node above it. Any other root
	 * or request, or a loop inside a component instance (id with a dash), answers no without reading.
	 */
	private static function storedAbove( string $root ): bool {
		if ( Documents::off( 'bricks-loop-pages' ) ) {
			return wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ); // a «load more» answer, served as source
		}
		if ( ! class_exists( 'Bricks\Api' ) || ! class_exists( 'Bricks\Helpers' ) || ! property_exists( 'Bricks\Api', 'query_element_id' ) ) {
			return false;
		}
		$query = \Bricks\Api::$query_element_id;
		if ( ! is_string( $query ) || $root !== $query || str_contains( $query, '-' ) ) {
			return false;
		}
		$request = property_exists( 'Bricks\Api', 'request_data' ) && is_array( \Bricks\Api::$request_data ) ? \Bricks\Api::$request_data : array();
		$data    = \Bricks\Helpers::get_element_data( (int) ( $request['postId'] ?? 0 ), $query );
		$nodes   = is_array( $data ) && is_array( $data['elements'] ?? null ) ? $data['elements'] : array();
		return isset( Frontier::refusedIn( $nodes )[ $query ] );
	}

	/**
	 * May this translation stand in for this Bricks value? A rich-text value is one row with its tags as
	 * bytes; the tag NAMES must survive, omission allowed (a cleared chip) and reordered if the nesting
	 * stays (PLAN-DEUDA D60), as the Etch paragraph asks. `wp_kses` says nothing about structure. No tags: passes.
	 */
	public static function servable( string $source, string $translated ): bool {
		return ! InlineHtml::hasTags( $source ) || InlineHtml::namesSurvive( $source, $translated );
	}

	/**
	 * `bricks/element/render_attributes`: stamps `data-zl-slot="bricks:<post_id>:<id>"` on the
	 * root of text-bearing elements on an editor's page only — 0 bytes for visitors.
	 *
	 * @param mixed $attributes
	 * @param mixed $key
	 * @param mixed $element
	 * @return mixed
	 */
	public function barSlotAttr( $attributes, $key, $element ) {
		if ( '_root' !== $key || ! is_array( $attributes ) || array() === $this->slotted_elements ) {
			return $attributes;
		}
		$el_id = self::elementIdOf( $element );
		if ( '' !== $el_id && isset( $this->slotted_elements[ $el_id ] ) ) {
			$attributes['_root']['data-zl-slot'] = array( $this->slotted_elements[ $el_id ] );
			if ( $this->typed_elements[ $el_id ] ?? false ) {
				$attributes['_root']['data-zl-typed'] = array( '1' );
			}
			$looping = array( '\Bricks\Query', 'is_any_looping' );
			if ( is_callable( $looping ) && $looping() ) {
				$attributes['_root']['data-zl-loop'] = array( '1' );
			}
		}
		return $attributes;
	}

	/**
	 * Element ID from a live Bricks element object, or ''.
	 *
	 * @param mixed $element
	 */
	private static function elementIdOf( $element ): string {
		if ( ! is_object( $element ) ) {
			return '';
		}
		if ( isset( $element->id ) && is_scalar( $element->id ) && '' !== (string) $element->id ) {
			return (string) $element->id;
		}
		return isset( $element->element ) && is_array( $element->element ) && is_scalar( $element->element['id'] ?? null ) ? (string) $element->element['id'] : '';
	}

	/**
	 * Deterministic slot for a live Bricks element (using Frontend::get_render_context() when present).
	 *
	 * @param mixed $element
	 */
	public static function elementSlot( $element ): string {
		$el_id = self::elementIdOf( $element );
		if ( '' === $el_id ) {
			return '';
		}
		$post_id = 0;
		if ( class_exists( '\Bricks\Frontend' ) && method_exists( '\Bricks\Frontend', 'get_render_context' ) ) {
			$ctx     = \Bricks\Frontend::get_render_context();
			$post_id = is_array( $ctx ) && is_numeric( $ctx['source_post_id'] ?? null ) ? (int) $ctx['source_post_id'] : 0;
		}
		if ( $post_id <= 0 && is_object( $element ) && isset( $element->post_id ) && is_numeric( $element->post_id ) ) {
			$post_id = (int) $element->post_id;
		}
		if ( $post_id <= 0 && function_exists( 'get_the_ID' ) ) {
			$post_id = (int) get_the_ID();
		}
		return Documents::elementSlot( $post_id, $el_id );
	}

	/** Warm the memory once for everything this page can ask for. */
	private function prime( bool $with_slots = false ): void {
		if ( $this->primed && ( ! $with_slots || $this->primed_slots ) ) {
			return;
		}
		$lang = $this->context->code();
		if ( '' !== $lang && \ZeroLingua\Store\ServingPack::coversChain( $lang, false ) ) {
			$this->primed       = true;
			$this->primed_slots = $this->primed_slots || $with_slots;
			return;
		}
		$only_slots         = $this->primed;
		$this->primed       = true;
		$this->primed_slots = $this->primed_slots || $with_slots;

		$active = ! Documents::off( 'bricks-templates' ) && class_exists( '\Bricks\Database' ) && isset( \Bricks\Database::$active_templates ) ? (array) \Bricks\Database::$active_templates : array();
		$ids    = self::primeIds( (int) get_the_ID(), $active );
		$slots  = array();
		if ( $with_slots ) {
			foreach ( $ids as $id ) {
				foreach ( $this->documents->slotsFor( $id ) as $hash => $list ) {
					$slots[ $hash ] = array_merge( $slots[ $hash ] ?? array(), $list );
				}
			}
		}
		if ( $only_slots ) {
			if ( array() !== $slots && array() !== $this->tm->gates()->slottedHashes() ) {
				$this->tm->primer()->prime( array_keys( $slots ), $this->context->code(), array(), $slots );
			}
			return;
		}
		$hashes     = array();
		$url_hashes = array();
		$placed     = array();
		$collect    = static function ( array $units ) use ( &$hashes, &$url_hashes ): void {
			foreach ( $units as $hash => $unit ) {
				$hashes[] = $hash;
				if ( Extractor::isUrlOverrideCandidate( (string) ( $unit['skeleton'] ?? '' ) ) ) {
					$url_hashes[ $hash ] = true;
				}
			}
		};
		foreach ( $ids as $id ) {
			$collect( $this->documents->unitsFor( $id ) );
			// The global elements this tree names: Bricks renders the option's settings there.
			foreach ( GlobalElements::placedIn( Documents::nodes( $id ) ) as $global ) {
				$placed[] = $global;
			}
		}
		$collect( $this->documents->componentUnits() );
		if ( array() !== $placed ) {
			$collect( $this->documents->globalElementUnits( $placed ) );
		}
		$lang = $this->context->code();
		if ( array() !== $hashes ) {
			$this->tm->primer()->prime( array_unique( $hashes ), $lang, array(), $slots );
		}
		if ( array() !== $ids ) {
			$has = false;
			foreach ( array_keys( $url_hashes ) as $uh ) {
				if ( null !== $this->tm->reader()->translate( (string) $uh, $lang ) ) {
					$has = true;
					break;
				}
			}
			$this->has_link_overrides = $has;
		}
	}

	/**
	 * The documents prime() reads: the rendered post, then the templates Bricks resolved for it (each part's id
	 * and every `popup`, a LIST).
	 *
	 * @param array<mixed> $active \Bricks\Database::$active_templates
	 * @return array<int,int>
	 */
	public static function primeIds( int $current, array $active ): array {
		$ids = $current > 0 ? array( $current ) : array();
		foreach ( $active as $part => $template_id ) {
			foreach ( 'popup' === $part && is_array( $template_id ) ? $template_id : array( $template_id ) as $id ) {
				if ( is_numeric( $id ) && (int) $id > 0 ) {
					$ids[] = (int) $id;
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Replace one leaf, addressed by the walker's path. Re-walked, not remembered: repeater items share `items[]`,
	 * and only those whose value still matches the source are rewritten.
	 *
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	public static function setPath( array $settings, string $path, string $source, string $translated ): array {
		$parts = explode( '.', $path );
		self::assign( $settings, $parts, $source, $translated );
		return $settings;
	}

	/**
	 * @param mixed             $node
	 * @param array<int,string> $parts
	 */
	private static function assign( &$node, array $parts, string $source, string $translated ): void {
		if ( ! is_array( $node ) || array() === $parts ) {
			return;
		}
		$head = array_shift( $parts );
		$list = str_ends_with( $head, '[]' );
		$key  = $list ? substr( $head, 0, -2 ) : $head;

		if ( '' === $key ) {
			// A bare `[]` segment: the list itself.
			foreach ( $node as $i => $_ ) {
				self::assign( $node[ $i ], $parts, $source, $translated );
			}
			return;
		}
		if ( ! array_key_exists( $key, $node ) ) {
			return;
		}
		if ( $list ) {
			if ( is_array( $node[ $key ] ) ) {
				foreach ( $node[ $key ] as $i => $_ ) {
					self::assign( $node[ $key ][ $i ], $parts, $source, $translated );
				}
			}
			return;
		}
		if ( array() === $parts ) {
			if ( is_string( $node[ $key ] ) && $node[ $key ] === $source ) {
				$node[ $key ] = $translated;
			}
			return;
		}
		self::assign( $node[ $key ], $parts, $source, $translated );
	}
}
