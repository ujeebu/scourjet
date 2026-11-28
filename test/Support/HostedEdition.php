<?php
namespace App\Test\Support;

use App\Lib\Edition\OverlayLoader;
use PHPUnit\Framework\TestCase;

/**
 * A core test's hosted case needs the hosted edition, and the edition is hosted only with the overlay (docs/editions.md):
 * in a tree without one (the public tree) the case is skipped, saying why; in this repository it runs as before.
 */
final class HostedEdition
{
    public static function required(TestCase $test): void
    {
        if (!OverlayLoader::present()) {
            $test->markTestSkipped('this case checks the hosted edition, which needs the hosted overlay (hosted/): docs/editions.md');
        }
    }
}
