#!/usr/bin/env bash
# Publishes a verified plugin package to the WordPress.org plugin SVN repository.
#
# Called by .github/workflows/deploy-wordpress-org.yml after the package was verified against the GitHub
# release. Can also be run locally against a test repository (SVN_URL=file:///...).
#
# Environment:
#   MODE           dry-run | deploy | assets-only | assets-dry-run   (default: dry-run)
#   PLUGIN_SLUG    WordPress.org slug                     (required)
#   VERSION        X.Y.Z, without "v"                     (required unless MODE=assets-*)
#   PACKAGE_DIR    extracted plugin files (the contents of the slug folder)   (required unless assets-*)
#   ASSETS_DIR     listing assets (.wordpress-org)        (required)
#   SVN_URL        default https://plugins.svn.wordpress.org/$PLUGIN_SLUG
#   WORK_DIR       scratch directory                      (default: mktemp -d)
#   COMMIT_MESSAGE optional commit message
#   SVN_USERNAME, SVN_PASSWORD   only for deploy / assets-only; never printed, passed to svn on stdin.
#   (Dry-run modes never read them.)
#
# Guarantees:
#   * Nothing is committed in dry-run mode, and no credentials are read.
#   * An existing tags/X.Y.Z is never modified: identical contents end the run successfully (nothing to do),
#     different contents fail it.
#   * A version lower than an existing tag or than trunk's Stable tag is refused.
#   * trunk, tags/X.Y.Z and assets are committed together in one atomic commit, then read back from the
#     server and compared with the package file by file.
set -euo pipefail
umask 077

MODE="${MODE:-dry-run}"
: "${PLUGIN_SLUG:?PLUGIN_SLUG is required}"
: "${ASSETS_DIR:?ASSETS_DIR is required}"
SVN_URL="${SVN_URL:-https://plugins.svn.wordpress.org/${PLUGIN_SLUG}}"
SVN_URL="${SVN_URL%/}"

log()   { printf '%s\n' "$*"; }
fail()  { printf '::error::%s\n' "$*"; exit 1; }
warn()  { printf '::warning::%s\n' "$*"; }
summary() { if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then printf '%s\n' "$*" >> "${GITHUB_STEP_SUMMARY}"; fi; }

case "${MODE}" in
	dry-run|deploy|assets-only|assets-dry-run) ;;
	*) fail "Unknown MODE '${MODE}' (dry-run, deploy, assets-only or assets-dry-run)." ;;
esac
ASSETS_ONLY=0; DRY=0
case "${MODE}" in assets-*) ASSETS_ONLY=1 ;; esac
case "${MODE}" in *dry-run) DRY=1 ;; esac

command -v svn   >/dev/null || fail "svn is not installed."
command -v rsync >/dev/null || fail "rsync is not installed."
SVN_VERSION="$(svn --version --quiet)"
log "Subversion ${SVN_VERSION}; target ${SVN_URL}; mode ${MODE}"

WORK_DIR="${WORK_DIR:-$(mktemp -d)}"
mkdir -p "${WORK_DIR}"
WC="${WORK_DIR}/svn"
CFG="${WORK_DIR}/svn-config" # Private Subversion configuration: credentials are never cached on disk.
mkdir -p "${CFG}"
printf '[auth]\nstore-passwords = no\nstore-auth-creds = no\npassword-stores =\n' > "${CFG}/config"
printf '[global]\nstore-passwords = no\nstore-plaintext-passwords = no\n' > "${CFG}/servers"
svn_() { svn --config-dir "${CFG}" --non-interactive "$@"; }

# Lists every regular file below a directory as "sha256  relative/path", ignoring .svn metadata.
manifest() {
	( cd "$1" && find . -type f -not -path '*/.svn/*' -print0 | LC_ALL=C sort -z | xargs -0 -r sha256sum ) | sed 's#  \./#  #'
}
same_tree() { diff <(manifest "$1") <(manifest "$2") > "${WORK_DIR}/diff.txt"; }

# ---------------------------------------------------------------------------------------------------------
# 1. Validate the inputs before touching SVN.
# ---------------------------------------------------------------------------------------------------------
[ -d "${ASSETS_DIR}" ] || fail "ASSETS_DIR '${ASSETS_DIR}' does not exist."
BAD_ASSETS="$(cd "${ASSETS_DIR}" && find . -type f | sed 's#^\./##' | grep -vE '^(icon-(128x128|256x256)\.(png|jpg|gif)|icon\.svg|banner-(772x250|1544x500)(-rtl)?\.(png|jpg)|screenshot-[0-9]+\.(png|jpg|jpeg|gif|webp)|blueprints/blueprint\.json)$' || true)"
[ -z "${BAD_ASSETS}" ] || fail "Unexpected files in the listing assets: ${BAD_ASSETS//$'\n'/, }"
ASSET_COUNT="$(find "${ASSETS_DIR}" -type f | wc -l | tr -d ' ')"
[ "${ASSET_COUNT}" -gt 0 ] || fail "No listing assets in ${ASSETS_DIR}."

if [ "${ASSETS_ONLY}" = 0 ]; then
	: "${VERSION:?VERSION is required}"
	: "${PACKAGE_DIR:?PACKAGE_DIR is required}"
	[[ "${VERSION}" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "VERSION '${VERSION}' must be X.Y.Z."
	MAIN="${PACKAGE_DIR}/${PLUGIN_SLUG}.php"
	[ -f "${MAIN}" ] || fail "Main plugin file ${PLUGIN_SLUG}.php is missing from the package."
	[ -f "${PACKAGE_DIR}/readme.txt" ] || fail "readme.txt is missing from the package."
	HEADER="$(sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*//p' "${MAIN}" | head -1 | tr -d '\r[:space:]')"
	STABLE="$(sed -n 's/^Stable tag:[[:space:]]*//p' "${PACKAGE_DIR}/readme.txt" | head -1 | tr -d '\r[:space:]')"
	DOMAIN="$(sed -n 's/^[[:space:]]*\*[[:space:]]*Text Domain:[[:space:]]*//p' "${MAIN}" | head -1 | tr -d '\r[:space:]')"
	[ "${HEADER}" = "${VERSION}" ] || fail "Package Version header (${HEADER}) is not ${VERSION}."
	[ "${STABLE}" = "${VERSION}" ] || fail "Package readme Stable tag (${STABLE}) is not ${VERSION}."
	[ "${DOMAIN}" = "${PLUGIN_SLUG}" ] || fail "Package Text Domain (${DOMAIN}) is not ${PLUGIN_SLUG}."
	if find "${PACKAGE_DIR}" -name '.*' -not -path "${PACKAGE_DIR}" | grep -q .; then fail "The package contains hidden files."; fi
	PACKAGE_COUNT="$(find "${PACKAGE_DIR}" -type f | wc -l | tr -d ' ')"
	log "Package: ${PACKAGE_COUNT} files, version ${VERSION}."
fi

# ---------------------------------------------------------------------------------------------------------
# 2. Check out only what is needed: trunk and assets in full, tags one level deep.
# ---------------------------------------------------------------------------------------------------------
log "Checking out ${SVN_URL} ..."
svn_ checkout --quiet --depth immediates "${SVN_URL}" "${WC}" || fail "Cannot check out ${SVN_URL}. Does the repository exist and is it reachable?"
REMOTE_REV="$(svn_ info --show-item revision "${WC}")"
for DIR in trunk tags assets; do
	if [ -d "${WC}/${DIR}" ]; then
		if [ "${DIR}" = tags ]; then svn_ update --quiet --set-depth immediates "${WC}/tags"; else svn_ update --quiet --set-depth infinity "${WC}/${DIR}"; fi
	else
		warn "SVN has no /${DIR} directory yet; it will be created."
		svn_ mkdir --quiet "${WC}/${DIR}"
	fi
done
UNEXPECTED="$(cd "${WC}" && find . -mindepth 1 -maxdepth 1 -not -name .svn | sed 's#^\./##' | grep -vxE 'trunk|tags|assets|branches' || true)"
[ -z "${UNEXPECTED}" ] || warn "Unexpected top-level SVN entries: ${UNEXPECTED//$'\n'/, }"

EXISTING_TAGS="$(cd "${WC}/tags" && find . -mindepth 1 -maxdepth 1 -type d -not -name .svn | sed 's#^\./##' | LC_ALL=C sort -V)"
TRUNK_STABLE=""
if [ -f "${WC}/trunk/readme.txt" ]; then
	TRUNK_STABLE="$(sed -n 's/^Stable tag:[[:space:]]*//p' "${WC}/trunk/readme.txt" | head -1 | tr -d '\r[:space:]')"
fi
TRUNK_FILES="$(find "${WC}/trunk" -type f -not -path '*/.svn/*' | wc -l | tr -d ' ')"
log "SVN r${REMOTE_REV}: trunk ${TRUNK_FILES} files (Stable tag: ${TRUNK_STABLE:-none}); tags: ${EXISTING_TAGS:-none}."
summary "**SVN before:** r${REMOTE_REV}; trunk ${TRUNK_FILES} files (Stable tag ${TRUNK_STABLE:-none}); tags ${EXISTING_TAGS//$'\n'/, }"

# ---------------------------------------------------------------------------------------------------------
# 3. Version rules: never touch a published tag, never go backwards.
# ---------------------------------------------------------------------------------------------------------
if [ "${ASSETS_ONLY}" = 0 ]; then
	if [ -d "${WC}/tags/${VERSION}" ]; then
		svn_ export --quiet "${SVN_URL}/tags/${VERSION}" "${WORK_DIR}/existing-tag"
		if same_tree "${WORK_DIR}/existing-tag" "${PACKAGE_DIR}"; then
			log "tags/${VERSION} already exists with exactly these files: nothing to deploy."
			summary "tags/${VERSION} already published with identical files; nothing was committed."
			exit 0
		fi
		head -40 "${WORK_DIR}/diff.txt"
		fail "tags/${VERSION} already exists with DIFFERENT files. Published tags are never overwritten: release a new version."
	fi
	LATEST_TAG="$(printf '%s\n' ${EXISTING_TAGS} | grep -E '^[0-9]+\.[0-9]+\.[0-9]+$' | LC_ALL=C sort -V | tail -1 || true)"
	for OTHER in "${LATEST_TAG}" "${TRUNK_STABLE}"; do
		[ -n "${OTHER}" ] && [ "${OTHER}" != trunk ] || continue
		if [ "$(printf '%s\n%s\n' "${OTHER}" "${VERSION}" | LC_ALL=C sort -V | tail -1)" != "${VERSION}" ] || [ "${OTHER}" = "${VERSION}" ]; then
			fail "Version ${VERSION} is not newer than ${OTHER} (existing tag or trunk Stable tag)."
		fi
	done
	# Report changes made directly in trunk since its stable tag (they are replaced by this release).
	if [ -n "${TRUNK_STABLE}" ] && [ -d "${WC}/tags/${TRUNK_STABLE}" ]; then
		svn_ export --quiet "${SVN_URL}/tags/${TRUNK_STABLE}" "${WORK_DIR}/trunk-stable-tag"
		if ! same_tree "${WC}/trunk" "${WORK_DIR}/trunk-stable-tag"; then
			warn "trunk differs from tags/${TRUNK_STABLE}; those trunk changes will be replaced by ${VERSION}:"
			head -20 "${WORK_DIR}/diff.txt"
		fi
	fi
fi

# ---------------------------------------------------------------------------------------------------------
# 4. Stage the changes in the working copy.
# ---------------------------------------------------------------------------------------------------------
if [ "${ASSETS_ONLY}" = 0 ]; then
	rsync -rc --delete --exclude=.svn "${PACKAGE_DIR}/" "${WC}/trunk/"
fi
rsync -rc --delete --exclude=.svn "${ASSETS_DIR}/" "${WC}/assets/"

# Schedule additions and deletions.
svn_ add --quiet --force --depth infinity "${WC}/trunk" "${WC}/assets" 2>/dev/null || true
svn_ status "${WC}" | sed -n 's/^! *//p' | while IFS= read -r MISSING; do svn_ rm --quiet "${MISSING}@"; done

# Correct MIME types, so WordPress.org serves the images instead of offering them as downloads.
while IFS= read -r -d '' FILE; do
	case "${FILE,,}" in
		*.png) TYPE=image/png ;;
		*.jpg|*.jpeg) TYPE=image/jpeg ;;
		*.gif) TYPE=image/gif ;;
		*.svg) TYPE=image/svg+xml ;;
		*.webp) TYPE=image/webp ;;
		*) continue ;;
	esac
	if [ "$(svn_ propget svn:mime-type "${FILE}" 2>/dev/null || true)" != "${TYPE}" ]; then
		svn_ propset --quiet --force svn:mime-type "${TYPE}" "${FILE}" 2>/dev/null # SVG is text: svn warns, but it must be served as an image. Failures still stop the run (set -e).
	fi
done < <(find "${WC}/assets" -type f -not -path '*/.svn/*' -print0)

# Verify the staged working copy is exactly the package and the assets.
if [ "${ASSETS_ONLY}" = 0 ]; then
	same_tree "${WC}/trunk" "${PACKAGE_DIR}" || { cat "${WORK_DIR}/diff.txt"; fail "Staged trunk does not match the package."; }
	svn_ copy --quiet "${WC}/trunk" "${WC}/tags/${VERSION}"
fi
same_tree "${WC}/assets" "${ASSETS_DIR}" || { cat "${WORK_DIR}/diff.txt"; fail "Staged assets do not match ${ASSETS_DIR}."; }

STATUS="$(svn_ status "${WC}")"
CHANGES="$(printf '%s\n' "${STATUS}" | grep -c '^[AMDR]' || true)"
log ""
log "Pending SVN changes (${CHANGES}):"
printf '%s\n' "${STATUS}" | grep -v "^A  *${WC}/tags/${VERSION:-none}/" | sed "s#${WC}/##" | head -200
summary ""
summary "**Pending SVN changes:** ${CHANGES}"
summary '```'
summary "$(printf '%s\n' "${STATUS}" | sed "s#${WC}/##" | grep -v "^A  *tags/${VERSION:-none}/" | head -100)"
summary '```'

if [ "${CHANGES}" = 0 ]; then
	log "Nothing to commit."
	summary "Nothing to commit."
	exit 0
fi

if [ "${DRY}" = 1 ]; then
	log ""
	log "DRY RUN: nothing was committed."
	summary "**Dry run:** nothing was committed."
	exit 0
fi

# ---------------------------------------------------------------------------------------------------------
# 5. Commit (one atomic commit) and verify what the server now holds.
# ---------------------------------------------------------------------------------------------------------
: "${SVN_USERNAME:?SVN_USERNAME secret is not set}"
: "${SVN_PASSWORD:?SVN_PASSWORD secret is not set}"
[[ "${SVN_USERNAME}" =~ ^[A-Za-z0-9._@-]+$ ]] || fail "SVN_USERNAME contains unexpected characters (check the secret)."
case "${SVN_PASSWORD}" in *$'\n'*|*$'\r'*) fail "SVN_PASSWORD contains a line break (check the secret)." ;; esac

if [ "${ASSETS_ONLY}" = 1 ]; then
	MESSAGE="${COMMIT_MESSAGE:-Update WordPress.org listing assets}"
else
	MESSAGE="${COMMIT_MESSAGE:-Release ${VERSION}}"
fi
log "Committing: ${MESSAGE}"
# The password goes to svn on stdin (never on a command line or in a file); credentials are not cached.
if ! printf '%s' "${SVN_PASSWORD}" | svn --config-dir "${CFG}" --non-interactive --no-auth-cache \
	--username "${SVN_USERNAME}" --password-from-stdin commit -m "${MESSAGE}" "${WC}" > "${WORK_DIR}/commit.log" 2>&1; then
	sed -E 's/(password|passwd)[^ ]*/[redacted]/Ig' "${WORK_DIR}/commit.log" | tail -20
	fail "SVN commit failed; nothing was published (SVN commits are atomic). Check the credentials and the log above."
fi
NEW_REV="$(sed -n 's/^Committed revision \([0-9]*\)\..*/\1/p' "${WORK_DIR}/commit.log" | tail -1)"
log "Committed revision ${NEW_REV}."

# Read back from the server and compare.
VERIFY="${WORK_DIR}/verify"
mkdir -p "${VERIFY}"
svn_ export --quiet "${SVN_URL}/assets" "${VERIFY}/assets"
same_tree "${VERIFY}/assets" "${ASSETS_DIR}" || { cat "${WORK_DIR}/diff.txt"; fail "assets on the server differ from the listing assets."; }
if [ "${ASSETS_ONLY}" = 0 ]; then
	svn_ export --quiet "${SVN_URL}/trunk" "${VERIFY}/trunk"
	svn_ export --quiet "${SVN_URL}/tags/${VERSION}" "${VERIFY}/tag"
	same_tree "${VERIFY}/trunk" "${PACKAGE_DIR}" || { cat "${WORK_DIR}/diff.txt"; fail "trunk on the server differs from the package."; }
	same_tree "${VERIFY}/tag" "${PACKAGE_DIR}" || { cat "${WORK_DIR}/diff.txt"; fail "tags/${VERSION} on the server differs from the package."; }
	log "Verified: trunk and tags/${VERSION} on the server match the package (${PACKAGE_COUNT} files)."
fi
log "Verified: assets on the server match (${ASSET_COUNT} files)."
summary ""
summary "**Committed r${NEW_REV}.** Server contents verified against the package."
if [ -n "${GITHUB_OUTPUT:-}" ]; then echo "revision=${NEW_REV}" >> "${GITHUB_OUTPUT}"; fi
