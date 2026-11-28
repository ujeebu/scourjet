<?php
namespace Test\Attribution;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, Plan, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Attribution\SharedValues;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Store\{ArrayRunRecorder, InMemoryRowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\{ArrayFillStore, FakePageReader};
use PHPUnit\Framework\TestCase;

/** At a pass's end, a value one host gave three stored entities or more that their pages show only as the site's own is no longer theirs. Made-up fixtures. */
final class SharedValuesPassTest extends TestCase
{
    public function test_a_pass_removes_a_number_three_profiles_show_only_in_the_sites_footer(): void
    {
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact']];
        $rows = [];
        foreach (['a', 'b', 'c'] as $n) {
            $p = "https://www.tripmed.example/profile/$n";
            $rows[] = new DatasetRow("r$n", 'ds', 1, ['name' => "Clinic $n", 'phone' => '+18005550199'],
                ['source' => 'extract', 'host' => 'www.tripmed.example', 'url' => 'https://www.tripmed.example/search'], [], 50, 'pending', null, "r$n",
                fieldSources: ['name' => [['value' => "Clinic $n", 'host' => 'www.tripmed.example', 'url' => 'https://www.tripmed.example/search', 'at' => 'x']],
                    'phone' => [['value' => '+18005550199', 'host' => 'www.tripmed.example', 'url' => $p, 'at' => 'x', 'via' => 'fill']]],
                sources: [['host' => 'www.tripmed.example', 'url' => 'https://www.tripmed.example/search', 'at' => 'x']]);
        }
        $store = new ArrayFillStore($schema, $rows);
        $config = JobConfig::fromArray([
            'objective' => 'Find things', 'schema' => $schema, 'dedup_key' => ['name'],
            'budget' => ['max_credits' => 1000, 'max_iterations' => 1, 'target_rows' => 0],
        ]);
        $serp = new class implements SerpProvider { public function search(string $q, array $o = []): array { return []; } };
        $pager = new class implements Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $orch = new CampaignOrchestrator(new Discoverer($serp, new FakePageReader([]), $pager), new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'), new CampaignEvaluator(new FakeLlm(), 'm'),
            new InMemoryRowSink(), new ArrayRunRecorder(), new CostMeter(), $config);
        $orch->useFillStore($store);
        $orch->useCachedCopies(static fn(string $url): array => str_contains($url, '/profile/')
            ? ['<html><body><main><h1>Clinic ' . basename($url) . '</h1><p>Implants.</p></main><footer><a href="tel:+18005550199">Call toll free</a></footer></body></html>'] : []);

        $out = $orch->run(Plan::fromArray(['discovery_mode' => 'search', 'seed_queries' => ['nothing'], 'estimated_credits' => 1]), 'job');

        foreach (['ra', 'rb', 'rc'] as $id) {
            $this->assertArrayNotHasKey('phone', $store->rows[$id]->fields, "$id: the site's own number is no longer its");
        }
        $this->assertSame([\App\Lib\Harvester\Attribution\Attribution::SITE_CONTACT => 3], $out->retrospective['source_diagnostics']['attribution']['tripmed.example']['not_kept'] ?? null);
    }
}
