<?php
namespace App\Test\Evaluator;

use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Llm\FakeLlm;
use PHPUnit\Framework\TestCase;

class CampaignEvaluatorTest extends TestCase
{
    public function test_returns_next_queries_and_diminishing_flag(): void
    {
        $llm = (new FakeLlm())->pushExtract([
            'next_queries' => ['dentist Downtown Austin', 'dental office Midtown'],
            'diminishing_returns' => false,
            'notes' => 'try neighborhoods',
        ]);
        $ev = new CampaignEvaluator($llm, 'claude-sonnet-4-6');
        $v = $ev->evaluate('Find dentists in Austin', ['total_rows' => 12, 'iteration' => 2], ['used_queries' => ['dentist Austin']]);

        $this->assertSame(['dentist Downtown Austin', 'dental office Midtown'], $v->nextQueries);
        $this->assertFalse($v->diminishingReturns);
        $this->assertStringContainsString('Find dentists in Austin', $llm->promptText(0));
    }
}
