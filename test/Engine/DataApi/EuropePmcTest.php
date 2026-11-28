<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{ApiDescription, ApiTerms, DataApis, DataApiTool, DataUse, Filters, RecordMapper};
use App\Lib\Harvester\Frontier\Cursor;
use App\Test\Engine\Run\LoopRig;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * Europe PMC's REST web service described as data (app/Config/data_apis/europepmc.json), on its tapes (free anonymous calls of
 * 2026-11-26): its Lucene query is built from the planner's filters exactly as recorded (words, a title phrase, a publication day
 * range, open access), its first page asked with the cursor * and each next one by the cursor the previous answer gave, the
 * records ending where its hit count is reached (its last page names a further cursor); a publication maps to the papers columns
 * (its authors, journal or preprint server, year, DOI, MeSH headings, citations; its HTML title and abstract as words), its DOI,
 * PubMed and PMC ids its identity keys (the same paper OpenAlex gives is one row); its abstract is the publisher's: never in a
 * sold dataset; offered for biomedical literature in several languages and never for other papers. No network.
 */
final class EuropePmcTest extends TestCase
{
    use CommittedSwitches;

    private const PAPERS = [['name' => 'Title', 'type' => 'string', 'role' => 'identity'], ['name' => 'Authors', 'type' => 'string'], ['name' => 'Journal', 'type' => 'string'],
        ['name' => 'Year', 'type' => 'number'], ['name' => 'DOI', 'type' => 'string'], ['name' => 'Citations', 'type' => 'number'], ['name' => 'MeSH terms', 'type' => 'string'],
        ['name' => 'Abstract', 'type' => 'string'], ['name' => 'Link', 'type' => 'url']];
    private const FATIGUE = ['words' => 'long covid fatigue', 'published' => ['from' => '2025-01-01', 'to' => '2025-12-31'], 'open_access' => 'open'];
    private const PIRFENIDONE = ['title' => 'pirfenidone', 'words' => 'long covid'];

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
        return DataApis::installed()->get('europepmc') ?? throw new \LogicException('europepmc');
    }

    /** @param array<string, mixed> $given */
    private static function filters(array $given): array
    {
        [$f, $notes] = Filters::check(self::api(), $given);
        self::assertSame([], $notes);
        return $f;
    }

    /** @return list<array<string, mixed>> */
    private static function records(string $tape): array
    {
        return self::api()->records(TapeTransport::answer($tape, 'europepmc'));
    }

    public function test_its_query_is_built_from_the_planner_s_filters_exactly_as_recorded_and_paged_by_its_cursor(): void
    {
        $api = self::api();
        $this->assertSame(['Europe PMC', 'token', 25, 10000, 200, false, 'europepmc.org'],
            [$api->name(), $api->pagingStyle(), $api->pageSize(), $api->maxRecords(), $api->minIntervalMs(), $api->pageReadable(), $api->pageHost()]);
        $f = self::filters(self::FATIGUE);
        $this->assertSame(TapeTransport::url('long-covid-fatigue-p1', 'europepmc'), $api->request($f, 1)['url'], 'the first page with the cursor *');
        $this->assertSame(TapeTransport::url('long-covid-fatigue-p2', 'europepmc'), $api->request($f, 2, 'AoIIQGHhByg1NDkzMDU4OA==')['url']);
        $this->assertSame('long AND covid AND fatigue AND FIRST_PDATE:[2025-01-01 TO 2025-12-31] AND OPEN_ACCESS:y', $api->request($f, 1)['params']['query']);
        $this->assertSame(TapeTransport::url('pirfenidone-long-covid', 'europepmc'), $api->request(self::filters(self::PIRFENIDONE), 1)['url']);
        $r = $api->request(self::filters(['mesh' => ['Breast Neoplasms', 'Post-Acute COVID-19 Syndrome'], 'author' => 'Smith J', 'source' => ['pubmed', 'preprints'],
            'published' => ['from' => '2024-01-01'], 'sort' => 'cited']), 1);
        $this->assertSame('AUTH:"Smith J" AND (MESH:"Breast Neoplasms" OR MESH:"Post-Acute COVID-19 Syndrome") AND FIRST_PDATE:[2024-01-01 TO 2099-12-31] AND SRC:(MED OR PPR)',
            $r['params']['query'], 'an open end written by its default');
        $this->assertSame(['CITED desc', 'core', 'json'], [$r['params']['sort'], $r['params']['resultType'], $r['params']['format']]);
        // An inverted heading cannot be written: a list's value is split at its commas, and without its comma it matches nothing.
        $this->assertSame(['Diabetes Mellitus', 'Type 2'], Filters::check($api, ['words' => 'x', 'mesh' => 'Diabetes Mellitus, Type 2'])[0]['mesh']);
        $this->assertSame(TapeTransport::url('mesh-without-comma', 'europepmc'), $api->request(self::filters(['mesh' => ['Diabetes Mellitus Type 2'], 'title' => 'semaglutide',
            'published' => ['from' => '2025-06-01', 'to' => '2025-06-30']]), 1)['url']);
        $this->assertSame(0, $api->total(TapeTransport::answer('mesh-without-comma', 'europepmc')));
        $this->assertSame('ScourJet/1.0 (+https://scourjet.com; support@ujeebu.com)', $r['headers']['User-Agent']);
        $this->assertFalse(Filters::enough($api, self::filters(['open_access' => 'open', 'published' => ['from' => '2025-01-01']])), 'a day range alone is every paper of the year');
        $answer = TapeTransport::answer('long-covid-fatigue-p1', 'europepmc');
        $this->assertSame([10386, 25, 'AoIIQGHhByg1NDkzMDU4OA=='], [$api->total($answer), count($api->records($answer)), $api->nextToken($answer)]);
        $this->assertSame([0, null], [$api->total(TapeTransport::answer('no-hits', 'europepmc')), $api->nextToken(TapeTransport::answer('no-hits', 'europepmc'))],
            'a query of operators only: no hit, no next cursor, no error');
    }

    public function test_a_pass_ends_where_its_hit_count_is_reached_though_its_last_page_names_a_further_cursor(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $this->assertNotNull(self::api()->nextToken(TapeTransport::answer('pirfenidone-long-covid-p2', 'europepmc')), 'its last page (10 of 35) still names a cursor');
        $rig = LoopRig::make([], [], [], null, ['objective' => 'x', 'schema' => self::PAPERS, 'dedup_key' => []]);
        $kept = [];
        $deliver = static function (array $candidates) use (&$kept): int { array_push($kept, ...$candidates); return count($candidates); };
        $tool = DataApiTool::forPass(['data_apis' => [['api' => 'europepmc', 'filters' => self::PIRFENIDONE, 'label' => 'x', 'why' => 'w']]], new TapeTransport('europepmc'),
            self::PAPERS, ['serp_lang' => 'en'], null, null, static function (float $s): void {});
        $this->assertNotNull($tool);
        $c = $tool->roots()[0];
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame([Cursor::OPEN, 'AoIIP679fCg0OTUzNTMxMA=='], [$c->state, $c->next]);
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame(Cursor::EXHAUSTED, $c->state, 'its 35 hits reached: no third call');
        $this->assertSame([2, 35], [$tool->trace()['europepmc']['calls'], $tool->trace()['europepmc']['records']]);
        $this->assertContains('Europe PMC gave 35 of its 35 records for words "long covid"; title "pirfenidone", free and structured, each checked as any row', $rig->notices);
        $this->assertGreaterThan(30, count($kept));
    }

    public function test_a_publication_fills_the_papers_columns_and_its_abstract_stays_out_of_sold_rows(): void
    {
        $m = new RecordMapper(self::api(), self::PAPERS);
        $this->assertSame(['Title' => 'title', 'Authors' => 'authors', 'Journal' => 'journal', 'Year' => 'year', 'DOI' => 'doi', 'Citations' => 'cited_by', 'MeSH terms' => 'mesh',
            'Abstract' => 'abstract', 'Link' => 'link'], $m->columns());
        $records = self::records('long-covid-fatigue-p1');
        $c = $m->candidate($records[0], 'q', 1);
        $d = $c['data'];
        $this->assertSame(['Brain fog with long covid and chemotherapy: systematic review and meta-analysis.', 'Wilson JC; Liu KY; Mittelman E; Bareke P; Shleifer E; Howard R',
            'BMJ mental health', '2025', '10.1136/bmjment-2025-301969', '0', 'Humans; Neoplasms; Antineoplastic Agents; Cognitive Dysfunction; COVID-19; SARS-CoV-2',
            'https://europepmc.org/article/MED/41407484'], [$d['Title'], $d['Authors'], $d['Journal'], $d['Year'], $d['DOI'], $d['Citations'], $d['MeSH terms'], $d['Link']]);
        $this->assertStringNotContainsString('<h4>', $d['Abstract'], 'its HTML read as its words');
        $this->assertStringContainsString('Question ', $d['Abstract'], 'a tag keeps its words apart');
        $this->assertStringNotContainsString('QuestionWhat', $d['Abstract']);
        $this->assertStringContainsString('<h4>Question</h4>', $c['provenance']['raw']['Abstract'], 'the record\'s own writing kept');
        $this->assertSame(['doi:10.1136/bmjment-2025-301969', 'pmid:41407484', 'pmcid:pmc12716526'], $c['provenance']['record']['keys'], 'its DOI: the same paper as OpenAlex\'s');
        $this->assertSame(['41407484', false], [$c['provenance']['record_id'], $c['provenance']['readable']]);
        $preprint = $m->candidate($records[16], 'q', 1);
        $this->assertSame(['Research Square', 'https://europepmc.org/article/PPR/PPR1115839'], [$preprint['data']['Journal'], $preprint['data']['Link']], 'a preprint: its server');
        $this->assertArrayNotHasKey('MeSH terms', $preprint['data'], 'a preprint has no MeSH heading');
        $this->assertSame(['pmcid:pmc12762538'], $m->candidate($records[18], 'q', 1)['provenance']['record']['keys'], 'no DOI, no PubMed id: its PMC id');
        $this->assertStringNotContainsString('@', (string) json_encode($records), 'no affiliation (a person\'s e-mail) in its tapes');

        $this->assertSame(['abstractText'], self::api()->noResalePaths());
        putenv('SJ_PARKED_ON=' . ApiTerms::SWITCH);
        $sold = new RecordMapper(self::api(), self::PAPERS, 'en', DataUse::with(DataUse::RESALE));
        $this->assertArrayNotHasKey('Abstract', $sold->columns(), 'the publisher\'s abstract is never in a sold dataset');
        $this->assertSame([false, 'Europe PMC', null], [self::api()->terms()->noResale(), self::api()->terms()->credit('export'), self::api()->terms()->maxAgeDays()]);
    }

    public function test_it_is_offered_for_biomedical_literature_in_several_languages_and_never_for_other_papers(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $ids = static fn(string $request): array => array_map(static fn(ApiDescription $a): string => $a->id(), DataApis::installed()->relevant(CasePass::dataset($request, [], []), 3));
        $this->assertContains('europepmc', $ids('PubMed papers on long COVID fatigue published in 2025 with authors, journal and DOI'));
        $this->assertContains('europepmc', $ids('Systematic reviews of GLP-1 drugs for obesity with journal and citations'));
        $this->assertContains('europepmc', $ids('Articles biomédicaux sur la maladie de Lyme publiés depuis 2023'));
        $this->assertContains('europepmc', $ids('Artículos médicos sobre diabetes tipo 2 con autores y revista'));
        $this->assertContains('europepmc', $ids('Medizinische Fachartikel zu Long COVID mit Autoren und Zeitschrift'));
        $this->assertNotContains('europepmc', $ids('Research papers (conference, journal or arXiv) on retrieval-augmented generation for question answering published 2023 to 2025'));
        $this->assertNotContains('europepmc', $ids('Sammle begutachtete Fachartikel über Festkörperbatterien, veröffentlicht 2025 und 2026'));
        $this->assertNotContains('europepmc', $ids('Collecter les articles scientifiques évalués par des pairs sur les batteries à l\'état solide'));
    }
}
