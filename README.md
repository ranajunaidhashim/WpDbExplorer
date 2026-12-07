# WordPress Database Explorer

`class.php` is a standalone database browser for an existing WordPress installation. It replaces the previous file manager.

## Install

1. Upload **only `class.php`** anywhere inside your WordPress website. You can rename it, for example to `myfile.php`.
2. Open its URL, such as `https://example.com/myfile.php` or `https://example.com/myfolder/myfolder/myfolder/myfile.php`.
3. Enter the explorer password: **`rana`**. No username, WordPress login, or database credentials are required.

No database credentials need to be entered or copied. The explorer loads WordPress, which reads `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_HOST`, and `$table_prefix` from `wp-config.php`. This also supports environment-based settings, custom ports/sockets, and a config located above the WordPress directory. It uses WordPress's existing `$wpdb` connection.

WordPress is detected beside the file or by walking up through all ancestor directories, with `/var/www/elisspa` as a fallback. For example, a file several folders beneath the website root automatically finds WordPress at the root. If WordPress is outside those directories, set `DBE_WP_ROOT` near the top of `class.php` to the directory containing **`wp-load.php`**. The path is configured in the file, never through a URL parameter.

Requires PHP 7.4+, working PHP session storage, and a working WordPress installation. No Composer packages, shell commands, separate database extension, or frontend build are required for database browsing beyond WordPress's own requirements. The explorer authenticates before loading the minimal WordPress bootstrap. Creating an administrator uses the full WordPress bootstrap so that WordPress's own user API, password hashing, and roles are available.

The password is stored as a bcrypt hash in `DBE_PASSWORD_HASH`. Authenticated sessions expire after an hour of inactivity. **Lock explorer** signs out. Writes, exports, and sign-out use session-bound CSRF tokens; row signatures are also tied to the explorer session. The file remains password protected even if you already have a WordPress login cookie.

## Use

- The sidebar lists **all tables and views in the configured database**, including tables outside the WordPress prefix.
- Select a table to browse rows, sort by a column heading, search all columns or a selected column, and page through results.
- **Add row**: choose **Value**, **NULL**, or **Database default** for each field. Omit auto-increment IDs with Database default. An empty Value is an empty string, distinct from NULL. Generated columns are read-only. Binary fields accept hexadecimal digits without a `0x` prefix.
- **Edit**: choose Value or NULL for changed fields; Keep unchanged preserves everything else. A signed row snapshot detects changes made since the row was opened.
- **Delete**: review the row and confirm its deletion. Writes require a session CSRF token and an unlocked explorer session.
- **Download CSV** exports either the entire table or all matching search results across every page, using the selected sort order. Open the UTF-8 CSV in Excel or import it into Google Sheets. This is a downloadable CSV, not a live Google Sheets connection or an XLSX workbook.
- Expand **Table structure** to inspect columns, types, defaults, and keys.
- **Terminal** runs a command in a selected working directory as the PHP server account and shows combined standard output/error and the exit code. Relative directories are resolved from the WordPress directory. Runs are limited to 15 seconds and 256 KiB of displayed output. Refreshing the result page does not repeat the command. This is a command runner, not an interactive SSH/PTY session; change the working-directory field for subsequent commands. It requires PHP's `proc_open`, `proc_get_status`, and `proc_terminate`, temporary storage, and an available OS shell. It reports an error when the hosting provider disables those functions. On Linux with `setsid` and `posix_kill`, timeout/output termination includes the process group; elsewhere termination of descendants depends on the host.
- **Create WordPress admin** creates a separate **site administrator** using a new username, an unused email, and a password you enter and confirm. It rejects existing usernames/emails instead of changing their passwords or roles. WordPress hashes the new password using its own API. After creation, sign in at your site's `wp-admin` page with the new username or email and chosen password. This creates neither a hosting-panel account nor a multisite network super administrator. Password fields are not redisplayed or included in the redirect URL.

Stored password hashes cannot be decrypted to recover the original password. Creating a separate administrator leaves the existing account intact. User creation loads the site's normal WordPress plugins and user-registration hooks; their rules can still affect account creation or login.

Editing and deleting require a primary key or a non-null unique index covering complete columns. Tables without one support browsing, inserts, and export. Views support browsing and export only. This prevents ambiguous changes to duplicate rows.

CSV exports escape spreadsheet formula prefixes. Binary values are exported as `0x` followed by hexadecimal digits; SQL NULL and empty strings both appear as blank CSV cells. Spreadsheet programs may infer types (for example, large IDs or leading zeros); import those columns as text when exact formatting matters. The exporter fetches 500 rows at a time and spools the file to server temporary storage before downloading. Temporary storage must accommodate the CSV. Concurrent database writes can affect pagination and exports; exports are not transactional backups.

Table edits use direct SQL, so WordPress hooks, validation, serialization handling, and object cache invalidation do not run for those edits. Preserve serialized values when editing WordPress options or metadata, and take a database backup before important changes. Database accounts and table constraints still determine which writes are allowed. Connection passwords are never displayed. Remove the file when it is no longer needed.

## Local checks

```powershell
php -l class.php
php tests/run.php
python tests/integration.py --php php
php tests/terminal.php
```

Helper tests cover password verification, session expiry, CSRF, renamed nested URLs, row identity, stale edits, identifier escaping, search escaping, binary/NULL/default fields, CSV formula protection, and terminal input/path validation. Integration checks run the controller with a WordPress/database fixture, including account creation and duplicate-account protection; they do not connect to a live WordPress database. The optional terminal suite executes output/exit-code checks and a bounded sleep with a one-second timeout. Native process-signal checks require a host that supports OS process termination.

# WpDbExplorer
