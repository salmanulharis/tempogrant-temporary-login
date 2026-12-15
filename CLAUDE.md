# TempoGrant – Temporary Login

WordPress plugin, approved on WordPress.org (December 2026). Slug and text domain `tempogrant-temporary-login`;
WordPress.org owner `techbysh`. Minimum WordPress 6.2, PHP 7.4.

* GitHub (private): https://github.com/salmanulharis/tempogrant-temporary-login, default branch `main`
* SVN: https://plugins.svn.wordpress.org/tempogrant-temporary-login
* Listing: https://wordpress.org/plugins/tempogrant-temporary-login/

Details live in `README.md` (architecture, tests, releasing), `docs/release-and-svn.md` (release and deployment
procedure), `docs/wordpress-org-compliance.md` and `docs/security.md`.

## Release rules (permanent)

1. **Never commit, push, tag, create or replace a GitHub release, run a deployment workflow or publish to
   WordPress.org without the owner's explicit approval** for that specific action. Pushing a stable tag is a
   WordPress.org deployment.
2. **A published version is immutable.** Never move, delete, reuse or re-point a version tag (`vX.Y.Z`), never
   replace a published GitHub release asset, never modify an SVN `tags/X.Y.Z`. Every change, however small, gets a
   new, higher version. (`v1.0.0` = commit `d3c2cbd` and `v1.1.0` = commit `a5b6530` are final.)
3. Git tags are `vX.Y.Z`; SVN tags are `X.Y.Z`. The plugin header `Version:`, `TEMPOGRANT_VERSION`, readme
   `Stable tag:` and the changelog entry must all equal the version; `build/build-zip.php` and both workflows check
   this.
4. **Tags are the only release trigger** (`.github/workflows/release.yml`). Branch pushes, commits, merges and pull
   requests never release or deploy.
   * `vX.Y.Z` on `main` → GitHub release (Latest), then the same run deploys exactly that ZIP to WordPress.org
     (`deploy-wordpress-org.yml`, called as its last job, after the release job succeeded).
   * `vX.Y.Z-alphaN` / `-betaN` / `-rcN` → GitHub pre-release with ZIP + checksum only: never deployed, never
     Latest, never given the SVN secrets.
   * Manual runs of *Deploy to WordPress.org* (from `main`, existing stable releases only): `dry-run` (default),
     `deploy` (confirm = version; recovery), `assets-dry-run`, `assets-only` (confirm = `assets`).
   * No manual SVN uploads. No repository variables.
5. Never print, log or store the `SVN_USERNAME` / `SVN_PASSWORD` secrets; keep third-party actions pinned to commit
   SHAs. After changing a workflow or `.github/scripts/`, run `python3 tests/deploy/workflow-tests.py`, the SVN
   scenario tests, `actionlint` and `shellcheck` (docs/release-and-svn.md).
6. `main` is the only long-lived branch. Published: 1.0.0, 1.1.0 (2026-12-15). The next change needs a new, higher version.

## Plugin rules (WordPress.org review history: keep these fixed)

* Prefix everything `tempogrant_` / `TEMPOGRANT_` / namespace `TempoGrant\TemporaryLogin`; text domain string
  literal `tempogrant-temporary-login`.
* Sanitize input, escape output, nonce and capability checks on every entry point; `$wpdb->prepare()` (`%i` for
  identifiers); `ABSPATH` guard in every PHP file.
* No external requests, remote assets, tracking or update checks. The only exception allowed is an external
  service that is opt-in, triggered by an explicit user action and documented in `readme.txt` → External services.
* Load scripts and styles only on TempoGrant's own screens (and, for a deactivation dialog, the Plugins screen);
  scope all CSS; notices contextual and dismissible.
* Use only APIs available in WordPress 6.2 (no `wp_cache_set_last_changed()`, which is 6.3+); PHP 7.4 syntax.
* Never change other plugins' activation state.
* The release ZIP is built from an allowlist (`build/build-zip.php`): only the main file, `uninstall.php`,
  `readme.txt`, `assets/`, `includes/`, `languages/`, `templates/`. Tests, docs, tools, design sources, build
  scripts, `.wordpress-org/` and dotfiles never ship.

## Commands

```bash
php build/build-zip.php                         # build/tempogrant-temporary-login-X.Y.Z.zip
phpcs                                           # phpcs.xml.dist: WordPress + PHPCompatibilityWP 7.4+
wp plugin check tempogrant-temporary-login --require=./wp-content/plugins/plugin-check/cli.php   # on the installed ZIP
```

Test suites and how to run them: README → Tests. Test on disposable sites only (WordPress 6.2 / PHP 7.4 and the
current WordPress / PHP), never on a live site.
