<?php
/**
 * The block-format registry: block name => owning format, an O(1) dispatch.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Blocks;

use ZeroLingua\Core\Hooks;

final class BlockFormats {

	/** @var array<string,BlockFormat> block name => format */
	private array $by_name = array();

	/** @var array<string,BlockFormat> format id => format */
	private array $by_id = array();

	/**
	 * The registry a PLAIN post body is walked and served with, when it claims more than
	 * this one — see addForPlainBodies() and forBody(). Null: every body is this registry.
	 */
	private ?self $plain = null;

	/**
	 * Post types whose content core never prints through `the_content`: a block template
	 * and its parts, and a navigation menu, are rendered by do_blocks() alone — so no
	 * served body scope (Render\RenderAdapter) ever reaches their blocks, and forBody()
	 * must not claim what the render would not serve.
	 */
	private const NOT_A_BODY = array( 'wp_template', 'wp_template_part', 'wp_navigation' );

	/** Memo for etchInstalled(); a filesystem probe must not run per block. */
	private static ?bool $etch_installed = null;

	/**
	 * Memo for canSwapNestedBlocks(): what this WordPress can do does not change inside a
	 * request, and every request asks it (Core\Recollector::shape(), through coreBlocksAuto()).
	 */
	private static ?bool $nested_swap = null;

	/** What THIS site registers. The composition root and every default-constructed Extractor/Resolver go through here. */
	public static function wire(): self {
		$formats = new self();

		// Etch is registered unconditionally: `etch/*` blocks in post_content must
		// keep resolving their translations while Etch itself is deactivated, or a
		// deactivation would orphan every stored translation and serve source text.
		$formats->add( 'etch', new EtchFormat() );

		if ( self::coreBlocksEnabled() ) {
			$formats->add( 'gutenberg', new GutenbergFormat() );
		} elseif ( self::coreBlocksInPlainBodies() ) {
			$formats->addForPlainBodies( 'gutenberg', new GutenbergFormat() );
		}

		return $formats;
	}

	/** Every format the plugin ships, wired unconditionally. Not for runtime — this is what the drift gate and the shipped-set tests read. */
	public static function catalog(): self {
		return ( new self() )
			->add( 'etch', new EtchFormat() )
			->add( 'gutenberg', new GutenbergFormat() );
	}

	/**
	 * Should core blocks be translated in every document? Default off where Etch is installed, on where not; under
	 * «auto» plain bodies are asked apart (coreBlocksInPlainBodies()).
	 */
	public static function coreBlocksEnabled(): bool {
		// Off-WP (the pure unit suite / a portable runtime) there is no filter to
		// ask and no site to detect: the answer is deterministic.
		if ( ! function_exists( 'apply_filters' ) ) {
			return false;
		}

		// HARD REQUIREMENT. Core blocks are translated by rewriting the parsed block's
		// `innerContent`, and for a NESTED block that only reaches the page from WP 6.8
		// (WP_Block::refresh_parsed_block_dependents() re-reads it after the filter).
		// Earlier, a nested block would be counted translated yet render the source
		// language, so this refuses rather than half-works.
		if ( ! self::canSwapNestedBlocks() ) {
			return false;
		}

		/**
		 * Translate WordPress core blocks (`core/paragraph`, `core/heading`, …).
		 *
		 * @param bool $enabled Default: true when no Etch install is detected.
		 */
		$mode = \ZeroLingua\Core\SiteOptions::coreBlocks();
		$on   = 'auto' === $mode ? ! self::etchInstalled() : 'on' === $mode;
		return (bool) Hooks::filter( 'zero_lingua/translate_core_blocks', $on );
	}

	/** …and in a plain post body (no `etch/*` block), where the answer above is no? */
	public static function coreBlocksInPlainBodies(): bool {
		if ( ! function_exists( 'apply_filters' ) || ! self::canSwapNestedBlocks() || 'auto' !== \ZeroLingua\Core\SiteOptions::coreBlocks() ) {
			return false;
		}
		/**
		 * Translate WordPress core blocks in a post body that holds no Etch block.
		 *
		 * @param bool   $enabled Default: true — what «auto» means for a plain body.
		 * @param string $scope   'plain-body': asked for plain post bodies only, after the answer
		 *                        for every document was false.
		 */
		return (bool) Hooks::filter( 'zero_lingua/translate_core_blocks', true, 'plain-body' );
	}

	/**
	 * Does this WordPress re-read a nested block's `innerContent` after `render_block_data`? True from 6.8
	 * (WP_Block::refresh_parsed_block_dependents).
	 */
	private static function canSwapNestedBlocks(): bool {
		return self::$nested_swap ??= class_exists( '\WP_Block' ) && method_exists( '\WP_Block', 'refresh_parsed_block_dependents' );
	}

	/**
	 * What «auto» resolves to for core blocks before any listener (Settings → content,
	 * Core\Recollector::shape()): 'on' with no Etch install, 'plain' for every body but an
	 * Etch document, 'off' on a WordPress before 6.8 that cannot swap a nested block.
	 */
	public static function coreBlocksAuto(): string {
		if ( ! self::canSwapNestedBlocks() ) {
			return 'off';
		}
		return self::etchInstalled() ? 'plain' : 'on';
	}

	/**
	 * Is the Etch builder openable right now? Unlike etchInstalled() (which keys the
	 * defaults), a signpost must be followable, so a deactivated Etch gets the panel link.
	 * Used by Admin\SettingsPage::signpost and the panel's `hasEtch` (Admin\BuilderPanel).
	 */
	public static function etchActive(): bool {
		return defined( 'ETCH_PLUGIN_FILE' );
	}

	/**
	 * Is Etch present, active or deactivated? For the defaults only (coreBlocksEnabled);
	 * user-facing pointers ask etchActive(). The folder-name probe is deliberate: a renamed
	 * folder only gets core blocks on by default, which the filter overrides.
	 */
	private static function etchInstalled(): bool {
		if ( null !== self::$etch_installed ) {
			return self::$etch_installed;
		}
		if ( defined( 'ETCH_PLUGIN_FILE' ) ) {
			return self::$etch_installed = true;
		}
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			return self::$etch_installed = false;
		}
		return self::$etch_installed = is_file( WP_PLUGIN_DIR . '/etch/etch.php' );
	}

	/**
	 * Claim every block name a format declares. First claim wins so a colliding
	 * format loses deterministically rather than throwing on a live site.
	 */
	public function add( string $id, BlockFormat $format ): self {
		$this->by_id[ $id ] = $format;
		foreach ( $format->blockNames() as $name ) {
			if ( ! isset( $this->by_name[ $name ] ) ) {
				$this->by_name[ $name ] = $format;
			}
		}
		return $this;
	}

	/**
	 * Claim a format's blocks in plain post bodies only (no `etch/*` block; not documents, templates or blocks
	 * outside a body): «auto» on an Etch install.
	 */
	public function addForPlainBodies( string $id, BlockFormat $format ): self {
		$this->plain = ( $this->plain ?? clone $this )->add( $id, $format );
		return $this;
	}

	/**
	 * The registry a post body is walked, served and written with: plain for a body with no `etch/*` block, this
	 * one for Etch documents and NOT_A_BODY types.
	 *
	 * @param string $post_type '' when the content is a body by construction (`the_content`, a public post).
	 */
	public function forBody( string $content, string $post_type = '' ): self {
		if ( null === $this->plain || in_array( $post_type, self::NOT_A_BODY, true ) || self::isEtchDocument( $content ) ) {
			return $this;
		}
		return $this->plain;
	}

	/**
	 * The registry block references are read with (Extractor::componentRefs()/loopIds(), Resolver::postRefsIn()):
	 * the plain one wherever bodies are split.
	 */
	public function forRefs(): self {
		return $this->plain ?? $this;
	}

	/** Does a plain body claim more than this registry — is there anything for forBody() to tell apart? */
	public function splitsBodies(): bool {
		return null !== $this->plain;
	}

	/** Does this content hold an `etch/*` block? */
	public static function isEtchDocument( string $content ): bool {
		return str_contains( $content, 'wp:etch/' ) && 1 === preg_match( '/<!--\s+wp:etch\//', $content );
	}

	/** The format that owns this block name, or null when nothing does. */
	public function format( string $block_name ): ?BlockFormat {
		return $this->by_name[ $block_name ] ?? null;
	}

	/** Does any registered format own this block name? */
	public function handles( string $block_name ): bool {
		return isset( $this->by_name[ $block_name ] );
	}

	/** @return array<string,BlockFormat> format id => format */
	public function all(): array {
		return $this->by_id;
	}
}
