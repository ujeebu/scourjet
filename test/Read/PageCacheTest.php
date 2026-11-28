<?php
namespace App\Test\Read;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Entity\GapFiller;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Read\PageCache;
use App\Lib\Harvester\Read\RecipeFieldMapper;
use App\Lib\Harvester\Read\UjeebuPageReader;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Test\Support\ArrayFillStore;
use PHPUnit\Framework\TestCase;

/** Pages a search reads are saved per search, so a re-read or a new column's fill doesn't pay twice. */
final class PageCacheTest extends TestCase
{
    private string $dir;
    private ArrayHttpTransport $http;
    private CostMeter $meter;
    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_pagecache_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->http = new ArrayHttpTransport();
        $this->meter = new CostMeter();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function cache(int $ttlDays = 7, int $maxMb = 200, ?int $notBefore = null): PageCache
    {
        return new PageCache($this->dir . '/cache/ds1', $ttlDays, $maxMb, $notBefore, fn(): int => $this->now);
    }

    private function reader(FakeLlm $llm, ?PageCache $cache): UjeebuPageReader
    {
        $uj = new UjeebuProvider($this->http, $this->meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0);
        $knowledge = UjeebuKnowledge::load(sys_get_temp_dir() . '/sj_no_sync_' . bin2hex(random_bytes(3)), __DIR__ . '/../fixtures/knowledge/read');
        $reader = new UjeebuPageReader($uj, $knowledge, new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null), null, $this->meter);
        $reader->useCache($cache);
        return $reader;
    }

    private function servesMarkdown(string $md, int $credits = 2): void
    {
        $this->http->on('/markdown', new HttpResponse(200, (string) json_encode(['markdown' => $md]), ['Ujb-credits' => (string) $credits]));
    }

    /** @return list<Field> */
    private static function schema(string ...$extra): array
    {
        return array_merge([new Field('name', 'string', role: 'identity'), new Field('phone', 'phone', role: 'contact')],
            array_map(static fn(string $n) => new Field($n, 'email', role: 'contact'), $extra));
    }

    public function test_second_read_of_same_url_and_mode_uses_cache_no_ujeebu_call(): void
    {
        $this->servesMarkdown("# Ann Lee\nPhone +44 20 7946 0018");
        $llm = (new FakeLlm())->pushExtract(['name' => 'Ann Lee', 'phone' => '+44 20 7946 0018'])->pushExtract(['name' => 'Ann Lee', 'phone' => '+44 20 7946 0018']);
        $reader = $this->reader($llm, $this->cache());

        $first = $reader->read('https://dir.test/p/ann', self::schema(), 'record');
        $second = $reader->read('https://dir.test/p/ann', self::schema(), 'record');

        $this->assertCount(1, $this->http->requested, 'the page is paid for once');
        $this->assertSame([2, 0], [$first['credits'], $second['credits']]);
        $this->assertSame([true, false], [$first['fetched'], $second['fetched']], 'a read from the saved copy fetched nothing');
        $this->assertSame('Ann Lee', $second['entries'][0]['name']);
        $saved = $this->cache()->get('https://dir.test/p/ann', 'markdown');
        $this->assertSame([2, 'markdown', $this->now], [$saved['credits'], $saved['via'], $saved['fetched_at']], 'what was paid and how it was read');
        $this->assertStringStartsWith("\x1f\x8b", (string) file_get_contents((string) glob($this->dir . '/cache/ds1/*.json.gz')[0]), 'gzip on disk');

        // Another read mode of the same page is its own entry: a listing reads the full markdown. The answer the record
        // read paid for holds it already (one /markdown answer has both views): it is not paid for again.
        $this->servesMarkdown("# Ann Lee\n- Ann Lee");
        $llm->pushExtract(['rows' => [['name' => 'Ann Lee']]]);
        $reader->read('https://dir.test/p/ann', self::schema(), 'listing');
        $this->assertCount(1, $this->http->requested, 'the full markdown came with the answer already paid for');
        $this->assertNotNull($this->cache()->get('https://dir.test/p/ann', 'markdown-full'), 'saved as its own entry');
    }

    public function test_escalated_copy_is_saved_under_the_escalated_key_and_the_host_remembered(): void
    {
        // An unknown host: the plain call fails to render, the js retry answers.
        $this->http->on('/markdown', new HttpResponse(500, 'render needed'));
        $this->servesMarkdown("# Ann Lee\nPhone +44 20 7946 0018");
        $llm = new FakeLlm();
        foreach (range(1, 3) as $_) { $llm->pushExtract(['name' => 'Ann Lee', 'phone' => '+44 20 7946 0018']); }

        $first = $this->reader($llm, $this->cache())->read('https://spa-unknown.test/p/ann', self::schema(), 'record');

        $this->assertCount(2, $this->http->requested, 'plain, then js');
        $this->assertNull($this->cache()->get('https://spa-unknown.test/p/ann', 'markdown'), 'not under the plain key');
        $this->assertNotNull($this->cache()->get('https://spa-unknown.test/p/ann', 'markdown;js'), 'under the key it was fetched with');
        $this->assertSame(['js' => true], $this->cache()->hostOptions('spa-unknown.test'));
        $this->assertTrue($this->cache()->has('https://spa-unknown.test/p/ann'), 'the fill estimate sees it saved');
        $this->assertTrue($first['fetched']);

        // A new reader (the next pass) reads it from the saved copy: no call.
        $again = $this->reader($llm, $this->cache())->read('https://spa-unknown.test/p/ann', self::schema(), 'record');
        $this->assertCount(2, $this->http->requested, 'the next pass starts with js and finds the saved copy');
        $this->assertSame([false, 'Ann Lee'], [$again['fetched'], $again['entries'][0]['name']]);

        // Another page of the host starts with js at once: one call, no failed plain attempt.
        $this->servesMarkdown('# Bo Chu');
        $llm->pushExtract(['name' => 'Bo Chu']);
        $this->reader($llm, $this->cache())->read('https://spa-unknown.test/p/bo', self::schema(), 'record');
        $this->assertCount(3, $this->http->requested);
        $this->assertStringContainsString('js=1', urldecode($this->http->requested[2]));
    }

    public function test_a_host_needing_js_still_serves_its_plain_copy_and_prefers_the_js_one(): void
    {
        $url = 'https://late-js.test/p/ann';
        $cache = $this->cache();
        $cache->put($url, 'markdown', "# Ann Lee\nPhone +44 20 7946 0018 (plain)", 2, 'markdown');
        $cache->rememberHost('late-js.test', ['js']);   // a later page of the host needed js
        $modes = UjeebuPageReader::recordCacheModes($cache->hostOptions('late-js.test'));
        $this->assertSame(['markdown;js', 'markdown-full;js', 'markdown', 'markdown-full'], $modes, 'the step-up first, then the plain copy');
        $this->assertTrue($cache->has($url, $modes), 'the estimate counts it saved');

        $llm = (new FakeLlm())->pushExtract(['name' => 'Ann Lee'])->pushExtract(['name' => 'Ann Lee']);
        $out = $this->reader($llm, $cache)->read($url, self::schema(), 'record');
        $this->assertSame([], $this->http->requested, 'served from the plain copy, not paid again');
        $this->assertFalse($out['fetched']);
        $this->assertStringContainsString('(plain)', json_encode(end($llm->calls)));

        $cache->put($url, 'markdown;js', "# Ann Lee\nPhone +44 20 7946 0018 (js)", 2, 'markdown');
        $this->reader($llm, $cache)->read($url, self::schema(), 'record');
        $this->assertStringContainsString('(js)', json_encode(end($llm->calls)), 'the copy fetched with js wins');

        // A copy the record read would not serve (the page HTML) does not count as saved.
        $other = 'https://late-js.test/p/bo';
        $cache->put($other, 'html-text;js', '<p>Bo Chu</p>' . str_repeat(' text', 50), 2, 'html');
        $this->assertTrue($cache->has($other), 'some copy exists');
        $this->assertFalse($cache->has($other, $modes), 'but not one the fill would read');
    }

    public function test_stale_entry_refetches(): void
    {
        $this->servesMarkdown('# Ann Lee');
        $this->servesMarkdown('# Ann Lee');
        $llm = (new FakeLlm())->pushExtract(['name' => 'Ann Lee'])->pushExtract(['name' => 'Ann Lee']);
        $reader = $this->reader($llm, $this->cache(ttlDays: 7));
        $reader->read('https://dir.test/p/ann', self::schema(), 'record');

        $this->now += 8 * 86400;   // older than the freshness
        $out = $reader->read('https://dir.test/p/ann', self::schema(), 'record');

        $this->assertCount(2, $this->http->requested);
        $this->assertSame(2, $out['credits']);
        $this->assertSame($this->now, $this->cache()->get('https://dir.test/p/ann', 'markdown')['fetched_at'], 'the fresh copy replaces it');
    }

    public function test_find_more_bypasses_cache(): void
    {
        $this->cache()->put('https://dir.test/p/ann', 'markdown', '# Ann Lee (old)', 2, 'markdown');
        $this->now += 3600;
        // Find more starts now: a copy saved before it isn't read; the one it fetches is.
        $findMore = $this->cache(notBefore: $this->now);
        $this->servesMarkdown('# Ann Lee (new)');
        $llm = (new FakeLlm())->pushExtract(['name' => 'Ann Lee'])->pushExtract(['name' => 'Ann Lee']);
        $reader = $this->reader($llm, $findMore);

        $reader->read('https://dir.test/p/ann', self::schema(), 'record');
        $this->assertCount(1, $this->http->requested, 'fetched fresh');
        $this->assertSame('# Ann Lee (new)', $findMore->get('https://dir.test/p/ann', 'markdown')['body'], 'and written as a fresh copy');

        $reader->read('https://dir.test/p/ann', self::schema(), 'record');
        $this->assertCount(1, $this->http->requested, 'within Find more its own copy is reused');
    }

    public function test_new_column_fill_reextracts_from_cache_without_credits(): void
    {
        $this->servesMarkdown("# Ann Lee\nPhone +44 20 7946 0018\nann@annlee.example");
        $llm = (new FakeLlm())->pushExtract(['name' => 'Ann Lee', 'phone' => '+44 20 7946 0018'])
            ->pushExtract(['name' => 'Ann Lee', 'email' => 'ann@annlee.example']);
        $filler = new GapFiller($this->reader($llm, $this->cache()));
        $row = new DatasetRow('r1', 'ds1', 1, ['name' => 'Ann Lee'], ['host' => 'dir.test', 'url' => 'https://dir.test/list', 'detail_url' => 'https://dir.test/p/ann'],
            [], 50, 'pending', null, 'r1');
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact']];
        $store = new ArrayFillStore($schema, [$row]);

        $filler->round($store);
        $paid = $this->meter->total();
        $this->assertSame(1, count($this->http->requested));

        $store->schema[] = ['name' => 'email', 'type' => 'email', 'role' => 'contact'];   // a new column
        $filler->round($store);

        $this->assertCount(1, $this->http->requested, 'no Ujeebu call: the saved page is read again');
        $this->assertSame($paid, $this->meter->total(), 'no credits');
        $this->assertCount(2, $llm->calls, 'only the reading LLM runs again');
        $this->assertSame('ann@annlee.example', $store->rows['r1']->fields['email']);
    }

    public function test_cache_evicts_oldest_over_cap(): void
    {
        $cache = $this->cache(maxMb: 1);
        $body = static fn(): string => base64_encode(random_bytes(330_000));   // ~440 KB, ~330 KB gzipped
        foreach (['a', 'b', 'c', 'd'] as $p) {
            $cache->put("https://dir.test/{$p}", 'markdown', $body(), 1, 'markdown');
            $this->now += 60;
        }
        $kept = array_values(array_filter(['a', 'b', 'c', 'd'], fn($p) => $cache->has("https://dir.test/{$p}")));
        $this->assertSame(['b', 'c', 'd'], $kept, 'the oldest goes first');
        $size = array_sum(array_map('filesize', glob($this->dir . '/cache/ds1/*.json.gz') ?: []));
        $this->assertLessThanOrEqual(1024 * 1024, $size);
    }

    public function test_expired_entries_are_swept_under_the_cap(): void
    {
        $cache = $this->cache(ttlDays: 7);
        $cache->put('https://dir.test/old', 'markdown', '# Old page', 1, 'markdown');
        $this->now += 8 * 86400;   // past ttl_days, and the day's sweep is due
        $cache->put('https://dir.test/new', 'markdown', '# New page', 1, 'markdown');

        $files = glob($this->dir . '/cache/ds1/*.json.gz') ?: [];
        $this->assertCount(1, $files, 'the expired entry is gone though the cache is far under its cap');
        $this->assertTrue($cache->has('https://dir.test/new'));
        $this->assertFileDoesNotExist($this->dir . '/cache/ds1/' . sha1('https://dir.test/old') . '.at');
        $this->assertSame((string) filesize($files[0]), file_get_contents($this->dir . '/cache/ds1/.size'));
    }

    public function test_all_searches_together_stay_under_the_server_cap(): void
    {
        $body = static fn(): string => base64_encode(random_bytes(330_000));   // ~330 KB gzipped
        $one = new PageCache($this->dir . '/cache/ds1', 7, 200, null, fn(): int => $this->now, 1);
        $two = new PageCache($this->dir . '/cache/ds2', 7, 200, null, fn(): int => $this->now, 1);
        $one->put('https://dir.test/a', 'markdown', $body(), 1, 'markdown');
        $this->now += 60;
        $one->put('https://dir.test/b', 'markdown', $body(), 1, 'markdown');
        $this->now += 60;
        $two->put('https://dir.test/c', 'markdown', $body(), 1, 'markdown');
        $this->now += 60;
        $two->put('https://dir.test/d', 'markdown', $body(), 1, 'markdown');

        $this->assertFalse($one->has('https://dir.test/a'), 'the oldest page of any search goes first');
        $this->assertTrue($two->has('https://dir.test/d'));
        $all = array_merge(glob($this->dir . '/cache/ds1/*.json.gz') ?: [], glob($this->dir . '/cache/ds2/*.json.gz') ?: []);
        $this->assertLessThanOrEqual(1024 * 1024, array_sum(array_map('filesize', $all)));
        $this->assertSame((string) array_sum(array_map('filesize', glob($this->dir . '/cache/ds1/*.json.gz') ?: [])),
            file_get_contents($this->dir . '/cache/ds1/.size'), 'the search that lost pages has its total recounted');
    }

    public function test_freshness_is_read_from_file_times_and_a_running_size_is_kept(): void
    {
        $cache = $this->cache(ttlDays: 7);
        $cache->put('https://dir.test/a', 'markdown', '# A page', 1, 'markdown');
        $cache->put('https://dir.test/b', 'html-text;js', '<p>B page</p>', 1, 'html');
        $this->assertTrue($cache->has('https://dir.test/a'));
        $this->assertTrue($cache->has('https://dir.test/b', ['html-text;js']));
        $this->assertFalse($cache->has('https://dir.test/b', ['html-text']), 'fetch options are part of the mode');
        $files = glob($this->dir . '/cache/ds1/*.json.gz') ?: [];
        $this->assertSame((string) array_sum(array_map('filesize', $files)), file_get_contents($this->dir . '/cache/ds1/.size'));

        // An unreadable entry body doesn't matter to has(): only file times are read.
        foreach ($files as $f) { file_put_contents($f, 'not gzip'); touch($f, $this->now); }
        $this->assertTrue($cache->has('https://dir.test/a'));
        $this->now += 8 * 86400;
        $this->assertFalse($cache->has('https://dir.test/a'), 'stale by its file time');
    }

    public function test_block_pages_are_not_saved_and_fetch_options_key_the_entry(): void
    {
        $this->servesMarkdown('Please complete the captcha to continue.');
        $llm = (new FakeLlm())->pushExtract([])->pushExtract(['name' => 'X']);
        $reader = $this->reader($llm, $this->cache());
        $reader->read('https://dir.test/p/blocked', self::schema(), 'record');
        $this->assertFalse($this->cache()->has('https://dir.test/p/blocked'), 'a captcha page is not kept');

        // spa.test's guide renders with js: a copy saved without js is not the same read.
        $this->cache()->put('https://spa.test/p/1', 'markdown', '# Plain copy', 1, 'markdown');
        $this->servesMarkdown('# Rendered copy');
        $reader->read('https://spa.test/p/1', self::schema(), 'record');
        $this->assertCount(2, $this->http->requested);
        $this->assertSame('# Rendered copy', $this->cache()->get('https://spa.test/p/1', 'markdown;js')['body']);
    }

    public function test_clear_rows_and_delete_clear_cache(): void
    {
        $svc = RunServiceFactory::fileBacked($this->dir);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [['name' => 'name', 'type' => 'string', 'role' => 'identity']]);
        $cacheDir = $this->dir . '/cache/' . $ds->id;
        (new FileRowRepository($this->dir . '/rows'))->save(new DatasetRow('r1', $ds->id, 1, ['name' => 'A'], [], [], 50, 'pending', null, 'r1'));

        $svc->pageCache($svc->getDataset($ds->id))->put('https://dir.test/a', 'markdown', '# A', 1, 'markdown');
        $this->assertNotEmpty(glob($cacheDir . '/*.json.gz'));
        $svc->clearRows($ds->id);
        $this->assertDirectoryDoesNotExist($cacheDir);

        $svc->pageCache($svc->getDataset($ds->id))->put('https://dir.test/a', 'markdown', '# A', 1, 'markdown');
        $svc->deleteDataset($ds->id);
        $this->assertDirectoryDoesNotExist($cacheDir);
    }

    public function test_a_search_reads_saved_pages_unless_it_exists_to_find_changes(): void
    {
        $svc = RunServiceFactory::fileBacked($this->dir);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [['name' => 'name', 'type' => 'string', 'role' => 'identity']]);
        $svc->pageCache($svc->getDataset($ds->id))->put('https://dir.test/a', 'markdown', '# A', 1, 'markdown');
        $this->assertTrue($svc->pageCache($svc->getDataset($ds->id))->has('https://dir.test/a'));

        $svc->updateDataset($ds->id, ['search' => ['id' => 's2', 'status' => 'running', 'startedAt' => gmdate('c', time() + 60), 'freshReads' => true]]);
        $this->assertFalse($svc->pageCache($svc->getDataset($ds->id))->has('https://dir.test/a'), 'Find more: not before it started');

        $svc->updateDataset($ds->id, ['search' => ['id' => 's3', 'status' => 'running', 'startedAt' => gmdate('c'), 'freshReads' => false],
            'budget' => ['cache_ttl_days' => 3]]);
        $this->assertTrue($svc->pageCache($svc->getDataset($ds->id))->has('https://dir.test/a'));
    }
}
