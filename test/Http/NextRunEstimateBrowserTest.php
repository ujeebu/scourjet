<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunServiceFactory};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Run 2's plan card says the next run's one estimate (checkpoint B, a and b: Estimates::nextRun), in a real headless Chrome
 * against a real server, at 1440 and 390 px. A finished search whose two runs measured no pages (no journal to estimate
 * from) waits on Find more's card: the card's cost and the header's next run say what a run took on average, 320 credits and
 * $0.12 of AI (300 and 340 page credits, $0.10 and $0.14 of AI), never "has not run before". One whose runs spent nothing has
 * no estimate, and the card says the runs so far left too little to estimate from. Self-hosted. Skipped when no Chrome or
 * Chromium binary is installed.
 */
#[Group('browser')]
final class NextRunEstimateBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];

    /** The plan card's cost line, its whole text, and the header's next run. */
    private const CARD = <<<'JS'
(() => {
  const t = e => e ? e.textContent.replace(/\s+/g, ' ').trim() : null;
  const cost = document.querySelector('#plan-card #pc-cost');
  return { cost: t(cost && cost.querySelector('.pc-price b')), costLine: t(cost && cost.querySelector('dd')), shown: !!cost && cost.offsetParent !== null,
    text: t(document.querySelector('#plan-card')), next: t(document.querySelector('#cc-spend .cc-spend-next')) };
})()
JS;

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_next_run_browser_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_next_run_browser_');
    }

    public function test_run_2s_plan_card_estimates_from_the_runs_so_far(): void
    {
        $this->chromeOrSkip();
        $storage = $this->tmp . '/storage';
        mkdir($storage);
        [$ran, $spentNothing] = $this->seed($storage);
        $this->server = $this->serveApp($storage);
        $flows = [];
        foreach (['ran' => $ran, 'nothing' => $spentNothing] as $tag => $id) {
            $flows[] = ['name' => $tag, 'path' => '/datasets/' . $id, 'widths' => self::WIDTHS, 'steps' => [
                ['wait' => "!!document.querySelector('#plan-card #pc-cost')"], ['probe' => 'card-' . $tag, 'js' => self::CARD], ['shot' => 'next-run-' . $tag]]];
        }
        $out = $this->runFlows($this->server, $flows);
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);
        foreach (self::WIDTHS as [$w]) {
            $p = $out['probes']["card-ran-$w"] ?? [];
            $at = ' at ' . $w . ': ' . json_encode($p, JSON_UNESCAPED_SLASHES);
            $this->assertSame('About 320 credits and $0.12 of AI', $p['cost'] ?? null, 'the card\'s cost' . $at);
            $this->assertTrue($p['shown'] ?? false, 'the cost line is shown' . $at);
            $this->assertStringNotContainsString('has not run before', (string) ($p['text'] ?? ''), $at);
            $this->assertSame('Next run: about 320 credits and $0.12 of AI', $p['next'] ?? null, 'the header\'s next run' . $at);
            $n = $out['probes']["card-nothing-$w"] ?? [];
            $this->assertSame('Not estimated: the runs so far left too little to estimate from.', $n['costLine'] ?? null, 'nothing spent' . $at . json_encode($n));
        }
    }

    /** Two finished searches that ran twice, waiting on Find more's card: one whose runs spent 300 and 340 page credits and $0.10 and $0.14 of AI, one whose runs spent nothing. @return array{0: string, 1: string} */
    private function seed(string $storage): array
    {
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $was = getenv('SCOURJET_STORAGE');
        putenv('SCOURJET_STORAGE=' . $storage);
        try {
            $svc = RunServiceFactory::fileBacked($storage, null, $exec, $dispatcher);
            (new \App\Lib\Settings\SettingsStore($storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
            $ids = [];
            foreach ([[[300.0, 0.1], [340.0, 0.14]], [[0.0, 0.0], [0.0, 0.0]]] as $passes) {
                $id = SearchStates::done($svc, $storage, 12, 4, ['passes' => $passes]);
                $svc->searchLoop()->findMore($id, true);
                $ids[] = $id;
            }
        } finally {
            putenv($was === false ? 'SCOURJET_STORAGE' : 'SCOURJET_STORAGE=' . $was);
        }
        return [$ids[0], $ids[1]];
    }
}
