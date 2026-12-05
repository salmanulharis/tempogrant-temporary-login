#!/usr/bin/env bash
# Further upgrade scenarios on a FRESH single site: the old plugin deactivated before the upgrade, the old plugin
# activated again after it, and TempoGrant deactivation/reactivation of migrated access.
#
# Usage: WP_PATH=/path/to/wordpress BASE_URL=https://site.test LEGACY_ZIP=secure-temporary-login-1.0.1.zip \
#        ZIP=build/tempogrant-temporary-login-1.0.0.zip bash tests/upgrade-scenario-tests.sh
set -u
: "${WP_PATH:?set WP_PATH}" "${BASE_URL:?set BASE_URL}" "${LEGACY_ZIP:?set LEGACY_ZIP}" "${ZIP:?set ZIP}"
B="${BASE_URL%/}"
T="$(mktemp -d)"
pass=0; fail=0
t() { if [ "$2" = "1" ]; then pass=$((pass+1)); echo "  PASS  $1"; else fail=$((fail+1)); echo "  FAIL  $1 ${3:-}"; fi; }
W() { wp --path="$WP_PATH" "$@" 2>&1 | grep -v -E "^(Deprecated|PHP Deprecated|Failed loading)|^$" | tr -d '\r'; }
Q() { printf '%s' '<?php global $wpdb; foreach ( (array) $wpdb->get_results( $args[0], ARRAY_N ) as $x ) { echo implode( "\t", $x ), "\n"; }' > "$T/q.php"; W eval-file "$T/q.php" "$1" --skip-plugins --skip-themes; }
eq() { [ "$1" = "$2" ] && echo 1 || echo 0; }
# signin JAR URL [FIELD] [TARGET]: what the landing-page script does, in one cookie jar: load the landing page
# (TempoGrant: browser-binding cookie + nonce; Secure Temporary Login before the upgrade: no nonce), then POST the token.
signin() {
	local n; n=$(curl -sk -b "$1" -c "$1" "${2%%#*}" | grep -o 'name="_tempogrant_open" value="[^"]*"' | sed 's/.*value="//;s/"//')
	curl -sk -b "$1" -c "$1" -o /dev/null -w "%{http_code}" --data-urlencode "${3:-tempogrant_access}=${2##*#}" ${n:+--data-urlencode "_tempogrant_open=$n"} "${4:-$B/}" | tr -d '\r'
}
admin_ok() { curl -sk -b "$1" -o /dev/null -w "%{http_code}" "$B/wp-admin/$2" | tr -d '\r'; }
role_of() { W user get "$1" --field=roles; }
P="$(W eval 'global $wpdb; echo $wpdb->base_prefix;' --skip-plugins --skip-themes)"

echo "== Old plugin deactivated before installing TempoGrant"
W plugin install "$LEGACY_ZIP" --activate >/dev/null
URL_A=$(W sectl create --porcelain --skip-confirmation --role=editor --name="Alpha" --expires=1d | grep sectl_login)
URL_R=$(W sectl create --porcelain --skip-confirmation --role=editor --name="Romeo" --expires=1d | grep sectl_login)
UA=$(Q "SELECT user_id FROM ${P}sectl_grants WHERE label='Alpha'"); UR=$(Q "SELECT user_id FROM ${P}sectl_grants WHERE label='Romeo'")
W sectl revoke "$(Q "SELECT id FROM ${P}sectl_grants WHERE label='Romeo'")" >/dev/null
W plugin deactivate secure-temporary-login >/dev/null
t "old deactivation disabled accounts (its documented behaviour)" "$(eq "$(role_of "$UA")" "")"
W plugin install "$ZIP" --activate >/dev/null
t "nothing re-enabled before approval" "$(eq "$(role_of "$UA")/$(W tempogrant migration status | grep -o 'State: [a-z]*')" "/State: awaiting")"
W tempogrant migration run >/dev/null
t "valid access re-enabled after approval" "$(eq "$(role_of "$UA")" editor)"
t "revoked access not restored" "$(eq "$(role_of "$UR")/$(Q "SELECT status FROM ${P}tempogrant_grants WHERE label='Romeo'")" "/revoked")"
t "old link signs in" "$(eq "$(signin "$T/a" "$URL_A")" 302)"
t "revoked link refused" "$( [ "$(signin "$T/r" "$URL_R")" != 302 ] && echo 1 || echo 0)"

echo "== Old plugin activated again after the upgrade"
W plugin activate secure-temporary-login >/dev/null
t "TempoGrant data untouched" "$(eq "$(Q "SELECT COUNT(*) FROM ${P}tempogrant_grants")" 2)"
t "state stays ready; old plugin kept from booting" "$(eq "$(W eval '$p=new ReflectionProperty("SecureTempLogin\\Plugin","instance"); $p->setAccessible(true); echo null===$p->getValue()?"off":"on", "/", TempoGrant\TemporaryLogin\Migration::state();')" "off/ready")"
t "session still valid with both active" "$(eq "$(admin_ok "$T/a" "")" 200)"
LAND=$(curl -sk "$B/?sectl_login=1")
t "only TempoGrant serves the sign-in page" "$(echo "$LAND" | grep -q 'name="tempogrant_access"' && ! echo "$LAND" | grep -q 'name="sectl_access"' && echo 1 || echo 0)"
t "old plugin found no data to manage" "$(eq "$(Q "SELECT COUNT(*) FROM ${P}sectl_grants")" 0)"

echo "== TempoGrant deactivate / reactivate"
W plugin deactivate secure-temporary-login >/dev/null
W plugin deactivate tempogrant-temporary-login >/dev/null
t "deactivation disables accounts" "$(eq "$(role_of "$UA")/$(admin_ok "$T/a" "")" "/302")"
W plugin activate tempogrant-temporary-login >/dev/null
t "reactivation restores only valid access" "$(eq "$(role_of "$UA")/$(role_of "$UR")" "editor/")"
n=$(grep -cE 'PHP (Fatal|Warning|Parse)|database error' "$WP_PATH/wp-content/debug.log" 2>/dev/null); t "no PHP errors in debug.log (${n:-0})" "$(eq "${n:-0}" 0)"
echo "UPGRADE SCENARIOS RESULT: $pass passed, $fail failed"
