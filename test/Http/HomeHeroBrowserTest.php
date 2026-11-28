<?php

namespace App\Test\Http;

use App\Lib\Harvester\Service\{RunServiceFactory, RunServiceProvider};
use PHPUnit\Framework\Attributes\Group;

/**
 * Home with the composer as the hero, in a real headless Chrome as the server renders it: the
 * page's script runs with no hero buttons left, an example chip fills the box (and its template
 * hint) and turns Start on, Enter starts and Shift+Enter does not, the box grows with a long
 * example, a column tag is added, and at a phone's width the examples are one row of chips that
 * scrolls sideways while the page itself never does. The New search title is there for screen
 * readers only.
 *
 * The page runs 800 px wide (headless Chrome's window), under the 820 px phone layout.
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class HomeHeroBrowserTest extends ScourjetHttpTestCase
{
    use BrowserPage;

    private const DRIVER = <<<'JS'
var out = {}, $ = function (s) { return document.querySelector(s); };
try {
  var prompt = $('#prompt'), go = $('#go'), hint = $('#templateHint'), chips = document.querySelectorAll('.stack .idea');
  out.heroButtons = document.querySelectorAll('#heroStart, .hero-side').length;
  out.startOffAtFirst = go.disabled;
  chips[1].click();
  out.filled = prompt.value === chips[1].getAttribute('data-ex');
  out.hint = hint.value;
  out.startOn = !go.disabled;
  out.focused = document.activeElement === prompt;
  out.wholeExample = prompt.scrollHeight <= prompt.clientHeight + 2;
  var before = prompt.getBoundingClientRect().height, typed = prompt.value;
  prompt.value = typed + ', with the store name, the price with its currency, the storage size and the colour, whether it is in stock, the delivery time to London and to New York, any trade-in offer, and a link to the product page';
  prompt.dispatchEvent(new Event('input', { bubbles: true }));
  out.grew = prompt.getBoundingClientRect().height > before && prompt.scrollHeight <= prompt.clientHeight + 2;
  out.dbg = [before, prompt.getBoundingClientRect().height, prompt.scrollHeight, prompt.clientHeight, innerHeight];
  out.hintAfterTyping = hint.value;
  prompt.value = typed; prompt.dispatchEvent(new Event('input', { bubbles: true }));
  var submits = 0;
  $('#composerForm').addEventListener('submit', function (e) { e.preventDefault(); submits++; });
  prompt.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, bubbles: true, cancelable: true }));
  out.shiftEnterSubmits = submits;
  prompt.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
  out.enterSubmits = submits;
  var col = $('#colInput');
  $('#colBox').open = true;
  col.value = 'Website';
  col.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
  out.column = Array.prototype.map.call(document.querySelectorAll('#colTags input[type=hidden]'), function (i) { return i.name + '=' + i.value; });
  var stack = $('.stack'), cs = getComputedStyle(stack), head = $('.composer .c-head').getBoundingClientRect();
  out.chips = { count: chips.length, wrap: cs.flexWrap, scrolls: stack.scrollWidth > stack.clientWidth, overflowX: cs.overflowX,
    oneRow: Array.prototype.every.call(chips, function (c) { return Math.abs(c.getBoundingClientRect().top - chips[0].getBoundingClientRect().top) < 1; }) };
  out.page = { overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth, home: $('.home').scrollWidth - $('.home').clientWidth };
  out.title = { text: $('.composer .c-head h3').textContent, w: head.width, h: head.height };
  out.h1 = $('.hero h1').textContent;
} catch (e) { out.error = String(e && e.stack || e); }
document.body.setAttribute('data-result', JSON.stringify(out));
JS;

    /**
     * The draft kept for the tab (sj-home-draft), over three loads of the page: the first types a request and picks the limits,
     * the second finds them in place and Start clears the draft, the third finds a draft whose time limit is not one of the
     * choices and keeps the default shown.
     */
    private const DRAFT_DRIVER = <<<'JS'
var out = {}, f = document.getElementById('composerForm'), $ = function (n) { return f.elements[n]; }, phase = sessionStorage.getItem('sj-test-phase') || '1';
try {
  var time = $('limits[max_seconds]');
  if (phase === '1') {
    out.timeAtFirst = time.value;
    out.choices = Array.prototype.map.call(time.options, function (o) { return o.value + '=' + o.textContent; });
    document.getElementById('prompt').value = 'Dentists in Casablanca';
    document.getElementById('prompt').dispatchEvent(new Event('input', { bubbles: true }));
    $('limits[max_rows]').value = '50';
    time.value = '3600';
    time.dispatchEvent(new Event('input', { bubbles: true }));
    time.dispatchEvent(new Event('change', { bubbles: true }));
    out.saved = JSON.parse(sessionStorage.getItem('sj-home-draft') || 'null');
    sessionStorage.setItem('sj-test-first', JSON.stringify(out));
    sessionStorage.setItem('sj-test-phase', '2');
    location.reload();
    out = null;
  } else if (phase === '2') {
    var first = JSON.parse(sessionStorage.getItem('sj-test-first'));
    out.first = first;
    out.restored = { prompt: document.getElementById('prompt').value, rows: $('limits[max_rows]').value, time: time.value, label: time.options[time.selectedIndex].textContent };
    f.addEventListener('submit', function (e) { e.preventDefault(); });
    f.requestSubmit();
    out.draftAfterStart = sessionStorage.getItem('sj-home-draft');
    sessionStorage.setItem('sj-test-second', JSON.stringify(out));
    sessionStorage.setItem('sj-home-draft', JSON.stringify({ p: 'Bakeries in Porto', r: '80', c: '', t: '5400', cols: [] }));
    sessionStorage.setItem('sj-test-phase', '3');
    location.reload();
    out = null;
  } else {
    out = JSON.parse(sessionStorage.getItem('sj-test-second'));
    out.unknown = { prompt: document.getElementById('prompt').value, rows: $('limits[max_rows]').value, time: time.value };
  }
} catch (e) { out = { error: String(e && e.stack || e) }; }
if (out) document.body.setAttribute('data-result', JSON.stringify(out));
JS;

    public function test_the_time_limit_is_kept_with_the_draft_and_cleared_with_it_on_start(): void
    {
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
        $out = $this->runInBrowser($this->get('/')->assertOk()->getBody(), '', self::DRAFT_DRIVER);

        $this->assertSame('1200', $out['first']['timeAtFirst'], '20 min to begin with');
        $this->assertSame(['600=10 min', '1200=20 min', '3600=1 h', '14400=4 h', '86400=24 h'], $out['first']['choices']);
        $this->assertSame(['p' => 'Dentists in Casablanca', 'r' => '50', 't' => '3600'], array_intersect_key((array) $out['first']['saved'], ['p' => 1, 'r' => 1, 't' => 1]), 'kept with the draft');
        $this->assertSame(['prompt' => 'Dentists in Casablanca', 'rows' => '50', 'time' => '3600', 'label' => '1 h'], $out['restored'], 'back in place on the next load');
        $this->assertNull($out['draftAfterStart'], 'Start takes the draft with it');
        $this->assertSame(['prompt' => 'Bakeries in Porto', 'rows' => '80', 'time' => '1200'], $out['unknown'], 'a time that is not a choice leaves the default shown');
    }

    public function test_the_composer_hero_keeps_every_behaviour_and_its_chips_scroll_on_a_phone(): void
    {
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
        $html = $this->get('/')->assertOk()->getBody();
        $out = $this->runInBrowser($html, '', self::DRIVER);

        $this->assertSame(0, $out['heroButtons'], 'no hero buttons: the box is the start');
        $this->assertTrue($out['startOffAtFirst']);
        $this->assertTrue($out['filled'], 'a chip fills the box');
        $this->assertSame('starter-products', $out['hint'], 'and its template hint');
        $this->assertTrue($out['startOn']);
        $this->assertTrue($out['focused']);
        $this->assertTrue($out['wholeExample'], 'the example shows whole');
        $this->assertTrue($out['grew'], 'the box grows with what is typed ' . json_encode($out['dbg'] ?? null));
        $this->assertSame('', $out['hintAfterTyping'], 'an edited example drops its template hint, as before');
        $this->assertSame(0, $out['shiftEnterSubmits'], 'Shift+Enter is a new line');
        $this->assertSame(1, $out['enterSubmits'], 'Enter starts');
        $this->assertSame(['columns[]=Website'], $out['column']);
        $this->assertSame(['count' => 4, 'wrap' => 'nowrap', 'scrolls' => true, 'overflowX' => 'auto', 'oneRow' => true], $out['chips']);
        $this->assertSame(['overflow' => 0, 'home' => 0], $out['page'], 'the page never scrolls sideways');
        $this->assertSame('New search', $out['title']['text']);
        $this->assertLessThanOrEqual(1, $out['title']['w'], 'the New search title is for screen readers only');
        $this->assertSame('Describe the data. Get the dataset.', $out['h1']);
    }
}
