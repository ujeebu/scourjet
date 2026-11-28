<?php
namespace App\Test\Eval;

use App\Lib\Engine\Store\Db;

/**
 * The engine v2 gate check: the database is reachable, the engine's own tests pass, and every
 * rule of the engine's contract (R1-R10) keeps a test.
 *
 * A test covers a rule by the `@covers-rule R<n>` line in its docblock (a string in a test body
 * does not count). R6 is covered by the action model's zero-yield rule, so all 10 have a test.
 */
final class EngineCheck
{
    /** The test directories the engine's tests are counted in. */
    public const TEST_DIRS = ['test/Engine', 'test/Eval/Bench'];

    /** @return array{metrics: array<string, array>, details: array<string, mixed>} */
    public static function measure(string $root): array
    {
        $tests = self::passingTests($root);
        $covered = self::coveredRules("$root/test");
        return self::metrics(self::dbOk(), $tests, count($covered)) + ['details' => ['rules' => $covered, 'missing' => array_values(array_diff(self::allRules(), $covered))]];
    }

    /** @return array{metrics: array<string, array>} */
    public static function metrics(int $dbOk, int $tests, int $rules): array
    {
        $m = static fn(int $v): array => ['value' => $v, 'better' => 'higher', 'tolerance' => 0];
        return ['metrics' => ['engine.db_ok' => $m($dbOk), 'engine.rules' => $m($rules), 'engine.tests' => $m($tests)]];
    }

    /** 1 when the database answers and a throwaway one can be created and dropped, else 0. */
    public static function dbOk(): int
    {
        if (Db::problem() !== null) { return 0; }
        try {
            [, $name] = Db::throwaway();   // one that is created but not reachable is dropped by throwaway() itself
        } catch (\Throwable) {
            return 0;
        }
        try {
            Db::drop($name);
            return 1;
        } catch (\Throwable) {
            return 0;   // a database left behind is not a healthy one
        }
    }

    /** The rules (R1-R10) with a `@covers-rule` annotation in a doc comment under $dir, sorted by number. @return list<string> */
    public static function coveredRules(string $dir): array
    {
        $found = [];
        $files = new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)), '/\.php$/');
        foreach ($files as $file) {
            foreach (\PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $t) {
                if ($t->id === T_DOC_COMMENT && preg_match_all('/@covers-rule\s+(R(?:10|[1-9]))\b/', $t->text, $m)) {
                    foreach ($m[1] as $rule) { $found[$rule] = true; }
                }
            }
        }
        $rules = array_keys($found);
        usort($rules, static fn(string $a, string $b): int => (int) substr($a, 1) <=> (int) substr($b, 1));
        return $rules;
    }

    /** How many of the rules have a test. */
    public static function rules(string $root): int
    {
        return count(self::coveredRules("$root/test"));
    }

    /** @return list<string> */
    private static function allRules(): array
    {
        return array_map(static fn(int $n): string => "R$n", range(1, 10));
    }

    /** The engine's tests that pass (not failed, errored or skipped), PHPUnit run in a child process. */
    private static function passingTests(string $root): int
    {
        $junit = sys_get_temp_dir() . '/sj_regression_engine_junit_' . getmypid() . '.xml';
        @unlink($junit);
        $dirs = array_map(static fn(string $d): string => escapeshellarg("$root/$d"), self::TEST_DIRS);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/vendor/bin/phpunit") . ' --log-junit ' . escapeshellarg($junit) . ' ' . implode(' ', $dirs) . ' 2>&1', $lines, $exit);
        if (!is_file($junit)) {
            throw new \RuntimeException("phpunit wrote no results for the engine's tests (exit $exit): " . implode("\n", array_slice($lines, -5)));
        }
        $xml = simplexml_load_file($junit);
        @unlink($junit);
        $passed = 0;
        foreach ($xml->xpath('//testcase') ?: [] as $tc) {
            if (!isset($tc->failure) && !isset($tc->error) && !isset($tc->skipped)) { $passed++; }
        }
        return $passed;
    }
}
