<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion};
use App\Lib\Harvester\Judge\KindCheck;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, Workbook};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The workbook's filters on one row (spec item 15) in a real headless Chrome against the self-hosted router, at 1440 and 390 px:
 * Found, Confirmed, Partly confirmed and Cut, one at a time, plus Complete only with any of them (no Kept by you view: Found has
 * the rows the person kept). A done search of 10 rows and 2 cut ones, 3 of the 10 kept and 1 a check left unconfirmed (its change
 * on in the server): that row stays in Found, partly confirmed (Simo, 2026-12-08: keep, mark, export choice). Every row is on the
 * page, so a filter or a mark never loads the page: a row cut from Found stays in the grid, hidden, and the counts move. The bulk
 * marks follow the view (Cut on Found, Confirmed and Partly confirmed, Restore on Cut asking no reason, never Keep); the export
 * takes the confirmed rows unless All rows is picked in its menu, whatever the view; the old ?sheet=cut link opens the Cut view,
 * the arrow keys move between the views, and each view says when it has nothing. A second search of 2,000 rows, every row
 * confirmed, shows only Found and Cut, and switches views in 300 ms at most. No sideways scroll, no dash or exclamation mark.
 */
#[Group('browser')]
final class FiltersBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];
    private const SCROLL = 'document.documentElement.scrollWidth - document.documentElement.clientWidth';
    /** The rows a person sees: on the page and not hidden. */
    private const SHOWN = "[...document.querySelectorAll('#wb-rows tr[data-row-id]')].filter(r => r.getClientRects().length > 0).length";
    private const LABEL = "(v => document.querySelector('.wb-filters [data-view=\"' + v + '\"]').textContent.replace(/\\s+/g, ' ').trim())";
    /** The bulk bar as the view shows it: its marks, and any text box (none: Cut selected asks why in the reason picker). */
    private const BULK = "[...document.querySelectorAll('#wb-bulk input:not([type=\"checkbox\"]), #wb-bulk button[name=\"mark\"]')].filter(b => !b.hidden).map(b => b.tagName === 'INPUT' ? b.placeholder : b.textContent.trim())";
    private const EMPTY = "(e => e && e.getClientRects().length ? e.textContent.trim() : null)(document.getElementById('wb-view-empty'))";

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_filters_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_filters_');
    }

    public function test_filters_sit_on_one_row_and_switch_views_without_a_page_load(): void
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
        // The check that leaves a row unconfirmed is on in the server, so Clinic 9 needs the person's check (RowChecks).
        $this->server = $this->serveApp($storage, ['SJ_PARKED_ON' => KindCheck::QUALIFIER_SWITCH]);

        $flows = [];
        foreach (self::WIDTHS as $wh) {
            $id = SearchStates::done($svc, $storage, 10, 4, ['cut' => 2]);
            $rows = $this->byName($svc, $id);
            $svc->markRows($id, [$rows['Clinic 4'], $rows['Clinic 6'], $rows['Clinic 7']], 'keep');
            $this->needsACheck($storage, $id, $rows['Clinic 9'], 'Clinic 9');
            $cut = $rows['Clinic 2'];   // complete, pending: cut from Found during the flow
            $flows[] = ['name' => 'filters', 'path' => '/datasets/' . $id, 'widths' => [$wh], 'steps' => [
                ...self::table($wh[0]),
                ['js' => 'window.__sjMark = 1'],
                ['probe' => 'filters', 'js' => "[...document.querySelectorAll('.wb-filters button')].filter(b => !b.hidden).map(b => b.textContent.replace(/\\s+/g, ' ').trim())"],
                ['probe' => 'filter-row-lines', 'js' => self::LINES],
                ['probe' => 'filters-out', 'js' => self::OUT],
                ['probe' => 'complete-above', 'js' => "(c => [...document.querySelectorAll('.wb-filters [role=radio]')].filter(b => !b.hidden).every(b => c.bottom <= b.getBoundingClientRect().top + 1))(document.querySelector('[data-complete-only]').getBoundingClientRect())"],
                ['probe' => 'tab-words', 'js' => "[...document.querySelectorAll('.wb-filters [role=radio]')].filter(b => !b.hidden).map(b => b.innerText.replace(/\\s+/g, ' ').trim())"],
                ['probe' => 'checked-at-load', 'js' => "[...document.querySelectorAll('.wb-filters [role=radio]')].map(b => [b.getAttribute('data-view'), b.getAttribute('aria-checked'), b.getAttribute('tabindex')])"],
                ['probe' => 'shown-found', 'js' => self::SHOWN],
                ['shot' => 'filters-found'],
                ['click' => '.wb-filters [data-view="cut"]'], ['probe' => 'shown-cut', 'js' => self::SHOWN],
                ['probe' => 'empty-cut', 'js' => self::EMPTY],
                // The Cut view says why each row was cut, in a column of its own; the other views have no such column.
                ['probe' => 'why-cut', 'js' => "[...document.querySelectorAll('#wb-rows tr.cut:not([hidden]) td.why')].map(c => c.getClientRects().length > 0 && c.textContent.trim() !== '')"],
                ['shot' => 'filters-cut'],
                ['click' => '.wb-filters [data-view="partly"]'], ['probe' => 'shown-partly', 'js' => self::SHOWN],
                ['probe' => 'partly-marks', 'js' => "[...document.querySelectorAll('#wb-rows tr[data-level=\"partly\"]:not([hidden]) .ra button')].map(b => b.getAttribute('aria-label'))"],
                // Its three marks fit in their cell, none cut off.
                ['probe' => 'partly-marks-fit', 'js' => "[...document.querySelectorAll('#wb-rows tr[data-level=\"partly\"]:not([hidden]) .ra button')].every(b => { const r = b.getBoundingClientRect(), c = b.closest('td').getBoundingClientRect(); return r.width > 0 && r.left >= c.left && r.right <= c.right; })"],
                ['shot' => 'filters-partly'],
                // The export takes the confirmed rows whatever the view, all of them once All rows is picked.
                ['probe' => 'export-href-partly', 'js' => self::EXPORT],
                ['click' => '#wb-export [data-menu]'],
                ['probe' => 'export-choice', 'js' => "[...document.querySelectorAll('#export-menu [data-export-which] label')].filter(l => l.getClientRects().length).map(l => l.textContent.replace(/\\s+/g, ' ').trim())"],
                ['click' => '#export-menu [data-export-rows][value="all"]'],
                ['probe' => 'export-href-all', 'js' => self::EXPORT],
                ['click' => '#export-menu [data-export-rows][value="confirmed"]'],
                ['key' => 'Escape'],
                ['click' => '[data-complete-only]'],
                ['probe' => 'empty-partly-complete', 'js' => self::EMPTY],
                ['probe' => 'complete-pressed', 'js' => "document.querySelector('[data-complete-only]').getAttribute('aria-pressed')"],
                ['click' => '[data-complete-only]'],
                // The arrow keys: from Found, Right moves the choice and the focus to Cut.
                ['click' => '.wb-filters [data-view="found"]'],
                ['focus' => '.wb-filters [data-view="found"]'],
                ['key' => 'ArrowRight'],
                ['probe' => 'keys', 'js' => "[document.activeElement.getAttribute('data-view'), document.activeElement.getAttribute('aria-checked'), document.querySelector('.wb-filters [data-view=\"found\"]').getAttribute('tabindex'), document.getElementById('workbook').getAttribute('data-view-now')]"],
                ['key' => 'ArrowLeft'],
                ['probe' => 'bulk-on-found', 'js' => self::BULK],
                // Cut a row from Found: asked why, it stays until answered, then it is hidden in the grid as a cut row.
                ['click' => '#r-' . $cut . ' .ra button[aria-label="Cut"]'],
                ['wait' => "!!document.querySelector('#r-" . $cut . " .why-box')"],
                ['probe' => 'asked-shown', 'js' => "document.getElementById('r-" . $cut . "').getClientRects().length > 0"],
                ['click' => '#r-' . $cut . ' .why-c[data-code="duplicate"]'],
                ['wait' => "!document.querySelector('#r-" . $cut . " .why-box') && !document.querySelector('.htmx-request')"],
                ['pause' => 300],
                ['probe' => 'after-cut-on-found', 'js' => "[document.getElementById('r-" . $cut . "').className, " . self::LABEL . "('cut'), " . self::LABEL . "('found')]"],
                ['probe' => 'cut-row-hidden', 'js' => "document.getElementById('r-" . $cut . "').getClientRects().length === 0"],
                ['probe' => 'shown-found-after-cut', 'js' => self::SHOWN],
                // Complete only on the Cut view: only the cut rows that are complete.
                ['click' => '.wb-filters [data-view="cut"]'],
                ['click' => '[data-complete-only]'],
                ['probe' => 'complete-of-cut', 'js' => "document.querySelectorAll('#wb-rows tr.cut[data-complete=\"1\"]').length"],
                ['probe' => 'shown-cut-complete', 'js' => self::SHOWN],
                ['click' => '[data-complete-only]'],
                ['click' => '[data-select-mode]'],
                ['probe' => 'bulk-on-cut', 'js' => self::BULK],
                ['shot' => 'filters-cut-select'],
                ['click' => '.wb-filters [data-view="partly"]'],
                ['probe' => 'bulk-on-partly', 'js' => self::BULK],
                ['click' => '[data-select-mode]'],
                // The export follows Found.
                ['click' => '.wb-filters [data-view="found"]'],
                ['probe' => 'export-view', 'js' => "document.getElementById('workbook').getAttribute('data-view-now')"],
                ['probe' => 'export-href', 'js' => self::EXPORT],
                ['probe' => 'navigations', 'js' => "window.__sjMark === 1 ? performance.getEntriesByType('navigation').length : 0"],
                ['probe' => 'scroll', 'js' => self::SCROLL],
                ['copy' => 'copy'],
                ['go' => '/datasets/' . $id . '?sheet=cut'],
                ...self::table($wh[0]),
                ['probe' => 'view-from-old-link', 'js' => "document.getElementById('workbook').getAttribute('data-view-now')"],
                ['probe' => 'old-link', 'js' => "[document.querySelector('.wb-filters [aria-checked=\"true\"]').getAttribute('data-view'), " . self::SHOWN . ", document.querySelectorAll('#wb-rows tr[data-row-id]').length]"],
            ]];
        }

        // A search of 2,000 rows, 200 of them cut and 100 kept.
        $big = SearchStates::done($svc, $storage, 1800, 4, ['cut' => 200]);
        $svc->markRows($big, array_slice(array_values($this->byName($svc, $big)), 0, 100), 'keep');
        foreach (self::WIDTHS as $wh) {
            $flows[] = ['name' => 'big', 'path' => '/datasets/' . $big, 'widths' => [$wh], 'steps' => [
                ...self::table($wh[0]),
                ['probe' => 'rows-2000', 'js' => "document.querySelectorAll('#wb-rows tr[data-row-id]').length"],
                ['probe' => 'shown-found-2000', 'js' => self::SHOWN],
                ['probe' => 'filter-ms-2000', 'js' => self::TIMED],
                ['probe' => 'reveal-2000', 'js' => self::REVEAL],
                ['click' => '.wb-filters [data-view="cut"]'],
                ['wait' => "!document.getElementById('wb-rows').hasAttribute('aria-busy')"],
                ['probe' => 'shown-cut-2000', 'js' => self::SHOWN],
            ]];
        }

        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);

        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $this->assertSame(['Found 10', 'Confirmed 9', 'Partly confirmed 1', 'Cut 2', 'Complete only'], $p["filters-$w"], 'Found has the 3 kept rows and the partly confirmed one' . $at);
            $this->assertSame([], $p["filters-out-$w"], 'every filter inside the window' . $at);
            if ($w > 880) {
                $this->assertSame(1, $p["filter-row-lines-$w"], 'one line: the tabs, Complete only at its end' . $at);
                $this->assertSame(['Found 10', 'Confirmed 9', 'Partly confirmed 1', 'Cut 2'], $p["tab-words-$w"], $at);
            } else {
                $this->assertSame(2, $p["filter-row-lines-$w"], 'a phone: Complete only, then the tabs on the table\'s edge' . $at);
                $this->assertTrue($p["complete-above-$w"], 'Complete only above the tabs' . $at);
                $this->assertSame(['Found 10', 'Confirmed 9', 'Partly 1', 'Cut 2'], $p["tab-words-$w"], 'a phone says Partly' . $at);
            }
            $this->assertSame([['found', 'true', '0'], ['confirmed', 'false', '-1'], ['partly', 'false', '-1'], ['cut', 'false', '-1']], $p["checked-at-load-$w"], 'Found first, one tab stop' . $at);
            $this->assertSame([10, 2, 1], [$p["shown-found-$w"], $p["shown-cut-$w"], $p["shown-partly-$w"]], $at);
            $this->assertSame([true, true], $p["why-cut-$w"], 'each cut row says why, in the Cut view' . $at);
            $this->assertNull($p["empty-cut-$w"], 'a view with rows says nothing' . $at);
            $this->assertSame(['Note about this row', 'Confirm', 'Cut'], $p["partly-marks-$w"], 'a partly confirmed row: Confirm vouches for it' . $at);
            $this->assertTrue($p["partly-marks-fit-$w"], 'its ✎, Confirm and Cut all in their cell' . $at);
            $this->assertSame('No complete rows here.', $p["empty-partly-complete-$w"], $at);
            $this->assertSame('true', $p["complete-pressed-$w"], $at);
            $this->assertSame(['confirmed', 'true', '-1', 'confirmed'], $p["keys-$w"], 'the arrow keys move the choice and the focus' . $at);
            $this->assertSame(['Cut selected'], $p["bulk-on-found-$w"], $at);
            $this->assertTrue($p["asked-shown-$w"], 'a row asked why stays in view until answered' . $at);
            $this->assertSame(['cut', 'Cut 3', 'Found 9'], $p["after-cut-on-found-$w"], 'cut from Found: in the grid with class cut, the counts move' . $at);
            $this->assertTrue($p["cut-row-hidden-$w"], 'and hidden on Found' . $at);
            $this->assertSame(9, $p["shown-found-after-cut-$w"], $at);
            $this->assertSame(1, $p["complete-of-cut-$w"], 'Clinic 2 is a complete row' . $at);
            $this->assertSame($p["complete-of-cut-$w"], $p["shown-cut-complete-$w"], 'Complete only on the Cut view' . $at);
            $this->assertSame(['Restore selected'], $p["bulk-on-cut-$w"], 'a restore asks no reason' . $at);
            $this->assertSame(['Cut selected'], $p["bulk-on-partly-$w"], $at);
            $this->assertSame(1, $p["navigations-$w"], 'no page load from a filter or a mark' . $at);
            $this->assertSame(['found', '?format=csv'], [$p["export-view-$w"], $p["export-href-$w"]], 'the export: the confirmed rows' . $at);
            $this->assertSame('?format=csv', $p["export-href-partly-$w"], 'whatever the view' . $at);
            $this->assertSame(['Confirmed rows 9', 'All rows 10'], $p["export-choice-$w"], 'the menu asks which rows, with their counts' . $at);
            $this->assertSame('?format=csv&rows=all', $p["export-href-all-$w"], 'All rows' . $at);
            $this->assertSame('cut', $p["view-from-old-link-$w"], 'GET ?sheet=cut' . $at);
            $this->assertSame(['cut', 3, 12], $p["old-link-$w"], 'the Cut view, every row on the page' . $at);
            $this->assertSame([0, []], [$p["scroll-$w"], $p["copy-$w"]], $at);

            $this->assertSame([2000, 1800, 200], [$p["rows-2000-$w"], $p["shown-found-2000-$w"], $p["shown-cut-2000-$w"]], $at);
            $this->assertLessThanOrEqual(300, $p["filter-ms-2000-$w"], $at);
            [$busy, $first, $all, $doneMs] = $p["reveal-2000-$w"];
            $this->assertSame('true', $busy, 'Cut to Found: the rows are busy while the rest arrive' . $at);
            $this->assertLessThan(1800, $first, 'a screen first' . $at);
            $this->assertSame(1800, $all, 'then every Found row' . $at);
            $this->assertLessThanOrEqual(3000, $doneMs, $at);
        }
    }

    /** The lines the filters take: a new one wherever a button starts below the one before it. */
    /** The lines the filters take: their middles more than 8 px apart are on different lines. */
    private const LINES = "(m => m.filter((y, i) => i === 0 || y - m[i - 1] > 8).length)([...document.querySelectorAll('.wb-filters button')].filter(e => e.getClientRects().length).map(e => { const r = e.getBoundingClientRect(); return (r.top + r.bottom) / 2; }).sort((a, b) => a - b))";

    /** The filters not wholly inside the window (none hidden by the view on screen): their words. */
    private const OUT = "[...document.querySelectorAll('.wb-filters button')].filter(b => !b.hidden).filter(b => { const r = b.getBoundingClientRect(); return r.width === 0 || r.left < 0 || r.right > document.documentElement.clientWidth || r.top < 0 || r.bottom > window.innerHeight; }).map(b => b.textContent.replace(/\\s+/g, ' ').trim())";

    /** The CSV link's query, as the export menu has it now. */
    private const EXPORT = "document.querySelector('#export-menu a[data-export-fmt=\"csv\"]').getAttribute('href').replace(/^.*\\/export/, '')";

    /** The longest a view switch holds the page (each click, then the layout it needs), over every switch, in ms. */
    private const TIMED = <<<'JS'
(() => {
  const t = [];
  for (const sel of ['[data-view="cut"]', '[data-view="found"]', '[data-view="cut"]', '[data-view="found"]', '[data-complete-only]', '[data-complete-only]', '[data-view="cut"]', '[data-view="found"]']) {
    const b = document.querySelector('.wb-filters ' + sel);
    const t0 = performance.now();
    b.click();
    void document.getElementById('wb-rows').offsetHeight;
    t.push(performance.now() - t0);
  }
  return Math.round(Math.max(...t));
})()
JS;

    /**
     * From Cut to Found on 2,000 rows: whether the rows say busy right after the click, the rows shown then, the rows
     * shown once they stop being busy, and how long that took, in ms.
     */
    private const REVEAL = <<<'JS'
new Promise((done) => {
  const body = document.getElementById('wb-rows'), shown = () => [...body.querySelectorAll('tr[data-row-id]')].filter(r => !r.hidden).length;
  document.querySelector('.wb-filters [data-view="cut"]').click();
  requestAnimationFrame(() => {
    const t0 = performance.now();
    document.querySelector('.wb-filters [data-view="found"]').click();
    const busy = body.getAttribute('aria-busy'), first = shown();
    const wait = () => body.hasAttribute('aria-busy') ? requestAnimationFrame(wait) : done([busy, first, shown(), Math.round(performance.now() - t0)]);
    wait();
  });
})
JS;

    /** On a phone the command center is the screen: "Table" shows the rows. @return list<array<string, mixed>> */
    private static function table(int $w): array
    {
        return $w < 881 ? [['js' => "document.getElementById('workbook').classList.contains('cc-table-view') || document.querySelector('[data-cc-table]').click()"], ['pause' => 200]] : [];
    }

    /** @return array<string, string> each row's name => its id, in arrival order */
    private function byName(RunService $svc, string $id): array
    {
        $out = [];
        foreach (Workbook::arrivalOrder($svc->rows($id, ['includeCut' => true])) as $r) { $out[(string) $r->fields['name']] = $r->id; }
        return $out;
    }

    /** $rowId's name as a check left it: read with the flag that says it is unconfirmed (KindCheck), so it waits for the person. */
    private function needsACheck(string $storage, string $id, string $rowId, string $name): void
    {
        (new FileRowRepository($storage . '/rows'))->modify($id, $rowId, static fn(DatasetRow $r): DatasetRow => $r->with(['fieldSources' => ['name' => [
            ['value' => $name, 'host' => 'rows.example', 'url' => 'https://rows.example/', 'flags' => [KindCheck::UNCONFIRMED]],
        ]]]));
    }
}
