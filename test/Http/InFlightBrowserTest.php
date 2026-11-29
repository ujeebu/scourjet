<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunServiceFactory};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * One change at a time on the page (docs/ui/in-flight-actions.md; sj.js sjHold), in a real headless Chrome against the
 * self-hosted router, at 1366 and 390 px:
 * - a message on its way (its request answered late, X-Sj-Test-Delay): the plan card's Proceed and pencils are disabled,
 *   aria-disabled, titled "Waiting for the answer"; Cancel and Advanced setup stay, Share and Export wait only for a row
 *   ("Nothing to export yet": that plan has none); Enter sends nothing more and
 *   keeps the words typed meanwhile; a click on the held Proceed sends nothing. The request failing (500) lets them go, as they
 *   were (titles included);
 * - the search planning: the send button waits ("Planning…"), Enter sends nothing and keeps the words, Cancel and Advanced
 *   setup stay, Setup's Save waits; once the state says the planning is over they come back;
 * - a message given up past its deadline (window.sjHoldMs): everything comes back, the message says so, the words are back;
 * - a message answered on a finished search: Find more and the columns' Add and Remove wait, a column's Hide, the rows' marks
 *   and Export do not; the answer lets them go;
 * - the workbook header's controls over the rows (Share, Export, the row views, Complete only, Select) wait "Planning…" while
 *   the search plans, with no row yet or with a run's rows, and come back once planned; Stop, Cancel, Advanced setup, the
 *   command center's menu and the Columns menu never wait for it;
 * - with no row (any state) Share and Export wait "Nothing to export yet" and Share's dialog does not open, even for a
 *   script's click; the first row counted lets them go; during a run with rows they stay, the Export menu opens.
 */
#[Group('browser')]
final class InFlightBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1366, 900], [390, 844]];

    /** Every POST the page sends is recorded in window.__posts; the next message's request can be made late (and broken). */
    private const RECORD = <<<'JS'
(() => {
  window.__posts = [];
  const open = XMLHttpRequest.prototype.open;
  XMLHttpRequest.prototype.open = function (m, u) { if (String(m).toUpperCase() === 'POST') window.__posts.push(String(u)); return open.apply(this, arguments); };
  window.__slow = null;
  document.body.addEventListener('htmx:configRequest', e => {
    const s = window.__slow;
    if (!s || !e.detail.elt || e.detail.elt.id !== 'cmp-form') return;
    e.detail.headers['X-Sj-Test-Delay'] = String(s.delay);
    if (s.status) e.detail.headers['X-Sj-Test-Status'] = String(s.status);
    window.__slow = null;
  });
  return true;
})()
JS;

    /** The controls' states, the held count, the messages sent, the prompt and the toast. */
    private const STATES = <<<'JS'
(() => {
  const q = s => document.querySelector(s);
  const st = e => e ? { disabled: !!e.disabled, aria: e.getAttribute('aria-disabled'), title: e.getAttribute('title'), held: e.hasAttribute('data-held') } : null;
  const t = q('#sj-toast');
  return {
    proceed: st(q('button[form="pc-go"]')), pencil: st(q('#plan-card [data-pc-edit]')), send: st(q('#cmp-form .cc-send')),
    cancel: st(q('#wb-chips button[data-cmd="cancel"]')), setupChip: st(q('#wb-chips button[data-cmd="setup"]')),
    more: st(q('#wb-chips button[data-cmd="more"]')), share: st(q('#wb-share')), exportBtn: st(q('#wb-export [data-menu]')),
    colRemove: st(q('#wb-head button[name="column_menu"][value="remove"]')), colHide: st(q('#wb-head button[name="column_menu"][value="hide"]')),
    rowMark: st(q('#wb-rows button[hx-post]')), setupSave: st(q('#details-pane form[hx-post$="/settings"] button[type="submit"]')),
    completeOnly: st(q('[data-complete-only]')), select: st(q('[data-select-mode]')), viewCut: st(q('.wb-filters [data-view="cut"]')),
    cols: st(q('.colsmw [data-menu]')), stop: st(q('#wb-ctl button.stop')), ccRuns: st(q('#cc [data-cmd="runs"]')),
    shareOpen: !q('#share-wrap').hidden, shareBody: q('#share-dlg').innerHTML.trim().length, exportOpen: !q('#export-menu').hidden,
    held: document.querySelectorAll('[data-held]').length, assist: (window.__posts || []).filter(u => /\/assist$/.test(u)).length,
    planCard: (window.__posts || []).filter(u => /\/plan-card\//.test(u)).length,
    prompt: q('#cmp-text').value, toast: t && !t.hidden ? t.textContent.replace('✕', '').trim() : ''
  };
})()
JS;

    /** The stream's state frame as it lands when planning ends: #wb-state again, waiting. */
    private const PLANNED = <<<'JS'
(() => {
  const s = document.getElementById('wb-state'), n = s.cloneNode(true);
  n.setAttribute('data-status', 'waiting');
  s.replaceWith(n);
  document.dispatchEvent(new CustomEvent('sj:state', { detail: { prev: 'planning', status: 'waiting' } }));
  return true;
})()
JS;

    /** The table's first row counted, as workbook.js counts a row the stream adds (#wb-count). */
    private const FIRST_ROW = "(() => { document.getElementById('wb-count').textContent = '1'; return true; })()";

    private const QUIET = "!document.querySelector('.htmx-request') && !document.querySelector('#cmp-form .is-busy')";

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_in_flight_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_in_flight_');
    }

    public function test_what_waits_while_a_message_is_answered_or_the_search_plans_and_what_lets_it_go(): void
    {
        $this->chromeOrSkip();
        $storage = $this->tmp . '/storage';
        mkdir($storage);
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = RunServiceFactory::fileBacked($storage, null, $exec, $dispatcher);
        (new \App\Lib\Settings\SettingsStore($storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $flows = [];
        foreach (self::WIDTHS as $wh) {
            $flows[] = ['name' => 'message', 'path' => '/datasets/' . SearchStates::ready($svc, $storage), 'widths' => [$wh], 'steps' => [
                ['js' => self::RECORD],
                ['js' => "(() => { window.__slow = { delay: 2500, status: 500 }; return true; })()"],
                ['focus' => '#cmp-text'],
                ['type' => 'Only coworking spaces with a website'],
                ['key' => 'Enter', 'after' => 300],
                ['probe' => 'in-flight', 'js' => self::STATES],
                ['type' => 'Also with parking'],
                ['key' => 'Enter', 'after' => 200],
                ['js' => "(() => { const b = document.querySelector('button[form=\"pc-go\"]'); if (b) b.click(); return true; })()"],
                // A guarded request sent anyway (a script): cancelled before it leaves.
                ['js' => "(() => { const id = document.getElementById('workbook').getAttribute('data-dataset'); htmx.ajax('POST', '/datasets/' + id + '/plan-card/where', { source: '#plan-card', target: '#plan-card', swap: 'outerHTML', values: { where: 'Porto' } }); return true; })()"],
                ['pause' => 200],
                ['probe' => 'again', 'js' => self::STATES],
                ['wait' => self::QUIET, 'ms' => 10000],
                ['pause' => 300],
                ['probe' => 'failed', 'js' => self::STATES],
                ['copy' => 'copy'],
            ]];
            $flows[] = ['name' => 'planning', 'path' => '/datasets/' . SearchStates::planning($svc, $storage), 'widths' => [$wh], 'steps' => [
                ['js' => self::RECORD],
                ['probe' => 'planning', 'js' => self::STATES],
                ['focus' => '#cmp-text'],
                ['type' => 'Only Lisbon'],
                ['key' => 'Enter', 'after' => 300],
                ['probe' => 'planning-enter', 'js' => self::STATES],
                ['shot' => 'planning'],
                ['click' => '#wb-chips button[data-cmd="setup"]', 'after' => 300],
                ['wait' => "!!document.querySelector('#details-pane form[hx-post$=\"/settings\"] button[type=\"submit\"]')", 'ms' => 8000],
                ['pause' => 200],
                ['probe' => 'planning-setup', 'js' => self::STATES],
                ['js' => self::PLANNED],
                ['pause' => 300],
                ['probe' => 'planned', 'js' => self::STATES],
            ]];
            // Planning again after a run: the table has rows, and the header's controls over them wait the same.
            $rows = [['name' => 'Second Home', 'website' => 'https://secondhome.example'], ['name' => 'Heden', 'website' => '']];
            $flows[] = ['name' => 'replanning', 'path' => '/datasets/' . SearchStates::planning($svc, $storage, ['rows' => $rows]), 'widths' => [$wh], 'steps' => [
                ['probe' => 'replanning', 'js' => self::STATES],
                ['js' => self::PLANNED],
                ['pause' => 300],
                ['probe' => 'replanned', 'js' => self::STATES],
            ]];
            // No row yet: Export and Share wait and Share's dialog does not open (a script's click included); the first row
            // counted lets them go.
            $flows[] = ['name' => 'no-rows', 'path' => '/datasets/' . SearchStates::ready($svc, $storage), 'widths' => [$wh], 'steps' => [
                ['probe' => 'empty', 'js' => self::STATES],
                ['js' => "(() => { htmx.trigger('#wb-share', 'click'); return true; })()"],
                ['pause' => 500],
                ['probe' => 'empty-share', 'js' => self::STATES],
                ['js' => self::FIRST_ROW],
                ['pause' => 300],
                ['probe' => 'first-row', 'js' => self::STATES],
            ]];
            // A run going on with rows: Export and Share stay, a partial export being useful.
            $flows[] = ['name' => 'running', 'path' => '/datasets/' . SearchStates::running($svc, $storage), 'widths' => [$wh], 'steps' => [
                ['probe' => 'running', 'js' => self::STATES],
                ['click' => '#wb-export [data-menu]', 'after' => 200],
                ['probe' => 'running-export', 'js' => self::STATES],
            ]];
        }
        $flows[] = ['name' => 'given-up', 'path' => '/datasets/' . SearchStates::ready($svc, $storage), 'widths' => [self::WIDTHS[0]], 'steps' => [
            ['js' => self::RECORD],
            ['js' => "(() => { window.sjHoldMs = 1500; window.__slow = { delay: 6000, status: 500 }; return true; })()"],
            ['focus' => '#cmp-text'],
            ['type' => 'Only coworking spaces with a website'],
            ['key' => 'Enter', 'after' => 300],
            ['probe' => 'before-deadline', 'js' => self::STATES],
            ['wait' => "!document.querySelector('button[form=\"pc-go\"][data-held]')", 'ms' => 5000],
            ['pause' => 300],
            ['probe' => 'given-up', 'js' => self::STATES],
        ]];
        $flows[] = ['name' => 'answered', 'path' => '/datasets/' . SearchStates::done($svc, $storage), 'widths' => [self::WIDTHS[0]], 'steps' => [
            ['js' => self::RECORD],
            ['js' => "(() => { window.__slow = { delay: 1500, status: 0 }; return true; })()"],
            ['focus' => '#cmp-text'],
            ['type' => 'Only include rows with a website'],
            ['key' => 'Enter', 'after' => 300],
            ['probe' => 'answering', 'js' => self::STATES],
            ['wait' => self::QUIET, 'ms' => 10000],
            ['pause' => 300],
            ['probe' => 'answered', 'js' => self::STATES],
        ]];
        $this->server = $this->serveApp($storage);
        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);

        $waits = static fn(string $why): array => ['disabled' => true, 'aria' => 'true', 'title' => $why, 'held' => true];
        $free = static fn(?string $title = null): array => ['disabled' => false, 'aria' => null, 'title' => $title, 'held' => false];
        $freeOf = static fn(string $c): array => $free($c === 'select' ? 'Select rows' : null);   // free, with its own tooltip back (the corner's Select)
        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            // A message on its way.
            $f = $p["in-flight-$w"];
            $this->assertSame([$waits('Waiting for the answer'), $waits('Waiting for the answer')], [$f['proceed'], $f['pencil']], 'Proceed and the pencils wait' . $at);
            $this->assertFalse($f['send']['held'], 'the send button keeps its own busy state' . $at);
            foreach (['cancel', 'setupChip'] as $k) { $this->assertSame($free($f[$k]['title']), $f[$k], $k . ' never waits' . $at); }
            // Export and Share never wait for a message; this plan has no row yet, which they wait for.
            foreach (['share', 'exportBtn'] as $k) { $this->assertSame($waits('Nothing to export yet'), $f[$k], $k . ' waits for a row, not the message' . $at); }
            $this->assertGreaterThan(2, $f['held'], $at);
            $this->assertSame([1, ''], [$f['assist'], $f['prompt']], 'one message sent, the words out of the prompt' . $at);
            $g = $p["again-$w"];
            $this->assertSame([1, 'Also with parking'], [$g['assist'], $g['prompt']], 'Enter sends nothing more and keeps the words; the held Proceed sends nothing' . $at);
            $this->assertSame(0, $g['planCard'], 'a plan card change sent by a script is cancelled before it leaves' . $at);
            $x = $p["failed-$w"];
            $this->assertSame([$free(), $free('Change'), 2], [$x['proceed'], $x['pencil'], $x['held']], 'the failure lets them go, as they were (Export and Share wait for a row)' . $at);
            $this->assertStringContainsString('The server ran into a problem (500)', $x['toast'], $at);
            $this->assertSame('Also with parking', $x['prompt'], 'the words typed meanwhile stay' . $at);
            $this->assertSame([], $p["copy-$w"], $at);
            // Planning.
            $pl = $p["planning-$w"];
            $this->assertSame($waits('Planning…'), $pl['send'], 'the send button waits while the search plans' . $at);
            $this->assertSame([$free($pl['cancel']['title']), $free($pl['setupChip']['title'])], [$pl['cancel'], $pl['setupChip']], 'Cancel and Advanced setup never wait' . $at);
            $this->assertSame([0, 'Only Lisbon'], [$p["planning-enter-$w"]['assist'], $p["planning-enter-$w"]['prompt']], 'Enter sends nothing, the words stay' . $at);
            $this->assertSame($waits('Planning…'), $p["planning-setup-$w"]['setupSave'], "Setup's Save waits" . $at);
            $done = $p["planned-$w"];
            $this->assertSame([$free('Send'), 2], [$done['send'], $done['held']], 'the planning over, they come back (Export and Share wait for a row)' . $at);
            $this->assertFalse($done['setupSave']['disabled'], $at);

            // The workbook header's controls over the rows while the search plans, with no row yet and with a run's rows.
            foreach (["planning-$w", "replanning-$w"] as $k) {
                $pr = $p[$k];
                foreach (['share', 'exportBtn', 'completeOnly', 'select', 'viewCut'] as $c) {
                    $this->assertSame($waits('Planning…'), $pr[$c], $c . ' waits while the search plans (' . $k . ')' . $at);
                }
                foreach (['stop', 'cancel', 'setupChip', 'ccRuns', 'cols'] as $c) {
                    $this->assertSame($free($pr[$c]['title']), $pr[$c], $c . ' never waits for the planning (' . $k . ')' . $at);
                }
            }
            $again = $p["replanned-$w"];
            foreach (['share', 'exportBtn', 'completeOnly', 'select', 'viewCut'] as $c) { $this->assertSame($freeOf($c), $again[$c], $c . ' back once planned, rows found' . $at); }
            $this->assertSame(0, $again['held'], $at);
            foreach (['completeOnly', 'select', 'viewCut'] as $c) { $this->assertSame($freeOf($c), $done[$c], $c . ' back once planned, with no row' . $at); }
            foreach (['share', 'exportBtn'] as $c) { $this->assertSame($waits('Nothing to export yet'), $done[$c], $c . ' waits for a row' . $at); }

            // No row yet: Export and Share wait, Share's dialog does not open; the rest of the header is free.
            $e = $p["empty-$w"];
            foreach (['share', 'exportBtn'] as $c) { $this->assertSame($waits('Nothing to export yet'), $e[$c], $c . ' with no row' . $at); }
            foreach (['completeOnly', 'select', 'viewCut', 'cols', 'cancel', 'setupChip'] as $c) { $this->assertSame($free($e[$c]['title']), $e[$c], $c . ' with no row' . $at); }
            $es = $p["empty-share-$w"];
            $this->assertSame([false, 0], [$es['shareOpen'], $es['shareBody']], "Share's dialog does not open with no row" . $at);
            $first = $p["first-row-$w"];
            $this->assertSame([$free(), $free(), 0], [$first['share'], $first['exportBtn'], $first['held']], 'the first row lets Export and Share go' . $at);

            // A run going on with rows: Export and Share stay usable.
            $r = $p["running-$w"];
            foreach (['share', 'exportBtn', 'completeOnly', 'select', 'viewCut'] as $c) { $this->assertSame($freeOf($c), $r[$c], $c . ' during a run with rows' . $at); }
            $this->assertSame(0, $r['held'], $at);
            $this->assertTrue($p["running-export-$w"]['exportOpen'], 'the Export menu opens during a run' . $at);
        }
        $o1 = ' at 1366: ' . $o;
        $this->assertTrue($p['before-deadline-1366']['proceed']['held'], $o1);
        $u = $p['given-up-1366'];
        $this->assertSame([$free(), 2, 'Only coworking spaces with a website'], [$u['proceed'], $u['held'], $u['prompt']], 'given up: all back (Export and Share wait for a row), the words in the prompt' . $o1);
        $this->assertStringContainsString('No answer came back in time', $u['toast'], $o1);
        $a = $p['answering-1366'];
        $this->assertSame([$waits('Waiting for the answer'), $waits('Waiting for the answer')], [$a['more'], $a['colRemove']], 'Find more and a column change wait' . $o1);
        foreach (['colHide', 'rowMark', 'exportBtn'] as $k) { $this->assertFalse($a[$k]['held'], $k . ' never waits' . $o1); $this->assertFalse($a[$k]['disabled'], $k . $o1); }
        $d = $p['answered-1366'];
        $this->assertSame([false, false, 0], [$d['more']['disabled'], $d['colRemove']['disabled'], $d['held']], 'the answer lets them go' . $o1);
    }
}
