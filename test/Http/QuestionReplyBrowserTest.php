<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\{AssistReply, RunDispatcher, RunExecutor, RunServiceFactory, SearchCopy};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * A question typed into the prompt (spec item 17, its first part) in a real headless Chrome against the self-hosted router (no
 * assistant installed), at 1440 and 390 px, on a done search: Enter sends it, and the reply says it was read as a question,
 * nothing saved or charged, with "See the plan", "See runs" and "Send it as a change". See runs opens the Runs view;
 * "Send it as a change" sends the same words down the change path (a note), and the hidden field that said so is reset after.
 * No sideways scroll, no dash or exclamation mark.
 */
#[Group('browser')]
final class QuestionReplyBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];
    private const QUESTION = "Did run 1 use the plan's sites?";
    private const SCROLL = 'document.documentElement.scrollWidth - document.documentElement.clientWidth';

    /** The newest exchange of the feed, marked data-newest for the steps that press its buttons. */
    private const REPLY = <<<'JS'
(() => {
  const t = e => e ? e.textContent.replace(/\s+/g, ' ').trim() : null;
  document.querySelectorAll('[data-newest]').forEach(e => e.removeAttribute('data-newest'));
  const x = [...document.querySelectorAll('#cc-feed .cc-x')].pop();
  if (!x) return null;
  x.setAttribute('data-newest', '');
  const b = x.querySelector('.cc-bubble');
  return { kind: x.getAttribute('data-cc-kind'), text: t(b && b.querySelector('p')), buttons: [...(b ? b.querySelectorAll('button') : [])].map(t),
    cost: t(x.querySelector('.cc-cost')), prompt: document.getElementById('cmp-text').value };
})()
JS;

    private const AFTER = <<<'JS'
(() => {
  const t = e => e ? e.textContent.replace(/\s+/g, ' ').trim() : null;
  const x = [...document.querySelectorAll('#cc-feed .cc-x')].pop();
  const you = x && x.querySelector('.cc-you');
  return { kind: x && x.getAttribute('data-cc-kind'), words: you ? t(you).replace(/^You: /, '') : null, text: t(x && x.querySelector('.cc-bubble p')),
    asChange: document.getElementById('cmp-as-change').value, prompt: document.getElementById('cmp-text').value };
})()
JS;

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_question_reply_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_question_reply_');
    }

    public function test_a_question_gets_the_free_reply_whose_buttons_open_runs_and_send_it_as_a_change(): void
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
        $ids = [];
        foreach (self::WIDTHS as $wh) {
            $ids[$wh[0]] = $id = SearchStates::done($svc, $storage);
            $flows[] = ['name' => 'question', 'path' => '/datasets/' . $id, 'widths' => [$wh], 'steps' => [
                ['js' => "(() => { const t = document.getElementById('cmp-text'); t.value = ''; window.sjSent = document.querySelectorAll('#cc-feed .cc-x').length; return true; })()"],
                ['focus' => '#cmp-text'],
                ['type' => self::QUESTION],
                ['key' => 'Enter'],
                ['wait' => "document.querySelectorAll('#cc-feed .cc-x').length > window.sjSent && !document.querySelector('.htmx-request')"],
                ['pause' => 300],
                ['probe' => 'reply', 'js' => self::REPLY],
                ['shot' => 'question-reply'],
                ['click' => '[data-newest] [data-details="runs"]'],
                ['wait' => "!document.getElementById('details').hidden && !!document.querySelector('#details [role=\"tab\"][data-tab=\"runs\"][aria-selected=\"true\"]')"],
                ['probe' => 'view-after-see-runs', 'js' => "document.getElementById('details').hidden ? null : (t => t && t.getAttribute('data-tab'))(document.querySelector('#details [role=\"tab\"][aria-selected=\"true\"]'))"],
                ['click' => '#details [data-details-close]'],
                ['wait' => "document.getElementById('details').hidden"],
                ['js' => "window.sjSent = document.querySelectorAll('#cc-feed .cc-x').length; true"],
                ['click' => '[data-newest] [data-cc-resend]'],
                ['wait' => "document.querySelectorAll('#cc-feed .cc-x').length > window.sjSent && !document.querySelector('.htmx-request')"],
                ['pause' => 300],
                ['probe' => 'after-resend', 'js' => self::AFTER],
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

        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $this->assertSame(AssistReply::QUESTION_FREE, $p["reply-$w"]['text'], $at);
            $this->assertSame(['See the plan', 'See runs', 'Send it as a change'], $p["reply-$w"]['buttons'], $at);
            $this->assertSame(['answer', null, ''], [$p["reply-$w"]['kind'], $p["reply-$w"]['cost'], $p["reply-$w"]['prompt']], 'no cost; the words left the prompt' . $at);
            $this->assertSame('runs', $p["view-after-see-runs-$w"], $at);
            $this->assertSame(['note', self::QUESTION], [$p["after-resend-$w"]['kind'], $p["after-resend-$w"]['words']], $at);
            $this->assertSame(SearchCopy::noteSaved(), $p["after-resend-$w"]['text'], $at);
            $this->assertSame('', $p["after-resend-$w"]['asChange'], 'the hidden field is reset after the send' . $at);
            $this->assertSame(['', 0, []], [$p["after-resend-$w"]['prompt'], $p["scroll-$w"], $p["copy-$w"]], $at);
            $this->assertSame([self::QUESTION], array_column($svc->steeringNotes($ids[$w]), 'text'), 'only the words sent as a change were saved' . $at);
        }
    }
}
