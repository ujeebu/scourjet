<?php

namespace App\Test\Http;

use App\Lib\Harvester\Assist\PlanDataAssistant;
use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\{AssistReply, RunDispatcher, RunExecutor, RunServiceFactory, SearchCopy};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The plan-and-data assistant (spec item 17) in a real headless Chrome against the steering router with plan-assistant.json
 * (the real Assist\PlanDataAssistant over the router's AI, which answers its call with that file), at 1440 and 390 px, on a done
 * search: a question gets the answer, its facts and its link, and the link shows the rows it names in the table; a change goes
 * the note path with no answer call and offers "Ask it as a question", which gets the answer and says the note is still saved. The prompt says it takes
 * questions. No sideways scroll, no dash or exclamation mark.
 */
#[Group('browser')]
final class QuestionAnswerBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];
    private const QUESTION = 'Why only 12 rows?';
    private const CHANGE = 'only rows with a website';
    private const ANSWER = ['answer_kind' => 'answer', 'text' => 'Run 1 read 3 sites and kept 12 rows.', 'facts' => [['label' => 'Rows kept', 'value' => '12']],
        'filters' => [['label' => 'Rows without a phone', 'column' => 'phone', 'op' => 'empty', 'value' => '']]];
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
  const facts = {};
  (b ? [...b.querySelectorAll('.cc-facts > div')] : []).forEach(d => { facts[t(d.querySelector('dt'))] = t(d.querySelector('dd')); });
  return { kind: x.getAttribute('data-cc-kind'), text: t(b && b.querySelector('p')), facts,
    links: [...(b ? b.querySelectorAll('[data-cc-filter]') : [])].map(t), buttons: [...(b ? b.querySelectorAll('button') : [])].map(t),
    prompt: document.getElementById('cmp-text').value };
})()
JS;

    /** The table's Found rows whose phone cell is empty, read from the page as cc.js reads a cell. */
    private const NO_PHONE = <<<'JS'
(() => {
  const i = [...document.querySelectorAll('#wb-head tr.names th')].findIndex(th => (th.getAttribute('data-col') || '').toLowerCase() === 'phone');
  if (i < 0) return null;
  return [...document.querySelectorAll('#wb-rows tr[data-row-id]')].filter(tr => !tr.classList.contains('cut') && tr.children[i] && tr.children[i].textContent.trim() === '').length;
})()
JS;

    private const SHOWN = "[...document.querySelectorAll('#wb-rows tr[data-row-id]')].filter(tr => !tr.hidden).length";

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_question_answer_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_question_answer_');
    }

    /** The steps that send $words from the prompt and wait for their reply. @return list<array<string, mixed>> */
    private static function send(string $words): array
    {
        return [
            ['js' => "(() => { const t = document.getElementById('cmp-text'); t.value = ''; window.sjSent = document.querySelectorAll('#cc-feed .cc-x').length; return true; })()"],
            ['focus' => '#cmp-text'],
            ['type' => $words],
            ['key' => 'Enter'],
            ['wait' => "document.querySelectorAll('#cc-feed .cc-x').length > window.sjSent && !document.querySelector('.htmx-request')"],
            ['pause' => 300],
        ];
    }

    public function test_a_question_gets_its_answer_whose_link_shows_its_rows_and_a_change_stays_a_note(): void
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
        file_put_contents($storage . '/plan-assistant.json', (string) json_encode(self::ANSWER));
        $flows = [];
        $ids = [];
        foreach (self::WIDTHS as $wh) {
            $ids[$wh[0]] = $id = SearchStates::done($svc, $storage);
            $flows[] = ['name' => 'answer', 'path' => '/datasets/' . $id, 'widths' => [$wh], 'steps' => [
                ['probe' => 'placeholder', 'js' => "document.getElementById('cmp-text').getAttribute('placeholder')"],
                ...self::send(self::QUESTION),
                ['probe' => 'answer', 'js' => self::REPLY],
                ['shot' => 'question-answer'],
                ['probe' => 'rows-without-phone', 'js' => self::NO_PHONE],
                ['click' => '[data-newest] [data-cc-filter]'],
                ['wait' => "!!document.getElementById('cc-filtered')"],
                ['pause' => 200],
                ['probe' => 'shown-after-link', 'js' => self::SHOWN],
                ['probe' => 'filtered-line', 'js' => "document.getElementById('cc-filtered').textContent.replace(/\\s+/g, ' ').trim()"],
                ['shot' => 'question-answer-link'],
                ['click' => '[data-cc-unfilter]'],
                ['wait' => "!document.getElementById('cc-filtered')"],
                ['probe' => 'shown-after-all', 'js' => self::SHOWN],
                ['js' => '(() => { window.sjCc.show(); return true; })()'],   // a phone: back from the table the link opened
                ['pause' => 200],
                ...self::send(self::CHANGE),
                ['probe' => 'change', 'js' => self::REPLY],
                ['shot' => 'question-answer-note'],
                ['js' => "window.sjSent = document.querySelectorAll('#cc-feed .cc-x').length; true"],
                ['click' => '[data-newest] [data-cc-ask]'],
                ['wait' => "document.querySelectorAll('#cc-feed .cc-x').length > window.sjSent && !document.querySelector('.htmx-request')"],
                ['pause' => 300],
                ['probe' => 'asked', 'js' => self::REPLY],
                ['probe' => 'fields', 'js' => "[document.getElementById('cmp-as-question').value, document.getElementById('cmp-as-change').value]"],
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
            $this->assertSame('Ask about the rows, or steer the search', $p["placeholder-$w"], $at);
            $this->assertSame(['Run 1 read 3 sites and kept 12 rows.', ['Rows kept' => '12'], ['Rows without a phone']], [$p["answer-$w"]['text'], $p["answer-$w"]['facts'], $p["answer-$w"]['links']], $at);
            $this->assertSame(['answer', ''], [$p["answer-$w"]['kind'], $p["answer-$w"]['prompt']], 'the words left the prompt' . $at);
            $this->assertSame(6, $p["rows-without-phone-$w"], 'half the rows have no phone' . $at);
            $this->assertSame($p["rows-without-phone-$w"], $p["shown-after-link-$w"], 'the link shows the rows it names' . $at);
            $this->assertSame('Showing 6 of 12 rows, as the answer asked. Show all rows', $p["filtered-line-$w"], $at);
            $this->assertSame(12, $p["shown-after-all-$w"], $at);
            $this->assertSame(['note', SearchCopy::noteSaved()], [$p["change-$w"]['kind'], $p["change-$w"]['text']], 'a change: the note path' . $at);
            $this->assertContains(AssistReply::ASK_LABEL, $p["change-$w"]['buttons'], $at);
            $this->assertSame(['answer', 'Run 1 read 3 sites and kept 12 rows. ' . PlanDataAssistant::NOTE_KEPT], [$p["asked-$w"]['kind'], $p["asked-$w"]['text']],
                'asked as a question, it is answered, and says the note is still saved' . $at);
            $this->assertSame(['', ''], $p["fields-$w"], 'the hidden fields are reset after the send' . $at);
            $this->assertSame([0, []], [$p["scroll-$w"], $p["copy-$w"]], $at);
            $this->assertSame([self::CHANGE], array_column($svc->steeringNotes($ids[$w]), 'text'), 'only the change was saved' . $at);
            $kept = array_map(static fn(array $e): string => (string) ($e['metrics']['words'] ?? ''), $svc->assistEvents($ids[$w]));
            $this->assertSame([self::QUESTION, self::CHANGE, self::CHANGE], $kept, 'each message kept on the search\'s log' . $at);
        }
        $this->assertSame(SearchCopy::noteSaved(), $p['change-1440']['text']);
    }
}
