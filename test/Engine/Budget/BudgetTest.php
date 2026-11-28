<?php

declare(strict_types=1);

namespace App\Test\Engine\Budget;

use App\Lib\Clock;
use App\Lib\Engine\Budget\Budget;
use App\Lib\Engine\Budget\Cost;
use App\Lib\Engine\Price\PriceBook;
use PHPUnit\Framework\TestCase;

final class BudgetTest extends TestCase
{
    protected function tearDown(): void
    {
        Clock::runFrom(null);
    }

    private function budget(int $credits = 1000, float $usd = 10.0, float $deadline = 600.0): Budget
    {
        return new Budget(PriceBook::fromFile(__DIR__ . '/../Price/fixtures/prices.json'), $credits, $usd, $deadline);
    }

    /**
     * @covers-rule R5
     */
    public function test_discovery_cannot_spend_the_verification_reserve(): void
    {
        $b = $this->budget();
        self::assertNull($b->reserve(new Cost(900), 'discovery'));
        self::assertNotNull($b->reserve(new Cost(850), 'discovery'));
    }

    /**
     * @covers-rule R5
     */
    public function test_discovery_cannot_spend_the_ai_dollar_reserve_either(): void
    {
        $b = $this->budget(1000, 10.0);
        self::assertNull($b->reserve(new Cost(1, 9.0), 'discovery'));
        self::assertNotNull($b->reserve(new Cost(1, 8.5), 'discovery'));
    }

    /**
     * @covers-rule R5
     */
    public function test_verification_may_use_the_reserve(): void
    {
        $b = $this->budget();
        $r = $b->reserve(new Cost(850), 'discovery');
        $b->settle($r, new Cost(850));
        self::assertNotNull($b->reserve(new Cost(150), 'scope', verification: true));
        self::assertSame(0, $b->remaining(true)->credits);
    }

    /**
     * @covers-rule R5
     */
    public function test_a_second_reservation_that_would_pass_the_cap_is_refused(): void
    {
        $b = $this->budget(900);
        self::assertNotNull($b->reserve(new Cost(500), 'a', verification: true));
        self::assertNull($b->reserve(new Cost(500), 'b', verification: true));
    }

    /**
     * @covers-rule R5
     */
    public function test_an_overrun_is_recorded_and_reported(): void
    {
        $b = $this->budget();
        $r = $b->reserve(new Cost(10), 'fetch');
        $b->settle($r, new Cost(25));
        $o = $b->report()['overruns'];
        self::assertCount(1, $o);
        self::assertSame('fetch', $o[0]['purpose']);
        self::assertSame(10, $o[0]['reserved']);
        self::assertSame(25, $o[0]['actual']);
        self::assertSame(25, $b->spent()->credits);
    }

    /**
     * @covers-rule R5
     */
    public function test_settling_below_the_reservation_frees_the_difference(): void
    {
        $b = $this->budget();
        $r = $b->reserve(new Cost(100), 'fetch');
        $b->settle($r, new Cost(40));
        $b->settle($r, new Cost(40)); // a second settle changes nothing
        self::assertSame([], $b->report()['overruns']);
        self::assertSame(40, $b->spent()->credits);
        self::assertSame(810, $b->remaining()->credits);
    }

    /**
     * @covers-rule R5
     */
    public function test_a_skipped_check_is_never_silent(): void
    {
        $b = $this->budget();
        $b->skip('scope', 12, 'budget spent');
        self::assertSame([['check' => 'scope', 'count' => 12, 'reason' => 'budget spent']], $b->report()['skips']);
    }

    /**
     * @covers-rule R5
     */
    public function test_the_report_shows_what_is_left_of_the_reserve(): void
    {
        $b = $this->budget();
        $b->settle($b->reserve(new Cost(850), 'x'), new Cost(850));
        self::assertSame(150, $b->report()['reserve_left']->credits);
        $b->settle($b->reserve(new Cost(100), 'y', verification: true), new Cost(100));
        self::assertSame(50, $b->report()['reserve_left']->credits);
    }

    /**
     * @covers-rule R5
     */
    public function test_time_counts_against_the_deadline(): void
    {
        Clock::runFrom(1_000_000);
        $b = $this->budget(1000, 10.0, 60.0);
        self::assertNull($b->reserve(new Cost(seconds: 61), 'slow'));
        self::assertNotNull($b->reserve(new Cost(seconds: 40), 'ok'));
        self::assertNull($b->reserve(new Cost(seconds: 30), 'too much with the first'));
    }

    /**
     * @covers-rule R5
     */
    public function test_a_discovery_overrun_that_eats_the_reserve_is_flagged(): void
    {
        $b = $this->budget();
        $b->settle($b->reserve(new Cost(100), 'small'), new Cost(150)); // overruns but stays under 850
        self::assertFalse($b->report()['overruns'][0]['invades_reserve']);
        self::assertFalse($b->report()['reserve_invaded']);
        $b->settle($b->reserve(new Cost(600), 'big'), new Cost(800)); // 950 spent: into the reserve
        $r = $b->report();
        self::assertTrue($r['overruns'][1]['invades_reserve']);
        self::assertTrue($r['reserve_invaded']);
        self::assertSame(950, $r['spent']->credits);
        self::assertNull($b->reserve(new Cost(60), 'scope', verification: true));
        self::assertNotNull($b->reserve(new Cost(50), 'scope', verification: true));
    }

    /**
     * @covers-rule R5
     */
    public function test_open_discovery_reservations_count_against_the_discovery_limit(): void
    {
        $b = $this->budget();
        self::assertNotNull($b->reserve(new Cost(500), 'a'));
        self::assertNull($b->reserve(new Cost(351), 'b'));
        self::assertNotNull($b->reserve(new Cost(350), 'b'));
        self::assertSame(0, $b->remaining()->credits);
        self::assertSame(150, $b->remaining(true)->credits);
    }

    /**
     * @covers-rule R5
     */
    public function test_an_ai_dollar_overrun_is_reported_and_blocks_the_next_reservation(): void
    {
        $b = $this->budget(1000, 10.0);
        $b->settle($b->reserve(new Cost(1, 4.0), 'judge'), new Cost(1, 9.5));
        $o = $b->report()['overruns'][0];
        self::assertSame(4.0, $o['reserved_usd']);
        self::assertSame(9.5, $o['actual_usd']);
        self::assertTrue($o['invades_reserve']);
        self::assertNull($b->reserve(new Cost(1, 1.0), 'next'));
        self::assertNull($b->reserve(new Cost(1, 1.0), 'check', verification: true));
        self::assertNotNull($b->reserve(new Cost(1, 0.5), 'check', verification: true));
    }

    /** Runs $f with every PHP deprecation raised as an exception. */
    private static function noDeprecation(callable $f): mixed
    {
        set_error_handler(static function (int $no, string $msg): never {
            throw new \ErrorException($msg, 0, $no);
        }, E_DEPRECATED | E_USER_DEPRECATED);
        try {
            return $f();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @covers-rule R5
     */
    public function test_a_reserve_that_is_not_a_whole_number_of_credits_is_rounded_up_to_one(): void
    {
        // the study's default cap: 750 credits x 0.15 = 112.5, held as 113
        $b = $this->budget(750);
        $left = self::noDeprecation(fn () => $b->remaining());
        self::assertSame(637, $left->credits);
        self::assertSame(113, self::noDeprecation(fn () => $b->report())['reserve_left']->credits);
        self::assertNotNull(self::noDeprecation(fn () => $b->reserve(new Cost(637), 'discovery')));
        self::assertNull($b->reserve(new Cost(1), 'discovery'));
        self::assertNotNull($b->reserve(new Cost(113), 'scope', verification: true));
    }

    public function test_the_budget_classes_declare_strict_types(): void
    {
        foreach (['Budget', 'Cost', 'Reservation'] as $c) {
            $src = (string) file_get_contents(dirname(__DIR__, 3) . "/app/Lib/Engine/Budget/$c.php");
            self::assertMatchesRegularExpression('/^<\?php\s+declare\(strict_types=1\);/', $src, $c);
        }
    }

    /**
     * @covers-rule R5
     */
    public function test_a_reservation_this_budget_did_not_issue_is_refused_at_settle(): void
    {
        $a = $this->budget();
        $b = $this->budget();
        $ra = $a->reserve(new Cost(10), 'discovery');
        $b->reserve(new Cost(10), 'discovery');   // b's reservation 1, another object than a's
        try {
            $b->settle($ra, new Cost(10));
            self::fail('a foreign reservation was settled');
        } catch (\LogicException) {
            self::assertSame(0, $b->spent()->credits);
        }
        $this->expectException(\LogicException::class);
        $b->settle(new \App\Lib\Engine\Budget\Reservation(99, new Cost(1), 'made up', false), new Cost(1));
    }

    /**
     * @covers-rule R5
     */
    public function test_settling_twice_is_idempotent_only_with_the_same_actual(): void
    {
        $b = $this->budget();
        $r = $b->reserve(new Cost(10, 0.5), 'discovery');
        $b->settle($r, new Cost(8, 0.25));
        $b->settle($r, new Cost(8, 0.25));
        self::assertSame(8, $b->spent()->credits);
        self::assertEqualsWithDelta(0.25, $b->spent()->aiUsd, 1e-9);
        $this->expectException(\LogicException::class);
        $b->settle($r, new Cost(9, 0.25));
    }
}
