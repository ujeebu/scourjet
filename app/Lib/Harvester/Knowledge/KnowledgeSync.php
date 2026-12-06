<?php
namespace App\Lib\Harvester\Knowledge;

use App\Lib\Clock;
use App\Lib\Harvester\Http\HttpTransport;
use App\Lib\Harvester\Repository\File\AtomicFile;

/**
 * Fetches Ujeebu's feeds into a new versioned copy under <storage>/versions/<id>, then switches
 * <storage>/current to it. A feed that fails validation never replaces a good copy. Only the newest
 * KEEP copies are kept.
 *
 * Which feeds (Ujeebu, Dec 6 2026): Ujeebu serves its recipe URL patterns and search templates (url_pattern, search
 * url_template / pagination / host_var) to its own servers through INTERNAL_FEEDS, so it can take them out of the public
 * sites.json and recipes.json without breaking the hosted edition (today the public feeds still carry them, for
 * self-hosted installs). An install holding the shared secret UJEEBU_RECIPES_FEED_SECRET (the hosted edition) reads
 * INTERNAL_FEEDS, sending the secret as Authorization: Bearer (never in a URL, a log line or the copy's meta.json). With
 * the secret set, a refused or pattern-less internal feed fails the sync (the previous copy stays): it never falls back
 * to the public feeds. Without it the public feeds are read (no credentials).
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
    /** Ujeebu's feeds with the URL data (url_pattern, search url_template / pagination / host_var), for UJEEBU_RECIPES_FEED_SECRET holders. */
    public const INTERNAL_FEEDS = [
        'sites' => 'https://ujeebu.com/scrape/sites.internal.json',
        'recipes' => 'https://ujeebu.com/scrape/recipes.internal.json',
        'swagger' => 'https://ujeebu.com/swagger.json',
    ];
    /** The environment variable holding the internal feeds' shared secret (the same value as Ujeebu's RECIPES_FEED_SECRET). */
    public const SECRET_ENV = 'UJEEBU_RECIPES_FEED_SECRET';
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
            ? ['ok' => true, 'line' => "knowledge synced: {$sync['version']} (" . (self::secret() !== '' ? 'internal' : 'public') . ' feeds)']
            : ['ok' => false, 'line' => "knowledge sync failed (previous copy kept): {$sync['error']}"];
    }

    /**
     * @return array{ok:bool,version:string,changes:array{sites_added:list<string>,sites_removed:list<string>,status_changed:list<string>,recipes_added:list<string>,recipes_removed:list<string>,search_types:list<string>},error:?string}
     */
    public static function run(string $storageDir, HttpTransport $http, ?string $bundleDir = null, ?string $secret = null): array
    {
        $secret ??= self::secret();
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
            return self::runLocked($storageDir, $http, $bundleDir, $secret);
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
    private static function runLocked(string $storageDir, HttpTransport $http, ?string $bundleDir, string $secret): array
    {
        $bundleDir ??= dirname(__DIR__, 3) . '/Config/knowledge/ujeebu';
        $empty = ['sites_added' => [], 'sites_removed' => [], 'status_changed' => [], 'recipes_added' => [], 'recipes_removed' => [], 'search_types' => []];
        try {
            $feeds = self::fetch($http, $secret);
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
            self::writeCopy($dir, $feeds, $id, self::feeds($secret));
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
    public static function writeBundle(string $bundleDir, HttpTransport $http, ?string $secret = null): string
    {
        $secret ??= self::secret();
        $feeds = self::fetch($http, $secret);
        $id = 'bundle-' . gmdate('Y-m-d', Clock::now());
        self::writeCopy(rtrim($bundleDir, '/'), $feeds, $id, self::feeds($secret));
        return $id;
    }

    /** The internal feeds' secret from the environment ('' when unset or too short to be one). */
    public static function secret(): string
    {
        $v = trim((string) getenv(self::SECRET_ENV));
        return strlen($v) >= 32 ? $v : '';
    }

    /** The feed URLs read with $secret: the internal ones with a secret, else the public ones. @return array<string,string> */
    public static function feeds(string $secret): array
    {
        return $secret !== '' ? self::INTERNAL_FEEDS : self::FEEDS;
    }

    /** @return array{sites:array,recipes:array,swagger:array} decoded, validated feeds */
    private static function fetch(HttpTransport $http, string $secret = ''): array
    {
        $raw = [];
        foreach (self::feeds($secret) as $key => $url) {
            $headers = ['Accept' => 'application/json'];
            if ($secret !== '' && $url !== self::FEEDS[$key]) {
                $headers['Authorization'] = 'Bearer ' . $secret;   // only to Ujeebu's internal feeds, never a public URL
            }
            try {
                $res = $http->get($url, $headers);
            } catch (\Throwable $e) {
                throw new \RuntimeException("{$key} feed unreachable: " . $e->getMessage(), 0, $e);
            }
            if (!$res->ok()) {
                $why = $secret !== '' && in_array($res->status, [401, 404], true) ? ' (internal feed: check ' . self::SECRET_ENV . ' against Ujeebu\'s RECIPES_FEED_SECRET)' : '';
                throw new \RuntimeException("{$key} feed answered HTTP {$res->status}{$why}");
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
        if ($secret !== '' && !array_filter($raw['recipes']['recipes'], fn($r) => is_array($r) && !empty($r['url_pattern']))) {
            throw new \RuntimeException('internal recipes feed has no url_pattern (a public copy?): previous copy kept');
        }
        if (UjeebuKnowledge::serpFrom($raw['swagger'])['search_types'] === []) {
            throw new \RuntimeException('swagger feed has no /serp search_type');
        }
        return $raw;
    }

    /** @param array{sites:array,recipes:array,swagger:array} $feeds @param array<string,string> $sources the feed URLs (never a secret) */
    private static function writeCopy(string $dir, array $feeds, string $id, array $sources): void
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
            'sources' => $sources,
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
