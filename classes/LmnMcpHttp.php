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
 * HTTP entry point: transport checks, authentication, rate limiting.
 */
class LmnMcpHttp
{
    const MAX_BODY = 1048576;

    private $moduleVersion;

    public function __construct($moduleVersion)
    {
        $this->moduleVersion = $moduleVersion;
    }

    public function handle()
    {
        // Never let a PHP notice corrupt the JSON output.
        @ini_set('display_errors', '0');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $ip = (string) Tools::getRemoteAddr();
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';

        if ($method !== 'POST') {
            // No SSE stream and no session termination: this server is stateless.
            header('Allow: POST');
            $this->send(405, LmnMcpServer::error(null, -32000, 'Method not allowed. Use POST.'));

            return;
        }
        if (!empty($_SERVER['HTTP_ORIGIN'])) {
            // Browsers send Origin; MCP clients do not. Blocks DNS-rebinding/CSRF style access.
            $this->deny($ip, 403, 'Requests from browsers are not allowed.');

            return;
        }
        if ((int) LmnMcpConfig::get('LMN_MCP_REQUIRE_HTTPS') && !Tools::usingSecureMode()) {
            $this->deny($ip, 403, 'HTTPS is required.');

            return;
        }
        if (!LmnMcpConfig::ipAllowed($ip)) {
            $this->deny($ip, 403, 'IP address ' . $ip . ' is not allowed.');

            return;
        }
        if (!LmnMcpSession::isActive()) {
            $this->deny($ip, 403, 'Connector is not active. Activate it in the shop back office (Modules > LMN MCP connector).');

            return;
        }
        if (!LmnMcpSession::verifyToken($this->extractToken())) {
            $this->deny($ip, 403, 'Invalid or missing token.');

            return;
        }
        $limit = (int) LmnMcpConfig::get('LMN_MCP_RATE_LIMIT');
        if ($limit > 0 && LmnMcpAudit::countRecent($ip, 60) >= $limit) {
            header('Retry-After: 30');
            $this->send(429, LmnMcpServer::error(null, -32000, 'Rate limit exceeded (' . $limit . ' requests per minute).'));

            return;
        }

        $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if (strlen($body) > self::MAX_BODY) {
            $this->send(413, LmnMcpServer::error(null, -32000, 'Request too large.'));

            return;
        }

        $tools = new LmnMcpTools(
            LmnMcpMasker::fromConfig(),
            LmnMcpConfig::getInt('LMN_MCP_MAX_ROWS', 1, 10000),
            LmnMcpConfig::getInt('LMN_MCP_QUERY_TIMEOUT', 1, 300)
        );
        $server = new LmnMcpServer($tools, $ip, $this->moduleVersion);
        $response = $server->handle($body);

        if ($response === null) {
            http_response_code(202);
            header('Content-Length: 0');

            return;
        }
        $this->send(200, $response);
    }

    private function extractToken()
    {
        if (!empty($_SERVER['HTTP_X_LMN_TOKEN'])) {
            return trim($_SERVER['HTTP_X_LMN_TOKEN']);
        }
        // Some CGI/FastCGI setups strip Authorization or move it to REDIRECT_*.
        $candidates = [];
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            if (!empty($_SERVER[$key])) {
                $candidates[] = $_SERVER[$key];
            }
        }
        if (function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                if (strtolower($name) === 'authorization') {
                    $candidates[] = $value;
                } elseif (strtolower($name) === 'x-lmn-token') {
                    return trim($value);
                }
            }
        }
        foreach ($candidates as $value) {
            if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $value, $m)) {
                return $m[1];
            }
        }

        return null;
    }

    private function deny($ip, $status, $message)
    {
        // Refused requests are unauthenticated: cap how many rows one IP can add to the log.
        if (LmnMcpAudit::countRecent($ip, 60) < 30) {
            LmnMcpAudit::log($ip, '', '', null, 'denied', $message, 0);
        }
        $this->send($status, LmnMcpServer::error(null, -32001, $message));
    }

    private function send($status, $payload)
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Content-Type-Options: nosniff');
        echo LmnMcpServer::json($payload);
    }
}
