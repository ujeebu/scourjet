<?php
namespace Test\Repository;

use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Repository\CorruptRecordException;
use App\Lib\Harvester\Repository\File\{AtomicFile, FileDatasetRepository, FileRowRepository};
use App\Lib\Harvester\Service\RunServiceFactory;
use PHPUnit\Framework\TestCase;

final class AtomicFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_atomic_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function test_write_replaces_via_rename_and_leaves_no_temp_file(): void
    {
        $f = $this->dir . '/a.json';
        file_put_contents($f, '{"old":true}');
        $inode = fileinode($f);

        AtomicFile::writeJson($f, ['new' => true]);

        $this->assertSame(['new' => true], AtomicFile::readJson($f));
        $this->assertNotSame($inode, fileinode($f), 'a new file was renamed over the old one, not rewritten in place');
        $this->assertSame([], glob($this->dir . '/{.,}*.tmp', GLOB_BRACE) ?: []);
    }

    public function test_repository_saves_leave_intact_json_and_no_temp_files(): void
    {
        $svc = RunServiceFactory::fileBacked($this->dir);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'x', [['name' => 'name', 'type' => 'string']]);
        $svc->updateDataset($ds->id, ['name' => 'Renamed']);

        $this->assertSame('Renamed', json_decode((string) file_get_contents($this->dir . '/datasets/' . $ds->id . '.json'), true)['name']);
        $this->assertSame([], glob($this->dir . '/datasets/{.,}*.tmp', GLOB_BRACE) ?: []);
    }

    public function test_read_json_rejects_a_truncated_file(): void
    {
        $f = $this->dir . '/t.json';
        file_put_contents($f, '{"id": "a", "na');
        $this->expectException(CorruptRecordException::class);
        AtomicFile::readJson($f);
    }

    public function test_listings_skip_a_corrupt_file(): void
    {
        $repo = new FileDatasetRepository($this->dir . '/datasets');
        $svc = RunServiceFactory::fileBacked($this->dir);
        $ok = $svc->createCustomDataset(WorkspaceContext::default(), 'x', [['name' => 'name', 'type' => 'string']]);
        file_put_contents($this->dir . '/datasets/bad.json', '{"id":');
        $logged = ini_set('error_log', '/dev/null');
        try {
            $all = $repo->allFor('default');

            $rows = new FileRowRepository($this->dir . '/rows');
            $rows->save(new DatasetRow('r1', $ok->id, 1, ['name' => 'A'], [], [], 50, 'pending', null, 'a'));
            file_put_contents($this->dir . '/rows/' . $ok->id . '/r2.json', '');
            $listed = $rows->forDataset($ok->id);
        } finally {
            ini_set('error_log', (string) $logged);
        }

        $this->assertSame([$ok->id], array_map(static fn($d) => $d->id, $all));
        $this->assertSame(['r1'], array_map(static fn($r) => $r->id, $listed));
    }
}
