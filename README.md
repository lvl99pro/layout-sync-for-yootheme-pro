# Layout Sync for YOOtheme Pro

Version history, restore and a concurrent-save guard for YOOtheme Pro: theme settings, templates,
library items and page layouts. Open source (MIT). Not affiliated with or endorsed by YOOtheme GmbH; "YOOtheme" is a trademark of
its owners.

- **Spec:** [`../docs/specs/layout-sync.md`](../docs/specs/layout-sync.md)
- **Spikes:** [`../page-builder/poc/layout-sync/`](../page-builder/poc/layout-sync/README.md)
- **Status:** M0 (core + WordPress), M1 (Joomla), M2 (History panel + clipboard) and M3
  (settings, Joomla daily pruning, uninstall, release audit) done 2026-12-11. Not published.

## What it does

- **History.** Every write is split into items: settings groups, templates, library items, and
  page layouts. Each changed item gets an event (who, when, which tab, before/after). Equal
  content is stored once (sha256, gzip), so repeated values cost one small row. The API key is
  never versioned.
- **Wipe guard.** A save that empties the library or templates, or removes half or more of 4+
  items, is also recorded as one `wiped` event holding the whole map, so one restore brings it
  all back.
- **Conflict guard.** The customizer tab gets a token. A save from a tab that loaded an older
  config gets HTTP 409, with a message saying who saved and when. Reloading fixes it.
- **History panel** (customizer, Settings > History): saves grouped by write, filters (kind,
  author, date, one item), named versions, and a restore modal that previews the change
  (live → that version, element titles in the labels). After a restore it offers **Reload**, since
  the open tab still holds the old data. A recent wipe shows a banner with one-click restore.
  Rights: `edit_theme_options` (WordPress) or `core.edit` on `com_templates` (Joomla); page
  events (listing, preview, naming, restore) also need the right to edit that page/article.
  Config keys named like credentials (`mailchimp_api`, `*_token`, `*_secret`…) are never kept.
- **Restore** from the panel, WP-CLI or the Joomla console. The current value is recorded first,
  so every restore can be undone.
- **Clipboard** between pages and sites: hover a section, row, column or element in the builder
  and press Ctrl/Cmd+C; hover the target and press Ctrl/Cmd+V. Or paste an element through the
  **Clipboard** tab of the builder's "add element" modal. Media paths become absolute source URLs
  on copy and relative again on the same site; unknown element types are refused, a newer
  YOOtheme asks first, dynamic-content bindings are flagged. The pasted JSON is treated as
  untrusted: strict parsing, known keys only, bounded size and depth. A pasted `html`/`code`
  element carries its markup, exactly like a native copy. If YOOtheme changes the builder's
  internals, the clipboard turns itself off with one console warning.

```
wp layoutsync list [--kind=page] [--item=<id>] [--limit=20]
wp layoutsync show <event> [--before]       # what a restore would change
wp layoutsync restore <event> [--before]    # --before: e.g. bring back a deleted item
wp layoutsync label <event> "Before the redesign"   # never pruned
wp layoutsync prune                         # also daily: keep 50 per item + 90 days
```

Run WP-CLI with `--user=<admin>`: restores are permission-checked and attributed.

Joomla, same verbs (the console is trusted like a shell; restores are recorded as `console`):

```
php cli/joomla.php layoutsync:list [--kind=page] [--item=<style>:<group>|<id>] [--limit=20] [--format=csv]
php cli/joomla.php layoutsync:show <event> [--before]
php cli/joomla.php layoutsync:restore <event> [--before]
php cli/joomla.php layoutsync:label <event> "Before the redesign"
php cli/joomla.php layoutsync:prune
```

## Settings

Customizer → Settings → History → **Layout Sync settings** (on Joomla also in the plugin
manager). Changing them needs the right to manage the plugin: `manage_options` (WordPress) or
`core.edit` on `com_plugins` (Joomla); other customizer users see them read-only.

| Setting | Default | Notes |
|---|---|---|
| Keep per item | 50 | 5–1000; named versions are never pruned |
| Keep days | 90 | 1–3650; events newer than this are kept even past the count |
| Clipboard | on | off removes the gestures and the Clipboard tab (after a reload) |
| Conflict guard | on | off for single-editor sites that dislike reloads (after a reload) |
| Delete history on uninstall | off | otherwise the tables stay for a reinstall |

Stored in the plugin's own option `layoutsync_settings` (WordPress) or the plugin params (Joomla),
never in the theme config they protect. Out-of-range values are clamped by the server.

Pruning runs once a day: WP-Cron on WordPress; on Joomla at the end of the first request after
24 hours (`onAfterRespond`, lowest priority, after the response is sent), so no task scheduler
setup is needed. The CLI `prune` uses the same settings.

The Joomla console cannot restore **article layouts**: YOOtheme renders the article HTML with
services that need a web application. It refuses and says so; use the History panel.

## How (WordPress hooks)

| Data | Hook | Notes |
|---|---|---|
| Templates, library (option `yootheme`) | `pre_update_option_yootheme` | YOOtheme writes it at `shutdown` |
| Theme config (theme_mod `config`) | `pre_set_theme_mod_config` | runs after every `config.save` filter, so the values are final; also catches writes that bypass the customizer |
| Page layouts | `post_updated` | one call per save for the builder, the editors, REST and WP-CLI (measured); revisions are skipped |
| Guard | YOOtheme `customizer.init` (token), `config.save` at +100 (check) | the token is stripped before storing |

## How (Joomla)

| Data | Hook | Notes |
|---|---|---|
| Templates, library (`#__extensions.custom_data` of `plg_system_yootheme`) | YOOtheme `Storage` extended; compared at `onAfterRespond` HIGH | YOOtheme writes it at `onAfterRespond` NORMAL |
| Theme config (`#__template_styles.params.config`) | `config.save` at −1000 | items are `<styleId>:<group>`; writes that bypass the customizer are **not** captured |
| Article layouts | `onContentBeforeSave` / `onContentAfterSave` | builder and admin editor (measured) |
| Guard | same core listeners as WordPress | last writer per style in `#__layoutsync_state` |

Install or upgrade with the package from `bin/build.sh joomla`. Tables come from the install SQL
and, on upgrades, from `sql/updates/mysql/`. The plugin files must be writable by the web user,
or Joomla aborts the upgrade halfway.

Joomla: MySQL or MariaDB only (the install SQL and two queries are MySQL-specific; PostgreSQL is
not supported).

A failure while recording is logged as JSON on the PHP error log
(`{"plugin":"layoutsync","level":"ERROR","event":"record_failed",…}`) and never blocks the save.
History is kept on uninstall unless the "Delete history on uninstall" setting is on (or, on
WordPress, `LAYOUTSYNC_DELETE_HISTORY_ON_UNINSTALL` is `true`). The settings themselves are always
removed on uninstall.

## Release audit

Layout Sync relies on YOOtheme internals that are not a public API (the builder's Vue components
and event bus, the save hooks, the Joomla package list the console boots). Before saying a new
YOOtheme version is supported, run `bin/audit <zip or unpacked theme>`: it greps YOOtheme's own
files for each marker and exits 1 naming what changed and which feature to re-check. It runs no
YOOtheme code. YOOtheme 5.0.56: all 12 (WordPress) / 13 (Joomla) markers pass.

## Layout

```
modules/layoutsync/            core, plain PHP 8.3 (no WordPress): Diff, Items, History, Store,
                               ConflictGuard, WipeGuard, Retention, Restorer, YOOtheme listeners,
                               Http/HistoryController (panel routes), assets/panel.js, clipboard.js
modules/layoutsync-wordpress/  Schema, WpdbStore, WordpressTarget, Recorder, Cli, Maintenance
modules/layoutsync-joomla/     Db, JoomlaStore, JoomlaTarget, JoomlaPlatform, Recorder, Console,
                               Maintenance (daily prune)
build/wordpress/               plugin entry file, uninstall
build/joomla/                  manifest, service provider, plugin class, install script, SQL
bin/build.sh, bin/audit        packages; release audit of a YOOtheme version
tests/Unit/                    Pest (core only)
tests/e2e/                     sandbox suites (WP-CLI, browser)
```

## Checks (all local)

```
composer check                     # Pint, PHPStan level 8, Pest (52 tests), node --test (10 JS tests)
bin/audit yootheme_wp_5.0.56.zip   # does this YOOtheme still have what Layout Sync relies on?
bin/build.sh all 0.1.0             # dist/layoutsync-{wordpress,joomla}-0.1.0.zip + SHA256SUMS;
                                   # reproducible: same commit, same bytes (times from the commit)
act -j check                       # the GitHub CI job, locally (static checks, unit tests, build)
pre-commit run --all-files         # gitleaks
tests/e2e/wp-cli.sh                # 22 checks on the sandbox (:8080)
tests/e2e/joomla.sh                # 22 checks on the sandbox (:8090), YOOtheme routes + console (headed)
tests/e2e/ui-conflict.sh           # 11 checks, real customizer, two users (headed)
PLATFORM=joomla tests/e2e/ui-conflict.sh
tests/e2e/ui-panel.sh              # 29 checks, History panel + settings (headed); PLATFORM=joomla too
tests/e2e/ui-clipboard.sh          # 26 checks, copy on WP, paste on WP and Joomla (headed)
BROWSER=firefox tests/e2e/ui-panel.sh   # UI suites default to Chrome; needs Playwright's Firefox
opengrep scan --config p/php --config p/secrets --config p/xss --config p/owasp-top-ten \
  --exclude vendor --exclude dist modules build tests bin
```

Results on 2026-12-11 (YOOtheme 5.0.56, WordPress 7.1.5, Joomla 6.2.2, PHP 8.4):

- `composer check`: green (46 tests).
- `bin/audit` on the 5.0.56 zips: all markers pass (WordPress 12, Joomla 13).
- e2e WordPress: `wp-cli.sh` 22/22, `ui-conflict.sh` 11/11 (M0's note said 15, a miscount),
  `ui-panel.sh` 29/29.
- e2e Joomla: `joomla.sh` 22/22, `ui-conflict.sh` 11/11, `ui-panel.sh` 29/29.
- `ui-clipboard.sh` (both sites): 26/26.
- opengrep: 0 findings, 0 errors, 70 files (PHP, JS, shell).
- gitleaks: no hits outside `vendor/` (known false positives in `phpstan.phar`).

CI (`.github/workflows/ci.yml`) runs the static checks, unit tests and the build; the e2e suites
need YOOtheme Pro (commercial) and stay local. Actions are pinned by SHA; Dependabot updates wait
7 days after a release.

**e2e notes.** The sandbox is shared, so the suites touch only their own items. While the suites
ran, other sessions saved the theme config (M3: the first run of `wp-cli.sh` and both
`ui-conflict.sh` failed while two other sessions saved every few seconds, the guard refusing
their stale tabs as designed; re-run in a quiet window, all green). Layout Sync recorded those saves; `wp-cli.sh` uses
that history to tell foreign changes from its own, and `ui-conflict.sh` retries U6 only when the
history shows a save newer than its reload.

**Not covered yet:**
- the 409 message shows the time in UTC, not in the site's timezone;
- restoring a page writes the layout only, so page metadata is untouched;
- Joomla config writes that bypass the customizer;
- clipboard from Joomla to WordPress (WP → WP and WP → Joomla are tested), a render check of
  the pasted page on the front end, and Firefox: the UI suites take `BROWSER=firefox`, but the
  Playwright Firefox build that playwright-cli pins is not installed here, so they ran on Chrome only;
- uninstall with "delete history" is checked by PHPStan only, not run on the sandbox (it is shared);
- the panel's strings are English only (they go through YOOtheme's `$t`, but no translations yet);
- pasting a section or row through the "add element" modal (only elements; sections and rows
  paste with the hover gesture).
