<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Repository\File\FileCancellationStore;
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunServiceFactory, RunServiceProvider};
use App\Test\Support\SearchStates;
use PHPUnit\Framework\Attributes\Group;

/**
 * The open Log's live line (StepStarted) of a run that is over stops: a line of the next run comes, or the run on screen
 * changes, and the step the last run said it started keeps its words, its time no longer going; a line of its own run
 * replaces it. A real headless Chrome on the page as the server renders it, the Log's lines set in place.
 *
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class LiveStepBrowserTest extends ScourjetHttpTestCase
{
    use BrowserPage;

    private const DRIVER = <<<'JS'
var out = {}, $ = function (s) { return document.querySelector(s); };
var pane = $('#details-pane');
pane.innerHTML = '<div id="act-log"><section class="logtab" data-run=""><ul data-log>'
  + '<li class="step-now" data-key="runA" data-seq="5" data-since="' + new Date(Date.now() - 20000).toISOString() + '"><span class="lmsg">Reading page 3 of x.example</span></li>'
  + '<li class="step-now" data-key="runB" data-seq="1" data-since="' + new Date(Date.now() - 5000).toISOString() + '"><span class="lmsg">Reading page 1 of y.example</span></li>'
  + '</ul></section></div>';
if (window.sjSince) window.sjSince();
var line = function (k) { var l = $('#act-log li[data-key="' + k + '"]'); return l ? { live: l.classList.contains('step-now'), since: l.hasAttribute('data-since'), text: l.textContent } : null; };
out.before = { a: line('runA'), b: line('runB') };
// A line of run B (the run going on): run A's step is over, run B's own step has its result.
document.dispatchEvent(new CustomEvent('sj:activity', { detail: { log: { key: 'runB', run: 2, seq: 2, ts: new Date().toISOString(), kind: 'discover.progress', msg: 'Page 1 of y.example: 3 new', credits: 0 } } }));
setTimeout(function () {
  out.after = { a: line('runA'), bLive: !!$('#act-log li.step-now[data-key="runB"]'), bLines: document.querySelectorAll('#act-log li[data-key="runB"]:not(.lsep)').length };
  setTimeout(function () { out.later = line('runA'); document.body.setAttribute('data-result', JSON.stringify(out)); }, 1200);
}, 50);
JS;

    public function test_another_run_s_line_stops_the_last_run_s_live_step(): void
    {
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($svc);
        $html = $this->get('/datasets/' . SearchStates::running($svc, $this->tmpDir))->assertOk()->getBody();
        $out = $this->runInBrowser($html, 'window.EventSource = function () { this.close = function () {}; };', self::DRIVER, 15000, [], '1366,900');

        $this->assertTrue($out['before']['a']['live']);
        $this->assertMatchesRegularExpression('/ · \d+ s$/', $out['before']['a']['text'], 'its time going');
        $this->assertSame(false, $out['after']['a']['live'], 'run A is over: its step stops');
        $this->assertFalse($out['after']['a']['since']);
        $this->assertStringContainsString('Reading page 3 of x.example', $out['after']['a']['text'], 'its words kept');
        $this->assertSame($out['after']['a']['text'], $out['later']['text'], 'its time no longer goes');
        $this->assertFalse($out['after']['bLive'], 'run B\'s own step has its result: replaced');
        $this->assertSame(1, $out['after']['bLines']);
    }
}
