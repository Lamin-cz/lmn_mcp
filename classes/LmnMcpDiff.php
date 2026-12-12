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
 * Line diff (Myers) rendered as unified-diff hunks, for the module upload review.
 */
class LmnMcpDiff
{
    const MAX_EDIT_DISTANCE = 3000;

    /**
     * @return array{hunks: array[], added: int, removed: int, too_large: bool}
     *               each hunk: ['header' => '@@ -a,b +c,d @@', 'lines' => [['type' => ' |-|+', 'text' => string], ...]]
     */
    public static function unified($old, $new, $context = 3)
    {
        $a = self::lines($old);
        $b = self::lines($new);

        // Common prefix and suffix are cheap and usually most of a file.
        $start = 0;
        $na = count($a);
        $nb = count($b);
        while ($start < $na && $start < $nb && $a[$start] === $b[$start]) {
            ++$start;
        }
        $endA = $na;
        $endB = $nb;
        while ($endA > $start && $endB > $start && $a[$endA - 1] === $b[$endB - 1]) {
            --$endA;
            --$endB;
        }
        $ops = self::myers(array_slice($a, $start, $endA - $start), array_slice($b, $start, $endB - $start));
        if ($ops === null) {
            return ['hunks' => [], 'added' => $nb, 'removed' => $na, 'too_large' => true];
        }

        // Full edit script with line numbers: [type, oldLine (1-based) | null, newLine | null, text]
        $script = [];
        for ($i = 0; $i < $start; ++$i) {
            $script[] = [' ', $i + 1, $i + 1, $a[$i]];
        }
        $ia = $start;
        $ib = $start;
        foreach ($ops as $op) {
            if ($op === ' ') {
                $script[] = [' ', $ia + 1, $ib + 1, $a[$ia]];
                ++$ia;
                ++$ib;
            } elseif ($op === '-') {
                $script[] = ['-', $ia + 1, null, $a[$ia]];
                ++$ia;
            } else {
                $script[] = ['+', null, $ib + 1, $b[$ib]];
                ++$ib;
            }
        }
        for ($i = $endA, $j = $endB; $i < $na; ++$i, ++$j) {
            $script[] = [' ', $i + 1, $j + 1, $a[$i]];
        }

        return self::hunks($script, $context);
    }

    private static function lines($text)
    {
        $text = str_replace(["\r\n", "\r"], "\n", (string) $text);
        if ($text === '') {
            return [];
        }
        $lines = explode("\n", $text);
        if (end($lines) === '') {
            array_pop($lines);
        }

        return $lines;
    }

    /**
     * @return string[]|null operations ' ', '-', '+' or null when the files differ too much
     */
    private static function myers(array $a, array $b)
    {
        $n = count($a);
        $m = count($b);
        if ($n === 0) {
            return array_fill(0, $m, '+');
        }
        if ($m === 0) {
            return array_fill(0, $n, '-');
        }
        $max = min($n + $m, self::MAX_EDIT_DISTANCE);
        $v = [1 => 0];
        $trace = [];
        for ($d = 0; $d <= $max; ++$d) {
            $trace[] = $v;
            for ($k = -$d; $k <= $d; $k += 2) {
                if ($k === -$d || ($k !== $d && $v[$k - 1] < $v[$k + 1])) {
                    $x = $v[$k + 1];
                } else {
                    $x = $v[$k - 1] + 1;
                }
                $y = $x - $k;
                while ($x < $n && $y < $m && $a[$x] === $b[$y]) {
                    ++$x;
                    ++$y;
                }
                $v[$k] = $x;
                if ($x >= $n && $y >= $m) {
                    return self::backtrack($trace, $n, $m, $d);
                }
            }
        }

        return null;
    }

    private static function backtrack(array $trace, $n, $m, $dEnd)
    {
        $ops = [];
        $x = $n;
        $y = $m;
        for ($d = $dEnd; $d > 0; --$d) {
            $v = $trace[$d];
            $k = $x - $y;
            if ($k === -$d || ($k !== $d && $v[$k - 1] < $v[$k + 1])) {
                $prevK = $k + 1;
            } else {
                $prevK = $k - 1;
            }
            $prevX = $v[$prevK];
            $prevY = $prevX - $prevK;
            while ($x > $prevX && $y > $prevY) {
                $ops[] = ' ';
                --$x;
                --$y;
            }
            $ops[] = $x === $prevX ? '+' : '-';
            $x = $prevX;
            $y = $prevY;
        }
        while ($x > 0 && $y > 0) {
            $ops[] = ' ';
            --$x;
            --$y;
        }

        return array_reverse($ops);
    }

    private static function hunks(array $script, $context)
    {
        $added = 0;
        $removed = 0;
        $changed = [];
        foreach ($script as $i => $s) {
            if ($s[0] !== ' ') {
                $changed[] = $i;
                if ($s[0] === '+') {
                    ++$added;
                } else {
                    ++$removed;
                }
            }
        }
        $hunks = [];
        $count = count($script);
        $idx = 0;
        while ($idx < count($changed)) {
            $from = max(0, $changed[$idx] - $context);
            $to = min($count - 1, $changed[$idx] + $context);
            // Merge changes whose context overlaps.
            while ($idx + 1 < count($changed) && $changed[$idx + 1] - $context <= $to + 1) {
                ++$idx;
                $to = min($count - 1, $changed[$idx] + $context);
            }
            ++$idx;
            $lines = [];
            $oldStart = null;
            $newStart = null;
            $oldLen = 0;
            $newLen = 0;
            for ($i = $from; $i <= $to; ++$i) {
                list($type, $ol, $nl, $text) = $script[$i];
                $lines[] = ['type' => $type, 'text' => $text];
                if ($ol !== null) {
                    $oldStart = $oldStart === null ? $ol : $oldStart;
                    ++$oldLen;
                }
                if ($nl !== null) {
                    $newStart = $newStart === null ? $nl : $newStart;
                    ++$newLen;
                }
            }
            $hunks[] = [
                'header' => '@@ -' . ($oldStart === null ? 0 : $oldStart) . ',' . $oldLen . ' +' . ($newStart === null ? 0 : $newStart) . ',' . $newLen . ' @@',
                'lines' => $lines,
            ];
        }

        return ['hunks' => $hunks, 'added' => $added, 'removed' => $removed, 'too_large' => false];
    }
}
