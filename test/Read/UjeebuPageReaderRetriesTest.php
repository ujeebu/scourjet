<?php

declare(strict_types=1);

namespace App\Test\Read;

use App\Lib\Engine\Access\ReadError;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Read\ReadFailed;
use App\Lib\Harvester\Read\RecipeFieldMapper;
use App\Lib\Harvester\Read\UjeebuPageReader;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * The parked read_retries in the page reader: a read that failed for a passing reason is read again once after a pause,
 * with the same options; a rendered page that is a JavaScript app's shell is read again once with a wait, and still a shell
 * it fails as app_shell. Each said once per host, its credits counted; off, every read is as before.
 */
final class UjeebuPageReaderRetriesTest extends TestCase
{
    use CommittedSwitches;

    private const NO_ANSWER = '{"error":"The URL could not be fetched: the site did not answer","success":false}';

    private ArrayHttpTransport $http;
    private CostMeter $meter;
    /** @var list<int> the pauses the reader took, in ms */
    private array $paused = [];

    protected function setUp(): void
    {
        $this->clearSwitches();
        // read_retries on, fail_fast_reads off (both on as committed): the retries as they were built.
        $this->parked(['read_retries'], ['fail_fast_reads']);
        $this->http = new ArrayHttpTransport();
        $this->meter = new CostMeter();
        $this->paused = [];
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    private function reader(Llm $llm, string $knowledge = 'read'): UjeebuPageReader
    {
        $k = UjeebuKnowledge::load(sys_get_temp_dir() . '/sj_no_sync_' . bin2hex(random_bytes(3)), __DIR__ . '/../fixtures/knowledge/' . $knowledge);
        $uj = new UjeebuProvider($this->http, $this->meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0);
        $r = new UjeebuPageReader($uj, $k, new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null), null, $this->meter);
        $r->usePause(function (int $ms): void { $this->paused[] = $ms; });
        return $r;
    }

    /** @return list<Field> */
    private function schema(): array
    {
        return [new Field('name'), new Field('company'), new Field('location')];
    }

    private static function md(string $markdown, int $credits = 10): HttpResponse
    {
        return new HttpResponse(200, (string) json_encode(['markdown' => $markdown]), ['Ujb-credits' => (string) $credits]);
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/../fixtures/read/app-shell/' . $name);
    }

    /** @return array<string, string> the query of the request $i, decoded */
    private function query(int $i): array
    {
        parse_str((string) parse_url($this->http->requested[$i], PHP_URL_QUERY), $q);
        return array_map('strval', $q);
    }

    public function test_a_site_that_did_not_answer_is_read_again_once_after_a_pause_with_the_same_options(): void
    {
        $this->http->on('/markdown', new HttpResponse(400, self::NO_ANSWER, ['Ujb-credits' => '0']))->on('/markdown', self::md('Dr A, Lille', 5));
        $reader = $this->reader((new FakeLlm())->pushExtract(['rows' => [['name' => 'Dr A'], ['name' => 'Dr B']]])->pushExtract(['rows' => []]));

        $out = $reader->read('https://www.etenders.example/list?id=1', $this->schema(), 'listing');

        $this->assertCount(2, $this->http->requested);
        $this->assertSame($this->http->requested[0], $this->http->requested[1], 'the same options');
        $this->assertSame([3000], $this->paused, 'after the pause reads.retry_pause_ms says');
        $this->assertSame(['Dr A', 'Dr B'], array_column($out['entries'], 'name'));
        $this->assertSame(5, $out['credits'], 'its credits counted as every read');
        $this->assertCount(1, $out['notices']);
        $this->assertStringContainsString('www.etenders.example', $out['notices'][0]);
        $this->assertStringContainsString('the site did not answer', $out['notices'][0]);
        $this->assertStringContainsString('read again once', $out['notices'][0]);

        // The host's next page that does not answer is read again too, said once per host.
        $this->http->on('/markdown', new HttpResponse(400, self::NO_ANSWER))->on('/markdown', self::md('Dr C'));
        $reader2 = $reader->read('https://www.etenders.example/list?id=2', $this->schema(), 'listing');
        $this->assertCount(4, $this->http->requested);
        $this->assertSame([], $reader2['notices'], 'said once per host');
    }

    public function test_a_second_failure_is_final_with_what_was_tried(): void
    {
        $this->http->on('/markdown', new HttpResponse(400, self::NO_ANSWER, ['Ujb-credits' => '1']))
            ->on('/markdown', new HttpResponse(400, self::NO_ANSWER, ['Ujb-credits' => '1']))
            ->on('/markdown', self::md('never asked'));
        $llm = new FakeLlm();
        try {
            $this->reader($llm)->read('https://slow.example/list', $this->schema(), 'listing');
            $this->fail('two failures: the read fails');
        } catch (ReadFailed $e) {
            $this->assertStringContainsString('the site did not answer', $e->getMessage());
            $this->assertSame(ReadError::TIMEOUT, ReadError::of($e->getMessage())?->reason, 'counted in the read facts as before');
            $this->assertStringContainsString('read again once', $e->notices[0] ?? '', 'what was tried reaches the events');
        }
        $this->assertCount(2, $this->http->requested, 'one retry, never more');
        $this->assertSame(2, $this->meter->total(), 'both calls counted');
        $this->assertCount(0, $llm->calls);
    }

    public function test_a_bare_could_not_be_fetched_and_a_timeout_get_their_retry(): void
    {
        foreach (['{"error":"The URL could not be fetched","success":false}', '{"error":"The URL could not be fetched: the site answered 504"}'] as $body) {
            $this->setUp();
            $this->http->on('/markdown', new HttpResponse(400, $body))->on('/markdown', self::md('Dr A'));
            $out = $this->reader((new FakeLlm())->pushExtract(['rows' => [['name' => 'Dr A'], ['name' => 'Dr B']]]))->read('https://docs.example/report', $this->schema(), 'listing');
            $this->assertCount(2, $this->http->requested, $body);
            $this->assertCount(2, $out['entries'], $body);
        }
    }

    public function test_limits_payment_a_gone_page_our_errors_and_the_budget_are_never_retried(): void
    {
        foreach ([
            [400, '{"error":"The URL could not be fetched: the site answered 429","success":false}'],
            [402, '{"message":"Payment required: not enough credits"}'],
            [400, '{"error":"The URL could not be fetched: the site answered 404","success":false}'],
            [400, '{"success": false, "error": "Invalid URL"}'],
        ] as [$status, $body]) {
            $this->setUp();
            $this->http->on('/markdown', new HttpResponse($status, $body))->on('/markdown', self::md('never asked'));
            try {
                // A host the site guides know: no proxy step-up (a site's 429 is a block on an unknown host).
                $this->reader(new FakeLlm(), 'shell')->read('https://app.test/search?q=x', $this->schema(), 'listing');
            } catch (\RuntimeException) {
            }
            $this->assertCount(1, $this->http->requested, $body);
            $this->assertSame([], $this->paused, $body);
        }
        // The pass's credit cap refuses the read before it is sent: nothing is retried.
        $this->setUp();
        $this->meter->capAt(3);
        try {
            $this->reader(new FakeLlm())->read('https://known.example/list', $this->schema(), 'listing');
            $this->fail('the cap refuses it');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('credit cap', $e->getMessage());
        }
        $this->assertSame([], $this->http->requested);
        $this->assertSame([], $this->paused);
    }

    public function test_off_a_site_that_did_not_answer_fails_at_once_as_before(): void
    {
        $this->parked([], ['read_retries', 'fail_fast_reads']);
        $this->http->on('/markdown', new HttpResponse(400, self::NO_ANSWER))->on('/markdown', self::md('never asked'));
        try {
            $this->reader(new FakeLlm())->read('https://slow.example/list', $this->schema(), 'listing');
            $this->fail('the failure is thrown');
        } catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(ReadFailed::class, $e);
            $this->assertStringContainsString('the site did not answer', $e->getMessage());
        }
        $this->assertCount(1, $this->http->requested);
        $this->assertSame([], $this->paused);
    }

    public function test_an_app_shell_is_read_again_with_a_wait_and_its_hosts_next_pages_start_with_it(): void
    {
        $this->http->on('/markdown', self::md(self::fixture('ted-default.md')))->on('/markdown', self::md(self::fixture('listing.md')))
            ->on('/markdown', self::md(self::fixture('listing.md')));
        $llm = (new FakeLlm())->pushExtract(['rows' => [['name' => 'Cloud hosting framework'], ['name' => 'Help desk services']]])
            ->pushExtract(['rows' => [['name' => 'Network renewal'], ['name' => 'Records software']]]);
        $reader = $this->reader($llm);

        $out = $reader->read('https://ted.example/en/search/result?q=CPV:72', $this->schema(), 'listing');

        $this->assertCount(2, $this->http->requested);
        $this->assertArrayNotHasKey('wait', $this->query(0), 'the first read as always');
        $this->assertSame(['5000', '1'], [$this->query(1)['wait'] ?? null, $this->query(1)['js'] ?? null], 'read again with js and a wait (reads.shell_wait_ms)');
        $this->assertSame(['Cloud hosting framework', 'Help desk services'], array_column($out['entries'], 'name'));
        $this->assertSame(20, $out['credits'], 'both reads counted');
        $this->assertCount(1, $out['notices']);
        $this->assertStringContainsString('JavaScript app', $out['notices'][0]);
        $this->assertStringContainsString('waiting 5 s', $out['notices'][0]);
        $this->assertCount(1, $llm->calls, 'the shell itself is never read by the AI');

        $reader->read('https://ted.example/en/search/result?q=CPV:72&page=2', $this->schema(), 'listing');
        $this->assertCount(3, $this->http->requested, 'one read for the next page');
        $this->assertSame('5000', $this->query(2)['wait'] ?? null, 'the host now starts with the wait');
    }

    public function test_still_a_shell_after_the_wait_fails_as_an_app_shell_and_the_host_is_not_waited_for_again(): void
    {
        $this->http->on('/markdown', self::md(self::fixture('ted-default.md')))->on('/markdown', self::md(self::fixture('ted-wait.md')))
            ->on('/markdown', self::md(self::fixture('ted-default.md')))->on('/markdown', self::md('never asked'));
        $llm = new FakeLlm();
        $reader = $this->reader($llm);
        try {
            $reader->read('https://ted.example/en/search/result?q=CPV:72', $this->schema(), 'listing');
            $this->fail('a shell gives no page');
        } catch (ReadFailed $e) {
            $this->assertSame(ReadError::APP_SHELL, ReadError::of($e->getMessage())?->reason, $e->getMessage());
            $this->assertStringContainsString('waiting 5 s', $e->getMessage());
            $this->assertStringContainsString('JavaScript app', $e->notices[0] ?? '');
        }
        $this->assertCount(2, $this->http->requested);
        $this->assertCount(0, $llm->calls);

        try {
            $reader->read('https://ted.example/en/search/result?q=CPV:48', $this->schema(), 'listing');
            $this->fail('still a shell');
        } catch (ReadFailed $e) {
            $this->assertSame(ReadError::APP_SHELL, ReadError::of($e->getMessage())?->reason);
        }
        $this->assertCount(3, $this->http->requested, 'its wait read was a shell too: not paid for again in the pass');
    }

    public function test_the_site_guides_selector_is_waited_for_and_its_longer_wait_wins(): void
    {
        $this->http->on('/markdown', self::md(self::fixture('ted-default.md')))->on('/markdown', self::md(self::fixture('listing.md')));
        $this->reader((new FakeLlm())->pushExtract(['rows' => []]), 'shell')->read('https://app.test/search?q=x', $this->schema(), 'listing');
        $this->assertSame(['5000', '#results .row'], [$this->query(1)['wait'] ?? null, $this->query(1)['wait_for_selector'] ?? null]);

        $this->setUp();
        $this->http->on('/markdown', self::md(self::fixture('ted-default.md')))->on('/markdown', self::md(self::fixture('listing.md')));
        $this->reader((new FakeLlm())->pushExtract(['rows' => []]), 'shell')->read('https://slowapp.test/search?q=x', $this->schema(), 'listing');
        $this->assertSame('8000', $this->query(1)['wait'] ?? null, "the guide's own wait, longer");
        $this->assertArrayNotHasKey('wait_for_selector', $this->query(1));
    }

    public function test_a_records_own_page_is_read_again_only_with_a_marker(): void
    {
        // A short record page of chrome is often real: no marker, no retry.
        $this->http->on('/markdown', self::md(self::fixture('ted-default.md')));
        $this->reader((new FakeLlm())->pushExtract(['name' => 'x']))->read('https://ted.example/en/notice/1', $this->schema(), 'record');
        $this->assertCount(1, $this->http->requested);

        $this->setUp();
        $this->http->on('/markdown', self::md("[Home](/) [Notices](/notices)\n\nLoading...\n"))->on('/markdown', self::md("# Cleaning services\n\nBuyer: City of Lille\n\nDeadline: 2026-12-14\n\nValue: EUR 120,000\n"));
        $out = $this->reader((new FakeLlm())->pushExtract(['name' => 'Cleaning services']))->read('https://ted.example/en/notice/2', $this->schema(), 'record');
        $this->assertCount(2, $this->http->requested);
        $this->assertSame('5000', $this->query(1)['wait'] ?? null);
        $this->assertSame('Cleaning services', $out['entries'][0]['name'] ?? null);
    }

    public function test_off_a_shell_is_read_as_before(): void
    {
        $this->parked([], ['read_retries', 'fail_fast_reads']);
        $this->http->on('/markdown', self::md(self::fixture('ted-default.md')));
        $llm = (new FakeLlm())->pushExtract(['rows' => []]);

        $out = $this->reader($llm)->read('https://ted.example/en/search/result?q=CPV:72', $this->schema(), 'listing');

        $this->assertCount(1, $this->http->requested);
        $this->assertSame([], $out['entries']);
        $this->assertCount(1, $llm->calls);
    }
}
