# Manual testing checklist — Secure Temporary Login 1.0.1

Use a local or staging site. Keep one browser signed in as an administrator ("Admin") and use a
private/incognito window (or a second browser) for the temporary user ("Guest").
Plugin screen: **Users → Temporary Access**.

## 1. Creating access

| # | Steps | Expected result |
|---|---|---|
| 1.1 | Open Temporary Access on a site with no access yet. | Empty state with explanation and **Create your first access link**. |
| 1.2 | Click **Create access link**. | Dialog opens with Role **Editor**, Access level **Restricted**, Expires **1 week**, confirmation page enabled (Advanced). |
| 1.3 | Pick **Full** access. | Warning about code execution appears; switching back to Restricted hides it. |
| 1.4 | Enter an invalid e-mail or `not-an-ip` in Allowed IP addresses, submit. | Inline error on that field; nothing is created. |
| 1.5 | Create access with a name, role Administrator, 1 day. | Result dialog shows a link like `…/?sectl_login=1#…`, a **Copy** button, and "will not be shown again". |
| 1.6 | Close the dialog. | Success notice; the row shows name, role + *Restricted* badge, *Active*, expiry, "Never signed in". |
| 1.7 | Try each expiry type: custom duration (e.g. 90 minutes), specific date, "at first sign-in". | Expires column shows the matching text; "at first sign-in" shows e.g. "1 day after first sign-in". |
| 1.8 | Advanced → set a start date tomorrow. | Status *Scheduled*; opening the link says "Not available yet". |
| 1.9 | Open **Advanced options** on a wide screen, then at phone width. | Wide: fields in each row start on the same line (Access starts / Usage limit, Language / confirmation checkbox). Phone: one column, even spacing, nothing cut off. |

## 2. Signing in (Guest window)

| # | Steps | Expected result |
|---|---|---|
| 2.1 | Paste the link from 1.5. | Brief "Opening your sign-in link…", then a confirmation page (name, role, expiry). Address bar no longer shows the `#…` token. |
| 2.2 | Click **Continue to sign in**. | Lands in wp-admin; amber toolbar item "Temporary access · … left". |
| 2.3 | Open the link without the `#…` part. | "Link incomplete" message. |
| 2.4 | In the Admin window, open the same link. | Confirmation page warns you will be signed out first (no silent switch). |
| 2.5 | Toolbar → **End my session now**. | "Session ended" page; Guest is signed out. |
| 2.6 | Check the web server access log for the token (text after `#`). | Not present. |

## 3. What a restricted temporary administrator can and cannot do (Guest)

| # | Steps | Expected result |
|---|---|---|
| 3.1 | Posts/Pages/Media, WooCommerce screens. | Work normally. |
| 3.2 | Plugins screen. | No **Add New Plugin**, no **Activate** on inactive plugins, no **Deactivate** for Secure Temporary Login. Other active plugins can be deactivated, and those can be re-activated. |
| 3.3 | Users → Add User, Profile, Tools → Import. | "Not allowed" / screens hidden. |
| 3.4 | Settings → General: tick *Anyone can register*, role *Administrator*, change admin e-mail; save. | Notice explains these stay unchanged; after saving they are unchanged. |
| 3.5 | Appearance → Theme/Plugin file editor, Customizer → Additional CSS. | Not available. |
| 3.6 | Visit `/wp-admin/options.php`. | "Temporary users cannot access this screen." |
| 3.7 | WooCommerce → Settings → Advanced → REST API → Add key. | Refused. |
| 3.8 | Repeat 3.2 and 3.5 with a **Full** access link. | Plugin install/editors available; user management and this plugin still protected. |

## 4. Managing access (Admin)

| # | Steps | Expected result |
|---|---|---|
| 4.1 | Row → **Extend** → +7 days. | Dialog shows current expiry; new expiry is 7 days later; notice "Access extended". |
| 4.2 | Row → **Revoke** while Guest is signed in; Guest reloads. | Confirm dialog (Cancel focused); Guest is signed out immediately; link shows "Access revoked". |
| 4.3 | Row → **Reactivate**. | Active again (expired access asks for a new expiry). |
| 4.4 | Row → **New link**; open the old link. | Old link: "Link not valid"; new link works; Guest sessions ended. |
| 4.5 | Row → **Edit**: change name, usage limit 1. | Saved; "0 of 1 uses"; after one sign-in a second use says "Link already used". |
| 4.6 | Advanced → Allowed IP `203.0.113.1`, open link from your machine. | "Access restricted". |
| 4.7 | Select rows → bulk **Extend by 1 day**, **Revoke**, **Delete permanently**. | Confirmation for revoke/delete; counts in the notice. |
| 4.8 | Delete a temporary user who created a post. | Post remains, reassigned (Settings → reassignment target / creator). |
| 4.9 | Search, status views (Active/Scheduled/Expired/Revoked), role filter, sorting. | List filters correctly. |
| 4.10 | Activity log tab, filter "Sign-ins & security", click a person. | Sign-ins, blocked attempts, changes, "Change blocked" entries described in plain language (e.g. "Tried to change the default role for new users", never `option:…`); no links/tokens anywhere. |

## 5. Settings (Admin)

| # | Steps | Expected result |
|---|---|---|
| 5.1 | Link security → **Store links encrypted**; create access. | Row gets **Copy link**; switching back to "only once" removes stored links. |
| 5.2 | Enable **Allow "Never expires"**. | Warning shown; "Never" appears in the expiry list. |
| 5.3 | Notifications: all off by default. Enable first sign-in alerts, sign in as Guest. | One e-mail to the creator/configured addresses; no link inside. |
| 5.4 | Create access with an e-mail and "E-mail the link". | Guest receives the template e-mail; link works. |
| 5.5 | Cleanup → delete after N days. | Expired/revoked users removed after N days (or run `wp sectl cleanup`). |
| 5.6 | Emergency → **Revoke all access now**. | Every active access revoked and signed out. |

## 6. Lifecycle and environment

| # | Steps | Expected result |
|---|---|---|
| 6.1 | Deactivate the plugin (as Admin). | Every temporary account loses its role; Guest sessions end. |
| 6.2 | Reactivate. | Only still-valid access is restored; expired/revoked stays disabled. |
| 6.3 | Install `build/secure-temporary-login-1.0.1.zip` on a clean site; enable "remove all data" and delete the plugin. | Temporary users removed (content reassigned), tables and settings gone. |
| 6.4 | Multisite: site admin creates access; another site's admin and links cannot see/use it; Network Admin → Users → Temporary Access lists all. | Isolation holds; Super Admin access only from Network Admin. |
| 6.5 | WP-CLI: `wp sectl create --role=editor --expires=2h`, `wp sectl list`, `wp sectl revoke <id>`. | Link printed once; list/revoke work. |
| 6.6 | Mobile width (≈390 px): list, dialogs, sign-in pages. | Usable without horizontal scrolling. |
