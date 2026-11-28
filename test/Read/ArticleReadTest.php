<?php
namespace App\Test\Read;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\{ArrayHttpTransport, HttpResponse};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Read\{RecipeFieldMapper, UjeebuPageReader};
use PHPUnit\Framework\TestCase;

/**
 * An article-shaped row read on its own page (the tool policy's /extract match, hint `article`):
 * the article's text with its title, author and date through /extract, read by the AI; the page's
 * markdown only when /extract finds no article. Without the hint nothing changes.
 */
final class ArticleReadTest extends TestCase
{
    private const ARTICLE = ['article' => ['title' => 'Solid-state cells pass a 1,000-cycle test', 'author' => 'Ada Lane', 'pub_date' => '2026-11-02',
        'site_name' => 'Battery Daily', 'is_article' => 0.94, 'text' => 'A pilot line made cells that kept 90% of their capacity after a thousand cycles. ' . 'The results were published by the team on Monday. ']];

    private static function schema(): array
    {
        return [new Field('title'), new Field('outlet'), new Field('publication_date', 'date')];
    }

    private static function reader(ArrayHttpTransport $http, FakeLlm $llm, CostMeter $meter): UjeebuPageReader
    {
        $uj = new UjeebuProvider($http, $meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0);
        return new UjeebuPageReader($uj, null, new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null), null, $meter);
    }

    public function test_an_article_s_own_page_is_read_from_its_extracted_text_with_its_date(): void
    {
        $a = self::ARTICLE;
        $a['article']['text'] = str_repeat($a['article']['text'], 2);
        $http = (new ArrayHttpTransport())->on('/extract', new HttpResponse(200, (string) json_encode($a), ['Ujb-credits' => '5']));
        $llm = (new FakeLlm())->pushExtract(['title' => 'Solid-state cells pass a 1,000-cycle test', 'outlet' => 'Battery Daily', 'publication_date' => '2026-11-02']);
        $meter = new CostMeter();
        $out = self::reader($http, $llm, $meter)->read('https://news.example.com/cells', self::schema(), 'record', ['article' => true]);
        $this->assertSame('extract-llm', $out['via']);
        $this->assertSame('2026-11-02', $out['entries'][0]['publication_date']);
        $this->assertStringContainsString("Published: 2026-11-02\n", (string) $out['text'], 'the date the reader saw is in the text the value is traced to');
        $this->assertStringContainsString('By Ada Lane', $llm->lastUserMessage());
        $this->assertSame(['extract' => 5], $meter->byStep(), 'one /extract call, no /markdown');
        parse_str((string) parse_url($http->requested[0], PHP_URL_QUERY), $q);
        $this->assertSame('1', $q['pub_date']);
    }

    public function test_a_page_that_is_no_article_and_a_read_without_the_hint_are_read_as_before(): void
    {
        $no = self::ARTICLE;
        $no['article']['is_article'] = 0.1;
        $http = (new ArrayHttpTransport())->on('/extract', new HttpResponse(200, (string) json_encode($no), ['Ujb-credits' => '5']))
            ->on('/markdown', new HttpResponse(200, (string) json_encode(['markdown' => "# Battery Daily\n\nA list of stories."]), ['Ujb-credits' => '10']));
        $llm = (new FakeLlm())->pushExtract(['title' => 'Battery Daily']);
        $out = self::reader($http, $llm, new CostMeter())->read('https://news.example.com/', self::schema(), 'record', ['article' => true]);
        $this->assertSame('markdown-llm', $out['via']);

        $http = (new ArrayHttpTransport())->on('/markdown', new HttpResponse(200, (string) json_encode(['markdown' => "# A story\n\nText."]), ['Ujb-credits' => '10']));
        $llm = (new FakeLlm())->pushExtract(['title' => 'A story']);
        $out = self::reader($http, $llm, new CostMeter())->read('https://news.example.com/story', self::schema(), 'record');
        $this->assertSame('markdown-llm', $out['via']);
        $this->assertStringNotContainsString('/extract', implode(' ', $http->requested), 'no hint: /extract is never called');
    }
}
