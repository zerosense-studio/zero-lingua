# Zerø Lingua

Multilingual layer for WordPress. Keep one canonical post per page and serve translated server-side HTML (SSR) from local `zl_*` database tables, with no post duplication and no external translation proxy.

- Website: [zerolingua.studio](https://zerolingua.studio/)
- Documentation: [zerolingua.studio/docs](https://zerolingua.studio/docs/)
- Compatibility matrix: [zerolingua.studio/docs/compatibility](https://zerolingua.studio/docs/compatibility/)
- Performance and security: [zerolingua.studio/docs/performance-security](https://zerolingua.studio/docs/performance-security/)
- WPML alternative and benchmark: [zerolingua.studio/wpml-alternative](https://zerolingua.studio/wpml-alternative/)
- Public roadmap: [zerolingua.studio/roadmap](https://zerolingua.studio/roadmap/)
- Changelog: [CHANGELOG.md](CHANGELOG.md)
- Public hooks and developer API: [HOOKS.md](HOOKS.md)
- Security policy: [SECURITY.md](SECURITY.md)

## Overview

- **Single source of truth:** One WordPress post per page, with translations stored by content hash in local `zl_*` tables.
- **Server-side rendered HTML:** Translated slugs, reciprocal `hreflang` with `x-default`, localized canonicals, translated JSON-LD graphs, and multilingual XML sitemaps.
- **Structural builder support:** First-class support for Bricks 2.4+, Elementor 3.20+, Gutenberg (WordPress 6.8+), and EtchWP, plus a server-HTML fallback for other themes and builders.
- **Custom fields, WooCommerce, and SEO:** Meta Box, ACF, JetEngine, Pods, WooCommerce (single catalog, order language, localized order emails, endpoints), WS Form, SureCookie, Slim SEO, Yoast SEO, Rank Math, and SEOPress.
- **Built-in page cache purge:** Automatic per-URL purge for 11 page caches including LiteSpeed Cache, FlyingPress, WP Rocket, Nginx Helper, and W3 Total Cache.
- **Client review links:** Share time-limited review links for specific languages without creating `wp-admin` accounts.
- **Freemium, GPL-3, BYO-key:** Manual translation, SEO, WooCommerce, review links, WPML importer, and full export (JSON, XLIFF, CSV) are free on unlimited sites. An optional lifetime Pro license unlocks AI translation (using your own Claude, OpenAI, Gemini, or DeepL key), image text translation, and MCP / WordPress Abilities.

## Requirements

- WordPress 6.5+ (6.8+ for structural Gutenberg block support)
- PHP 8.2+

## Installation

Download the latest signed release ZIP from [updates.zerolingua.studio/zero-lingua.zip](https://updates.zerolingua.studio/zero-lingua.zip) and upload it under **Plugins > Add New > Upload Plugin** in WordPress.

## About This Repository

This repository is the public distribution mirror of the exact GPL-3 plugin source published in each signed release of Zerø Lingua by [Zerø Sense](https://zerosense.studio/). Development and internal test labs run in a private workspace; every release here matches the distributed plugin ZIP.

## License

GPL-3.0-or-later. See [LICENSE](LICENSE).
