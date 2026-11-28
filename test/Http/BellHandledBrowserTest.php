<?php

namespace App\Test\Http;

use App\Lib\Harvester\Service\{RunServiceFactory, RunServiceProvider};
use App\Lib\Notify\NotificationStore;
use PHPUnit\Framework\Attributes\Group;

/**
 * The bell is live: a decision taken in another tab or device shows here at the next poll (the
 * badge goes, the item turns read with its quiet "Plan approved" pill, no toast), and a decision
 * taken on this page (an HTMX search action) asks the bell at once instead of at the next poll.
 * A real headless Chrome on the page as the server renders it, sj.js's fetch answered by a stand-in.
 *
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class BellHandledBrowserTest extends ScourjetHttpTestCase
{
    use BrowserPage;

    private const EARLY = <<<'JS'
window.__polls = [];
window.__feed = null;
window.fetch = function (url) {
  url = String(url);
  if (url.indexOf('/notifications') === 0 && url.indexOf('/notifications/read') !== 0) {
    window.__polls.push(url);
    return Promise.resolve({ ok: true, json: function () { return Promise.resolve(window.__feed); } });
  }
  return Promise.resolve({ ok: false, json: function () { return Promise.resolve(null); } });
};
JS;

    private const DRIVER = <<<'JS'
var out = {}, $ = function (s) { return document.querySelector(s); };
var item = function () { var a = $('#bellList a.nitem'); return a && { cls: a.className, pill: a.querySelector('.st').textContent, pillCls: a.querySelector('.st').className, body: a.querySelector('b + span').textContent }; };
out.before = { badge: ($('[data-menu-badge]') || {}).textContent || null, item: item() };
var first = out.before.item;
// Another tab took the decision: the next poll brings it back handled.
window.__feed = { unread: 0, items: [{ id: $('#bellList a.nitem').getAttribute('data-id'), ts: '', read: true, resolved: true, title: 'Your plan is ready',
  body: 'Dentists in Casablanca: you approved the plan.', url: '/datasets/x', kind: 'decision', pill: 'Plan approved', pillClass: 'handled' }] };
window.sjNotifyPoll();
setTimeout(function () {
  out.after = { badge: ($('[data-menu-badge]') || {}).textContent || null, item: item(), label: $('#bellBtn').getAttribute('aria-label'),
    toasts: document.querySelectorAll('#sj-ntoasts .ntoast').length };
  // A decision taken on this page: htmx's request done, the bell asks at once.
  var n = window.__polls.length;
  document.body.dispatchEvent(new CustomEvent('htmx:afterRequest', { bubbles: true, detail: { successful: true, pathInfo: { requestPath: '/datasets/abc123/search/approve' } } }));
  setTimeout(function () {
    out.pollAfterAction = window.__polls.length - n;
    var m = window.__polls.length;
    document.body.dispatchEvent(new CustomEvent('htmx:afterRequest', { bubbles: true, detail: { successful: true, pathInfo: { requestPath: '/datasets/abc123/rows/mark' } } }));
    setTimeout(function () {
      out.pollAfterOther = window.__polls.length - m;
      document.body.setAttribute('data-result', JSON.stringify(out));
    }, 200);
  }, 200);
}, 300);
JS;

    public function test_a_decision_taken_elsewhere_shows_handled_at_the_next_poll_and_one_taken_here_at_once(): void
    {
        $svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($svc);
        // A search waiting on its plan-ready card, and the bell's notification of it.
        $ds = $svc->createCustomDataset(\App\Lib\Harvester\Domain\WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string']]);
        $s = \App\Lib\Harvester\Domain\SearchState::fresh([])->with(['status' => 'waiting', 'pending' => ['step' => 'Pass 1', 'review' => true]]);
        $svc->updateDataset($ds->id, ['search' => $s->toArray()]);
        (new NotificationStore($this->tmpDir))->add('default', ['event' => 'plan_ready', 'kind' => 'decision', 'title' => 'Your plan is ready',
            'body' => 'Dentists in Casablanca: Nothing has run yet. Open it to check the plan and Proceed.', 'name' => 'Dentists in Casablanca',
            'datasetId' => $ds->id, 'searchId' => $s->id, 'decision' => 'plan']);
        $html = $this->get('/searches')->assertOk()->getBody();
        $out = $this->runInBrowser($html, self::EARLY, self::DRIVER);

        $this->assertSame('1', $out['before']['badge']);
        $this->assertSame(['nitem unread', 'Needs you', 'st need'], [$out['before']['item']['cls'], $out['before']['item']['pill'], $out['before']['item']['pillCls']]);

        $this->assertNull($out['after']['badge'], 'the count drops');
        $this->assertSame('Notifications', $out['after']['label']);
        $this->assertSame(['nitem handled', 'Plan approved', 'st handled', 'Dentists in Casablanca: you approved the plan.'],
            [$out['after']['item']['cls'], $out['after']['item']['pill'], $out['after']['item']['pillCls'], $out['after']['item']['body']]);
        $this->assertSame(0, $out['after']['toasts'], 'a handled one is never toasted');
        $this->assertSame(1, $out['pollAfterAction'], 'a search action asks the bell at once');
        $this->assertSame(0, $out['pollAfterOther']);
    }
}
