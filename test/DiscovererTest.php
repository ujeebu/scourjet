<?php
namespace App\Test;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\ScrapeProvider;
use App\Lib\Harvester\Provider\SerpProvider;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\SingleRecordExtractor;
use App\Lib\Harvester\CampaignOrchestrator;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\RowEnricher;
use App\Lib\Harvester\RowNormalizer;
use App\Lib\Harvester\Service\Engine\CallbackRowSink;
use App\Lib\Harvester\Store\ArrayRunRecorder;
use App\Lib\Harvester\Store\InMemoryRowSink;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * Pages are read through the PageReader seam (recipe, else markdown + LLM, else structured
 * data); these tests script it with FakePageReader. Credits of page reads are the reader's
 * business, so the meters here only see the SERP calls.
 */
class DiscovererTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private function ujeebuSerp(ArrayHttpTransport $http, ?CostMeter $meter = null): UjeebuProvider
    {
        return new UjeebuProvider($http, $meter ?? new CostMeter(), 'ujeebu-qa', 'http://gw.test', 'ApiKey', 'KEY', 0.0);
    }

    private function serpOf(string $link): ArrayHttpTransport
    {
        $serp = json_encode(['organic_results' => [['title' => 'Directory', 'link' => $link, 'position' => 1]]]);
        return (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, $serp, ['Ujb-credits' => '25']));
    }

    private function noNext(): Paginator
    {
        return new class implements Paginator {
            public function next(string $currentUrl, int $currentPage, ?string $currentHtml = null): ?string { return null; }
        };
    }

    private function scraper(string $html): ScrapeProvider
    {
        return new class($html) implements ScrapeProvider {
            public function __construct(private string $html) {}
            public function fetch(string $url, array $opts = []): string { return $this->html; }
        };
    }

    /** Activity says what the pass is doing now (StepStarted): a web search says it started, then each page's read. */
    public function test_a_web_search_and_each_page_read_say_they_started(): void
    {
        $said = [];
        $before = \App\Lib\Harvester\Campaign\StepStarted::use(static function (string $w) use (&$said): void { $said[] = $w; });
        try {
            $reader = new FakePageReader([[['name' => 'Austin Dental', 'contact' => '100 Main St, Austin', 'url' => 'https://dir.test/a']]]);
            (new Discoverer($this->ujeebuSerp($this->serpOf('https://www.dir.test/dentists')), $reader, $this->noNext()))->discover(['dentist directory Austin'], [], 3);
        } finally {
            \App\Lib\Harvester\Campaign\StepStarted::use($before);
        }
        $this->assertSame(['Searching for "dentist directory Austin"', 'Reading page 1 of dir.test'], $said);
    }

    public function test_search_then_extract_yields_candidate_rows(): void
    {
        $meter = new CostMeter();
        $reader = new FakePageReader([[
            ['name' => 'Austin Dental', 'contact' => '100 Main St, Austin', 'category' => 'Dentist', 'url' => 'https://dir.test/a'],
            ['name' => 'Smile Dental', 'contact' => '200 Oak Ave, Austin', 'category' => 'Dentist', 'url' => 'https://dir.test/b'],
        ]]);

        $rows = (new Discoverer($this->ujeebuSerp($this->serpOf('https://dir.test/dentists'), $meter), $reader, $this->noNext()))
            ->discover(['dentist directory Austin'], [], 3);

        $this->assertCount(2, $rows);
        $this->assertSame('Austin Dental', $rows[0]['data']['name']);
        $this->assertSame('100 Main St, Austin', $rows[0]['data']['address']); // contact -> address alias
        $this->assertSame('https://dir.test/dentists', $rows[0]['provenance']['url']);
        $this->assertSame('recipe', $rows[0]['provenance']['via']);
        $this->assertSame('listing', $reader->calls[0]['mode']);
        $this->assertSame(25, $meter->total(), 'serp billed here; page credits are the reader\'s');
    }

    public function test_a_result_off_the_subject_is_not_read_unless_its_host_gave_rows_before(): void
    {
        $rowsOf = function (bool $trusted): array {
            $reader = new FakePageReader([[['name' => 'Austin Dental', 'contact' => '100 Main St, Austin', 'url' => 'https://dir.test/a']]]);
            $d = new Discoverer($this->ujeebuSerp((new ArrayHttpTransport())->on('/serp', new HttpResponse(200, json_encode(['organic_results' => [['title' => 'Weather forecast for the region',
                'description' => 'Rain expected tomorrow across the north coast', 'link' => 'https://dir.test/dentists', 'position' => 1]]]), ['Ujb-credits' => '25']))), $reader, $this->noNext());
            $d->screenResultsBy('Find dentists in Austin with their phone number');
            if ($trusted) { $d->trustHosts(['www.dir.test']); }
            return $d->discover(['dentists Austin'], [], 3);
        };
        $this->assertCount(0, $rowsOf(false), 'its title and snippet name nothing of the request: not read');
        $this->assertCount(1, $rowsOf(true), 'a host that gave this dataset rows before is read whatever its title says');
    }

    public function test_the_run_stop_check_reaches_the_page_reader(): void
    {
        $reader = new FakePageReader([[['name' => 'Austin Dental', 'url' => 'https://dir.test/a']]]);
        $d = new Discoverer($this->ujeebuSerp($this->serpOf('https://dir.test/dentists')), $reader, $this->noNext());
        $stop = false;
        $d->stopWhen(function () use (&$stop): bool { return $stop; });
        $d->discover(['dentist directory Austin'], [], 3);

        $check = $reader->calls[0]['hints']['stop'] ?? null;
        $this->assertIsCallable($check);
        $this->assertFalse($check());
        $stop = true;
        $this->assertTrue($check(), 'the reader sees the run deadline or credit cap');
    }

    public function test_skips_extraction_of_exhausted_hosts_from_serp(): void
    {
        $reader = new FakePageReader();   // nothing queued — a read would throw and be recorded
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://drained.test/list')), $reader);
        $disc->skipHosts(['drained.test']);
        $rows = $disc->discover(['q']);

        $this->assertSame([], $rows, 'exhausted host is not read');
        $this->assertSame([], $disc->errors);
        $this->assertSame([], $reader->calls, 'no read attempted');
    }

    public function test_blocklist_skips_social_aggregator_hosts(): void
    {
        $reader = new FakePageReader();
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://www.instagram.com/somedentist')), $reader);
        $rows = $disc->discover(['dentist Austin']);

        $this->assertSame([], $rows, 'social host not read');
        $this->assertSame([], $disc->errors);
        $this->assertSame([], $reader->calls);
    }

    public function test_single_record_uses_injected_extractor_for_a_homepage(): void
    {
        $reader = new FakePageReader([FakePageReader::page([], 'markdown-llm', null, 'Practice')]);
        $sre = new SingleRecordExtractor($this->scraper('<meta property="og:site_name" content="Dr Smith Dental"><a href="tel:+15125550142">x</a>'));
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://practice.test/')), $reader);
        $disc->captureSinglePages(true);
        $disc->useSingleRecordExtractor($sre);
        $rows = $disc->discover(['dentist Downtown Austin']);

        $this->assertCount(1, $rows);
        $this->assertSame('Dr Smith Dental', $rows[0]['data']['name']);
        $this->assertStringStartsWith('+1', $rows[0]['data']['phone']);
        $this->assertSame('single-page', $rows[0]['provenance']['source']);
    }

    public function test_skips_seed_url_on_exhausted_host(): void
    {
        $meter = new CostMeter();
        $reader = new FakePageReader();
        $disc = new Discoverer($this->ujeebuSerp(new ArrayHttpTransport(), $meter), $reader);
        $disc->skipHosts(['www.bizdirectory.example']);

        $rows = $disc->discover(['https://www.bizdirectory.example/us/dentist/austin']);

        $this->assertSame([], $rows);
        $this->assertSame(0, $meter->total(), 'no calls at all for a drained seed URL');
        $this->assertSame([], $reader->calls);
    }

    public function test_single_record_page_becomes_one_lead_when_enabled(): void
    {
        // The read finds no entries but the page has a title: with capture on, it becomes ONE lead.
        $reader = new FakePageReader([FakePageReader::page([], 'markdown-llm', null, 'Dr Smith - Dental Office Austin')]);
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://drsmith.test/')), $reader);
        $disc->captureSinglePages(true);
        $rows = $disc->discover(['dentist Austin']);

        $this->assertCount(1, $rows, 'homepage becomes a single lead');
        $this->assertSame('Dr Smith', $rows[0]['data']['name'], 'name = title before the " - " separator');
        $this->assertSame('https://drsmith.test/', $rows[0]['data']['url']);
        $this->assertSame('single-page', $rows[0]['provenance']['source']);
    }

    public function test_single_record_disabled_by_default_and_skips_generic_titles(): void
    {
        $page = FakePageReader::page([], 'markdown-llm', null, 'Accueil');

        // disabled (default) -> no lead even though a title exists
        $this->assertSame([], (new Discoverer($this->ujeebuSerp($this->serpOf('https://x.test/')), new FakePageReader([$page])))->discover(['q']));

        // enabled but the title is generic ("Accueil") -> still no lead
        $d = new Discoverer($this->ujeebuSerp($this->serpOf('https://x.test/')), new FakePageReader([$page]));
        $d->captureSinglePages(true);
        $this->assertSame([], $d->discover(['q']), 'generic title rejected');
    }

    public function test_paginates_until_a_page_adds_nothing_new(): void
    {
        $mk = fn(array $names) => array_map(fn($n) => ['name' => $n, 'contact' => 'Austin'], $names);
        $reader = new FakePageReader([$mk(['A', 'B']), $mk(['C', 'D']), $mk(['B', 'C'])]);   // page 3: nothing new

        $rows = (new Discoverer($this->ujeebuSerp($this->serpOf('https://dir.test/list?page=1')), $reader))->discover(['q'], [], 1, 5);

        $names = array_map(fn($r) => $r['data']['name'], $rows);
        $this->assertSame(['A', 'B', 'C', 'D'], $names, '4 unique across 2 pages; page 3 dups dropped');
        $this->assertStringContainsString('page=2', $reader->calls[1]['url'], 'page param incremented');
        $this->assertCount(3, $reader->calls, 'stops after the page that added nothing');
    }

    public function test_default_depth_drains_a_directory_past_the_old_ten_page_cap(): void
    {
        $answers = [];
        for ($p = 1; $p <= 15; $p++) {
            $answers[] = [['name' => 'Dentist ' . $p, 'contact' => 'Austin']];
        }
        $answers[] = [];   // empty page -> stop
        $rows = (new Discoverer($this->ujeebuSerp($this->serpOf('https://dir.test/list?page=1')), new FakePageReader($answers)))->discover(['dentist Austin']);

        $this->assertCount(15, $rows, 'walks all 15 pages, not just the first 10');
        $this->assertSame('Dentist 15', $rows[14]['data']['name']);
    }

    public function test_url_seed_is_extracted_directly_without_calling_serp(): void
    {
        // No /serp response queued: a SERP attempt would throw and be recorded.
        $meter = new CostMeter();
        $reader = new FakePageReader([[['name' => 'Dr A', 'contact' => 'Austin'], ['name' => 'Dr B', 'contact' => 'Austin']], []]);
        $discoverer = new Discoverer($this->ujeebuSerp(new ArrayHttpTransport(), $meter), $reader);
        $rows = $discoverer->discover(['https://dir.test/us/dentist/austin']);

        $this->assertCount(2, $rows, 'directory entries read directly from the seed URL');
        $this->assertSame('Dr A', $rows[0]['data']['name']);
        $this->assertSame([], $discoverer->errors, 'no SERP attempted for a URL seed');
        $this->assertSame(0, $meter->total(), 'no 25cr serp');
        $this->assertSame('https://dir.test/us/dentist/austin', $reader->calls[0]['url']);
    }

    public function test_skips_failed_extract_and_records_error_without_aborting(): void
    {
        $discoverer = new Discoverer($this->ujeebuSerp($this->serpOf('https://dir.test/x')), new FakePageReader([new \RuntimeException('HTTP 500')]));
        $rows = $discoverer->discover(['q'], [], 3);

        $this->assertSame([], $rows, 'failed read yields no rows but does not throw');
        $this->assertNotEmpty($discoverer->errors);
        $this->assertSame('extract', $discoverer->errors[0]['stage']);
    }

    /** When every read path fails, single-record capture still runs on page 1. */
    public function test_single_record_capture_survives_extractor_failure(): void
    {
        $sre = new SingleRecordExtractor($this->scraper('<meta property="og:site_name" content="Coworking Lisbon Hub"><a href="tel:+351210000001">x</a>'));
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://coworking.test/')), new FakePageReader([new \RuntimeException('markdown failed')]));
        $disc->captureSinglePages(true);
        $disc->useSingleRecordExtractor($sre);
        $rows = $disc->discover(['coworking lisbon']);

        $this->assertCount(1, $rows, 'single-record capture must run even when the read throws');
        $this->assertSame('Coworking Lisbon Hub', $rows[0]['data']['name']);
        $this->assertStringStartsWith('+351', $rows[0]['data']['phone']);
        $this->assertSame('single-page', $rows[0]['provenance']['source']);
        $this->assertSame('extract', $disc->errors[0]['stage'], 'the read failure is still recorded');
    }

    public function test_extractor_failure_with_capture_disabled_yields_zero_rows(): void
    {
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://somesite.test/')), new FakePageReader([new \RuntimeException('down')]));
        $this->assertSame([], $disc->discover(['some query']), 'with capture disabled, a failed read yields no rows');
    }

    /** A markdown + LLM read of page 1 with a single entry is a single page, not a directory. */
    public function test_llm_single_entry_on_page_one_defers_to_single_record(): void
    {
        $reader = new FakePageReader([FakePageReader::page([['name' => 'Should Not Win', 'address' => 'Casablanca']], 'markdown-llm', null)]);
        $sre = new SingleRecordExtractor($this->scraper('<meta property="og:site_name" content="Dr Single Practice"><a href="tel:+212600000001">x</a>'));
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://single.test/')), $reader);
        $disc->captureSinglePages(true);
        $disc->useSingleRecordExtractor($sre);
        $rows = $disc->discover(['single practice'], [], 1, 1);

        $this->assertCount(1, $rows);
        $this->assertSame('Dr Single Practice', $rows[0]['data']['name'], 'the single-record path wins');
        $this->assertSame('single-page', $rows[0]['provenance']['source']);
    }

    /** A recipe is a validated listing reader: even one entry is a listing row. */
    public function test_recipe_single_entry_is_kept_as_a_listing_row(): void
    {
        $reader = new FakePageReader([FakePageReader::page([['name' => 'Only Job']], 'recipe', 'listing')]);
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://board.test/acme')), $reader, $this->noNext());
        $disc->captureSinglePages(true);
        $rows = $disc->discover(['jobs'], [], 1, 1);

        $this->assertCount(1, $rows);
        $this->assertSame('Only Job', $rows[0]['data']['name']);
        $this->assertSame('extract', $rows[0]['provenance']['source']);
    }

    /**
     * A page a one-record recipe read (a repository's, a profile's) has no later page: battery run 1 paid "?page=2" of 12
     * GitHub repository pages (pdf-table-libraries), each served the same record again.
     */
    public function test_a_page_a_one_record_recipe_read_is_not_paginated(): void
    {
        $record = [['name' => 'jsvine/pdfplumber', 'city' => 'Python']];
        foreach (['page', 'detail'] as $type) {
            $reader = new FakePageReader([FakePageReader::page($record, 'recipe', $type), FakePageReader::page($record, 'recipe', $type)]);
            $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://github.com/jsvine/pdfplumber')), $reader);
            $disc->useSchema([new Field('name'), new Field('city')]);
            $rows = $disc->discover(['q'], [], 1, 10);
            $this->assertCount(1, $rows, $type);
            $this->assertCount(1, $reader->calls, "$type: page 1 only");
        }
        // A listing recipe's page goes on to its next one.
        $reader = new FakePageReader([FakePageReader::page([['name' => 'A', 'city' => 'x'], ['name' => 'B', 'city' => 'y']], 'recipe', 'listing'),
            FakePageReader::page([['name' => 'C', 'city' => 'z'], ['name' => 'D', 'city' => 'w']], 'recipe', 'listing')]);
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://board.test/acme')), $reader);
        $disc->useSchema([new Field('name'), new Field('city')]);
        $disc->discover(['q'], [], 1, 2);
        $this->assertCount(2, $reader->calls);
    }

    /** A path that failed before another one answered (e.g. the recipe) is still surfaced. */
    public function test_failed_read_path_is_recorded_even_when_another_answered(): void
    {
        $page = FakePageReader::page([['name' => 'A'], ['name' => 'B']], 'markdown-llm');
        $page['errors'] = [['stage' => 'recipe', 'error' => 'board/listing: HTTP 404']];
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://board.test/acme')), new FakePageReader([$page]), $this->noNext());
        $rows = $disc->discover(['jobs'], [], 1, 1);

        $this->assertCount(2, $rows);
        $this->assertSame('recipe', $disc->errors[0]['stage']);
        $this->assertSame('https://board.test/acme', $disc->errors[0]['url']);
    }

    public function test_repeated_page_stops_walk(): void
    {
        // Page 2 serves page 1 again (the site ignores the page param): stop, don't pay for page 3.
        $same = [['name' => 'Dr A', 'city' => 'Austin'], ['name' => 'Dr B', 'city' => 'Austin']];
        $reader = new FakePageReader([$same, $same, [['name' => 'never read']]]);
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://dir.test/list?page=1')), $reader);
        $disc->useSchema([new Field('name'), new Field('city')]);
        $notices = [];
        $disc->onNotice(function (array $n) use (&$notices): void { $notices[] = $n['message']; });

        $rows = $disc->discover(['q'], [], 1, 10);

        $this->assertCount(2, $rows, 'page 1 only');
        $this->assertCount(2, $reader->calls, 'stopped at the repeated page');
        $this->assertSame(['page repeated on dir.test, stopped'], $notices);
        $this->assertSame([], $disc->errors, 'a repeated page is not an error');
    }

    public function test_a_page_read_again_in_other_words_is_a_repeated_page(): void
    {
        // An article that ignores ?page=2 is read again: a name fewer, every value in other
        // words. None of its entries is handed over (they would be new rows of the same entities).
        $p1 = [['name' => 'Quillpad', 'city' => 'Best hosted API'], ['name' => 'AutoScrape', 'city' => 'Open source'], ['name' => 'Brightplume', 'city' => 'Proxies']];
        $p2 = [['name' => 'quillpad', 'city' => 'Hosted API, free tier'], ['name' => 'AutoScrape', 'city' => 'Open-source library']];
        $reader = new FakePageReader([$p1, $p2, [['name' => 'never read']]]);
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://reviews.test/best-tools')), $reader);
        $disc->useSchema([new Field('name'), new Field('city')]);
        $notices = [];
        $disc->onNotice(function (array $n) use (&$notices): void { $notices[] = $n['message']; });

        $rows = $disc->discover(['q'], [], 1, 10);

        $this->assertSame(['Quillpad', 'AutoScrape', 'Brightplume'], array_map(fn($r) => $r['data']['name'], $rows), 'page 1 only');
        $this->assertCount(2, $reader->calls, 'stopped at the repeated page');
        $this->assertSame(['page repeated on reviews.test, stopped'], $notices);
    }

    public function test_a_page_with_one_new_name_among_repeats_is_read(): void
    {
        // A directory's page 2 shows its featured entry again, and new ones: a real next page.
        $p1 = [['name' => 'Featured Co', 'city' => 'Austin'], ['name' => 'Dr A', 'city' => 'Austin']];
        $p2 = [['name' => 'Featured Co', 'city' => 'Austin'], ['name' => 'Dr C', 'city' => 'Austin']];
        $reader = new FakePageReader([$p1, $p2, []]);
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://dir.test/list?page=1')), $reader);
        $disc->useSchema([new Field('name'), new Field('city')]);

        $rows = $disc->discover(['q'], [], 1, 10);

        $this->assertSame(['Featured Co', 'Dr A', 'Dr C'], array_map(fn($r) => $r['data']['name'], $rows));
        $this->assertSame([], $disc->notices);
    }

    public function test_repeated_page_uses_the_schema_identity_field(): void
    {
        // Same company names, different titles: the identity field (title) differs, so it is a new page.
        $schema = [new Field('title', 'string', false, 'med', null, [], 'identity'), new Field('company')];
        $p1 = [['title' => 'Engineer', 'company' => 'Acme'], ['title' => 'Designer', 'company' => 'Beta']];
        $p2 = [['title' => 'Manager', 'company' => 'Acme'], ['title' => 'Analyst', 'company' => 'Beta']];
        $reader = new FakePageReader([$p1, $p2, []]);
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://board.test/jobs?page=1')), $reader);
        $disc->useSchema($schema);

        $rows = $disc->discover(['q'], [], 1, 10);

        $this->assertSame(['Engineer', 'Designer', 'Manager', 'Analyst'], array_map(fn($r) => $r['data']['title'], $rows),
            'a schema field named "title" keeps its name');
        $this->assertSame([], $disc->notices);
    }

    public function test_recipe_next_url_is_followed_before_the_paginator(): void
    {
        $reader = new FakePageReader([
            FakePageReader::page([['name' => 'A']], 'recipe', 'listing', null, 'https://board.test/acme?cursor=xyz'),
            FakePageReader::page([['name' => 'B']], 'recipe', 'listing'),
        ]);
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://board.test/acme')), $reader, $this->noNext());
        $rows = $disc->discover(['q'], [], 1, 5);

        $this->assertSame(['A', 'B'], array_map(fn($r) => $r['data']['name'], $rows));
        $this->assertSame('https://board.test/acme?cursor=xyz', $reader->calls[1]['url']);
    }

    public function test_a_page_with_entries_and_entries_of_another_kind_keeps_its_rows(): void
    {
        // The entries of another kind are handed on to be followed (frontier passes); the page's own entries stay rows.
        $reader = new FakePageReader([FakePageReader::page([['name' => 'A']]) + ['follow' => ['https://other.test/item/1']]]);
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://board.test/acme')), $reader, $this->noNext());
        $rows = $disc->discover(['q'], [], 1, 5);

        $this->assertSame(['A'], array_map(fn($r) => $r['data']['name'], $rows));
    }

    /**
     * Maps records returned by UjeebuProvider (search_type=maps) must be emitted as
     * direct rows — NOT walked. The reader must never be called for them.
     */
    public function test_maps_records_are_emitted_directly_without_walking(): void
    {
        $fakeMapsSerp = new class implements SerpProvider {
            public function search(string $query, array $opts = []): array {
                return [
                    ['title' => 'Cabinet Dr Alami', 'address' => '5 Rue Hassan II, Casablanca', 'category' => 'Dentist', 'cid' => 'ABC', 'maps' => true],
                    ['title' => 'Dr Benali Clinic',  'address' => '12 Av Mohammed V, Rabat',   'category' => 'Dentist', 'cid' => 'DEF', 'maps' => true],
                ];
            }
        };
        $reader = new FakePageReader();

        $disc = new Discoverer($fakeMapsSerp, $reader);
        $rows = $disc->discover(['dentiste casablanca'], ['search_type' => 'maps']);

        $this->assertCount(2, $rows, '2 maps records emitted as rows');
        $this->assertSame('Cabinet Dr Alami', $rows[0]['data']['name'], 'title must be aliased to name');
        $this->assertSame('5 Rue Hassan II, Casablanca', $rows[0]['data']['address']);
        $this->assertSame('Dr Benali Clinic', $rows[1]['data']['name']);
        $this->assertSame('12 Av Mohammed V, Rabat', $rows[1]['data']['address']);
        $this->assertSame('maps', $rows[0]['provenance']['source']);
        $this->assertSame('maps', $rows[1]['provenance']['source']);
        $this->assertSame('dentiste casablanca', $rows[0]['provenance']['query']);
        $this->assertSame([], $reader->calls, 'reader must NOT be called for maps records');
        $this->assertSame([], $disc->errors, 'no errors expected');
    }

    /** A normal organic-link result routes to walkListing. */
    public function test_organic_link_still_routes_to_walkListing_after_maps_change(): void
    {
        $fakeOrganicSerp = new class implements SerpProvider {
            public function search(string $query, array $opts = []): array {
                return [['title' => 'Directory', 'link' => 'https://dir.test/dentists', 'position' => 1]];
            }
        };
        $reader = new FakePageReader([[['name' => 'Dental One', 'address' => 'Austin, TX']]]);

        $disc = new Discoverer($fakeOrganicSerp, $reader, $this->noNext());
        $rows = $disc->discover(['dentist austin']);

        $this->assertCount(1, $rows, 'organic link produces 1 row via walkListing');
        $this->assertSame('Dental One', $rows[0]['data']['name']);
        $this->assertSame('extract', $rows[0]['provenance']['source']);
        $this->assertSame('https://dir.test/dentists', $reader->calls[0]['url'], 'reader was called with the organic link URL');
    }

    /** Per-page progress hook fires once per walked page, with increasing candidate counts. */
    public function test_onProgress_fires_per_page_during_a_listing_walk(): void
    {
        $answers = fn() => new FakePageReader(function (string $url, int $call): array {
            return match ($call) {
                1 => [['name' => 'Dr Alpha', 'address' => 'Casablanca'], ['name' => 'Dr Beta', 'address' => 'Casablanca']],
                2 => [['name' => 'Dr Gamma', 'address' => 'Casablanca'], ['name' => 'Dr Delta', 'address' => 'Casablanca']],
                default => [],
            };
        });
        $fakePaginator = new class implements Paginator {
            public function next(string $currentUrl, int $currentPage, ?string $currentHtml = null): ?string {
                return $currentPage >= 2 ? null : 'https://dir.test/list?page=' . ($currentPage + 1);
            }
        };
        $uj = $this->ujeebuSerp(new ArrayHttpTransport());

        $disc = new Discoverer($uj, $answers(), $fakePaginator);
        $events = [];
        $disc->onProgress(function (array $p) use (&$events): void { $events[] = $p; });
        $rows = $disc->discover(['https://dir.test/list?page=1']);

        $this->assertCount(2, $events, 'hook fires once per walked page');
        $this->assertSame(1, $events[0]['page']);
        $this->assertSame(2, $events[0]['candidates']);
        $this->assertSame(2, $events[1]['page']);
        $this->assertSame(4, $events[1]['candidates']);
        $this->assertCount(4, $rows);

        $disc2 = new Discoverer($uj, $answers(), $fakePaginator);
        $disc2->discover(['https://dir.test/list?page=1']);
        $this->assertTrue(true, 'no-hook path does not throw');
    }

    public function test_single_record_skips_the_recipe_the_listing_read_already_used(): void
    {
        // The page's recipe answered nothing for the listing read: single-record capture must not ask it again.
        $reader = new FakePageReader([FakePageReader::page([], 'recipe', 'detail')]);
        $sre = new SingleRecordExtractor($this->scraper('<meta property="og:site_name" content="Dr Smith Dental"><a href="tel:+15125550142">x</a>'));
        $sre->useReader($reader);
        $disc = new Discoverer($this->ujeebuSerp($this->serpOf('https://practice.test/')), $reader);
        $disc->captureSinglePages(true);
        $disc->useSingleRecordExtractor($sre);

        $rows = $disc->discover(['q']);

        $this->assertCount(1, $rows);
        $this->assertCount(1, $reader->calls, 'one recipe call for the page, not two');
    }

    /** A non-directory page read as markdown is captured as one record from the same markdown: one Ujeebu fetch, not two. */
    public function test_single_page_capture_reuses_the_markdown_of_the_listing_read(): void
    {
        $http = (new ArrayHttpTransport())
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => "# Dr Smith Dental\nCall +1 512 555 0142"]), ['Ujb-credits' => '2']));
        $uj = new UjeebuProvider($http, new CostMeter(), 'ujeebu-prod', 'http://gw.test', 'ApiKey', 'KEY', 0.0);
        $readLlm = (new FakeLlm())->pushExtract(['rows' => [['name' => 'Dr Smith Dental']]]);
        $reader = new \App\Lib\Harvester\Read\UjeebuPageReader($uj, null, new \App\Lib\Harvester\Extract\LlmExtractor($readLlm, 'm'), new \App\Lib\Harvester\Read\RecipeFieldMapper(null, 'm', null));
        $schema = [new Field('name', 'string', true, 'high', null, [], 'identity'), new Field('phone', 'phone', false, 'high', null, [], 'contact')];
        $recordLlm = (new FakeLlm())->pushExtract(['name' => 'Dr Smith Dental', 'phone' => '+1 512 555 0142']);
        $sre = new SingleRecordExtractor($uj, $recordLlm, 'm', $schema);
        $sre->useReader($reader);
        $disc = new Discoverer($this->typedSerp([]), $reader, $this->noNext());
        $disc->useSchema($schema);
        $disc->captureSinglePages(true);
        $disc->useSingleRecordExtractor($sre);

        $rows = $disc->discover(['https://practice.example/']);

        $this->assertCount(1, $http->requested, 'exactly one Ujeebu fetch for the page');
        $this->assertStringContainsString('/markdown', $http->requested[0]);
        $this->assertCount(1, $rows);
        $this->assertSame('Dr Smith Dental', $rows[0]['data']['name']);
        $this->assertSame('+15125550142', $rows[0]['data']['phone']);
        $this->assertStringContainsString('Dr Smith Dental', $recordLlm->lastUserMessage(), 'the record is read from the same markdown');
    }

    /** Once the LLM budget is spent, pages that need the reading LLM end the walk with one visible notice, and no single-page capture. */
    public function test_llm_budget_stop_ends_reading_gracefully(): void
    {
        $stopped = ['entries' => [], 'via' => 'none', 'stopped' => 'llm_budget'];
        $reader = new FakePageReader([$stopped, $stopped]);
        $fetched = 0;
        $scraper = new class($fetched) implements ScrapeProvider {
            public function __construct(private int &$n) {}
            public function fetch(string $url, array $opts = []): string { $this->n++; return '<title>X</title>'; }
        };
        $disc = new Discoverer($this->typedSerp([]), $reader, $this->noNext());
        $disc->captureSinglePages(true);
        $disc->useSingleRecordExtractor(new SingleRecordExtractor($scraper));
        $seen = [];
        $disc->onNotice(function (array $n) use (&$seen): void { $seen[] = $n['message']; });

        $rows = $disc->discover(['https://a.example/list', 'https://a.example/other']);

        $this->assertSame([], $rows);
        $this->assertSame(0, $fetched, 'no single-page fetch either');
        $this->assertCount(1, $seen, 'one notice per run');
        $this->assertStringContainsString('LLM budget', $seen[0]);
        $this->assertCount(2, $reader->calls, 'the host is not marked dead: recipe pages there may still be read');
    }

    /** Without a markdown source the reader fetches the page HTML: single-page capture reads the record from it, no second fetch. */
    public function test_single_page_capture_reuses_the_html_of_the_scrape_fallback(): void
    {
        $fetched = [];
        $scraper = new class($fetched) implements ScrapeProvider {
            public function __construct(private array &$log) {}
            public function fetch(string $url, array $opts = []): string { $this->log[] = $url; return '<title>Dr Smith Dental</title><a href="tel:+15125550142">call</a>'; }
        };
        $readLlm = (new FakeLlm())->pushExtract(['rows' => [['name' => 'Dr Smith Dental']]]);
        $reader = new \App\Lib\Harvester\Read\UjeebuPageReader(null, null, new \App\Lib\Harvester\Extract\LlmExtractor($readLlm, 'm'), new \App\Lib\Harvester\Read\RecipeFieldMapper(null, 'm', null), $scraper);
        $schema = [new Field('name', 'string', true, 'high', null, [], 'identity'), new Field('phone', 'phone', false, 'high', null, [], 'contact')];
        $sre = new SingleRecordExtractor($scraper, null, 'm', $schema);
        $sre->useReader($reader);
        $disc = new Discoverer($this->typedSerp([]), $reader, $this->noNext());
        $disc->useSchema($schema);
        $disc->captureSinglePages(true);
        $disc->useSingleRecordExtractor($sre);

        $rows = $disc->discover(['https://practice.example/']);

        $this->assertCount(1, $fetched, 'the page is fetched once');
        $this->assertSame('Dr Smith Dental', $rows[0]['data']['name'] ?? null);
    }

    private function readKnowledge(): UjeebuKnowledge
    {
        return UjeebuKnowledge::fromDir(__DIR__ . '/fixtures/knowledge/read');
    }

    /** SERP fake that records each call's opts and answers by search_type. */
    private function typedSerp(array $byType): SerpProvider
    {
        return new class($byType) implements SerpProvider {
            /** @var list<array{query:string,opts:array}> */
            public array $calls = [];
            public function __construct(private array $byType) {}
            public function search(string $query, array $opts = []): array
            {
                $this->calls[] = ['query' => $query, 'opts' => $opts];
                // Its results are all on its first page: a later page (a row search read onward: search_result_rows) has none.
                return (int) ($opts['page'] ?? 1) > 1 ? [] : ($this->byType[$opts['search_type'] ?? 'search'] ?? []);
            }
            /** The searches of a first page: a row search's later pages (search_result_rows, SearchResultRowsTest) left out. @return list<array{query:string,opts:array}> */
            public function firstPages(): array
            {
                return array_values(array_filter($this->calls, static fn(array $c): bool => !isset($c['opts']['page'])));
            }
        };
    }

    private function orchestrate(Discoverer $disc, array $seeds, array $schema, ?callable $onRow = null, array $sources = [], ?callable $onActivity = null, array $evaluations = [['diminishing_returns' => true, 'next_queries' => []]], ?RowEnricher $enricher = null): \App\Lib\Harvester\RunSummary
    {
        $config = JobConfig::fromArray([
            'objective' => 'Find things',
            'schema' => $schema,
            'sources' => $sources,
            'dedup_key' => [$schema[0]['name']],
            'budget' => ['max_credits' => 100000, 'max_iterations' => 10, 'target_rows' => 0, 'plateau_tolerance_pct' => 100],
        ]);
        $sink = $onRow !== null ? new CallbackRowSink(new InMemoryRowSink(), $onRow) : new InMemoryRowSink();
        $evalLlm = new FakeLlm();
        foreach ($evaluations as $e) { $evalLlm->pushExtract($e); }
        $orch = new CampaignOrchestrator(
            $disc,
            new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'm'),
            $enricher ?? new RowEnricher($this->scraper(''), 'off'),
            new CampaignEvaluator($evalLlm, 'm'),
            $sink,
            new ArrayRunRecorder(),
            new CostMeter(),
            $config,
        );
        if ($onActivity !== null) { $orch->onActivity($onActivity); }
        return $orch->run(Plan::fromArray(['seed_queries' => $seeds]), 'job');
    }

    public function test_blocked_host_is_skipped_visibly(): void
    {
        $reader = new FakePageReader();   // any read would throw and be recorded as an error
        $serp = $this->typedSerp(['search' => [['link' => 'https://www.wall.test/feed', 'title' => 'Wall']]]);
        $disc = new Discoverer($serp, $reader, $this->noNext());
        $disc->useKnowledge($this->readKnowledge());
        $events = [];

        $summary = $this->orchestrate($disc, ['https://wall.test/people', 'people search'], [['name' => 'name', 'type' => 'string']],
            null, [], function (array $a) use (&$events): void { $events[] = $a['activity']; });

        $this->assertSame([], $reader->calls, 'a blocked host is never read');
        $this->assertSame([], $disc->errors);
        $skipEvents = array_values(array_filter($events, fn($e) => str_starts_with($e, 'skipped ')));
        $this->assertSame(['skipped wall.test: blocked for scraping'], $skipEvents, 'one visible event per host');
        $this->assertSame(['wall.test'], $summary->retrospective['source_diagnostics']['skipped']);
    }

    public function test_partial_host_uses_auto_proxy(): void
    {
        $reader = new FakePageReader([
            FakePageReader::page([['name' => 'A'], ['name' => 'B']]),
            FakePageReader::page([['name' => 'C'], ['name' => 'D']]),
        ]);
        $disc = new Discoverer($this->typedSerp([]), $reader, $this->noNext());
        $disc->useKnowledge($this->readKnowledge());

        $disc->discover(['https://spa.test/products', 'https://board.test/jobs']);

        $this->assertSame(['auto_proxy' => 1], $reader->calls[0]['hints']['settings'] ?? null, 'partial host: auto_proxy');
        $this->assertArrayNotHasKey('settings', $reader->calls[1]['hints'], 'working host: the guide settings as they are');
    }

    public function test_reader_notices_are_shown(): void
    {
        $page = FakePageReader::page([['name' => 'A'], ['name' => 'B']], 'markdown-llm');
        $page['notices'] = ['unknown.test: markdown blocked, stepped up to a stronger proxy'];
        $disc = new Discoverer($this->typedSerp([]), new FakePageReader([$page]), $this->noNext());
        $seen = [];
        $disc->onNotice(function (array $n) use (&$seen): void { $seen[] = $n; });

        $disc->discover(['https://unknown.test/list']);

        $this->assertSame('access', $seen[0]['stage'] ?? null);
        $this->assertStringContainsString('stepped up', $seen[0]['message']);
    }

    public function test_what_a_failed_read_tried_is_shown_too(): void
    {
        // The parked read_retries: a read that was read again with a wait and failed in the end says so in the events.
        $failed = new \App\Lib\Harvester\Read\ReadFailed('app shell: the page is a JavaScript app that did not show its content in its /markdown read, also after waiting 5 s',
            ['app.test: the page is a JavaScript app that showed only its chrome; read again once, waiting 5 s for it to load (costs a read)']);
        $disc = new Discoverer($this->typedSerp([]), new FakePageReader([$failed]), $this->noNext());
        $seen = [];
        $disc->onNotice(function (array $n) use (&$seen): void { $seen[] = $n; });

        $disc->discover(['https://app.test/search']);

        $access = array_values(array_filter($seen, static fn(array $n): bool => ($n['stage'] ?? '') === 'access'));
        $this->assertCount(1, $access);
        $this->assertStringContainsString('waiting 5 s', $access[0]['message']);
        $this->assertSame('https://app.test/search', $access[0]['url']);
    }

    public function test_jobs_input_rows_flow_to_onRow(): void
    {
        $jobs = [
            ['title' => 'Backend Engineer', 'company' => 'Acme', 'location' => 'Anywhere', 'link' => 'https://board.test/jobs/1', 'posted' => '2 days ago', 'remote' => true, 'job_id' => 'j1', 'jobs' => true],
            ['title' => 'Product Manager', 'company' => 'Beta', 'location' => 'Toronto, ON', 'link' => 'https://careers.beta.test/pm', 'posted' => '1 day ago', 'remote' => null, 'job_id' => 'j2', 'jobs' => true],
        ];
        $serp = $this->typedSerp(['jobs' => $jobs]);
        $reader = new FakePageReader();
        $disc = new Discoverer($serp, $reader, $this->noNext());
        $got = [];

        $this->orchestrate($disc, [['query' => 'software engineer', 'params' => ['search_type' => 'jobs']]], [
            ['name' => 'title', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'company', 'type' => 'string'],
            ['name' => 'location', 'type' => 'string'],
            ['name' => 'url', 'type' => 'url'],
        ], function (array $data, array $prov) use (&$got): void { $got[] = [$data, $prov]; });

        $this->assertSame('jobs', $serp->calls[0]['opts']['search_type']);
        $this->assertSame([], $reader->calls, 'job records are rows, not pages to walk');
        $this->assertCount(2, $got);
        $this->assertSame(['Backend Engineer', 'Acme', 'Anywhere', 'https://board.test/jobs/1'],
            [$got[0][0]['title'], $got[0][0]['company'], $got[0][0]['location'], $got[0][0]['url']]);
        $this->assertSame('jobs', $got[0][1]['source']);
        $this->assertSame('https://board.test/jobs/1', $got[0][1]['url']);
    }

    /** A real jobs schema (job_title, company_name both required): job records are mapped onto it, not dropped. */
    public function test_jobs_records_are_mapped_onto_a_jobs_schema(): void
    {
        $body = json_encode(['jobs' => [
            ['position' => 1, 'title' => 'Backend Engineer', 'company_name' => 'Acme', 'location' => 'Anywhere', 'description' => 'Build APIs.',
                'detected_extensions' => ['posted_at' => '2 days ago', 'work_from_home' => true],
                'apply_options' => [['title' => 'Board', 'link' => 'https://board.test/jobs/1']], 'job_id' => 'j1'],
            ['position' => 2, 'title' => 'Product Manager', 'company_name' => 'Beta', 'location' => 'Toronto, ON',
                'share_link' => 'https://careers.beta.test/pm', 'job_id' => 'j2'],
        ]]);
        $http = (new ArrayHttpTransport())->on('search_type=jobs', new HttpResponse(200, $body, ['Ujb-credits' => '20']));
        $reader = new FakePageReader();
        $disc = new Discoverer($this->ujeebuSerp($http), $reader, $this->noNext());
        $got = [];

        $this->orchestrate($disc, ['remote software engineer'], [
            ['name' => 'job_title', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'company_name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'location', 'type' => 'string'],
            ['name' => 'remote_status', 'type' => 'boolean'],
            ['name' => 'job_url', 'type' => 'url', 'role' => 'meta'],
            ['name' => 'job_description', 'type' => 'string'],
        ], function (array $data, array $prov) use (&$got): void { $got[] = [$data, $prov]; }, ['serp_search_type' => 'jobs']);

        $this->assertSame([], $reader->calls, 'job records are rows, not pages to walk');
        $this->assertCount(2, $got, 'both postings become rows');
        $this->assertSame('Backend Engineer', $got[0][0]['job_title']);
        $this->assertSame('Acme', $got[0][0]['company_name']);
        $this->assertSame('Anywhere', $got[0][0]['location']);
        $this->assertSame('https://board.test/jobs/1', $got[0][0]['job_url']);
        $this->assertSame('Build APIs.', $got[0][0]['job_description']);
        $this->assertArrayNotHasKey('_detail_url', $got[0][0]);
        $this->assertSame('https://board.test/jobs/1', $got[0][1]['detail_url'], 'the posting link stays in provenance');
        $this->assertSame('jobs', $got[0][1]['source']);
        $this->assertSame('Beta', $got[1][0]['company_name']);
    }

    /** Fields left over by names and types go to the mapper's LLM once, under a stable pseudo-recipe key. */
    public function test_jobs_records_use_the_field_mapper_llm_for_leftover_fields(): void
    {
        $jobs = [['title' => 'Nurse', 'company' => 'City Hospital', 'link' => 'https://h.test/1', 'jobs' => true]];
        $llm = new FakeLlm();
        $llm->pushExtract(['pairs' => [['recipe_field' => 'company', 'schema_field' => 'employer']]]);
        $disc = new Discoverer($this->typedSerp(['jobs' => $jobs]), new FakePageReader(), $this->noNext());
        $cache = sys_get_temp_dir() . '/sj-map-' . bin2hex(random_bytes(4)) . '.json';
        $disc->useFieldMapper(new \App\Lib\Harvester\Read\RecipeFieldMapper($llm, 'm', $cache));
        $disc->useSchema([new Field('role', 'string', true, 'high', null, [], 'identity'), new Field('employer', 'string')]);

        $rows = $disc->discover(['nurse'], ['search_type' => 'jobs']);

        $this->assertSame([['role' => 'Nurse', 'employer' => 'City Hospital']], array_column($rows, 'data'));
        $this->assertSame('https://h.test/1', $rows[0]['provenance']['detail_url']);
        $cached = json_decode((string) file_get_contents($cache), true);
        @unlink($cache);
        $this->assertSame('serp:jobs', explode('|', (string) array_key_first($cached))[0], 'cached under the jobs pseudo-recipe');
    }

    /** A dentists schema (dentist_name required): Maps places map onto it, phone and website included. */
    public function test_maps_records_are_mapped_onto_the_schema(): void
    {
        $body = json_encode(['maps_results' => [
            ['position' => 1, 'title' => 'Cabinet Dr Alami', 'address' => '5 Rue Hassan II, Casablanca', 'category' => 'Dentist',
                'phone' => '+212 522-123456', 'website' => 'https://alami.test/', 'cid' => 'A1'],
            ['position' => 2, 'title' => 'Dr Benali Clinic', 'address' => '12 Av Mohammed V, Rabat', 'phone' => null, 'website' => null, 'cid' => 'B2'],
        ]]);
        $http = (new ArrayHttpTransport())->on('search_type=maps', new HttpResponse(200, $body, ['Ujb-credits' => '5']));
        $disc = new Discoverer($this->ujeebuSerp($http), new FakePageReader(), $this->noNext());
        $got = [];

        $this->orchestrate($disc, [['query' => 'dentiste casablanca', 'params' => ['search_type' => 'maps']]], [
            ['name' => 'dentist_name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
            ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
            ['name' => 'address', 'type' => 'string', 'role' => 'contact'],
        ], function (array $data, array $prov) use (&$got): void { $got[] = [$data, $prov]; });

        $this->assertCount(2, $got);
        $this->assertSame('Cabinet Dr Alami', $got[0][0]['dentist_name']);
        $this->assertSame('+212 522-123456', $got[0][0]['phone']);
        $this->assertSame('https://alami.test/', $got[0][0]['website']);
        $this->assertSame('5 Rue Hassan II, Casablanca', $got[0][0]['address']);
        $this->assertSame('maps', $got[0][1]['source']);
        $this->assertSame('Dr Benali Clinic', $got[1][0]['dentist_name']);
    }

    /**
     * The failed validation run's schema: the contact field is named by the dataset (not "phone"),
     * typed phone and checked by an LLM-written rule for the international form. Maps phones come
     * in local or spaced forms: they are normalized by type for the search's country first, then
     * checked by the rule — before, the rule saw the raw form and every maps phone was dropped.
     */
    public function test_maps_phones_reach_a_rule_checked_contact_field(): void
    {
        $body = json_encode(['maps_results' => [
            ['position' => 1, 'title' => 'Cabinet Dr Alami', 'address' => '5 Rue Hassan II', 'phone' => '05 35 65 22 02',
                'website' => 'https://alami.test/', 'cid' => 'A1', 'gps_coordinates' => ['latitude' => 34.0, 'longitude' => -5.0]],
            ['position' => 2, 'title' => 'Dr Benali Clinic', 'address' => '12 Av Mohammed V', 'phone' => '+212 5 24-49 50 01',
                'website' => null, 'cid' => 'B2'],
        ]]);
        $http = (new ArrayHttpTransport())->on('search_type=maps', new HttpResponse(200, $body, ['Ujb-credits' => '5']));
        $disc = new Discoverer($this->ujeebuSerp($http), new FakePageReader(), $this->noNext());
        $got = [];

        $this->orchestrate($disc, [['query' => 'clinics', 'params' => ['search_type' => 'maps']]], [
            ['name' => 'practitioner', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'contact_number', 'type' => 'phone', 'role' => 'contact', 'rules' => ['regex' => '^\\+?212[0-9]{8,9}$']],
            ['name' => 'site', 'type' => 'url', 'role' => 'meta', 'validator' => 'url'],
        ], function (array $data, array $prov) use (&$got): void { $got[] = $data; }, ['serp_location' => 'Morocco']);

        $this->assertCount(2, $got);
        $this->assertSame('+212535652202', $got[0]['contact_number'] ?? null);
        $this->assertSame('https://alami.test', $got[0]['site'] ?? null);
        $this->assertSame('+212524495001', $got[1]['contact_number'] ?? null);
    }

    /** A maps row's source is its place's maps page: the row has a host, and nothing is read there. */
    public function test_a_maps_row_has_its_place_page_as_source(): void
    {
        $body = json_encode(['maps_results' => [
            ['position' => 1, 'title' => 'Cabinet Dr Alami', 'phone' => '05 35 65 22 02', 'website' => null, 'cid' => '1269'],
            ['position' => 2, 'title' => 'Dr Benali Clinic', 'phone' => null, 'website' => 'https://benali.test/', 'place_id' => 'ChIJA7'],
        ]]);
        $http = (new ArrayHttpTransport())->on('search_type=maps', new HttpResponse(200, $body, ['Ujb-credits' => '5']));
        $disc = new Discoverer($this->ujeebuSerp($http), new FakePageReader(), $this->noNext());
        $got = [];

        $this->orchestrate($disc, [['query' => 'clinics', 'params' => ['search_type' => 'maps']]], [
            ['name' => 'practitioner', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'contact_number', 'type' => 'phone', 'role' => 'contact'],
            ['name' => 'site', 'type' => 'url', 'role' => 'meta', 'validator' => 'url'],
        ], function (array $data, array $prov) use (&$got): void { $got[] = [$data, $prov]; }, ['serp_location' => 'MA']);

        $this->assertCount(2, $got);
        $this->assertSame('https://maps.google.com/?cid=1269', $got[0][1]['url']);
        $this->assertArrayNotHasKey('detail_url', $got[0][1], 'a place page is never read by a fill');
        $this->assertFalse($got[0][1]['readable']);
        $this->assertNull($got[0][0]['site'] ?? null, 'the place page is no website');
        $this->assertSame('https://maps.google.com/?q=place_id:ChIJA7', $got[1][1]['url']);
        $this->assertSame('https://benali.test', $got[1][0]['site']);
        $this->assertSame('maps', $got[1][1]['source']);
    }

    /** A maps place's address rides along in provenance (locality evidence) when the schema has no address column. */
    public function test_a_maps_rows_address_is_kept_in_provenance(): void
    {
        $body = json_encode(['maps_results' => [
            ['position' => 1, 'title' => 'Atelier Person One', 'address' => '5 Rue Example, Rivertown 20000', 'phone' => '05 35 65 22 02', 'cid' => '1269'],
            ['position' => 2, 'title' => 'Atelier Person Two', 'phone' => '05 35 65 22 03', 'cid' => '1270'],
        ]]);
        $http = (new ArrayHttpTransport())->on('search_type=maps', new HttpResponse(200, $body, ['Ujb-credits' => '5']));
        $disc = new Discoverer($this->ujeebuSerp($http), new FakePageReader(), $this->noNext());
        $got = [];

        $this->orchestrate($disc, [['query' => 'ateliers', 'params' => ['search_type' => 'maps']]], [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
        ], function (array $data, array $prov) use (&$got): void { $got[] = [$data, $prov]; }, ['serp_location' => 'MA']);

        $this->assertCount(2, $got);
        $this->assertSame('5 Rue Example, Rivertown 20000', $got[0][1]['address'] ?? null);
        $this->assertArrayNotHasKey('address', $got[0][0], 'never a field value');
        $this->assertArrayNotHasKey('__source_address', $got[0][0]);
        $this->assertArrayNotHasKey('address', $got[1][1], 'no address, none kept');
    }

    public function test_maps_runs_alongside_web_search(): void
    {
        // The order of the searches: typed_searches_first (on since 2026-11-17) runs the plan's maps input first; off, the web query first.
        $this->clearSwitches();
        try {
            $this->mapsAlongsideWebSearch(['maps', 'search']);
            putenv(\App\Lib\Harvester\Parked::OFF_ENV . '=typed_searches_first');
            $this->mapsAlongsideWebSearch(['search', 'maps']);
        } finally {
            putenv(\App\Lib\Harvester\Parked::OFF_ENV);
            $this->restoreSwitches();
        }
    }

    /** @param list<string> $order the search types in the order a web search with a maps input runs them */
    private function mapsAlongsideWebSearch(array $order): void
    {
        $serp = $this->typedSerp([
            'search' => [['link' => 'https://dir.test/clinics', 'title' => 'Directory']],
            'maps' => [['title' => 'Clinic One', 'address' => '1 Main St', 'maps' => true], ['title' => 'Clinic Two', 'address' => '2 Main St', 'maps' => true]],
        ]);
        $reader = new FakePageReader([FakePageReader::page([['name' => 'Clinic Three'], ['name' => 'Clinic Four']])]);
        $disc = new Discoverer($serp, $reader, $this->noNext());
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'address', 'type' => 'string', 'role' => 'contact']];
        $names = [];
        $collect = function (array $data) use (&$names): void { $names[] = $data['name']; };

        // the plan's maps input next to its web query, and the job's maps search type
        $this->orchestrate($disc, ['clinics in town', ['query' => 'clinics in town', 'params' => ['search_type' => 'maps']]], $schema, $collect);
        $this->assertSame($order, array_map(fn($c) => $c['opts']['search_type'] ?? 'search', $serp->firstPages()));
        $this->assertEqualsCanonicalizing(['Clinic One', 'Clinic Two', 'Clinic Three', 'Clinic Four'], $names);

        $serp2 = $this->typedSerp([
            'search' => [['link' => 'https://dir.test/clinics', 'title' => 'Directory']],
            'maps' => [['title' => 'Clinic One', 'address' => '1 Main St', 'maps' => true]],
        ]);
        $disc2 = new Discoverer($serp2, new FakePageReader([FakePageReader::page([['name' => 'Clinic Three'], ['name' => 'Clinic Four']])]), $this->noNext());
        $names = [];
        $this->orchestrate($disc2, ['clinics in town'], $schema, $collect, ['serp_search_type' => 'maps']);
        $this->assertSame(['search', 'maps'], array_map(fn($c) => $c['opts']['search_type'] ?? 'search', $serp2->firstPages()), 'maps joins web search, never replaces it');
        $this->assertCount(3, $names);
    }

    public function test_follow_up_queries_on_a_maps_job_run_on_maps_and_the_web(): void
    {
        $serp = $this->typedSerp([
            'search' => [['link' => 'https://dir.test/clinics', 'title' => 'Directory']],
            'maps' => [['title' => 'Clinic One', 'address' => '1 Main St', 'maps' => true]],
        ]);
        $reader = new FakePageReader(fn(string $url, int $n) => FakePageReader::page([['name' => "Listed {$n}a"], ['name' => "Listed {$n}b"]]));
        $disc = new Discoverer($serp, $reader, $this->noNext());
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'address', 'type' => 'string']];

        $this->orchestrate($disc, ['clinics in town'], $schema, null, ['serp_search_type' => 'maps'], null, [
            ['diminishing_returns' => false, 'next_queries' => ['clinics downtown']],
            ['diminishing_returns' => true, 'next_queries' => []],
        ]);

        $this->assertSame(
            [['clinics in town', 'search'], ['clinics in town', 'maps'], ['clinics downtown', 'search'], ['clinics downtown', 'maps']],
            array_map(fn($c) => [$c['query'], $c['opts']['search_type'] ?? 'search'], $serp->firstPages()),
        );
    }

    public function test_off_limits_seeds_are_not_dry_and_next_links_onto_them_are_not_followed(): void
    {
        $reader = new FakePageReader([FakePageReader::page([['name' => 'A'], ['name' => 'B']], 'recipe', 'listing', null, 'https://wall.test/page2')]);
        $disc = new Discoverer($this->typedSerp([]), $reader, $this->noNext());
        $disc->useKnowledge($this->readKnowledge());

        $summary = $this->orchestrate($disc, ['https://wall.test/a', 'https://wall.test/b', 'https://board.test/jobs'], [['name' => 'name', 'type' => 'string']]);

        $this->assertSame(['https://board.test/jobs'], array_column($reader->calls, 'url'), 'page 2 on a blocked host is not read');
        $this->assertSame(0, $summary->retrospective['seed_productivity']['dry'], 'skipped seeds are not dry');
        $this->assertSame(2, $summary->totalRows);
    }

    public function test_site_searches_force_the_site_search_strategy_into_an_explicit_discovery_list(): void
    {
        $config = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string']],
            'sources' => ['discovery' => ['serp-queries'], 'site_searches' => [['site' => 'board.test', 'search' => ['q' => 'x']]]]]);

        $inputs = \App\Lib\Harvester\Discovery\DiscoveryComposer::fromConfig($config)->compose($config, Plan::fromArray([]), null);

        $this->assertContains('site-search', array_map(fn($i) => $i->kind, $inputs));
    }

    public function test_single_page_capture_on_a_partial_host_uses_auto_proxy(): void
    {
        $reader = new FakePageReader([FakePageReader::page([], 'markdown-llm', 'detail'), FakePageReader::page([], 'none', null)]);
        $fetched = [];
        $scraper = new class($fetched) implements ScrapeProvider {
            public function __construct(private array &$log) {}
            public function fetch(string $url, array $opts = []): string { $this->log[] = $opts; return '<title>Shop</title>'; }
        };
        $sre = new SingleRecordExtractor($scraper);
        $sre->useReader($reader);
        $disc = new Discoverer($this->typedSerp([]), $reader, $this->noNext());
        $disc->useKnowledge($this->readKnowledge());
        $disc->captureSinglePages(true);
        $disc->useSingleRecordExtractor($sre);

        $disc->discover(['https://spa.test/shop']);

        $this->assertSame(['auto_proxy' => 1], $reader->calls[1]['hints']['settings'] ?? null, 'the record read carries the access settings');
        $this->assertSame(1, $fetched[0]['auto_proxy'] ?? null, 'so does the page fetch');
    }
}
