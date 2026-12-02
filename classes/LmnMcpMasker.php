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
 * It is a privacy filter, not a security boundary: column aliases or
 * expressions (CONCAT(email)) can bypass name-based masking, which is why
 * e-mail addresses are additionally masked by value.
 */
class LmnMcpMasker
{
    const EMAIL_RE = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i';
    const SECRET_NAME_RE = '/(PASS|SECRET|TOKEN|API_?KEY|PRIVATE|SALT|(^|_)KEY($|_)|LICEN[CS]E|CREDENTIAL|SIGNATURE|CLIENT_ID|WEBHOOK)/i';

    private $pii;
    private $secrets;
    /** @var string[] */
    private $columns;

    public function __construct($maskPii, $maskSecrets, $columnsCsv)
    {
        $this->pii = (bool) $maskPii;
        $this->secrets = (bool) $maskSecrets;
        $this->columns = array_values(array_filter(array_map(function ($c) {
            return strtolower(trim($c));
        }, explode(',', (string) $columnsCsv))));
    }

    public static function fromConfig()
    {
        return new self(
            LmnMcpConfig::get('LMN_MCP_MASK_PII'),
            LmnMcpConfig::get('LMN_MCP_MASK_SECRETS'),
            LmnMcpConfig::get('LMN_MCP_MASK_COLUMNS')
        );
    }

    public function describe()
    {
        return [
            'personal_data' => $this->pii,
            'secrets' => $this->secrets,
            'masked_column_names' => $this->pii ? $this->columns : [],
        ];
    }

    public function isPiiColumn($name)
    {
        if (!$this->pii) {
            return false;
        }
        $name = strtolower((string) $name);
        foreach ($this->columns as $pattern) {
            if ($pattern === $name || (strpos($pattern, '*') !== false && fnmatch($pattern, $name))) {
                return true;
            }
        }

        return false;
    }

    public function isSecretName($name)
    {
        return $this->secrets && is_string($name) && preg_match(self::SECRET_NAME_RE, $name);
    }

    /**
     * @param string[] $columns
     * @param array[] $rows numeric rows
     *
     * @return array{0: array[], 1: string[]} masked rows and list of masked columns
     */
    public function maskRows(array $columns, array $rows)
    {
        $piiIdx = [];
        $nameIdx = null;
        $valueIdx = null;
        foreach ($columns as $i => $col) {
            if ($this->isPiiColumn($col)) {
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

    public function maskText($text)
    {
        if (!$this->pii || !is_string($text) || strpos($text, '@') === false) {
            return $text;
        }

        return preg_replace(self::EMAIL_RE, '[email]', $text);
    }
}
