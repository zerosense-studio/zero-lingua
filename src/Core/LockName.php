<?php
/**
 * The name of an advisory lock (GET_LOCK) for THIS install.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

final class LockName {

	/**
	 * `$stem` plus one hash of the database name AND the table prefix: GET_LOCK's namespace is the whole server,
	 * and two installs can share one database.
	 */
	public static function of( string $stem ): string {
		global $wpdb;
		return $stem . md5( (string) $wpdb->dbname . '|' . (string) $wpdb->prefix );
	}
}
