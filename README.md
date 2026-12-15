# AJAX Snippets

Quickly run and test PHP snippets in the WordPress admin, with a batch mode for bulk operations.

## Requirements

- WordPress >= 6.6
- PHP >= 7.0

## Installation

1. Upload the plugin to `wp-content/plugins/ajax-snippets`.
2. Activate it in the WordPress admin.

## GitHub updates

The plugin uses `plugin-update-checker`. Hiding (see below) does not touch
updates: a new release still shows on Dashboard → Updates and installs normally.

## Visibility

The plugin is hidden by default: no admin menu and no row on the Plugins screen.
It keeps running (AJAX, MCP, cron) — it is only invisible in wp-admin. Reveal it
with `AJAX_SNIPPETS_REVEAL` in `wp-config.php`:

```php
define('AJAX_SNIPPETS_REVEAL', true);   // visible to everyone who can see it
define('AJAX_SNIPPETS_REVEAL', 5);      // visible only to user ID 5
define('AJAX_SNIPPETS_REVEAL', [1, 5]); // ... or to any of those user IDs
define('AJAX_SNIPPETS_REVEAL', '1,5');  // same, as a CSV string
```

`true` means "any user", `1` means "user ID 1". Capability checks
(`manage_options`) still apply on top of this.

Without wp-config access, a logged-in administrator can reveal the plugin
temporarily by following a link:

- `/wp-admin/?ajax_snippets_reveal=1` — show it (list + menu) for ~3 hours.
- `/wp-admin/?ajax_snippets_reveal=0` — hide it again.

This is a per-administrator UI preference: both arming and reading the reveal
cookie require `manage_options`, so the link and the cookie do nothing for
anyone who cannot already open wp-admin — it is not an access bypass.

## Usage

When revealed, the admin menu adds three pages:

- **Ajax Snippets** - single snippets.
- **Batch Runner** - process multiple items in batches.
- **MCP** - status and settings of the MCP integration.

## Batch mode

- **Fetch data**: code must return an array of items.
- **Batch operations**: executed for each item.
- **Items / AJAX**: how many items per request.
- **Pause/Resume**: pause and continue after a page refresh.

## Read-only runs (MCP)

`POST /wp-json/ajax-snippets/v1/execute-read-only` runs a snippet like
`/execute`, but inside a MySQL transaction that is always rolled back
(`includes/mcp/read-only.php`). For the duration of the run, statements that
would commit (DDL, `COMMIT`, `LOCK TABLES`, `SET autocommit`, `INTO OUTFILE`)
are refused, `wp_mail()` sends nothing, outgoing WP HTTP requests fail,
`WP_Filesystem` cannot write and the object cache is a throwaway in-memory one.
Tables that are not InnoDB (MyISAM, MEMORY) ignore the rollback: they can be
read, and any other statement that names one is refused. A write on a database
connection other than the transaction's (after a reconnect) is refused.

PHP's own I/O (`includes/mcp/read-only-io.php`), for all code the run reaches:
`file://` can read but not write, create, rename or delete; the http, https,
ftp and data stream wrappers are off; curl is pointed at a dead local proxy
through the environment. Before the run the snippet's own source is checked and
refused if it calls what the runtime cannot stop: processes (`exec`, backticks),
sockets, `mail()`, curl, other database connections or `$wpdb->dbh`, stream
wrapper and ini changes, hook removal, `eval`, and functions called by a name
computed at runtime. The REST route keeps all of this on after the rollback
until the request ends, so shutdown hooks and deferred emails write and send
nothing; only the audit row and its cron event get through.

Not covered: a trigger on an InnoDB table that writes into a non-InnoDB one,
code that sets `CURLOPT_PROXY` itself or a host without `putenv()`, a
callback-taking builtin given a name assembled at runtime, a plugin's own
Redis/Memcached client, and object cache drop-ins that bypass
`$wp_object_cache`. It is for diagnosis, not a sandbox.

Check against a throwaway install: `php tests/read-only-check.php /path/to/wordpress`.

## Local storage

Editor contents are stored in the browser `localStorage`.

## Translations

The default UI is English. Polish translations live in `languages/ajax-snippets-pl_PL.po`.

## Structure

```
ajax-snippets.php
includes/
  assets.php
  ajax-handlers.php
  admin-menu.php
  visibility.php
  updater.php
  snippet-templates.php
admin/
  admin-page.php
  batch-page.php
assets/
  css/
  js/
```

## Security

The plugin executes PHP via `eval` and is intended for administrators only.

## License

This plugin is licensed under the GPL-2.0-or-later. See
https://www.gnu.org/licenses/gpl-2.0.html for the full license text.
