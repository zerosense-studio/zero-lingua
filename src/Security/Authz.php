<?php
/**
 * The translation permission tiers: the single law of who may touch a string, asked by REST, the panel, the
 * metabox and the tests alike (L26343).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Security;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Frontend\OverlayRequest;
use ZeroLingua\ReviewerInvite\ReviewerInvite;
use ZeroLingua\Store\TranslationMemory;

final class Authz {

	/** Opens the bar and the panel without `edit_posts`, on the types reviewerTypes() names (DECISIONS «Permisos propios»). */
	public const TRANSLATE = 'zero_lingua_translate';
	/** Spends the AI budget; anyone with `edit_posts` keeps doing it without this. */
	public const TRANSLATE_AI = 'zero_lingua_translate_ai';
	public const ROLE = 'zero_lingua_reviewer';

	/** The coarse door every translation surface asks: bar, panel, REST, MCP. */
	public static function translator(): bool {
		return current_user_can( 'edit_posts' ) || current_user_can( self::TRANSLATE );
	}

	/** The site-wide tier: menus, terms, strings, resync, cleanup. Never a reviewer alone (DECISIONS L26545). */
	public static function siteWide(): bool {
		return current_user_can( 'edit_posts' );
	}

	/** May the current user generate with AI? The license is asked apart (License::unlocked()). */
	public static function canAi(): bool {
		return current_user_can( 'edit_posts' ) || current_user_can( self::TRANSLATE_AI );
	}

	/** Coarse approval door (OAuth consent, Abilities): can this user publish at least one content type or review assigned types? */
	public static function canApprove(): bool {
		return self::hasApproveCap( static fn( string $cap ): bool => current_user_can( $cap ) );
	}

	/** Same coarse approval check for a specific user ID (OAuth token exchange / refresh). */
	public static function userCanApprove( int $user_id ): bool {
		if ( $user_id <= 0 || ( function_exists( 'get_userdata' ) && ! ( get_userdata( $user_id ) instanceof \WP_User ) ) ) {
			return false;
		}
		if ( ! function_exists( 'user_can' ) ) {
			return self::canApprove();
		}
		return self::hasApproveCap( static fn( string $cap ): bool => user_can( $user_id, $cap ) );
	}

	/** @param callable(string):bool $has */
	private static function hasApproveCap( callable $has ): bool {
		if ( $has( 'manage_options' ) || $has( 'publish_posts' ) || $has( 'publish_pages' ) ) {
			return true;
		}
		if ( $has( self::TRANSLATE ) && array() !== self::reviewerTypes() ) {
			return true;
		}
		if ( function_exists( 'get_post_types' ) ) {
			foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $obj ) {
				if ( is_object( $obj ) && ! empty( $obj->cap->publish_posts ) && $has( (string) $obj->cap->publish_posts ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** `edit_post` for translation work: the post's own editors, or a reviewer on one of its types. */
	public static function canEditPost( int $post_id ): bool {
		return current_user_can( 'edit_post', $post_id ) || self::reviews( $post_id );
	}

	/**
	 * May the current user write/approve/lock a scoped slot (`post:`, `bricks:`, `elementor:`, `menu:`)? The table takes
	 * `POST:7` or `pöst:7` for `post:7` (its collation), so before a colon only a name it can never read as one of these
	 * passes: plain, with a letter of another alphabet, or with letters none of them has in that order (`título`).
	 */
	public static function canEditSlot( string $slot ): bool {
		$slot = trim( $slot );
		if ( 1 === preg_match( '/^(?:post:([1-9]\d*)(?::(?:[1-9]\d*|title|excerpt|field))?|(?:bricks|elementor):([1-9]\d*):.+)$/', $slot, $m ) ) {
			return self::canEditPost( (int) ( '' !== $m[1] ? $m[1] : $m[2] ) );
		}
		if ( 1 === preg_match( '/^menu:[1-9]\d*$/', $slot ) ) {
			return self::siteWide();
		}
		$name = preg_split( '/[:\x{FE13}\x{FE55}\x{FF1A}]/u', strtolower( $slot ), 2 );
		if ( ! is_array( $name ) || 1 === count( $name ) ) {
			return is_array( $name );
		}
		$plain = (string) preg_replace( '/[^ -~]/', '', $name[0] );
		if ( $plain === $name[0] ) {
			return ! in_array( $plain, array( 'post', 'bricks', 'elementor', 'menu' ), true );
		}
		// Of another alphabet, but for the forms MySQL and MariaDB skip as if they were not there (measured, 23-12).
		return 1 === preg_match( '/(?=[\p{Lu}\p{Ll}\p{Lo}])[^\p{Latin}\p{Common}\p{Inherited}\x{FB50}-\x{FEFF}]/u', $name[0] )
			|| 0 === preg_match( '/^(?:p?o?s?t?|b?r?i?c?k?s?|e?l?e?m?e?n?t?o?r?|m?e?n?u?)$/', $plain );
	}

	/** A reviewer (TRANSLATE) on a post it may read, with no password, of a type the owner ticked: its translations, never its source. */
	private static function reviews( int $post_id ): bool {
		$type     = $post_id > 0 && current_user_can( self::TRANSLATE ) ? get_post_type( $post_id ) : false;
		$password = $type ? get_post_field( 'post_password', $post_id ) : '';
		if ( ! $type || ! self::canReadPost( $post_id ) || ( is_scalar( $password ) && '' !== (string) $password ) ) {
			return false;
		}
		return in_array( $type, self::reviewerTypes(), true );
	}

	/** May this user see the post at all — its title, its counts? Core's `read_post`: someone else's draft or private post is no. */
	public static function canReadPost( int $post_id ): bool {
		return $post_id > 0 && current_user_can( 'read_post', $post_id );
	}

	/** May this user list this scope? A reviewer alone: «All content» and its own types, nothing of the site's (DECISIONS «La consola del revisor»). */
	public static function listsScope( string $type ): bool {
		return self::siteWide() || \ZeroLingua\Selector\Selector::ALL === $type || in_array( $type, self::reviewerTypes(), true );
	}

	/**
	 * A post list's WP_Query arguments for this user: as given, or a reviewer's types alone, none with a password.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>
	 */
	public static function listQuery( array $args ): array {
		if ( self::siteWide() ) {
			return $args;
		}
		$types = array_values( array_intersect( (array) $args['post_type'], self::reviewerTypes() ) );
		return array( 'post_type' => $types, 'has_password' => false ) + ( array() === $types ? array( 'post__in' => array( 0 ) ) : array() ) + $args;
	}

	/** @return string[] the owner's ticks in the drawer, then the developer's filter. */
	public static function reviewerTypes(): array {
		$raw = Hooks::filter( 'zero_lingua/reviewer_post_types', SiteOptions::reviewerTypes() );
		return array_values( array_filter( is_array( $raw ) ? $raw : array(), 'is_string' ) );
	}

	/** Invited reviewers, and a builder's overlay, use the translation bar without the WordPress toolbar. */
	public static function barEnabled(): bool {
		return ( function_exists( 'is_admin_bar_showing' ) && is_admin_bar_showing() )
			|| OverlayRequest::isOverlay()
			|| ( class_exists( ReviewerInvite::class, false ) && ReviewerInvite::isMagicReviewer( get_current_user_id() ) );
	}

	/** Paint the bar on this view? A pure reviewer gets it only on a post it may review (Marco, 09-11). */
	public static function barHere(): bool {
		return self::siteWide() || ( self::translator() && is_singular() && self::canEditPost( (int) get_queried_object_id() ) );
	}

	public function __construct( private readonly TranslationMemory $tm ) {}

	/**
	 * May the current user work on (translate/read) this hash? Site-global: siteWide().
	 * Post-owned: edit access to one owning post (no oracle on private content). Tombstone:
	 * editor tier. Approval stays on canApproveHash().
	 */
	public function canTranslateHash( string $hash ): bool {
		// Provenance FIRST, exactly as canApproveHash() does it: a site-global string
		// acquires an owner whenever any author drafts a post reusing its text, and
		// that must not take the string away from translators who cannot edit that
		// post. Keep the two predicates structurally parallel so they do not drift.
		if ( $this->tm->ownership()->isGlobal( $hash ) ) {
			return self::siteWide();
		}
		$owners = $this->tm->ownership()->owningPostIds( $hash );
		if ( empty( $owners ) ) {
			return $this->canApproveOwnerless();
		}
		foreach ( $owners as $pid ) {
			if ( self::canEditPost( (int) $pid ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * canApproveHash() for a whole list about to be asked row by row: every hash's
	 * source row and owners in two reads, and every owner's post in one.
	 *
	 * @param string[] $hashes
	 */
	public function primeApproval( array $hashes ): void {
		$this->tm->ownership()->primeOwnership( $hashes );
		$owners = array();
		foreach ( $hashes as $hash ) {
			foreach ( $this->tm->ownership()->owningPostIds( (string) $hash ) as $pid ) {
				$owners[ (int) $pid ] = true;
			}
		}
		if ( array() !== $owners && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_keys( $owners ), false, false );
		}
	}

	/** May the current user approve this hash? */
	public function canApproveHash( string $hash ): bool {
		if ( $this->tm->ownership()->isGlobal( $hash ) ) {
			return $this->canApproveOwnerless();
		}
		$owners = $this->tm->ownership()->owningPostIds( $hash );
		if ( empty( $owners ) ) {
			return $this->canApproveOwnerless();
		}
		foreach ( $owners as $pid ) {
			if ( ! $this->canPublishPost( (int) $pid ) ) {
				return $this->canApproveOwnerless();
			}
		}
		return true;
	}

	/**
	 * Editor tier for site-global, cross-author or tombstoned hashes: cross-author publish
	 * capability, or admin. The panel, metabox and settings ask this same instance, so the
	 * client never shows an approve action the server refuses.
	 */
	public function canApproveOwnerless(): bool {
		return current_user_can( 'manage_options' )
			|| ( current_user_can( 'edit_others_posts' ) && ( current_user_can( 'publish_posts' ) || current_user_can( 'publish_pages' ) ) );
	}

	/** A post's translated slug is its public address: its own editors with publish rights, never a reviewer (L26722). */
	public function canSlugPost( int $post_id ): bool {
		return current_user_can( 'edit_post', $post_id ) && $this->canPublishPost( $post_id );
	}

	/** Whether the caller may publish (approve translations for) this specific post. */
	public function canPublishPost( int $post_id ): bool {
		$type = get_post_type( $post_id );
		$obj  = $type ? get_post_type_object( $type ) : null;
		return ( $obj
			&& current_user_can( 'edit_post', $post_id )
			&& current_user_can( $obj->cap->publish_posts ) ) || self::reviews( $post_id );
	}
}
