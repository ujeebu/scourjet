<?php
namespace Test\Service;

use App\Lib\Harvester\Attribution\Attribution;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Service\Workbook;
use PHPUnit\Framework\TestCase;

/** A value one host gives several entries (a group's website on each one's card) is named shared in the cell bar, whatever else backs it. Made-up fixture. */
final class WorkbookSharedCellTest extends TestCase
{
    public function test_a_shared_website_carries_its_flag_even_when_another_source_backs_it(): void
    {
        $seen = ['host' => 'www.reseau.example', 'url' => 'https://www.reseau.example/annuaire'];
        $other = ['host' => 'maps.example', 'url' => 'https://maps.example/p/1'];
        $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Paul DURAND', 'website' => 'https://www.groupe-sante.example'], $seen, [], 50, 'pending', null, 'k',
            ['name' => [['value' => 'Paul DURAND'] + $seen],
             'website' => [['value' => 'https://www.groupe-sante.example', 'flags' => [Attribution::SHARED]] + $seen, ['value' => 'https://www.groupe-sante.example'] + $other]], [$seen]);
        $grid = Workbook::gridRow($row, ['name', 'website']);
        $this->assertSame([[], [Attribution::SHARED]], $grid['cell_flags']);
        $this->assertTrue($grid['complete'], 'a shared value still fills its cell');
    }
}
