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
- **Restore** requires the same right as the save it replays (`edit_theme_options` for theme data,
  `edit_post` for a page on WordPress).
- **Clipboard** payloads come from other sites and are untrusted. They are parsed as JSON and only
  inserted as builder nodes of known element types; elements that carry markup by design (HTML,
  code) behave exactly like a native YOOtheme copy.
- The plugin never stores, logs or diffs the YOOtheme API key.
