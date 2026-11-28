<?php

namespace App\Test\Http;

use App\Controllers\SettingsController;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Service\{RunServiceProvider, RunServiceFactory};

class SettingsKnowledgeTest extends ScourjetHttpTestCase
{
    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
        putenv('SCOURJET_STORAGE=' . $this->tmpDir);
        $this->fixtures = dirname(__DIR__) . '/fixtures/knowledge/bundle';
        // The full feed syncs for an install with a Ujeebu key (KnowledgeSync::allowed); the keyless case is its own test.
        (new \App\Lib\Settings\SettingsStore($this->tmpDir))->save('default', ['providers' => ['ujeebu' => 'ujb-made-up-key-5678']]);
    }

    protected function tearDown(): void
    {
        SettingsController::useKnowledgeTransport(null);
        unset($_SERVER['HTTP_HX_REQUEST']);
        putenv('SCOURJET_STORAGE');
        parent::tearDown();
    }

    private function fixtureTransport(): ArrayHttpTransport
    {
        $f = fn(string $n) => file_get_contents($this->fixtures . '/' . $n . '.json');
        return (new ArrayHttpTransport())
            ->on('/scrape/sites.json', new HttpResponse(200, $f('sites')))
            ->on('/scrape/recipes.json', new HttpResponse(200, $f('recipes')))
            ->on('/swagger.json', new HttpResponse(200, $f('swagger')));
    }

    public function test_settings_shows_knowledge_version_and_counts(): void
    {
        $k = UjeebuKnowledge::load($this->tmpDir . '/knowledge/ujeebu', dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu');
        $c = $k->counts();
        $this->get('/settings')->assertOk()
             ->assertSee('Tool knowledge')
             ->assertSee('Update now')
             ->assertSee('https://ujeebu.com/scrape/sites')
             ->assertSee($k->version())
             ->assertSee($c['sites'] . ' sites');
    }

    public function test_update_now_runs_sync_and_shows_changes(): void
    {
        SettingsController::useKnowledgeTransport($this->fixtureTransport());
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        $res = $this->post('/settings/knowledge/sync', []);
        $res->assertOk()->assertSee('Tool knowledge')->assertSee('sites removed');
        $this->assertFileExists($this->tmpDir . '/knowledge/ujeebu/current');
        $this->assertNotSame('', trim((string) file_get_contents($this->tmpDir . '/knowledge/ujeebu/current')));
    }

    public function test_update_failure_shows_error_and_keeps_version(): void
    {
        $before = UjeebuKnowledge::load($this->tmpDir . '/knowledge/ujeebu', dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu')->version();
        SettingsController::useKnowledgeTransport((new ArrayHttpTransport())
            ->on(null, new HttpResponse(200, '<html>nope</html>')));
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        $this->post('/settings/knowledge/sync', [])
             ->assertOk()
             ->assertSee('Update failed')
             ->assertSee($before);
        $this->assertFileDoesNotExist($this->tmpDir . '/knowledge/ujeebu/current');
    }

    public function test_non_htmx_update_keeps_providers_state(): void
    {
        (new \App\Lib\Settings\SettingsStore($this->tmpDir))->save('default', ['providers' => ['ujeebu' => 'ujb-secret-key-1234']]);
        SettingsController::useKnowledgeTransport($this->fixtureTransport());
        $this->post('/settings/knowledge/sync', [])
             ->assertOk()
             ->assertSee('Tool knowledge')
             ->assertSee('sites removed')
             ->assertSee('Connections')
             ->assertSee('Ujeebu')
             ->assertSee('ujb-…1234')
             ->assertDontSee('ujb-secret-key-1234');
    }

    public function test_second_identical_sync_reports_up_to_date_and_singular_change(): void
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        SettingsController::useKnowledgeTransport($this->fixtureTransport());
        $this->post('/settings/knowledge/sync', [])->assertOk();

        SettingsController::useKnowledgeTransport($this->fixtureTransport());
        $this->post('/settings/knowledge/sync', [])->assertOk()->assertSee('Already up to date');

        $f = fn(string $n) => json_decode(file_get_contents($this->fixtures . '/' . $n . '.json'), true);
        $sites = $f('sites');
        $sites['sites'][] = ['site' => 'New', 'domain' => 'newsite.test', 'category' => 'misc', 'status' => 'working'];
        SettingsController::useKnowledgeTransport((new ArrayHttpTransport())
            ->on('/scrape/sites.json', new HttpResponse(200, json_encode($sites)))
            ->on('/scrape/recipes.json', new HttpResponse(200, json_encode($f('recipes'))))
            ->on('/swagger.json', new HttpResponse(200, json_encode($f('swagger')))));
        $this->post('/settings/knowledge/sync', [])->assertOk()->assertSee('1 site added')->assertDontSee('1 sites added');
    }

    public function test_without_a_ujeebu_key_nothing_is_fetched_and_the_shipped_guides_stay(): void
    {
        (new \App\Lib\Settings\SettingsStore($this->tmpDir))->save('default', ['providers' => ['ujeebu' => '']]);
        $envKey = getenv('UJEEBU_PROD_KEY');
        putenv('UJEEBU_PROD_KEY');
        try {
            $this->assertKeylessCard();
        } finally {
            if ($envKey !== false) { putenv('UJEEBU_PROD_KEY=' . $envKey); }
        }
    }

    private function assertKeylessCard(): void
    {
        $before = UjeebuKnowledge::load($this->tmpDir . '/knowledge/ujeebu', dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu')->version();
        $this->get('/settings')->assertOk()
             ->assertSee('Tool knowledge')
             ->assertSee('The full list syncs every day once you add your Ujeebu key')
             ->assertDontSee('Update now');

        $http = $this->fixtureTransport();
        SettingsController::useKnowledgeTransport($http);
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        $this->post('/settings/knowledge/sync', [])
             ->assertOk()
             ->assertSee('syncs once you add your Ujeebu key')
             ->assertSee($before)
             ->assertDontSee('Update failed');
        $this->assertSame([], $http->requested, 'no feed is fetched without a key');
        $this->assertFileDoesNotExist($this->tmpDir . '/knowledge/ujeebu/current');
    }

    public function test_error_ending_with_full_stop_is_not_doubled(): void
    {
        SettingsController::useKnowledgeTransport((new ArrayHttpTransport())->on(null, new HttpResponse(200, '<html>x</html>')));
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        $this->post('/settings/knowledge/sync', [])->assertDontSee('..');
    }
}
