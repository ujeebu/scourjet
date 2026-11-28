<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Run, RunStatus};
use App\Lib\Harvester\Service\PlanningLog;
use PHPUnit\Framework\TestCase;

/**
 * Planning's steps in the Log (spec 2.4, point 7): the latest planning's steps belong to the current search when it
 * came after every earlier search's runs and before the current search's first run; a search Find more started (not
 * planned) shows none, and an older planning never shows.
 */
final class PlanningLogTest extends TestCase
{
    private static function step(int $seq, string $token, string $ts): array
    {
        return ['runId' => 'planning-ds', 'seq' => $seq, 'ts' => $ts, 'stage' => 'plan', 'type' => 'progress', 'message' => 'step ' . $seq, 'credits' => 0.0, 'metrics' => ['planning' => $token]];
    }

    private static function pass(string $search, string $started, ?string $finished = null): Run
    {
        return new Run(bin2hex(random_bytes(4)), 'ds', 'pv', 1, RunStatus::Complete, $started, $finished, ['search_id' => $search], null);
    }

    public function test_the_latest_planning_is_the_current_searchs_when_it_came_between_the_searches(): void
    {
        $events = [self::step(0, 'a', '2026-11-19T08:00:00Z'), self::step(1, 'a', '2026-11-19T08:00:05Z'),
                   self::step(2, 'b', '2026-11-19T10:00:00Z'), self::step(3, 'b', '2026-11-19T10:00:09Z')];
        // Planned (b), not run yet: its steps.
        $this->assertSame([2, 3], array_column(PlanningLog::forSearch($events, [self::pass('s1', '2026-11-19T08:01:00Z', '2026-11-19T08:30:00Z')], 's2'), 'seq'));
        // Its first run came after it: still its steps.
        $runs = [self::pass('s1', '2026-11-19T08:01:00Z', '2026-11-19T08:30:00Z'), self::pass('s2', '2026-11-19T10:01:00Z')];
        $this->assertSame([2, 3], array_column(PlanningLog::forSearch($events, $runs, 's2'), 'seq'));
        // A Find more (s3, not planned): an earlier search ran after the latest planning.
        $runs[] = self::pass('s3', '2026-11-19T11:00:00Z');
        $this->assertSame([], PlanningLog::forSearch($events, $runs, 's3'));
        // A search whose first run came before the latest planning: not its planning.
        $this->assertSame([], PlanningLog::forSearch($events, [self::pass('s0', '2026-11-19T09:00:00Z')], 's0'));
        $this->assertSame([], PlanningLog::forSearch([], [], 's1'));
        $this->assertTrue(PlanningLog::isPlanning(PlanningLog::runId('abc')));
    }
}
