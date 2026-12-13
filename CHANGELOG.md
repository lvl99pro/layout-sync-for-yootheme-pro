# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.2.0] - 2026-12-13

Security release: update from 0.1.0. Tested with YOOtheme Pro 5.0.56, WordPress 7.1.5 and
Joomla 6.2.2 on PHP 8.4 (browser suites on Chrome only).

### Security

- **Clipboard: pasted text could run script in the customizer (XSS).** A copy shared by someone
  else could carry HTML in a node name or in its YOOtheme version, and UIkit showed it as HTML in
  the "Pasted" / "Copied" notifications and in the "newer YOOtheme" dialog. Every message is now
  escaped, the version must look like a version, and the source must be an http(s) URL.
  Affects 0.1.0; update before pasting copies from sites you do not control.
- **Joomla: page history needs the right to edit that article.** Template rights alone let a
  user list article titles and preview article content they cannot otherwise access. The list,
  the preview and naming now check the same right as restoring the article (`core.edit`, or
  `core.edit.own` for the author). WordPress pages use `edit_post`.
- **Credentials are no longer kept in the history.** Config keys named like secrets
  (`mailchimp_api`, `cmonitor_api`, `*_token`, `*_secret`, `*_password`…) are not versioned, and
  the next daily prune (or `prune` from the CLI) deletes those already recorded, named versions
  included.
- **Settings need the right to manage the plugin:** `manage_options` on WordPress, `core.edit`
  on `com_plugins` on Joomla (the same right as the plugin manager). Removing a version's name
  needs it too, since that lets the version be pruned. Other users see the settings read-only.

### Fixed

- Restoring a page to a version that had no builder layout is refused: only the layout is in the
  history, so the restore would have emptied the page.
- Joomla: if the conflict guard's own table cannot be read or written, saves go through and the
  error is logged, instead of every customizer save failing.
- Writes back to the theme config, templates, library and pages stop with an error if the data
  cannot be encoded, instead of writing an empty value.
- Clipboard: a paste that fails because YOOtheme's builder changed turns the clipboard off with a
  message, instead of failing silently on every paste. Element items paste only into their own
  element type (`list_item` into `list`). Blocked browser storage no longer throws on every
  pointer move.

### Changed

- **Requires PHP 8.3 or newer** (was 8.1). PHP 8.1 is out of support and 8.2 ends on 2026-12-31. WordPress refuses to activate the plugin on older PHP (`Requires PHP`); on Joomla the installer now refuses to install or update it there.
- **Author:** Lucas C.S. (https://github.com/lucascouts) in the WordPress plugin header and the
  Joomla manifest, which showed no author before.

## [0.1.0] - 2026-12-11

First release, for YOOtheme Pro 5.0.x on WordPress and Joomla (PHP 8.1+). Licensed MIT. Below
1.0, a minor version may still change stored data; the changelog will say so.

Tested with YOOtheme Pro 5.0.56, WordPress 7.1.5 and Joomla 6.2.2 on PHP 8.4 (browser suites on
Chrome only).

### Added

- **History** of every YOOtheme write, split into items: settings groups, templates, library
  items and page/article layouts. Each change records who, when, which tab, before and after.
  Equal content is stored once (sha256, gzip). The YOOtheme API key is never versioned.
- **Wipe guard:** a save that empties the library or templates, or removes half or more of 4+
  items, is also recorded as one `wiped` event, so one restore brings everything back.
- **Conflict guard:** a save from a customizer tab that loaded older settings is refused
  (HTTP 409) with who saved and when; reloading fixes it.
- **History panel** in the customizer (Settings › History): saves grouped by write, filters,
  named versions, a restore preview, a Reload prompt after a restore and a banner for a recent
  wipe.
- **Restore** from the panel, WP-CLI (`wp layoutsync …`) or the Joomla console
  (`layoutsync:…`). The current value is recorded first, so every restore can be undone. The
  Joomla console refuses article layouts (they need a web request); the panel restores them.
- **Clipboard** between pages and sites: Ctrl/Cmd+C / Ctrl/Cmd+V on a hovered node, or the
  Clipboard tab of the "add element" modal. Pasted JSON is parsed strictly and treated as
  untrusted; media paths are rewritten for the target site. Turns itself off if YOOtheme's
  builder internals change.
- **Settings:** retention (count and days), clipboard and conflict guard on/off, delete history
  on uninstall. In the panel; on Joomla also in the plugin manager.
- **Retention:** keep the latest 50 events per item and everything from the last 90 days; named
  versions are kept forever. Runs daily (WP-Cron; on Joomla after the first request each day)
  and from the CLI.
- **Uninstall** keeps the history unless "delete history on uninstall" is on.
- **`bin/audit`:** checks a YOOtheme release for the internals Layout Sync relies on.
