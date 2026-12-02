# Secure Temporary Login — development repository

This repository **is** the plugin: the main plugin file is [`secure-temporary-login.php`](secure-temporary-login.php)
at the root. Development-only files live beside it (`tests/`, `build/`, `phpcs.xml.dist`, this README,
dotfiles; `reference-plugin/` is git-ignored) and are never shipped — releases are built from an explicit
allowlist (see *Releasing*).

User-facing documentation lives in [`readme.txt`](readme.txt) (the WordPress.org readme). The manual test plan is in [`TESTING.md`](TESTING.md).

## Requirements

WordPress 6.2+ (uses the `%i` identifier placeholder), PHP 7.4+. Tested on WordPress 7.1, PHP 7.4 – 8.4,
single site and subdirectory multisite, with WooCommerce 11.3 (HPOS).

## Architecture

```
./                                   repository root = plugin root (shipped files below)
├── secure-temporary-login.php      Bootstrap: constants, autoloader, (de)activation hooks
├── uninstall.php                   Opt-in data removal per site; content is always reassigned
├── includes/
│   ├── class-plugin.php            Service container; wires hooks
│   ├── class-installer.php         Schema (dbDelta), upgrades, activation/deactivation
│   ├── class-token.php             Token generation, HMAC lookup hash, optional sodium encryption
│   ├── class-grant.php             Value object + derived state (active/scheduled/expired/revoked)
│   ├── class-grant-repository.php  Table access, object cache, atomic consume()
│   ├── class-grant-service.php     ALL business rules & authorization (REST, admin, CLI share it)
│   ├── class-account-manager.php   The only code touching WP users: roles, super admin, sessions
│   ├── class-authenticator.php     /?sectl_login=1#token landing page, confirmation page, rate limiting, login
│   ├── class-guard.php             Per-request validation, map_meta_cap restrictions, auth blocks
│   ├── class-logger.php            Audit log (never stores tokens)
│   ├── class-activity-tracker.php  Key actions of temporary users
│   ├── class-notifier.php          Link e-mails and admin alerts
│   ├── class-cron.php              Hourly expiry finalization, opt-in cleanup, log pruning
│   ├── class-privacy.php           Policy text, personal-data exporter/eraser
│   ├── class-settings.php / class-util.php
│   ├── rest/class-grants-controller.php     REST API used by the admin UI
│   ├── admin/                       Admin page, list tables, settings, toolbar indicator
│   ├── integrations/                WooCommerce, legacy importer (Temporary Login Without Password)
│   └── cli/class-command.php        `wp sectl …`
├── templates/                       Access page (confirm/messages) and admin partials
├── assets/                          admin.css/js (vanilla JS + core wp-api-fetch/i18n/a11y), access.css
├── languages/secure-temporary-login.pot
└── readme.txt                       WordPress.org readme (Stable tag, changelog)

Development only, never shipped: .github/, .wordpress-org/ (listing assets), design/ (asset sources), tools/ (asset
export and screenshot capture), build/, tests/, phpcs.xml.dist, README.md, TESTING.md, .gitignore, .gitattributes, .distignore
```

### Data

* `{base_prefix}sectl_grants` — one row per temporary user/link; network-wide table with `blog_id`.
  Unique index on `token_hash`. Times are UTC Unix timestamps.
* `{base_prefix}sectl_log` — audit/activity log.
* User meta `_sectl_grant_id` marks temporary accounts (loaded with the user, so non-temporary
  users incur **zero** extra queries).
* Option `sectl_settings` (per site), site option `sectl_db_version`.

### Security model (summary)

| Concern | Mechanism |
|---|---|
| Token theft from DB | 256-bit token; only `HMAC-SHA256(token, key from AUTH salts)` stored. Optional redisplay uses sodium secretbox keyed from SECURE_AUTH salts. |
| Link scanners/previews | Confirmation page (default on); login happens on nonce-checked POST. |
| Races / usage limits | Single conditional `UPDATE … WHERE use_count < max_uses AND status … AND expiry …`; only `affected_rows === 1` signs in. Verified: 25 parallel requests → exactly 1 login. |
| Persistence | Role held only while valid; on expiry/revoke/deactivation: role removed, super admin revoked, password rotated (kills all cookies), sessions + app passwords destroyed. No e-mail on the account → no password reset. |
| Privilege escalation | Role must be editable by the actor, actor needs `promote_users`, and the role's raw caps must be a subset of the actor's. Full access requires `manage_options`. Super Admin grants: network admins only, plugin must be network-active. |
| Circumvention | Restrictions via `map_meta_cap` → `do_not_allow` (applies to REST/AJAX/other plugins and to Super Admins). Guardrails always deny user management (incl. WooCommerce `create_customers`), app passwords, WooCommerce API keys (AJAX and `/wc-auth/`), own-account edits, and deactivating/deleting/editing this plugin (every deactivation path, incl. network bulk actions). |
| Persistent access via settings | Temporary users cannot change `users_can_register`, `default_role`, any `*_user_roles`, `admin_email`/`new_admin_email` or `sectl_settings` (generic `pre_update_option` guard, every site); network `registration`, `add_new_users`, `site_admins`; cannot open the raw `options.php` screen, network `site-users.php` / `site-new.php`; cannot drop this plugin from `active_plugins`. Attempts are logged as “Change blocked”. |
| Managing existing access | Every action on a grant (regenerate, reveal, e-mail, extend, edit, delete) re-checks that the actor could have created it (role subset + `manage_options` for full access). |
| Login CSRF / lockouts | Confirmation is forced whenever another user is signed in. The per-IP lockout applies only to unknown links, so valid links keep working behind shared IPs. |
| Token exposure | Links are `/?sectl_login=1#<token>`: the fragment is never sent to the server, so tokens stay out of web server/proxy logs and `Referer` headers. A token-free landing page (`assets/js/access.js`) removes the fragment from the address bar/history and POSTs the token. The older `?sectl_access=<token>` form is still accepted but never generated. |
| Dormant plugins | Restricted users cannot activate plugins that are inactive (meta cap `activate_plugin`); plugins they deactivated themselves can be re-activated (conflict testing). Importers are denied. Active plugins known to allow code/file/role changes trigger a warning in the create form (`sectl_risky_plugins`). |
| Least privilege | New access defaults to the Editor role with restricted access; administrator and full access are explicit choices. |
| Multisite isolation | Every grant is scoped by `blog_id`; out-of-scope REST access returns 404; tokens only work on their own site; network-grant activity is logged under blog `0` (network screen only). Legacy import on multisite: network admins only. |
| Uninstall | Every temporary account on every site is disabled first (covers per-site activations left behind), then data is removed only where the site opted in. |

**Known limitations:** Full access (or any Super Admin) can execute arbitrary code and therefore cannot be
sandboxed. Restricted administrators keep the role's other powers (settings, activating/deactivating other
installed plugins, content). A link is still a secret wherever it was shared (e-mail, chat) and sits in that
browser's history until the landing page has removed the fragment. All of this is stated in the UI, help tabs
and readme.

## Quality checks

```bash
# Coding standards (WordPress + PHPCompatibilityWP, PHP 7.4+). Install once:
composer global require --dev wp-coding-standards/wpcs:^3.1 phpcompatibility/phpcompatibility-wp:*
phpcs                      # from this directory; uses phpcs.xml.dist (prefixes: sectl, SecureTempLogin)

# Plugin Check (requires the Plugin Check plugin on the test site)
wp plugin check secure-temporary-login

# Translations
wp i18n make-pot . languages/secure-temporary-login.pot --domain=secure-temporary-login \
   --exclude=languages,tests,build,reference-plugin
```

## Tests

Run against **local/staging** sites only — the suites create and delete users.

| Suite | What it covers | Command |
|---|---|---|
| Integration (in-process, 125 checks; 2 need WooCommerce) | escalation, validation, capability matrix, token crypto, IP/CIDR, link storage, lifecycle, reassignment, cleanup, token-free logs, account hardening, list queries, importer, WooCommerce analytics, security-review regressions, readable blocked-change descriptions | `wp eval-file wp-content/plugins/temp-login-plugin/tests/integration-tests.php` |
| HTTP security (37 checks; 2 need ACCESS_LOG / DORMANT_PLUGIN) | confirmation/nonce, settings-based persistence, raw options screen, REST/AJAX, app passwords, revocation, reuse, regeneration, password/XML-RPC/reset, 25-way concurrency, rate limiting, login CSRF, mid-session expiry | `WP_PATH=… BASE_URL=… ADMIN_USER=… ADMIN_PASS=… bash tests/http-security-tests.sh` |
| E-mail (18 checks) | link e-mails, resend with one-time token, notifications off by default, alerts, templates | `WP_PATH=… BASE_URL=… MAIL_DIR=… bash tests/email-tests.sh` |
| Multisite (25 checks) | site isolation, temporary Super Admin restrictions, network screens, bulk deactivation, log isolation, network (de)activation | `WP_PATH=… BASE_URL=… ALPHA_PASS=… BETA_PASS=… MAIN_PASS=… bash tests/multisite-tests.sh` |
| Browser + accessibility (65 checks on an empty list, 66 with existing access) | full admin workflow, dialogs, validation UI, mobile layout, guest pages, toolbar, live revocation; axe-core WCAG 2.1 A/AA | `cd tests/ui && npm install && SECTL_BASE_URL=… SECTL_ADMIN_USER=… SECTL_ADMIN_PASS=… npm test` |

**E-mail tests** need mail routed to a local catcher, never a real mailer: run `node tests/mailcatcher.js`
(listens on 127.0.0.1:2525, writes `tests/mail/*.eml`) and add a test-site-only mu-plugin such as:

```php
add_action( 'phpmailer_init', function ( $m ) { $m->isSMTP(); $m->Host = '127.0.0.1'; $m->Port = 2525; $m->SMTPAuth = false; $m->SMTPAutoTLS = false; } );
```

## Releasing

1. Bump the version in `secure-temporary-login.php` (`Version:` header **and** `SECTL_VERSION`) and in
   `readme.txt` (`Stable tag:` plus a `= x.y.z =` changelog entry).
2. Regenerate the translation template, run `phpcs` and the test suites (see above).
3. Build the archive:

   ```bash
   php build/build-zip.php    # → build/secure-temporary-login-<version>.zip
   ```

   The script refuses to build when the version references disagree. The archive contains one
   `secure-temporary-login/` folder (the WordPress.org slug) with only `secure-temporary-login.php`,
   `uninstall.php`, `readme.txt`, `assets/`, `includes/`, `languages/` and `templates/`.
4. Install the ZIP on a clean site and run `wp plugin check secure-temporary-login` there. (Running Plugin
   Check on this repository folder flags the development files, which are never shipped.)
5. Merge to `main`, then push a version tag — this is the only thing that triggers a release:

   ```bash
   git tag 1.0.1 && git push origin 1.0.1          # stable release (commit must be on main)
   git tag 1.0.2-rc1 && git push origin 1.0.2-rc1  # pre-release (any branch)
   ```

   [`.github/workflows/release.yml`](.github/workflows/release.yml) then: validates the tag format
   (`X.Y.Z` or `X.Y.Z-rcN`); checks that the tag matches the `Version:` header, `SECTL_VERSION`, the readme
   `Stable tag` and a changelog entry; lints every shipped PHP file on PHP 7.4; builds the ZIP with
   `build/build-zip.php`; verifies the ZIP has no development files; and publishes a GitHub Release
   (marked *pre-release* for `-rcN`) with the ZIP, a `.sha256` checksum and notes from the readme
   changelog. The ZIP is also kept as a workflow artifact. Pushes to branches never run it. Re-running
   the workflow for an existing release replaces its assets.
6. WordPress.org (not automated yet): copy the ZIP contents to SVN `trunk/` and tag `tags/<version>/`.
   Copy `.wordpress-org/` (icon, banners, screenshots) to the SVN `assets/` folder; they are never part of the
   plugin. Their editable sources are in [`design/`](design/README.md); regenerate icons, banners and
   screenshots with the scripts in [`tools/`](tools/README.md).

## Local development setup

The repository folder sits directly in `wp-content/plugins/`, so WordPress loads it as
`<folder>/secure-temporary-login.php` (activate it from the Plugins screen or with `wp plugin activate <folder>`).
Do **not** use “Delete” on this development copy — it would delete the repository. Test deletion and
uninstall with the built ZIP on a separate site.
