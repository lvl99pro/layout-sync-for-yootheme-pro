#!/usr/bin/env bash
# shellcheck disable=SC2016  # PHP code in single quotes is intentional
# Browser e2e of the conflict guard in the real YOOtheme customizer, two users.
# PLATFORM=wordpress (default, :8080) or PLATFORM=joomla (:8090, template style 13).
# admin and a temporary administrator `editor2` each add a disabled custom script titled "LS …";
# the stale tab must get the 409. Cleanup removes only those "LS …" scripts and editor2.
# Needs: page-builder sandbox, Layout Sync active, playwright-cli (headed, page-builder/.playwright).
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
PB="$(cd "$HERE/../../../page-builder" && pwd)"
PW="${PW:-$HOME/.claude/node_modules/.bin/playwright-cli}"
PLATFORM="${PLATFORM:-wordpress}"
if [[ "$PLATFORM" == joomla ]]; then
  SITE="http://localhost:8090"
  LOGIN="$SITE/administrator/index.php"
  CUSTOMIZER="$LOGIN?option=com_ajax&p=customizer&templateStyle=13&format=html"
  USER_FIELD='textbox "Username"'
else
  SITE="http://localhost:8080"
  LOGIN="$SITE/wp-login.php"
  CUSTOMIZER="$SITE/wp-admin/admin-ajax.php?action=yootheme&yootheme=customizer"
  USER_FIELD='textbox "Username or Email Address"'
fi
PASS_B="lse2e-editor2-$RANDOM$RANDOM"
A=lse2e-a-$PLATFORM
B=lse2e-b-$PLATFORM
fail=0
check() { if [[ "$2" == *"$3"* ]]; then echo "PASS $1"; else echo "FAIL $1: got [$2], want [$3]"; fail=1; fi; }
lacks() { if [[ "$2" != *"$3"* ]]; then echo "PASS $1"; else echo "FAIL $1: [$2] contains [$3]"; fail=1; fi; }

cd "$PB"

wp() { (cd sandbox && docker compose run --rm -T wp-cli wp --user=admin "$@" 2>/dev/null); }
joomla() { docker exec -u www-data yootheme-lab-joomla-1 php /var/www/html/cli/joomla.php "$@" 2>&1; }
jsql() { docker exec yootheme-lab-joomla-db-1 mariadb -uapp -papp-local joomla -N -e "$1"; }
pw() { "$PW" -s="$1" "${@:2}" >/dev/null 2>&1 || true; }
ref() { local snap; snap="$("$PW" -s="$1" snapshot 2>/dev/null || true)"; grep -m1 -E "$2" <<<"$snap" | grep -oE 'ref=[a-z0-9]+' | cut -d= -f2 || true; }
click() { local r; r="$(ref "$1" "$2")"; [[ -n "$r" ]] || { echo "  ! $1: no element for $2"; return 1; }; pw "$1" click "$r"; }
notice() {
  "$PW" -s="$1" eval '[...document.querySelectorAll(".uk-notification-message")].map(e => e.innerText.trim()).join(" || ") || "no notification"' 2>/dev/null | sed -n 2p
  pw "$1" eval 'document.querySelectorAll(".uk-notification-message").forEach(e => e.remove())'
}
scripts() {
  if [[ "$PLATFORM" == joomla ]]; then
    docker exec yootheme-lab-joomla-db-1 mariadb -uapp -papp-local joomla -N -e \
      "SELECT JSON_EXTRACT(JSON_UNQUOTE(JSON_EXTRACT(params, '\$.config')), '\$.scripts[*].service_title', '\$.scripts[*].type') FROM joom_template_styles WHERE id = 13"
  else
    wp eval '$c = json_decode((string) get_theme_mod("config"), true); echo implode(" | ", array_map(fn($s) => $s["service_title"] ?? $s["type"], $c["scripts"] ?? [])), "\n";'
  fi
}

last_event_id() {
  if [[ "$PLATFORM" == joomla ]]; then
    joomla layoutsync:list --limit=1 --format=csv | sed -n 2p | cut -d, -f1
  else
    wp layoutsync list --limit=1 --format=csv | sed -n 2p | cut -d, -f1
  fi
}

open_customizer() {   # session user pass
  pw "$1" goto "$LOGIN"
  pw "$1" dialog-accept                       # "leave page with unsaved changes?" from a previous run
  if [[ -n "$(ref "$1" "$USER_FIELD")" ]]; then
    if [[ "$PLATFORM" == joomla ]]; then
      pw "$1" fill '#mod-login-username' "$2"; pw "$1" fill '#mod-login-password' "$3"; pw "$1" click '#btn-login-submit'
    else
      pw "$1" fill '#user_login' "$2"; pw "$1" fill '#user_pass' "$3"; pw "$1" click '#wp-submit'
    fi
    sleep 2
  fi
  pw "$1" goto "$CUSTOMIZER"
  local i
  for i in $(seq 1 20); do
    pw "$1" dialog-accept                      # the unsaved-changes prompt can show up late
    [[ -n "$(ref "$1" 'link "Settings"')" ]] && return 0
    [[ $((i % 6)) -eq 0 ]] && pw "$1" goto "$CUSTOMIZER"   # a late login redirect can win the race
    sleep 1
  done
  echo "  ! $1: customizer did not load"; return 1
}

add_script() {        # session title — Settings > Scripts > Add Script > Custom Script, disabled, Save
  click "$1" 'link "Settings"'; click "$1" 'link "Scripts"'
  click "$1" 'button "Add Script"'; click "$1" 'link "Custom Script"'
  pw "$1" fill "$(ref "$1" 'textbox "Title"')" "$2"
  pw "$1" check "$(ref "$1" 'checkbox "Disable script"')"
  click "$1" 'button "Save"'
  sleep 2
  LAST_NOTICE="$(notice "$1")"; echo "  $1 save: $LAST_NOTICE"
}

edit_title_and_save() {   # session title — still on the script editor from add_script
  pw "$1" fill "$(ref "$1" 'textbox "Title"')" "$2"
  click "$1" 'button "Save"'
  sleep 2
  LAST_NOTICE="$(notice "$1")"; echo "  $1 save: $LAST_NOTICE"
}

user_delete() {
  if [[ "$PLATFORM" == joomla ]]; then
    [[ -z "$(jsql "SELECT id FROM joom_users WHERE username = 'editor2'")" ]] || joomla user:delete --username=editor2 -n >/dev/null
  else
    ! wp user get editor2 --field=ID >/dev/null 2>&1 || wp user delete editor2 --yes >/dev/null
  fi
}
user_delete
if [[ "$PLATFORM" == joomla ]]; then
  joomla user:add --username=editor2 --name=editor2 --password="$PASS_B" --email=editor2@example.test --usergroup="Super Users" -n >/dev/null
  # A first admin login autostarts a guided tour that covers the customizer link.
  jsql "UPDATE joom_users SET params = '{\"allowTourAutoStart\":\"0\"}' WHERE username = 'editor2'"
else
  wp user create editor2 editor2@example.test --role=administrator --user_pass="$PASS_B" >/dev/null
fi

# shellcheck disable=SC2329  # invoked by the EXIT trap
cleanup() {
  if [[ "$PLATFORM" == joomla ]]; then
    docker cp "$HERE/joomla-scripts.php" yootheme-lab-joomla-1:/tmp/lse2e-scripts.php \
      && docker exec yootheme-lab-joomla-1 sh -c 'php /tmp/lse2e-scripts.php; rm -f /tmp/lse2e-scripts.php' >/dev/null || true
  else
    wp eval '$c = json_decode((string) get_theme_mod("config"), true);
      $before = count($c["scripts"] ?? []);
      $c["scripts"] = array_values(array_filter($c["scripts"] ?? [], fn($s) => !str_starts_with((string) ($s["service_title"] ?? ""), "LS ")));
      if (count($c["scripts"]) !== $before) set_theme_mod("config", json_encode($c, JSON_UNESCAPED_SLASHES));' || true
  fi
  user_delete || true
  for s in "$A" "$B"; do "$PW" -s="$s" close >/dev/null 2>&1 || true; done
}
trap cleanup EXIT

for s in "$A" "$B"; do "$PW" -s="$s" open --headed "$LOGIN" >/dev/null 2>&1 || true; done

echo "== U1 both users open the customizer"
open_customizer "$A" admin yootheme-local-123
open_customizer "$B" editor2 "$PASS_B"

echo "== U2 editor2 saves"
add_script "$B" "LS editor2 script"
lacks "U2 saved" "$LAST_NOTICE" "failed"
check "U2 stored" "$(scripts)" "LS editor2 script"

echo "== U3 editor2 saves again from the same tab"
edit_title_and_save "$B" "LS editor2 script v2"
lacks "U3 saved" "$LAST_NOTICE" "failed"

echo "== U4 admin saves from the stale tab"
add_script "$A" "LS admin stale"
check "U4 refused (409)" "$LAST_NOTICE" "saved the theme settings at"
check "U4 names editor2" "$LAST_NOTICE" "editor2"
lacks "U4 not stored" "$(scripts)" "LS admin stale"

echo "== U5 a second admin tab does not unlock the stale one"
"$PW" -s="$A" tab-new "$CUSTOMIZER" >/dev/null 2>&1; sleep 3
"$PW" -s="$A" tab-select 0 >/dev/null 2>&1
edit_title_and_save "$A" "LS admin stale retry"
check "U5 still refused" "$LAST_NOTICE" "saved the theme settings at"
"$PW" -s="$A" tab-close 1 >/dev/null 2>&1 || true

echo "== U6 admin reloads and saves"
# The sandbox is shared: another session may save the config between the reload and the save.
# That 409 is correct, so retry, but only when the history shows a save newer than the reload.
for attempt in 1 2 3; do
  BEFORE_RELOAD="$(last_event_id)"
  open_customizer "$A" admin yootheme-local-123
  add_script "$A" "LS admin fresh"
  [[ "$LAST_NOTICE" == *failed* && "$(last_event_id)" -gt "$BEFORE_RELOAD" && $attempt -lt 3 ]] || break
  echo "  another session saved the config meanwhile (events after #$BEFORE_RELOAD); retrying"
done
lacks "U6 saved" "$LAST_NOTICE" "failed"
S6="$(scripts)"
check "U6 admin script stored" "$S6" "LS admin fresh"
check "U6 editor2 script kept" "$S6" "LS editor2 script v2"

echo "== U7 history recorded who changed the scripts group"
if [[ "$PLATFORM" == joomla ]]; then
  check "U7 events" "$(joomla layoutsync:list --item=13:scripts --limit=3 --format=csv | cut -d, -f7 | tr '\n' ' ')" "Admin editor2"
else
  check "U7 events" "$(wp layoutsync list --item=scripts --limit=3 --format=csv | cut -d, -f7 | tr '\n' ' ')" "admin editor2"
fi

exit "$fail"
