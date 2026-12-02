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
 * MCP endpoint: /module/lmn_mcp/api (or index.php?fc=module&module=lmn_mcp&controller=api).
 *
 * FrontController::init() is intentionally skipped: no cookies, carts, guests,
 * maintenance page, geolocation or canonical redirects for API calls.
 */
class Lmn_McpApiModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $auth = false;
    public $guestAllowed = true;

    public function init()
    {
        $handler = new LmnMcpHttp($this->module->version);
        $handler->handle();
        exit;
    }
}
