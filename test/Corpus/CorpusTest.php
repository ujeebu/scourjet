<?php
namespace App\Test\Corpus;

use App\Lib\Harvester\Corpus\Corpus;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmAnswer, LlmCall, LlmReplay, SearchCall, Usage};
use App\Lib\Harvester\Read\PageCache;
use App\Test\Eval\PublicSets;
use PHPUnit\Framework\TestCase;

/**
 * The offline corpus: what live runs read and were answered, kept by request (the first answer of a request kept, never a
 * second), written by the live paths themselves when one is configured, never by a replay.
 */
final class CorpusTest extends TestCase
{
    private string $dir;
    private string|false $env;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_corpus_' . bin2hex(random_bytes(4));
        $this->env = getenv(Corpus::ENV);
    }

    protected function tearDown(): void
    {
        putenv($this->env === false ? Corpus::ENV : Corpus::ENV . '=' . $this->env);
        ActiveLlmTape::swap(null);
        PublicSets::removeTree($this->dir);
        PublicSets::removeTree("$this->dir-cache");
    }

    private function call(string $page = 'Dr. Amal Benali - +212 537 000 001', string $system = 'Extract rows.'): LlmCall
    {
        return new LlmCall('extract', 'claude-haiku-5-5', 'extract', [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => "PAGE TEXT:\n$page"]],
            ['type' => 'object', 'properties' => ['rows' => ['type' => 'array']]], [], 'LlmExtractor');
    }

    public function test_a_page_is_kept_once_per_url_and_read_mode_and_never_a_block_page(): void
    {
        $c = new Corpus($this->dir);
        $this->assertTrue($c->keepPage('https://a.test/list', 'markdown', '# A list of dentists in Rabat', 5, 1000, 'run-1'));
        $this->assertFalse($c->keepPage('https://a.test/list', 'markdown', '# Another copy, later', 5, 2000, 'run-2'), 'the first copy of a request stays');
        $this->assertTrue($c->keepPage('https://a.test/list', 'markdown;js', '# Rendered', 10, 3000));
        $this->assertFalse($c->keepPage('https://b.test/', 'markdown', 'Access denied', 0, 1000), 'a block page is no page');
        $copies = $c->pageCopies('https://a.test/list');
        $this->assertSame(['markdown', 'markdown;js'], array_column($copies, 'mode'));
        $this->assertSame('# A list of dentists in Rabat', $copies[0]['body']);
        $this->assertSame([5, 1000, 'run-1'], [$copies[0]['credits'], $copies[0]['read_at'], $copies[0]['source']]);
        $this->assertSame([], $c->pageCopies('https://b.test/'));
    }

    public function test_a_provider_answer_is_kept_by_its_request_and_found_by_what_it_searches_but_a_failure_is_not_kept(): void
    {
        $c = new Corpus($this->dir);
        $call = new SearchCall('ujeebu-prod', 'GET', '/serp', ['search' => 'dentists Rabat', 'lang' => 'fr', 'api_key' => 'secret-1234567']);
        $this->assertTrue($c->keepProviderAnswer($call, new HttpResponse(200, '{"organic_results":[{"link":"https://a.test/list"}]}', ['Ujb-credits' => '5'])));
        $this->assertFalse($c->keepProviderAnswer($call, new HttpResponse(200, '{"organic_results":[]}')), 'one answer a request');
        $kept = $c->provider($call->key());
        $this->assertSame('https://a.test/list', $kept['response']['parsed']['organic_results'][0]['link']);
        $this->assertArrayNotHasKey('api_key', $kept['params'], 'no credential is kept');
        $other = new SearchCall('ujeebu-prod', 'GET', '/serp', ['search' => 'Dentists Rabat ', 'lang' => 'en']);
        $this->assertNull($c->provider($other->key()));
        $this->assertSame($call->key(), $c->providerByQuery(LlmReplay::searchQueryKey($other->endpoint, $other->params(), $other->body()))['key']);
        foreach ([500, 429] as $status) {
            $failed = new SearchCall('ujeebu-prod', 'GET', '/serp', ['search' => "q$status"]);
            $this->assertFalse($c->keepProviderAnswer($failed, new HttpResponse($status, 'busy')));
        }
    }

    public function test_a_failed_page_read_is_kept_with_its_raw_answer_once_per_request_and_answer(): void
    {
        $c = new Corpus($this->dir);
        $read = new SearchCall('ujeebu-prod', 'GET', '/markdown', ['url' => 'https://blocked.test/', 'js' => 0]);
        $refused = new HttpResponse(400, '{"error":"The URL could not be fetched: the site answered 403","success":false}', ['Content-Type' => 'application/json']);
        $this->assertTrue($c->keepReadFailure($read, $refused));
        $this->assertFalse($c->keepReadFailure($read, $refused), 'the same request with the same answer once');
        $this->assertTrue($c->keepReadFailure($read, null, new \RuntimeException('Operation timed out after 60000 milliseconds')));
        $f = $c->failures('https://blocked.test/');
        $this->assertCount(2, $f);
        $this->assertSame(400, $f[0]['response']['status']);
        $this->assertSame('The URL could not be fetched: the site answered 403', $f[0]['response']['parsed']['error']);
        $this->assertSame('Operation timed out after 60000 milliseconds', $f[1]['error']['message']);
        $this->assertSame([$read->key(), $read->key()], array_column($f, 'key'));
        $this->assertCount(2, iterator_to_array($c->allFailures(), false));
    }

    public function test_an_ai_answer_is_kept_by_its_call_and_found_with_spend_aside_by_its_content_and_by_its_shape(): void
    {
        $c = new Corpus($this->dir);
        $call = $this->call();
        $answer = LlmAnswer::of('{"rows":[{"name":"Dr. Amal Benali"}]}', ['rows' => [['name' => 'Dr. Amal Benali']]], new Usage(100, 20), 'claude-haiku-5-5');
        $this->assertTrue($c->keepAnswer($call, $answer));
        $this->assertFalse($c->keepAnswer($call, $answer), 'one answer a call');
        $this->assertSame('Dr. Amal Benali', $c->ai($call->key())['answer']['parsed']['rows'][0]['name']);
        $edited = $this->call(system: 'Extract rows, every one.');
        $this->assertNull($c->ai($edited->key()));
        $this->assertSame($call->key(), $c->aiByContent($edited->contentKey())['key'], 'the same page under edited instructions');
        $this->assertSame($call->key(), $c->aiByVolatile($call->volatileKey())['key']);
        $this->assertSame([$call->key()], $c->aiKeysOfShape('extract', 'extract', LlmCall::schemaFingerprint($call->schema)));
        $this->assertFalse($c->keepAnswer($this->call('another page'), LlmAnswer::failed(new \RuntimeException('overloaded'))), 'a failed call is no answer');
        $this->assertSame(1, $c->size()['ai']);
    }

    public function test_the_live_paths_keep_what_they_were_answered_when_a_corpus_is_configured_and_a_replay_keeps_nothing(): void
    {
        putenv(Corpus::ENV . '=' . $this->dir);
        $search = new SearchCall('ujeebu-prod', 'GET', '/serp', ['search' => 'dentists Rabat']);
        SearchCall::through($search, static fn(): HttpResponse => new HttpResponse(200, '{"organic_results":[]}'));
        $read = new SearchCall('ujeebu-prod', 'GET', '/markdown', ['url' => 'https://blocked.test/']);
        SearchCall::page($read, static fn(): HttpResponse => new HttpResponse(400, '{"error":"The URL could not be fetched: the site answered 403"}'));
        SearchCall::page(new SearchCall('ujeebu-prod', 'GET', '/markdown', ['url' => 'https://fine.test/']), static fn(): HttpResponse => new HttpResponse(200, '{"markdown":"# A fine page with enough words"}'));
        (new PageCache("$this->dir-cache/ds1"))->put('https://fine.test/', 'markdown', '# A fine page with enough words', 5, 'markdown');
        $s = (new Corpus($this->dir))->size();
        $this->assertSame([1, 1, 1], [$s['provider'], $s['failures'], $s['pages']], 'the search, the failed read and the saved page (a read that worked is the cache\'s to keep)');

        // A replay is answered from what runs recorded: nothing it is given is kept again.
        ActiveLlmTape::swap(LlmReplay::fromFiles([]));
        $this->assertNull(Corpus::active());
        try {
            SearchCall::through(new SearchCall('ujeebu-prod', 'GET', '/serp', ['search' => 'never kept']), static fn(): HttpResponse => new HttpResponse(200, '{}'));
            $this->fail('a replay never asks the provider');
        } catch (\App\Lib\Harvester\Llm\SearchReplayMiss) {
        }
        (new PageCache("$this->dir-cache/ds2"))->put('https://other.test/', 'markdown', '# Another page with enough words in it', 5, 'markdown');
        ActiveLlmTape::swap(null);
        $this->assertSame($s, (new Corpus($this->dir))->size());
    }

    public function test_the_corpus_is_off_when_none_is_named_and_under_the_suite_a_settings_file_names_none(): void
    {
        putenv(Corpus::ENV . '=');
        $this->assertNull(Corpus::active(), 'set but empty: off (a replay sets it so for its cases)');
        putenv(Corpus::ENV . '=' . $this->dir . '/');
        $this->assertSame($this->dir, Corpus::active()?->dir());
        putenv(Corpus::ENV);
        $storage = "$this->dir/storage";
        mkdir("$storage/settings", 0777, true);
        file_put_contents("$storage/" . Corpus::SETTINGS_FILE, Corpus::ENV . "=$this->dir/from-settings\n");
        $was = getenv('SCOURJET_STORAGE');
        putenv("SCOURJET_STORAGE=$storage");
        try {
            $this->assertSame('1', getenv(\App\Lib\Net\NoNetwork::ENV), 'the suite runs with no network');
            $this->assertNull(Corpus::configuredDir(), 'the suite never writes to a corpus a settings file names');
        } finally {
            putenv($was === false ? 'SCOURJET_STORAGE' : "SCOURJET_STORAGE=$was");
        }
    }

    public function test_a_storage_is_seeded_from_its_recordings_and_saved_pages_with_its_searches(): void
    {
        $s = "$this->dir/storage";
        $ds = 'a1b2c3d4e5f60718';
        foreach (["datasets", "plans/$ds", 'runs', "llm-log/$ds", "cache/$ds"] as $d) { mkdir("$s/$d", 0777, true); }
        file_put_contents("$s/datasets/$ds.json", json_encode(['id' => $ds, 'objective' => 'dentists', 'search' => ['id' => 's1', 'limits' => ['max_rows' => 10]]]));
        file_put_contents("$s/plans/$ds/p1.json", json_encode(['id' => 'p1', 'datasetId' => $ds, 'body' => ['queries' => ['dentists']]]));
        file_put_contents("$s/runs/r1.json", json_encode(['id' => 'r1', 'datasetId' => $ds, 'cycle' => 1, 'summary' => ['search_id' => 's1']]));
        file_put_contents("$s/runs/r2.json", json_encode(['id' => 'r2', 'datasetId' => 'other0000000000', 'cycle' => 1]));
        $call = $this->call();
        $search = new SearchCall('ujeebu-prod', 'GET', '/serp', ['search' => 'dentists']);
        $failed = new SearchCall('ujeebu-prod', 'GET', '/markdown', ['url' => 'https://blocked.test/']);
        $lines = [
            ['type' => 'state', 'state' => ['host_knowledge' => []]],
            ['type' => 'llm', 'key' => $call->key(), 'purpose' => 'extract', 'caller' => 'LlmExtractor', 'model' => $call->model, 'kind' => 'extract', 'messages' => $call->normalisedMessages(),
                'schema' => $call->schema, 'params' => [], 'answer' => ['content' => '{"rows":[]}', 'parsed' => ['rows' => []], 'usage' => [], 'usd' => 0.001, 'error' => null]],
            ['type' => 'search', 'key' => $search->key(), 'provider' => 'ujeebu-prod', 'method' => 'GET', 'path' => '/serp', 'params' => $search->params(), 'body' => null,
                'response' => ['status' => 200, 'credits' => 5, 'parsed' => ['organic_results' => []], 'headers' => []]],
            ['type' => 'page', 'key' => $failed->key(), 'provider' => 'ujeebu-prod', 'method' => 'GET', 'path' => '/markdown', 'params' => $failed->params(), 'body' => null,
                'response' => ['status' => 400, 'credits' => 0, 'parsed' => ['error' => 'The URL could not be fetched: the site answered 403'], 'headers' => []]],
        ];
        file_put_contents("$s/llm-log/$ds/r1.jsonl.gz", implode('', array_map(static fn(array $l): string => (string) gzencode(json_encode($l) . "\n"), $lines)));
        file_put_contents("$s/cache/$ds/" . sha1('https://a.test/') . '-x.json.gz', gzencode((string) json_encode(['url' => 'https://a.test/', 'mode' => 'markdown', 'fetched_at' => 1700000000,
            'credits' => 5, 'via' => 'markdown', 'body' => '# Dentists of Rabat, a list'])));
        $c = new Corpus("$this->dir/corpus");
        $this->assertSame(['searches' => 1, 'pages' => 1, 'provider' => 1, 'failures' => 1, 'ai' => 1], $c->seedStorage($s, 'battery:test'));
        $this->assertSame(['searches' => 1, 'pages' => 0, 'provider' => 0, 'failures' => 0, 'ai' => 0], $c->seedStorage($s, 'battery:test'), 'seeded again: nothing new');
        $kept = (string) $c->search($ds);
        $this->assertFileExists("$kept/dataset.json");
        $this->assertFileExists("$kept/plans/p1.json");
        $this->assertFileExists("$kept/runs/r1.json");
        $this->assertFileDoesNotExist("$kept/runs/r2.json", 'only its own passes');
        $this->assertFileExists("$kept/llm-log/r1.jsonl.gz");
        $this->assertSame('battery:test', json_decode((string) file_get_contents("$kept/source.json"), true)['source']);
        $this->assertSame(1700000000, $c->pageCopies('https://a.test/')[0]['read_at']);
        $this->assertSame(['datasets', 'llm-log', 'plans', 'runs', 'cache'], array_values(array_intersect(['datasets', 'llm-log', 'plans', 'runs', 'cache'], scandir($s))), 'the storage is read, never changed');
    }
}
