# Release and WordPress.org deployment

TempoGrant – Temporary Login (`tempogrant-temporary-login`) was approved by the WordPress.org Plugins Team in
December 2026. Releases are built on GitHub and published to the plugin's SVN repository by GitHub Actions; nobody
uploads to SVN by hand.

| | |
|---|---|
| GitHub | https://github.com/salmanulharis/tempogrant-temporary-login (private) |
| SVN | https://plugins.svn.wordpress.org/tempogrant-temporary-login |
| Listing | https://wordpress.org/plugins/tempogrant-temporary-login/ |
| Owner / committer | WordPress.org user `techbysh` |

## Release rules (permanent)

1. **A published version is never changed.** Once a version is on WordPress.org or a GitHub release is public, its
   Git tag, GitHub release asset and SVN `tags/X.Y.Z` are never moved, replaced or deleted. Any change, even a
   one-line fix, ships as a new version. The workflows enforce this: an existing SVN tag with different files
   fails the deployment, and the Release workflow refuses to replace an existing release's ZIP.
2. **One version, one source.** The Git tag `vX.Y.Z` (GitHub) and the SVN tag `X.Y.Z` hold the same files: the
   deployment publishes the exact contents of the GitHub release ZIP, after checking that ZIP against its SHA-256
   and against a rebuild of the tagged commit.
3. **Versions only go up** (`X.Y.Z` > every existing SVN tag and trunk's `Stable tag`). Patch for fixes, minor for
   features, major for breaking changes.
4. **Stable releases come from `main`.** Pre-releases (`vX.Y.Z-rcN`), drafts, pull requests and branch pushes
   never reach WordPress.org.
5. **Nothing is committed, tagged, released or deployed without the owner's explicit approval** of that version.

## How it fits together

```
push tag vX.Y.Z ──► Release workflow (.github/workflows/release.yml)
                    validate tag/version · PHP 7.4 lint · build/build-zip.php · verify ZIP
                    · GitHub release with ZIP + .sha256
                          │ success (stable tag on main)
                          ▼
                    Deploy to WordPress.org (.github/workflows/deploy-wordpress-org.yml)
                    job "Verify release package" (no secrets):
                      release published, not draft/pre-release · ZIP = .sha256 = GitHub upload digest
                      · structure and versions · rebuild of the tag has identical files
                    job "WordPress.org SVN" (secrets only when committing):
                      checkout · tag must not exist · version must be newer · stage trunk, tags/X.Y.Z, assets
                      · one atomic commit · read back and compare with the package
```

**Why a custom deployment instead of `10up/action-wordpress-plugin-deploy`?** The 10up action (2.3.0, January
2025) is widely used and was evaluated. It deploys the repository or a build folder rather than a verified release
ZIP, treats an existing SVN tag as success without comparing its files, passes the SVN password as a command-line
argument, and has no version-regression or post-commit checks. The two scripts in `.github/scripts/` follow the
same SVN layout (trunk, tag copied from trunk, assets with MIME types, one commit) and add those checks; they are
short, shellcheck-clean and tested against local SVN repositories. Third-party actions are pinned to commit SHAs
(`actions/checkout` v7.0.1, `actions/upload-artifact` v7.0.2, `actions/download-artifact` v8.0.2,
`shivammathur/setup-php` 2.40.0); update them deliberately, with the new SHA and version comment.

Tests for the deployment (no WordPress.org access): `bash tests/deploy/workflow-plan-tests.sh` (which runs in which
mode) and `bash tests/deploy/svn-deploy-tests.sh <repo> <bundle>` (37 scenarios against local SVN repositories:
first deployment, duplicate, changed tag, older version, file removal, trunk drift, assets, missing credentials,
failed commit). Run them after changing the workflow or the scripts.

### Deployment triggers

| Trigger | What happens |
|---|---|
| Actions → *Deploy to WordPress.org* → Run workflow (branch **main**), mode **dry-run** (default) | Verifies the release and stages the SVN changes, prints them; never commits, uses no credentials. |
| … mode **deploy**, `confirm` = the version (e.g. `1.0.0`) | Publishes that release. |
| … mode **assets-dry-run** | Shows how the SVN `assets/` folder would change to match `.wordpress-org/` on `main`; never commits. |
| … mode **assets-only**, `confirm` = `assets` | Replaces the SVN `assets/` folder with `.wordpress-org/` from `main` (no version needed). |
| *Release* workflow succeeds for a stable tag pushed to `main` | Repository variable `WPORG_AUTO_DEPLOY` = `true`: deploys. Otherwise (default): dry-run only, then deploy manually. |
| Pre-release tag, failed release, pull request, branch push | Nothing is deployed. |

Only one deployment runs at a time (concurrency group `wordpress-org-svn`; a running deployment is never cancelled).
If two runs are queued, GitHub keeps only the newest pending one; re-run the other afterwards. Running the same
deployment twice is harmless: an identical `tags/X.Y.Z` ends the run with "nothing to deploy".

## GitHub configuration (once)

1. **Secrets** (Settings → Secrets and variables → Actions → *Repository secrets*):
   * `SVN_USERNAME` – `techbysh` (case-sensitive WordPress.org username).
   * `SVN_PASSWORD` – the **SVN password** from https://profiles.wordpress.org/techbysh/profile/edit/group/3/?screen=svn-password
     (Account & Security → *SVN password*). It is separate from the WordPress.org login password.
   Both were added on 2026-12-13. Only the SVN job reads them, and only in *deploy* or *assets-only* mode; the
   password reaches `svn` on standard input, is never cached on the runner, and GitHub masks it in logs.
2. **Variable** (same page → *Variables*): `WPORG_AUTO_DEPLOY` = `true` turns on automatic deployment after
   releases. Leave it unset until the first manual deployment has been confirmed; set it to `false` (or delete it)
   at any time to stop automatic deployments.
3. Recommended: protect `main` and tags `v*` (Settings → Rules) so only the owner can push them, and keep Actions
   permissions at "Read repository contents" by default (the workflows request what they need).

There is no way to test SVN credentials without committing (WordPress.org allows anonymous reads), so a wrong
password shows up as a failed commit, which publishes nothing.

## Initial WordPress.org deployment (1.0.0)

State on 2026-12-13: SVN r3865501 contains empty `trunk/`, `tags/` and `assets/`; the approved package is the
GitHub release `v1.0.0` (tag on commit `d3c2cbd`, asset SHA-256
`d8055e007470008d7871a6660b946ddd2b016207c471af57d762c09dba616169`, 41 files). A local dry-run against the live
SVN staged 118 changes: 41 files in `trunk/`, `tags/1.0.0` copied from trunk, 13 files in `assets/`.

1. Merge the deployment workflow to `main` (the workflow must be on the default branch to be run).
2. Actions → *Deploy to WordPress.org* → Run workflow → branch `main`, tag `v1.0.0`, mode `dry-run`. Check the
   summary: package verified (41 identical files), SVN empty, pending changes as above.
3. Run again with mode `deploy` and confirm `1.0.0`. The run ends with "Committed revision N" and "Server contents
   verified against the package".
4. Follow *Release confirmation* below.
5. Optionally set `WPORG_AUTO_DEPLOY` = `true` for future releases.

### Deployment record: 1.0.0 (2026-12-13)

| | |
|---|---|
| Dry-run | Actions run [49138660675](https://github.com/salmanulharis/tempogrant-temporary-login/actions/runs/49138660675): package verified, SVN empty, 118 pending changes, nothing committed. |
| Deployment | Actions run [49139046461](https://github.com/salmanulharis/tempogrant-temporary-login/actions/runs/49139046461) (mode `deploy`, confirmed `1.0.0`, from `main` at `2776006`). |
| SVN commit | **r3865667** by `techbysh`, 2026-12-13 17:15:33 UTC, "Release 1.0.0 (GitHub v1.0.0)": 118 paths (`trunk/` 41 files, `tags/1.0.0` copied from trunk, `assets/` 13 files). |
| Package | GitHub release `v1.0.0`, tag commit `d3c2cbd`, `tempogrant-temporary-login-1.0.0.zip` SHA-256 `d8055e007470008d7871a6660b946ddd2b016207c471af57d762c09dba616169` (matches `.sha256` and GitHub's upload digest; rebuild of the tag identical, 41 files). The release and tag were not modified. |
| Verification | Workflow read-back: trunk, `tags/1.0.0` and assets identical to the package. Independent anonymous `svn export`: `trunk/` and `tags/1.0.0` identical to the release ZIP; `assets/` identical to `.wordpress-org/` at `v1.0.0`; MIME types `image/png` (12) and `image/svg+xml` (1); trunk `Stable tag: 1.0.0`. |
| Directory | At 17:17 UTC the plugin API reported version 1.0.0 (requires 6.2, tested 7.2, PHP 7.4); the listing showed the banner, icon and 8 screenshots; `downloads.wordpress.org/plugin/tempogrant-temporary-login.1.0.0.zip` (141,533 bytes, SHA-256 `d0e962a3…e246`, built by WordPress.org) contains the same 41 files as the GitHub release, byte for byte. |
| Automatic deployment | `WPORG_AUTO_DEPLOY` not set (disabled). |

## Future releases

1. Develop on a branch; bump the version in `tempogrant-temporary-login.php` (`Version:` and
   `TEMPOGRANT_VERSION`) and `readme.txt` (`Stable tag:`, changelog `= X.Y.Z =`, `Upgrade Notice` ≤ 300 characters);
   `build/build-zip.php` refuses to build if they disagree. Update `Tested up to` when a new WordPress version is
   tested.
2. Regenerate the POT:
   `wp i18n make-pot . languages/tempogrant-temporary-login.pot --slug=tempogrant-temporary-login --domain=tempogrant-temporary-login --exclude=tests,build,tools,design,docs,reference-plugin,node_modules,vendor --headers='{"Report-Msgid-Bugs-To":"https://wordpress.org/support/plugin/tempogrant-temporary-login"}'`
3. `phpcs`, the test suites (README → Tests) and Plugin Check with runtime checks on the installed ZIP
   (`wp plugin check tempogrant-temporary-login --require=./wp-content/plugins/plugin-check/cli.php`), on the
   minimum (WordPress 6.2 / PHP 7.4) and the current versions.
4. Get the owner's approval, merge to `main`, then `git tag vX.Y.Z && git push origin vX.Y.Z`.
5. The Release workflow publishes the GitHub release. The deployment then runs automatically (dry-run, or deploy
   with `WPORG_AUTO_DEPLOY`); otherwise run it manually as in steps 2–3 of the initial deployment.
6. Confirm the release (below).

Readme-only or asset-only changes: listing images go through **assets-only** (below). A readme change (for example
`Tested up to`) is shipped with the next version, because published SVN tags are not edited.

### GitHub and SVN version synchronization

| Where | Name | Set by |
|---|---|---|
| Plugin header `Version:` and `TEMPOGRANT_VERSION` | `X.Y.Z` | developer |
| `readme.txt` `Stable tag:` and changelog | `X.Y.Z` | developer |
| Git tag / GitHub release | `vX.Y.Z` | owner (tag push) |
| GitHub asset | `tempogrant-temporary-login-X.Y.Z.zip` + `.sha256` | Release workflow |
| SVN | `trunk/` and `tags/X.Y.Z/` | deployment (`v` removed) |

All must agree; the Release workflow, the build script and the deployment each check it. WordPress.org serves the
SVN tag named by trunk's `Stable tag`.

## Listing assets

The icon, banners and screenshots live in `.wordpress-org/` (sources in `design/`, generators in `tools/`). They
are deployed to SVN `assets/` (not inside trunk) with each release, and can be updated alone:

1. Replace the files in `.wordpress-org/` on a branch; keep the names (`icon-128x128.png`, `icon-256x256.png`,
   `icon.svg`, `banner-772x250.png`, `banner-1544x500.png`, `screenshot-N.png`). Screenshot captions are in
   `readme.txt` → Screenshots, one per file and in the same order; a changed caption ships with the next version.
2. Merge to `main`, run the deployment in mode `assets-dry-run` and check the listed changes, then in mode
   `assets-only` with confirm `assets`. Files removed from `.wordpress-org/` are removed from SVN; MIME types are
   set; `trunk/` and `tags/` are not touched.
3. WordPress.org caches images; changes can take a few hours to appear.

## Automated security review and release confirmation

Since September 2026 WordPress.org runs an automated security review on every new version and offers it to sites
only after it passes, with a cooldown of up to about six hours (make.wordpress.org/plugins). A committed version is
therefore not visible at once; the workflow summary shows which version the directory currently serves.

Confirm each release:

1. SVN: `svn ls https://plugins.svn.wordpress.org/tempogrant-temporary-login/tags/` lists the version; the
   workflow already compared `trunk/` and `tags/X.Y.Z/` with the release file by file.
2. After the review: https://wordpress.org/plugins/tempogrant-temporary-login/ shows the version, banner, icon and
   screenshots; `https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=tempogrant-temporary-login`
   returns the new `version`.
3. Identical files: download `https://downloads.wordpress.org/plugin/tempogrant-temporary-login.X.Y.Z.zip`, unzip
   both ZIPs and compare (`diff -r`), or compare `sha256sum` lists.
4. Install from the directory on a clean site and run the smoke test (create a link, sign in, revoke).
5. Watch the e-mail of the `techbysh` account: review findings arrive there. A finding is fixed in a **new**
   version.

## Failed deployment recovery

SVN commits are atomic: a failed run either committed everything or nothing. Read the failed step in the run log.

| Symptom | Cause | Action |
|---|---|---|
| Verify job: no release / draft / pre-release / checksum mismatch / rebuild differs | release not finished, or the asset is not what the tag builds | Fix the release workflow run; never edit the asset by hand. If the files really differ, release a new version. |
| "is not newer than …" | version not higher than an existing tag or trunk's Stable tag | Bump the version. |
| "already exists with DIFFERENT files" | that version is published | Release a new version; never overwrite. |
| "already exists with exactly these files" | deployment already done | Nothing to do. |
| Commit failed, `E170001` / authorization failed | wrong `SVN_USERNAME`/`SVN_PASSWORD`, or the account is not a committer | Check the username, generate a new SVN password, update the secret, re-run. Nothing was published. |
| Commit failed, `out of date` / conflict | someone committed to SVN during the run | Re-run (it checks out again). |
| Network / timeout before the commit | SVN unreachable | Re-run later. |
| Network error during the commit | unknown whether the commit landed | Re-run in dry-run: identical tag → done; otherwise re-run deploy. |
| Server verification failed after the commit | the commit landed but differs (not expected) | Do not edit the tag. Inspect with `svn export`; ship a corrected new version. |
| A released version is broken | bug | Release a fixed new version (for example 1.0.1). To make sites stop installing the broken one quickly, the plugin's own SVN history can point trunk's `Stable tag` back to the previous good version in an owner-approved manual commit; contact plugins@wordpress.org for security issues. |

Workflow runs can be re-run from the Actions tab ("Re-run failed jobs").

## Credentials and security precautions

* The SVN password is a dedicated WordPress.org SVN password: it cannot sign in to WordPress.org.
* **Rotate** it at least yearly, after anyone else had access to the repository settings, and immediately if a
  leak is suspected: generate a new SVN password on the profile page (the old one stops working), update the
  `SVN_PASSWORD` secret, run a dry-run (and the next deployment) to confirm.
* Never print, echo or commit credentials; never add them to files, release assets, issue text or workflow inputs.
  Do not add `set -x` or debug output to the SVN step.
* Workflow changes that touch secrets or third-party actions need the owner's review. Pin new actions to a full
  commit SHA.
* Keep two-factor authentication on the GitHub and WordPress.org accounts.
* Pull requests from forks never receive secrets; the deployment only runs from `main`.

## Versions and tags (history)

* TempoGrant's first release is **1.0.0**, published on GitHub as the single release `v1.0.0` (Git tags use a
  **`v` prefix**). The release workflow accepts `vX.Y.Z` / `vX.Y.Z-rcN` (and plain `X.Y.Z` for compatibility);
  assets are named `tempogrant-temporary-login-X.Y.Z.zip`.
* Database and migration logic never compare plugin version numbers: the schema uses `TEMPOGRANT_DB_VERSION` (1)
  and the upgrade from Secure Temporary Login is detected from its data.

### Release history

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
locally before the removal.

The plugin was approved in December 2026 (submitted from the `techbysh` account; slug fixed as
`tempogrant-temporary-login`); the SVN repository was created on 2026-12-13. From approval on, the release rules
above apply: `v1.0.0` (commit `d3c2cbd`) is final.

Note for local clones made before 2026-12-10: their `v1.0.0` tag may still point to the retired commit `cd16edb`.
`git fetch origin --tags --force` updates it to `d3c2cbd` (the workflows always use the remote tag).
