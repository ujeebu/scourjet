<?php

declare(strict_types=1);

namespace App\Test\Engine\Review;

use App\Lib\Engine\Review\{LivePlanPipeline, PlanAttempt, PlanGenerator, PlanOrder, PlanPipeline, PlanStore, RequestSet, Review, ReviewData, ReviewRequest};
use App\Lib\Harvester\Domain\{Dataset, PlanVersion, Template};
use App\Lib\Harvester\Llm\{SpendProbe, Usage};
use App\Lib\Harvester\Service\{DatasetSynthesizer, PlanDrafter};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The review's plan generator: the spend cap (across runs, with the measured average or the starting estimate), the
 * fair-sample order, failures kept with their reason and cost, a held-out request planned again with its "before", and the
 * real pipeline's measuring of its AI (a fake synthesizer and drafter that spend through the spend probe).
 */
final class PlanGeneratorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_plan_review_');
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_plan_review_');
    }

    private static function req(string $id, string $lang = 'en', string $diff = 'easy', bool $held = false, bool $unusual = false): ReviewRequest
    {
        return new ReviewRequest($id, $lang, 'request ' . $id . ' with name and website', $diff, 'kind ' . $id, $held, $unusual);
    }

    /** A pipeline that answers from a script: each attempt costs $usd, the ids in $fail fail. */
    private static function pipeline(float $usd, array $fail = []): PlanPipeline
    {
        return new class ($usd, $fail) implements PlanPipeline {
            /** @var list<string> */
            public array $asked = [];
            public function __construct(private float $usd, private array $fail) {}
            public function plan(ReviewRequest $r): PlanAttempt
            {
                $this->asked[] = $r->id;
                return in_array($r->id, $this->fail, true)
                    ? new PlanAttempt(false, [], [], 'deciding-model', $this->usd, 1.0, 'RuntimeException: no answer')
                    : new PlanAttempt(true, ['objective' => $r->text, 'schema' => [['name' => 'name']], 'sources' => ['entity_type' => 'thing']],
                        ['queries' => [$r->id], 'v2' => ['model' => 'deciding-model', 'one_row' => 'a thing', 'actions' => [['tool' => 'web_search', 'query' => $r->id]]]],
                        'deciding-model', $this->usd, 2.0);
            }
        };
    }

    private function generator(RequestSet $set, float $estimate = 0.35): PlanGenerator
    {
        return new PlanGenerator($set, new ReviewData($this->dir), new PlanOrder(), $estimate, static fn(): int => 1795392000);
    }

    public function test_the_cap_stops_before_a_plan_whose_expected_cost_would_pass_it(): void
    {
        $set = RequestSet::of(array_map(fn(int $i) => self::req('r' . $i), range(1, 10)));
        $gen = $this->generator($set);
        $pipe = self::pipeline(0.40);
        // The first plan is expected at the starting estimate ($0.35); after it, at the measured $0.40 average.
        $report = $gen->run($gen->toGenerate(), $pipe, 1.0, PlanGenerator::GENERATE);
        $this->assertSame(2, $report->planned, '$0.40 + $0.40 = $0.80; a third would be expected to reach $1.20');
        $this->assertSame(8, $report->left);
        $this->assertTrue($report->stoppedByCap);
        $this->assertEqualsWithDelta(0.80, $report->spentUsd, 1e-9);
        $this->assertEqualsWithDelta(0.80, $report->totalUsd, 1e-9);
        $this->assertStringContainsString('Stopped by the cap: 8 not planned', $report->summary());
        $this->assertCount(2, $pipe->asked);
        $this->assertEqualsWithDelta(1.0, (new ReviewData($this->dir))->spend()->cap(), 1e-9, 'the cap is kept for the list page');
    }

    public function test_the_starting_estimate_alone_can_stop_the_first_plan(): void
    {
        $gen = $this->generator(RequestSet::of([self::req('a')]), 0.35);
        $report = $gen->run($gen->toGenerate(), $pipe = self::pipeline(0.1), 0.30, PlanGenerator::GENERATE);
        $this->assertSame(0, $report->planned);
        $this->assertSame([], $pipe->asked, 'nothing spent');
        $this->assertTrue($report->stoppedByCap);
    }

    public function test_a_later_run_keeps_to_the_cap_with_what_earlier_runs_spent(): void
    {
        $set = RequestSet::of(array_map(fn(int $i) => self::req('r' . $i), range(1, 6)));
        $gen = $this->generator($set);
        $gen->run($gen->toGenerate(), self::pipeline(0.5), 1.0, PlanGenerator::GENERATE);   // plans 2: $1.00
        $again = $this->generator($set);
        $this->assertCount(4, $again->toGenerate(), 'the planned ones are not planned again');
        $report = $again->run($again->toGenerate(), $pipe = self::pipeline(0.5), 1.0, PlanGenerator::GENERATE);
        $this->assertSame(0, $report->planned, 'the cap is reached across runs');
        $this->assertSame([], $pipe->asked);
        $report = $again->run($again->toGenerate(), self::pipeline(0.5), 2.0, PlanGenerator::GENERATE);
        $this->assertSame(2, $report->planned, 'a larger cap plans on');
        $this->assertEqualsWithDelta(2.0, $report->totalUsd, 1e-9);
    }

    public function test_a_failed_plan_is_kept_with_its_reason_and_cost_and_retried_only_when_asked(): void
    {
        $set = RequestSet::of([self::req('a'), self::req('b')]);
        $gen = $this->generator($set);
        $report = $gen->run($gen->toGenerate(), self::pipeline(0.2, ['b']), 6.0, PlanGenerator::GENERATE);
        $this->assertSame(1, $report->planned);
        $this->assertSame(1, $report->failed);
        $plans = (new ReviewData($this->dir))->plans();
        $b = $plans->get('b');
        $this->assertSame(PlanStore::FAILED, $b['status']);
        $this->assertSame('RuntimeException: no answer', $b['error']);
        $this->assertSame(0.2, $b['usd']);
        $this->assertEqualsWithDelta(0.4, (new ReviewData($this->dir))->spend()->total(), 1e-9, 'a failure costs too');
        $this->assertSame([], $gen->toGenerate(), 'not retried by default');
        $this->assertSame(['b'], array_map(static fn(ReviewRequest $r): string => $r->id, $gen->toGenerate([], true)));
        $gen->run($gen->toGenerate([], true), self::pipeline(0.2), 6.0, PlanGenerator::GENERATE);
        $this->assertSame(PlanStore::PLANNED, $plans->get('b')['status']);
        $this->assertSame(2, $plans->get('b')['version']);
        $this->assertSame([], $plans->get('b')['history'], 'a failed plan leaves no "before"');
    }

    public function test_a_saved_plan_holds_the_structure_the_body_the_model_the_cost_and_the_time(): void
    {
        $gen = $this->generator(RequestSet::of([self::req('a')]));
        $gen->run($gen->toGenerate(), self::pipeline(0.31), 6.0, PlanGenerator::GENERATE);
        $p = (new ReviewData($this->dir))->plans()->get('a');
        $this->assertSame(['id', 'version', 'status', 'request', 'structure', 'plan', 'model', 'usd', 'seconds', 'at', 'history'], array_keys($p));
        $this->assertSame('a thing', $p['plan']['v2']['one_row']);
        $this->assertSame('thing', $p['structure']['sources']['entity_type']);
        $this->assertSame('deciding-model', $p['model']);
        $this->assertSame(0.31, $p['usd']);
        $this->assertSame('2026-11-23T00:00:00Z', $p['at']);
        $this->assertSame([['id' => 'a', 'usd' => 0.31, 'ok' => true, 'kind' => 'generate', 'at' => '2026-11-23T00:00:00Z']], (new ReviewData($this->dir))->spend()->entries());
    }

    public function test_the_order_is_a_fair_sample_of_language_difficulty_unusual_and_held_out(): void
    {
        $all = RequestSet::installed()->all();
        $order = (new PlanOrder())->order($all, $all);
        $this->assertCount(40, $order);
        $share = [];
        foreach ($all as $r) { foreach ($r->traits() as $dim => $v) { $share[$dim][$v] = ($share[$dim][$v] ?? 0) + 1 / 40; } }
        $count = [];
        foreach ($order as $i => $r) {
            foreach ($r->traits() as $dim => $v) { $count[$dim][$v] = ($count[$dim][$v] ?? 0) + 1; }
            foreach ($share as $dim => $values) {
                foreach ($values as $v => $s) {
                    $this->assertLessThanOrEqual(1.0 + 1e-9, abs(($count[$dim][$v] ?? 0) - $s * ($i + 1)), "after $i plans, $dim=$v keeps to its share");
                }
            }
        }
        // A run the $6 cap stops at 17 plans has every language, every difficulty, an unusual type and held-out ones.
        $first = array_slice($order, 0, 17);
        $traits = static fn(string $dim): array => array_unique(array_map(static fn(ReviewRequest $r): string => $r->traits()[$dim], $first));
        $this->assertEqualsCanonicalizing(['en', 'fr', 'es', 'ar'], $traits('language'));
        $this->assertEqualsCanonicalizing(['easy', 'medium', 'hard'], $traits('difficulty'));
        $this->assertContains('yes', $traits('unusual'));
        $this->assertContains('yes', $traits('held_out'));
    }

    public function test_the_order_counts_what_was_planned_before(): void
    {
        $en = array_map(fn(int $i) => self::req('en' . $i, 'en'), range(1, 4));
        $fr = array_map(fn(int $i) => self::req('fr' . $i, 'fr'), range(1, 4));
        $all = [...$en, ...$fr];
        $order = (new PlanOrder())->order($all, [...array_slice($en, 2), ...array_slice($fr, 1)], [$en[0], $en[1], $fr[0]]);
        $this->assertSame('fr2', $order[0]->id, 'French is behind its share: it goes first');
    }

    public function test_replan_plans_the_reviewed_held_out_ones_again_and_keeps_their_score_as_before(): void
    {
        $set = RequestSet::of([self::req('h1', held: true), self::req('h2', held: true), self::req('l1')]);
        $data = new ReviewData($this->dir);
        $gen = $this->generator($set);
        $gen->run($gen->toGenerate(), self::pipeline(0.1), 6.0, PlanGenerator::GENERATE);
        $this->assertSame([], $gen->toReplan(), 'nothing reviewed yet');
        $parts = ['one_row' => ['verdict' => 'good'], 'columns' => ['verdict' => 'fix', 'take' => 'add phone', 'proposed' => 'name'],
            'place' => ['verdict' => 'good'], 'tools' => ['verdict' => 'good'], 'sites' => ['verdict' => 'good'], 'terms' => ['verdict' => 'good']];
        $data->reviews()->put(new Review('h1', 1, $parts, 'admin@example.com', '2026-11-23T10:00:00Z'));
        $data->reviews()->put(new Review('l1', 1, $parts, 'admin@example.com', '2026-11-23T10:00:00Z'));
        $this->assertSame(['h1'], array_map(static fn(ReviewRequest $r): string => $r->id, $gen->toReplan()), 'held out and reviewed only');
        $report = $gen->run($gen->toReplan(), self::pipeline(0.1), 6.0, PlanGenerator::REPLAN);
        $this->assertSame(1, $report->planned);
        $p = $data->plans()->get('h1');
        $this->assertSame(2, $p['version']);
        $this->assertSame(83, $p['history'][0]['score']);
        $this->assertSame(1, $p['history'][0]['plan']['version']);
        $this->assertSame('add phone', $p['history'][0]['review']['parts']['columns']['take']);
        $this->assertSame('replan', $data->spend()->entries()[3]['kind']);
        $this->assertSame([], $gen->toReplan(), 'the new plan is to review before it is planned again');
    }

    public function test_one_run_at_a_time(): void
    {
        $gen = $this->generator(RequestSet::of([self::req('a')]));
        @mkdir($this->dir, 0777, true);
        $h = fopen((new ReviewData($this->dir))->lockFile(), 'c');
        flock($h, LOCK_EX);
        try {
            $this->expectExceptionMessage('another plan-review run is spending now');
            $gen->run($gen->toGenerate(), self::pipeline(0.1), 6.0, PlanGenerator::GENERATE);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    public function test_the_live_pipeline_runs_the_synthesizer_then_the_drafter_on_a_v2_search_and_measures_their_ai(): void
    {
        $synth = new class implements DatasetSynthesizer {
            public function synthesize(string $prompt, ?Template $hint, array $requiredColumns = [], ?string $location = null): array
            {
                SpendProbe::add('claude-haiku-4-5-20251001', new Usage(1000, 200));
                return ['name' => 'Bakeries', 'objective' => 'Bakeries in a town', 'schema' => [['name' => 'name', 'type' => 'string', 'required' => true]],
                    'sources' => ['entity_type' => 'bakery', 'languages' => ['en']], 'providers' => [], 'dedupKey' => ['name'], 'budget' => ['plateau_patience' => 3, 'max_rows' => 9]];
            }
        };
        $drafter = new class implements PlanDrafter {
            public ?Dataset $seen = null;
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array
            {
                $this->seen = $d;
                SpendProbe::add('claude-haiku-4-5-20251001', new Usage(1000, 200));
                return ['queries' => ['bakeries'], 'v2' => ['model' => 'the-deciding-model', 'one_row' => 'a bakery', 'actions' => []]];
            }
        };
        $t = 100.0;
        $a = (new LivePlanPipeline($synth, $drafter, 'fallback-name', static function () use (&$t): float { return $t += 1.5; }))->plan(self::req('a'));
        $this->assertTrue($a->ok);
        $this->assertEqualsWithDelta(0.004, $a->usd, 1e-9, 'both calls, as the API reports them');
        $this->assertSame('the-deciding-model', $a->model);
        $this->assertSame(1.5, $a->seconds);
        $this->assertSame('bakery', $a->structure['sources']['entity_type']);
        $d = $drafter->seen;
        $this->assertSame('v2', $d->sources['engine'], 'planned by engine v2');
        $this->assertSame('request a with name and website', $d->request);
        $this->assertSame('Bakeries in a town', $d->objective);
        $this->assertSame(3, $d->budget['plateau_patience'], "the structure's own budget keys");
        $this->assertSame(500, $d->budget['max_rows'], 'the default limits, as a new search has them');
    }

    public function test_the_live_pipeline_keeps_a_failure_with_its_reason_and_what_it_cost(): void
    {
        $synth = new class implements DatasetSynthesizer {
            public function synthesize(string $prompt, ?Template $hint, array $requiredColumns = [], ?string $location = null): array
            {
                SpendProbe::add('claude-haiku-4-5-20251001', new Usage(1000, 200));
                throw new \RuntimeException('the model is overloaded');
            }
        };
        $drafter = new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array { throw new \LogicException('not reached'); }
        };
        $a = (new LivePlanPipeline($synth, $drafter, 'deciding'))->plan(self::req('a'));
        $this->assertFalse($a->ok);
        $this->assertSame('RuntimeException: the model is overloaded', $a->error);
        $this->assertEqualsWithDelta(0.002, $a->usd, 1e-9);
        $this->assertSame('deciding', $a->model);
        $this->assertFalse(SpendProbe::anyOpen(), 'the probe is closed');
    }
}
