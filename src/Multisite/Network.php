<?php
/**
 * Optional multisite network module (`docs/MULTISITE.md`, `ROADMAP.md` L88-91): loaded only when
 * `is_multisite()` is true (0 lines on single-site WordPress).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Multisite;

use ZeroLingua\AI\AiSettings;
use ZeroLingua\Bricks\Components as BricksComponents;
use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Bricks\GlobalElements as BricksGlobalElements;
use ZeroLingua\Core\Activator;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\RequestKind;
use ZeroLingua\Frontend\CachePurge;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Security\Secret;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\Schema;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;

final class Network {

	public const OPT_LICENSE       = Persisted::NETWORK_LICENSE;
	public const OPT_AI            = Persisted::NETWORK_AI;
	public const OPT_GLOSSARY      = Persisted::NETWORK_GLOSSARY;
	public const OPT_KEEP_DATA     = Persisted::NETWORK_KEEP_DATA;
	public const BRICKS_FANOUT_CAP = 50;

	/** Loaded only on WordPress Multisite installations. */
	public static function active(): bool {
		return is_multisite();
	}

	/** Whether network settings ask to keep data across all sites on uninstall. */
	public static function keepDataOnUninstall(): bool {
		return is_multisite() && ! empty( get_site_option( self::OPT_KEEP_DATA, 0 ) );
	}

	/** Whether Zerø Lingua is network-activated across the multisite network. */
	public static function isNetworkActive(): bool {
		if ( ! is_multisite() ) {
			return false;
		}
		$basename = self::pluginBasename();
		if ( function_exists( 'is_plugin_active_for_network' ) ) {
			return is_plugin_active_for_network( $basename );
		}
		$plugins = get_site_option( 'active_sitewide_plugins', array() );
		return is_array( $plugins ) && isset( $plugins[ $basename ] );
	}

	public static function pluginBasename(): string {
		return defined( 'ZERO_LINGUA_FILE' ) && function_exists( 'plugin_basename' )
			? plugin_basename( ZERO_LINGUA_FILE )
			: 'zero-lingua/zero-lingua.php';
	}

	public function register(): void {
		if ( ! self::active() ) {
			return;
		}
		add_action( 'switch_blog', array( self::class, 'onSwitchBlog' ), 10, 2 );
		add_filter( 'wpmu_drop_tables', array( $this, 'onDropTables' ), 10, 2 );
		add_action( 'wp_uninitialize_site', array( $this, 'onUninitializeSite' ), 10, 1 );

		if ( ! RequestKind::frontRead() ) {
			add_action( 'update_option_' . BricksGlobalElements::OPTION, array( $this, 'onBricksGlobalElementsSaved' ), 20, 0 );
			add_action( 'add_option_' . BricksGlobalElements::OPTION, array( $this, 'onBricksGlobalElementsSaved' ), 20, 0 );
			add_action( 'update_option_' . BricksComponents::OPTION, array( $this, 'onBricksComponentsSaved' ), 20, 0 );
			add_action( 'add_option_' . BricksComponents::OPTION, array( $this, 'onBricksComponentsSaved' ), 20, 0 );
		}

		if ( ! self::isNetworkActive() ) {
			return;
		}
		add_action( 'wp_initialize_site', array( $this, 'onInitializeSite' ), 20, 1 );

		if ( ! RequestKind::frontRead() ) {
			( new NetworkAdminPage() )->register();
		}
	}

	/** `switch_blog`: clear non-blog-keyed static request memos without autoloading unloaded classes. */
	public static function onSwitchBlog( int $new_blog_id, int $prev_blog_id ): void {
		unset( $new_blog_id, $prev_blog_id );
		if ( class_exists( \ZeroLingua\Store\PostAbsent::class, false ) ) {
			\ZeroLingua\Store\PostAbsent::flush();
		}
		if ( class_exists( \ZeroLingua\Store\IdAliases::class, false ) ) {
			\ZeroLingua\Store\IdAliases::flush();
		}
		if ( class_exists( \ZeroLingua\Store\Verdicts::class, false ) ) {
			\ZeroLingua\Store\Verdicts::flush();
		}
		if ( class_exists( \ZeroLingua\Core\SiteOptions::class, false ) ) {
			\ZeroLingua\Core\SiteOptions::forget();
		}
		if ( class_exists( BricksGlobalElements::class, false ) ) {
			BricksGlobalElements::forget();
		}
		if ( class_exists( BricksComponents::class, false ) ) {
			BricksComponents::forget();
		}
		if ( class_exists( \ZeroLingua\Store\Routes::class, false ) ) {
			\ZeroLingua\Store\Routes::resetBumped();
		}
		if ( class_exists( \ZeroLingua\Store\TermRoutes::class, false ) ) {
			\ZeroLingua\Store\TermRoutes::resetBumped();
		}
		if ( class_exists( \ZeroLingua\Frontend\DynamicFields::class, false ) ) {
			\ZeroLingua\Frontend\DynamicFields::forgetConfiguration();
		}
	}

	/** `wp_initialize_site` (priority 20): install schema, seed language, and flush rules on the new subsite. */
	public function onInitializeSite( mixed $new_site ): void {
		$blog_id = is_object( $new_site ) && isset( $new_site->blog_id ) ? (int) $new_site->blog_id : 0;
		if ( $blog_id <= 0 || ! self::isNetworkActive() ) {
			return;
		}
		switch_to_blog( $blog_id );
		try {
			Activator::activateSite();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * `wpmu_drop_tables`: append this subsite's Zerø Lingua tables when a subsite is deleted.
	 *
	 * @return string[]
	 */
	public function onDropTables( mixed $tables, mixed $blog_id = 0 ): array {
		$list = is_array( $tables ) ? array_map( 'strval', $tables ) : array();
		$id   = is_numeric( $blog_id ) && (int) $blog_id > 0
			? (int) $blog_id
			: ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0 );
		if ( $id <= 0 ) {
			return $list;
		}
		return array_values( array_unique( array_merge( $list, Schema::blogTables( $id ) ) ) );
	}

	/** `wp_uninitialize_site`: remove compiled text packs in `WP_LANG_DIR/zero-lingua/<blog_id>/`. */
	public function onUninitializeSite( mixed $old_site ): void {
		$blog_id = is_object( $old_site ) && isset( $old_site->blog_id ) ? (int) $old_site->blog_id : 0;
		if ( $blog_id <= 0 || ! defined( 'WP_LANG_DIR' ) ) {
			return;
		}
		$dir = rtrim( (string) WP_LANG_DIR, '/\\' ) . '/zero-lingua/' . $blog_id;
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( array( '/*.l10n.php', '/*.tmp', '/catalog-*.json' ) as $pattern ) {
			foreach ( (array) glob( $dir . $pattern ) as $file ) {
				if ( is_string( $file ) && is_file( $file ) ) {
					function_exists( 'wp_delete_file' ) ? wp_delete_file( $file ) : unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * Read-time inheritance of the encrypted network license key on subsites without a key of their own.
	 * Never touches `option_` filters so subsite writes never copy the network key into the subsite row.
	 *
	 * @param array<string,mixed> $local
	 * @return array<string,mixed>
	 */
	public static function inheritedLicense( array $local ): array {
		if ( ! self::isNetworkActive() ) {
			return $local;
		}
		$has_own = '' !== self::str( $local['key'] ?? '' ) && empty( $local['from_network'] );
		if ( $has_own ) {
			return $local;
		}
		$net = get_site_option( self::OPT_LICENSE, array() );
		$key = is_array( $net ) ? self::str( $net['key'] ?? '' ) : '';
		if ( '' === $key || ! empty( $local['network_opted_out'] ) ) {
			return ! empty( $local['from_network'] ) || ! empty( $local['network_opted_out'] ) ? array() : $local;
		}
		$local_site = self::str( $local['site'] ?? '' );
		if ( ! empty( $local['from_network'] )
			&& Secret::decrypt( $key ) === Secret::decrypt( self::str( $local['key'] ?? '' ) )
			&& ( '' === $local_site || HomeUrl::identity() === $local_site ) ) {
			return $local;
		}
		return array( 'key' => $key, 'from_network' => true );
	}

	/**
	 * Read-time inheritance of provider, models, keys, base URL, and budgets from `zl_network_ai`.
	 *
	 * @param array<string,mixed> $local
	 * @return array<string,mixed>
	 */
	public static function inheritedAi( array $local ): array {
		if ( ! self::isNetworkActive()
			|| self::hasOwnAiKeys( $local )
			|| '' !== trim( self::str( $local['base_url'] ?? '' ) ) ) {
			return $local;
		}
		$net = get_site_option( self::OPT_AI, array() );
		if ( ! is_array( $net ) || array() === $net ) {
			return $local;
		}
		$local_prov    = self::str( $local['provider'] ?? '' );
		$same_provider = '' === $local_prov || $local_prov === self::str( $net['provider'] ?? '' );
		$fields        = $same_provider
			? array( 'provider', 'model', 'bulk_model', 'effort', 'base_url', 'keys' )
			: array( 'provider', 'effort', 'keys' );
		foreach ( $fields as $field ) {
			if ( array_key_exists( $field, $net ) && '' !== $net[ $field ] && array() !== $net[ $field ]
				&& ( ! array_key_exists( $field, $local ) || '' === $local[ $field ] || array() === $local[ $field ] ) ) {
				$local[ $field ] = $net[ $field ];
			}
		}
		if ( is_array( $net['budgets'] ?? null ) && array() !== $net['budgets'] ) {
			$local_budgets = is_array( $local['budgets'] ?? null ) ? $local['budgets'] : array();
			$budgets       = array_merge( $net['budgets'], $local_budgets );
			// On the network's keys its cap holds: a subsite may lower it, never lift it by saving 0 (R2-07).
			foreach ( $net['budgets'] as $prov => $row ) {
				$cap  = is_array( $row ) && is_numeric( $row['cap'] ?? null ) ? (int) $row['cap'] : 0;
				$mine = $budgets[ $prov ] ?? null;
				if ( $cap > 0 && is_array( $mine ) ) {
					$own              = is_numeric( $mine['cap'] ?? null ) ? (int) $mine['cap'] : 0;
					$mine['cap']      = $own > 0 ? min( $own, $cap ) : $cap;
					$budgets[ $prov ] = $mine;
				}
			}
			$local['budgets'] = $budgets;
		}
		return $local;
	}

	/** Read-time union of network glossary lines underneath subsite glossary lines. */
	public static function inheritedGlossary( string $local ): string {
		if ( ! self::isNetworkActive() ) {
			return $local;
		}
		$net_raw = self::str( get_site_option( self::OPT_GLOSSARY, '' ) );
		if ( '' === trim( $net_raw ) ) {
			return $local;
		}
		return self::mergeGlossaryText( $local, $net_raw );
	}

	/**
	 * Omit submitted AI engine fields that merely echo the inherited network values when the subsite
	 * had no local override of its own, so saving the Engine tab never detaches the subsite from the network.
	 *
	 * @param array<string,mixed> $had  Raw subsite `zl_ai` before save.
	 * @param array<string,mixed> $next Candidate `zl_ai` after applying `$input`.
	 * @return array<string,mixed>
	 */
	public static function stripUnchangedAi( array $had, array $next ): array {
		if ( ! self::isNetworkActive() || self::hasOwnAiKeys( $next ) ) {
			return $next;
		}
		$net = get_site_option( self::OPT_AI, array() );
		if ( ! is_array( $net ) || array() === $net ) {
			return $next;
		}
		$net_prov   = in_array( $net['provider'] ?? null, AiSettings::PROVIDERS, true ) ? (string) $net['provider'] : 'claude';
		$raw_model  = (string) ( $net['model'] ?? '' );
		$net_model  = '' !== $raw_model ? $raw_model : AiSettings::defaultModel( $net_prov );
		$net_bulk   = (string) ( $net['bulk_model'] ?? '' );
		$net_effort = is_string( $net['effort'] ?? null ) && in_array( $net['effort'], AiSettings::EFFORTS, true ) ? $net['effort'] : 'auto';
		$net_base   = rtrim( trim( (string) ( $net['base_url'] ?? '' ) ), '/' );

		if ( '' === self::str( $had['provider'] ?? '' ) && ( $next['provider'] ?? '' ) === $net_prov ) {
			unset( $next['provider'] );
		}
		if ( '' === self::str( $had['model'] ?? '' ) && in_array( self::str( $next['model'] ?? '' ), array( $net_model, $raw_model ), true ) ) {
			unset( $next['model'] );
		}
		if ( '' === self::str( $had['bulk_model'] ?? '' ) && self::str( $next['bulk_model'] ?? '' ) === $net_bulk ) {
			unset( $next['bulk_model'] );
		}
		if ( '' === self::str( $had['effort'] ?? '' ) && self::str( $next['effort'] ?? 'auto', 'auto' ) === $net_effort ) {
			unset( $next['effort'] );
		}
		if ( '' === trim( self::str( $had['base_url'] ?? '' ) ) && rtrim( trim( self::str( $next['base_url'] ?? '' ) ), '/' ) === $net_base ) {
			unset( $next['base_url'], $next['network_base_url'] );
		}
		if ( is_array( $next['budgets'] ?? null ) ) {
			$had_budgets = is_array( $had['budgets'] ?? null ) ? $had['budgets'] : array();
			$net_budgets = is_array( $net['budgets'] ?? null ) ? $net['budgets'] : array();
			foreach ( $next['budgets'] as $prov => $row ) {
				$had_row = is_array( $had_budgets[ $prov ] ?? null ) ? $had_budgets[ $prov ] : array();
				if ( array() !== $had_row || ! is_array( $row ) ) {
					continue;
				}
				$net_row = is_array( $net_budgets[ $prov ] ?? null ) ? $net_budgets[ $prov ] : array();
				if ( (int) ( $row['cap'] ?? 0 ) === (int) ( $net_row['cap'] ?? 0 )
					&& abs( (float) ( $row['price'] ?? 0 ) - (float) ( $net_row['price'] ?? 0 ) ) < 0.0001 ) {
					unset( $next['budgets'][ $prov ] );
				}
			}
			if ( array() === $next['budgets'] && empty( $had['budgets'] ) ) {
				unset( $next['budgets'] );
			}
		}
		return $next;
	}

	/** @return \Generator<int,int> Restores each site even if the caller exits early. */
	public static function sites( int $cap, ?bool &$limited, int $exclude = 0, bool $active_only = true ): \Generator {
		$args = array( 'number' => $cap + ( $exclude ? 2 : 1 ), 'fields' => 'ids' );
		if ( $active_only ) {
			$args += array( 'archived' => 0, 'deleted' => 0 );
		}
		$ids     = array_diff( array_map( 'intval', get_sites( $args ) ), array( 0, $exclude ) );
		$limited = count( $ids ) > $cap;
		foreach ( array_slice( $ids, 0, $cap ) as $id ) {
			switch_to_blog( $id );
			try {
				yield $id;
			} finally {
				restore_current_blog();
			}
		}
	}

	public function onBricksGlobalElementsSaved(): void {
		$this->propagateBricksLibrary( 'elements', 'BRICKS_MULTISITE_USE_MAIN_SITE_GLOBAL_ELEMENTS' );
	}

	public function onBricksComponentsSaved(): void {
		$this->propagateBricksLibrary( 'components', 'BRICKS_MULTISITE_USE_MAIN_SITE_COMPONENTS' );
	}

	/**
	 * When Bricks shares global elements or components from the main site, collect shared strings and
	 * purge page caches across up to `BRICKS_FANOUT_CAP` (50) subsites upon main-site save. True if more sites remain.
	 */
	public function propagateBricksLibrary( string $kind, string $flag_const ): bool {
		if ( ! self::active() || ! defined( $flag_const ) || ! constant( $flag_const ) ) {
			return false;
		}
		if ( function_exists( 'is_main_site' ) && ! is_main_site() ) {
			return false;
		}
		BricksGlobalElements::forget();
		BricksComponents::forget();

		$units = array();
		if ( BricksDocuments::active() ) {
			$docs  = new BricksDocuments( new Extractor( new Hasher() ) );
			$units = 'components' === $kind ? $docs->componentUnits() : $docs->globalElementUnits();
		}

		$main_id = function_exists( 'get_main_site_id' ) ? (int) get_main_site_id() : 1;
		foreach ( self::sites( self::BRICKS_FANOUT_CAP, $limited, $main_id ) as $site_id ) {
			$db_ver = get_option( Persisted::DB_VERSION, 0 );
			if ( ( is_numeric( $db_ver ) ? (int) $db_ver : 0 ) <= 0 ) {
				continue;
			}
			$tm = new TranslationMemory();
			foreach ( $units as $hash => $unit ) {
				$tm->sources()->upsertSource( (string) $hash, (string) $unit['skeleton'], true, Producer::BRICKS );
			}
			( new CachePurge( new Registry(), $tm ) )->purgeAll();
			CachePurge::flush();
		}
		return (bool) $limited;
	}

	/** Merge `$net_raw` glossary entries underneath `$sub_raw` so subsite terms/pairs take precedence. */
	public static function mergeGlossaryText( string $sub_raw, string $net_raw ): string {
		$sub_lines = preg_split( '/\r\n|\r|\n/', $sub_raw ) ?: array();
		$sub_keep  = array();
		$sub_terms = array();
		foreach ( $sub_lines as $raw_line ) {
			$line = trim( $raw_line );
			if ( '' === $line ) {
				continue;
			}
			if ( ! str_contains( $line, '=>' ) ) {
				$sub_keep[ $line ] = true;
				continue;
			}
			[ $term, $rest ] = array_map( 'trim', explode( '=>', $line, 2 ) );
			foreach ( explode( ';', $rest ) as $pair ) {
				if ( preg_match( '/^\s*([a-z0-9_\-]+)\s*:\s*(.+)$/i', $pair, $m ) ) {
					$sub_terms[ $term ][ strtolower( $m[1] ) ] = true;
				}
			}
		}

		$below = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $net_raw ) ?: array() as $raw_line ) {
			$line = trim( $raw_line );
			if ( '' === $line ) {
				continue;
			}
			if ( ! str_contains( $line, '=>' ) ) {
				if ( ! isset( $sub_keep[ $line ] ) && ! isset( $sub_terms[ $line ] ) ) {
					$sub_keep[ $line ] = true;
					$below[]           = $line;
				}
				continue;
			}
			[ $term, $rest ] = array_map( 'trim', explode( '=>', $line, 2 ) );
			if ( '' === $term || isset( $sub_keep[ $term ] ) ) {
				continue;
			}
			$kept_pairs = array();
			foreach ( explode( ';', $rest ) as $pair ) {
				if ( preg_match( '/^\s*([a-z0-9_\-]+)\s*:\s*(.+)$/i', $pair, $m ) ) {
					$lang_key = strtolower( $m[1] );
					if ( empty( $sub_terms[ $term ][ $lang_key ] ) ) {
						$sub_terms[ $term ][ $lang_key ] = true;
						$kept_pairs[]                    = trim( $m[1] ) . ': ' . trim( $m[2] );
					}
				}
			}
			if ( array() !== $kept_pairs ) {
				$below[] = $term . ' => ' . implode( '; ', $kept_pairs );
			}
		}

		if ( array() === $below ) {
			return $sub_raw;
		}
		return '' === trim( $sub_raw ) ? implode( "\n", $below ) : rtrim( $sub_raw ) . "\n" . implode( "\n", $below );
	}

	private static function str( mixed $v, string $default = '' ): string {
		return is_scalar( $v ) ? (string) $v : $default;
	}

	/**
	 * True when a subsite `zl_ai` array already holds at least one non-empty API key of its own.
	 *
	 * @param array<string,mixed> $ai
	 */
	private static function hasOwnAiKeys( array $ai ): bool {
		if ( ! is_array( $ai['keys'] ?? null ) ) {
			return false;
		}
		foreach ( $ai['keys'] as $enc ) {
			if ( is_string( $enc ) && '' !== trim( $enc ) ) {
				return true;
			}
		}
		return false;
	}
}
