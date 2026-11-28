<?php
namespace App\Lib\Harvester\Knowledge;

use App\Lib\Clock;
use App\Lib\Harvester\Http\HttpTransport;
use App\Lib\Harvester\Repository\File\AtomicFile;

/**
 * Fetches Ujeebu's public feeds (no credentials) into a new versioned copy under
 * <storage>/versions/<id>, then switches <storage>/current to it. A feed that fails validation
 * never replaces a good copy. Only the newest KEEP copies are kept.
 *
 * Who syncs (allowed()): the hosted edition, and a self-hosted install with a Ujeebu key. Without a key a self-hosted
 * install keeps the guides it ships with (the public tree's starter set, bin/knowledge-starter.php) and fetches nothing.
 */
final class KnowledgeSync
{
    public const FEEDS = [
        'sites' => 'https://ujeebu.com/scrape/sites.json',
        'recipes' => 'https://ujeebu.com/scrape/recipes.json',
        'swagger' => 'https://ujeebu.com/swagger.json',
    ];
    public const SITES_VERSION = 'ujb.site-guide/v1';
    public const KEEP = 3;
    /** Seconds between two attempts of the scheduler's sync (daily()). */
    public const DAILY = 86400;

    /**
     * Whether this install syncs Ujeebu's full feed of site guides: hosted always; self-hosted only with a Ujeebu key, saved
     * in Settings (a Ujeebu connection, or the old providers.ujeebu field) or in UJEEBU_PROD_KEY (the full list is for Ujeebu's customers). The feeds are public: the key is
     * never sent with them.
     * @param array<string, mixed> $settings the workspace's settings (SettingsStore::get) @param array<string, mixed> $env
     */
    public static function allowed(bool $hosted, array $settings, array $env): bool
    {
        return $hosted
            || trim((string) ($settings['providers']['ujeebu'] ?? '')) !== ''
            || \App\Lib\Settings\Routing::fromSettings($settings, array_filter($env, 'is_string'))->firstDataOf('ujeebu') !== null
            || trim((string) ($env['UJEEBU_PROD_KEY'] ?? '')) !== '';
    }

    /** allowed() for this process: its edition, the default workspace's settings under $storageDir, its environment. */
    public static function allowedFor(string $storageDir): bool
    {
        $hosted = \App\Lib\Account\Edition::isHosted();
        $settings = $hosted ? [] : (new \App\Lib\Settings\SettingsStore($storageDir))->get('default');
        return self::allowed($hosted, $settings, getenv());
    }

    /**
     * The scheduler's daily sync (bin/scourjet-scheduler.php): one attempt a day at most, stamped (<storageDir>/last-attempt)
     * before it starts, so a failing feed is retried tomorrow rather than on every tick. An install that does not sync
     * ($allowed false, allowed()) fetches and stamps nothing, so the first tick after a key is added syncs.
     * @return array{ok: bool, line: string}|null what to log, null when nothing was due
     */
    public static function daily(string $storageDir, HttpTransport $http, string $bundleDir, bool $allowed, ?int $now = null): ?array
    {
        if (!$allowed) {
            return null;
        }
        $now ??= Clock::now();
        $storageDir = rtrim($storageDir, '/');
        $stamp = $storageDir . '/last-attempt';
        if ($now - (int) @file_get_contents($stamp) < self::DAILY) {
            return null;
        }
        if (!is_dir($storageDir)) {
            @mkdir($storageDir, 0775, true);
        }
        @file_put_contents($stamp, (string) $now);
        try {
            $sync = self::run($storageDir, $http, $bundleDir);
        } catch (\Throwable $e) {
            return ['ok' => false, 'line' => 'knowledge sync failed: ' . $e->getMessage()];
        }
        return $sync['ok']
            ? ['ok' => true, 'line' => "knowledge synced: {$sync['version']}"]
            : ['ok' => false, 'line' => "knowledge sync failed (previous copy kept): {$sync['error']}"];
    }

    /**
     * @return array{ok:bool,version:string,changes:array{sites_added:list<string>,sites_removed:list<string>,status_changed:list<string>,recipes_added:list<string>,recipes_removed:list<string>,search_types:list<string>},error:?string}
     */
    public static function run(string $storageDir, HttpTransport $http, ?string $bundleDir = null): array
    {
        $storageDir = rtrim($storageDir, '/');
        if (!is_dir($storageDir) && !@mkdir($storageDir, 0775, true) && !is_dir($storageDir)) {
            return self::failure("could not create {$storageDir}");
        }
        $lock = @fopen($storageDir . '/sync.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock !== false) {
                fclose($lock);
            }
            return self::failure('sync already running');
        }
        try {
            return self::runLocked($storageDir, $http, $bundleDir);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{ok:bool,version:string,changes:array,error:?string} */
    private static function failure(string $error): array
    {
        return ['ok' => false, 'version' => '', 'changes' => ['sites_added' => [], 'sites_removed' => [], 'status_changed' => [], 'recipes_added' => [], 'recipes_removed' => [], 'search_types' => []], 'error' => $error];
    }

    /** @return array{ok:bool,version:string,changes:array,error:?string} */
    private static function runLocked(string $storageDir, HttpTransport $http, ?string $bundleDir): array
    {
        $bundleDir ??= dirname(__DIR__, 3) . '/Config/knowledge/ujeebu';
        $empty = ['sites_added' => [], 'sites_removed' => [], 'status_changed' => [], 'recipes_added' => [], 'recipes_removed' => [], 'search_types' => []];
        try {
            $feeds = self::fetch($http);
        } catch (\Throwable $e) {
            return ['ok' => false, 'version' => '', 'changes' => $empty, 'error' => $e->getMessage()];
        }
        try {
            $before = UjeebuKnowledge::load($storageDir, $bundleDir);
        } catch (\Throwable) {
            $before = null;
        }
        $dir = null;
        try {
            $id = self::newId($storageDir . '/versions');
            $dir = $storageDir . '/versions/' . $id;
            self::writeCopy($dir, $feeds, $id);
            $after = UjeebuKnowledge::fromDir($dir);
            AtomicFile::write($storageDir . '/current', $id);
            self::prune($storageDir . '/versions', $id);
        } catch (\Throwable $e) {
            if ($dir !== null) {
                self::removeDir($dir);
            }
            return ['ok' => false, 'version' => '', 'changes' => $empty, 'error' => 'could not store the synced copy: ' . $e->getMessage()];
        }
        return ['ok' => true, 'version' => $id, 'changes' => $before ? self::diff($before, $after) : $empty, 'error' => null];
    }

    /** Fetch and validate the feeds, then write them as the bundled snapshot (used by `--bundle`). */
    public static function writeBundle(string $bundleDir, HttpTransport $http): string
    {
        $feeds = self::fetch($http);
        $id = 'bundle-' . gmdate('Y-m-d', Clock::now());
        self::writeCopy(rtrim($bundleDir, '/'), $feeds, $id);
        return $id;
    }

    /** @return array{sites:array,recipes:array,swagger:array} decoded, validated feeds */
    private static function fetch(HttpTransport $http): array
    {
        $raw = [];
        foreach (self::FEEDS as $key => $url) {
            try {
                $res = $http->get($url, ['Accept' => 'application/json']);
            } catch (\Throwable $e) {
                throw new \RuntimeException("{$key} feed unreachable: " . $e->getMessage(), 0, $e);
            }
            if (!$res->ok()) {
                throw new \RuntimeException("{$key} feed answered HTTP {$res->status}");
            }
            $data = $res->json();
            if ($data === null) {
                throw new \RuntimeException("{$key} feed is not valid JSON (truncated or not JSON)");
            }
            $raw[$key] = $data;
        }
        if (($raw['sites']['version'] ?? null) !== self::SITES_VERSION) {
            throw new \RuntimeException('sites feed has an unexpected format version: ' . json_encode($raw['sites']['version'] ?? null));
        }
        if (!is_array($raw['sites']['sites'] ?? null) || $raw['sites']['sites'] === []) {
            throw new \RuntimeException('sites feed lists no sites');
        }
        if (!is_array($raw['recipes']['recipes'] ?? null) || $raw['recipes']['recipes'] === []) {
            throw new \RuntimeException('recipes feed lists no recipes');
        }
        if (UjeebuKnowledge::serpFrom($raw['swagger'])['search_types'] === []) {
            throw new \RuntimeException('swagger feed has no /serp search_type');
        }
        return $raw;
    }

    /** @param array{sites:array,recipes:array,swagger:array} $feeds */
    private static function writeCopy(string $dir, array $feeds, string $id): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Could not create {$dir}");
        }
        foreach (['sites', 'recipes', 'swagger'] as $k) {
            AtomicFile::write($dir . "/{$k}.json", (string) json_encode($feeds[$k], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        AtomicFile::writeJson($dir . '/meta.json', [
            'version' => $id,
            'synced_at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
            'sources' => self::FEEDS,
            'feed_version' => $feeds['sites']['version'],
        ]);
    }

    private static function newId(string $versionsDir): string
    {
        do {
            $id = Clock::dateTime()->format('Ymd\THisu\Z');
        } while (is_dir($versionsDir . '/' . $id));
        return $id;
    }

    private static function prune(string $versionsDir, string $current): void
    {
        $dirs = array_map('basename', glob($versionsDir . '/*', GLOB_ONLYDIR) ?: []);
        rsort($dirs);
        foreach (array_slice($dirs, self::KEEP) as $old) {
            if ($old === $current) {
                continue;
            }
            self::removeDir($versionsDir . '/' . $old);
        }
    }

    private static function removeDir(string $dir): void
    {
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($dir);
    }

    /** @return array{sites_added:list<string>,sites_removed:list<string>,status_changed:list<string>,recipes_added:list<string>,recipes_removed:list<string>,search_types:list<string>} */
    private static function diff(UjeebuKnowledge $a, UjeebuKnowledge $b): array
    {
        $sa = $a->siteStatuses();
        $sb = $b->siteStatuses();
        $changed = [];
        foreach ($sb as $d => $st) {
            if (isset($sa[$d]) && $sa[$d] !== $st) {
                $changed[] = "{$d}: {$sa[$d]} -> {$st}";
            }
        }
        $types = array_merge(
            array_diff($b->serpParams()['search_types'], $a->serpParams()['search_types']),
            array_map(fn($t) => "-{$t}", array_diff($a->serpParams()['search_types'], $b->serpParams()['search_types'])),
        );
        return [
            'sites_added' => array_values(array_diff(array_keys($sb), array_keys($sa))),
            'sites_removed' => array_values(array_diff(array_keys($sa), array_keys($sb))),
            'status_changed' => $changed,
            'recipes_added' => array_values(array_diff($b->recipeNames(), $a->recipeNames())),
            'recipes_removed' => array_values(array_diff($a->recipeNames(), $b->recipeNames())),
            'search_types' => array_values($types),
        ];
    }
}
