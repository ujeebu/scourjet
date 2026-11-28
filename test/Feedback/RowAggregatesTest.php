<?php
namespace App\Test\Feedback;

use App\Lib\Harvester\Feedback\RowAggregates;
use PHPUnit\Framework\TestCase;

class RowAggregatesTest extends TestCase
{
    /** @return list<array<string,mixed>> */
    private function buildRows(): array
    {
        return [
            // index 0: host-name match (name looks like its own URL host)
            ['name' => 'MonDentiste.ma', 'phone' => '0522-000000', 'address' => '1 rue A, Casa', 'url' => 'https://www.mondentiste.ma/'],
            // index 1: normal row with phone
            ['name' => 'Cabinet Safi', 'phone' => '0524-111111', 'address' => '2 rue B, Safi', 'url' => 'https://www.dabadoc.com/ma/dentiste/safi/cabinet-safi'],
            // index 2: dupe of index 3 (same name+address, different phone)
            ['name' => 'Cabinet Casablanca', 'phone' => '0522-222222', 'address' => '3 rue C, Casa', 'url' => 'https://www.dabadoc.com/ma/dentiste/casablanca/cabinet-casablanca-1'],
            // index 3: dupe of index 2
            ['name' => 'Cabinet Casablanca', 'phone' => '', 'address' => '3 rue C, Casa', 'url' => 'https://www.dabadoc.com/ma/dentiste/casablanca/cabinet-casablanca-2'],
            // index 4: no phone
            ['name' => 'Dr. Alami', 'phone' => '', 'address' => '4 av D, Rabat', 'url' => 'https://www.mondentiste.ma/rabat/alami'],
            // index 5: no url
            ['name' => 'Dr. Benali', 'phone' => '0537-333333', 'address' => '5 bd E, Fes', 'url' => ''],
        ];
    }

    public function testCount(): void
    {
        $agg = RowAggregates::of($this->buildRows(), ['name', 'phone', 'address', 'url']);
        $this->assertSame(6, $agg['count']);
    }

    public function testHostHistogram(): void
    {
        $agg = RowAggregates::of($this->buildRows(), ['name', 'phone', 'address', 'url']);
        // mondentiste.ma: rows 0 and 4
        // dabadoc.com: rows 1, 2, 3
        // row 5 has empty url so is skipped
        $this->assertSame(2, $agg['host_histogram']['www.mondentiste.ma'] ?? 0);
        $this->assertSame(3, $agg['host_histogram']['www.dabadoc.com'] ?? 0);
        $this->assertArrayNotHasKey('', $agg['host_histogram']);
    }

    public function testFieldCoverage(): void
    {
        $agg = RowAggregates::of($this->buildRows(), ['name', 'phone', 'address', 'url']);
        // phone non-empty in rows 0, 1, 2, 5 = 4 out of 6 = 0.67
        $this->assertSame(round(4 / 6, 2), $agg['field_coverage']['phone']);
        // name non-empty in all 6 = 1.0
        $this->assertSame(1.0, $agg['field_coverage']['name']);
        // url non-empty in rows 0-4 = 5 out of 6 ≈ 0.83
        $this->assertSame(round(5 / 6, 2), $agg['field_coverage']['url']);
    }

    public function testNameLikeHostContainsHostNameRow(): void
    {
        $agg = RowAggregates::of($this->buildRows(), ['name', 'phone', 'address', 'url']);
        // row 0: name=MonDentiste.ma, host=www.mondentiste.ma → match
        $this->assertContains(0, $agg['name_like_host'], 'row 0 (MonDentiste.ma / www.mondentiste.ma) must be in name_like_host');
    }

    public function testNameLikeHostDoesNotContainNormalRow(): void
    {
        $agg = RowAggregates::of($this->buildRows(), ['name', 'phone', 'address', 'url']);
        // row 1: name=Cabinet Safi, host=www.dabadoc.com → no match
        $this->assertNotContains(1, $agg['name_like_host'], 'normal row (Cabinet Safi / dabadoc.com) must NOT be in name_like_host');
    }

    public function testDupGroupsContainsDuplicatePair(): void
    {
        $agg = RowAggregates::of($this->buildRows(), ['name', 'phone', 'address', 'url']);
        // rows 2 and 3 share name+address
        $foundGroup = false;
        foreach ($agg['dup_groups'] as $group) {
            if (in_array(2, $group, true) && in_array(3, $group, true)) {
                $foundGroup = true;
                break;
            }
        }
        $this->assertTrue($foundGroup, 'dup_groups must contain a group with indices 2 and 3');
    }

    public function testDupGroupsHasNoSingletons(): void
    {
        $agg = RowAggregates::of($this->buildRows(), ['name', 'phone', 'address', 'url']);
        foreach ($agg['dup_groups'] as $group) {
            $this->assertGreaterThanOrEqual(2, count($group), 'every dup_group must have at least 2 members');
        }
    }

    public function testSampleLengthDoesNotExceedThirty(): void
    {
        $rows = [];
        for ($i = 0; $i < 60; $i++) {
            $rows[] = ['name' => "Doc $i", 'phone' => '0522-00' . $i, 'address' => "addr $i", 'url' => "https://example.com/$i"];
        }
        $agg = RowAggregates::of($rows, ['name', 'phone', 'address', 'url']);
        $this->assertLessThanOrEqual(30, count($agg['sample']));
        $this->assertGreaterThan(0, count($agg['sample']));
    }

    public function testSampleForSmallDatasetReturnsAllRows(): void
    {
        $agg = RowAggregates::of($this->buildRows(), ['name', 'phone', 'address', 'url']);
        // 6 rows ≤ 30, so all rows should appear in sample
        $this->assertCount(6, $agg['sample']);
    }

    public function testEmptyRowsReturnsZeroCount(): void
    {
        $agg = RowAggregates::of([], ['name', 'phone']);
        $this->assertSame(0, $agg['count']);
        $this->assertSame([], $agg['host_histogram']);
        $this->assertSame([], $agg['name_like_host']);
        $this->assertSame([], $agg['dup_groups']);
        $this->assertSame([], $agg['sample']);
        $this->assertSame(['name' => 0.0, 'phone' => 0.0], $agg['field_coverage']);
    }

    public function testReturnShapeKeys(): void
    {
        $agg = RowAggregates::of($this->buildRows(), ['name', 'phone']);
        $this->assertArrayHasKey('count', $agg);
        $this->assertArrayHasKey('host_histogram', $agg);
        $this->assertArrayHasKey('field_coverage', $agg);
        $this->assertArrayHasKey('name_like_host', $agg);
        $this->assertArrayHasKey('dup_groups', $agg);
        $this->assertArrayHasKey('sample', $agg);
    }
}
