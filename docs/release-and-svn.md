# Release, submission and SVN deployment

## Versions and tags

* TempoGrant's first release is **1.0.0**, published on GitHub as the single release `v1.0.0` (Git tags use a
  **`v` prefix**). The release workflow accepts `vX.Y.Z` / `vX.Y.Z-rcN` (and plain `X.Y.Z` for compatibility);
  assets are named `tempogrant-temporary-login-X.Y.Z.zip`.
* WordPress.org SVN tags are plain numbers (`tags/1.0.0`); the WordPress.org SVN repository has no history yet, so
  there is no conflict there.
* Database and migration logic never compare plugin version numbers: the schema uses `TEMPOGRANT_DB_VERSION` (1)
  and the upgrade from Secure Temporary Login is detected from its data.

## Pre-release checklist

1. Version in `tempogrant-temporary-login.php` (`Version:` and `TEMPOGRANT_VERSION`) and `readme.txt` (`Stable tag:`,
   changelog `= X.Y.Z =`); `build/build-zip.php` refuses to build if they disagree.
2. `wp i18n make-pot . languages/tempogrant-temporary-login.pot --slug=tempogrant-temporary-login --domain=tempogrant-temporary-login --exclude=tests,build,tools,design,docs,reference-plugin,node_modules,vendor --headers='{"Report-Msgid-Bugs-To":"https://wordpress.org/support/plugin/tempogrant-temporary-login"}'`
3. `phpcs`, the test suites (README → Tests), Plugin Check (with runtime checks) on the installed ZIP:
   `wp plugin check tempogrant-temporary-login --require=./wp-content/plugins/plugin-check/cli.php`
4. `php build/build-zip.php` → `build/tempogrant-temporary-login-X.Y.Z.zip` (one `tempogrant-temporary-login/`
   folder; only the main file, `uninstall.php`, `readme.txt`, `assets/`, `includes/`, `languages/`, `templates/`).
5. GitHub: merge to `main`, `git tag vX.Y.Z && git push origin vX.Y.Z` → workflow validates, lints on PHP 7.4,
   builds, verifies the ZIP and publishes the release with a SHA-256 file.

## Release history

The corrections requested in the first WordPress.org review (see `docs/security.md` and
`docs/wordpress-org-compliance.md`) are part of 1.0.0, because the plugin had not been approved yet. On 2026-12-06
the GitHub releases and tags were consolidated into one stable release, `v1.0.0`, built by the release workflow from
the final commit. Retired: the Secure Temporary Login releases and tags `1.0.0`/`1.0.1`, the earlier `v1.0.0`
release (asset SHA-256 `77ad61ee…ab62f`) and the tag `archive/v1.0.0-d5cab92`. All of their commits are still in
`main`; release assets, release metadata, tag objects and a bundle of every ref were archived locally before the
removal.

On 2026-12-10 the second WordPress.org review (still before approval) led to one more correction of 1.0.0: the
plugin-owned cache generation, the offline language field and `Tested up to: 7.2` (see `docs/security.md` R5/R6).
The `v1.0.0` release and tag were replaced with the owner's approval; the version stays 1.0.0. Retired: the tag on
commit `cd16edb` and its release asset (SHA-256 `e998e59f2e7f5d5649925e70eb05a94976c42faaf1eb869aa3180ee2a89701e0`).
The commit is still in `main`; the asset, release metadata, tag object and a bundle of every ref were archived
locally before the removal. Once the plugin is approved, tags are never moved: any later change gets a new version.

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
