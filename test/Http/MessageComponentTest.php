<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, Run, RunEvent, RunStage, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FilePlanVersionRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunServiceProvider};

/**
 * What the server says is one component (sj.css .msg) with four levels, never the help text's
 * look: every message a screen renders carries exactly one level (err, warn, info, ok), the
 * role that goes with it (alert for err and warn, status for info and ok), and the stylesheet
 * gives each level its own colour, fill and icon. The classes that used to carry messages
 * (.notice, .msg-err, .ferr, .saved, .form-error, .feas, .keyok, .kdesc) are gone.
 */
class MessageComponentTest extends ScourjetHttpTestCase
{
    private RunService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($this->svc);
    }

    private function seed(?array $search, string $objective = 'Dentists in Casablanca'): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), $objective, [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'string'],
        ]);
        if ($search !== null) {
            $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with($search)->toArray()]);
        }
        return $ds->id;
    }

    /** The search's earlier runs, as the engine leaves them: cycles 1 to $n, finished (the screen numbers a run by its cycle). */
    private function pastRuns(string $id, int $n): void
    {
        $sid = (string) ($this->svc->getDataset($id)->search['id'] ?? '');
        for ($c = 1; $c <= $n; $c++) {
            (new FileRunRepository($this->tmpDir . '/runs'))->save(new Run(bin2hex(random_bytes(8)), $id, 'pv', $c, RunStatus::Complete,
                gmdate('Y-m-d\\TH:i:s\\Z', 1795000000 + $c * 600), gmdate('Y-m-d\\TH:i:s\\Z', 1795000000 + $c * 600 + 300), ['search_id' => $sid], 'complete'));
        }
    }

    private function htmx(string $path, array $body = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->post($path, $body); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    /**
     * Every shown .msg element in $html: [level, role, text].
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function messages(string $html): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
        $out = [];
        foreach ((new \DOMXPath($dom))->query('//*[contains(concat(" ", normalize-space(@class), " "), " msg ")]') as $el) {
            /** @var \DOMElement $el */
            if ($el->hasAttribute('hidden')) { continue; }
            $classes = preg_split('/\s+/', trim($el->getAttribute('class'))) ?: [];
            $levels = array_values(array_intersect($classes, ['err', 'warn', 'info', 'ok']));
            $this->assertCount(1, $levels, 'one level on: ' . $el->getAttribute('class'));
            $out[] = [$levels[0], $el->getAttribute('role'), trim(preg_replace('/\s+/', ' ', $el->textContent) ?? '')];
        }
        return $out;
    }

    private function assertRolesMatchLevels(string $html): void
    {
        foreach ($this->messages($html) as [$level, $role, $text]) {
            $this->assertSame(in_array($level, ['err', 'warn'], true) ? 'alert' : 'status', $role, $level . ': ' . $text);
        }
    }

    public function test_the_workbook_says_errors_warnings_and_news_as_messages(): void
    {
        $id = $this->seed(['status' => 'running', 'passes' => 0], 'Competitors of Notion along with pricing');
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save(new PlanVersion(bin2hex(random_bytes(8)), $id, 1, 1,
            ['queries' => ['notion alternatives']], PlanStatus::Approved, [], ['verdict' => 'caution', 'reason' => 'x', 'signals' => ['competitive_research']], [], null, null));
        $this->svc->updateDataset($id, ['stats' => ['leads' => ['count' => 1, 'items' => [['name' => 'Alpha', 'host' => 'roundup.example']]]]]);

        $html = $this->get('/datasets/' . $id . '?err=steer')->assertOk()->getBody();
        $this->assertRolesMatchLevels($html);
        $levels = array_column($this->messages($html), 0, 2);
        $this->assertSame('err', $levels["Couldn't save that. Try again.✕"] ?? null, 'the ?err= notice, dismissible');
        $this->assertContains('warn', $levels, 'the competitor-research warning');
        $this->assertSame('info', $levels['1 lead not confirmed yet. It was named on a page, but its own page wasn\'t read, so it isn\'t a row and isn\'t exported. Alpha on roundup.example OK'] ?? null, 'informational, with its OK');
        // Messages sit together under the heading, before the workbook.
        $this->assertLessThan(strpos($html, 'id="wb"'), strpos($html, 'id="wb-msgs"'));
    }

    public function test_a_failed_search_says_what_happened_in_red_with_retry(): void
    {
        $id = $this->seed(['status' => 'stopped', 'error' => 'worker_died']);
        $html = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertRolesMatchLevels($html);
        $this->assertContains(['err', 'alert', 'The search stopped before it finished this run.'], $this->messages($html));
        $this->assertStringContainsString('Nothing was lost. Retry continues from here.', $html);
        $this->assertStringNotContainsString('worker', $html, 'no engine words in the stopped card');
        $this->assertStringContainsString('data-busy="Retrying…">Retry</button>', $html);

        // A limit is not a failure: amber, and no Retry promise.
        $limit = $this->seed(['status' => 'stopped', 'stopReason' => 'out_of_credits']);
        $html = $this->get('/datasets/' . $limit)->assertOk()->getBody();
        $this->assertContains(['warn', 'alert', "You're out of credits."], $this->messages($html));
        $this->assertStringNotContainsString('Retry tries again', $html);
        $this->assertStringNotContainsString('Retry continues', $html);
    }

    public function test_a_paused_search_asks_in_plain_words_with_its_numbers(): void
    {
        $id = $this->seed(['status' => 'waiting', 'passes' => 1, 'activeSeconds' => 2400, 'pending' => ['step' => 'Pass 2', 'est_credits' => 410.4, 'est_seconds' => 1610, 'crosses' => 'time']]);
        $this->pastRuns($id, 1);
        $html = $this->get('/datasets/' . $id)->assertOk()->getBody();
        // Compact labelled lines (LimitDecision): the run's price and time, then the limit's own sums.
        $this->assertStringContainsString('<p class="strip-h"><b>Waiting for your OK to start run 2</b></p>', $html);
        $this->assertStringContainsString('<dt>Run 2:</dt> <dd>about 410 credits, AI cost not estimated, 27 min</dd>', $html);
        // 40 min so far and 1,610 s more: 4,010 s (67 min shown), 410 s (7 min) past the 60-minute limit.
        $this->assertStringContainsString('<dt>Time:</dt> <dd>40 min so far, about 67 min with run 2, 7 min past this search&#039;s 60-minute limit</dd>', $html);
        $this->assertStringContainsString('data-busy="Starting…">Go ahead</button>', $html);
    }

    public function test_a_search_paused_on_its_ai_cost_says_so_plainly(): void
    {
        $id = $this->seed(['status' => 'waiting', 'passes' => 2, 'limits' => ['ask_ai_usd' => 2.0], 'passLog' => ['r1' => ['rows' => 3, 'credits' => 50.0, 'llm_usd' => 1.5]],
            'pending' => ['step' => 'Pass 3', 'est_credits' => 120.0, 'est_seconds' => 600, 'est_ai_usd' => 0.75, 'crosses' => 'ai_cost']]);
        $this->pastRuns($id, 2);
        $html = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('<p class="strip-h"><b>Waiting for your OK to start run 3</b></p>', $html);
        $this->assertStringContainsString('<dt>Run 3:</dt> <dd>about 120 credits and $0.75 of AI, 10 min</dd>', $html);
        // The passes' $1.50 and $0.75 more: $2.25, $0.25 past the $2.00 limit.
        $this->assertStringContainsString('<dt>AI:</dt> <dd>$1.50 spent, about $2.25 with run 3, $0.25 past this search&#039;s $2.00 AI limit</dd>', $html);
    }

    public function test_zero_results_say_why_no_page_was_read(): void
    {
        $id = $this->seed(['status' => 'done', 'stopReason' => 'exhausted']);
        $search = SearchState::fromArray($this->svc->getDataset($id)->search);
        $run = new Run(bin2hex(random_bytes(8)), $id, 'plan', 1, RunStatus::Complete, '2026-11-14T10:00:00Z', '2026-11-14T10:02:00Z', ['search_id' => $search->id], null);
        (new FileRunRepository($this->tmpDir . '/runs'))->save($run);
        (new FileRunEventRepository($this->tmpDir . '/events'))->append(new RunEvent(bin2hex(random_bytes(8)), $run->id, 0, '2026-11-14T10:01:00Z',
            RunStage::Search, 'notice', 'None of the 4 searches returned a result to read', 0.0, []));
        (new FileRunEventRepository($this->tmpDir . '/events'))->append(new RunEvent(bin2hex(random_bytes(8)), $run->id, 1, '2026-11-14T10:01:30Z',
            RunStage::Search, 'notice', 'page repeated on www.example.com, stopped', 0.0, []));

        $html = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('Nothing found yet', $html);
        $this->assertContains(['info', 'status', 'None of the 4 searches returned a result to read.'], $this->messages($html));
        // Other notices say nothing about the empty grid: they stay in Activity and in the run's Log (opened from its
        // block in the command center, spec 6.4).
        $this->assertStringNotContainsString('page repeated on www.example.com', $html);
    }

    public function test_setup_errors_sit_under_their_field_and_saves_say_so_in_green(): void
    {
        $id = $this->seed(['status' => 'done']);
        $html = $this->htmx('/datasets/' . $id . '/settings', ['group' => 'what', 'name' => '  '])->assertOk()->getBody();
        $this->assertRolesMatchLevels($html);
        $this->assertMatchesRegularExpression('#aria-invalid="true">\s*</label>\s*<p class="msg err field" role="alert">Name cannot be empty\.</p>#', $html);

        $html = $this->htmx('/datasets/' . $id . '/settings', ['group' => 'what', 'name' => 'Dentists'])->assertOk()->getBody();
        $this->assertContains(['ok', 'status', 'Saved. Applies from the next run.'], $this->messages($html));
    }

    public function test_settings_report_saves_and_test_email_failures_as_messages(): void
    {
        $html = $this->post('/settings/notifications', ['email' => 'not an email'])->getBody();
        $this->assertRolesMatchLevels($html);
        $this->assertStringContainsString('<span class="msg err field" role="alert">Enter a valid email address.</span>', $html);

        $log = ini_set('error_log', '/dev/null');
        try {
            $html = $this->post('/settings/mail/test', ['host' => '127.0.0.1', 'port' => '1', 'secure' => 'none', 'test_to' => 'me@example.test'])->getBody();
        } finally {
            ini_set('error_log', (string) $log);
        }
        $this->assertRolesMatchLevels($html);
        $this->assertSame('err', $this->messages($html)[0][0] ?? null);
    }

    public function test_the_steer_answers_are_messages_beside_the_hint(): void
    {
        $id = $this->seed(['status' => 'done']);
        $this->assertSame('<span class="msg err bare" role="alert">Write what to change first.</span>', trim($this->htmx('/datasets/' . $id . '/steer', ['guidance' => ' '])->getBody()));
    }

    public function test_the_stylesheet_gives_each_level_its_own_colour_fill_and_icon(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Static/css/sj.css');
        $seen = [];
        foreach (['err', 'warn', 'info', 'ok'] as $level) {
            $this->assertMatchesRegularExpression('#\.msg\.' . $level . ' \{ --msg-c: (var\(--[a-z-]+\)); --msg-bg: (var\(--[a-z-]+\)); --msg-i: url\("data:image/svg\+xml,#', $css, $level);
            preg_match('#\.msg\.' . $level . ' \{ --msg-c: (var\(--[a-z-]+\)); --msg-bg: (var\(--[a-z-]+\));#', $css, $m);
            $seen[] = $m[1] . $m[2];
        }
        $this->assertCount(4, array_unique($seen));
        $this->assertStringNotContainsString('--orange', implode('', $seen), 'orange stays "needs your decision" only');
        $this->assertMatchesRegularExpression('#^\.hint \{ color: var\(--grey\); font-size: 12\.5px; margin: 0; \}$#m', $css, 'help text: grey, no icon');
    }

    public function test_no_screen_uses_the_old_message_classes(): void
    {
        $root = dirname(__DIR__, 2) . '/app';
        $files = array_merge(
            glob($root . '/Views/*/*.php') ?: [], glob($root . '/Elements/*.php') ?: [], glob($root . '/Layouts/*.php') ?: [],
            glob($root . '/Controllers/*.php') ?: [], glob($root . '/Static/js/*.js') ?: [],
        );
        $this->assertNotEmpty($files);
        foreach ($files as $f) {
            if (str_ends_with($f, '.min.js')) { continue; }
            $src = (string) file_get_contents($f);
            $this->assertDoesNotMatchRegularExpression('#class="[^"]*\b(notice|msg-err|ferr|saved|form-error|keyok|kdesc)\b#', $src, basename($f));
            $this->assertStringNotContainsString("'msg-err'", $src, basename($f));
        }
        $css = (string) file_get_contents($root . '/Static/css/sj.css');
        $this->assertDoesNotMatchRegularExpression('#^\.(notice|msg-err|ferr|saved|form-error|keyok|feas)\b#m', $css);
    }
}
