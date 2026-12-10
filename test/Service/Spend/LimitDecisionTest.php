<?php
namespace App\Test\Service\Spend;

use App\Lib\Harvester\Domain\SearchState;
use App\Lib\Harvester\Service\Spend\{LimitDecision, SpendPricing, SpendSummary};
use PHPUnit\Framework\TestCase;

/**
 * The limit decision states its arithmetic (checkpoint A, review point 5, walkthrough 2): compact labelled lines, each edition's
 * units, what the limit counts so far and with the run, by how much it goes past this search's limit, and what finishing
 * takes "more". Hosted is a Trial account at $0.001 a credit with a 50% AI margin (SpendSeeds): one AI credit is
 * $0.0005. Every figure is worked out by hand.
 */
final class LimitDecisionTest extends TestCase
{
    use SpendSeeds;

    private const FINISH = ['credits' => 1900, 'llm_usd' => 0.9, 'seconds' => 3900, 'passes' => 3, 'within_limits' => true];

    /** After run 1, waiting before run 2 (640 page credits and $0.31 of AI in 1,320 s), $with changing the state. */
    private function decide(SpendPricing $p, array $with = [], array $pending = [], float $aiSpent = 0.42): ?array
    {
        $s = SearchState::fresh(['ask_credits' => 1000])->with($with + ['status' => 'waiting', 'passes' => 1, 'credits' => 570.0, 'activeSeconds' => 2640,
            'pending' => $pending + ['step' => 'Pass 2', 'est_credits' => 640.0, 'est_ai_usd' => 0.31, 'est_seconds' => 1320.0,
                'crosses' => 'credits', 'to_finish' => self::FINISH]]);
        $view = SpendSummary::compute($this->ds->with(['search' => $s->toArray()]), [$this->r1()], [], [], null, $p)->view();
        return LimitDecision::of($s, $view, 2, $aiSpent, $p);
    }

    public function test_self_hosted_the_credit_limit_with_its_sums(): void
    {
        // The brief's own figures: spent 570, about 640 for run 2: 1,210, which is 210 past the 1,000-credit limit.
        $this->assertSame(['head' => 'Waiting for your OK to start run 2', 'lines' => [
            ['Run 2:', 'about 640 credits and $0.31 of AI, 22 min'],
            ['Credits:', "570 spent, about 1,210 with run 2, 210 past this search's 1,000-credit limit"],
            ['To finish:', 'about 1,900 credits and $0.90 of AI more over 3 runs, 65 min'],
        ], 'newLimit' => ['min' => 571, 'offer' => 2000]], $this->decide($this->self), 'a new limit offered: above what it spent, twice the limit');
    }

    /**
     * Hosted, the credit limit counts the AI too (spec item 23): the line says the sums the run gate compared and kept
     * (pending.limit, SearchLoop by LimitCredits), in the credits shown everywhere, under the one label.
     */
    public function test_hosted_the_credit_limit_counts_the_ai_too(): void
    {
        // 640 + ceil(0.31 / 0.0005) = 640 + 620 = 1,260 credits, $1.26; finishing 1,900 + 1,800 = 3,700, $3.70. The
        // gate kept 570 + ceil(0.42 / 0.0005) = 570 + 840 = 1,410 spent, 1,410 + 1,260 = 2,670 with run 2: 1,670 past 1,000.
        $limit = ['limit' => ['spent' => 1410, 'with' => 2670, 'cap' => 1000]];
        $this->assertSame(['head' => 'Waiting for your OK to start run 2', 'lines' => [
            ['Run 2:', 'about 1,260 credits (about $1.26), 22 min'],
            ['Credits:', "1,410 spent, about 2,670 with run 2, 1,670 past this search's 1,000-credit limit"],
            ['To finish:', 'about 3,700 credits (about $3.70) more over 3 runs, 65 min'],
        ], 'newLimit' => ['min' => 1411, 'offer' => 3000]], $this->decide($this->hosted, [], $limit));
        // Its limit raised while it waits (SearchLoop::adoptLimits): the kept sums against the limit as it is now, 17,330 under 20,000.
        $this->assertSame(['Credits:', "1,410 spent, about 2,670 with run 2, 17,330 under this search's 20,000-credit limit"],
            $this->decide($this->hosted, ['limits' => array_replace(SearchState::defaultLimits(), ['ask_credits' => 20000])], $limit)['lines'][1]);
        // Self-hosted the gate keeps the page credits (570 and 640 more), said the same way.
        $this->assertSame(['Credits:', "570 spent, about 1,210 with run 2, 210 past this search's 1,000-credit limit"],
            $this->decide($this->self, [], ['limit' => ['spent' => 570, 'with' => 1210, 'cap' => 1000]])['lines'][1]);
    }

    /**
     * Hosted, sums the gate made while the balance could not be read are the page credits (release 63's comparison): the line
     * says them, and a plain line after the others says the AI is not counted. Sums with the AI in them say no such line.
     */
    public function test_hosted_sums_without_the_ai_say_so(): void
    {
        $d = $this->decide(new SpendPricing(true, null), [], ['limit' => ['spent' => 570, 'with' => 1210, 'cap' => 1000, 'without_ai' => true]]);
        $this->assertSame(['Credits:', "570 spent, about 1,210 with run 2, 210 past this search's 1,000-credit limit"], $d['lines'][1]);
        $this->assertSame("AI is not counted while the balance can't be read.", $d['note'] ?? null);
        $this->assertArrayNotHasKey('note', $this->decide($this->hosted, [], ['limit' => ['spent' => 1410, 'with' => 2670, 'cap' => 1000]]));
        $this->assertArrayNotHasKey('note', $this->decide($this->hosted, [], ['crosses' => 'time', 'limit' => ['spent' => 570, 'with' => 1210, 'cap' => 1000, 'without_ai' => true]]),
            'only beside the credit line');
    }

    /**
     * Hosted, the limits leave the session's planning out (LimitCredits; it is charged and shown in the header): sums that
     * left some out say the spent is besides planning, so the figures add up to the limit and the header's total is the
     * spent and the planning. With held credits too, both are said.
     */
    public function test_hosted_sums_that_left_the_planning_out_say_so(): void
    {
        $this->assertSame(['Credits:', "855 spent besides planning, about 1,710 with run 2, 710 past this search's 1,000-credit limit"],
            $this->decide($this->hosted, [], ['limit' => ['spent' => 855, 'with' => 1710, 'cap' => 1000, 'planning' => 1785]])['lines'][1]);
        $this->assertSame(['Credits:', "824 spent besides planning and 31 not charged yet, about 1,710 with run 2, 710 past this search's 1,000-credit limit"],
            $this->decide($this->hosted, [], ['limit' => ['spent' => 855, 'with' => 1710, 'cap' => 1000, 'held' => 31, 'planning' => 1785]])['lines'][1]);
    }

    /** A decision saved before the gate kept its sums has none: said as it was then, under the one label in both editions. */
    public function test_a_decision_saved_before_the_sums_were_kept_is_said_as_it_was(): void
    {
        $this->assertSame(['Credits:', "570 spent, about 1,210 with run 2, 210 past this search's 1,000-credit limit"], $this->decide($this->hosted)['lines'][1]);
        $this->assertSame(['Credits:', "570 spent, about 1,210 with run 2, 210 past this search's 1,000-credit limit"], $this->decide($this->self)['lines'][1]);
    }

    public function test_the_ai_limit_in_each_editions_units(): void
    {
        $ai = ['limits' => array_replace(SearchState::defaultLimits(), ['ask_ai_usd' => 0.5])];
        // $0.42 spent and $0.31 more: $0.73, $0.23 past $0.50.
        $this->assertSame(['AI:', "\$0.42 spent, about \$0.73 with run 2, \$0.23 past this search's \$0.50 AI limit"],
            $this->decide($this->self, $ai, ['crosses' => 'ai_cost'])['lines'][1]);
        // ceil(0.42 / 0.0005) = 840; ceil(0.73 / 0.0005) = 1,460; the limit ceil(0.5 / 0.0005) = 1,000; 1,460 - 1,000 = 460.
        $this->assertSame(['AI:', "840 credits spent, about 1,460 with run 2, 460 past this search's 1,000-credit AI limit"],
            $this->decide($this->hosted, $ai, ['crosses' => 'ai_cost'])['lines'][1]);
        $this->assertSame(['AI:', "past this search's AI limit"], $this->decide(new SpendPricing(true, null), $ai, ['crosses' => 'ai_cost'])['lines'][1],
            'no price: no figure, never a wrong one');
    }

    public function test_the_time_limit(): void
    {
        // 44 min so far and 22 more: 66, 6 past 60.
        $this->assertSame(['Time:', "44 min so far, about 66 min with run 2, 6 min past this search's 60-minute limit"],
            $this->decide($this->self, [], ['crosses' => 'time'])['lines'][1]);
    }

    public function test_a_balance_that_could_not_be_read_and_an_allowance(): void
    {
        $this->assertSame(['Balance:', 'could not be read just now'], $this->decide($this->hosted, [], ['crosses' => 'balance'])['lines'][1]);
        $allowance = $this->decide($this->hosted, [], ['decision_id' => 'd1', 'kind' => 'next_pass', 'est_credits' => 1260, 'to_finish' => null]);
        $this->assertSame([['Run 2:', 'about 1,260 credits (about $1.26), 22 min'], ['Limit:', "what was approved for this search doesn't cover run 2"]], $allowance['lines'],
            'its credits hold its AI already (counted once) and its limit is what was approved, not the 1,000-credit one');
    }

    public function test_a_fill_and_finishing_past_the_limits(): void
    {
        $fill = $this->decide($this->self, ['limits' => array_replace(SearchState::defaultLimits(), ['ask_credits' => 600])],
            ['step' => 'Filling Phone', 'fill' => ['phone'], 'est_credits' => 120.0, 'est_ai_usd' => 0.05, 'est_seconds' => 150.0, 'to_finish' => null]);
        $this->assertSame(['head' => 'Waiting for your OK to fill Phone', 'lines' => [
            ['The fill:', 'about 120 credits and $0.05 of AI, 3 min'],
            ['Credits:', "570 spent, about 690 with the fill, 90 past this search's 600-credit limit"],
        ], 'newLimit' => ['min' => 571, 'offer' => 2000]], $fill);
        // 999.6 spent and 0.6 more: past the limit by less than a credit, said as at it, never "0 past".
        $edge = $this->decide($this->self, ['credits' => 999.6], ['est_credits' => 0.6]);
        $this->assertSame(['Credits:', "1,000 spent, about 1,000 with run 2, at this search's 1,000-credit limit"], $edge['lines'][1]);
        $over = $this->decide($this->self, [], ['to_finish' => ['within_limits' => false] + self::FINISH]);
        $this->assertSame(['To finish:', "about 1,900 credits and \$0.90 of AI more over 3 runs, 65 min, more than this search's limits allow"], $over['lines'][2]);
    }

    /**
     * Where the sum stands against the limit is said by the numbers (Task 5c review 1): its limits can be raised while it
     * waits (SearchLoop::adoptLimits), so a run past the old limit may be within the new one: "N under", never "at".
     */
    public function test_a_run_within_a_raised_limit_says_by_how_much_it_is_under(): void
    {
        $raised = static fn(array $l): array => ['limits' => array_replace(SearchState::defaultLimits(), $l)];
        // 570 + 640 = 1,210 against 2,000: 790 under.
        $this->assertSame(['Credits:', "570 spent, about 1,210 with run 2, 790 under this search's 2,000-credit limit"],
            $this->decide($this->self, $raised(['ask_credits' => 2000]))['lines'][1]);
        // 44 + 22 min against 120: 66, 54 min under.
        $this->assertSame(['Time:', "44 min so far, about 66 min with run 2, 54 min under this search's 120-minute limit"],
            $this->decide($this->self, $raised(['ask_seconds' => 7200]), ['crosses' => 'time'])['lines'][1]);
        // $0.73 against $1.00: $0.27 under; hosted 1,460 against ceil(1 / 0.0005) = 2,000: 540 under.
        $this->assertSame(['AI:', "\$0.42 spent, about \$0.73 with run 2, \$0.27 under this search's \$1.00 AI limit"],
            $this->decide($this->self, $raised(['ask_ai_usd' => 1.0]), ['crosses' => 'ai_cost'])['lines'][1]);
        $this->assertSame(['AI:', "840 credits spent, about 1,460 with run 2, 540 under this search's 2,000-credit AI limit"],
            $this->decide($this->hosted, $raised(['ask_ai_usd' => 1.0]), ['crosses' => 'ai_cost'])['lines'][1]);
        $this->assertSame(['AI:', "within this search's AI limit"], $this->decide(new SpendPricing(true, null), $raised(['ask_ai_usd' => 1.0]), ['crosses' => 'ai_cost'])['lines'][1],
            'no price: where it stands, with no figure');
        // As shown: 999.4 + 1.2 = 1,000.6, shown 1,001: 1 past; 999.4 + 0.5 = 999.9, shown 1,000: at.
        $this->assertSame(['Credits:', "999 spent, about 1,001 with run 2, 1 past this search's 1,000-credit limit"], $this->decide($this->self, ['credits' => 999.4], ['est_credits' => 1.2])['lines'][1]);
        $this->assertSame(['Credits:', "999 spent, about 1,000 with run 2, at this search's 1,000-credit limit"], $this->decide($this->self, ['credits' => 999.4], ['est_credits' => 0.5])['lines'][1]);
    }

    /**
     * The relation is the one the figures shown imply (Task 5c review round 2): the sum as shown less the limit as shown,
     * minutes rounded up as they are said, credits and dollars as they are said, never a part-minute rounded another way.
     */
    public function test_the_relation_is_the_one_the_figures_shown_imply(): void
    {
        $time = fn(int $more): array => $this->decide($this->self, [], ['crosses' => 'time', 'est_seconds' => (float) $more])['lines'][1];
        // 2,640 + 1,030 = 3,670 s: 62 min shown (61.2 up), 62 - 60 = 2 past (never "1 min past" from 61.2 rounded).
        $this->assertSame(['Time:', "44 min so far, about 62 min with run 2, 2 min past this search's 60-minute limit"], $time(1030));
        // 2,640 + 910 = 3,550 s: 60 min shown (59.2 up): at the limit (never "1 min under").
        $this->assertSame(['Time:', "44 min so far, about 60 min with run 2, at this search's 60-minute limit"], $time(910));
        // 2,640 + 980 = 3,620 s: 61 min shown (60.3 up): 1 past.
        $this->assertSame(['Time:', "44 min so far, about 61 min with run 2, 1 min past this search's 60-minute limit"], $time(980));
        // Credits as shown, rounded: 999.4 + 0.05 = 999.45, shown 999: 1 under; 999.4 + 0.5 = 999.9, shown 1,000: at.
        $credits = fn(float $more): array => $this->decide($this->self, ['credits' => 999.4], ['est_credits' => $more])['lines'][1];
        $this->assertSame(['Credits:', "999 spent, about 999 with run 2, 1 under this search's 1,000-credit limit"], $credits(0.05));
        $this->assertSame(['Credits:', "999 spent, about 1,000 with run 2, at this search's 1,000-credit limit"], $credits(0.5));
        // Dollars as shown, to the cent: $0.42 + $0.0849 = $0.5049, shown $0.50: at $0.50; + $0.0851 = $0.5051, shown $0.51: $0.01 past.
        $ai = fn(float $more): array => $this->decide($this->self, ['limits' => array_replace(SearchState::defaultLimits(), ['ask_ai_usd' => 0.5])],
            ['crosses' => 'ai_cost', 'est_ai_usd' => $more])['lines'][1];
        $this->assertSame(['AI:', "\$0.42 spent, about \$0.50 with run 2, at this search's \$0.50 AI limit"], $ai(0.0849));
        $this->assertSame(['AI:', "\$0.42 spent, about \$0.51 with run 2, \$0.01 past this search's \$0.50 AI limit"], $ai(0.0851));
    }

    public function test_none_unless_the_search_waits_on_a_limit(): void
    {
        $this->assertNull(LimitDecision::of(SearchState::fresh([]), [], 1, 0.0, $this->self), 'no pending');
        $this->assertNull($this->decide($this->self, [], ['review' => true]), 'the plan card says its own');
        $this->assertNull($this->decide($this->self, [], ['question' => ['text' => 'Which?']]), 'a question');
    }
}
