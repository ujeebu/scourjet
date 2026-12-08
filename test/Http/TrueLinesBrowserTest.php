<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, StrategyProposals};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Two lines that say what is true (checkpoint B, c and d), in a real headless Chrome against a real server, at 1440 and 390
 * px. "You can leave this page" is in the command center only while a search plans or runs: never in a done, waiting or
 * stopped search's markup, not even hidden, nor after a between-run proposal's Apply on a done search (change_cards on); a
 * running search shows it. The toolbar's count is the search's rows, the confirmed among them (Simo, 2026-12-08): run 2's plan
 * waiting after run 1 found 12 says "12 rows · all confirmed". Skipped when no Chrome or Chromium binary is installed.
 */
#[Group('browser')]
final class TrueLinesBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];

    /** The command center's whole text, hidden parts included (textContent). */
    private const FEED = "(document.getElementById('cc') || document.body).textContent.replace(/\\s+/g, ' ')";

    /** The toolbar's count and the words after it, before its activity (.what). */
    private const COUNT = <<<'JS'
(() => {
  const c = document.getElementById('wb-count');
  if (!c) return null;
  let t = c.textContent;
  for (let n = c.nextSibling; n && !(n.classList && n.classList.contains('what')); n = n.nextSibling) t += n.textContent;
  return t.replace(/\s+/g, ' ').trim();
})()
JS;

    /** The leave line: shown, with its words. */
    private const LEAVE = "(e => !!e && !e.hidden && e.offsetParent !== null && /^You can leave this page\\./.test(e.textContent.trim()))(document.getElementById('wb-leave'))";

    private const ADD = 'a1b2c3d4e5f6';

    private string $tmp;
    /** @var list<TestServer> */
    private array $servers = [];

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_true_lines_');
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $s) { $s->stop(); }
        TestDir::remove($this->tmp, 'sj_true_lines_');
    }

    public function test_the_leave_line_and_the_toolbar_count_say_what_is_true(): void
    {
        $this->chromeOrSkip();
        // A server per switch: the states as release 66 shows them, and a done search's between-run proposals (change_cards on).
        $plain = $this->tmp . '/plain';
        $cards = $this->tmp . '/cards';
        mkdir($plain);
        mkdir($cards);
        $ids = $this->seed($plain, static function (RunService $svc, string $storage): array {
            $waiting = SearchStates::done($svc, $storage, 12);
            $svc->searchLoop()->findMore($waiting, true);   // run 2's plan, waiting on its card after run 1 found 12
            return ['done' => SearchStates::done($svc, $storage, 12), 'waiting' => $waiting, 'stopped' => SearchStates::stopped($svc, $storage),
                'running' => SearchStates::running($svc, $storage)];
        });
        // A search per width: an Apply answers its proposal for good.
        $proposed = $this->seed($cards, fn(RunService $svc, string $storage): array => array_combine(array_column(self::WIDTHS, 0),
            array_map(fn(): string => $this->withProposals($svc, SearchStates::done($svc, $storage, 12)), self::WIDTHS)));
        $flows = [];
        foreach ($ids as $s => $id) {
            $flows[] = ['name' => $s, 'path' => '/datasets/' . $id, 'widths' => self::WIDTHS, 'steps' => [
                ['probe' => "feed-text-$s", 'js' => self::FEED], ['probe' => "toolbar-count-$s", 'js' => self::COUNT],
                ['probe' => "leave-shown-$s", 'js' => self::LEAVE], ['shot' => "true-lines-$s"]]];
        }
        $p = $this->play($plain, $flows);
        $p += $this->play($cards, array_map(static fn(array $wh): array => ['name' => 'after-apply', 'path' => '/datasets/' . $proposed[$wh[0]], 'widths' => [$wh], 'steps' => [
            ['wait' => "!!document.querySelector('#wb-proposals [data-proposal=\"" . self::ADD . "\"] button[type=submit]')"],
            ['click' => '#wb-proposals [data-proposal="' . self::ADD . '"] button[type=submit]', 'after' => 900], ['pause' => 500],
            ['probe' => 'applied-after-apply', 'js' => "!document.querySelector('#wb-proposals [data-proposal=\"" . self::ADD . "\"] button[type=submit]')"],
            ['probe' => 'feed-text-after-apply', 'js' => self::FEED], ['probe' => 'leave-shown-after-apply', 'js' => self::LEAVE], ['shot' => 'true-lines-after-apply']]], self::WIDTHS));
        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w;
            foreach (['done', 'waiting', 'stopped', 'after-apply'] as $s) {
                $this->assertIsString($p["feed-text-$s-$w"] ?? null, $s . $at);
                $this->assertStringNotContainsString('You can leave this page', $p["feed-text-$s-$w"], $s . $at);   // textContent: not even hidden
                $this->assertFalse($p["leave-shown-$s-$w"], $s . $at);
            }
            $this->assertTrue($p["applied-after-apply-$w"], 'the proposal was applied' . $at);
            $this->assertTrue($p["leave-shown-running-$w"], 'running' . $at);
            $this->assertStringContainsString('You can leave this page. The search keeps running', $p["feed-text-running-$w"], 'running' . $at);
            $this->assertSame('12 rows · all confirmed', $p["toolbar-count-waiting-$w"], 'run 2\'s plan waiting after run 1 found 12' . $at);
            $this->assertSame('12 rows · all confirmed', $p["toolbar-count-done-$w"], 'done' . $at);
        }
        foreach ($proposed as $w => $id) { $this->assertSame(StrategyProposals::ACCEPTED, $this->proposalState($cards, $id), 'the Apply was the proposal\'s at ' . $w); }
    }

    /**
     * The searches $make makes in $storage, on a service whose passes stay queued and read no page.
     * @param \Closure(RunService, string): array<string, string> $make @return array<string, string>
     */
    private function seed(string $storage, \Closure $make): array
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
            return $make($svc, $storage);
        } finally {
            putenv($was === false ? 'SCOURJET_STORAGE' : 'SCOURJET_STORAGE=' . $was);
        }
    }

    /** The done search $id with the planner's two changes after its run 1, open (between-run proposals, as checkpoint B's harness seeds them). */
    private function withProposals(RunService $svc, string $id): string
    {
        $add = ['id' => self::ADD, 'kind' => 'add_query', 'query' => 'dentists maarif', 'label' => "Search also: 'dentists maarif'",
            'why' => 'Most rows came from searches naming a district', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z'];
        $lower = ['id' => '0f1e2d3c4b5a', 'kind' => 'lower_host', 'host' => 'example.org', 'label' => 'Read last: example.org',
            'why' => 'Its pages gave few new rows', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z'];
        $record = ['search_id' => (string) $svc->getDataset($id)->search['id'], 'pass' => 1, 'at' => '2026-11-21T09:00:00Z', 'used_llm' => true, 'findings' => [],
            'undone' => false, 'adjustments' => [], 'proposed' => [$add['id'], $lower['id']], 'note' => 'Proposed after pass 1: 2 changes for you to accept or skip.'];
        $svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['proposals' => [$add, $lower], 'self_check' => $record])]);
        return $id;
    }

    private function proposalState(string $storage, string $id): ?string
    {
        $ds = json_decode((string) file_get_contents($storage . '/datasets/' . $id . '.json'), true);
        foreach ((array) ($ds['stats']['proposals'] ?? []) as $p) {
            if (($p['id'] ?? null) === self::ADD) { return $p['state'] ?? null; }
        }
        return null;
    }

    /**
     * $flows on a server of their own over $storage (change_cards on for the proposals' storage).
     * @param list<array<string, mixed>> $flows @return array<string, mixed> the probes
     */
    private function play(string $storage, array $flows): array
    {
        $server = $this->serveApp($storage, str_ends_with($storage, '/cards') ? ['SJ_PARKED_ON' => 'change_cards'] : []);
        $this->servers[] = $server;
        $out = $this->runFlows($server, $flows);
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);
        return $out['probes'];
    }
}
