<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Service\Workbook;
use PHPUnit\Framework\TestCase;

/** The grid shows an unverified value with its flag (the cell bar's hint) and never as complete. */
final class WorkbookUnverifiedCellTest extends TestCase
{
    public function test_an_unverified_cell_carries_its_flag_and_leaves_the_row_incomplete(): void
    {
        $seen = ['host' => 'dir.example.com', 'url' => 'https://dir.example.com/list'];
        $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Atelier', 'phone' => '+212522360890'], $seen, [], 50, 'pending', null, 'k',
            ['name' => [['value' => 'Atelier'] + $seen], 'phone' => [['value' => '+212522360890', 'flags' => ['unverified']] + $seen]], [$seen]);
        $grid = Workbook::gridRow($row, ['name', 'phone']);
        $this->assertFalse($grid['complete']);
        $this->assertSame([[], ['unverified']], $grid['cell_flags']);
    }

    /** Workbook::complete, what the counts and the feed ask of each row, says what the grid's row says, without building it. */
    public function test_complete_says_what_the_grid_row_says(): void
    {
        $seen = ['host' => 'dir.example.com', 'url' => 'https://dir.example.com/list'];
        $rows = [
            new DatasetRow('r1', 'ds', 1, ['name' => 'A', 'phone' => '1'], $seen, [], 50, 'pending', null, 'k1',
                ['name' => [['value' => 'A'] + $seen], 'phone' => [['value' => '1'] + $seen]], [$seen]),
            new DatasetRow('r2', 'ds', 1, ['name' => 'B', 'phone' => '2'], $seen, [], 50, 'pending', null, 'k2',
                ['name' => [['value' => 'B'] + $seen], 'phone' => [['value' => '2', 'flags' => ['unverified']] + $seen]], [$seen]),
            new DatasetRow('r3', 'ds', 1, ['name' => 'C', 'phone' => ' '], $seen, [], 50, 'pending', null, 'k3', [], [$seen]),
            new DatasetRow('r4', 'ds', 1, ['name' => 'D'], $seen, [], 50, 'cut', 'no', 'k4', [], [$seen]),
            new DatasetRow('r5', 'ds', 1, ['name' => 'E', 'phone' => '5'], $seen, [], 50, 'pending', null, 'k5', [], [$seen]),
        ];
        foreach ($rows as $r) {
            $this->assertSame(Workbook::gridRow($r, ['name', 'phone'])['complete'], Workbook::complete($r, ['name', 'phone']), $r->id);
        }
        $this->assertSame([true, false, false, false, true], array_map(static fn(DatasetRow $r): bool => Workbook::complete($r, ['name', 'phone']), $rows));
    }
}
