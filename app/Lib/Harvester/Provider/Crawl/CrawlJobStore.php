<?php
namespace App\Lib\Harvester\Provider\Crawl;

use App\Lib\Harvester\Repository\File\AtomicFile;

/**
 * The crawl job records of a server (CrawlJobRecord), one JSON file each under one directory,
 * written atomically: a pass that stops leaves its job's record, and a later pass of the same
 * search (its owner) finds it by host and what the job reads (the request's fingerprint) and
 * reads on from its cursor. Records past the API's retention (7 days from creation for the records, 72 hours from completion for the contents) are no longer found, and
 * prune() removes them. In memory when no directory is given (tests).
 */
final class CrawlJobStore
{
    /** @var array<string, array<string,mixed>> */
    private array $memory = [];

    public function __construct(private readonly ?string $dir = null) {}

    /** The resumable record of this owner's job reading $request, or null (none, expired, failed or read to its end). */
    public function find(string $owner, CrawlRequest $request, int $now): ?CrawlJobRecord
    {
        $r = $this->load(self::name($owner, $request->host(), $request->fingerprint()));
        return $r !== null && $r->resumable($now) ? $r : null;
    }

    /** The record of a job by its id, whatever its state (null: none). */
    public function byJob(string $jobId): ?CrawlJobRecord
    {
        foreach ($this->names() as $name) {
            $r = $this->load($name);
            if ($r !== null && $r->jobId === $jobId) { return $r; }
        }
        return null;
    }

    public function save(CrawlJobRecord $r): void
    {
        $name = self::name($r->owner, $r->host, $r->fingerprint);
        if ($this->dir === null) { $this->memory[$name] = $r->toArray(); return; }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0777, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Could not create the crawl job directory');
        }
        AtomicFile::writeJson($this->dir . '/' . $name . '.json', $r->toArray());
    }

    /** Remove the records past the retention; returns how many went. */
    public function prune(int $now): int
    {
        $n = 0;
        foreach ($this->names() as $name) {
            $r = $this->load($name);
            if ($r === null || $now < $r->expiresAt()) { continue; }
            if ($this->dir === null) { unset($this->memory[$name]); } else { @unlink($this->dir . '/' . $name . '.json'); }
            $n++;
        }
        return $n;
    }

    /** A record's file name: its owner, host and fingerprint, safe as a file name. */
    private static function name(string $owner, string $host, string $fingerprint): string
    {
        $safe = static fn(string $s): string => (string) preg_replace('/[^a-z0-9._-]+/', '_', strtolower($s));
        return substr($safe($owner), 0, 40) . '--' . substr($safe($host), 0, 80) . '--' . $safe($fingerprint);
    }

    /** @return list<string> */
    private function names(): array
    {
        if ($this->dir === null) { return array_keys($this->memory); }
        return array_map(static fn(string $f): string => basename($f, '.json'), glob($this->dir . '/*.json') ?: []);
    }

    private function load(string $name): ?CrawlJobRecord
    {
        if ($this->dir === null) {
            return isset($this->memory[$name]) ? CrawlJobRecord::fromArray($this->memory[$name]) : null;
        }
        $path = $this->dir . '/' . $name . '.json';
        if (!is_file($path)) { return null; }
        $j = json_decode((string) @file_get_contents($path), true);
        return is_array($j) ? CrawlJobRecord::fromArray($j) : null;
    }
}
