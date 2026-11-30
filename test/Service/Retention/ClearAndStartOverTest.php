<?php
namespace App\Test\Service\Retention;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FilePlanVersionRepository;
use App\Lib\Harvester\Service\{RunExecutor, RunService, RunServiceFactory};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * Clear rows and Start over delete the search's saved pages and AI recordings at once, as the privacy notice says ("or
 * sooner when you clear the search"), and Clear rows does even when the search's record cannot be changed.
 */
final class ClearAndStartOverTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_clear_');
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_clear_');
    }

    private function service(): RunService
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $onRow(['name' => 'Dr. A'], ['url' => 'https://dentist.example/a']);
                return ['credits' => 0.0];
            }
        };
        return RunServiceFactory::fileBacked($this->dir, null, $exec, false);
    }

    private function search(RunService $svc): string
    {
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Rabat', [['name' => 'name', 'type' => 'string']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        $svc->searchLoop()?->begin($ds->id);
        return $ds->id;
    }

    /** A saved page and a recording of the search. @return list<string> their paths */
    private function pagesAndRecordings(RunService $svc, string $id): array
    {
        $svc->pageCache($svc->getDataset($id))?->put('https://dentist.example/a', 'markdown', str_repeat('A dentist. ', 50), 1, 'markdown');
        @mkdir($this->dir . '/llm-log/' . $id, 0777, true);
        file_put_contents($this->dir . '/llm-log/' . $id . '/run1.jsonl.gz', gzencode('prompt'));
        $files = [...(glob($this->dir . '/cache/' . $id . '/*.json.gz') ?: []), $this->dir . '/llm-log/' . $id . '/run1.jsonl.gz'];
        $this->assertCount(2, $files);
        return $files;
    }

    public function test_clear_rows_deletes_the_pages_and_recordings_now(): void
    {
        $svc = $this->service();
        $id = $this->search($svc);
        $files = $this->pagesAndRecordings($svc, $id);
        $svc->clearRows($id);
        foreach ($files as $f) { $this->assertFileDoesNotExist($f); }
        $this->assertDirectoryDoesNotExist($this->dir . '/cache/' . $id);
        $this->assertDirectoryDoesNotExist($this->dir . '/llm-log/' . $id);
    }

    public function test_clear_rows_deletes_them_even_when_the_record_cannot_be_changed(): void
    {
        $svc = $this->service();
        $id = $this->search($svc);
        $files = $this->pagesAndRecordings($svc, $id);
        unlink($this->dir . '/datasets/' . $id . '.json');   // the record's patch fails
        $svc->clearRows($id);
        foreach ($files as $f) { $this->assertFileDoesNotExist($f); }
    }

    public function test_start_over_deletes_the_pages_and_recordings_now(): void
    {
        $svc = $this->service();
        $id = $this->search($svc);
        $files = $this->pagesAndRecordings($svc, $id);
        $svc->startOver($id);
        foreach ($files as $f) { $this->assertFileDoesNotExist($f); }
    }
}
