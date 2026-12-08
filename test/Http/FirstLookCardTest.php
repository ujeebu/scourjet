<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion, SearchState};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Policy\{ContentChecks, ContentPolicy, PolicyCheck};
use App\Lib\Harvester\Repository\File\FileCancellationStore;
use App\Lib\Harvester\Service\{AssistantProvider, FirstLook, RunDispatcher, RunExecutor, RunServiceFactory, RunServiceProvider};
use App\Test\Support\{CommittedSwitches, FakePolicyLlm, FirstLookStates};

/**
 * The plan card's first look (Service\FirstLook), as the page serves it: the card of a new search's first run offers "Look first"
 * beside Proceed (secondary, its limits said), and nothing runs until the person takes it; while it runs the card is read only, says
 * "Taking a first look…" with a spinner and its limits, keeps Proceed off with its reason and offers Skip the look, and the feed names
 * its pass "First look", never a run; once it ended its rows show under "A first look" with what it spent, each with ✎ and Cut as in
 * the table (ids of their own), at most ten; a mark or a note on one puts it back there too; Skip the look lets the run go on and
 * the card leaves the feed; a look the account cannot cover is refused, said, and the card stays as it was. Fakes only.
 */
final class FirstLookCardTest extends ScourjetHttpTestCase
{
    use CommittedSwitches;

    private FakeLlm $ai;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSwitches();
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->ai = new FakeLlm();
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir, $this->ai, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel')));
        ContentChecks::install(PolicyCheck::of(new ContentPolicy(new FakePolicyLlm([]), $this->tmpDir . '/policy'), false));
        AssistantProvider::set(null);
    }

    protected function tearDown(): void
    {
        ContentChecks::install(null);
        unset($_SERVER['HTTP_HX_REQUEST']);
        $this->restoreSwitches();
        parent::tearDown();
    }

    private function htmx(string $method, string $path, array $body = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $method === 'GET' ? $this->get($path) : $this->post($path, $body); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    private function feed(string $id): string
    {
        return $this->htmx('GET', '/datasets/' . $id . '/feed')->assertOk()->getBody();
    }

    private function state(string $id): SearchState
    {
        return SearchState::fromArray(RunServiceProvider::resolve()->getDataset($id)->search);
    }

    /** The first look's rows on the card: each its values and its actions' labels. @return list<string> */
    private static function lookRows(string $html): array
    {
        preg_match_all('#<tr id="pcs-[0-9a-f]+"[^>]*>(.*?)</tr>#s', $html, $m);
        return array_map(static fn(string $tr): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $tr)), ENT_QUOTES))), $m[1]);
    }

    public function test_while_the_look_runs_the_card_is_read_only_says_so_and_keeps_proceed_off_with_skip_beside_it(): void
    {
        $id = FirstLookStates::looking($this->tmpDir);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('data-plan-waits="look"', $page, 'the page knows a look runs (the feed comes again when it ends)');
        $this->assertMatchesRegularExpression('#<b>First look</b> <span>running · <span data-cc-run-rows>3 new rows</span> so far#', $page, 'the feed names the look, never as a run');
        $this->assertStringNotContainsString('Run 1', $page, 'nor anywhere else');
        $this->assertStringNotContainsString('Run 2', $page);
        $this->assertMatchesRegularExpression('#<div class="cc-said cc-plan"><span class="cc-who">The plan for the run</span><section class="plancard" id="plan-card" aria-labelledby="pc-title" data-plan-card>#', $page,
            'the card shows, read only');

        $feed = $this->feed($id);
        $this->assertStringContainsString('<h3 id="pc-title">Before the run</h3>', $feed, 'the look is no run of its own');
        $this->assertStringContainsString('<p class="hint">Nothing more runs until you proceed.</p>', $feed);
        $this->assertStringContainsString('<section class="pc-look" aria-labelledby="pc-look-t" aria-busy="true" data-pc-look="running">', $feed);
        $this->assertStringContainsString('<p class="pc-look-wait" role="status"><span class="spin" aria-hidden="true"></span><span>Taking a first look… <span class="hint">Up to 10 rows, 100 credits and $0.05 of AI.</span></span></p>', $feed);
        $this->assertStringContainsString('<button class="btn primary" type="submit" form="pc-go" disabled aria-describedby="pc-why">Proceed</button>', $feed);
        $this->assertStringContainsString('<p class="hint pc-why" id="pc-why">Proceed opens once the first look ends.</p>', $feed);
        $this->assertStringContainsString('<form class="inline" method="post" action="/datasets/' . $id . '/search/skip-look" hx-post="/datasets/' . $id . '/search/skip-look" hx-target="#wb-state" hx-swap="outerHTML" data-pc-skip-look><button class="btn ghost" type="submit" data-busy="Starting…">Skip the look</button></form>', $feed);
        $this->assertStringNotContainsString('class="pc-pen"', $feed, 'no line changes while it runs');
        $this->assertStringNotContainsString('name="start_right_away"', $feed);
        $this->assertMatchesRegularExpression('#id="pc-cost"><dt>Cost</dt><dd><span class="pc-price"><b class="n">About [\d,]+ credits#', $feed, 'the run after it is priced');

        // Proceed waits: approving now does nothing.
        $this->htmx('POST', '/datasets/' . $id . '/search/approve')->assertOk();
        $this->assertTrue(FirstLook::running($this->state($id)));
    }

    public function test_skip_the_look_lets_the_run_go_on_and_the_card_leaves_the_feed(): void
    {
        $id = FirstLookStates::looking($this->tmpDir);
        $out = $this->htmx('POST', '/datasets/' . $id . '/search/skip-look')->assertOk()->getBody();
        $this->assertStringContainsString('data-status="running" data-plan-waits="0"', $out, 'its state changes, so the feed comes again');
        $s = $this->state($id);
        $this->assertSame(['state' => FirstLook::SKIPPED], $s->sample);
        $this->assertStringNotContainsString('id="plan-card"', $this->feed($id), 'no card waits');
        $this->assertMatchesRegularExpression('#<b>First look</b> <span>running · <span data-cc-run-rows>3 new rows</span> so far#', $this->feed($id), 'its pass started as the look and says so; the run goes on after it');
    }

    public function test_once_the_look_ended_its_rows_show_with_cut_and_a_note_as_in_the_table_and_proceed_is_on(): void
    {
        $id = FirstLookStates::shown($this->tmpDir, 12);
        $feed = $this->feed($id);
        $this->assertStringContainsString('<h3 id="pc-title">Before the run</h3>', $feed);
        $this->assertStringContainsString('<p class="hint">The run starts when you proceed and keeps these rows.</p>', $feed);
        $this->assertMatchesRegularExpression('#<h4 class="pc-sec" id="pc-look-t">A first look <span class="pc-look-n">12 rows · [^<]*46 credits[^<]*</span></h4>#', $feed, 'what it found and spent');
        $rows = self::lookRows($feed);
        $this->assertCount(10, $rows, 'at most ten');
        $this->assertSame('Apify Website: apify.com · What it does: Web scraping and automation platform with ready-made actors · Open source: No ✕', $rows[0],
            'its values in the request\'s columns, each named, then Cut');
        $this->assertStringContainsString('<p class="hint">+2 more in the table.</p>', $feed);
        $this->assertStringContainsString('<thead class="sr-only"><tr><th scope="col">Name</th><th scope="col">Website, What it does, Open source</th><th scope="col">Actions</th></tr></thead>', $feed);
        // Each row: its ✎ (its own id) and Cut, as the table's.
        $row = RunServiceProvider::resolve()->rows($id)[0];
        $this->assertStringContainsString('<button type="button" id="pcsn-' . $row->id . '" class="rnote" data-row-note', $feed);
        $this->assertStringContainsString('<button type="button" title="Cut" aria-label="Cut" aria-pressed="false" hx-post="/datasets/' . $id . '/rows/mark" hx-vals=\'{&quot;ids[]&quot;:&quot;' . $row->id . '&quot;,&quot;mark&quot;:&quot;cut&quot;}\' hx-target="#wb-state" hx-swap="outerHTML">✕</button>', $feed);
        $this->assertStringContainsString('<button class="btn primary" type="submit" form="pc-go" data-busy="Starting…">Proceed</button>', $feed);
        $this->assertStringNotContainsString('Skip the look', $feed);
        $this->assertStringNotContainsString('data-pc-look-first', $feed, 'one look a session');
        $this->assertStringContainsString('data-editable', $feed, 'its lines change as on any card before a run');
        $this->assertMatchesRegularExpression('#<b>First look</b> <span>done · 12 rows#', $feed, 'its block in the feed');
        $this->assertStringNotContainsString('Run 2', $this->get('/datasets/' . $id)->getBody(), 'no run 2 anywhere: the run after it is run 1');

        // The page: the same rows in the table, under their own ids.
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertSame(1, substr_count($page, 'id="r-' . $row->id . '"'));
        $this->assertSame(1, substr_count($page, 'id="pcs-' . $row->id . '"'));
        $this->assertSame(1, substr_count($page, 'id="rn-' . $row->id . '"'));
        $this->assertSame(1, substr_count($page, 'id="pcsn-' . $row->id . '"'));
    }

    public function test_a_mark_on_a_look_row_puts_it_back_on_the_card_too(): void
    {
        $id = FirstLookStates::shown($this->tmpDir);
        $row = RunServiceProvider::resolve()->rows($id)[1];
        $out = $this->htmx('POST', '/datasets/' . $id . '/rows/mark', ['ids' => [$row->id], 'mark' => 'cut', 'reasons' => [$row->id => 'A proxy seller'], 'codes' => [$row->id => 'wrong_entity']])->assertOk()->getBody();
        $this->assertStringContainsString('<template><tr id="r-' . $row->id . '" hx-swap-oob="true"', $out, 'the table\'s row');
        $this->assertMatchesRegularExpression('#<template>\s*<tr id="pcs-' . $row->id . '" data-row-id="' . $row->id . '" class="cut" hx-swap-oob="true" title="Cut: [^"]+">#', $out, 'and the card\'s, struck through');
        $this->assertStringContainsString('aria-label="Restore"', (string) strstr($out, 'id="pcs-' . $row->id . '"'));
        $this->assertSame('cut', RunServiceProvider::resolve()->row($id, $row->id)->reviewState);
    }

    public function test_a_note_on_a_look_row_steers_as_a_note_does_and_its_pen_comes_back_on_the_card_too(): void
    {
        $id = FirstLookStates::shown($this->tmpDir);
        $row = RunServiceProvider::resolve()->rows($id)[4];
        $this->ai->pushExtract(['guidance' => 'Only tools that build tables from the web', 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
        $out = $this->htmx('POST', '/datasets/' . $id . '/steer', ['row' => $row->id, 'guidance' => 'Reads documents, not the web'])->assertOk()->getBody();
        $this->assertStringContainsString('data-cmp-ok', $out, 'saved as a note');
        $this->assertStringContainsString('<button type="button" id="rn-' . $row->id . '" class="rnote" data-row-note hx-swap-oob="true"', $out, 'the table\'s pen');
        $this->assertStringContainsString('<button type="button" id="pcsn-' . $row->id . '" class="rnote" data-row-note hx-swap-oob="true" aria-label="Note about this row" title="Reads documents, not the web" aria-pressed="true"', $out, 'and the card\'s, filled');
        $notes = array_column(RunServiceProvider::resolve()->steeringNotes($id), 'text');
        $this->assertSame(['About the row "Parseur" (parseur.com): Reads documents, not the web'], $notes, 'a steering note naming the row, as from the table');
    }

    public function test_the_card_offers_look_first_beside_proceed_and_takes_it_only_when_asked(): void
    {
        $id = FirstLookStates::offered($this->tmpDir);
        $this->assertSame([], RunServiceProvider::resolve()->runs($id), 'nothing ran');
        $feed = $this->feed($id);
        $this->assertStringContainsString('<h3 id="pc-title">Before we start</h3>', $feed);
        $this->assertStringNotContainsString('pc-look"', $feed, 'no look section');
        $this->assertStringContainsString('<form class="inline" method="post" action="/datasets/' . $id . '/search/look" hx-post="/datasets/' . $id . '/search/look" hx-target="#wb-state" hx-swap="outerHTML" data-pc-look-first><button class="btn ghost" type="submit" data-busy="Starting…" aria-describedby="pc-look-lim">Look first</button></form>', $feed,
            'secondary, beside Proceed');
        $this->assertStringContainsString('<button class="btn primary" type="submit" form="pc-go" data-busy="Starting…">Proceed</button>', $feed, 'Proceed stays primary');
        $this->assertSame(1, substr_count($feed, 'btn primary'));
        $this->assertStringContainsString('<p class="hint pc-why" id="pc-look-lim">Look first: up to 10 rows, 100 credits and $0.05 of AI.</p>', $feed);
        $this->assertNull(RunServiceProvider::resolve()->approvedPlan($id)->approvedAt);

        $out = $this->htmx('POST', '/datasets/' . $id . '/search/look')->assertOk()->getBody();
        $this->assertStringContainsString('data-plan-waits="look"', $out);
        $this->assertTrue(FirstLook::running($this->state($id)));
        $this->assertSame(FirstLook::CYCLE, RunServiceProvider::resolve()->runs($id)[0]->cycle);
        $this->assertNull(RunServiceProvider::resolve()->approvedPlan($id)->approvedAt, 'taking the look approves nothing');
        $this->htmx('POST', '/datasets/' . $id . '/search/look')->assertOk();
        $this->assertCount(1, RunServiceProvider::resolve()->runs($id), 'a second click takes no second look');
    }

    public function test_the_card_states_the_looks_bound_in_its_cost_words_on_either_edition(): void
    {
        $id = FirstLookStates::offered($this->tmpDir);
        $svc = RunServiceProvider::resolve();
        // Hosted: one credit figure, its page credits and its AI cap at the account's rate.
        $hosted = static fn(): \App\Lib\Harvester\Service\Spend\SpendPricing => new \App\Lib\Harvester\Service\Spend\SpendPricing(true,
            new \App\Lib\Account\Balance(30000, 'Plan', pricePerCreditUsd: 0.0002, aiMargin: 0.5));
        $look = (new \App\Lib\Harvester\Service\Workbook($svc, $hosted))->snapshot($id)['state']['look'];
        $this->assertSame([FirstLook::OFFERED, 'Up to 10 rows and 600 credits.', 'Look first: up to 10 rows and 600 credits.'], [$look['state'], $look['limits'], $look['offer']]);
        // Self-hosted: its credits and its AI in dollars.
        $self = static fn(): \App\Lib\Harvester\Service\Spend\SpendPricing => new \App\Lib\Harvester\Service\Spend\SpendPricing(false, null);
        $this->assertSame('Look first: up to 10 rows, 100 credits and $0.05 of AI.', (new \App\Lib\Harvester\Service\Workbook($svc, $self))->snapshot($id)['state']['look']['offer']);
    }

    public function test_a_look_the_account_cannot_cover_is_refused_said_and_the_card_stays(): void
    {
        $id = FirstLookStates::funds($this->tmpDir);
        $out = $this->htmx('POST', '/datasets/' . $id . '/search/look')->assertOk();
        $this->assertStringContainsString('The credits left do not cover a first look. Proceed works as before.', (string) $out->getHeader('HX-Trigger'));
        $this->assertSame([], RunServiceProvider::resolve()->runs($id));
        $feed = $this->feed($id);
        $this->assertStringContainsString('data-pc-look-first', $feed, 'the card as it was');
        $this->assertStringContainsString('<button class="btn primary" type="submit" form="pc-go" data-busy="Starting…">Proceed</button>', $feed);
    }

    public function test_cancel_while_the_look_runs_and_after_it_leaves_nothing_going(): void
    {
        // The row-kind net asks the AI as a stopped pass ends: these fakes have none.
        putenv(\App\Lib\Harvester\Parked::OFF_ENV . '=kind_net');
        foreach (['looking' => FirstLookStates::looking($this->tmpDir . '/a'), 'shown' => FirstLookStates::shown($this->tmpDir . '/b', 0, true)] as $when => $id) {
            RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir . ($when === 'looking' ? '/a' : '/b'), $this->ai, null,
                new class implements RunDispatcher { public function dispatch(string $runId): void {} }, new FileCancellationStore($this->tmpDir . '/cancel-' . $when)));
            $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
            $this->assertStringContainsString('data-cmd="cancel"', $page, $when . ': Cancel, as before any run');
            $out = $this->htmx('POST', '/datasets/' . $id . '/search/stop')->assertOk()->getBody();
            $this->assertStringContainsString('data-status="done" data-plan-waits="0"', $out, $when);
            $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
            $this->assertStringNotContainsString('id="plan-card"', $page, $when . ': no card');
            $this->assertMatchesRegularExpression('#<a class="running"[^>]*aria-label="0 running[^"]*" hidden>#', $page, $when . ': no "1 running"');
            $this->assertStringNotContainsString('class="cc-run live"', $page, $when . ': no run block going');
            $this->assertStringNotContainsString('Rules adjusted', $page, $when . ': no change for a next run');
            $this->assertArrayNotHasKey('self_check', RunServiceProvider::resolve()->getDataset($id)->stats, $when . ': no change for a next run');
            $this->assertMatchesRegularExpression('#<section id="wb-ready"[^>]* hidden#', $page, $when . ': no plan-ready line');
            $this->assertStringNotContainsString('Run 2', $page, $when);
            $this->assertStringNotContainsString('aria-busy="true"', $page, $when);
            $this->assertSame('done', $this->state($id)->status);
        }
    }
}
