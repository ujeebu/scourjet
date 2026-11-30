<?php
namespace App\Test\Support;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanStatus, PlanVersion, RunStage, RunStatus, WorkspaceContext};
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Repository\File\{FileCostRepository, FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{FirstLook, RunDispatcher, RunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Service\Pass\PassEventLog;

/**
 * Searches seeded at each state of a first look (Service\FirstLook), for the plan card's tests and screenshots: a request read as
 * a request whose scope is a guess ("tools similar to ScourJet and Exa"), planned (its plan the search's, not yet approved), then
 * begun as planning ends with the first look's switch on, and the look taken from the card ("Look first") where it is. Rows are
 * written by a pass as the engine writes them (PassRowWriter), never read from storage/benchmarks; fakes only (no engine, no AI, no
 * network). Each returns the dataset id.
 *
 *   offered    the card waits for Proceed and offers "Look first"
 *   looking    the look's pass running: 3 rows so far, 3 lines in its log
 *   shown      the look ended with $rows rows (10 by default, 46 page credits): the card waits for Proceed with them
 *   funds      the card offers the look, but 40 credits are left: Look first is refused
 */
final class FirstLookStates
{
    public const REQUEST = 'Find Tablewise provider companies: tools (including open source) and startups that collect data from the web '
        . '(search, crawling, scraping) and return structured, table-like data, similar to ScourJet and Exa.';

    /** The look's rows, as the engine would read them: name, website, what it does, open source. */
    public const ROWS = [
        ['Apify', 'apify.com', 'Web scraping and automation platform with ready-made actors', 'No'],
        ['Zyte', 'zyte.com', 'Web scraping API and managed data extraction', 'No'],
        ['Firecrawl', 'firecrawl.dev', 'Turns websites into LLM-ready markdown and structured data', 'Yes'],
        ['Exa', 'exa.ai', 'AI search API; Websets build lists of companies and people', 'No'],
        ['Parseur', 'parseur.com', 'Extracts data from emails and PDF documents', 'No'],
        ['Browse AI', 'browse.ai', 'No-code robots that scrape sites into spreadsheets', 'No'],
        ['Diffbot', 'diffbot.com', 'Knowledge graph and extraction APIs over the web', 'No'],
        ['Kadoa', 'kadoa.com', 'AI scrapers that turn sites into structured feeds', 'No'],
        ['Crawl4AI', 'github.com/unclecode/crawl4ai', 'Open-source crawler for LLM-ready data', 'Yes'],
        ['ABBYY', 'abbyy.com', 'Document capture and OCR', 'No'],
        ['Octoparse', 'octoparse.com', 'Desktop scraper with templates for popular sites', 'No'],
        ['Bright Data', 'brightdata.com', 'Proxies, scraping browser and datasets', 'No'],
    ];

    /** @param ?WorkspaceContext $in the workspace it is made in (hosted: the signed-in account's); null the default one */
    public static function offered(string $storage, ?WorkspaceContext $in = null): string
    {
        $svc = self::svc($storage, null, false);
        $id = self::planned($svc, $storage, 'medium', $in);
        self::begin($svc, $id, false);
        return $id;
    }

    public static function looking(string $storage): string
    {
        $runs = new \ArrayObject();
        $svc = self::svc($storage, null, new class($runs) implements RunDispatcher {
            public function __construct(private \ArrayObject $runs) {}
            public function dispatch(string $runId): void { $this->runs->append($runId); }
        });
        $id = self::planned($svc, $storage, 'medium');
        self::begin($svc, $id, true);
        // Its pass started: running, 3 rows so far, its first lines.
        $repo = new FileRunRepository($storage . '/runs');
        $run = $repo->find((string) $runs[0]);
        $run = $run->with(['status' => RunStatus::Running, 'summary' => $run->summary + [FirstLook::RUN_KEY => true]]);
        $repo->save($run);
        $log = new PassEventLog($run, $repo, new FileRunEventRepository($storage . '/events'), null, new FileCostRepository($storage . '/cost'));
        foreach (['Searched "tools like Exa websets": 10 results', 'Reading producthunt.com page 1: 2 new', 'Reading apify.com: 1 new'] as $i => $line) {
            $log->record(RunStage::Discover, 'progress', $line, 6.0, ['credits_total' => 6.0 * ($i + 1)]);
        }
        $rows = new FileRowRepository($storage . '/rows');
        foreach (array_slice(self::ROWS, 0, 3) as $r) {
            $rid = RunService::newRowId();
            $rows->save(new DatasetRow($rid, $id, $run->cycle, self::fields($r), ['host' => 'producthunt.com', 'url' => 'https://www.producthunt.com/topics/web-scraping'], [], 80, 'pending', null, $rid,
                notes: [FirstLook::ROW_NOTE => $run->id]));
        }
        return $id;
    }

    /** @param int $rows how many rows the look found (at most count(ROWS)) */
    /**
     * @param bool $selfCheck the pass's self-check answers as a production search's did after its look (five searches
     *        added "for the next run"): it is never asked after a look, so the answer stays unused
     */
    public static function shown(string $storage, int $rows = 10, bool $selfCheck = false): string
    {
        $llm = $selfCheck ? (new \App\Lib\Harvester\Llm\FakeLlm())->pushExtract(['adjustments' => [['kind' => 'add_queries', 'why' => 'Zero rows and every column empty',
            'queries' => ['ScourJet competitors open source search API', 'Parallel Web Systems competitors web search API']]]]) : null;
        $svc = self::svc($storage, self::executor(array_slice(self::ROWS, 0, $rows)), false, $llm);
        $id = self::planned($svc, $storage, 'medium');
        self::begin($svc, $id, true);
        return $id;
    }

    public static function funds(string $storage): string
    {
        (new \App\Lib\Settings\SettingsStore($storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        if (!is_dir($storage . '/cache')) { mkdir($storage . '/cache', 0777, true); }
        file_put_contents($storage . '/cache/credits-default.json', json_encode(['plan' => 'x', 'used' => 960, 'quota' => 1000, 'remaining' => 40]));
        $svc = self::svc($storage, null, false);
        $id = self::planned($svc, $storage, 'low');
        self::begin($svc, $id, false);
        return $id;
    }

    /** The tools that build tables from the web: the second look's rows once the scope is "Only tools that output tables". */
    public const TABLE_ROWS = [
        ['Clay', 'clay.com', 'Builds tables of companies and people from many web sources', 'No'],
        ['Thunderbit', 'thunderbit.com', 'AI web scraper that fills a spreadsheet from any page', 'No'],
        ['Instant Data Scraper', 'webrobots.io', 'Browser extension that turns a page\'s lists into a table', 'No'],
    ];

    /**
     * What test/Support/look-replan-router.php answers once the person changes the look's scope to "Only tools that output
     * tables": the row-kind net, judging the look's rows by it, finds six of them are other kinds of tool (kinds.json), and the
     * look the new plan takes finds three table builders (passes.json, its session's second pass).
     */
    public static function replanScript(string $storage): void
    {
        file_put_contents($storage . '/kinds.json', (string) json_encode(['Apify' => ['web scraping platform', 'no'], 'Zyte' => ['web scraping API', 'no'],
            'Firecrawl' => ['web crawling API', 'no'], 'Parseur' => ['document parser', 'no'], 'Crawl4AI' => ['web crawler library', 'no'],
            'ABBYY' => ['document capture software', 'no']]));
        file_put_contents($storage . '/passes.json', (string) json_encode([1 => self::TABLE_ROWS]));
    }

    /** A RunService over $storage (the router's, test/Support/steer-test-router.php, reads the same files). */
    private static function svc(string $storage, ?RunExecutor $exec, RunDispatcher|false $dispatcher, ?\App\Lib\Harvester\Llm\FakeLlm $llm = null): RunService
    {
        return RunServiceFactory::fileBacked($storage, $llm, $exec ?? new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        }, $dispatcher);
    }

    /**
     * As planning ends for a search the person started, with the first look's switch on (and the kind net off: no AI here); with
     * $look, the person then takes the look the card offers.
     */
    private static function begin(RunService $svc, string $id, bool $look): void
    {
        $on = getenv(Parked::ENV);
        $off = getenv(Parked::OFF_ENV);
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        putenv(Parked::OFF_ENV . '=kind_net');
        try {
            $svc->searchLoop()->begin($id, [], false, true);
            if ($look) { $svc->searchLoop()->lookFirst($id); }
        } finally {
            putenv($on === false ? Parked::ENV : Parked::ENV . '=' . $on);
            putenv($off === false ? Parked::OFF_ENV : Parked::OFF_ENV . '=' . $off);
        }
    }

    /** The search, its reading of $confidence (sure: the person chose its scope), its plan the search's, not yet approved. */
    private static function planned(RunService $svc, string $storage, string $confidence, ?WorkspaceContext $in = null): string
    {
        $ds = $svc->createCustomDataset($in ?? WorkspaceContext::default(), 'Tablewise providers', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'website', 'type' => 'string'],
            ['name' => 'what_it_does', 'type' => 'string'], ['name' => 'open_source', 'type' => 'string']]);
        $scope = ['id' => 'counts-1', 'about' => 'counts', 'label' => 'Scope', 'question' => 'Which tools count?',
            'alternatives' => ['Only AI search APIs like Exa', 'Only tools that output tables']];
        $scope = $confidence === 'high'
            ? ['chose' => 'Tools that build tables from the web, like ScourJet and Exa Websets', 'by' => 'person', 'impact' => 'high'] + $scope
            : ['chose' => 'All web data collection tools', 'impact' => 'low'] + $scope;
        $svc->patchDataset($ds->id, static fn(Dataset $d): array => ['objective' => self::REQUEST, 'request' => self::REQUEST,
            'budget' => array_replace($d->budget, ['max_rows' => 150]),
            'sources' => $d->sources + ['understanding' => ['kind' => 'web data collection tool', 'kind_plural' => 'web data collection tools',
                'criteria' => 'collects data from the web and returns it as structured rows', 'relation' => 'similar to', 'subject' => 'ScourJet and Exa',
                'confidence' => $confidence, 'reason' => 'The request names examples but not how far "similar" goes', 'assumptions' => [$scope]]]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, [
            'queries' => ['web data extraction API structured output', 'tools like Exa websets', 'open source web scraping to table', 'site:producthunt.com web scraping API'],
            'entity_type' => 'web data collection tool',
        ], PlanStatus::Draft, [], ['verdict' => 'pass', 'supplyRange' => ['min' => 40, 'max' => 150]], ['perCycle' => 900, 'perRow' => 8.0], null, null);
        (new FilePlanVersionRepository($storage . '/plans'))->save($pv);
        $svc->approvePlan($pv->id, false);
        return $ds->id;
    }

    /** @param list<array{0: string, 1: string, 2: string, 3: string}> $rows @return array<string, string> */
    private static function fields(array $r): array
    {
        return ['name' => $r[0], 'website' => $r[1], 'what_it_does' => $r[2], 'open_source' => $r[3]];
    }

    /** A pass that reads 4 pages (46 page credits in all) and writes $rows, as the engine hands rows over. */
    private static function executor(array $rows): RunExecutor
    {
        return new class($rows) implements RunExecutor {
            public function __construct(private array $rows) {}
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                foreach ([['Searched "tools like Exa websets": 10 results', 10.0], ['Reading producthunt.com page 1: 4 new', 12.0],
                    ['Reading g2.com web scraping category: 4 new', 12.0], ['Reading github.com topics: 2 new', 12.0]] as [$line, $credits]) {
                    $onEvent(RunStage::Discover, 'progress', $line, $credits, []);
                }
                foreach ($this->rows as $i => $r) {
                    $onRow(['name' => $r[0], 'website' => $r[1], 'what_it_does' => $r[2], 'open_source' => $r[3]], ['url' => 'https://' . $r[1] . '/', 'host' => $r[1]]);
                }
                return ['credits' => 46.0, 'stopReason' => 'target_reached'];
            }
        };
    }
}
