<?php

namespace App\Test\Http;

use App\Lib\Harvester\Service\{RunServiceFactory, RunServiceProvider};
use PHPUnit\Framework\Attributes\Group;

/**
 * The top bar's "2 running", in a real headless Chrome: the bell's poll (GET /notifications, which
 * sj.js already makes every 15 s) carries the count, and the indicator follows it, shown with its
 * number and accessible name, hidden at 0, with no request of its own. The page runs 800 px wide
 * (under the 820 px phone layout): the dot and the count show, the word is for screen readers.
 */
#[Group('browser')]
class RunningCountBrowserTest extends ScourjetHttpTestCase
{
    use BrowserPage;

    /** The bell's feed, answered here: window.__running is the count it carries; each request is counted. */
    private const EARLY = <<<'JS'
window.__running = 2; window.__feeds = 0; window.__other = [];
var realFetch = window.fetch;
window.fetch = function (u, o) {
  if (String(u).indexOf('/notifications') === 0) {
    window.__feeds++;
    return Promise.resolve(new Response(JSON.stringify({ unread: 0, items: [], running: window.__running }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
  }
  window.__other.push(String(u));
  return realFetch ? realFetch(u, o) : Promise.reject(new Error('offline'));
};
JS;

    private const DRIVER = <<<'JS'
var out = {}, el = document.querySelector('[data-running]');
function look() {
  var r = el.getBoundingClientRect(), lbl = el.querySelector('.lbl').getBoundingClientRect();
  return { hidden: el.hidden, shown: r.width > 0, n: el.querySelector('.rn').textContent, label: el.getAttribute('aria-label'), href: el.getAttribute('href'), wordShown: lbl.width > 2 };
}
try {
  out.atLoad = look();
  window.sjNotifyPoll();
  setTimeout(function () {
    try {
      out.two = look();
      window.__running = 0; window.sjNotifyPoll();
      setTimeout(function () {
        out.zero = look();
        out.feeds = window.__feeds; out.other = window.__other;
        document.body.setAttribute('data-result', JSON.stringify(out));
      }, 300);
    } catch (e) { out.error = String(e && e.stack || e); document.body.setAttribute('data-result', JSON.stringify(out)); }
  }, 300);
} catch (e) { out.error = String(e && e.stack || e); document.body.setAttribute('data-result', JSON.stringify(out)); }
JS;

    public function test_the_running_count_follows_the_bells_poll(): void
    {
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
        $html = $this->get('/searches')->assertOk()->getBody();
        $out = $this->runInBrowser($html, self::EARLY, self::DRIVER);

        $this->assertSame(['hidden' => true, 'shown' => false, 'n' => '0', 'label' => '0 running, show the searches', 'href' => '/searches?status=running', 'wordShown' => false], $out['atLoad'], 'none running: hidden');
        $this->assertSame(['hidden' => false, 'shown' => true, 'n' => '2', 'label' => '2 running, show the searches', 'href' => '/searches?status=running', 'wordShown' => false], $out['two'],
            'the poll says 2: the dot and the count (the word for screen readers on a phone)');
        $this->assertTrue($out['zero']['hidden'], 'back to none: hidden again');
        $this->assertSame('0', $out['zero']['n']);
        $this->assertSame(2, $out['feeds'], 'only the bell\'s own requests');
        $this->assertSame([], $out['other'], 'no request of its own');
    }
}
