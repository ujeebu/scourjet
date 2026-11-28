<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

/**
 * The battery cases GitHub, OpenAlex with arXiv, and YouTube serve (test/regression/battery.json), as their search was set up in
 * battery run 3 (its columns and kind, from that run's storage) and the planner answers faked for them: the data
 * APIs with the filters a planner reading their descriptions writes, beside a plain web search (on this offline web, it finds
 * nothing), and the tapes that answer them.
 */
final class SourceCases
{
    /** @return array<string, array{schema: list<array<string, mixed>>, sources: array<string, mixed>, answer: array<string, mixed>, budget: array<string, int>, apis: list<string>}> */
    public static function all(): array
    {
        return [
            'pdf-table-libraries' => [
                'schema' => SourcesMapperTest::LIBRARIES,
                'sources' => ['entity_type' => 'Python library for PDF table extraction', 'entity_terms' => ['Python libraries for PDF table extraction', 'Python package', 'PDF table extractor',
                    'open-source repository'], 'serp_lang' => 'en', 'request_language' => 'en'],
                'answer' => ['one_row' => 'an open-source Python library on GitHub whose purpose is reading tables out of PDF files', 'named' => [], 'actions' => [
                    ['tool' => 'data_api', 'api' => 'github', 'filters' => ['text' => 'pdf table', 'language' => ['python'], 'sort' => ['stars']], 'why' => 'GitHub\'s own search: Python repositories about PDF tables, with their stars, licence and latest release'],
                    ['tool' => 'data_api', 'api' => 'github', 'filters' => ['text' => 'pdf tables', 'language' => ['python'], 'sort' => ['stars']], 'why' => 'the same in the plural, as some descriptions write it'],
                    ['tool' => 'web_search', 'query' => 'python library extract tables from pdf', 'why' => 'lists and comparisons of such libraries'],
                ], 'notes' => []],
                'budget' => ['max_rows' => 30, 'max_credits' => 600],
                'apis' => ['github'],
            ],
            'rag-papers-2023-2025' => [
                'schema' => SourcesMapperTest::PAPERS,
                'sources' => ['entity_type' => 'research paper', 'entity_terms' => ['research papers', 'paper', 'article', 'preprint'], 'serp_lang' => 'en', 'request_language' => 'en'],
                'answer' => ['one_row' => 'a research paper on retrieval-augmented generation for question answering, first published 2023 to 2025', 'named' => [], 'actions' => [
                    ['tool' => 'data_api', 'api' => 'openalex', 'filters' => ['text' => 'retrieval-augmented generation question answering', 'published' => ['from' => '2023-01-01', 'to' => '2025-12-31']],
                        'why' => 'OpenAlex indexes conference and journal papers and preprints with their authors, venue, year and DOI'],
                    ['tool' => 'data_api', 'api' => 'openalex', 'filters' => ['keyword' => ['retrieval-augmented-generation'], 'published' => ['from' => '2023-01-01', 'to' => '2025-12-31']],
                        'why' => 'the works OpenAlex tags with the keyword, the most cited first'],
                    ['tool' => 'data_api', 'api' => 'arxiv', 'filters' => ['phrase' => 'retrieval augmented generation', 'words' => 'question answering', 'submitted' => ['from' => '2023-01-01', 'to' => '2025-12-31']],
                        'why' => 'arXiv holds most of the field\'s preprints'],
                    ['tool' => 'web_search', 'query' => 'retrieval-augmented generation question answering paper', 'why' => 'papers named by surveys and lists'],
                ], 'notes' => []],
                'budget' => ['max_rows' => 30, 'max_credits' => 600],
                'apis' => ['openalex', 'arxiv'],
            ],
            'espresso-youtube-channels' => [
                'schema' => SourcesMapperTest::CHANNELS,
                'sources' => ['entity_type' => 'YouTube channel', 'entity_terms' => ['YouTube channels', 'coffee channel', 'YouTube creator', 'vlog'], 'serp_lang' => 'en', 'request_language' => 'en'],
                'answer' => ['one_row' => 'a YouTube channel mainly about making espresso or coffee at home, with more than 100,000 subscribers', 'named' => [], 'actions' => [
                    ['tool' => 'data_api', 'api' => 'youtube', 'filters' => ['text' => 'home espresso'], 'why' => 'YouTube\'s own channel search, with each channel\'s subscribers and country'],
                    ['tool' => 'web_search', 'query' => 'best home espresso youtube channels', 'why' => 'lists of such channels'],
                ], 'notes' => []],
                'budget' => ['max_rows' => 30, 'max_credits' => 500],
                'apis' => ['youtube'],
            ],
        ];
    }

    /** The tapes that answer a case's data APIs (GitHub's releases not recorded answered 404: none). */
    public static function transport(string $case): TapeTransport
    {
        $http = new TapeTransport(...self::all()[$case]['apis']);
        return $case === 'pdf-table-libraries' ? $http->otherwise('#/releases/latest$#', new \App\Lib\Harvester\Http\HttpResponse(404, '{"message":"Not Found"}')) : $http;
    }
}
