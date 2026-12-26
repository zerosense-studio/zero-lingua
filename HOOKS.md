# Zerø Lingua — public hooks + functions

The complete extension API. **This list is the contract**, and
`tests/drift-check.php` fails if the code grows or loses a hook without this file
moving in the same commit — so it cannot quietly drift the way the rest of the docs
did (a filter promised in `PANEL_PLAN.md` had been deleted commits earlier).

Every public hook lives in the single `zero_lingua/…` family (`add_filter( 'zero_lingua/…', … )`,
`add_action( 'zero_lingua/…', … )`). Public PHP helper functions keep the `zero_lingua_…()`
prefix (`zero_lingua_text()`, `zero_lingua_permalink()`, etc.).

---

## Functions

Three answer the question WordPress itself cannot answer for a snippet — *which
language is this request?* — one translates a string that lives in PHP rather
than in content, and a pair renders something in a language the request did not
ask for. Everything else a caller might reach for (localized permalinks,
hreflang, the switcher) is already produced by the plugin's own filters, so there
is no URL builder and no switcher helper. Adding an argument or a function later
is backward compatible; removing one is not, which is why this list grows slowly
and on demand.

```php
zero_lingua_current_language();     // 'de'  — never '' and never null
zero_lingua_is_default_language();  // bool  — is this the source language?
zero_lingua_languages();            // [ [ 'code'=>'de', 'name'=>'Deutsch',
                                    //     'locale'=>'de_DE', 'default'=>false ], … ]
zero_lingua_text( 'Read more' );    // 'Mehr erfahren' — a string that lives in PHP
zero_lingua_text( 'Read more', 'my-theme' );  // the same, registered under a group of yours (0.9)
zero_lingua_register_texts( array( 'Read more', 'Book now' ), 'my-theme' ); // declare a batch on init, O(1) when warm
zero_lingua_get_translation( $field, 'en' );  // stored translation or null — registers nothing
zero_lingua_get_translation( 'Pay now', 'ca', 'my-plugin' ); // …of a string registered under a group (0.9)
zero_lingua_permalink( $post_id, 'en' );      // the URL served in that language, or null
zero_lingua_default_language();               // 'es' — the site's default, whatever the request
zero_lingua_canonical_id( $id );              // the id that answers for a retired id (a merged copy)
zero_lingua_post_languages( $post_id );       // [ 'es', 'en' ] — the languages a post exists in
zero_lingua_post_title( $post_id, 'en' );     // the title served in that language, raw (0.9)
zero_lingua_post_search_text( $post_id, 'en' ); // the post's text as that language shows it, plain, for a search index (0.13)

zero_lingua_order_language( $order );         // 'en' — the language a WooCommerce order was placed in, or ''
zero_lingua_set_order_language( $order, 'ca' ); // put one on it and save
zero_lingua_set_order_language( $order, 'ca', false ); // …or leave the save to your own (0.9)
zero_lingua_order_item_name( $item );         // a line's name in the order's language, or in the one you name (0.9)
zero_lingua_switch_to_order( $order );        // render in the order's language… then zero_lingua_restore_language()

zero_lingua_switch_language( 'de' ); // render something in another language…
zero_lingua_restore_language();      // …and put the request back
```

Copy-pasteable, and **the `function_exists()` guard is not optional** — see
*When they are not there* below:

```php
add_action( 'wp_head', function () {
    if ( ! function_exists( 'zero_lingua_current_language' ) ) {
        return;
    }
    printf(
        '<script type="application/ld+json">%s</script>',
        wp_json_encode( array(
            '@context'   => 'https://schema.org',
            '@type'      => 'WebPage',
            'inLanguage' => zero_lingua_current_language(),
        ) )
    );
} );
```

### `zero_lingua_text()` — strings that live in PHP

Everything else the engine translates is *discovered*: blocks are parsed on save,
menus and terms and site identity are collected when they change. A string typed
into a template has no save hook behind it and does not exist until the page
renders, so this function is both halves at once — it registers the string the
first time it renders, and serves the approved translation from then on. WPML's
`icl_t()` fills the same niche; here there is nothing to register first, because
the text *is* the key.

```php
echo esc_html( zero_lingua_text( 'Read more' ) );
```

- **It appears in the panel after the page renders once.** Load the page, then
  translate it like any other string. It registers as **site-global** (it belongs
  to no post), so approving it takes the editor tier.
- **It never fails, it only declines to improve on your string.** The approved
  translation in the current language, or the string you passed — unchanged — for
  the default language, for a translation that does not exist yet, and for one
  still waiting for review. A draft translation does **not** serve: falling back
  to source is the product's central promise and a code string is not an
  exception to it.
- **Pass a literal, never a variable.** `zero_lingua_text( $product->name )` turns
  every product name that ever renders into a permanent row in the translation
  memory. A ceiling of 500 registered strings bounds the damage — past it strings
  still translate but stop being registered, and `WP_DEBUG` logs why. Content
  belongs in content, where the collectors already own it.
- **Inside a `<script>`, encode it as JavaScript:** `wp_json_encode( zero_lingua_text( 'Accept' ) )`.
  The translation bar lists a string printed only there under «hidden» (0.14), so a
  banner printed from PHP is translated from the page like any other text.
- **Not every string is language.** A URL, a number, a CSS class, `item.name` —
  the same judgement every other collector applies — comes back untouched and is
  never registered.
- **`null` is empty text.** `get_field()` answers `null` for an empty ACF field;
  passed straight through, that is `''` back and nothing registered — not a
  `TypeError` taking the template down (it was one before 0.8.0).
- **Escaping.** A translation can carry the inline markup its source carried,
  filtered through the same `wp_kses` allowlist as every other translation the
  plugin serves. Escape the result the way you would escape the source string:
  `esc_html()` for plain text, `wp_kses_post()` for markup.
- **The write is bounded.** Registered hashes live in one non-autoloaded option,
  read once per request; a page whose strings are all known and already seen
  today writes nothing, and new ones are flushed together on `shutdown`.
- **And there is a way out.** Delete the `zero_lingua_text()` call and nothing
  tells us — discovery at render time has no opposite — so the index records when
  each string was last printed (at day resolution) and a daily sweep retires the
  ones nothing has printed for **three months**. What it may actually delete is
  decided in SQL, and it can never take a string that carries a **translation**
  (that is somebody's work) or one that some **post's content also hashes to**
  (one row per text, shared by every producer). What is left is residue nothing
  points at — and even that is not a one-way door: print the string again and it
  registers again.
- **Under a group (0.9).** `zero_lingua_text( $text, $group )` registers the string under
  a name of yours — what WPML calls a string's context, and what code written for
  `icl_t()` carries. It is then a different string from the same words anywhere else:
  its translations belong to the group, never borrow the site's translation of the same
  words, and can exist in the site's **default language** too — a string registered in
  English on a site written in Spanish is served in Spanish there. They are written with
  `wp zero-lingua text set --group=<group>` (or imported from WPML) and served in any
  language the site has one in, the default included; everywhere else the text comes
  back as you passed it. A grouped string is registered once, is **never retired** by
  the sweep, and counts against the same ceiling of 500. Without a group (`''`, the
  default) nothing changes. Served from the same one-query-per-language load as the
  corrections below.

### `zero_lingua_register_texts()` — declare static PHP strings in bulk

When a plugin or theme declares its static strings up front on `init` or `admin_init`
(before rendering them, or for strings read later via `zero_lingua_get_translation()`),
calling `zero_lingua_text()` in a loop parses every string and triggers translation
lookups whose return value is discarded. `zero_lingua_register_texts()` registers a
batch without translating:

```php
add_action( 'init', static function (): void {
    zero_lingua_register_texts(
        array( 'Book now', 'Delivery time', 'Allergens' ),
        'my-plugin'
    );
} );
```

- **O(1) on warm requests.** The batch signature is cached in a bounded autoloaded option
  (`zl_code_batches`, cap 64); once registered, subsequent requests (including
  `admin-ajax.php`) verify one signature and return immediately with zero extraction,
  zero `TextGate` lookups and zero database queries.
- **Same registration semantics as `zero_lingua_text()`.** With a `$group`, strings are
  stamped `REGISTERED` and never retired by the sweep; without a group (`''`), they enter
  the code-string index and refresh their sighting every 30 days (well inside the 90-day
  grace period). Non-string and empty entries are ignored, and passing literals (never
  dynamic variables) still applies.

### Corrected texts of plugins and themes (gettext, 0.9)

What a plugin or theme prints through `__()`, `_x()`, `_n()` or `_nx()` comes from its
language pack. A site can **correct** any of those texts, per language — including the
language the site is written in: a Spanish shop that wants «Añadir a la cesta» where
WooCommerce's pack says «Añadir al carrito». A correction is identified by the text
domain, the gettext context (`''` for none) and the msgid exactly as the plugin passes
it; a plural stores its forms, the form for one first, and serves the one the domain's
loaded plural rule picks (`n != 1` when WordPress holds no translation file for it).

```bash
wp --user=1 zero-lingua text set es "Add to cart" "Añadir a la cesta" --domain=woocommerce
wp --user=1 zero-lingua text set es "%s item" --domain=woocommerce --forms='["%s artículo","%s artículos"]'
wp --user=1 zero-lingua text set es "Order" "Encargo" --domain=woocommerce --msgctxt=noun
```

- **What it costs.** Only the text domains with a correction are hooked
  (`gettext_{$domain}` and its three siblings — never the global `gettext` filter), so a
  domain nobody corrected costs nothing at all, not even a callback. In a corrected
  domain an uncorrected text costs one callback and one `isset`, and no query. The
  corrections of a language load in **one query**, the first time one of them is printed
  in a request. The index behind this is one autoloaded option, `zl_text_gate`, created
  empty the first time the plugin boots.
- **Where it is served.** The front end, REST and cron, in the language being served —
  and inside `zero_lingua_switch_language()` (or WordPress' own `switch_to_locale()`),
  so a WooCommerce email composed in the order's language carries that language's
  corrections. **Not in wp-admin** unless a language switch is in force: the admin
  screens are the administrator's. With or without a language pack.
- **As written.** A correction replaces what `__()` returns, as a `.mo` file's text
  would; the plugin escapes it the way it escapes its own text. Only an administrator
  (`manage_options`) writes one.
- **It never reaches the panel's translations.** A correction lives under its own
  context in the translation memory and is served only for that domain, context and
  msgid; a translation of the same words in the panel is not a correction of the plugin,
  and a correction is not a translation of the site's content.
- **Changing one purges the whole page cache** once, when the request ends: a correction
  is on every page that prints the plugin's text, and no post id can say which. It asks
  `zero_lingua/purge_all_handled` first, like every whole-cache purge (*Filters — cache
  purge*). `zero_lingua/translation_purge` does **not** fire for a correction — its post
  ids and hashes describe content, and a correction is not content — so an edge cache
  that listens only there should listen to `zero_lingua/purge_all_handled` as well.

### `zero_lingua_get_translation()` — look one up, write nothing

The read-only half of the pair. `zero_lingua_text()` is a *declaration* — it
registers what you pass, which is why it says to pass a literal and never a
variable. A server-side generator walking custom fields to build a PDF, a vCard,
a CSV or an email is exactly that forbidden loop, so it needs a *question*:

```php
$en = zero_lingua_get_translation( $field_value, 'en' ) ?? $field_value;
```

- **It registers nothing.** A string nobody collected simply has no answer. Safe
  to call in a loop over every field on a post.
- **It names its language**, so a document produced in a language the request is
  not in needs no `switch_language()` around it.
- **It answers in TEXT, not HTML.** `zero_lingua_text()` returns something bound
  for a template, so `&` comes back as `&amp;` — correct there and wrong in a PDF,
  where it prints literally. When the source carries no markup, this answers plain
  text. If you are writing into HTML, escape it yourself as you would any string.
- **`null`, never the source**, when there is nothing to say: an unknown string, a
  translation that does not exist or is still a draft, the default language, a
  language this site has not enabled, or a value that is not language at all.
  Returning the source would hide the difference between «translated to the same
  words» and «not translated», and the fallback is the caller's decision — which
  is what the `?? $field_value` above is for.
- **Approved only**, like every public read. A draft does not serve on the site and
  has no business appearing in a document either.
- **Under a group** (0.9, the third argument): the translation of a string
  registered with `zero_lingua_text( $text, $group )` — its group's own row, never
  the translation of the same words elsewhere — asked in any language without
  registering it, where `zero_lingua_switch_language()` + `zero_lingua_text()` +
  `zero_lingua_restore_language()` would register it. A grouped string can be
  corrected in the default language too, so there it answers the correction, and
  `null` when there is none. The WPML bridge answers `wpml_translate_single_string`
  in another language this way, with WPML's context as the group.
- **A `null` value is empty text** — what `get_field()` answers for an empty
  field — and has nothing to say: `null` back, like `''`, never a `TypeError`.
- **A regional code keeps its case**: `$lang` is sanitized with
  `Registry::sanitizeCode()`, the same case-preserving cleanup
  `zero_lingua_permalink()` uses — not `sanitize_key()`, which used to lowercase
  `es_MX` to `es_mx` and answer `null` for a language the site actually serves
  (fixed 2026-09-13, branch `deuda/medidas`).

**Why this returns `null` where `zero_lingua_text()` returns your string**, since
the two look like siblings that disagree: they are different KINDS of function, and
WordPress already draws the same line.

An **output** function stands in the render path. Something has to be printed, so
falling back to the source is the only sane answer — `zero_lingua_text()` does it,
and so does core's `__()`.

A **query** answers a question, and a query that cannot say «there is none» is
broken — `get_post()` returns `null`, `get_option()` returns `false`. This is a
query.

The practical half of the rule is which way a careless caller fails. Fall back to
the source and a generator ships the wrong language in a document that looks
perfectly fine, and nobody notices until a client reads it. Return `null` and the
field comes out empty — ugly, obvious, fixed the same day. The whole product
prefers the visible failure to the silent one, and this is that preference applied
to an API.

There is deliberately no `$fallback` argument: `?? $source` is shorter than passing
one, and PHP already owns that job.

### `zero_lingua_permalink()` — the URL a language serves, or `null`

`get_permalink()`'s translated twin, and the other question the same PDF/exposé
generator asks: not «what does this field say in English» but «what is this
machine's English URL». Before this existed the integrator read the routes table
directly — storage, free to change shape without notice; this is the contract.

```php
$en_url = zero_lingua_permalink( $post_id, 'en' );   // full URL, or null
```

- **What comes back is a URL the site actually SERVES**: the translated slug
  when one exists, otherwise the language's prefix over the source path — the
  router's same-slug fallback resolves that one, so both answers are visitable.
  Neither is the bare source URL disguised as a translation.
- **`null`, never the source**, when the post has no URL in that language: an
  unknown or not-**live** language (an offline language's URLs all redirect to
  the source — a document should not advertise URLs that bounce), the *default*
  language (its URL is `get_permalink()` — **except** under the
  prefixed-default switch, where the site serves it at `/en/…` and that URL is
  answered), a post nobody can view, a post that does not exist in that language
  (0.9 — see `zero_lingua_post_languages()`), a site without pretty permalinks. Query
  semantics, like `zero_lingua_get_translation()` — the fallback is yours:
  `?? get_permalink( $post_id )`.
- **One call, one lookup.** Each call resolves the route fresh; a generator
  looping a whole catalogue pays one route read per call unless a persistent
  object cache is standing behind it. Fine for a document; if you are exporting
  thousands, memoize on your side.
- **Context-free.** It never asks what language the request is in, so it answers
  the same from a template, `wp-admin`, `admin-ajax` or WP-CLI — the WHEN
  caveats of the current-language family do not apply. The `function_exists()`
  guard still does.

### `zero_lingua_canonical_id()` — the id that answers for a retired one

A site migrated from a plugin that kept one post per language (WPML) carries the ids of
copies that were merged into their original: in order lines, exports, old links, other
plugins' meta. Each merged copy is recorded as an alias of its original, and this answers
the canonical id — or `$id` itself when it was never retired. One indexed lookup, memoized
for the request, context-free (it answers the same in a template, wp-admin, cron or
WP-CLI).

```php
$product = wc_get_product( zero_lingua_canonical_id( $item->get_product_id() ) );
$area    = get_term( zero_lingua_canonical_id( $term_id, 'term' ) );
```

`$kind` is `post` (every post type, products, attachments, menu items) or `term` (every
taxonomy): two id sequences, and term 86 is not post 86. The same table sends an old
`?p=`, `?page_id=`, `?attachment_id=` or `?cat=` URL whose object is gone to its canonical
content with a 301, and turns `?add-to-cart=<retired product>` into the canonical product.
The equivalent of asking WPML's `wpml_object_id` for the original.

`zero_lingua_default_language()` answers the site's default language code, also
context-free — the equivalent of WPML's `wpml_default_language`.

### `zero_lingua_post_search_text()` — the text a search index of its own needs (0.13)

The site's own search (`WP_Query`: `?s=`, WooCommerce's product search, a Bricks or Etch loop,
REST `wp/v2/search`) already finds the text a visitor reads, in every language
(`Search\ServedSearch`). A plugin with its OWN index — SearchWP, Relevanssi, FiboSearch — builds
that index from `post_content` and never asks. This answers, for one post and one language, the
text that language shows, plain and one text per line: exactly what a visitor is served there
(never a draft, never the previous text once its own is approved), or, in the default language, the texts Zerø Lingua collected from the post (a
Bricks page keeps none in `post_content`). `''` for an id that is no post, a language not live,
or one the post is absent from. It does not ask who may read the post (an index decides that), registers nothing and is
context-free. One query per call.

```php
// In the filter your search plugin offers to add text to a post before it is indexed:
function my_index_text( string $content, int $post_id ): string {
    if ( ! function_exists( 'zero_lingua_post_search_text' ) ) {
        return $content;
    }
    foreach ( zero_lingua_languages() as $language ) {
        $content .= "\n" . zero_lingua_post_search_text( $post_id, $language['code'] );
    }
    return $content;
}
```

Such an index is not per language: a search finds the post by its text in any of them. Re-index
after approving translations; the index is the plugin's, not ours (`zero_lingua/translation_purge`
says which posts changed).

### `zero_lingua_post_languages()` — the languages a post exists in

A post exists in every language until its owner says otherwise: in the post's Zerø Lingua
box, **Languages → Only these** (the same control sits on a term's edit form and on each
menu item). A post imported from WPML where WPML had no copy in some language arrives
restricted the same way. This answers the codes of the site's **enabled** languages the
post exists in, in the order the admin arranged them — every enabled language for a post
nobody restricted, which is every post that predates 0.9.

```php
if ( function_exists( 'zero_lingua_post_languages' ) && ! in_array( 'en', zero_lingua_post_languages( $product_id ), true ) ) {
    return; // no English version of this product
}
```

What a restriction does, in a language left out: the post's URL answers a **301** to the
same content in the default language (or in the first live language it exists in, when the
default is left out too — filter `zero_lingua/unavailable_redirect`, below), and since 0.10 its
links in that language already point there, and the post
leaves that language's hreflang, sitemap, language switcher, archive and loop listings
(`WP_Query` on the front end, not one post asked by id), and menus — a menu item with no
languages of its own follows what it links to, and an item left out takes the items nested
under it. It also stops being owed work there: completeness, the AI queue and the set
verbs skip it (`not_in_language`, `docs/SELECTOR-CONTRACT.md`). The same box says which
language the text is **written in** (`_zl_written_in`; nothing means the default), and that
language is never owed a translation either (`written_in`).

A whole post type or taxonomy the owner keeps in the original (Settings → content, 1.0) owes nothing in
any language (`original_only`), and stays in every listing, menu and loop. `zero_lingua_post_languages()`
still answers every language: it is shown in all of them. Search engines get the original alone.

**Enabled, not live:** this says what the post IS; intersect with `zero_lingua_languages()`
for what the public sees today, or ask `zero_lingua_permalink()`, which answers `null` for
both reasons. A menu item is a post and answers its own set, never the one it inherits.
An id that is no post answers `[]`. Context-free.

**Nothing changes for a site that restricts nothing:** every reader asks one autoloaded
option first and stops there — no query, no clause in a listing, no callback on a menu.

### `zero_lingua_order_language()` — WooCommerce orders keep their language

Every order carries the language it was placed in (`_zl_language`), and the emails to the
buyer, the payment link and the order's documents follow it. Where it comes from:

- **the checkout** — the buyer's language, classic and block checkout alike (the block
  checkout's Store API call carries no language prefix, so the page sends its language in
  an `X-Zero-Lingua-Language` header, with the Referer as fallback);
- **at birth, for every other order** — wp-admin, the REST API, `wc_create_order()` — the
  site's default language (filter `zero_lingua/order_default_language`). An order from
  before this feature that is saved again is never stamped: «no language» keeps meaning
  «older than this»;
- **by hand** — a «Language» selector in the order's General column, and a «Set language:
  …» bulk action on the orders list (HPOS and legacy screens).

```php
if ( function_exists( 'zero_lingua_switch_to_order' ) && zero_lingua_switch_to_order( $order ) ) {
    try {
        $pdf = my_render_invoice( $order );   // titles, labels and gettext in the order's language
    } finally {
        zero_lingua_restore_language();
    }
}
```

For a document that only needs the NAMES — a kitchen sheet, a delivery note —
`zero_lingua_order_item_name( $item, $lang = null )` gives a line's name in the order's
language (or in `$lang`) as text, without a switch: the product title's translation, a
variation's «Parent - value, value» piece by piece, the product's title when the line
carries a WPML copy's (a line sold before the migration, 0.12; also in the site's own
language and for a variation), the stored name when
there is nothing better. And `zero_lingua_post_title( $post_id, $lang )` gives any post's title
as the site serves it in a language — raw, without `the_title`'s curly quotes and
`&#038;`, which `zero_lingua_switch_language()` + `get_the_title()` would add; an id the
WPML import retired answers for its canonical post; `null` for no post or a language
the site does not have. Neither registers anything.

`zero_lingua_set_order_language( $order, $lang )` refuses a language the site does not
serve. All three take an order object or an id, and are context-free. With a third
argument `false` (0.9) it sets the language on the order object and does not save it:
for code that writes it inside a save of its own, so the order is not saved twice —
pass the `WC_Order` you are about to save, never an id. Write the language through this
function rather than to its meta key: the key is storage, and the function checks the
language is one the site serves.

### Integrating another plugin's strings — the seam IS the answer

A form plugin's labels, placeholders, select options and validation messages —
or any plugin whose visible text lives in its own structures — do not need a
dedicated adapter inside Zerø Lingua. The public pair above is the integration
seam, and it is deliberately the same one our own collectors stand on:

```php
// At render, for each string the plugin is about to print:
echo esc_html( zero_lingua_text( $label ) );        // registers it AND translates it
// Or, walking stored values without registering anything:
$out = zero_lingua_get_translation( $value, $lang ) ?? $value;
```

The first render puts every string in the panel (site-global, editor tier to
approve); after that they translate like anything else. The rules that apply
are the ones already written on those two functions: pass what the visitor
reads (never a key or a variable-per-row loop into `zero_lingua_text()` —
that is what `get_translation()` is for), values that are not language come
back untouched, and everything served passes the same `wp_kses` allowlist as
every other translation.

This section exists as a decision, not a hint: asked whether specific form
plugins get one-by-one adapters, the answer is **the seam first** — an adapter
only if real demand outgrows it. A plugin author who wants deeper integration
(per-post ownership, drift detection) should write to us before building
around internals.

**WS Form is the adapter that earned itself** (2026-08-26): it was the named
case when this rule was written, and its demand outgrew the seam within a day
— so the rule worked as designed, in both directions. Zerø Lingua now ships
first-class WS Form support: enable **Zerø Lingua** in a form's Settings →
Translations tab and its labels, placeholders, help text, choices and on-page
messages are collected and served translated (built on WS Form's own
translation-plugin API, the same one Polylang and WPML consume — never on its
internals). A Redirect action's URL follows the visitor too: the page it names,
in the language they were reading (0.7.3). Default values are not translated
unless the form says so: they are submitted as data, so the same Translations tab
has a **Translate Default Values** checkbox, off on every form, for an owner who
wants a form's defaults collected and served in the page's language (0.9.1). Email
action content is deliberately not translated: mail is
`zero_lingua_switch_language()`'s territory. For every other plugin, the seam
above remains the answer.

### `zero_lingua_switch_language()` / `zero_lingua_restore_language()`

For rendering something that is not the current page: a transactional email in
the recipient's language, a feed, a PDF, an export.

```php
zero_lingua_switch_language( 'de' );
$subject = zero_lingua_text( 'Your order has shipped' );
$body    = apply_filters( 'the_content', $post->post_content );
zero_lingua_restore_language();
```

- **What moves:** everything the engine owns — the current language,
  `get_locale()`, block and title rendering, menus, term names, site identity,
  dynamic fields, `zero_lingua_text()`, and the language of the links generated
  in between. Block content included: the per-block swap normally arms at `wp`,
  which never fires in `wp-admin`, `admin-ajax.php`, cron or WP-CLI, so a switch
  arms it itself. (Without that, an email's subject and links came out translated
  and its body did not — measured through `admin-ajax.php`.)
- **It works in `wp-admin` and `admin-ajax.php`**, which normally translate
  nothing. An explicit switch is the one thing that overrides that, because that
  is where transactional mail is sent from. It does **not** make anything
  redirect: per-language visibility still governs public URLs only.
- **A language that is enabled but not live is accepted.** "Not live" is a rule
  about public URLs, not about what an author deliberately renders.
  An unknown or disabled code returns `false` and switches nothing.
- **You may not need this function at all.** A plugin that already calls
  WordPress' own `switch_to_locale()` — WooCommerce does, before composing an
  order email — is **followed automatically**: the engine moves with it and moves
  back on `restore_previous_locale()`. Content comes out translated with none of
  your code involved. Reach for `zero_lingua_switch_language()` when nobody
  switched. (Core refuses locales it has no language pack for, so the automatic
  path only fires where that pack is installed.)
- **`__()` may not follow.** Those are WordPress' own translations, and WordPress
  refuses to switch to a locale it has no language pack for — so on a site
  without the German pack your *content* comes out German and a theme's own
  `__( 'Read more' )` does not. Install the pack if you need gettext to follow.
  (WPML has the same limitation for the same reason: it also needs the `.mo`.)
  What **is** guaranteed is that `__()` never answers in some *third* language: if
  we cannot move WordPress to the language you asked for while it is parked on
  another one, we move it to the source language, where it falls back to the
  untranslated originals.
- **Always restore**, and prefer `try`/`finally` if what you render can throw. A
  switch left in force is not an error anyone sees — the rest of the request
  simply renders in the wrong language. With `WP_DEBUG` on, a switch that reaches
  the end of the request is logged. Switches nest and unwind innermost first; an
  unbalanced restore returns `false` rather than popping somebody else's.

### When to call them

Earlier than this used to say. `Router::primeLanguage()` reads the language off
the raw request URI synchronously from the plugin's **own** `plugins_loaded`
priority 20 (`Plugin::boot()`) — the same judgment `do_parse_request` confirms a
moment later, just run before WordPress gets there. Measured on a real
front-end `/es/…` request (2026-09-13, mu-plugin probe, branch `deuda/medidas`):
a `plugins_loaded` listener at priority 19 finds the function **undefined**
(`api.php` is `require`d inside `boot()`, so nothing before it exists yet — not
a wrong answer, a fatal error without `function_exists()`); one at priority 21
already reads `es`, and so do `init` and `wp`. So the only genuinely early
caller is a `plugins_loaded` listener at a priority below 20 (the default, 10,
included) — guard it with `function_exists()` as always. From `plugins_loaded`
priority 20 onward — `init`, `wp`, `template_redirect`, `wp_head` and every
later hook — the answer is already the resolved language.

`zero_lingua_current_language()` agrees with `get_locale()` by construction —
both are resolved from the one request context, so the code and the locale can
never describe different languages. That is the property
`tests/public-api-check.php` pins, on every enabled language, against the
`<html lang>` of a real HTTP response.

Precedence, when WordPress' own `switch_to_locale()` is in play: core's locale
switcher binds the `locale` filter *after* ours and therefore beats the language
derived from the URL — which is right, since an explicit switch is a deliberate
act. A `zero_lingua_switch_language()` is more specific still and is re-asserted
behind core's switcher, so at every level the two always name one language.
(That last part is not cosmetic: core refuses to switch to a locale it has no
language pack for, so a switch we cannot mirror into core would otherwise leave
`get_locale()` reporting an outer switch's language while the engine rendered the
inner one.)

### What each entry point answers

Measured, not assumed — `do_parse_request` only fires where WordPress parses a
URL:

| Entry point | `zero_lingua_current_language()` |
|---|---|
| Front end, translated URL (`/de/…`) | that language |
| Front end, default language at the root (`/…`) | the default language, `is_default` true |
| Front end, default language prefixed (`/en/…`, prefixed-default mode on) | the default language, `is_default` **true** — it is a question about the language, not the URL |
| REST under a prefix (`/de/wp-json/…`, `/de/?rest_route=…`) | that language — the prefix is parsed for REST too — **unless it is not live**, and then the default: an offline language has no REST surface, so the response really is the source language |
| REST unprefixed (`/wp-json/…`, `?rest_route=…`) | the default language — **unless a page of this site made the call**: then the language of that page, read from the `Referer`'s prefix when it names a live language and is not wp-admin or a builder (`?etch=magic`, `?bricks=run`) (`Routing\PageCallLanguage`; the answer carries `Vary: Referer`). Not for `bricks/v1` (its URL carries the prefix), the Store API (`wc/store`) or `zero-lingua/v1`, nor for a request carrying `X-Zero-Lingua-Language`. **`?lang=<code>`** on a read of `wp/v2` or `wc/store/v1/products` names the language itself and wins over both (see «The REST API by language», below) |
| `wp-admin` | the default language — `do_parse_request` never runs there, and the request URI carries no language prefix for `primeLanguage()` to read either |
| `admin-ajax.php` | the default language — same reason — **unless a page of this site made the call** (a «load more», a filter): then that page's language, from its `Referer`, as for REST above, and the engine translates the answer as it would the page |
| WP-CLI, cron | the default language — same reason |
| Front end, `plugins_loaded` **before** this plugin's own priority-20 boot | the function is **undefined** — `api.php` has not been `require`d yet, not "the default language" |
| Front end, `plugins_loaded` from priority 20 onward, `init`, or later | already the resolved language — `primeLanguage()` ran synchronously inside the priority-20 boot, well before `do_parse_request` |

A non-live language is the one asymmetry worth knowing: an editor previewing a
language that has not gone live yet **is** being served it, so
`zero_lingua_current_language()` names a language `zero_lingua_languages()` does
not list. That is honest in both directions.

### When they are not there

They are defined by the plugin, so they vanish when it is deactivated — hence
the `function_exists()` guard. They are **also** absent while WPML is active: the
engine is dormant then (no routing, no rendering, nothing ever sets the request
language), so answering would mean answering from our own registry about a page
WPML served — `/de/` would come back `en`, silently, inside markup whose whole
job is to declare the page's language. Absent is the only answer that cannot be
wrong, and it makes `function_exists()` mean exactly *"Zerø Lingua is the
language authority here"*. A site mid-migration can therefore write:

```php
if ( function_exists( 'zero_lingua_current_language' ) ) {
    $lang = zero_lingua_current_language();
} elseif ( function_exists( 'icl_get_current_language' ) ) {
    $lang = icl_get_current_language();   // still on WPML
} else {
    $lang = substr( get_locale(), 0, 2 );
}
```

They are loaded by `Plugin::boot()`, so they exist from `plugins_loaded`
priority 20 onward.

**A plugin that sets itself up earlier** — its features registered at `plugins_loaded`
10, the default — runs before them. Do not read `ZERO_LINGUA_VERSION` as «Zerø Lingua
is here»: it is defined whenever the plugin is active, also while WPML is active and
the API is paused. Either register your hooks unconditionally and ask
`function_exists()` inside each callback, when it runs, or set up the part that needs
Zerø Lingua on its own action (0.9), which fires once, at the end of the boot, only
when the functions exist:

```php
add_action( 'zero_lingua/loaded', function ( string $version ) {
    // zero_lingua_*() exist here, and Zerø Lingua is the language authority.
    add_action( 'woocommerce_checkout_order_created', 'my_copy_order_language' );
} );
```

It fires at `plugins_loaded` priority 20, so a callback added later than that (in a
theme's `functions.php`, at `init`) never runs: there, `function_exists()` is the
answer.

### `zero_lingua_languages()` — the return shape

A **list** (not a map keyed by code), in the order the admin arranged the
languages, containing only what the site actually **serves**: `live`, not merely
`enabled`. A language that is configured but not launched redirects every one of
its URLs to the source language and is already omitted from hreflang, the
sitemap and the switcher; listing it here would have callers advertising URLs
that bounce. A list rather than a map for the same reason — it answers *"what do
I loop over"*, never *"is `de` configured"*.

Five keys, a deliberate projection and **not** the stored language row (that row
is internal storage; publishing it would make the schema the contract):

| Key | Type | Why it is in the projection |
|---|---|---|
| `code` | string | The identifier the other two functions speak. |
| `name` | string | The language's own name for itself (`Deutsch`) — the only string fit to show a reader. |
| `locale` | string | The WordPress locale (`de_DE`), for `inLanguage`, `og:locale`. |
| `hreflang` | string | The code the site's hreflang, sitemap, switcher and `<html lang>` carry (0.9.2): the short code (`de`); with two live variants of one language, each with its region (`es-ES`, `es-MX`), and one of them — the default language when it is one, else the one live first — also announced under the short code, which this key does not carry; Chinese always with its region. |
| `default` | bool | The source language the site is authored in. |

Deliberately **not** included: the URL `prefix`. Handing it out invites
hand-built links, and those skip the filters that make a URL correct — they
would break the day the prefixed-default switch flips. WordPress' own link
functions are already localized; use them.

---

## The language switcher — one renderer, four doors, four designs

Not a hook: the switcher is placed, not filtered. It is listed here because the
options below are a contract, and because the four ways to place it are the same
renderer underneath — a shortcode, a block, a Bricks element and an Etch loop can
never disagree about what a switcher is.

```
[zero_lingua_switcher]                        the list, flags and names, current shown
[zero_lingua_switcher style="toggle"]         one control to the other language
[zero_lingua_switcher style="dropdown" hide_active="1"]
```

| Where | How the design is spelled |
|---|---|
| Shortcode | `style="list\|dropdown\|toggle\|floating"` |
| Block `zero-lingua/switcher` | the **Design** select in the inspector (attribute `design`) |
| Bricks element «Language switcher» | the **Design** select on the Content tab (setting `design`) |
| Etch | no option — loop `{options.zeroLingua.languages}` and design your own; `{options.zeroLingua.current}` outside the loop (*The page's language, as a condition*, below) |

The block and the Bricks element spell it `design` rather than `style` on
purpose: a block's `supports` **generate** a `style` attribute for colour,
spacing and typography, and Bricks calls its whole second tab «Style».

A switcher **built by hand** over Etch's loop needs only `href="{item.url}"`.
The served-links pass points every hand-written internal link at the same page
in the language being read — a link to the page on screen too: the logo, the
menu's current item (0.12.3). It leaves a link as written only when the `<a>`
says its language: `hreflang` or `lang`. An Etch loop over
`{options.zeroLingua.languages}` says it by itself: in what the loop prints, each
`<a>` to one of the list's URLs gets that language's `hreflang` unless it has
`hreflang` or `lang` already — however it was built (an element, a component
given the URL as a prop, a raw-html block, a condition); nothing is saved. Add
`hreflang="{item.hreflang}"` yourself where there is no such loop: an index
without one (`{options.zeroLingua.languages.0.url}`), a loop picked by `loopId`,
a switcher typed with fixed URLs, one a theme builds in PHP from
`zero_lingua_permalink()` or WPML's `wpml_active_languages` (`$l['url']`).
Without it, those links are localized like any other, so the source-language
one leads to the language on screen.

### The four designs

- **`list`** (the default) — every published language side by side, the current
  one marked. This is also the **fallback**: an unrecognised value draws the
  list rather than nothing, so a typo costs a plain switcher and not a hole in
  a header.
- **`dropdown`** — a native `<details>`/`<summary>`, with **no JavaScript**. The
  closed control names the current language; the open panel is the same list.
- **`toggle`** — one control that goes to the other language, for a site of two.
  **With three or more published languages it draws the list.** It does not
  refuse to render (furniture that vanishes when a third language is added is a
  bug found months later) and it does not cycle (a control whose destination
  changes on every click cannot be labelled). What counts is what is *published*:
  a third language that is not live leaves the toggle alone.
- **`floating`** — the list pinned to a corner of the window.

### The other three options

`show_flags`, `show_names` and `hide_active` (`showFlags` / `showNames` /
`hideActive` on the block, `hideFlags` / `hideNames` / `hideActive` on the Bricks
element, whose checkboxes store `true` or nothing). **There is no
`hide_current`** — hiding the current language is `hide_active`, and it has been
that at every door since the switcher shipped.

`hide_active` means one thing in every design: it decides what the **list**
holds. A dropdown whose panel should show only the other languages is
`hide_active="1"`; its summary still names the current one.

### The parameters it keeps (0.9)

A link in the switcher is the same page in another language, and by default it
carries no query string. A site whose pages are filtered by a parameter — an order
form by `?city=…`, a list by `?area=…` — names the parameters to keep in
**Settings → language switcher**, and every door's links carry the ones the
request has, as the request had them: `/pedido/?city=bcn` offers `/ca/comanda/?city=bcn`.
Only names (letters, digits, `_`, `-`), at most 20; a value that is an array is not
carried. Only the switcher: hreflang, the canonical and the sitemap name the page,
not one visitor's view of it. The WPML import copies WPML's own list
(`icl_lang_sel_copy_parameters`, without `lang`) when the site has none.

For anything else, every door's list passes through
`zero_lingua/switcher/items` (see *Filters — content*).

### The page's language, as a condition (0.9)

To show a block in one language only, outside any loop — where `item.current`
does not reach:

| Where | How |
|---|---|
| Etch | an **etch/condition** on `options.zeroLingua.current == "en"`. Beside the list, `{options.zeroLingua}` holds `current`, the code of the language the page is served in (`zero_lingua_current_language()`), and `default`, the site's source language (`zero_lingua_default_language()`), so `options.zeroLingua.current != options.zeroLingua.default` is «any translation». Both print too: `{options.zeroLingua.current}`. In the builder `current` is the default language — the builder's call for this data names no language (see *What each entry point answers*) — so it previews the source's branch, which is what it edits; the same on any request no URL named a language (wp-admin, cron). Etch builds its `options` once a request, at its first block, so `current` is the language in force THEN: it does not follow a `zero_lingua_switch_language()` later in the same request (an email or a PDF rendered from a page); a switched render asks `zero_lingua_current_language()` in PHP. |
| Bricks | the element's **Conditions** → *Zerø Lingua* → **Language**, *is* / *is not*, one of the enabled languages (live or not, so it can be set up before a language is published). Stored in the element's `_conditions` as `{ "key": "zero_lingua_language", "compare": "==", "value": "en" }`; a `value` that is a list of codes reads «any of them». The language is `zero_lingua_current_language()`, the prefix's on a Bricks AJAX call too. In the builder Bricks draws every element whatever its conditions, as it does for its own. |
| The block editor | nothing of ours: no condition, no block-visibility control. In PHP, `zero_lingua_current_language()` inside a `render_block` filter, or a visibility plugin that takes a callback. |
| PHP | `zero_lingua_current_language()`, `zero_lingua_is_default_language()`. |

**The condition chooses what a language SHOWS; it does not change what the text inside the
branch IS.** That text is the page's source-language text like any other: it is collected
(Etch and Bricks both read the stored page, every branch of it) and translated into every
language, the ones that never show it too — a missing string in each, and an AI job in each
where AI translates — and on `/en/` an English-only branch serves the memory's English for it
(its translation from the source), not the words as typed. So it fits a block, a badge, a link or a form written in the
source language and shown in some languages only. Text written directly in the target language
inside one page — a legal notice in English on a Spanish page — needs the class `zl-notranslate`
on each branch as well: *One page, a different text in each language*, below.

### What `floating` does not promise

It does **not** look for a theme's own fixed furniture and does not move out of
its way — a sticky footer, a cookie bar and a chat bubble all want that corner.
It reserves no space in the document either. Move ours instead:

```css
:root {
  --zl-switcher-float-inset: 1.5rem;  /* distance from both edges */
  --zl-switcher-float-z: 90;          /* stacking order */
}
/* …or put it in another corner entirely */
.zl-switcher-nav--floating { inset-block: 1rem auto; inset-inline: 1rem auto; }
```

`floating` is a **placement**, not a shape: on a two-language site it is still
the list. A floating single control is `toggle` plus two lines of CSS, which is
why there is no second axis of option for it:

```css
.zl-switcher-nav--toggle { position: fixed; inset-block-end: 1rem; inset-inline-end: 1rem; }
```

### Styling and accessibility

The stylesheet is deliberately low-specificity, with no `!important`, and exposes
its knobs as CSS variables — `--zl-switcher-*`, `--zl-flag-*` (including `--zl-flag-size`,
falling back to `--zl-flag-width`), `--zl-switcher-dd-*`, `--zl-switcher-float-*`.
Since 0.15, site-wide defaults (shape including `auto` by width, labels/flags, fixed-corner
placement, visual adjustments or custom CSS) live in *Settings → language switcher* and apply
automatically to bare `[zero_lingua_switcher]` shortcodes, blocks, Bricks elements, and
Elementor widgets, while explicit shortcode/legacy attributes continue to override per placement.
It is a base (`assets/frontend.css`)
plus one sheet per design (`assets/frontend-<design>.css`), and the files document
each variable. A page never links them: it gets the base plus the design it draws,
minified, **inline** (`<style id="zl-frontend-inline-css">`, and
`zl-frontend-<design>` beside it) — so a switcher costs well under 2 KB and no
request. Override the rules from your own stylesheet as before. The markup a
design produces is:

```html
<nav class="zl-switcher-nav zl-switcher-nav--list" aria-label="Language">
  <ul class="zl-switcher">
    <li class="zl-switcher__item is-current"><a href="…" hreflang="en" lang="en" aria-current="true">English</a></li>
    …
  </ul>
</nav>
```

The class on the `<nav>` carries the design that was **drawn**, not the one that
was asked for — so a `toggle` that fell back reads as `--list` in the page. Three
things are guaranteed of every design: the group is labelled, the current
language is `aria-current="true"`, and **no link is ever left without an
accessible name** — with `show_names="0"` the flag's `alt` becomes the language's
own name, and with both flags and names off the name comes back as text.

An **offline** language is never offered by any design (`Registry::isLive()` —
the same rule that governs hreflang and the sitemap), and a switcher with nothing
to offer renders **nothing at all**, never an empty list.

---

## One page, a different text in each language (0.9)

Not a hook either: a recipe. When one part of a page must say something of its own
in each language — a legal notice whose English is its own text and not a
translation of the German — keep ONE page and give that part one **branch per
language**:

1. a **condition on the page's language** around each branch, so each language
   shows only its own (*The page's language, as a condition*);
2. the class **`zl-notranslate`** on each branch's element, so nothing in it is
   collected as the page's text, counted as work owed, sent to a model or served
   translated by Zerø Lingua.

Both halves are needed. Without the condition, every language shows every branch.
Without the class, each branch is the page's source text like any other: it
is collected, it keeps the page from reading «translated», and the English branch is
machine-translated into English as if it were German.

The class takes the element **and everything inside it**, wherever it sits among
the element's classes (a whole name, written in lower case, as CSS matches it):
the collectors, the counts, the served page, the Etch paragraph carry and the role
swap all leave the branch alone, in Etch, the block editor and Bricks, and so does
the HTML seam. `lang="en"` beside it on the English branch is good practice
(screen readers, search engines); we do not need it.

**`zl-notranslate` or `translate="no"`?** Zerø Lingua reads three marks alike:
its own class `zl-notranslate`, the standard attribute `translate="no"` and the
`notranslate` class, Google's name for the same thing. The difference is who else
reads them. `translate="no"` is HTML's own attribute, and machine translators
honour it, **the visitor's browser too**; Google's translator honours the
`notranslate` class as well, so Chrome's «Translate this page» leaves an element
with either as it is. A branch is written in the language its page
shows, so a visitor who reads `/en/` and has the browser translate it into French
should get the branch in French with the rest — only the plugin's class allows
that, because no browser knows it. Use `translate="no"` for text that **no**
translator should touch, in any language: a brand or product name, code, a
command. (Since 0.9 the block trees honour all three; the HTML seam always read
`translate="no"` and `notranslate`.)

| Where | The condition | `zl-notranslate` |
|---|---|---|
| Etch | an **etch/condition** on `options.zeroLingua.current == "en"`, written **without braces**: `{options.zeroLingua.current} == "en"` is false in every language (Etch resolves a braced operand to null there), so its branch never shows. | the class `zl-notranslate` on the element that holds the branch. (`translate="no"`: the attribute `translate` = `no` there, or the class `notranslate`.) |
| Bricks | the element's **Conditions** → *Zerø Lingua* → **Language**, *is* the branch's language | `zl-notranslate` typed into **Style → CSS → CSS classes**. A **global class** named `zl-notranslate` (or `notranslate`) does **not** work: the class picker stores ids, and reading the names would cost every translated page a pass over the site's whole list of global classes. (`translate="no"`: **Style → Attributes**, name `translate`, value `no`.) |
| The block editor | nothing of ours (no condition, no block-visibility control) | **Advanced → Additional CSS class(es)**: `zl-notranslate` on the group that holds the branch |

**A classic menu item** (Appearance → Menus) takes the class too (since 0.9.1): type
`zl-notranslate` into its **CSS Classes** field (shown from *Screen Options* → *CSS
Classes*), and its label — and the label of every item under it, which WordPress
prints inside the same `<li>` — is neither the menu's text nor served translated,
whether the label is typed into the item or taken from the page, post or category
it links to (WordPress' default, which reads that object's title through filters
that translate it). `notranslate` there does the same. A menu built in the block editor (a Navigation
block) is blocks: the class goes in the link's **Additional CSS class(es)**.

**In the block editor, until there is a condition**, both branches show in every
language, so the recipe does not apply there. For a text typed in the editor that
must never be machine-translated, the interim is the per-text **«Don't
translate»** checkbox on the translation bar: that text is served as written in
every language and leaves the counts. It is one text at a time, and it belongs to the sentence, not the page:
another page that shows the same words is served them as written too.

What `translate="no"` does not reach, and the two classes with it:

- **Text that comes into the branch from outside the page** keeps its own
  translations: a component's or a synced pattern's own text (a Bricks
  component, a template element), a loop's data, a dynamic field, a post's body
  or generated excerpt that a block template prints there (`core/post-content`,
  `core/post-excerpt`), and a post's body that **Etch** prints there through a
  raw-html block (`{item.content}`, `{this.content}`), in a card written in the
  branch or in an Etch component alike — and since 0.9.1 also when the raw-html
  wraps the expression in other markup (`<h3>…</h3>{item.content}`): in a branch the
  body is found inside what the raw-html prints and keeps its own translations, like
  the card's loop title and fields (outside a branch such a card is not a body to the
  render, see `zero_lingua/translate_core_blocks`, and the HTML seam serves it, as
  before). An Etch component's own text includes
  the defaults of the properties the instance leaves empty; what the instance
  itself sets is the page's, and is served as written, and so is the text a
  raw-html block in the branch holds itself, **block markup typed into that text**
  included (`<!-- wp:paragraph -->`; since 0.9.1): Etch parses it afresh when it
  renders, and each block it parses out of the literal is served as written, with
  what is under it, its shortcodes run once. Only a block **without attributes**
  renders that way at all: Etch reads every `{…}` in a raw-html's text as an
  expression, a block's JSON attributes included, so `<!-- wp:etch/text
  {"content":…} /-->` typed there comes out as a broken comment, not a block. And
  an Etch install translates WordPress' blocks only when set to translate them
  everywhere. On such a site, a raw-html that types block markup AND prints an
  expression that reads data (`{item.content}`) is the one left as before: there
  nothing tells the post's body from the typed blocks, so a block of it is served
  translated where its sentence has a translation. Writing the branch's blocks as
  blocks is still the plain way.
  A **Bricks** component follows its own
  translations whole, what the instance sets included: Bricks writes the
  instance's values into the component before we see them, where they cannot be
  told from its defaults. A value typed there in the branch's language stays as
  typed unless the same sentence is the source text of something else on the
  site. So a text that must stay as written in one language is written in that
  language's branch, not brought in from another post.
- **A Bricks query loop inside a component instance, on its next pages** (load
  more, infinite scroll, a query filter): Bricks renders only the loop for them,
  and for a loop of a component the elements above it are the component's, so a
  branch around the instance is not read there. Put the class (or `translate` =
  `no`) on the loop's own element (or inside it). A loop written on the page itself
  reads the branch around it on every page (since 0.9.1): for a next page the
  plugin reads the page's stored tree for that loop, once per answer.

**A mark around a few words inside a sentence** (`<span translate="no">Zerø
Lingua</span>`, or either class on that span; since 0.9.1) does not cut the
sentence: it stays one text, collected, counted and translated whole, so a
translator meets the whole sentence. What is served keeps the marked words exactly
as the source writes them, whatever the translation put there — in a paragraph
block, a classic body, a Bricks rich text and a composed Etch paragraph alike, and
the role swap writes them that way into the document when the site changes its
source language. A person who clears the mark on its chip in a translation decides
for that language. The served span keeps its `translate="no"` too, so the visitor's
browser translation leaves those words alone on a translated page as on the source:
the sanitizer every served translation passes (`zero_lingua/translation_allowed_html`)
lets the attribute through on every tag it allows, which WordPress' own list does not.

**The WPML import** (since 0.9.1) reads the three marks as the collectors do: an
element that says one, and everything under it, gives the plan no text to pair with
the WPML copy, in a block body and in a Bricks tree, on either side.

**A body written without blocks** (the classic editor, a WooCommerce product
description; since 0.9.1): a block-level element in it with `translate="no"`,
`notranslate` or `zl-notranslate` — a `<div>`, a `<p>`, an `<li>`, a `<table>`… —
is out with everything inside it, as the seam reads it on the page: not collected,
not counted, served as written. A mark on an inline element inside a sentence
(`<span translate="no">`) leaves the sentence one text, as in a paragraph block.
The **excerpt WordPress generates** from such a body (no excerpt typed into the
post) is the exception: `wp_trim_excerpt()` strips the tags before it cuts, so the
mark is gone and the marked words are part of that summary, which is collected and
translated whole as the post's excerpt. Type the excerpt by hand when the marked
words must stay as written in it too.


## Filters — configuration

| Hook | Args | Default | What it changes |
|---|---|---|---|
| `zero_lingua/license_server` | `string $url` | SureCart API base | Point the licensing client at a sandbox. Test mode only. |
| `zero_lingua/license_worker` | `string $url` | `ZERO_LINGUA_LICENSE_WORKER` (`''`) | Our own licence server (`deploy/updates-worker/licenses.js`), the 1.0 way of selling. Empty ⇒ licensing stays on SureCart, as today. Set ⇒ activate, validate and deactivate go there and only there, with the same outage rule (the last confirmed state survives a failure) and the same encrypted key. |
| `zero_lingua/license_connect_url` | `string $url`, `string $site_url` | `{portal}/license/connect?...` | Override the 1-click «Connect license» portal URL built by `License\LicenseConnect` (1.0), which sends the administrator to confirm or select their licence with a single-use state token and `return_url` callback. |
| `zero_lingua/license_pubkey` | `string $key` | `ZERO_LINGUA_LICENSE_PUBKEY` | base64 Ed25519 public key the licence server's answers are verified with: its own pair, not the update key. Empty with the server set ⇒ licensing reads as unconfigured (AI locked); an answer with a bad signature or another request's nonce is ignored like an outage. |
| `zero_lingua/surecart_token` | `string $token` | `ZERO_LINGUA_SURECART_TOKEN` | The public store token. Empty ⇒ AI generation stays locked (fail-closed). |
| `zero_lingua/ai_unlocked` | `bool $unlocked`, `License $license` | licence state | **The single AI gate**, and the one hook that overrides monetisation — so it is the one to audit if AI is unexpectedly available. **Source tree only:** `bin/build.sh` strips it (and `ZERO_LINGUA_UNLOCK_AI`) out of `License::unlocked()` in the shipped copy, so this filter does not exist in a distributed build. Dev/CI/e2e use it; customers cannot. |
| `zero_lingua/update_manifest` | `string $url` | `ZERO_LINGUA_UPDATE_MANIFEST` | Self-hosted update manifest URL. The package host is pinned to **this** URL's host, so changing it also changes what downloads are accepted. |
| `zero_lingua/update_pubkey` | `string $key` | `ZERO_LINGUA_UPDATE_PUBKEY` | base64 Ed25519 public key. **Empty ⇒ every update is refused** — not "skipped". See `docs/LICENSING.md`. |
| `zero_lingua/update_stats` | `bool $on` | `ZERO_LINGUA_UPDATE_STATS` when defined, else the switch in Settings → license & privacy (`true`) | Whether the update check takes part in the anonymous active-install count. On, the request adds `?v=<plugin version>&php=<major.minor>` and the update server keeps a hash of the site under a key discarded at the end of each day (never the URL, never the IP). `false` sends `stats=off` **and a bare `WordPress` user agent** (on the manifest fetch and the package download), so neither the address nor a version travels and the server records nothing. **Updates are unaffected either way.** README → *Privacy* has the full disclosure. |
| `zero_lingua/import_max_bytes` | `int $bytes` | 8 MiB | Import size ceiling, enforced *before* parsing (a memory-exhaustion bound, not a UX limit). |
| `zero_lingua/batch_hash_cap` | `int $cap` | **no ceiling** | **A ceiling on ONE translate action, and only when you filter it** (0.8.0, the selector — `docs/SELECTOR-CONTRACT.md`). When filtered, a run of `/set/translate` (the first request and every continuation of its cursor), or a queued selector job (one per language), sends at most `$cap` strings to the engine and then stops and says so: `stopped.reason = hash_cap`, no cursor to continue — the next click starts a new action with a new count. The dry-run reports it as `cap`. **Unfiltered there is no ceiling:** the action runs to the end of its set, a chunk at a time (the chunk is internal). Asked with `has_filter( 'zero_lingua/batch_hash_cap' )`. |
| `zero_lingua/ai_batch` | `bool $on` | the switch in Settings → AI (`false`) | **Anthropic's Message Batches API for the work queue** (0.9, §10): the unattended queue (`Core\AiQueue`) submits its bulk work as a Message Batch — half the price, results in hours — instead of one live call per chunk, and polls it from the cron run it already had. **Claude only**: there is no equivalent on the other three engines and the client refuses out loud rather than quietly billing a live call at full price. **Interactive translation NEVER goes this way**, whatever this filter says — an answer that arrives tomorrow is not an answer to somebody waiting on a modal. **A paragraph with marks DOES:** since an Etch paragraph became one row, a sentence carrying a link or a bold is sent on this path as marks, exactly as the live path sends them; the landing rebuilds the HTML from the source's own tags, and a result that lost a mark is refused by the same gate. ⚠️ **It trades latency for price, so turn it on where that trade is real:** on a small site the same work finishes in minutes the live way, and the saving is half of very little. The trigger it was built for is a site of tens of thousands of strings, or a client asking what a bulk run costs. What it changes for a person watching: the panel's queue reads «queued» for hours rather than draining steadily. One batch per job; a request Anthropic reports as `errored`, `canceled` or `expired`, and a batch that has not delivered in **24 hours** (the API's own expiry, unbilled), go back to the normal one-call-at-a-time path on their own. Every landed translation passes the same validation gate as a live one, and its tokens are recorded on the same monthly meter — which is in tokens, so the halved price shows up on the invoice, not in the counter. **A batch never commits more than the month has left:** with a cap set, requests are sent only while their summed worst case (the request's bytes plus its `max_tokens`) fits what the cap still allows; what does not fit waits for the batch to land and then goes the normal way, one call at a time, each call checked against the cap. |
| `zero_lingua/unavailable_redirect` | `?string $url`, `int $id`, `string $kind`, `string $lang`, `string $landing` | the same content in `$landing`, the query string kept | Where a request for a post (`$kind` = `post`) or a term archive (`term`) is sent, with a **301**, when it asks for a language `$lang` the object does not exist in (0.9, `zero_lingua_post_languages()`). `$landing` is the default language when the object exists there, else the first live language it exists in; `$url` is `null` when no URL could be built. Return another URL to send it elsewhere, or `''` to answer the request as if nothing were restricted. Only GET and HEAD are redirected; the page cache can keep the 301, so a change here wants a purge. **Since 0.10 it also decides where the links to that object point** in `$lang` (a permalink, a term link, an href written in content): the link and the 301 lead to the same place, and `''` leaves the link as it was. |
| `zero_lingua/order_default_language` | `string $lang`, `WC_Order $order` | the site's default language | The language an order is born with when nothing else named one (0.9): an order created in wp-admin, over the REST API or by `wc_create_order()`. Asked only for an order being saved for the first time or still a draft, never for a placed order saved again. A code the site does not serve falls back to the default. The checkout's own stamp (the buyer's language) comes first and is not filtered here. |
| `zero_lingua/setup_done` | `bool $done` | `false` | **Close the first-run setup without its screen** (0.13): a fresh install sleeps — nothing collected, served or armed — until its owner answers the setup card in wp-admin (`src/Setup`); `true` closes it as «Skip for now» does, with the source language the install proposed and no other. Asked at `plugins_loaded`, so add it from a plugin or a must-use plugin (a theme loads too late). A site that upgraded never sees the card. To choose the languages too, use `wp zero-lingua setup`. |
| `zero_lingua/role_swap_available` | `bool $available`, `string $kind`, `int $id`, `string $lang` | `false` | Whether the written-language surfaces (0.9, the post box, the term form and the panel's **Written language** scope) offer **«Switch to ‹default› and keep ‹L› as a translation»** for this object. `$kind` is `p` for a post of any type and `t` for a term; `$lang` is the site's code for the language the text reads as. Asked when the notice is drawn and again when the button is pressed, so a swap that stopped being possible in between is refused. In the panel it is asked when a person OPENS one row, never once per row of a list: the answer builds a plan for the object, which is far too expensive to pay thirty times for a page nobody has pressed. The role-swap lane answers it; with nothing answering `true` the notice offers «Publish it only in ‹L›» and «It is in ‹default›» alone. Only `true` counts — a truthy value that is not the boolean does not. |
| `zero_lingua/reviewer_post_types` | `string[] $types` | the types ticked in Settings → automation → «translation reviewers» (every public type until the owner unticks one) | **The post types a translation reviewer works on** (0.12), filtered on top of the owner's setting. A user with the `zero_lingua_translate` capability and without `edit_posts` — the role «Translation reviewer» (`zero_lingua_reviewer`: `read` + that capability) — gets the bar only on a single post of these types that they may read (`read_post`: not private without `read_private_*`, not someone else's draft) and that has no password; there they save, lock, undo, approve and set the translated slug of that post's own texts. Never its source, never `/resync`, never a site-wide text (menus, terms, strings, loops, the site's name: `edit_posts`), never «remove from memory», the «Written language» scope, settings or the glossary (`manage_options`). Generating with AI asks `zero_lingua_translate_ai` apart (or `edit_posts`). Giving `zero_lingua_translate` to a role WITH `edit_posts` makes it a reviewer of others' posts of these types too. Asked on every check, so a change takes effect at once. |
| `zero_lingua/search_limit` | `int $bytes`, `string $lang` (`''` the default language's source texts) | 4 MB a language, 10 MB the source | **How much text a search may read** (0.13, `Search\SearchSize`). A search's cost is its `LIKE` over one language's served text (in the default, the texts collected), so their bytes are measured once a day on WP-cron (`zl_search_size`, autoloaded) and a search compares, never counts. Past the limit that language's search is exactly core's — by the original text, as before — and the Plugins screen says so under Zerø Lingua's row. The defaults keep three words within ~230 ms more on MySQL 8.0/8.4 and MariaDB 11.8 (measured at the limit). Raise it on a fast database server; it never goes under 1 MB, so a mistaken `0` does not turn search off. |
| `zero_lingua/search_source` | `bool $on`, `WP_Query $query` | `true` on the visitor's side, `false` under WP-CLI and cron | **The default language's search of what Zerø Lingua collected** (0.13, `Search\ServedSearch`): in the site's own language each search term also matches the texts collected from the post that `post_content` does not hold — a Bricks tree, fields, the SEO title and description, the HTML seam's rows. That includes a Bricks element shown only under a condition (signed-in users, a role): an anonymous search can tell that the page holds the word. Return `false` to search `post_content` alone, as core does. wp-admin and a REST call from wp-admin never get it, whatever this says. A language other than the default always searches the text it serves. |
| `zero_lingua/rate_window` | `int $seconds`, `string $bucket` | 300 | Rate-limit window. Buckets: `ai`, `write`, `mcp`, `settings`. |
| `zero_lingua/rate_ceiling` | `int $max`, `string $bucket` | `ai` 60, `write` 600, `mcp` 300, `settings` 30 | Requests per window per user. **0 disables that bucket** — do not do this on a multi-author site. |
| `zero_lingua/sitemap_ttl` | `int $seconds` | class default (one hour) | Translated-sitemap cache lifetime — of the sitemap's state (its counts and the stamp its pages carry) and of each cached page. A page never outlives the state it was built under: when the state expires, every page is rebuilt on its next request. |
| `zero_lingua/sitemap_max_urls` | `int $max` | `1000` | **How many `<url>` entries one sitemap file carries** (since 2026-09-28, the sitemap is paged). A file holds `floor( $max / live languages )` resources (a post, a post type archive or, since 0.9.2, a term archive), each printing one `<url>` per live language, so no file exceeds `$max` entries — except when `$max` is below the number of live languages, where a file still holds one resource. While the whole site fits in one file, `/zero-lingua-sitemap.xml` is that one `<urlset>`, exactly as before paging; past it, `/zero-lingua-sitemap.xml` becomes a `<sitemapindex>` of `/zero-lingua-sitemap-1.xml` … `-N.xml` (ascending post ID, then the post type archives, then the term archives by ascending term ID; a page may hold fewer when a term is noindex), and a page past the last answers 404. Why 1,000 and not core's 2,000: each entry carries its whole alternate cluster, ~530 bytes with three languages (measured on a clone of the dev site), so 1,000 entries is a ~0.5 MB file — under Memcached's 1 MB item limit up to about six languages. Raise it on a site with few languages and no such cache; the protocol's own ceiling is 50,000. Read when the sitemap's state is built, so a change takes effect at the next bust or `zero_lingua/sitemap_ttl` expiry. |
| `zero_lingua/sitemap_include` | `bool $include`, `int $post_id` | `true` unless the post is **noindex** (`Seo\Indexable`, 0.9.1): marked so by the active SEO plugin on the post (per-post meta: Yoast, Rank Math, Slim SEO, SEOPress) or on its whole type (Slim SEO's settings; the other plugins' type switches are not read), or one of WooCommerce's cart, checkout and account pages, which WooCommerce marks noindex itself | Whether a post's URLs — every language's `<loc>` and its alternates — are listed in the translated sitemap. The default keeps the sitemap and the robots meta from contradicting each other («submitted but noindex», once per language). Since 0.9.1 the sitemap walks only the post types core's own sitemap lists (public, viewable, through `wp_sitemaps_post_types` — so Bricks templates and Elementor's library stay out), minus the types the SEO plugin marks noindex, and nothing while Settings → Reading asks search engines away; a page whose robots meta says noindex prints no hreflang either. Return `false` to exclude what carries no noindex and still is not a page: a one-off URL, or a type-level switch of an SEO plugin whose settings are not read (Yoast, Rank Math, SEOPress). The XML is transient-cached, one row per sitemap page — a programmatic exclusion (this filter) still waits for the next `save_post` / language / route change, or the `zero_lingua/sitemap_ttl` window, since there is no write to hang a bust on. **A noindex flip written straight to meta** (WP-CLI, an importer, a bulk tool that skips `save_post`) busts it immediately too, since 2026-09-13 (branch `deuda/medidas`): `added_post_meta` / `updated_post_meta` / `deleted_post_meta`, scoped to the ONE meta key each active `SeoPlugin` descriptor's `isNoindex()` reads (`SeoPlugin::$noindexMetaKey` — `_yoast_wpseo_meta-robots-noindex`, `rank_math_robots`, `slim_seo`, `_seopress_robots_index`, `_bricks_page_settings`), so an unrelated meta write costs one array lookup and nothing else. |
| `zero_lingua/sitemap_include_archive` | `bool $include`, `string $post_type` | `true` | Whether a post type's **archive** — every language's `<loc>` and its alternates — is listed in the translated sitemap (0.7.1). Only types registered with `has_archive` reach it. Since 0.9.1 only the archives of the types the sitemap lists reach it (a type the SEO plugin marks noindex has a noindex archive), and never the product archive WooCommerce serves at the shop page — the page is listed, with its own routes. For an SEO plugin whose type switches are not read (Yoast, Rank Math, SEOPress), a type-level noindex is yours to mirror here: return `false` for that type. Same transient cache and the same busting as `zero_lingua/sitemap_include`, plus a write to Settings → Reading or to the SEO plugin's type switches (Slim SEO's `slim_seo` option). |
| `zero_lingua/sitemap_include_term` | `bool $include`, `int $term_id`, `string $taxonomy` | `true` unless the active SEO plugin marks the term noindex (Slim SEO's term meta; the other plugins' are not read) | Whether a **term archive** — every language's `<loc>` and its alternates — is listed in the translated sitemap (0.9.2). The sitemap lists the terms with posts of their own of the taxonomies core's sitemap lists (public, viewable, through `wp_sitemaps_taxonomies`, with rewrite rules; not post formats, whose links core rewrites), minus a taxonomy the SEO plugin marks noindex as a whole (Slim SEO's settings), after the posts and the post type archives. For Yoast, Rank Math or SEOPress, a term's noindex is yours to mirror here: return `false`. Same cache as the other two; a term's edit or deletion, its routes, and a write to its SEO meta drop it. |
| `zero_lingua/load_builder_fonts` | `bool $load` | the switch in Settings → license & privacy (`true`) | Return `false` to stop loading Google Fonts in the panel (GDPR opt-out). |
| `zero_lingua/translate_core_blocks` | `bool $enabled`, `string $scope` (second call only) | Settings → content: *auto* (`true` when no Etch install is detected), *always* or *off* | Translate WordPress **core** blocks (`core/paragraph`, `core/heading`, `core/image` alt/caption, …) alongside Etch's. **Under *auto* on an Etch install** (0.9) it is asked twice: for every document (default `false`), and — when that says no — for a **plain post body**, content that holds no `etch/*` block (default `true`, `$scope` = `'plain-body'`). So a post written in the block editor is counted, and its body is translated where it is printed through one of two paths: `core/post-content` (`the_content`), or an Etch template's `etch/raw-html` block whose content is the bare expression — `{item.content}` in a loop card, `{this.content}` in a single template — so that it prints the post's content byte for byte, and is served before WordPress texturizes the template. A raw-html that prints anything else is not a body: the expression inside a wrapper typed into the same raw-html, with a modifier (`{item.content.slice…}`), or passed through a prop that changes it. What it prints stays with the HTML seam — except inside a `translate="no"` branch (0.9.1), which the seam leaves alone: there a body found inside what the raw-html prints keeps its own translations through its registry. An Etch document and a block template keep core blocks off; `__return_true` and `__return_false` answer both calls, as before. On the update from 0.8, a paragraph of such a body that the HTML seam had already translated keeps that translation: the re-collect pass that collects the body copies the seam's served translation onto the post's own row (`Translate\SeamCarry`), with its review state, origin and model, so it is not asked for again — once; after that pass, only a seam translation written later than the last one offered to that post is copied (the post remembers when, in `_zl_seam_offered`), so one removed from the post's row on purpose stays removed until the seam's own row is written again. ⚠️ **Not a neutral switch on an existing site.** Turning it on WIDENS the set of strings every post owns, so posts that read *translated* become *partial* and — because a live language serves approved strings only — the newly-discovered strings fall back to the source language until someone translates and approves them. The default is keyed on Etch being **installed** rather than active, so deactivating Etch for an afternoon cannot silently re-price the whole site. |
| `zero_lingua/title_is_admin_label` | `bool $admin`, `string $type` | `true` for a post type nobody can view (`is_post_type_viewable()` false — ACF/Pods/Meta Box definitions, orders, coupons, an unregistered type) and for Bricks' template type; `false` for every viewable type and for `wp_template` / `wp_template_part` / `nav_menu_item` (a menu item's title is the label the menu prints) | Whether a post type's **titles** are administration labels rather than content: never collected, never owned by the post, never counted in completeness or sent to a model. A definition's title (an ACF field's «Price») renders on no page, so translating it changed nothing a reader sees while it sat in every count. Return `false` for a non-viewable type whose title your templates DO print (a loop over a private type), or `true` to keep a viewable type's titles out. Asked at collection and at ownership alike, so the two cannot disagree. For a registered, non-viewable type with no editor it also decides the **body**: such a body is configuration (a Meta Box definition's JSON) and is never collected; `false` keeps both. |
| `zero_lingua/html_seam` | `bool $on` | `true` | **The HTML seam** — rung 5 of `docs/INTEGRATIONS.md`: the plugin translates a page built by a builder it has no integration with by observing the finished HTML. Return `false` to turn the whole pass off for the request; the output buffer is then never opened, so the cost is not «a pass that does nothing», it is nothing. **`true` is the default and means «no opinion»**: the site's setting decides (Settings → content: *auto*, the default, *always* or *off* — `Seam\Mode`), so a filter answering `true` does NOT turn on a seam the setting or auto has off; *always* or the constant does that. Asked at `template_redirect` (since 2026-09-28; it used to be asked at boot, where a theme's `functions.php` never reached it). **Auto**, the default on new and existing sites: the seam runs while it finds something to do — a pass that changed a translated page or noted a link destination, or a source-language pass that offered a new string (the same «not nothing» `Seam\PassMemo` refuses to remember) — and after `zero_lingua/html_seam_auto_days` (30) without one, it switches itself off; while off, one anonymous view in `zero_lingua/html_seam_auto_probe` (100) runs it anyway and turns it back on if that pass finds something. Activating a plugin, switching the theme, a new version of Zerø Lingua and the panel's «turn back on» start a new 30-day watch. Logged-in views follow the state and never probe. The served-link pass (internal links pointed at the page's language) has its own buffer and runs whatever this switch says. The `ZERO_LINGUA_HTML_SEAM` constant WINS over this filter and the setting, so a host can settle it before any plugin loads. On an Etch or Bricks page the seam still runs and the structural layer still serves first — it takes only what is left, and leaves the page byte-identical when there is nothing left. «What is left» has two halves and both hold: what the structural layer SERVED, and what it was offered and deliberately REFUSED (a select enum, a media id, a field a site opted out of). A refused value is as invisible to this rung as a served one, in serving and in collecting alike. |
| `zero_lingua/html_seam_exclusions` | `array $exclusions` | `.skip-link`, `.screen-reader-text`, `.sr-only`, `.visually-hidden`, plus the entries in Settings → content (advanced) | Elements the HTML seam neither translates nor collects, as **`tag.class` or `.class`** entries — an entry takes the element AND its whole subtree. Asked when the page is rendered (since 2026-09-29; it used to be asked at boot, where a theme's `functions.php` never reached it and only the stale sweep, in cron, saw the theme's entries). ⚠️ **Not a CSS selector engine, on purpose:** a descendant combinator, an attribute selector or a pseudo-class matches NOTHING rather than the nearest thing we could make of it, because handing somebody a wider exclusion than they asked for is worse than handing them none. `translate="no"`, the `notranslate` and `zl-notranslate` classes and hidden inputs are refused whatever this list says — and so is **`#wpadminbar`**, WordPress' own toolbar, which core prints inside the front-end document for any logged-in user: a control panel is never the reader's page, in any language, so it is not on this list and cannot be put back on it. Note this filter **replaces** the defaults rather than merging into them, which is the other half of why that one is not an entry here. Measured on a real builder page: a quarter of the segments were chrome, so this is a required part of setting the seam up, not a nicety. |
| `zero_lingua/html_seam_visitor_content` | `bool $apart` | the switch in Settings → content (`true`) | **Whether the HTML seam tells what visitors wrote apart from the page's own text** (0.9). Reviews and comments — WordPress' comment lists, WooCommerce's reviews, the block comment template, the review widgets of WP Social Ninja, Trustindex and Site Reviews, and any markup schema.org microdata marks as a review or comment — are read for their BODY only (the name, the date and the «Reply» link are left alone), stored site-wide under `Producer::VISITOR`, counted by no page's chip or bar, and translated by the AI from the language each one is written in into the site's other languages (`Seam\VisitorContent`; as the automation says, approved or as drafts). `false` treats them as the page's own text, as before 0.9. Asked when the page is rendered, like `zero_lingua/html_seam_exclusions` (since 2026-09-29), so a theme's `functions.php` can answer it. |
| `zero_lingua/visitor_ai_daily` | `int $cap` | `200` | **How many AI translations of what visitors wrote a day may ask for** (0.12.3) — one text into one language is one; the default language counts. Reached, the rest waits untranslated and the original is served; the next UTC day picks it up by itself. `0` turns them off. Apart from the monthly budget, which still applies: with no monthly cap set (Settings → AI), what visitors wrote is not translated by AI at all. |
| `zero_lingua/visitor_see_original` | `bool $on` | the setting (Settings → content: «automatic translation · see original», «see original only» or «nothing»; `true` unless «nothing») | **Whether a visitor's text served translated carries «Automatic translation · See original (language)» under it** (0.9, `Seam\SeeOriginal`): a `<details>` after the review's body, the summary in the page's language, the original inside with its own `lang`. What Google Maps, Airbnb and Nielsen Norman Group's guidance for user-generated content do: say it is a translation, and let the reader see what was written. |
| `zero_lingua/visitor_original_label` | `string $label`, `string $page` | `Automatic translation · See original (%s)` in the page's language | **The summary's words**, with one `%s` for the language the original is written in (named in the page's language). Asked because the plugin ships a short table of the common languages rather than its own translation. A label without `%s` gets ` (%s)` appended. |
| `zero_lingua/visitor_original_html` | `string $block`, `string $original`, `string $from`, `string $page` | the `<details>` block | **The whole markup added after a translated visitor text**, for a site that wants its own button or none of the default classes. `$original` is the original as the page had it (HTML); `$from` is its language, `''` when the detector could not place it. An empty string adds nothing. |
| `zero_lingua/html_seam_auto_days` | `int $days` | `30` | **How long the HTML seam's automatic mode watches with nothing to do before it switches the seam off** (Settings → content, *auto*; `Seam\Mode`). Counted from the later of «watching since» and the last pass that had something to do; that mark is written at most once a day, so the quiet stretch is at least `$days − 1` days. Values below 1 read as 1. Asked on anonymous front-end views while auto is watching. |
| `zero_lingua/html_seam_auto_probe` | `int $one_in` | `100` | **While auto has the HTML seam off, one anonymous front-end view in `$one_in` runs it anyway**; if that pass has something to do, it is served and auto is back on (one option write). `0` (or less) never probes — the seam then comes back only with a plugin activation, a theme switch, an update of Zerø Lingua or the panel's «turn back on». `1` probes every view, which is «always» with extra steps. With a full-page cache, «views» means the ones that reach PHP. Logged-in views never probe. |
| `zero_lingua/history_entries` | `int $entries` | `50` | **How many changes of each translation its history keeps** (0.13, `Core\HistoryPrune`): a daily WP-cron pass deletes, by batches, the older ones once they are also past `zero_lingua/history_days`. 50 is what the card's «all changes» lists, so the default hides nothing there; a lower number is allowed, and the changes past it stop showing in «all changes» once they are older than `history_days`. Each language and slot of a text counts on its own. Anything but a whole number of 1 or more (`null`, `0`, `'all'`) keeps the default; `'50 '` reads as 50. Asked once per cron run. |
| `zero_lingua/history_days` | `int $days` | `30` | **How long every change stays in a translation's history, whatever `zero_lingua/history_entries` says** (0.13). Past it, the same pass also deletes the history of a text that has neither a source nor a translation left (removed in Cleanup, or no page holds it any more); if that text comes back later, its history starts again. It is also how long an untranslated source text nothing holds waits before the same pass removes it (L27003), and a site-wide one never waits less than 30 days after its menu, term, loop or site name stopped claiming it (L27041); no text with a history change inside those days goes. Anything but a whole number of 1 or more keeps the default. `wp option get zl_history_pruned` says when the last pass ended and how many entries it deleted. |

## Filters — content

| Hook | Args | What it changes |
|---|---|---|
| `zero_lingua/translation_allowed_html` | `array $allowed` (from `wp_kses_allowed_html('post')`) | ⚠️ **Security boundary.** Every served translation passes `wp_kses` with this allowlist — body text, menu labels, term names, site identity, loop fields, dynamic fields and component attributes all funnel through one sink. Widening it widens what a lower-trust translator, an import or an AI response can inject into every page. Widen it for a specific element, never wholesale. |
| `zero_lingua/live_answers` | `string[] $fields`, `string $key` | **The fields of an AJAX or REST answer served in the page's language** (1.0, `Live\LiveTexts::fieldsOf()`). `$key` is `ajax:<action>`, `wc:<endpoint>` (a `?wc-ajax=` call) or `rest:<route>` with its ids as `*` (`rest:/acme/v1/lists/*`). A field is a dotted path with `*` for one step, a list's place or any key (`data.html`, `items.*.title`), a dot inside a key written `\.` (`fragments.div\.cart`), or `html` for an answer that is HTML itself. Name only what a visitor reads and no script sends back to be saved: a field that is edited and stored would store the translation as the original. Every other byte goes out as the plugin printed it. What the site's owner turned on or off in the bar wins over this filter. |
| `zero_lingua/deepl_target` | `string $target`, `string $code` | DeepL target-language code (it has its own regional variants, e.g. `EN-GB`). |
| `zero_lingua/flag_url` | `string $url`, `string $code`, `string $locale` | Swap the flag asset for a language. |
| `zero_lingua/translatable_field` | `bool $translatable`, `string $key`, `string $value`, `string $namespace` | Per-field opt-out for dynamic custom fields (Meta Box, ACF, JetEngine, native meta, Etch fields). Return `false` and that field is never collected, never listed in the panel and never sent to a model — the source value is what renders. `$key` is the leaf's dotted path from the namespace root (`spec_power`, `specs.0.power`); `$namespace` is `meta` / `acf` / `metabox` / `jetengine` / `etch` — and, for a value arriving through Bricks' dynamic-data tags, the tag's provider (`pods`, `cmb2`, `toolset` beside the four above; `$key` is then the tag without its provider prefix). Never asked about a `_`-prefixed key, nor about Etch's own component meta under `meta` (`etch_component_html_key`, `etch_component_properties`, `etch_component_legacy_id` — `Frontend\DynamicFields::ETCH_META`): those are never fields, on either side; a field of yours named `etch_…` is asked like any other. Applied identically on the collect and the translate side, so an excluded field cannot pick up a translation another surface stored under the same text — **including through the HTML seam** (rung 5), which reads the finished page where an excluded value is just text with a row behind it: the refusal is recorded for the render (`Translate\Refused`) and the seam skips it, in serving and in collecting alike. Does **not** cover the post's title/excerpt — a title drives the translated slug, so routing is not a field-level decision. The fields a site owner excludes in the panel («never translate the field …», Settings → content; L26612) reach you as `false` from a listener at priority 0: yours, later, still has the last word. |
| `zero_lingua/localize_numbers` | `bool $localize`, `string $value`, `string $localized`, `string $lang` | Numbers follow the language: a bare figure — no letters, so never a string, never in the panel — is served in the notation of the language being rendered (`10.000+` on a German site → `10,000+` on `/en/`; `19,8` → `19.8`), and **only when it carries a separator in the source** (`2022` and `BEBF627` are never touched). Asked only when there is something to re-write, with both shapes; return `false` to keep the source as written — the escape for a site whose spec fields hold dotted part numbers (`1.234.567`). Serve-only: nothing is stored. Not applied to URL slots, and not to `zero_lingua_get_translation()`, which keeps answering `null` for a value that is not language. **Since 0.6.3 it also governs a figure the TEMPLATE formatted** — an Etch `numberFormat` modifier, a `number_format()` in a snippet — read from the finished text of an `etch/text` block, where the same rule and the same traps apply; separators that are not the source language's own convention are a house style and are never touched. A figure this filter let through is not offered to it a second time by that seam in the same request (the two must not undo each other); every other path asks you exactly as often as it did in 0.6.2. It does NOT reach a figure printed by a shortcode — Etch asks this filter before `do_shortcode()` runs. |
| `zero_lingua/jsonld_filters` | `string[] $filters`, `?string $vendor` | **The JSON-LD graph filters to hook**, so the readable members of the schema (`name`, `description`, `headline`, `alternateName` — never `@id`, `url`, `sku`, prices, dates or enumerations) are served in the page's language. The default is whatever the ACTIVE SEO plugin's descriptor declares: Slim SEO's `slim_seo_schema_graph`, Rank Math's `rank_math/json_ld`, Yoast's `wpseo_schema_graph` and SEOPress's `seopress_schemas_website` + `seopress_json_schema_generator_get_jsons` (one per block it prints on the home; guarded on `wp_head` since 2026-09-16, `tests/seopress-graph-check.php`). `$vendor` is that plugin's name, or `null` when none is active. Add your own for a schema plugin the engine does not know. Rung 3 (`Seo\JsonLd`): we amend what the vendor is about to print, nothing is stored, and nothing is ever collected from a graph — a readable leaf is always a copy of a string owned elsewhere. ⚠️ **Yoast's `wpseo_schema_graph` is in the default since 2026-09-13, GUARDED: its graph is translated only while `wpseo_head` runs.** Measured on a Yoast 28.4 site: the filter never runs inside an indexable build or save, but Yoast's opt-in schema aggregator stores the filtered graph in a transient whose key carries no language, and the English route then served the Spanish copy. Removing `wpseo_schema_graph` here turns the branch off; the guard belongs to the descriptor, so a list that keeps or re-adds that name stays guarded. Yoast's REST head (`yoast_head_json`) is printed outside `wpseo_head` and keeps the source graph. The measurement is on the descriptor in `Seo\SeoPlugin`; `tests/yoast-graph-check.php` holds it. |
| `zero_lingua/switcher/items` | `array $items`, `int $page_on_screen` | **The language switcher's list**, before any door draws it — the shortcode, the block, the Bricks element and Etch's `{options.zeroLingua.languages}` alike (0.9). From Etch 1.6.6 on, Etch's is built when a page READS it (a loop, a print), not on every Etch page, so there the filter is asked only then; the builder's copy, over REST, and an older Etch's are built with the array. One entry per enabled language: `code`, `name` (its own name), `english`, `flag`, `locale`, `hreflang` (0.9.2), `rtl`, `url`, `current`, `available`, `fallback` (0.15: `true` when the language is live but this object does not exist in it, so `url` points at that language's home page). Change a `url`, drop an entry, reorder; return the array. WPML's `icl_ls_languages`. For keeping query parameters, the setting above needs no code. `$page_on_screen` is the post a builder named when WordPress did not know it (0 otherwise). Anything that is not an array keeps the list as built. |
| `zero_lingua/localize_price_format` | `bool $localize`, `string $target_locale` | WooCommerce prices follow the language: on a translated page `woocommerce_price_thousand_sep` / `woocommerce_price_decimal_sep` answer the rendered language's notation, and `woocommerce_currency_pos` its place for the symbol (0.10.1) (from the same table `zero_lingua/localize_numbers` uses) — only when the store's own separators are its language's convention (a deliberate house style is served as configured), never in the admin or the source language. Return `false` to serve the store's format everywhere. Read through `pre_option_*`, so it holds for WooCommerce, its blocks and every extension. |
| `zero_lingua/woo_currency_for_language` | `string $currency`, `string $lang`, `string $fallback` | `$currency` from `zl_lang_currencies` (`''` if unset) | **WooCommerce multi-currency bridge per language** (1.0, `Woo\MultiCurrency`): return a 3-letter ISO 4217 code (`'EUR'`, `'GBP'`, `'CHF'`, `'USD'`) for the active front-end or Store API language `$lang` (`$fallback` is the store's or active currency switcher's current currency). Switches `woocommerce_currency`, Woo price/variation/fragment cache keys (`Woo\CacheKeys`), and active multi-currency plugins (FOX/WOOCS, CURCY, WCML, Aelia, Price Based on Country) on front-end renders and Store API catalog reads, while leaving `wp-admin`, order edit screens, `wc/v3` REST, cron and WP-CLI untouched. |
| `zero_lingua/per_language_meta` | `array $keys` (the site's list from `SiteOptions::langMeta()`, which Settings → content and the WPML import write) | **The post meta keys held per language** (0.9.2; typed form in 0.15.3): a field that is no text — an attachment's id (a PDF per language), a list of ids, a link — keeps one value per language in the post's `_zl_by_lang` row, and a page in another language reads that language's value through `get_post_metadata` (`get_post_meta( $id, $key )` and `get_post_meta( $id )` alike), falling back to the original when empty or when a referenced attachment/post is deleted or trashed. Accepts either plain key names (`['menu_pdf']`) or associative entries (`['menu_pdf' => ['type' => 'attachment', 'label' => 'Menu PDF', 'mime' => 'application/pdf']]`; `type` is `attachment`, `post`, `url` or `text`). A key nobody lists costs one `isset()` per meta read, and a site that lists none hooks nothing. Asked once the theme is set up (`after_setup_theme`), so a theme's `functions.php` can answer it. Listed keys appear in the post editor's «Language versions» box and in `wp zero-lingua lang-meta list\|check`. WooCommerce's own data store reads a product's meta with SQL: not answered there. |

## Filters — cache purge

Since 0.9 the plugin listens on its own purge seam (`zero_lingua/translation_purge`
below, and `zero_lingua/routes_changed`) and calls the purge API of the page-cache
plugin it recognises — `Frontend\CachePurge`, whose class docblock is the table:
FlyingPress, WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, Cache
Enabler, Nginx Helper, SiteGround Optimizer, WP Fastest Cache, Breeze, Hummingbird,
Kinsta, WP Engine and the official Cloudflare plugin, each name verified against a
named release and guarded so a renamed API is a no-op, never a fatal. Cloudflare is reached
from WP-CLI too (`translate --now`, the text commands): WP-CLI loads WordPress inside a
function, where the plugin's `$cloudflareHooks` is no global, so its object is found on the
hook its loader registers; a command that cannot reach it says so.

Per changed post it purges, by URL where the plugin can and everything once where it
cannot:

- the post's URL in **every** language (the same set hreflang advertises);
- the archives that list it, in every language (0.9.1): its type's archive, its public
  terms' archives — in a hierarchical taxonomy their ancestors' too, which list a child
  term's posts — and, for a post, the blog page (the page for posts, or the front page
  when it lists the posts) — page one of each, and each URL once per batch; the Cloudflare
  plugin adds the source-language ones itself, the translated ones come from here;
- every published page that prints it through a loop (`Frontend\LoopPages`): an Etch loop,
  and an Etch component fed the loop's preset through a loop property; a Bricks query loop,
  one that names no post type (posts, WP_Query's default: a query loop left at its default,
  the Posts element, a Carousel of posts — in an archive or search template Bricks merges
  the archive's own query into it, and that archive is purged by URL), WooCommerce's
  Products element, and a loop inside
  a Bricks component, found through the component's instances (`cid`); a Query Loop or
  Latest Posts block; WooCommerce's Product Collection block, its older product blocks
  (Newest, Best Selling, Top Rated, On Sale, by Category, by Tag, by Attribute, Hand-picked,
  Featured Product, Single Product) and its product shortcodes (`[products]`,
  `[recent_products]`…); a page that inserts by its slug a registered pattern (a theme's, or
  WooCommerce's) holding such a loop; Elementor Pro's Loop Grid, Loop Carousel, Posts and
  Portfolio widgets (the default type included — not yet measured against a live Elementor
  Pro); JetEngine Listing Grids, through their listing's type (`lisitng_id` in a block, an
  Elementor widget or a Bricks element — not yet measured against a live JetEngine);
- the pages that insert by its id (`"ref":<id>`) a synced pattern or an Etch component that
  holds such a loop or the changed string — patterns inside patterns too, up to three levels.

The loop lookup is one statement per purge whatever post types the batch holds — one scan
of the published content of every public type, one pass per kind of loop, measured at
0.21 s for one post type and 0.38 s for three on 38k published rows (143 MB, MariaDB 11.8,
the table in the database's memory; about 0.8 s and 1 s when it must be read from disk)
— plus one more only where it can find something (posts on a Bricks site, Elementor Pro,
JetEngine, a synced pattern per level).
It is paid by the request that purges, before its response ends; never by a visitor, and
nothing is stored for it.

It purges **everything**, once, for a site-global string, for a batch that mixes one with
owned strings, for a string owned by a template, a template part, a Bricks template or an
Elementor template (a header button is on every page the document is applied to, and its
own URL is not where it shows), when such a loop lives in one of those documents **stored
in the database** — edited in the Site Editor, or a builder's — or in a synced pattern one
of them inserts, a Block widget holds or a theme builder's element inserts (GeneratePress',
Kadence's, Astra's: a document of a type no visitor lands on — not viewable, or listed in
`zero_lingua/purge_template_types` — hooked into pages by rules), when more than 20 pages loop over the batch's
types or the database refuses the statement that looks for them, when a classic widget in
a sidebar the theme registers prints a loop over them (Recent Posts, a Block, Text or
Custom HTML widget holding a loop, WooCommerce's product widgets), and on every route
change.

⚠️ **Known limitation:** an Elementor template (`elementor_library`) counts as applied
everywhere: a loop or a text in one purges everything, including a saved template inserted by
its id with the Template widget — purging too much is safe, purging too little serves a stale
page. Other builder template types registered viewable for an editor (so
`is_post_type_viewable()` answers true) can be added through `zero_lingua/purge_template_types`
below.

**Not found**, so a page cache keeps them until it expires or you purge it: a block theme's
templates, parts and patterns while they are files (Twenty Twenty-Five's single.html prints
«More posts», a Query Loop over posts, through a pattern; WooCommerce's single-product
template prints related products), a JetEngine Listing Grid whose own custom query names
another type, a synced pattern inserted by code or inside a builder's tree (an Elementor
widget, a Bricks element holding the block), a Bricks loop that names no post type but
filters by a taxonomy of another type (WP_Query then lists that type: products, for a
`product_cat` filter) or whose query is PHP code (the query editor), and the pages after
the first of an archive. Nothing of it runs on a render, and it is inert without a cache
plugin. The block theme's files stay unread on purpose (Marco, 2026-10-02): read at purge
time, every translated post would purge everything on Twenty Twenty-Five, whose single.html
prints «More posts». The price, a known limitation: a «more posts» card on a cached page can
show a post's old title until that page's cache expires.

**Once after an update** that changed what the plugin serves (`Core\Upgrader::OUTPUT_VERSION`,
raised by a release whose pages would now say something else — 0.9 is the first), the
first administrator's wp-admin page or WP-cron run purges **everything** through the
same seam, at shutdown, and records the version (`zl_output_version`, autoloaded) so no
later request purges again. Never on a visitor's request, which only compares that row
with the constant, and never from a WP-CLI command: a file cache would be deleted as the
CLI user, who may not own it, and the version recorded all the same.
A site updated with `wp plugin update` purges on the next administrator's page or
`wp-cron.php` run. A fresh install records the version with its schema and purges
nothing — the one write of this mechanism a visitor's request can make, when that request
is the one that installs the schema, once, with the rest of a fresh install's bookkeeping;
on multisite each site purges its own, on its own first such request.
⚠️ On a network that is one purge-all **per site**, and some caches purge more than the
site: Cloudflare's purge-everything is the whole zone (every hostname), WP Fastest Cache's
and Nginx Helper's purge-all the whole cache — a large network can meet Cloudflare's purge
rate limit, and the version is recorded either way. Such a network answers
`zero_lingua/purge_on_update` with `false` and purges once itself.

Two filters let a cache it does not recognise be wired in one line — return `true`
and the built-in table is skipped **for that call** — a third turns the purge
after an update off, and a fourth controls which post types count as non-landable
templates:

| Hook | Args | Default | What it changes |
|---|---|---|---|
| `zero_lingua/purge_all_handled` | `bool $handled` | `false` | Asked before the whole page cache is purged — a site-global string changed, a batch mixed one with owned strings, a changed string belongs to a template-like document (a template, a template part, a Bricks template, an Elementor template, or a synced pattern or Etch component one of them, a Block widget or a theme builder's element inserts), a changed post is printed by a query loop in such a document or by more than 20 pages' loops (or the database refused the statement that looks for them), a translated route moved, or an update changed what the plugin serves (once, see above). Since 0.9.2 asked ONCE, at the end of the request (or of the WP-CLI command), however many of those it met — and then no single URL is purged. Purge your cache and return `true`; the recognised plugins are then left alone for that purge. |
| `zero_lingua/purge_post_handled` | `bool $handled`, `int $post_id`, `string[] $urls` | `false` | Asked once per changed post — and, since 0.9, once per published page whose query loop prints one of them, or (0.9.1) that inserts the synced pattern or Etch component a changed string or loop lives in — with its URLs in every language it serves (`$urls` is empty for a post nobody can view — nothing holds it); since 0.9.1 a changed post's `$urls` also carry the archives that list it (its type's, its terms', the blog page), each archive once per batch, with the first post that lists it. Purge those and return `true`. Fires after the seam has resolved the batch, on `shutdown`, before the routes rebuild — so `$urls` are the addresses served **until now**, which are the ones a cache holds. The recognised plugins are told those URLs at the end of the request, with every other batch's, once. |
| `zero_lingua/purge_on_update` | `bool $purge` | `true` | Asked once after an update that changed what the plugin serves, on the administrator's page or cron run that purges (see above). Return `false` to leave the page cache as it is — a deploy that purges on its own; the update is recorded all the same and is not asked again. |
| `zero_lingua/purge_template_types` | `string[] $types` | `wp_template`, `wp_template_part`, `wp_block`, `wp_navigation`, `bricks_template`, `elementor_library`, `jet-engine` | Post types no visitor lands on directly (`Frontend\LoopPages::landsOn()`, 0.15): a loop or synced pattern inside a document of one of these types purges everything, even when a builder registers the type viewable for its editor. Add a custom theme-builder template type, or drop one whose documents have their own public URL. Non-viewable types (`is_post_type_viewable()` false) still purge everything regardless; a public content type kept out of search (`exclude_from_search`) is no longer treated as a template. Non-array returns fall back to the default list; non-string or empty entries are ignored. |

```php
add_filter( 'zero_lingua/purge_post_handled', function ( $handled, $post_id, $urls ) {
    foreach ( $urls as $url ) {
        my_cdn_purge( $url );
    }
    return true;
}, 10, 3 );
add_filter( 'zero_lingua/purge_all_handled', function () {
    my_cdn_purge_all();
    return true;
} );
```

## Actions

| Hook | Args | Fires when |
|---|---|---|
| `zero_lingua/translation_purge` | `int[] $post_ids`, `string[] $hashes` | **The edge-cache seam.** Fires only when what is served may have changed: approving, a served write (`approved`/`auto`), a draft over a served text, a delete. An AI draft over an untranslated text does not fire it (since 0.14); other draft writes may (purging more is safe). Batched to `shutdown`, so a 500-string AI run fires it once, not 500 times — once per request (a render, an admin page, cron); a CLI drain (`translate --now`) fires it after each step for what that step wrote, not at the end of the process (since 2026-09-29: a killed drain used to purge nothing). ⚠️ Known limit: post ids are resolved through post membership, so a **site-global** string (menu label, term name, site identity — measured: 23 of 30 global rows have no membership) fires with an empty `$post_ids`. Purge broadly when the array is empty rather than treating it as "nothing changed". **Since 0.9 the plugin itself listens** (`Frontend\CachePurge`, priority 5 — before the routes rebuild at 10) and purges the recognised page cache by name; a batch whose hashes include one with no membership is treated as global too. `$post_ids` are the posts that own the strings, never the pages that print them in a query loop: the plugin's own listener adds those, a listener of yours has to find them itself. It also fires **once after an update** that changed what the plugin serves, with no post ids (every page), at shutdown of the first administrator's page or WP-cron run (never a WP-CLI command). See *Filters — cache purge*. |
| `zero_lingua/languages_changed` | `string $code`, `bool $live` | The language registry changed. Fired as a **catch-all from `Registry::save()`** with `$code = ''` (meaning "re-derive everything"), and additionally from `Admin\Settings` with the specific code — only the caller knows *which* language was removed, which consumers need in order to prune its routes. |
| `zero_lingua/role_swap_requested` | `string $kind`, `int $id`, `string $lang` | **A person asked for the role swap** from a written-language surface (0.9): «Switch to ‹default› and keep ‹L› as a translation», in the post box, the term form or the panel's **Written language** scope. Fired only after the request's nonce (the panel's is the REST nonce), the capability core's own screen asks (`edit_post` on the post, `edit_term` on the term) and `zero_lingua/role_swap_available` answering `true` again. The panel reads the kept proposal back straight afterwards and shows it — the units, what each text would say in the default language and where that came from — so a person can read it before applying; applying is `Detect\RoleSwap::apply()` over that same proposal, never a second writer. `$kind` is `p` or `t`; `$lang` the site code of the language the text reads as. The plugin writes nothing itself: the listener does the swap, or says why not. |
| `zero_lingua/language_auto_candidate` | `string $kind`, `int $id`, `string $lang`, `array $verdict` | **Automatic mode has a candidate for the role swap** (0.9). The detector's stored verdict for this object is `high`, in `$lang` — one of the site's enabled languages other than the default — nobody dismissed it, the object is not already marked written in it, and automatic mode is on (off by default on every install, new or upgraded; offered once by a notice, and switched on and off by an administrator in the panel's **Written language** scope). **Once per fingerprint** of the text the detector read: the same text never announces twice, a changed text may again. `$verdict` is the stored row: `kind`, `object_id`, `scope`, `detected` (the engine's code), `site_lang`, `second`, `level`, `margin`, `letters`, `engines`, `mixed`, `fingerprint`, `counted`, `flags`, `created_at`. Fired where a verdict is stored: at the end of the request that saved the object (`shutdown`), from the background scan, from `wp zero-lingua language scan`, or when an AI agreement raised the level. ⚠️ At a save the object was edited seconds ago: leaving alone what somebody is still editing (`docs/LANGUAGE-DETECT-DESIGN.md` §4 asks for ten quiet minutes) is the listener's call. «Publish it only in ‹L›» is never announced: it is always a person's click. Never fired while WPML routes the site. |
| `zero_lingua/language_opinion_wanted` | `string $kind`, `int $id`, `string[] $sample`, `string[] $candidates`, `string $fingerprint` | **The detector wants a second, independent engine** (0.9): its stored verdict is `possible` or `probable`, the language is one of the site's other languages and has a close neighbour among the enabled ones (es/ca/gl/pt, no/da/sv, sr/hr/bs, ms/id, cs/sk, ru/uk/be, nl/af), and the site's own profile did not settle it. `$sample` is the cleaned text the detector read, longest first, cut at 1.500 characters; `$candidates` the site codes to choose between, the detected one first. Once per fingerprint. **Answer** with `do_action( 'zero_lingua/language_opinion', $kind, $id, $lang, $confidence, $fingerprint )`, which the plugin listens to: an answer for the same fingerprint that names the detected language (`$candidates[0]`) with `$confidence` ≥ 0.8 decides the level again with that agreement — a close pair can then reach `probable`, and `probable` can reach `high` — and the agreement is kept for rescans of the same text. Any other answer changes nothing. Never fired while WPML routes the site. |
| `zero_lingua/routes_changed` | — | Translated post routes were rewritten — or the prefixed-default switch flipped (every default-language URL changes shape; treat as a site-wide URL purge) — or, since 0.9, the languages a post, menu item or term exists in changed (its URLs in some languages became 301s, and every menu and listing that carried it changed). |
| `zero_lingua/term_routes_changed` | `int $term_id` | A term's routes may have changed. Fired on **every `edited_term` of any taxonomy**, whether or not a slug changed (Marco, 03-10: kept that way; a missed change would leave posts on the old category) — for a taxonomy that is not public, a menu's «Save Menu» among them, nothing was re-derived — and whenever the plugin rebuilds a term's routes without a save (its name's translation approved, written or deleted; a slug override; a role swap), and once with `0` (every term) after the enabled languages change and the term routes are rebuilt. **Not fired on `created_term`**: a new term has no posts yet. On `%category%` permalink structures this queues a deferred full post-route rebuild. |
| `zero_lingua/wpml_detected` | — | WPML is active, so the engine is dormant (no routing, no render) and the migration seam is armed. |
| `zero_lingua/loaded` | `string $version` | **Zerø Lingua is the language authority and its public functions exist** (0.9). Fired once, as the last thing of `Plugin::boot()` (`plugins_loaded` priority 20), and never while WPML is active: the two actions are the two answers to «who routes this site». For a plugin that sets itself up before priority 20 — see *When they are not there*. |
| `zero_lingua/observed_untranslated` | `string[] $hashes`, `string $context` | **The HTML seam saw new text.** A source-language render observed segments the memory did not have and turned them into rows (second sighting — see `Seam\Observed`), therefore untranslated in every language. `$context` is `post:<id>` for a singular render or `url:<path>` otherwise. Fires on `shutdown`, never inside the render, and never once per string: one call per request with the batch. **Nothing is translated inline anywhere in this seam.** Since 0.9 the plugin itself listens (`Core\AiQueue::onObserved`, one job per enabled target language) — but only when the site owner turned the observed switch on in Settings → content, and never while the month's AI budget is spent. |
| `zero_lingua/visitor_content_collected` | `string[] $hashes` | **The HTML seam stored what visitors wrote** (0.9): review and comment bodies it had not seen, now site-wide rows under `Producer::VISITOR`. Fires on `shutdown`, one call per request with the batch; one sighting is enough (a review is the same words on every load). The plugin listens itself (`Seam\VisitorContent`): a minute later a WP-cron run detects each text's language and queues its translation into the site's other languages — never its own, never while the AI would refuse, no monthly budget is set or it is spent, nor past `zero_lingua/visitor_ai_daily`. |
| `zero_lingua/language_opinion` | `string $kind`, `int $id`, `string $lang`, `float $confidence`, `string $fingerprint` | **The AI answered which language a post or term is written in** (0.9). The answer to a question `zero_lingua/language_opinion_wanted` put in the AI queue (`Core\AiQueue`, a `detect` job): `$kind` is `p` for a post or `t` for a term (the `Store\PostAbsent` codes), `$lang` is always one of the candidates that question named, `$confidence` is the model's own 0..1, and `$kind`, `$id` and `$fingerprint` come back exactly as they were asked, so a listener compares the fingerprint with the content's current one and ignores an answer about text that has since changed. Fires from the queue's runner (WP-cron or `admin_init`), never in a visit or a save, and at most once per question: the job is settled before the action fires. No answer, no action: an engine answer that is not valid JSON or names a code outside the candidates is dropped silently, and the question is not asked again until the content asks it again. Sent to the engine: at most 1 500 characters of the sample and the candidate codes with their English names, nothing else. Asked only with the Pro licence, a chat engine (Claude, OpenAI or Gemini; never DeepL) with a key, and room in the month's AI budget. |
| `zero_lingua/seam_store_full` | `int $dropped`, `int $cap`, `int $tombstones` | **The HTML seam's candidate store is full and let first sightings go.** The store (`Seam\Observed`) holds text seen once and waiting for the second sighting that makes it a row; since 0.9, full means the entry that has waited longest goes so that a new one gets in (since 0.12.1, entries that are already rows of the memory go first, and only then is anything let go) — one per request, the page's other new texts waiting for a later one, so that a preloader walking the sitemap does not push each text out before its page comes round again (never a tombstone, never a text the same page shows) — and the cap holds; refusing instead turned away, for good, text only one URL prints. `$dropped` is how many first sightings the request let go: the oldest one waiting, and the new ones that must wait (all of them when nothing may go: every entry a tombstone, or the page's own). Fires on `shutdown`, once per request, for as long as the condition lasts — so a listener sees the condition rather than the moment. `$tombstones` is how many entries are moving shapes (a date, a counter) refused for good: that is the part of the store that will never drain by itself, and it is what tells «300 sightings in flight» from «300 shapes that will never leave». The request that FILLS the store also writes one line to the error log; later requests do not. |
| `zero_lingua/role_swapped` | `string $kind`, `int $id`, `string $from`, `string $run` | **A role swap finished** (0.9, `Detect\RoleSwap`): content written in `$from` became the default language's — every surface the swap reaches rewritten in the default language, its `$from` text stored as the `$from` translation (approved and locked), the other translations copied to the new texts. `$kind` is `p` for a post (its title, excerpt, body — Gutenberg blocks and **Etch** blocks alike — or, where Bricks renders the page, its **Bricks tree** in `_bricks_page_content_2` and the header/footer metas beside it; plus the custom fields whose stored value is the text, the SEO title and description held in a per-post field, and a product's custom attributes when it has no variations) or `t` for a term (its name, its description and its own custom fields), the `Store\PostAbsent` codes. `$run` is the write-log run: `wp zero-lingua language swap-undo --run=<run> --yes` puts every value back while the object is still what the swap left. Fires after the page cache was purged and the final fingerprint was logged, once per swap, never on undo. |

**The role swap listens on three hooks the language detector fires** (0.9, `Detect\RoleSwap::register()`),
so the detector's notice and the swap agree without knowing each other's classes:
`zero_lingua/role_swap_available` (`bool $ok, string $kind, int $id, string $lang`) answers
`true` when a swap of that object from `$lang` would not be refused for a surface the swap does
not write (a repeater or any custom field the reader does not hand back byte for byte, an SEO text
that is not a per-post field holding the template itself — Slim SEO, Bricks page settings, an
SEOPress key left empty so the page renders the site-wide template — a product with variations,
rows the HTML seam read off the page, and the builder cases below);
`zero_lingua/role_swap_requested` (`string $kind, int $id, string $lang`)
builds the plan (memory matches, then AI drafts when a drafter is wired) and KEEPS it as the
object's proposal (`Detect\SwapPlan::proposal( $kind, $id )`, expired by any change to the
document), never applying it; `zero_lingua/language_auto_candidate`
(`string $kind, int $id, string $lang, array $verdict`) swaps only when an AI drafter is wired and
every text has a draft, and keeps an incomplete plan for review instead. It swaps in a WP-cron run
or WP-CLI only: heard in a person's request (a save, an admin page), the candidate waits for the
next cron run, which swaps it if the judge still finds the same text due — and a post open in an
editor waits for WordPress' edit lock to lapse. A waiting candidate outlives a deactivation and a
stretch beside WPML, which leave it no event: the runner is armed again at activation and in the
first admin request without WPML.

**What the automatic mode's own swaps leave behind** (0.9): a swap applied from
`zero_lingua/language_auto_candidate` files one extra row in its own write-log run —
step `swap`, target `auto`, `ref` `<kind>|<id>`, value the language it was written in
(`Detect\RoleSwap::AUTO`). It is what the panel's «Done without you» list reads, and an
undo of the run takes it with everything else. The verdict cannot answer that question:
the swap saves the object, the save re-judges it, and `Store\Verdicts::FLAG_AUTO` is
remembered per fingerprint — by the time anybody opens the list it is about the
default-language text.

### What a builder page refuses (0.9)

The swap writes **Bricks** and **Elementor** trees and **Etch** documents. It refuses a page whole — never half —
when the page SHOWS text that belongs to something else and nothing names it, because that sentence
would stay in the old language while the rest of the page moved:

| Refused | Why, and what to do instead |
|---|---|
| An **Etch component property the instance does not override** | What renders there is the component's own default, stored on the component (a `wp_block`) and shared by every instance of it. Override the property on the page, or translate the component. |
| A **Bricks page on a site below the Bricks floor** (`2.4`) | The Bricks lane is off there: nothing collects or serves the tree, so the swap will not write a document the rest of the plugin cannot see — and the page is made of that tree, so moving only the title would leave every visible sentence behind. |
| A **document that does not come back byte for byte** through its own serializer | Unchanged rule, now measured against BOTH conventions a stored document can be in: WordPress' `serialize_blocks()`, and the same plus the step Etch takes after it (it restores the literal `--` core escapes, so `var(--brand)` in an attribute survives). Whichever reproduces the stored bytes is the one the swap writes with. |

**Named, not refused** (Marco, 2026-09-18). A **Bricks component instance** whose component carries
text of its own — a fixed sentence in its element tree, or the default of a property this instance
leaves alone — and a Bricks **`template` element** no longer refuse the page. The page swaps what it
owns (an instance's overrides included), and the plan lists each one in `shared`: a component with
its text, how many published pages place it, and the language the detector reads it as — «unknown»
when it is too short to tell, which for a component is the usual answer — and a template with the
swap of its own to run (it is a post, kind `p`). The CLI prints a line per item, and the panel's
proposal shows them under «Shown on this page, not switched with it». Never in silence: a component
in the same wrong language as the page stays so until it is dealt with on its own. Swapping a
component as a global object (kind `c`) is kept for when a client needs it.

An Etch **JSON loop** and Etch **site texts** are not this post's either and are not part of what a
post owns, so they neither swap from here nor refuse it; they are their own objects.

**Bricks caches.** Writing the tree with `update_post_meta()` is the same call a builder save makes,
so Bricks' filter index updates itself (it listens on `update_post_metadata`). The post's external
CSS file does not — Bricks regenerates it on `save_post` — so the swap runs the same three lines
that hook runs, after the trees are written. It is a no-op unless the site's «CSS loading method»
is External Files.

---

## Constants

Defined in `zero-lingua.php`; define them earlier (e.g. `wp-config.php`) to override.
Each has a matching filter above, except the two that must be settled before the
plugin boots.

| Constant | Notes |
|---|---|
| `ZERO_LINGUA_SURECART_TOKEN` | Public store token. Safe to ship in a build. |
| `ZERO_LINGUA_UPDATE_MANIFEST` | Manifest URL. Also pins the accepted download host. The shipped default applies **only when `ZERO_LINGUA_UPDATE_PUBKEY` is non-empty** — with no key there is no channel to default to, so a source checkout makes no update request at all. Define it yourself and the keyless refusal is logged, because then you did ask for a channel. |
| `ZERO_LINGUA_UPDATE_PUBKEY` | **Required.** Empty ⇒ updates refused. |
| `ZERO_LINGUA_UPDATE_STATS` | `false` opts this site out of the anonymous install count (the check sends `stats=off` and no site address). Default `true`. |
| `ZERO_LINGUA_LICENSE_SERVER` | Sandbox override for the licensing API. |
| `ZERO_LINGUA_LICENSE_WORKER` | URL of our own licence server. Empty ⇒ SureCart (the shipped default unless baked in `bin/build.sh` or set in `wp-config.php`). |
| `ZERO_LINGUA_LICENSE_PUBKEY` | Public half of the licence server's signing key. Required when `ZERO_LINGUA_LICENSE_WORKER` is set. |
| `ZERO_LINGUA_HTML_SEAM` | The HTML seam (rung 5). Define it falsy to turn the pass off for the whole site (nothing is registered at all), truthy to keep it on whatever auto would decide. **Beats the `zero_lingua/html_seam` filter and the Settings → content switch**, so a host or a `wp-config.php` can settle it before any plugin has a chance to re-open it; the panel then shows the switch disabled and says why. |
| `ZERO_LINGUA_KEEP_DATA_ON_UNINSTALL` | Truthy ⇒ uninstall keeps every table, option and meta. |

## WP-CLI

Registered only where `WP_CLI` is defined (`src/Cli/`, `src/LangMeta/Commands.php`,
`src/Search/FulltextIndex.php`).
They are **wrappers**: each one composes the same services the in-Etch panel's
REST routes compose — `Translate\Status`, `Store\TranslationMemory`,
`Core\AiQueue`, `IO\TranslationIo`, `Core\Recollector` — with the same
arguments. There is no CLI-only behaviour to learn, and a bug here is a bug in
the panel too.

| Command | Does |
|---|---|
| `wp zero-lingua status` | What each language owes: posts still to do, posts done, stored rows, whether the language is live. `--lang=<code>` narrows it, `--post=<id>` swaps the subject for one post's `total / translated / approved`, `--queue` for the AI work queue and the month's budget meter. `--format=table\|json\|csv\|yaml\|count`. |
| `wp zero-lingua translate [<lang>]` | Puts what a language is still MISSING on the AI work queue. `--post=<id>` for one post, `--all` for every post that language owes work on **plus** the site-global strings (menus, terms, loops, site identity). `--dry-run` counts and writes nothing. `--now` drains the queue in this process instead of leaving it to WP-cron, and may be given alone to drain what is already queued without adding to it. |
| `wp zero-lingua export` | Writes the memory out. `--format=json` is the backup — every language, every flag, every row; `xliff` / `csv` are the handoff file, carry one language (`--lang=<code>`) and leave out the pieces of a paragraph the site now translates whole. To stdout by default; `--file=<path>` writes a file and refuses to overwrite without `--force`. |
| `wp zero-lingua import <file>` | Reads a JSON / XLIFF / CSV file back in. The format is sniffed from the extension unless `--format=` says otherwise; a CSV needs `--lang=<code>`. **Every row lands as a draft**, and nothing is written silently: rows the write guards refuse are reported. Asks before writing; `--yes` skips the question. |
| `wp zero-lingua pack <export\|import>` | Portable Agency Style & Memory Packs (`.zl-pack.json`, `IO\StylePack`): brand brief, formality, per-language tones, glossary, and optionally approved shared site-wide translations (`--no-shared` omits them on `export`). `export` writes to stdout by default (`-` or `php://stdout` too), or `--file=<path>` (`--force` to overwrite). `import <file>` validates and merges (`--dry-run` previews counts without writing; `--overwrite` replaces existing glossary pairs and unlocked translations). Asks `manage_options`. |
| `wp zero-lingua lang-meta <list\|check>` | Per-language media and custom-field overrides stored in `_zl_by_lang` (`src/LangMeta/Commands.php`). `list` inspects overrides (`--post=<id>`, `--key=<key>`, `--lang=<code>`, `--broken` for missing attachments, `--format=table\|json\|csv\|yaml\|count`; `edit_posts`). `check` audits overrides for missing attachments (`--post=<id>`, `--fix` drops broken entries and asks `manage_options`, `--format=table\|json\|csv\|yaml\|count`). |
| `wp zero-lingua search-replace <old> <new>` | Literal search-and-replace across stored translations (`Store\TranslationMemory::searchReplace()`, `src/Cli/SearchReplaceCommand.php`), validated through `TranslationWrite::guardText()` and logged in `zl_history` for undo. `--dry-run` previews matching/replaceable/refused counts without writing; `--yes` skips confirmation. Asks `manage_options`. |
| `wp zero-lingua recollect` | Runs the pending re-collect pass (`Core\Recollector`) to completion, for a site with no cron or somebody who does not want to wait. `--dry-run` says whether a pass is pending and runs nothing; `--yes` skips the question. |
| `wp zero-lingua search-index` | Builds or resumes the optional `zl_search_index` `FULLTEXT` index (`Search\FulltextIndex::cliBuild()`) for languages past `zero_lingua/search_limit` or when opted in; `--lang=<code>` (`source` for the default language) narrows it to one language. Asks `manage_options`. |
| `wp zero-lingua setup` | Closes the first-run setup of a fresh install without its screen (0.13), and exists only while the setup is owed. `--source=<code>` the language the content is written in (default: the one the install proposed), `--targets=<codes>` the languages to translate into, comma-separated, added hidden from visitors until shown; with neither, the setup is skipped (`--source` alone and an unknown code are errors). Asks `manage_options`. **While the setup is owed on a site without WPML or its tables, every other `wp zero-lingua` command is there but refuses**, saying to run `setup` first: the engine sleeps and nothing it would read or write exists yet; the `zero_lingua_*` functions answer as on a site with one language, and `[zero_lingua_switcher]` prints nothing. **With WPML active or its tables left**, the plugin waits as it does under WPML (L228): the commands are the real ones (`wpml` among them), the functions are not defined and the shortcode is WPML's business. |
| `wp zero-lingua text <list\|set\|delete>` | The corrected texts of plugins and themes, and the translations of strings registered under a group (see *Corrected texts of plugins and themes*). `set <lang> <source> [<text>]` with exactly one of `--domain=<text domain>` (plus `--msgctxt=<gettext context>` for `_x()` — not `--context`, which WP-CLI keeps for itself, and `--forms=<json list>` for a plural) or `--group=<group>`; the site's **default language is accepted**, which is the point. `--draft` stores it without serving it. `delete <lang> <source>` with the same flags; nothing to remove is a refusal. `list` shows one row per language, `--domain=`, `--group=` and `--lang=` narrow it, `--format=table\|json\|csv`. Every verb asks `manage_options`. |
| `wp zero-lingua language <detect\|scan\|list\|only\|dismiss\|swap\|swap-undo>` | Which language content is written in (0.9). `detect [<id>...]` prints what the detector says about posts and writes nothing. `scan` judges every post and term the plugin translates and **stores** the verdicts — the notice, the «EN?» tag and the «Written in another language» filter read them — announcing what is due once per text; `--type=<post type or taxonomy>`, `--limit=<n>`, `--dry-run` stores and announces nothing. `list` prints stored verdicts, `--level=probable,high` by default (`all` for every level), `--lang=<code>`, `--format=table\|json\|csv`. `only <id> --lang=<code> [--term]` publishes a post or a term only in that language and marks it written in it. `dismiss <id> [--term]` says the stored verdict is wrong, until the text changes. `swap <id> --from=<lang> [--kind=p\|t] [--texts=<file>] [--dry-run] [--yes]` swaps an object written in `<lang>` to the site's default language while keeping `<lang>` as an approved translation (`Detect\RoleSwap`), and `swap-undo --run=<id> [--yes]` restores a logged swap run. `detect`, `scan`, `list`, `swap` and `swap-undo` ask `manage_options`; `only` and `dismiss` ask `edit_post` on that post or `edit_term` on that term. |
| `wp zero-lingua wpml <plan\|import\|undo\|status\|unreviewed\|identical\|routes\|confirm\|bridge>` | WPML migration and compatibility bridge (`src/Cli/WpmlCommands.php`). `plan` previews languages, post/term pairs, strings and routes without writing; `import` runs the migration (`--steps=`, `--lang=`, `--dry-run`, `--yes`) and `undo --run=<id> --yes` rolls a run back; `status` reports current state; `unreviewed` lists or approves live-but-unreviewed imported rows; `identical [--apply]` backfills identical registered strings; `routes` inspects or repairs imported routes; `confirm` closes the post-import review state; `bridge <on\|off\|status\|scan>` controls the runtime WPML compatibility shims (see *WPML → Zerø Lingua* below). Asks `manage_options`. |
| `wp zero-lingua set-aside <list\|restore\|discard> [<id>]` | What the 0.8.0 content-key update kept instead of deleting (`Translate\IdentityRekey`, `Translate\MarkupSetAside`). `list` shows the texts set aside — when two old keys of one sentence collided, or when an approved translation no longer fit its source's markup and was put to draft — plus the rows that could not be moved, could not be recognised or were never reached; `--format=table\|json`. `restore <id>` writes a text back as a **draft**, with the lock it had, and sets aside whatever translation stood there first; `discard <id>` lets it go. Asks `manage_options`. |

**Every command demands a user.** `wp` sets no current user, so `current_user_can()`
answers false and every one of them refuses, naming the flag: run them as
`wp --user=<id|login|email> zero-lingua …`. Each asks exactly the capability its
panel twin asks — `edit_posts` to read, `edit_post` on the post it touches,
`manage_options` for anything site-wide and for the exchange — so a mapped or
unprivileged user gets the same answer wp-admin would give them. `translate --all`
and `recollect` ask `manage_options` where the panel asks `edit_posts` per item:
stricter, never looser. Approval follows the same tiers, so a caller who may edit
a post but not publish it queues **drafts**.

**`translate` enqueues; it does not hold a socket open.** One model call is
minutes, and a site-wide run is hours of them — `Core\AiQueue` already owns the
cursor, the advisory lock, the monthly budget stop and the retries, and it keeps
going after the terminal is closed. The command writes the work down and says how
much; WP-cron takes it from there unless `--now` is given.

**Nothing here reads through a translation seam.** `MetaReadGate::isFrontendRead()`
refuses WP-CLI on purpose (a command is a writer, and a meta value read as a
translation and re-collected would land in the memory as the SOURCE). The commands
ask the store and the status walker instead, both of which answer by hash. Anything
you add here must do the same.

Every exit is honest: a refusal is `WP_CLI::error` with a non-zero code, never a
message printed over a silent success.

Two functions exist for these commands and the regression checks, never for a web
request: `zero_lingua_recollector()` gives the re-collect pass this boot wired
(`Core\Recollector`) and `zero_lingua_ai_queue()` the AI work queue (`Core\AiQueue`),
both `null` before boot or while dormant. `wp eval 'zero_lingua_ai_queue()->drain();'`
drains the queue in this process. Both run themselves from WP-cron, so a page never
needs them.

**What the wp-admin notices leave to a terminal** (since 0.10.0, Marco 05-10: the notices
speak to whoever edits the site, so commands, ids and probes live here):

- *«Some work is waiting because this site's scheduled tasks are off»* (`Admin\CronNotice`,
  said once a continuation has been left silent for a day; until then the administrator's pages
  move the work on): the real fix is a system cron that calls `wp-cron.php` every 5
  minutes. To finish the work now, `wp --user=<id> zero-lingua recollect --yes` (the
  re-collect pass, to its end) and `wp --user=<id> zero-lingua translate --now` (the AI
  queue); on a network, add `--url=<this site>`. Not `wp cron event run --due-now`, which
  runs one 20-second step of each.
- *«The database update did not finish»* (`Core\Upgrader`): `wp option get zl_schema_failed`
  names the schema check that failed.
- *«Part of the last update could not finish, so it has stopped»* (`Core\Upgrader`, after
  `Upgrader::TRIES` attempts that threw or killed their request): `wp option get zl_migration_tries`
  names the step (a `Core\Migration::TABLE` flag); the PHP error log has each attempt's error.
  The other steps go on; «Try again», or the next plugin version, runs it again. The walks over every post are no such step:
  they run as the re-collect pass (`wp zero-lingua recollect --dry-run` says how far it is).
- *«The update to <builder> changed something Zerø Lingua relies on, so this is paused»* (`Builders\Probe`):
  `wp option get zl_builder_probe` lists each surface off and the symbols it missed (`Probe::SURFACES`); the PHP
  error log has one line per surface. Probed again on the next Bricks, Etch or Zerø Lingua version.
- *«N translations were set aside during the update»* (`Admin\IdentityNotice`):
  `wp zero-lingua set-aside list`, with `restore <id>` and `discard <id>` (above).
- *«N translations imported from WPML are live but not reviewed yet»* (`Admin\ImportReview`):
  the end of `wp zero-lingua wpml import` prints the detail — the lost links and emphasis,
  the pages paired by length, the translations set aside per language, the product copies
  the close moved to the Trash.

## WPML → Zerø Lingua

A site that migrated from WPML may carry code that still asks WPML's API. The **bridge**
(`wp zero-lingua wpml bridge on`, off by default, never active while WPML itself is)
answers it under WPML's names so the switch can happen first; `wp zero-lingua wpml bridge
scan` lists every call in the active plugins and theme. Rewrite each call with the right
column, then switch the bridge off.

**`wp --user=<id> zero-lingua wpml identical [--apply]`** (0.10.7): a site imported before
0.10.7 has the texts WPML translated as their own source (Catalan «Postres» for «Postres»)
only under their registered string's group, so the page counts them pending. It lists them;
`--apply` writes each one's shared row, approved, as the import does now, logged as a run
that `wp zero-lingua wpml undo --run=<id> --yes` puts back. A second run finds nothing.
Asks `manage_options`.

| WPML | Zerø Lingua | Bridge |
|---|---|---|
| `apply_filters( 'wpml_current_language', null )`, `ICL_LANGUAGE_CODE` | `zero_lingua_current_language()` | answered |
| `apply_filters( 'wpml_default_language', null )` | `zero_lingua_default_language()` | answered |
| `apply_filters( 'wpml_active_languages', null, $args )`, `icl_get_languages()` | `zero_lingua_languages()` | filter answered; `icl_get_languages()` never defined |
| `apply_filters( 'wpml_object_id', $id, $type, true, $lang )`, `icl_object_id()` | `zero_lingua_canonical_id( $id, 'post'\|'term' )` — one post per content, so every language's «translation» is the canonical id | filter answered; `icl_object_id()` never defined |
| `wpml_element_trid`, `wpml_get_element_translations` | `zero_lingua_canonical_id()`, `zero_lingua_languages()`, `zero_lingua_permalink()` | answered (a synthetic group per canonical id) |
| `do_action( 'wpml_switch_language', $lang )` … `( null )` | `zero_lingua_switch_language( $lang )` … `zero_lingua_restore_language()` | answered; `null` undoes the bridge's own switches |
| `icl_t()`, `wpml_translate_single_string`, `icl_register_string()`, `wpml_register_single_string` | `zero_lingua_text()`, `zero_lingua_get_translation()`, `zero_lingua_register_texts()` | answered (`wpml_register_single_string` / `icl_register_string` register without translating); a name the WPML import found registered answers with its registered text's translation whatever text the call passes (0.9.2), as WPML did, and a registration with another text makes that text the name's |
| order meta `wpml_language` | `zero_lingua_order_language( $order )` | mirrored from `_zl_language` on every order save |
| `apply_filters( 'icl_ls_languages', $languages )` | the kept parameters (Settings → language switcher), or `zero_lingua/switcher/items` | not answered; the WPML import copies WPML's «copy parameters» list |
| `do_action( 'wpml_add_language_selector' )` | the Language switcher element (Bricks), the `zero-lingua/switcher` block or `[zero_lingua_switcher]` | answered: prints Zerø Lingua's switcher, drawn from WPML's own settings for that action (list or dropdown, flags, names, current language). The import's `switchers` step (0.9) replaces the Bricks code elements that only make this call, and WPML's shortcodes, block and widget, with Zerø Lingua's, logged for `undo`; a code element that does more, and a call from a theme or plugin file, stay for the bridge |
| `do_action( 'wpml_multilingual_options', $option )` — an option with a copy per language (`<option>_<lang>`; Meta Box settings pages register so) | the option's texts in the memory and its addresses localized, served by path to a page view (0.9.1, `Frontend\OptionTexts`; REST, AJAX, cron and wp-admin read the option as stored, and a write from a page stores the source) | not answered; the import's `options` step lists the paths and carries the copies' texts (a copy's ids, numbers and lists are named in its report, for a person) |
| an «admin text» — keys of a plugin's option that String Translation translates (`_icl_admin_option_names`) | the same: served by path from the memory | not answered; the import's `strings` step carries the translations and its `options` step lists the paths (WooCommerce's settings, the site's name and the price separators are served elsewhere already) |
| `defined( 'ICL_SITEPRESS_VERSION' )`, `class_exists( 'SitePress' )`, `global $sitepress` | `function_exists( 'zero_lingua_current_language' )` | **never defined**: code that checks them takes its no-WPML branch |

## WordPress abilities (0.13, WordPress 6.9+)

On a WordPress with the Abilities API (6.9 and later) Zerø Lingua registers eleven abilities in the
`zero-lingua` category. Each one is the agent tool of the same name and runs its `/mcp/*` route as
the current user: the licence, the permission, the rate limit and the review state are that
route's (`save_translations` writes `auto` where the owner publishes AI without review and a draft
otherwise; `approve_item` and `approve_set` approve within the user's publishing permissions).
Names, descriptions and input schemas come from `deploy/mcp/tools.js` (`src/Abilities/tools.json`,
generated). On an older WordPress nothing is loaded.

| Ability | Tool | Kind |
|---|---|---|
| `zero-lingua/site-status`, `zero-lingua/pending-overview`, `zero-lingua/list-items`, `zero-lingua/item-strings`, `zero-lingua/queue-status`, `zero-lingua/get-settings` | same name with `_` | read (`readonly`) |
| `zero-lingua/save-translations`, `zero-lingua/translate-set`, `zero-lingua/approve-item`, `zero-lingua/approve-set`, `zero-lingua/update-settings` | same name with `_` | write (`approve-*` and `update-settings` marked `destructive`) |

There is no ability for `keep_original`: keeping a text in its original stays with a person (the
npm and remote MCP servers expose all twelve). `translate-set` requires AI permission and a
configured AI provider; `approve-item` and `approve-set` require publishing/reviewer approval
permissions; `update-settings` requires `manage_options`. The abilities carry `show_in_rest` and
`meta.mcp.public` for the MCP Adapter; a listing (`/wp-abilities/v1`, the Adapter; WordPress 7.1+)
shows each only to a user who may run it (one asked by name, and any listing on 6.9–7.0, still
shows it), and running one asks the route's permission. There is no filter: to drop one,
`wp_unregister_ability()` on `wp_abilities_api_init` after priority 10.
## The REST API by language (`?lang=`, 0.13)

For a site built elsewhere from WordPress' REST API (headless, static): ask each language with
`?lang=<code>`, the parameter WPML and Polylang clients already send.

```
GET /wp-json/wp/v2/pages?_embed=1&lang=es
```

- **Where:** a GET or HEAD of `wp/v2/<rest_base>` or `wp/v2/<rest_base>/<id>` — posts, pages, any
  viewable post type or taxonomy shown in REST, media — and WooCommerce's Store API product catalog
  (`wc/store/v1/products`, `wc/store/v1/products/<id>`, `wc/store/v1/products/<slug>`). Unprefixed:
  the `/es/wp-json/…` form is not supported for this.
- **What changes:** `title.rendered`, `content.rendered`, `excerpt.rendered`, the embedded terms
  (`_embed`), `link` (the URL that language serves), `slug` (the last segment of that URL; with a
  permalink structure without the post name, such as `/%post_id%/`, that segment is what it is)
  and the links written inside the HTML — what the page in that language serves, approved and live only
  (and on `wc/store/v1/products`, translated product names, descriptions, permalinks, served `slug`,
  and local attribute values).
- **Asked back:** `?slug=` takes the slug that language serves (`pages?slug=enlaces&lang=es`,
  `wc/store/v1/products?slug=camiseta&lang=es`, or `/wc/store/v1/products/camiseta?lang=es`); a slug
  no route knows is read as the source spells it. `?search=` finds the text the language serves.
- **Two fields more**, on every viewable type, taxonomy, and `wc/store/v1/products` response, only on a request that asks `?lang=`:
  `lang` (the code) and `translations` — `{ "en": 12, "es": 12 }`, every live language the object
  exists in, the same id in each (one post, its translations on top), the shape Polylang Pro's
  clients group by. The source language asked by name (`?lang=en`) answers the source with both
  fields. A term left out of a language still answers there (term listings are not narrowed), with
  `lang` naming it and `translations` without it.
- **Ignored, as if absent:** `context=edit` (in the query or a JSON body), any write (POST, PUT,
  PATCH, DELETE, `_method` or a method-override header), autosaves, revisions, other namespaces
  (cart, checkout and non-product `wc/store` routes, a plugin's own; `?rest_route=` is the route judged, as WordPress runs it), a call from
  wp-admin or a builder's canvas, an unknown code or a language not live. `raw` never changes.
- **Absent from the language:** a post restricted from it answers 404 by id and leaves the listing
  (`X-WP-Total` counts without it). Permissions are core's: drafts, private and protected posts
  answer as without `?lang=`.
- **Caching:** the language is in the URL, so every cache keys it apart; the answer also carries
  `Vary: Referer, X-Zero-Lingua-Language`. Core caches no REST answer.
- **Rebuilding a built site when a translation changes:** listen to `zero_lingua/translation_purge`
  (see Actions), which names the posts whose served text may have changed. Approving a translation
  (bar, console, agent) fires it at the end of that request; an AI draft over an untranslated text does not:

  ```php
  add_action( 'zero_lingua/translation_purge', function ( $post_ids ) {
      wp_remote_post( 'https://builder.example/hooks/rebuild', array( 'blocking' => false, 'body' => array( 'posts' => implode( ',', $post_ids ) ) ) );
  } );
  ```
- **Not translated:** `alt_text` and SEO fields only to an anonymous read (as for a page's own call).

## The request, as another plugin sees it

A translated URL is resolved by rewriting the request to the SOURCE path so
WordPress can find the post, and the rewrite is handed back the moment the parser
is done — on `parse_request`, at `PHP_INT_MIN`, before any other listener on that
hook. So from `parse_request` onwards, and on `template_redirect`, `wp`, `wp_head`
and everything after them:

| Read | Answers |
|---|---|
| `$_SERVER['REQUEST_URI']` | the URL the visitor asked for, prefix and all |
| `$wp->request` | the same, in core's shape — home-relative, unslashed, no query (since 0.6.4) |
| `home_url()` | the front door of the language being served, e.g. `https://site/de/` |
| `home_url( '/some/path/' )` | core's answer, unprefixed — a path is a resource, and resources are localized by the permalink filters, not here |

Match redirect rules and rewrite conditions against either of the first two. What
the parser was HANDED — the source path — is not readable from `$_SERVER` and is
not meant to be; if you genuinely need it, `ZeroLingua\Routing\Router::sourceRequest()`
answers with it.

## Translated URL bases, as another plugin sees them

Since 0.9 the URL bases a site translates are stored per KIND — a post type's base
(`post:<type>`), its archive (`archive:<type>`), a taxonomy (`tax:<taxonomy>`), the
permalink prefix (`front`), `author`, `search` and a WooCommerce endpoint
(`endpoint:<key>`) — and the DEFAULT language can have one too, once the site owner
saves it in Settings → URLs & SEO and while the default language is served without a
prefix. That one is not a rewrite of ours: it is applied where WordPress takes its
own, so from `init` onwards WordPress itself answers with it.

| Read | Answers |
|---|---|
| `get_post_type_object( $type )->rewrite['slug']` | the default language's base (`servicio`), when the owner translated it |
| `get_post_type_object( $type )->has_archive` | the archive's base; a `true` archive whose post base moved without it is pinned to the base it had, as a string |
| `get_taxonomy( $tax )->rewrite['slug']` | the default language's taxonomy base |
| `WC()->query->get_query_vars()` | the default language's endpoint slugs (`woocommerce_get_query_vars`, priority 20) |
| `get_permalink()`, `get_term_link()`, `wc_get_endpoint_url()` | the URL in the language being served, as always |

The address a base had before answers a 301 to the new one on a 404 (query string
kept), and a WooCommerce endpoint's previous slug stays registered as an alias with
the same 301 — so links built before the change keep landing. Every other language
keeps the base WordPress REGISTERED unless it has a translation of its own.
Deactivating the plugin hands the rewrite rules back to what the site registers.

There is no filter for the bases: they are site configuration, edited in the panel
and stored in `zl_url_bases`, like the language prefixes.

## What there is deliberately NO hook for

Named so nobody adds one casually:

- **The approved-only serving rule.** A live language serves approved translations
  and falls back to source. That is the product's central promise; a filter would
  make it configurable and therefore unverifiable.
- **The content-hash rule.** Changing how a string is identified orphans every
  stored translation in every install. It needs a migration, not a filter — see the
  golden vectors in `tests/unit/ContentKeyGoldenTest.php`.
- **The authorization tiers.** `canApproveHash()` / `canTranslateHash()` are
  capability logic; WordPress already has `user_has_cap` for legitimate overrides.
