<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{ApiDescription, DataApis, RecordMapper};
use PHPUnit\Framework\TestCase;

/**
 * GitHub's, OpenAlex's, arXiv's and YouTube's records as the battery cases' rows (their columns as the setup drafted them in battery
 * run 3), every value from the record: each column the field its words name, of a type it can hold; a value the API writes for
 * "none" (GitHub's NOASSERTION licence) is none; an address made of the record's fields when it has no field for it (an arXiv
 * page, a channel's @handle page, else its id's); derived values (an arXiv id, a year); a list of authors whole. Each row names
 * its record's identity keys and carries the record as text, what the evidence gate checks each value against.
 */
final class SourcesMapperTest extends TestCase
{
    /** The battery cases' columns as the setup drafted them (battery run 3). */
    public const LIBRARIES = [['name' => 'Library', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'Repository', 'type' => 'url', 'role' => 'meta'],
        ['name' => 'Stars', 'type' => 'number', 'rules' => ['min' => 0]], ['name' => 'Licence', 'type' => 'string'], ['name' => 'Latest release', 'type' => 'date'], ['name' => 'language', 'type' => 'string']];
    public const PAPERS = [['name' => 'Title', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'Authors', 'type' => 'string'], ['name' => 'Venue', 'type' => 'string'],
        ['name' => 'Year', 'type' => 'number', 'rules' => ['min' => 2023, 'max' => 2025]], ['name' => 'Link', 'type' => 'url', 'role' => 'meta'], ['name' => 'topic', 'type' => 'string']];
    public const CHANNELS = [['name' => 'Channel', 'type' => 'string', 'required' => true, 'role' => 'identity', 'rules' => ['min' => 1]], ['name' => 'Channel link', 'type' => 'url', 'role' => 'meta'],
        ['name' => 'Subscribers', 'type' => 'number', 'rules' => ['min' => 100000]], ['name' => 'Country', 'type' => 'string', 'role' => 'contact'], ['name' => 'topic', 'type' => 'string']];

    private static function api(string $id): ApiDescription
    {
        return DataApis::installed()->get($id) ?? throw new \LogicException($id);
    }

    /** @return list<array<string, mixed>> */
    private static function records(string $api, string $tape): array
    {
        $a = self::api($api);
        return $a->records($a->decode(TapeTransport::raw($tape, $api)) ?? []);
    }

    public function test_github_repositories_fill_the_libraries_columns_a_licence_github_cannot_tell_left_empty(): void
    {
        $gh = self::api('github');
        $m = new RecordMapper($gh, self::LIBRARIES);
        $this->assertSame(['Library' => 'name', 'Repository' => 'repository', 'Stars' => 'stars', 'Licence' => 'license', 'Latest release' => 'latest_release', 'language' => 'language'], $m->columns());
        $records = self::records('github', 'pdf-table-p1');
        $rows = array_map(static fn(array $r): ?array => $m->candidate($r, 'GitHub: text "pdf table"', 1), $records);
        $this->assertSame(['Library' => 'pdfplumber', 'Repository' => 'https://github.com/jsvine/pdfplumber', 'Stars' => '10933', 'Licence' => 'MIT', 'language' => 'Python'], $rows[1]['data']);
        $this->assertArrayNotHasKey('Licence', $rows[2]['data'], 'atlanhq/camelot: GitHub writes NOASSERTION, and its name "Other": none');
        $p = $rows[1]['provenance'];
        $this->assertSame(['data_api', 'github', 'jsvine/pdfplumber', 'https://github.com/jsvine/pdfplumber'], [$p['source'], $p['api'], $p['record_id'], $p['url']]);
        $this->assertArrayNotHasKey('readable', $p, 'a repository page may be read (a gap fill: its latest release)');
        $this->assertSame(['github:jsvine/pdfplumber'], $p['record']['keys']);
        $this->assertSame(['stargazers_count'], $p['record_fields']['Stars']);
        $this->assertStringContainsString("stargazers_count: 10933\n", $p['record_text']);
        $this->assertStringContainsString('page: https://github.com/jsvine/pdfplumber', $p['record_text']);

        // The latest release, a detail call's answer, once it is in the record.
        $with = $gh->withDetails($gh->details()[0], [$records[1]], ['records' => [0]], TapeTransport::answer('release-2', 'github'));
        $this->assertSame('2026-11-21', $m->candidate($with[0], 'q', 1)['data']['Latest release']);
        $this->assertSame('2026-11-21T02:41:53Z', $m->candidate($with[0], 'q', 1)['provenance']['raw']['Latest release']);
        $this->assertContains('latest_release.published_at', $m->sourcePaths(), 'a column takes it: the detail is asked');
        $this->assertNotContains('latest_release.published_at', (new RecordMapper($gh, array_slice(self::LIBRARIES, 0, 4)))->sourcePaths(), 'no column takes it: never asked');
    }

    public function test_openalex_works_fill_the_papers_columns_with_their_authors_venue_year_and_doi_link(): void
    {
        $m = new RecordMapper(self::api('openalex'), self::PAPERS);
        $this->assertSame(['Title' => 'title', 'Authors' => 'authors', 'Venue' => 'venue', 'Year' => 'year', 'Link' => 'link', 'topic' => 'topic'], $m->columns());
        $c = $m->candidate(self::records('openalex', 'rag-qa-p1')[1], 'q', 1);
        $this->assertSame(['Title' => 'Retrieval-Augmented Generation with Knowledge Graphs for Customer Service Question Answering',
            'Authors' => 'Zhentao Xu; Missy Meine C. Dela Cruz; Matthew Guevara; Tie Wang; Manasi Deshpande; Xiaofeng Wang; Zheng Li',
            'Venue' => 'International ACM SIGIR Conference on Research and Development in Information Retrieval (SIGIR)', 'Year' => '2024',
            'Link' => 'https://doi.org/10.1145/3626772.3661370', 'topic' => 'Topic Modeling'], $c['data']);
        $this->assertSame(['doi:10.1145/3626772.3661370', 'arxiv:2404.17723', 'openalex:W4396823873'], $c['provenance']['record']['keys'], 'its DOI, its arXiv id (another index of the same paper), its own id');
        $this->assertSame(['W4396823873', 'https://openalex.org/W4396823873', false], [$c['provenance']['record_id'], $c['provenance']['url'], $c['provenance']['readable']]);
        $this->assertSame(['authorships.*.author.display_name'], $c['provenance']['record_fields']['Authors']);
        $this->assertStringContainsString("authorships.*.author.display_name: Zheng Li\n", $c['provenance']['record_text']);
    }

    public function test_arxiv_e_prints_fill_the_papers_columns_their_page_and_venue_made_of_the_record(): void
    {
        $m = new RecordMapper(self::api('arxiv'), self::PAPERS);
        $this->assertSame(['Title' => 'title', 'Authors' => 'authors', 'Venue' => 'venue', 'Year' => 'year', 'Link' => 'link', 'topic' => 'categories'], $m->columns());
        $records = self::records('arxiv', 'rag-qa-p1');
        $c = $m->candidate($records[0], 'q', 1);
        $this->assertSame(['Title' => 'MUST-RAG: MUSical Text Question Answering with Retrieval Augmented Generation', 'Authors' => 'Daeyong Kwon; SeungHeon Doh; Juhan Nam',
            'Venue' => 'arXiv', 'Year' => '2025', 'Link' => 'https://arxiv.org/abs/2507.23334', 'topic' => 'cs.CL, cs.AI, cs.IR, cs.LG'], $c['data']);
        $this->assertSame(['arxiv:2507.23334', 'doi:10.48550/arxiv.2507.23334'], $c['provenance']['record']['keys']);
        $this->assertSame('2507.23334', $c['provenance']['record_id'], 'its id without its version: the same paper whatever version is read');
        $this->assertStringContainsString("venue: arXiv\nlink: https://arxiv.org/abs/2507.23334", $c['provenance']['record_text']);
        // A journal reference its authors give is its venue.
        $this->assertSame('CLIC-it 2025: Eleventh Italian Conference on Computational Linguistics, Cagliari, Italy, September 24-26, 2025', $m->candidate($records[3], 'q', 1)['data']['Venue']);
    }

    public function test_youtube_channels_fill_the_channels_columns_once_their_details_are_in(): void
    {
        $yt = self::api('youtube');
        $m = new RecordMapper($yt, self::CHANNELS);
        $this->assertSame(['Channel' => 'title', 'Channel link' => 'link', 'Subscribers' => 'subscribers', 'Country' => 'country'], $m->columns(), 'no field for its topic: left to the other sources');
        $records = self::records('youtube', 'espresso-p1');
        $bare = $m->candidate($records[0], 'q', 1);
        $this->assertSame(['Channel' => 'James Hoffmann', 'Channel link' => 'https://www.youtube.com/channel/UCMb0O2CdPBNi-QqPk5T3gsQ'], $bare['data'], 'without its details: its id\'s page');
        $with = $yt->withDetails($yt->details()[0], $records, ['records' => array_keys($records)], TapeTransport::answer('channels-1', 'youtube'));
        $c = $m->candidate($with[0], 'q', 1);
        $this->assertSame(['Channel' => 'James Hoffmann', 'Channel link' => 'https://www.youtube.com/@jameshoffmann', 'Subscribers' => '2310000', 'Country' => 'United Kingdom'], $c['data']);
        $this->assertSame(['youtube:UCMb0O2CdPBNi-QqPk5T3gsQ'], $c['provenance']['record']['keys'], 'a channel id keeps its case');
        $this->assertSame(['GB'], $c['provenance']['page_countries'], 'its country is its place\'s evidence');
        $this->assertSame('GB', $c['provenance']['raw']['Country']);
        $hidden = $m->candidate($with[17], 'q', 1);
        $this->assertSame('Barista Basics (tape)', $hidden['data']['Channel']);
        $this->assertArrayNotHasKey('Subscribers', $hidden['data'], 'a channel that hides its subscribers gives none');
        $this->assertSame('https://www.youtube.com/channel/UCtape000000000000000018', $hidden['data']['Channel link'], 'no @handle: its id\'s page');
        $this->assertArrayNotHasKey('Country', $m->candidate($with[16], 'q', 1)['data'], 'no country set');
        $this->assertContains('channel.statistics.subscriberCount', $m->sourcePaths());
        $this->assertSame(['id.channelId', 'snippet.title', 'snippet.channelTitle', 'channel.snippet.title'],
            array_values(array_intersect(['id.channelId', 'snippet.title', 'snippet.channelTitle', 'channel.snippet.title'], (new RecordMapper($yt, [['name' => 'Channel', 'type' => 'string', 'role' => 'identity'], ['name' => 'Channel link', 'type' => 'url']]))->sourcePaths())));
    }

    public function test_a_derived_value_and_a_wildcard_path_read_any_record(): void
    {
        $this->assertSame(['a', 'b'], ApiDescription::at(['x' => [['y' => ['z' => 'a']], ['y' => ['z' => 'b']], ['q' => 1]]], 'x.*.y.z'));
        $this->assertSame(['a'], ApiDescription::at(['x' => ['y' => 'a']], 'x.*.y'), 'one item written alone is a list of one');
        $this->assertSame(['a', 'b', 'c'], ApiDescription::at(['x' => [['y' => [['z' => 'a'], ['z' => 'b']]], ['y' => [['z' => 'c']]]]], 'x.*.y.*.z'));
        $this->assertNull(ApiDescription::at(['x' => 'flat'], 'x.*.y'));
        $oa = self::api('openalex');
        $this->assertSame(['openalex_id' => 'W1', 'doi_bare' => '10.48550/arxiv.2312.10997', 'arxiv_id' => '2312.10997'],
            array_intersect_key($oa->prepare(['id' => 'https://openalex.org/W1', 'doi' => 'https://doi.org/10.48550/arXiv.2312.10997']), ['openalex_id' => 1, 'doi_bare' => 1, 'arxiv_id' => 1]),
            'its arXiv id from its arXiv DOI when OpenAlex has no arXiv location');
        $this->assertSame('hep-th/9901001', self::api('arxiv')->prepare(['id' => 'http://arxiv.org/abs/hep-th/9901001v3'])['arxiv_id'], 'an old-style id');
    }
}
