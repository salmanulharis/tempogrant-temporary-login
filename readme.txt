=== TempoGrant – Temporary Login ===
Contributors: techbysh
Tags: temporary login, passwordless login, temporary access, support access, security
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Share access, not passwords. Give developers and support staff a private, self-expiring sign-in link. Restricted by default, revocable instantly.

== Description ==

**Share access, not passwords.** TempoGrant lets you give someone access to your site without creating a password for them or sharing yours. Create a private sign-in link, choose what the person can do and for how long, and send it. Access ends on its own, and you can extend or revoke it with one click.

It is built for the everyday situations where someone outside your team needs to get in for a while: a developer fixing a theme, a plugin author's support team, an agency doing an audit, a copywriter adding content.

Everything is free. There are no limits, upsells, premium tiers or tracking.

= Highlights =

* **Unlimited temporary users and links.**
* **Restricted access by default.** Temporary administrators can do their job, including switching plugins off and on again for conflict testing, but cannot install, edit or delete plugins and themes, activate dormant plugins or switch themes, run importers or privacy erasure tools, edit files or post unfiltered HTML. Choose *Full* access per link when you really need it. New access defaults to the Editor role (least privilege).
* **Built-in guardrails at every level.** Temporary users can never manage users, open registration or change the default role, edit role definitions, create application passwords or WooCommerce API keys, change their own account, or disable TempoGrant or its settings. Blocked attempts are logged.
* **Flexible expiry.** Presets, any custom duration, a specific date, or a countdown that starts at the first sign-in. Optional scheduled start. "Never expires" is available only if you explicitly enable it.
* **Usage limits.** Single-use links or any number of sign-ins, enforced atomically even under concurrent requests.
* **IP allowlists.** Individual addresses and CIDR ranges (IPv4 and IPv6), enforced at sign-in and on every request.
* **Instant revocation.** Revoking signs the person out everywhere immediately.
* **One-click extension and reactivation.**
* **Activity log.** Sign-ins, blocked attempts, changes to access and key actions of temporary users (content, media, plugins, themes, important settings, WooCommerce orders).
* **Optional notifications.** E-mail alerts on first sign-in, every sign-in or blocked attempts (all off by default). Send links to guests with an editable template.
* **Bulk actions, search and filters.**
* **Multisite.** Site administrators manage their own site; network administrators can grant network-wide Super Admin access.
* **WooCommerce compatible**, including HPOS. Temporary users are kept out of WooCommerce customer analytics.
* **WP-CLI commands** for automation.
* **Import** users from "Temporary Login Without Password" (old plain-text links are discarded; on multisite, network administrators only).

= Security design =

* Links carry a 256-bit random token. Only a keyed HMAC of the token is stored, so a copy of the database alone cannot be used to sign in.
* The token sits in the link's #fragment, which browsers never send to the server, so it does not appear in web server or proxy logs or in Referer headers. The sign-in page removes it from the address bar and browser history and submits it in a POST body.
* Links are shown once by default. Optionally, they can be stored with authenticated encryption (keys derived from your `wp-config.php` salts) so you can copy them again.
* A confirmation page (on by default) prevents e-mail scanners and chat link previews from using up a link.
* Unknown-link attempts are rate-limited per IP address.
* A temporary account holds its role only while its access is valid. When access expires or is revoked, the account loses its role, every session and its random password.
* Temporary accounts have no e-mail address and cannot use password login, password reset, application passwords or XML-RPC.
* Deactivating the plugin disables every temporary account. Reactivating restores only access that is still valid; expired or revoked access is never restored.
* Restrictions are applied through `map_meta_cap`, so they cover wp-admin, the REST API, AJAX and other plugins alike, and also bind multisite Super Admins.

= Honest limitations =

* **Full access cannot be sandboxed.** Anyone who can install or edit code (Full access, or a Super Admin) can run arbitrary code and therefore bypass any restriction, including expiry. Only grant it to people you would trust with your server.
* **Restricted is not read-only.** A restricted administrator keeps the role's other powers, such as changing ordinary settings, switching plugins off and back on, and editing content. If an *active* plugin offers its own code, file or user-management features (code snippets, file managers, role editors), those remain available; the create form warns you when it detects such plugins.
* **Super Admins** bypass most capability checks in WordPress. TempoGrant blocks what core allows it to block (plus the network screens that create users), but some core screens check Super Admin status directly. Grant network-wide access only when truly necessary.
* A link is still a secret wherever it is stored: in the e-mail or chat where you shared it, and in that browser's history until the page has loaded (the sign-in page then removes the token). Treat links as passwords; regenerate a link if it may have been exposed.
* Behind a reverse proxy, the IP allowlist needs the real client address. Use the `tempogrant_client_ip` filter if your proxy sets a trusted header.

= Formerly Secure Temporary Login =

Before its WordPress.org release, TempoGrant was distributed on GitHub as "Secure Temporary Login" (versions 1.0.0 and 1.0.1). If you use it, TempoGrant can take over its temporary users, links, settings and activity log after you approve the upgrade, and links you have already sent keep working. See the FAQ for details.

== Installation ==

1. Install and activate TempoGrant through **Plugins → Add New Plugin**.
2. Go to **Users → Temporary Access**.
3. Click **Create access link**, choose a role and expiry, and share the link.

== Frequently Asked Questions ==

= I lost a link. Can I see it again? =

By default, no. Only a one-way hash is stored. Use **New link** to generate a replacement; the old link stops working. If you prefer to copy links again later, enable encrypted link storage under **Settings → Link security**.

= What happens when access expires? =

The person is signed out on their next request, the link stops working, and the account is disabled (no role, no sessions). You can reactivate it with a new expiry at any time. Expired accounts are kept unless you turn on automatic deletion.

= What happens to content created by a temporary user? =

It is never deleted. When a temporary user is deleted, their content is reassigned to the user you choose in the settings, the creator of the access, or the first administrator.

= Does it work with security plugins that hide wp-login.php? =

Yes. Links point to your home page (`/?tempogrant_login=1#…`), not to wp-login.php.

= Can a temporary administrator create another administrator to keep access? =

No. Temporary users can never create, edit, promote or delete users, open registration or change the default role, create application passwords or WooCommerce API keys, change their own e-mail or password, or deactivate TempoGrant. With *Full* access they can still install code, which is why restricted access is the default.

= I use Secure Temporary Login. How do I upgrade? =

1. Back up your database.
2. Install TempoGrant and activate it. Leave Secure Temporary Login active for now. Until you approve the upgrade, TempoGrant does nothing and Secure Temporary Login keeps working.
3. On the Plugins screen, click **Upgrade now** (or run `wp tempogrant migration run`). TempoGrant moves your temporary users, links, settings and activity log in one step. Nothing is re-enabled: revoked or expired access stays revoked or expired. Links you have sent and people who are signed in keep working.
4. Deactivate and delete Secure Temporary Login when the notice asks you to. Deleting it no longer affects your data.

On multisite, a network administrator approves the upgrade after network-activating TempoGrant (or activating it on every site where Secure Temporary Login is active). Deactivating Secure Temporary Login *before* installing TempoGrant also works, but it signs temporary users out (they can sign in again with their links).

= Does TempoGrant change other plugins? =

TempoGrant never activates or deactivates any other plugin. (The only activation change it makes is to itself: `wp tempogrant migration rollback` deactivates TempoGrant.) The upgrade from Secure Temporary Login runs only after an administrator approves it. After that approval, and only while Secure Temporary Login is still active, TempoGrant skips Secure Temporary Login's startup callback (on the `plugins_loaded` hook), so that only one plugin enforces your temporary access. Secure Temporary Login stays active until you deactivate it yourself on the Plugins screen. No other plugin is affected.

= Can I go back to Secure Temporary Login? =

Yes. Run `wp tempogrant migration rollback` (after a database backup). It moves the data back, including changes made in TempoGrant, and deactivates TempoGrant. Then activate Secure Temporary Login 1.0.x again (if it is not active any more).

= Is it GDPR friendly? =

TempoGrant registers a suggested privacy policy text and a personal data exporter and eraser. You can anonymize IP addresses in the log and choose how long log entries are kept. It does not contact any external service on its own; the only exception is the optional deactivation feedback, which is sent only if you choose to send it (see External services).

= What happens when I deactivate TempoGrant? =

On the Plugins screen, a short dialog asks why. Answering is optional: **Skip & deactivate** deactivates straight away, and **Cancel** keeps TempoGrant active. If you send an answer, deactivation waits only until your own site has received it (1.5 seconds at most), never for the outside service. Developers can turn the dialog off with `add_filter( 'tempogrant_deactivation_feedback_enabled', '__return_false' );`.

== Screenshots ==

1. All temporary access in one place: role, access level, status, expiry and last sign-in, with quick actions for each person.
2. Create an access link in seconds: who it is for, the role, the access level and when it expires.
3. Advanced options: delayed start, usage limit, IP allowlist, landing page, language, confirmation page and internal notes.
4. The sign-in link is shown once, ready to copy or e-mail. Only a hash of it is stored.
5. The confirmation page stops e-mail scanners and link previews from using up the link.
6. Temporary users see how much time they have left and can end their session at any time.
7. The activity log records sign-ins, changes made, blocked attempts, expiry and revocation.
8. Settings: secure defaults for new access, how links are stored and what happens to expired accounts.

== WP-CLI ==

* `wp tempogrant create --role=editor --name="Jane" --expires=3d [--after-first-login] [--max-uses=1] [--ip=203.0.113.0/24] [--access=full] [--porcelain]`
* `wp tempogrant list [--status=active]`
* `wp tempogrant extend <id> --by=1d | --until="2026-12-31 18:00"`
* `wp tempogrant revoke <id> | --all`
* `wp tempogrant reactivate <id> [--by=1w]`
* `wp tempogrant regenerate <id>`
* `wp tempogrant delete <id> [--reassign=<user-id>] --yes`
* `wp tempogrant cleanup`
* `wp tempogrant import-legacy`
* `wp tempogrant migration status | run | rollback`

== Developer hooks ==

Filters: `tempogrant_deactivation_feedback_enabled`, `tempogrant_deactivation_feedback_payload`, `tempogrant_manage_capability`, `tempogrant_can_assign_role`, `tempogrant_guardrail_capabilities`, `tempogrant_restricted_capabilities`, `tempogrant_protected_options`, `tempogrant_protected_site_options`, `tempogrant_risky_plugins`, `tempogrant_expiry_presets`, `tempogrant_normalize_grant`, `tempogrant_login_url`, `tempogrant_login_redirect`, `tempogrant_client_ip`, `tempogrant_rate_limit_attempts`, `tempogrant_rate_limit_window`, `tempogrant_link_email`, `tempogrant_notification_recipients`.

Actions: `tempogrant_grant_created`, `tempogrant_grant_updated`, `tempogrant_grant_extended`, `tempogrant_grant_revoked`, `tempogrant_grant_reactivated`, `tempogrant_grant_regenerated`, `tempogrant_grant_expired`, `tempogrant_grant_deleted`, `tempogrant_login`, `tempogrant_login_blocked`, `tempogrant_logged`, `tempogrant_track_activity`.

The `sectl_*` names used by Secure Temporary Login still work and trigger a deprecation notice when `WP_DEBUG` is on.

== External services ==

TempoGrant works without any external service. The only connection it can make is the optional deactivation feedback:

* **Google Apps Script** (https://script.google.com), operated by Google for the plugin developer (techbysh), who stores the answers in a Google Sheet to improve TempoGrant.
* **When:** only when an administrator deactivates TempoGrant on the Plugins screen, chooses a reason and clicks **Send & deactivate**. **Skip & deactivate**, **Cancel**, closing the dialog, bulk deactivation and WP-CLI send nothing. Temporary users never see the dialog.
* **What:** the chosen reason, any text typed, the TempoGrant, WordPress and PHP versions, the site language and whether the site is a multisite network. The site address and the administrator's own e-mail address are sent only if they tick "You may reply to me". Nothing is stored on your site.
* How the developer uses, keeps and deletes the answers, and how to ask for deletion: Techbysh WordPress plugin privacy policy, https://www.techbysh.com/policy/wordpress-plugins/
* Google privacy policy: https://policies.google.com/privacy — Google terms of service: https://policies.google.com/terms

== Changelog ==

= 1.1.0 =
* New: optional feedback dialog when TempoGrant is deactivated. Nothing is sent unless you choose to send it; skipping or cancelling never delays deactivation. See External services.

= 1.0.0 =
* Initial WordPress.org release of TempoGrant – Temporary Login: temporary access links with restricted or full access, flexible expiry, usage limits, IP allowlists, instant revocation, an activity log, optional notifications, multisite, WooCommerce and WP-CLI support, and an importer for "Temporary Login Without Password".
* Upgrade path for Secure Temporary Login 1.0.0 and 1.0.1 (the plugin's previous name, distributed on GitHub): after an administrator approves it, TempoGrant takes over temporary users, links, statuses, limits, schedules, settings and the activity log, on single sites and multisite. Existing links and sign-in sessions keep working; revoked or expired access is never re-enabled. `wp tempogrant migration status|run|rollback`.
* Compatibility with Secure Temporary Login: old link parameters still work, `sectl_*` hooks are still called (deprecated), `wp sectl` remains as a deprecated alias of `wp tempogrant`, and old admin page bookmarks are redirected.

== Upgrade Notice ==

= 1.1.0 =
Adds an optional, skippable feedback dialog on deactivation. Nothing is sent unless you choose to send it.

= 1.0.0 =
Initial release. Upgrading from Secure Temporary Login? Back up your database, activate TempoGrant, then click Upgrade now on the Plugins screen.
