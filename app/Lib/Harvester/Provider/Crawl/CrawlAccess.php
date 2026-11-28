<?php
namespace App\Lib\Harvester\Provider\Crawl;

use App\Lib\Clock;
use App\Lib\Harvester\Repository\File\AtomicFile;

/**
 * Whether an account can use crawl jobs, as its own calls showed it. Ujeebu's crawl routes are open
 * to every account (since 24 November 2026), so access is the rule; an account the gateway still
 * refuses (a 403, or a plain 404 on the crawl routes) is noted once, and while that answer is
 * younger than the recheck time no crawl call is sent for the account again (CrawlError NO_ACCESS
 * at once). Any answer from the crawl routes notes access.
 *
 *     {account: {access: bool, status: int, route: string, at: unix seconds}}
 *
 * `account` is the caller's label for whose key it is (the hosted workspace, `default`
 * self-hosted), never the key. In memory when no file is given (tests).
 */
final class CrawlAccess
{
    /** @var array<string, array<string,mixed>> */
    private array $memory = [];
    /** @var callable():int */
    private $clock;

    public function __construct(private readonly ?string $file = null, private readonly int $recheckDays = 30, ?callable $clock = null)
    {
        $this->clock = $clock ?? static fn(): int => Clock::now();
    }

    /** true: the account reached the crawl routes; false: it was refused, within the recheck time; null: not known. */
    public function known(string $account): ?bool
    {
        $r = $this->all()[$account] ?? null;
        if (!is_array($r)) { return null; }
        if (!empty($r['access'])) { return true; }
        return ($this->clock)() - (int) ($r['at'] ?? 0) < $this->recheckDays * 86400 ? false : null;
    }

    /** @return ?array{access: bool, status: int, route: string, at: int} */
    public function record(string $account): ?array
    {
        $r = $this->all()[$account] ?? null;
        return is_array($r) ? $r : null;
    }

    public function noteNoAccess(string $account, int $status, string $route): void
    {
        $this->change($account, ['access' => false, 'status' => $status, 'route' => $route, 'at' => ($this->clock)()]);
    }

    public function noteAccess(string $account): void
    {
        if ($this->known($account) === true) { return; }
        $this->change($account, ['access' => true, 'status' => 200, 'route' => '', 'at' => ($this->clock)()]);
    }

    /** @return array<string, array<string,mixed>> */
    private function all(): array
    {
        if ($this->file === null) { return $this->memory; }
        $j = is_file($this->file) ? json_decode((string) @file_get_contents($this->file), true) : null;
        return is_array($j) ? $j : [];
    }

    /** @param array<string,mixed> $entry */
    private function change(string $account, array $entry): void
    {
        if ($this->file === null) { $this->memory[$account] = $entry; return; }
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) { return; }
        $lock = fopen($this->file . '.lock', 'c');
        if ($lock === false) { return; }
        try {
            flock($lock, LOCK_EX);
            $all = $this->all();
            $all[$account] = $entry;
            AtomicFile::writeJson($this->file, $all);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
