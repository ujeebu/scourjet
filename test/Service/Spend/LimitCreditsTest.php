<?php
namespace App\Test\Service\Spend;

use App\Lib\Harvester\Domain\{Dataset, SearchState, WorkspaceContext};
use App\Lib\Harvester\Money\{CreditRate, CreditRates, SearchMoney};
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Lib\Harvester\Service\Spend\LimitCredits;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The credits a search's credit limits count (spec item 23): hosted the page credits and the AI at the account's rate, as
 * the credits are shown everywhere (each pass with the planning charged with it, the actions, a run with the planning not
 * charged yet); self-hosted the page credits alone, no AI read; hosted without a rate, the page credits, as before, the
 * sums saying the AI is left out. The rate is $0.001 a credit with a 50% AI margin: one AI credit is $0.0005. Every
 * figure is worked out by hand.
 */
final class LimitCreditsTest extends TestCase
{
    private string $dir;
    private Dataset $ds;
    private CreditRate $rate;
    private string|false $edition = false;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_limit_credits_');
        $this->edition = getenv('SCOURJET_EDITION');
        $this->ds = RunServiceFactory::fileBacked($this->dir)->createCustomDataset(WorkspaceContext::default(), 'A test search', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $this->rate = new CreditRate(0.001, 0.5);
    }

    protected function tearDown(): void
    {
        putenv($this->edition === false ? 'SCOURJET_EDITION' : 'SCOURJET_EDITION=' . $this->edition);
        TestDir::remove($this->dir, 'sj_limit_credits_');
    }

    /**
     * After pass 1 (r1): 570 page credits, the pass's AI $passUsd, the person's actions in session $actionsOf $actionsUsd, and
     * $stats over the dataset's (planning).
     */
    private function after(float $passUsd = 0.30, float $actionsUsd = 0.0, ?string $actionsOf = null, array $stats = []): array
    {
        $s = SearchState::fresh(['ask_credits' => 1000])->with(['status' => 'waiting', 'passes' => 1, 'credits' => 570.0,
            'passLog' => ['r1' => ['rows' => 4, 'credits' => 570.0, 'seconds' => 570, 'pages' => 57, 'llm_usd' => $passUsd]]]);
        $ds = $this->ds->with(['search' => $s->toArray(), 'stats' => ['action_ai' => ['search' => $actionsOf ?? $s->id, 'usd' => $actionsUsd]] + $stats]);
        return [$ds, $s];
    }

    public function test_hosted_counts_page_credits_and_ai_at_the_rate(): void
    {
        [$ds, $s] = $this->after();
        // 570 + ceil(0.30 / 0.0005) = 570 + 600; a run of 100 page credits and $0.025 of AI: 100 + 50.
        $this->assertSame(1170.0, (new LimitCredits(true, $this->rate))->spent($ds, $s));
        $this->assertSame(150.0, (new LimitCredits(true, $this->rate))->estimate(100, 0.025));
    }

    public function test_hosted_counts_this_sessions_actions_and_rounds_each_pass_as_its_debit(): void
    {
        // The pass's $0.1425 (285 credits) and a note's $0.1575 (315): 1,170.
        [$ds, $s] = $this->after(0.1425, 0.1575);
        $this->assertSame(1170.0, (new LimitCredits(true, $this->rate))->spent($ds, $s));
        // An action of another session is not this search's: 570 + 285.
        [$other, $s2] = $this->after(0.1425, 0.1575, 'anothersession01');
        $this->assertSame(855.0, (new LimitCredits(true, $this->rate))->spent($other, $s2));
        // Any fraction of an AI credit is a whole one, as a debit rounds it: $0.0005007 is 2 credits ...
        $this->assertSame(102.0, (new LimitCredits(true, $this->rate))->estimate(100, 0.0005007));
        // ... and each pass is debited on its own: two passes of $0.0005007 are 2 + 2 credits, never ceil(2.003) = 3.
        $two = $s->with(['passes' => 2, 'passLog' => ['r1' => ['credits' => 285.0, 'llm_usd' => 0.0005007], 'r2' => ['credits' => 285.0, 'llm_usd' => 0.0005007]]]);
        $this->assertSame(574.0, (new LimitCredits(true, $this->rate))->spent($this->ds->with(['search' => $two->toArray()]), $two));
    }

    public function test_hosted_counts_the_planning_as_the_header_does(): void
    {
        // Charged with r1, its $0.05 is in r1's debit: ceil((0.1425 + 0.05) / 0.0005) = 385; with the note's 315: 1,270.
        [$ds, $s] = $this->after(0.1425, 0.1575, null, ['planning' => ['usd' => 0.05, 'search' => 'p', 'pass' => 'r1'], 'planning_charged' => ['r1' => 0.05]]);
        $hosted = new LimitCredits(true, $this->rate);
        $this->assertSame(1270.0, $hosted->spent($ds, $s));
        // A planning charged with a pass of another session (r0, not in this session's log) is not this search's.
        [$other, $s0] = $this->after(0.1425, 0.1575, null, ['planning_charged' => ['r0' => 0.05]]);
        $this->assertSame(1170.0, $hosted->spent($other, $s0));
        // Not charged yet: the next run carries it. 100 page credits and ceil((0.025 + 0.05) / 0.0005) = 150: 1,170 + 250.
        [$pending, $sp] = $this->after(0.1425, 0.1575, null, ['planning' => ['usd' => 0.05, 'search' => 'p']]);
        $this->assertSame(['spent' => 1170, 'with' => 1420, 'cap' => 1000], $hosted->sums($pending, $sp, 100, 0.025, 1000)->toArray());
        $this->assertSame(['spent' => 570, 'with' => 670, 'cap' => 1000], (new LimitCredits(false, $this->rate))->sums($pending, $sp, 100, 0.025, 1000)->toArray(),
            'self-hosted reads no AI, the planning\'s included');
    }

    public function test_hosted_leaves_the_planning_steps_out_and_says_them_apart(): void
    {
        // Planning charged step by step (PlanningCharge): one step counted with this session, one open (the session the search
        // is in now), one of another session. Charged and shown in the header, none is counted by the limits (2026-11-24: a v2
        // planning past the default limits left run 1 nothing): 570 + 600 as without it. The sums say this session's apart,
        // each step a debit rounded up on its own: ceil(0.05 / 0.0005) + ceil(0.89205 / 0.0005) = 100 + 1,785.
        [$plain, $s] = $this->after();
        $steps = ['a' => ['usd' => 0.05, 'at' => 'x', 'search' => $s->id], 'b' => ['usd' => 0.89205, 'at' => 'x'], 'c' => ['usd' => 0.5, 'at' => 'x', 'search' => 'anothersession01']];
        $ds = $plain->with(['stats' => $plain->stats + ['planning_ai' => ['usd' => 1.44205, 'steps' => $steps]]]);
        $hosted = new LimitCredits(true, $this->rate);
        $this->assertSame(1170.0, $hosted->spent($ds, $s));
        $this->assertSame(1885.0, $hosted->planning($ds, $s));
        $this->assertSame(['spent' => 1170, 'with' => 1320, 'cap' => 1000, 'planning' => 1885], $hosted->sums($ds, $s, 100, 0.025, 1000)->toArray());
        $this->assertSame([-170.0, 1321], [$hosted->beforeAsking($ds, $s), $hosted->raisedPast($ds, $s, 100, 0.025)], 'the gate and Go ahead as without it');
        $capped = $s->with(['limits' => ['max_credits' => 1200] + $s->limits]);
        $this->assertFalse($hosted->capReached($ds, $capped), '1,170 is under a 1,200 cap, the planning aside');
        // Self-hosted, unrated and over the API no AI is counted: no planning to say apart.
        foreach ([new LimitCredits(false, $this->rate), new LimitCredits(true, null), new LimitCredits(true, $this->rate, null, true)] as $other) {
            $this->assertSame(0.0, $other->planning($ds, $s));
            $this->assertArrayNotHasKey('planning', $other->sums($ds, $s, 100, 0.025, 1000)->toArray());
        }
    }

    public function test_self_hosted_counts_page_credits_only(): void
    {
        [$ds, $s] = $this->after(0.1425, 0.1575);
        $self = new LimitCredits(false, $this->rate);
        $this->assertSame(570.0, $self->spent($ds, $s));
        $this->assertSame(100.0, $self->estimate(100, 0.025));
    }

    public function test_hosted_without_a_rate_counts_page_credits_as_before(): void
    {
        // The balance cannot be read: the page credits, as release 63 counted them, the sums saying the AI is left out.
        [$ds, $s] = $this->after();
        $unrated = new LimitCredits(true, null);
        $this->assertSame([570.0, 100.0], [$unrated->spent($ds, $s), $unrated->estimate(100, 0.025)]);
        $this->assertSame(['spent' => 570, 'with' => 670, 'cap' => 1000, 'without_ai' => true], $unrated->sums($ds, $s, 100, 0.025, 1000)->toArray());
        $this->assertNull($unrated->crossing($ds, $s, 100, 0.025)[0], '670 is within 1,000: it never waits on the balance');
        $this->assertSame('credits', $unrated->crossing($ds, $s, 500, 0.025)[0], '1,070 is past it');
        $this->assertFalse($unrated->capReached($ds, $s->with(['limits' => ['max_credits' => 1000] + $s->limits])), '570 page credits are under 1,000');
        $this->assertSame(430.0, $unrated->beforeAsking($ds, $s));
        $this->assertSame(671, $unrated->raisedPast($ds, $s, 100, 0.025));
    }

    public function test_the_sums_a_gate_compares_and_keeps(): void
    {
        [$ds, $s] = $this->after();
        $sums = (new LimitCredits(true, $this->rate))->sums($ds, $s, 100, 0.025, 1000);
        $this->assertTrue($sums->past(), '1,320 is past 1,000');
        $this->assertSame(['spent' => 1170, 'with' => 1320, 'cap' => 1000], $sums->toArray());
        // The gate against the search's own "ask me past" limit (1,000), its cap (1,000 here) and what a pass may spend first.
        $hosted = new LimitCredits(true, $this->rate);
        $this->assertSame('credits', $hosted->crossing($ds, $s, 100, 0.025)[0]);
        $this->assertSame(['spent' => 1170, 'with' => 1320, 'cap' => 1000], $hosted->crossing($ds, $s, 100, 0.025)[1]->toArray());
        $capped = $s->with(['limits' => ['max_credits' => 1000] + $s->limits]);
        $this->assertSame([true, false], [$hosted->capReached($ds, $capped), (new LimitCredits(false, $this->rate))->capReached($ds, $capped)], '1,170 is past the cap, 570 is not');
        $this->assertSame([-170.0, 430.0], [$hosted->beforeAsking($ds, $s), (new LimitCredits(false, $this->rate))->beforeAsking($ds, $s)]);
        // Go ahead: just past what the run takes the search to, in the same basis.
        $this->assertSame(1321, $hosted->raisedPast($ds, $s, 100, 0.025));
        $self = (new LimitCredits(false, $this->rate))->sums($ds, $s, 100, 0.025, 1000);
        $this->assertFalse($self->past(), '670 is within 1,000');
        $this->assertSame(null, (new LimitCredits(false, $this->rate))->crossing($ds, $s, 100, 0.025)[0]);
        $this->assertSame(['spent' => 570, 'with' => 670, 'cap' => 1000], $self->toArray());
        // At the limit is not past it; the figures kept are whole credits as shown.
        $at = (new LimitCredits(false, null))->sums($ds, $s->with(['credits' => 999.6]), 0.4, 0.0, 1000);
        $this->assertFalse($at->past());
        $this->assertSame(['spent' => 1000, 'with' => 1000, 'cap' => 1000], $at->toArray());
    }

    public function test_finishing_fits_the_cap_in_the_same_credits(): void
    {
        [$ds, $s] = $this->after();
        $hosted = new LimitCredits(true, $this->rate);
        // 1,170 spent; finishing 570 page credits and $0.1425 of AI (285): 2,025, past a 2,000-credit cap, within 2,100.
        $this->assertSame([false, true], [$hosted->fitsCap($ds, $s, 570, 0.1425, 2000), $hosted->fitsCap($ds, $s, 570, 0.1425, 2100)]);
        // Self-hosted and unrated: the page credits, as before (570 + 570 within 2,000; 570 past 1,100 - 570 = 530 left).
        $this->assertSame([true, false], [(new LimitCredits(false, $this->rate))->fitsCap($ds, $s, 570, 0.1425, 2000), (new LimitCredits(true, null))->fitsCap($ds, $s, 570, 0.1425, 1100)]);
        // A search not begun has spent nothing: 855 within 900.
        $this->assertTrue($hosted->fitsCap($ds, null, 570, 0.1425, 900));
        // A search made over the API keeps its page credits (its guard counts its AI): 570 within 2,000 - 570.
        $this->assertTrue((new LimitCredits(true, $this->rate, null, true))->fitsCap($ds, $s, 570, 0.1425, 1140));
    }

    public function test_self_hosted_never_reads_the_planning(): void
    {
        // A planning record that is not a figure at all changes nothing self-hosted: no AI is read.
        [$ds, $s] = $this->after(0.30, 0.0, null, ['planning' => ['usd' => 'not read', 'search' => 'p'], 'planning_charged' => 'not read']);
        $self = new LimitCredits(false, $this->rate);
        $this->assertSame([570.0, ['spent' => 570, 'with' => 670, 'cap' => 1000], true], [$self->spent($ds, $s), $self->sums($ds, $s, 100, 0.025, 1000)->toArray(), $self->fitsCap($ds, $s, 100, 0.025, 1000)]);
    }

    public function test_a_pass_with_no_ai_figure_is_read_as_the_header_reads_it(): void
    {
        // r1 folded with no llm_usd: its debits as the page counts them ($0.1425 and $0.05 apart: 285 + 100), read only then.
        [$ds, $s] = $this->after();
        $s = $s->with(['passLog' => ['r1' => ['credits' => 570.0], 'r2' => ['credits' => 0.0, 'llm_usd' => 0.30]]]);
        $asked = [];
        $reader = static function (string $runId) use (&$asked): array { $asked[] = $runId; return [0.1425, 0.05]; };
        $this->assertSame(570.0 + 285 + 100 + 600, (new LimitCredits(true, $this->rate, $reader))->spent($ds, $s));
        $this->assertSame(['r1', 'r2'], $asked, 'every pass is read as the header reads it; r2\'s lines hold less than it logged, so its own figure stands');
        $this->assertSame(1170.0, (new LimitCredits(true, $this->rate))->spent($ds, $s), 'no reader: such a pass adds its planning alone');
        $this->assertSame(570.0, (new LimitCredits(false, $this->rate, $reader))->spent($ds, $s), 'self-hosted: no AI read');
    }

    public function test_a_pass_whose_lines_hold_more_than_it_logged_is_counted_as_the_header_counts_it(): void
    {
        // r1 logged $0.1425 (285); its stop's checks debited $0.025 apart after (50): the header's two debits, 335, not 285.
        [$ds, $s] = $this->after(0.1425);
        $reader = static fn(string $runId): array => $runId === 'r1' ? [0.1425, 0.025] : [];
        $this->assertSame(570.0 + 285 + 50, (new LimitCredits(true, $this->rate, $reader))->spent($ds, $s));
        // Lines that hold less than it logged (a pass given back, its debit none): as logged, 285.
        $this->assertSame(855.0, (new LimitCredits(true, $this->rate, static fn(string $runId): array => [0.0]))->spent($ds, $s));
        // Lines that hold just what it logged: the header's grouping (two debits of its pass end: 214 + 72 = 286).
        $this->assertSame(570.0 + 214 + 72, (new LimitCredits(true, $this->rate, static fn(string $runId): array => [0.1067, 0.0358]))->spent($ds, $s));
    }

    public function test_hosted_counts_the_sessions_content_checks_each_as_its_debit(): void
    {
        // Two checks paid apart, $0.00625 and $0.00868: 13 + 18 credits, each rounded up on its own (ceil(0.01493 / 0.0005) is 30).
        [$ds, $s] = $this->after(0.1425);
        $checks = static fn(SearchState $of): array => $of->id === $s->id ? [0.00625, 0.00868] : [];
        $this->assertSame(570.0 + 285 + 13 + 18, (new LimitCredits(true, $this->rate, null, false, $checks))->spent($ds, $s));
        $this->assertSame(570.0, (new LimitCredits(false, $this->rate, null, false, $checks))->spent($ds, $s), 'self-hosted: no AI read');
        $this->assertSame(570.0, (new LimitCredits(true, null, null, false, $checks))->spent($ds, $s), 'no rate: the page credits, as before');
    }

    public function test_of_reads_the_rate_hosted_only(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        $asked = 0;
        $rates = new class($this->rate, $asked) implements CreditRates {
            public function __construct(private CreditRate $rate, private int &$asked) {}
            public function forDataset(Dataset $ds): ?CreditRate { $this->asked++; return $this->rate; }
        };
        $money = new SearchMoney($this->dir, $rates);
        [$ds, $s] = $this->after();
        putenv('SCOURJET_EDITION=self-hosted');
        $self = LimitCredits::of($ds, $money);
        $this->assertSame([false, 570.0, 0], [$self->hosted, $self->spent($ds, $s), $asked], 'self-hosted, no rate is read');
        putenv('SCOURJET_EDITION=hosted');
        $hosted = LimitCredits::of($ds, $money);
        $this->assertSame([true, 1170.0, 1], [$hosted->hosted, $hosted->spent($ds, $s), $asked]);
        $this->assertSame([570.0, true], [LimitCredits::of($ds, null)->spent($ds, $s), LimitCredits::of($ds, null)->sums($ds, $s, 0, 0, 1000)->withoutAi],
            'hosted with no money wired: no rate, the page credits');
        // A search made over the API (an API key made it, or it holds before its first pass): its guard counts its AI (its
        // allowance, API v2's max_credits), so its internal limits keep the page credits, as API v2 says them; no rate is read.
        foreach ([$ds->with(['origin' => ['created_by' => 'key_abc']]), $ds->with(['search' => $s->with(['limits' => ['hold_first_pass' => true] + $s->limits])->toArray()])] as $api) {
            $basis = LimitCredits::of($api, $money);
            $this->assertSame([570.0, 100.0, false, true, 1], [$basis->spent($api, $s), $basis->estimate(100, 0.025), $basis->sums($api, $s, 100, 0.025, 1000)->withoutAi,
                $basis->fitsCap($api, $s, 570, 0.1425, 1140), $asked], 'made over the API');
        }
    }
}
