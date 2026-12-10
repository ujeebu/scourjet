<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, SearchState, TimeLimit, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, SearchStarter};

/**
 * The run's time limit on the plan card (operator 2026-11-24): next to the cost, "Stops after 20 min", changed in place like the
 * card's other lines (a preset at one click, or a whole number in minutes or hours, from a minute to 72 hours), saved on the search
 * before the first run and between runs, never while a pass runs. It plans nothing; the estimate is made again, and when the
 * plan's work takes longer than the limit the card says the run likely stops there before its row target.
 */
final class PlanCardTimeLimitTest extends ScourjetHttpTestCase
{
    private RunService $svc;
    private object $dispatcher;
    private object $starter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dispatcher = new class implements RunDispatcher {
            public array $dispatched = [];
            public function dispatch(string $runId): void { $this->dispatched[] = $runId; }
        };
        $this->starter = new class implements SearchStarter {
            public array $started = [];
            public function dispatch(string $datasetId): void { $this->started[] = $datasetId; }
        };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $this->dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'), searchStarter: $this->starter);
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        parent::tearDown();
    }

    /** A search waiting on its plan-ready card: up to 200 rows, the plan's guess 120 to 400, 300 credits a run. */
    private function ready(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $this->svc->patchDataset($ds->id, static fn(Dataset $d): array => ['sources' => $d->sources + ['location' => 'Casablanca'], 'budget' => array_replace($d->budget, ['max_rows' => 200])]);
        return $this->planReady($ds->id);
    }

    /** Search $id's plan approved and its first run waiting on the card (the plan's guess 120 to 400, 300 credits a run). */
    private function planReady(string $id): string
    {
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $id, 1, 1, ['queries' => ['dentists casablanca'], 'entity_type' => 'dentist'], PlanStatus::Draft, [],
            ['verdict' => 'pass', 'supplyRange' => ['min' => 120, 'max' => 400]], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->searchLoop()->begin($id, [], false, true);
        return $id;
    }

    private function htmx(string $method, string $path, array $body = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $method === 'GET' ? $this->get($path) : $this->post($path, $body); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    private function card(string $id): string
    {
        return $this->htmx('GET', '/datasets/' . $id . '/plan-card')->assertOk()->getBody();
    }

    private function change(string $id, array $body): string
    {
        return $this->htmx('POST', '/datasets/' . $id . '/plan-card/time', $body)->assertOk()->getBody();
    }

    /** The text a line shows (its editor left out), its spacing flattened. */
    private static function line(string $html, string $key): string
    {
        if (preg_match('#<div class="pc-line[^"]*" id="pc-' . $key . '"[^>]*>.*?<dd>(.*?)</dd></div>#s', $html, $m) !== 1) { return ''; }
        $m[1] = (string) preg_replace('#<div class="pc-ed".*?</div></dd>#s', '', $m[1] . '</dd>');
        $m[1] = (string) preg_replace('#<div class="pc-ed".*#s', '', $m[1]);
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $m[1])), ENT_QUOTES)));
    }

    private function state(string $id): SearchState
    {
        return SearchState::fromArray($this->svc->getDataset($id)->search);
    }

    public function test_the_card_says_the_time_limit_next_to_the_cost_with_its_presets_and_its_own_number(): void
    {
        $id = $this->ready();
        $card = $this->card($id);
        $this->assertSame('Stops after 20 min', self::line($card, 'time'));
        // Next to the cost: the line right after it.
        $this->assertMatchesRegularExpression('#id="pc-cost">.*?</dd></div>\s*<div class="pc-line" id="pc-time" data-pc-line><dt>Time limit</dt>#s', $card);
        $this->assertStringContainsString('aria-label="Change time limit"', $card);
        // The presets, each a one-click form (the current one pressed), then a whole number and its unit.
        preg_match_all('#<input type="hidden" name="seconds" value="(\d+)"><button type="submit" aria-pressed="(true|false)">([^<]+)</button>#', $card, $m);
        $this->assertSame(['600', '1200', '3600', '14400', '86400'], $m[1]);
        $this->assertSame(['10 min', '20 min', '1 h', '4 h', '24 h'], $m[3]);
        $this->assertSame(['false', 'true', 'false', 'false', 'false'], $m[2]);
        $this->assertStringContainsString('<input id="pc-time-n" type="number" name="time" min="1" max="4320" step="1" required value="20" inputmode="numeric">', $card);
        $this->assertStringContainsString('<option value="min" selected>min</option><option value="h">h</option>', $card);
        $this->assertStringContainsString('hx-post="/datasets/' . $id . '/plan-card/time"', $card);
        $this->assertStringNotContainsString('data-pc-time-stop', $card, 'the plan fits in 20 minutes: nothing more is said');
    }

    public function test_the_time_limit_chosen_on_the_home_form_is_the_one_the_card_says_and_the_run_takes(): void
    {
        foreach (['3600' => ['Stops after 1 h', 3600], '1200' => ['Stops after 20 min', 1200]] as $posted => [$said, $seconds]) {
            $this->post('/searches', ['prompt' => 'Dentists in Casablanca ' . $posted, 'limits' => ['max_rows' => '200', 'max_seconds' => (string) $posted]])->assertRedirect();
            $made = array_values(array_filter($this->svc->datasets(WorkspaceContext::default()), static fn(Dataset $d): bool => $d->objective === 'Dentists in Casablanca ' . $posted));
            $id = $this->planReady($made[0]->id);
            $card = $this->card($id);
            $this->assertSame($said, self::line($card, 'time'));
            $this->assertStringContainsString('<input type="hidden" name="seconds" value="' . $seconds . '"><button type="submit" aria-pressed="true">', $card, 'its preset pressed');
            $this->assertSame($seconds, $this->state($id)->limits['max_seconds'], 'the run waiting on the card takes it');
        }
    }

    public function test_a_preset_or_a_number_saves_the_limit_on_the_search_and_its_run_without_planning(): void
    {
        $id = $this->ready();
        $plan = $this->svc->approvedPlan($id)->id;

        $card = $this->change($id, ['seconds' => '3600']);
        $this->assertSame('Stops after 1 h', self::line($card, 'time'));
        $this->assertMatchesRegularExpression('#<div class="pc-line changed" id="pc-time"[^>]*><dt>Time limit<span class="pc-tag">Changed</span></dt>#', $card);
        $this->assertStringContainsString('<p class="msg ok" role="status">Saved the time limit.</p>', $card);
        $b = $this->svc->getDataset($id)->budget;
        $this->assertSame([3600, true], [$b['max_seconds'], $b[TimeLimit::SET_KEY]]);
        $this->assertSame(3600, $this->state($id)->limits['max_seconds'], 'the run waiting on the card takes it');
        $this->assertTrue($this->state($id)->pending['review'] ?? false, 'still waiting on the card');
        $this->assertStringContainsString('<section id="wb-ready" class="card ready-card ready-line" hx-swap-oob="true"', $card, 'the line above the grid follows');

        $card = $this->change($id, ['time' => '90', 'unit' => 'min']);
        $this->assertSame('Stops after 1 h 30 min', self::line($card, 'time'));
        $this->assertSame(5400, $this->state($id)->limits['max_seconds']);
        $this->assertStringContainsString('value="90" inputmode="numeric"', $card);

        // Past the "ask me past" time (an hour by default): it rises with it, so the run is not stopped to ask before its limit.
        $card = $this->change($id, ['time' => '4', 'unit' => 'h']);
        $this->assertSame('Stops after 4 h', self::line($card, 'time'));
        $this->assertSame(14400, $this->svc->getDataset($id)->budget['ask_seconds']);
        $this->assertSame(14400, $this->state($id)->limits['ask_seconds']);
        $this->assertStringContainsString('<option value="min">min</option><option value="h" selected>h</option>', $card);
        $card = $this->change($id, ['seconds' => '86400']);
        $this->assertSame('Stops after 24 h', self::line($card, 'time'));

        // It plans nothing: the plan is the one reviewed, no planning was started and nothing ran.
        $this->assertSame($plan, $this->svc->approvedPlan($id)->id);
        $this->assertSame([], $this->starter->started);
        $this->assertSame([], $this->dispatcher->dispatched);
        // Proceed starts the run with it.
        $this->htmx('POST', '/datasets/' . $id . '/search/approve')->assertOk();
        $this->assertSame(86400, $this->state($id)->limits['max_seconds']);
    }

    public function test_a_time_outside_a_minute_to_72_hours_is_refused_with_the_editor_open_and_nothing_saved(): void
    {
        $id = $this->ready();
        foreach ([['time' => '0', 'unit' => 'min'], ['time' => '73', 'unit' => 'h'], ['time' => '4321', 'unit' => 'min'], ['time' => 'soon', 'unit' => 'min'],
            ['time' => '10', 'unit' => 'days'], ['time' => '1.5', 'unit' => 'h'], ['seconds' => '59'], ['seconds' => '259201'], ['seconds' => 'x']] as $body) {
            $card = $this->change($id, $body);
            $this->assertStringContainsString('<p class="msg err" role="alert">Give a time from 1 minute to 72 hours, like 45 min or 6 h.</p>', $card, json_encode($body));
            $this->assertStringContainsString('class="pc-line editing" id="pc-time"', $card, 'a refused change keeps its editor open');
            $this->assertSame('Stops after 20 min', self::line($card, 'time'));
        }
        // What was typed comes back in the editor to correct.
        $card = $this->change($id, ['time' => '73', 'unit' => 'h']);
        $this->assertStringContainsString('value="73" inputmode="numeric" aria-invalid="true">', $card);
        $this->assertStringContainsString('<option value="min">min</option><option value="h" selected>h</option>', $card);
        $this->assertFalse(TimeLimit::isSet($this->svc->getDataset($id)->budget), 'nothing saved');
        $this->assertSame(1200, $this->state($id)->limits['max_seconds']);
        // The bounds themselves are taken.
        $this->assertStringStartsWith('Stops after 1 min', self::line($this->change($id, ['time' => '1', 'unit' => 'min']), 'time'));
        $this->assertSame('Stops after 24 h', self::line($this->change($id, ['time' => '1440', 'unit' => 'min']), 'time'));
        $this->assertSame('Stops after 72 h', self::line($this->change($id, ['time' => '72', 'unit' => 'h']), 'time'));
    }

    public function test_between_runs_it_changes_on_the_card_and_never_while_a_pass_runs(): void
    {
        $id = $this->ready();
        $s = $this->state($id);
        // The first run ended: the card shows the plan, read only, and its time limit still changes for the next run.
        $this->svc->updateDataset($id, ['search' => $s->with(['status' => 'done', 'stopReason' => 'max_time', 'pending' => null, 'passes' => 1, 'activeSeconds' => 1250])->toArray()]);
        $card = $this->card($id);
        $this->assertStringContainsString('<h3 id="pc-title">The plan</h3>', $card);
        $this->assertStringContainsString('aria-label="Change time limit"', $card);
        $this->assertStringNotContainsString('aria-label="Change how many"', $card, 'the other lines stay read only');
        $card = $this->change($id, ['seconds' => '3600']);
        $this->assertSame('Stops after 1 h', self::line($card, 'time'));
        $this->assertSame(3600, TimeLimit::ofBudget($this->svc->getDataset($id)->budget));
        $this->assertSame(['done', 1200], [$this->state($id)->status, $this->state($id)->limits['max_seconds']], 'the run that ended keeps what it ran with');
        // Find more takes it.
        $this->assertSame(3600, $this->svc->searchLoop()->findMore($id, true, true)->limits['max_seconds']);

        // While a pass runs: no pencil, and a post changes nothing.
        $this->svc->updateDataset($id, ['search' => $this->state($id)->with(['status' => 'running', 'pending' => null])->toArray()]);
        $card = $this->card($id);
        $this->assertStringNotContainsString('aria-label="Change time limit"', $card);
        $this->assertSame('Stops after 1 h', self::line($card, 'time'));
        $card = $this->change($id, ['seconds' => '600']);
        $this->assertStringContainsString('The time limit changes here between runs. Use Advanced setup to change it now.', $card);
        $this->assertSame(3600, TimeLimit::ofBudget($this->svc->getDataset($id)->budget));
    }

    public function test_when_the_plan_takes_longer_the_card_says_the_run_likely_stops_there_and_its_rows_follow(): void
    {
        $id = $this->ready();
        $this->assertMatchesRegularExpression('#<small data-pc-rows>120 to 200 rows expected#', $this->card($id));
        // A minute: 54 s of reading (the rest kept for the closing fill) reads a third of the plan's 30 pages (5 s a page).
        $card = $this->change($id, ['time' => '1', 'unit' => 'min']);
        $this->assertEqualsWithDelta(0.3333, (float) $this->state($id)->pending['to_finish']['in_time'], 0.001);
        $this->assertSame('Stops after 1 min Likely to stop at the limit, before 200 rows.', self::line($card, 'time'));
        $this->assertStringContainsString('<small data-pc-time-stop>Likely to stop at the limit, before 200 rows.</small>', $card);
        // The rows expected are those of the third it reads (the plan's 120 to 400), and a row's cost is over the credits of that
        // third (what finishing takes, 300 credits, a third of it: about 0.75 to 2.5 credits a row, as 300 over 400 to 120).
        $this->assertStringContainsString('<small data-pc-rows>40 to 133 rows expected</small>', $card);
        $this->assertMatchesRegularExpression('#<small data-pc-finish>To finish: about 300 credits[^<]* more over 3 runs, about 0\.75 to 2\.5 credits a row</small>#', $card);
        // Back to 20 minutes: the plan fits, nothing more is said.
        $card = $this->change($id, ['seconds' => '1200']);
        $this->assertStringNotContainsString('data-pc-time-stop', $card);
        $this->assertMatchesRegularExpression('#<small data-pc-rows>120 to 200 rows expected#', $card);
    }

    public function test_when_the_credit_limit_stops_it_first_the_card_says_so_and_raises_it_at_one_click(): void
    {
        // Seen live: 10,000 rows asked with the default credit limit, and nothing on the card said the limit would stop it.
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $this->svc->patchDataset($ds->id, static fn(Dataset $d): array => ['budget' => array_replace($d->budget, ['max_rows' => 200, 'max_credits' => 100, 'ask_credits' => 100])]);
        $id = $this->planReady($ds->id);
        $card = $this->card($id);
        $this->assertFalse($this->state($id)->pending['to_finish']['within_limits']);
        $this->assertStringContainsString('<small data-pc-credit-stop>It stops to ask you at 100 credits, before it finishes.</small>', $card);
        $this->assertMatchesRegularExpression('#<form class="inline pc-raise"[^>]*action="/datasets/' . $id . '/plan-card/credits"[^>]*><input type="hidden" name="credits" value="500"><button class="textbtn" type="submit" data-busy="Saving…">Raise it to 500 credits</button></form>#', $card);

        // One click: the credit limit is what finishing takes, the "ask me past" limit with it when lower; the card says no more.
        $after = $this->htmx('POST', '/datasets/' . $id . '/plan-card/credits', ['credits' => '500'])->assertOk()->getBody();
        $st = $this->state($id);
        $this->assertSame([500, 500], [(int) $st->limits['max_credits'], (int) $this->svc->getDataset($id)->budget['max_credits']]);
        $this->assertGreaterThanOrEqual(500, (int) $st->limits['ask_credits']);
        $this->assertTrue($st->pending['to_finish']['within_limits']);
        $this->assertStringNotContainsString('data-pc-credit-stop', $after);

        // A limit out of range is refused, nothing saved.
        $this->htmx('POST', '/datasets/' . $id . '/plan-card/credits', ['credits' => '0'])->assertOk()->assertSee('Give a credit limit from 1 to 10,000,000, or pick No limit.');
        $this->assertSame(500, (int) $this->state($id)->limits['max_credits']);
    }

    public function test_a_card_that_fits_its_credit_limit_says_nothing_of_it(): void
    {
        $this->assertStringNotContainsString('data-pc-credit-stop', $this->card($this->ready()));
    }
}
