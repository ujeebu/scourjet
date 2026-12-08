<?php
namespace App\Test\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RowConfirmation, RunService, RunServiceFactory};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * A row marked not confirmed for a range is judged again wherever its search's rows are read (RelevanceCuts::rechecked,
 * through Rows::rows), as the pass end judges it: the table, its counts, a row alone and the export say the same, and the
 * next pass end stores what they said. The case is production's (dataset 2b9356ab646e90fe): "posted in the last 30 days",
 * its last pass end on 2026-12-07, Google Jobs' "4 days ago" read on 2026-12-06 and cut "waiting for its own page" by the
 * rule before 2026-12-08. Since release 158 a relative date counts from when it was read: that row is inside, Confirmed.
 */
final class RangeRecheckTest extends TestCase
{
    private const JOBS = 'https://www.google.com/search?q=php+jobs&ibp=htl;jobs#htidocid=';
    private const READ = '2026-12-06T13:54:14Z';

    private string $dir;
    private RunService $svc;
    private FileRowRepository $repo;
    private string $ds;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_recheck_');
        Clock::runFrom((int) strtotime('2026-12-08T10:00:00Z'));
        $this->svc = RunServiceFactory::fileBacked($this->dir);
        $this->repo = new FileRowRepository($this->dir . '/rows');
        $this->ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Senior PHP developer jobs, remote, posted in the last 30 days', [
            ['name' => 'job_title', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'company', 'type' => 'string'],
            ['name' => 'posted_date', 'type' => 'date'],
        ], ['mode' => 'search', 'constraints' => [['column' => 'posted_date', 'comparison' => 'at_least', 'bound' => 'run_date-30d']]])->id;
        // Its last pass end judged its ranges on 2026-12-07.
        $this->svc->updateDataset($this->ds, ['stats' => ['range' => ['rows' => 7, 'out' => 0, 'unconfirmed' => 4, 'fields' => [], 'at' => '2026-12-07T16:23:50Z']]]);
    }

    protected function tearDown(): void
    {
        Clock::runFrom(null);
        TestDir::remove($this->dir, 'sj_recheck_');
    }

    /** A row as stored: its posted date read on $url ($record: a provider's own record of it) at self::READ. */
    private function row(string $id, string $posted, string $url, ?string $record, string $state = 'pending', ?string $reason = null, array $notes = [], ?string $code = null): void
    {
        $src = ['value' => $posted, 'url' => $url, 'host' => (string) parse_url($url, PHP_URL_HOST), 'at' => self::READ] + ($record !== null ? ['record' => $record] : []);
        $fields = ['job_title' => 'Senior PHP developer ' . $id, 'company' => 'Company ' . $id, 'posted_date' => $posted];
        $fs = ['job_title' => [['value' => $fields['job_title']] + $src], 'company' => [['value' => $fields['company']] + $src], 'posted_date' => [$src]];
        $this->repo->saveWithNextRev(new DatasetRow($id, $this->ds, 1, $fields, ['url' => $url, 'host' => $src['host']], [], 80, $state, $reason, 'k:' . $id, $fs, [], null, 0, $notes, $code));
    }

    /** A row the rule before 2026-12-08 cut "waiting for its own page": its posted date not confirmed. */
    private function waited(string $id, string $posted, string $url, ?string $record): void
    {
        $this->row($id, $posted, $url, $record, 'cut', DatasetRow::LEGACY_RANGE_WAIT, ['relevance' => ['class' => 'unconfirmed', 'cut' => true, 'code' => 'outside_range',
            'field' => 'posted_date', 'value' => $posted, 'url' => $url, 'reason' => DatasetRow::LEGACY_RANGE_WAIT]]);
    }

    /** id => [state, reason, level, what is not confirmed] as $rows say. @param list<DatasetRow> $rows @return array<string, array{0: string, 1: ?string, 2: ?string, 3: list<string>}> */
    private static function said(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) { $out[$r->id] = [$r->reviewState, $r->reviewReason, RowConfirmation::level($r), array_column(RowConfirmation::unconfirmed($r), 'text')]; }
        ksort($out);
        return $out;
    }

    private function seed(): void
    {
        $this->waited('w04', '4 days ago', self::JOBS . 'w04', 'jobs');           // production's row: inside since release 158
        $this->waited('w45', '45 days ago', self::JOBS . 'w45', 'jobs');          // outside, on Google Jobs' own record
        $this->waited('p45', '45 days ago', 'https://jobs.example/p45', null);    // outside, on a board's listing: not confirmed
        $this->waited('m01', 'a month ago', self::JOBS . 'm01', 'jobs');          // 15 to 45 days before: still unknown
        // Marked before, its posted date a whole day inside now (a fill read it on Google Jobs' record).
        $this->row('d01', '2026-12-01', self::JOBS . 'd01', 'jobs', notes: [RowConfirmation::NOTE => ['posted_date' => ['code' => 'outside_range', 'value' => '', 'url' => '']]]);
        $this->row('g01', '2026-11-20', self::JOBS . 'g01', 'jobs');               // a whole date inside, on Google Jobs' record: never marked
        // Cut here before cuts said why: it says why. Cut here, its value since read inside (a fill corrected it): it comes back.
        $this->row('o45', '2026-10-01', self::JOBS . 'o45', 'jobs', 'cut', 'outside the requested range', ['relevance' => ['class' => 'out', 'cut' => true,
            'code' => 'outside_range', 'reason' => 'outside the requested range', 'field' => 'posted_date', 'value' => '2026-10-01']]);
        $this->row('b01', '2026-12-01', self::JOBS . 'b01', 'jobs', 'cut', 'Posted before 2026-11-07 (2026-10-02)', ['relevance' => ['class' => 'out', 'cut' => true,
            'code' => 'outside_range', 'reason' => 'Posted before 2026-11-07 (2026-10-02)', 'field' => 'posted_date', 'value' => '2026-10-02']]);
        // Cut by the person: theirs, whatever its date.
        $this->row('mine', '4 days ago', self::JOBS . 'mine', 'jobs', 'cut', 'Not a PHP role', [], 'wrong_entity');
    }

    public function test_a_row_cut_waiting_for_its_own_page_with_a_date_now_inside_reads_confirmed_everywhere(): void
    {
        $this->seed();
        $all = self::said($this->svc->rows($this->ds, ['includeCut' => true]));
        $this->assertSame(['pending', null, RowConfirmation::CONFIRMED, []], $all['w04'], 'read on 2026-12-06, "4 days ago" is inside the 30 days before 2026-12-07');
        $this->assertSame(['cut', 'Posted more than 30 days ago (45 days ago)', null, []], $all['w45'], 'outside on Google Jobs\' own record: cut as the pass end cuts it');
        $this->assertSame(['pending', null, RowConfirmation::PARTLY, ['Posted more than 30 days ago (45 days ago) on jobs.example, not confirmed']], $all['p45'],
            'outside on a listing no saved page shows: kept, its mark says what it looks like');
        $this->assertSame(['pending', null, RowConfirmation::PARTLY, ['Posted date not confirmed: read as "a month ago" on Google Jobs']], $all['m01'], 'still unknown');
        $this->assertSame(['pending', null, RowConfirmation::CONFIRMED, []], $all['d01'], 'a whole date inside on Google Jobs\' record confirms it');
        $this->assertSame(['pending', null, RowConfirmation::CONFIRMED, []], $all['g01']);
        $this->assertSame(['cut', 'Not a PHP role', null, []], $all['mine'], 'the person\'s cut stays');
        $this->assertSame(['cut', 'Posted more than 30 days ago (67 days ago)', null, []], $all['o45'], 'an old range cut says why');
        $this->assertSame(['pending', null, RowConfirmation::CONFIRMED, []], $all['b01'], 'a range cut whose value is inside now comes back');

        // Every reader says the same: the table, a row alone, the counts, the export.
        $table = $this->svc->rows($this->ds);
        $this->assertSame(['b01', 'd01', 'g01', 'm01', 'p45', 'w04'], self::ids($table));
        $this->assertSame(['b01', 'd01', 'g01', 'w04'], self::ids(array_filter($table, RowConfirmation::confirmed(...))));
        $this->assertSame(['mine', 'o45', 'w45'], self::ids($this->svc->rows($this->ds, ['reviewState' => 'cut'])), 'the cut rows asked for: as judged now');
        $this->assertSame([RowConfirmation::CONFIRMED, []], [RowConfirmation::level($w = $this->svc->row($this->ds, 'w04')), RowConfirmation::unconfirmed($w)]);
        $this->assertSame('cut', $this->svc->row($this->ds, 'w45')->reviewState);
        $this->assertSame([6, 4], [$this->svc->visibleRowCount($this->ds), $this->svc->confirmedRowCount($this->ds)]);
        $this->assertSame(['b01', 'd01', 'g01', 'w04'], self::ids($this->svc->exportRows($this->ds)), 'the default export: the confirmed rows');
        $this->assertSame(['b01', 'd01', 'g01', 'm01', 'p45', 'w04'], self::ids($this->svc->exportRows($this->ds, false, true)));
        $this->assertSame(['Senior PHP developer w04', 'Company w04', '4 days ago', 'yes'], array_slice(self::line($this->svc->exportTable($this->ds, false, true), 'w04'), 0, 4),
            'All rows: the Confirmed column says yes');

        // The stored rows are as they were: a read saves nothing.
        $stored = self::said($this->svc->rows($this->ds, ['includeCut' => true, 'stored' => true]));
        $this->assertSame(RowConfirmation::PARTLY, $stored['w04'][2]);
        $this->assertSame(RowConfirmation::PARTLY, $stored['w45'][2]);
    }

    public function test_the_next_pass_end_stores_what_the_reads_said(): void
    {
        $this->seed();
        $read = self::said($this->svc->rows($this->ds, ['includeCut' => true]));
        Clock::runFrom((int) strtotime('2026-12-07T16:30:00Z'));   // a pass end on the same run date
        $this->svc->applyRelevance($this->ds);
        $this->assertSame($read, self::said($this->svc->rows($this->ds, ['includeCut' => true, 'stored' => true])), 'one verdict: read before, stored after');
        $this->assertSame($read, self::said($this->svc->rows($this->ds, ['includeCut' => true])));
    }

    public function test_the_counts_follow_a_change_of_the_request_s_range(): void
    {
        $this->seed();
        $this->assertSame([6, 4], [$this->svc->visibleRowCount($this->ds), $this->svc->confirmedRowCount($this->ds)]);
        // The constraint off: no range, nothing is left to confirm (as the pass end clears its marks), and no read cuts.
        $ds = $this->svc->getDataset($this->ds);
        $this->svc->updateDataset($this->ds, ['sources' => ['constraints' => []] + $ds->sources, 'objective' => 'Senior PHP developer jobs, remote']);
        $this->assertSame([8, 8], [$this->svc->visibleRowCount($this->ds), $this->svc->confirmedRowCount($this->ds)], 'counted again, not the stored count');
    }

    /** @param iterable<DatasetRow> $rows @return list<string> */
    private static function ids(iterable $rows): array
    {
        $ids = [];
        foreach ($rows as $r) { $ids[] = $r->id; }
        sort($ids);
        return $ids;
    }

    /** The export table's line of row $id. @param array{rows: list<list<string>>} $table @return list<string> */
    private static function line(array $table, string $id): array
    {
        foreach ($table['rows'] as $line) {
            if (($line[0] ?? null) === 'Senior PHP developer ' . $id) { return array_values($line); }
        }
        return [];
    }
}
