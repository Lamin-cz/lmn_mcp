<?php
/**
 * LMN MCP connector
 *
 * @author    Roman Pospíšilík
 * @license   PolyForm-Shield-1.0.0 https://polyformproject.org/licenses/shield/1.0.0
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class LmnMcpToolException extends Exception
{
}

/**
 * Tool definitions and implementations exposed over MCP.
 * Every tool is read-only except cache_clear. change_propose and module uploads
 * only create proposals; nothing is written until an employee approves it in the
 * back office. Optional tools are listed only when enabled in the settings.
 */
class LmnMcpTools
{
    const MAX_LOG_LINES = 2000;
    const MAX_LINE_LENGTH = 4000;
    const MAX_LOG_SCAN_BYTES = 52428800; // 50 MB

    /** @var LmnMcpDb|null */
    private $db;
    /** @var LmnMcpMasker */
    private $masker;
    private $maxRows;
    private $timeout;
    private $ip = '';

    public function __construct(LmnMcpMasker $masker, $maxRows, $timeout)
    {
        $this->masker = $masker;
        $this->maxRows = max(1, (int) $maxRows);
        $this->timeout = max(1, (int) $timeout);
    }

    public function setClientIp($ip)
    {
        $this->ip = (string) $ip;
    }

    /**
     * @return array<string, bool> optional features switched on in the settings
     */
    public static function features()
    {
        return [
            'changes' => (bool) (int) LmnMcpConfig::get('LMN_MCP_ALLOW_WRITES'),
            'dump' => (bool) (int) LmnMcpConfig::get('LMN_MCP_ALLOW_DUMP'),
            'modules' => LmnMcpModules::enabled(),
            'files' => (bool) (int) LmnMcpConfig::get('LMN_MCP_ALLOW_FILES'),
        ];
    }

    /** Feature a tool belongs to (null = always available). */
    private static function featureOf($tool)
    {
        $map = [
            'change_propose' => 'changes', 'change_list' => 'changes',
            'db_dump_url' => 'dump',
            'module_upload_url' => 'modules', 'module_upload_list' => 'modules',
            'files_list' => 'files', 'file_read' => 'files',
        ];

        return isset($map[$tool]) ? $map[$tool] : null;
    }

    private function db()
    {
        if ($this->db === null) {
            $this->db = new LmnMcpDb($this->timeout);
        }

        return $this->db;
    }

    private static function map()
    {
        return [
            'session_info' => 'toolSessionInfo',
            'sql_select' => 'toolSqlSelect',
            'db_tables' => 'toolDbTables',
            'db_describe' => 'toolDbDescribe',
            'config_get' => 'toolConfigGet',
            'modules_list' => 'toolModulesList',
            'hooks_list' => 'toolHooksList',
            'overrides_list' => 'toolOverridesList',
            'logs_list' => 'toolLogsList',
            'log_read' => 'toolLogRead',
            'ps_logs' => 'toolPsLogs',
            'cache_clear' => 'toolCacheClear',
            'change_propose' => 'toolChangePropose',
            'change_list' => 'toolChangeList',
            'db_dump_url' => 'toolDbDumpUrl',
            'module_upload_url' => 'toolModuleUploadUrl',
            'module_upload_list' => 'toolModuleUploadList',
            'files_list' => 'toolFilesList',
            'file_read' => 'toolFileRead',
        ];
    }

    public function has($name)
    {
        $map = self::map();
        if (!is_string($name) || !isset($map[$name])) {
            return false;
        }
        $feature = self::featureOf($name);
        $features = self::features();

        return $feature === null || !empty($features[$feature]);
    }

    /**
     * @return array{data: mixed, rows: int|null}
     */
    public function call($name, array $args)
    {
        $map = self::map();
        $method = $map[$name];

        return $this->$method($args);
    }

    public function definitions()
    {
        $p = _DB_PREFIX_;
        $ro = ['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false];
        $empty = ['type' => 'object', 'properties' => new stdClass()];

        return [
            [
                'name' => 'session_info',
                'title' => 'Shop and session info',
                'description' => 'Call first. Returns remaining session time, PrestaShop/PHP/database versions, table prefix, shops, languages, theme, debug flags and which safety layers (read-only user, read-only session, masking) are active.',
                'inputSchema' => $empty,
                'annotations' => $ro,
            ],
            [
                'name' => 'sql_select',
                'title' => 'Read-only SQL on the live database',
                'description' => 'Runs ONE read-only statement (SELECT, WITH, SHOW, DESCRIBE, EXPLAIN) on the LIVE production database. Table prefix is "' . $p . '". Writes are rejected by the server. Secret configuration values are masked. PERSONAL DATA: customer/address/employee columns (email, names, phones, addresses, customer messages, IPs... see session_info.masking) come back as [masked]; select them directly or use COUNT(), never inside CONCAT/aliases/GROUP_CONCAT/UNION/derived tables (such queries are masked or rejected). Filtering by them in WHERE/JOIN/ORDER BY works. Results above "limit" are cut and flagged truncated=true. Keep queries selective (use WHERE/LIMIT, avoid full scans of large tables such as ' . $p . 'connections or ' . $p . 'guest). To change data, write the SQL for the user instead; this connector never executes writes.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Single SQL statement.'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => $this->maxRows, 'default' => 100, 'description' => 'Maximum rows to return (server cap ' . $this->maxRows . ').'],
                        'max_value_length' => ['type' => 'integer', 'minimum' => 20, 'maximum' => 100000, 'default' => 1000, 'description' => 'Longer text values are shortened.'],
                    ],
                    'required' => ['query'],
                ],
                'annotations' => $ro,
            ],
            [
                'name' => 'db_tables',
                'title' => 'List tables',
                'description' => 'Lists tables with engine, approximate row count and size. Optional SQL LIKE filter (default "' . $p . '%").',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'like' => ['type' => 'string', 'description' => 'LIKE pattern, e.g. "' . $p . 'product%".'],
                    ],
                ],
                'annotations' => $ro,
            ],
            [
                'name' => 'db_describe',
                'title' => 'Describe table',
                'description' => 'Returns SHOW CREATE TABLE and approximate row count. The table name may be given with or without the "' . $p . '" prefix.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'table' => ['type' => 'string'],
                    ],
                    'required' => ['table'],
                ],
                'annotations' => $ro,
            ],
            [
                'name' => 'config_get',
                'title' => 'Read configuration',
                'description' => 'Reads rows from ' . $p . 'configuration by exact names and/or a LIKE pattern, including shop-specific values. Secret values (keys, passwords, tokens) are masked.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'names' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Exact configuration keys.'],
                        'like' => ['type' => 'string', 'description' => 'LIKE pattern, e.g. "PS_SMARTY%".'],
                    ],
                ],
                'annotations' => $ro,
            ],
            [
                'name' => 'modules_list',
                'title' => 'List modules',
                'description' => 'Lists modules with installed (database) version, version in the files on disk, active state and enabled shops. Flags modules whose files are newer than the installed version (upgrade pending).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'filter' => ['type' => 'string', 'description' => 'Substring of the module name.'],
                        'include_uninstalled' => ['type' => 'boolean', 'default' => false, 'description' => 'Also list module folders that are not installed.'],
                    ],
                ],
                'annotations' => $ro,
            ],
            [
                'name' => 'hooks_list',
                'title' => 'Hook registrations',
                'description' => 'Lists hook registrations (hook, module, position, shop). Filter by module and/or hook name substring.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'module' => ['type' => 'string'],
                        'hook' => ['type' => 'string'],
                    ],
                ],
                'annotations' => $ro,
            ],
            [
                'name' => 'overrides_list',
                'title' => 'List overrides',
                'description' => 'Lists PHP files in the /override directory with the methods they define, and whether overrides are disabled.',
                'inputSchema' => $empty,
                'annotations' => $ro,
            ],
            [
                'name' => 'logs_list',
                'title' => 'List log files',
                'description' => 'Lists readable log files (var/logs, app/logs, log/ and the PHP error log) with size and modification time.',
                'inputSchema' => $empty,
                'annotations' => $ro,
            ],
            [
                'name' => 'log_read',
                'title' => 'Read log file',
                'description' => 'Returns the last lines of a log file from logs_list, optionally only lines matching "grep". E-mail and IP addresses are masked.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file' => ['type' => 'string', 'description' => 'Path exactly as returned by logs_list.'],
                        'lines' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LOG_LINES, 'default' => 200],
                        'grep' => ['type' => 'string', 'description' => 'Only lines containing this text (case-insensitive), or matching it when regex=true.'],
                        'regex' => ['type' => 'boolean', 'default' => false, 'description' => 'Treat grep as a PCRE pattern without delimiters.'],
                    ],
                    'required' => ['file'],
                ],
                'annotations' => $ro,
            ],
            [
                'name' => 'ps_logs',
                'title' => 'PrestaShop log table',
                'description' => 'Newest entries from ' . $p . 'log (Back office > Advanced parameters > Logs). Severity 1=info, 2=warning, 3=error, 4=major.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 50],
                        'min_severity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 4, 'default' => 1],
                        'search' => ['type' => 'string', 'description' => 'Substring of the message.'],
                    ],
                ],
                'annotations' => $ro,
            ],
            [
                'name' => 'cache_clear',
                'title' => 'Clear cache',
                'description' => 'Clears shop caches. scope: all (default), smarty (compiled templates), symfony (var/cache), media (CCC js/css), xml. Safe but the next page loads will be slower.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'scope' => ['type' => 'string', 'enum' => ['all', 'smarty', 'symfony', 'media', 'xml'], 'default' => 'all'],
                    ],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'change_propose',
                'title' => 'Propose a data change (needs approval)',
                'description' => 'Proposes ONE INSERT, UPDATE or DELETE on one table (full name with prefix "' . $p . '"). The connector runs it in a transaction that is always rolled back (dry run) to get the exact number of rows, and stores it as pending. NOTHING is changed until the user approves it in the back office; the affected rows are backed up then and the change can be undone. Not supported: schema changes, joins in UPDATE/DELETE (use a subquery in WHERE), ON DUPLICATE KEY UPDATE, REPLACE, tables without transactions or with triggers. Check selectivity first with sql_select. Always explain the change in "description" (shown to the user).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'sql' => ['type' => 'string', 'description' => 'Single INSERT, UPDATE or DELETE statement.'],
                        'description' => ['type' => 'string', 'description' => 'What the change does and why, for the person approving it.'],
                    ],
                    'required' => ['sql', 'description'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            [
                'name' => 'change_list',
                'title' => 'Proposed changes and their state',
                'description' => 'Lists proposed data changes: pending, executed, rejected, undone or failed, with row counts and messages.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string', 'enum' => ['pending', 'executed', 'rejected', 'undone', 'failed']],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                    ],
                ],
                'annotations' => $ro,
            ],
            [
                'name' => 'db_dump_url',
                'title' => 'Database dump for a local copy',
                'description' => 'Returns a one-time URL (valid 10 minutes) and a curl command that downloads a gzipped SQL dump of the shop for a local Docker copy. Profiles: structure (tables only), catalog (no customers, orders, carts, messages), full (everything except logs/statistics). Personal data are anonymised on the server according to the masking settings; customers and employees get e-mails customer<ID>@example.invalid / employee<ID>@example.invalid and the password written in the dump header. Call with plan_only=true first to see which tables are included and their size. Run the curl command yourself, then import with: gunzip -c dump.sql.gz | mysql ...',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'profile' => ['type' => 'string', 'enum' => LmnMcpDump::PROFILES, 'default' => 'catalog'],
                        'exclude' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Tables (without prefix, * wildcard) to export as structure only.'],
                        'max_table_mb' => ['type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => 'Tables with more data than this are exported as structure only (0 = no limit).'],
                        'local_domain' => ['type' => 'string', 'description' => 'E.g. "localhost:8080": sets the shop domain in the dump, turns SSL off.'],
                        'disable_mail' => ['type' => 'boolean', 'default' => true, 'description' => 'With local_domain: set PS_MAIL_METHOD=3 (never send e-mails).'],
                        'plan_only' => ['type' => 'boolean', 'default' => false, 'description' => 'Only list the tables and how they would be exported.'],
                    ],
                ],
                'annotations' => $ro,
            ],
            [
                'name' => 'module_upload_url',
                'title' => 'Upload a module ZIP (needs approval)',
                'description' => 'Returns a one-time URL (valid 10 minutes) and a curl command to upload a module ZIP (one top-level folder named after the module, containing <module>/<module>.php). The server checks it and shows the user a diff against the installed files; the module is installed or upgraded only after the user approves it in the back office (files are backed up first and can be rolled back). Allowed: ' . self::moduleRulesText() . '.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'module' => ['type' => 'string', 'description' => 'Technical module name (folder name).'],
                    ],
                    'required' => ['module'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            [
                'name' => 'module_upload_list',
                'title' => 'Module uploads and their state',
                'description' => 'Lists uploaded module ZIPs: pending, applied, rejected, failed or rolled back, with versions and messages.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                    ],
                ],
                'annotations' => $ro,
            ],
            [
                'name' => 'files_list',
                'title' => 'List module / theme / override files',
                'description' => 'Lists files under modules/, themes/ or override/ with size, modification time and optionally git_sha1 (equal to "git hash-object", so files can be compared with a repository without reading them). Configuration files, keys and credentials are not readable.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'Folder relative to the shop root, e.g. "modules/mymodule" or "themes/classic/templates".'],
                        'pattern' => ['type' => 'string', 'description' => 'Only files matching this wildcard, e.g. "*.tpl".'],
                        'hashes' => ['type' => 'boolean', 'default' => false],
                        'max_depth' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 20, 'default' => 10],
                    ],
                    'required' => ['path'],
                ],
                'annotations' => $ro,
            ],
            [
                'name' => 'file_read',
                'title' => 'Read a module / theme / override file',
                'description' => 'Returns lines of a text file under modules/, themes/ or override/ (max 5000 lines per call). E-mail addresses are masked.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'File relative to the shop root, e.g. "modules/mymodule/mymodule.php".'],
                        'from_line' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                        'lines' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5000, 'default' => 1000],
                    ],
                    'required' => ['path'],
                ],
                'annotations' => $ro,
            ],
        ];
    }

    /** Only the tools of switched-on features. */
    public function enabledDefinitions()
    {
        $out = [];
        foreach ($this->definitions() as $def) {
            if ($this->has($def['name'])) {
                $out[] = $def;
            }
        }

        return $out;
    }

    private static function moduleRulesText()
    {
        $parts = [];
        $parts[] = LmnMcpModules::installAllowed() ? 'installing new modules' : 'NOT installing new modules';
        $parts[] = LmnMcpModules::upgradeAllowed() ? 'upgrading installed modules' : 'NOT upgrading installed modules';
        $patterns = LmnMcpConfig::modulePatterns();
        $parts[] = $patterns ? 'only modules matching ' . implode(', ', $patterns) : 'any module except lmn_mcp itself';

        return implode('; ', $parts);
    }

    // ------------------------------------------------------------------ tools

    private function toolSessionInfo(array $args)
    {
        $db = $this->db();
        $context = Context::getContext();

        $shops = [];
        foreach (Shop::getShops(false) as $shop) {
            $shops[] = [
                'id_shop' => (int) $shop['id_shop'],
                'name' => $shop['name'],
                'domain' => $shop['domain'],
                'domain_ssl' => $shop['domain_ssl'],
                'uri' => $shop['uri'],
                'active' => (bool) $shop['active'],
                'theme' => isset($shop['theme_name']) ? $shop['theme_name'] : null,
            ];
        }
        $languages = [];
        foreach (Language::getLanguages(false) as $lang) {
            $languages[] = ['id_lang' => (int) $lang['id_lang'], 'iso_code' => $lang['iso_code'], 'active' => (bool) $lang['active']];
        }

        return ['data' => [
            'session' => [
                'expires_at' => date('c', LmnMcpSession::expiresAt()),
                'remaining_seconds' => LmnMcpSession::remainingSeconds(),
            ],
            'prestashop_version' => _PS_VERSION_,
            'php_version' => PHP_VERSION,
            'database' => [
                'name' => _DB_NAME_,
                'prefix' => _DB_PREFIX_,
                'engine' => _MYSQL_ENGINE_,
                'version' => $db->fetchValue('SELECT VERSION()'),
            ],
            'safety' => array_merge($db->safety(), [
                'masking' => $this->masker->describe(),
                'max_rows' => $this->maxRows,
                'query_timeout_seconds' => $this->timeout,
                'writes' => 'never executed directly; change_propose and module uploads wait for approval in the back office',
            ]),
            'features' => self::features() + [
                'module_install_allowed' => LmnMcpModules::installAllowed(),
                'module_upgrade_allowed' => LmnMcpModules::upgradeAllowed(),
                'module_name_patterns' => LmnMcpConfig::modulePatterns(),
                'max_rows_per_change' => LmnMcpConfig::getInt('LMN_MCP_WRITE_MAX_ROWS', 1, 100000),
            ],
            'multistore' => (bool) Shop::isFeatureActive(),
            'default_shop_id' => (int) Configuration::get('PS_SHOP_DEFAULT'),
            'shops' => $shops,
            'default_language_id' => (int) Configuration::get('PS_LANG_DEFAULT'),
            'languages' => $languages,
            'default_currency_id' => (int) Configuration::get('PS_CURRENCY_DEFAULT'),
            'flags' => [
                'dev_mode' => defined('_PS_MODE_DEV_') ? (bool) _PS_MODE_DEV_ : null,
                'maintenance' => !(bool) Configuration::get('PS_SHOP_ENABLE'),
                'overrides_disabled' => (bool) Configuration::get('PS_DISABLE_OVERRIDES'),
                'non_native_modules_disabled' => (bool) Configuration::get('PS_DISABLE_NON_NATIVE_MODULE'),
                'smarty_force_compile' => (int) Configuration::get('PS_SMARTY_FORCE_COMPILE'),
                'smarty_cache' => (bool) Configuration::get('PS_SMARTY_CACHE'),
                'ccc_css' => (bool) Configuration::get('PS_CSS_THEME_CACHE'),
                'ccc_js' => (bool) Configuration::get('PS_JS_THEME_CACHE'),
                'cache_enabled' => defined('_PS_CACHE_ENABLED_') ? (bool) _PS_CACHE_ENABLED_ : null,
                'cache_system' => defined('_PS_CACHING_SYSTEM_') ? _PS_CACHING_SYSTEM_ : null,
                'ssl_everywhere' => (bool) Configuration::get('PS_SSL_ENABLED_EVERYWHERE'),
            ],
            'php' => [
                'memory_limit' => ini_get('memory_limit'),
                'max_execution_time' => ini_get('max_execution_time'),
                'upload_max_filesize' => ini_get('upload_max_filesize'),
                'opcache' => function_exists('opcache_get_status') && (bool) ini_get('opcache.enable'),
                'sapi' => PHP_SAPI,
            ],
            'paths' => [
                'root' => _PS_ROOT_DIR_,
                'modules' => _PS_MODULE_DIR_,
                'admin_dir' => defined('_PS_ADMIN_DIR_') ? basename(_PS_ADMIN_DIR_) : null,
            ],
            'current_shop_id' => (int) $context->shop->id,
        ], 'rows' => null];
    }

    private function toolSqlSelect(array $args)
    {
        $query = isset($args['query']) ? (string) $args['query'] : '';
        $limit = isset($args['limit']) ? (int) $args['limit'] : 100;
        $limit = max(1, min($this->maxRows, $limit));
        $maxLen = isset($args['max_value_length']) ? max(20, min(100000, (int) $args['max_value_length'])) : 1000;

        $start = microtime(true);
        try {
            // Personal data must not leave under another name (alias, CONCAT, UNION...).
            $checked = LmnMcpSqlGuard::validate($query);
            $guard = new LmnMcpPiiGuard($this->masker, _DB_PREFIX_);
            $pii = $guard->analyze($checked['sql']);
            $result = $this->db()->runUserQuery($query, $limit);
        } catch (LmnMcpSqlException $e) {
            throw new LmnMcpToolException('Rejected: ' . $e->getMessage());
        } catch (PDOException $e) {
            $msg = LmnMcpDb::isTimeout($e) ? 'Query exceeded the time limit of ' . $this->timeout . ' s. Make it more selective.' : $e->getMessage();
            // Server messages can quote values ("Truncated incorrect ... value: '...'").
            throw new LmnMcpToolException('Database error: ' . $this->masker->maskText($msg));
        }
        $ms = (int) round((microtime(true) - $start) * 1000);

        // Mask first, shorten after: a cut-off e-mail would no longer match the pattern.
        list($masked, $maskedColumns) = $this->masker->maskRows($result['columns'], $result['rows'], $pii['mask_indexes'], $pii['tables']);
        $rows = [];
        $shortened = 0;
        foreach ($masked as $row) {
            foreach ($row as $i => $value) {
                $row[$i] = $this->normalizeValue($value, $maxLen, $shortened);
            }
            $rows[] = $row;
        }

        $data = [
            'columns' => $result['columns'],
            'rows' => $rows,
            'row_count' => count($rows),
            'truncated' => $result['truncated'],
            'time_ms' => $ms,
        ];
        if ($maskedColumns) {
            $data['masked_columns'] = $maskedColumns;
        }
        if ($shortened) {
            $data['shortened_values'] = $shortened;
        }
        if ($result['truncated']) {
            $data['note'] = 'More rows exist than the limit of ' . $limit . '. Refine the query or raise "limit".';
        }

        return ['data' => $data, 'rows' => count($rows)];
    }

    private function toolDbTables(array $args)
    {
        $like = isset($args['like']) && $args['like'] !== '' ? (string) $args['like'] : self::escapeLike(_DB_PREFIX_) . '%';
        $rows = $this->db()->fetchAll(
            'SELECT TABLE_NAME AS `table`, ENGINE AS `engine`, TABLE_ROWS AS `approx_rows`,
                    ROUND((DATA_LENGTH + INDEX_LENGTH) / 1048576, 2) AS `size_mb`, TABLE_COLLATION AS `collation`
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?
             ORDER BY TABLE_NAME',
            [$like]
        );
        $total = 0;
        foreach ($rows as $r) {
            $total += (float) $r['size_mb'];
        }

        return ['data' => ['tables' => $rows, 'count' => count($rows), 'total_size_mb' => round($total, 2)], 'rows' => count($rows)];
    }

    private function toolDbDescribe(array $args)
    {
        $table = $this->resolveTable(isset($args['table']) ? $args['table'] : '');
        $create = $this->db()->fetchAll('SHOW CREATE TABLE `' . $table . '`');
        $createSql = '';
        if ($create) {
            $row = array_values($create[0]);
            $createSql = isset($row[1]) ? $row[1] : '';
        }
        $approx = $this->db()->fetchValue(
            'SELECT TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        );

        return ['data' => ['table' => $table, 'approx_rows' => $approx === false ? null : (int) $approx, 'create_table' => $createSql], 'rows' => null];
    }

    private function toolConfigGet(array $args)
    {
        $names = isset($args['names']) && is_array($args['names']) ? array_values(array_filter($args['names'], 'is_string')) : [];
        $like = isset($args['like']) && is_string($args['like']) && $args['like'] !== '' ? $args['like'] : null;
        if (!$names && $like === null) {
            throw new LmnMcpToolException('Provide "names" and/or "like".');
        }
        $names = array_slice($names, 0, 200);

        $where = [];
        $params = [];
        if ($names) {
            $where[] = 'c.`name` IN (' . implode(',', array_fill(0, count($names), '?')) . ')';
            $params = $names;
        }
        if ($like !== null) {
            $where[] = 'c.`name` LIKE ?';
            $params[] = $like;
        }
        $rows = $this->db()->fetchAll(
            'SELECT c.`name`, c.`value`, c.`id_shop_group`, c.`id_shop`, c.`date_upd`,
                    (SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'configuration_lang` cl WHERE cl.`id_configuration` = c.`id_configuration`) AS `lang_values`
             FROM `' . _DB_PREFIX_ . 'configuration` c
             WHERE ' . implode(' OR ', $where) . '
             ORDER BY c.`name`, c.`id_shop_group`, c.`id_shop`
             LIMIT 500',
            $params
        );
        foreach ($rows as &$row) {
            if ($row['value'] !== null && $row['value'] !== '' && $this->masker->isSecretName($row['name'])) {
                $row['value'] = '[secret]';
            } else {
                $row['value'] = $this->masker->maskText($row['value']);
            }
            $row['scope'] = $row['id_shop'] ? 'shop' : ($row['id_shop_group'] ? 'shop_group' : 'global');
        }
        unset($row);
        $found = array_unique(array_column($rows, 'name'));
        $missing = array_values(array_diff($names, $found));

        return ['data' => ['values' => $rows, 'missing' => $missing, 'note' => 'lang_values > 0 means the key has translated values in ' . _DB_PREFIX_ . 'configuration_lang.'], 'rows' => count($rows)];
    }

    private function toolModulesList(array $args)
    {
        $filter = isset($args['filter']) ? strtolower((string) $args['filter']) : '';
        $includeUninstalled = !empty($args['include_uninstalled']);

        $rows = $this->db()->fetchAll(
            'SELECT m.`id_module`, m.`name`, m.`active`, m.`version`,
                    (SELECT GROUP_CONCAT(ms.`id_shop` ORDER BY ms.`id_shop`) FROM `' . _DB_PREFIX_ . 'module_shop` ms WHERE ms.`id_module` = m.`id_module`) AS `shops`
             FROM `' . _DB_PREFIX_ . 'module` m ORDER BY m.`name`'
        );
        $installed = [];
        $out = [];
        foreach ($rows as $row) {
            $installed[$row['name']] = true;
            if ($filter !== '' && strpos(strtolower($row['name']), $filter) === false) {
                continue;
            }
            $fileVersion = self::moduleFileVersion($row['name']);
            $out[] = [
                'name' => $row['name'],
                'id_module' => (int) $row['id_module'],
                'installed' => true,
                'active' => (bool) $row['active'],
                'enabled_shops' => $row['shops'] === null ? [] : array_map('intval', explode(',', $row['shops'])),
                'db_version' => $row['version'],
                'file_version' => $fileVersion,
                'files_present' => is_dir(_PS_MODULE_DIR_ . $row['name']),
                'upgrade_pending' => $fileVersion !== null && $row['version'] !== null && version_compare($fileVersion, $row['version'], '>'),
            ];
        }
        if ($includeUninstalled) {
            foreach ((array) scandir(_PS_MODULE_DIR_) as $dir) {
                if ($dir === '.' || $dir === '..' || isset($installed[$dir]) || !is_file(_PS_MODULE_DIR_ . $dir . '/' . $dir . '.php')) {
                    continue;
                }
                if ($filter !== '' && strpos(strtolower($dir), $filter) === false) {
                    continue;
                }
                $out[] = ['name' => $dir, 'installed' => false, 'file_version' => self::moduleFileVersion($dir)];
            }
        }

        return ['data' => ['modules' => $out, 'count' => count($out)], 'rows' => count($out)];
    }

    private function toolHooksList(array $args)
    {
        $where = ['1'];
        $params = [];
        if (!empty($args['module'])) {
            $where[] = 'm.`name` LIKE ?';
            $params[] = '%' . self::escapeLike((string) $args['module']) . '%';
        }
        if (!empty($args['hook'])) {
            $where[] = 'h.`name` LIKE ?';
            $params[] = '%' . self::escapeLike((string) $args['hook']) . '%';
        }
        $rows = $this->db()->fetchAll(
            'SELECT h.`name` AS `hook`, m.`name` AS `module`, hm.`position`, hm.`id_shop`, m.`active` AS `module_active`
             FROM `' . _DB_PREFIX_ . 'hook_module` hm
             INNER JOIN `' . _DB_PREFIX_ . 'hook` h ON h.`id_hook` = hm.`id_hook`
             INNER JOIN `' . _DB_PREFIX_ . 'module` m ON m.`id_module` = hm.`id_module`
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY h.`name`, hm.`id_shop`, hm.`position`
             LIMIT 2000',
            $params
        );

        return ['data' => ['registrations' => $rows, 'count' => count($rows)], 'rows' => count($rows)];
    }

    private function toolOverridesList(array $args)
    {
        $dir = defined('_PS_OVERRIDE_DIR_') ? _PS_OVERRIDE_DIR_ : _PS_ROOT_DIR_ . '/override/';
        $files = [];
        if (is_dir($dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                /** @var SplFileInfo $file */
                if (!$file->isFile() || strtolower($file->getExtension()) !== 'php' || $file->getFilename() === 'index.php') {
                    continue;
                }
                $code = (string) @file_get_contents($file->getPathname());
                preg_match_all('/function\s+&?\s*(\w+)\s*\(/i', $code, $m);
                $files[] = [
                    'path' => $this->relativePath($file->getPathname()),
                    'size' => $file->getSize(),
                    'modified' => date('c', $file->getMTime()),
                    'methods' => $m[1],
                ];
            }
        }
        usort($files, function ($a, $b) {
            return strcmp($a['path'], $b['path']);
        });

        return ['data' => [
            'overrides_disabled' => (bool) Configuration::get('PS_DISABLE_OVERRIDES'),
            'files' => $files,
            'count' => count($files),
        ], 'rows' => count($files)];
    }

    private function toolLogsList(array $args)
    {
        $files = [];
        foreach ($this->logFiles() as $path) {
            $files[] = [
                'file' => $this->relativePath($path),
                'size' => filesize($path),
                'modified' => date('c', filemtime($path)),
            ];
        }
        usort($files, function ($a, $b) {
            return strcmp($b['modified'], $a['modified']);
        });

        return ['data' => ['files' => array_slice($files, 0, 300), 'count' => count($files)], 'rows' => count($files)];
    }

    private function toolLogRead(array $args)
    {
        $requested = isset($args['file']) ? (string) $args['file'] : '';
        $path = null;
        foreach ($this->logFiles() as $candidate) {
            if ($this->relativePath($candidate) === $requested || $candidate === $requested) {
                $path = $candidate;
                break;
            }
        }
        if ($path === null) {
            throw new LmnMcpToolException('Unknown log file. Use a "file" value returned by logs_list.');
        }
        $lines = isset($args['lines']) ? max(1, min(self::MAX_LOG_LINES, (int) $args['lines'])) : 200;
        $grep = isset($args['grep']) && $args['grep'] !== '' ? (string) $args['grep'] : null;
        $isRegex = !empty($args['regex']);
        if ($grep !== null && $isRegex && @preg_match('~' . str_replace('~', '\~', $grep) . '~i', '') === false) {
            throw new LmnMcpToolException('Invalid regular expression.');
        }

        list($found, $scanned, $reachedStart) = $this->tail($path, $lines, $grep, $isRegex);
        foreach ($found as $i => $line) {
            $found[$i] = $this->masker->maskText($line, true);
        }

        return ['data' => [
            'file' => $this->relativePath($path),
            'size' => filesize($path),
            'lines' => $found,
            'line_count' => count($found),
            'scanned_bytes' => $scanned,
            'reached_start_of_file' => $reachedStart,
        ], 'rows' => count($found)];
    }

    private function toolPsLogs(array $args)
    {
        $limit = isset($args['limit']) ? max(1, min(500, (int) $args['limit'])) : 50;
        $severity = isset($args['min_severity']) ? max(1, min(4, (int) $args['min_severity'])) : 1;
        $params = [$severity];
        $where = 'l.`severity` >= ?';
        if (!empty($args['search'])) {
            $where .= ' AND l.`message` LIKE ?';
            $params[] = '%' . self::escapeLike((string) $args['search']) . '%';
        }
        $rows = $this->db()->fetchAll(
            'SELECT l.`id_log`, l.`severity`, l.`error_code`, l.`message`, l.`object_type`, l.`object_id`, l.`id_employee`, l.`date_add`
             FROM `' . _DB_PREFIX_ . 'log` l
             WHERE ' . $where . '
             ORDER BY l.`id_log` DESC
             LIMIT ' . $limit,
            $params
        );
        foreach ($rows as &$row) {
            $row['message'] = $this->masker->maskText($row['message'], true);
        }
        unset($row);

        return ['data' => ['entries' => $rows, 'count' => count($rows)], 'rows' => count($rows)];
    }

    private function toolCacheClear(array $args)
    {
        $scope = isset($args['scope']) ? (string) $args['scope'] : 'all';
        $done = [];
        $skipped = [];

        $run = function ($label, $callable) use (&$done, &$skipped) {
            if (!is_callable($callable)) {
                $skipped[] = $label . ' (not available in this PrestaShop version)';

                return;
            }
            call_user_func($callable);
            $done[] = $label;
        };

        switch ($scope) {
            case 'smarty':
                $run('smarty', ['Tools', 'clearSmartyCache']);
                break;
            case 'symfony':
                $run('symfony', ['Tools', 'clearSf2Cache']);
                break;
            case 'media':
                $run('media', ['Media', 'clearCache']);
                break;
            case 'xml':
                $run('xml', ['Tools', 'clearXMLCache']);
                break;
            case 'all':
                if (method_exists('Tools', 'clearAllCache')) {
                    $run('all', ['Tools', 'clearAllCache']);
                } else {
                    $run('smarty', ['Tools', 'clearSmartyCache']);
                    $run('xml', ['Tools', 'clearXMLCache']);
                    $run('media', ['Media', 'clearCache']);
                    $run('symfony', ['Tools', 'clearSf2Cache']);
                }
                if (defined('_PS_CACHE_ENABLED_') && _PS_CACHE_ENABLED_) {
                    Cache::getInstance()->flush();
                    $done[] = 'object cache (' . (defined('_PS_CACHING_SYSTEM_') ? _PS_CACHING_SYSTEM_ : '?') . ')';
                }
                break;
            default:
                throw new LmnMcpToolException('Unknown scope.');
        }

        return ['data' => ['cleared' => $done, 'skipped' => $skipped], 'rows' => null];
    }

    private function toolChangePropose(array $args)
    {
        $changes = new LmnMcpChanges(null, $this->timeout);
        $data = $changes->propose(
            isset($args['sql']) ? (string) $args['sql'] : '',
            isset($args['description']) ? (string) $args['description'] : '',
            $this->ip
        );

        return ['data' => $data, 'rows' => $data['affected_rows']];
    }

    private function toolChangeList(array $args)
    {
        $status = isset($args['status']) && in_array($args['status'], ['pending', 'executed', 'rejected', 'undone', 'failed'], true) ? $args['status'] : null;
        $limit = isset($args['limit']) ? max(1, min(100, (int) $args['limit'])) : 20;
        $out = [];
        foreach (LmnMcpChanges::latest($limit, $status) as $c) {
            $out[] = [
                'id' => (int) $c['id_lmn_mcp_change'],
                'status' => $c['status'],
                'created' => $c['date_add'],
                'updated' => $c['date_upd'],
                'type' => $c['stmt_type'],
                'table' => $c['table_name'],
                'description' => $c['description'],
                'sql' => $c['sql_text'],
                'matched_rows' => $c['matched_rows'] === null ? null : (int) $c['matched_rows'],
                'affected_rows' => $c['affected_rows'] === null ? null : (int) $c['affected_rows'],
                'undo_available' => (bool) $c['undo_available'],
                'message' => $this->masker->maskText($c['message']),
            ];
        }

        return ['data' => ['changes' => $out, 'count' => count($out)], 'rows' => count($out)];
    }

    private function toolDbDumpUrl(array $args)
    {
        LmnMcpDump::validateOptions($args);
        $options = [
            'profile' => isset($args['profile']) ? (string) $args['profile'] : 'catalog',
            'exclude' => isset($args['exclude']) && is_array($args['exclude']) ? array_values(array_filter($args['exclude'], 'is_string')) : [],
            'max_table_mb' => isset($args['max_table_mb']) ? max(0, (int) $args['max_table_mb']) : 0,
            'local_domain' => isset($args['local_domain']) ? (string) $args['local_domain'] : '',
            'disable_mail' => !isset($args['disable_mail']) || (bool) $args['disable_mail'],
            // The assistant cannot switch anonymisation off; it follows the masking setting.
            'anonymize' => $this->masker->isPiiEnabled(),
        ];
        $dump = new LmnMcpDump($options, $this->masker, _DB_PREFIX_);
        $plan = $dump->plan();
        $summary = ['data' => 0, 'structure' => 0, 'data_mb' => 0.0];
        foreach ($plan as $t) {
            if ($t['mode'] === 'data') {
                ++$summary['data'];
                $summary['data_mb'] += $t['size_mb'];
            } elseif ($t['mode'] === 'structure') {
                ++$summary['structure'];
            }
        }
        $summary['data_mb'] = round($summary['data_mb'], 1);
        $result = [
            'options' => $options,
            'tables_with_data' => $summary['data'],
            'tables_structure_only' => $summary['structure'],
            'approx_size_mb_uncompressed' => $summary['data_mb'],
            'tables' => array_map(function ($t) {
                return $t['mode'] === 'data' ? $t['table'] . ' (' . $t['size_mb'] . ' MB)' : $t['table'] . ' [' . $t['mode'] . ': ' . $t['reason'] . ']';
            }, $plan),
        ];
        if (empty($args['plan_only'])) {
            $ticket = LmnMcpTicket::create('dump', $options);
            $url = self::endpointUrl('dump', ['ticket' => $ticket]);
            $file = preg_replace('/[^a-z0-9]+/', '-', strtolower(_DB_NAME_)) . '-' . $options['profile'] . '-' . date('Ymd-His') . '.sql.gz';
            $result['url'] = $url;
            $result['expires_at'] = date('c', time() + LmnMcpTicket::TTL);
            $result['curl'] = 'curl -fSL -o ' . $file . ' "' . $url . '"';
            $result['import'] = 'gunzip -c ' . $file . ' | mysql -u USER -p DATABASE';
            $result['note'] = 'The URL works once. The login password for anonymised customers/employees is in the first lines of the dump.';
        }

        return ['data' => $result, 'rows' => count($plan)];
    }

    private function toolModuleUploadUrl(array $args)
    {
        $name = isset($args['module']) ? trim((string) $args['module']) : '';
        $action = LmnMcpModules::installedVersion($name) === null ? 'install' : 'upgrade';
        $error = LmnMcpModules::permissionError($name, $action);
        if ($error !== null) {
            throw new LmnMcpToolException($error);
        }
        if (!class_exists('ZipArchive')) {
            throw new LmnMcpToolException('The PHP zip extension is not available on the server.');
        }
        $ticket = LmnMcpTicket::create('upload', ['module' => $name]);
        $url = self::endpointUrl('upload', ['ticket' => $ticket]);

        return ['data' => [
            'module' => $name,
            'action' => $action,
            'installed_version' => LmnMcpModules::installedVersion($name),
            'url' => $url,
            'expires_at' => date('c', time() + LmnMcpTicket::TTL),
            'curl' => 'curl -fsS -X POST -H "Content-Type: application/zip" --data-binary @' . $name . '.zip "' . $url . '"',
            'zip_layout' => $name . '/' . $name . '.php, ' . $name . '/... (one top-level folder; e.g. "git archive --prefix=' . $name . '/ -o ' . $name . '.zip HEAD")',
            'max_size_mb' => (int) (LmnMcpModules::MAX_ZIP_BYTES / 1048576),
            'note' => 'The URL works once. The response contains the upload id; the user then approves it in the back office.',
        ], 'rows' => null];
    }

    private function toolModuleUploadList(array $args)
    {
        $limit = isset($args['limit']) ? max(1, min(100, (int) $args['limit'])) : 20;
        $out = [];
        foreach (LmnMcpModules::latest($limit) as $u) {
            $s = $u['summary'];
            $out[] = [
                'id' => (int) $u['id_lmn_mcp_upload'],
                'status' => $u['status'],
                'created' => $u['date_add'],
                'updated' => $u['date_upd'],
                'module' => $u['module_name'],
                'action' => $u['action'],
                'version_old' => $u['version_old'],
                'version_new' => $u['version_new'],
                'files_added' => isset($s['added']) ? count($s['added']) : null,
                'files_changed' => isset($s['changed']) ? count($s['changed']) : null,
                'message' => $u['message'],
            ];
        }

        return ['data' => ['uploads' => $out, 'count' => count($out)], 'rows' => count($out)];
    }

    private function toolFilesList(array $args)
    {
        $files = new LmnMcpFiles(_PS_ROOT_DIR_, $this->masker);
        $data = $files->listDir(
            isset($args['path']) ? $args['path'] : '',
            isset($args['pattern']) ? (string) $args['pattern'] : '',
            !empty($args['hashes']),
            isset($args['max_depth']) ? (int) $args['max_depth'] : 10
        );

        return ['data' => $data, 'rows' => $data['count']];
    }

    private function toolFileRead(array $args)
    {
        $files = new LmnMcpFiles(_PS_ROOT_DIR_, $this->masker);
        $data = $files->read(
            isset($args['path']) ? $args['path'] : '',
            isset($args['from_line']) ? (int) $args['from_line'] : 1,
            isset($args['lines']) ? (int) $args['lines'] : 1000
        );

        return ['data' => $data, 'rows' => $data['to_line'] - $data['from_line'] + 1];
    }

    /**
     * Absolute URL of a front controller of this module. Context->link is not set up
     * in the API request (FrontController::init() is skipped), so a new Link is used.
     */
    private static function endpointUrl($controller, array $params)
    {
        $link = new Link();

        return $link->getModuleLink('lmn_mcp', $controller, $params, true);
    }

    // ---------------------------------------------------------------- helpers

    private function normalizeValue($value, $maxLen, &$shortened)
    {
        if (!is_string($value)) {
            return $value;
        }
        if (!preg_match('//u', $value)) {
            return '[binary ' . strlen($value) . ' bytes]';
        }
        if (strlen($value) > $maxLen) {
            $len = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
            if ($len > $maxLen) {
                ++$shortened;
                $cut = function_exists('mb_substr') ? mb_substr($value, 0, $maxLen, 'UTF-8') : substr($value, 0, $maxLen);

                return $cut . '…[+' . ($len - $maxLen) . ' chars]';
            }
        }

        return $value;
    }

    private function resolveTable($table)
    {
        $table = trim((string) $table, " `\t\n");
        if (!preg_match('/^[A-Za-z0-9_$]+$/', $table)) {
            throw new LmnMcpToolException('Invalid table name.');
        }
        $candidates = [$table];
        if (strpos($table, _DB_PREFIX_) !== 0) {
            $candidates[] = _DB_PREFIX_ . $table;
        }
        foreach ($candidates as $candidate) {
            $exists = $this->db()->fetchValue(
                'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$candidate]
            );
            if ((int) $exists > 0) {
                return $candidate;
            }
        }
        throw new LmnMcpToolException('Table not found: ' . $table);
    }

    private static function escapeLike($s)
    {
        return addcslashes($s, '%_\\');
    }

    private static function moduleFileVersion($name)
    {
        if (!preg_match('/^[A-Za-z0-9_\-]+$/', $name)) {
            return null;
        }
        $file = _PS_MODULE_DIR_ . $name . '/' . $name . '.php';
        if (!is_file($file)) {
            return null;
        }
        $code = (string) @file_get_contents($file, false, null, 0, 200000);
        if (preg_match('/\$this->version\s*=\s*[\'"]([^\'"]+)[\'"]/', $code, $m)) {
            return $m[1];
        }

        return null;
    }

    private function relativePath($path)
    {
        $root = rtrim(str_replace('\\', '/', _PS_ROOT_DIR_), '/') . '/';
        $path = str_replace('\\', '/', $path);

        return strpos($path, $root) === 0 ? substr($path, strlen($root)) : $path;
    }

    /**
     * @return string[] absolute paths of readable log files
     */
    private function logFiles()
    {
        $dirs = [
            _PS_ROOT_DIR_ . '/var/logs',  // 1.7.4+
            _PS_ROOT_DIR_ . '/app/logs',  // 1.7.0 - 1.7.3
            _PS_ROOT_DIR_ . '/log',       // legacy exception logs
        ];
        $files = [];
        foreach ($dirs as $dir) {
            if (!is_dir($dir) || !is_readable($dir)) {
                continue;
            }
            foreach ((array) scandir($dir) as $name) {
                $path = $dir . '/' . $name;
                if ($name === '' || $name[0] === '.' || $name === 'index.php' || !is_file($path) || !is_readable($path)) {
                    continue;
                }
                $files[] = $path;
            }
        }
        $phpLog = ini_get('error_log');
        if ($phpLog && $phpLog !== 'syslog' && @is_file($phpLog) && @is_readable($phpLog)) {
            $files[] = $phpLog;
        }

        return array_values(array_unique($files));
    }

    /**
     * Reads a file backwards and returns up to $lines (matching) lines in natural order.
     */
    private function tail($path, $lines, $grep, $isRegex)
    {
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            throw new LmnMcpToolException('Cannot open log file.');
        }
        fseek($fh, 0, SEEK_END);
        $pos = ftell($fh);
        $buffer = '';
        $collected = [];
        $scanned = 0;
        $pattern = $grep !== null && $isRegex ? '~' . str_replace('~', '\~', $grep) . '~i' : null;

        $accept = function ($line) use ($grep, $pattern) {
            if ($line === '') {
                return false;
            }
            if ($grep === null) {
                return true;
            }

            return $pattern !== null ? (bool) preg_match($pattern, $line) : stripos($line, $grep) !== false;
        };
        $push = function ($line) use (&$collected) {
            $line = rtrim($line, "\r");
            if (strlen($line) > self::MAX_LINE_LENGTH) {
                $line = substr($line, 0, self::MAX_LINE_LENGTH) . '…[line shortened]';
            }
            if (!preg_match('//u', $line)) {
                $line = function_exists('mb_convert_encoding') ? mb_convert_encoding($line, 'UTF-8', 'UTF-8') : utf8_encode($line);
            }
            $collected[] = $line;
        };

        while ($pos > 0 && count($collected) < $lines && $scanned < self::MAX_LOG_SCAN_BYTES) {
            $read = (int) min(65536, $pos);
            $pos -= $read;
            fseek($fh, $pos);
            $buffer = fread($fh, $read) . $buffer;
            $scanned += $read;
            $parts = explode("\n", $buffer);
            $buffer = array_shift($parts); // possibly incomplete first line
            for ($k = count($parts) - 1; $k >= 0 && count($collected) < $lines; --$k) {
                if ($accept(rtrim($parts[$k], "\r"))) {
                    $push($parts[$k]);
                }
            }
        }
        if ($pos === 0 && $buffer !== '' && count($collected) < $lines && $accept(rtrim($buffer, "\r"))) {
            $push($buffer);
        }
        fclose($fh);

        return [array_reverse($collected), $scanned, $pos === 0];
    }
}
