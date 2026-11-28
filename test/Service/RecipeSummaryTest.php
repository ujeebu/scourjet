<?php
namespace App\Test\Service;

use App\Lib\Harvester\Service\EngineRunExecutor;
use PHPUnit\Framework\TestCase;

/** A pass's learned-recipe stats become its run summary's `recipes`, per host for the Sources tab. */
final class RecipeSummaryTest extends TestCase
{
    public function test_the_pass_summary_counts_recipe_pages_per_host_and_says_nothing_when_recipes_did_nothing(): void
    {
        $stats = ['induced' => 1, 'recipe_reads' => 9, 'spot_checks' => 1, 'agreed' => 1, 'mismatched' => 0, 'recipe_values' => 2, 'recipe_values_agreeing' => 2,
            'fallbacks' => 0, 'flagged_pages' => 0, 'layouts' => [
                'dir.test/p/{id}' => ['pages' => 12, 'llm' => 4, 'recipe' => 8],
                'dir.test/q/{slug}' => ['pages' => 2, 'llm' => 1, 'recipe' => 1],
                'other.test/x/{id}' => ['pages' => 3, 'llm' => 3, 'recipe' => 0],
            ]];

        $this->assertSame(['layouts' => 2, 'pages' => 9, 'spot_checks' => 1, 'agreed' => 1, 'induced' => 1, 'flagged_pages' => 0, 'by_host' => ['dir.test' => 9]],
            EngineRunExecutor::recipeSummary($stats));
        $this->assertNull(EngineRunExecutor::recipeSummary(['induced' => 0, 'recipe_reads' => 0, 'spot_checks' => 0] + $stats));
        $this->assertNull(EngineRunExecutor::recipeSummary(null));
    }
}
