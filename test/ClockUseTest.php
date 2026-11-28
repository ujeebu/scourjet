<?php
namespace App\Test;

use PHPUnit\Framework\TestCase;

/**
 * The engine reads the time through App\Lib\Clock only (app/Lib and app/Console): no time(), no
 * microtime(), and no gmdate, date, idate or strtotime without a timestamp (they would read the
 * time themselves), nor any other function or DateTime that reads now. A replay runs that clock at
 * its recording's time; a read that went around it would make the replay depend on the day it runs,
 * as a page's "5 days ago" once did (remote-jobs-canary lost its judge's answer after a midnight).
 * hrtime() is monotonic (durations only) and allowed.
 */
final class ClockUseTest extends TestCase
{
    private const DIRS = ['app/Lib', 'app/Console'];

    public function test_nothing_in_the_engine_reads_the_time_but_the_clock(): void
    {
        $root = dirname(__DIR__);
        $found = [];
        foreach (self::DIRS as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $path = $f->getPathname();
                if (!str_ends_with($path, '.php') || $path === "$root/app/Lib/Clock.php") { continue; }
                foreach (self::reads((string) file_get_contents($path)) as [$line, $what]) {
                    $found[] = substr($path, strlen($root) + 1) . ":$line: $what";
                }
            }
        }
        sort($found);
        $this->assertSame([], $found, "read the time through App\\Lib\\Clock (Clock::now(), Clock::micro(), gmdate(\$f, Clock::now()), strtotime(\$s, Clock::now())):\n" . implode("\n", $found));
    }

    public function test_the_check_finds_every_way_of_reading_the_time(): void
    {
        $src = <<<'PHP'
            <?php
            $a = time();
            $b = \microtime(true);
            $c = gmdate('Y-m-d');
            $d = date('Y');
            $e = strtotime('5 days ago');
            $f = idate('Y');
            $g = mktime(0, 0, 0);
            $h = new \DateTimeImmutable();
            $i = new \DateTime('now', new \DateTimeZone('UTC'));
            $j = date_create();
            $k = getdate();
            PHP;
        $this->assertSame([2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12], array_column(self::reads($src), 0));
        $ok = <<<'PHP'
            <?php
            $a = Clock::now();
            $b = gmdate('Y-m-d', Clock::now());
            $c = strtotime($s, Clock::now());
            $d = $x->time();
            $e = Foo::date('Y');
            $f = gmmktime(0, 0, 0, 1, 15, 2026);
            $g = new \DateTimeImmutable('@' . $t);
            $h = hrtime(true);
            function time(): int { return 0; }
            $i = new Foo(time: 3);
            // time() in a comment
            PHP;
        $this->assertSame([], self::reads($ok));
    }

    /**
     * The reads of the time in a PHP source: [line, what]. A call is a function name (or a fully
     * qualified one) followed by its arguments, not a method, a static call or a declaration.
     *
     * @return list<array{0: int, 1: string}>
     */
    private static function reads(string $src): array
    {
        $tokens = token_get_all($src);
        $n = count($tokens);
        $skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
        $sig = static function (int $i, int $step) use ($tokens, $n, $skip): int {
            for ($j = $i + $step; $j >= 0 && $j < $n; $j += $step) {
                if (!is_array($tokens[$j]) || !in_array($tokens[$j][0], $skip, true)) { return $j; }
            }
            return -1;
        };
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || !in_array($t[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) { continue; }
            $name = strtolower(ltrim($t[1], '\\'));
            $p = $sig($i, -1);
            $prev = $p >= 0 && is_array($tokens[$p]) ? $tokens[$p][0] : null;
            $o = $sig($i, 1);
            if ($o < 0 || $tokens[$o] !== '(') { continue; }
            [$args, $first] = self::args($tokens, $o);
            if (in_array($name, ['datetime', 'datetimeimmutable'], true)) {
                if ($prev === T_NEW && ($args === 0 || strtolower(trim($first, '\'"')) === 'now')) { $out[] = [$t[2], "new {$t[1]}()"]; }
                continue;
            }
            if (in_array($prev, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST], true)) { continue; }
            $reads = match ($name) {
                'time', 'microtime' => true,
                'date', 'gmdate', 'idate', 'strtotime' => $args < 2,
                'mktime', 'gmmktime' => $args < 6,
                'getdate', 'localtime', 'date_create', 'date_create_immutable' => $args === 0 || strtolower(trim($first, '\'"')) === 'now',
                default => false,
            };
            if ($reads) { $out[] = [$t[2], "$name() with $args argument(s)"]; }
        }
        return $out;
    }

    /**
     * The number of arguments of the call whose '(' is at $open, and its first argument's text.
     *
     * @param list<mixed> $tokens
     * @return array{0: int, 1: string}
     */
    private static function args(array $tokens, int $open): array
    {
        $depth = 0;
        $commas = 0;
        $any = false;
        $first = '';
        for ($j = $open, $n = count($tokens); $j < $n; $j++) {
            $x = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
            $id = is_array($tokens[$j]) ? $tokens[$j][0] : null;
            if (in_array($x, ['(', '['], true) || $x === '{' || in_array($id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                if (++$depth === 1) { continue; }
            } elseif (in_array($x, [')', ']', '}'], true)) {
                if (--$depth === 0) { break; }
            }
            if ($depth === 1 && $x === ',') { $commas++; continue; }
            if (!in_array($id, [T_WHITESPACE, T_COMMENT], true)) {
                $any = true;
                if ($commas === 0) { $first .= $x; }
            }
        }
        return [$any ? $commas + 1 : 0, $first];
    }
}
