<?php

namespace App\Test\Http;

use App\Lib\Harvester\Service\{RunServiceProvider, RunServiceFactory};
use App\Lib\Harvester\Domain\WorkspaceContext;

class CostsPageTest extends ScourjetHttpTestCase
{
    public function test_usage_page_renders_with_no_data(): void
    {
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
        $this->get('/usage')->assertOk()->assertSee('Usage')->assertSee('By provider');
    }

    public function test_usage_day_and_month_bounds_are_utc(): void
    {
        $tz = date_default_timezone_get();
        date_default_timezone_set('Pacific/Kiritimati');   // UTC+14: local dates run a day ahead of the cost stamps
        try {
            $now = (int) strtotime('2026-11-30T20:00:00Z');
            $entries = [
                ['provider' => 'engine', 'credits' => 5.0, 'ts' => '2026-11-30T19:00:00Z'],
                ['provider' => 'engine', 'credits' => 3.0, 'ts' => '2026-11-17T01:00:00Z'],
                ['provider' => 'LLM', 'credits' => 1500.0, 'ts' => '2026-11-30T19:00:00Z'],
                ['provider' => 'LLM', 'credits' => 700.0, 'ts' => '2026-10-31T23:00:00Z'],
            ];
            $daily = \App\Controllers\CostsController::dailyCredits($entries, $now);
            $this->assertCount(14, $daily);
            $this->assertSame(['day' => '2026-11-30', 'credits' => 5.0], $daily[13], 'today is the UTC day the spend is stamped with');
            $this->assertSame(['day' => '2026-11-17', 'credits' => 3.0], $daily[0]);
            $this->assertSame(1500.0, \App\Controllers\CostsController::llmMonthToDate($entries, $now), 'the UTC month');
        } finally {
            date_default_timezone_set($tz);
        }
    }

    public function test_usage_page_lists_datasets(): void
    {
        $svc = RunServiceFactory::fileBacked($this->tmpDir);
        $svc->createDataset(WorkspaceContext::default(), 'dentists-lisbon', 'Find dentists');
        RunServiceProvider::set($svc);
        // a dataset with no runs has a zero ledger; the page still renders its row or a zero total
        $this->get('/usage')->assertOk()->assertSee('By provider'); // section heading present
    }

    public function test_costs_redirects_to_usage_keeping_the_project_filter(): void
    {
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
        $this->get('/costs')->assertRedirect('/usage');
        $saved = $_GET;
        try {
            $_GET = ['dataset' => 'abc'];
            $this->get('/costs?dataset=abc')->assertRedirect('/usage?dataset=abc');
        } finally {
            $_GET = $saved;
        }
    }

    /** @return list<string> dataset ids */
    private function seedSearches(int $n): array
    {
        $svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($svc);
        $costs = new \App\Lib\Harvester\Repository\File\FileCostRepository($this->tmpDir . '/cost');
        $ids = [];
        for ($i = 1; $i <= $n; $i++) {
            $ds = $svc->createCustomDataset(WorkspaceContext::default(), sprintf('Search %02d', $i), [['name' => 'name', 'type' => 'string']]);
            $ids[] = $ds->id;
            $costs->record(new \App\Lib\Harvester\Domain\CostEntry(bin2hex(random_bytes(8)), $ds->id, 'r1', 'engine', 'scrape', (float) $i * 10, date('Y-m-d\TH:i:s\Z')));
        }
        // The lowest spender also has an LLM bill: 1500 ledger credits is $1.50.
        $costs->record(new \App\Lib\Harvester\Domain\CostEntry(bin2hex(random_bytes(8)), $ids[0], 'r1', 'LLM', 'llm:tokens', 1500.0, date('Y-m-d\TH:i:s\Z')));
        return $ids;
    }

    public function test_credits_list_shows_top_ten_biggest_first_with_a_show_all_toggle(): void
    {
        $this->seedSearches(60);
        $body = $this->get('/usage')->assertOk()->getBody();

        $this->assertSame(60, preg_match_all('#class="sj-cost-ds dsrow"#', $body));
        $this->assertSame(50, preg_match_all('#class="sj-cost-ds dsrow"[^>]*data-cost-extra="1" hidden#', $body));
        $this->assertStringContainsString('Show all 60 searches', $body);
        $list = substr($body, strpos($body, 'id="sj-cost-list"'));
        $this->assertLessThan(strpos($list, '>Search 59<'), strpos($list, '>Search 60<'), 'biggest spender first');
        $this->assertLessThan(strpos($list, '>Search 01<'), strpos($list, '>Search 11<'));
    }

    public function test_credits_list_has_a_filter_and_scrolls_once_long(): void
    {
        $this->seedSearches(60);
        $body = $this->get('/usage')->assertOk()->getBody();
        $this->assertStringContainsString('id="sj-cost-list-filter"', $body);
        $this->assertStringContainsString('type="search"', $body);
        $this->assertStringContainsString('data-name="search 07"', $body);
        $this->assertStringContainsString('class="costlist scroll"', $body);
    }

    public function test_short_credits_list_has_no_toggle_and_does_not_scroll(): void
    {
        $this->seedSearches(4);
        $body = $this->get('/usage')->assertOk()->getBody();
        $this->assertStringNotContainsString('id="sj-cost-showall"', $body);
        $this->assertStringNotContainsString('costlist scroll', $body);
    }

    public function test_each_row_shows_credits_and_llm_cost_and_a_totals_row(): void
    {
        $this->seedSearches(3);
        $body = $this->get('/usage')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<span class="num n credits">10 credits</span>\s*<span class="num n llm">\$1\.50</span>#', $body);
        $this->assertMatchesRegularExpression('#<span class="num n credits">20 credits</span>\s*<span class="num n llm">\$0\.00</span>#', $body);
        $this->assertStringContainsString('class="totalrow"', $body);
        $this->assertMatchesRegularExpression('#Total <small>· 3 searches</small></span><span class="num n credits">60 credits</span><span class="num n llm">\$1\.50</span>#', $body);
    }

    /**
     * A dataset with $n runs (all stored as cycle 1, as an older record's passes are), one day apart, and the first one's 10
     * rows (a run alone with its number counts its rows as the table has them; runs sharing one say their summaries).
     */
    private function seedCycles(int $n): string
    {
        $svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($svc);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Rabat', [['name' => 'name', 'type' => 'string']]);
        $rows = new \App\Lib\Harvester\Repository\File\FileRowRepository($this->tmpDir . '/rows');
        for ($r = 0; $r < 10; $r++) {
            $rows->saveWithNextRev(new \App\Lib\Harvester\Domain\DatasetRow("row$r", $ds->id, 1, ['name' => "Dentist $r"], [], [], 50, 'pending', null, "name:$r"));
        }
        $runs = new \App\Lib\Harvester\Repository\File\FileRunRepository($this->tmpDir . '/runs');
        for ($i = 1; $i <= $n; $i++) {
            $day = sprintf('2026-10-%02d', $i);
            $runs->save(new \App\Lib\Harvester\Domain\Run(
                bin2hex(random_bytes(8)), $ds->id, 'pv1', 1, \App\Lib\Harvester\Domain\RunStatus::Complete,
                $day . 'T10:00:00Z', $day . 'T11:00:00Z', ['newRows' => $i * 10], null,
            ));
        }
        return $ds->id;
    }

    /** @return array{0:string, 1:list<string>} the chart's HTML and its cycle labels (blank ones dropped) */
    private function cycleChart(): array
    {
        $body = $this->get('/usage')->assertOk()->getBody();
        $at = strpos($body, '<h3>New rows per run</h3>');
        $this->assertNotFalse($at);
        $chart = substr($body, $at, (int) strpos($body, '<!-- Breakdown', $at) - $at);
        $this->assertSame(0, preg_match('/style="[^"]*(#[0-9a-fA-F]{3,6}|rgba?\(|background|color)/', $chart), 'no inline colours in the chart');
        preg_match_all('#<span class="cl n">([^<]*)</span>#', $chart, $m);
        return [$chart, array_values(array_filter($m[1], static fn($l) => $l !== ''))];
    }

    public function test_per_cycle_chart_with_no_cycles_is_an_empty_note(): void
    {
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
        [$chart, $labels] = $this->cycleChart();
        $this->assertStringContainsString('class="emptynote"', $chart);
        $this->assertStringContainsString('No runs yet.', $chart);
        $this->assertStringNotContainsString('class="cbars', $chart, 'no empty box');
        $this->assertSame([], $labels);
    }

    public function test_per_cycle_chart_with_one_cycle_is_one_narrow_labelled_bar(): void
    {
        $this->seedCycles(1);
        [$chart, $labels] = $this->cycleChart();
        $this->assertSame(1, preg_match_all('#<div class="cb"#', $chart));
        $this->assertSame(['1'], $labels, 'one label, not "c1 c1"');
        $this->assertStringContainsString('title="Run 1, 2026-10-01: 10 new rows"', $chart);
        $this->assertStringContainsString('<b class="cv n">10</b>', $chart);
        $this->assertStringNotContainsString('c1', strip_tags($chart));
        $this->assertMatchesRegularExpression('/\.cbars \.cb \{[^}]*max-width: 36px/', (string) file_get_contents(dirname(__DIR__, 2) . '/app/Static/css/sj.css'), 'a bar never fills the card');
    }

    public function test_per_cycle_chart_counts_the_rows_the_table_has_never_the_leads_held_past_the_row_limit(): void
    {
        // The run stored 17 (its summary's newRows): 8 results, 8 leads held past the row limit, 1 cut by the person.
        $svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($svc);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Bike shops in Utrecht', [['name' => 'name', 'type' => 'string']]);
        $rows = new \App\Lib\Harvester\Repository\File\FileRowRepository($this->tmpDir . '/rows');
        for ($i = 0; $i < 17; $i++) {
            [$state, $reason, $notes] = match (true) {
                $i < 8 => ['pending', null, []],
                $i < 16 => ['cut', \App\Lib\Harvester\Service\RelevanceCuts::HELD, [\App\Lib\Harvester\Service\RelevanceCuts::HELD_NOTE => ['cut' => true]]],
                default => ['cut', 'not a repair shop', []],
            };
            $rows->saveWithNextRev(new \App\Lib\Harvester\Domain\DatasetRow("b$i", $ds->id, 1, ['name' => "Shop $i"], [], [], 50, $state, $reason, "name:$i", notes: $notes));
        }
        (new \App\Lib\Harvester\Repository\File\FileRunRepository($this->tmpDir . '/runs'))->save(new \App\Lib\Harvester\Domain\Run(
            'run1', $ds->id, 'pv1', 1, \App\Lib\Harvester\Domain\RunStatus::Complete, '2026-12-02T09:00:00Z', '2026-12-02T09:01:00Z', ['newRows' => 17], null));
        [$chart] = $this->cycleChart();
        $this->assertStringContainsString('title="Run 1, 2026-12-02: 8 new rows"', $chart);
        $this->assertStringContainsString('<b class="cv n">8</b>', $chart);
    }

    public function test_per_cycle_chart_with_twelve_cycles_numbers_each_bar_once(): void
    {
        $this->seedCycles(12);
        [$chart, $labels] = $this->cycleChart();
        $this->assertSame(12, preg_match_all('#<div class="cb"#', $chart));
        $this->assertSame(array_map('strval', range(1, 12)), $labels, 'every cycle numbered in run order, even though all are stored as cycle 1');
        $this->assertSame($labels, array_values(array_unique($labels)), 'no duplicate labels');
        $this->assertStringContainsString('<i style="height:100%"><b class="cv n">120</b></i>', $chart);
        $this->assertStringContainsString('2026-10-01 to 2026-10-12', $chart);
    }

    public function test_per_cycle_chart_with_many_cycles_thins_its_labels(): void
    {
        $this->seedCycles(28);
        [$chart, $labels] = $this->cycleChart();
        $this->assertSame(28, preg_match_all('#<div class="cb"#', $chart));
        $this->assertLessThanOrEqual(15, count($labels));
        $this->assertSame('1', $labels[0]);
        $this->assertSame('28', end($labels));
        $this->assertSame($labels, array_values(array_unique($labels)));
        $this->assertStringContainsString('class="cbars"', $chart, 'too many to print every value');
    }

    public function test_provider_share_bar_is_soft_not_a_black_block(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Static/css/sj.css');
        $this->assertMatchesRegularExpression('/\.pc0 \{ background: var\(--grey-2\); \}/', $css, 'the largest share is a soft neutral');
        $this->assertDoesNotMatchRegularExpression('/\.pc0 \{[^}]*var\(--ink\)/', $css);
        $this->seedSearches(2);
        $body = $this->get('/usage')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<div class="pstack">\s*<i class="pc0" style="width:100%"></i>#', $body, 'split by share');
    }

    public function test_a_provider_line_shows_its_icon_before_its_name_and_the_blended_meter_none(): void
    {
        $ids = $this->seedSearches(1);
        $costs = new \App\Lib\Harvester\Repository\File\FileCostRepository($this->tmpDir . '/cost');
        $costs->record(new \App\Lib\Harvester\Domain\CostEntry(bin2hex(random_bytes(8)), $ids[0], 'r1', 'ujeebu', 'scrape', 7.0, date('Y-m-d\TH:i:s\Z')));
        $body = $this->get('/usage')->assertOk()->getBody();
        $this->assertStringContainsString('<b class="pname">' . \App\Lib\Settings\ProviderIcons::svg('ujeebu') . 'Ujeebu</b>', $body);
        $this->assertStringContainsString('<b>Data providers</b>', $body, 'the blended meter names no provider: no icon');
    }

    /**
     * A self-hosted install on Serper and ScrapingBee, no Ujeebu (QA A-2): Usage said 0 credits and "No spend yet" by provider
     * although its runs recorded what each provider cost. It says their dollars, by provider and by search, and no credit figure.
     */
    public function test_without_ujeebu_the_providers_spend_is_said_in_dollars_by_provider_and_never_as_credits(): void
    {
        (new \App\Lib\Settings\SettingsStore($this->tmpDir))->save('default', ['connections' => [
            'serper' => ['adapter' => 'serper', 'key' => 'serper-key-1234567'], 'scrapingbee' => ['adapter' => 'scrapingbee', 'key' => 'bee-key-1234567'],
        ]]);
        $svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($svc);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Public libraries in Delft', [['name' => 'name', 'type' => 'string']]);
        $runs = new \App\Lib\Harvester\Repository\File\FileRunRepository($this->tmpDir . '/runs');
        $at = gmdate('Y-m-d\TH:i:s\Z');
        $runs->save(new \App\Lib\Harvester\Domain\Run('run1', $ds->id, 'pv1', 1, \App\Lib\Harvester\Domain\RunStatus::Complete, $at, $at,
            ['newRows' => 4, 'credits' => 0, 'providers' => ['serper' => ['requests' => 3, 'usd' => 0.03], 'scrapingbee' => ['requests' => 6, 'usd' => 0.02]]], null));
        (new \App\Lib\Harvester\Repository\File\FileCostRepository($this->tmpDir . '/cost'))->record(new \App\Lib\Harvester\Domain\CostEntry('ai1', $ds->id, 'run1', 'LLM', 'llm:tokens', 10.0, $at));

        $body = $this->get('/usage')->assertOk()->getBody();
        $this->assertStringContainsString('<div class="k">Provider cost</div>', $body);
        $this->assertMatchesRegularExpression('#<div class="k">Provider cost</div>\s*<div class="v n">\$0\.05</div>#', $body);
        $this->assertStringNotContainsString('Credits used', $body);
        $this->assertStringNotContainsString('No spend yet.', $body);
        $this->assertStringContainsString('<h3>Daily provider cost</h3>', $body);
        $this->assertStringContainsString('<h3>Where your spend went</h3>', $body);
        $byProvider = substr($body, (int) strpos($body, '<h3>By provider</h3>'));
        $this->assertMatchesRegularExpression('#Serper</b>\s*<span class="num n">\$0\.03</span>\s*<span class="pct n">60%</span>#', $byProvider);
        $this->assertMatchesRegularExpression('#ScrapingBee</b>\s*<span class="num n">\$0\.02</span>\s*<span class="pct n">40%</span>#', $byProvider);
        $this->assertMatchesRegularExpression('#<span class="num n credits">\$0\.05</span>\s*<span class="num n llm">\$0\.01</span>#', $body, 'the search: its providers, its AI');
        $this->assertDoesNotMatchRegularExpression('#\d credits?\b#', strip_tags(substr($body, (int) strpos($body, 'id="usage-credits"'), (int) strpos($body, 'id="usage-storage"') - (int) strpos($body, 'id="usage-credits"'))),
            'no credit figure anywhere on the tab');
    }

    public function test_long_search_names_are_shortened_on_a_word_boundary_with_the_full_name_in_a_title(): void
    {
        $svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($svc);
        $req = 'Tech conferences in Europe in 2027 with dates and ticket prices and the venue address';
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), $req, [['name' => 'name', 'type' => 'string']], [], [], mb_substr($req, 0, 60));
        $costs = new \App\Lib\Harvester\Repository\File\FileCostRepository($this->tmpDir . '/cost');
        $costs->record(new \App\Lib\Harvester\Domain\CostEntry(bin2hex(random_bytes(8)), $ds->id, 'r1', 'engine', 'scrape', 5.0, date('Y-m-d\TH:i:s\Z')));
        $body = $this->get('/usage')->assertOk()->getBody();
        $this->assertStringContainsString('title="' . $req . '">Tech conferences in Europe in 2027 with dates and ticket…</a>', $body);
        $this->assertStringNotContainsString('ticket pri<', $body);
        $list = $this->get('/searches')->assertOk()->getBody();
        $this->assertStringContainsString('<b title="' . $req . '">Tech conferences in Europe in 2027 with dates and ticket…</b>', $list);
    }
}
