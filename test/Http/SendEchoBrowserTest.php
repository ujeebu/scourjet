<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunServiceFactory};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The send button and the words in the feed at once (spec item 18), in a real headless Chrome against the self-hosted router,
 * at 1440 and 390 px, on a search that found nothing. The page's requests leave late (XMLHttpRequest.prototype.send held back
 * 1,500 ms, as the audit's ui-before-send-busy flow did), so what shows while one is on its way can be read: the send button
 * is a centred spinner on its own colour with no label under it, and the person's words sit at the feed's end with "Working on
 * it". The reply brings the words itself, so one bubble of them stays and nothing is pending. A feed drawn again meanwhile keeps
 * the pending words at its end (a free question's reply is not kept in the feed the server draws, so the bubbles are counted
 * against that feed). A send the server answers with 500 leaves nothing pending, no bubble of its words, the words in the
 * prompt and the button back as it was. No sideways scroll, no dash or exclamation mark.
 */
#[Group('browser')]
final class SendEchoBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];
    private const WORDS = "Did run 1 use the plan's sites?";
    private const SCROLL = 'document.documentElement.scrollWidth - document.documentElement.clientWidth';

    /** Every request of the page leaves window.sjDelay ms late. */
    private const LATE = "(() => { const o = XMLHttpRequest.prototype.send; window.sjDelay = 1500; XMLHttpRequest.prototype.send = function () { const a = arguments; setTimeout(() => o.apply(this, a), window.sjDelay); }; return true; })()";

    /** The pending exchange: its words, how many there are, what it says, and whether it is the feed's last item. */
    private const PENDING = <<<'JS'
(() => {
  const all = document.querySelectorAll('#cc-feed [data-cc-pending]'), x = all[all.length - 1];
  const t = e => e ? e.textContent.replace(/\s+/g, ' ').trim() : null;
  return { count: all.length, words: x ? t(x.querySelector('.cc-you')).replace(/^You: /, '') : null, cls: x ? x.className : null,
    said: x ? t(x.querySelector('.cc-sys')) : null, role: x ? (s => s && s.getAttribute('role'))(x.querySelector('.cc-sys')) : null,
    last: !!x && document.getElementById('cc-feed').lastElementChild === x,
    youCount: [...document.querySelectorAll('#cc-feed .cc-x:not([data-cc-pending]) .cc-you')].filter(e => t(e).replace(/^You: /, '') === "Did run 1 use the plan's sites?").length };
})()
JS;

    /** |spinner centre - button centre| in px, the larger of the two axes. */
    private const OFF_CENTRE = <<<'JS'
(() => {
  const b = document.querySelector('#cmp-form .cc-send'), s = b && b.querySelector('.spin');
  if (!s) return null;
  const r = b.getBoundingClientRect(), q = s.getBoundingClientRect();
  return Math.round(Math.max(Math.abs(q.left + q.width / 2 - (r.left + r.width / 2)), Math.abs(q.top + q.height / 2 - (r.top + r.height / 2))) * 10) / 10;
})()
JS;

    private const BUTTON = <<<'JS'
(() => {
  const b = document.querySelector('#cmp-form .cc-send'), s = b && b.querySelector('.spin');
  return { busy: b.classList.contains('is-busy'), over: b.classList.contains('busy-over'), spin: !!s, glyph: !!b.querySelector('svg'),
    seen: s ? getComputedStyle(s).borderTopColor !== getComputedStyle(b).backgroundColor : null,
    label: b.getAttribute('aria-label'), disabled: b.getAttribute('aria-disabled') };
})()
JS;

    /** After the reply: the bubbles of the words, and what is pending. */
    private const AFTER = <<<'JS'
(() => {
  const words = [...document.querySelectorAll('#cc-feed .cc-x:not([data-cc-pending]) .cc-you')].map(e => e.textContent.replace(/\s+/g, ' ').trim().replace(/^You: /, ''));
  return { youCount: words.filter(w => w === "Did run 1 use the plan's sites?").length, pending: document.querySelectorAll('#cc-feed [data-cc-pending]').length,
    prompt: document.getElementById('cmp-text').value };
})()
JS;

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_send_echo_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_send_echo_');
    }

    public function test_the_send_button_spins_centred_and_the_words_show_in_the_feed_at_once(): void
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
        foreach (self::WIDTHS as $wh) {
            $id = SearchStates::zero($svc, $storage);
            $flows[] = ['name' => 'send', 'path' => '/datasets/' . $id, 'widths' => [$wh], 'steps' => [
                ['js' => self::LATE],
                ['focus' => '#cmp-text'],
                ['type' => self::WORDS],
                ['key' => 'Enter', 'after' => 200],
                ['probe' => 'pending', 'js' => self::PENDING],
                ['probe' => 'spinner-off-centre', 'js' => self::OFF_CENTRE],
                ['probe' => 'button-text', 'js' => "document.querySelector('#cmp-form .cc-send').textContent.trim()"],
                ['probe' => 'button-busy', 'js' => self::BUTTON],
                ['shot' => 'send-busy'],
                ['wait' => "!document.querySelector('.htmx-request') && !document.querySelector('[data-cc-pending]') && document.getElementById('cmp-text').value === ''", 'ms' => 8000],
                ['pause' => 300],
                ['probe' => 'after', 'js' => self::AFTER],
                ['probe' => 'button-after', 'js' => self::BUTTON],
                // A server that broke: the next send is answered 500, and leaves 4 s late so the feed can be drawn again meanwhile.
                ['js' => "(() => { window.sjDelay = 4000; document.body.addEventListener('htmx:configRequest', e => { e.detail.headers['X-Sj-Test-Status'] = '500'; }, { once: true }); return true; })()"],
                ['focus' => '#cmp-text'],
                ['type' => self::WORDS],
                ['key' => 'Enter', 'after' => 200],
                ['js' => "(() => { const f = document.getElementById('cc-feed'); f.firstElementChild.setAttribute('data-drawn-before', ''); document.dispatchEvent(new CustomEvent('sj:feed-stale')); return true; })()"],
                ['wait' => "!document.querySelector('#cc-feed [data-drawn-before]')", 'ms' => 3000],
                ['pause' => 100],
                ['probe' => 'pending-after-refresh', 'js' => self::PENDING],
                ['wait' => "!document.querySelector('.htmx-request') && !document.querySelector('#cmp-form .is-busy')", 'ms' => 10000],
                ['pause' => 300],
                ['probe' => 'after-fail', 'js' => self::AFTER],
                ['probe' => 'button-after-fail', 'js' => self::BUTTON],
                ['probe' => 'scroll', 'js' => self::SCROLL],
                ['copy' => 'copy'],
            ]];
        }
        $this->server = $this->serveApp($storage);
        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);

        $rest = ['busy' => false, 'over' => false, 'spin' => false, 'glyph' => true, 'seen' => null, 'label' => 'Send', 'disabled' => null];
        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $this->assertSame(self::WORDS, $p["pending-$w"]['words'], 'the words in the feed 200 ms after Enter' . $at);
            $this->assertSame([1, 'cc-x cc-x--pending', 'Working on it', 'status', true],
                [$p["pending-$w"]['count'], $p["pending-$w"]['cls'], $p["pending-$w"]['said'], $p["pending-$w"]['role'], $p["pending-$w"]['last']], $at);
            $this->assertLessThanOrEqual(1, $p["spinner-off-centre-$w"], 'the spinner sits in the middle of the button' . $at);
            $this->assertSame('', $p["button-text-$w"], 'no label under the spinner' . $at);
            $this->assertSame(['busy' => true, 'over' => true, 'spin' => true, 'glyph' => true, 'seen' => true, 'label' => 'Send', 'disabled' => 'true'], $p["button-busy-$w"],
                'the spinner over the glyph, in a colour the button does not have' . $at);
            $this->assertSame([1, 0], [$p["after-$w"]['youCount'], $p["after-$w"]['pending']], 'one bubble of the words after the reply, none pending' . $at);
            $this->assertSame($rest, $p["button-after-$w"], $at);
            $this->assertSame([1, self::WORDS, true], [$p["pending-after-refresh-$w"]['count'], $p["pending-after-refresh-$w"]['words'], $p["pending-after-refresh-$w"]['last']],
                'a feed drawn again keeps the pending words at its end' . $at);
            $this->assertSame([0, self::WORDS], [$p["after-fail-$w"]['pending'], $p["after-fail-$w"]['prompt']], 'a 500 answer: nothing pending, the words in the prompt' . $at);
            $this->assertSame($p["pending-after-refresh-$w"]['youCount'], $p["after-fail-$w"]['youCount'], 'the failed words left no bubble' . $at);
            $this->assertSame($rest, $p["button-after-fail-$w"], $at);
            $this->assertSame([0, []], [$p["scroll-$w"], $p["copy-$w"]], $at);
        }
    }
}
