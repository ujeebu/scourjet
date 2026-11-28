<?php
namespace Test\Campaign;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, Parked, Plan, Row, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Discovery\BuyerSources;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Store\{ArrayRunRecorder, InMemoryRowSink, RowSink};
use App\Lib\Harvester\Understanding\Assignment;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * A pass whose rows are the users of a subject (buyer_sources, with relation_direction): the vendor search's results are
 * the subject's sellers, never read; each seller's own site is searched for its customer pages, only its own pages are read
 * (the subject's own site too, though the search excludes it otherwise), the seller is never a row there, and each row
 * carries the words of the page naming it a user: kept when the page holds them, carried to a lead's own page. Made-up
 * sellers and customers.
 */
final class BuyerSourcesPassTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    /** @var list<Row> */
    private array $rows = [];
    /** @var list<string> */
    private array $said = [];
    private FakePageReader $reader;
    private object $serp;

    private const CUSTOMERS = "## Our customers\n\n**Vendor A** powers data teams.\n\n**Acme Retail** (acme-retail.test): Acme Retail uses Vendor A to track prices across 40 shops.\n\n"
        . "**Borealis Foods** (borealis.test)\n\n[Dune Logistics](https://vendor-a.test/customers/dune): Dune Logistics cut its data costs with Vendor A.\n";

    protected function setUp(): void { $this->clearSwitches(); }

    protected function tearDown(): void
    {
        putenv(Parked::ENV);
        $this->restoreSwitches();
    }

    private function pass(): void
    {
        $this->rows = [];
        $this->said = [];
        $this->reader = new FakePageReader(static function (string $url): array {
            return match ($url) {
                'https://vendor-a.test/customers' => ['text' => self::CUSTOMERS] + FakePageReader::page([
                    ['company_name' => 'Vendor A', 'website' => 'https://vendor-a.test'],
                    ['company_name' => 'Acme Retail', 'website' => 'https://acme-retail.test', '_relation_quote' => 'Acme Retail uses Vendor A to track prices across 40 shops.'],
                    ['company_name' => 'Borealis Foods', 'website' => 'https://borealis.test', '_relation_quote' => 'Borealis Foods relies on Vendor A for all its data.'],
                    ['company_name' => 'Dune Logistics', '_detail_url' => 'https://vendor-a.test/customers/dune', '_relation_quote' => 'Dune Logistics cut its data costs with Vendor A.'],
                ], 'html-llm', 'listing'),
                'https://vendor-a.test/customers/dune' => ['text' => 'Dune Logistics, freight across Europe. dune.test'] + FakePageReader::page([
                    ['company_name' => 'Dune Logistics', 'website' => 'https://dune.test'],
                ], 'html-llm', 'detail'),
                'https://www.gridscrape.test/case-studies' => ['text' => 'Case study: Cobalt Travel scrapes airline fares with Gridscrape every hour.'] + FakePageReader::page([
                    ['company_name' => 'Cobalt Travel', 'website' => 'https://cobalt.test', '_relation_quote' => 'Cobalt Travel scrapes airline fares with Gridscrape every hour.'],
                ], 'html-llm', 'listing'),
                default => throw new \RuntimeException("not a page this pass reads: $url"),
            };
        });
        $this->serp = new class implements SerpProvider {
            /** @var list<array{0: string, 1: array}> */
            public array $sent = [];
            public function search(string $q, array $o = []): array
            {
                $this->sent[] = [$q, $o];
                if ($q === 'web data API providers') {
                    return [['link' => 'https://vendor-a.test/'], ['link' => 'https://www.linkedin.com/company/vendor-c'], ['link' => 'https://vendor-a.test/docs'],
                        ['link' => 'https://www.vendor-b.test/pricing']];
                }
                // A seller's customer pages seldom name the request's subject in their titles: read on purpose all the same.
                if (str_starts_with($q, 'site:vendor-a.test ')) {
                    return [['link' => 'https://vendor-a.test/customers', 'title' => 'Customers | Vendor A', 'snippet' => 'Teams that trust us'],
                        ['link' => 'https://reviews.test/vendor-a', 'title' => 'Vendor A reviews', 'snippet' => 'What teams say']];
                }
                if (str_starts_with($q, 'site:gridscrape.test ')) { return [['link' => 'https://www.gridscrape.test/case-studies', 'title' => 'Case studies', 'snippet' => 'Read how teams ship faster']]; }
                return [];
            }
        };
        $pager = new class implements Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
        $scraper = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $rows = &$this->rows;
        $sink = new class($rows) implements RowSink {
            private InMemoryRowSink $inner;
            public function __construct(private array &$rows) { $this->inner = new InMemoryRowSink(); }
            public function upsert(Row $row, ?int $runId): string { $this->rows[] = $row; return $this->inner->upsert($row, $runId); }
            public function isExcluded(string $k): bool { return $this->inner->isExcluded($k); }
            public function exists(string $k): bool { return $this->inner->exists($k); }
            public function countForRun(int $r): int { return $this->inner->countForRun($r); }
        };
        $config = JobConfig::fromArray([
            'objective' => 'Companies that use web data APIs, with their name and website',
            'schema' => [
                ['name' => 'company_name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
                ['name' => 'website', 'type' => 'url', 'role' => 'meta'],
                ['name' => 'profile_url', 'type' => 'url'],
            ],
            'sources' => ['entity_type' => 'company', 'languages' => ['en'], 'exclude_hosts' => ['gridscrape.test'],
                'relation' => ['word' => 'users', 'direction' => Assignment::OTHER_KIND, 'subject' => 'web data APIs'], 'keep_incomplete' => true],
            'dedup_key' => ['company_name'],
            'budget' => ['max_credits' => 2000, 'max_iterations' => 4, 'target_rows' => 0],
        ]);
        $orch = new CampaignOrchestrator(new Discoverer($this->serp, $this->reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scraper), new CampaignEvaluator(new FakeLlm(), 'm'),
            $sink, new ArrayRunRecorder(), new CostMeter(), $config);
        $orch->useLeads([]);
        $said = &$this->said;
        $orch->onActivity(static function (array $a) use (&$said): void { $said[] = (string) ($a['activity'] ?? ''); });
        $orch->run(Plan::fromArray(['discovery_mode' => 'search', 'estimated_credits' => 1, 'seed_queries' => [
            ['query' => 'web data API providers', 'params' => BuyerSources::VENDORS],
            ['query' => BuyerSources::customerQuery('gridscrape.test'), 'params' => ['vendor' => 'gridscrape.test', 'search_type' => 'search']],
        ]]), 'job');
    }

    /** @return array<string, Row> the rows the pass handed over, by name (the last sighting of each) */
    private function byName(): array
    {
        $out = [];
        foreach ($this->rows as $r) { $out[(string) ($r->data['company_name'] ?? '')] = $r; }
        return $out;
    }

    public function test_the_sellers_are_sources_never_rows_and_each_row_carries_the_words_naming_it_a_user(): void
    {
        putenv(Parked::ENV . '=relation_direction,buyer_sources');
        $this->pass();

        // The vendor search's results are sellers: each searched once on its own site (a social host never), never read.
        $queries = array_column($this->serp->sent, 0);
        $this->assertContains('site:vendor-a.test (customers OR "case studies" OR "customer stories")', $queries);
        $this->assertContains('site:vendor-b.test (customers OR "case studies" OR "customer stories")', $queries);
        $this->assertSame([], array_filter($queries, static fn(string $q): bool => str_contains($q, 'linkedin')));
        foreach (array_column($this->serp->sent, 1) as $opts) {
            $this->assertSame([], array_intersect_key($opts, BuyerSources::OWN_PARAMS), 'the engine\'s own params are never sent');
        }
        // Only the sellers' own customer pages are read (the subject's own site too), and a lead's own page.
        $read = array_column($this->reader->calls, 'url');
        sort($read);
        $this->assertSame(['https://vendor-a.test/customers', 'https://vendor-a.test/customers/dune', 'https://www.gridscrape.test/case-studies'], $read);
        $this->assertSame(['word' => 'users', 'subject' => 'web data APIs'], $this->reader->calls[0]['hints']['relation'], 'the reader quotes the evidence');

        $rows = $this->byName();
        $this->assertArrayNotHasKey('Vendor A', $rows, 'the seller is never a row on its own customer page');
        $this->assertSame('Acme Retail uses Vendor A to track prices across 40 shops.', $rows['Acme Retail']->provenance['relation_quote']);
        $this->assertArrayNotHasKey('relation_quote', $rows['Borealis Foods']->provenance, 'a quote the page does not hold is no evidence');
        $this->assertSame('Cobalt Travel scrapes airline fares with Gridscrape every hour.', $rows['Cobalt Travel']->provenance['relation_quote']);
        // A lead followed to its own page keeps the words of the listing that named it, with that listing.
        $own = array_values(array_filter($this->rows, static fn(Row $r): bool => ($r->provenance['url'] ?? '') === 'https://vendor-a.test/customers/dune'));
        $this->assertCount(1, $own);
        $this->assertSame(['Dune Logistics', 'https://dune.test'], [$own[0]->data['company_name'] ?? null, $own[0]->data['website'] ?? null]);
        $this->assertSame('Dune Logistics cut its data costs with Vendor A.', $own[0]->provenance['relation_quote'] ?? null);
        $this->assertSame('https://vendor-a.test/customers', $own[0]->provenance['relation_quote_url'] ?? null);

        $log = implode("\n", $this->said);
        $this->assertStringContainsString('2 sellers found by "web data API providers" (vendor-a.test, vendor-b.test)', $log);
        $this->assertStringContainsString('The seller vendor-a.test is a source of its customers here, never a row', $log);
        $this->assertStringContainsString('1 quote the reader gave as evidence of a user on vendor-a.test is not on the page it read', $log);
    }

    public function test_off_a_vendor_search_is_a_search_like_any_and_nothing_is_quoted(): void
    {
        $this->pass();
        $read = array_column($this->reader->calls, 'url');
        $this->assertNotContains('https://www.gridscrape.test/case-studies', $read, 'the excluded subject\'s own site stays unread');
        $this->assertArrayNotHasKey('relation', $this->reader->calls[0]['hints'] ?? []);
        foreach ($this->rows as $r) { $this->assertArrayNotHasKey('relation_quote', $r->provenance); }
    }
}
