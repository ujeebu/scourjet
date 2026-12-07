<?php

namespace App\Test\Http;

use App\Lib\Harvester\Service\{RunServiceFactory, RunServiceProvider};
use PHPUnit\Framework\Attributes\Group;

/**
 * Home, the search page (the mocks of 2026-12-07: the home page's design), in a real headless Chrome as the server renders
 * it: the one line, then the request box; an example card fills the box (and its template hint) and turns Start on, Enter
 * starts and Shift+Enter does not, the box grows with a long example, Columns opens and a column is added; under the
 * 720 px phone layout (500 px, headless Chrome's narrowest window) the example cards scroll sideways while the page itself
 * never does. Your searches as laid out: HomeListBrowserTest.
 *
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class HomeHeroBrowserTest extends ScourjetHttpTestCase
{
    use BrowserPage;

    private const DRIVER = <<<'JS'
var out = {}, $ = function (s) { return document.querySelector(s); };
try {
  var prompt = $('#prompt'), go = $('#go'), hint = $('#templateHint'), cards = document.querySelectorAll('.sx-tries .sx-try');
  out.heroButtons = document.querySelectorAll('#heroStart, .hero-side').length;
  out.startOffAtFirst = go.disabled;
  cards[1].click();
  out.filled = prompt.value === cards[1].getAttribute('data-ex');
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
  out.colsAtFirst = $('#colBox').hidden;
  $('#colToggle').click();
  out.colsOpen = { shown: !$('#colBox').hidden && $('#colBox').getBoundingClientRect().height > 0, expanded: $('#colToggle').getAttribute('aria-expanded'), focused: document.activeElement === $('#colInput') };
  var col = $('#colInput');
  col.value = 'Website';
  col.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
  out.column = Array.prototype.map.call(document.querySelectorAll('#colBox input[type=hidden]'), function (i) { return i.name + '=' + i.value; });
  out.chip = $('#colBox .sx-chip') ? $('#colBox .sx-chip').textContent.replace(/\s+/g, ' ').trim() : null;
  var tries = $('.sx-tries'), cs = getComputedStyle(tries);
  out.cards = { count: cards.length, scrolls: tries.scrollWidth > tries.clientWidth, overflowX: cs.overflowX,
    oneRow: Array.prototype.every.call(cards, function (c) { return Math.abs(c.getBoundingClientRect().top - cards[0].getBoundingClientRect().top) < 1; }) };
  out.page = { overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth, home: $('.sx').scrollWidth - $('.sx').clientWidth };
  out.h1 = $('.sx-hero h1').textContent;
  out.empty = $('.sx-empty p b') ? $('.sx-empty p b').textContent : null;
} catch (e) { out.error = String(e && e.stack || e); }
document.body.setAttribute('data-result', JSON.stringify(out));
JS;

    /**
     * The draft kept for the tab (sj-home-draft), over three loads of the page: the first types a request and picks the limits,
     * the second finds them in place and Start clears the draft, the third finds a draft saved before the time was typed (its
     * time in seconds) and keeps the default shown.
     */
    private const DRAFT_DRIVER = <<<'JS'
var out = {}, f = document.getElementById('composerForm'), $ = function (n) { return f.elements[n]; }, phase = sessionStorage.getItem('sj-test-phase') || '1';
try {
  var time = $('limits[stop_after]');
  if (phase === '1') {
    out.timeAtFirst = time.value;
    document.getElementById('prompt').value = 'Dentists in Casablanca';
    document.getElementById('prompt').dispatchEvent(new Event('input', { bubbles: true }));
    $('limits[max_rows]').value = '50';
    time.value = '1h30';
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
    out.restored = { prompt: document.getElementById('prompt').value, rows: $('limits[max_rows]').value, time: time.value };
    f.addEventListener('submit', function (e) { e.preventDefault(); });
    f.requestSubmit();
    out.draftAfterStart = sessionStorage.getItem('sj-home-draft');
    sessionStorage.setItem('sj-test-second', JSON.stringify(out));
    sessionStorage.setItem('sj-home-draft', JSON.stringify({ p: 'Bakeries in Porto', r: '80', c: '', t: '5400', cols: [] }));   // a draft from before: t in seconds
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

        $this->assertSame('20 min', $out['first']['timeAtFirst'], '20 min to begin with');
        $this->assertSame(['p' => 'Dentists in Casablanca', 'r' => '50', 'st' => '1h30'], array_intersect_key((array) $out['first']['saved'], ['p' => 1, 'r' => 1, 'st' => 1]), 'kept with the draft, as typed');
        $this->assertSame(['prompt' => 'Dentists in Casablanca', 'rows' => '50', 'time' => '1h30'], $out['restored'], 'back in place on the next load');
        $this->assertNull($out['draftAfterStart'], 'Start takes the draft with it');
        $this->assertSame(['prompt' => 'Bakeries in Porto', 'rows' => '80', 'time' => '20 min'], $out['unknown'], 'a draft from before leaves the default shown');
    }

    public function test_the_request_box_keeps_every_behaviour_and_its_example_cards_scroll_on_a_phone(): void
    {
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
        $html = $this->get('/')->assertOk()->getBody();
        $out = $this->runInBrowser($html, '', self::DRIVER, window: '500,844');   // headless Chrome's narrowest window

        $this->assertSame(0, $out['heroButtons'], 'no hero buttons: the box is the start');
        $this->assertTrue($out['startOffAtFirst']);
        $this->assertTrue($out['filled'], 'an example fills the box');
        $this->assertSame('starter-products', $out['hint'], 'and its template hint');
        $this->assertTrue($out['startOn']);
        $this->assertTrue($out['focused']);
        $this->assertTrue($out['wholeExample'], 'the example shows whole');
        $this->assertTrue($out['grew'], 'the box grows with what is typed ' . json_encode($out['dbg'] ?? null));
        $this->assertSame('', $out['hintAfterTyping'], 'an edited example drops its template hint, as before');
        $this->assertSame(0, $out['shiftEnterSubmits'], 'Shift+Enter is a new line');
        $this->assertSame(1, $out['enterSubmits'], 'Enter starts');
        $this->assertTrue($out['colsAtFirst'], 'Columns is closed at first');
        $this->assertSame(['shown' => true, 'expanded' => 'true', 'focused' => true], $out['colsOpen']);
        $this->assertSame(['columns[]=Website'], $out['column']);
        $this->assertStringContainsString('Website', (string) $out['chip']);
        $this->assertSame(['count' => 4, 'scrolls' => true, 'overflowX' => 'auto', 'oneRow' => true], $out['cards']);
        $this->assertSame(['overflow' => 0, 'home' => 0], $out['page'], 'the page never scrolls sideways');
        $this->assertSame('What list do you need?', $out['h1']);
        $this->assertSame('No searches yet', $out['empty']);
    }

}
