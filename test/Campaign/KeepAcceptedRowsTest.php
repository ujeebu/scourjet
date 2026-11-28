<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\Campaign\{CampaignScheduler, LeadBook, PagePipeline, PassEvents, PassTally, RowFates, TallyingFillStore};
use App\Lib\Harvester\{CostMeter, JobConfig, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\ScrapeProvider;
use App\Lib\Harvester\Steering\SteeringProfile;
use App\Lib\Harvester\Store\InMemoryRowSink;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Every row past the gate gets one fate (Campaign\RowFates), said for its page and counted for the pass; with the parked
 * keep_accepted_rows on, the rows of a page already read that come after the row target was met on it are stored (marked
 * past_target, never enriched, left to later passes' fills), never a row that fails a check. Made-up records.
 */
final class KeepAcceptedRowsTest extends TestCase
{
    /** @var list<array<string,mixed>> */
    private array $events = [];
    private object $sink;
    private PassTally $tally;
    use \App\Test\Support\CommittedSwitches;

    /** keep_accepted_rows is on as committed: each test starts with it off and turns it on by name. */
    protected function setUp(): void
    {
        $this->parked([], ['keep_accepted_rows']);
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    private function pipeline(int $target, array $sources = [], ?FakeLlm $judge = null, array $schema = []): PagePipeline
    {
        $config = JobConfig::fromArray([
            'objective' => 'Find records',
            'sources' => $sources,
            'schema' => $schema ?: [
                ['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'],
                ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
                ['name' => 'note', 'type' => 'string'],
            ],
            'dedup_key' => ['label'],
            'budget' => ['max_credits' => 1000, 'max_iterations' => 2, 'target_rows' => $target],
        ]);
        $meter = new CostMeter();
        $this->tally = new PassTally($config->schema());
        $scheduler = CampaignScheduler::forBudget($config->budget(), $meter, $this->tally, null, null, static fn(): bool => false, null);
        $events = new PassEvents($meter, $this->tally, $scheduler, $target, function (array $a): void { $this->events[] = $a; }, null);
        $this->sink = new class implements \App\Lib\Harvester\Store\RowSink {
            /** @var array<string, \App\Lib\Harvester\Row> */
            public array $rows = [];
            private InMemoryRowSink $inner;
            public function __construct() { $this->inner = new InMemoryRowSink(); }
            public function upsert(\App\Lib\Harvester\Row $row, ?int $runId): string
            {
                $r = $this->inner->upsert($row, $runId);
                if ($r === 'inserted') { $this->rows[(string) ($row->data['label'] ?? '')] = $row; }
                return $r;
            }
            public function isExcluded(string $k): bool { return $this->inner->isExcluded($k); }
            public function exists(string $k): bool { return $this->inner->exists($k); }
            public function countForRun(int $r): int { return $this->inner->countForRun($r); }
        };
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        return new PagePipeline($config, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge($judge ?? new FakeLlm(), 'm'),
            new RowEnricher($scrape, 'off'), $this->sink, SteeringProfile::empty(), ['phone'], $scheduler, $this->tally, $events, 1);
    }

    /** Four records on one page, each with its own detail page (so each would be enriched for its phone). */
    private static function page(): array
    {
        $cand = static fn(string $label): array => ['data' => ['label' => $label, 'note' => 'listed'],
            'provenance' => ['url' => 'https://records.test/list', 'source' => 'serp', 'detail_url' => 'https://records.test/r/' . strtolower($label)]];
        return [$cand('Alpha'), $cand('Beta'), $cand('Gamma'), $cand('Delta')];
    }

    private function activities(): array
    {
        return array_column($this->events, 'activity');
    }

    public function test_off_the_rows_after_the_target_was_met_on_the_page_are_not_stored_and_said(): void
    {
        $p = $this->pipeline(2);
        $r = $p->process(self::page(), ['url' => 'https://records.test/list', 'page' => 1]);

        $this->assertSame(2, $r['new']);
        $this->assertSame(['Alpha', 'Beta'], array_keys($this->sink->rows));
        $this->assertContains('rows past the gate: 4; stored 2; not stored: target_met 2', $this->activities());
        $this->assertSame(['passed_gate' => 4, 'stored' => 2, 'target_met' => 2, 'not_stored' => 2], $p->fates()->summary());
    }

    public function test_on_the_rows_of_a_page_read_after_the_target_was_met_are_stored_marked_and_never_enriched(): void
    {
        $this->parked(['keep_accepted_rows']);
        $p = $this->pipeline(2);
        $r = $p->process(self::page(), ['url' => 'https://records.test/list', 'page' => 1]);

        $this->assertSame(4, $r['new']);
        $this->assertSame(['Alpha', 'Beta', 'Gamma', 'Delta'], array_keys($this->sink->rows));
        $this->assertSame([null, null, true, true], array_map(static fn($row) => $row->provenance[RowFates::PAST_TARGET] ?? null, array_values($this->sink->rows)));
        $enriched = array_values(array_filter($this->activities(), static fn(string $a): bool => str_starts_with($a, 'enriching: ')));
        $this->assertSame(['enriching: Alpha', 'enriching: Beta'], $enriched, 'no new spend once the target is met');
        $this->assertSame(['https://records.test/r/alpha', 'https://records.test/r/beta'], $r['touched'], 'their detail pages are left to later passes');
        $this->assertContains('rows past the gate: 4; stored 2, stored_past_target 2', $this->activities());
        $this->assertSame(4, $this->tally->total());
    }

    public function test_on_a_row_that_fails_a_check_is_still_never_stored(): void
    {
        $this->parked(['keep_accepted_rows']);
        $judge = (new FakeLlm())->pushExtract(['verdicts' => [
            ['index' => 0, 'on_target' => true, 'plausible' => true],
            ['index' => 1, 'on_target' => true, 'plausible' => true],
            ['index' => 2, 'on_target' => false, 'plausible' => true],
            ['index' => 3, 'on_target' => true, 'plausible' => false],
        ]]);
        $p = $this->pipeline(1, ['entity_type' => 'record'], $judge);
        $p->process(self::page(), ['url' => 'https://records.test/list', 'page' => 1]);

        $this->assertSame(['Alpha', 'Beta'], array_keys($this->sink->rows), 'the row check left Gamma and Delta out');
        $this->assertSame(['passed_gate' => 4, 'stored' => 1, 'stored_past_target' => 1, 'row_check' => 2, 'not_stored' => 2], $p->fates()->summary());
    }

    public function test_on_a_row_past_the_target_whose_own_values_fail_the_request_is_not_stored(): void
    {
        // Before the target such a row is stored and cut at the pass end; past it, it is not stored at all.
        $this->parked(['keep_accepted_rows']);
        $schema = [['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'deadline', 'type' => 'date']];
        $p = $this->pipeline(1, ['constraints' => [['column' => 'deadline', 'comparison' => 'at_least', 'bound' => '2027-02-01']]], null, $schema);
        $cand = static fn(string $label, string $deadline): array => ['data' => ['label' => $label, 'deadline' => $deadline],
            'provenance' => ['url' => 'https://records.test/list', 'source' => 'serp']];
        $p->process([$cand('Alpha', '2027-03-01'), $cand('Beta', '2026-12-18'), $cand('Gamma', '2027-04-02'), $cand('Delta', '')],
            ['url' => 'https://records.test/list', 'page' => 1]);

        $this->assertSame(['Alpha', 'Gamma', 'Delta'], array_keys($this->sink->rows), 'Delta\'s deadline is unknown: it fails nothing, it waits');
        $this->assertSame(['passed_gate' => 4, 'stored' => 1, 'stored_past_target' => 2, 'fails_request' => 1, 'not_stored' => 1], $p->fates()->summary());
    }

    public function test_on_the_pass_fills_skip_the_rows_stored_past_the_target_later_passes_fill_them(): void
    {
        $this->parked(['keep_accepted_rows']);
        $this->pipeline(2)->process(self::page(), ['url' => 'https://records.test/list', 'page' => 1]);
        $stored = static fn(string $id, string $label): DatasetRow => new DatasetRow($id, 'ds', 1, ['label' => $label], [], [], 50, 'pending', null, 'label:' . strtolower($label));
        $inner = new class([$stored('r1', 'Alpha'), $stored('r3', 'Gamma'), $stored('r9', 'Omega')]) implements \App\Lib\Harvester\Entity\FillStore {
            public function __construct(private readonly array $rows) {}
            public function schema(): array { return []; }
            public function objective(): string { return ''; }
            public function constraints(): array { return []; }
            public function rows(): array { return $this->rows; }
            public function allRows(): array { return $this->rows; }
            public function normalizer(): \App\Lib\Harvester\Entity\Normalizer { return \App\Lib\Harvester\Entity\Normalizer::forLocation(null); }
            public function attemptKey(): string { return 'k'; }
            public function update(string $rowId, callable $change): ?DatasetRow { return null; }
        };
        $fills = new TallyingFillStore($inner, $this->tally);

        $this->assertSame(['r1', 'r9'], array_map(static fn(DatasetRow $r): string => $r->id, $fills->rows()), 'Gamma waits: stored past the target this pass');
        $this->assertSame(['r1', 'r3', 'r9'], array_map(static fn(DatasetRow $r): string => $r->id, $fills->allRows()));
    }

    public function test_every_row_past_the_gate_has_one_fate(): void
    {
        $book = new LeadBook();
        $schema = [
            ['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'subscriber_count', 'type' => 'number'],
            ['name' => 'channel_link', 'type' => 'url'],
        ];
        $judge = (new FakeLlm())->pushExtract(['verdicts' => [
            ['index' => 0, 'on_target' => true, 'plausible' => true],
            ['index' => 1, 'on_target' => true, 'plausible' => true],
            ['index' => 2, 'on_target' => false, 'plausible' => true],
        ]]);
        $p = $this->pipeline(0, ['entity_type' => 'channel'], $judge, $schema);
        $p->useLeads($book);
        $prov = ['url' => 'https://roundup.example/best', 'source' => 'extract'];
        $p->process([
            ['data' => ['label' => 'Alpha Money'], 'provenance' => $prov],
            ['data' => ['label' => 'Beta Cash', 'subscriber_count' => '2.1M'], 'provenance' => $prov],
            ['data' => ['label' => 'Gamma Ads', 'subscriber_count' => '9'], 'provenance' => $prov],
        ], ['url' => 'https://roundup.example/best', 'source' => 'extract', 'page' => 1, 'page_text' => '<li>Alpha Money</li><li>Beta Cash, 2.1M subscribers</li><li>Gamma Ads, 9 subscribers</li>']);

        $this->assertSame(['passed_gate' => 3, 'stored' => 1, 'row_check' => 1, 'named_only' => 1, 'not_stored' => 2], $p->fates()->summary());
        $this->assertContains('rows past the gate: 3; stored 1; not stored: row_check 1, named_only 1', $this->activities());
        $this->assertSame(['open' => 1, 'new' => 1, 'promoted' => 0], $book->counts(), 'the named entry is kept as a lead, not lost');
    }
}
