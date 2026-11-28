<?php
namespace App\Test\Timing;

use App\Lib\Harvester\Timing\PassTimings;
use PHPUnit\Framework\TestCase;

/**
 * Where a pass's time went (bin/pass-timings.php): from its recording's call timings (measured), or, for a recording made
 * before them, rebuilt from the whole-second stamps of its lines and saved pages (estimated); per pass, the time in page
 * reads, AI, SERP and crawl calls, the waits for a turn, the overlap, the rest, the longest calls; and each call's latency,
 * for the latency fake (book()).
 */
final class PassTimingsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \App\Test\Production\TempDir::make('sj_passtimings_');
    }

    protected function tearDown(): void
    {
        \App\Test\Production\TempDir::remove($this->dir, 'sj_passtimings_');
    }

    private function pass(string $id, string $ds, int $cycle, string $from, string $to, string $stop = 'deadline'): void
    {
        @mkdir("$this->dir/runs", 0775, true);
        file_put_contents("$this->dir/runs/$id.json", json_encode(['id' => $id, 'datasetId' => $ds, 'cycle' => $cycle, 'startedAt' => $from, 'finishedAt' => $to,
            'summary' => ['stopReason' => $stop]]));
    }

    /** @param list<array<string, mixed>> $lines */
    private function recording(string $ds, string $run, array $lines): void
    {
        @mkdir("$this->dir/llm-log/$ds", 0775, true);
        $gz = '';
        foreach ($lines as $i => $l) { $gz .= gzencode(json_encode(['seq' => $i + 1] + $l) . "\n"); }
        file_put_contents("$this->dir/llm-log/$ds/$run.jsonl.gz", $gz);
    }

    private function saved(string $ds, string $url, string $mode, int $at): void
    {
        @mkdir("$this->dir/cache/$ds", 0775, true);
        file_put_contents("$this->dir/cache/$ds/" . sha1($url . $mode) . '.json.gz', gzencode(json_encode(['url' => $url, 'mode' => $mode, 'fetched_at' => $at, 'credits' => 5, 'body' => 'x'])));
    }

    private static function t(float $start, float $ms, float $wait = 0.0, array $waits = []): array
    {
        return ['start' => $start, 'ms' => $ms, 'wait_ms' => $wait] + ($waits !== [] ? ['waits' => $waits] : []) + ['sends' => 1, 'bytes' => 10, 'outcome' => '200'];
    }

    public function test_a_measured_pass_is_split_by_kind_with_its_waits_overlap_and_longest_calls(): void
    {
        $this->pass('p1', 'ds1', 1, '2026-11-25T10:00:00Z', '2026-11-25T10:00:30Z', 'target_rows');
        $s = 1795600800.0;   // 2026-11-25T10:00:00Z
        $this->recording('ds1', 'p1', [
            ['type' => 'state', 'state' => [], 'at' => '2026-11-25T10:00:00Z'],
            ['type' => 'search', 'key' => 'k1', 'provider' => 'ujeebu-prod', 'path' => '/serp', 'params' => ['search' => 'x'], 't' => self::t($s + 1, 4000, 1000, ['pace' => 1000])],
            ['type' => 'search', 'key' => 'k2', 'provider' => 'ujeebu-prod', 'path' => '/serp/resolve', 't' => self::t($s + 5, 500)],
            // Two reads side by side: 10-16 and 11-19.
            ['type' => 'read', 'call' => 'c1', 'path' => '/scrape', 'url' => 'https://a.test/1', 't' => self::t($s + 10, 6000)],
            ['type' => 'read', 'call' => 'c2', 'path' => '/scrape', 'url' => 'https://a.test/2', 't' => self::t($s + 10, 9000, 1000, ['target' => 1000])],
            ['type' => 'page', 'key' => 'k3', 'provider' => 'ujeebu-prod', 'path' => '/markdown', 'params' => ['url' => 'https://b.test/'], 't' => self::t($s + 19, 3000) + ['outcome' => '403']],
            ['type' => 'llm', 'key' => 'k4', 'purpose' => 'extract', 'answer' => ['usage' => ['out' => 400]], 't' => ['start' => $s + 22, 'ms' => 5000, 'wait_ms' => 0, 'bytes' => 9, 'outcome' => 'ok']],
            ['type' => 'search', 'key' => 'k5', 'provider' => 'crawl', 'path' => '/crawl', 't' => self::t($s + 27.5, 500)],
        ]);
        $r = PassTimings::ofStorage($this->dir);
        $p = $r['passes'][0];
        $this->assertSame('measured', $p['how']);
        $this->assertSame(30.0, $p['wall']);
        $this->assertEqualsWithDelta(14.0, $p['kinds']['read']['seconds'], 1e-6, 'the two reads: 6 + 8 s of service (their 1 s wait apart)');
        $this->assertSame(2, $p['kinds']['read']['calls']);
        $this->assertEqualsWithDelta(3.0, $p['kinds']['read_failed']['seconds'], 1e-6);
        $this->assertEqualsWithDelta(5.0, $p['kinds']['ai']['seconds'], 1e-6);
        $this->assertEqualsWithDelta(3.0, $p['kinds']['serp']['seconds'], 1e-6, '4 s asked, 1 s of it waiting its turn');
        $this->assertEqualsWithDelta(0.5, $p['kinds']['resolve']['seconds'], 1e-6);
        $this->assertEqualsWithDelta(0.5, $p['kinds']['crawl']['seconds'], 1e-6);
        $this->assertEqualsWithDelta(1.0, $p['waits']['pace'], 1e-6);
        $this->assertEqualsWithDelta(1.0, $p['waits']['target'], 1e-6);
        // Busy: 1-5, 5-5.5, 10-19, 19-22, 22-27, 27.5-28 = 4 + 0.5 + 9 + 3 + 5 + 0.5 = 22 s; the calls add to 28 s: 6 s side by side.
        $this->assertEqualsWithDelta(22.0, $p['busy'], 1e-6);
        $this->assertEqualsWithDelta(6.0, $p['overlap'], 1e-6);
        $this->assertEqualsWithDelta(8.0, $p['other'], 1e-6, 'the pass less its busy time: PHP and what no call recorded');
        $this->assertSame('read', $p['longest'][0]['kind']);
        $this->assertEqualsWithDelta(9.0, $p['longest'][0]['seconds'], 1e-6);
        $this->assertSame('a.test', $p['longest'][0]['host']);
        $this->assertCount(7, $r['calls']);
    }

    public function test_a_recording_without_timings_is_rebuilt_from_its_stamps(): void
    {
        $this->pass('p2', 'ds2', 1, '2026-11-25T10:00:00Z', '2026-11-25T10:00:40Z');
        $this->recording('ds2', 'p2', [
            ['type' => 'state', 'state' => [], 'at' => '2026-11-25T10:00:00Z'],
            // A search stamped at its start (2 s), then another (6 s): the first took 4 s.
            ['type' => 'search', 'key' => 's1', 'provider' => 'ujeebu-prod', 'path' => '/serp', 'at' => '2026-11-25T10:00:02Z'],
            ['type' => 'search', 'key' => 's2', 'provider' => 'ujeebu-prod', 'path' => '/serp', 'at' => '2026-11-25T10:00:06Z'],
            // An AI call stamped at its end (12 s), 384 output tokens: its model says 2.1 s; the search before it gets the rest (3.9 s).
            ['type' => 'llm', 'key' => 'a1', 'purpose' => 'extract', 'answer' => ['usage' => ['out' => 384]], 'at' => '2026-11-25T10:00:12Z'],
            // A failed read stamped at its start (20 s), then nothing recorded until the pass ends: it took the rest... until a saved page at 30 s.
            ['type' => 'page', 'key' => 'f1', 'provider' => 'ujeebu-prod', 'path' => '/scrape', 'params' => ['url' => 'https://jobs.test/x'], 'at' => '2026-11-25T10:00:20Z'],
        ]);
        // A saved page at 16 s (ended there, after the AI call ended at 12: it took 4 s), one at 30 s (after the failed read started).
        $this->saved('ds2', 'https://a.test/p', 'markdown-full', 1795600816);
        $this->saved('ds2', 'https://jobs.test/x', 'html-text;js=1', 1795600830);
        $r = PassTimings::ofStorage($this->dir);
        $p = $r['passes'][0];
        $this->assertSame('estimated', $p['how']);
        $byKey = [];
        foreach ($r['calls'] as $c) { $byKey[($c['key'] ?? '') !== '' ? $c['key'] : $c['url']] = $c; }
        $this->assertEqualsWithDelta(4.0, $byKey['s1']['end'] - $byKey['s1']['start'], 1e-6);
        $this->assertEqualsWithDelta(2.1, $byKey['a1']['end'] - $byKey['a1']['start'], 1e-6);
        $this->assertEqualsWithDelta(3.9, $byKey['s2']['end'] - $byKey['s2']['start'], 1e-6);
        $this->assertEqualsWithDelta(4.0, $byKey['https://a.test/p']['end'] - $byKey['https://a.test/p']['start'], 1e-6);
        $this->assertSame('/markdown', $byKey['https://a.test/p']['path']);
        $failed = $byKey['f1']['end'] - $byKey['f1']['start'];
        $read = $byKey['https://jobs.test/x']['end'] - $byKey['https://jobs.test/x']['start'];
        $this->assertEqualsWithDelta(10.0, $failed + $read, 1e-6, 'the 10 s between them split between the two');
        $this->assertGreaterThan(0.0, $failed);
        $this->assertGreaterThan(0.0, $read);
        $this->assertEqualsWithDelta(0.0, $p['overlap'], 1e-6, 'one call after another');
        // Busy: 2-12 (search, search, AI) + 12-16 (read) + 20-30 (failed read, read) = 24 s; other 16 s (0-2, 16-20, 30-40).
        $this->assertEqualsWithDelta(24.0, $p['busy'], 1e-6);
        $this->assertEqualsWithDelta(16.0, $p['other'], 1e-6);
    }

    public function test_the_book_gives_each_calls_latency_by_its_request_and_each_saved_read_by_its_page(): void
    {
        $this->pass('p3', 'ds3', 1, '2026-11-25T10:00:00Z', '2026-11-25T10:00:20Z');
        $s = 1795600800.0;
        $this->recording('ds3', 'p3', [
            ['type' => 'search', 'key' => 'k1', 'provider' => 'ujeebu-prod', 'path' => '/serp', 't' => self::t($s + 1, 4000, 1000)],
            ['type' => 'read', 'call' => 'c1', 'path' => '/markdown', 'url' => 'https://a.test/1', 't' => self::t($s + 6, 6000)],
            ['type' => 'read', 'call' => 'c2', 'path' => '/markdown', 'url' => 'https://a.test/1', 't' => self::t($s + 12, 2000)],
            ['type' => 'llm', 'key' => 'k4', 'purpose' => 'judge', 'answer' => ['usage' => ['out' => 10]], 't' => ['start' => $s + 15, 'ms' => 1500, 'wait_ms' => 0, 'bytes' => 9, 'outcome' => 'ok']],
        ]);
        $book = PassTimings::book(PassTimings::ofStorage($this->dir)['calls']);
        $this->assertSame([3.0], $book['calls']['k1'], 'its service time: what it took less its wait for a turn');
        $this->assertSame([1.5], $book['calls']['k4']);
        $this->assertSame([6.0, 2.0], $book['reads']['/markdown https://a.test/1'], 'each read of the page, in order');
        $this->assertSame([6.0], $book['calls']['c1'], 'a saved read is booked by its request too');
        $this->assertSame([2.0], $book['calls']['c2']);
        $this->assertEqualsWithDelta(4.0, $book['typical']['read'], 1e-6, 'the median of its kind, for a call the book does not hold');
        $this->assertSame(1, $book['version']);
    }
}
