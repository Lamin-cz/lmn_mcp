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
 * Parses a proposed data change. Only single-table INSERT, UPDATE and DELETE are
 * accepted: that is what can be dry-run in a transaction, backed up row by row
 * and undone. DDL, multi-table statements and ON DUPLICATE KEY UPDATE are refused.
 */
class LmnMcpWriteGuard
{
    const IDENT = '(?:`[^`]+`|[A-Za-z0-9_$]+)';

    /**
     * @return array{
     *   sql: string, type: string, table: string, table_ref: string, alias: string|null,
     *   tail: string, has_where: bool, set_columns: string[], insert_select: string|null
     * }
     *
     * @throws LmnMcpSqlException
     */
    public static function parse($sql)
    {
        if (!is_string($sql) || trim($sql) === '') {
            throw new LmnMcpSqlException('Statement is empty.');
        }
        if (strlen($sql) > 100000) {
            throw new LmnMcpSqlException('Statement is too long (max 100 kB).');
        }
        $clean = rtrim(trim(LmnMcpSqlGuard::strip($sql, false)), "; \t\r\n");
        $blank = rtrim(trim(LmnMcpSqlGuard::strip($sql, true)), "; \t\r\n");
        if ($blank === '') {
            throw new LmnMcpSqlException('Statement is empty.');
        }
        if (strpos($blank, ';') !== false) {
            throw new LmnMcpSqlException('Only one statement per proposal is allowed.');
        }
        $norm = preg_replace('/\s+/', ' ', strtoupper($blank));
        self::assertNoForbidden($norm);

        // Same length as $clean: literals and everything inside parentheses blanked out,
        // so keyword offsets found here are valid in $clean.
        $top = strtoupper(self::topLevel($clean));

        if (preg_match('/^\s*UPDATE\s+(?:LOW_PRIORITY\s+)?(?:IGNORE\s+)?/', $top, $m)) {
            return self::parseUpdate($clean, $top, strlen($m[0]));
        }
        if (preg_match('/^\s*DELETE\s+(?:LOW_PRIORITY\s+)?(?:QUICK\s+)?(?:IGNORE\s+)?FROM\s+/', $top, $m)) {
            return self::parseDelete($clean, $top, strlen($m[0]));
        }
        if (preg_match('/^\s*DELETE\b/', $top)) {
            throw new LmnMcpSqlException('Only single-table DELETE FROM table WHERE ... is allowed.');
        }
        if (preg_match('/^\s*INSERT\s+(?:(?:LOW_PRIORITY|HIGH_PRIORITY|DELAYED)\s+)?(?:IGNORE\s+)?(?:INTO\s+)?/', $top, $m)) {
            return self::parseInsert($clean, $top, strlen($m[0]));
        }
        throw new LmnMcpSqlException('Only INSERT, UPDATE and DELETE on one table can be proposed. Schema changes (ALTER, CREATE...) are not supported.');
    }

    private static function parseUpdate($clean, $top, $start)
    {
        if (!preg_match('/\sSET\s/', $top, $m, PREG_OFFSET_CAPTURE, $start)) {
            throw new LmnMcpSqlException('UPDATE without SET.');
        }
        $setPos = $m[0][1];
        list($table, $alias) = self::tableRef(substr($clean, $start, $setPos - $start));
        $bodyStart = $setPos + strlen($m[0][0]);
        $tailPos = self::firstKeyword($top, ['WHERE', 'ORDER BY', 'LIMIT'], $bodyStart);
        $setList = substr($clean, $bodyStart, ($tailPos === null ? strlen($clean) : $tailPos) - $bodyStart);
        $setTop = substr($top, $bodyStart, strlen($setList));

        $columns = [];
        $offset = 0;
        foreach (explode(',', $setTop) as $part) {
            $assign = substr($setList, $offset, strlen($part));
            $offset += strlen($part) + 1;
            if (!preg_match('/^\s*(?:' . self::IDENT . '\s*\.\s*)?(' . self::IDENT . ')\s*=/', $assign, $c)) {
                throw new LmnMcpSqlException('Cannot read the SET list.');
            }
            $columns[] = strtolower(trim($c[1], '`'));
        }

        return self::result($clean, 'UPDATE', $table, $alias, $tailPos === null ? '' : substr($clean, $tailPos), self::firstKeyword($top, ['WHERE'], $bodyStart) !== null, array_values(array_unique($columns)), null);
    }

    private static function parseDelete($clean, $top, $start)
    {
        if (preg_match('/\sUSING\s/', $top)) {
            throw new LmnMcpSqlException('Multi-table DELETE ... USING is not allowed.');
        }
        $tailPos = self::firstKeyword($top, ['WHERE', 'ORDER BY', 'LIMIT'], $start);
        list($table, $alias) = self::tableRef(substr($clean, $start, ($tailPos === null ? strlen($clean) : $tailPos) - $start));

        return self::result($clean, 'DELETE', $table, $alias, $tailPos === null ? '' : substr($clean, $tailPos), self::firstKeyword($top, ['WHERE'], $start) !== null, [], null);
    }

    private static function parseInsert($clean, $top, $start)
    {
        if (!preg_match('/^(' . self::IDENT . ')/', substr($clean, $start), $m)) {
            throw new LmnMcpSqlException('Cannot read the table name.');
        }
        $table = self::identName($m[1]);
        if (preg_match('/^\s*\./', substr($clean, $start + strlen($m[1])))) {
            throw new LmnMcpSqlException('Use the table name without a database name.');
        }
        $rest = $start + strlen($m[1]);
        $select = null;
        // INSERT INTO t [(cols)] SELECT ... / WITH ...: remember the SELECT for counting.
        $upper = strtoupper($clean);
        if (!preg_match('/\G\s*(?:\([^)]*\)\s*)?(?:VALUES?|SET)\b/', $upper, $v, 0, $rest)) {
            if (!preg_match('/\G\s*(?:\([^)]*\)\s*)?((?:SELECT|WITH|\(\s*SELECT)\b[\s\S]*)$/', $upper, $s, 0, $rest)) {
                throw new LmnMcpSqlException('Expected VALUES, SET or SELECT after the table name.');
            }
            $select = substr($clean, strlen($clean) - strlen($s[1]));
        }

        return self::result($clean, 'INSERT', $table, null, '', false, [], $select);
    }

    private static function result($sql, $type, $table, $alias, $tail, $hasWhere, array $setColumns, $insertSelect)
    {
        return [
            'sql' => $sql,
            'type' => $type,
            'table' => $table,
            'table_ref' => '`' . $table . '`' . ($alias !== null ? ' AS `' . $alias . '`' : ''),
            'alias' => $alias,
            'tail' => trim($tail),
            'has_where' => $hasWhere,
            'set_columns' => $setColumns,
            'insert_select' => $insertSelect,
        ];
    }

    /**
     * "table", "`table`", "table alias", "table AS alias"; anything else (joins, commas,
     * database prefix, PARTITION) means a statement that cannot be undone reliably.
     */
    private static function tableRef($ref)
    {
        $ref = trim($ref);
        if (!preg_match('/^(' . self::IDENT . ')(?:\s+(?:AS\s+)?(' . self::IDENT . '))?$/i', $ref, $m)) {
            throw new LmnMcpSqlException('Only one table without joins can be changed (got "' . $ref . '"). Use a subquery in WHERE to filter by other tables.');
        }
        $alias = isset($m[2]) && $m[2] !== '' ? self::identName($m[2]) : null;
        if ($alias !== null && in_array(strtoupper($alias), ['SET', 'WHERE', 'ORDER', 'LIMIT', 'PARTITION'], true)) {
            throw new LmnMcpSqlException('Cannot read the table name.');
        }

        return [self::identName($m[1]), $alias];
    }

    private static function identName($ident)
    {
        return trim($ident, '`');
    }

    /**
     * Offset of the first of $keywords at the top level (outside literals and parentheses).
     */
    private static function firstKeyword($top, array $keywords, $from)
    {
        $best = null;
        foreach ($keywords as $kw) {
            $re = '/\b' . str_replace(' ', '\s+', $kw) . '\b/';
            if (preg_match($re, $top, $m, PREG_OFFSET_CAPTURE, $from) && ($best === null || $m[0][1] < $best)) {
                $best = $m[0][1];
            }
        }

        return $best;
    }

    /**
     * Copy of $sql (comments already removed) of the same length in which string literals,
     * quoted identifiers and everything inside parentheses are replaced by "_".
     */
    public static function topLevel($sql)
    {
        $out = $sql;
        $len = strlen($sql);
        $depth = 0;
        for ($i = 0; $i < $len; ++$i) {
            $c = $sql[$i];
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
                for ($k = $i; $k <= min($j, $len - 1); ++$k) {
                    $out[$k] = '_';
                }
                $i = $j;
                continue;
            }
            if ($c === '(') {
                ++$depth;
            } elseif ($c === ')') {
                --$depth;
                $out[$i] = '_';
                continue;
            }
            if ($depth > 0) {
                $out[$i] = '_';
            }
        }

        return $out;
    }

    private static function assertNoForbidden($norm)
    {
        if (preg_match('/\bON DUPLICATE KEY UPDATE\b/', $norm)) {
            throw new LmnMcpSqlException('INSERT ... ON DUPLICATE KEY UPDATE is not allowed (it can change existing rows that could not be undone). Use a separate UPDATE.');
        }
        $rules = [
            '/\b(DROP|ALTER|CREATE|TRUNCATE|RENAME|GRANT|REVOKE|HANDLER|CALL|PREPARE|EXECUTE|DEALLOCATE|KILL|SHUTDOWN|FLUSH|RESET|PURGE|INSTALL|UNINSTALL|LOAD|LOCK|UNLOCK|COMMIT|ROLLBACK|SAVEPOINT|START|BEGIN)\b/' => 'Keyword %s is not allowed. Use backticks if it is a column name.',
            '/\b(OUTFILE|DUMPFILE)\b/' => '%s is not allowed.',
            '/\b(LOAD_FILE|SLEEP|BENCHMARK|GET_LOCK|RELEASE_LOCK|RELEASE_ALL_LOCKS|IS_FREE_LOCK|IS_USED_LOCK|MASTER_POS_WAIT|SOURCE_POS_WAIT|SYS_EXEC|SYS_EVAL)\s*\(/' => 'Function %s() is not allowed.',
            '/\bFOR\s+(UPDATE|SHARE)\b/' => 'FOR %s is not allowed.',
        ];
        foreach ($rules as $pattern => $message) {
            if (preg_match($pattern, $norm, $m)) {
                throw new LmnMcpSqlException(sprintf($message, $m[1]));
            }
        }
        // Exactly one data-changing statement keyword (INSERT()/REPLACE() string functions excluded).
        preg_match_all('/\b(INSERT|UPDATE|DELETE|REPLACE)\b(?!\s*\()/', $norm, $all);
        if (count($all[1]) !== 1) {
            throw new LmnMcpSqlException(count($all[1]) === 0
                ? 'Only INSERT, UPDATE and DELETE can be proposed.'
                : 'Only one INSERT, UPDATE or DELETE per proposal; REPLACE is not supported.');
        }
    }
}
