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
 * Keeps personal-data columns from leaving the shop under another name.
 *
 * Output columns are masked by their name (LmnMcpMasker). That alone is easy to
 * bypass: "email AS e", "CONCAT(firstname, ' ', lastname)", GROUP_CONCAT, a UNION
 * or a derived table all return personal data under a harmless name. This class
 * reads the statement and, for every item of every SELECT list that touches a
 * personal column:
 *
 *  - a direct reference ("email", "c.email", "c.email AS email") is allowed,
 *    the output keeps the column name and is masked by name;
 *  - COUNT(...) is allowed (a number);
 *  - anything else in the OUTERMOST SELECT gets its output position masked;
 *  - anything else in a sub-query, derived table or CTE is rejected, because
 *    its result can surface under any name;
 *  - a UNION/INTERSECT/EXCEPT touching personal columns is rejected.
 *
 * Personal columns in WHERE, JOIN ... ON, GROUP BY, ORDER BY stay usable. That
 * makes the filter a privacy safeguard, not a hard boundary (a WHERE clause can
 * test values). The hard boundary is a MySQL user without SELECT on those columns.
 */
class LmnMcpPiiGuard
{
    const CLAUSE_END = [
        'from', 'where', 'group', 'having', 'order', 'limit', 'union', 'intersect', 'except',
        'window', 'into', 'for', 'lock', 'procedure',
    ];
    const SELECT_MODIFIERS = [
        'all', 'distinct', 'distinctrow', 'high_priority', 'straight_join', 'sql_small_result',
        'sql_big_result', 'sql_buffer_result', 'sql_no_cache', 'sql_cache', 'sql_calc_found_rows',
    ];
    const FROM_END = [
        'where', 'group', 'having', 'order', 'limit', 'union', 'intersect', 'except', 'window',
        'into', 'for', 'lock', 'procedure', 'select',
    ];
    const NOT_ALIAS = [
        'where', 'join', 'left', 'right', 'inner', 'outer', 'cross', 'natural', 'straight_join',
        'on', 'using', 'group', 'having', 'order', 'limit', 'union', 'intersect', 'except',
        'window', 'into', 'for', 'lock', 'procedure', 'force', 'use', 'ignore', 'partition',
        'as', 'select', 'from', 'and', 'or', 'not', 'set', 'with', 'lateral',
    ];

    /** @var LmnMcpMasker */
    private $masker;
    private $prefix;

    /** @var array[] */
    private $tokens = [];
    /** @var string[] table names (without prefix) read by the query */
    private $tables = [];
    /** @var array alias/table name (lower case) => table name without prefix */
    private $aliases = [];

    public function __construct(LmnMcpMasker $masker, $prefix)
    {
        $this->masker = $masker;
        $this->prefix = strtolower((string) $prefix);
    }

    /**
     * @param string $sql statement already accepted by LmnMcpSqlGuard
     *
     * @return array{mask_indexes: int[], tables: string[]}
     *
     * @throws LmnMcpSqlException
     */
    public function analyze($sql)
    {
        $result = ['mask_indexes' => [], 'tables' => []];
        if (!$this->masker->isPiiEnabled()) {
            return $result;
        }

        $this->tokens = self::tokenize(LmnMcpSqlGuard::strip($sql, false));
        $this->tables = [];
        $this->aliases = [];
        $this->collectTables();
        $result['tables'] = array_values(array_unique($this->tables));

        $first = $this->firstWord();
        if (!in_array($first, ['select', 'with'], true)) {
            return $result; // SHOW / DESCRIBE / EXPLAIN return no table data
        }

        $hasSetOp = false;
        $anyPii = false;
        foreach ($this->tokens as $k => $t) {
            if ($t['type'] === 'word' && in_array($t['lc'], ['union', 'intersect', 'except'], true)) {
                $hasSetOp = true;
            }
            if (!$anyPii && $this->piiRefAt($k) !== null) {
                $anyPii = true;
            }
        }
        if (!$anyPii) {
            return $result;
        }
        if ($hasSetOp) {
            throw new LmnMcpSqlException('UNION/INTERSECT/EXCEPT cannot be combined with personal data columns (' . implode(', ', $this->piiNames()) . '). Run the parts as separate queries.');
        }

        $outer = $this->outermostSelect();
        foreach ($this->tokens as $k => $t) {
            if ($t['type'] !== 'word' || $t['lc'] !== 'select' || $this->isPredicateSubquery($k)) {
                continue;
            }
            $items = $this->selectItems($k);
            $hasStar = false;
            foreach ($items as $item) {
                if ($this->isStar($item)) {
                    $hasStar = true;
                }
            }
            foreach ($items as $pos => $item) {
                $pii = $this->piiInRange($item[0], $item[1]);
                if (!$pii || $this->isDirect($item[0], $item[1]) || $this->isCount($item[0], $item[1])) {
                    continue;
                }
                if ($k === $outer && !$hasStar) {
                    $result['mask_indexes'][] = $pos;
                    continue;
                }
                throw new LmnMcpSqlException(sprintf(
                    'Personal data column "%s" is used in an expression inside a %s. Select it directly (it is returned masked) or use COUNT(); filtering in WHERE/JOIN works normally.',
                    $pii,
                    $k === $outer ? 'SELECT list that also contains *' : 'sub-query, derived table or CTE'
                ));
            }
        }

        return $result;
    }

    // ------------------------------------------------------------ tokenizer

    /**
     * Tokens: word (keyword or identifier), qid (`quoted identifier`), str, num, var, op.
     * Each token carries the parenthesis depth it sits at.
     */
    private static function tokenize($sql)
    {
        $tokens = [];
        $len = strlen($sql);
        $depth = 0;
        $i = 0;
        while ($i < $len) {
            $c = $sql[$i];
            if (ctype_space($c)) {
                ++$i;
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $j = $i + 1;
                while ($j < $len) {
                    if ($sql[$j] === '\\' && $c !== '`') {
                        $j += 2;
                        continue;
                    }
                    if ($sql[$j] === $c) {
                        if ($j + 1 < $len && $sql[$j + 1] === $c) {
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    ++$j;
                }
                $raw = substr($sql, $i + 1, $j - $i - 1);
                if ($c === '`') {
                    $name = str_replace('``', '`', $raw);
                    $tokens[] = ['type' => 'qid', 'lc' => strtolower($name), 'depth' => $depth];
                } else {
                    $tokens[] = ['type' => 'str', 'lc' => '', 'depth' => $depth];
                }
                $i = $j + 1;
                continue;
            }
            if ($c === '@') {
                $j = $i + 1;
                while ($j < $len && (ctype_alnum($sql[$j]) || strpos('_$.@', $sql[$j]) !== false)) {
                    ++$j;
                }
                $tokens[] = ['type' => 'var', 'lc' => strtolower(substr($sql, $i, $j - $i)), 'depth' => $depth];
                $i = $j;
                continue;
            }
            if (ctype_alpha($c) || $c === '_' || $c === '$' || ord($c) > 127) {
                $j = $i + 1;
                while ($j < $len && (ctype_alnum($sql[$j]) || $sql[$j] === '_' || $sql[$j] === '$' || ord($sql[$j]) > 127)) {
                    ++$j;
                }
                $tokens[] = ['type' => 'word', 'lc' => strtolower(substr($sql, $i, $j - $i)), 'depth' => $depth];
                $i = $j;
                continue;
            }
            if (ctype_digit($c)) {
                $j = $i + 1;
                while ($j < $len && (ctype_alnum($sql[$j]) || $sql[$j] === '_' || $sql[$j] === '.')) {
                    ++$j;
                }
                $word = substr($sql, $i, $j - $i);
                // 1abc is a valid identifier in MySQL; 12, 1.5, 1e3, 0x1F are numbers.
                $isNumber = preg_match('/^(\d+(\.\d*)?(e[+-]?\d+)?|0x[0-9a-f]+|0b[01]+)$/i', $word);
                $tokens[] = ['type' => $isNumber ? 'num' : 'word', 'lc' => strtolower($word), 'depth' => $depth];
                $i = $j;
                continue;
            }
            if ($c === ')') {
                $depth = max(0, $depth - 1);
            }
            $tokens[] = ['type' => 'op', 'lc' => $c, 'depth' => $depth];
            if ($c === '(') {
                ++$depth;
            }
            ++$i;
        }

        return $tokens;
    }

    private function isIdent($k)
    {
        return isset($this->tokens[$k]) && ($this->tokens[$k]['type'] === 'word' || $this->tokens[$k]['type'] === 'qid');
    }

    private function isOp($k, $op)
    {
        return isset($this->tokens[$k]) && $this->tokens[$k]['type'] === 'op' && $this->tokens[$k]['lc'] === $op;
    }

    private function isWord($k, $word)
    {
        return isset($this->tokens[$k]) && $this->tokens[$k]['type'] === 'word' && $this->tokens[$k]['lc'] === $word;
    }

    private function firstWord()
    {
        foreach ($this->tokens as $t) {
            if ($t['type'] === 'word') {
                return $t['lc'];
            }
            if ($t['type'] !== 'op' || $t['lc'] !== '(') {
                return '';
            }
        }

        return '';
    }

    // --------------------------------------------------------------- tables

    private function stripPrefix($name)
    {
        if ($this->prefix !== '' && strpos($name, $this->prefix) === 0) {
            return substr($name, strlen($this->prefix));
        }

        return $name;
    }

    /**
     * Finds table references after FROM / JOIN / "," (inside FROM) with their aliases.
     */
    private function collectTables()
    {
        $n = count($this->tokens);
        $inFrom = [];
        for ($k = 0; $k < $n; ++$k) {
            $t = $this->tokens[$k];
            $d = $t['depth'];
            if ($t['type'] === 'word' && $t['lc'] === 'from') {
                $inFrom[$d] = true;
                $this->readTableRef($k + 1);
                continue;
            }
            if ($t['type'] === 'word' && in_array($t['lc'], self::FROM_END, true)) {
                $inFrom[$d] = false;
                continue;
            }
            if ($t['type'] === 'word' && $t['lc'] === 'join') {
                $this->readTableRef($k + 1);
                continue;
            }
            if ($t['type'] === 'op' && $t['lc'] === ',' && !empty($inFrom[$d])) {
                $this->readTableRef($k + 1);
            }
        }
    }

    private function readTableRef($k)
    {
        if (!$this->isIdent($k)) {
            return; // derived table "(SELECT ...)" or something unusual
        }
        $name = $this->tokens[$k]['lc'];
        $end = $k;
        if ($this->isOp($k + 1, '.') && $this->isIdent($k + 2)) { // db.table
            $name = $this->tokens[$k + 2]['lc'];
            $end = $k + 2;
        }
        $table = $this->stripPrefix($name);
        $this->tables[] = $table;
        $this->aliases[$name] = $table;
        $this->aliases[$table] = $table;

        $a = $end + 1;
        if ($this->isWord($a, 'as')) {
            ++$a;
        }
        if ($this->isIdent($a) && !in_array($this->tokens[$a]['lc'], self::NOT_ALIAS, true)) {
            $this->aliases[$this->tokens[$a]['lc']] = $table;
        }
    }

    // ---------------------------------------------------- column references

    /**
     * When token $k is the column part of a personal-data column reference, returns
     * the column name, otherwise null.
     */
    private function piiRefAt($k)
    {
        if (!$this->isIdent($k)) {
            return null;
        }
        // A function name, not a column.
        if ($this->tokens[$k]['type'] === 'word' && $this->isOp($k + 1, '(')) {
            return null;
        }
        // Only the last part of a qualified name is the column.
        if ($this->isOp($k + 1, '.')) {
            return null;
        }
        $column = $this->tokens[$k]['lc'];
        $table = null;
        if ($this->isOp($k - 1, '.') && $this->isIdent($k - 2)) {
            $qualifier = $this->tokens[$k - 2]['lc'];
            $table = isset($this->aliases[$qualifier]) ? $this->aliases[$qualifier] : null;
            if ($table === null) {
                // Alias of a derived table / CTE: decide by the column name alone.
                return $this->masker->isPiiColumn($column, null, $this->tables) ? $column : null;
            }
        }

        return $this->masker->isPiiColumn($column, $table, $this->tables) ? $column : null;
    }

    private function piiInRange($from, $to)
    {
        for ($k = $from; $k <= $to; ++$k) {
            $col = $this->piiRefAt($k);
            if ($col !== null) {
                return $col;
            }
        }

        return null;
    }

    private function piiNames()
    {
        $names = [];
        foreach (array_keys($this->tokens) as $k) {
            $col = $this->piiRefAt($k);
            if ($col !== null) {
                $names[$col] = true;
            }
        }

        return array_keys($names);
    }

    // --------------------------------------------------------- select lists

    /**
     * "IN (SELECT ...)", "EXISTS (SELECT ...)", "= ANY (SELECT ...)": the sub-query only
     * filters, its values never reach the output.
     */
    private function isPredicateSubquery($selectIdx)
    {
        if (!$this->isOp($selectIdx - 1, '(') || !isset($this->tokens[$selectIdx - 2])) {
            return false;
        }

        return $this->tokens[$selectIdx - 2]['type'] === 'word'
            && in_array($this->tokens[$selectIdx - 2]['lc'], ['in', 'exists', 'any', 'all', 'some'], true);
    }

    /** The SELECT whose columns are the result: the first one at depth 0. */
    private function outermostSelect()
    {
        foreach ($this->tokens as $k => $t) {
            if ($t['type'] === 'word' && $t['lc'] === 'select' && $t['depth'] === 0) {
                return $k;
            }
        }

        return -1;
    }

    /**
     * @return array[] list of [firstToken, lastToken] of each select-list item
     */
    private function selectItems($selectIdx)
    {
        $depth = $this->tokens[$selectIdx]['depth'];
        $n = count($this->tokens);
        $k = $selectIdx + 1;
        while ($k < $n && $this->tokens[$k]['type'] === 'word' && in_array($this->tokens[$k]['lc'], self::SELECT_MODIFIERS, true)) {
            ++$k;
        }
        $items = [];
        $start = $k;
        for (; $k < $n; ++$k) {
            $t = $this->tokens[$k];
            if ($t['depth'] < $depth) {
                break; // the ")" closing this sub-query
            }
            if ($t['depth'] !== $depth) {
                continue;
            }
            if ($t['type'] === 'word' && in_array($t['lc'], self::CLAUSE_END, true)) {
                break;
            }
            if ($t['type'] === 'op' && $t['lc'] === ',') {
                if ($k > $start) {
                    $items[] = [$start, $k - 1];
                }
                $start = $k + 1;
            }
        }
        if ($k > $start) {
            $items[] = [$start, $k - 1];
        }

        return $items;
    }

    private function isStar(array $item)
    {
        return $this->isOp($item[1], '*')
            && ($item[0] === $item[1] || $this->isOp($item[1] - 1, '.'));
    }

    /**
     * "col", "t.col", "db.t.col", optionally "AS name" / "name" where the output name
     * is itself a personal column name (so the output is masked by name).
     */
    private function isDirect($from, $to)
    {
        $k = $from;
        if (!$this->isIdent($k)) {
            return false;
        }
        while ($this->isOp($k + 1, '.') && $this->isIdent($k + 2)) {
            $k += 2;
        }
        $column = $this->tokens[$k]['lc'];
        if ($k === $to) {
            return true;
        }
        $a = $k + 1;
        if ($this->isWord($a, 'as')) {
            ++$a;
        }
        if ($a !== $to || !$this->isIdent($a)) {
            return false;
        }
        $alias = $this->tokens[$a]['lc'];

        return $alias === $column || $this->masker->isPiiColumn($alias, null, null);
    }

    /** "COUNT(...)" optionally followed by an alias. */
    private function isCount($from, $to)
    {
        if (!$this->isWord($from, 'count') || !$this->isOp($from + 1, '(')) {
            return false;
        }
        $depth = $this->tokens[$from + 1]['depth'];
        for ($k = $from + 2; $k <= $to; ++$k) {
            if ($this->isOp($k, ')') && $this->tokens[$k]['depth'] === $depth) {
                $rest = $to - $k;
                if ($rest === 0) {
                    return true;
                }
                if ($rest === 1) {
                    return $this->isIdent($to);
                }

                return $rest === 2 && $this->isWord($k + 1, 'as') && $this->isIdent($to);
            }
        }

        return false;
    }
}
