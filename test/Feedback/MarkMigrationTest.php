<?php
namespace App\Test\Feedback;

use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Feedback\{LabelStore, MarkMigration};
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\RunServiceFactory;
use PHPUnit\Framework\TestCase;

class MarkMigrationTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_migrate_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function test_old_marks_get_codes_and_labels_once(): void
    {
        $svc = RunServiceFactory::fileBacked($this->dir, null, null, false);
        $ds = $svc->createCustomDataset(new WorkspaceContext('ws7'), 'Things', [['name' => 'name', 'type' => 'string', 'role' => 'identity']]);
        $repo = new FileRowRepository($this->dir . '/rows');
        $row = fn(string $id, string $state, ?string $reason, array $notes = []) => $repo->save(new DatasetRow($id, $ds->id, 1, ['name' => "N$id"],
            ['url' => 'https://x.example/a'], [], 0, $state, $reason, $id, notes: $notes));
        $row('a1', 'cut', 'duplicate of a2');
        $row('a2', 'kept', 'verified by phone');
        $row('a3', 'cut', 'Outside the area', ['relevance' => ['cut' => true]]);   // the engine's own cut
        $row('a4', 'pending', null);

        $this->assertSame(['rows' => 2, 'labels' => 2], MarkMigration::run($this->dir, false));
        $this->assertNull($repo->find('a1')->reviewCode, 'counting writes nothing');
        $this->assertSame([], (new LabelStore($this->dir . '/labels'))->all('ws7'));

        $this->assertSame(['rows' => 2, 'labels' => 2], MarkMigration::run($this->dir, true));
        $this->assertSame('duplicate', $repo->find('a1')->reviewCode);
        $this->assertSame('verified', $repo->find('a2')->reviewCode);
        $this->assertNull($repo->find('a3')->reviewCode);
        $labels = (new LabelStore($this->dir . '/labels'))->current('ws7');
        $this->assertSame([['a1', 'cut', 'duplicate', true], ['a2', 'keep', 'verified', true]],
            array_map(fn($l) => [$l['row'], $l['mark'], $l['code'], $l['migrated']], $labels));

        $this->assertSame(['rows' => 0, 'labels' => 0], MarkMigration::run($this->dir, true), 'running again changes nothing');
    }
}
