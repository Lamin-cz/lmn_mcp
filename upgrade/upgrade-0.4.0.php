<?php
/**
 * LMN MCP connector
 *
 * Upgrade to 0.4.0 - proposed data changes, database dump, module uploads and
 * file reading. New features are off by default except reading module files.
 *
 * @author    Roman Pospíšilík
 * @license   PolyForm-Shield-1.0.0 https://polyformproject.org/licenses/shield/1.0.0
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_0_4_0($module)
{
    // The old main file may still be loaded in this request: load the new classes here.
    foreach (['LmnMcpConfig', 'LmnMcpChanges', 'LmnMcpModules'] as $class) {
        require_once dirname(__DIR__) . '/classes/' . $class . '.php';
    }

    return LmnMcpChanges::install()
        && LmnMcpModules::install()
        && LmnMcpConfig::installDefaults();
}
