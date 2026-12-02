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

class LmnMcpSqlException extends Exception
{
}

/**
 * Static validation of user supplied SQL.
 *
 * This is ONE of three layers. The others are a READ ONLY database session
 * (MySQL 5.6.5+ / MariaDB 10.0+) and, optionally, a dedicated MySQL user with
 * SELECT privilege only. Do not rely on this class alone.
 */
class LmnMcpSqlGuard
{
    const ALLOWED_FIRST = ['SELECT', 'WITH', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN'];

    /**
     * @return array{sql: string, type: string}
     *
     * @throws LmnMcpSqlException
     */
    public static function validate($sql)
    {
        if (!is_string($sql) || trim($sql) === '') {
            throw new LmnMcpSqlException('Query is empty.');
        }
        if (strlen($sql) > 100000) {
            throw new LmnMcpSqlException('Query is too long (max 100 kB).');
        }

        // Version without comments (literals kept) is what gets executed.
        $clean = self::trimEnd(self::strip($sql, false));
        // Version without comments AND literals is what gets inspected.
        $blank = self::trimEnd(self::strip($sql, true));

        if ($blank === '') {
            throw new LmnMcpSqlException('Query is empty.');
        }
        if (strpos($blank, ';') !== false) {
            throw new LmnMcpSqlException('Only one statement per call is allowed.');
        }

        $norm = preg_replace('/\s+/', ' ', strtoupper($blank));
        if (!preg_match('/^[\s(]*([A-Z]+)/', $norm, $m)) {
            throw new LmnMcpSqlException('Cannot determine statement type.');
        }
        $type = $m[1];
        if (!in_array($type, self::ALLOWED_FIRST, true)) {
            throw new LmnMcpSqlException('Only SELECT, WITH, SHOW, DESCRIBE and EXPLAIN are allowed. Data changes are never executed by this connector.');
        }

        // SHOW cannot modify anything and legitimately contains words like CREATE.
        if ($type !== 'SHOW') {
            self::assertNoForbidden($norm);
        }

        return ['sql' => $clean, 'type' => $type];
    }

    private static function assertNoForbidden($norm)
    {
        $rules = [
            // INSERT()/REPLACE() are also string functions; the statements are not followed by "(".
            '/\b(INSERT|UPDATE|DELETE|REPLACE)\b(?!\s*\()/' => 'Data modification keywords are not allowed (%s).',
            '/\b(DROP|ALTER|CREATE|TRUNCATE|RENAME|GRANT|REVOKE|HANDLER|CALL|PREPARE|EXECUTE|DEALLOCATE|KILL|SHUTDOWN|FLUSH|RESET|PURGE|INSTALL|UNINSTALL|LOAD|LOCK|UNLOCK)\b/' => 'Keyword %s is not allowed. Use backticks if it is a column name.',
            '/\b(INTO|OUTFILE|DUMPFILE)\b/' => 'SELECT ... %s is not allowed.',
            '/\b(LOAD_FILE|SLEEP|BENCHMARK|GET_LOCK|RELEASE_LOCK|RELEASE_ALL_LOCKS|IS_FREE_LOCK|IS_USED_LOCK|MASTER_POS_WAIT|SOURCE_POS_WAIT|WAIT_FOR_EXECUTED_GTID_SET|WAIT_UNTIL_SQL_THREAD_AFTER_GTIDS|SYS_EXEC|SYS_EVAL)\s*\(/' => 'Function %s() is not allowed.',
        ];
        foreach ($rules as $pattern => $message) {
            if (preg_match($pattern, $norm, $m)) {
                throw new LmnMcpSqlException(sprintf($message, $m[1]));
            }
        }
    }

    private static function trimEnd($sql)
    {
        return rtrim(trim($sql), "; \t\r\n");
    }

    /**
     * Removes comments. With $blankLiterals, string literals become '' and
     * quoted identifiers become `x`, so keywords inside them are ignored.
     *
     * @throws LmnMcpSqlException
     */
    public static function strip($sql, $blankLiterals)
    {
        $out = '';
        $len = strlen($sql);
        $i = 0;
        while ($i < $len) {
            $c = $sql[$i];
            $n = $i + 1 < $len ? $sql[$i + 1] : '';

            // "-- " comment (MySQL requires whitespace after --) and "#" comment.
            if (($c === '-' && $n === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) || $c === '#') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $len : $end;
                $out .= ' ';
                continue;
            }
            if ($c === '/' && $n === '*') {
                if ($i + 2 < $len && $sql[$i + 2] === '!') {
                    throw new LmnMcpSqlException('Executable comments (/*! ... */) are not allowed.');
                }
                $end = strpos($sql, '*/', $i + 2);
                if ($end === false) {
                    throw new LmnMcpSqlException('Unterminated comment.');
                }
                $i = $end + 2;
                $out .= ' ';
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $j = $i + 1;
                $closed = false;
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
                        $closed = true;
                        break;
                    }
                    ++$j;
                }
                if (!$closed) {
                    throw new LmnMcpSqlException('Unterminated quoted string or identifier.');
                }
                if ($blankLiterals) {
                    $out .= $c === '`' ? '`x`' : $c . $c;
                } else {
                    $out .= substr($sql, $i, $j - $i + 1);
                }
                $i = $j + 1;
                continue;
            }
            $out .= $c;
            ++$i;
        }

        return $out;
    }
}
