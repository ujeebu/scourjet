<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\{DatasetRepository, LockOrder, RowRepository, RunRepository};

/**
 * The dataset records and their one mutation boundary. This class is the only owner of the
 * per-dataset record lock: every change re-reads the record under it and writes only the keys
 * it changes. Engine state (search, stats, status) and a user's edits (schema, sources,
 * output…) are written by different processes; none of them can overwrite another's keys with
 * a stale copy of the whole record.
 *
 * The record lock is held only for the re-read and the write, never across other work, so a
 * web edit never waits for a search (whose lock an inline pass holds throughout). Lock order:
 * the search lock, then the record lock; code holding the record lock takes no other lock
 * (LockOrder enforces it).
 */
final class DatasetRecords
{
    /** Search-style defaults for datasets that bring no template (custom schema, prompt). */
    public const DEFAULT_SOURCES   = ['mode' => 'search', 'single_record' => true];
    public const DEFAULT_PROVIDERS = ['serp' => ['ujeebu-prod', 'ujeebu-qa'], 'scrape' => ['ujeebu-prod', 'ujeebu-qa']];   // QA joins only when opted in (ProviderResolver)

    /** @var array<string, list<string>>|null the installed catalog's chains, as read */
    private static ?array $catalogChains = null;

    /**
     * The providers a new search starts with when it names none: self-hosted, the install's roles (Settings\Routing: each
     * role's connections in their order); else every instance of the file catalog's chain for each endpoint (providers.yml
     * `endpoints`, in its order). A pass uses those whose key is set (ProviderResolver). Hosted, DEFAULT_PROVIDERS as before (and a new search lists Ujeebu production only: add(),
     * KeyResolver::providerSelection). DEFAULT_PROVIDERS when the catalog cannot be read.
     *
     * @return array<string, list<string>>
     */
    public static function defaultProviders(): array
    {
        if (\App\Lib\Account\Edition::isHosted()) { return self::DEFAULT_PROVIDERS; }   // as before: Ujeebu's alone
        if (($r = \App\Lib\Settings\Routing::current()) !== null) { return $r->selection(); }   // the install's routing
        if (self::$catalogChains === null) {
            try {
                $catalog = \App\Lib\Harvester\Provider\ProviderCatalog::fromFile(dirname(__DIR__, 3) . '/Config/providers.yml');
                $chains = array_filter(['serp' => $catalog->availableFor('serp'), 'scrape' => $catalog->availableFor('scrape')]);
                self::$catalogChains = count($chains) === 2 ? $chains : self::DEFAULT_PROVIDERS;
            } catch (\Throwable) {
                self::$catalogChains = self::DEFAULT_PROVIDERS;
            }
        }
        return self::$catalogChains;
    }

    /** @var array<string, resource> datasetId => held record lock (re-entrant within this process) */
    private array $recordLocks = [];

    /** How deep in record-lock sections this object is (a patch updates): changes are told at 0. */
    private int $lockDepth = 0;

    /** @var list<array{0:string, 1:string, 2:array, 3:?array}> search changes not told yet: [workspace, dataset, before, after] */
    private array $searchChanges = [];

    /**
     * @param string|null $lockDir where the record locks live (null: no cross-process lock, e.g. tests)
     * @param (\Closure(string, string, array, ?array):void)|null $onSearchChange told of every change
     *        of a dataset's `search` (workspace, dataset, before, after; after null: deleted), once the
     *        record lock is released: the decision notifications resolve themselves from it
     *        (NotificationService::searchChanged). It must not throw.
     */
    public function __construct(
        private readonly TemplateStore $templates,
        private readonly DatasetRepository $datasets,
        private readonly RowRepository $rows,
        private readonly RunRepository $runs,
        private readonly ?string $lockDir = null,
        private readonly ?\Closure $onSearchChange = null,
    ) {}

    public function create(WorkspaceContext $w, string $templateKey, string $objective, ?string $name = null, array $providers = []): Dataset
    {
        $t = $this->templates->get($templateKey);
        if ($t === null) { throw new \RuntimeException("Unknown template: {$templateKey}"); }
        return $this->add(new Dataset(
            bin2hex(random_bytes(8)), $w->id, $name ?? $objective, $templateKey, $objective,
            $t->schema, $t->sources, $providers ?: $t->providers,   // workspace routing override, else the template's
            ['max_credits' => 0, 'max_credits_monthly' => 0, 'max_cycles' => 0],
            [], [], DatasetStatus::Draft, ['rows' => 0, 'avgQuality' => 0, 'credits' => 0],
        ));
    }

    /**
     * Create a dataset from a user-defined schema (the "custom template" path) — no stored
     * template. Sources/providers default to a Ujeebu search config when not supplied.
     *
     * @param array<int,array{name:string,type:string,required:bool}> $schema
     */
    public function createCustom(WorkspaceContext $w, string $objective, array $schema, array $sources = [], array $providers = [], ?string $name = null): Dataset
    {
        if ($schema === []) {
            throw new \RuntimeException('Custom dataset requires at least one schema field.');
        }
        return $this->add(new Dataset(
            bin2hex(random_bytes(8)), $w->id, $name ?? $objective, 'custom', $objective,
            $schema,
            $sources   ?: self::DEFAULT_SOURCES,
            $providers ?: self::defaultProviders(),
            ['max_credits' => 0, 'max_credits_monthly' => 0, 'max_cycles' => 0],
            [], [], DatasetStatus::Draft, ['rows' => 0, 'avgQuality' => 0, 'credits' => 0],
        ));
    }

    /** Save a new dataset record. */
    public function add(Dataset $ds): Dataset
    {
        // Hosted: a new search lists Ujeebu production only, for every kind of call.
        $hosted = \App\Lib\Edition\Extensions::keys()->providerSelection($ds->providers);
        if ($hosted !== $ds->providers) { $ds = $ds->with(['providers' => $hosted]); }
        $this->datasets->save($ds);
        return $ds;
    }

    /** @return list<Dataset> */
    public function all(WorkspaceContext $w): array { return $this->datasets->allFor($w->id); }

    public function get(string $id): Dataset
    {
        $d = $this->datasets->find($id);
        if ($d === null) { throw new \RuntimeException("Dataset not found: {$id}"); }
        return $d;
    }

    /** True when the dataset's record exists (even if it cannot currently be read). */
    public function exists(string $id): bool
    {
        try {
            return $this->datasets->find($id) !== null;
        } catch (\Throwable) {
            return true;   // present but unreadable right now
        }
    }

    /** Re-read the record under its lock and change only $patch's keys. */
    public function update(string $id, array $patch): Dataset
    {
        $d = $this->withRecordLock($id, function () use ($id, $patch): Dataset {
            if (isset($patch['providers']) && is_array($patch['providers'])) {
                $patch['providers'] = \App\Lib\Edition\Extensions::keys()->providerSelection($patch['providers']);
            }
            $before = $this->get($id);
            $d = $before->with($patch);
            $this->datasets->save($d);
            if ($this->onSearchChange !== null && array_key_exists('search', $patch) && $before->search !== $d->search) {
                $this->searchChanges[] = [$d->workspaceId, $id, (array) $before->search, (array) $d->search];
            }
            return $d;
        });
        $this->tellSearchChanges();
        return $d;
    }

    /**
     * Like update, for a patch computed from the dataset itself (e.g. one key merged into
     * `sources`): $patch gets the record as re-read under the record lock. $patch must be quick
     * and take no lock.
     *
     * @param callable(Dataset):array $patch
     */
    public function patch(string $id, callable $patch): Dataset
    {
        $d = $this->withRecordLock($id, fn(): Dataset => $this->update($id, $patch($this->get($id))));
        $this->tellSearchChanges();
        return $d;
    }

    public function delete(string $id): void
    {
        $this->deleting($id);
        $this->datasets->delete($id);
    }

    /**
     * The dataset is about to be deleted (RunCoordinator stops its search first): what it waited
     * on ends as deleted, not as the stop that comes before.
     */
    public function deleting(string $id): void
    {
        if ($this->onSearchChange === null) { return; }
        try { $d = $this->datasets->find($id); } catch (\Throwable) { return; }
        if ($d === null) { return; }
        $this->searchChanges[] = [$d->workspaceId, $id, (array) $d->search, null];
        $this->tellSearchChanges();
    }

    /** Tell onSearchChange what changed, once no record lock of this object is held. */
    private function tellSearchChanges(): void
    {
        if ($this->lockDepth > 0 || $this->searchChanges === [] || $this->onSearchChange === null) { return; }
        $changes = $this->searchChanges;
        $this->searchChanges = [];
        foreach ($changes as [$wid, $id, $before, $after]) {
            try { ($this->onSearchChange)($wid, $id, $before, $after); } catch (\Throwable $e) {
                error_log('SJ search change hook failed for ' . $id . ': ' . $e->getMessage());
            }
        }
    }

    /** The dataset's search, or null when it has none. */
    public function searchState(string $datasetId): ?SearchState
    {
        $raw = $this->get($datasetId)->search;
        return isset($raw['id'], $raw['status']) ? SearchState::fromArray($raw) : null;
    }

    /**
     * Recompute a dataset's cached stats (rows, avgQuality, credits) from the WHOLE dataset on
     * disk — the authoritative, cumulative view. Called on every finalize, and on the paths that
     * end a run without the normal finalize (cancel, reap). Computing over all rows/runs (not the
     * latest cycle) means an empty/plateau cycle never resets quality or credits to 0.
     */
    public function reconcileRowStats(string $datasetId): void
    {
        try {
            // Cut rows are hidden, so not counted: the rows as the table shows them (judged now: Rows::rows).
            $stored = $this->rows->forDataset($datasetId);
            if (RelevanceCuts::needsRecheck($stored)) { $stored = RelevanceCuts::rechecked($this->get($datasetId), $stored); }
            $allRows  = array_values(array_filter($stored, static fn($r) => $r->reviewState !== 'cut'));
            $rowCount = count($allRows);
            $stats = [];
            $stats['rows']       = $rowCount;
            $stats['rev']        = $this->rows->currentRev($datasetId);   // display mirror of Rows::rowRev()
            $stats['avgQuality'] = $rowCount > 0
                ? (int) round(array_sum(array_map(static fn($r) => $r->qualityScore, $allRows)) / $rowCount)
                : 0;
            // Cumulative data-provider credits = sum of every run's own spend (LLM is separate).
            $credits = 0.0;
            foreach ($this->runs->forDataset($datasetId) as $r) {
                $credits += (float) ($r->summary['credits'] ?? 0.0);
            }
            $stats['credits'] = $credits;
            // Merged onto the record as re-read under its lock: the scan above is slow, and other
            // stats keys (marks_digest) or dataset.search may have changed meanwhile.
            $this->patch($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, $stats)]);
        } catch (\Throwable $e) { /* best-effort: stale stats are non-fatal */ }
    }

    /** Run $fn holding the dataset's record lock (`record-<id>.lock`; re-entrant within this process). */
    private function withRecordLock(string $id, callable $fn): mixed
    {
        $this->lockDepth++;
        try {
            return $this->lockedRecord($id, $fn);
        } finally {
            $this->lockDepth--;
        }
    }

    /** The lock itself (withRecordLock counts the depth around it). */
    private function lockedRecord(string $id, callable $fn): mixed
    {
        if ($this->lockDir === null || isset($this->recordLocks[$id])) {
            return LockOrder::underRecordLock($fn);
        }
        if (!is_dir($this->lockDir)) { @mkdir($this->lockDir, 0777, true); }
        $h = fopen($this->lockDir . '/record-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $id) . '.lock', 'ce');
        if ($h === false || !flock($h, LOCK_EX)) {
            throw new \RuntimeException("Could not lock dataset: {$id}");
        }
        $this->recordLocks[$id] = $h;
        try {
            return LockOrder::underRecordLock($fn);
        } finally {
            unset($this->recordLocks[$id]);
            flock($h, LOCK_UN);
            fclose($h);
        }
    }
}
