<?php
namespace App\Test\Llm;

use App\Lib\Harvester\{HarvesterConfig, HarvesterFactory, JobConfig};
use App\Lib\Harvester\Judge\KindCheck;
use App\Lib\Harvester\Llm\Models;
use App\Lib\Harvester\Understanding\Wiring;
use App\Lib\Settings\ModelCatalog;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\AiConfig;

/**
 * v1's default models are claude-haiku-5-5 (every call made by the hundred, and the AI client's configured model, which
 * every structured call asks) and claude-sonnet-5-5 (the model the drafting roles name). The models stay settings: an
 * older one configured is the one asked (harvester.yml reading.llm.model and ai.strong_model, a job's models), and a
 * process may set its own (Models::use: the money gate's harness runs on release 59's).
 */
final class DefaultModelsTest extends TestCase
{
    protected function tearDown(): void
    {
        \Taphra\Ai\AI::reset();
    }

    public function test_the_defaults_are_claude_haiku_5_5_and_claude_sonnet_5_5(): void
    {
        $this->assertSame('claude-haiku-5-5', Models::FAST);
        $this->assertSame('claude-sonnet-5-5', Models::STRONG);
        $models = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string']]])->models();
        $this->assertSame(['synthesizer' => Models::STRONG, 'planner' => Models::STRONG, 'judge' => Models::FAST, 'evaluator' => Models::STRONG,
            'interpreter' => Models::STRONG], $models);
        $this->assertSame(Models::FAST, HarvesterConfig::defaults()->readingLlm()['model']);
        $this->assertSame(Models::FAST, HarvesterConfig::fromFile(dirname(__DIR__, 2) . '/app/Config/harvester.yml')->readingLlm()['model'], 'as committed');
        $this->assertSame([Models::FAST, Models::STRONG], [Models::fast(), Models::strong()], 'as committed (harvester.yml)');
        $this->assertSame(Models::STRONG, HarvesterConfig::fromFile(dirname(__DIR__, 2) . '/app/Config/harvester.yml')->strongModel());
        $this->assertSame(Models::FAST, KindCheck::MODEL);
        $this->assertSame(Models::STRONG, Wiring::MODEL);
        foreach ([Models::FAST, Models::STRONG, 'claude-haiku-4-5', 'claude-sonnet-4-6'] as $m) {
            $this->assertContains($m, ModelCatalog::builtin('anthropic'), "$m in the picker's built-in list");
        }
    }

    public function test_a_process_may_run_on_release_59s_models_whatever_the_file_says(): void
    {
        Models::use(Models::V59_FAST, Models::V59_STRONG);
        try {
            $this->assertSame(['claude-haiku-4-5-20251001', 'claude-sonnet-4-6'], [Models::fast(), Models::strong()]);
            $this->assertSame('claude-haiku-4-5-20251001', HarvesterConfig::defaults()->readingLlm()['model'], 'the reading and the AI client\'s model');
            $models = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string']]])->models();
            $this->assertSame(['claude-haiku-4-5-20251001', 'claude-sonnet-4-6'], [$models['judge'], $models['planner']]);
            HarvesterFactory::configureAi(HarvesterConfig::defaults());
            $this->assertSame('claude-haiku-4-5-20251001', AiConfig::provider('anthropic')['model']);
        } finally {
            Models::use(null);
        }
        $this->assertSame(Models::FAST, Models::fast(), 'the file\'s again');
    }

    public function test_the_ai_clients_model_is_the_reading_model_and_an_older_one_still_works_when_configured(): void
    {
        HarvesterFactory::configureAi(HarvesterConfig::defaults());
        $this->assertSame(Models::FAST, AiConfig::provider('anthropic')['model'], 'the model every structured call asks');

        $old = HarvesterConfig::fromArray(['reading' => ['llm' => ['model' => 'claude-haiku-4-5-20251001']]]);
        HarvesterFactory::configureAi($old);
        $this->assertSame('claude-haiku-4-5-20251001', AiConfig::provider('anthropic')['model'], 'release 59\'s model, configured');

        $local = HarvesterConfig::fromArray(['reading' => ['llm' => ['provider' => 'ollama', 'model' => 'llama3.1']]]);
        HarvesterFactory::configureAi($local);
        $this->assertSame(Models::FAST, AiConfig::provider('anthropic')['model'], 'a local reader: the Anthropic client keeps the default');
        $this->assertSame('llama3.1', AiConfig::provider('ollama')['model']);

        $job = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string']],
            'models' => ['judge' => 'claude-haiku-4-5-20251001', 'evaluator' => 'claude-sonnet-4-6']])->models();
        $this->assertSame(['claude-haiku-4-5-20251001', 'claude-sonnet-4-6', Models::STRONG], [$job['judge'], $job['evaluator'], $job['planner']]);
        $this->assertSame('claude-sonnet-4-6', HarvesterConfig::fromArray(['ai' => ['strong_model' => 'claude-sonnet-4-6']])->strongModel(), 'ai.strong_model, configured');
    }
}
