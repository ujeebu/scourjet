<?php
namespace App\Test\Knowledge;

use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use PHPUnit\Framework\TestCase;

class UjeebuKnowledgeTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/sj_kn_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->storage));
    }

    private function kn(): UjeebuKnowledge
    {
        return UjeebuKnowledge::load($this->storage, __DIR__ . '/../fixtures/knowledge/bundle');
    }

    public function test_loads_bundled_snapshot_when_no_sync(): void
    {
        $k = $this->kn();
        $this->assertSame('bundle-fixture', $k->version());
        $this->assertSame('2026-11-01T00:00:00Z', $k->syncedAt());
        $this->assertSame(['sites' => 5, 'recipes' => 7, 'search' => 3, 'blocked' => 1], $k->counts());
        $this->assertContains('social', $k->categories());
        $this->assertCount(3, $k->searchRecipes());
        $this->assertCount(1, $k->searchRecipes('social'));
        $this->assertTrue($k->site('ebay.com')->isBlocked());
        $this->assertSame('working', $k->site('linkedin.com')->status);
        $this->assertCount(3, $k->site('linkedin.com')->recipes);
    }

    public function test_site_matches_subdomains(): void
    {
        $k = $this->kn();
        $this->assertSame('linkedin.com', $k->site('www.linkedin.com')?->domain);
        $this->assertSame('linkedin.com', $k->site('https://uk.linkedin.com/jobs/view/1')?->domain);
        $this->assertSame('play.google.com', $k->site('https://play.google.com/store/apps')?->domain);
        $this->assertNull($k->site('https://google.com/'));
        $this->assertNull($k->site('example.org'));
        $this->assertNull($k->site('notlinkedin.com'));
    }

    public function test_recipe_pattern_matches_with_placeholders(): void
    {
        $k = $this->kn();
        $r = $k->recipeFor('https://www.linkedin.com/jobs/view/senior-analyst-4469806861');
        $this->assertSame('linkedin/detail', $r?->name);
        $this->assertSame('detail', $r->pageType);
        $this->assertTrue($r->matches('http://linkedin.com/jobs/view/abc?trackingId=1'));
        $this->assertFalse($r->matches('https://www.linkedin.com/jobs/view/'));
        $this->assertSame('linkedin/page', $k->recipeFor('https://www.linkedin.com/company/apple/')->name);
        $this->assertNull($k->recipeFor('https://www.linkedin.com/feed/'));
        $this->assertSame('linkedin/listing', $k->recipeFor('https://www.linkedin.com/jobs/search?keywords=x', 'listing')->name);
        // a pattern without placeholders matches the same path prefix
        $this->assertSame('afp', $k->recipeFor('https://factcheck.afp.com/doc.afp.com.D29D69E')->name);
        $this->assertSame('afp', $k->recipeFor('https://factcheck.afp.com/doc.afp.com.D29D69E/amp')->name);
        $this->assertNull($k->recipeFor('https://factcheck.afp.com/other'));
        // query-bearing patterns
        $this->assertSame('google-play/page', $k->recipeFor('https://play.google.com/store/apps/details?id=com.x.y&hl=en_US')->name);
        $this->assertGreaterThan(0, $r->specificity());
    }

    public function test_serp_params_from_swagger(): void
    {
        $p = $this->kn()->serpParams();
        $this->assertContains('jobs', $p['search_types']);
        $this->assertContains('ai', $p['search_types']);
        $this->assertContains('auto_resolve_goto', $p['params']);
        $this->assertContains('search_type', $p['params']);
    }

    public function test_corrupt_synced_copy_falls_back_to_bundle(): void
    {
        mkdir($this->storage . '/versions/bad', 0777, true);
        file_put_contents($this->storage . '/versions/bad/sites.json', '<html>');
        file_put_contents($this->storage . '/current', 'bad');
        $prev = ini_set('error_log', '/dev/null');
        $this->assertSame('bundle-fixture', $this->kn()->version());
        ini_set('error_log', (string) $prev);
    }
}
