#!/usr/bin/env bash
# Creates a throwaway WordPress demo site for the WordPress.org screenshots.
#
# - Builds the production ZIP from this repository and installs the plugin from it.
# - Uses a NEW folder (DEMO_DIR) and a NEW database (DB_NAME) from tools/screenshots/.env;
#   refuses to run if either already exists, so an existing WordPress site is never touched.
# - Seeds fictional demo data (example.com addresses, RFC 5737 IP addresses).
# - Generates a random admin password and a self-signed certificate in tools/screenshots/.state/.
#
# Requirements: bash, php (with mysqli), WP-CLI (wp), openssl, a local web server serving DEMO_DIR at DEMO_PATH.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
STATE="$HERE/.state"
MARKER=".tempogrant-screenshot-demo"

[ -f "$HERE/.env" ] || { echo "Copy tools/screenshots/config.example.env to tools/screenshots/.env and adjust it." >&2; exit 1; }
set -a
# shellcheck disable=SC1091
. "$HERE/.env"
set +a
: "${DEMO_DIR:?set DEMO_DIR in .env}" "${DEMO_PATH:?set DEMO_PATH in .env}" "${DB_NAME:?set DB_NAME in .env}" "${DB_USER:?set DB_USER in .env}"
export DB_HOST="${DB_HOST:-localhost}" DB_PASS="${DB_PASS:-}"

[[ "$DEMO_PATH" =~ ^/[A-Za-z0-9._/-]+$ ]] || { echo "DEMO_PATH must look like /tempogrant-screenshots" >&2; exit 1; }
DEMO_PATH="${DEMO_PATH%/}"
if [ -e "$DEMO_DIR" ]; then
	echo "Refusing: $DEMO_DIR already exists. Use a new folder, or run teardown.sh if it is a previous demo site." >&2
	exit 1
fi

# Unpacking WordPress needs more than PHP's default 128M. The official launcher reads WP_CLI_PHP_ARGS;
# a phar called directly as "wp" is run through php with the higher limit instead.
export WP_CLI_PHP_ARGS="${WP_CLI_PHP_ARGS:--d memory_limit=512M}"
WP_BIN="$(command -v wp)" || { echo "WP-CLI (wp) not found." >&2; exit 1; }
if head -c 200 "$WP_BIN" | grep -q -a 'php'; then WP_CMD=(php -d memory_limit=512M "$WP_BIN"); else WP_CMD=("$WP_BIN"); fi
W() { "${WP_CMD[@]}" --path="$DEMO_DIR" --url=https://example.com "$@"; }

echo "== Building the production ZIP"
php "$ROOT/build/build-zip.php"
VERSION="$(sed -n "s/.*define( 'TEMPOGRANT_VERSION', '\([^']*\)' );.*/\1/p" "$ROOT/tempogrant-temporary-login.php")"
ZIP="$ROOT/build/tempogrant-temporary-login-$VERSION.zip"

echo "== Creating the demo database ($DB_NAME)"
php "$HERE/db.php" create

echo "== Creating the demo site in $DEMO_DIR"
mkdir -p "$DEMO_DIR"
echo "Screenshot demo site created by tools/screenshots/setup.sh; safe to delete with teardown.sh." > "$DEMO_DIR/$MARKER"
# WordPress is downloaded as the official ZIP package and extracted with PHP's ZipArchive: PHP's tar
# reader truncates the long file names in recent WordPress releases, and `tar` is not always available.
if [ -n "${WP_VERSION:-}" ]; then CORE_URL="https://wordpress.org/wordpress-$WP_VERSION.zip"; else CORE_URL="https://wordpress.org/latest.zip"; fi
DL_TMP="${DEMO_DIR%/}.download"
rm -rf "$DL_TMP" && mkdir -p "$DL_TMP"
curl -fsSL "$CORE_URL" -o "$DL_TMP/wordpress.zip"
php -r '$z = new ZipArchive(); if ( true !== $z->open( $argv[1] ) || ! $z->extractTo( $argv[2] ) ) { fwrite( STDERR, "Could not extract WordPress.\n" ); exit( 1 ); }' "$DL_TMP/wordpress.zip" "$DL_TMP"
cp -R "$DL_TMP/wordpress/." "$DEMO_DIR/"
rm -rf "$DL_TMP"
W config create --dbname="$DB_NAME" --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --skip-check --quiet \
	--extra-php < <(sed "s|__DEMO_PATH__|$DEMO_PATH|" "$HERE/wp-config-extra.php")

mkdir -p "$STATE"
ADMIN_PASS="$(php -r 'echo bin2hex(random_bytes(16));')"
umask 077
printf 'TEMPOGRANT_ADMIN_USER=alex\nTEMPOGRANT_ADMIN_PASS=%s\n' "$ADMIN_PASS" > "$STATE/credentials.env"
# Relative file names: MSYS_NO_PATHCONV keeps "/CN=..." intact in Git Bash on Windows.
( cd "$STATE" && MSYS_NO_PATHCONV=1 openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=example.com" \
	-keyout key.pem -out cert.pem 2>/dev/null ) || { echo "openssl could not create the demo certificate." >&2; exit 1; }
umask 022

W core install --title="Northwind Studio" --admin_user=alex --admin_password="$ADMIN_PASS" --admin_email=alex@example.com --skip-email
W user update alex --display_name="Alex Morgan" --first_name=Alex --last_name=Morgan --nickname=Alex --quiet
W option update timezone_string "Europe/London" --quiet
W option update blogdescription "Design studio" --quiet
W plugin delete akismet hello --quiet 2>/dev/null || true
mkdir -p "$DEMO_DIR/wp-content/mu-plugins"
cp "$HERE/demo-environment.php" "$DEMO_DIR/wp-content/mu-plugins/"
W plugin install "$ZIP" --activate

echo "== Seeding demo data"
W eval-file "$HERE/seed.php" --user=alex

echo
echo "Demo site ready (served at $LOCAL_ORIGIN$DEMO_PATH/, seen by the browser as https://example.com)."
echo "Next: node tools/screenshots/capture.js [--install]   When done: bash tools/screenshots/teardown.sh"
