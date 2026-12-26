<?php
/**
 * The undo of a run: everything it changed put back, newest first, from the write log. A piece of Import
 * (L26303): stateless; undo() is its door.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\IdAliases;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Store\WriteLog;
use ZeroLingua\Translate\TextCorrections;

final class ImportUndo {

	// ------------------------------------------------------------------ undo ==

	/**
	 * Put back everything a run changed, newest first, and forget the run.
	 *
	 * @param callable(int):void|null $rebuild_post RoutesCollector::onSave() for one post
	 * @param callable(int):void|null $rebuild_term TermRoutesCollector::onEditTerm() for one term
	 * @param Registry|null           $registry     the one the rebuilds read, told when the languages go back
	 * @return array<string,int> target => undone
	 */
	public static function undo( string $run, WriteLog $log, TranslationMemory $tm, IdAliases $aliases, ?callable $rebuild_post = null, ?callable $rebuild_term = null, ?TextCorrections $texts = null, ?Registry $registry = null ): array {
		global $wpdb;
		$done    = array();
		$rebuild       = array(
			'postmeta' => array(),
			'termmeta' => array(),
		);
		$rebuild_kinds = array();
		// THE PLUGINS COME BACK LAST, AND ON THEIR ROW (0.9.1): undone first, WPML's files loaded
		// mid-process, long after `plugins_loaded` (a fatal on dev.paellasencasa.com; on the lab
		// it synced every copy from its original). So `active_plugins` is written back last, as
		// stored, or with WPML's put back on the list as it is when a person changed it since the
		// close (pluginsBack()): WPML boots on the next request.
		$last  = array();
		$below = 0;
		// The languages the undo's registry entry takes away, for the routes the rebuilds below
		// may write in them again: this process's Registry may have read the languages at boot,
		// and goes on naming them (measured on the lab after a close: 880 routes left behind).
		$languages_gone = array();
		// What the close's recount left on the terms of the copies (its `term_recount` entry), read
		// before its `term_counts` entry, which is older; and the plugin lists its deactivation left.
		$recounted    = null;
		$plugins_left = null;
		do {
			$entries = $log->entries( $run, 200, $below );
			foreach ( $entries as $entry ) {
				$below  = $entry['id'];
				$before = $entry['before'];
				if ( 'active_plugins' === $entry['target'] || 'plugins' === $entry['target'] ) {
					$last[] = $entry;
					continue;
				}
				if ( 'plugins_left' === $entry['target'] ) {
					// The close's newest entry: the lists as its deactivation left them, for the
					// active_plugins entry below — undone with it, last.
					$plugins_left = is_array( $entry['after'] ) ? $entry['after'] : null;
					$last[]       = $entry;
					continue;
				}
				switch ( $entry['target'] ) {
					case 'registry':
						// A language the run added leaves with its routes: nothing rebuilds a
						// language that is no longer enabled, so its rows would answer forever.
						// Again after the rebuilds below, for the same reason.
						$languages_gone = array_values( array_diff( array_column( (array) get_option( \ZeroLingua\Core\Persisted::LANGUAGES, array() ), 'code' ), array_column( (array) $before, 'code' ) ) );
						self::dropRoutes( $languages_gone );
						if ( null === $before ) {
							delete_option( \ZeroLingua\Core\Persisted::LANGUAGES );
							null !== $registry && $registry->forget();
							\ZeroLingua\Core\Hooks::action( 'zero_lingua/languages_changed', '', false );
						} else {
							$rows = array();
							foreach ( is_array( $before ) ? $before : array() as $row ) {
								if ( is_array( $row ) ) {
									/** @var array<string,mixed> $row */
									$rows[] = $row;
								}
							}
							( $registry ?? new Registry() )->save( $rows );
						}
						break;
					case 'translation':
						[ $hash, $lang, $slot ] = array_pad( explode( '|', $entry['ref'], 3 ), 3, null );
						$slot                   = '' === $slot ? null : $slot;
						// WHAT SOMEBODY CHANGED SINCE IS THEIRS: a row that no longer holds what the
						// run wrote — corrected, approved, locked, deleted in the days the run stayed
						// undoable — stays as they left it, as a term or a plugin does (audit 03-10).
						$now   = $tm->rows()->rowForUndo( $hash, $lang, $slot );
						$after = is_array( $entry['after'] ) ? $entry['after'] : null;
						if ( null !== $after && ( null === $now || (string) $now['text'] !== (string) ( $after['text'] ?? '' ) || (string) $now['review'] !== (string) ( $after['review'] ?? '' ) || ! empty( $now['locked'] ) !== ! empty( $after['locked'] ) ) ) {
							$done['translations_changed_since'] = ( $done['translations_changed_since'] ?? 0 ) + 1;
							continue 2;
						}
						if ( null === $before ) {
							$tm->writer()->deleteTranslation( $hash, $lang, $slot );
						} elseif ( is_array( $before ) ) {
							$ai_model = is_string( $before['ai_model'] ?? null ) ? $before['ai_model'] : null;
							if ( $tm->writer()->setTranslation( $hash, $lang, self::str( $before['text'] ?? '' ), self::str( $before['origin'] ?? '' ), self::str( $before['review'] ?? '' ), $ai_model, $slot, TranslationMemory::WRITE_IF_SAME, $now ) ) {
								$tm->writer()->setTranslationLocked( $hash, $lang, ! empty( $before['locked'] ), $slot );
							}
						}
						break;
					case 'gettext':
						$a = is_array( $entry['after'] ) ? $entry['after'] : array();
						if ( null === $texts ) {
							// Stop before this entry, so what is left of the run can still be undone.
							throw new \RuntimeException( 'The undo was not handed the text corrections; the run is undone down to its strings step and can be finished.' );
						}
						$g_domain = self::str( $a['domain'] ?? '' );
						$g_ctx    = self::str( $a['context'] ?? '' );
						$g_msgid  = self::str( $a['msgid'] ?? '' );
						$g_lang   = self::str( $a['lang'] ?? '' );
						// A correction from before that is refused now (TextCorrections, 0.12.3): the imported one
						// goes, the original serves (as the old one would now), and the summary says so.
						if ( is_array( $before ) && null === $texts->setGettext( $g_domain, $g_ctx, $g_msgid, $g_lang, explode( "\0", self::str( $before['text'] ?? '' ) ), self::str( $before['review'] ?? '' ), self::str( $before['origin'] ?? '' ) ) ) {
							break;
						}
						$texts->deleteGettext( $g_domain, $g_ctx, $g_msgid, $g_lang );
						$done['texts_not_restored'] = ( $done['texts_not_restored'] ?? 0 ) + ( null === $before ? 0 : 1 );
						break;
					case 'group':
						$a = is_array( $entry['after'] ) ? $entry['after'] : array();
						if ( null === $texts ) {
							// Stop before this entry, so what is left of the run can still be undone.
							throw new \RuntimeException( 'The undo was not handed the text corrections; the run is undone down to its strings step and can be finished.' );
						}
						$gr_group  = self::str( $a['group'] ?? '' );
						$gr_source = self::str( $a['source'] ?? '' );
						$gr_lang   = self::str( $a['lang'] ?? '' );
						if ( is_array( $before ) && null === $texts->setGroup( $gr_group, $gr_source, $gr_lang, self::str( $before['text'] ?? '' ), self::str( $before['review'] ?? '' ), self::str( $before['origin'] ?? '' ) ) ) {
							break;
						}
						$texts->deleteGroup( $gr_group, $gr_source, $gr_lang );
						$done['texts_not_restored'] = ( $done['texts_not_restored'] ?? 0 ) + ( null === $before ? 0 : 1 );
						break;
					case 'bricksmeta':
					case 'elementormeta':
					case 'mbmeta':
						// A builder tree or a Meta Box meta, as it was (slashed on write), never over a later save (W-02).
						[ $zl_id, $zl_key ] = explode( '|', $entry['ref'], 2 );
						if ( ! self::untouched( get_post_meta( (int) $zl_id, $zl_key, true ), $entry['after'] ) ) {
							$done['content_changed_since'] = ( $done['content_changed_since'] ?? 0 ) + 1;
							continue 2;
						}
						null === $before && 'mbmeta' !== $entry['target'] ? delete_post_meta( (int) $zl_id, $zl_key ) : update_post_meta( (int) $zl_id, $zl_key, is_array( $before ) || is_string( $before ) ? wp_slash( $before ) : $before );
						break;
					case 'post_content':
					case 'post_title':
						if ( ! self::untouched( $wpdb->get_var( $wpdb->prepare( "SELECT {$entry['target']} FROM {$wpdb->posts} WHERE ID = %d", (int) $entry['ref'] ) ), $entry['after'] ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one of two column names
							$done['content_changed_since'] = ( $done['content_changed_since'] ?? 0 ) + 1;
							continue 2;
						}
						$wpdb->update( $wpdb->posts, array( $entry['target'] => self::str( $before ) ), array( 'ID' => (int) $entry['ref'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						clean_post_cache( (int) $entry['ref'] );
						break;
					case 'option':
						// A widget list or another plugin's option a person saved since stays theirs (W-02).
						$zl_site = \ZeroLingua\Core\Persisted::SITE_OPTIONS === $entry['ref'];
						if ( $zl_site ? ! self::undoSiteOptions( $entry ) : ! self::untouched( get_option( $entry['ref'], null ), $entry['after'] ) ) {
							$done['options_changed_since'] = ( $done['options_changed_since'] ?? 0 ) + 1;
							continue 2;
						}
						if ( ! $zl_site ) { // null: the option did not exist before the import (the switcher's parameters on a site that had none)
							null === $before ? delete_option( $entry['ref'] ) : update_option( $entry['ref'], $before );
						}
						break;
					case 'url_bases':
						null === $before ? delete_option( $entry['ref'] ) : update_option( $entry['ref'], $before );
						$rebuild_kinds = array_merge( $rebuild_kinds, array_keys( (array) $entry['after'] ) );
						break;
					case 'set_aside':
						delete_option( $entry['ref'] );
						break;
					case 'alias':
						[ $code, $copy ] = explode( ':', $entry['ref'], 2 );
						$aliases->forget( $code, (int) $copy );
						break;
					case 'postmeta':
					case 'termmeta':
						self::undoMeta( $entry );
						if ( 'slugs' === $entry['step'] ) {
							$rebuild[ $entry['target'] ][ (int) explode( '|', $entry['ref'], 2 )[0] ] = true;
						}
						break;
					case 'itemmeta':
						$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}woocommerce_order_itemmeta SET meta_value = %s WHERE meta_id = %d", is_array( $before ) ? self::str( $before['value'] ?? '' ) : '', (int) $entry['ref'] ) );
						break;
					case 'lookup':
						$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wc_order_product_lookup SET product_id = %d, variation_id = %d WHERE order_item_id = %d", is_array( $before ) ? self::num( $before['product_id'] ?? 0 ) : 0, is_array( $before ) ? self::num( $before['variation_id'] ?? 0 ) : 0, (int) $entry['ref'] ) );
						break;
					case 'ordermeta':
						$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wc_orders_meta SET meta_value = %s WHERE id = %d", is_array( $before ) ? self::str( $before['value'] ?? '' ) : '', (int) $entry['ref'] ) );
						break;
					case 'ordermeta_new':
						$zl_order = is_array( $entry['after'] ) ? self::num( $entry['after']['order_id'] ?? 0 ) : 0;
						$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wc_orders_meta WHERE id = %d AND order_id = %d AND meta_key = %s", (int) $entry['ref'], $zl_order, \ZeroLingua\Frontend\WooEmails::META ) ); // only the row the run inserted (W-06)
						break;
					case 'postmeta_new':
						$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_id = %d", (int) $entry['ref'] ) );
						break;
					case 'trash':
						if ( is_array( $before ) && isset( $before['row'] ) ) {
							// 0.9.1: the copy as it was stored, put back on its rows (Rows) — when
							// it is still in the trash: emptied from it since, it is gone; taken
							// out of it since, it is a person's (untrashRows()).
							$left = self::untrashRows( (int) $entry['ref'], $before );
							if ( '' !== $left ) {
								$done[ 'trash_' . $left ] = ( $done[ 'trash_' . $left ] ?? 0 ) + 1;
							}
							break;
						}
						// A run a 0.9.0 close logged knows only the status: WordPress' own untrash.
						$restore = is_array( $before ) ? self::str( $before['status'] ?? 'draft' ) : 'draft';
						$keep    = static fn(): string => $restore;
						add_filter( 'wp_untrash_post_status', $keep );
						wp_untrash_post( (int) $entry['ref'] );
						remove_filter( 'wp_untrash_post_status', $keep );
						break;
					case 'translation_file':
						// A file the close copied, while it is that file (a language pack may have replaced it).
						$file = WP_LANG_DIR . '/' . (string) $entry['ref'];
						if ( is_file( $file ) && md5_file( $file ) === $entry['after'] ) {
							wp_delete_file( $file );
						}
						break;
					case 'term_park':
						// A term copy back in its taxonomy, while it is still where the close set it apart.
						foreach ( is_array( $before ) ? $before : array() as $tt_id => $parked ) {
							if ( is_array( $parked ) && isset( $parked[1] ) ) {
								$wpdb->update( $wpdb->term_taxonomy, array( 'taxonomy' => self::str( $parked[1] ) ), array( 'term_taxonomy_id' => (int) $tt_id, 'taxonomy' => Import::TERM_PARK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
							}
						}
						break;
					case 'reviews':
						if ( is_array( $before ) ) {
							$rev_ids    = array();
							foreach ( is_array( $before['ids'] ?? null ) ? $before['ids'] : array() as $rid ) {
								$rev_ids[] = self::num( $rid );
							}
							$rev_counts = array();
							foreach ( is_array( $before['counts'] ?? null ) ? $before['counts'] : array() as $ck => $cv ) {
								$rev_counts[ (string) $ck ] = $cv;
							}
							ProductMerge::reviewsBack(
								(int) $entry['ref'],
								array(
									'ids'      => $rev_ids,
									'original' => self::num( $before['original'] ?? 0 ),
									'counts'   => $rev_counts,
								)
							);
						}
						break;
					case 'route_retired':
						// The path whole from `after` (W-07): the ref stops at 191 characters. An older run has only the ref.
						$zl_route = is_array( $entry['after'] ) ? array_values( $entry['after'] ) : explode( '|', $entry['ref'], 3 );
						( new \ZeroLingua\Store\Routes() )->unretire( self::str( $zl_route[0] ?? '' ), self::str( $zl_route[2] ?? '' ), self::num( $zl_route[1] ?? 0 ) );
						break;
					case 'term_move':
						if ( is_array( $before ) ) {
							$move_posts = array();
							foreach ( is_array( $before['posts'] ?? null ) ? $before['posts'] : array() as $mp_id => $mp_val ) {
								if ( is_array( $mp_val ) ) {
									$move_posts[ $mp_id ] = array( self::num( $mp_val[0] ?? 0 ), (bool) ( $mp_val[1] ?? false ) );
								}
							}
							ImportRows::termMoveBack(
								(int) $entry['ref'],
								array(
									'original' => self::num( $before['original'] ?? 0 ),
									'taxonomy' => self::str( $before['taxonomy'] ?? '' ),
									'posts'    => $move_posts,
								)
							);
						}
						break;
					case 'term_recount':
						// The close's newest term entry: what its recount left, for term_counts below.
						$recounted = is_array( $entry['after'] ) ? $entry['after'] : null;
						break;
					case 'term_counts':
						$moved = self::restoreTerms( is_array( $before ) ? $before : array(), $recounted );
						if ( $moved > 0 ) {
							$done['terms_changed_since'] = ( $done['terms_changed_since'] ?? 0 ) + $moved;
						}
						break;
					case 'option_row':
						ImportRows::putOptionRow( $entry['ref'], self::optionRowShape( $before ) );
						break;
					case 'wpml_strings':
						if ( is_array( $before ) ) {
							ImportRows::putStringRows(
								array(
									'strings'      => self::rowList( $before['strings'] ?? null ),
									'translations' => self::rowList( $before['translations'] ?? null ),
								)
							);
						}
						break;
				}
				$log->forgetEntry( $entry['id'] );
				$done[ $entry['target'] ] = ( $done[ $entry['target'] ] ?? 0 ) + 1;
			}
		} while ( array() !== $entries );
		// The WHOLE object cache, not flushRows()'s groups (Marco, 03-10): WPML comes back, caching under groups no list names.
		wp_cache_flush();
		if ( ( $done['trash'] ?? 0 ) > 0 ) {
			\ZeroLingua\Seo\Sitemap::purge(); // the copies are back: Sitemap::flush() on their save, as the close did
		}
		if ( array() !== $rebuild_kinds ) {
			ImportRows::rebuildKinds( array_values( array_unique( array_map( 'strval', $rebuild_kinds ) ) ), $rebuild_post, $rebuild_term );
		}
		foreach ( array_keys( $rebuild['termmeta'] ) as $term_id ) { // first: a permalink may carry the term's slug
			null !== $rebuild_term && $rebuild_term( $term_id );
			$rebuild['postmeta'] += array_flip( ImportRows::postsCarrying( (int) $term_id ) );
		}
		foreach ( array_keys( $rebuild['postmeta'] ) as $post_id ) {
			null !== $rebuild_post && $rebuild_post( $post_id );
		}
		self::dropRoutes( $languages_gone );
		foreach ( $last as $entry ) {
			if ( 'plugins_left' === $entry['target'] ) {
				// Read above; nothing to write back of its own.
			} elseif ( 'active_plugins' === $entry['target'] ) {
				if ( self::pluginsBack( $entry, $plugins_left ) ) {
					$done['plugins_changed_since'] = ( $done['plugins_changed_since'] ?? 0 ) + 1;
				}
			} else {
				// A 0.9.0 close wrote down only which plugins it deactivated: they go back on the
				// list, without loading them here either.
				$active        = (array) get_option( 'active_plugins', array() );
				$before_active = is_array( $entry['before'] ) && is_array( $entry['before']['active'] ?? null ) ? $entry['before']['active'] : array();
				update_option( 'active_plugins', array_values( array_unique( array_merge( $active, $before_active ) ) ) );
			}
			$log->forgetEntry( $entry['id'] );
			$done[ $entry['target'] ] = ( $done[ $entry['target'] ] ?? 0 ) + 1;
		}
		$log->forgetRun( $run );
		return $done;
	}

	/**
	 * WPML's plugins back where the close took them from (Rows::pluginsBack()): `active_plugins`
	 * as it was stored when nothing else moved since — its bytes, written on its row —, or the
	 * list as it is now with WPML's put back when a person switched a plugin on or off in
	 * between; and the network's list the same way, when the close took WPML off it. Nothing is
	 * loaded and no hook runs: WPML boots on the next request.
	 *
	 * @param array{id:int,step:string,target:string,ref:string,before:mixed,after:mixed} $entry
	 * @param array<string,mixed>|null                                                   $left the close's `plugins_left` entry: the lists as its deactivation left them
	 * @return bool whether a list had changed since the close
	 */
	private static function pluginsBack( array $entry, ?array $left = null ): bool {
		$before  = is_array( $entry['before'] ) ? $entry['before'] : null;
		$after   = is_array( $entry['after'] ) ? $entry['after'] : array();
		$gone    = array_values( array_map( 'strval', (array) ( $after['deactivated'] ?? array() ) ) );
		$was     = null === $before ? array() : maybe_unserialize( (string) Rows::bytes( $before['value'] ?? '' ) );
		$was     = is_array( $was ) ? $was : array();
		$now_row = ImportRows::optionRow( 'active_plugins' );
		$now     = null === $now_row ? array() : maybe_unserialize( (string) Rows::bytes( $now_row['value'] ) );
		$stayed  = null;
		if ( is_array( $left['value'] ?? null ) ) {
			$stayed = maybe_unserialize( (string) Rows::bytes( $left['value']['value'] ?? '' ) );
			$stayed = is_array( $stayed ) ? $stayed : null;
		}
		$plan = Rows::pluginsBack( $was, is_array( $now ) ? $now : array(), array_values( array_intersect( $gone, array_map( 'strval', $was ) ) ), $stayed );
		if ( $plan['same'] ) {
			ImportRows::putOptionRow( 'active_plugins', self::optionRowShape( $before ) );
		} else {
			ImportRows::putOptionRow( 'active_plugins', array( 'value' => serialize( $plan['list'] ), 'autoload' => (string) ( $now_row['autoload'] ?? ( $before['autoload'] ?? 'yes' ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- stored as update_option() stores a list
		}
		$changed = ! $plan['same'];
		if ( isset( $after['network'] ) && is_array( $after['network'] ) ) {
			$net_now = get_site_option( 'active_sitewide_plugins', array() );
			$net_now = is_array( $net_now ) ? $net_now : array();
			$net     = Rows::networkBack( $after['network'], $net_now, array_values( array_intersect( $gone, array_map( 'strval', array_keys( $after['network'] ) ) ) ), is_array( $left['network'] ?? null ) ? $left['network'] : null );
			if ( $net['list'] !== $net_now ) {
				update_site_option( 'active_sitewide_plugins', $net['list'] );
			}
			$changed = $changed || ! $net['same'];
		}
		return $changed;
	}

	/**
	 * The routes and term routes of these languages, deleted.
	 *
	 * @param list<string> $codes
	 */
	private static function dropRoutes( array $codes ): void {
		foreach ( $codes as $code ) {
			( new \ZeroLingua\Store\Routes() )->deleteForLang( (string) $code );
			( new \ZeroLingua\Store\TermRoutes() )->deleteForLang( (string) $code );
		}
	}

	/**
	 * A post put back on its rows as the close logged it (Rows::restorePlan()), with our own rows of it.
	 *
	 * @param array<mixed,mixed> $before
	 * @return string '' put back, `gone` or `changed_since`
	 */
	private static function untrashRows( int $id, array $before ): string {
		global $wpdb;
		$status = $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $id ) );
		if ( null === $status ) {
			return 'gone';
		}
		if ( 'trash' !== (string) $status ) {
			return 'changed_since';
		}
		$now = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d", $id ), ARRAY_A ) as $row ) {
			$now[ (int) $row['meta_id'] ] = array( (string) $row['meta_key'], null === $row['meta_value'] ? null : (string) $row['meta_value'] );
		}
		$row_map = array();
		foreach ( is_array( $before['row'] ?? null ) ? $before['row'] : array() as $col => $val ) {
			$row_map[ (string) $col ] = $val;
		}
		$comments_map = array();
		foreach ( is_array( $before['comments'] ?? null ) ? $before['comments'] : array() as $cid => $app ) {
			$comments_map[ $cid ] = self::str( $app );
		}
		$snapshot = array(
			'row'      => $row_map,
			'meta'     => self::metaRowsShape( $before['meta'] ?? array() ),
			'comments' => $comments_map,
		);
		$plan = Rows::restorePlan( $snapshot, $now );
		$wpdb->update( $wpdb->posts, $plan['row'], array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::applyMetaPlan( $wpdb->postmeta, 'post_id', $id, $plan );
		foreach ( $plan['comments'] as $comment_id => $approved ) {
			$wpdb->update( $wpdb->comments, array( 'comment_approved' => $approved ), array( 'comment_ID' => $comment_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		clean_post_cache( $id );
		if ( array() !== $plan['comments'] ) {
			clean_comment_cache( array_keys( $plan['comments'] ) );
		}
		if ( is_array( $before['ours'] ?? null ) ) {
			$routes = new \ZeroLingua\Store\Routes();
			$routes->deleteForPost( $id );
			foreach ( is_array( $before['ours']['routes'] ?? null ) ? $before['ours']['routes'] : array() as $r ) {
				if ( is_array( $r ) ) {
					$routes->upsert( $id, self::str( $r[0] ?? '' ), self::str( $r[1] ?? '' ), self::str( $r[2] ?? '' ) );
				}
			}
			$ours_strings = array();
			foreach ( is_array( $before['ours']['strings'] ?? null ) ? $before['ours']['strings'] : array() as $s ) {
				$ours_strings[] = self::str( $s );
			}
			( new \ZeroLingua\Store\StringMembership() )->replacePost( $id, $ours_strings );
		}
		return '';
	}

	/**
	 * Puts back the counts and meta of the terms the close recounted, but only what is still as the close LEFT it
	 * ($left): these terms are shared with the site.
	 *
	 * @param array<mixed,mixed>      $before
	 * @param array<mixed,mixed>|null $left
	 * @return int how many terms had moved since the close
	 */
	private static function restoreTerms( array $before, ?array $left ): int {
		global $wpdb;
		$moved     = array();
		$term_ids  = array();
		$left_meta = null !== $left && is_array( $left['meta'] ?? null ) ? $left['meta'] : array();
		foreach ( is_array( $before['meta'] ?? null ) ? $before['meta'] : array() as $term_id => $had ) {
			$now = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_key, meta_value FROM {$wpdb->termmeta} WHERE term_id = %d", (int) $term_id ), ARRAY_A ) as $row ) {
				$now[ (int) $row['meta_id'] ] = array( (string) $row['meta_key'], null === $row['meta_value'] ? null : (string) $row['meta_value'] );
			}
			$had_rows = self::metaRowsShape( $had );
			if ( null === $left ) {
				$plan = Rows::metaPlan( $had_rows, $now );
			} else {
				$plan = Rows::metaBack( $had_rows, self::metaRowsShape( $left_meta[ $term_id ] ?? array() ), $now );
				if ( $plan['changed'] ) {
					$moved[ (int) $term_id ] = true;
				}
			}
			self::applyMetaPlan( $wpdb->termmeta, 'term_id', (int) $term_id, $plan );
			$term_ids[] = (int) $term_id;
		}
		$counts      = is_array( $before['counts'] ?? null ) ? $before['counts'] : array();
		$left_counts = null !== $left && is_array( $left['counts'] ?? null ) ? $left['counts'] : array();
		$stored      = null === $left ? array() : ImportRows::termRows( array_map( 'intval', array_keys( $counts ) ) );
		$again       = array();
		foreach ( $counts as $tt_id => $count ) {
			$now = $stored[ (int) $tt_id ] ?? null;
			if ( null !== $left && null !== $now && $now['count'] !== self::num( $left_counts[ $tt_id ] ?? $now['count'] ) ) {
				$again[ $now['taxonomy'] ][] = (int) $tt_id; // moved since the close: counted again below
				$moved[ $now['term_id'] ]    = true;
				continue;
			}
			$wpdb->update( $wpdb->term_taxonomy, array( 'count' => self::num( $count ) ), array( 'term_taxonomy_id' => (int) $tt_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		foreach ( $again as $taxonomy => $tt_ids ) {
			if ( taxonomy_exists( (string) $taxonomy ) ) {
				wp_update_term_count_now( $tt_ids, (string) $taxonomy );
			}
		}
		if ( array() !== $term_ids ) {
			clean_term_cache( $term_ids, '', false );
		}
		return count( $moved );
	}

	/**
	 * Rows::metaPlan() on a meta table: deletes, writes back, and inserts with their own ids.
	 *
	 * @param array{delete:list<int>,update:array<int,array{0:string,1:string|null}>,insert:array<int,array{0:string,1:string|null}>} $plan
	 */
	private static function applyMetaPlan( string $table, string $owner, int $id, array $plan ): void {
		global $wpdb;
		foreach ( $plan['delete'] as $meta_id ) {
			$wpdb->delete( $table, array( 'meta_id' => $meta_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		foreach ( $plan['update'] as $meta_id => [ $key, $value ] ) {
			$wpdb->update( $table, array( 'meta_key' => $key, 'meta_value' => $value ), array( 'meta_id' => $meta_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		}
		foreach ( $plan['insert'] as $meta_id => [ $key, $value ] ) {
			$wpdb->insert( $table, array( 'meta_id' => $meta_id, $owner => $id, 'meta_key' => $key, 'meta_value' => $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		}
	}

	/** @param array{id:int,step:string,target:string,ref:string,before:mixed,after:mixed} $entry */
	private static function undoMeta( array $entry ): void {
		global $wpdb;
		if ( 'references' === $entry['step'] ) {
			$val = is_array( $entry['before'] ) ? self::str( $entry['before']['value'] ?? '' ) : '';
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d", $val, (int) $entry['ref'] ) );
			return;
		}
		[ $id, $key ] = explode( '|', $entry['ref'], 2 );
		$post         = 'postmeta' === $entry['target'];
		if ( null === $entry['before'] ) {
			$post ? delete_post_meta( (int) $id, $key ) : delete_term_meta( (int) $id, $key );
			return;
		}
		$post ? update_post_meta( (int) $id, $key, $entry['before'] ) : update_term_meta( (int) $id, $key, $entry['before'] );
	}

	/**
	 * Restore only the sub-key (`lang_meta` or `option_texts`) the import step touched,
	 * preserving any other `zl_site_options` switches changed before or since.
	 *
	 * @param array{id:int,step:string,target:string,ref:string,before:mixed,after:mixed} $entry
	 * @return bool false when the sub-key was changed since the import, and is left as it is (W-02)
	 */
	private static function undoSiteOptions( array $entry ): bool {
		$before = $entry['before'];
		$now    = 'memory' === $entry['step'] ? \ZeroLingua\Core\SiteOptions::langMeta() : ( 'options' === $entry['step'] ? \ZeroLingua\Core\SiteOptions::optionTexts() : ( 'presence' === $entry['step'] ? \ZeroLingua\Core\SiteOptions::originalOnly() : null ) );
		if ( 'presence' === $entry['step'] && is_array( $now ) && is_array( $entry['after'] ) ) { // a set: the save puts it in the site's order
			sort( $now );
			sort( $entry['after'] );
		}
		if ( null !== $now && ! self::untouched( $now, $entry['after'] ) ) {
			return false;
		}
		if ( 'memory' === $entry['step'] ) {
			$had = is_array( $before ) && is_array( $before['lang_meta'] ?? null )
				? array_values( array_map( 'strval', array_filter( $before['lang_meta'], 'is_scalar' ) ) )
				: array();
			\ZeroLingua\Core\SiteOptions::saveLangMeta( $had );
		} elseif ( 'options' === $entry['step'] ) {
			$had = is_array( $before ) && is_array( $before['option_texts'] ?? null ) ? $before['option_texts'] : array();
			\ZeroLingua\Core\SiteOptions::saveOptionTexts( $had );
		} elseif ( 'presence' === $entry['step'] ) {
			\ZeroLingua\Core\SiteOptions::restoreOriginalOnly( is_array( $before ) && is_array( $before['original_only'] ?? null ) ? $before['original_only'] : array() );
		} else {
			null === $before ? delete_option( $entry['ref'] ) : update_option( $entry['ref'], $before );
			return true;
		}
		if ( null === $before && array() === get_option( \ZeroLingua\Core\Persisted::SITE_OPTIONS, array() ) ) {
			delete_option( \ZeroLingua\Core\Persisted::SITE_OPTIONS );
		}
		return true;
	}

	/** Does a stored value still read as the run's `after`? Both as the log keeps them: JSON (W-02). */
	private static function untouched( mixed $now, mixed $after ): bool {
		return wp_json_encode( $now ) === wp_json_encode( $after );
	}

	private static function str( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function num( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/** @return array{value:mixed,autoload:string}|null */
	private static function optionRowShape( mixed $row ): ?array {
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'value'    => $row['value'] ?? null,
			'autoload' => self::str( $row['autoload'] ?? 'yes' ),
		);
	}

	/** @return list<array{0:int,1:string,2:mixed}> */
	private static function metaRowsShape( mixed $rows ): array {
		$out = array();
		if ( ! is_array( $rows ) ) {
			return $out;
		}
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$out[] = array( self::num( $row[0] ?? 0 ), self::str( $row[1] ?? '' ), $row[2] ?? null );
			}
		}
		return $out;
	}

	/** @return list<array<string,mixed>> */
	private static function rowList( mixed $rows ): array {
		$out = array();
		if ( ! is_array( $rows ) ) {
			return $out;
		}
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$map = array();
				foreach ( $row as $k => $v ) {
					$map[ (string) $k ] = $v;
				}
				$out[] = $map;
			}
		}
		return $out;
	}
}
