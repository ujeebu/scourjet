<?php

namespace App\Test\Http;

use App\Test\Support\{QuestionCardStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The question card in a real headless Chrome against the steering router, at 1440 and 390 px, on a production search's request
 * read as the questions-first prompt reads it: three questions, each its options with the best guess
 * first and marked, and an "Other" box; Continue off until one is answered, "Use your best guesses" beside it. Typing in Other
 * clears the question's options. Sent (the server slow on purpose): the button shows its spinner and "Planning…" at once, the
 * questions take no input and the other button no click, and one request goes. No sideways scroll.
 */
#[Group('browser')]
final class QuestionCardBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];

    /** Every POST the page sends (window.__posts); the next request of the questions' form answered late. */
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

    /** The card as it stands: its questions, options, marks, buttons and their states, its styles. */
    private const CARD = <<<'JS'
(() => {
  const q = s => document.querySelector(s), card = q('#cc-feed #plan-card'), form = card && card.querySelector('[data-pc-questions]');
  const btn = b => b ? { text: b.textContent.trim(), disabled: !!b.disabled, aria: b.getAttribute('aria-disabled'), busy: b.classList.contains('is-busy'), spin: !!b.querySelector('.spin') } : null;
  const best = card ? card.querySelector('.pc-best') : null, bs = best ? getComputedStyle(best) : null;
  const go = card ? card.querySelector('[data-pc-continue]') : null;
  return { card: !!card, title: card ? q('#pc-title').textContent : '', hint: card ? card.querySelector('.pc-head .hint').textContent : '',
    questions: form ? [...form.querySelectorAll('.pc-qq')].map(f => ({ text: f.querySelector('legend b').textContent,
      options: [...f.querySelectorAll('.pc-opt:not(.pc-own) > span[dir]')].map(s => s.textContent), best: [...f.querySelectorAll('.pc-best')].length,
      checked: [...f.querySelectorAll('input[type=radio]')].filter(r => r.checked).map(r => r.value), other: f.querySelector('.pc-own input').value,
      inert: f.inert })) : [],
    bestStyle: bs ? [bs.fontSize, bs.fontWeight, bs.borderRadius, bs.whiteSpace] : null, bestInLine: best ? best.parentElement.classList.contains('pc-opt') : null,
    primary: card ? card.querySelectorAll('.btn.primary').length : 0, proceed: !!(card && card.querySelector('.pc-go')),
    go: btn(go), guesses: btn(card ? card.querySelector('[data-pc-guesses]') : null), goBg: go ? getComputedStyle(go).backgroundColor : '',
    sending: form ? form.hasAttribute('data-sending') : null, posts: (window.__posts || []).length,
    scroll: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    feedScroll: (f => f.scrollWidth - f.clientWidth)(document.getElementById('cc-feed')) };
})()
JS;

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_qcard_b_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_qcard_b_');
    }

    public function test_the_question_card_asks_with_best_guesses_and_an_other_box_and_takes_one_send(): void
    {
        $this->chromeOrSkip();
        $storage = $this->tmp . '/storage';
        mkdir($storage);
        (new \App\Lib\Settings\SettingsStore($storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $flows = [];
        foreach (self::WIDTHS as $wh) {
            $flows[] = ['name' => 'ask', 'path' => '/datasets/' . QuestionCardStates::waiting($storage), 'widths' => [$wh], 'steps' => [
                ['js' => self::RECORD],
                ['js' => "(() => { document.getElementById('plan-card').scrollIntoView({block: 'start'}); return true; })()"],
                ['probe' => 'asked', 'js' => self::CARD],
                ['shot' => 'question-card'],
                // "Other" for the second question: its options are cleared, Continue comes on.
                ['click' => '#plan-card .pc-qq:nth-of-type(2) .pc-opt:nth-child(2)'],
                ['focus' => '#plan-card .pc-qq:nth-of-type(2) .pc-own input'],
                ['type' => 'Web data tools that return tables, like ScourJet'],
                ['click' => '#plan-card .pc-qq:nth-of-type(1) .pc-opt:nth-child(2)'],
                ['pause' => 200],
                ['probe' => 'other', 'js' => self::CARD],
                ['js' => "(() => { document.querySelector('#plan-card .pc-qq:nth-of-type(2)').scrollIntoView({block: 'start'}); return true; })()"],
                ['shot' => 'question-card-other'],
                // Sent, the server slow: the spinner at once, nothing else takes input, one request.
                ['js' => "(() => { window.__posts = []; window.__slow = { sel: '[data-pc-questions]', delay: 2000 }; return true; })()"],
                ['js' => "(() => { document.querySelector('#plan-card [data-pc-continue]').click(); return true; })()"],
                ['pause' => 150],
                ['probe' => 'sending', 'js' => self::CARD],
                ['js' => "(() => { const g = document.querySelector('#plan-card [data-pc-guesses]'), c = document.querySelector('#plan-card [data-pc-continue]'); if (g) g.click(); if (c) c.click(); const r = document.querySelector('#plan-card .pc-qq:nth-of-type(3) input[type=radio]'); if (r) r.click(); return true; })()"],
                ['pause' => 150],
                ['probe' => 'refire', 'js' => self::CARD],
                ['wait' => "!document.querySelector('#cc-feed [data-pc-questions]')", 'ms' => 10000],
                ['probe' => 'sent', 'js' => '({ posts: window.__posts.length, status: document.getElementById("wb-state").getAttribute("data-status") })'],
            ]];
        }
        $this->server = $this->serveApp($storage);
        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);
        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $a = $p["asked-$w"];
            $this->assertSame([true, 'Before we start', 'Three questions first. Nothing is searched until you answer.'], [$a['card'], $a['title'], $a['hint']], $at);
            $this->assertSame(['What is ScourJet?', 'Which tools count as competitors?', 'Which details matter most for each competitor?'], array_column($a['questions'], 'text'), $at);
            $this->assertSame(['An AI web search API like Exa', 'A web data harvesting tool', 'A plumbing hydro-jet service'], $a['questions'][0]['options'], $at);
            $this->assertSame([1, 1, 1], array_column($a['questions'], 'best'), 'one best guess a question' . $at);
            $this->assertSame(['11px', '600', '999px', 'nowrap'], $a['bestStyle'], 'the mark is a small tag inside its option' . $at);
            $this->assertTrue($a['bestInLine'], $at);
            $this->assertSame([1, false], [$a['primary'], $a['proceed']], 'one primary button, no Proceed before a plan' . $at);
            $this->assertSame(['Continue', true], [$a['go']['text'], $a['go']['disabled']], 'Continue off until one is answered' . $at);
            $this->assertSame(['Use your best guesses', false], [$a['guesses']['text'], $a['guesses']['disabled']], $at);
            $this->assertSame([0, 0], [$a['scroll'], $a['feedScroll']], 'no sideways scroll' . $at);

            $x = $p["other-$w"];
            $this->assertSame([[], 'Web data tools that return tables, like ScourJet'], [$x['questions'][1]['checked'], $x['questions'][1]['other']], 'typing in Other cleared its options' . $at);
            $this->assertSame(['A web data harvesting tool'], $x['questions'][0]['checked'], $at);
            $this->assertFalse($x['go']['disabled'], 'Continue on' . $at);

            $s = $p["sending-$w"];
            $this->assertSame(['Planning…', 'true', true, true], [$s['go']['text'], $s['go']['aria'], $s['go']['busy'], $s['go']['spin']], 'its spinner at once' . $at);
            $this->assertSame([true, 'true', false], [$s['sending'], $s['guesses']['aria'], $s['guesses']['busy']], 'the other button held' . $at);
            $this->assertTrue($s['guesses']['disabled'], 'held as every change waits while one is on its way' . $at);
            $this->assertSame([true, true, true], array_column($s['questions'], 'inert'), 'the questions take no input' . $at);
            $this->assertSame(1, $s['posts'], $at);
            $r = $p["refire-$w"];
            $this->assertSame([1, []], [$r['posts'], $r['questions'][2]['checked']], 'a second click sends nothing, nor changes an answer' . $at);
            $this->assertSame(1, $p["sent-$w"]['posts'], 'one request in all' . $at);
        }
        // The answers sent were the ones on the card when Continue was pressed.
        foreach (glob($storage . '/datasets/*.json') ?: [] as $f) {
            $u = \App\Lib\Harvester\Understanding\Assignment::fromArray(json_decode((string) file_get_contents($f), true)['sources']['understanding'] ?? null);
            $this->assertSame(['ScourJet: A web data harvesting tool', 'Tool types: Web data tools that return tables, like ScourJet'],
                array_map(static fn(array $x): string => $x['label'] . ': ' . $x['chose'], $u->chosen()), basename($f));
        }
    }
}
