<?php
namespace App\Test\Service\Spend;

use App\Lib\Harvester\Domain\{RunStatus, SearchState};
use App\Lib\Harvester\Service\Spend\{SpendCopy, SpendFigure, SpendPricing, SpendSummary};
use PHPUnit\Framework\TestCase;

/** The words of every spend figure: hosted credits and money, self-hosted credits and AI dollars, live, unpriced and the estimate. */
final class SpendCopyTest extends TestCase
{
    use SpendSeeds;

    public function test_a_figure(): void
    {
        $hostedSearch = $this->paid($this->hosted)->search;
        $selfSearch = $this->paid($this->self)->search;
        $hostedLiveRun = $this->live($this->hosted)->run('r2');
        $selfLive = $this->paid($this->self, RunStatus::Running, 'r1')->search;
        $unpriced = $this->paid(new SpendPricing(true, null))->run('r1');

        $this->assertSame('1,004 credits, about $1.00', SpendCopy::figure($hostedSearch), '1,004 x $0.001 = $1.004, at two decimals');
        $this->assertSame('300 credits and $0.37 of AI', SpendCopy::figure($selfSearch));
        $this->assertSame('300 credits and under $0.01 of AI', SpendCopy::figure(new SpendFigure(false, 300, 0.004, 300, null, false, false)));
        $this->assertSame('300 credits', SpendCopy::figure(new SpendFigure(false, 300, 0.0, 300, null, false, false)));
        $this->assertSame('72 credits so far, about $0.07', SpendCopy::figure($hostedLiveRun, soFar: true));
        $this->assertSame('300 credits and $0.37 of AI so far', SpendCopy::figure($selfLive, soFar: true));
        $this->assertSame('300 credits plus AI, not priced yet', SpendCopy::figure($unpriced));
        $this->assertSame('1 credit', SpendCopy::figure(new SpendFigure(false, 1, 0.0, 1, null, false, false)));
        $this->assertSame('1,200 credits', SpendCopy::figure(new SpendFigure(true, 1200, 0.0, 1200, null, false, false)), 'hosted, no AI and no price: no money');
        $this->assertSame('8 credits, under $0.01', SpendCopy::figure(new SpendFigure(true, 8, 0.0, 8, 0.008, false, false)), 'under a cent: said so, never $0.008');
        $this->assertSame('0 credits', SpendCopy::figure(SpendFigure::zero(true)), 'hosted, nothing: no money beside it');
    }

    public function test_only_ai_spent_says_no_zero_credits(): void
    {
        $this->assertSame('$0.05 of AI', SpendCopy::figure(new SpendFigure(false, 0, 0.05, 0, null, false, false)));
        $this->assertSame('$0.05 of AI so far', SpendCopy::figure(new SpendFigure(false, 0, 0.05, 0, null, false, true), soFar: true));
        $this->assertSame('under $0.01 of AI', SpendCopy::figure(new SpendFigure(false, 0, 0.004, 0, null, false, false)));
        $this->assertSame('Next run: about $0.40 of AI', SpendCopy::next(new SpendFigure(false, 0, 0.40, 0, null, false, false)));
        $this->assertSame('0 credits', SpendCopy::figure(SpendFigure::zero(false)), 'nothing at all: the figure still says it');
    }

    public function test_unpriced_says_the_credits_of_the_figure_not_its_rounded_page_sum(): void
    {
        // Two runs of 100.4 page credits each: 100 + 100 credits shown, where round(200.8) would say 201.
        $this->assertSame('200 credits plus AI, not priced yet', SpendCopy::figure(new SpendFigure(true, 200.8, 0.3, 200, null, true, false)));
        $this->assertSame('200 credits so far plus AI, not priced yet', SpendCopy::figure(new SpendFigure(true, 200.8, 0.3, 200, null, true, true), soFar: true));
        $this->assertSame('Next run: about 200 credits plus AI, not priced yet', SpendCopy::next(new SpendFigure(true, 200.8, 0.3, 200, null, true, false)));
    }

    public function test_hosted_only_ai_that_cant_be_priced_says_no_zero_credits(): void
    {
        $aiOnly = new SpendFigure(true, 0.0, 0.05, 0, null, true, false);
        $aiOnlyLive = new SpendFigure(true, 0.0, 0.05, 0, null, true, true);
        $this->assertSame('AI, not priced yet', SpendCopy::figure($aiOnly));
        $this->assertSame('AI so far, not priced yet', SpendCopy::figure($aiOnlyLive, soFar: true));
        $this->assertSame('Next run: AI, not priced yet', SpendCopy::next($aiOnly));
        $this->assertSame('', SpendCopy::perRow($aiOnly, 10), 'no credits to divide');

        // The planning's $0.05 charged with run 1, which read no page, and no price to say it in.
        $s = SpendSummary::compute($this->ds, [$this->aRun('r1', 1, RunStatus::Complete, ['credits' => 0.0, 'llmUsd' => 0.05])], [], [], null, new SpendPricing(true, null));
        $this->assertSame('Spent on AI, not priced yet', SpendCopy::header($s));
        $live = SpendSummary::compute($this->ds, [$this->aRun('r1', 1, RunStatus::Running, [])], [], [$this->event('r1', 1, 0, ['llm_usd' => 0.05])], 'r1', new SpendPricing(true, null));
        $this->assertSame('Spent on AI so far, not priced yet', SpendCopy::header($live));
        $this->assertSame('AI so far, not priced yet', $live->view()['runs']['r1']);
    }

    public function test_the_cost_a_row(): void
    {
        $this->assertSame('25 credits a row, about $0.03', SpendCopy::perRow($this->paid($this->hosted)->search, 40), '1,004 / 40 = 25.1; $1.004 / 40 = $0.0251');
        $this->assertSame('1,004 credits a row, about $1.00', SpendCopy::perRow($this->paid($this->hosted)->search, 1));
        $this->assertSame('10 credits a row, about $0.01', SpendCopy::perRow($this->paid($this->hosted)->search, 100), '$1.004 / 100 = $0.01004');
        $this->assertSame('5 credits a row, under $0.01', SpendCopy::perRow($this->paid($this->hosted)->search, 200), '$1.004 / 200 = $0.00502: under a cent');
        $this->assertSame('7.5 credits a row', SpendCopy::perRow($this->paid($this->self)->search, 40), 'self-hosted: credits only, as before');
        $this->assertSame('10 credits a row plus AI, not priced yet', SpendCopy::perRow($this->paid(new SpendPricing(true, null))->search, 30), '300 / 30');
        $this->assertSame('', SpendCopy::perRow($this->paid($this->hosted)->search, 0), 'no row yet');
        $this->assertSame('', SpendCopy::perRow(SpendFigure::zero(true), 12), 'nothing spent');
    }

    public function test_the_header(): void
    {
        $empty = SpendSummary::compute($this->ds, [], [], [], null, $this->hosted);
        $hostedSummary = $this->paid($this->hosted);
        $hostedLiveSummary = $this->live($this->hosted);
        $hostedPendingOnly = $this->pending($this->hosted);

        $this->assertSame('Nothing spent yet', SpendCopy::header($empty));
        $this->assertSame('Spent 1,004 credits, about $1.00', SpendCopy::header($hostedSummary));
        $this->assertSame('Spent 72 credits so far, about $0.07', SpendCopy::header($hostedLiveSummary));
        // The planning's $0.05, charged when it was done: ceil(0.05 / 0.0005) = 100 credits, 100 x $0.001 = $0.10.
        $this->assertSame('Spent 100 credits on planning, about $0.10', SpendCopy::header($hostedPendingOnly), 'said as spent, never "Nothing spent yet"');
        $this->assertSame('Nothing spent yet', SpendCopy::header(SpendSummary::compute($this->ds, [], [], [], null, new SpendPricing(true, null))), 'no planning: nothing to say');
    }

    /**
     * Planning AI is never hidden: "Nothing spent yet" only when nothing was used at all (walkthrough must-fix 3). It is
     * charged when it is done (the operator's rule of 2026-11-23), so it is said as spent, run or not.
     */
    public function test_the_header_never_hides_the_planning_ai(): void
    {
        // Hosted: the $0.05 charged when it was planned, ceil(0.05 / 0.0005) = 100 credits, its own debit.
        $this->assertSame('Spent 100 credits on planning, about $0.10', SpendCopy::header($this->pending($this->hosted)));
        $this->assertSame('Spent on planning, AI not priced yet', SpendCopy::header($this->pending(new SpendPricing(true, null))),
            'hosted with no price: the planning AI still said, without a figure');
        // Self-hosted: the person's own key paid it.
        $this->assertSame('Spent $0.05 of AI on planning', SpendCopy::header($this->pending($this->self)));
        $this->assertSame('Spent under $0.01 of AI on planning', SpendCopy::header($this->pendingPlanning($this->self, 0.004)));

        // After run 1 (300 page credits, $0.30 of AI: 300 + 600 = 900 credits hosted), a new plan's $0.05 (100): 1,000
        // credits, $1.00: in the total, as charged.
        $r1 = [$this->r1()];
        $this->assertSame('Spent 1,000 credits, about $1.00', SpendCopy::header($this->pending($this->hosted, $r1)));
        $this->assertSame('Spent 300 credits and $0.35 of AI', SpendCopy::header($this->pending($this->self, $r1)), 'self-hosted: in the total, as paid');

        // While planning, nothing charged yet (its first step goes on): nothing to say; an earlier step's charge, said.
        $this->assertSame('Nothing spent yet', SpendCopy::header($this->pendingPlanning($this->hosted, 0.0)));
        $this->assertSame('Nothing spent yet', SpendCopy::header($this->pendingPlanning($this->self, 0.0)));
        $this->assertSame('Spent 40 credits on planning, about $0.04', SpendCopy::header($this->pendingPlanning($this->hosted, 0.02)), 'ceil(0.02 / 0.0005) = 40');
    }

    /** An old record (planned before planning was charged step by step): its planning not charged yet is said as it was promised. */
    public function test_an_old_records_planning_not_charged_yet_is_said_with_the_run_it_goes_with(): void
    {
        $this->assertSame('Planning AI: about 100 credits, charged only when run 1 runs', SpendCopy::header($this->oldPending($this->hosted)));
        $this->assertSame('Planning AI: not priced yet, charged only when run 1 runs', SpendCopy::header($this->oldPending(new SpendPricing(true, null))));
        $this->assertSame('Spent $0.05 of AI on planning', SpendCopy::header($this->oldPending($this->self)), 'self-hosted: paid already');
        $this->assertSame('Spent 900 credits, about $0.90. Planning AI: about 100 credits, charged only when run 2 runs', SpendCopy::header($this->oldPending($this->hosted, [$this->r1()])));
    }

    /** The plan-ready card's line under its cost: what planning used, hosted that it is charged whether the person proceeds or not. */
    public function test_the_plan_cards_planning_line(): void
    {
        $this->assertSame('Planning used 100 credits, charged whether you proceed or not.', SpendCopy::planningUsed($this->pending($this->hosted)));
        $this->assertSame('Planning used $0.05 of AI.', SpendCopy::planningUsed($this->pending($this->self)));
        $this->assertSame('', SpendCopy::planningUsed($this->pending(new SpendPricing(true, null))), 'no price: the header says it');
        $this->assertSame('', SpendCopy::planningUsed($this->pending($this->hosted, planningUsd: 0.0)), 'none used: nothing to say');
        $this->assertSame('', SpendCopy::planningUsed($this->oldPending($this->hosted)), 'an old record\'s, not charged yet: the header says it');
    }

    /** A plan cancelled before its first run: what planning spent said beside "nothing else", never "nothing was spent" (QA A-7). */
    public function test_a_search_cancelled_before_it_ran_says_what_planning_spent(): void
    {
        $this->assertSame('Stopped by you before the first run. Planning used $0.05 of AI; nothing else was read or spent.',
            SpendCopy::cancelledBeforeRun($this->pending($this->self)));
        $this->assertSame('Stopped by you before the first run. Planning used 100 credits; nothing else was read or spent.',
            SpendCopy::cancelledBeforeRun($this->pending($this->hosted)));
        $this->assertSame('Stopped by you before the first run, so nothing was read or spent.',
            SpendCopy::cancelledBeforeRun($this->pending($this->hosted, planningUsd: 0.0)), 'planning used nothing');
        $this->assertSame('Stopped by you before the first run, so nothing was read. Planning used AI, not priced yet.',
            SpendCopy::cancelledBeforeRun($this->pending(new SpendPricing(true, null))), 'hosted with no price: said without a figure');
    }

    public function test_the_next_run(): void
    {
        $hostedSummary = $this->pending($this->hosted);
        $selfSummary = $this->pending($this->self);

        // 410 + ceil(0.40 / 0.0005) = 410 + 800 = 1,210 credits; x $0.001 = $1.21.
        $this->assertSame('Next run: about 1,210 credits (about $1.21)', SpendCopy::next($hostedSummary->next));
        $this->assertSame('Next run: about 410 credits and $0.40 of AI', SpendCopy::next($selfSummary->next));
        $this->assertSame('Next run: about 410 credits plus AI, not priced yet', SpendCopy::next($this->pending(new SpendPricing(true, null))->next));
        $this->assertSame('', SpendCopy::next(null));
    }

    /** The next run's price in each edition's units, and an AI part that can't be estimated said so, never as zero. */
    public function test_an_estimate_in_each_editions_units(): void
    {
        $this->assertSame('1,210 credits (about $1.21)', SpendCopy::price($this->pending($this->hosted)->next));
        $this->assertSame('410 credits and $0.40 of AI', SpendCopy::price($this->pending($this->self)->next));
        $this->assertSame('about 410 credits and $0.40 of AI', SpendCopy::about($this->pending($this->self)->next));
        $this->assertSame('410 credits plus AI, not priced yet', SpendCopy::price($this->pending(new SpendPricing(true, null))->next));

        // No AI figure in the estimate (pending.est_ai_usd and llm_usd both missing): not estimated, never zero.
        $this->assertSame('Next run: about 410 credits (about $0.41), AI cost not estimated', SpendCopy::next($this->pendingNoAi($this->hosted)->next), '410 x $0.001 = $0.41');
        $this->assertSame('Next run: about 410 credits, AI cost not estimated', SpendCopy::next($this->pendingNoAi($this->self)->next));
        $this->assertSame('410 credits, AI cost not estimated', SpendCopy::price($this->pendingNoAi(new SpendPricing(true, null))->next), 'no price and no AI figure: the credits alone, said');

        // An estimate under a cent.
        $this->assertSame('5 credits (under $0.01)', SpendCopy::price(new SpendFigure(true, 5, 0.0, 5, 0.005, false, false)));
        $this->assertSame('30 credits and under $0.01 of AI', SpendCopy::price(new SpendFigure(false, 30, 0.004, 30, null, false, false)));
        $this->assertSame('AI, not priced yet', SpendCopy::about(new SpendFigure(true, 0.0, 0.05, 0, null, true, false)), 'no "about AI"');
        $this->assertSame('under $0.01 of AI', SpendCopy::about(new SpendFigure(false, 0.0, 0.004, 0, null, false, false)), 'no "about under": a bound already');
    }

    /** What finishing takes, in the same units, beside the next run. */
    public function test_what_finishing_takes(): void
    {
        $to = ['credits' => 1900, 'llm_usd' => 0.9, 'seconds' => 3900, 'passes' => 3, 'within_limits' => true];
        // 1,900 + ceil(0.9 / 0.0005) = 1,900 + 1,800 = 3,700 credits; x $0.001 = $3.70.
        $this->assertSame('3,700 credits (about $3.70)', SpendCopy::price($this->pending($this->hosted, [], ['to_finish' => $to])->finish));
        $this->assertSame('1,900 credits and $0.90 of AI', SpendCopy::price($this->pending($this->self, [], ['to_finish' => $to])->finish));
        $this->assertSame('1,900 credits, AI cost not estimated', SpendCopy::price($this->pending($this->self, [], ['to_finish' => ['credits' => 1900, 'passes' => 3]])->finish));
        $this->assertNull($this->pending($this->self)->finish, 'none without one');
        $v = $this->pending($this->self, [], ['to_finish' => $to])->view();
        $this->assertSame(['410 credits and $0.40 of AI', '1,900 credits and $0.90 of AI'], [$v['nextPrice'], $v['finishPrice']]);
        $this->assertSame(['', ''], [($n = SpendSummary::compute($this->ds, [], [], [], null, $this->self)->view())['nextPrice'], $n['finishPrice']]);
    }

    /** Before run 1 the estimate is run 1's ("Run 1, estimated"), never "Next run"; after it, the next run's (walkthrough 8). */
    public function test_the_estimate_names_its_run(): void
    {
        $this->assertSame('Run 1, estimated: about 1,210 credits (about $1.21)', $this->pending($this->hosted)->view()['next']);
        $this->assertSame('Run 1, estimated: about 410 credits and $0.40 of AI', $this->pending($this->self)->view()['next']);
        $this->assertSame('Next run: about 410 credits and $0.40 of AI', $this->pending($this->self, [$this->r1()])->view()['next']);
        $this->assertSame('Run 1, estimated: AI, not priced yet', SpendCopy::next(new SpendFigure(true, 0.0, 0.05, 0, null, true, false), 1));
        $this->assertSame('Next run: about 410 credits and $0.40 of AI', SpendCopy::next($this->pending($this->self)->next, 2));
    }

    /** "about" is the price's own: an estimate with no figure to be about reads without it (5b review: no "about" in templates). */
    public function test_the_estimate_says_about_where_it_reads(): void
    {
        $v = $this->pending($this->self, [], ['to_finish' => ['credits' => 1900, 'llm_usd' => 0.9, 'seconds' => 3900, 'passes' => 3]])->view();
        $this->assertSame(['about 410 credits and $0.40 of AI', 'about 1,900 credits and $0.90 of AI'], [$v['nextAbout'], $v['finishAbout']]);
        $aiOnly = $this->ds->with(['search' => SearchState::fresh([])->with(['status' => 'waiting', 'pending' => ['review' => true, 'est_credits' => 0.0, 'est_ai_usd' => 0.05]])->toArray()]);
        $this->assertSame('AI, not priced yet', SpendSummary::compute($aiOnly, [], [], [], null, new SpendPricing(true, null))->view()['nextAbout']);
        $this->assertSame(['', ''], [($n = SpendSummary::compute($this->ds, [], [], [], null, $this->self)->view())['nextAbout'], $n['finishAbout']]);
    }

    /**
     * The runs under the total (the popover's list, newest first): the run going on "so far", hosted its credits (the money
     * is the total's), self-hosted its credits and AI dollars; none before the first run.
     */
    public function test_the_runs_under_the_total(): void
    {
        $figures = static fn(SpendSummary $s): array => array_column($s->view()['breakdown']['runs'], 'figure');
        $this->assertSame(['72 credits so far'], $figures($this->live($this->hosted)));
        $this->assertSame(['12 credits and $0.03 of AI so far'], $figures($this->live($this->self)));
        $this->assertSame(['1,000 credits'], $figures($this->paid($this->hosted)), 'run 1 alone, not the steering note outside it');
        $this->assertSame(['300 credits and $0.35 of AI'], $figures($this->paid($this->self)));
        $this->assertSame(['300 credits plus AI, not priced yet'], $figures($this->paid(new SpendPricing(true, null))));
        $two = SpendSummary::compute($this->ds, [$this->r1(), $this->aRun('r2', 2, RunStatus::Complete, ['credits' => 40.0])], [], [], null, $this->self);
        $this->assertSame(['40 credits', '300 credits and $0.30 of AI'], $figures($two), 'the newest first, by its number');
        $queued = SpendSummary::compute($this->ds, [$this->aRun('r2', 2, RunStatus::Queued, []), $this->r1()], [], [], 'r2', $this->self);
        $this->assertSame('0 credits so far', $figures($queued)[0], 'a run the page follows while it waits for its slot goes on');
        $stale = SpendSummary::compute($this->ds, [$this->aRun('r2', 2, RunStatus::Running, []), $this->r1()], [], [], null, $this->self);
        $this->assertSame('0 credits', $figures($stale)[0], 'a run record left running that the page does not follow (the search ended): never "so far"');
        $this->assertSame([], $figures($this->pending($this->self)), 'no run yet');
        $this->assertSame(['1 new row', '0 new rows', '1,200 new rows'], [SpendCopy::newRows(1), SpendCopy::newRows(0), SpendCopy::newRows(1200)]);
    }

    /**
     * The one short figure beside the status pill (spec item 19): what the search spent in each edition's units, the money as
     * Dollars::amount says it; before anything is spent, run 1's estimate; else "Nothing spent yet".
     */
    public function test_the_short_figure_beside_the_pill(): void
    {
        $search = static fn(SpendFigure $f, ?SpendFigure $next = null, int $nextRun = 2, float $planning = 0.0): SpendSummary
            => new SpendSummary($f, [], SpendFigure::zero($f->hosted), $next, $planning, null, $nextRun);
        $hostedDone = $search(new SpendFigure(true, 300.0, 0.6315, 1563, 1563 * 0.001, false, false));
        $selfDone = $search(new SpendFigure(false, 570.0, 0.42, 570, null, false, false));
        $selfNoAi = $search(new SpendFigure(false, 570.0, 0.0, 570, null, false, false));
        $selfPlanningOnly = $this->pending($this->self);   // the planning's $0.05 paid, run 1 estimated: something is spent
        $hostedUnpriced = $this->paid(new SpendPricing(true, null));
        $hostedReady = $search(SpendFigure::zero(true), new SpendFigure(true, 420.0, 0.43, 1280, 1280 * 0.001, false, false), 1, 0.05);
        $selfReady = $search(SpendFigure::zero(false), new SpendFigure(false, 420.0, 0.29, 420, null, false, false), 1);
        $hostedPlanning = $this->pendingPlanning($this->hosted, 0.0);   // planning, its first step going on: nothing charged yet

        $this->assertSame('1,563 credits · $1.56', SpendCopy::short($hostedDone), 'money as Dollars::amount says it: 1,563 x $0.001 = $1.563');
        $this->assertSame('570 credits · $0.42 of AI', SpendCopy::short($selfDone));
        $this->assertSame('570 credits', SpendCopy::short($selfNoAi));
        $this->assertSame('$0.05 of AI', SpendCopy::short($selfPlanningOnly));
        $this->assertSame('300 credits · AI not priced yet', SpendCopy::short($hostedUnpriced));
        $this->assertSame('Run 1 about 1,280 credits', SpendCopy::short($hostedReady));
        $this->assertSame('Run 1 about 420 credits · $0.29 of AI', SpendCopy::short($selfReady));
        $this->assertSame('Nothing spent yet', SpendCopy::short($hostedPlanning));
    }

    /** The short figure's edges: never a smaller number said as the total, never "0 credits", the same as view()['short']. */
    public function test_the_pill_says_the_figure_in_a_few_characters_on_one_line(): void
    {
        // Simo, Dec 9: the pill wrapped ("1,170 credits · $0.28" took two lines); abbreviated, it fits one.
        $search = static fn(SpendFigure $f, ?SpendFigure $next = null, int $nextRun = 2, float $planning = 0.0): SpendSummary
            => new SpendSummary($f, [], SpendFigure::zero($f->hosted), $next, $planning, null, $nextRun);
        $this->assertSame('20.9k cr · $5.02', SpendCopy::tiny($search(new SpendFigure(true, 20000.0, 0.0, 20906, 5.0174, false, false))));
        $this->assertSame('9,159 cr · $1.83', SpendCopy::tiny($search(new SpendFigure(true, 300.0, 0.63, 9159, 9159 * 0.0002, false, false))));
        $this->assertSame('570 cr · $0.42 AI', SpendCopy::tiny($search(new SpendFigure(false, 570.0, 0.42, 570, null, false, false))));
        $this->assertSame('$0.05 AI', SpendCopy::tiny($this->pending($this->self)));
        $this->assertSame('300 cr · AI unpriced', SpendCopy::tiny($this->paid(new SpendPricing(true, null))));
        $this->assertSame('Run 1 ~6,433 cr', SpendCopy::tiny($search(SpendFigure::zero(true), new SpendFigure(true, 420.0, 0.43, 6433, 6433 * 0.0002, false, false), 1, 0.05)));
        $this->assertSame('Nothing spent', SpendCopy::tiny($this->pendingPlanning($this->hosted, 0.0)));
        $this->assertSame(SpendCopy::tiny($this->paid($this->hosted)), $this->paid($this->hosted)->view()['tiny']);
        $this->assertSame(['640', '9,159', '10k', '20.9k', '20k', '125k', '1.2M'], array_map([\App\Lib\Account\CostDisplay::class, 'compact'], [640.0, 9159.0, 9999.6, 20906.0, 20000.0, 125400.0, 1234567.0]));
    }

    public function test_the_short_figure_edges(): void
    {
        $search = static fn(SpendFigure $f, ?SpendFigure $next = null, int $nextRun = 2): SpendSummary
            => new SpendSummary($f, [], SpendFigure::zero($f->hosted), $next, 0.0, null, $nextRun);
        $this->assertSame('AI not priced yet', SpendCopy::short($search(new SpendFigure(true, 0.0, 0.05, 0, null, true, false))), 'hosted, the AI alone and unpriced');
        $this->assertSame('8 credits · under $0.01', SpendCopy::short($search(new SpendFigure(true, 8.0, 0.0, 8, 0.008, false, false))));
        $this->assertSame('1,200 credits', SpendCopy::short($search(new SpendFigure(true, 1200.0, 0.0, 1200, null, false, false))), 'hosted, no price: no money');
        $this->assertSame('1 credit', SpendCopy::short($search(new SpendFigure(false, 1.0, 0.0, 1, null, false, false))));
        $this->assertSame('Run 1 about 410 credits · AI not priced yet', SpendCopy::short($this->pending(new SpendPricing(true, null), planningUsd: 0.0)), 'an unpriced estimate says so');
        $this->assertSame('Run 1 about 410 credits · AI not estimated', SpendCopy::short($this->pendingNoAi($this->hosted)), 'no AI figure: never implied in the credits');
        $this->assertSame('Run 1: AI not priced yet', SpendCopy::short($search(SpendFigure::zero(true), new SpendFigure(true, 0.0, 0.05, 0, null, true, false), 1)), 'never "about AI"');
        $this->assertSame('Run 1 about $0.40 of AI', SpendCopy::short($search(SpendFigure::zero(false), new SpendFigure(false, 0.0, 0.40, 0, null, false, false), 1)));
        $this->assertSame('Nothing spent yet', SpendCopy::short($search(SpendFigure::zero(true), new SpendFigure(true, 410.0, 0.0, 410, 0.41, false, false), 2)),
            'an estimate for a later run, nothing spent: nothing said of it here');
        $this->assertSame('72 credits · $0.07', SpendCopy::short($this->live($this->hosted)), 'a run going on: no "so far", the pill says it runs');
        $this->assertSame(SpendCopy::short($this->paid($this->hosted)), $this->paid($this->hosted)->view()['short']);
    }

    /** One plain legend for the units, each edition's (walkthrough 8). */
    public function test_the_legend_of_the_units(): void
    {
        $this->assertSame('Credits include AI', $this->paid($this->hosted)->view()['legend']);
        $this->assertSame('Data provider credits, plus AI from your AI provider', $this->paid($this->self)->view()['legend'], 'short enough for one line of a phone');
        $this->assertSame('Credits include AI', $this->live($this->hosted)->view()['legend'], 'in every state, running too');
    }

    /**
     * An old record's planning line is true whatever happens next: charged with a run going on, else only if the next run
     * runs. A planning charged since is spent: said in the figure whatever happens next.
     */
    public function test_an_old_records_planning_line_is_true_for_a_draft_that_never_runs(): void
    {
        $this->assertSame('Planning AI: about 100 credits, charged with run 1', SpendCopy::header($this->oldPending($this->hosted, [$this->aRun('b', 1, RunStatus::Running, [])])),
            'a run going on: it is charged with that run');
        $this->assertSame('Spent 100 credits on planning, about $0.10', SpendCopy::header($this->pending($this->hosted, [$this->aRun('b', 1, RunStatus::Running, [])])),
            'charged when it was done: a run going on adds nothing of it');
        $stopped = $this->ds->with(['stats' => array_replace($this->ds->stats, ['planning' => ['usd' => 0.01, 'search' => 's1']]),
            'search' => SearchState::fresh([])->with(['status' => 'stopped', 'error' => 'planning_failed'])->toArray()]);
        $this->assertSame('Planning AI: about 20 credits, charged only when run 1 runs', SpendCopy::header(SpendSummary::compute($stopped, [], [], [], null, $this->hosted)),
            'a failed draft: never "charged with run 1" as if run 1 were coming');
    }
}
