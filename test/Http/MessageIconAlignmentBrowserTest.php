<?php

namespace App\Test\Http;

use PHPUnit\Framework\Attributes\Group;

/**
 * Every message style with an icon puts it on the FIRST line of its text, centred on that line,
 * with the same gap to the text: one-line and wrapped messages, with a link or a button (Undo,
 * OK) in them, the bare ones in strips and the cell bar, field errors, the toast. Measured in a
 * real headless Chrome with the app's stylesheet: the icon's centre against the centre of the
 * first character's line box, and the icon's right edge against where the text starts.
 */
#[Group('browser')]
class MessageIconAlignmentBrowserTest extends ScourjetHttpTestCase
{
    use BrowserPage;

    private const LONG = 'Adjusted after pass 1: added 5 searches (tech conference 2027 Europe ticket price cost, tech conference 2027 Europe official website, 2027 European tech summit registration fee).';

    public function test_the_icon_sits_on_the_first_line_of_every_message_style(): void
    {
        $long = self::LONG;
        $cases = [
            'info one line'   => '<p class="msg info" role="status">Saved.</p>',
            'warn wrapped'    => '<p class="msg warn" role="alert">' . $long . '</p>',
            'err with link'   => '<p class="msg err" role="alert">The payment did not go through. <a href="#">Try again</a> or pick another pack, nothing was charged.</p>',
            'ok with dismiss' => '<p class="msg ok" role="status">Payment received. Your balance is 170,000 credits.<button class="msg-x" type="button" aria-label="Dismiss">✕</button></p>',
            'act one line'    => '<div class="msg info act" role="status"><span>Undone: the search runs as planned from the next pass.</span><span class="acts"><form class="inline"><button class="btn ghost sm" type="button">OK</button></form></span></div>',
            'act wrapped'     => '<div class="msg info act" role="status"><span>' . $long . '</span><span class="acts"><form class="inline"><button class="btn ghost sm" type="button">Undo</button></form><form class="inline"><button class="btn ghost sm" type="button">OK</button></form></span></div>',
            'act with link'   => '<p class="msg warn act" role="alert"><span>Your balance can\'t cover the next pass. Top up to continue.</span> <a class="btn ghost sm" href="#">Top up credits</a></p>',
            'bare in strip'   => '<div class="strip stop"><span><span class="msg bare err" role="alert">The search stopped before it finished this pass.</span> The 767 rows found so far are kept.</span></div>',
            'field error'     => '<p class="msg err field" role="alert">Enter a valid email address.</p>',
        ];
        $html = '<!DOCTYPE html><html><head><link rel="stylesheet" href="/css/sj.css"></head><body><main style="padding:16px">';
        foreach ([390, 1000] as $w) {
            foreach ($cases as $name => $markup) {
                $html .= '<div class="case" data-name="' . htmlspecialchars($name . ' @' . $w) . '" style="width:' . ($w - 32) . 'px;margin:0 0 14px">' . $markup . '</div>';
            }
        }
        $html .= '<div id="sj-toast" class="toast msg err" role="alert" style="position:static">Could not reach the server. Check your connection and try again in a moment.</div></main></body></html>';

        $driver = <<<'JS'
var out = { cases: [] };
document.querySelectorAll('.case .msg, #sj-toast').forEach(function (m) {
  var box = m.getBoundingClientRect(), cs = getComputedStyle(m), ic = getComputedStyle(m, '::before');
  var iconTop = box.top + parseFloat(ic.top), iconH = parseFloat(ic.height), iconLeft = box.left + parseFloat(ic.left), iconW = parseFloat(ic.width);
  // The first character of text in the message (not in a button), and its line box.
  var walker = document.createTreeWalker(m, NodeFilter.SHOW_TEXT, { acceptNode: function (n) {
    return n.textContent.trim() && !(n.parentElement.closest('button')) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT; } });
  var t = walker.nextNode(), r = document.createRange();
  var i = t.textContent.search(/\S/); r.setStart(t, i); r.setEnd(t, i + 1);
  var ch = r.getClientRects()[0];
  var lh = parseFloat(getComputedStyle(t.parentElement).lineHeight);
  var lineMid = ch.top + ch.height / 2;
  out.cases.push({ name: (m.closest('.case') || { getAttribute: function () { return 'toast'; } }).getAttribute('data-name'),
    dy: Math.round(((iconTop + iconH / 2) - lineMid) * 10) / 10,
    gap: Math.round((ch.left - (iconLeft + iconW)) * 10) / 10,
    lines: Math.round(r.getClientRects()[0].height ? (t.parentElement.getBoundingClientRect().height / lh) : 0) });
});
document.body.setAttribute('data-result', JSON.stringify(out));
JS;
        $out = $this->runInBrowser($html, '', $driver, 4000);
        $this->assertCount(19, $out['cases']);
        $gaps = [];
        foreach ($out['cases'] as $c) {
            $this->assertLessThanOrEqual(1.5, abs($c['dy']), $c['name'] . ': the icon is centred on the first line of text (off by ' . $c['dy'] . 'px)');
            $gaps[] = $c['gap'];
        }
        // The same gap between the icon and the text everywhere (bare ones sit closer, by design, at 6px).
        foreach ($out['cases'] as $c) {
            $want = str_starts_with($c['name'], 'bare') || str_starts_with($c['name'], 'field') ? 6.0 : 8.0;
            $this->assertEqualsWithDelta($want, $c['gap'], 1.5, $c['name'] . ': gap to the text ' . $c['gap'] . 'px');
        }
    }
}
