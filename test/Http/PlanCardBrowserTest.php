<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FilePlanVersionRepository;
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory};
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The plan card (spec 6.1) in the command center's feed (spec 6.4), in a real headless Chrome against a real server
 * (php -S, HTMX), at 1280, 1024 and 360 px: a search waiting on its plan opens with the card in the feed, Proceed in view
 * at its foot; a line's pencil opens its editor in place and Save changes the line, which says Changed, with the card's
 * cost made again; Esc closes an editor and gives focus back; a source is removed and a column added; Advanced setup
 * opens Setup over the table; Plan brings the card back; Proceed starts run 1 and the run's block takes the card's place;
 * a search waiting with a question opens on it with Proceed off and its reason. One orange action; nothing scrolls
 * sideways. SJ_PLAN_SHOTS=<dir> also saves the screenshots. Skipped
 * when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class PlanCardBrowserTest extends TestCase
{
    private string $tmp;
    private string $storage;
    private ?TestServer $server = null;
    private RunService $svc;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_plan_card_');
        $this->storage = $this->tmp . '/storage';
        mkdir($this->storage);
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->storage, null, $exec, $dispatcher);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_plan_card_');
    }

    public function test_the_plan_card_in_the_feed_changes_in_place_and_proceeds_at_three_widths(): void
    {
        $chrome = $this->binary(['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser']);
        $node = $this->binary(['node']);
        $pairs = [];
        for ($i = 0; $i < 3; $i++) { $pairs[] = $this->ready() . ',' . $this->question(); }
        (new \App\Lib\Settings\SettingsStore($this->storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $this->server = new TestServer(dirname(__DIR__, 2), $this->tmp . '/server.log',
            ['SCOURJET_STORAGE' => $this->storage, 'PATH' => (string) getenv('PATH'), 'HOME' => $this->tmp, 'PHP_CLI_SERVER_WORKERS' => '4',
             'http_proxy' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9'], dirname(__DIR__) . '/Support/steer-test-router.php');

        $cmd = [$node, __DIR__ . '/browser/plan-card.mjs', $chrome, $this->server->url(), $this->tmp . '/profile', ...$pairs];
        if (($shots = (string) getenv('SJ_PLAN_SHOTS')) !== '') { $cmd[] = '--shots=' . $shots; }
        $json = (string) shell_exec('timeout 300 ' . implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>/dev/null');
        $out = json_decode(trim($json), true);
        $this->assertIsArray($out, 'the driver answered: ' . $json . "\n" . @file_get_contents($this->tmp . '/server.log'));
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? '') . "\n" . @file_get_contents($this->tmp . '/server.log'));
        $o = json_encode($out);

        foreach (['desktop', 'laptop', 'phone'] as $w) {
            $at = $out['widths'][$w] ?? [];
            $say = $w . ': ' . $o;
            // 1. The card in the command center's feed (spec 6.4), editable, Proceed in view; the one orange action.
            $this->assertTrue($at['opened'], $say);
            $this->assertSame([false, 'The plan for run 1', 'Before we start'], [$at['sheet'], $at['who'], $at['title']], $say);
            $this->assertSame(['row' => 'dentist', 'columns' => 'Name, Phone number', 'where' => 'Casablanca', 'rows' => 'Up to 200 rows', 'sources' => 4], $at['lines'], $say);
            $this->assertSame(1, $at['primaries'], $w . ': one orange action: ' . $o);
            $this->assertSame(['page' => 0, 'feed' => 0, 'proceedInView' => true, 'sticky' => false], $at['fits1'], $say);
            // 2. In place, said, the card's cost with it; Esc.
            $this->assertSame(['shown' => true, 'focused' => true, 'expanded' => 'true'], $at['rowsEditor'], $say);
            $this->assertTrue($at['rowsSaved'], $say);
            $this->assertSame(['changed' => true, 'tag' => 'Changed', 'said' => 'Saved how many rows.'], $at['rowsChanged'], $say);
            $this->assertMatchesRegularExpression('/^About [\d,]+ credits/', (string) $at['costLine'], $say);
            $this->assertSame(['closed' => true, 'focusOnPen' => true, 'ccOpen' => true], $at['esc'], $w . ': Esc closes the editor, nothing else: ' . $o);
            $this->assertSame(['page' => 0, 'feed' => 0, 'proceedInView' => true, 'sticky' => false], $at['fits2'], $say);
            // 3. A source removed, a column added.
            $this->assertTrue($at['sourceRemoved'] && $at['columnAdded'], $say);
            $this->assertSame(['page' => 0, 'feed' => 0, 'proceedInView' => true, 'sticky' => false], $at['fits3'], $say);
            // 4. Setup over the table, Plan back to the card, Proceed: the run's block in its place.
            $this->assertTrue($at['setup'] && $at['setupOverTable'] && $at['back'] && $at['backInView'] && $at['proceeded'], $say);
            $this->assertSame(['pill' => 'Run 1 · running', 'run' => 'Run 1', 'ready' => true, 'primaries' => 0,
                'cmds' => ['Pause', 'Stop', 'Plan', 'Columns', 'Sources']], $at['afterProceed'], $say);
            // 5. The question first, on its card: its options (the best guess marked), Continue off until one is answered, no Proceed.
            $this->assertTrue($at['qOpened'], $say);
            $this->assertSame(['ScourJet', 'Needs you'], [$at['qWho'], $at['qPill']], $say);
            $this->assertSame(['text' => 'Do you want companies that buy scraping APIs, or that sell them?', 'options' => ['Buyers', 'Sellers'],
                'best' => 'Best guess', 'proceed' => false, 'continueDisabled' => true, 'guesses' => 'Use your best guesses'], $at['question'], $say);
            $this->assertSame(['page' => 0, 'feed' => 0], $at['fits5'], $say);
        }
        $this->assertSame([], $out['pageErrors'] ?? [], 'no script error');
    }

    /** A search waiting on its plan-ready card. */
    private function ready(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone_number', 'type' => 'string']]);
        $this->svc->patchDataset($ds->id, static fn(Dataset $d): array => ['sources' => $d->sources + ['location' => 'Casablanca', 'serp_location' => 'Casablanca, Morocco'],
            'budget' => array_replace($d->budget, ['max_rows' => 200])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, [
            'queries' => ['dentists casablanca', 'dentiste casablanca', 'site:pagesjaunes.ma dentiste casablanca', 'cabinet dentaire casablanca', 'orthodontiste casablanca', 'dental clinic casablanca'],
            'seeds' => ['https://www.dabadoc.com/ma/dentiste/casablanca'], 'entity_type' => 'dentist',
        ], PlanStatus::Draft, [], ['verdict' => 'pass', 'supplyRange' => ['min' => 120, 'max' => 400]], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($this->storage . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->searchLoop()->begin($ds->id, [], false, true);
        return $ds->id;
    }

    /** A search waiting with the engine's question (understand_first's pending.question). */
    private function question(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Companies that use scraping APIs', [['name' => 'company', 'type' => 'string']]);
        $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'waiting',
            'pending' => ['question' => ['text' => 'Do you want companies that buy scraping APIs, or that sell them?', 'options' => ['Buyers', 'Sellers']]]])->toArray()]);
        return $ds->id;
    }

    /** @param list<string> $names */
    private function binary(array $names): string
    {
        if (getenv('SJ_SKIP_BROWSER')) { $this->markTestSkipped('SJ_SKIP_BROWSER is set'); }
        foreach ($names as $bin) {
            $path = trim((string) shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null'));
            if ($path !== '' && !str_starts_with($path, '/snap/')) { return $path; }
        }
        $this->markTestSkipped('no ' . $names[0]);
    }
}
