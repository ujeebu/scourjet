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
             ->assertSee('Describe the data. Get the dataset.')
             ->assertSee('action="/searches"')
             ->assertSee('name="prompt"')
             ->assertSee('name="template_hint"')
             ->assertSee('name="limits[max_rows]"')
             ->assertSee('name="limits[ask_credits]"');
    }

    public function test_the_composer_is_the_hero_with_no_hero_buttons(): void
    {
        $this->svc();
        $body = $this->get('/')->assertOk()->getBody();
        // The headline and a one-line lede, then the New search box inside the hero.
        $this->assertMatchesRegularExpression('#<div class="hero">\s*<h1>Describe the data\. Get the dataset\.</h1>\s*'
            . '<p class="lede">Say what you need from the public web and which columns\. ScourJet returns rows, each value linked to the page it came from\.</p>\s*'
            . '<form method="post" action="/searches" id="composerForm" class="hgrid">#', $body);
        // No side paragraph, no "Start a search" or "Your searches" buttons: the box is the start.
        $this->assertStringNotContainsString('hero-side', $body);
        $this->assertStringNotContainsString('heroStart', $body);
        $this->assertStringNotContainsString('Start a search', $body);
        $this->assertStringNotContainsString('<a class="textbtn" href="/searches">', $body);
        // Your searches stays in the nav.
        $this->assertMatchesRegularExpression('#<a[^>]*href="/searches"[^>]*>Searches</a>#', $body);
        // The card's title is kept for screen readers; the examples are a labelled group of chips.
        $this->assertStringContainsString('<div class="c-head sr-only"><h3>New search</h3><span>Enter to start</span></div>', $body);
        $this->assertStringContainsString('<div class="stack" role="group" aria-label="Examples">', $body);
        // One orange action: Start.
        $this->assertSame(1, preg_match_all('#class="btn primary"#', $body));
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
        $this->get('/')->assertOk()->assertDontSee('Your searches</h3>');
    }

    public function test_home_lists_recent_searches(): void
    {
        $svc = $this->svc();
        $svc->createFromPrompt(WorkspaceContext::default(), 'Dentists in Lisbon');
        $this->get('/')->assertOk()->assertSee('Your searches</h3>')->assertSee('Dentists in Lisbon');
    }

    public function test_example_cards_do_not_submit(): void
    {
        $this->svc();
        $body = $this->get('/')->assertOk()->getBody();
        $this->assertSame(4, preg_match_all('#<button class="idea" type="button" data-ex="#', $body));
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

        $this->get('/')->assertOk()->assertSee('Updated ' . gmdate('H:i'));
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
        $this->assertStringContainsString('<label class="limit">Stop after <input class="n t" type="text" name="limits[stop_after]" value="20 min" size="7" maxlength="24" '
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

    public function test_recent_row_puts_state_pill_and_updated_time_on_one_line_under_the_name(): void
    {
        $svc = $this->svc();
        $svc->createFromPrompt(WorkspaceContext::default(), 'Row layout search');
        $body = $this->get('/')->assertOk()->getBody();
        // What it spent goes under that line, in its page's words (SpendSummary through SpendRoot).
        $this->assertMatchesRegularExpression('#<span class="t"><b title="Row layout search">Row layout search</b><small><span class="st[^"]*">[^<]+</span>(<span class="meta">[^<]*</span>)*</small>'
            . '<small class="t-spend" data-search-spend>Nothing spent yet</small></span>#', $body);
    }

    public function test_composer_offers_optional_columns_as_a_tag_input(): void
    {
        $this->svc();
        $body = $this->get('/')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<details[^>]*class="[^"]*\bcolumns\b[^"]*"[^>]*>\s*<summary>Columns \(optional\)</summary>#', $body);
        $this->assertStringContainsString('id="colInput"', $body);
        $this->assertStringContainsString('Type a column name and press Enter', $body);
    }
}
