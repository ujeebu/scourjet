<?php
namespace Test\Service;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, RowEnricher, RowNormalizer, Row, Field};
use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Entity\GapFiller;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{EngineRunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Store\{ArrayRunRecorder, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * The parked change enrichment_evidence: the rows' own pages the enrichment already read on a host
 * count toward what the host's detail pages hold, so a field they never gave is not read there
 * again with the LLM. Only the fields the enrichment reads whatever the page's markup count (a
 * phone, the entity's own website). Off, the detail phase probes the same pages with the LLM.
 */
final class EnrichmentEvidenceTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private string $dir;
    private FakePageReader $reader;
    /** The HTML the enrichment's fetch of a row's own page gets. */
    private string $ownPage = '<html><body><h1>Entry</h1><p>Opening hours and services, nothing more.</p></body></html>';

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->dir = \App\Test\Production\TempDir::make('sj_evidence_');
        $this->reader = new FakePageReader(function (string $url): array {
            if (preg_match('#/p/(\d+)$#', $url, $m)) { return ['fetched' => true] + FakePageReader::page([['name' => "Entry {$m[1]}"]], 'markdown-llm', 'detail'); }
            $entries = [];
            for ($e = 1; $e <= 20; $e++) { $entries[] = ['name' => "Entry {$e}", '_detail_url' => "https://dir.test/p/{$e}"]; }
            return ['fetched' => true] + FakePageReader::page($entries);
        });
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        \App\Test\Production\TempDir::remove($this->dir, 'sj_evidence_');
    }

    /**
     * @param list<array<string,mixed>> $columns the search's columns after the name
     * @param list<string> $detailFields the fields the host holds on its detail pages, as the host knowledge says
     * @return array{RunService, string}
     */
    private function ready(array $columns = [['name' => 'phone', 'type' => 'phone', 'role' => 'contact']], array $detailFields = ['phone']): array
    {
        $exec = new class($this->reader, fn(): string => $this->ownPage) extends EngineRunExecutor {
            public function __construct(private FakePageReader $reader, private \Closure $ownPage) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
                $pager = new class implements Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
                $scrape = new class($this->ownPage) implements ScrapeProvider {
                    public int $n = 0;
                    public function __construct(private \Closure $page) {}
                    public function fetch(string $url, array $opts = []): string { $this->n++; return ($this->page)(); }
                };
                $orch = new CampaignOrchestrator(new Discoverer($serp, $this->reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
                    new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape),
                    new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), new CostMeter(), $config);
                $orch->useGapFiller(new GapFiller($this->reader));
                $orch->gapFillShare(0.0);
                $orch->detailReads(5, 0.8, 25);
                return $orch;
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', array_merge([
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
        ], $columns));
        $svc->updateDataset($ds->id, ['budget' => array_merge($ds->budget, ['max_iterations' => 1])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['https://dir.test/list']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        $svc->hostKnowledge()->noteDetailFields('dir.test', $detailFields);   // the host holds them on its detail pages
        return [$svc, $ds->id];
    }

    /** @return list<string> the detail pages the reading LLM read */
    private function detailReads(): array
    {
        return array_values(array_filter(array_column($this->reader->calls, 'url'), static fn($u) => str_contains($u, '/p/')));
    }

    public function test_off_the_detail_phase_probes_pages_the_enrichment_found_no_phone_on(): void
    {
        putenv('SJ_PARKED_OFF=enrichment_evidence');   // on in production since 2026-11-20: its off side asked for by name
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->assertCount(5, $this->detailReads(), 'its learn_after probe, with the LLM');
    }

    public function test_on_a_field_the_rows_own_pages_never_gave_is_not_read_there_again(): void
    {
        putenv('SJ_PARKED_ON=enrichment_evidence');
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame([], $this->detailReads(), 'no LLM read of pages that showed no phone');
        $this->assertSame(['phone'], $svc->frontier($id)['hosts']['dir.test']['dropped']);
        $events = array_map(static fn($e) => $e->message, $svc->runEvents($svc->runs($id)[0]->id));
        $this->assertContains("dir.test's detail pages, read for the rows' contact details, never gave phone: not read again for it", $events, 'said in the Log');
    }

    public function test_on_pages_that_gave_the_field_keep_it_read(): void
    {
        putenv('SJ_PARKED_ON=enrichment_evidence');
        $this->ownPage = '<html><body><a href="tel:+442079460001">Call</a><p>Opening hours and services.</p></body></html>';
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->assertSame([], $svc->frontier($id)['hosts']['dir.test']['dropped'] ?? [], 'a host whose pages give it keeps it');
    }

    public function test_only_what_the_enrichment_reads_whatever_the_markup_counts(): void
    {
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return '<p>no contact details here at all, just text</p>'; } };
        $e = new RowEnricher($scrape);
        $fields = [new Field(name: 'phone', type: 'phone', role: 'contact'), new Field(name: 'email', type: 'email', role: 'contact'),
            new Field(name: 'address', type: 'string', role: 'contact'), new Field(name: 'website', type: 'url', role: 'contact')];
        $e->enrich(new Row(data: ['name' => 'A'], provenance: ['url' => 'https://dir.test/list', 'detail_url' => 'https://www.dir.test/p/1'], missingFields: ['phone']), $fields);
        $this->assertSame(['phone' => [1, 0], 'website' => [1, 0]], $e->takeYield('dir.test'),
            'a phone and the own website are read whatever the markup; an email (mailto only) and an address (markup only) are not');
        $this->assertSame([], $e->takeYield('dir.test'), 'taken once');
    }

    /**
     * With primary_sources on (A3), a value read only on a listing is read again on the entity's own site to be confirmed
     * there: a field this change dropped on a host (its detail pages never gave it) drops only that host's detail reads,
     * never the own site's confirmation read, even when the own site is the host it was dropped on.
     */
    public function test_a_field_dropped_on_a_host_still_gets_its_own_site_confirmation_read(): void
    {
        putenv('SJ_PARKED_ON=enrichment_evidence,primary_sources');
        $schema = [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'], ['name' => 'website', 'type' => 'url', 'role' => 'contact']];
        $listing = ['url' => 'https://dir.test/list', 'host' => 'dir.test', 'at' => '2026-11-20T10:00:00Z'];
        $fields = ['name' => 'Ann Lee', 'phone' => '+44 20 7946 0018', 'website' => 'annlee.example'];
        $row = new \App\Lib\Harvester\Domain\DatasetRow('r1', 'ds', 1, $fields, $listing + ['detail_url' => 'https://dir.test/p/ann-lee'], [], 60, 'pending', null, 'r1',
            array_map(static fn($v): array => [['value' => $v] + $listing], $fields), [$listing + ['detail_url' => 'https://dir.test/p/ann-lee']]);
        $store = new \App\Test\Support\ArrayFillStore($schema, [$row]);
        $reader = new FakePageReader(static fn(string $url): array => FakePageReader::page([['name' => 'Ann Lee', 'phone' => '+44 20 7946 0099']], 'markdown-llm', 'detail') + ['text' => '']);
        $drops = static fn(string $host): array => ['phone', 'website'];   // DetailPhase::drops() after noteEnrichment, on every host

        (new GapFiller($reader))->round($store, null, null, $drops);

        $this->assertSame(['https://annlee.example'], array_column($reader->calls, 'url'), 'the own site read to confirm the phone; no detail read');
        $this->assertSame('+44 20 7946 0099', $store->rows['r1']->fields['phone'], 'the own site\'s value stands');
    }

    /**
     * A website that is no contact column (role meta: the comparison study's P1 schema) was never read by the enrichment,
     * so its pages gave the detail phase no evidence of it and the LLM read them again for it. With meta_website_evidence on
     * (it extends enrichment_evidence, on since 2026-11-20, and stays parked), the page the enrichment reads anyway is looked
     * at for the website too: counted, never written (the enrichment fills only the contact columns, as before), and no page
     * is fetched for it alone. As committed (meta_website_evidence off), only the contact columns count.
     */
    public function test_a_website_that_is_no_contact_column_is_counted_from_the_page_the_enrichment_reads(): void
    {
        $pages = [
            'https://www.dir.test/p/1' => '<p>Dr A, <a href="tel:+212522000001">call</a></p>',
            'https://www.dir.test/p/2' => '<p>Dr B <a href="tel:+212522000002">call</a> <a href="https://dr-b-dental.test/">Site web</a></p>',
        ];
        $scrape = new class($pages) implements ScrapeProvider {
            public int $n = 0;
            public function __construct(private array $pages) {}
            public function fetch(string $url, array $opts = []): string { $this->n++; return $this->pages[$url] ?? ''; }
        };
        $schema = [new Field(name: 'name', type: 'string', role: 'identity'), new Field(name: 'phone', type: 'phone', role: 'contact'),
            new Field(name: 'website', type: 'url', role: 'meta')];
        $contact = [$schema[1]];
        $row = static fn(int $i): Row => new Row(data: ['name' => "Dr $i"], provenance: ['url' => 'https://www.dir.test/list', 'detail_url' => "https://www.dir.test/p/$i"], missingFields: ['phone', 'website']);

        $off = new RowEnricher($scrape);
        $off->evidenceFrom($schema);
        $off->enrich($row(1), $contact);
        $this->assertSame(['phone' => [1, 1]], $off->takeYield('dir.test'), 'off: only the contact columns count, as before');

        putenv('SJ_PARKED_ON=enrichment_evidence,meta_website_evidence');
        $on = new RowEnricher($scrape);
        $on->evidenceFrom($schema);
        $a = $on->enrich($row(1), $contact);
        $b = $on->enrich($row(2), $contact);
        $this->assertSame(['phone' => [2, 2], 'website' => [2, 1]], $on->takeYield('dir.test'));
        $this->assertSame('+212522000002', $b->data['phone']);
        $this->assertArrayNotHasKey('website', $b->data, 'counted, never written: the enrichment fills the contact columns only');
        $this->assertArrayNotHasKey('website', $a->data);
        $this->assertSame(3, $scrape->n, 'no page fetched for the website alone');
        $c = $on->enrich(new Row(data: ['name' => 'Dr 3', 'phone' => '+212522000003'], provenance: ['url' => 'https://www.dir.test/list', 'detail_url' => 'https://www.dir.test/p/3'], missingFields: ['website']), $contact);
        $this->assertSame(3, $scrape->n, 'a row whose contact columns are filled is not read for its website');
        $this->assertSame([], $on->takeYield('dir.test'));
    }

    /** The study's P1 case end to end: its pages show the phone (the enrichment fills it) but no website, a meta column (meta_website_evidence). */
    public function test_a_meta_website_its_pages_never_showed_is_not_read_there_again_with_the_llm(): void
    {
        $this->ownPage = '<html><body><a href="tel:+442079460001">Call</a><p>Opening hours and services.</p></body></html>';
        $columns = [['name' => 'phone', 'type' => 'phone', 'role' => 'contact'], ['name' => 'website', 'type' => 'url', 'role' => 'meta']];
        putenv('SJ_PARKED_OFF=enrichment_evidence');
        [$svc, $id] = $this->ready($columns, ['phone', 'website']);
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->assertCount(5, $this->detailReads(), 'both off: its learn_after probe, with the LLM, for the website');

        // As committed (enrichment_evidence on since 2026-11-20, meta_website_evidence parked): the enrichment's pages count
        // for the phone only, and every row's detail page is read with the LLM for the website (the cost the change removes).
        $this->tearDown();
        $this->setUp();
        $this->ownPage = '<html><body><a href="tel:+442079460001">Call</a><p>Opening hours and services.</p></body></html>';
        [$svc, $id] = $this->ready($columns, ['phone', 'website']);
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->assertCount(20, $this->detailReads(), 'as committed: the detail pages read with the LLM for the website');

        $this->tearDown();
        $this->setUp();
        putenv('SJ_PARKED_ON=enrichment_evidence,meta_website_evidence');
        $this->ownPage = '<html><body><a href="tel:+442079460001">Call</a><p>Opening hours and services.</p></body></html>';
        [$svc, $id] = $this->ready($columns, ['phone', 'website']);
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->assertSame([], $this->detailReads(), 'on: the pages the enrichment read showed no website: not read for it');
        $this->assertContains('website', $svc->frontier($id)['hosts']['dir.test']['dropped']);
    }
}
