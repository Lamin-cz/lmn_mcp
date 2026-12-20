# LMN MCP connector (`lmn_mcp`)

[Čeština](README.md) | **English**

A PrestaShop module that gives an AI assistant (Claude Code and other MCP clients) **read-only** access to the shop for a limited time: queries against the live database, logs, modules, hooks, overrides and cache clearing. Optionally the assistant can propose a data change or a new module version, which is carried out only after you approve it in the back office.

It speaks the standard **MCP (Model Context Protocol)** over HTTP, so a single `claude mcp add` command in Claude Code is enough to make the tools available.

## Compatibility

| | Tested |
|---|---|
| PrestaShop 1.7.8 (PHP 7.4, MariaDB 10.6) | ✅ installation, all tools, back office, Claude Code client |
| PrestaShop 8.1 (PHP 8.1) | ✅ installation, all tools |
| PrestaShop 9.0.3 (PHP 8.4) | ✅ installation, all tools, back office |
| MySQL 8.0 | ✅ the read-only session blocks INSERT/UPDATE/DELETE and DDL |

- Requires at least **PHP 7.1**; `ps_versions_compliancy` starts at 1.7.0.0.
- No Composer and no dependencies: a legacy front controller and `getContent()` work in every version from 1.7 to 9.
- The endpoint works with and without friendly URLs.
- Works on shared hosting: it needs no shell and no `mysqldump`, and when the host drops the `Authorization` header, `X-Lmn-Token` is used instead.

## Installation

1. Upload the `lmn_mcp` folder to `modules/` (or the ZIP via the Module Manager) and install the module.
2. **Modules → LMN MCP connector → Configure → Activate.**
3. Copy the token (it is shown only once) and connect the client. The token does not change on activation or deactivation, so you set up the client only once. Create a new one by hand with **Generate new token**.

```bash
claude mcp add --transport http lmn-myshop-com "https://myshop.com/module/lmn_mcp/api" --header "X-Lmn-Token: lmn_…"
```

Alternatively, put a `.mcp.json` in the project repository. The token is read from an environment variable, so the file can be committed:

```json
{"mcpServers":{"lmn-myshop-com":{"type":"http","url":"https://myshop.com/module/lmn_mcp/api","headers":{"X-Lmn-Token":"${LMN_MCP_TOKEN}"}}}}
```

### Claude on the web (custom connector)

Claude on the web cannot send custom headers, so the token can go into the URL:

1. In the module **Settings**, enable **Token in URL** and put Anthropic's addresses (`160.79.104.0/21, 153.61.216.0/21`) and optionally your own into **Allowed IP addresses**.
2. In Claude: **Settings → Connectors → Add custom connector** and paste `https://myshop.com/module/lmn_mcp/api?token=lmn_…` (the back office shows it right after the token is created).

Leave the connector configured: outside the active window the endpoint answers with an error, after the next activation it works again. The URL with the token can end up in the web server access log, which is why the option is off by default.

## Tools

| Tool | What it does |
|---|---|
| `session_info` | PS, PHP and DB versions, table prefix, shops, languages, flags (dev mode, cache, overrides…), remaining time and the active safety layers |
| `sql_select` | a single SELECT, WITH, SHOW, DESCRIBE or EXPLAIN statement with a row limit |
| `db_tables` / `db_describe` | list of tables with their sizes; `SHOW CREATE TABLE` |
| `config_get` | values from `ps_configuration`, including per-shop values |
| `modules_list` | version in the DB and on disk, with a warning about pending upgrades |
| `hooks_list` | hook registrations and their positions |
| `overrides_list` | files in `/override` and the methods they define |
| `logs_list` / `log_read` | tail of a log with a filter (`var/logs`, `app/logs`, `log/`, PHP error log) |
| `ps_logs` | the `ps_log` table |
| `cache_clear` | Smarty, Symfony, media, XML or all caches (the only operation that changes anything) |
| `change_propose` / `change_list` | proposes an INSERT/UPDATE/DELETE: it is only dry-run and waits for approval in the back office; state of proposals |
| `db_dump_url` | one-time link to a database dump for local Docker (anonymised) |
| `module_upload_url` / `module_upload_list` | uploads a module ZIP; installed or upgraded only after approval in the back office |
| `files_list` / `file_read` | files of modules, themes and overrides; `git_sha1` to compare with a repository |

The tools of the second to fourth group are offered to the client only when the feature is switched on in the settings (see [Extensions](#extensions)).

## Back office indicator

While a session is active, a pulsing **MCP** badge appears in the back office header next to the search box. It shows a countdown to the end of the session and the number of queries the assistant has run in it.

- **On hover:** a card shows when the session ends, the remaining time, the number of queries and errors, the last tool used, the client and the number of refused requests.
- **Refresh:** the data is reloaded every 15 s through the hidden `AdminLmnMcpStatus` controller. Every new query makes the badge flash briefly.
- **Colours:** the badge turns orange in the last 5 minutes and red in the last minute. When the session ends, it turns grey and disappears.
- **Click:** opens the module configuration.

## Security

The connector **never writes to the database itself**. A write proposed through `change_propose` is carried out by an employee in the back office (see [Extensions](#extensions)). Several layers guard the reads:

1. **Time window**: 30 minutes by default, 8 hours at most, with Extend and Deactivate now buttons. Outside the window the endpoint refuses every request.
2. **Token**: 256 bits, only its SHA-256 hash is stored in the DB. It is created at the first activation and stays the same until you generate a new one by hand. Without an active window it unlocks nothing. It is sent in a header, in the URL (`?token=`) only when enabled in the settings.
3. **READ ONLY database session**: writes are refused by the MySQL/MariaDB server itself (verified for DDL too). If the server does not support a READ ONLY session and no separate user is configured, the connector refuses to work.
4. **Optional separate MySQL user with SELECT privilege only** (recommended). Instructions are right in the module's back office page.
5. **SQL check**: a single statement only, no `INTO OUTFILE`, `SLEEP`, `LOAD_FILE`, `FOR UPDATE` or executable `/*! */` comments.
6. **Query timeout** (10 s by default) and **row limit**. For SELECT the limit is applied on the server.
7. **Personal data anonymisation** (on by default):
   - **Personal data columns** (e-mail, names, phones, addresses, IPs, customer messages, notes…) come back as `[masked]`. A rule can be limited to one table, e.g. `customer_message.message`, so `ps_log.message` stays readable.
   - **An SQL check** makes sure personal data cannot leave under another name:
     - an alias, `CONCAT`, `GROUP_CONCAT` or `JSON_OBJECT` in the main SELECT is masked,
     - the same inside a sub-query, derived table, CTE or `UNION` is rejected.

     Filtering and sorting by personal columns (`WHERE`, `JOIN`, `ORDER BY`) and counting them with `COUNT()` work normally.
   - **E-mail addresses** are masked by value everywhere, **IP addresses** additionally in logs. Database error messages are masked too.
   - **Secret configuration values** (keys, passwords, tokens) are masked.

   This protects privacy in normal use; it is not an unbreakable boundary: a `WHERE` condition can reveal a value by trial and error. A separate MySQL user without SELECT on the personal columns provides a hard boundary.
8. **HTTPS required**: turn it off only for local Docker.
9. **Other protections**:
   - optional IP whitelist (CIDR ranges supported),
   - rate limit per minute,
   - requests from browsers are refused (`Origin` header).
10. **Audit log** of all calls in the back office, kept for 30 days. It also records dump downloads, module uploads and every approval, rejection and undo.
11. **One-time links** for the dump and module upload: valid for 10 minutes, once, and only while a session is active. A new token or deactivation cancels them. The MCP token is never put into these links.

The endpoint bypasses `FrontController::init()`. API calls therefore create no cookies, carts or visitors, and maintenance mode does not block them.

## Extensions

All extensions except file reading are **off** after installation and are switched on in **Settings → Extensions**. The assistant never writes or installs anything itself: it only creates a proposal, and an employee carries it out in the back office.

### Proposed data changes

1. Through `change_propose` the assistant sends one INSERT, UPDATE or DELETE on one table and a description of the change.
2. The module runs the statement in a transaction that is always rolled back. This gives the exact number of matched and changed rows and a "before / after" preview.
3. The **Proposed data changes** panel in the back office shows the SQL, description, row counts, preview and warnings (e.g. a missing `WHERE`). You can **approve** the proposal, **dry-run it again** or **reject** it.
4. On approval the affected rows are backed up first and the statement is executed, in the same transaction. If the number of rows has changed in the meantime, nothing is executed and the proposal waits for a new approval.
5. **Undo** restores an executed change from the backup (UPDATE and DELETE by primary key, INSERT by deleting the inserted rows).

Limits:
- InnoDB tables without triggers only; otherwise the change cannot be tried out safely.
- UPDATE and DELETE without JOINs (filter by other tables with a sub-query in `WHERE`). `REPLACE`, `ON DUPLICATE KEY UPDATE` and schema changes are not supported.
- Undo needs a primary key, and for INSERT an auto-increment key. When undo is not possible, the proposal says so in the back office.
- Row limit per change (1000 by default). The connector's own tables and `LMN_MCP_*` settings cannot be changed.
- Writes use the shop's database user on a separate connection with a short lock wait (5 s).

### Dump for local Docker

`db_dump_url` returns a one-time link valid for 10 minutes and a `curl` command the assistant uses to download a gzipped SQL dump. The same dump can be downloaded in the back office in the **Database dump for a local copy** panel.

- **Profiles:** `structure` (tables only), `catalog` (no customers, orders, carts or messages), `full` (everything except logs and statistics).
- **Anonymisation during export**, so personal data never leave the server:
  - masked columns get substitute values of the right type,
  - e-mails in any text become `anon@example.invalid`,
  - secret configuration values are emptied,
  - customers and employees get the e-mail `customer<ID>@example.invalid` / `employee<ID>@example.invalid` and a shared password written in the dump header.

  Over MCP the anonymisation follows the masking setting and the assistant cannot switch it off.
- **Options:** leave out the data of chosen tables, table size limit, local domain (`local_domain`: rewrites the shop domain, turns SSL off and optionally e-mails).
- The dump reads through the read-only connection in one consistent snapshot and needs neither `mysqldump` nor a shell.

### Module upload

In the settings you separately allow **installing new modules** and **upgrading installed modules**. Optionally you limit which modules this applies to (e.g. `lmn_*, mymodule`); an empty field means any module. The connector never replaces itself.

1. `module_upload_url` returns a one-time link and a `curl` command the assistant uses to upload the ZIP. The ZIP must contain one folder named after the module (e.g. `git archive --prefix=mymodule/ -o mymodule.zip HEAD`).
2. The module checks the ZIP structure (paths, symlinks, size, main file) and stores it outside `modules/` in `var/lmn_mcp/`. Nothing is extracted yet.
3. The **Module uploads** panel in the back office shows the versions, the lists of new and changed files and a **diff** against the files on the server.
4. On approval the current module folder is backed up to a ZIP, the files are replaced, and in the next request the module is installed or its upgrade scripts (`upgrade/upgrade-X.Y.Z.php`) run.
5. **Roll back** restores the files from the backup and the previous version number, or uninstalls a newly installed module. Database changes made by install and upgrade scripts are not reverted.

Files that exist on the server but not in the ZIP are kept (as with an upload through the Module Manager).

### Reading files

`files_list` and `file_read` read text files in `modules/`, `themes/` and `override/`. `files_list` can return `git_sha1` (the same as `git hash-object`), so the assistant can compare production with the repository without reading the contents. Configuration files, `.env`, keys and certificates cannot be read, and a path cannot leave the allowed folder (not even through a symlink).

## License

© 2026 Roman Pospíšilík. The module is released under the **[PolyForm Shield 1.0.0](https://polyformproject.org/licenses/shield/1.0.0)** license; the full text is in [`LICENSE`](LICENSE).

- **You may:** use the module free of charge, including on your own (commercial) online shop, modify it and share it, always together with the license text and the `Required Notice` line.
- **You may not:** sell the module or a modified version of it, or offer it as a product or service that competes with it or with the author's services (e.g. a paid module on PrestaShop Addons or a paid MCP service). A competing product is not allowed even when it is offered for free.

Other uses can be arranged with the author.
