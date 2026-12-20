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

    /**
     * Checks shared by all endpoints. Sends the refusal itself and returns false when the request must stop.
     *
     * @param string[] $methods allowed HTTP methods
     */
    private function preflight($ip, array $methods)
    {
        // Never let a PHP notice corrupt the output.
        @ini_set('display_errors', '0');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';

        if (!in_array($method, $methods, true)) {
            // No SSE stream and no session termination: this server is stateless.
            header('Allow: ' . implode(', ', $methods));
            $this->send(405, LmnMcpServer::error(null, -32000, 'Method not allowed. Use ' . implode(' or ', $methods) . '.'));

            return false;
        }
        if (!empty($_SERVER['HTTP_ORIGIN'])) {
            // Browsers send Origin; MCP clients and curl do not. Blocks DNS-rebinding/CSRF style access.
            $this->deny($ip, 403, 'Requests from browsers are not allowed.');

            return false;
        }
        if ((int) LmnMcpConfig::get('LMN_MCP_REQUIRE_HTTPS') && !Tools::usingSecureMode()) {
            $this->deny($ip, 403, 'HTTPS is required.');

            return false;
        }
        if (!LmnMcpConfig::ipAllowed($ip)) {
            $this->deny($ip, 403, 'IP address ' . $ip . ' is not allowed.');

            return false;
        }
        if (!LmnMcpSession::isActive()) {
            $this->deny($ip, 403, 'Connector is not active. Activate it in the shop back office (Modules > LMN MCP connector).');

            return false;
        }

        return true;
    }

    private function rateLimited($ip)
    {
        $limit = (int) LmnMcpConfig::get('LMN_MCP_RATE_LIMIT');
        if ($limit > 0 && LmnMcpAudit::countRecent($ip, 60) >= $limit) {
            header('Retry-After: 30');
            $this->send(429, LmnMcpServer::error(null, -32000, 'Rate limit exceeded (' . $limit . ' requests per minute).'));

            return true;
        }

        return false;
    }

    public function handle()
    {
        $ip = (string) Tools::getRemoteAddr();
        if (!$this->preflight($ip, ['POST'])) {
            return;
        }
        $token = $this->extractToken();
        if ($token === null && isset($_GET['token']) && is_string($_GET['token']) && $_GET['token'] !== '') {
            // ?token= for clients that cannot send headers (claude.ai custom connectors).
            if (!(int) LmnMcpConfig::get('LMN_MCP_URL_TOKEN')) {
                $this->deny($ip, 403, 'Token in the URL is disabled. Send it in the X-Lmn-Token header, or allow it in the connector settings.');

                return;
            }
            $token = trim($_GET['token']);
        }
        if (!LmnMcpSession::verifyToken($token)) {
            $this->deny($ip, 403, 'Invalid or missing token.');

            return;
        }
        if ($this->rateLimited($ip)) {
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
        $tools->setClientIp($ip);
        $server = new LmnMcpServer($tools, $ip, $this->moduleVersion);
        $response = $server->handle($body);

        if ($response === null) {
            http_response_code(202);
            header('Content-Length: 0');

            return;
        }
        $this->send(200, $response);
    }

    /**
     * GET /module/lmn_mcp/dump?ticket=... : streams the gzipped SQL dump (ticket from db_dump_url).
     */
    public function handleDump()
    {
        $ip = (string) Tools::getRemoteAddr();
        if (!$this->preflight($ip, ['GET'])) {
            return;
        }
        if (!(int) LmnMcpConfig::get('LMN_MCP_ALLOW_DUMP')) {
            $this->deny($ip, 403, 'Database dumps are disabled in the connector settings.');

            return;
        }
        $options = LmnMcpTicket::consume(isset($_GET['ticket']) ? (string) $_GET['ticket'] : '', 'dump');
        if ($options === null) {
            $this->deny($ip, 403, 'Invalid, used or expired ticket. Call db_dump_url again.');

            return;
        }
        $masker = LmnMcpMasker::fromConfig();
        // Never less anonymisation than the current setting, whatever the ticket says.
        $options['anonymize'] = $masker->isPiiEnabled();

        $start = microtime(true);
        LmnMcpAudit::log($ip, 'dump', (string) $options['profile'], $options, 'ok', 'Dump started', 0);
        try {
            $dump = new LmnMcpDump($options, $masker, _DB_PREFIX_);
            $stats = self::streamDump($dump, preg_replace('/[^a-z0-9]+/', '-', strtolower(_DB_NAME_)) . '-' . $options['profile'] . '-' . date('Ymd-His'));
            LmnMcpAudit::log($ip, 'dump', (string) $options['profile'], null, 'ok', sprintf('Dump finished: %d tables, %d rows, %d MB', $stats['tables'], $stats['rows'], $stats['bytes'] / 1048576), (int) round((microtime(true) - $start) * 1000), $stats['rows']);
        } catch (Exception $e) {
            LmnMcpAudit::log($ip, 'dump', (string) $options['profile'], null, 'error', $e->getMessage(), (int) round((microtime(true) - $start) * 1000));
            if (!headers_sent()) {
                $this->send(500, LmnMcpServer::error(null, -32000, 'Dump failed: ' . $e->getMessage()));
            }
        }
    }

    /**
     * Sends a dump to the browser/client, gzipped when zlib is available.
     *
     * @return array dump statistics
     */
    public static function streamDump(LmnMcpDump $dump, $baseName)
    {
        @set_time_limit(0);
        @ini_set('zlib.output_compression', '0');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $gz = function_exists('deflate_init') ? deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]) : false;
        header('Content-Type: ' . ($gz ? 'application/gzip' : 'application/sql; charset=utf-8'));
        header('Content-Disposition: attachment; filename="' . $baseName . ($gz ? '.sql.gz' : '.sql') . '"');
        header('Cache-Control: no-store');
        header('X-Accel-Buffering: no');
        header('X-Robots-Tag: noindex, nofollow');

        $out = function ($chunk, $final) use ($gz) {
            echo $gz ? deflate_add($gz, $chunk, $final ? ZLIB_FINISH : ZLIB_NO_FLUSH) : $chunk;
            flush();
        };
        try {
            return $dump->stream($out);
        } catch (Exception $e) {
            // Headers are gone: end the file with a visible error instead of a silent cut.
            $out("\n-- ERROR: dump aborted: " . str_replace("\n", ' ', $e->getMessage()) . "\n", true);
            throw $e;
        }
    }

    /**
     * POST|PUT /module/lmn_mcp/upload?ticket=... with the module ZIP as the body (ticket from module_upload_url).
     */
    public function handleUpload()
    {
        $ip = (string) Tools::getRemoteAddr();
        if (!$this->preflight($ip, ['POST', 'PUT'])) {
            return;
        }
        if (!LmnMcpModules::enabled()) {
            $this->deny($ip, 403, 'Module uploads are disabled in the connector settings.');

            return;
        }
        $params = LmnMcpTicket::consume(isset($_GET['ticket']) ? (string) $_GET['ticket'] : '', 'upload');
        if ($params === null) {
            $this->deny($ip, 403, 'Invalid, used or expired ticket. Call module_upload_url again.');

            return;
        }
        if ($this->rateLimited($ip)) {
            return;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'lmnmcp');
        $start = microtime(true);
        try {
            $in = fopen('php://input', 'rb');
            $out = fopen($tmp, 'wb');
            $bytes = stream_copy_to_stream($in, $out, LmnMcpModules::MAX_ZIP_BYTES + 1);
            fclose($in);
            fclose($out);
            if ($bytes > LmnMcpModules::MAX_ZIP_BYTES) {
                throw new RuntimeException('The ZIP is larger than ' . (LmnMcpModules::MAX_ZIP_BYTES / 1048576) . ' MB.');
            }
            if ($bytes === 0 && !empty($_FILES)) {
                // curl -F file=@module.zip (multipart) instead of --data-binary
                $f = reset($_FILES);
                if (!isset($f['tmp_name']) || !is_uploaded_file($f['tmp_name']) || $f['size'] > LmnMcpModules::MAX_ZIP_BYTES) {
                    throw new RuntimeException('Upload failed.');
                }
                move_uploaded_file($f['tmp_name'], $tmp);
            } elseif ($bytes === 0) {
                throw new RuntimeException('Empty request body. Send the ZIP with curl --data-binary @module.zip.');
            }
            $result = LmnMcpModules::receive($tmp, isset($params['module']) ? $params['module'] : null, $ip);
            LmnMcpAudit::log($ip, 'upload', $result['module'], ['id' => $result['id'], 'action' => $result['action'], 'version' => $result['new_version']], 'ok', 'Module ZIP received, waiting for approval', (int) round((microtime(true) - $start) * 1000));
            $this->send(200, $result);
        } catch (Exception $e) {
            LmnMcpAudit::log($ip, 'upload', isset($params['module']) ? (string) $params['module'] : '', null, 'error', $e->getMessage(), (int) round((microtime(true) - $start) * 1000));
            $this->send(400, ['error' => $e->getMessage()]);
        } finally {
            @unlink($tmp);
        }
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
