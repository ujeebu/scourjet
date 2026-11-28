<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Frontier\{Cursor, Frontier, FrontierStore};
use App\Lib\Harvester\Repository\File\FileFrontierRepository;

/**
 * Each dataset's search frontier, in its own file (FileFrontierRepository owns the frontier
 * lock). The frontier lock is never taken inside the record lock: a frontier change reads the
 * dataset record without its lock, and the one record write here (moving a legacy frontier out
 * of the record) comes after the frontier lock is released.
 */
final class FrontierService
{
    public function __construct(
        private readonly FileFrontierRepository $frontiers,
        private readonly DatasetRecords $records,
    ) {}

    /** The dataset's stored frontier (Frontier::toArray shape; [] when none). */
    public function frontier(string $datasetId): array
    {
        $stored = $this->frontiers->find($datasetId);
        if ($stored !== null) {
            return $stored;
        }
        $legacy = $this->records->get($datasetId)->legacyFrontier;
        if ($legacy === []) {
            return [];
        }
        $this->frontiers->update($datasetId, static fn(array $cur): ?array => $cur === [] ? $legacy : null);
        $this->records->update($datasetId, []);   // rewrites the record without it
        return $this->frontiers->find($datasetId) ?? [];
    }

    /**
     * A search's frontier, kept in the dataset's frontier file. A write is skipped when the
     * frontier was reset meanwhile (Clear rows, a new search: a new epoch) or the search moved
     * on — a pass never writes back stale cursors. A frontier an earlier build kept in the
     * dataset record is moved to the file the first time it is read.
     */
    public function frontierStore(string $datasetId, string $searchId): FrontierStore
    {
        return new FrontierStore(
            $searchId,
            fn(): array => $this->frontier($datasetId),
            function (array $frontier) use ($datasetId, $searchId): void {
                $this->frontiers->update($datasetId, function (array $stored) use ($datasetId, $searchId, $frontier): ?array {
                    try {
                        $current = $this->records->get($datasetId)->search['id'] ?? null;
                    } catch (\Throwable) {
                        return null;   // the dataset is gone
                    }
                    return ($stored['epoch'] ?? null) === ($frontier['epoch'] ?? null) && $current === $searchId ? self::withOwned($frontier, $stored) : null;
                });
            },
        );
    }

    /**
     * Lower exactly $hosts for $why (Frontier::lower), raising the hosts $why lowered before and
     * no longer names. Nothing is written when the dataset has no frontier yet.
     *
     * @param list<string> $hosts
     */
    public function lowerHosts(string $datasetId, string $why, array $hosts): void
    {
        $this->frontier($datasetId);   // a legacy frontier moves to its file first
        $this->frontiers->update($datasetId, static function (array $stored) use ($why, $hosts): ?array {
            if ($stored === [] || !isset($stored['epoch'])) { return null; }
            $f = Frontier::fromArray($stored, (string) ($stored['search_id'] ?? ''));
            foreach ($f->lowered() as $host => $reasons) {
                if (in_array($why, $reasons, true)) { $f->raise($host, $why); }
            }
            foreach ($hosts as $h) { $f->lower((string) $h, $why); }
            $next = $f->lowered();
            $before = (array) ($stored['lowered'] ?? []);
            if ($next == $before) { return null; }
            if ($next === []) { unset($stored['lowered']); } else { $stored['lowered'] = $next; }
            return $stored;
        });
    }

    /**
     * Read $fields from $host's own pages for the rest of the search (Frontier::holdFields), or
     * with $release take back that hold. Nothing is written when the dataset has no frontier.
     *
     * @param list<string> $fields
     * @return list<string> the fields held anew (with $release: the fields released)
     */
    public function holdDetailFields(string $datasetId, string $host, array $fields, bool $release = false): array
    {
        $this->frontier($datasetId);
        $changed = [];
        $this->frontiers->update($datasetId, static function (array $stored) use ($host, $fields, $release, &$changed): ?array {
            if ($stored === [] || !isset($stored['epoch'])) { return null; }
            $f = Frontier::fromArray($stored, (string) ($stored['search_id'] ?? ''));
            $bare = strtolower(preg_replace('/^www\./i', '', trim($host)) ?? $host);
            if ($release) {
                $held = (array) ($stored['hosts'][$bare]['held'] ?? []);
                $changed = array_values(array_intersect($held, $fields));
                // Released for the rest of the search: a pass that loaded the hold cannot write it back.
                $stored['released'][$bare] = array_values(array_unique(array_merge((array) ($stored['released'][$bare] ?? []), $fields)));
                return self::withOwned($stored, $stored);
            }
            $changed = $f->holdFields($host, $fields);
            if ($changed === []) { return null; }
            $stored['hosts'] = $f->toArray()['hosts'];
            if (isset($stored['released'][$bare])) {
                $stored['released'][$bare] = array_values(array_diff((array) $stored['released'][$bare], $fields));
                if ($stored['released'][$bare] === []) { unset($stored['released'][$bare]); }
            }
            return $stored;
        });
        return $changed;
    }

    /**
     * Note that reading $url ran a worker out of memory (Frontier::crashedPages): the count of
     * times it did, and when it last did. Written even before the frontier has cursors, so the
     * next pass of the search sees it.
     */
    public function noteCrash(string $datasetId, string $url, ?int $now = null): void
    {
        if ($url === '') { return; }
        $now ??= Clock::now();
        $this->frontier($datasetId);
        $this->frontiers->update($datasetId, static function (array $stored) use ($url, $now): array {
            $c = is_array($stored['crashed'][$url] ?? null) ? $stored['crashed'][$url] : [];
            $stored['crashed'][$url] = ['count' => (int) ($c['count'] ?? 0) + 1, 'at' => $now];
            return $stored;
        });
    }

    /**
     * Drop a search's root queries ($queries, by text) from the frontier, and the listings only
     * they led to that were not read yet; what they led to and was read stays (it found rows).
     * Kept as `removed`, so a pass that loaded the frontier before cannot write them back.
     *
     * @param list<string> $queries
     */
    public function dropQueries(string $datasetId, array $queries): void
    {
        if ($queries === []) { return; }
        $this->frontier($datasetId);
        $this->frontiers->update($datasetId, static function (array $stored) use ($queries): ?array {
            if ($stored === [] || !isset($stored['epoch'])) { return null; }
            $stored['removed'] = array_values(array_unique(array_merge(array_map('strval', (array) ($stored['removed'] ?? [])), array_map('strval', $queries))));
            return self::withOwned($stored, $stored);
        });
    }

    /**
     * The keys of a stored frontier that are this service's, not a pass's: hosts lowered
     * (`lowered`), detail fields taken back (`released`: host => fields), queries dropped
     * (`removed`), pages that ran a worker out of memory (`crashed`). A pass writes back the frontier it loaded; these are taken from what is
     * stored instead, and applied to it, so a change made while the pass ran stands.
     */
    private static function withOwned(array $frontier, array $stored): array
    {
        foreach (['lowered', 'released', 'removed', 'crashed'] as $k) {
            if (!empty($stored[$k])) { $frontier[$k] = $stored[$k]; } else { unset($frontier[$k]); }
        }
        foreach ((array) ($frontier['released'] ?? []) as $host => $fields) {
            if (!isset($frontier['hosts'][$host]) || !is_array($frontier['hosts'][$host])) { continue; }
            foreach (['held', 'detail_fields'] as $k) {
                $frontier['hosts'][$host][$k] = array_values(array_diff((array) ($frontier['hosts'][$host][$k] ?? []), (array) $fields));
            }
        }
        $removed = array_fill_keys(array_map('strval', (array) ($frontier['removed'] ?? [])), true);
        if ($removed !== [] && is_array($frontier['cursors'] ?? null)) {
            $gone = [];
            foreach ($frontier['cursors'] as $c) {
                if (is_array($c) && ($c['parent'] ?? null) === null && isset($removed[(string) ($c['value'] ?? '')])
                    && in_array($c['kind'] ?? '', [Cursor::SERP_QUERY, Cursor::MAPS_QUERY, Cursor::JOBS_QUERY, Cursor::SITE_SEARCH], true)) {
                    $gone[(string) ($c['id'] ?? Cursor::fromArray($c)->id())] = true;
                }
            }
            $frontier['cursors'] = array_values(array_filter($frontier['cursors'], static function ($c) use ($gone): bool {
                if (!is_array($c)) { return false; }
                $id = (string) ($c['id'] ?? Cursor::fromArray($c)->id());
                if (isset($gone[$id])) { return false; }
                $unread = (int) ($c['pages_read'] ?? 0) === 0 && (int) ($c['detail_pages'] ?? 0) === 0;
                return !(isset($gone[(string) ($c['parent'] ?? '')]) && $unread);
            }));
        }
        return $frontier;
    }

    /** Start the frontier over (Clear rows, a new search): a new epoch, so no running pass writes old cursors back. */
    public function resetFrontier(string $datasetId): void
    {
        $this->frontiers->update($datasetId, static fn(): array => ['epoch' => bin2hex(random_bytes(8))]);
    }

    public function delete(string $datasetId): void
    {
        $this->frontiers->delete($datasetId);
    }
}
