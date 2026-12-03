# Release, submission and SVN deployment

## Versions and tags

* TempoGrant starts at **1.0.0**. Git tags use a **`v` prefix** (`v1.0.0`) because the plain tags `1.0.0` and
  `1.0.1` are the historical releases of Secure Temporary Login and are kept unchanged. The release workflow accepts
  `vX.Y.Z` / `vX.Y.Z-rcN` (and plain `X.Y.Z` for compatibility); assets are named `tempogrant-temporary-login-X.Y.Z.zip`.
* WordPress.org SVN tags are plain numbers (`tags/1.0.0`); the WordPress.org SVN repository has no history yet, so
  there is no conflict there.
* Database and migration logic never compare plugin version numbers: the schema uses `TEMPOGRANT_DB_VERSION` (1)
  and the upgrade from Secure Temporary Login is detected from its data.

## Pre-release checklist

1. Version in `tempogrant-temporary-login.php` (`Version:` and `TEMPOGRANT_VERSION`) and `readme.txt` (`Stable tag:`,
   changelog `= X.Y.Z =`); `build/build-zip.php` refuses to build if they disagree.
2. `wp i18n make-pot . languages/tempogrant-temporary-login.pot --domain=tempogrant-temporary-login --exclude=languages,tests,build,tools,design,docs,reference-plugin,node_modules`
3. `phpcs`, the test suites (README → Tests), Plugin Check (with runtime checks) on the installed ZIP:
   `wp plugin check tempogrant-temporary-login --require=./wp-content/plugins/plugin-check/cli.php`
4. `php build/build-zip.php` → `build/tempogrant-temporary-login-X.Y.Z.zip` (one `tempogrant-temporary-login/`
   folder; only the main file, `uninstall.php`, `readme.txt`, `assets/`, `includes/`, `languages/`, `templates/`).
5. GitHub: merge to `main`, `git tag vX.Y.Z && git push origin vX.Y.Z` → workflow validates, lints on PHP 7.4,
   builds, verifies the ZIP and publishes the release with a SHA-256 file.

## 1.0.0 release correction (2026-12-03, before the WordPress.org submission)

The `v1.0.0` tag was moved once, before the plugin was submitted to WordPress.org, to add the readme FAQ *Does
TempoGrant change other plugins?* (documentation only; every PHP, JS, CSS and translation file is unchanged and the
version stays 1.0.0). The original tag object is preserved as `archive/v1.0.0-d5cab92` (commit `d5cab92`); its
release asset had SHA-256 `76933b9b7404986fe6929fa7ed996a96e6f03496482bcdfc57155562423c630f`. The GitHub release notes
record both checksums. The historical Secure Temporary Login tags `1.0.0` and `1.0.1` were not touched. Tags are not
moved again: any later change gets a new version.

## First submission (once)

Contributor and author: WordPress.org user `techbysh` (`Contributors: techbysh`, `Author: techbysh`). Then:

1. Log in to WordPress.org as `techbysh` (the account that will own the plugin); submit the ZIP at
   https://wordpress.org/plugins/developers/add/ (≤ 10 MB). The slug comes from the Plugin Name header
   (`tempogrant-temporary-login`); it can be changed once before approval, never after.
2. Answer the review e-mail within the stated time; fix issues by uploading a corrected ZIP in the same thread.
3. After approval you receive SVN access: `https://plugins.svn.wordpress.org/tempogrant-temporary-login/`.

## SVN deployment

```bash
svn co https://plugins.svn.wordpress.org/tempogrant-temporary-login svn-tempogrant
cd svn-tempogrant
# trunk = the ZIP contents (never the ZIP itself, never development files)
rm -rf trunk/* && unzip -q ../tempogrant-temporary-login-1.0.0.zip -d /tmp/tg && cp -R /tmp/tg/tempogrant-temporary-login/. trunk/
# assets = listing images (top level, not inside trunk)
cp ../tempogrant-temporary-login/.wordpress-org/* assets/
svn add --force trunk assets
svn propset svn:mime-type image/png assets/*.png
svn propset svn:mime-type image/svg+xml assets/icon.svg
svn ci -m "TempoGrant – Temporary Login 1.0.0"
# release tag from trunk
svn cp trunk tags/1.0.0
svn ci -m "Tagging version 1.0.0"
```

Expected layout (validated locally before submission):

```
trunk/            41 files: tempogrant-temporary-login.php, readme.txt, uninstall.php, assets/, includes/, languages/, templates/
tags/1.0.0/       identical to trunk
assets/           icon-128x128.png, icon-256x256.png, icon.svg, banner-772x250.png, banner-1544x500.png, screenshot-1…8.png
```

`Stable tag: 1.0.0` in `trunk/readme.txt` makes WordPress.org serve `tags/1.0.0`. Since 2026-09 every release passes
an automated security review with a 6-hour cooldown before it is offered (make.wordpress.org/plugins).

## Release confirmation

* https://wordpress.org/plugins/tempogrant-temporary-login/ shows 1.0.0, the banner, icon and 8 screenshots.
* The download ZIP equals the release ZIP: compare file lists/hashes after unpacking.
* Install from the directory on a clean site; run the smoke test (create link, sign in, revoke).

## Updates

1. Bump the version (see checklist), changelog and `Upgrade Notice` (≤ 300 characters).
2. Update `trunk/` from the new ZIP (`svn rm` files that no longer exist), commit, then `svn cp trunk tags/X.Y.Z`.
3. Update `Stable tag` last. Readme-only or asset-only changes do not need a new version.
4. Keep only one or two old tags.
