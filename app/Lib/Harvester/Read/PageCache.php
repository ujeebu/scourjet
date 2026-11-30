<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Clock;
use App\Lib\Harvester\Repository\File\AtomicFile;

/**
 * The pages a search has read, kept so a page is never paid for twice: one gzip-compressed file
 * per page and read mode under the dataset's cache directory, written through AtomicFile. The
 * mode is how the page was fetched (`recipe:<name>`, `markdown`, `markdown-full` or
 * `html-text`, plus the fetch options that change the content, e.g. `;js`, `;proxy=…`, and the
 * country the page was read from, `;proxy_country=GB`: PageCountry). Each
 * entry records when it was fetched, the credits paid for it and the read path.
 *
 * Freshness is read from file times, never by opening an entry: an entry's mtime is its fetch
 * time, and a small marker per page (`<page>.at`) carries the latest fetch of any of its modes.
 * An entry is used while it is younger than the freshness (`ttl_days`), and, for a search that
 * exists to find changes (Find more, a scheduled repeat), only when that search fetched it
 * (`notBefore`). A running total of the entries' size (`.size`) is kept, so the directory is
 * scanned only when the size cap (`max_mb`) is passed, or once a day (`.swept`); then the
 * expired entries (older than `ttl_days`) go, and the oldest go first while over the cap. All
 * the searches' caches together (the cache directory's subdirectories) are kept under
 * `max_total_mb` the same way: past it, the oldest entries of any search go first.
 *
 * The per-host notes (`.hosts.json`: the fetch options a host needs, and counts) change under
 * their own lock (`.hosts.json.lock`), owned here: a leaf, taken with no other lock inside it.
 *
 * Cached pages stay on the user's own storage; they are never sent anywhere else.
 */
final class PageCache
{
    /** A short page with one of these is a block, a captcha or an error page: never saved. */
    private const BLOCKED = '/captcha|verify (that )?you are (a )?human|are you a robot|access denied|unusual traffic|request (was )?blocked|attention required|enable (javascript|cookies)|too many requests|forbidden/i';
    /** Pages longer than this (characters) are content, whatever words they hold. */
    private const BLOCKED_MAX_CHARS = 3000;

    /** Seconds between two sweeps of a search's expired entries. */
    private const SWEEP_EVERY = 86400;

    /** @var callable():int */
    private $clock;

    /**
     * @param string $dir the dataset's cache directory (storage/scourjet/cache/<datasetId>)
     * @param ?int $notBefore entries fetched before this unix time are not used (they are still replaced)
     * @param ?int $maxTotalMb most megabytes of all searches' saved pages (the sibling directories
     *                         of $dir); null: no server-wide cap
     */
    public function __construct(
        private readonly string $dir,
        private readonly int $ttlDays = 7,
        private readonly int $maxMb = 200,
        private readonly ?int $notBefore = null,
        ?callable $clock = null,
        private readonly ?int $maxTotalMb = null,
    ) {
        $this->clock = $clock ?? static fn(): int => Clock::now();
    }

    /** True for a body that is no page worth keeping: empty, or a short block/captcha/error page. */
    public static function looksBlocked(string $body): bool
    {
        $text = trim(strip_tags($body));
        return $text === '' || (mb_strlen($text) <= self::BLOCKED_MAX_CHARS && preg_match(self::BLOCKED, $text) === 1);
    }

    /**
     * The fresh entry for a page in a read mode, or null.
     *
     * @return array{url:string, mode:string, body:string, fetched_at:int, credits:int, via:string}|null
     */
    public function get(string $url, string $mode): ?array
    {
        $path = $this->path($url, $mode);
        if (!$this->freshFile($path)) {
            return null;
        }
        $entry = $this->load($path);
        if ($entry === null || !$this->freshAt($entry['fetched_at'])) {
            return null;
        }
        $this->served[0]++;
        $this->served[1] += $entry['credits'];
        return $entry;
    }

    /**
     * The fresh entry of a page saved under another read mode that holds the same answer a read
     * asks for, or null: one fetch of a page per search, never paid again under another name (a
     * detail page the enrichment fetched rendered is the page HTML a later record read asks for).
     * $accepts says which saved modes serve the read; fresh as get() reads it (ttl_days,
     * notBefore), the newest first. A served copy counts as get()'s do.
     *
     * @param callable(string):bool $accepts the saved copy's mode
     * @return array{url:string, mode:string, body:string, fetched_at:int, credits:int, via:string}|null
     */
    public function getAccepted(string $url, callable $accepts): ?array
    {
        $best = null;
        foreach (glob($this->dir . '/' . self::urlKey($url) . '-*.json.gz') ?: [] as $path) {
            if (!$this->freshFile($path)) {
                continue;
            }
            $entry = $this->load($path);
            if ($entry === null || !$this->freshAt($entry['fetched_at']) || !$accepts($entry['mode'])) {
                continue;
            }
            if ($best === null || $entry['fetched_at'] > $best['fetched_at']) {
                $best = $entry;
            }
        }
        if ($best !== null) {
            $this->served[0]++;
            $this->served[1] += $best['credits'];
        }
        return $best;
    }

    /** @var array{0:int, 1:int} entries get() served, and the credits they cost when fetched */
    private array $served = [0, 0];

    /** Reads this cache served from saved copies, and what those pages cost when they were fetched. @return array{reads:int, credits:int} */
    public function served(): array
    {
        return ['reads' => $this->served[0], 'credits' => $this->served[1]];
    }

    /**
     * Every saved copy of a page younger than ttl_days, in any read mode, whether or not this
     * search fetched it (`notBefore` is not applied): for what a copy holds besides the page's
     * data, such as its links. Never fetches anything.
     *
     * @return list<array{url:string, mode:string, body:string, fetched_at:int, credits:int, via:string}>
     */
    public function copiesOf(string $url): array
    {
        $out = [];
        foreach (glob($this->dir . '/' . self::urlKey($url) . '-*.json.gz') ?: [] as $path) {
            $at = @filemtime($path);
            if ($at === false || $at <= ($this->clock)() - $this->ttlDays * 86400) {
                continue;
            }
            $entry = $this->load($path);
            if ($entry !== null) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /**
     * Mean credits of the saved copies whose read mode contains $modePart (e.g. ";js": rendered
     * pages), over at most $max of them; null when none is saved.
     */
    public function meanCredits(string $modePart, int $max = 200): ?float
    {
        $sum = 0;
        $n = 0;
        foreach (array_slice(glob($this->dir . '/*.json.gz') ?: [], 0, $max * 4) as $path) {
            $e = $this->load($path);
            if ($e !== null && str_contains($e['mode'], $modePart) && $e['credits'] > 0) {
                $sum += $e['credits'];
                if (++$n >= $max) {
                    break;
                }
            }
        }
        return $n > 0 ? $sum / $n : null;
    }

    /** True when the page has a fresh entry in any of $modes (any mode when null). File times only. */
    public function has(string $url, ?array $modes = null): bool
    {
        if ($modes === null) {
            return $this->freshFile($this->marker($url));
        }
        foreach ($modes as $m) {
            if ($this->freshFile($this->path($url, (string) $m))) {
                return true;
            }
        }
        return false;
    }

    /** Keep what a read fetched (not a block page); the oldest entries go once over the size cap. */
    public function put(string $url, string $mode, string $body, int $credits, string $via): void
    {
        if (self::looksBlocked($body)) {
            return;
        }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0777, true) && !is_dir($this->dir)) {
            return;
        }
        $now = ($this->clock)();
        $data = gzencode((string) json_encode([
            'url' => $url, 'mode' => $mode, 'fetched_at' => $now, 'credits' => $credits, 'via' => $via, 'body' => $body,
        ], JSON_INVALID_UTF8_SUBSTITUTE));
        if ($data === false) {
            return;
        }
        $path = $this->path($url, $mode);
        $was = is_file($path) ? (int) @filesize($path) : 0;
        $size = $this->size();
        try {
            AtomicFile::write($path, $data);
        } catch (\Throwable) {
            return;   // a cache that can't be written only costs a later re-read
        }
        // A page read live is kept in the offline corpus too, when one is configured (Corpus::active(); a replay keeps nothing).
        \App\Lib\Harvester\Corpus\Corpus::active()?->keepPage($url, $mode, $body, $credits, $now);
        // File times are fetch times: freshness and eviction go by them.
        @touch($path, $now);
        @touch($this->marker($url), $now);
        clearstatcache(true, $path);
        clearstatcache(true, $this->marker($url));
        $total = $size + strlen($data) - $was;
        if ($total > $this->cap() || $this->sweepDue($now)) {
            $total = $this->evict();
            @touch($this->dir . '/.swept', $now);
        }
        $this->writeSize($total);
        if ($this->maxTotalMb !== null) {
            self::capAll(dirname($this->dir), max(0, $this->maxTotalMb) * 1024 * 1024);
        }
    }

    /** The search's expired entries were last swept more than SWEEP_EVERY ago (or never). */
    private function sweepDue(int $now): bool
    {
        $at = @filemtime($this->dir . '/.swept');
        return $at === false || $at <= $now - self::SWEEP_EVERY;
    }

    /**
     * Keep every search's saved pages together under $capBytes: past it, the oldest entries of
     * any search go first. Each search's running total (`.size`) is the measure, recounted for
     * the searches that lost entries.
     */
    private static function capAll(string $root, int $capBytes): void
    {
        $dirs = array_values(array_filter(glob($root . '/*') ?: [], 'is_dir'));
        $total = 0;
        foreach ($dirs as $d) {
            $raw = @file_get_contents($d . '/.size');
            $total += is_string($raw) && ctype_digit(trim($raw)) ? (int) trim($raw) : self::sizeOf($d);
        }
        if ($total <= $capBytes) {
            return;
        }
        $files = [];
        foreach ($dirs as $d) {
            foreach (glob($d . '/*.json.gz') ?: [] as $f) {
                $files[] = [$f, (int) @filemtime($f), (int) @filesize($f), $d];
            }
        }
        usort($files, static fn($a, $b) => [$a[1], $a[0]] <=> [$b[1], $b[0]]);
        $touched = [];
        foreach ($files as [$f, , $size, $d]) {
            if ($total <= $capBytes) {
                break;
            }
            if (self::drop($f)) {
                $total -= $size;
                $touched[$d] = true;
            }
        }
        foreach (array_keys($touched) as $d) {
            try {
                AtomicFile::write($d . '/.size', (string) self::sizeOf((string) $d));
            } catch (\Throwable) {
                // recounted on that search's next put
            }
        }
    }

    /** Remove one entry; its page no longer has every mode it had, so it no longer counts as saved. */
    private static function drop(string $file): bool
    {
        if (!@unlink($file)) {
            return false;
        }
        @unlink(dirname($file) . '/' . explode('-', basename($file), 2)[0] . '.at');
        return true;
    }

    private static function sizeOf(string $dir): int
    {
        $total = 0;
        foreach (glob($dir . '/*.json.gz') ?: [] as $f) {
            $total += (int) @filesize($f);
        }
        return $total;
    }

    /**
     * The fetch options a host turned out to need (`js`, `proxy`: a stronger proxy tier; `html`,
     * `html_record`: its listings, or its detail pages, read from the page HTML), so a
     * later read of it, in this search or the next pass, starts there and looks up the copy
     * saved with them. Kept as long as a page (ttl_days).
     *
     * @return array<string, true>
     */
    public function hostOptions(string $host): array
    {
        $at = (array) (($this->hosts()[$host] ?? [])['at'] ?? []);
        $out = [];
        foreach (['js', 'proxy', 'html', 'html_record', 'blocked'] as $k) {
            if (isset($at[$k]) && is_int($at[$k]) && $at[$k] > ($this->clock)() - $this->ttlDays * 86400) { $out[$k] = true; }
        }
        return $out;
    }

    /** Remember that a host needs these fetch options, or blocked every read (see hostOptions). @param list<string> $options js | proxy | html | html_record | blocked */
    public function rememberHost(string $host, array $options): void
    {
        if ($host === '' || $options === []) {
            return;
        }
        $this->changeHosts(function (array $hosts) use ($host, $options): array {
            foreach ($options as $k) {
                $hosts[$host]['at'][$k] = ($this->clock)();
            }
            return $hosts;
        });
    }

    /** A count kept for a host with the saved pages (e.g. pages a step-up didn't pay off on). */
    public function hostCount(string $host, string $key): int
    {
        return (int) (($this->hosts()[$host] ?? [])['counts'][$key] ?? 0);
    }

    public function bumpHostCount(string $host, string $key): void
    {
        if ($host === '') {
            return;
        }
        $this->changeHosts(static function (array $hosts) use ($host, $key): array {
            $hosts[$host]['counts'][$key] = (int) ($hosts[$host]['counts'][$key] ?? 0) + 1;
            return $hosts;
        });
    }

    /**
     * Change the per-host notes (.hosts.json) under their own lock (.hosts.json.lock), re-read
     * inside it, so two passes writing at once never lose each other's notes. A leaf lock: $fn is
     * pure and nothing else is taken inside it. The notes are hints: a failure only costs a later
     * step-up again, never the read.
     *
     * @param callable(array): array $fn
     */
    private function changeHosts(callable $fn): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0777, true) && !is_dir($this->dir)) {
            return;
        }
        $h = @fopen($this->dir . '/.hosts.json.lock', 'ce');
        if ($h === false || !flock($h, LOCK_EX)) {
            return;
        }
        try {
            AtomicFile::write($this->dir . '/.hosts.json', (string) json_encode($fn($this->hosts())));
        } catch (\Throwable) {
            // as above
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** The per-host notes as they stand (the fetch options learned, with their time, and counts): a pass's start state records them. @return array<string, mixed> */
    public function hostNotes(): array
    {
        return $this->hosts();
    }

    /** @return array<string, array{at: array<string,int>}> */
    private function hosts(): array
    {
        $raw = @file_get_contents($this->dir . '/.hosts.json');
        $hosts = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($hosts) ? $hosts : [];
    }

    /**
     * The retention sweep's part (Service\Retention\RetentionSweep): every saved page of the search's cache $dir read at or
     * before $cutoff (unix time; its file time is its read time) is deleted, with its page's marker, and the running total
     * recounted. Nothing else of the folder is touched (its host notes, its own sweep's stamp). $dryRun: only counted.
     *
     * @return array{files: int, bytes: int} what was deleted (or would be)
     */
    public static function deleteReadBefore(string $dir, int $cutoff, bool $dryRun = false): array
    {
        $out = ['files' => 0, 'bytes' => 0];
        foreach (glob($dir . '/*.json.gz') ?: [] as $f) {
            $at = @filemtime($f);
            if ($at === false || $at > $cutoff) { continue; }
            $size = (int) @filesize($f);
            if ($dryRun || self::drop($f)) { $out['files']++; $out['bytes'] += $size; }
        }
        if (!$dryRun && $out['files'] > 0) {
            try {
                AtomicFile::write($dir . '/.size', (string) self::sizeOf($dir));
            } catch (\Throwable) {
                // recounted on that search's next put
            }
        }
        return $out;
    }

    /** Remove a dataset's cache (Clear rows, Delete). */
    public static function clear(string $dir): void
    {
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($dir);
    }

    /**
     * Drop the expired entries (older than ttl_days), then the oldest until the cache is under
     * its size cap; answers the size left.
     */
    private function evict(): int
    {
        $cap = $this->cap();
        $expired = ($this->clock)() - $this->ttlDays * 86400;
        $files = [];
        $total = 0;
        foreach (glob($this->dir . '/*.json.gz') ?: [] as $f) {
            $size = (int) @filesize($f);
            $at = (int) @filemtime($f);
            if ($at <= $expired && self::drop($f)) {
                continue;
            }
            $total += $size;
            $files[] = [$f, $at, $size];
        }
        usort($files, static fn($a, $b) => [$a[1], $a[0]] <=> [$b[1], $b[0]]);
        foreach ($files as [$f, , $size]) {
            if ($total <= $cap) {
                break;
            }
            if (self::drop($f)) {
                $total -= $size;
            }
        }
        return $total;
    }

    private function cap(): int
    {
        return max(0, $this->maxMb) * 1024 * 1024;
    }

    /** The running total of the entries' size; a missing or unreadable total is recounted. */
    private function size(): int
    {
        $raw = @file_get_contents($this->dir . '/.size');
        if (is_string($raw) && ctype_digit(trim($raw))) {
            return (int) trim($raw);
        }
        return self::sizeOf($this->dir);
    }

    private function writeSize(int $bytes): void
    {
        try {
            AtomicFile::write($this->dir . '/.size', (string) max(0, $bytes));
        } catch (\Throwable) {
            // recounted on the next put
        }
    }

    private function freshFile(string $path): bool
    {
        $at = @filemtime($path);
        return $at !== false && $this->freshAt($at);
    }

    private function freshAt(int $at): bool
    {
        return $at > ($this->clock)() - $this->ttlDays * 86400 && ($this->notBefore === null || $at >= $this->notBefore);
    }

    /** @return array{url:string, mode:string, body:string, fetched_at:int, credits:int, via:string}|null */
    private function load(string $path): ?array
    {
        $raw = is_file($path) ? @file_get_contents($path) : false;
        $json = is_string($raw) ? @gzdecode($raw) : false;
        $e = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($e) || !is_string($e['body'] ?? null)) {
            return null;
        }
        return ['url' => (string) ($e['url'] ?? ''), 'mode' => (string) ($e['mode'] ?? ''), 'body' => $e['body'],
            'fetched_at' => (int) ($e['fetched_at'] ?? 0), 'credits' => (int) ($e['credits'] ?? 0), 'via' => (string) ($e['via'] ?? '')];
    }

    /** One file per page and mode; the page's entries share its key as a prefix. */
    private function path(string $url, string $mode): string
    {
        return $this->dir . '/' . self::urlKey($url) . '-' . substr(sha1($mode), 0, 12) . '.json.gz';
    }

    /** The page's marker: its mtime is the latest fetch of any of its modes. */
    private function marker(string $url): string
    {
        return $this->dir . '/' . self::urlKey($url) . '.at';
    }

    private static function urlKey(string $url): string
    {
        return sha1(trim($url));
    }
}
