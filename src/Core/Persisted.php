<?php
/**
 * The rows this plugin leaves in a customer's database: one declaration, read by the code that writes them and
 * by uninstall.php.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

final class Persisted {

	/* ---------------------------------------------------------------------------
	 * The names. Each is spelled ONCE, in this file, and referenced from the class
	 * that owns the row. The lists below say what kind of thing each one is; a
	 * scalar that appears in no list is drift, and drift-check names it.
	 * ------------------------------------------------------------------------- */

	// Settings and registries — the configuration a site owner typed.
	public const LANGUAGES        = 'zl_languages';
	public const AI               = 'zl_ai';
	public const GLOSSARY         = 'zl_glossary';
	public const LICENSE          = 'zl_license';
	public const URL_BASES        = 'zl_url_bases';
	public const LANG_HOSTS       = 'zl_lang_hosts';
	public const LANG_CURRENCIES  = 'zl_lang_currencies';
	public const DEFAULT_PREFIXED = 'zl_default_prefixed';
	public const XDEFAULT         = 'zl_xdefault';
	// The per-site «keep the data when the plugin is deleted» switch.
	// uninstall.php reads it FIRST (Persisted is loaded there by path), and it is
	// in OPTIONS as well: on a site where it is off, the row leaves with the rest.
	public const KEEP_DATA_ON_UNINSTALL = 'zl_keep_data_on_uninstall';
	// The site owner's small switches (Core\SiteOptions): one autoloaded row.
	public const SITE_OPTIONS = 'zl_site_options';
	// Remote MCP OAuth 2.1 store (McpRemote\OAuthStore): clients, codes and hashed opaque tokens. Not autoloaded.
	public const MCP_OAUTH             = 'zl_mcp_oauth';
	public const LICENSE_CONNECT_STATE = 'zl_license_connect_state';
	public const REVIEWER_INVITES      = 'zl_reviewer_invites';
	public const QUALITY_NOTES         = 'zl_quality_notes';
	public const SEARCH_FULLTEXT       = 'zl_search_fulltext';
	public const NETWORK_LICENSE       = 'zl_network_license';
	public const NETWORK_AI            = 'zl_network_ai';
	public const NETWORK_GLOSSARY      = 'zl_network_glossary';
	public const NETWORK_KEEP_DATA     = 'zl_network_keep_data';
	// THE TEXT CORRECTIONS' GATE (Frontend\TextGate, written by Translate\TextCorrections):
	// which gettext texts, per text domain and gettext context, and which texts registered
	// under a group, the site corrected, and in which languages. AUTOLOADED, and seeded
	// empty with add_option(): it is read on every request to decide which domains are
	// hooked at all, and a row that does not exist costs a query per request.
	public const TEXT_GATE = 'zl_text_gate';
	// The HTML seam's switch (Seam\Mode): auto, on or off. Autoloaded,
	// because every front-end render reads it.
	public const HTML_SEAM_MODE   = 'zl_html_seam';
	// …and what auto has seen: watching since when, the last pass that had something
	// to do, when it switched the seam off, and the plugin version it was decided under.
	public const HTML_SEAM_AUTO   = 'zl_html_seam_auto';

	// Materialised reads — rebuildable, but wrong to leave. UNLOCALIZED_POSTS is the
	// retired route padlock (DECISIONS L24967): only its deletion rung names it.
	public const UNLOCALIZED_POSTS = 'zl_unlocalized_posts';
	public const SLOT_HASHES       = 'zl_slot_hashes';
	public const LINK_HASHES       = 'zl_link_hashes';
	public const MEDIA_HASHES      = 'zl_media_hashes';
	// The generation both gates above were rebuilt under: a token every slot or link write
	// turns, so a set a reader stored while such a write landed is not trusted
	// (Store\TranslationMemory). Autoloaded and tiny: read with the autoloaded rows.
	public const GATE_GENERATION   = 'zl_gate_gen';
	public const ROUTES_GEN        = 'zl_routes_gen';
	public const TERM_ROUTES_GEN   = 'zl_term_routes_gen';
	// Which default-language bases the rewrite rules were last built with
	// (Routing\DefaultBases): a signature, so the rules are flushed when the owner
	// moves a base and on no other request.
	public const URL_BASES_RULES   = 'zl_url_bases_rules';
	public const SEAM_GEN          = 'zl_seam_gen';
	// The compiled OPcache serving pack's generation (Store\ServingPack): replaced on every
	// translation, source-lock, gate or membership write so compiled files never outlive a row.
	public const SERVING_GEN       = 'zl_serving_gen';

	// Collection stamps: «the hashes I have already collected for this surface».
	public const SITESTRINGS_STAMP     = 'zl_sitestrings_stamp';
	public const LOOPS_STAMP           = 'zl_loops_stamp';
	public const OPTION_FIELD_HASHES   = 'zl_option_field_hashes';
	public const FIELD_LABEL_HASHES    = 'zl_field_label_hashes';
	public const CODE_STRINGS          = 'zl_code_strings';
	public const WOO_ATTRIBUTE_LABELS  = 'zl_woo_attribute_labels';
	public const BRICKS_FILTER_LABELS  = 'zl_bricks_filter_labels';
	public const WOO_SETTINGS_TEXTS    = 'zl_woo_settings_texts';
	public const WPML_IMPORT           = 'zl_wpml_import';
	public const WPML_DELETE           = 'zl_wpml_delete';
	public const WPML_BRIEF            = 'zl_wpml_brief';
	// '1' while WPML left something for the importer, '0' once not (Core\WpmlCompat::importer()).
	// Autoloaded: every request asks it, and its first read writes it.
	public const WPML_LEFT             = 'zl_wpml_left';
	public const WPML_BRIDGE           = 'zl_wpml_bridge';
	// The strings WPML registered under a name, context => name => text (written by the WPML
	// import): the bridge resolves a name to its registered text (Compat\WpmlBridge). Autoloaded:
	// the bridge reads it from the loaded options, so a site that imported none pays no query.
	public const WPML_STRING_NAMES     = 'zl_wpml_string_names';
	// The query parameters the language switcher carries to the same page in another
	// language (Frontend\SwitcherQuery). Autoloaded: read on every render that prints one.
	public const SWITCHER_KEEP_QUERY   = 'zl_switcher_keep_query';
	// Strings registered from code UNDER A GROUP (`zero_lingua_text( $text, $group )`):
	// group => hash, the write suppression of those registrations. Not the sweep's index.
	public const CODE_GROUPS           = 'zl_code_groups';
	/** What appears after the page is served and is translated (Live\LiveTexts). */
	public const LIVE_TEXTS            = 'zl_live_texts';
	// Batch signatures already registered via zero_lingua_register_texts() (Frontend\CodeStrings); autoloaded and bounded.
	public const CODE_BATCHES          = 'zl_code_batches';
	// The usual date and time formats of the site's own language, as its language pack has them (Frontend\SiteFormats).
	public const USUAL_FORMATS         = 'zl_usual_formats';
	// What this site has ever restricted: whether zl_post_absent has rows, and
	// whether any post or term carries `_zl_langs` or `_zl_written_in` (Store\PostAbsent).
	// AUTOLOADED and seeded by the Upgrader, because the serving guard, the listings and
	// the menus read it on every request and a site that restricts nothing must pay nothing.
	public const POST_ABSENT_ON        = 'zl_post_absent_on';
	// Whether zl_id_aliases holds any retired WPML ids (Store\IdAliases): autoloaded 0/1 so
	// sites without aliases skip every canonical_id query (and migrated sites preload once).
	public const ID_ALIASES_ON         = 'zl_id_aliases_on';
	// The written-language detector's AUTOMATIC MODE (Detect\AutoMode): off on every
	// install, new or upgraded, until the owner turns it on. It only ever announces a
	// candidate for the role swap; «only in L» is never automatic.
	public const DETECT_AUTO           = 'zl_detect_auto';
	// …the one-time notice that offers it, with the figures of a scan and what the owner
	// dismissed (Admin\DetectAutoNotice).
	public const DETECT_NOTICE         = 'zl_detect_notice';
	// …the scan the owner launched: which kind it walks, its cursor, how many it judged
	// (Detect\Scan). Absent while no scan runs.
	public const DETECT_SCAN           = 'zl_detect_scan';
	// …and the objects a save left for the scan because the request's detection budget was
	// spent, `p:12` / `t:7` (Detect\SaveDetection, drained by Detect\Scan).
	public const DETECT_PENDING        = 'zl_detect_pending';
	// The automatic mode's role swaps a person's request heard and left for WP-cron
	// (Detect\RoleSwap): `p:12` / `t:7` => the language and the verdict's fingerprint. Not
	// autoloaded; absent while none waits.
	public const DETECT_AUTO_PENDING   = 'zl_detect_auto_pending';
	// The walk that measures again what the loops of every page show (Admin\LoopShown::
	// sweep()): its id and the last post it measured. Not autoloaded; absent while no walk is pending.
	public const SHOWN_SWEEP           = 'zl_shown_sweep';
	// …and the pages a request's writes named but did not measure (LoopShown::flush()). Not autoloaded.
	public const SHOWN_PENDING         = 'zl_shown_pending';
	// Background measure of published pages without `_zl_printed` (PrintedSweep\PrintedSweep). Not autoloaded.
	public const PRINTED_SWEEP         = 'zl_printed_sweep';

	// Install state, locks and one-shot queues.
	public const VERSION            = 'zl_version';
	public const DB_VERSION         = 'zl_db_version';
	public const DB_MIGRATING       = 'zl_db_migrating';
	// The schema check a database update failed (Core\Upgrader::schemaLanded):
	// set when the DDL did not land, deleted once it does. AUTOLOADED, so a site stuck on it
	// reads it for nothing; while it is set the update is retried only from an administrator's
	// wp-admin page and from WP-cron, never from a visitor's request, and the notice names it.
	public const SCHEMA_FAILED      = 'zl_schema_failed';
	// The served-output version this site's page cache was last purged for
	// (Core\Upgrader::OUTPUT_VERSION). AUTOLOADED: every request compares it with the
	// constant for nothing; it is written only by an administrator's page or WP-cron (the
	// one purge after an update, never a WP-CLI command) and by a fresh install's schema, on
	// whichever request installs it — a visitor's too, once, with the rest of that bookkeeping.
	public const OUTPUT_VERSION     = 'zl_output_version';
	// What the builder probe found (Builders\Probe): the versions it ran for and the surfaces a missing
	// Bricks or Etch symbol turned off. AUTOLOADED: a builder site's every request compares it for nothing.
	public const BUILDER_PROBE      = 'zl_builder_probe';
	public const MEMBERSHIP_PENDING = 'zl_membership_pending';
	// The update steps' attempts under this plugin version (Core\Upgrader::deferAdminTask()):
	// counted before each attempt, so a step that kills its request stops after TRIES. Not
	// autoloaded: read only on an administrator's page while a step is pending.
	public const MIGRATION_TRIES    = 'zl_migration_tries';
	public const CLAIM_SHAPE        = 'zl_claim_shape';
	public const RECOLLECT_CURSOR   = 'zl_recollect_cursor';
	// The shape a PENDING pass was armed under, beside its cursor. A pass still in
	// flight when an update changes the shape must restart at 0, or the posts below
	// its cursor are stamped as collected (and carried) under a shape that never
	// visited them.
	public const RECOLLECT_ARMED    = 'zl_recollect_armed';
	// The pass's own step record: the post a run is IN (so a post that
	// kills its request — a fatal, a time limit — is skipped by the next run instead
	// of being retried for ever) and the slowest post of the last run (so the admin
	// runner stands aside after a slow one, as Core\AiQueue does).
	public const RECOLLECT_STEP     = 'zl_recollect_step';
	// …and the posts a pass could not collect, post id => why. A skipped post is
	// collected, and its paragraphs carried, on its next save_post.
	public const RECOLLECT_SKIPPED  = 'zl_recollect_skipped';
	// What a person sees of the identity re-key in wp-admin: how many texts
	// were set aside, how many rows could not be moved, and the pair a person dismissed
	// (Admin\IdentityNotice). One small autoloaded row, so the notice costs no query.
	public const IDENTITY_NOTICE    = 'zl_identity_notice';
	// …and what the other notices say that an administrator dismissed, id => signature (Admin\Notice).
	public const NOTICES            = 'zl_notices';
	// …and the translations saved back as the original, said until someone answers (Store\SavedBack).
	public const SAVED_BACK         = 'zl_saved_back';
	public const SAVED_BACK_ON      = 'zl_saved_back_on';
	// …and deleted attachments/posts whose per-language references were cleared (LangMeta\GoneNotice).
	public const LANG_META_GONE     = 'zl_lang_meta_gone';
	// …and the source language a fresh install proposed, until an administrator answers (Source\SourceAsk).
	public const SOURCE_ASK         = 'zl_source_ask';
	// …and the first-run setup: the card owed, then the language shown to visitors next (Setup\Setup).
	public const SETUP              = 'zl_setup';
	// Plugin version set on first-run setup completion to suppress the "What is new" card on fresh installs.
	public const FRESH_VER          = 'zl_fresh_ver';
	// …and the re-key's own ledger: the scan cursor, and the rows it could not move with
	// their tries and reason — the ones given up are named here (Translate\IdentityRekey).
	public const IDENTITY_REKEY     = 'zl_identity_rekey';
	// …and when the rollback probe is next due (Core\Recollector::probeIfDue): a unix time.
	public const IDENTITY_PROBE     = 'zl_identity_probe';
	// The site's address the rows were last keyed under (hex-encoded, so the search-replace it watches
	// for does not rewrite it), and the scan that re-keys them after a move (Translate\HomeRekey).
	// Neither is autoloaded: only the probe and the pass's last step read them.
	public const KEYED_HOME         = 'zl_keyed_home';
	public const HOME_REKEY         = 'zl_home_rekey';
	// The one scan for approved translations that no longer fit their source's
	// markup: when it began, its cursor, how many it set aside, and whether it is done for
	// good (Translate\MarkupSetAside).
	public const MARKUP_ASIDE       = 'zl_markup_aside';
	public const PARAGRAPH_CARRIED  = 'zl_paragraph_carried';
	// When the seam carry settled: the HTML seam's translations of a body's printed text
	// carried onto the rows the post owns, once by the pass, then only on newer evidence
	// (Translate\SeamCarry). Not autoloaded: only a save and the pass read it.
	public const SEAM_CARRIED       = 'zl_seam_carried';
	// The version of the split of Bricks rich texts by paragraph, set at the end of the pass
	// that ran it (Bricks\ParagraphSplit). Not autoloaded: only the pass reads it.
	public const BRICKS_SPLIT       = 'zl_bricks_split';
	// Set when a re-collect pass has filled zl_paragraph_runs: the table answers from then on (Store\ParagraphRuns).
	public const PARAGRAPH_RUNS     = 'zl_paragraph_runs_v1';
	// How far the fill of zl_paragraph_runs has walked the trash, under which
	// claim shape, and the trashed post a run is inside (Translate\ParagraphPieces::fillTrash).
	public const PARAGRAPH_TRASH_FILL = 'zl_paragraph_trash_fill';
	// The unattended engine (Core\AiQueue): the runner's own state row and an autoloaded active flag.
	public const AI_QUEUE           = 'zl_ai_queue';
	public const AI_JOBS_ACTIVE     = 'zl_ai_jobs_active';
	public const MIGRATION_PENDING  = 'zl_migration_pending';
	public const WPML_IMPORTED      = 'zl_wpml_imported';
	public const TERM_STRINGS_V1    = 'zl_term_strings_v1';

	// Transients (an option row plus its timeout row, both deleted by name).
	public const LICENSE_STATE       = 'zl_license_state';
	public const MCP_CIMD_CACHE      = 'zl_mcp_cimd';
	public const UPDATE_INFO         = 'zl_update_info';
	public const SITEMAP_XML         = 'zl_sitemap_xml';
	public const ENGINE_PROBE        = 'zl_engine_probe';
	// The HTML seam's CANDIDATE store: what a source render saw once and is
	// waiting to see again before it becomes a row (Seam\Observed).
	public const SEAM_SEEN           = 'zl_seam_seen';
	public const PRUNE_CLAIMS        = 'zl_prune_claims';
	// The sweep that lets a post go of seam rows its page no longer shows (Seam\StaleSweep).
	public const SEAM_SWEEP          = 'zl_seam_sweep';
	// The plugin templates (`checkbox for %s`) whose filled-in copies the seam does not collect (Seam\GettextTemplates).
	public const SEAM_TEMPLATES      = 'zl_seam_templates';
	// The secret a sweep's own request carries, so the seam stands down on it and the
	// templates it prints are recorded (Seam\SweepRequest); and how many passes in a row each
	// candidate of a post was missing from its page (Seam\StaleSweep).
	public const SEAM_SWEEP_TOKEN    = 'zl_seam_sweep_token';
	public const SEAM_SWEEP_MISSES   = 'zl_seam_sweep_misses';
	// Where the prune of zl_history and of the orphan source rows stopped, and what the last pass deleted (Core\HistoryPrune).
	public const HISTORY_PRUNED      = 'zl_history_pruned';
	// How many bytes of text a search reads in each language, measured daily (Search\SearchSize).
	public const SEARCH_SIZE         = 'zl_search_size';
	// The language each visitor text is written in, as detected (Seam\VisitorContent).
	public const VISITOR_LANGS       = 'zl_visitor_langs';
	// The visitor texts already sent to the AI for the site's default language (Seam\VisitorContent).
	public const VISITOR_DEFAULT     = 'zl_visitor_default';
	// How many translations of visitor texts today's UTC day has asked for (Seam\VisitorContent).
	public const VISITOR_DAY         = 'zl_visitor_day';
	// What goes under a review served translated: both words, «See original» only, or nothing (Seam\SeeOriginal).
	public const VISITOR_ORIGINAL    = 'zl_visitor_original';
	// The site's language profiles for the written-language detector (Detect\SiteProfiles).
	public const LANG_PROFILES       = 'zl_lang_profiles';
	// Set for an hour after api.wordpress.org did not answer the region
	// picker's translations list, so a settings read stops dialling it (Admin\Settings).
	public const CORE_TRANSLATIONS_WAIT = 'zl_core_translations_wait';
	// The bar's former undo store, ONE named transient holding every snapshot. WRITTEN BY
	// NOBODY (PLAN-DEUDA D55): a site updated inside one of its five-minute windows can still carry
	// the row, so it stays declared and purged. The ledger lives under the UNDO_RUN stem below.
	public const UNDO                = 'zl_undo';

	// Stems: names BUILT at runtime from a suffix that is not knowable here.
	public const AI_MODELS      = 'zl_ai_models_';
	public const AI_MODELS_WAIT = 'zl_ai_models_wait_';
	public const RATE_LIMIT     = 'zl_rl_';
	// One row PER JOB of the AI work queue (`zl_ai_job_<id>`), so an enqueue
	// is one INSERT and a finished job one DELETE: no read-modify-write of a shared
	// list that a runner and a publish could race for. Core\AiQueue.
	public const AI_JOB         = 'zl_ai_job_';
	// The monthly usage counter per provider (`zl_ai_usage_<YYYY-MM>`), in the
	// PROVIDER's own unit (tokens, or characters for DeepL). AI\Usage.
	public const AI_USAGE       = 'zl_ai_usage_';
	// ONE ROW PER TEXT set aside by the identity re-key (a translation a
	// person or a file wrote, or an approved one, that lost a collision), named
	// `zl_set_aside_<new key>_<id>`: a stem, not one option holding a list, so a
	// thousand collisions are a thousand small rows written once per chunk instead of
	// one list rewritten a thousand times (Store\TranslationMemory::storeSetAside).
	public const SET_ASIDE      = 'zl_set_aside_';
	// PLAN-DEUDA D55 — THE UNDO LEDGER, one head per run (`zl_undo_run_<24-hex token>`) and one row
	// per chunk (`zl_undo_run_<token>_<00000>`), each written once: no chunk rewrites the
	// whole run, and two runs share no row to overwrite
	// (Selector\UndoLedger). Option rows, not transients: a random tail cannot be
	// enumerated by TRANSIENT_STEMS, and the ledger expires them itself.
	public const UNDO_RUN       = 'zl_undo_run_';
	// THE ROLE SWAP'S PROPOSAL, one row per object (`zl_swap_p_<id>`), kept for a
	// person to review with the document's fingerprint, not autoloaded (Detect\SwapPlan).
	public const SWAP           = 'zl_swap_';
	// ONE TEXT DOMAIN'S corrected texts, `zl_text_idx_<md5(domain)>`, not autoloaded
	// (Store\TextIndex): the summary in TEXT_GATE names the domains, this holds their texts.
	public const TEXT_INDEX_STEM = 'zl_text_idx_';
	// A scan of a theme's or plugin's code in progress (Translate\TextCatalog), one row per
	// domain, `zl_text_scan_<md5(domain)>`: its file list, a cursor and what it found so far.
	public const TEXT_SCAN_STEM  = 'zl_text_scan_';

	/** Core\Lock's fallback row, one per lock: `zl_lock_<md5 of its name>`. */
	public const LOCK_ROW = 'zl_lock_';
	// Core's per-block CSS cache, kept PER LOCALE for translated views
	// (Frontend\BlockStylesByLocale), `zl_block_styles_<locale>`, not autoloaded: core keeps
	// one copy hashed over a theme.json whose preset labels are translated, and would rewrite
	// it every time a request's language differs from the last one's.
	public const BLOCK_STYLES_STEM = 'zl_block_styles_';
	// A translated page's prime list (Render\PrimeList): one transient per page and language,
	// `zl_pl_<lang>_<object>`. The tail cannot be enumerated, so its two option rows are swept by these
	// anchored stems; spelled as the ROWS the purge deletes.
	public const PRIME_LIST         = '_transient_zl_pl_';
	public const PRIME_LIST_TIMEOUT = '_transient_timeout_zl_pl_';
	// The paged sitemap: one cached file per page (`zl_sitemap_page_<n>`), valid under SITEMAP_XML's
	// stamp (Seo\Sitemap). A transient because it is a cache; its tail is a page number, so it is
	// filed in TRANSIENT_LIKE_STEMS.
	public const SITEMAP_PAGE   = 'zl_sitemap_page_';
	// What one sweep request recorded (Seam\SweepRequest), read back and deleted by the
	// sweep a moment later: `zl_sweep_tpl_<16-hex request id>`, gone in ten minutes regardless.
	public const SEAM_SWEEP_LEARNED = 'zl_sweep_tpl_';

	// Scheduled hooks. Not rows in wp_options, but the same promise: an event whose
	// hook no longer exists lingers in the cron array forever, and deactivation is
	// not guaranteed to have run — a plugin can be deleted without it.
	public const REBUILD_ROUTES     = 'zl_rebuild_routes';
	public const RETRY              = 'zl_retry'; // and the option of the same name
	public const PRUNE_CODE_STRINGS = 'zl_prune_code_strings';
	public const RECOLLECT          = 'zl_recollect';
	public const AI_QUEUE_RUN       = 'zl_ai_queue_run';
	public const AI_QUEUE_WATCH     = 'zl_ai_queue_watch';
	public const SEAM_SWEEP_RUN     = 'zl_seam_sweep_run';
	public const HISTORY_PRUNE_RUN  = 'zl_history_prune_run';
	public const SEARCH_SIZE_RUN    = 'zl_search_size_run';
	public const VISITOR_RUN        = 'zl_visitor_content_run';
	public const DETECT_SCAN_RUN    = 'zl_detect_scan_run';
	public const LICENSE_REVALIDATE = 'zl_license_revalidate';
	public const DETECT_AUTO_RUN    = 'zl_detect_auto_run';
	public const SHOWN_SWEEP_RUN    = 'zl_shown_sweep_run';
	public const SETUP_PACKS        = 'zl_setup_packs';
	public const EXTENSION_PACKS    = 'zl_extension_packs';
	public const TERM_ROUTES_CURSOR = 'zl_term_routes_cursor';
	public const WPML_DELETE_RUN     = 'zl_wpml_delete_run';
	public const PRINTED_SWEEP_RUN   = 'zl_printed_sweep_run';
	public const SEARCH_FULLTEXT_RUN = 'zl_search_fulltext_run';

	/* ---------------------------------------------------------------------------
	 * The classification. uninstall.php derives its whole purge from these six
	 * lists (plus Migration::TABLE for the rungs), so a name lands in the purge by
	 * being declared, never by being remembered.
	 * ------------------------------------------------------------------------- */

	/**
	 * Whole option rows, deleted by name; the value is why the row exists. The migration rungs are in
	 * Core\Migration::TABLE, which uninstall.php reads directly, so they are not repeated here.
	 *
	 * @var array<string,string>
	 */
	public const OPTIONS = array(
		self::SEAM_SWEEP           => 'the seam sweep\'s pass: the last post it read and when the last pass ended (Seam\\StaleSweep)',
		self::SEAM_TEMPLATES       => 'the plugin and theme templates whose filled-in copies the HTML seam does not collect, kept by the seam sweep (Seam\\GettextTemplates)',
		self::SEAM_SWEEP_TOKEN     => 'the secret a seam sweep\'s own page request carries (Seam\\SweepRequest)',
		self::SEARCH_SIZE          => 'the bytes of text a search reads in each language (\'\' the source texts), measured daily: past the limit (zero_lingua/search_limit) that language\'s search is core\'s alone; autoloaded (Search\\SearchSize)',
		self::HISTORY_PRUNED       => 'where the prune of the translations\' history and of the orphan source texts stopped, and when the last pass ended and how many of each it deleted (Core\\HistoryPrune)',
		self::SEAM_SWEEP_MISSES    => 'how many sweep passes in a row each seam row was missing from its post\'s page (Seam\\StaleSweep)',
		self::VISITOR_LANGS        => 'the language each review or comment the seam collected is written in, as detected, so it is translated only into the others (Seam\\VisitorContent)',
		self::VISITOR_DEFAULT      => 'the reviews and comments already asked of the AI in the site\'s default language, each asked once (Seam\\VisitorContent)',
		self::VISITOR_DAY          => 'how many translations of reviews and comments today has asked of the AI, against the daily cap (Seam\\VisitorContent)',
		self::VISITOR_ORIGINAL     => 'the site owner\'s choice of what goes under a review served translated: «Automatic translation · See original», «See original» only, or nothing (Seam\\SeeOriginal)',
		self::LANGUAGES            => 'the language registry — the site owner\'s own configuration',
		self::AI                   => 'AI provider settings, including the encrypted API key',
		self::GLOSSARY             => 'glossary terms and their inflected forms',
		self::LICENSE              => 'the encrypted licence key, activation id and status',
		self::URL_BASES            => 'per-language URL bases for the routing model',
		self::LANG_HOSTS           => 'dedicated domain or subdomain per language, code => host[:port] (Routing\\HostMap)',
		self::QUALITY_NOTES        => 'bounded LRU map (max 500) of AI-blended translation risk scores and short review notes, hash|lang => {risk, note, ts}, not autoloaded (RestApi\\QualityRoutes)',
		self::SEARCH_FULLTEXT      => 'state and readiness map of the optional FULLTEXT search index for large sites (Search\\FulltextIndex)',
		self::NETWORK_LICENSE      => 'multisite network-shared encrypted licence key (Multisite\\Network)',
		self::NETWORK_AI           => 'multisite network-shared AI provider, model, budget and encrypted API keys (Multisite\\Network)',
		self::NETWORK_GLOSSARY     => 'multisite network-shared base glossary lines (Multisite\\Network)',
		self::NETWORK_KEEP_DATA    => 'multisite network-wide switch to retain plugin data on uninstall (Multisite\\NetworkAdminPage)',
		self::LANG_CURRENCIES      => 'per-language ISO 4217 currency map for WooCommerce multi-currency bridges (Woo\\MultiCurrency)',
		self::DEFAULT_PREFIXED     => 'the §19 switch: is the source language served under its own prefix',
		self::XDEFAULT             => 'which language answers hreflang x-default',
		self::KEEP_DATA_ON_UNINSTALL => 'the per-site keep-data-on-delete switch (settings → license & privacy)',
		self::SITE_OPTIONS         => 'the site owner\'s small switches: queue batches, the panel\'s font, the install count, core blocks, visitor content, the HTML layer\'s extra exclusions, the reviewer\'s types (Core\\SiteOptions)',
		self::MCP_OAUTH            => 'remote MCP OAuth 2.1 store: dynamic clients, short-lived auth codes and SHA-256 hashed opaque tokens, not autoloaded (McpRemote\\OAuthStore)',
		self::LICENSE_CONNECT_STATE => 'single-use SHA-256 hashed state token, user id and 15-minute expiry for 1-click licence activation, not autoloaded (License\\LicenseConnect)',
		self::REVIEWER_INVITES     => 'magic reviewer invite records (SHA-256 token hash, user id, scoped languages, target URL, expiry, last used), autoloaded while non-empty and deleted when empty (ReviewerInvite\\ReviewerInvite)',
		self::TEXT_GATE            => 'the text corrections\' summary, autoloaded: text domain → language → stamp for the corrected domains (their texts in zl_text_idx_*), and group → text → languages for the strings registered under a group (Store\\TextIndex)',
		self::HTML_SEAM_MODE       => 'the HTML seam\'s switch: auto, on or off (Settings → content, Seam\\Mode)',
		self::HTML_SEAM_AUTO       => 'the HTML seam\'s automatic mode: watching since when, the last pass that had something to do, when it switched the seam off, and the plugin version it was decided under (Seam\\Mode)',
		self::UNLOCALIZED_POSTS    => 'the retired route padlock (posts whose links stayed in the source language); nothing writes it, a rung deletes it',
		self::SLOT_HASHES          => 'a materialised read of which hashes carry a slot-scoped translation',
		self::LINK_HASHES          => 'a materialised read of which paragraphs carry a per-language link destination',
		self::MEDIA_HASHES         => 'a materialised read of which image hashes carry a per-language replacement',
		self::GATE_GENERATION      => 'the generation the slot and link gates were rebuilt under: a token every slot or link write turns (Store\\TranslationMemory)',
		self::ROUTES_GEN           => 'the route cache generation counter',
		self::TERM_ROUTES_GEN      => 'the term-route cache generation counter',
		self::URL_BASES_RULES      => 'the signature of the default-language URL bases the rewrite rules were last flushed with (Routing\\DefaultBases)',
		self::SEAM_GEN             => 'the HTML seam memo\'s generation: replaced by every translation purge, so no memoized pass outlives a row it read (Seam\\PassMemo)',
		self::SERVING_GEN          => 'the OPcache serving pack\'s generation: replaced by every served translation, gate or membership write so compiled language files stay fresh (Store\\ServingPack)',
		self::SITESTRINGS_STAMP    => 'collection stamp: site strings already seen',
		self::LOOPS_STAMP          => 'collection stamp: loop strings already seen',
		self::OPTION_FIELD_HASHES  => 'collection stamp: option-page field hashes already seen',
		self::FIELD_LABEL_HASHES   => 'collection stamp: field labels already seen',
		self::CODE_STRINGS         => 'collection stamp: strings registered from code',
		self::WOO_ATTRIBUTE_LABELS => 'collection stamp: WooCommerce attribute labels (arrived without its purge, 2026-09-04)',
		self::BRICKS_FILTER_LABELS => 'collection stamp: Bricks filter-index labels',
		self::WOO_SETTINGS_TEXTS   => 'collection stamp: WooCommerce settings texts (email subjects, gateway titles)',
		self::WPML_IMPORT          => 'the last WPML import run: its id, the steps it ran, what each wrote and the WPML settings it read',
		self::WPML_BRIEF           => 'the last check of a WPML import, in the owner\'s words, and what the site was when it ran (Wpml\\Brief)',
		self::WPML_DELETE          => 'the WPML copies a kept import still has to delete, posts and term copies (Wpml\\Confirm): its own row, so a later run\'s row does not lose it; saved with autoload false, deleted when empty',
		self::WPML_LEFT            => 'whether WPML left something for the importer (its data, an open run or copies to delete): the importer is built only then or while WPML is active (Core\\WpmlCompat::importer())',
		self::WPML_BRIDGE          => 'whether the WPML API bridge answers WPML\'s filters and functions (off by default)',
		self::WPML_STRING_NAMES    => 'the strings WPML registered under a name, context => name => text, copied by the WPML import: the bridge answers a name with its registered text\'s translation (Compat\\WpmlBridge)',
		self::SWITCHER_KEEP_QUERY  => 'the query parameters the language switcher keeps when it points at this page in another language, the site owner\'s own configuration or WPML\'s, copied at the import (Frontend\\SwitcherQuery)',
		self::LIVE_TEXTS           => 'editor choice: the script texts and answer fields translated after the page is served, and the last failures (Live\\LiveTexts)',
		self::CODE_GROUPS          => 'collection stamp: strings registered from code under a group, group => hash (Frontend\\CodeStrings); never swept',
		self::CODE_BATCHES         => 'collection stamp: batch signatures registered via zero_lingua_register_texts(), autoloaded and bounded (Frontend\\CodeStrings)',
		self::USUAL_FORMATS        => 'the locale of the site and its usual date and time formats, read from its language pack; autoloaded, rebuilt when the locale changes (Frontend\\SiteFormats)',
		self::POST_ABSENT_ON       => 'what this site has restricted, as bits: zl_post_absent has rows, some object carries _zl_langs, _zl_written_in or _zl_lang_redirects — autoloaded so an unrestricted site reads nothing (Store\\PostAbsent)',
		self::ID_ALIASES_ON        => 'whether zl_id_aliases holds any retired WPML ids (0/1, autoloaded) so sites without aliases pay zero canonical_id queries (Store\\IdAliases)',
		self::DETECT_AUTO          => 'the written-language detector\'s automatic mode: 0 on every install, new or upgraded, until the owner turns it on; it only announces candidates for the role swap (Detect\\AutoMode)',
		self::DETECT_NOTICE        => 'the one-time notice offering automatic mode: the offer, the figures of the last scan and what the owner dismissed (Admin\\DetectAutoNotice)',
		self::DETECT_SCAN          => 'the written-language scan the owner launched: the kind it walks, its cursor and how many objects it judged; gone when it finishes (Detect\\Scan)',
		self::DETECT_PENDING       => 'the objects a save left for the scan once the request\'s detection budget was spent, as p:<id> / t:<id> (Detect\\SaveDetection, Detect\\Scan)',
		self::DETECT_AUTO_PENDING  => 'the automatic mode\'s role swaps a person\'s request heard and left for WP-cron, as p:<id> / t:<id> with the language and the verdict\'s fingerprint; gone once cron has swapped or dropped them (Detect\\RoleSwap)',
		self::SHOWN_SWEEP          => 'the walk that measures again what the loops of every page show: its id and the last post it measured; gone when it ends (Admin\\LoopShown::sweep())',
		self::SHOWN_PENDING        => 'the pages a request\'s writes named past what it measures, or a visitor\'s writes named, that hold a loop or rows, waiting for the walk\'s event; gone once measured (Admin\\LoopShown)',
		self::PRINTED_SWEEP        => 'cursor, counts and backoff of the background `_zl_printed` measure of unopened published pages (PrintedSweep\\PrintedSweep)',
		self::VERSION              => 'the plugin version last activated',
		self::DB_VERSION           => 'the schema version — also the migration\'s resume token',
		self::DB_MIGRATING         => 'the migration lock\'s fallback row before Core\\Lock (0.9.2): only a leftover now',
		self::SCHEMA_FAILED        => 'the schema check the last database update failed (an admin notice says the update did not finish); while it is set the update is retried only from an administrator\'s wp-admin page and from WP-cron (Core\\Upgrader)',
		self::OUTPUT_VERSION       => 'the served-output version the page cache was last purged for; an update that raises Core\\Upgrader::OUTPUT_VERSION purges it once, from an administrator\'s page or WP-cron, never WP-CLI (Core\\Upgrader)',
		self::MEMBERSHIP_PENDING   => 'the membership backfill queue a build before 0.13 armed with every version stamp; read as «arm a re-collect pass» (Core\\Upgrader)',
		self::MIGRATION_TRIES      => 'the update steps\' attempts under this plugin version, {v, tries: step => n}; at Core\\Upgrader::TRIES a step stops (a wp-admin notice) and the others go on; a new version or «Try again» starts them over (Core\\Upgrader)',
		self::CLAIM_SHAPE          => 'the claim shape the last re-collect pass ran under (Core\\Recollector)',
		self::RECOLLECT_CURSOR     => 'the re-collect batch cursor',
		self::RECOLLECT_ARMED      => 'the claim shape the pending re-collect pass was armed under — a pass caught in flight by a shape change restarts (Core\\Recollector)',
		self::RECOLLECT_STEP       => 'the re-collect pass\'s step record: the post a run is inside, and how far the pass is (Core\\Recollector)',
		self::RECOLLECT_SKIPPED    => 'the posts a re-collect pass could not collect (a thrown error, a request that died inside one), each collected on its next save (Core\\Recollector)',
		self::IDENTITY_NOTICE      => 'the identity re-key\'s wp-admin notice: texts set aside, rows that could not be moved, and the pair an administrator dismissed (Admin\\IdentityNotice)',
		self::SOURCE_ASK           => 'the source language a fresh install proposed, until an administrator answers the wp-admin notice (Source\\SourceAsk)',
		self::SETUP_PACKS          => 'WordPress\' language the setup card still owes: its pack, the WPLANG it found, its tries; gone when done, overruled, dismissed or the pack is there (Setup\\Packs)',
		self::RETRY                => 'the posts, terms and changed texts whose addresses a failed read left for a minute later, with their tries; gone when done (Core\\Retry)',
		self::TERM_ROUTES_CURSOR   => 'the last term the term-routes sweep reached, while it runs by tandas (Routing\\TermRoutesCollector::rebuildUntil)',
		self::SETUP                => 'the first-run setup of a fresh install: the card owed (the engine sleeps), then the first language until it is shown to visitors (Setup\\Setup)',
		self::FRESH_VER            => 'the plugin version recorded on fresh setup completion so the launcher skips the What is new card on that version (Setup\\Setup, Admin\\SettingsPage)',
		self::BUILDER_PROBE        => 'the builder probe: the Bricks/Etch and Zerø Lingua versions it last ran for, and each surface turned off because a builder symbol it stands on is gone (Builders\\Probe)',
		self::SAVED_BACK_ON        => 'whether zl_saved_back holds a finding: 1 or 0, autoloaded so wp-admin knows without a query whether to build its notice (SavedBack\\SavedBackNotice)',
		self::SAVED_BACK           => 'the latest texts saved as the original that are exactly a translation of what was there, and those someone said are right as they are; capped (Store\\SavedBack)',
		self::LANG_META_GONE       => 'recent per-language attachment or post references cleared when the target was deleted, shown until dismissed or replaced (LangMeta\\GoneNotice)',
		self::NOTICES              => 'the wp-admin notices an administrator dismissed, each with what it said then; forgotten when the notice has nothing to say (Admin\\Notice)',
		self::IDENTITY_REKEY       => 'the identity re-key\'s ledger: its scan cursor, and each row it could not move with its tries and reason — a row given up after its tries is named here — and the rollback probe\'s watermark, when the last completed scan began (Translate\\IdentityRekey)',
		self::IDENTITY_PROBE       => 'when the probe for rows a build without the re-collect pass wrote (a rollback and back) is next due (Core\\Recollector::probeIfDue)',
		self::KEYED_HOME           => 'the site\'s address (the stored `home` row) the rows were last keyed under, hex-encoded so a search-replace of the address does not rewrite it — a text that carries a URL carries it in its key (Translate\\HomeRekey)',
		self::HOME_REKEY           => 'the re-key after a change of the site\'s address: a digest of the old and new address, the cursor of its one scan and the posts it waits for — or, once a pass followed the move while posts still said the old address, those posts, which the probe watches (Translate\\HomeRekey)',
		self::MARKUP_ASIDE         => 'the one scan for approved translations that no longer fit their source\'s markup: when it began, its cursor, how many it set aside and put to draft, and whether it is done (Translate\\MarkupSetAside)',
		self::PARAGRAPH_TRASH_FILL => 'how far the fill of zl_paragraph_runs has walked the trash, under which claim shape, and the trashed post a run is inside; gone when the pass completes (Translate\\ParagraphPieces::fillTrash)',
		self::PARAGRAPH_CARRIED    => 'when the paragraph carry settled the past, `{v, at}` (Translate\\ParagraphCarry); an old `1` reads as not settled',
		self::SEAM_CARRIED         => 'when the seam carry settled (Translate\\SeamCarry): `{v, at, t, owed, locks, first}`, `at` by the database\'s clock and `t` by PHP\'s (a restored post trashed after it brings nothing of its past back); after it, a translation the HTML seam holds for a body\'s printed text is carried onto the post\'s own row only when it was written after `at` and after the post\'s own `_zl_seam_offered` (post meta) — except for the posts in `owed`, the ones the pass skipped, whose past is carried (as drafts) once and then struck off; a stamp without `locks` (0.9.0) owes the «serve the original» locks of the past, carried by the next pass; `first`, the first stamp\'s `at`, is where a restored post\'s later hand counts from',
		self::BRICKS_SPLIT         => 'the version of the one split of Bricks rich-text translations by paragraph (Bricks\\ParagraphSplit): set when the pass that ran it ended, so it never runs twice',
		self::PARAGRAPH_RUNS       => 'set when a re-collect pass has filled zl_paragraph_runs: until then which paragraph has a run is read off the trees (Store\\ParagraphRuns)',
		self::AI_QUEUE             => 'the AI work queue\'s runner state: done/skipped counts, the reason it stopped, the last strings it set aside (Core\\AiQueue)',
		self::AI_JOBS_ACTIVE       => 'whether any zl_ai_job_* row is queued: 1 or 0, autoloaded so wp-admin skips the wp_options LIKE scan when empty (Core\\AiQueueRows)',
		self::MIGRATION_PENDING    => 'the WPML import queue',
		self::WPML_IMPORTED        => 'how many strings the old one-click WPML importer brought in (0.9.1 and before); nothing reads it, kept so uninstall deletes the row',
		// WRITTEN BY NOBODY, ON PURPOSE. No Upgrader step writes it, but a site that
		// ran an early beta still HAS the row and uninstall's job is to leave that
		// database clean. An entry with no writer is the one direction that is correct
		// rather than stale.
		self::TERM_STRINGS_V1      => '0.6.0 beta-era sweep flag; nothing writes it any more, sites still carry it',
		// …and the same for the flags of the sweeps from before DB_VERSION 9, which
		// Migration::TABLE does not list.
		'zl_pruned_v1'                => 'the junk prune of the pre-filter collector, a sweep deleted by R8; nothing writes it any more, sites still carry it',
		'zl_review_migrated_v1'       => 'the review grandfather, a sweep deleted by R8; nothing writes it any more, sites still carry it',
		'zl_automation_global_v1'     => 'the switch to global automation, a sweep deleted by R8; nothing writes it any more, sites still carry it',
		'zl_default_locale_region_v1' => 'the default locale\'s region repair, a sweep deleted by R8; nothing writes it any more, sites still carry it',
		// …and the corrected texts' index split: only development builds ever wrote its flag.
		'zl_text_index_v2'            => 'the corrected texts\' index split, a sweep deleted 03-10; nothing writes it any more, sites still carry it',
		// …and the pre-0.12 sweeps retired by the 1.0 upgrade floor (DB_VERSION 18), kept here so uninstall purges them.
		'zl_sources_backfilled_v1' => 'pre-0.12 source backfill sweep, retired in 1.0; nothing writes it any more, sites still carry it',
		'zl_admin_label_titles_v1' => 'pre-0.12 admin-label title purge, retired in 1.0; nothing writes it any more, sites still carry it',
		'zl_field_sources_v1'      => 'pre-0.12 storage field ownership backfill, retired in 1.0; nothing writes it any more, sites still carry it',
		'zl_machine_sealed_v1'     => 'pre-0.12 rule-1 machine verdict seal, retired in 1.0; nothing writes it any more, sites still carry it',
		'zl_machine_sealed_v2'     => 'the rule-2 machine verdict seal, before JSON was one (1.0.0-beta.4); nothing writes it any more, sites still carry it',
		'zl_seo_store_repair_v1'   => 'pre-0.12 SEO store repair pass, retired in 1.0; nothing writes it any more, sites still carry it',
	);

	/**
	 * Transients, deleted as the option pair WordPress stores them as
	 * (`_transient_<name>` and `_transient_timeout_<name>`) rather than through
	 * delete_transient(), which is not safe to call with the plugin unloaded.
	 *
	 * @var array<string,string>
	 */
	public const TRANSIENTS = array(
		self::LICENSE_STATE        => 'the licence state, bound to the URL it was validated for',
		self::MCP_CIMD_CACHE       => 'cached OAuth 2.1 Client ID Metadata Documents (CIMD), bounded 10-minute map (McpRemote\\OAuthStore)',
		self::UPDATE_INFO          => 'the last update-manifest payload',
		self::SITEMAP_XML          => 'the sitemap\'s state: how many posts and archives it pages, and the stamp every cached page must carry (Seo\\Sitemap)',
		self::ENGINE_PROBE         => 'the last engine-reachability failure cause',
		self::LANG_PROFILES        => 'the trigram profile of each language, learned from the site\'s own text for the written-language detector',
		self::SEAM_SEEN            => 'the HTML seam\'s candidate store — segments seen once on a source render, waiting for the second sighting that makes them a row',
		self::CORE_TRANSLATIONS_WAIT => 'the back-off marker after api.wordpress.org did not answer the region picker\'s translations list',
		self::PRUNE_CLAIMS         => 'what live containers claim, kept for the runs of one orphan prune pass (Core\\HistoryPrune)',
		self::WOO_SETTINGS_TEXTS   => 'one-hour cooldown between WooCommerce settings-text collection scans (Woo\\SettingsText)',
		self::UNDO                 => 'the bar\'s undo snapshots as one shared row, until D55 — nothing writes it now; a site updated inside a five-minute window still has it',
		'zl_shared_printed'        => 'the console\'s «shared texts»: what published pages print from elsewhere, once (Translate\\PrintedSet::SHARED)',
	);

	/**
	 * Transient STEMS whose suffix is a provider id.
	 *
	 * @var array<string,string>
	 */
	public const TRANSIENT_STEMS = array(
		self::AI_MODELS      => 'the model catalogue fetched from each provider (AI\\ModelCatalog)',
		self::AI_MODELS_WAIT  => 'the back-off marker after a failed catalogue fetch',
	);

	/**
	 * Transient stems whose suffix is unbounded (a page number), so uninstall sweeps both option rows
	 * (`_transient_<stem>…`, `_transient_timeout_<stem>…`) with an anchored LIKE.
	 *
	 * @var array<string,string>
	 */
	public const TRANSIENT_LIKE_STEMS = array(
		self::SITEMAP_PAGE => 'one cached sitemap file per page number, valid only under the stamp of the SITEMAP_XML state (Seo\\Sitemap)',
		self::SEAM_SWEEP_LEARNED => 'the plugin templates one sweep request printed, read back once by the sweep (Seam\\SweepRequest)',
	);

	/**
	 * Option-name stems swept by an ANCHORED LIKE, because the tail is unbounded.
	 *
	 * @var array<string,string>
	 */
	public const OPTION_STEMS = array(
		self::RATE_LIMIT => 'fixed-window rate-limit counters, one row per bucket/user/slot (Security\\RateLimit)',
		self::AI_JOB     => 'the AI work queue: one row per pending job — (hashes, lang) and the review ceiling (Core\\AiQueue)',
		self::AI_USAGE   => 'monthly AI usage per provider, one row per month, in the provider\'s unit (AI\\Usage)',
		self::SET_ASIDE  => 'the texts the identity re-key set aside instead of deleting, one row each, named by the key they lost under (Store\\TranslationMemory::storeSetAside)',
		self::UNDO_RUN   => 'the undo ledger: one head per run and one row per chunk, restorable for thirty minutes and swept when they close (Selector\\UndoLedger)',
		self::SWAP       => 'the role swap\'s proposal for one object, the D text of each unit with the document fingerprint it was made for (Detect\\SwapPlan)',
		self::TEXT_INDEX_STEM => 'one text domain\'s corrected texts: gettext context → msgid → languages, not autoloaded; the summary in zl_text_gate names the domains (Store\\TextIndex)',
		self::LOCK_ROW        => 'an install-wide lock held where MySQL gives no GET_LOCK, one row per lock, deleted on release (Core\\Lock)',
		self::TEXT_SCAN_STEM  => 'a scan of a theme\'s or plugin\'s code in progress: its files, a cursor and the texts found so far, gone when it finishes (Translate\\TextCatalog)',
		self::BLOCK_STYLES_STEM => 'core\'s per-block CSS cache for one locale\'s translated views, not autoloaded, primed with the render options (Frontend\\BlockStylesByLocale)',
		self::PRIME_LIST         => 'a translated page\'s prime list: the keys its last render looked up alone, one transient per page and language, expiring (Render\\PrimeList)',
		self::PRIME_LIST_TIMEOUT => 'the expiry row beside each prime list (Render\\PrimeList)',
	);

	/**
	 * Scheduled hooks to clear.
	 *
	 * @var array<string,string>
	 */
	public const EVENTS = array(
		self::REBUILD_ROUTES     => 'the deferred route rebuild',
		self::RETRY              => 'the addresses a failed read left for later, a minute apart while any is left (Core\\Retry)',
		self::PRUNE_CODE_STRINGS => 'the code-string retirement sweep',
		self::RECOLLECT          => 'the re-collect batch runner',
		self::AI_QUEUE_RUN       => 'the AI work queue runner (re-arms itself while jobs remain)',
		self::AI_QUEUE_WATCH     => 'the AI work queue after a step whose process died',
		self::SEAM_SWEEP_RUN     => 'the seam sweep\'s runs on WP-cron: a few posts each, a minute apart until the pass ends, then daily (Seam\\StaleSweep)',
		self::SEARCH_SIZE_RUN    => 'the daily measure of how much text a search reads in each language (Search\\SearchSize)',
		self::HISTORY_PRUNE_RUN  => 'the daily prune of the translations\' history and of the orphan source texts, a minute apart while a pass lasts (Core\\HistoryPrune)',
		self::VISITOR_RUN        => 'detects the language of new reviews and comments and queues their translation, a minute after a page collected them (Seam\\VisitorContent)',
		self::DETECT_SCAN_RUN    => 'the written-language scan runner (re-arms itself while a scan or a left object remains)',
		self::LICENSE_REVALIDATE => 'the licence check a page render left to the background when its cached state had expired (License\\License::knownStatus)',
		self::DETECT_AUTO_RUN    => 'the automatic mode\'s role swaps, run on WP-cron and not in the request that heard them (re-arms itself while one waits; Detect\\RoleSwap)',
		self::SHOWN_SWEEP_RUN    => 'the walk that measures again what the loops of every page show, and the queued pages, a batch of each per round for up to 20 s: armed when a loop preset, a Bricks global query, posts_per_page or the languages change, at activation (asleep, when the setup card is closed), or when a request leaves pages for it (re-arms itself while either lasts, and an administrator\'s page arms it again when it is gone; Admin\\LoopShown)',
		self::SETUP_PACKS        => 'WordPress\' language packs and its own language after the setup card, off the request that answered it, tried again 1, 4 and 16 minutes later (Setup\\Packs::run)',
		self::EXTENSION_PACKS    => 'the plugins\' and themes\' language packs, once, after a language\'s WordPress pack arrives (Lang\\LanguagePacks::extensions)',
		self::WPML_DELETE_RUN     => 'deletes, a batch per round, the WPML copies a kept import\'s close had set in the Trash and apart (re-arms itself while some are left; Wpml\\Confirm)',
		self::PRINTED_SWEEP_RUN   => 'measures published pages without `_zl_printed` in small WP-cron batches (PrintedSweep\\PrintedSweep)',
		self::SEARCH_FULLTEXT_RUN => 'builds or updates the optional FULLTEXT search index in WP-cron batches (Search\\FulltextIndex)',
	);

	/**
	 * Rows we write and deliberately do not delete. Empty, and drift-check pins it, so a first entry is a decision
	 * defended in review.
	 *
	 * @var array<string,string>
	 */
	public const KEEP = array();
}
