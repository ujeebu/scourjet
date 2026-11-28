<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunServiceFactory};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Marks (spec item 22) in a real headless Chrome against the self-hosted router, at 1440 and 390 px (the phone in its table
 * view), on a done search with 10 rows: every row shows Keep and Cut with no hover (each with its name and pressed state); at
 * rest the line under the toolbar says what marks are for; two rows cut in Select mode say "2 rows cut · Undo", and Undo
 * puts them back (10 found again, "Undone."); the cell bar's button is "Wrong value", and a value marked wrong has its own
 * Undo; a kept row's view offers Restore selected and Cut selected. The page never loads again. No sideways scroll, no dash
 * or exclamation mark.
 */
#[Group('browser')]
final class MarksBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];
    private const SCROLL = 'document.documentElement.scrollWidth - document.documentElement.clientWidth';
    private const LINE = "(e => e ? e.textContent.replace(/\\s+/g, ' ').trim() : null)(document.getElementById('wb-marks'))";
    private const FOUND = "+document.querySelector('.wb-filters [data-view-n=\"found\"]').textContent.replace(/,/g, '')";
    private const SETTLED = "!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')";

    /** The shown rows whose Keep or Cut is not there to press with no hover: hidden, see-through, or outside the grid. */
    private const HIDDEN_MARKS = <<<'JS'
(() => {
  const grid = document.querySelector('#wb-gridbox .grid').getBoundingClientRect();
  const bad = [];
  for (const tr of document.querySelectorAll('#wb-rows tr[data-row-id]:not([hidden])')) {
    for (const label of ['Keep', 'Cut']) {
      const b = tr.querySelector('.ra button[aria-label="' + label + '"]');
      const r = b ? b.getBoundingClientRect() : null;
      const ok = b && b.hasAttribute('aria-pressed') && getComputedStyle(b).visibility === 'visible' && +getComputedStyle(tr.querySelector('.ra')).opacity === 1
        && +getComputedStyle(b).opacity === 1 && r.width > 0 && r.left >= grid.left - 0.5 && r.right <= grid.right + 0.5 && r.top >= grid.top - 0.5 && r.bottom <= grid.bottom + 0.5;
      if (!ok) bad.push(tr.getAttribute('data-row-id') + ' ' + label);
    }
  }
  return bad;
})()
JS;

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_marks_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_marks_');
    }

    public function test_keep_and_cut_on_every_row_an_undo_for_each_mark_and_the_review_lists(): void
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
        $flows = [];
        $ids = [];
        foreach (self::WIDTHS as $wh) {
            $ids[$wh[0]] = $id = SearchStates::done($svc, $storage, 10, 3);
            $phone = $wh[0] < 600;
            $flows[] = ['name' => 'marks', 'path' => '/datasets/' . $id, 'widths' => [$wh], 'steps' => [
                ['js' => 'window.sjSamePage = true; true'],
                ...($phone ? [['click' => '[data-cc-table]'], ['wait' => "!!document.querySelector('.cc-table-view')"]] : []),
                ['probe' => 'keep-cut-hidden', 'js' => self::HIDDEN_MARKS],
                ['probe' => 'line-at-rest', 'js' => self::LINE],
                ['probe' => 'found-before', 'js' => self::FOUND],
                // Two rows cut in Select mode.
                ['click' => '[data-select-mode]'],
                ['js' => "(() => { const p = [...document.querySelectorAll('#wb-rows tr[data-row-id]:not([hidden]) .pick')].slice(0, 2); p.forEach(c => c.click()); return p.length; })()"],
                ['click' => '#wb-bulk button[value="cut"]'],
                ['wait' => self::LINE . " === '2 rows cut · Undo' && " . self::SETTLED],
                ['probe' => 'line-after-bulk-cut', 'js' => self::LINE],
                ['probe' => 'found-after-cut', 'js' => self::FOUND],
                ['shot' => 'marks-cut'],
                ['axe' => 'axe-line', 'rules' => ['color-contrast', 'button-name', 'aria-allowed-attr', 'aria-valid-attr-value']],
                ['click' => '#wb-marks .wb-marks__undo'],
                ['wait' => self::LINE . " === 'Undone.' && " . self::SETTLED],
                ['pause' => 300],
                ['probe' => 'line-after-undo', 'js' => self::LINE],
                ['probe' => 'found-after-undo', 'js' => self::FOUND],
                ['click' => '[data-select-mode]'],
                // A value marked wrong from the cell bar, and taken back.
                ['js' => "(() => { const c = document.querySelector('#wb-rows tr[data-row-id]:not([hidden]) td:not(.rh):not(.why)'); c.click(); return true; })()"],
                ['wait' => "!document.getElementById('wb-mark').hidden"],
                ['probe' => 'cell-bar-button', 'js' => "document.getElementById('wb-mark').textContent.trim()"],
                ['click' => '#wb-mark'],
                ['click' => '#wb-mark-menu [data-cell-code="wrong_value"]'],
                ['wait' => self::LINE . " === 'Value marked wrong · Undo' && " . self::SETTLED],
                ['probe' => 'line-after-cell', 'js' => self::LINE],
                ['click' => '#wb-marks .wb-marks__undo'],
                ['wait' => self::LINE . " === 'Undone.' && " . self::SETTLED],
                ['probe' => 'cell-after-undo', 'js' => "document.querySelectorAll('#wb-rows td.mk').length"],
                // One row kept (the picker skipped), then the Kept by you view, its rows picked: Restore and Cut.
                ['click' => '#wb-rows tr[data-row-id]:not([hidden]) .ra button[aria-label="Keep"]'],
                ['wait' => "!!document.querySelector('#wb-rows .why-box')"],
                ['key' => 'Escape'],
                ['wait' => self::LINE . " === '1 row kept · Undo' && " . self::SETTLED],
                ['probe' => 'line-after-keep', 'js' => self::LINE],
                ['probe' => 'keep-pressed', 'js' => "[...document.querySelectorAll('#wb-rows tr.kept .ra button[aria-label=\"Keep\"]')].map(b => b.getAttribute('aria-pressed'))"],
                ['click' => '.wb-filters [data-view="kept"]'],
                ['click' => '[data-select-mode]'],
                ['js' => "(() => { const p = document.querySelector('#wb-rows tr[data-row-id]:not([hidden]) .pick'); if (p) p.click(); return !!p; })()"],
                ['probe' => 'bulk-on-kept', 'js' => "[...document.querySelectorAll('#wb-bulk button[name=\"mark\"]')].filter(b => !b.hidden).map(b => b.textContent.trim())"],
                ['probe' => 'navigations', 'js' => 'window.sjSamePage ? 1 : 2'],
                ['probe' => 'scroll', 'js' => self::SCROLL],
                ['copy' => 'copy'],
            ]];
        }
        $this->server = $this->serveApp($storage);
        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);

        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $this->assertSame([], $p["keep-cut-hidden-$w"], 'every row shows Keep and Cut with no hover' . $at);
            $this->assertSame('Your marks teach the next run.', $p["line-at-rest-$w"], $at);
            $this->assertSame(10, $p["found-before-$w"], $at);
            $this->assertSame('2 rows cut · Undo', $p["line-after-bulk-cut-$w"], $at);
            $this->assertSame(8, $p["found-after-cut-$w"], $at);
            $this->assertSame([], array_values(array_filter((array) $p["axe-line-$w"], static fn(array $v): bool => str_contains(json_encode($v), 'wb-marks'))), 'the line and its Undo' . $at);
            $this->assertSame(['Undone.', 10], [$p["line-after-undo-$w"], $p["found-after-undo-$w"]], $at);
            $this->assertSame('Wrong value', $p["cell-bar-button-$w"], $at);
            $this->assertSame(['Value marked wrong · Undo', 0], [$p["line-after-cell-$w"], $p["cell-after-undo-$w"]], 'the value is back' . $at);
            $this->assertSame(['1 row kept · Undo', ['true']], [$p["line-after-keep-$w"], $p["keep-pressed-$w"]], $at);
            $this->assertSame(['Restore selected', 'Cut selected'], $p["bulk-on-kept-$w"], $at);
            $this->assertSame(1, $p["navigations-$w"], 'one page, never loaded again' . $at);
            $this->assertSame([0, []], [$p["scroll-$w"], $p["copy-$w"]], $at);
            $kept = array_values(array_filter($svc->rows($ids[$w], ['includeCut' => true]), static fn($r): bool => $r->reviewState !== 'pending'));
            $this->assertSame(['kept'], array_map(static fn($r): string => $r->reviewState, $kept), 'stored: the undone marks gone, the keep there' . $at);
        }
    }
}
