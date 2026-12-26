<?php
/**
 * What the structural layer was offered and deliberately refused, for this render only, so the HTML seam
 * neither serves nor collects it (a `select` prop's `primary` must not become `primario`).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

final class Refused {

	/**
	 * Refused source text => true. Normalised the way `Seam\Segmenter` normalises a token — decoded once, then
	 * trimmed — so the two sides are comparing the same spelling of the same string.
	 *
	 * @var array<string,true>
	 */
	private array $texts = array();

	/** @var array<string,true> the same, as the memory names them: a text with tags, or one the theme's quotes changed */
	private array $hashes = array();

	/** Record a value the structural layer was offered and did not translate. */
	public function note( string $value, string $hash = '' ): void {
		if ( '' !== $hash ) {
			$this->hashes[ $hash ] = true;
		}
		$text = trim( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $text ) {
			return;
		}
		$this->texts[ $text ] = true;
	}

	public function hasHash( string $hash ): bool {
		return isset( $this->hashes[ $hash ] );
	}

	/** Nothing was refused on this render — the answer on nearly every page. */
	public function isEmpty(): bool {
		return array() === $this->texts;
	}

	/**
	 * Was this exact text refused? `$value` is expected already normalised (a
	 * segment token, or an attribute's decoded value); normalising here again would
	 * hide a caller that is comparing raw bytes.
	 */
	public function has( string $value ): bool {
		return array() !== $this->texts && isset( $this->texts[ $value ] );
	}

	/**
	 * The set itself, for a caller that tests many values against it — the seam walks every token of every segment
	 * and an accessor call per token is the one cost this class can actually be charged for.
	 *
	 * @return array<string,true>
	 */
	public function texts(): array {
		return $this->texts;
	}
}
