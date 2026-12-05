<?php
/**
 * LMN MCP connector
 *
 * Upgrade to 0.2.0 - back office header indicator.
 *
 * @author    Roman Pospíšilík
 * @license   PolyForm-Shield-1.0.0 https://polyformproject.org/licenses/shield/1.0.0
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_0_2_0($module)
{
    // A session that is already running: count it from its activation row in the audit log.
    if (LmnMcpSession::isActive()) {
        $row = Db::getInstance()->getRow('SELECT `id_lmn_mcp_log`, UNIX_TIMESTAMP(`date_add`) AS `ts`
            FROM `' . _DB_PREFIX_ . 'lmn_mcp_log`
            WHERE `rpc_method` = \'admin\' AND `message` LIKE \'Activated%\'
            ORDER BY `id_lmn_mcp_log` DESC');
        if ($row) {
            LmnMcpConfig::set('LMN_MCP_LOG_FROM', (int) $row['id_lmn_mcp_log'] - 1);
            LmnMcpConfig::set('LMN_MCP_STARTED', (int) $row['ts']);
        }
    }

    return $module->installStatusTab()
        && $module->registerHook('displayBackOfficeHeader');
}
