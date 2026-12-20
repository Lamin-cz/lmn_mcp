<?php
/**
 * LMN MCP connector
 *
 * Upgrade to 0.5.0 - the token survives activation and deactivation (new one
 * only by hand) and can optionally be sent as ?token= in the URL.
 *
 * @author    Roman Pospíšilík
 * @license   PolyForm-Shield-1.0.0 https://polyformproject.org/licenses/shield/1.0.0
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_0_5_0($module)
{
    require_once dirname(__DIR__) . '/classes/LmnMcpConfig.php';

    return LmnMcpConfig::installDefaults();
}
