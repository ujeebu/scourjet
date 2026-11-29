<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\{RowNotes, RunDispatcher, RunExecutor, RunServiceFactory};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * A row's ✎ and the Select toggle (operator, 2026-11-29) in a real headless Chrome against the self-hosted router (its AI reads
 * a steering note as the interpreter would), at 1440 and 390 px (the phone in its table view), on a done search of 6 rows.
 *
 * ✎ on a row opens "Note about this row" under it, its field focused; Enter saves the words, which the steering path keeps as
 * a note naming the row, and the box closes with the focus back on ✎, now filled (pressed). ✎ again opens on the words; Esc
 * closes it with nothing sent; new words replace the note; no words delete it, ✎ empty again. Leaving the box with words saves
 * them. While a run goes on it asks "Apply this change" first, as the steer box does: Cancel keeps the box, Apply saves. Select
 * sits in the sheet's corner above the row numbers, an icon named "Select rows", a comfortable target; pressed, it is filled and
 * the rows' checkboxes show. No sideways scroll.
 */
#[Group('browser')]
final class RowNoteBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];
    private const SETTLED = "!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')";

    /** Row $i's ✎ as it shows: pressed, words, tooltip, filled (its computed colours), and whether it has the focus. */
    private const PEN = "(i => { const b = document.querySelectorAll('#wb-rows tr[data-row-id]')[i].querySelector('.ra [data-row-note]'), c = getComputedStyle(b), r = b.getBoundingClientRect();"
        . " return { pressed: b.getAttribute('aria-pressed'), note: b.getAttribute('data-note'), title: b.title, bg: c.backgroundColor, color: c.color, focused: document.activeElement === b,"
        . " size: [Math.round(r.width), Math.round(r.height)], box: !!document.querySelector('.note-box') }; })";

    /** The open note box: its heading, field, focus, and where it sits (in the window, under or above its row, on top). */
    private const BOX = <<<'JS'
(() => {
  const box = document.querySelector('.note-box'), tr = box.closest('tr'), r = box.getBoundingClientRect(), t = tr.getBoundingClientRect();
  const i = box.querySelector('.why-in'), mine = (x, y) => box.contains(document.elementFromPoint(x, y));
  return { role: box.getAttribute('role'), name: document.getElementById(box.getAttribute('aria-labelledby')).textContent, head: box.querySelector('.why-h').textContent,
    label: i.labels[0] && i.labels[0].textContent, placeholder: i.placeholder, max: i.maxLength, value: i.value, focused: document.activeElement === i,
    inWindow: r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight && r.width > 0,
    corners: [mine(r.left + 6, r.top + 6), mine(r.right - 6, r.top + 6), mine(r.left + 6, r.bottom - 6), mine(r.right - 6, r.bottom - 6)],
    byRow: Math.abs(r.top - t.bottom) <= 4 || Math.abs(r.bottom - t.top) <= 4, look: [getComputedStyle(box).backgroundColor, getComputedStyle(box).borderRadius] };
})()
JS;

    /** Select: where it sits, its name, size, pressed state and look, and the checkboxes it shows. */
    private const SELECT = <<<'JS'
(() => {
  const b = document.querySelector('[data-select-mode]'), th = b.closest('th'), r = b.getBoundingClientRect(), c = getComputedStyle(b);
  const firstRh = document.querySelector('#wb-rows tr[data-row-id] td.rh').getBoundingClientRect();
  return { count: document.querySelectorAll('[data-select-mode]').length, corner: !!th && th.matches('#wb-head tr.letters > th.rh:first-child'),
    aboveNumbers: Math.abs(r.left + r.width / 2 - (firstRh.left + firstRh.width / 2)) < 2 && r.bottom <= firstRh.top,
    name: b.getAttribute('aria-label'), title: b.title, icon: !!b.querySelector('svg[aria-hidden="true"]'), text: b.textContent.trim(),
    size: [r.width, r.height], pressed: b.getAttribute('aria-pressed'), bg: c.backgroundColor, color: c.color,
    picks: document.querySelectorAll('#wb-rows td.rh .pick').length, bulk: !document.getElementById('wb-bulk').hidden };
})()
JS;

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_rownote_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_rownote_');
    }

    public function test_a_rows_note_saves_replaces_and_deletes_from_its_pen_and_select_sits_in_the_corner(): void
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
        $pen = static fn(int $i): string => "document.querySelectorAll('#wb-rows tr[data-row-id]')[$i].querySelector('.ra [data-row-note]')";
        $click = static fn(int $i): array => ['js' => $pen($i) . '.click()'];
        $saved = "!document.querySelector('.note-box') && " . self::SETTLED;
        $flows = [];
        $ids = [];
        foreach (self::WIDTHS as $wh) {
            $ids[$wh[0]] = $id = SearchStates::done($svc, $storage, 6, 2);
            $flows[] = ['name' => 'rownote', 'path' => '/datasets/' . $id, 'widths' => [$wh], 'steps' => [
                ...($wh[0] < 881 ? [['click' => '[data-cc-table]'], ['wait' => "!!document.querySelector('.cc-table-view')"]] : []),
                // Select: in the corner, off; pressed, filled, the checkboxes shown; pressed again, off.
                ['probe' => 'select-off', 'js' => self::SELECT],
                ['click' => '[data-select-mode]'],
                ['probe' => 'select-on', 'js' => self::SELECT],
                ['click' => '[data-select-mode]'],
                ['probe' => 'select-again', 'js' => self::SELECT],
                // ✎ opens the box; Enter saves; the box closes, the focus back on ✎, filled.
                ['probe' => 'pen-before', 'js' => self::PEN . '(1)'],
                $click(1),
                ['wait' => "!!document.querySelector('.note-box')"],
                ['probe' => 'box', 'js' => self::BOX],
                ['type' => 'Too far from the center'],
                ['key' => 'Enter'],
                ['wait' => $saved],
                ['pause' => 200],
                ['probe' => 'pen-saved', 'js' => self::PEN . '(1)'],
                ['probe' => 'your-notes', 'js' => "[...document.querySelectorAll('#wb-notes .nt')].map(e => e.textContent)"],
                // ✎ again: the words; Esc closes it with nothing sent.
                $click(1),
                ['wait' => "!!document.querySelector('.note-box')"],
                ['probe' => 'reopened', 'js' => "[document.querySelector('.note-box .why-in').value, document.activeElement === document.querySelector('.note-box .why-in')]"],
                ['key' => 'Escape'],
                ['probe' => 'esc', 'js' => self::PEN . '(1)'],
                // New words replace the note.
                $click(1),
                ['wait' => "!!document.querySelector('.note-box')"],
                ['js' => "document.querySelector('.note-box .why-in').value = ''"],
                ['type' => 'Too far from the old town'],
                ['key' => 'Enter'],
                ['wait' => $saved],
                ['pause' => 200],
                ['probe' => 'pen-replaced', 'js' => self::PEN . '(1)'],
                // Leaving the box with words saves them (another row's ✎).
                $click(3),
                ['wait' => "!!document.querySelector('.note-box')"],
                ['type' => 'More like this one'],
                ['focus' => '#wb-gridbox'],
                ['wait' => $saved],
                ['pause' => 200],
                ['probe' => 'pen-left', 'js' => self::PEN . '(3)'],
                // No words delete the first row's note: its ✎ empty again.
                $click(1),
                ['wait' => "!!document.querySelector('.note-box')"],
                ['js' => "document.querySelector('.note-box .why-in').value = ''"],
                ['key' => 'Enter'],
                ['wait' => $saved],
                ['pause' => 200],
                ['probe' => 'pen-deleted', 'js' => self::PEN . '(1)'],
                ['probe' => 'scroll', 'js' => 'document.documentElement.scrollWidth - document.documentElement.clientWidth'],
            ]];
        }
        // While a run goes on, the note asks "Apply this change" first: Cancel leaves the box as it was, the focus back in it;
        // Apply sends it again with the choice, and it is saved.
        $running = SearchStates::running($svc, $storage);
        $dialog = "!!document.querySelector('#sj-apply [data-apply-form]') && " . self::SETTLED;
        $flows[] = ['name' => 'rownote-running', 'path' => '/datasets/' . $running, 'widths' => [self::WIDTHS[0]], 'steps' => [
            $click(0),
            ['wait' => "!!document.querySelector('.note-box')"],
            ['type' => 'Too far'],
            ['key' => 'Enter'],
            ['wait' => $dialog],
            ['probe' => 'asked', 'js' => "[!!document.querySelector('.note-box'), document.querySelector('.note-box').classList.contains('is-busy'), " . $pen(0) . ".getAttribute('aria-pressed')]"],
            ['click' => '#sj-apply [data-apply-cancel]'],
            ['pause' => 200],
            ['probe' => 'cancelled', 'js' => "[!!document.querySelector('#sj-apply [data-apply-form]'), document.activeElement === document.querySelector('.note-box .why-in'), document.querySelector('.note-box .why-in').value]"],
            ['key' => 'Enter'],
            ['wait' => $dialog],
            ['click' => '#sj-apply [data-apply-ok]'],
            ['wait' => $saved],
            ['pause' => 200],
            ['probe' => 'applied', 'js' => self::PEN . '(0)'],
        ]];
        $this->server = $this->serveApp($storage);
        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);
        $ink = 'rgb(24, 24, 27)';
        $paper = 'rgb(255, 255, 255)';

        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $min = $w < 600 ? 40 : 24;
            // Select: one toggle, in the corner above the row numbers, an icon named Select rows, at least the target size.
            $off = $p["select-off-$w"];
            $this->assertSame([1, true, true, 'Select rows', 'Select rows', true, ''], [$off['count'], $off['corner'], $off['aboveNumbers'], $off['name'], $off['title'], $off['icon'], $off['text']], $at);
            $this->assertGreaterThanOrEqual($min, min($off['size']), 'a comfortable target' . $at);
            $this->assertSame(['false', 0, false], [$off['pressed'], $off['picks'], $off['bulk']], $at);
            $this->assertNotSame($ink, $off['bg'], $at);
            $on = $p["select-on-$w"];
            $this->assertSame(['true', $ink, $paper, 6, true], [$on['pressed'], $on['bg'], $on['color'], $on['picks'], $on['bulk']], 'pressed: filled, the checkboxes shown' . $at);
            $this->assertSame([$off['pressed'], $off['bg'], $off['picks']], [$p["select-again-$w"]['pressed'], $p["select-again-$w"]['bg'], $p["select-again-$w"]['picks']], 'off again' . $at);

            // ✎: empty, then the box, then filled with the words, the focus back on it.
            $before = $p["pen-before-$w"];
            $this->assertSame(['false', null, 'Note about this row', false], [$before['pressed'], $before['note'], $before['title'], $before['box']], $at);
            $this->assertGreaterThanOrEqual($min, min($before['size']), $at);
            $box = $p["box-$w"];
            $this->assertSame(['group', 'Note about this row', 'Note about this row', 'Note about this row', 'What should the search learn from this row?', 300, '', true],
                [$box['role'], $box['name'], $box['head'], $box['label'], $box['placeholder'], $box['max'], $box['value'], $box['focused']], $at);
            $this->assertTrue($box['inWindow'], 'never off-screen' . $at);
            $this->assertSame([true, true, true, true], $box['corners'], 'nothing covers it' . $at);
            $this->assertTrue($box['byRow'], 'under its row (or above it)' . $at);
            $saved = $p["pen-saved-$w"];
            $this->assertSame(['true', 'Too far from the center', 'Too far from the center', $ink, $paper, true, false],
                [$saved['pressed'], $saved['note'], $saved['title'], $saved['bg'], $saved['color'], $saved['focused'], $saved['box']], 'filled, the focus back on it' . $at);
            $this->assertContains('About the row "Clinic 2" (rows.example): Too far from the center', $p["your-notes-$w"], '"Your notes" has it' . $at);
            $this->assertSame(['Too far from the center', true], $p["reopened-$w"], 'it opens on the words' . $at);
            $this->assertSame(['true', 'Too far from the center', true, false], [$p["esc-$w"]['pressed'], $p["esc-$w"]['note'], $p["esc-$w"]['focused'], $p["esc-$w"]['box']], 'Esc: as it was' . $at);
            $this->assertSame(['true', 'Too far from the old town'], [$p["pen-replaced-$w"]['pressed'], $p["pen-replaced-$w"]['note']], $at);
            $this->assertSame(['true', 'More like this one', false], [$p["pen-left-$w"]['pressed'], $p["pen-left-$w"]['note'], $p["pen-left-$w"]['focused']], 'leaving it saves; the focus stays where it went' . $at);
            $this->assertSame(['false', null, 'Note about this row', true], [$p["pen-deleted-$w"]['pressed'], $p["pen-deleted-$w"]['note'], $p["pen-deleted-$w"]['title'], $p["pen-deleted-$w"]['focused']], $at);
            $this->assertSame(0, $p["scroll-$w"], 'no sideways scroll' . $at);

            // Stored: one note left, the one left by leaving the box, on its row; the first row's replaced, then deleted.
            $this->assertSame(['About the row "Clinic 4" (rows.example): More like this one'], array_column($svc->steeringNotes($ids[$w]), 'text'), $at);
            $noted = array_values(array_filter(array_map(static fn($r) => RowNotes::of($r) !== null ? [$r->fields['name'], RowNotes::of($r)['text']] : null, $svc->rows($ids[$w]))));
            $this->assertSame([['Clinic 4', 'More like this one']], $noted, $at);
        }

        $at = ' running: ' . $o;
        $this->assertSame([true, false, 'false'], $p['asked-1440'], 'asked first: the box stays, nothing saved' . $at);
        $this->assertSame([false, true, 'Too far'], $p['cancelled-1440'], 'Cancel: the box as it was, the focus back in it' . $at);
        $this->assertSame(['true', 'Too far', true, false], [$p['applied-1440']['pressed'], $p['applied-1440']['note'], $p['applied-1440']['focused'], $p['applied-1440']['box']], $at);
        $this->assertSame(['About the row "Clinic A" (rows.example): Too far'], array_column($svc->steeringNotes($running), 'text'), $at);
    }
}
