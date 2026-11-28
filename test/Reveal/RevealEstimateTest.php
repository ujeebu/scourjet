<?php
namespace Test\Reveal;

use App\Lib\Harvester\Domain\{DatasetRow, Run, RunStatus, WorkspaceContext};
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Read\PageCache;
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FileFrontierRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{BudgetLedger, ConfigTemplateStore, DatasetRecords, Estimates, FrontierService, PageCacheService, Rows, RunJournal, RunServiceFactory};
use PHPUnit\Framework\TestCase;

/** A pass's estimate counts the reveal reads it would make, priced as the host knowledge measured reveals. */
final class RevealEstimateTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_rve_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array{0: Estimates, 1: string} over a dataset of 4 rows on a host whose detail pages hide the phone */
    private function estimates(bool $on, HostKnowledge $k): array
    {
        $svc = RunServiceFactory::fileBacked($this->dir, null, null, false);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact']]);
        $rows = new FileRowRepository($this->dir . '/rows');
        for ($i = 1; $i <= 4; $i++) {
            $rows->save(new DatasetRow("r$i", $ds->id, 1, ['name' => "Entity $i"], ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list',
                'detail_url' => "https://dir.test/p/$i"], [], 50, 'pending', null, "r$i"));
        }
        $runs = new FileRunRepository($this->dir . '/runs');
        $runs->save(new Run('run1', $ds->id, 'pv', 1, RunStatus::Complete, '2026-11-13T09:00:00Z', '2026-11-13T09:01:40Z', ['pages' => 10, 'credits' => 50.0], null));
        $records = new DatasetRecords(new ConfigTemplateStore(), new FileDatasetRepository($this->dir . '/datasets'), $rows, $runs);
        $frontiers = new FrontierService(new FileFrontierRepository(null), $records);
        $journal = new RunJournal(new FileDatasetRepository($this->dir . '/datasets'), $runs, new FileRunEventRepository($this->dir . '/events'));
        $cfg = HarvesterConfig::fromArray(['reveal' => ['enabled' => $on]]);
        return [new Estimates($cfg, $records, new Rows($rows, $runs, $records, $frontiers), $frontiers, $k, new PageCacheService($this->dir . '/cache'), $journal,
            new BudgetLedger(null, $runs, $journal)), $ds->id];
    }

    private const RECIPE = ['kinds' => ['contact'], 'click' => [['selector' => 'a.viewphone', 'text_pattern' => 'view phone']], 'max_clicks' => 1, 'source' => 'learned'];

    private static function knowledge(bool $reveal): HostKnowledge
    {
        $k = new HostKnowledge(null);
        $k->noteDetailFields('dir.test', ['phone']);
        $k->noteDetailYield('dir.test', ['phone' => [6, 0]]);
        if ($reveal) {
            $k->noteRevealWorked('dir.test', '/p/{id}', self::RECIPE, ['phone'], 3, 3);
            $k->noteRevealSpend('dir.test', 60.0, 3);   // 20 credits a reveal
        }
        return $k;
    }

    public function test_the_estimate_counts_the_reveal_reads_at_their_measured_price(): void
    {
        [$e, $id] = $this->estimates(true, self::knowledge(true));
        $this->assertSame(['pages' => 4, 'fresh' => 4], $e->revealPages($this->dataset($id)));

        $est = $e->passEstimate($id);
        // 10 listing pages at 5 credits and 4 reveals at 20.
        $this->assertSame(14, $est['to_finish']['pages']);
        $this->assertEqualsWithDelta(130.0, $est['to_finish']['credits'], 0.01);
    }

    public function test_no_reveal_reads_when_off_or_never_worked_on_the_host(): void
    {
        $this->parked([], ['page_reveals']);   // off: reveal.enabled decides (page_reveals is on as committed)
        [$e, $id] = $this->estimates(false, self::knowledge(true));
        $this->assertSame(10, $e->passEstimate($id)['to_finish']['pages']);

        [$e2, $id2] = $this->estimates(true, self::knowledge(false));
        $this->assertSame(10, $e2->passEstimate($id2)['to_finish']['pages']);
    }

    private function dataset(string $id): \App\Lib\Harvester\Domain\Dataset
    {
        return (new DatasetRecords(new ConfigTemplateStore(), new FileDatasetRepository($this->dir . '/datasets'),
            new FileRowRepository($this->dir . '/rows'), new FileRunRepository($this->dir . '/runs')))->get($id);
    }

    private function cache(string $id): PageCache
    {
        return new PageCache($this->dir . '/cache/' . $id);
    }

    public function test_an_untried_host_whose_saved_pages_show_a_control_is_estimated_its_probe_pages_at_the_js_price(): void
    {
        [$e, $id] = $this->estimates(true, self::knowledge(false));
        for ($i = 1; $i <= 4; $i++) {
            $this->cache($id)->put("https://dir.test/p/$i", 'html-text;js', '<html><body><a class="viewphone">View phone</a></body></html>', 7, 'html');
        }

        $this->assertSame(['pages' => 3, 'fresh' => 3], $e->revealPages($this->dataset($id)), 'reveal.probe_pages of its rows');
        $est = $e->passEstimate($id);
        $this->assertSame(13, $est['to_finish']['pages']);
        $this->assertEqualsWithDelta(50.0 + 3 * 7.0, $est['to_finish']['credits'], 0.01, 'no reveal measured yet: priced as the saved JS pages were');
    }

    public function test_a_saved_reveal_of_a_page_is_free(): void
    {
        [$e, $id] = $this->estimates(true, self::knowledge(true));
        $key = \App\Lib\Harvester\Reveal\RevealPageReader::cacheKey('custom_js_await', \App\Lib\Harvester\Reveal\RevealRecipe::fromArray(self::RECIPE, \App\Lib\Harvester\Reveal\RevealVocabulary::installed()));
        $this->cache($id)->put('https://dir.test/p/1', $key, '<html><body>05 00 00 00 01</body></html>', 20, 'reveal');
        $this->cache($id)->put('https://dir.test/p/1', $key . ':log', '{"log":[]}', 0, 'reveal');

        $this->assertSame(['pages' => 4, 'fresh' => 3], $e->revealPages($this->dataset($id)));
        $est = $e->passEstimate($id);
        $this->assertSame(14, $est['to_finish']['pages']);
        $this->assertEqualsWithDelta(50.0 + 3 * 20.0, $est['to_finish']['credits'], 0.01);
    }

    public function test_a_saved_reveal_is_free_only_under_the_recipe_it_was_saved_with(): void
    {
        [$e, $id] = $this->estimates(true, self::knowledge(true));
        $recipe = \App\Lib\Harvester\Reveal\RevealRecipe::fromArray(['kinds' => ['contact'], 'click' => [['selector' => 'a.viewphone', 'text_pattern' => 'show phone']],
            'max_clicks' => 1, 'source' => 'learned'], \App\Lib\Harvester\Reveal\RevealVocabulary::installed());
        $this->cache($id)->put('https://dir.test/p/1', \App\Lib\Harvester\Reveal\RevealPageReader::cacheKey('custom_js_await', $recipe), '<html></html>', 20, 'reveal');
        $this->cache($id)->put('https://dir.test/p/1', \App\Lib\Harvester\Reveal\RevealPageReader::cacheKey('custom_js_await', $recipe) . ':log', '{}', 0, 'reveal');
        $this->assertSame(['pages' => 4, 'fresh' => 4], $e->revealPages($this->dataset($id)), 'saved under another recipe than the host\'s');
    }

    public function test_single_record_reveals_are_estimated(): void
    {
        [$e, $id] = $this->estimates(true, new HostKnowledge(null));
        $rows = new FileRowRepository($this->dir . '/rows');
        for ($i = 1; $i <= 4; $i++) {
            $rows->save(new DatasetRow("s$i", $id, 1, ['name' => "Practice $i"], ['source' => 'single-page', 'host' => 'site.test',
                'url' => "https://site.test/practice/p$i"], [], 50, 'pending', null, "s$i"));
            $this->cache($id)->put("https://site.test/practice/p$i", 'html-text;js', '<html><body><a class="viewphone">View phone</a></body></html>', 5, 'html');
        }
        $this->assertSame(['pages' => 3, 'fresh' => 3], $e->revealPages($this->dataset($id)), 'one probe round on the host\'s layout');
    }
}
