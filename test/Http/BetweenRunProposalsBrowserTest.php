<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Changes between runs are proposals (spec item 2), in a real headless Chrome against a real server, at 1440 and 390 px,
 * a fresh search per width. With change_cards on, the planner's changes after run 1 wait in the command center's feed as
 * "Suggested for run 2", each with Apply, Edit and Skip, and "Apply all" and "Skip all" with two: Apply (by the keyboard)
 * puts the search in the plan, read back from the plan card's own route, keyboard focus staying on the card; Edit puts
 * the change's words in the prompt; Skip takes the last one off and the card leaves. Nothing says it as made ("Rules
 * adjusted after run 1"), nor does Setup list an Undo. With the switch off, a change the self-check made asks nothing in
 * the feed (no notice with OK since 2026-12-08): the plan card says it for the next runs with Undo, and Setup lists it with
 * its Undo; no card shows. Skipped when no Chrome or Chromium binary is installed.
 */
#[Group('browser')]
final class BetweenRunProposalsBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];

    private const ADD = ['id' => 'a1b2c3d4e5f6', 'kind' => 'add_query', 'query' => 'dentists maarif', 'label' => "Search also: 'dentists maarif'",
        'why' => 'Most rows came from searches naming a district', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z'];
    private const LOWER = ['id' => '0f1e2d3c4b5a', 'kind' => 'lower_host', 'host' => 'example.org', 'label' => 'Read last: example.org',
        'why' => 'Its pages gave few new rows', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z'];

    /** The card as a person sees it: its title, its proposals and the first one's buttons. */
    private const CARD = <<<'JS'
(() => {
  const t = e => e ? e.textContent.replace(/\s+/g, ' ').trim() : null;
  const c = document.getElementById('wb-proposals'), items = c ? [...c.querySelectorAll('[data-proposal]')] : [];
  return { title: c && !c.hidden && c.offsetParent !== null ? t(c.querySelector('.cc-card-t')) : null, items: items.length,
    buttons: items[0] ? [...items[0].querySelectorAll('.pr-acts button, .pr-acts a')].map(t) : [] };
})()
JS;

    /** The rest of the card: its hint, both at once, where it sits, and the page's own sideways scroll. */
    private const MORE = <<<'JS'
(() => {
  const t = e => e ? e.textContent.replace(/\s+/g, ' ').trim() : null;
  const c = document.getElementById('wb-proposals'), r = c.getBoundingClientRect();
  return { hint: t(c.querySelector('.hint')), all: [...c.querySelectorAll('.pr-all button')].map(t), inFeed: !!c.closest('#cc-feed'),
    fits: r.width > 0 && r.left >= -0.5 && r.right <= innerWidth + 0.5, scroll: document.documentElement.scrollWidth - document.documentElement.clientWidth };
})()
JS;

    /** Anything in the page about rules adjusted after a run (a notice, a run's line), when it shows: its words; false when none does. */
    private const ADJUSTED = <<<'JS'
(() => {
  const a = document.querySelector('#wb-adjusted, [data-cc-adjusted]');
  if (!a || a.hidden || a.offsetParent === null) return false;
  return a.textContent.replace(/\s+/g, ' ').trim();
})()
JS;

    /** The plan card's "Rules adjusted after run N": [its heading, its lines, its buttons]; false when it has none. */
    private const PLAN_ADJ = <<<'JS'
fetch(location.pathname + '/plan-card', { headers: { 'HX-Request': 'true' } }).then(r => r.text()).then(h => {
  const a = new DOMParser().parseFromString(h, 'text/html').querySelector('.pc-adj');
  return a ? [a.querySelector('h4').textContent.trim(), [...a.querySelectorAll('li')].map(l => l.textContent.trim()), [...a.querySelectorAll('button')].map(b => b.textContent.trim())] : false;
})
JS;

    /** Details, Setup: whether it lists "Changes after the first run" with their Undo. */
    private const SETUP = <<<'JS'
fetch(location.pathname + '/details/setup', { headers: { 'HX-Request': 'true' } }).then(r => r.text()).then(h => h.includes('id="setup-adjusted"'))
JS;

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_between_runs_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_between_runs_');
    }

    public function test_with_change_cards_the_changes_after_a_run_wait_as_a_card_with_apply_edit_and_skip(): void
    {
        $this->chromeOrSkip();
        [$svc, $storage] = $this->service();
        $flows = [];
        $ids = [];
        foreach (self::WIDTHS as $wh) {
            $ids[$wh[0]] = $id = $this->doneWithProposals($svc, $storage, true);
            $planCard = "fetch('/datasets/" . $id . "/plan-card', { headers: { 'HX-Request': 'true' } }).then(r => r.text())"
                . ".then(h => [...new DOMParser().parseFromString(h, 'text/html').querySelectorAll('#pc-sources .pc-src q > bdi')].map(e => e.textContent.trim()))";
            $flows[] = ['name' => 'proposals', 'path' => '/datasets/' . $id, 'widths' => [$wh], 'steps' => [
                ['probe' => 'card', 'js' => self::CARD],
                ['probe' => 'more', 'js' => self::MORE],
                ['probe' => 'adjusted', 'js' => self::ADJUSTED],
                ['probe' => 'setup', 'js' => self::SETUP],
                ['axe' => 'axe-page', 'rules' => ['aria-allowed-attr']],
                ['probe' => 'axe', 'js' => "axe.run('#wb-proposals', { runOnly: { type: 'rule', values: ['aria-allowed-attr', 'aria-valid-attr-value', 'button-name', 'link-name',"
                    . " 'list', 'listitem', 'color-contrast', 'target-size', 'label-content-name-mismatch'] }, resultTypes: ['violations'] }).then(r => r.violations.map(v => v.id + ': ' + v.nodes.map(n => n.target.join(' ')).join(', ')))"],
                ['shot' => 'proposals'],
                // Apply on the first, by the keyboard: the search joins the plan, the other stays, and focus stays on the card.
                ['focus' => '#wb-proposals [data-proposal="' . self::ADD['id'] . '"] button[type=submit]'],
                ['key' => 'Enter'],
                ['wait' => "document.querySelectorAll('#wb-proposals [data-proposal]').length === 1"],
                ['pause' => 300],
                ['probe' => 'focus-after-apply', 'js' => "(() => { const a = document.activeElement; return a && a.closest('#wb-proposals [data-proposal]') ? a.closest('[data-proposal]').getAttribute('data-proposal') + ':' + a.textContent.trim() : (a ? a.tagName + '#' + a.id : null); })()"],
                ['probe' => 'queries-after-apply', 'js' => $planCard],
                ['probe' => 'items-after-apply', 'js' => "document.querySelectorAll('#wb-proposals [data-proposal]').length"],
                ['probe' => 'all-after-apply', 'js' => "!!document.querySelector('#wb-proposals .pr-all')"],
                // Edit: the change's words in the prompt, to change and send.
                ['click' => '#wb-proposals [data-proposal] [data-cc-fill]'],
                ['probe' => 'prompt-after-edit', 'js' => "document.getElementById('cmp-text').value"],
                ['probe' => 'focus-after-edit', 'js' => "document.activeElement && document.activeElement.id"],
                ['js' => "document.getElementById('cmp-text').value = ''; true"],
                // Skip: the last one off, and the card leaves.
                ['click' => '#wb-proposals [data-proposal] form:last-of-type button'],
                ['wait' => "document.getElementById('wb-proposals').hidden"],
                ['probe' => 'card-after-skip', 'js' => "(() => { const c = document.getElementById('wb-proposals'); return { shown: !!(c && !c.hidden && c.offsetParent !== null) }; })()"],
                ['probe' => 'adjusted-after', 'js' => self::ADJUSTED],
                ['copy' => 'copy'],
            ]];
        }
        $this->server = $this->serveApp($storage, ['SJ_PARKED_ON' => 'change_cards']);
        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);
        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $this->assertSame(['title' => 'Suggested for run 2', 'items' => 2, 'buttons' => ['Apply', 'Edit', 'Skip']], $p["card-$w"], $at);
            $this->assertSame(['hint' => 'The planner suggests these changes after run 1. Nothing changes until you apply them.', 'all' => ['Apply all', 'Skip all'],
                'inFeed' => true, 'fits' => true, 'scroll' => 0], $p["more-$w"], $at);
            $this->assertFalse($p["adjusted-$w"], 'no "Adjusted after run 1" with Undo and OK' . $at);
            $this->assertFalse($p["setup-$w"], 'nor an Undo in Setup: nothing was changed' . $at);
            $this->assertSame([], $p["axe-$w"], 'the card passes axe' . $at);
            $this->assertSame(self::LOWER['id'] . ':Apply', $p["focus-after-apply-$w"], 'focus on the next proposal\'s Apply' . $at);
            $this->assertContains('dentists maarif', $p["queries-after-apply-$w"], $at);
            $this->assertSame(1, $p["items-after-apply-$w"], $at);
            $this->assertFalse($p["all-after-apply-$w"], 'one left: no Apply all' . $at);
            $this->assertSame('Read last: example.org', $p["prompt-after-edit-$w"], $at);
            $this->assertSame('cmp-text', $p["focus-after-edit-$w"], $at);
            $this->assertFalse($p["card-after-skip-$w"]['shown'], $at);
            $this->assertFalse($p["adjusted-after-$w"], $at);
            $this->assertSame([], $p["copy-$w"], $at);
            // What the server holds: the applied search in the plan for run 2, the skipped host never read last, nothing open.
            $id = $ids[$w];
            $this->assertSame(['dentists casablanca', 'dentists maarif'], $svc->approvedPlan($id)->body['queries'], $at);
            $this->assertArrayNotHasKey('lowered', $svc->frontier($id), $at);
            $this->assertSame([], $svc->openProposals($id), $at);
            $this->assertSame(['accepted', 'skipped'], array_column((array) $svc->getDataset($id)->stats['proposals'], 'state'), $at);
        }
    }

    public function test_with_the_switch_off_a_change_the_self_check_made_is_on_the_plan_card_with_undo_and_asks_nothing(): void
    {
        $this->chromeOrSkip();
        [$svc, $storage] = $this->service();
        $id = $this->doneWithProposals($svc, $storage, false);
        $this->server = $this->serveApp($storage);
        $out = $this->runFlows($this->server, [['name' => 'off', 'path' => '/datasets/' . $id, 'widths' => self::WIDTHS, 'steps' => [
            ['probe' => 'adjusted', 'js' => self::ADJUSTED],
            ['probe' => 'plan-adj', 'js' => self::PLAN_ADJ],
            ['probe' => 'setup', 'js' => self::SETUP],
            ['probe' => 'card', 'js' => self::CARD],
            ['shot' => 'proposals-off'],
        ]]]);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);
        foreach (self::WIDTHS as [$w]) {
            $this->assertFalse($p["adjusted-$w"], 'nothing in the feed asks for an OK at ' . $w . ': ' . $o);
            $this->assertSame(['Rules adjusted after run 1', ['1 more web search: dentists maarif'], ['Undo these changes']], $p["plan-adj-$w"],
                'the plan card says it for the next runs, with Undo, at ' . $w . ': ' . $o);
            $this->assertTrue($p["setup-$w"], 'its Undo in Setup too at ' . $w . ': ' . $o);
            $this->assertSame(['title' => null, 'items' => 0, 'buttons' => []], $p["card-$w"], 'no card with the switch off at ' . $w . ': ' . $o);
        }
    }

    /** @return array{0: RunService, 1: string} a service on a fresh storage (self-hosted, a data key saved) and the storage */
    private function service(): array
    {
        $storage = $this->tmp . '/storage';
        mkdir($storage);
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        (new \App\Lib\Settings\SettingsStore($storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        return [RunServiceFactory::fileBacked($storage, null, $exec, $dispatcher), $storage];
    }

    /**
     * Done after run 1 (SearchStates::done), the self-check's record and its two proposals stored as SelfCheck stores them
     * with the changes waiting ($proposed), or the record of a change it made (with the switch off) and the same two in
     * stats.proposals, never shown then.
     */
    private function doneWithProposals(RunService $svc, string $storage, bool $proposed): string
    {
        $id = SearchStates::done($svc, $storage);
        $search = (string) $svc->getDataset($id)->search['id'];
        $record = ['search_id' => $search, 'pass' => 1, 'at' => '2026-11-21T09:00:00Z', 'used_llm' => true, 'findings' => [], 'undone' => false] + ($proposed
            ? ['adjustments' => [], 'proposed' => [self::ADD['id'], self::LOWER['id']], 'note' => 'Proposed after pass 1: 2 changes for you to accept or skip.']
            : ['adjustments' => [['kind' => 'add_queries', 'queries' => ['dentists maarif'], 'why' => '']], 'note' => 'Adjusted after pass 1: added 1 search (dentists maarif).']);
        $svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['proposals' => [self::ADD, self::LOWER], 'self_check' => $record])]);
        return $id;
    }
}
