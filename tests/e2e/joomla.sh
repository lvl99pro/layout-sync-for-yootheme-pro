#!/usr/bin/env bash
# Joomla e2e on the page-builder sandbox (:8090), plugin installed and enabled.
# Writes go through YOOtheme's own routes from a logged-in customizer tab (`yootheme.http`), so the
# real web path records them; checks use the Joomla console (`layoutsync:*`) and the database.
# Touches only its own items: library `lse2e-*` and the article `lse2e-page` (created and removed).
# Needs: playwright-cli (headed, page-builder/.playwright workspace).
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
PB="$(cd "$HERE/../../../page-builder" && pwd)"
PW="${PW:-$HOME/.claude/node_modules/.bin/playwright-cli}"
SITE="http://localhost:8090"
LOGIN="$SITE/administrator/index.php"
CUSTOMIZER="$LOGIN?option=com_ajax&p=customizer&templateStyle=13&format=html"
S=lsj-e2e
fail=0

check() { if [[ "$2" == *"$3"* ]]; then echo "PASS $1"; else echo "FAIL $1: got [$2], want [$3]"; fail=1; fi; }
J() { docker exec -u www-data yootheme-lab-joomla-1 php /var/www/html/cli/joomla.php "$@" 2>&1; }
sql() { docker exec yootheme-lab-joomla-db-1 mariadb -uapp -papp-local joomla -N -e "$1"; }
pw() { "$PW" -s="$S" "$@" >/dev/null 2>&1 || true; }
# Runs JS in the customizer tab; prints the result (playwright-cli prints it JSON-encoded).
js() { "$PW" -s="$S" eval "$1" 2>/dev/null | sed -n 2p | jq -r . 2>/dev/null || true; }
last_id() { J layoutsync:list --item="$1" --limit=1 --format=csv | sed -n 2p | cut -d, -f1; }
actions() { J layoutsync:list --item="$1" --format=csv | cut -d, -f6 | tr '\n' ' '; }
lib() { sql "SELECT JSON_EXTRACT(custom_data, '\$.library.\"$1\".name') FROM joom_extensions WHERE element = 'yootheme' AND folder = 'system'"; }
lib_set() { js "yootheme.http('builder/library').post({id: '$1', element: $2}).res(r => String(r.status)).catch(e => 'ERR ' + e.status)"; }
lib_del() { js "yootheme.http('builder/library').query({id: '$1'}).delete().res(r => String(r.status)).catch(e => 'ERR ' + e.status)"; }
layout() { echo "{type: 'layout', children: [{type: 'section', name: 'E2E Section', props: {}, children: [{type: 'row', children: [{type: 'column', props: {width_medium: '1-1'}, children: [{type: 'text', props: {content: '<p>$1</p>'}}]}]}]}]}"; }
# Saves an article layout like the builder's "Save Layout" (overwrite: skip the collision check).
page_save() {
  js "(() => { const page = btoa(unescape(encodeURIComponent(JSON.stringify({id: $1, content: $(layout "$2"), collision: {contentHash: ''}}))));
    return yootheme.http('page').post({page, overwrite: 1}).json(r => String(r.id)).catch(e => 'ERR ' + e.status); })()"
}

cd "$PB"

# shellcheck disable=SC2329  # invoked by the EXIT trap
cleanup() {
  local id
  for id in lse2e-a lse2e-probe; do [[ "$(lib "$id")" == NULL ]] || lib_del "$id" >/dev/null; done
  docker exec yootheme-lab-joomla-1 php /tmp/lse2e-fixture.php delete >/dev/null 2>&1 || true
  docker exec yootheme-lab-joomla-1 rm -f /tmp/lse2e-fixture.php
  "$PW" -s="$S" close >/dev/null 2>&1 || true
}
trap cleanup EXIT

echo "== J0 install: tables, schema version, console commands"
check "J0 tables" "$(sql "SHOW TABLES LIKE 'joom_layoutsync%'" | tr '\n' ' ')" "joom_layoutsync_blobs joom_layoutsync_events joom_layoutsync_state"
check "J0 schema" "$(sql "SELECT s.version_id FROM joom_schemas s JOIN joom_extensions e USING (extension_id) WHERE e.element = 'layoutsync' AND e.folder = 'system'")" "0.1.0"
check "J0 commands" "$(J list | grep -c 'layoutsync:')" "5"

"$PW" -s="$S" open --headed "$LOGIN" >/dev/null 2>&1 || true
pw goto "$LOGIN"
if [[ "$(js 'String(!!document.querySelector("#mod-login-username"))')" == true ]]; then
  pw fill '#mod-login-username' admin; pw fill '#mod-login-password' "${ADMIN_PASSWORD:-yootheme-local-123}"; pw click '#btn-login-submit'
  sleep 3
fi
pw goto "$CUSTOMIZER"
for _ in $(seq 1 20); do [[ "$(js 'String(typeof window.yootheme?.http)')" == function ]] && break; sleep 1; done

echo "== J1 library item through YOOtheme's route: added, changed, deleted"
check "J1 add" "$(lib_set lse2e-a "{name: 'E2E A', type: 'layout', children: []}")" "200"
lib_set lse2e-a "$(layout 'E2E A v2' | sed "s/^{type/{name: 'E2E A v2', type/")" >/dev/null
lib_del lse2e-a >/dev/null
check "J1 events" "$(actions lse2e-a)" "action deleted changed added"
check "J1 author" "$(J layoutsync:list --item=lse2e-a --limit=1 --format=csv | sed -n 2p | cut -d, -f7)" "Admin"
DEL=$(last_id lse2e-a)

echo "== J2 console restore of the deleted item (--before), then undo"
check "J2 restore" "$(J layoutsync:restore "$DEL" --before)" "Restored library 'E2E A v2'"
check "J2 live" "$(lib lse2e-a)" '"E2E A v2"'
check "J2 restored event" "$(actions lse2e-a)" "action restored deleted changed added"
check "J2 author console" "$(J layoutsync:list --item=lse2e-a --limit=1 --format=csv | sed -n 2p | cut -d, -f7)" "console"
J layoutsync:restore "$(last_id lse2e-a)" --before >/dev/null
check "J2 undo" "$(lib lse2e-a)" "NULL"

echo "== J3 preview a restore"
ADDED=$(grep -m1 ',added,' <<<"$(J layoutsync:list --item=lse2e-a --format=csv)" | cut -d, -f1)
lib_set lse2e-a "$(layout 'E2E A v3' | sed "s/^{type/{name: 'E2E A v3', type/")" >/dev/null
SHOW="$(J layoutsync:show "$DEL" --before)"
check "J3 show name" "$SHOW" "name: E2E A v3 → E2E A v2"
check "J3 show tree" "$SHOW" 'Section “E2E Section” › Row 1 › Column 1 › Text 1 · content: E2E A v3 → E2E A v2'
lib_del lse2e-a >/dev/null

echo "== J4 article layout through YOOtheme's page route"
docker cp "$HERE/joomla-fixture.php" yootheme-lab-joomla-1:/tmp/lse2e-fixture.php
ART=$(docker exec yootheme-lab-joomla-1 php /tmp/lse2e-fixture.php | awk '{print $2}')
check "J4 save" "$(page_save "$ART" 'E2E text v2')" "$ART"
check "J4 event" "$(J layoutsync:list --kind=page --item="$ART" --format=csv | sed -n 2p)" "page,$ART,\"LS E2E Page\",changed,Admin"
page_save "$ART" 'E2E text v2' >/dev/null
check "J4 same layout: no new event" "$(J layoutsync:list --kind=page --item="$ART" --format=csv | wc -l)" "2"
PAGE=$(J layoutsync:list --kind=page --item="$ART" --limit=1 --format=csv | sed -n 2p | cut -d, -f1)
check "J4 show" "$(J layoutsync:show "$PAGE" --before)" "content: E2E text v2 → E2E text v1"
check "J4 console restore refused" "$(J layoutsync:restore "$PAGE" --before)" "cannot be restored from the console"

echo "== J5 label and prune"
J layoutsync:label "$ADDED" "LS E2E keep" >/dev/null
check "J5 label" "$(J layoutsync:list --item=lse2e-a --format=csv | grep "^$ADDED,")" "LS E2E keep"
check "J5 prune" "$(J layoutsync:prune)" "Pruned"
check "J5 labelled kept" "$(J layoutsync:list --item=lse2e-a --format=csv | grep -c "^$ADDED,")" "1"
J layoutsync:label "$ADDED" "" >/dev/null

echo "== J6 site still renders"
check "J6 front" "$(curl -s -o /dev/null -w '%{http_code}' "$SITE/")" "200"

exit "$fail"
