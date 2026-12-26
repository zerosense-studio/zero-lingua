<?php
/**
 * WPML coexistence + migration seam.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

final class WpmlCompat {

	private const PENDING = Persisted::MIGRATION_PENDING;

	public static function wpmlActive(): bool {
		if ( defined( 'ICL_SITEPRESS_VERSION' ) || class_exists( 'SitePress' ) ) {
			return true;
		}
		$plugin = 'sitepress-multilingual-cms/sitepress.php';
		if ( function_exists( 'is_plugin_active' ) ) {
			return is_plugin_active( $plugin );
		}
		if ( in_array( $plugin, (array) get_option( 'active_plugins', array() ), true ) ) {
			return true;
		}
		return is_multisite() && isset( ( (array) get_site_option( 'active_sitewide_plugins', array() ) )[ $plugin ] );
	}

	public static function migrationPending(): bool {
		return (bool) get_option( self::PENDING );
	}

	/** Keep the pending flag in sync with WPML's presence, and fire the migration seam the first time WPML is seen. */
	public static function refreshState(): void {
		if ( self::wpmlActive() ) {
			if ( ! self::migrationPending() ) {
				update_option( self::PENDING, 1 );

				/**
				 * Fires once when WPML is detected alongside Zerø Lingua. A public
				 * extension seam (migrating is the WPML import's job, not this hook's).
				 */
				Hooks::action( 'zero_lingua/wpml_detected' );
			}
		} elseif ( self::migrationPending() ) {
			delete_option( self::PENDING );
			// Awake again: a candidate the automatic role swap left for cron found nobody
			// listening while WPML routed the site, and WP-cron used its event up.
			\ZeroLingua\Detect\RoleSwap::rearm();
		}
	}

	public function register(): void {
		if ( ! wp_doing_ajax() ) {
			add_action( 'admin_init', array( self::class, 'refreshState' ) );
		}
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_filter( 'auto_update_plugin', array( self::class, 'holdUpdate' ), 10, 2 );
	}

	public function notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		if ( ! self::wpmlActive() ) {
			\ZeroLingua\Admin\Notice::forget( 'wpml' );
			return;
		}
		if ( \ZeroLingua\Admin\Notice::dismissed( 'wpml', '1' ) ) {
			return;
		}
		$page = current_user_can( 'manage_options' ) ? admin_url( 'admin.php?page=zl-wpml-import' ) : ''; // Wpml\Page's capability
		echo self::said( true, $page, \ZeroLingua\Admin\Notice::dismissUrl( 'wpml', '1' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in said()
	}

	/**
	 * What notice() says, '' for nothing: while WPML is active, that translation is paused, and
	 * the import's page.
	 *
	 * @param string $page    the import's page, '' where this user has none
	 * @param string $dismiss «Dismiss» (Admin\Notice::dismissUrl()), '' for none
	 */
	public static function said( bool $wpml, string $page, string $dismiss = '' ): string {
		if ( ! $wpml ) {
			return '';
		}
		$button = '' !== $page ? \ZeroLingua\Admin\Notice::button( $page, __( 'Import from WPML', 'zero-lingua' ) ) : '';
		return \ZeroLingua\Admin\Notice::html( 'notice-warning', esc_html__( 'Translation is paused while WPML is active.', 'zero-lingua' ), $button, $dismiss );
	}

	/**
	 * IS THE WPML IMPORTER BUILT ON THIS REQUEST (src/Wpml: its page, its WP-cron deletion)?
	 * While WPML is active, and while WPML left data to import, a run open or copies to delete
	 * (left()): an autoloaded row, so a site without WPML pays no query and loads none of it.
	 */
	public static function importer(): bool {
		$left = get_option( Persisted::WPML_LEFT );
		if ( self::wpmlActive() ) {
			if ( '1' !== $left ) {
				update_option( Persisted::WPML_LEFT, '1', true ); // seen: its data is left to import until a run is kept
			}
			return true;
		}
		return '1' === ( false === $left ? self::left() : $left );
	}

	/**
	 * Work out, and write, whether WPML left something for the importer: its translations
	 * table holds rows and no run of it was kept — or one is still open, or a kept run still
	 * has copies to delete. Asked once where the row is missing, then when a keep ends.
	 */
	public static function left(): string {
		global $wpdb;
		$table = $wpdb->prefix . 'icl_translations';
		$rows  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) && $wpdb->get_var( "SELECT 1 FROM {$table} LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- the table name is ours
		$left  = $rows && ( ! is_array( get_option( Persisted::WPML_IMPORT ) ) || '' !== self::openRun() || ! empty( get_option( Persisted::WPML_DELETE ) ) ) ? '1' : '0';
		update_option( Persisted::WPML_LEFT, $left, true );
		return $left;
	}

	/** IS A WPML IMPORT UNDER WAY — a step running, or a run that can still be undone? */
	public static function importOpen(): bool {
		$last = get_option( Persisted::WPML_IMPORT );
		if ( ! is_array( $last ) || ! empty( $last['kept'] ) ) {
			return false;
		}
		if ( ! empty( $last['running'] ) ) {
			return true;
		}
		static $asked = array();
		$run = (string) ( $last['run'] ?? '' );
		return '' !== $run && ( $asked[ $run ] ??= '' !== self::openRun() );
	}

	/** THE WPML IMPORT RUN THAT CAN STILL BE UNDONE — its undo log has entries —, or ''. */
	public static function openRun(): string {
		$last = get_option( Persisted::WPML_IMPORT );
		if ( ! is_array( $last ) || ! empty( $last['kept'] ) ) {
			return '';
		}
		$run = isset( $last['run'] ) && is_scalar( $last['run'] ) ? (string) $last['run'] : '';
		if ( '' === $run || array() !== ( new \ZeroLingua\Store\WriteLog() )->entries( $run, 1 ) ) {
			return $run;
		}
		if ( empty( $last['running'] ) ) {
			update_option( Persisted::WPML_IMPORT, $last + array( 'kept' => 1 ), false );
		}
		return '';
	}

	/**
	 * NO AUTOMATIC UPDATE OF ZERØ LINGUA UNDER A WPML IMPORT RUN THAT CAN STILL BE UNDONE: the update would
	 * replace the importer that has to undo or keep that same run, half done.
	 *
	 * @param mixed $update
	 * @param mixed $item   the update offer (`plugin` is its basename)
	 * @return mixed
	 */
	public static function holdUpdate( $update, $item ) {
		if ( ! is_object( $item ) || plugin_basename( ZERO_LINGUA_FILE ) !== ( $item->plugin ?? '' ) ) {
			return $update;
		}
		if ( ! is_multisite() ) {
			return '' === self::openRun() ? $update : false;
		}
		foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site ) {
			switch_to_blog( (int) $site );
			$open = '' !== self::openRun();
			restore_current_blog();
			if ( $open ) {
				return false;
			}
		}
		return $update;
	}

	/**
	 * What an import step wrote, forgotten by the object cache: the import writes behind WordPress' back,
	 * so those groups are flushed where the cache can flush one, and the whole cache only where it cannot
	 * (a shared Redis would lose every site's). Not the undo, which flushes everything (ImportUndo::undo()).
	 */
	public static function flushRows(): void {
		if ( ! function_exists( 'wp_cache_supports' ) || ! wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush();
			return;
		}
		foreach ( array( 'posts', 'post_meta', 'terms', 'term_meta', 'options', 'counts', 'comment', 'orders', 'orders_data', 'order-items', 'order_item_meta' ) as $group ) {
			wp_cache_flush_group( $group );
		}
	}
}
