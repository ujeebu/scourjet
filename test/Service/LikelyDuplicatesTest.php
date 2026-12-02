<?php
namespace App\Test\Service;

use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{DuplicateCheck, LikelyDuplicates, RunService, RunServiceFactory};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * Rows that may be one entity although the matcher keeps them apart (LikelyDuplicates), offered on the workbook's duplicates
 * line (DuplicateCheck) to merge or keep apart, never merged on their own. A QA pass found two libraries at one full street
 * address taking two of four slots with no duplicate flag, and a gym on one website from a map and a blog (http and https),
 * a thin name the matcher needs a second signal for (the recorded example: ExampleDuplicatesTest). Made-up rows.
 * Two firms in one building (one address, two websites) and two branches of a brand (one website, two street addresses) are
 * two rows: not offered.
 */
final class LikelyDuplicatesTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'Library name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
        ['name' => 'Street address', 'type' => 'string'],
        ['name' => 'Website', 'type' => 'url'],
    ];

    private string $dir;
    private RunService $svc;
    private FileRowRepository $repo;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_likely_dups_');
        $this->svc = RunServiceFactory::fileBacked($this->dir);
        $this->repo = new FileRowRepository($this->dir . '/rows');
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_likely_dups_');
    }

    private function search(): string
    {
        return $this->svc->createCustomDataset(WorkspaceContext::default(), 'Public libraries in Delft, Netherlands with library name and street address',
            self::SCHEMA, ['mode' => 'search', 'serp_location' => 'Delft, Netherlands'])->id;
    }

    private function row(string $ds, string $id, array $fields, string $state = 'pending', string $cid = ''): void
    {
        $seen = ['host' => 'maps.google.com', 'url' => 'https://maps.google.com/?cid=' . ($cid !== '' ? $cid : crc32($id)), 'readable' => false];
        $this->repo->saveWithNextRev(new DatasetRow($id, $ds, 1, $fields, ['source' => 'maps'] + $seen, [], 80, $state, null, 'name:' . $id, [], [$seen]));
    }

    /** @return list<string> "name + name (why)" */
    private function likely(string $ds): array
    {
        $byId = [];
        foreach ($this->svc->rows($ds, ['includeCut' => true]) as $r) { $byId[$r->id] = $r->fields['Library name'] ?? $r->fields['Name'] ?? ''; }
        return array_map(static fn(array $p): string => $byId[$p[0]] . ' + ' . $byId[$p[1]] . ' (' . $p[2] . ')',
            $this->svc->duplicateCheck()->likely($ds, []));
    }

    public function test_two_rows_at_the_very_same_street_address_are_offered_not_merged(): void
    {
        $ds = $this->search();
        $this->row($ds, 'a1', ['Library name' => 'Leeszaal Plein', 'Street address' => 'Stadsplein 10, 2611 XY Delft, Nederland']);
        $this->row($ds, 'a2', ['Library name' => 'Plein Bibliotheek', 'Street address' => 'stadsplein 10, 2611 xy Delft, Netherlands']);
        $this->row($ds, 'a3', ['Library name' => 'Leeszaal Noord', 'Street address' => 'Noordweg 20, 2625 XA Delft, Nederland']);
        $this->row($ds, 'a4', ['Library name' => 'Delft Public Library', 'Street address' => 'Stadsplein 10']);

        $this->assertSame([], $this->svc->rematch($ds, true)['merges'], 'the rules keep them apart: two names');
        $this->assertSame(['Leeszaal Plein + Plein Bibliotheek (address)'], $this->likely($ds),
            'the same street, number, postcode and place, in any case and either language: offered; a street alone is no full address');

        // On the workbook's line, after the look a pass ends with, and never merged by it.
        $this->svc->duplicateCheck()->afterPass($ds);
        $this->assertSame(1, DuplicateCheck::count($this->svc->getDataset($ds), $this->svc->rows($ds, ['includeCut' => true])));
        $this->assertCount(4, $this->svc->rows($ds));
    }

    public function test_two_firms_in_one_building_and_a_brands_branches_are_two_rows(): void
    {
        $ds = $this->search();
        // One building, two websites: two firms.
        $this->row($ds, 'b1', ['Library name' => 'Atelier Noord', 'Street address' => 'Markt 52, 2611 GW Delft, Nederland', 'Website' => 'https://ateliernoord.nl']);
        $this->row($ds, 'b2', ['Library name' => 'Studio Zuid', 'Street address' => 'Markt 52, 2611 GW Delft, Nederland', 'Website' => 'https://studiozuid.nl']);
        // One website, two street addresses: two branches.
        $this->row($ds, 'b3', ['Library name' => 'Leeshuis Centrum', 'Street address' => 'Oude Delft 1, 2611 BA Delft', 'Website' => 'https://leeshuis.nl']);
        $this->row($ds, 'b4', ['Library name' => 'Leeshuis Hof', 'Street address' => 'Hof van Delft 9, 2613 AA Delft', 'Website' => 'https://www.leeshuis.nl/']);
        // A building of many: no pair of it offered.
        foreach (['c1', 'c2', 'c3', 'c4'] as $i => $id) {
            $this->row($ds, $id, ['Library name' => 'Kantoor ' . $i, 'Street address' => 'Kanaalweg 4, 2628 EB Delft, Nederland']);
        }
        $this->assertSame([], $this->likely($ds));
    }

    public function test_one_website_is_one_whatever_its_scheme_www_trailing_slash_or_case(): void
    {
        $ds = $this->search();
        $this->row($ds, 'w1', ['Library name' => 'Bibliotheek Hof', 'Website' => 'http://www.Bibliotheek-Hof.nl/']);
        $this->row($ds, 'w2', ['Library name' => 'De Hof leeszaal', 'Website' => 'https://bibliotheek-hof.nl']);
        // A deep page of another site is that page, never the site: not one with the site's home.
        $this->row($ds, 'w3', ['Library name' => 'Hof Kinderboeken', 'Website' => 'https://bibliotheek-hof.nl/kinderen']);
        $this->assertSame(['Bibliotheek Hof + De Hof leeszaal (website)'], $this->likely($ds));
        $key = static fn(string $v): ?string => LikelyDuplicates::siteOf(new DatasetRow('x', 'd', 1, ['Website' => $v], [], [], 0, 'pending', null, 'k'), ['Website'])[0] ?? null;
        $this->assertSame('climbing-hall.example', $key('http://www.climbing-hall.example'));
        $this->assertSame('climbing-hall.example', $key('HTTPS://WWW.Climbing-Hall.example/'));
        $this->assertSame($key('https://a.example/Branch/'), $key('http://www.a.example/branch'));
        $this->assertNull($key('https://www.facebook.com/climbinghall'), 'a social profile is no own website');
        $this->assertSame([], LikelyDuplicates::pairs($this->svc->getDataset($ds), []), 'no rows, no pair');
    }

    public function test_a_pair_answered_leaves_the_line_merged_or_kept_apart_for_good(): void
    {
        $ds = $this->search();
        $this->row($ds, 'a1', ['Library name' => 'Leeszaal Plein', 'Street address' => 'Stadsplein 10, 2611 XY Delft, Nederland']);
        $this->row($ds, 'a2', ['Library name' => 'Plein Bibliotheek', 'Street address' => 'Stadsplein 10, 2611 XY Delft, Nederland']);
        $checks = $this->svc->duplicateCheck();
        $checks->afterPass($ds);

        // Kept apart: never offered again, the rows untouched.
        $this->assertSame(1, $checks->dismiss($ds, [['a1', 'a2']], true));
        $this->assertSame([], $this->likely($ds));
        $this->assertSame(0, DuplicateCheck::count($this->svc->getDataset($ds), $this->svc->rows($ds)));
        $this->assertCount(2, $this->svc->rows($ds));

        // Merged: one row with both sightings, the line empty; a pair no longer offered is skipped.
        $other = $this->search();
        $this->row($other, 'm1', ['Library name' => 'Leeszaal Plein', 'Street address' => 'Stadsplein 10, 2611 XY Delft, Nederland', 'Website' => 'https://www.leeszaal-plein.example']);
        $this->row($other, 'm2', ['Library name' => 'Plein Bibliotheek', 'Street address' => 'Stadsplein 10, 2611 XY Delft, Nederland']);
        $checks->afterPass($other);
        $this->assertSame(['merged' => 1, 'skipped' => 1], $this->svc->mergeLikelyPairs($other, [['m1', 'm2'], ['m1', 'gone']]));
        $rows = $this->svc->rows($other);
        $this->assertCount(1, $rows);
        $this->assertSame('https://www.leeszaal-plein.example', $rows[0]->fields['Website'], 'every value kept');
        $this->assertSame(0, DuplicateCheck::count($this->svc->getDataset($other), $this->svc->rows($other)));
    }
}
