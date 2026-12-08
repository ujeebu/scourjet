<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FileRowRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider};
use PHPUnit\Framework\Attributes\Group;

/**
 * Cut and Restore work on rows the stream brings while a search runs (operator 2026-11-29: "while search is running I tried to
 * cut a few rows from a search.. the row cut button is not working"): a row the stream adds, or one it replaces in place, is
 * built by workbook.js, and its buttons post only once htmx has processed it. The buttons are the server's (_grid_row): the
 * row's ✎ first, then Cut, Restore on a cut row (mark=restore), Confirm and Cut on a partly confirmed row (Confirm: mark=restore,
 * the person vouching for it), and never Keep. The ✎ of a
 * row the stream added opens its note box, whose Enter posts to the steering path with the row. In a real headless browser: the page
 * as the server renders it, a fake EventSource fed the stream's own frames, and htmx's requests recorded (and cancelled) on
 * htmx:beforeRequest.
 *
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class StreamedRowMarkBrowserTest extends ScourjetHttpTestCase
{
    private const EARLY = <<<'JS'
window.__es = null;
window.EventSource = function (u) { window.__es = this; this.url = u; };
window.EventSource.prototype.close = function () {};
JS;

    private const DRIVER = <<<'JS'
window.addEventListener('load', function () { setTimeout(function () {
  var out = { posts: [] };
  document.body.addEventListener('htmx:beforeRequest', function (e) {
    out.posts.push(e.detail.requestConfig.path + ' ' + JSON.stringify(e.detail.requestConfig.parameters || {}));
    e.preventDefault();
  });
  try {
    window.sjWorkbook.connect();
    var frames = window.__FRAMES__;
    // The row already on the page, replaced in place by the stream (a value it gained), and a new row the stream adds.
    window.__es.onmessage({ data: JSON.stringify({ kind: 'row_updates', rows: [frames.updated], rev: 1 }) });
    window.__es.onmessage({ data: JSON.stringify({ kind: 'rows', rows: [frames.added, frames.cut, frames.check], rev: 1, count: 2 }) });
    var rows = document.querySelectorAll('#wb-rows tr[data-row-id]');
    out.rows = rows.length;
    out.marks = [].map.call(rows, function (tr) { return [].map.call(tr.querySelectorAll('.ra button'), function (b) { return b.getAttribute('aria-label'); }); });
    // Cut on the two rows that have only Cut, then Restore on the cut one.
    [].forEach.call(rows, function (tr, i) { var b = i < 2 && tr.querySelector('.ra button[aria-label="Cut"]'); if (b) b.click(); });
    rows[2].querySelector('.ra button[aria-label="Restore"]').click();
    // The ✎ of the row the stream added opens its note box; Enter posts the words with the row to the steering path.
    rows[1].querySelector('.ra [data-row-note]').click();
    var box = rows[1].querySelector('.note-box');
    out.noteBox = box && [box.querySelector('.why-h').textContent, document.activeElement === box.querySelector('.why-in')];
    box.querySelector('.why-in').value = 'More like this one';
    box.querySelector('.why-in').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
  } catch (e) { out.error = String(e && e.stack || e); }
  setTimeout(function () { document.body.setAttribute('data-result', JSON.stringify(out)); }, 200);
}, 50); });
JS;

    public function test_cut_posts_on_rows_the_stream_added_or_replaced(): void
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
        $id = $svc->createCustomDataset(WorkspaceContext::default(), 'Shops in town', [['name' => 'name', 'type' => 'string', 'required' => true]])->id;
        $repo = new FileRowRepository($this->tmpDir . '/rows');
        $first = RunService::newRowId();
        $repo->save(new DatasetRow($first, $id, 1, ['name' => 'Shop A'], ['host' => 'shops.example', 'url' => 'https://shops.example/list'], [], 80, 'pending', null, $first));
        $html = $this->get('/datasets/' . $id)->assertOk()->getBody();
        // The stream's own frames for the row on the page and for one that arrives after the page opened.
        $second = RunService::newRowId();
        $repo->save(new DatasetRow($second, $id, 1, ['name' => 'Shop B'], ['host' => 'shops.example', 'url' => 'https://shops.example/list'], [], 80, 'pending', null, $second));
        // A row cut as it came (an automatic cut), and one a check left unconfirmed (RowChecks: its address names several places).
        $cut = RunService::newRowId();
        $repo->save(new DatasetRow($cut, $id, 1, ['name' => 'Shop C'], ['host' => 'shops.example', 'url' => 'https://shops.example/list'], [], 80, 'cut', 'outside the area', $cut));
        $check = RunService::newRowId();
        $repo->save(new DatasetRow($check, $id, 1, ['name' => 'Shop D'], ['host' => 'shops.example', 'url' => 'https://shops.example/list'], [], 80, 'pending', null, $check,
            ['name' => [['value' => 'Shop D', 'host' => 'shops.example', 'url' => 'https://shops.example/list', 'flags' => [\App\Lib\Harvester\Entity\PlaceList::FLAG]]]]));
        // The stream's own row shape (SearchStream sends Workbook::gridRow of each row).
        $ds = $svc->getDataset($id);
        $cols = \App\Lib\Harvester\Service\Workbook::columns($ds);
        $byId = [];
        foreach ([$first, $second, $cut, $check] as $rid) { $byId[$rid] = \App\Lib\Harvester\Service\Workbook::gridRow($repo->find($rid), $cols); }
        $this->assertSame('partly', $byId[$check]['level'] ?? null, 'Shop D is partly confirmed: a check left it unconfirmed');
        $frames = ['updated' => $byId[$first], 'added' => $byId[$second], 'cut' => $byId[$cut], 'check' => $byId[$check]];

        $dir = $this->tmpDir . '/page';
        mkdir($dir . '/js', 0777, true);
        mkdir($dir . '/css', 0777, true);
        $static = dirname(__DIR__, 2) . '/app/Static';
        foreach (glob($static . '/js/*.js') ?: [] as $f) { copy($f, $dir . '/js/' . basename($f)); }
        copy($static . '/css/sj.css', $dir . '/css/sj.css');
        $html = (string) preg_replace('#(src|href)="/(js|css)/([^"?]+)(\?[^"]*)?"#', '$1="$2/$3"', $html);
        $html = (string) preg_replace('#<head([^>]*)>#i', '<head$1><script>' . self::EARLY . '</script>', $html, 1);
        $html = str_ireplace('</body>', '<script>window.__FRAMES__ = ' . json_encode($frames) . ';' . self::DRIVER . '</script></body>', $html);
        file_put_contents($dir . '/index.html', $html);

        $dom = (string) shell_exec('timeout 60 ' . escapeshellarg($chrome) . ' --headless=new --no-sandbox --disable-gpu --allow-file-access-from-files'
            . ' --disable-background-networking --no-first-run --disable-extensions --user-data-dir=' . escapeshellarg($dir . '/profile')
            . ' --window-size=1280,900 --virtual-time-budget=10000 --dump-dom ' . escapeshellarg('file://' . $dir . '/index.html') . ' 2>/dev/null');
        $this->assertMatchesRegularExpression('#<body[^>]*data-result="([^"]*)"#', $dom, 'the driver ran');
        preg_match('#<body[^>]*data-result="([^"]*)"#', $dom, $r);
        $out = json_decode(html_entity_decode($r[1], ENT_QUOTES), true);
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? ''));
        $this->assertSame(4, $out['rows'], 'the replaced row and the three added');
        $n = 'Note about this row';
        $this->assertSame([[$n, 'Cut'], [$n, 'Cut'], [$n, 'Restore'], [$n, 'Confirm', 'Cut']], $out['marks'], 'no Keep on a row the stream built; its ✎ first');
        $url = '/datasets/' . $id . '/rows/mark';
        $this->assertCount(4, $out['posts'], 'Cut posts on both rows, Restore on the cut one, then the note: ' . json_encode($out['posts']));
        $this->assertSame([$n, true], $out['noteBox'], 'the note box opens on a streamed row, its field focused');
        $this->assertSame('/datasets/' . $id . '/steer ' . json_encode(['row' => $second, 'guidance' => 'More like this one']), $out['posts'][3], 'the steering path, the row named');
        foreach ([[$first, 'cut'], [$second, 'cut'], [$cut, 'restore']] as $i => [$rid, $mark]) {
            $this->assertStringStartsWith($url . ' ', $out['posts'][$i]);
            $this->assertStringContainsString($rid, $out['posts'][$i]);
            $this->assertStringContainsString('"mark":"' . $mark . '"', $out['posts'][$i]);
        }
    }
}
