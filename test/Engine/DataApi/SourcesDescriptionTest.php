<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{ApiDescription, DataApis, Filters, XmlAnswer};
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * GitHub, OpenAlex, arXiv and YouTube described as data (app/Config/data_apis/*.json, docs/data-apis.md): each says what one record
 * is, its key (GitHub's and YouTube's required, OpenAlex's optional, arXiv none), its paging (page numbers, an offset, a token);
 * each request is built from its filters exactly as its tapes were asked (GET params, a search's words apart from its filters,
 * a key never in the address); an XML answer (arXiv's Atom feed) is read as JSON is; each API's own error words are read.
 */
final class SourcesDescriptionTest extends TestCase
{
    use CommittedSwitches;

    protected function setUp(): void
    {
        $this->clearSwitches();
        putenv('SJ_GITHUB_TOKEN');
        putenv('SJ_YOUTUBE_API_KEY');
        putenv('SJ_OPENALEX_API_KEY');
    }

    protected function tearDown(): void
    {
        putenv('SJ_GITHUB_TOKEN');
        putenv('SJ_YOUTUBE_API_KEY');
        putenv('SJ_OPENALEX_API_KEY');
        $this->restoreSwitches();
    }

    private static function api(string $id): ApiDescription
    {
        $a = DataApis::installed()->get($id);
        self::assertNotNull($a, $id);
        return $a;
    }

    /** @param array<string, mixed> $given */
    private static function filters(string $id, array $given): array
    {
        [$f, $notes] = Filters::check(self::api($id), $given);
        self::assertSame([], $notes, 'nothing left out');
        return $f;
    }

    public function test_the_four_are_bundled_each_with_its_record_its_key_and_its_paging(): void
    {
        // With the second batch of 26 November 2026, each described and tested in its own file (RechercheEntreprisesTest, WikidataTest...).
        $this->assertSame(['arxiv', 'clinicaltrials', 'europepmc', 'github', 'huggingface_datasets', 'huggingface_models', 'itunes_apps', 'itunes_podcasts', 'npm', 'openalex',
            'openlibrary', 'packagist', 'recherche_entreprises', 'rubygems', 'ted', 'wikidata', 'wordpress_plugins', 'youtube'], array_keys(DataApis::installed()->all()));
        $want = [
            'github' => ['GitHub', 'SJ_GITHUB_TOKEN', true, 'page_number', 30, 1000, 2100, 'github.com', true],
            'openalex' => ['OpenAlex', 'SJ_OPENALEX_API_KEY', false, 'page_number', 50, 10000, 200, 'openalex.org', false],
            'arxiv' => ['arXiv', '', false, 'offset', 50, 30000, 3000, 'arxiv.org', true],
            'youtube' => ['YouTube', 'SJ_YOUTUBE_API_KEY', true, 'token', 50, 250, 200, 'youtube.com', false],
        ];
        foreach ($want as $id => $w) {
            $a = self::api($id);
            $this->assertSame($w, [$a->name(), $a->keyEnv(), $a->keyRequired(), $a->pagingStyle(), $a->pageSize(), $a->maxRecords(), $a->minIntervalMs(), $a->pageHost(), $a->pageReadable()], $id);
            $this->assertSame(0, $a->creditsPerCall(), "$id is free");
            $this->assertSame([], $a->coverage(), "$id: any place");
            $this->assertNotSame('', $a->owner());
        }
        $this->assertStringContainsString('repository', self::api('github')->recordKind());
        $this->assertStringContainsString('research work', self::api('openalex')->recordKind());
        $this->assertStringContainsString('e-print', self::api('arxiv')->recordKind());
        $this->assertStringContainsString('YouTube channel', self::api('youtube')->recordKind());
    }

    public function test_an_api_whose_key_is_required_is_available_only_once_the_key_is_set(): void
    {
        $this->assertFalse(self::api('github')->available());
        $this->assertFalse(self::api('youtube')->available());
        $this->assertTrue(self::api('openalex')->available(), 'its key is optional');
        $this->assertTrue(self::api('arxiv')->available(), 'it takes none');
        putenv('SJ_GITHUB_TOKEN=test-github-token');
        putenv('SJ_YOUTUBE_API_KEY= ');
        $this->assertTrue(self::api('github')->available());
        $this->assertFalse(self::api('youtube')->available(), 'blank is none');
        $this->assertSame(['api.github.com'], self::api('github')->keyHosts());
        $this->assertSame(['www.googleapis.com'], self::api('youtube')->keyHosts());
    }

    public function test_each_request_is_built_from_its_filters_exactly_as_its_tapes_were_asked(): void
    {
        $gh = self::api('github');
        $r = $gh->request(self::filters('github', ['text' => 'pdf table', 'language' => 'Python', 'sort' => 'stars']), 1);
        $this->assertSame(['GET', 'https://api.github.com/search/repositories'], [$r['method'], $r['endpoint']]);
        $this->assertSame(TapeTransport::url('pdf-table-p1', 'github'), $r['url']);
        $this->assertSame(['q' => 'pdf table language:python', 'sort' => 'stars', 'order' => 'desc', 'per_page' => '30', 'page' => '1'], $r['params']);
        $this->assertSame('ScourJet (+https://scourjet.com)', $r['headers']['User-Agent'], 'GitHub refuses a call with no User-Agent');
        $this->assertArrayNotHasKey('Authorization', $r['headers'], 'the key is never in the request a recording keeps');
        $this->assertSame(TapeTransport::url('pdf-tables-p1', 'github'), $gh->request(self::filters('github', ['text' => 'pdf tables', 'language' => ['python'], 'sort' => ['stars']]), 1)['url']);
        $this->assertSame('q=topic%3Apdf%20topic%3Atable-extraction%20stars%3A100..5000%20pushed%3A%3E%3D2025-01-01&order=desc&per_page=30&page=2',
            parse_url($gh->request(self::filters('github', ['topic' => ['PDF', 'table extraction'], 'stars' => ['from' => 100, 'to' => '5k'], 'pushed' => ['from' => '2025-01-01']]), 2)['url'], PHP_URL_QUERY),
            'topics each a qualifier, a range in one, a sort not given no param');

        $oa = self::api('openalex');
        $published = ['from' => '2023-01-01', 'to' => '2025-12-31'];
        foreach ([1 => 'rag-qa-p1', 2 => 'rag-qa-p2'] as $page => $tape) {
            $r = $oa->request(self::filters('openalex', ['text' => 'retrieval-augmented generation question answering', 'published' => $published]), $page);
            $this->assertSame(TapeTransport::url($tape, 'openalex'), $r['url'], $tape);
        }
        $this->assertSame(['search' => 'retrieval-augmented generation question answering', 'filter' => 'from_publication_date:2023-01-01,to_publication_date:2025-12-31'],
            array_intersect_key($r['params'], ['search' => 1, 'filter' => 1]), 'the search words apart from the filters');
        $this->assertSame(TapeTransport::url('rag-keyword-p1', 'openalex'), $oa->request(self::filters('openalex', ['keyword' => ['Retrieval-Augmented Generation'], 'published' => $published]), 1)['url'],
            'a filter-only list: no search param at all');
        $this->assertSame('type:conference-paper|preprint,open_access.is_oa:true,institutions.country_code:de|fr',
            $oa->request(self::filters('openalex', ['phrase' => 'graph rag', 'type' => ['conference_paper', 'preprint'], 'open_access' => 'open', 'author_country' => 'France, Germany']), 1)['params']['filter']);

        $ax = self::api('arxiv');
        $f = self::filters('arxiv', ['phrase' => 'retrieval augmented generation', 'words' => 'question answering', 'submitted' => $published]);
        foreach ([1 => 'rag-qa-p1', 2 => 'rag-qa-p2'] as $page => $tape) { $this->assertSame(TapeTransport::url($tape, 'arxiv'), $ax->request($f, $page)['url'], $tape); }
        $this->assertSame(['start' => '50', 'max_results' => '50'], array_intersect_key($ax->request($f, 2)['params'], ['start' => 1, 'max_results' => 1]), 'paged by its offset');
        $this->assertSame('(ti:"retrieval augmented generation" OR abs:"retrieval augmented generation") AND (all:question AND all:answering) AND submittedDate:[202301010000 TO 202512312359]',
            $ax->request($f, 1)['params']['search_query']);
        $this->assertSame('(cat:cs.CL OR cat:cs.IR) AND submittedDate:[202401010000 TO 209912312359]',
            $ax->request(self::filters('arxiv', ['category' => ['cs.CL', 'cs.IR'], 'submitted' => ['from' => '2024-01-01']]), 1)['params']['search_query'], 'an open end written by its default');

        $yt = self::api('youtube');
        $f = self::filters('youtube', ['text' => 'home espresso']);
        $this->assertSame(TapeTransport::url('espresso-p1', 'youtube'), $yt->request($f, 1)['url']);
        $this->assertSame(TapeTransport::url('espresso-p2', 'youtube'), $yt->request($f, 2, 'CBQQAA')['url'], 'the next page by its token');
        $this->assertSame(['regionCode' => 'GB', 'relevanceLanguage' => 'en', 'order' => 'viewCount'],
            array_intersect_key($yt->request(self::filters('youtube', ['text' => 'coffee', 'region' => 'United Kingdom', 'language' => 'EN', 'sort' => 'views']), 1)['params'],
                ['regionCode' => 1, 'relevanceLanguage' => 1, 'order' => 1]));
    }

    public function test_a_key_is_added_only_as_a_call_leaves_and_only_to_its_own_host(): void
    {
        putenv('SJ_GITHUB_TOKEN=test-github-token');
        putenv('SJ_YOUTUBE_API_KEY=test-youtube/key');
        $gh = self::api('github');
        $req = $gh->request(self::filters('github', ['text' => 'pdf table']), 1);
        $out = $gh->withKey($req);
        $this->assertSame('Bearer test-github-token', $out['headers']['Authorization']);
        $this->assertSame($req['url'], $out['url'], 'a header key leaves the address alone');
        $this->assertStringNotContainsString('test-github', (string) json_encode($req), 'the request itself never holds it');
        $elsewhere = ['endpoint' => 'https://evil.example/search', 'url' => 'https://evil.example/search?q=x', 'params' => ['q' => 'x'], 'headers' => []];
        $this->assertSame(['url' => $elsewhere['url'], 'headers' => []], $gh->withKey($elsewhere), 'never to another host');
        $plain = ['endpoint' => 'http://api.github.com/search/repositories', 'url' => 'http://api.github.com/search/repositories', 'params' => [], 'headers' => []];
        $this->assertSame([], $gh->withKey($plain)['headers'], 'never over plain http');

        $yt = self::api('youtube');
        $req = $yt->request(self::filters('youtube', ['text' => 'home espresso']), 1);
        $out = $yt->withKey($req);
        $this->assertSame($req['url'] . '&key=test-youtube%2Fkey', $out['url'], 'a param key, encoded, last');
        $this->assertStringNotContainsString('test-youtube', $req['url']);
        $this->assertSame('HTTP GET failed for https://www.googleapis.com/youtube/v3/search?q=x&key=[key]: timeout',
            $yt->redact('HTTP GET failed for https://www.googleapis.com/youtube/v3/search?q=x&key=test-youtube%2Fkey: timeout'), 'an error never repeats it');
        $this->assertSame('no key here', self::api('arxiv')->redact('no key here'));
    }

    public function test_an_atom_feed_is_read_as_records_with_their_attributes_lists_and_prefixed_fields(): void
    {
        $ax = self::api('arxiv');
        $answer = $ax->decode(TapeTransport::raw('rag-qa-p1', 'arxiv'));
        $this->assertNotNull($answer);
        $this->assertSame([1043, 50], [$ax->total($answer), count($ax->records($answer))]);
        $first = $ax->prepare($ax->records($answer)[0]);
        $this->assertSame('MUST-RAG: MUSical Text Question Answering with Retrieval Augmented Generation', $first['title']);
        $this->assertSame(['2507.23334', '2025'], [$first['arxiv_id'], $first['year']], 'its id without its version, its year: derived');
        $this->assertSame(['cs.CL', 'cs.AI', 'cs.IR', 'cs.LG'], ApiDescription::at($first, 'category.*.@term'));
        $this->assertSame(['Daeyong Kwon', 'SeungHeon Doh', 'Juhan Nam'], ApiDescription::at($first, 'author.*.name'));
        $this->assertSame('cs.CL', ApiDescription::at($first, 'arxiv:primary_category.@term'));
        $this->assertSame(['arxiv:2507.23334', 'doi:10.48550/arxiv.2507.23334'], $ax->keysOf($first));
        $this->assertStringNotContainsString("\n", (string) $ax->records($ax->decode(TapeTransport::raw('rag-qa-p2', 'arxiv')))[0]['summary'], 'its text on one line');

        $error = $ax->decode(TapeTransport::raw('server-error', 'arxiv'));
        $this->assertStringStartsWith('Error: The server encountered an internal error', $ax->errorOf($error));
        $this->assertNull(XmlAnswer::decode('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>'), 'no document type, no entity');
        $this->assertNull(XmlAnswer::decode('{"not": "xml"}'));
        $this->assertSame(['@a' => '1', 'b' => ['x', 'y'], '#text' => 'text'], XmlAnswer::decode("<r a='1'>  text <b>x</b><b>y</b></r>"));
    }

    public function test_each_api_s_own_error_words_are_read(): void
    {
        $this->assertStringStartsWith('API rate limit exceeded for 203.0.113.10', self::api('github')->errorOf(TapeTransport::answer('rate-limited', 'github')));
        $this->assertStringStartsWith('Invalid query parameters error.: colour is not a valid field', self::api('openalex')->errorOf(TapeTransport::answer('bad-filter', 'openalex')));
        $this->assertStringStartsWith('quotaExceeded: The request cannot be completed because you have exceeded your', self::api('youtube')->errorOf(TapeTransport::answer('quota-exceeded', 'youtube')));
        $this->assertSame(['CBQQAA', null], [self::api('youtube')->nextToken(TapeTransport::answer('espresso-p1', 'youtube')), self::api('youtube')->nextToken(TapeTransport::answer('espresso-p2', 'youtube'))]);
    }

    public function test_the_new_filter_types_check_what_the_planner_writes_and_say_what_they_leave_out(): void
    {
        $gh = self::api('github');
        [$f, $notes] = Filters::check($gh, ['text' => 'pdf', 'topic' => 'PDF, table extraction; !!', 'language' => ['Python', 'Go'], 'stars' => '>1.2k', 'pushed' => '2025-01-01 to 2024-01-01']);
        $this->assertSame(['text' => 'pdf', 'topic' => ['pdf', 'table-extraction'], 'language' => ['python'], 'stars' => ['from' => 1200]], $f);
        $this->assertSame(['GitHub: topic: left out "!!" (no GitHub topic)', 'GitHub: language: kept the first 1 of 2',
            'GitHub: pushed: left out: its start (2025-01-01) is after its end (2024-01-01)'], $notes);
        $this->assertSame('GitHub: text "pdf"; topic pdf, table-extraction; language python; stars from 1200', Filters::label($gh, $f));
        $this->assertSame([['from' => 100, 'to' => 500], ['to' => 3000000], ['from' => 5]], [Filters::check($gh, ['text' => 'x', 'stars' => '100..500'])[0]['stars'],
            Filters::check($gh, ['text' => 'x', 'stars' => ['max' => '3M']])[0]['stars'], Filters::check($gh, ['text' => 'x', 'stars' => 5])[0]['stars']]);
        $this->assertSame(['GitHub: stars: left out its from "lots" (no number)'], Filters::check($gh, ['text' => 'x', 'stars' => ['from' => 'lots']])[1]);
        [$f, $notes] = Filters::check(self::api('youtube'), ['text' => 'espresso', 'region' => ['France', 'Spain']]);
        $this->assertSame(['ES'], $f['region']);
        $this->assertSame(['YouTube: region: kept ES of 2 countries (at most 1)'], $notes);
        [$f] = Filters::check(self::api('arxiv'), ['category' => ['cs.CL', 'CS.ir', 'biology'], 'author' => 'Lewis']);
        $this->assertSame(['cs.CL'], $f['category'], 'its case kept, a category arXiv has not left out');
        $this->assertSame(['phrase', 'words', 'title', 'author', 'category'], self::api('arxiv')->needsOneOf());
        $this->assertFalse(Filters::enough(self::api('github'), ['language' => ['python']]), 'a language alone is every repository in it');
    }

    public function test_the_planner_reads_each_with_its_filters_and_their_shapes(): void
    {
        $lines = self::api('github')->promptLines();
        $this->assertStringStartsWith('- github: GitHub, GitHub\'s repository search', $lines[0]);
        $this->assertStringContainsString('Free (no credit), up to 30 records a call. Fields: name, repository, full_name, owner, description, stars, forks, open_issues, language, topics, license, latest_release, latest_version, pushed, created, homepage, archived.', $lines[0]);
        $this->assertSame('  filters (at least one of text, topic):', $lines[1]);
        $text = implode("\n", $lines);
        $this->assertStringContainsString('  - topic: GitHub topics every repository found is tagged with', $text);
        $this->assertStringContainsString('(a list)', $text);
        $this->assertStringContainsString('  - stars: how many stars it has', $text);
        $this->assertStringContainsString('stars (most stars first)', $text);
        foreach (['openalex', 'arxiv', 'youtube'] as $id) { $this->assertGreaterThan(4, count(self::api($id)->promptLines()), $id); }
    }
}
