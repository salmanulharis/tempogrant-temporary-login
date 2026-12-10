# Security notes — TempoGrant – Temporary Login 1.0.0

The full security model is summarised in the repository [README](../README.md#security-model-summary). This file
records the release audits and the limitations that cannot be removed.

## WordPress.org review corrections (2026-12-05, included in 1.0.0 before approval)

| # | Severity | Finding | Fix | Regression test |
|---|---|---|---|---|
| R1 | High | Import from Temporary Login Without Password: `_wtlwp_expire` holds a timestamp for fixed expiries but the *mode key* (e.g. `day_after_access`) for after-first-access links until first use, when it is replaced by `now + duration`. 1.0.0 imported an already-used after-access account as active and unused, so its countdown restarted. | `Legacy_Importer::legacy_expiry()` derives status, mode and expiry from `_wtlwp_expire`, `_wtlwp_last_login` and `_wtlwp_login_count`. Known keys on unused accounts become “after first use” (not started); used accounts with a key, unknown keys, empty, zero, non-numeric, out-of-range and past values import **expired** (fail closed) with an explanatory note. Use count is preserved; repeated imports skip existing accounts. | `tests/legacy-import-tests.php` (68 checks: every mode, used/unused/expired/disabled/malformed, consume does not restart, repeated import, authorization). |
| R2 | Medium | Sign-in nonces for signed-out visitors are the same for everyone (user 0, no session token), so they did not bind the sign-in POST to the browser that loaded the landing page. | The landing page sets a random HttpOnly, `SameSite=Lax` session cookie `tempogrant_csrf_<COOKIEHASH>`; the open and confirmation nonces are created and verified with that value in the action. Missing, invalid, expired or cross-browser nonces show the confirmation page instead of signing in. A GET never signs in. Token checks are unchanged. | HTTP suite “Sign-in CSRF” (GET, no/invalid/empty/expired nonce, no cookie, other browser, wrong cookie name, previous tick accepted, confirmation nonce cross-session). |
| R3 | Low | Bulk actions relied on the menu capability; the handler itself checked only the nonce. | Action allowlist, `check_admin_referer( 'bulk-grants' )`, then an explicit `can_manage()` check (403). | HTTP “Admin entry points” (editor, missing/invalid/expired/other-user nonces); integration “Bulk actions”. |
| R4 | Low | Two admin CSS selectors (`[aria-invalid]`, `.button.is-busy`) and two access-page selectors (`*`, `h1`) were not scoped. | Scoped to `.tempogrant-wrap`/`.tempogrant-dialog` and `.tempogrant-access`. The locked-settings notice for temporary users is dismissible. | Browser suite (axe), visual check. |

Not a defect: `wp_cache_get_last_changed()` exists since WordPress 4.7 (only `wp_cache_set_last_changed()` is 6.3, and it is not used). Verified on a genuine WordPress 6.2.0 / PHP 7.4.33 install, with and without a Redis object cache (see `docs/wordpress-org-compliance.md`). After the second review the dependency was removed anyway (R5).

## Second WordPress.org review (2026-12-10, included in 1.0.0 before approval)

| # | Severity | Finding | Fix | Regression test |
|---|---|---|---|---|
| R5 | Info (compatibility concern repeated by the reviewer) | Grant cache keys used `wp_cache_get_last_changed()`. | Plugin-owned generation key (`wp_cache_get`/`wp_cache_add`/`wp_cache_set`, global group registered by the repository itself, new generation on table installation). Security-relevant reads still bypass the cache and sign-in still requires the atomic `consume()` UPDATE, so stale, poisoned or evicted cache entries cannot restore expired or revoked access. | Integration “Object cache” (13 + 1 Multisite checks: caching active, fresh reads, invalidation, evicted generation, concurrent generation adopted, reinstall, revoke visible, poisoned cache refused by fresh read, `consume()` and session check, network-wide generation); lifecycle suite with Redis (stale expiry across reactivation, reused IDs after reinstall). |
| R6 | Low (Guideline 7) | TempoGrant's screen let core fetch the translations list from api.wordpress.org (`wp_dropdown_languages()` without `translations`). | Local list passed (core's cached list or the installed locales). | Lifecycle outbound-request log (all TempoGrant screens); manual check with a second language installed and no cached list. |

## 1.0.0 release audit (2026-12-02)

An independent read-only review of every shipped file was done, followed by fixes and regression tests.

| # | Severity | Finding | Fix | Regression test |
|---|---|---|---|---|
| 1 | Medium | Multisite with per-site activation: a temporary user could set an e-mail address and password through a site where TempoGrant is not active, then reuse that session (cookies are shared in subdirectory networks) and survive “New link”. | Sessions of temporary users are accepted only when started by a link (session tag); sessions from before an upgrade from Secure Temporary Login stay valid. Rejected sessions are destroyed. Planted e-mail addresses are removed on the next request. “New link” also rotates the password. | HTTP: “session not started by a link is refused”, “refusal logged”, “planted e-mail address removed”; integration: “new link also rotates the account password”. |
| 2 | Low | Signed-out visitors could be signed into an attacker's temporary account by a cross-site POST (logged-out nonces are not user-bound). | POSTs carrying a token are refused when the browser marks them `Sec-Fetch-Site: cross-site`, or (browsers without Fetch Metadata) when `Origin` names another host. `Origin: null` is not decisive: browsers send it for same-origin forms on `no-referrer` pages such as the sign-in page (caught by the browser suite during this audit). | HTTP: “POST from another origin refused”, “POST marked cross-site refused”, “same-origin POST still signs in”, “same-origin POST with Origin: null signs in”; browser suite sign-in flow. |
| 3 | Low | A restricted temporary administrator could use core privacy erasure to blank activity-log IPs of temporary access. | Restricted mode denies `export_others_personal_data` / `erase_others_personal_data`; the plugin's exporter and eraser do nothing for any temporary user. | Integration: two checks. |
| 4 | Low | Restricted mode allowed switching to an installed but inactive theme (runs its code). | `switch_themes` denied in restricted mode (like dormant plugins). | Integration: “switching to another installed theme denied”. |
| 5 | Low | Upgrade logic could run expensive checks on every anonymous request while incomplete; a failed run retried forever; deactivation could skip disabling accounts in an intermediate state. | Upgrade only after administrator approval (cheap “awaiting” state); only an interrupted *approved* run resumes; failed/conflicting runs wait for the administrator; deactivation disables accounts whenever TempoGrant's table exists, without booting. | Upgrade suites (dormant, approval, resume, concurrency). |
| 7 | Low (found by tests) | On WordPress < 6.3 `nocache_headers()` omits `no-store`, so sign-in pages could be stored by caches. | `Cache-Control: … no-store, private` sent explicitly. | HTTP “security headers present” on WordPress 6.2. |
| 8 | Info (found by tests) | Uninstall left expiring transients (rate limits, notices). | Uninstall deletes the plugin's transients on every site. | Lifecycle check: no `tempogrant` options after uninstall. |
| 6 | Info | Unknown-link attempts from many addresses could flood the log/transients. | Global ceiling (500 per window) for logged failures and per-address state. | HTTP: “no log rows written once the ceiling is reached”. |

Verified safe in the same review: token generation, keyed-hash lookup and constant-time comparison, atomic usage
limits, fresh database reads for every access decision, session invalidation, IP allowlist (REMOTE_ADDR only), login
redirect validation, legacy parameter mapping, every REST permission callback, admin-post/bulk handlers (nonce +
capability), Guard capability matrix and protected options, SQL preparation, output escaping, absence of
`unserialize`/`eval`/file writes, migration not influenceable by visitors, uninstall disabling every account first.

Static analysis: PHPStan level 5 with WordPress stubs — no defects; remaining reports are stub gaps (WP-CLI utils,
`DB_NAME`), template variables provided by the including method, and intentional defensive checks. Secret scanning
(gitleaks 8.30.1, history and working tree): no leaks. Development dependencies: `npm audit` 0 vulnerabilities.

## Limitations that cannot be removed

* **Full access and Super Admins can run code** (install/edit plugins), so they can bypass any restriction, including
  expiry. Restricted access is the default; full access is an explicit choice with a warning.
* **Restricted is not read-only.** The role's other powers remain (ordinary settings, content, switching active
  plugins off and back on). Code, file or user-management features of other *active* plugins remain available; the
  create form warns about known ones.
* **Super Admins bypass most capability checks.** Some core network screens check Super Admin status directly.
* **A link is a secret wherever it was shared** (e-mail, chat, browser history until the landing page loads).
* **Behind a reverse proxy** the IP allowlist needs the real client address (`tempogrant_client_ip` filter).
* **Cross-site POST refusal relies on browser headers** (`Sec-Fetch-Site`, `Origin`); very old browsers send
  neither. Every sign-in additionally needs a nonce bound to the browser's own `tempogrant_csrf_*`
  cookie, which another site can neither read nor set. A browser that blocks cookies cannot sign in (it could not
  keep a session anyway). Anyone who *opens* a link that skips confirmation is signed in by design: that is what
  the link is for. The confirmation page (default on) remains the main defence against link scanners.
* **Multisite per-site activation:** protections run only on sites where TempoGrant is active. Temporary accounts
  have no role elsewhere, sessions must come from a link, and e-mail addresses are removed; network-activate for
  the strongest guarantees.
* **Migration window:** an approved upgrade runs under a database lock; concurrent requests wait for it (up to
  15 s). A request that still cannot proceed fails closed: neither plugin boots and temporary users are treated as
  signed out for that request only (sessions are kept).
