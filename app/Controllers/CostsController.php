<?php

namespace App\Controllers;

use App\Lib\Harvester\Service\RunServiceProvider;
use App\Lib\Harvester\Service\Spend\SpendRoot;
use App\Lib\Harvester\Service\Usage\{ProviderSpend, SearchUsage};

/**
 * Costs screen — aggregated workspace cost overview, shaped to the mock:
 * four stat cards, a daily-credits + per-cycle chart row, and a
 * by-dataset (with per-op lines) + by-provider breakdown.
 */
class CostsController extends AppController
{
    /** GET /costs: the page now lives at /usage. Keeps ?dataset= so old links still scope the page. */
    public function legacy(): string
    {
        $qs = $_GET;
        unset($qs['__Uu__']);
        return $this->redirectTo('/usage' . ($qs !== [] ? '?' . http_build_query($qs) : ''));
    }

    public function index(): string
    {
        $this->viewTitle = 'Usage · ScourJet';
        $w   = $this->resolveWorkspace();
        $svc = RunServiceProvider::resolve();
        $datasets = $svc->datasets($w);

        // Optional per-project filter (?dataset=ID) — scopes every aggregate below.
        $nameOf = static fn($d): array => \App\Lib\Harvester\Service\SearchCopy::searchName($d->name, $d->objective);
        $projects = array_map(fn($d) => ['id' => $d->id, 'name' => $nameOf($d)['short'], 'fullName' => $nameOf($d)['full']], $datasets);
        $selected = (string) ($_GET['dataset'] ?? '');
        // Storage: every search of the workspace, whatever the filter (it scopes the credits only).
        $storage = self::storage(\App\Lib\Harvester\Service\Usage\StorageMeter::installed()->read($w->id), $datasets, \App\Lib\Clock::now());
        if ($selected !== '') {
            $datasets = array_values(array_filter($datasets, fn($d) => $d->id === $selected));
        }

        $usedTotal = 0.0;      // the data providers' credits
        $llmUsd = 0.0;         // the AI, US dollars
        $monthlyTotal = 0.0;
        $byProvider = [];
        $perDataset = [];
        $allEntries = [];
        $totalRows = 0;
        $cyclesRun = 0; $cyclesComplete = 0; $cyclesLive = 0; $budgetHalts = 0;
        $isHosted = \App\Lib\Account\CostDisplay::hosted();
        $hostedTotal = 0;
        // The one spend truth's sources for this page, made at its composition root (SpendRoot): the price it is said at,
        // and the ledger that names the action lines whose debits are held until Ujeebu confirms their ids (HeldDebits:
        // the outbox, read once for the page). Hosted, each AI line in credits by Ujeebu's formula at the account's price.
        $pricing = (SpendRoot::pricing())();
        $spend = SpendRoot::ledger($svc);
        $spendOf = SpendRoot::datasets($svc, $spend, $pricing);   // each search's spend as its command center says it
        $aiCredits = static fn(float $usd): ?int => \App\Lib\Account\CostDisplay::aiCreditsAtBalance($usd) ?? \App\Lib\Account\AiCredits::forCurrentAccount($usd);
        $unattributed = 0.0;   // data credits no line names a provider for (earlier runs, a run going on so far)
        $liveCredits = 0.0;    // the credits of the searches that still exist (a deleted search's rows are gone: not in "a row")

        // Each search's figures (SearchUsage), added up: its totals the command center's (SpendSummary), its steps its own.
        // LLM is the AI: the person's own model bill self-hosted (shown in dollars, not metered against the credit cap),
        // credits from the balance hosted; led->monthly is the cap, not a spend.
        // Self-hosted, the install's own search and page providers (every one but Ujeebu, whose credits the cost lines count):
        // their dollars as each run recorded them (ProviderSpend), never turned into credits.
        $routing = $isHosted ? null : \App\Lib\Settings\Routing::forInstall();
        $month = gmdate('Y-m', time());
        $providerSpend = [];   // connection => {usd, requests}, every search
        $providerOf = [];      // search id => [its providers' spend, their dollars this month]
        $allRuns = [];
        $usages = [];
        foreach ($datasets as $ds) {
            $runs = $svc->runs($ds->id);
            $u = SearchUsage::of($ds, $svc->cost('dataset', $ds->id), $runs, count($svc->rows($ds->id)), $spendOf->of($ds, $runs), $spend, $pricing, $aiCredits, time());
            $liveCredits += $isHosted ? $u->hostedCredits : $u->dataCredits;
            $usages[] = $u;
            if ($isHosted) { continue; }
            $mine = ProviderSpend::ofRuns($runs);
            $providerOf[$ds->id] = [$mine, ProviderSpend::total(ProviderSpend::ofRuns($runs, $month))];
            foreach ($mine as $id => $p) {
                $cur = $providerSpend[$id] ?? ['usd' => 0.0, 'requests' => 0];
                $providerSpend[$id] = ['usd' => $cur['usd'] + $p['usd'], 'requests' => $cur['requests'] + $p['requests']];
            }
            array_push($allRuns, ...$runs);
        }
        uasort($providerSpend, static fn(array $a, array $b): int => $b['usd'] <=> $a['usd']);
        // The searches deleted since still count, as "Deleted search" (their figures and cost lines are kept, no content):
        // the month's usage stays what it was. Not when the page is scoped to one search.
        if ($selected === '') {
            foreach (\App\Lib\Harvester\Service\Usage\DeletedSearches::installed()->of($w->id) as $id => $kept) {
                $u = SearchUsage::ofDeleted((string) $id, $kept, $svc->cost('dataset', (string) $id), $isHosted, $aiCredits, time());
                if ($u !== null) { $usages[] = $u; }
            }
        }
        foreach ($usages as $u) {
            $unattributed += $u->unattributed;
            $entry = $u->entry;
            // Its own providers' dollars beside its credits and AI, each a line of its steps.
            [$mine, $monthUsd] = $providerOf[(string) $entry['id']] ?? [[], 0.0];
            $entry['providersUsd'] = ProviderSpend::total($mine);
            $entry['providersMonthUsd'] = $monthUsd;
            foreach ($mine as $id => $p) {
                if ($p['usd'] > 0) { $entry['lines'][] = ['label' => ProviderSpend::label((string) $id, $routing), 'credits' => 0.0, 'usd' => $p['usd']]; }
            }
            $perDataset[] = $entry;
            $usedTotal += $u->dataCredits;
            $llmUsd += $u->aiUsd;
            $hostedTotal += $u->hostedCredits;
            $monthlyTotal += $u->monthlyCap;
            $totalRows += $u->rows;
            foreach ($u->providers as $provider => $credits) { $byProvider[$provider] = ($byProvider[$provider] ?? 0.0) + $credits; }
            array_push($allEntries, ...$u->lines);
            $cyclesRun += $u->runCounts['run'];
            $cyclesComplete += $u->runCounts['complete'];
            $cyclesLive += $u->runCounts['live'];
            $budgetHalts += $u->runCounts['limit'];
        }

        // Month-to-date LLM spend (USD) vs the workspace's monthly LLM budget — the Costs gauge.
        // (LLM credits are USD x 1000; budget is a user-set ceiling, not a fetched balance.)
        $llmMtdCredits = self::llmMonthToDate($allEntries, time());
        $llmMtdUsd  = $llmMtdCredits / 1000.0;
        $llmBudget  = (float) ((new \App\Lib\Settings\SettingsStore())->get($w->id)['llm']['budget_monthly_usd'] ?? 0);

        // Daily-credits series (last 14 days) from cost entries (date -> credits).
        // Excludes LLM (it is dollars, not credits — shown separately).
        $daily = self::dailyCredits($allEntries, time());

        usort($allEntries, fn($a, $b) => strcmp((string) ($b['ts'] ?? ''), (string) ($a['ts'] ?? '')));

        // New-rows-per-cycle series for the chart. Use the most recently active dataset in
        // scope (when a project is selected, $datasets is already filtered to just it). Each
        // run records summary.newRows; ordering by cycle gives the per-cycle output curve.
        $targetDs = null; $targetTs = '';
        foreach ($datasets as $ds) {
            foreach ($svc->runs($ds->id) as $run) {
                $ts = (string) ($run->startedAt ?? '');
                if ($ts >= $targetTs) { $targetTs = $ts; $targetDs = $ds; }
            }
        }
        $perCycleRows = [];
        $perCycleName = $targetDs !== null ? $nameOf($targetDs)['short'] : '';
        $perCycleFull = $targetDs !== null ? $nameOf($targetDs)['full'] : '';
        if ($targetDs !== null) {
            // Each run's rows as the table has them (ResultRows: the leads held past the row limit and the rows cut aside).
            $perCycleRows = self::perCycleSeries($svc->runs($targetDs->id),
                \App\Lib\Harvester\Service\ResultRows::byCycle($svc->rows($targetDs->id, ['includeCut' => true])));
        }

        return $this->page('index', [
            // Hosted, once the API is open: each API key's month (spec 4.5, "a By key line under ScourJet"), for the whole workspace.
            'byKey'          => $selected === '' ? self::byKey($w->id) : [],
            'perCycleRows'   => $perCycleRows,
            'perCycleName'   => $perCycleName,
            'perCycleFull'   => $perCycleFull,
            'llmMtdUsd'      => $llmMtdUsd,
            'llmBudget'      => $llmBudget,
            'usedTotal'      => $usedTotal,
            'monthlyTotal'   => $monthlyTotal,
            // Over the credits shown in the first card (hosted: the AI in credits too).
            'avgPerRow'      => $totalRows > 0 ? $liveCredits / $totalRows : 0.0,
            // Hosted: every search's credits as its row shows them (its lines added up), what is charged only.
            'hostedTotal'    => $isHosted ? $hostedTotal : null,
            'totalRows'      => $totalRows,
            'cyclesRun'      => $cyclesRun,
            'cyclesComplete' => $cyclesComplete,
            'cyclesLive'     => $cyclesLive,
            'budgetHalts'    => $budgetHalts,
            'byProvider'     => $byProvider,
            'unattributed'   => $unattributed,
            'perDataset'     => $perDataset,
            'daily'          => $daily,
            'entries'        => array_slice($allEntries, 0, 50),
            'projects'       => $projects,
            'selected'       => $selected,
            'llmUsd'         => $llmUsd,
            'storage'        => $storage,
            // Self-hosted: credits are Ujeebu's unit (CreditsService::apply). Without a Ujeebu key, and no credits recorded
            // before, the page says what was spent in dollars: its providers' and its AI, never a credit figure.
            'creditsApply'   => $isHosted || \App\Lib\Credits\CreditsService::apply($w->id) || $usedTotal > 0,
            'byProviderUsd'  => array_map(static fn(string $id, array $p): array => ['label' => ProviderSpend::label($id, $routing),
                'adapter' => ProviderSpend::adapter($id, $routing), 'usd' => $p['usd'], 'requests' => $p['requests']], array_keys($providerSpend), array_values($providerSpend)),
            'providerUsd'    => ProviderSpend::total($providerSpend),
            'dailyUsd'       => ProviderSpend::daily($allRuns, time()),
        ]);
    }

    /**
     * The Storage tab: the account's figures and one line per search the meter measured that still exists, the biggest
     * first. Read from what StorageMeter stored (after each run and once a day), never from the disk of the searches.
     *
     * @param array<string, \App\Lib\Harvester\Service\Usage\SearchStorage> $measured by search id
     * @param list<\App\Lib\Harvester\Domain\Dataset> $datasets the workspace's searches
     * @return array{totals: array<string, int|null>, rows: list<array{id: string, name: string, fullName: string, kept: int, expiring: int, total: int, next: ?int}>, searches: int}
     */
    public static function storage(array $measured, array $datasets, int $now): array
    {
        $rows = [];
        $kept = [];
        foreach ($datasets as $ds) {
            $m = $measured[$ds->id] ?? null;
            if ($m === null) { continue; }
            $kept[] = $m;
            $name = \App\Lib\Harvester\Service\SearchCopy::searchName($ds->name, $ds->objective);
            // A date passed since it was measured is due now: it goes at the next sweep or run.
            $rows[] = ['id' => $ds->id, 'name' => $name['short'], 'fullName' => $name['full'], 'kept' => $m->kept,
                'expiring' => $m->expiringBytes(), 'total' => $m->total(), 'next' => $m->next !== null ? max($m->next, $now) : null];
        }
        usort($rows, static fn(array $a, array $b): int => [$b['total'], $a['name']] <=> [$a['total'], $b['name']]);
        $totals = \App\Lib\Harvester\Service\Usage\StorageMeter::totals($kept, $now);
        $totals['next'] = $totals['next'] !== null ? max($totals['next'], $now) : null;
        return ['totals' => $totals, 'rows' => $rows, 'searches' => count($datasets)];
    }

    /**
     * The workspace's API keys that can spend, one line per budget (a key and the key that replaced it share one,
     * named after the newest), with what their searches used this UTC month and the monthly budget. A revoked key
     * shows only when it used something this month. [] self-hosted and while the API is not open.
     *
     * @return list<array{name: string, used: int, monthly: int}>
     */
    public static function byKey(string $workspaceId): array
    {
        return \App\Lib\Edition\Extensions::billing()->apiKeyMonths($workspaceId);
    }

    /**
     * Month-to-date LLM ledger credits (USD x 1000). Cost lines are stamped in UTC, so the month
     * is the UTC month, whatever the server's time zone.
     *
     * @param list<array> $entries CostEntry::toArray()
     */
    public static function llmMonthToDate(array $entries, int $now): float
    {
        $monthStart = gmdate('Y-m-01', $now);
        $sum = 0.0;
        foreach ($entries as $e) {
            if (($e['provider'] ?? '') !== 'LLM') { continue; }
            if (substr((string) ($e['ts'] ?? ''), 0, 10) < $monthStart) { continue; }
            $sum += (float) ($e['credits'] ?? 0);
        }
        return $sum;
    }

    /** The chart shows at most this many cycles: the latest ones. */
    public const PER_CYCLE_MAX = 30;

    /**
     * The "New rows per cycle" series: one bar per run, oldest first, numbered 1..n in the
     * order they ran (a dataset can hold several runs with the same cycle number, so the
     * stored cycle is not a usable label). Only the latest PER_CYCLE_MAX are kept.
     *
     * A run's new rows are its rows as the table and the export have them ($results, ResultRows::byCycle: not the leads held
     * past the row limit, nor the rows cut), when its number is its own; a run sharing its number with another (an older
     * record) says what its summary stored.
     *
     * @param iterable<\App\Lib\Harvester\Domain\Run> $runs
     * @param array<int, int>|null $results the results by run number (null: each run's summary)
     * @return list<array{n:int, date:string, newRows:int}>
     */
    public static function perCycleSeries(iterable $runs, ?array $results = null): array
    {
        $rs = [];
        foreach ($runs as $r) { $rs[] = $r; }
        usort($rs, fn($a, $b) => [(string) ($a->startedAt ?? ''), (int) $a->cycle] <=> [(string) ($b->startedAt ?? ''), (int) $b->cycle]);
        $perCycle = array_count_values(array_map(static fn($r): int => (int) $r->cycle, $rs));
        $out = [];
        foreach ($rs as $i => $run) {
            $own = $results !== null && ($perCycle[(int) $run->cycle] ?? 0) === 1;
            $out[] = [
                'n'       => $i + 1,
                'date'    => substr((string) ($run->startedAt ?? ''), 0, 10),
                'newRows' => $own ? (int) ($results[(int) $run->cycle] ?? 0) : (int) ($run->summary['newRows'] ?? 0),
            ];
        }
        return array_slice($out, -self::PER_CYCLE_MAX);
    }

    /**
     * Provider credits per UTC day over the last 14 days, oldest first (LLM left out: it is
     * dollars, shown separately). Cost lines are stamped in UTC, so the days are UTC days.
     *
     * @param list<array> $entries CostEntry::toArray()
     * @return list<array{day:string, credits:float}>
     */
    public static function dailyCredits(array $entries, int $now): array
    {
        $byDay = [];
        foreach ($entries as $e) {
            if (($e['provider'] ?? '') === 'LLM') { continue; }
            $day = substr((string) ($e['ts'] ?? ''), 0, 10);
            if ($day === '') { continue; }
            $byDay[$day] = ($byDay[$day] ?? 0.0) + (float) ($e['credits'] ?? 0);
        }
        $daily = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = gmdate('Y-m-d', $now - $i * 86400);
            $daily[] = ['day' => $d, 'credits' => (float) ($byDay[$d] ?? 0)];
        }
        return $daily;
    }
}
