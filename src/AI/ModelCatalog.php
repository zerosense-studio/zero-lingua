<?php
/**
 * The model dropdown: the hand-written list (AiSettings::modelChoices(), the floor: labelled,
 * flagship-first, the source of defaultModel(), working with no key or network), widened by
 * the vendor's own list, fresher and cached. The merge is one-way: the live list only adds ids,
 * never removes, reorders or relabels one, and never changes which model is used (that would
 * change a client's bill and output).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\AI;

use ZeroLingua\Core\Persisted;

final class ModelCatalog {

	/** One cache entry per provider: the ids the vendor last listed. */
	private const PREFIX = Persisted::AI_MODELS;

	/**
	 * A second, SHORT entry written only when an ask failed, so a dead endpoint or
	 * a wrong key is not re-dialled on every settings open. It is separate from the
	 * list itself because a failure must never shorten the life of a good list.
	 */
	private const WAIT = Persisted::AI_MODELS_WAIT;

	private const TTL      = 12 * HOUR_IN_SECONDS;
	private const TTL_WAIT = 10 * MINUTE_IN_SECONDS;

	/**
	 * What the dropdown offers, per provider. Reads only, never the network: it feeds Settings::snapshot(), which
	 * many routes return; refresh() is the route's.
	 *
	 * @return array<string,array<string,string>> provider => (model id => label)
	 */
	public static function choices(): array {
		$out = AiSettings::modelChoices();
		foreach ( $out as $provider => $hand ) {
			$out[ $provider ] = $hand + self::cached( (string) $provider );
		}
		return $out;
	}

	/**
	 * The ids cached for one provider — empty when nothing has been asked yet, or when the entry has expired.
	 * Empty is not a failure state: `choices()` merges nothing and the hand-written list stands on its own.
	 *
	 * @return array<string,string>
	 */
	public static function cached( string $provider ): array {
		$value = get_transient( self::PREFIX . $provider );
		return is_array( $value ) ? array_map( 'strval', $value ) : array();
	}

	/** Is it time to ask this provider again? True only when there is no cached list AND no recent failure. */
	public static function stale( string $provider ): bool {
		return false === get_transient( self::PREFIX . $provider )
			&& false === get_transient( self::WAIT . $provider );
	}

	/**
	 * Ask the provider and cache the answer.
	 *
	 * @return string the cause of the failure ('' = the list is fresh)
	 */
	public static function refresh( AiClient $client, string $provider ): string {
		$fresh = $client->listModels( $provider );
		if ( array() !== $fresh ) {
			set_transient( self::PREFIX . $provider, $fresh, self::TTL );
			delete_transient( self::WAIT . $provider );
			return '';
		}
		// Only a list there was: storing an empty one would read as fresh for the whole TTL, and
		// the short wait below would never let the next ask out (audit 03-10).
		$previous = self::cached( $provider );
		if ( array() !== $previous ) {
			set_transient( self::PREFIX . $provider, $previous, self::TTL );
		}
		set_transient( self::WAIT . $provider, 1, self::TTL_WAIT );
		return $client->lastCause();
	}

	/**
	 * Drop what we know about a provider, so the next ask goes out for real. Called when the engine settings are
	 * saved: the key that just arrived is usually the reason the last ask came back empty.
	 */
	public static function forget( string $provider ): void {
		delete_transient( self::PREFIX . $provider );
		delete_transient( self::WAIT . $provider );
	}
}
