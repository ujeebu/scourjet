<?php
namespace App\Test\Service;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, RunStage, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunExecutor, RunServiceFactory};
use PHPUnit\Framework\TestCase;

/** The documents a pass could not read are kept in its summary. */
final class UnreadDocumentsSummaryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_unread_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function test_the_pass_summary_keeps_the_documents_it_could_not_read(): void
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $onEvent(RunStage::Search, 'progress', 'searching', 1.0, []);
                return ['credits' => 0.0, 'stopReason' => 'complete', 'unreadDocuments' => ['pdf' => ['links' => 3, 'rows' => 1]], 'zeroPages' => 'None of the 2 searches returned a result to read'];
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $id = $svc->createCustomDataset(WorkspaceContext::default(), 'Find papers', [['name' => 'title', 'type' => 'string', 'required' => true, 'role' => 'identity']], ['mode' => 'search'])->id;
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);

        $svc->startRun($id);

        $this->assertSame(['pdf' => ['links' => 3, 'rows' => 1]], $svc->runs($id)[0]->summary['unreadDocuments'] ?? null);
        $this->assertSame('None of the 2 searches returned a result to read', $svc->runs($id)[0]->summary['zeroPages'] ?? null, 'a pass that read no page keeps why');
    }
}
