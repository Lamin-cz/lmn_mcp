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
 * Hidden back office controller: JSON status for the header indicator.
 * URL: index.php?controller=AdminLmnMcpStatus&token=...&ajax=1&action=status
 */
class AdminLmnMcpStatusController extends ModuleAdminController
{
    public function __construct()
    {
        $this->bootstrap = true;
        parent::__construct();
    }

    public function ajaxProcessStatus()
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        exit(json_encode($this->module->getIndicatorData(), JSON_UNESCAPED_UNICODE));
    }

    public function initContent()
    {
        // Not a page of its own: send a direct visit to the module configuration.
        Tools::redirectAdmin($this->context->link->getAdminLink('AdminModules', true, [], ['configure' => 'lmn_mcp']));
    }
}
