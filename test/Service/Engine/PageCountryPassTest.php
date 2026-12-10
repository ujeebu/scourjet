<?php
namespace Test\Service\Engine;

use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport, RetryingTransport};
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmRecorder, LlmReplay, TaphraLlm};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Service\{EngineRunExecutor, RunServiceFactory};
use App\Lib\Harvester\Store\RowSink;
use App\Test\Eval\Golden\{GoldenCases, GoldenReader, GoldenSite};
use App\Test\Eval\PublicSets;
use App\Test\Eval\Replay\ReplayExecutor;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\{AI, ProviderInterface};

/**
 * A pass through the production wiring (EngineRunExecutor) reads each page from the country it needs: a listing on the
 * country's own domain and one on a generic host of a search in Morocco are both asked with proxy_country=MA, and the
 * pass's recorded start state says it sent page countries, so its replay sends them too. The rows are those of the same
 * pass without page countries: the country changes what is asked, never what is read from the answer.
 */
final class PageCountryPassTest extends TestCase
{
    private const PAGES = [
        'https://annuaire.example.ma/dentistes' => "Dentistes a Casablanca\n\nCabinet Alpha, Maarif\nCabinet Beta, Anfa\n",
        'https://clinics.example.com/morocco' => "Dental clinics in Morocco\n\nGamma Dental, Rabat\n",
    ];
    private const EXTRACTIONS = [
        'https://annuaire.example.ma/dentistes' => [['name' => 'Cabinet Alpha'], ['name' => 'Cabinet Beta']],
        'https://clinics.example.com/morocco' => [['name' => 'Gamma Dental']],
    ];

    /** @return array{rows: list<string>, markdown: list<array<string, string>>, states: list<array<string, mixed>>} */
    private function pass(bool $countries, bool $record): array
    {
        class_exists(GoldenCases::class);   // GoldenSite and GoldenReader live beside it
        $tmp = sys_get_temp_dir() . '/sj_pagecountry_pass_' . bin2hex(random_bytes(3));
        $storage = "$tmp/scourjet";
        @mkdir($storage, 0777, true);
        $keep = ['SCOURJET_STORAGE', 'UJEEBU_PROD_KEY', 'ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'SERPER_API_KEY', \App\Lib\Harvester\Parked::ENV];
        $env = [];
        foreach ($keep as $k) { $env[$k] = getenv($k); }
        $logged = ini_set('error_log', '/dev/null');
        $previous = null;
        try {
            putenv("SCOURJET_STORAGE=$storage");
            putenv('UJEEBU_PROD_KEY=page-country-offline');
            foreach (['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'SERPER_API_KEY'] as $k) { putenv("$k="); }
            putenv(\App\Lib\Harvester\Parked::ENV . '=');
            $web = new AskedWeb(new GoldenSite(self::PAGES, array_keys(self::PAGES)));
            $executor = new CountryExecutor($web, new GoldenReader(self::PAGES, self::EXTRACTIONS, [], []), $countries);
            $svc = RunServiceFactory::fileBacked($storage, new TaphraLlm(), $executor, false, new FileCancellationStore("$storage/cancel"));
            $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Morocco', [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
                ['mode' => 'search', 'search_terms' => ['dentistes maroc'], 'enrich' => 'off', 'serp_location' => 'Morocco', 'entity_type' => 'dental practice'], ['serp' => ['ujeebu-prod']]);
            (new FilePlanVersionRepository("$storage/plans"))->save(new PlanVersion('countryplan1', $ds->id, 1, 1,
                ['queries' => ['dentistes maroc'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []], PlanStatus::Approved, [], [], [], gmdate('c'), gmdate('c')));
            $file = "$tmp/llm-log/run.jsonl.gz";
            if ($record) {
                $previous = ActiveLlmTape::swap(LlmRecorder::open("$tmp/llm-log", 'ds', 'run', 50_000_000, 90, 500_000_000));
                $file = LlmRecorder::file("$tmp/llm-log", 'ds', 'run');
            }
            $svc->searchLoop()->begin($ds->id, ['max_passes' => 1, 'max_rows' => 10]);
            $rows = array_map(static fn($r): string => (string) ($r->fields['name'] ?? ''), (new RowStores("$storage/rows"))->forDataset($ds->id));
            sort($rows);
            $markdown = [];
            foreach ($web->asked as $u) {
                if (!str_contains((string) parse_url($u, PHP_URL_PATH), '/markdown')) { continue; }
                parse_str((string) parse_url($u, PHP_URL_QUERY), $q);
                $markdown[] = array_intersect_key($q, ['url' => 1, 'proxy_country' => 1, 'proxy_type' => 1]);
            }
            $states = $record && is_file($file) ? LlmReplay::fromFiles([$file])->states() : [];
            return ['rows' => $rows, 'markdown' => $markdown, 'states' => $states];
        } finally {
            if ($record) { ActiveLlmTape::swap($previous); }
            AI::reset();
            foreach ($env as $k => $v) { putenv($v === false ? $k : "$k=$v"); }
            ini_set('error_log', (string) $logged);
            PublicSets::removeTree($tmp);
        }
    }

    public function test_a_pass_reads_each_page_from_its_country_and_its_recording_says_so(): void
    {
        $on = $this->pass(true, true);
        $this->assertSame(['Cabinet Alpha', 'Cabinet Beta', 'Gamma Dental'], $on['rows']);
        $byUrl = array_column($on['markdown'], 'proxy_country', 'url');
        $this->assertSame('MA', $byUrl['https://annuaire.example.ma/dentistes'] ?? null, 'its own domain');
        $this->assertSame('MA', $byUrl['https://clinics.example.com/morocco'] ?? null, 'a generic host: the search\'s country');
        $this->assertCount(count($on['markdown']), array_filter(array_column($on['markdown'], 'proxy_country')), 'every page read carries it');
        $this->assertSame([], array_column($on['markdown'], 'proxy_type'), 'never a proxy type because of it');
        $this->assertTrue((bool) ($on['states'][0]['page_country'] ?? false), 'the start state says so: its replay sends them too');

        $off = $this->pass(false, false);
        $this->assertSame($on['rows'], $off['rows'], 'the same rows');
        $this->assertSame([], array_filter(array_column($off['markdown'], 'proxy_country')), 'none sent when the pass sends none');
    }
}

/** The production wiring with its two ways out replaced (as Replay\ReplayExecutor), and page countries on or off. */
final class CountryExecutor extends EngineRunExecutor
{
    public function __construct(private readonly HttpTransport $transport, private readonly ProviderInterface $llm, private readonly bool $countries)
    {
        parent::__construct(HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/app/Config/harvester.yml'));
    }

    protected function countryOn(?\App\Lib\Harvester\Llm\LlmTape $tape): bool
    {
        return $this->countries;
    }

    protected function passTransport(HarvesterConfig $global): RetryingTransport
    {
        return new RetryingTransport($this->transport, static function (float $s): void {}, 0, 0.0, null, null, 0.0);
    }

    protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
    {
        $orchestrator = parent::buildOrchestrator($config, $jobId, $sink, $onEvent);
        ReplayExecutor::onlyOracle($this->llm);
        return $orchestrator;
    }
}

/** A made-up web that keeps every address it was asked. */
final class AskedWeb implements HttpTransport
{
    /** @var list<string> */
    public array $asked = [];

    public function __construct(private readonly HttpTransport $inner) {}

    public function get(string $url, array $headers = []): HttpResponse
    {
        $this->asked[] = $url;
        return $this->inner->get($url, $headers);
    }

    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        $this->asked[] = $url;
        return $this->inner->post($url, $headers, $body);
    }
}
