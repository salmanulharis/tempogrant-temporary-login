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
4. **Only a version tag releases.** Branch pushes, commits, pull requests and merges never build, release or
   deploy. A stable tag `vX.Y.Z` (on `main`) is a production release: it publishes the GitHub release **and**
   deploys it to WordPress.org automatically. A pre-release tag (`vX.Y.Z-alphaN`, `-betaN`, `-rcN`) only publishes
   a GitHub pre-release for testing; it never reaches WordPress.org, never sees the SVN credentials and never
   becomes the *Latest* release.
5. **Nothing is committed, tagged, released or deployed without the owner's explicit approval** of that version.
   Pushing a stable tag *is* the WordPress.org deployment, so it needs the same approval.

## How it fits together

```
push tag vX.Y.Z[-betaN] ──► Release workflow (.github/workflows/release.yml)
                            job "Build and publish GitHub release":
                              tag format · stable tag on main · version = header, constant, Stable tag, changelog
                              · PHP 7.4 lint · build/build-zip.php · verify ZIP
                              · GitHub release with ZIP + .sha256 (pre-release tags: pre-release, never Latest)
                                  │ success, stable tag only (pre-releases stop here)
                                  ▼
                            job "Deploy to WordPress.org" → calls .github/workflows/deploy-wordpress-org.yml
                              job "Verify release package" (no secrets):
                                tag still on the built commit · release published, not draft/pre-release
                                · ZIP = .sha256 = GitHub upload digest · structure and versions
                                · rebuild of the tag has identical files
                              job "WordPress.org SVN" (secrets only when committing; one at a time):
                                checkout · existing tag: identical = done, different = fail · version must be newer
                                · stage trunk, tags/X.Y.Z, assets · one atomic commit · read back and compare
```

The deployment is a job of the same Release run, so it starts only after the GitHub release has been published
successfully, and the run page shows both. The same deployment workflow can also be run by hand (below).

**Why a custom deployment instead of `10up/action-wordpress-plugin-deploy`?** The 10up action (2.3.0, January
2025) is widely used and was evaluated. It deploys the repository or a build folder rather than a verified release
ZIP, treats an existing SVN tag as success without comparing its files, passes the SVN password as a command-line
argument, and has no version-regression or post-commit checks. The two scripts in `.github/scripts/` follow the
same SVN layout (trunk, tag copied from trunk, assets with MIME types, one commit) and add those checks; they are
short, shellcheck-clean and tested against local SVN repositories. Third-party actions are pinned to commit SHAs
(`actions/checkout` v7.0.1, `actions/upload-artifact` v7.0.2, `actions/download-artifact` v8.0.2,
`shivammathur/setup-php` 2.40.0); update them deliberately, with the new SHA and version comment.

Tests for the pipeline (no GitHub release, tag or WordPress.org access):

* `python3 tests/deploy/workflow-tests.py` (needs PyYAML and bash): which pushes start a release (GitHub's
  tag-filter rules), stable vs pre-release vs rejected tags, that only stable tags reach the WordPress.org job,
  every manual and automatic case of the deployment's plan step, triggers, secrets, permissions and SHA pinning.
* `bash tests/deploy/svn-deploy-tests.sh <repo> <bundle>` (37 scenarios against local SVN repositories: first
  deployment, duplicate, changed tag, older version, file removal, trunk drift, assets, missing credentials,
  failed commit).
* `actionlint` and `shellcheck -S warning .github/scripts/*.sh`.

Run them after changing a workflow or a script.

### Deployment triggers

| Trigger | What happens |
|---|---|
| Push of a stable tag `vX.Y.Z` (commit on `main`) | GitHub release (Latest), then automatic deployment of that release to WordPress.org. |
| Push of `vX.Y.Z-alphaN`, `-betaN`, `-rcN` (also `-beta.2` style), any branch | GitHub pre-release with ZIP and checksum, not Latest. No deployment, no SVN credentials. |
| Push of any other tag (`1.2.0`, `v1.2`, `v1.2.0-dev1` …) | Nothing (or a failed validation that publishes nothing). |
| Branch push, commit, merge, pull request | Nothing. |
| Failed release job | Nothing is deployed. |
| Actions → *Deploy to WordPress.org* → Run workflow (branch **main**), mode **dry-run** (default) | Verifies an existing stable release and stages the SVN changes, prints them; never commits, uses no credentials. |
| … mode **deploy**, `confirm` = the version (e.g. `1.0.0`) | Publishes that release; recovery after a failed automatic deployment. |
| … mode **assets-dry-run** | Shows how the SVN `assets/` folder would change to match `.wordpress-org/` on `main`; never commits. |
| … mode **assets-only**, `confirm` = `assets` | Replaces the SVN `assets/` folder with `.wordpress-org/` from `main` (no version needed). |

Only one SVN job runs at a time (concurrency group `wordpress-org-svn`; a running deployment is never cancelled).
If two runs are queued, GitHub keeps only the newest pending one; re-run the other afterwards. Running the same
deployment twice is harmless: an identical `tags/X.Y.Z` ends the run with "nothing to deploy".

## GitHub configuration (once)

1. **Secrets** (Settings → Secrets and variables → Actions → *Repository secrets*):
   * `SVN_USERNAME` – `techbysh` (case-sensitive WordPress.org username).
   * `SVN_PASSWORD` – the **SVN password** from https://profiles.wordpress.org/techbysh/profile/edit/group/3/?screen=svn-password
     (Account & Security → *SVN password*). It is separate from the WordPress.org login password.
   Both were added on 2026-12-13. Only the SVN job reads them, and only in *deploy* or *assets-only* mode; the
   password reaches `svn` on standard input, is never cached on the runner, and GitHub masks it in logs.
2. Recommended: protect `main` and tags `v*` (Settings → Rules) so only the owner can push them; a stable tag push
   deploys to WordPress.org. Keep Actions permissions at "Read repository contents" by default (the workflows
   request what they need). No repository variables are used.

There is no way to test SVN credentials without committing (WordPress.org allows anonymous reads), so a wrong
password shows up as a failed commit, which publishes nothing.

## Initial WordPress.org deployment (1.0.0)

1.0.0 was deployed by hand through the deployment workflow (dry-run, then deploy), before the automatic
deployment on stable tags existed. It is not affected by later workflow changes.

### Deployment record: 1.0.0 (2026-12-13)

| | |
|---|---|
| Dry-run | Actions run [49138660675](https://github.com/salmanulharis/tempogrant-temporary-login/actions/runs/49138660675): package verified, SVN empty, 118 pending changes, nothing committed. |
| Deployment | Actions run [49139046461](https://github.com/salmanulharis/tempogrant-temporary-login/actions/runs/49139046461) (mode `deploy`, confirmed `1.0.0`, from `main` at `2776006`). |
| SVN commit | **r3865667** by `techbysh`, 2026-12-13 17:15:33 UTC, "Release 1.0.0 (GitHub v1.0.0)": 118 paths (`trunk/` 41 files, `tags/1.0.0` copied from trunk, `assets/` 13 files). |
| Package | GitHub release `v1.0.0`, tag commit `d3c2cbd`, `tempogrant-temporary-login-1.0.0.zip` SHA-256 `d8055e007470008d7871a6660b946ddd2b016207c471af57d762c09dba616169` (matches `.sha256` and GitHub's upload digest; rebuild of the tag identical, 41 files). The release and tag were not modified. |
| Verification | Workflow read-back: trunk, `tags/1.0.0` and assets identical to the package. Independent anonymous `svn export`: `trunk/` and `tags/1.0.0` identical to the release ZIP; `assets/` identical to `.wordpress-org/` at `v1.0.0`; MIME types `image/png` (12) and `image/svg+xml` (1); trunk `Stable tag: 1.0.0`. |
| Directory | At 17:17 UTC the plugin API reported version 1.0.0 (requires 6.2, tested 7.2, PHP 7.4); the listing showed the banner, icon and 8 screenshots; `downloads.wordpress.org/plugin/tempogrant-temporary-login.1.0.0.zip` (141,533 bytes, SHA-256 `d0e962a3…e246`, built by WordPress.org) contains the same 41 files as the GitHub release, byte for byte. |
| Automatic deployment | Not used for 1.0.0 (manual run). Stable tags pushed after 2026-12-13 deploy automatically. |

### Deployment record: 1.1.0 (2026-12-15)

First automatic deployment (tag push → Release run → WordPress.org), approved by the owner after testing
`v1.1.0-rc.2`.

| | |
|---|---|
| First attempt | `v1.1.0` on `4d782b7`, Actions run [49548775615](https://github.com/salmanulharis/tempogrant-temporary-login/actions/runs/49548775615): **failed** in *Stable releases must come from main* before anything was built or published. `git fetch origin main` had no credentials (checkout with `persist-credentials: false`, private repository); this stable-only step had never run (1.0.0 was deployed manually, pre-releases skip it). No GitHub release, no SVN commit. |
| Fix | Commit `a5b6530`: the step asks the compare API (`main...<tag commit>`, job token) instead of fetching; `behind`/`identical` pass, anything else fails. Workflow tests 60/60, actionlint (with shellcheck) clean. No plugin file changed. |
| Re-tag (one-time exception) | With the owner's approval, the unpublished `v1.1.0` tag (object `a483b11` → `4d782b7`) was deleted and re-created on `a5b6530`, because a tag push runs the workflow of the tagged commit. Allowed only because that tag had produced no release, asset, SVN commit or download. Published tags remain immutable. |
| Release | Actions run [49549334556](https://github.com/salmanulharis/tempogrant-temporary-login/actions/runs/49549334556): build, *Verify release package* and *WordPress.org SVN (deploy)* succeeded; main check `identical`. GitHub release `v1.1.0` (Latest) published 2026-12-15 13:19:14 UTC. |
| Package | `tempogrant-temporary-login-1.1.0.zip`, 149,609 bytes, 44 files, SHA-256 `387b0f202b66f6f10a66361340183078f48cf842ed02dc3ec08d235b2c63dd25` (matches `.sha256` and the upload digest; rebuild of the tag identical). Its 44 files are identical, byte for byte, to the tested pre-release `v1.1.0-rc.2` (`4d782b7`, SHA-256 `217bf1bd…61d8`). |
| SVN commit | **r3870392** by `techbysh`, 2026-12-15 13:20:02 UTC, "Release 1.1.0 (GitHub v1.1.0)": `tags/1.1.0` copied from trunk, 15 changes. Workflow read-back: trunk and `tags/1.1.0` match the package (44 files), assets match (13 files). |
| Independent check | Anonymous `svn export -r 3870392` of `trunk/` and `tags/1.1.0`: identical to the release ZIP; trunk `Stable tag: 1.1.0`; `svn ls tags/` = `1.0.0/ 1.1.0/`; `tags/1.0.0` last changed in r3865667 (unchanged); assets MIME types `image/png` (12), `image/svg+xml` (1). |
| Directory | At 13:22 UTC the plugin API reported version 1.1.0 (requires 6.2, tested 7.2, PHP 7.4; versions 1.0.0, 1.1.0), changelog with 1.1.0, listing page “Version 1.1.0”. `downloads.wordpress.org/plugin/tempogrant-temporary-login.1.1.0.zip` (151,903 bytes, SHA-256 `39828a7f…8866`, built by WordPress.org) contains the same 44 files as the GitHub release, byte for byte. |

## Published and development versions

| | Version | Where |
|---|---|---|
| Published (current) | **1.1.0** | GitHub release `v1.1.0` (commit `a5b6530`, Latest), SVN `trunk/` + `tags/1.1.0` (r3870392), WordPress.org (2026-12-15). Adds the optional deactivation feedback dialog, linked to the Techbysh plugin privacy policy. |
| Published | **1.0.0** | GitHub release `v1.0.0` (commit `d3c2cbd`), SVN `trunk/` + `tags/1.0.0` (r3865667), WordPress.org. |
| Development | none | `main` = 1.1.0 plus non-shipped files. The next change needs a new, higher version. |

Workflows, tests and docs on `main` are never shipped.

## Future releases

1. Develop on `main` (or a short-lived branch merged into it); bump the version in `tempogrant-temporary-login.php` (`Version:` and
   `TEMPOGRANT_VERSION`) and `readme.txt` (`Stable tag:`, changelog `= X.Y.Z =`, `Upgrade Notice` ≤ 300 characters);
   `build/build-zip.php` refuses to build if they disagree. Update `Tested up to` when a new WordPress version is
   tested.
2. Regenerate the POT:
   `wp i18n make-pot . languages/tempogrant-temporary-login.pot --slug=tempogrant-temporary-login --domain=tempogrant-temporary-login --exclude=tests,build,tools,design,docs,reference-plugin,node_modules,vendor --headers='{"Report-Msgid-Bugs-To":"https://wordpress.org/support/plugin/tempogrant-temporary-login"}'`
3. `phpcs`, the test suites (README → Tests) and Plugin Check with runtime checks on the installed ZIP
   (`wp plugin check tempogrant-temporary-login --require=./wp-content/plugins/plugin-check/cli.php`), on the
   minimum (WordPress 6.2 / PHP 7.4) and the current versions.
4. Optional, before the stable release: a pre-release for testers, `git tag vX.Y.Z-beta1 && git push origin
   vX.Y.Z-beta1` (or `-alpha1`, `-rc1`). Its ZIP has the final version number inside (`X.Y.Z`); only the asset
   name carries the suffix. It is never deployed. Optionally preview the SVN changes of an existing release with a
   manual dry-run.
5. With the owner's approval: `git tag vX.Y.Z && git push origin vX.Y.Z` on `main`. The Release run publishes the
   GitHub release and then deploys it to WordPress.org. If the deployment job fails, the GitHub release stays as
   it is: fix the cause and use *Re-run failed jobs*, or run the deployment manually (mode `deploy`, confirm the
   version), see *Failed deployment recovery*.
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
* Pull requests from forks never receive secrets; nothing runs on pull requests. Manual deployments run only from
  `main`; automatic ones only for a stable tag on `main`, after the release job.
* Pre-release tags never reach the deployment job, so they never receive the secrets.

## Versions and tags (history)

* TempoGrant's first release is **1.0.0**, published on GitHub as the single release `v1.0.0` (Git tags use a
  **`v` prefix**). The release workflow accepts `vX.Y.Z` and the pre-release forms `vX.Y.Z-alphaN`, `-betaN`,
  `-rcN`; assets are named `tempogrant-temporary-login-X.Y.Z.zip` (pre-releases: `…-X.Y.Z-beta1.zip`).
* 2026-12-13: release pipeline simplified. Stable tags now deploy to WordPress.org automatically as the last job of
  the Release run (previously a separate `workflow_run` deployment gated by the repository variable
  `WPORG_AUTO_DEPLOY`, which no longer exists); alpha and beta tags became GitHub pre-releases; plain `X.Y.Z` tags
  are no longer accepted.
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
above apply: `v1.0.0` (commit `d3c2cbd`) and `v1.1.0` (commit `a5b6530`) are final (see the 1.1.0 record for the
one-time re-tag of the unpublished first `v1.1.0`).

Note for local clones made before 2026-12-10: their `v1.0.0` tag may still point to the retired commit `cd16edb`.
`git fetch origin --tags --force` updates it to `d3c2cbd` (the workflows always use the remote tag).

The deactivation feedback feature was developed on `feature/deactivation-feedback` and merged into `main` on
2026-12-13; the branch was then deleted. `main` is the only development branch.
