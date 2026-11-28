<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\NonSourceHosts;

/**
 * Which hosts discovery may read this pass: not a drained host, not a social or aggregator host
 * (or one the job excludes), not one the site guides mark blocked or login-walled, not one that
 * yielded nothing earlier in the pass, and not one paused after a failed read or a read that
 * needed the spent LLM budget. Also the request settings a host's guide asks for.
 */
final class SourceHosts
{
    /** @var list<string> hostnames already drained — never re-extracted (no paying to re-walk them) */
    private array $drained = [];
    /** @var list<string> domain suffixes never extracted (NonSourceHosts + job exclude_hosts) */
    private array $excludeSuffixes;
    /** Site guides: access policy per host. */
    private ?UjeebuKnowledge $knowledge = null;
    /** @var array<string,true> domains skipped this pass because the site guides say they block scraping */
    private array $skipped = [];
    /** @var array<string,int> host => rows produced this pass (the dead-source heuristic) */
    private array $hostRows = [];
    /** @var array<string,bool> hosts that yielded nothing this pass */
    private array $dead = [];
    /** @var array<string,true> hosts paused for the rest of the pass */
    private array $paused = [];
    /** @var callable(array{stage:string,message:string,url:string}):void */
    private $notice;

    /** @param callable(array{stage:string,message:string,url:string}):void $notice where the first skip of a host is said */
    public function __construct(callable $notice)
    {
        $this->notice = $notice;
        $this->excludeSuffixes = NonSourceHosts::all();
    }

    /** @param list<string> $hosts bare hostnames, e.g. ['www.directory.example'] */
    public function drained(array $hosts): void { $this->drained = $hosts; }

    /** Add job-configured domain suffixes to the built-in social/aggregator blocklist. @param list<string> $suffixes */
    public function exclude(array $suffixes): void
    {
        $this->excludeSuffixes = array_values(array_unique(array_merge(
            NonSourceHosts::all(),
            array_map(static fn($s) => ltrim(strtolower((string) $s), '.'), $suffixes),
        )));
    }

    /** @var list<string> never-source hosts the search itself names (a search about one of them reads it) */
    private array $named = [];

    /**
     * A host that is never a source (a social or video platform) is one for a search whose own
     * words name it: its domain's name ("videos" for videos.example) is a word of $text (the
     * objective, what one row is).
     */
    public function allowNamedIn(string $text): void
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $this->named = array_values(array_filter(NonSourceHosts::all(), static function (string $h) use ($words): bool {
            $label = explode('.', $h)[0];
            return mb_strlen($label) >= 3 && in_array($label, $words, true);
        }));
    }

    public function useKnowledge(?UjeebuKnowledge $knowledge): void { $this->knowledge = $knowledge; }

    /** @var array<string,string> hosts not read at all this pass, beyond the site guides (hosted: host => blocked | login_wall) */
    private array $unreachable = [];

    /**
     * More hosts that are off limits for this pass, treated exactly like a host the site guides
     * mark blocked or login-walled (hosted: the hosts Ujeebu's checks cannot reach).
     * @param array<string,string> $hosts host => blocked | login_wall
     */
    public function skipUnreachable(array $hosts): void { $this->unreachable = $hosts; }

    /** The listed host the URL is on (itself or a parent domain), or null. */
    private function unreachableHost(string $url): ?string
    {
        return \App\Lib\Harvester\Discovery\ListedHosts::match($this->unreachable, $url);
    }

    /** @return list<string> domains skipped as blocked for scraping (blocked or login wall), in order seen */
    public function skipped(): array { return array_keys($this->skipped); }

    /**
     * True when the site guide says the host is blocked or behind a login wall. The first time a
     * host is met this pass, a notice "skipped <host>: blocked for scraping" makes the skip visible.
     */
    public function offLimits(string $url): bool
    {
        $site = $this->knowledge?->site($url);
        $domain = $site !== null && $site->isOffLimits() ? $site->domain : $this->unreachableHost($url);
        if ($domain === null) {
            return false;
        }
        if (!isset($this->skipped[$domain])) {
            $this->skipped[$domain] = true;
            ($this->notice)(['stage' => 'skipped', 'url' => $url, 'message' => "skipped {$domain}: blocked for scraping"]);
        }
        return true;
    }

    /** True when the site guides mark the URL's host blocked or login-walled (no notice; see offLimits). */
    public function isOffLimits(string $url): bool
    {
        return (bool) $this->knowledge?->site($url)?->isOffLimits() || $this->unreachableHost($url) !== null;
    }

    /** @return array<string,mixed> read hints for the host's access policy (request settings from its guide) */
    public function accessHints(string $url): array
    {
        $settings = $this->knowledge?->site($url)?->accessSettings() ?? [];
        return $settings === [] ? [] : ['settings' => $settings];
    }

    /** True when the URL's host is (a subdomain of) a blocklisted domain. */
    public function isBlocked(string $url): bool
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        if ($host === '') {
            return false;
        }
        foreach ($this->excludeSuffixes as $suffix) {
            if (in_array($suffix, $this->named, true)) { continue; }   // the search is about that platform
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return true;
            }
        }
        return false;
    }

    /** True when the URL's host was drained earlier. */
    public function isExhausted(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) && in_array($host, $this->drained, true);
    }

    /**
     * Dead-source heuristic (per pass): once a host has been walked and produced NO rows, its
     * remaining URLs are skipped this pass. Catches bot-walled or timing-out sources that would
     * otherwise be re-fetched once per query. A host that has produced rows is never marked dead;
     * the set starts empty each pass (a wall may recover later).
     */
    public function noteYield(string $url, int $produced): void
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        if ($host === '') {
            return;
        }
        if ($produced > 0) {
            $this->hostRows[$host] = ($this->hostRows[$host] ?? 0) + $produced;
            return;
        }
        if (($this->hostRows[$host] ?? 0) === 0) {
            $this->dead[$host] = true;
        }
    }

    /** True when the URL's host gave rows earlier this pass (see noteYield). */
    public function produced(string $url): bool
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        return $host !== '' && ($this->hostRows[$host] ?? 0) > 0;
    }

    /** True when the URL's host produced nothing earlier this pass (see noteYield). */
    public function isDead(string $url): bool
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        return $host !== '' && isset($this->dead[$host]);
    }

    /** A read on the host failed, or needed the spent LLM budget: it waits for the next pass. */
    public function pause(string $host): void
    {
        $this->paused[$host] = true;
    }

    /** True when the host's cursors wait for the next pass (it yielded nothing, or it is paused). */
    public function isPaused(string $host): bool
    {
        $host = strtolower($host);
        return $host !== '' && (isset($this->dead[$host]) || isset($this->paused[$host]));
    }

    /** True when a link to the URL is no source to follow: drained, blocklisted or dead this pass. */
    public function notASource(string $url): bool
    {
        return $this->isExhausted($url) || $this->isBlocked($url) || $this->isDead($url);
    }
}
