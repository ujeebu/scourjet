<?php
namespace App\Test\Support;

use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use PHPUnit\Framework\Assert;

/**
 * For a test that reads sites only Ujeebu's full recipe library holds (LinkedIn, Amazon, the job and shop boards a planner
 * is offered): the public tree bundles the starter set instead (app/Config/recipes/public.txt, its meta.json says
 * `subset: starter`), so there the test skips, saying why. The full library is the private repository's bundle.
 */
final class FullKnowledge
{
    public static function need(): void
    {
        $meta = json_decode((string) @file_get_contents(UjeebuKnowledge::defaultBundleDir() . '/meta.json'), true);
        if (is_array($meta) && ($meta['subset'] ?? '') === 'starter') {
            Assert::markTestSkipped('reads sites of the full recipe library; this tree bundles the starter set (app/Config/recipes/public.txt)');
        }
    }
}
