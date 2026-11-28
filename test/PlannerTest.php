<?php
namespace App\Test;

use App\Lib\Harvester\Exploration\ExplorationProfile;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Planner;
use PHPUnit\Framework\TestCase;

class PlannerTest extends TestCase
{
    public function test_builds_plan_and_lists_tool_catalog_and_objective_in_prompt(): void
    {
        $llm = (new FakeLlm())->pushExtract([
            'discovery_mode' => 'search',
            'steps' => [['tool' => 'serp.search', 'params' => ['search' => 'dentist directory Austin'], 'purpose' => 'find directories']],
            'seed_queries' => ['dentist directory Austin', 'orthodontist Downtown Austin', 'dental clinic North Loop'],
            'escalation_ladder' => [['when' => 'missing:phone', 'tool' => 'scrape.css']],
            'stop_conditions' => ['max_credits' => 4000, 'max_iterations' => 12],
            'estimated_credits' => 800,
            'notes' => 'directory-first',
        ]);
        $cfg = JobConfig::fromArray([
            'objective' => 'Find dentists in Austin',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true]],
            'sources' => ['mode' => 'search'],
        ]);
        $planner = new Planner($llm, 'claude-sonnet-4-6');

        $plan = $planner->plan($cfg);

        $this->assertInstanceOf(Plan::class, $plan);
        $this->assertSame('search', $plan->discoveryMode);
        $this->assertSame(['dentist directory Austin', 'orthodontist Downtown Austin', 'dental clinic North Loop'], $plan->seedQueries);
        $this->assertSame('missing:phone', $plan->escalationLadder[0]['when']);
        $this->assertSame(800, $plan->estimatedCredits);

        $prompt = $llm->promptText(0);
        $this->assertStringContainsString('Find dentists in Austin', $prompt);
        $this->assertStringContainsString('seed_queries', $prompt);
        $this->assertStringContainsString('escalation_ladder', $prompt);
    }

    public function test_the_plan_names_what_one_row_is_and_the_prompt_asks_for_sources_that_list_it(): void
    {
        $llm = (new FakeLlm())->pushExtract(['seed_queries' => ['q'], 'entity_type' => ' video channel ', 'entity_plural' => 'channels',
            'entity_synonyms' => ['creators', ' ', 'shows', 'hosts', 'a fifth']]);
        $cfg = JobConfig::fromArray(['objective' => 'Find video channels about cooking',
            'schema' => [['name' => 'channel_name', 'type' => 'string', 'required' => true, 'role' => 'identity']], 'sources' => ['mode' => 'search']]);

        $plan = (new Planner($llm, 'm'))->plan($cfg);

        $this->assertSame('video channel', $plan->entityType);
        $this->assertSame(['channels', 'creators', 'shows', 'hosts'], $plan->entityTerms, 'the list noun and at most three synonyms');
        $this->assertSame('video channel', Plan::fromArray(['entity_type' => 'video channel'])->entityType);
        $prompt = $llm->promptText(0);
        $this->assertStringContainsString('entity_type', $prompt);
        $this->assertStringContainsString('results are themselves', $prompt);
    }

    public function test_exploration_memory_is_injected_into_the_prompt(): void
    {
        $llm = (new FakeLlm())->pushExtract(['discovery_mode' => 'search', 'seed_queries' => ['q'], 'estimated_credits' => 10]);
        $cfg = JobConfig::fromArray(['objective' => 'Find dentists', 'schema' => [['name' => 'name', 'type' => 'string']]]);
        $expl = ExplorationProfile::fromArray([
            'exhausted_sources' => ['localpages.example'],
            'untapped_avenues' => ['try bizdirectory.example/us'],
        ]);

        (new Planner($llm, 'sonnet'))->plan($cfg, [], $expl);

        $prompt = $llm->promptText(0);
        $this->assertStringContainsString('localpages.example', $prompt);
        $this->assertStringContainsString('bizdirectory.example/us', $prompt);
    }

    /** The engine a search runs on (sources.engine) is left out of the prompt: a search that records one is asked as one that records none. */
    public function test_the_engine_a_search_records_is_not_in_the_prompt(): void
    {
        $asked = [];
        foreach ([[], ['engine' => 'v1'], ['engine' => 'v2']] as $engine) {
            $llm = (new FakeLlm())->pushExtract(['seed_queries' => ['q']]);
            $cfg = JobConfig::fromArray(['objective' => 'Find dentists', 'schema' => [['name' => 'name', 'type' => 'string']],
                'sources' => ['mode' => 'search', 'languages' => ['en']] + $engine]);
            (new Planner($llm, 'm'))->plan($cfg);
            $asked[] = $llm->lastUserMessage();
        }
        $this->assertStringNotContainsString('engine', $asked[1]);
        $this->assertSame([$asked[0], $asked[0]], [$asked[1], $asked[2]]);
    }

    public function test_prompt_is_domain_agnostic_and_capability_aware(): void {
        $llm = (new FakeLlm())->pushExtract(['seed_queries' => ['q1','q2']]);
        $config = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name'=>'name','type'=>'string']], 'sources' => []]);
        $caps = "ujeebu.serp params: search_type[text,news,shopping]";
        (new Planner($llm, 'sonnet'))->plan($config, [], null, $caps);
        $prompt = strtolower($llm->lastSystemMessage() . ' ' . $llm->lastUserMessage());
        // capability surface present
        $this->assertStringContainsString('search_type', $prompt);
        // NO lead-gen / domain vocabulary
        foreach (['specialt','neighborhood','directory-finding','lead-gen','business directory'] as $banned) {
            $this->assertStringNotContainsString($banned, $prompt, "planner prompt must not contain '$banned'");
        }
        // Creative / exhaustive multi-axis guidance is present
        $this->assertStringContainsString('districts', $prompt, 'prompt must reference geographic sub-areas axis');
        $this->assertStringContainsString('site:', $prompt, 'prompt must reference site: operator for named directories');
        $this->assertStringContainsString('language', $prompt, 'prompt must reference language variants axis');
        $this->assertStringContainsString('directories', $prompt, 'prompt must reference directories as a discovery source');
        $this->assertStringContainsString('40-80', $prompt, 'prompt must target 40-80 seed queries');
    }

    public function test_structured_seeds_survive_plan_from_array(): void
    {
        $plan = Plan::fromArray(['seed_queries' => [
            'plain query',
            ['query' => 'jobs query', 'params' => ['search_type' => 'jobs', 'remote' => 1]],
            ['query' => 'places query', 'search_type' => 'maps'],
            ['site' => 'Board.TEST', 'search' => ['query' => 'engineer']],
            ['query' => 'bare object'],
            ['nothing' => 'usable'],
            '',
        ]]);

        $this->assertSame([
            'plain query',
            ['query' => 'jobs query', 'params' => ['search_type' => 'jobs', 'remote' => 1]],
            ['query' => 'places query', 'params' => ['search_type' => 'maps']],
            ['site' => 'board.test', 'search' => ['query' => 'engineer']],
            'bare object',
        ], $plan->seedQueries);
    }

    public function test_planner_merges_serp_and_site_search_inputs_and_never_plans_blocked_hosts(): void
    {
        $k = UjeebuKnowledge::fromDir(__DIR__ . '/fixtures/knowledge/bundle');
        $llm = (new FakeLlm())->pushExtract([
            'seed_queries' => ['analyst jobs', 'site:ebay.com analyst', 'https://www.ebay.com/b/x', 'https://ok.test/list'],
            'serp_inputs' => [['query' => 'analyst jobs', 'search_type' => 'jobs'], ['query' => 'analyst offices Austin', 'search_type' => 'maps']],
            'site_searches' => [
                ['site' => 'linkedin.com', 'search' => ['query' => 'analyst']],
                ['site' => 'ebay.com', 'search' => ['q' => 'analyst']],
            ],
        ]);
        $cfg = JobConfig::fromArray(['objective' => 'Analyst job postings', 'schema' => [['name' => 'title', 'type' => 'string']]]);

        $plan = (new Planner($llm, 'm', $k))->plan($cfg, [], null, $k->promptText('social'));

        $this->assertSame([
            'analyst jobs',
            'https://ok.test/list',
            ['query' => 'analyst jobs', 'params' => ['search_type' => 'jobs']],
            ['query' => 'analyst offices Austin', 'params' => ['search_type' => 'maps']],
            ['site' => 'linkedin.com', 'search' => ['query' => 'analyst']],
        ], $plan->seedQueries);
        $prompt = $llm->promptText(0);
        $this->assertStringContainsString('linkedin.com', $prompt, 'the knowledge summary reaches the prompt');
        $this->assertStringContainsString('site_searches', $prompt);
        $this->assertStringContainsString('jobs', $prompt);
    }
    /** The failed validation run planned web search engines as site searches: they are never planned. */
    public function test_search_engines_and_sites_without_a_site_search_are_never_planned_as_site_searches(): void
    {
        $k = UjeebuKnowledge::fromDir(__DIR__ . '/fixtures/knowledge/bundle');
        $out = ['seed_queries' => ['analyst jobs'], 'site_searches' => [
            ['site' => 'google.com', 'search' => ['q' => 'analyst', 'tbm' => 'lcl']],
            ['site' => 'www.bing.com', 'search' => ['q' => 'analyst']],
            ['site' => 'google.co.uk', 'search' => ['q' => 'analyst']],
            ['site' => 'no-search.test', 'search' => ['q' => 'analyst']],
            ['site' => 'linkedin.com', 'search' => ['query' => 'analyst']],
        ]];
        $cfg = JobConfig::fromArray(['objective' => 'Analyst job postings', 'schema' => [['name' => 'title', 'type' => 'string']]]);

        $llm = (new FakeLlm())->pushExtract($out);
        $plan = (new Planner($llm, 'm', $k))->plan($cfg);
        // A site with no known site search is searched on the web as a site: query (CS31: it failed when the search ran); a search engine is dropped.
        $this->assertSame(['analyst jobs', 'site:no-search.test analyst', ['site' => 'linkedin.com', 'search' => ['query' => 'analyst']]], $plan->seedQueries);
        $this->assertStringContainsString('A web search engine is never a site search', $llm->promptText(0));

        // Without the site guides: search engines are still dropped (the list is data).
        $plan = (new Planner((new FakeLlm())->pushExtract($out), 'm'))->plan($cfg);
        $this->assertSame(['analyst jobs',
            ['site' => 'no-search.test', 'search' => ['q' => 'analyst']],
            ['site' => 'linkedin.com', 'search' => ['query' => 'analyst']]], $plan->seedQueries);
    }

    /**
     * The operator's search "Remote PHP jobs that require a master's degree" planned greenhouse.io,
     * lever.co and smartrecruiters.com with company=php (boards that do not exist): a site search for
     * one entity runs only with a name the request states; else its site is searched on the web.
     */
    public function test_a_board_search_on_a_word_of_the_subject_is_searched_on_the_web_instead(): void
    {
        $k = UjeebuKnowledge::fromDir(UjeebuKnowledge::defaultBundleDir());
        $llm = (new FakeLlm())->pushExtract(['entity_type' => 'remote PHP job', 'seed_queries' => ['remote PHP jobs'], 'site_searches' => [
            ['site' => 'greenhouse.io', 'search' => ['company' => 'php']],
            ['site' => 'lever.co', 'search' => ['company' => 'northwindlabs']],
            ['site' => 'remoteok.com', 'search' => ['tag' => 'php']],
        ]]);
        $cfg = JobConfig::fromArray(['objective' => 'Remote PHP jobs, also at Northwind Labs', 'schema' => [['name' => 'job_title', 'type' => 'string']],
            'sources' => ['entity_type' => 'remote PHP job']]);

        $plan = (new Planner($llm, 'm', $k))->plan($cfg);

        $this->assertSame([
            'remote PHP jobs',
            'site:greenhouse.io php',
            ['site' => 'lever.co', 'search' => ['company' => 'northwindlabs']],
            ['site' => 'remoteok.com', 'search' => ['tag' => 'php']],
        ], $plan->seedQueries);
    }

    /** Jobs inputs carry remote, date_posted and employment_type, validated against the API description. */
    public function test_jobs_serp_inputs_carry_the_job_params(): void
    {
        $k = UjeebuKnowledge::fromDir(__DIR__ . '/fixtures/knowledge/bundle');
        $llm = (new FakeLlm())->pushExtract([
            'serp_inputs' => [
                ['query' => 'software engineer', 'search_type' => 'jobs', 'remote' => true, 'date_posted' => 'week', 'employment_type' => 'full-time, Contractor'],
                ['query' => 'product manager', 'search_type' => 'jobs', 'remote' => false, 'date_posted' => 'yesterday', 'employment_type' => 'gig'],
                ['query' => 'clinics', 'search_type' => 'maps', 'remote' => true, 'date_posted' => 'week'],
            ],
        ]);
        $cfg = JobConfig::fromArray(['objective' => 'Remote software jobs', 'schema' => [['name' => 'job_title', 'type' => 'string']]]);

        $plan = (new Planner($llm, 'm', $k))->plan($cfg);

        $this->assertSame([
            ['query' => 'software engineer', 'params' => ['search_type' => 'jobs', 'remote' => true, 'date_posted' => 'week', 'employment_type' => 'FULLTIME,CONTRACTOR']],
            ['query' => 'product manager', 'params' => ['search_type' => 'jobs']],
            ['query' => 'clinics', 'params' => ['search_type' => 'maps']],
        ], $plan->seedQueries, 'invalid values and job params on other search types are dropped');
        $props = $llm->calls[0]['schema']['properties']['serp_inputs']['items']['properties'];
        $this->assertSame('boolean', $props['remote']['type']);
        $this->assertSame(['today', '3days', 'week', 'month'], $props['date_posted']['enum'], 'the enum comes from the API description');
        $this->assertArrayHasKey('employment_type', $props);
    }
}
