<?php
namespace App\Lib\Harvester\Service\Usage;

use App\Lib\Account\JsonFile;
use App\Lib\Clock;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Service\RunQueries;
use App\Lib\Production\DiskSpace;

/**
 * Each workspace's storage, as StorageReckoning last measured it, kept so the Usage page reads it without looking at the
 * disk: <storage>/storage-meter/<workspace>.json, {v, at, searches: {<id>: SearchStorage}}. A search is measured again when
 * one of its runs ends (SearchLoop::afterPass) and every search once a day (bin/scourjet-scheduler.php: refreshAll),
 * since what expires changes the figures with no run. The page lists only the searches that still exist.
 */
final class StorageMeter
{
    private const SAFE = '/^[A-Za-z0-9_-]{1,64}$/';

    private ?StorageReckoning $reckoning;

    public function __construct(private readonly string $storageDir, ?StorageReckoning $reckoning = null)
    {
        $this->reckoning = $reckoning;
    }

    /** The meter of a storage, measured with harvester.yml's rules (read when something is measured). */
    public static function inStorage(string $storageDir, ?HarvesterConfig $cfg = null, ?callable $clock = null): self
    {
        return new self($storageDir, $cfg !== null || $clock !== null ? StorageReckoning::inStorage($storageDir, $cfg ?? RunQueries::loadConfig(), $clock) : null);
    }

    /** The install's (SCOURJET_STORAGE, else storage/scourjet). */
    public static function installed(): self
    {
        return self::inStorage((string) (getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 5) . '/storage/scourjet'));
    }

    /** A run of the search ended: it is measured again and its line replaced. @param list<string> $runIds its runs */
    public function refresh(Dataset $ds, array $runIds): SearchStorage
    {
        $m = $this->reckoning()->search($ds, $runIds);
        $this->put($ds->workspaceId, $m);
        return $m;
    }

    /** Keeps one search's line in its workspace's file, the others as they are. */
    public function put(string $workspaceId, SearchStorage $m): void
    {
        $this->file($workspaceId)->update(static function (array $d) use ($m, $workspaceId): array {
            $searches = (array) ($d['searches'] ?? []);
            $searches[$m->id] = $m->toArray();
            return ['v' => 1, 'workspace' => $workspaceId, 'at' => (int) ($d['at'] ?? 0), 'searches' => $searches];
        });
    }

    /**
     * Every search of the storage measured again, each workspace's file written anew: a search deleted since drops out, and
     * a workspace left with none is emptied. A line a run wrote after this one was measured is kept (it is newer).
     *
     * @return int the searches measured
     */
    public function refreshAll(): int
    {
        $s = rtrim($this->storageDir, '/');
        $runs = [];   // dataset id => its run ids, from one read of every run
        foreach (glob("$s/runs/*.json") ?: [] as $f) {
            $r = json_decode((string) @file_get_contents($f), true);
            if (is_array($r) && is_string($r['datasetId'] ?? null)) { $runs[$r['datasetId']][] = basename($f, '.json'); }
        }
        $byWorkspace = [];
        foreach (glob("$s/datasets/*.json") ?: [] as $f) {
            try {
                $a = json_decode((string) file_get_contents($f), true);
                if (!is_array($a)) { continue; }
                $ds = Dataset::fromArray($a);
            } catch (\Throwable) {
                continue;   // a record that cannot be read is measured once it can
            }
            $byWorkspace[$ds->workspaceId][$ds->id] = $this->reckoning()->search($ds, $runs[$ds->id] ?? [])->toArray();
        }
        $n = 0;
        foreach ($byWorkspace as $ws => $searches) {
            $n += count($searches);
            $this->file((string) $ws)->update(static function (array $d) use ($ws, $searches): array {
                foreach ($searches as $id => $m) {
                    $was = $d['searches'][$id] ?? null;
                    if (is_array($was) && (int) ($was['at'] ?? 0) > (int) $m['at']) { $searches[$id] = $was; }
                }
                return ['v' => 1, 'workspace' => (string) $ws, 'at' => Clock::now(), 'searches' => $searches];
            });
        }
        foreach (glob("$s/storage-meter/*.json") ?: [] as $f) {
            $ws = (string) ((new JsonFile($f))->read()['workspace'] ?? '');
            if ($ws !== '' && !isset($byWorkspace[$ws])) {
                $this->file($ws)->update(static fn(array $d): array => ['v' => 1, 'workspace' => $ws, 'at' => Clock::now(), 'searches' => []]);
            }
        }
        return $n;
    }

    /**
     * The scheduler's once a day (bin/scourjet-scheduler.php runs every 15 minutes): refreshAll when its last attempt
     * (<storage>/storage-meter-last-attempt, written first, so a failing one waits for tomorrow) is 23 hours old or more.
     *
     * @return ?int the searches measured; null when it was not due
     */
    public function daily(int $now): ?int
    {
        $stamp = rtrim($this->storageDir, '/') . '/storage-meter-last-attempt';
        $last = @file_get_contents($stamp);
        if (is_string($last) && ctype_digit(trim($last)) && $now - (int) trim($last) < 23 * 3600) { return null; }
        @file_put_contents($stamp, (string) $now);
        return $this->refreshAll();
    }

    /** The disk the storage is on (DiskSpace): its bytes in all and free; null when it cannot be read. @return ?array{free: float, total: float} */
    public function disk(): ?array
    {
        return DiskSpace::at($this->storageDir);
    }

    /** The workspace's measured searches, by id. @return array<string, SearchStorage> */
    public function read(string $workspaceId): array
    {
        $out = [];
        foreach ((array) ($this->file($workspaceId)->read()['searches'] ?? []) as $a) {
            $m = is_array($a) ? SearchStorage::fromArray($a) : null;
            if ($m !== null) { $out[$m->id] = $m; }
        }
        return $out;
    }

    /**
     * The account's figures at $now: every byte used, the bytes kept, the bytes that go by themselves, how many go in the
     * next 7 days and within 30 (a day already past counts: it goes at the next sweep), and when the first goes.
     *
     * @param iterable<SearchStorage> $searches
     * @return array{used: int, kept: int, expiring: int, week: int, month: int, next: ?int, searches: int}
     */
    public static function totals(iterable $searches, int $now): array
    {
        $t = ['used' => 0, 'kept' => 0, 'expiring' => 0, 'week' => 0, 'month' => 0, 'next' => null, 'searches' => 0];
        foreach ($searches as $m) {
            $t['searches']++;
            $t['kept'] += $m->kept;
            $t['expiring'] += $m->expiringBytes();
            $t['week'] += $m->freesBefore($now + 7 * 86400);
            $t['month'] += $m->freesBefore($now + 30 * 86400);
            if ($m->next !== null) { $t['next'] = $t['next'] === null ? $m->next : min($t['next'], $m->next); }
        }
        $t['used'] = $t['kept'] + $t['expiring'];
        return $t;
    }

    private function reckoning(): StorageReckoning
    {
        return $this->reckoning ??= StorageReckoning::inStorage($this->storageDir, RunQueries::loadConfig());
    }

    private function file(string $workspaceId): JsonFile
    {
        $name = preg_match(self::SAFE, $workspaceId) === 1 ? $workspaceId : 'w' . sha1($workspaceId);
        return new JsonFile(rtrim($this->storageDir, '/') . '/storage-meter/' . $name . '.json');
    }
}
