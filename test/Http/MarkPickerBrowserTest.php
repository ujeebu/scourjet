<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FileRowRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider};
use PHPUnit\Framework\Attributes\Group;

/**
 * The reason picker and the cell bar's Wrong value menu in a real headless browser: the workbook
 * page as the server renders it, with its own scripts, loaded from a temp dir. The requests the
 * page sends (htmx.ajax) are recorded instead of sent, and the server's answers (afterSettle)
 * are played by hand, so what is checked is what workbook.js does on clicks and keys.
 *
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class MarkPickerBrowserTest extends ScourjetHttpTestCase
{
    private const DRIVER = <<<'JS'
window.addEventListener('load', function () { setTimeout(function () {
  var out = { calls: [] }, rows = function () { return document.querySelectorAll('#wb-rows tr[data-row-id]'); };
  var settle = function () { document.body.dispatchEvent(new CustomEvent('htmx:afterSettle', { bubbles: true })); };
  htmx.ajax = function (m, u, o) { out.calls.push({ u: u, v: o.values }); return Promise.resolve(); };
  var steps = [
    // Keep and Cut are in every row with no hover and no row menu (spec item 22).
    function () { out.marksShown = [].map.call(rows(), function (tr) { var ra = tr.querySelector('.ra');
        return !!ra && getComputedStyle(ra).opacity === '1' && !!ra.querySelector('[aria-label="Keep"][aria-pressed]') && !!ra.querySelector('[aria-label="Cut"][aria-pressed]'); });
      out.rowMenus = document.querySelectorAll('#wb-rows .ra-more').length; },
    function () { rows()[0].querySelector('.ra button[aria-label="Cut"]').click(); settle();
      var box = rows()[0].querySelector('.why-box');
      out.cutChips = box ? [].map.call(box.querySelectorAll('.why-c'), function (b) { return b.getAttribute('data-code'); }) : null;
      out.firstFocused = document.activeElement && document.activeElement.getAttribute('data-code');
      box.querySelector('[data-code="duplicate"]').click();
      out.cutBoxGone = !rows()[0].querySelector('.why-box');
      out.focusAfter = document.activeElement && document.activeElement.getAttribute('aria-label'); },
    function () { rows()[1].querySelector('.ra button[aria-label="Keep"]').click(); settle();
      out.keepChips = [].map.call(rows()[1].querySelectorAll('.why-c'), function (b) { return b.getAttribute('data-code'); });
      out.callsBeforeEsc = out.calls.length;
      rows()[1].querySelector('.why-box').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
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
        foreach ([['Shop A', '+212522000001'], ['Shop B', '+212522000002'], ['Shop C', 'closed on mondays']] as [$name, $phone]) {
            $ids[] = $rid = RunService::newRowId();
            (new FileRowRepository($this->tmpDir . '/rows'))->save(new DatasetRow($rid, $id, 1, ['name' => $name, 'phone' => $phone],
                ['host' => 'shops.example', 'url' => 'https://shops.example/list'], [], 80, 'pending', null, $rid));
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

        $this->assertSame([true, true, true], $out['marksShown'], 'Keep and Cut on every row, no hover needed');
        $this->assertSame(0, $out['rowMenus'], 'no row menu');

        // A cut asks why with its five reasons, the first focused; a chip saves the reason at once.
        $this->assertSame(['wrong_entity', 'not_entity', 'outside_area', 'duplicate', 'other'], $out['cutChips']);
        $this->assertSame('wrong_entity', $out['firstFocused']);
        $this->assertSame(['u' => '/datasets/' . $id . '/rows/mark', 'v' => ['ids[]' => $ids[0], 'mark' => 'cut',
            'reasons[' . $ids[0] . ']' => '', 'codes[' . $ids[0] . ']' => 'duplicate']], $out['calls'][0]);
        $this->assertTrue($out['cutBoxGone']);
        $this->assertSame('Cut', $out['focusAfter'], 'focus goes back to the button that opened the picker');

        // A keep offers Verified; Esc skips without saving anything.
        $this->assertSame(['verified'], $out['keepChips']);
        $this->assertSame($out['callsBeforeEsc'], $out['callsAfterEsc']);

        // The cell bar offers moving a phone column's text to the empty text column, and posts it.
        $this->assertTrue($out['markShown']);
        $this->assertSame('Wrong value', $out['markName'], 'it marks one cell (spec item 22)');
        $this->assertSame(['Move to Notes'], $out['moves']);
        $last = end($out['calls']);
        $this->assertSame('/datasets/' . $id . '/cells/mark', $last['u']);
        $this->assertSame(['row' => $ids[2], 'column' => 'phone', 'code' => 'wrong_column', 'move_to' => 'notes'], $last['v']);
    }
}
