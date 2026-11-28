<?php
namespace App\Test\Support;

use PHPUnit\Framework\Assert;

/**
 * For a test that reads a file the public tree leaves out (app/Config/public-exclude.txt: recorded third-party pages,
 * the regression registry, an evaluation script): where the file is not there, the test skips, saying which.
 */
final class PrivateData
{
    /** @param string ...$paths paths from the repository root */
    public static function need(string ...$paths): void
    {
        $root = dirname(__DIR__, 2);
        foreach ($paths as $p) {
            if (!file_exists($root . '/' . $p)) {
                Assert::markTestSkipped("needs $p, which the public tree leaves out");
            }
        }
    }
}
