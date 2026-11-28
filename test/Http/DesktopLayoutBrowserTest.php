<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunServiceFactory};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * On a desktop only the table scrolls (spec item 20), in a real headless Chrome against the self-hosted router, at 1440x900
 * and 1280x720: on a done search of 60 rows the page itself has nothing to scroll, the grid does; a wheel over the grid moves
 * neither the top bar nor the command center; the grid scrolled to its end shows its last row, and the bar under it (the
 * complete count) stays in the window. The ready search, its plan card in the command center, does not scroll the page either.
 * At 390x844 the phone is as it was: its page scrolls as before, the rules of html, body and the grid unchanged. A desktop
 * window under 600 px tall (1100x560) keeps the scrolling page: the grid keeps its height and the bar under it is reachable.
 */
#[Group('browser')]
final class DesktopLayoutBrowserTest extends TestCase
{
    use BrowserFlows;

    private const DESKTOPS = [[1440, 900], [1280, 720], [960, 600]];   // the last: a 1440x900 screen at 150 %
    private const SHORT = [1100, 560];
    private const PHONE = [390, 844];
    private const PAGE_RANGE = 'document.scrollingElement.scrollHeight - window.innerHeight';
    private const GRID_RANGE = "(b => b.scrollHeight - b.clientHeight)(document.getElementById('wb-gridbox'))";
    private const TOP = "(r => [Math.round(r.top), Math.round(r.bottom)])(document.querySelector('header.top').getBoundingClientRect())";
    private const CC = "(r => [Math.round(r.top), Math.round(r.bottom), Math.round(r.left), Math.round(r.right)])(document.getElementById('cc').getBoundingClientRect())";
    private const LAST_ROW = <<<'JS'
(() => {
  const rows = [...document.querySelectorAll('#wb-rows tr[data-row-id]')].filter(r => !r.hidden);
  const r = rows[rows.length - 1].getBoundingClientRect(), box = document.getElementById('wb-gridbox').getBoundingClientRect();
  return r.bottom <= Math.min(window.innerHeight, box.bottom) + 1 && r.top >= box.top;
})()
JS;
    private const SHEETS = "(r => r.top >= 0 && r.bottom <= window.innerHeight)(document.querySelector('#wb .sheets').getBoundingClientRect())";
    /** The rules that decide how a phone scrolls: html's and body's overflow, the grid's overflow, height cap and growth. */
    private const RULES = <<<'JS'
(() => {
  const c = (e, keys) => keys.map(k => getComputedStyle(e)[k]);
  return { html: c(document.documentElement, ['overflowY', 'display']), body: c(document.body, ['overflowY', 'display']),
    gridbox: c(document.getElementById('wb-gridbox'), ['overflowY', 'maxHeight', 'flexGrow']) };
})()
JS;
    /** What the phone had before this change, at 390x844 (the grid's cap: min(62vh, 640px)). */
    private const PHONE_BEFORE = ['html' => ['visible', 'block'], 'body' => ['visible', 'block'], 'gridbox' => ['auto', '523.28px', '1']];

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_desktop_layout_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_desktop_layout_');
    }

    public function test_on_a_desktop_only_the_table_scrolls(): void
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
        $this->server = $this->serveApp($storage);
        $done = SearchStates::done($svc, $storage, 60);
        $ready = SearchStates::ready($svc, $storage);

        $flows = [
            ['name' => 'done', 'path' => '/datasets/' . $done, 'widths' => self::DESKTOPS, 'steps' => [
                ['probe' => 'page-scroll-range', 'js' => self::PAGE_RANGE],
                ['probe' => 'grid-scroll-range', 'js' => self::GRID_RANGE],
                ['probe' => 'top-before', 'js' => self::TOP],
                ['probe' => 'cc-before', 'js' => self::CC],
                ['wheel' => '#wb-gridbox', 'dy' => 600],
                ['probe' => 'grid-moved', 'js' => "document.getElementById('wb-gridbox').scrollTop > 0"],
                ['probe' => 'page-moved', 'js' => 'document.scrollingElement.scrollTop'],
                ['probe' => 'top-after-wheel', 'js' => self::TOP],
                ['probe' => 'cc-after-wheel', 'js' => self::CC],
                ['wheel' => '#cc-feed', 'dy' => 600],
                ['probe' => 'top-after-feed-wheel', 'js' => self::TOP],
                ['scroll' => '#wb-gridbox', 'to' => 'bottom'],
                ['probe' => 'last-row-reachable', 'js' => self::LAST_ROW],
                ['probe' => 'sheets-bar-in-view', 'js' => self::SHEETS],
                ['probe' => 'sideways', 'js' => 'document.documentElement.scrollWidth - document.documentElement.clientWidth'],
                ['shot' => 'desktop-done'],
            ]],
            ['name' => 'ready', 'path' => '/datasets/' . $ready, 'widths' => self::DESKTOPS, 'steps' => [
                ['wait' => "!!document.querySelector('#cc-feed [data-plan-card]')"],
                ['probe' => 'ready-page-scroll-range', 'js' => self::PAGE_RANGE],
                ['probe' => 'ready-cc', 'js' => self::CC],
                ['probe' => 'ready-sheets-bar-in-view', 'js' => self::SHEETS],
                ['shot' => 'desktop-ready'],
            ]],
            ['name' => 'short', 'path' => '/datasets/' . $done, 'widths' => [self::SHORT], 'steps' => [
                ['probe' => 'short-page-scrolls', 'js' => self::PAGE_RANGE . ' > 0'],
                ['probe' => 'short-grid-height', 'js' => "document.getElementById('wb-gridbox').clientHeight"],
                ['js' => 'window.scrollTo(0, document.scrollingElement.scrollHeight)'],
                ['pause' => 200],
                ['probe' => 'short-sheets-bar-in-view', 'js' => self::SHEETS],
                ['shot' => 'short-done'],
            ]],
            ['name' => 'phone', 'path' => '/datasets/' . $done, 'widths' => [self::PHONE], 'steps' => [
                ['js' => "document.querySelector('[data-cc-table]').click()"],
                ['pause' => 200],
                ['probe' => 'phone', 'js' => self::RULES],
                ['probe' => 'phone-page-scrolls', 'js' => self::PAGE_RANGE . ' > 0'],
                ['shot' => 'phone-done'],
            ]],
        ];
        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);

        foreach (self::DESKTOPS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $this->assertSame(0, $p["page-scroll-range-$w"], 'the page has nothing to scroll' . $at);
            $this->assertGreaterThan(0, $p["grid-scroll-range-$w"], 'the grid has' . $at);
            $this->assertTrue($p["grid-moved-$w"], 'a wheel over the grid scrolls the grid' . $at);
            $this->assertSame(0, $p["page-moved-$w"], $at);
            $this->assertSame([$p["top-before-$w"], $p["cc-before-$w"]], [$p["top-after-wheel-$w"], $p["cc-after-wheel-$w"]], 'the top bar and the command center stay put' . $at);
            $this->assertSame($p["top-before-$w"], $p["top-after-feed-wheel-$w"], $at);
            $this->assertSame($p["top-before-$w"][1], $p["cc-before-$w"][0], 'the command center starts under the top bar' . $at);
            $this->assertTrue($p["last-row-reachable-$w"], $at);
            $this->assertTrue($p["sheets-bar-in-view-$w"], $at);
            $this->assertSame(0, $p["sideways-$w"], $at);
            $this->assertSame(0, $p["ready-page-scroll-range-$w"], 'the plan card scrolls inside the command center' . $at);
            $this->assertSame($p["cc-before-$w"], $p["ready-cc-$w"], $at);
            $this->assertTrue($p["ready-sheets-bar-in-view-$w"], $at);
        }
        $this->assertTrue($p['short-page-scrolls-1100'], 'a short window: the page scrolls: ' . $o);
        $this->assertGreaterThanOrEqual(200, $p['short-grid-height-1100'], 'the grid keeps its room: ' . $o);
        $this->assertTrue($p['short-sheets-bar-in-view-1100'], 'the bar under the grid is reachable: ' . $o);
        $p['phone-before'] = self::PHONE_BEFORE;
        $p['phone-after'] = $p['phone-390'];
        $this->assertSame($p['phone-before'], $p['phone-after'], 'at 390 the page scrolls as before: ' . $o);
        $this->assertTrue($p['phone-page-scrolls-390'], 'the phone page still scrolls: ' . $o);
    }
}
