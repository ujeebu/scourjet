<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunServiceFactory};
use App\Lib\Settings\{ColumnWidths, SettingsStore};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Column widths (spec item 16) in a real headless Chrome against the self-hosted router, at 1440 and 390 px, on a done search:
 * column B's handle dragged 80 px to the right widens it by 80; ArrowRight twice on column C's handle widens it by 32 (16 a
 * press) and Shift+ArrowRight on D's by 64. The widths are saved for the person and this search, so a reload shows the same
 * grid, and a header redrawn by a column menu's Save keeps both the widths and the handles. A double click fits a column to
 * its widest value. Each handle is a focusable separator named for its column, at least 24 px to touch on a phone. No
 * sideways scroll, no dash or exclamation mark.
 */
#[Group('browser')]
final class ColumnWidthsBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];
    private const SCROLL = 'document.documentElement.scrollWidth - document.documentElement.clientWidth';
    private const ALL = "Object.fromEntries([...document.querySelectorAll('#wb-head tr.names th[data-col]')].map(th => [th.getAttribute('data-col'), Math.round(th.getBoundingClientRect().width)]))";
    private const HANDLES = "[...document.querySelectorAll('#wb-head .wb-colsize')].map(h => h.getAttribute('aria-label'))";

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_col_widths_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_col_widths_');
    }

    public function test_column_widths_move_by_drag_and_keys_and_stay_for_the_person(): void
    {
        $this->chromeOrSkip();
        $storage = $this->tmp . '/storage';
        mkdir($storage);
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = RunServiceFactory::fileBacked($storage, null, $exec, $dispatcher);
        (new SettingsStore($storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $this->server = $this->serveApp($storage);

        $flows = [];
        $ids = [];
        foreach (self::WIDTHS as $wh) {
            $ids[$wh[0]] = $id = SearchStates::done($svc, $storage);
            $flows[] = ['name' => 'widths', 'path' => '/datasets/' . $id, 'widths' => [$wh], 'steps' => [
                ...self::table($wh[0]),
                ['probe' => 'handles-before', 'js' => self::HANDLES],
                ['probe' => 'handle', 'js' => "(h => [h.getAttribute('role'), h.getAttribute('aria-orientation'), h.getAttribute('tabindex'), h.getAttribute('aria-valuemin'), h.getAttribute('aria-valuemax'), h.getAttribute('aria-valuenow') === String(" . self::w('name') . ")])(document.querySelector('#wb-head th[data-col=\"name\"] .wb-colsize'))"],
                ['probe' => 'handle-hit-width', 'js' => "Math.round(document.querySelector('#wb-head .wb-colsize').getBoundingClientRect().width)"],
                ['probe' => 'b-before', 'js' => self::w('phone')],
                ['drag' => '#wb-head th[data-col="phone"] .wb-colsize', 'dx' => 80],
                ['probe' => 'b-after-drag', 'js' => self::w('phone')],
                ['probe' => 'c-before', 'js' => self::w('website')],
                ['focus' => '#wb-head th[data-col="website"] .wb-colsize'],
                ['key' => 'ArrowRight'], ['key' => 'ArrowRight'],
                ['probe' => 'c-after-keys', 'js' => self::w('website')],
                ['probe' => 'c-valuenow', 'js' => "Number(document.querySelector('#wb-head th[data-col=\"website\"] .wb-colsize').getAttribute('aria-valuenow'))"],
                ['probe' => 'keys-left-cell', 'js' => "!document.querySelector('#wb-rows td.sel')"],
                ['probe' => 'd-before', 'js' => self::w('address')],
                ['focus' => '#wb-head th[data-col="address"] .wb-colsize'],
                ['key' => 'ArrowRight', 'shift' => true],
                ['probe' => 'd-after-shift', 'js' => self::w('address')],
                ['shot' => 'col-widths'],
                ['pause' => 700],   // saved 400 ms after the last move
                ['probe' => 'widths-after-drag', 'js' => self::ALL],
                ['probe' => 'scroll', 'js' => self::SCROLL],
                ['copy' => 'copy'],
                ['go' => true],
                ...self::table($wh[0]),
                ['probe' => 'widths-after-reload', 'js' => self::ALL],
                ['click' => '#wb-head th[data-col="name"] [data-menu]'],
                ['wait' => "!document.getElementById('cm-0').hidden"],
                ['click' => '#cm-0 button[value="save"]'],
                ['wait' => "!document.querySelector('.htmx-request') && document.querySelectorAll('#wb-head .wb-colsize').length === 4"],
                ['pause' => 300],
                ['probe' => 'widths-after-header-save', 'js' => self::ALL],
                ['probe' => 'handles-after-header-save', 'js' => self::HANDLES],
                // A double click fits the Name column to its widest value.
                ['probe' => 'fit-before', 'js' => self::w('name')],
                ['js' => "document.querySelector('#wb-head th[data-col=\"name\"] .wb-colsize').dispatchEvent(new MouseEvent('dblclick', { bubbles: true }))"],
                ['probe' => 'fit', 'js' => "[" . self::w('name') . ", [...document.querySelectorAll('#wb-rows tr[data-row-id]')].filter(tr => tr.children[2].scrollWidth > tr.children[2].clientWidth).length]"],
                ['pause' => 700],
            ]];
        }

        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);

        $settings = (new SettingsStore($storage))->get('default');
        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $this->assertSame(['Resize the Name column', 'Resize the Phone column', 'Resize the Website column', 'Resize the Address column'], $p["handles-before-$w"], $at);
            $this->assertSame(['separator', 'vertical', '0', '60', '800', true], $p["handle-$w"], 'a focusable separator that says its width' . $at);
            $this->assertEqualsWithDelta($p["b-before-$w"] + 80, $p["b-after-drag-$w"], 2, 'dragged 80 px' . $at);
            $this->assertSame($p["c-before-$w"] + 32, $p["c-after-keys-$w"], 'ArrowRight twice: 16 px each' . $at);
            $this->assertSame($p["c-after-keys-$w"], $p["c-valuenow-$w"], $at);
            $this->assertTrue($p["keys-left-cell-$w"], 'the keys move the width, not the cell selection' . $at);
            $this->assertSame($p["d-before-$w"] + 64, $p["d-after-shift-$w"], 'Shift: 64 px' . $at);
            $this->assertSame($p["widths-after-drag-$w"], $p["widths-after-reload-$w"], 'kept across a reload' . $at);
            $this->assertSame($p["widths-after-drag-$w"], $p["widths-after-header-save-$w"], 'kept when the header redraws' . $at);
            $this->assertSame($p["handles-before-$w"], $p["handles-after-header-save-$w"], $at);
            $this->assertLessThan($p["fit-before-$w"], $p["fit-$w"][0], 'fitted: narrower than its default' . $at);
            $this->assertSame(0, $p["fit-$w"][1], 'and no value cut off' . $at);
            $this->assertSame([0, []], [$p["scroll-$w"], $p["copy-$w"]], $at);
            $saved = ColumnWidths::of($settings, $ids[$w]);
            $this->assertSame([$p["b-after-drag-$w"], $p["c-after-keys-$w"], $p["d-after-shift-$w"]], [$saved['phone'] ?? null, $saved['website'] ?? null, $saved['address'] ?? null], 'saved for the person' . $at);
        }
        $this->assertGreaterThanOrEqual(24, $p['handle-hit-width-390']);
    }

    /** The column's width on screen, in whole px. */
    private static function w(string $col): string
    {
        return "Math.round(document.querySelector('#wb-head th[data-col=\"" . $col . "\"]').getBoundingClientRect().width)";
    }

    /** On a phone the command center is the screen: "Table" shows the rows. @return list<array<string, mixed>> */
    private static function table(int $w): array
    {
        return $w < 881 ? [['js' => "document.getElementById('workbook').classList.contains('cc-table-view') || document.querySelector('[data-cc-table]').click()"], ['pause' => 200]] : [];
    }
}
