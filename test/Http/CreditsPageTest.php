<?php

namespace App\Test\Http;

use App\Lib\Harvester\Service\{RunServiceProvider, RunServiceFactory};

class CreditsPageTest extends ScourjetHttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
        putenv('SCOURJET_STORAGE=' . $this->tmpDir);  // settings/credits read from the temp dir
    }

    protected function tearDown(): void
    {
        putenv('SCOURJET_STORAGE');
        parent::tearDown();
    }

    public function test_credits_page_renders_connect_state_without_key(): void
    {
        $this->get('/credits')->assertOk()
             ->assertSee('Credits')
             ->assertSee('Get a free Ujeebu key')      // free-key CTA
             ->assertSee('Buy credits on Ujeebu');      // purchase CTA
        // Ujeebu's icon before the words of each link to Ujeebu.
        $body = $this->get('/credits')->getBody();
        $icon = \App\Lib\Settings\ProviderIcons::svg('ujeebu');
        $this->assertStringContainsString($icon . 'Buy credits on Ujeebu</a>', $body);
        $this->assertStringContainsString('href="https://ujeebu.com/pricing?ref=scourjet"', $body, 'Buy credits opens Ujeebu\'s pricing page: its home page has no pricing section');
        $this->assertStringNotContainsString('#pricing', $body);
        $this->assertStringContainsString($icon . 'Get a free Ujeebu key →</a>', $body);
        $this->assertStringContainsString('class="btn onboard-cta" href="https://ujeebu.com/signup?ref=scourjet" target="_blank" rel="noopener">' . $icon . 'Get a free Ujeebu key</a>', $body, 'the onboarding\'s');
    }

    /**
     * Metered usage counts data-provider credits only: the AI's lines (provider LLM) are kept in thousandths of a dollar, a unit
     * of their own, never added to credits; this month is this calendar month (UTC).
     */
    public function test_metered_usage_counts_provider_credits_only_this_month_and_all_time(): void
    {
        $svc = RunServiceProvider::resolve();
        $ds = $svc->createCustomDataset(\App\Lib\Harvester\Domain\WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $costs = new \App\Lib\Harvester\Repository\File\FileCostRepository($this->tmpDir . '/cost');
        $now = \App\Lib\Clock::now();
        $line = static fn(string $provider, float $credits, int $at): \App\Lib\Harvester\Domain\CostEntry =>
            new \App\Lib\Harvester\Domain\CostEntry(bin2hex(random_bytes(8)), $ds->id, 'run1', $provider, 'discover:page', $credits, gmdate('Y-m-d\TH:i:s\Z', $at));
        $costs->record($line('ujeebu', 1234.0, $now));
        $costs->record($line('LLM', 370.0, $now));
        $costs->record($line('ujeebu', 66.0, $now - 400 * 86400));

        $body = $this->get('/credits')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#1,234</div>\s*<div class="s">credits used this month#', $body);
        $this->assertMatchesRegularExpression('#1,300</div>\s*<div class="s">credits used all time#', $body);
    }

    /**
     * A self-hosted install on Serper and ScrapingBee, no Ujeebu (QA A-2): Credits said to connect a scraping provider while
     * ScrapingBee was connected, and counted 0 credits. It names the providers that bill directly and says their cost in dollars.
     */
    public function test_without_ujeebu_the_connected_providers_are_named_and_their_cost_said_in_dollars(): void
    {
        (new \App\Lib\Settings\SettingsStore($this->tmpDir))->save('default', ['connections' => [
            'serper' => ['adapter' => 'serper', 'key' => 'serper-key-1234567'], 'scrapingbee' => ['adapter' => 'scrapingbee', 'key' => 'bee-key-1234567'],
        ]]);
        $svc = RunServiceProvider::resolve();
        $ds = $svc->createCustomDataset(\App\Lib\Harvester\Domain\WorkspaceContext::default(), 'Public libraries in Delft', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $at = gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now());
        (new \App\Lib\Harvester\Repository\File\FileRunRepository($this->tmpDir . '/runs'))->save(new \App\Lib\Harvester\Domain\Run('run1', $ds->id, 'pv1', 1,
            \App\Lib\Harvester\Domain\RunStatus::Complete, $at, $at, ['providers' => ['serper' => ['requests' => 3, 'usd' => 0.03], 'scrapingbee' => ['requests' => 6, 'usd' => 0.02]]], null));

        $body = $this->get('/credits')->assertOk()->getBody();
        $this->assertStringNotContainsString('Connect a scraping provider', $body);
        $this->assertStringContainsString('Serper and ScrapingBee bill you directly', $body);
        $this->assertStringContainsString('href="/settings?tab=providers">Check balances</a>', $body);
        $this->assertMatchesRegularExpression('#\$0\.05</div>\s*<div class="s">provider cost this month#', $body);
        $this->assertStringNotContainsString('credits used this month', $body);
        $this->assertStringNotContainsString('Other providers are supported too', $body);
    }

    public function test_community_nav_shows_credits_not_billing(): void
    {
        // The shell nav slot is "Credits" (with href /credits) in community.
        $this->get('/')->assertOk()
             ->assertSee('/credits')                     // nav slot is Credits, not Billing
             ->assertSee('Get a free Ujeebu key');        // onboarding present (no key yet)
    }

    public function test_no_profile_avatar_in_community(): void
    {
        // The topbar avatar circle (#DCE4E0) is Cloud-only; community must not render it.
        $this->get('/')->assertOk()->assertDontSee('#DCE4E0');
    }

    /** The restyle drops every hard-coded colour from the global pages (colours live in sj.css tokens). */
    public function test_no_inline_color_literals_in_global_views(): void
    {
        $pages = ['/usage', '/credits', '/billing', '/settings?tab=providers', '/settings?tab=llm', '/settings?tab=notifications'];
        foreach ($pages as $url) {
            $full = $this->get($url)->assertOk()->getBody();
            // Page content only: the shell's onboarding banner, confirm dialog and toast are not part of these views.
            $this->assertSame(1, preg_match('#<main\b.*?</main>#s', $full, $mm), "no <main> on $url");
            $html = $mm[0];
            preg_match('/style="[^"]*#[0-9a-fA-F]{3,6}/', $html, $m);
            $this->assertSame([], $m, "inline colour literal on $url");
            $this->assertSame(0, preg_match('/#(F4500C|C23E06|161613)/i', $html), "legacy colour on $url");
        }
    }
}
