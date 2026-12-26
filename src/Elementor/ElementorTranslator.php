<?php
/**
 * Elementor documents: collect from `_elementor_data` on save, serve at rung 2 via
 * `elementor/frontend/builder_content_data` with O(1) priming per document, swap per-language
 * images & external links, and bypass Element Caching (`_elementor_element_cache`) only on
 * translated renders so source caching and Post_CSS remain untouched (L27155).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Elementor;

use ZeroLingua\Builders\Probe;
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

final class ElementorTranslator {

	/** Option controlling Elementor Element Caching (`_elementor_element_cache`). */
	public const CACHE_TTL_OPTION = 'elementor_element_cache_ttl';

	/** @var array<int,true> post IDs already primed in this request (O(1) on repeated templates). */
	private array $primed = array();

	/** @var array<string,string> element_id => slot for classic V3 widgets on an editor's page. */
	private array $slotted_elements = array();

	/** @var array<int,string> post ID => md5 of `_elementor_data` collected on this request (dedup). */
	private array $saved = array();

	/** @var (\Closure(\WP_Post):void)|null Optional callback to run Core\PostSaved on after_save. */
	private ?\Closure $after_save = null;

	/** @var \Closure():bool True when request is cron, WP-CLI, or XML-RPC (injectable for tests). */
	private readonly \Closure $non_web;

	/** @var \Closure():bool True when `data-zl-slot` should be stamped (editor bar only; injectable for tests). */
	private readonly \Closure $stamp_slots;

	/**
	 * @param (\Closure():bool)|null $non_web     Override cron/CLI/XML-RPC predicate in pure unit tests.
	 * @param (\Closure():bool)|null $stamp_slots Override editor-bar predicate in pure unit tests.
	 */
	public function __construct(
		private readonly Documents $documents,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context,
		?\Closure $non_web = null,
		?\Closure $stamp_slots = null
	) {
		$this->non_web     = $non_web ?? static fn(): bool => ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST );
		$this->stamp_slots = $stamp_slots ?? static fn(): bool => self::stampSlots();
	}

	/**
	 * Collecting side. Runs outside the dormancy gate; deduplicates `save_post` (`Core\PostSaved`)
	 * and `elementor/document/after_save` per post and `_elementor_data` hash.
	 *
	 * @param (\Closure(\WP_Post):void)|null $on_after_save Invoked when `after_save` saw fresh data.
	 */
	public function registerCollector( ?\Closure $on_after_save = null ): void {
		if ( ! Documents::active() ) {
			return;
		}
		$this->after_save = $on_after_save;
		add_action( 'elementor/document/after_save', array( $this, 'onAfterSave' ), 10, 2 );
	}

	/** Serving side. Runs inside the dormancy gate, gated on Documents::active(). */
	public function registerApplier(): void {
		if ( ! Documents::active() ) {
			return;
		}
		add_filter( 'elementor/frontend/builder_content_data', array( $this, 'translateData' ), 20, 2 );
		add_action( 'elementor/frontend/widget/before_render', array( $this, 'barSlotAttr' ), 10, 1 );
		add_filter( 'pre_option_' . self::CACHE_TTL_OPTION, array( $this, 'disableElementCache' ), 10, 1 );
		add_filter( 'get_the_excerpt', array( $this, 'excerpt' ), 9, 2 );
	}

	/**
	 * Translated auto-excerpt from `_elementor_data` before wp_trim_excerpt() falls back to untranslated HTML (L27235).
	 *
	 * @param mixed $text
	 * @param mixed $post
	 * @return mixed
	 */
	public function excerpt( $text, $post = null ) {
		if ( ! is_string( $text ) || '' !== trim( $text ) || ! $this->context->translating() || ( $this->non_web )() ) {
			return $text;
		}
		$p       = is_object( $post ) ? $post : ( function_exists( 'get_post' ) ? get_post( is_numeric( $post ) ? (int) $post : null ) : null );
		$post_id = is_object( $p ) && isset( $p->ID ) ? (int) $p->ID : 0;
		if ( $post_id <= 0 || ! Documents::rendersInsteadOfBlocks( $post_id ) || ( function_exists( 'post_password_required' ) && post_password_required( $post_id ) ) ) {
			return $text;
		}
		$out = $this->excerptFromTree( Documents::tree( $post_id ), $post_id );
		return '' !== $out ? $out : $text;
	}

	/**
	 * Build a translated excerpt from one Elementor document tree, honoring per-widget «Only here» slots.
	 *
	 * @param array<int,array<string,mixed>> $tree
	 */
	public function excerptFromTree( array $tree, int $post_id ): string {
		$lang = $this->context->code();
		$this->prime( $post_id, $tree );
		/** @var array<int,array<string,mixed>> $translated */
		$translated = $this->translateTree( $tree, $lang, $post_id, false );
		$parts      = array();
		foreach ( Frontier::piecesInTree( $translated ) as $raw ) {
			$plain = trim( wp_strip_all_tags( $raw ) );
			if ( '' !== $plain ) {
				$parts[] = $plain;
			}
		}
		if ( array() === $parts ) {
			return '';
		}
		$joined = implode( ' ', $parts );
		$len    = apply_filters( 'excerpt_length', 55 );
		$more   = apply_filters( 'excerpt_more', ' [&hellip;]' );
		return function_exists( 'wp_trim_words' ) ? wp_trim_words( $joined, is_numeric( $len ) && (int) $len > 0 ? (int) $len : 55, is_string( $more ) ? $more : ' [&hellip;]' ) : $joined;
	}

	/**
	 * `elementor/frontend/widget/before_render`: stamps `data-zl-slot` on classic V3 widgets for
	 * logged-in editors with the bar active (0 bytes for anonymous visitors and SweepRequest).
	 *
	 * @param mixed $element
	 */
	public function barSlotAttr( $element ): void {
		if ( ! is_object( $element ) || ! method_exists( $element, 'get_id' ) || ! method_exists( $element, 'add_render_attribute' ) ) {
			return;
		}
		$el_id = trim( (string) $element->get_id() );
		if ( '' !== $el_id && isset( $this->slotted_elements[ $el_id ] ) ) {
			$element->add_render_attribute( '_wrapper', 'data-zl-slot', $this->slotted_elements[ $el_id ] );
			if ( is_singular() && (int) get_the_ID() !== (int) get_queried_object_id() ) {
				$element->add_render_attribute( '_wrapper', 'data-zl-loop', '1' );
			}
		}
	}

	/** True only when an authenticated editor views the frontend with the translation bar. */
	private static function stampSlots(): bool {
		return ! is_admin()
			&& ! SweepRequest::measuring()
			&& ! Documents::isEditorOrPreview()
			&& Authz::barEnabled()
			&& Authz::barHere();
	}

	/**
	 * `pre_option_elementor_element_cache_ttl`: return `'disable'` on translated renders so Elementor never serves
	 * source HTML from `_elementor_element_cache` or writes translated HTML into the shared cache key.
	 *
	 * @param mixed $pre
	 * @return mixed
	 */
	public function disableElementCache( $pre ) {
		if ( false !== $pre || ! $this->shouldBypassCache() ) {
			return $pre;
		}
		return 'disable';
	}

	/** Writer gate for the Element Caching bypass (checked per call, never cached at boot). */
	public function shouldBypassCache(): bool {
		if ( ! $this->context->translating() || $this->context->adminSide() ) {
			return false;
		}
		if ( ( $this->non_web )() ) {
			return false;
		}
		return ! Documents::isEditorOrPreview();
	}

	/**
	 * `Core\PostSaved` `'elementor'` step: upsert all translatable units of an Elementor post.
	 *
	 * @param mixed $post
	 */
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
		$raw = get_post_meta( $post_id, Documents::META_DATA, true );
		$sig = is_string( $raw ) ? md5( $raw ) : ( is_array( $raw ) ? md5( (string) json_encode( $raw ) ) : '' );
		if ( '' === $sig || ( $this->saved[ $post_id ] ?? '' ) === $sig ) {
			return;
		}
		$this->saved[ $post_id ] = $sig;
		$units   = $this->documents->unitsFor( $post_id );
		$sources = $this->tm->sources();
		$primed  = $sources->primeSourceRows( array_map( 'strval', array_keys( $units ) ) );
		foreach ( $units as $hash => $unit ) {
			if ( ! $sources->sourceRowHolds( (string) $hash, $unit['skeleton'], false, Producer::ELEMENTOR ) ) {
				$sources->upsertSource( (string) $hash, $unit['skeleton'], false, Producer::ELEMENTOR );
			}
		}
		$sources->unprimeSourceRows( $primed );
	}

	/**
	 * `elementor/document/after_save`: catches Elementor saves that did not trigger `save_post`,
	 * deduplicated against `onSave()` by `_elementor_data` fingerprint.
	 *
	 * @param mixed $document
	 * @param mixed $data
	 */
	public function onAfterSave( $document, $data = null ): void {
		if ( ! Documents::active() || ! is_object( $document ) ) {
			return;
		}
		$post = method_exists( $document, 'get_main_post' )
			? $document->get_main_post()
			: ( method_exists( $document, 'get_post' ) ? $document->get_post() : null );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$post_id = (int) $post->ID;
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$raw = get_post_meta( $post_id, Documents::META_DATA, true );
		$sig = is_string( $raw ) ? md5( $raw ) : ( is_array( $raw ) ? md5( (string) json_encode( $raw ) ) : '' );
		if ( '' === $sig || ( $this->saved[ $post_id ] ?? '' ) === $sig ) {
			return;
		}
		if ( null !== $this->after_save ) {
			( $this->after_save )( $post );
			return;
		}
		$this->onSave( $post_id, $post );
	}

	/**
	 * `elementor/frontend/builder_content_data`: track rendered templates on both source and
	 * target, prime once per post ID, and translate the tree in memory. Never throws.
	 *
	 * @param mixed $data
	 * @param mixed $post_id
	 * @return mixed
	 */
	public function translateData( $data, $post_id = 0 ) {
		$id = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( $id > 0 && ! Documents::isEditorOrPreview() ) {
			Templates::track( $id );
		}
		if ( ! is_array( $data ) || array() === $data || ! $this->context->translating() || Documents::isEditorOrPreview() || Probe::off( 'elementor-core' ) ) {
			return $data;
		}
		try {
			$this->prime( $id, $data );
			return $this->translateTree( $data, $this->context->code(), $id, ( $this->stamp_slots )() );
		} catch ( \Throwable $e ) {
			SourceOnFailure::log( 'Elementor document', $e );
			return $data;
		}
	}

	/** Structure clamp shared with BricksTranslator: inline tag names must survive. */
	public static function servable( string $source, string $translated ): bool {
		return ! InlineHtml::hasTags( $source ) || InlineHtml::namesSurvive( $source, $translated );
	}

	/**
	 * Prime all hashes and element slots of $data in one query, memoised per $post_id.
	 *
	 * @param array<int,mixed> $data
	 */
	private function prime( int $post_id, array $data ): void {
		if ( $post_id > 0 && isset( $this->primed[ $post_id ] ) ) {
			return;
		}
		if ( $post_id > 0 ) {
			$this->primed[ $post_id ] = true;
		}
		$lang = $this->context->code();
		if ( '' !== $lang && \ZeroLingua\Store\ServingPack::coversChain( $lang, false ) ) {
			return;
		}
		$tree = array();
		foreach ( $data as $node ) {
			if ( is_array( $node ) ) {
				$tree[] = $node;
			}
		}
		$units = $this->documents->unitsInTree( $tree );
		if ( array() !== $units ) {
			$slots = $post_id > 0 ? $this->documents->slotsInTree( $post_id, $tree ) : array();
			$this->tm->primer()->prime( array_keys( $units ), $lang, array(), $slots );
		}
	}

	/**
	 * Recursively translate every non-refused node in $nodes.
	 *
	 * @param array<int,mixed> $nodes
	 * @return array<int,mixed>
	 */
	private function translateTree( array $nodes, string $lang, int $post_id, bool $stamp, ?bool $can_swap_media = null, ?bool $printed = null ): array {
		$can_swap_media ??= MetaReadGate::isFrontendRead() && $this->tm->gates()->hasMedia( $lang );
		$printed        ??= PrintedPage::active();
		foreach ( $nodes as $i => $node ) {
			if ( ! is_array( $node ) || Frontier::refuses( $node ) ) {
				continue;
			}
			if ( is_array( $node['settings'] ?? null ) && array() !== $node['settings'] ) {
				$node['settings'] = $this->translateNodeSettings( $node, $lang, $post_id, $stamp, $can_swap_media, $printed );
			}
			if ( is_array( $node['elements'] ?? null ) && array() !== $node['elements'] ) {
				$node['elements'] = $this->translateTree( $node['elements'], $lang, $post_id, $stamp, $can_swap_media, $printed );
			}
			$nodes[ $i ] = $node;
		}
		return $nodes;
	}

	/**
	 * Rewrite claimed prose, `_attributes`, `__dynamic__` affixes, media and external links on one node.
	 *
	 * @param array<string,mixed> $node
	 * @return array<string,mixed>
	 */
	private function translateNodeSettings( array $node, string $lang, int $post_id, bool $stamp, bool $can_swap_media, bool $printed ): array {
		$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
		$widget   = is_string( $node['widgetType'] ?? null ) ? $node['widgetType'] : '';
		$el_id    = is_string( $node['id'] ?? null ) ? trim( $node['id'] ) : '';
		$slot     = $post_id > 0 && '' !== $el_id ? Documents::elementSlot( $post_id, $el_id ) : '';
		$one      = function ( string $piece ) use ( $lang, $slot, $printed ): ?string {
			$out = $this->resolver->translateText( $piece, $lang, false, false, '' === $slot ? null : $slot );
			if ( null === $out || ! self::servable( $piece, $out ) ) {
				return null;
			}
			if ( $printed && '' !== $slot ) {
				$unit = $this->documents->extractorUnit( $piece );
				if ( null !== $unit ) {
					PrintedPage::slotted( (string) $unit['hash'], $out );
				}
			}
			return $out;
		};

		if ( Frontier::hasAtomic( $node ) ) {
			$swap_url   = fn( string $url ): ?string => $this->swapExternalUrl( $url, $lang );
			$swap_image = $can_swap_media
				? function ( array $prop ) use ( $lang, $one ): ?array {
					$media   = $this->documents->media();
					$swapped = $this->resolveImageSwap( AtomicBridge::imageUrlOf( $prop, $media ), $lang );
					if ( null !== $swapped && 0 === $swapped['id'] ) {
						$orig_id = AtomicBridge::imageIdOf( $prop );
						$alt     = $orig_id > 0 ? $media->altFor( $orig_id ) : '';
						if ( '' !== $alt ) {
							$tr             = $one( $alt );
							$swapped['alt'] = is_string( $tr ) && '' !== $tr ? $tr : $alt;
						}
					}
					return $swapped;
				}
				: null;
			$out        = AtomicBridge::rewriteSettings( $node, $one, $swap_url, $swap_image );
			if ( $stamp && '' !== $slot && array() !== Frontier::stringsIn( $node ) ) {
				$out = AtomicBridge::withSlotAttr( $out, $slot );
			}
			return $out;
		}

		if ( $stamp && '' !== $slot && array() !== Frontier::stringsIn( $node ) ) {
			$this->slotted_elements[ $el_id ] = $slot;
		}

		if ( '' !== $widget && isset( Frontier::ALLOW[ $widget ] ) ) {
			$settings = $this->rewriteTextBranch( $widget, $settings, $settings, '', $one );
		}
		if ( is_string( $settings['_attributes'] ?? null ) && '' !== trim( $settings['_attributes'] ) ) {
			$settings['_attributes'] = Frontier::rewriteAttributes( $settings['_attributes'], $one );
		}
		$settings = $this->rewriteDynamicBranch( $widget, $settings, $one );
		if ( '' !== $widget && isset( Frontier::LINKS[ $widget ] ) ) {
			$settings = $this->swapNodeLinks( $widget, $settings, $lang );
		}
		if ( '' !== $widget && isset( Frontier::MEDIA[ $widget ] ) ) {
			$settings = $this->swapNodeMedia( $widget, $settings, $lang, $one, $can_swap_media );
		}
		return $settings;
	}

	/**
	 * @param array<string,mixed>        $root
	 * @param array<string,mixed>        $branch
	 * @param callable(string):(?string) $one
	 * @return array<string,mixed>
	 */
	private function rewriteTextBranch( string $widget, array $root, array $branch, string $prefix, callable $one ): array {
		foreach ( $branch as $k => $v ) {
			$key = (string) $k;
			if ( '__dynamic__' === $key || '__globals__' === $key || Frontier::isDynamic( $branch, $key ) ) {
				continue;
			}
			$path = '' === $prefix ? $key : $prefix . '.' . $key;
			if ( is_string( $v ) && '' !== trim( $v ) && Frontier::allows( $widget, $path, $root ) ) {
				$branch[ $k ] = Frontier::rewrite( Frontier::ALLOW[ $widget ][ $path ], $v, $one );
				continue;
			}
			if ( is_array( $v ) && array_is_list( $v ) && '' === $prefix ) {
				foreach ( $v as $idx => $item ) {
					if ( is_array( $item ) ) {
						$v[ $idx ] = $this->rewriteTextBranch( $widget, $root, $item, $key . '[]', $one );
					}
				}
				$branch[ $k ] = $v;
			}
		}
		return $branch;
	}

	/**
	 * @param array<string,mixed>        $settings
	 * @param callable(string):(?string) $one
	 * @return array<string,mixed>
	 */
	private function rewriteDynamicBranch( string $widget, array $settings, callable $one ): array {
		$media = Frontier::MEDIA[ $widget ] ?? array();
		if ( is_array( $settings['__dynamic__'] ?? null ) ) {
			foreach ( $settings['__dynamic__'] as $k => $tag ) {
				$key = (string) $k;
				if ( is_string( $tag ) && '' !== trim( $tag ) && 'link' !== $key && ! isset( $media[ $key ] ) ) {
					$settings['__dynamic__'][ $k ] = Frontier::rewriteDynamicTag( $tag, $one );
				}
			}
		}
		foreach ( $settings as $k => $v ) {
			if ( is_array( $v ) && array_is_list( $v ) ) {
				foreach ( $v as $idx => $item ) {
					if ( is_array( $item ) && is_array( $item['__dynamic__'] ?? null ) ) {
						$dyn = $item['__dynamic__'];
						foreach ( $dyn as $dk => $dtag ) {
							$dkey = (string) $dk;
							if ( is_string( $dtag ) && '' !== trim( $dtag ) && 'link' !== $dkey && ! isset( $media[ $k . '[].' . $dkey ] ) ) {
								$dyn[ $dk ] = Frontier::rewriteDynamicTag( $dtag, $one );
							}
						}
						$item['__dynamic__'] = $dyn;
						$v[ $idx ]           = $item;
					}
				}
				$settings[ $k ] = $v;
			}
		}
		return $settings;
	}

	/**
	 * Swap per-language overrides for external `*.link.url` controls and register them in urlVersions().
	 *
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	private function swapNodeLinks( string $widget, array $settings, string $lang ): array {
		if ( ( 'image' === $widget || 'image-carousel' === $widget ) && 'custom' !== ( $settings['link_to'] ?? '' ) ) {
			return $settings;
		}
		foreach ( Frontier::LINKS[ $widget ] as $path ) {
			if ( str_contains( $path, '[].' ) ) {
				[ $list_key, $rest ] = explode( '[].', $path, 2 );
				[ $link_key, $leaf ] = explode( '.', $rest, 2 );
				if ( is_array( $settings[ $list_key ] ?? null ) ) {
					$list = $settings[ $list_key ];
					foreach ( $list as $idx => $item ) {
						if ( is_array( $item ) && ! Frontier::isDynamic( $item, $link_key ) && is_array( $item[ $link_key ] ?? null ) && is_string( $item[ $link_key ][ $leaf ] ?? null ) ) {
							$swapped = $this->swapExternalUrl( $item[ $link_key ][ $leaf ], $lang );
							if ( null !== $swapped ) {
								$item[ $link_key ][ $leaf ] = $swapped;
								$list[ $idx ]               = $item;
							}
						}
					}
					$settings[ $list_key ] = $list;
				}
				continue;
			}
			[ $link_key, $leaf ] = explode( '.', $path, 2 );
			if ( ! Frontier::isDynamic( $settings, $link_key ) && is_array( $settings[ $link_key ] ?? null ) && is_string( $settings[ $link_key ][ $leaf ] ?? null ) ) {
				$swapped = $this->swapExternalUrl( $settings[ $link_key ][ $leaf ], $lang );
				if ( null !== $swapped ) {
					$settings[ $link_key ][ $leaf ] = $swapped;
				}
			}
		}
		return $settings;
	}

	private function swapExternalUrl( string $url, string $lang ): ?string {
		$trimmed = trim( $url );
		if ( ! Extractor::isUrlOverrideCandidate( $trimmed ) ) {
			return null;
		}
		$swapped = $this->resolver->translateText( $trimmed, $lang, false, true );
		if ( null === $swapped || trim( $swapped ) === $trimmed || ! TranslationWrite::isDestination( $swapped ) || ! Resolver::isSafeHref( $swapped ) ) {
			return null;
		}
		$this->resolver->urlVersions()->note( $swapped );
		return $swapped;
	}

	/**
	 * Swap per-language images on MEDIA controls (local attachment ID+URL, or external CDN with id='').
	 * Also translates inline `alt` on external V3 images and preserves translated `alt` on CDN downgrade.
	 *
	 * @param array<string,mixed>        $settings
	 * @param callable(string):(?string) $one
	 * @return array<string,mixed>
	 */
	private function swapNodeMedia( string $widget, array $settings, string $lang, callable $one, bool $can_swap_media ): array {
		$require_local = 'image-gallery' === $widget;
		foreach ( Frontier::MEDIA[ $widget ] as $path => $mode ) {
			if ( ! Frontier::allowsMedia( $widget, $path, $settings ) ) {
				continue;
			}
			if ( str_contains( $path, '[].' ) ) {
				[ $list_key, $leaf ] = explode( '[].', $path, 2 );
				if ( is_array( $settings[ $list_key ] ?? null ) ) {
					$list = $settings[ $list_key ];
					foreach ( $list as $idx => $item ) {
						if ( ! is_array( $item ) || Frontier::isDynamic( $item, $leaf ) || ! is_array( $item[ $leaf ] ?? null ) ) {
							continue;
						}
						if ( 'gallery' === $mode ) {
							$gallery = $item[ $leaf ];
							foreach ( $gallery as $gidx => $sub ) {
								if ( is_array( $sub ) ) {
									$gallery[ $gidx ] = $this->swapImageEntry( $sub, $lang, $one, $can_swap_media, $require_local );
								}
							}
							$item[ $leaf ] = $gallery;
						} else {
							$item[ $leaf ] = $this->swapImageEntry( $item[ $leaf ], $lang, $one, $can_swap_media, $require_local );
						}
						$list[ $idx ] = $item;
					}
					$settings[ $list_key ] = $list;
				}
				continue;
			}
			if ( Frontier::isDynamic( $settings, $path ) || ! is_array( $settings[ $path ] ?? null ) ) {
				continue;
			}
			if ( 'gallery' === $mode ) {
				foreach ( $settings[ $path ] as $idx => $item ) {
					if ( is_array( $item ) ) {
						$settings[ $path ][ $idx ] = $this->swapImageEntry( $item, $lang, $one, $can_swap_media, $require_local );
					}
				}
			} else {
				$settings[ $path ] = $this->swapImageEntry( $settings[ $path ], $lang, $one, $can_swap_media, $require_local );
			}
		}
		return $settings;
	}

	/**
	 * @param array<string,mixed>        $img
	 * @param callable(string):(?string) $one
	 * @return array<string,mixed>
	 */
	private function swapImageEntry( array $img, string $lang, callable $one, bool $can_swap_media, bool $require_local = false ): array {
		$orig_id = is_numeric( $img['id'] ?? null ) ? (int) $img['id'] : 0;
		$swapped = $can_swap_media ? $this->resolveImageSwap( Frontier::mediaUrlOf( $img, $this->documents->media() ), $lang ) : null;
		if ( null !== $swapped ) {
			if ( $swapped['id'] > 0 ) {
				$img['id']  = $swapped['id'];
				$img['url'] = $swapped['url'];
				unset( $img['alt'] );
				return $img;
			}
			if ( $require_local ) {
				return $img;
			}
			if ( $orig_id > 0 && ! array_key_exists( 'alt', $img ) ) {
				$orig_alt = $this->documents->media()->altFor( $orig_id );
				if ( '' !== $orig_alt ) {
					$tr_alt     = $one( $orig_alt );
					$img['alt'] = is_string( $tr_alt ) && '' !== $tr_alt ? $tr_alt : $orig_alt;
				}
			}
			$img['id']  = '';
			$img['url'] = $swapped['url'];
			if ( 0 === $orig_id && is_string( $img['alt'] ?? null ) && '' !== trim( $img['alt'] ) ) {
				$tr = $one( trim( $img['alt'] ) );
				if ( is_string( $tr ) && '' !== $tr ) {
					$img['alt'] = $tr;
				}
			}
			return $img;
		}
		if ( 0 === $orig_id && is_string( $img['alt'] ?? null ) && '' !== trim( $img['alt'] ) ) {
			$tr = $one( trim( $img['alt'] ) );
			if ( is_string( $tr ) && '' !== $tr ) {
				$img['alt'] = $tr;
			}
		}
		return $img;
	}

	/**
	 * Resolve a per-language image replacement for $src (local attachment ID+URL, or external CDN with id=0).
	 *
	 * @return array{id:int,url:string}|null
	 */
	private function resolveImageSwap( string $src, string $lang ): ?array {
		if ( '' === $src ) {
			return null;
		}
		$media = $this->documents->media();
		$unit  = $this->documents->mediaUnit( $src );
		if ( null === $unit || ! isset( $this->tm->gates()->mediaHashes( $lang )[ (string) $unit['hash'] ] ) ) {
			return null;
		}
		$swapped = $this->resolver->translateText( $src, $lang, false, true );
		if ( null === $swapped || $swapped === $src ) {
			return null;
		}
		$swapped = trim( $swapped );
		if ( 1 !== preg_match( '#^https?://[^\s\x00-\x1f\x7f"<>]+$#i', $swapped ) || $media->isDeletedLocal( $swapped ) ) {
			return null;
		}
		$target = $media->idFor( $swapped );
		if ( $target > 0 ) {
			return array( 'id' => $target, 'url' => $media->urlFor( $target ) );
		}
		return array( 'id' => 0, 'url' => $swapped );
	}
}
