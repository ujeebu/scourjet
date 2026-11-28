<?php
namespace App\Test\Local;

use App\Lib\Local\LocalKeys;
use PHPUnit\Framework\TestCase;

/**
 * What a new search needs before it may start (setup's "Later" leaves it out): an AI and a way to read pages, saved or in the
 * environment, from any provider that gives them. A search provider is not needed to start: the note says what a search does
 * without one.
 */
class LocalKeysTest extends TestCase
{
    private const ENV = ['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'OLLAMA_BASE_URL', 'UJEEBU_PROD_KEY', 'SERPER_API_KEY', 'SCRAPERAPI_KEY', 'SCOURJET_BUILTIN_FETCHER', 'SJ_SETTINGS_ENV'];

    protected function setUp(): void
    {
        foreach (self::ENV as $n) { putenv($n); }
    }

    protected function tearDown(): void
    {
        foreach (self::ENV as $n) { putenv($n); }
    }

    public function test_both_missing_one_missing_and_none(): void
    {
        $this->assertSame(['ai', 'pages'], LocalKeys::missing([]));
        $this->assertSame('New searches start once you choose the AI and add a way to read pages. The demo search stays open.', LocalKeys::notice([])['text']);
        $this->assertSame('/first-run/keys', LocalKeys::notice([])['href']);
        $this->assertSame(['ai'], LocalKeys::missing(['providers' => ['ujeebu' => 'ujb-123456789']]));
        $this->assertStringContainsString('you choose the AI (an Anthropic or OpenAI key, or an OpenAI-compatible endpoint such as a local model).', LocalKeys::notice(['providers' => ['ujeebu' => 'ujb-123456789']])['text']);
        $this->assertSame(['pages'], LocalKeys::missing(['llm' => ['key' => 'sk-ant-x']]));
        $this->assertStringContainsString('a Ujeebu key, or the built-in fetcher', LocalKeys::notice(['llm' => ['key' => 'sk-ant-x']])['text']);
        $this->assertSame([], LocalKeys::missing(['llm' => ['key' => 'sk-ant-x'], 'providers' => ['ujeebu' => 'ujb-1']]));
        $this->assertNull(LocalKeys::notice(['llm' => ['key' => 'sk-ant-x'], 'providers' => ['ujeebu' => 'ujb-1']]));
        $this->assertNull(LocalKeys::searchNote(['llm' => ['key' => 'sk-ant-x'], 'providers' => ['ujeebu' => 'ujb-1']]));
    }

    public function test_every_provider_that_gives_them_counts(): void
    {
        $this->assertSame(['pages'], LocalKeys::missing(['llm' => ['mode' => 'local']]), 'a local model is an AI');
        $this->assertSame(['pages'], LocalKeys::missing(['llm' => ['provider' => 'OpenAI', 'key' => 'sk-oa-1']]), 'an OpenAI key is an AI');
        $this->assertSame([], LocalKeys::missing(['llm' => ['key' => 'k'], 'providers' => ['serper' => 's'], 'fetch' => ['builtin' => true]]), 'search and pages from two providers');
        $this->assertSame(['pages'], LocalKeys::missing(['llm' => ['key' => 'k'], 'providers' => ['serper' => 's']]), 'search alone reads no page');
        $this->assertSame([], LocalKeys::missing(['llm' => ['mode' => 'local'], 'fetch' => ['builtin' => true]]), 'a local model and the built-in fetcher: no key at all');
        $this->assertStringContainsString('reads only the pages its request names', (string) LocalKeys::searchNote(['llm' => ['mode' => 'local'], 'fetch' => ['builtin' => true]]));
    }

    public function test_the_environment_provides_them_too(): void
    {
        putenv('ANTHROPIC_API_KEY=sk-ant-env');
        putenv('UJEEBU_PROD_KEY=ujb-env');
        $this->assertSame([], LocalKeys::missing([]));
        putenv('ANTHROPIC_API_KEY');
        putenv('UJEEBU_PROD_KEY');
        putenv('OPENAI_API_KEY=sk-oa-env');
        putenv('SCOURJET_BUILTIN_FETCHER=1');
        $this->assertSame([], LocalKeys::missing([]));
    }
}
