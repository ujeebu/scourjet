<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, RunStage, WorkspaceContext};
use App\Lib\Harvester\Read\Traceability;
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunExecutor, RunService, RunServiceFactory};
use PHPUnit\Framework\TestCase;

/**
 * A value its page does not show is kept, flagged unverified where it is recorded: it counts
 * toward no coverage, forms no entity key, and the run says how many there were per host. The
 * page's own value and the page a value was read from are kept with it. Fixtures are made up.
 */
final class UnverifiedValuesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_unverified_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        $rm = function (string $p) use (&$rm): void {
            if (!is_dir($p)) { return; }
            foreach (scandir($p) as $e) { if ($e !== '.' && $e !== '..') { is_dir("$p/$e") ? $rm("$p/$e") : unlink("$p/$e"); } }
            rmdir($p);
        };
        $rm($this->dir);
    }

    /** @param list<array{0: array, 1: array}> $rows what the pass hands over */
    private function pass(array $rows): array
    {
        $exec = new class($rows) implements RunExecutor {
            public function __construct(private array $rows) {}
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $onEvent(RunStage::Search, 'progress', 'reading', 1.0, []);
                foreach ($this->rows as [$fields, $source]) { $onRow($fields, $source); }
                return ['credits' => 0.0, 'stopReason' => 'complete'];
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $id = $svc->createCustomDataset(WorkspaceContext::default(), 'Find workshops', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
        ], ['mode' => 'search'])->id;
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        $state = $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        return [$svc, $id, $state];
    }

    public function test_an_unverified_value_is_flagged_keeps_its_page_value_and_forms_no_key(): void
    {
        $flag = ['phone' => [Traceability::FLAG]];
        [$svc, $id, $state] = $this->pass([
            [['name' => 'Atelier Nord', 'phone' => '+212522360890'], ['url' => 'https://dir.example.com/list', 'source' => 'extract', 'flags' => $flag, 'raw' => ['phone' => '05 22 36 08 90']]],
            [['name' => 'Atelier Sud', 'phone' => '+212522360890'], ['url' => 'https://dir.example.com/list', 'source' => 'extract', 'flags' => $flag]],
            [['name' => 'Atelier Est', 'phone' => '+212537112233'], ['url' => 'https://dir.example.com/list', 'source' => 'extract', 'field_urls' => ['phone' => 'https://dir.example.com/atelier-est']]],
        ]);

        $rows = [];
        foreach ($svc->rows($id) as $r) { $rows[$r->fields['name']] = $r; }
        $this->assertCount(3, $rows, 'an unverified phone shared by two names never merges them');
        $nord = $rows['Atelier Nord']->fieldSources['phone'][0];
        $this->assertSame([Traceability::FLAG], $nord['flags']);
        $this->assertSame('05 22 36 08 90', $nord['raw']);
        $this->assertArrayNotHasKey('flags', $rows['Atelier Nord']->fieldSources['name'][0]);
        $this->assertSame('https://dir.example.com/atelier-est', $rows['Atelier Est']->fieldSources['phone'][0]['url'], 'attributed to the page it was read from');
        $this->assertSame('https://dir.example.com/list', $rows['Atelier Est']->fieldSources['name'][0]['url']);

        $this->assertSame(['dir.example.com' => 2], $svc->runs($id)[0]->summary['retrospective']['unverified']);
        $this->assertSame(['filled' => 1, 'total' => 3], $state->summary['fields']['phone'], 'unverified values count toward no coverage');
    }
}
