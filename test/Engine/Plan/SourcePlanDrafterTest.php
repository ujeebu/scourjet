<?php

declare(strict_types=1);

namespace App\Test\Engine\Plan;

use App\Lib\Engine\Plan\Arsenal;
use App\Lib\Engine\Plan\SourcePlanDrafter;
use App\Lib\Engine\Run\PlanPriors;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\PlanVersion;
use App\Lib\Harvester\Knowledge\ToolCatalog;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Service\PlanDrafter;
use PHPUnit\Framework\TestCase;

final class SourcePlanDrafterTest extends TestCase
{
    /** A model that answers from a script and keeps what it was asked. */
    private static function model(array ...$answers): Llm
    {
        return new class ($answers) implements Llm {
            /** @var list<array> */
            public array $asked = [];
            public function __construct(private array $answers) {}
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                $this->asked[] = ['messages' => $messages, 'opts' => $opts];
                return array_shift($this->answers) ?? [];
            }
        };
    }

    private static function fallback(): PlanDrafter
    {
        return new class implements PlanDrafter {
            public int $calls = 0;
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array
            {
                $this->calls++;
                return ['queries' => ['v1 words'], 'inputs' => [], 'sources' => []];
            }
        };
    }

    private static function arsenal(): Arsenal
    {
        $k = UjeebuKnowledge::installed();
        return new Arsenal($k, ToolCatalog::installed($k));
    }

    private static function dataset(string $request = 'Bakeries in Lille with name, phone and website'): Dataset
    {
        return Dataset::fromArray([
            'id' => 'ds1', 'workspaceId' => 'w1', 'name' => 'x', 'templateKey' => 'custom', 'objective' => $request, 'providers' => [], 'dedupKey' => [],
            'output' => [], 'status' => \App\Lib\Harvester\Domain\DatasetStatus::cases()[0]->value, 'stats' => [],
            'schema' => [['name' => 'name', 'type' => 'text', 'required' => true], ['name' => 'phone', 'type' => 'phone']],
            'sources' => ['entity_type' => 'bakery', 'serp_lang' => 'fr', 'serp_location' => 'Lille', 'engine' => 'v2'],
            'budget' => ['max_credits' => 1000, 'max_rows' => 100],
        ]);
    }

    private const GOOD = [
        'one_row' => 'a bakery in Lille',
        'named' => [],
        'actions' => [
            ['tool' => 'maps_search', 'query' => 'boulangerie Lille', 'why' => 'places as rows'],
            ['tool' => 'web_search', 'query' => 'boulangeries Lille', 'why' => 'pages that list them'],
            ['tool' => 'web_search', 'query' => 'bakeries Lille', 'language' => 'en', 'why' => 'English pages'],
            ['tool' => 'read_listing', 'site' => 'listing.test', 'url' => 'https://listing.test/bakeries/lille', 'role' => 'lists_rows', 'why' => 'a listing'],
            ['tool' => 'site_search', 'site' => 'nosearch.test', 'query' => 'boulangerie', 'role' => 'lists_rows', 'why' => 'its search'],
        ],
        'notes' => ['bakeries only, no cafes'],
    ];

    public function test_a_checked_plan_becomes_v1s_keys_and_a_ranked_v2_block(): void
    {
        $llm = self::model(self::GOOD);
        $body = (new SourcePlanDrafter($llm, 'deciding-model', self::fallback(), self::arsenal()))->draft(self::dataset());
        $this->assertSame('deciding-model', $llm->asked[0]['opts']['model'], 'the deciding model is asked by name');
        $this->assertContains('boulangeries Lille', $body['queries'], 'a web search in the search\'s own language and place is a plain query');
        $this->assertContains(['query' => 'boulangerie Lille', 'params' => ['search_type' => 'maps']], $body['inputs']);
        $this->assertContains(['query' => 'bakeries Lille', 'params' => ['lang' => 'en']], $body['inputs']);
        $this->assertSame(['https://listing.test/bakeries/lille'], $body['seeds']);
        $this->assertSame('scrape.css', $body['sources'][0]['tool'], 'the listing reaches discovery as the plan\'s seed step');
        $this->assertContains('site:nosearch.test boulangerie', $body['queries'], 'a site with no search of its own is searched on the web');
        $this->assertSame('bakery', $body['entity_type']);
        $tools = array_column($body['v2']['actions'], 'tool');
        $this->assertSame(['maps_search', 'web_search', 'web_search', 'read_listing', 'site_web_search'], $tools);
        $this->assertNotEmpty(array_filter($body['v2']['notes'], static fn(string $n): bool => str_contains($n, 'nosearch.test')));
    }

    public function test_the_plans_ranks_reach_the_action_model(): void
    {
        $body = (new SourcePlanDrafter(self::model(self::GOOD), 'm', self::fallback(), self::arsenal()))->draft(self::dataset());
        $priors = PlanPriors::fromPlanBody($body);
        $maps = \App\Lib\Harvester\Frontier\Cursor::forInput(new \App\Lib\Harvester\Discovery\DiscoveryInput('query', 'boulangerie Lille', ['search_type' => 'maps']));
        $site = \App\Lib\Harvester\Frontier\Cursor::forInput(new \App\Lib\Harvester\Discovery\DiscoveryInput('query', 'site:nosearch.test boulangerie'));
        $this->assertSame(0, $priors->rank($maps));
        $this->assertSame(4, $priors->rank($site));
    }

    public function test_named_holds_only_for_what_the_request_itself_names(): void
    {
        $answer = self::GOOD;
        $answer['actions'][3]['named'] = true;                                         // listing.test: in the request
        $answer['actions'][1]['named'] = true;                                         // a web search the model calls named: not
        $body = (new SourcePlanDrafter(self::model($answer), 'm', self::fallback(), self::arsenal()))
            ->draft(self::dataset('Bakeries in Lille from listing.test with name, phone and website'));
        $pinned = array_values(array_filter($body['v2']['actions'], static fn(array $a): bool => !empty($a['pinned'])));
        $this->assertCount(1, $pinned);
        $this->assertSame('read_listing', $pinned[0]['tool']);
        $this->assertSame('read_listing', $body['v2']['actions'][0]['tool'], 'the named source goes first');
    }

    public function test_a_plan_with_no_web_search_gets_one(): void
    {
        $answer = ['one_row' => 'a bakery', 'named' => [], 'actions' => [['tool' => 'maps_search', 'query' => 'boulangerie Lille', 'why' => 'x']]];
        $body = (new SourcePlanDrafter(self::model($answer), 'm', self::fallback(), self::arsenal()))->draft(self::dataset());
        $this->assertContains('boulangerie Lille', $body['queries']);
        $this->assertContains('Added a plain web search', $body['v2']['notes']);
    }

    public function test_a_plan_that_fails_its_checks_is_asked_again_then_falls_back_to_v1s_planner(): void
    {
        $bad = ['one_row' => 'x', 'named' => [], 'actions' => [['tool' => 'teleport', 'why' => 'x']]];
        $llm = self::model($bad, $bad);
        $fallback = self::fallback();
        $body = (new SourcePlanDrafter($llm, 'm', $fallback, self::arsenal()))->draft(self::dataset());
        $this->assertCount(2, $llm->asked, 'asked once more');
        $this->assertStringContainsString('failed the checks', (string) end($llm->asked[1]['messages'])['content']);
        $this->assertSame(1, $fallback->calls);
        $this->assertSame(['v1 words'], $body['queries']);
        $this->assertStringContainsString('earlier planner', $body['v2']['fallback']);
    }

    public function test_the_prompt_carries_the_arsenal_and_the_memory(): void
    {
        $memory = new class implements \App\Lib\Engine\Memory\SourceMemory {
            public function familyPriors(Dataset $d): array { return []; }
            public function lines(Dataset $d, int $max = 12): array { return ['search:maps (lille|fr): 40 kept rows for 50 credits over 2 runs']; }
            public function record(Dataset $d, array $trace): void {}
        };
        $llm = self::model(self::GOOD);
        (new SourcePlanDrafter($llm, 'm', self::fallback(), self::arsenal(), $memory))->draft(self::dataset());
        $user = $llm->asked[0]['messages'][1]['content'];
        $this->assertStringContainsString('maps_search', $user);
        $this->assertStringContainsString('40 kept rows for 50 credits', $user);
        $this->assertStringContainsString('Bakeries in Lille', $user);
        // The model is told the figures are measured, to prefer the fewest credits a kept row, and what a detail-only site costs.
        $system = $llm->asked[0]['messages'][0]['content'];
        $this->assertStringContainsString('measured on earlier searches', $system);
        $this->assertStringContainsString('fewest credits a kept row', $system);
        $this->assertStringContainsString("only on each entry's own page costs a page read for every row", $system);
    }

    /** listing.test's listing pages failed twice in earlier searches; slow.test's home page once. */
    private static function reads(): \App\Lib\Engine\Access\ReadFacts
    {
        $blocked = \App\Lib\Engine\Access\ReadError::of('Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 403"}');
        $f = \App\Lib\Engine\Access\ReadFacts::inMemory();
        $f->failed('listing.test', \App\Lib\Engine\Access\PageType::LISTING, $blocked);
        $f->failed('listing.test', \App\Lib\Engine\Access\PageType::LISTING, $blocked);
        $f->failed('slow.test', \App\Lib\Engine\Access\PageType::HOME, \App\Lib\Engine\Access\ReadError::of('the read timed out'));
        return $f;
    }

    public function test_reads_that_failed_reach_the_prompt_and_an_avoided_listing_is_read_another_way(): void
    {
        $llm = self::model(self::GOOD);
        $body = (new SourcePlanDrafter($llm, 'm', self::fallback(), self::arsenal(), null, null, null, self::reads()))->draft(self::dataset());
        $user = $llm->asked[0]['messages'][1]['content'];
        $this->assertStringContainsString(\App\Lib\Engine\Plan\SourcePlanPrompt::READS_HEADING, $user);
        $this->assertStringContainsString('- listing.test, its listing pages: blocked, 2 times in a row', $user);
        $this->assertStringContainsString('- slow.test, its home page: timeout, once', $user);
        // Not dropped: searched on the web, with the plan's reading of one row as its words.
        $this->assertSame([], $body['seeds']);
        $this->assertContains('site:listing.test a bakery in Lille', $body['queries']);
        $this->assertSame(['maps_search', 'web_search', 'web_search', 'site_web_search', 'site_web_search'], array_column($body['v2']['actions'], 'tool'));
        $this->assertContains("listing.test's listing pages failed to read in earlier searches: searched on the web instead", $body['v2']['notes']);
    }

    public function test_the_playbook_reaches_the_prompt_its_patterns_the_plan_and_maps_goes_after_discovery_for_organisations(): void
    {
        $answer = ['patterns' => ['organisations_by_attribute', 'no_such_pattern'], 'one_row' => 'an AI startup in Lille', 'named' => [], 'actions' => [
            ['tool' => 'maps_search', 'query' => 'startup IA Lille', 'why' => 'places'],
            ['tool' => 'web_search', 'query' => 'startups IA Lille liste', 'why' => 'lists'],
            ['tool' => 'news_search', 'query' => 'startup IA Lille levée', 'why' => 'funding news'],
        ]];
        $llm = self::model($answer);
        $drafter = new SourcePlanDrafter($llm, 'm', self::fallback(), self::arsenal(), null, null, null, null, \App\Lib\Engine\Plan\Playbook\Playbooks::installed());
        $body = $drafter->draft(self::dataset('AI startups in Lille with website and funding stage'));
        $system = $llm->asked[0]['messages'][0]['content'];
        $user = $llm->asked[0]['messages'][1]['content'];
        $this->assertStringContainsString('0. patterns: the PLAYBOOK patterns this request combines', $system);
        $this->assertStringContainsString('- organisations_by_attribute: when rows are organisations', $user);
        $this->assertSame(['organisations_by_attribute'], $body['v2']['patterns'], 'an unknown pattern is left out');
        $this->assertSame(['web_search', 'news_search', 'maps_search'], array_column($body['v2']['actions'], 'tool'), 'never dropped, moved after');
        $this->assertContains('maps search after the discovery sources: for this kind of request it confirms rows, it does not find them (playbook discover.lists_then_own_sites v1)',
            $body['v2']['notes']);
    }

    public function test_without_the_playbook_the_schema_and_the_system_prompt_are_as_they_were(): void
    {
        $this->assertSame(\App\Lib\Engine\Plan\SourcePlanPrompt::SCHEMA, \App\Lib\Engine\Plan\SourcePlanPrompt::schema(false));
        $this->assertArrayHasKey('patterns', \App\Lib\Engine\Plan\SourcePlanPrompt::schema(true)['properties']);
        $llm = self::model(self::GOOD);
        $body = (new SourcePlanDrafter($llm, 'm', self::fallback(), self::arsenal()))->draft(self::dataset());
        $this->assertStringNotContainsString('PLAYBOOK', $llm->asked[0]['messages'][0]['content'] . $llm->asked[0]['messages'][1]['content']);
        $this->assertArrayNotHasKey('patterns', $body['v2']);
    }

    public function test_self_hosted_the_model_is_told_the_configured_tools_and_the_plan_keeps_only_those(): void
    {
        $vars = ['SCOURJET_EDITION', 'UJEEBU_PROD_KEY', 'UJEEBU_QA_KEY', 'UJEEBU_USE_QA', 'SERPER_API_KEY', 'SCRAPERAPI_KEY'];
        $was = array_combine($vars, array_map('getenv', $vars));
        try {
            foreach ($vars as $v) { putenv($v); }
            putenv('SCOURJET_EDITION=self-hosted');
            putenv('SERPER_API_KEY=s');
            putenv('SCRAPERAPI_KEY=p');
            $k = UjeebuKnowledge::installed();
            $arsenal = new Arsenal($k, ToolCatalog::installed($k), null, null,
                \App\Lib\Harvester\Provider\ProviderCatalog::fromFile(dirname(__DIR__, 3) . '/app/Config/providers.yml'));
            // A jobs search, which Serper does not serve (it serves web, maps and news).
            $answer = self::GOOD;
            $answer['actions'][0] = ['tool' => 'jobs_search', 'query' => 'boulanger Lille', 'why' => 'hiring bakeries'];
            $llm = self::model($answer);

            $body = (new SourcePlanDrafter($llm, 'm', self::fallback(), $arsenal))->draft(self::dataset());

            $prompt = $llm->asked[0]['messages'][1]['content'];
            $this->assertStringContainsString('- web_search: Google web results through Serper', $prompt);
            $this->assertStringContainsString('- maps_search: Google Maps places through Serper', $prompt);
            $this->assertStringNotContainsString('- jobs_search:', $prompt);
            $this->assertStringNotContainsString('SITES WITH THEIR OWN SEARCH', $prompt);
            $this->assertSame(['web_search', 'web_search', 'read_listing', 'site_web_search'], array_column($body['v2']['actions'], 'tool'));
            $this->assertContains('Left out jobs search "boulanger Lille": not served by the search provider this install has (Serper)', $body['v2']['notes']);
        } finally {
            foreach ($was as $v => $value) { putenv($value === false ? $v : "$v=$value"); }
        }
    }

    public function test_without_read_facts_the_prompt_and_the_plan_are_as_they_were(): void
    {
        $llm = self::model(self::GOOD);
        $body = (new SourcePlanDrafter($llm, 'm', self::fallback(), self::arsenal()))->draft(self::dataset());
        $this->assertStringNotContainsString('READS THAT FAILED', $llm->asked[0]['messages'][1]['content']);
        $this->assertSame(['https://listing.test/bakeries/lille'], $body['seeds']);
    }
}
