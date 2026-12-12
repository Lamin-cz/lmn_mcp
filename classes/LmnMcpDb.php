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
 * Separate PDO connection used for everything the assistant reads.
 *
 * Layers:
 *  1. optional dedicated MySQL user with SELECT privilege only,
 *  2. SET SESSION TRANSACTION READ ONLY (server refuses any write),
 *  3. statement timeout (max_execution_time / max_statement_time),
 *  4. LmnMcpSqlGuard static checks for user supplied SQL.
 */
class LmnMcpDb
{
    /** @var PDO */
    private $pdo;
    private $dedicatedUser = false;
    private $readOnlySession = false;
    private $timeoutEnforced = false;
    private $serverVersion = '';

    public function __construct($timeoutSeconds, $user = null, $password = null)
    {
        if ($user === null) {
            $user = (string) LmnMcpConfig::get('LMN_MCP_RO_USER');
            $password = (string) LmnMcpConfig::get('LMN_MCP_RO_PASS');
        }
        $this->dedicatedUser = $user !== '';
        if (!$this->dedicatedUser) {
            $user = _DB_USER_;
            $password = _DB_PASSWD_;
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5,
        ];
        if (defined('PDO::MYSQL_ATTR_MULTI_STATEMENTS')) {
            $options[PDO::MYSQL_ATTR_MULTI_STATEMENTS] = false;
        }

        $this->pdo = new PDO(self::dsn(_DB_SERVER_, _DB_NAME_), $user, $password, $options);
        $this->serverVersion = (string) $this->pdo->getAttribute(PDO::ATTR_SERVER_VERSION);

        try {
            $this->pdo->exec('SET SESSION TRANSACTION READ ONLY');
            $this->readOnlySession = true;
        } catch (PDOException $e) {
            $this->readOnlySession = false;
        }

        $timeoutSeconds = max(1, (int) $timeoutSeconds);
        try {
            $this->pdo->exec('SET SESSION max_execution_time = ' . ($timeoutSeconds * 1000)); // MySQL 5.7.8+
            $this->timeoutEnforced = true;
        } catch (PDOException $e) {
            try {
                $this->pdo->exec('SET SESSION max_statement_time = ' . $timeoutSeconds); // MariaDB 10.1+
                $this->timeoutEnforced = true;
            } catch (PDOException $e2) {
                $this->timeoutEnforced = false;
            }
        }

        if (!$this->dedicatedUser && !$this->readOnlySession) {
            // Without either layer a guard bypass could write to production. Refuse.
            throw new RuntimeException('The database server does not support read-only sessions. Configure a dedicated read-only MySQL user in the module settings.');
        }
    }

    /**
     * _DB_SERVER_ may be "host", "host:port" or "host:/path/to/socket".
     */
    public static function dsn($server, $dbName)
    {
        $host = $server;
        $port = null;
        $socket = null;
        if (strpos($server, ':') !== false && substr_count($server, ':') === 1) {
            list($host, $rest) = explode(':', $server, 2);
            if (ctype_digit($rest)) {
                $port = $rest;
            } elseif ($rest !== '') {
                $socket = $rest;
            }
        }
        $dsn = 'mysql:dbname=' . $dbName . ';charset=utf8mb4';
        if ($socket) {
            return $dsn . ';unix_socket=' . $socket;
        }

        return $dsn . ';host=' . $host . ($port ? ';port=' . $port : '');
    }

    /**
     * Raw connection (still read-only), for streaming the dump.
     *
     * @return PDO
     */
    public function pdo()
    {
        return $this->pdo;
    }

    /** A dump reads whole tables: lift the per-statement time limit for this connection. */
    public function disableTimeout()
    {
        foreach (['SET SESSION max_execution_time = 0', 'SET SESSION max_statement_time = 0'] as $sql) {
            try {
                $this->pdo->exec($sql);
            } catch (PDOException $e) {
                // not supported by this server
            }
        }
    }

    public function safety()
    {
        return [
            'dedicated_readonly_user' => $this->dedicatedUser,
            'read_only_session' => $this->readOnlySession,
            'statement_timeout' => $this->timeoutEnforced,
            'server_version' => $this->serverVersion,
        ];
    }

    /**
     * For internal, connector-built queries (all values bound as parameters).
     */
    public function fetchAll($sql, array $params = [])
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $rows;
    }

    public function fetchValue($sql, array $params = [])
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $value;
    }

    /**
     * Runs a user supplied read-only statement.
     *
     * @return array{columns: string[], rows: array[], truncated: bool, type: string}
     */
    public function runUserQuery($sql, $limit)
    {
        $checked = LmnMcpSqlGuard::validate($sql);
        $limit = max(1, (int) $limit);

        if ($checked['type'] === 'SELECT' || $checked['type'] === 'WITH') {
            // Let the server stop after $limit + 1 rows instead of streaming everything.
            if (preg_match('/\bLIMIT\s+\d+\s*(?:(?:,|OFFSET)\s*\d+\s*)?$/i', $checked['sql'])) {
                // The query has its own LIMIT, so an ORDER BY inside a derived table is honoured.
                $limited = "SELECT * FROM (\n" . $checked['sql'] . "\n) AS `lmn_mcp_q` LIMIT " . ($limit + 1);
            } else {
                // Do not wrap: MariaDB ignores ORDER BY in a derived table without LIMIT,
                // so "ORDER BY ... DESC" would return an arbitrary subset.
                $limited = $checked['sql'] . "\nLIMIT " . ($limit + 1);
            }
            try {
                return $this->fetchLimited($limited, $limit, $checked['type']);
            } catch (PDOException $e) {
                if (self::isTimeout($e)) {
                    throw $e;
                }
                // e.g. duplicate column names from SELECT * with JOIN, or a trailing
                // clause after which LIMIT is not valid: run as is.
            }
        }

        return $this->fetchLimited($checked['sql'], $limit, $checked['type']);
    }

    private function fetchLimited($sql, $limit, $type)
    {
        $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        try {
            $stmt = $this->pdo->query($sql);
            $columns = [];
            for ($i = 0, $n = $stmt->columnCount(); $i < $n; ++$i) {
                $meta = $stmt->getColumnMeta($i);
                $columns[] = isset($meta['name']) ? $meta['name'] : 'col' . $i;
            }
            $rows = [];
            $truncated = false;
            while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                if (count($rows) >= $limit) {
                    $truncated = true;
                    break;
                }
                $rows[] = $row;
            }
            $stmt->closeCursor();
        } finally {
            $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }

        return ['columns' => $columns, 'rows' => $rows, 'truncated' => $truncated, 'type' => $type];
    }

    public static function isTimeout(PDOException $e)
    {
        $code = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;

        return in_array($code, [3024, 1969, 1317], true);
    }
}
