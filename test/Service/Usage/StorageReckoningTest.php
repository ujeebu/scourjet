<?php
namespace App\Test\Service\Usage;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Service\Usage\{SearchStorage, StorageMeter, StorageReckoning};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The storage reckoning on fixture files at a fixed time (Sunday 29 November 2026, 12:00 UTC): what each search keeps until it
 * is deleted, what goes by itself grouped by the day it goes, and when the first goes, by the code's rules. Saved pages go
 * 30 days after they were read (the daily retention sweep, cache.delete_after_days; self-hosted, later when the search
 * reuses them longer), or sooner at their search's first scheduled run once past its freshness (its own ttl_days, else the
 * default) and a day after its last sweep. AI recordings go retention_days after their last write. Share copies go when
 * their link expires (a revoked or expired one: now).
 */
final class StorageReckoningTest extends TestCase
{
    private const DAY = 86400;

    private string $dir;
    private int $now;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_storage_');
        $this->now = gmmktime(12, 0, 0, 11, 29, 2026);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_storage_');
    }

    private function reckoning(bool $hosted = false): StorageReckoning
    {
        return new StorageReckoning($this->dir, 7, 90, fn(): int => $this->now, 30, $hosted);
    }

    /** A share link's record as ShareStore writes it, its copy $bytes long. @return int the file's bytes */
    private function shareRecord(string $token, string $dataset, int $made, int $expires, ?int $revoked = null, int $bytes = 500): int
    {
        $t = static fn(int $at): string => gmdate('Y-m-d\TH:i:s\Z', $at);
        $rec = ['v' => 1, 'token' => $token, 'dataset' => $dataset, 'workspace' => 'default', 'created' => $t($made), 'updated' => $t($made),
            'expires' => $t($expires), 'revoked' => $revoked !== null ? $t($revoked) : null, 'copy' => ['rows' => [str_repeat('r', $bytes)]]];
        $this->file("shares/$token.json", 0);
        file_put_contents($this->dir . "/shares/$token.json", json_encode($rec));
        return (int) filesize($this->dir . "/shares/$token.json");
    }

    /** @param array<string, mixed> $budget @param array<string, mixed> $schedule */
    private static function dataset(string $id, array $budget = [], array $schedule = [], string $ws = 'default'): Dataset
    {
        return Dataset::fromArray(['id' => $id, 'workspaceId' => $ws, 'name' => 'Search ' . $id, 'templateKey' => 'custom', 'objective' => '',
            'schema' => [], 'sources' => [], 'providers' => [], 'budget' => $budget, 'dedupKey' => [], 'output' => [], 'status' => 'complete',
            'stats' => [], 'schedule' => $schedule]);
    }

    /** A file of $bytes bytes, its time $at (now when null). */
    private function file(string $rel, int $bytes, ?int $at = null): int
    {
        $path = $this->dir . '/' . $rel;
        if (!is_dir(dirname($path))) { mkdir(dirname($path), 0777, true); }
        file_put_contents($path, str_repeat('x', $bytes));
        touch($path, $at ?? $this->now);
        return $bytes;
    }

    /** The data every search has: its record, two rows, a plan, a run and its log. @return int their bytes */
    private function data(string $id, string $run): int
    {
        return $this->file("datasets/$id.json", 1000) + $this->file("rows/$id/r1.json", 300) + $this->file("rows/$id/.rev", 2)
            + $this->file("plans/$id/p1.json", 700) + $this->file("runs/$run.json", 400) + $this->file("events/$run.events.jsonl", 2500)
            + $this->file("frontier/$id.json", 90) + $this->file('events/planning-' . $id . '.events.jsonl', 600);
    }

    public function test_pages_of_two_searches_with_their_own_freshness_recordings_by_age_and_a_share_copy(): void
    {
        $now = $this->now;
        // A: pages reused 3 days, a daily run at 06:00, swept two hours ago.
        $a = self::dataset('aaaa1111', ['cache_ttl_days' => 3], ['enabled' => true, 'frequency' => 'daily', 'time' => '06:00']);
        $dataA = $this->data('aaaa1111', 'runa1');
        $pageNew = $this->file('cache/aaaa1111/' . str_repeat('1', 40) . '-aaaaaaaaaaaa.json.gz', 5000, $now - self::DAY);       // past its 3 days on Tue 1 Dec 12:00
        $pageOld = $this->file('cache/aaaa1111/' . str_repeat('2', 40) . '-aaaaaaaaaaaa.json.gz', 7000, $now - 5 * self::DAY);   // past them since Fri 27 Nov
        $notes = $this->file('cache/aaaa1111/.hosts.json', 120) + $this->file('cache/aaaa1111/.size', 5) + $this->file('cache/aaaa1111/' . str_repeat('1', 40) . '.at', 0)
            + $this->file('cache/aaaa1111/.swept', 0, $now - 7200);
        $recOld = $this->file('llm-log/aaaa1111/runa0.jsonl.gz', 11000, $now - 89 * self::DAY);
        $recNew = $this->file('llm-log/aaaa1111/runa1.jsonl.gz', 13000, $now - 10 * self::DAY);
        $token = 'AbCdEfGhIjKlMnOpQrStUv';
        $this->file('shares/by-dataset/aaaa1111.json', 0);
        file_put_contents($this->dir . '/shares/by-dataset/aaaa1111.json', json_encode(['tokens' => [$token]]));
        // The link stopped working long ago (made 200 days ago, 90 days of life): it and its copy go at the next sweep, now,
        // and the search's list with its last link.
        $share = (int) filesize($this->dir . '/shares/by-dataset/aaaa1111.json') + $this->shareRecord($token, 'aaaa1111', $now - 200 * self::DAY, $now - 110 * self::DAY)
            + $this->file("shares/views/$token.json", 30);

        // B: the default 7 days, a weekly run (Mondays 09:00), never swept.
        $b = self::dataset('bbbb2222', [], ['enabled' => true, 'frequency' => 'weekly', 'time' => '09:00']);
        $dataB = $this->data('bbbb2222', 'runb1');
        $pageB = $this->file('cache/bbbb2222/' . str_repeat('3', 40) . '-bbbbbbbbbbbb.json.gz', 4000, $now - 2 * self::DAY);    // past its 7 days on Fri 4 Dec
        $recB = $this->file('llm-log/bbbb2222/runb1.jsonl.gz', 6000, $now - 30 * self::DAY);
        $recPast = $this->file('llm-log/bbbb2222/runb0.jsonl.gz', 2000, $now - 95 * self::DAY);   // past its 90 days: goes at the next run's start

        $r = $this->reckoning();
        $ma = $r->search($a, ['runa1']);
        $this->assertSame($dataA + $notes, $ma->kept, 'A keeps its data and its saved pages\' notes');
        $this->assertSame([
            '2026-11-29' => $share,     // its link expired: the copy goes at the next sweep
            '2026-11-30' => $recOld,    // 90 days after its last write: Mon 30 Nov 12:00
            '2026-12-01' => $pageOld,   // already past: the first daily run a day after the last sweep, Tue 1 Dec 06:00
            '2026-12-02' => $pageNew,   // the first daily run once past its 3 days, Wed 2 Dec 06:00
            '2027-02-17' => $recNew,
        ], $ma->expiring);
        $this->assertSame($now, $ma->next, 'the expired share copy goes first');
        $this->assertSame(['data' => $dataA, 'pages' => $pageNew + $pageOld + $notes, 'recordings' => $recOld + $recNew, 'shares' => $share], $ma->parts);
        $this->assertSame($now, $ma->at);

        $mb = $r->search($b, ['runb1']);
        $this->assertSame($dataB, $mb->kept);
        $this->assertSame(['2026-11-29' => $recPast, '2026-12-07' => $pageB, '2027-01-28' => $recB], $mb->expiring,
            'now for the one past its days, the Monday run after Fri 4 Dec, and 90 days after the other recording');
        $this->assertSame($now, $mb->next);

        // The account: the 7 days to Sun 6 Dec take A's first three and B's past recording, the 30 days B's page too.
        $t = StorageMeter::totals([$ma, $mb], $now);
        $this->assertSame($ma->kept + $mb->kept, $t['kept']);
        $this->assertSame($share + $recOld + $pageOld + $pageNew + $recNew + $recPast + $pageB + $recB, $t['expiring']);
        $this->assertSame($t['kept'] + $t['expiring'], $t['used']);
        $this->assertSame($share + $recOld + $pageOld + $pageNew + $recPast, $t['week']);
        $this->assertSame($share + $recOld + $pageOld + $pageNew + $recPast + $pageB, $t['month']);
        $this->assertSame($now, $t['next']);
        $this->assertSame(2, $t['searches']);
    }

    public function test_a_search_that_never_runs_again_has_its_pages_deleted_30_days_after_they_were_read(): void
    {
        $now = $this->now;
        $c = self::dataset('cccc3333', ['cache_ttl_days' => 1]);
        $data = $this->data('cccc3333', 'runc1');
        $old = $this->file('cache/cccc3333/' . str_repeat('4', 40) . '-cccccccccccc.json.gz', 8000, $now - 40 * self::DAY);   // past: now
        $new = $this->file('cache/cccc3333/' . str_repeat('5', 40) . '-cccccccccccc.json.gz', 3000, $now - 3600);           // Tue 29 Dec 11:00
        // A run of another search is not this one's.
        $this->file('runs/other.json', 999);

        $m = $this->reckoning()->search($c, ['runc1']);
        $this->assertSame($data, $m->kept, 'no schedule: its pages go all the same, at the daily sweep');
        $this->assertSame(['2026-11-29' => $old, '2026-12-29' => $new], $m->expiring);
        $this->assertSame($now, $m->next);
        $this->assertSame(['used' => $data + $old + $new, 'kept' => $data, 'expiring' => $old + $new, 'week' => $old, 'month' => $old + $new,
            'next' => $now, 'searches' => 1], StorageMeter::totals([$m], $now));
    }

    public function test_a_schedule_switched_off_still_frees_the_pages_at_30_days(): void
    {
        $d = self::dataset('dddd4444', [], ['enabled' => false, 'frequency' => 'daily', 'time' => '06:00']);
        $page = $this->file('cache/dddd4444/' . str_repeat('6', 40) . '-dddddddddddd.json.gz', 2000, $this->now - 20 * self::DAY);
        $m = $this->reckoning()->search($d, []);
        $this->assertSame(0, $m->kept);
        $this->assertSame(['2026-12-09' => $page], $m->expiring, 'read 20 days ago: 10 days left');
        $this->assertSame($this->now + 10 * self::DAY, $m->next);
    }

    public function test_hosted_reuse_is_capped_at_the_delete_window_and_self_hosted_keeps_its_own_longer_reuse(): void
    {
        // Reuse set to 90 days in its Limits, a page read 40 days ago, no schedule.
        $e = self::dataset('ffff6666', ['cache_ttl_days' => 90]);
        $page = $this->file('cache/ffff6666/' . str_repeat('7', 40) . '-ffffffffffff.json.gz', 1500, $this->now - 40 * self::DAY);
        $this->assertSame(['2026-11-29' => $page], $this->reckoning(true)->search($e, [])->expiring, 'hosted: 30 days, past: now');
        $this->assertSame(['2027-01-18' => $page], $this->reckoning(false)->search($e, [])->expiring, 'self-hosted: kept as long as it is reused, 90 days');
    }

    public function test_share_copies_go_when_their_link_expires_or_at_once_when_revoked(): void
    {
        $now = $this->now;
        $live = 'LiveLiveLiveLiveLive01';
        $gone = 'GoneGoneGoneGoneGone01';
        $this->file('shares/by-dataset/gggg7777.json', 0);
        file_put_contents($this->dir . '/shares/by-dataset/gggg7777.json', json_encode(['tokens' => [$live, $gone]]));
        $list = (int) filesize($this->dir . '/shares/by-dataset/gggg7777.json');
        $a = $this->shareRecord($live, 'gggg7777', $now - 10 * self::DAY, $now + 80 * self::DAY);
        $b = $this->shareRecord($gone, 'gggg7777', $now - 10 * self::DAY, $now + 80 * self::DAY, $now - 3600);   // revoked before revoke deleted
        $m = $this->reckoning()->search(self::dataset('gggg7777'), []);
        $this->assertSame(['2026-11-29' => $b, '2027-02-17' => $a + $list], $m->expiring, 'the revoked one now; the live one and the list at its expiry');
        $this->assertSame($a + $b + $list, $m->parts['shares']);
        $this->assertSame(0, $m->kept);
    }

    /** A search whose rows moved into its database: the database and its -wal are its rows; the files the move kept are not counted. */
    public function test_rows_in_a_database_are_counted_and_the_files_kept_from_before_are_not(): void
    {
        $g = self::dataset('gggg7777');
        $rows = $this->file('datasets/gggg7777.json', 1000) + $this->file('rows/gggg7777/rows.db', 40960) + $this->file('rows/gggg7777/rows.db-wal', 8272)
            + $this->file('rows/gggg7777/.rev.lock', 0);
        $this->file('rows/gggg7777/.files/20261201T000000Z/r1.json', 300);
        $this->file('rows/gggg7777/.files/20261201T000000Z/.rev', 2);

        $m = $this->reckoning()->search($g, []);
        $this->assertSame($rows, $m->parts['data']);
        $this->assertSame($rows, $m->kept);
    }

    public function test_a_search_with_nothing_on_disk_and_an_id_that_is_no_path(): void
    {
        $m = $this->reckoning()->search(self::dataset('eeee5555'), ['../../etc']);
        $this->assertSame([0, [], null], [$m->kept, $m->expiring, $m->next]);
        $bad = $this->reckoning()->search(self::dataset('../datasets'), []);
        $this->assertSame(0, $bad->total());
    }

    public function test_a_stored_line_reads_back_the_same(): void
    {
        $m = new SearchStorage('aaaa1111', 120, ['2026-12-01' => 30, '2026-11-30' => 10], 1796040000, ['data' => 120, 'pages' => 40], $this->now);
        $back = SearchStorage::fromArray(json_decode((string) json_encode($m->toArray()), true));
        $this->assertNotNull($back);
        $this->assertSame(['2026-11-30' => 10, '2026-12-01' => 30], $back->expiring);
        $this->assertSame([120, 40, 160, 1796040000], [$back->kept, $back->expiringBytes(), $back->total(), $back->next]);
        $this->assertNull(SearchStorage::fromArray(['kept' => 3]));
    }
}
