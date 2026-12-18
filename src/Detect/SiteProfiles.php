<?php
/**
 * The site's language profiles, built once a day and kept.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Hasher;

final class SiteProfiles {

	private const TTL      = 86400;
	private const COLD_TTL = 3600;

	/** @var array<string,array{letters:int,trigrams:array<string,float>}>|null */
	private ?array $profiles = null;

	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly Registry $registry,
		private readonly Hasher $hasher
	) {}

	/**
	 * code => profile, for every enabled language.
	 *
	 * @return array<string,array{letters:int,trigrams:array<string,float>}>
	 */
	public function all(): array {
		if ( null !== $this->profiles ) {
			return $this->profiles;
		}
		$kept = get_transient( Persisted::LANG_PROFILES );
		if ( is_array( $kept ) && array_keys( $kept ) === $this->codes() ) {
			return $this->profiles = $kept;
		}
		return $this->rebuild();
	}

	/**
	 * The profiles kept, never rebuilt: what a save may afford.
	 *
	 * @return array<string,array{letters:int,trigrams:array<string,float>}>
	 */
	public function kept(): array {
		if ( null !== $this->profiles ) {
			return $this->profiles;
		}
		$kept = get_transient( Persisted::LANG_PROFILES );
		return is_array( $kept ) && array_keys( $kept ) === $this->codes() ? ( $this->profiles = $kept ) : array();
	}

	/**
	 * @return array<string,array{letters:int,trigrams:array<string,float>}>
	 */
	public function rebuild(): array {
		$def      = $this->registry->default()['code'] ?? '';
		$default  = is_scalar( $def ) ? (string) $def : '';
		$profiles = array();
		foreach ( $this->codes() as $code ) {
			$texts = array();
			foreach ( $this->tm->rows()->profileTexts( $code, $code === $default ) as $text ) {
				$clean = Sample::clean( $this->hasher->stripTokens( $text ) );
				if ( '' !== $clean ) {
					$texts[] = $clean;
				}
			}
			$profiles[ $code ] = SiteProfile::build( $texts );
		}
		$ttl = self::TTL;
		foreach ( $profiles as $profile ) {
			if ( (int) ( $profile['letters'] ?? 0 ) < SiteProfile::MIN_LETTERS ) {
				$ttl = self::COLD_TTL;
				break;
			}
		}
		set_transient( Persisted::LANG_PROFILES, $profiles, $ttl );
		return $this->profiles = $profiles;
	}

	/** Drop cached profiles so the next read rebuilds from TranslationMemory. */
	public function invalidate(): void {
		$this->profiles = null;
		delete_transient( Persisted::LANG_PROFILES );
	}

	/** @return list<string> */
	private function codes(): array {
		return array_values( array_map( static fn( array $l ): string => isset( $l['code'] ) && is_scalar( $l['code'] ) ? (string) $l['code'] : '', $this->registry->enabled() ) );
	}
}
