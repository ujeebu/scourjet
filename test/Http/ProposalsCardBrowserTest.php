<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FilePlanVersionRepository;
use App\Lib\Harvester\Service\{ProposalCard, RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, Workbook};
use App\Test\Support\TestDir;
use PHPUnit\Framework\Attributes\Group;

/**
 * "Suggested for run N" (spec item 2; spec 6.1, the plan card, point 10): the engine's proposals (the workbook state's
 * `proposals`, [] while change_cards and strategy_approval are off) show in the command center's feed, each with Apply,
 * Edit and Skip, and all at once where there are several; each answer posts accept[] or skip[] (an id or "all") to
 * /datasets/{id}/proposals, whose answer is the state's regions. Here the page is the server's own render with two
 * proposals put in its state, and a stand-in XMLHttpRequest answers as the route would (the real route and page:
 * BetweenRunProposalsBrowserTest).
 * At 1280, 1024 and 360 px, with no sideways page scroll; with no proposal the card is not there. SJ_PROPOSALS_SHOTS
 * also saves the screenshots. Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class ProposalsCardBrowserTest extends ScourjetHttpTestCase
{
    use BrowserPage;

    private const PROPOSALS = [
        ['id' => 'a1b2c3d4e5f6', 'kind' => 'add_query', 'payload' => ['query' => 'dental clinics casablanca anfa'], 'label' => 'Add the search "dental clinics casablanca anfa"',
         'why' => 'Most rows came from searches naming a district', 'source' => 'self_check', 'state' => 'pending', 'at' => '2026-11-19T09:00:00Z'],
        ['id' => '0f1e2d3c4b5a', 'kind' => 'lower_host', 'payload' => ['host' => 'pagesjaunes.ma'], 'label' => 'Read pagesjaunes.ma last',
         'why' => 'Its pages gave few new rows', 'source' => 'self_check', 'state' => 'pending', 'at' => '2026-11-19T09:00:00Z'],
    ];

    public function test_the_card_lists_the_proposals_and_each_answer_posts_and_comes_back_as_the_states_regions(): void
    {
        $chrome = $this->chromeOrSkip();
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') { $this->markTestSkipped('no node'); }
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher);
        RunServiceProvider::set($svc);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        $svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'done', 'passes' => 1])->toArray()]);
        (new \App\Lib\Settings\SettingsStore($this->tmpDir))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);

        $page = $this->get('/datasets/' . $ds->id)->assertOk()->getBody();
        // With no proposal (the switches off) the card is there, empty and hidden.
        $this->assertMatchesRegularExpression('#<section id="wb-proposals" class="proposals cc-card" data-proposal-card hidden>\s*</section>#', $page);

        $wb = (new Workbook($svc))->snapshot($ds->id)['state'];
        $render = static function (array $wb, string $region): string {
            ob_start();
            include APP_VIEW_PATH . '/dataset/_state.tpl.php';
            return (string) ob_get_clean();
        };
        $wb = ['nextRun' => 2] + $wb;   // the run the proposals are for: run 1 done
        // The state's card for these proposals, as the state makes it (Workbook: ProposalCard::betweenRuns).
        $with = static fn(array $p): array => ['proposals' => $p, 'proposalCard' => ProposalCard::betweenRuns($ds->id, $p, 2)];
        $two = $render($with(self::PROPOSALS) + $wb, 'proposals');
        $this->assertStringContainsString('<h3 class="cc-card-t" id="wb-proposals-title">Suggested for run 2</h3>', $two);
        $this->assertStringContainsString('<input type="hidden" name="accept[]" value="all">', $two);
        $page = (string) preg_replace('#<section id="wb-proposals".*?</section>#s', $two, $page, 1);
        // The route's answers: the state's regions (#wb-state first, the rest out of band), the card with one proposal, then none.
        $answers = ['one' => $render($with([self::PROPOSALS[1]]) + $wb, 'all'), 'none' => $render($with([]) + $wb, 'all')];

        $dir = $this->tmpDir . '/page';
        mkdir($dir . '/js', 0777, true);
        mkdir($dir . '/css', 0777, true);
        $static = dirname(__DIR__, 2) . '/app/Static';
        foreach (glob($static . '/js/*.js') ?: [] as $f) { copy($f, $dir . '/js/' . basename($f)); }
        foreach (glob($static . '/css/*.css') ?: [] as $f) { copy($f, $dir . '/css/' . basename($f)); }
        $page = (string) preg_replace('#(src|href)="/(js|css)/([^"?]+)(\?[^"]*)?"#', '$1="$2/$3"', $page);
        // The stand-in answers each post by its own body (kept before it answers).
        $early = self::fakeXhr() . "\nwindow.__answers = " . json_encode($answers) . ";\n"
            . "var __send = XMLHttpRequest.prototype.send; XMLHttpRequest.prototype.send = function (b) { this.__body = b == null ? '' : String(b); return __send.call(this, b); };\n"
            . "window.__answer = function (x) { var b = decodeURIComponent(x.__body || '');"
            . " if (x.method === 'POST' && /accept\\[\\]=a1b2c3d4e5f6/.test(b)) return { status: 200, body: window.__answers.one, delay: 150 };"
            . " if (x.method === 'POST' && /skip\\[\\]=/.test(b)) return { status: 200, body: window.__answers.none, delay: 150 };"
            . " return { status: 204, body: '', delay: 50 }; };";
        $page = str_ireplace('</body>', '<script>' . $early . '</script></body>', $page);
        file_put_contents($dir . '/index.html', $page);

        $cmd = [$node, __DIR__ . '/browser/proposals.mjs', $chrome, 'file://' . $dir . '/index.html', $this->tmpDir . '/profile'];
        if (($shots = (string) getenv('SJ_PROPOSALS_SHOTS')) !== '') { $cmd[] = '--shots=' . $shots; }
        $json = (string) shell_exec('timeout 240 ' . implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>/dev/null');
        $out = json_decode(trim($json), true);
        $this->assertIsArray($out, 'the driver answered: ' . $json);
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? ''));
        $o = json_encode($out);
        $url = '/datasets/' . $ds->id . '/proposals';
        foreach (['desktop', 'laptop', 'phone'] as $w) {
            $at = $out['widths'][$w] ?? [];
            $this->assertSame(['shown' => true, 'items' => ['a1b2c3d4e5f6:Add the search "dental clinics casablanca anfa"', '0f1e2d3c4b5a:Read pagesjaunes.ma last'], 'all' => true, 'page' => 0], $at['before'], $w . ': ' . $o);
            $this->assertSame(['Apply', 'Edit', 'Skip'], $at['buttons'], $w . ': ' . $o);
            $this->assertTrue($at['accepted'], $w . ': ' . $o);
            $this->assertSame(['shown' => true, 'items' => ['0f1e2d3c4b5a:Read pagesjaunes.ma last'], 'all' => false, 'page' => 0], $at['afterAccept'], $w . ': ' . $o);
            $this->assertTrue($at['skipped'], $w . ': ' . $o);
            $this->assertSame(['shown' => false, 'items' => [], 'all' => false, 'page' => 0], $at['afterSkip'], $w . ': ' . $o);
            $posts = array_values(array_filter($at['sent'], static fn(string $s): bool => str_starts_with($s, 'POST')));
            $this->assertSame(['POST ' . $url . ' accept[]=a1b2c3d4e5f6', 'POST ' . $url . ' skip[]=0f1e2d3c4b5a'], $posts, $w . ': ' . $o);
        }
        // The stand-in XMLHttpRequest fires its load events with no event object, which htmx's progress reading trips on:
        // the harness's own error, not the page's.
        $errors = array_values(array_filter($out['pageErrors'] ?? [], static fn(string $e): bool => !str_contains($e, "reading 'lengthComputable'")));
        $this->assertSame([], $errors, 'no script error');
    }
}
