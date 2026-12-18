<?php
/**
 * Zerø Lingua — who wrote each translation, by the name a person reads. The store keeps `updated_by` as a user
 * id (TranslationMemory::metaRow, `by`); the panel says «approved · Marco · oct 20» (DECISIONS L26051).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

final class Writers {

	/**
	 * Every row's `by` named as `who`, each user looked up once.
	 *
	 * @param array<string,array<int|string,array<string,mixed>>> $meta   hash => (lang, or a list's index => meta row)
	 * @param callable|null                                       $nameOf id => display name (for tests)
	 * @return array<string,array<int|string,array<string,mixed>>>
	 */
	public static function named( array $meta, ?callable $nameOf = null ): array {
		$nameOf = $nameOf ?? static function ( int $id ): string {
			$user = get_userdata( $id );
			return $user ? (string) $user->display_name : '';
		};
		$names = array();
		foreach ( $meta as $hash => $langs ) {
			foreach ( $langs as $lang => $row ) {
				$id = is_numeric( $row['by'] ?? null ) ? (int) $row['by'] : 0;
				if ( $id > 0 ) {
					$names[ $id ] = $names[ $id ] ?? $nameOf( $id );
					$meta[ $hash ][ $lang ]['who'] = $names[ $id ];
				}
			}
		}
		return $meta;
	}
}
