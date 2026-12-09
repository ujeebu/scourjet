<?php
namespace App\Test\Llm;

use App\Lib\Harvester\Llm\{ModelPrices, Usage};
use App\Lib\Harvester\LlmMeter;
use PHPUnit\Framework\TestCase;

/**
 * Every recorded AI cost is a call's own usage priced from one table (ModelPrices): input, output,
 * cache writes (5 minutes, 1 hour) and cache reads each at its own rate, per model.
 */
final class ModelPricesTest extends TestCase
{
    /** Anthropic's first-party rates, USD per million tokens [input, output, cache read] (claude-api reference, 2026-11-03). */
    private const LISTED = [
        'claude-fable-5-2' => [8.00, 40.00, 0.20], 'claude-mythos-5-2' => [8.00, 40.00, 0.20],
        'claude-fable-5-1' => [10.00, 50.00, 0.25], 'claude-mythos-5-1' => [10.00, 50.00, 0.25],
        'claude-fable-5' => [10.00, 50.00, 1.00], 'claude-mythos-5' => [10.00, 50.00, 1.00],
        'claude-opus-5-5' => [4.00, 20.00, 0.20], 'claude-opus-5' => [5.00, 25.00, 0.50],
        'claude-opus-4-8' => [5.00, 25.00, 0.50], 'claude-opus-4-7' => [5.00, 25.00, 0.50], 'claude-opus-4-6' => [5.00, 25.00, 0.50],
        'claude-sonnet-5-5' => [2.00, 10.00, 0.10], 'claude-sonnet-5' => [2.00, 10.00, 0.20], 'claude-sonnet-4-6' => [3.00, 15.00, 0.30],
        'claude-haiku-5-5' => [0.10, 0.50, 0.01], 'claude-haiku-4-5' => [1.00, 5.00, 0.10], 'claude-haiku-4-5-20251001' => [1.00, 5.00, 0.10],
    ];

    public function test_each_kind_of_token_is_priced_at_its_own_rate_for_every_model(): void
    {
        // 100,000 tokens of each kind: a tenth of each rate (a prompt of at most 100K tokens: Haiku 5.5's first card).
        foreach (self::LISTED as $model => [$in, $out, $read]) {
            $m = 100_000;
            $this->assertEqualsWithDelta($in / 10, ModelPrices::usd($model, new Usage($m, 0)), 1e-9, "$model input");
            $this->assertEqualsWithDelta($out / 10, ModelPrices::usd($model, new Usage(0, $m)), 1e-9, "$model output");
            $this->assertEqualsWithDelta($in * 1.25 / 10, ModelPrices::usd($model, new Usage(0, 0, $m)), 1e-9, "$model cache write, 5 minutes: 1.25 times input");
            $this->assertEqualsWithDelta($in * 2.0 / 10, ModelPrices::usd($model, new Usage(0, 0, 0, $m)), 1e-9, "$model cache write, 1 hour: twice input");
            $this->assertEqualsWithDelta($read / 10, ModelPrices::usd($model, new Usage(0, 0, 0, 0, $m)), 1e-9, "$model cache read");
        }
    }

    public function test_a_call_with_every_kind_of_usage_is_their_sum(): void
    {
        // Live: the startups planner's answer on Haiku 4.5 (3,138 tokens in, 2,839 out; no cache).
        $this->assertEqualsWithDelta(0.017333, ModelPrices::usd('claude-haiku-4-5-20251001', new Usage(3138, 2839)), 1e-9);
        // Sonnet 4.6 reading part of its prompt from the cache and writing the rest: each part at its own rate.
        $u = new Usage(1200, 400, 3000, 500, 9000);
        $this->assertEqualsWithDelta((1200 * 3.00 + 400 * 15.00 + 3000 * 3.75 + 500 * 6.00 + 9000 * 0.30) / 1e6, ModelPrices::usd('claude-sonnet-4-6', $u), 1e-12);
        // The same tokens all at the base input rate would over count a cache read and under count a write.
        $this->assertNotEqualsWithDelta(LlmMeter::usd('claude-sonnet-4-6', $u->totalInput(), 400), ModelPrices::usd('claude-sonnet-4-6', $u), 1e-6);
    }

    public function test_haiku_5_5_prices_a_prompt_over_100k_tokens_on_its_second_card(): void
    {
        $this->assertEqualsWithDelta((100_000 * 0.10 + 1000 * 0.50) / 1e6, ModelPrices::usd('claude-haiku-5-5', new Usage(100_000, 1000)), 1e-12);
        // Over 100K, the whole call is on the higher card; the cache counts toward the prompt's length.
        $this->assertEqualsWithDelta((90_000 * 0.50 + 1000 * 2.50 + 20_000 * 0.05) / 1e6, ModelPrices::usd('claude-haiku-5-5', new Usage(90_000, 1000, cacheRead: 20_000)), 1e-12);
    }

    public function test_dated_prefixed_unknown_and_local_models(): void
    {
        $this->assertSame('claude-haiku-4-5-20251001', ModelPrices::row('claude-haiku-4-5-20251001'));
        $this->assertSame('claude-sonnet-4-6', ModelPrices::row('anthropic.claude-sonnet-4-6'), 'Amazon Bedrock');
        $this->assertSame('claude-sonnet-4-6', ModelPrices::row('us.anthropic.claude-sonnet-4-6'), 'a Bedrock cross-region id');
        $this->assertSame('claude-opus-4-6', ModelPrices::row('claude-opus-4-6@20260101'), 'Google Vertex');
        // A model the table does not name is priced at its family's dearest row: never under counted.
        $this->assertSame('claude-sonnet-4-6', ModelPrices::row('claude-sonnet-9'));
        $this->assertSame('claude-opus-4-8', ModelPrices::row('claude-opus-4-1-20250805'));
        $this->assertSame([0.0, 0.0, 0.0, 0.0, 0.0], ModelPrices::rates('llama3.1'), 'a local model costs nothing');
        $this->assertSame(0.0, ModelPrices::usd('qwen2.5:7b', new Usage(5000, 5000)));
        $this->assertSame('gpt-4o-mini', ModelPrices::row('gpt-4o-mini-2024-07-18'));
        $this->assertNull(ModelPrices::row('some-new-model'));
        $this->assertEqualsWithDelta(6.0, ModelPrices::usd('some-new-model', new Usage(1_000_000, 1_000_000)), 1e-9, 'an unknown model: the rates the meter always used');
    }

    /** Every Anthropic model id the app names (the hard-wired ones, the picker's list) has its own row in the table. */
    public function test_every_model_id_the_app_names_has_its_own_row(): void
    {
        $root = dirname(__DIR__, 2);
        $ids = \App\Lib\Settings\ModelCatalog::builtin('anthropic');
        foreach (['app', 'bin'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (!preg_match('/\.(php|yml|json)$/', $f->getPathname())) { continue; }
                preg_match_all("/['\"](claude-[a-z0-9-]+)['\"]/", (string) file_get_contents($f->getPathname()), $m);
                // A model id carries a version number (claude-sonnet-4-6); an option name (claude-model) does not.
                $ids = [...$ids, ...array_filter($m[1], static fn(string $id): bool => preg_match('/\d/', $id) === 1)];
            }
        }
        $ids = array_values(array_unique($ids));
        $this->assertContains('claude-haiku-4-5-20251001', $ids);
        $this->assertContains('claude-sonnet-4-6', $ids);
        foreach ($ids as $id) {
            $this->assertArrayHasKey($id, ModelPrices::TABLE, "$id is named in the app: it needs its own row in ModelPrices::TABLE");
        }
    }

    public function test_the_api_usage_fields_are_read_cache_included(): void
    {
        $anthropic = ['input_tokens' => 1200, 'output_tokens' => 400, 'cache_creation_input_tokens' => 3500, 'cache_read_input_tokens' => 9000,
            'cache_creation' => ['ephemeral_5m_input_tokens' => 3000, 'ephemeral_1h_input_tokens' => 500], 'service_tier' => 'standard'];
        $this->assertEquals(new Usage(1200, 400, 3000, 500, 9000), Usage::fromApi($anthropic));
        // Without the split by duration, a cache write is a 5-minute one.
        $this->assertEquals(new Usage(10, 5, 70, 0, 0), Usage::fromApi(['input_tokens' => 10, 'output_tokens' => 5, 'cache_creation_input_tokens' => 70]));
        // OpenAI: the cached part of the prompt is read from the cache.
        $this->assertEquals(new Usage(800, 50, cacheRead: 200), Usage::fromApi(['prompt_tokens' => 1000, 'completion_tokens' => 50, 'prompt_tokens_details' => ['cached_tokens' => 200]]));
        $this->assertNull(Usage::fromApi([]));
        $this->assertNull(Usage::fromApi(['input_tokens' => 0, 'output_tokens' => 0]));
        // As a recording keeps it: a call with no cache use exactly as before, one with it with its cache fields.
        $this->assertSame(['in' => 10, 'out' => 5, 'approx' => false], (new Usage(10, 5))->toArray());
        $this->assertEquals(new Usage(1200, 400, 3000, 500, 9000), Usage::fromArray((new Usage(1200, 400, 3000, 500, 9000))->toArray()));
        $this->assertTrue(Usage::fromArray(['in' => 3, 'out' => 1])->approx, 'an old recording without the flag is an estimate');
    }

    public function test_the_meter_prices_each_call_at_its_own_model(): void
    {
        $m = new LlmMeter();
        $m->recordUsage('extract', 'claude-haiku-4-5-20251001', new Usage(1_000_000, 0));
        $m->recordUsage('extract', 'claude-sonnet-4-6', new Usage(1_000_000, 0, cacheRead: 1_000_000));
        $this->assertEqualsWithDelta(1.00 + 3.00 + 0.30, $m->usdSpent(), 1e-9, 'one role, two models: each call at its own');
        $this->assertSame(3_000_000, $m->inputTokens(), 'input of every kind');
        $m->setCapUsd(4.30);
        $this->assertTrue($m->overBudget());
    }
}
