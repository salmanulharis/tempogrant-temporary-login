#!/usr/bin/env bash
# Removes the demo site created by setup.sh: its folder, its database and the local state
# (password, certificate). Refuses to delete anything that setup.sh did not create.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MARKER=".tempogrant-screenshot-demo"

[ -f "$HERE/.env" ] || { echo "No tools/screenshots/.env found." >&2; exit 1; }
set -a
# shellcheck disable=SC1091
. "$HERE/.env"
set +a
: "${DEMO_DIR:?}" "${DB_NAME:?}" "${DB_USER:?}"
export DB_HOST="${DB_HOST:-localhost}" DB_PASS="${DB_PASS:-}"

if [ -e "$DEMO_DIR" ]; then
	[ -f "$DEMO_DIR/$MARKER" ] || { echo "Refusing: $DEMO_DIR was not created by setup.sh (marker file missing)." >&2; exit 1; }
	if [ -f "$DEMO_DIR/wp-config.php" ]; then
		SITE_DB="$(sed -n "s/.*define( *'DB_NAME', *'\([^']*\)' *);.*/\1/p" "$DEMO_DIR/wp-config.php" | head -1)"
		[ "$SITE_DB" = "$DB_NAME" ] || { echo "Refusing: the demo site uses database '$SITE_DB', but .env says '$DB_NAME'." >&2; exit 1; }
	fi
	php "$HERE/db.php" drop
	rm -rf "$DEMO_DIR"
	echo "Removed $DEMO_DIR"
else
	echo "$DEMO_DIR does not exist; nothing to remove."
fi
rm -rf "$HERE/.state"
echo "Removed local state (demo password and certificate)."
