<?php
/**
 * LMN MCP connector
 *
 * Upgrade to 0.3.0 - stricter personal data masking: adds the new default
 * personal-data columns to the configured list (custom entries are kept).
 *
 * @author    Roman Pospíšilík
 * @license   PolyForm-Shield-1.0.0 https://polyformproject.org/licenses/shield/1.0.0
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_0_3_0($module)
{
    $current = array_filter(array_map('trim', explode(',', strtolower((string) LmnMcpConfig::get('LMN_MCP_MASK_COLUMNS')))));
    foreach (explode(',', LmnMcpConfig::MASK_COLUMNS_0_3_0) as $entry) {
        if (!in_array($entry, $current, true)) {
            $current[] = $entry;
        }
    }

    return LmnMcpConfig::set('LMN_MCP_MASK_COLUMNS', implode(',', $current));
}
