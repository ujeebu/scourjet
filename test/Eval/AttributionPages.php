<?php
namespace App\Test\Eval;

use App\Lib\Harvester\{CostMeter, HarvesterConfig};
use App\Lib\Harvester\Http\{CurlHttpTransport, RetryingTransport};
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Provider\{ProviderCatalog, UjeebuProvider};
use App\Lib\Harvester\Read\PageCache;
use App\Lib\Settings\SettingsStore;

/**
 * The pages the attribution evaluation judges values on: a dataset's own saved copies (its
 * PageCache), else a copy kept for the evaluation under storage/benchmarks/attribution-pages/
 * (one file per page, named by the first 16 hex digits of the url's md5). Pages a dataset never
 * saved can be fetched there once through the app's Ujeebu provider (fetch()), within a credit
 * cap; nothing is ever written to storage/scourjet.
 *
 * A body of MIN_BYTES or fewer is no page (an error, a block, an empty shell) and is not used.
 */
final class AttributionPages
{
    public const MIN_BYTES = 2000;
    /** The most credits one fetch may cost, for the cap check. */
    private const FETCH_COST = 30;

    /** @var array<string, list<string>> */
    private array $memo = [];

    public function __construct(private readonly string $dir, private readonly ?PageCache $cache = null)
    {
        if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
    }

    public static function path(string $dir, string $url): string
    {
        return rtrim($dir, '/') . '/' . substr(md5($url), 0, 16) . '.html';
    }

    /** @return list<string> the page's bodies (saved copies first) */
    public function copies(string $url): array
    {
        if (isset($this->memo[$url])) { return $this->memo[$url]; }
        if (count($this->memo) > 256) { $this->memo = []; }
        $out = [];
        foreach ($this->cache?->copiesOf($url) ?? [] as $c) {
            if (is_string($c['body'] ?? null) && strlen($c['body']) > self::MIN_BYTES) { $out[] = $c['body']; }
        }
        if ($out === []) {
            $f = self::path($this->dir, $url);
            $b = is_file($f) ? (string) file_get_contents($f) : '';
            if (strlen($b) > self::MIN_BYTES) { $out[] = $b; }
        }
        return $this->memo[$url] = $out;
    }

    /**
     * Fetch the pages of $urls that have no copy yet, through $ujeebu, until $cap credits are
     * spent (on $meter). A page that cannot be fetched is skipped.
     *
     * @param list<string> $urls
     * @return array{fetched:int, failed:int, skipped:int, credits:int}
     */
    public function fetch(array $urls, UjeebuProvider $ujeebu, CostMeter $meter, int $cap): array
    {
        $out = ['fetched' => 0, 'failed' => 0, 'skipped' => 0, 'credits' => 0];
        foreach ($urls as $url) {
            if ($this->copies($url) !== [] || is_file(self::path($this->dir, $url))) { continue; }
            if ($meter->total() + self::FETCH_COST > $cap) { $out['skipped']++; continue; }
            try {
                $body = $ujeebu->fetch($url);
                file_put_contents(self::path($this->dir, $url), $body);
                unset($this->memo[$url]);
                $out['fetched']++;
            } catch (\Throwable) {
                file_put_contents(self::path($this->dir, $url), '');   // tried: not fetched again
                $out['failed']++;
            }
        }
        $out['credits'] = $meter->total();
        return $out;
    }

    /**
     * The app's Ujeebu production instance (app/Config/providers.yml), metered on $meter, with the
     * key saved in Settings (read only) or the environment. The key is never printed or written.
     */
    public static function ujeebu(string $root, CostMeter $meter): UjeebuProvider
    {
        $inst = ProviderCatalog::fromFile("$root/app/Config/providers.yml")->instance('ujeebu-prod');
        $settings = is_file("$root/storage/scourjet/settings/default.json") ? (array) (new SettingsStore("$root/storage/scourjet"))->get('default') : [];
        $key = trim((string) ($settings['providers']['ujeebu'] ?? '')) ?: (string) (getenv($inst->keyEnv) ?: '');
        if ($key === '') { throw new \RuntimeException("No Ujeebu key: set it in Settings or {$inst->keyEnv}"); }
        $h = HarvesterConfig::fromFile("$root/app/Config/harvester.yml")->http();
        $http = new RetryingTransport(
            new CurlHttpTransport(max(60, (int) $h['timeout']), 12, ['/serp' => (int) $h['serp_timeout']], ['/scrape' => 100]),
            null, 2, 0.25, null, null, (float) $h['rate_limit_cooldown'],
        );
        return new UjeebuProvider($http, $meter, $inst->name, (string) $inst->baseUri, 'ApiKey', $key, $inst->costRate, UjeebuKnowledge::installed());
    }
}
