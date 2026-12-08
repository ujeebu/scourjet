<?php

namespace App\Controllers;

use App\Lib\Harvester\Service\RunServiceProvider;
use App\Lib\Harvester\Service\Spend\SpendRoot;
use App\Lib\Harvester\Service\Usage\{ProviderSpend, SearchUsage};

/**
 * Costs screen — aggregated workspace cost overview, shaped to the mock:
 * the stat cards, the daily-credits chart, and a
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
        $isHosted = \App\Lib\Account\CostDisplay::hosted();
        // Storage: every search of the workspace, whatever the filter (it scopes the credits only). Self-hosted, the disk the
        // storage is on too; hosted none (no per-account limit there, so no "left").
        $meter = \App\Lib\Harvester\Service\Usage\StorageMeter::installed();
        $storage = self::storage($meter->read($w->id), $datasets, \App\Lib\Clock::now(), $isHosted ? null : $meter->disk());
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
        $confirmedRows = 0;   // of them, the confirmed ones (RowConfirmation): the Credits a row card says both
        $cyclesRun = 0; $cyclesComplete = 0; $cyclesLive = 0;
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
            $tableRows = $svc->rows($ds->id);
            $confirmedRows += count(array_filter($tableRows, [\App\Lib\Harvester\Service\RowConfirmation::class, 'confirmed']));
            $u = SearchUsage::of($ds, $svc->cost('dataset', $ds->id), $runs, count($tableRows), $spendOf->of($ds, $runs), $spend, $pricing, $aiCredits, time());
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
                if ($u !== null) { $usages[] = $u; $confirmedRows += $u->rows; }   // its rows can no longer be read: counted as kept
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

        return $this->page('index', [
            // Hosted, once the API is open: each API key's month (spec 4.5, "a By key line under ScourJet"), for the whole workspace.
            'byKey'          => $selected === '' ? self::byKey($w->id) : [],
            'llmMtdUsd'      => $llmMtdUsd,
            'llmBudget'      => $llmBudget,
            'usedTotal'      => $usedTotal,
            'monthlyTotal'   => $monthlyTotal,
            // Over the credits shown in the first card (hosted: the AI in credits too).
            'avgPerRow'      => $totalRows > 0 ? $liveCredits / $totalRows : 0.0,
            // Hosted: every search's credits as its row shows them (its lines added up), what is charged only.
            'hostedTotal'    => $isHosted ? $hostedTotal : null,
            'totalRows'      => $totalRows,
            'confirmedRows'  => $confirmedRows,
            'cyclesRun'      => $cyclesRun,
            'cyclesComplete' => $cyclesComplete,
            'cyclesLive'     => $cyclesLive,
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
     * Self-hosted, the disk the storage is on in three parts: the searches' data (what the meter measured), everything else
     * on that disk, and free. Null hosted, and when the disk could not be read.
     *
     * @param array<string, \App\Lib\Harvester\Service\Usage\SearchStorage> $measured by search id
     * @param list<\App\Lib\Harvester\Domain\Dataset> $datasets the workspace's searches
     * @param ?array{free: float, total: float} $disk the disk the storage is on (StorageMeter::disk), null: none to show
     * @return array{totals: array<string, int|null>, rows: list<array{id: string, name: string, fullName: string, kept: int, expiring: int, total: int, next: ?int}>, searches: int,
     *   disk: ?array{total: int, scourjet: int, other: int, free: int}}
     */
    public static function storage(array $measured, array $datasets, int $now, ?array $disk = null): array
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
        return ['totals' => $totals, 'rows' => $rows, 'searches' => count($datasets), 'disk' => self::diskParts($disk, (int) $totals['used'])];
    }

    /**
     * The disk's three parts: ScourJet's (the searches' data, never more than the disk has in use), everything else in use,
     * and free. @param ?array{free: float, total: float} $disk @return ?array{total: int, scourjet: int, other: int, free: int}
     */
    private static function diskParts(?array $disk, int $used): ?array
    {
        if ($disk === null) { return null; }
        $total = (int) $disk['total'];
        $free = (int) $disk['free'];
        $mine = min(max(0, $used), $total - $free);
        return ['total' => $total, 'scourjet' => $mine, 'other' => $total - $free - $mine, 'free' => $free];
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
