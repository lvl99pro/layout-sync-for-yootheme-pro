#!/usr/bin/env bash
# shellcheck disable=SC2016  # JS/PHP code in single quotes is intentional
# Cross-site clipboard in the real builders: copy on WordPress, paste on WordPress and on Joomla,
# in ONE headed browser (the OS clipboard carries the data between the sites).
# Nothing is saved: builder changes stay unsaved and are discarded on navigation.
# Fixtures: WP page `lse2e-clip`, Joomla article `lse2e-page`; both removed at the end.
# Needs: page-builder sandbox, Layout Sync on both sites, playwright-cli (headed, page-builder/.playwright).
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
PB="$(cd "$HERE/../../../page-builder" && pwd)"
PW="${PW:-$HOME/.claude/node_modules/.bin/playwright-cli}"
BROWSER="${BROWSER:-chrome}"   # chrome or firefox
S="lse2e-clip-$BROWSER"
PASS="${ADMIN_PASSWORD:-yootheme-local-123}"
WP=http://localhost:8080
JM=http://localhost:8090
IMG=wp-content/themes/yootheme/assets/images/element-image-placeholder.png
fail=0

cd "$PB"

pw() { timeout 60 "$PW" -s="$S" "$@" >/dev/null 2>&1 || true; }
# eval prints the result JSON-encoded on line 2; decode it so checks see the plain value.
js() { timeout 60 "$PW" -s="$S" eval "$1" 2>/dev/null | sed -n 2p | jq -r 'if type == "string" then . else tojson end' 2>/dev/null || true; }
check() { if [[ "$2" == *"$3"* ]]; then echo "PASS $1"; else echo "FAIL $1: got [$2], want [$3]"; fail=1; fi; }
lacks() { if [[ "$2" != *"$3"* ]]; then echo "PASS $1"; else echo "FAIL $1: [$2] contains [$3]"; fail=1; fi; }
enc() { jq -rn --arg u "$1" '$u|@uri'; }
wp() { (cd sandbox && docker compose run --rm -T "${ENVS[@]}" wp-cli wp --user=admin "$@" 2>/dev/null); }
ENVS=()

# Builder state (internal Vue structure, read-only) and captured notifications/warnings.
BUILDER='(() => { let e = document.querySelector(".yo-builder-element"); while (e && !e.__vue__?._setupProxy?.Builder) e = e.parentElement; return e.__vue__._setupProxy.Builder; })()'
CAPTURE='() => { const u = window.yootheme.uikit, o = u.notify; window.__ls = []; u.notify = (m, s) => (window.__ls.push(s + ": " + m), o(m, s)); const w = console.warn; console.warn = (...a) => (window.__ls.push("console: " + a.join(" ")), w(...a)); return 1 }'
notes() { js '() => JSON.stringify(window.__ls)'; }
clip() {  # read the OS clipboard by pasting into a temporary textarea
  js '() => { const t = document.createElement("textarea"); t.id = "ls-probe"; t.style = "position:fixed;top:0;left:0;z-index:99999"; document.body.append(t); t.focus(); return 1 }' >/dev/null
  pw press Control+v; sleep 1
  js '() => { const t = document.getElementById("ls-probe"); const v = t.value; t.remove(); return v }'
}
put() {   # write text to the OS clipboard (select + Ctrl+C in a textarea)
  js "() => { const t = document.createElement('textarea'); t.id = 'ls-probe'; t.value = $1; document.body.append(t); t.select(); return 1 }" >/dev/null
  pw press Control+c; sleep 0.5
  js '() => (document.getElementById("ls-probe").remove(), 1)' >/dev/null
}
open_builder() {  # customizer URL: opens Pages > Builder for the previewed page
  pw goto "$1"; pw dialog-accept
  for _ in $(seq 1 25); do
    [[ "$(js '() => !!window.yootheme?.uikit?.notify && [...document.querySelectorAll("a")].some(a => a.textContent.trim() === "Pages")')" == true ]] && break
    sleep 1
  done
  js '() => ([...document.querySelectorAll("a")].find(a => a.textContent.trim() === "Pages").click(), 1)' >/dev/null; sleep 2
  js '() => ([...document.querySelectorAll("button")].find(b => b.textContent.trim() === "Builder").click(), 1)' >/dev/null; sleep 3
  js "$CAPTURE" >/dev/null
}

# shellcheck disable=SC2329  # invoked by the EXIT trap
cleanup() {
  pw goto about:blank; pw dialog-accept
  "$PW" -s="$S" close >/dev/null 2>&1 || true
  wp eval 'foreach (get_posts(["post_type" => "page", "name" => "lse2e-clip", "post_status" => "any"]) as $p) wp_delete_post($p->ID, true);' >/dev/null || true
  docker exec yootheme-lab-joomla-1 sh -c 'php /tmp/lse2e-fixture.php delete; rm -f /tmp/lse2e-fixture.php' >/dev/null 2>&1 || true
}
trap cleanup EXIT

echo "== fixtures"
LAYOUT='{"type":"layout","children":[{"type":"section","name":"Clip Alpha","props":{"style":"default"},"children":[{"type":"row","children":[{"type":"column","props":{"width_medium":"1-1"},"children":[{"type":"headline","props":{"content":"Clip Alpha headline","title_element":"h2"}},{"type":"image","props":{"image":"'"$IMG"'"}}]}]}]},{"type":"section","name":"Clip Beta","props":{"style":"muted"},"children":[{"type":"row","children":[{"type":"column","props":{"width_medium":"1-1"},"children":[{"type":"text","props":{"content":"<p>Clip Beta text</p>"}}]}]}]}]}'
ENVS=(-e "LS_LAYOUT=$LAYOUT")
wp eval 'foreach (get_posts(["post_type" => "page", "name" => "lse2e-clip", "post_status" => "any"]) as $p) wp_delete_post($p->ID, true);
  wp_insert_post(["post_type" => "page", "post_status" => "publish", "post_name" => "lse2e-clip", "post_title" => "LS E2E Clip", "post_content" => "<!-- " . getenv("LS_LAYOUT") . " -->"]);' >/dev/null
ENVS=()
docker cp "$HERE/joomla-fixture.php" yootheme-lab-joomla-1:/tmp/lse2e-fixture.php
JID=$(docker exec yootheme-lab-joomla-1 php /tmp/lse2e-fixture.php | awk '{print $2}')

echo "== login (one browser, both sites)"
"$PW" -s="$S" open --headed --browser="$BROWSER" "$WP/wp-login.php" >/dev/null 2>&1 || true
pw goto "$WP/wp-login.php"
pw fill '#user_login' admin; pw fill '#user_pass' "$PASS"; pw click '#wp-submit'; sleep 2
pw goto "$JM/administrator/"
pw fill '#mod-login-username' admin; pw fill '#mod-login-password' "$PASS"; pw click '#btn-login-submit'; sleep 3

echo "== P1 copy a section on WordPress (and the one-time hint)"
open_builder "$WP/wp-admin/admin-ajax.php?action=yootheme&yootheme=customizer&site=$(enc "$WP/lse2e-clip/")"
js '() => (localStorage.removeItem("layoutSync.clipboardHint"), 1)' >/dev/null
pw hover 'h3:text-is("Clip Alpha")'; pw press Control+c; sleep 1
c=$(clip)
check "P1 envelope" "$c" '"format":"layout-sync/clipboard"'
check "P1 version stamp" "$c" "\"yootheme\":\"$(wp theme get yootheme --field=version)\""
check "P1 media made absolute" "$c" "\"image\":\"$WP/$IMG\""
check "P1 notification" "$(notes)" 'success: Copied: Clip Alpha'
check "P10 hint shown once" "$(notes)" 'Tip: hover any section'

echo "== P2 paste after another section (same page)"
pw hover 'h3:text-is("Clip Beta")'; pw press Control+v; sleep 1
check "P2 order" "$(js "() => JSON.stringify($BUILDER.node.children.map(s => s.name))")" '["Clip Alpha","Clip Beta","Clip Alpha"]'
check "P2 media relative again" "$(js "() => JSON.stringify($BUILDER.node.children[2])")" "\"image\":\"$IMG\""
check "P2 builder modified" "$(js "() => $BUILDER.modified")" 'true'

echo "== P3 copy an image element"
pw hover '.yo-builder-element >> nth=1'; pw press Control+c; sleep 1
check "P3 image element" "$(clip)" '"node":{"type":"image"'

echo "== P4 paste on Joomla (other site) after an element"
open_builder "$JM/administrator/index.php?option=com_ajax&p=customizer&templateStyle=13&format=html&site=$(enc "$JM/index.php?option=com_content&view=article&id=$JID&catid=2")"
pw hover '.yo-builder-element >> nth=0'; pw press Control+v; sleep 1
COL="$BUILDER.node.children[0].children[0].children[0].children"
check "P4 inserted after text" "$(js "() => JSON.stringify($COL.map(c => c.type))")" '["text","image"]'
check "P4 media points at source" "$(js "() => JSON.stringify(${COL}[1].props)")" "\"image\":\"$WP/wp-content/"
check "P4 notification" "$(notes)" 'Pasted: Image from localhost:8080'
lacks "P10 hint not repeated on the same site" "$(js '() => String(localStorage.getItem("layoutSync.clipboardHint"))')" 'null'

echo "== P5 guard: element onto a section"
pw hover 'h3:text-is("E2E Section")'; pw press Control+v; sleep 1
check "P5 unchanged" "$(js "() => $COL.length")" '2'
check "P5 warning" "$(notes)" 'warning: Image cannot go inside E2E Section'

echo "== P6 unknown element type"
put "JSON.stringify({format: 'layout-sync/clipboard', v: 1, yootheme: '5.0.56', source: 'http://example.test/', node: {type: 'no_such_element', props: {}}})"
pw hover '.yo-builder-element >> nth=0'; pw press Control+v; sleep 1
check "P6 unchanged" "$(js "() => $COL.length")" '2'
check "P6 refused" "$(notes)" 'no no_such_element element'

echo "== P7 copied from a newer YOOtheme: UIkit confirm, cancelled"
put "JSON.stringify({format: 'layout-sync/clipboard', v: 1, yootheme: '9.9.0', source: 'http://example.test/', node: {type: 'headline', props: {content: 'From the future'}}})"
pw hover '.yo-builder-element >> nth=0'; pw press Control+v; sleep 1
check "P7 asks" "$(js '() => document.querySelector(".uk-modal.uk-open")?.innerText ?? ""')" 'Copied from YOOtheme 9.9.0'
js '() => (document.querySelector(".uk-modal.uk-open .uk-modal-close")?.click(), 1)' >/dev/null; sleep 1
check "P7 unchanged" "$(js "() => $COL.length")" '2'

echo "== P9 malformed and hostile payloads are ignored"
put "'{\"format\":\"layout-sync/clipboard\",\"v\":1,\"node\":{\"type\":\"<img src=x onerror=alert(1)>\"}}'"
pw hover '.yo-builder-element >> nth=0'; pw press Control+v; sleep 1
put "'{\"format\":\"layout-sync/clipboard\",\"v\":1,\"node\":{\"type\":\"headline\",\"__proto__\":{\"polluted\":1},\"props\":{\"content\":\"P9\"}}}'"
pw hover '.yo-builder-element >> nth=0'; pw press Control+v; sleep 1
check "P9 bad type not inserted" "$(js "() => JSON.stringify($COL.map(c => c.type))")" '["text","headline","image"]'
check "P9 no prototype pollution" "$(js '() => String(({}).polluted)')" 'undefined'

echo "== P8 Clipboard tab in the add-element modal"
put "JSON.stringify({format: 'layout-sync/clipboard', v: 1, yootheme: '5.0.56', source: 'http://example.test/', node: {type: 'headline', name: 'From the tab', props: {content: 'Tab paste'}}})"
js '() => ([...document.querySelectorAll("a")].find(a => a.getAttribute("aria-label") === "Add Element" || a.title === "Add Element" || a.textContent.trim() === "Add Element")?.click(), 1)' >/dev/null
sleep 2
if [[ -z "$(js '() => document.querySelector(".uk-modal.uk-open") ? "open" : ""')" ]]; then
  snap=$("$PW" -s="$S" snapshot 2>/dev/null || true)
  ref=$(grep -m1 'link "Add Element"' <<<"$snap" | grep -oE 'ref=[a-z0-9]+' | cut -d= -f2 || true)
  [[ -n "$ref" ]] && pw click "$ref"; sleep 2
fi
js '() => ([...document.querySelectorAll(".uk-modal.uk-open a")].find(a => a.textContent.trim() === "clipboard").click(), 1)' >/dev/null; sleep 1
js '() => (document.querySelector("[data-layout-sync-paste]").focus(), 1)' >/dev/null
pw press Control+v; sleep 1
check "P8 tab shows the copy" "$(js '() => document.querySelector(".uk-modal.uk-open")?.innerText ?? ""')" 'From the tab'
js '() => (document.querySelector("[data-layout-sync-insert]").click(), 1)' >/dev/null; sleep 1
check "P8 inserted by the modal" "$(js "() => JSON.stringify($COL.map(c => c.name || c.type))")" '"From the tab"'

echo "== P11 builder internals missing: the clipboard turns itself off, silently"
js '() => { for (const el of document.querySelectorAll("[class*=yo-builder], [class*=yo-builder] *")) Object.defineProperty(el, "__vue__", { value: undefined, configurable: true }); return 1 }' >/dev/null
BEFORE=$(js "() => $COL.length")
pw hover '.yo-builder-element >> nth=0'; pw press Control+c; sleep 1
check "P11 warning in the console" "$(notes)" 'console: [layout-sync] clipboard turned off'
lacks "P11 no copy notification" "$(notes | grep -o 'Copied: [^"]*' | tail -1)" 'Copied: Text'
check "P11 builder untouched" "$(js "() => $COL.length")" "$BEFORE"

exit "$fail"
