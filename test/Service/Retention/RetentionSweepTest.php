<?php
namespace App\Test\Service\Retention;

use App\Lib\Harvester\Read\PageRetention;
use App\Lib\Harvester\Service\Retention\RetentionSweep;
use App\Lib\Share\ShareStore;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The daily retention sweep on fixture files with a fake clock (Sunday 29 November 2026, 12:00 UTC): saved pages go 30 days
 * after they were read in a search that never runs again, AI recordings past 90 days, share copies once their link expired
 * (or was revoked), what a deleted search left, runs' worker logs past 8 weeks, and the copies Start over kept past 30
 * days; the rest stays. Once a day, a dry run deletes nothing, and the log line
 * says counts and bytes only.
 */
final class RetentionSweepTest extends TestCase
{
    private const DAY = 86400;
    private const A = 'aaaa1111aaaa1111';
    private const B = 'bbbb2222bbbb2222';

    private string $dir;
    private int $now;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_retain_');
        $this->now = gmmktime(12, 0, 0, 11, 29, 2026);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_retain_');
    }

    private function sweep(bool $hosted = false, ?int $at = null): RetentionSweep
    {
        $at ??= $this->now;
        return new RetentionSweep($this->dir, new PageRetention(7, 30, $hosted), 90, static fn(): int => $at);
    }

    /** A file of $bytes bytes, its time $daysAgo days before now. */
    private function file(string $rel, int $bytes, float $daysAgo = 0.0): string
    {
        $path = $this->dir . '/' . $rel;
        if (!is_dir(dirname($path))) { mkdir(dirname($path), 0777, true); }
        file_put_contents($path, str_repeat('x', $bytes));
        touch($path, (int) round($this->now - $daysAgo * self::DAY));
        return $path;
    }

    /** A search's record, with its Limits. @param array<string, mixed> $budget */
    private function search(string $id, array $budget = []): void
    {
        @mkdir($this->dir . '/datasets', 0777, true);
        file_put_contents($this->dir . "/datasets/$id.json", json_encode(['id' => $id, 'workspaceId' => 'default', 'name' => 'Search ' . $id,
            'templateKey' => 'custom', 'objective' => '', 'schema' => [], 'sources' => [], 'providers' => [], 'budget' => $budget,
            'dedupKey' => [], 'output' => [], 'status' => 'complete', 'stats' => [], 'schedule' => []]));
    }

    private static function page(string $n): string
    {
        return str_repeat($n, 40) . '-abcdefabcdef.json.gz';
    }

    public function test_pages_go_30_days_after_they_were_read_in_a_search_that_never_runs_again(): void
    {
        $this->search(self::A);
        $young = $this->file('cache/' . self::A . '/' . self::page('1'), 1000, 29);
        $old = $this->file('cache/' . self::A . '/' . self::page('2'), 3000, 31);
        $marker = $this->file('cache/' . self::A . '/' . str_repeat('2', 40) . '.at', 0, 31);
        $hosts = $this->file('cache/' . self::A . '/.hosts.json', 50, 31);
        $this->file('cache/' . self::A . '/.size', 4, 1);

        $r = $this->sweep()->run();
        $this->assertSame(['searches' => 1, 'files' => 1, 'bytes' => 3000], $r['pages']);
        $this->assertFileExists($young, 'read 29 days ago: a day left');
        $this->assertFileDoesNotExist($old, 'read 31 days ago: deleted, though the search never ran again');
        $this->assertFileDoesNotExist($marker, 'its page marker with it');
        $this->assertFileExists($hosts, 'the folder\'s notes stay with the search');
        $this->assertSame('1000', file_get_contents($this->dir . '/cache/' . self::A . '/.size'), 'the running total recounted');

        // A day later the other one is 30 days old: it goes too.
        $this->assertSame(1, $this->sweep(false, $this->now + self::DAY)->run()['pages']['files']);
        $this->assertFileDoesNotExist($young);
    }

    public function test_hosted_pages_go_at_30_days_whatever_the_search_reuses_and_self_hosted_keeps_a_longer_reuse(): void
    {
        $this->search(self::A, ['cache_ttl_days' => 90]);
        $page = $this->file('cache/' . self::A . '/' . self::page('3'), 700, 45);
        $this->assertSame(0, $this->sweep(false)->run()['pages']['files'], 'self-hosted: kept while its own Limits reuse it (90 days)');
        $this->assertFileExists($page);
        $this->assertSame(1, $this->sweep(true)->run()['pages']['files'], 'hosted: reuse is capped at the delete window');
        $this->assertFileDoesNotExist($page);
    }

    public function test_recordings_go_past_90_days_every_day_whether_or_not_a_run_starts(): void
    {
        $this->search(self::A);
        $this->search(self::B);
        $kept = $this->file('llm-log/' . self::A . '/run1.jsonl.gz', 500, 89);
        $gone = $this->file('llm-log/' . self::A . '/run0.jsonl.gz', 800, 91);
        $alone = $this->file('llm-log/' . self::B . '/run9.jsonl.gz', 200, 120);   // a search whose only recording is old: its folder goes too

        $r = $this->sweep()->run();
        $this->assertSame(['files' => 2, 'bytes' => 1000], $r['recordings']);
        $this->assertFileExists($kept);
        $this->assertFileDoesNotExist($gone);
        $this->assertFileDoesNotExist($alone);
        $this->assertDirectoryDoesNotExist($this->dir . '/llm-log/' . self::B);
    }

    public function test_share_copies_go_once_their_link_expired_and_a_live_one_stays(): void
    {
        $this->search(self::A);
        $store = ShareStore::in($this->dir);
        $copy = ['request' => 'Dentists in Rabat', 'rows' => [['name' => 'Dr. A']]];
        $live = $store->create(self::A, 'default', $copy, $this->now - 89 * self::DAY, 90);     // a day left
        $expired = $store->create(self::A, 'default', $copy, $this->now - 91 * self::DAY, 90);  // expired yesterday
        $store->view((string) $expired['token'], $this->now - 95 * self::DAY);
        $root = $this->dir . '/shares';

        $r = $this->sweep()->run();
        $this->assertSame(1, $r['shares']['links']);
        $this->assertFileExists("$root/{$live['token']}.json");
        $this->assertFileDoesNotExist("$root/{$expired['token']}.json", 'the copy is deleted, not only no longer shown');
        $this->assertFileDoesNotExist("$root/views/{$expired['token']}.json");
        $this->assertSame([$live['token']], json_decode((string) file_get_contents("$root/by-dataset/" . self::A . '.json'), true)['tokens']);

        // Two days on, the other has expired too: its list goes with it.
        $this->assertSame(1, $this->sweep(false, $this->now + 2 * self::DAY)->run()['shares']['links']);
        $this->assertFileDoesNotExist("$root/{$live['token']}.json");
        $this->assertFileDoesNotExist("$root/by-dataset/" . self::A . '.json');
    }

    public function test_what_a_deleted_search_left_goes_a_day_after_its_last_write_and_a_live_search_is_untouched(): void
    {
        $this->search(self::A);
        $mine = [$this->file('rows/' . self::A . '/r1.json', 100, 3), $this->file('plans/' . self::A . '/p1.json', 100, 3),
            $this->file('runs/runa.json', 0, 3), $this->file('events/runa.events.jsonl', 300, 3)];
        file_put_contents($mine[2], json_encode(['id' => 'runa', 'datasetId' => self::A]));
        touch($mine[2], $this->now - 3 * self::DAY);
        // B was deleted before Delete removed everything: its rows, plans, run, events and engine state stayed.
        $left = [$this->file('rows/' . self::B . '/r1.json', 120, 40), $this->file('rows/' . self::B . '/.rev', 2, 40),
            $this->file('plans/' . self::B . '/p1.json', 900, 40), $this->file('runs/runb.json', 0, 40), $this->file('events/runb.events.jsonl', 400, 40),
            $this->file('engine-v2/' . self::B . '.json', 60, 40), $this->file('steering/' . self::B . '.steering.json', 80, 40),
            $this->file(self::B . '.plan.log', 30, 40), $this->file('runb.run.log', 30, 40), $this->file('cancel/runb.cancel', 1, 40)];
        file_put_contents($left[3], json_encode(['id' => 'runb', 'datasetId' => self::B]));
        touch($left[3], $this->now - 40 * self::DAY);
        $guard = $this->file('guards/' . self::B . '/s1.json', 40, 40);
        $cost = $this->file('cost/entries/c1.json', 50, 40);
        $knowledge = $this->file('knowledge/tool-rows/' . self::B . '.json', 70, 40);
        $marks = $this->file('labels/default.jsonl', 0, 40);
        file_put_contents($marks, json_encode(['dataset' => self::B, 'row' => 'r1', 'mark' => 'keep', 'value' => 'Dr. B']) . "\n"
            . json_encode(['dataset' => self::A, 'row' => 'r1', 'mark' => 'keep', 'value' => 'Dr. A']) . "\n");
        // C was deleted an hour ago and a stopped worker wrote after: it waits for a day of quiet.
        $recent = $this->file('rows/cccc3333cccc3333/r1.json', 10, 0.04);

        $bytes = array_sum(array_map(static fn(string $f): int => (int) filesize($f), $left));
        $dry = $this->sweep()->run(true);
        $this->assertSame(1, $dry['deleted_searches']['searches']);
        $this->assertSame(1, $dry['deleted_searches']['marks']);
        foreach ($left as $f) { $this->assertFileExists($f, 'a dry run deletes nothing'); }

        $r = $this->sweep()->run();
        $this->assertSame($dry, $r, 'the dry run said what the sweep did');
        $this->assertSame(1, $r['deleted_searches']['searches']);
        $this->assertSame(['searches' => 1, 'files' => count($left), 'bytes' => $bytes, 'marks' => 1, 'notifications' => 0], $r['deleted_searches']);
        foreach ($left as $f) { $this->assertFileDoesNotExist($f); }
        $this->assertDirectoryDoesNotExist($this->dir . '/rows/' . self::B);
        foreach ($mine as $f) { $this->assertFileExists($f, 'a search that exists keeps everything'); }
        $this->assertFileExists($recent);
        $this->assertFileExists($guard, 'its spend guard: billing may still book a reaped pass from it');
        $this->assertFileExists($cost, 'its cost lines: numbers only, the month\'s usage and the bill');
        $this->assertFileExists($knowledge, 'workspace knowledge stays');
        $this->assertSame(1, substr_count((string) file_get_contents($marks), '"dataset"'));
        $this->assertStringContainsString('Dr. A', (string) file_get_contents($marks));
    }

    public function test_worker_logs_go_8_weeks_after_their_last_write_when_hosted_and_a_newer_one_stays(): void
    {
        $this->search(self::A);
        $old = [$this->file('run-old.run.log', 50, 57), $this->file('run-old.pass-end.log', 20, 60)];
        $young = [$this->file('run-new.run.log', 40, 55), $this->file('run-new.pass-end.log', 10, 1)];
        $other = $this->file('notes.log', 5, 90);
        $self = $this->sweep()->run();
        $this->assertSame(['files' => 0, 'bytes' => 0], $self['logs']);
        foreach ($old as $f) { $this->assertFileExists($f, 'a self-hosted install keeps its worker logs'); }
        $dry = $this->sweep(true)->run(true);
        $this->assertSame(['files' => 2, 'bytes' => 70], $dry['logs']);
        foreach ($old as $f) { $this->assertFileExists($f, 'a dry run deletes nothing'); }
        $r = $this->sweep(true)->run();
        $this->assertSame(['files' => 2, 'bytes' => 70], $r['logs']);
        foreach ($old as $f) { $this->assertFileDoesNotExist($f); }
        foreach ($young as $f) { $this->assertFileExists($f); }
        $this->assertFileExists($other, 'only the runs\' worker logs');
        $this->assertSame(56, RetentionSweep::LOG_DAYS, 'the privacy notice: application logs, 8 weeks');
    }

    public function test_start_over_copies_go_30_days_after_they_were_made_and_a_newer_one_stays(): void
    {
        $this->search(self::A);
        $stamp = fn(float $daysAgo): string => gmdate('Ymd\THis\Z', (int) round($this->now - $daysAgo * self::DAY));
        $old = $this->dir . '/start-over/' . self::A . '/' . $stamp(31);
        $young = $this->dir . '/start-over/' . self::A . '/' . $stamp(29);
        $this->file('start-over/' . self::A . '/' . $stamp(31) . '/rows/' . self::A . '/r1.json', 100, 31);
        $this->file('start-over/' . self::A . '/' . $stamp(31) . '/labels/default.jsonl', 50, 31);
        $this->file('start-over/' . self::A . '/' . $stamp(29) . '/rows/' . self::A . '/r1.json', 70, 29);
        // Not named as a copy is: never looked at, whatever its age.
        $odd = $this->file('start-over/' . self::A . '/notes/readme.txt', 10, 400);
        // Copies on their way (keep() renames them once complete): one begun 2 days ago was left by a copy that died and goes,
        // one begun an hour ago may still be written and stays.
        $part = fn(float $daysAgo, string $hex): string => '.' . $stamp($daysAgo) . '-' . $hex . '.part';
        $this->file('start-over/' . self::A . '/' . $part(2, '0a1b2c3d') . '/rows/' . self::A . '/r1.json', 30, 2);
        $writing = $this->dir . '/start-over/' . self::A . '/' . $part(1 / 24, '4e5f6a7b');
        $this->file('start-over/' . self::A . '/' . $part(1 / 24, '4e5f6a7b') . '/rows/' . self::A . '/r1.json', 20, 1 / 24);

        $dry = $this->sweep()->run(true);
        $this->assertSame(['copies' => 1, 'files' => 3, 'bytes' => 180], $dry['start_over'], 'the dead one counted in files, not as a copy');
        $this->assertDirectoryExists($old, 'a dry run deletes nothing');
        $r = $this->sweep()->run();
        $this->assertSame($dry['start_over'], $r['start_over']);
        $this->assertDirectoryDoesNotExist($old, 'made 31 days ago: deleted');
        $this->assertDirectoryDoesNotExist($this->dir . '/start-over/' . self::A . '/' . $part(2, '0a1b2c3d'), 'left by a copy that died');
        $this->assertDirectoryExists($writing, 'still being written');
        $this->assertDirectoryExists($young, 'made 29 days ago: a day left');
        $this->assertFileExists($young . '/rows/' . self::A . '/r1.json');
        $this->assertFileExists($odd);
        $this->assertStringContainsString('start over copies 1 (3 file(s), 0.0 MB)', RetentionSweep::said($r));

        // The last copy of a search gone: its folder goes with it.
        $this->sweep(false, $this->now + 2 * self::DAY)->run();
        $this->assertDirectoryDoesNotExist($young);
        $this->assertDirectoryExists($this->dir . '/start-over/' . self::A, 'still holds a folder that is not a copy');
    }

    public function test_once_a_day_and_its_log_line_says_counts_and_bytes_only(): void
    {
        $this->search(self::A);
        $this->file('cache/' . self::A . '/' . self::page('4'), 2 * 1048576, 40);
        $first = $this->sweep()->daily();
        $this->assertNotNull($first);
        $this->assertNull($this->sweep(false, $this->now + 3600)->daily(), 'not again within the day');
        $this->assertNotNull($this->sweep(false, $this->now + 23 * 3600)->daily());
        $line = RetentionSweep::said($first);
        $this->assertSame("retention sweep removed: saved pages 1 file(s), 2.0 MB, in 1 search(es); AI recordings 0 file(s), 0.0 MB; share links 0 (0 file(s), 0.0 MB); deleted searches' files 0 file(s), 0.0 MB, of 0 search(es), with 0 mark(s) and 0 notification(s); worker logs 0 file(s), 0.0 MB; start over copies 0 (0 file(s), 0.0 MB)", $line);
        $this->assertStringNotContainsString(self::A, $line, 'no search is named');
        $this->assertStringStartsWith('retention sweep (dry run, nothing deleted) would remove:', RetentionSweep::said($first, true));
    }
}
