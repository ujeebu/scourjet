<?php
namespace Taphra\Ai\Builder;

/**
 * Line diff for the AI builder's approval prompts.
 *
 * Every changed line is included (nothing is cut off); unchanged lines are
 * kept only around changes, as in a unified diff. Common leading and
 * trailing lines are matched first; the middle part is aligned with a
 * longest common subsequence when it is small enough, and otherwise shown
 * as the old lines removed followed by the new lines added (still the whole
 * change, only less compact).
 */
final class TextDiff
{
    /** Largest middle part (old lines times new lines) aligned line by line. */
    private const LCS_LIMIT = 250_000;

    /**
     * @return string[] lines: "@@ -a,b +c,d @@", "  same", "- removed", "+ added"
     */
    public static function unified(string $old, string $new, int $context = 3): array
    {
        $ops = self::ops(self::lines($old), self::lines($new));

        // Mark which op indexes to show: every change plus $context lines around it.
        $show = [];
        foreach ($ops as $i => [$op]) {
            if ($op !== ' ') {
                for ($j = max(0, $i - $context); $j <= min(count($ops) - 1, $i + $context); $j++) {
                    $show[$j] = true;
                }
            }
        }
        if ($show === []) {
            return [];
        }

        $out    = [];
        $oldNo  = 1;
        $newNo  = 1;
        $hunk   = [];
        $hStart = null;

        foreach ($ops as $i => [$op, $line]) {
            if (isset($show[$i])) {
                $hStart ??= [$oldNo, $newNo];
                $hunk[] = ($op === ' ' ? '  ' : $op . ' ') . $line;
            } else {
                self::flushHunk($out, $hunk, $hStart);
            }
            if ($op !== '+') {
                $oldNo++;
            }
            if ($op !== '-') {
                $newNo++;
            }
        }
        self::flushHunk($out, $hunk, $hStart);

        return $out;
    }

    /**
     * Appends the pending hunk (header and lines) to $out and starts a new one.
     *
     * @param string[]            $out
     * @param string[]            $hunk
     * @param array{int,int}|null $hStart old and new line numbers where the hunk starts
     */
    private static function flushHunk(array &$out, array &$hunk, ?array &$hStart): void
    {
        if ($hunk === [] || $hStart === null) {
            return;
        }
        [$oStart, $nStart] = $hStart;
        $oCount = $nCount = 0;
        foreach ($hunk as $line) {
            if ($line[0] !== '+') {
                $oCount++;
            }
            if ($line[0] !== '-') {
                $nCount++;
            }
        }
        $out[] = sprintf('@@ -%d,%d +%d,%d @@', $oStart, $oCount, $nStart, $nCount);
        foreach ($hunk as $line) {
            $out[] = $line;
        }
        $hunk   = [];
        $hStart = null;
    }

    /** @return string[] */
    private static function lines(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $lines = explode("\n", str_replace("\r\n", "\n", $text));
        if (end($lines) === '') {
            array_pop($lines);
        }
        return $lines;
    }

    /**
     * @param  string[] $a
     * @param  string[] $b
     * @return array<int, array{0:string, 1:string}>  [' '|'-'|'+', line]
     */
    private static function ops(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);

        $prefix = 0;
        while ($prefix < $n && $prefix < $m && $a[$prefix] === $b[$prefix]) {
            $prefix++;
        }
        $suffix = 0;
        while ($suffix < $n - $prefix && $suffix < $m - $prefix && $a[$n - 1 - $suffix] === $b[$m - 1 - $suffix]) {
            $suffix++;
        }

        $ops = [];
        for ($i = 0; $i < $prefix; $i++) {
            $ops[] = [' ', $a[$i]];
        }
        foreach (self::middle(array_slice($a, $prefix, $n - $prefix - $suffix), array_slice($b, $prefix, $m - $prefix - $suffix)) as $op) {
            $ops[] = $op;
        }
        for ($i = $n - $suffix; $i < $n; $i++) {
            $ops[] = [' ', $a[$i]];
        }
        return $ops;
    }

    /**
     * @param  string[] $a
     * @param  string[] $b
     * @return array<int, array{0:string, 1:string}>
     */
    private static function middle(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        if ($n === 0 || $m === 0 || $n * $m > self::LCS_LIMIT) {
            return array_merge(
                array_map(static fn(string $l): array => ['-', $l], $a),
                array_map(static fn(string $l): array => ['+', $l], $b)
            );
        }

        // Longest common subsequence lengths, computed from the end.
        $len = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $len[$i][$j] = $a[$i] === $b[$j]
                    ? $len[$i + 1][$j + 1] + 1
                    : max($len[$i + 1][$j], $len[$i][$j + 1]);
            }
        }

        $ops = [];
        $i = $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $ops[] = [' ', $a[$i]];
                $i++;
                $j++;
            } elseif ($len[$i + 1][$j] >= $len[$i][$j + 1]) {
                $ops[] = ['-', $a[$i++]];
            } else {
                $ops[] = ['+', $b[$j++]];
            }
        }
        while ($i < $n) {
            $ops[] = ['-', $a[$i++]];
        }
        while ($j < $m) {
            $ops[] = ['+', $b[$j++]];
        }
        return $ops;
    }
}
