<?php
namespace App\Test\Support;

use App\Lib\Harvester\Domain\{CostEntry, Dataset, DatasetRow, PlanStatus, PlanVersion, Run, RunEvent, RunStage, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCostRepository, FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{AdjustedRules, RunService};

/**
 * A search shaped like a real dataset reported on 2026-12-08, for the tests and screenshots of
 * the rules the self-check adjusted between runs (AdjustedRules): two searches (two requests) of one dataset, runs 1 and 2
 * of the first, runs 3 and 4 of the second, each next run started by itself seconds after the one before (21 s, 34 s). The
 * self-check adjusted the rules after run 1 (the first search) and after run 3 (the second), as SelfCheck stored them.
 *
 * $stage:
 * - 'run3': the second search's first run going on; the slot still holds the first search's record (the case where the
 *   first search's note showed during the second search's runs);
 * - 'between': run 3 ended and the second search's record made; run 4 waits for the OK to go past the credit limit;
 * - 'run4': run 4 going on, with the rules adjusted after run 3;
 * - 'done': run 4 finished, the search done.
 */
final class AdjustedRulesStates
{
    public const FIRST = 'c6383b4e18137ca6';
    public const SECOND = '10b201746256d6d1';

    public const SCHEMA = [['name' => 'job_title', 'type' => 'string', 'required' => true], ['name' => 'company', 'type' => 'string'],
        ['name' => 'location_eligibility', 'type' => 'string'], ['name' => 'salary', 'type' => 'string'], ['name' => 'apply_url', 'type' => 'url']];

    /** The first search's record (after run 1): two more web searches. */
    public static function firstRecord(): array
    {
        return ['search_id' => self::FIRST, 'pass' => 1, 'at' => self::at(-86400 - 1800), 'used_llm' => true, 'findings' => [],
            'adjustments' => [['kind' => 'add_queries', 'queries' => ['remote backend jobs africa', 'remote frontend jobs nigeria'], 'why' => 'location_eligibility filled on few rows']],
            'note' => 'Adjusted after pass 1: added 2 searches (remote backend jobs africa, remote frontend jobs nigeria).', 'undone' => false];
    }

    /** The second search's record (after run 3), as production stored it, with a site read last too. */
    public static function secondRecord(): array
    {
        return ['search_id' => self::SECOND, 'pass' => 1, 'at' => self::at(-180), 'used_llm' => true, 'findings' => [],
            'adjustments' => [
                ['kind' => 'detail_fields', 'host' => 'remote4africa.com', 'fields' => ['location_eligibility'], 'why' => '9 of its rows lack location_eligibility and link their own page'],
                ['kind' => 'detail_fields', 'host' => 'codingjobboard.com', 'fields' => ['location_eligibility'], 'why' => '6 of its rows lack location_eligibility and link their own page'],
                ['kind' => 'lower_host', 'host' => 'jobs.example', 'why' => 'read 4 pages, added nothing'],
            ],
            'note' => "Adjusted after pass 1: location_eligibility is read from remote4africa.com's own pages; location_eligibility is read from codingjobboard.com's own pages; jobs.example is read last (read 4 pages, added nothing).",
            'undone' => false];
    }

    public static function seed(RunService $svc, string $storage, string $stage, ?WorkspaceContext $in = null): string
    {
        $ds = $svc->createCustomDataset($in ?? WorkspaceContext::default(), 'Remote software jobs open to people in Africa', self::SCHEMA);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['remote software jobs africa', 'site:remote4africa.com developer', 'site:codingjobboard.com remote'],
            'entity_type' => 'job posting'], PlanStatus::Draft, [], ['verdict' => 'pass'], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($storage . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);

        // The first search: runs 1 and 2, a day ago; run 2 started 21 s after run 1 ended.
        $r1 = self::run($storage, $ds->id, self::FIRST, 1, -86400 - 3000, -86400 - 1800);
        $r2 = self::run($storage, $ds->id, self::FIRST, 2, -86400 - 1779, -86400 - 600);
        self::rows($storage, $ds->id, 1, 5, 'remote4africa.com');
        self::rows($storage, $ds->id, 2, 4, 'codingjobboard.com');
        self::spent($storage, $ds->id, $r1, 210.0, 0.06);
        self::spent($storage, $ds->id, $r2, 180.0, 0.05);

        // The second search: run 3 (going on for two minutes at 'run3'), run 4 started 34 s after it ended.
        $running = $stage === 'run3';
        $r3 = $running ? self::run($storage, $ds->id, self::SECOND, 3, -120, null) : self::run($storage, $ds->id, self::SECOND, 3, -1500, -184);
        self::rows($storage, $ds->id, 3, 6, 'remote4africa.com');
        self::spent($storage, $ds->id, $r3, 240.0, 0.07);
        $stats = ['self_check' => self::firstRecord()];
        if ($stage !== 'run3') { $stats = AdjustedRules::keep($stats, self::secondRecord()); }
        if ($stage === 'run4' || $stage === 'done') {
            $r4 = self::run($storage, $ds->id, self::SECOND, 4, -150, $stage === 'done' ? -20 : null);
            self::rows($storage, $ds->id, 4, 3, 'codingjobboard.com');
            self::spent($storage, $ds->id, $r4, $stage === 'done' ? 160.0 : 0.0, $stage === 'done' ? 0.05 : 0.0);
            if ($stage === 'run4') {
                $events = new FileRunEventRepository($storage . '/events');
                foreach (['Reading remote4africa.com listing pages: 3 new', "Reading each listing's own page on codingjobboard.com: 2 filled", 'Reading codingjobboard.com: 1 new'] as $k => $line) {
                    $events->append(new RunEvent(bin2hex(random_bytes(8)), $r4->id, $events->nextSeq($r4->id), self::at(-30 + $k * 10), RunStage::Discover, 'progress', $line,
                        40.0 * ($k + 1), ['credits_total' => 40.0 * ($k + 1), 'llm_usd' => 0.01 * ($k + 1)]));
                }
            }
        }
        // The second search's passes folded so far: none while run 3 runs, run 3 while run 4 waits or runs, both once done.
        $passes = match ($stage) { 'run3' => 0, 'done' => 2, default => 1 };
        $state = match ($stage) {
            'between' => ['status' => 'waiting', 'pending' => ['step' => 'Pass 2', 'est_credits' => 260, 'est_ai_usd' => 0.08, 'est_seconds' => 1200, 'crosses' => 'credits',
                'to_finish' => ['credits' => 520, 'llm_usd' => 0.16, 'seconds' => 2400, 'passes' => 2, 'within_limits' => true]]],
            'done' => ['status' => 'done', 'stopReason' => 'max_passes'],
            default => ['status' => 'running'],
        };
        $limits = ['max_rows' => 200, 'ask_credits' => 400];
        $search = SearchState::fromArray(array_replace(SearchState::fresh($limits)->with($state + ['passes' => $passes, 'credits' => 240.0 + ($passes > 1 ? 160.0 : 0.0)])->toArray(), ['id' => self::SECOND]));
        $svc->updateDataset($ds->id, ['search' => $search->toArray()]);
        $svc->patchDataset($ds->id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, $stats),
            // OK pressed on the first search's note before (the real dataset's output.dismissed).
            'output' => array_replace($d->output, ['dismissed' => ['adjusted:' . self::FIRST . ':1']])]);
        return $ds->id;
    }

    private static function at(int $offset): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now() + $offset);
    }

    private static function run(string $storage, string $id, string $search, int $cycle, int $started, ?int $finished): Run
    {
        $run = new Run(bin2hex(random_bytes(8)), $id, 'plan', $cycle, $finished === null ? RunStatus::Running : RunStatus::Complete, self::at($started),
            $finished !== null ? self::at($finished) : null, ['search_id' => $search], $finished !== null ? 'complete' : null);
        (new FileRunRepository($storage . '/runs'))->save($run);
        return $run;
    }

    private static function spent(string $storage, string $id, Run $run, float $credits, float $aiUsd): void
    {
        $cost = new FileCostRepository($storage . '/cost');
        if ($credits > 0) { $cost->record(new CostEntry(bin2hex(random_bytes(8)), $id, $run->id, 'ujeebu', 'discover:page', $credits, gmdate('Y-m-d\TH:i:s\Z'))); }
        if ($aiUsd > 0) { $cost->record(new CostEntry(bin2hex(random_bytes(8)), $id, $run->id, 'LLM', 'llm:tokens', $aiUsd * 1000.0, gmdate('Y-m-d\TH:i:s\Z'))); }
    }

    private const JOBS = [['Backend engineer', 'Kora Labs', 'Anywhere in Africa', '$45k to $60k'], ['Frontend developer', 'Tamu Health', 'Kenya, Nigeria, Ghana', ''],
        ['Data engineer', 'Savanna Pay', 'Africa (UTC to UTC+3)', '$50k to $70k'], ['Mobile developer', 'Baobab Learning', '', '$40k to $55k'],
        ['DevOps engineer', 'Lagoon Logistics', 'Remote, EMEA', ''], ['Full stack developer', 'Atlas Grid', 'Morocco, Egypt, Tunisia', '$55k to $75k']];

    private static function rows(string $storage, string $id, int $cycle, int $n, string $host): void
    {
        $repo = new FileRowRepository($storage . '/rows');
        for ($k = 0; $k < $n; $k++) {
            [$title, $company, $where, $salary] = self::JOBS[($k + $cycle) % count(self::JOBS)];
            $rid = RunService::newRowId();
            $url = 'https://' . $host . '/jobs/' . strtolower(str_replace(' ', '-', $title)) . '-' . substr($rid, -5);
            $repo->save(new DatasetRow($rid, $id, $cycle, ['job_title' => $title, 'company' => $company, 'location_eligibility' => $where, 'salary' => $salary, 'apply_url' => $url],
                ['host' => $host, 'url' => $url], [], 80, 'pending', null, $rid));
        }
    }
}
