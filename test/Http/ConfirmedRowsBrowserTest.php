<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion};
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RowConfirmation, RunDispatcher, RunExecutor, RunServiceFactory, Workbook};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Keep, mark, export choice (Simo, 2026-12-08), in a real headless Chrome at 1280 and 390 px: a done search of 12 rows posted
 * in the last 30 days, 3 of them with a posted date read as "a month ago" on Google Jobs (15 to 45 days: not known to be
 * inside), and 2 cut. The toolbar says "12 rows ·
 * 9 confirmed"; the rows not confirmed are in Found, each marked on its row number and on the cell (its reason in the cell bar
 * once the cell is picked), and the Partly confirmed view has them alone, each with Confirm. The export asks which rows, the
 * confirmed ones first. Confirm on a row makes it confirmed with no page load: the counts move, its marks go. No sideways scroll.
 */
#[Group('browser')]
final class ConfirmedRowsBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1280, 860], [390, 844]];
    private const JOBS = 'https://www.google.com/search?q=dentists&ibp=htl;jobs#htidocid=';
    private const SHOWN = "[...document.querySelectorAll('#wb-rows tr[data-row-id]')].filter(r => r.getClientRects().length > 0).length";
    private const VIEWS = "[...document.querySelectorAll('.wb-filters [role=radio]')].filter(b => !b.hidden).map(b => b.textContent.replace(/\\s+/g, ' ').trim())";
    private const TOOLBAR = "(s => s.textContent.replace(/\\s+/g, ' ').trim().split(' · ').slice(0, 2).join(' · '))(document.querySelector('#wb-state .state'))";

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_confirmed_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_confirmed_');
    }

    public function test_rows_not_confirmed_stay_marked_and_the_export_asks_which(): void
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

        $flows = [];
        foreach (self::WIDTHS as $wh) {
            $id = SearchStates::done($svc, $storage, 12, 3, ['cut' => 2, 'extraColumns' => [['name' => 'posted_date', 'type' => 'date']]]);
            $svc->patchDataset($id, static fn(Dataset $d): array => ['sources' => ['constraints' => [
                ['column' => 'posted_date', 'comparison' => 'at_least', 'bound' => 'run_date-30d']]] + $d->sources]);
            $repo = new FileRowRepository($storage . '/rows');
            $byName = [];
            foreach (Workbook::arrivalOrder($svc->rows($id)) as $r) { $byName[(string) $r->fields['name']] = $r->id; }
            foreach (['Clinic 3', 'Clinic 5', 'Clinic 8'] as $name) {
                $repo->modify($id, $byName[$name], static fn(DatasetRow $r): DatasetRow => $r->with([
                    'fields' => ['posted_date' => 'a month ago'] + $r->fields,
                    'fieldSources' => ['posted_date' => [['value' => 'a month ago', 'host' => 'www.google.com', 'url' => self::JOBS . $r->id, 'record' => 'jobs']]] + $r->fieldSources,
                    'notes' => [RowConfirmation::NOTE => ['posted_date' => ['code' => 'outside_range', 'value' => 'a month ago', 'url' => self::JOBS . $r->id]]] + $r->notes,
                ]));
            }
            $first = $byName['Clinic 3'];
            $flows[] = ['name' => 'confirmed', 'path' => '/datasets/' . $id, 'widths' => [$wh], 'steps' => [
                ...self::table($wh[0]),
                ['js' => 'window.__sjMark = 1'],
                ['probe' => 'toolbar', 'js' => self::TOOLBAR],
                ['probe' => 'run-block', 'js' => "(e => e ? e.textContent.replace(/\\s+/g, ' ').trim() : '')(document.querySelector('#cc-feed .cc-run'))"],
                ['probe' => 'views', 'js' => self::VIEWS],
                ['probe' => 'shown-found', 'js' => self::SHOWN],
                ['probe' => 'marked-cells', 'js' => "document.querySelectorAll('#wb-rows tr[data-level=\"partly\"] td.unc').length"],
                ['probe' => 'row-tip', 'js' => "document.querySelector('#r-" . $first . " td.rh').title"],
                ['shot' => 'confirmed-found'],
                // The mark opened: the cell picked, its reason in the cell bar.
                ['click' => '#r-' . $first . ' td.unc'],
                ['probe' => 'mark-open', 'js' => "(w => [w.hidden, w.textContent.trim(), w.getClientRects().length > 0])(document.getElementById('wb-why'))"],
                ['shot' => 'confirmed-mark'],
                ['click' => '.wb-filters [data-view="partly"]'],
                ['probe' => 'shown-partly', 'js' => self::SHOWN],
                ['probe' => 'partly-acts', 'js' => "[...document.querySelectorAll('#wb-rows tr[data-level=\"partly\"]')].filter(r => r.getClientRects().length).map(r => [...r.querySelectorAll('.ra button')].map(b => b.getAttribute('aria-label')).join(','))"],
                ['shot' => 'confirmed-partly'],
                ['click' => '#wb-export [data-menu]'],
                ['probe' => 'export-choice', 'js' => "[...document.querySelectorAll('#export-menu [data-export-which] label')].filter(l => l.getClientRects().length).map(l => [l.textContent.replace(/\\s+/g, ' ').trim(), l.querySelector('input').checked])"],
                ['probe' => 'export-in-window', 'js' => "(r => r.left >= 0 && r.right <= document.documentElement.clientWidth)(document.getElementById('export-menu').getBoundingClientRect())"],
                ['shot' => 'confirmed-export'],
                ['key' => 'Escape'],
                // Confirm: the person vouches for the row. One click, the row confirmed in place.
                ['click' => '#r-' . $first . ' .ra button[aria-label="Confirm"]'],
                ['wait' => "!document.querySelector('.htmx-request') && document.getElementById('r-" . $first . "').getAttribute('data-level') !== 'partly'"],
                ['pause' => 300],
                ['probe' => 'after-confirm', 'js' => "[" . self::TOOLBAR . ", " . self::VIEWS . ", document.querySelectorAll('#r-" . $first . " td.unc').length]"],
                ['probe' => 'navigations', 'js' => "window.__sjMark === 1 ? performance.getEntriesByType('navigation').length : 0"],
                ['probe' => 'scroll', 'js' => 'document.documentElement.scrollWidth - document.documentElement.clientWidth'],
                ['copy' => 'copy'],
            ]];
        }

        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o);
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);
        $reason = 'Posted date not confirmed: read as "a month ago" on Google Jobs';
        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $this->assertSame('12 rows · 9 confirmed', $p["toolbar-$w"], $at);
            $this->assertStringContainsString('12 rows, 9 confirmed, 6 complete', $p["run-block-$w"], 'the run says it the same way' . $at);
            $this->assertSame(['Found · 12', 'Confirmed · 9', 'Partly confirmed · 3', 'Cut · 2'], $p["views-$w"], 'the rows not confirmed are found rows' . $at);
            $this->assertSame([12, 3], [$p["shown-found-$w"], $p["marked-cells-$w"]], 'each marked on its cell' . $at);
            $this->assertSame('Partly confirmed. ' . $reason, $p["row-tip-$w"], $at);
            $this->assertSame([false, $reason, true], $p["mark-open-$w"], 'the cell picked: its reason, in plain words' . $at);
            $this->assertSame(3, $p["shown-partly-$w"], $at);
            $this->assertSame(array_fill(0, 3, 'Note about this row,Confirm,Cut'), $p["partly-acts-$w"], $at);
            $this->assertSame([['Confirmed rows 9', true], ['All rows 12', false]], $p["export-choice-$w"], 'the confirmed rows first' . $at);
            $this->assertTrue($p["export-in-window-$w"], $at);
            $this->assertSame(['12 rows · 10 confirmed', ['Found · 12', 'Confirmed · 10', 'Partly confirmed · 2', 'Cut · 2'], 0], $p["after-confirm-$w"], 'confirmed in place' . $at);
            $this->assertSame([1, 0, []], [$p["navigations-$w"], $p["scroll-$w"], $p["copy-$w"]], $at);
        }
    }

    /** At a phone's width the command center opens first: the table, as a person taps to it. @return list<array<string, mixed>> */
    private static function table(int $w): array
    {
        return $w < 881 ? [['js' => "document.getElementById('workbook').classList.contains('cc-table-view') || document.querySelector('[data-cc-table]').click()"], ['pause' => 200]] : [];
    }
}
