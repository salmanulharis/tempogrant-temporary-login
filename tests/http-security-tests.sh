#!/usr/bin/env bash
# HTTP-level security regression tests for TempoGrant.
#
# Usage: WP_PATH=/path/to/wordpress BASE_URL=https://site.test ADMIN_USER=admin ADMIN_PASS=secret \
#        [ACCESS_LOG=/path/to/web-server/access.log] [DORMANT_PLUGIN=dummy/dummy.php] bash tests/http-security-tests.sh
# Requires: wp-cli, curl, php. Creates temporary grants and revokes/deletes them. Local/staging sites only.

set -u
: "${WP_PATH:?set WP_PATH}" "${BASE_URL:?set BASE_URL}" "${ADMIN_USER:?set ADMIN_USER}" "${ADMIN_PASS:?set ADMIN_PASS}"
B="${BASE_URL%/}"
T="$(mktemp -d)"
pass=0
fail=0

t() { if [ "$2" = "1" ]; then pass=$((pass + 1)); echo "  PASS  $1"; else fail=$((fail + 1)); echo "  FAIL  $1 ${3:-}"; fi; }
ok() { "$@" >/dev/null 2>&1 && echo 1 || echo 0; }
W() { (cd "$WP_PATH" && wp "$@" 2>/dev/null | grep -v -E "^(Deprecated|Failed loading|$)"); }
link() { W tempogrant create --porcelain "$@" | grep "tempogrant_login" | tr -d '\r'; }
# open URL [curl args]: does what the landing-page script does — POST the fragment token to the link's site.
open() { local u="$1"; shift; curl -sk "$@" --data-urlencode "tempogrant_access=${u##*#}" "${u%%\?*}"; }
gid() { W eval "\$r=TempoGrant\\TemporaryLogin\\Plugin::instance()->repo->query(['search'=>'$1','per_page'=>1]); echo \$r['items'][0]->id;"; }
status() { curl -sk -o /dev/null -w "%{http_code}" "$@"; }
login_cookie() { open "$2" -c "$1" -o /dev/null; }

echo "== Login flow"
URL=$(link --role=editor --name="SecFlow" --expires=1d)
TOK="${URL##*#}"
URL0="$URL"
curl -sk -D "$T/h0" -o "$T/b0" "${URL%%#*}"
t "link carries the token only in the fragment" "$(echo "${URL%%#*}" | grep -q -v "$TOK" && echo 1 || echo 0)"
t "landing page is token-free and loads its script" "$(grep -q "Opening your sign-in link" "$T/b0" && ! grep -q "$TOK" "$T/b0" && grep -q "assets/js/access.js" "$T/b0" && echo 1 || echo 0)"
open "$URL" -D "$T/h" -o "$T/b"
t "link shows confirmation page (200)" "$(grep -q 'Sign in with temporary access' "$T/b" && echo 1 || echo 0)"
t "security headers present" "$(grep -qi 'referrer-policy: no-referrer' "$T/h" && grep -qi 'x-frame-options: deny' "$T/h" && grep -qi 'no-store' "$T/h" && echo 1 || echo 0)"
N=$(grep -o 'name="_tempogrant_nonce" value="[^"]*"' "$T/b" | sed 's/.*value="//;s/"//')
t "bad nonce refused" "$(curl -sk --data-urlencode "tempogrant_access=$TOK" --data "_tempogrant_nonce=x" "$B/" | grep -q 'confirmation expired' && echo 1 || echo 0)"
curl -sk -c "$T/g" -D "$T/h2" -o /dev/null --data-urlencode "tempogrant_access=$TOK" --data "_tempogrant_nonce=$N" "$B/"
t "confirmed sign-in sets auth cookie" "$(grep -q wordpress_logged_in "$T/g" && echo 1 || echo 0)"

echo "== Restricted administrator cannot create persistent access"
URL=$(link --role=administrator --name="SecAdmin" --expires=1d --skip-confirmation)
login_cookie "$T/a" "$URL"
NON=$(curl -sk -b "$T/a" "$B/wp-admin/options-general.php" | grep -o 'name="_wpnonce" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -sk -b "$T/a" -o /dev/null --data-urlencode "siteurl=$(W option get siteurl)" --data-urlencode "home=$(W option get home)" --data-urlencode "blogname=$(W option get blogname)" --data-urlencode "blogdescription=$(W option get blogdescription)" --data-urlencode "date_format=$(W option get date_format)" --data-urlencode "time_format=$(W option get time_format)" --data-urlencode "timezone_string=$(W option get timezone_string)" --data "start_of_week=$(W option get start_of_week)&option_page=general&action=update&_wpnonce=$NON&users_can_register=1&default_role=administrator&new_admin_email=evil%40example.test" "$B/wp-admin/options.php"
t "cannot enable registration" "$( [ "$(W option get users_can_register)" = "0" ] && echo 1 || echo 0)"
t "cannot set default role to administrator" "$( [ "$(W option get default_role)" != "administrator" ] && echo 1 || echo 0)"
t "cannot change admin e-mail" "$( [ -z "$(W option get new_admin_email | grep evil)" ] && echo 1 || echo 0)"
t "raw options.php screen denied" "$( [ "$(status -b "$T/a" "$B/wp-admin/options.php")" = 403 ] && echo 1 || echo 0)"
t "raw options.php write (active_plugins) denied" "$( [ "$(status -b "$T/a" --data "action=update&page_options=active_plugins&_wpnonce=$NON" "$B/wp-admin/options.php")" = 403 ] && echo 1 || echo 0)"
t "plugin still active" "$(W eval "echo is_plugin_active(TEMPOGRANT_BASENAME) ? 1 : 0;")"
RN=$(curl -sk -b "$T/a" "$B/wp-admin/admin-ajax.php?action=rest-nonce")
curl -sk -b "$T/a" -H "X-WP-Nonce: $RN" -H "Content-Type: application/json" -o /dev/null -d '{"email":"evil@example.test"}' "$B/?rest_route=/wp/v2/settings"
C=$(status -b "$T/a" -H "X-WP-Nonce: $RN" -H "Content-Type: application/json" -d '{"email":"evil2@example.test"}' "$B/?rest_route=/wp/v2/settings"); t "REST settings reachable and cannot change admin e-mail" "$( [ "$C" = 200 ] && [ -z "$(W option get admin_email | grep evil)" ] && echo 1 || echo 0)" "($C)"
t "user-new.php denied" "$( [ "$(status -b "$T/a" "$B/wp-admin/user-new.php")" = 403 ] && echo 1 || echo 0)"
t "plugin-install.php denied (restricted)" "$( [ "$(status -b "$T/a" "$B/wp-admin/plugin-install.php")" = 403 ] && echo 1 || echo 0)"
# Only with an explicitly named, harmless, inactive test plugin (e.g. DORMANT_PLUGIN=tempogrant-dummy/tempogrant-dummy.php):
# if the guard ever failed, the test would activate it.
INACTIVE="${DORMANT_PLUGIN:-}"
if [ -n "$INACTIVE" ]; then
	C=$(curl -sk -b "$T/a" -o "$T/p" -w "%{http_code}" "$B/wp-admin/plugins.php?action=activate&plugin=$(printf %s "$INACTIVE" | sed 's#/#%2F#g')")
	t "restricted admin cannot activate a dormant plugin ($INACTIVE)" "$(grep -q -i 'not allowed to activate' "$T/p" && [ "$(W eval "echo is_plugin_active('$INACTIVE') ? 1 : 0;")" = 0 ] && echo 1 || echo 0)" "($C)"
fi
t "REST user creation denied" "$( [ "$(status -b "$T/a" -H "X-WP-Nonce: $RN" -H 'Content-Type: application/json' -d '{"username":"evil","email":"e@x.test","password":"x","roles":["administrator"]}' "$B/?rest_route=/wp/v2/users")" = 403 ] && echo 1 || echo 0)"
C=$(status -b "$T/a" -H "X-WP-Nonce: $RN" -H 'Content-Type: application/json' -d '{"name":"x"}' "$B/?rest_route=/wp/v2/users/me/application-passwords")
t "application password denied" "$( { [ "$C" = 403 ] || [ "$C" = 501 ]; } && echo 1 || echo 0)" "$C"
t "plugin's own REST API denied" "$( [ "$(status -b "$T/a" -H "X-WP-Nonce: $RN" -H 'Content-Type: application/json' -d '{"role":"administrator"}' "$B/?rest_route=/tempogrant/v1/grants")" = 403 ] && echo 1 || echo 0)"
t "AJAX add-user denied" "$( [ "$(curl -sk -b "$T/a" -d 'action=add-user&user_login=e2&email=e2@x.test' "$B/wp-admin/admin-ajax.php")" = "-1" ] && echo 1 || echo 0)"
t "blocked attempts are logged" "$(W eval "global \$wpdb; echo (int) \$wpdb->get_var(\"SELECT COUNT(*) FROM {\$wpdb->base_prefix}tempogrant_log WHERE event='blocked_change'\") > 0 ? 1 : 0;")"

echo "== Revocation, reuse, regeneration"
ID=$(gid SecFlow)
W tempogrant revoke "$ID" >/dev/null
t "revoked session rejected immediately" "$( [ "$(status -b "$T/g" "$B/wp-admin/")" = 302 ] && echo 1 || echo 0)"
t "revoked link refused" "$(curl -sk "$B/?tempogrant_access=$TOK" | grep -q 'Access revoked' && echo 1 || echo 0)"
W tempogrant reactivate "$ID" >/dev/null
NEW=$(W tempogrant regenerate "$ID" --porcelain | grep tempogrant_login | tr -d '\r')
t "old link dead after regeneration" "$(open "$URL0" | grep -q 'Link not valid' && echo 1 || echo 0)"
t "legacy ?tempogrant_access= form still validated" "$(curl -sk "$B/?tempogrant_access=$TOK" | grep -q 'Link not valid' && echo 1 || echo 0)"
t "new link works" "$(open "$NEW" | grep -q 'Sign in with temporary access' && echo 1 || echo 0)"

echo "== Other authentication paths"
UL=$(W eval "echo get_userdata(TempoGrant\\TemporaryLogin\\Plugin::instance()->repo->get($ID,true)->user_id)->user_login;")
W eval "wp_set_password('Known#Pass1', TempoGrant\\TemporaryLogin\\Plugin::instance()->repo->get($ID,true)->user_id);" >/dev/null
t "password login refused" "$(curl -sk -b 'wordpress_test_cookie=WP%20Cookie%20check' -d "log=$UL&pwd=Known%23Pass1&testcookie=1" "$B/wp-login.php" | grep -q 'temporary access link' && echo 1 || echo 0)"
t "password reset refused" "$(curl -sk -d "user_login=$UL" "$B/wp-login.php?action=lostpassword" | grep -q -i 'not allowed' && echo 1 || echo 0)"
t "XML-RPC refused" "$(curl -sk -d "<?xml version=\"1.0\"?><methodCall><methodName>wp.getProfile</methodName><params><param><value>1</value></param><param><value>$UL</value></param><param><value>Known#Pass1</value></param></params></methodCall>" "$B/xmlrpc.php" | grep -q 'faultCode' && echo 1 || echo 0)"

echo "== Concurrency (single-use link, 25 parallel requests)"
URL=$(link --role=subscriber --name="SecRace" --expires=1h --max-uses=1 --skip-confirmation)
for i in $(seq 1 25); do (open "$URL" -D "$T/r$i" -o /dev/null) & done
wait
WON=$(grep -l -i 'set-cookie: wordpress_logged_in' "$T"/r* | wc -l | tr -d ' ')
t "exactly one request signs in" "$( [ "$WON" = 1 ] && echo 1 || echo 0)" "($WON)"

echo "== Rate limiting does not lock out valid links"
URL=$(link --role=subscriber --name="SecRate" --expires=1h --skip-confirmation)
for i in $(seq 1 11); do curl -sk -o /dev/null "$B/?tempogrant_access=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA$((i % 10))"; done
t "bad links locked out (429)" "$( [ "$(status "$B/?tempogrant_access=BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB")" = 429 ] && echo 1 || echo 0)"
t "valid link still works during lockout" "$( [ "$(open "$URL" -o /dev/null -w "%{http_code}")" = 302 ] && echo 1 || echo 0)"
W eval "global \$wpdb; \$wpdb->query(\"DELETE FROM {\$wpdb->options} WHERE option_name LIKE '%tempogrant_rl_%'\");" >/dev/null

echo "== Login CSRF"
curl -sk -c "$T/adm" -b 'wordpress_test_cookie=WP%20Cookie%20check' -o /dev/null -d "log=$ADMIN_USER&pwd=$ADMIN_PASS&testcookie=1" "$B/wp-login.php"
URL=$(link --role=subscriber --name="SecCsrf" --expires=1h --skip-confirmation)
C=$(open "$URL" -b "$T/adm" -c "$T/adm2" -o /dev/null -w "%{http_code}")
t "signed-in admin gets confirmation, not a silent switch" "$( [ "$C" = 200 ] && echo 1 || echo 0)" "($C)"
t "admin still signed in afterwards" "$( [ "$(status -b "$T/adm" "$B/wp-admin/users.php")" = 200 ] && echo 1 || echo 0)"

echo "== Cross-site sign-in attempts (login CSRF for signed-out visitors)"
URL=$(link --role=subscriber --name="SecXsite" --expires=1h --skip-confirmation)
C=$(open "$URL" -H "Origin: https://attacker.example" -o /dev/null -w "%{http_code}")
t "POST from another origin refused" "$( [ "$C" = 403 ] && echo 1 || echo 0)" "($C)"
C=$(open "$URL" -H "Sec-Fetch-Site: cross-site" -o /dev/null -w "%{http_code}")
t "POST marked cross-site refused" "$( [ "$C" = 403 ] && echo 1 || echo 0)" "($C)"
C=$(open "$URL" -H "Origin: ${B%%/*}//${B#*//}" -H "Sec-Fetch-Site: same-origin" -o /dev/null -w "%{http_code}")
t "same-origin POST still signs in" "$( [ "$C" = 302 ] && echo 1 || echo 0)" "($C)"
URL=$(link --role=subscriber --name="SecXsite2" --expires=1h --skip-confirmation)
C=$(open "$URL" -H "Origin: null" -H "Sec-Fetch-Site: same-origin" -o /dev/null -w "%{http_code}")
t "same-origin POST with Origin: null (no-referrer page) signs in" "$( [ "$C" = 302 ] && echo 1 || echo 0)" "($C)"

echo "== Sessions must come from a link; no e-mail address on temporary accounts"
URL=$(link --role=editor --name="SecTag" --expires=1h --skip-confirmation)
login_cookie "$T/tag" "$URL"
TID=$(gid SecTag)
TU=$(W eval "echo TempoGrant\\TemporaryLogin\\Plugin::instance()->repo->get($TID,true)->user_id;")
t "link session accepted" "$( [ "$(status -b "$T/tag" "$B/wp-admin/")" = 200 ] && echo 1 || echo 0)"
W eval "global \$wpdb; \$wpdb->update(\$wpdb->users, array('user_email'=>'planted@example.test'), array('ID'=>$TU)); clean_user_cache($TU);" >/dev/null
status -b "$T/tag" "$B/wp-admin/" >/dev/null
t "planted e-mail address removed on the next request" "$(W eval "clean_user_cache($TU); echo '' === get_userdata($TU)->user_email ? 1 : 0;")"
# A session created any other way (e.g. a password set through a site where TempoGrant is not active).
CK=$(W eval "\$e=time()+3600; \$t=WP_Session_Tokens::get_instance($TU)->create(\$e); echo SECURE_AUTH_COOKIE, '=', rawurlencode(wp_generate_auth_cookie($TU,\$e,'secure_auth',\$t)), '; ', LOGGED_IN_COOKIE, '=', rawurlencode(wp_generate_auth_cookie($TU,\$e,'logged_in',\$t));")
C=$(curl -sk -H "Cookie: $CK" -o /dev/null -w "%{http_code}" "$B/wp-admin/")
t "session not started by a link is refused" "$( [ "$C" = 302 ] && echo 1 || echo 0)" "($C)"
t "refusal logged" "$(W eval "global \$wpdb; echo (int) \$wpdb->get_var(\"SELECT COUNT(*) FROM \".TempoGrant\\TemporaryLogin\\Logger::table().\" WHERE grant_id=$TID AND details LIKE '%not_from_link%'\") > 0 ? 1 : 0;")"

echo "== Flood ceiling for unknown links"
W eval "set_transient('tempogrant_rl_all', 500, 900);" >/dev/null
N0=$(W eval "global \$wpdb; echo \$wpdb->get_var(\"SELECT COUNT(*) FROM \".TempoGrant\\TemporaryLogin\\Logger::table());")
curl -sk -o /dev/null --data-urlencode "tempogrant_access=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA" "$B/"
N1=$(W eval "global \$wpdb; echo \$wpdb->get_var(\"SELECT COUNT(*) FROM \".TempoGrant\\TemporaryLogin\\Logger::table());")
t "no log rows written once the ceiling is reached" "$( [ "$N0" = "$N1" ] && echo 1 || echo 0)" "($N0 -> $N1)"
W eval "delete_transient('tempogrant_rl_all'); global \$wpdb; \$wpdb->query(\"DELETE FROM {\$wpdb->options} WHERE option_name LIKE '%tempogrant_rl_%'\");" >/dev/null

echo "== Expiry during a session"
URL=$(link --role=editor --name="SecExpire" --expires=1h --skip-confirmation)
login_cookie "$T/e" "$URL"
EID=$(gid SecExpire)
W eval "global \$wpdb; \$wpdb->update(TempoGrant\\TemporaryLogin\\Grant_Repository::table(), array('expires_at'=>time()-5), array('id'=>$EID)); TempoGrant\\TemporaryLogin\\Plugin::instance()->repo->flush($EID);" >/dev/null
t "expired session ends on next request" "$(curl -sk -b "$T/e" -o /dev/null -w '%{redirect_url}' "$B/wp-admin/" | grep -q 'tempogrant_notice=ended' && echo 1 || echo 0)"
t "expired account lost its role" "$(W eval "\$g=TempoGrant\\TemporaryLogin\\Plugin::instance()->repo->get($EID,true); echo get_userdata(\$g->user_id)->roles ? 0 : 1;")"

if [ -n "${ACCESS_LOG:-}" ]; then
	echo "== Web server log"
	t "a link opened normally never reaches the access log" "$(grep -q "${NEW##*#}" "$ACCESS_LOG" && echo 0 || echo 1)"
fi

echo "== Cleanup"
W eval "\$p=TempoGrant\\TemporaryLogin\\Plugin::instance(); foreach(\$p->repo->ids() as \$i){ \$g=\$p->repo->get(\$i,true); if(\$g && 0===strpos(\$g->label,'Sec')) \$p->service->delete(\$g,0); } echo 'test grants removed';"
echo
echo "HTTP SECURITY RESULT: $pass passed, $fail failed"
