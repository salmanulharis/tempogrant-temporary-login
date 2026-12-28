# TempoGrant – Temporary Login — development repository

> Share access, not passwords.

**Status:** published. Version 1.1.0 is available on WordPress.org as
[TempoGrant – Temporary Login](https://wordpress.org/plugins/tempogrant-temporary-login/); GitHub releases are built
from tags by the Release workflow.

This repository **is** the plugin: the main plugin file is [`tempogrant-temporary-login.php`](tempogrant-temporary-login.php)
at the root. Development-only files live beside it (`tests/`, `build/`, `tools/`, `design/`, `.wordpress-org/`,
`phpcs.xml.dist`, this README, dotfiles; `reference-plugin/` is git-ignored) and are never shipped — releases are
built from an explicit allowlist (see *Releasing*).

User-facing documentation lives in [`readme.txt`](readme.txt) (the WordPress.org readme). The manual test plan is in
[`TESTING.md`](TESTING.md).

Before its WordPress.org release, the plugin was distributed on GitHub as **Secure Temporary Login** 1.0.0 and 1.0.1
(repository `secure-temporary-login`, renamed; GitHub redirects the old URLs). Those releases and tags were retired
on 2026-12-06; their commits remain in `main`'s history. TempoGrant
restarts at **1.0.0** (Git tags `vX.Y.Z`, see *Releasing*) and includes an administrator-approved in-place upgrade from
the old plugin — see [*Upgrading from Secure Temporary Login*](#upgrading-from-secure-temporary-login).

Compliance, security and release documentation: [`docs/`](docs/) (WordPress.org checklist, security notes,
SVN deployment).

## Identity

| | |
|---|---|
| Plugin name | TempoGrant – Temporary Login (brand: TempoGrant) |
| Slug, folder, text domain | `tempogrant-temporary-login` |
| Main file | `tempogrant-temporary-login/tempogrant-temporary-login.php` |
| PHP namespace | `TempoGrant\TemporaryLogin` (autoloaded from `includes/`) |
| Prefixes | `tempogrant_` (functions, hooks, options, meta, transients, cron), `TEMPOGRANT_` (constants), `tempogrant-` (CSS, handles, element IDs) |
| WP-CLI | `wp tempogrant` |
| REST | `tempogrant/v1` |
| Sign-in links | `/?tempogrant_login=1#<token>` |

## Requirements

WordPress 6.2+ (uses the `%i` identifier placeholder), PHP 7.4+. Tested on WordPress 7.1, PHP 7.4 – 8.4,
single site and subdirectory multisite, with WooCommerce (HPOS) and with a persistent object cache.

## Architecture

```
./                                   repository root = plugin root (shipped files below)
├── tempogrant-temporary-login.php  Bootstrap: constants, autoloader, (de)activation hooks, early loader
├── uninstall.php                   Opt-in data removal per site; content is always reassigned
├── includes/
│   ├── class-plugin.php            Early loader (upgrade check) and service container; wires hooks
│   ├── class-migration.php         Upgrade from Secure Temporary Login, coexistence, rollback
│   ├── class-compat.php            Deprecated sectl_* hook bridge
│   ├── class-installer.php         Schema (dbDelta), upgrades, activation/deactivation
│   ├── class-token.php             Token generation, HMAC lookup hash, optional sodium encryption
│   ├── class-grant.php             Value object + derived state (active/scheduled/expired/revoked)
│   ├── class-grant-repository.php  Table access, object cache (generation-keyed), atomic consume()
│   ├── class-grant-service.php     ALL business rules & authorization (REST, admin, CLI share it)
│   ├── class-account-manager.php   The only code touching WP users: roles, super admin, sessions
│   ├── class-authenticator.php     Sign-in landing page, confirmation page, rate limiting, login
│   ├── class-guard.php             Per-request validation, map_meta_cap restrictions, auth blocks
│   ├── class-logger.php            Audit log (never stores tokens)
│   ├── class-activity-tracker.php  Key actions of temporary users
│   ├── class-notifier.php          Link e-mails and admin alerts
│   ├── class-cron.php              Hourly expiry finalization, opt-in cleanup, log pruning
│   ├── class-privacy.php           Policy text, personal-data exporter/eraser
│   ├── class-settings.php / class-util.php
│   ├── rest/class-grants-controller.php     REST API used by the admin UI
│   ├── admin/                       Admin page, list tables, settings, toolbar indicator
│   ├── integrations/                WooCommerce, importer for "Temporary Login Without Password"
│   └── cli/class-command.php        `wp tempogrant …`
├── templates/                       Access page (confirm/messages) and admin partials
├── assets/                          admin.css/js (vanilla JS + core wp-api-fetch/i18n/a11y), access.css
├── languages/tempogrant-temporary-login.pot
└── readme.txt                       WordPress.org readme (Stable tag, changelog)

Development only, never shipped: .github/, .wordpress-org/ (listing assets), design/ (asset sources), tools/ (asset
export and screenshot capture), build/, tests/, docs/, phpcs.xml.dist, README.md, TESTING.md, CLAUDE.md, .gitignore, .gitattributes
```

### Data

* `{base_prefix}tempogrant_grants` — one row per temporary user/link; network-wide table with `blog_id`.
  Unique index on `token_hash`. Times are UTC Unix timestamps.
* `{base_prefix}tempogrant_log` — audit/activity log.
* User meta `_tempogrant_grant_id` marks temporary accounts (loaded with the user, so non-temporary
  users incur **zero** extra queries). `_tempogrant_deactivated_plugins` lists plugins a temporary user may
  switch back on; `tempogrant_per_page` is the list screen option.
* Option `tempogrant_settings` (per site); network options `tempogrant_db_version`, `tempogrant_migration`
  (upgrade record).
* Cron event `tempogrant_maintenance` (hourly, per site). Object cache group `tempogrant_grants` (global).

### Security model (summary)

| Concern | Mechanism |
|---|---|
| Token theft from DB | 256-bit token; only `HMAC-SHA256(token, key from AUTH salts)` stored. Optional redisplay uses sodium secretbox keyed from SECURE_AUTH salts. |
| Link scanners/previews | Confirmation page (default on). A sign-in only ever happens on a POST with a valid nonce bound to the browser: the confirmation page's, or for links without confirmation the landing page's. A GET never signs in. |
| Races / usage limits | Single conditional `UPDATE … WHERE use_count < max_uses AND status … AND expiry …`; only `affected_rows === 1` signs in. Verified: 25 parallel requests → exactly 1 login. |
| Persistence | Role held only while valid; on expiry/revoke/deactivation: role removed, super admin revoked, password rotated (kills all cookies), sessions + app passwords destroyed. No e-mail on the account → no password reset. |
| Privilege escalation | Role must be editable by the actor, actor needs `promote_users`, and the role's raw caps must be a subset of the actor's. Full access requires `manage_options`. Super Admin grants: network admins only, plugin must be network-active. |
| Circumvention | Restrictions via `map_meta_cap` → `do_not_allow` (applies to REST/AJAX/other plugins and to Super Admins). Guardrails always deny user management (incl. WooCommerce `create_customers`), app passwords, WooCommerce API keys (AJAX and `/wc-auth/`), own-account edits, and deactivating/deleting/editing this plugin (every deactivation path, incl. network bulk actions). |
| Persistent access via settings | Temporary users cannot change `users_can_register`, `default_role`, any `*_user_roles`, `admin_email`/`new_admin_email` or `tempogrant_settings` (generic `pre_update_option` guard, every site); network `registration`, `add_new_users`, `site_admins`; cannot open the raw `options.php` screen, network `site-users.php` / `site-new.php`; cannot drop this plugin from `active_plugins`. Attempts are logged as “Change blocked”. |
| Managing existing access | Every action on a grant (regenerate, reveal, e-mail, extend, edit, delete) re-checks that the actor could have created it (role subset + `manage_options` for full access). |
| Login CSRF / lockouts | Sign-in nonces are bound to a random per-browser `HttpOnly`/`SameSite=Lax` cookie (`tempogrant_csrf_<COOKIEHASH>`), because nonces of signed-out visitors are otherwise identical for everyone; a missing, invalid, expired or other-browser nonce shows the confirmation page instead of signing in. Cross-site POSTs are refused (`Sec-Fetch-Site`/`Origin`). Confirmation is forced whenever another user is signed in. The per-IP lockout applies only to unknown links, so valid links keep working behind shared IPs. |
| Token exposure | Links are `/?tempogrant_login=1#<token>`: the fragment is never sent to the server, so tokens stay out of web server/proxy logs and `Referer` headers. A token-free landing page (`assets/js/access.js`) removes the fragment from the address bar/history and POSTs the token. The older `?tempogrant_access=<token>` form is still accepted (it always shows the confirmation page) but never generated. |
| Dormant plugins | Restricted users cannot activate plugins that are inactive (meta cap `activate_plugin`); plugins they deactivated themselves can be re-activated (conflict testing). Importers are denied. Active plugins known to allow code/file/role changes trigger a warning in the create form (`tempogrant_risky_plugins`). |
| Least privilege | New access defaults to the Editor role with restricted access; administrator and full access are explicit choices. |
| Multisite isolation | Every grant is scoped by `blog_id`; out-of-scope REST access returns 404; tokens only work on their own site; network-grant activity is logged under blog `0` (network screen only). Legacy import on multisite: network admins only. |
| Uninstall | Every temporary account on every site is disabled first (covers per-site activations left behind), then data is removed only where the site opted in. |

**Known limitations:** Full access (or any Super Admin) can execute arbitrary code and therefore cannot be
sandboxed. Restricted administrators keep the role's other powers (settings, activating/deactivating other
installed plugins, content). A link is still a secret wherever it was shared (e-mail, chat) and sits in that
browser's history until the landing page has removed the fragment. All of this is stated in the UI, help tabs
and readme.

## Upgrading from Secure Temporary Login

WordPress identifies a plugin by its folder and main file, so TempoGrant (`tempogrant-temporary-login/…`) is a
*new* plugin to WordPress, not an update of `secure-temporary-login/secure-temporary-login.php`. The upgrade is
therefore performed by TempoGrant itself ([`includes/class-migration.php`](includes/class-migration.php)).

### What happens

On a site whose database holds Secure Temporary Login data (`sectl_db_version` or the `sectl_grants` table) and no
TempoGrant data yet, TempoGrant stays **dormant** after activation: it creates nothing, changes nothing, and the old
plugin keeps working. The Plugins screen shows a dismissible notice with an **Upgrade now** button (nonce-protected
`admin-post.php?action=tempogrant_upgrade`; `activate_plugins` + `manage_options`, or `manage_network_plugins` on
multisite; never a temporary user). `wp tempogrant migration run` is the WP-CLI equivalent. Once approved, it runs
these idempotent steps under a MySQL named lock (`GET_LOCK`, so concurrent requests wait instead of racing), and then
does what activation does (tables confirmed, roles re-applied to still-valid grants only, maintenance scheduled):

1. **Tables:** `{base_prefix}sectl_grants` → `tempogrant_grants` and `sectl_log` → `tempogrant_log` in **one atomic
   `RENAME TABLE`**. Rows are not rewritten: IDs, token hashes, encrypted links, statuses, roles, access levels,
   limits and use counts, schedules, expiry dates, IP allowlists and log entries stay byte-identical. An *empty*
   TempoGrant table created ahead of time is replaced; if both tables hold data the run stops with state
   `conflict` and changes nothing.
2. **User meta:** `_sectl_grant_id`, `_sectl_deactivated_plugins` and `sectl_per_page` are re-keyed with single
   `UPDATE` statements (existing new keys win); the affected users' meta cache is cleared.
3. **Settings:** `sectl_settings` → `tempogrant_settings` on every site (the first 200 sites during the run, the
   rest the first time TempoGrant reads its settings there); the `sectl_maintenance` event is unscheduled.
4. **Network:** `sectl_db_version` is removed, the schema is confirmed (`tempogrant_db_version`), cached grants
   are retired (generation bump), and `tempogrant_migration` records the result.

Nothing re-enables access: roles are left exactly as they were. (Activation re-applies roles only to grants that
are still valid, as it always has; revoked and expired grants stay disabled.)

### Backward compatibility

| Old identity | Handling in TempoGrant |
|---|---|
| Links `/?sectl_login=1#token`, form field `sectl_access`, `?sectl_notice=` | Accepted (mapped to the new names). Token hashing and encryption keep their key-derivation labels (`sectl-token-lookup`, `sectl-token-encryption`), so every existing link, stored link and session keeps working. These labels must never change. |
| `sectl_*` filters/actions | Still called after the `tempogrant_*` hook, via `apply_filters_deprecated` / `do_action_deprecated`. |
| `wp sectl …` | Deprecated alias of `wp tempogrant …` (prints a warning). |
| Admin page `users.php?page=secure-temporary-login` | Redirected to `?page=tempogrant-temporary-login` (keeps the other query args). |
| Activity log entries mentioning `sectl_settings` or the old plugin file | Shown with the TempoGrant wording. |
| Temporary-user marker `_sectl_grant_id` | Still treated as "temporary" (restrictions apply) should any copy remain, so an incomplete upgrade can never lift restrictions. |
| REST `secure-temporary-login/v1`, CSS classes, script handles, nonces, transients | Renamed without aliases (internal to the admin UI). An in-flight confirmation page or rate-limit window from before the upgrade simply starts over. |

### Coexistence and the old plugin

* Before approval, TempoGrant does not interfere with the old plugin at all. After the administrator approved the
  upgrade, and only while the old plugin is still active, TempoGrant skips the old plugin's `plugins_loaded` boot
  callback (`remove_action`), because the old plugin would otherwise intercept old links against its now-empty
  tables; only one plugin ever enforces access and there are no duplicate hooks. TempoGrant never changes another
  plugin's activation status (WordPress.org guideline *Changing Active Plugins*; rollback deactivates only TempoGrant
  itself); a notice on the Plugins screen asks
  the administrator to deactivate and delete the old plugin (core's own deactivate link). The readme FAQ *Does
  TempoGrant change other plugins?* states this for users and reviewers.
* An approved upgrade that was interrupted (state `running`) resumes on the next request. A failed or conflicting
  run is recorded and waits for the administrator; it is not retried on every request.
* Deactivating the old plugin afterwards is harmless: its deactivation routine finds no grants under its names.
  Uninstalling it is harmless too — its `uninstall.php` only sees its own (now missing or empty) tables and
  options, so it cannot disable or delete migrated users even with "remove all data on uninstall" enabled.
* **Multisite:** the tables are shared by all sites, so the data only moves when TempoGrant will enforce access
  everywhere the old plugin does — TempoGrant network-activated, or active on every site where the old plugin is
  active — and approved by a network administrator. Until then TempoGrant stays dormant (states `awaiting`/`pending`)
  and the old plugin keeps working.

### Upgrade procedure (recommended)

1. Back up the database (`wp db export before-tempogrant.sql`).
2. Install TempoGrant from the ZIP and activate it — **leave Secure Temporary Login active** (deactivating it first
   signs temporary users out, because its deactivation disables their accounts; TempoGrant re-enables valid ones).
   On multisite, network-activate TempoGrant if the old plugin is network-active.
3. Plugins screen → **Upgrade now** (or `wp tempogrant migration run`).
4. Check `wp tempogrant migration status` (state `ready`, status `complete`) or the Temporary Access screen.
5. Deactivate and delete Secure Temporary Login.

### Rollback

```bash
wp db export before-rollback.sql
wp tempogrant migration rollback          # asks for confirmation; --yes to skip
wp plugin activate secure-temporary-login # (or --network) if it is not active any more
```

Rollback renames the tables and keys back (including changes made in TempoGrant since the upgrade, so revoked access
stays revoked), restores `sectl_settings` and `sectl_db_version`, retires cached grants of both plugins, and
deactivates TempoGrant *without* running its deactivation routine (accounts stay as they are; activate the old
plugin right away so expiry stays enforced). Activating TempoGrant again and approving repeats the upgrade. Restoring the backup
from step 1 is the fallback for anything else.

## Quality checks

```bash
# Coding standards (WordPress + PHPCompatibilityWP, PHP 7.4+). Install once:
composer global require --dev wp-coding-standards/wpcs:^3.1 phpcompatibility/phpcompatibility-wp:*
phpcs                      # from this directory; uses phpcs.xml.dist (prefixes: tempogrant, TempoGrant\TemporaryLogin)

# Plugin Check (requires the Plugin Check plugin on the test site; run it on the installed ZIP)
wp plugin check tempogrant-temporary-login

# Translations
wp i18n make-pot . languages/tempogrant-temporary-login.pot --domain=tempogrant-temporary-login \
   --exclude=languages,tests,build,tools,design,reference-plugin
```

## Tests

Run against **local/staging** sites only — the suites create and delete users.

| Suite | What it covers | Command |
|---|---|---|
| Upgrade (61 checks) | dormant until approved, approval button (nonce, capability, temporary users refused), upgrade from Secure Temporary Login 1.0.0/1.0.1 with every grant state, links, sessions, settings, cron, coexistence, old deactivation/uninstall, idempotency, rollback and repeat, interrupted and concurrent resumption | `WP_PATH=… BASE_URL=… ADMIN_USER=… ADMIN_PASS=… LEGACY_ZIP=… ZIP=… bash tests/upgrade-tests.sh` |
| Upgrade scenarios (14 checks) | old plugin deactivated first, old plugin re-activated afterwards, deactivate/reactivate after the upgrade | `WP_PATH=… BASE_URL=… LEGACY_ZIP=… ZIP=… bash tests/upgrade-scenario-tests.sh` |
| Multisite upgrade (18 / 15 checks) | old plugin network-active or per-site; coverage requirement, settings per site, sessions, isolation, network grants | `MODE=network\|persite WP_PATH=… BASE_URL=… LEGACY_ZIP=… ZIP=… bash tests/upgrade-multisite-tests.sh` |
| Integration (in-process, 150 checks; 2 need WooCommerce, +1 on Multisite) | escalation, validation, capability matrix, token crypto, IP/CIDR, link storage, lifecycle, reassignment, cleanup, token-free logs, account hardening, list queries, importer, WooCommerce analytics, security-review regressions, readable blocked-change descriptions, object-cache generation (invalidation, eviction, stale/poisoned entries, reinstall, Multisite) | `wp eval-file wp-content/plugins/tempogrant-temporary-login/tests/integration-tests.php` |
| HTTP security (88 checks; 2 need ACCESS_LOG / DORMANT_PLUGIN) | confirmation/nonce, settings-based persistence, raw options screen, REST/AJAX, app passwords, revocation, reuse, regeneration, password/XML-RPC/reset, 25-way concurrency, rate limiting and flood ceiling, login CSRF incl. cross-site POSTs, sessions not started by a link, planted e-mail addresses, mid-session expiry, browser-bound sign-in nonces (missing/invalid/expired/other browser), every admin entry point with nonce and capability tested separately | `WP_PATH=… BASE_URL=… ADMIN_USER=… ADMIN_PASS=… bash tests/http-security-tests.sh` |
| Legacy import (68 checks) | Temporary Login Without Password import: every expiry mode, used/unused/expired/disabled/malformed accounts, no countdown restart, repeated import, authorization | `wp eval-file tests/legacy-import-tests.php` (local site; creates and deletes users) |
| E-mail (18 checks) | link e-mails, resend with one-time token, notifications off by default, alerts, templates | `WP_PATH=… BASE_URL=… MAIL_DIR=… bash tests/email-tests.sh` |
| Multisite (25 checks) | site isolation, temporary Super Admin restrictions, network screens, bulk deactivation, log isolation, network (de)activation | `WP_PATH=… BASE_URL=… ALPHA_PASS=… BETA_PASS=… MAIN_PASS=… bash tests/multisite-tests.sh` |
| Browser + accessibility (65 checks on an empty list, 66 with existing access) | full admin workflow, dialogs, validation UI, mobile layout, guest pages, toolbar, live revocation; axe-core WCAG 2.1 A/AA | `cd tests/ui && npm install && TEMPOGRANT_BASE_URL=… TEMPOGRANT_ADMIN_USER=… TEMPOGRANT_ADMIN_PASS=… npm test` |
| Deactivation feedback, browser (26 checks) | dialog open/close (Esc, ×, Cancel, backdrop), privacy policy links, reason fields, skip sends nothing, consent, slow endpoint, keyboard, 390 px, axe | `cd tests/ui && TEMPOGRANT_BASE_URL=… TEMPOGRANT_WP=… TEMPOGRANT_SHELL=… node deactivation-feedback-test.js` (setup in the file header; manual plan: TESTING.md §7) |
| Release pipeline (60 checks) + SVN deployment (37 scenarios) | tag triggers, stable vs pre-release, deployment gating, plan step, secrets, permissions, pinning; SVN staging, duplicates, regressions, recovery | `python3 tests/deploy/workflow-tests.py`; `bash tests/deploy/svn-deploy-tests.sh <repo> <bundle>` (docs/release-and-svn.md) |

The upgrade suites need a **fresh** site or network each (they install, remove and reinstall both plugins). Secure
Temporary Login is no longer published: use the maintainer's archived ZIPs, or build them from commits `8fc5adc`
(1.0.0) and `a6fbb87` (1.0.1).

**E-mail tests** need mail routed to a local catcher, never a real mailer: run `node tests/mailcatcher.js`
(listens on 127.0.0.1:2525, writes `tests/mail/*.eml`) and add a test-site-only mu-plugin such as:

```php
add_action( 'phpmailer_init', function ( $m ) { $m->isSMTP(); $m->Host = '127.0.0.1'; $m->Port = 2525; $m->SMTPAuth = false; $m->SMTPAutoTLS = false; } );
add_filter( 'wp_mail_from', function () { return 'wordpress@example.test'; } ); // when the site host has no TLD
```

## Releasing

1. Bump the version in `tempogrant-temporary-login.php` (`Version:` header **and** `TEMPOGRANT_VERSION`) and in
   `readme.txt` (`Stable tag:` plus a `= x.y.z =` changelog entry).
2. Regenerate the translation template, run `phpcs` and the test suites (see above).
3. Build the archive:

   ```bash
   php build/build-zip.php    # → build/tempogrant-temporary-login-<version>.zip
   ```

   The script refuses to build when the version references disagree. The archive contains one
   `tempogrant-temporary-login/` folder (the WordPress.org slug) with only `tempogrant-temporary-login.php`,
   `uninstall.php`, `readme.txt`, `assets/`, `includes/`, `languages/` and `templates/`.
4. Install the ZIP on a clean site and run `wp plugin check tempogrant-temporary-login` there. (Running Plugin
   Check on this repository folder flags the development files, which are never shipped.)
5. With the owner's approval, push a version tag on `main`. Tags are the only thing that triggers a release; branch
   pushes, commits, merges and pull requests never do:

   ```bash
   git tag vX.Y.Z-beta1 && git push origin vX.Y.Z-beta1  # pre-release (-alphaN, -betaN, -rcN): GitHub only
   git tag vX.Y.Z && git push origin vX.Y.Z              # stable: GitHub release, then WordPress.org
   ```

   [`.github/workflows/release.yml`](.github/workflows/release.yml) validates the tag (`vX.Y.Z` or
   `vX.Y.Z-alpha|beta|rcN`; stable tags must be on `main`); checks that it matches the `Version:` header,
   `TEMPOGRANT_VERSION`, the readme `Stable tag` and a changelog entry; lints every shipped PHP file on PHP 7.4;
   builds the ZIP with `build/build-zip.php`; verifies it (exactly one `tempogrant-temporary-login/` folder, main
   file with the right `Version:` and `Text Domain:`, no development files); and publishes a GitHub release with
   the ZIP, a `.sha256` checksum and notes from the readme changelog. Pre-release tags become a GitHub
   *pre-release* (never *Latest*) and stop there.
6. For a stable tag the same run then deploys the release to WordPress.org with
   [`.github/workflows/deploy-wordpress-org.yml`](.github/workflows/deploy-wordpress-org.yml): it verifies the
   published ZIP against its checksum and a rebuild of the tag, then commits `trunk/`, `tags/<version>/` and the
   listing images from `.wordpress-org/` (`assets/`) to SVN in one commit and compares the result. Published
   versions are never replaced: a re-run with identical files changes nothing, different files fail. The same
   workflow runs by hand for dry-runs, recovery and listing-image updates. Procedure, secrets and recovery:
   [`docs/release-and-svn.md`](docs/release-and-svn.md). Listing images are never part of the plugin; their
   editable sources are in [`design/`](design/README.md), and the scripts in [`tools/`](tools/README.md)
   regenerate icons, banners and screenshots.

Current state: WordPress.org and GitHub serve **1.1.0** (released 2026-12-15; optional deactivation feedback). See docs/release-and-svn.md → Published and development versions.

## Local development setup

Clone the repository as `wp-content/plugins/tempogrant-temporary-login` of a **development** site; WordPress then
loads `tempogrant-temporary-login/tempogrant-temporary-login.php`. Do **not** use “Delete” on this development
copy — it would delete the repository. Test deletion, uninstall and upgrades with the built ZIP on separate sites.

## Licence

GPL-2.0-or-later, the same licence as the plugin on WordPress.org. See [LICENSE](LICENSE).
