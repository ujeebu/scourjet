<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\Campaign\{CampaignScheduler, PassTally};
use App\Lib\Harvester\Row;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use PHPUnit\Framework\TestCase;

/**
 * The scheduler's decisions from recorded rounds (what each step read and what its cursor
 * yielded): no reads, no events, only the pass's counters and the frontier.
 */
final class CampaignSchedulerTest extends TestCase
{
    private CostMeter $meter;
    private PassTally $tally;
    private int $clock = 0;
    private bool $haltAsked = false;
    private int $probes = 0;

    protected function setUp(): void
    {
        $this->meter = new CostMeter();
        $this->tally = new PassTally([new Field('name', 'string')]);
    }

    private function scheduler(array $budget = [], ?int $deadline = null, ?float $allowance = null): CampaignScheduler
    {
        return CampaignScheduler::forBudget(array_merge(['max_credits' => 100, 'max_iterations' => 3, 'target_rows' => 0, 'plateau_tolerance_pct' => 50], $budget),
            $this->meter, $this->tally, $deadline, fn(): int => $this->clock,
            function (): bool { $this->probes++; return $this->haltAsked; }, $allowance);
    }

    /** A recorded step: listing pages read, detail pages read, rows it added, rows it merged into or filled. */
    private static function step(int $listing, int $detail = 0, int $new = 0, int $merged = 0): array
    {
        return compact('listing', 'detail', 'new', 'merged');
    }

    /**
     * Replay a round: each step takes the frontier's next cursor and leaves on it what the step
     * recorded, as the stepper does. Answers the round's pages (StepResult::pages summed).
     *
     * @param list<array{listing:int, detail:int, new:int, merged:int}> $steps
     */
    private static function replay(Frontier $f, array $steps): int
    {
        $f->beginRound();
        $pages = 0;
        foreach ($steps as $r) {
            [$c] = $f->nextStep(2, static fn() => true);
            $c->pagesRead += $r['listing'];
            $c->roundNew += $r['new'];
            $c->roundMerged += $r['merged'];
            $f->stepped($c, $r['listing']);
            $pages += $r['listing'] + $r['detail'];
        }
        return $pages;
    }

    private function insert(int $rows): void
    {
        for ($i = 0; $i < $rows; $i++) {
            $this->tally->inserted(new Row(['name' => "r{$i}"], ['url' => 'https://a.test/list']));
        }
    }

    private static function frontier(string ...$hosts): Frontier
    {
        $f = new Frontier('s');
        foreach ($hosts as $h) {
            $f->add(new Cursor(Cursor::LISTING, "https://{$h}/list", $h));
        }
        return $f;
    }

    public function test_stop_before_round_names_halt_then_deadline_then_round_cap_then_credit_cap(): void
    {
        $s = $this->scheduler(['max_iterations' => 1], 100);
        $this->assertNull($s->stopBeforeRound());
        $s->beginRound();
        $this->meter->record('ujeebu', 'markdown', 100, 0.0);
        $this->assertSame('max_iterations', $s->stopBeforeRound());
        $this->clock = 95;
        $this->assertSame('deadline', $s->stopBeforeRound(), 'the discovery deadline comes before the round cap');
        $this->haltAsked = true;
        $this->assertSame('halted', $s->stopBeforeRound());

        $this->haltAsked = false;
        $this->clock = 0;
        $this->meter = new CostMeter();
        $s = $this->scheduler(['max_iterations' => 5]);
        $this->meter->record('ujeebu', 'markdown', 100, 0.0);
        $this->assertSame('max_credits', $s->stopBeforeRound());
    }

    public function test_discovery_stops_a_fill_reserve_before_the_deadline_and_the_closing_fill_runs_until_it(): void
    {
        $s = $this->scheduler([], 100);
        $this->clock = 89;
        $this->assertFalse($s->discoveryOver());
        $this->clock = 90;
        $this->assertTrue($s->discoveryOver(), 'the last 10% of the time is kept for the closing fill');
        $this->assertTrue($s->stopNow());
        $this->assertFalse($s->outOfTime());
        $this->assertFalse($s->fillStop());
        $this->assertTrue($s->closingFill('deadline'));
        $this->assertFalse($s->closingFill('max_credits'));
        $this->assertFalse($s->closingFill('max_iterations'));
        $this->clock = 100;
        $this->assertTrue($s->outOfTime());
        $this->assertTrue($s->fillStop());
        $this->assertSame('deadline', $s->fillOnlyStop());
    }

    public function test_the_halt_is_asked_until_it_is_seen_then_kept(): void
    {
        $s = $this->scheduler();
        $this->assertFalse($s->isHalted());
        $this->assertFalse($s->haltSeen());
        $this->haltAsked = true;
        $this->assertFalse($s->haltSeen(), 'haltSeen never asks the owner');
        $this->assertTrue($s->isHalted());
        $asked = $this->probes;
        $this->haltAsked = false;
        $this->assertTrue($s->isHalted());
        $this->assertSame($asked, $this->probes, 'once seen, the owner is not asked again');
        $this->assertFalse($s->closingFill('no_moves'), 'a halted pass reads nothing more');

        $sinkHalt = $this->scheduler();
        $sinkHalt->halt();
        $this->assertTrue($sinkHalt->haltSeen());
        $this->assertSame('halted', $sinkHalt->stopBeforeRound());
    }

    public function test_detail_reads_stop_at_the_approval_threshold_and_discovery_at_the_row_target(): void
    {
        $s = $this->scheduler([], null, 30.0);
        $this->meter->record('ujeebu', 'markdown', 29, 0.0);
        $this->assertFalse($s->detailStop());
        $this->meter->record('ujeebu', 'markdown', 1, 0.0);
        $this->assertTrue($s->detailStop());
        $this->assertFalse($s->stopNow(), 'the approval threshold limits detail reads only');

        $t = $this->scheduler(['target_rows' => 2]);
        $this->insert(2);
        $this->assertTrue($t->targetMet());
        $this->assertTrue($t->discoveryStop());
        $this->assertSame('target_rows', $t->stopAfterRound(4, false, self::frontier('a.test'), static fn() => true));
    }

    public function test_recorded_rounds_halt_once_enough_cursors_are_dry_after_breadth(): void
    {
        // Two listings, three rounds recorded from a pass: a.test keeps adding, b.test dries up.
        $s = $this->scheduler(['max_iterations' => 9, 'plateau_tolerance_pct' => 50]);
        $f = self::frontier('a.test', 'b.test');
        $all = static fn() => true;

        $s->beginRound();
        $pages = self::replay($f, [self::step(2, new: 6), self::step(2, new: 3)]);
        $this->assertNull($s->stopAfterRound($pages, false, $f, $all));
        $this->assertSame(['planned' => 2, 'dry' => 0, 'tolerance_pct' => 50, 'dry_seeds' => []], $s->seedProductivity());

        $s->beginRound();
        $pages = self::replay($f, [self::step(2, new: 3), self::step(2)]);
        $this->assertSame('unproductive_sources', $s->stopAfterRound($pages, false, $f, $all), '1 dry of 2 reaches 50%');
        $this->assertSame(['planned' => 2, 'dry' => 1, 'tolerance_pct' => 50, 'dry_seeds' => ['https://b.test/list']], $s->seedProductivity());

        // A step whose detail pages filled rows is not dry.
        $s2 = $this->scheduler(['max_iterations' => 9, 'plateau_tolerance_pct' => 50]);
        $g = self::frontier('a.test', 'b.test');
        $s2->beginRound();
        $pages = self::replay($g, [self::step(1, new: 1), self::step(1, detail: 2, merged: 2)]);
        $this->assertNull($s2->stopAfterRound($pages, false, $g, $all));
    }

    public function test_no_plateau_before_every_open_cursor_was_read_once(): void
    {
        $s = $this->scheduler(['plateau_tolerance_pct' => 1]);
        $f = self::frontier('a.test', 'b.test', 'c.test');
        $s->beginRound();
        $f->beginRound();
        [$c] = $f->nextStep(2, static fn() => true);
        $c->pagesRead = 2;
        $f->stepped($c, 2);
        $this->assertNull($s->stopAfterRound(2, false, $f, static fn() => true), 'b and c were not read yet');
    }

    public function test_a_round_that_read_nothing_stops_on_no_moves_unless_a_query_waits(): void
    {
        $s = $this->scheduler();
        $f = self::frontier('a.test');
        $s->beginRound();
        $f->beginRound();
        $paused = static fn() => false;
        $this->assertSame('no_moves', $s->stopAfterRound(0, true, $f, $paused), 'evaluated, and still nothing could be read');
        $this->assertNull($s->stopAfterRound(0, false, $f, $paused), 'nothing open to read and not evaluated: the evaluator gets its turn');

        $f->add(new Cursor(Cursor::SERP_QUERY, 'q'));
        $this->assertNull($s->stopAfterRound(0, true, $f, static fn() => true), 'a query not searched yet');
    }

    public function test_after_a_round_a_spent_cap_is_named_before_the_next_round(): void
    {
        $s = $this->scheduler(['max_iterations' => 5]);
        $f = self::frontier('a.test');
        $s->beginRound();
        $pages = self::replay($f, [self::step(2)]);
        $this->meter->record('ujeebu', 'markdown', 100, 0.0);
        $this->assertNull($s->stopAfterRound($pages, false, $f, static fn() => true), 'no plateau check once a cap is spent');
        $this->assertSame('max_credits', $s->stopBeforeRound());
    }

    public function test_rounds_mark_the_meter_and_the_tally_counts_round_rows_from_zero(): void
    {
        $s = $this->scheduler();
        $this->insert(4);
        $this->meter->record('ujeebu', 'markdown', 7, 0.0);
        $this->assertSame(1, $s->beginRound());
        $this->assertSame(0, $this->meter->iterationDelta());
        $this->assertSame(4, $this->tally->roundNew(), 'the scheduler leaves the tally alone');
        $this->tally->beginRound();
        $this->assertSame([0, 4], [$this->tally->roundNew(), $this->tally->total()]);
        $this->assertSame(2, $s->beginRound());
        $this->assertSame(2, $s->fillReads(0), 'the automatic fill reads at least GAP_FILL_MIN_READS');
        $this->assertSame(9, $s->fillReads(9));
    }

    public function test_a_share_of_the_pass_is_kept_for_its_leads(): void
    {
        $s = $this->scheduler(['max_credits' => 100]);
        $this->assertFalse($s->inLeadReserve());
        $this->meter->record('ujeebu', 'markdown', 59, 0.0);
        $this->assertFalse($s->inLeadReserve());
        $this->meter->record('ujeebu', 'markdown', 1, 0.0);
        $this->assertTrue($s->inLeadReserve(), '60 of 100 credits spent: the last 40% is the leads\'');
        $this->assertFalse($this->scheduler(['max_credits' => 100, 'lead_reserve_share' => 0])->inLeadReserve(), 'a reserve of 0 keeps none');
    }

    public function test_the_discovery_credits_left_keep_the_lead_reserve_and_the_approval_threshold(): void
    {
        $s = $this->scheduler(['max_credits' => 1000]);
        $this->meter->record('ujeebu', 'markdown', 100, 0.0);
        $this->assertSame(500.0, $s->discoveryCreditsLeft(), '60% of 1000 for discovery, 100 of it spent');
        $this->assertSame(200.0, $this->scheduler(['max_credits' => 1000], null, 500.0)->discoveryCreditsLeft(), 'the approval threshold is the lower cap');
        $this->assertSame(200.0, $this->scheduler(['max_credits' => 0], null, 500.0)->discoveryCreditsLeft(), 'the threshold alone');
        $this->meter->record('ujeebu', 'markdown', 600, 0.0);
        $this->assertSame(0.0, $s->discoveryCreditsLeft(), '700 spent: nothing left, never less');
        $this->assertNull($this->scheduler(['max_credits' => 0])->discoveryCreditsLeft(), 'no credit cap and no threshold');
        $this->assertSame(300.0, $this->scheduler(['max_credits' => 1000, 'lead_reserve_share' => 0])->discoveryCreditsLeft(), 'a reserve of 0 keeps none');
    }

    public function test_the_lead_reserve_is_kept_of_the_time_too_on_a_made_up_clock(): void
    {
        // The papers canary's pass (CS35): 900 s, 300 credits, 190 spent at its end. Discovery stops at 810 s (the closing fill's
        // last 10%); the leads' 40% of discovery time starts at 486 s, whatever the credits spent.
        $this->clock = 0;
        $s = $this->scheduler(['max_credits' => 300], 900);
        $this->meter->record('ujeebu', 'markdown', 100, 0.0);
        $this->clock = 485;
        $this->assertFalse($s->inLeadReserve());
        $this->clock = 486;
        $this->assertTrue($s->inLeadReserve(), '60% of the discovery time gone: the rest is the leads\'');
        $this->assertFalse($s->discoveryOver());
        $this->clock = 810;
        $this->assertTrue($s->discoveryOver());
    }
}
