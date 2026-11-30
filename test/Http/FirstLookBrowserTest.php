<?php

namespace App\Test\Http;

use App\Test\Support\{FirstLookStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The plan card's first look (Service\FirstLook) in a real headless Chrome against the self-hosted router (passes left queued, its
 * AI reads a note as the interpreter would), at 1440 and 390 px, on a request whose scope the reading guessed.
 *
 * Offered: "Look first" beside Proceed, secondary, its limits said; nothing runs until it is pressed, and pressed it shows its
 * spinner and "Starting…" at once and takes no second click, then the card takes the look. Cancelled after a look whose self-check
 * would have changed the plan (a production search of 2026-11-29): no card, no "1 running", no run block going, no change for a
 * next run, nothing busy.
 *
 * While the look runs: "Taking a first look…" with a spinning spinner and its limits; Proceed off (a click sends nothing) with
 * its reason; Skip the look beside it, which, on its way, shows its spinner and "Starting…" and takes no second click, and once in,
 * the card leaves and the run goes on. Once the look ended: its rows on the card (ten, each its name and its other values, with ✎
 * and Cut as the table's), no sideways scroll; Cut opens the table's reason picker under the card's row, a reason saved strikes
 * the row there and in the table, the focus back on its Restore; ✎ opens the table's note box there, Enter saves, both ✎ filled;
 * Proceed, on its way, shows its spinner and takes no second click, and the run starts. A sure reading's card: no look.
 * After the look the card is the run's ("Before the run"): a changed choice plans again (test/Support/look-replan-router.php, its
 * planning scripted), Plan again shows its spinner and Proceed waits; the new plan's card shows the new look's rows first, then the
 * first look's, those the new plan rejects struck with "Cut when the plan changed", and no run has started.
 */
#[Group('browser')]
final class FirstLookBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];
    private const SETTLED = "!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')";

    /** Every POST the page sends (window.__posts); the next request of an element matching window.__slow.sel answered late. */
    private const RECORD = <<<'JS'
(() => {
  window.__posts = [];
  const open = XMLHttpRequest.prototype.open;
  XMLHttpRequest.prototype.open = function (m, u) { if (String(m).toUpperCase() === 'POST') window.__posts.push(String(u)); return open.apply(this, arguments); };
  window.__slow = null;
  document.body.addEventListener('htmx:configRequest', e => {
    const s = window.__slow;
    if (!s || !e.detail.elt || !e.detail.elt.matches(s.sel)) return;
    e.detail.headers['X-Sj-Test-Delay'] = String(s.delay);
    window.__slow = null;
  });
  return true;
})()
JS;

    /** The card's look and its two buttons as they stand. */
    private const CARD = <<<'JS'
(() => {
  const q = s => document.querySelector(s), card = q('#cc-feed #plan-card');
  const btn = b => b ? { text: b.textContent.trim(), disabled: !!b.disabled, aria: b.getAttribute('aria-disabled'), busy: b.classList.contains('is-busy'),
    spin: !!b.querySelector('.spin'), why: b.getAttribute('aria-describedby') ? (q('#' + b.getAttribute('aria-describedby')) || {}).textContent : null } : null;
  const wait = q('#plan-card .pc-look-wait'), spin = wait && wait.querySelector('.spin');
  return { card: !!card, title: card ? q('#pc-title').textContent : '', look: card ? (q('#plan-card [data-pc-look]') || {}).getAttribute?.('data-pc-look') || null : null,
    wait: wait ? wait.textContent.trim() : '', spinning: spin ? getComputedStyle(spin).animationName : '',
    proceed: btn(q('#plan-card button[form="pc-go"]')), skip: btn(q('#plan-card [data-pc-skip-look] button')),
    pens: document.querySelectorAll('#plan-card [data-pc-edit]').length, status: q('#wb-state').getAttribute('data-status'),
    waits: q('#wb-state').getAttribute('data-plan-waits'), posts: (window.__posts || []).length,
    scroll: document.documentElement.scrollWidth - document.documentElement.clientWidth };
})()
JS;

    /** The card offering the look: its two buttons, their kinds and states, the line under them. */
    private const OFFER = <<<'JS'
(() => {
  const q = s => document.querySelector(s), card = q('#cc-feed #plan-card'), o = card && card.querySelector('[data-pc-look-first] button'), p = card && card.querySelector('button[form="pc-go"]');
  return { title: card ? q('#pc-title').textContent : '', look: !!(card && card.querySelector('[data-pc-look]')),
    offer: o ? [o.textContent.trim(), !!o.disabled, o.classList.contains('primary'), o.classList.contains('ghost') ? 'ghost' : o.className] : null,
    offerBusy: o ? [o.textContent.trim(), o.classList.contains('is-busy'), !!o.querySelector('.spin'), o.getAttribute('aria-disabled')] : null,
    proceed: p ? [p.textContent.trim(), !!p.disabled, p.classList.contains('primary') ? 'primary' : p.className] : null,
    primaries: card ? card.querySelectorAll('.btn.primary').length : 0, hint: (q('#pc-look-lim') || {}).textContent || '',
    posts: (window.__posts || []).length, scroll: document.documentElement.scrollWidth - document.documentElement.clientWidth };
})()
JS;

    /** What says something goes on: the card, the plan-ready line, the change notice, the top bar's count, live runs, busy regions. */
    private const GOING = <<<'JS'
(() => {
  const q = s => document.querySelector(s), r = q('[data-running]');
  return { status: q('#wb-state').getAttribute('data-status'), card: !!q('#cc-feed #plan-card'), ready: !!q('#wb-ready') && !q('#wb-ready').hidden,
    adjustedHidden: !q('#wb-adjusted') || q('#wb-adjusted').hidden, running: r && !r.hidden ? Number(r.querySelector('.rn').textContent) : 0,
    live: document.querySelectorAll('#cc-feed .cc-run.live').length, runs: [...document.querySelectorAll('#cc-feed .cc-run-h')].map(p => p.textContent.replace(/\s+/g, ' ').trim()),
    busy: [...document.querySelectorAll('[aria-busy="true"]')].map(e => e.id || e.className),
    spinning: [...document.querySelectorAll('.spin')].filter(s => s.getClientRects().length > 0).map(s => (s.closest('[id]') || {}).id || ''),
    run2: document.body.textContent.includes('Run 2') };
})()
JS;

    /** The look's rows: how many, the first's text, its look, its actions' sizes, and that each stays inside the card. */
    private const ROWS = <<<'JS'
(() => {
  const rows = [...document.querySelectorAll('#plan-card [data-look-rows] tr[id^="pcs-"]')], card = document.getElementById('plan-card').getBoundingClientRect();
  const first = rows[0], name = first.querySelector('.pcs-name'), v = first.querySelector('.pcs-v'), acts = [...first.querySelectorAll('.ra button')];
  return { n: rows.length, head: document.getElementById('pc-look-t').textContent.replace(/\s+/g, ' ').trim(),
    name: name.textContent, values: v.textContent, nameWeight: getComputedStyle(name).fontWeight, valueSize: getComputedStyle(v).fontSize,
    valueLines: Math.round(v.getBoundingClientRect().height / parseFloat(getComputedStyle(v).lineHeight)),
    acts: acts.map(b => [b.getAttribute('aria-label'), Math.round(b.getBoundingClientRect().width)]),
    inside: rows.every(r => { const b = r.getBoundingClientRect(); return b.left >= card.left - 1 && b.right <= card.right + 1; }),
    actsClear: rows.every(r => { const a = r.querySelector('td.act').getBoundingClientRect(), t = r.querySelector('.pcs-v').getBoundingClientRect(); return a.left >= t.right - 1; }) };
})()
JS;

    /** The open reason picker: on which row, its chips, in the window, the focus in it, nothing covering it. */
    private const PICKER = <<<'JS'
(() => {
  const box = document.querySelector('.why-box'), tr = box && box.closest('tr');
  if (!box) return null;
  const r = box.getBoundingClientRect(), mine = (x, y) => box.contains(document.elementFromPoint(x, y));
  return { row: tr.id.slice(0, 4), inCard: !!tr.closest('#plan-card'), chips: [...box.querySelectorAll('.why-c')].map(c => c.textContent),
    focused: box.contains(document.activeElement), inWindow: r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight,
    corners: [mine(r.left + 6, r.top + 6), mine(r.right - 6, r.top + 6), mine(r.left + 6, r.bottom - 6), mine(r.right - 6, r.bottom - 6)],
    rowCut: tr.classList.contains('cut') };
})()
JS;

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_firstlook_b_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_firstlook_b_');
    }

    public function test_the_card_offers_the_look_and_shows_it_running_ended_and_cancelled(): void
    {
        $this->chromeOrSkip();
        $storage = $this->tmp . '/storage';
        mkdir($storage);
        (new \App\Lib\Settings\SettingsStore($storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $row = static fn(int $i): string => "#plan-card [data-look-rows] tr:nth-child(" . ($i + 1) . ")";
        $flows = [];
        foreach (self::WIDTHS as $wh) {
            $w = $wh[0];
            // While the look runs: Proceed off, Skip the look beside it; Skip on its way, then the run goes on.
            $flows[] = ['name' => 'looking', 'path' => '/datasets/' . FirstLookStates::looking($storage), 'widths' => [$wh], 'steps' => [
                ['js' => self::RECORD],
                ['scroll' => '#cc-feed', 'to' => 'bottom'],
                ['probe' => 'looking', 'js' => self::CARD],
                ['js' => "(() => { document.querySelector('#plan-card button[form=\"pc-go\"]').click(); return true; })()"],
                ['pause' => 300],
                ['probe' => 'proceed-off', 'js' => self::CARD],
                ['js' => "(() => { window.__slow = { sel: '[data-pc-skip-look]', delay: 1500 }; return true; })()"],
                ['js' => "(() => { document.querySelector('#plan-card [data-pc-skip-look] button').click(); return true; })()"],
                ['pause' => 150],
                ['probe' => 'skipping', 'js' => self::CARD],
                ['js' => "(() => { const b = document.querySelector('#plan-card [data-pc-skip-look] button'); if (b) b.click(); return true; })()"],
                ['wait' => "!document.querySelector('#cc-feed #plan-card') && " . self::SETTLED, 'ms' => 8000],
                ['pause' => 300],
                ['probe' => 'skipped', 'js' => self::CARD],
                ['probe' => 'skipped-feed', 'js' => "[...document.querySelectorAll('#cc-feed .cc-run-h')].map(p => p.textContent.replace(/\\s+/g, ' ').trim())"],
            ]];
            // Once it ended: its rows, Cut and its reason, ✎ and a note, then Proceed.
            $flows[] = ['name' => 'shown', 'path' => '/datasets/' . FirstLookStates::shown($storage), 'widths' => [$wh], 'steps' => [
                ['js' => self::RECORD],
                ['probe' => 'shown', 'js' => self::CARD],
                ['probe' => 'rows', 'js' => self::ROWS],
                ['js' => "(() => { document.getElementById('pc-look-t').scrollIntoView({block: 'start'}); return true; })()"],
                ['shot' => 'look-rows'],
                ['scroll' => $row(4), 'to' => 'top'],
                ['click' => $row(4) . ' .ra button[aria-label="Cut"]'],
                ['wait' => "!!document.querySelector('.why-box') && " . self::SETTLED],
                ['probe' => 'picker', 'js' => self::PICKER],
                ['click' => '.why-box .why-c[data-code="wrong_entity"]'],
                ['wait' => "!document.querySelector('.why-box') && " . self::SETTLED],
                ['pause' => 300],
                ['probe' => 'cut', 'js' => "(() => { const tr = document.querySelector('" . $row(4) . "'), id = tr.getAttribute('data-row-id'), g = document.getElementById('r-' + id);"
                    . " return { card: [tr.className, tr.title, getComputedStyle(tr.querySelector('.pcs-name')).textDecorationLine], table: g.className,"
                    . " focus: document.activeElement.getAttribute('aria-label') + '@' + (document.activeElement.closest('tr') || {}).id === 'Restore@' + tr.id }; })()"],
                ['click' => $row(1) . ' .ra [data-row-note]'],
                ['wait' => "!!document.querySelector('#plan-card .note-box')"],
                ['probe' => 'note-box', 'js' => "(() => { const b = document.querySelector('.note-box'), r = b.getBoundingClientRect(); return { inCard: !!b.closest('#plan-card'),"
                    . " head: b.querySelector('.why-h').textContent, focused: document.activeElement === b.querySelector('.why-in'), inWindow: r.left >= 0 && r.right <= innerWidth && r.bottom <= innerHeight }; })()"],
                ['type' => 'A scraping API, not a table builder'],
                ['key' => 'Enter'],
                ['wait' => "!document.querySelector('.note-box') && " . self::SETTLED],
                ['pause' => 300],
                ['probe' => 'noted', 'js' => "(() => { const tr = document.querySelector('" . $row(1) . "'), id = tr.getAttribute('data-row-id');"
                    . " return [document.getElementById('pcsn-' + id).getAttribute('aria-pressed'), document.getElementById('rn-' + id).getAttribute('aria-pressed'), document.getElementById('pcsn-' + id).getAttribute('data-note')]; })()"],
                ['scroll' => '#cc-feed', 'to' => 'bottom'],
                ['js' => "(() => { window.__posts = []; window.__slow = { sel: '#pc-go', delay: 1500 }; return true; })()"],
                ['js' => "(() => { document.querySelector('#plan-card button[form=\"pc-go\"]').click(); return true; })()"],
                ['pause' => 150],
                ['probe' => 'proceeding', 'js' => self::CARD],
                ['js' => "(() => { const b = document.querySelector('#plan-card button[form=\"pc-go\"]'); if (b) b.click(); return true; })()"],
                ['wait' => "document.getElementById('wb-state').getAttribute('data-status') === 'running' && " . self::SETTLED, 'ms' => 8000],
                ['pause' => 300],
                ['probe' => 'proceeded', 'js' => self::CARD],
            ]];
            // Offered: Look first beside Proceed; pressed, its spinner at once and no second click, then the look runs.
            $flows[] = ['name' => 'offered', 'path' => '/datasets/' . FirstLookStates::offered($storage), 'widths' => [$wh], 'steps' => [
                ['js' => self::RECORD],
                ['js' => "(() => { document.querySelector('#plan-card .pc-sticky').scrollIntoView({block: 'end'}); return true; })()"],
                ['probe' => 'offered', 'js' => self::OFFER],
                ['shot' => 'look-first-self-hosted'],
                ['js' => "(() => { window.__slow = { sel: '[data-pc-look-first]', delay: 1500 }; document.querySelector('#plan-card [data-pc-look-first] button').click(); return true; })()"],
                ['pause' => 150],
                ['probe' => 'look-pressed', 'js' => self::OFFER],
                ['js' => "(() => { const b = document.querySelector('#plan-card [data-pc-look-first] button'); if (b) b.click(); return true; })()"],
                ['wait' => "!!document.querySelector('#plan-card [data-pc-look=\"running\"]') && " . self::SETTLED, 'ms' => 8000],
                ['pause' => 300],
                ['probe' => 'look-taken', 'js' => self::CARD],
                ['probe' => 'look-taken-feed', 'js' => "[...document.querySelectorAll('#cc-feed .cc-run-h')].map(p => p.textContent.replace(/\\s+/g, ' ').trim())"],
            ]];
        }
        // Cancelled after a look: nothing stays going (its own storage: the "1 running" count is the workspace's).
        $cancelStorage = $this->tmp . '/cancel';
        mkdir($cancelStorage);
        (new \App\Lib\Settings\SettingsStore($cancelStorage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $cancelled = [];
        foreach (self::WIDTHS as $wh) {
            $cancelled[] = ['name' => 'cancel', 'path' => '/datasets/' . FirstLookStates::shown($cancelStorage, 3, true), 'widths' => [$wh], 'steps' => [
                ['js' => self::RECORD],
                ['probe' => 'before-cancel', 'js' => self::GOING],
                ['click' => '#wb-chips [data-cmd="cancel"]'],
                ['wait' => "document.getElementById('wb-state').getAttribute('data-status') === 'done' && !document.querySelector('#cc-feed #plan-card') && " . self::SETTLED, 'ms' => 8000],
                ['pause' => 600],
                ['probe' => 'cancelled', 'js' => self::GOING],
                ['shot' => 'after-cancel'],
                ['go' => true],
                ['probe' => 'cancelled-reload', 'js' => self::GOING],
            ]];
        }
        $this->server = $this->serveApp($storage, ['SJ_PARKED_ON' => 'sample_rows', 'SJ_PARKED_OFF' => 'kind_net']);
        $out = $this->runFlows($this->server, $flows);
        $this->server->stop();
        $this->server = $this->serveApp($cancelStorage, ['SJ_PARKED_ON' => 'sample_rows', 'SJ_PARKED_OFF' => 'kind_net']);
        $more = $this->runFlows($this->server, $cancelled);
        $out = ['probes' => $out['probes'] + $more['probes'], 'errors' => [...$out['errors'], ...$more['errors']], 'pageErrors' => [...$out['pageErrors'], ...$more['pageErrors']]];
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);

        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $min = $w < 600 ? 40 : 24;
            // While the look runs.
            $l = $p["looking-$w"];
            $this->assertSame([true, 'Before the run', 'running', 'Taking a first look… Up to 10 rows, 100 credits and $0.05 of AI.', 'spin', 0, 'running', 'look', 0],
                [$l['card'], $l['title'], $l['look'], $l['wait'], $l['spinning'], $l['pens'], $l['status'], $l['waits'], $l['scroll']], $at);
            $this->assertSame(['text' => 'Proceed', 'disabled' => true, 'aria' => null, 'busy' => false, 'spin' => false, 'why' => 'Proceed opens once the first look ends.'], $l['proceed'], $at);
            $this->assertSame(['Skip the look', false, false], [$l['skip']['text'], $l['skip']['disabled'], $l['skip']['busy']], $at);
            $this->assertSame([0, true], [$p["proceed-off-$w"]['posts'], $p["proceed-off-$w"]['proceed']['disabled']], 'a click on Proceed sends nothing' . $at);
            $s = $p["skipping-$w"];
            $this->assertSame(['Starting…', 'true', true, true, true, 1], [$s['skip']['text'], $s['skip']['aria'], $s['skip']['busy'], $s['skip']['spin'], $s['proceed']['disabled'], $s['posts']],
                'Skip on its way: its spinner, no second click, Proceed still off' . $at);
            $k = $p["skipped-$w"];
            $this->assertSame([false, 'running', '0', 1], [$k['card'], $k['status'], $k['waits'], $k['posts']], 'the card left, the run goes on, one request sent' . $at);
            $this->assertStringStartsWith('First look running · 3 new rows so far', $p["skipped-feed-$w"][0], 'never a run of its own' . $at);

            // Once it ended.
            $sh = $p["shown-$w"];
            $this->assertSame([true, 'Before the run', 'shown', false, null], [$sh['card'], $sh['title'], $sh['look'], $sh['proceed']['disabled'], $sh['skip']], $at);
            $this->assertSame(0, $sh['scroll'], 'no sideways scroll' . $at);
            $r = $p["rows-$w"];
            $this->assertSame([10, 'A first look 10 rows · 46 credits', 'Apify', 'Website: apify.com · What it does: Web scraping and automation platform with ready-made actors · Open source: No'],
                [$r['n'], $r['head'], $r['name'], $r['values']], $at);
            $this->assertSame(['600', '12.5px', true, true], [$r['nameWeight'], $r['valueSize'], $r['inside'], $r['actsClear']], $at);
            $this->assertLessThanOrEqual(2, $r['valueLines'], 'two lines at most' . $at);
            $this->assertSame(['Note about this row', 'Cut'], array_column($r['acts'], 0), $at);
            $this->assertGreaterThanOrEqual($min, min(array_column($r['acts'], 1)), 'touch targets' . $at);
            $pk = $p["picker-$w"];
            $this->assertSame(['pcs-', true, ['Not what I asked for', 'Not an entry', 'Outside the area', 'Duplicate', 'Other'], true, true, [true, true, true, true], true],
                [$pk['row'], $pk['inCard'], $pk['chips'], $pk['focused'], $pk['inWindow'], $pk['corners'], $pk['rowCut']], 'the table\'s picker, under the card\'s row' . $at);
            $c = $p["cut-$w"];
            $this->assertSame(['cut', 'Cut: Not what I asked for', 'line-through'], $c['card'], $at);
            $this->assertStringContainsString('cut', $c['table'], 'the table\'s row too' . $at);
            $this->assertTrue($c['focus'], 'the focus back on its Restore' . $at);
            $this->assertSame(['inCard' => true, 'head' => 'Note about this row', 'focused' => true, 'inWindow' => true], $p["note-box-$w"], $at);
            $this->assertSame(['true', 'true', 'A scraping API, not a table builder'], $p["noted-$w"], 'both pens filled' . $at);
            $pr = $p["proceeding-$w"];
            $this->assertSame(['Starting…', 'true', true, true, 1], [$pr['proceed']['text'], $pr['proceed']['aria'], $pr['proceed']['busy'], $pr['proceed']['spin'], $pr['posts']], 'Proceed on its way' . $at);
            $pd = $p["proceeded-$w"];
            $this->assertSame([false, 'running', 1], [$pd['card'], $pd['status'], $pd['posts']], 'the run started, one request sent' . $at);

            // Offered, then taken.
            $of = $p["offered-$w"];
            $this->assertSame(['Before we start', false, ['Look first', false, false, 'ghost'], ['Proceed', false, 'primary'], 1,
                'Look first: up to 10 rows, 100 credits and $0.05 of AI.', 0, 0],
                [$of['title'], $of['look'], $of['offer'], $of['proceed'], $of['primaries'], $of['hint'], $of['posts'], $of['scroll']], 'secondary beside Proceed, nothing run' . $at);
            $lp = $p["look-pressed-$w"];
            $this->assertSame([['Starting…', true, true, 'true'], 1], [$lp['offerBusy'], $lp['posts']], 'its spinner at once' . $at);
            $lt = $p["look-taken-$w"];
            $this->assertSame([true, 'Before the run', 'running', 'running', 'look', 1], [$lt['card'], $lt['title'], $lt['look'], $lt['status'], $lt['waits'], $lt['posts']],
                'one request: the look runs, the card read only' . $at);
            $this->assertStringStartsWith('First look running', $p["look-taken-feed-$w"][0] ?? '', 'the feed names it, never as a run' . $at);

            // Cancelled after a look.
            $this->assertTrue($p["before-cancel-$w"]['card'], $at);
            foreach (['cancelled', 'cancelled-reload'] as $k) {
                $c = $p["$k-$w"];
                $this->assertSame(['done', false, false, true, 0, 0, [], [], false], [$c['status'], $c['card'], $c['ready'], $c['adjustedHidden'], $c['running'], $c['live'], $c['busy'], $c['spinning'], $c['run2']],
                    $k . ': nothing stays going' . $at);
                $this->assertStringStartsWith('First look', $c['runs'][0] ?? '', $at);
            }
        }
    }

    /** The card after a change of what the plan assumed: its title, its look's rows (struck ones with their reason), its choice. */
    private const REPLANNED = <<<'JS'
(() => {
  const q = s => document.querySelector(s), proceed = q('#plan-card button[form="pc-go"]');
  return { title: q('#pc-title').textContent, run: !!q('#wb-run'), status: q('#wb-state').getAttribute('data-status'),
    head: q('#pc-look-t').textContent.replace(/\s+/g, ' ').trim(),
    rows: [...document.querySelectorAll('#plan-card [data-look-rows] tr[id^="pcs-"]')].map(t => (t.classList.contains('cut') ? 'cut ' : '') + t.querySelector('.pcs-name').textContent),
    apify: (() => { const t = [...document.querySelectorAll('#plan-card [data-look-rows] tr[id^="pcs-"]')].find(t => t.querySelector('.pcs-name').textContent === 'Apify'); return t ? [t.title, getComputedStyle(t.querySelector('.pcs-name')).textDecorationLine] : null; })(),
    chosen: (q('#pc-chosen .pc-v') || {}).textContent || '', pen: !!q('#pc-as-counts-1 [data-pc-edit]'),
    proceed: proceed ? [proceed.disabled, proceed.getAttribute('aria-disabled')] : null, posts: (window.__posts || []).length,
    scroll: document.documentElement.scrollWidth - document.documentElement.clientWidth };
})()
JS;

    public function test_after_a_look_a_changed_scope_plans_again_before_the_run(): void
    {
        $this->chromeOrSkip();
        $storage = $this->tmp . '/replan';
        mkdir($storage);
        (new \App\Lib\Settings\SettingsStore($storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        FirstLookStates::replanScript($storage);
        $busy = "(() => { const b = document.querySelector('#pc-as-counts-1-f button[type=\"submit\"]'), p = document.querySelector('#plan-card button[form=\"pc-go\"]');"
            . " return { plan: b ? [b.textContent.trim(), b.classList.contains('is-busy'), !!b.querySelector('.spin'), b.getAttribute('aria-disabled')] : null,"
            . " proceed: p ? [p.getAttribute('aria-disabled'), p.title] : null, posts: (window.__posts || []).length }; })()";
        $flows = [];
        foreach (self::WIDTHS as $wh) {
            $flows[] = ['name' => 'replan', 'path' => '/datasets/' . FirstLookStates::shown($storage), 'widths' => [$wh], 'steps' => [
                ['js' => self::RECORD],
                ['probe' => 'before', 'js' => self::REPLANNED],
                ['click' => '#pc-as-counts-1 [data-pc-edit]'],
                ['click' => '#pc-as-counts-1-f label.pc-opt:has(input[value="Only tools that output tables"])'],
                ['js' => "(() => { window.__slow = { sel: '#pc-as-counts-1-f form', delay: 1500 }; document.querySelector('#pc-as-counts-1-f button[type=\"submit\"]').click(); return true; })()"],
                ['pause' => 200],
                ['probe' => 'planning', 'js' => $busy],
                ['js' => "(() => { const b = document.querySelector('#pc-as-counts-1-f button[type=\"submit\"]'); if (b) b.click(); return true; })()"],
                ['wait' => "!!document.querySelector('#pc-chosen') && " . self::SETTLED, 'ms' => 10000],
                ['pause' => 300],
                ['probe' => 'replanned', 'js' => self::REPLANNED],
            ]];
        }
        $this->server = $this->serveApp($storage, ['SJ_PARKED_ON' => 'sample_rows', 'SJ_FEATURES_ON' => 'understand_first'], dirname(__DIR__) . '/Support/look-replan-router.php');
        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);

        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $b = $p["before-$w"];
            $this->assertSame(['Before the run', false, 'waiting', true, 'A first look 10 rows · 46 credits'], [$b['title'], $b['run'], $b['status'], $b['pen'], $b['head']],
                'after the look the card is the run\'s, its choices change in place' . $at);
            $pl = $p["planning-$w"];
            $this->assertSame(['Planning…', true, true, 'true'], $pl['plan'], 'Plan again on its way: its spinner, no second click' . $at);
            $this->assertSame('true', $pl['proceed'][0], 'Proceed waits while it plans' . $at);
            $this->assertSame(1, $pl['posts'], $at);
            $r = $p["replanned-$w"];
            $this->assertSame(['Before the run', false, 'waiting', 'Scope: Only tools that output tables', [false, null], 1, 0],
                [$r['title'], $r['run'], $r['status'], $r['chosen'], $r['proceed'], $r['posts'], $r['scroll']], 'planned again before the run, no run started' . $at);
            $this->assertSame('A first look 4 rows, 6 cut · 46 credits', $r['head'], 'no new look: the first look\'s rows, judged again' . $at);
            $this->assertSame(['cut Apify', 'cut Zyte', 'cut Firecrawl', 'Exa', 'cut Parseur', 'Browse AI', 'Diffbot', 'Kadoa', 'cut Crawl4AI', 'cut ABBYY'], $r['rows'], $at);
            $this->assertSame(['Cut when the plan changed: another kind of thing: web scraping platform, not web data collection tool', 'line-through'], $r['apify'], $at);
        }
    }
}
