<?php
namespace App\Test\Read;

use App\Lib\Account\Edition;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Read\PageRetention;
use App\Lib\Harvester\Service\PageCacheService;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * How long saved pages are reused and kept (PageRetention): hosted, a search's reuse never outlives the delete window
 * (cache.delete_after_days), whatever its Limits say, and Setup cannot set more; self-hosted keeps its own settings, its
 * delete window its config, and a search that reuses pages longer keeps them as long.
 */
final class PageRetentionTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('SCOURJET_EDITION');
        Edition::setConfig(null);
    }

    private static function dataset(array $budget): Dataset
    {
        return Dataset::fromArray(['id' => 'aaaa1111aaaa1111', 'workspaceId' => 'default', 'name' => 'Dentists', 'templateKey' => 'custom', 'objective' => '',
            'schema' => [], 'sources' => [], 'providers' => [], 'budget' => $budget, 'dedupKey' => [], 'output' => [], 'status' => 'complete', 'stats' => []]);
    }

    public function test_hosted_reuse_is_capped_at_the_delete_window(): void
    {
        $hosted = new PageRetention(7, 30, true);
        $this->assertSame(7, $hosted->reuseDays([]), 'the default reuse');
        $this->assertSame(20, $hosted->reuseDays(['cache_ttl_days' => 20]));
        $this->assertSame(30, $hosted->reuseDays(['cache_ttl_days' => 365]), 'a longer reuse set before reads as the window');
        $this->assertSame(30, $hosted->deleteAfterDays(['cache_ttl_days' => 365]));
        $this->assertSame(30, $hosted->maxSetting(), 'Setup, Limits offers no more');
        $this->assertSame(10, (new PageRetention(14, 10, true))->reuseDays([]), 'a default longer than the window is capped too');
    }

    public function test_self_hosted_keeps_its_own_settings_and_its_config_s_window(): void
    {
        $self = new PageRetention(7, 30, false);
        $this->assertSame(365, $self->reuseDays(['cache_ttl_days' => 365]));
        $this->assertSame(365, $self->deleteAfterDays(['cache_ttl_days' => 365]), 'kept as long as the search reuses them');
        $this->assertSame(30, $self->deleteAfterDays(['cache_ttl_days' => 3]), 'else its delete window');
        $this->assertSame(PageRetention::MAX_SETTING, $self->maxSetting());
        $this->assertSame(45, (new PageRetention(7, 45, false))->deleteAfterDays([]), 'its window is its config');
    }

    public function test_the_page_cache_a_hosted_search_reads_reuses_pages_no_longer_than_the_window(): void
    {
        $dir = TestDir::make('sj_reuse_');
        try {
            $service = new PageCacheService($dir . '/cache', 7, 200, null, 30);
            $ds = self::dataset(['cache_ttl_days' => 120]);
            $old = time() - 40 * 86400;
            $cache = $service->pageCache($ds);
            $cache?->put('https://dentist.example/a', 'markdown', str_repeat('Dentist page. ', 400), 5, 'test');
            $file = glob($dir . '/cache/' . $ds->id . '/*.json.gz')[0] ?? '';
            touch($file, $old);
            touch(substr($file, 0, (int) strpos($file, '-')) . '.at', $old);
            clearstatcache();

            putenv('SCOURJET_EDITION=self-hosted');
            $this->assertNotNull($service->pageCache($ds)?->get('https://dentist.example/a', 'markdown'), 'self-hosted: its own 120 days');
            $this->assertSame(7, $service->ttlDays());
            // The public tree has no overlay, so no hosted edition (Edition::isHosted).
            if (!\App\Lib\Edition\OverlayLoader::present()) { $this->markTestSkipped('the hosted half needs the hosted edition\'s overlay'); }
            putenv('SCOURJET_EDITION=hosted');
            $this->assertNull($service->pageCache($ds)?->get('https://dentist.example/a', 'markdown'), 'hosted: read 40 days ago, past the 30-day window');
        } finally {
            TestDir::remove($dir, 'sj_reuse_');
        }
    }

    public function test_the_config_value(): void
    {
        $this->assertSame(30, HarvesterConfig::fromFile(dirname(__DIR__, 2) . '/app/Config/harvester.yml')->cacheDeleteAfterDays());
        $this->assertSame(30, HarvesterConfig::defaults()->cacheDeleteAfterDays());
    }
}
