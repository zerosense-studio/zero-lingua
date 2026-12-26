<?php
/**
 * Who put a source string in the memory (L27003, L27041).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

final class Producer {

	/** Post content: blocks, titles, the post's SEO meta, a manual panel save. */
	public const POST = 1;

	/** `zero_lingua_text()` — a string that lives in PHP. The only one the code sweep retires. */
	public const CODE = 2;

	/** Navigation menu item labels. */
	public const MENU = 4;

	/** Taxonomy term names. */
	public const TERM = 8;

	/** Site identity (name, tagline) — collector and panel editor alike. */
	public const SITE = 16;

	/** JSON loop field strings. */
	public const LOOP = 32;

	/** Dynamic custom fields (ACF / Meta Box / native), post- or site-scoped. */
	public const FIELD = 64;

	/**
	 * An import — our own export format, or a WPML migration. Deliberately its own bit rather than a guess at the
	 * original producer: an imported row's real origin is unknowable, so no producer's sweep takes it (L27003).
	 */
	public const IMPORT = 128;

	/**
	 * An SEO plugin's site-wide template for archives, home and 404 (Seo\GlobalTemplates,
	 * served by Seo\SiteTemplates): labelled in the panel and kept out of the code sweep.
	 */
	public const SEO = 256;

	/**
	 * A WS Form definition's displayable strings, registered through WS Form's translation
	 * API (minus our cuts, WsFormTranslator::collects). Site-global, like MENU.
	 */
	public const FORM = 512;

	/**
	 * An attachment's alt text (`_wp_attachment_image_alt`). Site-global: one image, many
	 * pages. Lives in the Strings door, not the bar, which addresses text nodes only.
	 */
	public const MEDIA = 1024;

	/**
	 * A consent banner's typed strings (SureCookie, Frontend\CookieBanner). Site-global; only
	 * what an admin typed (the defaults come translated through gettext).
	 */
	public const COOKIE = 2048;

	/**
	 * A Bricks document's strings (node tree, header/footer metas, components). Its own bit:
	 * nothing in `post_content` produced them. Post-scoped from a post's tree, global from
	 * `bricks_components`.
	 */
	public const BRICKS = 4096;

	/**
	 * A WooCommerce global attribute's label («Colour»), from Woo's attribute table.
	 * Site-global; its values are TERM rows and custom attributes POST rows.
	 */
	public const WOO = 8192;

	/**
	 * A string the HTML seam observed on a finished page (rung 5): the one producer read from the page, not
	 * storage. Ownership is decided per render (HtmlSeam::atOwnAddress()), not by this bit.
	 */
	public const OBSERVED = 16384;

	/**
	 * A text a merchant typed into a WooCommerce SETTINGS screen and a buyer reads: an
	 * email's subject, heading or additional content, a payment gateway's title,
	 * description or instructions, a shipping method's title (Woo\SettingsText).
	 * Stored in an option, printed on every order: site-global by nature, and not WOO,
	 * which names attribute labels and only them.
	 */
	public const OPTION = 32768;

	/**
	 * A gettext text the site corrected in some language, its default included
	 * (Translate\TextCorrections, Frontend\TextGate). The correction lives under the row's
	 * `gt:` context, never `''`. Its own bit keeps a shared msgid («Read more») out of the code sweep.
	 */
	public const GETTEXT = 65536;

	/**
	 * A code string registered under a group (`zero_lingua_text( $text, $group )`, the WPML
	 * `icl_register_string()` niche). Translations live under `grp:` and may exist in the
	 * default language. A declaration, never retired: this bit keeps it out of the code sweep.
	 */
	public const REGISTERED = 131072;

	/**
	 * WHAT A VISITOR WROTE — the body of a review or a comment, read off the finished page by the HTML seam inside
	 * the markup that says so (Seam\Segmenter: schema.org microdata, the comment lists, the review widgets).
	 */
	public const VISITOR = 262144;

	/** An Elementor document's strings (`_elementor_data` on posts and `elementor_library`). */
	public const ELEMENTOR = 524288;

	/** A text a script writes on the page, chosen in the bar (Live\LiveTexts). */
	public const SCRIPT = 1048576;

	/**
	 * The producers whose containers say all they hold (a post's membership, Admin\Hub::claimedElsewhere(), every
	 * term): an untranslated global of these bits alone that none has claimed for 30 days goes (L27041). Any other keeps it.
	 */
	public const RECLAIMABLE = self::POST | self::TERM | self::MENU | self::SITE | self::LOOP;

	/** Producers that represent a real site-wide place outside posts (used with `is_global = 1` for shared-place counts). */
	public const SITE_WIDE = self::CODE | self::MENU | self::TERM | self::SITE | self::LOOP | self::SEO | self::FORM | self::MEDIA | self::COOKIE | self::BRICKS | self::WOO | self::OPTION | self::GETTEXT | self::REGISTERED | self::SCRIPT;

	/**
	 * Every bit, for the drift gate — which asserts that each `upsertSource()` call site in `src/` names one of
	 * these, so a new producer cannot join the table anonymously and re-open the hole this class exists to close.
	 *
	 * @return array<string,int>
	 */
	public static function all(): array {
		return array(
			'POST'       => self::POST,
			'CODE'       => self::CODE,
			'MENU'       => self::MENU,
			'TERM'       => self::TERM,
			'SITE'       => self::SITE,
			'LOOP'       => self::LOOP,
			'FIELD'      => self::FIELD,
			'IMPORT'     => self::IMPORT,
			'SEO'        => self::SEO,
			'FORM'       => self::FORM,
			'MEDIA'      => self::MEDIA,
			'COOKIE'     => self::COOKIE,
			'BRICKS'     => self::BRICKS,
			'WOO'        => self::WOO,
			'OBSERVED'   => self::OBSERVED,
			'OPTION'     => self::OPTION,
			'GETTEXT'    => self::GETTEXT,
			'REGISTERED' => self::REGISTERED,
			'VISITOR'    => self::VISITOR,
			'ELEMENTOR'  => self::ELEMENTOR,
			'SCRIPT'     => self::SCRIPT,
		);
	}
}
