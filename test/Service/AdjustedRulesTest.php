<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetStatus, Run, RunStatus};
use App\Lib\Harvester\Service\AdjustedRules;
use PHPUnit\Framework\TestCase;

/**
 * The rules the self-check adjusted after a search's first run (AdjustedRules): said in plain words from the structured
 * adjustments (column labels, never a key; one line for the same change on several sites), an older note-only record read
 * from its note, and placed on the runs as the screen numbers them. The shape of a real dataset reported on 2026-12-08:
 * two searches, runs 1 and 2 of the first, runs 3 and 4 of the second, each next run started by
 * itself seconds after the one before; the second search's self-check after run 3.
 */
final class AdjustedRulesTest extends TestCase
{
    private const FIRST = 'c6383b4e18137ca6';
    private const SECOND = '10b201746256d6d1';

    private const SCHEMA = [['name' => 'title', 'type' => 'string'], ['name' => 'location_eligibility', 'type' => 'string'],
        ['name' => 'salary_range', 'type' => 'string'], ['name' => 'company', 'type' => 'string']];

    /** The second search's record as SelfCheck stored it (production, 2026-12-07). */
    private const RECORD = ['search_id' => self::SECOND, 'pass' => 1, 'at' => '2026-12-07T10:20:00Z', 'used_llm' => true, 'findings' => [],
        'adjustments' => [
            ['kind' => 'detail_fields', 'host' => 'remote4africa.com', 'fields' => ['location_eligibility'], 'why' => '9 of its rows lack location_eligibility and link their own page'],
            ['kind' => 'detail_fields', 'host' => 'codingjobboard.com', 'fields' => ['location_eligibility'], 'why' => '5 of its rows lack location_eligibility and link their own page'],
        ],
        'note' => "Adjusted after pass 1: location_eligibility is read from remote4africa.com's own pages; location_eligibility is read from codingjobboard.com's own pages.",
        'undone' => false];

    // ── What changed, in plain words ─────────────────────────────────────────────────────────

    public function test_the_same_column_read_on_two_sites_is_one_line_in_its_label(): void
    {
        $this->assertSame(["Location eligibility: read from each listing's own page on remote4africa.com and codingjobboard.com"],
            AdjustedRules::changes(self::RECORD, self::SCHEMA));
    }

    public function test_columns_read_on_the_same_sites_are_said_together_and_a_site_of_its_own_apart(): void
    {
        $rec = ['adjustments' => [
            ['kind' => 'detail_fields', 'host' => 'a.example', 'fields' => ['location_eligibility', 'salary_range']],
            ['kind' => 'detail_fields', 'host' => 'b.example', 'fields' => ['location_eligibility', 'salary_range']],
            ['kind' => 'detail_fields', 'host' => 'c.example', 'fields' => ['company']],
        ]];
        $this->assertSame([
            "Location eligibility and salary range: read from each listing's own page on a.example and b.example",
            "Company: read from each listing's own page on c.example",
        ], AdjustedRules::changes($rec, self::SCHEMA));
        // Three sites, three columns: "a, b and c".
        $three = ['adjustments' => [['kind' => 'detail_fields', 'host' => 'a.example', 'fields' => ['title', 'company', 'salary_range']],
            ['kind' => 'detail_fields', 'host' => 'b.example', 'fields' => ['title', 'company', 'salary_range']],
            ['kind' => 'detail_fields', 'host' => 'c.example', 'fields' => ['title', 'company', 'salary_range']]]];
        $this->assertSame(["Title, company and salary range: read from each listing's own page on a.example, b.example and c.example"],
            AdjustedRules::changes($three, self::SCHEMA));
    }

    public function test_a_site_read_last_says_why_in_plain_words(): void
    {
        $rec = ['adjustments' => [
            ['kind' => 'lower_host', 'host' => 'dabadoc.com', 'why' => '7 of 9 rows outside Casablanca'],
            ['kind' => 'lower_host', 'host' => 'jobs.example', 'why' => 'read 4 pages, added nothing'],
            ['kind' => 'lower_host', 'host' => 'one.example', 'why' => 'read 1 page, added nothing'],
            ['kind' => 'lower_host', 'host' => 'keys.example', 'why' => 'most rows lack location_eligibility'],
            ['kind' => 'lower_host', 'host' => 'bare.example', 'why' => ''],
        ]];
        $this->assertSame([
            'dabadoc.com is read last: 7 of 9 rows outside Casablanca',
            'jobs.example is read last: 4 pages read, no new rows',
            'one.example is read last: 1 page read, no new rows',
            'keys.example is read last: most rows lack location eligibility',
            'bare.example is read last',
        ], AdjustedRules::changes($rec, self::SCHEMA));
    }

    public function test_more_web_searches_are_counted_and_listed(): void
    {
        $this->assertSame(['3 more web searches: remote jobs africa, remote developer jobs nigeria, remote jobs kenya'], AdjustedRules::changes(['adjustments' => [
            ['kind' => 'add_queries', 'queries' => ['remote jobs africa', 'remote developer jobs nigeria', 'remote jobs kenya'], 'why' => 'location_eligibility filled on few rows'],
        ]]));
        $this->assertSame(['1 more web search: dentists maarif'], AdjustedRules::changes(['adjustments' => [['kind' => 'add_queries', 'queries' => ['dentists maarif']]]]));
    }

    public function test_every_kind_in_the_order_it_came_and_never_a_key_or_an_underscore(): void
    {
        $rec = ['adjustments' => [
            ['kind' => 'lower_host', 'host' => 'dabadoc.com', 'why' => '7 of 9 rows outside Casablanca'],
            ['kind' => 'detail_fields', 'host' => 'remote4africa.com', 'fields' => ['location_eligibility']],
            ['kind' => 'add_queries', 'queries' => ['remote jobs africa', 'remote jobs kenya']],
        ]];
        $lines = AdjustedRules::changes($rec, self::SCHEMA);
        $this->assertSame([
            'dabadoc.com is read last: 7 of 9 rows outside Casablanca',
            "Location eligibility: read from each listing's own page on remote4africa.com",
            '2 more web searches: remote jobs africa, remote jobs kenya',
        ], $lines);
        foreach ($lines as $l) {
            $this->assertStringNotContainsString('_', $l);
            $this->assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', $l, 'no em or en dash');
        }
    }

    public function test_a_column_the_schema_no_longer_has_is_said_as_its_humanised_key(): void
    {
        $this->assertSame(["Years of experience: read from each listing's own page on a.example"],
            AdjustedRules::changes(['adjustments' => [['kind' => 'detail_fields', 'host' => 'a.example', 'fields' => ['years_of_experience']]]], self::SCHEMA));
        // An acronym keeps its capitals inside the sentence.
        $this->assertSame(["Years of experience and CEO name: read from each listing's own page on a.example"],
            AdjustedRules::changes(['adjustments' => [['kind' => 'detail_fields', 'host' => 'a.example', 'fields' => ['years_of_experience', 'CEO_name']]]], self::SCHEMA));
    }

    public function test_an_older_record_with_only_its_note_is_read_from_the_note_its_keys_as_labels(): void
    {
        $rec = ['search_id' => self::SECOND, 'adjustments' => [], 'note' => self::RECORD['note']];
        $this->assertSame(["Location eligibility: read from each listing's own page on remote4africa.com and codingjobboard.com"],
            AdjustedRules::changes($rec, self::SCHEMA), 'merged as the structured record is');
        $all = ['adjustments' => [], 'note' => 'Adjusted after pass 1: added 2 searches (clinic websites casablanca, dentiste maarif); '
            . 'dabadoc.com is read last (few new rows); location_eligibility, salary_range are read from a.example\'s own pages; '
            . 'something new about salary_range after the first pass.'];
        $this->assertSame([
            '2 more web searches: clinic websites casablanca, dentiste maarif',
            'dabadoc.com is read last: few new rows',
            "Location eligibility and salary range: read from each listing's own page on a.example",
            'Something new about salary range after the first run',
        ], AdjustedRules::changes($all, self::SCHEMA));
        $this->assertSame([], AdjustedRules::changes(['adjustments' => [], 'note' => '']));
    }

    // ── Placed on the runs, the current search only ──────────────────────────────────────────

    public function test_run_four_running_looks_for_more_rows_with_the_rules_adjusted_after_run_three(): void
    {
        $runs = $this->runs(true);
        $ds = $this->dataset(['self_check' => self::RECORD], 'running');
        $this->assertSame(['after' => 3, 'next' => 'r4'], ['after' => AdjustedRules::place(self::SECOND, $runs)['after'], 'next' => AdjustedRules::place(self::SECOND, $runs)['next']?->id]);
        $live = AdjustedRules::live($ds, $runs);
        $this->assertSame(['runId' => 'r4', 'run' => 4, 'after' => 3,
            'changes' => ["Location eligibility: read from each listing's own page on remote4africa.com and codingjobboard.com"]], $live);
        $this->assertSame('Run 4 looks for more rows with rules adjusted after run 3.', AdjustedRules::liveLine($live['run'], $live['after']));
        $this->assertNull(AdjustedRules::pending($ds, $runs), 'run 4 started: the plan card no longer offers them');
        $this->assertSame(['r4'], array_keys(AdjustedRules::byRun($ds, $runs)));
        $this->assertSame('Rules adjusted after run 3', AdjustedRules::heading(AdjustedRules::byRun($ds, $runs)['r4']['after']));
    }

    public function test_once_run_four_ended_only_details_runs_says_it(): void
    {
        $runs = $this->runs(false);
        $ds = $this->dataset(['self_check' => self::RECORD], 'done');
        $this->assertNull(AdjustedRules::live($ds, $runs), 'nothing in the command center once the run ended');
        $this->assertNull(AdjustedRules::pending($ds, $runs));
        $this->assertSame(['r4' => ['after' => 3, 'changes' => ["Location eligibility: read from each listing's own page on remote4africa.com and codingjobboard.com"]]],
            AdjustedRules::byRun($ds, $runs));
    }

    public function test_between_run_three_and_run_four_the_plan_card_says_them_for_the_next_runs(): void
    {
        $runs = array_values(array_filter($this->runs(false), static fn(Run $r): bool => $r->id !== 'r4'));
        $ds = $this->dataset(['self_check' => self::RECORD], 'running');
        $this->assertNull(AdjustedRules::live($ds, $runs), 'no run uses them yet');
        $this->assertSame(['after' => 3, 'changes' => ["Location eligibility: read from each listing's own page on remote4africa.com and codingjobboard.com"], 'undone' => false],
            AdjustedRules::pending($ds, $runs));
        $this->assertSame([], AdjustedRules::byRun($ds, $runs));
        $undone = $this->dataset(['self_check' => ['undone' => true, 'undone_at' => '2026-12-07T10:20:10Z'] + self::RECORD], 'running');
        $this->assertTrue(AdjustedRules::pending($undone, $runs)['undone']);
    }

    public function test_an_earlier_searchs_record_never_shows_for_the_current_search(): void
    {
        // The second search's first run going on (run 3), the first search's record still in the slot: the report's case.
        $runs = array_values(array_filter($this->runs(false), static fn(Run $r): bool => $r->id !== 'r4'));
        $runs = array_map(static fn(Run $r): Run => $r->id === 'r3' ? $r->with(['status' => 'running', 'finishedAt' => null]) : $r, $runs);
        $first = ['search_id' => self::FIRST, 'pass' => 1, 'adjustments' => [['kind' => 'add_queries', 'queries' => ['remote jobs africa']]],
            'note' => 'Adjusted after pass 1: added 1 search (remote jobs africa).', 'undone' => false];
        $ds = $this->dataset(['self_check' => $first], 'running');
        $this->assertNull(AdjustedRules::live($ds, $runs), 'run 3 is the second search\'s first run: it uses nothing of the first\'s');
        $this->assertNull(AdjustedRules::pending($ds, $runs), 'nor does the plan card say it');
        $this->assertNull(AdjustedRules::ofSearch($ds, $runs), 'nor Setup');
        // Its own run (run 2, after run 1) still says it in Details, Runs: the record places it.
        $this->assertSame(['r2' => ['after' => 1, 'changes' => ['1 more web search: remote jobs africa']]], AdjustedRules::byRun($ds, $runs));
    }

    public function test_the_next_searchs_record_keeps_the_one_before_for_details_runs(): void
    {
        $first = ['search_id' => self::FIRST, 'pass' => 1, 'adjustments' => [['kind' => 'add_queries', 'queries' => ['remote jobs africa']]], 'note' => 'x', 'undone' => false];
        $stats = AdjustedRules::keep(['self_check' => $first, 'other' => 1], self::RECORD);
        $this->assertSame([$first], $stats[AdjustedRules::EARLIER]);
        $this->assertSame(self::RECORD, $stats['self_check']);
        $this->assertSame(1, $stats['other']);
        // Run 2 and run 4 each say their own, for good.
        $ds = $this->dataset($stats, 'done');
        $by = AdjustedRules::byRun($ds, $this->runs(false));
        $this->assertSame(['r2', 'r4'], array_keys($by));
        $this->assertSame([1, ['1 more web search: remote jobs africa']], [$by['r2']['after'], $by['r2']['changes']]);
        $this->assertSame(3, $by['r4']['after']);
        // The same search checked again (a record replaced in place) keeps nothing; a proposal-only record is not kept.
        $this->assertArrayNotHasKey(AdjustedRules::EARLIER, AdjustedRules::keep(['self_check' => self::RECORD], ['undone' => true] + self::RECORD));
        $this->assertArrayNotHasKey(AdjustedRules::EARLIER, AdjustedRules::keep(['self_check' => ['search_id' => self::FIRST, 'adjustments' => [], 'proposed' => ['a'], 'note' => 'Proposed']], self::RECORD));
        // At most KEEP earlier records.
        $s = [];
        for ($i = 0; $i < AdjustedRules::KEEP + 5; $i++) { $s = AdjustedRules::keep($s, ['search_id' => 's' . $i, 'adjustments' => [['kind' => 'add_queries', 'queries' => ['q']]]]); }
        $this->assertCount(AdjustedRules::KEEP, $s[AdjustedRules::EARLIER]);
        $this->assertSame('s' . (AdjustedRules::KEEP + 3), end($s[AdjustedRules::EARLIER])['search_id']);
    }

    public function test_undone_before_its_run_started_that_run_ran_as_planned(): void
    {
        $runs = $this->runs(false);
        $before = $this->dataset(['self_check' => ['undone' => true, 'undone_at' => '2026-12-07T10:20:20Z'] + self::RECORD], 'done');
        $this->assertSame([], AdjustedRules::byRun($before, $runs));
        $during = $this->dataset(['self_check' => ['undone' => true, 'undone_at' => '2026-12-07T10:30:00Z'] + self::RECORD], 'done');
        $this->assertSame(['r4'], array_keys(AdjustedRules::byRun($during, $runs)), 'run 4 started with them');
        $running = $this->dataset(['self_check' => ['undone' => true, 'undone_at' => '2026-12-07T10:30:00Z'] + self::RECORD], 'running');
        $this->assertNull(AdjustedRules::live($running, $this->runs(true)), 'undone: the line no longer says run 4 uses them');
    }

    public function test_a_proposed_record_a_first_look_and_a_fill_pass_are_no_adjustment_nor_its_run(): void
    {
        $proposed = $this->dataset(['self_check' => ['search_id' => self::SECOND, 'adjustments' => [], 'proposed' => ['a1'], 'note' => 'Proposed after pass 1: 1 change for you to accept or skip.']], 'running');
        $this->assertNull(AdjustedRules::live($proposed, $this->runs(true)));
        $this->assertSame([], AdjustedRules::byRun($proposed, $this->runs(true)));
        // A first look (cycle 0) before run 3 is no run of its own: the self-check followed run 3, run 4 uses its rules.
        $look = new Run('look', 'ds', 'p', 0, RunStatus::Complete, '2026-12-07T10:00:00Z', '2026-12-07T10:02:00Z', ['search_id' => self::SECOND, 'sample' => true], null);
        $fill = new Run('fill', 'ds', 'p', 5, RunStatus::Complete, '2026-12-07T11:00:00Z', '2026-12-07T11:01:00Z', ['search_id' => self::SECOND, 'fill' => ['salary_range']], null);
        $runs = [$fill, $look, ...$this->runs(false)];
        $this->assertSame(3, AdjustedRules::place(self::SECOND, $runs)['after']);
        $this->assertSame('r4', AdjustedRules::place(self::SECOND, $runs)['next']?->id);
    }

    /**
     * The dataset's four runs, newest first, as production has them: runs 1 and 2 of the first search (Dec 6, run 2 started
     * 21 s after run 1 ended), runs 3 and 4 of the second (Dec 7, run 4 started 34 s after run 3 ended), run 4 going on or done.
     * @return list<Run>
     */
    private function runs(bool $fourRunning): array
    {
        $run = static fn(string $id, int $n, string $search, string $start, ?string $end): Run => new Run($id, 'ds', 'p', $n,
            $end === null ? RunStatus::Running : RunStatus::Complete, $start, $end, ['search_id' => $search], $end === null ? null : 'complete');
        return [
            $run('r4', 4, self::SECOND, '2026-12-07T10:20:34Z', $fourRunning ? null : '2026-12-07T10:40:00Z'),
            $run('r3', 3, self::SECOND, '2026-12-07T10:00:00Z', '2026-12-07T10:20:00Z'),
            $run('r2', 2, self::FIRST, '2026-12-06T09:20:21Z', '2026-12-06T09:40:00Z'),
            $run('r1', 1, self::FIRST, '2026-12-06T09:00:00Z', '2026-12-06T09:20:00Z'),
        ];
    }

    private function dataset(array $stats, string $status): Dataset
    {
        return new Dataset('ds', 'default', 'Remote jobs open to Africa', '', 'Remote jobs open to Africa', self::SCHEMA, [], [], [], [], [],
            DatasetStatus::Running, $stats, [], [], ['id' => self::SECOND, 'status' => $status]);
    }
}
