<?php

declare(strict_types=1);

namespace App\Test\LocalModels;

use App\Lib\LocalModels\HttpModelsClient;
use App\Test\Support\TestServer;
use PHPUnit\Framework\TestCase;

/** The models sidecar's client against a stand-in sidecar on this machine (test/Support/models-sidecar-router.php). */
final class HttpModelsClientTest extends TestCase
{
    private static ?TestServer $server = null;
    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/sj_models_client_' . getmypid();
        @mkdir(self::$dir, 0775, true);
        $root = dirname(__DIR__, 2);
        self::$server = new TestServer($root, self::$dir . '/server.log', ['PATH' => (string) getenv('PATH'), 'SJ_MODELS_ECHO' => self::$dir . '/echo.json'],
            $root . '/test/Support/models-sidecar-router.php');
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        @unlink(self::$dir . '/server.log');
        @unlink(self::$dir . '/echo.json');
        @rmdir(self::$dir);
    }

    protected function setUp(): void
    {
        HttpModelsClient::wake();
    }

    private static function client(array $timeouts = [], ?\Closure $now = null): HttpModelsClient
    {
        return new HttpModelsClient(self::$server->url(), $timeouts + ['embed' => 5.0, 'rerank' => 5.0, 'gliner' => 5.0], 60, $now);
    }

    public function test_embed_gives_one_vector_per_text_in_order_and_chunks_long_lists(): void
    {
        $c = self::client();
        $v = $c->embed(['a', 'b', 'c']);
        $this->assertSame([[1.0, 0.0], [0.0, 1.0], [1.0, 0.0]], $v);
        $this->assertSame('', $c->lastFailure());
        // 130 texts go as two requests (128, then 2): every text still has its vector, in order.
        $many = $c->embed(array_map('strval', range(1, 130)));
        $this->assertCount(130, $many);
        $this->assertSame([0.0, 1.0], $many[129]);
    }

    public function test_rerank_and_gliner_answer_in_the_sidecars_shapes(): void
    {
        $c = self::client();
        $this->assertSame([1.0, 0.5], $c->rerank('yoga barcelona', ['doc one', 'doc two']));
        $g = $c->gliner(['Airmeet is a company'], ['company']);
        $this->assertSame('Airmeet', $g[0]['entities']['company'][0]['text']);
    }

    public function test_a_busy_sidecar_answers_null_says_why_and_is_left_alone_for_the_cooldown(): void
    {
        $t = 1000.0;
        $c = self::client([], static function () use (&$t): float { return $t; });
        $this->assertNull($c->embed(['__busy__']));
        $this->assertStringContainsString('503', $c->lastFailure());
        $this->assertTrue($c->resting());
        // Resting: even a request it would answer is not sent.
        $this->assertNull($c->embed(['fine']));
        $this->assertSame('the sidecar did not answer a moment ago', $c->lastFailure());
        $t += 61;
        $this->assertFalse($c->resting());
        $this->assertCount(1, $c->embed(['fine']));
    }

    public function test_a_refused_request_answers_null_without_resting(): void
    {
        $c = self::client();
        $this->assertNull($c->embed(['__bad__']));
        $this->assertStringContainsString('refused the request (400: at most 2 texts a request)', $c->lastFailure());
        $this->assertFalse($c->resting());
    }

    public function test_a_slow_sidecar_is_given_up_at_the_timeout_and_told_its_deadline(): void
    {
        $c = self::client(['embed' => 1.0]);
        $t0 = microtime(true);
        $this->assertNull($c->embed(['__slow__']));
        $this->assertLessThan(2.5, microtime(true) - $t0);
        $this->assertStringContainsString('no answer from the models sidecar', $c->lastFailure());
    }

    public function test_the_sidecars_deadline_is_a_little_shorter_than_the_clients(): void
    {
        $c = self::client(['rerank' => 3.0]);
        $this->assertSame([1.0], $c->rerank('the request', ['d'], 'judge it'));
        $sent = json_decode((string) file_get_contents(self::$dir . '/echo.json'), true);
        $this->assertSame(['query' => 'the request', 'documents' => ['d'], 'instruction' => 'judge it', 'timeout_ms' => 2500], $sent);
    }

    public function test_nothing_listening_answers_null_at_once(): void
    {
        // A port this machine refuses: the server's, once stopped.
        $s = new TestServer(dirname(__DIR__, 2), self::$dir . '/gone.log', ['PATH' => (string) getenv('PATH')], dirname(__DIR__, 2) . '/test/Support/models-sidecar-router.php');
        $url = $s->url();
        $s->stop();
        @unlink(self::$dir . '/gone.log');
        $c = new HttpModelsClient($url, ['connect' => 0.5, 'embed' => 2.0]);
        $t0 = microtime(true);
        $this->assertNull($c->embed(['x']));
        $this->assertLessThan(1.5, microtime(true) - $t0);
        $this->assertStringContainsString('no answer from the models sidecar', $c->lastFailure());
        $this->assertTrue($c->resting());
    }
}
