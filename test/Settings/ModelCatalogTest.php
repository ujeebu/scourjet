<?php
namespace Test\Settings;

use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Lib\Settings\ModelCatalog;
use PHPUnit\Framework\TestCase;

final class ModelCatalogTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_models_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** Fake transport: answers per URL prefix, records every request with its headers. */
    private function transport(array $answers): HttpTransport
    {
        return new class($answers) implements HttpTransport {
            public array $requests = [];
            public function __construct(private array $answers) {}
            public function get(string $url, array $headers = []): HttpResponse
            {
                $this->requests[] = ['url' => $url, 'headers' => $headers];
                foreach ($this->answers as $prefix => $r) {
                    if (str_starts_with($url, (string) $prefix)) {
                        if ($r instanceof \Throwable) { throw $r; }
                        return $r;
                    }
                }
                throw new \RuntimeException('no answer for ' . $url);
            }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url, $headers); }
        };
    }

    public function test_builtin_list_is_used_until_something_is_fetched(): void
    {
        $c = new ModelCatalog($this->dir, $this->transport([]));
        $this->assertContains('claude-sonnet-4-6', $c->models('anthropic'));
        $this->assertContains(\App\Lib\Settings\Adapters::defaultModel('openai', 'reader'), $c->models('openai'), 'the default models are offered');
        $this->assertContains('llama3.1', $c->models('ollama'));
        $this->assertNull($c->fetchedAt('anthropic'));
        $this->assertTrue($c->isStale('anthropic'));
    }

    public function test_anthropic_fetch_writes_the_cache_with_a_fetched_at_time(): void
    {
        $t = $this->transport(['https://api.anthropic.com/v1/models' => new HttpResponse(200, json_encode(['data' => [
            ['id' => 'claude-new-9', 'type' => 'model'], ['id' => 'claude-haiku-4-5', 'type' => 'model'],
        ], 'has_more' => false]))]);
        $c = new ModelCatalog($this->dir, $t, static fn(): int => 5000);

        $this->assertTrue($c->refresh('anthropic', 'sk-test'));

        $this->assertSame('sk-test', $t->requests[0]['headers']['x-api-key']);
        $this->assertSame('2023-06-01', $t->requests[0]['headers']['anthropic-version']);
        $this->assertSame(['claude-new-9', 'claude-haiku-4-5'], $c->models('anthropic'));
        $file = json_decode((string) file_get_contents($this->dir . '/models-anthropic.json'), true);
        $this->assertSame(5000, $file['fetched_at']);
        $this->assertSame(['claude-new-9', 'claude-haiku-4-5'], $file['models']);
        // A fresh catalog object reads the same cache.
        $this->assertSame(5000, (new ModelCatalog($this->dir, $this->transport([])))->fetchedAt('anthropic'));
    }

    public function test_openai_fetch_keeps_chat_models_only_and_sorts_them(): void
    {
        $t = $this->transport(['https://api.openai.com/v1/models' => new HttpResponse(200, json_encode(['data' => [
            ['id' => 'text-embedding-3-small'], ['id' => 'gpt-4o-mini'], ['id' => 'whisper-1'], ['id' => 'o3-mini'], ['id' => 'gpt-4o'], ['id' => 'dall-e-3'],
        ]]))]);
        $c = new ModelCatalog($this->dir, $t);

        $this->assertTrue($c->refresh('openai', 'sk-o'));

        $this->assertSame('Bearer sk-o', $t->requests[0]['headers']['Authorization']);
        $this->assertSame(['gpt-4o', 'gpt-4o-mini', 'o3-mini'], $c->models('openai'));
    }

    public function test_ollama_fetch_reads_api_tags_from_the_endpoint(): void
    {
        $t = $this->transport(['http://box.local:11434/api/tags' => new HttpResponse(200, json_encode(['models' => [['name' => 'qwen2.5:7b'], ['name' => 'llama3.1:8b']]]))]);
        $c = new ModelCatalog($this->dir, $t);

        $this->assertTrue($c->refresh('ollama', 'http://box.local:11434/'));

        $this->assertSame(['qwen2.5:7b', 'llama3.1:8b'], $c->models('ollama'));
    }

    public function test_a_failed_fetch_keeps_the_last_good_list(): void
    {
        $ok = $this->transport(['https://api.anthropic.com' => new HttpResponse(200, json_encode(['data' => [['id' => 'claude-good-1']]]))]);
        (new ModelCatalog($this->dir, $ok, static fn(): int => 100))->refresh('anthropic', 'k');

        $logged = ini_set('error_log', '/dev/null');
        foreach ([new HttpResponse(401, '{"error":"bad key"}'), new HttpResponse(200, 'not json'), new HttpResponse(200, '{"data":[]}'), new \RuntimeException('timed out')] as $bad) {
            $c = new ModelCatalog($this->dir, $this->transport(['https://api.anthropic.com' => $bad]), static fn(): int => 999999);
            $this->assertFalse($c->refresh('anthropic', 'k'));
            $this->assertSame(['claude-good-1'], $c->models('anthropic'));
            $this->assertSame(100, $c->fetchedAt('anthropic'), 'the fetched-at time is not moved by a failure');
        }
        ini_set('error_log', (string) $logged);
    }

    public function test_refresh_if_stale_skips_a_fresh_cache_and_a_missing_credential(): void
    {
        $t = $this->transport(['https://api.openai.com' => new HttpResponse(200, json_encode(['data' => [['id' => 'gpt-5']]]))]);
        $now = 1000;
        $c = new ModelCatalog($this->dir, $t, function () use (&$now): int { return $now; });

        $this->assertFalse($c->refreshIfStale('openai', ''), 'no key, no fetch');
        $this->assertTrue($c->refreshIfStale('openai', 'k'));
        $now += 86400 - 1;
        $this->assertFalse($c->refreshIfStale('openai', 'k'), 'younger than 24h');
        $now += 2;
        $this->assertTrue($c->refreshIfStale('openai', 'k'), 'older than 24h');
        $this->assertCount(2, $t->requests);
    }

    public function test_credentials_come_from_both_llm_sides_then_the_environment(): void
    {
        $settings = ['llm' => [
            'mode' => 'hosted', 'provider' => 'Anthropic', 'key' => 'sk-a', 'endpoint' => 'http://localhost:11434',
            'fallback' => ['enabled' => true, 'mode' => 'hosted', 'provider' => 'OpenAI', 'key' => 'sk-o'],
        ]];
        $this->assertSame(['anthropic' => 'sk-a', 'openai' => 'sk-o', 'ollama' => ''], ModelCatalog::credentials($settings, []), 'a hosted side\'s stored endpoint is not asked');
        $settings['llm']['fallback'] = ['enabled' => true, 'mode' => 'local', 'endpoint' => 'http://box.local:11434'];
        $this->assertSame('http://box.local:11434', ModelCatalog::credentials($settings, [])['ollama']);
        $this->assertSame(['anthropic' => 'env-a', 'openai' => 'env-o', 'ollama' => ''],
            ModelCatalog::credentials(['llm' => ['mode' => 'local', 'endpoint' => '']], ['ANTHROPIC_API_KEY' => 'env-a', 'OPENAI_API_KEY' => 'env-o']));
    }

    public function test_the_daily_pass_refreshes_every_provider_that_has_a_credential(): void
    {
        $t = $this->transport([
            'https://api.anthropic.com' => new HttpResponse(200, json_encode(['data' => [['id' => 'claude-daily-1']]])),
            'https://api.openai.com'    => new HttpResponse(500, 'down'),
        ]);
        $c = new ModelCatalog($this->dir, $t);
        $workspaces = [
            ['llm' => ['mode' => 'hosted', 'provider' => 'Anthropic', 'key' => 'sk-a']],
            ['llm' => ['mode' => 'hosted', 'provider' => 'OpenAI', 'key' => 'sk-o']],
        ];
        $logged = ini_set('error_log', '/dev/null');
        try {
            $done = $c->refreshAll(ModelCatalog::credentialsAcross($workspaces, []));
        } finally {
            ini_set('error_log', (string) $logged);
        }

        $this->assertSame(['anthropic' => true, 'openai' => false], $done, 'ollama has no endpoint: not asked');
        $this->assertSame(['claude-daily-1'], $c->models('anthropic'));
        $this->assertSame(ModelCatalog::builtin('openai'), $c->models('openai'), 'a failed provider keeps its list');
    }

    public function test_a_failing_provider_is_left_alone_for_an_hour(): void
    {
        $t = $this->transport(['https://api.openai.com' => new HttpResponse(500, 'down')]);
        $now = 1000;
        $c = new ModelCatalog($this->dir, $t, function () use (&$now): int { return $now; });
        $logged = ini_set('error_log', '/dev/null');

        $this->assertTrue($c->isStale('openai'));
        $this->assertFalse($c->refreshIfStale('openai', 'k'));
        $this->assertFalse($c->isStale('openai'), 'just tried: counts as fresh');
        $this->assertFalse($c->refreshIfStale('openai', 'k'));
        $this->assertCount(1, $t->requests);
        $now += ModelCatalog::RETRY_AFTER;
        $this->assertTrue($c->isStale('openai'));
        $c->refreshIfStale('openai', 'k');
        $this->assertCount(2, $t->requests);
        ini_set('error_log', (string) $logged);
    }

    public function test_only_an_http_endpoint_is_fetched_for_ollama(): void
    {
        $t = $this->transport([]);
        $c = new ModelCatalog($this->dir, $t);
        foreach (['file:///etc/passwd', 'gopher://x', 'localhost:11434', 'ftp://h'] as $bad) {
            $this->assertFalse($c->refresh('ollama', $bad));
        }
        $this->assertSame([], $t->requests);
    }
}
