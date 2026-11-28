<?php
namespace Test\Domain;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use PHPUnit\Framework\TestCase;

final class DatasetRowTest extends TestCase
{
    public function test_save_and_filtered_query(): void
    {
        $repo = new FileRowRepository(sys_get_temp_dir() . '/sj_' . bin2hex(random_bytes(4)));
        $repo->save(new DatasetRow('r1', 'd1', 1, ['name' => 'A', 'email' => 'a@x.co'], ['host' => 'x'], [], 90, 'none', null, 'k1'));
        $repo->save(new DatasetRow('r2', 'd1', 1, ['name' => 'B', 'email' => ''], ['host' => 'y'], [], 70, 'cut', 'spam', 'k2'));

        $this->assertCount(2, $repo->forDataset('d1'));
        $this->assertCount(1, $repo->forDataset('d1', ['minQuality' => 85]));
        $this->assertCount(1, $repo->forDataset('d1', ['missingField' => 'email']));
        $this->assertCount(1, $repo->forDataset('d1', ['reviewState' => 'cut']));
        $this->assertEqualsCanonicalizing(['k1', 'k2'], $repo->dedupKeys('d1'));
    }

    public function test_old_row_json_loads_with_empty_sources(): void
    {
        $dir = sys_get_temp_dir() . '/sj_' . bin2hex(random_bytes(4));
        mkdir($dir . '/d1', 0777, true);
        // A row file saved before per-field sources existed.
        file_put_contents($dir . '/d1/r1.json', json_encode([
            'id' => 'r1', 'datasetId' => 'd1', 'cycle' => 2, 'fields' => ['name' => 'A'],
            'source' => ['host' => 'x.example', 'url' => 'https://x.example/a'], 'validation' => [],
            'qualityScore' => 60, 'reviewState' => 'kept', 'reviewReason' => 'good', 'dedupKey' => 'k1',
        ]));
        $repo = new FileRowRepository($dir);

        $row = $repo->find('r1');
        $this->assertNotNull($row);
        $this->assertSame([], $row->fieldSources);
        $this->assertSame([], $row->sources);
        $this->assertNull($row->updatedAt);
        $this->assertSame(0, $row->rev);
        $this->assertSame([], $row->notes);
        $this->assertSame(['host' => 'x.example', 'url' => 'https://x.example/a'], $row->source);
        $this->assertSame('kept', $row->reviewState);

        // The new fields round-trip, and a save replaces the row in place (same id, one file).
        $seen = ['host' => 'y.example', 'url' => 'https://y.example/list', 'at' => '2026-11-12T10:00:00Z'];
        $updated = $row->with([
            'fields' => ['name' => 'A', 'phone' => '+1 555'],
            'fieldSources' => ['phone' => [['value' => '+1 555'] + $seen]],
            'sources' => [$seen],
            'updatedAt' => '2026-11-12T10:00:00Z',
            'rev' => 7,
            'notes' => ['shared_key' => ['phone']],
        ]);
        $this->assertEquals($updated, DatasetRow::fromArray(json_decode(json_encode($updated->toArray()), true)));
        $repo->save($updated);
        $this->assertCount(1, $repo->forDataset('d1'));
        $back = $repo->find('r1');
        $this->assertEquals($updated, $back);
        $this->assertSame(2, $back->cycle, 'an update keeps the row in its arrival place');
    }
}
