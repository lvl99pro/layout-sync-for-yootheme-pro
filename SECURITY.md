# Security policy

Please report vulnerabilities **privately**, never in a public issue.

- Once the repository is published, use its private vulnerability reporting: "Security" tab, then
  "Report a vulnerability".
- Include the affected version, the CMS (WordPress / Joomla), the YOOtheme Pro version, and the
  steps to reproduce.

You will get an acknowledgement within 7 days. Fixes are released as patch versions and credited
unless you ask otherwise.

## Scope notes

- **History content** is written only by server-side save hooks. No route accepts stored content
  from the browser; a report that a user can plant or read history they have no right to is in scope.
- **Viewing the history** requires `edit_theme_options` (WordPress) or `core.edit` on
  `com_templates` (Joomla), checked again by every route. Page events (list, preview, naming)
  also need the right to edit that page.
- **Changing the settings or removing a version's name** requires `manage_options` (WordPress) or
  `core.edit` on `com_plugins` (Joomla).
- **Restore** requires the same right as the save it replays (`edit_theme_options` /
  `core.edit` on `com_templates` for theme data; for a page, `edit_post` on WordPress and
  `core.edit`, or `core.edit.own` as the article's author, on Joomla).
- **Settings** are clamped server-side; turning the conflict guard off is an admin decision and
  only removes the stale-tab check, never a permission check.
- **Clipboard** payloads come from other sites and are untrusted. They are parsed as JSON and only
  inserted as builder nodes of known element types; elements that carry markup by design (HTML,
  code) behave exactly like a native YOOtheme copy. Text from a payload shown in a notification or
  dialog is HTML-escaped (UIkit renders those as HTML).
- The plugin never stores, logs or diffs the YOOtheme API key or config keys named like
  credentials (`*_api`, `*apikey`, `*_token`, `*_secret`, `*_password`).

## Security fixes

- 0.2.0: clipboard XSS through a pasted node name or version (0.1.0); Joomla page history
  readable with template rights only; third-party API keys kept in the history.
