<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{DatasetRow, PlanStatus, PlanVersion, Run, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FilePlanVersionRepository, FileRowRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunServiceProvider};

/** What the learned recipes did, in plain words: in the search's summary (Activity) and per source (Sources). */
final class RecipeStatsTest extends ScourjetHttpTestCase
{
    private RunService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($this->svc);
    }

    private function htmx(string $method, string $path): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try {
            return $this->get($path);
        } finally {
            unset($_SERVER['HTTP_HX_REQUEST']);
        }
    }

    private function seed(array $search): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists', [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with($search)->toArray()]);
        return $ds->id;
    }

    public function test_the_summary_says_how_many_detail_pages_learned_recipes_read_with_no_ai_call(): void
    {
        $id = $this->seed(['status' => 'done', 'stopReason' => 'max_time', 'summary' => ['entities' => 10, 'fields' => [], 'sources' => [], 'open_sources' => 0,
            'recipes' => ['layouts' => 2, 'pages' => 30, 'spot_checks' => 3, 'agreed' => 2], 'next' => []]]);

        $body = $this->htmx('GET', '/datasets/' . $id . '/details/activity')->assertOk()->getBody();

        $this->assertStringContainsString('Read 30 detail pages of 2 page layouts with learned recipes, with no AI call; 2 of 3 spot checks agreed.', $body);
    }

    public function test_a_source_says_how_many_of_its_pages_a_learned_recipe_read(): void
    {
        $id = $this->seed(['status' => 'done']);
        $row = RunService::newRowId();
        (new FileRowRepository($this->tmpDir . '/rows'))->save(new DatasetRow($row, $id, 1, ['name' => 'Dr A'], ['host' => 'dabadoc.com', 'url' => 'https://dabadoc.com/'], [], 80, 'pending', null, $row));
        foreach ([1 => 7, 2 => 5] as $cycle => $pages) {
            (new FileRunRepository($this->tmpDir . '/runs'))->save(new Run(bin2hex(random_bytes(8)), $id, 'plan', $cycle, RunStatus::Complete,
                sprintf('2026-11-%02dT10:00:00Z', $cycle), sprintf('2026-11-%02dT10:04:00Z', $cycle), ['recipes' => ['pages' => $pages, 'by_host' => ['dabadoc.com' => $pages]]], null));
        }

        $body = $this->htmx('GET', '/datasets/' . $id . '/details/sources')->assertOk()->getBody();

        $this->assertMatchesRegularExpression('#dabadoc\.com</b>.*12 detail pages read by a learned recipe#s', $body);
    }
}
