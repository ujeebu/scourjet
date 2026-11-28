<?php
namespace Test\Attribution;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, Plan, Row, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Attribution\Attribution;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Store\{ArrayRunRecorder, InMemoryRowSink, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * A listing page's entries keep only the values the page shows as theirs: the directory's own
 * number is given to none of them, a practice's number outside its practitioners' cards to
 * neither, and an entry named as the page's category is no entity. Fixtures are made up,
 * modelled on real pages.
 */
final class ListingAttributionTest extends TestCase
{
    /** @var list<Row> */
    private array $rows = [];
    private array $summary = [];

    private function harvest(array $entries, string $html, string $url, ?HostKnowledge $knowledge = null): void
    {
        $this->rows = [];
        $reader = new FakePageReader(static fn(): array => ['html' => $html] + FakePageReader::page($entries, 'html-llm', 'listing'));
        $serp = new class($url) implements SerpProvider {
            public function __construct(private string $url) {}
            public function search(string $q, array $o = []): array { return [['link' => $this->url]]; }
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
            'objective' => 'Find practices',
            'schema' => [
                ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
                ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
                ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
            ],
            'sources' => ['serp_location' => 'Morocco', 'keep_incomplete' => true],
            'dedup_key' => ['name'],
            'budget' => ['max_credits' => 1000, 'max_iterations' => 1, 'target_rows' => 0],
        ]);
        $orch = new CampaignOrchestrator(new Discoverer($serp, $reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scraper), new CampaignEvaluator(new FakeLlm(), 'm'),
            $sink, new ArrayRunRecorder(), new CostMeter(), $config);
        $orch->useHostKnowledge($knowledge);
        $out = $orch->run(Plan::fromArray(['discovery_mode' => 'search', 'seed_queries' => [$url], 'estimated_credits' => 1]), 'job');
        $this->summary = (array) ($out->retrospective['source_diagnostics']['attribution'] ?? []);
    }

    private function row(string $name): ?Row
    {
        foreach ($this->rows as $r) { if (($r->data['name'] ?? '') === $name) { return $r; } }
        return null;
    }

    private const DIRECTORY = '<html><head><script type="application/ld+json">{"@type":"Organization","url":"https://www.tripmed.example","telephone":"+18005550199"}</script></head><body>'
        . '<nav class="main-nav"><a href="/">Home</a></nav>'
        . '<div class="result"><h3>Clinique Les Pins</h3><p>Rabat, 12 rue des Pins</p></div>'
        . '<div class="result"><h3>Centre Dentaire Atlas</h3><p>Fes, 3 avenue Hassan II</p><a href="tel:+212535652202">05 35 65 22 02</a></div>'
        . '<footer><a href="tel:+18005550199">Call toll free +1-800-555-0199</a></footer></body></html>';

    public function test_the_directorys_own_number_is_given_to_none_of_its_entries_and_is_remembered(): void
    {
        $knowledge = new HostKnowledge();
        $this->harvest([['name' => 'Clinique Les Pins', 'phone' => '+18005550199'], ['name' => 'Centre Dentaire Atlas', 'phone' => '+212535652202']],
            self::DIRECTORY, 'https://www.tripmed.example/search/dentistry/morocco', $knowledge);

        $this->assertArrayNotHasKey('phone', $this->row('Clinique Les Pins')->data, 'the site\'s toll-free number is not the clinic\'s');
        $this->assertSame('+212535652202', $this->row('Centre Dentaire Atlas')->data['phone'] ?? null, 'a number in the entry\'s own card stays');
        $this->assertSame(['+18005550199'], $this->summary['tripmed.example']['site_contacts'] ?? null);
        $this->assertSame(['phone:05550199'], $knowledge->siteContacts('tripmed.example'), 'remembered for later searches');
    }

    private const PRACTICE_HOME = "# Votre sourire mérite l'excellence\n\nDes soins dentaires à Rabat.\n\n## Vos Praticiens\n\n### Dr. Amal Idrissi\n\nSpécialisée en esthétique dentaire et pédodontie.\n\n"
        . "### Dr. Karim Idrissi\n\nExpert en implantologie.\n\n## Le coin des enfants\n\nDécouvrez comment la visite devient un jeu pour vos enfants, avec des histoires, des dessins et des jeux.\n\n"
        . "## Vos Questions\n\nLa clinique est située au 12 rue des Pins, Agdal, Rabat. Facilement accessible en tramway et en voiture.\n\nVous pouvez prendre rendez-vous en appelant le 06 61 22 33 44.\n";

    public function test_a_practices_number_on_its_own_page_is_kept_on_each_practitioner_flagged_practice(): void
    {
        $this->harvest([['name' => 'Dr. Amal Idrissi', 'phone' => '06 61 22 33 44'], ['name' => 'Dr. Karim Idrissi', 'phone' => '06 61 22 33 44']],
            self::PRACTICE_HOME, 'https://clinique-lespins.example/');

        foreach (['Dr. Amal Idrissi', 'Dr. Karim Idrissi'] as $n) {
            $row = $this->row($n);
            $this->assertNotNull($row, "$n stays its own row: the practice number joins nothing");
            $this->assertNotEmpty($row->data['phone'] ?? null);
            $this->assertContains(Attribution::PRACTICE, (array) ($row->provenance['flags']['phone'] ?? []));
        }
        $this->assertCount(2, array_unique(array_map(static fn(Row $r): string => $r->dedupKey, $this->rows)), 'two practitioners, two rows');
    }

    private const CATEGORY = '<html><head><title>Garages autos Maroc | Annuaire Pro</title></head><body>'
        . '<ol class="breadcrumb"><li>Accueil</li><li>Maroc</li><li>Garages Autos</li></ol><h1>Garages autos au Maroc, 145 résultats</h1>'
        . '<div><h2>Garage Auto Marina</h2><a href="tel:0522111111">05 22 11 11 11</a></div>'
        . '<div><h2>Garage Benali Frères</h2><a href="tel:0522333333">05 22 33 33 33</a></div></body></html>';

    public function test_an_entry_named_as_the_pages_category_is_no_entity(): void
    {
        $this->harvest([['name' => 'Garage Auto Marina', 'phone' => '0522111111'], ['name' => 'Garage Auto', 'phone' => '0537856890'], ['name' => 'Garage Benali Frères', 'phone' => '0522333333']],
            self::CATEGORY, 'https://www.annuaire-pro.example/maroc/garages-autos.html');

        $this->assertNull($this->row('Garage Auto'), 'the category\'s own name, shown only as the page\'s label');
        $this->assertNotNull($this->row('Garage Auto Marina'));
        $this->assertNotNull($this->row('Garage Benali Frères'));
        $this->assertSame(1, $this->summary['annuaire-pro.example']['not_kept']['page_label'] ?? null);
    }
}
