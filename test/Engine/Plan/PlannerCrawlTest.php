<?php

declare(strict_types=1);

namespace App\Test\Engine\Plan;

use App\Lib\Engine\Access\{PageType, ReadError, ReadFacts};
use App\Lib\Engine\Plan\{Arsenal, CrawlSite, PlanCheck, SourcePlan, SourcePlanDrafter, SourcePlanPrompt};
use App\Lib\Engine\Run\PlanPriors;
use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Service\{PlanDrafter, PlanSources};
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * Crawling as a choice of the v2 planner (the parked planner_crawl): the tool list offers crawl_site, with
 * its credits a page and when it pays, only where the search's providers can crawl; the plan check makes it a crawl the
 * pass can start (a start page on the site, a pattern, a role, within the crawl tool's caps and the pass's credits) or
 * leaves it out saying why; the plan's `crawls` hold it, the plan card lists it and the action model knows its rank. Off,
 * the prompt, the schema and the plans are byte for byte as they were (recorded answers replay). The planner's answers are
 * faked: no live call.
 */
final class PlannerCrawlTest extends TestCase
{
    use CommittedSwitches;

    /** The data APIs (on as committed) are off here: the techUK members' search is offered Wikidata since 2026-11-26, which is not what these tests read. */
    private const DATA_APIS = \App\Lib\Engine\DataApi\DataApis::SWITCH;

    private string|false $edition = false;

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->parked([], [CrawlSite::SWITCH, self::DATA_APIS]);   // planner_crawl is on as committed: each test starts with it off (on())
        $this->edition = getenv('SCOURJET_EDITION');
        putenv('SCOURJET_EDITION=hosted');
    }

    protected function tearDown(): void
    {
        putenv($this->edition === false ? 'SCOURJET_EDITION' : 'SCOURJET_EDITION=' . $this->edition);
        $this->restoreSwitches();
    }

    private function on(): void
    {
        $this->parked([CrawlSite::SWITCH], [self::DATA_APIS]);
    }

    /** The arsenal of the bundled site guides and API description, with providers.yml. */
    private static function arsenal(): Arsenal
    {
        $root = dirname(__DIR__, 3);
        $k = UjeebuKnowledge::fromDir($root . '/app/Config/knowledge/ujeebu');
        return new Arsenal($k, ToolCatalog::fromParts($k, ToolCatalog::curatedFile()), null, null, ProviderCatalog::fromFile($root . '/app/Config/providers.yml'));
    }

    private static function model(array ...$answers): Llm
    {
        return new class ($answers) implements Llm {
            /** @var list<array> */
            public array $asked = [];
            public function __construct(private array $answers) {}
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                $this->asked[] = ['schema' => $schema, 'messages' => $messages, 'opts' => $opts];
                return array_shift($this->answers) ?? [];
            }
        };
    }

    private static function fallback(): PlanDrafter
    {
        return new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array { return ['queries' => ['v1 words'], 'inputs' => [], 'sources' => []]; }
        };
    }

    private static function search(int $credits = 1000): Dataset
    {
        return Dataset::fromArray([
            'id' => 'ds1', 'workspaceId' => 'w1', 'name' => 'x', 'templateKey' => 'custom', 'objective' => 'Member companies of techUK with name and website',
            'providers' => [], 'dedupKey' => [], 'output' => [], 'status' => \App\Lib\Harvester\Domain\DatasetStatus::cases()[0]->value, 'stats' => [],
            'schema' => [['name' => 'name', 'type' => 'text', 'required' => true], ['name' => 'website', 'type' => 'url']],
            'sources' => ['entity_type' => 'company', 'serp_lang' => 'en', 'serp_location' => 'United Kingdom', 'engine' => 'v2'],
            'budget' => ['max_credits' => $credits, 'max_rows' => 200],
        ]);
    }

    private const CRAWL = ['tool' => 'crawl_site', 'site' => 'members.example.org', 'url' => 'https://www.members.example.org/membership/members',
        'pattern' => '/membership/members/', 'role' => 'holds_detail', 'fallback' => 'site_web_search', 'why' => 'each member has its own page, no search, no full list'];

    private static function answer(array ...$more): array
    {
        return ['one_row' => 'a member company of techUK', 'named' => [], 'actions' => [
            ['tool' => 'web_search', 'query' => 'techUK member companies', 'why' => 'pages that list them'],
            ...$more,
        ], 'notes' => []];
    }

    public function test_off_the_prompt_the_schema_and_the_plan_are_byte_for_byte_as_they_were(): void
    {
        // The system prompt and the schema as recorded answers were asked with (their bytes before planner_crawl), with
        // multi_country_reading (on as committed, it adds its place rules to the system prompt) off.
        $this->parked([], [CrawlSite::SWITCH, 'multi_country_reading', self::DATA_APIS]);
        $this->assertSame('1586cf34f13eba4391d2d6ee7c75ba0d98c34b904ea063f01790bce2114dc15c', hash('sha256', SourcePlanPrompt::SYSTEM));
        $this->assertSame('c58fc6f4de693e402fc1b16af0a6354adada2b36483f4af78e7d72669040fdf7', hash('sha256', (string) json_encode(SourcePlanPrompt::SCHEMA)));
        $this->assertSame('b901e0a541bcca3045dc486f109943630d8963f3c653389feae9db457a65942d', hash('sha256', (string) json_encode(SourcePlanPrompt::schema(true))));
        $this->assertSame(SourcePlanPrompt::SCHEMA, SourcePlanPrompt::schema());

        $llm = self::model(self::answer(self::CRAWL));
        $body = (new SourcePlanDrafter($llm, 'm', self::fallback(), self::arsenal()))->draft(self::search());
        $asked = $llm->asked[0];
        $this->assertSame(SourcePlanPrompt::SCHEMA, $asked['schema']);
        $this->assertSame(str_replace('MAX_ACTIONS', (string) \App\Lib\Engine\Thresholds::get('plan.max_actions'), SourcePlanPrompt::SYSTEM), $asked['messages'][0]['content']);
        $this->assertStringNotContainsString('crawl', $asked['messages'][1]['content'], 'no crawl in the tool list');
        $this->assertArrayNotHasKey('crawls', $body);
        $this->assertSame(['web_search'], array_column($body['v2']['actions'], 'tool'));
        $this->assertContains('Left out a step with an unknown tool (crawl_site)', $body['v2']['notes'], 'a crawl in an answer is an unknown tool, as before');

        // On, where no crawl can run (the crawl tool off): asked exactly as off.
        $this->parked([CrawlSite::SWITCH], ['crawl_tool', 'multi_country_reading', self::DATA_APIS]);
        $again = self::model(self::answer());
        (new SourcePlanDrafter($again, 'm', self::fallback(), self::arsenal()))->draft(self::search());
        $this->assertSame([$asked['schema'], $asked['messages']], [$again->asked[0]['schema'], $again->asked[0]['messages']]);
    }

    public function test_on_the_tool_list_offers_a_crawl_with_its_cost_and_when_it_pays_and_the_answer_may_plan_one(): void
    {
        $this->on();
        $line = "- crawl_site: a crawl of one site's section from a start page, each page whose address fits its pattern read once (about 10 credits a page, "
            . 'at most 30 pages a pass); it pays only for a site that holds many rows of this kind on its own pages, with no search of its own and no listing '
            . 'that shows them all; never for a site with a search or a few pages';
        $a = self::arsenal()->forSearch(self::search());
        $this->assertTrue($a->crawls());
        $this->assertStringContainsString("\n- read_listing: one page that lists many rows, read and paged (a page read costs about 10 credits, its reading AI included in the estimate)\n"
            . $line . "\n", $a->promptText(), 'after the listing read, its credits a page and its pages a pass from the catalog');

        $llm = self::model(self::answer(self::CRAWL));
        (new SourcePlanDrafter($llm, 'm', self::fallback(), self::arsenal()))->draft(self::search());
        [$schema, $messages] = [$llm->asked[0]['schema'], $llm->asked[0]['messages']];
        $this->assertStringContainsString("   - read_listing: one page that lists many rows of this kind (url: its exact address; give one only when you are sure it exists).\n"
            . SourcePlanPrompt::CRAWL_STEP . "   Mark the person's named sources", $messages[0]['content']);
        $this->assertStringContainsString($line, $messages[1]['content']);
        $item = $schema['properties']['actions']['items']['properties'];
        $this->assertSame([...SourcePlanPrompt::SCHEMA['properties']['actions']['items']['properties']['tool']['enum'], 'crawl_site'], $item['tool']['enum']);
        $this->assertSame(['tool', 'query', 'site', 'url', 'pattern', 'language', 'place', 'role', 'fallback', 'named', 'why'], array_keys($item));
        $this->assertSame(SourcePlanPrompt::schema(true)['properties']['patterns'], SourcePlanPrompt::schema(true, true)['properties']['patterns'], 'with the playbook too');
    }

    public function test_a_planned_crawl_is_kept_with_its_start_page_pattern_role_and_size_and_reaches_the_plan_card_and_the_ranks(): void
    {
        $this->on();
        $body = (new SourcePlanDrafter(self::model(self::answer(self::CRAWL)), 'm', self::fallback(), self::arsenal()))->draft(self::search());
        $this->assertSame([['url' => 'https://www.members.example.org/membership/members', 'include' => ['/membership/members/**'], 'role' => 'holds_detail', 'pages' => 30,
            'why' => 'each member has its own page, no search, no full list']], $body['crawls'], 'a path with no * is its section; 30 pages: the share of 1,000 credits buys them');
        $crawl = $body['v2']['actions'][1];
        $this->assertSame(['tool' => 'crawl_site', 'url' => 'https://www.members.example.org/membership/members', 'site' => 'members.example.org',
            'pattern' => '/membership/members/**', 'role' => 'holds_detail', 'fallback' => 'site_web_search', 'why' => self::CRAWL['why']], $crawl);
        $this->assertSame([], $body['seeds'], 'the crawl reads its start page: it is no listing seed of the plan');
        $this->assertSame([['url' => 'https://www.members.example.org/membership/members', 'include' => ['/membership/members/**'], 'role' => 'holds_detail', 'pages' => 30,
            'why' => self::CRAWL['why']]], CrawlSite::ofBody($body), 'what the pass starts');

        // A smaller pass: its share (half of 100 credits) buys 5 pages.
        $small = (new SourcePlanDrafter(self::model(self::answer(['role' => 'lists_rows', 'pattern' => '/membership/members?page=*'] + self::CRAWL)), 'm', self::fallback(), self::arsenal()))->draft(self::search(100));
        $this->assertSame(['url' => self::CRAWL['url'], 'include' => ['/membership/members?page=*'], 'role' => 'lists_rows', 'pages' => 5, 'why' => self::CRAWL['why']], $small['crawls'][0]);

        // The plan card's line, its rank and reason the plan's.
        $lines = (new PlanSources(ToolCatalog::fromParts(null, ToolCatalog::curatedFile()), 10))->of($body);
        $this->assertSame(['web_search', 'crawl'], array_map(static fn(array $l): string => $l['tool'] === 'serp:search' ? 'web_search' : $l['tool'], $lines));
        $this->assertSame('members.example.org, Site crawls: www.members.example.org/membership/members/** (up to 30 pages) · from www.members.example.org/membership/members',
            PlanSources::text($lines[1]));
        $this->assertSame(self::CRAWL['why'], $lines[1]['why']);
        $this->assertSame(['part' => 'sites', 'fields' => ['op' => 'remove', 'kind' => 'crawl', 'value' => self::CRAWL['url']]], $lines[1]['remove']);

        // The action model knows its rank: the job a pass starts for it is the planned action.
        $priors = PlanPriors::fromPlanBody($body);
        $root = new \App\Lib\Harvester\Frontier\Cursor(\App\Lib\Harvester\Frontier\Cursor::SEED_URL, 'crawl:crawl:members.example.org:abc', '',
            ['crawl' => 'crawl', 'crawl_request' => ['urls' => [self::CRAWL['url']]], 'crawl_planned' => 'holds_detail'], \App\Lib\Harvester\Frontier\Cursor::FROM_POLICY);
        $this->assertSame(1, $priors->rank($root));
        $this->assertSame('crawl:members.example.org', PlanPriors::actionKey($crawl));
        $tool = new \App\Lib\Harvester\Frontier\Cursor(\App\Lib\Harvester\Frontier\Cursor::SEED_URL, 'crawl:crawl:members.example.org:def', '',
            ['crawl' => 'crawl', 'crawl_request' => ['urls' => [self::CRAWL['url']]]], \App\Lib\Harvester\Frontier\Cursor::FROM_POLICY);
        $this->assertNull($priors->rank($tool), 'a crawl the tool started on its own is no planned action');
    }

    public function test_a_crawl_the_check_cannot_run_is_left_out_saying_why(): void
    {
        \App\Test\Support\FullKnowledge::need();
        $this->on();
        $check = static function (array $crawl, int $credits = 1000, ?ReadFacts $reads = null): array {
            $c = new PlanCheck(self::arsenal()->forSearch(self::search($credits)), 40, $reads, $credits);
            $plan = $c->check(SourcePlan::fromAnswer(self::answer($crawl)), 'member companies of techUK');
            return [array_values(array_filter($plan->actions, static fn(array $a): bool => $a['tool'] === 'crawl_site')), $c->notes()];
        };
        [$kept, $notes] = $check(['url' => 'https://elsewhere.example/members'] + self::CRAWL);
        $this->assertSame([[], ['Left out crawling members.example.org: a crawl needs its start page on the site']], [$kept, $notes]);
        [$kept, $notes] = $check(['pattern' => '/'] + self::CRAWL);
        $this->assertSame([[], ['Left out crawling members.example.org: a crawl needs the address pattern of the pages that hold the rows']], [$kept, $notes], 'never the whole site');
        [$kept, $notes] = $check(['site' => 'expedia.com', 'url' => 'https://www.expedia.com/hotels'] + self::CRAWL);
        $this->assertSame([[], ['Left out crawling expedia.com: blocked or behind a login']], [$kept, $notes]);
        $facts = ReadFacts::inMemory();
        $blocked = ReadError::of('Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 403"}');
        $facts->failed('members.example.org', PageType::DETAIL, $blocked);
        $facts->failed('members.example.org', PageType::DETAIL, $blocked);
        [$kept, $notes] = $check(self::CRAWL, 1000, $facts);
        $this->assertSame([[], ["Left out crawling members.example.org: its records' own pages failed to read in earlier searches"]], [$kept, $notes]);
        [$kept, $notes] = $check(self::CRAWL, 15);
        $this->assertSame([[], ["Left out crawling members.example.org: its share of the pass's 15 credits (7) is less than a page (10 credits)"]], [$kept, $notes]);

        // At most the crawl tool's max_jobs (2) a plan: the first ones kept.
        $c = new PlanCheck(self::arsenal()->forSearch(self::search()), 40, null, 1000);
        $plan = $c->check(SourcePlan::fromAnswer(self::answer(self::CRAWL, ['url' => 'https://b.example/list', 'site' => 'b.example', 'pattern' => '/list/*'] + self::CRAWL,
            ['url' => 'https://c.example/list', 'site' => 'c.example', 'pattern' => '/list/*'] + self::CRAWL)), 'x');
        $this->assertSame(['members.example.org', 'b.example'], array_column(array_values(array_filter($plan->actions, static fn(array $a): bool => $a['tool'] === 'crawl_site')), 'site'));
        $this->assertContains('Left out crawling c.example: at most 2 crawls a pass', $c->notes());

        // One crawl a site a pass: a second one's patterns join the first's.
        $c = new PlanCheck(self::arsenal()->forSearch(self::search()), 40, null, 1000);
        $plan = $c->check(SourcePlan::fromAnswer(self::answer(self::CRAWL, ['pattern' => '/membership/members?page=*'] + self::CRAWL)), 'x');
        $kept = array_values(array_filter($plan->actions, static fn(array $a): bool => $a['tool'] === 'crawl_site'));
        $this->assertSame([['/membership/members/**', '/membership/members?page=*']], array_column($kept, 'include'));
    }

    public function test_self_hosted_without_a_ujeebu_page_provider_no_crawl_is_offered_and_the_check_says_why(): void
    {
        $this->on();
        putenv('SCOURJET_EDITION=self-hosted');
        $a = self::arsenal()->forSearch(self::search(), ['SERPER_API_KEY' => 's', 'SCRAPERAPI_KEY' => 'p']);
        $this->assertFalse($a->crawls());
        $this->assertStringNotContainsString('crawl_site', $a->promptText());
        $c = new PlanCheck($a, 40, null, 1000);
        $c->check(SourcePlan::fromAnswer(self::answer(self::CRAWL)), 'x');
        $this->assertSame(["Left out crawling members.example.org: a site is crawled with Ujeebu's crawl jobs; this install's page provider is ScraperAPI"], $c->notes());
        $this->assertTrue(self::arsenal()->forSearch(self::search(), ['UJEEBU_PROD_KEY' => 'k'])->crawls(), 'Ujeebu configured: as hosted');
    }

    public function test_a_pass_starts_the_plan_s_crawls_only_with_the_switch_on(): void
    {
        $body = ['queries' => ['x'], 'crawls' => [['url' => self::CRAWL['url'], 'include' => ['/membership/members/**'], 'role' => 'holds_detail', 'pages' => 30, 'why' => 'w'],
            ['url' => 'not an address', 'include' => ['/a/*']], ['url' => 'https://b.example/x', 'include' => []]]];
        $this->assertSame([], \App\Lib\Harvester\Service\EngineRunExecutor::plannedCrawls($body), 'off: no plan\'s crawl starts, whatever the plan holds');
        $this->on();
        $this->assertSame([['url' => self::CRAWL['url'], 'include' => ['/membership/members/**'], 'role' => 'holds_detail', 'pages' => 30, 'why' => 'w']],
            \App\Lib\Harvester\Service\EngineRunExecutor::plannedCrawls($body), 'on: each crawl with a start page and a pattern');
        $this->assertSame([], \App\Lib\Harvester\Service\EngineRunExecutor::plannedCrawls(['queries' => ['x']]));
    }

    public function test_a_pattern_is_a_path_on_the_site_and_a_section_with_no_star_is_its_pages_at_any_depth(): void
    {
        $this->assertSame(['/members/**'], CrawlSite::patterns('/members/', 'example.org'));
        $this->assertSame(['/members/*'], CrawlSite::patterns('https://www.example.org/members/*', 'example.org'), 'an address on the site');
        $this->assertSame(['/members?page=*'], CrawlSite::patterns('example.org/members?page=*', 'example.org'));
        $this->assertSame(['/a/*', '/b/**'], CrawlSite::patterns('/a/*, /b', 'example.org'), 'a few, apart');
        $this->assertSame([], CrawlSite::patterns('https://other.example/members/*', 'example.org'), 'never another host');
        $this->assertSame([], CrawlSite::patterns('/', 'example.org'), 'never the whole site');
        $this->assertSame([], CrawlSite::patterns('/**', 'example.org'));
        $this->assertSame([], CrawlSite::patterns('members', 'example.org'), 'a path starts with /');
        $this->assertSame(['/*'], CrawlSite::patterns('/*', 'example.org'), 'the pages right under the root are a layout (a store\'s apps)');
        $this->assertSame('holds_detail', CrawlSite::role('Holds_Detail'));
        $this->assertSame('lists_rows', CrawlSite::role(''));
    }
}
