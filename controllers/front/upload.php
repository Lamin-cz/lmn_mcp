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
 * Module ZIP upload: POST /module/lmn_mcp/upload?ticket=... (ticket from the module_upload_url tool).
 *
 * FrontController::init() is intentionally skipped, as for the API endpoint.
 */
class Lmn_McpUploadModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public $auth = false;
    public $guestAllowed = true;

    public function init()
    {
        $handler = new LmnMcpHttp($this->module->version);
        $handler->handleUpload();
        exit;
    }
}
