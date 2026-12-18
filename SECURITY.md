# Security Policy

## Supported Versions

Security fixes are released for the current active branch:

| Version | Supported |
| --- | --- |
| `1.0.x` / `1.0.0-beta.x` | Yes |
| `< 1.0.0-beta.1` | Update to latest |

## Reporting a Vulnerability

If you discover a security issue in Zerø Lingua, please report it privately before public disclosure:

- Email: `support@zerolingua.studio`
- Include: plugin version, WordPress and PHP versions, builder/plugins involved, and minimal steps to reproduce.

We review every report promptly and coordinate a fix before publishing details.

## Security Architecture Summary

- **Ed25519 signed updates:** Every release manifest (`version|download_url|sha256`) is signed offline with an Ed25519 key. WordPress verifies both the cryptographic signature and the ZIP SHA-256 against the public key compiled into the plugin before accepting an update.
- **Self-hosted data:** Translations live in your own WordPress database (`zl_*` tables). Visitor page renders make zero external HTTP calls.
- **Reviewer invitation links:** Time-limited tokens are stored only as SHA-256 hashes, scoped to assigned languages under a dedicated `zero_lingua_reviewer` role with `wp-admin` blocked and site-wide settings/resync unavailable.
- **Remote MCP and OAuth 2.1:** Remote agent access uses OAuth 2.1 with PKCE and separated permission scopes (`read`, `translate`, `approve`, `configure`). Local agents use WordPress Application Passwords.
- **Write-path sanitization:** All human, AI, XLIFF, and importer writes pass through server-side HTML and URL sanitization (`wp_kses`, allowed protocols) and capability checks.
