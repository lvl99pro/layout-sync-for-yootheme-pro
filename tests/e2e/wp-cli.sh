#!/usr/bin/env bash
# shellcheck disable=SC2016  # single-quoted strings are PHP code for `wp eval`, not shell
# WordPress e2e through WP-CLI on the page-builder sandbox (:8080), plugin installed and active.
# Touches only its own items: library `lse2e-*`, config group `layoutsync_e2e`, page `lse2e-page`.
# The theme config is hashed before and after: it must be unchanged.
set -euo pipefail

SANDBOX="$(cd "$(dirname "$0")/../../../page-builder/sandbox" && pwd)"
fail=0

wp() { (cd "$SANDBOX" && docker compose run --rm -T "${ENVS[@]}" wp-cli wp --user=admin "$@" 2>/dev/null); }
ENVS=()
php() { ENVS=(-e "LS_ARG=${2:-}"); wp eval "$1"; ENVS=(); }
check() { if [[ "$2" == *"$3"* ]]; then echo "PASS $1"; else echo "FAIL $1: got [$2], want [$3]"; fail=1; fi; }
last_id() { wp layoutsync list --item="$1" --limit=1 --format=csv | sed -n 2p | cut -d, -f1; }
lib() { php 'echo json_encode(json_decode(get_option("yootheme"), true)["library"][getenv("LS_ARG")] ?? null), "\n";' "$1"; }
# Writes like YOOtheme does: through its Storage service, flushed at shutdown.
lib_set() { php '[$k, $v] = explode("|", getenv("LS_ARG"), 2); YOOtheme\app(YOOtheme\Storage::class)->set("library.$k", json_decode($v, true));' "$1|$2"; }
lib_del() { php 'YOOtheme\app(YOOtheme\Storage::class)->del("library." . getenv("LS_ARG"));' "$1"; }
config_hash() { php 'echo hash("sha256", (string) get_theme_mod("config")), "\n";'; }

START=$(config_hash)
# Events after this id that are not ours explain config changes made by other sessions.
FIRST=$(wp layoutsync list --limit=1 --format=csv | sed -n 2p | cut -d, -f1); FIRST=${FIRST:-0}
NODE='{"type":"layout","children":[{"type":"section","children":[{"type":"row","children":[{"type":"column","children":[{"type":"headline","props":{"content":"HL"}}]}]}]}]}'

echo "== E1 library item: added, changed, deleted"
lib_set lse2e-a "${NODE/\{\"type\"/\{\"name\":\"E2E A\",\"type\"}"
lib_set lse2e-a '{"name":"E2E A v2","type":"layout","children":[]}'
lib_del lse2e-a
check "E1 events" "$(wp layoutsync list --item=lse2e-a --format=csv | cut -d, -f6 | tr '\n' ' ')" "action deleted changed added"
DEL=$(last_id lse2e-a)

echo "== E2 restore the deleted item (--before), then undo the restore"
check "E2 restore" "$(wp layoutsync restore "$DEL" --before)" "Restored library 'E2E A v2'"
check "E2 live" "$(lib lse2e-a)" '"name":"E2E A v2"'
RESTORED=$(last_id lse2e-a)
check "E2 one restored event" "$(wp layoutsync list --item=lse2e-a --format=csv | cut -d, -f6 | tr '\n' ' ')" "action restored deleted changed added"
wp layoutsync restore "$RESTORED" --before >/dev/null
check "E2 undo" "$(lib lse2e-a)" "null"

echo "== E3 preview: what a restore would change"
ADDED=$(grep -m1 ',added,' <<<"$(wp layoutsync list --item=lse2e-a --format=csv)" | cut -d, -f1)
lib_set lse2e-a '{"name":"E2E A v3","type":"layout","children":[]}'
check "E3 show" "$(wp layoutsync show "$ADDED")" "[changed] name: E2E A v3 → E2E A"
check "E3 show tree" "$(wp layoutsync show "$ADDED")" "[added] Section 1"
lib_del lse2e-a

echo "== E4 config group (bypass write) recorded with final values, API key never versioned"
php '$c = json_decode((string) get_theme_mod("config"), true); $c["layoutsync_e2e"] = ["v" => 1]; set_theme_mod("config", json_encode($c, JSON_UNESCAPED_SLASHES));'
check "E4 added" "$(wp layoutsync list --item=layoutsync_e2e --format=csv | sed -n 2p)" "config-group,layoutsync_e2e,layoutsync_e2e,added"
php '$c = json_decode((string) get_theme_mod("config"), true); unset($c["layoutsync_e2e"]); set_theme_mod("config", json_encode($c, JSON_UNESCAPED_SLASHES));'
check "E4 no API key events" "$(wp layoutsync list --item=yootheme_apikey --format=csv | wc -l)" "1"

echo "== E5 conflict guard on config.save (no write: filter only)"
GUARD='$raw = (string) get_theme_mod("config"); $values = json_decode($raw, true);
$values["layout_sync"] = getenv("LS_ARG") === "stale" ? ["base" => "stale-hash", "tab" => "t-stale"] : ["base" => hash("sha256", $raw), "tab" => "t-ok"];
try { $out = YOOtheme\Event::emit("config.save|filter", $values); echo array_key_exists("layout_sync", $out) ? "token-leaked\n" : "accepted\n"; }
catch (YOOtheme\Http\Exception $e) { echo $e->getCode(), " ", $e->getMessage(), "\n"; }'
check "E5 fresh tab accepted, token stripped" "$(php "$GUARD" ok)" "accepted"
check "E5 stale tab refused" "$(php "$GUARD" stale)" "409 "
check "E5 message names the writer" "$(php "$GUARD" stale)" "saved the theme settings at"

echo "== E6 page layout: changed via wp_update_post, restored through the builder renderer"
PAGE=$(ENVS=(-e "LS_ARG=$NODE"); wp eval 'foreach (get_posts(["post_type" => "page", "name" => "lse2e-page", "post_status" => "any"]) as $p) wp_delete_post($p->ID, true);
echo wp_insert_post(["post_type" => "page", "post_status" => "publish", "post_name" => "lse2e-page", "post_title" => "LS E2E", "post_content" => "<!-- " . getenv("LS_ARG") . " -->"]), "\n";'; ENVS=())
php 'wp_update_post(["ID" => (int) getenv("LS_ARG"), "post_content" => wp_slash(str_replace("\"HL\"", "\"HL v2\"", get_post((int) getenv("LS_ARG"))->post_content))]);' "$PAGE"
P1=$(last_id "$PAGE")
check "E6 changed event" "$(wp layoutsync list --item="$PAGE" --format=csv | sed -n 2p)" "page,$PAGE,\"LS E2E\",changed"
check "E6 revisions ignored" "$(wp layoutsync list --item="$PAGE" --format=csv | wc -l)" "2"
wp layoutsync restore "$P1" --before >/dev/null
BODY=$(php 'echo get_post((int) getenv("LS_ARG"))->post_content, "\n";' "$PAGE")
check "E6 layout restored" "$BODY" '"content":"HL"'
check "E6 intro rendered like the builder" "$BODY" "<!--more-->"
check "E6 restore recorded once" "$(wp layoutsync list --item="$PAGE" --format=csv | cut -d, -f6 | tr '\n' ' ')" "action restored changed"
php 'wp_delete_post((int) getenv("LS_ARG"), true);' "$PAGE"

echo "== E7 wipe: removing most of the library keeps the whole map (only if the library holds only test items)"
FOREIGN=$(php 'echo count(array_filter(array_keys(json_decode(get_option("yootheme"), true)["library"] ?? []), fn($k) => !str_starts_with($k, "lse2e-"))), "\n";')
if [[ "$FOREIGN" == "0" ]]; then
    php '$s = YOOtheme\app(YOOtheme\Storage::class); foreach (["b", "c", "d", "e"] as $k) $s->set("library.lse2e-$k", ["name" => "W $k", "type" => "layout", "children" => []]);'
    php '$s = YOOtheme\app(YOOtheme\Storage::class); foreach (["b", "c", "d"] as $k) $s->del("library.lse2e-$k");'
    W=$(last_id library)
    check "E7 wiped event" "$(wp layoutsync list --kind=storage --limit=1 --format=csv | sed -n 2p)" "storage,library,library,wiped"
    wp layoutsync restore "$W" --before >/dev/null
    check "E7 whole map back" "$(lib lse2e-c)" '"name":"W c"'
    php '$s = YOOtheme\app(YOOtheme\Storage::class); foreach (["b", "c", "d", "e"] as $k) $s->del("library.lse2e-$k");'
else
    echo "SKIP E7: the shared library holds $FOREIGN item(s) from other sessions"
fi

echo "== E8 label and prune"
wp layoutsync label "$ADDED" "E2E keep" >/dev/null
check "E8 label" "$(wp layoutsync list --item=lse2e-a --format=csv | grep "^$ADDED,")" "E2E keep"
check "E8 prune" "$(wp layoutsync prune)" "Pruned"

echo "== cleanup check"
if [[ "$(config_hash)" == "$START" ]]; then
    echo "PASS config unchanged"
else
    # The sandbox is shared: another session may save the config meanwhile. Layout Sync's own
    # history must explain it with events for items this suite never touches.
    others=$(wp layoutsync list --kind=config-group --limit=200 --format=csv | awk -F, -v first="$FIRST" 'NR > 1 && $1 > first && $4 != "layoutsync_e2e" {print $4}' | sort -u | tr '\n' ' ')
    if [[ -n "$others" ]]; then
        echo "PASS config changed by other sessions only (recorded items: $others)"
    else
        echo "FAIL config changed and no foreign event explains it"; fail=1
    fi
fi

exit "$fail"
