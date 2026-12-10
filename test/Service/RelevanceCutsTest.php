<?php
namespace Test\Service;

use App\Lib\Harvester\Service\RowConfirmation;
use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanStatus, PlanVersion, RunStage, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Service\{RunExecutor, RunService, RunServiceFactory};
use PHPUnit\Framework\TestCase;

/**
 * Rows whose evidence places them outside the search's location are cut with a reason, never
 * deleted, and never against the user's own marks; a host whose rows are mostly outside is read
 * last. Fixtures are made up.
 */
final class RelevanceCutsTest extends TestCase
{
    private string $dir;
    private RunService $svc;
    private RowStores $repo;
    private string $ds;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_relevance_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->svc = RunServiceFactory::fileBacked($this->dir);
        $this->repo = new RowStores($this->dir . '/rows');
        $this->ds = $this->dataset($this->svc, 'Morocco');
    }

    protected function tearDown(): void
    {
        $this->rmdir($this->dir);
    }

    private function rmdir(string $path): void
    {
        if (!is_dir($path)) { return; }
        foreach (scandir($path) as $e) {
            if ($e === '.' || $e === '..') { continue; }
            $full = $path . '/' . $e;
            is_dir($full) ? $this->rmdir($full) : unlink($full);
        }
        rmdir($path);
    }

    private function dataset(RunService $svc, ?string $location): string
    {
        return $svc->createCustomDataset(WorkspaceContext::default(), 'Find workshops', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
        ], ['mode' => 'search'] + ($location !== null ? ['serp_location' => $location] : []))->id;
    }

    private function row(string $id, string $phone, string $host, string $state = 'pending', ?string $reason = null, array $notes = []): DatasetRow
    {
        $seen = ['host' => $host, 'url' => "https://$host/list/$id", 'at' => '2026-11-10T09:00:00Z'];
        $fields = ['name' => "Atelier $id", 'phone' => $phone];
        $fs = ['name' => [['value' => $fields['name']] + $seen], 'phone' => [['value' => $phone] + $seen]];
        return $this->repo->saveWithNextRev(new DatasetRow($id, $this->ds, 1, $fields, $seen, [], 50, $state, $reason, 'raw:' . $id, $fs, [$seen], null, 0, $notes));
    }

    public function test_rows_outside_the_location_are_cut_with_a_reason_and_kept(): void
    {
        $this->row('a1', '+33 4 78 94 58 29', 'dir-a.example');
        $this->row('a2', '0522 12 34 56', 'dir-a.example');
        $this->row('a3', '', 'dir-a.example');

        $result = $this->svc->applyRelevance($this->ds);

        $this->assertSame(['a1'], $result['cut']);
        $a1 = $this->repo->find('a1');
        $this->assertSame('cut', $a1->reviewState);
        $this->assertSame('outside Morocco', $a1->reviewReason);
        $this->assertSame('out', $a1->notes['relevance']['class']);
        $this->assertTrue($a1->notes['relevance']['cut']);
        $this->assertNotEmpty($a1->notes['relevance']['evidence']);
        $this->assertSame('pending', $this->repo->find('a2')->reviewState);
        $this->assertSame('pending', $this->repo->find('a3')->reviewState, 'unknown rows stay');
        $this->assertCount(3, $this->svc->rows($this->ds, ['includeCut' => true]), 'nothing is deleted');
        $this->assertSame(1, $this->svc->getDataset($this->ds)->stats['relevance']['out']);
    }

    public function test_the_users_marks_win_and_a_restored_row_is_not_cut_again(): void
    {
        $this->row('k', '+33 4 78 94 58 29', 'dir-a.example', 'kept');
        $this->row('c', '+33 4 78 94 58 30', 'dir-a.example', 'cut', 'not a workshop');
        $this->row('r', '+33 4 78 94 58 31', 'dir-a.example');

        $this->assertSame(['r'], $this->svc->applyRelevance($this->ds)['cut']);
        $this->assertSame('kept', $this->repo->find('k')->reviewState, 'a row the user kept is never cut');
        $this->assertSame('not a workshop', $this->repo->find('c')->reviewReason, "the user's own cut keeps its reason");

        $this->svc->markRows($this->ds, ['r'], 'clear');   // the user restores it
        $this->assertSame([], $this->svc->applyRelevance($this->ds)['cut']);
        $this->assertSame('pending', $this->repo->find('r')->reviewState);
    }

    public function test_restore_locks_a_cut_row_so_the_location_cut_never_takes_it_again(): void
    {
        // The workbook's Restore (mark=restore) on a row the engine cut, and on one the person cut: both kept.
        $this->row('e', '+33 4 78 94 58 29', 'dir-a.example');
        $this->row('u', '+33 4 78 94 58 30', 'dir-a.example');
        $this->svc->markRows($this->ds, ['u'], 'cut', ['u' => 'not a workshop']);
        $this->assertSame(['e'], $this->svc->applyRelevance($this->ds)['cut']);

        $this->svc->markRows($this->ds, ['e', 'u'], 'restore');
        foreach (['e', 'u'] as $id) {
            $r = $this->repo->find($id);
            $this->assertSame(['kept', null, null], [$r->reviewState, $r->reviewReason, $r->reviewCode], $id . ': kept, the cut\'s reason gone');
        }
        $this->assertSame([], $this->svc->applyRelevance($this->ds)['cut'], 'never cut again');
        $this->assertSame(['kept', 'kept'], [$this->repo->find('e')->reviewState, $this->repo->find('u')->reviewState]);

        // A clear (scripts, older pages) only unmarks a row the person cut: the location cut takes it as any row.
        $this->row('c', '+33 4 78 94 58 31', 'dir-a.example');
        $this->svc->markRows($this->ds, ['c'], 'cut', ['c' => 'not a workshop']);
        $this->svc->markRows($this->ds, ['c'], 'clear');
        $this->assertSame(['c'], $this->svc->applyRelevance($this->ds)['cut']);
    }

    public function test_a_cut_row_whose_evidence_now_places_it_in_the_location_comes_back(): void
    {
        $this->row('a1', '+33 4 78 94 58 29', 'dir-a.example');
        $this->svc->applyRelevance($this->ds);
        $this->svc->updateRow($this->ds, 'a1', static fn(DatasetRow $r): DatasetRow => $r->with(['fields' => ['phone' => '0522 12 34 56'] + $r->fields, 'fieldSources' => ['phone' => [['value' => '0522 12 34 56']]] + $r->fieldSources]));

        $result = $this->svc->applyRelevance($this->ds);

        $this->assertSame(['a1'], $result['restored']);
        $this->assertSame('pending', $this->repo->find('a1')->reviewState);
        $this->assertNull($this->repo->find('a1')->reviewReason);
    }

    public function test_a_cut_the_user_gave_their_own_reason_is_theirs_and_never_restored(): void
    {
        $this->row('a1', '+33 4 78 94 58 29', 'dir-a.example');
        $this->svc->applyRelevance($this->ds);
        $this->svc->markRows($this->ds, ['a1'], 'cut', ['a1' => 'outside the brief']);
        $this->svc->updateRow($this->ds, 'a1', static fn(DatasetRow $r): DatasetRow => $r->with(['fields' => ['phone' => '0522 12 34 56'] + $r->fields, 'fieldSources' => ['phone' => [['value' => '0522 12 34 56']]] + $r->fieldSources]));

        $this->assertSame([], $this->svc->applyRelevance($this->ds)['restored']);
        $this->assertSame('outside the brief', $this->repo->find('a1')->reviewReason);
    }

    public function test_a_host_whose_rows_are_mostly_outside_is_lowered_in_the_frontier_and_raised_again(): void
    {
        foreach (['b1', 'b2', 'b3'] as $i => $id) { $this->row($id, '+33 4 78 94 58 2' . $i, 'abroad.example'); }
        $this->row('c1', '0522 12 34 56', 'local.example');
        $this->svc->updateDataset($this->ds, []);
        (new \App\Lib\Harvester\Repository\File\FileFrontierRepository($this->dir . '/frontier'))
            ->update($this->ds, static fn(): array => ['search_id' => 's1', 'epoch' => 'e1', 'cursors' => []]);

        $result = $this->svc->applyRelevance($this->ds);

        $this->assertSame(['abroad.example'], $result['lowered']);
        $this->assertSame(['abroad.example' => ['off_target']], $this->svc->frontier($this->ds)['lowered']);

        foreach (['b1', 'b2', 'b3'] as $id) { $this->svc->markRows($this->ds, [$id], 'keep'); }
        $this->svc->applyRelevance($this->ds);
        $this->assertArrayNotHasKey('lowered', $this->svc->frontier($this->ds), 'kept rows are the user saying the host is fine');
    }

    public function test_a_search_without_a_location_cuts_nothing(): void
    {
        $this->ds = $this->dataset($this->svc, null);
        $this->row('a1', '+33 4 78 94 58 29', 'dir-a.example');
        $this->assertNull($this->svc->applyRelevance($this->ds));
        $this->assertSame('pending', $this->repo->find('a1')->reviewState);
    }

    public function test_a_row_whose_value_falls_outside_a_range_the_request_names_is_cut_reversibly(): void
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Papers published in 2025 and 2026', [
            ['name' => 'title', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'year', 'type' => 'number', 'rules' => ['hint' => ['2025', '2026']]],
        ], ['mode' => 'search'])->id;
        $list = 'https://papers.example/list';
        (new \App\Lib\Harvester\Read\PageCache($this->dir . '/cache/' . $ds))->put($list, 'html-text',
            '<ul><li>An older paper. J. Doe. (2021)</li><li>A recent paper (2025)</li><li>A paper of no stated year</li>'
            . '<li>Kept by the user (2019)</li><li>A paper the page dates nowhere</li></ul>', 0, 'html');
        $save = fn(string $id, array $fields, string $state = 'pending', ?string $reason = null, array $notes = []): DatasetRow => $this->repo->saveWithNextRev(
            new DatasetRow($id, $ds, 1, $fields, ['url' => $list], [], 50, $state, $reason, 'raw:' . $id, [], [], null, 0, $notes));
        $save('old', ['title' => 'An older paper', 'year' => '2021']);
        $save('new', ['title' => 'A recent paper', 'year' => '2025']);
        $save('unknown', ['title' => 'A paper of no stated year']);
        $save('kept', ['title' => 'Kept by the user', 'year' => '2019'], 'kept');
        $save('unshown', ['title' => 'A paper the page dates nowhere', 'year' => '2018']);

        $result = $this->svc->applyRelevance($ds);

        // Cut only for a value outside the range; a value unknown or not shown on its page stays, marked (Simo, 2026-12-08).
        $this->assertSame(['old'], $result['range']['cut'] ?? null);
        $this->assertSame(['unknown', 'unshown'], $result['range']['marked'] ?? null);
        $old = $this->repo->find('old');
        $this->assertSame(['cut', 'Year not 2025 or 2026 (2021)'], [$old->reviewState, $old->reviewReason]);
        $this->assertSame(['outside_range', 'year', '2021'], [$old->notes['relevance']['code'], $old->notes['relevance']['field'], $old->notes['relevance']['value']]);
        $this->assertSame('2021', $old->fields['year'], 'the value stays, to show why');
        $this->assertSame('pending', $this->repo->find('new')->reviewState);
        $this->assertSame(RowConfirmation::CONFIRMED, RowConfirmation::level($this->repo->find('new')));
        // An unknown year stays in the table, partly confirmed, its cell marked; the fills still read it (waitsForFill).
        $unknown = $this->repo->find('unknown');
        $this->assertSame(['pending', null], [$unknown->reviewState, $unknown->reviewReason]);
        $this->assertSame(RowConfirmation::PARTLY, RowConfirmation::level($unknown));
        $this->assertSame([['field' => 'year', 'text' => 'Year not confirmed: no page read gives it']], RowConfirmation::unconfirmed($unknown));
        $this->assertTrue(\App\Lib\Harvester\Service\RelevanceCuts::waitsForFill($unknown));
        $this->assertSame('kept', $this->repo->find('kept')->reviewState, "the user's marks win");
        // A value its page does not show as the entity's is not confirmed: never cut as outside, marked with what was read.
        $unshown = $this->repo->find('unshown');
        $this->assertSame(['pending', 'outside_range', '2018'], [$unshown->reviewState, $unshown->notes[RowConfirmation::NOTE]['year']['code'] ?? null,
            $unshown->notes[RowConfirmation::NOTE]['year']['value'] ?? null]);
        $this->assertSame('Year not 2025 or 2026 (2018) on papers.example, not confirmed', RowConfirmation::unconfirmed($unshown)[0]['text']);
        $leads = (array) ($this->svc->getDataset($ds)->stats['leads']['items'] ?? []);
        $this->assertSame(['A paper of no stated year', 'A paper the page dates nowhere'], array_column($leads, 'name'), 'followed to their own pages');
        $this->assertSame([true, true], array_column($leads, 'in_table'));

        // The year read again (a fill corrected it, its page shows it): the cut made here is undone.
        (new \App\Lib\Harvester\Read\PageCache($this->dir . '/cache/' . $ds))->put('https://papers.example/old', 'html-text', '<h1>An older paper</h1><p>2026</p>', 0, 'html');
        $this->repo->saveWithNextRev($this->repo->find('old')->with(['fields' => ['title' => 'An older paper', 'year' => '2026']]));
        $this->assertSame(['old'], $this->svc->applyRelevance($ds)['range']['restored'] ?? null);
        $this->assertSame('pending', $this->repo->find('old')->reviewState);

        // The follow-up: the marked rows' own pages read. One gives a year inside: the mark comes off, the row is confirmed.
        // The other shows its 2018 next to its name: a real reason now, cut with it.
        $cache = new \App\Lib\Harvester\Read\PageCache($this->dir . '/cache/' . $ds);
        $cache->put('https://papers.example/unknown', 'html-text', '<h1>A paper of no stated year</h1><p>Published 2025</p>', 0, 'html');
        $cache->put('https://papers.example/unshown', 'html-text', '<h1>A paper the page dates nowhere</h1><p>Year: 2018</p>', 0, 'html');
        $read = fn(string $id, string $year): DatasetRow => $this->repo->saveWithNextRev($this->repo->find($id)->with(['fields' => ['year' => $year] + $this->repo->find($id)->fields,
            'fieldSources' => ['year' => [['value' => $year, 'url' => 'https://papers.example/' . $id, 'via' => 'fill']]]]));
        $read('unknown', '2025');
        $read('unshown', '2018');
        $again = $this->svc->applyRelevance($ds)['range'] ?? [];
        $this->assertSame(['unshown'], $again['cut'] ?? null);
        $unknown = $this->repo->find('unknown');
        $this->assertSame(['pending', RowConfirmation::CONFIRMED], [$unknown->reviewState, RowConfirmation::level($unknown)], 'its page confirms it');
        $this->assertArrayNotHasKey(RowConfirmation::NOTE, $unknown->notes);
        $unshown = $this->repo->find('unshown');
        $this->assertSame(['cut', 'Year not 2025 or 2026 (2018)'], [$unshown->reviewState, $unshown->reviewReason], 'its page shows it outside');
    }

    public function test_a_posting_date_written_relative_to_its_reading_is_read_from_then(): void
    {
        // Dataset 2b9356ab646e90fe: "posted within the last 30 days" (run_date-30d) on a run of 7 December; Google Jobs records
        // read on 6 December gave "4 days ago", and the rows waited for their own pages (none read) until the pass end cut them.
        // Now (Simo, 2026-12-08: keep, mark, export choice) a posting's date is its record's own: inside the window the row is
        // confirmed, outside it is cut with the reason in plain words; a date nothing settles leaves the row in the table marked.
        \App\Lib\Harvester\Validators\RunDate::fix('2026-12-07');
        try {
            $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Remote part time gigs for senior php developer / software engineer.', [
                ['name' => 'job_title', 'type' => 'string', 'required' => true, 'role' => 'identity'],
                ['name' => 'company', 'type' => 'string'],
                ['name' => 'posted_date', 'type' => 'date'],
            ], ['mode' => 'search', 'constraints' => [['column' => 'posted_date', 'comparison' => 'at_least', 'bound' => 'run_date-30d']]])->id;
            $save = function (string $id, string $posted, ?string $at, ?string $updated = null, bool $record = true) use ($ds): void {
                $seen = ($record ? ['host' => 'www.google.com', 'url' => "https://www.google.com/search?q=php&ibp=htl;jobs#$id", 'record' => 'jobs']
                    : ['host' => 'jobleads.example', 'url' => "https://jobleads.example/job/$id"]) + ($at !== null ? ['at' => $at] : []);
                $fields = ['job_title' => "Senior PHP Developer $id", 'company' => "Studio $id", 'posted_date' => $posted];
                $fs = array_map(static fn($v): array => [['value' => $v] + $seen], $fields);
                $this->repo->saveWithNextRev(new DatasetRow($id, $ds, 1, $fields, $seen, [], 50, 'pending', null, 'raw:' . $id, $fs, [$seen], $updated, 0, []));
            };
            $save('g4', '4 days ago', '2026-12-06T13:54:14Z');
            $save('g5', 'Posted 5 days ago', '2026-12-06T13:54:14Z');
            $save('fr', 'il y a 3 jours', '2026-12-06T13:54:14Z');
            $save('upd', 'yesterday', null, '2026-12-06T13:54:14Z');   // no source time: the row's update
            $save('g45', '45 days ago', '2026-12-06T13:54:14Z');
            $save('g30', '30+ days ago', '2026-12-06T13:54:14Z');
            $save('old', '4 days ago', '2026-10-20T08:00:00Z');   // read long before the run: 16 October
            $save('none', '4 days ago', null);                     // no read time at all: unknown, as before
            $save('board', '45 days ago', '2026-12-06T13:54:14Z', null, false);   // a job board's list, no saved copy of it

            $result = $this->svc->applyRelevance($ds);

            foreach (['g4', 'g5', 'fr', 'upd'] as $id) {
                $row = $this->repo->find($id);
                $this->assertSame(['pending', RowConfirmation::CONFIRMED], [$row->reviewState, RowConfirmation::level($row)], $id . ': inside the last 30 days, confirmed');
            }
            $this->assertEqualsCanonicalizing(['g45', 'g30', 'old'], $result['range']['cut'] ?? null);
            // Outside: cut, the reason in plain words, the value kept to show why.
            $g45 = $this->repo->find('g45');
            $this->assertSame(['cut', 'Posted more than 30 days ago (45 days ago)', 'posted_date', '45 days ago'],
                [$g45->reviewState, $g45->reviewReason, $g45->notes['relevance']['field'] ?? null, $g45->notes['relevance']['value'] ?? null]);
            $this->assertSame('45 days ago', $g45->fields['posted_date'], 'the stored value stays as read');
            $this->assertSame('Posted more than 30 days ago (4 days ago, read Oct 20)', $this->repo->find('old')->reviewReason, 'read long before: said when');
            // Never cut because it could not be confirmed: no read time, or a list's value no saved page shows.
            $this->assertEqualsCanonicalizing(['none', 'board'], $result['range']['marked'] ?? null);
            foreach (['none', 'board'] as $id) {
                $row = $this->repo->find($id);
                $this->assertSame(['pending', RowConfirmation::PARTLY], [$row->reviewState, RowConfirmation::level($row)], $id);
            }
            $this->assertSame('Posted more than 30 days ago (45 days ago) on jobleads.example, not confirmed', RowConfirmation::unconfirmed($this->repo->find('board'))[0]['text']);
        } finally {
            \App\Lib\Harvester\Validators\RunDate::fix(null);
        }
    }

    public function test_a_requested_range_almost_every_value_falls_outside_is_kept_and_said(): void
    {
        // The user's own range is never switched off, but a search whose values almost all fall
        // outside it says so in plain words.
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Channels with over 100,000 subscribers', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'subscribers', 'type' => 'number', 'rules' => ['min' => 100000]],
        ], ['mode' => 'search'])->id;
        foreach (range(1, 12) as $i) {
            $this->repo->saveWithNextRev(new DatasetRow("c$i", $ds, 1, ['name' => "Channel $i", 'subscribers' => $i === 1 ? '2M' : '5K'],
                ['url' => 'https://channels.example/list'], [], 50, 'pending', null, 'raw:c' . $i, [], [], null, 0, []));
        }

        $result = $this->svc->applyRelevance($ds);

        $this->assertSame(['Almost every subscribers read (11 of 12) is outside the range your request names (min 100000): those rows are cut or marked not confirmed, the range is kept as you asked.'],
            $result['range']['notices'] ?? null);
    }

    public function test_a_country_written_out_is_inside_a_range_that_names_its_code(): void
    {
        // "at US and UK retailers": a country written out ("United States") is the US, never outside.
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Prices at major US and UK retailers', [
            ['name' => 'retailer', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'country', 'type' => 'string', 'rules' => ['hint' => ['US', 'UK']]],
        ], ['mode' => 'search'])->id;
        $list = 'https://prices.example/list';
        (new \App\Lib\Harvester\Read\PageCache($this->dir . '/cache/' . $ds))->put($list, 'html-text',
            '<ul><li>Alpha Shop, United States</li><li>Beta Shop, United Kingdom</li><li>Gamma Shop, France</li></ul>', 0, 'html');
        foreach (['a' => ['Alpha Shop', 'United States'], 'b' => ['Beta Shop', 'United Kingdom'], 'g' => ['Gamma Shop', 'France']] as $id => [$n, $c]) {
            $this->repo->saveWithNextRev(new DatasetRow($id, $ds, 1, ['retailer' => $n, 'country' => $c], ['url' => $list], [], 50, 'pending', null, 'raw:' . $id, [], [], null, 0, []));
        }

        $result = $this->svc->applyRelevance($ds);

        $this->assertSame(['g'], $result['range']['cut'] ?? null);
        $this->assertSame('pending', $this->repo->find('a')->reviewState);
    }

    public function test_an_offer_of_another_item_is_cut_reversibly_and_an_unknown_one_flagged(): void
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Prices of the Phone X Pro 256 GB, new', [
            ['name' => 'retailer', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'capacity', 'type' => 'string'], ['name' => 'condition', 'type' => 'string'],
        ], ['mode' => 'search', 'item' => ['name' => 'Phone X Pro', 'qualifiers' => ['capacity' => '256 GB', 'condition' => 'new']]])->id;
        $seen = ['host' => 'shop.example', 'url' => 'https://shop.example/p', 'at' => '2026-11-14T09:00:00Z'];
        $save = function (string $id, array $fields, array $flags = []) use ($ds, $seen): void {
            $fs = [];
            foreach ($fields as $f => $v) { $fs[$f] = [['value' => $v] + $seen + (isset($flags[$f]) ? ['flags' => $flags[$f]] : [])]; }
            $this->repo->saveWithNextRev(new DatasetRow($id, $ds, 1, $fields, $seen, [], 50, 'pending', null, 'raw:' . $id, $fs, [$seen], null, 0, []));
        };
        $save('renewed', ['retailer' => 'Alpha', 'capacity' => '256GB', 'condition' => 'Renewed']);
        $save('right', ['retailer' => 'Beta', 'capacity' => '256GB', 'condition' => 'New']);
        $save('unknown', ['retailer' => 'Gamma', 'capacity' => '256 GB']);
        $save('doubted', ['retailer' => 'Delta', 'capacity' => '512 GB', 'condition' => 'new'], ['capacity' => ['unverified']]);

        $result = $this->svc->applyRelevance($ds);

        $this->assertSame(['renewed'], $result['item']['cut'] ?? null);
        $r = $this->repo->find('renewed');
        $this->assertSame(['cut', 'a different item', 'condition'], [$r->reviewState, $r->reviewReason, $r->notes['relevance']['field'] ?? null]);
        $this->assertSame('pending', $this->repo->find('right')->reviewState);
        $this->assertSame(['class' => 'unconfirmed', 'fields' => ['condition']], $this->repo->find('unknown')->notes['item'] ?? null);
        $this->assertSame(['pending', ['capacity']], [$this->repo->find('doubted')->reviewState, $this->repo->find('doubted')->notes['item']['fields'] ?? null], 'an unconfirmed value never cuts');

        // Read again as new on its own page: the cut made here is undone.
        $this->repo->saveWithNextRev($this->repo->find('renewed')->with(['fields' => ['retailer' => 'Alpha', 'capacity' => '256GB', 'condition' => 'new'],
            'fieldSources' => ['condition' => [['value' => 'new'] + $seen]]]));
        $this->assertSame(['renewed'], $this->svc->applyRelevance($ds)['item']['restored'] ?? null);
    }

    /**
     * The re-canary of 2026-11-24 ("Collect tech conferences in Europe in 2027"): the drafter set the item's qualifiers
     * {year: 2027, region: Europe}, and the region column held a city, a part of a country or the listing's category. Nine
     * right conferences were cut as "a different item" by comparing words. A place qualifier is checked as a place now.
     *
     * @return array{0: string, 1: \Closure(string, array<string, string>): void}
     */
    private function conferences(string $objective): array
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), $objective, [
            ['name' => 'conference_name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'city', 'type' => 'string', 'role' => 'contact'], ['name' => 'country', 'type' => 'string', 'role' => 'contact'],
            ['name' => 'year', 'type' => 'string'], ['name' => 'region', 'type' => 'string'],
        ], ['mode' => 'search', 'item' => ['name' => 'tech conference', 'qualifiers' => ['year' => '2027', 'region' => 'Europe']]])->id;
        $save = function (string $id, array $fields) use ($ds): void {
            $seen = ['host' => 'events.example', 'url' => 'https://events.example/list', 'at' => '2026-11-24T12:00:00Z'];
            $fields = ['conference_name' => ucfirst($id) . ' Conf'] + $fields;
            $fs = [];
            foreach ($fields as $f => $v) { $fs[$f] = [['value' => $v] + $seen]; }
            $this->repo->saveWithNextRev(new DatasetRow($id, $ds, 1, $fields, $seen, [], 50, 'pending', null, 'raw:' . $id, $fs, [$seen], null, 0, []));
        };
        return [$ds, $save];
    }

    public function test_a_place_qualifier_is_checked_as_a_place_never_by_its_words(): void
    {
        [$ds, $save] = $this->conferences('Collect tech conferences in Europe in 2027 with their name, dates, city, country, ticket price, and website');
        // As recorded: a region the column holds as a part of a country, a city, or the listing's category.
        $save('devoxx', ['city' => 'Antwerp', 'country' => 'Belgium', 'year' => '2027', 'region' => 'Flanders']);
        $save('ndc', ['city' => 'Oslo', 'country' => 'Norway', 'year' => '2027', 'region' => 'Oslo']);
        $save('oss', ['city' => 'Glasgow', 'country' => 'United Kingdom', 'year' => '2027', 'region' => 'Developer & Engineering']);
        $save('react', ['city' => 'Alicante', 'country' => 'Spain', 'year' => '2027', 'region' => 'Developer & Engineering']);
        $save('pede', ['city' => 'Amsterdam', 'country' => 'Netherlands', 'year' => '2027', 'region' => 'EMEA']);
        $save('vdt', ['city' => 'Lugano', 'country' => 'Switzerland', 'year' => '2027', 'region' => 'Ticino']);
        $save('europe', ['year' => '2027', 'region' => 'Europe']);
        // A category alone says nothing of the place: never a cut.
        $save('category', ['year' => '2027', 'region' => 'Developer & Engineering']);
        // Another place the column names, and another year: another item, as before.
        $save('latam', ['city' => 'Bogotá', 'year' => '2027', 'region' => 'South America']);
        $save('older', ['city' => 'Berlin', 'country' => 'Germany', 'year' => '2026', 'region' => 'Europe']);
        // Outside the place on its other columns: the search's own location check cuts it, with its own reason.
        $save('boston', ['city' => 'Boston', 'country' => 'United States', 'year' => '2027', 'region' => 'Massachusetts']);

        $result = $this->svc->applyRelevance($ds);

        $cut = $result['item']['cut'] ?? null;
        sort($cut);
        $this->assertSame(['latam', 'older'], $cut, 'no right conference cut as a different item');
        foreach (['devoxx', 'ndc', 'oss', 'react', 'pede', 'vdt', 'europe', 'category'] as $id) {
            $r = $this->repo->find($id);
            $this->assertSame('pending', $r->reviewState, $id);
            $this->assertArrayNotHasKey('item', $r->notes, $id . ': the place is the search\'s own location check\'s');
        }
        $this->assertSame(['region', 'South America'], [$this->repo->find('latam')->notes['relevance']['field'] ?? null, $this->repo->find('latam')->notes['relevance']['value'] ?? null]);
        $this->assertSame(['cut', 'outside the requested area'], [$this->repo->find('boston')->reviewState, $this->repo->find('boston')->reviewReason]);
    }

    public function test_without_a_location_of_its_own_a_search_checks_its_place_qualifier_on_the_rows_place(): void
    {
        // No location wording ("European"): the search has no location check of its own, so the item's place is checked here.
        [$ds, $save] = $this->conferences('Collect European tech conferences of 2027 with their name, city and country');
        $save('ndc', ['city' => 'Oslo', 'country' => 'Norway', 'year' => '2027', 'region' => 'Oslo']);
        $save('oss', ['city' => 'Glasgow', 'country' => 'United Kingdom', 'year' => '2027', 'region' => 'Developer & Engineering']);
        $save('boston', ['city' => 'Boston', 'country' => 'United States', 'year' => '2027', 'region' => 'Massachusetts']);
        $save('category', ['year' => '2027', 'region' => 'Developer & Engineering']);

        $result = $this->svc->applyRelevance($ds);

        $this->assertSame(['boston'], $result['item']['cut'] ?? null, 'its own country is outside the place asked');
        $this->assertSame(['cut', 'a different item', 'region'], [$this->repo->find('boston')->reviewState, $this->repo->find('boston')->reviewReason,
            $this->repo->find('boston')->notes['relevance']['field'] ?? null]);
        $this->assertSame('US', $this->repo->find('boston')->notes['relevance']['place'] ?? null);
        foreach (['ndc', 'oss'] as $id) {
            $this->assertSame('pending', $this->repo->find($id)->reviewState, $id);
            $this->assertArrayNotHasKey('item', $this->repo->find($id)->notes, $id . ': in the place asked');
        }
        $this->assertSame(['pending', ['class' => 'unconfirmed', 'fields' => ['region']]], [$this->repo->find('category')->reviewState,
            $this->repo->find('category')->notes['item'] ?? null], 'a category says nothing of the place: flagged for its own page, never cut');
    }

    public function test_a_row_the_judge_found_off_the_subject_is_cut_reversibly_and_an_unsure_one_flagged(): void
    {
        $off = ['class' => 'off', 'quote' => 'SpaceOps 2027', 'reason' => 'a space operations conference'];
        $save = function (string $id, array $subject, string $state = 'pending', ?string $reason = null, array $notes = []): void {
            $seen = ['host' => 'dir-a.example', 'url' => "https://dir-a.example/list/$id", 'at' => '2026-11-14T09:00:00Z'];
            $fields = ['name' => "Event $id", 'phone' => ''];
            $this->repo->saveWithNextRev(new DatasetRow($id, $this->ds, 1, $fields, $seen + ($subject !== [] ? ['subject' => $subject] : []), [], 50,
                $state, $reason, 'raw:' . $id, ['name' => [['value' => $fields['name']] + $seen]], [$seen], null, 0, $notes));
        };
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Collect tech conferences', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
        ], ['mode' => 'search'])->id;
        $this->ds = $ds;
        $save('off', $off);
        $save('on', []);
        $save('unsure', ['class' => 'unsure', 'quote' => 'BIM World 2027', 'reason' => 'construction software']);
        $save('kept', $off, 'kept');
        $save('theirs', $off, 'cut', 'not interested');

        $result = $this->svc->applyRelevance($ds);

        $this->assertSame(['off'], $result['subject']['cut'] ?? null);
        $r = $this->repo->find('off');
        $this->assertSame(['cut', 'not what was asked for'], [$r->reviewState, $r->reviewReason]);
        $this->assertSame(['class' => 'out', 'cut' => true, 'code' => 'off_topic', 'reason' => 'not what was asked for',
            'quote' => 'SpaceOps 2027', 'why' => 'a space operations conference'], $r->notes['relevance']);
        $this->assertSame('pending', $this->repo->find('on')->reviewState);
        $u = $this->repo->find('unsure');
        $this->assertSame('pending', $u->reviewState, 'unsure: kept');
        $this->assertSame(['class' => 'unsure', 'quote' => 'BIM World 2027', 'why' => 'construction software'], $u->notes['subject'] ?? null);
        $this->assertSame('kept', $this->repo->find('kept')->reviewState, 'the user\'s keep wins');
        $this->assertSame('not interested', $this->repo->find('theirs')->reviewReason, 'the user\'s cut keeps their reason');
        $this->assertCount(5, $this->svc->rows($ds, ['includeCut' => true]), 'nothing is deleted');

        // Restored by the user: never cut again.
        $this->repo->saveWithNextRev($this->repo->find('off')->with(['reviewState' => 'pending', 'reviewReason' => null]));
        $this->assertSame([], $this->svc->applyRelevance($ds)['subject']['cut'] ?? null);
        $this->assertSame('pending', $this->repo->find('off')->reviewState);
    }

    public function test_offers_of_one_retailer_for_the_item_asked_in_colours_it_did_not_ask_collapse_into_one_row(): void
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Prices of the Phone X Pro 256 GB', [
            ['name' => 'retailer', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'price', 'type' => 'price'], ['name' => 'currency', 'type' => 'string'],
            ['name' => 'product_name', 'type' => 'string', 'role' => 'identity'], ['name' => 'capacity', 'type' => 'string'],
        ], ['mode' => 'search', 'item' => ['name' => 'Phone X Pro', 'qualifiers' => ['capacity' => '256 GB']]])->id;
        $save = function (string $id, array $fields, string $host = 'shop.example', string $state = 'pending') use ($ds): void {
            $seen = ['host' => $host, 'url' => "https://$host/p", 'at' => '2026-11-14T09:00:00Z'];
            $fs = [];
            foreach ($fields as $f => $v) { $fs[$f] = [['value' => $v] + $seen]; }
            $this->repo->saveWithNextRev(new DatasetRow($id, $ds, 1, $fields, $seen, [], 50, $state, null, 'raw:' . $id, $fs, [$seen], null, 0, []));
        };
        $offer = static fn(string $name, string $price, string $retailer = 'Klarna', string $cap = '256GB'): array =>
            ['retailer' => $retailer, 'price' => $price, 'currency' => 'USD', 'product_name' => $name, 'capacity' => $cap];
        $save('orange', $offer('Phone X Pro, 256GB Cosmic Orange', '1069.99'));
        $save('silver', $offer('Phone X Pro, 256GB Silver', '1069.99'));
        $save('blue', $offer('Phone X Pro, 256GB Deep Blue', '1059.99'));
        $save('other', $offer('Phone X Pro, 256GB Silver', '1049.99', 'Beta Shop'), 'beta.example');
        $save('max', $offer('Phone X Pro Max, 256GB Silver', '1199.99'));
        $save('big', $offer('Phone X Pro, 512GB Silver', '1299.99', 'Klarna', '512GB'));
        $save('kept', $offer('Phone X Pro, 256GB Gold', '1079.99'), 'shop.example', 'kept');

        $result = $this->svc->applyRelevance($ds);

        $left = array_map(static fn(DatasetRow $r): string => $r->id, $this->svc->rows($ds, ['includeCut' => true]));
        sort($left);
        $this->assertSame(['big', 'blue', 'kept', 'max', 'other'], $left, 'one Klarna row for the item asked; another retailer, another model and another capacity apart');
        $blue = $this->repo->find('blue');
        $this->assertSame('1059.99', $blue->fields['price'], 'the lowest price stands');
        $this->assertContains('1069.99', array_column($blue->fieldSources['price'], 'value'), 'the others\' prices stay as its sources');
        $this->assertSame(2, $result['item']['collapsed'] ?? null);
        $this->assertSame('kept', $this->repo->find('kept')->reviewState, 'a row the user kept is never merged away');
    }

    public function test_a_retailer_s_offer_in_another_condition_never_collapses_into_its_plain_offer(): void
    {
        // The tool evaluation's iPhone search (2026-11-16): Best Buy's refurbished offer ($959.97) merged into its new one, the lowest
        // price standing, so the row read "New, $959.97". Offers whose conditions differ are two items, whatever their prices.
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Prices of the Phone X Pro 256 GB at US retailers', [
            ['name' => 'retailer', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'price', 'type' => 'price'], ['name' => 'condition', 'type' => 'string'], ['name' => 'capacity', 'type' => 'string'],
            ['name' => 'product_name', 'type' => 'string'],
        ], ['mode' => 'search', 'item' => ['name' => 'Phone X Pro', 'qualifiers' => ['capacity' => '256 GB']]])->id;
        $seen = ['host' => 'shop.example', 'url' => 'https://shop.example/p', 'at' => '2026-11-14T09:00:00Z'];
        foreach (['new' => ['1099.99', 'New'], 'refurb' => ['959.97', 'Refurbished Excellent']] as $id => [$price, $cond]) {
            $fields = ['retailer' => 'Shop', 'price' => $price, 'condition' => $cond, 'capacity' => '256GB', 'product_name' => 'Phone X Pro 256GB'];
            $fs = [];
            foreach ($fields as $f => $v) { $fs[$f] = [['value' => $v] + $seen]; }
            $this->repo->saveWithNextRev(new DatasetRow($id, $ds, 1, $fields, $seen, [], 50, 'pending', null, 'raw:' . $id, $fs, [$seen], null, 0, []));
        }
        $this->svc->applyRelevance($ds);
        $new = $this->repo->find('new');
        $this->assertNotNull($new, 'the plain offer is never merged into its refurbished one');
        $this->assertSame(['1099.99', 'New'], [$new->fields['price'], $new->fields['condition']]);
        $this->assertNotNull($this->repo->find('refurb'));
        $this->assertSame(['refurbished'], \App\Lib\Harvester\Entity\ItemQualifiers::conditionsOf($this->repo->find('refurb')->fields, 'Prices of the Phone X Pro 256 GB'));
        $this->assertSame([], \App\Lib\Harvester\Entity\ItemQualifiers::conditionsOf(['condition' => 'refurbished', 'note' => 'a long text that says it was used by many'], 'Refurbished Phone X Pro prices'),
            'a condition the request names, and words in a description, are no condition of the offer');
    }

    public function test_a_finished_pass_cuts_the_rows_it_found_outside_the_location(): void
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $onEvent(RunStage::Search, 'progress', 'searching', 1.0, []);
                $onRow(['name' => 'Atelier Lyon', 'phone' => '+33 4 78 94 58 29'], ['url' => 'https://dir.example/1']);
                $onRow(['name' => 'Atelier Rabat', 'phone' => '0537 12 34 56'], ['url' => 'https://dir.example/2']);
                return ['credits' => 0.0, 'stopReason' => 'complete'];
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir . '/b', null, $exec, false, new FileCancellationStore($this->dir . '/b/cancel'));
        $id = $this->dataset($svc, 'MA');
        $plans = new FilePlanVersionRepository($this->dir . '/b/plans');
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        $plans->save($pv);
        $svc->approvePlan($pv->id);

        $svc->startRun($id);

        $byName = [];
        foreach ($svc->rows($id, ['includeCut' => true]) as $r) { $byName[$r->fields['name']] = $r; }
        $this->assertSame('cut', $byName['Atelier Lyon']->reviewState);
        $this->assertSame('outside Morocco', $byName['Atelier Lyon']->reviewReason);
        $this->assertSame('pending', $byName['Atelier Rabat']->reviewState);
    }
}
