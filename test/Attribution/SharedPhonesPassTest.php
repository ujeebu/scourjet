<?php
namespace Test\Attribution;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, Plan, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Attribution\{SharedPhones, SiteContacts};
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Store\{ArrayRunRecorder, InMemoryRowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\{ArrayFillStore, FakePageReader};
use PHPUnit\Framework\TestCase;

/**
 * At a pass's end, a phone the search gave three distinct stored entities or more is taken out of their rows (no saved
 * page needed: the rows themselves show it), and each host that gave it keeps it as its own contact for later searches.
 * Made-up fixtures, the live check's shape: one directory's profile pages give every agency the same number.
 */
final class SharedPhonesPassTest extends TestCase
{
    public function test_a_pass_takes_a_phone_given_to_three_distinct_agencies_out_of_their_rows(): void
    {
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact']];
        $rows = [];
        foreach (['a' => 'Hello Pomelo', 'b' => 'NetDevices', 'c' => 'Creatiwity', 'd' => 'Studio Nord'] as $id => $name) {
            $profile = 'https://www.agency-listing.example/agency/' . $id;
            $phone = $id === 'd' ? '+33187200019' : '+33153055611';
            $rows[] = new DatasetRow("r$id", 'ds', 1, ['name' => $name, 'phone' => $phone],
                ['source' => 'extract', 'host' => 'www.agency-listing.example', 'url' => 'https://www.agency-listing.example/france'], [], 50, 'pending', null, "r$id",
                fieldSources: ['name' => [['value' => $name, 'host' => 'www.agency-listing.example', 'url' => 'https://www.agency-listing.example/france', 'at' => 'x']],
                    'phone' => [['value' => $phone, 'host' => 'www.agency-listing.example', 'url' => $profile, 'at' => 'x', 'via' => 'detail']]],
                sources: [['host' => 'www.agency-listing.example', 'url' => 'https://www.agency-listing.example/france', 'at' => 'x']]);
        }
        $store = new ArrayFillStore($schema, $rows);
        $config = JobConfig::fromArray([
            'objective' => 'Web agencies in France', 'schema' => $schema, 'dedup_key' => ['name'],
            'sources' => ['serp_location' => 'France'],
            'budget' => ['max_credits' => 1000, 'max_iterations' => 1, 'target_rows' => 0],
        ]);
        $serp = new class implements SerpProvider { public function search(string $q, array $o = []): array { return []; } };
        $pager = new class implements Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $orch = new CampaignOrchestrator(new Discoverer($serp, new FakePageReader([]), $pager), new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'), new CampaignEvaluator(new FakeLlm(), 'm'),
            new InMemoryRowSink(), new ArrayRunRecorder(), new CostMeter(), $config);
        $orch->useFillStore($store);
        $knowledge = new HostKnowledge();
        $orch->useHostKnowledge($knowledge);

        $out = $orch->run(Plan::fromArray(['discovery_mode' => 'search', 'seed_queries' => ['nothing'], 'estimated_credits' => 1]), 'job');

        foreach (['ra', 'rb', 'rc'] as $id) {
            $this->assertArrayNotHasKey('phone', $store->rows[$id]->fields, "$id: the directory's number is no agency's own");
            $this->assertSame(SharedPhones::REASON, $store->rows[$id]->notes['attribution'][0]['reason'] ?? null, "$id: its notes say why");
        }
        $this->assertSame('+33187200019', $store->rows['rd']->fields['phone'], 'a number of its own stays');
        $this->assertSame([SharedPhones::REASON => 3], $out->retrospective['source_diagnostics']['attribution']['agency-listing.example']['not_kept'] ?? null);
        $this->assertTrue((new SiteContacts($knowledge))->isSiteContact('agency-listing.example', 'phone', '+33153055611'), "the host's own contact for later searches");
    }
}
