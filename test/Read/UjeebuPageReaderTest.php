<?php
namespace App\Test\Read;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Read\RecipeFieldMapper;
use App\Lib\Harvester\Read\UjeebuPageReader;
use PHPUnit\Framework\TestCase;

class UjeebuPageReaderTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private ArrayHttpTransport $http;
    private CostMeter $meter;

    protected function setUp(): void
    {
        // The reader as built before its retries: read_retries and fail_fast_reads (on as committed) have tests of their own.
        $this->parked([], ['read_retries', 'fail_fast_reads']);
        $this->http = new ArrayHttpTransport();
        $this->meter = new CostMeter();
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    private function knowledge(): UjeebuKnowledge
    {
        return UjeebuKnowledge::load(sys_get_temp_dir() . '/sj_no_sync_' . bin2hex(random_bytes(3)), __DIR__ . '/../fixtures/knowledge/read');
    }

    private function reader(Llm $llm): UjeebuPageReader
    {
        $uj = new UjeebuProvider($this->http, $this->meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0);
        return new UjeebuPageReader($uj, $this->knowledge(), new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null), null, $this->meter);
    }

    /** @return list<Field> */
    private function schema(): array
    {
        return [new Field('name'), new Field('company'), new Field('location')];
    }

    public function test_recipe_path_used_when_url_matches(): void
    {
        $body = json_encode(['success' => true, 'result' => ['jobs' => [
            ['title' => 'Engineer', 'company' => 'Acme', 'location' => 'Remote'],
            ['title' => 'Designer', 'company' => 'Acme', 'location' => 'Paris'],
        ]]]);
        $this->http->on('/scrape', new HttpResponse(200, $body, ['Ujb-credits' => '1']));
        $llm = new FakeLlm();

        $out = $this->reader($llm)->read('https://board.test/acme', $this->schema(), 'listing');

        $this->assertSame('recipe', $out['via']);
        $this->assertSame('listing', $out['page_type']);
        $this->assertSame(1, $out['credits']);
        $this->assertCount(2, $out['entries']);
        $this->assertSame('Engineer', $out['entries'][0]['name']);
        $this->assertSame('Paris', $out['entries'][1]['location']);
        $q = urldecode($this->http->requested[0]);
        $this->assertStringContainsString('/scrape?', $q);
        $this->assertStringContainsString('recipe=board/listing', $q);
        $this->assertStringContainsString('js=0', $q, 'the recipe settings are sent');
        $this->assertCount(0, $llm->calls, 'no LLM when the recipe answers');
    }

    public function test_a_recipe_whose_items_are_another_kind_than_the_entity_makes_no_rows(): void
    {
        // The search wants companies; the recipe lists jobs: the page is read for companies instead.
        $body = json_encode(['success' => true, 'result' => ['jobs' => [['title' => 'Engineer', 'company' => 'Acme'], ['title' => 'Designer', 'company' => 'Acme']]]]);
        $this->http->on('/scrape', new HttpResponse(200, $body, ['Ujb-credits' => '1']))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => '# Acme jobs'])));
        $llm = (new FakeLlm())->pushExtract(['rows' => [['name' => 'Acme'], ['name' => 'Beta Corp']]]);

        $out = $this->reader($llm)->read('https://board.test/acme', $this->schema(), 'listing', ['entity' => 'company']);

        $this->assertSame('markdown-llm', $out['via']);
        $this->assertSame(['Acme', 'Beta Corp'], array_column($out['entries'], 'name'));
        $this->assertStringContainsString('lists jobs, not company', json_encode($out['errors'] ?? []));
    }

    public function test_a_recipe_of_another_kind_whose_items_link_their_pages_hands_those_pages_on_to_be_followed(): void
    {
        // Videos for a search of channels: each video's page names its channel; the list makes no rows.
        $body = json_encode(['success' => true, 'result' => ['jobs' => [
            ['title' => 'Engineer', 'url' => 'https://board.test/job/1'], ['title' => 'Designer', 'url' => '/job/2'], ['title' => 'Again', 'url' => 'https://board.test/job/1']]]]);
        $this->http->on('/scrape', new HttpResponse(200, $body, ['Ujb-credits' => '1']));
        $llm = new FakeLlm();

        $out = $this->reader($llm)->read('https://board.test/acme', $this->schema(), 'listing', ['entity' => 'company']);

        $this->assertSame([], $out['entries']);
        $this->assertSame(['https://board.test/job/1', 'https://board.test/job/2'], $out['follow'] ?? null);
        $this->assertCount(0, $llm->calls, 'the list is not read for rows');
    }

    public function test_entries_of_another_kind_the_reader_finds_are_followed_never_rows(): void
    {
        // A video page's cards name their channels: each card's page is read for its channel; the
        // channel the page lists as itself stays a row. Its card's numbers are never the channel's.
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => '# Up next'])));
        $llm = (new FakeLlm())->pushExtract(['rows' => [
            ['name' => 'Kitchen Lab', '_detail_url' => '/c/kitchen-lab', '_other_kind' => ''],
            ['name' => 'Mark T', 'company' => '768K', '_detail_url' => '/watch?v=1', '_other_kind' => 'true'],
            ['name' => 'Ann B', '_detail_url' => 'https://videos.example/watch?v=2', '_other_kind' => 'true'],
        ]]);

        $out = $this->reader($llm)->read('https://videos.example/watch?v=0', $this->schema(), 'listing', ['entity' => 'channel']);

        $this->assertSame(['Kitchen Lab'], array_column($out['entries'], 'name'));
        $this->assertSame(['https://videos.example/watch?v=1', 'https://videos.example/watch?v=2'], $out['follow'] ?? null);
        $this->assertStringContainsString('_other_kind set to "true"', $llm->promptText(0));
    }

    public function test_a_record_read_told_what_one_row_is_reads_the_entity_the_page_belongs_to(): void
    {
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => '# A video by Kitchen Lab'])));
        $llm = (new FakeLlm())->pushExtract(['name' => 'Kitchen Lab']);

        $this->reader($llm)->read('https://videos.example/watch/1', $this->schema(), 'record', ['entity' => 'channel']);

        $this->assertStringContainsString('the channel this page is or belongs to', $llm->promptText(0));
    }

    public function test_a_record_recipe_answering_another_kind_is_read_for_the_entity_instead(): void
    {
        $body = json_encode(['success' => true, 'result' => ['video' => ['name' => 'How to cook', 'uploaded' => '2026-01-01']]]);
        $this->http->on('/scrape', new HttpResponse(200, $body, ['Ujb-credits' => '1']))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => '# How to cook, by Kitchen Lab'])));
        $llm = (new FakeLlm())->pushExtract(['name' => 'Kitchen Lab']);

        $out = $this->reader($llm)->read('https://board.test/acme', $this->schema(), 'record', ['entity' => 'channel']);

        $this->assertSame('Kitchen Lab', $out['entries'][0]['name'] ?? null);
    }

    public function test_a_recipe_of_the_entitys_own_kind_still_reads_the_page(): void
    {
        // A job search whose identity is a "position": the planner's entity type is what decides.
        $body = json_encode(['success' => true, 'result' => ['jobs' => [['title' => 'Engineer', 'company' => 'Acme'], ['title' => 'Designer', 'company' => 'Acme']]]]);
        $this->http->on('/scrape', new HttpResponse(200, $body, ['Ujb-credits' => '1']));

        $out = $this->reader(new FakeLlm())->read('https://board.test/acme', [new Field('position', role: 'identity'), new Field('company')], 'listing', ['entity' => 'job posting']);

        $this->assertSame('recipe', $out['via']);
        $this->assertSame(['Engineer', 'Designer'], array_column($out['entries'], 'position'));

        // "position" alone shares no word with "jobs": the words the planner says sources use do.
        $this->http->on('/scrape', new HttpResponse(200, $body, ['Ujb-credits' => '1']));
        $out = $this->reader(new FakeLlm())->read('https://board.test/acme', [new Field('position', role: 'identity'), new Field('company')], 'listing',
            ['entity' => 'position', 'entity_terms' => ['positions', 'jobs']]);
        $this->assertSame('recipe', $out['via']);
    }

    public function test_most_specific_recipe_wins(): void
    {
        $body = json_encode(['result' => ['members' => [['name' => 'Ann', 'company' => 'Acme'], ['name' => 'Bob', 'company' => 'Acme']]]]);
        $this->http->on('/scrape', new HttpResponse(200, $body, ['Ujb-credits' => '5']));

        $out = $this->reader(new FakeLlm())->read('https://www.board.test/teams/acme', $this->schema(), 'listing');

        $q = urldecode($this->http->requested[0]);
        $this->assertStringContainsString('recipe=board/team', $q, 'longest literal prefix wins over board/{slug}');
        $this->assertStringContainsString('wait_for=500', $q);
        $this->assertSame(['Ann', 'Bob'], array_column($out['entries'], 'name'));
    }

    public function test_markdown_llm_path_for_unknown_sites(): void
    {
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['fit_markdown' => '# Dentists', 'markdown' => "# Dentists\n- Dr A, Austin\n- Dr B, Austin"]), ['Ujb-credits' => '2']));
        $llm = (new FakeLlm())->pushExtract(['rows' => [['name' => 'Dr A', 'location' => 'Austin'], ['name' => 'Dr B', 'location' => 'Austin']]]);

        $out = $this->reader($llm)->read('https://unknown.example/dentists', $this->schema(), 'listing');

        $this->assertSame('markdown-llm', $out['via']);
        $this->assertSame(['Dr A', 'Dr B'], array_column($out['entries'], 'name'));
        $this->assertSame(2, $out['credits']);
        $this->assertStringContainsString('Dr A, Austin', $llm->lastUserMessage(), 'a listing is read from the full markdown');
        $this->assertStringNotContainsString('js=1', urldecode($this->http->requested[0]), 'plain settings for an unknown host');
    }

    public function test_markdown_uses_js_when_the_site_guide_says_so_or_after_a_failure(): void
    {
        // spa.test's guide settings say js; its URL matches no recipe pattern → markdown with js=1.
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'x']), []));
        $this->reader((new FakeLlm())->pushExtract(['rows' => []]))->read('https://spa.test/list', $this->schema(), 'listing');
        $this->assertStringContainsString('js=1', urldecode($this->http->requested[0]));

        // Unknown host: the plain call fails, the retry adds js=1.
        $this->http = new ArrayHttpTransport();
        $this->http->on('/markdown', new HttpResponse(500, 'render needed'))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'x']), []));
        $out = $this->reader((new FakeLlm())->pushExtract(['rows' => []]))->read('https://other.example/', $this->schema(), 'listing');
        $this->assertCount(2, $this->http->requested);
        $this->assertStringNotContainsString('js=1', urldecode($this->http->requested[0]));
        $this->assertStringContainsString('js=1', urldecode($this->http->requested[1]));
        $this->assertSame('markdown-llm', $out['via']);
    }

    public function test_structured_data_used_before_paid_calls(): void
    {
        $html = '<html><script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@type' => 'ItemList', 'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'item' => ['@type' => 'Dentist', 'name' => 'Dr A', 'address' => ['streetAddress' => '1 Main St', 'addressLocality' => 'Austin'], 'url' => 'https://dir.example/a']],
            ['@type' => 'ListItem', 'position' => 2, 'item' => ['@type' => 'Dentist', 'name' => 'Dr B', 'address' => '2 Oak Ave, Austin', 'url' => 'https://dir.example/b']],
        ]]) . '</script></html>';
        $llm = new FakeLlm();

        $out = $this->reader($llm)->read('https://board.test/acme', [new Field('name'), new Field('address')], 'listing', ['html' => $html]);

        $this->assertSame('structured', $out['via']);
        $this->assertSame(['Dr A', 'Dr B'], array_column($out['entries'], 'name'));
        $this->assertSame('1 Main St, Austin', $out['entries'][0]['address']);
        $this->assertSame('https://dir.example/a', $out['entries'][0]['_detail_url']);
        $this->assertSame(0, $out['credits']);
        $this->assertSame([], $this->http->requested, 'no paid call when the fetched page has structured data');
        $this->assertCount(0, $llm->calls);
    }

    public function test_never_calls_extract_type_auto(): void
    {
        // Recipe fails, markdown fails twice: every path is exhausted, and none of them is /extract.
        $this->http->on('/scrape', new HttpResponse(500, 'boom'))
            ->on('/markdown', new HttpResponse(500, 'boom'))
            ->on('/markdown', new HttpResponse(500, 'boom'));
        try {
            $this->reader(new FakeLlm())->read('https://board.test/acme', $this->schema(), 'listing');
            $this->fail('all paths failed: the reader must say so');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('HTTP 500', $e->getMessage());
        }
        $this->assertNotEmpty($this->http->requested);
        foreach ($this->http->requested as $u) {
            $this->assertStringNotContainsString('/extract', $u);
        }
        $this->assertFalse(method_exists(UjeebuProvider::class, 'extract'), 'the /extract?type=auto client is gone');
    }

    public function test_recipe_failure_falls_back_to_markdown_and_is_reported(): void
    {
        $this->http->on('/scrape', new HttpResponse(404, 'no working version'))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'Dr A']), []));
        $llm = (new FakeLlm())->pushExtract(['rows' => [['name' => 'Engineer']]]);

        $out = $this->reader($llm)->read('https://board.test/acme', $this->schema(), 'listing');

        $this->assertSame('markdown-llm', $out['via']);
        $this->assertSame('Engineer', $out['entries'][0]['name']);
        $this->assertSame('recipe', $out['errors'][0]['stage']);
        $this->assertStringContainsString('HTTP 404', $out['errors'][0]['error']);
    }

    public function test_llm_empty_list_is_valid_not_error(): void
    {
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'About us']), []));
        $llm = (new FakeLlm())->pushExtract(['rows' => []]);

        $out = $this->reader($llm)->read('https://unknown.example/about', $this->schema(), 'listing');

        $this->assertSame([], $out['entries']);
        $this->assertSame('markdown-llm', $out['via']);
        $this->assertSame([], $out['errors'] ?? []);
        $this->assertCount(1, $llm->calls, 'an empty list is an answer: no retry');
        $schema = $llm->calls[0]['schema'];
        $this->assertArrayNotHasKey('required', $schema, 'rows is not a required field the model can fail on');
    }

    public function test_llm_malformed_response_retries_once(): void
    {
        $llm = new class implements Llm {
            public int $calls = 0;
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                if (++$this->calls === 1) {
                    throw new \RuntimeException('Structured output missing required field: rows');
                }
                return ['rows' => [['name' => 'Dr A']]];
            }
        };
        $rows = (new LlmExtractor($llm, 'm'))->rows('page text', ['name']);
        $this->assertSame([['name' => 'Dr A']], $rows);
        $this->assertSame(2, $llm->calls);

        $bad = new class implements Llm {
            public int $calls = 0;
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array { $this->calls++; return ['rows' => 'not a list']; }
        };
        try {
            (new LlmExtractor($bad, 'm'))->rows('page text', ['name']);
            $this->fail('two malformed answers are an error');
        } catch (\RuntimeException $e) {
            $this->assertSame(2, $bad->calls, 'one retry, not more');
        }
    }

    public function test_recipe_next_link_is_returned(): void
    {
        $body = json_encode(['result' => ['jobs' => [['title' => 'Engineer']], 'next_page' => 'https://board.test/acme?page=2']]);
        $this->http->on('/scrape', new HttpResponse(200, $body, []));
        $out = $this->reader(new FakeLlm())->read('https://board.test/acme', $this->schema(), 'listing');
        $this->assertSame('https://board.test/acme?page=2', $out['next_url']);
    }

    public function test_recipe_only_hint_skips_markdown(): void
    {
        $out = $this->reader(new FakeLlm())->read('https://unknown.example/x', $this->schema(), 'record', ['recipe_only' => true]);
        $this->assertSame([], $out['entries']);
        $this->assertSame([], $this->http->requested);
    }

    public function test_recipe_items_none_mapped_fall_back_to_markdown(): void
    {
        $body = json_encode(['result' => ['jobs' => [['zz_a' => 'x'], ['zz_b' => 'y']]]]);
        $this->http->on('/scrape', new HttpResponse(200, $body, []))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'Engineer at Acme']), []));
        $llm = (new FakeLlm())->pushExtract(['rows' => [['name' => 'Engineer', 'company' => 'Acme'], ['name' => 'Designer', 'company' => 'Acme']]]);

        $out = $this->reader($llm)->read('https://board.test/acme', $this->schema(), 'listing');

        $this->assertSame('markdown-llm', $out['via']);
        $this->assertSame(['Engineer', 'Designer'], array_column($out['entries'], 'name'));
        $this->assertSame([['stage' => 'recipe', 'error' => 'recipe board/listing: 2 items, none mapped to the schema']], $out['errors']);
    }

    public function test_recipe_with_no_items_is_final(): void
    {
        $this->http->on('/scrape', new HttpResponse(200, json_encode(['result' => ['jobs' => []]]), []));
        $llm = new FakeLlm();

        $out = $this->reader($llm)->read('https://board.test/acme', $this->schema(), 'listing');

        $this->assertSame('recipe', $out['via']);
        $this->assertSame([], $out['entries']);
        $this->assertCount(1, $this->http->requested, 'no markdown call');
        $this->assertCount(0, $llm->calls);
    }

    public function test_markdown_js_retry_only_for_render_failures(): void
    {
        // A rate limit (or a paused host) is not a render failure: no js retry.
        $this->http->on('/markdown', new HttpResponse(429, '{"error":"paused for the rest of the pass"}'));
        try {
            $this->reader(new FakeLlm())->read('https://other.example/', $this->schema(), 'listing');
            $this->fail('the 429 is reported');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('HTTP 429', $e->getMessage());
        }
        $this->assertCount(1, $this->http->requested);

        // An empty page is: the retry renders with js.
        $this->http = new ArrayHttpTransport();
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => '']), []))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'Dr A']), []));
        $this->reader((new FakeLlm())->pushExtract(['rows' => []]))->read('https://other.example/', $this->schema(), 'listing');
        $this->assertCount(2, $this->http->requested);
        $this->assertStringContainsString('js=1', urldecode($this->http->requested[1]));
    }

    public function test_an_empty_answer_is_no_rows_on_the_page_never_a_failure(): void
    {
        // A production search of 2026-11-29: its one page failed with "LLM extraction failed after a retry: malformed
        // structured output: []" and was billed as a discover error. An empty answer is no rows on this page, asked once.
        $llm = (new FakeLlm())->pushExtract([]);
        $this->assertSame([], (new LlmExtractor($llm, 'm'))->rows('text', ['name']));
        $this->assertCount(1, $llm->calls, 'no retry');
        $one = (new FakeLlm())->pushExtract([]);
        $this->assertSame([], (new LlmExtractor($one, 'm'))->record('text', ['name']), 'nor for a single record');
        $this->assertCount(1, $one->calls);

        // On a page read: no entries, and no error said or billed.
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'Best search APIs compared']), []));
        $out = $this->reader((new FakeLlm())->pushExtract([]))->read('https://cloro.dev/blog/best-search-api/', $this->schema(), 'listing');
        $this->assertSame([], $out['entries']);
        $this->assertSame([], $out['errors'] ?? []);

        // An answer whose rows are no list is still malformed: retried once, then reported.
        $bad = (new FakeLlm())->pushExtract(['rows' => 'none'])->pushExtract(['rows' => 'none']);
        $this->expectException(\RuntimeException::class);
        (new LlmExtractor($bad, 'm'))->rows('text', ['name']);
    }

    public function test_recipe_hint_and_access_settings_reach_the_calls(): void
    {
        // A site search result page: its URL matches no pattern, the hint names the result recipe.
        $body = json_encode(['result' => ['jobs' => [['title' => 'Engineer', 'company' => 'Acme'], ['title' => 'Designer', 'company' => 'Acme']]]]);
        $this->http->on('/scrape', new HttpResponse(200, $body, ['Ujb-credits' => '1']));
        $out = $this->reader(new FakeLlm())->read('https://board.test/search?q=x', $this->schema(), 'listing', ['recipe' => 'board/listing', 'settings' => ['auto_proxy' => 1]]);
        $q = urldecode($this->http->requested[0]);
        $this->assertStringContainsString('recipe=board/listing', $q);
        $this->assertStringContainsString('auto_proxy=1', $q);
        $this->assertSame(['Engineer', 'Designer'], array_column($out['entries'], 'name'));

        // Markdown path: the access settings are sent too.
        $this->http = new ArrayHttpTransport();
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'x']), []));
        $this->reader((new FakeLlm())->pushExtract(['rows' => []]))->read('https://spa.test/list', $this->schema(), 'listing', ['settings' => ['auto_proxy' => 1, 'auto_captcha_solve' => 1]]);
        $q = urldecode($this->http->requested[0]);
        $this->assertStringNotContainsString('auto_proxy', $q, '/markdown has no auto_proxy');
        $this->assertStringNotContainsString('proxy_type', $q, 'proxy_type unset: /markdown picks the proxy itself');
        $this->assertStringContainsString('auto_captcha_solve=1', $q);
        $this->assertStringContainsString('js=1', $q);
    }

    public function test_markdown_steps_up_to_a_stronger_proxy_on_an_unknown_host_that_blocks(): void
    {
        $this->http->on('/markdown', new HttpResponse(403, '{"error":"blocked"}'))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'Dr A']), []))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'Dr B']), []));
        $reader = $this->reader((new FakeLlm())->pushExtract(['rows' => []])->pushExtract(['rows' => []]));

        $out = $reader->read('https://unknown.example/list', $this->schema(), 'listing');

        $this->assertCount(2, $this->http->requested);
        $this->assertStringNotContainsString('proxy_type', urldecode($this->http->requested[0]), 'plain first');
        $this->assertStringContainsString('proxy_type=advanced', urldecode($this->http->requested[1]), 'then the stronger proxy');
        $this->assertSame('markdown-llm', $out['via']);
        $this->assertStringContainsString('unknown.example', $out['notices'][0] ?? '', 'the step-up is visible');
        $this->assertStringContainsString('higher proxy tier', $out['notices'][0]);
        $this->assertStringContainsString('costs more', $out['notices'][0]);

        $reader->read('https://unknown.example/list?page=2', $this->schema(), 'listing');
        $this->assertStringContainsString('proxy_type=advanced', urldecode($this->http->requested[2]), 'later pages of the host start there');
    }

    public function test_a_host_that_blocks_on_the_stronger_proxy_too_is_not_paid_for_again_in_the_pass(): void
    {
        $this->http->on('/markdown', new HttpResponse(403, '{"error":"blocked"}'))
            ->on('/markdown', new HttpResponse(403, '{"error":"blocked"}'))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'never asked']), []));
        $reader = $this->reader(new FakeLlm());
        foreach (['https://walled.example/search?q=a', 'https://walled.example/search?q=b', 'https://walled.example/other'] as $i => $url) {
            try {
                $reader->read($url, $this->schema(), 'listing');
                $this->fail('a blocked read gives no page');
            } catch (\RuntimeException $e) {
                if ($i > 0) { $this->assertStringContainsString('not read again', $e->getMessage()); }
            }
        }
        $this->assertCount(2, $this->http->requested, 'one plain read and one on the stronger proxy, then nothing more is paid for');
    }

    public function test_markdown_steps_up_when_the_site_refused_ujeebus_fetch(): void
    {
        // Ujeebu answers 400 and says the site answered 403: the site blocked the plain proxy.
        $this->http->on('/markdown', new HttpResponse(400, '{"error":"The URL could not be fetched: the site answered 403","success":false}'))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'Dr A']), []));

        $out = $this->reader((new FakeLlm())->pushExtract(['rows' => []]))->read('https://unknown.example/list', $this->schema(), 'listing');

        $this->assertCount(2, $this->http->requested);
        $this->assertStringContainsString('proxy_type=advanced', urldecode($this->http->requested[1]));
        $this->assertStringContainsString('blocked', $out['notices'][0] ?? '');
    }

    /**
     * Ujeebu refuses a bot verification page served with HTTP 200 (Cloudflare, DataDome) with its
     * own 400 since v0.0.152-botcheck: the /markdown and /scrape forms of that answer are blocks,
     * stepped up once to the stronger proxy like a site that answered 403.
     */
    public function test_a_bot_verification_page_is_a_block_stepped_up_once(): void
    {
        $answers = [
            '{"success": false, "error": "The URL could not be fetched: the site refused the request with a bot verification page"}',
            '{"message": "Target returned a bot verification page instead of the requested content", "error_code": 403}',
        ];
        foreach ($answers as $body) {
            $this->setUp();
            $this->http->on('/markdown', new HttpResponse(400, $body))
                ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'Dr A']), []));

            $out = $this->reader((new FakeLlm())->pushExtract(['rows' => []]))->read('https://unknown.example/list', $this->schema(), 'listing');

            $this->assertCount(2, $this->http->requested, $body);
            $this->assertStringContainsString('proxy_type=advanced', urldecode($this->http->requested[1]), $body);
            $this->assertStringContainsString('blocked', $out['notices'][0] ?? '', $body);
        }
    }

    public function test_another_400_of_ujeebu_is_still_not_retried(): void
    {
        $this->http->on('/markdown', new HttpResponse(400, '{"success": false, "error": "Invalid URL"}'));
        try {
            $this->reader(new FakeLlm())->read('https://unknown.example/list', $this->schema(), 'listing');
            $this->fail('the error is thrown');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Invalid URL', $e->getMessage());
        }
        $this->assertCount(1, $this->http->requested, 'no step-up for an error that is not a block');
    }

    public function test_a_site_that_answered_400_is_tried_once_on_the_stronger_proxy_then_recorded_as_blocked(): void
    {
        $refused = new HttpResponse(400, '{"error":"The URL could not be fetched: the site answered 400","success":false}');
        $this->http->on('/markdown', $refused)->on('/markdown', $refused);
        try {
            $this->reader(new FakeLlm())->read('https://news.example/article', $this->schema(), 'listing');
            $this->fail('the block is reported');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('blocked', $e->getMessage());
            $this->assertStringContainsString('higher proxy tier', $e->getMessage());
        }
        $this->assertCount(2, $this->http->requested);
        $this->assertStringContainsString('proxy_type=advanced', urldecode($this->http->requested[1]), 'one retry, on the stronger proxy');
    }

    public function test_a_page_ujeebu_could_not_fetch_for_another_reason_is_not_stepped_up(): void
    {
        $this->http->on('/markdown', new HttpResponse(400, '{"error":"The URL could not be fetched","success":false}'));
        try {
            $this->reader(new FakeLlm())->read('https://unknown.example/report.pdf', $this->schema(), 'listing');
            $this->fail('the failure is reported');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('could not be fetched', $e->getMessage());
        }
        $this->assertCount(1, $this->http->requested, 'no proxy would fetch it: no paid retry');
    }

    public function test_a_listing_read_for_a_link_column_gets_the_pages_links_with_its_text(): void
    {
        // The filtered markdown keeps no link: with a url column to fill, the page's links (the
        // answer's references) are read with it; without one, the text stays as it was.
        $body = json_encode(['markdown' => '# Offers', 'fit_markdown' => '# Offers', 'references' => "[1]: https://shop.example/p/1 \"Phone at Shop\""]);
        $this->http->on('/markdown', new HttpResponse(200, $body))->on('/markdown', new HttpResponse(200, $body));
        $llm = (new FakeLlm())->pushExtract(['rows' => []])->pushExtract(['rows' => []]);
        $withLink = [new Field('retailer', role: 'identity'), new Field('product_link', 'url')];

        $this->reader($llm)->read('https://deals.example/a', $withLink, 'listing');
        $this->assertStringContainsString('[Phone at Shop](https://shop.example/p/1)', $llm->lastUserMessage());

        $this->reader($llm)->read('https://deals.example/b', $this->schema(), 'listing');
        $this->assertStringNotContainsString('Links on the page', $llm->lastUserMessage());
    }

    public function test_a_page_read_in_parts_gives_each_part_the_links_of_its_own_entries(): void
    {
        $text = "# Offers\n" . str_repeat("Filler line about the phone.\n", 6) . "Shop Alpha sells it.\n\n" . str_repeat("More filler about delivery.\n", 6) . "Shop Beta sells it.";
        $refs = "[1]: https://alpha.example/p/1 \"Shop Alpha\"\n[2]: https://beta.example/p/2 \"Shop Beta\"";
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => $text, 'fit_markdown' => $text, 'references' => $refs])));
        $llm = new FakeLlm();
        for ($i = 0; $i < 6; $i++) { $llm->pushExtract(['rows' => []]); }
        $uj = new UjeebuProvider($this->http, $this->meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0);
        $reader = new UjeebuPageReader($uj, $this->knowledge(), new LlmExtractor($llm, 'm', 260), new RecipeFieldMapper(null, 'm', null), null, $this->meter);

        $reader->read('https://deals.example/a', [new Field('retailer', role: 'identity'), new Field('product_link', 'url')], 'listing');

        $prompts = array_map(static fn(int $i): string => $llm->promptText($i), array_keys($llm->calls));
        $alpha = array_values(array_filter($prompts, static fn(string $p): bool => str_contains($p, 'Shop Alpha sells')));
        $beta = array_values(array_filter($prompts, static fn(string $p): bool => str_contains($p, 'Shop Beta sells') && !str_contains($p, 'Shop Alpha sells')));
        $this->assertGreaterThan(1, count($prompts), 'read in parts');
        $this->assertStringContainsString('(https://alpha.example/p/1)', $alpha[0] ?? '');
        $this->assertStringContainsString('(https://beta.example/p/2)', $beta[0] ?? '');
        $this->assertStringNotContainsString('alpha.example', $beta[0] ?? '');
    }

    public function test_markdown_steps_up_after_the_js_retry_fails_to_render(): void
    {
        $this->http->on('/markdown', new HttpResponse(502, 'bad gateway'))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => '']), []))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'Dr A']), []));

        $this->reader((new FakeLlm())->pushExtract(['rows' => []]))->read('https://unknown.example/', $this->schema(), 'listing');

        $this->assertCount(3, $this->http->requested);
        $this->assertStringContainsString('js=1', urldecode($this->http->requested[1]));
        $this->assertStringContainsString('proxy_type=advanced', urldecode($this->http->requested[2]));
    }

    public function test_known_hosts_never_step_up(): void
    {
        $this->http->on('/scrape', new HttpResponse(500, 'boom'))
            ->on('/markdown', new HttpResponse(403, 'blocked'));
        try {
            $this->reader(new FakeLlm())->read('https://board.test/acme', $this->schema(), 'listing');
            $this->fail('the block is reported');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('HTTP 403', $e->getMessage());
        }
        $this->assertCount(2, $this->http->requested, 'the site guide decides its settings: no step-up');
    }
    public function test_no_markdown_is_fetched_once_the_llm_budget_is_spent(): void
    {
        $llmMeter = new \App\Lib\Harvester\LlmMeter();
        $llmMeter->setCapUsd(0.01);
        $llmMeter->record('extract', 'claude-haiku', 1_000_000, 0);   // $1 > the cap
        $uj = new UjeebuProvider($this->http, $this->meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0);
        $llm = new FakeLlm();
        $reader = new UjeebuPageReader($uj, $this->knowledge(), new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null), null, $this->meter, $llmMeter);

        $out = $reader->read('https://unknown.example/list', $this->schema(), 'listing');

        $this->assertSame([], $this->http->requested, 'no paid fetch the LLM could not read');
        $this->assertSame([], $out['entries']);
        $this->assertSame('llm_budget', $out['stopped'] ?? null);
        $this->assertCount(0, $llm->calls);

        // A recipe-backed page needs no reading LLM: it is still read.
        $body = json_encode(['result' => ['jobs' => [['title' => 'Engineer', 'company' => 'Acme'], ['title' => 'Designer', 'company' => 'Acme']]]]);
        $this->http->on('/scrape', new HttpResponse(200, $body, ['Ujb-credits' => '1']));
        $this->assertSame('recipe', $reader->read('https://board.test/acme', $this->schema(), 'listing')['via']);
    }

    public function test_listing_reads_the_full_markdown_and_records_the_filtered_one(): void
    {
        $body = json_encode(['markdown' => "Acme 555-0100\nBeta 555-0101", 'fit_markdown' => 'Acme, Beta']);
        $this->http->on('/markdown', new HttpResponse(200, $body))->on('/markdown', new HttpResponse(200, $body));
        $llm = (new FakeLlm())->pushExtract(['rows' => []])->pushExtract(['record' => []]);
        $reader = $this->reader($llm);
        $reader->read('https://nowhere.test/dir', $this->schema(), 'listing');
        $reader->read('https://nowhere.test/one', $this->schema(), 'record');
        $this->assertStringContainsString('555-0100', $llm->promptText(0), 'listing text keeps phone numbers');
        $this->assertStringNotContainsString('555-0100', $llm->promptText(1), 'record read keeps the filtered text');
    }
    /** @return list<Field> */
    private function contactSchema(): array
    {
        return [new Field('name'), new Field('phone', 'phone')];
    }

    private function htmlReader(Llm $llm, ?\App\Lib\Harvester\LlmMeter $llmMeter = null): UjeebuPageReader
    {
        $uj = new UjeebuProvider($this->http, $this->meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0);
        return new UjeebuPageReader($uj, $this->knowledge(), new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null), $uj, $this->meter, $llmMeter);
    }

    private function mdResponse(): HttpResponse
    {
        return new HttpResponse(200, json_encode(['markdown' => "# Dir\n- Dr A\n- Dr B\n- Dr C"]));
    }

    private function noPhoneRows(): array
    {
        return ['rows' => [['name' => 'Dr A', 'phone' => ''], ['name' => 'Dr B'], ['name' => 'Dr C', 'phone' => ' ']]];
    }

    private function phoneRows(): array
    {
        return ['rows' => [['name' => 'Dr A', 'phone' => '+212 5 22 00 00 01'], ['name' => 'Dr B', 'phone' => '+212 5 22 00 00 02'], ['name' => 'Dr C', 'phone' => '']]];
    }

    private function hiddenHtml(): HttpResponse
    {
        return new HttpResponse(200, '<html><body><div hidden>Dr A <a href="tel:+212522000001">Call</a></div></body></html>');
    }

    private function requestsTo(string $path): int
    {
        return count(array_filter($this->http->requested, static fn($u) => str_contains($u, $path)));
    }

    public function test_listing_without_contact_details_is_re_read_from_html(): void
    {
        $this->http->on('/markdown', $this->mdResponse())->on('/scrape', $this->hiddenHtml());
        $llm = (new FakeLlm())->pushExtract($this->noPhoneRows())->pushExtract($this->phoneRows());
        $reader = $this->htmlReader($llm);

        $out = $reader->read('https://dir.example/list?p=1', $this->contactSchema(), 'listing');

        $this->assertSame('html-llm', $out['via']);
        $this->assertSame('+212 5 22 00 00 01', $out['entries'][0]['phone']);
        $this->assertSame(1, $this->requestsTo('/scrape'));
        $this->assertStringContainsString('Call [tel:+212522000001]', $llm->lastUserMessage());
        $this->assertCount(1, array_filter($out['notices'], static fn($n) => str_contains($n, 'dir.example') && str_contains($n, 'page HTML')));

        // Same host, next page: straight to HTML, no markdown call, no repeated notice.
        $this->http->on('/scrape', $this->hiddenHtml());
        $llm->pushExtract($this->phoneRows());
        $out2 = $reader->read('https://dir.example/list?p=2', $this->contactSchema(), 'listing');
        $this->assertSame('html-llm', $out2['via']);
        $this->assertSame(1, $this->requestsTo('/markdown'));
        $this->assertSame(2, $this->requestsTo('/scrape'));
        $this->assertSame([], $out2['notices']);
        $this->assertSame(['dir.example'], $reader->htmlHosts());
    }

    public function test_html_result_not_better_keeps_markdown_and_does_not_retry_the_host(): void
    {
        $this->http->on('/markdown', $this->mdResponse())->on('/scrape', $this->hiddenHtml())->on('/markdown', $this->mdResponse());
        $llm = (new FakeLlm())->pushExtract($this->noPhoneRows())->pushExtract($this->noPhoneRows())->pushExtract($this->noPhoneRows());
        $reader = $this->htmlReader($llm);

        $this->assertSame('markdown-llm', $reader->read('https://dir.example/a', $this->contactSchema(), 'listing')['via']);
        $this->assertSame('markdown-llm', $reader->read('https://dir.example/b', $this->contactSchema(), 'listing')['via']);
        $this->assertSame(1, $this->requestsTo('/scrape'), 'HTML is tried once per host');
        $this->assertSame([], $reader->htmlHosts());
    }

    public function test_html_read_wins_when_it_carries_the_entries_own_page_links(): void
    {
        // The text view drops every link; the page HTML keeps the entries' links to their own
        // pages (which hold the contact details): no more contact details, but the host is read
        // from HTML from then on.
        $linked = ['rows' => [['name' => 'Dr A', '_detail_url' => 'https://dir.example/a'], ['name' => 'Dr B', '_detail_url' => 'https://dir.example/b'],
            ['name' => 'Dr C', '_detail_url' => 'https://dir.example/c']]];
        $this->http->on('/markdown', $this->mdResponse())->on('/scrape', $this->hiddenHtml())->on('/scrape', $this->hiddenHtml());
        $llm = (new FakeLlm())->pushExtract($this->noPhoneRows())->pushExtract($linked)->pushExtract($linked);
        $reader = $this->htmlReader($llm);

        $out = $reader->read('https://dir.example/list?p=1', $this->contactSchema(), 'listing');

        $this->assertSame('html-llm', $out['via']);
        $this->assertSame('https://dir.example/a', $out['entries'][0]['_detail_url']);
        $this->assertCount(1, array_filter($out['notices'], static fn($n) => str_contains($n, 'own pages')));
        $this->assertSame(['dir.example'], $reader->htmlHosts());
        $this->assertSame('html-llm', $reader->read('https://dir.example/list?p=2', $this->contactSchema(), 'listing')['via']);
        $this->assertSame(1, $this->requestsTo('/markdown'), 'the next page goes straight to HTML');
    }

    public function test_listing_html_read_gives_the_llm_contact_data_held_in_inline_scripts(): void
    {
        // A listing page shaped like one a search read (fictional data): the phones are only in an app-state object.
        $page = (string) file_get_contents(__DIR__ . '/../fixtures/inline_data/listing_app_state.html');
        $this->http->on('/markdown', $this->mdResponse())->on('/scrape', new HttpResponse(200, $page));
        $llm = (new FakeLlm())->pushExtract($this->noPhoneRows())->pushExtract($this->phoneRows());

        $out = $this->htmlReader($llm)->read('https://dir.example/list', $this->contactSchema(), 'listing');

        $this->assertSame('html-llm', $out['via']);
        $prompt = $llm->lastUserMessage();
        foreach (['Dr. Alma Testa | phone_number: +212500000101', 'Dr. Bruno Fictif | phone_number: +212500000202', 'Clinique Exemple Nord | phone_number: +212600000303'] as $line) {
            $this->assertStringContainsString($line, $prompt, 'the reading LLM sees each entry with its phone');
        }
    }

    public function test_detail_page_without_the_wanted_fields_is_read_from_html_and_the_host_remembers_it(): void
    {
        $dir = sys_get_temp_dir() . '/sj_rec_html_' . bin2hex(random_bytes(4));
        $cache = new \App\Lib\Harvester\Read\PageCache($dir);
        $detail = '<html><body><h1>Dr A</h1><button>Show number</button>'
            . '<script>window.doctor = {"full_name":"Dr A","phone_number":"+212522000001"};</script></body></html>';
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => "# Dr A\nDentist"])))
            ->on('/scrape', new HttpResponse(200, $detail))
            ->on('/scrape', new HttpResponse(200, str_replace(['Dr A', '000001'], ['Dr B', '000002'], $detail)));
        $llm = (new FakeLlm())->pushExtract(['name' => 'Dr A'])->pushExtract(['name' => 'Dr A', 'phone' => '+212522000001'])
            ->pushExtract(['name' => 'Dr B', 'phone' => '+212522000002']);
        $reader = $this->htmlReader($llm);
        $reader->useCache($cache);

        $out = $reader->read('https://dir.example/dr-a', $this->contactSchema(), 'record', ['want' => ['phone']]);

        $this->assertSame('html-llm', $out['via']);
        $this->assertSame('+212522000001', $out['entries'][0]['phone']);
        $this->assertStringContainsString('phone_number: +212522000001', $llm->lastUserMessage());
        $this->assertCount(1, array_filter($out['notices'], static fn($n) => str_contains($n, "dir.example's detail pages")));
        $this->assertSame(['html_record' => true], $cache->hostOptions('dir.example'));

        // A later pass (a new reader over the same saved pages) reads the host's detail pages from HTML at once.
        $later = $this->htmlReader($llm);
        $later->useCache($cache);
        $out2 = $later->read('https://dir.example/dr-b', $this->contactSchema(), 'record', ['want' => ['phone']]);
        $this->assertSame('+212522000002', $out2['entries'][0]['phone']);
        $this->assertSame(1, $this->requestsTo('/markdown'), 'no second markdown call');
        $this->assertSame(2, $this->requestsTo('/scrape'));
    }

    public function test_a_detail_page_with_no_wanted_field_anywhere_does_not_stop_the_html_step_up(): void
    {
        // The host's first detail page has no phone in either view; the second one's markdown
        // hides it, and the same page is read from HTML at once.
        $md = new HttpResponse(200, json_encode(['markdown' => "# Dr\nDentist"]));
        $this->http->on('/markdown', $md)->on('/scrape', new HttpResponse(200, '<html><body><h1>Dr A</h1></body></html>'))
            ->on('/markdown', $md)->on('/scrape', new HttpResponse(200, '<html><body><script>window.d = {"name":"Dr B","phone":"+212522000002"};</script></body></html>'));
        $llm = (new FakeLlm())->pushExtract(['name' => 'Dr A'])->pushExtract(['name' => 'Dr A'])
            ->pushExtract(['name' => 'Dr B'])->pushExtract(['name' => 'Dr B', 'phone' => '+212522000002']);
        $reader = $this->htmlReader($llm);

        $this->assertSame('markdown-llm', $reader->read('https://dir.example/dr-a', $this->contactSchema(), 'record', ['want' => ['phone']])['via']);
        $out = $reader->read('https://dir.example/dr-b', $this->contactSchema(), 'record', ['want' => ['phone']]);

        $this->assertSame('html-llm', $out['via']);
        $this->assertSame('+212522000002', $out['entries'][0]['phone']);
        $this->assertSame(2, $this->requestsTo('/scrape'), 'each page read from HTML right after its markdown');
    }

    public function test_a_website_only_in_the_entitys_own_streamed_record_keeps_the_html_read_and_the_host_remembers_it(): void
    {
        // A product page whose site is only in the page data the framework streams in (no link,
        // no text): the reading LLM gives no website from either view, but the HTML copy holds the
        // product's own record, so the HTML read is the one kept, and the host's detail pages are read from HTML.
        $cache = new \App\Lib\Harvester\Read\PageCache(sys_get_temp_dir() . '/sj_rec_inline_' . bin2hex(random_bytes(4)));
        $chunk = '12:' . json_encode(['$', '$L20', null, ['product' => ['name' => 'Quillpad', 'websiteUrl' => 'https://www.quillpad.test']]]) . "\n";
        $html = '<html><head><script>self.__next_f.push(' . json_encode([1, $chunk]) . ')</script></head><body><h1>Quillpad</h1></body></html>';
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => "# Quillpad\nScraping API"])))->on('/scrape', new HttpResponse(200, $html));
        $llm = (new FakeLlm())->pushExtract(['name' => 'Quillpad', 'website' => ''])->pushExtract(['name' => 'Quillpad', 'website' => '']);
        $reader = $this->htmlReader($llm);
        $reader->useCache($cache);
        $schema = [new Field('name'), new Field('website', 'url')];

        $out = $reader->read('https://dir.example/software/quillpad', $schema, 'record', ['want' => ['website']]);

        $this->assertSame('html-llm', $out['via']);
        $this->assertSame($html, $out['html'], 'the copy that holds the record goes back with the read');
        $this->assertSame(['html_record' => true], $cache->hostOptions('dir.example'));
        $this->assertSame(0, $cache->hostCount('dir.example', 'html_no_gain:website'));
        $this->assertCount(2, $llm->calls, 'no call more than before');
    }

    public function test_a_long_detail_page_shows_its_inline_data_in_the_first_chunk(): void
    {
        // The page's visible text runs over three chunks; its phone is only in an inline script.
        // A record read stops at the first chunk that names the entry: that chunk must hold it.
        $visible = str_repeat('<p>' . str_repeat('Treatments and opening hours. ', 20) . '</p>', 12);
        $html = '<html><body><h1>Dr A</h1>' . $visible . '<script>window.doctor = {"full_name":"Dr A","phone_number":"+212522000009"};</script></body></html>';
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => "# Dr A\nDentist"])))->on('/scrape', new HttpResponse(200, $html));
        $llm = (new FakeLlm())->pushExtract(['name' => 'Dr A'])->pushExtract(['name' => 'Dr A', 'phone' => '+212522000009']);
        $uj = new UjeebuProvider($this->http, $this->meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0);
        $reader = new UjeebuPageReader($uj, $this->knowledge(), new LlmExtractor($llm, 'm', 2000), new RecipeFieldMapper(null, 'm', null), $uj, $this->meter);

        $out = $reader->read('https://dir.example/dr-a', $this->contactSchema(), 'record', ['want' => ['phone']]);

        $this->assertGreaterThan(3 * 2000, mb_strlen(strip_tags($visible)));
        $this->assertSame('+212522000009', $out['entries'][0]['phone']);
        $this->assertStringContainsString('phone_number: +212522000009', $llm->promptText(1), 'the first HTML chunk holds the page data');
        $this->assertCount(2, $llm->calls, 'one chunk was enough');
    }

    public function test_the_html_step_up_is_per_missing_field_and_its_misses_are_kept_across_passes(): void
    {
        $schema = [new Field('name'), new Field('phone', 'phone'), new Field('email', 'email')];
        $cache = new \App\Lib\Harvester\Read\PageCache(sys_get_temp_dir() . '/sj_nogain_' . bin2hex(random_bytes(4)));
        $md = new HttpResponse(200, json_encode(['markdown' => "# Dr\nDentist"]));
        $plain = new HttpResponse(200, '<html><body><h1>Dr</h1></body></html>');

        // The text view gives the phone, not the email: the page is read from HTML for the email.
        $this->http->on('/markdown', $md)->on('/scrape', new HttpResponse(200, '<html><body><script>window.d = {"name":"Dr A","email":"a@dr.example"};</script></body></html>'));
        $llm = (new FakeLlm())->pushExtract(['name' => 'Dr A', 'phone' => '+212522000001'])->pushExtract(['name' => 'Dr A', 'email' => 'a@dr.example']);
        $reader = $this->htmlReader($llm);
        $out = $reader->read('https://one.example/dr-a', $schema, 'record', ['want' => ['phone', 'email']]);
        $this->assertSame(['name' => 'Dr A', 'email' => 'a@dr.example', 'phone' => '+212522000001'], $out['entries'][0]);

        // On another host the phone is in neither view: three passes look for it in HTML, the fourth doesn't.
        for ($pass = 1; $pass <= 4; $pass++) {
            $this->http->on('/markdown', $md);
            $llm = (new FakeLlm())->pushExtract(['name' => 'Dr B']);
            if ($pass <= 3) {
                $this->http->on('/scrape', $plain);
                $llm->pushExtract(['name' => 'Dr B']);
            }
            $later = $this->htmlReader($llm);
            $later->useCache($cache);
            $before = $this->requestsTo('/scrape');
            $later->read("https://two.example/dr-b-{$pass}", $schema, 'record', ['want' => ['phone']]);
            $this->assertSame($pass <= 3 ? 1 : 0, $this->requestsTo('/scrape') - $before, "pass {$pass}");
        }
        $this->assertSame(3, $cache->hostCount('two.example', 'html_no_gain:phone'));
    }

    public function test_rows_with_contact_details_need_no_html(): void
    {
        $this->http->on('/markdown', $this->mdResponse());
        $llm = (new FakeLlm())->pushExtract($this->phoneRows());   // 2 of 3 filled: 33% empty
        $out = $this->htmlReader($llm)->read('https://dir.example/list', $this->contactSchema(), 'listing');
        $this->assertSame('markdown-llm', $out['via']);
        $this->assertSame(0, $this->requestsTo('/scrape'));
    }

    public function test_schema_without_contact_fields_or_too_few_rows_need_no_html(): void
    {
        $this->http->on('/markdown', $this->mdResponse())->on('/markdown', $this->mdResponse());
        $llm = (new FakeLlm())->pushExtract(['rows' => [['name' => 'A'], ['name' => 'B'], ['name' => 'C']]])
            ->pushExtract(['rows' => [['name' => 'A', 'phone' => ''], ['name' => 'B', 'phone' => '']]]);
        $reader = $this->htmlReader($llm);
        $this->assertSame('markdown-llm', $reader->read('https://x.example/1', $this->schema(), 'listing')['via']);
        $this->assertSame('markdown-llm', $reader->read('https://y.example/1', $this->contactSchema(), 'listing')['via']);
        $this->assertSame(0, $this->requestsTo('/scrape'));
    }

    public function test_no_html_is_fetched_once_the_llm_budget_is_spent_by_the_markdown_read(): void
    {
        $llmMeter = new \App\Lib\Harvester\LlmMeter();
        $llmMeter->setCapUsd(0.01);
        $this->http->on('/markdown', $this->mdResponse());
        $fake = (new FakeLlm())->pushExtract($this->noPhoneRows());
        $llm = new class($fake, $llmMeter) implements Llm {
            public function __construct(private FakeLlm $fake, private \App\Lib\Harvester\LlmMeter $m) {}
            public function complete(array $messages, array $opts = []): string { return $this->fake->complete($messages, $opts); }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                $this->m->record('extract', 'claude-haiku', 1_000_000, 0);   // this read spends the cap
                return $this->fake->extract($schema, $messages, $opts);
            }
        };
        $out = $this->htmlReader($llm, $llmMeter)->read('https://dir.example/list', $this->contactSchema(), 'listing');

        $this->assertSame('markdown-llm', $out['via']);
        $this->assertSame(0, $this->requestsTo('/scrape'), 'no paid fetch the LLM could not read');
    }

    /** A markdown page of about $n chars that takes $chunks chunks at a 400-char cap. */
    private function longMarkdown(int $lines): string
    {
        $md = '';
        for ($i = 1; $i <= $lines; $i++) {
            $md .= "- Dr {$i}, street {$i}, Austin, details of the practice number {$i}\n";
        }
        return $md;
    }

    private function chunkReader(Llm $llm, ?\App\Lib\Harvester\LlmMeter $llmMeter = null, int $maxChunks = 8): UjeebuPageReader
    {
        $uj = new UjeebuProvider($this->http, $this->meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0);
        return new UjeebuPageReader($uj, $this->knowledge(), new LlmExtractor($llm, 'm', 400), new RecipeFieldMapper(null, 'm', null), null, $this->meter, $llmMeter, $maxChunks);
    }

    private function longPage(int $lines = 14): void
    {
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => $this->longMarkdown($lines)]), ['Ujb-credits' => '2']));
    }

    public function test_three_chunk_page_yields_entries_from_every_chunk(): void
    {
        $this->longPage();
        $llm = (new FakeLlm())
            ->pushExtract(['rows' => [['name' => 'Dr 1'], ['name' => 'Dr 2']]])
            ->pushExtract(['rows' => [['name' => 'Dr 8']]])
            ->pushExtract(['rows' => [['name' => 'Dr 14']]])
            ->pushExtract(['rows' => [['name' => 'never read']]]);

        $out = $this->chunkReader($llm)->read('https://unknown.example/long', $this->schema(), 'listing');

        $this->assertSame(3, $out['chunks']);
        $this->assertCount(3, $llm->calls);
        $this->assertSame(['Dr 1', 'Dr 2', 'Dr 8', 'Dr 14'], array_column($out['entries'], 'name'));
        $this->assertStringContainsString('Dr 14,', $llm->promptText(2), 'the last chunk holds the end of the page');
    }

    public function test_chunk_duplicates_are_combined_by_identity(): void
    {
        $this->longPage();
        $llm = (new FakeLlm())
            ->pushExtract(['rows' => [['name' => 'Dr 5', 'location' => ''], ['name' => 'Dr 6']]])
            ->pushExtract(['rows' => [['name' => ' dr 5 ', 'location' => 'Austin'], ['name' => 'Dr 7']]])
            ->pushExtract(['rows' => [['name' => 'Dr 7']]]);

        $out = $this->chunkReader($llm)->read('https://unknown.example/long', $this->schema(), 'listing');

        $this->assertSame(['Dr 5', 'Dr 6', 'Dr 7'], array_column($out['entries'], 'name'));
        $this->assertSame('Austin', $out['entries'][0]['location'], 'the later copy fills the gap of the truncated one');
    }

    public function test_namesakes_with_different_values_on_one_page_stay_two_entries(): void
    {
        $this->longPage();
        $llm = (new FakeLlm())
            ->pushExtract(['rows' => [['name' => 'John Smith', 'company' => 'North Clinic', 'location' => '']]])
            ->pushExtract(['rows' => [['name' => 'John Smith', 'company' => 'South Clinic', 'location' => 'Austin']]])
            ->pushExtract(['rows' => []]);

        $out = $this->chunkReader($llm)->read('https://unknown.example/long', $this->schema(), 'listing');

        $this->assertCount(2, $out['entries']);
        $this->assertSame(['North Clinic', 'South Clinic'], array_column($out['entries'], 'company'));
        $this->assertSame('', $out['entries'][0]['location'], 'no cross-filling between namesakes');
    }

    public function test_an_overlap_copy_cut_short_is_one_entry_with_the_full_values(): void
    {
        $this->longPage();
        $llm = (new FakeLlm())
            ->pushExtract(['rows' => [['name' => 'John Smith', 'company' => 'North Cli']]])
            ->pushExtract(['rows' => [['name' => 'John Smith', 'company' => 'North Clinic', 'location' => 'Austin']]])
            ->pushExtract(['rows' => []]);

        $out = $this->chunkReader($llm)->read('https://unknown.example/long', $this->schema(), 'listing');

        $this->assertCount(1, $out['entries']);
        $this->assertSame('North Clinic', $out['entries'][0]['company'], 'the full value wins over the truncated one');
        $this->assertSame('Austin', $out['entries'][0]['location']);
    }

    public function test_chunking_stops_when_llm_budget_is_over(): void
    {
        $this->longPage();
        $llmMeter = new \App\Lib\Harvester\LlmMeter();
        $llmMeter->setCapUsd(0.01);
        $fake = (new FakeLlm())->pushExtract(['rows' => [['name' => 'Dr 1']]]);
        $llm = new class($fake, $llmMeter) implements Llm {
            public function __construct(private FakeLlm $fake, private \App\Lib\Harvester\LlmMeter $m) {}
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                $this->m->record('extract', 'claude-haiku', 1_000_000, 0);
                return $this->fake->extract($schema, $messages, $opts);
            }
        };

        $out = $this->chunkReader($llm, $llmMeter)->read('https://unknown.example/long', $this->schema(), 'listing');

        $this->assertCount(1, $fake->calls);
        $this->assertSame(['Dr 1'], array_column($out['entries'], 'name'));
        $this->assertSame(1, $out['chunks']);
    }

    public function test_chunking_stops_when_the_run_stop_check_is_true(): void
    {
        $this->longPage();
        $llm = (new FakeLlm())->pushExtract(['rows' => [['name' => 'Dr 1']]]);
        $stop = false;
        $hints = ['stop' => function () use (&$stop, $llm): bool { $stop = count($llm->calls) >= 1; return $stop; }];

        $out = $this->chunkReader($llm)->read('https://unknown.example/long', $this->schema(), 'listing', $hints);

        $this->assertCount(1, $llm->calls, 'the deadline passed after the first chunk');
        $this->assertSame(['Dr 1'], array_column($out['entries'], 'name'));
    }

    public function test_max_chunks_caps_calls(): void
    {
        $this->longPage(60);
        $llm = (new FakeLlm())->pushExtract(['rows' => []])->pushExtract(['rows' => []])->pushExtract(['rows' => []]);

        $out = $this->chunkReader($llm, null, 2)->read('https://unknown.example/long', $this->schema(), 'listing');

        $this->assertCount(2, $llm->calls);
        $this->assertSame(2, $out['chunks']);
        $this->assertStringContainsString('first 2 parts of unknown.example', implode(' ', $out['notices']));
    }

    public function test_record_mode_stops_at_the_first_chunk_with_an_identity_value(): void
    {
        $this->longPage();
        $llm = (new FakeLlm())
            ->pushExtract(['location' => 'Austin'])
            ->pushExtract(['name' => 'Dr X', 'location' => 'Austin'])
            ->pushExtract(['name' => 'Other']);

        $out = $this->chunkReader($llm)->read('https://unknown.example/rec', $this->schema(), 'record');

        $this->assertCount(2, $llm->calls);
        $this->assertSame('Dr X', $out['entries'][0]['name']);
    }

    public function test_a_short_page_is_one_chunk(): void
    {
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => '- Dr A']), ['Ujb-credits' => '1']));
        $llm = (new FakeLlm())->pushExtract(['rows' => [['name' => 'Dr A']]]);

        $out = $this->chunkReader($llm)->read('https://unknown.example/short', $this->schema(), 'listing');

        $this->assertSame(1, $out['chunks']);
    }

    public function test_a_page_that_ran_a_worker_out_of_memory_twice_is_not_read_again(): void
    {
        $url = 'https://video.example/watch?v=heavy';
        \App\Lib\Harvester\Read\PageInProgress::useCrashed([$url => 2]);
        try {
            $this->reader(new FakeLlm())->read($url, $this->schema(), 'record');
            $this->fail('the page was read');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ran out of memory twice', $e->getMessage());
        } finally {
            \App\Lib\Harvester\Read\PageInProgress::reset();
        }
        $this->assertSame(0.0, (float) $this->meter->total(), 'nothing was fetched');
    }

    /** @return list<Field> */
    private function articleSchema(): array
    {
        return [new Field('headline'), new Field('date', 'date')];
    }

    public function test_a_requested_range_value_the_filtered_copy_drops_is_read_from_the_full_copy(): void
    {
        $page = ['fit_markdown' => "# Buoy order signed\n\nThe maker signed.", 'markdown' => "Coast Wire | Home\n\n# Buoy order signed\n\nBy Ana Lima | 5 November 2026\n\nThe maker signed."];
        $this->http->on('/markdown', new HttpResponse(200, json_encode($page), ['Ujb-credits' => '1']))
            ->on('/markdown', new HttpResponse(200, json_encode($page), ['Ujb-credits' => '1']));
        $llm = (new FakeLlm())->pushExtract(['headline' => 'Buoy order signed'])->pushExtract(['headline' => 'Buoy order signed', 'date' => '2026-11-05']);

        $out = $this->reader($llm)->read('https://coast.test/a2', $this->articleSchema(), 'record', ['ranges' => ['date'], 'range_fields' => ['date']]);

        $this->assertSame('2026-11-05', $out['entries'][0]['date']);
        $this->assertSame('Buoy order signed', $out['entries'][0]['headline']);
        $this->assertStringContainsString('5 November 2026', (string) $out['text'], 'the value is traced to the copy it was read on');
        $this->assertCount(2, $llm->calls);
        $this->assertStringContainsString('5 November 2026', $llm->lastUserMessage());
    }

    public function test_the_full_copy_gives_only_the_missing_range_values(): void
    {
        $page = ['fit_markdown' => "# Buoy order signed\n\nBy Ana Lima", 'markdown' => "Menu\n# Buoy order signed\nBy Ana Lima | 5 November 2026\nRelated: Wave farm opens"];
        $this->http->on('/markdown', new HttpResponse(200, json_encode($page)))->on('/markdown', new HttpResponse(200, json_encode($page)));
        $llm = (new FakeLlm())->pushExtract(['headline' => 'Buoy order signed'])->pushExtract(['headline' => 'Wave farm opens', 'date' => '2026-11-05']);

        $out = $this->reader($llm)->read('https://coast.test/a2', $this->articleSchema(), 'record', ['ranges' => ['date']]);

        $this->assertSame(['headline' => 'Buoy order signed', 'date' => '2026-11-05'], $out['entries'][0]);
    }

    public function test_a_read_that_gives_its_range_value_or_wants_none_reads_its_copy_only(): void
    {
        $page = ['fit_markdown' => "# Buoy order signed\n\n5 November 2026", 'markdown' => "Menu\n# Buoy order signed\n5 November 2026"];
        $this->http->on('/markdown', new HttpResponse(200, json_encode($page)))->on('/markdown', new HttpResponse(200, json_encode($page)));
        $llm = (new FakeLlm())->pushExtract(['headline' => 'Buoy order signed', 'date' => '2026-11-05'])->pushExtract(['headline' => 'Buoy order signed']);

        $reader = $this->reader($llm);
        $this->assertSame('2026-11-05', $reader->read('https://coast.test/a2', $this->articleSchema(), 'record', ['ranges' => ['date']])['entries'][0]['date']);
        $this->assertSame([], array_diff_key($reader->read('https://coast.test/a3', $this->articleSchema(), 'record')['entries'][0], ['headline' => 1]), 'no range wanted: no second read');
        $this->assertCount(2, $llm->calls);
        $this->assertCount(2, array_filter($this->http->requested, static fn(string $u): bool => str_contains($u, '/markdown')));
    }

    public function test_a_range_date_the_page_text_lacks_is_taken_from_the_entitys_structured_data(): void
    {
        $html = '<html><head><meta property="og:type" content="article"><script type="application/ld+json">'
            . '{"@context":"https://schema.org","@graph":[{"@type":"WebPage","datePublished":"2020-01-01"},{"@type":"NewsArticle","headline":"Buoy order signed","datePublished":"2026-11-05T08:30:00Z"}]}'
            . '</script></head><body><h1>Buoy order signed</h1><p>The maker signed.</p></body></html>';
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => "# Buoy order signed\n\nThe maker signed."])))
            ->on('/scrape', new HttpResponse(200, $html));
        $llm = (new FakeLlm())->pushExtract(['headline' => 'Buoy order signed'])->pushExtract(['headline' => 'Buoy order signed']);

        $out = $this->htmlReader($llm)->read('https://coast.test/a2', $this->articleSchema(), 'record', ['want' => ['date'], 'ranges' => ['date'], 'range_fields' => ['date']]);

        $this->assertSame('2026-11-05', $out['entries'][0]['date']);
    }

    public function test_the_entitys_structured_publication_date_wins_over_the_date_the_reader_took(): void
    {
        $html = '<html><head><script type="application/ld+json">{"@type":"NewsArticle","headline":"Buoy order signed","datePublished":"2026-11-02T08:30:00Z","dateModified":"2026-11-12T09:00:00Z"}</script>'
            . '</head><body><h1>Buoy order signed</h1><p>Updated 12 November 2026</p></body></html>';
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => "# Buoy order signed\n\nThe maker signed."])))
            ->on('/scrape', new HttpResponse(200, $html));
        $llm = (new FakeLlm())->pushExtract(['headline' => 'Buoy order signed'])->pushExtract(['headline' => 'Buoy order signed', 'date' => '2026-11-12']);

        $out = $this->htmlReader($llm)->read('https://coast.test/a2', $this->articleSchema(), 'record', ['want' => ['date'], 'ranges' => ['date'], 'range_fields' => ['date']]);

        $this->assertSame('2026-11-02', $out['entries'][0]['date'], 'the page\'s own structured data dates its article: datePublished, not the updated date read');
    }

    public function test_structured_dates_are_not_guessed_for_one_of_two_range_dates(): void
    {
        $html = '<html><head><script type="application/ld+json">{"@type":"Event","name":"Wave Summit","startDate":"2027-03-02"}</script></head><body><h1>Wave Summit</h1></body></html>';
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => "# Wave Summit"])))->on('/scrape', new HttpResponse(200, $html));
        $llm = (new FakeLlm())->pushExtract(['headline' => 'Wave Summit'])->pushExtract(['headline' => 'Wave Summit']);
        $schema = [new Field('headline'), new Field('start_date', 'date'), new Field('end_date', 'date')];

        $out = $this->htmlReader($llm)->read('https://summit.test/', $schema, 'record', ['want' => ['end_date'], 'ranges' => ['end_date'], 'range_fields' => ['start_date', 'end_date']]);

        $this->assertArrayNotHasKey('end_date', array_filter($out['entries'][0] ?? []));
    }
}
