<?php

namespace App\Test\Http;

use App\Controllers\SearchesController;
use App\Lib\Harvester\Domain\{TimeLimit, WorkspaceContext};
use App\Lib\Harvester\Service\{RunServiceFactory, RunServiceProvider};

class HomePageTest extends ScourjetHttpTestCase
{
    private function svc(): \App\Lib\Harvester\Service\RunService
    {
        $svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($svc);
        return $svc;
    }

    /** The install has a Ujeebu key: its credits are metered, so the composer asks past a number of them. */
    private function ujeebu(): void
    {
        (new \App\Lib\Settings\SettingsStore($this->tmpDir))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
    }

    public function test_without_ujeebu_the_composer_asks_past_no_credits(): void
    {
        // A self-hosted install on Serper and ScrapingBee (QA A-2): they bill in their own units, so no credit is metered.
        (new \App\Lib\Settings\SettingsStore($this->tmpDir))->save('default', ['connections' => [
            'serper' => ['adapter' => 'serper', 'key' => 'serper-key-1234567'], 'scrapingbee' => ['adapter' => 'scrapingbee', 'key' => 'bee-key-1234567'],
        ]]);
        $this->svc();
        $body = $this->get('/')->assertOk()->getBody();
        $this->assertStringNotContainsString('name="limits[ask_credits]"', $body);
        $this->assertStringNotContainsString('Ask me past', $body);
        $this->assertStringContainsString('name="limits[max_rows]"', $body);
        $this->assertStringContainsString("(form.elements['limits[ask_credits]'] || {}).value", $body, 'the draft is kept without it');
    }

    public function test_root_renders_home_composer_not_redirect(): void
    {
        $this->ujeebu();
        $this->svc();
        $this->get('/')
             ->assertOk()
             ->assertSee('What list do you need?')
             ->assertSee('action="/searches"')
             ->assertSee('name="prompt"')
             ->assertSee('name="template_hint"')
             ->assertSee('name="limits[max_rows]"')
             ->assertSee('name="limits[ask_credits]"');
    }

    public function test_the_page_is_one_line_then_the_request_box_with_no_hero_buttons(): void
    {
        $this->svc();
        $body = $this->get('/')->assertOk()->getBody();
        // The one line, then the request box on its band (mocks of 2026-12-07: the home page's design).
        $this->assertMatchesRegularExpression('#<section class="sx-hero" aria-labelledby="sx-title">\s*<h1 id="sx-title">What list do you need\?</h1>\s*</section>\s*'
            . '<form method="post" action="/searches" id="composerForm" class="sx-now">\s*<div class="wl-comp sx-comp">#', $body);
        // No lede, no "Start a search" or "Your searches" buttons: the box is the start.
        $this->assertStringNotContainsString('class="lede"', $body);
        $this->assertStringNotContainsString('heroStart', $body);
        $this->assertStringNotContainsString('Start a search', $body);
        // Your searches stays in the nav.
        $this->assertMatchesRegularExpression('#<a[^>]*href="/searches"[^>]*>Searches</a>#', $body);
        // The request box is labelled for screen readers; the examples are a labelled group.
        $this->assertStringContainsString('<label class="sr-only" for="prompt">What do you want to find?</label>', $body);
        $this->assertStringContainsString('<div class="sx-tries" role="group" aria-label="Examples">', $body);
        // One orange action: Start.
        $this->assertSame(1, preg_match_all('#class="btn primary#', $body));
    }

    public function test_start_button_is_disabled_until_text_and_prompt_is_required(): void
    {
        $this->svc();
        $body = $this->get('/')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<textarea[^>]*\brequired\b#', $body);
        $this->assertMatchesRegularExpression('#<button[^>]*id="go"[^>]*\bdisabled\b#', $body);
    }

    public function test_home_hides_recent_block_without_searches(): void
    {
        $this->svc();
        // Before any search: Your searches is an empty state that names the examples, never a list.
        $body = $this->get('/')->assertOk()->getBody();
        $this->assertStringContainsString('<h2 id="sx-list-h">Your searches</h2>', $body);
        $this->assertStringContainsString('<p><b>No searches yet</b></p>', $body, 'self-hosted: no examples page to name');
        $this->assertStringNotContainsString('class="sx-row"', $body);
        $this->assertStringNotContainsString('All searches', $body);
    }

    public function test_home_lists_recent_searches(): void
    {
        $svc = $this->svc();
        $svc->createFromPrompt(WorkspaceContext::default(), 'Dentists in Lisbon');
        $body = $this->get('/')->assertOk()->getBody();
        $this->assertStringContainsString('<h2 id="sx-list-h">Your searches</h2>', $body);
        $this->assertStringContainsString('Dentists in Lisbon', $body);
        $this->assertStringContainsString('<a class="btn ghost sm" href="/searches">All searches</a>', $body);
        $this->assertStringNotContainsString('No searches yet', $body);
        // After a first search, the examples are chips.
        $this->assertSame(4, preg_match_all('#<button class="wl-idea" type="button" data-ex="#', $body));
    }

    public function test_example_cards_do_not_submit(): void
    {
        $this->svc();
        $body = $this->get('/')->assertOk()->getBody();
        // Before any search, cards: each its kind of list and its request, as typed.
        $this->assertSame(4, preg_match_all('#<button class="sx-try" type="button" data-ex="#', $body));
        $this->assertStringContainsString('<span class="sx-try-k">Local businesses</span><span class="sx-try-say">Vegan restaurants in Berlin with rating and website</span>', $body);
        $this->assertSame(0, preg_match_all('#<button[^>]*data-ex[^>]*type="submit"#', $body));
    }

    public function test_example_cards_only_hint_templates_that_exist(): void
    {
        $this->svc();
        $body = $this->get('/')->assertOk()->getBody();
        preg_match_all('#data-template="([^"]*)"#', $body, $m);
        $keys = array_map(static fn($t) => $t->key, \App\Lib\Harvester\Service\RunServiceProvider::resolve()->templates());
        foreach (array_filter($m[1]) as $hint) {
            $this->assertContains($hint, $keys);
        }
        $this->assertStringContainsString('data-template="starter-products"', $body);
    }

    public function test_examples_are_international_and_the_composer_placeholder_is_one_of_them(): void
    {
        $this->svc();
        $body = $this->get('/')->assertOk()->getBody();
        foreach ([
            'Vegan restaurants in Berlin with rating and website',
            'Prices of the iPhone 17 Pro 256 GB at major US and UK retailers',
            'Remote data-engineering jobs in Europe posted this week',
            'Tech conferences in Europe in 2027 with dates and ticket price',
        ] as $prompt) {
            $this->assertStringContainsString('data-ex="' . $prompt . '"', $body);
        }
        $this->assertStringContainsString('placeholder="Vegan restaurants in Berlin with rating and website"', $body);
        $this->assertDoesNotMatchRegularExpression('/Morocc|Maroc|Casablanca|Rabat|argan/i', $body);
    }

    public function test_the_berlin_example_hints_no_template_that_would_demand_a_phone(): void
    {
        $this->svc();
        $body = $this->get('/')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#data-ex="Vegan restaurants in Berlin[^"]*" data-template=""#', $body);
    }

    public function test_updated_time_is_shown_in_utc_whatever_zone_the_date_was_stored_in(): void
    {
        $svc = $this->svc();
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'Zone check');
        $state = \App\Lib\Harvester\Domain\SearchState::fresh([])->with(['status' => 'done'])->toArray();
        $state['startedAt'] = (new \DateTimeImmutable('now', new \DateTimeZone('+13:00')))->format('c');   // the same instant, 13h ahead
        $svc->updateDataset($ds->id, ['search' => $state]);

        $this->get('/')->assertOk()->assertSee('<span class="sx-when">Today, ' . gmdate('H:i') . '</span>', false);
    }

    public function test_empty_error_is_shown(): void
    {
        $this->svc();
        $this->get('/?error=empty')->assertOk()->assertSee('Describe what you want to find.');
    }

    public function test_post_blank_prompt_redirects_home_with_error(): void
    {
        $this->svc();
        $this->post('/searches', ['prompt' => '   '])->assertRedirect('/?error=empty');
    }

    public function test_post_prompt_creates_search_and_redirects(): void
    {
        $svc = $this->svc();
        $res = $this->post('/searches', [
            'prompt' => 'Dentists in Casablanca', 'template_hint' => 'dentists-lisbon',
            'limits' => ['max_rows' => '1,200', 'ask_credits' => '750'],
        ]);
        $list = $svc->datasets(WorkspaceContext::default());
        $this->assertCount(1, $list);
        $ds = $list[0];
        $res->assertRedirect('/datasets/' . $ds->id);
        $this->assertSame('Dentists in Casablanca', $ds->objective);
        $this->assertSame(1200, $ds->search['limits']['max_rows']);
        $this->assertSame(750, $ds->search['limits']['ask_credits']);
    }

    public function test_the_composer_offers_the_run_time_limit_as_a_free_form_time_showing_20_min(): void
    {
        $this->ujeebu();
        $this->svc();
        $body = $this->get('/')->assertOk()->getBody();
        $this->assertStringContainsString('<label class="sx-opt">Stop after <input class="n t" type="text" name="limits[stop_after]" value="20 min" size="7" maxlength="24" '
            . 'placeholder="20 min" autocomplete="off" aria-label="Stop after, a time from 1 minute to 72 hours"></label>', $body);
        // After the other two limits, before Start.
        $this->assertMatchesRegularExpression('#name="limits\[max_rows\]".*name="limits\[ask_credits\]".*name="limits\[stop_after\]".*id="go"#s', $body);
        // A refused start brings its time back, in the form's words; one out of bounds shows the default.
        $this->assertStringContainsString('name="limits[stop_after]" value="1 h 30 min"', $this->get('/?error=empty&max_seconds=5400')->getBody());
        $this->assertStringContainsString('name="limits[stop_after]" value="72 h"', $this->get('/?error=empty&max_seconds=259200')->getBody());
        $this->assertStringContainsString('name="limits[stop_after]" value="20 min"', $this->get('/?error=empty&max_seconds=999999')->getBody());
    }

    public function test_a_start_left_at_20_min_sets_no_time_limit_and_keeps_the_default(): void
    {
        $svc = $this->svc();
        foreach ([['max_seconds' => '1200'], [], ['stop_after' => '20 min'], ['stop_after' => '']] as $i => $limits) {
            $this->post('/searches', ['prompt' => 'Dentists in Casablanca ' . $i, 'limits' => ['max_rows' => '50'] + $limits])->assertRedirect();
        }
        $list = $svc->datasets(WorkspaceContext::default());
        $this->assertCount(4, $list);
        foreach ($list as $ds) {
            $this->assertArrayNotHasKey('max_seconds', $ds->budget, 'the default is not saved as a choice');
            $this->assertArrayNotHasKey(TimeLimit::SET_KEY, $ds->budget);
            $this->assertFalse(TimeLimit::isSet($ds->budget));
            $this->assertSame(TimeLimit::DEFAULT_SECONDS, TimeLimit::ofBudget($ds->budget));
            $this->assertSame(1200, $ds->search['limits']['max_seconds']);
        }
    }

    public function test_a_start_with_1_h_saves_3600_seconds_marked_as_chosen(): void
    {
        $svc = $this->svc();
        $res = $this->post('/searches', ['prompt' => 'Dentists in Casablanca', 'limits' => ['max_rows' => '50', 'ask_credits' => '750', 'max_seconds' => '3600']]);
        $ds = $svc->datasets(WorkspaceContext::default())[0];
        $res->assertRedirect('/datasets/' . $ds->id);
        $this->assertSame([3600, true], [$ds->budget['max_seconds'], $ds->budget[TimeLimit::SET_KEY]]);
        $this->assertSame(3600, TimeLimit::ofBudget($ds->budget));
        $this->assertSame(3600, $ds->search['limits']['max_seconds']);
        $this->assertSame(50, $ds->search['limits']['max_rows'], 'the other limits as before');
        // Typed in free form, and the bounds too: a minute and 72 hours.
        foreach (['A minute' => '1 min', 'Ninety minutes' => '1h30', 'Three days' => '72h', 'Forty-five' => '45'] as $prompt => $typed) {
            $this->post('/searches', ['prompt' => $prompt, 'limits' => ['stop_after' => $typed]])->assertRedirect();
        }
        $this->post('/searches', ['prompt' => 'A script', 'limits' => ['max_seconds' => '86400']])->assertRedirect();
        $by = [];
        foreach ($svc->datasets(WorkspaceContext::default()) as $d) { $by[$d->objective] = $d->budget['max_seconds'] ?? null; }
        $want = ['A minute' => 60, 'Ninety minutes' => 5400, 'Three days' => 259200, 'Forty-five' => 2700, 'A script' => 86400];
        $got = array_intersect_key($by, $want);
        ksort($want); ksort($got);
        $this->assertSame($want, $got);
    }

    public function test_a_time_limit_it_cannot_read_or_out_of_a_minute_to_72_hours_is_refused_and_nothing_is_made(): void
    {
        $svc = $this->svc();
        foreach (['30 s', '73 h', '0', '-60', 'soon', '4 days', '1:75'] as $bad) {
            $this->post('/searches', ['prompt' => 'Dentists in Casablanca', 'limits' => ['max_rows' => '50', 'stop_after' => $bad]])
                ->assertRedirect('/?error=time_limit&prompt=Dentists%20in%20Casablanca&max_rows=50&stop_after=' . rawurlencode($bad));
        }
        foreach (['59', '259201', '1200.5', '20 min'] as $bad) {
            $this->post('/searches', ['prompt' => 'Dentists in Casablanca', 'limits' => ['max_rows' => '50', 'max_seconds' => $bad]])
                ->assertRedirect('/?error=time_limit&prompt=Dentists%20in%20Casablanca&max_rows=50');
        }
        $this->post('/searches', ['prompt' => 'Dentists in Casablanca', 'limits' => ['stop_after' => ['3600']]])
            ->assertRedirect('/?error=time_limit&prompt=Dentists%20in%20Casablanca');
        $this->assertSame([], $svc->datasets(WorkspaceContext::default()), 'no search was made');
        $home = $this->get('/?error=time_limit&prompt=Dentists%20in%20Casablanca&max_rows=50&stop_after=73%20h')->assertOk()->getBody();
        $this->assertStringContainsString('Give a time from 1 minute to 72 hours, like 45 min or 6 h.', $home);
        $this->assertStringContainsString('name="limits[max_rows]" value="50"', $home);
        $this->assertStringContainsString('name="limits[stop_after]" value="73 h"', $home, 'what was typed, to correct');
        $this->assertStringContainsString('aria-invalid="true"', $home);
    }

    public function test_a_refused_start_carries_a_chosen_time_limit_back_and_leaves_the_default_out(): void
    {
        $this->assertSame('/?error=llm_budget&prompt=p&max_rows=50&max_seconds=3600',
            SearchesController::backUrl('llm_budget', ['prompt' => 'p', 'limits' => ['max_rows' => '50', 'max_seconds' => '3600']]));
        $this->assertSame('/?error=llm_budget&prompt=p', SearchesController::backUrl('llm_budget', ['prompt' => 'p', 'limits' => ['max_seconds' => '1200']]));
        $this->assertSame('/?error=llm_budget&prompt=p', SearchesController::backUrl('llm_budget', ['prompt' => 'p', 'limits' => ['max_seconds' => '59']]));
        $this->assertSame('/?error=llm_budget&prompt=p&max_seconds=7200', SearchesController::backUrl('llm_budget', ['prompt' => 'p', 'limits' => ['stop_after' => '2 h']]));
        $this->assertSame('/?error=llm_budget&prompt=p', SearchesController::backUrl('llm_budget', ['prompt' => 'p', 'limits' => ['stop_after' => '20 min']]));
    }

    public function test_post_prompt_is_refused_once_the_monthly_llm_budget_is_spent(): void
    {
        $svc = $this->svc();
        (new \App\Lib\Settings\SettingsStore($this->tmpDir))->save('default', ['llm' => ['budget_monthly_usd' => 1]]);
        $old = $svc->createCustomDataset(WorkspaceContext::default(), 'earlier', [['name' => 'name', 'type' => 'string']]);
        (new \App\Lib\Harvester\Repository\File\FileCostRepository($this->tmpDir . '/cost'))->record(
            new \App\Lib\Harvester\Domain\CostEntry(bin2hex(random_bytes(8)), $old->id, 'r0', 'LLM', 'llm:tokens', 1500.0, date('Y-m-d\TH:i:s\Z')));

        $this->post('/searches', ['prompt' => 'Dentists in Casablanca'])->assertRedirect('/?error=llm_budget&prompt=Dentists%20in%20Casablanca');
        $this->assertCount(1, $svc->datasets(WorkspaceContext::default()), 'no search was created');
        $this->get('/?error=llm_budget')->assertOk()->assertSee('Monthly LLM budget reached');
    }

    public function test_post_unknown_template_hint_is_ignored(): void
    {
        $svc = $this->svc();
        $this->post('/searches', ['prompt' => 'Anything', 'template_hint' => 'no-such-template'])->assertRedirect();
        $this->assertCount(1, $svc->datasets(WorkspaceContext::default()));
    }

    public function test_projects_redirects_to_searches(): void
    {
        $this->svc();
        $this->get('/projects')->assertRedirect('/searches');
    }

    public function test_projects_new_redirects_home(): void
    {
        $this->svc();
        $this->get('/projects/new')->assertRedirect('/');
    }

    public function test_a_recent_row_has_its_name_state_rows_spend_and_time_in_the_lists_columns(): void
    {
        $svc = $this->svc();
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'Row layout search');
        $body = $this->get('/')->assertOk()->getBody();
        // What it spent is in its page's words (SpendSummary through SpendRoot), without "Spent": the column says it.
        $this->assertMatchesRegularExpression('#<a class="sx-row" href="/datasets/' . $ds->id . '" data-search-id="' . $ds->id . '"( hx-get="[^"]+" hx-trigger="every 5s" hx-swap="outerHTML")?>\s*'
            . '<span class="sx-name"><b title="Row layout search">Row layout search</b>.*?</span>\s*'
            . '<span class="sx-st"><i class="sx-pill [a-z]+">[^<]+</i></span>\s*'
            . '<span class="sx-num"><span class="n">0</span><span class="u"> rows</span></span>\s*'
            . '<span class="sx-spent" data-search-spend>Nothing spent yet</span>\s*'
            . '<span class="sx-when">[^<]*</span>#s', $body);
        $this->assertStringContainsString('<div class="sx-th" aria-hidden="true"><span>search</span><span>status</span><span class="r">rows</span><span class="sx-c-spent">spent</span><span class="r">updated</span><span></span></div>', $body);
    }

    public function test_home_lists_the_six_latest_and_says_how_many_there_are(): void
    {
        $svc = $this->svc();
        for ($i = 1; $i <= 8; $i++) { $svc->createFromPrompt(WorkspaceContext::default(), 'Search number ' . $i); }
        $body = $this->get('/')->assertOk()->getBody();
        $this->assertSame(\App\Controllers\HomeController::RECENT, substr_count($body, 'class="sx-row"'));
        $this->assertSame(6, \App\Controllers\HomeController::RECENT);
        $this->assertStringContainsString('<div class="sx-foot"><span><b>6</b> of 8</span><a class="btn ghost sm" href="/searches">All searches</a></div>', $body);
    }

    public function test_an_active_row_refreshes_itself_in_homes_look(): void
    {
        $svc = $this->svc();
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), 'Polling row');
        $svc->updateDataset($ds->id, ['search' => \App\Lib\Harvester\Domain\SearchState::fresh([])->with(['status' => 'running'])->toArray()]);
        $this->assertStringContainsString('hx-get="/searches/' . $ds->id . '/row?on=home" hx-trigger="every 5s"', $this->get('/')->getBody());
        $row = $this->get('/searches/' . $ds->id . '/row?on=home')->assertOk()->getBody();
        $this->assertStringStartsWith('<a class="sx-row"', ltrim($row));
        $this->assertStringContainsString('<i class="sx-pill run">Running</i>', $row);
        $this->assertStringNotContainsString('class="srow', $row, 'not the Searches page\'s row');
    }

    public function test_composer_offers_optional_columns_as_a_tag_input(): void
    {
        $this->svc();
        $body = $this->get('/')->assertOk()->getBody();
        $this->assertStringContainsString('<button type="button" class="sx-opt" id="colToggle" aria-expanded="false" aria-controls="colBox"', $body);
        $this->assertMatchesRegularExpression('#<div class="sx-cols" id="colBox" role="group" aria-label="Columns" hidden>\s*<input type="text" id="colInput"#', $body);
        $this->assertStringContainsString('placeholder="Add a column, then Enter"', $body);
    }
}
