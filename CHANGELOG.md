# Changelog

All notable changes to **Zerø Lingua**. Format roughly follows
[Keep a Changelog](https://keepachangelog.com/); versions follow SemVer.

<!-- New entries for the version in progress go at the END of its section, in
     the order they actually landed. Inserting at the top of a section is the
     one thing guaranteed to conflict the day two lanes write here at once,
     and it also loses the sequence a reader of the release wants. -->

## [Unreleased]

## [1.0.0-beta.4] — 2026-12-26

- «Next» on the translation bar now goes to the text right after the one you just saved, in page order, without skipping any.
- Opening a text from the «hidden» list puts the cursor in its field, so you can start typing.
- The question before going live stays on screen until you answer it, also right after a save, and uses the same «Go live» wording as its button.
- Review links open in languages that are not live yet, so a client can review before launch. The reviewer’s bar speaks the language they review. Once a link is created, «Copy link» is the main button. And whoever may edit only some pages can no longer reach, by naming it another way, the words another page keeps for itself.
- Settings → content has a switch for each type of content and category you keep in the original, new entries included: every language shows it as written, nothing is asked to be translated, «all texts» shows it as «keep original», and search engines get one address. Importing from WPML turns it on for what WPML did not translate.
- Bold, links and other formatting you place in a translation take whole words, unless the original formats part of a word.
- «Category:» and «Tags:» on posts and products are translated on their own, once for the whole site, apart from the category names.
- Adding a language also brings the translations of your plugins and themes, WooCommerce included, within minutes. Dates and times read in each language’s usual format («5 de marzo de 2026»), unless you chose a format of your own.
- The first page after setup counts the menu’s texts from the first visit. A short text of a page that a longer one also contains, such as a title its description begins with, is listed to translate like any other, and the search of «all texts» finds a phrase that has a link, a line break or a hard space in it.
- Fixed a page growing wider than the screen while editing with the WooCommerce mini-cart, and a PHP notice about translations loaded too early with WooCommerce.
- Fixed translated pages answering 404 after a save when a visitor opened the site while it was still being written. Sites updating from beta.2 or beta.3 recover by themselves on the first visit after the update.
- Links to a page whose original slug changes keep leading to its translation.
- Pages built from many Etch components load them together again, with fewer database queries per visit.
- «Test connection» in Settings → AI shows its answer again.
- After pasting a paragraph, the bar tells you when its links and bold need words around them, and offers to put it back together as soon as it can.
- A database hiccup or a full disk while a page is being prepared no longer leaves texts untranslated or a page answering 500: the site prepares it again on the next visit.
- Moving the site to another domain, or running `wp search-replace`, refreshes the translated pages by itself.
- AI translation in the background picks up where it was if the server stops it halfway.
- Saving, and opening the bar, after leaving the page open for a day works. Without a connection, or once your session has ended, the bar and the console tell you and keep what you typed.
- The closing line of WooCommerce emails arrives in the language of each email.
- Pages with very long tables or many repeated blocks load much faster in translation.
- Deleting a site from a Multisite network also deletes its compiled translation files.
- Changes made directly in the database (phpMyAdmin, a database import) show on the site by themselves within about a minute, page cache included.
- `wp search-replace` run on a Multisite network refreshes every site’s translations, also when the main site has no languages set up.
- A snippet or plugin that hands WordPress an empty answer no longer breaks the REST API, a page or a list in the admin while Zerø Lingua is active.
- On large sites with the search index on, a database hiccup no longer drops pages from the index or leaves it half built: it goes on by itself a minute later.
- The review of every page after an update, and the daily clean-up of texts no longer in use, wait for the database when it does not answer, instead of taking the site for empty.
- A page you keep to some languages stays out of the others also when the database fails while you change the site’s languages.
- A translated page or category keeps its address when the database fails, or the server stops, while it is being saved, and moves to the new one by itself minutes later.
- AI apps connected to the site stay connected when the database fails while one of them is signing in.
- With Yoast SEO, the structured data of a translated page gives the address of that page and of its breadcrumbs, instead of the original’s.
- With Yoast SEO, Rank Math, SEOPress and Slim SEO, the titles and descriptions they build by themselves come out in the language of the page, on search results and when sharing. Their own wording («Page not found», «Archives», «You searched for»), breadcrumbs and feed footer are now in the texts to translate.
- EventON calendars come out in the language of the page, also the events that load when a visitor changes month or opens one: titles, subtitles, descriptions, labels, months and days. Click a label on the page («All Day») to translate it. What other plugins load without reloading the page (comments, products, search results) and the texts scripts write (buttons, notices, pop-ups) can be translated too: use the page with the bar open, and turn on what you want in «hidden». The usual answers of WooCommerce, wpDiscuz, Ajax Load More and FiboSearch come turned on. «hidden» also lists what loaded before you opened the bar, and leaves out what already came in the language of the page. Both have a switch in Settings → content → advanced.
- In the console, a text you are writing is no longer lost when the connection drops while it is being saved, or when the list redraws as you type. If someone else changed that text meanwhile, you are told before yours takes its place; on the bar, saving another text leaves that one waiting until you save it from its own card.
- Importing from WPML replaces the Bricks language switcher of WPML with Zerø Lingua’s, keeping its place and styles, and a new site takes the order of languages WPML had, with the original one first.
- Addresses that carry a category or another term (`/shop/clothes/shirt/`, `/show/street/castaways/`) now carry its translated name in each language, also right after importing from WPML. The previous addresses redirect.
- Translating on the page: a click on the space around a menu item opens its text, instead of a card with only its address. A title with quotes, apostrophes or measures («24×7») opens like any other, and the number left does not count the titles and categories you keep in the original. On a page that lists posts, a category, a search or a «not found» page, the toolbar opens the bar and says the same number, and a search keeps its words when the visitor changes language. Each menu label opens its own text, also when two are translated alike. Shift and click uses a button, a tab or a menu of the page without leaving the bar. Pages with hundreds of links or texts, such as a full calendar, are read whole. In «all texts» and «hidden», a text nobody reads on that page says «optional». «Only here» also works on the text of a custom field, in every builder: that page keeps words of its own, and the other pages with the same text keep the shared translation. The words of its own for a title your theme prints are given in «all texts», under «Page title». On a phone the toolbar keeps the Zerø Lingua button.
- In the Bricks builder, the Zerø Lingua button moves beside an icon another plugin puts in the toolbar, instead of covering it.
- A translation with other paragraphs, lists or bold than the original now shows on the page. Its quotes, apostrophes and dashes are curled where the original’s are. When you import from WPML, the check and the import name, with language and page, any translation that waits as a draft because it cannot be shown as it is. The check also names the pages with texts left to translate because their copy has other paragraphs. Lists the copy has in another order come in for you to review.
- Importing from WPML also brings the date and time format of each language, the titles and descriptions written by hand in Yoast SEO and SEOPress, the files and texts of a custom field each language had of its own, and the languages each category existed in. When WPML had several translations of one text, the one on most pages is shown everywhere, and each page, title or menu item that had another keeps its own, also when WPML had left it as the original.

## [1.0.0-beta.3] — 2026-12-21

- Fixed oEmbed discovery endpoints (`/wp-json/oembed/1.0/embed` and `/wp-json/oembed/1.0/proxy`) and cross-language internal embeds returning 404 or source-language metadata on translated URLs, static front pages, query-ID links (`?page_id=`, `?p=`), and dedicated language domains, while continuing to reject offline languages and posts excluded from the requested language.

## [1.0.0-beta.2] — 2026-12-20

- Redesigned the browser stylesheet for the multilingual XML sitemap and sitemap index with the current Zerø Lingua palette, light and dark mode, live item count, and clearer hreflang badges.
- Added `zero_lingua_register_texts()` for O(1) batch registration of static PHP strings without translation overhead, routed WPML string registration (`wpml_register_single_string` / `icl_register_string`) through the register-only path, and skipped redundant admin-page wiring and backfill collectors on `admin-ajax.php` requests.
- Accelerated translated page rendering and reduced database and boot overhead: memoized language fallback chains and registry lookups, added fast paths across string extraction, inline HTML handling, kses sanitization and HTML seam segmentation, folded remaining route/recollect options into the single render prime query, and deferred non-page subsystems off `admin-ajax.php`, `wp-admin`, and anonymous front-end reads.
- Eliminated two WooCommerce catalog N+1 query sources: skipped WooCommerce internal bookkeeping taxonomies (`product_visibility`, `product_type`) in `TaxonomyTranslator` and added an autoloaded presence flag + bounded single-query preload in `IdAliases`.
- Added OPcache-compiled serving, route, retired-route and per-locale block-style packs (`Store\ServingPack`, `BlockStylesByLocale`) under `WP_LANG_DIR/zero-lingua/` with atomic generation-based invalidation, verbatim-first `HtmlSeam` lookup, nonce-resilient `PassMemo` hashing, lazy front-end seam loading, and target-language `ServedLinks` fast-exit, eliminating all Zerø Lingua SQL queries on warm translated pages without caching HTML or affecting WooCommerce dynamic behavior.
- Further accelerated routing, SEO, WooCommerce, multilingual search, and the translation bar: memoized language host and currency maps, URL bases, home paths, and per-language post meta lookups; eliminated redundant `x-default` URL assembly, Store API N+1 post queries, front-end admin hook registration, and repeated JSON-LD / Store API priming when serving packs are active; and reduced DOM scans and layout thrashing in the translation bar and language banner.
- Added secondary database indexes (`DB_VERSION 22`) on `zl_translations (lang, review, context)`, `zl_routes_old (post_id)`, and `zl_term_routes_old (term_id)` to eliminate full-table scans during serving-pack builds, review queues, and post/term deletion, and memoized `FulltextIndex::state()` per request.
- Further accelerated block rendering, inline HTML, dynamic fields, and builder translators: added O(1) short-circuits in `RenderAdapter::elideRenderedBlock()`, `EtchFormat`, `GutenbergFormat`, `ClassicContent`, `NoTranslate`, `InlineHtml`, and `Elision`; skipped redundant `DynamicFields` and Bricks/Elementor pre-walks when serving packs cover the language; scoped `Switcher` to `render_block_etch/loop`; and deferred `TextGate` script filters until gettext corrections exist.

## [1.0.0-beta.1] — 2026-12-17

- Before updating, back up your site and try the beta on staging. If you run a version older than 0.12.0, update to a 0.12 through 0.16 release first. Custom integrations should use the current `zero_lingua/…` hooks.
- Resume the last page and language you worked on from WordPress. Open the console over your site or from the WordPress submenu, and jump to the next unfinished page when you finish translating.
- The console shows the language in every cell and keeps approval actions aligned. On touchscreens, tap a language to edit or use its menu for more actions.
- See which languages a row approval will affect and undo a batch approval. The console distinguishes unique texts from repeated appearances across pages.
- Select several pages or a language column to translate, approve drafts or keep previous translations. Review warnings about numbers, formatting, glossary terms and length before approval.
- Invite a reviewer with a time-limited link for selected languages. Reviewers can work on the page without access to the WordPress dashboard. You can allow AI translation per invitation using the site’s AI budget.
- Edit page addresses, term slugs, post type bases and WooCommerce endpoints in the URLs workspace. You can also use a different domain or subdomain for each language.
- With a monthly AI limit in place, automatically queue translations of newly published posts as drafts for review. Automatic approval is optional.
- Translate text inside images using your own Gemini or OpenAI key. Localized images are saved in the Media Library and can be edited in the translation bar or All texts.
- Get a warning when a short translation may not fit its button, link or heading. Use Shorten to try a more compact version.
- Transfer writing preferences, glossaries and approved shared translations between sites using a `.zl-pack.json` file.
- Choose which plugin options to translate, display foreign-language snippets in the default language and control apostrophes before dynamic values in Catalan, French and Italian.
- Bricks 2.4 supports more text, link and repeater fields. Rich text fields imported from WPML now work in Bricks and Etch.
- WooCommerce shop links open the translated shop. Compatible currency switchers can follow the language selected by the visitor.
- Manage shared credentials, license seats and a base glossary across a WordPress Multisite network.
- Enable an optional search index for large sites. WPGraphQL clients can request localized content and slugs using the language argument.
- Theme and plugin text corrections now accept valid links when WordPress changes the order of HTML attributes.
- Setup lets you copy the MCP address without changing whether remote access is enabled. Error messages link to the relevant setting or offer a way to continue by hand.
- When you hide a language, shared links now open the original path if available, or the main homepage if that path does not exist.
- Reviewers invited by link see just the translation bar on the page. Wrapped paragraphs use a single highlight.
- Shift-click an internal link to open the next page in the translation bar with the same language selected.
- Redesigned the WordPress Pages and Terms `Languages` column and the `Theme & plugin texts` screen with cleaner status badges, filters and inline editing.
- Improved first-run onboarding after Setup: the homepage, header, footer and templates are ready to translate right away, and free mode stays focused on manual translation until an AI provider is configured.
- Expanded Elementor 4.2 and Bricks 2.4 support, including multi-field widgets, per-page overrides (`Only here`), template previews and keeping the floating language switcher hidden inside builder canvases and open editor overlays.
- Hardened `Only here` and `Keep original` editing: saving preserves in-progress edits and per-page variants, keyboard shortcuts return focus cleanly inside the panel, and translated site search respects per-page wording overrides in both directions.
- Renaming a parent page's translated slug now refreshes descendant page addresses automatically, and query-based custom post types and templates resolve localized URLs cleanly.
- Strengthened reviewer invitations and permissions: invited reviewers see only their assigned languages across the bar, URLs and panel context, and cannot trigger site-wide settings or resync actions.
- Hardened the WPML importer and security boundaries: selective undo removes only imported rows, XLIFF imports preserve approval state, large imports paginate safely, and server-side HTML/URL sanitization and OAuth checks cover additional edge cases.

## [0.16.2.1] — 2026-12-05

- Etch 1.9.2 WooCommerce loop accuracy: aligned `woo-products` preset measurement in page translation status (`LoopShown`) with Etch's `ProductsQuery` defaults (12 products per page, WooCommerce catalog ordering, and `product_visibility` / out-of-stock exclusion), while skipping filtered, related, `inherit`, or price/popularity/rating-sorted presets so pages never track the wrong products (cache purging on product edits remains active for all `woo-products` loops).

## [0.16.2] — 2026-12-05

- Full compatibility with Etch 1.9.2 and its new WooCommerce integration: translated Etch's `{this.woo.*}` and `{woo.*}` dynamic data (shop product cards, related products, cart items and shipping rate labels, order items, account order history, and custom product attribute options) lazily in memory without breaking `DeferredValue` caching or triggering write-back.
- Etch 1.9.2 WooCommerce blocks & loops: extracted and translated visible attributes (`aria-label`, `title`, `placeholder`, `data-zl-text-*`, URLs) on `etch/woo-cart`, `etch/woo-product`, and `etch/woo-checkout`, kept `etch/woo-hook` and `etch/woo-checkout-part` technical identifiers untouched (including in component props), and recognized `woo-products` loop presets for cache purging and page loop tracking.
- Etch SEO render cache & Slim SEO compatibility: bypassed Etch 1.9.2's language-agnostic `RenderCache` transient (`etch/seo/render_cache_ttl`) while serving translated pages so SEOPress, Yoast, and Slim SEO excerpts and sitemap images never leak across languages (keeping the default language's 12-hour cache intact), and prevented Slim SEO's `Helper::normalize()` `do_blocks()` pass from re-translating or querying the database for already-rendered builder output.

## [0.16.1.1] — 2026-12-01

- Official agent skills plugin (`zerolingua/agent-plugin`): added a copyable `npx skills add zerolingua/agent-plugin` command and GitHub link directly in *Settings → Agents & CLI* (translated across all 5 languages) alongside updated agent onboarding documentation in `docs/CONNECT-AN-AGENT.md`.

## [0.16.1] — 2026-12-01

- Zero-friction Remote MCP onboarding: added one-click connect buttons (*Connect in Claude ↗*, *Cursor ↗*, and *VS Code ↗*) in both Setup step 3 and *Settings → Agents & CLI* (automatically enabling Remote MCP and booting the endpoint while Setup is still pending), live OAuth permission editing (*Read only* / *Read & translate*, *writing style*, and *approve*) without revoking or re-authorizing, and an automatic Apache `Authorization` header self-diagnostic with a copyable `SetEnvIf` snippet.
- Remote MCP, WordPress Abilities, and `@zerolingua/mcp` 0.6.0: added `approve_item` and `approve_set` behind `Authz::canApprove()` and an opt-in `zl:approve` OAuth scope, defaulted agent workflows to direct translation (`item_strings` with `status`/`limit`/`offset` pagination + `save_translations`), and hid `translate_set` when no in-plugin AI provider is configured.
- Slim SEO Pro & Etch component improvements: translated `slim_seo_data` (plain site title/description, post title/excerpt, and term metadata) with live `MetaCollector` hooks and resync support, and extracted/translated Etch `array`/`repeater`, `string`/`array`, `object`, and JSON component props (`wp:etch/loop` targets).
- Console *Pages* & post-list fixes: the «to approve» filter now includes in-progress pages with drafts or unreviewed live translations with an inline per-row approve button, and the `wp-admin/edit.php` *Languages* column now counts each post's own text consistently with its filter.
- Script-embedded text & HTML-seam hygiene: added declarative `data-zl-text-*` attributes translated server-side across builders and `HtmlSeam` (0 B added to anonymous visitors) with an editor-only hint when inline `<script>` text is detected, filtered technical cookie identifiers and cookie-banner table cells out of observed strings (pruning stale `_zl_printed` hashes), and handled `3xx`/non-HTML redirects cleanly in `PrintedSweep`.

## [0.16.0] — 2026-12-01

- AI translation triad: automatic few-shot style learning from your approved human translations, inline *Shorten* and *Rephrase* refinement actions in both the translation bar and «All texts», and one-click *Draft from site* to generate an initial Site context from your site's own content.
- Guided 3-step Setup overhaul: automatic source-language detection across builders (Etch, Bricks, Gutenberg), searchable 67-language catalog, 3-mode onboarding (manual, AI, or agent/MCP) with live Pro license activation, and automatic local vs. remote MCP detection with one-click setup.
- Writing style and glossary operable via MCP and WordPress Abilities (`get_settings` and `update_settings` with `dry_run` preview and `previous` snapshots, expanding Remote MCP to 9 tools and `@zerolingua/mcp` 0.5.0 to 12 tools), gated behind an opt-in `zl:configure` OAuth scope on an updated editorial consent screen.
- Discrete voice hint (`.zl-voice`) in the translation bar and console, one-click *Copy prompt for your MCP agent* in *Settings → Writing style*, and *Copy CLI command* in *Settings → Agents & CLI* (0 B added to anonymous front-end HTML).
- Remote MCP OAuth 2.1 shared-host compatibility and hardening: path-appended `/.well-known/` discovery routes, full OpenID Connect Discovery 1.0 metadata (`jwks_uri`, `subject_types_supported`, `id_token_signing_alg_values_supported`) with `/mcp/oauth-jwks`, `POST /mcp-connections/<id>/revoke` alias for hosts blocking HTTP `DELETE`, multi-rewrite `Authorization` header fallback, RFC 6750 `invalid_token` challenge, and a re-entrancy guard in `OAuth::determineCurrentUser()` preventing infinite recursion with third-party `map_meta_cap` filters.
- Panel CSS/JS modernization and lighter footprint: migrated panel styles to CSS Cascade Layers (`@layer`) removing `!important` and specificity hacks, added `AbortController` session cleanup in JS, lazy-loaded Detect and WS Form integrations (0 unused classes booted on ordinary requests), and trimmed over 440 KB from panel source assets.

## [0.15.3.1] — 2026-11-30

- Translation bar: observed HTML-seam texts with inline formatting or links (such as third-party review widgets like `Based on <strong>172</strong> Reviews`, stored with `⟦0⟧`/`⟦1⟧` placeholders) now open in the rich marks editor instead of showing raw `⟦0⟧` tokens in a plain textarea — recovering the real inline tags from the live page, previewing live as you type and when holding `⌥`, blocking accidental removal of required tags, and saving exact placeholder parity for server-side reinjection.

## [0.15.3] — 2026-11-30

- «Only here» redesign for repeated texts across the translation bar and «All texts»: the field draws as a diagonal deck of sheets while shared (collapsing to a single tinted sheet when «only here» is turned on), with an interior band housing the «only here» switch (one click to turn off, with Undo), readable links to other pages and taxonomy terms that open straight to that word, grouped rows comparing the shared wording against per-place overrides, and a calm live hint whenever an «only here» wording matches the shared text.
- Unified language controls & «no AI» everywhere: the translation bar and «All texts» now share the same language chip (with hover-open menu), progress bar, language switcher menu, and page action buttons; and the «no AI» switch is now available even on untranslated texts so you can reserve copy for human translation before running AI.
- Attributes next to their text: each attribute's original value is written under the original text and its field sits inside the translation's own box, labelled by its real HTML attribute (`href`, `alt`, `title`, `placeholder`), for short texts, paragraphs (labelled with the piece's real number) and links without words. Empty `href` fields show the served URL with `· same as original` as a muted placeholder, and each line keeps a single action («Use original» when overridden; «✦ translate» for text attributes).
- Images: alt and title sit inside their card side by side, and *Using original* now previews the dimmed original image inside a dashed frame with a direct *Replace image* button.
- A link's state sits on its address line: how much of the target page is left to translate and «translate that page →».
- Updater & button-click fixes: corrected the plugin icon and post-upgrade handling in the self-hosted updater, improved button selection rings when buttons contain hidden children or dark backgrounds, and fixed hover/click matching on rich paragraphs containing localized links.
- Link cards with dynamic text now clearly note when only the destination URL is editable.
- Per-language non-text values (`_zl_by_lang`): new *Language versions* box in the post editor for attachments/files, URLs, and scalar custom fields (detected from Meta Box, ACF, or heuristics), site-wide field configuration in *Settings → content*, automatic broken-file safety fallback and admin warnings when a localized attachment is deleted, and `wp zero-lingua lang-meta list|check [--fix]`.
- Redesigned the post editor *Zerø Lingua* sidebar, term editor section, and *Language versions* boxes with a unified native WordPress look: 3 px progress bar, *All languages / Selected* mode toggle with native switches, clear separation between *Source* and *Written in*, inline 301 redirect explanations in native popovers, collapsible rows for sites with 7+ languages, and live sync between both boxes.
- Custom 301 redirect targets for turned-off languages: when a post or term is switched off for a language, you can choose which active language receives its 301 redirect (for example redirecting Catalan visitors to Spanish instead of English) inline in the *Zerø Lingua* post and term boxes, with bounded `Cache-Control` headers so changes take effect promptly.
- Per-language fallback language: configure an acyclic fallback chain per language in *Settings → Languages* (such as `ca → es` or `es-MX → es`) so visitors see approved translations from the fallback language in a single query whenever a string is untranslated, while the translation bar and «All texts» keep those strings pending with a «shows <Language>» note.
- Absent live languages in the switcher & return notice bar: live languages unavailable on the current page stay clickable in the language switcher pointing to that language's home (with a subtle indicator), and a new opt-in *Return notice* bar in *Settings → Language switcher* uses `sessionStorage` (zero cookies) to inform redirected visitors and offer a one-click way back.
- Modern web platform, accessibility, and performance pass: IME-safe `Enter` handling (including Safari CJK composition), reduced-motion-safe Undo card timer, native `<dialog>` for confirmations (focusing Cancel on destructive actions) and the Media Library picker, keyboard-navigable popover menus and form labels, screen-reader toast announcements (`ariaNotify()` + live region), Windows High Contrast (`forced-colors`) resilience, dark/light `color-scheme` theming for native controls, faster above-the-fold switcher flags, and CSP-safe setup form handling.
- «All texts» takes the console's shape: a left column with the way back, search, «filter by status» and a new «where» (all · on this page · shared with other pages · no longer on this page), so you can list only this page's own texts; the band of filters over the list is gone and the bar below is unchanged. On narrow screens the column folds to one line that says what is showing.
- Single-row console navigation & unified translation card polish: collapsed the console header into one row without «across the site», renamed the language-settings door to «manage languages», unified every AI button with monochrome `✦` and a clickable `stop` button to cancel in-flight requests, moved «✦ translate» / «copy original» to a fixed top-right field corner, and added «✓ approved → undo approval» in the unified card footer.

## [0.15.2] — 2026-11-26

- Dynamic-value texts in the translation bar: headings and labels containing live dynamic values (such as prices or counts) now appear and count in the translation bar, editing as atomic pills inside the rich editor with a live page preview and blue click-to-insert pills underneath whenever a value is removed.
- Per-language link overrides for internal paths and anchors: standalone links pointing to internal paths, site permalinks, or static page anchors (`#…`) can now be redirected per language from *Attributes → link address* across Etch, Gutenberg, Bricks, and Elementor, with one-click reset back to automatic localization («Use original»).
- «Saves to» control for repeated texts: replaced the «Only here» button with a «Saves to» pill above the field (`All N places` / `Only this one`) and a list of the other places where the text appears (hover highlights them on the page, click jumps there), unified across the translation bar and «All texts» and hidden on unique texts.
- Per-occurrence overrides across every builder: Gutenberg, Etch, and Classic posts now distinguish repeated occurrences in the body (`Occurrence #1`, `Occurrence #2`, …), plus page title and excerpt, matching element-level overrides in Bricks and Elementor with zero extra markup for visitors.
- Compact, synchronized attributes for rich text: in paragraphs with inline links or formatting, *Attributes* now starts as a single compact strip referencing each piece by its real number and live text, expanding into that piece's editor when clicked or focused from the text or right-hand lane.
- Live temporary preview while placing pieces: while editing a paragraph with unplaced formatting pieces or dynamic values, the page previews your wording live without marking the translation dirty or allowing incomplete saves, and the footer clearly states how many pieces or values remain to place.
- Full-button selection rings and click area: buttons with padding or icons are now highlighted whole (inheriting their border radius) and select cleanly when clicking anywhere on their padding without triggering navigation or click handlers, across every builder.
- Always-visible search in «All texts»: moved the search field into the top header beside *View on page* with `⌘F`/`Ctrl+F` and `/` shortcuts, `Enter` to open the first match, layered `Esc` (clear → blur → close), and automatic expansion of collapsed groups with matches.
- Translation bar polish: the right-edge page map rail is now off by default and toggleable per user via *Page map* in the `ø` / `⋯` menu; the auto page address no longer triggers a false «1 to translate» indicator in *Page info*; invalid `#zl-es=` URL hashes are ignored; and composed blocks no longer flash per-piece highlights on load.

## [0.15.1] — 2026-11-25

- License validation: offline grace is now capped at 14 days (recovering automatically once connectivity returns), offline clones moved to a different domain no longer stay unlocked, and transient network outages retry after 1 hour instead of 12 hours.
- License activation: clearer error message when a multi-site license has used all of its seats, and a 5-second request timeout during first-run setup when activating against the license server.
- AI translation: bulk sets, «All texts», and WP-CLI now stop immediately when no active Pro license is present instead of queueing jobs that fail later (WP-CLI `--dry-run` still previews).

## [0.15.0] — 2026-11-25

- Replaced the bundled ELD language detector with a smaller, faster, built-in n-gram detector trained for each script and extended by your site's own translations, shrinking the plugin package by ~820 KB and improving Galician, Chinese, and short UI text detection.
- Per-language image replacement for Etch images, Gutenberg `Image`, `Gallery`, `Cover`, `Media & Text`, Bricks (`image` with `srcset`/`sizes` and PhotoSwipe lightbox, `logo` variants, `image-gallery`, `carousel`, `slider`, `testimonials`, `team-members`, and external URLs), featured images, and the site logo, with automatic fallback to the original image if a localized attachment is deleted.
- Visual image comparison and a lightweight Media Library picker (with search, drag-and-drop upload, and automatic support for folder plugins such as HappyFiles, FileBird, Real Media Library, Premio Folders, and Wicked Folders) shared across the translation bar, backstage, and «All texts».
- Only users with media upload permission can change or clear localized images; translation reviewers keep read-only image previews and can continue translating alt text.
- Menu items and Bricks elements can now store an "Only here" translation override alongside the shared translation from the translation bar and «All texts», inheriting the shared text again with "Use shared".
- WPML import now preserves differing translations on individual menu items and Bricks elements automatically using per-element overrides (including undo support).
- Replaced the «don't translate ▾» and «lock ▾» dropdown menus with direct one-click inline switches («no AI» and «keep original», with instant hover explanations) across the translation bar (text and image cards), «All texts», and console folds, keeping «no AI» disabled in place while «keep original» is on and showing a compact «▾» beside «keep original» only on custom fields that can be excluded site-wide.
- First-class Elementor support (Elementor 3.20+, including 4.x): translates widget text, WYSIWYG paragraphs, dynamic tag prefixes/suffixes/fallbacks, external links, per-language images (with localized alt text), and embedded templates while skipping kits and template admin titles.
- Elementor Element Caching compatibility: serves translated pages accurately without poisoning or disabling Element Caching on the default language, while keeping Elementor CSS caching intact.
- Safe Elementor preview and update resilience: skips translation inside `?elementor-preview` and automatically pauses affected Elementor surfaces with an admin notice if an Elementor update changes an internal symbol.
- Native Elementor Language Switcher widget, configured centrally from *Settings → language switcher* alongside the block and Bricks element (preserving existing saved attributes on legacy placements).
- Support for Elementor 4 Atomic Widgets (Heading, Paragraph, Button, Image), including inline markup safety, custom attributes, external links, and per-language images.
- Panel notices when Elementor is below version 3.20 or paused by the compatibility probe, plus widget placement guidance in Language Switcher settings.
- Added Elementor support to the WPML importer: pairs `_elementor_data` widget trees directly (respecting `translate="no"` subtrees, dynamic-tag affixes, and WYSIWYG paragraphs), skips `elementor_library` template URLs, repoints Global Widget / Loop Grid / `[elementor-template]` references to canonical templates, and replaces or flags WPML switcher shortcodes with full undo.
- Added Elementor support to written-language Role Swap (`SwapPlan`, `SwapWriter::elementor()`, and undo), rewriting `_elementor_data` atomically while preserving `translate="no"` subtrees, dynamic tags, external links, and Elementor caches.
- WordPress Abilities (6.9+ / 7.1+): added `meta.public` and JSON output schemas for all seven abilities, aligned discovery and execution with the Pro license lock, added an `abilities_enabled` site switch, and registered a dedicated `zero-lingua` server when `wordpress/mcp-adapter` is active.
- WordPress AI provider (WP 7.0+): connect Zerø Lingua to any AI provider configured in WordPress *Settings → Connectors* without pasting a second API key, with automatic or per-connector model selection, real token metering against your monthly cap, and one-click preselection during first-run setup when a connector is already ready.
- Added an opt-in stateless remote MCP server (`/wp-json/zero-lingua/v1/mcp`, Streamable HTTP) for Pro sites over HTTPS with Application Passwords, exposing the 7 read and translate tools without needing a local Node package.
- Reorganized Settings → agents & CLI with toggles for the remote MCP endpoint (off by default) and WordPress Abilities (on by default in WordPress 6.9+), alongside the existing local Application Password connection and WP-CLI reference.
- AI translation now preserves existing wording and human edits when a source text changes: chat models (Claude, OpenAI, Gemini, WordPress AI, and Anthropic Message Batches) receive the previous translation carried by the text and update only what changed.
- "Only here" per-place translations now work across every supported builder — Elementor (classic V3 and Atomic V4 widgets via `elementor:<post_id>:<element_id>`, including WPML import and undo), Gutenberg, Etch, and Classic posts (`post:<post_id>`) — from the same translation bar and «All texts» controls, with zero extra markup for visitors and per-post permission checks.
- Elementor per-language images: full widget parity (video overlay/poster and Pro call-to-action, gallery, media-carousel, slides, hotspot, static theme-site-logo), lightbox and responsive srcset updates, translated alt preservation on CDN swaps, safe local fallback in galleries, and live bar/«All texts» integration.
- Cache purge: public custom post types excluded from site search (`exclude_from_search`) now purge only their own URL instead of the whole site cache when a synced pattern or Etch component they insert changes; builder template types are matched via an explicit list filterable with `zero_lingua/purge_template_types`.
- WPML importer: imported translations that still keep a long verbatim span of the original text now enter as "to approve · live" (`wpml-original`) so reviewers find them in the "to approve" queue alongside any set-aside alternatives, without changing what visitors are served.
- Etch loops: when a post has no manual excerpt, its generated excerpt is now derived directly from the post's already-translated body (trimmed like Etch), instead of collecting and translating a separate whole-excerpt string; manual excerpts continue to be collected and translated per post ("Only here" supported).
- Faster WordPress admin screens (`edit.php`, post editor, and settings) by priming translation status, referenced blocks, and media in bulk and skipping idle AI queue lookups.
- Faster translated front-end pages: preloads small language-availability tables (up to 500 rows) in one query, loads the current page's alternate-language routes alongside the route preload, memoizes Etch JSON loop translations per language, and skips custom-field namespace scans on posts without custom fields.
- Faster logged-in browsing and standalone console (`/?zero-lingua`): front-end pages visited with the translation bar closed now defer loading panel scripts, styles, Google Fonts, and page context until you open the bar or console (saving ~1.2 MB per page while keeping the live admin-bar counter and reviewer auto-open intact), and the standalone console now renders in a minimal HTML shell without loading the theme underneath.
- OAuth 2.1 for the remote MCP server: paste your site's MCP URL in compatible AI apps and authorize directly from `wp-admin` with PKCE `S256`, read-only or read-and-translate permissions, rotating opaque tokens with replay revocation, and one-click revocation under *Settings → agents & CLI*.
- Redesigned *Settings → language switcher* as the single place to configure your site's switcher: live sticky preview on your real home page (Desktop / Tablet / Mobile, unpublished languages toggle, and «View on my site ↗» live tab sync), responsive shape («By width» breakpoint ruler with CSS `var(--…)` support), labels and flags, optional fixed-corner floating placement (including small-screens-only mode), visual appearance presets/controls or custom CSS over 21 documented CSS variables, and unified placements across the block, Bricks, and Elementor without duplicated per-widget controls.
- Instant search in the *Settings* drawer: filter tabs, sections, and tools by label or technical keyword (`MCP`, `OAuth`, `hreflang`, `sitemap`, `glossary`, etc.), jump straight to the matching control with a brief highlight, and press `Esc` to clear the query without closing the drawer.
- Faster anonymous front-end page loads: skips loading admin, AI, license, upgrader, recollector, and write-only subsystems on public GET requests (loading ~66–73 fewer PHP files per request with identical HTML), and cleans up expired rate-limit option rows during WordPress's expired-transients sweep.
- Faster translation bar and standalone console loading: batched the bar's page and template string reads into a single REST request, parallelized console page listing and settings reads, and split front-end bar/rich-editor code into an on-demand `panel.bar.js` chunk (−58 % gzipped JS on `/?zero-lingua`).
- Translation bar, image card, and mobile UI polish: distinguished page vs card AI buttons («translate page with AI» vs «translate this» / «re-translate with AI»), renamed the bar's close action to «Close translation bar», kept the wp-adminbar ø seal neutral when items are pending, hid hover tooltips when a popover opens, reserved blue strictly for pending states, explained «hidden» popovers and arrows contextually, raised minimum UI font sizes (~11–12 px), expanded image cards to full width with labeled «Change image» / «Use original» buttons and proper «Image» headings, and refined the mobile bar sheet and card editor (status/switches on top, 44 px touch targets, full multi-line field height, and no keyboard hints on touch).
- Responsive translation bar & rail polish: progressive collapse into an anchored «⋯» overflow popover between ~900 px and 560 px (keeping the single-row bar on tablets and split screens, switching to the compact pill only below 560 px), clickable language switcher and clearer «translate» action inside the pill, non-intrusive hover legend on the right page rail, click-only «page info» / «hidden» doors (hover reserved for the ø seal and language menu), and instant in-place undo (`⌘Z`) after restoring an original image without reloading or closing the card.

## [0.14.0] — 2026-11-21

- Security: the update details window in wp-admin now shows the plugin's own name and only the sections it knows, never other text sent by the update server.
- Security: a private page asked for in another language over the REST API now answers exactly as WordPress does for anyone who can't read it, without telling them whether a translation exists.
- Only administrators see the month's AI usage, the budget and other people's translation jobs; everyone else sees their own jobs and whether the budget is reached.
- Checking the progress of queued AI work reads the queue once instead of twice.
- WooCommerce's Store API answers in a language with `?lang=`, like the WordPress REST API: `wc/store/v1/products?lang=es` (and a single product by id or slug) returns names, descriptions, categories, the values of attributes set on the product itself, links and price format as that language serves them, plus `lang` and `translations` on each product. A product not available in that language is not found.
- Product search through the Store API (block-based shops, headless sites) also finds a product by its translated title.
- SEO variables such as `%%sitename%%` in a title or description are shown and move as one piece when you edit the translation in the bar, «all texts» or the console: the cursor steps over them, and deleting or selecting takes the whole variable, so it cannot be broken by accident.
- When you correct the original of a text, the bar's card and «all texts» show the translation the page still serves from before the change, with «still fits» to keep it for the new text and «edit from it» to adjust it first. The kept translation keeps who wrote it (an AI translation nobody reviewed stays to approve) and is not locked; someone who can't publish leaves it as a draft.
- In the console, a page's language menu offers «all still fit» when texts show the translation from before their original changed: it keeps them all at once, with the same rules, and tells you how many it kept and which it left as they were (a text with its own draft is left alone).
- An AI draft of a text not yet translated no longer purges page caches or triggers a headless rebuild; approving it does.
- A new option in Settings → language switcher shows visitors a small bar, in their browser's language, linking to the page in that language when it exists. It never redirects, the page served is the same for everyone (page caches keep working), and × hides it for good; turning it on or off clears the page cache so every visitor gets the change. Off by default.
- The console's numbers for a page nobody had opened yet no longer jump after the first save: once the page has been looked at, the console counts what it prints (menu and header included) from the moment it opens, and the «hasn't been opened yet» line goes away.
- Source texts no page has used for 30 days, with no translation, are now removed by the daily clean-up, a few hundred at a time (a page in the trash keeps its texts those 30 days too); an untranslated site-wide text goes only once the menu item, term, loop item or site name it came from has been gone for 30 days, and other site-wide texts (WooCommerce, fields, Bricks, SEO, the cookie banner, forms, theme code) never go this way.
- A text printed from PHP with `zero_lingua_text()` inside a script (a cookie banner, for example) now appears in the translation bar under «hidden», so it can be translated from the page; it is counted with the page's texts.
- The language detector's notice (pages that may be written in another language, and automatic mode) now also shows in the block editor, with the same buttons as elsewhere in wp-admin.
- Corrections made in Zerø Lingua → Theme & plugin texts now also reach the words a plugin or theme paints with JavaScript (WooCommerce's Cart and Checkout blocks, for example), and the scan finds the texts of bundled scripts it used to miss.
- The translation bar's «hidden» list ends with links to the themes and plugins whose scripts show texts on the page (pop-ups, cart, checkout): each opens Theme & plugin texts on that plugin, in the bar's language, to correct them there.
- «written in» on a text's original (the language code beside it in the bar's card and «all texts») now remembers which language that text is written in: the AI translates it from that language, it is no longer counted as untranslated in that language, and no AI translation is asked for there. It no longer saves a copy of the original as a translation. Texts imported from WPML get it when their words match the language WPML gave them.
- The console now starts with a «shared texts» row: the menu, header, footer and site-wide texts your pages print, counted once with how many pages show them. Its language chip opens them in «all texts», so you translate each once and every page gets it. A page whose language still owes some of them says «N shared · fix once» in that language's menu.
- Security: tightened permission checks on the translation console, bulk sets and MCP overview so reviewers and authors only see counts and items they are allowed to edit; hardened saved-text HTML/URL checks, XLIFF/JSON/CSV/PO imports and write rate limits.
- Published pages nobody has opened yet are now measured in the background in small scheduled batches, so the console, «shared texts», and the post list count their menu, header and footer automatically and the «hasn't been opened yet» note disappears on its own.

## [0.13.1] — 2026-11-16

- A list saved as one text (for example a field holding `<ul><li>…</li></ul>`) opens again from a click on any of its items on the translation bar, also when one item's words are a text of their own elsewhere on the page.
- A Translation reviewer now finds the translation bar already open on a translated page they can review; administrators and editors open it from the admin bar as before.
- When a translation is refused because it lost or changed an SEO variable such as `%%_cf_brand_title%%`, the message now names the variable to keep instead of a general «not saved».
- The setup card no longer offers your content's language as a language to translate into.
- The translation bar's «hidden · N» now gives the same figure on a phone and on a desktop: a text the page shows somewhere else is not counted as hidden.
- Settings → languages calls a language visitors can't see yet «not live», as the bar and the console do, and the Region column no longer cuts the region's name.
- Smaller fixes: on a phone the card's status line no longer breaks into four lines and keyboard hints are gone; clearer wording in the setup reminder, the «saved back» notice, the WPML import summary («1 Page») and the Plugins screen («Català and Español»).

## [0.13.0] — 2026-11-16

- A new install opens a one-card setup in wp-admin: the language your content is written in, the languages to translate into, and AI or by hand. Then your home page opens in the first language with the translation bar on it. If you are coming from WPML, the card offers the import instead.
- Until you answer the card, Zerø Lingua reads nothing more of your content and shows nothing new to visitors (with WPML on the site, it waits as before and its import is available). The languages you pick stay hidden until you press «Go live» on the bar. Spanish is no longer added on its own. WordPress switches to your content's language in the background, and tells you in wp-admin if its language pack could not be installed.
- Agencies can finish the setup from WP-CLI (`wp zero-lingua setup --source=pl --targets=en,de`) or with the `zero_lingua/setup_done` filter.
- Texts now have four states everywhere: to translate, to approve, approved and original. AI, imported or agent translations nobody has read yet show as «to approve · live»; the review queue is now «to approve».
- Each language shows one figure, the same on the admin bar, the translation bar, the console and the post list: «Español · 8 left», what visitors still don't read translated. When nothing is left but something is live unread, it says «Español · to approve». Languages are named, not coded.
- The translation bar's «backstage» is now two doors: «page info» (address, SEO, social) and «hidden» (hidden or folded texts, form messages).
- «Don't translate» has its own menu and applies to every language; «lock» now only protects a translation from the AI.
- Updates on large sites now migrate in batches in the background and pick up where they left off: an update cut short halfway is resumed, not marked done. A step that keeps failing stops after three tries with a notice in wp-admin («Try again») while the others carry on, and the next version of Zerø Lingua retries it on its own. `wp zero-lingua recollect --dry-run` says how many posts are done.
- If an update of Etch or Bricks changes something Zerø Lingua relies on, only that part pauses: it shows the original text there, logs a line and tells you in wp-admin which builder version caused it, instead of a fatal error or serving the original everywhere without a word. It turns itself back on with the next builder or Zerø Lingua version that fixes it.
- Search finds what visitors read: in a translated language, the site search, WooCommerce's product search, Bricks and Etch search loops and the REST search also match the translations shown there (never a draft or an unapproved text), and a result whose translated title matches comes first.
- In your main language, search now also finds text kept outside the post content: a Bricks page, custom fields shown on the page, its SEO title and description. It only adds results.
- On very large sites (more than about 4 MB of translated text in a language, a few thousand pages), search in that language keeps going by the original text, as before; the Plugins screen says which languages. Developers can move the limit with `zero_lingua/search_limit`.
- Not covered yet: a quoted phrase that runs across two texts of a page, WooCommerce's Store API search (it looks at the original title and SKU only), and search plugins with their own index (SearchWP, Relevanssi, FiboSearch); developers can feed those with `zero_lingua_post_search_text()`.
- WP-CLI commands run with `--skip-themes` on a Bricks site no longer stop with a fatal error.
- A category or tag link in a language added from WP-CLI or a script no longer stays untranslated until an administrator opens wp-admin.
- A «translate with AI» button in the console no longer stays on «translating…» forever when the request fails just after the row refreshed.
- After importing from WPML, every language WPML showed to visitors is live here too, including the Spanish added on activation; a language you set not live or disabled stays as you left it, and one WPML hid comes in not live. The import's plan names them first. Sites that already imported get a notice on Zerø Lingua's page with a «Go live» button.
- The record of changes behind each translation's «all changes» no longer grows forever. Once a day, in the background, Zerø Lingua keeps the 50 most recent changes of each translation and everything from the last 30 days, and deletes the rest, together with the record of texts that no longer exist anywhere on the site. The first time it runs after updating it can remove a large part of that record (a third to well over half on the sites we measured); the translations themselves are not touched. Developers can change both numbers with the `zero_lingua/history_entries` and `zero_lingua/history_days` filters.
- Every message that sends you to a setting now names it as it appears in the console and links straight to it; the ones pointing at screens that don't exist (the plugin row, the licence notice, the MCP error, the Bricks switcher) are fixed.
- Reactivating Zerø Lingua on a site with translations whose settings came back only in part (a restored backup, a domain move, a stale object cache) no longer skips the one-time repairs that site still needed: they run in the background, as after an update. A new install still skips them.
- The WPML import is now four steps: check your site, import, switch over, keep. The check comes first and is required. It lists your languages by name and whether visitors will see them, what comes across, what to fix by hand before switching, and what visitors will notice.
- Undo after the switch tells you how many days are left before WordPress empties the Trash, and says so before you click if some of WPML's copies can no longer come back.
- A step of the WPML import that stopped halfway can be continued from the page; no shell needed.
- On a new install, pages with loops are measured as soon as you finish the setup card, not on your next visit to wp-admin.
- While translating over the Etch or Bricks builder, keystrokes can no longer reach the builder behind the overlay: another plugin, such as Automatic.css, could turn Etch's shortcuts back on, and Delete would remove the selected block.
- When a page, its excerpt, its SEO description or a site option is saved with the text a translated page shows (copied from /es/, a builder or plugin reading the page in another language), wp-admin now warns that the original looks like its translation saved back as the original, with a link to the page and «It is right as it is». Nothing is changed or refused.
- On WordPress 6.9 or later, agents that reach your site through WordPress (its abilities, and the MCP Adapter when installed) can use Zerø Lingua's agent tools: read what is left, save translations and translate with your AI engine. Approving and «don't translate» stay with a person. On WordPress 7.1 and later they are listed only to users who can use them. Like the MCP surface, this needs an active licence, and each agent has exactly the rights of its WordPress user.
- What an agent saves is never marked as approved, through the WordPress abilities or the MCP connection. With «publish AI without review» on, everywhere or for that content's type, it is shown to visitors at once as «to approve · live»; otherwise it waits as a draft. Saving the same text again changes nothing, and a translation a person locked is left as it is. Approving is a separate tool, which only the MCP connection offers.
- Re-translating with AI a text that visitors already read translated no longer sends the page back to the original: while the new translation waits as a draft, visitors keep the one it replaces until you approve it.
- Agents re-translating with `force` (through the MCP connection or WordPress abilities) now leave translations written by a person, or locked, as they are; only AI translations are redone. The translation bar and the console are unchanged.
- Sites built elsewhere from WordPress' REST API (headless or static) can ask each language with `?lang=` (`/wp-json/wp/v2/pages?_embed=1&lang=es`): titles, content, excerpts, categories and tags, links and slugs come back translated, as the page in that language shows them, with `lang` and `translations` fields to link the versions of each page. Only reading: the editor and every save ignore it. Content not available in a language is left out.
- A REST read of a page under a language's address (`/es/wp-json/wp/v2/pages/12`) now returns its content translated too, not only its title and link.

## [0.12.3] — 2026-11-14

- Links to the page on screen (a logo to the home page, the current menu item, a footer link) now lead to that page in the language being read. Since 0.9.0 they led to the source language.
- Language switcher links keep their own language when they say it: the built-in switcher; an Etch loop over the language list, which now adds `hreflang` to its links by itself, whether they come from an element, a component or a raw-html block; and any link with `hreflang` or `lang`. A switcher typed with fixed addresses, read by index without a loop, looped over a saved loop or over the list passed into a component as a prop, or built in a theme from `wpml_active_languages` or `zero_lingua_permalink()`, needs `hreflang` on its links.
- A link with a `lang` attribute is now left as written, even when it points to another page.

## [0.12.2] — 2026-11-12

- Phone numbers written with spaces, as in Polish or French (+48 513 511 512), are no longer rewritten as one big number with thousands separators on translated pages (+48,513,511,512). A real figure grouped with spaces (10 000) still follows the language being shown.
- A translation can add text in square brackets the original does not have, such as the English title after a book's Polish one in a bibliography («[A guide to amber imitations]»). It used to be refused as if it were a shortcode; only a shortcode that exists on the site is still refused, so a translation cannot add one.
- With the category base removed («No category base» in Slim SEO, «Strip the category base» in Yoast, «Strip category base» in Rank Math), category links no longer carry `category/`: hreflang, the language switcher, post cards and menus point at /amber/ and /en/amber/, and the translated address of a category opens its archive instead of a 404. Until now the translated link was redirected to the archive in the original language. A page and a category with the same address open the category, as WordPress does. Settings → URLs no longer offers a translation for a category base the site does not have.
- A Translation reviewer's «to review» list now also holds the drafts they can approve on their post types, with its count, so the work waiting for them is in one place. Approve each one there with ⏎ as before. Editors and administrators still find drafts under «to approve».
- The source language can be changed in Settings → languages: its row now has a language select beside the region. Your texts and every translation stay as they are; WordPress' own language changes with it, and hreflang and the source's URL prefix follow. A language you already translate into has to be removed from the languages first. Until now, a site that started with the wrong source language could only be fixed by deleting the plugin's data.
- On a fresh install, Zerø Lingua reads a few of your published posts and pages to guess the language they are written in, instead of taking WordPress' language without asking, and asks you in wp-admin to confirm it or pick another.
- Reviews and comments are translated by AI only when a monthly AI budget is set (Settings → AI), and at most 200 translations a day; beyond that they show as written and are picked up the next day. A site with no budget set that translated reviews until now stops translating new ones until a budget is set: before, a visitor posting reviews could spend your AI key without limit. Developers can change the daily limit with the `zero_lingua/visitor_ai_daily` filter.
- Text shown on a 404 page or in the reply to a form submission is no longer collected for translation, so a visitor can't make the site translate text they typed.
- Corrections to theme and plugin texts now go through the same sanitizer as every other translation: a correction it would cut (scripts, `on…` attributes, `javascript:` links, tags it doesn't allow) is refused when saved, and one saved before is never served cut — the original theme or plugin text shows instead.
- Contributors no longer see the titles or text counts of other authors' drafts and private posts: not in «written in another language», the review queue, or any console count, preview or bulk action.
- Translation reviewers can no longer type a translated slug; only people who can edit the post can. Approving a translated title still gives the page its address, as before.
- The WPML import's «Review what the import would do» link is now protected against forged requests, and undoing an import says when a text correction from before the import could not be restored, instead of reporting success.
- The translation panel never inserts raw HTML from a saved text whose tags don't match the original; it shows the words as plain text.

## [0.12.1] — 2026-11-11

- A custom field can be excluded from translation for good: «never translate the field …» in a text's «lock ▾» (the bar's card, «all texts», the console) stops every value of that field from being translated, on every page, now and later — for fields that hold a name or a code, like the name of a gallery a page looks its pictures up by. Unlike «keep original», which keeps one text, it covers the whole field and nothing else. The excluded fields are listed in Settings → content, each with «remove». A field excluded through the `zero_lingua/translatable_field` filter is now also kept out of the translation that reads the finished page, as the filter promised.
- On sites with Automatic.css, a link's address in the bar's card no longer shows one letter per line: the theme's layout rules no longer reach the card's attributes.
- The translation bar's «N to go on this page» counts texts, as the toolbar chip does: a text repeated in the menu, a slider and the footer is one, and the arrows visit it once, where it first appears. Texts the page uses without showing them (a form's messages, a folded menu) count too: after the last visible one, the arrows go on through «backstage» and then back to the start. The number shows once the page has loaded everything, instead of climbing as it loads.
- On Etch sites, a custom field that was missing from «all texts» on some posts now shows on all of them, without waiting for someone to open the page in the original language (which a page cache can postpone for weeks). Existing posts are fixed in the background after the update; a field filled in later, by an import, a bulk edit, a field plugin that saves late or WP-CLI, shows right away, and so does a post you «update».
- In «all texts», an open SEO title or description says what it is instead of «[object Object]».
- Settings: the note under «keep the data» sits in its box instead of floating over the page.
- When the translation bar cannot load a page's texts, it says so and why, instead of showing with nothing on the page to click.
- A translation reviewer's console shows only what they can work on: the post types ticked for reviewers in Settings → automation, without password-protected posts, site-wide texts, or AI and builder buttons they may not use. From a row they open the translation bar on that page or «all texts», and approve one text, all the drafts of a post (⋯ → «approve all drafts») or a whole list of their types at once; «to review» lists only what they may approve. The server refuses anything outside their types, not just the screen.
- The error log's «The HTML seam's candidate store is full» no longer comes from texts that were already collected: they used to stay in that store for good, filling it on busy sites until new text had to wait. The warning now means new text is really waiting.
- What an AI agent saves through the MCP connection waits in «to approve» again, as the documentation says, even when its application password belongs to someone who can publish: until now it served at once. A translation that was already live keeps showing until the agent's new one is approved. To let an agent's work serve without review, choose «publish AI without review everywhere» in Settings → automation; the agent's answer says whether what it saved is live.
- On LiteSpeed Cache, saving a translation in the translation bar, the console or through an AI agent purges the cached pages at once. Until now the purge waited for the next visit that reached WordPress, so a cached page could keep showing the old text until someone purged it by hand.

## [0.12.0] — 2026-11-10

- Closing the WPML import no longer leaves a category or other term in another language behind as a second term when a post WPML has only in that language uses it (a product only in English filed under the English «Barcelona»): the close moves those posts to the original term and then sets the copy aside with the others. The import's review says beforehand which posts will move and to which term, and undoing the close puts them back exactly as they were. Product attributes are the exception, because variations and order lines refer to them by name: such an attribute stays, and the review warns about it so you can reassign the products by hand before the close. Until now the site listed those terms twice.
- Closing the WPML import no longer leaves WPML's per-language copies of a menu («Footer - Catalan», «Footer - English») behind in Appearance › Menus. A copy with the same items as the original menu is set aside with its items, which never join the original: its labels are already the original menu's translations, so each language keeps showing them. Keeping the import deletes the copies; undoing the close puts them back exactly as they were. A theme location that pointed at a copy points at the original. A copy with a different number of items is another menu, so it stays, and the import's review says which one and what to do: make it match the original item for item, or rebuild it as one menu with translated labels.
- After a WPML import, Zerø Lingua's page warns when code saved on the site still asks WPML for something — Bricks code elements, query editors, global elements and components, and active PHP snippets of WPCodeBox and Code Snippets — since with WPML gone nothing answers it and the page may show the wrong language. It lists where each one is and what to write instead. The import's review lists them before the close, and `wp zero-lingua wpml bridge scan` now reads them too.
- Orders placed before the WPML migration show each line in the order's language even when the line stored the title of a WPML translation copy, on «Order received», My Account and the order emails.
- An AI agent working through the MCP connection can now mark a text as «keep original» (a brand, a wine, a product name), with the new `keep_original` tool of the MCP client 0.4.0: every language shows the original, no count lists it as pending, and neither the AI nor an import translates it. Until now an agent could only take such a text off the pending lists by saving a translation identical to the original. People already had the same switch, «keep original», in the «lock ▾» menu of the bar's card, the translation manager and the console.
- The RSS links in the page head point to the feed in the visitor's language (/es/feed/), not the source feed.
- After posting a comment or a product review, the visitor returns to the page in their language, and error messages appear in that language.
- WooCommerce: tax rate names (VAT, IVA…) are collected for translation and shown in the visitor's language in the cart, checkout, order pages and emails.
- WooCommerce: related products, upsells and cross-sells no longer show products that are not available in the language being viewed.
- WooCommerce: product descriptions are translated in the Store API too, so the All Products block and the cart block show them in the page's language.
- Fixed: on some product pages imported from WPML, the short description, meta description and title could show another product's translation instead of their own.
- WooCommerce: an order's payment method, the email footer and sender name, the privacy texts and the terms checkbox now show in the buyer's language, in emails, on the order pages and in the checkout's live updates.
- WPML import: closing the import now merges a product WPML had lost track of (a language copy published as a product of its own) into its original — order lines, reviews and its addresses, which redirect to the original in the copy's language — and undoing the close puts it all back. The review lists each one first, and any it cannot merge safely as «by hand».
- Order lines sold with WPML that stored a translation copy's title, variations included, now show in the order's language also when the order is in the site's main language.
- WPML import: closing the import now moves the reviews of every product's language copies to the original product, with their ratings, and recounts its average and review count; undoing the close puts them back. The review says how many each product receives.
- Fixed: product names are now translated inside the texts WooCommerce builds around them: the quantity label for screen readers, the add-to-cart button's accessible label and its «added to your cart» message, and the «removed» notice.
- New role «Translation reviewer»: someone who only reviews translations gets the bar on the pages they may review, and saves, locks, undoes and approves those pages' translations — never your content itself, the settings or the glossary.
- Choose which content types translation reviewers work on in Settings → automation (all of them by default). Developers can still narrow it with the `zero_lingua/reviewer_post_types` filter.
- A translation reviewer never sees what WordPress would not show them: private pages, other people's drafts and password-protected pages stay out of reach. Menus, terms and other site-wide texts stay with your editors.
- Translating with AI is a permission of its own (`zero_lingua_translate_ai`): a reviewer does not spend your AI budget unless you give it to them. Anyone who can edit posts keeps it as before.
- With WooCommerce, the toolbar stays visible for translation reviewers.
- The console has a second line of pills under its scopes, labelled «across the site»: «to review», «All content», and the last set you opened (linked pages, what a page's loops show, a listing), so you can go back to it after looking elsewhere.
- In Settings → languages, reorder languages by dragging the ⠿ handle, or by focusing it and pressing ↑ or ↓; the separate up and down arrows are gone.
- «All content» lists every page, post, template and component in one place, with translate and approve for all of it at once.
- WooCommerce emails to the store (new, cancelled and failed order…) are now written in the recipient's language — their profile language, or the site's main language — instead of the customer's.
- Fixed: orders placed through the classic checkout (or paid later from the «pay for order» page) in a translated language now store the payment method's original title; customers still see it in their language on the order page and in emails.
- Links inside a Custom HTML block can now point to a different address in each language, set from the translation bar like any other link.
- The source language's region (for example en_US → en_GB, es_ES → es_MX) is now chosen in Settings → Languages, like every other language. Zerø Lingua sets WordPress' own site language too and downloads its language pack when missing, as Settings → General does.
- «to review» now counts the texts visitors are already served that nobody has read, across the whole site, and opens them as one queue: each row shows the original, the translation, where it appears (↗ opens that page in that language) and why it is there.
- Walk the queue with the keyboard: j and k move between texts, Enter approves and goes to the next one, Esc in the field hands the keys back to the row. «approve N» approves only the texts the queue lists.
- «Review them» after a WPML import and in the set-aside notice opens this queue instead of a list of pages.
- The deprecated `/translate-batch` and `/mcp/translate-batch` routes are gone, and so is the `translate_batch` tool in the MCP client: agents use `translate_set` with the same items as `targets`. An older client gets WordPress's "no route" answer.
- Changing the source language's region in Settings → languages now asks first: it also changes the wp-admin language of every user who has not picked one in their profile.
- The notice about copies left by the old one-click WPML importer (0.9.1 and before) is gone; the WPML import's page still moves them to the Trash.
- Fixed: closing the WPML import now records which texts each page's custom fields hold before it works out which page shows which text. A Meta Box editor field shown by a Bricks query loop (such as the body of a location page) now serves its imported translation instead of the original language.
- Fixed: closing a WPML import no longer copies WPML's translation file over a theme's or plugin's own: Bricks' screen-reader texts («Opens in a new tab», menu labels) stay translated.
- The WPML import plan now lists the menus whose language copies merge into one menu at the close.
- Fixed: in the console, a text imported or translated by AI and not yet reviewed no longer says «approved by» the person who ran the import.

## [0.11.1] — 2026-11-03

- When you change a text that was already translated (a sentence added to a paragraph), the other languages keep showing its previous translation until the new one is approved, instead of falling back to the original. The text still counts as «to translate».
- The bar's card and «all texts» say «page shows the previous translation» beside such a text, with the old translation in its tip; a page's language chip in the console says how many of its texts are showing one.
- Importing translations (JSON, XLIFF, CSV) accepts a link written at the page's own address in that language (`/ca/workshops/` for `/workshops/`) instead of refusing the row; it is served localized as before.

## [0.11.0] — 2026-11-01

- Every translation keeps its history: who translated it (AI, an agent, a person), who approved, locked, imported or cleared it, and when. The bar still shows only the latest change; «all changes ▾» under it opens the whole list. Translations made before this version start their history now.
- Saving a text without changing anything no longer counts as a change, and saving by hand records one entry, not two.
- Opening the bar downloads less than half the code it used to (228 KB instead of 546 KB); settings, «all texts» and the written-language view load the first time you open them.
- Under the hood the plugin was reorganised into smaller pieces, with the same pages served byte for byte and the same speed. Nothing to do after updating.

## [0.10.7] — 2026-10-25

- Choice-field keys (the stored values of a Meta Box or ACF radio/select, such as «ultra-light») are no longer collected as texts to translate; only the option labels are, so a term no longer shows «in progress» in every language.
- A translation identical to the original («Postres» in Catalan) can be saved from the bar and counts as that language's translation.
- The WPML importer writes the shared translation when it equals the original, and repairs sites already imported.
- The excerpt Etch generates for a page no longer counts as pending on pages that don't print it. WS Form's own messages («This field is required.») are always collected in the site's language, even when an editor works in another one; rows collected in the wrong language are cleaned up once after the update. Those messages are now served with your approved translation (before, Catalan pages showed them in English). The sitemap opens in a browser as a readable list: each address with its versions in the other languages and the date it changed.
- Original and translation read at a glance everywhere: the original small and muted on top, your translation in strong ink below, joined by a thin line in the colour of its state. Only the field you are writing in has a box.
- In the bar's card, «en / es» stand in a narrow gutter beside the original and your translation; lists such as «all texts» say the language once, not on every row.
- Errors under a field (such as an invalid address) show below the box, not inside it.
- Attributes (link address, alt, tooltip, screen-reader name, help text) sit in their own box under the text: one pill per attribute with a plain name (the technical one in small), and one field for the chosen one. Two of the same kind are told apart by their piece's number. Each link shows one address row, its own, also after you open its field.
- Links in a paragraph are pieces like bold and italics; their address is an attribute row. Pieces are always unfolded, original and translation aligned; «detach» appears when you point at a piece. The pieces to place sit one per line, with the instruction once on top and a link's destination under it.
- Each text's status line says who wrote it and how much longer or shorter the translation is («to approve · human · −44% shorter than the original»); approved texts say who approved them and when.
- States have a shape as well as a colour: ○ to translate, ◐ to approve, ● approved.
- The bar and its card speak in lower case, buttons included; only titles, language names and acronyms keep capitals. The help behind an «i» floats over the page instead of pushing it down.
- The button that shows the page in the reference language says its name: «show English».
- The bar is grouped by thin dividers: language, what is pending, the view, the actions, and the way to other pages. A progress line over the language name shows the page's state.
- Long paragraphs: the card fits its content and no longer grows or shrinks in steps.
- Typing at the end of a piece stays inside it; the → key steps out of it.
- A form's pieces go back together by themselves when the last one is placed; words outside every piece are named instead.
- The bar's card and the open row of «all texts» are the same piece: kind and history on the left, the text, its attributes and actions in the middle, the pieces to place and the glossary on the right. «all texts» has the page's bar at its foot: language and progress, filters, search (a magnifier) and the page's AI and approve buttons.
- The page address sits under the title of «all texts», in «backstage» and in its card, always the same line: «/es/» muted, the translated part underlined, «auto» while it follows the title; ✎ edits it in place (⏎ saves, Esc cancels).
- Console: clicking a language chip opens that page's translation bar; pointing at it shows a small card with «open translation bar», «translate N», «approve» and «all texts». Each chip shows how many texts are left. «view on page» only shows where there is a page, and an opened row is as wide as its row. Unfolding the site name, the tagline, a term or a string shows the original once and one line per language, with its state and its button; ⏎ saves that language and Esc puts back what was there. Each language there has the same «lock ▾» menu as the card. «lock ▾» shows on every language of an unfolded row.
- Console: the pages the current page links to that need work use the same chips and actions, in every language.
- The Translation Manager is called «all texts» in the interface («open all texts»).
- Everywhere you translate there are three states: «to translate» (blue), «to approve» (clay) and «approved». «In progress» is now «to translate»; the console's status filter, its counts, the Translation Manager's filters and wp-admin's chips say the same.
- «keep original» and «keep this translation» are now one «lock ▾» menu, with what each one does. When an original is already written in the language you translate to, the card offers to use it as the translation; clicking its language code («en») lets you say so by hand. A translation you have just published always asks before «clear translation» empties it, even while the bar is still reading it back.
- One filled button at a time: «approve & next» on a written text, «translate with AI» on an empty one; the bar's page buttons wait while a card is open. A button that waits says what it is doing («translating…», with its seconds after three), then how it ended, and why if it failed — in the bar, the card, «all texts» and the console.
- «approve N safe» says what safe means: drafts with the same numbers and links as the original.
- The bar says «N to go on this page ‹ ›», writes «console» in words, keeps ⌥ beside «show English», and says «everything approved in Español» with «view page» when nothing is left.
- «not visible» is now «backstage»: a small pop-up over its button lists every text the page uses without showing it (address, SEO title, meta description, image alt, form messages…), one line each, what is missing first, each opening the usual card. A meta description over ~155 characters or an SEO title over 60 says so. A text there with bold or links opens with its pieces, never as raw HTML; a card opened from backstage says «‹ backstage» to go back, the arrows step through its texts, and closing it returns to the list. The way back sits in the card's left column, and an image there shows as the page's other images do.
- The summary behind the bar's percentage opens «all texts»: each count opens it filtered, and «all N texts of this page →» opens it whole.
- One count everywhere: the bar, «all texts», the console and the wp-admin page list count what the page prints in that language — content, templates, menus, site-wide texts, SEO and hidden texts. «all texts» lists them all, saying where a text comes from («· menu», «· site-wide»); a page nobody has opened yet counts its own text and says so.
- «all texts» shows where the page's count comes from in three groups: on this page, shared with other pages (menu, header, footer — translate once, shows on every page; folded when nothing is left) and no longer on this page. The bar's summary says how many shared texts it includes.
- Every count line uses the same piles, ○ to translate · ◐ to approve · to review · ● approved; «to review» only shows when it has something.
- Clicking the language or its percentage on the bar opens one window: this language's progress, counts and actions on top, the other languages below.
- Pages nobody has opened yet are mentioned once above the console list, not on every chip.
- Buttons are a little smaller and the same size everywhere.
- The Zerø seal is back on the left of the bar: it opens «all texts of this page», «linked pages to translate» and «console», with the help (marks and shortcuts) under its «?»; a dot on the seal says when linked pages need work. The bar keeps the work of this page: language and progress, «8 to go ‹ ›», «backstage», «show English ⌥» and the next step. Pointing at any button of the bar, the card or the console shows its name at once; with one menu open, pointing at another opens it.
- The console's count line and status filter count texts, like its buttons; language chips show the language code as the sidebar does (es_ES, ca, de_DE).
- The reference language is chosen from its own small menu.
- A text counts in one pile only: a draft that is not served is «to approve»; a served text nobody has read is «to review», which only shows when it has something.
- The undo card closes by itself after 8 seconds, with a countdown that waits while you point at it; ⌘Z outside a text field still undoes for 30 minutes. It sits at the same distance from the bottom and right edges.

## [0.10.6] — 2026-10-20

- The translation bar's card is redesigned in three columns: on the left, what the text is (its kind, its place on the page, its status and its last change) and the two switches; in the centre, the original and your translation; on the right, the links, bold, italics and attributes that belong to the text, each in its own numbered card.
- «Keep original» (show this text as written in every language) and «Keep this translation» (AI and imports won't overwrite it; on by itself when you save by hand) replace the «Protect ▾» menu, as two switches always in sight.
- The buttons appear where and when they apply: under the field, «Translate with AI» when nothing is written yet, «Approve» and «Re-translate» for an AI draft, «Save draft» and «Save & publish» once you type, «clear translation» on the left. «copy original» sits inside the field.
- An empty field shows the original underneath in grey, as tracing paper, and grows only when your text is longer. A long original is cut to four lines with its own scroll.
- On the page, the text you are editing is framed in its status colour and the rest of the page dims a little; every text is marked as one tidy rectangle around its words, and hovering another text lights it so you know you can open it.
- A link that is the whole text says where it goes under it («→ /ca/enllacos/») and its card is «Links to», with «Another page (Català only)», «Remove link» and, for a page of this site, a button that opens that page's translation bar.
- Images, icons and form fields: their alt text, title, accessible name or placeholder are edited in the centre, with a small preview of the element; an image with no text to translate says so.
- The bar is one row, in this order: the language and its status, the places left, «Not visible», «Show original», then «Translate with AI» and the one filled button for this page's next step, then «Linked pages», «Console» and «?». On a narrow window the labels shorten, the rail hides, and below that the bar becomes a small pill that opens a sheet with everything.
- «Not visible · N» lists everything of the page you can't click on it — its address, its SEO title and description, hidden blocks, form messages, field-specific translations — in three groups you can fold and search, and opens each one in the same card.
- «Linked pages · N» opens the pages this page links to that still need work.
- The page's address (slug) moved from the bar into «Not visible» → «Address»; on the original language's bar it is shown read-only, with a link to change it in WordPress.
- A field's own translation (a «slot», when the same text needs a different translation in one field) can be edited from «Not visible».
- Glossary terms in a text are underlined in the original and listed in the card's margin, where you can remove them (with Undo); «+ glossary» adds the text and offers Undo too.
- «Go live» sits next to «not live» and asks before publishing a language on the whole site; the filled button is always this page's work («Approve N safe» or «Translate N with AI»).
- The rail on the right marks each text as a thin line in its status colour; hovering magnifies the lines like the macOS Dock and shows the start of the text, its kind and its status. The «next ↓» button is gone: the bar's arrows (and J/K) are the one «next».
- The language arrows left the bar: click the language name for the menu, or use ⌥← / ⌥→, which also keeps you on the same text.
- Every number on a page now counts what that page prints in that language — content, templates, menus and site-wide texts shown there, SEO and hidden texts — and the admin-bar chip says the same with the bar closed or open. Everywhere the two states are «to translate» and «to approve».
- Escape closes one thing at a time — the field you are in, a notice, the card — and, with only the bar left, asks «Press Esc again to close the bar».
- Every notice has its ×, and its action («Undo», «Unlock»…) looks like a button.
- Two-step confirmations keep their size: «Confirm» in red with «Cancel», and what will be removed said in one line.
- The help («?») opens above the bar and describes the marks and keys as they are now.
- In the console, a new tools menu (toolbox icon) gathers «Written language», «Clean up» and «Import / export», with a dot when one of them has something waiting; each opens in a window over the console. «Clean up all» is a button at the top of Clean up.
- The «keep the data when the plugin is deleted» switch moved to Settings → License & privacy.
- The notice that offers to check which pages are written in another language now updates by itself while it scans («Checking 12 of 40 pages…»), says what it found, and starts with «Show me which pages».
- Settings → Languages: a missing WordPress language pack is offered as a quiet download instead of a warning, and switches use the same colour everywhere.
- Keyboard: focus rings are visible on every bar and card control, and touch targets are at least 44 px.

## [0.10.5] — 2026-10-19

- With «translate on publish» on for a post type, a custom field that only appears once the page is shown (a Meta Box field in an Etch template, for instance) is now queued for AI translation the first time the published page is viewed, instead of staying untranslated.
- A text with inch or foot marks (`4,3"`, `6'`), which WordPress prints as ″ and ′, is now served translated instead of in the original, and no longer shows up a second time in the translation manager as «seen on the page». After updating, the page cache is purged once.
- In a paragraph with bold, italics or a link, the translated page keeps the spaces around the marked words exactly as you typed them: a space you add after a mark is no longer lost, and one you remove (as in «de l'home») no longer comes back. Translations saved before keep the spacing they had until you edit them.
- The translation bar is calmer: three text sizes instead of a dozen equal ones, one filled button per moment («Approve N safe» at rest, the card's own «approve» or «Save & publish» when a text is open), colour only for a text's state (a field you are typing in no longer turns orange, the AI button is no longer blue), and labels such as «paragraph» or «written by hand» as plain text instead of boxes. Nothing was removed and every button does what it did.
- Screen readers now hear the translation bar: where the arrows or J / K landed, waits, warnings and failures (a failed save is also shown in red), and the translation field is named by its language. Pressing «Translate with AI» from the keyboard keeps the focus on the button.
- While the translation bar is open, the admin-bar chip and its language list show the bar's own numbers, so one page has one «what is left» figure. Clicking «N untranslated» in the bar takes you to the first place that still needs work.
- On the original page, «Open translation bar» now opens the bar in your first translation language instead of the original.
- The translation bar is one band now: each number sits on the button that acts on it («Translate 5 with AI», «Approve 2 safe», «Console · 10» for linked pages that need work, «Manager · 2» for texts that do not show on the page), «not live» sits beside the language's name, and messages appear in a strip just above the bar (errors in red, until you close them). «Clear all translations» moved to the language menu, «Original» is one button you press again to go back, and the language arrows appear when you point at or tab to the language name. Nothing you could do before is gone.
- The bar's card is quieter: «Don't translate» and «Lock» live together in a small «Protect ▾» menu, whose button says what is on without opening it («Locked», «Not translated»). The kind of text and who wrote it are always shown side by side («paragraph · AI», «paragraph · by hand»), with the date when you point at it. «re-translate», «copy original» and «clear translation» stay in their place and show while you edit, point at or tab into the card, and always on touch screens.
- Every text in the translation bar now opens the same card, including texts hidden on the page (a slider's other slides, a closed popup, a link hidden on small screens): you edit them in its field and protect them with «Protect ▾». The older card, its «⋯» menu and its inline switches are gone; nothing they did is lost.
- In the translation bar, a paragraph made of several pieces (plain words, bold, italic or links) that opens as one text is now marked as one block, instead of a mark per piece with gaps between them.
- In the translation bar's field for a sentence made of several pieces, a link no longer has a wide gap before it: the space between a word and the link is one space, as on the page.
- When you change a translation by hand in the translation bar and it gets locked so the AI won't overwrite it, the save message now says so, with an «Unlock» link beside it. Before, «Lock» turned on without a word.

## [0.10.4] — 2026-10-14

- Settings → cleanup: «remove all» clears every text no page prints any more in one go, after one confirmation that says how many texts and translations go, and one undo puts them all back.
- The sitemap now leaves out the post types and taxonomies your SEO plugin keeps out of its own sitemap (SEOPress, Rank Math, Yoast), not only the noindex ones. After updating, the page cache is purged once.

## [0.10.3] — 2026-10-13

- WPML import: every step and re-run of an import uses the same list of translatable custom fields, and fields that recent WPML versions record outside their main settings are read too, so running the import again after closing it no longer skips fields such as Meta Box groups.
- WPML import: running the import's memory step again no longer overwrites a translation someone restored or approved after the import; the importer's text is set aside instead.
- WooCommerce cart and checkout blocks: product names, shipping options, and payment method titles and descriptions now appear in the visitor's language, both when the page loads and after every update (changing a quantity, choosing shipping, applying a coupon). Notices and prices follow the page's language too. Orders still store the names as you wrote them.

## [0.10.2] — 2026-10-13

- WooCommerce: the shipping method's name appears in the visitor's language in the cart and classic checkout, on the order received page, in My Account and in customer emails; the order still stores the name as you wrote it.
- WooCommerce: with a persistent object cache (Redis, Memcached), product subcategories and classic WooCommerce widgets are cached per language, so each language shows its own names.
- Language switcher: on My Account › Edit address, the billing or shipping link opens the same address form in the other language instead of an empty one.
- The translation bar opens a paragraph wrapped in a style-only `<span>` (pasted from Google Docs or Word) with its bold and links instead of raw HTML, and the translated page keeps the source's span around the text.
- The translation manager gains a «to review» filter (drafts, texts served unreviewed, and texts with a set-aside alternative), selected when you arrive from «Review them»; closed rows say how many alternatives are set aside, and a copy set aside by the WPML import says it was the translation WPML was serving.
- WPML import: every clone of a Meta Box cloneable group saved as separate rows now brings its translation, not just the first; a run not yet confirmed picks them up with `wp zero-lingua wpml import --steps=memory --run=<id> --yes`.
- A heading or paragraph whose original has the same mark twice, one inside the other (a doubled bold, for instance), now shows its translation when the translation keeps that mark once, instead of the original language.
- Bricks: the heading of the Frames table of contents element can now be translated, and its translation is brought over from WPML.
- WooCommerce: on an order's payment, received or view page, the language switcher now keeps the order (its endpoint, number and key) in every language, instead of offering the empty checkout.

## [0.10.1] — 2026-10-12

- After updating, the page cache is purged once: the sitemap and the hreflang of noindex pages change, and excerpts in Bricks loops change language (see the SEO and Bricks lines below).
- Every Zerø Lingua notice in wp-admin can now be dismissed, and comes back only when what it says changes; its button sits under the sentence, smaller. The two that mean the site is paused or its database update did not finish stay until fixed.
- The translation manager keeps a row open, with what you typed, when someone else changed it first; its filters are now «hidden on the page» and «meta» («long» is gone); a custom slug shows the automatic one as its placeholder; the language popover's slug has Save and Cancel buttons; and the console opened with ?zero-lingua closes like the one opened from the bar, with no corner button left behind.
- With Yoast, Rank Math or SEOPress, a post type or taxonomy marked noindex leaves the sitemap and its pages no longer announce hreflang.
- «Switch to <main language>» from the wp-admin notice no longer loses its proposal when the editor reopens.
- Console: opening a scope no longer nudges the tabs beside it, the language card's links have room between them, the AI translate button stays short with its details on a line below, and the language switcher row aligns its icon with the title.
- Switching a post's language no longer refuses posts with an automatic excerpt, and after «Switch» the language notice says the proposal is waiting for your review in the console, with a link to it.
- Yoast SEO: turning the source-language URL prefix on or off now refreshes Yoast's stored URLs, so canonical and og:url no longer keep pointing at the old address (Yoast may offer its «SEO data optimization» afterwards; that is expected).
- Settings explain themselves on demand: each help line sits behind an "i", technical options fold under "advanced", languages can be dragged into order, the language switcher page shows how to place it in your own builder, and clean-up has its own tab.
- The translation bar's card is simpler: the open text gets a thin 1px outline around its words, “Don't translate” and “Lock” are switches, the original and your translation sit in two labelled rows, and the save buttons share one row under the field; “Open that page's translation bar” is now a plain link.
- The Zerø Lingua button in the Bricks builder toolbar now looks and behaves like Bricks' own toolbar buttons (size, icon colour, hover, open state and tooltip), in both the dark and light builder modes.
- WPML import: a text WPML left unchanged from the original no longer overwrites another translation of the same phrase; it is set aside for you to pick ("use this"), and the import and the close list every text now served differently than with WPML.
- WPML import: SEO titles and descriptions that WPML kept on each language's copy of a category or other term (Slim SEO and other term fields) now come across as that language's translation.
- WPML import: a plugin's or theme's plural text translated in WPML String Translation ("3 hours of service") now imports as one correction with its singular and plural forms, so the right form shows in each language.
- The translation bar opens a paragraph whose translation has straight quotes or apostrophes (l'oportunitat) that the page prints curly, in every builder: Gutenberg and classic content as well as Bricks. Before, such a paragraph could not be opened.
- Clearing a translation from the bar now shows the original on the page straight away.
- A translation made only of invisible characters (such as a no-break space) is refused, so a heading can no longer be served blank.
- Reloading or leaving the page with unsaved edits in the translation bar now asks first.
- WPML import: a translation whose WPML copy added a line break the original does not have (a product's short description, for one) is now served instead of the original.
- WPML import: a term's name keeps the translation of its WPML copy, as WPML served it; a different String Translation text for the same words no longer overwrites it and is set aside («use this») and listed among the texts served differently.
- WPML import: menu labels translated in WPML's menu copies now come across as translations. When a label clashes with a different translation of the same words elsewhere on the site, it is kept as an alternative you can pick with "use this" in the panel, and the import report counts it.
- WooCommerce: on a translated page the currency symbol now sits where that language puts it (€21.00 in English, 21,00 € in Spanish), together with the decimal and thousands separators, unless your store places it differently from its own language on purpose.
- Bricks: product and post excerpts written on several lines are now translated in loops and Excerpt elements, keeping their line breaks, instead of showing in the original language.
- Bricks: the Dropdown element's label (a header menu item, for one), its button's aria-label and the multilevel «Back» text are now translated.
- Bricks: rich text (and an alert's text or an accordion's content) is now translated paragraph by paragraph. Each paragraph opens in the translation bar with its bold and links, never as raw HTML. Translations saved or imported from WPML as one block are split by paragraph once after updating; until that background pass ends, such a text shows in the original.
- The translation bar's card has one mode: Esc or its × closes it (asking once if there are unsaved changes), approve sits at the top beside Don't translate and Lock when nothing is unsaved, their explanations show at once on hover or keyboard focus, text that isn't on the page gets the same card with a field to type in, and the admin-bar Ø menu shows each language on one short line with the details on hover.

## [0.10.0] — 2026-10-10

### Before you update
- **Update a staging copy first.** This version changes more than a fix release: removed parts, a new database table, stored data that is migrated once, every post re-collected once after the update (in the background), and a few translated addresses (see below). The testers hear about it before it is published.
- **Two posts, or two categories or tags under the same base, whose titles translate the same get their own translated addresses**: the one that arrives at an address another already serves (newly published or newly translated) takes `-2`, whatever its age, and keeps it when the other is deleted or renamed; of two posts that already shared an address, the older keeps it. They shared one address and it showed the older post, and a draft published later could take the address another page was serving. While a WPML import can still be undone no suffix is kept, so after its close every address answers as WPML served it.
- **`POST /zero-lingua/v1/url-bases` takes only `kinds`**: the pre-0.9 `map` shape and the settings' `map`/`detected` keys are gone. Only an agent or script that still sends `map` is affected.

A lighter, consolidated plugin: fewer files load per visit (the WPML importer only where WPML is), a smaller download, and the fixes below.

### Added
- **A new WPML import**, Zerø Lingua → WPML import: reviews, imports, closes, keeps or undoes a migration from WPML, one step per click, the same steps as `wp zero-lingua wpml`. It loads only while WPML is active or has something left to import; once the import is kept, nothing of it loads.
- **An Etch component link whose address comes from a prop** (for example a partner's website) **can now have a different address per language**: it is a station on the bar, like any other link.

### Changed
- **When a translated category or tag address changes, the old address now redirects to the new one** (301, or 308 for forms), as it already did for pages and posts.
- **A link to a post, page or term that does not exist in a language points straight to where it exists**, instead of to a translated address that redirects there (`zero_lingua/unavailable_redirect` decides both).
- **One hreflang code per language, the short one** (`es`, `ca`, `en`, as Google recommends and WPML printed): the head's alternates, the sitemap, the switcher's links and a translated page's `<html lang>` all say it, where one page said `en-US` in its head and `en` in a hand-made switcher (loop `{item.hreflang}`; `zero_lingua_languages()` hands it out too). Two live variants of one language carry their region (`es-ES`, `es-MX`) and one of them keeps `es` as well; Chinese keeps its region. Settings → URLs & SEO shows each language's codes and sets one by hand (`en-GB` for a site in English for the UK), and the drawer's tables of languages wear each one's full code, so `es` and `es-MX` never share a chip.
- **Lighter to load and to download**: WooCommerce's, Bricks' and SureCookie's code load only where they are, the panel's REST routes only when something asks for them, and no language detector to serve a page (on a site without them, a translated page loads 158 of its files instead of 192; memory about 1 % lower, page time unchanged); the JavaScript and CSS ship minified (the panel's script 1.69 → 0.54 MB, the assets folder 2.2 → 0.8 MB).
- **Fewer database queries with a persistent object cache and on Etch loops**: pages whose footer prints a counter or a date no longer re-scan the whole page on every view, and Etch loops over content types that are edited in wp-admin but not public (testimonials, team members) load their translations in one query.
- **A page is translated when what its visitors see is** (Marco, 0.9.2): its own text and the posts its loops show on their first page, each counted once, on every surface — the panel, the rail, the status filters, the admin-bar chip, the metabox, the CLI and the agents' tools; «translate this page» and «approve this page» include those posts, with the estimate before spending, and an item with nothing to translate says «nothing to translate».
- **Figures with a unit («126 Stk.», «3 kg») no longer count as work** anywhere: they still go to the AI and to «approve» with the rest, and the estimate and the approve button say how many are figures. **The console's «approve N drafts» is «approve N to review» and signs everything not yet approved** — drafts, and what is served unreviewed (a WPML import's, the AI's auto-approved), which no bulk approve reached —, but only the N it showed: what is written after the number was counted waits for a person, and is said. The console opened from wp-admin, and a WPML import's end, land on the pages with texts to review, which have a pill of their own («to review N», beside «current context») to come back from any scope (opened over a page, the console takes that page), where «approve all N to review» asks first (per language, what of it is served already) and approves every scope, no further than it counted. And the bar no longer says «N changed in the original» nor offers «re-translate N»: by content an original never changes under its translation. **A whole scope can now be re-translated with AI** (to apply a grown glossary): in the background, with its estimate first, and leaving as they are the translations that are locked or that a person wrote or approved. On a wide screen the translation bar uses up to three quarters of its width.
- **Undo keeps the last five actions in one card**, on the bar, the lists, the manager and the builder: any of them can be undone, not only the newest, for 30 minutes (it was five, with a countdown), and a line done on a bar names its language and page; one ✕ closes the card, and what an undo did is said in its own words («Undone — Català is live again.», «Undone — 42 translations are drafts again · 1 kept as you changed it.»). An undo never puts a batch back over a correction made since: a row saved, approved, locked, unlocked or removed after the action, in any tab or by anyone, is left as it is and counted as kept; switching a language again takes its line out of the card.
- **The interface speaks your language more closely**: a regional variant (de_CH, de_AT, formal German, es_MX, fr_CA, ca_valencia…) reads its language's translation instead of English, in the panel, wp-admin and the switcher's label; the Spanish and Catalan wording is reviewed by hand (87 strings); the AI queue's lines say WP-cron runs it; and the chip's menu heading is short («languages · this page» / «languages · listed items»).
- **WPML notices point to the import**: while WPML is active, to the import's page. The import's page and its notices speak the plugin's five languages.
- **Nothing updates under an open WPML import**: from the first import step until the import is kept or undone (on a network, any site's), WordPress does not update Zerø Lingua on its own. `wp zero-lingua wpml import` no longer starts a new run while the last one can still be undone: it says to continue it with `--run=<id>`, or to keep or undo it first.
- **wp-admin notices speak plainly**: two short sentences at most, what is happening and what to do, with one small button; the commands for the terminal are in the documentation. The one about scheduled tasks shows only after a day without them, with what to ask your hosting folded inside. The one about translations the update set aside says what they are (a second version of a text) and «Review them» opens the console on the pages that hold them; and the screens say «console» where they said «panel». The language-detection notice now says what it is for, that a scan only lists and changes nothing, and how to undo automatic mode; on the WPML import page, notices sit above the card and the run's report is folded under «Technical details».

### Removed
- **The one-click WPML importer**: its import and «deactivate WPML & finish» buttons and its «move copies to Trash» card; the WPML import page replaces them (`wpml bridge` stays). A site that importer migrated, with copies the card would still have moved, is told so on Zerø Lingua's page, with a link to the import.
- **The link padlock**, which no screen ever showed: a link to a page that exists in one language only already points there (see «Changed»).

### Fixed
- **«+ add language» opens Settings → Languages, and its search now filters.** A custom slug cleared in the console shows the slug the translated title will give; without a licence or an API key the translation bar says what AI translation needs, with a link to where to set it; and a station reached with the bar's arrows says how to type in it («F2 or click to type»); the page's SEO title and description are a «meta N» link on the bar's status line that opens them; a text that appears twice in one card shows one field; and the manager shows a translation's links and emphasis as in its original, not as raw tags.
- **Nothing is served as a blank**: an approved translation with no text shows the original instead (and an empty translation is no longer saved), and with a persistent object cache (Redis) a cached empty answer no longer makes part of a translated page disappear, such as a language selector built with an Etch loop.
- **WooCommerce Product Specifications block: a product's own attribute values now show translated** on translated pages.
- **Bricks breadcrumbs keep their separator as written**, as WooCommerce's already did: it is punctuation, not text to translate.
- **The sitemap lists category, tag and other taxonomy archives** in every language, with their alternates and x-default, after the posts and the post type archives: the terms with posts, of the taxonomies WordPress' own sitemap lists, minus what the SEO plugin marks noindex (Slim SEO, per taxonomy and per term; `zero_lingua/sitemap_include_term` for the rest). Paellas' service areas were in none.
- **A review or comment a visitor wrote in another language is shown as written on the default language's pages**, not translated, while its text is locked or its translation is empty.
- **The HTML layer no longer collects a signed-in member's own page** (an account area at a page's address) **nor a comment awaiting moderation**, which its author sees: neither is listed to translators nor sent to the AI.
- **An order's language, and a WS Form redirect's, comes from the page it was sent from only when that page is this site's** (same host, port and install), not another site's address.
- **The counts tell the truth**: the site name and tagline cards count like every other row (a locked or empty translation no longer reads as translated), the admin-bar chip counts embedded WS Form forms by their texts, and a post that does not exist in a language, or is written in it, no longer shows as needing translation there in the wp-admin filter and `wp zero-lingua status`.
- **Names come in the right language**: the panel names post types in your language, a plugin's too (WooCommerce's «Products»), on every door; and WooCommerce's product, category and tag bases are written in the site's language when an editor who reads another language reaches the site first.
- **AI translation, file imports and the WPML import now apply the same checks as a manual save**: a translation that drops a WS Form variable (`#blog_name`) or an SEO template variable (`%%sep%%`) is refused, and the WPML import keeps the refused text aside instead of serving it.
- **The AI is not paid twice, nor read or announced wrong**: a double click or two tabs asking for the same batch call the model once; a Gemini answer cut short is split and retried like Claude's and OpenAI's, instead of failing with «Could not parse model output»; and an AI run on the open page says it lands live when that page's type is trusted (settings → automation), where it said «needs review».
- **Switching a language to the state it is already in does nothing**: no routes rebuilt, no site-wide cache purge. **And what a request asks the page cache to purge is purged once, at its end** (a WPML undo emptied it three times): the URLs of every batch together, everything when anything asked for everything. On a WooCommerce shop, translating a product refreshes the shop page only while that page is published and the product archive lives at its address, the same rule the head and the sitemap use.
- **A translation is never overwritten or brought back by accident**: under Redis or Memcached an approved one no longer reverts to the old one for a day, the carries never write over one that arrived meanwhile, the AI and the WPML import never write over one that someone saved, approved or locked while they were working (a paragraph is written whole or not at all), an XLIFF/CSV import respects a lock set while it runs, and two administrators editing languages at once no longer undo each other.
- **Text typed in the panel is no longer lost, nor written over someone else's**: ⌘K, «go to» and the manager's language switch warn once about unsaved text, as its back button does; words typed on the bar while a save is on its way stay unsaved until saved; and a save, an emptying or an «approve all» on the bar, the manager or a list row leaves alone a translation someone changed after the screen read it, and says so (saving again writes over it).
- **Background work runs once and stops when told**: «Clear» stops an AI step already out, an overloaded provider is retried instead of stopping the queue, the queue, re-collect pass, scan and migration share one lock (also where the database has no named locks), and one request — not every visitor's — rebuilds the URL rules after a base changes.
- **Changing the source language once content exists says why it is refused**, instead of doing nothing. **A footnote in a translation pasted from Word or Google Docs no longer takes a link's place.**
- **A site migrated from WPML gets what WPML resolved by name, through WooCommerce Multilingual and through gettext**: a string a plugin asks for by its registered name with another text (`icl_t()`, with the bridge on), WooCommerce's endpoints in the default language (`/procesar-pedido/pedido-recibido/`, which an import from WP-CLI dropped), a payment gateway's title stored as WooCommerce's own default («Direct bank transfer» read English in every language; on a site in English too) and an option text WPML's own filter hid from the import (the checkout's privacy text stayed English in Spanish). **A field that is no text keeps its value per language** (an attachment's id: Paellas' menu PDF, one per language, where every language read the Spanish one): the import brings in what WPML translated, and `zero_lingua/per_language_meta` lists more.
- **The WPML import pairs a text whose copy carries a dynamic tag URL-encoded** (`mailto:%7Bmb_email%7D`): it was set aside and the page showed the original; it comes in served unreviewed, as WPML served it. **And, by their length, the paragraphs of a copy that merged or split them** (Paellas' legal pages: 142 of 172; a pair is only taken in a run of three that agrees on its figures and that nothing else nearly fits, the rest stays in the original language): served unreviewed, marked «paired by length» (so says the manager, and «Approve N safe» leaves them to a person) and their pages named.
- **The WPML close sets WPML's term copies apart** (a dropdown built with `get_terms()` listed each service area three times; a copy a post holds, or an attribute an order line names, stays, named in the report), **copies String Translation's own translation files where WordPress reads them** (`languages/wpml/`: without them WooCommerce read English, the checkout's terms line too), **purges the page cache once** its routes are rebuilt, and its last line links the console on the pages holding what came in unreviewed. **What an import left for a person is one sentence** at its end, on the import's page and on Zerø Lingua's own page, which stays once the import is kept: the texts served unreviewed per language (a mark lost, paired by length), the WPML translations set aside per language with `wp zero-lingua set-aside list`, and the product copies the close trashed (a cart filled in another language lost them). **Keeping the import deletes the copies the close set apart** (the page says how many first) and the menu items that pointed at them, in the background, without moving an address they answered or an item a menu shows. The import empties only the object cache's groups it wrote where the cache can (Redis Object Cache; LiteSpeed's still empties whole), and its undo the whole cache, since WPML comes back: docs/WPML-IMPORT.md says what a copy sharing Redis needs.
- **The console's resync says what it found**; the source language's URL prefix can be edited once it is switched on (its region still comes from WordPress → Settings → General, and the row says so); with a status filter on, the scope's count follows it and a line names the filter, with «clear»; and the install-count switch in privacy can be turned off again (it was locked on every site).

## [0.9.1] — 2026-10-02

Fixes and gaps the Paellas migration and the testers found after 0.9.0, and the plugin's own interface in five languages.

### Added
- **The plugin speaks Spanish, Catalan, German, French and Italian**: wp-admin, the panel, REST messages and the switcher's label on served pages, shipped in its own `languages/` (`.l10n.php` and JSON only; German, French and Italian not yet reviewed by a native speaker); the AI queue's messages are said in the reader's language.
- **`wp zero-lingua search-replace <old> <new>`** keeps per-language images and links after moving a site, and a change of the site's address (`home`) is followed by itself, in the background.
- **The WPML import brings other plugins' multilingual options and admin texts** (an `options` step) and serves them in the page's language; `wp zero-lingua wpml unreviewed` lists what WPML served without a mark, and `--serve-drafts` catches up a site migrated with 0.9.0.
- **WS Form: a per-form «Translate Default Values» checkbox**, off by default; a Hidden field's default always stays as written.
- **Bricks global elements and image captions are collected and served translated**, also from the main site's library on a multisite network that shares it; the AI estimate counts media texts apart.
- **`translate="no"`, `notranslate` and `zl-notranslate` reach further**: classic menu items, bodies written without blocks, a few words inside a sentence, a Bricks loop's next pages, raw-html inside an Etch branch and the WPML import's pairing; a served translation keeps the attribute.
- **The term list can show one language**: an «All languages» dropdown above Posts → Categories and every taxonomy's list.
- **A notice names each string an AI run left as it was** (its translation lost a link or emphasis), leads to it and offers «translate again» and «write it by hand».

### Changed
- **Written links follow the page's language beyond the page**: REST answers to the page's own calls, a language's feed, WooCommerce cart fragments, and bare links on a prefixed default language's source pages.
- **The sitemap lists only what may be indexed** (no noindex types, no cart, checkout or account; a 404 and no robots.txt line while search engines are discouraged), and a noindex page prints no hreflang.
- **The shop page announces its own translated address** in hreflang and the switcher, page number kept; so does a paged blog index.
- **The cache purge finds more pages that print a post** (synced patterns, Etch and Bricks components, default Bricks loops, Bricks' Products, older WooCommerce blocks and shortcodes, patterns by slug, Elementor Pro Loop Grid, JetEngine Listing Grid), purges its archives in every language, and its lookup takes up to half the time.
- **Imported WPML texts that had lost a mark are served, marked unreviewed**, as WPML served them, instead of left as drafts, and the import ends saying how many, with a link to them; what the migration writes is signed `wpml`.
- **Less work per request**: WooCommerce's category, tag and attribute names read together, shared paths read only when needed, the written-language notice no longer counted on every admin page, listings with many custom fields, and a file import's gates forgotten once instead of per row.
- **Background work runs on WP-cron, not in your admin pages**: the re-collect, the AI queue and the scan no longer slow wp-admin down; only when cron is silent does a page take two seconds of it, and a notice says so, with the re-collect's progress, the system cron that fixes it and the WP-CLI commands that finish the work now.
- **Etch props**: a default is read where Etch resolves it (the parent's props), a text field's `value` is translated again, and a prop handed into a nested repeater item stays translated.
- **The translation manager and the bar's card edit a paragraph with links or emphasis in the bar's rich field**; a mark of a paragraph built from Etch pieces moves at rest, and «trim the spaces» takes spaces off a mark's edge.
- **Updating purges the page cache once and re-collects existing content in the background** (WP-cron, in batches), so pages already built get the new rows.

### Fixed
- **WPML undo is byte for byte, also after the close**: no fatal, WPML's plugins back where they were, copies, terms and options as the close found them, no routes left in removed languages; the close trashes copies on their rows and forgets their routes, strings, SEO texts and comment cache.
- **The WPML import no longer pairs a shifted block body**, and listed options are translated for page views only, never saved translated.
- **A paragraph with a link and curly quotes is served from its post's row** (also a German site's „ “ and a French site's ‘ ’; « » quotes are not covered), and the 0.8 seam's translations carry over for `the_content` and smiley spellings; a paragraph set to «serve the original» on 0.8 keeps it on its post's row and is no longer sent to the AI, also on sites 0.9.0 already carried, unless someone translated it there since.
- **The link pass's buffer leaves at `shutdown`**, page and feed, before PHP's destructors on sites that remove core's flush.
- **`/es` without the trailing slash, and `/es/page/2` where permalinks end in a slash, redirect to WordPress' spelling** instead of answering a second address; with `/%postname%`, page 2 answers in both forms, as the source page does.
- **A page made the front page in Settings → Reading takes the language root** without a save; WooCommerce endpoints behind a checkout or My Account front page answer translated; WooCommerce's default bases are written in the site's language.
- **Cloudflare is purged from WP-CLI too**; MySQL 8 finds Bricks loop pages on large trees; a lookup the database refuses purges everything.
- **A Bricks element whose translation throws is served as Bricks stored it**, not a 500 for the page.
- **A term's Meta Box fields are collected by their type**: no icon keys, link targets or colours sent to translation.
- **The role swap accepts ACF groups and repeater rows**, and keeps a sentence's `translate="no"` words as written.
- **The AI no longer pays for a string already translated under its old key**, and the identity re-key counts byte-identical copies apart.
- **On a phone the bar's status line no longer clips its piles**, and in the Etch builder the bar's counter follows the arrows onto the SEO rows.

## [0.9.0] — 2026-10-01

A complete multilingual plugin, independent of WPML: what a shop needs is part of the
product, and migrating from WPML is an extra (see `docs/PLAN-WOO-WPML.md`).

### Added
- **Retired ids answer for their content** (DB_VERSION 14). A table of aliases records
  which canonical post or term a retired id stands for — a WPML copy merged into its
  original, for a start — kept flat on write (no chains, no cycles).
  `zero_lingua_canonical_id( $id, 'post'|'term' )` resolves one; an old `?p=`,
  `?page_id=`, `?attachment_id=` or `?cat=` URL whose object is gone answers a 301 to the
  canonical content in the request's language, and `?add-to-cart=` of a retired product
  adds the canonical one. `zero_lingua_default_language()` answers the site's default
  language from any context. A write log table (`zl_write_log`) is created for the
  importer's and the language swap's undo.
- **Every WooCommerce order keeps a language, wherever it is born.** Orders created in
  wp-admin, over the REST API or by `wc_create_order()` are born in the site's default
  language (filter `zero_lingua/order_default_language`); an order from before is never
  stamped on a later save. The order screen has a «Language» selector (HPOS and legacy),
  the orders list a «Set language» bulk action. The block checkout records the page's
  language — its Store API call carries no prefix, so the page sends it in an
  `X-Zero-Lingua-Language` header, with the Referer as fallback. New functions:
  `zero_lingua_order_language()`, `zero_lingua_set_order_language()`,
  `zero_lingua_switch_to_order()`.
- **An order's links in the order's language where nobody is on a page.** From wp-admin,
  cron, the REST API or a gateway callback, the payment, «order received», «view order»
  and cancel links are rebuilt in the order's language; a visitor on a page keeps the
  page's language, an explicit switch keeps the switch's. A gateway's callback URL
  (`wc-api`) never carries a language prefix.
- **Order lines shown in the language being served**: a line's name is its product
  title's translation (a variation's, part by part), a meta label goes through the same
  door as `zero_lingua_text()`, a value is translated only when it is already a row. Only
  output filters: WooCommerce saves the line with its getter, so nothing translated is
  ever written into an order.
- **The merchant's own WooCommerce texts in the buyer's language**: a custom email
  subject, heading or additional content composes translated for each order's language,
  and a payment gateway's title, description and instructions are served translated — the
  instructions (bank transfer, cheque, cash on delivery and gateways built on them) on
  «order received» and in the order's emails, where WooCommerce prints them without a
  filter (WooCommerce 8.5 or later for the page). Collected as site-global rows under a new
  producer bit (`Producer::OPTION`), only for the keys a buyer reads.
- **Migrating from WPML, from a shell, with undo** (`wp zero-lingua wpml plan|import|undo|status|confirm`).
  `plan` is the dry run and writes nothing. `import` writes what it counted, step by step:
  languages, translation memory (approved; a draft when a marker would be lost; never over
  a lock or over a person's or the engine's text; variants set aside), id aliases for the
  merged copies, translated slugs, references to copies in orders and meta, each order's
  language, and a last `close` step that moves the copies to the trash and deactivates WPML.
  Every change is logged before it is made, and `undo --run=<id>` puts it back. String
  Translation comes along (a `strings` step: gettext overrides become corrected texts, strings
  registered by code become group translations, option texts and Meta Box labels reach the
  memory; never a `.mo` file's text; an option text typed in another language with a
  translation into the default language — a payment gateway's title, WooCommerce's privacy
  text — is swapped in, the option taking the default language's text and the old one
  becoming its translation, when both texts read the way WPML labelled them), and so do
  translated URL bases and WooCommerce endpoints (a `bases` step, the default language's included, since WPML served them). The site's own
  language (WPLANG) is set to the default language's locale when its pack is installed, and
  `close` rebuilds every route in a fresh process without WPML (`wp zero-lingua wpml routes`).
  Measured on a copy of a production shop: 426 URLs answer as they did under WPML, and undo
  restores orders and content byte for byte.
- **An optional bridge for code written against WPML's API** (`wp zero-lingua wpml bridge
  on|off|scan`, off by default): WPML's language filters, `wpml_object_id` through the
  aliases, translation groups, `wpml_switch_language`, string filters, `icl_t()`,
  `icl_register_string()`, `ICL_LANGUAGE_CODE`, and `wpml_language` mirrored on orders for
  readers such as automations and exports. It never pretends WPML is installed:
  `ICL_SITEPRESS_VERSION`, `SitePress` and `icl_object_id()` stay undefined. `scan` lists
  the WPML calls in the active theme and plugins and what the bridge does with each.
- **Corrected texts.** Any text a plugin or theme prints through gettext (`__()`, `_x()`,
  `_n()`, `_nx()`) can be corrected per language, the site's default language included,
  with `wp zero-lingua text set|list|delete` or the WPML importer. Outside wp-admin the
  corrections are compiled into a copy of the language pack WordPress loads
  (`wp-content/languages/zero-lingua/`, rebuilt when a correction or the pack changes), or put
  in front of the empty answer WordPress gives a text domain with no pack, so a corrected
  domain costs a gettext call nothing more; a language's corrections load in one query. On a
  copy of Paellas en Casa: under 0.3 ms of a product page and under 0.4 ms of the shop page, where
  filtering each gettext call had cost 13 ms and 52 ms. In wp-admin, and on WordPress 6.5,
  only the corrected text domains are filtered. `zero_lingua_text( $text, $group )` registers
  a string under a group, served from its own translations in any language, the default one
  included.
- **URL bases per kind.** A post type's base, its archive, a taxonomy, the permalink prefix,
  author, search and WooCommerce endpoints are stored and translated separately, so two kinds
  that share a segment can differ. A one-time step rewrites the stored map without changing a
  single URL. The default language's bases can be translated too: WordPress registers the new
  base and the old address answers a permanent redirect (query string kept); Settings → URLs
  counts the URLs that move before saving. WooCommerce endpoints (order-received, order-pay,
  view-order…) are translated per language, with the default language's previous slug kept as a
  301 alias. Nothing changes on a site whose default language is served under a prefix.
- **Content that exists in only some languages.** A post, product, page, term or menu item can
  be limited to «only these» languages, and can say which language its text is written in. In a
  language left out its address answers a 301 to the same content in the default language (or
  its first language), query string kept, and it leaves that language's hreflang, sitemap,
  switcher, listings and menus. Menu items without their own setting follow the page they link
  to. Completeness, the AI queue and set actions no longer count work in those languages. New:
  `zero_lingua_post_languages()` and the `zero_lingua/unavailable_redirect` filter. Sites that
  restrict nothing make no extra queries and render byte-identical pages (DB_VERSION 15).
- **The language each piece of content is written in, said where it is edited** (DB_VERSION 16).
  Saving a post, a product or a term also judges the language its own text is in, after the
  collectors and within a 20 ms budget for the request (what does not fit is left for the scan);
  never on a front-end visit, an autosave, a cron run, an import or WP-CLI, and never on a site
  with one language. The verdict lives in `zl_lang_verdicts`, a derived and disposable table. When
  the text reads as one of the site's OTHER languages with enough confidence, the post box and the
  term form say so and offer three ways out: «Publish it only in English», «It is in Español» (a
  dismissal of that exact text, which survives a rescan) and «Switch to Español and keep English as
  a translation». A language the site does not have is said as information. The posts and terms
  lists carry a tag, the posts list a «Written in another language» filter, and
  `wp zero-lingua language scan|list|only|dismiss` does from a shell what the notice does on
  screen. Automatic mode is off on every install, new or upgraded: a one-time notice offers it
  once the site has a second language, and an administrator turns it on or off in the panel's
  «Written language» scope.
- **Role swap: content written in another language becomes the default language's, and keeps its
  own text as that language's translation.** `wp zero-lingua language swap <id> --from=<lang>`
  plans a post unit by unit — title, excerpt, a classic body (a WooCommerce description is one) and
  Gutenberg blocks — and proposes each default-language text from the memory, from an AI draft, or
  from `--texts` («I'll write it myself»). With every text in hand it rewrites the document itself,
  which nothing in this plugin did before: in source context, through `wp_update_post` so
  WordPress keeps its revision, with the written bytes verified after the save. The post's own text
  becomes the translation in the language it was written in (approved and locked), the translations
  it already had are copied onto the new texts, a published address is never changed, and the page
  cache is purged. A post that owns text where the swap does not write yet (SEO, custom fields,
  product attributes, a Bricks tree, Etch blocks) is refused whole, with the surfaces named: never
  half a page in two languages. Every change is logged first, so
  `wp zero-lingua language swap-undo --run=<id>` puts the document, the meta and the memory back
  while the post is still what the swap left.
- **The AI as the last word on which language a content is written in, and a quality guard on what
  it writes back.** When the alphabet, the n-grams and the site's own profile cannot settle a
  language, the configured engine is asked one question — from the AI queue, never in a visit or a
  save. At most 1 500 characters of the sample and the candidate codes leave the site: no site
  brief, no glossary, no title, no URL. The answer must be one of those codes with a confidence, or
  it is no opinion at all. One question per object, deduplicated by a fingerprint of the content,
  under the queue's existing budget and counted in the month's meter. Claude, OpenAI and Gemini can
  be asked; DeepL only translates and is refused out loud rather than quietly replaced. Beside it,
  any AI translation of 200 letters or more that still reads as the site's own language is refused
  as untranslated and stored nowhere, except between neighbours (es/ca, en/en-GB), where no
  detector can tell the two apart.
- **The role swap reaches four more surfaces, and a term swaps as its own object.** A post's
  custom fields swap where the stored value IS the text, read and written through the very walk
  the collector uses. Its SEO title and description swap wherever a per-post field holds the
  template itself (this plugin's own, Yoast's, Rank Math's, SEOPress's), with `%%variables%%`
  carried across exactly; Slim SEO, Bricks page settings and an empty SEOPress key keep
  refusing, by name. A product's custom attributes swap back into their own storage with the
  array keys untouched, on a product with no variations. And a term swaps with the same plan,
  write log, memory rules and undo as a post: its name, its description and its own fields,
  its published address never moving.
- **The role swap writes Meta Box groups and clones, Slim SEO and Bricks page settings, and
  leaves alone what has no language.** A Meta Box text inside a group, a clone or a group kept
  one row per clone is written into the very row Meta Box stored, by that row's old value, and
  undone the same way; rows that repeat refuse instead. Slim SEO's `slim_seo` row and Bricks'
  `_bricks_page_settings` are written whole, with only the texts the post owns as SEO swapped.
  A choice's key and label, what an attachment field expands into (file names, MIME types, the
  attachment's own title and alt), related objects, numbers and dates are no language of the
  post: they are neither written nor a reason to refuse, and the plan counts them apart. On the
  copy of Paellas en Casa, services 3/3, menus 4/4 and locations 3/3 can now swap (0 of 10 before).
- **A Bricks component or template on a page no longer stops the role swap** (Marco's decision).
  The page swaps what it owns, and the plan names each component it shows — its text, how many
  published pages place it, and the language it reads as, or «unknown» — and each template, which
  swaps on its own. On the copy of Paellas en Casa every page can now swap (9 of 9).
- **The panel's «Written language» scope.** What the detector found across the whole site, in
  one place: the posts, products and terms whose own text reads as a language other than the
  main one, grouped by that language, with how sure the detector is. Each row carries the same
  two decisions the post box has, behind the capability WordPress asks for that object rather
  than an administrator-only wall. Where the role swap is possible, «Switch to…» shows the whole
  proposal first — every text, what it would say, and whether that came from the memory, an AI
  draft or a hand — and applying it is a second, explicit press through the swap's own command,
  so the undo is the same one. The scope also shows the scan's state, with «Scan now» running in
  the background, the switch that turns automatic mode on and off, and a «Done without you» list
  of what automatic mode switched, each with its undo. A site with one language does not get the
  scope, and a panel that never opens it costs no query.
- **The role swap reaches both builders.** Etch documents (text, composed paragraphs, component
  instance props) and Bricks trees swap, written back through the same path the render applier
  uses. Both refuse the page whole, by name, when it shows text that belongs to something else:
  an Etch component's property default, a Bricks component carrying its own sentence, a
  `template` element pulling in another post's tree, or a Bricks page below the 2.4 floor.
  Identity is proved before a byte moves, against both conventions a document can be stored in —
  WordPress' serializer, and the same serializer plus the step Etch takes after it, which is what
  keeps a `var(--brand)` inside an attribute from being rewritten. After a Bricks swap the plugin
  runs what a Bricks save runs, so the page's CSS file and filter index match the text that is
  actually there.
- **Measured on a copy of a real shop** (2026-09-17): the whole WPML migration passes end to end as a
  check of its own (`tests/wpml-import-check.sh`), the written-language thresholds were calibrated
  against 326 samples WPML itself had labelled, and the role swap was run on a real post and undone.
- **Which language content is written in** (`wp zero-lingua language detect`, measuring
  only: it writes nothing yet). The alphabet decides where it can, an n-gram engine
  (ELD, vendored) reads the rest, and the site's own profile of each language — learned
  from its memory — is the second opinion close languages such as Spanish and Catalan
  need before the verdict is trusted.
- **A rewrite endpoint behind a translated slug resolves**: `/en/<checkout>/order-pay/123/`
  and any `add_rewrite_endpoint()` registered on the site ride the translated page's route
  instead of 404-ing.
- **The theme & plugin texts editor** (Zerø Lingua → Theme & plugin texts). Every text a theme,
  a plugin or WordPress prints, per language: what its language pack says, the site's
  correction, filters (untranslated, to review, corrected, from the pack) and search. «Scan the
  code» lists every text a plugin or theme passes to a translation function, the ones no page
  has printed yet included — PHP through the tokenizer, JavaScript through `wp.i18n`, literals
  only — so a plugin with no language pack can be translated whole (WooCommerce: 4,474 files,
  11,223 texts in 0.6 s). «Translate untranslated with AI» queues a job on the same queue,
  budget and stops as the rest: English is the source, an answer that loses a printf placeholder
  is not written, a plural is written in the language's forms, and the automation setting
  decides whether it lands approved or as a draft. `.po` export and import: an import writes only
  what differs from the pack. Its own page, script and stylesheet; nothing new on the front end.
- **Language switcher: query parameters kept on switch** (`/switcher-query` setting; the WPML
  importer copies WPML's list), a `zero_lingua/switcher/items` filter, `translate="no"` on the
  whole group, and the WPML bridge answers `wpml_add_language_selector` with this switcher.
- **The WPML importer replaces WPML's language selectors** (a `switchers` step before `close`):
  WPML switcher elements in Bricks, its shortcode and block in content, and its widget, each
  changed for this plugin's switcher, with undo. What it cannot replace is listed.
- **The WPML importer writes Meta Box definition labels**: a post type's, taxonomy's or field
  group's label that WPML showed in the default language is written into the definition (post
  type names in the menu, archive titles), with undo. And an option text with no default-language
  translation of its own borrows the one WPML kept for the same words in the same context (a
  payment gateway's description registered twice).
- **More public API**: `zero_lingua_get_translation()` takes a group, `zero_lingua_set_order_language()`
  can skip the save, `zero_lingua_order_item_name()`, `zero_lingua_post_title()`, and a
  `zero_lingua/loaded` action once the plugin's services exist. The admin bar lists a post's
  languages.
- **«Show on this page» from the manager opened by the bar.** In that corner window, clicking
  a row's original scrolls the page to where those words are, clear of the window, and frames them for three seconds in a
  layer of its own (never on the page's own elements). It finds text, markup paragraphs, alt
  texts and link or image URLs (a resized image included); words inside a closed «details» are
  pointed at through its summary; an SEO row or a text not drawn right now says so instead.
  There the rows no longer carry the ⬈ «view on page», which opened the same page in a new tab.
- **Six decisions a site owner could only make in code now have a switch** (one autoloaded
  row, `zl_site_options`; each filter keeps the last word and a wp-config constant still wins
  where one exists): sending the AI queue as Anthropic Message Batches, at half the price
  (Settings → AI, Claude only; was `zero_lingua/ai_batch`); loading the panel's typeface from
  Google Fonts (Settings → license & privacy; was `zero_lingua/load_builder_fonts`); the
  anonymous install count (same page; was `ZERO_LINGUA_UPDATE_STATS` only); translating
  WordPress' own blocks — auto, always or off (Settings → content; was
  `zero_lingua/translate_core_blocks`, and forcing it arms a re-collect pass); treating reviews
  and comments as visitor content, and more elements the HTML layer leaves alone (Settings →
  content; were `zero_lingua/html_seam_visitor_content` and `zero_lingua/html_seam_exclusions`).
  Settings → URLs & SEO shows the sitemap's address.
- **The page's language as a condition, outside any loop.** Etch: `{options.zeroLingua.current}`
  (the language the page is served in) and `{options.zeroLingua.default}` sit beside the list,
  so an Etch condition reads `options.zeroLingua.current == "en"`; in the builder `current` is
  the default language. Bricks: an element condition *Zerø Lingua → Language*, *is* / *is not*
  a language. The condition chooses what a language shows: text inside the branch is still
  source-language text, collected and translated into every language like the rest. And the
  language list is built once a request, however many switchers ask for it, and from Etch 1.6.6
  only on a page that reads it, not on every Etch page.
- **Reasoning effort** (Settings → AI, under the two models): one select, «auto» by default. On auto the AI
  queue's work (its translations, its Message Batches, its language questions and the theme & plugin texts
  job) and the drafts nobody waits for (the automatic role swap, visitors' texts into the default language)
  ask for low effort, and what a person translates asks for medium; a chosen level (low, medium, high)
  applies to all of them. High takes several times longer than low and costs several times more, as the
  setting says, and a request sent at high waits up to three minutes for its answer instead of one; in a
  run from the panel, one at high that still runs out of time stops the run with the reason instead of
  being asked again. It is sent as `output_config.effort` to the Claude models that take it (Opus 4.5,
  Opus/Sonnet 4.6 and later, every Opus/Sonnet/Fable 5.x) and as `reasoning_effort` to OpenAI's reasoning
  models (GPT-5/6 and the o-series); a model asked to reason no longer receives the `temperature` it
  refuses. Auto never raises a model above its own default: GPT-5.1, 5.2 and 5.4, which do not reason
  unless asked, keep the request they always had and get an effort only when a level is chosen. Every other
  model's request (Claude models outside that list, gpt-4o, gpt-4.1, Gemini, DeepL, local engines) is
  unchanged.

### Changed
- **The theme's text no longer belongs to whichever page showed it first.** A line the HTML
  seam hung on one post that another post's page also shows (a share button, a comment form's
  labels, a footer line, «Add to cart» on a related product) is the site's from that render
  on, and leaves that post's list and its pending count; a text any other collector produces
  (another post's document, an attachment, a Bricks template) is that collector's to place,
  not the seam's. No translation, lock or approval moves: they are kept by text. Every site
  re-collects once after updating (claim shape 5). On the copy of Paellas en Casa: 261 rows
  became the site's on the first crawl, and the role swap reaches 84 of 85 products and every
  FAQ (78 and 11 before). A singular source render whose page carries such rows pays one more
  query, measured at 0.4–0.7 ms.
- **The plugin is licensed GPL-3.0-or-later** (was GPL-2.0-or-later), because it now
  ships ELD, whose Apache-2.0 licence is compatible with GPLv3 and not with GPLv2.
- **Corrected texts load only the domain a page asks for.** The index of corrected texts is split:
  a small autoloaded summary (which domains and groups have corrections, and a stamp per
  domain and language) and one non-autoloaded row per domain, read only when that domain loads.
  The compiled file is keyed by the stamp, so a correction reaches the front end without a
  sweep. Upgraded in place (`zl_text_index_v2`); a legacy index is read until then.
- **The settings drawer, redesigned as a whole.** The tabs are a column on the drawer's left in
  four groups — site (languages · URLs & SEO · language switcher), translation (AI · style
  guide · content · automation), data (import / export), account (license & privacy · agents &
  CLI) — and a `<select>` when the drawer is narrow; the drawer is wider. One close (a real
  button, reachable by keyboard); every dropdown shows a chevron; a page opens at its top. One
  way to save: switches and selects save on their own and the head says «saved»; a form of text
  fields (AI, style guide, URL bases) raises a «unsaved changes · discard · save» bar, and
  leaving it asks first, in the panel's own dialog. Switches are `role="switch"` and answer the
  keyboard. Per page: languages carries the source's prefix switch on its row, a visitors
  switch, a «download» for a missing WordPress pack and «remove» behind ⋯ (taking a language
  offline can be undone for five minutes); URLs & SEO puts x-default and the sitemap together
  and the URL bases in one table with a column per language; the language switcher has its own
  page (the rail's row opens it); AI orders provider → key and its test → models (one dropdown
  each, «other…» for a typed id) → advanced, with the month's usage and the work queue; the
  style guide joins the site brief, the register per language and the glossary — as a table,
  with «edit as text» for the lines it is stored as; content holds the whole HTML layer;
  automation asks one question with three answers (review everything · some content types ·
  everywhere); import / export sets the two side by side, folds the clean-up list and ends with
  the uninstall switch; license shows its state as a card; agents shows one host at a time and
  the WP-CLI commands. Every message that names a tab says the new name, and `?zl_settings=`
  still accepts the old ones.
- **The console's scope bar, its type and its phone layout.** What belongs to the site — terms,
  menus, forms, strings, site identity, written language — is one «site» dropdown in the scope
  bar, which says how many scopes it holds, takes the name and count of the one that is open
  and marks it in its menu; the bar fades the edge past which there are more scopes, instead of
  cutting the last one. The panel's text weighs the same wherever it opens (it was lighter on
  the front end than in the builder). On a phone the rows show the name above a row of language
  chips instead of a column of them, the translation manager's head takes two rows (the title
  with its tools, the numbers with «approve all») and its window sits centred, and the language
  switcher card is as wide as its longest design. On themes that force the line height of every
  text box (Bricks), the manager's and the drawer's text boxes keep their own, and on a narrow
  screen the style guide's per-language rows stack instead of pushing the drawer sideways.
- **The console on a phone, and the switcher's designs.** On a phone the console's side column
  folds to one line — the source language and how many languages there are — until tapped, the
  translation manager's head leaves out «translating from…», and in the settings drawer the URL
  bases and the glossary show one card per row instead of a table that scrolled sideways, the
  MCP command wraps with its copy button under it, and the WP-CLI list puts each command above
  what it does. The language switcher's design menu lists short names (list, dropdown, toggle,
  floating) with what the chosen one does written under it. The scope bar's dropdown is now
  «site-wide», and the open scope, the open settings tab and titles are one step bolder than
  the rest of the text.
- **The folded console says when it is filtered, and the switcher block and Bricks element name
  their designs short.** On a phone, the console's folded side column adds «· filtered» while a
  language column is hidden or a status filter is on, and drops it the moment neither is; it
  also names the languages visitors cannot see yet («· de not live», or how many past two). In
  the Language Switcher block's settings and in the Bricks element, the design menu lists the
  short names (list, dropdown, toggle, floating): the block says what the chosen design does
  under the menu, and the Bricks element says what each one does in the control's description.
- **The translating bar shows its keys where they are used.** «Original» wears ⌥ (Alt
  elsewhere) at all times, since holding it is the fastest way to compare, and its other
  position now reads «Translation» instead of repeating the language's name beside the
  language menu. Save wears ⌘S / Ctrl+S, the navigator's arrows answer **J / K** (next /
  previous place to translate, never while typing), the language arrows' tooltips name
  ⌥← / ⌥→, the station line's names F2, and **?** opens Help, which now lists every key the
  page answers under the marks — or, on a touch screen, the gestures of «Original». Keys are
  spelled for the keyboard in use (⌥↓ on a Mac, Alt+↓ elsewhere; «Esc» everywhere). A page-wide
  hold says «let go of ⌥ to return»; with nothing open, the navigator shows how many places are
  left («–/8») instead of an empty seat; and the folded bar says what is left and ⌥↑.
- **Escape no longer closes the translating bar.** It still closes what is open, one layer at a
  time — a card, the editor, the station — and stops there: a press or two of habit used to put
  the translator out of the bar. Leaving is the ×.
- **Lighter on every request, and flat as a site grows** (`docs/PERF-ESTABILIDAD.md`, measured on a
  clone of the dev site). Queries of ours per page: source 8.3 → 2.1, translated 18.4 → 12.5.
  Writes on a translated GET: 38 in 30 pages → 0 (core's per-block CSS cache is kept per
  language instead of rewritten on every language switch). Served HTML byte-identical. What used
  to grow with the page or the site is now flat:
  - loops past 100 posts;
  - sites past 1,000 routes per language;
  - archives, menus, images, components, related products, order lines, payment gateways and Bricks popups;
  - hand-written links;
  - the editor's lists (Pages 65 → 50 ms, the hub pill 42 → 27 ms, `/search` 44 → 32 ms);
  - saving a string many posts share (665 → 9 queries).
- **Nothing rewritten that did not change.** The block editor's second `save_post`, a
  WooCommerce stock change, listing terms, SEOPress templates on every admin page and a term
  save that moves no route now write nothing.
- **A failed schema update is retried from wp-admin and cron only**, never on a visitor's
  request, and wp-admin names the probe that failed. An activation does not stamp a schema
  whose tables were not created.
- **Locks are named per database and table prefix**: two installs in one database (a staging
  clone) no longer block each other.
- **The AI queue** waits out a 429 for every runner, does not run inside admin-ajax, does not
  duplicate a post's jobs, and meters a landed batch once. A CLI drain purges page caches
  step by step. The automatic role swap runs on cron, not inside a person's save.

### Fixed
- **A customer email sent by calling `trigger()` directly** — a plugin's «resend», a custom
  order status, a script, the customer invoice («send the payment link») — is composed in the
  order's language, not the site's. The order reaches the email just before it is written
  (`woocommerce_email_recipient_<id>`, asked by both of WooCommerce's send paths), and the
  language is switched there; emails sent through WooCommerce's own dispatch were already right.
- The role swap and its undo no longer lose a backslash stored in a meta value (a Bricks tree's
  code, a text): WordPress unslashes what `update_post_meta()` is handed, and the swap now
  slashes it first. And a Meta Box or ACF choice kept as a plain meta row is never rewritten by
  a swap — its key would have been translated where the key belongs.
- The HTML seam no longer collects on a WooCommerce page that prints one buyer's data
  (checkout, «order received», «pay for order», My Account): two reloads of «order
  received» could turn a buyer's name and address into memory rows.
- **A page's counters no longer count what visitors wrote, or what the page stopped showing.**
  The HTML layer collected review widgets and comments as the page's text — on a real shop,
  170 of the home page's 173 «untranslated» texts were Google reviews a carousel shows at
  random — and host names and cookie names a cookie banner lists. **What visitors wrote is
  now told apart and translated:** the body of each review and comment (WordPress' comment
  lists, WooCommerce reviews, the block template, WP Social Ninja, Trustindex, Site Reviews,
  and any markup schema.org marks as a review or comment) is stored site-wide, counted by no
  page, its language detected one by one, and the AI translates it into every other
  language of the site, the default one included — a German review is read in Spanish,
  English and Catalan; a Catalan one stays as written only on the Catalan pages
  (`Seam\VisitorContent`). Under each one served translated, «Automatic translation · See
  original (language)» in the page's language opens the original, marked with its own `lang`
  — or «see original» alone, or nothing, as Settings → HTML layer says — with the least CSS
  that works (no colour, no typeface, every rule at specificity zero, so the theme's own
  styles carry it) (`Seam\SeeOriginal`, filters `zero_lingua/visitor_see_original`,
  `…_label`, `…_html`)
  (`zero_lingua/html_seam_visitor_content`
  false treats them as the page's text). The name, the date and the «Reply» link are left
  alone. Host names and
  identifiers are not collected. A daily sweep on WP-cron reads each page again — a request
  marked as its own, on which the HTML layer stands down — and lets go of the rows only the
  HTML layer produced, nobody translated, and the page has not shown for two passes in a row;
  it also learns, from the page's own gettext calls, the plugin templates whose filled-in
  copies it had collected one by one (`checkbox for %s`, `Add to cart: “%s”`), removes them
  once a template has three copies, and stops collecting them — the template is translated
  once in the texts editor. The first sweep after updating cleans what earlier versions
  collected; a translated, drafted or locked row is never touched. Settings → automation says
  what the last clean-up did, and warns when the site could not read its own pages.
- **The translation manager opened from the bar says how to close it.** Its first button is a
  × named «Close — back to the translation bar» (it was a ‹ named «Back», which read as a step
  inside the manager), and on the served page the console's own button is a × named «Close»
  instead of «Back to builder». The console opened after closing the manager no longer shows
  the manager still drawn full screen over it. Over the builder, the overlay's × is named
  «Stop translating», as the bar's is. In the bar's language menu, «as reference» is always in
  its seat instead of appearing only on hover — so it can be found, and used on a touch screen.
- **An archive's translation bar no longer offers the translation manager.** A post type
  archive, a category or a search page has no post of its own, and «Manager» opened the
  corner window empty — with no way to close it. The door is not shown there, and a row that
  leads to the list says the page has nothing of its own in it instead.
- **The WPML import no longer brings translations HTML-encoded where their source is not**
  («Workshops &amp; Teambuildings» for «Workshops & Teambuildings», «&Agrave;rees de servei»).
  Such a text could not be found, and so not translated, from the translation bar. The same
  holds for the text corrections and group translations the import writes. Running the
  import again corrects the rows an earlier run wrote. The references for «<» and «>» are
  kept, so no markup appears that the source did not have.
- **Importing a CSV works again from the panel.** The CSV's language select shared its class
  with the language cell of every export row, which comes first, so the import read a row
  instead of the select and always asked to «Pick a CSV target language». Choosing a file now
  also says what it holds (format, how many translations, its language when the file names it)
  before anything is imported.
- **The panel looks the same on any theme.** On sites whose theme resets buttons and form
  fields (Bricks, and any theme without Etch's reset), the panel's own controls took the
  theme's values wherever the panel did not state its own: the link-style buttons of settings
  («formality & tone per language →», «source prefix & x-default →», «test connection», «set it
  in engine →») drew as white boxes with black text, every field of the settings drawer grew
  half again as tall, «+ add language» lost its centre, and the page's letter-spacing leaked
  into the panel's text. The panel now carries the base it was designed under, for every
  button, field, select and label of the console, the manager and the bar. The scope title
  no longer breaks the «12 linked pages ✕» chip or «11 items · 2 languages» onto two lines
  inside themselves — the title bar, the manager's head and its filter pills wrap between
  their pieces — and on a phone the console no longer runs past the screen edge (a focused
  button could slide it sideways out of reach). Folding row names that do not fit end in «…»
  instead of being cut mid-letter, a settings tab opens at its top instead of at the previous
  tab's scroll, the exchange tab's «download memory» button is no longer underlined, and the
  language switcher card's design menu no longer draws its arrow over the option's last word.
- **«N linked pages» opens N pages.** On a translated page, the bar's «9 linked pages» could
  open a list of 8: the button counted every page it could resolve from the page's links,
  drafts, private pages and media included, while the list only shows published pages. The
  button now counts exactly what the list shows, so the number, the chip, the list and
  «approve» / «translate» over it are one set; the card of a link to a private or unpublished
  page still says what that page owes. And a link to a category or other taxonomy archive
  under a translated base (`/ca/area-de-servei/eivissa/`) is no longer mistaken for an image
  whose slug happens to match the term's.
- **The language menu's «as reference» works from the keyboard.** It was a clickable span
  inside the row's button — invalid HTML, deaf to Enter and Space, and dead on a disabled row;
  it is now a button beside the row, and «remove» a button too. Screen readers no longer hear
  the approve button's name change as the focus moves (its key badge is hidden from them; the
  keys are its `aria-keyshortcuts`).
- **A link a theme stretches wide is framed around its words.** A header link laid out as a
  wide box with its text flush right drew the open station's frame across the neighbouring
  language switcher.
- **Three crashes**: an empty or missing `zl_languages` took the whole site down (a 502, PHP
  recursion); a malformed language row gave a 500 everywhere, wp-admin included; a malformed
  URL-bases rule logged a warning on every request.
- **Translated URLs that 404'd**:
  - a published post whose translated path an older draft shared;
  - a category and a tag with the same translated slug;
  - a post trashed in bulk and restored.
  A form POSTed to a retired or mis-cased address keeps its body (308, not 301).
- **Races**: the AI no longer overwrites a translation, approval or lock a person saved while
  the model answered. The spend meter, the corrected-texts index, the written-language scan's
  queue and the slot/link gates no longer lose another request's write. Approving from a card
  publishes the text the card showed.
- **Privacy**: the buyer's address on the classic cart page is no longer learned as site text.
  Search terms a theme repeats are no longer collected.
- A block, title, menu or term that fails to translate is served in the source language
  instead of a 500. A theme's `html_seam_exclusions` filter now takes effect. The HTML layer
  works on sites that remove `wp_ob_end_flush_all`. Product names in the AJAX cart fragments
  are translated, and each language keeps its own fragments. The editor payload never waits on
  the licence server. `/search` shows the real counts of loops, menus and site strings.
- **With Redis Object Cache, untranslated text no longer comes out empty on translated pages.** Without a serializer, Redis gave a cached «no translation» back as an empty string. The next view lost its headings, cards and menu labels, and a language switcher built as an Etch loop lost its links; flushing the cache did not help. A miss is now cached in a form every object cache returns unchanged.
- With the same Redis, a post with no translated address no longer links to the language's home page (switcher, hreflang, internal links and the old-slug redirect), and a term with none no longer counts as having one.
- Rolling back to 0.8, or running two versions on one persistent object cache (Redis, Memcached, APCu), no longer serves cached misses as empty texts or links posts and terms without a route to `/<prefix>/Array`: the translation memory now caches under the `zl_tm2` group and routes under new keys, so neither version reads what the other cached. The first views after updating fill these caches again, once.
- After updating from 0.8 on Redis Object Cache without a serializer, the empty texts and front-page links that 0.8 left in the cache are gone from the first request, with no wp-admin visit or upgrade step needed.
- **AI translation with a Claude model that thinks** (Opus 5, and Sonnet 5, the default for the queue) no longer fails with «The engine could not translate this.» on every string the model reasoned about. The answer is read from the response's text block, not from its first block, which holds the reasoning. This fixes queued jobs, the language questions and Message Batches, and it is why articles came back half translated.
- An AI answer that Claude cut at `max_tokens`, or that the model declined, now gives its own reason (the text is too long for one request, or the engine declined it) instead of the generic «The engine could not translate this.». This covers live calls and Message Batches, and the call is still counted against the month's budget.
- A batch of strings too long for one AI answer (cut at `max_tokens`) is sent again in halves, down to one string, instead of failing whole with nothing written. Only a single string that still does not fit is reported, with its own reason.
- **The AI queue no longer stops on one string the engine cannot answer** (declined, cut short, or not the JSON asked for). That string is set aside and named with the reason in the panel's queue box and in `wp zero-lingua status`, and the rest is translated. Two in a row still stop the queue, but a resume no longer pays again for the strings already set aside.
- A language question in the AI queue whose answer was cut short or declined no longer stops the queue, and the translations waiting behind it go on.
- While the AI queue cuts a step down to the string it cannot answer, every step is still one request. A wp-admin page never waits on several answers, and a cron run never reaches its time limit inside one step.
- A theme or plugin texts job no longer loses texts it never asked about: when one text still did not fit in an answer after its batch was split, the draft stopped there and the step counted the rest as skipped and deleted the job (4 texts → 1 written, 3 lost). The texts after it are now asked (3 written, 1 skipped), and whatever a draft stops short of stays on the job for the next step. The role swap's drafts also go on past such a text.
- A theme or plugin text the AI engine declines, cuts short or answers with something unreadable no longer stops the whole queue, and «Resume» no longer pays for the same texts again: the step is split across the next steps down to that one text, which is skipped and named with the reason in the queue status (panel and `wp zero-lingua status`), and the other texts are written. Two such texts in a row still stop the queue, and a resume carries on without them.
- Translating with AI from the panel or the selector no longer stops at a string that is too long for one answer: after the batch is split, the strings behind that one are still asked and written (4 strings with the 2nd too long → 3 translated instead of 1), and the run still says why that one was not translated. Two such strings in a row still stop the run.
- The list of strings the AI queue set aside (the start of each text and the engine's words) is shown only to administrators, who can resume or clear the queue, and in `wp zero-lingua status`. Editors, authors and contributors still see how many were skipped, but can no longer read text from drafts or private posts they cannot open.
- **Requests to OpenAI's GPT-5, GPT-5.5 and o-series models no longer fail with a 400 on `temperature`.** Every OpenAI request carried `temperature: 0.2`, which these reasoning models refuse («'temperature' does not support 0.2 with this model», measured on gpt-5.5), so a site set to one of them could not translate at all. They are no longer sent a temperature; gpt-4o, gpt-4.1 and the other models keep the request they had.
- **An AI account out of credit or quota says so, and the AI queue stops at once.** Anthropic's «credit balance is too low» read as «The engine answered with an error.», OpenAI's `insufficient_quota` was waited out three times as a rate limit, and DeepL's 456 (the character quota used up) was a generic error. Each now says the account has no credit or quota left and to top it up with the provider, the theme & plugin texts job included, and the queue stops on its first step with every string kept for a resume and none set aside. A publish, a page's render or a visitor's text queued meanwhile no longer clears that stop; «Resume», or a run a person starts, does. Gemini's 429 quota errors are still waited out as rate limits.
- An OpenAI answer cut at its length limit is sent again in halves, as Claude's is, instead of failing whole with «Could not parse model output», unless it opens with every translation asked, in order (a local model that keeps talking after it). One that opens with the request repeated back is sent again all the same, and so is one whose every translation is the text as it was. One its content filter stopped says the engine declined it.
- A theme or plugin texts job whose language was removed from the site before its turn stops saying so, instead of «The engine could not translate this.».
- Screen readers name the provider and model selects in Settings → AI; they announced only the option picked.
- **A language switcher built by hand keeps each link in its own language.** The served-links pass no longer rewrites a link to the page on screen, in any of its languages. An Etch loop over `{options.zeroLingua.languages}` without `hreflang` no longer sends its source-language link back to the language being read. Where the switcher lists other addresses than the one being read (a search, a post's page 2, an endpoint), those links are still localized.
- A hand-written link to a slug under a post type's base that is no post of that type (a route of the site's own, such as a job-offer detail page) is served as written, instead of under the language prefix where it answered 404. Archives and their pages, and author, search, term and date links, are still localized.
- **A post written in the block editor is translated on an Etch site.** Under «auto», WordPress'
  own blocks were off wherever Etch is installed, so the body of a post printed through
  `core/post-content` was never collected or counted and was served in the source language,
  while the post read «translated» on its title alone. «Auto» now translates core blocks in a
  post body that holds no Etch block. Etch documents and block templates are unchanged,
  existing posts are collected once by the re-collect pass, and Settings → content says
  «auto — on, except in pages built with Etch».
- On a site with Etch, the excerpt WordPress generates for a post written in the block editor is now in the page's language, like the body it is cut from. This covers the plugin's own meta description and og:description when no SEO description is set, and the Post Excerpt block. An SEO plugin that renders the body by itself (Slim SEO's automatic description) still reads it in the source language.
- On a site with Etch, a synced pattern written in the block editor is translated wherever it is printed: a template, a template part or a page built with Etch, not only inside a post. The page that prints it lists it as a component in the panel and in «translate this page».
- Settings → content now says what «auto» does on the install. On WordPress 6.5–6.7, where WordPress' own blocks are not translated, it reads «auto — off, needs WordPress 6.8» instead of promising they are.
- When WordPress' own blocks are left on «auto», updating WordPress to 6.8 or installing or removing Etch now re-collects the site's posts once. A post body that starts being translated is listed and counted without saving each post.
- **A page's own REST or admin-ajax call speaks the page's language.** This covers Oh My Etch's facets, a «load more» or a filter. Before, an unprefixed call made by a page of the site in a live language answered in the source language. Now it takes that page's language from its `Referer`, never from wp-admin, a builder or another site, and answers with `Vary: Referer`. Bricks' own `bricks/v1`, the Store API and the plugin's own panel are unchanged.
- A page's own REST or `admin-ajax.php` call (Oh My Etch's facets, a «load more», a filter) now also loads WordPress' own strings (core, theme, plugins) in the page's language for a signed-in visitor whose profile names another language. Before, those strings came back in the profile's language around the page's content.
- HTML layer: when the candidate store is full (300), each page view now lets the oldest waiting first sighting go to make room for one new text, instead of turning every new text away. Text that only one URL prints (list items and bold lines on job-offer pages) now becomes translatable, and a cache preloader walking the sitemap still turns text into rows instead of pushing each text out before its second sighting.
- **«last found something to translate» means something got in.** The HTML layer's status in Settings, and auto's «last useful», lit up whenever a source page offered new text, even when the candidate store turned all of it away. It now lights up only when a first sighting is stored, a row is made or a visitor's text is collected.
- **The panel's rescan says which document it refused, and why.** `/resync` answered WordPress' bare «Sorry, you are not allowed to do that.» to any id the builder sent that was not an editable post; one administrator saw it on every rescan. A revision or an autosave now rescans its post. A retired id (a WPML copy merged into its original) whose post is gone rescans the original. Anything else is refused by id: no document (400), no post with that id (404), or a post WordPress will not let you edit, named with its post type (still a 403). Nothing `edit_post` refuses is ever rescanned.
- **The builder's rescan (↻) no longer answers a bare «Sorry, you are not allowed to do that.»** An id the builder sends that is a revision now rescans its page, and a retired id (a WPML copy merged into its original) rescans the original. Any other refusal says which document and why: no document sent (400), a deleted post (404), or a post you may not edit, with its post type (403). Only an administrator, or someone who may read that document, is told that much. Anyone else gets a single 403 that repeats the id they sent, so a refusal never reveals whether a post exists.
- **A queue step longer than the AI engine's timeout no longer stops the queue for good.** Once its retries are spent, a step the engine received but did not answer in time is split across the next steps, each piece with its own retries, down to the one string. That string is skipped and named with the reason in the queue status (panel and `wp zero-lingua status`). «Resume» used to send the same step again and stop again. Theme and plugin texts jobs too. Two such strings in a row still stop the queue. An engine that cannot be reached, including a DNS or connection timeout, stops it as before, with every string kept.
- A text Gemini's safety filter blocks is reported as declined («The engine declined to translate this text.») instead of «Unexpected Gemini response.», and the AI queue skips that one string and names it with the reason instead of stopping; «Resume» used to pay for the same batch and stop again.
- A timeout while resolving or connecting to the AI engine now reads «The engine did not answer — check that it is running and reachable.» instead of «The engine took too long to answer.». No request reached the engine, so the AI queue treats it as an engine that is away: it retries, then stops with every string kept. It never treats it as a step too long to answer.
- The HTML seam hangs a page's new texts on that page only when the request is at the page's own address: its permalink, with any query string, `/page/N/`, `/comment-page-N/`, the post's own `/N/` pages and the language prefix set aside. A custom route that resolves with another post as its queried object made each text that post's row. Job offers under `/company/stellenangebot/<slug>/`, answering with the parent page, are one example. The daily sweep re-reads that page, so it let the rows go, and the next views brought them back. Those texts are now site-wide rows, which the sweep leaves alone.
- The panel's search finds a phrase that crosses bold text or a link. Each space-separated word is matched on its own and all of them must be present, so «suchen Koch» now finds «Wir suchen <strong>Koch</strong>». A one-word search is unchanged.
- A page reached at its own address in other capitals (`/Company/Jobs/` for `/company/jobs/`, which WordPress serves without a redirect) keeps its new texts as that page's rows. The own-address test compares paths without letter case.
- Away from a post's own address, a logged-in user's page view collects no text. A route a plugin mounts under a page for one member, such as a dashboard or an account endpoint, no longer turns that member's details into site-wide rows that the panel search lists to every translator. Anonymous visits to such routes still collect their text as site-wide rows.
- A language question that kept timing out after its retries no longer stops the AI queue for ever: it is settled with no opinion and the translations queued behind it run. An engine that can't be reached still stops the queue.
- **A translated page opened on the www twin of the site's address is redirected to the site's address, like a source page.** WordPress sends visitors from `www.` to the bare domain (or the other way round) with a 301, but on a translated URL that redirect was swallowed. `https://www.<site>/en/references/` answered 200 while the German page redirected, and the page's own calls to the site's REST URL (Oh My Etch's facets) came back in the source language. It now goes, in one hop, to the same translated URL and query on the site's address, never to the source-language path. A copy that a page cache already holds on the www address (Cloudflare APO, LiteSpeed, WP Rocket…) goes when 0.9 purges the page cache once by itself after the update (see below), unless `zero_lingua/purge_on_update` returns `false`. A translated URL is still not redirected from http to https on the scheme alone, although WordPress does that for its own front page: behind a proxy that ends HTTPS that redirect loops, so the upgrade is left to the server.
- **Oh My Etch facet filters work on translated pages.** A component prop that the component's own definition prints only where a machine reads it — a `data-*` attribute, an `id`, a `class`, a checkbox's or a hidden field's `value`, a loop or a condition — is no longer collected or translated. On a translated page a facet's meta key and target ID were translated («pagebuilder» → «Page builder»), so the filter asked for a field that does not exist, and the facet's template came out different in each language. A prop printed anywhere as text, in `alt`, `title`, `aria-label` or `placeholder`, or as the label of a submit, button or reset input (its `value`), is translated as before. A page cache or an edge cache (Cloudflare APO, for one) that holds a translated page from before the update is purged once by 0.9 itself after the update (see below), unless `zero_lingua/purge_on_update` returns `false`.
- A page's own REST or `admin-ajax.php` call made with nobody signed in (Oh My Etch's facets, a «load more», a filter) now serves image alt text in the page's language. Before, the cards it re-rendered came back with their alt text in the source language while their titles and text were translated. A signed-in visitor's call still gets the source alt text.
- A page's own REST or `admin-ajax.php` call now reads the translations of the posts it lists in one query, not one query per post (a facet answer of 20 cards: 20 → 1).
- On a site with Etch, the body of a post written in the block editor is now translated where an Etch template prints it through a raw-html block that holds only `{item.content}` (a loop card) or `{this.content}` (a single template). Before, those paragraphs came out in the source language, and only the HTML layer could translate them. It missed every paragraph WordPress had given typographic characters, such as a ` - ` shown as `–`, `24x7` shown as `24×7`, or quotes next to a link. The post still read «translated». A raw-html that wraps the expression or changes it is still left to the HTML layer.
- HTML layer: a paragraph that WordPress prints with typographic dashes or a multiplication sign (` - ` as `–`, ` -- ` as `—`, `24x7` as `24×7`) is now matched to the text as it was typed. It is translated when that text has a translation, and it is no longer offered again as a new text. A dash or a × sign the author typed directly is matched as before.
- **A page that shows a post in a query loop is purged with it.** When a post's translations change, the page cache is now also purged for every published page that prints the post through a query loop, in every language, like the post's own page. This covers an Etch loop (including a component that the page gives the loop to), a Bricks query loop, and a Query Loop, Latest Posts or WooCommerce Product Collection block. It also works for post types that have no page of their own. Before, only the post's own URLs were purged, so a page that lists the post behind Cloudflare APO or another page cache kept the old text for visitors who are not logged in. A loop in a template, template part, synced pattern or Bricks template saved in the database purges the whole cache once, and so do more than 20 such pages. Changing a text that belongs to one of those documents, such as a header button, also purges the whole cache once. Archives and a block theme's template and pattern files are not covered. The pages are looked up only when a purge runs, never on a page view.
- **`translate="no"` now takes a whole part of a page out of translation in Etch, Bricks and the block editor, not only in the HTML layer, and so does the plugin's own class `zl-notranslate`.** Before, an element with `translate="no"` or the `notranslate` class was collected as the page's text. It counted as work owed, went to the AI, and was served translated wherever the memory held the same sentence. In Etch, the text blocks inside the element were translated even when the element itself was not. The text written in the page inside that element is now served as written, and left out of the counts and the role swap. What enters it from outside the page keeps its own translations: a loop's data, a dynamic field, a component's or a synced pattern's own text, a post's content or excerpt that a block template prints there, and a post's body that an Etch raw-html block prints there (docs/HOOKS.md, «What `translate="no"` does not reach», which also lists two edge cases of that raw-html block). In Bricks, type the class into Style → CSS → CSS classes, or use the custom attribute `translate` = `no` (Style → Attributes); a global class named `notranslate` or `zl-notranslate` is not read. Only Zerø Lingua reads `zl-notranslate`: the visitor's browser translation honours `translate="no"`, and Chrome's honours the `notranslate` class too, but no browser reads this one. With a language condition around each branch and `zl-notranslate` on each, one page can hold a different text in each language, such as a legal notice, and a visitor can still have the page translated by the browser (docs/HOOKS.md, «One page, a different text in each language», which also says when `translate="no"` is the better choice).
- **With Message Batches on, editing the glossary while a batch is out no longer moves or loses its protected terms.** A landed batch was read against the do-not-translate terms of the day it landed, not those it was sent with: two terms of the same length reordered in the glossary swapped places in the translation, a term replaced by another the text also held was written twice, and the strings holding a term added or removed in between were left untranslated. A batch now keeps the terms it was sent with; one already out when the plugin is updated lands as before.
- **After an update, the page cache no longer keeps serving what the previous version rendered.** When an update changes what the plugin serves (0.9 does), the first wp-admin page an administrator opens, or the first WP-cron run through `wp-cron.php`, purges every page once, at the end of the request. The purge goes through every page cache the plugin recognises: FlyingPress, WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, Cache Enabler, Nginx Helper, SiteGround Optimizer, WP Fastest Cache, Breeze, Hummingbird, Kinsta, WP Engine, and the Cloudflare plugin, which also covers APO. Before, 0.9's fixes stayed invisible to visitors until somebody purged by hand. A visitor's request never purges. A WP-CLI command leaves the purge to the next administrator page or cron run, because Cloudflare cannot be reached from WP-CLI. A fresh install purges nothing. The new filter `zero_lingua/purge_on_update`, returning `false`, leaves the cache alone.
- **The table of retired translated addresses (`zl_routes_old`) no longer grows without bound.** A translated slug that changes back and forth keeps one row per address its post left, instead of one per change. Deleting a post (not moving it to the trash) removes the addresses it left, so a post that held the same address before it gets its redirect back. The copies and the rows of deleted posts a site already carries are removed once, in batches, on administrator pages in wp-admin, never on a visitor's request.
- On a site updated from 0.8 that uses Etch, the paragraphs of a block-editor post that the HTML layer had already translated keep their translation and are no longer asked for again. 0.8 translated them from the page as printed. A paragraph with a link, bold text, an entity such as `&amp;`, or a character WordPress makes typographic (`–`, `×`, curly quotes) was stored under a different key from the post's own row. So the post read «partial», and the panel and the AI queue offered those paragraphs again. The re-collect pass now copies the HTML layer's approved translation onto the post's row, keeping its review state, origin, model and lock. It does so whatever language the profile of the person running it is in. After that pass, a translation the HTML layer receives later is copied to each post only once, so one removed from the post's row stays removed.
- **A page whose query loops show posts that are not translated no longer reads «translated» in the panel.** In each language, the page's cell now reads «in progress» while one of its loops shows a post that is not translated and approved in that language. The cell says how many («2 items its loops show are pending»). Its menu opens those posts as a list, where each can be translated and approved, and a post approved there stops holding the page back at once. This covers the same loops the page-cache purge finds:
  - an Etch loop, including a component whose loop property the page fills with the loop or that defaults to it;
  - a Bricks query loop;
  - a Query Loop, Latest Posts or WooCommerce Product Collection block.

  The page's own status and counts are still its own text. Translating or approving the page acts on that text, and the status filters and their counts list the page by it. The loops are measured only when the panel lists pages or opens on one, never on a visitor's page view: the first 20 posts of each loop, and at most 20 loops and 100 posts per request. MCP `list_items` rows carry the same list as `loops`.

### Removed

- **The migrations from before 0.7.0 (DB_VERSION 9)**: the 0.4.0 storage rename, the v4 routes
  index, the v6 provenance reset, and four one-time sweeps that only ever had work on a site
  stamped below 9 (the junk prune, the review grandfather, global automation, the default
  locale's region). Every install the update channel knows is on 0.7.x or later. A site whose
  data is older — or still under the 0.3 names — is not touched: wp-admin says «install
  Zerø Lingua 0.7.3 first», and nothing runs until it has.

### Internal

- **The frontend asserts tell a soft 404 from a real one.** A report that
  `/es/slots-y-condiciones/` served «Page not found» with a 200 turned out, measured, to be
  a real 404 on a test clone that did not have that page; nothing in the suite could have
  told the two apart, because it checked statuses and a status cannot see a soft 404.
  `assert.sh` now checks, over every URL the fixture manifest names, that the theme's 404
  page comes with a 404 status and a 404 status with the 404 page; that four kinds of miss
  the router decides itself answer a real 404 with the 404 page; and that a translated
  parent followed by a child's source slug redirects to the translated URL instead of
  serving the page a second time with a 200 — a router guard the suite did not cover.
  No change to the plugin itself.
- Etch's canvas mode (behind `ZERO_LINGUA_ES_MODE`, off in every shipped build) opens the
  translation manager as the same corner window the served page does, and Escape or its ×
  bring the bar back in the same language; the bar's «Console» door gives the bar back too,
  however the console is closed. Both used to close into the canvas in the original, with
  no bar.
- **`tests/served-cost-check.php`** (gate stage `served-cost`): cold HTTP cost of every surface
  above at two sizes. **`tests/stability-check.php`** (`stability`): the crashes and the races
  on a real site. Each section was measured red on the code before its fix. The Bricks and
  WooCommerce ones (`B·1`–`B·8`) run on the Bricks lab.

## [0.8.0] — 2026-09-28

The release that makes the plugin work everywhere and go deep where it can. It
translates a page built with **Bricks** — header, footer, popups and loop pages,
WooCommerce's merchant labels, product content and attributes, query-filter
labels, field values, the Ø launcher inside the builder and a switcher in its
palette — and, for a builder it has no integration with at all, it reads the
**finished page** and translates that instead: Elementor, Divi, a theme nobody
wrote an adapter for. Around those two, the plumbing a client site needs to run
unattended — a work queue on WP-cron, translate on publish, a monthly budget, a
cheaper bulk model and Anthropic's batch API — plus cache purge by name, tone and
formality per language, a 301 from an old translated slug, WooCommerce emails in
the language of the purchase, translated JSON-LD, WP-CLI commands, four switcher
designs, and the translation bar's two regimes with every mass action reversible
for five minutes. And the translation bar is rebuilt around the page itself: a
station is one line at rest, «Original» shows the page in its original in place, you
type in one place — the bar — while the page follows, what the page does not show (an
image's alt, a link's destination) is said beside it, and a paragraph's links and
emphasis are edited as what they are. Internal
links written inside the content now lead to the page's own language.

**Bricks 2.4 or newer is required for the Bricks integration.** Below it the
Bricks lane does not register at all and the site serves normally — the page is
covered by the HTML layer instead — because the integration calls three methods
Bricks introduced in 2.4, and calling them on 2.3 took the whole front end down.
Measured against Bricks 2.4 stable on 2026-09-17.

This is what was planned as 0.8 and 0.9, cut as one release: 0.9's work landed
before 0.8 was ever signed, and two unpublished numbers help nobody. Everything
in 0.7.1, 0.7.2 and 0.7.3 below is in it too.

### Upgrading from 0.7.x

**Take a backup before you update: going back to 0.7.x afterwards is not
supported.** Some of what the update does runs once and only forwards:

- **The database schema goes from version 9 to 13** — three new tables and new
  columns, `mark_order` among them.
- **One re-collect pass walks every post, in batches**, from wp-admin while an
  administrator is there and from WP-Cron otherwise. Before its first post it moves
  every translation of a sentence whose links or emphasis carry attributes to that
  sentence's new content key, with its locks and memberships; where two old keys
  become one, the text being served stays, and a losing text that a person or a file
  wrote, or that was approved, is set aside rather than deleted. Then it sets aside
  the approved translations whose markup no longer fits their source (a `<b>` where
  the source says `<strong>`, one line break more) — 0.7.x served them, 0.8.0 would
  serve the source language instead — and puts them back to draft for review.
  wp-admin says how many and where to find them; `wp zero-lingua set-aside list`
  lists them too.
- **Open wp-admin as an administrator right after updating.** That starts the pass
  at once and runs the one-time sweeps that only run there. Until the pass has moved
  them, those sentences are served from the key they are stored under now, so nothing
  switches language in between; the page cache is purged once when the move is done.
- **The update's first requests serve the translations that exist.** While one
  request brings the schema from 9 to 13, the others no longer ask the old tables for
  what they lack: `mark_order` is read as «in order», source rows are written unsealed
  (the seal pass fills them), a translation whose tags moved waits, and the retired-slug
  and term-claim tables are left alone until they exist. On a copy of a real site, four
  such requests had served whole pages in German and logged 5,854 errors. Before the
  pass re-keys a sentence, a miss is also looked up under its old key (the HTML seam
  asks both keys in one query): a settled site pays nothing, a site mid-pass about two
  queries per page.
- **Older byte-identical copies are not reported as unrecognised.** They are left in
  place and not counted in wp-admin's notice; `set-aside list` shows them as «older
  duplicates».
- **Every public hook is now named `zero_lingua/…`.** The `zero_lingua_…` names you
  may already use still fire, as deprecated aliases (see «Hooks», under Changed).
- **The new Bricks integration needs Bricks 2.4 or newer.** Below it, it stays off
  and the HTML seam covers Bricks pages.


### Added

- **Bricks is supported: a page built with Bricks translates on the served
  page.** Bricks keeps its document in postmeta as a flat list of nodes whose
  `settings` mix the sentence a visitor reads with the CSS that paints it, so
  `Bricks\Frontier` declares the line between the two — a curated allow-list per
  element and key, not the by-type rule Bricks' own WPML integration uses (72 %
  of the controls that rule calls translatable live in the style tab, and
  `_cssGlobalClasses`, the most frequent letter-carrying string in real content,
  has no control definition at all). `Bricks\BricksTranslator` serves at the seam
  Bricks documents «for translation plugins», `bricks/element/settings`: once per
  node, one hook for header, content and footer, and it fires on the REST paths
  too, so a popup and page 2 of a loop translate without a second applier. Rows
  enter the product through `Status::ownHashes()` like everything else —
  membership, panel, completeness, the AI batch — under their own
  `Producer::BRICKS` bit. Components (`Bricks\Components`) collect the component
  tree and a property's default as global rows and an instance's override as the
  page's own; a setting connected to a property is dead text and is skipped. A
  post with a Bricks document is rendered by Bricks, so the block copy that
  `bricks_to_wp` writes into `post_content` is not collected a second time
  (`Documents::rendersInsteadOfBlocks()`). Bricks' loop and template caches
  carry the language in their key, so the second visitor never gets the first
  one's language the day `cacheQueryLoops` is switched on. The limits still
  open are painted as a note over the panel's matrix (`bricksLimits`) instead of
  living in a code comment. `BricksFrontierTest`; the frontier is checked in
  both directions against the host's live control schema in
  `tests/bricks-frontier-check.php`, which caught three unclassified keys on its
  first run.
- **Bricks' page settings are the fifth SEO surface.** `_bricks_page_settings`
  is one postmeta row holding the `<title>`, description, keywords and Open
  Graph title and description Bricks prints itself; `Seo\BricksPageSettings`
  translates the stored array on the meta read, the way SEOPress and Rank Math
  are handled, and lets Bricks expand its own `{dynamic_data}`. Collected when
  the meta is WRITTEN, not on `save_post`: a save that only touched Bricks' SEO
  panel never fires `save_post`, and the five strings would have counted in
  completeness with no source row an editor could find. Registered last, so a
  site running Bricks beside a SEO plugin lets the plugin own the SEO — Bricks'
  own `disableSeo` is what silences its emitter — and the detection reads the
  `template` option because a theme loads after plugins. `postTitle` and
  `postName` are save inputs Bricks has already applied and are not collected.
  A Bricks page also stops printing `og:title` and `og:url` twice.
  `SeoBricksPageSettingsTest`, `tests/bricks-page-settings-check.php`.
- **WooCommerce inside Bricks: the merchant's labels are ours; the rest already
  had an owner.** Measured on a product page under `/es/`: WooCommerce's and
  Bricks' gettext follow the served language on their own («Añadir al
  carrito», the product tabs), title, category and tag were already collected
  and served, and prices already read the language's notation — what came out
  in English was the merchant's own text on Bricks' Woo elements (`buttonText`,
  `inStockText`, `homeLabel`, the `product-meta` prefixes, the product filter's
  titles). Twenty-four Woo elements enter `Frontier::ALLOW` with their label
  keys; the neighbours that carry letters but are punctuation, CSS or anchors
  are denied by name, and the filter's `currencySymbol` is not claimed (a
  currency follows the shop, not the language). Declared outside the product,
  so nobody waits for it: currency conversion, symbol and position per
  language, order statuses, the Store API's notation in the cart blocks,
  checkout field labels. `BricksWooFrontierTest`,
  `tests/bricks-woo-check.php`.
- **Classic content is collected and served.** A post without blocks — three
  paragraphs and a list from the classic editor, and above all a WooCommerce
  product's description and short description, which are classic content in
  almost every shop — owned nothing but its title, and a translation forced
  into the memory was never served: `RenderAdapter` returned on the nameless
  block and nothing in the plugin hung on `the_content`.
  `Translate\ClassicContent` cuts a classic body into the units a
  `core/paragraph` gives (the inner HTML of one block element — `<p>`, `<h2>`,
  `<li>`, `<blockquote>`… — under the same `InlineHtml` clamp), on the raw text
  before `wpautop`, so the stored skeleton and the served page agree. Served
  through two seams because Bricks reads in two ways: `render_block_data` for
  `the_content` (WordPress, Etch's `{post_content}`, Bricks' `post-content`,
  Woo's description tab) and the `post_content` filter of
  `sanitize_post_field()` for Bricks' `product-content`
  (`Frontend\ClassicContentFilters`); the excerpt is one whole unit, served
  through `get_the_excerpt`, `woocommerce_short_description` and WooCommerce's
  JSON-LD — the one place on an otherwise translated product where the short
  description still read in English. The excerpt seam touches only the STORED
  field; a generated excerpt is derived text and stays WordPress' — except the
  one Etch generates for a page, which belongs to that page (see «The excerpt
  Etch generates», under Fixed). The excerpt
  of a container — `wp_block`, `wp_template`, `wp_template_part`,
  `bricks_template` — is its description, not content
  (`ClassicContent::excerptIsContent()`): a synced pattern's description had
  owned itself into every page using the component. One consequence to
  recognise rather than report: a paragraph pasted into twenty posts is one
  shared string, and a shared string is approved at editor level, as it always
  was. `ClassicContentTest`, `tests/classic-content-check.php`; on the lab,
  `tests/bricks-woo-check.php` asserts the product description through Bricks,
  through Woo's template and in the JSON-LD.
- **Product attributes translate.** Global attribute taxonomies (`pa_colour`)
  enter through the door that already existed — `Frontend\TaxonomyTranslator`
  collects name and description as term rows and serves them at `get_term`,
  exactly what the attribute table and the variation dropdown read — opened
  only for the taxonomies WooCommerce's own registry names
  (`WooAttributes::taxonomies()`), never «every non-public taxonomy». What is
  new lives in `Frontend\WooAttributes`: a global attribute's label («Colour»),
  which is in no post and no term, is a site-global row under its own
  `Producer::WOO` bit, served at `woocommerce_attribute_label`; a product's
  custom attributes (`_product_attributes`) — the name and each value, split
  the way `wc_get_text_attributes` splits — are the product's own strings,
  served at `woocommerce_attribute` and `woocommerce_variation_option_name`.
  They are collected on `woocommerce_new_product` / `woocommerce_update_product`
  because WooCommerce writes that meta after `save_post`, when the collectors
  have already run. The cost follows distinct strings, not products: 8 and 64
  products with the same six attributes give the same rows, and the second
  product renders with zero queries. With this the panel's note confesses
  nothing of WooCommerce any more. `WooAttributesTest`,
  `tests/woo-attributes-check.php`, `tests/woo-attributes-scale-check.php`.
- **Field values leave by three more doors, with one core.**
  `Frontend\DynamicFields` hooked only Etch's `etch/dynamic_data/*`, so
  `{acf_price}` on a Bricks page, a paragraph bound to a meta field (Block
  Bindings, WordPress 6.7+) and a Pods field kept in its own table served the
  source value under `/es/` with an approved translation sitting in the memory.
  `Bricks\FieldValues` answers `bricks/dynamic_data/format_value` for the field
  providers' tags (`cf_`, `acf_`, `mb_`, `je_`, `pods_`, `cmb2_`, `toolset_` —
  an allow-list by prefix, because `post_title` and `post_excerpt` pass through
  the same filter already translated); `Blocks\BindingValues` answers
  `block_bindings_source_value` for every binding source; Pods in table storage
  reaches the Bricks door like any other provider. Membership is read from
  storage without rendering (`Frontend\FieldSources` builds the array Etch
  itself hands over, so the two doors give the same hashes — pinned in
  `FieldSourcesParityTest`), at save and once as a backfill; serving is by
  value, with the same `zero_lingua/translatable_field` opt-out (its
  `$namespace` now also `pods`, `cmb2`, `toolset`). A site on Etch changes
  nothing. Where Etch exposes an ACF field's label — a user's or a term's — it
  is served and kept as a site-global row that counts in no post's completeness;
  for posts, Meta Box and Bricks the host hands over no label, and that is said
  rather than worked around. `FieldDoorsRoutingTest`, `FieldLabelsTest`,
  `tests/field-doors-check.php`, `tests/field-parity-check.php`.
- **The labels Bricks reads from its filter index translate.** A taxonomy
  filter already served its options translated (Bricks reads the term at
  render, and `get_term` answers); what came out of `wp_bricks_filters_index`
  in the source language were the options of a custom-field, WP-field or
  Woo-field filter and every chip of `filter-active-filters`.
  `Bricks\FilterLabels` rewrites the option text at
  `bricks/filter_element/populated_options` and the chip's text at
  `bricks/frontend/render_element`, on the page and in the `query_result`
  re-render; the `value` is never touched, because it is the URL parameter and
  the index key. Collected when Bricks WRITES its index — last on
  `bricks_indexer`, after Bricks' own batch, and on `save_post` for the post
  just saved, so a site without cron is not left waiting — as site-global rows
  (a meta value shown as an option belongs to no post; they sit in the Strings
  pool), and a visitor's request never writes. On a WordPress without Bricks
  the collector does not ask for Bricks' tables. What stays open, and the
  panel's note now says exactly that: the composed chip of a range or date
  filter («From 10 - To 50»). `BricksFilterLabelsTest`,
  `tests/bricks-filters-check.php`; `bricks-ajax.spec.js` intercepts the
  request the browser actually makes.
- **The Bricks builder carries the Ø launcher.** `?bricks=run` had nothing of
  ours, and it was our own condition: `BuilderPanel::enqueue` used
  `is_admin_bar_showing()` as a stand-in for «a served page looking at an
  editor», and Bricks switches the admin bar off in its builder. A fourth door,
  `bricks_is_builder_main()`, mounts the launcher on the builder's main document
  — never inside the preview iframe, which would be a panel inside the page
  being edited. It sits over Bricks' top toolbar, just before the `end` group
  (undo · redo · WordPress · view · preview · save), measured from that group's
  rectangle and re-measured on resize; without the group it returns to its
  corner and still opens. Its menu is the Etch seat's, word for word:
  «translate this page» → one row per language → the served page in that
  language framed over the builder, the same destination as the admin-bar chip;
  «Open console» → the floating panel. ⌘K is left to Bricks (its command
  palette). `bricks-builder.spec.js`, whose negative half — no launcher, no
  script, no `ZL_PANEL` in the canvas iframe — is the one test that tells a
  door from a canvas.
- **Bricks: the language switcher is an element in the palette.** «Language
  switcher» under General, dragged into a header like any other element, over
  the SAME renderer as the shortcode and the block (`Frontend\Switcher`): the
  published languages, in the registry's order, with the three options the
  other placements have («Hide flags», «Hide language names», «Hide the current
  language») and a note that order, flags and publication live in Zerø Lingua →
  Languages. A builder re-render links the page being edited, not the language
  homes; with no other language published the builder shows a notice and the
  visitor nothing. `Bricks\SwitcherElement` registers
  `Bricks\Elements\LanguageSwitcher` through Bricks' public
  `register_element()`, the way Bricks ships its own WPML switcher.
  `BricksSwitcherElementTest`, `tests/bricks-switcher-check.php`.
- **A Bricks template's strings have a station on the served page.** In Bricks
  the served page is the only surface, and the bar started with no template
  ids: a «Contact» in the header could not be clicked and translated from the
  page — `Hub::feTemplateIds()` knew only `wp_template`, the FSE type, and the
  27 August fix for global rows never reached template rows. `Bricks\Templates`
  adds the `bricks_template` ids from two sources, because Bricks knows at two
  moments: early, what `\Bricks\Database::$active_templates` resolved for the
  request (header, footer, content, archive, error, search, section, the popup
  list); late, what Bricks actually rendered — a section placed by hook
  resolves when the hook fires, against conditions Bricks keeps private, so
  instead of copying them the render is observed through
  `bricks/frontend/render_element` and `Frontend::get_render_context()`, and
  `BuilderPanel` writes the final list into `ZL_PANEL.feTemplates` in
  `wp_footer`. Ownership does not move: the header's strings stay the
  template's, two pages sharing it count nothing twice, and a save from the bar
  lands on the template's row. The `logo` element's text (`logoText`, printed
  when there is no image and the image's `alt` when there is) was not in the
  frontier and is claimed. `BricksTemplatesTest`,
  `tests/bricks-templates-check.php`; a spec in `bricks-bar.spec.js` publishes
  from the header's station and reads the other page that shares it.


- **An old translated slug answers 301 to the new one, not 404.** When a
  translated slug changes — edited in the panel, or re-derived from a changed
  translated title — the address it leaves behind is kept in a new
  `zl_routes_old` table (DB_VERSION 10), written by `RoutesCollector` the moment
  it replaces a path, and the router consults it ONLY after `zl_routes` and the
  term routes miss: a visitor, a crawler or an old backlink still holding the
  retired address is sent to the post's current URL in that language with a 301,
  query string kept. A live route always wins over a retired one; the source
  language (WordPress' own `_wp_old_slug` handles it), an offline language and a
  post nobody can view are never redirected, and a retired path equal to the
  current one is a loop guard, not a redirect. Measured first: the old URL was a
  404. `RouterRetiredSlugTest`, `RoutesRetiredPathTest`; `tests/old-slug-check.php`
  asserts both halves over HTTP (old → 301 → new serves 200; a path that never
  existed stays 404) and the DB half; `upgrade-check` proves a v9 site gains the
  table on upgrade.
- **Tone and formality per language.** Each target language can name its own
  register — formal, informal, or inherit the site-wide setting — and a one-line
  tone note («short sentences, no exclamation marks»), set in Settings → context
  beside the site-wide register it overrides. Both travel with every AI batch
  for that language only: the site brief stays the shared background, the
  language's tone line is appended, and its formality overrides the global one
  (DeepL receives it as its native `formality` parameter; tone never reaches
  DeepL, which takes no prompt). Before, formality was ONE choice for the whole
  site, so «German formal, Spanish informal» — the everyday case — could not be
  asked for; measured on the dev site's local model: the same sentence went from
  «Möchtest du…» to «Möchten Sie…» with `de = formal` and no other change. The
  JSON export carries them under a new `languages` key (format version stays 5);
  older files import unchanged, re-importing your own export changes nothing.
  `LanguageBriefTest`, `AiTranslatorBriefTest`; `io-roundtrip-check` +16;
  `language-brief.spec.js`.
- **The page cache is purged by name.** `zero_lingua/translation_purge` had
  fired since 0.4 with nobody listening; now `Frontend\CachePurge` calls the
  purge API of the cache plugin it recognises — FlyingPress, WP Rocket,
  LiteSpeed Cache, W3 Total Cache, WP Super Cache, Cache Enabler, Nginx Helper,
  SiteGround Optimizer, WP Fastest Cache, Breeze, Hummingbird, Kinsta, WP Engine
  and the official Cloudflare plugin — every name verified against a named
  release of that plugin's source and guarded, so a renamed API is a silent
  no-op, never a fatal on `shutdown`. Per changed post it purges the post's URL
  in every language (the alternates `hreflang` advertises), at priority 5 so the
  URL the cache holds is the one purged before the translated slug moves; it
  purges everything, once per batch, for a site-global string, for a batch that
  mixes one with owned strings (measured: the seam hands over post ids that are
  true and incomplete there — `TranslationMemory::unownedHashes()` tells them
  apart), and on every route change. Two filters, `zero_lingua/purge_all_handled`
  and `zero_lingua/purge_post_handled`, wire in a cache it does not recognise in
  one line (HOOKS.md). Nothing runs on a render; inert without a cache plugin.
  A unit test per plugin, and `tests/cache-purge-check.php` measures the seam
  itself on the real site: one flush per batch, on `shutdown`, never inline.
- **AI translation runs as a background queue.** Start a site-wide run, close
  the tab, and it keeps going: `Core\AiQueue` takes the work the panel used to
  do inside the request, one option row per job so enqueueing is an insert and
  finishing a delete, drained by a present administrator (time-boxed, and it
  stands aside when the last step ran long) and by a WP-cron event that re-arms
  itself while work remains, one runner at a time behind a `GET_LOCK`. It had to
  move: measured on the dev site, 368 strings were missing for one language and a
  single batch never finished — it spent the engine's whole 300-second timeout
  and translated nothing, twice. The panel says «N queued · M done · M skipped»
  and names the reason it stopped.
- **Publishing a post of a trusted type queues its translations.** The
  per-post-type trust added in 0.7.0 auto-approved AI translations but still
  waited for somebody to press «translate»; now publishing enqueues that post's
  missing strings for every target language. The hook order forced the shape:
  `transition_post_status` fires inside `wp_insert_post`, before `save_post`
  collects the strings, so the transition only remembers the id and the enqueue
  happens at `shutdown`, when the rows exist. Nothing is ever translated inside a
  render or a save.
- **A monthly AI budget, counted in the provider's own units.** A cap for each
  provider under Settings → engine, beside the provider and the bulk model it
  limits, in tokens (Claude, OpenAI, Gemini) or characters (DeepL) rather than
  euros, because a price table is debt that expires every month; an optional
  price-per-million only paints a figure. Each provider keeps its own cap, so
  switching engines never reads 2 000 000 Claude tokens as 2 000 000 DeepL
  characters. At 100 % the queue and every translate button stop and say why —
  one guard in `AiTranslator`, asked before every batch, that returns the reason
  instead of an empty result — and the translation bar no longer offers «Translate
  N with AI» at all: it says «budget reached» beside the count, as it says «no API
  key». **wp-admin says it too**, because the spending that most needs a witness
  is the queue nobody is watching: past 80 % a warning on the dashboard, the
  plugins list and Zerø Lingua's page, and at the cap with work waiting an error
  on every screen, linking straight to the engine tab (`Admin\BudgetNotice`, no
  dismissal state — it exists while its condition does). **A budget stop lifts
  itself:** the queue goes on when the month turns (it re-arms for the first
  second of it) or when the cap is raised, without anyone pressing «resume» —
  before, «or wait for next month» left it stopped in the new month. To count at
  all, the plugin now reads what each provider reports it spent (`AI\Usage`);
  before this it read none of them.
- **A separate model for bulk work.** Settings → engine gains a «bulk» model
  used by the queue and the site-wide run, while what a person triggers from the
  bar or a card keeps the interactive one — the difference between very good and
  good is invisible across a thousand strings nobody reads one by one, and
  visible on the bill. Defaults pair by model id, not by provider
  (`claude-opus-5` → `claude-sonnet-5`, `gpt-4o` → `gpt-4o-mini`), so an
  interactive Haiku never falls upward into a dearer model. Every translation
  records the model that wrote it, which is what makes «re-translate the bulk
  rows with the better model» a query rather than a guess.
- **WooCommerce emails speak the language the customer bought in.** An order now
  records the language it was placed in — at the classic checkout and at the
  block one — and every email to the CUSTOMER (order received, processing,
  completed, invoice, review request) is composed in that language wherever it is
  sent from: wp-admin, cron, Action Scheduler or a payment callback. WordPress'
  locale and Zerø Lingua's own translation context both follow, so WooCommerce's
  strings, the merchant's labels, the attributes and `zero_lingua_text()` all
  speak the buyer's language; emails to the shop stay in the shop's. Measured in
  the lab before building it: a shop marking two orders complete from a request
  with no language of its own sent BOTH buyers the English mail, the `/es/` one
  included, because nothing recorded the purchase's language and WooCommerce
  switches to the SITE's locale. The order's language is read where it exists —
  `WC_Email::setup_locale()` runs before the email is handed its order, and one
  `WC_Email` instance per class per request means what is there is the PREVIOUS
  order, measured — so the language is bracketed around the send instead.
  `tests/woo-email-check.php` reads captured mail, both halves, 26 assertions.
- **The plugin translates a builder it has never heard of.** Rung 5 of the
  integrations ladder: on a front-end render the finished page is segmented with
  WordPress' own `WP_HTML_Tag_Processor` — never a re-serialized DOM, so what is
  not touched leaves byte for byte — and every text run and translatable
  attribute is looked up in the memory and spliced back into the original bytes.
  Measured end to end on a page built with Elementor free, which had no
  integration and now translates. It stays deep where there IS one: the
  structural layer serves first and the seam takes only what is left, which on a
  real Bricks page is nothing at all. Collection happens ONLY on source-language
  renders — on a translated page the theme already speaks that language, so
  collecting there would file Spanish as English — and a string enters the memory
  only on its SECOND identical sighting, which is what stops a page with a clock
  or a visitor counter from growing a row per visit. Observed rows carry their own
  producer and belong to the post when the render is a single one, to the site
  when it is not — so on a site with no supported builder, text the theme repeats
  on every page (a share button, the comment form's labels) is filed under the
  first page that was rendering when it was seen the second time, and counts
  towards that page. It is translated and served correctly everywhere either way;
  the structural layer is what knows better, and that is what rung 5 trades away. Off with one filter or one constant. Two identities live side by
  side: the product's own, consulted first, and a markup-aware one that survives
  builders wrapping every sentence in spans and localizing hrefs.


- **Every mass batch can be taken back for five minutes** — «approved all 43 ·
  undo · 4:52». Before a batch the server files the rows it is about to touch
  (text, origin, review, lock, model, and the live flag when the act is
  publishing); «undo» puts them back through the same service the act used, at
  the same permission the act cost, counting what it may not restore and saying
  so out loud when the window has closed. It is what makes the bar's two regimes
  and its «a reason brings its button» rule (both under Changed) safe to press: an
  action offered without a menu, and offered the moment it is possible, needs a way
  back.
- **A paragraph with a link or bold text inside it is ONE string in Etch too.**
  A sentence Etch prints as «Read our <a>privacy policy</a> today.» used to be
  three rows in the memory and a paragraph only in the browser — rebuilt to edit
  it, taken apart again to save — so the same visible sentence existed in three
  incompatible shapes, and on one fixture page three rows answered for one
  sentence. It is now a single row in the shape `core/paragraph` and the classic
  editor have always used: the element's inner HTML with the inline tags as
  bytes. The Translation Manager lists it once, a translator writes it once, and
  the model is handed the whole sentence through every door — the queue, a card,
  «re-translate», the site-wide run — instead of only through the bar's button.
  **This supersedes 0.7.0's «the result is still per piece: each string gets its
  own translation, as before»**: for a paragraph that composes there is one
  translation, not one per piece. What composes is deliberately narrow and every
  refusal is a test: a unit tag (`p`, `h1`–`h6`, `li`, `blockquote`, `td`…), only
  text runs and inline wrappers holding a single run, no nesting, two runs at
  least, no dynamic expression, nothing that is not a string on its own.
  Measured over 30 pages: 122 paragraphs, 16 of them composable, 100 with a
  single run that do not move at all, and the twelve «figure + unit» items of the
  numbers page still per run on purpose. The composed bytes are the bytes Etch
  prints, measured byte for byte against the served page over HTTP, which is what
  finally lets the HTML layer and the front-end bar find the row behind a
  paragraph they can see. **What it costs**, and it is the same cost
  `core/paragraph` has always had: the tags are part of the row's identity, so
  changing a link's href or its class in the builder makes the paragraph a new
  string to translate. (No longer true by the time this release ships: see «A
  sentence is the same sentence whatever its links wear», under Changed.) **Where
  it applies:** the composition is Etch's and only Etch's — Gutenberg, the classic
  editor, Bricks, WooCommerce, terms, menus and forms already stored a sentence
  whole, and this is Etch catching up with them.
  Elementor, Divi and a theme nobody wrote an adapter for reach the memory
  through the HTML layer, which stores what it finds on the finished page: a run
  it kept whole carries its tags with it, and where it had to split one there is
  nothing to compose.
- **Nothing you had already translated is lost, and the page never shows half a
  paragraph.** On the update each site runs one migration pass: for every
  language it composes the paragraph's translation out of the pieces you already
  had — same walk, same edge spaces, same tags — and writes it into the new row,
  only where that row has no translation of its own. Its rules are each a
  decision. Every piece must be RESOLVED in that language or that language is not
  written at all: translated, or deliberately «serve the original», or a name
  with no translation in any language («Zerø Sense»). A name carried as its
  original bytes leaves the row a DRAFT, so a person sees the gap while the page
  does not change and the AI queue does not see an untranslated sentence. The
  folded state is the lowest of the pieces (any draft → draft, any machine
  translation → machine translation). A paragraph whose every piece was locked to
  its original stays locked; one where only some pieces were keeps their original
  bytes inside the composed translation and is marked human-only. A genuinely
  half-done paragraph is left alone and is finished by translating the sentence
  in the bar or with AI. **The page never serves half of it:** until the composed
  row has a translation the pieces go on serving their own, a composed
  translation is written to the page whole or not at all, and a failure leaves
  the old behaviour exactly where it was. The per-run rows are never deleted — they
  stay as tombstones — **but that does not make going back to 0.7.x safe, and it is
  not supported:** the same update moves translations to content keys 0.7.x does not
  compute, so a 0.7.x build no longer finds them. Take a backup before updating (see
  «Upgrading from 0.7.x», above). A post saved before the pass reaches it carries its
  own work at that save; a post restored from the trash is carried on restore.
  **The cost, said plainly:** a composed row is a COPY. Content addressing no
  longer ties it to the pieces it came from, so a run that two paragraphs shared
  was one translation and is now two. And locking such a sentence is
  all-or-nothing: the bar sends the paragraph together with its pieces and the
  server locks every one or writes nothing and says «could not lock all of it»,
  because a half-done lock served the old per-run translation under a chip
  claiming the original. Measured against a real database,
  `tests/paragraph-carry-check.php`, 39 of 39.
- **Every link and every emphasis in a sentence is named at rest, and can be
  moved or taken out.** Under the field of a station card — in the translation
  bar and in the Translation Manager alike — a paragraph that carries tags now
  shows a band of chips, one per mark, each saying what it IS («internal link»,
  «external link», «bold», «italic») and where it stands, with the original's
  words on hover. Select the words a mark belongs to in your translation and
  press its face to MOVE it there; press «remove» to take a mark out of this
  language, and «put back» to restore it — with nothing selected it goes back
  where its words were and tells you to check it. Until now the chips existed
  only on the recovery screen that appears when a paste has LOST marks: at rest
  there were pills and not one of them said what it was, and a translation
  missing any of the source's tags was refused by the server outright.
  **This amends 0.7.0's «a translation that loses or invents one of those marks
  is refused»**: taking a mark out is a translator's decision, not authorship —
  it adds nothing and points nowhere — so the server now accepts a translation
  whose tags are an ordered, BALANCED subset of the source's. Balanced is not a
  detail: a plain subsequence accepts six broken shapes (`<a href=x>t</strong>`
  among them), nothing downstream balances them, and an unclosed `<a>` swallows
  the rest of the page. The tolerance is per row and explicit — it opens only for
  a save that carries the marks a person cleared on a chip, so «a decision on a
  chip, never a keystroke» is now the server's rule and not a convention of the
  browser's; deleting a pill with Backspace still sends you to the placement
  screen, as before. **What stays refused for everybody:** adding a tag,
  repointing a link, duplicating a mark, an unbalanced list, nesting. (Reordering
  two marks was refused too until later in this release; see «A translation may
  put the inline tags of its source in another order», below.) **And losing one
  stays refused for everything that is not a person on a chip:** the AI (a model
  that loses a mark has not decided anything), an agent over MCP (`cleared` is
  stripped from every entry it sends, as `post_id` always was), XLIFF and CSV
  import, and the migration itself. WPML's importer, which wrote without asking
  any of this, now asks and files what fails as a draft instead of as approved.
  Two things the band will not do: a link carrying a value the page fills in has
  no «remove» and says why, and marks nested inside one another — «bold AND a link
  over the same words» — are not drawn as pills at all, so such a row goes back to
  a plain text box.
- **Yoast SEO's JSON-LD is served in the language of the page.** The readable
  text of its graph — name, description, headline, breadcrumbs — follows the page,
  and only while Yoast prints the head: measured on a throwaway Yoast 28.4 site,
  the graph filter never runs inside the building or saving of an indexable, but
  Yoast's optional schema aggregator cached the filtered graph under a key with no
  language and served the Spanish copy on the English route. The guard closes
  that; the cost is that `yoast_head_json` over REST keeps the source language.
- **A translation the content-key update set aside is offered back where its row
  is.** When two paragraphs that used to be two rows become one (see «A sentence
  is the same sentence whatever its links wear», under Changed), one text survives
  and the other is kept, never deleted: every translation a person wrote, a file brought, or
  anybody approved. Each kept text appears under its own row in the translation
  manager and on the translation bar, on the same line the recalled pieces use,
  saying who wrote it and whether it was being served, with **use this** — it
  fills the field, your save writes it, and the copy is spent in that same save —
  and **discard**, which asks exactly what overwriting that text would ask, so
  nobody can throw away through one door what the other refuses them. wp-admin
  says how many are waiting the first time, and `wp zero-lingua set-aside
  list | restore | discard` does the same from a terminal, where restore always
  lands a draft and says so.

- **A Gutenberg image block can show a different picture per language.**
  `core/image` used to translate only its alt text and caption. Its picture is now
  a translatable value too, stored as the attachment's URL (the same way Etch's
  dynamic image is). When the translation is another library image, the page
  serves that attachment at the size the author chose, and WordPress rebuilds its
  srcset, sizes, width, height and loading hints from it; the lightbox opens the
  translated picture. A translation that is not a library image is served as a
  plain `src` without the source attachment's id, so nothing on the page points
  back at the original picture. The new row does not count against completeness
  until someone enters a picture for a language.

- **Settings → exchange → «not on any page».** Administrators see the texts no page
  prints any more that still carry translations, and remove them one at a time, with
  a five-minute undo.

- **Set actions are resolved on the server.** Approve, translate and lock take a
  selector — a scope, the languages, a status in the panel's words, a search, or
  explicit targets — with a dry run on the same endpoint, a cursor to continue, every
  refusal named by identity, and their own undo token. Translating a document, a
  handful of strings or a forced re-translation runs immediately; larger sets are
  queued as one job per selector, language and user, which can be tracked and never
  pays twice for what another run already translated. «Clear all» and «publish» return
  their own undo too. `zero_lingua/batch_hash_cap` now limits one action, and only
  when you set it. MCP gains the server side of `translate_set`, `approve_set` and
  `queue_status`; `approve_item` reports what it refused; `pending_overview` also
  speaks the panel's status words.

- **A pasted link's pair can be undone before the paragraph is put back together:** its
  chip offers «not this one», which returns the link to waiting with its words as plain
  text, so a crossed pair is fixed where it is seen.

- **MCP agents act on sets, not lists** (`@zerolingua/mcp` 0.3.0). `translate_set`,
  `approve_set` and `queue_status` take a selector — a scope or targets, the languages, a
  status in the panel's words — and the server resolves it: a dry run gives the number
  first, approving follows a cursor to the end, translating runs in the request or queues
  a job the agent follows, and whatever was not done comes back by identity.
  `translate_batch` is deprecated and keeps working; `approve_item` stays the way to
  approve one page and now names what it refused. The set tools need this release on
  the site.

- **A translation may put the inline tags of its source in another order** (the second
  link first). The bar, the Translation Manager, AI, imports and the MCP twin all save
  it; each row records which source tag each moved tag is (`mark_order`, a new column in
  schema 13), and the served page, the bar and the manager follow that record, so every
  link keeps its own destination even after the links are restyled or repointed.
  Adding, dropping (except by an explicit chip decision), duplicating or un-nesting tags
  is still refused.
- **The builder's «approve N drafts» offers the same five-minute undo** as the
  translation bar, in the toast area.

- **SEOPress's JSON-LD** (the WebSite and knowledge-graph Organization blocks) serves its
  name, alternate name and description in the page's language.

- **A correction in one paragraph is offered to the others that say the same.** A
  composed paragraph is a copy of the pieces it came from, so a word fixed in one no
  longer reaches another that shared it. After a save, the station card and the
  translation manager's row show «Where else»: the other composed paragraphs whose
  original has the same words and whose translation still reads the old ones, with the
  page each is on, and **apply here** writes one at a time — a person decides, per
  paragraph; past twelve the list says the words are too common to go through. A
  one-word correction looks for nothing: the card says it is a term and, to whoever
  manages the glossary, offers to add the pair there. Beside a composed paragraph, its
  pieces as they were translated one by one come back as a suggestion, and **use this**
  only fills the field. And «approve all» — in the bar, the manager, the matrix and over
  MCP — leaves as a draft a paragraph the update carried with words of the original
  still in it, and says so: «1 stayed a draft — it still has words from the original;
  approve it on its own.»

### Changed

- **Chinese, Japanese and Korean words of one or two characters are collected.** A value
  whose letters are all Han, Hiragana, Katakana or Hangul is exempt from the two-character
  minimum, so «首页», «登录», «検索» or «검색» on a site with one of those languages as its
  source reach the panel instead of staying untranslatable. Every other script keeps the
  minimum («OK», «Nr», «A中» stay out). Existing content picks them up in the 0.8.0
  re-collect pass.

- **An agency file leaves a locked translation as it was, and says so.** An XLIFF or CSV
  import no longer overwrites a translation whose lock is on — since the lock turns on by
  itself when a person edits a translation, that was a person's text being replaced by a
  draft, with the page serving the source language until someone approved it. Identical
  text still counts as imported; a changed one over a locked row is left alone and counted
  («2 locked translations were left as they were — unlock them to import.», in the panel
  and in `wp zero-lingua import`). The lock is read from the site, never from the file.
  The XLIFF export marks those units `translate="no"`, per row and per slot; the CSV
  export is unchanged, and the JSON backup still restores text and lock as they were.

- **The station navigator's arrows stay put.** The seat between «prev» and
  «next» is a fixed 24ch box instead of sizing itself to each station's name,
  so stepping the ring is pressing the same spot, not aiming; the excerpt clips
  inside it and stays whole in the title. The count reserves five glyphs so
  «10/12» does not move the arrow either. Guarded by position in
  `station-navigator-crumb`.
- **The control row, tuned on the canvas.** The arrows that walk the
  backlog are 32×32 buttons with a hairline, the same family as the AI button,
  instead of a 22px ghost glyph; the language seat gives back the air its name
  never used (20ch, arrows kept); and the AI button says how many it will
  translate — «Translate 5 with AI» — the deck's own number.
- **The language arrows never hide.** With one language (or a page with
  nowhere to hop) they used to vanish and leave the name alone in its seat;
  now they stay and go grey, the same rule the backlog arrows and the deck's
  glyph already follow. Reversal of the 2026-08-30 «arrows that lead nowhere
  are not there» rule, by Marco.
- **From the source view, one target is enough.** On a one-language site the
  language arrows sat grey over the only hop that mattered: the guard counted
  «two or more in the ring», and the source is never in the ring. The arrows
  are live whenever any language is not the one you are on, and from the source
  «next» is the first target, «prev» the last.
- **The language ring passes through the source.** «Next language» walks the
  same sentence through every language the page has, the original included;
  it sits first in the ring, so from the last target «next» comes home. With a
  source and one target the arrows are live everywhere. Reversal of the
  2026-08-29 «the source is a section of the menu, not a destination», by Marco.
- **The model list is asked of the provider instead of maintained by hand.**
  Claude, OpenAI and Gemini all publish their catalogue, so Settings → engine
  now offers what the vendor actually has — a model released this morning
  included — cached for twelve hours and refreshed from the engine tab, never
  from a page render. DeepL has no such endpoint (measured) and keeps its
  shipped list. **The fresher list only ever widens the dropdown**: it never
  changes which model a site translates with, never reorders or relabels the
  shipped entries, and never empties the select — with no key, a vendor down,
  or nothing cached, the list this plugin ships with is still the floor.
- **Everything the plugin persists is declared in one place, and the
  uninstaller types no name.** Three times in a week a new row reached `src/`
  without its line in `uninstall.php` — Woo's attribute-label seal, the
  admin-label migration rung, the model catalogue's two transients — and each
  time the drift stage caught it, which is a net that still depends on somebody
  running it and then editing a second file. First the migration rungs:
  `uninstall.php` loads `Core\Migration` by file and reads them from
  `Migration::TABLE`, so a rung cannot arrive without its purge. Then the rest:
  `Core\Persisted` names the 38 scalars the plugin actually persists (27
  options, 5 transients, two transient roots, one LIKE root, three cron events)
  in six classifying lists, the thirty classes that used to spell a name now
  read it from there, and `uninstall.php` derives options, transients, roots
  and cron events from it — only the tables, the meta keys and the frozen
  `zs_lxe_` half stay written by hand. A `LIKE 'zl_%'` wildcard was measured and
  refused: on the dev site it matches `zl_topic_children`, WordPress' own
  taxonomy-hierarchy cache for a taxonomy whose slug starts with our two
  letters. `Persisted::KEEP` is the explicit place for «we write it and keep it
  on purpose»; it is empty, and the gate pins it empty. Proven by uninstalling
  for real: options 46 → 4, transients 26 → 2, tables 5 → 0, and the two
  foreign control rows survived; two rows declared only in `Persisted`, with
  the uninstaller byte for byte the repo's, were purged too. The drift stage
  goes from four uninstall rows to eight, one of them reading the live
  `wp_options` table.


- **The translation bar has two regimes.** While a language is offline the band
  offers one act — «publish ca», whenever it is offline, with the figures beside
  it; once live there is no gate at all and «approve all N» and «Translate N with
  AI» stand together, each carrying its own number. The full-line «Approve &
  publish all» and the two-click arming it needed are gone. The bar accepts the
  language rail's rule rather than keeping a stricter one of its own: two doors to
  the same act, with different conditions, was the contradiction this settles.
- **No hidden menu on the bar: a reason brings its button.** «re-translate N»
  appears only while the deck says «N changed at source» (the string's own clock
  against its translation's, a number the bar already had), «clear all
  translations» only while the language is offline and never on a published one,
  and «approve all» is absent — never greyed — when there is nothing to approve.
  The meter's numbers stay unpressable: a count is a readout, not a control.
- **The deck's row is a readout again, and the language chip is its name between two
  arrows.** The small fold chevron that folded the open translation is gone; close a
  station with Escape, or fold the whole bar (double-click its empty band, ⌥↓). The bar
  keeps the same height in every language: the deck now declares its own band.
- **A text station is one line at rest, and the page is where you compare.** The card no
  longer holds a form while you read: at rest it says what the station is (paragraph,
  heading, button…), names it with its original, its state, and — only when there is
  something to approve — «approve». Hold «Original» — or ⌥ / Alt alone, anywhere, even
  while typing — and the page itself shows the original in place, with its own
  typography; let go and the translation is back, untouched. A click opens its editor in
  the bar, starting from the current translation. A long paragraph is written in the bar
  instead of being sent to the translation manager.
- **What the page does not show is drawn where it lives while you work on it.** With a
  station open, a `title` or `aria-label` appears as a tag on its element (a dashed frame
  marks an element with no visible box), and an image's alt and a link's destination are
  said in the status bubble on the bar's top edge. Holding «Original» flips these to the original
  too, and nothing is left on the page when the station closes. Alts, links and the
  page's own attributes get the same one-line card as text, with plain fields and the
  note that an attribute takes no links or emphasis; the line says which part is still
  missing. The open station is framed on the page, the station navigator never prints
  markup, holding shows the reference language when one is chosen (Shift for the
  original), and a translation that can be recovered is said on the line with its button.
- **A paragraph's links and emphasis are edited as what they are.** In the bar's editor a
  placed bold reads bold, italics italic and a link underlined — no pills in the text and
  no band of chips below it. Select words and a small menu offers the original's marks
  that are not placed yet (or «move here» for a placed one); with the caret in a mark its
  popover says what it is, where a link goes («/es/enlaces/ · localized automatically»)
  and offers «remove». A link inside a paragraph goes where the original's goes, and the
  popover says so. What is not placed yet sits in one line under the field, each mark a
  button; a paste that lost marks is placed there too. The saved translation is byte for
  byte what the previous editor saved. The translation manager and the Etch canvas keep
  the pills and chips for now.
- **The original, held or kept, and ⌘⏎ approves from anywhere.** Holding ⌥ (Alt) on its
  own shows the open station in its original, in place — also while you type in the bar,
  because a modifier types nothing; with no station open, the whole page. «Original |
  Español» beside the language (on a Mac, also a tap of ⌥ alone) keeps the whole page in
  its original until you choose the language again: across stations, through the editor and while you type in the
  bar, which keeps what you type and puts it back when you let go. The band says it by
  language name, with «back to Español». On Windows and Linux a lone Alt stays the
  browser's; on a busy page a ⌥ chord never flashes the original. AltGr keeps typing,
  ⌥←/⌥→ and ⌥↓/⌥↑ keep their meaning. ⌘⏎ / Ctrl+⏎ approves the open station wherever
  the focus is.
- **One place to type: the bar. The page follows.** Clicking any station's words — a
  heading, a menu item, a link's or a button's words, a paragraph with links or emphasis,
  text the page shows tiny, in capitals, hidden or low-contrast — opens its editor in the
  bar with the caret at the letter you clicked, beside everything else it is (a link's
  destination, a title or aria-label); an image opens its alt. The page is never
  editable: it follows the field as you type (a paragraph keeps the original's tags; a
  typed `<b>` stays text). The arrows review without editing, so ⏎ approves and ⌥
  compares; F2 edits a station reached with them. Escape leaves the edit and keeps what
  you typed, unsaved, then closes the station; leaving the bar without saving puts the
  page back exactly as it was served. No approve publishes while the station has unsaved
  edits: the button, ⏎, ⌘⏎ and «approve all» all say «Save first».
- **The bar's key badges are legible.** esc on «done» and ⏎ on «approve» share one badge
  in the interface's font, centred; «done» is as wide as its word.
- **Where a link goes is said in a status bubble on the bar's top edge,** like a
  browser's, instead of being drawn on the page — a menu item no longer moves out of line
  when its station is open. Holding ⌥ shows the original's target there.
- **The paragraph field draws each mark by its own format.** Bold is bold, italic italic,
  a link underlined; a mark with no look of its own (a span, an abbr…) gets a faint
  dotted underline. Marks are named by their words — in the selection's menu, in what is
  not placed yet and in the line of the mark under the caret («1 “palabras fuertes” bold
  · move here»); the original's words, marked, while the translation has none.
  The original's tags inside the sentence are a switch in the editor («tags in the
  sentence», off by default, remembered per browser); with them on, drag a tag — or
  press ⌃⇧←/→ (Alt+Shift+←/→) beside it — to move it. Select words and pick a mark, or
  press its number, to wrap them or move a placed one there: the menu lists the
  original's marks in the original's order, and the numbers never move. Mark controls
  are at least 24 px. The saved translation is byte for byte what the previous field
  saved.
- **A link inside a paragraph can go somewhere else per language.** The destination is
  stored beside the translation, never in its text, with the same scheme allowlist as
  the Etch and button URL versions; it is served whether or not the paragraph is
  translated, and it wins over the automatic localization of internal links. It
  travels in the JSON export (not in XLIFF or CSV, which go to translators).
- **A station's switches say what they do and are always in sight.** On the station line,
  «Don't translate» (serve the original here, in every language) and «Lock» (only people
  write here — the AI never rewrites it) are checkboxes with their words, with no need to
  point at the line; the house's focus ring marks them and the line's buttons, and wins
  over a theme's own ring (ACSS).
- **The original stays in sight while you type:** one dim line over the editor with the
  sentence being translated, its links and emphasis drawn by their format — also for
  plain texts and on a phone. The field's note shows the first three times a paragraph
  field opens in a browser; the bar's «Help» keeps it. «Discard this paste» says what it
  discards: «Discard what you typed» when nothing was pasted.
- **The bar says what each control does.** The deck is the meter, the counts, «Español is
  live» and the linked pages as a link — no «this page», no locale codes, no «main›p»; the
  navigator shows the station's words in the language being translated. «Approve N safe»
  approves only the drafts nothing flags (an original changed since, a translation set
  aside, a mark not placed, words left as in the original, numbers that differ), says
  how many need you and opens them one by one, with a five-minute undo; the manager and
  the canvas keep «approve all». «Translate N with AI» says «as drafts». The doors say
  «Console», «Manager» and «Help», with no hidden menu; on a narrow row the words give
  way to icons that keep their names. On a phone the row is two lines, the deck is whole
  and the page no longer scrolls sideways. The bar is at least 1200 px wide on a desktop
  and splits into two lines below a 1060 px window. In Etch's builder it never covers
  Etch's own Save at the far end of its toolbar: in a window narrower than about 1370 px
  it moves left just enough to leave it free.
- **While you edit a paragraph, nothing covers its text.** A status line on the field's
  bottom edge says which mark the caret is in, with the original's words and «remove»,
  and which marks are not placed yet, and takes no room when it has nothing to say; the
  link bubble is for the station at rest. Each of the paragraph's links has its own row
  under the field, named by its words («primera guía → /es/enlaces/ · other URL…»; a
  number only when two links read the same, the original's words, marked, while the
  translation has none), editable without putting the caret in the link. Pointing at a
  row lights its link in the field and on the page; the caret in a link lights its row;
  past four links, «+N more». The rows keep one line in every state, and opening an
  address doesn't make them grow; on a phone their buttons are icons. «other URL…» gives
  the link its own address in this language (a draft if you cannot approve), with undo.
- **An image's line says what it is:** a thumbnail and «image · file». Its alt — like a
  title, an aria-label or a placeholder — is edited in the same compact row as a link's
  address, in the interface's font.
- **A field that opens empty keeps its height** instead of collapsing to one line on the
  first keystroke.
- **The bar folds again.** Double-click an empty part of the bar, or press ⌥↓ (Alt+↓);
  folded, it is one small line with the language's name (and a wait's counter), and a
  click or ⌥↑ (Alt+↑) unfolds it. Each key goes one way only. Each browser remembers the
  choice. Folding closes the station it was showing. A fold remembered from 0.6.4 stays
  forgotten.
- **The bar is thinner** (about 8 px at 1600 wide), and the page ends right above it:
  no blank space under the footer. The room to centre a station exists only while one
  is open, so the last station can still reach the middle of the space above the bar.
- **On a phone the bar's row is two lines, with every word whole.** Below 732 px the
  row splits in two in every phase: the language and the station navigator above;
  «Translate N with AI» or the save pair, and the three doors, below. The language name
  and the button labels are never cut — only a long station name shortens — and every
  control can be pressed where it is drawn (at 375 px «next» used to sit under another
  button, and the save pair pushed three doors out of the bar). The bar is one line
  taller on a phone; from 732 px up it is one line, with its words whole too.
- **Above a phone's width the bar's words stay whole too.** Between 732 and about 880 px
  wide, «Translate N with AI» lost the end of its label while the station's name beside it
  still had room; now the station's name gives its room first, and the AI button, the save
  pair and the language name are always whole. Nothing changes from 882 px up, or with
  unsaved edits.
- **A line's switches appear when you point at it.** «serve source» and «human only»
  show at rest only when they are on; the ones that are off appear on hover or keyboard
  focus, over the end of the line, without moving it — about 100 px of the line back on
  every row. Touch screens keep both switches on show.
- **A paragraph with links is edited in the card's field, not on the page.** One
  row is edited where every other row with tags is edited: in the station card,
  with its tags drawn as pills and its chips beneath them. The in-page hot
  paragraph — the whole block turned into a single caret on the real page, with
  the pills painted over it — belonged to the per-run shape and is gone for these
  paragraphs; clicking one on the page, or stepping onto it with the arrows, now
  opens the card and leaves the caret in the field. Blocks the server does not
  compose are untouched and still become the field on the page. This is the one
  thing the whole-sentence row took away, it is written down as taken away, and
  it is meant to come back.
- **A sentence with tags reaches the model as marks, and an answer that loses one
  is reported instead of going quiet.** Both AI paths — the live batch and the
  deferred one on the batch API — now hand the model «Read our {1}privacy
  policy{/1} today.» rather than raw HTML, so there is never an href in front of
  it to translate, and the HTML is rebuilt from the SOURCE's tags on the way
  back. An answer that loses a mark was always refused by the write, but it was
  counted as «skipped», which the bar reads as «nothing to translate» — so a run
  where the model mangled every paragraph reported nothing at all. `refused` is
  its own number now, in the result, in the translate-batch response and in the
  queue's status, and the bar says it in words: «3 could not be placed: a link or
  emphasis went missing — try again, or write them by hand.» DeepL stays outside
  the marks rail.
- **The file you hand to an agency no longer carries the pieces of a paragraph
  the site now translates whole.** The per-run rows the migration leaves behind
  belong to nothing the site lists or serves. They used to travel in the XLIFF
  and the CSV — every composed paragraph twice over, its untranslated pieces as
  empty targets somebody would be paid to fill — and `wp zero-lingua translate
  --all` sent them to the model as work. Both leave them out. Coming the other
  way nothing changed: a file exported before the update still lands its rows,
  because there is no honest test for «this row is a leftover piece» at import
  time — a row with no owner is also a code string, also a trashed post's, also
  every row of a site that has not collected yet, so a clean restore would be
  swallowed whole (measured). A stranded draft on a row nothing serves is
  harmless and clears itself the next time the site collects; refusing a
  translator's file is not. **The JSON export is untouched: it is the
  backup, not the handoff**, so it carries every row and restores them, a
  sentence somebody narrowed on a chip included — measured, because the same file
  is refused by the strict rule an XLIFF gets, and a clean install is the only
  moment a backup is for. And an import with something to say stopped saying it
  on the failure channel, where a successful import read as a red error.
- **A mark's chip says what it is AND where it goes.** Two links in one sentence
  both read «internal link», so the band told them apart with a number —
  «internal link 1», «internal link 2» — which names nothing you can check: the
  only way to know which link a chip stood for was to hover it. Every link chip
  now draws its destination beside its type: the path when the address is this
  site's (`/contact`), the host when it is not (`example.com/handbook`), the
  address of a `mailto:` or `tel:` without its scheme, and a long path cut in the
  MIDDLE so its last segment — the part that tells it from its neighbours —
  survives. The whole address follows the words in the chip's title. A link
  carrying a value the page fills in shows what is written to the left of it and
  says the rest is the page's. And the number is now for twins only: a chip is
  numbered when another chip in the same band reads exactly the same, destination
  included, so an internal link beside an external one is no longer «1» and «2».
  The three bands that draw a chip — at rest, on the placement screen, and while
  hot-editing — share one face, in both the bar's house and the manager's.
- **The card says that an attribute takes no marks.** An `alt` or an `href` is not
  part of the sentence and cannot receive a link or an emphasis. That was already
  true and was never said: the rows simply sat there, under a band of chips, not
  taking part in silence. The attribute group now carries the rule in words, once,
  under its heading — and only on a card that shows marks at all, where the
  question can occur to somebody.
- **A translation pasted from Word keeps which words were the links.** The pasted
  text still arrives as words, but each pasted link now lends its words, in order,
  to the original's links still waiting to be placed — with the original's
  destination, never the pasted one. The placement screen shows each pair with its
  destination to check before putting the paragraph back together; a pasted link
  with nowhere to go stays plain text and is named «no destination». Bold and
  italics from Word are still ignored.

- **The languages have a page of their own, and the drawer reads in three words.**
  Settings grouped its tabs under «language & routes · translation · account &
  data», and the first group held one tab, «routes»: languages promised and no
  button for them, under a label long enough to break onto two lines. The groups
  are now **site · translation · account**, and **site** holds two tabs. The new
  **languages** tab — where the drawer opens — lists every language the site
  speaks: the source (its region is the site locale, said on the row) and each
  target with its URL prefix, region picker, a note when WordPress' own pack is
  missing, the visitors switch, **its place in the order** (arrows; the order is
  the one the language switcher shows, and could not be changed anywhere before)
  and remove, with «+ add language» under the table. **routes** keeps what is
  about URLs: the source prefix, x-default and the URL bases. **Formality and tone
  per language moved to Settings → context**, beside the site-wide register they
  override, and the rail's language card is back to the language as the site
  serves it — prefix, region, remove — with doors to context and to the new tab.
  Every control is the rail's own route and snapshot, so the pencil stays the
  quick door to the same data.
- **Hooks: `zero_lingua/…`.** Every public filter and action now fires under a
  slash-separated name — `zero_lingua/translatable_field` — matching the
  namespaces of Etch, ACF and Rank Math. **Nothing you have written stops
  working:** the old `zero_lingua_…` name fires from the same line, with the same
  arguments, and is deprecated rather than removed; it goes away in a major
  release, announced. The canonical chain runs first, so an old-style callback
  still has the last word — moving yours to the slash name is the whole
  migration, and `_deprecated_hook()` tells you once per request which ones are
  left. Full list in `docs/HOOKS.md`. Every hook this section names is written
  under its slash name; each still fires under its underscore name too, as a
  deprecated alias.
- **The wp-admin language filter folds in SQL.** «Needs translation» and «done»
  on a post list used to read one row per post × string for the whole post type
  and fold it in PHP; they now read one row per open string and one per post,
  with the lock and the source text travelling in the same read instead of as
  lists of hashes sent back to the database. Same posts on every screen; at 5,000
  posts × 40 strings a nearly finished site goes from 206,500 rows and a 120 MB
  peak to 7,000 rows and 5 MB, and a language nobody has started from 1.5 s to
  1.2 s with 10 MB of SQL down to 180 KB.
- **The strings panel and that filter stop sending lists of hashes to the database
  at all.** What the terms claim, and the verdict «this is not language», live in
  the schema now, so the cost of those screens stops growing with the catalogue:
  the pool query is 621 bytes whether the site claims 93 hashes or 20,000 (it was
  720 KB at 20,000), the post-list filter is 673 bytes in every state, and «needs
  translation» no longer loads every matching id into memory before paginating
  twenty. One schema upgrade, backfilled in batches and resumable.
- **The pending overview an agent reads (`/mcp/pending-overview`) stops writing
  the catalogue inside its own query.** The set of strings is derived from
  membership instead of travelling as a list of hashes: the request's biggest
  statement goes from 11,888 to 2,116 bytes on a small site and from 50,248 to
  the same 2,116 on a large one, and its total SQL no longer depends on how much
  the site holds. The response is unchanged.
- **A sentence is the same sentence whatever its links wear: changing a link's
  class, href or title no longer drops its translation.** This reverses what the
  paragraph entry under Added calls its cost («changing a link's href or its class
  … makes the paragraph a new string»), and what `core/paragraph` had always done.
  Restyling a link in the builder, or repointing it, used to make the paragraph a
  different string, and the page went back to the source language until somebody
  translated it again. The content key no longer carries the attributes of the
  marks inside a paragraph — 28 text-level tags, `a`, `strong`, `em`, `span`,
  `code`, `br` and their kin — so a class, an href, a `title` or a `rel` can change
  and the translation stays. The served page carries the link the source carries
  today: the marks are rebuilt from the current source on every render, so a stored
  translation can no longer serve yesterday's href, class or `title` either, which
  it silently did on core paragraphs, classic content, Bricks and the HTML layer.
  Images, iframes, buttons and inputs are deliberately left out: there the
  attribute is what the element shows or does, and changing it still makes a new
  string. Everything already translated moves to its new key on upgrade, with its
  translations, locks, memberships and stamps, in one background pass that
  finishes before the first post is collected; files exported before this version
  import under the new keys too.
- **Editing a translation by hand protects it from the machine.** Saving a
  translation whose text you actually changed turns its «hand» padlock on in the
  same write, so «re-translate» and a bulk AI run leave it alone; the padlock is
  the same one as always and you turn it off whenever you like, until your next
  edit turns it on again. Approving a translation without touching it, an import,
  the paragraph migration and anything a machine writes never turn it on, and it
  only turns on for somebody who could have pressed the padlock themselves.
- **What an agent writes through the MCP twin is stored as a machine's
  translation** — origin «AI», labelled `mcp` — so it loses to a person's text
  when two rows merge, never locks a row on its own, and the panel says «written
  by an agent (MCP)» instead of «AI». A write through the normal save route still
  counts as a person's: it is the door that decides, not the credential.

- **A media file's title is a site-wide string, like its alt text:** collected on
  upload and edit, listed under Strings, and served translated wherever WordPress
  prints the title. A title that shares its text with a post's string shares that
  row and takes the site-wide permission tier.

- **Schema version 13 adds `zl_paragraph_runs`**, which records which paragraph each
  piece belongs to and is written with string membership. The re-collect pass fills
  it; until that pass completes the answer is read from the pages themselves, and
  nothing is removed while a pass is pending.

- **Upgrading removes, once, string memberships left behind by deleted posts**
  (attachments deleted in earlier versions kept them).
- **The caption of a Gutenberg gallery with inner image blocks (WordPress 5.9+) is
  translatable;** galleries saved before 5.9 are left untouched.

- **The panel describes a set and the server resolves it.** «approve N drafts» and
  «translate N strings with AI» send a selector — scope, status filter, kinds or
  taxonomies, the language columns on screen — never a list of rows, and the number on
  each button is the server's dry run of that same selector. The word «visible» is gone.
  Approving a scope follows the server's cursor to the end, waits out the engine's
  cooldown by itself and stops honestly on «N of M · continue»; translating a whole scope
  enqueues and the dialog follows the jobs. The rail counts the whole scope («at least»
  when bounded); the search view offers no bulk action. Refusals are painted on the cell
  they name. The front-end bar acts on exactly the strings the page showed; the builder
  canvas acts on the document. Undo uses the token each action returns.

- **The language switcher's CSS is printed inline, and only for the design on the
  page.** It used to be a linked `frontend.css` of 6.2 KB: all four designs, two thirds
  of it comments, and a request of its own. Now a page with a switcher gets the base
  plus the design it draws, minified, in a `<style>` tag: 670 bytes for the list, 1.5 KB
  at most, and no request. The variables and classes are the same, so a theme's
  overrides keep working. In the Bricks builder every design is loaded, because the
  design can change there without a reload.

### Fixed

- **Bricks components that already existed when Zerø Lingua was installed are collected.** Component
  text was only collected when the component was saved in the builder, so a component made before the
  install had no row and served its source language — «See the menu of {term_name}» on every term.
  The re-collect pass now collects every component's text once, site-wide, and it is served translated
  with the tag's value, on a page and inside a query loop.

- **Toolset fields printed by Bricks are translated and counted like every other field.** The door
  listened for `toolset_…` tags, but Bricks names them `ts_…`, so their values were never translated or
  recorded there.

- **A Meta Box file, video or image field printed by Bricks no longer counts as the page's string.**
  Bricks prints a video or file field as a download link to the attachment, and an image as its title;
  every source render added that link to the page as pending work sent to the AI. It now follows the
  same type rule as the stored fields, and choice fields keep their labels.
- **Texts from a settings or options page printed by Bricks are one site-wide string, not a string of
  every page that shows them.** This covers Meta Box settings pages, ACF and JetEngine options pages and
  Pods settings pods. Term and user fields printed outside a loop now belong to the term or user they
  were read from, or to the whole site.

- **A Meta Box editor field printed by Bricks is translated and owned once.** Bricks prints a
  `wysiwyg` (Meta Box, CMB2, Toolset) through its editor formatter (paragraphs, curly quotes), so the
  printed text never matched the stored one. A wysiwyg inside a Meta Box group served its source in
  every language even when translated, and the first source render added its formatted copy to the
  post as a second, untranslated string, counted as pending and sent to the AI. The printed value now
  serves the stored text's translation inside the same paragraphs, and is never collected on its own.

- **Meta Box fields that hold no text of the post's no longer count as its strings.** File and image
  fields came back from Meta Box expanded into file names, MIME types, sizes and EXIF data, and
  numbers, dates, colours, passwords, map coordinates, icon keys and relations were taken as text too:
  all of it showed in the panel as work to translate and could reach the AI queue. Those field types
  are now left out when collecting (a group is decided field by field, a link contributes only its
  title); choice labels are still translated, and serving is unchanged. On an Etch site the noise
  collected since 0.7.x is removed by the update's own re-collect pass, before any page renders, so a
  site served from a page cache no longer counts it or offers it to «translate all» while it waits
  for visitors.
  A `select_tree` or `input_list` field now contributes its option labels too, including options
  declared as a value/label/parent tree.
- **A Meta Box definition is no longer translation work.** Meta Box keeps every post type, taxonomy,
  field group, settings page, relationship and view it defines as a post of its own internal type,
  with the configuration in its body (a post type's is about 2 KB of JSON). Once 0.8.0 began
  collecting bodies without blocks, that configuration became one string owned by the definition,
  counted and eligible for the AI queue (12 on a client site). A post whose type is registered,
  cannot be viewed and has no editor no longer owns its body, just as it already didn't own its
  title; `zero_lingua/title_is_admin_label` decides both.
- **Zerø Lingua's own SEO title and description keep a backslash when saved.** The editor box
  unslashed its value once and WordPress unslashed it again.

- **Saving a post twice in one request no longer gives it the first text's strings.** Membership is
  rebuilt from a per-post reading that is memoised for the whole request, so the second `save_post`
  of the same post in the same PHP process wrote the set read before the first one — and the rebuild
  is delete-then-insert, so the post ended up owning the old text's strings and none of the new ones.
  Silent both ways: the new strings had no owner (absent from the panel's post view, from
  completeness, from approve and from the AI queue) while the old ones went on counting against the
  post. It is the ordinary case, not an exotic one: WooCommerce saving a product and then its
  variations, an importer that writes a post and fills it afterwards, `wp post update` in a loop, any
  plugin that re-saves inside its own `save_post`.

- **A number on its own inside a paragraph no longer breaks the HTML seam.** On a default-language
  render, a page with text like `<p>We sold <b>139</b> units</p>` and an SEO meta the seam checks
  (a description, `og:site_name`) threw inside the output buffer: a 500 on some hosts, a page with
  nothing collected on others. Any future error inside the seam now serves the page unchanged and
  logs one `[ZeroLingua] The HTML seam failed…` line. Also: a glossary term made only of digits no
  longer aborts an AI batch, and a URL base made only of digits matches again.

- **Updating from 0.7.x says which old translations no longer fit, instead of silently serving the
  original.** 0.8.0 serves a translation only when its inline tags fit its source's; an approved
  translation written before that rule, with other tags (`<b>` for `<strong>`, a line break more), used
  to be served and would have fallen back to the source language without a word. The one-time update
  now keeps each one's text set aside, puts the row back to draft, and wp-admin says how many there are
  and where to review them. The update also waits for the database schema to be current before it
  moves anything, purges the page cache once instead of on every request that moved a row, and says
  what it could not move.

- **The WPML migration's cleanup no longer trashes what it did not import, and never deletes.**
  «move duplicates to trash» sent every WPML copy to Trash — products, variations, media and menu
  items included, leaving order lines and menus pointing at trashed posts — and with
  `EMPTY_TRASH_DAYS` at 0 it deleted them permanently, attachments' files included, while the card
  promised «recoverable». It now moves only copies of pages and posts whose original is live and
  whose content came in through WPML's Etch packages, and only after the import; with Trash off it
  refuses and says why. The card and the notice say, per type, what moved and what was left and why.

- **An Etch component's tag name is no longer collected as translatable text.** Each component
  showed its internal key («Callout», «ZeroLinguaLanguageSwitcher») as a pending string, counted
  as untranslated and sent to the AI. Etch's three internal component meta keys are now skipped
  when collecting and when serving; the rows already collected lose their owner in the 0.8.0
  re-collect pass and stop counting. A custom field of your own named `etch_…` is unaffected.

- **A translation bar folded before 0.7.0 no longer comes up folded and empty.** The grip that
  folded the bar left with 0.7.0, but every mount still read the remembered fold, so a person who
  had folded it got an empty box with no label and no way to open it (usable only while hovering,
  not at all on touch). The leftover memory is now erased when the bar mounts.

- **A missing key is not a down engine.** On a site with no API key the bar
  opened wearing «No API key configured — add one in Settings → engine.» for
  eight seconds instead of its subject, even over a page with nothing left to
  translate. The once-per-session engine probe no longer runs without a key
  (or with AI locked by licence): that state is already said beside the count
  («no API key») while there is work, and in Settings otherwise.
- **Bricks' AJAX answers in the page's language.** Every AJAX response under
  `/es/` came back in the source language — filters, «load more», infinite
  scroll, AJAX pagination, popups — because `bricksData.restApiUrl` is
  `get_rest_url()` and REST roots are deliberately left without a language
  prefix (`Routing\HomeUrl`), so what the first load had translated at
  `bricks/element/settings` reverted on the first click. `Bricks\RestUrl`
  filters `rest_url` and inserts the language prefix after the site root only
  for the `bricks/v1` namespace, while a non-default language is being served,
  with pretty permalinks; the site's REST root and every other plugin's keep
  their rule. A hand-typed POST to `/es/wp-json/…` had read green on
  3 September over a URL the browser never uses; `tests/bricks-rest-check.php`
  reads `restApiUrl` from the served `/es/` page and posts there, and
  `bricks-ajax.spec.js` clicks a real filter and intercepts the request the
  browser made. `BricksRestUrlTest`.
- **A Bricks form was served half translated, and the frontier's guardian never
  looked.** The drift check walked only the elements `Frontier::ALLOW` names,
  never the `filter-*` family claimed by pattern, and checked the root of each
  path, never a repeater's leaf against its `fields`: 61 verdicts nobody had
  been asked for, two claimed keys that exist on no element, and — the
  headline — `form.fields[].options` (the options of a select, radio or
  checkbox group), `errorMessage`, `passwordConfirmationErrorMessage`,
  `fileUploadButtonText` and `title`, unclaimed from the first day. A form
  served its field labels in Spanish with its options and its validation
  message in English; claiming is all or nothing, and this was half. The five
  are claimed, with the range filter's labels and placeholders, the select
  filter's Choices.js texts, the search filter's label and the submit filter's
  text; `value` and `name` are what the form SENDS and are denied, as are the
  family's meta keys and its punctuation. `tests/bricks-frontier-check.php` now
  walks every registered element the frontier claims by name or family, reads
  repeater leaves against `fields` and asks a verdict of every text field, and
  `Frontier::denies()` denies by the leaf's name too. The panel's note stops
  saying «filter option labels» — taxonomy filters were already served — and
  names what was not covered. `BricksFrontierTest` +4.
- **A definition's title is not content.** Saving one ACF field group left four
  rows in the memory — three field labels and the group's title — owned by
  `acf-field` posts no page serves: counted in completeness, sent to the AI,
  and translating them changed nothing a reader sees. The same class as a
  Bricks template's title («Lab Header» is what the template list calls a
  container, not what any page prints), closed for `bricks_template` first
  (`Bricks\Documents::titleIsAdminLabel()`) and then generalised in
  `Translate\AdminLabels`: the title of a post type nobody can view
  (`is_post_type_viewable()` false — ACF, Pods and Meta Box definitions,
  orders, coupons, variations, an unregistered type) is an administration
  label, with `wp_template`, `wp_template_part` and `nav_menu_item` kept by
  name because a menu item's title is the label the menu prints. Asked in both
  mirrors, `Collector::onSave` and `Status::postHashes()`, so they cannot
  disagree; `zero_lingua/title_is_admin_label( bool, string $type )` reverses
  it either way (documented in `docs/HOOKS.md`). A one-time sweep drops the
  rows nobody owns any more and leaves a translated one orphaned in plain sight
  rather than deleting somebody's work in an upgrade. `AdminLabelsTest`,
  `tests/admin-label-titles-check.php`.
- **Rows follow the claim: a page nobody re-saved after an update no longer
  owns strings the memory never saw.** Membership is computed live
  (`Status::postHashes()` walks the content on every ask) while `zl_strings`
  rows are written only when a collector runs, at save. The two agree until the
  claim widens — and the Bricks frontier went from 40 to 48 elements in one
  night: every Bricks page not re-saved owned strings without a row, so the
  panel did not list them, the bar counted them, the AI could not reach them,
  and one carried a translation with no source. Twenty hashes in 7 of 55 posts
  on the lab; zero on the dev site, because the seed re-saves its fixtures on
  every gate, which is exactly why the gate did not see it. `Core\Recollector`
  is a queue keyed by the SHAPE of the claim — `Frontier::shape()`, derived from
  the frontier's tables, plus a `SHAPE_VERSION` for everything claimed outside
  Bricks — and when the stored shape differs from the current one a pass runs
  over every post in batches of fifty: ten seconds on `admin_init` for an
  administrator, twenty from a WP-cron event that re-arms while work remains, a
  `GET_LOCK` between two runners, and per post exactly what a save does, in
  `save_post`'s order. A site upgrading to 0.8 has no stored shape and collects
  once in full. `zero_lingua_recollector()->drain()` takes it to the end from
  WP-CLI. The invariant — no post owns a hash without a source row — is a stage
  that fails, `tests/ownership-rows-check.php`, over every post of the site and
  not the fixtures; `tests/recollect-check.php` and `RecollectorTest` pin the
  mechanism.


- **The HTML seam no longer undoes a deliberate refusal.** «The structural layer
  serves first and the seam takes what is left» was built only halfway: the seam
  skipped what the structural layer HAD served, and nothing told it what that
  layer had been offered and turned down. So a component property the type gate
  refuses because it is not prose — a select's value, a number, a colour —
  printed verbatim by the render and then found as plain text on the finished
  page, was translated by the seam anyway, poison-pill translation and all. A
  per-request sink (`Translate\Refused`) now makes a refusal as invisible to the
  seam as a served string, in both directions: the seam neither serves it nor
  collects it. The recording sits where refusals actually happen — the four
  points of the render walk that meet a value and pass over it — so the word
  «enum» appears nowhere in the code and a refusal of any type is covered, and
  `zero_lingua/translatable_field`'s promise feeds it too, because that filter's
  contract was exactly what the seam was breaking. Refusal is by TEXT and stands
  the whole segment down, because a run reading «primary · Hello» would otherwise
  leak the half a hash key cannot see. Locks needed nothing: the seam's only
  lookup already carries the locked-out and approved-only rules, proved by a test
  rather than assumed.
- **The translation manager warns about unsaved text on a row that has no
  translations at all.** The guard compared a snapshot of the row's translations
  against the edited one, and a row with none arrives from PHP as an empty LIST,
  not an empty map — writing a language onto it is legal JavaScript that
  `JSON.stringify` then ignores, so both snapshots read `[]` and the manager left
  without a word. Latent since the guard was written and invisible until 0.9,
  when the HTML seam began making global rows with no translations and one of
  them started arriving first. Curing it exposed an older defect it had been
  cancelling out: saving never moved the baseline, so after «approve & next» the
  manager refused to leave at all. The baseline now follows the store on save,
  exactly as it already did on clear.
- **The HTML seam no longer collects the WordPress toolbar.** `#wpadminbar` is
  printed INSIDE the front-end document for any logged-in user, so on a site
  whose editors browse the front end the seam was quietly filling the memory with
  control-panel chrome — as global source rows the panel then asked a human to
  translate. Measured on the dev site: of the 46 segments a logged-in render
  offered, **45 were the bar**, and it was never only core's own menus («New»,
  «Edit Page», «Customize») — it took every installed plugin's labels, this
  plugin's own toolbar chip and the tooltip of its translation bar, and the
  editor's display name and login, which is a row per editor spelling out a
  person. In a target language it was worse than clutter: the seam substituted
  its own rows into core's toolbar, fighting the translations WordPress ships for
  it. The bar and its whole subtree are now refused by the cutter, by ID
  (`Seam\Segmenter::REFUSED_IDS`), alongside `translate="no"` and `notranslate` —
  deliberately NOT as an entry in `zero_lingua/html_seam_exclusions`, because that
  filter REPLACES the shipped list rather than merging into it, so a site
  narrowing the seam to its own chrome would have silently re-opened the toolbar;
  and because it could not be written there anyway, the entries being `tag.class`
  and the bar's only class being core's browser-support `nojq nojs`. Nothing is
  deleted from any site that already collected such rows: they carry no
  translations, they are never served and never re-offered, and a blanket delete
  by producer mask would take real translated work with it on a site where
  somebody acted on what the panel showed them. `SeamSegmenterTest` +3,
  `HtmlSeamTest` +2 (both halves, each with the control that the same string in
  the theme's own body still works); `html-seam-check` +4 pins it against the bar
  the running WordPress actually renders, so a core rename cannot pass unnoticed
  behind a frozen fixture.
- **Walking every post no longer makes WordPress complain into the log.** The
  membership table can hold rows for a post type whose plugin is no longer
  active — an ACF field group, say — and asking `current_user_can( 'edit_post' )`
  about one makes core's own capability mapping call `_doing_it_wrong`, twice per
  post. Found by giving the new `translate --all` a debug window: the post type
  is checked before the capability now.
- **A translation that came back missing a protected term no longer loses a
  word.** The guard that puts do-not-translate terms back after the model has
  worked checked that every term it protected returned, but not the reverse: a
  marker the model invented was replaced by nothing at all, deleting a word from
  the sentence in silence. Only reachable through a hallucinated index before,
  and genuinely reachable now that masking and unmasking can be hours apart on
  the batch path. Refused on both paths.
- **The seam stops collecting the description a plugin builds out of the page
  itself.** An SEO plugin that derives a `<meta name="description">` by joining
  the page's own headline and first sentences and cutting at 160 characters was
  handing the HTML seam a string nobody wrote — and one that could never be
  served either, because a translated render regenerates it from a body already
  translated. All it did was exist: one more «untranslated» for ever, and a
  residue note no gesture could clear, on every page of every site whose SEO
  plugin works that way. A prose meta value that repeats two or more of the same
  render's own sentences is no longer collected; one sentence is a quotation, and
  a description somebody actually wrote that happens to reuse the headline is
  still collected as before.
- **Escape leaves the translation manager instead of doing nothing.** In the
  manager's own translation field the key was dead: the panel's global handler
  stepped aside for it, and nothing else claimed it, so a person who pressed it
  stayed where they were with no explanation. It now goes through the same door
  as every other way of leaving, which means the unsaved-text warning covers it
  too. The hole was old; what uncovered it was 0.9 giving «approve & next»
  somewhere to go on a page whose remaining rows are ones the seam found.
- **A link on the page being translated is inert from the moment the bar mounts.**
  The guard that turns a click into «here is where this goes, in this language»
  was installed inside the callback that builds the page's string map, so between
  the bar appearing and the strings arriving the page was still an ordinary
  browser: click a menu link in that window and it navigated away, taking the bar
  with it. Invisible until a machine was busy enough to widen the gap —
  reproduced by delaying the string request five seconds, which is what a run of
  442 browser tests does on its own. The guard and the link targets now load with
  the bar.
- **A plugin running from source no longer asks for updates it could not
  install.** The update channel's address was defaulted unconditionally while the
  key that verifies the manifest is only baked in when a release zip is built, so
  every checkout — the Bricks lab, any developer's machine — fetched the manifest
  on every update check, refused it for having no key it could verify, and wrote
  two lines about it into the log each time. The two were always one setting: the
  channel now exists only when the key does. A shipped zip is unaffected, because
  the build bakes the key; naming a channel yourself without a key still gets the
  loud refusal, because there you did ask for one.
- **The language switcher gets four designs — a list, a dropdown, a toggle and a
  floating corner — offered identically wherever you place it.** The switcher you
  already had gains one option: `style` in the `[zero_lingua_switcher]` shortcode
  and a **Design** select in the block's inspector and on the Bricks element. The
  one that matters is `toggle`: on a two-language site the switcher becomes a
  single control that goes to the other language instead of a list of one, and on
  a site with three or more published languages it draws the list — it never
  refuses to render and never cycles, so a control you clicked always leads where
  its flag says, and the count is of languages actually OFFERED, so a language
  that is not live leaves the toggle alone. The dropdown is a native `<details>`
  disclosure with no JavaScript at all; the floating design pins the list to a
  corner through CSS variables you can move, and deliberately makes no attempt to
  dodge your theme's own sticky furniture — that is a guess that goes wrong per
  theme. One renderer still, four doors, no second spelling to learn: hiding the
  current language is still `hide_active`.
- **No link in the switcher is left without a name.** Building it turned up a
  hole that had been there all along: with names hidden, every language was an
  `<a>` whose only content was a flag with an empty `alt`, so a screen reader met
  a row of links it could not name. The flag's `alt` is now the language name
  exactly when the name is not written beside it, and never both. The switcher is
  also a labelled `<nav>` in every design, the current language is announced as
  current, and a switcher with nothing to offer renders nothing at all rather
  than an empty landmark.
- **What a page shows but has no translation for now reaches the AI queue by
  itself — if you asked it to.** The HTML seam already noticed text on pages
  built with tools the plugin has no integration for; until now that text sat in
  the memory waiting for somebody to press a button. It is handed to the
  unattended queue as one job per target language, at shutdown and never inside
  a render, so no page is slowed by it and nothing is translated inline. It is
  **off until you turn it on** in Settings → automation: discovering text is
  free, translating it is your API bill, and a site that merely installed the
  plugin should not start spending on text nobody asked to have translated. The
  month's budget stops it BEFORE a job is created rather than piling up work
  that cannot run — otherwise every render of a busy site would add a row to a
  queue that cannot drain. And observed text is published automatically only
  under the GLOBAL auto-approve toggle: the seam's idea of who owns a string is
  a guess (a header seen on one page belongs to whichever page happened to
  render it), so a trust granted to one post type must not reach a footer.
- **The seam's waiting room says when it is full.** The store that holds text
  seen once, waiting for the second sighting that makes it a row, turned work
  away in silence when it hit its ceiling. It now says so — a filter on every
  request that refused something, and one log line from the request that crossed
  the line, not one per page view afterwards. The ceiling stays at 300, now
  measured rather than assumed: a real page adds two entries, and raising the
  cap to a thousand triples the write cost on exactly the renders that are
  filling it. Measuring it also corrected a claim in its own documentation — the
  store never empties, because a shape that changes on every render leaves a
  marker behind so it is not offered again.
- **The unattended queue can do its bulk work through Anthropic's Message
  Batches API — half the price, results in hours — without anyone waiting on
  one.** Turned on with the `zero_lingua/ai_batch` filter (off by default, Claude
  only), the queue submits its jobs as a batch instead of one live call per
  chunk and polls from the cron run it already had: no new scheduler, no new
  setting, no new row in the database. Interactive translation never goes this
  way, whatever the filter says. Every landed translation passes exactly the same
  validation as a live one — placeholders, inline marks and SEO variables all
  still have to survive — because that gate is now one piece of code both paths
  call rather than two that could drift. Its tokens land on the same monthly
  budget, which is asked BEFORE a batch is submitted, since submitting is
  spending — and a batch never commits more than the month has left: requests go
  out only while their summed worst case (bytes plus `max_tokens`) fits the
  headroom, and what does not fit follows one guarded call at a time once the
  batch lands. A request the engine reports as failed, and a batch that has not
  delivered within 24 hours, go back to the ordinary one-call-at-a-time path and
  the queue says so. It trades latency for price, so it earns its keep on sites
  with tens of thousands of strings and not on small ones.
- **The JSON-LD a search engine reads is served in the page's language.** A
  crawler reads the schema graph, not the paragraph, and translating the `<head>`
  never reached it: on a Spanish page with Slim SEO the `Article.headline` still
  said «First news item», because that vendor reads the post title off the object
  and never fires `the_title` — while the correct translation sat in the memory
  being served in the `<title>` two nodes above. Each vendor's finished graph is
  now amended on its own OUTPUT filter, translating only the readable members —
  `name`, `description`, `headline`, `alternateName` — and never an identifier,
  URL, SKU, price, date or enumeration. Those are refused by never being asked
  for, an allow-list rather than a deny-list, and that is precisely what protects
  a price: WooCommerce's is the string `"1200.50"`, so any rule that judged the
  VALUE would have rewritten it into the served notation and told Google a
  different number. A person's name is left alone too, and nothing is ever
  collected from a graph — every readable leaf is a copy of a string that already
  has an owner elsewhere, so the lookup costs nothing. **Yoast's filter is on,
  and guarded**: it was held back until Yoast's write path had been read and
  measured, and its graph is translated only while Yoast prints the head (see
  «Yoast SEO's JSON-LD is served in the language of the page», under Added).
  `zero_lingua/jsonld_filters` adds a graph filter for a schema plugin the engine
  does not know.
- **Zerø Lingua speaks WP-CLI: `translate`, `status`, `export`, `import` and
  `recollect` (and, later in this release, `set-aside`).** The commands wrap the services the translation panel
  already drives, so there is no command-line behaviour to learn and no second
  implementation to drift. Every one demands a user — `wp` runs as nobody, so
  without `--user` they all refuse and say why — and each asks exactly the
  capability its panel twin asks, down to the review ceiling: someone who may
  edit a post but not publish it queues drafts, not live translations, and the
  two site-wide commands are deliberately stricter than the panel rather than
  looser. `translate` puts work on the background queue instead of holding a
  terminal open for hours of model calls (one call was measured at 270 seconds),
  with `--now` to drain it in place on a site without cron; `--dry-run` shows the
  size of a job before it costs anything, `import` says what it will write before
  it writes it, and every refusal exits non-zero rather than printing a complaint
  over a silent success. The five are listed where a site owner can find them —
  Settings → exchange, beside export and import, with the `--user` rule and a
  line to copy — and in the README, not only in HOOKS.md.
- **Strings the plugin recognises on a finished page are visible and
  translatable everywhere the panel works.** Rung 5 could already read a
  builder's HTML and serve translations back into it, but the rows it created
  were invisible: a page built with a tool the plugin does not integrate with
  listed none of its own sentences, the Strings door showed that text as an
  unnamed heap, and the front-end bar offered nothing to click. Those rows now
  belong to the page that was being rendered when they were found — which fixes
  something worse than invisibility: what a post owns is recomputed by
  re-reading the post, so it could never find a row whose only home is finished
  HTML, and the next save of that page silently deleted every one of them. They
  say «seen on the page» wherever the panel names what a row is, they are counted
  and filtered under their own kind, and on the served page they are editable in
  place like any other station. Text whose markup wraps a link is the one
  exception and it says so: it stays in the translation manager, where a sentence
  with tags inside it is edited with its tags drawn as pills.
- **A repointed link could pass the structure clamp when an earlier attribute
  carried a `>`.** The tokeniser that reads a sentence's tags ended a tag at the
  first `>` — including one inside a quoted value. For `<a title="a > b"
  href="/keep/">` the token was `<a title="a >`, so the href sat outside what the
  clamp compared, and a translation that REPOINTED that link, to anywhere, was
  accepted and served. That clamp is what stands between a stored translation and
  the page on every write path there is: the bar, the Translation Manager, an
  XLIFF or CSV import, an agent over MCP, the AI. Quoted attribute values may
  legitimately carry `>`; the tokeniser reads them as values now. Measured
  2026-09-11 on the one shape that produces it, and fixed before any row could
  carry it.
- **Bricks asks whether a translation kept the page's shape — it never did.** A
  Bricks rich-text setting is one row with its tags inside it, and the only thing
  between a stored translation and the served page was `wp_kses`, which judges
  protocols and says nothing at all about structure: a translation that invented
  a tag, pulled one out of its parent, or arrived from an old import wearing
  markup of its own went straight onto the page. The Bricks rail now asks exactly
  what an Etch paragraph asks before it rebuilds — the tag NAMES, omission allowed,
  so a sentence a person narrowed on a chip still serves; in the source's order or,
  since «A translation may put the inline tags of its source in another order»
  (under Added), in another one that keeps the nesting — and a value it cannot
  stand behind leaves the SOURCE, which is what every other surface does with a
  translation it cannot vouch for. The element's own wrapper is part of the row,
  because Bricks stores the outer HTML: it is named on its own chip and carries
  no verbs. It holds the whole sentence, so it is not yours to move or take out.
- **A writer that runs while the engine translates no longer saves what it read.**
  Over REST under `/<lang>/wp-json/`, or inside a language switch, three writers
  were persisting a translation as if it were the source: `wp_update_term()` saved
  the translated term name (and the route collector stamped the translation's
  hash and pointed every language's route back at the source slug), a menu item
  saved its inherited title already translated, and the site tagline was
  collected as a source row. Each now puts its source back on the way out.
- **The one-time junk sweep no longer deletes a link's destination.** The
  `zl_pruned_v1` migration called every link destination a machine value and
  swept href/src overrides together with their approved translations; it now asks
  the same question the collector does. Reachable in the field only by a 0.2/0.3
  install that never loaded wp-admin as an administrator after activation.
- **`zero_lingua_get_translation()` accepts a regional language code.** It
  lowercased `es_MX` to `es_mx` and answered null; it now reads the code the way
  its sibling `zero_lingua_permalink()` does.
- **A noindex written straight to post meta leaves the sitemap at once.** WP-CLI,
  an importer or a bulk edit without `save_post` left the post in the sitemap
  until the cache expired; writing any SEO plugin's noindex key now clears it.
- **The docs said the current language was only known from `init`.** Measured on
  a real request: `zero_lingua_current_language()` exists from
  `plugins_loaded:20` and answers the resolved language from there on.
- **On a Yoast site, the English page no longer declares the Spanish URL as its
  canonical.** A first visit in a translated language after a Yoast update, an
  import or a fresh install saved that language's URL, title and tagline into the
  row Yoast serves in every language — over REST too. Those rows are now saved
  only from the source language. A row already saved that way is marked for
  rebuild on upgrade (next entry).
- **With Yoast SEO, rows a translated view had already saved with the translated
  URL or title are marked for rebuild once, on upgrade.** Yoast may then offer its
  own «SEO data optimization»; that is expected. Its schema aggregator also stops
  sharing between languages what a translated request built, and — with a
  persistent object cache — the home-page indexable a translated view constructs
  is no longer served to the other languages.
- **With the default language served under its own prefix (`/en/…`), a translated
  page no longer declares the source language's URL as its canonical** — nor as
  its `og:url` — on sites with Yoast SEO. Sites with Slim SEO or no SEO plugin
  were never affected: they build that URL from the permalink, which the link
  layer already localizes.
- **The upgrade pass finishes on sites without WP-Cron, and retries what it could
  not move.** A post that killed the request no longer repeats forever, a row a
  failed write left behind is retried and then named instead of lost, and a site
  that rolls back to 0.7.x and returns re-runs the move instead of leaving those
  rows unserved. Nothing is deleted to make room: when two rows collapse into
  one, the one that was being served stays served, and the other text is kept
  aside (see «set aside», above).
- **A translation somebody auto-approved could not be cleared by anybody**, an
  administrator included: the check asked for the literal «approved» and an
  auto-approved row never reached the question about rights.
- **«Where else does this appear» skipped a paragraph whose stored translation
  carried another occurrence's attributes**, and offered «the pieces, one by one»
  when they read exactly like the field. Both compare by what the text says now,
  the way the content key does.
- **The upgrade no longer strips the owner from a string a post still holds.** The
  one-time sweep that retires admin-label titles removed a (string, post) pair by
  the title's hash alone, so a text the same post also owns through a field lost
  its owner and was left as an orphan row. It now removes the pair only when the
  post no longer claims that text by any door.
- **Updating no longer hands media attachments ownership of their titles.** The
  membership backfill that runs after an update gave each attachment its own
  title, which saving a post never does; the next background re-collect took it
  away again, so who owned the string depended on which of the two ran last. The
  backfill now applies the same rule as a save, and removes those leftover owners
  on the next update.
- **Settings no longer wipes what you are typing when an earlier action
  finishes.** Creating an agent password and moving to another tab while it was
  being created rebuilt that tab when WordPress answered, losing a half-written
  site brief. A late answer now repaints only the tab that asked for it.
- **A post's custom fields can take their own translation.** When two fields of
  a page hold the same word — a German singular and plural, English «sheep» — the
  translation manager now offers a row per field, as it already did for a
  category's fields; before, a page served per-field translations that nobody
  could type. The translation bar keeps editing the shared text only.
- **A string nobody owns can be removed from the translation memory:** «remove
  from memory» on a Strings row, «discard» on a paragraph's old pieces. It warns
  when translations in any language go with it, asks the same permission as
  discarding a set-aside text, and can be undone for five minutes.
- **An error toast can always be dismissed.** With the floating console (front
  end, scoped strings window, Bricks) or the page overlay open, a toast's ✕ sat
  under them and could not be pressed. Every surface of ours on the page now
  follows one named stacking order, with messages above everything else.

- **Deleting a media file removes its string-membership rows,** so a string whose
  only owner was a deleted attachment no longer becomes untranslatable for everyone.
- **`/mcp/pending-overview` sends the same number of queries however many posts it
  scans:** 47 on the dev site, where a fresh request used to send 222 at 37 posts
  and 712 at 135.
- **The language switcher's names are never translated.** Each language is named in its
  own language on every page, but the HTML seam served «Español» on a Catalan page as
  «Espanyol» when the memory held a translation of that word (seen on a WPML migration).
  Every switcher link carries `translate="no"`, which the seam and browser translators honour.
- **Internal links written inside the content are localized when the page is served.** A
  link typed into a paragraph, a relative href in a builder element, a component prop built
  from the home URL (`/en/kontakt/`) or a URL fixed in a template used to lead a reader of a
  translated page back to the source language — the promise of 0.5.0 («internal links keep
  localizing automatically everywhere») only held for the URLs WordPress builds. Each internal
  href on a translated page now points at the same target in the page's language, keeping its
  query and fragment; a URL a translator set on purpose for that language wins; the language
  switcher, hreflang, canonical, files, `/wp-admin/`, `/wp-json/` and external links are left
  alone. One query per page. The bar's link chips name the target the page really serves, and
  «Internal · localized automatically» only appears when it is true («same URL in every
  language» otherwise). On a client's copy: 8 links on `/en/` pages had led to German URLs.
- **A query loop no longer costs one database query per field value.** On a translated
  page, a loop over posts whose dynamic data holds values the post does not own (Meta Box
  image, file or date fields, featured-image titles, term and option fields) looked each
  value up on its own; each object's remaining values are now read in one query, with the
  same page served. Measured on a client's machine listing (113 posts): 4,084 → 541 of our
  queries (0.7.3 sent 426).

- **The translation manager no longer warns about unsaved translations that do not
  exist** on pages and terms with per-field translations, and «approve all»
  approves a field's own draft instead of the shared translation.
- **When the SEO title equals the title, the translation manager no longer offers a
  per-field row on the SEO plugin's key** that nothing would read.

- **The HTML seam no longer collects what Bricks paints around a field value.** A
  text element holding `Price: {cf_price}` prints one text node, `Price: 1,299.50`;
  the label belongs to the Bricks integration and the value to the field door, but
  the seam read the join and, on the second source-language render, made it a new
  untranslated string — five per page on the fixture. The field door now tells the
  seam which text node each value it printed landed in, so that node is neither
  collected nor translated a second time. Text with no field value in it, and tags
  that are not fields, are still the seam's to take.

- **«discard» on a paragraph's old pieces no longer removes a piece the page still
  prints** (where the paragraph has no approved translation of its own) or a piece
  another paragraph uses, even one not composed yet; its tooltip says so. A single
  row that is a paragraph's piece is refused with a reason.
- **A removal's undo seat no longer covers an error toast's ✕;** both stack in the
  same corner.

- **A live toast no longer covers Etch's Save.** In Etch's builder an error toast
  took the top-left corner of the Save button; toasts now sit above Etch's action bar,
  lifted by the height Etch declares for it, and keep their usual corner elsewhere.
- **With the Ø menu open in Etch's builder, a click on Etch's side bar or action bar
  closes the menu and does nothing else.** It used to reach Etch, Save included, and
  leave the menu open. Etch's own dialogs still open above the menu.

- **Rank Math's Facebook, Twitter and breadcrumb titles no longer offer a per-field
  override row** in the translation manager that nothing reads.
- **Etch's `{this.image.title}` is served in the page's language** by the dynamic-data
  layer, not only when the HTML seam catches it.
- **The MCP server declares Node.js 20 or later,** which the MCP SDK v2 it runs on
  already required.

- **An error toast and the translation bar no longer cover each other.** On the served
  page and in Etch's canvas mode a toast sat over the right end of the translation bar;
  toasts now sit above the bar's top edge and follow it as a station card opens and
  closes.
- **With a popover open in the console docked in Etch's builder, a click on Etch's side
  bar or action bar closes the popover and does nothing else.** It used to reach Etch,
  opening its Content Hub or saving, and leave the popover open.

- **A bulk action's undo is stored as one small row per chunk** instead of one shared
  row rewritten by every chunk: constant cost per chunk, no row larger than a chunk, and
  two people running bulk actions at once no longer lose each other's undo.
- **On the translation bar, two marks of the same kind placed or moved into the opposite
  order keep their own destinations** on the page and in the save payload, instead of
  silently swapping back.

- **Approving a term, a menu or a form from the matrix approved nothing.**
- **With no language column on, «translate with AI» fell back to every language.**
- **A station's «clear» sent one request per row.**

- **With the add-language dialog or the settings drawer open in the console docked in
  Etch's builder, a click on Etch's side bar or action bar closes it** the way a click on
  its background does (a changed field in the drawer is still saved), and Etch no longer
  receives the click.

- **While an AI translation run's dialog is open in the console docked in Etch's builder,
  a click on Etch's side bar or action bar no longer reaches Etch;** the dialog stays open,
  as it does when you click its background.

- **Picking a post type from the «post types» dropdown closes the menu and its
  backdrop,** so the next click on the matrix reaches its cell.
- **A translation row with empty text no longer counts as translated:** a JSON loop or
  page with one reads «in progress», never «needs review» with nothing to approve.
- **Removed the panel-internal `POST /ai-queue` and `POST /undo-snapshot` routes,** unused
  since the selector landed (queueing goes through `/set/translate`; every action
  returns its own undo).

- **A translation row with empty text is treated as missing everywhere work is decided:**
  the translate dry run counts it, AI runs and the queue fill it, and approving never
  publishes it.
- **A set-aside translation whose marks were in another order is offered as written,**
  each link keeping its own destination, instead of being unusable or cross-linked.
- **In the translation manager, a field that inherits the shared translation follows it**
  as soon as it is saved, cleared or approved, and «approve & next» on it no longer
  writes an override.

- **With a persistent object cache, a translated home-page request running at the same
  time as a source one could hand the source page Yoast's home data built in the other
  language** (canonical and og:url pointing at the translated URL, translated tagline).
  Translated requests now keep their writes to that cache group out of the shared store,
  and the protection also covers REST requests under a language prefix.

- **The excerpt Etch generates for a page counts as part of that page:** it appears in the
  page's strings and in its progress, and saving the page no longer drops it.
- **On Etch-only sites, a text that appears when a page is shown belongs to that page from
  that first view,** without waiting for someone to save it; when the content changes, the
  next view moves ownership to the new text.

- **A translated page view no longer rewrites Etch's `etch_loops` option,** and can no
  longer change its source text. Etch saves that option on every request with what it
  just read, and on a translated page the safeguard that turns translations back into
  sources rewrote it every time, looking up the source of every translated leaf. When
  two leaves shared a translation («Home» and «About» both translated to «Inicio»), it
  picked one source for both, and one visit stored «Home» twice. A save that changes
  nothing is now not written, and a translated page runs neither that write nor those
  lookups.

- **A translated page reads its translations in a handful of queries, not one per item.**
  A loop's posts were read one post at a time, and the site template's, a component's,
  the JSON loops' and the site name's strings one string at a time. The posts a page
  queries are now read together with the first of them, and each of those groups of
  strings in one query, with the same page served. Measured on an Etch page in Spanish:
  our queries 89 → 28 with the fix above (311 → 248 in all; the same page in English
  runs 224) — some 60 round trips less per uncached view, which is 20–60 ms on hosting
  whose database is on another machine.

- **A translated page spends less time in the plugin before it is sent.** Four things it
  repeated on every render now happen once: the site's own address (asked 367 times on one
  Etch page), a JSON loop's translation (Etch reads the loops five times per page), the
  analysis of each string (asked when a field is collected and again when it is served),
  and the HTML sanitizer, which no longer parses text that carries no markup — 95 % of the
  strings on the measured site, none of which it ever changed. With the batched lookups
  above, a translated page went from about 30 ms to 10–18 ms over the same page without the
  plugin, and a page in the source language to within a few milliseconds of it, measured
  on an Etch site; what is served is byte-identical on every page in three languages.

- **A translated page makes a third fewer database queries, and a page in the source
  language less than half as many.** The settings a translated page reads are fetched
  together; the page's own address in every other language in one query; the structured
  data (JSON-LD) an SEO plugin prints, and the pieces of an Etch paragraph that has no
  translation yet, in one query each instead of one per string; the translated text the
  HTML pass compares against now comes from what the page had already read; WordPress'
  own theme name is no longer looked up as if it were text; and a setting checked on every
  request now always exists, so checking it costs no query. A WS Form form no longer reads
  its settings once per field: on the test form, 48 queries per view, now none on the page
  in the source language and one on a translated one. Measured on an Etch site over 90
  pages in three languages: our queries on a translated page 34 → 24, on a page in the
  source language 8 → 3.

- **The finished HTML of a translated page is read once, not twice or three times.** After
  the page is built, the plugin reads it to translate what the page builder left and to
  point internal links at the page's language. The link pass now takes the links from the
  first reading and rewrites only the tags that change, and the first reading no longer
  analyses text the page already serves translated: on a 427 KB page the link pass went
  from 6.9 ms to 0.2 ms (the first reading +1.5 ms), and on the measured pages the two
  passes together from about 2.2 ms to 1.5 ms. What is served is byte-identical on all 90
  pages.

- **A hand-made address can no longer fill the site's PHP log, and a long run of saves no
  longer holds every post in memory.** PHP hands `?zl_overlay[]=1` or `?sitemap[]=1` over as
  a list, and two checks every page makes turned it into text: anyone could write «Array to
  string conversion» warnings into `debug.log` from the address bar (121 from one crawl of
  such URLs) — and onto the page itself where `WP_DEBUG_DISPLAY` is on. Every page answers as
  before, without the warning. And a process that saves post after post — `wp zero-lingua
  recollect`, the membership rebuild after an update, an importer, `wp zero-lingua translate
  --all` — kept what it had read of each post until it exited; it now lets each one go once
  it is done with it.
- **`zero_lingua_text()` and `zero_lingua_get_translation()` accept `null`.** An empty ACF
  field reads as `null` through `get_field()`, and a template or a PDF generator passing it
  straight to either function stopped with a fatal error. `null` is now empty text: `''` from
  `zero_lingua_text()`, `null` from `zero_lingua_get_translation()`, nothing registered.
- **A translated page asks for the strings no post owns in one query.** After a page's own
  posts are read, it still looked up a dozen things one at a time: the site name, the page
  title, a field's singular or plural, the structured data, the pieces of a paragraph, what
  the HTML pass finds. Each translated page now remembers which of those its last visit asked
  for — the list of strings, never their translations, so approving or editing a translation
  changes nothing — and reads them all together before it renders. Measured on an Etch site
  over 90 pages in three languages: our queries on a translated page 24 → 13, on a page in
  the source language unchanged; what is served is byte-identical, on a first visit and
  after. The list is written by a visitor's first view of the page and again only when the
  page asks for something different — not by logged-in users, searches, 404s or addresses
  with a query string, and at most once an hour — and it expires after 30 days unvisited:
  about 1.7 KB per page and language.

- **A post insert whose row WordPress cannot read back no longer stops the request with a
  fatal error.** In that case WordPress hands the post-status and save hooks an empty post
  and only warns; nine of the plugin's handlers required a post. They now skip that save.
  Seen when a site-title change made Elementor save a kit revision while the database
  writes were being held back (a dry run).

- **With a persistent object cache (Redis, Memcached), a page is no longer read twice for
  nothing.** The plugin reads every finished page to translate what the page builder left
  and to learn text it does not know yet; on a site whose builder is integrated, that
  reading finds nothing on almost every view. It now remembers, for exactly those bytes and
  exactly that state, that it found nothing, and skips the reading the next time — and any
  translation saved, approved, locked or removed anywhere makes it read again. Measured on
  an Etch site: the pass went from 1.0–1.5 ms to 0.1 ms per page, and on a 427 KB page from
  about 19 ms to under 1 ms (a request's CPU time 59 → 42 ms translated, 51 → 34 ms in the
  source language); 87 of 90 pages were remembered, the three that print the time never
  are, and all 90 are served byte-identical. For visitors only, never for a logged-in view;
  without a persistent object cache nothing changes.

- **A hand-made address no longer fills the PHP log for a logged-in editor either, and the
  language settings stop calling WordPress.org on every open when they cannot reach it.**
  The translation panel's deep links (`?zl_item=…`, `?zl_settings=…` — readable by any
  visitor through `?zero-lingua`), the migration notices on the Zerø Lingua admin page and
  a few of the panel's own requests turned a list-shaped value (`?x[]=1`) into text:
  «Array to string conversion» warnings in `debug.log`, 168 from one crawl of such URLs as
  an administrator and an editor. Every page, screen and request answers as before,
  without the warning. And the language settings asked WordPress.org for its list of
  translations once per language on every read; WordPress remembers only a successful
  answer, so a server that cannot reach WordPress.org waited up to 3 seconds per attempt
  and logged a warning each time (417 in the same crawl). They now ask once per request,
  and after a failed answer not again for an hour.

- **The multilingual sitemap is paged, so a large site no longer builds it in one request.**
  Until now the first visit to `/zero-lingua-sitemap.xml` after any change loaded every
  published post of the site at once — and any crawler could trigger it. On a copy of the
  development site with 10,053 posts in three languages that one request took 1.1 s, 9,040
  database queries and 113 MB of memory, and stored a 15 MB file that hosts with Memcached
  cannot cache at all. The sitemap is now split into files of at most 1,000 addresses: each
  one takes about 20 ms, at most 11 queries and 13 MB, however big the site is.
  **Nothing changes for a site that fits in one file** (1,000 addresses: about 330 pages or
  posts with three languages): `/zero-lingua-sitemap.xml` lists exactly the same addresses,
  with the same language alternates, as before. On a larger site the same address becomes an
  index of `/zero-lingua-sitemap-1.xml`, `-2.xml` and so on, which Google and Bing read the
  same way, so a sitemap already submitted in Search Console needs no change. The new files
  answer on sites that update in, without re-saving the permalinks. The size of a file is the
  new `zero_lingua/sitemap_max_urls` filter (docs/HOOKS.md).

- **The HTML layer switches itself off where it has nothing to do, and back on when it does.**
  The layer that reads the finished page and translates what other plugins print — forms,
  reviews, a cookie banner, shop bits, a builder without its own integration — ran on every
  page of every site. On a site whose pages are all built with Etch it finds nothing (90 of
  90 addresses of the development site came out of it unchanged) and still costs about 1 ms
  per page, and 17 to 20 ms on a large page full of text when the host has no object cache.
  Settings → automation now has a switch, **also translate what other plugins print**:
  *auto* (recommended, and the setting every site starts with, including sites that update),
  *always* or *off*. In auto the layer keeps working while it finds something to translate;
  after 30 days without anything it switches itself off, and the switch says so and when. It
  does not stay off blindly: one visit in a hundred still runs it, and if that visit finds
  something the page is translated and the layer is back on. Activating a plugin, changing
  the theme, updating Zerø Lingua or pressing **turn back on** start a new 30 days. Links
  inside translated pages keep pointing at the right language either way. On the
  development site, with the layer switched off by auto, every page is served exactly as
  before and a large page costs 14 to 19 ms less. Developers: the `zero_lingua/html_seam`
  filter still turns the layer off, and now also works from a theme's `functions.php`; the
  window and the one-in-a-hundred are the new `zero_lingua/html_seam_auto_days` and
  `zero_lingua/html_seam_auto_probe` filters, and `ZERO_LINGUA_HTML_SEAM` still overrides
  everything (docs/HOOKS.md).

### Internal

- **Every writer of string membership now clears the per-request owners memo for what it touched.**
  `TranslationMemory::owningPostIds()` memoises per request and its comment named MembershipCollector
  as the only writer; the HTML seam's promotion and the identity re-key also write membership and
  cleared nothing (nor did MembershipCollector). No request combined a write with an authorization
  read, so nothing was served stale. `forgetOwners()` is now called by all three, and the comment
  names them.

- **The gate around Bricks, and the site's own errors.** A three-layer kit
  verifies a host that lives on another ddev site: unit tests over trees
  captured from the lab's builder (`tests/fixtures/bricks/*.json`,
  `BricksFixturesTest`, with exact per-document counts and two shape invariants
  — no served string may look like a CSS value or a Bricks id), the drift check
  against the live control schema, and served, scale, cache-key, page-settings,
  Woo, classic, attributes, REST, filter, switcher and template checks over
  real HTTP responses that assert both halves (translation present, source
  absent). Every one of them skips LOUDLY where Bricks is not the theme
  (`ZL-SKIP`, exit 3, the summary says so), never «ok» over nothing measured —
  the first version exited 0 on skip and read green. Bricks' e2e specs run
  against the lab under their own config (`tests/e2e/playwright.bricks.config.js`,
  stage `bricks-e2e`) with the product's own `Extractor` as the oracle. Around
  the lane: `tests/no-source-from-translation-check.php` photographs
  `zl_strings` around five translated page loads and demands the two photos be
  identical — serving a translated page is read-only for the memory — and
  caught a doubled `DynamicFields` registration on its first day;
  `tests/debug-log-check.php` opens a `debug.log` window before the seed and
  judges the difference after `fixtures-end`, grouped and counted, red on one
  entry (the dev site had run with `WP_DEBUG` off for five sessions; the base
  was measured to zero first, and a collector querying a Bricks table on a site
  without Bricks is what it found); `tests/gate-shape-check.sh` reads
  `regression.sh` itself and fails on more than one init or gate line, or a
  stage variable missing from either — three copies had accumulated, bash
  obeys only the last, and the last lacked two Bricks stages; the seed sweeps
  every `zl-…` page no seed declared alive (`zl_fixture_alive`) and the
  integrity stage asserts it at both ends; `ring-of-one.spec.js` gives the
  one-station ring a fixture of its own; and the Bricks components fixture was
  recaptured from what the builder writes — a hand-made one was structurally
  right and still not what the host produces (`_version` missing, so Bricks
  painted it obsolete).
- **Every placeholder tells the translator what it is.** `wp i18n make-pot`
  reported 73 strings carrying `%d` / `%s` with no `translators:` note (72 in
  `panel.js`, one in `SettingsRoutes`), and a translator reading «%d of %d» has no
  way to know pages from languages. Each call now carries its note — 44 → 119
  annotated entries in the shipped `.pot`, the msgid set byte-identical — and
  the 26 calls that sat inside a ternary arm, where make-pot cannot attach a
  note, were hoisted into an `if` with the same condition (behaviour unchanged,
  `node --check` and the unit suite as witnesses). Two singulars remain
  un-numbered on purpose («revoke it», «revoke the older one» — pronoun phrases
  under a tally that already states the count).
- **The bench for the composed paragraph, and what it moved.** The three
  paragraphs of the text fixture are one row each now, so the bar's composed
  station — several per-run rows drawn as one sentence with pills — lost its
  subject there and moved to two new `div`s, which the server does not compose
  and the bar does, a `div` not being a unit tag; the one-station ring fixture
  became a `div` for the same reason, since a composed row is never the hot block
  its spec walks over. `tests/paragraph-carry-check.php` runs the migration
  against a real database, 39 assertions over mixed states: a locked run that
  counts as resolved, a name filed as a draft, a genuinely half-done paragraph
  left alone, the carry's boundary in both directions, and the rebuild in the
  resolver. `fixture-integrity-check` pins the composed row and its owner, the
  carry approved with the source's tags, the per-run tombstones and one draft
  credit, at both ends of the run. The six unbalanced shapes a plain subsequence
  accepts are fixed in `InlineHtmlTest::unbalancedShapes()`, and a fuzz over
  51,264 legitimate subsets is what caught the renumbering rule rejecting 4 % of
  them — translations every write gate accepted, saved as approved, and then
  served in English for ever with the panel calling them translated. Unit suite
  2,288 green, phpstan clean, phpcs 0 errors.
- **The gate grew the checks the debt pass left behind.** New stages:
  - 3d/5, the wp-admin filter against the PHP fold it replaced, on TEMPORARY
    tables;
  - 3i2/5, the sitemap cache;
  - 3q2/5, weak-gate write-back, and the Etch loops belt, which had a check since
    August and never a stage;
  - 3c2/5, the junk sweep;
  - 3d3/5, Yoast's graph (skips loudly without Yoast).

  Also:
  - `drift-check` now pins which gate every read seam asks, and a new seam on the
    weak one does not pass without its reason written down.
  - The shard tooling refuses a shard whose seed failed.
  - The main suite's global setup refuses a fixtures manifest that names another
    host: a stale one had driven the dev site from a shard.
  - Every gate run used to leave two ownerless source rows behind: the metabox
    refresh spec's probe string, and the field-parity check's own page title. 123
    had piled up. Both clean up by hash now, and fixture integrity compares the
    ownerless rows between its start and end passes, naming any a stage leaves.
  - The battery of every integration is data now (`tests/integrations.php`), a unit
    test fails when the tree and that data disagree, and `tests/host-bench.sh` is
    the single list of what runs on a bench — the Bricks lab had four that
    disagreed. Sixteen of its checks moved to a shared host library without a
    single assertion label changing, proven check by check against the original;
    under a shim their HTTP half now skips out loud instead of measuring another
    build. WooCommerce's three stages have a bench again (the lab).
  - The builder's off-page save has a spec at last: the five ways that died in
    August were one Playwright read waiting for an element that does not exist in
    the canvas, not the click.
  - The identity card's «needs review» branch runs on bench data: the seed leaves
    one draft in a language that is enabled but not live, so nothing served moves.
  - The upgrader's post-condition requires exactly the tables the DDL creates, read
    from the DDL itself (`Schema::tables()`); and drift-check no longer runs dbDelta
    on every pass, which its old table list did through reflection since 2026-08-14.
  - The import/export round-trip (3f/5) was red from the day the JSON export gained
    `links`: its key-set tripwire now names it, and a paragraph's two link destinations,
    one approved and one draft, are exported, wiped with the rest and imported back,
    each on its mark with its review, the approved one served. Reading the link gate
    over the scratch tables writes the scratch set into the site's real option, so
    the check forgets it on the way out and the site rebuilds it from its own rows.

- **The write-back check no longer measures other plugins' reactions to an option write.**
  It swallows every write, so when Elementor answered the site-title change by saving its
  kit, core could not read the revision back and warned nine times on its own, turning the
  gate's log window red. While each dry run lasts, the callbacks another plugin or theme
  hangs on the option-write hooks are set aside and put back after; the check names each
  one that fired and verifies they all came back.

## [0.7.3] — 2026-09-08

The first production install's second and third letters: the two of its seven
points that were still open, the bug found while explaining one of them, and a
routing bug that same site reported the same day. A patch on the 0.7.0 tree
(`v0.7.0`), and every item below is in 0.8.0 too.

### Fixed

- **A bare URL lands in the language that HOLDS the path.** With the source
  language served under its own prefix, the bare→prefixed hop glued the DEFAULT
  language's prefix onto whatever path it was handed, without ever asking whether
  any language holds it. On a source slug that is right BY LUCK — the guess and
  the answer coincide — so `/mietpark/` → `/de/mietpark/` worked and hid the rest.
  Hand it a TRANSLATED path and the same rule produced a confident 404 in one
  hop: `/used-asphalt-pavers-for-sale-germany/` → `/de/used-asphalt-pavers-for-sale-germany/`,
  and the same for a CPT archive whose base is translated per language. Both of
  those are indexable landing pages with external links pointing at them.
  Reported 2026-09-08 as a regression; it is not one — `Router.php`, `Routes.php`,
  `RoutesCollector.php`, `UrlBases.php` and `TermRoutes.php` are byte-identical
  to `v0.7.0`, and the bug has been there since the prefixed-default switch
  shipped. `Router::bareClaimant()` now asks first, and the claim is ONE rule for
  all three shapes a path can take (a post's translated route, a term archive
  under a localized taxonomy base, an archive under a localized base): **a
  language owns the path when it maps it to a DIFFERENT source form.** That
  difference is the safety property — it means the bare path cannot also be the
  default language's own URL for the same thing, so nothing that resolves today
  can be taken away. A translation that kept the source slug maps to itself, is
  not a claim, and keeps the old answer. Two claimants is ambiguity, not an
  answer: the old behaviour stands rather than a coin flip performed with a 301.
  A language that is not live claims nothing, so a bare URL cannot become a way
  to ask whether an unpublished language holds a slug. Still exactly one hop, and
  only ever reached where the plugin was already redirecting the request.

  **Why no test saw it, which is the part worth keeping:** the pure half was
  pinned and the decision feeding it was not. `bareDefaultTarget()` takes the
  prefix as an ARGUMENT, and all fourteen of its cases pass `'en'` in by hand —
  they ask «given the prefix, build the right target», never «which prefix». The
  one test that exercised the caller used `/about/`, a path no language
  translates, where the buggy and the correct answer are identical. Measured:
  with the fix neutered, 1638 existing tests stay green. The six new cases in
  `RouterResolveTest` attack that seam, two asserting the claim and four pinning
  what must not change, and `tests/route-shape-check.php` measures the whole hop
  against the real routes table with the source path and an unknown path as
  controls.
- **«+ glossary» could replace the whole glossary with one line.** The editor's
  button rebuilt the glossary text in the browser from `state.settings` — a
  snapshot that is lazy, and `null` in any panel session that has not opened
  Settings — and posted the result to `/glossary`. Translate a sentence, press
  «+ glossary», never visit Settings: the client shipped a glossary of ONE line
  and the server saved exactly that, without a word. The first production install
  lost its glossary on a freshly migrated server, and this is the door it most
  plausibly went through — a migrated site is precisely one where nobody has
  opened Settings yet. The button now names one pair and the SERVER folds it into
  the stored text (`POST /glossary/add` → `Glossary::add()`, over
  `Glossary::merge()`), so nothing a client sends can shrink the glossary again.
  Refused, not corrupted: a term carrying `=>` or a value carrying `;` would have
  been saved as a broken line by the old code and is now a no-op. Pinned in
  `GlossaryTest`, including «merge never shrinks».
- **A WS Form Redirect action lands the visitor in their language.** The action
  names one URL (`/de/mietanfrage-danke/`) and WS Form fires it from the submit
  request, which carries no language of its own — so the English visitor filled
  in the English form and landed on the German thank-you page. 0.7.2's letter
  called this an omission that needed «a language mechanism for admin-ajax»; it
  needed no such thing. A URL is not prose (the Extractor refuses URL-shaped
  values on purpose — «routing localizes these, not the TM»), so it is localized
  the way every URL on the site is: `WsFormRedirect` resolves it to the post it
  names and answers that post's URL in the visitor's language through
  `zero_lingua_permalink()`, `get_permalink()`'s translated twin. The language is
  the request's own when it has one (a REST call under a prefix) and otherwise
  the referer's — the page the form was on — judged by `Router::languageOf()`
  exactly as a request URI is, and only for this site's own referer. The action's
  query-string parameters and fragment survive the swap
  (`WsFormRedirect::rebase`, unit-pinned). No language, a foreign URL, a URL
  that names no post, a post with no URL in that language, a form whose owner
  switched Zerø Lingua off: the URL is returned untouched, so the filter can only
  ever swap one of our pages for the same page in another language. The reverse
  lookup moved out of `PanelRoutes` into `Routing\PostBehindUrl` the day it got
  its second caller. Measured end to end in `tests/wsform-check.php` (a real
  form, a real referer, three controls). The site's own filter on
  `wsf_action_redirect_url` can go.

### Added

- **The glossary is in the export.** JSON format v5 carries `glossary` — one
  option row, and until now the ONLY part of the memory the file did not carry,
  so the documented beta → 1.0 path (export → clean install → import) restored
  every translation and dropped the terms the AI is told to keep verbatim without
  a word. Import folds it in as a UNION (`Glossary::merge()`): what the file has
  and the site lacks is added, where both carry a pair the STORED one wins, and
  re-importing your own export changes nothing. A v4 file has no key and changes
  nothing either. The exchange tab's import status counts the lines it added, and
  `tests/io-roundtrip-check.php` now round-trips the glossary through the same
  wipe as the tables.
- **Keep the data when the plugin is deleted.** A switch under Settings → exchange
  (`zl_keep_data_on_uninstall`, read per site by `uninstall.php` beside the
  `ZERO_LINGUA_KEEP_DATA_ON_UNINSTALL` constant that already existed for people
  who edit wp-config), and one line under the plugin's row on the Plugins screen
  saying which way it is set. That row is the one place a person reads right
  before clicking «delete», and the only moment the plugin can speak about its
  own uninstall: once deactivated, none of its code runs, which is why
  WordPress' own «delete X and its data?» prompt cannot say what «its data» is.
  Off by default — a delete still purges, as documented — it just no longer does
  so unannounced.

## [0.7.2] — 2026-09-07

The half of 0.7.1's SureCookie fix that a filter of theirs was supposed to
carry, done without waiting for it. A patch on the 0.7.0 tree (`v0.7.0`), and
the item below is in 0.8.0 too.

### Fixed

- **The Blocked Content placeholder is translated on server-blocked embeds
  too.** 0.7.1 fixed the copy for embeds SureCookie parks in the browser and
  said plainly what it did not reach: an embed blocked in the output buffer
  renders its placeholder in PHP, through
  `Translation_Filter::translate_string()`, which asks WPML and Polylang by
  name and nobody else. The filter that would open that function was asked of
  them on 2026-09-07 and has not landed, so the same two strings are answered
  one rung lower — at `option_surecookie_settings`, the option `Settings::get()`
  reads on every call and does not memoize. It RESOLVES AND NEVER COLLECTS (the
  payload seam keeps that job and this one is inert in the source language, so
  a translated value can never enter the memory as a source), the host's own
  frontier still governs which keys it will touch, and the payload pass that
  follows is a hash miss rather than a second translation.

  **And it refuses to run anywhere the value could be written back.**
  SureCookie's settings screen reads over REST, and its save takes the merge
  base from `get_raw_settings_option()` — a name that nonetheless goes through
  `get_option()`, and so through this filter. A translated value reaching that
  merge replaces the text the admin typed, permanently. `is_admin()` does not
  cover it, because a REST request is not an admin request; `REST_REQUEST` is
  the clause that does, and `tests/cookie-banner-check.php` asserts it LAST,
  after every other case, because `define()` is one-way. The workaround
  SureCookie has been circulating for this problem guards on `is_admin()` alone
  and has the same hole; they have been told.

  Temporary by construction, and it says so where it lives:
  `CookieBanner::serverSide()` carries the condition for its own deletion.

## [0.7.1] — 2026-09-07

The first production install's report on 0.7.0, answered where the answer was
small. Nothing new in scope: a patch on the 0.7.0 tree (`v0.7.0`), and every
item below is in 0.8.0 too.

### Fixed

- **Claude Opus 5, Sonnet 5, Fable 5 and Opus 4.8 could not translate at all.**
  Every request to Claude carried `temperature: 0`, and the 4.7 generation
  removed the sampling parameters from the request surface: the API answers 400,
  «temperature is deprecated for this model», to all four — including **Opus 5,
  the default model**, so a fresh install that never picked a legacy id had a
  broken engine from the first click. Reported the day Sonnet 5 was selected;
  the dev site runs a local model, so no gate had ever sent a real request to
  the real family. The parameter now goes only to the models that still take it
  (Sonnet 4.6, Opus 4.6, Haiku 4.5, the 3.x line — an allow-list, so an id the
  plugin has never heard of is sent without it rather than with it). Pinned per
  model id in both directions in `AiProviderRequestTest`.
- **SureCookie's Blocked Content copy is collected.** The placeholder a visitor
  reads over a parked embed («This content is blocked because it would connect
  to Vimeo», «Accept & Load») is two of the twelve keys SureCookie declares
  translatable, and the plugin had them in its frontier from the first day — but
  SureCookie hands them to its front end nested under `placeholder.description`
  / `placeholder.button`, not at the top level where the walk looked, so the two
  keys were silent no-ops and an English page showed the German placeholder.
  The walk now descends into `placeholder` for exactly those two members (the
  `{service}` token survives as a placeholder, in the source and in every
  translation); `tests/cookie-banner-check.php` carries the nested shape and a
  gettext neighbour as the control. **What this does not reach:** an embed
  SureCookie blocks on the server renders its placeholder in PHP, and that path
  asks WPML and Polylang by name and nobody else — a filter on their side is the
  fix, and has been asked for.
- **The translation bar's arrows no longer lose the caret at a stop that
  composes.** Arriving on a paragraph that mixes an approved row with one still
  to write (the theme's footer credit is the everyday case) focused the segment
  and then, making the whole block the field, stripped the very attribute that
  made it focusable: focus fell to the page body, «the arrow did nothing», and
  on a click the caret was drawn in the word while typing went nowhere. Latent
  in 0.7.0 since the block became the field; the bar reads the caret's range
  before it touches an attribute and seats it again after. Same fix as in 0.8
  (`f7799e8`), brought over whole with its ring-walking spec.

### Added

- **The sitemap lists post type archives.** A CPT archive is an indexable
  landing page in its own right (the reporting site's rental catalogue, with its
  translated base per language), and it was the one URL shape the sitemap did
  not list. One `<url>` per live language, built by the same
  `LocalizedUrl::forArchive()` the `<head>` cluster uses, so the sitemap and the
  page name the same URL. `zero_lingua_sitemap_include_archive` (`$include`,
  `$post_type`) is the type-level twin of `zero_lingua_sitemap_include`, because
  an archive has no noindex meta to read.
- **`<lastmod>` on every entry.** The post's own modified time, in every
  language's `<url>` (a translation is served from the memory the moment it
  exists and moves no post row, so the post's clock is the one every language
  shares); an archive's is the newest post it lists. Asked for by a site whose
  inventory changes weekly.
- **`x-default` in the sitemap.** Reverses a written decision (DECISIONS,
  «x-default es una opción de sitio», amended): the objection was a rule
  duplicated across two surfaces, and it is not duplicated — the one resolver,
  `Registry::xDefaultLang()`, now answers both the `<head>` and the sitemap
  (liveness fallback included), and choosing the x-default language in Settings
  drops the cached XML. The sitemap is transient-cached for an hour: after the
  update the previous shape can be served until the next save or the TTL.

## [0.7.0] — 2026-08-26

The stabilisation release: the panel information-architecture rework, the
bug-class audit's harvest, and the day the backlog's decided features landed
in a chain.

### Added

- **The panel's zones stop mixing natures** — the IA rework built on the
  2026-08-18 audit. Scope pills group by nature (content · structure · site,
  hairline-separated), Strings and Site identity are pills with text labels,
  per-scope filters live under the title instead of reshaping the rail,
  settings tabs are text-only groups, «slugs» is «routes», and «current
  context» is «this page».
- **Trust the AI per post type.** Settings → automation gains a toggle per
  public post type next to the global one: a type you trust auto-approves its
  AI translations, which serve immediately but stay visibly marked
  «AI, unreviewed» in the manager (a new `auto` review state) until a human
  approval clears the mark. Built for client portals full of machine-shaped
  pages; ownerless strings (terms, menus, forms, UI strings) keep the global
  gate only.
- **A language chooses its region.** Each target language's row can pick a
  regional locale (es → es_ES, es_MX, es_419…), offered from what the system
  actually knows (installed WordPress language packs, the number-notation
  table, the stored value — never a growing curated list). Dates, core strings
  and number notation follow; the row says out loud when the WordPress
  language pack is missing, and saving again retries the install. The default
  language's region follows the site locale, said in place.
- **WS Form speaks the visitor's language.** A dedicated adapter plugs into
  WS Form's own translation-plugin API (the one Polylang and WPML consume):
  labels, placeholders, help texts, buttons, error and confirmation messages
  translate; field default values and action emails stay out by design;
  submitted data is never touched. Each form opts in with the toggle WS Form
  shows under that form's Settings → Translations, and the panel's new
  «Forms» door lists enabled forms — saying out loud when forms exist but
  none are enabled yet.
- **`zero_lingua_permalink( int $post_id, string $lang ): ?string`** — the URL
  the site actually serves for a post in a language, or `null` when it has none
  (unknown or not-live language, the default language, a post nobody can view).
  `get_permalink()`'s translated twin, for generators that build PDFs, exports
  or emails outside the render path — asked for by an integrator who was
  reading the routes table directly. Documented in `docs/HOOKS.md`.
- **The translation bar says what it counts.** One shared «not translated»
  mark across every surface (bar, manager, legend, matrix — change it once, it
  changes everywhere); strings a page counts but no block can stand on (an SEO
  description in `<head>`, an image title nothing renders) get a spoken note
  with a door landing on the row in the manager — and the same note works when
  editing a template, for the template's own element-less strings; the
  metadata button is a permanent door now — visible whenever the page has meta
  rows, counting only pending work, resting quietly when everything is
  approved; and «N linked pages need work» opens the panel filtered to exactly
  those pages, as a visible, clearable filter.
- **Lock a translation you typed yourself.** A second padlock, outlined, sits
  beside each translation: it freezes that one translation against the
  «re-translate» verbs, so a sentence you fixed by hand is not overwritten the
  next time somebody re-runs the machine on that page. It is per language and
  per slot, it refuses out loud (the manager says «Locked translation — unlock
  it to re-translate» rather than reporting nothing), and it survives an
  export → clean install → import round trip. The filled padlock on the source
  line is unchanged and still means the other thing: never machine-translate
  this text, in any language.
- **The bar sits at the bottom, the page makes room, and everything is in one
  place.** The in-page translation bar is a centred box on its reserved width
  again, fixed at the bottom of the screen — no dragging, no two seats, no
  magnet — and it carries all three of its bands: the station you are
  translating on top, the deck in the middle, the controls at the bottom. No
  window floats over the page any more. The page gains a cushion of half a
  screen under its content while you are translating, and that cushion is what
  lets the ring put every station in the MIDDLE of the screen, the last one
  included: measured before, the final block landed 244px below the middle with
  the page already at the end of its scroll and its last line 14px from the
  bar. So the block being translated is in the centre and the card is at the
  bottom — two fixed places instead of a panel that follows your eyes. The
  site's footer is no longer the end of the scroll while the mode is open,
  which is the price of never having the bar sit on the words.
- **The alt text in your media library is translated too.** An image's
  description — what a screen reader says aloud and what a search engine
  indexes — lives on the attachment, not in the page, so it used to be served
  in the source language on every translated page where the image itself was
  not swapped. It is collected now like any other sentence and served in the
  reader's language. An alt that is deliberately EMPTY stays empty: that is how
  a decorative image is marked, and filling it would speak to somebody the
  author chose to keep silent. An alt with no translation yet still serves the
  original rather than nothing.

- **Translate from the builder without leaving it.** A page's cell in the
  builder's panel offers «open translation bar», and it opens the page ITSELF —
  the real, served, translated page — in an overlay over the builder, with the
  translation bar already in it. No preview approximation and no navigation
  away: the builder is exactly where you left it when you close the overlay,
  which closes with its own ✕ or with Escape. Inside the frame Escape belongs
  to the bar, as it always has. The same door will serve every builder we
  support, because what the builder contributes is only the door.

- **The station card shows the translation, with its own padlock beside it.**
  A row you have translated now shows that translation in the card, under the
  original, with the outline padlock next to it — so each lock sits with the
  thing it freezes: filled beside the source (never machine-translate this
  text), outline beside the translation (do not overwrite this one). The line
  is for reading; the text is still edited on the page, where it is read.
- **Escape leaves.** One press closes whatever is open on top — a menu, then
  the station card. With everything closed, a second press closes the
  translation bar itself, exactly as the ✕ does, warnings about unsaved work
  included.

- **SureCookie's consent banner speaks the visitor's language.** The heading,
  the description, every button label and the cookie-category names are
  collected and served translated, through SureCookie's own payload filter.
  The set of what is translatable is *theirs*: the plugin publishes its own
  list of translatable keys and we read it live, so a key they add or drop is
  visible to us instead of silently going untranslated. The strings appear in
  the Strings door, marked «Cookie banner». Nothing else in their payload is
  touched — positions, widths and the button order are left exactly as they
  are.

- **The demo form and its page are part of the fixtures.** The WS Form demo
  page now exists in the seed, in the site menu, with its title translated —
  so a clean install rebuilds the flow instead of leaving an empty shortcode
  where somebody's hand-made page used to be.

- **New forms translate themselves.** A WS Form form created from now on is
  born with Zerø Lingua's translation switch already on, so its labels,
  placeholders and messages are collected without anybody hunting for a
  checkbox in another plugin's settings. The switch is WS Form's own and still
  works both ways: unticking it is a real opt-out and we honour it.
  **Forms that already exist are not changed** — and cannot be, honestly: WS
  Form stores «never touched» and «deliberately switched off» as the same
  value, so turning the old ones on would silently undo somebody's decision.
  They still need the switch once.

- **Clicking a word you can see no longer scrolls the page.** The arrows still
  put the block you are going to in the middle of the screen; a click means
  «this one, here», so the page moves only when the block is not already fully
  visible — for instance when the bar is covering it.

- **Re-translating a paragraph translates it as a paragraph.** A sentence
  broken by a link or by bold text is several strings, and «re-translate» used
  to send each piece to the machine on its own — so nothing made the pieces
  read as one sentence when they were put back together. They now travel in a
  single request, which is what puts them in front of the model together. The
  result is still per piece: each string gets its own translation, as before.

- **Shortcodes are never offered for translation.** A value that is only a
  shortcode — `[ws_form id="29"]`, `[zero_lingua_switcher]` — used to appear in
  the Translation Manager as a row with an empty box and a «translate with AI»
  button beside it, and translating it would have broken the thing it renders.
  Shortcodes are now protected the same way dynamic expressions always were:
  alone they are not text at all, and inside a sentence they are carried
  through the translation untouched, so a translator can move the words around
  them without being able to damage them.

- **The site's own strings can be translated from the page they appear on.** A
  form's labels, a menu's words, the site title: text that belongs to the site
  rather than to one page used to be invisible to the in-page bar — you turned
  a form's translation on, opened the page, and there was nothing to click.
  They are stations now, counted like any other, and the card says «site-wide»
  on them, because translating one here changes it on every page that shows it.
  Only text is covered so far: a placeholder or an aria-label is still edited
  from its own door.

- **Groundwork: a paragraph's inline structure can travel through a
  translation.** Links and emphasis inside a sentence are marked with paired
  tags while it is being translated, so the sentence can be worked on whole and
  put back together afterwards. A translation that loses or invents one of those
  marks is refused and the original is served, exactly as with dynamic
  expressions. Nothing is visible yet — the editing surface that uses this comes
  next.

- **Groundwork: a paragraph knows whether it can be worked on as one
  sentence.** The rows of a block are composed into a single marked sentence and
  split back apart afterwards ALWAYS FROM THE MARKS, never by position — so a
  language that moves the link somewhere else still writes each piece back where
  it belongs. Where a block holds text that belongs to no row — a localized
  number between two phrases — it says so and keeps its rows separate rather
  than composing something it could not put back. Measured over the fixture
  pages: 29 of 31 multi-row blocks compose, and both refusals are correct.
  Still nothing visible; the surface is next.

- **A paragraph broken by links is edited as one sentence.** Landing on such a
  paragraph on the page makes the whole block the field — one caret for the
  whole thing — and draws each link or emphasis inside it as a pill that keeps
  its own styling. Type across a link's edge and the words go where you put
  them: leaving the paragraph splits it back into its rows FROM THE MARKS, so a
  language that moves the link somewhere else still writes each piece into the
  row it belongs to. One typed word is one edited row, and Save is the same Save
  as ever. A paragraph whose links were deleted while editing cannot be put back
  together, so nothing is written and the bar says so; a paragraph that holds
  text belonging to no row — a localized number between two phrases — is never
  turned into a field at all and keeps its rows editable one by one.

- **Text with nowhere to click is editable at last.** A string can be served,
  counted and still be untouchable on its own page: the tab beside this one, a
  panel folded shut, a validation message that has not fired. Landing on one of
  those used to open a station card with no control at all — the arrow stopped
  somewhere nobody could work. Those rows now get their field in the card
  itself, and the card says why it is there. Rows you CAN click are unchanged:
  they are still edited on the page, in the place they are read.

- **Paste a translated paragraph and it keeps it.** Writing a paragraph
  somewhere else and pasting it back is what translators do all day, and a paste
  replaces the links along with the words — so until now that gesture was
  refused every time and the translation was thrown away. Now the paste is kept
  and the station card asks the one question that cannot be answered for you:
  where do the links and the emphasis go. Marks whose own words are already in
  the pasted text are placed for you to check; the rest wait as chips you place
  by selecting the words they belong to. Nothing is written to the page or saved
  until you put the paragraph back together, and «approve & publish» refuses
  while a paragraph is still waiting — naming it, rather than going quiet.
  Emphasis you cannot translate can be left in the original language, which
  removes that row so it shows the source; a link is never offered that, because
  a link with an English label in a Spanish sentence reads wrong.

- **«Edit here» — the caret can come to the bar.** The page is still the normal
  place to type, and a new control on the station card's reading line moves the
  caret into the bar when the page is not: text painted too small or too pale to
  read, and working through a page from the keyboard without reaching for the
  mouse. The sentence appears in the card with its links as pills, and the page
  follows word by word as you type. One value, one unsaved-changes count, one
  Save — only the surface changes. The choice is remembered from station to
  station and forgotten when the bar closes. Asking for it is just clicking: the
  translation's own words in the card bring the caret there, clicking the page
  takes it back, and there is no button in between.

- **The station card names where each value lives.** The left column used to say
  «text» and «URL» — two words that could have been guessed. It now says the tag
  for an element's text and the attribute's name for an attribute, so a paragraph
  with a link inside it reads `p · a · p`: its structure at a glance. Attribute
  rows sit under an «Attributes» heading, separating what is read on the page from
  what describes it. Rows with nothing on the page — a form string, an SEO field —
  keep saying what they are rather than borrowing a tag they do not have.

- **The translation bar is born from the bottom edge.** It used to float a margin
  above it; it now meets the screen, with its corners rounded only where it meets
  the page.

### Changed

- **Pasting from a word processor brings the words, not the formatting.** The
  page's own text already refused pasted markup; the card's paragraph field did
  not, so a paste from Word landed its bold, its links and its colour spans
  straight into the sentence — a second notation competing with the marks, which
  are how this product represents exactly those things. It arrives as text now.

- **A pasted paragraph waiting to be placed survives a reload.** Pasting a whole
  translated paragraph parks it on screen until its links and emphasis are placed —
  and a refresh used to throw that work away. The browser remembers it now (for the
  life of the tab, and nowhere else), while the rule it was protecting is
  unchanged: an unfinished sentence still never reaches the store, and the screen
  says the text is safe here rather than claiming it is saved.

- **Typing on the page moves the card as you type.** Editing a translation on the
  page itself left the station card showing the old words — it already knew
  something had changed («you edited it — not saved») but went on printing what the
  store held. Both surfaces now read the same live value, so they cannot disagree
  about what a translation currently says. A row with nothing translated still says
  so rather than echoing the original.

- **A language row says when nobody can see it yet.** The bar's language menu and
  the admin-bar chip listed what each language still owes and nothing about whether
  it is being served — the fact that decides whether the work you are about to do
  reaches a visitor at all. Both now say «not live» on the languages that are not,
  in the console's own words.

- **The card names both languages the same way.** The original's row said `EN-US`
  and the translation's said `es`: the same kind of fact in two formats, two lines
  apart. Both are locales now — `EN-US`, `ES-ES` — which is also how the console
  names them.

- **A paragraph highlights as one thing.** Pointing at a paragraph broken by links
  or emphasis lit only the fragment under the cursor, while clicking it opens the
  whole sentence — a hover that promised a third of what the click delivers. The
  whole paragraph lights now, marks included. A paragraph that cannot be opened as
  one (one holding text no row owns) still highlights piece by piece, because that
  is still what a click there does.

- **A paragraph is shown once, not twice.** A paragraph broken by links or emphasis
  is translated as one sentence, and the card was showing that sentence AND its
  fragments underneath — the same words twice, with the card pinned at its ceiling
  hiding 232px of itself to fit them. The fragments now leave the view and a strip
  of marks takes their place, saying what the paragraph is made of and carrying
  each piece's own padlocks: not one lock fewer than before.

- **Any pasted mark can be left in the original — links included.** A pasted
  paragraph's links and emphasis have to be placed before it can be put back
  together, and a link that could not be placed left you with a screen you could
  not finish and nothing to do but throw the paste away. Every mark now offers the
  same explicit way out, and it says what it does: that part will keep showing the
  original language. The screen also counts forwards now — «1 of 4 placed» —
  instead of naming what is still owed.

- **The console has one name.** The same destination was «Open panel» in the admin
  bar and in the translation bar, and «open Zerø Lingua» on the plugin's own admin
  page — two names, and neither said what it is. It is «Open console» everywhere
  now, together with the five messages that quote the label back at you («AI
  translation is locked — Open console → settings → license», and the rest), so no
  message points at a button that no longer goes by that name. «Open in
  translation manager» is untouched: a different destination keeps its own name.

- **In the builder, the Ø button offers the translation itself.** Pressing it used
  to open the panel, from where translating the page you had open was four more
  gestures — finding its row in a matrix of the whole site, then a language, then
  a menu. It now offers this page's languages directly, each with what it still
  owes, and the panel is one row further down rather than the way in.

- **The plugin's own admin page leads with the page, not with the panel.** Its
  hero offered one door — «everything lives in the panel» — and that was the shape
  of a product whose front door was the panel. It now offers two: open your site
  with the translation bar mounted, or open the panel. The bar's door is skipped
  where no language is live yet, and there the panel is the only door, as it was.

- **The status chip in the admin bar is a door.** It reads what this page owes in
  the language it is showing — and now pressing it opens that page's translation
  bar, instead of only unfolding a menu. On a page with no bar to open (an
  archive, a search, a 404) it opens the panel, which is the only door that page
  has. The hover rows are unchanged: this adds a shortcut to the first of them.

### Fixed

- **Clicking a translation in the card now edits it right there, and nothing
  moves.** The translation's own line in the station card is the door — click its
  words and the caret comes there — but the field it opened arrived *above* the
  line and the line stayed, so the same sentence sat on screen twice and every row
  above the click jumped. The clicked line now *becomes* the field: same language
  tag, same place, same size to the hundredth of a pixel, with the editing state
  shown in colour rather than in geometry. The half-second heartbeat no longer puts
  the read-only copy back underneath it, nor removes the field you are typing in.

- **A link's address is marked as an attribute wherever it appears.** The card
  groups a block's attributes under a heading that separates them from the words
  read on the page — but only the addresses you can type into were counted, so a
  link whose destination the card merely reports (an internal one, localized
  automatically; an external one with no per-language URL) sat above that heading
  wearing the name «href». Two stations of one page disagreed about the same shape.

- **The translation bar is the same size on every page.** It reserves a frame so
  that arriving at a new station never shifts its buttons under your cursor — but
  only the position counter was actually held to it, and the row of controls grew
  with its own numbers. On one page the bar rendered 38px wider than everywhere
  else, and wider again on a narrower window. It now keeps one frame across pages,
  languages and window sizes, without pushing any control out of reach to do it.

- **A paragraph too long for the bar says so, and hands you the room.** Past about
  eight lines of original, the station card stops offering a field it cannot
  honour — two lines of a sixteen-line paragraph and a scrollbar is a keyhole, not
  an editor. The row keeps showing its translation and its padlock, says why it
  cannot be written there, and offers a door into the translation manager that
  opens on that very row. Clicking its words goes the same way.

- **The original follows what you are writing.** A row's source is shown two lines
  at a time, and they were always the first two — so on a paragraph longer than
  that you typed into the end of a sentence while the card showed you its
  beginning. The two lines are now a window that moves to where your caret is, and
  a soft edge says when the sentence goes on past them and stops saying it at the
  end. No new control: the whole paragraph is on the page, right above the bar.

- **The station card no longer reserves room it does not need.** The field a
  composed paragraph is written in always claimed four lines, whatever it held —
  so a four-word sentence sat in a box more than twice its size, and on a bar that
  grows upward those were lines of the page hidden behind an empty box. The field
  is now as tall as its sentence; the card's own ceiling is unchanged.

- **On a long station, the card's own buttons scrolled off the screen.** The
  station card is sized by its content up to a ceiling, and past that ceiling it
  scrolls — so on a paragraph long enough to reach it, the foot went with the
  scroll, taking «approve» and «re-translate» out of sight underneath the bar's
  own row. The two acts that move a station disappeared on exactly the stations
  long enough to need them. The foot now stays at the bottom of the card while
  its rows scroll behind it; a card that fits is unchanged.

- **The panel opened from a page showed two of its twelve scopes.** On the front
  end the scope bar's counts are fetched on the first open rather than computed
  with every page view — a deliberate trade that keeps an expensive tally off the
  pages nobody opens the panel on. They arrived; the repaint that followed them
  painted the wrong half of the panel — the settings/manager layer, empty on a
  fresh open — and never the bar itself. So the panel sat on the only two scopes
  that need no server, «current context» and «site identity», for as long as it
  stayed open: ten of the twelve doors missing for anyone whose way into the
  product is a page rather than the builder.

- **A paragraph with a link or bold inside it can be translated again — and its
  structure is now protected.** In Gutenberg a paragraph's translatable unit is its
  whole inner HTML, so the bar — which pairs a string with the words on the page —
  never found one: such a paragraph had no station, no mark and no way in, in the
  original language and in the translated one alike, while the counter went on
  including it. It is found now, and it opens in the station card as the sentence
  it is, with its link and its emphasis drawn as pills whose words are yours to
  translate. What that also means is that translating one used to be writing HTML:
  a translation could add a link, remove a bold, or point an existing link
  somewhere else entirely, with nothing checking the destination. A translation may
  no longer change a paragraph's structure — same tags, same order, same links;
  only the words change — and a save that tries is refused.

- **Form text that the host writes with a variable is translatable at last.**
  WS Form registers a string as its author wrote it — «I consent to #blog_name
  storing my submitted information…» — and swaps the variable for the site's name
  in the browser. The bar was looking for the stored shape on a page painting the
  other one, so the consent line had no station, no mark, and no way to be
  translated except from the manager. It now finds it, and shows the row's own
  words so the variable is visible; a translation that drops it is refused,
  because saving the site's name into the sentence would stop the form naming the
  site anywhere.

### Changed

- **The translation bar's type and spacing are one fluid scale.** Both ladders
  are cut from a single unit that reads 13px on a phone, 14px at a laptop width
  and 15px on a large screen, so the panel breathes with the viewport instead of
  holding one size everywhere. The base moved from 13px to 14px; the spacing is
  unchanged at the design width and only stretches beyond it. Sizes stay
  absolute rather than root-relative on purpose: this UI is injected into other
  people's sites, and a theme that shrinks its own root would otherwise shrink
  the whole panel with it.

- **The bar's readout line leads with what it is about.** It used to open with
  the language's name, which the band right below already says in bigger
  letters. It now opens with the subject — «this page», or «this document» in
  the builder, where Etch renders less than the page — followed by the locale,
  the progress meter, what is owed, and where the language stands. The pile
  waiting for a reviewer is inked in the review colour, «live» carries a dot,
  and the three groups are spaced apart instead of strung together with dots.

- **The two decisions on a station's line are two independent switches.**
  «source» and «hand» are always visible now, each in its own box: the decision
  you have taken is filled in, the one still open wears a dashed outline. They
  no longer appear on hover over the words they govern — which is what made them
  land on top of the text — and the line ends before them, so nothing moves.

### Fixed

- **A string set to «serve source» stopped being clickable on the page.** The
  bar looked for a row's translation whenever it was approved, but that is
  exactly the case where an approved translation is NOT what a visitor sees: the
  page serves the original. So a row you had just locked vanished from the bar
  on the next page load — you could take the decision from its own switch and
  then never reach that switch again, short of opening the manager. Both places
  that made this guess now ask the same question, and a locked row is a station
  like any other, wearing the mark that says it is being served from its origin.

### Removed

- **The 0.5 → 0.6 term backfill is gone.** A one-time upgrade sweep that
  collected term descriptions and term-field strings up front. It was written
  with its own deletion condition attached — «the moment the one install is
  confirmed on 0.6, this path has no possible traveller» — and that condition
  came true. Nothing changes for anyone: the term container collects what it
  lists, so those strings arrive the moment the Terms scope is opened, which is
  what a site without the sweep always did.

### Fixed

- **Some text could be read on the page but not edited there.** A translation
  saved with a space at either end could never be matched to the words on the
  screen, so that piece of a paragraph simply had no station on the bar — it
  served correctly and there was no way to click it. Two of the five runs of a
  test paragraph were in that state.

- **The toolbar chip no longer says a page is done when its form is not.** The
  chip counted the text a page owns; the in-page bar counts the text a visitor
  sees. On a page embedding a form those two disagreed, and the chip was the one
  showing a tick. It now counts the forms a page embeds as well, and its label
  says what it covers — menus and site-wide text are still counted in the
  translation bar, because the server cannot know from the page alone whether a
  template prints them.

- **A translation could be saved back over the original, in JSON loops.** With a
  language switched, reading the loops option gave the translated values — and
  anything that then saved the loops (a builder save changes one thing and writes
  them all) stored those values as the source. Every language served them from
  then on, with nothing to show for it. Found by measuring a question that had
  been left open in the docs rather than by a report.

- **The Strings pool stops collecting machine values.** Hash-shaped custom
  field values (32-hex, UUIDs) are references, not prose: they no longer enter
  the pool. Menu labels with entities (`Text &#038; Typography`) are decoded at
  collection and serving, so the menu row and the post row share one
  translation. And the door the German menu residue came through is closed:
  collectors read the author's stored text now, never their own translated
  output (they were reading through the plugin's own render filters on
  translated pages, writing the visitor's language back as source).
- **The Translation Manager counts with the matrix's denominator.** Locked
  rows and machine values are discounted per language, so the header, the
  pills and the hub pill can no longer disagree.
- **The Claude model list moves to the 5 family.** Opus 5 (most capable) and
  Sonnet 5 (balanced) join the list and Opus 5 becomes the default for new
  sites; Haiku 4.5 stays as the small, cheap option and Fable 5 keeps its seat.
  The 4.x models join 3.5 under «legacy» — still selectable, so a site that
  chose one keeps working. A test now holds the default to the head of the
  list, so a future model cannot arrive on top and leave new sites on the
  previous generation.
- **The translation bar keeps one footprint in every language.** In the source
  language the phase offers no suggestion, and the bar lost 14px of height with
  the button — so switching language made it change size under the cursor. The
  seat that button sits in now holds a control's height whether or not it holds
  a control. (Its width was already reserved.)
- **Export and import stop dropping slot overrides.** A string can carry a
  second translation for a narrower slot — the plural form of a field, say —
  and none of the three formats could write one down: they were «one text per
  hash», so an override typed by a human vanished from the file without a
  word, and the exchange tab counted the same rows it was about to lose. Since
  the beta → 1.0 path is export → clean install → import, that was written
  work disappearing at exactly the wrong moment. JSON gains a `slots` block
  (format version 4, and an older file still imports), XLIFF gives each
  override its own unit, CSV a fourth column — and each import reads them
  back. A three-column CSV from last month still imports as before.
- **A page can be told that its links are never translated.** The link card in
  the translation bar gains a padlock: frozen, every link to that page keeps the
  source URL in every language — for the landing page or the PDF that only
  exists in one. It is per target page, and the tooltip says so, because that is
  what the rule can honestly promise. (It is not the string lock, which freezes
  text; it wears the same padlock because to the reader both mean «leave this
  alone».)
- **The bar's controls never fall to a second line.** In the widest phase — meta,
  «Translate all with AI», «Approve & publish all» and the three doors — the ✕
  dropped onto a line of its own with room to spare beside it: the row was
  being held to the reading measure meant for the deck's text. The measure is
  for reading; the row uses the whole band, and when a phase genuinely does not
  fit, what gives is the station's name, never a control.
- **Four small lies in the copy, and one card on a diet.** An `en_US` locale was
  labelled «United Kingdom» (the flag map answering a question about names, which
  also made every `en_*` region read the same); one surface said «1 need review»
  while eight others said «needs review»; the inline field card printed the raw
  field key (`SHORT_NAME`) where a person's word belongs; and the glossary's
  example line was written in `es:` / `fr:` on sites that have neither — it now
  uses this site's own languages, so the line can be copied instead of
  translated in your head. The link card also lost a sentence: it says «URL»
  rather than «where this goes», names the link kind in a short tag, and folds
  «that page owes N strings» into the door that takes you there.
- **The model dropdown belongs to the provider above it.** Settings → engine
  listed every model of all three vendors at once, so «OpenAI» plus a Claude
  model was two clicks away — a pair that saved without complaint and failed on
  the first translation. It now offers the selected provider's models (a model
  you already had that is not on the list is still shown, marked «current», so
  redrawing a dropdown never changes your engine behind your back), and the
  group is labelled the way the provider select labels it — «Claude
  (Anthropic)», not «claude».
- **The «go to» keyboard shortcut stops landing you nowhere.** Pressing G then a
  letter for a scope this site has nothing in — G F with no forms, G E with no
  terms — dropped you into an empty scope with no seat in the bar: unreachable
  by clicking, and impossible to leave except by picking something else. It now
  says so instead, for every letter. (One letter, «posts», already had that
  guard; the rest have it now.)
- **«Approve all drafts» stops promising work that isn't there.** In a row's ⋯
  menu it wore the review colour and a pending dot on every row you had the
  right to approve — whether or not anything was waiting. The emphasis now
  follows the pile, not the permission: with nothing waiting the seat stays but
  goes quiet and says why on hover, and with drafts it looks and behaves
  exactly as before.
- **A locked string stops being counted as untranslated work.** The Translation
  Manager already left locked rows out of its numbers — a locked string is
  served as its source in every language, so there is nothing owed — but the
  «untranslated» filter went on listing them, so the pill promised one row and
  the list handed you two. And the row itself said «not translated», which is
  the opposite of what is happening. The filter now asks the same set the count
  asks, and the row says «locked» and «served as source». A locked row that
  DOES have a translation is unchanged: its word was already true, and the note
  beside it already said the rest.
- **A term's own archive gets the doors every other page has.** Standing on a
  category or tag archive, the admin-bar chip already said what that term owed —
  but it offered no way in: «Open translation bar» and the language map were
  both there only for posts, so the one screen where a term's own text is on
  display was the one screen that could not open it. Both rows now appear, and
  each language row lands on that term's archive in its own language.
- **Two kinds of leftover string get their word back.** A string a form once
  contributed, or a term name no term carries any more, was listed in Strings
  with no subtitle at all — 16 of 37 rows on a real site. They now say «No
  longer in any form» and «No longer in any taxonomy», the way a leftover menu
  label already said its own. Rows that already had a subtitle keep it.
- **«N linked pages need work» now names the pages it will show you.** The
  label counted URLs and the door it opened counted PAGES, so a destination
  reachable by more than one URL (its source permalink, its prefixed one, its
  translated slug) was counted once per URL: «8 linked pages» opened an
  inventory of 6 and the chip renamed itself under the click. Both come from
  one derivation now — and the page you are on is no longer counted among its
  own linked pages, because the deck beside that button is already about its
  debt. If the set shrank since the button was painted, the bar says so
  instead of quietly opening a shorter list.
- **The translation bar docks.** Dragged and released, it now magnets to the
  nearer edge of the screen — two seats instead of a free plane, so the bar can
  no longer be left half-off the viewport or in a spot where what opens has
  nowhere to grow. Everything else follows from the seat: the docked edge is
  the anchored one, so the deck and the station card grow toward the free side;
  the data band reads toward the screen (docked low it sits above the controls,
  docked high below them); and a card opened from a control in the bar — the
  language menu, the marks key — attaches to that free edge, aligned with the
  button that opened it, instead of floating away from it. The horizontal drag
  and the remembered position stay; a bar parked by an earlier version keeps
  the side it was left on. At the top seat it clears the WordPress toolbar.
  **Docked, it is a BAND** — edge to edge, square-cornered, its controls on one
  line and the page moved out from under it. Before, it was a 1010px box, and
  that width had quietly stopped being wider than the widest phase: the row
  wrapped, the ✕ ended up on a line of its own, and the page showed through
  under the taller bar. The 1010 is now how wide the CONTENT is allowed to get
  inside the band, so the three bands stay aligned with each other. Dragging
  makes it a compact box again while your finger is down and it becomes a band
  on release; in the builder it stays the floating box it was, because there
  the bottom edge belongs to Etch.
  And a docked bar takes SPACE rather than covering the page: the document
  moves out from under it, the way it does for WordPress' own toolbar, so the
  site's menu at the top and its footer at the bottom stay reachable. What is
  reserved is the bar's frame — its controls and its status line — while the
  station card that opens and closes as you walk the page flies over the text
  instead of pushing it around.
- **The panel speaks the editor's language, not the page's.** On a translated
  page it listed WordPress' own labels — post types, taxonomies — in the
  language of the page being edited («Entradas», «Páginas» under a Spanish
  URL): the plugin moves WordPress to the page's language before `init` ever
  registers a label, which is right for the page and wrong for a screen made
  for the logged-in editor. The panel's payload and its REST answers are now
  built in the user's own language — their profile setting, or the site's when
  they never chose one — while the page underneath keeps serving in its own.
  **WordPress' own toolbar follows the same rule**: on a translated page it used
  to speak the page's language while the plugin's chip beside it spoke the
  user's — one strip, two languages. The chip goes on naming the language of
  the page it is looking at, because that is a fact about the page and not
  furniture.
- **Flipping an automation toggle no longer reopens the settings drawer.** The
  save re-mounted the whole drawer (re-firing its entrance animation — a flash
  on every flip, inherited from the first automation toggle), and a post type
  the server refused stayed painted as granted. The drawer now repaints its
  body in place, and what stays painted is the server's answer.
- **The multilingual sitemap no longer contradicts the robots meta.** A page
  the active SEO plugin marks noindex (Yoast, Rank Math, Slim SEO, SEOPress —
  each read from the per-post storage that plugin actually writes) was still
  listed in every language, which Search Console reports as «submitted but
  noindex», once per language. Such pages are now excluded by default, and the
  new `zero_lingua_sitemap_include( bool $include, int $post_id )` filter lets
  a site exclude what carries no noindex meta and still is not a page — a
  whole post type, a one-off URL, a type-level noindex switch living in the
  SEO plugin's options (those are NOT honored automatically; the filter is the
  hatch). Reported from production, where the sitemap was blocking a Search
  Console submission.
- **The bug-class audit's harvest** (53 findings across 8 classes): four N+1
  query shapes of the same form, three unreachable hreflang branches now
  covered, the MCP overview surface down from 226 queries, per-request
  memoisation of orphan counting (a panel open at client scale: 21→2 ms),
  uninstall no longer preserves a repair flag — and the regression gate itself
  learned to protect its fixtures, measure at scale, and refuse vacuous
  greens.
- **Translation textareas in the panel resize vertically** (they were fixed at
  ~2 lines, which made long strings unpleasant to edit).
- **The station card is the paragraph.** The bar's card now shows a composed
  station as one sentence at rest — the original and the translation, each
  wearing its locale — instead of the fragments it is stored in; the strip of
  marks appears only while you are editing it or a paste is parked on it.
  Locking follows: one padlock for the whole paragraph (and one per attribute
  row), never one per fragment. Language tags are the locale WordPress spells,
  `en_US` and `es_ES`, in the same bordered chip the console's language list
  uses. Attribute rows are edited in the same line-shaped field the text uses,
  with no read-only copy above them. Save and Save draft moved out of the
  bottom band into the card's own action row — one button that changes seat,
  never two — and the deck's «1 unsaved edit» became the door back to the
  station holding it. The station's AI button says «re-translate», without a
  count that named the fragments.

- **A paragraph is translated as a sentence, not as fragments.** A paragraph
  broken by a link or an emphasis is several rows in the store and one sentence to
  translate — and sent row by row, a model decides gender, number and word order
  from fragments that have no neighbours. It now travels whole, with its links and
  emphasis carried as paired marks, and is split back into its rows by MARK rather
  than by position, so a language that moves the link still lands every word in the
  right row. The answer is checked before anything is written: a translation that
  loses or invents a mark, or that merges two runs into one, is asked for once more
  and then left alone — the paragraph stays untranslated and says so, rather than
  being written half-right. Nothing is ever half-written: it is every row or none.

- **A machine translation may not invent a link.** The rule that a translation must
  carry its source's own tags — no new link, no dropped emphasis, no repointed
  `href` — guarded the panel's own save and not the AI's. It guards both now, on
  every AI verb: an answer that authors structure the source never had is refused
  and the row is left untranslated. It matters most on ordinary prose, because the
  text a site hands the model is not always text the site's owner wrote.

- **The Translation Manager edits a marked-up paragraph as a sentence with
  pills.** A Gutenberg paragraph whose source carries its own `<strong>`s and
  links used to appear in the manager as raw HTML in a textarea, and pasting a
  translation over it ended in the server's refusal («Not saved — invalid»),
  with the pasted text gone. The row now edits like the page's own bar does —
  the words are yours, the pills' edges are not — and a paste or a fresh draft
  that lost the marks parks into the same placement screen: the same chips
  wearing the source's own words, the same automatic placement when a mark's
  words already appear, the same «leave in the original», and the text held
  safe across a reload until the paragraph is put back together and saved with
  its structure intact.

- **The bar's own field for such a paragraph stops swallowing that same paste.**
  Pasting a plain-text translation over a marked-up paragraph's field in the
  translation bar used to write the text with its tags silently gone — the page
  showed it as accepted, and Save was then refused by the server's structure
  guard. The field now checks that every mark survived, and a paste (or a typed
  replacement) that lost them parks into the same placement screen, with the
  same chips and the same way back; putting it together writes through the same
  writer every keystroke already used.

- **The console breathes at full width.** On a wide window the console's table
  stretched edge to edge: the item and its language chips on the left, the row's
  `…` menu pinned to the far right, and ~900px of nothing between them. The
  table block now settles at ~900px and centres — title bar, column header and
  rows in one aligned column — so every control sits next to the content it is
  about. Narrow windows are untouched.

- **«Clear translation» in the manager's row too.** Emptying a translation
  existed in the translation bar and nowhere else; in the manager, a row could
  only be overwritten. The active row now offers the same act with the same
  grammar: one click for a draft, two — the button itself asks to confirm — when
  the translation is live, because emptying it changes what a visitor reads.
  Typing again disarms it, exactly like the back button.

- **A page's unreachable string is now said on a page you can visit.** The bar's
  note «N strings of this page do not show here» existed and no seeded page
  could show it; its test skipped itself saying so. The seed now carries a page
  whose link has an accessible name and no visible text — an aria-label the page
  claims and no block walks, the icon-only control every real site has — and
  the note, its wording and its count are pinned by the suite.

- **The bar's language zone reads like the sketch.** The redundant pencil icon
  is gone — the language name itself has always opened the menu. The zone is a
  fixed seat now: the stepper arrows sit at its two ends and stay put when the
  language changes, the name (with its tag) is centred between them, and a name
  that does not fit is cut on the right — the full name is one click away, in
  the menu the same button opens.

- **The station navigator says WHAT again.** The excerpt returned between the
  arrows — a conscious reversal («not necessary, but it re-situates you») of
  the crumb-only decision: the crumb keeps saying where, the count how many,
  and the station's own words ride beside them, cut when they do not fit. When
  space runs short, the navigator yields before the action buttons do: a label
  is worth more than an excerpt.

- **The band's icons sit with their words.** The ▶ of «Translate all with AI»
  and the ✓ of «Approve & publish all» rode the text baseline and wobbled; they
  are centred with their labels now, and a narrow seat truncates the label —
  never the button's shape.

- **«Human only» answers while you are typing.** Clicking the chip with the
  paragraph's hot field open protected the translation and showed nothing — and
  a second click, invited by the silence, would have un-protected it. The chip
  now flips in place, with the caret and the typed text untouched.

- **Placement takes over live.** Writing a fresh translation over an
  untranslated paragraph — or any edit that loses the marks — now enters the
  placement flow immediately: the same screen, «0 of N placed», chips wearing
  the mark's own words with a place verb (and ↗ when the mark is a link), the
  caret carried across so you keep typing without re-clicking. Nothing touches
  the rows until every mark is placed, and the informative strip folds while
  the placement is on screen — one drawing of one fact.

- **The station card gets its head band** (One Band L v3, first slice). The
  string's state moved to the TOP of the card — language tag, status dot and
  word, «translated by AI / written by hand» with its date at last (the
  `updatedAt` the wire always carried and nothing painted) — together with the
  string's two actions: re-translate and approve ⏎. Everything else lives in
  the band's ⋯ menu, said in full words: «human only» with a real checkbox and
  its sentence, «clear translation» with its two-step arm intact, and «copy
  source» (new — the original into the field as a starting point). The old
  foot slims to the Save seat, whose law does not change; the head is pinned
  while a tall station scrolls, inheriting the foot's old lesson.

- **Every line decides in one axis.** «serve source», «human only» and the
  row padlocks — three dresses for the same two decisions — are replaced by
  ONE control on every work line (paragraph, plain row, attribute): at rest a
  mono annotation at the edge (`·source ·hand`) that draws nothing when
  nothing departs from the norm; on hover or keyboard focus, the same two-word
  switch, overlaid with a veil so only the active line spends space. The
  paragraph's switch still stands for the whole sentence (every hash in one
  request), an unlockable row still only states its lock, and the full
  sentences live once, in the head band's ⋯.

- **A reference language, for reading while you write** (One Band L v3 §3).
  The origin stays fixed — it is every string's identity and what the AI
  translates from — but a person can now choose which translation to READ as
  support: pointing at any language in the menu reveals «as reference», one
  click chooses it, and the SOURCE block says what is being read with its own
  «remove». On the card, a row that has that translation shows it on the
  source line — [locale · reference] chip, «via en_US» beneath — and a row
  that does not keeps its source; the composed paragraph always keeps its
  marked source, because the marks are the source's. The preference is the
  person's: remembered by the browser across sessions, never sent anywhere.
  A one-row station also stops printing its row label (the navigator's crumb
  already names the element).

- **The language band goes mute, and draws its progress** (One Band L v3,
  corrections 3-4). The deck leads with the language's NAME and short code,
  then a segmented progress meter — done in the foreground ink, review in
  clay, untranslated faint, at a constant width so the band never dances —
  then the piles in words, exactly as before. «Approve & publish all» leaves
  the action row for this band and only EXISTS when the line is full and
  something waits: the gate you can always press, or no gate at all
  (derogating the «keeps its seat, greyed» rule). The action row keeps the
  machine's act — «Translate all with AI» — and the word «idle» is gone: at
  rest the activity slot is silent, and the engine explains itself in its own
  button while it works. The station's approve gained the park guard: a
  paragraph waiting for its marks refuses to publish its stale text, named.

- **The card wears the v3 layout.** «the whole sentence» speaks in the same
  micro-mono voice as the other section labels; the source row leads with a
  dashed **[locale · source] chip** (the element badge left the card — the
  band's navigator already says `main›p`); the translation's own language chip
  died with it («the band said it a third time») and a thin **rule** marks the
  work line instead; attribute rows gain their short locale before the value;
  and the ATTRIBUTES heading carries its count with the axis words at the
  right edge, so the annotations' column is never loose letters.

- **The placement screen moves into the paragraph's own line.** While a paste
  was parked, the station card showed the sentence twice — the placement text
  above and the store's stale line below. The parked text now sits where the
  translation always lives (same label, same source row), and the band under it
  is typed per Marco's paragraph mockup: one chip per mark — all of them — with
  the mark's TYPE on its face (internal/external link, bold, italic…), a number
  only when two share a family, ↗ for links and the letter-as-icon for the
  rest, and each chip's own state: a clay «place» verb while it waits,
  «fitted on its own ✓» when the proposal seated it, «placed ✓» /
  «left in the original ✓» when done. The note counts the debt again
  («2 unplaced · approve waits») because the progress now lives on the chips —
  a conscious reversal of the «1 of 4 placed» formula; the mark's own words
  stay one hover away in the chip's title. Typing on a placement screen also
  keeps the browser's copy fresh now, so «safe here» covers the words typed a
  second before a reload. The manager row's screen wears the same band.

## [0.6.4] — 2026-08-23

### Fixed

- **A figure the field seam had already converted is no longer converted a second
  time when the template writes the unit around it.** 0.6.3's second seam reads the
  FINISHED text of a block, so it cannot tell a figure the template formatted (which
  nothing of ours has touched) from one converted on the way in — and it was given a
  memory of what it had written to tell them apart. That memory was keyed on the
  WHOLE VALUE, and a template composes around the value it was handed: `{hours} h`
  arrives as one node, `3,074 h`, while what we wrote was `3,074`. The memory missed
  its own output by the width of a unit and ran the rule backwards, so a field
  holding `3.074` was served to an English reader as `3.074 h` — three point oh
  seven four hours instead of 3074, off by a thousand and invisible. **Any 0.6.3
  install whose template writes the unit outside the field is affected**; the
  fixtures could not see it because every spec row on `zl-numbers` put the figure and
  its unit in sibling nodes, which is the one shape that is safe. The memory is now
  of the FIGURE — the digits and their separators, without the symbols and units
  around them — and the fixture grows the row that was missing.
- **And that memory is no longer consulted while CONVERTING.** It lived inside
  `Numbers::localize()`, which meant it governed every path the product has had since
  0.6.2, on every site, including sites with no Etch at all. Two figures that are each
  other's answer — `1,200` is twelve hundred in English and serves as `1.200`, while
  `1.200` is one point two and serves as `1,200` — collide on any page carrying both,
  and the second one silently kept the source notation. It is asked now through
  `Numbers::wrote()`, from the one seam that needs it and nowhere else, so the worst
  this memory can do is make the NEW behaviour decline; it can no longer make an
  answer 0.6.2 got right come out wrong. Both shapes are pinned on the fixture page
  and in `NumbersTest`, and the mutation that reproduces the original defect (keying
  the memory on the whole value) turns both red.

- **`$wp->request` is the URL the visitor asked for again.** 0.6.0 handed
  `$_SERVER['REQUEST_URI']` back to the visitor's URL the moment WordPress had parsed
  the rewrite, because everything downstream reads it as «the current URL». There are
  TWO copies of the request, and only one of them was handed back: WordPress writes
  `$wp->request` from the same rewritten string (`wp-includes/class-wp.php`:
  `$this->request = $requested_path`) and fires `parse_request` afterwards, so the
  property kept wearing the rewrite for the whole rest of the page. Reported from the
  first production install with SEOPress PRO's own diagnostic attached: on
  `/de/baumaschinen-mieten/` its regex redirect matcher was handed
  `/baumaschinen-mieten`, so a rule anchored on `^/de/` — the natural way to write a
  redirect on a multilingual site — could not match a request plainly under `/de/`,
  while its literal rules still worked because they try fifteen URL variants. In a
  target language the same read is worse than a missing prefix: `/en/used-machines/`
  arrived as `gebrauchte-baumaschinen-kaufen`, the German slug, on an English URL —
  and `home_url( $wp->request )`, which is how a matcher rebuilds the URL, inherited
  both. `Router::restoreParsedRequest()` now hands the property back on the same hook
  and in core's own shape (home-relative, unslashed, no query). Nothing in core reads
  it after writing it — measured on WordPress 7.0.4, `$wp->request` appears nowhere in
  `wp-includes` or `wp-admin` — so every reader downstream is a plugin or a theme, and
  every one of them means the URL the visitor asked for. Two restraints: the value is
  derived from the URI that ARRIVED and never rebuilt from the language registry, and
  it is written only while the property still holds what we handed the parser, so a
  plain-permalink install or another plugin's deliberate value is left alone. What
  needs the SOURCE path — the archive `hreflang` cluster and the switcher's generic
  branch, which both feed `LocalizedUrl::forArchive()` — now asks
  `Router::sourceRequest()`, one accessor instead of two copies of the same read.
  Pinned in `RouterResolveTest` (4 cases, incl. a subdirectory install and the
  left-alone value) and in `tests/request-uri-check.php`, which judges it through
  WordPress' own parser; both go red if the restore is un-wired.

## [0.6.3] — 2026-08-19

> **Upgrade note — purge the page cache after updating.** The first entry below
> changes the HTML of pages whose translations did not change, so nothing invalidates
> a cached copy: a page cache built by 0.6.2 keeps serving the old figures until it
> is purged once.

### Fixed

- **A figure the TEMPLATE formatted follows the language too.** 0.6.2 gave a bare
  figure its road, and on the install that reported it the home counters were right
  the next day — while every machine spec beside them stayed German on `/en/`.
  Measured on that site with 0.6.2 live and the cache purged: of the **779 spec
  values on the English archive, 130 differ from the German one — 128 of them the
  words «On request» and two of them a price. Not one figure changed.** The cause is
  not the rule: those fields hold the MACHINE value `3074`, and the TEMPLATE puts the
  separators in with Etch's own `numberFormat` modifier, whose decimal point and
  thousands separator are literal arguments typed into the template. What arrives at
  every seam the plugin owns is `3074` — no separator — which is exactly the value
  `Numbers` must refuse, because a run of digits with no separator is «Year of
  manufacture 2022» as often as it is a quantity. Etch then formats it, long after
  us. `Frontend\TemplateNumbers` reads the figure at the OTHER end instead, where it
  is finished: `etch_process_shortcodes` hands us the resolved text of an `etch/text`
  block after dynamic data, modifiers and sanitising have run, and `3.074` arriving
  there is exactly the shape the 0.6.2 rule was built for — same rule, same traps
  (the year, the ID, the IPv4 address, dates, versions), same
  `zero_lingua_localize_numbers` veto. It is indifferent to HOW the figure got its
  separators — Etch's modifier, a `number_format()` in the site's own PHP behind a
  dynamic field — but NOT to a shortcode: this filter is asked before
  `do_shortcode()` runs, so what it sees is `[machine_hours]`, never the figure that
  shortcode prints. Only `etch/text`, the words a visitor READS: Etch passes
  attributes through the same processor, and a figure in a `data-…` attribute is a
  value some script parses, not language. And `Numbers` remembers every figure IT
  wrote — read at the new seam and nowhere else — without which the two seams undo
  each other and an authored `10.000+` converts straight back to `10,000+`
  (measured; the 0.6.2 fixtures go red on it). Separators that are NOT the source
  language's own convention are a deliberate house style and are served as written
  in every language, the same stance `PriceFormat` takes on a store's separators.
  Fixture: two new rows on `zl-numbers` reading one raw field through the modifier —
  one in the site's notation, one in a house style — asserted in assert.sh.
- **robots.txt stops carrying a language.** Core fires `template_redirect` and only
  then branches into `do_robots()`, so `HomeUrl` armed for it and every line another
  plugin built from `home_url()` came out inside a language's URL space. Measured on
  the first production install (prefixed default, SEOPress): its sitemap line read
  `https://site/de//sitemaps.xml` — our prefix AND our trailing slash (the
  deliberate WPML-parity shape) concatenated onto by a plugin that expected core's
  unslashed home, in the one document where a language prefix means nothing at all.
  A crawler was handed a language's front door as the address of a site-wide file.
  `HomeUrl::arm()` now declines to arm on a robots.txt request; our own line already
  read the raw root, core builds its `Disallow` paths from `site_url()`, and an
  explicit `zero_lingua_switch_language()` still wins as everywhere else. Pinned in
  `HomeUrlLayerTest` — the same request, one flag apart, still localizes.

### Known limits, stated

- **A figure inside a sentence is the translator's, not ours.** `Numbers` speaks for
  a value that is entirely a figure; `3.074 h` written into prose is a string, and
  what it says in the target language is whatever the translation says. That is why
  a `%%variable%%` a third-party SEO plugin expands INTO a rendered meta description
  arrives past every seam we own and keeps the source notation.
- **A field value that a template re-parses.** On a site whose source language groups
  with a comma (`en`, `ja`, `he` …) and whose target groups with a point (`de`, `es`,
  `it`, `nl` …), a field holding `1,200` is served to the template as `1.200` — which
  PHP reads as 1.2, so a template that then pipes that same field through a numeric
  modifier prints `1`. Narrow (it needs a field written WITH a separator AND a
  template that re-parses it) and `zero_lingua_localize_numbers` turns it off for the
  field, but it is real and the honest place to settle it is the next minor, not a
  patch.

## [0.6.2] — 2026-08-18

> **Upgrade note — language packs.** WordPress itself now speaks the language of
> the page (dates, code-formatted numbers, core and plugin strings) — provided
> WordPress' translations for that language are installed. A language you add
> from now on fetches its pack; for the languages you already have, disable and
> re-enable each one once in the panel's Settings (that fetches it too), or run
> `wp language core install <locale>`. Without the pack nothing breaks — those
> strings simply stay in the source language, as they did before.


### Added — Numbers follow the language

- **A bare figure is served in the notation of the language being rendered.**
  Reported from the first production install (German → English): every label on
  the page was translated and the figures beside them were not — `10.000+` under
  «machines sold worldwide», `3.074` under «Operating hours», `19,8` under
  «Weight» — on a page declaring `lang="en-US"`, where an English reader reads
  `10.000` as ten. Not a translation failure: a value with no letter in it is not
  language, `Extractor::unit()` refuses it (correctly), and so it had no path at
  all — not the panel, not the memory, not a model. `Translate\Numbers` gives it
  the one path it can have: re-written ON THE WAY OUT, in `Resolver::translateText`
  where `unit()` answers null, and never stored — the panel and the AI never see a
  figure. **The rule is one sentence: a value with no letters, whose only run of
  digits is a well-formed number in the SOURCE notation and carries a separator, is
  re-written in the target notation.** The separator is the author's declaration
  that this is a quantity — either one: a grouped thousand or a decimal comma —
  and its absence is what keeps `Year of manufacture 2022` and `ID BEBF627`, two
  rows above the hours in the same spec list, exactly as written; that trap is why
  «touch nothing» was defensible until now. Dates (`12.05.2024`), versions,
  times, phone numbers and ranges do not match by construction; `1234,5` becomes
  `1234.5` and never `1,234.5` (grouping the author did not write is not added);
  a value with letters (`3.074 h`, prose) is a string and keeps the memory's road.
  Both reported surfaces through the one funnel: a custom field (Meta Box, ACF,
  …) via the dynamic-data seam and a bare figure typed into an Etch text block —
  and components, loops, menus, terms with them. Own locale table (language row +
  regional exceptions: `de_CH`, `es_MX`, `pt_PT`, `fr_CH`, `en_ZA` …), not
  `number_format_i18n()` (follows the ACTIVE locale, not the rendered one) and not
  `intl` (neither guaranteed nor stable across ICU builds); a locale the table does
  not know means «do not touch». Space-grouping locales are read in any of the
  three spaces and written with a no-break one. `zero_lingua_get_translation()`
  keeps its documented `null` for a figure — its Resolver is deliberately not
  wired. New filter **`zero_lingua_localize_numbers`** (`bool`, `$value`,
  `$localized`, `$lang`) vetoes a re-write for the site whose spec fields carry
  dotted part numbers. An IPv4 address is left alone: four groups that each fit
  an octet (`192.168.100.200`, also a well-formed German number — ICU parses it
  as one, measured) are served as written unless a group is `000`, which no
  address writes and every round billion carries, so `1.000.000.000` still
  converts; asymmetric on purpose (a re-written address is broken, an
  un-re-written oddity is what every other plugin serves today).
  Measured end to end on the dev site (en → es): `/es/detalles-de-la-maquina/`
  serves `3.074`, `19,8`, `10.000+` and keeps `2022`. Fixtures: `NumbersTest`
  (74, mutation-checked ×5), `tests/number-format-check.php` (the real seams,
  nothing stored, the API contract, the veto), and a fixture page of its own,
  `zl-numbers` (the reporting site's spec sheet mirrored; assert.sh ×19).

### Added — WordPress itself speaks the language of the page

- **The page's language is known before WordPress loads a single translation.**
  Measured before this: on a served `/es/` page with the es_ES pack installed,
  `get_locale()` said `es_ES` — and `date_i18n()` answered «14 November 2023»,
  `number_format_i18n(1234.5)` answered `1,234.5`, `__('Page not found')`
  answered English. The `locale` filter was right but late: the language was
  first known at `do_parse_request`, and wp-settings.php had already called
  `load_default_textdomain()` and built `$wp_locale` (month names, separators)
  with the SITE's locale; nothing reloads those, and once the filter did answer,
  core's own `switch_to_locale('es_ES')` returned false («already there»). WPML
  and Polylang answer the locale from the URL before text domains load;
  `Router::primeLanguage()` is the same move at `plugins_loaded`, through
  `Router::languageOf()` — the prefix judged with exactly the gates `resolve()`
  applies (enabled, not the default's own prefix while it serves bare, canonical
  casing, never a non-live language over REST) and pinned to agree with it on
  every URI shape the router tests know. So dates, code-formatted numbers, core
  strings and — with their packs — theme and plugin strings follow the page.
  Measured over HTTP with the real es_ES pack: `/es/<nonsense>/` titles «Página no
  encontrada», the source keeps «Page not found». `tests/frontend-locale-check.php`
  (regression stage 3n) re-enacts wp-settings' two calls against a fixture text
  domain it writes and removes, then proves the ORDER over HTTP on the 404 title;
  unhooking the early call turns its HTTP section red.
- **WordPress' own translations are fetched when a language is added or
  enabled** (`Lang\LanguagePacks`, best effort: file modifications allowed,
  filesystem reachable, an actor allowed to install languages — a logged-in user
  with `install_languages`, or WP-CLI). WordPress ships en_US only; until now
  nothing in the product said so, and a site would translate its content and
  keep serving English dates and English core strings beside it. Nothing here is
  required for the product's own translation. The panel does not yet SAY which
  packs are missing — that is a per-language field, and the drift gate rightly
  refuses one that does not reach the client (Hub chip + panel.js), which is work
  in flight elsewhere; `LanguagePacks::installed()` is ready for it.
- **A figure wearing its unit (`3.074 h`, `1.200 t/h`) is served with its figure
  right when nobody has translated it yet.** As one value it IS a string — it has
  a letter, it is collected, listed and translatable, and the memory's answer wins
  the moment it exists — but until then it was a number an English reader got
  wrong. ONE unit token of at most five characters, set off by a space; the space
  is what keeps CSS lengths (`1.5rem`) and glued shapes out, the length is what
  keeps prose out (`10.000 Maschinen` stays the source). `ResolverNumbersTest`
  pins the order (memory first, then the fallback; never on a URL slot; a Resolver
  without Numbers answers null throughout).
- **WooCommerce prices follow the language** (`Frontend\PriceFormat`). WooCommerce
  formats every price from two site-wide options and never from the locale, so a
  German store read `1.299,00 €` on its English page. WPML's documented answer is
  to translate `woocommerce_price_decimal_sep` and `…thousand_sep` by hand per
  language; here the two options answer the rendered language's notation on a
  translated page, from the same table Numbers uses — ONLY when the store's own
  separators are its language's convention (a deliberate house style is served as
  configured), never in the admin or the source language, and never past
  `zero_lingua_localize_price_format`. Read through `pre_option_*`, which is what
  WooCommerce, its blocks and every extension share and what makes it measurable
  without WooCommerce installed. Known edge, stated: the Store API is addressed
  without a language prefix by the cart/checkout blocks.
- **An IPv4 address is a number too, and it is left alone**: see the Numbers entry
  above (`192.168.100.200` vs `1.000.000.000`).

### Added — The update check counts installs, and says so

- **Active installs are counted from the update check the plugin already makes,
  the way wordpress.org counts them — and the count is anonymous by
  construction.** WordPress core sends `User-Agent: WordPress/<version>;
  <home_url>` on every outbound request, so the update server has always
  received the site address and WordPress version with each check; it recorded
  nothing. Now it keeps ONE row per (UTC day, site) where «site» is an HMAC of
  the address under a random key that lives that one day — in Cloudflare KV,
  not D1, because D1's always-on Time Travel could restore a «deleted» key for
  30 days and KV has no point-in-time recovery; deleted minutes after the day
  flip (00:05 UTC cron), 48 h expiry as the backstop — plus the version numbers
  and the country of the request. **Our store holds no IP address and no URL,
  ever** (the raw request is Cloudflare's to handle, as for any site behind
  it). While a day's key exists the rows are pseudonymous data in our hands,
  matched against nothing; once it is gone, nobody — us included — can link a
  row to a site. **Only builds that ship this notice — this one and later —
  are counted**: the server ignores a fetch that carries no `v`, so an older
  install is not a number until it updates and can read what it agreed to. The
  request itself changes by two facts about the software and none about a
  person: `?v=<plugin version>&php=<major.minor>` (`UpdateChecker::fetchUrl`),
  so the number can be read per version before a `requires_php` bump. Switch a
  site out with `define( 'ZERO_LINGUA_UPDATE_STATS', false )` or the new
  **`zero_lingua_update_stats`** filter: the check then carries `stats=off`
  **and a bare `WordPress` user agent — on the manifest fetch and on the
  package download alike** — so neither the address nor a version travels; the
  opt-out is enforced on the site's side of the wire, not promised by the
  server (which refuses either signal on its own); updates work either way.
  Only the bare core user agent counts, so a WordPress pingback verification
  aimed at the endpoint cannot have someone else's site counted, and a
  per-isolate write fuse bounds what a spoofing loop can cost. Disclosed where
  a site owner looks:
  README → *Privacy — what leaves your site*, the panel's License tab (which
  says whether THIS site is counted, read from the same checker that builds
  the request), and Settings → Privacy → Policy Guide
  (`wp_add_privacy_policy_content`). Server side: `deploy/updates-worker`
  (D1 in Western Europe for the rows, KV for the key, crons at 23:00 UTC —
  mint tomorrow's key ahead of the flip — and 00:05 UTC — delete yesterday's —,
  `schema.sql`, `stats.js` with a `node --test` suite); `bin/installs.sh`
  reads the numbers with a bearer token. Fixtures: `UpdateCheckerStatsTest`
  pins exactly which keys go on the wire, that the opt-out sends none of them,
  no address and no version on either request, and that the query string never
  moves scheme/host/path — the host pin and the signature gate are untouched;
  the settings e2e spec asserts the panel's disclosure.

## [0.6.1] — 2026-08-18

> **Upgrade note — purge the page cache after updating.** The first fix below
> changes what a page cache stores a translated page UNDER; a cache built by 0.6.0
> holds `/de/…` pages in the slots of their bare URLs and keeps serving them from
> there until it is purged.

### Added

- **SEOPress's site-wide title/description templates are translated** — the ones
  with no post to hang on: post type archives, taxonomy archives, the home (a
  static front page with no SEO title of its own, or the latest-posts front),
  author / date / search archives and the 404. Measured on the first production
  install: the English rental catalogue and the English home served the German
  title and description from exactly these templates while every page beside them
  was right. `Seo\GlobalTemplates::SITEWIDE` names where SEOPress keeps each one
  (10.1: `seopress_titles_home_site_title/desc`, `seopress_titles_archive_titles`
  — singular, unlike `tax_titles` and `single_titles` — `seopress_titles_tax_titles`,
  the author/date/search/404 leaves); `Seo\SiteTemplates` collects them as
  site-global strings with a producer of their own (`Store\Producer::SEO`, «SEO
  template» in the Strings pool) and translates them INSIDE the option SEOPress
  reads, so its `%%variables%%` expand after us — a translated frame gets the site
  name and the archive's own label dropped into it. The three hazards
  GlobalTemplates listed against filtering this option each have an answer and a
  test: the filter answers only an armed (`template_redirect` 100), translating,
  front-end read — a settings screen, a REST call, an upgrade routine at init and
  the default language all read the source; a `pre_update_option` belt puts the
  source back into any write that carries a translation this request served; and
  a translation that lost or invented a variable is refused, as for the per-post
  templates. Served as plain text because SEOPress `esc_attr()`s what it prints
  (the `&amp;amp;` double escape). Measured end to end with SEOPress 10.1
  installed on the dev site: `/es/proyectos/` and `/es/` render the Spanish
  template, `/projects/` and `/` the source, an untranslated language the source.
  Residual, on purpose: `%%cpt_plural%%` expands to the post type's LABEL, which
  is registered by code and not yet a translatable surface.

### Fixed

- **The request URL is handed back to the visitor's URL as soon as WordPress has
  parsed it.** The Router rewrites `$_SERVER['REQUEST_URI']` to the SOURCE path
  so WordPress can resolve a translated URL, and it used to leave it that way for
  the rest of the request. Everything that ran after the parser read the rewrite
  as «the current URL» — none of it meant the source path. Measured on the first
  production install (FlyingPress, prefixed default): the page cache computed its
  file path from `REQUEST_URI` at write time, so the page rendered for
  `/de/impressum/` was stored under `/impressum/`; the bare URL then answered
  **200 straight from the web server**, ahead of PHP and of the 301 the Router
  would have sent — every URL on the site existed twice — while `/de/impressum/`
  itself was a cache miss on every visit because its own slot was never written,
  and an English render (`/en/contact/` rewrites to `/kontakt/` too) could land in
  a German slot. Not FlyingPress-specific: the same read sits under core's
  `get_pagenum_link()` and `add_query_arg()` (pagination and filter links), Etch's
  `{url.full}` / `{url.relative}`, `wp_login_form()`'s redirect, and every SEO or
  redirection plugin that matches rules against the request. The rewrite now
  lives from `do_parse_request` to `parse_request` — the parser's lifetime — and
  what still needs the rewritten shape asks `Router::rewrittenPath()`
  (CanonicalLocalizer, the sitemap's path fallback). One consequence handled on
  purpose: core's `redirect_canonical()` now compares its target with the
  visitor's URL, so a target equal to the REWRITE (the paged static front page —
  `/es/page/2/` handed over as `/page/2/`, core proposing bare-home + `page/2/`)
  is recognised as WordPress confirming the parsed request and suppressed, exactly
  as it was implicitly before. `tests/request-uri-check.php` drives WordPress' own
  parser over a translated URL and asserts both halves: the parser saw the source
  path, and everyone after it sees the visitor's URL.
- **A post type archive advertises its `hreflang` alternates.** `Head::hreflang()`
  had a singular branch and a term branch and nothing else, so `/de/mietpark/` on
  the first production install — a post type archive — emitted no alternates in any
  language while the page beside it did, in every version so far. Post type
  archives, the blog index (as a static posts page or at the root), date and author
  archives now emit the full cluster (+ x-default) through the same
  `LocalizedUrl::forArchive()` the switcher and the site's own archive links use,
  so the three can never name different URLs for one listing; a search results
  page is deliberately left out. `tests/seo-shapes-check.php` asserts the matrix of
  five URL shapes before and after the route migration; assert.sh §27 pins the
  archive's cluster and canonical against the manifest.
- **A SEOPress canonical on an archive keeps its language.** SEOPress hands the
  WHOLE rendered tag through `seopress_titles_canonical` and
  `seopress_social_og_url` (`<link rel="canonical" href="…">`, `<meta
  property="og:url" content="…">`) where Yoast, Rank Math and Slim SEO hand the
  URL; `CanonicalLocalizer` read every value as a URL, so on a SEOPress site the
  repair it exists for was a silent no-op — the very install whose report is
  quoted in its docblock still declared `https://host/mietpark/` from
  `/de/mietpark/` two releases after the fix shipped. A tag is now recognised, its
  URL attribute repaired in place and re-escaped as the plugin escaped it, and the
  comparison with the rewritten path is made on decoded paths (SEOPress
  `urldecode()`s what it renders; an umlauted slug was the one archive the repair
  would have walked past).

## [0.6.0] — 2026-08-17

> **Upgrade note — URLs change shape, and one of them stops answering.**
>
> Three of the fixes below change what a translated URL *is*, so every internal
> link, every `hreflang` cluster and the sitemap change with them. **Purge page
> and object caches after upgrading**, and purge any edge cache in front of the
> site — a cached page that still links to the old shape keeps sending visitors
> to it.
>
> The one that needs a decision rather than a purge: a hierarchical custom post
> type's translated URL used to be served with its rewrite base **stripped**
> (`/es/35-years/` instead of `/es/company/35-years/`). That address was never
> advertised by the product, but it answered — so anything outside the site
> pointed at one (a newsletter, an ad, an inbound link) now gets a 301 where
> WordPress can still guess the entry from its slug, and a 404 where it cannot.
> If you have such links, add a redirect rule.
>
> Upgrading runs **one deferred route rebuild** on the next `wp-admin` load, so
> an affected site heals without touching each entry. It is bounded and runs
> after `manage_options`, but on a very large site expect that first admin
> request to be slow. Term routes never stored their base, so nothing about them
> needs rebuilding.
>
> **Several numbers move, all on purpose.** A loop whose field holds a URL could
> never reach «translated» before and now can, so completeness chips on such
> loops go up; the post list's «done / to do» filter now agrees with the chips
> beside it; a string you LOCK leaves the counts entirely, because a text the
> owner says is not prose is not work owed; and **the Strings count drops by
> everything that now has a door of its own** — every term name, every term
> description, every menu label, every loop field. None of it is a data change:
> the same strings are stored, and each is one click away under Terms, Menus or
> its loop. What changed is that Strings finally means what its name says —
> what nothing else gives a home to — and that the counts stopped asking for work
> nobody can do, and stopped counting the same thing twice.
>
> **One control can change a public address, and it now says so.** Locking a
> string is new in this release, so nothing changes when you upgrade — no string
> is locked. But once you do lock one, be aware of what it means when that string
> is a term's NAME or a post's TITLE: the translated slug is derived from it, so
> freezing it sends that address back to the source slug, and **the old address
> stops resolving — it 404s rather than redirecting**. That is structural: the
> route tables store one row per (item, language) and overwrite it, so nothing
> remembers the previous path and there is nothing to redirect from. The padlock
> warns you, and names how many languages will move, before it does anything. If
> you need an address to keep working, set that language's slug by hand from its
> chip — a manual slug wins over the name, the translation and the lock.
>
> This is not new behaviour arriving with the lock, only newly visible: a
> translated slug has always followed the translated name, so editing or approving
> a title has always been able to move an address the same way. Keeping old
> addresses alive needs a redirect table the product does not have; the design is
> written down in `docs/DECISIONS.md`.
>
> **One new translatable surface:** the `src` of an `etch/element`. Elements that
> carry one gain a per-language row in the editor. It is discounted from
> completeness until you type a value, so a page full of images does not suddenly
> read as work owed.

### Added
- **One source word can now hold two translations.** In German — and in English —
  a plural is often spelled exactly like its singular: *Bagger*, *Container*,
  *sheep*, *series*. The product identifies a string by its text, so a term's name
  and its `singular_name` and `plural_name` fields were one entry with one
  translation, and there was nowhere to put the plural. A translation can now be
  attached to the specific **field** it came from: the container shows the shared
  string with a row under it for each field that uses the same word, and typing
  into one changes that field alone. Everything that does not diverge keeps
  following the shared translation, so you only touch what actually differs. The
  AI fills the shared translation only — the per-field wording is yours, which is
  the point, since only you know which is which. **Ordinary page text always gets
  the shared translation**: this works per field, deliberately, so giving one
  custom field its own plural cannot quietly rewrite sentences across the site.
- **Image `alt` text is translated**, on hand-written images, on media-library
  images (`etch/dynamic-image`, including its three shapes) and on `etch/svg`. An
  alt is what a screen reader reads aloud and what a search engine indexes, and it
  was staying in the source language on every translated page.
- **`aria-label`, `title` and `placeholder` are translated.** On an icon-only
  control the label is the *only* name a screen reader has, so an untranslated one
  left that visitor with a button named in a language they had not asked for.
- **Translated slugs are edited in the translation manager**, above the strings,
  in the same shape as everything else — with the source slug above the field and
  the served value as its placeholder, so an empty field means «follow the
  translated name» and clearing it is a visible way back. It asks before moving an
  address that already resolves.
- **The term editor says what every language holds.** wp-admin's term screen now
  carries a Zerø Lingua section: per language, the state, the translated name, and
  **the address it serves at** — which is how you find out that an untranslated
  language is serving the source slug. It reads only; editing is one door, and
  that door is the panel.
- **A locked string says so on the page you are looking at**, and clicking that
  mark opens it again so it can be unlocked. Its field is frozen rather than
  hidden, so an edit made before the lock is kept rather than silently discarded.

- **Taxonomy terms have their own place in the panel — and a term is a term,
  not a name.** A beta site with 22 inventory categories reported that the
  product could not translate taxonomy terms at all. It could — the names were
  collected, translatable, and already carrying a per-language slug editor — but
  they were listed among menu labels and code strings in a pool called Strings,
  reachable through an unlabelled glyph. A list that answers a question nobody
  knows to ask is not an answer.
  There is a **Terms** scope in the pill bar now, after your content types,
  because a taxonomy classifies content rather than being another kind of it.
  Each row is a TERM, and it holds everything a term has: its **name**, its
  **description** — collected for the first time — and its **own custom fields**,
  counted and translated together. Inside, one chip per taxonomy carrying its own
  registered label. The word is «Terms» and not «Taxonomies» because every other
  pill in that bar names what its rows are: «Pages 12» is twelve pages, and
  «Taxonomies 47» over forty-seven terms would be the only one whose word and
  number talk about different things.
  Term custom fields are read from the term's own meta rather than from whatever
  the site happened to render, which is what «collects some of them but not
  others» actually meant. Keys beginning with `_` are skipped — WordPress' own
  convention for protected meta — and values go through the same refusals as
  everywhere else; anything that still slips through is what the new per-string
  **lock** is for.
- **Menus have their own place too.** A menu is an object with a name and a set
  of labels, and its labels were in the pool with everything else, stripped of
  the one fact that makes them findable: which menu they belong to. There is a
  **Menus** scope now, one row per menu, its labels inside. The labels are read
  from the menu itself every time rather than from a record written when someone
  last saved it — because a menu nobody has edited since installing the plugin is
  a menu nobody had collected, and a scope that opened empty on exactly those
  sites would have repeated the bug it was built to end.
- **Strings means what its name says.** With terms, menus, loops and site
  identity each holding their own, the pool is now the RESIDUE — what no live
  container claims — and it is tested by asking the site, not by asking a record
  of what once wrote a row. That distinction is the whole rule: a loop field you
  DELETED keeps its provenance for ever but has stopped being in any loop, and it
  belongs in Strings, visible, precisely because nothing owns it any more.
- **Search finds everything again.** Giving terms a scope of their own quietly
  took them out of the global search, because the search read the pool: from the
  moment a term had a door, typing its name into ⌘K found nothing — and a search
  that finds nothing looks exactly like a site that has nothing. A door now
  decides where a string is NAVIGATED and never whether it can be FOUND. Terms
  and menus appear as themselves, with their own sections, and everything else
  the site holds still appears as text.
- **The taxonomy screen in wp-admin says what is translated.** The panel could
  list every category on the site, but the panel lives in the front end, and a
  person managing categories is in `edit-tags.php` — where the product left no
  trace at all. That screen now carries the same read-only **Languages** column
  the post list has, in the same colours and the same words, and clicking it
  opens the panel **on that term**. The panel could only ever be pointed at a
  post before; it takes a deep link now, which is also what lets the admin-bar
  chip on a category archive talk about the category instead of going blank.
- **Locking a string reaches its URL.** A locked term name kept a translated
  slug while the page showed the source — the product contradicting itself on one
  screen. A translated slug is a way of serving the name, so a locked name now
  falls back to its source slug exactly as an untranslated one does. A manual
  per-language slug override still wins over everything, which is the escape
  hatch if you need the old address to keep resolving.
- **The export carries what only it can carry.** `download memory` was losing
  three facts that live nowhere but the plugin's own table: whether a string is
  site-global, which collectors wrote it, and whether you locked it. Restored
  into a clean install, every row came back as a tombstone — hidden from Strings,
  refused by the approval tier — and every lock came back undone, ready for the
  next AI batch to overwrite the very strings you had frozen. Format v3 carries
  all three. It is still not a backup — translated routes and string↔post
  membership are left out because they rebuild themselves — but it is now a
  faithful handoff.
- **An embed can carry a different URL per language.** An `<iframe>` has no text
  node, so a Vimeo or YouTube embed was invisible to translation and a site
  needing a per-language video had to build the same section twice behind
  conditional blocks. `src` now joins `href` as a URL-valued attribute of an
  `etch/element`: it appears as an ordinary string on the item, takes a
  per-language value, and is swapped back through the same scheme allowlist that
  stops a poisoned memory row turning a link into `javascript:`. Like `href` it
  is DISCOUNTED from completeness until somebody types a value — a page full of
  images never reads as work owed — and an element that carries neither
  attribute declares nothing, so no empty rows appear beside your links.
  (`srcset` is deliberately not included: it is a compound format that would
  need parsing to round-trip.)
- **Nothing in a translation list is anonymous any more.** Strings with no page to
  open used to share one pool and show as bare text, which is how the report above
  reached its conclusion: everything its author needed was on that screen and
  nothing on it said so. Two answers, and between them they cover every string in
  the product.
  Inside a CONTAINER, the container names its own: a term's rows read `Name`,
  `Description` and then each custom field's key; a post's custom fields say which
  field they came from, beside the SEO title and meta description that were already
  labelled there. Nothing is inferred — the name comes from the same walk that
  collected the value.
  In the RESIDUE — what no container claims — each row still carries a subtitle
  naming its origin, `Custom field` or `Theme or plugin code`, derived from the
  provenance the row already stored. There are only those two left to tell apart,
  because everything else grew a door.
  What this deliberately does NOT do is make a field's name pretty: it reads
  `short_name`, not «Short name». A readable label means an adapter per field
  provider, forever, and the raw key blocks nobody — it is written down as a
  design in `docs/DECISIONS.md` rather than guessed at now.
- **…and that list can be asked questions.** Naming each row is only half an
  answer when there are hundreds of them. The Strings view now carries «filter by
  kind» chips beside the status ones — custom fields and code, the two kinds
  that remain — each showing its own count, so what the pool holds is readable
  before you click and one click narrows to it. Each count is of the UNFILTERED
  pool, so the numbers hold still while a filter is on and nobody wonders where
  the rest went; counts and filter are computed by the same SQL predicates in one
  query, so a chip can never advertise a number the filtered list contradicts.
  (The same component, with the same rules, is what the Terms scope uses for its
  per-taxonomy chips.)

### Fixed
- **Translations containing `&` were double-escaped on the page.** A German menu
  label rendered `Text &amp; Typografie` while the source rendered correctly on
  the very same menu. Etch escapes dynamic data itself, and the translation was
  arriving already encoded — source and translation reaching one sink in two
  different shapes.
- **The Languages column appeared only on categories and tags.** Every taxonomy a
  site actually defines was skipped, which is the opposite of what matters: it is
  custom taxonomy terms that needed it. It also wears the product's mark now, so a
  column called «Languages» on WordPress's own screen says whose it is.
- **A locked string is no longer served translated on a cached page**, and the
  builder's bar no longer counts it as work, lands its arrows on it, or lets Save
  send it.

- **A custom field only ever seen on a translated page was never registered, so it
  could not be translated at all.** Reported from a live build: MetaBox values
  rendered through Etch loops — option names, optional articles, machine names —
  never appeared in the string list, and nothing anywhere said why. Collection ran
  on the default-language render and nowhere else, so a team that works in the
  target language (reading `/en/…`, which translates and registers nothing) could
  never see those strings. The machinery was there the whole time; the door only
  opened from one side. Registration no longer depends on which language you are
  reading — the rule code strings have followed since they existed.

  The cost was measured, not assumed: in the steady state a page of 50 loop items
  pays **one extra query per request and ~9µs per item**, because collection
  compares the field set against the object's stamp and returns before touching the
  database when nothing moved. The first render after content changes pays eleven
  queries, once. Registering a source arms no cache purge, so a visitor's request
  never drags a route rebuild behind it.
- **«Approve N visible» counted, and approved, rows the status filter was hiding.**
  The bulk approve walked every loaded row with no regard for the filter, while
  «translate visible with AI» — the button beside it, in the same title bar — has
  always applied it. Review mode turns the `needs_review` filter on by default, so
  this was the panel's normal state and not a corner: a reviewer narrowing down to
  one pile pressed a button that promoted drafts out of every other pile, and the
  request was a clean 200 over a painted result. The count moved with the action in
  the fix, because the count is the promise — a number that keeps naming hidden
  rows is a label that lies even once the button behaves.
- **Every internal link to a hierarchical custom post type 404'd.** Reported from a
  live site with two MetaBox CPTs that differed in one argument: the flat one
  resolved everywhere, the hierarchical one answered nothing its own pages linked
  to. Translated routes for a hierarchical type were built from the ancestor chain
  alone — as if every hierarchical post type were `page`, the one type WordPress
  really does serve at its bare chain. A hierarchical CPT is served under its
  rewrite base like any other CPT, so `/company/35-years/` was stored as
  `35-years`: a path no visitor's URL can equal. The entry did answer, at that
  base-stripped URL, which is why this survived a suite and a beta — link-building
  and resolution read the same row, so they agreed with each other and only
  WordPress' own permalink disagreed. Admins never saw it either, because a preview
  opens the URL the panel builds.
  The route now carries whatever WordPress puts in front of the chain — the rewrite
  base, plus any permalink front it inherits — translated through the same
  per-language base map the flat types already used, and derived by subtracting the
  known tail from the served permalink rather than by re-reading the rewrite args
  (`with_front`, a filtered permastruct and a bare `'rewrite' => true` disagree
  about those). Pages are untouched: their path IS their chain, and a shape that
  cannot be subtracted keeps the old answer instead of getting a wrong one.
  Upgrading rebuilds the routes once, so an affected site heals without touching
  each entry. The base-stripped URL stops being an address: where WordPress can
  still guess the entry from its slug it 301s to the real one, and where it cannot
  it 404s — worth a redirect rule if anything outside the site was pointed at one.

- **A URL base translated in the settings stayed in the source language whenever
  another base sat in front of it.** Bases stack — WordPress puts the permalink
  front in front of a post type's rewrite base, which is what `with_front`
  produces by default — so `/blog/company/item/` carries two of them, listed as
  two separate rows in Settings → URLs. Only the leading one was ever swapped, so
  an admin who translated both got `/es/bitacora/company/item/`: half of what they
  typed, with no error and nothing in the UI to say the second row had been
  ignored. The archive link, the language switcher and the stored routes all
  agreed on that half-translated URL, which is why it resolved and stayed
  invisible.
  Paths that are nothing but bases — an archive path, the front subtracted from a
  permalink — now swap every base in the run; paths whose tail is CONTENT (a term
  path, a post's slug chain) still swap exactly one, because a term slugged
  `category` under the category base is not a second base. The Router's reverse
  map walks the same run, so a link the product emits and a URL a visitor types
  are undone the same way. The route rebuild that ships with the fix above picks
  these up too.

- **A translated term archive dropped the permalink front from its URL.** Third
  member of the same family, found while auditing the other two rather than
  reported: on a site whose structure has a front (`/blog/%postname%/`), core
  serves `/blog/category/guides/`, and the localized URL came out
  `/es/categoria/guides/` — one segment short, in every language, on every such
  site. `UrlBases::taxonomyBase()` built the base from the taxonomy's
  `rewrite['slug']`, which is only its LAST segment; `with_front` is on by
  default and on for core's category and tag. It answered 200 the whole time,
  because the Router matched the same short shape on the way back in — the same
  self-consistency that hid the other two — while hreflang and the switcher
  published a URL whose source counterpart lived somewhere else.
  The base now comes from the permastruct WordPress actually registered, cut at
  its first token, which carries the front, the root, `category_base`/`tag_base`
  and anything a plugin filtered in — every case the old branches enumerated by
  hand, plus the one they missed. And the Router matches FORWARDS now (localize
  each taxonomy's base, then test the arriving path against it) instead of
  reverse-mapping the path and matching source bases, so the reverse map can no
  longer touch a segment that is not a base. Term routes never stored the base,
  so nothing needs rebuilding.

- **A URL segment spelled `0` disappeared from the URL it belonged to.** `0` is a
  legal WordPress slug (`sanitize_title('0') === '0'`) and a falsy value in PHP,
  and every place that joined path segments closed with a bare `array_filter()`,
  which drops falsy values. So a post or term slugged `0` lost that segment: the
  stored route came out one segment shorter than the URL WordPress serves — the
  same failure as the three above, one character wide. The same blind spot in
  `UrlBases::save()` was worse than a wrong URL: a base an admin translated to
  `0` sanitized down to the empty string, so the row was discarded as "no
  translation" and the field silently reverted on every save. Six sites fixed,
  each now filtering on `''` explicitly. Found by an adversarial review of the
  base walk; the second half found by testing the CLASS rather than the reported
  instance.

- **A loop whose field holds a URL could never read "translated".** The engine
  refuses to send a URL or a serialized blob to a model — that refusal is the
  finished state, and post completeness has discounted such strings from its
  denominator since 0.5.0. But loops and site-global strings assembled their
  completeness by hand, without the discount, in two places (the panel's boot
  payload and its repaint), so a loop with one URL field sat one string short of
  done forever, on every surface, with nothing left for a human to do. All four
  assemblies now go through the one method that owns the discount; the moment a
  per-language URL is typed by hand it re-enters the count as ordinary work, same
  as posts. The repaint rows also carry the server's status word now, so boot and
  repaint can no longer paint the same cell two different colours — the client's
  own re-derivation of the word is gone.

- **The post list's "done / to do" filter could contradict the chips beside it.**
  The Languages column paints its chips through the completeness that discounts
  machine values; the done/todo dropdown answered from its own SQL, which did not
  — so a post whose only gap was an untranslated URL showed a green chip and
  still sat in "to do", on the same screen. The filter now asks the same module
  as the chip (a post is done when every string is approved, or is a machine
  value nobody hand-translated). One deliberate residue, stated in the code: SEO
  meta orphaned by a deactivated plugin still counts as owed in the filter — the
  chip is right and the filter is conservative there, at the price of one meta
  read per post the list query cannot afford.

- **The admin-bar chip's language links could disagree with the switcher.** The
  panel built them on the raw `home` option — unfiltered scheme and host, no
  trailing slash — while the front-end switcher builds on the filtered root, so
  an SSL-forced or domain-mapped site got chip links whose bytes never matched
  the page's own alternates. Both now stand on the same root through the same
  builder.

### Changed
- **What locking costs is asked when you click, not carried on every row.** The
  bar no longer computes the address impact of three hundred rows on every mount
  to answer a question that only matters when somebody reaches for a padlock.
- **The translation bar is a column of three bands**, and the station card lives
  inside it instead of floating: the string the arrows landed on is editable in
  place, with its source, its state and its padlock. A link shows two sections
  because it is two strings.
- **The admin language chips use the product's own colours** instead of
  WordPress's, so the same fact is not a different colour depending on which
  screen you read it from.
- **The «too short to translate» rule now counts characters, not bytes.** Values of
  two characters or fewer are still refused — that keeps «OK», «px» and «Nr» out of
  a list nobody wants them in — but the count used to be in BYTES, so the rule
  reached different verdicts about words of the same length: «Öl» is three bytes
  and was collected, «Kr» is two and was not. There was nothing to infer from
  watching it. **Consequence in both directions:** two-character values with an
  accent or a non-Latin alphabet, which used to appear, no longer do. If you have
  such values and they are real content, the field filter
  (`zero_lingua_translatable_field`) and the new padlock are the two supported ways
  to keep control of them; if you have many, say so — how many and where is the
  argument that decides whether the threshold itself should move.
- **One architecture pass, nine seams deepened; behaviour preserved except the
  fixes above.** The reviewable shape of it: authorization tiers moved from a
  REST controller's statics into one injectable `Security\Authz` (the metabox,
  the panel bootstrap and the settings routes now ask the same instance the
  routes ask); the translation write's ~200 lines of guard policy became a pure
  `TranslationWrite::decide()` the HTTP handler merely applies — same guards,
  same order, the order now pinned by tests, and the request's source text is
  hashed once instead of twice; the Upgrader's eight copy-pasted one-time sweeps
  became one migrations table whose runner claims each flag itself, with the
  fresh-install stamp list derived from the same table Activator reads (it was
  hand-maintained in three places), and the 0.4.0 rename machinery moved whole
  into `Core\LegacyRename`; four parallel per-SEO-plugin capability tables
  collapsed into one descriptor registry (`Seo\SeoPlugin`) — adding a plugin is
  one instance now; every localized URL the product emits is built by
  `Routing\LocalizedUrl` (the permalink front lives inside the builder, so the
  family of dropped-front bugs above becomes unbuildable), and `Router::detect()`
  split into a pure `resolve()` returning a `RouteResolution` value and one
  effectful `apply()` — the offline-language privacy rule, previously pinned by
  a test that grepped the method's source, is now a behavioural test that
  mutation kills; the "does this language serve bare?" predicate, written three
  slightly different ways across the SEO layer (one of them missing a clause),
  is `Registry::servesBare()`; and the panel's three hand-mirrored copies of
  server rules read server-computed flags instead. Two dead store methods and a
  dead availability shim were deleted outright; the preload re-entry guard the
  term-routes store documented was backported to its post twin.

### Testing
- The fourteen invariant check-scripts share one assertion library
  (`tests/lib/assert.php`) that owns the counters AND the exit code — a script
  can no longer report failures and exit 0, which one had already done once, nor
  lose its expected/got detail, which another had. Machinery only: every label
  and comparison survived byte-for-byte, and `upgrade-check` got its diff output
  back. New unit surfaces: the write policy (26 tests, no WordPress), route
  resolution (9, including the privacy discriminator), the list filter's
  reconciled semantics (5), and the preload re-entry pins on both route stores.
  One test was deleted with its reason recorded: the mirror test that shelled
  out to Node to keep the panel's machine-value copy honest — there is only one
  implementation now, so the drift it policed cannot exist.

## [0.5.0] — 2026-08-14

> **Upgrade note — one thing to undo on your side.** `home_url()` now answers the
> CURRENT language's front door, prefix and trailing slash included
> (`https://site/de/`), on installs serving the source language under its own
> prefix. That is the fix; but a site that shimmed around the old answer must
> remove the shim in the same deploy. A `trailingslashit()` filter now yields
> `/de//`, and a home_url filter that appended the prefix by hand now appends it
> twice. Purge page and object caches afterwards: every internal link on the site
> changes shape.
>
> The schema moves 6 → 7 (`zl_strings.producers`). It is additive — `dbDelta`
> adds the column in place, nothing is dropped or rewritten, and the collectors
> are not re-run on an install that already had provenance.


### Added
- **An editor can take a language live, and the switch is where the fact is
  stated.** Reported by a beta tester as "can't publish the EN language — possibly
  a bug, possibly I'm missing the control". It was the control.
  Visibility is one per-language switch, and it lived in the languages popover
  behind a pencil, sharing a card with the URL-prefix editor and "remove language".
  Those two rewrite every URL on the site or drop a language's routes; publishing a
  language is neither, but it inherited their `manage_options` wall. So an editor
  could read "not live" on the panel rail, on the post metabox and on the
  front-end bar — three surfaces stating the one fact that made every count beside
  it pointless — and had no control anywhere in the product that could change it.
  `POST /languages/live` is now editor-tier, gated by `canApproveOwnerless()` — the
  same predicate that decides whether a site-global string may be approved, because
  taking a language public is the same decision at a larger scale. It is the only
  route in `SettingsRoutes` that is not `manage_options`; the prefix editor and the
  remove button keep theirs.
  And the switch left the popover. It is on the language row itself, stated in BOTH
  directions: "not live" used to be signalled by the ABSENCE of a badge, which is
  the least discoverable signal there is — nothing to read, nothing to hover,
  nothing to click.

- **The translation bar's "not live" is a door.** The deck's most consequential
  fact was its only unactionable one. It is now a control, in the safe direction
  only: `go live` is additive and undone from the rail in one click, while
  `take offline` hides a whole language from the internet and has no business being
  one click inside a readout. It asks with a confirm first.
  The deck also gained a second refusal on the pattern the AI one established:
  `12 to approve · needs an editor`, for the translator who can see the pile and
  has no seat for it.

- **Nothing on the translation bar is behind anything.** The ⋯ drawer is gone. It
  had carried, in turn, the panel door, the marks key, publish, the outbound-links
  count and the AI — and every one of them turned out to belong somewhere with a
  name: a seat at the anchor end, the deck's `?`, a permanent seat of its own, the
  deck's own line. What was left was a floating card, a toggle, an entry in the
  page-wide click guard and a row builder, all to carry one thing that is not even
  an action — "AI exists but your licence or your key does not".
  And it carried it badly: the row appeared whenever AI was not the bar's
  suggestion, which is not the same as AI being refused. On a document with
  nothing left to translate, or before the server had answered at all, ⋯ offered
  "Translate with AI" with no reason on it and the click answered "nothing left to
  translate here" — a button that may do nothing, which is the one thing this bar
  forbids itself.
  The refusal moved to the DECK, where the facts you cannot act on already live
  (`live`, `not live`, `not translating`): the line now reads
  `es_ES · 5 untranslated · AI locked · this document · live`, with the reason
  beside the very number it explains and only while that number is non-zero — an
  unactivated licence is not news on a document that owes nothing.

- **Save comes home, and Etch's Save is annulled instead of hidden.** The
  builder's Save was a button of ours injected into Etch's own toolbar, and
  Etch's Save was hidden with `display:none` — so we were editing somebody else's
  UI, and the builder's most familiar control was simply missing with nothing
  saying why. Both are over: the Save PAIR («Save draft» + «Save & publish») now
  sits in our bar on both surfaces, and Etch's Save stays exactly where it is,
  visibly off, answering a click with a sentence that says where the real Save
  is. It is annulled in three independent ways because `onSave` is notify-only —
  Etch offers no cancelable hook, so a save fired mid-session would write the
  translations into the source document: the look (re-asserted every 500ms,
  because Svelte rewrites that button's class wholesale), a capture-phase swallow
  matched on the event's ancestry so an Etch re-render cannot shake it off, and
  the sentence. The selector is scoped to the toolbar's own wrapper — Etch puts
  the same class on two dialog Saves — and falls back to the bare class, which is
  the safe direction.
  With Save in our bar the builder also gains the CHOICE it never had: it had one
  neutral button and the server silently wrote at the highest review state the
  caller was entitled to, so for anyone who could publish every canvas save went
  live, with the consequence stated in a tooltip. «Save draft» now really stages.
- **The source is a place the builder bar can stand.** Picking «· source» used to
  end the session AND take the bar with it, so the one control that could get you
  into another language vanished at the moment you said «not this one». The
  session still ends — the canvas is Etch's document again, the marks are gone
  and Etch's Save is handed back and works — but the bar stays, inert, with the
  deck saying «not translating» so nothing on screen implies a guard that is
  deliberately not there. × is the only way out, and it no longer re-opens the
  panel on the way.
- **One translation bar, standing in two places.** The bar in the Etch canvas and
  the bar on the served page were two implementations of one object and had
  drifted in 83 measured ways. There is one now, plus a per-surface adapter, and
  the differences that survive are the ones that were decided: what a station is
  and how you land on it, and — the one that must never be flattened — the
  SUBJECT each bar counts. The canvas counts the document, from
  the server; the page counts what the page shows, which carries header, nav and
  title strings no document owns. The deck says which.
  Consequences of the merge, all of them things half the product already had: the
  page gains the visible door to the list, the builder gains the two-step
  publish confirmation, both hide the action buttons while there are unsaved
  edits, both warn once before any door drops that work, and the position
  indicator counts the ring the arrows actually walk — a document with two blocks
  and two SEO strings no longer reads `1/2` while going round four.

- **The strings a page owes but does not show are now part of it everywhere.** The
  SEO title and the meta description render into `<head>`: no walker can wrap
  them, no caret can land on them, no mark can be painted on them — and yet they
  are the document's, counted by the metabox and the panel. The served page's bar
  was not counting them at all; the builder's counted them from the server and
  walked blocks, so it named a pile its own arrows could never empty. They are
  stations on the stepper now, at the tail of the ring, and "go to that string"
  for them is the row that IS it: the translation manager, filtered to `meta`,
  open on that row. A `meta N` button beside the arrows goes straight there.
- **The translation manager says which rows those are.** Each carries a badge —
  `SEO title` / `meta description` — and they sort to the top of the list under a
  rule, because they are what a person opens the list FOR after editing SEO and
  the ones nobody scrolling a document ever reaches. A badge reads
  `· not in use` when another plugin owns the page's SEO and the text is stored
  in Zerø Lingua's own field, which is the state that used to send people looking
  for a bug: translate it, and the page does not change.
- **A `meta` filter** in the translation manager, next to `needs review`,
  `untranslated` and `long ¶` — present only on documents that have such rows.
- **The builder's bar has the doors the served page always had.** It had none:
  `×` was the only way out, and with it went "open panel", the translation
  manager, the marks legend and the AI refusals — all of which existed on the
  served page only. They arrived first inside a ⋯ drawer and then, one by one,
  earned seats with names; the drawer itself is gone (below).

- **WordPress' own `switch_to_locale()` now moves the engine with it.** A plugin
  that already does i18n properly — WooCommerce switches to the customer's locale
  before composing an order email — gets translated content with no Zerø Lingua
  code involved, and `restore_previous_locale()` puts everything back. A locale
  the site does not publish is ignored rather than guessed at, and an ambiguous
  one (a bare `pt` on a site running both `pt_PT` and `pt_BR`) is refused rather
  than resolved by coin toss.
- **Code strings can now retire.** `zero_lingua_text()` discovers strings at
  render time, and deleting the call has no opposite event — so the index records
  when each string was last printed (day resolution: a page whose strings are all
  known and already seen today writes nothing) and a daily sweep retires the ones
  unprinted for three months. What may actually be deleted is decided in SQL and
  can never include a string carrying a **translation**, nor one some **post's
  content also hashes to** — one row per text, shared by every producer. A
  retired string re-registers the next time it is printed.
- **`zero_lingua_switch_language()` / `zero_lingua_restore_language()` — render
  in a language the request did not ask for.** For a transactional email in the
  recipient's language, a feed, a PDF. Everything the engine owns follows the
  switch: the current language, `get_locale()`, block and title rendering, menus,
  term names, site identity, dynamic fields, `zero_lingua_text()` and the links
  generated in between — including inside `wp-admin` and `admin-ajax.php`, which
  translate nothing on their own and are exactly where transactional mail is sent
  from. Switches nest and unwind innermost first; an unbalanced restore is a
  no-op; an unknown or disabled language is refused; and `WP_DEBUG` logs a switch
  that reaches the end of the request without being restored. WordPress' own
  `__()` follows only where the matching WordPress language pack is installed —
  core refuses to switch to a locale it has no translations for, which is
  documented rather than worked around — but `__()` never answers in a THIRD
  language: where WordPress cannot be moved to the language asked for while it is
  parked on another one, it is moved to the source language instead, where it
  falls back to the untranslated originals. Block content follows the switch too:
  the per-block swap normally arms at `wp`, which never fires on the surfaces a
  switch is for, so the switch arms it — without that an email's subject and links
  came out translated and its body did not. Internally this named the predicate the
  render layer had hand-copied into twelve guards (`is_admin() || isDefault()`)
  as `Context::translating()` / `Context::localizingLinks()`; the refactor is
  asserted equivalent on every request shape when no switch is in force.
- **`zero_lingua_text()` — translate a string that lives in PHP.** The niche
  WPML fills with `icl_t()`: a string typed into a theme template, a snippet or a
  small companion plugin has no save hook behind it, so nothing ever discovered
  it. This registers it the first time the page renders and serves the approved
  translation from then on — no separate registration call, because the
  content-hash model makes the text itself the key. It falls back to the source
  string in every other case (default language, not translated yet, still in
  review — a draft never serves), and values that are not language at all (a URL,
  a number, `item.name`) come back untouched and are never registered. Strings
  register as **site-global**, so approving one takes the editor tier. The write
  is bounded by design: registered hashes live in one non-autoloaded option read
  once per request, new ones are flushed together on `shutdown`, and a ceiling of
  500 registered strings keeps `zero_lingua_text( $a_variable )` from growing the
  translation memory without limit.
- **A public PHP function API for "which language is this request?"** Three
  functions for snippet authors — `zero_lingua_current_language()` (the
  equivalent of WPML's `icl_get_current_language()`),
  `zero_lingua_is_default_language()` and `zero_lingua_languages()` — so
  hand-written schema markup, `og:locale` tags and conditional template code can
  name the language of the page being served. They agree with `get_locale()` by
  construction (one request context, one code, one locale), never return `''` or
  `null` — asked before the URL is parsed, or on a surface that parses no URL
  (`wp-admin`, `admin-ajax.php`, WP-CLI, cron), they answer the site's default
  language — and `zero_lingua_languages()` returns a small documented projection
  (`code`, `name`, `locale`, `default`) of the languages the site actually
  **serves**, never the internal language row. Deliberately absent while WPML is
  active: the engine is dormant there and WPML owns the request, so answering
  would mean answering wrong — guard calls with `function_exists()`, which then
  means exactly "Zerø Lingua is the language authority here". Full contract,
  entry-point table and a copy-pasteable snippet in `docs/HOOKS.md`.
- **SEOPress is recognised alongside Yoast, Rank Math and Slim SEO.** Its SEO
  title and meta description are collected into the translation memory like any
  other string — they appear in the panel's string list, count toward
  completeness, and can be approved and AI-translated — and its rendered output
  is translated on the way out, social tags (OG + Twitter card) included. The
  post metabox now names SEOPress as the owner of those fields instead of
  offering its own as if they were live. This also fixes a real bug on SEOPress
  sites: because SEOPress was unrecognised, Zerø Lingua fell through to emitting
  its **own** `<meta name="description">` and `og:*` tags, duplicating the ones
  SEOPress already published. Sitemaps are untouched — ours stays at
  `/zero-lingua-sitemap.xml` and coexists with SEOPress's.
- **Choose what `hreflang="x-default"` points at.** One site-wide setting in the
  source-language popover, next to the URL-prefix switch: the default language
  (unchanged, and the default — existing sites need no migration), any enabled
  language, or `none` to emit no x-default link at all. Per URL it degrades
  honestly: if the chosen language is not available for that item (an offline
  language, whose URLs 302) that one output falls back to the default language,
  so x-default never points at a URL that redirects. Applies to both the
  singular and the term-archive hreflang clusters, prefixed-default mode
  included.
- **Prefix the source language's URLs (WPML "directory for default language"
  parity).** A switch in the source-language popover serves the default language
  under its prefix (`/en/about/`) exactly like every target language: bare URLs
  301 to their prefixed twin (one hop, trailing slash preserved), `/` goes to
  `/en/`, wrong-case prefixes canonicalize, and every generated URL —
  permalinks, canonical, hreflang + x-default, sitemap `<loc>`, the switcher,
  the offline-language redirect — moves with it. The REST API, `robots.txt`,
  sitemaps and other dotted technical paths stay bare, and POST bodies are
  never dropped through a redirect. Off by default; flipping it changes no
  stored data (routes are prefix-free), so it is instantly reversible. Sites
  migrating from WPML with "language in directory for the default language" can
  now keep every URL byte-identical.
- **Gutenberg: a core/button's external URL is translatable — parity with
  Etch.** `etch/element` hrefs have long been per-language overridable strings;
  a `core/button`'s href now rides the exact same rail (`url => true` target in
  GutenbergFormat): opted past the machine-value filter on collect, guarded by
  the scheme allowlist and the attribute-context check on swap, editable from
  the canvas link card like any Etch link URL. Internal links keep localizing
  automatically everywhere — this is only for external URLs that should point
  somewhere different per language.
- **MCP: connect an AI agent (Pro).** A new licensed REST namespace
  (`zero-lingua/v1/mcp/*`) plus a thin stdio client (`deploy/mcp/`,
  `@zerolingua/mcp`) let Claude Code, Claude Desktop or any MCP host drive the
  translation workflow over WordPress Application Passwords: read a site's
  languages and pending work (`site_status`, the new `pending_overview`
  aggregation), list items and their strings, save agent-produced translations,
  approve, and batch-translate with the site's own AI engine. Every route
  requires an active license ON TOP of the exact authorization its panel twin
  runs (the handlers and capability callbacks ARE the panel's — they cannot
  drift), so the free manual tooling is untouched and agent writes land as
  drafts behind the review gate. MCP saves deliberately omit the page-context
  path: every entry rides the per-hash gate. Setup guide:
  docs/CONNECT-AN-AGENT.md.
- **MCP client speaks the 2026-07-28 protocol revision.** `@zerolingua/mcp`
  0.2.0 moves to SDK v2 and the spec's new stateless core (no sessions, no
  `initialize` handshake — each request carries its own version), while still
  serving hosts that open the old way: one tool map, both eras, decided by the
  opening exchange. The migration was small because the client is stdio and
  uses only tools — the revision's HTTP-shaped changes don't apply and none of
  the deprecated features (Roots, Sampling, Logging) were in use. Verified on
  the wire in both eras against a live site, including a real tools/call.
- **Panel: Settings → agents — connect an AI agent from inside the product.**
  The tab leads with the four **connection values every MCP host asks for** —
  host-neutral by construction — and three of them arrive pre-filled with what
  no external doc can know: this site's URL, this user's login, and the server
  command. The fourth, the application password, is **minted in place by one
  button** — no trip to wp-admin and back — through WordPress's own route, so
  core keeps owning who may hold a credential; the plaintext is shown once (WP
  stores only a hash), lives in the panel's memory for that render and is never
  persisted or sent to our server, and the profile screen stays linked as the
  place to revoke it. Because the password is there, the Claude Code one-liner
  below — a labelled *shortcut*, not the way in — becomes copy-and-run rather
  than copy-and-edit: its button reads **create & copy** when no password is in
  hand, mints one and puts the finished command on the clipboard in a single
  click, then goes back to plain *copy* (a second click never mints a second
  credential). The command is never remembered between page loads, because
  remembering it would mean keeping a recoverable copy of a credential —
  exactly what application passwords exist to avoid. And because minting never
  revokes — every password WordPress has issued stays a working key — the tab
  keeps a standing tally of the earlier ones it created, with a one-click
  **revoke** that spares the current session's and says so — the button counts
  what it will delete ("revoke the 2 older ones" / "revoke all 2") rather than
  a vague "revoke them" that then keeps one. A convenient mint that quietly
  grew a pile of invisible live keys would be the wrong kind of convenient. Pro-gated with the same veil as Engine (the
  shared `proLock` helper — one markup, two features), and the License tab
  signposts it, since nobody re-visits License after activating. Switching tabs
  from a cross-link now also titles the drawer with the destination tab's name,
  not the link's own text, and the tab row wraps — eight tabs no longer push
  the last one out of reach.

- **SEOPress's global per-post-type title and description templates are collected
  and translated.** Only the per-POST metas were, and a site that sets its templates
  once in Titles & Metas — which is what you do for a CPT with hundreds of entries —
  had every translated page rendering the source-language template. There was no
  failure to notice: SEOPress expands its `%%variables%%` before the front-end
  filters run, so what reached them was a rendered string the memory had never
  hashed, and a miss serves the source. A template is collected as a string OF the
  pages that render it rather than as a site-global one — deliberately, because
  `is_global` is an authorization latch that only ever rises — so it inherits
  membership, completeness, the panel's labelled SEO row, `/approve` and AI
  batching without a new surface being invented for it.

### Fixed
- **A canonical URL on an archive page pointed at a redirect.** `/de/mietpark/`
  declared `https://host/mietpark/` as its canonical form, and that URL answers 301
  straight back to `/de/mietpark/` — a page telling search engines its real address
  is somewhere that immediately sends them away. Singular pages were always right,
  which is why the site looked half-fixed and nobody reported it: an SEO plugin
  builds a singular canonical from `get_permalink()`, which we localize, and
  everything else from the REQUEST — which the router has by then rewritten to the
  source path so WordPress can resolve the page. Only the path we broke is put back,
  and only when it is provably the one we broke, so a localized permalink, a
  hand-typed canonical and every query string are left exactly as the SEO plugin
  meant them.

- **`home_url()` never carried the language, so every URL a third party built from
  it left the language space.** The first beta on a real migration measured it:
  46 of 47 internal links on a German page had no `/de/`, each one reaching its
  page through a 301, and the SEO plugin's canonical for the home pointed at the
  unprefixed site — a canonical aimed at a redirect. The plugin owned the
  *permalink* filters and nothing else, which covers everything WordPress builds
  and nothing a builder token or an SEO plugin builds. `Routing/HomeUrl` now
  answers "where is home" twice: outward, carrying the language (with a trailing
  slash, matching what WPML gave these templates, since the sites migrating here
  were written against it); and inward — `root()`, `identity()`, `path()` — for the
  handful of places inside this plugin that must reason ABOUT the language layer
  instead of writing links into it. Two of those are load-bearing: the licence
  fingerprint, which would otherwise have varied by request language and
  invalidated a paying customer's activation the first time they opened the builder
  in a target language; and the Router's install-subdirectory read, which is the
  redirect loop — the same tester hit `ERR_TOO_MANY_REDIRECTS` trying to shim this
  himself, and was right about why.
  A path-carrying `home_url('/x/')` is deliberately NOT localized: core consumes it
  before our permalink filters run, so `get_permalink()` would arrive pre-prefixed,
  the re-entry guard would pass it through, and translated slugs would silently
  stop being applied.

- **Placeholder tokens reached the page.** Translated output rendered a literal
  `⟦0⟧` where a dynamic expression belonged — reported as links reading
  `⟦0⟧mietpark/`. Every guard upstream had been satisfied: the translation was
  correct and placeholder parity held, because parity cannot tell a token this
  plugin created from the same two code points someone typed. `Hasher::reinject()`
  returned early for a unit with no placeholders, which is precisely the case where
  a token can only be literal text, so the one stage able to refuse it was the one
  stage with no reason to look. It refuses now, and so does the sibling that was
  silently deleting an invented index — a translation inventing `⟦7⟧` used to serve
  a sentence with a hole in it and count as complete.

- **A link built from a dynamic base was translated as prose, so a model rewrote
  URL paths.** `{site.home_url}mietpark/` answered none of the machine-value tests,
  which all read the opening characters, so it was collected as ordinary text and
  `mietpark` came back as `road-construction-equipment-rental` — a slug nothing
  serves. An expression-led destination is now a destination everywhere it matters:
  never collected from body text or a custom field, never handed to a model, never
  saveable as words — and still editable as a per-language URL on the link field,
  which is the whole reason that opt-in exists. The rule is narrow on purpose
  (leading expression, no whitespace after it, a slash in what follows), because
  the cost of a false positive is a sentence that can never be translated; a bare
  relative path is deliberately not covered, since `km/h` reads the same to any
  rule cheap enough to run here.

- **`robots.txt` advertised a sitemap that answered 404.** `rewrite_rules` is an
  option WordPress persists once and rebuilds only while it is empty, so a rules
  set baked on a request where our rule was never registered stays wrong forever —
  and this plugin has two ways to bake exactly that: the legacy-rename upgrade
  deletes the option from outside the dormancy gate, so on a WPML-active install
  the rules regenerate on a request that never registered anything; and a build
  delivered by the updater never calls the activation hook the flush hangs off.
  The dev site turned out to be in that state already. The URL is now matched by
  PATH as well as by query var, which cannot be frozen and needs no write to a
  global WordPress setting on someone else's site; it renders ahead of
  `redirect_canonical` so the advertised URL serves in one hop, and it asserts its
  own 200, because arriving on a request core has already resolved as a 404 would
  have served valid XML that every crawler is told does not exist.

- **An unpublished language sent every one of its URLs to another language's home
  page**, which is what a crawler classifies as a soft 404, for the whole language
  at once. It now lands on the same path in the source language. The subtlety is
  what it does NOT do: it echoes back the path the visitor typed and never the
  routing layer's resolution, so a real translated slug and a random string get
  identical answers. Measured, because the first attempt got this backwards and
  looked right — passing the resolution through sent a real German slug to the home
  while nonsense went to its own path, and the home reply had become the tell.
  A language that is not live is not public anywhere, and that includes its slugs.

- **An AI translation that dropped a `%%variable%%` was written and approved.**
  Only placeholder parity was checked, so the serve-time guard then refused the row
  forever: the page read in the source language while the panel said 100%, with the
  page itself as the only witness. Rare while only per-post SEO templates existed;
  the common case the moment global templates are collected, because those are
  nearly all variables.

- **"Approved 12 — this page now serves them" was a lie whenever the language was
  offline**, and it is the whole of a beta report that read "I briefly got a page
  to live — it reverted to 'not live' after ~5 seconds, which looks like an
  optimistic UI update over a silently failing save." Nothing reverted and nothing
  failed. The success message holds the deck's seat for the 8 seconds of
  `barHold()`; when the hold lapses the deck repaints with `not live`. Two
  sentences, each true in isolation, in one seat, seconds apart, contradicting each
  other. Both surfaces now name the one thing still standing between the work and a
  reader, from one function rather than two copies of the happy half.
  The publish confirm was wrong in the same way and one step earlier: "This
  publishes the translations to visitors — click again to confirm" promises a
  consequence that does not happen while the language is offline. Said before the
  click now, so the confirm is informed. The button's LABEL is unchanged — a
  control that renames itself when its consequence changes is two controls wearing
  one seat.

- **`setLanguageLive` refuses out loud instead of answering 200 to a no-op.** Every
  refusal — the source language, an unknown code, a disabled language — was a
  silent early return that still returned a fresh snapshot. The caller flipped its
  badge, the snapshot flipped it back, and no word explained the gap, which is
  indistinguishable from a save that failed. `removeLanguage` already had the right
  shape; this did not. The disabled case was a genuine dead end rather than a
  refusal: `isLive()` is `enabled AND live` while `setLive()` writes only the
  `live` half, so sending a disabled language live stored a flag `isLive()` went on
  ignoring — a true 200 whose snapshot read "not live" forever.

- **"offline" in the post metabox is a door for anyone who can open it.** It was
  dead text on the one surface most likely to be looked at while wondering why a
  finished translation is not showing. Linked to the panel for the editor tier, and
  left as the plain word — with the reason on it — for everyone else, because a
  link into a room you cannot enter is worse than a readout.

- **A page you translated and walked away from could be saved with the
  translations in it, hours later, by a save you made somewhere else.** The
  builder paints translated text into Etch's real blocks, and that is safe only
  for as long as the session lasts: the shortcuts are off, Etch's Save is
  annulled, `saveAsync` is shadowed. When Etch changed document under a session
  the session ended, correctly — and left the Spanish in the blocks, because
  restoring seemed impossible once the page was no longer on screen. It was not
  merely left on screen: Etch keeps every document you have opened in
  `updatedPosts`, `saveBuilder()` writes the WHOLE list, so the next perfectly
  ordinary Save — from the document you had moved on to, with every right to make
  it — persisted the translations over that page's source. No warning at any
  point, and the session had been over for hours. The blocks are now restored on
  the way out even when the document has been swapped away: `setText` resolves
  through Etch's global block registry, not through the active document, so the
  session's own ids still reach its own blocks — the very objects the save would
  serialise. The one thing that is NOT done on an abandoned document is the
  re-pairing of ids, which asks the live document what it contains and would
  therefore write one page's source strings into another.
- **The same loss through the ordinary exit: a block the restore could not
  find.** Exiting puts every block back by the ids the session mapped, and Etch
  re-issues an id whenever it re-parses a block — so those ids are re-paired
  first. The re-pairing only ran while the text-block COUNT still matched, which
  is a proxy for «nothing structural moved» and fails in both directions: add or
  delete one block during a session and it switched itself off for the rest of
  it. Exit then addressed a block Etch had replaced, and that write did not even
  fail — Etch's block registry is global and never pruned, so the old id still
  resolved, to an object no longer in the document. The source landed on a ghost,
  the live block kept the translation, and Etch's Save persisted it; there was
  not even an error to swallow. Ids are now kept where they are still live and
  re-found by CONTENT where they died, with position deciding only an unambiguous
  remainder. That also retires a quieter corruption the count test allowed:
  MOVING a block left the counts equal, and the old code re-pointed entry 3 at
  whatever had become the third block, restoring one block's source onto another.
- **The Zerø Lingua box in the post editor stopped lying after every save.** The
  block editor never re-renders a metabox: its save POSTs to the metabox loader,
  that answers a redirect, and the response is discarded — measured, the box
  survived a save byte-identical while the string set behind it had already
  changed. So it kept showing pre-save counts until a full page reload, which is
  the one moment those numbers matter. It refreshes itself now, in place, without
  touching the SEO fields beside it (whatever you had typed there and not yet
  saved stays). The classic editor never had the problem — its save rebuilds the
  page — and loads none of it.
- **SEO overrides could be written onto a post nobody was editing.** `save_post`
  fires once per `wp_insert_post()` in a request, not once per form, so any
  plugin that creates a related post mid-save (custom fields, product variations,
  duplicate-on-save) handed the handler a different post while the submitted
  fields were still in `$_POST` — and the edited post's SEO title landed on that
  other post, along with phantom strings in its counters. The handler now writes
  only to the post its own form was rendered for, and treats a field that was not
  submitted as "not submitted" rather than as "empty me".
- **SEO meta left behind by a deactivated plugin no longer counts as work you
  owe.** Deactivating Yoast does not delete its post meta, and every reader —
  the filters we hook, the templates we answer, the fields the editor box calls
  live — is decided by which SEO plugin is *active*. The leftovers were still
  collected and still counted, so a language could only reach «done» by
  translating and approving text no page renders, and an AI batch would spend
  tokens on it. They leave the denominator now, by the same rule machine values
  do: what cannot be served has no unfinished state. They are not deleted and not
  hidden — reactivate the plugin and they count again — and a leftover holding
  the *same* text as the live field is the live string, so it still counts.
- **The translation bar no longer paints over the WordPress toolbar.** On the
  front end the bar already hung *below* the toolbar, but it sat above it in
  z-order — and every hover menu the toolbar opens paints inside the toolbar's
  own stacking context, so the Zerø Lingua chip's language list opened
  *underneath* the bar that had just been used to reach it. Host chrome wins
  now. Only where WordPress prints a toolbar: the bar docked in the Etch
  builder is untouched.
- **SEO titles built from the SEO plugin's own `%%variables%%` are translated
  now, instead of silently serving in the source language.** If a per-post SEO
  title was written as a template — `%%sitename%% %%sep%% Contacto` — the stored
  template was what got collected for translation, but Rank Math and SEOPress
  expand their variables *before* handing the finished string to the filter Zerø
  Lingua translates on. The two never matched, so the translation existed and was
  never found: the page rendered fully translated under a source-language title,
  with nothing anywhere reporting a problem. The template is now translated where
  it is stored, and the SEO plugin expands **your translation** — so `%%sitename%%`
  and `%%sep%%` still resolve in their own context. **Rank Math and SEOPress
  only.** Slim SEO never had the bug (it already translates the template and
  renders afterwards) and is untouched. **Yoast is not covered**: it renders
  titles from its own indexables tables rather than from post meta, so this layer
  cannot reach it — a Yoast title built from variables still serves in the source
  language, and closing that needs separate work. Nothing is translated in
  wp-admin, over REST or during a save, so an editor can never save a translation
  over their source text.
- **Panel: buttons keep their own width on sites running ACSS.** The panel
  shields itself from host CSS with one unlayered `revert-layer` rule (the only
  thing that outranks a theme's unlayered styles), but its property list was
  missing the inline axis. ACSS matches buttons by *substring* —
  `[class*="btn--"]` catches every `.zl-btn--*` of ours — and sets a
  `min-width` of 8.75rem, so on any ACSS site every panel button silently
  rendered 140px wide: a settings button that should measure 51px measured 140.
  The shield now reverts `inline-size`/`min-inline-size` too, and a size assert
  in the e2e suite fails if it ever regresses.
- **Canvas: the link/alt card flips above when there is no room below.** Near
  the bottom of the viewport the card used to be clamped upward and slid over
  the very word it was about; now it opens below when it fits and above the
  anchor otherwise (real card size measured, never guessed). Same fix for the
  bar label's language menu when the bar is dragged to the bottom edge. When a
  text segment inside a link is clicked, the card now hugs the clicked text
  itself rather than the link's padded box — a core button's invisible padding
  used to float it visibly adrift of the word.
- **License: the status cache is bound to the site it was validated for.** The
  cached "active" lives in a transient, transients live in `wp_options`, and
  `wp_options` is what a clone copies — so a fresh staging/migrated copy could
  inherit up to 12h of unlocked AI before the activation-binding check ran.
  A cloned cache row now misses and revalidates immediately.
- **License: a dead seat id no longer blocks re-activation.** The recommended
  move flow (deactivate on the old site → clone/migrate → activate on the new
  one) left a stale activation id whose release 404'd and aborted the whole
  activation. An already-gone seat now counts as released.

### Changed
- **The post editor's Zerø Lingua box became a place you can leave from.** It
  told you translations happen in the panel and gave you no way there. Every
  language is now a link that lands you in the translation bar for that language
  on that page, plus a door to the panel — opened in a new tab, because with
  unsaved changes a same-tab link out of the block editor trips WordPress' own
  «Leave site?» guard, and you are not leaving your post, you are opening its
  translation beside it. A post with no real URL yet (a brand-new draft) says so
  instead of offering a link to nowhere.
- **One vocabulary for what a language owes, everywhere it is counted.** The box
  said «pending review (25/25)» while the admin-bar chip said «25 pending» about
  the same post, and the post-list column said a third thing. All three count the
  post's own strings, so all three now name the same two piles — «1 untranslated,
  2 to approve» — through one formatter, and say so beside their numbers, because
  the translation bar counts the template as well and its numbers are honestly
  larger. Each row also states whether that language is actually being served: a
  language can be finished and offline, and the counts alone could never say it.
- **SEO fields you cannot use step aside.** When Yoast, Rank Math, Slim SEO or
  SEOPress owns the output, our own title/description are never read — so they
  now collapse behind a line naming who is in charge, rather than sitting there
  looking like controls. They are not removed and never cleared: all four can be
  switched off per post type, and on such a post type these fields are the only
  SEO the page has.
- **Opening the panel inside Etch retires the canvas session, instead of
  floating over it.** The translating bar used to stay up — still owning the
  canvas, ⌘S and Etch's hidden Save — while the general panel opened on top of
  it, two live surfaces over one document. The panel door now ends the session,
  the same retirement the front-end bar has always performed from its own «Open
  panel» row; it ends the *session* and not just the bar, because the bar is
  that session's only exit and hiding it alone would strand a translated canvas
  with no way back. **Unsaved canvas edits are work**, so both doors out now
  warn once before discarding them — the first click is spent on a message in
  the bar's own deck line, the second goes through. That two-step already
  guarded the front-end bar's ×; the builder's × discarded silently, and it no
  longer does.
- **Canvas: only PENDING segments wear a mark — and the mark is a wash.** The
  front-end translation canvas used to underline every editable segment the
  same way, so approved and pending were indistinguishable and the whole page
  read as "missing". Now approved text sits exactly as it will be served
  (hover still reveals it is editable) and pending segments carry a clay
  highlight wash — a surface rather than a line, so it holds its own contrast
  over rich designs; its breathing room is box-shadow (zero reflow) and the
  rounding clones across line wraps. Pending image ALTs keep the dashed ring
  (a wash hides behind an opaque image); approved images go quiet like
  approved text. Saving or approving repaints live — the wash comes off the
  moment the server confirms.
- **WP admin page: one launcher, with or without Etch.** The page's steady
  state is now a branded hero with a single **open Zerø Lingua** button — the
  `?zero-lingua` standalone door, which works on every site — instead of a
  signpost whose advice branched on Etch ("click the button in the builder"
  vs. a link). With Etch active the builder button is mentioned as the
  secondary route. The "no WPML detected" empty card is gone: the migration
  card only renders while WPML is active or leftover duplicates remain.
- **License: moving a seat is announced, not silent.** Activating a key whose
  seat sits on another site (cloned database) now reports "its seat moved here
  from `<url>`" — from the old site's point of view AI just went dark, so say
  so. The License tab also states the rule: one seat per license, AI unlocks
  where the key was last activated.

## [0.4.0] — 2026-07-31

The plugin is now simply **Zerø Lingua** — builder-agnostic, with Etch supported
first-class — and every internal identifier that carried the old Etch-referencing
`zs_lxe` acronym has been renamed. Your DATA migrates automatically and
losslessly on the first load after updating (tables, options, post/term/user
meta, license — the stored license key and AI keys are re-encrypted under the
new derivation). Everything else is a **clean break**, listed below.

### ⚠️ Breaking — read before updating

- **No downgrade.** Once 0.4.0 has migrated a site, reinstalling 0.3.0 boots an
  empty plugin (the migrated data is intact but invisible to old code), and
  anything written during the rollback is not re-migrated later.
- **wp-config constants renamed `ZS_LXE_*` → `ZERO_LINGUA_*`.** Old names go
  silently inert — update your `wp-config.php` if you set any of:
  `..._SURECART_TOKEN`, `..._UPDATE_MANIFEST`, `..._UPDATE_PUBKEY`,
  `..._LICENSE_SERVER`, `..._UNLOCK_AI`, `..._ES_MODE`, `..._OPENAI_BASE_URL`,
  `..._CLAUDE_API_KEY` / `..._OPENAI_API_KEY` / `..._GEMINI_API_KEY` /
  `..._DEEPL_API_KEY`. The one exception, honored forever: the legacy
  `ZS_LXE_KEEP_DATA_ON_UNINSTALL` still protects your data on uninstall.
- **Hooks renamed, no aliases.** Listeners on old names stop firing:
  `zs_lxe_translation_purge`, `zs_lxe_languages_changed`, `zs_lxe_routes_changed`,
  `zs_lxe_term_routes_changed`, `zs_lxe_wpml_detected` →
  `zero_lingua_<same>`; filters `zs_lxe_flag_url`, `zs_lxe_rate_window`,
  `zs_lxe_rate_ceiling`, `zs_lxe_batch_hash_cap`, `zs_lxe_sitemap_ttl`,
  `zs_lxe_load_builder_fonts` → `zero_lingua_<same>`. `docs/HOOKS.md` is the
  full contract.
- **Frontend switcher CSS classes renamed.** Theme CSS targeting
  `zs-lxe-switcher`, `zs-lxe-switcher__item` or `zs-lxe-flag` must move to
  `zl-switcher`, `zl-switcher__item`, `zl-flag`.
- **Sitemap URL moved** to `/zero-lingua-sitemap.xml` (no redirect from the old
  `/zs-lingua-sitemap.xml`) — resubmit in Search Console if you had it registered.
- **Asset handles renamed** (`zs-lxe-frontend` → `zl-frontend`, etc.): revisit
  `wp_dequeue_style` calls and asset-optimizer exclude lists keyed on handles.
- **Export URL action renamed** (`admin-post.php?action=zl_export`): re-create
  any bookmarked/scripted export URLs.
- **`Requires Plugins: etch` removed.** The plugin activates without Etch: core
  blocks are translated (`GutenbergFormat`) and the panel mounts floating.
  Nothing changes on sites where Etch stays active.

### Changed

- All storage renamed `zs_lxe_*` → `zl_*` (5 tables, options, transients, meta),
  migrated in one guarded, idempotent, crash-resumable pass that runs from both
  the normal boot and the activation path; the version stamp is the migration's
  last write, so an interrupted migration retries until everything landed.
- The at-rest secret encryption derivation is namespaced to the new identity;
  stored license/API keys are transparently re-encrypted during the migration.
- Update manifest display fields (name, homepage) de-Etched; slug, package host,
  manifest URL and the Ed25519 signing key are unchanged — updates from
  0.2.0/0.3.0 verify and install exactly as before.

## [0.3.0] — 2026-07-31

Second public release. Everything below had accumulated unreleased since 0.2.0.

### ⚠️ Operational — read before updating

- **Updates now FAIL CLOSED.** `ZS_LXE_UPDATE_PUBKEY` is required: an empty value
  means *refuse every update*, not *skip the check*. https + sha256 alone are not
  supply-chain protection, because the sha256 is read from the same document as the
  download URL — anyone able to serve the manifest could forge both. The Ed25519
  signature is the only field a manifest host cannot forge. Builds are produced by
  `bin/build.sh`, which refuses to make an unsigned-capable zip.

### Added

- **Block-format layer** (`src/Blocks/`). The engine no longer contains any block
  name: a registry maps **exact block name → `BlockFormat`**, so supporting another
  builder is one class plus one line. Etch's rules moved verbatim into `EtchFormat`.
- **WordPress core-block translation** (`GutenbergFormat`): paragraph, heading, list
  items, quote citations, verse, preformatted, code, button labels, details
  summaries, image `alt` + captions, embed/audio/video captions and navigation-link
  labels. **Off by default wherever Etch is installed** — switching it on widens the
  set of strings every post owns, which is the site owner's call
  (`zero_lingua_translate_core_blocks`). Requires WP 6.8+ (checked by capability).
- **Language-specific URL segments** (slugs) and **site-identity** management in the
  panel; **term-archive SEO** with translated term routing.
- **`tests/fresh-install-check.sh`** — the first-ever-activation path, which the
  seeded suite could never cover. Destructive; backs up and restores.
- **`tests/block-formats-check.php`** — pins that core blocks stay dormant on an Etch
  install, that a mixed Etch/Gutenberg document filters each block exactly once, and
  that every claimed core block round-trips completely.

### Fixed

- **Post titles containing `&` never translated their `<title>`.** WordPress registers
  `wptexturize` on `the_title` at priority 10 and rewrites `" & "` to `" &#038; "`
  before we saw it — a string the translation memory has never stored. We now
  register at priority 5 and let core texturize our output.
- **Whitespace around translated text nodes** is restored from the source, so an
  inline link no longer renders glued to the words beside it.
- Nested component-property translation edge cases.

### Security

- **Attribute-injection guard on translated core-block attributes.** `wp_kses` is
  correct for HTML *content* but does not escape quotes, so a translation of
  `x" onload="…` spliced into `alt="…"` would have closed the attribute and opened an
  event handler — stored XSS reachable from any translator with `edit_posts`, an
  imported XLIFF/CSV row, or an AI response. Such a value is now refused and the
  source kept. Found and fixed before this code ever shipped.
- **The href scheme allowlist is now unbypassable.** It used to be applied inline at
  one call site; a block format's only route to a translated string now carries it,
  so no format can skip it.
- Supply-chain, provenance-authorization and sanitizer-ordering hardening
  (security audit #2), plus SHA-256 validation of the downloaded package.
- **AI request builders**: SSRF host allowlist withholds the API key off-allowlist,
  and the key is redacted on the official-vendor response path as well as the custom
  one — a vendor echoing it back would otherwise have surfaced it in the panel.

### Accessibility

- The panel announces itself as a **dialog** (`role`, `aria-modal`, accessible name).
  It was an unnamed `<div>` to a screen reader.
- **Opening moves focus into the panel; closing returns it.** Measured before: 8 of 8
  Tab presses landed on the builder's toolbar. After: 8 of 8 land inside the panel.
- **Every control is a real control.** 18 elements were `<div>`/`<span>` with a click
  handler — neither keyboard-reachable nor announced. They are buttons now. The
  language row is the one that could not be converted directly (it already contains an
  edit button, and nesting buttons is invalid HTML), so its toggle became its own
  button spanning the row, with the whole-row hit area preserved.
- **Text contrast meets WCAG AA in both themes** (was failing on ten elements in dark
  and seven in light).
- Panel item titles no longer show a raw HTML entity: a page called "Text & Typography"
  read as `Text &#038; Typography`, because core texturizes the title and the panel
  escaped it a second time.

### Testing

- The suite is **measured, not asserted**: 48 of 50 realistic injected bugs are
  caught (one structurally impossible, one deliberately redundant and documented in
  place). Every new test was proven to go red against the exact mutation it exists
  to kill.
- WPML dormancy (~19 subsystems must not register) and the import/export round-trip
  had **zero** test references despite being README claims; both are now covered.
  Writing them exposed three asserts that were passing for the wrong reason.
- `docs/HOOKS.md` documents every public hook, and the drift gate parses **that file**
  as its expectation — so the contract cannot drift in either direction.
- Totals: 860 unit tests · 106 frontend asserts · 23 Playwright · 12 gated stages.

## [0.2.0] — 2026-07-02

First public release. Pre-release hardening pass on top of 0.1.0 (security ·
stability · cleanup).

### Security
- **Update integrity** — self-hosted updates now require an `https` package URL,
  verify the downloaded ZIP's `sha256` from the manifest before install, and, when a
  `ZS_LXE_UPDATE_PUBKEY` is configured, require a valid Ed25519 signature over the
  manifest (defends against a compromised manifest host).
- **Approved translations protected** — `/save-translations` no longer lets a
  non-publisher overwrite or downgrade an existing *approved* string.
- **IDOR closed** — `/item-strings` now requires `edit_post` on the target post.
- **AI review cap** — forced AI (re)translations land as drafts when the caller can't
  publish the target, regardless of the global auto-approve toggle.
- **Protected-term masks validated** — a translation that dropped a do-not-translate
  mask is rejected instead of silently deleting the term.

### Fixed
- **Language registry no longer wiped** — editing a URL prefix could drop the source
  (default) language from the registry; the save now merges and always keeps a default.
- **Migration race** — the v2→v3 table reshape is now guarded by an atomic single-runner
  lock so concurrent requests can't destroy the translations table.
- **Panel error handling** — REST failures (expired nonce, rate limit, upstream errors)
  now surface as toasts instead of being silently treated as success; the AI-translate
  modal always has a dismiss and reports partial/capped runs.
- **Routing** — paginated / feed / embed sub-paths under a translated slug resolve
  instead of 404-ing.
- **DB write failures** are no longer reported as saved.
- **Routes index** shrunk to a prefix index so the table creates on legacy MySQL
  (schema **v4**, migrated in place).

### Performance
- Sitemap output cached (bounded transient, busted on content/language change).
- Loop / site-string collectors skip the per-admin-request write churn via a change stamp.
- AI batch stops on a hard upstream error (e.g. 429) instead of hammering the provider.
- Client-side concurrency cap on bulk approve/translate.

### Changed
- Removed dead endpoints/handlers (`translate-post` / `InlineRoutes`, `translate-context`,
  `translate-language`) and the unused `$strict` AI param.
- Extracted schema/data migrations into `Core\Upgrader`; deduplicated the four
  localized-URL builders into `LinkLocalizer::buildLocalized()`; review/origin constants.
- **PHPUnit** unit suite for the pure core (Hasher, Extractor, Glossary, AiClient masking,
  CSV guard).
- `uninstall.php` — drops the custom tables + `zs_lxe_*` options/transients/meta (opt out
  with `ZS_LXE_KEEP_DATA_ON_UNINSTALL`).
- Fully translatable pill/region labels; admin notices no longer embed markup in
  translatable strings; Google Fonts loadable behind the `zs_lxe_load_builder_fonts` filter.

## [0.1.0] — 2026-06-30

First public (beta) release.

### Added
- **AI translation** — Claude (default) + any OpenAI-compatible endpoint, including
  local models (LM Studio / Ollama) via a custom base URL. Glossary (do-not-translate
  + preferred terms with inflection), global formality, and a free-text site brief
  feed every prompt. Site-wide or per-post; placeholder-validated.
- **Per-language publish** — a single `live` switch per language; offline languages
  302→source and drop out of `hreflang`, the sitemap and the switcher.
- **Review before publish** — AI/import land as drafts; only approved strings serve.
- **Translated slugs + routing**, `hreflang`/`x-default`, multilingual sitemap, and
  translated `<title>`/meta/OG (Yoast/RankMath/SlimSEO compatible).
- **In-builder panel** — translation matrix, in-canvas (ES) editing, settings
  (context/automation/engine/exchange), global search.
- **Menus, taxonomies, site identity, dynamic fields** translated at render.
- **Import / export** — JSON (portable), per-language XLIFF + CSV (with spreadsheet
  formula-injection protection). **WPML** one-click migration.
- **Paid licensing** — license key activation + self-hosted update delivery into the
  normal WordPress update screen (see `docs/LICENSING.md`).
- **Internationalization** — all admin/REST/panel strings translatable (PHP +
  JavaScript), `languages/zero-lingua.pot` shipped.

### Security
- Full-plugin security audit (`docs/SECURITY-AUDIT.md`) — no Critical/High open. Fixes:
  per-hash approval authorization (no cross-owner publish / stored XSS), served-
  translation `wp_kses` sink, per-user AI rate limit, translated-href scheme
  allowlist, encrypted-at-rest API keys with fail-closed storage, redirect-safe AI
  key transmission, import size cap, registry-validated language codes, XLIFF parsed
  without entity loading (no XXE), CSV formula-injection guard.

### Developer
- PHP_CodeSniffer (security/i18n) + PHPStan (level 5) + GitHub Actions CI.
- Non-destructive schema migrations (copy-on-reshape, never a bare `DROP`).
- Build tooling: `bin/build.sh` produces a clean install zip from an explicit
  allow-list (a deny-list `.distignore` used to ship anything nobody remembered
  to exclude), and verifies the staged tree before zipping.

[0.2.0]: https://github.com/marcorubiol/zero-lingua/releases/tag/v0.2.0
[0.1.0]: https://github.com/marcorubiol/zero-lingua/releases/tag/v0.1.0
