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
 * Phase 3: SQL dump for a local (Docker) copy of the shop, streamed by PHP,
 * no mysqldump or shell needed. Reads through the read-only connection inside
 * one consistent snapshot.
 *
 * Profiles:
 *  - structure: CREATE TABLE only,
 *  - catalog:   data except customers, orders, carts, messages and statistics,
 *  - full:      all data except logs/statistics; personal data anonymised.
 *
 * Anonymisation (when enabled) happens while exporting, so personal data never
 * leaves the server: masked columns get fake values of the right type, e-mails
 * in any text become anon@example.invalid, secret configuration values are emptied,
 * and customers/employees get e-mails customer<ID>@example.invalid /
 * employee<ID>@example.invalid with one shared password written in the dump header.
 */
class LmnMcpDump
{
    const PROFILES = ['structure', 'catalog', 'full'];
    const STATEMENT_BYTES = 1000000;
    const FLUSH_BYTES = 262144;

    /** Tables (without prefix, "*" wildcard) whose data are never exported. */
    const NOISE_TABLES = [
        'connections', 'connections_page', 'connections_source', 'guest', 'pagenotfound', 'statssearch',
        'log', 'mail', 'page_viewed', 'sekeyword', 'smarty_*', 'employee_session', 'customer_session',
        'lmn_mcp_*', 'search_index', 'search_word',
    ];

    /** Customer and order data, left out by the "catalog" profile. */
    const PERSONAL_TABLES = [
        'customer', 'customer_group', 'customer_message', 'customer_message_sync_imap', 'customer_thread',
        'address', 'orders', 'order_detail', 'order_detail_tax', 'order_history', 'order_carrier', 'order_invoice',
        'order_invoice_payment', 'order_invoice_tax', 'order_payment', 'order_return', 'order_return_detail',
        'order_slip', 'order_slip_detail', 'order_cart_rule', 'message', 'message_readed', 'cart', 'cart_product',
        'cart_cart_rule', 'emailsubscription', 'newsletter', 'mailalert_customer_oos', 'product_comment',
        'product_comment_grade', 'product_comment_report', 'product_comment_usefulness', 'wishlist*',
        'psgdpr_*', 'customization', 'customized_data',
    ];

    private $profile;
    private $exclude;
    private $maxTableMb;
    private $anonymize;
    private $localDomain;
    private $disableMail;
    /** @var LmnMcpMasker */
    private $masker;
    private $prefix;
    private $hmacKey;
    private $password;
    private $passwordHash;
    /** @var LmnMcpDb|null */
    private $db;

    private $buffer = '';
    private $out;
    private $stats = ['tables' => 0, 'rows' => 0, 'bytes' => 0];

    /**
     * @param array $o profile, exclude (string[]), max_table_mb (int), anonymize (bool), local_domain (string), disable_mail (bool)
     */
    public function __construct(array $o, LmnMcpMasker $masker, $prefix)
    {
        $this->profile = isset($o['profile']) && in_array($o['profile'], self::PROFILES, true) ? $o['profile'] : 'catalog';
        $this->exclude = [];
        foreach (isset($o['exclude']) && is_array($o['exclude']) ? $o['exclude'] : [] as $e) {
            if (is_string($e) && preg_match('/^[A-Za-z0-9_*]+$/', $e)) {
                $this->exclude[] = strtolower($e);
            }
        }
        $this->maxTableMb = isset($o['max_table_mb']) ? max(0, (int) $o['max_table_mb']) : 0;
        $this->anonymize = !isset($o['anonymize']) || (bool) $o['anonymize'];
        $domain = isset($o['local_domain']) ? strtolower(trim((string) $o['local_domain'])) : '';
        $this->localDomain = preg_match('/^[a-z0-9.\-]+(:\d{1,5})?$/', $domain) ? $domain : '';
        $this->disableMail = !isset($o['disable_mail']) || (bool) $o['disable_mail'];
        $this->masker = $masker;
        $this->prefix = (string) $prefix;
        $this->hmacKey = random_bytes(32);
        $this->password = 'Dev-' . bin2hex(random_bytes(5));
        $this->passwordHash = password_hash($this->password, PASSWORD_BCRYPT);
    }

    public static function validateOptions(array $o)
    {
        if (isset($o['profile']) && !in_array($o['profile'], self::PROFILES, true)) {
            throw new LmnMcpToolException('Unknown profile. Use one of: ' . implode(', ', self::PROFILES) . '.');
        }
        if (isset($o['local_domain']) && $o['local_domain'] !== '' && !preg_match('/^[a-z0-9.\-]+(:\d{1,5})?$/i', trim((string) $o['local_domain']))) {
            throw new LmnMcpToolException('local_domain must look like "localhost:8080".');
        }
    }

    public function password()
    {
        return $this->password;
    }

    private function db()
    {
        if ($this->db === null) {
            $this->db = new LmnMcpDb(300);
        }

        return $this->db;
    }

    /**
     * Which tables are exported and how.
     *
     * @return array[] table, mode (data|structure|skip), reason, size_mb, approx_rows
     */
    public function plan()
    {
        $rows = $this->db()->fetchAll(
            'SELECT TABLE_NAME AS `t`, TABLE_TYPE AS `type`, TABLE_ROWS AS `approx_rows`,
                    ROUND((DATA_LENGTH + INDEX_LENGTH) / 1048576, 2) AS `size_mb`, ROUND(DATA_LENGTH / 1048576, 2) AS `data_mb`
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?
             ORDER BY TABLE_NAME',
            [addcslashes($this->prefix, '%_\\') . '%']
        );
        $plan = [];
        foreach ($rows as $r) {
            $short = strtolower(substr($r['t'], strlen($this->prefix)));
            if ($r['type'] !== 'BASE TABLE') {
                $mode = 'skip';
                $reason = 'view';
            } elseif (self::matchAny($short, $this->exclude)) {
                $mode = 'structure';
                $reason = 'excluded';
            } elseif ($this->profile === 'structure') {
                $mode = 'structure';
                $reason = 'profile';
            } elseif (self::matchAny($short, self::NOISE_TABLES)) {
                $mode = 'structure';
                $reason = 'logs/statistics';
            } elseif ($this->profile === 'catalog' && self::matchAny($short, self::PERSONAL_TABLES)) {
                $mode = 'structure';
                $reason = 'customer data (catalog profile)';
            } elseif ($this->maxTableMb > 0 && (float) $r['data_mb'] > $this->maxTableMb) {
                $mode = 'structure';
                $reason = 'larger than ' . $this->maxTableMb . ' MB';
            } else {
                $mode = 'data';
                $reason = '';
            }
            $plan[] = [
                'table' => $r['t'],
                'mode' => $mode,
                'reason' => $reason,
                'size_mb' => (float) $r['size_mb'],
                'approx_rows' => (int) $r['approx_rows'],
            ];
        }

        return $plan;
    }

    /**
     * Writes the dump through $out (callable receiving string chunks).
     *
     * @return array{tables: int, rows: int, bytes: int}
     */
    public function stream(callable $out)
    {
        $this->out = $out;
        $plan = $this->plan();
        $db = $this->db();
        $db->disableTimeout();
        $pdo = $db->pdo();
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        $this->write("-- LMN MCP connector dump\n"
            . '-- Shop: PrestaShop ' . (defined('_PS_VERSION_') ? _PS_VERSION_ : '?') . ', prefix ' . $this->prefix . "\n"
            . '-- Created: ' . date('c') . ', profile: ' . $this->profile
            . ', personal data: ' . ($this->anonymize ? 'anonymised' : 'NOT anonymised') . "\n");
        if ($this->anonymize) {
            $this->write("-- Log in as employee<ID>@example.invalid / customer<ID>@example.invalid, password: " . $this->password . "\n");
        }
        if ($this->localDomain !== '') {
            $this->write('-- Shop domain set to ' . $this->localDomain . ', SSL off' . ($this->disableMail ? ', e-mails off' : '') . "\n");
        }
        $this->write("\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET UNIQUE_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\nSET AUTOCOMMIT = 0;\n\n");

        foreach ($plan as $t) {
            if ($t['mode'] === 'skip') {
                continue;
            }
            $this->dumpTable($pdo, $t['table'], $t['mode'] === 'data');
        }

        $this->write("COMMIT;\nSET FOREIGN_KEY_CHECKS = 1;\nSET UNIQUE_CHECKS = 1;\n-- end of dump\n");
        $pdo->exec('COMMIT');
        $this->flush(true);

        return $this->stats;
    }

    private function dumpTable(PDO $pdo, $table, $withData)
    {
        ++$this->stats['tables'];
        $q = '`' . str_replace('`', '``', $table) . '`';
        $create = $pdo->query('SHOW CREATE TABLE ' . $q)->fetch(PDO::FETCH_NUM);
        $this->write("--\n-- " . $table . ($withData ? '' : ' (structure only)') . "\n--\nDROP TABLE IF EXISTS " . $q . ";\n" . $create[1] . ";\n\n");
        if (!$withData) {
            return;
        }

        $stmt = $pdo->prepare('SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, CHARACTER_MAXIMUM_LENGTH, EXTRA
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
        $stmt->execute([$table]);
        $columns = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $extra = strtolower((string) $c['EXTRA']);
            if (strpos($extra, 'generated') !== false || strpos($extra, 'virtual') !== false || strpos($extra, 'stored') !== false) {
                continue;
            }
            $columns[] = $c;
        }
        if (!$columns) {
            return;
        }
        $short = strtolower(substr($table, strlen($this->prefix)));
        $rules = $this->columnRules($short, $columns);
        $names = array_map(function ($c) {
            return '`' . str_replace('`', '``', $c['COLUMN_NAME']) . '`';
        }, $columns);
        $head = 'INSERT INTO ' . $q . ' (' . implode(', ', $names) . ") VALUES\n";

        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        try {
            $rows = $pdo->query('SELECT ' . implode(', ', $names) . ' FROM ' . $q);
            $chunk = '';
            while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                $row = $this->transformRow($short, $columns, $rules, $row);
                $values = [];
                foreach ($row as $i => $v) {
                    $values[] = $this->literal($v, $columns[$i]['DATA_TYPE']);
                }
                $tuple = '(' . implode(',', $values) . ')';
                if ($chunk !== '' && strlen($chunk) + strlen($tuple) > self::STATEMENT_BYTES) {
                    $this->write($head . $chunk . ";\n");
                    $chunk = '';
                }
                $chunk .= ($chunk === '' ? '' : ",\n") . $tuple;
                ++$this->stats['rows'];
            }
            $rows->closeCursor();
            if ($chunk !== '') {
                $this->write($head . $chunk . ";\n");
            }
        } finally {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
        $this->write("\n");
    }

    /**
     * Per-column handling: personal (fake value), email/password/key columns of
     * customer and employee tables, or plain.
     */
    private function columnRules($short, array $columns)
    {
        $rules = [];
        foreach ($columns as $i => $c) {
            $name = strtolower($c['COLUMN_NAME']);
            $rule = null;
            if ($this->anonymize && $this->masker->isPiiColumn($name, $short)) {
                $rule = 'pii';
                if (($short === 'customer' || $short === 'employee') && $name === 'email') {
                    $rule = 'login_email';
                } elseif (($short === 'customer' || $short === 'employee') && $name === 'passwd') {
                    $rule = 'login_password';
                }
            }
            $rules[$i] = $rule;
        }

        return $rules;
    }

    private function transformRow($short, array $columns, array $rules, array $row)
    {
        if ($this->anonymize) {
            foreach ($row as $i => $v) {
                if ($v === null) {
                    continue;
                }
                if ($rules[$i] !== null) {
                    $row[$i] = $this->fake($rules[$i], $short, $columns[$i], $v, $row[0]);
                } elseif (is_string($v) && strpos($v, '@') !== false && self::isText($columns[$i]['DATA_TYPE'])) {
                    $row[$i] = preg_replace(LmnMcpMasker::EMAIL_RE, 'anon@example.invalid', $v);
                }
            }
            if ($short === 'configuration') {
                $row = $this->configurationRow($columns, $row, true);
            }
        } elseif ($short === 'configuration') {
            $row = $this->configurationRow($columns, $row, false);
        }
        if ($this->localDomain !== '' && $short === 'shop_url') {
            $row = $this->shopUrlRow($columns, $row);
        }

        return $row;
    }

    private function fake($rule, $short, array $col, $value, $firstValue)
    {
        $type = strtolower($col['DATA_TYPE']);
        $name = strtolower($col['COLUMN_NAME']);
        $nullable = $col['IS_NULLABLE'] === 'YES';
        if ($value === '') {
            return '';
        }
        if ($rule === 'login_email') {
            return $short . (int) $firstValue . '@example.invalid';
        }
        if ($rule === 'login_password') {
            return $this->passwordHash;
        }
        if (self::isNumeric($type)) {
            return '0';
        }
        if (in_array($type, ['date', 'datetime', 'timestamp', 'time', 'year'], true)) {
            return $nullable ? null : ($type === 'date' ? '1970-01-01' : ($type === 'time' ? '00:00:00' : ($type === 'year' ? '1970' : '1970-01-01 00:00:00')));
        }
        if (!self::isText($type)) {
            return $nullable ? null : '';
        }
        $h = hash_hmac('sha256', (string) $value, $this->hmacKey);
        if (strpos($name, 'email') !== false) {
            $fake = 'anon-' . substr($h, 0, 12) . '@example.invalid';
        } elseif (strpos($name, 'phone') !== false) {
            $fake = '+000000000';
        } elseif ($name === 'postcode') {
            $fake = '00000';
        } elseif (in_array($name, ['passwd', 'password'], true)) {
            $fake = '';
        } elseif (preg_match('/key|token|secret/', $name)) {
            $fake = substr($h, 0, 32);
        } elseif ($name === 'firstname') {
            $fake = 'Anon';
        } elseif ($name === 'lastname') {
            $fake = 'User-' . substr($h, 0, 6);
        } else {
            $fake = 'anon-' . substr($h, 0, 10);
        }
        $max = (int) $col['CHARACTER_MAXIMUM_LENGTH'];

        return $max > 0 && strlen($fake) > $max ? substr($fake, 0, $max) : $fake;
    }

    private function configurationRow(array $columns, array $row, $maskSecrets)
    {
        $idx = [];
        foreach ($columns as $i => $c) {
            $idx[strtolower($c['COLUMN_NAME'])] = $i;
        }
        if (!isset($idx['name'], $idx['value'])) {
            return $row;
        }
        $name = (string) $row[$idx['name']];
        if ($maskSecrets && $row[$idx['value']] !== null && $row[$idx['value']] !== '' && $this->masker->isSecretName($name)) {
            $row[$idx['value']] = '';
        }
        if ($this->localDomain !== '') {
            if ($name === 'PS_SHOP_DOMAIN' || $name === 'PS_SHOP_DOMAIN_SSL') {
                $row[$idx['value']] = $this->localDomain;
            } elseif ($name === 'PS_SSL_ENABLED' || $name === 'PS_SSL_ENABLED_EVERYWHERE') {
                $row[$idx['value']] = '0';
            } elseif ($name === 'PS_MAIL_METHOD' && $this->disableMail) {
                $row[$idx['value']] = '3';
            }
        }

        return $row;
    }

    /**
     * Main URL of the default shop gets the local domain; other shops get "shop<ID>.<domain>".
     */
    private function shopUrlRow(array $columns, array $row)
    {
        $idx = [];
        foreach ($columns as $i => $c) {
            $idx[strtolower($c['COLUMN_NAME'])] = $i;
        }
        if (!isset($idx['domain'], $idx['domain_ssl'], $idx['id_shop'])) {
            return $row;
        }
        $default = defined('_PS_VERSION_') ? (int) Configuration::get('PS_SHOP_DEFAULT') : 1;
        $domain = (int) $row[$idx['id_shop']] === $default ? $this->localDomain : 'shop' . (int) $row[$idx['id_shop']] . '.' . $this->localDomain;
        $row[$idx['domain']] = $domain;
        $row[$idx['domain_ssl']] = $domain;

        return $row;
    }

    public function literal($v, $type)
    {
        if ($v === null) {
            return 'NULL';
        }
        $type = strtolower($type);
        if (self::isNumeric($type) && is_numeric($v)) {
            return (string) $v;
        }
        if (in_array($type, ['binary', 'varbinary', 'blob', 'tinyblob', 'mediumblob', 'longblob', 'bit', 'geometry', 'point', 'linestring', 'polygon'], true)) {
            return $v === '' ? "''" : '0x' . bin2hex($v);
        }

        return "'" . strtr((string) $v, ["\\" => "\\\\", "\0" => '\\0', "\n" => '\\n', "\r" => '\\r', "'" => "\\'", "\x1a" => '\\Z']) . "'";
    }

    private static function isNumeric($type)
    {
        return in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double', 'real'], true);
    }

    private static function isText($type)
    {
        return in_array(strtolower($type), ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'enum', 'set', 'json'], true);
    }

    private static function matchAny($name, array $patterns)
    {
        foreach ($patterns as $p) {
            if ($p === $name || (strpos($p, '*') !== false && fnmatch($p, $name))) {
                return true;
            }
        }

        return false;
    }

    private function write($s)
    {
        $this->buffer .= $s;
        if (strlen($this->buffer) >= self::FLUSH_BYTES) {
            $this->flush(false);
        }
    }

    private function flush($final)
    {
        if ($this->buffer !== '' || $final) {
            $this->stats['bytes'] += strlen($this->buffer);
            call_user_func($this->out, $this->buffer, $final);
            $this->buffer = '';
        }
    }
}
