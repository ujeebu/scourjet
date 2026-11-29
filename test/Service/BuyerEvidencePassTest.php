<?php
namespace Test\Service;

use App\Lib\Harvester\Discovery\BuyerSources;
use App\Lib\Harvester\Domain\{Dataset, PlanVersion, Template, WorkspaceContext};
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Port\Default\{CoverageScorer, HeuristicFeasibilityEstimator, PricingCostEstimator, RuleSourceClassifier};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{PlanDrafter, RunExecutor, RunService, RunServiceFactory, TemplateStore};
use App\Lib\Harvester\Understanding\Assignment;
use PHPUnit\Framework\TestCase;

/**
 * Each row of a search for the users of a subject (buyer_sources, with relation_direction) carries its evidence: the page's
 * words naming it a user, and the page, in its notes; a row read again on a page that names it takes that page's words when
 * it had none. At the pass end a result no page names so is kept, its identity flagged unconfirmed, and both are said.
 */
final class BuyerEvidencePassTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private const SCHEMA = [
        ['name' => 'company_name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
        ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
    ];

    private string $dir;
    /** @var ?callable(callable): void */
    private $pass = null;
    private RunService $svc;

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->dir = sys_get_temp_dir() . '/sj_buyer_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $templates = new class implements TemplateStore {
            public function all(): array { return [new Template('leads', 'Leads', [['name' => 'company_name']], [])]; }
            public function get(string $k): ?Template { return null; }
        };
        $drafter = new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array {
                return ['queries' => ['q'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []];
            }
        };
        $executor = new class($this) implements RunExecutor {
            public function __construct(private readonly BuyerEvidencePassTest $t) {}
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { $this->t->runPass($onRow); return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::compose(templates: $templates, datasets: new FileDatasetRepository($this->dir . '/ds'),
            plans: new FilePlanVersionRepository($this->dir . '/pv'), drafter: $drafter, feasibility: new HeuristicFeasibilityEstimator(),
            cost: new PricingCostEstimator(1.0), runs: new FileRunRepository($this->dir . '/runs'), runEvents: new FileRunEventRepository($this->dir . '/events'),
            rows: new FileRowRepository($this->dir . '/rows'), scorer: new CoverageScorer(), classifier: new RuleSourceClassifier(), executor: $executor);
    }

    protected function tearDown(): void
    {
        putenv(Parked::ENV);
        $this->restoreSwitches();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @internal the fake executor's pass */
    public function runPass(callable $onRow): void { if ($this->pass !== null) { ($this->pass)($onRow); } }

    /** @return array{0: array<string, \App\Lib\Harvester\Domain\DatasetRow>, 1: list<string>} the rows by name, and the pass's notices */
    private function search(): array
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Companies that use web data APIs', self::SCHEMA,
            ['mode' => 'search', 'entity_type' => 'company', 'relation' => ['word' => 'users', 'direction' => Assignment::OTHER_KIND, 'subject' => 'web data APIs']]);
        $this->svc->approvePlan($this->svc->draftPlan($ds->id)->id);
        $this->pass = static function (callable $onRow): void {
            $onRow(['company_name' => 'Acme Retail', 'website' => 'https://acme-retail.test'],
                ['source' => 'extract', 'url' => 'https://vendor-a.test/customers', 'page' => 1, 'relation_quote' => 'Acme Retail uses Vendor A to track prices.']);
            $onRow(['company_name' => 'Borealis Foods', 'website' => 'https://borealis.test'], ['source' => 'extract', 'url' => 'https://list.test/companies', 'page' => 1]);
            $onRow(['company_name' => 'Cobalt Travel', 'website' => 'https://cobalt.test'], ['source' => 'extract', 'url' => 'https://list.test/companies', 'page' => 1]);
            // Cobalt read again where a page names it a user: it takes that page's words, with the page.
            $onRow(['company_name' => 'Cobalt Travel', 'website' => 'https://cobalt.test'],
                ['source' => 'extract', 'url' => 'https://vendor-b.test/case-studies', 'page' => 1, 'relation_quote' => 'Cobalt Travel scrapes fares with Vendor B.']);
        };
        $this->svc->startRun($ds->id);
        $rows = [];
        foreach ($this->svc->rows($ds->id) as $r) { $rows[(string) $r->fields['company_name']] = $r; }
        $said = [];
        foreach ($this->svc->runs($ds->id) as $run) {
            foreach ($this->svc->runEvents($run->id) as $e) { $said[] = (string) $e->message; }
        }
        return [$rows, $said];
    }

    private static function flags(\App\Lib\Harvester\Domain\DatasetRow $r): array
    {
        return array_values(array_unique(array_merge(...array_map(static fn($e): array => (array) ($e['flags'] ?? []), (array) ($r->fieldSources['company_name'] ?? [])))));
    }

    public function test_each_row_keeps_the_page_naming_it_a_user_and_one_no_page_names_is_kept_unconfirmed(): void
    {
        putenv(Parked::ENV . '=relation_direction,buyer_sources');
        [$rows, $said] = $this->search();

        $this->assertSame(['quote' => 'Acme Retail uses Vendor A to track prices.', 'url' => 'https://vendor-a.test/customers'], $rows['Acme Retail']->notes['evidence']);
        $this->assertSame(['quote' => 'Cobalt Travel scrapes fares with Vendor B.', 'url' => 'https://vendor-b.test/case-studies'], $rows['Cobalt Travel']->notes['evidence']);
        $this->assertArrayNotHasKey('evidence', $rows['Borealis Foods']->notes);
        $this->assertSame([BuyerSources::NO_EVIDENCE], self::flags($rows['Borealis Foods']));
        $this->assertSame([], self::flags($rows['Acme Retail']));
        $this->assertSame('pending', $rows['Borealis Foods']->reviewState, 'kept, never cut');
        $this->assertContains('2 of 3 rows carry the page that names them users of web data APIs, quoted. 1 needs a check: no page read names it so; not in the results until you restore it.', $said);
        // The evidence goes to the row-kind net with the row's values, and to the cell bar.
        $this->assertSame('Acme Retail uses Vendor A to track prices.', BuyerSources::checkValues($rows['Acme Retail'])['relation_evidence']);
        $this->assertSame(['quote' => 'Acme Retail uses Vendor A to track prices.', 'url' => 'https://vendor-a.test/customers'],
            \App\Lib\Harvester\Service\Workbook::gridRow($rows['Acme Retail'], ['company_name', 'website'])['evidence']);
    }

    public function test_off_no_row_is_flagged_and_nothing_is_said(): void
    {
        [$rows, $said] = $this->search();
        $this->assertSame([], self::flags($rows['Borealis Foods']));
        $this->assertSame([], array_values(array_filter($said, static fn(string $m): bool => str_contains($m, 'names them users'))));
        $this->assertSame($rows['Borealis Foods']->fields, BuyerSources::checkValues($rows['Borealis Foods']), 'the kind net is given its values as before');
    }
}
