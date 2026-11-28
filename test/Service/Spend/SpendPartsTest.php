<?php
namespace App\Test\Service\Spend;

use App\Lib\Harvester\Domain\{RunEvent, RunStage, RunStatus};
use App\Lib\Harvester\Service\Spend\{SpendPart, SpendParts, SpendSummary};
use PHPUnit\Framework\TestCase;

/**
 * The spend by part (SpendSummary rule 11): each run's parts and the search's, from the same lines priced the same way, so
 * they add up to the run's figure and the search's to the credit; the labels are the data file's (SpendParts), an op it
 * does not name is Other; a part with nothing spent is left out; largest first. The expected figures are worked out by
 * hand from the lines: one AI credit is $0.0005 (SpendSeeds).
 */
final class SpendPartsTest extends TestCase
{
    use SpendSeeds;

    /** @return array<string, string> label => amount, as the summary orders them */
    private static function said(?array $parts, bool $hosted): array
    {
        $out = [];
        foreach ($parts ?? [] as $p) { $out[$p->label] = $hosted || round($p->aiUsd, 6) <= 0.0 ? $p->credits : '$' . round($p->aiUsd, 6); }
        return $out;
    }

    /** Every run's parts add up to its figure, and the search's to the search's: credits exactly, self-hosted AI dollars too. */
    private function assertAddsUp(SpendSummary $s): void
    {
        foreach ($s->runs as $id => $f) {
            $parts = $s->parts((string) $id);
            if ($parts === null) { continue; }
            $this->assertSame($f->credits, array_sum(array_map(static fn(SpendPart $p): int => $p->credits, $parts)), 'run ' . $id . ' adds up');
            if (!$f->hosted) { $this->assertEqualsWithDelta($f->aiUsd, array_sum(array_map(static fn(SpendPart $p): float => $p->aiUsd, $parts)), 1e-9); }
        }
        $all = $s->parts();
        $this->assertSame($s->search->credits, array_sum(array_map(static fn(SpendPart $p): int => $p->credits, $all)), 'the search adds up');
        if (!$s->search->hosted) { $this->assertEqualsWithDelta($s->search->aiUsd, array_sum(array_map(static fn(SpendPart $p): float => $p->aiUsd, $all)), 1e-9); }
    }

    /**
     * Run 1: pages read 300 (a page line and the closing tally), 85 credits on pages that failed, $0.30 of reading and the
     * $0.05 of planning charged with it; outside any run a steering note ($0.002), an absorbed one and a review held.
     */
    private function lines(): array
    {
        return [...$this->paidLines(), $this->line('r1', 'engine', 'discover:error', 85)];
    }

    private function summary(\App\Lib\Harvester\Service\Spend\SpendPricing $p, ?array $lines = null): SpendSummary
    {
        return SpendSummary::compute($this->ds, [$this->r1()], $lines ?? $this->lines(), [], null, $p, ['ai_h1']);
    }

    public function test_hosted_a_runs_parts_share_its_one_ai_debit_and_add_up_to_its_figure(): void
    {
        // Run 1's reading at $0.3002 and its planning at $0.0503, so the one debit splits with a remainder.
        $lines = [...array_values(array_filter($this->lines(), static fn($l): bool => !in_array($l->op, ['llm:tokens', 'llm:planning'], true))),
            $this->line('r1', 'LLM', 'llm:tokens', 300.2), $this->line('r1', 'LLM', 'llm:planning', 50.3)];
        $s = $this->summary($this->hosted, $lines);
        // The run's AI is one debit: ceil(0.3505 / 0.0005) = 701, shared by dollars: 600.4 reading and 100.6 planning,
        // so 600 and 101 (the larger remainder takes the credit left). Pages 300, failed 85: 1,086 in all.
        $this->assertSame(1086, $s->run('r1')->credits);
        $this->assertSame(['AI reading pages, checking rows' => 600, 'Pages read' => 300, 'AI planning' => 101, 'Pages that failed' => 85],
            self::said($s->parts('r1'), true));
        // The search: the run and the steering note outside it, ceil(0.002 / 0.0005) = 4; the absorbed and held lines nowhere.
        $this->assertSame(['AI reading pages, checking rows' => 600, 'Pages read' => 300, 'AI planning' => 101, 'Pages that failed' => 85,
            'AI reading your steering' => 4], self::said($s->parts(), true));
        $this->assertSame(1090, $s->search->credits);
        $this->assertAddsUp($s);
    }

    public function test_self_hosted_credit_parts_in_credits_then_the_ai_parts_in_dollars(): void
    {
        $s = $this->summary($this->self);
        $this->assertSame(['Pages read' => 300, 'Pages that failed' => 85, 'AI reading pages, checking rows' => '$0.3', 'AI planning' => '$0.05'],
            self::said($s->parts('r1'), false));
        // Outside the run, every AI line the person's own key paid: the steering note and the absorbed one, the review held.
        $this->assertSame(['Pages read' => 300, 'Pages that failed' => 85, 'AI reading pages, checking rows' => '$0.3', 'AI planning' => '$0.05',
            'AI reading your steering' => '$0.012', 'AI reviews and feedback' => '$0.005'], self::said($s->parts(), false));
        $this->assertAddsUp($s);
    }

    /**
     * Engine v2's judged samples (source_samples): their AI is on a line of its own within the pass's AI (BudgetLedger), said
     * as its own part; the run's AI is the same, one debit hosted, and the parts still add up.
     */
    public function test_the_judged_samples_ai_is_a_part_of_its_own_within_the_runs_ai(): void
    {
        $repo = new \App\Lib\Harvester\Repository\File\FileCostRepository($dir = \App\Test\Support\TestDir::make('sj_sampleparts_'));
        try {
            $ledger = new \App\Lib\Harvester\Service\BudgetLedger($repo, new \App\Lib\Harvester\Repository\File\FileRunRepository($dir . '/runs'),
                new \App\Lib\Harvester\Service\RunJournal(new \App\Lib\Harvester\Repository\File\FileDatasetRepository($dir . '/ds'),
                    new \App\Lib\Harvester\Repository\File\FileRunRepository($dir . '/runs'), new \App\Lib\Harvester\Repository\File\FileRunEventRepository($dir . '/ev')));
            // The pass's $0.30 of AI, $0.02 of it the samples' (a part over the total is cut to it; an op of no part is ignored).
            $ledger->recordLlmSpend($this->ds->id, 'r1', 300.0, [\App\Lib\Engine\Run\SourceSamples::OP => 20.0, 'llm:other' => 5.0]);
            $ai = array_values(array_filter($ledger->cost('run', 'r1')->entries, static fn($l): bool => $l->provider === 'LLM'));
            $this->assertEqualsCanonicalizing([['llm:sample', 20.0], ['llm:tokens', 280.0]], array_map(static fn($l): array => [$l->op, $l->credits], $ai));
            $ledger->recordLlmSpend($this->ds->id, 'r2', 10.0, [\App\Lib\Engine\Run\SourceSamples::OP => 50.0]);
            $this->assertSame([['llm:sample', 10.0]], array_map(static fn($l): array => [$l->op, $l->credits],
                $ledger->cost('run', 'r2')->entries), 'never more than the total');
        } finally {
            \App\Test\Support\TestDir::remove($dir, 'sj_sampleparts_');
        }
        $lines = [$this->line('r1', 'ujeebu', 'discover:page', 200), $this->line('r1', 'engine', 'discover:final', 100),
            $this->line('r1', 'LLM', 'llm:tokens', 280), $this->line('r1', 'LLM', 'llm:sample', 20)];
        $self = SpendSummary::compute($this->ds, [$this->r1()], $lines, [], null, $this->self);
        $this->assertSame(['Pages read' => 300, 'AI reading pages, checking rows' => '$0.28', 'AI checking a sample of each source' => '$0.02'],
            self::said($self->parts('r1'), false));
        $this->assertAddsUp($self);
        // Hosted, the samples at $0.0203 of a pass's $0.3002, so the one debit splits with a remainder.
        $lines = [...array_slice($lines, 0, 2), $this->line('r1', 'LLM', 'llm:tokens', 279.9), $this->line('r1', 'LLM', 'llm:sample', 20.3)];
        $hosted = SpendSummary::compute($this->ds, [$this->r1()], $lines, [], null, $this->hosted);
        // One debit for the run's $0.3002: ceil(0.3002 / 0.0005) = 601, shared by dollars: 560.36 and 40.64.
        $this->assertSame(['AI reading pages, checking rows' => 560, 'Pages read' => 300, 'AI checking a sample of each source' => 41], self::said($hosted->parts('r1'), true));
        $this->assertAddsUp($hosted);
    }

    public function test_an_op_the_file_does_not_name_is_other_and_a_part_with_nothing_spent_is_left_out(): void
    {
        $lines = [$this->line('r1', 'ujeebu', 'discover:page', 0.4), $this->line('r1', 'ujeebu', 'search:progress', 0.4),
            $this->line('r1', 'ujeebu', 'mystery:work', 7), $this->line('r1', 'ujeebu', 'extract:progress', 0)];
        foreach ([$this->hosted, $this->self] as $p) {
            $s = SpendSummary::compute($this->ds, [$this->r1()], $lines, [], null, $p);
            // 7.8 page credits are 8: Other 7, and the one credit left goes to the first of the two equal remainders (the
            // file's order); the other of them and the detail pages, which spent nothing, are not said.
            $this->assertSame(['Other' => 7, 'Pages read' => 1], self::said($s->parts('r1'), true));
            $this->assertAddsUp($s);
        }
        $this->assertSame('Other', SpendParts::labelOf('mystery:work'));
        $this->assertSame('Pages that failed', SpendParts::labelOf('search:error'), 'a failure before its stage');
        $this->assertSame('Web searches', SpendParts::labelOf('search:notice'));
        $this->assertSame('Chat answers', SpendParts::labelOf('llm:assist:answer'));
    }

    public function test_largest_first_ties_in_the_files_order(): void
    {
        $lines = [$this->line('r1', 'ujeebu', 'extract:progress', 10), $this->line('r1', 'ujeebu', 'search:progress', 40),
            $this->line('r1', 'ujeebu', 'discover:progress', 10), $this->line('r1', 'ujeebu', 'discover:error', 25)];
        $s = SpendSummary::compute($this->ds, [$this->aRun('r1', 1, RunStatus::Complete, [])], $lines, [], null, $this->hosted);
        $this->assertSame(['Web searches', 'Pages that failed', 'Pages read', 'Detail pages'], array_map(static fn(SpendPart $p): string => $p->label, $s->parts('r1')));
    }

    public function test_a_live_run_is_split_by_its_events_and_its_ai_beyond_its_lines_is_its_reading(): void
    {
        // One page line of 5 written; its events at 5 then 12 (a search's 7), $0.03 of AI so far; the planning charged with it.
        $events = [$this->event('r2', 1, 5, ['credits_total' => 5.0, 'llm_usd' => 0.01]),
            (new RunEvent('e2', 'r2', 2, '2026-11-21T10:01:00Z', RunStage::Search, 'progress', 'search', 7, ['credits_total' => 12.0, 'llm_usd' => 0.03]))->toArray()];
        $lines = [$this->line('r2', 'ujeebu', 'discover:progress', 5), $this->line('r2', 'LLM', 'llm:planning', 10)];
        $s = SpendSummary::compute($this->ds, [$this->aRun('r2', 1, RunStatus::Running, [])], $lines, $events, 'r2', $this->hosted);
        // AI max($0.01 lines, $0.03 events) = $0.03, one debit: ceil(0.03 / 0.0005) = 60, $0.01 planning and $0.02 reading.
        $this->assertSame(12 + 60, $s->run('r2')->credits);
        $this->assertSame(['AI reading pages, checking rows' => 40, 'AI planning' => 20, 'Web searches' => 7, 'Pages read' => 5], self::said($s->parts('r2'), true));
        $this->assertAddsUp($s);

        // Its last event says more than its events carried: that much can't be named, so the run says its total only.
        $ahead = [...$events, $this->event('r2', 3, 0, ['credits_total' => 30.0])];
        $t = SpendSummary::compute($this->ds, [$this->aRun('r2', 1, RunStatus::Running, [])], $lines, $ahead, 'r2', $this->hosted);
        $this->assertNull($t->parts('r2'));
        $this->assertSame([SpendParts::unsplit() => 30 + 60], self::said($t->parts(), true));
        $this->assertAddsUp($t);
        $words = $t->view()['breakdown'];
        $this->assertSame([null, []], [$words['runs'][0]['parts'], $words['parts']], 'nothing split: its total and its run say it all');
    }

    public function test_a_run_with_no_line_is_the_searchs_one_part_of_its_own(): void
    {
        $older = $this->aRun('r0', 1, RunStatus::Complete, ['credits' => 40.0, 'llmUsd' => 0.02]);   // before the ledger (rule 5)
        $s = SpendSummary::compute($this->ds, [$older, $this->r1()], $this->lines(), [], null, $this->hosted, ['ai_h1']);
        $this->assertNull($s->parts('r0'));
        $this->assertSame(40 + 40, self::said($s->parts(), true)[SpendParts::unsplit()]);
        $this->assertAddsUp($s);
        $this->assertSame([], $s->parts('nope'), 'a run it does not hold spent nothing');
    }

    public function test_hosted_a_pass_given_back_and_the_debits_made_apart(): void
    {
        // Given back (failed before storing a row): none of its AI, the marks read at its start their own debit (4).
        $lines = [$this->line('r1', 'ujeebu', 'discover:page', 10), $this->line('r1', 'LLM', 'llm:tokens', 30), $this->line('r1', 'LLM', 'llm:planning', 50),
            $this->line('r1', 'LLM', 'llm:assist:marks', 2, 'ai_marks_r1')];
        $failed = $this->aRun('r1', 1, RunStatus::Failed, ['newRows' => 0, 'llmUsd' => 0.03]);
        $s = SpendSummary::compute($this->ds, [$failed], $lines, [], null, $this->hosted);
        $this->assertSame(['Pages read' => 10, 'AI reading your steering' => 4], self::said($s->parts('r1'), true));
        $this->assertAddsUp($s);

        // Its pass end debited twice apart (15 each) beside the stop's 401: 431, all of it reading (one debit would be 429).
        $tokens = [$this->line('r1', 'LLM', 'llm:tokens', 200.017), $this->line('r1', 'LLM', 'llm:tokens', 7.208), $this->line('r1', 'LLM', 'llm:tokens', 7.208)];
        $twice = $this->aRun('r1', 1, RunStatus::Halted, ['llmUsd' => 0.214433, 'stopBilled' => true,
            'endFilters' => ['state' => 'done', 'debited_usd' => 0.014416, 'debits_usd' => [0.007208, 0.007208]]]);
        $t = SpendSummary::compute($this->ds, [$twice], $tokens, [], null, $this->hosted);
        $this->assertSame(['AI reading pages, checking rows' => 431], self::said($t->parts('r1'), true));
        $this->assertAddsUp($t);
    }

    public function test_hosted_ai_that_cant_be_priced_is_said_so_never_a_number(): void
    {
        $s = $this->summary(new \App\Lib\Harvester\Service\Spend\SpendPricing(true, null));
        $parts = $s->parts('r1');
        $this->assertSame(['Pages read', 'Pages that failed', 'AI reading pages, checking rows', 'AI planning'], array_map(static fn(SpendPart $p): string => $p->label, $parts));
        $this->assertSame([false, false, true, true], array_map(static fn(SpendPart $p): bool => $p->unpriced, $parts));
        $this->assertSame('Not priced yet', \App\Lib\Harvester\Service\Spend\SpendCopy::part($parts[2], true));
        $this->assertAddsUp($s);
    }

    public function test_the_planning_charged_when_it_was_done_is_the_searchs_planning_part(): void
    {
        $this->assertSame(['AI planning' => '$0.05'], self::said($this->pending($this->self)->parts(), false));
        $this->assertSame(['AI planning' => 100], self::said($this->pending($this->hosted)->parts(), true), 'hosted: its own debit, ceil(0.05 / 0.0005)');
        $this->assertAddsUp($this->pending($this->hosted));
    }

    public function test_an_old_records_planning_not_charged_to_a_run_yet_is_the_searchs_planning_self_hosted_only(): void
    {
        $this->assertSame(['AI planning' => '$0.05'], self::said($this->oldPending($this->self)->parts(), false));
        $this->assertSame([], $this->oldPending($this->hosted)->parts(), 'hosted: charged with run 1, not spent yet');
    }

    public function test_its_words_runs_newest_first_with_their_rows_and_parts(): void
    {
        $runs = [$this->aRun('r2', 2, RunStatus::Complete, []), $this->r1()];
        $lines = [...$this->lines(), $this->line('r2', 'ujeebu', 'search:progress', 1234)];
        $hosted = SpendSummary::compute($this->ds, $runs, $lines, [], null, $this->hosted, ['ai_h1'])->view(0, ['r1' => 38, 'r2' => 1]);
        $b = $hosted['breakdown'];
        $this->assertSame([2, 1], array_column($b['runs'], 'n'));
        $this->assertSame(['1,234 credits', '1,085 credits'], array_column($b['runs'], 'figure'), 'hosted: credits, the money the total\'s');
        $this->assertSame(['1 new row', '38 new rows'], array_column($b['runs'], 'rows'));
        $this->assertSame('Run 1: 1,085 credits, 38 new rows', $b['runs'][1]['name']);
        $this->assertSame([['label' => 'Web searches', 'amount' => '1,234']], $b['runs'][0]['parts']);
        $this->assertSame([['label' => 'Web searches', 'amount' => '1,234'], ['label' => 'AI reading pages, checking rows', 'amount' => '600']], array_slice($b['parts'], 0, 2), 'the search\'s parts, largest first');

        $self = SpendSummary::compute($this->ds, $runs, $lines, [], null, $this->self, ['ai_h1'])->view();
        $this->assertSame('385 credits and $0.35 of AI', $self['breakdown']['runs'][1]['figure'], 'self-hosted: its credits and its AI dollars');
        $this->assertSame('', $self['breakdown']['runs'][1]['rows'], 'no rows asked: none said');
        $this->assertSame(['label' => 'AI reading pages, checking rows', 'amount' => '$0.30'], $self['breakdown']['runs'][1]['parts'][2]);
        $this->assertSame(['label' => 'AI reading your steering', 'amount' => '$0.01'], $self['breakdown']['parts'][5]);

        $live = $this->live($this->hosted)->view(0, ['r2' => 4]);
        $this->assertSame('72 credits so far', $live['breakdown']['runs'][0]['figure']);
        $this->assertTrue($live['breakdown']['runs'][0]['live']);
    }
}
