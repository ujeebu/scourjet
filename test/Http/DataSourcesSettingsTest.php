<?php

namespace App\Test\Http;

use App\Lib\Engine\DataApi\DataApis;
use App\Lib\Harvester\Service\{RunServiceFactory, RunServiceProvider};
use App\Lib\Settings\{DataSourceSettings, SettingsStore};
use App\Test\Support\CommittedSwitches;

/**
 * Settings > Data sources (self-hosted): its tab beside Providers and Routing, one form; every shipped data API by name with its
 * switch, its record kind and its terms in plain words, a key field only where it takes a key, and the responsibility note. A
 * save keeps the switches, a key is never shown back, a key that does not look like one is refused beside its field. With data
 * APIs off (the parked data_apis) the tab is gone and its form answers 404.
 */
final class DataSourcesSettingsTest extends ScourjetHttpTestCase
{
    use CommittedSwitches;

    private const ENV = ['SJ_GITHUB_TOKEN', 'SJ_YOUTUBE_API_KEY', 'SJ_OPENALEX_API_KEY', 'SJ_SETTINGS_ENV'];
    /** @var array<string, string|false> */
    private array $was = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENV as $n) { $this->was[$n] = getenv($n); putenv($n); }
        $this->clearSwitches();
        $this->parked([DataApis::SWITCH]);
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
    }

    protected function tearDown(): void
    {
        foreach ($this->was as $n => $v) { putenv($v === false ? $n : $n . '=' . $v); }
        \App\Lib\Settings\SelfHostedBoot::use(null);
        $this->restoreSwitches();
        parent::tearDown();
    }

    private function htmx(string $path, array $body = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->post($path, $body); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    /** @return array<string, bool> api id => its switch as the page draws it (checked) */
    private static function switches(string $html): array
    {
        preg_match_all('#<input type="checkbox" name="on\[\]" value="([a-z_]+)"([^>]*)>#', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) { $out[$x[1]] = str_contains($x[2], ' checked'); }
        return $out;
    }

    public function test_the_tab_lists_every_source_with_its_switch_kind_terms_and_a_key_field_only_where_it_takes_one(): void
    {
        $html = $this->get('/settings?tab=sources')->assertOk()
            ->assertDontSee('type="password"')   // a key is masked text: no saved sign-in filled into it
            ->assertSee('<a href="/settings?tab=sources" aria-current="page">Data sources</a>')
            ->assertSee('Respecting each source\'s terms is up to you on your own install.')
            ->assertSee('Find a source by name or what it holds')
            ->assertSee('16 of 18 on')
            ->assertSee('Save data sources')
            ->getBody();
        $all = DataApis::installed()->all();
        $switches = self::switches($html);
        $this->assertSame(array_keys($all), array_values(array_intersect(array_keys($all), array_keys($switches))), 'every shipped source');
        $this->assertCount(count($all), $switches);
        $this->assertSame([true, true, false, false], [$switches['ted'], $switches['openalex'], $switches['github'], $switches['youtube']],
            'keyless and optional-key sources on; the keyed ones wait for their key');
        $this->assertSame(2, substr_count($html, '<span class="tag mute">Needs its key</span>'));
        $this->assertSame(3, preg_match_all('#name="key\[(github|youtube|openalex)\]"#', $html), 'a key field for the three that take a key, and only them');
        $this->assertStringContainsString('Key (optional)', $html, 'OpenAlex\'s');
        $this->assertStringContainsString('Or set SJ_GITHUB_TOKEN in the environment.', $html);
        // Its terms in plain words, its storage rules folded away.
        $this->assertStringContainsString('Not for resale or redistribution · Refreshed or removed within 30 days · Credit &quot;YouTube&quot; in cells and exports', $html);
        $this->assertStringContainsString('Credit &quot;Annuaire des Entreprises (Sirene, RNE)&quot; in exports', $html);
        $this->assertStringContainsString('No credit, resale or age limits in its terms', $html);
        $this->assertMatchesRegularExpression('#<details class="srcs-terms">\s*<summary>No credit, resale or age limits in its terms</summary>\s*<p>Its procurement notices may be freely reused#', $html,
            'its terms open on their storage rules');
        // Sorted by name, case aside: App Store, Apple Podcasts, arXiv, ClinicalTrials.gov...
        preg_match_all('#<b>([^<]+)</b>\s*</label>#', $html, $names);
        $sorted = $names[1];
        usort($sorted, 'strcasecmp');
        $this->assertSame($sorted, $names[1]);
        $this->assertSame(['App Store', 'Apple Podcasts', 'arXiv'], array_slice($names[1], 0, 3));
        $this->assertStringNotContainsString('—', $html, 'no em dash');
    }

    public function test_a_save_keeps_the_switches_and_a_key_is_never_shown_back(): void
    {
        $ids = array_keys(DataApis::installed()->all());
        $on = array_values(array_diff($ids, ['ted', 'github', 'youtube']));
        $this->post('/settings/sources', ['shown' => $ids, 'on' => $on])->assertRedirect();
        $this->assertFalse((new DataSourceSettings(new SettingsStore($this->tmpDir)))->choice()->offers(DataApis::installed()->get('ted')));
        $html = $this->get('/settings?tab=sources&saved=sources')->assertOk()->assertSee('Data sources saved. New plans and runs use them.')->assertSee('15 of 18 on')->getBody();
        $this->assertFalse(self::switches($html)['ted']);

        // A key that does not look like one: refused beside its field, the switches posted kept on the page, nothing saved.
        $page = $this->htmx('/settings/sources', ['shown' => $ids, 'on' => $on, 'key' => ['github' => 'short']])->assertOk()
            ->assertSee('That does not look like a valid key.')->getBody();
        $this->assertStringContainsString('name="key[github]"' . "\n" . '              placeholder="Paste the key" aria-invalid="true"', $page);
        $this->assertStringNotContainsString('short', strip_tags($page));

        $secret = 'github_pat_made_up_for_the_test_SECRET_42ab';
        $this->htmx('/settings/sources', ['shown' => $ids, 'on' => $on, 'key' => ['github' => $secret]])->assertOk();
        $html = $this->get('/settings?tab=sources')->assertOk()->assertDontSee($secret)->assertSee('Saved …42ab: paste a new one to change it')
            ->assertSee('Remove the saved key')->getBody();
        $this->assertTrue(self::switches($html)['github'], 'a key typed turns its source on');
        $this->assertSame(1, substr_count($html, 'Needs its key'), 'YouTube still waits for its key');
    }

    public function test_with_data_apis_off_the_tab_is_gone_and_its_form_answers_404(): void
    {
        $this->parked([], [DataApis::SWITCH]);
        $this->get('/settings')->assertOk()->assertDontSee('Data sources')->assertSee('Routing');
        $this->get('/settings?tab=sources')->assertOk()->assertDontSee('Save data sources');
        $this->post('/settings/sources', ['shown' => ['ted'], 'on' => []])->assertStatus(404);
    }
}
