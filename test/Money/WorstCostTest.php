<?php
namespace App\Test\Money;

use App\Lib\Harvester\Money\{CreditRate, WorstCost};
use PHPUnit\Framework\TestCase;

/**
 * The worst a step can cost, from the data the app already holds: a page read at the highest price
 * the catalog states for its request type (a recipe at its own price in the guides), an AI call at
 * its counted input (characters / 3) at the model's dearest input rate plus its whole output room.
 */
final class WorstCostTest extends TestCase
{
    public function test_a_page_read_costs_the_highest_price_its_request_type_can_cost(): void
    {
        $w = WorstCost::installed();
        $this->assertSame(25, $w->page('/scrape', ['url' => 'https://a.example/']));   // catalog scrape premium_js
        $this->assertSame(10, $w->page('/markdown', ['url' => 'https://a.example/']));
        $this->assertSame(10, $w->page('/extract', ['url' => 'https://a.example/']));
        $this->assertSame(5, $w->page('/serp', ['search' => 'x']));
        $this->assertSame(0, $w->page('/serp/resolve', []));
        $this->assertSame(25, $w->page('/chatgpt', ['prompt' => 'x']));
        $this->assertNull($w->page('/no-such-endpoint', []));     // a request whose worst cannot be named is never made under a guard
        $this->assertSame(25, $w->maxPageRead());
    }

    public function test_an_ai_call_costs_its_counted_input_and_its_whole_output_room(): void
    {
        $w = WorstCost::installed();
        // 30,000 bytes / 3 = 10,000 input tokens at sonnet-4-6's dearest input rate (1-hour cache write, $6/M) = $0.06,
        // plus 16,000 output tokens at $15/M = $0.24.
        $this->assertEqualsWithDelta(0.30, $w->ai('claude-sonnet-4-6', str_repeat('a', 30000), 16000), 1e-9);
        $rate = new CreditRate(0.001, 0.5);
        $this->assertSame(600, $rate->credits(0.30));                                   // ceil(0.30 / (0.5 x 0.001))
        $this->assertSame(45, $rate->credits($w->ai('claude-haiku-4-5-20251001', str_repeat('a', 3000), 4096)));   // $0.02248: 44.96, a whole 45
    }

    public function test_a_batch_search_costs_its_price_per_ten_results_asked_and_a_recipe_its_own_price(): void
    {
        \App\Test\Support\FullKnowledge::need();
        $w = WorstCost::installed();
        $this->assertSame(50, $w->page('/serp', ['search' => 'x', 'batch' => 'true', 'results_count' => 100]));
        $this->assertSame(10, $w->page('/serp', ['search' => 'x', 'batch' => 1, 'results_count' => 11]));
        $this->assertSame(5, $w->page('/serp', ['search' => 'x', 'batch' => 1]));      // 10 results when none asked
        $this->assertNull($w->page('/crawl', ['url' => 'https://a.example/']), 'a crawl job is billed per page up to its own cap: no worst per request');
        $this->assertNull($w->page('/scrape', ['url' => 'https://a.example/', 'recipe' => 'no-such-recipe-anywhere']));
        $knowledge = \App\Lib\Harvester\Knowledge\UjeebuKnowledge::installed();
        $this->assertNotNull($knowledge);
        $above = 0;
        foreach ($knowledge->recipeNames() as $name) {
            $r = $knowledge->recipeNamed($name);
            if ($r !== null && $r->credits > 0) {
                // The larger of its price in the guides and the dearest /scrape request (25).
                $this->assertSame(max($r->credits, 25), $w->page('/scrape', ['url' => 'https://' . $r->domain . '/', 'recipe' => $name]), $name);
                if ($r->credits > 25) { $above++; }
            }
        }
        $this->assertGreaterThan(0, $above, 'the guides price a recipe above a scrape: it is reserved at its own price');
    }

    public function test_a_prompt_in_a_script_of_several_bytes_a_character_is_counted_by_its_bytes(): void
    {
        $w = WorstCost::installed();
        $ja = str_repeat('東京の会議', 600);                    // 3,000 characters, 9,000 UTF-8 bytes
        $this->assertSame(3000, mb_strlen($ja));
        $this->assertSame(3000, WorstCost::inputTokens($ja), 'never under a tokenizer, which gives such text about a token a character');
        $this->assertEqualsWithDelta(3000 * 6.0 / 1e6, $w->ai('claude-sonnet-4-6', $ja, 0), 1e-12);
        $this->assertSame(1000, WorstCost::inputTokens(str_repeat('a', 3000)));
    }

    public function test_a_recipe_read_never_reserves_less_than_a_scrape_at_its_worst(): void
    {
        $knowledge = \App\Lib\Harvester\Knowledge\UjeebuKnowledge::installed();
        $cheap = null;
        foreach ($knowledge->recipeNames() as $name) {
            $r = $knowledge->recipeNamed($name);
            if ($r !== null && $r->credits > 0 && $r->credits < 25) { $cheap = $r; break; }
        }
        $this->assertNotNull($cheap);
        $this->assertSame(25, WorstCost::installed()->page('/scrape', ['url' => 'https://' . $cheap->domain . '/', 'recipe' => $cheap->name]));
    }

    public function test_a_long_prompt_is_priced_on_its_models_long_prompt_card_and_a_local_model_costs_nothing(): void
    {
        $w = WorstCost::installed();
        // Haiku 5.5 above 100,000 prompt tokens: its long card (1-hour write $1.00/M, output $2.50/M).
        $this->assertEqualsWithDelta(150_000 * 1.00 / 1e6 + 1000 * 2.50 / 1e6, $w->ai('claude-haiku-5-5', str_repeat('a', 450_000), 1000), 1e-9);
        $this->assertSame(0.0, $w->ai('llama3.1:8b', str_repeat('a', 3000), 4096));
    }

    public function test_credit_rate_round_trips_and_converts_back_for_the_backstop_cap(): void
    {
        $r = new CreditRate(0.001, 0.5);
        $this->assertEquals($r, CreditRate::fromArray($r->toArray()));
        $this->assertEqualsWithDelta(0.0005, $r->usd(1), 1e-12);
        $this->assertSame(0, $r->credits(0.0));
    }
}
