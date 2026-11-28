<?php

namespace App\Test\Http;

use App\Lib\Engine\EngineChoice;
use App\Lib\Harvester\Domain\WorkspaceContext;
use App\Lib\Harvester\Service\{RunServiceFactory, RunServiceProvider, SearchStarter};

/**
 * A search started from the home prompt (POST /searches) records the engine new searches run on when it is made
 * (harvester.yml engine.new_searches: v2), before its planning starts; set back to v1, it records v1.
 */
final class HomePromptEngineTest extends ScourjetHttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Its planning is dispatched, not run: what the search records when it is made is what this test reads.
        $starter = new class implements SearchStarter { public function dispatch(string $datasetId): void {} };
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir, null, null, false, null, null, $starter));
    }

    protected function tearDown(): void
    {
        EngineChoice::useForNewSearches(null);
        parent::tearDown();
    }

    /** The engine the search the home prompt made records. */
    private function homePrompt(string $prompt): ?string
    {
        $r = $this->post('/searches', ['prompt' => $prompt]);
        $r->assertStatus(302);
        $this->assertMatchesRegularExpression('~^/datasets/([0-9a-f]{16})$~', (string) $r->getHeader('Location'));
        $id = substr((string) $r->getHeader('Location'), strlen('/datasets/'));
        return RunServiceProvider::resolve()->getDataset($id)->sources['engine'] ?? null;
    }

    public function test_a_search_from_the_home_prompt_records_v2(): void
    {
        $this->assertSame(EngineChoice::V2, $this->homePrompt('Dentists in Lyon with name, phone and website'));
    }

    public function test_with_new_searches_back_to_v1_it_records_v1(): void
    {
        EngineChoice::useForNewSearches(EngineChoice::V1);
        $this->assertSame(EngineChoice::V1, $this->homePrompt('Dentists in Lyon with name, phone and website'));
        $this->assertCount(1, RunServiceProvider::resolve()->datasets(WorkspaceContext::default()));
    }
}
