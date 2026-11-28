<?php
namespace App\Test\Service\Spend;

use App\Lib\Harvester\Domain\{RunStatus, SearchState};
use App\Lib\Harvester\Service\Spend\{SpendCopy, SpendPricing, SpendSummary};
use PHPUnit\Framework\TestCase;

/**
 * The spend of a search and of each run, read from its cost lines (and the live pass's events) as the bill counts it:
 * hosted, a run's AI and the planning charged with it are one debit and each action its own, every debit rounded up to
 * whole credits; self-hosted, page credits and every AI dollar. The expected figures are worked out by hand from the
 * lines: one AI credit is $0.0005 (SpendSeeds).
 */
final class SpendSummaryTest extends TestCase
{
    use SpendSeeds;

    public function test_hosted_a_runs_ai_and_the_planning_charged_with_it_are_one_debit_and_each_action_its_own(): void
    {
        $hostedSummary = $this->paid($this->hosted);
        $this->assertSame(1000, $hostedSummary->run('r1')->credits, '300 + ceil(0.35 / 0.0005)');
        $this->assertSame(4, $hostedSummary->outsideRuns->credits, 'ceil(0.002 / 0.0005); absorbed and held lines left out');
        $this->assertSame(1004, $hostedSummary->search->credits);
        $this->assertEqualsWithDelta(1.004, $hostedSummary->search->money, 1e-9);
        $this->assertFalse($hostedSummary->search->unpriced);
        $this->assertFalse($hostedSummary->search->live);
    }

    public function test_self_hosted_counts_page_credits_and_every_ai_dollar(): void
    {
        $selfSummary = $this->paid($this->self);
        $this->assertSame(300, $selfSummary->search->credits);
        $this->assertEqualsWithDelta(0.367, $selfSummary->search->aiUsd, 1e-9, 'absorbed and held count: the person\'s own key paid');
        $this->assertNull($selfSummary->search->money);
        $this->assertEqualsWithDelta(0.35, $selfSummary->run('r1')->aiUsd, 1e-9);
    }

    public function test_a_live_run_counts_its_events_until_its_lines_land(): void
    {
        $hostedLiveSummary = $this->live($this->hosted);
        $this->assertSame(12 + 60, $hostedLiveSummary->run('r2')->credits, 'page max(5, 12, 12); AI ceil(0.03 / 0.0005)');
        $this->assertTrue($hostedLiveSummary->run('r2')->live);
        $this->assertTrue($hostedLiveSummary->search->live);

        // The pass ends: its page lines (5 + 7) and its AI line ($0.03) have landed. The figure holds, never dips.
        $done = SpendSummary::compute($this->ds, [$this->aRun('r2', 1, RunStatus::Complete, ['credits' => 12.0, 'llmUsd' => 0.03])],
            [$this->line('r2', 'ujeebu', 'discover:page', 5), $this->line('r2', 'ujeebu', 'discover:page', 7), $this->line('r2', 'LLM', 'llm:tokens', 30)],
            [], null, $this->hosted);
        $this->assertSame(72, $done->run('r2')->credits);
        $this->assertFalse($done->run('r2')->live);

        $selfLiveSummary = $this->live($this->self);
        $this->assertSame(12, $selfLiveSummary->run('r2')->credits);
        $this->assertEqualsWithDelta(0.03, $selfLiveSummary->run('r2')->aiUsd, 1e-9);
    }

    public function test_a_run_named_live_that_has_ended_counts_its_lines(): void
    {
        $events = [$this->event('r2', 1, 5, ['credits_total' => 900.0, 'llm_usd' => 0.5])];
        $s = SpendSummary::compute($this->ds, [$this->aRun('r2', 1, RunStatus::Complete, ['credits' => 5.0])],
            [$this->line('r2', 'ujeebu', 'discover:page', 5)], $events, 'r2', $this->self);
        $this->assertSame(5, $s->run('r2')->credits, 'only a run going on reads its events');
        $this->assertFalse($s->run('r2')->live);
    }

    public function test_hosted_without_a_price_says_the_ai_is_not_priced(): void
    {
        $unpricedSummary = $this->paid(new SpendPricing(true, null));
        $this->assertSame(300, $unpricedSummary->run('r1')->credits);
        $this->assertTrue($unpricedSummary->run('r1')->unpriced);
        $this->assertNull($unpricedSummary->run('r1')->money);
        $this->assertTrue($unpricedSummary->search->unpriced);
        $this->assertNull($unpricedSummary->search->money);
    }

    public function test_old_and_odd_runs_still_count(): void
    {
        $r0 = $this->aRun('r0', 1, RunStatus::Complete, ['credits' => 40.0]);   // before the ledger: no line
        // A pass the person stopped: its worker was killed before its summary had credits; the stop wrote its AI line.
        $r3 = $this->aRun('r3', 2, RunStatus::Halted, ['llmUsd' => 0.1, 'stopBilled' => true]);
        $lines = [$this->line('r3', 'ujeebu', 'discover:page', 200), $this->line('r3', 'LLM', 'llm:tokens', 100),
            $this->line('gone', 'ujeebu', 'discover:page', 25)];   // a run Start over deleted
        $selfSummary = SpendSummary::compute($this->ds, [$r0, $r3], $lines, [], null, $this->self);
        $this->assertSame(40.0, $selfSummary->run('r0')->pageCredits);
        $this->assertSame(200.0, $selfSummary->run('r3')->pageCredits);
        $this->assertEqualsWithDelta(0.1, $selfSummary->run('r3')->aiUsd, 1e-9);
        $this->assertSame(25.0, $selfSummary->outsideRuns->pageCredits);
        $this->assertSame(265, $selfSummary->search->credits);

        $hostedSummary = SpendSummary::compute($this->ds, [$r0, $r3], $lines, [], null, $this->hosted);
        $this->assertSame(40, $hostedSummary->run('r0')->credits);
        $this->assertSame(200 + 200, $hostedSummary->run('r3')->credits, 'ceil(0.1 / 0.0005)');
        $this->assertSame(0, $hostedSummary->run('nope')->credits, 'an unknown run spent nothing');
    }

    public function test_a_run_with_no_line_and_no_summary_credits_counts_what_the_search_logged_of_it(): void
    {
        // A pass reaped before it wrote its summary or a line: the search measured it from its events when it folded it
        // (SearchLoop::fold, passLog). The Runs view and the command center's block read it so, one rule.
        $reaped = $this->aRun('r4', 1, RunStatus::Halted, []);
        $kept = $this->aRun('r5', 2, RunStatus::Complete, ['credits' => 40.0]);
        $search = SearchState::fresh([])->with(['status' => 'done', 'passLog' => [
            'r4' => ['rows' => 3, 'credits' => 25.0, 'seconds' => 60, 'llm_usd' => 0.02],
            'r5' => ['rows' => 2, 'credits' => 99.0, 'seconds' => 60]]])->toArray();
        $ds = $this->ds->with(['search' => $search]);

        $self = SpendSummary::compute($ds, [$reaped, $kept], [], [], null, $this->self);
        $this->assertSame(25.0, $self->run('r4')->pageCredits, 'what the search logged of the pass');
        $this->assertEqualsWithDelta(0.02, $self->run('r4')->aiUsd, 1e-9);
        $this->assertSame(40.0, $self->run('r5')->pageCredits, 'its own summary first');
        $this->assertSame(65, $self->search->credits);

        $withLines = SpendSummary::compute($ds, [$reaped], [$this->line('r4', 'ujeebu', 'discover:page', 30)], [], null, $this->self);
        $this->assertSame(30.0, $withLines->run('r4')->pageCredits, 'its lines, once it has any');
        $live = $this->aRun('r4', 1, RunStatus::Running, []);
        $this->assertSame(0.0, SpendSummary::compute($ds, [$live], [], [], 'r4', $this->self)->run('r4')->pageCredits, 'going on: its events');

        $hosted = SpendSummary::compute($ds, [$reaped], [], [], null, $this->hosted);
        $this->assertSame(25 + 40, $hosted->run('r4')->credits, '25 + ceil(0.02 / 0.0005)');
    }

    public function test_hosted_an_old_run_with_no_line_counts_its_summary_ai(): void
    {
        $s = SpendSummary::compute($this->ds, [$this->r1()], [], [], null, $this->hosted);
        $this->assertSame(300 + 600, $s->run('r1')->credits, '300 + ceil(0.30 / 0.0005)');
    }

    public function test_hosted_each_action_of_a_run_is_a_debit_of_its_own(): void
    {
        // $0.0006 each: 1.2 AI credits, so 2 each as three debits (6), where one debit would be 4.
        $lines = [$this->line('r1', 'LLM', 'llm:tokens', 0.6), $this->line('r1', 'LLM', 'llm:assist:steer', 0.6, 'ai_s1'),
            $this->line('r1', 'LLM', 'llm:policy', 0.6, 'ai_policy_p1')];
        $s = SpendSummary::compute($this->ds, [$this->r1()], $lines, [], null, $this->hosted);
        $this->assertSame(6, $s->run('r1')->credits);
    }

    public function test_hosted_a_pass_given_back_is_billed_none_of_its_ai(): void
    {
        // Failed before storing a row: its debit ($0.03 of AI and the $0.05 of planning charged with it) is given back
        // (HostedPassBilling). Its page credits (10) are Ujeebu's own; the marks read at its start ($0.002) were their own
        // debit, never given back: ceil(0.002 / 0.0005) = 4.
        $lines = [$this->line('r1', 'ujeebu', 'discover:page', 10), $this->line('r1', 'LLM', 'llm:tokens', 30), $this->line('r1', 'LLM', 'llm:planning', 50),
            $this->line('r1', 'LLM', 'llm:assist:marks', 2, 'ai_marks_r1')];
        $failed = $this->aRun('r1', 1, RunStatus::Failed, ['newRows' => 0, 'llmUsd' => 0.03]);
        $this->assertSame(10 + 4, SpendSummary::compute($this->ds, [$failed], $lines, [], null, $this->hosted)->run('r1')->credits);
        $self = SpendSummary::compute($this->ds, [$failed], $lines, [], null, $this->self);
        $this->assertSame(10, $self->run('r1')->credits);
        $this->assertEqualsWithDelta(0.082, $self->run('r1')->aiUsd, 1e-9, 'self-hosted: the person\'s own key paid it all');
        // One that stored rows before it failed keeps its debit: 10 + ceil(0.08 / 0.0005) = 10 + 160, and the marks' 4.
        $kept = $this->aRun('r1', 1, RunStatus::Failed, ['newRows' => 3, 'llmUsd' => 0.03]);
        $this->assertSame(10 + 160 + 4, SpendSummary::compute($this->ds, [$kept], $lines, [], null, $this->hosted)->run('r1')->credits);
    }

    public function test_hosted_a_stopped_passs_checks_debited_apart_are_a_debit_of_their_own(): void
    {
        // Stopped with $0.200017 of AI, debited at the Stop: 400.034 credits, so 401. Its checks after the stop used $0.0102,
        // debited apart (endFilters.debited_usd): 20.4, so 21. Billed 422; one debit of $0.210217 would be 421.
        $lines = [$this->line('r1', 'LLM', 'llm:tokens', 200.017), $this->line('r1', 'LLM', 'llm:tokens', 10.2)];
        $stopped = $this->aRun('r1', 1, RunStatus::Halted, ['llmUsd' => 0.210217, 'stopBilled' => true, 'endFilters' => ['state' => 'done', 'debited_usd' => 0.0102]]);
        $this->assertSame(422, SpendSummary::compute($this->ds, [$stopped], $lines, [], null, $this->hosted)->run('r1')->credits);
        $this->assertEqualsWithDelta(0.210217, SpendSummary::compute($this->ds, [$stopped], $lines, [], null, $this->self)->run('r1')->aiUsd, 1e-9, 'self-hosted: the same dollars');
        // With nothing debited apart (its checks asked no AI), it is one debit as before.
        $plain = $this->aRun('r1', 1, RunStatus::Halted, ['llmUsd' => 0.210217, 'stopBilled' => true]);
        $this->assertSame(421, SpendSummary::compute($this->ds, [$plain], $lines, [], null, $this->hosted)->run('r1')->credits);
    }

    public function test_hosted_each_remainder_a_pass_end_debited_is_a_debit_of_its_own(): void
    {
        // Stopped with $0.200017 of AI, debited at the Stop: 400.034 credits, so 401. Its pass end ran twice (a crash after
        // its first debit, before it said done), each time debiting what was left (endFilters.debits_usd): $0.007208 each,
        // 14.416 credits, so 15 each. Billed 401 + 15 + 15 = 431; the two as one ($0.014416: 28.832, so 29) is 430.
        $lines = [$this->line('r1', 'LLM', 'llm:tokens', 200.017), $this->line('r1', 'LLM', 'llm:tokens', 7.208), $this->line('r1', 'LLM', 'llm:tokens', 7.208)];
        $run = fn(array $endFilters) => $this->aRun('r1', 1, RunStatus::Halted, ['llmUsd' => 0.214433, 'stopBilled' => true, 'endFilters' => ['state' => 'done'] + $endFilters]);
        $twice = $run(['debited_usd' => 0.014416, 'debits_usd' => [0.007208, 0.007208]]);
        $this->assertSame(431, SpendSummary::compute($this->ds, [$twice], $lines, [], null, $this->hosted)->run('r1')->credits);
        // A run an older release wrote has the sum alone: one debit apart, as it says.
        $this->assertSame(430, SpendSummary::compute($this->ds, [$run(['debited_usd' => 0.014416])], $lines, [], null, $this->hosted)->run('r1')->credits);
        // Its first remainder written by an older release, its second listed: what the list does not hold is a debit of its own.
        $this->assertSame(431, SpendSummary::compute($this->ds, [$run(['debited_usd' => 0.014416, 'debits_usd' => [0.007208]])], $lines, [], null, $this->hosted)->run('r1')->credits);
        $this->assertEqualsWithDelta(0.214433, SpendSummary::compute($this->ds, [$twice], $lines, [], null, $this->self)->run('r1')->aiUsd, 1e-9, 'self-hosted: the same dollars');
    }

    public function test_hosted_ai_is_priced_at_the_six_places_its_debit_is_stored_at(): void
    {
        // A content check of $0.5000004: its debit is stored at $0.5 (BillingOutbox, six places), 1,000 AI credits exactly,
        // so Ujeebu bills 1,000. Priced at the line's own dollars it would be 1,000.0008, so 1,001.
        $check = [$this->line('', 'LLM', 'llm:policy', 500.0004, 'ai_policy_p1')];
        $this->assertSame(1000, SpendSummary::compute($this->ds, [], $check, [], null, $this->hosted)->outsideRuns->credits);
        // A run's AI too: $1.0000003 is debited as $1, 2,000 credits (2,000.0006 at its own dollars, so 2,001).
        $pass = [$this->line('r1', 'LLM', 'llm:tokens', 1000.0003)];
        $this->assertSame(2000, SpendSummary::compute($this->ds, [$this->aRun('r1', 1, RunStatus::Complete, ['llmUsd' => 1.0000003])], $pass, [], null, $this->hosted)->run('r1')->credits);
        $this->assertEqualsWithDelta(0.5000004, SpendSummary::compute($this->ds, [], $check, [], null, $this->self)->search->aiUsd, 1e-12, 'self-hosted: its own dollars');
    }

    public function test_hosted_a_deleted_runs_ai_is_one_debit_as_it_was_billed(): void
    {
        // $0.2502 each: 501 credits as two debits, 501 + 501 = 1,002; billed as one pass debit, ceil(0.5004 / 0.0005) = 1,001.
        $lines = [$this->line('gone', 'LLM', 'llm:tokens', 250.2), $this->line('gone', 'LLM', 'llm:planning', 250.2)];
        $s = SpendSummary::compute($this->ds, [], $lines, [], null, $this->hosted);
        $this->assertSame(1001, $s->outsideRuns->credits);
        $this->assertSame(1001, $s->search->credits);
    }

    /** The operator's rule of 2026-11-23: the planning is charged when it is done, so it is spent, a group of its own (rule 7). */
    public function test_planning_charged_when_it_is_done_and_the_next_runs_estimate(): void
    {
        $hostedSummary = $this->pending($this->hosted);
        $selfSummary = $this->pending($this->self);
        $this->assertSame(0.0, $hostedSummary->planningPendingUsd, 'nothing waits for a run');
        $this->assertSame(100, $hostedSummary->search->credits, 'hosted: its own debit, ceil(0.05 / 0.0005)');
        $this->assertSame(100, $hostedSummary->outsideRuns->credits, 'of no run');
        $this->assertEqualsWithDelta(0.05, $hostedSummary->search->aiUsd, 1e-9);
        $this->assertEqualsWithDelta(0.05, $selfSummary->search->aiUsd, 1e-9, 'self-hosted: the person\'s own key paid it');
        $this->assertTrue($hostedSummary->onlyPlanning());
        $this->assertSame(100, $hostedSummary->planningPart()?->credits);
        $this->assertSame(1210, $hostedSummary->next->credits, '410 + ceil(0.40 / 0.0005): the run alone');
        $this->assertSame(1, $hostedSummary->nextRun);
        $unpriced = $this->pending(new SpendPricing(true, null));
        $this->assertTrue($unpriced->search->unpriced);
        $this->assertSame(410, $unpriced->next->credits);
    }

    /** An old record (planned before planning was charged step by step): its planning not charged yet, kept apart hosted. */
    public function test_an_old_records_planning_not_charged_yet_and_the_next_runs_estimate(): void
    {
        $hostedSummary = $this->oldPending($this->hosted);
        $selfSummary = $this->oldPending($this->self);
        $this->assertSame(100, $hostedSummary->planningPendingCredits, 'ceil(0.05 / 0.0005)');
        $this->assertEqualsWithDelta(0.05, $hostedSummary->planningPendingUsd, 1e-9);
        $this->assertSame(0, $hostedSummary->search->credits, 'hosted: not charged unless run 1 runs');
        $this->assertEqualsWithDelta(0.0, $hostedSummary->search->aiUsd, 1e-9);
        $this->assertEqualsWithDelta(0.05, $selfSummary->search->aiUsd, 1e-9, 'self-hosted: the person\'s own key paid it');
        $this->assertSame(1210, $hostedSummary->next->credits, '410 + ceil(0.40 / 0.0005)');
        $this->assertSame(410, $selfSummary->next->credits);
        $this->assertEqualsWithDelta(0.40, $selfSummary->next->aiUsd, 1e-9);
        $this->assertSame(1, $hostedSummary->nextRun);

        $unpriced = $this->oldPending(new SpendPricing(true, null));
        $this->assertNull($unpriced->planningPendingCredits);
        $this->assertSame(410, $unpriced->next->credits);
        $this->assertTrue($unpriced->next->unpriced);
        $this->assertNull($unpriced->next->money);
    }

    public function test_the_next_run_is_numbered_after_the_newest(): void
    {
        $s = $this->pending($this->hosted, [$this->aRun('a', 2, RunStatus::Complete, []), $this->aRun('b', 1, RunStatus::Complete, [])]);
        $this->assertSame(3, $s->nextRun);
    }

    public function test_while_a_run_goes_on_an_old_records_planning_not_charged_yet_goes_with_it(): void
    {
        // The planning is charged when the pass going on now is folded in, so the header must not name the run after it.
        $s = $this->oldPending($this->hosted, [$this->aRun('b', 1, RunStatus::Running, [])]);
        $this->assertSame(1, $s->nextRun);
    }

    public function test_no_estimate_unless_the_search_waits_with_one(): void
    {
        $this->assertNull($this->paid($this->hosted)->next, 'no search state');
        $running = $this->ds->with(['search' => SearchState::fresh([])->with(['status' => 'running', 'pending' => ['est_credits' => 10.0]])->toArray()]);
        $this->assertNull(SpendSummary::compute($running, [], [], [], null, $this->hosted)->next);
    }

    /** Rule 5's runs, told apart: those with no line at all that don't go on, read from their summaries (Usage counts them so). */
    public function test_the_runs_read_from_their_summaries_are_told_apart(): void
    {
        $older = $this->aRun('r1', 1, RunStatus::Complete, ['credits' => 570.0, 'llmUsd' => 0.42]);   // no line: rule 5
        $lined = $this->aRun('r2', 2, RunStatus::Complete, ['credits' => 999.0, 'llmUsd' => 9.0]);    // its lines, never its summary
        $live = $this->aRun('r3', 3, RunStatus::Running, []);                                         // going on, no line yet
        $lines = [$this->line('r2', 'ujeebu', 'discover:page', 40), $this->line('r2', 'LLM', 'llm:tokens', 20)];
        $runs = [$live, $lined, $older];

        // Hosted: 570 + ceil(0.42 / 0.0005) = 570 + 840 = 1,410 credits, as run 1's block says it.
        $h = SpendSummary::compute($this->ds, $runs, $lines, [$this->event('r3', 1, 5, ['credits_total' => 5.0])], 'r3', $this->hosted);
        $this->assertSame(1410, $h->fromSummaries()->credits);
        $this->assertSame($h->run('r1')->credits, $h->fromSummaries()->credits);
        // Self-hosted: its 570 page credits and $0.42 of AI.
        $s = SpendSummary::compute($this->ds, $runs, $lines, [], null, $this->self);
        $this->assertSame([570, 0.42], [$s->fromSummaries()->credits, round($s->fromSummaries()->aiUsd, 6)], 'a live run with no line is not one of them, live or not followed');
        $this->assertTrue(SpendSummary::compute($this->ds, [$lined], $lines, [], null, $this->self)->fromSummaries()->isZero(), 'none: zero');
    }

    public function test_for_run_is_the_figure_of_one_run(): void
    {
        $f = SpendSummary::forRun($this->r1(), $this->paidLines(), [], false, $this->hosted, ['ai_h1']);
        $this->assertSame(1000, $f->credits, 'the lines of other runs and outside runs are not its own');
        $this->assertEqualsWithDelta(300.0, $f->pageCredits, 1e-9);
        $this->assertEqualsWithDelta(0.35, $f->aiUsd, 1e-9);
    }

    public function test_the_view_holds_the_words_every_place_shows_and_the_figures_behind_them(): void
    {
        $v = $this->paid($this->hosted)->view(40);
        $this->assertSame('Spent 1,004 credits, about $1.00', $v['line']);
        $this->assertSame('1,004 credits, about $1.00', $v['searchText']);
        $this->assertSame(['r1' => '1,000 credits, about $1.00'], $v['runs'], '1,000 x $0.001 = $1.00');
        $this->assertNull($v['liveRun']);
        $this->assertSame('', $v['next']);
        $this->assertNull($v['nextFigure']);
        $this->assertSame('25 credits a row, about $0.03', $v['perRow']);
        $this->assertSame(1004, $v['search']['credits']);
        $this->assertEqualsWithDelta(0.352, $v['search']['aiUsd'], 1e-9, 'run 1\'s $0.35 and the steering note\'s $0.002; absorbed and held left out');
        $this->assertEqualsWithDelta(1.004, $v['search']['money'], 1e-9);
        $this->assertFalse($v['search']['unpriced']);

        $live = $this->live($this->hosted)->view(0);
        $this->assertSame('r2', $live['liveRun']);
        $this->assertSame(['r2' => '72 credits so far, about $0.07'], $live['runs']);
        $this->assertSame('Spent 72 credits so far, about $0.07', $live['line']);
        $this->assertSame('', $live['perRow'], 'no row yet');

        $pending = $this->pending($this->self)->view(0);
        $this->assertSame('Spent $0.05 of AI on planning', $pending['line']);
        $this->assertSame('Run 1, estimated: about 410 credits and $0.40 of AI', $pending['next'], 'before run 1: run 1, never "next run"');
        $this->assertSame(410, $pending['nextFigure']['credits']);
        $this->assertEqualsWithDelta(0.40, $pending['nextFigure']['aiUsd'], 1e-9);
        $this->assertNull($pending['nextFigure']['money']);

        $unpriced = $this->paid(new SpendPricing(true, null))->view(30);
        $this->assertSame('Spent 300 credits plus AI, not priced yet', $unpriced['line']);
        $this->assertSame('10 credits a row plus AI, not priced yet', $unpriced['perRow']);
        $this->assertTrue($unpriced['search']['unpriced']);
        $this->assertNull($unpriced['search']['money']);
    }

    public function test_the_views_signature_moves_with_what_it_says(): void
    {
        $this->assertSame($this->paid($this->hosted)->view(40)['signature'], $this->paid($this->hosted)->view(40)['signature']);
        $this->assertNotSame($this->paid($this->hosted)->view(40)['signature'], $this->paid($this->hosted)->view(41)['signature'], 'the cost a row');
        $this->assertNotSame($this->paid($this->hosted)->view(0)['signature'], $this->paid($this->self)->view(0)['signature']);
        $this->assertNotSame($this->pending($this->hosted)->view(0)['signature'], $this->pending($this->hosted, [$this->aRun('a', 1, RunStatus::Complete, [])])->view(0)['signature'], 'a run block more');
    }

    /**
     * A search made with an allowance (over the API) waits on a decision whose estimate is already in credits with its AI
     * in them (SearchLoop::decisionPending: page credits plus the AI at the allowance's rate); its est_ai_usd is said
     * beside it for the card only. The AI is counted once: never its dollars again on top (5b concern 1).
     */
    public function test_an_estimate_made_with_an_allowance_counts_its_ai_once(): void
    {
        // 1,210 credits all in (410 page credits and $0.40 of AI); finishing 3,700 all in, over 3 runs.
        $search = SearchState::fresh([])->with(['status' => 'waiting', 'pending' => ['decision_id' => 'd1', 'kind' => 'next_pass', 'crosses' => 'credits',
            'est_credits' => 1210, 'est_ai_usd' => 0.40, 'llm_usd' => 0.40, 'to_finish' => ['credits' => 3700, 'passes' => 3, 'within_limits' => true]]])->toArray();
        $s = SpendSummary::compute($this->ds->with(['search' => $search]), [], [], [], null, $this->hosted);
        $this->assertSame(1210, $s->next->credits, 'never 1,210 + ceil(0.40 / 0.0005) = 2,010');
        $this->assertEqualsWithDelta(1210 * 0.001, $s->next->money, 1e-9);
        $this->assertFalse($s->next->aiUnknown);
        $this->assertFalse($s->next->unpriced);
        $this->assertSame(3700, $s->finish->credits, 'finishing too: its AI is in its credits');
        $this->assertFalse($s->finish->aiUnknown, 'an all-in figure is never "AI cost not estimated"');
        $this->assertSame(['1,210 credits (about $1.21)', '3,700 credits (about $3.70)'], [$s->view()['nextPrice'], $s->view()['finishPrice']]);
        // A first decision holds the planning already spent (planning_credits): the header says it, the estimate leaves it out.
        $first = SearchState::fresh([])->with(['status' => 'waiting', 'pending' => ['decision_id' => 'd0', 'kind' => 'first_pass', 'review' => true,
            'planning_credits' => 100, 'est_credits' => 1310, 'est_ai_usd' => 0.40, 'to_finish' => ['credits' => 3800, 'passes' => 3, 'within_limits' => true]]])->toArray();
        $f = SpendSummary::compute($this->ds->with(['search' => $first, 'stats' => array_replace($this->ds->stats, ['planning' => ['usd' => 0.05, 'search' => 's1']])]), [], [], [], null, $this->hosted);
        $this->assertSame([1210, 3700], [$f->next->credits, $f->finish->credits], '1,310 - 100 and 3,800 - 100: the planning once, in the header');
        $this->assertSame('Planning AI: about 100 credits, charged only when run 1 runs', SpendCopy::header($f));
        // Without the decision, the same pending's credits are page credits and its AI is added once, as before.
        $plain = $this->pending($this->hosted);
        $this->assertSame(1210, $plain->next->credits, '410 + 800');
    }

    /** An estimate made elsewhere (Retry's, a fill's) priced as the next run's is: SpendSummary::priced. */
    public function test_an_estimate_is_priced_in_the_editions_units(): void
    {
        $this->assertSame(1210, SpendSummary::priced($this->hosted, 410.0, 0.40)->credits);
        $this->assertSame(410, SpendSummary::priced($this->self, 410.0, 0.40)->credits);
        $this->assertTrue(SpendSummary::priced($this->self, 410.0, null)->aiUnknown);
        $this->assertTrue(SpendSummary::priced(new SpendPricing(true, null), 410.0, 0.40)->unpriced);
    }
}
