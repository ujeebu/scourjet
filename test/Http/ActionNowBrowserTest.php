<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Repository\File\FileCancellationStore;
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunServiceFactory, RunServiceProvider};
use App\Test\Support\SearchStates;
use PHPUnit\Framework\Attributes\Group;

/**
 * A search action shows its effect at once (snappy, 2026-12-10, "user action responses should be snappy"): on Proceed the
 * plan card steps aside and both status pills read "Starting" with the spinner, in the same moment as the click, until the
 * answer draws the state again; an answer that refuses it brings the card back as it was. Stop and Pause say "Stopping"
 * and "Pausing" the same way. A real headless Chrome on the page as the server renders it, htmx's requests answered by a
 * stand-in after 800 ms.
 *
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class ActionNowBrowserTest extends ScourjetHttpTestCase
{
    use BrowserPage;

    private const EARLY = 'window.EventSource = function () { this.close = function () {}; };';

    private const DRIVER = <<<'JS'
var out = {}, $ = function (s) { return document.querySelector(s); };
var pills = function () { return [$('#wb-state > .st'), $('#cc-pill')].map(function (p) { return p ? { text: p.textContent.trim(), cls: p.className, spin: !!p.querySelector('.spin') } : null; }); };
var card = function () { var c = $('.cc-plan'); return c ? { hidden: c.hidden, shown: $('[data-plan-card]').getClientRects().length > 0 } : null; };
out.before = { pills: pills(), card: card() };
var go = function (answer, then) {
  window.__answer = function () { return answer; };
  $('button[form="pc-go"]').click();
  setTimeout(function () {
    out.now = out.now || [];
    var b = $('button[form="pc-go"]');
    out.now.push({ pills: pills(), card: card(), sent: window.__sent.length, busy: b ? b.getAttribute('aria-disabled') : null });
    // A second click while it is on its way sends nothing more.
    if (b) b.click();
    setTimeout(function () { out.secondClick = window.__sent.length; then(); }, 1200);
  }, 30);
};
// 1. Refused (the server ran into a problem): the card and the pills come back as they were.
go({ status: 500, body: '', delay: 800 }, function () {
  out.refused = { pills: pills(), card: card() };
  // 2. Started: the answer's state is drawn, the card stays aside (the feed drops it when it comes again).
  window.__sent = [];
  go({ status: 200, body: window.__running, delay: 800 }, function () {
    out.started = { pills: pills(), card: card() };
    document.body.setAttribute('data-result', JSON.stringify(out));
  });
});
JS;

    public function test_proceed_hides_the_card_and_says_starting_at_once_and_a_refusal_brings_it_back(): void
    {
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($svc);
        $id = SearchStates::ready($svc, $this->tmpDir);
        $html = $this->get('/datasets/' . $id)->assertOk()->getBody();
        // The server's answer to Proceed: the state regions of the search now running.
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try {
            $running = $this->dispatch('POST', '/datasets/' . $id . '/search/approve', [], ['HX-Request' => 'true'])->assertOk()->getBody();
        } finally {
            unset($_SERVER['HTTP_HX_REQUEST']);
        }
        $this->assertStringContainsString('data-status="running"', $running);
        $early = self::fakeXhr() . "\n" . self::EARLY . "\nwindow.__running = " . json_encode($running) . ';';
        $out = $this->runInBrowser($html, $early, self::DRIVER, 20000, [], '1366,900');

        $this->assertSame(['Plan ready', 'Needs you'], array_column($out['before']['pills'], 'text'));
        $this->assertFalse($out['before']['card']['hidden']);
        foreach ($out['now'] as $k => $now) {
            $this->assertSame(1, $now['sent'], 'the request left');
            $this->assertSame([['text' => 'Starting', 'cls' => 'st run', 'spin' => true], ['text' => 'Starting', 'cls' => 'st run', 'spin' => true]], $now['pills'],
                'both pills say it at once, with the spinner (' . $k . ')');
            $this->assertSame(['hidden' => true, 'shown' => false], $now['card'], 'the card steps aside at once');
        }
        $this->assertSame(1, $out['secondClick'], 'a second click sends nothing');
        $this->assertSame($out['before']['pills'], $out['refused']['pills'], 'refused: the pills as they were');
        $this->assertSame(['hidden' => false, 'shown' => true], $out['refused']['card'], 'refused: the card is back');
        $this->assertSame('Running', $out['started']['pills'][0]['text'], 'started: the answer\'s state');
        $this->assertFalse($out['started']['pills'][0]['spin']);
        $this->assertTrue($out['started']['card']['hidden'], 'started: the card stays aside');
    }

    private const PAUSE = <<<'JS'
var out = {}, $ = function (s) { return document.querySelector(s); };
var pill = function () { var p = $('#wb-state > .st'); return { text: p.textContent.trim(), cls: p.className, spin: !!p.querySelector('.spin') }; };
out.before = pill();
window.__answer = function () { return { status: 200, body: window.__paused, delay: 800 }; };
$('#wb-chips button[data-cmd="pause"]').click();
setTimeout(function () {
  out.now = pill();
  setTimeout(function () { out.after = pill(); document.body.setAttribute('data-result', JSON.stringify(out)); }, 1200);
}, 30);
JS;

    public function test_pause_says_pausing_at_once_until_the_answer_draws_the_state(): void
    {
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($svc);
        $id = SearchStates::running($svc, $this->tmpDir);
        $html = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try {
            $paused = $this->dispatch('POST', '/datasets/' . $id . '/search/pause', [], ['HX-Request' => 'true'])->assertOk()->getBody();
        } finally {
            unset($_SERVER['HTTP_HX_REQUEST']);
        }
        $early = self::fakeXhr() . "\n" . self::EARLY . "\nwindow.__paused = " . json_encode($paused) . ';';
        $out = $this->runInBrowser($html, $early, self::PAUSE, 20000, [], '1366,900');
        $this->assertSame(['text' => 'Pausing', 'cls' => 'st run', 'spin' => true], $out['now'], 'at once, in its own word');
        $this->assertNotSame('Pausing', $out['after']['text'], 'the answer\'s state drawn in its place');
        $this->assertFalse($out['after']['spin']);
    }

    /** A search seeded by SearchStates::$state, its page, and the server's answer to $action on it (a copy made beforehand). */
    private function pageAndAnswer(string $state, string $action): array
    {
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($svc);
        $id = SearchStates::$state($svc, $this->tmpDir);
        $this->get('/datasets/' . $id)->assertOk();   // the seed's runs folded first
        $html = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try {
            // The state regions as they stand (Later changes nothing): what the stream draws again while a request is on its way.
            $same = $this->dispatch('POST', '/datasets/' . $id . '/search/later', [], ['HX-Request' => 'true'])->assertOk()->getBody();
            $answer = $this->dispatch('POST', '/datasets/' . $id . '/search/' . $action, [], ['HX-Request' => 'true'])->assertOk()->getBody();
        } finally {
            unset($_SERVER['HTTP_HX_REQUEST']);
        }
        return [$html, $answer, $same];
    }

    private const CHIP = <<<'JS'
var out = {}, $ = function (s) { return document.querySelector(s); };
var pill = function () { var p = $('#cc-pill'); return { text: p.textContent.trim(), cls: p.className, spin: !!p.querySelector('.spin') }; };
out.before = pill();
window.__answer = function () { return { status: window.__status, body: window.__body, delay: 800 }; };
$('#wb-chips button[data-cmd="' + window.__cmd + '"]').click();
setTimeout(function () {
  var ok = document.getElementById('sj-confirm-ok');
  if (ok && !document.getElementById('sj-confirm').hidden) ok.click();
  setTimeout(function () {
    out.now = pill();
    // The stream draws the same state again while the request is on its way.
    if (window.__same && window.sjWorkbook) window.sjWorkbook.applyState(window.__same);
    setTimeout(function () { out.after = pill(); document.body.setAttribute('data-result', JSON.stringify(out)); }, 1500);
  }, 30);
}, 30);
JS;

    /** @return array<string, mixed> */
    private function chip(string $html, string $cmd, int $status, string $body, string $same = ''): array
    {
        $early = self::fakeXhr() . "\n" . self::EARLY . "\nwindow.__cmd = " . json_encode($cmd) . '; window.__status = ' . $status . '; window.__body = ' . json_encode($body)
            . '; window.__same = ' . json_encode($same) . ';';
        return $this->runInBrowser($html, $early, self::CHIP, 20000, [], '1366,900');
    }

    public function test_find_more_says_starting_at_once(): void
    {
        [$html, $answer] = $this->pageAndAnswer('done', 'find-more');
        $out = $this->chip($html, 'more', 200, $answer);
        $this->assertSame(['text' => 'Starting', 'cls' => 'st run', 'spin' => true], $out['now']);
        $this->assertSame('Needs you', $out['after']['text'], 'the answer: its plan card waits');
    }

    public function test_resume_says_resuming_at_once(): void
    {
        [$html, $answer] = $this->pageAndAnswer('paused', 'resume');
        $out = $this->chip($html, 'resume', 200, $answer);
        $this->assertSame(['text' => 'Resuming', 'cls' => 'st run', 'spin' => true], $out['now']);
        $this->assertFalse($out['after']['spin']);
        $this->assertNotSame('Resuming', $out['after']['text']);
    }

    /** A Stop the server refuses, the state drawn again meanwhile: the pills say again what they said, never "Stopping". */
    public function test_a_refused_stop_puts_the_pills_back_even_when_the_state_was_drawn_again(): void
    {
        [$html, , $same] = $this->pageAndAnswer('running', 'pause');
        $out = $this->chip($html, 'stop', 500, '', $same);
        $this->assertSame(['text' => 'Stopping', 'cls' => 'st run', 'spin' => true], $out['now']);
        $this->assertSame($out['before'], $out['after']);
    }
}
