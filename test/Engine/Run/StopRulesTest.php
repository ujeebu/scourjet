<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Run\PassView;
use App\Lib\Engine\Run\StopRules;
use PHPUnit\Framework\TestCase;

final class StopRulesTest extends TestCase
{
    /** A pass as plain answers. */
    private static function view(array $set = []): PassView
    {
        return new class ($set) implements PassView {
            public function __construct(public array $v) {}
            public function roundCap(): ?string { return $this->v['roundCap'] ?? null; }
            public function batchCap(): ?string { return $this->v['batchCap'] ?? null; }
            public function halted(): bool { return $this->v['halted'] ?? false; }
            public function targetMet(): bool { return $this->v['target'] ?? false; }
            public function capReached(): bool { return $this->v['cap'] ?? false; }
            public function noReadLeft(): ?string { return $this->v['noRead'] ?? null; }
            public function openLeads(): int { return $this->v['leads'] ?? 0; }
            public function linksPending(): bool { return $this->v['links'] ?? false; }
            public function breadthDone(): bool { return $this->v['breadth'] ?? true; }
        };
    }

    /**
     * @covers-rule R6
     */
    public function test_the_plateau_needs_every_action_started_and_dry_rounds(): void
    {
        $r = new StopRules();
        $this->assertNull($r->after(self::view(), 0, 0));
        $stop = $r->after(self::view(), 0, 0);
        $this->assertSame('unproductive_sources', $stop?->reason);
        $this->assertSame('plateau', $stop?->rule);
        $this->assertNotNull($stop?->words, 'the Log says why');
    }

    public function test_no_plateau_while_planned_actions_were_never_run(): void
    {
        $r = new StopRules();
        $notYet = self::view(['breadth' => false]);
        foreach (range(1, 5) as $_) { $this->assertNull($r->after($notYet, 0, 0)); }
    }

    public function test_search_links_still_to_come_make_no_dry_round(): void
    {
        $r = new StopRules();
        foreach (range(1, 5) as $_) { $this->assertNull($r->after(self::view(['links' => true]), 0, 0)); }
        $this->assertNull($r->after(self::view(), 0, 0), 'the count starts again once they came');
    }

    public function test_a_round_that_kept_rows_resets_the_count_and_leads_hold_it(): void
    {
        $r = new StopRules();
        $this->assertNull($r->after(self::view(), 0, 0));
        $this->assertNull($r->after(self::view(), 3, 0));
        $this->assertNull($r->after(self::view(), 0, 0));
        $this->assertNull($r->after(self::view(['leads' => 2]), 0, 0));
    }

    public function test_the_caps_the_target_and_the_halt_are_named(): void
    {
        $r = new StopRules();
        $this->assertSame('halted', $r->after(self::view(['halted' => true]), 0, 0)?->reason);
        $this->assertSame('target_rows', $r->after(self::view(['target' => true]), 0, 0)?->reason);
        $this->assertNull($r->after(self::view(['cap' => true]), 0, 0), 'a cap is named by the next check');
        $this->assertSame('max_iterations', $r->before(self::view(['roundCap' => 'max_iterations']))?->reason);
        $this->assertSame('deadline', $r->within(self::view(['batchCap' => 'deadline']))?->reason);
        $this->assertSame('no_moves', $r->nothingLeft()->reason);
    }
}
