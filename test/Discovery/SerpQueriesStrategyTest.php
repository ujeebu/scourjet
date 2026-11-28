<?php
namespace App\Test\Discovery;

use App\Lib\Harvester\Discovery\SerpQueriesStrategy;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Plan;
use PHPUnit\Framework\TestCase;

class SerpQueriesStrategyTest extends TestCase
{
    public function test_objective_fallback_when_both_seedqueries_and_searchterms_are_empty(): void
    {
        $config = JobConfig::fromArray([
            'objective' => 'find widgets',
            'schema'    => [['name' => 'name', 'type' => 'string']],
            'sources'   => [],  // no search_terms
        ]);
        $plan = Plan::fromArray(['seed_queries' => [], 'steps' => []]);

        $strategy = new SerpQueriesStrategy();
        $inputs = iterator_to_array($strategy->inputs($config, $plan, null));

        $this->assertCount(1, $inputs);
        $this->assertSame('query', $inputs[0]->kind);
        $this->assertSame('find widgets', $inputs[0]->value);
    }

    public function test_search_terms_used_when_present_and_objective_not_appended(): void
    {
        $config = JobConfig::fromArray([
            'objective' => 'find widgets',
            'schema'    => [['name' => 'name', 'type' => 'string']],
            'sources'   => ['search_terms' => ['a', 'b']],
        ]);
        $plan = Plan::fromArray(['seed_queries' => [], 'steps' => []]);

        $strategy = new SerpQueriesStrategy();
        $inputs = iterator_to_array($strategy->inputs($config, $plan, null));

        $values = array_map(fn($i) => $i->value, $inputs);
        $this->assertSame(['a', 'b'], $values);
        $this->assertNotContains('find widgets', $values);
    }

    public function test_a_query_planned_twice_with_the_searchs_own_type_is_searched_once(): void
    {
        // The plan kept each query as text and again as an input of the search's own type: one search each, paid once.
        $config = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string']], 'sources' => ['serp_search_type' => 'videos']]);
        $plan = Plan::fromArray(['seed_queries' => ['a', 'b', ['query' => 'a', 'params' => ['search_type' => 'videos']], ['query' => 'a', 'params' => ['search_type' => 'news']], 'b']]);

        $inputs = iterator_to_array((new SerpQueriesStrategy())->inputs($config, $plan, null), false);

        $this->assertSame([['a', []], ['b', []], ['a', ['search_type' => 'news']]], array_map(static fn($i) => [$i->value, $i->params], $inputs));
    }

    public function test_a_search_type_that_gave_the_entitys_own_pages_runs_alongside_the_searchs_own(): void
    {
        $config = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string']], 'sources' => ['keep_search_types' => ['videos']]]);
        $plan = Plan::fromArray(['seed_queries' => ['a', ['query' => 'b', 'params' => ['search_type' => 'news']]]]);

        $inputs = iterator_to_array((new SerpQueriesStrategy())->inputs($config, $plan, null), false);

        $this->assertSame([['a', []], ['a', ['search_type' => 'videos']], ['b', ['search_type' => 'news']]], array_map(static fn($i) => [$i->value, $i->params], $inputs));
    }

    public function test_each_query_of_a_search_in_several_languages_is_searched_in_its_own(): void
    {
        $config = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string']],
            'sources' => ['serp_lang' => 'fr', 'languages' => ['fr', 'ar'], 'serp_search_type' => 'maps']]);
        $plan = Plan::fromArray(['seed_queries' => ['dentiste Casablanca', 'طبيب أسنان الدار البيضاء', ['query' => 'dentist Rabat', 'params' => ['lang' => 'en']]]]);

        $inputs = iterator_to_array((new SerpQueriesStrategy())->inputs($config, $plan, null), false);

        $this->assertSame([
            ['dentiste Casablanca', ['search_type' => 'search']], ['dentiste Casablanca', ['search_type' => 'maps']],
            ['طبيب أسنان الدار البيضاء', ['lang' => 'ar', 'search_type' => 'search']], ['طبيب أسنان الدار البيضاء', ['lang' => 'ar', 'search_type' => 'maps']],
            ['dentist Rabat', ['lang' => 'en', 'search_type' => 'search']], ['dentist Rabat', ['lang' => 'en', 'search_type' => 'maps']],
        ], array_map(static fn($i) => [$i->value, $i->params], $inputs));
    }

    public function test_a_search_in_one_language_searches_every_query_as_before(): void
    {
        foreach ([['serp_lang' => 'en'], ['serp_lang' => 'en', 'languages' => ['en'], 'request_language' => 'en'], []] as $sources) {
            $config = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string']], 'sources' => $sources]);
            $plan = Plan::fromArray(['seed_queries' => ['dentists Morocco', 'طبيب أسنان', '東京 歯医者']]);
            $inputs = iterator_to_array((new SerpQueriesStrategy())->inputs($config, $plan, null), false);
            $this->assertSame([[]], array_values(array_unique(array_map(static fn($i) => $i->params, $inputs), SORT_REGULAR)));
        }
    }
}
