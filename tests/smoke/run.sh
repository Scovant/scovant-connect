#!/usr/bin/env bash
# Smoke test on a real WordPress: activate the plugin, read the findings from
# the real host, and load the admin page as an administrator and as a
# subscriber. Usage: tests/smoke/run.sh [--with-store]
#   --with-store  also installs WooCommerce and the MCP Adapter from WordPress.org,
#                 and drives the discovery switch through the real form
# SMOKE_HOLD=<file>: with --with-store, leave both files switched on and
# wait until <file> exists before tearing down (for an outside probe).
set -euo pipefail
cd "$(dirname "$0")"
export SMOKE_DB_PASSWORD="$(head -c 18 /dev/urandom | base64 | tr -dc 'A-Za-z0-9')"
export SMOKE_PORT="${SMOKE_PORT:-8089}"
BASE="http://127.0.0.1:${SMOKE_PORT}"
STORE="${1:-}"
ADMIN_PASS="$(head -c 18 /dev/urandom | base64 | tr -dc 'A-Za-z0-9')"
SUB_PASS="$(head -c 18 /dev/urandom | base64 | tr -dc 'A-Za-z0-9')"
JAR="$(mktemp -d)"
cleanup() { docker compose down -v --remove-orphans >/dev/null 2>&1 || true; rm -rf "$JAR"; }
trap cleanup EXIT
wp() { docker compose --progress quiet run --rm -T cli wp "$@"; }
fail() { echo "SMOKE FAIL: $*" >&2; exit 1; }

docker compose --progress quiet up -d --wait wp >/dev/null
for _ in $(seq 1 40); do
  docker compose exec -T wp test -f /var/www/html/wp-config.php && break
  docker compose exec -T wp true; timeout 2 tail -f /dev/null || true
done
wp core install --url="$BASE" --title="Smoke" --admin_user=admin --admin_password="$ADMIN_PASS" --admin_email=admin@example.com --skip-email >/dev/null
wp rewrite structure '/%postname%/' >/dev/null
# The Apache image has no .htaccess until WordPress writes one from wp-admin;
# without it the web server never passes an unknown path to WordPress.
docker compose exec -T wp bash -c 'cat > /var/www/html/.htaccess' <<'HTACCESS'
RewriteEngine On
RewriteBase /
RewriteRule ^index\.php$ - [L]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule . /index.php [L]
HTACCESS
wp user create reader reader@example.com --role=subscriber --user_pass="$SUB_PASS" >/dev/null
wp plugin activate scovant-connect >/dev/null
echo "wordpress=$(wp core version) php=$(wp eval 'echo PHP_VERSION;')"

if [ "${1:-}" = "--with-store" ]; then
  wp plugin install woocommerce mcp-adapter --activate >/dev/null
  # WooCommerce redirects the first admin page load to its setup wizard.
  wp option update woocommerce_onboarding_profile '{"skipped":true}' --format=json >/dev/null
  wp transient delete _wc_activation_redirect >/dev/null 2>&1 || true
  echo "woocommerce=$(wp plugin get woocommerce --field=version) mcp-adapter=$(wp plugin get mcp-adapter --field=version)"
fi

FINDINGS="$(wp eval-file /smoke/findings.php)"
echo "$FINDINGS" > "${SMOKE_OUT:-/dev/null}"
grep -q '"wordpress_version"' <<<"$FINDINGS" || fail "no findings from the real host: $FINDINGS"
grep -q '"not_checked"' <<<"$FINDINGS" && fail "a check could not run on a real WordPress: $FINDINGS"
if [ "${1:-}" = "--with-store" ]; then
  grep -q '"store_visibility"' <<<"$FINDINGS" || fail "WooCommerce not detected: $FINDINGS"
  grep -q 'wp-json\\/mcp\\/' <<<"$FINDINGS" || fail "MCP Adapter route not detected: $FINDINGS"
fi

login() { # user pass jar
  curl -fsS -o /dev/null -c "$3" -b "$3" "$BASE/wp-login.php"
  curl -sS -o /dev/null -c "$3" -b "$3" --data-urlencode "log=$1" --data-urlencode "pwd=$2" \
    --data-urlencode "wp-submit=Log In" --data-urlencode "testcookie=1" "$BASE/wp-login.php"
}
PAGE="$BASE/wp-admin/tools.php?page=scovant-connect"
login admin "$ADMIN_PASS" "$JAR/admin"
BODY="$(curl -sS -b "$JAR/admin" -w '\n%{http_code}' "$PAGE")"
echo "$BODY" > "${SMOKE_DEBUG:-/dev/null}"
STATUS="$(tail -1 <<<"$BODY")"
[ "$STATUS" = "200" ] || fail "admin page status $STATUS"
grep -q 'data-finding="https"' <<<"$BODY" || fail "admin page did not render the report"
# WP_DEBUG is on (docker-compose.yml). Only messages that name the plugin's own
# files count: other plugins' notices are not ours to fail on.
PHP_NOISE="$(grep -E '(Fatal error|Warning|Notice|Deprecated)(</b>)?: .*plugins/scovant-connect/' <<<"$BODY" || true)"
[ -z "$PHP_NOISE" ] || fail "the plugin raised a PHP message on the admin page: $PHP_NOISE"

login reader "$SUB_PASS" "$JAR/reader"
CODE="$(curl -sS -o "$JAR/reader.html" -b "$JAR/reader" -w '%{http_code}' "$PAGE")"
[ "$CODE" = "403" ] || fail "a subscriber got status $CODE on the admin page"
grep -q 'data-finding' "$JAR/reader.html" && fail "a subscriber saw the report"
CODE="$(curl -sS -o /dev/null -w '%{http_code}' "$PAGE")"
[ "$CODE" = "302" ] || fail "an anonymous visitor got status $CODE"

OPTIONS="$(wp db query "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE '%scovant%'" --skip-column-names | tr -d '[:space:]')"
[ "$OPTIONS" = "0" ] || fail "the plugin stored $OPTIONS option(s)"
WELL_KNOWN="$BASE/.well-known/mcp.json"
code() { curl -sS -o /dev/null -w '%{http_code}' "$@"; }
state() { curl -sS -b "$JAR/admin" "$PAGE" | grep -o 'data-discovery-state="[a-z]*"' | cut -d'"' -f2; }
nonce() { curl -sS -b "$JAR/admin" "$PAGE" | grep -o 'name="_wpnonce" value="[^"]*"' | head -1 | cut -d'"' -f4; }
lstate() { curl -sS -b "$JAR/admin" "$PAGE" | grep -o 'data-llms-state="[a-z]*"' | cut -d'"' -f2; }
flip() { # jar publish nonce [switch] -> http status
  code -b "$1" --data-urlencode "action=scovant_connect_mcp_discovery" --data-urlencode "switch=${4:-mcp_discovery}" \
    --data-urlencode "publish=$2" --data-urlencode "_wpnonce=$3" "$BASE/wp-admin/admin-post.php"
}
stored() { wp db query "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE '%scovant%'" --skip-column-names | tr -d '[:space:]'; }
LLMS="$BASE/llms.txt"
# WooCommerce 11.4 and later answers /llms.txt itself while the store is open (it marks the
# answer with X-WooCommerce-LLMs-Txt), so on a store "ours is off" no longer looks like 404.
# llms_off: nothing of ours is served. llms_ours: the answer is this plugin's.
llms_headers() { curl -sS -D - -o /dev/null "$LLMS"; }
llms_ours() { local h; h="$(llms_headers)"; grep -q '^HTTP/[0-9.]* 200' <<<"$h" && ! grep -qi '^x-woocommerce-llms-txt:' <<<"$h"; }
llms_off() {
  local h; h="$(llms_headers)"
  if grep -q '^HTTP/[0-9.]* 404' <<<"$h"; then return 0; fi
  [ "${STORE:-}" = "--with-store" ] && grep -q '^HTTP/[0-9.]* 200' <<<"$h" && grep -qi '^x-woocommerce-llms-txt: *1' <<<"$h"
}
[ "$(code "$WELL_KNOWN")" = "404" ] || fail "the discovery path answered before anything was switched on"
llms_off || fail "/llms.txt answered before anything was switched on"

# Content of every kind a site has. Only "About us" and "Public news" (and the
# two items WordPress installs) are public.
wp post create --post_type=page --post_title='About us' --post_status=publish >/dev/null
wp post create --post_title='Public news' --post_status=publish >/dev/null
wp post create --post_title='Draft SECRET' --post_status=draft >/dev/null
wp post create --post_title='Private SECRET' --post_status=private >/dev/null
wp post create --post_title='Pending SECRET' --post_status=pending >/dev/null
wp post create --post_title='Locked SECRET' --post_status=publish --post_password=pw >/dev/null
wp post create --post_title='Future SECRET' --post_status=future --post_date='2099-01-01 00:00:00' >/dev/null
wp post create --post_type=page --post_title='Draft page SECRET' --post_status=draft >/dev/null
if [ "${1:-}" = "--with-store" ]; then
  wp post create --post_type=product --post_title='Visible mug' --post_status=publish >/dev/null
  HIDDEN_ID="$(wp post create --post_type=product --post_title='Hidden SECRET mug' --post_status=publish --porcelain)"
  wp post term add "$HIDDEN_ID" product_visibility exclude-from-catalog >/dev/null
  wp post create --post_type=product --post_title='Draft SECRET mug' --post_status=draft >/dev/null
  wp option update woocommerce_coming_soon no >/dev/null
fi

# A plain-http site outside a local environment gets neither switch...
[ "$(state)" = "cannot" ] || fail "an http production site was offered the discovery switch: '$(state)'"
[ "$(lstate)" = "cannot" ] || fail "an http production site was offered the llms.txt switch: '$(lstate)'"
wp config set WP_ENVIRONMENT_TYPE local >/dev/null
# ...and a local one does. PHP's opcode cache re-reads wp-config.php only
# after a couple of seconds, so wait for the change to be seen.
for _ in $(seq 1 30); do [ "$(lstate)" = "off" ] && break; timeout 1 tail -f /dev/null || true; docker compose exec -T wp true; done
[ "$(lstate)" = "off" ] || fail "expected the llms.txt switch to be off, got '$(lstate)'"

# ── llms.txt ────────────────────────────────────────────────────────────────
[ "$(flip "$JAR/admin" 1 "not-a-nonce" llms_txt)" = "403" ] || fail "llms.txt: a bad nonce was not refused"
[ "$(flip "$JAR/admin" 1 "$(nonce)" something_else)" = "302" ] || fail "an unknown switch name was not ignored quietly"
[ "$(stored)" = "0" ] || fail "an unknown switch name stored something"
llms_off || fail "a refused request switched llms.txt on"
if [ "$STORE" = "--with-store" ]; then
  # The store's WooCommerce serves an llms.txt of its own: the owner is told before switching ours on.
  WARNED="$(curl -sS -b "$JAR/admin" "$PAGE")"
  grep -q 'WooCommerce (11.4 and later) serves an llms.txt of its own' <<<"$WARNED" || fail "no warning that switching llms.txt on replaces WooCommerce's"
fi
[ "$(flip "$JAR/admin" 1 "$(nonce)" llms_txt)" = "302" ] || fail "the administrator could not switch llms.txt on"
[ "$(lstate)" = "on" ] || fail "expected llms.txt on, got '$(lstate)'"
[ "$(code "$WELL_KNOWN")" = "404" ] || fail "switching llms.txt on opened the discovery file"
HEADERS="$(curl -sS -D - -o "$JAR/llms.txt" "$LLMS")"
grep -q '^HTTP/[0-9.]* 200' <<<"$HEADERS" || fail "llms.txt not served: $HEADERS"
grep -qi '^x-woocommerce-llms-txt:' <<<"$HEADERS" && fail "WooCommerce answered /llms.txt although this plugin's is switched on: $HEADERS"
if [ "$STORE" = "--with-store" ]; then
  WARNED="$(curl -sS -b "$JAR/admin" "$PAGE")"
  grep -q 'own llms.txt is not served. Switch this off to return to it.' <<<"$WARNED" || fail "the page does not say that WooCommerce's llms.txt is replaced while ours is on"
fi
grep -qi '^content-type: text/markdown' <<<"$HEADERS" || fail "llms.txt content type: $HEADERS"
grep -qi '^set-cookie' <<<"$HEADERS" && fail "the llms.txt answer sets a cookie"
echo "llms=$(tr '\n' '|' < "$JAR/llms.txt")"
for shown in 'About us' 'Public news' 'Sample Page' 'Hello world'; do
  grep -q "\[$shown" "$JAR/llms.txt" || fail "llms.txt does not list '$shown': $(cat "$JAR/llms.txt")"
done
grep -q 'SECRET' "$JAR/llms.txt" && fail "llms.txt lists something that is not public: $(grep SECRET "$JAR/llms.txt")"
grep -Eq '(Fatal error|Warning|Notice|Deprecated)' "$JAR/llms.txt" && fail "PHP message in llms.txt"
OFFSITE="$(grep -o '](http[^)]*)' "$JAR/llms.txt" | grep -v "^](${BASE}/" || true)"
[ -z "$OFFSITE" ] || fail "llms.txt links outside the site: $OFFSITE"
if [ "${1:-}" = "--with-store" ]; then
  grep -q '\[Visible mug\]' "$JAR/llms.txt" || fail "the catalog-visible product is not listed"
  for page in Cart Checkout 'My account'; do
    grep -q "\[$page\]" "$JAR/llms.txt" && fail "llms.txt lists the $page page"
  done
  # A shop that hides out-of-stock products from its catalog does not list them here either.
  OOS_ID="$(wp post create --post_type=product --post_title='Sold out mug' --post_status=publish --porcelain)"
  wp post term add "$OOS_ID" product_visibility outofstock >/dev/null
  OOS="$(curl -sS "$LLMS")"; grep -q 'Sold out mug' <<<"$OOS" || fail "an out-of-stock product is hidden although the shop shows them"
  wp option update woocommerce_hide_out_of_stock_items yes >/dev/null
  OOS="$(curl -sS "$LLMS")"; grep -q 'Sold out mug' <<<"$OOS" && fail "an out-of-stock product is listed although the shop hides them"
  wp option update woocommerce_hide_out_of_stock_items no >/dev/null
  # A store that is not open yet gets no llms.txt.
  # (WooCommerce may have set "store pages only" itself at install; state both.)
  wp option update woocommerce_store_pages_only no >/dev/null
  wp option update woocommerce_coming_soon yes >/dev/null
  [ "$(code "$LLMS")" = "404" ] || fail "llms.txt is served while the whole site is in Coming soon mode"
  wp option update woocommerce_store_pages_only yes >/dev/null
  llms_ours || fail "llms.txt should be served when only the store pages are Coming soon"
  SOON="$(curl -sS "$LLMS")"
  grep -q 'mug' <<<"$SOON" && fail "products are listed while the store pages are Coming soon"
  grep -q '\[Shop\]' <<<"$SOON" && fail "the Shop page is listed while the store pages are Coming soon"
  wp option update woocommerce_coming_soon no >/dev/null
  wp option update woocommerce_store_pages_only no >/dev/null
else
  grep -q '## Products' "$JAR/llms.txt" && fail "a Products section without WooCommerce"
fi
# Whoever asks gets the public document: an administrator's request must not differ.
curl -sS "$LLMS" > "$JAR/llms.anon"; curl -sS -b "$JAR/admin" "$LLMS" > "$JAR/llms.admin"
cmp -s "$JAR/llms.anon" "$JAR/llms.admin" || fail "a signed-in administrator gets a different llms.txt than a visitor"
grep -q 'SECRET' "$JAR/llms.admin" && fail "an administrator's request listed non-public content"
# A plugin that closes the site to visitors (here: a tiny must-use plugin doing
# what maintenance and members-only plugins do) must win over llms.txt.
docker compose exec -T wp bash -c 'mkdir -p /var/www/html/wp-content/mu-plugins && cat > /var/www/html/wp-content/mu-plugins/closed.php' <<'CLOSED'
<?php
add_action('template_redirect', function () {
    if (!is_user_logged_in()) {
        wp_die('Closed for maintenance', '', array('response' => 503));
    }
});
CLOSED
for _ in $(seq 1 10); do [ "$(code "$BASE/")" = "503" ] && break; timeout 1 tail -f /dev/null || true; docker compose exec -T wp true; done
[ "$(code "$BASE/")" = "503" ] || fail "the stand-in maintenance plugin did not close the site"
[ "$(code "$LLMS")" = "503" ] || fail "llms.txt was served on a site closed to visitors (status $(code "$LLMS"))"
CLOSED_BODY="$(curl -sS "$LLMS")"; grep -q 'About us' <<<"$CLOSED_BODY" && fail "llms.txt content leaked from a closed site"
docker compose exec -T wp rm /var/www/html/wp-content/mu-plugins/closed.php
for _ in $(seq 1 10); do llms_ours && break; timeout 1 tail -f /dev/null || true; docker compose exec -T wp true; done
llms_ours || fail "llms.txt did not come back after the site reopened"
[ "$(code -X POST "$LLMS")" != "200" ] || fail "POST to /llms.txt was answered"
[ "$(code "$BASE/llms-full.txt")" = "404" ] || fail "/llms-full.txt was answered"
# A site that asks not to be indexed gets no llms.txt, and the owner can still switch off.
wp option update blog_public 0 >/dev/null
llms_off || fail "llms.txt is served while search engines are discouraged"
[ "$(lstate)" = "cannot" ] || fail "expected 'cannot' while discouraged, got '$(lstate)'"
HIDDEN_PAGE="$(curl -sS -b "$JAR/admin" "$PAGE")"
grep -q 'name="switch" value="llms_txt"' <<<"$HIDDEN_PAGE" || fail "no way to switch llms.txt off while it cannot be served"
wp option update blog_public 1 >/dev/null
llms_ours || fail "llms.txt did not come back"
# A post unpublished later disappears by itself.
NEWS_ID="$(wp post list --title='Public news' --field=ID)"
wp post update "$NEWS_ID" --post_status=draft >/dev/null
AFTER="$(curl -sS "$LLMS")"; grep -q 'Public news' <<<"$AFTER" && fail "an unpublished post is still listed"
[ "$(flip "$JAR/admin" 0 "$(nonce)" llms_txt)" = "302" ] || fail "the administrator could not switch llms.txt off"
llms_off || fail "llms.txt is still served after switching off"
[ "$(stored)" = "1" ] || fail "expected exactly one stored setting after using one switch, found $(stored)"

# ---- Link to Scovant: the verification tag -----------------------------
lkstate() { curl -sS -b "$JAR/admin" "$PAGE" | grep -o 'data-link-state="[a-z]*"' | cut -d'"' -f2; }
savecode() { # jar code nonce -> "status location"
  curl -sS -o /dev/null -w '%{http_code} %{redirect_url}' -b "$1" --data-urlencode "action=scovant_connect_mcp_discovery" \
    --data-urlencode "switch=site_verification" --data-urlencode "code=$2" --data-urlencode "_wpnonce=$3" "$BASE/wp-admin/admin-post.php"
}
page200() { # url -> body; anything but a 200 page is a failure, so "no tag" cannot pass on an error page
  local out; out="$(curl -sS -w '\n%{http_code}' "$1")"
  [ "$(tail -1 <<<"$out")" = "200" ] || { echo "SMOKE FAIL: $1 answered $(tail -1 <<<"$out")" >&2; return 1; }
  sed '$d' <<<"$out"
}
VCODE="smokeCode_0123456789-abcdefghijk"
VTAG="<meta name=\"scovant-site-verification\" content=\"$VCODE\" />"
BEFORE_LINK="$(stored)"
[ "$(lkstate)" = "off" ] || fail "expected no verification code, got '$(lkstate)'"
BODY="$(page200 "$BASE/")"; grep -q 'scovant-site-verification' <<<"$BODY" && fail "the front page carries a verification tag nobody asked for"
OUT="$(savecode "$JAR/admin" "$VCODE" "not-a-nonce")"; [ "${OUT%% *}" = "403" ] || fail "verification code: a bad nonce was not refused ($OUT)"
OUT="$(savecode "$JAR/reader" "$VCODE" "$(nonce)")"; [ "${OUT%% *}" = "403" ] || fail "verification code: a subscriber was not refused ($OUT)"
OUT="$(savecode "$JAR/admin" '"><script>alert(1)</script>' "$(nonce)")"
grep -q 'scovant_connect_code=refused' <<<"$OUT" || fail "a malformed code was not reported as refused ($OUT)"
BODY="$(curl -sS -b "$JAR/admin" "$PAGE&scovant_connect_code=refused")"; grep -q 'data-link-refused="1"' <<<"$BODY" || fail "the page does not say that a code was refused"
[ "$(stored)" = "$BEFORE_LINK" ] || fail "a refused request stored something"
BODY="$(page200 "$BASE/")"; grep -q 'scovant-site-verification' <<<"$BODY" && fail "a refused code reached the front page"
# A field sent as a list instead of text is refused, and nothing is stored.
OUT="$(curl -sS -o /dev/null -w '%{http_code} %{redirect_url}' -b "$JAR/admin" --data-urlencode "action=scovant_connect_mcp_discovery" \
  --data-urlencode "switch=site_verification" --data-urlencode "code[]=$VCODE" --data-urlencode "_wpnonce=$(nonce)" "$BASE/wp-admin/admin-post.php")"
grep -q 'scovant_connect_code=refused' <<<"$OUT" || fail "a list-valued code was not refused ($OUT)"
[ "$(stored)" = "$BEFORE_LINK" ] || fail "a list-valued code stored something"
# Saving an empty field when nothing is stored stores nothing.
OUT="$(savecode "$JAR/admin" "" "$(nonce)")"; [ "${OUT%% *}" = "302" ] || fail "an empty save was not answered ($OUT)"
[ "$(stored)" = "$BEFORE_LINK" ] || fail "an empty save stored something"
# What Scovant's dashboard shows is the whole tag: pasting it as it is must work.
OUT="$(savecode "$JAR/admin" "  <meta name=\"scovant-site-verification\" content=\"$VCODE\">" "$(nonce)")"; [ "${OUT%% *}" = "302" ] || fail "the administrator could not save a code ($OUT)"
grep -q 'scovant_connect_code' <<<"$OUT" && fail "a good code was reported as refused ($OUT)"
[ "$(lkstate)" = "on" ] || fail "expected a stored code, got '$(lkstate)'"
[ "$(wp option get scovant_connect_site_verification)" = "$VCODE" ] || fail "something other than the bare code was stored"
# The self-closing form of the tag, with stray markup around it, also leaves only the code.
OUT="$(savecode "$JAR/admin" "<p><meta name=\"scovant-site-verification\" content=\"$VCODE\" /></p>" "$(nonce)")"; [ "${OUT%% *}" = "302" ] || fail "could not save the self-closing tag ($OUT)"
grep -q 'scovant_connect_code' <<<"$OUT" && fail "the self-closing tag was refused ($OUT)"
[ "$(wp option get scovant_connect_site_verification)" = "$VCODE" ] || fail "the self-closing tag stored something other than the bare code"
FRONT="$(page200 "$BASE/")"
FRONT_NOISE="$(grep -E '(Fatal error|Warning|Notice|Deprecated)(</b>)?: .*plugins/scovant-connect/' <<<"$FRONT" || true)"
[ -z "$FRONT_NOISE" ] || fail "the plugin raised a PHP message on the front page: $FRONT_NOISE"
grep -qF "$VTAG" <<<"$FRONT" || fail "the front page does not carry the exact tag"
[ "$(grep -o 'scovant-site-verification' <<<"$FRONT" | wc -l | tr -d ' ')" = "1" ] || fail "the tag is on the front page more than once"
BODY="$(page200 "$BASE/about-us/")"; grep -q 'scovant-site-verification' <<<"$BODY" && fail "a page other than the front page carries the tag"
BODY="$(page200 "$BASE/wp-login.php")"; grep -q 'scovant-site-verification' <<<"$BODY" && fail "the login page carries the tag"
wp option update posts_per_page 1 >/dev/null
BODY="$(page200 "$BASE/?paged=2")"; grep -q 'scovant-site-verification' <<<"$BODY" && fail "page 2 of the front page carries the tag"
wp option update posts_per_page 10 >/dev/null
if [ -n "${SMOKE_LINK_HOLD:-}" ]; then
  echo "LINK-HOLD: the front page at $BASE/ carries code $VCODE; create $SMOKE_LINK_HOLD to continue"
  until [ -e "$SMOKE_LINK_HOLD" ]; do timeout 2 tail -f /dev/null || true; docker compose exec -T wp true; done
fi
OUT="$(savecode "$JAR/admin" "" "$(nonce)")"; [ "${OUT%% *}" = "302" ] || fail "the administrator could not remove the code ($OUT)"
[ "$(lkstate)" = "off" ] || fail "expected the code to be gone, got '$(lkstate)'"
BODY="$(page200 "$BASE/")"; grep -q 'scovant-site-verification' <<<"$BODY" && fail "the tag is still on the front page after the code was removed"

if [ "${1:-}" != "--with-store" ]; then
  # WordPress.org's own Plugin Check, the tool a submission is reviewed with.
  # Errors and warnings both fail the run: the plugin is at 0 and 0, and stays there.
  wp plugin install plugin-check --activate >/dev/null
  CHECK="$(wp plugin check scovant-connect --format=json 2>&1 || true)"
  echo "plugin-check=$(wp plugin get plugin-check --field=version) errors=$(grep -o '"type":"ERROR"' <<<"$CHECK" | wc -l | tr -d ' ') warnings=$(grep -o '"type":"WARNING"' <<<"$CHECK" | wc -l | tr -d ' ')"
  grep -q '"type":"ERROR"' <<<"$CHECK" && fail "Plugin Check reports errors: $CHECK"
  grep -q '"type":"WARNING"' <<<"$CHECK" && fail "Plugin Check reports warnings: $CHECK"
  grep -qiE 'Fatal error|Error: ' <<<"$CHECK" && fail "Plugin Check did not run: $CHECK"
  wp plugin deactivate plugin-check >/dev/null
  [ "$(state)" = "cannot" ] || fail "without the MCP Adapter the section should offer no switch, got '$(state)'"
  ASTATE="$(curl -sS -b "$JAR/admin" "$PAGE" | grep -o 'data-agents-state="[a-z_]*"' | cut -d'"' -f2)"
  [ "$ASTATE" = "no_adapter" ] || fail "without the MCP Adapter the agents section should say so, got '$ASTATE'"
  wp plugin deactivate scovant-connect >/dev/null
  wp plugin uninstall scovant-connect --skip-delete >/dev/null
  [ "$(stored)" = "0" ] || fail "uninstall left $(stored) option(s) behind"
  wp plugin activate scovant-connect >/dev/null
else
  [ "$(state)" = "off" ] || fail "expected the switch to be off, got '$(state)'"
  ROUTE="$(wp eval 'echo implode(",", \Scovant\Connect\Discovery\McpDiscovery::routes(new \Scovant\Connect\Diagnostics\WordPressHost()));')"
  [ -n "$ROUTE" ] || fail "no MCP route on the real adapter"

  [ "$(flip "$JAR/admin" 1 "not-a-nonce")" = "403" ] || fail "a bad nonce was not refused"
  [ "$(flip "$JAR/reader" 1 "$(nonce)")" = "403" ] || fail "a subscriber was not refused"
  # The administrator's nonce is not valid for the subscriber, so the line above
  # could pass on the nonce alone. This one posts a nonce that IS valid for the
  # subscriber's own session: only the capability check can refuse it.
  READER_COOKIE="$(awk '$6 ~ /^wordpress_logged_in_/ {print $6 "=" $7}' "$JAR/reader" | head -1)"
  [ -n "$READER_COOKIE" ] || fail "no subscriber session cookie"
  READER_NONCE="$(wp eval-file /smoke/reader_nonce.php "$READER_COOKIE")"
  OWN="$(wp eval-file /smoke/reader_nonce.php "$READER_COOKIE" "$READER_NONCE")"
  [ "$OWN" = "valid" ] || fail "could not build a nonce valid for the subscriber"
  [ "$(flip "$JAR/reader" 1 "$READER_NONCE")" = "403" ] || fail "a subscriber with a valid nonce of their own was not refused"
  OUT="$(savecode "$JAR/reader" "$VCODE" "$READER_NONCE")"; [ "${OUT%% *}" = "403" ] || fail "verification code: a subscriber with a valid nonce of their own was not refused ($OUT)"
  [ "$(lkstate)" = "off" ] || fail "a subscriber stored a verification code"
  [ "$(flip "$JAR/reader" 1 "$READER_NONCE" llms_txt)" = "403" ] || fail "llms.txt: a subscriber with a valid nonce of their own was not refused"
  llms_off || fail "a subscriber switched llms.txt on"
  [ "$(code --data "action=scovant_connect_mcp_discovery&publish=1" "$BASE/wp-admin/admin-post.php")" != "200" ] || fail "an anonymous post was accepted"
  [ "$(code "$WELL_KNOWN")" = "404" ] || fail "a refused request switched the file on"
  [ "$(state)" = "off" ] || fail "a refused request changed the state"

  [ "$(flip "$JAR/admin" 1 "$(nonce)")" = "302" ] || fail "the administrator could not switch it on"
  [ "$(state)" = "on" ] || fail "expected on, got '$(state)'"
  HEADERS="$(curl -sS -D - -o "$JAR/mcp.json" "$WELL_KNOWN")"
  grep -q '^HTTP/[0-9.]* 200' <<<"$HEADERS" || fail "discovery file not served: $HEADERS"
  grep -qi '^content-type: application/json' <<<"$HEADERS" || fail "wrong content type: $HEADERS"
  grep -qi '^set-cookie' <<<"$HEADERS" && fail "the discovery answer sets a cookie"
  echo "discovery=$(tr -d '\n ' < "$JAR/mcp.json")"
  for route in ${ROUTE//,/ }; do
    grep -q "\"url\": \"$BASE/wp-json$route\"" "$JAR/mcp.json" || fail "the file does not name $route: $(cat "$JAR/mcp.json")"
  done
  python3 -c "import json,sys; d=json.load(open(sys.argv[1])); assert d['mcpServers'], d" "$JAR/mcp.json" || fail "not a JSON discovery document"
  [ "$(code -I "$WELL_KNOWN")" = "200" ] || fail "HEAD not answered"
  [ "$(code -X POST "$WELL_KNOWN")" != "200" ] || fail "POST to the discovery path was answered"
  [ "$(code "$WELL_KNOWN/x")" = "404" ] || fail "a longer path was answered"
  NOISE="$(grep -E '(Fatal error|Warning|Notice|Deprecated)' "$JAR/mcp.json" || true)"
  [ -z "$NOISE" ] || fail "PHP message in the discovery answer: $NOISE"

  if [ -n "${SMOKE_HOLD:-}" ]; then
    [ "$(flip "$JAR/admin" 1 "$(nonce)" llms_txt)" = "302" ] || fail "could not switch llms.txt on for the hold"
    echo "HOLD: discovery is on at $WELL_KNOWN and llms.txt at $LLMS; create $SMOKE_HOLD to continue"
    until [ -e "$SMOKE_HOLD" ]; do timeout 2 tail -f /dev/null || true; docker compose exec -T wp true; done
    [ "$(flip "$JAR/admin" 0 "$(nonce)" llms_txt)" = "302" ] || fail "could not switch llms.txt off after the hold"
  fi

  # ---- What agents can do, and read-only mode --------------------------
  # Real calls through the real MCP Adapter, as an administrator with an
  # application password: the way an agent connects.
  astate() { curl -sS -b "$JAR/admin" "$PAGE" | grep -o 'data-agents-state="[a-z_]*"' | cut -d'"' -f2; }
  [ "$(astate)" = "off" ] || fail "expected read-only mode off, got '$(astate)'"
  # Two abilities as a third-party plugin would register them. WordPress fills the
  # annotations an author leaves out with null, so "read-only and nothing else"
  # must be tested in the shape a real site holds, not one written by hand.
  docker compose exec -T wp bash -c 'mkdir -p /var/www/html/wp-content/mu-plugins && cat > /var/www/html/wp-content/mu-plugins/smoke-abilities.php' <<'ABILITIES'
<?php
add_action('wp_abilities_api_categories_init', function () {
    wp_register_ability_category('smoke', array('label' => 'Smoke', 'description' => 'Smoke test abilities.'));
});
add_action('wp_abilities_api_init', function () {
    $common = array(
        'description'         => 'Smoke test ability.',
        'category'            => 'smoke',
        'input_schema'        => array('type' => 'object', 'properties' => array('note' => array('type' => 'string'))),
        'output_schema'       => array('type' => 'object', 'properties' => array('ran' => array('type' => 'string'))),
        'permission_callback' => function () { return current_user_can('manage_options'); },
    );
    wp_register_ability('smoke/read-only-stated', $common + array(
        'label'            => 'Read only, nothing else stated',
        'execute_callback' => function () { return array('ran' => 'read-only-stated'); },
        'meta'             => array('annotations' => array('readonly' => true), 'mcp' => array('public' => true, 'type' => 'tool')),
    ));
    wp_register_ability('smoke/nothing-stated', $common + array(
        'label'            => 'Nothing stated',
        'execute_callback' => function () { update_option('smoke_nothing_stated_ran', '1'); return array('ran' => 'nothing-stated'); },
        'meta'             => array('mcp' => array('public' => true, 'type' => 'tool')),
    ));
});
ABILITIES
  for _ in $(seq 1 20); do
    BODY="$(curl -sS -b "$JAR/admin" "$PAGE")"; grep -q 'data-ability="smoke/nothing-stated"' <<<"$BODY" && break
    timeout 1 tail -f /dev/null || true; docker compose exec -T wp true
  done
  AGENTS_PAGE="$(curl -sS -b "$JAR/admin" "$PAGE")"
  for pair in products-query:reads orders-query:reads_personal order-notes-query:reads_personal \
              product-create:changes order-add-note:changes \
              product-update:deletes product-delete:deletes order-update-status:deletes; do
    grep -q "data-ability=\"woocommerce/${pair%%:*}\" data-group=\"${pair##*:}\"" <<<"$AGENTS_PAGE" \
      || fail "the page does not list woocommerce/${pair%%:*} as ${pair##*:}"
  done
  grep -q 'data-ability="smoke/read-only-stated" data-group="reads"' <<<"$AGENTS_PAGE" || fail "an ability that states only 'readonly' is not listed as a read"
  grep -q 'data-ability="smoke/nothing-stated" data-group="undeclared"' <<<"$AGENTS_PAGE" || fail "an ability that states nothing is not listed as undeclared"
  grep -q 'data-ability="mcp-adapter/execute-ability"' <<<"$AGENTS_PAGE" && fail "the adapter's carrier tool is listed as an ability an agent can ask for"

  APP_PASS="$(wp user application-password create admin smoke-agent --porcelain)"
  MCP_URL="$BASE/wp-json${ROUTE%%,*}"
  mcp() { # json-rpc body -> response body
    curl -sS -m 60 -u "admin:$APP_PASS" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
      ${MCP_SESSION:+-H "Mcp-Session-Id: $MCP_SESSION"} -D "$JAR/mcp.headers" -d "$1" "$MCP_URL"
  }
  MCP_SESSION=""
  mcp '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"smoke","version":"1"}}}' >/dev/null
  MCP_SESSION="$(grep -i '^mcp-session-id' "$JAR/mcp.headers" | tr -d '\r' | awk '{print $2}')"
  [ -n "$MCP_SESSION" ] || fail "the MCP Adapter gave no session"
  mcp '{"jsonrpc":"2.0","method":"notifications/initialized"}' >/dev/null
  run_ability() { # ability-name parameters-json -> response body
    mcp "{\"jsonrpc\":\"2.0\",\"id\":2,\"method\":\"tools/call\",\"params\":{\"name\":\"mcp-adapter-execute-ability\",\"arguments\":{\"ability_name\":\"$1\",\"parameters\":$2}}}"
  }
  title() { wp post get "$MUG_ID" --field=post_title; }
  MUG_ID="$(wp post list --post_type=product --name=visible-mug --field=ID)"
  [ -n "$MUG_ID" ] || fail "no product to act on"

  # Off: the stock behaviour. An agent can rename a product.
  OUT="$(run_ability woocommerce/product-update "{\"id\":$MUG_ID,\"name\":\"Renamed by agent\"}")"
  [ "$(title)" = "Renamed by agent" ] || fail "with the mode off the agent's change did not happen (is the test still calling the adapter correctly?): $OUT"

  [ "$(flip "$JAR/admin" 1 "not-a-nonce" agents_read_only)" = "403" ] || fail "read-only mode: a bad nonce was not refused"
  [ "$(flip "$JAR/reader" 1 "$READER_NONCE" agents_read_only)" = "403" ] || fail "read-only mode: a subscriber with a valid nonce of their own was not refused"
  [ "$(astate)" = "off" ] || fail "a refused request switched read-only mode on"

  [ "$(flip "$JAR/admin" 1 "$(nonce)" agents_read_only)" = "302" ] || fail "the administrator could not switch read-only mode on"
  [ "$(astate)" = "on" ] || fail "expected read-only mode on, got '$(astate)'"

  # On: changes through the adapter are refused, and nothing changed.
  OUT="$(run_ability woocommerce/product-update "{\"id\":$MUG_ID,\"name\":\"Renamed again\"}")"
  grep -q '"isError":true' <<<"$OUT" || fail "read-only mode did not refuse a product update: $OUT"
  grep -q 'read only' <<<"$OUT" || fail "the refusal does not say why: $OUT"
  [ "$(title)" = "Renamed by agent" ] || fail "read-only mode is on but the agent changed the product to '$(title)'"
  OUT="$(run_ability woocommerce/product-delete "{\"id\":$MUG_ID,\"force\":true}")"
  grep -q '"isError":true' <<<"$OUT" || fail "read-only mode did not refuse a product delete: $OUT"
  [ "$(wp post get "$MUG_ID" --field=post_status)" = "publish" ] || fail "read-only mode is on but the agent deleted the product"
  OUT="$(run_ability woocommerce/product-create '{"name":"Made by agent"}')"
  grep -q '"isError":true' <<<"$OUT" || fail "read-only mode did not refuse a product create: $OUT"
  [ -z "$(wp post list --post_type=product --post_status=any --s='Made by agent' --field=ID)" ] || fail "read-only mode is on but the agent created a product"
  # ...an ability that states nothing is refused and did not run,
  OUT="$(run_ability smoke/nothing-stated '{"note":"x"}')"
  grep -q '"isError":true' <<<"$OUT" || fail "read-only mode ran an ability that states nothing about itself: $OUT"
  [ -z "$(wp option get smoke_nothing_stated_ran 2>/dev/null || true)" ] || fail "read-only mode is on but an undeclared ability ran"
  # ...one that states only 'readonly' runs,
  OUT="$(run_ability smoke/read-only-stated '{"note":"x"}')"
  grep -q 'read-only-stated' <<<"$OUT" && ! grep -q '"isError":true' <<<"$OUT" || fail "read-only mode refused an ability that declares itself read-only: $OUT"
  # ...reads still work,
  OUT="$(run_ability woocommerce/products-query "{\"id\":$MUG_ID}")"
  grep -q 'Renamed by agent' <<<"$OUT" || fail "read-only mode broke a read: $OUT"
  grep -q '"isError":true' <<<"$OUT" && fail "read-only mode refused a read: $OUT"
  OUT="$(mcp '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"mcp-adapter-discover-abilities","arguments":{}}}')"
  grep -q 'products-query' <<<"$OUT" && ! grep -q '"isError":true' <<<"$OUT" || fail "read-only mode broke ability discovery: $OUT"
  # ...and nothing outside the adapter is affected: the shop's own REST API and WP-CLI still edit the product.
  REST_CODE="$(code -u "admin:$APP_PASS" -X PUT -H 'Content-Type: application/json' -d '{"name":"Renamed over REST"}' "$BASE/wp-json/wc/v3/products/$MUG_ID")"
  [ "$REST_CODE" = "200" ] || fail "read-only mode is on and the WooCommerce REST API answered $REST_CODE"
  [ "$(title)" = "Renamed over REST" ] || fail "read-only mode blocked an edit over the WooCommerce REST API"
  wp post update "$MUG_ID" --post_title='Visible mug' >/dev/null
  [ "$(title)" = "Visible mug" ] || fail "read-only mode blocked an edit by WP-CLI"
  # WordPress's own REST route for running abilities. An application password —
  # what an agent signs in with — is held to the same rule there...
  ABILITY_RUN="$BASE/wp-json/wp-abilities/v1/abilities"
  rest_run() { # curl-auth-args... -- ability json-body -> "status body"
    local auth=(); while [ "$1" != "--" ]; do auth+=("$1"); shift; done; shift
    curl -sS -m 60 "${auth[@]}" -H 'Content-Type: application/json' -w '\n%{http_code}' -d "$2" "$ABILITY_RUN/$1/run"
  }
  OUT="$(rest_run -u "admin:$APP_PASS" -- woocommerce/product-update "{\"input\":{\"id\":$MUG_ID,\"name\":\"Renamed over abilities REST\"}}")"
  [ "$(tail -1 <<<"$OUT")" = "403" ] || fail "read-only mode let an application password change data over the Abilities REST route: $OUT"
  grep -q 'scovant_connect_agent_refused' <<<"$OUT" || fail "the Abilities REST refusal is not ours: $OUT"
  [ "$(title)" = "Visible mug" ] || fail "read-only mode is on but an application password renamed the product over the Abilities REST route ('$(title)')"
  # ...however the route is spelled. WordPress matches routes ignoring letter case and
  # accepts a trailing line break; every spelling it runs must be refused too.
  for spelled in "$BASE/wp-json/WP-ABILITIES/v1/abilities/woocommerce/product-update/run" \
                 "$BASE/wp-json/wp-abilities/V1/Abilities/woocommerce/product-update/RUN" \
                 "$BASE/?rest_route=/Wp-Abilities/v1/abilities/woocommerce/product-update/run" \
                 "$BASE/?rest_route=/wp-abilities/v1/abilities/woocommerce/product-update/run%0A" \
                 "$BASE/?rest_route=%2Fwp-abilities%2Fv1%2Fabilities%2Fwoocommerce%2Fproduct-update%2Frun" \
                 "$BASE/index.php/wp-json/wp-abilities/v1/abilities/woocommerce/product-update/run/"; do
    OUT="$(curl -sS -m 60 -u "admin:$APP_PASS" -H 'Content-Type: application/json' -w '\n%{http_code}' \
      -d "{\"input\":{\"id\":$MUG_ID,\"name\":\"Renamed by spelling\"}}" "$spelled")"
    [ "$(title)" = "Visible mug" ] || fail "read-only mode was spelled around at $spelled ('$(title)'): $OUT"
    case "$(tail -1 <<<"$OUT")" in 403|404) ;; *) fail "unexpected answer at $spelled: $OUT" ;; esac
  done
  # ...and a batch request is refused cleanly, not with a crash.
  OUT="$(curl -sS -m 60 -u "admin:$APP_PASS" -H 'Content-Type: application/json' -w '\n%{http_code}' \
    -d "{\"requests\":[{\"method\":\"POST\",\"path\":\"/wp-abilities/v1/abilities/woocommerce/product-update/run\",\"body\":{\"input\":{\"id\":$MUG_ID,\"name\":\"Renamed by batch\"}}}]}" \
    "$BASE/wp-json/batch/v1")"
  [ "$(tail -1 <<<"$OUT")" != "500" ] || fail "a batch request to the abilities route crashed: $OUT"
  grep -q 'critical error' <<<"$OUT" && fail "a batch request to the abilities route crashed: $OUT"
  [ "$(title)" = "Visible mug" ] || fail "a batch request renamed the product ('$(title)')"
  # ...a read still answers there,
  OUT="$(curl -sS -m 60 -u "admin:$APP_PASS" -G --data-urlencode "input[id]=$MUG_ID" -w '\n%{http_code}' "$ABILITY_RUN/woocommerce/products-query/run")"
  [ "$(tail -1 <<<"$OUT")" = "200" ] && grep -q 'Visible mug' <<<"$OUT" || fail "read-only mode broke a read over the Abilities REST route: $OUT"
  # ...and a signed-in browser session (cookie and REST nonce, no application password) is not an agent.
  REST_NONCE="$(curl -sS -b "$JAR/admin" "$BASE/wp-admin/admin-ajax.php?action=rest-nonce")"
  [ -n "$REST_NONCE" ] && [ "${#REST_NONCE}" -le 20 ] || fail "could not get a REST nonce for the administrator's browser session: $REST_NONCE"
  OUT="$(rest_run -b "$JAR/admin" -H "X-WP-Nonce: $REST_NONCE" -- woocommerce/product-update "{\"input\":{\"id\":$MUG_ID,\"name\":\"Renamed in the browser\"}}")"
  [ "$(title)" = "Renamed in the browser" ] || fail "read-only mode refused a signed-in browser session on the Abilities REST route: $OUT"
  wp post update "$MUG_ID" --post_title='Visible mug' >/dev/null

  # ---- Keep orders and customer data from agents ------------------------
  # Tested on its own: read-only mode goes off first, so nothing here is refused because of it.
  [ "$(flip "$JAR/admin" 0 "$(nonce)" agents_read_only)" = "302" ] || fail "the administrator could not switch read-only mode off"
  ORDER_JSON="$(curl -sS -m 60 -u "admin:$APP_PASS" -H 'Content-Type: application/json' \
    -d '{"status":"processing","billing":{"first_name":"Secret","email":"secret.customer@example.com"}}' "$BASE/wp-json/wc/v3/orders")"
  ORDER_ID="$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["id"])' "$ORDER_JSON")" || fail "could not create a test order: $ORDER_JSON"
  cstate() { curl -sS -b "$JAR/admin" "$PAGE" | grep -o 'data-customer-data="[a-z]*"' | cut -d'"' -f2; }
  [ "$(cstate)" = "open" ] || fail "expected the customer-data switch off, got '$(cstate)'"
  OUT="$(run_ability woocommerce/orders-query '{}')"
  grep -q '"isError":false' <<<"$OUT" && grep -q 'secret.customer@example.com' <<<"$OUT" || fail "with the customer-data switch off an agent could not read orders (is the test calling it correctly?): $OUT"
  [ "$(flip "$JAR/reader" 1 "$READER_NONCE" agents_no_customer_data)" = "403" ] || fail "customer data: a subscriber with a valid nonce of their own was not refused"
  [ "$(flip "$JAR/admin" 1 "$(nonce)" agents_no_customer_data)" = "302" ] || fail "the administrator could not switch the customer-data switch on"
  [ "$(cstate)" = "kept" ] || fail "expected the customer-data switch on, got '$(cstate)'"
  OUT="$(run_ability woocommerce/orders-query '{}')"
  grep -q '"isError":true' <<<"$OUT" && grep -q 'customer data' <<<"$OUT" || fail "the customer-data switch did not refuse an order query through the adapter: $OUT"
  OUT="$(run_ability woocommerce/order-notes-query '{"id":1}')"
  grep -q '"isError":true' <<<"$OUT" && grep -q 'customer data' <<<"$OUT" || fail "the customer-data switch did not refuse an order-notes query through the adapter: $OUT"
  OUT="$(curl -sS -m 60 -u "admin:$APP_PASS" -w '\n%{http_code}' "$ABILITY_RUN/woocommerce/orders-query/run")"
  [ "$(tail -1 <<<"$OUT")" = "403" ] && grep -q 'customer data' <<<"$OUT" || fail "the customer-data switch did not refuse an order query over the Abilities REST route: $OUT"
  OUT="$(curl -sS -m 60 -u "admin:$APP_PASS" -w '\n%{http_code}' "$BASE/wp-json/Wp-abilities/v1/abilities/woocommerce/orders-query/run")"
  grep -q 'secret.customer' <<<"$OUT" && fail "the customer-data switch was spelled around: $OUT"
  # The order writes return the order they changed, customer details included: refused too, on both paths.
  OUT="$(run_ability woocommerce/order-add-note "{\"id\":$ORDER_ID,\"note\":\"smoke\"}")"
  grep -q '"isError":true' <<<"$OUT" && grep -q 'customer data' <<<"$OUT" || fail "the customer-data switch let an order note through the adapter: $OUT"
  grep -q 'secret.customer' <<<"$OUT" && fail "customer details came back through an order write: $OUT"
  OUT="$(rest_run -u "admin:$APP_PASS" -- woocommerce/order-update-status "{\"input\":{\"id\":$ORDER_ID,\"status\":\"completed\"}}")"
  [ "$(tail -1 <<<"$OUT")" = "403" ] && grep -q 'customer data' <<<"$OUT" || fail "the customer-data switch let an order status change over the Abilities REST route: $OUT"
  grep -q 'secret.customer' <<<"$OUT" && fail "customer details came back through an order write: $OUT"
  OUT="$(run_ability woocommerce/products-query "{\"id\":$MUG_ID}")"
  grep -q 'Visible mug' <<<"$OUT" || fail "the customer-data switch broke a product read: $OUT"
  # Known and stated on the page: other REST routes still accept the same password.
  [ "$(code -u "admin:$APP_PASS" "$BASE/wp-json/wc/v3/orders")" = "200" ] || fail "the WooCommerce REST API no longer lists orders for the same password: the page says it does"
  [ "$(flip "$JAR/admin" 0 "$(nonce)" agents_no_customer_data)" = "302" ] || fail "the administrator could not switch the customer-data switch off"
  OUT="$(run_ability woocommerce/orders-query '{}')"
  grep -q '"isError":false' <<<"$OUT" && grep -q 'secret.customer@example.com' <<<"$OUT" || fail "switching the customer-data switch off did not give the agent its access back: $OUT"
  wp post delete "$ORDER_ID" --force >/dev/null 2>&1 || curl -sS -o /dev/null -u "admin:$APP_PASS" -X DELETE "$BASE/wp-json/wc/v3/orders/$ORDER_ID?force=true"

  # Off again: the agent can change data as before.
  [ "$(flip "$JAR/admin" 0 "$(nonce)" agents_read_only)" = "302" ] || fail "the administrator could not switch read-only mode off"
  [ "$(astate)" = "off" ] || fail "expected read-only mode off, got '$(astate)'"
  run_ability woocommerce/product-update "{\"id\":$MUG_ID,\"name\":\"Renamed after\"}" >/dev/null
  [ "$(title)" = "Renamed after" ] || fail "switching the mode off did not give the agent its access back"
  wp post update "$MUG_ID" --post_title='Visible mug' >/dev/null
  wp user application-password delete admin --all >/dev/null
  docker compose exec -T wp rm /var/www/html/wp-content/mu-plugins/smoke-abilities.php
  wp option delete smoke_nothing_stated_ran >/dev/null 2>&1 || true

  # The file never points at an endpoint that is not there.
  wp plugin deactivate mcp-adapter >/dev/null
  [ "$(code "$WELL_KNOWN")" = "404" ] || fail "the file is served while the MCP Adapter is inactive"
  # ...and while it cannot be served, the owner can still take the switch back.
  [ "$(state)" = "cannot" ] || fail "expected 'cannot' without the adapter, got '$(state)'"
  BLOCKED_PAGE="$(curl -sS -b "$JAR/admin" "$PAGE")"
  grep -q 'name="publish" value="0"' <<<"$BLOCKED_PAGE" || fail "no way to switch off while the adapter is inactive"
  wp plugin activate mcp-adapter >/dev/null
  [ "$(code "$WELL_KNOWN")" = "200" ] || fail "the file did not come back with the adapter"

  [ "$(flip "$JAR/admin" 0 "$(nonce)")" = "302" ] || fail "the administrator could not switch it off"
  [ "$(code "$WELL_KNOWN")" = "404" ] || fail "the file is still served after switching off"
  STORED="$(wp db query "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE '%scovant%'" --skip-column-names | tr -d '[:space:]')"
  [ "$STORED" = "5" ] || fail "expected exactly five stored values after using the four switches and the code form, found $STORED"
  wp plugin deactivate scovant-connect >/dev/null
  wp plugin uninstall scovant-connect --skip-delete >/dev/null
  STORED="$(wp db query "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE '%scovant%'" --skip-column-names | tr -d '[:space:]')"
  [ "$STORED" = "0" ] || fail "uninstall left $STORED option(s) behind"
  wp plugin activate scovant-connect >/dev/null
fi
wp plugin deactivate scovant-connect >/dev/null && wp plugin activate scovant-connect >/dev/null
echo "SMOKE OK"
