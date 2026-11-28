<?php
namespace Test\Service;

use App\Lib\Harvester\Service\{AssistLimits, AssistLog};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The composer's limits (spec 5.2) and its log (AssistLog): the 31st message in an hour on one search is refused with
 * when to try again and counts nothing; the account's 11th in a minute too, on another search; a day passes the hour's
 * window; the server answers 8 at once and says it is busy past that; the typical cost is the account's median, else
 * every account's, else none; the answer time's percentiles.
 */
final class AssistLimitsTest extends TestCase
{
    private string $dir;
    private int $now = 1_800_000_000;

    protected function setUp(): void { $this->dir = TestDir::make('sj_assist_limits_'); }
    protected function tearDown(): void { TestDir::remove($this->dir, 'sj_assist_limits_'); }

    private function limits(): AssistLimits { return new AssistLimits($this->dir, fn(): int => $this->now); }

    public function test_a_search_takes_30_messages_an_hour_and_the_31st_says_when_to_try_again(): void
    {
        $l = $this->limits();
        $first = $this->now;
        for ($i = 0; $i < 30; $i++) {
            $this->assertNull($l->take('ds1', 'acct-' . $i % 3), 'message ' . ($i + 1));   // three accounts: no account window is reached
            $this->now += 61;
        }
        // 30 * 61 s after the first: it leaves the hour in 3600 - 1830 s, 30 minutes.
        $this->assertSame('This search has had 30 messages in the last hour. Try again in 30 minutes. Commands are not counted.', $l->take('ds1', 'acct-0'));
        $this->assertNull($l->take('ds2', 'acct-0'), 'another search is not this one');
        $this->now = $first + 3601;
        $this->assertNull($l->take('ds1', 'acct-1'), 'the first left the hour');
    }

    public function test_an_account_takes_10_messages_a_minute_over_its_searches(): void
    {
        $l = $this->limits();
        for ($i = 0; $i < 10; $i++) { $this->assertNull($l->take('ds' . $i, 'acct')); }
        $this->assertSame('You have sent 10 messages in the last minute. Try again in 1 minute. Commands are not counted.', $l->take('ds99', 'acct'));
        $this->now += 30;
        $this->assertStringStartsWith('You have sent 10 messages in the last minute. Try again in under a minute.', (string) $l->take('ds99', 'acct'), 'refused ones count nothing');
        $this->now += 31;
        $this->assertNull($l->take('ds99', 'acct'));
        $this->assertSame('in 12 minutes', AssistLimits::in(700));
        $this->assertSame('in 3 hours', AssistLimits::in(3 * 3600 - 10));
    }

    public function test_the_server_answers_eight_at_once(): void
    {
        $l = $this->limits();
        $held = [];
        for ($i = 0; $i < 8; $i++) { $held[] = $l->lease(); $this->assertIsResource(end($held)); }
        $this->assertNull($l->lease(), 'the ninth: busy');
        $l->release(array_pop($held));
        $this->assertIsResource($again = $l->lease());
        $l->release($again);
        foreach ($held as $h) { $l->release($h); }
        $this->assertSame('The search assistant is busy. Try again in a moment.', AssistLimits::BUSY);
    }

    public function test_the_typical_cost_and_the_answer_times(): void
    {
        $at = static fn(int $t): string => gmdate('Y-m-d\TH:i:s\Z', $t);
        $e = static fn(string $ws, float $usd, int $ms, int $t) => ['ts' => $at($t), 'metrics' => ['ws' => $ws, 'usd' => $usd, 'unit' => AssistLog::UNIT, 'ms' => $ms]];
        $now = $this->now;
        $all = [$e('a', 0.004, 900, $now - 100), $e('a', 0.006, 1200, $now - 50), $e('a', 0.002, 3000, $now - 40 * 86400),
                $e('b', 0.010, 800, $now - 10), $e('b', 0.012, 9000, $now - 5), $e('c', 0.0, 400, $now - 5)];
        $this->assertEqualsWithDelta(0.005, AssistLog::typicalUsd($all, 'a', $now), 1e-9, 'its own, of the last 30 days');
        $this->assertEqualsWithDelta(0.008, AssistLog::typicalUsd($all, 'new', $now), 1e-9, 'every account\'s until it has its own');
        $this->assertNull(AssistLog::typicalUsd([], 'a', $now));
        // A line kept before its unit (release 53 to 55: the ledger's credits, dollars x 1000) is read back in dollars.
        $this->assertEqualsWithDelta(0.007, AssistLog::typicalUsd([['ts' => $at($now - 5), 'metrics' => ['ws' => 'old', 'usd' => 7.0, 'ms' => 900]]], 'old', $now), 1e-9);
        $this->assertSame(3, AssistLog::sentBy($all, 'a'));
        $this->assertSame(['n' => 6, 'p50' => 900, 'p95' => 9000, 'max' => 9000], AssistLog::latency($all));
        $this->assertSame('“only clinics” Saved as a note. It affects which rows are kept, not where the search looks.', AssistLog::line("only\n clinics", 'Saved as a note. It affects which rows are kept, not where the search looks.'));
        $this->assertSame('under $0.01', AssistLog::said(0.0042), 'the one money formatter (Dollars)');
        $this->assertSame('$0.05', AssistLog::said(0.0512));
        $this->assertSame('under $0.01', AssistLog::saidAbout(0.0042), 'never "about under"');
        $this->assertSame('about $0.05', AssistLog::saidAbout(0.0512));
        $this->assertSame('', AssistLog::said(0.0));
    }
}
