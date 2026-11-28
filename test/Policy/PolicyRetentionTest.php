<?php

namespace App\Test\Policy;

use App\Lib\Clock;
use App\Lib\Harvester\Policy\{DecisionLog, PolicyFlash, PolicyRetention};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * Review item 14: Home's refused text comes back through a server-side flash (read once, one workspace's, gone after its
 * TTL), and the content check's logs are kept only as long as decision 15 says, pruned by age once a day.
 */
class PolicyRetentionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_policy_retention_');
    }

    protected function tearDown(): void
    {
        Clock::runFrom(null);
        TestDir::remove($this->dir, 'sj_policy_retention_');
    }

    public function test_a_flash_is_read_by_its_own_workspace_while_fresh(): void
    {
        $flash = new PolicyFlash($this->dir . '/flash');
        $t = $flash->put('ws_a', ['prompt' => 'Nurses with their home address']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $t);
        $this->assertSame(0700, fileperms($this->dir . '/flash') & 0777);
        $this->assertSame(0600, fileperms($this->dir . '/flash/' . $t . '.json') & 0777);
        $this->assertNull($flash->read($t, 'ws_b'), 'another workspace reads nothing');
        $this->assertSame(['prompt' => 'Nurses with their home address'], $flash->read($t, 'ws_a'));
        $this->assertSame(['prompt' => 'Nurses with their home address'], $flash->read($t, 'ws_a'), 'read again while fresh (a reload, review N4)');
        $this->assertNull($flash->read('../../etc/passwd', 'ws_a'));
        $old = $flash->put('ws_a', ['prompt' => 'x']);
        Clock::runFrom(Clock::now() + PolicyFlash::TTL + 5);
        $this->assertNull($flash->read($old, 'ws_a'), 'stale');
        $left = $flash->put('ws_a', ['prompt' => 'y']);
        Clock::runFrom(Clock::now() + PolicyFlash::TTL + 5);
        $this->assertSame(3, $flash->prune(), 'every flash once stale: reading does not remove one');
        $this->assertFileDoesNotExist($this->dir . '/flash/' . $left . '.json');
    }

    public function test_logs_are_pruned_by_age_as_decision_15_says(): void
    {
        $now = gmmktime(12, 0, 0, 11, 18, 2026);
        $ts = static fn(int $daysAgo): string => gmdate('Y-m-d\TH:i:s\Z', $now - $daysAgo * 86400);
        $line = static fn(string $id, string $decision, int $daysAgo, array $more = []): string
            => json_encode(['ts' => $ts($daysAgo), 'request_id' => $id, 'decision' => $decision] + $more) . "\n";
        // A past month: an old allowed line goes, a refused one stays its 12 months, a severe signal stays.
        file_put_contents($this->dir . '/decisions-2026-09.jsonl', $line('a_old', 'allow', 60) . $line('r_old', 'refuse', 60, ['text' => 'kept'])
            . $line('s_old', 'review', 400, ['severe_signal' => true, 'text' => 'kept']) . "not json\n");
        file_put_contents($this->dir . '/decisions-2025-10.jsonl', $line('r_older', 'refuse', 400, ['text' => 'gone']) . $line('u_older', 'unavailable', 400));
        // This month: recent lines all stay.
        file_put_contents($this->dir . '/decisions-2026-11.jsonl', $line('a_new', 'allow', 2) . $line('r_new', 'refuse', 2, ['text' => 'kept']));
        file_put_contents($this->dir . '/reviews.jsonl', $line('rv_old', '', 400) . $line('rv_new', '', 10));
        file_put_contents($this->dir . '/ops-ledger.jsonl', $line('l_old', '', 400) . $line('l_new', '', 10));
        mkdir($this->dir . '/verdicts');
        file_put_contents($this->dir . '/verdicts/' . str_repeat('a', 64) . '.json', '{}');
        file_put_contents($this->dir . '/verdicts/' . str_repeat('b', 64) . '.json', '{}');
        touch($this->dir . '/verdicts/' . str_repeat('a', 64) . '.json', $now - 31 * 86400);
        touch($this->dir . '/verdicts/' . str_repeat('b', 64) . '.json', $now - 29 * 86400);

        $gone = (new PolicyRetention($this->dir))->prune($now);
        $this->assertSame(['lines' => 3, 'reviews' => 1, 'ledger' => 1, 'verdicts' => 1, 'flash' => 0], $gone);
        $ids = static fn(string $f): array => array_map(static fn(string $l) => json_decode($l, true)['request_id'] ?? $l, file($f, FILE_IGNORE_NEW_LINES) ?: []);
        $this->assertSame(['r_old', 's_old', 'not json'], $ids($this->dir . '/decisions-2026-09.jsonl'));
        $this->assertFileDoesNotExist($this->dir . '/decisions-2025-10.jsonl', 'a past month left empty goes');
        $this->assertSame(['a_new', 'r_new'], $ids($this->dir . '/decisions-2026-11.jsonl'));
        $this->assertSame(['rv_new'], $ids($this->dir . '/reviews.jsonl'));
        $this->assertSame(['l_new'], $ids($this->dir . '/ops-ledger.jsonl'));
        $this->assertSame([str_repeat('b', 64) . '.json'], array_map('basename', glob($this->dir . '/verdicts/*.json') ?: []));
        $this->assertSame(['lines' => 0, 'reviews' => 0, 'ledger' => 0, 'verdicts' => 0, 'flash' => 0], (new PolicyRetention($this->dir))->prune($now), 'nothing more');
    }

    public function test_the_ops_ledger_sums_a_workspaces_refused_checks_this_month(): void
    {
        $log = new DecisionLog($this->dir);
        $log->opsSpend('pol_1', 'ws_a', '', 'create', 0.002, 'ds1');
        $log->opsSpend('pol_2', 'ws_a', '', 'steer', 0.003, 'ds2');
        $log->opsSpend('pol_3', 'ws_b', '', 'create', 0.5);
        file_put_contents($this->dir . '/ops-ledger.jsonl', json_encode(['ts' => '2020-01-01T00:00:00Z', 'workspace' => 'ws_a', 'usd' => 9.0]) . "\n", FILE_APPEND);
        $this->assertEqualsWithDelta(0.005, $log->spentThisMonth('ws_a'), 1e-9);
        $this->assertEqualsWithDelta(0.003, $log->spentThisMonth('ws_a', 'ds2'), 1e-9);
        $this->assertSame(0.0, $log->spentThisMonth('ws_c'));
    }
}
