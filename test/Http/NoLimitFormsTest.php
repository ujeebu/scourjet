<?php
namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, SearchStarter};

/**
 * Rows and credits may have no limit, set where the limits are set (Simo, 2026-12-10); time always has one. The home form:
 * a field emptied (or "no limit" typed) lifts that limit, its pill saying "Rows no limit"; a start refused comes back with it
 * empty. Setup, Limits: No limit beside Rows and Credits, the figure kept under it. The plan card: How many, No limit.
 */
final class NoLimitFormsTest extends ScourjetHttpTestCase
{
    private RunService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $starter = new class implements SearchStarter { public function dispatch(string $datasetId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'), searchStarter: $starter);
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        parent::tearDown();
    }

    private function htmx(string $method, string $path, array $body = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $method === 'GET' ? $this->get($path) : $this->post($path, $body); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    private function made(string $objective): Dataset
    {
        $made = array_values(array_filter($this->svc->datasets(WorkspaceContext::default()), static fn(Dataset $d): bool => $d->objective === $objective));
        $this->assertCount(1, $made);
        return $made[0];
    }

    public function test_the_home_form_lifts_a_limit_whose_field_is_emptied(): void
    {
        $page = $this->get('/')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<label class="sx-opt lim" title="Empty for no limit"><span class="lim-on">Up to</span><span class="lim-off">Rows</span> <input class="n"[^>]*name="limits\[max_rows\]" value="500" placeholder="no limit"#', $page);
        $this->assertMatchesRegularExpression('#<span class="lim-on">Ask me past</span><span class="lim-off">Credits</span> <input class="n"[^>]*name="limits\[ask_credits\]" value="1,000" placeholder="no limit"#', $page);

        $this->post('/searches', ['prompt' => 'Dentists in Morocco', 'limits' => ['max_rows' => '', 'ask_credits' => 'no limit', 'stop_after' => '2 h']])->assertRedirect();
        $b = $this->made('Dentists in Morocco')->budget;
        $this->assertTrue($b[SearchState::NO_ROW_LIMIT] ?? false);
        $this->assertTrue($b[SearchState::NO_CREDIT_LIMIT] ?? false);
        $this->assertSame(7200, (int) $b['max_seconds'], 'time is always set');

        $this->post('/searches', ['prompt' => 'Dentists in Rabat', 'limits' => ['max_rows' => '300', 'ask_credits' => '2,000']])->assertRedirect();
        $b = $this->made('Dentists in Rabat')->budget;
        $this->assertSame([300, 2000, false, false], [(int) $b['max_rows'], (int) $b['ask_credits'], !empty($b[SearchState::NO_ROW_LIMIT]), !empty($b[SearchState::NO_CREDIT_LIMIT])]);

        // A start refused (here, a time it cannot read) comes back with the lifted limit still empty.
        $back = $this->post('/searches', ['prompt' => 'Dentists in Fes', 'limits' => ['max_rows' => '', 'ask_credits' => '900', 'stop_after' => 'soon']]);
        $location = (string) ($back->getHeader('Location') ?? '');
        $this->assertStringContainsString('max_rows=none', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $q);
        $page = $this->get('/?' . http_build_query($q))->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#name="limits\[max_rows\]" value="" placeholder="no limit"#', $page);
        $this->assertMatchesRegularExpression('#name="limits\[ask_credits\]" value="900"#', $page);
    }

    public function test_setup_ticks_no_limit_and_keeps_the_figure_under_it(): void
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $id = $ds->id;
        $this->htmx('POST', '/datasets/' . $id . '/settings', ['group' => 'limits', 'budget' => ['max_rows' => '400', 'no_row_limit' => '1', 'credits' => '5000', 'no_credit_limit' => '1']])->assertOk();
        $b = $this->svc->getDataset($id)->budget;
        $this->assertSame([true, true, 400, 5000], [$b[SearchState::NO_ROW_LIMIT] ?? null, $b[SearchState::NO_CREDIT_LIMIT] ?? null, (int) $b['max_rows'], (int) $b['ask_credits']]);
        $pane = $this->htmx('GET', '/datasets/' . $id . '/details/setup')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<dt>Rows</dt><dd>no limit</dd>#', $pane);
        $this->assertMatchesRegularExpression('#<dt>Credits</dt><dd>no limit[^<]*</dd>#', $pane);
        $this->assertStringContainsString('<input type="checkbox" name="budget[no_row_limit]" value="1" checked> No limit', $pane);
        $this->assertStringContainsString('type="text" name="budget[max_rows]" value="400" inputmode="numeric"', $pane, 'the figure kept under it');

        $this->htmx('POST', '/datasets/' . $id . '/settings', ['group' => 'limits', 'budget' => ['max_rows' => '400', 'no_row_limit' => '0', 'credits' => '5000', 'no_credit_limit' => '1']])->assertOk();
        $b = $this->svc->getDataset($id)->budget;
        $this->assertArrayNotHasKey(SearchState::NO_ROW_LIMIT, $b, 'unticked: the row limit is back');
        $this->assertSame(400, SearchState::rowLimitOf([], $b));

        // The figures show their thousands separators, and are read back as typed ("12,500" is 12,500, not 12).
        $this->htmx('POST', '/datasets/' . $id . '/settings', ['group' => 'limits', 'budget' => ['max_rows' => '12,500', 'credits' => '25,000', 'max_credits_monthly' => '1,000,000']])->assertOk();
        $b = $this->svc->getDataset($id)->budget;
        $this->assertSame([12500, 25000, 25000, 1000000], [(int) $b['max_rows'], (int) $b['ask_credits'], (int) $b['max_credits'], (int) $b['max_credits_monthly']]);
        $this->assertStringContainsString('name="budget[max_rows]" value="12,500"', $this->htmx('GET', '/datasets/' . $id . '/details/setup')->getBody());
    }

    public function test_the_plan_card_says_no_limit_and_sets_it(): void
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $id = $ds->id;
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $id, 1, 1, ['queries' => ['dentists casablanca']], PlanStatus::Draft, [], [], ['perCycle' => 300], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->searchLoop()->begin($id, [], false, true);

        $this->htmx('POST', '/datasets/' . $id . '/plan-card/rows', ['rows' => '250', 'no_limit' => '1'])->assertOk();
        $card = $this->htmx('GET', '/datasets/' . $id . '/plan-card')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#id="pc-rows"[^>]*><dt>How many</dt><dd><span class="pc-v" dir="auto">No limit</span>#', $card);
        $this->assertStringContainsString('<input type="checkbox" name="no_limit" value="1" checked> No limit', $card);
        $this->assertNull(SearchState::rowLimit(SearchState::fromArray($this->svc->getDataset($id)->search)->limits), 'the run waiting on the card takes it');

        $this->htmx('POST', '/datasets/' . $id . '/plan-card/rows', ['rows' => '250'])->assertOk();
        $this->assertSame(250, SearchState::rowLimit(SearchState::fromArray($this->svc->getDataset($id)->search)->limits));
    }

    /** Simo, 2026-12-10: "why am I not seeing an option for increasing the credit limit there?!" The plan card's Credit limit line. */
    public function test_the_plan_card_sets_its_credit_limit_or_none(): void
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $id = $ds->id;
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $id, 1, 1, ['queries' => ['dentists casablanca']], PlanStatus::Draft, [], [], ['perCycle' => 300], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->searchLoop()->begin($id, [], false, true);
        $limits = fn(): array => SearchState::fromArray($this->svc->getDataset($id)->search)->limits;

        $card = $this->htmx('GET', '/datasets/' . $id . '/plan-card')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#id="pc-credits"[^>]*><dt>Credit limit</dt><dd><span class="pc-v" dir="auto">Asks you past 1,000 credits</span>#', $card);
        $this->assertStringContainsString('id="pc-credits-n" type="text" name="credits" value="1,000" inputmode="numeric"', $card);

        // A figure as typed, its separators read ("12,500" is 12,500): the run waiting on the card takes it.
        $after = $this->htmx('POST', '/datasets/' . $id . '/plan-card/credits', ['credits' => '12,500'])->assertOk()->getBody();
        $this->assertStringContainsString('Raised the credit limit to 12,500 credits.', $after);
        $this->assertSame([12500, 12500], [(int) $limits()['ask_credits'], (int) $limits()['max_credits']]);

        // No limit: said on the line, the run takes it, the figure kept under it for when a limit is set again.
        $after = $this->htmx('POST', '/datasets/' . $id . '/plan-card/credits', ['credits' => '12,500', 'no_limit' => '1'])->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#id="pc-credits"[^>]*><dt>Credit limit</dt><dd><span class="pc-v" dir="auto">No limit</span>#', $after);
        $this->assertStringContainsString('name="credits" value="12,500" inputmode="numeric" autocomplete="off"><small>credits</small></span><label class="lim-none"><input type="checkbox" name="no_limit" value="1" checked> No limit', $after);
        $this->assertFalse(SearchState::creditsLimited($limits()));

        // A figure again lifts No limit; nothing out of range is saved.
        $this->htmx('POST', '/datasets/' . $id . '/plan-card/credits', ['credits' => '2000'])->assertOk();
        $this->assertTrue(SearchState::creditsLimited($limits()));
        $this->assertSame(2000, (int) $limits()['ask_credits']);
        $this->htmx('POST', '/datasets/' . $id . '/plan-card/credits', ['credits' => 'none'])->assertOk()->assertSee('Give a credit limit from 1 to 10,000,000, or pick No limit.');
        $this->assertSame(2000, (int) $limits()['ask_credits']);
    }
}
