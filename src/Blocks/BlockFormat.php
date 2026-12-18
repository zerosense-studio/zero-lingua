<?php
/**
 * One family of blocks: the plugin's only interface, because it is the seam that dispatches by block name
 * (etch/* and core/* share one post_content), never by mode.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Blocks;

interface BlockFormat {

	/**
	 * Every block name this format claims: exact names only, so two formats cannot fight over a block and "no
	 * double translation" is checkable (BlockFormats::add()).
	 *
	 * @return string[]
	 */
	public function blockNames(): array;

	/**
	 * Raw candidate strings on this block; the engine still filters them through `Extractor::unit()`. `url` lets
	 * one value past the machine-value filter as an overridable link, per value.
	 *
	 * @param array<string,mixed> $block a parsed block
	 * @return array<int,array{value:string,url:bool,subtree?:bool}>
	 */
	public function fields( array $block ): array;

	/**
	 * The block with its text swapped for $lang.
	 *
	 * @param array<string,mixed> $block a parsed block
	 * @param callable(string,bool=,bool=,array<int,int>|null=,array<int,string>|null=):(string|null) $translate value, `is url`,
	 *        `is a refusal`; by ref, tag order (PLAN-DEUDA D60) and hrefs. Null = leave it alone.
	 * @param (callable(string[]):void)|null $prime batch hint (Resolver::primeTexts()).
	 * @return array<string,mixed>
	 */
	public function swap( array $block, callable $translate, ?callable $prime = null ): array;

	/**
	 * Other translatable documents this block pulls in. `posts` are post IDs whose own content/definitions belong
	 * to this page in the panel (Etch components; a `core/block` synced pattern).
	 *
	 * @param array<string,mixed> $block a parsed block
	 * @return array{posts:array<int,int>,loops:array<int,string>}
	 */
	public function refs( array $block ): array;

	/**
	 * Raw candidate strings a referenced post declares as DEFINITIONS rather than as content — Etch component
	 * property defaults, which live in post meta and are never reachable by walking `post_content`.
	 *
	 * @return string[]
	 */
	public function definitionValues( int $post_id ): array;
}
