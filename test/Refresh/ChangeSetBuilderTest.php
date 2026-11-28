<?php
namespace App\Test\Refresh;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Refresh\{ChangeSetBuilder, Snapshot, ValueCompare};
use PHPUnit\Framework\TestCase;

/**
 * The refresh rules (goal F): new, changed (only by the source that gave the value), unchanged, missing (only when every
 * listing it was on was read again, whole and healthy) and unconfirmed (a failed, unread, half-read or suspect source, a
 * search's results); never a removal on a fetch failure.
 */
final class ChangeSetBuilderTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'Brand', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'Model', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'Price', 'type' => 'price'],
        ['name' => 'Shop', 'type' => 'string'],
    ];
    private const A = 'https://shop-a.example/robots';
    private const A2 = 'https://shop-a.example/robots?page=2';
    private const B = 'https://deals-b.example/list';

    private function builder(): ChangeSetBuilder
    {
        return new ChangeSetBuilder(ValueCompare::forSchema(self::SCHEMA), ['Brand', 'Model']);
    }

    /** @param array<string, mixed> $fields */
    private static function row(string $id, array $fields, array $urls, string $state = 'pending', array $extra = []): DatasetRow
    {
        $fs = [];
        foreach ($fields as $k => $v) {
            if ($v === null || $v === '') { continue; }
            foreach ($urls as $u) { $fs[$k][] = ['value' => $v, 'host' => (string) parse_url($u, PHP_URL_HOST), 'url' => $u, 'at' => '2026-11-01T10:00:00Z']; }
        }
        return new DatasetRow($id, 'ds', 1, $fields, ['source' => 'extract', 'url' => $urls[0], 'host' => (string) parse_url($urls[0], PHP_URL_HOST)], [], 80, $state, null, 'k:' . $id,
            $fs, array_map(static fn(string $u): array => ['host' => (string) parse_url($u, PHP_URL_HOST), 'url' => $u, 'at' => '2026-11-01T10:00:00Z'] + $extra, $urls));
    }

    /** @param list<DatasetRow> $rows @return array<string, DatasetRow> */
    private static function byId(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) { $out[$r->id] = $r; }
        return $out;
    }

    private static function read(string $url, string $family, int $page, bool $ok, int $entries = 3, string $why = ''): array
    {
        return ['t' => 'read', 'url' => $url, 'family' => $family, 'page' => $page, 'ok' => $ok, 'entries' => $entries, 'why' => $why, 'run' => 'r2'];
    }

    private static function seen(string $row, string $url, array $fields, string $outcome = 'same'): array
    {
        return ['t' => 'seen', 'row' => $row, 'outcome' => $outcome, 'url' => $url, 'fields' => $fields, 'run' => 'r2'];
    }

    /** @return array<string, mixed> */
    private static function byStatus(array $set, string $status): array
    {
        $out = [];
        foreach ($set['rows'] as $r) { if ($r['status'] === $status) { $out[$r['row']] = $r; } }
        return $out;
    }

    private function fourRows(): array
    {
        return [
            self::row('r1', ['Brand' => 'Ecovacs', 'Model' => 'T50', 'Price' => '399', 'Shop' => 'Amazon'], [self::A]),
            self::row('r2', ['Brand' => 'Mova', 'Model' => 'E40', 'Price' => '379', 'Shop' => 'Otto'], [self::A]),
            self::row('r3', ['Brand' => 'Dreame', 'Model' => 'L10s', 'Price' => '359', 'Shop' => ''], [self::A2]),
            self::row('r4', ['Brand' => 'Roborock', 'Model' => 'Q7', 'Price' => '209', 'Shop' => 'MediaMarkt'], [self::B]),
        ];
    }

    public function test_a_price_its_listing_now_shows_otherwise_is_a_change_and_an_entry_it_no_longer_lists_is_missing(): void
    {
        $before = $this->fourRows();
        $snap = Snapshot::of('s2', $before, 1000);
        $tape = [
            ['t' => 'family', 'family' => 'fa', 'start' => self::A, 'extent' => 2],
            self::read(self::A, 'fa', 1, true, 1), self::read(self::A2, 'fa', 2, true, 1),
            ['t' => 'family_done', 'family' => 'fa', 'pages' => 2, 'failed' => false],
            self::read(self::B, 'fb', 1, true, 1),
            self::seen('r1', self::A, ['Brand' => 'ECOVACS', 'Model' => 'T50', 'Price' => '349,00 €', 'Shop' => 'Amazon'], 'merged'),
            self::seen('r3', self::A2, ['Brand' => 'Dreame', 'Model' => 'L10s', 'Price' => '359.00', 'Shop' => 'Saturn'], 'merged'),
            self::seen('r4', self::B, ['Brand' => 'Roborock', 'Model' => 'Q7', 'Price' => '209']),
        ];
        // The merge kept the old price (more sources never backed the new one): the stored row still says 399.
        $now = self::byId([$before[0]->with(['fields' => ['Price' => '399'] + $before[0]->fields]), $before[1], $before[2]->with(['fields' => ['Shop' => 'Saturn'] + $before[2]->fields]), $before[3]]);

        $out = $this->builder()->build($snap, $tape, $now, [], ['dataset' => 'ds', 'search' => 's2']);
        $set = $out['set'];

        $this->assertSame(['new' => 0, 'changed' => 2, 'unchanged' => 1, 'missing' => 1, 'unconfirmed' => 0, 'merged' => 0], $set['counts']);
        $changed = self::byStatus($set, 'changed');
        $this->assertSame([['field' => 'Price', 'was' => '399', 'now' => '349,00 €', 'kind' => 'changed', 'url' => self::A, 'host' => 'shop-a.example']], $changed['r1']['changes']);
        $this->assertSame('Ecovacs T50', $changed['r1']['name']);
        // "359.00" is the same amount as "359": no change; the shop it lacked was read: filled.
        $this->assertSame([['field' => 'Shop', 'was' => null, 'now' => 'Saturn', 'kind' => 'filled', 'url' => self::A2, 'host' => 'shop-a.example']], $changed['r3']['changes']);
        $missing = self::byStatus($set, 'missing');
        $this->assertSame(['r2'], array_keys($missing));
        $this->assertSame(self::A, $missing['r2']['url']);
        // The changed price is written (the source that gave 399 now gives 349), and its old reading there goes.
        $this->assertSame([['row' => 'r1', 'field' => 'Price', 'value' => '349,00 €', 'url' => self::A, 'drop' => [self::A], 'was' => '399']], $out['apply']);
    }

    public function test_a_source_that_failed_to_load_never_makes_its_rows_missing(): void
    {
        $before = $this->fourRows();
        $tape = [
            self::read(self::A, 'fa', 1, true, 2), self::read(self::A2, 'fa', 2, true, 1),
            self::read(self::B, 'fb', 1, false, 0, 'Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 403"}'),
            self::seen('r1', self::A, ['Brand' => 'Ecovacs', 'Price' => '399']), self::seen('r2', self::A, ['Brand' => 'Mova', 'Price' => '379']),
            self::seen('r3', self::A2, ['Brand' => 'Dreame', 'Price' => '359']),
        ];
        $set = $this->builder()->build(Snapshot::of('s', $before, 1), $tape, self::byId($before), [], [])['set'];

        $this->assertSame(0, $set['counts']['missing']);
        $this->assertSame(1, $set['counts']['unconfirmed']);
        $u = self::byStatus($set, 'unconfirmed')['r4'];
        $this->assertStringContainsString('could not be read this time (the site answered 403)', $u['why']);
        $this->assertSame('deals-b.example', $u['host']);
        $failed = array_values(array_filter($set['sources'], static fn(array $s): bool => $s['state'] === 'failed'));
        $this->assertSame(self::B, $failed[0]['url']);
    }

    public function test_a_listing_that_gives_most_of_its_rows_no_more_is_suspect_not_a_mass_removal(): void
    {
        $rows = [];
        for ($i = 1; $i <= 6; $i++) { $rows[] = self::row("r$i", ['Brand' => "B$i", 'Model' => "M$i", 'Price' => (string) (100 + $i)], [self::A]); }
        // The page was read and gave one entry: a layout change or a reading gap, not five removals.
        $tape = [self::read(self::A, 'fa', 1, true, 1), self::seen('r1', self::A, ['Brand' => 'B1', 'Price' => '101'])];
        $set = $this->builder()->build(Snapshot::of('s', $rows, 1), $tape, self::byId($rows), [], [])['set'];

        $this->assertSame(0, $set['counts']['missing']);
        $this->assertSame(5, $set['counts']['unconfirmed']);
        $this->assertStringContainsString('gave 1 of 6 of its rows again', self::byStatus($set, 'unconfirmed')['r2']['why']);
        // A page that held rows and gives none at all is suspect too.
        $tape = [self::read(self::A, 'fa', 1, true, 0)];
        $set = $this->builder()->build(Snapshot::of('s', array_slice($rows, 0, 2), 1), $tape, self::byId(array_slice($rows, 0, 2)), [], [])['set'];
        $this->assertSame(['missing' => 0, 'unconfirmed' => 2], array_intersect_key($set['counts'], ['missing' => 0, 'unconfirmed' => 0]));
    }

    public function test_a_listing_not_read_to_its_end_or_not_read_at_all_leaves_its_rows_unconfirmed(): void
    {
        $before = $this->fourRows();
        // The walk was reopened, its first page read, its second never reached (the pass's caps): no family_done.
        $tape = [['t' => 'family', 'family' => 'fa', 'start' => self::A, 'extent' => 2], self::read(self::A, 'fa', 1, true, 2),
            self::seen('r1', self::A, ['Brand' => 'Ecovacs', 'Price' => '399'])];
        $set = $this->builder()->build(Snapshot::of('s', $before, 1), $tape, self::byId($before), [], [])['set'];

        $u = self::byStatus($set, 'unconfirmed');
        $this->assertEqualsCanonicalizing(['r2', 'r3', 'r4'], array_keys($u));
        $this->assertStringContainsString('not read again to its end', $u['r2']['why']);
        $this->assertStringContainsString('not read again this time', $u['r3']['why']);
        $this->assertSame(0, $set['counts']['missing']);
    }

    public function test_search_results_never_prove_an_entry_gone(): void
    {
        $place = 'https://maps.google.com/?cid=15216203821907139976';
        $r = self::row('m1', ['Brand' => 'Stadtmission', 'Model' => ''], [$place], 'pending', ['readable' => false]);
        $r = $r->with(['source' => ['source' => 'maps', 'url' => $place, 'readable' => false, 'query' => 'Asylberatung']]);
        $set = $this->builder()->build(Snapshot::of('s', [$r], 1), [], ['m1' => $r], [], [])['set'];

        $this->assertSame(1, $set['counts']['unconfirmed']);
        $this->assertStringContainsString("search's results", self::byStatus($set, 'unconfirmed')['m1']['why']);
    }

    public function test_a_source_that_always_disagreed_is_no_change_and_a_confirming_source_keeps_the_value(): void
    {
        // r1's 399 came from A; B always said 389. B is read again and says 389: no change. A says 399 still: confirmed.
        $r = self::row('r1', ['Brand' => 'Ecovacs', 'Model' => 'T50', 'Price' => '399'], [self::A]);
        $r = $r->with(['fieldSources' => ['Price' => [...$r->fieldSources['Price'], ['value' => '389', 'url' => self::B, 'host' => 'deals-b.example', 'at' => '2026-11-02T00:00:00Z']]] + $r->fieldSources,
            'sources' => [...$r->sources, ['host' => 'deals-b.example', 'url' => self::B, 'at' => '2026-11-02T00:00:00Z']]]);
        $tape = [self::read(self::A, 'fa', 1, true, 1), self::read(self::B, 'fb', 1, true, 1),
            self::seen('r1', self::B, ['Brand' => 'Ecovacs', 'Price' => '389'])];
        $this->assertSame(1, $this->builder()->build(Snapshot::of('s', [$r], 1), $tape, ['r1' => $r], [], [])['set']['counts']['unchanged']);

        // Two sources gave 399; one now says 349, the other still 399: the value stands.
        $two = self::row('r1', ['Brand' => 'Ecovacs', 'Model' => 'T50', 'Price' => '399'], [self::A, self::B]);
        $tape = [self::read(self::A, 'fa', 1, true, 1), self::read(self::B, 'fb', 1, true, 1),
            self::seen('r1', self::A, ['Price' => '349']), self::seen('r1', self::B, ['Price' => '399'])];
        $this->assertSame(1, $this->builder()->build(Snapshot::of('s', [$two], 1), $tape, ['r1' => $two], [], [])['set']['counts']['unchanged']);
    }

    public function test_new_rows_merged_rows_and_rows_cut_before(): void
    {
        $before = $this->fourRows();
        $before[] = self::row('cut1', ['Brand' => 'Junk'], [self::A], 'cut');
        $new = self::row('n1', ['Brand' => 'Lefant', 'Model' => 'M320'], [self::B]);
        $newCut = self::row('n2', ['Brand' => 'Spam'], [self::B], 'cut');
        $tape = [self::read(self::A, 'fa', 1, true, 2), self::read(self::A2, 'fa', 2, true, 1), self::read(self::B, 'fb', 1, true, 2),
            // r2 was merged into r1 during the session (one entity once); a sighting of the row it went into counts for it.
            self::seen('r2', self::A, ['Brand' => 'Ecovacs', 'Price' => '399']), self::seen('r3', self::A2, ['Price' => '359']),
            self::seen('r4', self::B, ['Price' => '209']), self::seen('n1', self::B, ['Brand' => 'Lefant'], 'inserted')];
        $now = self::byId([$before[0], $before[2], $before[3], $before[4], $new, $newCut]);

        $set = $this->builder()->build(Snapshot::of('s', $before, 1), $tape, $now, ['r2' => 'r1'], [])['set'];

        $this->assertSame(['new' => 1, 'changed' => 0, 'unchanged' => 3, 'missing' => 0, 'unconfirmed' => 0, 'merged' => 1], $set['counts']);
        $this->assertSame('r1', self::byStatus($set, 'merged')['r2']['into']);
        $this->assertSame('Lefant M320', self::byStatus($set, 'new')['n1']['name']);
    }

    public function test_amounts_and_texts_are_compared_normalised(): void
    {
        $c = ValueCompare::forSchema(self::SCHEMA);
        $this->assertTrue($c->same('Price', '1.299,00 €', '1299'));
        $this->assertTrue($c->same('Price', '1,299.00', '1299.0'));
        $this->assertTrue($c->same('Price', 'EUR 349', '349,00'));
        $this->assertFalse($c->same('Price', '349', '399'));
        $this->assertTrue($c->same('Shop', ' MediaMarkt ', 'mediamarkt'));
        $this->assertFalse($c->same('Shop', 'Saturn', 'MediaMarkt'));
    }
}
