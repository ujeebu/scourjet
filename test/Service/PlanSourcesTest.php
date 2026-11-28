<?php
namespace App\Test\Service;

use App\Lib\Engine\Plan\{Arsenal, SourcePlan};
use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion};
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Knowledge\ToolCatalog;
use App\Lib\Harvester\Llm\Models;
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Service\{PlanCard, PlanReading, PlanSources};
use PHPUnit\Framework\TestCase;

/**
 * The plan card's sources and its Reading lines (operator 2026-11-23: say what runs each search, and how pages are read):
 * every search and page the plan runs is one line, named by the tool that runs it (the tool catalog's name), with its words,
 * place and language and the reason the plan picked it (engine v2's actions, in their order); a plan with no v2 block shows
 * the words of its typed searches too. The Reading lines name the provider and the models this install is configured with.
 */
final class PlanSourcesTest extends TestCase
{
    private static function sources(): PlanSources
    {
        return new PlanSources(ToolCatalog::fromParts(null, ToolCatalog::curatedFile()), 10);
    }

    /** A v2 plan as SourcePlan writes it: Google Jobs, Google Maps, a site's own search, a listing, a site: search, web searches. */
    private static function v2Body(): array
    {
        $answer = ['one_row' => 'A dentist practice in Casablanca', 'actions' => [
            ['tool' => 'jobs_search', 'query' => 'dentist', 'place' => 'Casablanca', 'why' => 'Postings come as rows'],
            ['tool' => 'maps_search', 'query' => 'dentiste', 'place' => 'Casablanca', 'why' => 'Practices with their phone'],
            ['tool' => 'read_listing', 'url' => 'https://www.annuaire.ma/dentistes/', 'site' => 'annuaire.ma', 'why' => 'Lists every dentist in the city'],
            ['tool' => 'site_web_search', 'site' => 'pagesjaunes.ma', 'query' => 'dentiste casablanca', 'why' => 'Directory pages'],
            ['tool' => 'web_search', 'query' => 'طبيب أسنان الدار البيضاء', 'language' => 'ar', 'why' => 'Practices that write in Arabic'],
            ['tool' => 'web_search', 'query' => 'dentists casablanca', 'why' => 'Practice sites'],
        ]];
        $body = SourcePlan::fromAnswer($answer)->toBody(['serp_lang' => 'fr'], ['entity_type' => 'dentist'],
            new Arsenal(null, ToolCatalog::fromParts(null, ToolCatalog::curatedFile())), 'claude-fable-5-2');
        // A site's own search, as toBody writes one the guides describe (its query parameter), ranked third.
        $body['inputs'][] = ['site' => 'dabadoc.com', 'search' => ['q' => 'dentiste casablanca']];
        array_splice($body['v2']['actions'], 2, 0, [['tool' => 'site_search:dabadoc.com', 'site' => 'dabadoc.com', 'query' => 'dentiste casablanca', 'why' => 'Its own search lists dentists']]);
        return $body;
    }

    public function test_a_v2_plan_shows_one_line_a_source_with_its_tool_words_place_and_reason_in_its_order(): void
    {
        $lines = self::sources()->of(self::v2Body());
        $this->assertSame([
            'Google Jobs: "dentist" · Casablanca',
            'Google Maps: "dentiste" · Casablanca',
            'dabadoc.com, its own search: "dentiste casablanca"',
            'Listing page: annuaire.ma/dentistes (up to 10 pages)',
            'pagesjaunes.ma, Google Search: "dentiste casablanca"',
            'Google Search: "طبيب أسنان الدار البيضاء" · in Arabic',
            'Google Search: "dentists casablanca"',
        ], array_map([PlanSources::class, 'text'], $lines), 'the plan\'s order, each with its tool\'s name from the catalog');
        $this->assertSame(['Postings come as rows', 'Practices with their phone', 'Its own search lists dentists', 'Lists every dentist in the city',
            'Directory pages', 'Practices that write in Arabic', 'Practice sites'], array_column($lines, 'why'));
        $this->assertSame(['serp:jobs', 'serp:maps', 'scrape:site_search', 'markdown', 'serp:search', 'serp:search', 'serp:search'], array_column($lines, 'tool'));
        $catalog = ToolCatalog::fromParts(null, ToolCatalog::curatedFile());
        $this->assertSame($catalog->tool('serp:jobs')['short'], $lines[0]['name'], 'named by the catalog, not by code');
        $this->assertSame($catalog->tool('scrape:site_search')['short'], $lines[2]['via']);
        // Each line's removal is the card's edit of what the plan runs.
        $this->assertSame(['part' => 'sites', 'fields' => ['op' => 'remove', 'kind' => 'input', 'value' => PlanSources::inputKey(self::v2Body()['inputs'][0])]], $lines[0]['remove']);
        $this->assertSame(['part' => 'sites', 'fields' => ['op' => 'remove', 'kind' => 'seed', 'value' => 'https://www.annuaire.ma/dentistes/']], $lines[3]['remove']);
        $this->assertSame(['part' => 'searches', 'fields' => ['op' => 'remove', 'value' => 'site:pagesjaunes.ma dentiste casablanca']], $lines[4]['remove']);
    }

    public function test_a_source_the_person_added_comes_first_and_one_no_action_names_comes_last(): void
    {
        $body = self::v2Body();
        $body['queries'][] = 'dentist anfa';                 // added in Setup: the person's
        $body['v2']['person'] = ['dentist anfa'];
        $body['queries'][] = 'orthodontiste casablanca';     // added by a self-check: no action names it
        $lines = array_map([PlanSources::class, 'text'], self::sources()->of($body));
        $this->assertSame('Google Search: "dentist anfa"', $lines[0]);
        $this->assertSame('Google Search: "orthodontiste casablanca"', end($lines));
    }

    public function test_a_v1_plan_shows_the_words_of_its_typed_searches_first_then_its_listings_then_its_web_searches(): void
    {
        $lines = self::sources()->of([
            'queries' => ['dentists casablanca', 'site:dabadoc.com dentiste'],
            'inputs' => [
                ['query' => 'react developer', 'params' => ['search_type' => 'jobs', 'location' => 'Morocco', 'lang' => 'en', 'remote' => true, 'date_posted' => 'month']],
                ['query' => 'dentist casablanca', 'params' => ['search_type' => 'maps']],
                ['query' => 'laptops', 'params' => ['search_type' => 'shopping']],
                ['site' => 'gumtree.com', 'search' => ['query' => 'emergency plumber']],
            ],
            'seeds' => ['https://dabadoc.com/ma/dentiste/casablanca'],
            'sources' => [['tool' => 'scrape.css', 'params' => ['url' => 'https://dabadoc.com/ma/dentiste/casablanca'], 'purpose' => 'The directory lists every practice'],
                ['tool' => 'serp.jobs', 'purpose' => 'Discover postings']],
        ]);
        $this->assertSame([
            'Google Jobs: "react developer" · Morocco · in English · remote · date posted: month',
            'Google Maps: "dentist casablanca"',
            'Shopping searches: "laptops"',
            'gumtree.com, its own search: "emergency plumber"',
            'Listing page: dabadoc.com/ma/dentiste/casablanca (up to 10 pages)',
            'Google Search: "dentists casablanca"',
            'dabadoc.com, Google Search: "dentiste"',
        ], array_map([PlanSources::class, 'text'], $lines), 'a typed search says its words (the plan card showed none of them before)');
        $this->assertSame(['', '', '', '', 'The directory lists every practice', '', ''], array_column($lines, 'why'), 'a listing step\'s purpose is its reason');
    }

    public function test_a_page_the_person_added_has_no_reason(): void
    {
        $lines = self::sources()->of(['seeds' => ['https://a.example/list'],
            'sources' => [['tool' => 'scrape.css', 'params' => ['url' => 'https://a.example/list'], 'purpose' => \App\Lib\Harvester\Service\PlanWorkflow::SEED_ADDED]]]);
        $this->assertSame('', $lines[0]['why']);
    }

    public function test_the_card_carries_its_source_lines_and_the_assistant_reads_each_with_its_tool(): void
    {
        $ds = Dataset::fromArray(['id' => 'd1', 'workspaceId' => 'default', 'name' => 'Dentists', 'templateKey' => 'custom', 'objective' => 'Dentists in Casablanca',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'phone'], ['name' => 'website', 'type' => 'url']],
            'sources' => ['location' => 'Casablanca', 'exclude_hosts' => ['yelp.com']], 'providers' => [], 'budget' => ['max_rows' => 50], 'dedupKey' => ['name'], 'output' => [],
            'status' => 'draft', 'stats' => []]);
        $plan = new PlanVersion('p1', 'd1', 1, 1, self::v2Body(), PlanStatus::Approved, [], [], [], null, null);
        $card = PlanCard::build($ds, $plan, [], null, self::sources(), new PlanReading(self::providers(), HarvesterConfig::defaults(), []));
        $this->assertCount(7, $card['sources']);
        $this->assertSame([['label' => 'yelp.com', 'value' => 'yelp.com']], $card['skipped']);
        $lines = PlanCard::lines($card);
        $this->assertStringStartsWith("Google Jobs: \"dentist\" · Casablanca\nGoogle Maps: \"dentiste\" · Casablanca\n", $lines['sources']);
        $this->assertSame('yelp.com', $lines['skipped']);
        $this->assertContains("Each row's own website read for a missing phone", $card['reading']);
        $this->assertSame(self::v2Body()['queries'], $card['searches'], 'the plain searches stay for the change reading (PlanChange::context)');
    }

    public function test_reading_names_the_provider_and_the_models_this_install_is_configured_with(): void
    {
        $haiku = HarvesterConfig::fromArray(['reading' => ['llm' => ['provider' => 'anthropic', 'model' => 'claude-haiku-4-5-20251001']]]);
        $schema = [['name' => 'name', 'type' => 'string'], ['name' => 'phone', 'type' => 'phone'], ['name' => 'email', 'type' => 'email'], ['name' => 'website', 'type' => 'url']];
        $search = [['endpoint' => '/serp'], ['endpoint' => '/markdown']];
        $this->assertSame([
            'Searches and pages fetched with Ujeebu, JavaScript when needed',
            'AI reads pages and checks rows with ' . PlanReading::model(Models::fastOf($haiku)),
            "Each row's own page read for what its listing leaves out",
            "Each row's own website read for a missing phone or email",
        ], (new PlanReading(self::providers(), $haiku, []))->lines([], $search, $schema));
        $this->assertSame('Claude Haiku 4.5', PlanReading::model('claude-haiku-4-5-20251001'));
        $this->assertSame('Claude Sonnet 5.5', PlanReading::model('claude-sonnet-5-5'));
        $this->assertSame('gpt-4o', PlanReading::model('gpt-4o'), 'any other id as it is');

        // A local reading model: named with its provider; rows are checked by the fast model.
        $local = HarvesterConfig::fromArray(['reading' => ['llm' => ['provider' => 'ollama', 'model' => 'llama3.1']]]);
        $lines = (new PlanReading(self::providers(), $local, []))->lines([], $search, $schema);
        $this->assertSame(['AI reads pages with llama3.1 (Ollama)', 'AI checks rows with ' . PlanReading::model(Models::fastOf($local))], array_slice($lines, 1, 2));

        // The search's own routing: Serper leads its searches when its key is set, else Ujeebu does.
        $routing = ['serp' => ['serper', 'ujeebu-prod'], 'scrape' => ['ujeebu-prod']];
        $this->assertSame(['Searches with Serper', 'Pages fetched with Ujeebu, JavaScript when needed'],
            array_slice((new PlanReading(self::providers(), $haiku, ['SERPER_API_KEY' => 'k', 'UJEEBU_PROD_KEY' => 'k']))->lines($routing, $search, $schema), 0, 2));
        $this->assertSame('Searches and pages fetched with Ujeebu, JavaScript when needed',
            (new PlanReading(self::providers(), $haiku, ['UJEEBU_PROD_KEY' => 'k']))->lines($routing, $search, $schema)[0], 'a provider with no key is passed over');
        $this->assertSame('Pages fetched with Ujeebu, JavaScript when needed',
            (new PlanReading(self::providers(), $haiku, []))->lines([], [['endpoint' => '/markdown']], $schema)[0], 'no search, no search provider');

        // No gap fill: no row's page or site is read; a search with no website column has no own site to read.
        $off = HarvesterConfig::fromArray(['gap_fill' => ['max_share' => 0]]);
        $this->assertSame([], preg_grep('/^Each row/', (new PlanReading(self::providers(), $off, []))->lines([], $search, $schema)));
        $this->assertSame(["Each row's own page read for what its listing leaves out"],
            array_values(preg_grep('/^Each row/', (new PlanReading(self::providers(), $haiku, []))->lines([], $search, array_slice($schema, 0, 3)))));
    }

    private static function providers(): ProviderCatalog
    {
        return ProviderCatalog::fromFile(dirname(__DIR__, 2) . '/app/Config/providers.yml');
    }
}
