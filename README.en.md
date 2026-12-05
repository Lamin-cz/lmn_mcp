# LMN MCP connector (`lmn_mcp`)

[Čeština](README.md) | **English**

A PrestaShop module that gives an AI assistant (Claude Code and other MCP clients) **read-only** access to the shop for a limited time: queries against the live database, logs, modules, hooks, overrides and cache clearing.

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
3. Copy the token (it is shown only once) and connect the client:

```bash
claude mcp add --transport http lmn-myshop-com "https://myshop.com/module/lmn_mcp/api" --header "X-Lmn-Token: lmn_…"
```

Alternatively, put a `.mcp.json` in the project repository. The token is read from an environment variable, so the file can be committed:

```json
{"mcpServers":{"lmn-myshop-com":{"type":"http","url":"https://myshop.com/module/lmn_mcp/api","headers":{"X-Lmn-Token":"${LMN_MCP_TOKEN}"}}}}
```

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

## Back office indicator

While a session is active, a pulsing **MCP** badge appears in the back office header next to the search box. It shows a countdown to the end of the session and the number of queries the assistant has run in it.

- **On hover:** a card shows when the session ends, the remaining time, the number of queries and errors, the last tool used, the client and the number of refused requests.
- **Refresh:** the data is reloaded every 15 s through the hidden `AdminLmnMcpStatus` controller. Every new query makes the badge flash briefly.
- **Colours:** the badge turns orange in the last 5 minutes and red in the last minute. When the session ends, it turns grey and disappears.
- **Click:** opens the module configuration.

## Security

The connector **never writes to the database**. Several layers guard against writes:

1. **Time window**: 30 minutes by default, 8 hours at most, with Extend and Deactivate now buttons. Outside the window the endpoint refuses every request.
2. **Token**: 256 bits, new on every activation. Only its SHA-256 hash is stored in the DB.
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
10. **Audit log** of all calls in the back office, kept for 30 days.

The endpoint bypasses `FrontController::init()`. API calls therefore create no cookies, carts or visitors, and maintenance mode does not block them.

## Roadmap

- **Phase 2 – write proposals**: the assistant sends SQL with a description and the module dry-runs it in a transaction with ROLLBACK to get the exact number of affected rows. The user approves it **in the back office only**, and a backup of the affected rows is saved before execution for "undo".
- **Phase 3 – dump for local Docker**: a streamed dump in PHP without `mysqldump`, with profiles (structure / catalogue / full), skipping of large tables and anonymisation of personal data during export.
- **Phase 4 – module version upload**: `lmn_*` modules only, with a diff preview, approval in the back office, automatic backup and rollback.
- Reading module and template files on production, e.g. to compare them with the repository.

## License

© 2026 Roman Pospíšilík. The module is released under the **[PolyForm Shield 1.0.0](https://polyformproject.org/licenses/shield/1.0.0)** license; the full text is in [`LICENSE`](LICENSE).

- **You may:** use the module free of charge, including on your own (commercial) online shop, modify it and share it, always together with the license text and the `Required Notice` line.
- **You may not:** sell the module or a modified version of it, or offer it as a product or service that competes with it or with the author's services (e.g. a paid module on PrestaShop Addons or a paid MCP service). A competing product is not allowed even when it is offered for free.

Other uses can be arranged with the author.
