#!/usr/bin/env bash
# shellcheck disable=SC2016  # JS/PHP code in single quotes is intentional
# History panel in the real customizer: list, filters, named versions, restore through the
# UIkit modal (library item and page/article layout). PLATFORM=wordpress (default) or joomla.
# Touches only its own items: library `lse2e-panel`, page `lse2e-panel` (WP) / article
# `lse2e-page` (Joomla); all removed at the end.
# Needs: page-builder sandbox, Layout Sync installed, playwright-cli (headed, page-builder/.playwright).
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
PB="$(cd "$HERE/../../../page-builder" && pwd)"
PW="${PW:-$HOME/.claude/node_modules/.bin/playwright-cli}"
PLATFORM="${PLATFORM:-wordpress}"
PASS="${ADMIN_PASSWORD:-yootheme-local-123}"
BROWSER="${BROWSER:-chrome}"   # chrome or firefox
S="lse2e-panel-$PLATFORM-$BROWSER"
ITEM=lse2e-panel
fail=0

if [[ "$PLATFORM" == joomla ]]; then
  SITE=http://localhost:8090
  LOGIN="$SITE/administrator/index.php"
  CUSTOMIZER="$LOGIN?option=com_ajax&p=customizer&templateStyle=13&format=html"
else
  SITE=http://localhost:8080
  LOGIN="$SITE/wp-login.php"
  CUSTOMIZER="$SITE/wp-admin/admin-ajax.php?action=yootheme&yootheme=customizer"
fi

cd "$PB"

pw() { timeout 60 "$PW" -s="$S" "$@" >/dev/null 2>&1 || true; }
js() { timeout 60 "$PW" -s="$S" eval "$1" 2>/dev/null | sed -n 2p | jq -r 'if type == "string" then . else tojson end' 2>/dev/null || true; }
check() { if [[ "$2" == *"$3"* ]]; then echo "PASS $1"; else echo "FAIL $1: got [$2], want [$3]"; fail=1; fi; }
lacks() { if [[ "$2" != *"$3"* ]]; then echo "PASS $1"; else echo "FAIL $1: [$2] contains [$3]"; fail=1; fi; }
wp() { (cd sandbox && docker compose run --rm -T "${ENVS[@]}" wp-cli wp --user=admin "$@" 2>/dev/null); }
ENVS=()
joomla() { docker exec -u www-data yootheme-lab-joomla-1 php /var/www/html/cli/joomla.php "$@" 2>&1; }
sql() { docker exec yootheme-lab-joomla-db-1 mariadb -uapp -papp-local joomla -N -e "$1"; }

# History as CSV (id,when,kind,item,name,action,author,label), newest first.
history() {
  if [[ "$PLATFORM" == joomla ]]; then joomla layoutsync:list --item="$1" --limit="${2:-10}" --format=csv; else wp layoutsync list --item="$1" --limit="${2:-10}" --format=csv; fi
}
lib_name() {
  if [[ "$PLATFORM" == joomla ]]; then
    sql "SELECT JSON_EXTRACT(custom_data, '\$.library.\"$ITEM\".name') FROM joom_extensions WHERE element = 'yootheme' AND folder = 'system'"
  else
    wp eval 'echo json_encode(json_decode(get_option("yootheme"), true)["library"]["lse2e-panel"]["name"] ?? null), "\n";'
  fi
}
# Stored Layout Sync settings as JSON ('' when never saved).
settings_raw() {
  if [[ "$PLATFORM" == joomla ]]; then sql "SELECT params FROM joom_extensions WHERE element = 'layoutsync' AND folder = 'system'"; else wp option get layoutsync_settings --format=json || true; fi
}
# shellcheck disable=SC2329  # invoked by the EXIT trap
settings_put() {   # restores the raw value captured before the run
  if [[ "$PLATFORM" == joomla ]]; then
    sql "UPDATE joom_extensions SET params = '${1//\'/\'\'}' WHERE element = 'layoutsync' AND folder = 'system'"
  elif [[ -z "$1" ]]; then wp option delete layoutsync_settings >/dev/null || true
  else ENVS=(-e "LS_RAW=$1"); wp eval 'update_option("layoutsync_settings", json_decode(getenv("LS_RAW"), true), false);' >/dev/null; ENVS=()
  fi
}
page_body() {
  if [[ "$PLATFORM" == joomla ]]; then sql "SELECT \`fulltext\` FROM joom_content WHERE id = $PAGE"; else wp post get "$PAGE" --field=post_content; fi
}
layout() { echo '{"type":"layout","children":[{"type":"section","name":"Panel Section","props":{},"children":[{"type":"row","children":[{"type":"column","props":{"width_medium":"1-1"},"children":[{"type":"text","props":{"content":"<p>'"$1"'</p>"}}]}]}]}]}'; }
# Saves a page layout the way the platform's builder save does (WordPress: wp_update_post, which
# fires the same hook; Joomla: YOOtheme's page route from the logged-in tab).
page_save() {
  if [[ "$PLATFORM" == joomla ]]; then
    js "(() => { const page = btoa(unescape(encodeURIComponent(JSON.stringify({id: $PAGE, content: $(layout "$1"), collision: {contentHash: ''}}))));
      return yootheme.http('page').post({page, overwrite: 1}).json(r => String(r.id)).catch(e => 'ERR ' + e.status); })()" >/dev/null
  else
    ENVS=(-e "LS_BODY=<!-- $(layout "$1") -->"); wp eval "wp_update_post(['ID' => $PAGE, 'post_content' => getenv('LS_BODY')]);" >/dev/null; ENVS=()
  fi
}
lib() { js "yootheme.http('builder/library')$1.res(r => String(r.status)).catch(e => 'ERR ' + e.status)"; }
click() { js "() => { const el = $1; if (!el) return 'missing'; el.click(); return 'ok'; }"; }
open_panel() {
  pw goto "$CUSTOMIZER"; pw dialog-accept
  for _ in $(seq 1 25); do [[ "$(js '() => String(typeof window.yootheme?.http)')" == function ]] && break; sleep 1; done
  sleep 2
  click '[...document.querySelectorAll("a")].find(a => a.textContent.trim() === "Settings")' >/dev/null; sleep 1
  click '[...document.querySelectorAll("a")].find(a => a.textContent.trim() === "History")' >/dev/null
  for _ in $(seq 1 15); do [[ -n "$(js '() => document.querySelector("[data-layout-sync-history]") ? "y" : ""')" ]] && break; sleep 1; done
}
filter_item() {   # click the event title of the item: filters the list to that item
  click "[...document.querySelectorAll('[data-event] a.uk-link-reset')].find(a => a.textContent.includes('$1'))" >/dev/null; sleep 2
}
row() { echo "[...document.querySelectorAll('[data-event]')].find(r => r.dataset.event === '$1')"; }

# shellcheck disable=SC2329  # invoked by the EXIT trap
cleanup() {
  [[ -z "${SETTINGS_BEFORE+x}" ]] || settings_put "$SETTINGS_BEFORE"
  [[ "$(lib_name)" =~ ^(null|NULL)?$ ]] || lib ".query({id: '$ITEM'}).delete()" >/dev/null
  if [[ "$PLATFORM" == joomla ]]; then
    docker exec yootheme-lab-joomla-1 sh -c 'php /tmp/lse2e-fixture.php delete; rm -f /tmp/lse2e-fixture.php' >/dev/null 2>&1 || true
  else
    wp eval 'foreach (get_posts(["post_type" => "page", "name" => "lse2e-panel", "post_status" => "any"]) as $p) wp_delete_post($p->ID, true);' >/dev/null || true
  fi
  pw goto about:blank; pw dialog-accept
  "$PW" -s="$S" close >/dev/null 2>&1 || true
}
trap cleanup EXIT

SETTINGS_BEFORE="$(settings_raw)"
echo "== login and fixtures ($PLATFORM)"
"$PW" -s="$S" open --headed --browser="$BROWSER" "$LOGIN" >/dev/null 2>&1 || true
pw goto "$LOGIN"
if [[ "$PLATFORM" == joomla ]]; then
  pw fill '#mod-login-username' admin; pw fill '#mod-login-password' "$PASS"; pw click '#btn-login-submit'
  docker cp "$HERE/joomla-fixture.php" yootheme-lab-joomla-1:/tmp/lse2e-fixture.php
  PAGE=$(docker exec yootheme-lab-joomla-1 php /tmp/lse2e-fixture.php | awk '{print $2}')
else
  pw fill '#user_login' admin; pw fill '#user_pass' "$PASS"; pw click '#wp-submit'
  ENVS=(-e "LS_BODY=<!-- $(layout 'Panel v1') -->")
  PAGE=$(wp eval 'foreach (get_posts(["post_type" => "page", "name" => "lse2e-panel", "post_status" => "any"]) as $p) wp_delete_post($p->ID, true);
    echo wp_insert_post(["post_type" => "page", "post_status" => "publish", "post_name" => "lse2e-panel", "post_title" => "LS E2E Panel", "post_content" => getenv("LS_BODY")]), "\n";' | tail -1)
  ENVS=()
fi
sleep 2
pw goto "$CUSTOMIZER"
for _ in $(seq 1 25); do [[ "$(js '() => String(typeof window.yootheme?.http)')" == function ]] && break; sleep 1; done

# Library item: added, changed (named "E2E Panel v2"), deleted. Page: v2, then v3.
lib ".post({id: '$ITEM', element: {name: 'E2E Panel v1', type: 'layout', children: []}})" >/dev/null
lib ".post({id: '$ITEM', element: {name: 'E2E Panel v2', type: 'layout', children: []}})" >/dev/null
lib ".query({id: '$ITEM'}).delete()" >/dev/null
page_save 'Panel v2'
page_save 'Panel v3'
H=$(history "$ITEM")
ADDED=$(grep -m1 ',added,' <<<"$H" | cut -d, -f1)
DELETED=$(grep -m1 ',deleted,' <<<"$H" | cut -d, -f1)
PAGE_V2=$(history "$PAGE" | grep ',changed,' | tail -1 | cut -d, -f1)
check "fixtures recorded" "$(cut -d, -f6 <<<"$H" | tr '\n' ' ')" "deleted changed added"

echo "== X1 Settings > History lists the saves"
open_panel
check "X1 panel" "$(js '() => String(document.querySelectorAll("[data-group]").length > 0)')" "true"
check "X1 our deletion listed" "$(js "() => $(row "$DELETED")?.innerText ?? ''")" "Library: E2E Panel v2"

echo "== X2 filters: kind, then one item"
js '() => { const s = document.querySelector("[data-filter=kind]"); s.value = "library"; s.dispatchEvent(new Event("change")); return 1 }' >/dev/null; sleep 2
check "X2 kind=library only" "$(js '() => [...new Set([...document.querySelectorAll("[data-event] a.uk-link-reset")].map(a => a.textContent.split(":")[0]))].join(",")')" "Library"
filter_item "E2E Panel v2"
check "X2 only this item" "$(js '() => document.querySelector("[data-filter-clear]")?.parentElement.innerText ?? ""')" "Only: Library: E2E Panel v2"
# History persists across runs, so compare with the CLI count for the same item.
check "X2 every event of the item" "$(js '() => String(document.querySelectorAll("[data-event]").length)')" "$(history "$ITEM" 100 | tail -n +2 | grep -c ,)"

echo "== X3 name a version (UIkit prompt)"
click "$(row "$ADDED")?.querySelector('[data-name-version]')" >/dev/null; sleep 1
js '() => { const i = document.querySelector(".uk-modal.uk-open input"); i.value = "LS E2E named"; i.dispatchEvent(new Event("input")); document.querySelector(".uk-modal.uk-open form")?.requestSubmit?.() ?? document.querySelector(".uk-modal.uk-open .uk-button-primary").click(); return 1 }' >/dev/null; sleep 2
check "X3 label shown" "$(js "() => $(row "$ADDED")?.querySelector('[data-label]')?.textContent ?? ''")" "LS E2E named"
check "X3 label stored" "$(history "$ITEM" | grep "^$ADDED,")" "LS E2E named"

echo "== X4 bring back the deleted item through the modal"
click "$(row "$DELETED")?.querySelector('[data-restore]')" >/dev/null
for _ in $(seq 1 10); do [[ "$(js '() => String(!document.querySelector("[data-layout-sync-confirm]")?.disabled)')" == true ]] && break; sleep 1; done
check "X4 modal title" "$(js '() => document.querySelector("[data-layout-sync-modal] .uk-modal-title")?.textContent ?? ""')" "Bring back: Library: E2E Panel v2"
check "X4 preview" "$(js '() => document.querySelector("[data-layout-sync-preview]")?.innerText ?? ""')" "E2E Panel v2"
click 'document.querySelector("[data-layout-sync-confirm]")' >/dev/null; sleep 3
check "X4 reload offered" "$(js '() => document.querySelector("[data-layout-sync-restored]")?.innerText ?? ""')" 'Restored "Library: E2E Panel v2"'
check "X4 live value back" "$(lib_name)" '"E2E Panel v2"'
check "X4 restored event" "$(history "$ITEM" | sed -n 2p)" ",restored,"

echo "== X5 restore a page layout from the panel (web context)"
js '() => (document.querySelector("[data-filter-clear]")?.click(), 1)' >/dev/null; sleep 1
js '() => { const s = document.querySelector("[data-filter=kind]"); s.value = "page"; s.dispatchEvent(new Event("change")); return 1 }' >/dev/null; sleep 2
click "$(row "$PAGE_V2")?.querySelector('[data-restore]')" >/dev/null
for _ in $(seq 1 10); do [[ "$(js '() => String(!document.querySelector("[data-layout-sync-confirm]")?.disabled)')" == true ]] && break; sleep 1; done
check "X5 preview v3 → v2" "$(js '() => document.querySelector("[data-layout-sync-preview]")?.innerText ?? ""')" "Panel v3"
click 'document.querySelector("[data-layout-sync-confirm]")' >/dev/null; sleep 4
BODY="$(page_body)"
check "X5 page has v2" "$BODY" "Panel v2"
lacks "X5 page no longer v3" "$BODY" "Panel v3"
check "X5 one restored event" "$(history "$PAGE" | sed -n 2p)" ",restored,"
check "X5 no duplicate event from the save hook" "$(history "$PAGE" | sed -n 3p)" ",changed,"

echo "== X6 the Reload button reloads the customizer"
click 'document.querySelector("[data-reload]")' >/dev/null; sleep 8
check "X6 customizer back" "$(js '() => String(typeof window.yootheme?.http)')" "function"

echo "== X7 settings: save from the panel, clipboard and guard off after a reload, back on"
set_setting() {   # key value: types into the panel form like a user
  js "() => { const i = document.querySelector('[data-setting=$1]'); if (i.type === 'checkbox') { i.checked = $2; i.dispatchEvent(new Event('change')); } else { i.value = '$2'; i.dispatchEvent(new Event('input')); } return 1 }" >/dev/null
}
open_settings() {
  open_panel
  click 'document.querySelector("[data-settings-toggle]")' >/dev/null
  for _ in $(seq 1 10); do [[ -n "$(js '() => document.querySelector("[data-setting=keep]") ? "y" : ""')" ]] && break; sleep 1; done
}
on_page() { js '() => JSON.stringify({clipboard: !!window.yootheme?.customizer?.layoutSyncClipboard, guard: JSON.stringify(window.yootheme?.customizer ?? {}).includes("\"layout_sync\"")})'; }
check "X7 defaults active" "$(on_page)" '{"clipboard":true,"guard":true}'
open_settings
check "X7 form shows defaults" "$(js '() => ["keep","days","clipboard","guard","delete_on_uninstall"].map(k => { const i = document.querySelector(`[data-setting=${k}]`); return i.type === "checkbox" ? i.checked : i.value }).join(",")')" "50,90,true,true,false"
set_setting keep 20; set_setting clipboard false; set_setting guard false
click 'document.querySelector("[data-settings-save]")' >/dev/null; sleep 2
check "X7 saved note" "$(js '() => document.querySelector("[data-settings-note]")?.textContent ?? ""')" "Saved."
STORED="$(settings_raw | tr -d ' ')"
check "X7 stored keep" "$STORED" '"keep":20'
check "X7 stored clipboard off" "$STORED" '"clipboard":'
lacks "X7 stored clipboard not true" "$STORED" '"clipboard":true'
check "X7 out-of-range clamped by the server" "$(js "yootheme.http('layout-sync/settings/save').post({settings: {keep: 1, days: 99999}}).json(s => s.keep + ',' + s.days)")" "5,3650"
open_settings
check "X7 off after reload" "$(on_page)" '{"clipboard":false,"guard":false}'
check "X7 form reloaded" "$(js '() => document.querySelector("[data-setting=guard]").checked + "," + document.querySelector("[data-setting=keep]").value')" "false,5"
set_setting keep 50; set_setting days 90; set_setting clipboard true; set_setting guard true
click 'document.querySelector("[data-settings-save]")' >/dev/null; sleep 2
open_panel
check "X7 back on after reload" "$(on_page)" '{"clipboard":true,"guard":true}'

exit "$fail"
