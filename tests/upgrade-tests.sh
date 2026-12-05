#!/usr/bin/env bash
# Upgrade tests: Secure Temporary Login 1.0.x -> TempoGrant – Temporary Login.
#
# Usage: WP_PATH=/path/to/wordpress BASE_URL=https://site.test ADMIN_USER=admin ADMIN_PASS=secret #        LEGACY_ZIP=secure-temporary-login-1.0.1.zip ZIP=build/tempogrant-temporary-login-1.0.0.zip [OC=1] #        bash tests/upgrade-tests.sh
# Needs a FRESH single site with neither plugin installed (it installs, uninstalls and reinstalls both).
# OC=1 additionally expects an object-cache.php drop-in to be present (persistent cache run).
# Requires: wp-cli, curl. Local/staging sites only.
set -u
: "${WP_PATH:?set WP_PATH}" "${BASE_URL:?set BASE_URL}" "${ADMIN_USER:?set ADMIN_USER}" "${ADMIN_PASS:?set ADMIN_PASS}" "${LEGACY_ZIP:?set LEGACY_ZIP}" "${ZIP:?set ZIP}"
DIR="$WP_PATH"; B="${BASE_URL%/}"; LEGZIP="$LEGACY_ZIP"; NEWZIP="$ZIP"; LEG="$(basename "$LEGACY_ZIP" .zip | sed 's/.*-//')"
T="$(mktemp -d)"
pass=0; fail=0
t() { if [ "$2" = "1" ]; then pass=$((pass+1)); echo "  PASS  $1"; else fail=$((fail+1)); echo "  FAIL  $1 ${3:-}"; fi; }
W() { wp --path="$DIR" "$@" 2>&1 | grep -v -E "^(Deprecated|PHP Deprecated|Failed loading)|^$" | tr -d '\r'; }
Q() { printf '%s' '<?php global $wpdb; foreach ( (array) $wpdb->get_results( $args[0], ARRAY_N ) as $x ) { echo implode( "\t", $x ), "\n"; }' > "$T/q.php"; W eval-file "$T/q.php" "$1" --skip-plugins --skip-themes; }
EV() { local code="$1"; shift; printf '<?php %s' "$code" > "$T/ev.php"; W eval-file "$T/ev.php" "$@"; }
# signin JAR URL [FIELD] [TARGET]: what the landing-page script does, in one cookie jar: load the landing page
# (TempoGrant: browser-binding cookie + nonce; Secure Temporary Login before the upgrade: no nonce), then POST the token.
signin() {
	local n; n=$(curl -sk -b "$1" -c "$1" "${2%%#*}" | grep -o 'name="_tempogrant_open" value="[^"]*"' | sed 's/.*value="//;s/"//')
	curl -sk -b "$1" -c "$1" -o /dev/null -w "%{http_code}" --data-urlencode "${3:-tempogrant_access}=${2##*#}" ${n:+--data-urlencode "_tempogrant_open=$n"} "${4:-$B/}" | tr -d '\r'
}
admin_ok() { curl -sk -b "$1" -o "$T/page" -w "%{http_code}" "$B/wp-admin/$2"; }
eq() { [ "$1" = "$2" ] && echo 1 || echo 0; }
login() { curl -sk -c "$1" -b "wordpress_test_cookie=WP%20Cookie%20check" -o /dev/null --data-urlencode "log=$2" --data-urlencode "pwd=$3" -d "testcookie=1" "$B/wp-login.php"; }
nonce_on_plugins() { curl -sk -b "$1" "$B/wp-admin/plugins.php" | grep -o 'name="_wpnonce" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//'; }
approve() { curl -sk -b "$1" -o /dev/null -w "%{http_code} %{redirect_url}" -e "$B/wp-admin/plugins.php" --data "action=tempogrant_upgrade&_wpnonce=$2&_wp_http_referer=%2Fwp-admin%2Fplugins.php" "$B/wp-admin/admin-post.php" | tr -d '
'; }
set_record_running() { EV '$r = get_site_option("tempogrant_migration", array()); $r["status"] = "running"; update_site_option("tempogrant_migration", $r);'; }
snap() { Q "SELECT id,blog_id,user_id,network,token_hash,token_enc,status,role,access_mode,label,starts_at,expires_at,expiry_mode,expiry_duration,max_uses,use_count,allowed_ips,require_confirm,first_used_at,ended_at FROM ${P}$1_grants ORDER BY id" | md5sum | cut -c1-32; }
roles() { EV 'foreach (get_users(["meta_key"=>$args[0],"orderby"=>"ID"]) as $u) echo $u->ID, "=", implode("+", $u->roles), ";";' "$1"; }

if [ "${OC:-0}" = 1 ]; then [ -f "$DIR/wp-content/object-cache.php" ] || { echo "OC=1 but no object-cache.php drop-in"; exit 1; }; fi
P="$(W eval 'global $wpdb; echo $wpdb->base_prefix;' --skip-plugins --skip-themes)"
echo "== Secure Temporary Login $LEG with data"
W plugin install "$LEGZIP" --activate >/dev/null
W eval 'update_option("sectl_settings", array_merge(SecureTempLogin\Settings::defaults(), array("store_links"=>1,"delete_on_uninstall"=>1,"email_subject"=>"Custom subject {site_name}","notify_blocked"=>1,"log_retention_days"=>45)));' >/dev/null
mk() { W sectl create --porcelain --skip-confirmation "$@" | grep "sectl_login" ; }
URL_A=$(mk --role=editor --name="Alpha Editor" --expires=1d)
URL_B=$(mk --role=administrator --access=full --name="Bravo Admin" --expires=2d)
URL_C=$(mk --role=editor --name="Charlie Single" --expires=1d --max-uses=1)
URL_D=$(mk --role=author --name="Delta Scheduled" --expires=1d --starts="2030-01-01 10:00")
URL_E=$(mk --role=editor --name="Echo Expired" --expires=1d)
URL_F=$(mk --role=editor --name="Foxtrot Revoked" --expires=1d)
URL_G=$(mk --role=editor --name="Golf Countdown" --expires=3d --after-first-login)
URL_H=$(mk --role=editor --name="Hotel IP" --expires=1d --ip=203.0.113.5)
echo "$URL_A" > "$T/url_a"
gid() { EV '$r=SecureTempLogin\Plugin::instance()->repo->query(["search"=>$args[0],"per_page"=>1]); echo $r["items"][0]->id;' "$1"; }
ID_E=$(gid "Echo Expired"); ID_F=$(gid "Foxtrot Revoked"); ID_B=$(gid "Bravo Admin")
Q "UPDATE ${P}sectl_grants SET expires_at=UNIX_TIMESTAMP()-60 WHERE id=$ID_E" >/dev/null
W sectl cleanup >/dev/null
W sectl revoke "$ID_F" >/dev/null
t "legacy link format" "$(echo "$URL_A" | grep -q '/?sectl_login=1#' && echo 1 || echo 0)"
t "A signs in on $LEG" "$(eq "$(signin "$T/jar_a" "$URL_A" sectl_access)" 302)"
t "A session works on $LEG" "$(eq "$(admin_ok "$T/jar_a" "")" 200)"
signin "$T/jar_c" "$URL_C" sectl_access >/dev/null
t "E expired, F revoked on $LEG" "$(eq "$(Q "SELECT GROUP_CONCAT(status ORDER BY id) FROM ${P}sectl_grants WHERE id IN ($ID_E,$ID_F)")" "expired,revoked")"
BEFORE=$(snap sectl); [ "$BEFORE" = d41d8cd98f00b204e9800998ecf8427e ] && { echo "empty snapshot"; exit 1; }; LOGS=$(Q "SELECT COUNT(*) FROM ${P}sectl_log"); ROLES=$(roles _sectl_grant_id)
SETTINGS=$(W option get sectl_settings --format=json)
echo "   grants=$(Q "SELECT COUNT(*) FROM ${P}sectl_grants") log=$LOGS roles=$ROLES"

echo "== Install and activate TempoGrant while $LEG is still active"
W plugin install "$NEWZIP" >/dev/null
W plugin activate tempogrant-temporary-login
t "activation alone moves nothing (awaiting approval)" "$(eq "$(W tempogrant migration status | grep -o 'State: [a-z]*')/$(Q "SHOW TABLES LIKE '${P}sectl%'" | wc -l)/$(Q "SHOW TABLES LIKE '${P}tempogrant%'" | wc -l)/$(snap sectl)" "State: awaiting/2/0/$BEFORE")"
t "old plugin boots normally before approval (no interference)" "$(eq "$(W eval '$p=new ReflectionProperty("SecureTempLogin\Plugin","instance"); $p->setAccessible(true); echo null===$p->getValue()?"off":"on", "/", TempoGrant\TemporaryLogin\Migration::state();')" "on/awaiting")"
t "old plugin keeps enforcing meanwhile (session ok, users.php denied)" "$(eq "$(admin_ok "$T/jar_a" "")/$(admin_ok "$T/jar_a" users.php)" "200/403")"
login "$T/adm" "$ADMIN_USER" "$ADMIN_PASS"
PL=$(curl -sk -b "$T/adm" "$B/wp-admin/plugins.php")
t "Plugins screen shows the upgrade notice with an Upgrade now button" "$(echo "$PL" | grep -q 'Upgrade now' && echo "$PL" | grep -q 'is-dismissible' && echo 1 || echo 0)"
t "no upgrade notice outside the Plugins screen" "$(eq "$(curl -sk -b "$T/adm" "$B/wp-admin/index.php" | grep -c 'Upgrade now')" 0)"
NONCE=$(nonce_on_plugins "$T/adm")
c=$(approve "$T/adm" "bad$NONCE"); t "approval refused without a valid nonce (HTTP ${c%% *})" "$(eq "$(Q "SHOW TABLES LIKE '${P}tempogrant%'" | wc -l)" 0)"
c=$(approve "$T/jar_a" "$NONCE"); t "approval refused for a temporary user (HTTP ${c%% *})" "$( [ "${c%% *}" = 403 ] && [ "$(Q "SHOW TABLES LIKE '${P}tempogrant%'" | wc -l)" = 0 ] && echo 1 || echo 0)"
c=$(approve "$T/adm" "$NONCE"); t "administrator approves with Upgrade now" "$(echo "$c" | grep -q '^302 .*plugins.php?tempogrant_upgrade=ready' && echo 1 || echo 0)" "$c"
t "Plugins screen confirms the upgrade" "$(curl -sk -b "$T/adm" "$B/wp-admin/plugins.php?tempogrant_upgrade=ready" | grep -q 'Upgrade complete' && echo 1 || echo 0)"
t "legacy tables gone" "$(eq "$(Q "SHOW TABLES LIKE '${P}sectl%'" | wc -l)" 0)"
t "grant rows identical after rename" "$(eq "$(snap tempogrant)" "$BEFORE")"
t "log rows kept" "$(eq "$(Q "SELECT COUNT(*) FROM ${P}tempogrant_log")" "$LOGS")"
t "user marker moved" "$(eq "$(Q "SELECT COUNT(*) FROM ${P}usermeta WHERE meta_key='_sectl_grant_id'")/$(Q "SELECT COUNT(*) FROM ${P}usermeta WHERE meta_key='_tempogrant_grant_id'")" "0/8")"
t "roles unchanged (nothing restored or removed)" "$(eq "$(roles _tempogrant_grant_id)" "$ROLES")"
t "settings moved unchanged" "$(eq "$(W option get tempogrant_settings --format=json)" "$SETTINGS")"
t "old settings option removed" "$(eq "$(Q "SELECT COUNT(*) FROM ${P}options WHERE option_name='sectl_settings'")" 0)"
t "db version options switched" "$(eq "$(Q "SELECT GROUP_CONCAT(option_name ORDER BY option_name) FROM ${P}options WHERE option_name IN ('sectl_db_version','tempogrant_db_version')")" "tempogrant_db_version")"
t "migration record complete" "$(eq "$(W eval 'echo get_site_option("tempogrant_migration")["status"];')" complete)"
t "old cron event removed, new one scheduled" "$(eq "$(W cron event list --fields=hook --format=csv | grep -cE '^(sectl|tempogrant)_maintenance$' )/$(W cron event list --fields=hook --format=csv | grep -c '^tempogrant_maintenance$')" "1/1")"
t "old plugin does not boot while both are active" "$(eq "$(W eval '$p=new ReflectionProperty("SecureTempLogin\\Plugin","instance"); $p->setAccessible(true); echo null===$p->getValue()?"off":"on", "/", TempoGrant\TemporaryLogin\Migration::state();')" "off/ready")"
t "existing session survives the upgrade" "$(eq "$(admin_ok "$T/jar_a" "")" 200)"
t "restricted session still restricted (users.php)" "$(eq "$(admin_ok "$T/jar_a" users.php)" 403)"
LAND=$(curl -sk "$B/?sectl_login=1")
t "old link opens the new sign-in page" "$(echo "$LAND" | grep -q 'name="tempogrant_access"' && echo 1 || echo 0)"
t "old link (unused, full admin) signs in" "$(eq "$(signin "$T/jar_b" "$URL_B" tempogrant_access)" 302)"
t "B is a working administrator" "$(eq "$(admin_ok "$T/jar_b" plugins.php)" 200)"
t "form posted with the old field name still works" "$(eq "$(signin "$T/jar_g" "$URL_G" sectl_access)" 302)"
c=$(signin "$T/jar_x" "$URL_C" tempogrant_access); t "used single-use link refused (HTTP $c)" "$( [ "$c" != 302 ] && echo 1 || echo 0)"
for L in D E F H; do
	V="URL_$L"; c=$(signin "$T/jar_$L" "${!V}" tempogrant_access)
	t "$L refused after upgrade (HTTP $c)" "$( [ "$c" != 302 ] && echo 1 || echo 0)"
done
t "E/F still expired/revoked, users without role" "$(eq "$(Q "SELECT GROUP_CONCAT(status ORDER BY id) FROM ${P}tempogrant_grants WHERE id IN ($ID_E,$ID_F)")/$(EV 'foreach([$args[0],$args[1]] as $i){$g=TempoGrant\TemporaryLogin\Plugin::instance()->repo->get($i,true); echo count(get_userdata($g->user_id)->roles);}' "$ID_E" "$ID_F")" "expired,revoked/00")"
t "stored (encrypted) link still decrypts" "$(eq "$(W eval '$g=TempoGrant\TemporaryLogin\Plugin::instance()->repo->query(["search"=>"Golf","per_page"=>1])["items"][0]; echo TempoGrant\TemporaryLogin\Token::decrypt($g->token_enc);')" "${URL_G##*#}")"
t "new links use the new parameter" "$(W tempogrant create --porcelain --name=New --expires=1h | grep -c '/?tempogrant_login=1#')"
t "admin notice offers to deactivate the old plugin" "$(W eval 'wp_set_current_user(1); set_current_screen("plugins"); TempoGrant\TemporaryLogin\Migration::notices();' | grep -q 'Deactivate Secure Temporary Login' && echo 1 || echo 0)"
t "deprecated sectl_ filter still applied" "$(W eval 'add_filter("sectl_login_url", function($u){return $u."&x=1";}); echo TempoGrant\TemporaryLogin\Token::login_url("abc");' | grep -c '&x=1')"
t "old admin page slug redirects" "$(curl -sk -b "$T/jar_b" -o /dev/null -w '%{redirect_url}' "$B/wp-admin/users.php?page=secure-temporary-login&tab=activity" | grep -c 'page=tempogrant-temporary-login&tab=activity')"
t "wp sectl alias still works" "$(W sectl list --format=ids | wc -w | tr -d ' ' | grep -c '^[1-9]')"

echo "== Deactivate and delete the old plugin (it was set to delete its data on uninstall)"
R1=$(roles _tempogrant_grant_id)
W plugin deactivate secure-temporary-login >/dev/null
t "old deactivation left accounts alone" "$(eq "$(roles _tempogrant_grant_id)" "$R1")"
t "session survives old deactivation" "$(eq "$(admin_ok "$T/jar_a" "")" 200)"
W plugin uninstall secure-temporary-login >/dev/null
t "users and data survive old uninstall" "$(eq "$(Q "SELECT COUNT(*) FROM ${P}usermeta WHERE meta_key='_tempogrant_grant_id'")/$(Q "SELECT COUNT(*) FROM ${P}tempogrant_grants")" "9/9")"
t "session survives old uninstall" "$(eq "$(admin_ok "$T/jar_a" "")" 200)"
t "old uninstall dropped only its own empty tables" "$(eq "$(Q "SHOW TABLES LIKE '${P}sectl%'" | wc -l)" 0)"
AFTER=$(snap tempogrant)
W tempogrant migration run >/dev/null
t "repeated run changes nothing" "$(eq "$(snap tempogrant)" "$AFTER")"

echo "== Rollback and repeat"
W plugin install "$LEGZIP" >/dev/null
W tempogrant migration rollback --yes | tail -1
t "rollback restored the old names" "$(eq "$(Q "SHOW TABLES LIKE '${P}sectl%'" | wc -l)/$(Q "SHOW TABLES LIKE '${P}tempogrant%'" | wc -l)/$(Q "SELECT COUNT(*) FROM ${P}usermeta WHERE meta_key='_sectl_grant_id'")" "2/0/9")"
t "rollback deactivated TempoGrant" "$(eq "$(W plugin list --status=active --field=name | grep -c tempogrant)" 0)"
W plugin activate secure-temporary-login >/dev/null
t "session works under the old plugin again" "$(eq "$(admin_ok "$T/jar_a" "")" 200)"
W sectl revoke "$ID_B" >/dev/null
t "B revoked under the old plugin" "$(eq "$(admin_ok "$T/jar_b" "")" 302)"
W plugin activate tempogrant-temporary-login >/dev/null
t "activating again waits for approval" "$(eq "$(W tempogrant migration status | grep -o 'State: [a-z]*')/$(Q "SHOW TABLES LIKE '${P}sectl%'" | wc -l)" "State: awaiting/2")"
W tempogrant migration run >/dev/null
t "approving again (WP-CLI) repeats the upgrade" "$(eq "$(W tempogrant migration status | grep -o 'State: [a-z]*')/$(Q "SHOW TABLES LIKE '${P}sectl%'" | wc -l)" "State: ready/0")"
t "B stays revoked (revoked access never restored)" "$(eq "$(Q "SELECT status FROM ${P}tempogrant_grants WHERE id=$ID_B")/$(EV '$g=TempoGrant\TemporaryLogin\Plugin::instance()->repo->get($args[0],true); echo count(get_userdata($g->user_id)->roles);' "$ID_B")" "revoked/0")"
t "A session still works after second upgrade" "$(eq "$(admin_ok "$T/jar_a" "")" 200)"

echo "== Interrupted upgrade (approved, tables moved, rest not yet)"
W tempogrant migration rollback --yes >/dev/null
Q "RENAME TABLE ${P}sectl_grants TO ${P}tempogrant_grants, ${P}sectl_log TO ${P}tempogrant_log" >/dev/null
set_record_running >/dev/null
W plugin activate tempogrant-temporary-login >/dev/null
t "resumed upgrade completed" "$(eq "$(Q "SELECT COUNT(*) FROM ${P}usermeta WHERE meta_key='_sectl_grant_id'")/$(Q "SELECT COUNT(*) FROM ${P}options WHERE option_name IN ('sectl_settings','sectl_db_version')")/$(W eval 'echo get_site_option("tempogrant_migration")["status"];')" "0/0/complete")"

echo "== Concurrent requests resuming an approved upgrade"
W tempogrant migration rollback --yes >/dev/null
set_record_running >/dev/null
W option update active_plugins '["secure-temporary-login/secure-temporary-login.php","tempogrant-temporary-login/tempogrant-temporary-login.php"]' --format=json >/dev/null
for i in 1 2 3 4; do ( curl -sk -b "$T/jar_a" -o /dev/null -w "%{http_code}\n" "$B/wp-admin/" > "$T/par$i" ) & done; wait
# A request that waits on another request's upgrade treats temporary users as signed out (302) for that request only.
t "parallel requests all served (200 or fail-closed 302, never 5xx)" "$(eq "$(cat "$T"/par* | tr -d '\r' | grep -cvE '^(200|302)$')" 0)" "$(cat "$T"/par* | tr -d '\r' | tr '\n' ' ')"
t "session intact after the parallel upgrade" "$(eq "$(admin_ok "$T/jar_a" "")" 200)"
t "state consistent after parallel upgrade" "$(eq "$(Q "SHOW TABLES LIKE '${P}sectl%'" | wc -l)/$(Q "SELECT COUNT(*) FROM ${P}usermeta WHERE meta_key='_sectl_grant_id'")/$(W eval 'echo get_site_option("tempogrant_migration")["status"];')" "0/0/complete")"
n=$(grep -cE 'PHP (Fatal|Warning|Parse)|database error' "$DIR/wp-content/debug.log" 2>/dev/null); t "no PHP errors in debug.log ($n)" "$(eq "${n:-0}" 0)"
echo "UPGRADE RESULT ($LEG): $pass passed, $fail failed"
