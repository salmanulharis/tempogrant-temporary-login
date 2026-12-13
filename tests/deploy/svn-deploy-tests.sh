#!/usr/bin/env bash
# Scenario tests for .github/scripts/wporg-svn-deploy.sh against throwaway local SVN repositories (file://).
# Never contacts WordPress.org.
#
# Usage (Linux with svn, svnadmin, rsync; e.g. an ubuntu:24.04 container):
#   bash tests/deploy/svn-deploy-tests.sh <repository root> <bundle>
# <bundle> is the output of .github/scripts/verify-release-package.sh (folders package/ and assets/).
set -u
REPO="$1"; BUNDLE="$2"
D="${REPO}/.github/scripts/wporg-svn-deploy.sh"
pass=0; fail=0
t() { if [ "$2" = 1 ]; then pass=$((pass+1)); echo "  PASS  $1"; else fail=$((fail+1)); echo "  FAIL  $1"; fi; }
ok() { [ "$1" = 0 ] && echo 1 || echo 0; }
no() { [ "$1" != 0 ] && echo 1 || echo 0; }

rm -rf /tmp/svnrepo /tmp/w*; svnadmin create /tmp/svnrepo
URL=file:///tmp/svnrepo
# Fresh WordPress.org repositories start with empty trunk/ tags/ assets/ (a run without them is tested below too).
svn mkdir -q -m "init" "$URL/trunk" "$URL/tags" "$URL/assets"
export PLUGIN_SLUG=tempogrant-temporary-login SVN_URL="$URL" ASSETS_DIR="$BUNDLE/assets"
export SVN_USERNAME=techbysh SVN_PASSWORD='S3cr3t-Pa55word-xyz'
run() { WORK_DIR="$(mktemp -d)" bash "$D" > /tmp/out.txt 2>&1; echo $?; }
rev() { svn info --show-item revision "$URL"; }

echo "== Dry run of 1.0.0 on an empty repository"
R0=$(rev); rc=$(MODE=dry-run VERSION=1.0.0 PACKAGE_DIR="$BUNDLE/package" SVN_USERNAME= SVN_PASSWORD= run)
t "dry-run exits 0" "$(ok "$rc")"
t "dry-run commits nothing" "$( [ "$(rev)" = "$R0" ] && echo 1 || echo 0)"
t "dry-run lists trunk, tag and assets additions" "$(grep -q 'A  *trunk/tempogrant-temporary-login.php' /tmp/out.txt && grep -qE '^A  \+ +tags/1.0.0$' /tmp/out.txt && grep -q 'A  *assets/banner-1544x500.png' /tmp/out.txt && echo 1 || echo 0)"
t "dry-run says nothing was committed" "$(grep -q 'DRY RUN: nothing was committed' /tmp/out.txt && echo 1 || echo 0)"

echo "== Deploy 1.0.0"
rc=$(MODE=deploy VERSION=1.0.0 PACKAGE_DIR="$BUNDLE/package" run)
t "deploy exits 0" "$(ok "$rc")"
t "exactly one commit" "$( [ "$(rev)" = $((R0+1)) ] && echo 1 || echo 0)"
t "server verification reported" "$(grep -q 'Verified: trunk and tags/1.0.0 on the server match the package (41 files)' /tmp/out.txt && echo 1 || echo 0)"
t "password never printed" "$(grep -q 'S3cr3t' /tmp/out.txt && echo 0 || echo 1)"
svn export -q "$URL/tags/1.0.0" /tmp/wtag; svn export -q "$URL/trunk" /tmp/wtrunk
t "tags/1.0.0 identical to the release ZIP" "$(diff -r /tmp/wtag "$BUNDLE/package" > /dev/null && echo 1 || echo 0)"
t "trunk identical to the release ZIP" "$(diff -r /tmp/wtrunk "$BUNDLE/package" > /dev/null && echo 1 || echo 0)"
t "13 assets at /assets (not in trunk)" "$( [ "$(svn ls "$URL/assets" | wc -l)" = 13 ] && ! svn ls "$URL/trunk" | grep -q banner && echo 1 || echo 0)"
t "PNG MIME type set" "$( [ "$(svn propget svn:mime-type "$URL/assets/screenshot-1.png")" = image/png ] && echo 1 || echo 0)"
t "SVG MIME type set" "$( [ "$(svn propget svn:mime-type "$URL/assets/icon.svg")" = image/svg+xml ] && echo 1 || echo 0)"
t "commit message" "$(svn log -l1 "$URL" | grep -q 'Release 1.0.0' && echo 1 || echo 0)"
t "tag is a copy of trunk (history)" "$(svn log -v -l1 "$URL" | grep -q 'A /tags/1.0.0 (from /trunk:' && echo 1 || echo 0)"
t "no credentials cached in the work dir or HOME" "$(grep -rl 'S3cr3t' /tmp/tmp.* ~/.subversion 2>/dev/null | grep -q . && echo 0 || echo 1)"

echo "== Re-run the same release (duplicate)"
R1=$(rev); rc=$(MODE=deploy VERSION=1.0.0 PACKAGE_DIR="$BUNDLE/package" run)
t "duplicate deploy exits 0 without committing" "$( [ "$rc" = 0 ] && [ "$(rev)" = "$R1" ] && echo 1 || echo 0)"
t "reports already published" "$(grep -q 'already exists with exactly these files' /tmp/out.txt && echo 1 || echo 0)"

echo "== Same version, different files"
rm -rf /tmp/wmod; cp -R "$BUNDLE/package" /tmp/wmod; echo "// changed" >> /tmp/wmod/uninstall.php
rc=$(MODE=deploy VERSION=1.0.0 PACKAGE_DIR=/tmp/wmod run)
t "refuses to overwrite tags/1.0.0" "$( [ "$rc" != 0 ] && [ "$(rev)" = "$R1" ] && grep -q 'never overwritten' /tmp/out.txt && echo 1 || echo 0)"

echo "== Version checks"
rm -rf /tmp/w099; cp -R "$BUNDLE/package" /tmp/w099
sed -i 's/^ \* Version:           1.0.0/ * Version:           0.9.9/' /tmp/w099/tempogrant-temporary-login.php
sed -i 's/^Stable tag: 1.0.0/Stable tag: 0.9.9/' /tmp/w099/readme.txt
rc=$(MODE=deploy VERSION=0.9.9 PACKAGE_DIR=/tmp/w099 run)
t "refuses an older version" "$( [ "$rc" != 0 ] && [ "$(rev)" = "$R1" ] && grep -q 'not newer' /tmp/out.txt && echo 1 || echo 0)"
rc=$(MODE=deploy VERSION=1.0.1 PACKAGE_DIR="$BUNDLE/package" run)
t "refuses a package whose header is not VERSION" "$( [ "$rc" != 0 ] && [ "$(rev)" = "$R1" ] && echo 1 || echo 0)"
rc=$(MODE=deploy VERSION=v1.0.1 PACKAGE_DIR="$BUNDLE/package" run)
t "refuses a v-prefixed VERSION" "$(no "$rc")"

echo "== Upgrade to 1.0.1 (file removed, file added)"
rm -rf /tmp/w101; cp -R "$BUNDLE/package" /tmp/w101
sed -i 's/^ \* Version:           1.0.0/ * Version:           1.0.1/' /tmp/w101/tempogrant-temporary-login.php
sed -i 's/^Stable tag: 1.0.0/Stable tag: 1.0.1/' /tmp/w101/readme.txt
rm /tmp/w101/templates/admin/empty-state.php; echo "<?php // new" > /tmp/w101/includes/class-new.php
rc=$(MODE=deploy VERSION=1.0.1 PACKAGE_DIR=/tmp/w101 run)
t "1.0.1 deploy exits 0" "$(ok "$rc")"
t "removed file deleted from trunk" "$(svn ls "$URL/trunk/templates/admin" | grep -q empty-state && echo 0 || echo 1)"
t "tags/1.0.0 untouched" "$(svn export -q --force "$URL/tags/1.0.0" /tmp/wtag2 && diff -r /tmp/wtag2 "$BUNDLE/package" > /dev/null && echo 1 || echo 0)"
t "tags/1.0.1 has the new file" "$(svn ls "$URL/tags/1.0.1/includes" | grep -q class-new.php && echo 1 || echo 0)"

echo "== Trunk edited directly (drift is reported)"
rm -rf /tmp/wco; svn co -q "$URL/trunk" /tmp/wco; echo "x" >> /tmp/wco/readme.txt; svn ci -q -m drift /tmp/wco
rm -rf /tmp/w102; cp -R /tmp/w101 /tmp/w102
sed -i 's/Version:           1.0.1/Version:           1.0.2/' /tmp/w102/tempogrant-temporary-login.php; sed -i 's/^Stable tag: 1.0.1/Stable tag: 1.0.2/' /tmp/w102/readme.txt
rc=$(MODE=dry-run VERSION=1.0.2 PACKAGE_DIR=/tmp/w102 SVN_USERNAME= SVN_PASSWORD= run)
t "drift warning in dry-run" "$( [ "$rc" = 0 ] && grep -q 'trunk differs from tags/1.0.1' /tmp/out.txt && echo 1 || echo 0)"

echo "== Assets dry run"
rm -rf /tmp/wassets0; cp -R "$BUNDLE/assets" /tmp/wassets0; printf 'y' >> /tmp/wassets0/icon.svg
R2a=$(rev); rc=$(MODE=assets-dry-run ASSETS_DIR=/tmp/wassets0 SVN_USERNAME= SVN_PASSWORD= run)
t "assets-dry-run exits 0, commits nothing, lists the change" "$( [ "$rc" = 0 ] && [ "$(rev)" = "$R2a" ] && grep -q 'M  *assets/icon.svg' /tmp/out.txt && ! grep -q 'trunk/' /tmp/out.txt && echo 1 || echo 0)"

echo "== Assets only"
rm -rf /tmp/wassets; cp -R "$BUNDLE/assets" /tmp/wassets; rm /tmp/wassets/screenshot-8.png; printf 'x' >> /tmp/wassets/icon.svg
R2=$(rev); rc=$(MODE=assets-only ASSETS_DIR=/tmp/wassets run)
t "assets-only exits 0 with one commit" "$( [ "$rc" = 0 ] && [ "$(rev)" = $((R2+1)) ] && echo 1 || echo 0)"
t "assets-only removed screenshot-8 and left trunk alone" "$( ! svn ls "$URL/assets" | grep -q screenshot-8 && [ "$(svn log -v -l1 "$URL" | grep -c '/trunk')" = 0 ] && echo 1 || echo 0)"
rm -rf /tmp/wbad; cp -R "$BUNDLE/assets" /tmp/wbad; touch /tmp/wbad/notes.txt
rc=$(MODE=assets-only ASSETS_DIR=/tmp/wbad run)
t "unexpected asset file refused" "$(no "$rc")"

echo "== Credentials"
rc=$(MODE=deploy VERSION=1.0.2 PACKAGE_DIR=/tmp/w102 SVN_PASSWORD= run)
t "deploy without password fails before committing" "$( [ "$rc" != 0 ] && grep -q 'SVN_PASSWORD secret is not set' /tmp/out.txt && echo 1 || echo 0)"
rc=$(MODE=deploy VERSION=1.0.2 PACKAGE_DIR=/tmp/w102 SVN_USERNAME='bad user' run)
t "malformed username refused" "$(no "$rc")"

echo "== Commit failure (read-only repository) publishes nothing"
cat > /tmp/svnrepo/hooks/pre-commit <<'EOF'
#!/bin/sh
echo "denied by test hook" >&2; exit 1
EOF
chmod +x /tmp/svnrepo/hooks/pre-commit
R3=$(rev); rc=$(MODE=deploy VERSION=1.0.2 PACKAGE_DIR=/tmp/w102 run)
t "commit failure exits non-zero, no revision" "$( [ "$rc" != 0 ] && [ "$(rev)" = "$R3" ] && grep -q 'nothing was published' /tmp/out.txt && echo 1 || echo 0)"
t "password not in failure output" "$(grep -q 'S3cr3t' /tmp/out.txt && echo 0 || echo 1)"
rm /tmp/svnrepo/hooks/pre-commit

echo "== Repository without trunk/tags/assets"
rm -rf /tmp/svnrepo2; svnadmin create /tmp/svnrepo2
rc=$(SVN_URL=file:///tmp/svnrepo2 MODE=deploy VERSION=1.0.0 PACKAGE_DIR="$BUNDLE/package" run)
t "creates the three directories and deploys" "$( [ "$rc" = 0 ] && svn ls file:///tmp/svnrepo2/tags | grep -q 1.0.0 && echo 1 || echo 0)"

echo "== Unreachable repository"
rc=$(SVN_URL=file:///tmp/nope MODE=dry-run VERSION=1.0.0 PACKAGE_DIR="$BUNDLE/package" run)
t "clear failure" "$( [ "$rc" != 0 ] && grep -q 'Cannot check out' /tmp/out.txt && echo 1 || echo 0)"

echo; echo "SVN scenario tests: ${pass} passed, ${fail} failed"
[ "$fail" = 0 ]
