# Layout Sync for YOOtheme Pro

Version history, restore and a concurrent-save guard for YOOtheme Pro: theme settings, templates,
library items and page layouts. Open source (GPL-2.0-or-later). Not affiliated with YOOtheme GmbH.

- **Spec:** [`../docs/specs/layout-sync.md`](../docs/specs/layout-sync.md)
- **Spikes:** [`../page-builder/poc/layout-sync/`](../page-builder/poc/layout-sync/README.md)
- **Status:** M0 (core + WordPress) done 2026-12-11. Joomla is M1; the History panel and the
  clipboard are M2.

## What it does (M0, WordPress)

- **History.** Every write is split into items: settings groups, templates, library items, and
  page layouts. Each changed item gets an event (who, when, which tab, before/after). Equal
  content is stored once (sha256, gzip), so repeated values cost one small row. The API key is
  never versioned.
- **Wipe guard.** A save that empties the library or templates, or removes half or more of 4+
  items, is also recorded as one `wiped` event holding the whole map, so one restore brings it
  all back.
- **Conflict guard.** The customizer tab gets a token. A save from a tab that loaded an older
  config gets HTTP 409, with a message saying who saved and when. Reloading fixes it.
- **Restore** from WP-CLI, with a preview. The current value is recorded first, so every restore
  can be undone.

```
wp layoutsync list [--kind=page] [--item=<id>] [--limit=20]
wp layoutsync show <event> [--before]       # what a restore would change
wp layoutsync restore <event> [--before]    # --before: e.g. bring back a deleted item
wp layoutsync label <event> "Before the redesign"   # never pruned
wp layoutsync prune                         # also daily: keep 50 per item + 90 days
```

Run WP-CLI with `--user=<admin>`: restores are permission-checked and attributed.

## How (WordPress hooks)

| Data | Hook | Notes |
|---|---|---|
| Templates, library (option `yootheme`) | `pre_update_option_yootheme` | YOOtheme writes it at `shutdown` |
| Theme config (theme_mod `config`) | `pre_set_theme_mod_config` | runs after every `config.save` filter, so the values are final; also catches writes that bypass the customizer |
| Page layouts | `post_updated` | one call per save for the builder, the editors, REST and WP-CLI (measured); revisions are skipped |
| Guard | YOOtheme `customizer.init` (token), `config.save` at +100 (check) | the token is stripped before storing |

A failure while recording is logged as JSON on the PHP error log
(`{"plugin":"layoutsync","level":"ERROR","event":"record_failed",…}`) and never blocks the save.
History is kept on uninstall unless `LAYOUTSYNC_DELETE_HISTORY_ON_UNINSTALL` is `true`.

## Layout

```
modules/layoutsync/            core, plain PHP 8.1 (no WordPress): Diff, Items, History, Store,
                               ConflictGuard, WipeGuard, Retention, Restorer, YOOtheme listeners
modules/layoutsync-wordpress/  Schema, WpdbStore, WordpressTarget, Recorder, Cli, Maintenance
build/wordpress/               plugin entry file, uninstall
tests/Unit/                    Pest (core only)
tests/e2e/                     sandbox suites (WP-CLI, browser)
```

## Checks (all local)

```
composer check                     # Pint, PHPStan level 8, Pest (34 tests)
bin/build.sh wordpress 0.1.0-dev   # dist/layoutsync-wordpress-0.1.0-dev.zip
tests/e2e/wp-cli.sh                # 22 checks on the sandbox (:8080)
tests/e2e/ui-conflict.sh           # 15 checks, real customizer, two users (headed)
opengrep scan --config p/php --config p/secrets --config p/xss --config p/owasp-top-ten \
  --exclude vendor --exclude dist modules build tests bin
```

Results on 2026-12-11 (YOOtheme 5.0.56, WordPress 7.1.5, PHP 8.4):

- `composer check`: green.
- e2e: 22/22 and 15/15.
- opengrep: 0 findings, 0 errors.
- gitleaks: no hits outside `vendor/` (known false positives in `phpstan.phar`).

**e2e notes.** The sandbox is shared, so the suites touch only their own items. While the suites
ran, other sessions saved the theme config. Layout Sync recorded those saves, and `wp-cli.sh`
uses that history to tell foreign changes from its own.

**Not covered yet:**
- the 409 message shows the time in UTC, not in the site's timezone;
- restoring a page writes the layout only, so page metadata is untouched;
- no browser test of a page restore;
- the Joomla adapter (M1).
