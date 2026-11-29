<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FileRowRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider};
use App\Test\Support\SearchStates;
use PHPUnit\Framework\Attributes\Group;

/**
 * The reason picker and the cell bar's Wrong value menu in a real headless browser: the workbook
 * page as the server renders it, with its own scripts, loaded from a temp dir. The requests the
 * page sends (htmx.ajax) are recorded instead of sent, and the server's answers (afterSettle)
 * are played by hand, so what is checked is what workbook.js does on clicks and keys.
 *
 * Cut selected's picker runs on the self-hosted router instead (BrowserFlows): its cut is the bulk form's own request.
 *
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class MarkPickerBrowserTest extends ScourjetHttpTestCase
{
    use BrowserFlows;

    private ?\App\Test\Support\TestServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    private const DRIVER = <<<'JS'
window.addEventListener('load', function () { setTimeout(function () {
  var out = { calls: [] }, rows = function () { return document.querySelectorAll('#wb-rows tr[data-row-id]'); };
  var settle = function () { document.body.dispatchEvent(new CustomEvent('htmx:afterSettle', { bubbles: true })); };
  htmx.ajax = function (m, u, o) { out.calls.push({ u: u, v: o.values }); return Promise.resolve(); };
  var steps = [
    // Each row's mark is in view with no hover and no row menu (spec item 22): Cut, or Restore on a cut row. No Keep.
    function () { out.marksShown = [].map.call(rows(), function (tr) { var ra = tr.querySelector('.ra');
        return ra && getComputedStyle(ra).opacity === '1' ? [].map.call(ra.querySelectorAll('button'), function (b) { return b.getAttribute('aria-label') + (b.hasAttribute('aria-pressed') ? ' pressed=' + b.getAttribute('aria-pressed') : ''); }) : null; });
      out.rowMenus = document.querySelectorAll('#wb-rows .ra-more').length; },
    function () { rows()[0].querySelector('.ra button[aria-label="Cut"]').click(); settle();
      var box = rows()[0].querySelector('.why-box');
      out.cutChips = box ? [].map.call(box.querySelectorAll('.why-c'), function (b) { return b.getAttribute('data-code'); }) : null;
      out.firstFocused = document.activeElement && document.activeElement.getAttribute('data-code');
      box.querySelector('[data-code="duplicate"]').click();
      out.cutBoxGone = !rows()[0].querySelector('.why-box');
      out.focusAfter = document.activeElement && document.activeElement.getAttribute('aria-label'); },
    // Restore (the cut row back, locked) asks nothing: no picker opens and nothing more is sent.
    function () { out.callsBeforeRestore = out.calls.length;
      rows()[1].querySelector('.ra button[aria-label="Restore"]').click(); settle();
      out.restoreAsked = !!document.querySelector('#wb-rows .why-box');
      out.callsAfterRestore = out.calls.length; },
    function () { rows()[2].querySelector('.ra button[aria-label="Cut"]').click(); settle();
      out.callsBeforeEsc = out.calls.length;
      rows()[2].querySelector('.why-box').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
      out.escBoxGone = !rows()[2].querySelector('.why-box');
      out.callsAfterEsc = out.calls.length; },
    function () { rows()[2].children[3].click();   // the row number, the Cut view's reason cell, name, then phone
      out.markShown = !document.getElementById('wb-mark').hidden;
      out.markName = document.getElementById('wb-mark').textContent.trim();
      out.moves = [].map.call(document.querySelectorAll('#wb-mark-menu [data-move-to]'), function (b) { return b.textContent; });
      document.querySelector('#wb-mark-menu [data-move-to]').click(); },
    function () { document.body.setAttribute('data-result', JSON.stringify(out)); }
  ];
  var i = 0; (function next() { if (i < steps.length) { try { steps[i++](); } catch (e) { out.error = String(e); } setTimeout(next, 50); } })();
}, 50); });
JS;

    public function test_the_picker_posts_the_chosen_reason_and_the_cell_bar_moves_a_value(): void
    {
        $chrome = null;
        foreach (getenv('SJ_SKIP_BROWSER') ? [] : ['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser'] as $bin) {
            $path = trim((string) shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null'));
            if ($path !== '' && !str_starts_with($path, '/snap/')) { $chrome = $path; break; }
        }
        if ($chrome === null) {
            $this->markTestSkipped('no Chrome or Chromium to run the workbook in');
        }
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($svc);
        $id = $svc->createCustomDataset(WorkspaceContext::default(), 'Shops in town', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'phone'], ['name' => 'notes', 'type' => 'string'],
        ])->id;
        $ids = [];
        foreach ([['Shop A', '+212522000001', 'pending'], ['Shop B', '+212522000002', 'cut'], ['Shop C', 'closed on mondays', 'pending']] as [$name, $phone, $state]) {
            $ids[] = $rid = RunService::newRowId();
            (new FileRowRepository($this->tmpDir . '/rows'))->save(new DatasetRow($rid, $id, 1, ['name' => $name, 'phone' => $phone],
                ['host' => 'shops.example', 'url' => 'https://shops.example/list'], [], 80, $state, null, $rid));
        }
        $html = $this->get('/datasets/' . $id)->assertOk()->getBody();

        $dir = $this->tmpDir . '/page';
        mkdir($dir . '/js', 0777, true);
        mkdir($dir . '/css', 0777, true);
        $static = dirname(__DIR__, 2) . '/app/Static';
        foreach (glob($static . '/js/*.js') ?: [] as $f) { copy($f, $dir . '/js/' . basename($f)); }
        copy($static . '/css/sj.css', $dir . '/css/sj.css');
        $html = (string) preg_replace('#(src|href)="/(js|css)/([^"?]+)(\?[^"]*)?"#', '$1="$2/$3"', $html);
        $html = str_ireplace('</body>', '<script>' . self::DRIVER . '</script></body>', $html);
        file_put_contents($dir . '/index.html', $html);

        $dom = (string) shell_exec('timeout 60 ' . escapeshellarg($chrome) . ' --headless=new --no-sandbox --disable-gpu --allow-file-access-from-files'
            . ' --disable-background-networking --no-first-run --disable-extensions --user-data-dir=' . escapeshellarg($dir . '/profile')
            . ' --window-size=1280,900'   // a desktop: on a phone the command center is the screen and the table waits behind "Table"
            . ' --virtual-time-budget=10000 --dump-dom ' . escapeshellarg('file://' . $dir . '/index.html') . ' 2>/dev/null');
        $this->assertMatchesRegularExpression('#<body[^>]*data-result="([^"]*)"#', $dom, 'the driver ran');
        preg_match('#<body[^>]*data-result="([^"]*)"#', $dom, $m);
        $out = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? ''));

        $n = 'Note about this row pressed=false';
        $this->assertSame([[$n, 'Cut pressed=false'], [$n, 'Restore'], [$n, 'Cut pressed=false']], $out['marksShown'], 'its ✎, then Cut on a row, Restore on a cut row, no Keep, no hover needed');
        $this->assertSame(0, $out['rowMenus'], 'no row menu');

        // A cut asks why with its five reasons, the first focused; a chip saves the reason at once.
        $this->assertSame(['wrong_entity', 'not_entity', 'outside_area', 'duplicate', 'other'], $out['cutChips']);
        $this->assertSame('wrong_entity', $out['firstFocused']);
        $this->assertSame(['u' => '/datasets/' . $id . '/rows/mark', 'v' => ['ids[]' => $ids[0], 'mark' => 'cut',
            'reasons[' . $ids[0] . ']' => '', 'codes[' . $ids[0] . ']' => 'duplicate']], $out['calls'][0]);
        $this->assertTrue($out['cutBoxGone']);
        $this->assertSame('Cut', $out['focusAfter'], 'focus goes back to the button that opened the picker');

        // Restore opens no picker; Esc skips a cut's picker without saving anything.
        $this->assertFalse($out['restoreAsked']);
        $this->assertSame($out['callsBeforeRestore'], $out['callsAfterRestore']);
        $this->assertTrue($out['escBoxGone']);
        $this->assertSame($out['callsBeforeEsc'], $out['callsAfterEsc']);

        // The cell bar offers moving a phone column's text to the empty text column, and posts it.
        $this->assertTrue($out['markShown']);
        $this->assertSame('Wrong value', $out['markName'], 'it marks one cell (spec item 22)');
        $this->assertSame(['Move to Notes'], $out['moves']);
        $last = end($out['calls']);
        $this->assertSame('/datasets/' . $id . '/cells/mark', $last['u']);
        $this->assertSame(['row' => $ids[2], 'column' => 'phone', 'code' => 'wrong_column', 'move_to' => 'notes'], $last['v']);
    }

    /** Records every /rows/mark request the page sends: its ids, mark, shared reason and code. */
    private const RECORD = <<<'JS'
(() => {
  window.__sent = [];
  const open = XMLHttpRequest.prototype.open, send = XMLHttpRequest.prototype.send;
  XMLHttpRequest.prototype.open = function (m, u) { this.__sjUrl = String(u); return open.apply(this, arguments); };
  XMLHttpRequest.prototype.send = function (b) {
    if (/\/rows\/mark$/.test((this.__sjUrl || '').split('?')[0])) {
      const q = new URLSearchParams(b || '');
      window.__sent.push({ ids: q.getAll('ids[]').sort(), mark: q.get('mark'), reason: q.get('reason'), code: q.get('code'),
        perRow: [...q.keys()].filter(k => /^(reasons|codes)\[/.test(k)) });
    }
    return send.apply(this, arguments);
  };
  return true;
})()
JS;

    /** Ticks the first $n rows in view: their ids, in the grid's order (kept in window.__picked). */
    private const PICK = "(n => { const t = [...document.querySelectorAll('#wb-rows tr[data-row-id]:not([hidden])')].slice(0, n); t.forEach(tr => tr.querySelector('.pick').click()); window.__picked = t.map(tr => tr.getAttribute('data-row-id')); return window.__picked; })";

    /** The open bulk picker as a person meets it: what it says and offers, where it sits, and the rows it asks about. */
    private const ASKED = <<<'JS'
(() => {
  const box = document.querySelector('#wb-bulk .why-box'), bar = document.getElementById('wb-bulk').getBoundingClientRect();
  const r = box.getBoundingClientRect(), a = document.activeElement;
  const mine = (x, y) => { const e = document.elementFromPoint(x, y); return box.contains(e) || (e ? e.tagName + '.' + e.className : null); };
  return { role: box.getAttribute('role'), label: box.getAttribute('aria-label'), head: box.querySelector('.why-h').textContent,
    chips: [...box.querySelectorAll('.why-c')].map(c => c.getAttribute('data-code')), focused: a && box.contains(a) ? a.getAttribute('data-code') : null,
    note: box.querySelector('.why-in').getAttribute('aria-label'),
    inWindow: r.left >= 0 && r.top >= 0 && r.right <= innerWidth && r.bottom <= innerHeight && r.width > 0,
    corners: [mine(r.left + 8, r.top + 8), mine(r.right - 8, r.top + 8), mine(r.left + 8, r.bottom - 8), mine(r.right - 8, r.bottom - 8)],
    gap: Math.round(r.top >= bar.bottom ? r.top - bar.bottom : bar.top - r.bottom), right: Math.round(bar.right - r.right),
    rowsInView: window.__picked.map(id => { const tr = document.getElementById('r-' + id); return tr.classList.contains('cut') && tr.getClientRects().length > 0; }) };
})()
JS;

    /** A picker's look, as computed: the box, its heading, a chip and the note. */
    private const LOOK = "(b => { const c = getComputedStyle(b), h = getComputedStyle(b.querySelector('.why-h')), k = getComputedStyle(b.querySelector('.why-c')), i = getComputedStyle(b.querySelector('.why-in'));"
        . " return [c.width, c.backgroundColor, c.borderTopWidth, c.borderTopColor, c.borderRadius, c.boxShadow, c.padding, h.fontSize, h.fontWeight, h.color, k.fontSize, k.fontWeight, k.borderRadius, k.backgroundColor, k.minHeight, k.paddingLeft, i.fontSize, i.borderTopWidth]; })";

    /** After a question: the requests so far, whether Cut selected has the focus back, and the asked rows out of Found's view. */
    private const AFTER = "({ sent: window.__sent, focusBack: document.activeElement === document.querySelector('#wb-bulk button[value=\"cut\"]'), off: document.querySelector('#wb-bulk button[value=\"cut\"]').getAttribute('aria-disabled'),"
        . " open: !!document.querySelector('.why-box'), gone: window.__picked.map(id => document.getElementById('r-' + id).getClientRects().length === 0) })";

    /**
     * Cut selected asks why as a row's Cut does, in a real headless Chrome against the self-hosted router at 1440 and 390 px (the
     * phone in its table view): once the cut of two rows is saved, the same picker (its chips, note, keys and look) opens under the
     * bulk bar, inside the window, its first chip focused, its rows in view until it is answered. A chip saves its code and the note
     * for both rows (one shared reason and code); Esc saves nothing more; a note and Enter save the note alone, the bar's form not
     * sent again. Each time the focus is back on Cut selected, off now that no row is picked (aria-disabled, so it keeps the
     * focus) and sending nothing. Restore selected asks nothing.
     */
    public function test_cut_selected_asks_why_as_a_rows_cut_does(): void
    {
        $this->chromeOrSkip();
        $storage = $this->tmpDir . '/flows';
        mkdir($storage);
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = RunServiceFactory::fileBacked($storage, null, $exec, $dispatcher);
        (new \App\Lib\Settings\SettingsStore($storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $flows = [];
        $ids = [];
        foreach ([[1440, 900], [390, 844]] as $wh) {
            $ids[$wh[0]] = $id = SearchStates::done($svc, $storage, 10, 3);
            $flows[] = ['name' => 'bulk-why', 'path' => '/datasets/' . $id, 'widths' => [$wh], 'steps' => [
                ...($wh[0] < 881 ? [['click' => '[data-cc-table]'], ['wait' => "!!document.querySelector('.cc-table-view')"]] : []),
                ['js' => self::RECORD],
                ['click' => '[data-select-mode]'],
                // Two rows cut: asked why under the bar, then a note and a chip answer for both.
                ['probe' => 'chip-ids', 'js' => self::PICK . '(2)'],
                ['click' => '#wb-bulk button[value="cut"]'],
                ['wait' => "!!document.querySelector('#wb-bulk .why-box') && !document.querySelector('.htmx-request')"],
                ['probe' => 'asked', 'js' => self::ASKED],
                ['probe' => 'bulk-look', 'js' => self::LOOK . "(document.querySelector('#wb-bulk .why-box'))"],
                ['axe' => 'axe-bulk', 'rules' => ['button-name', 'label', 'aria-allowed-attr', 'aria-valid-attr-value', 'nested-interactive', 'duplicate-id']],
                ['shot' => 'bulk-why'],
                ['focus' => '#wb-bulk .why-in'],
                ['type' => 'Closed for good'],
                ['click' => '#wb-bulk .why-c[data-code="outside_area"]'],
                ['wait' => "!document.querySelector('#wb-bulk .why-box') && !document.querySelector('.htmx-request')"],
                ['pause' => 300],
                ['probe' => 'after-chip', 'js' => self::AFTER],
                // Nothing picked now: Cut selected is off and sends nothing.
                ['click' => '#wb-bulk button[value="cut"]'],
                ['probe' => 'off-click', 'js' => "[window.__sent.length, !!document.querySelector('.why-box')]"],
                // Two more cut, and the question skipped with Esc.
                ['probe' => 'esc-ids', 'js' => self::PICK . '(2)'],
                ['click' => '#wb-bulk button[value="cut"]'],
                ['wait' => "!!document.querySelector('#wb-bulk .why-box') && !document.querySelector('.htmx-request')"],
                ['probe' => 'esc-asked', 'js' => "[window.__sent.length, document.activeElement && document.activeElement.getAttribute('data-code'), document.querySelector('#wb-bulk .why-box').getAttribute('aria-label')]"],
                ['key' => 'Escape'],
                ['wait' => "!document.querySelector('#wb-bulk .why-box')"],
                ['pause' => 300],
                ['probe' => 'after-esc', 'js' => self::AFTER],
                // Restore selected, on the Cut view, asks nothing: the second row Esc left is put back.
                ['click' => '.wb-filters [data-view="cut"]'],
                ['js' => "document.querySelector('#r-' + window.__picked[1] + ' .pick').click()"],
                ['click' => '#wb-bulk button[value="restore"]'],
                ['pause' => 300],
                ['probe' => 'after-restore', 'js' => "[window.__sent.length, window.__sent[window.__sent.length - 1].mark, window.__sent[window.__sent.length - 1].ids, !!document.querySelector('.why-box')]"],
                // One row cut (the restored one), answered with a note and Enter: the note inside the bar's form submits nothing.
                ['click' => '.wb-filters [data-view="found"]'],
                ['probe' => 'enter-ids', 'js' => self::PICK . '(1)'],
                ['click' => '#wb-bulk button[value="cut"]'],
                ['wait' => "!!document.querySelector('#wb-bulk .why-box') && !document.querySelector('.htmx-request')"],
                ['probe' => 'enter-head', 'js' => "document.querySelector('#wb-bulk .why-h').textContent"],
                ['focus' => '#wb-bulk .why-in'],
                ['type' => 'Gone'],
                ['key' => 'Enter'],
                ['wait' => "!document.querySelector('#wb-bulk .why-box') && !document.querySelector('.htmx-request')"],
                ['pause' => 300],
                ['probe' => 'after-enter', 'js' => self::AFTER],
                // A row's own Cut (the last row in Found): the picker it opens looks the same.
                ['js' => "[...document.querySelectorAll('#wb-rows tr[data-row-id]:not([hidden])')].pop().querySelector('.ra button[aria-label=\"Cut\"]').click()"],
                ['wait' => "!!document.querySelector('#wb-rows .why-box')"],
                ['probe' => 'row-look', 'js' => self::LOOK . "(document.querySelector('#wb-rows .why-box'))"],
                ['key' => 'Escape'],
                ['probe' => 'scroll', 'js' => 'document.documentElement.scrollWidth - document.documentElement.clientWidth'],
            ]];
        }
        $this->server = $this->serveApp($storage);
        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);

        foreach ([1440, 390] as $w) {
            $at = ' at ' . $w . ': ' . $o;
            [$a, $b] = $p["chip-ids-$w"];
            [$c, $d] = $p["esc-ids-$w"];   // $d is the one Restore selected puts back
            $ab = [$a, $b]; sort($ab);
            $cd = [$c, $d]; sort($cd);
            $asked = $p["asked-$w"];
            // The row picker's chips, note and keys, named for the rows it asks about, the first chip focused.
            $this->assertSame(['group', 'Why cut these 2 rows?', 'Why cut these 2 rows? (optional)'], [$asked['role'], $asked['label'], $asked['head']], $at);
            $this->assertSame(['wrong_entity', 'not_entity', 'outside_area', 'duplicate', 'other'], $asked['chips'], $at);
            $this->assertSame(['wrong_entity', 'Note (optional)'], [$asked['focused'], $asked['note']], $at);
            // Under the bar, at its right edge, wholly in the window and on top.
            $this->assertTrue($asked['inWindow'], 'never off-screen' . $at);
            $this->assertSame([true, true, true, true], $asked['corners'], 'nothing covers or clips it' . $at);
            $this->assertGreaterThanOrEqual(0, $asked['gap'], $at);
            $this->assertLessThanOrEqual(12, $asked['gap'], 'next to the bar' . $at);
            $this->assertSame(0, $asked['right'], $at);
            $this->assertSame([true, true], $asked['rowsInView'], 'the rows it asks about stay in view, struck through' . $at);
            $this->assertSame([], $p["axe-bulk-$w"], 'names, labels and ARIA with the picker open' . $at);
            $this->assertSame($p["row-look-$w"], $p["bulk-look-$w"], "a row's picker and Cut selected's look the same" . $at);

            // The cut, then one reason and code for both: the chip's code, the note as the reason, no per-row ones.
            $after = $p["after-chip-$w"];
            $this->assertSame([
                ['ids' => $ab, 'mark' => 'cut', 'reason' => null, 'code' => null, 'perRow' => []],
                ['ids' => $ab, 'mark' => 'cut', 'reason' => 'Closed for good', 'code' => 'outside_area', 'perRow' => []],
            ], $after['sent'], $at);
            $this->assertSame([true, 'true', false, [true, true]], [$after['focusBack'], $after['off'], $after['open'], $after['gone']], 'focus back on Cut selected, off, the rows gone from Found' . $at);
            $this->assertSame([2, false], $p["off-click-$w"], 'nothing picked: Cut selected sends nothing' . $at);

            // Esc: asked, then nothing more sent; the rows stay cut, the focus back on Cut selected.
            $this->assertSame([3, 'wrong_entity', 'Why cut these 2 rows?'], $p["esc-asked-$w"], $at);
            $esc = $p["after-esc-$w"];
            $this->assertCount(3, $esc['sent'], $at);
            $this->assertSame(['ids' => $cd, 'mark' => 'cut', 'reason' => null, 'code' => null, 'perRow' => []], $esc['sent'][2], $at);
            $this->assertSame([true, 'true', false, [true, true]], [$esc['focusBack'], $esc['off'], $esc['open'], $esc['gone']], $at);
            $this->assertSame([4, 'restore', [$d], false], $p["after-restore-$w"], 'Restore selected asks nothing' . $at);
            $this->assertSame([[$d], 'Why cut it? (optional)'], [$p["enter-ids-$w"], $p["enter-head-$w"]], $at);
            $enter = $p["after-enter-$w"];
            $this->assertSame([
                ['ids' => [$d], 'mark' => 'cut', 'reason' => null, 'code' => null, 'perRow' => []],
                ['ids' => [$d], 'mark' => 'cut', 'reason' => 'Gone', 'code' => null, 'perRow' => []],
            ], array_slice($enter['sent'], 4), 'the same page: the note saved, the form not sent again' . $at);
            $this->assertSame([true, false], [$enter['focusBack'], $enter['open']], $at);
            $this->assertSame(0, $p["scroll-$w"], 'no sideways scroll' . $at);

            // Stored: the chip's code and the note on both rows it answered for; no reason on the row Esc left; the note Enter saved.
            $rows = [];
            foreach ($svc->rows($ids[$w], ['includeCut' => true]) as $r) { $rows[$r->id] = $r; }
            $this->assertSame(['cut', 'outside_area', 'Closed for good'], [$rows[$a]->reviewState, $rows[$a]->reviewCode, $rows[$a]->reviewReason], $at);
            $this->assertSame(['cut', 'outside_area', 'Closed for good'], [$rows[$b]->reviewState, $rows[$b]->reviewCode, $rows[$b]->reviewReason], $at);
            $this->assertSame(['cut', '', ''], [$rows[$c]->reviewState, (string) $rows[$c]->reviewCode, (string) $rows[$c]->reviewReason], $at);
            $this->assertSame(['cut', 'other', 'Gone'], [$rows[$d]->reviewState, $rows[$d]->reviewCode, $rows[$d]->reviewReason], 'restored, then cut again: a note alone is filed as Other' . $at);
        }
    }
}
