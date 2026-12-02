# Security notes — TempoGrant – Temporary Login 1.0.0

The full security model is summarised in the repository [README](../README.md#security-model-summary). This file
records the 1.0.0 release audit and the limitations that cannot be removed.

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
* **Cross-site POST protection relies on browser headers** (`Sec-Fetch-Site`, `Origin`); very old browsers send
  neither. The confirmation page (default on) remains the main defence against link scanners.
* **Multisite per-site activation:** protections run only on sites where TempoGrant is active. Temporary accounts
  have no role elsewhere, sessions must come from a link, and e-mail addresses are removed; network-activate for
  the strongest guarantees.
* **Migration window:** an approved upgrade runs under a database lock; concurrent requests wait for it (up to
  15 s). A request that still cannot proceed fails closed: neither plugin boots and temporary users are treated as
  signed out for that request only (sessions are kept).
