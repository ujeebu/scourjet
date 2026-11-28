<?php
namespace Test\Service;

use App\Lib\Harvester\Service\RunServiceFactory;

use App\Lib\Harvester\Domain\{WorkspaceContext, Template, Dataset, DatasetRow, PlanVersion};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRunRepository, FileRunEventRepository, FileRowRepository};
use App\Lib\Harvester\Port\Default\{HeuristicFeasibilityEstimator, PricingCostEstimator, CoverageScorer, RuleSourceClassifier};
use App\Lib\Harvester\Service\{RunService, TemplateStore, PlanDrafter, RunExecutor};
use App\Lib\Harvester\Entity\MatchResult;
use PHPUnit\Framework\TestCase;

/**
 * The live pipeline merges a new listing into the stored row of the same entity: empty fields
 * are filled, every source is kept, user marks survive, and the run summary counts it.
 */
final class MergePipelineTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name',    'type' => 'string', 'required' => true, 'role' => 'identity'],
        ['name' => 'phone',   'type' => 'phone',  'required' => false, 'role' => 'contact'],
        ['name' => 'website', 'type' => 'url',    'required' => false, 'role' => 'contact'],
        ['name' => 'city',    'type' => 'string', 'required' => false, 'role' => 'location'],
    ];

    private string $dir;
    private FileRowRepository $rowRepo;
    /** @var list<callable(callable $onRow, RunService $svc): void> one per pass */
    private array $passes = [];
    private ?RunService $svc = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_merge_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->rowRepo = new FileRowRepository($this->dir . '/rows');
    }

    private function service(): RunService
    {
        $templates = new class implements TemplateStore {
            public function all(): array { return [new Template('leads', 'Leads', [['name' => 'name']], [])]; }
            public function get(string $k): ?Template { return null; }
        };
        $drafter = new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ""): array {
                return ['queries' => ['q'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []];
            }
        };
        $test = $this;
        $executor = new class($test) implements RunExecutor {
            public function __construct(private readonly MergePipelineTest $t) {}
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $this->t->runPass($onRow);
                return ['credits' => 0.0];
            }
        };
        return $this->svc = RunServiceFactory::compose(
            templates: $templates,
            datasets: new FileDatasetRepository($this->dir . '/ds'),
            plans: new FilePlanVersionRepository($this->dir . '/pv'),
            drafter: $drafter,
            feasibility: new HeuristicFeasibilityEstimator(),
            cost: new PricingCostEstimator(1.0),
            runs: new FileRunRepository($this->dir . '/runs'),
            runEvents: new FileRunEventRepository($this->dir . '/events'),
            rows: $this->rowRepo,
            scorer: new CoverageScorer(),
            classifier: new RuleSourceClassifier(),
            executor: $executor,
        );
    }

    /** @internal called by the fake executor */
    public function runPass(callable $onRow): void
    {
        $pass = array_shift($this->passes);
        if ($pass !== null) { $pass($onRow, $this->svc); }
    }

    private function dataset(array $dedupKey = [], bool $userSet = true): Dataset
    {
        $svc = $this->svc ?? $this->service();
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find practices', self::SCHEMA, ['mode' => 'search', 'serp_location' => 'MA']);
        if ($dedupKey !== []) { $ds = $svc->updateDataset($ds->id, ['dedupKey' => $dedupKey, 'dedupKeyUserSet' => $userSet]); }
        $svc->approvePlan($svc->draftPlan($ds->id)->id);
        return $ds;
    }

    private static function listing(string $url): array
    {
        return ['source' => 'extract', 'url' => $url, 'page' => 1];
    }

    public function test_second_source_fills_missing_field_on_existing_row(): void
    {
        $ds = $this->dataset();
        $this->passes[] = function (callable $onRow): void {
            $onRow(['name' => 'Dr. Amina Benali', 'phone' => '+212522000001', 'city' => 'Casablanca'], self::listing('https://first.test/list'));
            $onRow(['name' => 'Amina Benali', 'phone' => '0522000001', 'website' => 'https://benali-clinic.test', 'city' => 'Casablanca'], self::listing('https://second.test/list'));
        };
        $this->svc->startRun($ds->id);

        $rows = $this->svc->rows($ds->id);
        $this->assertCount(1, $rows, 'the second listing merged into the first');
        $row = $rows[0];
        $this->assertSame('https://benali-clinic.test', $row->fields['website']);
        $this->assertSame('Dr. Amina Benali', $row->fields['name'], 'the stored value stays');
        $this->assertSame(['first.test', 'second.test'], array_column($row->sources, 'host'));
        $this->assertSame('second.test', $row->fieldSources['website'][0]['host']);
        $this->assertSame(['first.test', 'second.test'], array_column($row->fieldSources['phone'], 'host'), 'the confirming source is recorded');
        $this->assertNotNull($row->updatedAt);
        $this->assertSame(2, $row->rev, 'insert took rev 1, the merge rev 2');
        $this->assertSame(2, $this->svc->rowRev($ds->id));
    }

    public function test_a_maps_row_merging_with_a_directory_row_has_two_distinct_hosts(): void
    {
        $ds = $this->dataset();
        $this->passes[] = function (callable $onRow): void {
            // As the discoverer hands over a maps place: its maps page is the source, no detail page.
            $onRow(['name' => 'Dr. Amina Benali', 'phone' => '+212522000001'], ['source' => 'maps', 'query' => 'q', 'url' => 'https://maps.google.com/?cid=1269', 'readable' => false]);
            $onRow(['name' => 'Amina Benali', 'phone' => '0522000001', 'city' => 'Casablanca'], self::listing('https://dir.test/list'));
        };
        $this->svc->startRun($ds->id);

        $rows = $this->svc->rows($ds->id);
        $this->assertCount(1, $rows);
        $this->assertSame(['maps.google.com', 'dir.test'], array_values(array_unique(array_column($rows[0]->sources, 'host'))));
        $this->assertFalse($rows[0]->sources[0]['readable'] ?? true, 'the place page is marked as never read');
    }

    public function test_a_website_that_is_a_profile_on_a_listing_host_of_the_search_is_not_kept(): void
    {
        $ds = $this->dataset();
        $this->passes[] = function (callable $onRow): void {
            // dir.test lists entries in this search; a maps place gives a profile there as its website.
            $onRow(['name' => 'Dr. Amina Benali', 'phone' => '+212522000001'], self::listing('https://dir.test/list'));
            $onRow(['name' => 'Omar Tazi Idrissi', 'phone' => '+212522000002', 'website' => 'https://dir.test/doctor/omar-tazi-idrissi'],
                ['source' => 'maps', 'query' => 'q', 'url' => 'https://maps.google.com/?cid=1', 'readable' => false]);
            // A deep page on a host named after the entity stays.
            $onRow(['name' => 'Karim Alaoui', 'phone' => '+212522000003', 'website' => 'https://alaoui.test/fr/equipe/karim'],
                ['source' => 'maps', 'query' => 'q', 'url' => 'https://maps.google.com/?cid=2', 'readable' => false]);
        };
        $this->svc->startRun($ds->id);

        $by = [];
        foreach ($this->svc->rows($ds->id) as $r) { $by[$r->fields['name']] = $r; }
        $this->assertArrayNotHasKey('website', $by['Omar Tazi Idrissi']->fields, 'a page of a listing host of the search');
        $this->assertSame('directory_profile', $by['Omar Tazi Idrissi']->source['not_own_site']['website']['reason'] ?? null);
        $this->assertSame('https://alaoui.test/fr/equipe/karim', $by['Karim Alaoui']->fields['website']);
    }

    public function test_merge_into_cut_row_keeps_cut(): void
    {
        $ds = $this->dataset();
        $this->passes[] = function (callable $onRow): void {
            $onRow(['name' => 'Omar Tazi Idrissi', 'phone' => '+212522000002', 'city' => 'Rabat'], self::listing('https://first.test/list'));
        };
        $this->svc->startRun($ds->id);
        $id = $this->svc->rows($ds->id)[0]->id;
        $this->svc->markRows($ds->id, [$id], 'cut', [$id => 'not a practice']);

        $this->passes[] = function (callable $onRow): void {
            $onRow(['name' => 'Omar Tazi Idrissi', 'phone' => '+212522000002', 'website' => 'https://tazi.test', 'city' => 'Rabat'], self::listing('https://second.test/list'));
        };
        $run = $this->svc->startRun($ds->id);

        $rows = $this->svc->rows($ds->id, ['includeCut' => true]);
        $this->assertCount(1, $rows, 'the cut row still blocks rediscovery');
        $this->assertSame('cut', $rows[0]->reviewState);
        $this->assertSame('not a practice', $rows[0]->reviewReason);
        $this->assertSame('https://tazi.test', $rows[0]->fields['website']);
        $this->assertSame(0, $run->summary['newRows']);
        $this->assertSame(1, $run->summary['merged']);
    }

    public function test_old_row_gets_field_sources_on_first_merge(): void
    {
        $ds = $this->dataset();
        // A row saved before field sources existed: no fieldSources, no sources, rev 0.
        $this->rowRepo->save(DatasetRow::fromArray([
            'id' => 'legacy0000001', 'datasetId' => $ds->id, 'cycle' => 1,
            'fields' => ['name' => 'Karim Alaoui Fassi', 'phone' => '+212522000003', 'city' => 'Fes'],
            'source' => ['host' => 'old.test', 'url' => 'https://old.test/list'],
            'validation' => [], 'qualityScore' => 50, 'reviewState' => 'kept', 'reviewReason' => null,
            'dedupKey' => 'name:karim alaoui fassi',
        ]));
        $this->passes[] = function (callable $onRow): void {
            $onRow(['name' => 'Karim Alaoui Fassi', 'phone' => '0522000003', 'website' => 'www.alaoui.test', 'city' => 'Fes'], self::listing('https://new.test/list'));
        };
        $this->svc->startRun($ds->id);

        $rows = $this->svc->rows($ds->id);
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame('legacy0000001', $row->id);
        $this->assertSame('kept', $row->reviewState);
        $this->assertSame('old.test', $row->fieldSources['name'][0]['host'], 'old values get their source from `source`');
        $this->assertSame(['old.test', 'new.test'], array_column($row->fieldSources['phone'], 'host'));
        $this->assertSame(['old.test', 'new.test'], array_column($row->sources, 'host'));
        $this->assertSame('www.alaoui.test', $row->fields['website']);
    }

    public function test_run_summary_counts_merged_and_filled(): void
    {
        $ds = $this->dataset();
        $this->passes[] = function (callable $onRow): void {
            $onRow(['name' => 'Salma Berrada Kettani', 'phone' => '+212522000004', 'city' => 'Tanger'], self::listing('https://a.test/list'));
            $onRow(['name' => 'Youssef Chraibi Amrani', 'city' => 'Tanger'], self::listing('https://a.test/list'));
            // Confirms the phone only: a merge, nothing filled.
            $onRow(['name' => 'Salma Berrada Kettani', 'phone' => '0522000004', 'city' => 'Tanger'], self::listing('https://b.test/list'));
            // Fills phone and website of the second row.
            $onRow(['name' => 'Youssef Chraibi Amrani', 'phone' => '+212522000005', 'website' => 'https://chraibi.test', 'city' => 'Tanger'], self::listing('https://b.test/list'));
            // The same page read again changes nothing: neither a merge nor a new row.
            $onRow(['name' => 'Youssef Chraibi Amrani', 'city' => 'Tanger'], self::listing('https://a.test/list'));
        };
        $run = $this->svc->startRun($ds->id);

        $this->assertCount(2, $this->svc->rows($ds->id));
        $this->assertSame(2, $run->summary['newRows']);
        $this->assertSame(2, $run->summary['merged']);
        $this->assertSame(2, $run->summary['filled'], 'phone and website were filled');
    }

    public function test_user_dedup_key_still_blocks_duplicates(): void
    {
        // Same name, conflicting phones: different entities to the resolver, but the user's own
        // duplicate key says one row per name, so the second listing merges.
        $listings = function (callable $onRow): void {
            $onRow(['name' => 'Nadia El Fassi', 'phone' => '+212522000006', 'city' => 'Agadir'], self::listing('https://a.test/list'));
            $onRow(['name' => 'nadia el fassi', 'phone' => '+212522000007', 'city' => 'Agadir'], self::listing('https://b.test/list'));
        };
        $ds = $this->dataset(['name']);
        $this->passes[] = $listings;
        $run = $this->svc->startRun($ds->id);
        $rows = $this->svc->rows($ds->id);
        $this->assertCount(1, $rows);
        $this->assertSame(1, $run->summary['merged']);
        $this->assertSame('+212522000006', $rows[0]->fields['phone'], 'the stored value stays');
        $this->assertCount(2, $rows[0]->fieldSources['phone'], 'the conflicting value is kept in the field sources');

        // Without a user key the conflicting phones keep them apart.
        $other = $this->dataset();
        $this->passes[] = $listings;
        $this->svc->startRun($other->id);
        $this->assertCount(2, $this->svc->rows($other->id));
    }

    public function test_a_default_dedup_key_on_the_name_does_not_merge_namesakes(): void
    {
        // The same key, synthesized rather than set by the user: the conflicting phones keep
        // the two namesakes apart, and the shared name is not a strong key at all.
        $ds = $this->dataset(['name'], false);
        $this->passes[] = function (callable $onRow): void {
            $onRow(['name' => 'Nadia El Fassi', 'phone' => '+212522000006', 'city' => 'Agadir'], self::listing('https://a.test/list'));
            $onRow(['name' => 'nadia el fassi', 'phone' => '+212522000007', 'city' => 'Agadir'], self::listing('https://b.test/list'));
            // A namesake elsewhere with no phone: the identity rule wants the places to agree.
            $onRow(['name' => 'Nadia El Fassi', 'city' => 'Oujda'], self::listing('https://c.test/list'));
        };
        $run = $this->svc->startRun($ds->id);
        $this->assertCount(3, $this->svc->rows($ds->id));
        $this->assertSame(0, $run->summary['merged']);
    }

    public function test_a_sighting_only_merges_and_is_never_inserted(): void
    {
        $ds = $this->dataset();
        $this->passes[] = function (callable $onRow): void {
            $onRow(['name' => 'Ali Mernissi Tazi', 'phone' => '+212522000010', 'city' => 'Fes'], self::listing('https://a.test/list'));
            // Sightings (duplicates the engine already handed over): one of the stored entity,
            // one the resolver can't tie to any row.
            $onRow(['name' => 'Ali Mernissi Tazi', 'phone' => '+212522000010', 'website' => 'https://mernissi.test', 'city' => 'Fes'],
                ['sighting' => true] + self::listing('https://b.test/list'));
            $onRow(['name' => 'Someone Else Entirely', 'city' => 'Fes'], ['sighting' => true] + self::listing('https://b.test/list'));
        };
        $run = $this->svc->startRun($ds->id);
        $rows = $this->svc->rows($ds->id);
        $this->assertCount(1, $rows, 'an unmatched sighting is dropped');
        $this->assertSame('https://mernissi.test', $rows[0]->fields['website']);
        $this->assertSame(1, $run->summary['newRows']);
        $this->assertSame(1, $run->summary['merged']);
    }

    public function test_exact_duplicate_without_keys_is_not_inserted_twice(): void
    {
        $ds = $this->dataset();
        $this->passes[] = function (callable $onRow): void {
            $onRow(['name' => 'Dr A'], self::listing('https://a.test/list'));
            $onRow(['name' => 'Dr A'], self::listing('https://b.test/list'));
        };
        $run = $this->svc->startRun($ds->id);
        $rows = $this->svc->rows($ds->id);
        $this->assertCount(1, $rows);
        $this->assertSame(['a.test', 'b.test'], array_column($rows[0]->sources, 'host'));
        $this->assertSame(1, $run->summary['merged']);
    }

    public function test_separate_entities_sharing_a_phone_get_shared_key_notes(): void
    {
        $ds = $this->dataset();
        $this->passes[] = function (callable $onRow): void {
            $onRow(['name' => 'Hicham Bennani Smires', 'phone' => '+212522000008', 'city' => 'Rabat'], self::listing('https://a.test/list'));
            $onRow(['name' => 'Leila Kabbaj Lahlou', 'phone' => '+212522000008', 'city' => 'Rabat'], self::listing('https://a.test/list'));
        };
        $this->svc->startRun($ds->id);
        $rows = $this->svc->rows($ds->id);
        $this->assertCount(2, $rows);
        $this->assertSame([$rows[0]->id], $rows[1]->notes['shared_key'][0]['rows']);
        $this->assertSame([$rows[1]->id], $rows[0]->notes['shared_key'][0]['rows'], 'the stored row is noted too');
        $this->assertSame('phone', $rows[0]->notes['shared_key'][0]['key']);
    }

    public function test_mark_and_merge_on_the_same_row_both_survive(): void
    {
        $ds = $this->dataset();
        $this->passes[] = function (callable $onRow): void {
            $onRow(['name' => 'Rachid Lazrak Berrada', 'phone' => '+212522000009', 'city' => 'Oujda'], self::listing('https://a.test/list'));
        };
        $this->svc->startRun($ds->id);
        $id = $this->svc->rows($ds->id)[0]->id;

        // The pass reads the row (unmarked) when it builds its index; the user cuts it mid-pass;
        // then the merge lands. The merge must not undo the cut.
        $this->passes[] = function (callable $onRow, RunService $svc) use ($ds, $id): void {
            $svc->markRows($ds->id, [$id], 'cut', [$id => 'closed']);
            $onRow(['name' => 'Rachid Lazrak Berrada', 'phone' => '+212522000009', 'website' => 'https://lazrak.test', 'city' => 'Oujda'], self::listing('https://b.test/list'));
            // A later mark must not undo the merge either.
            $svc->markRows($ds->id, [$id], 'keep');
        };
        $this->svc->startRun($ds->id);

        $row = $this->svc->rows($ds->id)[0];
        $this->assertSame('kept', $row->reviewState);
        $this->assertSame('https://lazrak.test', $row->fields['website']);
        $this->assertSame(['a.test', 'b.test'], array_column($row->sources, 'host'));
        $this->assertSame(2, $row->rev, 'marks are not row updates: only the merge took a rev');
    }

    public function test_listing_host_is_never_a_website_key(): void
    {
        // Two different practices whose website field holds the directory's own profile host
        // must not merge on it once that host has served as a listing.
        $ds = $this->dataset();
        $this->passes[] = function (callable $onRow): void {
            $onRow(['name' => 'Imane Sqalli Houssaini', 'website' => 'https://dir.test/p/1', 'city' => 'Rabat'], self::listing('https://dir.test/list'));
            $onRow(['name' => 'Imane Sqalli', 'website' => 'https://dir.test/p/2', 'city' => 'Meknes'], self::listing('https://dir.test/list'));
        };
        $this->svc->startRun($ds->id);
        $this->assertCount(2, $this->svc->rows($ds->id));
    }

    public function test_a_number_shared_by_200_rows_costs_linear_writes_and_bounded_notes(): void
    {
        // A listing prints its own booking number on every entry: 200 different entities.
        $ds = $this->dataset();
        $this->passes[] = function (callable $onRow): void {
            for ($i = 0; $i < 200; $i++) {
                $onRow(['name' => 'Person' . $i . ' Family' . $i, 'phone' => '+212522000777', 'city' => 'Rabat'], self::listing('https://dir.test/list?p=' . intdiv($i, 20)));
            }
        };
        $this->svc->startRun($ds->id);

        $rows = $this->svc->rows($ds->id);
        $this->assertCount(200, $rows, 'different entities never merge on the shared number');
        $this->assertLessThan(220, $this->svc->rowRev($ds->id), 'row writes stay linear in the rows');
        foreach ($rows as $r) {
            $refs = array_sum(array_map(static fn(array $e): int => count($e['rows']), (array) ($r->notes['shared_key'] ?? [])));
            $this->assertLessThanOrEqual(MatchResult::MAX_SHARED_REFS, $refs);
        }
        $this->assertSame([], $rows[199]->notes, 'a generic number is no longer noted');
        $this->assertSame([['key' => 'phone', 'value' => '+212522000777']], $this->svc->getDataset($ds->id)->stats['generic_keys']);
    }
}
