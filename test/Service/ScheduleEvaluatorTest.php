<?php

namespace App\Test\Service;

use App\Lib\Harvester\Service\ScheduleEvaluator;
use PHPUnit\Framework\TestCase;

final class ScheduleEvaluatorTest extends TestCase
{
    private function at(string $iso): \DateTimeImmutable
    {
        return new \DateTimeImmutable($iso, new \DateTimeZone('UTC'));
    }

    public function test_disabled_is_never_due(): void
    {
        $e = new ScheduleEvaluator();
        $this->assertFalse($e->isDue(['enabled' => false, 'frequency' => 'daily', 'time' => '09:00'], null, $this->at('2026-06-30 14:00:00')));
        // enabled key absent → also not due
        $this->assertFalse($e->isDue(['frequency' => 'daily', 'time' => '09:00'], null, $this->at('2026-06-30 14:00:00')));
    }

    public function test_daily_never_run_is_due(): void
    {
        $e = new ScheduleEvaluator();
        // now 14:00 is past today's 09:00 slot, and it has never run.
        $this->assertTrue($e->isDue(['enabled' => true, 'frequency' => 'daily', 'time' => '09:00'], null, $this->at('2026-06-30 14:00:00')));
    }

    public function test_daily_not_due_when_already_ran_after_todays_slot(): void
    {
        $e = new ScheduleEvaluator();
        $sched = ['enabled' => true, 'frequency' => 'daily', 'time' => '09:00'];
        // ran at 10:00 today, now is 14:00 → the 09:00 slot is covered.
        $this->assertFalse($e->isDue($sched, '2026-06-30T10:00:00Z', $this->at('2026-06-30 14:00:00')));
    }

    public function test_daily_due_when_last_run_predates_todays_slot(): void
    {
        $e = new ScheduleEvaluator();
        $sched = ['enabled' => true, 'frequency' => 'daily', 'time' => '09:00'];
        // last ran 08:00 today (before the 09:00 slot), now 14:00 → due.
        $this->assertTrue($e->isDue($sched, '2026-06-30T08:00:00Z', $this->at('2026-06-30 14:00:00')));
    }

    public function test_daily_before_todays_slot_uses_yesterdays(): void
    {
        $e = new ScheduleEvaluator();
        $sched = ['enabled' => true, 'frequency' => 'daily', 'time' => '09:00'];
        // now 08:00 (before today's 09:00) → slot is yesterday 09:00.
        // ran yesterday 12:00 (after that slot) → not due.
        $this->assertFalse($e->isDue($sched, '2026-06-29T12:00:00Z', $this->at('2026-06-30 08:00:00')));
        // ran two days ago → due.
        $this->assertTrue($e->isDue($sched, '2026-06-28T12:00:00Z', $this->at('2026-06-30 08:00:00')));
    }

    public function test_weekly_fires_at_most_once_per_period(): void
    {
        $e = new ScheduleEvaluator();
        $sched = ['enabled' => true, 'frequency' => 'weekly', 'time' => '09:00'];
        $now = $this->at('2026-06-30 14:00:00');
        $this->assertTrue($e->isDue($sched, null, $now), 'never run → due');
        $this->assertFalse($e->isDue($sched, '2026-06-30T13:00:00Z', $now), 'ran an hour ago → not due this week');
        $this->assertTrue($e->isDue($sched, '2026-06-20T09:00:00Z', $now), 'ran 10 days ago → due');
    }

    public function test_monthly_fires_at_most_once_per_period(): void
    {
        $e = new ScheduleEvaluator();
        $sched = ['enabled' => true, 'frequency' => 'monthly', 'time' => '09:00'];
        $now = $this->at('2026-06-30 14:00:00');
        $this->assertTrue($e->isDue($sched, null, $now), 'never run → due');
        $this->assertFalse($e->isDue($sched, '2026-06-15T09:00:00Z', $now), 'ran mid-month (after the 1st) → not due');
        $this->assertTrue($e->isDue($sched, '2026-05-02T09:00:00Z', $now), 'ran last month → due');
    }

    public function test_next_run_per_frequency(): void
    {
        $e = new ScheduleEvaluator();
        $now = $this->at('2026-06-30 14:00:00');   // a Tuesday
        $this->assertNull($e->nextRun(['enabled' => false, 'frequency' => 'daily'], $now));
        $this->assertSame('2026-07-01 09:00', $e->nextRun(['enabled' => true, 'frequency' => 'daily', 'time' => '09:00'], $now)->format('Y-m-d H:i'));
        $this->assertSame('2026-07-06 09:00', $e->nextRun(['enabled' => true, 'frequency' => 'weekly', 'time' => '09:00'], $now)->format('Y-m-d H:i'));
        $this->assertSame('2026-07-01 09:00', $e->nextRun(['enabled' => true, 'frequency' => 'monthly', 'time' => '09:00'], $now)->format('Y-m-d H:i'));
    }
}
