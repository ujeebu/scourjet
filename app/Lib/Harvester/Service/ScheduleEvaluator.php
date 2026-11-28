<?php

namespace App\Lib\Harvester\Service;

/**
 * Decides whether a dataset's scheduled run is due. Slot-based (predictable, no drift):
 * a dataset is due when the most recent schedule slot at/before `now` is later than the
 * dataset's last run — i.e. no run has covered the current slot yet.
 *
 * Schedule shape (from the Settings form): {enabled:bool, frequency:'daily'|'weekly'|'monthly',
 * time:'HH:MM' (UTC)}. Day-of-week / day-of-month aren't captured by the UI yet, so weekly
 * fires Mondays and monthly fires the 1st, at the chosen time — see the monitoring spec.
 */
final class ScheduleEvaluator
{
    /**
     * @param array<string,mixed> $schedule
     * @param ?string $lastRunStartedAt ISO-8601 of the dataset's most recent run (manual OR scheduled), or null
     */
    public function isDue(array $schedule, ?string $lastRunStartedAt, \DateTimeImmutable $now): bool
    {
        if (empty($schedule['enabled'])) {
            return false;
        }
        $slot = $this->mostRecentSlot(
            strtolower((string) ($schedule['frequency'] ?? 'weekly')),
            (string) ($schedule['time'] ?? '09:00'),
            $now,
        );
        if ($slot === null) {
            return false;
        }
        if ($lastRunStartedAt === null || $lastRunStartedAt === '') {
            return true;   // never run → cover the current slot now
        }
        try {
            $last = new \DateTimeImmutable($lastRunStartedAt);
        } catch (\Throwable $e) {
            return true;    // unparseable last-run time → treat as never run
        }
        return $last < $slot;
    }

    /**
     * The next scheduled datetime (UTC) after $now, or null when the schedule is off or unknown.
     *
     * @param array<string,mixed> $schedule
     */
    public function nextRun(array $schedule, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if (empty($schedule['enabled'])) {
            return null;
        }
        $frequency = strtolower((string) ($schedule['frequency'] ?? 'weekly'));
        $slot = $this->mostRecentSlot($frequency, (string) ($schedule['time'] ?? '09:00'), $now);
        if ($slot === null) {
            return null;
        }
        return match ($frequency) {
            'daily'   => $slot->modify('+1 day'),
            'weekly'  => $slot->modify('+7 days'),
            default   => $slot->modify('first day of next month'),
        };
    }

    /** The most recent scheduled datetime at or before $now for the given frequency + HH:MM (UTC). */
    private function mostRecentSlot(string $frequency, string $time, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        [$hh, $mm] = array_pad(array_map('intval', explode(':', $time, 2)), 2, 0);
        $hh = max(0, min(23, $hh));
        $mm = max(0, min(59, $mm));
        $now = $now->setTimezone(new \DateTimeZone('UTC'));

        switch ($frequency) {
            case 'daily':
                $slot = $now->setTime($hh, $mm, 0);
                if ($slot > $now) { $slot = $slot->modify('-1 day'); }
                return $slot;

            case 'weekly':
                // Anchor to the most recent Monday (ISO weekday 1) at HH:MM, at/before now.
                $daysBack = ((int) $now->format('N') - 1 + 7) % 7;
                $slot = $now->modify("-{$daysBack} days")->setTime($hh, $mm, 0);
                if ($slot > $now) { $slot = $slot->modify('-7 days'); }
                return $slot;

            case 'monthly':
                // Anchor to the 1st of the current month at HH:MM, else the 1st of last month.
                $slot = $now->modify('first day of this month')->setTime($hh, $mm, 0);
                if ($slot > $now) { $slot = $now->modify('first day of last month')->setTime($hh, $mm, 0); }
                return $slot;

            default:
                return null;
        }
    }
}
