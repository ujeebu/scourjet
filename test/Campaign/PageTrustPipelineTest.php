<?php
namespace Test\Campaign;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, Plan, Row, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Read\Traceability;
use App\Lib\Harvester\Store\{ArrayRunRecorder, InMemoryRowSink, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * What a listing page's rows carry about trust: a value the page's text does not show is flagged
 * unverified; a value an enrichment read from the entity's own page is attributed to that page;
 * a phone takes the search's country only when the page says nothing else. Fixtures are made up.
 */
final class PageTrustPipelineTest extends TestCase
{
    /** @var list<Row> */
    private array $rows = [];

    private function harvest(array $entries, string $html, array $sources = [], ?string $detailHtml = null, bool $phoneRequired = false): void
    {
        $reader = new FakePageReader(static fn(): array => ['html' => $html] + FakePageReader::page($entries, 'recipe', 'listing'));
        $serp = new class implements SerpProvider { public function search(string $q, array $o = []): array { return [['link' => 'https://dir.example.com/list']]; } };
        $pager = new class implements Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
        $scraper = new class($detailHtml) implements ScrapeProvider {
            public function __construct(private ?string $html) {}
            public function fetch(string $url, array $opts = []): string { return (string) $this->html; }
        };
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
            'objective' => 'Find workshops',
            'schema' => [
                ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
                ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'validator' => 'phone:MA', 'required' => $phoneRequired],
                ['name' => 'url', 'type' => 'string', 'priority' => 'low'],
            ],
            'sources' => $sources + ['serp_location' => 'Morocco'],
            'dedup_key' => ['name'],
            'budget' => ['max_credits' => 1000, 'max_iterations' => 2, 'target_rows' => 0],
        ]);
        (new CampaignOrchestrator(new Discoverer($serp, $reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scraper), new CampaignEvaluator(new FakeLlm(), 'm'),
            $sink, new ArrayRunRecorder(), new CostMeter(), $config))
            ->run(Plan::fromArray(['discovery_mode' => 'search', 'seed_queries' => ['https://dir.example.com/list'], 'estimated_credits' => 1]), 'job');
    }

    private function row(string $name): Row
    {
        foreach ($this->rows as $r) { if (($r->data['name'] ?? '') === $name) { return $r; } }
        $this->fail("no row $name");
    }

    public function test_a_value_the_page_does_not_show_is_flagged_unverified(): void
    {
        $html = '<html><body><h2>Atelier Nord</h2><p>Tel 05 22 36 08 90</p><h2>Atelier Sud</h2></body></html>';
        $this->harvest([['name' => 'Atelier Nord', 'phone' => '0522360890'], ['name' => 'Atelier Sud', 'phone' => '0537112233']], $html);

        $this->assertArrayNotHasKey('flags', $this->row('Atelier Nord')->provenance);
        $this->assertSame(['phone' => [Traceability::FLAG]], $this->row('Atelier Sud')->provenance['flags']);
    }

    public function test_the_page_value_is_kept_and_the_pages_own_country_keeps_the_number_as_written(): void
    {
        $html = '<html><head><script type="application/ld+json">{"@type":"LocalBusiness","name":"Atelier Est","address":{"@type":"PostalAddress","addressCountry":"FR"}}</script></head>'
            . '<body><h2>Atelier Est</h2><p>Tel 05 22 36 08 90</p></body></html>';
        $this->harvest([['name' => 'Atelier Est', 'phone' => '05 22 36 08 90']], $html);

        $row = $this->row('Atelier Est');
        $this->assertSame('05 22 36 08 90', $row->data['phone'], 'the page places itself elsewhere: no country is assumed');
        $this->assertSame(['FR'], $row->provenance['page_countries']);
    }

    public function test_a_value_an_enrichment_read_is_attributed_to_the_page_it_came_from(): void
    {
        $html = '<html><body><a href="https://dir.example.com/atelier-ouest">Atelier Ouest</a></body></html>';
        $this->harvest([['name' => 'Atelier Ouest', 'url' => 'https://dir.example.com/atelier-ouest']], $html, [], '<a href="tel:+212522360890">call</a>');

        $row = $this->row('Atelier Ouest');
        $this->assertSame('+212522360890', $row->data['phone']);
        $this->assertSame('https://dir.example.com/atelier-ouest', $row->provenance['field_urls']['phone'] ?? null);
        $this->assertArrayNotHasKey('flags', $row->provenance, 'read from the page it is attributed to');
    }

    public function test_an_unverified_value_never_folds_two_rows_of_a_page_into_one(): void
    {
        $html = '<html><body><h2>Atelier Nord</h2><h2>Atelier Nord Annexe</h2></body></html>';
        $this->harvest([['name' => 'Atelier Nord', 'phone' => '0537112233'], ['name' => 'Atelier Nord Annexe', 'phone' => '0537112233']], $html);

        // A row folded into another on the page is handed over as its duplicate (its key).
        $keys = array_values(array_unique(array_map(static fn(Row $r): string => $r->dedupKey, $this->rows)));
        $this->assertCount(2, $keys, 'the phone the page does not show joins nothing');
    }

    public function test_a_value_a_folded_duplicate_brings_keeps_its_unverified_flag(): void
    {
        $html = '<html><body><h2>Atelier Nord</h2><h2>Atelier Nord</h2></body></html>';
        $this->harvest([['name' => 'Atelier Nord'], ['name' => 'Atelier Nord', 'phone' => '0537112233']], $html, ['keep_incomplete' => true], null, true);

        $row = $this->row('Atelier Nord');
        $this->assertSame('+212537112233', (string) ($row->data['phone'] ?? ''), 'kept');
        $this->assertSame([Traceability::FLAG], $row->provenance['flags']['phone'] ?? null, 'with its flag');
        $this->assertContains('phone', $row->missingFields, 'an unverified value fills nothing');
    }
}
