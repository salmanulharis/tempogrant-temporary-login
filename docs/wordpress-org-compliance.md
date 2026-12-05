# WordPress.org compliance checklist — TempoGrant – Temporary Login 1.0.0

Research date: 2026-12-02; updated 2026-12-05 for the first review (see *Review findings*). Statuses: **PASS**, **FAIL**, **WARNING**, **N/A**, **MANUAL** (needs a person). "Req." marks
requirements the directory states as mandatory; "Rec." marks recommendations.

Sources (read on the research date):

| Key | Source |
|---|---|
| DPG | https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/ |
| CI | https://developer.wordpress.org/plugins/wordpress-org/common-issues/ |
| SVN | https://developer.wordpress.org/plugins/wordpress-org/how-to-use-subversion/ |
| AST | https://developer.wordpress.org/plugins/wordpress-org/plugin-assets/ |
| RDM | https://developer.wordpress.org/plugins/wordpress-org/how-your-readme-txt-works/ |
| FAQ | https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/ |
| MAKE | https://make.wordpress.org/plugins/ (2026-09-09: automated security review and 6-hour cooldown for every release) |
| SEC | https://developer.wordpress.org/apis/security/ |
| PC | https://wordpress.org/plugins/plugin-check/ (Plugin Check 2.2.0) |
| NON | https://developer.wordpress.org/apis/security/nonces/ |
| CGL | https://developer.wordpress.org/reference/functions/wp_cache_get_last_changed/ (`@since 4.7.0`) |
| CSL | https://developer.wordpress.org/reference/functions/wp_cache_set_last_changed/ (`@since 6.3.0`) |

## Guidelines (DPG 1–18)

| # | Requirement | Type | Status | Evidence |
|---|---|---|---|---|
| 1 | GPL-compatible licence | Req. | PASS | `License: GPL-2.0-or-later` (header) / `GPLv2 or later` (readme). No third-party code. |
| 2 | Developer responsible for all files | Req. | PASS | Every shipped file is original; ZIP built from an allowlist. |
| 3 | Stable version available from the directory | Req. | PASS | `Stable tag: 1.0.0` = `tags/1.0.0`. |
| 4 | Human-readable code, public source and build tools | Req. | PASS | No minified/compiled/obfuscated code; JS/CSS shipped as written. Nothing is built, so the shipped files are the source (the GitHub repository being private does not matter). |
| 5 | No trialware | Req. | PASS | Everything is free; no locked features. |
| 6 | SaaS must be documented | Req. | N/A | No external service. |
| 7 | No tracking without consent | Req. | PASS | No outbound HTTP at all (`wp_remote_*`, curl, sockets: none). |
| 8 | No remote code / external updates | Req. | PASS | No update checker, no remote assets. |
| 9 | Legal and honest | Req. | PASS | Readme states limitations honestly. |
| 10 | No unsolicited credit links | Req. | PASS | None. |
| 11 | No dashboard hijacking; site-wide notices dismissible | Req. | PASS | Upgrade notices only on the Plugins screen, `is-dismissible`; other notices only on TempoGrant's own screen or (for temporary users) the two locked settings screens, also dismissible; assets only on TempoGrant's screen and sign-in page; all CSS scoped to plugin wrappers; no ads/upsells. Security warnings (full access, legacy plugin still active) kept. |
| 12 | Readme not spammy; ≤ 5 tags | Req. | PASS | 5 tags, no keyword stuffing. |
| 13 | No bundled core libraries | Req. | PASS | Uses core `wp-api-fetch`, `wp-i18n`, `wp-a11y`; bundles nothing. |
| 14 | Avoid frequent commits | Rec. | MANUAL | Release discipline. |
| 15 | Version increments; trunk readme current | Req. | PASS | 1.0.0 everywhere (header, constant, readme, POT, build check, workflow check). |
| 16 | Complete plugin at submission | Req. | PASS | Production-ready ZIP, no placeholders. |
| 17 | Trademarks / project names | Req. | MANUAL | "TempoGrant" is an invented name; no directory conflict found. No trademark-register search was done. |
| 18 | Directory reserves rights | — | N/A | Policy. |

## Common rejection reasons (CI) and other checks

| Area | Status | Evidence / action |
|---|---|---|
| Unique prefix (≥ 4 chars; not `wp_`, `_`, `__`) | PASS | `tempogrant_`, `TEMPOGRANT_`, namespace `TempoGrant\TemporaryLogin`; PHPCS PrefixAllGlobals clean. Deprecated `sectl_*` hook names only exist as `apply_filters_deprecated`/`do_action_deprecated` bridges and accepted request parameters. |
| Sanitize / validate / escape / nonces / capabilities | PASS | PHPCS (WordPress standard) clean; independent security review; HTTP security suite. |
| `$wpdb->prepare()` | PASS | All queries prepared (`%i` identifiers). |
| Direct file access | PASS | Every PHP file has an `ABSPATH`/`WP_UNINSTALL_PLUGIN` guard (checked file by file in the ZIP). |
| HEREDOC/NOWDOC, short tags | PASS | None in shipped code. |
| Calling files remotely / CDNs | PASS | None. |
| Libraries already in core | PASS | None bundled. |
| Text domain = slug, string literals | PASS | `tempogrant-temporary-login`; PHPCS I18n rule. No `load_plugin_textdomain` (not needed on WordPress.org). |
| Main file = slug | PASS | `tempogrant-temporary-login/tempogrant-temporary-login.php`. |
| Headers complete | PASS | Name, Description, Version, Requires at least/PHP, Author, Author URI, License, Text Domain, Domain Path. |
| Readme validates | PASS | Plugin Check readme checks pass; short description 145 chars (≤ 150). |
| Contributors = real WordPress.org usernames | PASS | `Contributors: techbysh` (profile https://profiles.wordpress.org/techbysh/ verified 2026-12-02). Submit from this account. |
| No placeholders | PASS | `Author: techbysh`, `Author URI: https://profiles.wordpress.org/techbysh/`. |
| Tested up to | PASS | `7.1` (current release 7.1.5). Tested on 7.1.5 and 6.2. |
| Stable tag not `trunk`, matches version | PASS | `1.0.0`. |
| Licence declared and consistent | PASS | Header and readme both GPLv2-or-later. |
| Changing active plugins | PASS | TempoGrant never changes any plugin's activation status. (Rollback deactivates only TempoGrant itself.) |
| Interfering with another plugin | PASS (documented) | Only after an administrator approved the upgrade from Secure Temporary Login (the plugin's own previous name, never on WordPress.org), while that approved upgrade is running or after it completed, and only while that plugin is still active, TempoGrant skips that plugin's own `plugins_loaded` boot callback (`Migration::suppress_legacy()`) so two plugins never enforce the same accounts. Before approval it never interferes (regression-tested); activation status is never changed; the notice links to core's own deactivation. No guideline prohibits this. Disclosed in the readme FAQ "Does TempoGrant change other plugins?", in README.md (*Coexistence and the old plugin*) and in the submission's Additional Information. |
| Update checker / phone home | PASS | None. |
| External services documented | N/A | None used (readme FAQ says so). |
| Unneeded / not-permitted files | PASS | ZIP: 41 runtime files only (see manifest in the release report). |
| Trademarks in slug | PASS | Slug starts with the invented brand. |
| ZIP ≤ 10 MB | PASS | 138,413 bytes, 41 files (GitHub release asset, SHA-256 `e998e59f2e7f5d5649925e70eb05a94976c42faaf1eb869aa3180ee2a89701e0`). |
| Plugin Check (static + runtime) | PASS | Final 1.0.0 build (2026-12-06, Plugin Check 2.2.0, WordPress 7.1.5 / PHP 8.4, ZIP installed): `--include-experimental --include-low-severity-errors --include-low-severity-warnings` with runtime checks → “No errors found.” Plugin Check itself requires WordPress 6.3+, so it cannot run on 6.2; its `wp_functions_compatibility` check (run separately as well) compares every call with the declared minimum 6.2 and reports nothing. The ZIP published by the release workflow has the same 41 files, verified file by file. |
| Uninstall | PASS | `uninstall.php` disables all temporary accounts, removes data only where the site opted in. |
| Accessibility | PASS | axe-core WCAG 2.1 A/AA, desktop and 390 px. |
| Readme size (“larger than 10k may result in errors”, RDM summary) | WARNING | readme.txt ≈ 13.5 KB; the parser accepted it (Plugin Check). Not a stated rejection reason; trim if the directory page shows truncation. |

## Assets (AST)

| Check | Status |
|---|---|
| `icon-128x128.png`, `icon-256x256.png`, `icon.svg` (PNG fallback present), ≤ 1 MB | PASS (2.6 KB, 6.1 KB, 0.6 KB) |
| `banner-772x250.png`, `banner-1544x500.png`, ≤ 4 MB | PASS (34 KB, 76 KB) |
| `screenshot-1…8.png`, lowercase, ≤ 10 MB, one caption each | PASS (8 files, 107–289 KB, 8 captions) |
| Placed in SVN `/assets/` (not trunk) | PASS (see `docs/release-and-svn.md`) |
| No sensitive data | PASS — fictional names, `example.com`, RFC 5737 IPs; the link in screenshot 4 belonged to a deleted throwaway site. |

## Naming and slug

* Slug `tempogrant-temporary-login`: no active plugin, no search hit for "tempogrant"/"tempo grant" (directory API,
  2026-12-02). Closed plugins cannot be checked publicly. The slug is fixed at approval; it can be changed once
  after submission (FAQ).
* "Temporary login" is a crowded category; the reviewer may ask what is distinctive (FAQ). Answer: restricted
  access by default, fragment-only tokens, Super Admin boundaries, activity log, all free.

## Review findings (first review; corrections included in 1.0.0)

First review e-mail, 2026-12. Each item was reproduced or disproved in isolated environments (private MariaDB 11.4,
Redis object cache, WordPress 6.2.0 on PHP 7.4.33 and 7.1.5 on PHP 8.4.15, single site and Multisite); the live
development site was not used.

| # | Reviewer finding | Verdict | Root cause / evidence | Resolution |
|---|---|---|---|---|
| 1 | Legacy importer: `_wtlwp_expire` (`includes/integrations/class-legacy-importer.php`) | **Defect, fixed** | In Temporary Login Without Password 1.9.12 the meta holds a GMT timestamp for fixed/custom expiries, but for “after access” modes it holds the mode key (`hour`…`month` + `_after_access`) until the first sign-in replaces it with `now + duration`; “disable” sets it to now. 1.0.0 treated a used after-access account as never started, so the import was active and the countdown restarted on the next use (reproduced: used `day_after_access` → active, new 24 h window). | Status/mode/expiry derived from `_wtlwp_expire` + `_wtlwp_last_login` + `_wtlwp_login_count`; anything missing, malformed, out of range, past or ambiguous imports expired with a note; use count and timestamps preserved; never reactivates. 68 regression checks. |
| 2 | Nonces / permissions | **Hardened** | Every admin entry point (admin-post tools, upgrade, settings, REST, bulk, CLI) already checked a nonce and a capability; the HTTP suite now proves each one separately (missing, invalid, expired, other user's, other session's nonce; user without permission; direct request). Gap: signed-out sign-in nonces are not browser-bound in WordPress (user 0, no session token — NON). Bulk handler relied on the menu capability. | Sign-in nonce bound to a random HttpOnly `SameSite=Lax` per-browser cookie; GET never signs in; token authentication unchanged. Explicit capability check and action allowlist in the bulk handler. |
| 3 | `wp_cache_get_last_changed()` needs WordPress 6.3 | **Not reproducible** | The function is `@since 4.7.0` (CGL); only the setter is 6.3 (CSL) and TempoGrant does not call it. Static audit of every called function/hook against the 6.2 core source: none newer than 6.2 (`$wpdb->prepare( '%i' )` is 6.2). Genuine 6.2.0 + PHP 7.4.33 with `WP_DEBUG`: upload, activate, create, deactivate, reactivate, migrate, delete with data removal — 20/20, no fatal, warning, notice or activation output, with and without Redis. Tables use the site charset/collation; Multisite per-site tables verified. Plugin Check `wp_functions_compatibility` passes. | Minimum stays 6.2. |
| 4 | Guideline 11 (notices, assets) | **Mostly compliant; small fixes** | Notices were already contextual and dismissible; scripts/styles enqueued only on TempoGrant's screen and the sign-in page. Four CSS selectors were global. | Selectors scoped; temporary-user notice dismissible. |

### Final test results (1.0.0, 2026-12-06)

| Suite | Environment | Result |
|---|---|---|
| Lifecycle via the admin UI, GitHub release ZIP (upload, activate, grant, sign-in, deactivate, reactivate, uninstall with data removal, debug log) | 6.2.0 / PHP 7.4.33 + Redis; 7.1.5 / PHP 8.4.15 | 20/20 each |
| Plugin Check 2.2.0, static + runtime, experimental and low-severity included | 7.1.5 / PHP 8.4 (Plugin Check needs 6.3+) | No errors |
| PHPCS (WordPress standard), PHPCompatibility 7.4+ | — | 0 violations |
| PHP lint | 7.4, 8.4 | clean |
| Legacy import | 6.2 / 7.4 and 7.1.5 / 8.4 | 68/68 each |
| Integration | 7.1.5 + WooCommerce | 137/137 |
| HTTP security (incl. sign-in CSRF and every admin entry point) | 6.2 + Redis, 7.1.5, 7.1.5 + WooCommerce | 88/88 each |
| E-mail | 7.1.5 | 18/18 |
| Multisite isolation | 7.1.5 network | 25/25 |
| Upgrade from Secure Temporary Login (single, scenarios, network, per-site) | 6.2 + Redis and 7.1.5 | 61/61, 61/61, 14/14, 18/18, 15/15 |
| Browser + accessibility (axe-core WCAG 2.1 A/AA) | 7.1.5; 6.2 | 66/66; 64/65 (core `unload` note below) |
| Release workflow (tag, version, PHP 7.4 lint, build, ZIP verification) | GitHub Actions | success; ZIP files identical to the tagged commit |

Browser note: the WordPress 6.2 admin logs a Chrome “Permissions policy violation: unload” from core's own
`jquery-migrate`/`utils` bundle, also with TempoGrant deactivated; TempoGrant's JavaScript does not use `unload`, and
7.1.5 shows none.
