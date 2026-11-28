<?php
namespace App\Test\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{ArrayHttpTransport, HttpResponse};
use App\Lib\Harvester\Provider\{FallbackSerpProvider, UjeebuProvider};
use App\Lib\Harvester\Service\EngineRunExecutor;
use PHPUnit\Framework\TestCase;

/**
 * Ujeebu forwards a prompt to an answer engine (GET /chatgpt with its web search on, GET /gemini):
 * the reply is the conversation's last assistant or model message, metered as `answer` at the
 * credits Ujeebu bills. The tool policy reads names from it; it is never a row.
 */
final class UjeebuAnswerEngineTest extends TestCase
{
    public function test_a_prompt_is_forwarded_and_the_assistant_s_reply_read(): void
    {
        $http = (new ArrayHttpTransport())->on('/chatgpt', new HttpResponse(200, (string) json_encode(['conversation' => ['messages' => [
            ['role' => 'user', 'content' => 'List up to 5 note-taking apps'], ['role' => 'assistant', 'content' => "Notewell\nInkpad"]]]]), ['Ujb-credits' => '25']));
        $meter = new CostMeter();
        $p = new UjeebuProvider($http, $meter, 'ujeebu-prod', 'http://gw.test', 'ApiKey', 'KEY', 1.0);
        $this->assertSame(['chatgpt', 'gemini', 'ai'], $p->answerEngines(), 'Google\'s AI mode too (a search of type ai)');
        $this->assertSame("Notewell\nInkpad", $p->answer('chatgpt', 'List up to 5 note-taking apps'));
        parse_str((string) parse_url($http->requested[0], PHP_URL_QUERY), $q);
        $this->assertSame('List up to 5 note-taking apps', $q['prompt']);
        $this->assertSame('1', $q['enable_web_search'], 'ChatGPT searches the web for a fresh answer');
        $this->assertStringStartsWith('http://gw.test/chatgpt?', $http->requested[0]);
        $this->assertSame(['answer' => 25], $meter->byStep());
    }

    public function test_gemini_s_model_message_and_other_answer_shapes(): void
    {
        $http = (new ArrayHttpTransport())->on('/gemini', new HttpResponse(200, (string) json_encode(['conversation' => ['messages' => [['role' => 'model', 'content' => 'Zyte']]]])));
        $p = new UjeebuProvider($http, new CostMeter(), 'ujeebu-prod', 'http://gw.test');
        $this->assertSame('Zyte', $p->answer('gemini', 'x'));
        parse_str((string) parse_url($http->requested[0], PHP_URL_QUERY), $q);
        $this->assertArrayNotHasKey('enable_web_search', $q, 'a parameter the endpoint does not take is not sent');
        $this->assertSame('Bright Data', UjeebuProvider::answerText(['answer' => 'Bright Data']));
        $this->assertSame('', UjeebuProvider::answerText(['conversation' => ['messages' => [['role' => 'user', 'content' => 'only the prompt']]]]));
        $this->expectException(\InvalidArgumentException::class);
        $p->answer('another-engine', 'x');
    }

    public function test_the_search_chain_s_answer_engine_is_its_ujeebu_member(): void
    {
        $u = new UjeebuProvider(new ArrayHttpTransport(), new CostMeter(), 'ujeebu-prod', 'http://gw.test');
        $this->assertSame($u, EngineRunExecutor::answerEngine($u));
        $this->assertSame($u, EngineRunExecutor::answerEngine(new FallbackSerpProvider([$u])));
        $this->assertNull(EngineRunExecutor::answerEngine(null));
    }

    public function test_google_s_ai_mode_is_asked_as_a_search_of_type_ai(): void
    {
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, (string) json_encode(['ai_results' => ['answer_text' => "Zyte\nScrapingBee"]]), ['Ujb-credits' => '5']));
        $meter = new CostMeter();
        $p = new UjeebuProvider($http, $meter, 'ujeebu-prod', 'http://gw.test');
        $this->assertSame("Zyte\nScrapingBee", $p->answer('ai', 'List web scraping APIs'));
        parse_str((string) parse_url($http->requested[0], PHP_URL_QUERY), $q);
        $this->assertSame(['search' => 'List web scraping APIs', 'search_type' => 'ai'], $q);
        $this->assertSame(['answer' => 5], $meter->byStep());
    }
}
