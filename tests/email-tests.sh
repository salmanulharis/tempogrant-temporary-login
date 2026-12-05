#!/usr/bin/env bash
# End-to-end e-mail tests for TempoGrant using a local SMTP mail catcher.
#
# The test site must route wp_mail() to a catcher that writes one .eml file per message into
# MAIL_DIR (see tests/mailcatcher.js and tests/README in the repository root README).
# Usage: WP_PATH=/path/to/wordpress BASE_URL=https://site.test MAIL_DIR=/path/to/mail bash tests/email-tests.sh

set -u
: "${WP_PATH:?set WP_PATH}" "${BASE_URL:?set BASE_URL}" "${MAIL_DIR:?set MAIL_DIR}"
pass=0
fail=0
t() { if [ "$2" = "1" ]; then pass=$((pass + 1)); echo "  PASS  $1"; else fail=$((fail + 1)); echo "  FAIL  $1 ${3:-}"; fi; }
W() { (cd "$WP_PATH" && wp "$@" 2>/dev/null | grep -v -E "^(Deprecated|Failed loading|$)"); }
# open URL [curl args]: what the landing-page script does: load the landing page (browser-binding cookie + nonce),
# then POST the fragment token with that nonce, in one cookie jar ($JAR; default: a fresh one = a new browser).
open() {
	local u="$1" j n; shift
	j="${JAR:-$(mktemp)}"
	n=$(curl -sk -b "$j" -c "$j" "${u%%#*}" | grep -o 'name="_tempogrant_open" value="[^"]*"' | sed 's/.*value="//;s/"//')
	curl -sk -b "$j" -c "$j" "$@" --data-urlencode "tempogrant_access=${u##*#}" --data-urlencode "_tempogrant_open=$n" "${u%%\?*}"
}
cnt() { find "$MAIL_DIR" -name '*.eml' | wc -l | tr -d ' '; }
last() { find "$MAIL_DIR" -name '*.eml' | sort | tail -1; }
body() { sed -e ':a' -e '/=\r\?$/{N;s/=\r\?\n//;ba' -e '}' "$1" | sed 's/=3D/=/g'; } # Undo quoted-printable soft breaks.
site=$(W option get blogname)

echo "== Link e-mail at creation"
N0=$(cnt)
URL=$(W tempogrant create --role=editor --name="Mail Guest" --email=guest@example.test --expires=2d --send-email --porcelain | grep tempogrant_login | tr -d '\r')
F=$(last)
t "one e-mail delivered" "$( [ $(($(cnt) - N0)) = 1 ] && echo 1 || echo 0)"
t "addressed to the guest" "$(grep -q 'X-Envelope-To: <guest@example.test>' "$F" && echo 1 || echo 0)"
t "subject from template with site name" "$(grep -q "^Subject: Your temporary access to $site" "$F" && echo 1 || echo 0)"
t "body has name, role and a real expiry date" "$(body "$F" | grep -q 'Hello Mail Guest' && body "$F" | grep -q 'temporary Editor access' && body "$F" | grep -q -E 'Access expires: .*[0-9]{4} at ' && echo 1 || echo 0)"
MLINK=$(body "$F" | grep -o -E 'https?://[^ ]*tempogrant_login=1#[A-Za-z0-9_-]*' | head -1)
t "e-mailed link equals the created link" "$( [ "$MLINK" = "$URL" ] && echo 1 || echo 0)"
t "e-mailed link works" "$(open "$MLINK" | grep -q 'Sign in with temporary access' && echo 1 || echo 0)"

echo "== Resend with the one-time token (links shown once)"
GID=$(W eval '$r=TempoGrant\TemporaryLogin\Plugin::instance()->repo->query(["search"=>"Mail Guest"]); echo $r["items"][0]->id;')
SEND='$u=get_users(["role"=>"administrator","number"=>1,"fields"=>"ID"])[0]; wp_set_current_user($u); $g=TempoGrant\TemporaryLogin\Plugin::instance()->repo->get('$GID',true); $r=TempoGrant\TemporaryLogin\Plugin::instance()->service->email_link($g,"TOKEN",$u); echo is_wp_error($r)?$r->get_error_code():"ok";'
N0=$(cnt)
t "resend delivered" "$( [ "$(W eval "${SEND/TOKEN/${URL##*#}}")" = ok ] && [ $(($(cnt) - N0)) = 1 ] && echo 1 || echo 0)"
t "a wrong token cannot be e-mailed" "$( [ "$(W eval "${SEND/TOKEN/AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA}")" = tempogrant_link_unavailable ] && echo 1 || echo 0)"

echo "== Notifications are off by default"
W eval 'delete_option("tempogrant_settings");' >/dev/null
N0=$(cnt)
open "$(W tempogrant create --role=subscriber --name="Quiet" --expires=1h --skip-confirmation --porcelain | grep tempogrant_login | tr -d '\r')"
t "first sign-in sends nothing" "$( [ $(($(cnt) - N0)) = 0 ] && echo 1 || echo 0)"

echo "== Enabled notifications"
W eval 'update_option("tempogrant_settings", ["notify_first_login"=>1,"notify_blocked"=>1,"notify_creator"=>1,"notify_extra"=>"ops@example.test"]);' >/dev/null
N0=$(cnt)
NURL=$(W tempogrant create --role=subscriber --name="Watched" --expires=1h --max-uses=1 --skip-confirmation --porcelain | grep tempogrant_login | tr -d '\r')
open "$NURL" -o /dev/null
F=$(last)
t "first sign-in alert delivered once" "$( [ $(($(cnt) - N0)) = 1 ] && echo 1 || echo 0)"
t "alert sent to the configured address" "$(grep -q 'ops@example.test' "$F" && echo 1 || echo 0)"
t "alert names the person" "$(grep -q 'Watched signed in with temporary access' "$F" && echo 1 || echo 0)"
t "alert contains no login link" "$(grep -q -E "tempogrant_(access|login)" "$F" && echo 0 || echo 1)"
N0=$(cnt)
open "$NURL" -o /dev/null
open "$NURL" -o /dev/null
t "blocked-attempt alert delivered once per window" "$( [ $(($(cnt) - N0)) = 1 ] && echo 1 || echo 0)"
t "blocked alert states the reason" "$(grep -q 'Usage limit reached' "$(last)" && echo 1 || echo 0)"

echo "== Custom template"
W eval 'update_option("tempogrant_settings", ["email_subject"=>"Access for {name} at {site_name}","email_body"=>"Role {role}, until {expires}."]);' >/dev/null
CURL=$(W tempogrant create --role=author --name="Tpl Guest" --email=tpl@example.test --expires=1d --send-email --porcelain | grep tempogrant_login | tr -d '\r')
F=$(last)
t "custom subject rendered" "$(grep -q "^Subject: Access for Tpl Guest at $site" "$F" && echo 1 || echo 0)"
t "placeholders rendered" "$(body "$F" | grep -q -E 'Role Author, until .*[0-9]{4} at ' && echo 1 || echo 0)"
t "link appended when the template omits it" "$(body "$F" | grep -q -F "${CURL##*#}" && echo 1 || echo 0)"

W eval 'delete_option("tempogrant_settings"); $p=TempoGrant\TemporaryLogin\Plugin::instance(); foreach($p->repo->ids() as $i){ $g=$p->repo->get($i,true); if($g) $p->service->delete($g,0); }' >/dev/null
echo
echo "EMAIL RESULT: $pass passed, $fail failed"
