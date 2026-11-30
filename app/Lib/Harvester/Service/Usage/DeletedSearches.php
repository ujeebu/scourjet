<?php
namespace App\Lib\Harvester\Service\Usage;

use App\Lib\Account\JsonFile;
use App\Lib\Clock;

/**
 * What the usage of each workspace still needs of the searches it deleted: their ids and their spend as numbers, with no
 * name, request or other content (<storage>/usage-deleted/<workspace>.json, {v, workspace, searches: {<id>: {deleted,
 * usage}}}). A deleted search's cost lines stay (cost/entries, cost/index: ids, provider, step, credits and time only),
 * so the month's usage and the bill stay right: Usage shows the search as "Deleted search" with the figures it had when it
 * was deleted (its runs are gone, so its spend cannot be read again from them), its lines in the month's charts, and the
 * monthly AI budget counts its lines (LlmBudget). Written by RunCoordinator::deleteDataset, before the search's files go.
 */
final class DeletedSearches
{
    /** What Usage names a deleted search. */
    public const NAME = 'Deleted search';

    private const SAFE = '/^[A-Za-z0-9_-]{1,64}$/';

    /** The figures a deleted search's line keeps (SearchUsage's), numbers and fixed labels only. */
    private const ENTRY = ['used', 'shown', 'llm', 'perRow', 'lines'];

    public function __construct(private readonly string $storageDir) {}

    /** The install's (SCOURJET_STORAGE, else storage/scourjet). */
    public static function installed(): self
    {
        return new self((string) (getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 5) . '/storage/scourjet'));
    }

    /**
     * The search's usage kept as it was when it was deleted. $usage: SearchUsage's figures for it (null: none could be read,
     * so only its id, and its lines count). @param list<string> $notCharged its lines no one is charged for (hosted)
     */
    public function record(string $workspaceId, string $datasetId, ?SearchUsage $usage, array $notCharged = [], ?int $now = null): void
    {
        if (preg_match(self::SAFE, $datasetId) !== 1) { return; }
        $kept = ['deleted' => gmdate('Y-m-d\TH:i:s\Z', $now ?? Clock::now())];
        if ($usage !== null) {
            $entry = array_intersect_key($usage->entry, array_flip(self::ENTRY));
            $entry['lines'] = array_values(array_map(static fn(array $l): array => array_intersect_key($l, array_flip(['label', 'credits', 'usd', 'note'])),
                array_filter((array) ($entry['lines'] ?? []), 'is_array')));
            $kept['usage'] = ['entry' => $entry, 'dataCredits' => $usage->dataCredits, 'aiUsd' => $usage->aiUsd, 'hostedCredits' => $usage->hostedCredits,
                'providers' => $usage->providers, 'unattributed' => $usage->unattributed,
                'runCounts' => ['live' => 0] + $usage->runCounts, 'notCharged' => array_values(array_map('strval', $notCharged))];
        }
        $this->file($workspaceId)->update(static function (array $d) use ($workspaceId, $datasetId, $kept): array {
            $searches = (array) ($d['searches'] ?? []);
            $searches[$datasetId] = $kept;
            return ['v' => 1, 'workspace' => $workspaceId, 'searches' => $searches];
        });
    }

    /**
     * A search about to be deleted, kept as Usage counts it now (SearchUsage, as CostsController reads it: SpendRoot's
     * price and ledger), with its lines no one is charged for. The figures cannot be read (no price, no ledger): only its id.
     * @param list<\App\Lib\Harvester\Domain\Run> $runs its runs
     */
    public function keep(\App\Lib\Harvester\Service\RunService $svc, \App\Lib\Harvester\Domain\Dataset $ds, array $runs): void
    {
        $usage = null;
        $notCharged = [];
        try {
            $pricing = (\App\Lib\Harvester\Service\Spend\SpendRoot::pricing())();
            $spend = \App\Lib\Harvester\Service\Spend\SpendRoot::ledger($svc);
            $spendOf = \App\Lib\Harvester\Service\Spend\SpendRoot::datasets($svc, $spend, $pricing);
            $aiCredits = static fn(float $usd): ?int => \App\Lib\Account\CostDisplay::aiCreditsAtBalance($usd) ?? \App\Lib\Account\AiCredits::forCurrentAccount($usd);
            $led = $svc->cost('dataset', $ds->id);
            $usage = SearchUsage::of($ds, $led, $runs, count($svc->rows($ds->id)), $spendOf->of($ds, $runs), $spend, $pricing, $aiCredits, Clock::now());
            $notCharged = $spend->notCharged($ds, array_values($led->entries), $pricing->hosted);
        } catch (\Throwable $e) {
            error_log('SJ the usage of deleted search ' . $ds->id . ' could not be read, its lines alone count: ' . $e::class);
        }
        $this->record($ds->workspaceId, $ds->id, $usage, $notCharged);
    }

    /**
     * The workspace's deleted searches: id => {deleted, usage?} as recorded. @return array<string, array<string, mixed>>
     */
    public function of(string $workspaceId): array
    {
        $out = [];
        foreach ((array) ($this->file($workspaceId)->read()['searches'] ?? []) as $id => $d) {
            $id = (string) $id;   // an id of digits only reads back as an int key
            if (preg_match(self::SAFE, $id) === 1 && is_array($d)) { $out[$id] = $d; }
        }
        return $out;
    }

    /** The workspace's deleted search ids. @return list<string> */
    public function ids(string $workspaceId): array
    {
        return array_map('strval', array_keys($this->of($workspaceId)));
    }

    private function file(string $workspaceId): JsonFile
    {
        $name = preg_match(self::SAFE, $workspaceId) === 1 ? $workspaceId : 'w' . sha1($workspaceId);
        return new JsonFile(rtrim($this->storageDir, '/') . '/usage-deleted/' . $name . '.json');
    }
}
