<?php
namespace Test\Campaign;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, Plan, Row, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Store\{ArrayRunRecorder, InMemoryRowSink, RowSink};
use App\Lib\Harvester\Validators\{MaskedValue, ValidatorRegistry};
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * A pass over a lead site's teaser page (the comparison study's d7leadfinder.com, made up here): its masked values are
 * never kept, its rows whose name it cuts short go to the sink marked to be cut, uncounted, and the host, most of whose rows
 * show placeholders, is read last for the rest of the pass, said in the Log and remembered for later searches. A directory's
 * real rows on the same pass are untouched.
 */
final class MaskedValuesPassTest extends TestCase
{
    /** @var list<Row> */
    private array $rows = [];
    /** @var list<string> */
    private array $said = [];

    private const TEASER = 'https://leads-teaser.test/app/view-leads/13169020/';
    private const DIRECTORY = 'https://dentists.test/casablanca';

    private function harvest(HostKnowledge $knowledge): void
    {
        $teaser = [];
        foreach (['CABINET DENTAIRE RA...', 'Dentiste Ain Sebaa - D...', 'Benbrahim Abderrahm...', 'Cabinet Dentaire Un...', 'CENTRE DENTAIRE DR ...'] as $i => $n) {
            $teaser[] = ['name' => $n, 'phone' => '212520' . $i . 'xxxx0', 'website' => 'https://cabden354188ef44ba' . $i . 'l.com'];
        }
        $teaser[] = ['name' => 'Digital Dental Clinic', 'phone' => '2125229xxxx6', 'website' => 'https://dr.jal869751f31427l.com'];
        $real = [['name' => 'Centre Dentaire Khalil', 'phone' => '+212520806806', 'website' => 'https://centredentairekhalil.ma'],
            ['name' => 'Clinique Dentaire Casa City Smile', 'phone' => '+212661188018', 'website' => 'https://casacitysmile.com']];
        $reader = new FakePageReader(static fn(string $url): array => FakePageReader::page(str_contains($url, 'leads-teaser') ? $teaser : $real, 'html-llm', 'listing'));
        $serp = new class implements SerpProvider {
            public function search(string $q, array $o = []): array { return [['link' => MaskedValuesPassTest::teaserUrl()], ['link' => MaskedValuesPassTest::directoryUrl()]]; }
        };
        $this->pass($reader, $serp, $knowledge);
    }

    private function pass(FakePageReader $reader, SerpProvider $serp, HostKnowledge $knowledge): void
    {
        $this->rows = [];
        $this->said = [];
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
            'objective' => 'Dentists in Casablanca, Morocco, with name, phone number and website',
            'schema' => [
                ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
                ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
                ['name' => 'website', 'type' => 'url', 'role' => 'meta'],
            ],
            'sources' => ['serp_location' => 'Morocco', 'keep_incomplete' => true],
            'dedup_key' => ['name'],
            'budget' => ['max_credits' => 1000, 'max_iterations' => 1, 'target_rows' => 0],
        ]);
        $orch = new CampaignOrchestrator(new Discoverer($serp, $reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scraper), new CampaignEvaluator(new FakeLlm(), 'm'),
            $sink, new ArrayRunRecorder(), new CostMeter(), $config);
        $orch->useHostKnowledge($knowledge);
        $said = &$this->said;
        $orch->onActivity(static function (array $a) use (&$said): void { $said[] = (string) ($a['activity'] ?? ''); });
        $orch->run(Plan::fromArray(['discovery_mode' => 'search', 'seed_queries' => ['dentists casablanca'], 'estimated_credits' => 1]), 'job');
    }

    public static function teaserUrl(): string { return self::TEASER; }
    public static function directoryUrl(): string { return self::DIRECTORY; }

    private function row(string $name): ?Row
    {
        foreach ($this->rows as $r) { if (($r->data['name'] ?? '') === $name) { return $r; } }
        return null;
    }

    public function test_a_teaser_pages_values_are_never_kept_and_its_host_is_read_last_and_remembered(): void
    {
        $knowledge = new HostKnowledge();
        $this->harvest($knowledge);

        // A name cut short: the row goes to the sink marked masked (stored cut: "the page hides this value"), its phone and site never values.
        $cut = $this->row('CABINET DENTAIRE RA...');
        $this->assertNotNull($cut);
        $this->assertTrue($cut->provenance['masked_identity'] ?? false);
        $this->assertArrayNotHasKey('phone', $cut->data);
        $this->assertArrayNotHasKey('website', $cut->data);
        $this->assertSame(MaskedValue::MASK_RUN, $cut->provenance['masked']['phone']['why']);
        // A real name with a masked phone and a hashed site: the masks leave its name alone, and a name alone is no row nor
        // lead: stored cut too ("the page hides its values: only the name is left").
        $fixed = $this->row('Digital Dental Clinic');
        $this->assertNotNull($fixed);
        $this->assertArrayNotHasKey('masked_identity', $fixed->provenance);
        $this->assertTrue($fixed->provenance['masked_name_only'] ?? false);
        $this->assertSame(['name' => 'Digital Dental Clinic'], $fixed->data);
        // The directory's rows are untouched.
        $this->assertSame('+212520806806', $this->row('Centre Dentaire Khalil')->data['phone'] ?? null);
        $this->assertSame('https://centredentairekhalil.ma', $this->row('Centre Dentaire Khalil')->data['website'] ?? null);
        $this->assertArrayNotHasKey('masked', $this->row('Centre Dentaire Khalil')->provenance);
        // The host: noted for later searches, and said.
        $this->assertSame(['leads-teaser.test'], $knowledge->maskingHosts(86400 * 90));
        $text = implode("\n", $this->said);
        $this->assertStringContainsString('6 rows of leads-teaser.test cut: the page hides their names', $text);
        $this->assertStringContainsString('leads-teaser.test hides its values behind placeholders (6 of 6 rows read there): it is read last', $text);
    }

    public function test_a_link_the_page_does_not_hold_is_never_kept_nor_followed(): void
    {
        $html = '<html><body><div><a href="https://dentists.test/p/khalil">Centre Dentaire Khalil</a> +212520806806</div>'
            . '<div>Clinique Dentaire Casa City Smile +212661188018 www.casacitysmile.test</div></body></html>';
        $entries = [['name' => 'Centre Dentaire Khalil', 'phone' => '+212520806806', '_detail_url' => 'https://dentists.test/p/khalil'],
            ['name' => 'Clinique Dentaire Casa City Smile', 'phone' => '+212661188018', 'website' => 'https://casacitysmile.test',
                '_detail_url' => 'https://dentists.test/p/42551031/9bb6ed3e1a73e1f1f0d9e0c0d8e8f8f8'],
            ['name' => 'Centre Dentaire Maarif', 'phone' => '+212522111222', 'website' => 'https://centre-maarif.test']];
        $this->harvestPage($entries, $html);
        $this->assertSame('https://dentists.test/p/khalil', $this->row('Centre Dentaire Khalil')->provenance['detail_url'] ?? null, 'a link on the page stays');
        $smile = $this->row('Clinique Dentaire Casa City Smile');
        $this->assertArrayNotHasKey('detail_url', $smile->provenance, 'an invented entry link is never followed');
        $this->assertSame(['https://dentists.test/p/42551031/9bb6ed3e1a73e1f1f0d9e0c0d8e8f8f8'], $smile->provenance['invented_links']);
        $this->assertSame('https://casacitysmile.test', $smile->data['website'] ?? null, 'a site the page writes as text stays');
        $this->assertSame(self::DIRECTORY, $smile->provenance['url'], 'its source stays the page read');
        $maarif = $this->row('Centre Dentaire Maarif');
        $this->assertArrayNotHasKey('website', $maarif->data, 'a website the page never names is left out');
        $this->assertStringContainsString('2 links the reader gave for entries of dentists.test are not on the page it read: left out, never followed', implode("\n", $this->said));
    }

    /** One directory page ($html) read for $entries. @param list<array<string, mixed>> $entries */
    private function harvestPage(array $entries, string $html): void
    {
        $reader = new FakePageReader(static fn(string $url): array => ['html' => $html] + FakePageReader::page($entries, 'html-llm', 'listing'));
        $serp = new class implements SerpProvider {
            public function search(string $q, array $o = []): array { return [['link' => MaskedValuesPassTest::directoryUrl()]]; }
        };
        $this->pass($reader, $serp, new HostKnowledge());
    }

    public function test_off_the_values_are_kept_as_read(): void
    {
        putenv('SJ_STRICTNESS_OFF=masked_value');
        try {
            $this->harvest(new HostKnowledge());
            $this->assertArrayNotHasKey('masked', $this->row('Digital Dental Clinic')->provenance);
            $this->assertArrayNotHasKey('masked_identity', $this->row('CABINET DENTAIRE RA...')->provenance);
            $this->assertSame('https://dr.jal869751f31427l.com', $this->row('Digital Dental Clinic')->data['website'] ?? null, 'as before: kept as read');
        } finally {
            putenv('SJ_STRICTNESS_OFF');
        }
    }
}
