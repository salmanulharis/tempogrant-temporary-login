#!/usr/bin/env bash
# Verifies that a published GitHub release is a deployable WordPress.org package and prepares it for SVN.
#
#   1. The release exists, is published (not a draft) and is not a pre-release.
#   2. Its ZIP matches both the release's .sha256 file and the SHA-256 digest GitHub recorded for the upload.
#   3. The ZIP has the expected structure, contains no development files and declares the right version.
#   4. The tagged commit, rebuilt with its own build/build-zip.php, produces exactly the same files.
#
# Environment:
#   PLUGIN_SLUG  WordPress.org slug                   (required)
#   TAG          GitHub tag, e.g. v1.0.0              (required)
#   SOURCE_DIR   checkout of the tagged commit        (required; build/build-zip.php is run there)
#   OUT_DIR      output: OUT_DIR/package (plugin files), OUT_DIR/assets (.wordpress-org)   (required)
#   PHP          PHP binary                           (default: php)
#   GH_TOKEN, GITHUB_REPOSITORY   for the gh CLI
#   RELEASE_DIR  optional: use already downloaded assets from this folder instead of gh (local testing)
set -euo pipefail

: "${PLUGIN_SLUG:?}" "${TAG:?}" "${SOURCE_DIR:?}" "${OUT_DIR:?}"
PHP="${PHP:-php}"
fail() { printf '::error::%s\n' "$*"; exit 1; }
log()  { printf '%s\n' "$*"; }

[[ "${TAG}" =~ ^v?[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "Only stable tags (vX.Y.Z) can be deployed; got '${TAG}'."
VERSION="${TAG#v}"
ASSET="${PLUGIN_SLUG}-${VERSION}.zip"
WORK="$(mktemp -d)"
mkdir -p "${OUT_DIR}"

manifest() { ( cd "$1" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 -r sha256sum ) | sed 's#  \./#  #'; }

# 1-2. Release metadata and checksums.
if [ -n "${RELEASE_DIR:-}" ]; then
	cp "${RELEASE_DIR}/${ASSET}" "${RELEASE_DIR}/${ASSET}.sha256" "${WORK}/"
	GITHUB_DIGEST=""
	log "Using local release files from ${RELEASE_DIR} (no GitHub metadata check)."
else
	gh release view "${TAG}" --json tagName,isDraft,isPrerelease,assets > "${WORK}/release.json" \
		|| fail "No GitHub release for ${TAG}. Push the tag and let the Release workflow finish first."
	[ "$(jq -r .isDraft "${WORK}/release.json")" = false ] || fail "Release ${TAG} is a draft."
	[ "$(jq -r .isPrerelease "${WORK}/release.json")" = false ] || fail "Release ${TAG} is a pre-release."
	GITHUB_DIGEST="$(jq -r --arg n "${ASSET}" '.assets[] | select(.name == $n) | .digest // ""' "${WORK}/release.json" | sed 's/^sha256://')"
	jq -e --arg n "${ASSET}.sha256" '.assets[] | select(.name == $n)' "${WORK}/release.json" > /dev/null \
		|| fail "Release ${TAG} has no ${ASSET}.sha256."
	gh release download "${TAG}" --pattern "${ASSET}" --pattern "${ASSET}.sha256" --dir "${WORK}" \
		|| fail "Release ${TAG} has no asset ${ASSET}."
fi
ACTUAL="$(sha256sum "${WORK}/${ASSET}" | cut -d' ' -f1)"
EXPECTED="$(cut -d' ' -f1 "${WORK}/${ASSET}.sha256")"
[ "${ACTUAL}" = "${EXPECTED}" ] || fail "${ASSET}: SHA-256 ${ACTUAL} does not match its .sha256 file (${EXPECTED})."
if [ -n "${GITHUB_DIGEST}" ]; then
	[ "${ACTUAL}" = "${GITHUB_DIGEST}" ] || fail "${ASSET}: SHA-256 ${ACTUAL} does not match GitHub's upload digest (${GITHUB_DIGEST})."
fi
DIGEST_NOTE=""
[ -z "${GITHUB_DIGEST}" ] || DIGEST_NOTE=" and the GitHub upload digest"
log "${ASSET}: SHA-256 ${ACTUAL} (matches the .sha256 file${DIGEST_NOTE})."

# 3. Structure.
unzip -Z1 "${WORK}/${ASSET}" > "${WORK}/files.txt"
[ "$(cut -d/ -f1 "${WORK}/files.txt" | sort -u)" = "${PLUGIN_SLUG}" ] || fail "The ZIP must contain exactly one folder, ${PLUGIN_SLUG}/."
if grep -E '/(tests|docs|tools|build|design|reference-plugin|node_modules|vendor|\.github|\.wordpress-org)/|/\.|README\.md$|TESTING\.md$|phpcs|CLAUDE\.md$|\.(sh|zip|map|ts|scss)$' "${WORK}/files.txt"; then
	fail "Development files found in ${ASSET}."
fi
mkdir -p "${WORK}/release"
unzip -q "${WORK}/${ASSET}" -d "${WORK}/release"
PKG="${WORK}/release/${PLUGIN_SLUG}"
for F in "${PLUGIN_SLUG}.php" readme.txt uninstall.php; do [ -f "${PKG}/${F}" ] || fail "${F} missing from ${ASSET}."; done
HEADER="$(sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*//p' "${PKG}/${PLUGIN_SLUG}.php" | head -1 | tr -d '\r[:space:]')"
CONSTANT="$(grep -oE "define\( '[A-Z_]+_VERSION', '[^']+' \)" "${PKG}/${PLUGIN_SLUG}.php" | head -1 | sed -E "s/.*, '([^']+)'.*/\1/")"
STABLE="$(sed -n 's/^Stable tag:[[:space:]]*//p' "${PKG}/readme.txt" | head -1 | tr -d '\r[:space:]')"
DOMAIN="$(sed -n 's/^[[:space:]]*\*[[:space:]]*Text Domain:[[:space:]]*//p' "${PKG}/${PLUGIN_SLUG}.php" | head -1 | tr -d '\r[:space:]')"
log "Version header ${HEADER}, version constant ${CONSTANT}, Stable tag ${STABLE}, Text Domain ${DOMAIN}."
[ "${HEADER}" = "${VERSION}" ] && [ "${CONSTANT}" = "${VERSION}" ] && [ "${STABLE}" = "${VERSION}" ] || fail "Version references in ${ASSET} do not all equal ${VERSION}."
[ "${DOMAIN}" = "${PLUGIN_SLUG}" ] || fail "Text Domain must be ${PLUGIN_SLUG}."
grep -qx "= ${VERSION} =" "${PKG}/readme.txt" || fail "readme.txt has no changelog entry = ${VERSION} =."

# 4. Rebuild from the tagged commit with its own build script and compare file by file.
( cd "${SOURCE_DIR}" && "${PHP}" build/build-zip.php 2> "${WORK}/build-skips.txt" ) || { cat "${WORK}/build-skips.txt"; fail "build/build-zip.php failed for ${TAG}."; }
mkdir -p "${WORK}/rebuild"
unzip -q "${SOURCE_DIR}/build/${PLUGIN_SLUG}-${VERSION}.zip" -d "${WORK}/rebuild"
if ! diff <(manifest "${PKG}") <(manifest "${WORK}/rebuild/${PLUGIN_SLUG}") > "${WORK}/diff.txt"; then
	cat "${WORK}/diff.txt"
	fail "The release ZIP differs from a rebuild of ${TAG}."
fi
COUNT="$(wc -l < "${WORK}/files.txt" | tr -d ' ')"
log "Rebuild of ${TAG} matches the release ZIP: ${COUNT} identical files."

# Outputs: the exact release files, and the listing assets of the tagged commit.
rm -rf "${OUT_DIR}/package" "${OUT_DIR}/assets"
cp -R "${PKG}" "${OUT_DIR}/package"
cp -R "${SOURCE_DIR}/.wordpress-org" "${OUT_DIR}/assets"
manifest "${OUT_DIR}/package" > "${OUT_DIR}/package.sha256"
printf '%s  %s\n' "${ACTUAL}" "${ASSET}" > "${OUT_DIR}/release-zip.sha256"
if [ -n "${GITHUB_OUTPUT:-}" ]; then
	{ echo "version=${VERSION}"; echo "zip_sha256=${ACTUAL}"; echo "files=${COUNT}"; } >> "${GITHUB_OUTPUT}"
fi
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
	printf '**Package:** `%s` (%s files), SHA-256 `%s`; identical to a rebuild of `%s`.\n' "${ASSET}" "${COUNT}" "${ACTUAL}" "${TAG}" >> "${GITHUB_STEP_SUMMARY}"
fi
