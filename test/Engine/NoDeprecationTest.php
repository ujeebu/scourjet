<?php

declare(strict_types=1);

namespace App\Test\Engine;

use PHPUnit\Framework\TestCase;

/** The engine's code, its tests and the bench tooling compile without a PHP deprecation (8.4: implicit nullable types). */
final class NoDeprecationTest extends TestCase
{
    public function test_engine_and_bench_files_compile_without_a_deprecation(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [];
        foreach (['app/Lib/Engine', 'test/Engine', 'test/Eval/Bench'] as $dir) {
            if (!is_dir("$root/$dir")) { continue; }   // the bench tooling is not in the public tree
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f->getExtension() === 'php') {
                    $files[] = $f->getPathname();
                }
            }
        }
        foreach (['bin/bench.php', 'bin/bench-v1-run.php', 'bin/model-watch.php', 'bin/v2-migrate-knowledge.php'] as $f) {
            if (is_file("$root/$f")) { $files[] = "$root/$f"; }
        }
        $this->assertGreaterThan(20, count($files));
        exec(escapeshellarg(PHP_BINARY) . ' -n -d error_reporting=E_ALL -d display_errors=1 -d log_errors=0 -l ' . implode(' ', array_map('escapeshellarg', $files)) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertSame([], array_values(array_filter($out, static fn (string $l): bool => stripos($l, 'deprecated') !== false)));
    }
}
