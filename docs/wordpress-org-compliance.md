# WordPress.org compliance checklist — TempoGrant – Temporary Login 1.0.0

Research date: 2026-12-02; updated 2026-12-05 for the first review and 2026-12-10 for the second review (see *Review findings*). Statuses: **PASS**, **FAIL**, **WARNING**, **N/A**, **MANUAL** (needs a person). "Req." marks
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
| 6 | SaaS must be documented | Req. | PASS | 1.1.0: one optional service (deactivation feedback via Google Apps Script), documented in readme → External services with what, when, where, the developer's plugin privacy policy (https://www.techbysh.com/policy/wordpress-plugins/, linked from the dialog too since 1.1.0-rc.2) and the Google privacy policy and terms. |
| 7 | No tracking without consent | Req. | PASS | 1.1.0: the only outbound request is the deactivation feedback, sent only after the administrator chooses a reason and clicks **Send & deactivate**; skipping, cancelling, bulk deactivation and WP-CLI send nothing; site address and e-mail only with the separate contact checkbox; the request uses its own user agent (core's default contains the site address). 1.0.0: no outbound HTTP (`wp_remote_*`, curl, sockets: none in the code). Runtime-verified: every request made while TempoGrant code is on the call stack is logged during the lifecycle suite (activation, screens, deactivation, uninstall): none. The language field gives core a local translations list, so `wp_dropdown_languages()` no longer asks api.wordpress.org (second review, item 6). |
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
| Tested up to | PASS | `7.2` (current release 7.2, 2026-12-10). Tested on 7.2 and 6.2.0. |
| Stable tag not `trunk`, matches version | PASS | `1.0.0`. |
| Licence declared and consistent | PASS | Header and readme both GPLv2-or-later. |
| Changing active plugins | PASS | TempoGrant never changes any plugin's activation status. (Rollback deactivates only TempoGrant itself.) |
| Interfering with another plugin | PASS (documented) | Only after an administrator approved the upgrade from Secure Temporary Login (the plugin's own previous name, never on WordPress.org), while that approved upgrade is running or after it completed, and only while that plugin is still active, TempoGrant skips that plugin's own `plugins_loaded` boot callback (`Migration::suppress_legacy()`) so two plugins never enforce the same accounts. Before approval it never interferes (regression-tested); activation status is never changed; the notice links to core's own deactivation. No guideline prohibits this. Disclosed in the readme FAQ "Does TempoGrant change other plugins?", in README.md (*Coexistence and the old plugin*) and in the submission's Additional Information. |
| Update checker / phone home | PASS | None (the feedback request is user-initiated, see 7). |
| External services documented | PASS | 1.1.0: readme → External services (Google Apps Script, deactivation feedback, Techbysh plugin privacy policy); FAQ updated. |
| Unneeded / not-permitted files | PASS | ZIP: 41 runtime files only (see manifest in the release report). |
| Trademarks in slug | PASS | Slug starts with the invented brand. |
| ZIP ≤ 10 MB | PASS | 139,248 bytes, 41 files (GitHub release asset of the replaced `v1.0.0`, 2026-12-10, commit `d3c2cbd`, SHA-256 `d8055e007470008d7871a6660b946ddd2b016207c471af57d762c09dba616169`; its files are identical to the locally tested build). |
| Plugin Check (static + runtime) | PASS | Second-review build (2026-12-10, Plugin Check 2.2.0, WordPress 7.2 / PHP 8.4, ZIP installed; first-review build likewise on 7.1.5): `--include-experimental --include-low-severity-errors --include-low-severity-warnings` with runtime checks → “No errors found.” Plugin Check itself requires WordPress 6.3+, so it cannot run on 6.2; its `wp_functions_compatibility` check (run separately as well) compares every call with the declared minimum 6.2 and reports nothing. The ZIP published by the release workflow has the same 41 files, verified file by file. |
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

## Review findings (second review, 2026-12-10; corrections included in 1.0.0)

The reviewer repeated the compatibility finding. Although `wp_cache_get_last_changed()` is `@since 4.7.0` (CGL), the
dependency was removed rather than argued again, and the review's activation checklist was re-run in new isolated
environments (private MariaDB 11.5, Redis 7 with the Redis Object Cache 3.1.1 drop-in, WordPress 6.2.0 on PHP 7.4.33
and 7.2 on PHP 8.4.0, single site and subdirectory Multisite, `WP_DEBUG` + `WP_DEBUG_DISPLAY` + `WP_DEBUG_LOG`).

| # | Reviewer finding / check | Verdict | Resolution |
|---|---|---|---|
| 5 | `Grant_Repository::cache_key()` calls `wp_cache_get_last_changed()` (said to need 6.3) | **Changed** (function exists since 4.7, but the dependency is gone) | The cache generation is now the plugin's own key (`tempogrant_generation` in the global group `tempogrant_grants`), read with `wp_cache_get()`, created with `wp_cache_add()` (first writer wins, others adopt it) and retired with `wp_cache_set()` of a new random value: only APIs from WordPress 2.x, no polyfill. The repository registers the group as network-wide itself, so activation, deactivation and uninstall (which can run before `Plugin::load()`) use the same Multisite-wide generation. Table installation starts a new generation, so a persistent cache that outlives an uninstall cannot serve old rows under reused IDs. Unchanged: every authorization read (sign-in, session checks, REST/admin/CLI actions, activation) bypasses the cache, and sign-in still depends on the atomic `consume()` UPDATE, so a stale or lost cache can never restore expired or revoked access. No call to either `last_changed` function remains in the production code (checked in the extracted ZIP). |
| 6 | Activation checklist: no automatic external requests (found by the new runtime HTTP log) | **Fixed** | Not at activation: TempoGrant's own screen called core's `wp_dropdown_languages()` without a translations list, which makes core request one from api.wordpress.org whenever its 3-hour transient is empty (core's profile screen behaves the same). The screen now passes core's cached list if present, otherwise the installed locales: zero requests (verified with a request log on a site with a second language installed and no cached list). |
| 7 | Activation checklist: debug output, tables, dependency checks, assets, CSS | **Compliant** | Activation, deactivation, reactivation and uninstall via the admin UI print nothing (no PHP message, no “unexpected output”); `debug.log` stays empty on 6.2/PHP 7.4 and 7.2/PHP 8.4 (only WP-CLI's own PHP 8.4 deprecations, outside WordPress). Tables use `$wpdb->get_charset_collate()` and dbDelta formatting; they are network-wide (`base_prefix` + `blog_id` column) by design so one grant table serves the network. Requirements (WordPress 6.2, PHP 7.4) are enforced by the headers; optional features check before use (`sodium_*`, WooCommerce, WP-CLI). Scripts/styles load only on TempoGrant's screen and sign-in page (dashboard verified free of TempoGrant assets); CSS scoped as in the first review. |
| — | Readme | Updated | `Tested up to: 7.2` (WordPress 7.2 was released after the first review; Plugin Check flagged 7.1). Version stays 1.0.0. |

### Test results (second review, 2026-12-10; exact production ZIP)

| Suite | Environment | Result |
|---|---|---|
| Lifecycle via the admin UI: upload ZIP, activate, tables/collation, 4 grants, sign-ins, revocation across separate requests and two browsers, cached reads after revocation, screens and asset scoping, deactivate with grants (sessions end), expiry while inactive with a stale cached copy, reactivate with active/expired/revoked grants, uninstall with data removal, reinstall over a surviving object cache (reused grant ID not served stale), uninstall again, outbound-request log, `debug.log` | 6.2.0/PHP 7.4.33 and 7.2/PHP 8.4.0; with and without Redis | 38/38 in each of the 4 combinations |
| Same, Multisite (per-site activation and reactivation on a sub-site, then network activation) | 6.2.0 and 7.2 networks; with and without Redis | 45/45 in each of the 4 combinations |
| Final ZIP (after the readme update): lifecycle | 6.2.0 + Redis; 7.2 | 38/38; 38/38 |
| Integration incl. 13 new cache regression checks (+1 Multisite-only: same generation on every site, invalidation from any site) | 6.2 + Redis; 7.2 | 148/148 each (WooCommerce checks not applicable) |
| Integration on Multisite (suite is single-site) | 6.2 network, with/without Redis | all 14 cache checks pass; the same 11 capability-matrix checks fail with the previous 1.0.0 ZIP (core reserves plugin capabilities and `unfiltered_html` to Super Admins on Multisite) |
| HTTP security | 6.2 + Redis; 7.2 | 88/88 each |
| Upgrade from Secure Temporary Login 1.0.1 (single with object cache, scenarios, network, per-site) | 6.2.0 | 61/61, 14/14, 18/18, 15/15 |
| Plugin Check 2.2.0, static + runtime, experimental and low-severity included | 7.2 / PHP 8.4 | No errors found |
| PHPCS (WordPress standard), PHPCompatibility 7.4+ | — | 0 violations |
| PHP lint of every shipped file | 7.4 | clean |

Not re-run in this round (no affected code): e-mail suite; legacy import suite. Browser + accessibility suite: not
re-run (headless browser unavailable in the test environment); the changed language field renders the same `select`
(id, name and options verified in the HTML).

## Post-approval audit (2026-12-13)

The plugin was approved by the WordPress.org Plugins Team; SVN https://plugins.svn.wordpress.org/tempogrant-temporary-login
was created with empty `trunk/`, `tags/` and `assets/` (r3865501). Before the first deployment:

| Check | Result |
|---|---|
| Approved package = GitHub release `v1.0.0` | Remote tag `v1.0.0` → commit `d3c2cbd`; release published, not a pre-release; asset SHA-256 `d8055e00…6169` matches its `.sha256` file and GitHub's upload digest. |
| Release ZIP = rebuild of the tag | `build/build-zip.php` at `d3c2cbd`: 41 files, identical contents. |
| Version, Stable tag, slug, text domain | `1.0.0` in header, `TEMPOGRANT_VERSION`, `Stable tag` and changelog; folder and main file `tempogrant-temporary-login`; `Text Domain: tempogrant-temporary-login`. |
| Review corrections preserved | No plugin file changed since `d3c2cbd` (only this checklist); integration (148/148) and HTTP security (88/88) suites, which cover review items 1–6, pass on WordPress 6.2 / PHP 7.4 and 7.2 / PHP 8.4. |
| Plugin Check 2.2.0 (static + runtime, experimental, low severity) | No errors found (WordPress 7.2 / PHP 8.4). |
| PHPCS (WPCS 3.4.1, PHPCompatibilityWP 2.1.8, PHP 7.4+) | 0 violations. |
| Lifecycle from the ZIP (install, activate, temporary sign-in, deactivate, reactivate, uninstall; debug log; outbound requests) | 14/14 on WordPress 6.2 / PHP 7.4.33 and 7.2 / PHP 8.4.28; no outbound request from TempoGrant. |
| Assets | Icons 128/256 px + SVG, banners 772×250 and 1544×500, 8 screenshots (2560×1920) for 8 captions; unchanged since the approved tag. |
| Deployment dry-run against the live SVN (anonymous, no commit) | 118 pending changes: 41 files in `trunk/`, `tags/1.0.0` copied from trunk, 13 files in `assets/`. |

Deployment and the permanent release rules: `docs/release-and-svn.md`.

**Released 2026-12-13:** SVN r3865667 (`trunk/`, `tags/1.0.0`, `assets/`), deployed by the workflow from the
unchanged `v1.0.0` release and verified file by file; the directory serves 1.0.0 and its download contains the same
41 files. Record: `docs/release-and-svn.md` → Deployment record.

## 1.1.0: optional deactivation feedback (released 2026-12-15)

Merged into `main` on 2026-12-13; not part of the published 1.0.0 package. When an administrator clicks
TempoGrant's own Deactivate / Network Deactivate link on the Plugins screen, a dialog asks why. **Skip & deactivate**
deactivates at once without any request; **Cancel**, × , Esc and a backdrop click keep the plugin active; **Send &
deactivate** sends the answer and deactivates as soon as the site has acknowledged it (1.5 s at most). Bulk
deactivation and WP-CLI are not intercepted, and without JavaScript or `<dialog>` support the link works as before.

| Area | Implementation |
|---|---|
| Capability | Dialog only for users who can deactivate TempoGrant on that screen (`deactivate_plugin`; network admin: `manage_network_plugins`, only when network-active; nothing on a sub-site when network-active); never for temporary users. AJAX: nonce (`check_ajax_referer`), `activate_plugins` or `manage_network_plugins`, not a temporary user. |
| Validation | Reason from a fixed list (otherwise 400, nothing sent); free text only for reasons with a text field, `sanitize_textarea_field`, 1000 characters; contact flag `'1'` only; one answer per user per minute. All output escaped. |
| Data | Reason, text, the fixed plugin slug `tempogrant-temporary-login` (not derived from the install folder) and version, WordPress and PHP versions, locale, multisite yes/no; with the contact checkbox, the site address and the **current user's** e-mail (shown in the checkbox label), not the site's admin e-mail. Theme not collected. Nothing stored on the site except the one-minute throttle transient. |
| Delivery | Server answers the browser first and posts to the endpoint on `shutdown` (`fastcgi_finish_request`/`litespeed_finish_request` when available), timeout 5 s, no redirects, user agent `TempoGrant/<version>`. Endpoint errors are ignored and its reply is not read, so nothing claims delivery: the AJAX reply is `{"status":"queued","sent":false}` when the answer will be sent, `{"status":"not_sent","sent":false}` when the throttle or the payload filter stops it, and the dialog only says “Deactivating…”. Waiting for the site's acknowledgement prevents the race in which WordPress deactivates TempoGrant before the answer arrives (observed with a fire-and-forget beacon). |
| Assets | `deactivation-feedback.css/js` only on `plugins.php` when the dialog applies; CSS scoped to `.tempogrant-feedback`; no jQuery; RTL-safe logical properties. |
| Control | `tempogrant_deactivation_feedback_enabled` (turns the dialog and handler off), `tempogrant_deactivation_feedback_payload` (edit or empty the data). |
| Destination | The developer's Google Apps Script web app (shared with the developer's other plugins; rows identified by plugin slug). The token in the code is public and only filters stray requests. |

Test results (exact 1.1.0 ZIP; disposable Docker sites, MariaDB 11.4; outbound requests logged and the endpoint
answered locally):

| Suite | WordPress 6.2 / PHP 7.4.33 | WordPress 7.2 / PHP 8.4.28 |
|---|---|---|
| Lifecycle + feedback (install, activate, dialog/asset scoping, nonce/capability/temporary-user/validation/throttle/consent/endpoint-failure/filter checks, deactivation via the real link with feedback sent at the same moment, reactivate, uninstall, debug log, outbound requests) | 39/39 | 39/39 |
| Multisite (network activate, network screen, sub-site screen, network deactivate; per-site activation by a site administrator, site deactivation) | 14/14 | 14/14 |
| Integration (existing) | 148/148 | 148/148 |
| HTTP security (existing) | 88/88 | 88/88 |
| Browser (headless Edge: open/Esc/×/Cancel/backdrop, reason fields, slow endpoint, skip sends nothing, consent, keyboard, 390 px, axe WCAG 2.1 A/AA) | — | 24/24 |
| Plugin Check 2.2.0 (static + runtime, experimental, low severity) | — | No errors found |
| PHPCS (WPCS 3.4.1, PHPCompatibilityWP 2.1.8) / PHP 7.4 lint of the ZIP | 0 violations / 35 files clean | |

### Live endpoint verification (2026-12-13)

After the shared Apps Script was updated to accept `tempogrant-temporary-login` (it allowlists plugin slugs; before
the update it answered TempoGrant with `invalid` and stored nothing), the 1.1.0 ZIP (files identical to the build
tested above) was run against the **real** endpoint on disposable Docker sites. The test helper logged every
request TempoGrant sent and the endpoint's reply; the reply was read from Apps Script's redirect target. Test data
only: details marked `TEST - … please delete`, contact address `tempogrant-test@example.invalid`, site address
`http://localhost:80xx/`.

| Check | WordPress 6.2 / PHP 7.4.33 | WordPress 7.2 / PHP 8.4.28 |
|---|---|---|
| Endpoint itself: GET answers; wrong token → `unauthorized`; unknown reason or plugin → `invalid` (no row) | ✓ | ✓ |
| Submission without consent: browser answered at once, request sent afterwards on `shutdown`, fields exactly token, plugin, plugin_version, reason, details, wp_version, php_version, locale, multisite, active_theme, site_url, admin_email; slug `tempogrant-temporary-login`; site address, e-mail and theme empty; user agent `TempoGrant/1.1.0`; endpoint **accepted** (`{"ok":true}`) | ✓ | ✓ |
| Submission with consent: only the test site address and the signed-in user's own (test) e-mail added; accepted | — (covered on 7.2) | ✓ |
| Validation (unknown reason 400, bad nonce 403) and the one-minute throttle: nothing sent | ✓ | ✓ |
| Endpoint failure (simulated timeout): browser still told success, deactivation unaffected | ✓ | ✓ |
| Real Deactivate link with the answer sent at the same moment: plugin deactivated, answer accepted | ✓ | ✓ |
| `debug.log` clean; no other outbound request from TempoGrant | ✓ | ✓ |
| Result | 17/17 | 21/21 |
| Browser test (Skip & deactivate sends nothing, Cancel/×/Esc/backdrop keep the plugin active, consent checkbox, keyboard, 390 px, axe), against the local stand-in endpoint: no request reached the live endpoint | — | 24/24 |

Other plugins on the same endpoint: one marked test submission each for `wacdmg-ai-content-assistant`,
`webpressor-webp-image-converter-optimizer`, `tbsh-ai-visibility-control` and `tbsh-compliance-audit-logger` was
accepted (`{"ok":true}`); the script change only added TempoGrant's slug to the allowlist.

Rows written to the shared *Feedback* sheet by this verification (9; to be deleted by the sheet owner, the sheet
was not accessible from the test environment): 5 with plugin `tempogrant-temporary-login`, version `1.1.0`, and
4 with version `0.0.0-test`, all on 2026-12-13 with `TEST -` in *Details*.

Limitations (by design): TempoGrant does not read the endpoint's reply (it ignores errors so deactivation is never
delayed), so a rejected or rate-limited answer (shared limits: 20 per minute, 200 per hour, 50,000 rows) is lost
silently, and the plugin never tells anyone the answer was delivered; the endpoint and its allowlist are maintained
outside this repository.

### Follow-up corrections (2026-12-13, still 1.1.0)

* The `plugin` field is now the fixed slug `tempogrant-temporary-login` (`Deactivation_Feedback::PLUGIN_SLUG`)
  instead of the install folder name, so a plugin installed in a renamed folder is still accepted by the endpoint.
* The AJAX reply no longer returns a bare success for every outcome: `status` is `queued` (will be sent once after
  the response; delivery not confirmed) or `not_sent` (throttled, or emptied by the
  `tempogrant_deactivation_feedback_payload` filter), and `sent` is always `false`. The browser still ignores the
  reply and deactivates after it or after 1.5 s, so deactivation stays non-blocking.

Regression tests (rebuilt 1.1.0 ZIP, local stand-in endpoint, no rows written to the sheet):

| Suite | WordPress 6.2 / PHP 7.4.33 | WordPress 7.2 / PHP 8.4.28 |
|---|---|---|
| Lifecycle + feedback, now including the `queued` / `not_sent` replies, the emptied payload and an install in a renamed folder (sends `tempogrant-temporary-login`) | 41/41 | 41/41 |
| Browser (dialog, Skip, Cancel, consent, keyboard, 390 px, axe) | — | 24/24 |
| PHPCS (WPCS, PHPCompatibilityWP 7.4+) / PHP 7.4 lint of the changed file | 0 violations / clean | |

Not re-run (unaffected by these changes): integration, HTTP security, multisite and upgrade suites, Plugin Check, and
the live endpoint run (the slug value sent is unchanged for normal installs).

### Release candidate 1.1.0-rc.1 (2026-12-15)

Pre-release `v1.1.0-rc.1` (annotated tag) on commit `0079386` (= `main`), published by the Release workflow
(run 49482096315: build job succeeded, *Deploy to WordPress.org* skipped). Not deployed: no Deploy workflow run, SVN
still has only `tags/1.0.0`, trunk `Stable tag: 1.0.0`. `v1.0.0` unchanged (tag → `d3c2cbd`, still Latest, assets of
2026-12-10, SHA-256 `d8055e00…6169`).

Asset `tempogrant-temporary-login-1.1.0-rc.1.zip`: 149,323 bytes, 44 files, SHA-256
`4010d3ad829787549754d2b4fcf970a587683ce06989e19a8eea433b9a31d157` (matches the published `.sha256`); its files are
identical, file by file, to the local `php build/build-zip.php` build that was audited.

| Check | Result |
|---|---|
| Changes since `v1.0.0` | Shipped code: only the deactivation feedback (`includes/admin/class-deactivation-feedback.php`, its CSS/JS, registration in `class-plugin.php`), version bump, readme, POT. Reviewed: nonce and capability, temporary users excluded, fixed reason list, sanitized and capped text, throttle, contact data only with the checkbox, nothing sent on skip/cancel/bulk/WP-CLI, non-blocking deactivation, escaped output, disclosure in readme → External services. No blocker. |
| Version consistency | Header `Version`, `TEMPOGRANT_VERSION`, `Stable tag`, changelog and upgrade notice all `1.1.0`; POT `Project-Id-Version` 1.1.0 and its msgids identical to a fresh `wp i18n make-pot`. |
| ZIP contents | Allowlist only (main file, `uninstall.php`, `readme.txt`, `assets/`, `includes/`, `languages/`, `templates/`); no tests, docs, dotfiles or `CLAUDE.md`. |
| PHPCS (WPCS 3.4.1, PHPCompatibilityWP 2.1.8, `testVersion 7.4-`) | 0 violations, whole project. PHP 7.4 lint of the shipped files: passed in the release run. |
| Plugin Check 2.2.0, static (extracted ZIP, all checks, experimental, low severity) | No errors found. A planted unescaped `$_GET` echo in a throwaway copy was reported, so the scan was effective. |
| Plugin Check 2.2.0, runtime (isolated Docker site: WordPress 7.2, PHP 8.4.28, MariaDB 11.8; RC ZIP installed and active, checksum verified in the container; `--require=…/plugin-check/cli.php`) | Full run and the runtime checks alone (`enqueued_scripts_size`, `enqueued_styles_size`, `enqueued_scripts_scope`, `enqueued_styles_scope`, `non_blocking_scripts`): no errors found. A canary plugin enqueuing a script on every page was flagged (`EnqueuedScriptsScope`, `NonBlockingScripts`), so the runtime environment worked. No drop-in left behind; site removed afterwards. These checks load front-end pages; the feedback assets load only on `plugins.php`, which the lifecycle and browser suites cover (above). |
| Release workflow tests (`tests/deploy/workflow-tests.py`) | 60/60, including `-rc.N` tags (pre-release, never deployed). |
| Not re-run (unchanged since the runs above) | Integration, HTTP security, multisite, upgrade, lifecycle and browser suites; live endpoint run. |

Developer privacy policy (checked 2026-12-15): techbysh.com publishes privacy policies only for its mobile apps
(FlipTap, Cliply, Trackpit), none of which covers WordPress plugins or the deactivation feedback;
`/privacy-policy/` and `/privacy/` return 404. No Techbysh policy is referenced in the readme. The readme names the
recipient (techbysh, Google Sheet) and links Google's privacy policy and terms, as the developer's other plugins
using the same endpoint do. **Open (owner):** publish a privacy notice covering the feedback data (the reason, any
text, the site address and e-mail when the checkbox is ticked, retention and deletion), then reference it in readme
→ External services and in the dialog.

### Release candidate 1.1.0-rc.2: developer privacy policy (2026-12-15)

The open item above is resolved. Techbysh published a shared privacy policy for its WordPress plugins:
https://www.techbysh.com/policy/wordpress-plugins/ (effective 2026-12-15). It names TempoGrant
(`tempogrant-temporary-login`) and states that 1.0.0 makes no external request and that from 1.1.0 the only one is
the optional deactivation feedback.

Changes (version stays 1.1.0):

* Dialog: the privacy sentence now names the developer (techbysh) and links the Techbysh plugin privacy policy
  (`Deactivation_Feedback::PRIVACY_POLICY_URL`, `esc_url`, new tab, `noopener noreferrer`) besides Google's. Only
  the template changed: the AJAX handler, payload, consent checkbox, skip, throttle, nonce/capability checks and the
  after-response sending are untouched.
* readme → External services: link to the Techbysh policy (use, retention, deletion requests).
* POT regenerated with WP-CLI 3.0.1 (as before): one msgid changed, one added (“Techbysh plugin privacy policy”).
* TESTING.md 7.11 and two browser-test checks for the links.

Policy checked against the code (fetched 2026-12-15):

| Policy statement | TempoGrant | Result |
|---|---|---|
| Sent only on an explicit submit; skip, closing the form, bulk deactivation and WP-CLI send nothing; deactivation never blocked | Same (1.5 s maximum wait) | Matches |
| Reason, typed details (≤ 1,000 characters), plugin slug and version, WordPress and PHP versions, site language, multisite | Same fields | Matches |
| Site URL and e-mail only with the unticked-by-default opt-in checkbox, otherwise sent empty | Same | Matches |
| Destination: Techbysh's Google Apps Script → Google Sheet; Google hosts it; no selling, no advertising | Same endpoint | Matches |
| Retention 12 months (with contact details) / 24 months (without); deletion via info@techbysh.com within 30 days | Not in the plugin | Covered by the policy |
| On-site data (section 3): grants, log with IP/user agent, IP anonymization option, security cookie, exporter/eraser | Same (see `Privacy`) | Matches |
| “The name of the active theme” is sent | TempoGrant sends `active_theme` empty | **Inaccurate for TempoGrant** (over-states; owner to correct) |
| With the checkbox, “the site's Administration Email Address” is sent | TempoGrant sends the e-mail of the user who ticks the box (shown in its label), not the site's admin e-mail | **Inaccurate for TempoGrant** (owner to correct) |
| Button labels “Submit & Deactivate” / “Skip & Deactivate” | “Send & deactivate” / “Skip & deactivate” | Wording only |

Both inaccuracies say more, or something different, than TempoGrant sends; neither under-states what is
collected, and the dialog itself shows the exact e-mail address before it is sent. They are corrected on the policy
page, not in the plugin.

Tests (exact 1.1.0 build, disposable Docker sites):

| Check | Result |
|---|---|
| Deactivation feedback browser suite (WordPress 7.2 / PHP 8.4.28, MariaDB 11.8, local stand-in endpoint) | 26/26 (24 previous + 2 link checks): skip sends nothing, consent, slow endpoint not awaited (1.98 s), keyboard, 390 px, axe WCAG 2.1 A/AA |
| Request log of that run | Feedback requests: same 12 fields, `plugin` = `tempogrant-temporary-login`, `active_theme` empty, user agent `TempoGrant/1.1.0`; nothing reached script.google.com |
| Dialog render on WordPress 6.2 / PHP 7.4.33 (`WP_DEBUG_LOG`) | Both links rendered, escaped; debug.log empty |
| Plugin Check 2.2.0, all checks incl. runtime, experimental, low severity (WordPress 7.2 / PHP 8.4.28) | No errors found (runtime checks also run alone: none) |
| PHPCS (WPCS 3.4.1, PHPCompatibilityWP 2.1.8, 7.4+) | 0 violations |
| Production ZIP | 44 files, allowlist only; readme in the ZIP contains the policy URL |
| Not re-run (code unchanged) | Integration, HTTP security, multisite, upgrade, lifecycle suites, live endpoint |

### Production release 1.1.0 (2026-12-15)

Approved by the owner after `v1.1.0-rc.2`. The privacy policy was re-checked before the release: it now says the
active theme is “not collected by TempoGrant – Temporary Login” and that, for TempoGrant 1.1.0 and later, the contact
e-mail is “the email address of the administrator who is submitting the form”, so both inaccuracies recorded above
are corrected; the other statements still match.

| Package | Commit | SHA-256 | Files |
|---|---|---|---|
| `v1.1.0-rc.1` (pre-release) | `0079386` | `4010d3ad829787549754d2b4fcf970a587683ce06989e19a8eea433b9a31d157` | 44 |
| `v1.1.0-rc.2` (pre-release, tested) | `4d782b7` | `217bf1bd959fe66baee418d50bdeecee3b2711375bf34fe7a96cb691dfd761d8` | 44 |
| **`v1.1.0`** (GitHub release, Latest) | `a5b6530` | `387b0f202b66f6f10a66361340183078f48cf842ed02dc3ec08d235b2c63dd25` | 44, identical to rc.2 |
| WordPress.org `tempogrant-temporary-login.1.1.0.zip` | SVN r3870392 | `39828a7f08b5936ddc0a8f3a4374e3e512a4095281b0c53553865a65941d8866` | 44, identical to `v1.1.0` |

`a5b6530` differs from rc.2 only in `.github/workflows/release.yml` (fix for the failed first stable run; see
docs/release-and-svn.md → Deployment record: 1.1.0), so no plugin test was repeated. Verified after deployment: SVN
`trunk/` and `tags/1.1.0` (anonymous export) identical to the release, trunk `Stable tag: 1.1.0`, `tags/1.0.0`
unchanged, plugin API and listing show 1.1.0 with its changelog.

Pending after release: none known. The directory served 1.1.0 about two minutes after the SVN commit, so the
automated security review did not hold it; review findings, if any, arrive by e-mail to the `techbysh` account and
would be fixed in a new version. Not repeated: the install-from-directory smoke test (the directory ZIP has the same
files as the tested package).
