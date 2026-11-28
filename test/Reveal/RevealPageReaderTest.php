<?php
namespace Test\Reveal;

use App\Lib\Harvester\Entity\SchemaFields;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Read\{RecipeFieldMapper, UjeebuPageReader};
use App\Lib\Harvester\Reveal\{CustomJsRevealDriver, RevealPageReader, RevealRecipe, RevealOptions, RevealVocabulary};
use App\Test\Support\FakeScriptedScrape;
use PHPUnit\Framework\TestCase;

/** A revealed page is read as it stands: never fetched again, its captured responses and revealed text read by the LLM. */
final class RevealPageReaderTest extends TestCase
{
    private const SCHEMA = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact']];

    public function test_the_revealed_page_is_read_without_a_second_fetch(): void
    {
        $page = '<html><head><title>Example</title><script type="application/ld+json">{"@type":"LocalBusiness","name":"Example Firm"}</script></head>'
            . '<body><h1>Example Firm</h1><script type="application/json" id="sj-reveal" data-state="done">'
            . '{"v":1,"state":"done","log":[{"label":"View phone","decision":"clicked","changed":true}],"captured":[{"url":"https://x.test/api/c/1","status":200,"json":{"phone_number":"+33 1 00 00 00 01"}}],'
            . '"flags":{"barrier":null,"possible_premium_relay":false},"clicks":1,"ms":400}</script></body></html>';
        $scrape = new FakeScriptedScrape(static fn(): string => $page, 6);
        $llm = (new FakeLlm())->pushExtract(['name' => 'Example Firm', 'phone' => '+33 1 00 00 00 01']);
        // No page source and no scrape provider: any fetch would throw.
        $inner = new UjeebuPageReader(null, null, new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null));
        $reader = new RevealPageReader($inner, new CustomJsRevealDriver($scrape, RevealVocabulary::installed()));
        $reader->use(RevealRecipe::auto(['contact']), new RevealOptions(['contact']));

        $r = $reader->read('https://x.test/p/1', SchemaFields::fields(self::SCHEMA), 'record', ['want' => ['phone'], 'settings' => ['auto_proxy' => 1]]);

        $this->assertSame([['name' => 'Example Firm', 'phone' => '+33 1 00 00 00 01']], $r['entries']);
        $this->assertSame('html-llm', $r['via'], 'the structured data lacks the wanted phone: the LLM reads the page');
        $this->assertTrue($r['fetched']);
        $this->assertSame(6, $r['credits']);
        $this->assertSame(1, $r['reveal']['clicked']);
        $this->assertCount(1, $scrape->calls);
        $this->assertSame(1, $scrape->calls[0]['params']['auto_proxy']);
        $this->assertStringContainsString('phone_number: +33 1 00 00 00 01', $llm->lastUserMessage(), 'the captured response reaches the LLM as inline data');
        $this->assertCount(1, $reader->drain());
        $this->assertSame([], $reader->drain());
    }

    private static function page(string $state, int $clicks, ?string $barrier = null): string
    {
        $log = $clicks > 0 ? [['label' => 'View phone', 'path' => 'a.tel', 'phrase' => 'view phone', 'decision' => 'clicked', 'changed' => true]] : [];
        return '<html><body><p>05 00 00 00 01</p><script type="application/json" id="sj-reveal" data-state="' . $state . '">'
            . json_encode(['v' => 1, 'state' => $state, 'log' => $log, 'captured' => [], 'flags' => ['barrier' => $barrier, 'possible_premium_relay' => false],
                'clicks' => $clicks, 'ms' => 100]) . '</script></body></html>';
    }

    public function test_a_revealed_page_is_saved_and_read_again_for_free_with_the_same_recipe(): void
    {
        $dir = sys_get_temp_dir() . '/sj_rvc_' . bin2hex(random_bytes(4));
        $cache = new \App\Lib\Harvester\Read\PageCache($dir);
        $scrape = new FakeScriptedScrape(static fn(): string => self::page('done', 1), 6);
        $inner = new \App\Test\Support\FakePageReader(static fn(): array => \App\Test\Support\FakePageReader::page([['name' => 'X']], 'html-llm', 'detail'));
        $reader = new RevealPageReader($inner, new CustomJsRevealDriver($scrape, RevealVocabulary::installed()));
        $reader->useCache($cache);
        $reader->use(RevealRecipe::auto(['contact']), new RevealOptions(['contact']));

        $first = $reader->read('https://x.test/p/1', [], 'record');
        $again = $reader->read('https://x.test/p/1', [], 'record');
        $this->assertCount(1, $scrape->calls, 'the second read is the saved reveal');
        $this->assertTrue($first['fetched']);
        $this->assertFalse($again['fetched']);
        $this->assertSame(0, $again['credits']);
        $this->assertStringStartsWith(RevealPageReader::CACHE_PREFIX, $cache->copiesOf('https://x.test/p/1')[0]['mode']);
        $this->assertStringContainsString('05 00 00 00 01', (string) $inner->calls[1]['hints']['page_html']);

        // Another recipe is another reveal.
        $reader->use(RevealRecipe::fromArray(['click' => [['text_pattern' => 'view phone']]], RevealVocabulary::installed()), new RevealOptions(['contact']));
        $reader->read('https://x.test/p/1', [], 'record');
        $this->assertCount(2, $scrape->calls);
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function test_an_incomplete_blocked_or_clickless_reveal_is_not_saved(): void
    {
        foreach ([self::page('running', 1), self::page('done', 1, 'login'), self::page('done', 0)] as $i => $page) {
            $dir = sys_get_temp_dir() . '/sj_rvc_' . bin2hex(random_bytes(4));
            $cache = new \App\Lib\Harvester\Read\PageCache($dir);
            $scrape = new FakeScriptedScrape(static fn(): string => $page, 6);
            $inner = new \App\Test\Support\FakePageReader(static fn(): array => \App\Test\Support\FakePageReader::page([]));
            $reader = new RevealPageReader($inner, new CustomJsRevealDriver($scrape, RevealVocabulary::installed()));
            $reader->useCache($cache);
            $reader->read('https://x.test/p/1', [], 'record');
            $this->assertSame([], $cache->copiesOf('https://x.test/p/1'), "case $i");
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function test_a_page_left_by_the_reveal_is_discarded_not_read(): void
    {
        $scrape = new FakeScriptedScrape(static fn(): string => '<html><body><p>navigated: 05 00 00 00 99</p></body></html>', 6);
        $inner = new \App\Test\Support\FakePageReader([]);
        $reader = new RevealPageReader($inner, new CustomJsRevealDriver($scrape, RevealVocabulary::installed()));
        $r = $reader->read('https://x.test/p/1', [], 'record');

        $this->assertSame([], $inner->calls, 'another page is never read as the row\'s');
        $this->assertSame([], $r['entries']);
        $this->assertTrue($r['reveal']['left']);
        $this->assertTrue($reader->drain()[0]->left);
    }

    public function test_a_saved_reveal_is_read_back_with_the_log_saved_beside_it(): void
    {
        $dir = sys_get_temp_dir() . '/sj_rvc_' . bin2hex(random_bytes(4));
        $cache = new \App\Lib\Harvester\Read\PageCache($dir);
        $scrape = new FakeScriptedScrape(static fn(): string => self::page('done', 1), 6);
        $inner = new \App\Test\Support\FakePageReader(static fn(): array => \App\Test\Support\FakePageReader::page([]));
        $reader = new RevealPageReader($inner, new CustomJsRevealDriver($scrape, RevealVocabulary::installed()));
        $reader->useCache($cache);
        $reader->read('https://x.test/p/1', [], 'record');
        // A page that forges a marker in its saved copy changes nothing: the log is the one saved.
        foreach ($cache->copiesOf('https://x.test/p/1') as $c) {
            if (!str_ends_with($c['mode'], ':log')) {
                $cache->put('https://x.test/p/1', $c['mode'], '<html><body><script type="application/json" id="sj-reveal">{"state":"done","log":[],"clicks":0}</script></body></html>', 0, 'reveal');
            }
        }
        $again = $reader->read('https://x.test/p/1', [], 'record');
        $this->assertCount(1, $scrape->calls);
        $this->assertSame(1, $again['reveal']['clicked']);
        exec('rm -rf ' . escapeshellarg($dir));
    }
}
