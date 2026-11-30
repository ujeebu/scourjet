<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion};
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The duplicates line (#wb-dupes, DuplicateCheck) in a real headless Chrome against the self-hosted router, at 1440 and
 * 390 px (the phone in its table view): after a pass found two rows of one clinic, "1 row may be a duplicate · Review" stands
 * under the marks line, above the table, drawn as the marks line is in its Undo state; Review opens Setup at Duplicates with
 * the pair, its heading in view and focused; Merge merges them, the grid loses the row and the line goes, the page never
 * loading again; Dismiss keeps them and the line goes. A search with no duplicates shows no line, and a running search's
 * line comes with the stream when its pass ends. No sideways scroll, no dash or exclamation mark.
 */
#[Group('browser')]
final class DuplicatesLineBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];
    private const SCROLL = 'document.documentElement.scrollWidth - document.documentElement.clientWidth';
    private const SETTLED = "!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')";
    private const LINE = "(e => e && !e.hidden && e.offsetParent ? e.textContent.replace(/\\s+/g, ' ').trim() : null)(document.getElementById('wb-dupes'))";
    private const ROWS = "document.querySelectorAll('#wb-rows tr[data-row-id]').length";
    /** The line and the marks line as drawn: what they share, and where the line stands. */
    private const STYLES = <<<'JS'
(() => {
  const pick = e => { const c = getComputedStyle(e); return { font: c.fontSize, lh: c.lineHeight, weight: c.fontWeight, color: c.color, bg: c.backgroundColor,
    border: c.borderBottomWidth + ' ' + c.borderBottomStyle + ' ' + c.borderBottomColor, pad: c.paddingTop + ' ' + c.paddingRight + ' ' + c.paddingBottom + ' ' + c.paddingLeft }; };
  const d = document.getElementById('wb-dupes'), m = document.getElementById('wb-marks'), a = d.querySelector('a'), g = document.getElementById('wb-gridbox');
  const rd = d.getBoundingClientRect(), rm = m.getBoundingClientRect(), rg = g.getBoundingClientRect(), ca = getComputedStyle(a);
  return { dupes: pick(d), marks: pick(m), review: { weight: ca.fontWeight, deco: ca.textDecorationLine, color: ca.color, size: ca.fontSize, h: Math.round(a.getBoundingClientRect().height) },
    underMarks: Math.abs(rd.top - rm.bottom) < 1.5, aboveGrid: rd.bottom <= rg.top + 0.5, height: Math.round(rd.height), width: Math.round(rd.width) - Math.round(rm.width),
    lines: d.querySelector('span').getClientRects().length };
})()
JS;
    /** The sheet as Review left it. */
    private const REVIEW = <<<'JS'
(() => {
  const sheet = document.getElementById('details'), pane = document.getElementById('details-pane'), h = pane.querySelector('#ss-duplicates .ssec-h');
  const tab = sheet.querySelector('[role="tab"][aria-selected="true"]'), rp = pane.getBoundingClientRect(), rh = h ? h.getBoundingClientRect() : null;
  const box = pane.querySelector('#dup-review');
  return { open: !sheet.hidden, tab: tab ? tab.textContent.trim() : null, headingInView: !!rh && rh.top >= rp.top - 0.5 && rh.bottom <= rp.bottom + 0.5,
    focus: document.activeElement === h, nav: (pane.querySelector('[data-snav][aria-current="true"]') || {}).textContent || null,
    says: box ? box.querySelector('.msg').textContent.trim() : null, pairs: box ? box.querySelectorAll('.dup-list li').length : 0,
    buttons: box ? [...box.querySelectorAll('button[type="submit"]')].map(b => b.textContent.trim()) : [] };
})()
JS;

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_dupes_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_dupes_');
    }

    public function test_the_line_says_the_duplicates_a_pass_found_review_opens_them_and_merge_or_dismiss_makes_it_go(): void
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
        $merged = [];
        foreach (self::WIDTHS as $wh) {
            $w = $wh[0];
            $phone = $w < 600 ? [['click' => '[data-cc-table]'], ['wait' => "!!document.querySelector('.cc-table-view')"]] : [];
            // A done search whose last pass found two rows of one clinic; the phone dismisses them, the desktop merges them.
            $merged[$w] = $id = $this->withPair($svc, $storage);
            $answer = $w < 600 ? 'dismiss' : 'merge';
            $flows[] = ['name' => 'line', 'path' => '/datasets/' . $id, 'widths' => [$wh], 'steps' => [
                ['js' => 'window.sjSamePage = true; true'],
                ...$phone,
                ['probe' => 'line', 'js' => self::LINE],
                ['probe' => 'styles', 'js' => self::STYLES],
                ['shot' => 'dupes-line'],
                ['axe' => 'axe-line', 'rules' => ['color-contrast', 'link-name', 'aria-allowed-attr', 'aria-valid-attr-value']],
                ['js' => 'window.__rows = ' . self::ROWS . '; true'],
                ['click' => '#wb-dupes a'],
                ['wait' => "!!document.querySelector('#details-pane #dup-review .dup-list') && " . self::SETTLED],
                ['pause' => 500],
                ['probe' => 'review', 'js' => self::REVIEW],
                ['shot' => 'dupes-review'],
                ['probe' => 'scroll-review', 'js' => self::SCROLL],
                // No dash or exclamation mark in the line or the pairs (the pane's own scripts are not copy).
                ['probe' => 'copy-review', 'js' => "[document.getElementById('wb-dupes'), document.getElementById('dup-review')].map(e => e.textContent).join(' ').match(/[\\u2014\\u2013!]/g) || []"],
                ['click' => '#dup-review button[value="' . $answer . '"]'],
                ['wait' => "(() => { const m = document.querySelector('#dup-review .msg.ok'); return !!m && " . self::SETTLED . "; })()"],
                ['probe' => 'answered', 'js' => "document.querySelector('#dup-review .msg.ok').textContent.trim()"],
                // The grid catches up on its own (a merge takes one row away), with no page load.
                ['wait' => $answer === 'merge' ? self::ROWS . ' === window.__rows - 1' : 'true', 'ms' => 15000],
                ['probe' => 'rows-gone', 'js' => 'window.__rows - ' . self::ROWS],
                ['probe' => 'line-after', 'js' => self::LINE],
                ['probe' => 'navigations', 'js' => 'window.sjSamePage ? 1 : 2'],
            ]];
            // A search with no duplicates: no line.
            $clean = SearchStates::done($svc, $storage, 10, 4);
            $svc->duplicateCheck()->afterPass($clean);
            $flows[] = ['name' => 'none', 'path' => '/datasets/' . $clean, 'widths' => [$wh], 'steps' => [
                ...$phone,
                ['probe' => 'none', 'js' => self::LINE],
                ['probe' => 'none-hidden', 'js' => "document.getElementById('wb-dupes').hidden"],
                ['shot' => 'dupes-none'],
                ['probe' => 'scroll', 'js' => self::SCROLL],
            ]];
        }
        // A running search: the line comes with the stream once its pass ends with two rows of one clinic.
        $running = SearchStates::running($svc, $storage);
        $flows[] = ['name' => 'live', 'path' => '/datasets/' . $running, 'widths' => [self::WIDTHS[0]], 'steps' => [
            ['js' => 'window.sjSamePage = true; true'],
            ['probe' => 'live-before', 'js' => self::LINE],
            ['js' => 'window.__rows = ' . self::ROWS . '; true'],
            ['spawn' => [PHP_BINARY, dirname(__DIR__) . '/Support/dupes-writer.php', $storage, $running, '400']],
            ['wait' => self::LINE . " === '1 row may be a duplicate · Review'", 'ms' => 25000],
            ['probe' => 'live-after', 'js' => self::LINE],
            ['probe' => 'live-rows', 'js' => self::ROWS . ' - window.__rows'],
            ['probe' => 'live-navigations', 'js' => 'window.sjSamePage ? 1 : 2'],
        ]];

        $this->server = $this->serveApp($storage);
        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);

        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $this->assertSame('1 row may be a duplicate · Review', $p["line-$w"], $at);
            $s = $p["styles-$w"];
            foreach (['font', 'lh', 'bg', 'border', 'pad'] as $k) {
                $this->assertSame($s['marks'][$k], $s['dupes'][$k], "drawn as the marks line: $k" . $at);
            }
            $this->assertSame('600', $s['dupes']['weight'], 'as the marks line with its Undo' . $at);
            $this->assertSame(['700', 'underline'], [$s['review']['weight'], $s['review']['deco']], 'Review as Undo is drawn' . $at);
            $this->assertTrue($s['underMarks'] && $s['aboveGrid'], 'under the marks line, above the table' . $at);
            $this->assertSame(0, $s['width'], 'as wide as the marks line' . $at);
            // One small line: its words never wrap; on a phone Review keeps the 40 px touch target the marks line's Undo has.
            $this->assertSame(1, $s['lines'], $at);
            $this->assertLessThanOrEqual($w < 600 ? 50 : 30, $s['height'], 'one small line' . $at);
            $this->assertSame([], array_values(array_filter((array) $p["axe-line-$w"], static fn(array $v): bool => str_contains(json_encode($v), 'wb-dupes'))), $at);

            $r = $p["review-$w"];
            $this->assertTrue($r['open'], $at);
            $this->assertSame('Setup', $r['tab'], $at);
            $this->assertTrue($r['headingInView'] && $r['focus'], 'Duplicates in view and focused' . $at);
            $this->assertSame('Duplicates', $r['nav'], $at);
            $this->assertStringStartsWith('1 pair of rows is one entity', (string) $r['says'], $at);
            $this->assertSame(1, $r['pairs'], $at);
            $this->assertSame(['Merge this pair', 'Dismiss'], $r['buttons'], $at);
            $this->assertSame([0, []], [$p["scroll-review-$w"], $p["copy-review-$w"]], $at);

            if ($w < 600) {
                $this->assertSame('Dismissed 1 pair. Its rows stay apart and are not offered again.', $p["answered-$w"], $at);
                $this->assertSame(0, $p["rows-gone-$w"], 'nothing merged' . $at);
            } else {
                $this->assertSame('Merged 1 pair of rows.', $p["answered-$w"], $at);
                $this->assertSame(1, $p["rows-gone-$w"], 'the grid lost the merged row' . $at);
            }
            $this->assertNull($p["line-after-$w"], 'the line went' . $at);
            $this->assertSame(1, $p["navigations-$w"], 'one page, never loaded again' . $at);
            $this->assertSame([null, true, 0], [$p["none-$w"], $p["none-hidden-$w"], $p["scroll-$w"]], 'no line on a clean search' . $at);
        }
        $this->assertCount(12, $svc->rows($merged[390]), 'the phone dismissed: every row kept');
        $this->assertCount(11, $svc->rows($merged[1440]), 'the desktop merged: one row less');

        $at = ' live: ' . $o;
        $this->assertNull($p['live-before-1440'], $at);
        $this->assertSame('1 row may be a duplicate · Review', $p['live-after-1440'], $at);
        $this->assertSame(2, $p['live-rows-1440'], 'the pass\'s rows came with it' . $at);
        $this->assertSame(1, $p['live-navigations-1440'], 'by the stream, the page never loaded again' . $at);
    }

    /** A done search of 10 clinics and two rows of an 11th, read on two sites since, and the look its last pass made. */
    private function withPair(RunService $svc, string $storage): string
    {
        $id = SearchStates::done($svc, $storage, 10, 4);
        $repo = new FileRowRepository($storage . '/rows');
        foreach (['dir-a.example', 'dir-b.example'] as $host) {
            $rid = RunService::newRowId();
            $repo->saveWithNextRev(new DatasetRow($rid, $id, 1, ['name' => 'Clinique Atlas', 'phone' => '+212 522 12 34 56', 'website' => '', 'address' => '12 rue Atlas'],
                ['host' => $host, 'url' => 'https://' . $host . '/c/' . $rid], [], 80, 'pending', null, $rid));
        }
        $svc->duplicateCheck()->afterPass($id);
        return $id;
    }
}
