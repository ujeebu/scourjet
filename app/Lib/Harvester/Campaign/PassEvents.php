<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Harvester\CostMeter;

/**
 * The pass's activity reporter: each event carries the round, the rows, the credits so far and
 * the coverage. Passing notices from the HTTP layer (e.g. a rate-limit wait) become `notice`
 * events when flushed.
 */
final class PassEvents
{
    /** @var callable|null fn(array $activity): void */
    private $activity;
    /** @var callable|null fn(): list<string> */
    private $noticeSource;

    public function __construct(
        private readonly CostMeter $meter,
        private readonly PassTally $tally,
        private readonly CampaignScheduler $scheduler,
        private readonly int $targetRows,
        ?callable $activity,
        ?callable $noticeSource,
    ) {
        $this->activity = $activity;
        $this->noticeSource = $noticeSource;
    }

    /** $type 'error' + an explicit $stage make a provider failure a visible run event. */
    public function emit(string $activity, string $type = 'progress', ?string $stage = null): void
    {
        if ($this->activity === null) {
            return;
        }
        $a = [
            'phase' => 'harvesting',
            'activity' => $activity,
            'iteration' => $this->scheduler->round(),
            'rows' => $this->tally->total(),
            'target' => $this->targetRows,
            'credits_total' => $this->meter->total(),
            'credits_by_step' => $this->meter->byStep(),
            'coverage' => $this->tally->coverage(),
        ];
        if ($type !== 'progress') { $a['type'] = $type; }
        if ($stage !== null) { $a['stage'] = $stage; }
        ($this->activity)($a);
    }

    /** A slow step starts (StepStarted): said before its result line, shown live while it runs. */
    public function started(string $words): void
    {
        $this->emit($words, StepStarted::TYPE);
    }

    /** A notice shown in plain words in the search's activity. */
    public function notice(string $message): void
    {
        $this->emit($message, 'notice', 'search');
    }

    /** A collaborator's notice event (`message` key): discovery and enrichment notices. */
    public function noticeEvent(array $n): void
    {
        $this->notice((string) ($n['message'] ?? ''));
    }

    /** What the HTTP layer said since the last page or call. */
    public function flushNotices(): void
    {
        if ($this->noticeSource === null) { return; }
        foreach (($this->noticeSource)() as $msg) {
            if (trim((string) $msg) !== '') { $this->notice((string) $msg); }
        }
    }
}
