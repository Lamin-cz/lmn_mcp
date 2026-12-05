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

/**
 * Audit log of every request that reached the endpoint (including refused ones).
 * Uses DB time (NOW()) consistently so rate limiting does not depend on PHP timezone.
 */
class LmnMcpAudit
{
    const TABLE = 'lmn_mcp_log';
    const KEEP_DAYS = 30;

    private static function table()
    {
        return '`' . _DB_PREFIX_ . self::TABLE . '`';
    }

    public static function install()
    {
        return Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS ' . self::table() . ' (
            `id_lmn_mcp_log` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `date_add` DATETIME NOT NULL,
            `ip` VARCHAR(45) NOT NULL DEFAULT \'\',
            `rpc_method` VARCHAR(64) NOT NULL DEFAULT \'\',
            `tool` VARCHAR(64) NOT NULL DEFAULT \'\',
            `args` TEXT NULL,
            `status` VARCHAR(16) NOT NULL DEFAULT \'\',
            `message` VARCHAR(255) NOT NULL DEFAULT \'\',
            `duration_ms` INT UNSIGNED NOT NULL DEFAULT 0,
            `result_rows` INT NULL,
            PRIMARY KEY (`id_lmn_mcp_log`),
            KEY `date_add` (`date_add`),
            KEY `ip_date` (`ip`, `date_add`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4');
    }

    public static function uninstall()
    {
        return Db::getInstance()->execute('DROP TABLE IF EXISTS ' . self::table());
    }

    public static function log($ip, $rpcMethod, $tool, $args, $status, $message, $durationMs, $rows = null)
    {
        $args = $args === null ? '' : (is_string($args) ? $args : json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (strlen($args) > 8000) {
            $args = substr($args, 0, 8000) . '…';
        }
        $message = self::cut((string) $message, 255);

        try {
            return Db::getInstance()->execute('INSERT INTO ' . self::table() . '
                (`date_add`, `ip`, `rpc_method`, `tool`, `args`, `status`, `message`, `duration_ms`, `result_rows`)
                VALUES (NOW(),
                    \'' . pSQL(self::cut((string) $ip, 45)) . '\',
                    \'' . pSQL(self::cut((string) $rpcMethod, 64)) . '\',
                    \'' . pSQL(self::cut((string) $tool, 64)) . '\',
                    \'' . pSQL($args, true) . '\',
                    \'' . pSQL(self::cut((string) $status, 16)) . '\',
                    \'' . pSQL($message, true) . '\',
                    ' . max(0, (int) $durationMs) . ',
                    ' . ($rows === null ? 'NULL' : (int) $rows) . ')');
        } catch (Exception $e) {
            // Auditing must never break the request itself.
            return false;
        }
    }

    public static function countRecent($ip, $seconds)
    {
        return (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM ' . self::table() . '
            WHERE `ip` = \'' . pSQL($ip) . '\' AND `date_add` > DATE_SUB(NOW(), INTERVAL ' . (int) $seconds . ' SECOND)');
    }

    public static function latest($limit = 50)
    {
        $rows = Db::getInstance()->executeS('SELECT * FROM ' . self::table() . '
            ORDER BY `id_lmn_mcp_log` DESC LIMIT ' . (int) $limit);

        return is_array($rows) ? $rows : [];
    }

    public static function lastId()
    {
        return (int) Db::getInstance()->getValue('SELECT MAX(`id_lmn_mcp_log`) FROM ' . self::table());
    }

    /**
     * Statistics of the requests logged after audit row $fromId (= the current session).
     *
     * @return array
     */
    public static function sessionStats($fromId)
    {
        $db = Db::getInstance();
        $where = '`id_lmn_mcp_log` > ' . (int) $fromId;

        $totals = $db->getRow('SELECT
                SUM(`rpc_method` = "tools/call") AS `calls`,
                SUM(`rpc_method` = "tools/call" AND `status` <> "ok") AS `errors`,
                SUM(`status` = "denied") AS `denied`
            FROM ' . self::table() . ' WHERE ' . $where);

        $last = $db->getRow('SELECT `tool`, `status`, `duration_ms`,
                TIMESTAMPDIFF(SECOND, `date_add`, NOW()) AS `ago`
            FROM ' . self::table() . '
            WHERE ' . $where . ' AND `rpc_method` = "tools/call"
            ORDER BY `id_lmn_mcp_log` DESC');

        $client = '';
        $init = $db->getValue('SELECT `args` FROM ' . self::table() . '
            WHERE ' . $where . ' AND `rpc_method` = "initialize"
            ORDER BY `id_lmn_mcp_log` DESC');
        if ($init) {
            $info = json_decode((string) $init, true);
            if (is_array($info) && isset($info['name']) && is_string($info['name'])) {
                $client = self::cut(trim($info['name'] . ' ' . (isset($info['version']) && is_string($info['version']) ? $info['version'] : '')), 60);
            }
        }

        return [
            'calls' => (int) (isset($totals['calls']) ? $totals['calls'] : 0),
            'errors' => (int) (isset($totals['errors']) ? $totals['errors'] : 0),
            'denied' => (int) (isset($totals['denied']) ? $totals['denied'] : 0),
            'last_tool' => $last ? (string) $last['tool'] : '',
            'last_status' => $last ? (string) $last['status'] : '',
            'last_ms' => $last ? (int) $last['duration_ms'] : 0,
            'last_ago' => $last ? max(0, (int) $last['ago']) : null,
            'client' => $client,
        ];
    }

    public static function prune()
    {
        return Db::getInstance()->execute('DELETE FROM ' . self::table() . '
            WHERE `date_add` < DATE_SUB(NOW(), INTERVAL ' . (int) self::KEEP_DAYS . ' DAY)');
    }

    public static function clear()
    {
        // TRUNCATE restarts the ids, so the running session must count from zero.
        LmnMcpConfig::set('LMN_MCP_LOG_FROM', 0);

        return Db::getInstance()->execute('TRUNCATE TABLE ' . self::table());
    }

    private static function cut($s, $len)
    {
        if (function_exists('mb_substr')) {
            return mb_strlen($s, 'UTF-8') > $len ? mb_substr($s, 0, $len - 1, 'UTF-8') . '…' : $s;
        }

        return strlen($s) > $len ? substr($s, 0, $len) : $s;
    }
}
