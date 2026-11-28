<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FileRowRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider};
use PHPUnit\Framework\Attributes\Group;

/**
 * The shared busy states (sj.js sjBusy), the message component (sjMsg, the toast) and the live
 * stream's connection line, in a real headless browser on a running search's workbook as the
 * server renders it. htmx's requests go to a stand-in XMLHttpRequest that answers after a
 * delay, and EventSource is a stand-in too, so nothing leaves the page.
 *
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class BusyStateBrowserTest extends ScourjetHttpTestCase
{
    use BrowserPage;

    private const EARLY = <<<'JS'
// The stream: the first connection drops at once, the second one opens.
window.__es = []; window.__connSeen = [];
document.addEventListener('DOMContentLoaded', function () {
  var c = document.getElementById('wb-conn');
  new MutationObserver(function () { window.__connSeen.push({ hidden: c.hidden, text: c.textContent, cls: c.className }); })
    .observe(c, { attributes: true, childList: true, characterData: true, subtree: true });
});
window.EventSource = function (url) {
  var self = this; window.__es.push(url); this.close = function () {};
  var n = window.__es.length;
  setTimeout(function () { if (n === 1) { if (self.onerror) self.onerror(); } else if (self.onopen) self.onopen(); }, 50);
};
JS;

    private const DRIVER = <<<'JS'
var out = {}, $ = function (s) { return document.querySelector(s); };
// The connection line as it changed (watched from the start: the first stream drops before this driver runs).
out.connSeen = window.__connSeen;
// The command center's Pause (spec 6.4: the search's buttons are in its foot), the header's own form.
var pause = function () { return $('#wb-chips button[data-cmd="pause"]'); };
var steps = [
  // 1. An HTMX action: busy at once (same tick as the click), its region aria-busy, no second request.
  function () {
    window.__answer = function () { return { status: 204, delay: 600 }; };
    var b = pause(), t0 = performance.now();
    b.focus(); b.click();
    out.busy = { cls: b.className, label: b.textContent.trim(), ariaDisabled: b.getAttribute('aria-disabled'), spin: !!b.querySelector('.spin'),
      region: $('#wb-state').getAttribute('aria-busy'), ms: performance.now() - t0, focused: document.activeElement === b };
    b.click();
    out.sentAfterDoubleClick = window.__sent.length;
  },
  function () {},
  function () {
    var b = pause();
    out.restored = { cls: b.className, label: b.textContent.trim(), ariaDisabled: b.getAttribute('aria-disabled'), region: $('#wb-state').getAttribute('aria-busy') };
  },
  // 2. The server refuses: one error message, persistent, dismissible, role alert.
  function () {
    window.__answer = function () { return { status: 500, delay: 100 }; };
    pause().click();
  },
  function () {
    var t = $('#sj-toast');
    out.refused = { hidden: t.hidden, cls: t.className, role: t.getAttribute('role'), text: t.textContent, x: !!t.querySelector('.msg-x') };
    t.querySelector('.msg-x').click();
    out.errorDismissed = t.hidden;
  },
  // 3. Focus comes back to the same control when the swap replaced it.
  function () {
    window.__answer = function () { return { status: 200, delay: 100, body: window.__stateHtml }; };
    var b = pause(); b.focus(); b.click();
  },
  function () {
    var a = document.activeElement;
    out.refocus = { tag: a && a.tagName, text: a && a.textContent.trim(), isNew: a !== null && a.isConnected };
  },
  // 4. The command center's prompt: its send button busy, then the reply in the feed (not the hint's look), and the prompt clears.
  function () {
    window.__answer = function () { return { status: 200, delay: 300, body: '<div class="cc-x" data-cc-kind="note" data-cmp-ok><div class="cc-said"><div class="cc-bubble" role="status"><p>Saved as a note. It affects which rows are kept, not where the search looks.</p></div></div></div>' }; };
    $('#cmp-text').value = 'Only include rows with a website';
    $('#cmp-form').requestSubmit();
    var a = $('#cmp-form button[type="submit"]');
    out.steerBusy = a.getAttribute('aria-disabled') + ':' + a.classList.contains('is-busy');
    out.emptiedAtOnce = $('#cmp-text').value === '';   // the words leave the prompt as they are sent, before any reply
  },
  function () {},
  function () {
    var xs = document.querySelectorAll('#cc-feed .cc-x'), m = xs.length ? xs[xs.length - 1].querySelector('.cc-bubble') : null;
    out.steer = { cls: m && m.className, role: m && m.getAttribute('role'), text: m && m.textContent, cleared: $('#cmp-text').value === '',
      hintStays: $('#cmp-hint').className + ':' + $('#cmp-hint').textContent };
  },
  // 4b. A refused send: the prompt empties at once, and the words come back with the refusal.
  function () {
    window.__answer = function () { return { status: 200, delay: 200, body: '<div class="cc-x" data-cc-kind="refused"><div class="cc-said"><div class="cc-bubble" role="status"><p>Not this one.</p></div></div></div>' }; };
    $('#cmp-text').value = 'A request the policy refuses';
    $('#cmp-form').requestSubmit();
    out.refusedEmptied = $('#cmp-text').value === '';
  },
  function () {},
  function () { out.refusedBack = $('#cmp-text').value; },
  // 5. sjMsg: four levels, each its own colour and role, none the help text's grey.
  function () {
    var hint = document.createElement('p'); hint.className = 'hint'; hint.textContent = 'help'; document.body.appendChild(hint);
    out.levels = {};
    ['error', 'warning', 'info', 'success'].forEach(function (lv) {
      var p = document.createElement('p'); document.body.appendChild(p);
      window.sjMsg(p, lv, 'A ' + lv);
      var cs = getComputedStyle(p), icon = getComputedStyle(p, '::before');
      out.levels[lv] = { cls: p.className, role: p.getAttribute('role'), color: cs.color, bg: cs.backgroundColor, icon: icon.content !== 'none' && icon.width !== 'auto' };
    });
    out.hintColor = getComputedStyle(hint).color;
  },
  // 6. An export link: the click is not prevented (the browser downloads it natively), the link
  // gets a dl token, it is busy (Preparing…) until the server's sj_dl=<token> cookie shows, then
  // a success message. (A file:// page has no cookies: document.cookie is a stand-in here.)
  function () {
    window.__cookie = '';
    Object.defineProperty(document, 'cookie', { configurable: true, get: function () { return window.__cookie; }, set: function (v) { if (/Max-Age=0/.test(v)) window.__cookie = ''; } });
    var a = document.createElement('a'); a.id = 'dl'; a.href = 'export.csv?format=csv'; a.setAttribute('data-export-link', ''); a.setAttribute('data-export-name', 'rows.csv');
    a.className = 'btn'; a.textContent = 'CSV';
    document.body.appendChild(a);
    var prevented = null;
    document.addEventListener('click', function (e) { if (e.target === a) prevented = e.defaultPrevented; });
    // This test page must stay put: hold the navigation back last, after the app's handlers ran.
    window.addEventListener('click', function (e) { if (e.target === a) e.preventDefault(); });
    a.click();
    out.dlBusy = a.textContent.trim() + '|' + a.className;
    out.dlPrevented = prevented;
    out.dlToken = (/[?&]dl=([A-Za-z0-9]+)/.exec(a.getAttribute('href')) || [])[1] || '';
    out.dlHref = a.getAttribute('href');
  },
  function () { out.dlStillBusy = $('#dl').className; window.__cookie = 'other=1; sj_dl=' + out.dlToken; },
  function () {},
  function () { var a = $('#dl'); out.dlDone = { label: a.textContent.trim(), cls: a.className, toast: $('#sj-toast').textContent, toastCls: $('#sj-toast').className, cookie: window.__cookie }; },
  // 7. A plain form that leaves the page: busy, and a second submit is held back.
  function () {
    var f = document.createElement('form'); f.method = 'post'; f.action = 'about:blank'; f.target = 'sink'; f.id = 'pf';
    f.innerHTML = '<button type="submit" data-busy="Saving…">Save</button>';
    var sink = document.createElement('iframe'); sink.name = 'sink';
    document.body.appendChild(sink); document.body.appendChild(f);
    out.plainPrevented = [];
    window.addEventListener('submit', function (e) { if (e.target.id === 'pf') out.plainPrevented.push(e.defaultPrevented); });
    f.requestSubmit(); out.plainBusy = f.querySelector('button').textContent.trim(); f.requestSubmit();
  },
  // 8. A form whose answer replaces the region it sits in (a Setup group): the region is not left busy.
  function () {
    var reg = document.createElement('div'); reg.id = 'reg';
    reg.innerHTML = '<form hx-post="/x" hx-target="#reg" hx-swap="innerHTML"><button type="submit" data-busy="Saving…">Save</button></form>';
    document.body.appendChild(reg); htmx.process(reg);
    window.__answer = function () { return { status: 200, delay: 200, body: '<p class="msg ok" role="status">Saved.</p>' }; };
    reg.querySelector('button').click();
    out.regionDuring = reg.getAttribute('aria-busy');
  },
  function () { var reg = $('#reg'); out.regionAfter = { busy: reg.getAttribute('aria-busy'), html: reg.innerHTML }; },
  // 8b. A submit button outside its form, joined by form="…" (the plan-ready card's Proceed): busy too.
  function () {
    var box = document.createElement('div'); box.id = 'outside';
    box.innerHTML = '<form id="og" hx-post="/go" hx-target="#outside" hx-swap="outerHTML"><input type="hidden" name="v" value="1"></form>'
      + '<button class="btn primary" type="submit" form="og" data-busy="Starting…">Proceed</button>';
    document.body.appendChild(box); htmx.process(box);
    window.__answer = function () { return { status: 200, delay: 400, body: '<div id="outside">Started</div>' }; };
    var b = box.querySelector('button'), before = window.__sent.length;
    b.click();
    out.outside = { cls: b.className, label: b.textContent.trim(), spin: !!b.querySelector('.spin'), ariaDisabled: b.getAttribute('aria-disabled') };
    b.click();
    out.outsideSent = window.__sent.length - before;
  },
  function () {}, function () {},
  function () { out.outsideAfter = $('#outside').textContent; },
  // 9. The stream: the first connection dropped, so the toolbar says it is reconnecting; then it clears.
  function () {}, function () {}, function () {}, function () {}, function () {},
  function () { out.connBack = { hidden: $('#wb-conn').hidden, streams: window.__es.length }; },
  function () { document.body.setAttribute('data-result', JSON.stringify(out)); }
];
var i = 0; (function next() { if (i < steps.length) { try { steps[i++](); } catch (e) { out.error = String(e && e.stack || e); document.body.setAttribute('data-result', JSON.stringify(out)); return; } setTimeout(next, 450); } })();
JS;

    public function test_controls_show_they_are_working_messages_have_levels_and_the_stream_says_when_it_reconnects(): void
    {
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($svc);
        $id = $svc->createCustomDataset(WorkspaceContext::default(), 'Shops in town', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'phone'],
        ])->id;
        $svc->updateDataset($id, ['search' => SearchState::fresh([])->with(['status' => 'running'])->toArray()]);
        $rid = RunService::newRowId();
        (new FileRowRepository($this->tmpDir . '/rows'))->save(new DatasetRow($rid, $id, 1, ['name' => 'Shop A', 'phone' => '+212522000001'],
            ['host' => 'shops.example', 'url' => 'https://shops.example/list'], [], 80, 'pending', null, $rid));
        $html = $this->get('/datasets/' . $id)->assertOk()->getBody();

        // What the server sends back after a Pause click: the state regions (#wb-state, then
        // the command center's buttons and the others out of band), as the page itself holds them.
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $state = $dom->saveHTML($dom->getElementById('wb-state'));
        $ctl = (string) preg_replace('/^<div id="wb-chips"/', '<div id="wb-chips" hx-swap-oob="true"', $dom->saveHTML($dom->getElementById('wb-chips')));
        $early = self::fakeXhr() . "\n" . self::EARLY . "\nwindow.__stateHtml = " . json_encode($state . $ctl) . ';';

        $out = $this->runInBrowser($html, $early, self::DRIVER, 15000, [], '1280,900');

        // 1. Busy in the same tick as the click: spinner, label, aria-disabled; the region it swaps is aria-busy.
        $this->assertStringContainsString('is-busy', $out['busy']['cls']);
        $this->assertSame('Pausing…', $out['busy']['label']);
        $this->assertSame('true', $out['busy']['ariaDisabled']);
        $this->assertTrue($out['busy']['spin']);
        $this->assertSame('true', $out['busy']['region']);
        $this->assertLessThan(100, $out['busy']['ms']);
        $this->assertTrue($out['busy']['focused'], 'the busy control keeps the keyboard focus');
        $this->assertSame(1, $out['sentAfterDoubleClick'], 'a second click while busy sends nothing');
        $this->assertSame(['cls' => 'cc-cmd', 'label' => 'Pause', 'ariaDisabled' => null, 'region' => null], $out['restored']);

        // 2. A refused request: an error message that stays until dismissed.
        $this->assertFalse($out['refused']['hidden']);
        $this->assertStringContainsString('msg', $out['refused']['cls']);
        $this->assertStringContainsString('err', $out['refused']['cls']);
        $this->assertSame('alert', $out['refused']['role']);
        $this->assertStringContainsString('The server ran into a problem (500)', $out['refused']['text']);
        $this->assertTrue($out['refused']['x']);
        $this->assertTrue($out['errorDismissed']);

        // 3. The swap replaced the focused button: focus is on its replacement.
        $this->assertSame(['tag' => 'BUTTON', 'text' => 'Pause', 'isNew' => true], $out['refocus']);

        // 4. The command center's prompt: its send button busy (it cannot be sent twice), then the reply in the feed (not the
        // hint's look) and an empty prompt; the hint stays.
        $this->assertSame('true:true', $out['steerBusy']);
        $this->assertSame(['cc-bubble', 'status', 'Saved as a note. It affects which rows are kept, not where the search looks.'], [$out['steer']['cls'], $out['steer']['role'], $out['steer']['text']]);
        $this->assertTrue($out['steer']['cleared']);
        $this->assertTrue($out['emptiedAtOnce'], 'the prompt empties as it is sent (operator, 2026-11-23)');
        $this->assertTrue($out['refusedEmptied']);
        $this->assertSame('A request the policy refuses', $out['refusedBack'], 'a refusal gives the words back');
        $this->assertSame('cc-hint:Buttons are free. A change uses AI.', $out['steer']['hintStays']);

        // 5. Four levels: class, role, an icon, and a colour of their own, none of them the help text's.
        $want = ['error' => ['msg err', 'alert'], 'warning' => ['msg warn', 'alert'], 'info' => ['msg info', 'status'], 'success' => ['msg ok', 'status']];
        foreach ($want as $lv => [$cls, $role]) {
            $this->assertSame($cls, $out['levels'][$lv]['cls'], $lv);
            $this->assertSame($role, $out['levels'][$lv]['role'], $lv);
            $this->assertTrue($out['levels'][$lv]['icon'], $lv . ' has its icon');
            $this->assertNotSame($out['hintColor'], $out['levels'][$lv]['color'], $lv . ' is not the help text');
        }
        $this->assertCount(4, array_unique(array_column($out['levels'], 'color')), 'each level its own colour');
        $this->assertCount(4, array_unique(array_column($out['levels'], 'bg')), 'each level its own fill');

        // 6. An export link downloads natively (the click goes through), busy until the server's cookie shows it started.
        $this->assertFalse($out['dlPrevented'], 'the browser follows the link itself: no fetch, no blob');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{16}$/', $out['dlToken']);
        $this->assertStringContainsString('format=csv', $out['dlHref']);
        $this->assertStringStartsWith('Preparing…|', $out['dlBusy']);
        $this->assertStringContainsString('is-busy', $out['dlBusy']);
        $this->assertStringContainsString('is-busy', $out['dlStillBusy'], 'still busy until the cookie comes');
        $this->assertSame('', $out['dlDone']['cookie'], 'the token cookie is cleared once seen');
        $this->assertSame('CSV', $out['dlDone']['label']);
        $this->assertSame('btn', $out['dlDone']['cls']);
        $this->assertSame('Downloaded rows.csv.', $out['dlDone']['toast']);
        $this->assertStringContainsString('ok', $out['dlDone']['toastCls']);

        // 7. A plain form: Saving…, and the second submit is held back.
        $this->assertSame('Saving…', $out['plainBusy']);
        $this->assertSame([false, true], $out['plainPrevented']);

        // 8. The region a form sits in is busy while it is replaced, and not after.
        $this->assertSame('true', $out['regionDuring']);
        $this->assertSame(['busy' => null, 'html' => '<p class="msg ok" role="status">Saved.</p>'], $out['regionAfter']);
        // A submit button joined to its form by form="…" (Proceed on the plan-ready card) shows it is working too.
        $this->assertStringContainsString('is-busy', $out['outside']['cls']);
        $this->assertSame('Starting…', $out['outside']['label']);
        $this->assertTrue($out['outside']['spin'], 'the button outside its form shows the spinner');
        $this->assertSame('true', $out['outside']['ariaDisabled']);
        $this->assertSame(1, $out['outsideSent'], 'a second click while it starts sends nothing');
        $this->assertSame('Started', $out['outsideAfter']);

        // 9. The stream said it was reconnecting, then cleared once it was back.
        $lost = array_values(array_filter($out['connSeen'], static fn(array $c): bool => !$c['hidden'] && str_contains($c['cls'], 'lost')));
        $this->assertNotEmpty($lost, 'the toolbar said the stream was lost');
        $this->assertMatchesRegularExpression('/^Connection lost\. Reconnecting in \d+s$/', $lost[0]['text']);
        $this->assertTrue($out['connBack']['hidden']);
        $this->assertSame(2, $out['connBack']['streams']);
    }
}
