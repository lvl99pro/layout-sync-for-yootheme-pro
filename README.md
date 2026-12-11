# Layout Sync for YOOtheme Pro

Version history, restore and a concurrent-save guard for YOOtheme Pro: theme settings, templates,
library items and page layouts. Open source (GPL-2.0-or-later). Not affiliated with YOOtheme GmbH.

- **Spec:** [`../docs/specs/layout-sync.md`](../docs/specs/layout-sync.md)
- **Spikes:** [`../page-builder/poc/layout-sync/`](../page-builder/poc/layout-sync/README.md)
- **Status:** M0 (core + WordPress) and M1 (Joomla) done 2026-12-11. The History panel and the
  clipboard are M2.

## What it does (M0 + M1)

- **History.** Every write is split into items: settings groups, templates, library items, and
  page layouts. Each changed item gets an event (who, when, which tab, before/after). Equal
  content is stored once (sha256, gzip), so repeated values cost one small row. The API key is
  never versioned.
- **Wipe guard.** A save that empties the library or templates, or removes half or more of 4+
  items, is also recorded as one `wiped` event holding the whole map, so one restore brings it
  all back.
- **Conflict guard.** The customizer tab gets a token. A save from a tab that loaded an older
  config gets HTTP 409, with a message saying who saved and when. Reloading fixes it.
- **Restore** from WP-CLI or the Joomla console, with a preview. The current value is recorded
  first, so every restore can be undone.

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

The Joomla console cannot restore **article layouts**: YOOtheme renders the article HTML with
services that need a web application. It refuses and says so; the History panel (M2) will do it.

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

A failure while recording is logged as JSON on the PHP error log
(`{"plugin":"layoutsync","level":"ERROR","event":"record_failed",…}`) and never blocks the save.
History is kept on uninstall unless `LAYOUTSYNC_DELETE_HISTORY_ON_UNINSTALL` is `true`.

## Layout

```
modules/layoutsync/            core, plain PHP 8.1 (no WordPress): Diff, Items, History, Store,
                               ConflictGuard, WipeGuard, Retention, Restorer, YOOtheme listeners
modules/layoutsync-wordpress/  Schema, WpdbStore, WordpressTarget, Recorder, Cli, Maintenance
modules/layoutsync-joomla/     Db, JoomlaStore, JoomlaTarget, JoomlaPlatform, Recorder, Console
build/wordpress/               plugin entry file, uninstall
build/joomla/                  manifest, service provider, plugin class, SQL
tests/Unit/                    Pest (core only)
tests/e2e/                     sandbox suites (WP-CLI, browser)
```

## Checks (all local)

```
composer check                     # Pint, PHPStan level 8, Pest (34 tests)
bin/build.sh all 0.1.0-dev         # dist/layoutsync-{wordpress,joomla}-0.1.0-dev.zip
tests/e2e/wp-cli.sh                # 22 checks on the sandbox (:8080)
tests/e2e/joomla.sh                # 22 checks on the sandbox (:8090), YOOtheme routes + console (headed)
tests/e2e/ui-conflict.sh           # 11 checks, real customizer, two users (headed)
PLATFORM=joomla tests/e2e/ui-conflict.sh
opengrep scan --config p/php --config p/secrets --config p/xss --config p/owasp-top-ten \
  --exclude vendor --exclude dist modules build tests bin
```

Results on 2026-12-11 (YOOtheme 5.0.56, WordPress 7.1.5, Joomla 6.2.2, PHP 8.4):

- `composer check`: green.
- e2e WordPress: `wp-cli.sh` 22/22, `ui-conflict.sh` 11/11 (M0; an earlier note said 15, a miscount).
- e2e Joomla: `joomla.sh` 22/22, `ui-conflict.sh` 11/11.
- opengrep: 0 findings, 0 errors.
- gitleaks: no hits outside `vendor/` (known false positives in `phpstan.phar`).

**e2e notes.** The sandbox is shared, so the suites touch only their own items. While the suites
ran, other sessions saved the theme config. Layout Sync recorded those saves; `wp-cli.sh` uses
that history to tell foreign changes from its own, and `ui-conflict.sh` retries U6 only when the
history shows a save newer than its reload.

**Not covered yet:**
- the 409 message shows the time in UTC, not in the site's timezone;
- restoring a page writes the layout only, so page metadata is untouched;
- no browser test of a page restore (WordPress or Joomla); the Joomla article restore path
  (`JoomlaTarget`) runs only in the web context, which M2's panel will exercise;
- Joomla config writes that bypass the customizer;
- Joomla scheduled pruning (M3; `layoutsync:prune` works now).
