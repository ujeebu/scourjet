<?php
namespace App\Test\Money;

use App\Lib\Harvester\Money\{CreditRate, SpendGuard, WorstCost};
use App\Test\Production\TempDir;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The spend guard of one search session: every step reserves its worst cost inside the allowance
 * before it is made, and replaces the reservation by what it cost after. Steps in flight each hold
 * their own reservation, so the allowance is never passed, whatever order they run in.
 */
final class SpendGuardTest extends TestCase
{
    private string $dir;

    protected function setUp(): void { $this->dir = TempDir::make('sj_guard_'); }

    protected function tearDown(): void { TempDir::remove($this->dir, 'sj_guard_'); }

    public function test_a_step_that_does_not_fit_the_allowance_is_refused(): void
    {
        $g = SpendGuard::forSearch($this->dir, 'ds1', 's1');
        $g->grant(1000, new CreditRate(0.001, 0.5));
        $t = $g->reserve('page', 600, 'pass:1');
        $this->assertNotNull($t);
        $this->assertNull($g->reserve('ai', 401, 'pass:1'));
        $g->settle($t, 25);
        $this->assertSame(975, $g->left());
        $this->assertSame(25, $g->spentIn('pass:1'));
    }

    public function test_the_smallest_useful_pass_is_twenty_worst_reads_or_a_tenth_of_its_estimate(): void
    {
        $w = WorstCost::installed();
        $this->assertSame(500, SpendGuard::smallestUsefulPass($w, 3000));
        $this->assertSame(620, SpendGuard::smallestUsefulPass($w, 6200));
    }

    #[Group('money-gate')]
    public function test_interleaved_random_steps_never_pass_the_allowance(): void
    {
        mt_srand(20261117);
        // The arithmetic of 60,000 interleaved steps: their writes are not flushed to disk one by one (the processes test
        // and the money gate pass run the guard as production does, every write flushed).
        for ($run = 0; $run < 1000; $run++) {
            $f = $this->dir . '/guards/ds' . $run . '/s.json';
            $a = new SpendGuard($f, null, false); $b = new SpendGuard($f, null, false);
            $a->grant($allow = mt_rand(1, 20000), new CreditRate(0.001, 0.5));
            $open = [];
            for ($i = 0; $i < 60; $i++) {
                $g = mt_rand(0, 1) ? $a : $b;
                if ($open !== [] && mt_rand(0, 2) === 0) { [$gg, $t, $w] = array_pop($open); $gg->settle($t, mt_rand(0, $w)); continue; }
                $w = mt_rand(0, 4200);
                if (($t = $g->reserve(mt_rand(0, 1) ? 'page' : 'ai', $w, 'pass:1')) !== null) { $open[] = [$g, $t, $w]; }
                $this->assertLessThanOrEqual($allow, $a->spent() + $a->reserved());
            }
        }
    }

    public function test_a_settle_records_what_was_billed_even_above_its_reservation(): void
    {
        $g = SpendGuard::forSearch($this->dir, 'ds1', 's1');
        $g->grant(100, new CreditRate(0.001, 0.5));
        $t = $g->reserve('page', 25, 'pass:1');
        $g->settle($t, 40);   // a wrong price table: recorded as it was, for the key ledger's settle to catch
        $this->assertSame(40, $g->spent());
        $this->assertSame(60, $g->left());
        $g->settle($t, 40);   // settled once: a repeat changes nothing
        $this->assertSame(40, $g->spent());
    }

    public function test_a_released_step_spends_nothing_and_grant_sets_the_allowance_from_what_was_spent(): void
    {
        $g = SpendGuard::forSearch($this->dir, 'ds1', 's1');
        $rate = new CreditRate(0.001, 0.5);
        $g->grant(1000, $rate);
        $t = $g->reserve('ai', 300, 'planning');
        $g->release($t);
        $this->assertSame([0, 0, 1000], [$g->spent(), $g->reserved(), $g->left()]);
        $g->settle((string) $g->reserve('ai', 300, 'planning'), 120);
        $g->grant(0, $rate);                                       // closed: nothing more without a new grant
        $this->assertSame([120, 0], [$g->allowance(), $g->left()]);
        $this->assertNull($g->reserve('page', 1, 'pass:1'));
        $g->grant(500, $rate);                                     // the next grant counts from what was spent
        $this->assertSame([620, 500], [$g->allowance(), $g->left()]);
        $this->assertEquals($rate, $g->rate());
        $this->assertSame(120, $g->spentIn('planning'));
        $this->assertSame(0, $g->spentIn('pass:1'));
    }

    public function test_a_guard_never_granted_refuses_every_step_but_a_free_one(): void
    {
        $g = SpendGuard::forSearch($this->dir, 'ds1', 's1');
        $this->assertNull($g->rate());
        $this->assertNull($g->reserve('page', 5, 'pass:1'));
        $this->assertNotNull($g->reserve('page', 0, 'pass:1'));
    }

    public function test_an_unreadable_guard_fails_closed(): void
    {
        $g = SpendGuard::forSearch($this->dir, 'ds1', 's1');
        $g->grant(1000, new CreditRate(0.001, 0.5));
        $t = (string) $g->reserve('page', 25, 'pass:1');
        file_put_contents($g->file(), '{"allowance": 1000, "spent": ');   // a torn file
        foreach ([fn() => $g->reserve('page', 25, 'pass:1'), fn() => $g->left(), fn() => $g->settle($t, 25)] as $call) {
            try { $call(); $this->fail('read as an empty guard'); } catch (\RuntimeException $e) { $this->assertStringContainsString('Unreadable record', $e->getMessage()); }
        }
    }

    public function test_a_dead_processes_tickets_are_settled_at_their_full_reservation(): void
    {
        $g = SpendGuard::forSearch($this->dir, 'ds1', 's1');
        $g->grant(1000, new CreditRate(0.001, 0.5));
        $g->reserve('page', 25, 'pass:1');
        $g->reserve('ai', 300, 'pass:1');
        $this->assertSame(0, $g->settleOrphans(static fn(int $pid): bool => true), 'a live owner keeps its tickets');
        $this->assertSame(325, $g->reserved());
        $this->assertSame(2, $g->settleOrphans(static fn(int $pid): bool => $pid !== getmypid()));
        $this->assertSame([325, 0, 325], [$g->spent(), $g->reserved(), $g->spentIn('pass:1')]);
    }
}
