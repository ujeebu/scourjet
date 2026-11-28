<?php

declare(strict_types=1);

namespace App\Test\Engine\Fill;

use App\Lib\Engine\EngineChoice;
use App\Lib\Engine\Fill\ColumnFill;
use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, RowEnricher, RowNormalizer};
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
use App\Test\Production\TempDir;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * A v2 pass with the column fill (battery run 3's tea shops: their price of 100 g of green tea 0%, on no listing, on each
 * shop's own green tea page): the listing gives the shops and their websites, the row target is met, and the closing fill
 * reads each shop's home page and its green tea page for the price alone, kept through the fill store; off, no such page is read.
 */
final class ColumnFillPassTest extends TestCase
{
    private const PRICE = 'Price of 100 g green tea (EUR)';
    private string $dir;
    private FakePageReader $reader;
    private string|false $parked;

    protected function setUp(): void
    {
        $this->dir = TempDir::make('sj_columnfill_');
        $this->reader = new FakePageReader(fn(string $url): array => ['fetched' => true] + $this->answer($url));
        $this->parked = getenv('SJ_PARKED_ON');
    }

    protected function tearDown(): void
    {
        putenv($this->parked === false ? 'SJ_PARKED_ON' : 'SJ_PARKED_ON=' . $this->parked);
        TempDir::remove($this->dir, 'sj_columnfill_');
    }

    private function answer(string $url): array
    {
        return match ($url) {
            'https://dir.example/shops' => FakePageReader::page([['Shop' => 'Teehaus Alpha', 'Website' => 'https://alpha.example/'],
                ['Shop' => 'Teehaus Beta', 'Website' => 'https://beta.example/']]),
            'https://alpha.example/', 'https://beta.example/' => ['text' => '# Teehaus ' . (str_contains($url, 'alpha') ? 'Alpha' : 'Beta')
                . "\n[Grüner Tee](" . $url . "gruen) [Kontakt](" . $url . 'kontakt)'] + FakePageReader::page([['Shop' => str_contains($url, 'alpha') ? 'Teehaus Alpha' : 'Teehaus Beta']], 'markdown-llm', 'detail'),
            'https://alpha.example/gruen' => ['text' => 'Teehaus Alpha: Sencha, 100 g 4,90 €'] + FakePageReader::page([['Shop' => 'Teehaus Alpha', self::PRICE => '4,90 €']], 'markdown-llm', 'detail'),
            'https://beta.example/gruen' => ['text' => 'Teehaus Beta: Gunpowder, 100 g 3,50 €'] + FakePageReader::page([['Shop' => 'Teehaus Beta', self::PRICE => '3,50 €']], 'markdown-llm', 'detail'),
            default => FakePageReader::page([]),
        };
    }

    /** @return array{RunService, string} */
    private function ready(): array
    {
        $exec = new class($this->reader) extends EngineRunExecutor {
            public function __construct(private FakePageReader $reader) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
                $pager = new class implements Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
                $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
                $orch = new CampaignOrchestrator(new Discoverer($serp, $this->reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
                    new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
                    new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), new CostMeter(), $config);
                $orch->useGapFiller(new GapFiller($this->reader));
                return $orch;
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Online shops in Germany selling loose-leaf tea, with website and the price of 100 g of green tea', [
            ['name' => 'Shop', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'Website', 'type' => 'url', 'role' => 'meta'],
            ['name' => self::PRICE, 'type' => 'price', 'role' => 'value'],
        ]);
        $svc->patchDataset($ds->id, static fn(\App\Lib\Harvester\Domain\Dataset $d): array => ['sources' => ['engine' => EngineChoice::V2,
            'terms' => [['language' => 'de', 'subject' => ['Grüner Tee'], 'entity' => ['Teeshop']]]] + $d->sources,
            'budget' => array_merge($d->budget, ['max_rows' => 2, 'max_credits' => 2000, 'max_iterations' => 6])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['https://dir.example/shops']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    /** @return array<string, string> shop => its price */
    private static function prices(RunService $svc, string $id): array
    {
        $out = [];
        foreach ($svc->rows($id) as $r) { $out[(string) $r->fields['Shop']] = (string) ($r->fields[self::PRICE] ?? ''); }
        ksort($out);
        return $out;
    }

    public function test_on_the_rows_in_hand_get_their_price_from_their_own_sites_page_for_it(): void
    {
        putenv('SJ_PARKED_ON=' . ColumnFill::SWITCH);
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame(['Teehaus Alpha' => '4,90 €', 'Teehaus Beta' => '3,50 €'], self::prices($svc, $id));
        $calls = array_values(array_filter($this->reader->calls, static fn(array $c): bool => str_ends_with($c['url'], '/gruen')));
        $this->assertCount(2, $calls);
        $this->assertSame(['Shop', self::PRICE], array_map(static fn($f): string => $f->name, $calls[0]['schema']), 'asked for the price alone');
        $run = $svc->runs($id)[0];
        $this->assertContains($run->summary['stopReason'] ?? null, ['target_rows', 'no_moves'], 'discovery is over: the closing fill ran');
        $trace = $run->summary['retrospective']['v2']['column_fill'] ?? [];
        $this->assertSame(2, $trace['columns'][self::PRICE]['filled'] ?? null);
        $this->assertSame(['reads' => 2, 'filled' => 2, 'unread' => 0], $trace['columns'][self::PRICE]['sources']['page:subject'] ?? null);
        $events = array_map(static fn($e): string => $e->message, $svc->runEvents($run->id));
        $this->assertNotEmpty(array_filter($events, static fn(string $m): bool => str_starts_with($m, 'Filled empty columns from the entries\' own pages: ' . self::PRICE . ' on 2 rows (4 pages)')));
    }

    public function test_off_no_page_is_read_for_the_price(): void
    {
        putenv('SJ_PARKED_ON');
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame(['Teehaus Alpha' => '', 'Teehaus Beta' => ''], self::prices($svc, $id));
        $this->assertSame([], array_values(array_filter(array_column($this->reader->calls, 'url'), static fn(string $u): bool => str_ends_with($u, '/gruen'))));
        $this->assertArrayNotHasKey('column_fill', $svc->runs($id)[0]->summary['retrospective']['v2'] ?? []);
    }
}
