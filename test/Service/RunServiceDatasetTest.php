<?php
namespace Test\Service;

use App\Lib\Harvester\Service\RunServiceFactory;

use App\Lib\Harvester\Domain\{WorkspaceContext, Template, DatasetStatus};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunService, TemplateStore};
use PHPUnit\Framework\TestCase;

final class RunServiceDatasetTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    private function service(): RunService
    {
        $templates = new class implements TemplateStore {
            public function all(): array { return [new Template('leads', 'Leads', [['name' => 'phone', 'role' => 'contact']], ['dabadoc.com'])]; }
            public function get(string $key): ?Template { return $key === 'leads' ? $this->all()[0] : null; }
        };
        return RunServiceFactory::compose(templates: $templates, datasets: new FileDatasetRepository($this->dir), plans: new FilePlanVersionRepository($this->dir . '/pv'),
            runs: new FileRunRepository($this->dir . '/runs'), runEvents: new FileRunEventRepository($this->dir . '/events'), rows: new FileRowRepository($this->dir . '/rows'));
    }

    public function test_create_dataset_persists_and_lists(): void
    {
        $svc = $this->service();
        $w = WorkspaceContext::default();
        $ds = $svc->createDataset($w, 'leads', 'Find dentists in Casablanca');

        $this->assertNotEmpty($ds->id);
        $this->assertSame('leads', $ds->templateKey);
        $this->assertSame('Find dentists in Casablanca', $ds->objective);
        $this->assertSame(DatasetStatus::Draft, $ds->status);
        $this->assertSame('phone', $ds->schema[0]['name']);

        $listed = $svc->datasets($w);
        $this->assertCount(1, $listed);
        $this->assertSame($ds->id, $listed[0]->id);
        $this->assertSame($ds->id, $svc->getDataset($ds->id)->id);
    }

    public function test_update_dataset_patches_status_and_stats(): void
    {
        $svc = $this->service();
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'x');
        $upd = $svc->updateDataset($ds->id, ['status' => DatasetStatus::Complete, 'stats' => ['rows' => 5, 'avgQuality' => 80, 'credits' => 12]]);
        $this->assertSame(DatasetStatus::Complete, $upd->status);
        $this->assertSame(5, $upd->stats['rows']);
        $this->assertSame(DatasetStatus::Complete, $svc->getDataset($ds->id)->status);
    }
}
