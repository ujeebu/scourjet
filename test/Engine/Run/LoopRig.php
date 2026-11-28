<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Run\LoopParts;
use App\Lib\Harvester\Campaign\{CampaignScheduler, CampaignStepper, DetailReads, GapFillRounds, PagePipeline, PassEvents, PassTally};
use App\Lib\Harvester\{CostMeter, Discoverer, JobConfig, Row, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{FillStore, Normalizer, RowChanges};
use App\Lib\Harvester\Frontier\{Frontier, FrontierStore};
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Steering\SteeringProfile;
use App\Lib\Harvester\Store\{InMemoryRowSink, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;

/**
 * v1's pass as engine v2's action loop drives it (LoopParts), on a made-up web: each search answers the links $serp lists
 * for it (25 credits), each page the entries $pages lists for it (10 credits), no page has a next one. The rows the pass
 * keeps are stored with a row rev each (RigRows), as a search's row store keeps them, so what a step kept can be read.
 */
final class LoopRig
{
    public CostMeter $meter;
    public Frontier $frontier;
    public FrontierStore $store;
    public CampaignScheduler $scheduler;
    public PassTally $tally;
    public PassEvents $events;
    public CampaignStepper $stepper;
    public RigRows $rows;
    /** @var list<string> the pass's notices, in order */
    public array $notices = [];
    /** @var list<string> the pages read, in order */
    public array $read = [];
    public JobConfig $config;

    /**
     * @param array<string, list<string>> $serp search words => the links it answers
     * @param array<string, list<array<string, mixed>>> $pages a page's address => its entries
     * @param array<string, mixed> $budget
     * @param ?\Closure(string, CostMeter): void $readCost what reading a page spends (null: 10 credits on the meter); it may throw,
     *        as a read that failed (a request the pass's cap refused)
     * @param array<string, mixed> $own the search's own objective, schema, dedup key or sources, over the rig's (dentists: name, phone)
     */
    public static function make(array $serp, array $pages, array $budget = [], ?\Closure $readCost = null, array $own = []): self
    {
        $r = new self();
        $r->meter = $meter = new CostMeter();
        $reader = new FakePageReader(static function (string $url) use ($meter, $pages, $r, $readCost): array {
            if ($readCost !== null) { $readCost($url, $meter); } else { $meter->record('ujeebu', 'markdown', 10, 0.0); }
            $r->read[] = $url;
            return FakePageReader::page($pages[$url] ?? []);
        });
        $search = new class ($meter, $serp) implements SerpProvider {
            /** @param array<string, list<string>> $serp */
            public function __construct(private CostMeter $meter, private array $serp) {}
            public function search(string $query, array $opts = []): array
            {
                $this->meter->record('ujeebu', 'serp', 25, 0.0);
                return array_map(static fn(string $u): array => ['link' => $u, 'title' => (string) parse_url($u, PHP_URL_HOST)], $this->serp[$query] ?? []);
            }
        };
        $pager = new class implements Paginator {
            public function next(string $u, int $p, ?string $h = null): ?string { return null; }
        };
        $config = JobConfig::fromArray(array_replace([
            'objective' => 'Find dentist practices',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'phone', 'type' => 'string']],
            'dedup_key' => ['name'],
        ], $own, ['budget' => $budget + ['max_credits' => 2000, 'max_iterations' => 6, 'target_rows' => 0]]));
        $r->config = $config;
        $discoverer = new Discoverer($search, $reader, $pager);
        $discoverer->useSchema($config->schema());
        $r->tally = $tally = new PassTally($config->schema());
        $r->scheduler = CampaignScheduler::forBudget($config->budget(), $meter, $tally, null, null, null, null);
        $discoverer->stopWhen($r->scheduler->discoveryStop(...));
        $r->events = new PassEvents($meter, $tally, $r->scheduler, 0, static function (array $a) use ($r): void {
            if (($a['type'] ?? '') === 'notice') { $r->notices[] = (string) ($a['activity'] ?? $a['message'] ?? ''); }
        }, null);
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $r->rows = new RigRows($config->schema());
        $pipeline = new PagePipeline($config, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'),
            new RowEnricher($scrape, 'off'), new RigSink($r->rows), SteeringProfile::empty(), [], $r->scheduler, $tally, $r->events, 1);
        $details = new DetailReads(null, null, null, null, $meter, $r->scheduler, $r->events);
        $r->store = FrontierStore::inMemory('s');
        $r->frontier = $r->store->load();
        $r->stepper = new CampaignStepper($discoverer, $r->frontier, $r->store, $pipeline, $details, $r->scheduler, $r->events, $meter, [], 4, 4);
        return $r;
    }

    /** @param ?\Closure(): float $aiUsd the pass's AI dollars so far */
    public function parts(?\Closure $aiUsd = null): LoopParts
    {
        $details = new DetailReads(null, null, null, null, $this->meter, $this->scheduler, $this->events);
        $fill = new GapFillRounds(null, null, false, 0.0, $this->meter, $this->scheduler, $this->events, $this->tally);
        return new LoopParts($this->frontier, $this->stepper, $this->scheduler, $this->tally, $this->events, $fill, $details, $this->meter,
            $aiUsd ?? static fn(): float => 0.0, static fn(int $round): array => ['round' => $round], static fn(): ?string => null, $this->rows);
    }
}

/** The rows a rig's pass kept, each with its own row rev, as a search's row store keeps them. */
final class RigRows implements FillStore, RowChanges
{
    /** @var array<string, DatasetRow> */
    public array $rows = [];
    private int $rev = 0;

    /** @param list<mixed> $schema */
    public function __construct(private readonly array $schema) {}

    public function add(Row $row): void
    {
        $this->rev++;
        $id = substr(md5($row->dedupKey), 0, 12);
        $this->rows[$id] = new DatasetRow($id, 'ds', 1, $row->data, ['url' => (string) ($row->provenance['source_url'] ?? $row->provenance['url'] ?? '')], [], 0, 'kept', null,
            $row->dedupKey, rev: $this->rev);
    }

    public function schema(): array { return array_map(static fn($f): array => ['name' => $f->name, 'type' => $f->type], $this->schema); }
    public function objective(): string { return ''; }
    public function constraints(): array { return []; }
    public function rows(): array { return array_values($this->rows); }
    public function allRows(): array { return array_values($this->rows); }
    public function normalizer(): Normalizer { return new Normalizer([], [], false); }
    public function attemptKey(): string { return 'rig'; }
    public function update(string $rowId, callable $change): ?DatasetRow { return $this->rows[$rowId] ?? null; }
    public function rowRev(): int { return $this->rev; }

    public function savedSince(int $rev): array
    {
        return array_values(array_filter($this->rows, static fn(DatasetRow $r): bool => $r->rev > $rev));
    }
}

/** A row sink that keeps what it inserts in the rig's rows. */
final class RigSink implements RowSink
{
    private InMemoryRowSink $inner;

    public function __construct(private readonly RigRows $rows)
    {
        $this->inner = new InMemoryRowSink();
    }

    public function upsert(Row $row, ?int $runId): string
    {
        $r = $this->inner->upsert($row, $runId);
        if ($r === 'inserted') { $this->rows->add($row); }
        return $r;
    }

    public function isExcluded(string $dedupKey): bool { return $this->inner->isExcluded($dedupKey); }
    public function exists(string $dedupKey): bool { return $this->inner->exists($dedupKey); }
    public function countForRun(int $runId): int { return $this->inner->countForRun($runId); }
}
