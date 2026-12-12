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
 * Minimal stateless MCP server (JSON-RPC 2.0 over Streamable HTTP, JSON responses only).
 */
class LmnMcpServer
{
    const SUPPORTED_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    /** @var LmnMcpTools */
    private $tools;
    private $ip;
    private $moduleVersion;

    public function __construct(LmnMcpTools $tools, $ip, $moduleVersion)
    {
        $this->tools = $tools;
        $this->ip = $ip;
        $this->moduleVersion = $moduleVersion;
    }

    /**
     * @return array|null response payload, or null when no body should be sent (notifications only)
     */
    public function handle($body)
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return self::error(null, -32700, 'Parse error');
        }

        // JSON-RPC batch (allowed by 2025-03-26).
        if ($decoded && array_keys($decoded) === range(0, count($decoded) - 1)) {
            $responses = [];
            foreach (array_slice($decoded, 0, 20) as $message) {
                $response = $this->handleMessage($message);
                if ($response !== null) {
                    $responses[] = $response;
                }
            }

            return $responses ?: null;
        }

        return $this->handleMessage($decoded);
    }

    private function handleMessage($msg)
    {
        if (!is_array($msg) || !isset($msg['jsonrpc']) || $msg['jsonrpc'] !== '2.0' || !isset($msg['method']) || !is_string($msg['method'])) {
            return is_array($msg) && array_key_exists('id', $msg) ? self::error($msg['id'], -32600, 'Invalid Request') : null;
        }
        $isNotification = !array_key_exists('id', $msg);
        $id = $isNotification ? null : $msg['id'];
        $params = isset($msg['params']) && is_array($msg['params']) ? $msg['params'] : [];

        if ($isNotification) {
            return null; // notifications/initialized, notifications/cancelled, ...
        }

        switch ($msg['method']) {
            case 'initialize':
                $requested = isset($params['protocolVersion']) ? $params['protocolVersion'] : null;
                $version = in_array($requested, self::SUPPORTED_VERSIONS, true) ? $requested : self::SUPPORTED_VERSIONS[0];
                LmnMcpAudit::log($this->ip, 'initialize', '', isset($params['clientInfo']) ? $params['clientInfo'] : null, 'ok', '', 0);

                return self::result($id, [
                    'protocolVersion' => $version,
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => 'lmn_mcp', 'title' => 'LMN PrestaShop connector', 'version' => $this->moduleVersion],
                    'instructions' => $this->instructions(),
                ]);

            case 'ping':
                return self::result($id, new stdClass());

            case 'tools/list':
                return self::result($id, ['tools' => $this->tools->enabledDefinitions()]);

            case 'tools/call':
                return $this->callTool($id, $params);

            default:
                return self::error($id, -32601, 'Method not found: ' . $msg['method']);
        }
    }

    private function callTool($id, array $params)
    {
        $name = isset($params['name']) ? $params['name'] : null;
        $args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];
        if (!$this->tools->has($name)) {
            LmnMcpAudit::log($this->ip, 'tools/call', is_string($name) ? $name : '', $args, 'error', 'Unknown tool', 0);

            return self::error($id, -32602, 'Unknown tool: ' . (is_string($name) ? $name : ''));
        }

        $start = microtime(true);
        $isError = false;
        $rows = null;
        $message = '';
        try {
            $result = $this->tools->call($name, $args);
            $payload = $result['data'];
            $rows = $result['rows'];
        } catch (LmnMcpToolException $e) {
            $isError = true;
            $message = $e->getMessage();
        } catch (Exception $e) {
            $isError = true;
            $message = get_class($e) . ': ' . $e->getMessage();
        } catch (Throwable $e) {
            $isError = true;
            $message = get_class($e) . ': ' . $e->getMessage();
        }
        $ms = (int) round((microtime(true) - $start) * 1000);
        LmnMcpAudit::log($this->ip, 'tools/call', $name, $args, $isError ? 'error' : 'ok', $message, $ms, $rows);

        $text = $isError ? $message : self::json($payload);

        return self::result($id, [
            'content' => [['type' => 'text', 'text' => $text]],
            'isError' => $isError,
        ]);
    }

    private function instructions()
    {
        $features = LmnMcpTools::features();
        $text = 'Connector to a LIVE PrestaShop ' . _PS_VERSION_ . ' shop (table prefix "' . _DB_PREFIX_ . '"). '
            . 'Start with session_info. Everything is read-only except cache_clear. ';
        if ($features['changes']) {
            $text .= 'To change data, use change_propose: it only dry-runs the statement and stores it; the user approves it in the back office. '
                . 'Check selectivity with sql_select first and describe the change clearly. ';
        } else {
            $text .= 'Never try to change data through this connector: when a change is needed, give the user the exact SQL, '
                . 'explain what it does and how many rows it affects (verify with a SELECT COUNT(*) first). ';
        }
        if ($features['modules']) {
            $text .= 'New module versions can be uploaded with module_upload_url; the user reviews the diff and approves the install/upgrade in the back office. ';
        }

        return $text
            . 'Personal data and secrets are masked on purpose; do not try to work around the masking. '
            . 'The session expires at ' . date('c', LmnMcpSession::expiresAt()) . '.';
    }

    public static function json($data)
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR;
        if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
        }
        if (defined('JSON_PRESERVE_ZERO_FRACTION')) {
            $flags |= JSON_PRESERVE_ZERO_FRACTION;
        }

        return json_encode($data, $flags);
    }

    private static function result($id, $result)
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    public static function error($id, $code, $message)
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
