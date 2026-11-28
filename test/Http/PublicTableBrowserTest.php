<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RunServiceFactory, RunServiceProvider};
use PHPUnit\Framework\Attributes\Group;

/**
 * A share link's page in a real headless Chrome as the server renders it (public-table.js): 50 rows at first and "Show
 * more" for 50 more, a filter on every word typed (in any cell), sort by a column (amounts as numbers, days as days, empty cells last; again for the
 * other way), the header's aria-sort, and at a phone's width the table scrolls inside its box while the page never does.
 *
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class PublicTableBrowserTest extends ScourjetHttpTestCase
{
    use BrowserPage;

    private const DRIVER = <<<'JS'
var out = {}, $ = function (s) { return document.querySelector(s); };
var shown = function () { return [].filter.call(document.querySelectorAll('#pt-body tr'), function (r) { return r.getClientRects().length > 0; }); };
var first = function (col) { return shown().slice(0, 3).map(function (r) { return r.cells[col].textContent.trim(); }); };
var steps = [
  function () { out.atFirst = shown().length; out.countAtFirst = $('[data-pt-count]').textContent; out.moreAtFirst = !$('[data-pt-more]').hidden;
    $('[data-pt-more]').click(); out.afterMore = shown().length; $('[data-pt-more]').click(); out.afterAll = shown().length;
    out.moreAfterAll = !$('[data-pt-more]').hidden; out.countAfterAll = $('[data-pt-count]').textContent; },
  function () { var f = $('[data-pt-filter]'); f.value = 'lisbon  BAKERY'; f.dispatchEvent(new Event('input', { bubbles: true })); },
  function () { out.filtered = shown().map(function (r) { return r.cells[0].textContent.trim(); }); out.countFiltered = $('[data-pt-count]').textContent;
    var f = $('[data-pt-filter]'); f.value = 'zzz'; f.dispatchEvent(new Event('input', { bubbles: true })); },
  function () { out.none = shown().length; out.countNone = $('[data-pt-count]').textContent;
    var f = $('[data-pt-filter]'); f.value = ''; f.dispatchEvent(new Event('input', { bubbles: true })); },
  function () { out.backTo = shown().length;
    $('[data-pt-sort="2"]').click(); out.priceUp = first(2); out.sortUp = $('thead th:nth-child(3)').getAttribute('aria-sort');
    $('[data-pt-sort="2"]').click(); out.priceDown = first(2); out.sortDown = $('thead th:nth-child(3)').getAttribute('aria-sort');
    out.otherSort = $('thead th:nth-child(1)').getAttribute('aria-sort');
    var all = [].map.call(document.querySelectorAll('#pt-body tr'), function (r) { return r.cells[2].textContent.trim(); });
    out.emptyLast = all[all.length - 1] === '';
    out.page = document.documentElement.scrollWidth - document.documentElement.clientWidth;
    var box = $('.pt-box'); out.boxScrolls = box.scrollWidth > box.clientWidth; out.dbg = [innerWidth, box.scrollWidth, box.clientWidth, getComputedStyle(document.body).fontFamily];
    out.headSticky = getComputedStyle($('.pt-table thead th')).position;
    $('[data-pt-sort="5"]').click(); out.daysUp = first(5); },
  function () { document.body.setAttribute('data-result', JSON.stringify(out)); }
];
var i = 0; (function next() { if (i < steps.length) { try { steps[i++](); } catch (e) { out.error = String(e && e.stack || e); document.body.setAttribute('data-result', JSON.stringify(out)); return; } setTimeout(next, 300); } })();
JS;

    public function test_the_table_shows_50_rows_then_more_filters_sorts_and_scrolls_inside_its_box(): void
    {
        $svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($svc);
        $ds = $svc->createCustomDataset(new WorkspaceContext('default', 'cloud'), 'Bakeries with prices',
            [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'description', 'type' => 'string'], ['name' => 'price', 'type' => 'price'], ['name' => 'city', 'type' => 'string'], ['name' => 'website', 'type' => 'url'], ['name' => 'held_on', 'type' => 'date']],
            ['entity_type' => 'bakery']);
        $rows = new FileRowRepository($this->tmpDir . '/rows');
        for ($i = 1; $i <= 120; $i++) {
            $price = $i === 7 ? '' : '$' . number_format(($i * 37) % 1000 + 5) . '.00';
            $rows->save(new DatasetRow(sprintf('r%04d', $i), $ds->id, 1,
                ['name' => 'Bakery ' . $i, 'description' => str_repeat('A long description of the bakery and its bread. ', 3), 'price' => $price, 'city' => $i % 10 === 0 ? 'Lisbon' : 'Porto', 'website' => 'https://bakery-' . $i . '.example/bread-and-cakes',
                    // Days as pages write them, two ways: they sort as days, whichever way each is written.
                    'held_on' => $i % 3 === 0 ? sprintf('2027-03-%02d', $i % 28 + 1) : ($i % 28 + 1) . ' March 2027'],
                ['host' => 'guide.example', 'url' => 'https://guide.example/' . $i], [], 80, 'pending', null, sprintf('r%04d', $i)));
        }
        $made = $this->post('/datasets/' . $ds->id . '/share')->assertOk()->getBody();
        $this->assertSame(1, preg_match('#/s/([A-Za-z0-9_-]{22})"#', $made, $m));
        $html = $this->get('/s/' . $m[1])->assertOk()->getBody();

        $out = $this->runInBrowser($html, '', self::DRIVER, 20000, [], '390,844');

        $this->assertSame(50, $out['atFirst']);
        $this->assertSame('Showing 50 of 120 rows', $out['countAtFirst']);
        $this->assertTrue($out['moreAtFirst']);
        $this->assertSame(100, $out['afterMore']);
        $this->assertSame(120, $out['afterAll']);
        $this->assertFalse($out['moreAfterAll'], 'every row shows: no Show more');
        $this->assertSame('120 rows', $out['countAfterAll']);
        // Every word typed, in any cell, whatever its case: "Lisbon" in the city, "Bakery" in the name.
        $this->assertSame(array_map(static fn(int $i): string => 'Bakery ' . $i, range(10, 120, 10)), $out['filtered']);
        $this->assertSame('12 of 120 rows match', $out['countFiltered']);
        $this->assertSame(0, $out['none']);
        $this->assertSame('0 of 120 rows match', $out['countNone']);
        $this->assertSame(50, $out['backTo'], 'clearing the filter shows the first 50 again');
        $this->assertSame(['$38.00', '$39.00', '$40.00'], $out['priceUp'], 'amounts sort as numbers');
        $this->assertSame('ascending', $out['sortUp']);
        $this->assertSame(['$1,004.00', '$1,003.00', '$1,002.00'], $out['priceDown'], 'again: the other way');
        $this->assertSame('descending', $out['sortDown']);
        $this->assertSame('none', $out['otherSort']);
        $this->assertSame(['1 March 2027', '1 March 2027', '2027-03-01'], $out['daysUp'], 'days sort as days, whichever way they are written');
        $this->assertTrue($out['emptyLast'], 'an empty cell sorts last');
        $this->assertSame(0, $out['page'], 'the page never scrolls sideways');
        $this->assertTrue($out['boxScrolls'], 'the table scrolls inside its box: ' . json_encode($out['dbg']));
        $this->assertSame('sticky', $out['headSticky']);
    }
}
