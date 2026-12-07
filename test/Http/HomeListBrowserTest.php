<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\WorkspaceContext;
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Home's Your searches (the mocks of 2026-12-07), in a real headless Chrome against a real server at 1280 and 390 px: the
 * six latest of eight in the list's columns, the header kept on screen, each row's parts on one line and inside it, a long
 * name ending in an ellipsis; on a phone each search a card (its name, then its state, rows and time on one line, then what
 * it spent), the name on up to two lines; "6 of 8" and All searches under them; after a first search the examples are chips,
 * one row that scrolls sideways on a phone; the page never wider than the window. Before any search: the empty state.
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
final class HomeListBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1280, 900], [390, 844]];

    /** Your searches as laid out: the header, each row's parts and where they sit, the foot, the chips, the page's width. */
    private const LIST = <<<'JS'
(() => {
  const $ = s => document.querySelector(s);
  const box = e => { const r = e.getBoundingClientRect(); return { l: r.left, r: r.right, t: r.top, b: r.bottom, h: r.height }; };
  const shown = e => !!e && e.getClientRects().length > 0 && getComputedStyle(e).display !== 'none';
  const mid = b => b.t + b.h / 2;
  const rows = [...document.querySelectorAll('.sx-row')];
  const ideas = $('.sx-ideas'), chips = [...document.querySelectorAll('.sx-ideas .wl-idea')];
  return {
    head: shown($('.sx-th')) ? { sticky: getComputedStyle($('.sx-th')).position, cols: [...document.querySelectorAll('.sx-th > span')].map(s => s.textContent) } : null,
    rows: rows.map(r => {
      const row = box(r), nb = r.querySelector('.sx-name b'), name = box(nb), st = box(r.querySelector('.sx-pill')), num = box(r.querySelector('.sx-num')), when = box(r.querySelector('.sx-when'));
      return { long: nb.textContent.length > 80, inside: [name, st, num, when].every(b => b.l >= row.l - 0.5 && b.r <= row.r + 0.5),
        oneLine: Math.abs(mid(st) - mid(num)) < 4 && Math.abs(mid(num) - mid(when)) < 4, nameAbove: name.b <= st.t + 1,
        cut: nb.scrollWidth > nb.clientWidth + 1 || nb.scrollHeight > nb.clientHeight + 1, lines: Math.round(name.h / parseFloat(getComputedStyle(nb).lineHeight || '20')),
        unit: shown(r.querySelector('.sx-num .u')), spend: shown(r.querySelector('.sx-spent')) ? r.querySelector('.sx-spent').textContent : null };
    }),
    foot: $('.sx-foot') ? [...$('.sx-foot').children].map(c => c.textContent.trim()) : null,
    chips: ideas ? { count: chips.length, scrolls: ideas.scrollWidth > ideas.clientWidth, oneRow: chips.every(c => Math.abs(c.getBoundingClientRect().top - chips[0].getBoundingClientRect().top) < 1) } : null,
    empty: $('.sx-empty p b') ? $('.sx-empty p b').textContent : null,
    overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
  };
})()
JS;

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_home_list_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_home_list_');
    }

    public function test_your_searches_is_a_list_on_a_wide_screen_and_cards_on_a_phone(): void
    {
        $this->chromeOrSkip();
        $storage = $this->tmp . '/storage';
        mkdir($storage);
        $this->server = $this->serveApp($storage);
        $empty = $this->runFlows($this->server, [['name' => 'empty', 'path' => '/', 'widths' => self::WIDTHS, 'steps' => [['probe' => 'empty', 'js' => self::LIST]]]]);
        $this->assertSame([], $empty['errors'], json_encode($empty));
        foreach (self::WIDTHS as [$w]) {
            $e = $empty['probes']["empty-$w"];
            $this->assertSame([[], null, 'No searches yet', 0], [$e['rows'], $e['foot'], $e['empty'], $e['overflow']], "before any search, at $w");
        }

        $svc = RunServiceFactory::fileBacked($storage);
        // Every other request long: made in the same second, the six shown are any six of the eight, so some long, some short.
        for ($i = 1; $i <= 8; $i++) {
            $svc->createFromPrompt(WorkspaceContext::default(), $i % 2 === 1
                ? 'Independent bookshops in Lisbon, Porto and Coimbra with their address, opening hours, website, phone number and whether they sell second-hand books, number ' . $i
                : 'Search number ' . $i);
        }
        $out = $this->runFlows($this->server, [['name' => 'home', 'path' => '/', 'widths' => self::WIDTHS, 'steps' => [['probe' => 'home', 'js' => self::LIST]]]]);
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o);
        $this->assertSame([], $out['pageErrors'], $o);

        $wide = $out['probes']['home-1280'];
        $this->assertSame(['sticky' => 'sticky', 'cols' => ['search', 'status', 'rows', 'spent', 'updated', '']], $wide['head']);
        $this->assertCount(6, $wide['rows'], 'the six latest');
        foreach ($wide['rows'] as $i => $r) {
            $this->assertTrue($r['inside'] && $r['oneLine'], "row $i: its parts on one line, in the row " . json_encode($r));
            $this->assertFalse($r['unit'], 'the rows column says the unit once, in its header');
            $this->assertSame('Nothing spent yet', $r['spend']);
        }
        $this->assertSame(array_column($wide['rows'], 'long'), array_column($wide['rows'], 'cut'), 'a long name ends in an ellipsis, its whole in its title; a short one whole ' . $o);
        $this->assertContains(true, array_column($wide['rows'], 'long'));
        $this->assertContains(false, array_column($wide['rows'], 'long'));
        $this->assertSame(['6 of 8', 'All searches'], $wide['foot']);
        $this->assertSame(['count' => 4, 'scrolls' => false, 'oneRow' => true], $wide['chips'], 'after a first search, the examples are chips');
        $this->assertSame(0, $wide['overflow']);

        $phone = $out['probes']['home-390'];
        $this->assertNull($phone['head'], 'no column header on a phone');
        $this->assertCount(6, $phone['rows']);
        foreach ($phone['rows'] as $i => $r) {
            $this->assertTrue($r['inside'] && $r['oneLine'] && $r['nameAbove'], "card $i: the name, then state, rows and time on one line " . json_encode($r));
            $this->assertTrue($r['unit'], 'a card says "rows"');
            $this->assertSame('Nothing spent yet', $r['spend']);
        }
        $this->assertSame(array_column($phone['rows'], 'long'), array_column($phone['rows'], 'cut'), $o);
        $this->assertSame([2], array_values(array_unique(array_column(array_filter($phone['rows'], static fn($r) => $r['cut']), 'lines'))), 'a long name shows on two lines ' . $o);
        $this->assertSame(['6 of 8', 'All searches'], $phone['foot']);
        $this->assertTrue($phone['chips']['scrolls'] && $phone['chips']['oneRow'], 'the chips scroll sideways on a phone ' . $o);
        $this->assertSame(0, $phone['overflow'], 'the page never scrolls sideways');
    }
}
