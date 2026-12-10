<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, SearchState, WorkspaceContext};
use App\Lib\Harvester\Domain\Run;
use App\Lib\Harvester\Service\Spend\{SearchSpend, SpendCopy};

/**
 * Turns datasets into the flat rows the Home, Searches and palette screens show.
 * Datasets created before searches existed ($ds->search === []) get their state from the
 * latest run: running/queued is Running, anything else is Done.
 *
 * A list that shows what each search spent is given $spend (SpendRoot::datasets): a row's `spend` is then its page's
 * header in the page's own words (SpendSummary, the one spend truth), "so far" while a run goes on; '' without it. It is
 * read only for the rows a list keeps (all()'s $limit: Home's six), after they are sorted on their cheap keys.
 */
final class SearchListing
{
    public function __construct(private readonly RunService $svc, private readonly ?SearchSpend $spend = null, private readonly ?\DateTimeImmutable $now = null) {}

    /**
     * Running (or planning) first, then most recent activity first. Optionally filtered by a
     * case-insensitive substring of the name or objective, and cut to the first $limit (Home's six):
     * what each spent is read only for the rows kept.
     *
     * @return list<array<string,mixed>>
     */
    public function all(WorkspaceContext $w, string $query = '', ?int $limit = null): array
    {
        $out = [];
        $read = [];   // id => [the dataset as read, its runs]: what a kept row's spend is read from
        // Every search's runs in one read of the runs (not two per search listed: Home was slow signed in, Simo 2026-12-10).
        try { $byDataset = $this->svc->runsByDataset(); } catch (\Throwable) { $byDataset = null; }
        foreach ($this->svc->datasets($w) as $ds) {
            try {
                [$row, $read[$ds->id]] = $this->row($ds, $byDataset === null ? null : ($byDataset[$ds->id] ?? []));
            } catch (\Throwable $e) {
                // One unreadable search must not take Home/Searches/the palette down.
                error_log('SJ search listing skipped ' . $ds->id . ': ' . $e::class . ': ' . $e->getMessage());
                continue;
            }
            if ($query !== '' && mb_stripos($row['name'] . ' ' . $row['objective'], $query) === false) {
                continue;
            }
            $out[] = $row;
        }
        usort($out, static function (array $a, array $b): int {
            return [$b['active'], $b['activityAt']] <=> [$a['active'], $a['activityAt']];
        });
        if ($limit !== null) { $out = array_slice($out, 0, max(0, $limit)); }
        foreach ($out as $i => $row) { [$out[$i]['spend'], $out[$i]['spendParts']] = $this->spendOf(...$read[$row['id']]); }
        return $out;
    }

    /**
     * How many of the workspace's searches are planning or running now (the top bar's "2 running",
     * the Searches list's Running filter), from their stored state alone: cheap enough for every
     * page and the bell's poll. A search waiting for a slot counts: it runs once one is free.
     */
    public function runningCount(WorkspaceContext $w): int
    {
        $n = 0;
        foreach ($this->svc->datasets($w) as $ds) {
            if (in_array((string) ($ds->search['status'] ?? ''), self::RUNNING, true)) { $n++; }
        }
        return $n;
    }

    /** The search states the Running filter and the top bar's count take in. */
    public const RUNNING = ['planning', 'running'];

    /** One search's row, or null when it does not exist in this workspace. @return ?array<string,mixed> */
    public function one(WorkspaceContext $w, string $id): ?array
    {
        try {
            $ds = $this->svc->getDataset($id);
        } catch (\RuntimeException) {
            return null;
        }
        return $ds->workspaceId === $w->id ? $this->summarize($ds) : null;
    }

    /** One search's row, what it spent included. @return array<string,mixed> */
    public function summarize(Dataset $ds): array
    {
        [$row, [$ds, $runs]] = $this->row($ds);
        [$row['spend'], $row['spendParts']] = $this->spendOf($ds, $runs);
        return $row;
    }

    /**
     * One search's row but what it spent ('' until a list fills it), and the dataset and runs that is read from.
     * @param ?list<Run> $runs its runs when the list read them all at once (newest first); read here when null
     * @return array{0: array<string,mixed>, 1: array{0: Dataset, 1: list<Run>}}
     */
    private function row(Dataset $ds, ?array $runs = null): array
    {
        $runs ??= $this->svc->runs($ds->id);
        // Unstick searches whose worker died, so a list never shows Running/Planning forever; read again only what that changed.
        try {
            $planning = ($ds->search['status'] ?? null) === 'planning';
            if ($this->svc->reapStaleRuns($ds->id, runs: $runs) > 0) {
                $ds = $this->svc->getDataset($ds->id);
                $runs = $this->svc->runs($ds->id);
            } elseif ($planning) {
                $ds = $this->svc->getDataset($ds->id);
            }
        } catch (\RuntimeException) {
            // deleted meanwhile, or the run deps are unavailable: show what we had
        }
        $latest = null;
        if ($runs !== []) {
            usort($runs, static fn($a, $b) => strcmp($b->startedAt ?? '', $a->startedAt ?? ''));
            $latest = $runs[0];
        }

        $s = null;
        if ($ds->search !== []) {
            try {
                $s = SearchState::fromArray($ds->search);
            } catch (\Throwable $e) {
                // Malformed stored state (e.g. written by an old client): list it as stopped.
                error_log('SJ malformed search state on ' . $ds->id . ': ' . $e::class . ': ' . $e->getMessage());
                $s = SearchState::fresh([])->with(['status' => 'stopped']);
            }
        }
        if ($s !== null) {
            $status  = $s->status;
            // The dataset's visible rows now (cut ones hidden), as the workbook counts them — not
            // the search's per-run tally, which resets on Find more and keeps rows cut later.
            $rows    = $this->svc->visibleRowCount($ds->id);   // stored, keyed on the rows' change stamp: no row read
            $at      = $latest !== null ? ($latest->finishedAt ?? $latest->startedAt) : null;
            $at      = $at ?: $s->startedAt;
            $passes  = $s->passes;
        } else {
            $live    = $latest !== null && in_array($latest->status->value, ['running', 'queued'], true);
            $status  = $live ? 'running' : 'done';
            $rows    = (int) ($ds->stats['rows'] ?? 0);
            $at      = $latest !== null ? ($latest->finishedAt ?? $latest->startedAt) : null;
            $passes  = 0;
        }

        return [[
            'id'        => $ds->id,
            'name'      => $ds->name,
            'objective' => $ds->objective,
            // The name as lists show it: shortened on a word boundary, the full text for a title.
            'label'     => SearchCopy::searchName($ds->name, $ds->objective)['short'],
            'fullName'  => SearchCopy::searchName($ds->name, $ds->objective)['full'],
            'status'    => $status,
            'pill'      => SearchCopy::pill($status),
            'pillClass' => SearchCopy::pillClass($status, $s?->error !== null),
            'active'    => in_array($status, ['planning', 'running'], true) ? 1 : 0,
            'rows'      => $rows,
            // What it spent, as its page's header says it: filled for the rows a list keeps ('' when it shows no spend).
            'spend'     => '',
            // The same in a list column's words (SpendCopy::listed): the figure, then the money; ['', ''] with no spend.
            'spendParts' => ['', ''],
            'passes'    => $passes,
            // While planning: the step it is on ({label, n, of}); null otherwise.
            'step'      => $status === 'planning' ? SearchCopy::planStep($s?->planner['stage'] ?? null) : null,
            'activityAt' => (string) ($at ?? ''),
            'schedule'  => $this->scheduleLabel($ds->schedule),
            'canPause'  => $status === 'running',
            'canStop'   => in_array($status, ['planning', 'running', 'paused', 'waiting'], true),
        ], [$ds, $runs]];
    }

    /**
     * What $ds spent, as its page's header says it, and in a list column's words (SpendCopy::listed); '' and ['', ''] when
     * this list shows no spend, or when its spend can't be read (the search is still listed, as before the list said its spend).
     * @param list<Run> $runs newest first
     * @return array{0: string, 1: array{0: string, 1: string}}
     */
    private function spendOf(Dataset $ds, array $runs): array
    {
        if ($this->spend === null) { return ['', ['', '']]; }
        try {
            $summary = $this->spend->of($ds, $runs);
            return [SpendCopy::header($summary), SpendCopy::listed($summary)];
        } catch (\Throwable $e) {
            error_log('SJ search listing: the spend of ' . $ds->id . ' cannot be read: ' . $e::class . ': ' . $e->getMessage());
            return ['', ['', '']];
        }
    }

    /** "Weekly · next Mon", or '' when the dataset is not scheduled. */
    private function scheduleLabel(array $schedule): string
    {
        $now  = $this->now ?? Clock::dateTime();
        $next = (new ScheduleEvaluator())->nextRun($schedule, $now);
        if ($next === null) {
            return '';
        }
        $freq = strtolower((string) ($schedule['frequency'] ?? 'weekly'));
        return match ($freq) {
            'daily'   => 'Daily · next ' . $next->format('H:i'),
            'monthly' => 'Monthly · next ' . $next->format('M j'),
            default   => 'Weekly · next ' . $next->format('D'),
        };
    }
}
