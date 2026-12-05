#!/usr/bin/env bash
# Multisite isolation and Super Admin tests for TempoGrant.
#
# Expects a subdirectory network at BASE_URL with sites "alpha" and "beta", the plugin network-activated,
# and site administrators alphaadmin / betaadmin (on alpha / beta) and mainadmin (main site, not a Super Admin).
# Usage: WP_PATH=... BASE_URL=https://host/network ALPHA_PASS=... BETA_PASS=... MAIN_PASS=... bash tests/multisite-tests.sh

set -u
: "${WP_PATH:?}" "${BASE_URL:?}" "${ALPHA_PASS:?}" "${BETA_PASS:?}" "${MAIN_PASS:?}"
M="${BASE_URL%/}"
T="$(mktemp -d)"
pass=0
fail=0
t() { if [ "$2" = "1" ]; then pass=$((pass + 1)); echo "  PASS  $1"; else fail=$((fail + 1)); echo "  FAIL  $1 ${3:-}"; fi; }
W() { (cd "$WP_PATH" && wp --url="$M/" "$@" 2>/dev/null | grep -v -E "^(Deprecated|Failed loading|$)"); }
# open URL [curl args]: what the landing-page script does: load the landing page (browser-binding cookie + nonce),
# then POST the fragment token with that nonce, in one cookie jar ($JAR; default: a fresh one = a new browser).
open() {
	local u="$1" j n; shift
	j="${JAR:-$(mktemp)}"
	n=$(curl -sk -b "$j" -c "$j" "${u%%#*}" | grep -o 'name="_tempogrant_open" value="[^"]*"' | sed 's/.*value="//;s/"//')
	curl -sk -b "$j" -c "$j" "$@" --data-urlencode "tempogrant_access=${u##*#}" --data-urlencode "_tempogrant_open=$n" "${u%%\?*}"
}
login() { curl -sk -c "$T/$1" -b "wordpress_test_cookie=WP%20Cookie%20check" -o /dev/null -d "log=$2&pwd=$3&testcookie=1" "$4/wp-login.php"; curl -sk -b "$T/$1" "$4/wp-admin/admin-ajax.php?action=rest-nonce"; }
rest() { local jar=$1 nonce=$2; shift 2; curl -sk -b "$T/$jar" -H "X-WP-Nonce: $nonce" -H "Content-Type: application/json" -o "$T/out" -w "%{http_code}" "$@"; }
json() { php -r '$d=json_decode(file_get_contents($argv[1]),true); $v=$d; foreach(explode(".",$argv[2]) as $k){ $v=$v[$k]??""; } echo $v;' "$T/out" "$1" 2>/dev/null | tail -1; }
st() { curl -sk -o "$T/page" -w "%{http_code}" "$@"; }

NA=$(login alpha alphaadmin "$ALPHA_PASS" "$M/alpha")
NB=$(login beta betaadmin "$BETA_PASS" "$M/beta")
NM=$(login main mainadmin "$MAIN_PASS" "$M")

echo "== Site isolation"
C=$(rest alpha "$NA" -d '{"role":"editor","label":"Alpha guest","expiry_preset":"1d"}' "$M/alpha/?rest_route=/tempogrant/v1/grants"); IDA=$(json grant.id); URLA=$(json login_url)
t "alpha admin creates a grant" "$( [ "$C" = 201 ] && echo 1 || echo 0)" "$C"
C=$(rest beta "$NB" -d '{"role":"author","label":"Beta guest","expiry_preset":"1d"}' "$M/beta/?rest_route=/tempogrant/v1/grants"); IDB=$(json grant.id)
t "beta admin creates a grant" "$( [ "$C" = 201 ] && echo 1 || echo 0)" "$C"
t "alpha admin cannot read beta's grant (404)" "$( [ "$(rest alpha "$NA" "$M/alpha/?rest_route=/tempogrant/v1/grants/$IDB")" = 404 ] && echo 1 || echo 0)"
t "alpha admin cannot regenerate beta's grant (404)" "$( [ "$(rest alpha "$NA" -X POST "$M/alpha/?rest_route=/tempogrant/v1/grants/$IDB/regenerate")" = 404 ] && echo 1 || echo 0)"
t "alpha admin cannot delete beta's grant (404)" "$( [ "$(rest alpha "$NA" -X DELETE "$M/alpha/?rest_route=/tempogrant/v1/grants/$IDB")" = 404 ] && echo 1 || echo 0)"
C=$(rest alpha "$NA" -d '{"network":true}' "$M/alpha/?rest_route=/tempogrant/v1/grants")
t "site admin cannot create Super Admin access" "$( [ "$C" = 403 ] && echo 1 || echo 0)" "$C"
TOK="${URLA##*#}"
t "alpha link refused on beta" "$(curl -sk --data-urlencode "tempogrant_access=$TOK" "$M/beta/" | grep -q 'Link not valid' && echo 1 || echo 0)"
t "alpha link refused on main site" "$(curl -sk --data-urlencode "tempogrant_access=$TOK" "$M/" | grep -q 'Link not valid' && echo 1 || echo 0)"
open "$URLA" -c "$T/g" -o "$T/b"
N=$(grep -o 'name="_tempogrant_nonce" value="[^"]*"' "$T/b" | sed 's/.*value="//;s/"//')
curl -sk -c "$T/g" -b "$T/g" -o /dev/null --data-urlencode "tempogrant_access=$TOK" --data "_tempogrant_nonce=$N" "$M/alpha/"
t "alpha guest works on alpha" "$( [ "$(st -b "$T/g" "$M/alpha/wp-admin/edit.php")" = 200 ] && echo 1 || echo 0)"
C=$(st -b "$T/g" "$M/beta/wp-admin/edit.php")
t "alpha guest has no access on beta" "$( { [ "$C" != 200 ] || grep -q 'not allowed' "$T/page"; } && echo 1 || echo 0)" "$C"
st -b "$T/alpha" "$M/alpha/wp-admin/users.php?page=tempogrant-temporary-login" >/dev/null
t "alpha list shows only alpha" "$(grep -q 'Alpha guest' "$T/page" && ! grep -q 'Beta guest' "$T/page" && echo 1 || echo 0)"

echo "== Temporary Super Admin"
SURL=$(W tempogrant create --super-admin --name="Network Support" --expires=2h --skip-confirmation --porcelain | grep tempogrant_login | tr -d '\r')
SID=$(W eval '$r=TempoGrant\TemporaryLogin\Plugin::instance()->repo->query(["blog_id"=>null,"search"=>"Network Support"]); echo $r["items"][0]->id;')
open "$SURL" -c "$T/sa" -o /dev/null
t "super admin reaches Network Admin" "$( [ "$(st -b "$T/sa" "$M/wp-admin/network/")" = 200 ] && echo 1 || echo 0)"
for p in "users.php?page=tempogrant-temporary-login" "user-new.php" "site-users.php?id=1" "site-new.php"; do
	C=$(st -b "$T/sa" "$M/wp-admin/network/$p")
	t "network/$p denied" "$( { [ "$C" = 403 ] || grep -q -i 'not allowed\|cannot access' "$T/page"; } && echo 1 || echo 0)" "$C"
done
NNON=$(curl -sk -b "$T/sa" "$M/wp-admin/network/settings.php" | grep -o 'name="_wpnonce" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -sk -b "$T/sa" -o /dev/null --data "_wpnonce=$NNON&registration=all&add_new_users=1" "$M/wp-admin/network/settings.php?action=update"
t "cannot open network registration" "$( [ "$(W site option get registration)" != "all" ] && [ "$(W site option get add_new_users)" != "1" ] && echo 1 || echo 0)"
curl -sk -b "$T/sa" -o "$T/page" "$M/wp-admin/network/plugins.php"
t "no network-deactivate link for this plugin" "$(grep -q 'action=deactivate&amp;plugin='"$(W eval 'echo rawurlencode(TEMPOGRANT_BASENAME);')" "$T/page" && echo 0 || echo 1)"
BNON=$(grep -o 'name="_wpnonce" value="[^"]*"' "$T/page" | head -1 | sed 's/.*value="//;s/"//')
curl -sk -b "$T/sa" -o /dev/null --data "_wpnonce=$BNON&action=deactivate-selected&checked[]=$(W eval 'echo rawurlencode(TEMPOGRANT_BASENAME);')" "$M/wp-admin/network/plugins.php"
t "network bulk-deactivate of this plugin refused" "$(W eval "echo is_plugin_active_for_network(TEMPOGRANT_BASENAME) ? 1 : 0;")"
C=$(rest alpha "$NA" -X POST "$M/alpha/?rest_route=/tempogrant/v1/grants/$SID/regenerate")
t "site admin cannot regenerate the Super Admin link (404)" "$( [ "$C" = 404 ] && echo 1 || echo 0)" "$C"
st -b "$T/main" "$M/wp-admin/users.php?page=tempogrant-temporary-login&tab=activity" >/dev/null
t "main-site admin's log does not show network activity" "$(grep -q 'Network Support' "$T/page" && echo 0 || echo 1)"
W tempogrant revoke "$SID" >/dev/null
t "revoking removes Super Admin status" "$(W eval "echo is_super_admin(TempoGrant\\TemporaryLogin\\Plugin::instance()->repo->get($SID,true)->user_id)?0:1;")"
t "revoked super admin session is dead" "$( [ "$(st -b "$T/sa" "$M/wp-admin/network/")" = 302 ] && echo 1 || echo 0)"

echo "== Network deactivation / reactivation"
W tempogrant create --super-admin --name="SA live" --expires=1h >/dev/null
STATE='global $wpdb; $o=""; foreach($wpdb->get_results("SELECT * FROM {$wpdb->base_prefix}tempogrant_grants ORDER BY id") as $r){ $u=new WP_User($r->user_id); $u->for_site($r->blog_id); $o.=$r->label.":".$r->status.":".(count($u->roles)?1:0).(is_super_admin($r->user_id)?"S":"")."|"; } echo $o;'
W plugin deactivate tempogrant-temporary-login --network >/dev/null
t "network deactivation disables every account" "$(W eval "$STATE" | grep -q ':1' && echo 0 || echo 1)" "$(W eval "$STATE")"
W plugin activate tempogrant-temporary-login --network >/dev/null
S=$(W eval "$STATE")
t "reactivation restores only valid access" "$(echo "$S" | grep -q 'Alpha guest:active:1' && echo "$S" | grep -q 'SA live:active:1S' && echo "$S" | grep -q 'Network Support:revoked:0|' && echo 1 || echo 0)" "$S"

echo
echo "MULTISITE RESULT: $pass passed, $fail failed"
