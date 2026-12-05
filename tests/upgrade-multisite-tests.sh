#!/usr/bin/env bash
# Multisite upgrade tests: Secure Temporary Login 1.0.x -> TempoGrant – Temporary Login.
#
# Usage: WP_PATH=/path/to/network BASE_URL=https://host/network MODE=network|persite \
#        LEGACY_ZIP=secure-temporary-login-1.0.1.zip ZIP=build/tempogrant-temporary-login-1.0.0.zip \
#        bash tests/upgrade-multisite-tests.sh
# Needs a FRESH subdirectory network (it creates the sites "alpha" and "beta"). MODE=network: the old plugin is
# network-active; MODE=persite: it is active on alpha and beta individually. Local/staging sites only.
set -u
: "${WP_PATH:?set WP_PATH}" "${BASE_URL:?set BASE_URL}" "${MODE:?set MODE}" "${LEGACY_ZIP:?set LEGACY_ZIP}" "${ZIP:?set ZIP}"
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
	curl -sk -b "$1" -c "$1" -o /dev/null -w "%{http_code}" --data-urlencode "${3:-tempogrant_access}=${2##*#}" ${n:+--data-urlencode "_tempogrant_open=$n"} "${4:-${2%%\?*}}" | tr -d '\r'
}
admin_ok() { curl -sk -b "$1" -o /dev/null -w "%{http_code}" "$2" | tr -d '\r'; }
state_on() { W --url="$1" tempogrant migration status | grep -o 'State: [a-z]*'; }

P="$(W eval 'global $wpdb; echo $wpdb->base_prefix;' --skip-plugins --skip-themes)"
W site create --slug=alpha --title=Alpha >/dev/null
W site create --slug=beta --title=Beta >/dev/null
A_ID=$(W site list --field=blog_id --path="$WP_PATH" | sed -n 2p); B_ID=$(W site list --field=blog_id | sed -n 3p)
W plugin install "$LEGACY_ZIP" >/dev/null
if [ "$MODE" = network ]; then
	W plugin activate secure-temporary-login --network >/dev/null
else
	W --url="$B/alpha/" plugin activate secure-temporary-login >/dev/null
	W --url="$B/beta/" plugin activate secure-temporary-login >/dev/null
fi
W --url="$B/alpha/" option update sectl_settings '{"default_role":"author","store_links":1}' --format=json >/dev/null
W --url="$B/beta/" option update sectl_settings '{"default_role":"contributor"}' --format=json >/dev/null
UA=$(W --url="$B/alpha/" sectl create --porcelain --skip-confirmation --role=editor --name="Alpha One" --expires=1d | grep sectl_login)
UB=$(W --url="$B/beta/" sectl create --porcelain --skip-confirmation --role=editor --name="Beta One" --expires=1d | grep sectl_login)
UB2=$(W --url="$B/beta/" sectl create --porcelain --skip-confirmation --role=editor --name="Beta Two" --expires=1d | grep sectl_login)
if [ "$MODE" = network ]; then
	UN=$(W sectl create --porcelain --skip-confirmation --super-admin --name="Net Admin" --expires=1d | grep sectl_login)
fi
t "alpha link signs in before upgrade" "$(eq "$(signin "$T/a" "$UA" sectl_access)" 302)"
ROWS=$(Q "SELECT COUNT(*) FROM ${P}sectl_grants")

echo "== TempoGrant activated on alpha only ($MODE)"
W plugin install "$ZIP" >/dev/null
W --url="$B/alpha/" plugin activate tempogrant-temporary-login >/dev/null
t "activation alone moves nothing (awaiting approval)" "$(eq "$(Q "SHOW TABLES LIKE '${P}sectl_grants'")/$(state_on "$B/alpha/")" "${P}sectl_grants/State: awaiting")"
W --url="$B/alpha/" tempogrant migration run >/dev/null 2>&1
t "approval refused while TempoGrant does not cover every site of the old plugin" "$(eq "$(Q "SHOW TABLES LIKE '${P}sectl_grants'")/$(Q "SHOW TABLES LIKE '${P}tempogrant%'" | wc -l)" "${P}sectl_grants/0")"
t "old plugin keeps working on beta meanwhile" "$(eq "$(signin "$T/b" "$UB" sectl_access)" 302)"
t "alpha session still valid meanwhile" "$(eq "$(admin_ok "$T/a" "$B/alpha/wp-admin/")" 200)"
t "network-wide notice explains the requirement" "$(W --url="$B/alpha/" eval 'wp_set_current_user(1); set_current_screen("plugins"); TempoGrant\TemporaryLogin\Migration::notices();' | grep -q 'network-activated' && echo 1 || echo 0)"

if [ "$MODE" = network ]; then
	echo "== Network-activate TempoGrant and approve"
	W plugin activate tempogrant-temporary-login --network >/dev/null
	W tempogrant migration run >/dev/null
	STATE_URL="$B/"
else
	echo "== Activate TempoGrant on beta as well and approve"
	W --url="$B/beta/" plugin activate tempogrant-temporary-login >/dev/null
	W --url="$B/alpha/" tempogrant migration run >/dev/null
	STATE_URL="$B/alpha/" # Neither plugin is active on the main site in this mode.
fi
t "upgrade completed" "$(eq "$(Q "SHOW TABLES LIKE '${P}sectl%'" | wc -l)/$(Q "SELECT COUNT(*) FROM ${P}tempogrant_grants")/$(state_on "$STATE_URL")" "0/$ROWS/State: ready")"
t "per-site settings moved (alpha, beta)" "$(eq "$(W --url="$B/alpha/" option get tempogrant_settings --format=json)|$(W --url="$B/beta/" option get tempogrant_settings --format=json)" '{"default_role":"author","store_links":1}|{"default_role":"contributor"}')"
t "old settings gone on both sites" "$(eq "$(Q "SELECT COUNT(*) FROM ${P}${A_ID}_options WHERE option_name='sectl_settings'")$(Q "SELECT COUNT(*) FROM ${P}${B_ID}_options WHERE option_name='sectl_settings'")" "00")"
t "alpha session survives" "$(eq "$(admin_ok "$T/a" "$B/alpha/wp-admin/")" 200)"
t "beta session survives" "$(eq "$(admin_ok "$T/b" "$B/beta/wp-admin/")" 200)"
t "unused beta link (old form) signs in on beta" "$(eq "$(signin "$T/b2" "$UB2" tempogrant_access)" 302)"
t "beta user cannot use alpha admin (isolation)" "$( [ "$(admin_ok "$T/b2" "$B/alpha/wp-admin/")" != 200 ] && echo 1 || echo 0)"
if [ "$MODE" = network ]; then
	t "network grant still Super Admin and signs in" "$(eq "$(signin "$T/n" "$UN" tempogrant_access)/$(admin_ok "$T/n" "$B/wp-admin/network/")" "302/200")"
	t "old plugin kept from booting (network-active)" "$(eq "$(W eval '$p=new ReflectionProperty("SecureTempLogin\\Plugin","instance"); $p->setAccessible(true); echo null===$p->getValue()?"off":"on";')" off)"
	t "network Plugins screen offers to deactivate the old plugin" "$(W eval 'wp_set_current_user(1); set_current_screen("plugins-network"); TempoGrant\TemporaryLogin\Migration::notices();' | grep -q 'Deactivate Secure Temporary Login' && echo 1 || echo 0)"
fi
W plugin deactivate secure-temporary-login --network >/dev/null 2>&1
W --url="$B/alpha/" plugin deactivate secure-temporary-login >/dev/null 2>&1
W --url="$B/beta/" plugin deactivate secure-temporary-login >/dev/null 2>&1
W plugin uninstall secure-temporary-login >/dev/null
t "sessions and users survive old plugin removal" "$(eq "$(admin_ok "$T/a" "$B/alpha/wp-admin/")/$(admin_ok "$T/b" "$B/beta/wp-admin/")/$(Q "SELECT COUNT(*) FROM ${P}usermeta WHERE meta_key='_tempogrant_grant_id'")" "200/200/$ROWS")"
n=$(grep -cE 'PHP (Fatal|Warning|Parse)|database error' "$WP_PATH/wp-content/debug.log" 2>/dev/null); t "no PHP errors in debug.log (${n:-0})" "$(eq "${n:-0}" 0)"
echo "MULTISITE UPGRADE RESULT ($MODE): $pass passed, $fail failed"
