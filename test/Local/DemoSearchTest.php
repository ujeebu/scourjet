<?php
namespace App\Test\Local;

use App\Lib\Harvester\Domain\WorkspaceContext;
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Lib\Local\DemoSearch;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The bundled demo search: a finished search of recorded OpenAlex works, labelled as a demo, that names no person, spent
 * nothing, is imported once by its version and stays deleted once deleted.
 */
class DemoSearchTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_demo_');
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_demo_');
    }

    public function test_the_fixture_is_recorded_openalex_work_data_with_no_people(): void
    {
        $fx = (new DemoSearch($this->dir))->fixture();
        $this->assertSame(1, $fx['version']);
        $this->assertCount(40, $fx['rows']);
        $this->assertStringStartsWith('Demo:', $fx['name']);
        $this->assertStringContainsString('CC0', $fx['about']);
        $text = (string) json_encode([$fx['rows'], $fx['columns']]);
        foreach (['authorships', 'author', 'display_name', 'orcid'] as $w) { $this->assertStringNotContainsString($w, $text, 'no person: ' . $w); }
        $this->assertStringNotContainsString('—', (string) file_get_contents(dirname(__DIR__, 2) . '/app/Config/demo/' . DemoSearch::FIXTURE), 'no em dash');
        foreach ($fx['rows'] as $r) {
            $this->assertMatchesRegularExpression('/^W\d+$/', $r['openalex_id']);
            $this->assertNotSame('', $r['fields']['title']);
            $this->assertSame(['title', 'year', 'kind', 'venue', 'citations', 'free_to_read', 'link', 'topic'], array_keys($r['fields']));
        }
        $cites = array_map(static fn(array $r): int => $r['fields']['citations'], $fx['rows']);
        $sorted = $cites;
        rsort($sorted);
        $this->assertSame($sorted, $cites, 'the most cited first');
    }

    public function test_import_makes_a_finished_search_that_spent_nothing(): void
    {
        $demo = new DemoSearch($this->dir);
        $r = $demo->importOnce();
        $this->assertTrue($r['imported']);
        $this->assertSame(1, $r['version']);
        $svc = RunServiceFactory::fileBacked($this->dir);
        $ds = $svc->getDataset($r['dataset']);
        $this->assertSame('default', $ds->workspaceId);
        $this->assertStringStartsWith('Demo:', $ds->name);
        $this->assertStringStartsWith('Demo:', $ds->objective, 'the workbook\'s heading says it too');
        $this->assertStringStartsWith('Research papers on', $ds->request);
        $this->assertSame('done', $ds->search['status']);
        $this->assertSame('demo', $ds->origin['created_by']);
        $this->assertCount(40, $svc->rows($ds->id));
        $this->assertSame(['title', 'year', 'kind', 'venue', 'citations', 'free_to_read', 'link', 'topic'], array_column($ds->schema, 'name'));
        $listed = array_map(static fn($d) => $d->id, $svc->datasets(WorkspaceContext::default()));
        $this->assertSame([$ds->id], $listed);
        $runs = $svc->runs($ds->id);
        $this->assertCount(1, $runs);
        $this->assertSame(0.0, (float) $runs[0]->summary['credits']);
        $this->assertSame(0.0, (float) $runs[0]->summary['llmUsd']);
        $this->assertSame($ds->id, $demo->datasetId());
        $this->assertSame(0600, fileperms($this->dir . '/meta/demo.json') & 0777);
    }

    public function test_import_is_once_by_version_and_a_deleted_demo_stays_deleted(): void
    {
        $demo = new DemoSearch($this->dir);
        $first = $demo->importOnce();
        $again = $demo->importOnce();
        $this->assertFalse($again['imported']);
        $this->assertSame($first['dataset'], $again['dataset']);
        $this->assertCount(1, glob($this->dir . '/datasets/*.json'));

        RunServiceFactory::fileBacked($this->dir)->deleteDataset($first['dataset']);
        $this->assertSame('', $demo->datasetId());
        $after = $demo->importOnce();
        $this->assertFalse($after['imported'], 'deleting the demo is for good');
        $this->assertSame('', $after['dataset']);
        $this->assertCount(0, glob($this->dir . '/datasets/*.json'));
    }

    public function test_a_newer_fixture_version_is_imported_once_more(): void
    {
        (new DemoSearch($this->dir))->importOnce();
        $fx = (new DemoSearch($this->dir))->fixture();
        $fx['version'] = 2;
        $fx['rows'] = array_slice($fx['rows'], 0, 3);
        file_put_contents($this->dir . '/v2.json', json_encode($fx));
        $r = (new DemoSearch($this->dir, $this->dir . '/v2.json'))->importOnce();
        $this->assertTrue($r['imported']);
        $this->assertSame(2, $r['version']);
        $this->assertCount(2, glob($this->dir . '/datasets/*.json'));
    }
}
