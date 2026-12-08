<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Repository\File\FileCancellationStore;
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider};
use App\Test\Support\AdjustedRulesStates;

/**
 * The rules the self-check adjusted between runs, on the pages, in the shape of a real dataset reported on 2026-12-08
 * ("an 'adjusted after run x' message appears while run is still ongoing ... I click ok ... then it shows me
 * another message for run 4 while I'm on run 2"): two searches, runs 1 to 4, each next run started by itself.
 * - No notice asks for OK or Undo; an OK posted by a page from before does nothing.
 * - While run 4 runs its block says it looks for more rows with the rules adjusted after run 3, "What changed" under it,
 *   numbered as the command center's status and the toolbar; once it ends the line goes.
 * - Details, Runs keeps it on run 4's entry for good, and run 2's for the first search.
 * - The plan card says them with Undo for the next runs until run 4 starts; an earlier search's never.
 * - Plain words: column labels, never a key or an underscore; no "pass".
 */
class AdjustedRulesPageTest extends ScourjetHttpTestCase
{
    private RunService $svc;

    private const SECOND_CHANGES = ["Location eligibility: read from each listing's own page on remote4africa.com and codingjobboard.com",
        'jobs.example is read last: 4 pages read, no new rows'];

    protected function setUp(): void
    {
        parent::setUp();
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        parent::tearDown();
    }

    private function hx(string $method, string $path, array $body = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $method === 'GET' ? $this->get($path) : $this->post($path, $body); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    private function runId(string $id, int $cycle): string
    {
        foreach ($this->svc->runs($id) as $r) { if ($r->cycle === $cycle) { return $r->id; } }
        $this->fail('no run ' . $cycle);
    }

    /** The page asks nothing about adjusted rules: no notice, no OK, no engine words. */
    private function assertAsksNothing(string $html, string $when): void
    {
        $this->assertStringNotContainsString('id="wb-adjusted"', $html, $when);
        $this->assertStringNotContainsString('name="key" value="adjusted:', $html, $when . ': no OK');
        $this->assertStringNotContainsString('Adjusted after', $html, $when);
        $this->assertStringNotContainsString('They apply to run', $html, $when);
        $this->assertStringNotContainsString('Kept for run', $html, $when);
        // What is said of them, wherever it is: plain words, never a column key, an underscore or the engine's "pass".
        preg_match_all('#<(?:div class="cc-run-adj"|details class="pass-adj|section class="pc-adj"|div class="adj-setup").*?</(?:div|details|section)>#s', $html, $m);
        foreach ($m[0] as $said) {
            $text = html_entity_decode(strip_tags($said), ENT_QUOTES);
            $this->assertStringNotContainsString('_', $text, $when . ': ' . $text);
            $this->assertDoesNotMatchRegularExpression('/\bpass(es)?\b|own pages|[\x{2013}\x{2014}]/u', $text, $when . ': ' . $text);
        }
    }

    public function test_run_four_running_says_it_looks_for_more_rows_with_the_rules_adjusted_after_run_three(): void
    {
        $id = AdjustedRulesStates::seed($this->svc, $this->tmpDir, 'run4');
        $r4 = $this->runId($id, 4);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertAsksNothing($page, 'run 4');
        $this->assertMatchesRegularExpression('#<section class="cc-run live" id="cc-run-' . $r4 . '" data-run-id="' . $r4 . '" data-run-n="4" aria-label="Run 4">\s*'
            . '<p class="cc-run-h">.*?</p>\s*<div class="cc-run-adj" data-cc-adjusted>\s*<p>Run 4 looks for more rows with rules adjusted after run 3\.</p>\s*'
            . '<details class="adj-what"><summary>What changed</summary><ul><li dir="auto">' . preg_quote(htmlspecialchars(self::SECOND_CHANGES[0], ENT_QUOTES), '#') . '</li>'
            . '<li dir="auto">' . preg_quote(self::SECOND_CHANGES[1], '#') . '</li></ul></details>\s*</div>#s', $page);
        $this->assertSame(1, substr_count($page, 'data-cc-adjusted'), 'once, in run 4\'s block');
        $this->assertDoesNotMatchRegularExpression('#data-cc-adjusted.*?<(button|form)\b.*?</div>#s', substr($page, (int) strpos($page, 'data-cc-adjusted'), 900), 'no button');
        // One number on screen: the block, the command center's status, the toolbar, the feed's blocks and Details, Runs.
        $this->assertStringContainsString('<span id="cc-pill" class="st run">Run 4 · running</span>', $page);
        $this->assertStringContainsString('<span class="runno" id="wb-run">Run 4</span>', $page);
        preg_match_all('#<section class="cc-run(?: live)?" id="cc-run-[0-9a-f]+" data-run-id="[0-9a-f]+" data-run-n="(\d)" aria-label="Run (\d)">#', $page, $blocks);
        $this->assertSame([['1', '2', '3', '4'], ['1', '2', '3', '4']], [$blocks[1], $blocks[2]], 'a block per run, numbered 1 to 4 across both searches');
        $this->assertStringContainsString('Run 4 goes on as it is. Run 5 uses your notes from its start.', $page);
        $runs = $this->hx('GET', '/datasets/' . $id . '/details/runs')->assertOk()->getBody();
        preg_match_all('#<b>Run (\d)#', $runs, $named);
        $this->assertSame(['4', '3', '2', '1'], $named[1], 'Details, Runs: the same numbers, newest first');
        $this->assertMatchesRegularExpression('#<a class="pass has-adj" href="[^"]*' . $r4 . '">.*?<span class="tag open">running</span>\s*</a>\s*<details class="pass-adj adj-what"><summary>Rules adjusted after run 3</summary>#s', $runs);
        // The feed as cc.js draws it again says the same.
        $feed = $this->hx('GET', '/datasets/' . $id . '/feed')->assertOk()->getBody();
        $this->assertStringContainsString('<p>Run 4 looks for more rows with rules adjusted after run 3.</p>', $feed);
        $this->assertAsksNothing($feed, 'feed');
        // The plan card says nothing of them now: run 4 uses them.
        $this->assertStringNotContainsString('pc-adj', $this->hx('GET', '/datasets/' . $id . '/plan-card')->getBody());
    }

    public function test_once_run_four_ended_the_line_goes_and_details_runs_keeps_it_on_run_four_and_run_two(): void
    {
        $id = AdjustedRulesStates::seed($this->svc, $this->tmpDir, 'done');
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertAsksNothing($page, 'done');
        $this->assertStringNotContainsString('data-cc-adjusted', $page);
        $this->assertStringNotContainsString('looks for more rows', $page);

        $runs = $this->hx('GET', '/datasets/' . $id . '/details/runs')->assertOk()->getBody();
        $this->assertAsksNothing($runs, 'Details, Runs');
        $this->assertStringContainsString('<h3>Runs 3 to 4 <small>', $runs);
        $this->assertStringContainsString('<h3>Runs 1 to 2 <small>', $runs);
        $entry = static fn(string $runId, int $after, array $changes): string => '#<a class="pass has-adj" href="[^"]*' . $runId . '">.*?</a>\s*'
            . '<details class="pass-adj adj-what"><summary>Rules adjusted after run ' . $after . '</summary><ul>'
            . implode('', array_map(static fn(string $c): string => '<li dir="auto">' . preg_quote(htmlspecialchars($c, ENT_QUOTES), '#') . '</li>', $changes)) . '</ul></details>#s';
        $this->assertMatchesRegularExpression($entry($this->runId($id, 4), 3, self::SECOND_CHANGES), $runs);
        $this->assertMatchesRegularExpression($entry($this->runId($id, 2), 1, ['2 more web searches: remote backend jobs africa, remote frontend jobs nigeria']), $runs);
        $this->assertSame(2, substr_count($runs, 'class="pass has-adj"'), 'only the runs that used adjusted rules');
        foreach ([1, 3] as $n) {
            $this->assertMatchesRegularExpression('#<a class="pass" href="[^"]*' . $this->runId($id, $n) . '">#', $runs, 'run ' . $n . ' ran as planned');
        }
    }

    public function test_while_run_three_runs_the_first_searchs_rules_show_nowhere_but_run_two(): void
    {
        // The second search's first run going on; the slot still holds the first search's record (production, Dec 7).
        $id = AdjustedRulesStates::seed($this->svc, $this->tmpDir, 'run3');
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertAsksNothing($page, 'run 3');
        $this->assertStringNotContainsString('data-cc-adjusted', $page, 'run 3 uses nothing of the first search\'s');
        $this->assertStringNotContainsString('Rules adjusted', $page);
        $this->assertStringContainsString('<span id="cc-pill" class="st run">Run 3 · running</span>', $page);
        $this->assertStringNotContainsString('pc-adj', $this->hx('GET', '/datasets/' . $id . '/plan-card')->getBody(), 'nor the plan card');
        $this->assertStringNotContainsString('setup-adjusted', $this->hx('GET', '/datasets/' . $id . '/details/setup')->getBody(), 'nor Setup');
        $runs = $this->hx('GET', '/datasets/' . $id . '/details/runs')->getBody();
        $this->assertSame(1, substr_count($runs, 'class="pass has-adj"'));
        $this->assertStringContainsString('<summary>Rules adjusted after run 1</summary>', $runs, 'its own run, run 2, still says it');
    }

    public function test_before_run_four_starts_the_plan_card_and_setup_say_them_for_the_next_runs_with_undo(): void
    {
        $id = AdjustedRulesStates::seed($this->svc, $this->tmpDir, 'between');
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertAsksNothing($page, 'between runs');
        $this->assertStringNotContainsString('data-cc-adjusted', $page, 'no run uses them yet');
        $card = $this->hx('GET', '/datasets/' . $id . '/plan-card')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<section class="pc-adj" aria-labelledby="pc-adj-title">\s*<h4 id="pc-adj-title">Rules adjusted after run 3</h4>\s*'
            . '<p class="hint">The next runs use them\.</p>\s*<ul class="pc-list"><li dir="auto">' . preg_quote(htmlspecialchars(self::SECOND_CHANGES[0], ENT_QUOTES), '#')
            . '</li><li dir="auto">' . preg_quote(self::SECOND_CHANGES[1], '#') . '</li></ul>\s*<form class="inline" method="post" action="/datasets/' . $id . '/adjustments/undo"'
            . '[^>]*><button class="btn ghost sm" type="submit" data-busy="Undoing…">Undo these changes</button></form>#', $card);
        $this->assertAsksNothing($card, 'plan card');
        $setup = $this->hx('GET', '/datasets/' . $id . '/details/setup')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<div class="adj-setup" id="setup-adjusted">\s*<span class="field"><span>Rules adjusted after run 3</span></span>\s*<ul class="hint"><li dir="auto">'
            . preg_quote(htmlspecialchars(self::SECOND_CHANGES[0], ENT_QUOTES), '#') . '</li>#', $setup);
        $this->assertAsksNothing($setup, 'Setup');

        // Undo on the card: the card says so in place.
        $back = $this->hx('POST', '/datasets/' . $id . '/adjustments/undo')->assertOk()->getBody();
        $this->assertTrue($this->svc->getDataset($id)->stats['self_check']['undone']);
        $this->assertMatchesRegularExpression('#<section class="plancard" id="plan-card"[^>]*hx-swap-oob="true">#', $back);
        $this->assertStringContainsString('<h4 id="pc-adj-title">Rules adjusted after run 3</h4>', $back);
        $this->assertStringContainsString('Undone: the search runs as planned from the next run.', $back);
        $this->assertStringNotContainsString('The next runs use them.', $back);
    }

    public function test_an_ok_posted_by_a_page_from_before_is_taken_and_does_nothing(): void
    {
        $id = AdjustedRulesStates::seed($this->svc, $this->tmpDir, 'run4');
        $before = $this->svc->getDataset($id)->output['dismissed'];
        $key = 'adjusted:' . AdjustedRulesStates::SECOND . ':1';
        $this->assertSame('<div id="wb-adjusted" hidden></div>', $this->hx('POST', '/datasets/' . $id . '/notices/dismiss', ['key' => $key])->assertOk()->getBody());
        $this->post('/datasets/' . $id . '/notices/dismiss', ['key' => $key])->assertStatus(302);
        $this->assertSame($before, $this->svc->getDataset($id)->output['dismissed'], 'nothing stored');
        $this->assertStringContainsString('data-cc-adjusted', $this->get('/datasets/' . $id)->getBody(), 'the line is no notice: it stays while run 4 runs');
        $this->hx('POST', '/datasets/' . $id . '/notices/dismiss', ['key' => 'adjusted:<b>'])->assertStatus(400);
    }
}
