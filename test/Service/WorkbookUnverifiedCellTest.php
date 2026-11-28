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
}
