<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{ApiDescription, DataApis, DataApiTool, Filters, RecordMapper};
use App\Lib\Harvester\Frontier\Cursor;
use App\Test\Engine\Run\LoopRig;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * Open Library's search described as data (app/Config/data_apis/openlibrary.json), on its tapes (free anonymous calls of 2026-11-26
 * with the contact User-Agent it asks for): the planner's filters written as its Solr query (subjects any of them, an author, a
 * first-publication range), paged by page numbers until a short page; a work maps to a books search's columns (every author, its
 * year, editions, its readers' rating cut to two decimals, its own page); offered for books in several languages, never for a
 * library building nor a software library. No network.
 */
final class OpenLibraryTest extends TestCase
{
    use CommittedSwitches;

    private const BOOKS = [['name' => 'Title', 'type' => 'string', 'role' => 'identity'], ['name' => 'Authors', 'type' => 'string'], ['name' => 'First published', 'type' => 'number'],
        ['name' => 'Rating', 'type' => 'number'], ['name' => 'Editions', 'type' => 'number'], ['name' => 'Link', 'type' => 'url'], ['name' => 'Subjects', 'type' => 'string']];

    protected function setUp(): void
    {
        $this->clearSwitches();
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    private static function api(): ApiDescription
    {
        return DataApis::installed()->get('openlibrary') ?? throw new \LogicException('openlibrary');
    }

    public function test_its_filters_are_written_as_its_solr_query_exactly_as_the_tapes_were_asked(): void
    {
        $api = self::api();
        $this->assertSame(['page_number', 50, 5000, 1000, 'openlibrary.org', true, 0], [$api->pagingStyle(), $api->pageSize(), $api->maxRecords(), $api->minIntervalMs(), $api->pageHost(),
            $api->pageReadable(), $api->creditsPerCall()]);
        [$f, $notes] = Filters::check($api, ['subject' => 'stoicism', 'first_published' => ['from' => 1900]]);
        $this->assertSame([], $notes);
        foreach ([1 => 'stoicism-p1', 2 => 'stoicism-p2'] as $page => $tape) { $this->assertSame(TapeTransport::url($tape, 'openlibrary'), $api->request($f, $page)['url'], $tape); }
        $r = $api->request($f, 1);
        $this->assertSame('subject:"stoicism" AND first_publish_year:[1900 TO *]', $r['params']['q']);
        $this->assertSame('key,title,author_name,first_publish_year,subject,edition_count,isbn,ratings_average,ratings_count,language,publisher,number_of_pages_median', $r['params']['fields']);
        $this->assertSame('ScourJet/1.0 (+https://scourjet.com; support@ujeebu.com)', $r['headers']['User-Agent'], 'its contact User-Agent: 3 calls a second instead of 1');
        [$f] = Filters::check($api, ['subject' => ['Science fiction', 'Space opera'], 'author' => 'Ursula K. Le Guin', 'first_published' => '1960..1979', 'language' => ['ENG', 'french'], 'sort' => 'rating']);
        $q = $api->request($f, 1);
        $this->assertSame('(subject:"Science fiction" OR subject:"Space opera") AND author:"Ursula K Le Guin" AND first_publish_year:[1960 TO 1979] AND language:eng', $q['params']['q']);
        $this->assertSame('rating', $q['params']['sort']);
        $this->assertSame(['Open Library: language: left out "french" (no MARC language code)'], Filters::check($api, ['subject' => 'stoicism', 'language' => 'french'])[1]);
        $this->assertFalse(Filters::enough($api, Filters::check($api, ['language' => 'eng'])[0]), 'a language alone is every book');
        $this->assertSame([96, 50], [$api->total(TapeTransport::answer('stoicism-p1', 'openlibrary')), count($api->records(TapeTransport::answer('stoicism-p1', 'openlibrary')))]);
    }

    public function test_a_work_fills_a_books_search_s_columns(): void
    {
        $m = new RecordMapper(self::api(), self::BOOKS);
        $this->assertSame(['Title' => 'title', 'Authors' => 'authors', 'First published' => 'year', 'Rating' => 'rating', 'Editions' => 'editions', 'Link' => 'link', 'Subjects' => 'subjects'], $m->columns());
        $records = self::api()->records(TapeTransport::answer('stoicism-p1', 'openlibrary'));
        $c = $m->candidate($records[3], 'q', 1);
        $this->assertSame(['How to Be a Stoic', 'Massimo Pigliucci', '2017', '2.42', '7', 'https://openlibrary.org/works/OL17756868W'],
            [$c['data']['Title'], $c['data']['Authors'], $c['data']['First published'], $c['data']['Rating'], $c['data']['Editions'], $c['data']['Link']], 'its readers\' 2.4285715, cut to two decimals');
        $this->assertStringStartsWith('Stoic; stoicism; Stoics; Philosophy', $c['data']['Subjects']);
        $this->assertSame(['OL17756868W', ['openlibrary:OL17756868W'], 'https://openlibrary.org/works/OL17756868W'], [$c['provenance']['record_id'], $c['provenance']['record']['keys'], $c['provenance']['url']]);
        $this->assertStringContainsString("rating: 2.42\n", $c['provenance']['record_text']);
        $this->assertSame('Ryan Holiday; Stephen Hanselman', $m->candidate($records[0], 'q', 1)['data']['Authors'], 'every author, in order');
        $this->assertArrayNotHasKey('Rating', $m->candidate($records[1], 'q', 1)['data'], 'no reader rated it: none');
    }

    public function test_a_pass_reads_its_pages_until_a_short_one(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $body = ['data_apis' => [['api' => 'openlibrary', 'filters' => ['subject' => 'stoicism', 'first_published' => ['from' => 1900]], 'label' => 'x', 'why' => 'w']]];
        $tool = DataApiTool::forPass($body, new TapeTransport('openlibrary'), self::BOOKS, ['serp_lang' => 'en'], null, null, static function (float $s): void {});
        $this->assertNotNull($tool);
        $rig = LoopRig::make([], [], [], null, ['objective' => 'x', 'schema' => self::BOOKS, 'dedup_key' => []]);
        $kept = [];
        $deliver = static function (array $candidates) use (&$kept): int { array_push($kept, ...$candidates); return count($candidates); };
        $c = $tool->roots()[0];
        $tool->step($c, 1, $deliver, $rig->events);
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame(Cursor::EXHAUSTED, $c->state, 'its second page is short: its records end');
        $t = $tool->trace()['openlibrary'];
        $this->assertSame([2, 96, 96], [$t['calls'], $t['records'], $t['total']]);
        $this->assertCount(95, $kept, 'one key is an edition\'s id under /works/ (OL19840302M): no work id, no row');
    }

    public function test_it_is_offered_for_books_in_several_languages_never_for_libraries(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $ids = static fn(string $request): array => array_map(static fn(ApiDescription $a): string => $a->id(), DataApis::installed()->relevant(CasePass::dataset($request, [], []), 3));
        $this->assertContains('openlibrary', $ids('Books on stoicism with author and year of first publication'));
        $this->assertContains('openlibrary', $ids('Livres sur le stoïcisme avec leur auteur et leur année'));
        $this->assertContains('openlibrary', $ids('Novelas de ciencia ficción de los años setenta con su autor'));
        $this->assertContains('openlibrary', $ids('Bücher über Stoizismus mit Autor und Jahr'));
        $this->assertNotContains('openlibrary', $ids('Public libraries in Berlin with opening hours'), 'a library building');
        $this->assertNotContains('openlibrary', $ids('Open-source Python libraries on GitHub for extracting tables from PDF files'), 'a software library');
        $this->assertNotContains('openlibrary', $ids('Roman ruins in Spain with their town'));
        $this->assertNotContains('openlibrary', $ids('Every book in the books.toscrape.com catalogue with title, price, availability and star rating'),
            'one site\'s own catalogue: its address is no word of the request, and a singular "book" is no row kind (crawl-cases.json)');
    }
}
