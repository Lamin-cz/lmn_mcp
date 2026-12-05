<?php
/**
 * LMN MCP connector
 *
 * @author    Roman Pospíšilík
 * @license   PolyForm-Shield-1.0.0 https://polyformproject.org/licenses/shield/1.0.0
 */
if (!defined('_PS_VERSION_') && !defined('LMN_MCP_TESTING')) {
    exit;
}

/**
 * Masks personal data and secrets before anything leaves the shop.
 *
 * Personal-data rules are column names ("email") or table-scoped names
 * ("customer_message.message", table without prefix), "*" wildcard allowed.
 * Output columns are masked by name; LmnMcpPiiGuard makes sure a personal
 * column cannot reach the output under another name (alias, CONCAT...).
 * E-mail addresses are additionally masked by value everywhere.
 */
class LmnMcpMasker
{
    const EMAIL_RE = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i';
    const IPV4_RE = '/(?<![\w.])(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(?![\w]|\.\d)/';
    const IPV6_RE = '/(?<![\w:.])(?:[0-9a-f]{0,4}:){2,7}[0-9a-f]{0,4}(?![\w:])/i';
    const SECRET_NAME_RE = '/(PASS|SECRET|TOKEN|API_?KEY|PRIVATE|SALT|(^|_)KEY($|_)|LICEN[CS]E|CREDENTIAL|SIGNATURE|CLIENT_ID|WEBHOOK)/i';

    private $pii;
    private $secrets;
    /** @var array[] list of ['table' => string|null, 'column' => string] */
    private $rules = [];

    public function __construct($maskPii, $maskSecrets, $columnsCsv)
    {
        $this->pii = (bool) $maskPii;
        $this->secrets = (bool) $maskSecrets;
        foreach (explode(',', (string) $columnsCsv) as $entry) {
            $entry = strtolower(trim($entry));
            if ($entry === '') {
                continue;
            }
            $dot = strpos($entry, '.');
            $this->rules[] = $dot === false
                ? ['table' => null, 'column' => $entry]
                : ['table' => substr($entry, 0, $dot), 'column' => substr($entry, $dot + 1)];
        }
    }

    public static function fromConfig()
    {
        return new self(
            LmnMcpConfig::get('LMN_MCP_MASK_PII'),
            LmnMcpConfig::get('LMN_MCP_MASK_SECRETS'),
            LmnMcpConfig::get('LMN_MCP_MASK_COLUMNS')
        );
    }

    public function isPiiEnabled()
    {
        return $this->pii;
    }

    public function describe()
    {
        $names = [];
        foreach ($this->rules as $rule) {
            $names[] = ($rule['table'] !== null ? $rule['table'] . '.' : '') . $rule['column'];
        }

        return [
            'personal_data' => $this->pii,
            'secrets' => $this->secrets,
            'masked_column_names' => $this->pii ? $names : [],
            'personal_data_rule' => $this->pii
                ? 'Personal data columns can only be selected directly (their values come back as [masked]) or counted with COUNT(). Using them in other expressions in a SELECT list (CONCAT, aliases, GROUP_CONCAT, UNION...) masks or rejects the result. Filtering by them in WHERE/JOIN/ORDER BY works normally.'
                : null,
        ];
    }

    /**
     * Is column $column personal data?
     *
     * @param string $column column name
     * @param string|null $table table without prefix when known (qualified reference)
     * @param string[]|null $tablesInQuery tables (without prefix) the query reads; null = unknown
     */
    public function isPiiColumn($column, $table = null, array $tablesInQuery = null)
    {
        if (!$this->pii) {
            return false;
        }
        $column = strtolower((string) $column);
        $table = $table === null ? null : strtolower((string) $table);
        foreach ($this->rules as $rule) {
            if (!self::matches($rule['column'], $column)) {
                continue;
            }
            if ($rule['table'] === null) {
                return true;
            }
            if ($table !== null) {
                if (self::matches($rule['table'], $table)) {
                    return true;
                }
                continue;
            }
            // Unqualified column: personal if the rule's table is part of the query.
            if ($tablesInQuery === null) {
                return true;
            }
            foreach ($tablesInQuery as $t) {
                if (self::matches($rule['table'], strtolower($t))) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function matches($pattern, $name)
    {
        return $pattern === $name || (strpos($pattern, '*') !== false && fnmatch($pattern, $name));
    }

    public function isSecretName($name)
    {
        return $this->secrets && is_string($name) && preg_match(self::SECRET_NAME_RE, $name);
    }

    /**
     * @param string[] $columns
     * @param array[] $rows numeric rows
     * @param int[] $forceIdx output positions to mask regardless of name (from LmnMcpPiiGuard)
     * @param string[]|null $tablesInQuery
     *
     * @return array{0: array[], 1: string[]} masked rows and list of masked columns
     */
    public function maskRows(array $columns, array $rows, array $forceIdx = [], array $tablesInQuery = null)
    {
        $piiIdx = [];
        $nameIdx = null;
        $valueIdx = null;
        foreach ($columns as $i => $col) {
            if ($this->isPiiColumn($col, null, $tablesInQuery) || ($this->pii && in_array($i, $forceIdx, true))) {
                $piiIdx[$i] = true;
            }
            $lc = strtolower((string) $col);
            if ($lc === 'name' && $nameIdx === null) {
                $nameIdx = $i;
            } elseif ($lc === 'value' && $valueIdx === null) {
                $valueIdx = $i;
            }
        }
        $secretPairs = $this->secrets && $nameIdx !== null && $valueIdx !== null;

        foreach ($rows as $r => $row) {
            foreach ($row as $i => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                if (isset($piiIdx[$i])) {
                    $rows[$r][$i] = '[masked]';
                } elseif ($this->pii && is_string($value) && strpos($value, '@') !== false) {
                    $rows[$r][$i] = preg_replace(self::EMAIL_RE, '[email]', $value);
                }
            }
            // ps_configuration style rows: name = 'SOME_API_KEY', value = '...'
            if ($secretPairs && $row[$valueIdx] !== null && $row[$valueIdx] !== '' && $this->isSecretName($row[$nameIdx])) {
                $rows[$r][$valueIdx] = '[secret]';
            }
        }

        $masked = [];
        foreach (array_keys($piiIdx) as $i) {
            $masked[] = $columns[$i];
        }

        return [$rows, $masked];
    }

    /**
     * Masks e-mail addresses; with $ips also IPv4/IPv6 addresses (log files).
     */
    public function maskText($text, $ips = false)
    {
        if (!$this->pii || !is_string($text)) {
            return $text;
        }
        if (strpos($text, '@') !== false) {
            $text = preg_replace(self::EMAIL_RE, '[email]', $text);
        }
        if ($ips) {
            $text = preg_replace(self::IPV4_RE, '[ip]', $text);
            if (strpos($text, ':') !== false) {
                $text = preg_replace_callback(self::IPV6_RE, function ($m) {
                    // Not times (12:30:45): an IPv6 address has "::" or a hex letter, or 8 groups.
                    $ip = $m[0];
                    if (strpos($ip, '::') !== false || substr_count($ip, ':') === 7
                        || (substr_count($ip, ':') >= 3 && preg_match('/[a-f]/i', $ip))) {
                        return '[ip]';
                    }

                    return $ip;
                }, $text);
            }
        }

        return $text;
    }
}
