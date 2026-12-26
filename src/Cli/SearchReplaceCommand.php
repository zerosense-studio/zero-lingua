<?php
/**
 * `wp zero-lingua search-replace <old> <new>`: what `wp search-replace` cannot do for the
 * translations, their keys.
 *
 * A text's key is what it says (Translate\Hasher), so moving a site leaves the memory keyed on the old
 * address. This rewrites the translations and re-keys every row the change reached, with the identity
 * re-key's move and collision policy (Translate\HomeRekey); `manage_options`, asks before it writes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Cli;

use ZeroLingua\Core\Lock;
use ZeroLingua\Lang\Context;
use ZeroLingua\Multisite\Network;
use ZeroLingua\Store\PackLook;
use ZeroLingua\Store\ServingPack;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Hasher;
use ZeroLingua\Translate\HomeRekey;

/**
 * Follow a search-replace of the content in the translations.
 */
final class SearchReplaceCommand {

	/** @param \Closure(int):void $collect what a save does for one post (Core\Recollector::collectPost()) */
	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly StringMembership $membership,
		private readonly Hasher $hasher,
		private readonly Context $context,
		private readonly \Closure $collect
	) {}

	/** @param \Closure(int):void $collect what a save does for one post (Core\Recollector::collectPost()) */
	public static function register( TranslationMemory $tm, StringMembership $membership, Hasher $hasher, Context $context, \Closure $collect ): void {
		if ( ! defined( 'WP_CLI' ) || ! \WP_CLI ) {
			return;
		}
		\WP_CLI::add_command( 'zero-lingua search-replace', new self( $tm, $membership, $hasher, $context, $collect ) );
		self::follow();
	}

	/** WordPress' own writes the tables behind us: also from a main site without languages, for its network (Setup::refuseCli()). */
	public static function follow(): void {
		\WP_CLI::add_hook( 'after_invoke:search-replace', array( self::class, 'repack' ) );
	}

	/** Every compiled pack of this site, of each one on a network (`--network`), is out of date. */
	public static function repack(): void {
		$sites = is_multisite() ? Network::sites( 10000, $limited, active_only: false ) : array( 0 );
		foreach ( $sites as $site ) {
			if ( ServingPack::enabled() ) { // else the plugin never ran on this one
				PackLook::expire();
			}
		}
	}

	/**
	 * Follow a search-replace of the content in the translations: rewrite what still says <old>, and re-key every text the change reached.
	 *
	 * Run it after `wp search-replace`, with the same two strings. A text's key is what it
	 * says, so a URL in a text (a per-language image, a link's destination) is part of its
	 * key: without this, the translated pages lose every per-language image and link that
	 * carried the old address. The posts that own such a text are collected first, as a save
	 * does; a text a post still says (an address the replace could not see) stays where it is.
	 * A change of the site's own address is also followed without it, by the next re-collect
	 * pass.
	 *
	 * ## OPTIONS
	 *
	 * <old>
	 * : The text that was replaced, exactly as given to `wp search-replace` — the old address, for a move: https://staging.example.com
	 *
	 * <new>
	 * : What replaces it.
	 *
	 * [--dry-run]
	 * : Count what would change. Writes nothing.
	 *
	 * [--yes]
	 * : Do not ask before writing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp search-replace https://staging.example.com https://example.com
	 *     wp --user=1 zero-lingua search-replace https://staging.example.com https://example.com --dry-run
	 *     wp --user=1 zero-lingua search-replace https://staging.example.com https://example.com --yes
	 *
	 * @param string[]            $args  [old, new].
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function __invoke( array $args, array $assoc ): void {
		$refusal = Commands::capRefusal( 'manage_options', 'follow a search-replace in the translations' );
		if ( null !== $refusal ) {
			\WP_CLI::error( $refusal );
		}
		$old = (string) ( $args[0] ?? '' );
		$new = (string) ( $args[1] ?? '' );
		$why = self::refusal( $old, $new );
		if ( null !== $why ) {
			\WP_CLI::error( $why );
		}
		$rekey = new HomeRekey( $this->tm, $this->membership, $this->hasher, $this->collect );
		$plan  = (array) $this->context->atSource( static fn(): array => $rekey->plan( $old, $new ) );
		\WP_CLI::log( sprintf( '%d translation(s) still say "%s"; %d text(s) the replace already rewrote and %d text(s) that still say it move to their new key where their posts now say "%s" (the posts are collected first).', (int) $plan['translations'], $old, (int) $plan['reached'], (int) $plan['waiting'], $new ) );
		if ( ! empty( $assoc['dry-run'] ) ) {
			\WP_CLI::success( 'Dry run: nothing was written.' );
			return;
		}
		if ( 0 === (int) $plan['translations'] + (int) $plan['reached'] + (int) $plan['waiting'] ) {
			\WP_CLI::success( 'Nothing to follow: no translation says it, and no text carries either.' );
			return;
		}
		Commands::confirm( 'Rewrite and re-key them now?', $assoc );
		// UNDER THE PASS'S LOCK: the re-collect pass moves the same keys (HomeRekey::settle(),
		// IdentityRekey) and rewrites the same state rows; the two must not write at once.
		$done = false;
		if ( ! Lock::run( 'zl_recollect_', function () use ( &$done, $rekey, $old, $new ): void {
			$done = (bool) $this->context->atSource( static fn(): bool => $rekey->replace( $old, $new ) );
		}, 60 ) ) {
			\WP_CLI::error( 'Stopped: a re-collect pass is running and still had the lock after a minute. Nothing was written; run it again when it is done.' );
		}
		$c    = $rekey->counts;
		if ( ! $done ) {
			\WP_CLI::error( 'Stopped: the database schema is not current yet (another request is upgrading it). Nothing was counted against a row; run it again in a moment.' );
		}
		if ( $c['failed'] + $c['given_up'] > 0 ) {
			\WP_CLI::warning( sprintf( '%d text(s) could not be moved to their new key (another write got there first?); they stay where they were. Run it again — when "%s" is the site\'s address, the next re-collect pass also asks the content again and retries them.', $c['failed'] + $c['given_up'], $new ) );
		}
		if ( $c['unread'] > 0 ) {
			$named = array();
			foreach ( $rekey->unread as $post_id => $why ) {
				$named[] = sprintf( 'post %d: %s', $post_id, $why );
			}
			\WP_CLI::warning( sprintf( '%d post(s) could not be collected, and the texts they own stay where they are (%s).', $c['unread'], implode( '; ', $named ) ) );
		}
		if ( $c['watched'] > 0 ) {
			\WP_CLI::log( sprintf( '%d post(s) still say "%s": the next re-collect pass follows them once their content says "%s" (the probe reads them every six hours).', $c['watched'], $old, $new ) );
		}
		\WP_CLI::success( self::summary( $c ) );
	}

	/**
	 * THE LINE THAT SAYS WHAT THE RUN DID — pure, so a test holds it. The rows that stay are said
	 * apart: those a post or a site-wide text still asks for, and those nothing asks for under
	 * either key; the rows asked for under both keys, which lend their translations, are said too.
	 *
	 * @param array<string,int> $c HomeRekey::$counts
	 */
	public static function summary( array $c ): string {
		$c += array_fill_keys( array( 'translations', 'posts', 'keys', 'moved', 'merged', 'left', 'held', 'shared', 'copied', 'set_aside' ), 0 );
		return sprintf(
			'%d translation(s) rewritten; %d post(s) collected; %d text(s) moved to their new key, carrying %d translation(s) and merging %d into the one already there; %d asked for under both keys, lending %d translation(s) to the new one; %d left where a post or a site-wide text still asks for them and nothing says the new text yet; %d left that nothing asks for under either%s.',
			$c['translations'],
			$c['posts'],
			$c['keys'],
			$c['moved'],
			$c['merged'],
			$c['shared'],
			$c['copied'],
			$c['held'],
			$c['left'] - $c['held'],
			$c['set_aside'] > 0 ? sprintf( ', %d disagreeing translation(s) set aside (`wp zero-lingua set-aside list`)', $c['set_aside'] ) : ''
		);
	}

	/**
	 * Why these two strings are refused, or null — pure, so a test holds it. An empty <old>
	 * would match every text; the same string twice changes nothing.
	 */
	public static function refusal( string $old, string $new ): ?string {
		if ( '' === $old ) {
			return 'Give the text that was replaced (<old>) and what replaced it (<new>), as you gave them to `wp search-replace`.';
		}
		if ( $old === $new ) {
			return '<old> and <new> are the same: nothing would change.';
		}
		return null;
	}
}
